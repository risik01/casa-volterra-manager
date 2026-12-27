<?php
namespace CVM\Channels;

use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Finto Beds24 con la stessa interfaccia del client vero. Genera prenotazioni e
 * prezzi plausibili, stabili nel tempo (ancorati alla data di prima attivazione),
 * così calendario, API e Home Assistant si provano prima di aprire l'account.
 * I blocchi e i prezzi impostati dall'interfaccia vengono ricordati.
 */
final class Beds24Simulator {

	private const ANCHOR_OPTION = 'cvm_sim_anchor';
	private const EXTRA_OPTION  = 'cvm_sim_extra';
	public const RATES_OPTION  = 'cvm_sim_rates';
	public const ROOM_ID        = '900001';
	public const PROPERTY_ID    = '90001';

	public float $credits_used = 0.0;

	/** @var array<string,mixed> */
	public array $limits = array();

	public function is_connected(): bool {
		return true;
	}

	/**
	 * @return array<mixed>
	 */
	public function get_auth_details(): array {
		$this->spend( 1 );
		return array(
			'validToken' => true,
			'token'      => array(
				'scopes' => array( 'read:bookings', 'write:bookings', 'read:bookings-personal', 'read:bookings-financial', 'read:inventory', 'write:inventory', 'read:properties' ),
			),
		);
	}

	/**
	 * Imita gli header dei crediti di Beds24.
	 */
	private function spend( float $cost ): void {
		$this->credits_used += $cost;
		$this->limits        = array(
			'remaining' => max( 0, 100 - $this->credits_used ),
			'resets_in' => 300,
			'cost'      => $cost,
			'at'        => time(),
		);
	}

	private static function anchor(): string {
		$a = get_option( self::ANCHOR_OPTION );
		if ( ! is_string( $a ) || ! Util::is_date( $a ) ) {
			$a = Util::today();
			update_option( self::ANCHOR_OPTION, $a, false );
		}
		return $a;
	}

	public static function reset(): void {
		delete_option( self::ANCHOR_OPTION );
		delete_option( self::EXTRA_OPTION );
		delete_option( self::RATES_OPTION );
	}

