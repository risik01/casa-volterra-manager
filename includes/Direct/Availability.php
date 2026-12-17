<?php
namespace CVM\Direct;

use CVM\Repo\Bookings;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Disponibilità e prezzi per il sito.
 *
 * Una notte è libera se nessuna prenotazione, blocco o pagamento in corso la occupa
 * e se Beds24 non la dà chiusa. Il prezzo diretto è il prezzo base letto da Beds24
 * meno lo sconto per chi prenota diretto.
 */
final class Availability {

	public const MAX_RANGE = 430;

	/**
	 * Notti occupate nell'intervallo [from, to).
	 *
	 * @return array<string,bool>
	 */
	public static function occupied( string $from, string $to, int $exclude_id = 0 ): array {
		$busy = array();
		foreach ( Bookings::in_range( $from, $to ) as $b ) {
			if ( (int) $b['id'] === $exclude_id || ! in_array( $b['status'], Bookings::OCCUPYING, true ) ) {
				continue;
			}
			for ( $d = max( $b['arrival'], $from ); $d < $b['departure'] && $d < $to; $d = Util::add_days( $d, 1 ) ) {
				$busy[ $d ] = true;
			}
		}
		return $busy;
	}

	public static function direct_price( ?float $base ): ?float {
		if ( null === $base || $base <= 0 ) {
			$fallback = (float) Settings::get( 'direct.fallback_price', 0 );
			return $fallback > 0 ? $fallback : null;
		}
		$discount = max( 0.0, min( 50.0, (float) Settings::get( 'direct.discount_pct', 5 ) ) );
		return round( $base * ( 1 - $discount / 100 ), 2 );
	}

	/**
	 * Primo giorno di arrivo prenotabile online, tenendo conto dell'anticipo e dell'orario limite.
	 */
	public static function first_arrival( ?int $now = null ): string {
		$now     = $now ?? time();
		$today   = wp_date( 'Y-m-d', $now );
		$advance = max( 0, (int) Settings::get( 'direct.min_advance_days', 0 ) );
		if ( $advance > 0 ) {
			return Util::add_days( $today, $advance );
		}
		$cutoff = (string) Settings::get( 'direct.same_day_cutoff', '12:00' );
		return wp_date( 'H:i', $now ) < $cutoff ? $today : Util::add_days( $today, 1 );
	}

	public static function last_arrival( ?int $now = null ): string {
		$today = wp_date( 'Y-m-d', $now ?? time() );
		return Util::add_days( $today, max( 30, (int) Settings::get( 'direct.max_advance_days', 540 ) ) );
	}

	/**
	 * Giorni dell'intervallo [from, to] con: n (notte libera), p (prezzo diretto),
	 * ms (minimo per chi arriva quel giorno), a (si può arrivare), d (si può partire).
	 *
	 * @return array<string,array{n:bool,p:?float,ms:int,a:bool,d:bool}>
	 */
	public static function days( string $from, string $to, ?int $now = null ): array {
		Service::expire_holds();
		$rates     = Rates::range( 1, $from, Util::add_days( $to, 1 ) );
		$busy      = self::occupied( $from, Util::add_days( $to, 1 ) );
		$first     = self::first_arrival( $now );
		$last      = self::last_arrival( $now );
		$arr_days  = array_map( 'strval', (array) Settings::get( 'direct.arrival_days', array() ) );
		$dep_days  = array_map( 'strval', (array) Settings::get( 'direct.departure_days', array() ) );
		$min_def   = max( 1, (int) Settings::get( 'direct.min_nights_default', 2 ) );
		$out       = array();
		for ( $d = $from; $d <= $to; $d = Util::add_days( $d, 1 ) ) {
			$r     = $rates[ $d ] ?? array();
			$price = self::direct_price( $r['price'] ?? null );
			$free  = ! isset( $busy[ $d ] ) && false !== ( $r['available'] ?? null ) && null !== $price;
			$dow   = (string) gmdate( 'w', strtotime( $d . ' 12:00:00 UTC' ) );
			$ms    = max( $min_def, (int) ( $r['min_stay'] ?? 0 ) );
			$out[ $d ] = array(
				'n'  => $free,
				'p'  => $price,
				'ms' => $ms,
				'a'  => $free && $d >= $first && $d <= $last && in_array( $dow, $arr_days, true ),
				'd'  => in_array( $dow, $dep_days, true ) && $d > $first,
			);
		}
		return $out;
	}

	/**
	 * Controlla un soggiorno. Restituisce gli errori (codice → valori per il testo).
	 *
	 * @return array{errors:array<int,array{code:string,vars:array<string,mixed>}>,nights:array<string,float>,min_stay:int}
	 */
	public static function check( string $arrival, string $departure, int $exclude_id = 0, ?int $now = null ): array {
		$errors = array();
		$nights = array();
		$add    = static function ( string $code, array $vars = array() ) use ( &$errors ): void {
			$errors[] = array(
				'code' => $code,
				'vars' => $vars,
			);
		};
		if ( ! Util::is_date( $arrival ) || ! Util::is_date( $departure ) || $departure <= $arrival ) {
			$add( 'unavailable' );
			return array(
				'errors'   => $errors,
				'nights'   => array(),
				'min_stay' => 1,
			);
		}
		$n        = Util::nights( $arrival, $departure );
		$max      = max( 1, (int) Settings::get( 'direct.max_nights', 30 ) );
		$rates    = Rates::range( 1, $arrival, $departure );
		$busy     = self::occupied( $arrival, $departure, $exclude_id );
		$min_def  = max( 1, (int) Settings::get( 'direct.min_nights_default', 2 ) );
		$min_stay = max( $min_def, (int) ( $rates[ $arrival ]['min_stay'] ?? 0 ) );

		if ( $arrival < self::first_arrival( $now ) ) {
			$add( 'advance' );
		}
		if ( $arrival > self::last_arrival( $now ) ) {
			$add( 'too_far' );
		}
		$dow_a = (string) gmdate( 'w', strtotime( $arrival . ' 12:00:00 UTC' ) );
		$dow_d = (string) gmdate( 'w', strtotime( $departure . ' 12:00:00 UTC' ) );
		if ( ! in_array( $dow_a, array_map( 'strval', (array) Settings::get( 'direct.arrival_days', array() ) ), true ) ) {
			$add( 'arrival_day' );
		}
		if ( ! in_array( $dow_d, array_map( 'strval', (array) Settings::get( 'direct.departure_days', array() ) ), true ) ) {
			$add( 'departure_day' );
		}
		if ( $n < $min_stay ) {
			$add( 'min_stay', array( 'n' => $min_stay ) );
		}
		if ( $n > $max ) {
			$add( 'max_stay', array( 'n' => $max ) );
		}

		$unavailable = false;
		$no_price    = false;
		for ( $d = $arrival; $d < $departure; $d = Util::add_days( $d, 1 ) ) {
			$r = $rates[ $d ] ?? array();
			if ( isset( $busy[ $d ] ) || false === ( $r['available'] ?? null ) ) {
				$unavailable = true;
			}
			$price = self::direct_price( $r['price'] ?? null );
			if ( null === $price ) {
				$no_price = true;
			} else {
				$nights[ $d ] = $price;
			}
		}
		if ( $unavailable ) {
			$add( 'unavailable' );
		} elseif ( $no_price ) {
			$add( 'no_price' );
		}
		return array(
			'errors'   => $errors,
			'nights'   => $nights,
			'min_stay' => $min_stay,
		);
	}
}
