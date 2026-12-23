<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Aggiornamenti dalle release di GitHub, senza caricare zip a mano.
 *
 * L'intestazione "Update URI: https://github.com/..." fa sì che WordPress chieda
 * gli aggiornamenti al filtro update_plugins_github.com invece che a wordpress.org.
 * Se la release ha un allegato .zip si usa quello, altrimenti l'archivio del tag;
 * in entrambi i casi la cartella viene rinominata in casa-volterra-manager.
 */
final class Updater {

	private const CACHE = 'cvm_update_release';

	public static function init(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'check' ), 10, 4 );
		add_action( 'load-update-core.php', array( self::class, 'force' ), 5 );
		add_filter( 'upgrader_source_selection', array( self::class, 'fix_folder' ), 10, 4 );
		add_filter( 'site_transient_update_plugins', array( self::class, 'show' ) );
		add_filter( 'plugins_api', array( self::class, 'info' ), 20, 3 );
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'general.updater_enabled', true ) && '' !== self::repo();
	}

	public static function repo(): string {
		$repo = trim( (string) Settings::get( 'general.updater_repo', '' ), " /\t\n" );
		return preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ? $repo : '';
	}

	/**
	 * @return array{version:string,url:string,package:string,notes:string,published:string}|null
	 */
	public static function latest( bool $force = false ): ?array {
		if ( ! self::enabled() ) {
			return null;
		}
		$cached = get_site_transient( self::CACHE );
		if ( ! $force && is_array( $cached ) && ( $cached['repo'] ?? '' ) === self::repo() ) {
			return $cached['release'];
		}
		// Nella stessa richiesta basta un controllo solo.
		static $done = false;
		if ( $done && is_array( $cached ) && ( $cached['repo'] ?? '' ) === self::repo() ) {
			return $cached['release'];
		}
		$done = true;
		$r = wp_remote_get(
			'https://api.github.com/repos/' . self::repo() . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'CasaVolterraManager/' . CVM_VERSION,
				),
			)
		);
		$release = null;
		if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
			$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
			if ( is_array( $json ) && ! empty( $json['tag_name'] ) ) {
				$package = (string) ( $json['zipball_url'] ?? '' );
				foreach ( (array) ( $json['assets'] ?? array() ) as $asset ) {
					if ( isset( $asset['name'], $asset['browser_download_url'] ) && str_ends_with( strtolower( (string) $asset['name'] ), '.zip' ) ) {
						$package = (string) $asset['browser_download_url'];
						break;
					}
				}
				$release = array(
					'version'   => ltrim( (string) $json['tag_name'], 'vV' ),
					'url'       => (string) ( $json['html_url'] ?? '' ),
					'package'   => $package,
					'notes'     => (string) ( $json['body'] ?? '' ),
					'published' => (string) ( $json['published_at'] ?? '' ),
				);
			}
		}
		// GitHub conta le richieste per server e quello dell'hosting è condiviso: se rifiuta, si guarda la pagina pubblica.
		$release = $release ?? self::from_page();
		$old     = is_array( $cached ) && ( $cached['repo'] ?? '' ) === self::repo() ? $cached['release'] : null;
		if ( ! $release && $old ) {
			return $old;
		}
		set_site_transient(
			self::CACHE,
			array(
				'repo'    => self::repo(),
				'release' => $release,
			),
			$release ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS
		);
		return $release;
	}

	/** Versione letta dall'indirizzo a cui rimanda github.com/…/releases/latest. @return array<string,string>|null */
	private static function from_page(): ?array {
		$base = 'https://github.com/' . self::repo() . '/releases/';
		$r    = wp_remote_head( $base . 'latest', array( 'timeout' => 10, 'redirection' => 0, 'headers' => array( 'User-Agent' => 'CasaVolterraManager/' . CVM_VERSION ) ) );
		$to   = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' );
		if ( ! preg_match( '#/releases/tag/v?(\d+\.\d+\.\d+)$#', $to, $m ) ) {
			return null;
		}
		return array( 'version' => $m[1], 'url' => $base . 'tag/v' . $m[1], 'package' => $base . 'download/v' . $m[1] . '/' . CVM_SLUG . '.zip', 'notes' => '', 'published' => '' );
	}

	/**
	 * @param array|false $update
	 * @param array       $plugin_data
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file, $locales ) {
		if ( plugin_basename( CVM_FILE ) !== $plugin_file ) {
			return $update;
		}
		// "Verifica di nuovo" in Bacheca → Aggiornamenti interroga subito GitHub.
		$rel = self::latest( is_admin() && ! empty( $_GET['force-check'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $rel || '' === $rel['package'] ) {
			return $update;
		}
		return array(
			'slug'         => CVM_SLUG,
			'version'      => $rel['version'],
			'url'          => $rel['url'],
			'package'      => $rel['package'],
			'requires_php' => '8.1',
		);
	}

	/**
	 * WordPress rilegge l'elenco quando decide lui: così la nuova versione, se la conosciamo, si vede sempre.
	 *
	 * @param mixed $t
	 * @return mixed
	 */
	public static function show( $t ) {
		static $busy = false;
		if ( $busy || ! is_object( $t ) || ! is_admin() ) {
			return $t;
		}
		$busy = true;
		$file = plugin_basename( CVM_FILE );
		$c    = get_site_transient( self::CACHE );
		$rel  = is_array( $c ) && self::enabled() && ( $c['repo'] ?? '' ) === self::repo() ? $c['release'] : null;
		if ( $rel && '' !== $rel['package'] && version_compare( $rel['version'], CVM_VERSION, '>' ) ) {
			$t->response          = (array) ( $t->response ?? array() );
			$t->response[ $file ] = (object) array( 'id' => 'github.com/' . self::repo(), 'slug' => CVM_SLUG, 'plugin' => $file, 'new_version' => $rel['version'], 'url' => $rel['url'], 'package' => $rel['package'], 'requires_php' => '8.1', 'icons' => array(), 'banners' => array() );
			unset( $t->no_update[ $file ] );
		}
		$busy = false;
		return $t;
	}

	/** "Verifica di nuovo" chiede sempre a GitHub, anche se WordPress ha controllato da poco. */
	public static function force(): void {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::latest( true );
		}
	}

	/**
	 * @param string|\WP_Error $source
	 * @return string|\WP_Error
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra ) {
		if ( is_wp_error( $source ) || ( $hook_extra['plugin'] ?? '' ) !== plugin_basename( CVM_FILE ) ) {
			return $source;
		}
		global $wp_filesystem;
		$wanted = trailingslashit( $remote_source ) . CVM_SLUG . '/';
		if ( trailingslashit( $source ) === $wanted ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( untrailingslashit( $source ), untrailingslashit( $wanted ), true ) ) {
			return $wanted;
		}
		return new \WP_Error( 'cvm_update_folder', 'Impossibile rinominare la cartella del pacchetto di aggiornamento.' );
	}

	/**
	 * Scheda "Visualizza dettagli" nella pagina Plugin.
	 *
	 * @param false|object|array $result
	 * @return false|object|array
	 */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || CVM_SLUG !== $args->slug ) {
			return $result;
		}
		$rel = self::latest();
		if ( ! $rel ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Casa Volterra Manager',
			'slug'          => CVM_SLUG,
			'version'       => $rel['version'],
			'author'        => 'Riccardo',
			'homepage'      => $rel['url'],
			'download_link' => $rel['package'],
			'requires_php'  => '8.1',
			'last_updated'  => $rel['published'],
			'sections'      => array(
				'changelog' => wpautop( esc_html( $rel['notes'] ) ),
			),
		);
	}
}
