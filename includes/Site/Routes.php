<?php
namespace CVM\Site;

use CVM\Articles\Service as Articles;
use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Indirizzi del sito nuovo. Quelli di oggi restano uguali, inglese compreso (/en/…);
 * le pagine che spariscono rimandano a quella giusta. Tutto spento finché non si va online:
 * chi gestisce può provarli da solo con il cookie di prova.
 */
final class Routes {

	private const OPTION = 'cvm_site_on';
	private const TRY    = 'cvm_site_try';

	/** Pagina → indirizzo. Dove esiste già una pagina si tiene il suo. */
	public const PATHS = array(
		'home'     => '',
		'casa'     => 'la-casa',
		'servizi'  => 'dotazioni',
		'dintorni' => 'cosa-vedere',
		'eventi'   => 'eventi',
		'news'     => 'news',
		'contatti' => 'contact-us',
	);

	/** Pagine dei QR stampati in casa: si aprono dal loro indirizzo, ma non stanno nei menu né su Google. */
	public const HIDDEN = array(
		'ospiti' => 'welcome',
		'guida'  => 'la-tua-guida-personale',
	);

	/** Vecchio indirizzo → pagina nuova, punto della pagina. */
	public const MOVED = array(
		'accommodation'                            => array( 'casa', '' ),
		'accommodation/casa-volterra'              => array( 'casa', '' ),
		'booking-form'                             => array( 'home', '#prenota' ),
		'casa-volterra-camera-da-letto-principale' => array( 'casa', '#principale' ),
		'casa-volterra-camera-da-letto-arte'       => array( 'casa', '#arte' ),
		'casa-volterra-la-cucina'                  => array( 'casa', '#cucina' ),
		'casa-volterra-living-room'                => array( 'casa', '#soggiorno' ),
		'casa-volterra-il-bagno'                   => array( 'casa', '#bagno' ),
	);

