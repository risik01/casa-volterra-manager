<?php
namespace CVM\Pricing;

use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Festività italiane come eventi fissi: si calcolano, non si salvano.
 * Ogni festa include la notte prima (si dorme lì la vigilia).
 */
final class Holidays {

	public static function easter( int $year ): string {
		// Algoritmo di Gauss (anonimo gregoriano).
		$a = $year % 19;
		$b = intdiv( $year, 100 );
		$c = $year % 100;
		$d = intdiv( $b, 4 );
		$e = $b % 4;
		$f = intdiv( $b + 8, 25 );
		$g = intdiv( $b - $f + 1, 3 );
		$h = ( 19 * $a + $b - $d - $g + 15 ) % 30;
		$i = intdiv( $c, 4 );
		$k = $c % 4;
		$l = ( 32 + 2 * $e + 2 * $i - $h - $k ) % 7;
		$m = intdiv( $a + 11 * $h + 22 * $l, 451 );
		$month = intdiv( $h + $l - 7 * $m + 114, 31 );
		$day   = ( ( $h + $l - 7 * $m + 114 ) % 31 ) + 1;
		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	/**
	 * @return array<int,array{name:string,start:string,end:string}>
	 */
	public static function for_year( int $y ): array {
		$easter = self::easter( $y );
		$fixed  = array(
			array( 'Capodanno', "{$y}-01-01", "{$y}-01-01" ),
			array( 'Epifania', "{$y}-01-06", "{$y}-01-06" ),
			array( 'Festa della Liberazione', "{$y}-04-25", "{$y}-04-25" ),
			array( 'Festa del Lavoro', "{$y}-05-01", "{$y}-05-01" ),
			array( 'Festa della Repubblica', "{$y}-06-02", "{$y}-06-02" ),
			array( 'Ferragosto', "{$y}-08-15", "{$y}-08-15" ),
			array( 'Ognissanti', "{$y}-11-01", "{$y}-11-01" ),
			array( 'Immacolata', "{$y}-12-08", "{$y}-12-08" ),
			array( 'Natale e Santo Stefano', "{$y}-12-25", "{$y}-12-26" ),
			array( 'Pasqua e Pasquetta', Util::add_days( $easter, -1 ), Util::add_days( $easter, 1 ) ),
		);
		$out = array();
		foreach ( $fixed as [ $name, $start, $end ] ) {
			$out[] = array(
				'name'  => $name,
				'start' => Util::add_days( $start, -1 ),
				'end'   => $end,
			);
		}
		return $out;
	}

	/**
	 * Festività che toccano l'intervallo [from, to], come eventi.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function between( string $from, string $to ): array {
		if ( ! Settings::get( 'pricing.holidays_enabled', true ) ) {
			return array();
		}
		$out = array();
		for ( $y = (int) substr( $from, 0, 4 ) - 1; $y <= (int) substr( $to, 0, 4 ); $y++ ) {
			foreach ( self::for_year( $y ) as $h ) {
				if ( $h['end'] < $from || $h['start'] > $to ) {
					continue;
				}
				$out[] = array(
					'id'         => 'h' . md5( $h['name'] . $h['start'] ),
					'name'       => $h['name'],
					'start_date' => $h['start'],
					'end_date'   => $h['end'],
					'category'   => 'festivo',
					'impact'     => (float) Settings::get( 'pricing.cat_festivo_impact', 15 ),
					'min_stay'   => (int) Settings::get( 'pricing.cat_festivo_min_stay', 2 ),
					'status'     => 'confirmed',
					'source'     => 'holiday',
				);
			}
		}
		return $out;
	}
}
