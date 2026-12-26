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
		register_shutdown_function( array( self::class, 'last_error' ) );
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

	/** Il registro degli errori di WordPress non si deve leggere dal web. Si prova subito: se il server non gradisce, si torna indietro. */
	public static function close_log(): bool {
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		$f    = WP_CONTENT_DIR . '/.htaccess';
		$was  = is_file( $f ) ? file_get_contents( $f ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$code = static fn( string $u ): int => (int) wp_remote_retrieve_response_code( wp_remote_get( add_query_arg( 'cvm', time(), $u ), array( 'timeout' => 10 ) ) );
		$ok   = insert_with_markers( $f, 'Casa Volterra Manager', array( '<Files "debug.log">', '<IfModule mod_authz_core.c>', 'Require all denied', '</IfModule>', '<IfModule !mod_authz_core.c>', 'Deny from all', '</IfModule>', '</Files>' ) );
		if ( $ok && 200 === $code( CVM_URL . 'assets/css/admin.css' ) && 200 !== $code( content_url( 'debug.log' ) ) ) {
			return true;
		}
		if ( null === $was ) {
			@unlink( $f ); // phpcs:ignore
		} else {
			file_put_contents( $f, $was ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return false;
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

	/** Plugin o tema a cui appartiene un file; vuoto = WordPress. */
	public static function owner( string $file ): string {
		return preg_match( '#/wp-content/(?:plugins|themes|mu-plugins)/([^/]+)#', str_replace( '\\', '/', $file ), $m ) ? $m[1] : '';
	}
}
