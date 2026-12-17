<?php
namespace CVM\Pricing;

use CVM\Modules;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Un prezzo diverso per ogni portale.
 *
 * Il prezzo base (calendario, pricing dinamico) va nel prezzo giornaliero di Beds24
 * scelto in Collegamenti; ogni portale con "prezzo dedicato" riceve il suo in un altro
 * prezzo giornaliero (2, 3, 4…), collegato in Beds24 solo a quel portale:
 *
 *   portale = arrotonda( base × (1 + ricarico) [÷ (1 − commissione)] + ritocco ), tra minimo e massimo
 */
final class ChannelPricing {

	public static function enabled(): bool {
		return Modules::enabled( 'pricing' );
	}

	public static function base_slot(): int {
		return max( 1, min( 16, (int) Settings::get( 'beds24.price_slot', 1 ) ) );
	}

	/**
	 * Regole dei portali con prezzo dedicato.
	 *
	 * @return array<string,array{slot:int,markup:float,fixed:float,compensate:bool,commission:float,min:float,max:float,label:string}>
	 */
	public static function rules(): array {
		if ( ! self::enabled() ) {
			return array();
		}
		$out  = array();
		$used = array( self::base_slot() => true );
		foreach ( Settings::ota_channels() as $ch ) {
			if ( ! Settings::get( "channels.{$ch}.own_price", false ) ) {
				continue;
			}
			$slot = (int) Settings::get( "channels.{$ch}.price_slot", 2 );
			if ( isset( $used[ $slot ] ) ) {
				continue; // Lo stesso prezzo giornaliero non può servire due canali.
			}
			$used[ $slot ] = true;
			$out[ $ch ]    = array(
				'slot'       => $slot,
				'markup'     => (float) Settings::get( "channels.{$ch}.markup", 0 ),
				'fixed'      => (float) Settings::get( "channels.{$ch}.fixed", 0 ),
				'compensate' => (bool) Settings::get( "channels.{$ch}.compensate", false ),
				'commission' => (float) Settings::get( "channels.{$ch}.commission", 0 ),
				'min'        => (float) Settings::get( "channels.{$ch}.min_price", 0 ),
				'max'        => (float) Settings::get( "channels.{$ch}.max_price", 0 ),
				'label'      => (string) Settings::get( "channels.{$ch}.label", $ch ),
			);
		}
		return $out;
	}

	/**
	 * Problemi di configurazione da mostrare (stesso prezzo giornaliero per due canali).
	 *
	 * @return string[]
	 */
	public static function conflicts(): array {
		$seen = array( self::base_slot() => 'prezzo base' );
		$out  = array();
		foreach ( Settings::ota_channels() as $ch ) {
			if ( ! Settings::get( "channels.{$ch}.own_price", false ) ) {
				continue;
			}
			$slot  = (int) Settings::get( "channels.{$ch}.price_slot", 2 );
			$label = (string) Settings::get( "channels.{$ch}.label", $ch );
			if ( isset( $seen[ $slot ] ) ) {
				$out[] = sprintf( '%s usa il prezzo giornaliero %d, già usato da %s: non riceve un prezzo dedicato finché non ne scegli un altro.', $label, $slot, $seen[ $slot ] );
			} else {
				$seen[ $slot ] = $label;
			}
		}
		return $out;
	}

	/**
	 * @param array{markup:float,fixed:float,compensate:bool,commission:float,min:float,max:float} $rule
	 */
	public static function price( float $base, array $rule ): float {
		$p = $base * ( 1 + $rule['markup'] / 100 );
		if ( $rule['compensate'] && $rule['commission'] > 0 && $rule['commission'] < 60 ) {
			$p = $p / ( 1 - $rule['commission'] / 100 );
		}
		$p += $rule['fixed'];
		// Per i portali si arrotonda sempre per eccesso: il ricarico e la commissione non si perdono.
		$p = self::round_up( $p );
		if ( $rule['min'] > 0 ) {
			$p = max( $p, $rule['min'] );
		}
		if ( $rule['max'] > 0 ) {
			$p = min( $p, $rule['max'] );
		}
		return round( max( 1.0, $p ), 2 );
	}

	/**
	 * Prezzo per ogni portale con prezzo dedicato, a partire dal base.
	 *
	 * @return array<string,float> canale → prezzo
	 */
	public static function prices_for( float $base ): array {
		$out = array();
		foreach ( self::rules() as $ch => $rule ) {
			$out[ $ch ] = self::price( $base, $rule );
		}
		return $out;
	}

	/**
	 * Valori dei prezzi giornalieri Beds24 per un prezzo base: ["price2" => 138, …].
	 *
	 * @return array<string,float>
	 */
	public static function slots_for( float $base ): array {
		$out = array();
		foreach ( self::rules() as $rule ) {
			$out[ 'price' . $rule['slot'] ] = self::price( $base, $rule );
		}
		return $out;
	}

	/**
	 * Impronta di quanto va inviato per un giorno: cambia se cambia il prezzo, il minimo o le regole.
	 */
	public static function hash( ?float $price, ?int $min_stay ): string {
		$slots = null === $price ? array() : array( 'price' . self::base_slot() => round( $price, 2 ) ) + self::slots_for( $price );
		ksort( $slots );
		return md5( (string) wp_json_encode( array( $slots, $min_stay ) ) );
	}

	/**
	 * Arrotondamento comune a prezzo base e portali.
	 */
	public static function round( float $p, ?string $mode = null ): float {
		$mode = $mode ?? (string) Settings::get( 'pricing.rounding', 'int' );
		switch ( $mode ) {
			case 'int':
				return (float) round( $p );
			case 'five':
				return (float) ( round( $p / 5 ) * 5 );
			case 'nine':
				// Alla cifra che finisce per 9 più vicina, senza scendere di oltre 5 euro.
				$up = ceil( ( $p + 1 ) / 10 ) * 10 - 1;
				return (float) ( $up - $p > 5 ? $up - 10 : $up );
			default:
				return round( $p, 2 );
		}
	}

	/** Arrotondamento per eccesso, con lo stesso stile scelto per i prezzi. */
	public static function round_up( float $p, ?string $mode = null ): float {
		$mode = $mode ?? (string) Settings::get( 'pricing.rounding', 'int' );
		switch ( $mode ) {
			case 'int':
				return (float) ceil( $p - 0.005 );
			case 'five':
				return (float) ( ceil( ( $p - 0.005 ) / 5 ) * 5 );
			case 'nine':
				return (float) ( ceil( ( $p + 1 - 0.005 ) / 10 ) * 10 - 1 );
			default:
				return ceil( $p * 100 - 0.001 ) / 100;
		}
	}

	/**
	 * Arrotonda restando tra $lo e $hi: se l'arrotondamento esce dai limiti prova il gradino sotto o sopra,
	 * e se nessun valore "tondo" ci sta tiene il prezzo senza arrotondare.
	 */
	public static function round_within( float $p, float $lo, float $hi, ?string $mode = null ): float {
		$mode = $mode ?? (string) Settings::get( 'pricing.rounding', 'int' );
		$r    = self::round( $p, $mode );
		if ( $r >= $lo - 0.001 && $r <= $hi + 0.001 ) {
			return $r;
		}
		$step = array( 'int' => 1, 'five' => 5, 'nine' => 10 )[ $mode ] ?? 0;
		if ( $step > 0 ) {
			$alt = $r > $hi ? $r - $step : $r + $step;
			if ( $alt >= $lo - 0.001 && $alt <= $hi + 0.001 ) {
				return $alt;
			}
		}
		return round( min( max( $p, $lo ), $hi ), 2 );
	}
}