	/**
	 * Prenotazioni generate in modo deterministico da 60 giorni prima a 330 dopo l'ancora.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function generated(): array {
		$anchor = self::anchor();
		mt_srand( crc32( 'cvm-sim|' . $anchor ) );

		$channels = array( 'Airbnb', 'Booking.com', 'Airbnb', 'Vrbo', 'Direct', 'Booking.com', 'Airbnb', 'Booking.com', 'black' );
		$guests   = array(
			array( 'Emma', 'Schneider', 'de', 'DE' ),
			array( 'Lucas', 'Martin', 'fr', 'FR' ),
			array( 'Sarah', 'Johnson', 'en', 'US' ),
			array( 'Giulia', 'Bianchi', 'it', 'IT' ),
			array( 'Oliver', 'Smith', 'en', 'GB' ),
			array( 'Sofia', 'García', 'es', 'ES' ),
			array( 'Lars', 'Jensen', 'da', 'DK' ),
			array( 'Anna', 'Kowalska', 'pl', 'PL' ),
			array( 'Marco', 'Rossi', 'it', 'IT' ),
			array( 'Hannah', 'de Vries', 'nl', 'NL' ),
			array( 'Ethan', 'Brown', 'en', 'AU' ),
			array( 'Chloé', 'Dubois', 'fr', 'BE' ),
		);

		$out    = array();
		$day    = Util::add_days( $anchor, -60 );
		$end    = Util::add_days( $anchor, 330 );
		$id     = 70000000;
		$i      = 0;
		while ( $day < $end ) {
			$day    = Util::add_days( $day, mt_rand( 0, 4 ) + ( mt_rand( 0, 9 ) < 2 ? mt_rand( 3, 8 ) : 0 ) );
			$nights = mt_rand( 2, 6 );
			$dep    = Util::add_days( $day, $nights );
			$ch     = $channels[ $i % count( $channels ) ];
			$g      = $guests[ mt_rand( 0, count( $guests ) - 1 ) ];
			$adults = mt_rand( 1, 4 );
			$kids   = $adults < 4 && mt_rand( 0, 3 ) === 0 ? 1 : 0;
			$total  = 0.0;
			for ( $d = $day; $d < $dep; $d = Util::add_days( $d, 1 ) ) {
				$total += self::base_price( $d );
			}
			$booked = Util::add_days( $day, -mt_rand( 3, 120 ) );
			$row    = array(
				'id'           => $id++,
				'propertyId'   => (int) self::PROPERTY_ID,
				'roomId'       => (int) self::ROOM_ID,
				'status'       => 'black' === $ch ? 'black' : ( mt_rand( 0, 14 ) === 0 ? 'cancelled' : 'confirmed' ),
				'arrival'      => $day,
				'departure'    => $dep,
				'numAdult'     => 'black' === $ch ? 0 : $adults,
				'numChild'     => 'black' === $ch ? 0 : $kids,
				'firstName'    => 'black' === $ch ? '' : $g[0],
				'lastName'     => 'black' === $ch ? 'Manutenzione' : $g[1],
				'email'        => 'black' === $ch ? '' : strtolower( remove_accents( $g[0] ) ) . '.' . $id . '@example.com',
				'phone'        => 'black' === $ch ? '' : '+39 333 ' . mt_rand( 1000000, 9999999 ),
				'country2'     => $g[3],
				'lang'         => $g[2],
				'arrivalTime'  => 'black' === $ch ? '' : sprintf( '%02d:00', mt_rand( 14, 20 ) ),
				'price'        => 'black' === $ch ? 0 : round( $total, 2 ),
				'commission'   => 'black' === $ch ? 0 : round( $total * ( 'Direct' === $ch ? 0 : ( 'Airbnb' === $ch ? 0.155 : 0.17 ) ), 2 ),
				'channel'      => 'black' === $ch ? '' : strtolower( str_replace( '.com', '', $ch ) ),
				'apiSource'    => 'black' === $ch ? '' : $ch,
				'apiReference' => 'Airbnb' === $ch ? 'HM' . strtoupper( substr( md5( (string) $id ), 0, 8 ) ) : ( 'Booking.com' === $ch ? (string) mt_rand( 1000000000, 9999999999 ) : '' ),
				'bookingTime'  => $booked . 'T' . sprintf( '%02d:%02d:00Z', mt_rand( 7, 22 ), mt_rand( 0, 59 ) ),
				'comments'     => mt_rand( 0, 4 ) === 0 ? 'Arriviamo in auto, c\'è un parcheggio vicino?' : '',
			);
			$out[] = $row;
			$day   = $dep;
			++$i;
		}
		mt_srand();
		return $out;
	}

	public static function base_price( string $day ): float {
		$ts    = strtotime( $day . ' 12:00:00 UTC' );
		$dow   = (int) gmdate( 'N', $ts );
		$month = (int) gmdate( 'n', $ts );
		$md    = gmdate( 'md', $ts );
		$base  = in_array( $dow, array( 5, 6 ), true ) ? 135.0 : ( 7 === $dow ? 120.0 : 110.0 );
		$mult  = match ( true ) {
			in_array( $month, array( 7, 8 ), true ) => 1.35,
			in_array( $month, array( 6, 9 ), true ) => 1.15,
			in_array( $month, array( 4, 5, 10 ), true ) => 1.05,
			default => 0.85,
		};
		if ( $md >= '1222' || $md <= '0106' ) {
			$mult += 0.25;
		}
		return round( $base * $mult / 5 ) * 5;
	}

	/**
	 * @param array<string,mixed> $query
	 * @return array{items:array<int,array<string,mixed>>,complete:bool}
	 */
	public function get_bookings( array $query ): array {
		$this->spend( 1 );
		$from  = (string) ( $query['departureFrom'] ?? '0000-00-00' );
		$to    = (string) ( $query['arrivalTo'] ?? '9999-12-31' );
		$extra = get_option( self::EXTRA_OPTION, array() );
		$all   = array_merge( self::generated(), is_array( $extra ) ? array_values( $extra ) : array() );
		$items = array_values(
			array_filter(
				$all,
				static fn( $b ) => $b['departure'] > $from && $b['arrival'] <= $to
			)
		);
		return array(
			'items'    => $items,
			'complete' => true,
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_calendar( string $room_id, string $start, string $end ): array {
		$this->spend( 1 );
		$booked = array();
		foreach ( $this->get_bookings( array( 'departureFrom' => $start, 'arrivalTo' => $end ) )['items'] as $b ) {
			if ( 'cancelled' === $b['status'] ) {
				continue;
			}
			for ( $d = $b['arrival']; $d < $b['departure']; $d = Util::add_days( $d, 1 ) ) {
				$booked[ $d ] = true;
			}
		}
		$overrides = get_option( self::RATES_OPTION, array() );
		$overrides = is_array( $overrides ) ? $overrides : array();
		$calendar  = array();
		for ( $d = $start; $d <= $end; $d = Util::add_days( $d, 1 ) ) {
			$month      = (int) substr( $d, 5, 2 );
			$o     = $overrides[ $d ] ?? array();
			$entry = array(
				'from'     => $d,
				'to'       => $d,
				'price1'   => $o['price1'] ?? self::base_price( $d ),
				'minStay'  => $o['minStay'] ?? ( in_array( $month, array( 7, 8 ), true ) ? 3 : 2 ),
				'numAvail' => isset( $booked[ $d ] ) ? 0 : 1,
			);
			foreach ( $o as $k => $v ) {
				if ( preg_match( '/^price(\d+)$/', (string) $k ) && 'price1' !== $k ) {
					$entry[ $k ] = $v;
				}
			}
			$calendar[] = $entry;
		}
		return array(
			array(
				'roomId'   => (int) $room_id,
				'calendar' => $calendar,
			),
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_overrides( string $room_id, string $start, string $end ): array {
		$this->spend( 1 );
		$overrides = get_option( self::RATES_OPTION, array() );
		$overrides = is_array( $overrides ) ? $overrides : array();
		$calendar  = array();
		for ( $d = $start; $d <= $end; $d = Util::add_days( $d, 1 ) ) {
			$calendar[] = array(
				'from'     => $d,
				'to'       => $d,
				'override' => (string) ( $overrides[ $d ]['override'] ?? 'none' ),
			);
		}
		return array(
			array(
				'roomId'   => (int) $room_id,
				'calendar' => $calendar,
			),
		);
	}

	/**
	 * @return array<string,bool>
	 */
	public function get_availability( string $room_id, string $start, string $end ): array {
		$out = array();
		foreach ( $this->get_calendar( $room_id, $start, $end )[0]['calendar'] as $e ) {
			$out[ $e['from'] ] = $e['numAvail'] > 0;
		}
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $calendar
	 * @return array<string,mixed>
	 */
	public function set_calendar( string $room_id, array $calendar ): array {
		$this->spend( 1 );
		$overrides = get_option( self::RATES_OPTION, array() );
		$overrides = is_array( $overrides ) ? $overrides : array();
		foreach ( $calendar as $entry ) {
			$from = (string) ( $entry['from'] ?? '' );
			$to   = (string) ( $entry['to'] ?? $from );
			if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) ) {
				continue;
			}
			for ( $d = $from; $d <= $to; $d = Util::add_days( $d, 1 ) ) {
				foreach ( $entry as $k => $v ) {
					if ( 'minStay' === $k || 'override' === $k || preg_match( '/^price\d+$/', (string) $k ) ) {
						$overrides[ $d ][ $k ] = $v;
					}
				}
			}
		}
		update_option( self::RATES_OPTION, $overrides, false );
		return array(
			'success'  => true,
			'modified' => array( 'roomId' => (int) $room_id ),
		);
	}

	/**
	 * @param array<string,mixed> $booking
	 * @return array<string,mixed>
	 */
	public function save_booking( array $booking ): array {
		$this->spend( 1 );
		$extra = get_option( self::EXTRA_OPTION, array() );
		$extra = is_array( $extra ) ? $extra : array();
		if ( ! empty( $booking['id'] ) ) {
			$key = 'b' . $booking['id'];
			if ( isset( $extra[ $key ] ) ) {
				$extra[ $key ] = array_merge( $extra[ $key ], $booking );
				update_option( self::EXTRA_OPTION, $extra, false );
			}
			return array(
				'success'  => true,
				'modified' => array( 'id' => $booking['id'] ),
			);
		}
		$id            = 80000000 + count( $extra ) + 1;
		$booking['id'] = $id;
		$booking      += array(
			'propertyId' => (int) self::PROPERTY_ID,
			'status'     => 'confirmed',
		);
		$extra[ 'b' . $id ] = $booking;
		update_option( self::EXTRA_OPTION, $extra, false );
		return array(
			'success' => true,
			'new'     => array( 'id' => $id ),
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_properties(): array {
		$this->spend( 1 );
		return array(
			array(
				'id'        => (int) self::PROPERTY_ID,
				'name'      => 'Casa Volterra (simulazione)',
				'roomTypes' => array(
					array(
						'id'   => (int) self::ROOM_ID,
						'name' => 'Appartamento',
					),
				),
			),
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function get_price_rules(): array {
		$p                                  = $this->get_properties();
		$p[0]['roomTypes'][0]['id']         = (string) \CVM\Settings::get( 'beds24.room_id', '' );
		$p[0]['roomTypes'][0]['priceRules'] = array_values( (array) get_option( 'cvm_sim_price_rules', array() ) );
		return $p;
	}

	/** @param array<int,array<string,mixed>> $rules @return array<string,mixed> */
	public function set_price_rules( int $property, int $room, array $rules ): array {
		$this->spend( 1 );
		update_option( 'cvm_sim_price_rules', array_column( $rules, null, 'id' ) + (array) get_option( 'cvm_sim_price_rules', array() ), false );
		return array( 'success' => true );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_messages( string $booking_id ): array {
		$this->spend( 1 );
		return array();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function booking_messages( string $booking_id, int $max_age ): array {
		return array_values( array_filter( $this->list_messages( '', $max_age ), static fn( $m ) => (string) $m['bookingId'] === $booking_id ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function send_message( string $booking_id, string $message ): array {
		return array( 'success' => true );
	}

	/**
	 * Un messaggio di prova per le prime prenotazioni dai portali.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_messages( string $property_id, int $max_age ): array {
		$this->spend( 1 );
		$texts = array( 'Hi! Is there parking close to the apartment?', 'Buongiorno, a che ora possiamo arrivare?' );
		$out   = array();
		foreach ( $this->get_bookings( array( 'departureFrom' => Util::today(), 'arrivalTo' => Util::add_days( Util::today(), 120 ) ) )['items'] as $b ) {
			if ( ! in_array( $b['status'], array( 'confirmed', 'new' ), true ) || count( $out ) >= count( $texts ) ) {
				continue;
			}
			$out[] = array(
				'id'        => 900000 + count( $out ),
				'bookingId' => $b['id'],
				'message'   => $texts[ count( $out ) ],
				'source'    => 'guest',
				'read'      => false,
				'time'      => gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS * ( 1 + count( $out ) ) ),
			);
		}
		return $out;
	}

	/**
	 * @param string[] $ids
	 */
	public function mark_messages_read( array $ids ): void {
	}
}
