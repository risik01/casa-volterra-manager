<?php
namespace CVM\Site;

use CVM\Installer;
use CVM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Il sito nuovo come tema: Aspetto → Temi → "Casa Volterra" → Attiva. Per tornare indietro si riattiva il tema di prima.
 * È un tema figlio di quello in uso: le pagine che il sito nuovo non disegna restano come sono, e se il plugin
 * viene spento il sito torna da solo all'aspetto di prima.
 */
final class Theme {

	public const SLUG  = 'casa-volterra';
	private const DONE = 'cvm_site_theme';
	private const MARK = 'Casa Volterra Manager';

	public static function init(): void {
		add_action( 'load-themes.php', array( self::class, 'install' ) );
		add_action( 'switch_theme', array( self::class, 'switched' ), 10, 3 );
		add_filter( 'tgmpa_load', static fn( $x ) => self::active() ? false : $x, 99 ); // Il tema di prima chiede di rimettere Hotel Booking e Jetpack.
		add_filter( 'wp_prepare_themes_for_js', array( self::class, 'card' ) );
	}

	public static function active(): bool {
		return self::SLUG === get_option( 'stylesheet' );
	}

	public static function ready(): bool {
		return is_file( self::dir() . '/style.css' );
	}

	private static function dir(): string {
		return get_theme_root() . '/' . self::SLUG;
	}

	/** Scrive o aggiorna il tema. Non tocca una cartella che non è sua. */
	public static function install(): bool {
		$parent = (string) get_option( 'template' );
		$css    = self::dir() . '/style.css';
		$have   = is_file( $css ) ? (string) file_get_contents( $css ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( self::SLUG === $parent || ! is_dir( get_theme_root() . '/' . $parent ) || ( '' !== $have && ! str_contains( $have, self::MARK ) ) ) {
			return self::ready();
		}
		$want = CVM_VERSION . '|' . $parent;
		if ( '' !== $have && get_option( self::DONE ) === $want ) {
			return true;
		}
		$new = "/*\nTheme Name: Casa Volterra\nDescription: Il sito nuovo di Casa Volterra. Attivalo per metterlo online; per tornare indietro riattiva il tema di prima. Testi e foto: Casa Volterra → Sito nuovo.\nAuthor: " . self::MARK . "\nVersion: " . CVM_VERSION . "\nTemplate: {$parent}\nUpdate URI: false\n*/\n@import url(\"../{$parent}/style.css\");\n";
		if ( ! wp_mkdir_p( self::dir() ) || false === file_put_contents( $css, $new ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			Log::warning( 'site', 'Non riesco a scrivere il tema Casa Volterra nella cartella dei temi.' );
			return self::ready();
		}
		@copy( CVM_DIR . 'assets/site/theme.jpg', self::dir() . '/screenshot.jpg' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		update_option( self::DONE, $want, false );
		wp_clean_themes_cache();
		return true;
	}

	/** Menu, logo e colori del tema di prima valgono anche qui, per le pagine che restano sue. @param mixed $name @param mixed $new @param mixed $old */
	public static function switched( $name, $new = null, $old = null ): void {
		$to   = $new instanceof \WP_Theme ? $new->get_stylesheet() : '';
		$from = $old instanceof \WP_Theme ? $old->get_stylesheet() : '';
		if ( self::SLUG !== $to && self::SLUG !== $from ) {
			return;
		}
		if ( self::SLUG === $to && $new->get_template() === ( $old instanceof \WP_Theme ? $old->get_template() : '' ) ) {
			$mods = get_option( 'theme_mods_' . $from );
			if ( is_array( $mods ) ) {
				update_option( 'theme_mods_' . self::SLUG, $mods );
			}
		}
		Log::warning( 'site', self::SLUG === $to ? 'Sito nuovo messo online dai temi' : 'Sito nuovo tolto: torna il tema di prima' );
		wp_cache_flush();
		do_action( 'litespeed_purge_all', 'cambio sito' );
	}

	/** "Anteprima" apre il sito nuovo, non il personalizzatore di WordPress, che qui non serve. @param mixed $themes @return mixed */
	public static function card( $themes ) {
		if ( is_array( $themes ) && isset( $themes[ self::SLUG ]['actions'] ) && current_user_can( Installer::CAP_MANAGE ) ) {
			$themes[ self::SLUG ]['actions']['customize'] = empty( $themes[ self::SLUG ]['active'] ) ? esc_url( Module::preview_url( 'it' ) ) : esc_url( admin_url( 'admin.php?page=cvm-site' ) );
		}
		return $themes;
	}
}
