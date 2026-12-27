<?php
namespace CVM\Audit;

use CVM\Direct\Mailer;
use CVM\Installer;

defined( 'ABSPATH' ) || exit;

/** Controllo del sito: completo ogni lunedì, pagine e accessi ogni giorno. Avvisa solo quando compare un problema nuovo. */
final class Module {

	private const OPTION = 'cvm_audit';
	private const DAILY  = array( 'access', 'pages' );

	public static function init(): void {
		Shield::init();
		add_action( 'cvm_daily_tasks', array( self::class, 'plan' ), 60 );
		add_action( 'cvm_tick', array( self::class, 'tick' ), 95 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** @return array<string,mixed> */
	public static function state(): array {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/** @param array<string,mixed> $x */
	public static function save( array $x ): void {
		update_option( self::OPTION, $x + self::state(), false );
	}

	/** Il testo di una riga dell'ultimo controllo. */
	private static function text( string $step, string $id ): string {
		foreach ( (array) ( self::state()['steps'][ $step ]['items'] ?? array() ) as $i ) {
			if ( $id === $i['id'] ) {
				return (string) $i['text'];
			}
		}
		return '';
	}

	public static function plan(): void {
		Shelf::sweep();
		Shield::close_log(); // I plugin caricati prima di questo possono ricrearlo.
		$s    = self::state();
		$full = '1' === wp_date( 'N' ) || empty( $s['steps'] );
		self::save( array( 'queue' => $full ? array_keys( Checks::STEPS ) : self::DAILY, 'auto' => true ) );
	}

	/** Un passo per volta, così nessuna richiesta dura troppo. */
	public static function tick(): void {
		$q = (array) ( self::state()['queue'] ?? array() );
		if ( CVM_VERSION !== ( self::state()['version'] ?? '' ) ) { // Dopo un aggiornamento gli avvisi già risolti spariscono da soli.
			$q = array_values( array_unique( array_merge( array( 'pages' ), $q ) ) );
			self::save( array( 'version' => CVM_VERSION, 'queue' => $q ) );
		}
		if ( ! $q ) {
			return;
		}
		$step = (string) array_shift( $q );
		self::save( array( 'queue' => $q ) ); // Prima di partire: un passo che si blocca non si ripete all'infinito.
		self::step( $step );
		if ( ! $q ) {
			self::tell();
		}
	}

	public static function step( string $step ): void {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$items = Checks::run( $step );
		$all   = (array) ( self::state()['steps'] ?? array() );
		$all[ $step ] = array( 'at' => time(), 'items' => $items );
		self::save( array( 'steps' => $all, 'at' => time() ) );
	}

	/** @return array<int,array<string,string>> */
	public static function bad(): array {
		$o = array();
		foreach ( (array) ( self::state()['steps'] ?? array() ) as $s ) {
			foreach ( (array) $s['items'] as $i ) {
				if ( 'bad' === $i['level'] ) {
					$o[] = $i;
				}
			}
		}
		return $o;
	}

	/** @param array<string,string> $i Un errore diverso è un problema nuovo anche se il titolo è lo stesso. */
	private static function key( array $i ): string {
		return md5( $i['id'] . $i['title'] . ( $i['key'] ?? '' ) );
	}

	private static function tell(): void {
		$bad  = self::bad();
		$keys = array_map( static fn( $i ) => self::key( $i ), $bad );
		$old  = (array) ( self::state()['told'] ?? array() );
		$new  = array_values( array_filter( $bad, static fn( $i ) => ! in_array( self::key( $i ), $old, true ) ) );
		self::save( array( 'told' => $keys ) );
		if ( $new ) {
			$lines = array( 'Il controllo automatico del sito ha trovato:', '' );
			foreach ( $new as $i ) {
				$lines[] = '• ' . $i['title'];
				foreach ( array_slice( explode( "\n", (string) ( $i['text'] ?? '' ) ), 0, 3 ) as $x ) {
					if ( '' !== $x ) {
						$lines[] = '   ' . $x;
					}
				}
			}
			$lines[] = '';
			$lines[] = admin_url( 'admin.php?page=cvm-audit' );
			Mailer::notice( 1 === count( $new ) ? 'Sito: ' . $new[0]['title'] : 'Sito: ' . count( $new ) . ' cose da sistemare', $lines );
		}
	}

	public static function routes(): void {
		register_rest_route( 'cvm/v1', '/admin/audit', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) && current_user_can( 'manage_options' ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $r ) {
		$do = (string) $r->get_param( 'do' );
		if ( 'admins' === $do ) {
			self::save( array( 'admins' => array_map( static fn( $u ) => $u->user_login, get_users( array( 'role' => 'administrator' ) ) ) ) );
			self::step( 'access' );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( 'radice' === $do ) { // Guardati: si torna ad avvisare solo se cambiano o se ne arrivano altri.
			$ok = array();
			foreach ( (array) scandir( ABSPATH ) as $f ) {
				if ( preg_match( '/\.(php\d?|phtml|phar)$/i', (string) $f ) && is_file( ABSPATH . $f ) && str_contains( self::text( 'files', 'root-php' ), "\n" . $f . ' · ' ) ) {
					$ok[ $f ] = hash_file( 'sha256', ABSPATH . $f );
				}
			}
			self::save( array( 'root_ok' => $ok + (array) ( self::state()['root_ok'] ?? array() ) ) );
			self::step( 'files' );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( 'log' === $do ) {
			$ok = Shield::close_log();
			self::step( 'access' );
			return $ok ? new \WP_REST_Response( array( 'ok' => true ) ) : new \WP_Error( 'cvm_error', 'Non riesco a spostare il file: la cartella non è scrivibile.', array( 'status' => 409 ) );
		}
		if ( 'usage' === $do ) {
			self::save( array( 'usage' => Usage::map(), 'usage_at' => time() ) );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( preg_match( '/^(via|torna):(.+)$/s', $do, $m ) ) { // via:plugin/nome, via:file/nome, torna:copia
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			ignore_user_abort( true );
			$p  = explode( '/', $m[2], 2 );
			$ok = 'torna' === $m[1] ? Shelf::back( $m[2] ) : Shelf::away( 'file' === $p[0] ? 'file' : 'plugin', (string) ( $p[1] ?? '' ) );
			return is_wp_error( $ok ) ? $ok : new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( ! isset( Checks::STEPS[ $do ] ) ) {
			return new \WP_Error( 'cvm_error', 'Controllo sconosciuto.', array( 'status' => 400 ) );
		}
		self::step( $do );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}
}
