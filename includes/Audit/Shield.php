<?php
namespace CVM\Audit;

defined( 'ABSPATH' ) || exit;

/** Protezioni sempre attive. Nessuna ha bisogno di altri plugin. */
final class Shield {

	public const FATAL = 'cvm_audit_fatal';

	/** Prima di ogni altro plugin: parte quando questo file viene caricato. */
	public static function early(): void {
		// Hotel Booking fino alla 4.8.4 (CVE-2023-5991): chiunque può scaricare e cancellare file del sito con questa richiesta.
		$do = $_REQUEST['mphb_action'] ?? ( $_GET['mphb_action'] ?? ( $_POST['mphb_action'] ?? '' ) ); // phpcs:ignore WordPress.Security
		if ( ! is_string( $do ) || 'download' === strtolower( trim( $do ) ) ) {
			http_response_code( 403 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			exit( 'Non consentito.' );
		}
		self::https();
		register_shutdown_function( array( self::class, 'last_error' ) );
		self::log_to();
	}

	/** Da http a https. Se il server non dice come sta parlando il visitatore non fa nulla: meglio niente che un giro infinito. */
	private static function https(): void {
		// phpcs:disable WordPress.Security
		$fwd = strtolower( (string) ( $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '' ) );
		$on  = 'https' === $fwd || in_array( strtolower( (string) ( $_SERVER['HTTPS'] ?? '' ) ), array( 'on', '1' ), true ) || '443' === (string) ( $_SERVER['SERVER_PORT'] ?? '' );
		$get = in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true );
		if ( PHP_SAPI === 'cli' || ! $get || ! str_starts_with( (string) get_option( 'home' ), 'https://' ) ) {
			return;
		}
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
		if ( ! $on && 'http' === $fwd && ! str_contains( $uri, 'cvm_s=1' ) ) {
			header( 'Cache-Control: no-store' );
			header( 'Location: https://' . wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) . preg_replace( '/[\r\n]/', '', $uri ), true, 301 );
			exit;
		}
		// phpcs:enable
	}

	public static function init(): void {
		// Nessuno modifica il codice di plugin e temi dalla bacheca, neanche con una password rubata.
		add_filter( 'map_meta_cap', static fn( $caps, $cap ) => in_array( $cap, array( 'edit_files', 'edit_plugins', 'edit_themes' ), true ) ? array( 'do_not_allow' ) : $caps, 10, 2 );
		// L'elenco degli utenti non è pubblico: è metà del lavoro per chi prova le password.
		add_filter( 'rest_endpoints', array( self::class, 'users' ) );
		add_action( 'template_redirect', array( self::class, 'author' ), 0 );
		add_filter( 'wp_headers', static fn( $h ) => $h + array( 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'strict-origin-when-cross-origin' ) );
		remove_action( 'wp_head', 'wp_generator' );
		// XML-RPC serve solo a Jetpack.
		if ( defined( 'XMLRPC_REQUEST' ) && ! defined( 'JETPACK__VERSION' ) ) {
			status_header( 403 );
			exit( 'Non consentito.' );
		}
	}

	/** Il registro degli errori di WordPress si legge dal web se resta debug.log: qui finisce in un file PHP che al browser non mostra nulla. */
	private static function log_file(): string {
		return WP_CONTENT_DIR . '/cvm-errori.php';
	}

	private static function log_ready(): bool {
		return is_file( self::log_file() ) || false !== @file_put_contents( self::log_file(), "<?php exit; ?>\n" ); // phpcs:ignore
	}

	/** Da qui in poi gli errori si scrivono nel file protetto. */
	private static function log_to(): void {
		if ( defined( 'WP_DEBUG_LOG' ) && true === WP_DEBUG_LOG && WP_CONTENT_DIR . '/debug.log' === (string) ini_get( 'error_log' ) && self::log_ready() ) {
			ini_set( 'error_log', self::log_file() ); // phpcs:ignore WordPress.PHP.IniSet
		}
	}

	/** Sposta quello che c'è in debug.log. Tiene gli ultimi 2 MB. */
	public static function close_log(): bool {
		$old = WP_CONTENT_DIR . '/debug.log';
		if ( ! is_file( $old ) ) {
			return true;
		}
		if ( ! self::log_ready() ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$size = (int) filesize( $old );
		$body = (string) file_get_contents( $old, false, null, max( 0, $size - 2 * MB_IN_BYTES ) );
		if ( (int) filesize( self::log_file() ) > 5 * MB_IN_BYTES ) {
			file_put_contents( self::log_file(), "<?php exit; ?>\n" );
		}
		return false !== file_put_contents( self::log_file(), $body, FILE_APPEND ) && unlink( $old );
		// phpcs:enable
	}

	/** @param mixed $e @return mixed */
	public static function users( $e ) {
		if ( is_array( $e ) && ! is_user_logged_in() ) {
			foreach ( array_keys( $e ) as $k ) {
				if ( str_starts_with( (string) $k, '/wp/v2/users' ) ) {
					unset( $e[ $k ] );
				}
			}
		}
		return $e;
	}

	public static function author(): void {
		if ( isset( $_GET['author'] ) && ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_safe_redirect( home_url( '/' ), 302 );
			exit;
		}
	}

	/** Annota gli errori che bloccano una pagina, con il plugin da cui arrivano. */
	public static function last_error(): void {
		$e = error_get_last();
		if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) || ! function_exists( 'get_option' ) ) {
			return;
		}
		try {
			$file = str_replace( '\\', '/', (string) $e['file'] );
			$row  = array( 'at' => time(), 'who' => self::owner( $file ), 'text' => mb_substr( strtok( (string) $e['message'], "\n" ), 0, 200 ), 'where' => basename( $file ) . ':' . (int) $e['line'], 'n' => 1 );
			$list = (array) get_option( self::FATAL, array() );
			$k    = md5( $row['where'] . $row['who'] );
			$row['n'] += (int) ( $list[ $k ]['n'] ?? 0 );
			$list[ $k ] = $row;
			uasort( $list, static fn( $a, $b ) => $b['at'] <=> $a['at'] );
			update_option( self::FATAL, array_slice( $list, 0, 15, true ), false );
		} catch ( \Throwable $x ) { // Siamo già dentro un errore: non se ne aggiunge un altro.
			return;
		}
	}

	/**
	 * Un errore di un plugin che non c'è più, è spento o è stato aggiornato dopo non è una cosa da sistemare.
	 * Se l'aggiornamento non l'ha risolto, l'errore si ripete e torna nell'elenco con la data nuova.
	 *
	 * @param array<string,mixed> $e
	 */
	public static function solved( array $e ): bool {
		$who = (string) ( $e['who'] ?? '' );
		if ( '' === $who ) {
			return false;
		}
		foreach ( array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root() ) as $root ) {
			$path = $root . '/' . $who;
			if ( ! file_exists( $path ) ) {
				continue;
			}
			if ( WP_PLUGIN_DIR === $root && is_dir( $path ) && ! array_filter( (array) get_option( 'active_plugins', array() ), static fn( $p ) => str_starts_with( (string) $p, $who . '/' ) ) ) {
				return true;
			}
			clearstatcache( true, $path );
			return (int) filemtime( $path ) > (int) $e['at']; // La cartella nasce di nuovo a ogni aggiornamento.
		}
		return true;
	}

	/** Plugin o tema a cui appartiene un file; vuoto = WordPress. */
	public static function owner( string $file ): string {
		return preg_match( '#/wp-content/(?:plugins|themes|mu-plugins)/([^/]+)#', str_replace( '\\', '/', $file ), $m ) ? $m[1] : '';
	}
}
