<?php
namespace CVM\Tv;

defined( 'ABSPATH' ) || exit;

/**
 * ScreenTV dentro il plugin. La cartella tv/ è il vecchio TV Launcher, uguale riga per riga:
 * legge le stesse schermate, playlist e impostazioni. Parte solo dopo il passaggio dalla pagina
 * ScreenTV e mai insieme al vecchio plugin, che usa gli stessi nomi.
 */
final class Module {

	public const ON       = 'cvm_tv_on';
	public const OLD_FILE = 'casa-volterra-tv-launcher.php';

	private static bool $loaded = false;

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		if ( ! get_option( self::ON ) ) {
			return;
		}
		if ( self::old_running() ) {
			// Il vecchio è stato riacceso da Plugin: ha la precedenza.
			update_option( self::ON, 0 );
			return;
		}
		if ( self::old_being_activated() ) {
			return;
		}
		require_once CVM_DIR . 'tv/launcher.php';
		self::$loaded = true;
		Source::init();
		Look::init();
		add_action( 'wp_loaded', array( self::class, 'heal_rewrite' ), 99 );
	}

	public static function loaded(): bool {
		return self::$loaded;
	}

	public static function old_running(): bool {
		return ! self::$loaded && ( defined( 'CV_TV_VERSION' ) || class_exists( 'CV_TV_Launcher', false ) );
	}

	/** WordPress include il file mentre lo attiva: con la nostra copia già caricata darebbe errore. */
	private static function old_being_activated(): bool {
		// phpcs:disable WordPress.Security
		$names = array_merge( array( (string) wp_json_encode( $_REQUEST['plugin'] ?? '' ) ), array_map( 'strval', array_filter( (array) ( $_REQUEST['checked'] ?? array() ), 'is_scalar' ) ), array( rawurldecode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ) );
		// phpcs:enable
		if ( defined( 'WP_CLI' ) ) {
			$names = array_merge( $names, array_map( 'strval', (array) ( $GLOBALS['argv'] ?? array() ) ) );
		}
		foreach ( $names as $n ) {
			if ( str_contains( $n, 'casa-volterra-tv-launcher' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Se un altro plugin ha riscritto gli indirizzi del sito senza quelli della TV, li rimette. */
	public static function heal_rewrite(): void {
		$rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $rules ) || ! $rules ) {
			return;
		}
		$path = trim( (string) \CV_TV_Launcher::get_settings()['launcher_path'], '/' );
		foreach ( array( '' !== $path ? '^' . preg_quote( $path, '/' ) . '/?$' : '', '^' . \CV_TV_AI::CHAT_SLUG . '/?$', '^' . \CV_TV_Browser::SLUG . '/?$' ) as $r ) {
			if ( '' !== $r && ! isset( $rules[ $r ] ) ) {
				flush_rewrite_rules( false );
				return;
			}
		}
	}

	/** Risulta accesa qui, ma il motore non è partito. */
	public static function broken(): bool {
		return get_option( self::ON ) && ! self::$loaded && ! self::old_running();
	}
}
