<?php
namespace CVM;

use CVM\Repo\Bookings;

defined( 'ABSPATH' ) || exit;

/**
 * Integrazione con Home Assistant in due direzioni:
 * - lettura: Home Assistant interroga /wp-json/cvm/v1/status con il token (sempre disponibile);
 * - notifiche: il plugin chiama il webhook di Home Assistant quando succede qualcosa.
 */
final class HomeAssistant {

	public static function init(): void {
		add_action( 'cvm_booking_created', static fn( $b ) => self::notify( 'booking_created', $b ), 10, 1 );
		add_action( 'cvm_booking_updated', static fn( $b ) => self::notify( 'booking_updated', $b ), 10, 1 );
		add_action( 'cvm_booking_cancelled', static fn( $b ) => self::notify( 'booking_cancelled', $b ), 10, 1 );
	}

	public static function enabled_for( string $event ): bool {
		return (bool) Settings::get( 'ha.enabled', false )
			&& '' !== (string) Settings::get( 'ha.webhook_url', '' )
			&& in_array( $event, (array) Settings::get( 'ha.events', array() ), true );
	}

	/**
	 * @param array<string,mixed>|null $booking
	 */
	public static function notify( string $event, ?array $booking ): void {
		if ( ! self::enabled_for( $event ) ) {
			return;
		}
		self::send( $event, $booking );
	}

