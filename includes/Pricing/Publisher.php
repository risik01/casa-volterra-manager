<?php
namespace CVM\Pricing;

use CVM\Channels\Beds24Adapter;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Unico punto da cui partono prezzi e soggiorni minimi: li salva qui e li manda
 * a Beds24 insieme ai prezzi dedicati di ogni portale.
 */
final class Publisher {

	private static function adapter(): ?Beds24Adapter {
		if ( ! Modules::enabled( 'beds24' ) || ! Settings::get( 'beds24.push_rates', true ) ) {
			return null;
		}
		$a = Beds24Adapter::make();
		return $a->is_ready() ? $a : null;
	}

	/**
	 * @param array<string,array{price?:float|null,min_stay?:int|null}> $days
	 * @param bool|null $lock true = il pricing non tocca più questi giorni, false = li riprende, null = invariato.
	 * @return array{saved:int,pushed:bool,warning:string}
	 */
	public static function publish( array $days, string $source, ?bool $lock = null ): array {
		$adapter   = self::adapter();
		$simulated = Beds24Adapter::make()->is_simulated();
		if ( null !== $lock ) {
			foreach ( $days as $d => $v ) {
				$days[ $d ]['locked'] = $lock;
			}
		}
		$saved = Rates::upsert_many( 1, $days, $source, $simulated );
		if ( ! $adapter ) {
			return array(
				'saved'   => $saved,
				'pushed'  => false,
				'warning' => '',
			);
		}
		// A Beds24 va lo stato completo del giorno (prezzo e minimo), con i prezzi dei portali.
		$full = self::complete( array_keys( $days ) );
		try {
			$adapter->push_rates( $full );
			self::mark_pushed( $full );
			return array(
				'saved'   => $saved,
				'pushed'  => true,
				'warning' => '',
			);
		} catch ( \Throwable $e ) {
			$warn = 'Prezzi salvati qui ma non inviati a Beds24: ' . $e->getMessage();
			Log::error( 'beds24', $warn );
			return array(
				'saved'   => $saved,
				'pushed'  => false,
				'warning' => $warn,
			);
		}
	}

	/**
	 * Valori attuali (dopo il salvataggio) dei giorni indicati.
	 *
	 * @param string[] $dates
	 * @return array<string,array{price:?float,min_stay:?int}>
	 */
	private static function complete( array $dates ): array {
		if ( ! $dates ) {
			return array();
		}
		sort( $dates );
		$rates = Rates::range( 1, $dates[0], Util::add_days( end( $dates ), 1 ) );
		$out   = array();
		foreach ( $dates as $d ) {
			$r         = $rates[ $d ] ?? array();
			$out[ $d ] = array(
				'price'    => $r['price'] ?? null,
				'min_stay' => $r['min_stay'] ?? null,
			);
		}
		return $out;
	}

	/**
	 * @param array<string,array{price:?float,min_stay:?int}> $days
	 */
	private static function mark_pushed( array $days ): void {
		foreach ( $days as $d => $v ) {
			Rates::mark_pushed( 1, $d, ChannelPricing::hash( $v['price'], $v['min_stay'] ) );
		}
	}

	/**
	 * Rimanda a Beds24 i giorni il cui stato non è quello già inviato: prezzi cambiati
	 * in Beds24, regole dei portali modificate, invii falliti.
	 *
	 * @return array{checked:int,pushed:int,error:string}
	 */
	public static function resync( ?string $from = null, ?string $to = null ): array {
		$adapter = self::adapter();
		if ( ! $adapter ) {
			return array(
				'checked' => 0,
				'pushed'  => 0,
				'error'   => 'Beds24 non è collegato o l\'invio dei prezzi è spento.',
			);
		}
		$from  = $from ?? Util::today();
		$to    = $to ?? Util::add_days( $from, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) );
		$rates = Rates::range_full( 1, $from, $to );
		$todo  = array();
		foreach ( $rates as $d => $r ) {
			if ( null === $r['price'] ) {
				continue;
			}
			if ( ChannelPricing::hash( $r['price'], $r['min_stay'] ) !== $r['pushed_hash'] ) {
				$todo[ $d ] = array(
					'price'    => $r['price'],
					'min_stay' => $r['min_stay'],
				);
			}
		}
		if ( ! $todo ) {
			return array(
				'checked' => count( $rates ),
				'pushed'  => 0,
				'error'   => '',
			);
		}
		try {
			$adapter->push_rates( $todo );
			self::mark_pushed( $todo );
			Log::info( 'pricing', 'Prezzi riallineati su Beds24', array( 'days' => count( $todo ) ) );
			return array(
				'checked' => count( $rates ),
				'pushed'  => count( $todo ),
				'error'   => '',
			);
		} catch ( \Throwable $e ) {
			Log::error( 'pricing', 'Riallineamento dei prezzi non riuscito: ' . $e->getMessage() );
			return array(
				'checked' => count( $rates ),
				'pushed'  => 0,
				'error'   => $e->getMessage(),
			);
		}
	}
}
