<?php
namespace CVM\Direct;

use CVM\Pricing\ChannelPricing;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Garanzia: prenotare sul sito costa sempre meno che su ogni portale, pulizie e supplementi compresi.
 * I prezzi dei portali si calcolano da quelli che mandiamo noi, più le regole impostate là (pulizie, sconti, Genius).
 */
final class Guard {

	public const CHANNELS = array( 'airbnb', 'booking', 'vrbo' );

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		$s = array(
			'direct.guard'        => array( 'type' => 'bool', 'default' => true, 'label' => 'Il sito costa sempre meno', 'help' => 'Se un portale costerebbe uguale o meno, il preventivo del sito si abbassa da solo.' ),
			'direct.guard_margin' => array( 'type' => 'float', 'default' => 5.0, 'min' => 0.5, 'max' => 30, 'step' => 0.5, 'unit' => '%', 'label' => 'Almeno quanto in meno', 'help' => 'Rispetto al portale più economico, sul totale con pulizie e supplementi. La tassa di soggiorno è a parte ovunque.' ),
		);
		$f = array(
			'on'         => array( 'type' => 'bool', 'default' => true, 'label' => 'Confronta con questo portale' ),
			'fixed'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 5000, 'unit' => '€ a notte', 'label' => 'Prezzo fisso', 'help' => 'Solo se il portale non riceve i nostri prezzi. 0 = usa quelli del calendario.' ),
			'cleaning'   => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 1000, 'unit' => '€', 'label' => 'Pulizie' ),
			'extra_from' => array( 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 30, 'label' => 'Ospiti compresi' ),
			'extra'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 500, 'unit' => '€ a notte', 'label' => 'Ogni ospite in più' ),
			'd3'         => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 80, 'unit' => '%', 'label' => 'Sconto da 3 notti' ),
			'd5'         => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 80, 'unit' => '%', 'label' => 'Sconto da 5 notti' ),
			'd7'         => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 80, 'unit' => '%', 'label' => 'Sconto da 7 notti' ),
			'last_days'  => array( 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 90, 'unit' => 'giorni prima', 'label' => 'Ultimo minuto: da' ),
			'last'       => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 80, 'unit' => '%', 'label' => 'Ultimo minuto: sconto' ),
			'other'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 80, 'unit' => '%', 'label' => 'Altri sconti', 'help' => 'Per esempio Genius o tariffa cellulare. Se si sommano, scrivi il totale.' ),
		);
		foreach ( self::CHANNELS as $ch ) {
			foreach ( $f as $k => $d ) {
				$s[ "guard.{$ch}_{$k}" ] = $d;
			}
		}
		return $s;
	}

	/**
	 * Quanto pagherebbe l'ospite su ogni portale, senza tassa di soggiorno e senza il costo del servizio che alcuni portali aggiungono.
	 *
	 * @param float[] $base Prezzo base di ogni notte.
	 * @return array<string,float>
	 */
	public static function portals( array $base, string $arrival, int $guests ): array {
		$n   = count( $base );
		$out = array();
		$in  = (int) round( ( strtotime( $arrival . ' UTC' ) - strtotime( Util::today() . ' UTC' ) ) / DAY_IN_SECONDS );
		foreach ( self::CHANNELS as $ch ) {
			$g = static fn( string $k ): float => (float) Settings::get( "guard.{$ch}_{$k}", 0 );
			if ( ! $n || ! Settings::get( "guard.{$ch}_on", true ) ) {
				continue;
			}
			$sum = 0.0;
			foreach ( $base as $p ) {
				$sum += $g( 'fixed' ) > 0 ? $g( 'fixed' ) : ( ChannelPricing::prices_for( (float) $p )[ $ch ] ?? (float) $p );
			}
			$sum += max( 0, $guests - (int) Settings::get( "guard.{$ch}_extra_from", 2 ) ) * $g( 'extra' ) * $n;
			$los  = $n >= 7 && $g( 'd7' ) > 0 ? $g( 'd7' ) : ( $n >= 5 && $g( 'd5' ) > 0 ? $g( 'd5' ) : ( $n >= 3 ? $g( 'd3' ) : 0.0 ) );
			// Nel dubbio gli sconti si sommano tutti: così il confronto è sempre a sfavore del sito.
			$sum       *= ( 1 - $los / 100 ) * ( 1 - ( $g( 'last_days' ) > 0 && $in <= $g( 'last_days' ) ? $g( 'last' ) : 0 ) / 100 ) * ( 1 - $g( 'other' ) / 100 );
			$out[ $ch ] = round( $sum + $g( 'cleaning' ), 2 );
		}
		return $out;
	}

	/** Prezzo base di ogni notte, prima dello sconto del sito. @param float[] $nightly @return float[] */
	public static function base( string $arrival, string $departure, array $nightly ): array {
		$r    = Rates::range( 1, $arrival, $departure );
		$disc = 1 - max( 0.0, min( 50.0, (float) Settings::get( 'direct.discount_pct', 5 ) ) ) / 100;
		$out  = array();
		$i    = 0;
		foreach ( $nightly as $p ) {
			$d     = Util::add_days( $arrival, $i++ );
			$b     = (float) ( $r[ $d ]['price'] ?? 0 );
			$out[] = $b > 0 ? $b : (float) $p / $disc;
		}
		return $out;
	}

	/**
	 * Sconto da aggiungere al preventivo perché resti sotto ogni portale.
	 *
	 * @param float[] $nightly
	 * @return array{off:float,channel:string,portal:float}
	 */
	public static function discount( string $arrival, string $departure, array $nightly, int $guests, float $total ): array {
		$none = array( 'off' => 0.0, 'channel' => '', 'portal' => 0.0 );
		if ( ! Settings::get( 'direct.guard', true ) || ! $nightly || $total <= 0 ) {
			return $none;
		}
		$p = self::portals( self::base( $arrival, $departure, $nightly ), $arrival, $guests );
		if ( ! $p ) {
			return $none;
		}
		asort( $p );
		$min = (float) reset( $p );
		// Si arrotonda per difetto all'euro: mai sopra il limite.
		$max = floor( $min * ( 1 - (float) Settings::get( 'direct.guard_margin', 5 ) / 100 ) );
		return $total > $max ? array( 'off' => round( $total - $max, 2 ), 'channel' => (string) array_key_first( $p ), 'portal' => $min ) : $none;
	}

	/**
	 * Preventivi veri nei prossimi mesi, a confronto con i portali.
	 *
	 * @return array{checked:int,helped:int,bad:int,rows:array<int,array<string,mixed>>}
	 */
	public static function check(): array {
		$out = array( 'checked' => 0, 'helped' => 0, 'bad' => 0, 'rows' => array() );
		$max = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$t   = Util::today();
		for ( $m = 0; $m < 12; $m++ ) {
			foreach ( array( 2, 3, 5, 7 ) as $n ) {
				$from = '';
				for ( $i = 0; $i < 30 && '' === $from; $i++ ) {
					$d    = Util::add_days( $t, 1 + $m * 30 + $i );
					$from = Availability::check( $d, Util::add_days( $d, $n ) )['errors'] ? '' : $d;
				}
				if ( '' === $from ) {
					continue;
				}
				foreach ( array_unique( array( min( 2, $max ), $max ) ) as $g ) {
					$q = Quote::calculate( Quote::input( array( 'arrival' => $from, 'departure' => Util::add_days( $from, $n ), 'adults' => $g ) ), 'it' );
					if ( ! $q['ok'] ) {
						continue;
					}
					$p = self::portals( self::base( $from, $q['departure'], $q['nightly'] ), $from, $g );
					if ( ! $p ) {
						continue;
					}
					$off = -array_sum( array_column( array_filter( $q['lines'], static fn( $l ) => 'guard' === $l['key'] ), 'amount' ) );
					$bad = $q['total'] >= min( $p );
					++$out['checked'];
					$out['helped'] += $off > 0 ? 1 : 0;
					$out['bad']    += $bad ? 1 : 0;
					$out['rows'][]  = array( 'from' => $from, 'nights' => $n, 'guests' => $g, 'site' => $q['total'], 'off' => $off, 'portals' => $p, 'bad' => $bad );
				}
			}
		}
		return $out;
	}
}
