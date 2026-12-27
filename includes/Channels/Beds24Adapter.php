<?php
namespace CVM\Channels;

use CVM\Channels;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Collega il plugin a Beds24 (vero o simulato) e traduce i dati nel formato interno.
 */
final class Beds24Adapter implements ChannelAdapter {

	/** @var Beds24Client|Beds24Simulator */
	private object $api;

	public function __construct( object $api, private bool $simulated ) {
		$this->api = $api;
	}

	public static function make(): self {
		$sim = (bool) Settings::get( 'beds24.simulation', true );
		return new self( $sim ? new Beds24Simulator() : Beds24Client::from_settings(), $sim );
	}

	public function id(): string {
		return 'beds24';
	}

	public function is_simulated(): bool {
		return $this->simulated;
	}

	public function is_ready(): bool {
		if ( $this->simulated ) {
			return true;
		}
		return $this->api->is_connected() && '' !== $this->room_id();
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'rates', 'push_rates', 'blocks', 'messages' ), true );
	}

	/** @return Beds24Client|Beds24Simulator */
	public function api(): object {
		return $this->api;
	}

	public function room_id(): string {
		return $this->simulated ? Beds24Simulator::ROOM_ID : trim( (string) Settings::get( 'beds24.room_id', '' ) );
	}

	public function fetch_bookings( string $from, string $to ): array {
		$query = array(
			'departureFrom' => $from,
			'arrivalTo'     => Util::add_days( $to, -1 ),
			'includeInfoItems' => true, // Qui Booking segna gli ospiti Genius.
		);
		$room = $this->room_id();
		if ( '' !== $room ) {
			$query['roomId'] = $room;
		}
		$res   = $this->api->get_bookings( $query );
		$items = array();
		foreach ( $res['items'] as $b ) {
			$mapped = self::map_booking( $b, $this->simulated );
			if ( null !== $mapped ) {
				$items[] = $mapped;
			}
		}
		return array(
			'items'      => $items,
			'complete'   => (bool) $res['complete'],
			'uid_prefix' => $this->simulated ? 'beds24:sim:' : null,
		);
	}

	/**
	 * Converte una prenotazione Beds24 v2 nel formato interno.
	 *
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>|null
	 */
	public static function map_booking( array $b, bool $simulated = false ): ?array {
		$id = (string) ( $b['id'] ?? $b['bookId'] ?? '' );
		if ( '' === $id ) {
			return null;
		}
		$arrival   = Util::to_date( (string) ( $b['arrival'] ?? $b['firstNight'] ?? '' ) );
		$departure = Util::to_date( (string) ( $b['departure'] ?? '' ) );
		if ( '' === $departure && ! empty( $b['lastNight'] ) ) {
			$last      = Util::to_date( (string) $b['lastNight'] );
			$departure = '' !== $last ? Util::add_days( $last, 1 ) : '';
		}
		if ( '' === $arrival || '' === $departure ) {
			return null;
		}

		$raw_status = strtolower( trim( (string) ( $b['status'] ?? 'confirmed' ) ) );
		$status     = match ( true ) {
			in_array( $raw_status, array( 'cancelled', 'canceled', '0' ), true ) => 'cancelled',
			in_array( $raw_status, array( 'black', 'blocked' ), true ) => 'block',
			in_array( $raw_status, array( 'request', 'inquiry', '3' ), true ) => 'request',
			default => 'confirmed',
		};

		$channel = 'block' === $status ? 'block' : Channels::detect(
			(string) ( $b['channel'] ?? '' ),
			(string) ( $b['apiSource'] ?? '' ),
			(string) ( $b['referer'] ?? '' )
		);
		if ( 'other' === $channel && 'block' !== $status && empty( $b['apiSourceId'] ) && empty( $b['apiSource'] ) && empty( $b['channel'] ) ) {
			// Senza alcuna sorgente esterna è una prenotazione inserita in Beds24 o dal suo booking engine.
			$channel = 'direct';
		}

		$country = (string) ( $b['country2'] ?? '' );
		if ( '' === $country && isset( $b['country'] ) && 2 === strlen( (string) $b['country'] ) ) {
			$country = (string) $b['country'];
		}

		$phone = (string) ( $b['mobile'] ?? '' );
		if ( '' === $phone ) {
			$phone = (string) ( $b['phone'] ?? '' );
		}

		return array(
			'uid'          => 'beds24:' . ( $simulated ? 'sim:' : '' ) . $id,
			'source'       => 'beds24',
			'channel'      => $channel,
			'external_id'  => $id,
			'channel_ref'  => (string) ( $b['apiReference'] ?? $b['apiRef'] ?? '' ),
			'unit_id'      => 1,
			'status'       => $status,
			'arrival'      => $arrival,
			'departure'    => $departure,
			'adults'       => (int) ( $b['numAdult'] ?? 0 ),
			'children'     => (int) ( $b['numChild'] ?? 0 ),
			'first_name'   => (string) ( $b['firstName'] ?? $b['guestFirstName'] ?? '' ),
			'last_name'    => (string) ( $b['lastName'] ?? $b['guestName'] ?? '' ),
			'email'        => (string) ( $b['email'] ?? $b['guestEmail'] ?? '' ),
			'phone'        => $phone,
			'country'      => $country,
			'lang'         => (string) ( $b['lang'] ?? '' ),
			'arrival_time' => (string) ( $b['arrivalTime'] ?? $b['guestArrivalTime'] ?? '' ),
			'total'        => (float) ( $b['price'] ?? 0 ),
			'commission'   => (float) ( $b['commission'] ?? 0 ),
			'currency'     => (string) Settings::get( 'property.currency', 'EUR' ),
			'guest_notes'  => trim( (string) ( $b['comments'] ?? '' ) . "\n" . (string) ( $b['message'] ?? '' ) ),
			'is_simulated' => $simulated,
			'raw'          => $b,
			'booked_at'    => Util::to_mysql_datetime( (string) ( $b['bookingTime'] ?? '' ) ),
		);
	}

	/**
	 * Prezzi, soggiorno minimo e disponibilità per giorno, nell'intervallo [from, to].
	 *
	 * @return array<string,array{price:?float,min_stay:?int,available:?bool}>
	 */
	public function fetch_rates( string $from, string $to ): array {
		$entries = array();
		foreach ( $this->api->get_calendar( $this->room_id(), $from, $to ) as $room ) {
			foreach ( (array) ( $room['calendar'] ?? array() ) as $entry ) {
				$entries[] = $entry;
			}
		}
		return $this->with_availability( $this->fetch_rates_from( $entries, $from, $to ), $from, $to );
	}

	/**
	 * Sostituisce la disponibilità del calendario con quella vera; se la lettura fallisce resta sconosciuta
	 * (decidono le prenotazioni), mai "occupato" per errore.
	 *
	 * @param array<string,array<string,mixed>> $days
	 * @return array<string,array<string,mixed>>
	 */
	public function with_availability( array $days, string $from, string $to ): array {
		try {
			$free = $this->api->get_availability( $this->room_id(), $from, $to );
		} catch ( \Throwable $e ) {
			\CVM\Log::warning( 'beds24', 'Disponibilità non letta: ' . $e->getMessage() );
			$free = array();
		}
		foreach ( $days as $d => $v ) {
			$days[ $d ]['available'] = $free[ $d ] ?? null;
		}
		return $days;
	}

	/**
	 * Converte le voci di calendario Beds24 in valori per giorno.
	 *
	 * @param array<int,array<string,mixed>> $entries
	 * @return array<string,array{price:?float,min_stay:?int,available:?bool}>
	 */
	public function fetch_rates_from( array $entries, string $from, string $to ): array {
		$slot = 'price' . max( 1, min( 16, (int) Settings::get( 'beds24.price_slot', 1 ) ) );
		$out  = array();
		foreach ( $entries as $entry ) {
			$start = Util::to_date( (string) ( $entry['from'] ?? '' ) );
			$end   = Util::to_date( (string) ( $entry['to'] ?? $entry['from'] ?? '' ) );
			if ( '' === $start || '' === $end ) {
				continue;
			}
			for ( $d = max( $start, $from ); $d <= $end && $d <= $to; $d = Util::add_days( $d, 1 ) ) {
				$out[ $d ] = array(
					'price'     => isset( $entry[ $slot ] ) && is_numeric( $entry[ $slot ] ) && (float) $entry[ $slot ] > 0 ? (float) $entry[ $slot ] : null,
					'min_stay'  => isset( $entry['minStay'] ) && is_numeric( $entry['minStay'] ) && (int) $entry['minStay'] > 0 ? (int) $entry['minStay'] : null,
					'available' => isset( $entry['numAvail'] ) ? ( (int) $entry['numAvail'] > 0 ) : null,
				);
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Blocco del calendario di ogni giorno ('' o 'none' = nessuno).
	 *
	 * @return array<string,string>
	 */
	public function fetch_overrides( string $from, string $to ): array {
		$out = array();
		foreach ( $this->api->get_overrides( $this->room_id(), $from, $to ) as $room ) {
			foreach ( (array) ( $room['calendar'] ?? array() ) as $entry ) {
				$start = Util::to_date( (string) ( $entry['from'] ?? '' ) );
				$end   = Util::to_date( (string) ( $entry['to'] ?? $entry['from'] ?? '' ) );
				if ( '' === $start || '' === $end ) {
					continue;
				}
				for ( $d = max( $start, $from ); $d <= $end && $d <= $to; $d = Util::add_days( $d, 1 ) ) {
					$out[ $d ] = is_string( $entry['override'] ?? null ) ? $entry['override'] : '';
				}
			}
		}
		return $out;
	}

	/**
	 * Imposta il blocco del calendario nei giorni indicati, senza toccare prezzi e notti minime.
	 *
	 * @param array<string,string> $days giorno => none | noCheckIn | ...
	 * @return array<string,mixed>
	 */
	public function push_overrides( array $days ): array {
		ksort( $days );
		$entries = array();
		foreach ( $days as $d => $o ) {
			$last = count( $entries ) - 1;
			if ( $last >= 0 && $entries[ $last ]['override'] === $o && Util::add_days( $entries[ $last ]['to'], 1 ) === $d ) {
				$entries[ $last ]['to'] = $d;
				continue;
			}
			$entries[] = array(
				'from'     => $d,
				'to'       => $d,
				'override' => $o,
			);
		}
		return $entries ? $this->api->set_calendar( $this->room_id(), $entries ) : array( 'success' => true );
	}

	/**
	 * Invia prezzi e soggiorno minimo, raggruppando i giorni consecutivi uguali.
	 *
	 * @param array<string,array{price?:?float,min_stay?:?int}> $days
	 * @return array<string,mixed>
	 */
	public function push_rates( array $days ): array {
		// Ogni portale con prezzo dedicato riceve il suo prezzo giornaliero, calcolato dal base.
		foreach ( $days as $d => $v ) {
			if ( isset( $v['price'] ) && null !== $v['price'] ) {
				$days[ $d ]['slots'] = \CVM\Pricing\ChannelPricing::slots_for( (float) $v['price'] );
			}
		}
		$entries = self::group_calendar( $days, 'price' . max( 1, min( 16, (int) Settings::get( 'beds24.price_slot', 1 ) ) ) );
		if ( ! $entries ) {
			return array( 'success' => true );
		}
		return $this->api->set_calendar( $this->room_id(), $entries );
	}

	/**
	 * @param array<string,array{price?:?float,min_stay?:?int}> $days
	 * @return array<int,array<string,mixed>>
	 */
	public static function group_calendar( array $days, string $slot = 'price1' ): array {
		ksort( $days );
		$entries = array();
		$current = null;
		foreach ( $days as $day => $v ) {
			$values = array();
			if ( array_key_exists( 'price', $v ) && null !== $v['price'] ) {
				$values[ $slot ] = round( (float) $v['price'], 2 );
			}
			foreach ( (array) ( $v['slots'] ?? array() ) as $k => $p ) {
				if ( preg_match( '/^price(\d+)$/', (string) $k ) && $k !== $slot ) {
					$values[ $k ] = round( (float) $p, 2 );
				}
			}
			ksort( $values );
			if ( array_key_exists( 'min_stay', $v ) && null !== $v['min_stay'] ) {
				$values['minStay'] = (int) $v['min_stay'];
			}
			if ( ! $values ) {
				continue;
			}
			if ( null !== $current && Util::add_days( $current['to'], 1 ) === $day && array_diff_key( $current, array( 'from' => 1, 'to' => 1 ) ) == $values ) { // phpcs:ignore Universal.Operators.StrictComparisons
				$current['to'] = $day;
				continue;
			}
			if ( null !== $current ) {
				$entries[] = $current;
			}
			$current = array(
				'from' => $day,
				'to'   => $day,
			) + $values;
		}
		if ( null !== $current ) {
			$entries[] = $current;
		}
		return $entries;
	}

	/**
	 * Crea un blocco (prenotazione "black") e ne restituisce l'ID Beds24.
	 */
	public function create_block( string $arrival, string $departure, string $note ): string {
		$res = $this->api->save_booking(
			array(
				'roomId'    => is_numeric( $this->room_id() ) ? (int) $this->room_id() : $this->room_id(),
				'status'    => 'black',
				'arrival'   => $arrival,
				'departure' => $departure,
				'lastName'  => 'Blocco',
				'notes'     => $note,
			)
		);
		$id = (string) ( $res['new']['id'] ?? $res['id'] ?? '' );
		if ( '' === $id ) {
			throw new Beds24Exception( 'Beds24 non ha restituito l\'ID del blocco.' );
		}
		return $id;
	}

	public function cancel_booking( string $external_id ): void {
		$this->api->save_booking(
			array(
				'id'     => is_numeric( $external_id ) ? (int) $external_id : $external_id,
				'status' => 'cancelled',
			)
		);
	}

	/**
	 * @return array<int,array{id:string,booking_id:string,source:string,body:string,read:bool,time:string}>
	 */
	public function fetch_messages( int $max_age ): array {
		return self::map_messages( $this->api->list_messages( (string) Settings::get( 'beds24.property_id', '' ), $max_age ) );
	}

	/**
	 * La conversazione di una sola prenotazione.
	 *
	 * @return array<int,array{id:string,booking_id:string,source:string,body:string,read:bool,time:string}>
	 */
	public function fetch_booking_messages( string $booking_id, int $max_age = 90 ): array {
		return array_values( array_filter( self::map_messages( $this->api->booking_messages( $booking_id, $max_age ) ), static fn( $m ) => $m['booking_id'] === $booking_id ) );
	}

	/**
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array{id:string,booking_id:string,source:string,body:string,read:bool,time:string}>
	 */
	public static function map_messages( array $rows ): array {
		$out = array();
		foreach ( $rows as $m ) {
			$id   = (string) ( $m['id'] ?? '' );
			$body = trim( (string) ( $m['message'] ?? '' ) );
			if ( '' === $body && ! empty( $m['attachmentName'] ) ) {
				$body = '[Allegato: ' . $m['attachmentName'] . ' — aprilo sul portale]';
			}
			if ( '' === $id || '' === $body || empty( $m['bookingId'] ) ) {
				continue;
			}
			$source = (string) ( $m['source'] ?? 'system' );
			$out[]  = array(
				'id'         => $id,
				'booking_id' => (string) $m['bookingId'],
				'source'     => in_array( $source, array( 'guest', 'host', 'system', 'internalNote' ), true ) ? $source : 'system',
				'body'       => $body,
				'read'       => ! empty( $m['read'] ),
				'time'       => Util::to_mysql_datetime( (string) ( $m['time'] ?? '' ) ) ?? Util::now_mysql(),
			);
		}
		usort( $out, static fn( $x, $y ) => strcmp( $x['time'], $y['time'] ) );
		return $out;
	}

	/**
	 * @return string ID del messaggio, se Beds24 lo restituisce.
	 */
	public function send_message( string $booking_id, string $body ): string {
		$r = $this->api->send_message( $booking_id, $body );
		return (string) ( $r['new']['id'] ?? $r['id'] ?? '' );
	}

	/**
	 * @param string[] $ids
	 */
	public function mark_messages_read( array $ids ): void {
		$this->api->mark_messages_read( $ids );
	}
}
