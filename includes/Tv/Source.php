<?php
namespace CVM\Tv;

use CVM\GoLive;
use CVM\Guide\Service as Guide;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Ospiti della TV presi dalle prenotazioni del plugin invece che da Smoobu.
 * Scrive gli stessi campi che scriveva la lettura da Smoobu: il resto della TV non se ne accorge.
 */
final class Source {

	public const OPTION = 'cvm_tv_source';
	private const CRON  = 'cv_tv_smoobu_cron';
	private const NAMES = array(
		'guest_name'    => 'Nome',
		'checkin'       => 'Arrivo',
		'checkin_time'  => 'Ora di arrivo',
		'checkout'      => 'Partenza',
		'checkout_time' => 'Ora di partenza',
		'booking_id'    => 'Numero prenotazione',
		'guest_app_url' => 'Guida da aprire sulla TV',
	);

	/** Vale solo se la TV usa già questo plugin. */
	public static function init(): void {
		if ( ! self::on() ) {
			return;
		}
		remove_action( self::CRON, array( 'CV_TV_Smoobu', 'do_sync' ) );
		remove_action( 'admin_notices', array( 'CV_TV_Smoobu', 'admin_secret_notice' ) );
		remove_action( 'wp_ajax_cv_tv_smoobu_sync', array( 'CV_TV_Smoobu', 'ajax_sync' ) );
		add_action( 'wp_ajax_cv_tv_smoobu_sync', array( self::class, 'ajax' ) );
		add_action( self::CRON, array( self::class, 'write' ) );
		add_action( 'cvm_tick', array( self::class, 'write' ), 20 );
		add_action( 'cvm_imported', array( self::class, 'write' ), 30, 0 );
		foreach ( array( 'created', 'updated', 'cancelled' ) as $k ) {
			add_action( "cvm_booking_{$k}", array( self::class, 'write' ), 90, 0 );
		}
	}

	public static function on(): bool {
		return 'plugin' === get_option( self::OPTION, 'smoobu' );
	}

	/** Chi è in casa e chi arriva dopo, con le stesse regole di prima. @return array{0:?array,1:?array} */
	public static function pick( ?int $now = null ): array {
		$now   = $now ?? time();
		$today = wp_date( 'Y-m-d', $now );
		$out   = (string) Settings::get( 'property.checkout_time', '10:00' );
		$rows  = array_values(
			array_filter(
				Bookings::dedupe( Bookings::in_range( Util::add_days( $today, -1 ), Util::add_days( $today, 91 ) ) ),
				static fn( $b ) => 'confirmed' === $b['status'] && ! str_starts_with( (string) $b['uid'], 'test:' ) && $b['departure'] >= $today
			)
		);
		usort( $rows, static fn( $a, $b ) => array( $a['arrival'], $a['departure'] ) <=> array( $b['arrival'], $b['departure'] ) );
		// Dopo l'ora di uscita chi parte oggi non conta più.
		if ( wp_date( 'H:i', $now ) >= $out ) {
			$rows = array_values( array_filter( $rows, static fn( $b ) => $b['departure'] !== $today ) );
		}
		$current = $rows && $rows[0]['arrival'] <= $today ? array_shift( $rows ) : null;
		return array( $current, $rows[0] ?? null );
	}

	/** @param array<string,mixed>|null $b @return array<string,string|int> */
	private static function fields( ?array $b ): array {
		if ( ! $b ) {
			return array( 'guest_name' => '', 'checkin' => '', 'checkin_time' => '', 'checkout' => '', 'checkout_time' => '', 'booking_id' => 0, 'guest_app_url' => '' );
		}
		return array(
			'guest_name'    => trim( $b['first_name'] . ' ' . $b['last_name'] ),
			'checkin'       => (string) $b['arrival'],
			'checkin_time'  => (string) Settings::get( 'property.checkin_time', '15:00' ),
			'checkout'      => (string) $b['departure'],
			'checkout_time' => (string) Settings::get( 'property.checkout_time', '10:00' ),
			'booking_id'    => ctype_digit( (string) $b['external_id'] ) ? (int) $b['external_id'] : (int) $b['id'],
			'guest_app_url' => self::guide( $b ),
		);
	}

