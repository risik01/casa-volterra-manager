<?php
namespace CVM\Pricing;

use CVM\Log;
use CVM\Modules;
use CVM\Repo\Events;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Modulo Prezzi: attività pianificate e ricalcoli dopo le prenotazioni.
 */
final class Module {

	public const RECALC_HOOK = 'cvm_pricing_recalc';

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'cvm_daily_tasks', array( self::class, 'daily' ), 20 );
		add_action( 'cvm_tick', array( self::class, 'catch_up' ), 40 );
		add_action( Radar::HOOK, array( self::class, 'radar_job' ) );
		add_action( self::RECALC_HOOK, array( self::class, 'recalc_job' ) );
		foreach ( array( 'cvm_booking_created', 'cvm_booking_updated', 'cvm_booking_cancelled', 'cvm_events_changed' ) as $hook ) {
			add_action( $hook, array( self::class, 'schedule_recalc' ) );
		}
	}

	/**
	 * Ogni mattina: misura gli eventi passati, cerca quelli nuovi, ricalcola, riallinea Beds24.
	 */
	public static function daily(): void {
		try {
			Learning::run();
		} catch ( \Throwable $e ) {
			Log::error( 'pricing', 'Apprendimento non riuscito: ' . $e->getMessage() );
		}
		if ( Radar::due() ) {
			Radar::scan( 'cron' );
		}
		Engine::run( 'cron' );
		if ( Modules::enabled( 'beds24' ) ) {
			Publisher::resync();
		}
	}

	/**
	 * Con i prezzi in automatico niente resta indietro fino al mattino: se un prezzo non è più quello consigliato
	 * (per esempio dopo la rilettura da Beds24) si rimette a posto da solo, al massimo una volta l'ora.
	 */
	public static function catch_up(): void {
		if ( 'auto' !== Engine::mode() || get_transient( 'cvm_pricing_catchup' ) ) {
			return;
		}
		set_transient( 'cvm_pricing_catchup', 1, HOUR_IN_SECONDS );
		$t    = Util::today();
		$todo = Engine::without_asking( Engine::changes( Engine::stored( $t, Util::add_days( $t, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) ) ) ) );
		if ( ! $todo ) {
			return;
		}
		$r = Engine::apply( array_keys( $todo ) );
		Log::info( 'pricing', 'Prezzi riallineati da soli', array( 'days' => $r['applied'], 'pushed' => $r['pushed'] ) );
	}

	public static function radar_job(): void {
		Radar::scan( 'manual' );
		Engine::run( 'radar' );
	}

	public static function recalc_job(): void {
		Engine::run( 'booking' );
	}

	/**
	 * Una prenotazione nuova o cancellata cambia buchi e ritmo: ricalcolo tra un minuto
	 * (uno solo anche se arrivano più prenotazioni insieme).
	 */
	public static function schedule_recalc(): void {
		if ( 'off' === Engine::mode() || wp_next_scheduled( self::RECALC_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 60, self::RECALC_HOOK );
	}

	/**
	 * Avvisi per il cruscotto.
	 *
	 * @return array<int,array{type:string,text:string,link?:string}>
	 */
	public static function health(): array {
		$out   = array();
		$state = Engine::state();
		if ( 'suggest' === Engine::mode() && ! empty( $state['changes'] ) ) {
			$out[] = array(
				'type' => 'info',
				'text' => sprintf( 'Prezzi: %d giorni con una proposta da approvare.', (int) $state['changes'] ),
				'link' => admin_url( 'admin.php?page=cvm-pricing' ),
			);
		}
		$proposed = Events::count_by_status()['proposed'] ?? 0;
		if ( $proposed ) {
			$out[] = array(
				'type' => 'info',
				'text' => sprintf( 'Radar: %d eventi da approvare.', $proposed ),
				'link' => admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ),
			);
		}
		$radar = Radar::state();
		if ( Settings::get( 'pricing.radar_enabled', false ) && ! empty( $radar['error'] ) ) {
			$out[] = array(
				'type' => 'warning',
				'text' => 'Radar eventi: ' . $radar['error'],
				'link' => admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ),
			);
		}
		foreach ( ChannelPricing::conflicts() as $c ) {
			$out[] = array(
				'type' => 'warning',
				'text' => 'Prezzi per portale: ' . $c,
				'link' => admin_url( 'admin.php?page=cvm-pricing&tab=portali' ),
			);
		}
		return $out;
	}
}