	/** Pagine di servizio che non devono stare su Google. */
	private const PRIVATE_PAGES = array( 'calendario-pulizie', 'la-tua-guida-personale', 'welcome', 'tv-games', 'tv-game-color-hunt', 'tv-game-balloon-pop', 'tv-game-candy-swing' );
	private const TEXTS         = array( 'terms-conditions', 'cookie-policy-ue', 'privacy-ospiti' );
	private const SITEMAP       = 'sitemap-casa.xml';

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'serve' ), 5 );
		add_action( 'template_redirect', array( self::class, 'missing' ), 999 );
		add_action( 'admin_post_cvm_site_try', array( self::class, 'toggle_try' ) );
		// Le pagine di servizio non vanno su Google neanche col sito di prima.
		add_filter( 'rank_math/sitemap/entry', array( self::class, 'old_sitemap' ), 10, 3 );
		add_filter( 'rank_math/sitemap/enable_caching', '__return_false' ); // La copia conservata terrebbe dentro le pagine tolte.
		add_filter( 'wp_robots', static fn( $r ) => is_page( self::PRIVATE_PAGES ) ? array( 'noindex' => true ) : $r, 99 );
		add_filter( 'rank_math/frontend/robots', static fn( $r ) => is_page( self::PRIVATE_PAGES ) ? array( 'index' => 'noindex' ) : $r, 99 );
		add_action( 'template_redirect', static function (): void {
			if ( is_page( self::PRIVATE_PAGES ) ) { // Vale anche per le pagine che non passano dal tema, come il calendario pulizie.
				header( 'X-Robots-Tag: noindex, nofollow' );
			}
		}, 0 );
		if ( self::on() ) {
			add_filter( 'robots_txt', static fn( $t ) => $t . "\nSitemap: " . self::base() . '/' . self::SITEMAP . "\n", 99 );
		}
	}

	public static function on(): bool {
		return Theme::active() || (bool) get_option( self::OPTION, false );
	}

	/** Per chi gestisce, solo nel suo browser. */
	public static function trying(): bool {
		return ! self::on() && ! empty( $_COOKIE[ self::TRY ] ) && current_user_can( Installer::CAP_MANAGE );
	}

	public static function toggle_try(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_site_try' );
		$go = empty( $_REQUEST['stop'] );
		setcookie( self::TRY, $go ? '1' : '', array( 'expires' => $go ? time() + 12 * HOUR_IN_SECONDS : 1, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		nocache_headers();
		wp_safe_redirect( $go ? self::base() . '/' : admin_url( 'admin.php?page=cvm-site' ) );
		exit;
	}

	/** Indirizzo del sito senza lingua: TranslatePress cambia home_url(), l'opzione no. */
	private static function base(): string {
		return untrailingslashit( (string) get_option( 'home' ) );
	}

	/** Indirizzo pubblico di una pagina, usato in menu, link e canonical. */
	public static function url( string $l, string $p = 'home', int $id = 0 ): string {
		$path = self::PATHS[ $p ] ?? ( self::HIDDEN[ $p ] ?? '' );
		if ( 'zona' === $p ) {
			$path = array_values( Content::AREA )[ $id ][0] ?? 'cosa-vedere';
		} elseif ( 'articolo' === $p || 'testo' === $p ) {
			$path = $id ? (string) get_post_field( 'post_name', $id ) : '';
		} elseif ( 'news' === $p && $id > 1 ) {
			$path .= '/page/' . $id;
		}
		return self::base() . ( 'it' === $l ? '' : '/' . $l ) . '/' . ( '' === $path ? '' : $path . '/' );
	}

	/** Lingua, pagina e numero per un indirizzo; 'to' se si è spostato, null se non è nostro. @return array<string,mixed>|null */
	public static function match( string $uri ): ?array {
		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		$root = rtrim( (string) wp_parse_url( self::base(), PHP_URL_PATH ), '/' );
		if ( '' !== $root && str_starts_with( $path, $root ) ) {
			$path = substr( $path, strlen( $root ) );
		}
		$s = trim( $path, '/' );
		$l = 'it';
		if ( preg_match( '#^en(?:/(.*))?$#', $s, $m ) ) {
			$l = 'en';
			$s = $m[1] ?? '';
		}
		$hit = static fn( string $p, int $id = 0 ): array => array( 'lang' => $l, 'page' => $p, 'id' => $id );
		$k   = array_search( $s, self::PATHS, true );
		if ( false !== $k ) {
			return $hit( $k );
		}
		$k = 'welcome-guest' === $s ? 'ospiti' : array_search( $s, self::HIDDEN, true ); // welcome-guest è l'indirizzo stampato sui QR.
		if ( false !== $k ) {
			return $hit( $k );
		}
		if ( str_starts_with( $s, 'tv-game' ) && in_array( $s, self::PRIVATE_PAGES, true ) && ! shortcode_exists( 'cv_tv_games_hub' ) ) {
			return array( 'to' => self::url( $l, 'ospiti' ), 'soft' => true ); // I giochi della TV sono spenti: resterebbe un codice al posto della pagina.
		}
		if ( preg_match( '#^news/page/(\d{1,4})$#', $s, $m ) ) {
			return $hit( 'news', max( 1, (int) $m[1] ) );
		}
		$i = array_search( $s, array_column( Content::AREA, 0 ), true );
		if ( false !== $i ) {
			return $hit( 'zona', (int) $i );
		}
		if ( 'cookie-policy-ue' === $s && ! shortcode_exists( 'cmplz-document' ) && $s !== trim( (string) wp_parse_url( (string) \CVM\Settings::get( 'direct.privacy_url', '' ), PHP_URL_PATH ), '/' ) && get_page_by_path( 'privacy-ospiti' ) ) {
			return array( 'to' => self::base() . ( 'it' === $l ? '' : '/' . $l ) . '/privacy-ospiti/' ); // Senza statistiche non c'è più niente da elencare: i cookie stanno nella privacy.
		}
		if ( isset( self::MOVED[ $s ] ) ) {
			return array( 'to' => self::url( $l, self::MOVED[ $s ][0] ) . self::MOVED[ $s ][1] );
		}
		if ( str_starts_with( $s, 'category/' ) || str_starts_with( $s, 'tag/' ) || str_starts_with( $s, 'author/' ) ) {
			return str_contains( $s, '/feed' ) ? null : array( 'to' => self::url( $l, 'news' ) );
		}
		if ( preg_match( '#^\d{4}(?:/\d\d){0,2}(?:/page/\d+)?$#', $s ) ) {
			return array( 'to' => self::url( $l, 'news' ) );
		}
		if ( preg_match( '#^\d{4}/\d\d/\d\d/([^/]+)$#', $s, $m ) ) { // Un tempo gli indirizzi degli articoli avevano la data.
			$p = get_page_by_path( $m[1], OBJECT, 'post' );
			return $p && 'publish' === $p->post_status && ! post_password_required( $p ) ? array( 'to' => self::url( $l, 'articolo', $p->ID ) ) : null;
		}
		if ( '' === $s || str_contains( $s, '/' ) ) {
			return null;
		}
		$p = get_page_by_path( $s, OBJECT, in_array( $s, self::TEXTS, true ) ? 'page' : 'post' );
		return $p && 'publish' === $p->post_status && ! post_password_required( $p ) ? $hit( 'page' === $p->post_type ? 'testo' : 'articolo', $p->ID ) : null;
	}

	/** Le richieste con parametri di WordPress o di altri plugin (anteprime, ricerca, app, Elementor) restano a WordPress. */
	private static function foreign(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) && 'HEAD' !== $_SERVER['REQUEST_METHOD'] ) {
			return true;
		}
		// Tutto il resto (sigle di Bing, newsletter, app e social) non deve togliere la pagina a chi arriva.
		$vars = $GLOBALS['wp']->public_query_vars ?? array();
		foreach ( array_keys( $_GET ) as $k ) {
			$k = (string) $k;
			if ( preg_match( '/^cvm_(from|to|adults|children|promo)$/', $k ) ) {
				continue;
			}
			if ( in_array( $k, $vars, true ) || preg_match( '/^(cvm?[_-]|cvtv|tv_|wp[_-]|_wp|trp-|elementor|preview|customize|mailpoet|googlesitekit|rsssl|rest_route|doing_wp_cron|action$|endpoint$|nonce$|key$|token$|login$|replytocom$)/', $k ) ) {
				return true;
			}
		}
		// phpcs:enable
		return is_feed() || is_embed() || is_trackback();
	}

	public static function serve(): void {
		$try = self::trying();
		if ( ! self::on() && ! $try ) {
			return;
		}
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! $try && self::SITEMAP === trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' ) ) {
			status_header( 200 );
			header( 'Content-Type: application/xml; charset=utf-8' );
			echo self::sitemap(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;
		}
		$m = self::foreign() ? null : self::match( $uri );
		if ( ! $m ) {
			return;
		}
		// La pagina esce già nella lingua giusta: TranslatePress non deve ritradurla né salvarne le frasi.
		add_filter( 'trp_stop_translating_page', '__return_true', 99 );
		if ( $try ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			do_action( 'litespeed_control_set_nocache', 'prova sito' );
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		if ( isset( $m['to'] ) ) {
			wp_safe_redirect( $m['to'], $try || ! empty( $m['soft'] ) ? 302 : 301 );
			exit;
		}
		// Un solo indirizzo per pagina: con la barra finale.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( ! str_ends_with( $path, '/' ) ) {
			$q = (string) wp_parse_url( $uri, PHP_URL_QUERY );
			wp_safe_redirect( self::url( $m['lang'], $m['page'], $m['id'] ) . ( '' !== $q ? '?' . $q : '' ), $try ? 302 : 301 );
			exit;
		}
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( isset( self::HIDDEN[ $m['page'] ] ) ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		echo Page::html( $m['lang'], array( self::class, 'url' ), $try, $m['page'], $m['id'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Pagina che non esiste: per ultima, quando nessun altro ha risposto. */
	public static function missing(): void {
		if ( ! is_404() || ! self::on() || self::foreign() ) {
			return;
		}
		add_filter( 'trp_stop_translating_page', '__return_true', 99 );
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		$en = (bool) preg_match( '#/en(/|$)#', (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		echo Page::html( $en ? 'en' : 'it', array( self::class, 'url' ), false, 'niente' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Un articolo del generatore con le date passate da un pezzo non serve più su Google. */
	public static function stale( int $id ): bool {
		$m = get_post_meta( $id, Articles::META, true );
		return is_array( $m ) && '' !== (string) ( $m['until'] ?? '' ) && $m['until'] < Util::add_days( Util::today(), -max( 0, (int) \CVM\Settings::get( 'articles.noindex_days', 30 ) ) );
	}

	/** Esiste davvero in inglese? */
	public static function has( string $l, string $p, int $id ): bool {
		if ( 'it' === $l || ! in_array( $p, array( 'articolo', 'testo', 'zona' ), true ) ) {
			return true;
		}
		if ( 'zona' === $p ) {
			$x  = get_page_by_path( array_values( Content::AREA )[ $id ][0] ?? '' );
			$id = $x ? $x->ID : 0;
		}
		return null !== English::get( $id );
	}

	public static function sitemap(): string {
		$rows = array();
		foreach ( array_keys( self::PATHS ) as $p ) {
			$rows[] = array( $p, 0, '' );
		}
		foreach ( array_keys( array_values( Content::AREA ) ) as $i ) {
			$rows[] = array( 'zona', $i, '' );
		}
		foreach ( get_posts( array( 'numberposts' => 2000, 'post_status' => 'publish', 'has_password' => false ) ) as $x ) {
			if ( ! self::stale( $x->ID ) && ! str_contains( (string) wp_json_encode( get_post_meta( $x->ID, 'rank_math_robots', true ) ), 'noindex' ) ) {
				$rows[] = array( 'articolo', $x->ID, gmdate( 'c', (int) strtotime( $x->post_modified_gmt . ' UTC' ) ) );
			}
		}
		$h = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">';
		foreach ( $rows as [ $p, $id, $mod ] ) {
			$langs = array_filter( array_keys( Content::LANGS ), static fn( $l ) => self::has( $l, $p, $id ) );
			$alt   = '';
			foreach ( count( $langs ) > 1 ? $langs : array() as $l ) {
				$alt .= '<xhtml:link rel="alternate" hreflang="' . $l . '" href="' . esc_url( self::url( $l, $p, $id ) ) . '"/>';
			}
			foreach ( $langs as $l ) {
				$h .= "\n<url><loc>" . esc_url( self::url( $l, $p, $id ) ) . '</loc>' . ( '' !== $mod ? "<lastmod>{$mod}</lastmod>" : '' ) . $alt . '</url>';
			}
		}
		return $h . "\n</urlset>\n";
	}

	/** Dalla mappa di Rank Math escono gli indirizzi spostati e le pagine di servizio. @param mixed $url @return mixed */
	public static function old_sitemap( $url, $type = '', $object = null ) {
		$loc = is_array( $url ) ? (string) ( $url['loc'] ?? '' ) : '';
		$s   = trim( (string) wp_parse_url( $loc, PHP_URL_PATH ), '/' );
		$s   = (string) preg_replace( '#^en/#', '', $s );
		return ( self::on() && isset( self::MOVED[ $s ] ) ) || in_array( $s, self::PRIVATE_PAGES, true ) ? false : $url;
	}
}
