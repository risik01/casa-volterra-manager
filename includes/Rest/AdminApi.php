<?php
namespace CVM\Rest;

use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Client;
use CVM\Channels\Beds24Exception;
use CVM\Channels\Beds24Simulator;
use CVM\Channels\Beds24Verifier;
use CVM\Channels\ICal;
use CVM\HomeAssistant;
use CVM\Import\SmoobuClient;
use CVM\Import\SmoobuImporter;
use CVM\Installer;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Rates;
use CVM\Secrets;
use CVM\Settings;
use CVM\Sync;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint usati dall'area amministrativa (cookie + nonce WordPress).
 */
final class AdminApi {

	public const NS = 'cvm/v1';

	public static function register(): void {
		$manage   = static fn(): bool => current_user_can( Installer::CAP_MANAGE );
		$calendar = static fn(): bool => current_user_can( Installer::CAP_CALENDAR ) || current_user_can( Installer::CAP_MANAGE );

		$routes = array(
			array( '/admin/calendar', 'GET', 'calendar', $calendar ),
			array( '/admin/bookings/(?P<id>\d+)', 'GET', 'booking', $manage ),
			array( '/admin/bookings/(?P<id>\d+)/notes', 'POST', 'booking_notes', $manage ),
			array( '/admin/blocks', 'POST', 'create_block', $manage ),
			array( '/admin/blocks/(?P<id>\d+)', 'DELETE', 'delete_block', $manage ),
			array( '/admin/rates', 'POST', 'set_rates', $manage ),
			array( '/admin/sync', 'POST', 'sync', $manage ),
			array( '/admin/test/(?P<service>beds24|smoobu|ha|ical)', 'POST', 'test', $manage ),
			array( '/admin/tools/purge-simulated', 'POST', 'purge_simulated', $manage ),
		);
		if ( Modules::enabled( 'beds24' ) ) {
			$routes[] = array( '/admin/beds24/setup', 'POST', 'beds24_setup', $manage );
			$routes[] = array( '/admin/beds24/disconnect', 'POST', 'beds24_disconnect', $manage );
			$routes[] = array( '/admin/beds24/properties', 'GET', 'beds24_properties', $manage );
			$routes[] = array( '/admin/beds24/verify', 'POST', 'beds24_verify', $manage );
			register_rest_route( self::NS, '/admin/guest-extra', array( 'methods' => 'POST', 'callback' => array( \CVM\Pricing\GuestExtra::class, 'rest' ), 'permission_callback' => $manage ) );
		}
		if ( Modules::enabled( 'smoobu' ) ) {
			$routes[] = array( '/admin/smoobu/apartments', 'GET', 'smoobu_apartments', $manage );
			register_rest_route( self::NS, '/admin/smoobu-rates', array( 'methods' => 'POST', 'callback' => array( \CVM\Import\SmoobuRates::class, 'rest' ), 'permission_callback' => $manage ) );
			register_rest_route( self::NS, '/admin/stats-import', array( 'methods' => 'POST', 'callback' => array( \CVM\Stats\Money::class, 'rest' ), 'permission_callback' => $manage ) );
			$routes[] = array( '/admin/import/smoobu', 'POST', 'import_smoobu', $manage );
		}
		if ( Modules::enabled( 'homeassistant' ) ) {
			$routes[] = array( '/admin/ha/regenerate-token', 'POST', 'regenerate_ha_token', $manage );
		}
		foreach ( $routes as [ $path, $method, $cb, $perm ] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => $perm,
				)
			);
		}
	}

	private static function error( string $message, int $status = 400, string $code = 'cvm_error' ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/* ---------- Calendario ---------- */

	public static function calendar( \WP_REST_Request $req ) {
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) || $to <= $from ) {
			return self::error( 'Intervallo di date non valido.' );
		}
		if ( Util::nights( $from, $to ) > 400 ) {
			return self::error( 'Intervallo troppo lungo (massimo 400 giorni).' );
		}
		$manage     = current_user_can( Installer::CAP_MANAGE );
		$show_names = $manage || (bool) Settings::get( 'calendar.staff_sees_names', true );
		$cancelled  = filter_var( $req->get_param( 'cancelled' ), FILTER_VALIDATE_BOOLEAN );

		$rows     = Bookings::dedupe( Bookings::in_range( $from, $to, $cancelled ) );
		$bookings = array();
		foreach ( $rows as $r ) {
			$view = Bookings::to_public( $r, $manage );
			if ( ! $show_names ) {
				$view['first_name'] = '';
				$view['last_name']  = '';
			}
			$bookings[] = $manage ? $view + \CVM\Stats\Report::tag( $r ) : $view; // Chi pulisce non vede importi.
		}

		$sync = Sync::state();
		return new \WP_REST_Response(
			array(
				'from'      => $from,
				'to'        => $to,
				'today'     => Util::today(),
				'bookings'  => $bookings,
				'rates'     => Rates::range( 1, $from, $to ),
				'events'    => self::events( $from, $to ),
				'channels'  => Settings::channels(),
				'pricing'   => $manage ? self::pricing_info() : array( 'enabled' => false ),
				'canManage' => $manage,
				'sync'      => array(
					'last_run'     => (string) ( $sync['last_run'] ?? '' ),
					'last_success' => (string) ( $sync['last_success'] ?? '' ),
					'simulation'   => (bool) Settings::get( 'beds24.simulation', true ),
				),
			)
		);
	}

	/**
	 * Eventi confermati (il radar arriva nella fase M6; la tabella c'è già).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function events( string $from, string $to ): array {
		global $wpdb;
		$table = Installer::table( 'events' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, name, start_date, end_date, category, impact FROM {$table} WHERE status = 'confirmed' AND end_date >= %s AND start_date < %s ORDER BY start_date", $from, $to ), // phpcs:ignore
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( Modules::enabled( 'pricing' ) ) {
			foreach ( \CVM\Pricing\Holidays::between( $from, $to ) as $h ) {
				$rows[] = array_intersect_key( $h, array_flip( array( 'id', 'name', 'start_date', 'end_date', 'category', 'impact' ) ) );
			}
			usort( $rows, static fn( $a, $b ) => strcmp( (string) $a['start_date'], (string) $b['start_date'] ) );
		}
		return $rows;
	}

	/**
	 * Prezzi dei portali e proposta del pricing per il pannello del giorno.
	 *
	 * @return array<string,mixed>
	 */
	public static function pricing_info(): array {
		if ( ! Modules::enabled( 'pricing' ) ) {
			return array( 'enabled' => false );
		}
		$labels = array();
		foreach ( \CVM\Pricing\ChannelPricing::rules() as $ch => $r ) {
			$labels[ $ch ] = $r;
		}
		return array(
			'enabled'  => true,
			'mode'     => \CVM\Pricing\Engine::mode(),
			'channels' => $labels,
			'rounding' => (string) Settings::get( 'pricing.rounding', 'int' ),
		);
	}

	public static function booking( \WP_REST_Request $req ) {
		$row = Bookings::find( (int) $req['id'] );
		if ( ! $row ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		return new \WP_REST_Response( Bookings::to_public( $row, true ) );
	}

	public static function booking_notes( \WP_REST_Request $req ) {
		$id = (int) $req['id'];
		if ( ! Bookings::find( $id ) ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		Bookings::set_internal_notes( $id, sanitize_textarea_field( (string) $req->get_param( 'notes' ) ) );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	/* ---------- Blocchi ---------- */

	public static function create_block( \WP_REST_Request $req ) {
		$arrival   = (string) $req->get_param( 'arrival' );
		$departure = (string) $req->get_param( 'departure' );
		$note      = sanitize_text_field( (string) $req->get_param( 'note' ) );
		if ( ! Util::is_date( $arrival ) || ! Util::is_date( $departure ) || $departure <= $arrival ) {
			return self::error( 'Date non valide: la fine deve essere dopo l\'inizio.' );
		}
		foreach ( Bookings::dedupe( Bookings::in_range( $arrival, $departure ) ) as $b ) {
			if ( in_array( $b['status'], array( 'confirmed', 'request', 'pending' ), true ) ) {
				return self::error(
					sprintf( 'Le date si sovrappongono a una prenotazione (%s, %s → %s).', trim( $b['first_name'] . ' ' . $b['last_name'] ), $b['arrival'], $b['departure'] ),
					409
				);
			}
		}

		$res = Bookings::upsert(
			array(
				'uid'         => 'manual:' . Util::uuid4(),
				'source'      => 'manual',
				'channel'     => 'block',
				'status'      => 'block',
				'arrival'     => $arrival,
				'departure'   => $departure,
				'last_name'   => '' !== $note ? $note : 'Blocco',
				'guest_notes' => $note,
			)
		);
		$id     = $res['id'];
		$pushed = false;
		$warn   = '';

		$adapter = Beds24Adapter::make();
		if ( Modules::enabled( 'beds24' ) && Settings::get( 'beds24.push_blocks', true ) && $adapter->is_ready() ) {
			try {
				$ext = $adapter->create_block( $arrival, $departure, $note );
				Bookings::set_identity( $id, 'beds24:' . ( $adapter->is_simulated() ? 'sim:' : '' ) . $ext, 'beds24', $ext, $adapter->is_simulated() );
				$pushed = true;
			} catch ( \Throwable $e ) {
				$warn = 'Blocco salvato qui ma non inviato a Beds24: ' . $e->getMessage();
				Log::error( 'beds24', $warn );
			}
		}
		Log::info( 'admin', 'Blocco creato', array( 'arrival' => $arrival, 'departure' => $departure, 'pushed' => $pushed ) );
		$row = Bookings::find( $id );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'pushed'  => $pushed,
				'warning' => $warn,
				'booking' => $row ? Bookings::to_public( $row ) : null,
			)
		);
	}

	public static function delete_block( \WP_REST_Request $req ) {
		$row = Bookings::find( (int) $req['id'] );
		if ( ! $row || 'block' !== $row['status'] ) {
			return self::error( 'Blocco non trovato.', 404 );
		}
		if ( 'manual' === $row['source'] ) {
			Bookings::delete( (int) $row['id'] );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( 'beds24' !== $row['source'] ) {
			return self::error( 'Questo blocco arriva da un calendario iCal: va tolto sul portale di origine.', 409 );
		}
		try {
			Beds24Adapter::make()->cancel_booking( (string) $row['external_id'] );
		} catch ( \Throwable $e ) {
			return self::error( 'Beds24 non ha accettato la cancellazione: ' . $e->getMessage(), 502 );
		}
		Bookings::upsert( array_merge( $row, array( 'status' => 'cancelled' ) ) );
		Log::info( 'admin', 'Blocco eliminato', array( 'id' => (int) $row['id'] ) );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	/* ---------- Prezzi ---------- */

	public static function set_rates( \WP_REST_Request $req ) {
		$from     = (string) $req->get_param( 'from' );
		$to       = (string) $req->get_param( 'to' );
		$price    = $req->get_param( 'price' );
		$min_stay = $req->get_param( 'min_stay' );
		if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) || $to < $from ) {
			return self::error( 'Date non valide.' );
		}
		if ( Util::nights( $from, $to ) > 400 ) {
			return self::error( 'Intervallo troppo lungo (massimo 400 giorni).' );
		}
		$has_price = null !== $price && '' !== $price;
		$has_min   = null !== $min_stay && '' !== $min_stay;
		if ( ! $has_price && ! $has_min ) {
			return self::error( 'Indica un prezzo, un soggiorno minimo o entrambi.' );
		}
		if ( $has_price && ( ! is_numeric( $price ) || (float) $price <= 0 || (float) $price > 100000 ) ) {
			return self::error( 'Prezzo non valido.' );
		}
		if ( $has_min && ( ! is_numeric( $min_stay ) || (int) $min_stay < 1 || (int) $min_stay > 60 ) ) {
			return self::error( 'Soggiorno minimo non valido (da 1 a 60 notti).' );
		}

		$days = array();
		for ( $d = $from; $d <= $to; $d = Util::add_days( $d, 1 ) ) {
			$v = array();
			if ( $has_price ) {
				$v['price'] = (float) $price;
			}
			if ( $has_min ) {
				$v['min_stay'] = (int) $min_stay;
			}
			$days[ $d ] = $v;
		}

		// Con il modulo Prezzi, un prezzo scritto a mano blocca il giorno (il pricing non lo cambia)
		// a meno che tu non tolga la spunta; i portali ricevono il loro prezzo calcolato dal base.
		$lock = null;
		if ( Modules::enabled( 'pricing' ) && $has_price ) {
			$lock = null === $req->get_param( 'lock' ) ? true : filter_var( $req->get_param( 'lock' ), FILTER_VALIDATE_BOOLEAN );
		}
		$res    = \CVM\Pricing\Publisher::publish( $days, 'manual', $lock );
		$pushed = $res['pushed'];
		$warn   = $res['warning'];
		Log::info( 'admin', 'Prezzi impostati', array( 'from' => $from, 'to' => $to, 'price' => $has_price ? (float) $price : null, 'min_stay' => $has_min ? (int) $min_stay : null, 'pushed' => $pushed ) );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'days'    => count( $days ),
				'pushed'  => $pushed,
				'warning' => $warn,
			)
		);
	}

	/* ---------- Sincronizzazione e collegamenti ---------- */

	public static function sync(): \WP_REST_Response {
		$summary = Sync::run( 'manual', true );
		return new \WP_REST_Response(
			array(
				'summary' => $summary,
				'state'   => Sync::state(),
			)
		);
	}

	public static function beds24_setup( \WP_REST_Request $req ) {
		try {
			$client = Beds24Client::from_settings();
			$client->setup( (string) $req->get_param( 'code' ) );
			$properties = self::normalize_properties( $client->get_properties() );
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 400 );
		}
		Sync::reset_initialized( 'beds24' );
		return new \WP_REST_Response(
			array(
				'ok'         => true,
				'properties' => $properties,
			)
		);
	}

	public static function beds24_disconnect(): \WP_REST_Response {
		Beds24Client::from_settings()->disconnect();
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	public static function beds24_properties() {
		try {
			$adapter = Beds24Adapter::make();
			$api     = $adapter->api();
			return new \WP_REST_Response( array( 'properties' => self::normalize_properties( $api->get_properties() ) ) );
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 502 );
		}
	}

	public static function beds24_verify( \WP_REST_Request $req ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$write = filter_var( $req->get_param( 'write' ), FILTER_VALIDATE_BOOLEAN );
		try {
			$result = ( new Beds24Verifier( Beds24Adapter::make() ) )->run( $write );
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 502 );
		}
		Log::info( 'beds24', 'Verifica del collegamento', $result['summary'] + array( 'write' => $write ) );
		return new \WP_REST_Response( array( 'ok' => true, 'verify' => $result ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $props
	 * @return array<int,array{id:string,name:string,rooms:array<int,array{id:string,name:string}>}>
	 */
	public static function normalize_properties( array $props ): array {
		$out = array();
		foreach ( $props as $p ) {
			$rooms = array();
			foreach ( (array) ( $p['roomTypes'] ?? $p['rooms'] ?? array() ) as $r ) {
				if ( isset( $r['id'] ) ) {
					$rooms[] = array(
						'id'   => (string) $r['id'],
						'name' => (string) ( $r['name'] ?? ( 'Camera ' . $r['id'] ) ),
					);
				}
			}
			$out[] = array(
				'id'    => (string) ( $p['id'] ?? '' ),
				'name'  => (string) ( $p['name'] ?? '' ),
				'rooms' => $rooms,
			);
		}
		return $out;
	}

	public static function test( \WP_REST_Request $req ) {
		$service = (string) $req['service'];
		try {
			switch ( $service ) {
				case 'beds24':
					$adapter = Beds24Adapter::make();
					if ( $adapter->is_simulated() ) {
						return self::ok( 'Simulazione attiva: nessuna chiamata a Beds24.' );
					}
					if ( ! $adapter->api()->is_connected() ) {
						return self::error( 'Beds24 non è collegato: inserisci un codice invito.' );
					}
					$props = self::normalize_properties( $adapter->api()->get_properties() );
					$rooms = array_sum( array_map( static fn( $p ) => count( $p['rooms'] ), $props ) );
					return self::ok( sprintf( 'Connessione riuscita: %d strutture, %d camere.', count( $props ), $rooms ) );

				case 'smoobu':
					$list = SmoobuClient::from_settings()->apartments();
					return self::ok( sprintf( 'Connessione riuscita con firma HMAC: %d appartamenti.', count( $list ) ), array( 'apartments' => $list ) );

				case 'ha':
					$r = HomeAssistant::send( 'test', null );
					return $r['ok'] ? self::ok( 'Home Assistant ha ricevuto il messaggio di prova.' ) : self::error( 'Invio non riuscito: ' . $r['message'], 502 );

				case 'ical':
					$feeds = (array) Settings::get( 'ical.feeds', array() );
					if ( ! $feeds ) {
						return self::error( 'Nessun calendario iCal impostato.' );
					}
					$lines = array();
					foreach ( $feeds as $f ) {
						$r = wp_safe_remote_get( (string) $f['url'], array( 'timeout' => 20 ) );
						if ( is_wp_error( $r ) || wp_remote_retrieve_response_code( $r ) >= 400 ) {
							$lines[] = sprintf( '%s: non raggiungibile', $f['label'] ?: $f['channel'] );
							continue;
						}
						$lines[] = sprintf( '%s: %d eventi', $f['label'] ?: $f['channel'], count( ICal::parse( (string) wp_remote_retrieve_body( $r ) ) ) );
					}
					return self::ok( implode( ' · ', $lines ) );
			}
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 502 );
		}
		return self::error( 'Servizio sconosciuto.' );
	}

	/**
	 * @param array<string,mixed> $extra
	 */
	private static function ok( string $message, array $extra = array() ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $message ) + $extra );
	}

	public static function smoobu_apartments() {
		try {
			return new \WP_REST_Response( array( 'apartments' => SmoobuClient::from_settings()->apartments() ) );
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 502 );
		}
	}

	public static function import_smoobu( \WP_REST_Request $req ) {
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) || $to <= $from ) {
			return self::error( 'Date non valide.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		try {
			$stats = SmoobuImporter::run( $from, $to, filter_var( $req->get_param( 'include_future' ), FILTER_VALIDATE_BOOLEAN ) );
		} catch ( \Throwable $e ) {
			Log::error( 'smoobu', 'Import non riuscito: ' . $e->getMessage() );
			return self::error( $e->getMessage(), 502 );
		}
		return new \WP_REST_Response( array( 'ok' => true ) + $stats );
	}

	public static function purge_simulated(): \WP_REST_Response {
		$b = Bookings::purge_simulated();
		$r = Rates::purge_simulated();
		Beds24Simulator::reset();
		Sync::reset_initialized( 'beds24' );
		Log::info( 'admin', 'Dati di simulazione cancellati', array( 'bookings' => $b, 'rates' => $r ) );
		return new \WP_REST_Response(
			array(
				'ok'       => true,
				'bookings' => $b,
				'rates'    => $r,
			)
		);
	}

	public static function regenerate_ha_token(): \WP_REST_Response {
		$token = Installer::random_key( 40 );
		Secrets::set( 'ha_token', $token );
		Log::info( 'admin', 'Token Home Assistant rigenerato' );
		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'token' => $token,
			)
		);
	}
}