	/**
	 * @param array<string,mixed>|null $booking
	 * @return array{ok:bool,status:int,message:string}
	 */
	public static function send( string $event, ?array $booking, bool $blocking = true ): array {
		$url = (string) Settings::get( 'ha.webhook_url', '' );
		if ( '' === $url ) {
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => 'URL del webhook di Home Assistant non impostato.',
			);
		}
		$r = wp_remote_post(
			$url,
			array(
				'timeout'  => 6,
				'blocking' => $blocking,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => (string) wp_json_encode( self::payload( $event, $booking ) ),
			)
		);
		if ( is_wp_error( $r ) ) {
			Log::warning( 'ha', 'Webhook Home Assistant non riuscito: ' . $r->get_error_message(), array( 'event' => $event ) );
			return array(
				'ok'      => false,
				'status'  => 0,
				'message' => $r->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$ok   = ! $blocking || ( $code >= 200 && $code < 300 );
		if ( ! $ok ) {
			Log::warning( 'ha', 'Home Assistant ha risposto HTTP ' . $code, array( 'event' => $event ) );
		}
		return array(
			'ok'      => $ok,
			'status'  => $code,
			'message' => $ok ? 'Inviato' : 'HTTP ' . $code,
		);
	}

	/**
	 * @param array<string,mixed>|null $booking
	 * @return array<string,mixed>
	 */
	public static function payload( string $event, ?array $booking ): array {
		$out = array(
			'event'    => $event,
			'property' => (string) Settings::get( 'property.name', '' ),
			'sent_at'  => wp_date( 'c' ),
		);
		if ( $booking ) {
			$out['booking'] = self::booking_view( $booking );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	public static function booking_view( array $b ): array {
		$view = array(
			'id'           => (int) ( $b['id'] ?? 0 ),
			'channel'      => (string) ( $b['channel'] ?? '' ),
			'channel_name' => Channels::label( (string) ( $b['channel'] ?? 'other' ) ),
			'status'       => (string) ( $b['status'] ?? '' ),
			'arrival'      => (string) ( $b['arrival'] ?? '' ),
			'departure'    => (string) ( $b['departure'] ?? '' ),
			'nights'       => (int) ( $b['nights'] ?? Util::nights( (string) ( $b['arrival'] ?? '' ), (string) ( $b['departure'] ?? '' ) ) ),
			'adults'       => (int) ( $b['adults'] ?? 0 ),
			'children'     => (int) ( $b['children'] ?? 0 ),
			'arrival_time' => (string) ( $b['arrival_time'] ?? '' ),
			'simulated'    => ! empty( $b['is_simulated'] ),
		);
		if ( Settings::get( 'ha.include_guest_data', true ) ) {
			$view['first_name'] = (string) ( $b['first_name'] ?? '' );
			$view['last_name']  = (string) ( $b['last_name'] ?? '' );
			$view['lang']       = (string) ( $b['lang'] ?? '' );
			$view['country']    = (string) ( $b['country'] ?? '' );
		}
		return $view;
	}

	public static function send_daily_events(): void {
		$today = Util::today();
		foreach ( Bookings::arrivals( $today ) as $b ) {
			self::notify( 'arrival_today', $b );
		}
		foreach ( Bookings::departures( $today ) as $b ) {
			self::notify( 'departure_today', $b );
		}
	}

	/**
	 * Stato della casa per i sensori REST di Home Assistant.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$today    = Util::today();
		$tomorrow = Util::add_days( $today, 1 );
		$current  = Bookings::current( $today );
		$next     = Bookings::next_arrival( $today );
		$sync     = Sync::state();
		$map      = static fn( array $rows ) => array_map( array( self::class, 'booking_view' ), $rows );

		return array(
			'property'      => (string) Settings::get( 'property.name', '' ),
			'now'           => wp_date( 'c' ),
			'today'         => $today,
			'occupied'      => null !== $current,
			'guests'        => $current ? (int) $current['adults'] + (int) $current['children'] : 0,
			'current'       => $current ? self::booking_view( $current ) : null,
			'next'          => $next ? self::booking_view( $next ) : null,
			'arrivals'      => array(
				'today'    => $map( Bookings::arrivals( $today ) ),
				'tomorrow' => $map( Bookings::arrivals( $tomorrow ) ),
			),
			'departures'    => array(
				'today'    => $map( Bookings::departures( $today ) ),
				'tomorrow' => $map( Bookings::departures( $tomorrow ) ),
			),
			'checkin_time'  => (string) Settings::get( 'property.checkin_time', '15:00' ),
			'checkout_time' => (string) Settings::get( 'property.checkout_time', '10:00' ),
			'simulation'    => (bool) Settings::get( 'beds24.simulation', true ),
			'last_sync'     => (string) ( $sync['last_success'] ?? '' ),
		);
	}

	/**
	 * Pacchetto YAML pronto per Home Assistant (cartella packages).
	 */
	public static function yaml_package(): string {
		$url = rest_url( 'cvm/v1/status' );
		return <<<YAML
# Casa Volterra Manager — pacchetto Home Assistant
# 1. Copia questo file in config/packages/casa_volterra.yaml
#    (in configuration.yaml: homeassistant: packages: !include_dir_named packages)
# 2. In secrets.yaml aggiungi:
#    cvm_auth: "Bearer IL_TOKEN_DALLA_PAGINA_COLLEGAMENTI"
# 3. Riavvia Home Assistant.

rest:
  - resource: {$url}
    scan_interval: 300
    timeout: 20
    headers:
      Authorization: !secret cvm_auth
    binary_sensor:
      - name: "Casa Volterra occupata"
        unique_id: cvm_occupied
        device_class: occupancy
        value_template: "{{ value_json.occupied }}"
    sensor:
      - name: "Casa Volterra ospite"
        unique_id: cvm_guest
        value_template: >-
          {{ value_json.current.first_name if value_json.current else 'nessuno' }}
        json_attributes_path: "$.current"
        json_attributes: [last_name, lang, country, adults, children, arrival, departure, nights, channel_name, arrival_time]
      - name: "Casa Volterra numero ospiti"
        unique_id: cvm_guest_count
        value_template: "{{ value_json.guests }}"
      - name: "Casa Volterra prossimo arrivo"
        unique_id: cvm_next_arrival
        device_class: date
        value_template: "{{ value_json.next.arrival if value_json.next else None }}"
        json_attributes_path: "$.next"
        json_attributes: [first_name, lang, adults, children, nights, channel_name, arrival_time]
      - name: "Casa Volterra arrivi oggi"
        unique_id: cvm_arrivals_today
        value_template: "{{ value_json.arrivals.today | count }}"
      - name: "Casa Volterra partenze oggi"
        unique_id: cvm_departures_today
        value_template: "{{ value_json.departures.today | count }}"

# Notifiche immediate: imposta in Collegamenti l'URL
#   https://<tuo-home-assistant>/api/webhook/casa_volterra
automation:
  - id: cvm_webhook_eventi
    alias: "Casa Volterra: evento dal sito"
    mode: queued
    trigger:
      - platform: webhook
        webhook_id: casa_volterra
        allowed_methods: [POST]
        local_only: false
    action:
      - service: persistent_notification.create
        data:
          title: "Casa Volterra"
          message: >-
            {{ trigger.json.event }}:
            {{ trigger.json.booking.first_name | default('') }}
            {{ trigger.json.booking.arrival | default('') }} → {{ trigger.json.booking.departure | default('') }}
            ({{ trigger.json.booking.channel_name | default('') }})

  # Esempio: riscaldamento acceso 3 ore prima dell'orario di check-in nel giorno di arrivo.
  # Sostituisci climate.soggiorno con la tua entità.
  - id: cvm_preriscaldamento
    alias: "Casa Volterra: preriscaldamento prima dell'arrivo"
    trigger:
      - platform: time_pattern
        minutes: "/15"
    condition:
      - condition: template
        value_template: >-
          {% set a = state_attr('sensor.casa_volterra_prossimo_arrivo', 'arrival_time') or '15:00' %}
          {{ states('sensor.casa_volterra_prossimo_arrivo') == now().date() | string
             and now() >= today_at(a) - timedelta(hours=3)
             and now() < today_at(a) }}
    action:
      - service: climate.turn_on
        target:
          entity_id: climate.soggiorno
YAML;
	}
}