	/** La nostra guida quando siamo in servizio; prima, quella di Smoobu come adesso. @param array<string,mixed> $b */
	private static function guide( array $b ): string {
		if ( GoLive::live() || 'smoobu' !== $b['source'] ) {
			return Modules::enabled( 'guide' ) ? Guide::url( $b ) : '';
		}
		$s = (array) get_option( 'cv_tv_settings', array() );
		foreach ( array( 'current', 'next' ) as $k ) {
			if ( (string) ( $s[ "{$k}_booking_id" ] ?? '' ) === (string) $b['external_id'] && ! empty( $s[ "{$k}_guest_app_url" ] ) ) {
				return (string) $s[ "{$k}_guest_app_url" ];
			}
		}
		$t = trim( (string) ( $s['smoobu_guest_token'] ?? '' ) );
		return '' === $t ? '' : 'https://guest.smoobu.com/?t=' . rawurlencode( $t ) . '&b=' . rawurlencode( (string) $b['external_id'] );
	}

	/** @return array<string,string|int> */
	private static function values(): array {
		$out = array();
		foreach ( array_combine( array( 'current', 'next' ), self::pick() ) as $k => $b ) {
			foreach ( self::fields( $b ) as $f => $v ) {
				$out[ "{$k}_{$f}" ] = $v;
			}
		}
		return $out;
	}

	public static function write(): void {
		if ( ! Module::loaded() || ! self::on() ) {
			return;
		}
		$s = get_option( 'cv_tv_settings', array() );
		if ( ! is_array( $s ) || ! $s ) {
			return;
		}
		$v = self::values();
		if ( array_diff_assoc( array_map( 'strval', $v ), array_map( static fn( $x ) => is_scalar( $x ) ? (string) $x : '', $s ) ) ) {
			update_option( 'cv_tv_settings', array_merge( $s, $v ) );
		}
		$log = array( 'status' => 'ok', 'count' => count( array_filter( self::pick() ) ), 'time' => time() );
		foreach ( $v as $k => $x ) {
			$log[ str_starts_with( $k, 'next_' ) ? substr( $k, 5 ) : $k ] = $x;
		}
		update_option( 'cv_tv_smoobu_sync', $log );
	}

	/** Il pulsante "Sincronizza ora" della pagina della TV continua a funzionare. */
	public static function ajax(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Non autorizzato.' ), 403 );
		}
		check_ajax_referer( 'cv_tv_smoobu_nonce', 'nonce' );
		self::write();
		$log = (array) get_option( 'cv_tv_smoobu_sync', array() );
		wp_send_json_success( array( 'time' => wp_date( 'd/m/Y H:i', (int) ( $log['time'] ?? time() ) ) ) + $log );
	}

	/** Cosa cambierebbe sulla TV. I collegamenti alla guida non si mostrano: aprono dati dell'ospite. @return array<int,array{who:string,name:string,now:string,new:string,same:bool}> */
	public static function compare(): array {
		$s   = (array) get_option( 'cv_tv_settings', array() );
		$out = array();
		foreach ( self::values() as $k => $v ) {
			[ $who, $f ] = explode( '_', $k, 2 );
			$now         = (string) ( $s[ $k ] ?? '' );
			$now         = '0' === $now ? '' : $now;
			$new         = 0 === $v ? '' : (string) $v;
			$same        = $now === $new;
			if ( 'guest_app_url' === $f ) {
				$kind = static fn( string $u ): string => '' === $u ? '' : ( str_contains( $u, 'smoobu.com' ) ? 'Smoobu' : ( str_contains( $u, 'cvm_guide=' ) ? 'La guida del plugin' : 'Altro indirizzo' ) );
				[ $now, $new ] = array( $kind( $now ), $kind( $new ) );
			}
			if ( '' !== $now || '' !== $new ) {
				$out[] = array( 'who' => 'current' === $who ? 'In casa' : 'Prossimo', 'name' => self::NAMES[ $f ], 'now' => $now, 'new' => $new, 'same' => $same );
			}
		}
		return $out;
	}

	/** @return string errore, oppure vuoto */
	public static function set( bool $plugin ): string {
		if ( $plugin && ! Module::loaded() ) {
			return 'Prima passa la TV a questo plugin.';
		}
		update_option( self::OPTION, $plugin ? 'plugin' : 'smoobu' );
		if ( $plugin ) {
			self::write();
		} elseif ( Module::loaded() ) {
			wp_schedule_single_event( time(), self::CRON );
		}
		Log::info( 'tv', $plugin ? 'ScreenTV: ospiti dalle prenotazioni del plugin.' : 'ScreenTV: ospiti di nuovo da Smoobu.' );
		return '';
	}
}
