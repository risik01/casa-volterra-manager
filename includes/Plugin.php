<?php
namespace CVM;

use CVM\Admin\Admin;
use CVM\Rest\AdminApi;
use CVM\Rest\PublicApi;

defined( 'ABSPATH' ) || exit;

/**
 * Punto di ingresso: registra hook, cron, REST e area amministrativa.
 */
final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Installer::maybe_upgrade();

		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) );
		add_action( 'init', array( self::class, 'ensure_cron' ) );

		add_action( 'cvm_sync_tick', array( self::class, 'on_sync_tick' ) );
		add_action( 'cvm_sync_now', array( self::class, 'on_sync_now' ) );
		add_action( 'cvm_daily', array( self::class, 'on_daily' ) );

		add_action( 'rest_api_init', array( AdminApi::class, 'register' ) );
		add_action( 'rest_api_init', array( PublicApi::class, 'register' ) );

		if ( Modules::enabled( 'homeassistant' ) ) {
			HomeAssistant::init();
		}
		if ( Modules::enabled( 'direct' ) ) {
			Direct\Module::init();
		}
		if ( Modules::enabled( 'pricing' ) ) {
			Pricing\Module::init();
		}
		if ( Modules::enabled( 'messages' ) ) {
			Messages\Module::init();
		}
		if ( Modules::enabled( 'guide' ) ) {
			Guide\Module::init();
		}
		if ( Modules::enabled( 'guests' ) ) {
			Guests\Module::init();
		}
		if ( Modules::enabled( 'checkin' ) ) {
			Checkin\Module::init();
			if ( Modules::enabled( 'compliance' ) ) {
				Police\Module::init();
			}
		}
		if ( Modules::enabled( 'smoobu' ) ) {
			add_action( 'cvm_tick', array( Import\SmoobuImporter::class, 'live' ), 5 );
		}
		if ( Modules::enabled( 'cleaning' ) ) {
			Cleaning\Module::init();
		}
		if ( Modules::enabled( 'articles' ) ) {
			Articles\Module::init();
		}
		if ( Modules::enabled( 'site' ) && Modules::enabled( 'direct' ) ) {
			Site\Module::init();
		}
		if ( Modules::enabled( 'app' ) ) {
			App\Module::init();
		}
		Tv\Module::init();
		Vault::init();
		Backup\Module::init();
		GoLive::init();
		Audit\Module::init();
		Site\OldRoom::init();
		Motourist\Certification::init();
		Updater::init();

		Stats\Portal::init(); // Anche fuori dalla bacheca: ogni giorno toglie i profili scaduti.
		if ( is_admin() ) {
			Admin::init();
		}
	}

	/**
	 * @param array<string,array<string,mixed>> $schedules
	 * @return array<string,array<string,mixed>>
	 */
	public static function cron_schedules( array $schedules ): array {
		$schedules['cvm_every_5_min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => 'Casa Volterra Manager: ogni 5 minuti',
		);
		return $schedules;
	}

	public static function ensure_cron(): void {
		if ( ! wp_next_scheduled( 'cvm_sync_tick' ) ) {
			wp_schedule_event( time() + 60, 'cvm_every_5_min', 'cvm_sync_tick' );
		}
		if ( ! wp_next_scheduled( 'cvm_daily' ) ) {
			$tz   = wp_timezone();
			$next = new \DateTimeImmutable( 'tomorrow 07:00', $tz );
			wp_schedule_event( $next->getTimestamp(), 'daily', 'cvm_daily' );
		}
	}

	public static function on_sync_tick(): void {
		set_transient( 'cvm_cron_seen', 1, HOUR_IN_SECONDS );
		Live::work( 0 ); // Avvisi di Beds24 rimasti indietro, se una richiesta è stata interrotta.
		do_action( 'cvm_tick' );
		$minutes = max( 5, (int) Settings::get( 'beds24.sync_minutes', 10 ) );
		$state   = Sync::state();
		$last    = (int) ( $state['last_run_ts'] ?? 0 );
		if ( time() - $last < ( $minutes * MINUTE_IN_SECONDS ) - 30 ) {
			return;
		}
		Sync::run( 'cron' );
	}

	/** Riserva degli avvisi di Beds24: di solito hanno già lavorato da soli (vedi Live). */
	public static function on_sync_now(): void {
		if ( Live::queue() ) {
			Live::work( 0 );
			return;
		}
		$live = (array) get_option( Live::STATE, array() );
		if ( ! empty( $live['ok'] ) && (int) ( $live['at'] ?? 0 ) > time() - 5 * MINUTE_IN_SECONDS ) {
			return; // L'avviso ha già fatto tutto nella sua richiesta: questa era solo la riserva.
		}
		Sync::run( 'webhook' );
	}

	public static function on_daily(): void {
		Log::prune( (int) Settings::get( 'general.log_retention_days', 30 ) );
		if ( Modules::enabled( 'homeassistant' ) ) {
			HomeAssistant::send_daily_events();
		}
		do_action( 'cvm_daily_tasks' );
	}
}
