<?php
namespace CVM\Site;

use CVM\Installer;
use CVM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Quello che facevano Rank Math, Site Kit e Redirection: verifica di Google, mappa del sito, avviso ai motori
 * di ricerca, vecchi indirizzi. I dati di quei plugin si copiano da soli e restano anche quando vengono tolti.
 */
final class Search {

	private const OPTION = 'cvm_search';
	/** Mappe pubblicate in passato: chi le conosce arriva a quella di adesso. */
	private const MAPS   = '#^/(sitemap(_index)?|wp-sitemap|(post|page|category|post_tag|local|mphb_room_type)-sitemap\d*)\.xml$#';

	public static function init(): void {
		add_action( 'init', array( self::class, 'files' ), 0 );
		add_action( 'template_redirect', array( self::class, 'redirect' ), 2 );
		add_action( 'admin_init', array( self::class, 'adopt' ) );
		add_action( 'cvm_tick', array( self::class, 'adopt' ), 80 );
		add_action( 'transition_post_status', array( self::class, 'changed' ), 20, 3 );
		add_action( 'admin_post_cvm_search_save', array( self::class, 'save' ) );
		add_filter( 'wp_sitemaps_enabled', static fn( $x ) => Routes::on() ? false : $x );
	}

	/** @return array{google:string[],bing:string,files:string[],redirects:array<string,string>,key:string,seen:string[],sent:int} */
	public static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'google' => array(), 'bing' => '', 'files' => array(), 'redirects' => array(), 'key' => '', 'seen' => array(), 'sent' => 0 );
	}

	/** @param array<string,mixed> $x */
	private static function put( array $x ): void {
		update_option( self::OPTION, $x + self::data(), true );
	}

	/** Copia una volta sola quello che c'è negli altri plugin. */
	public static function adopt(): void {
		global $wpdb;
		$d   = self::data();
		$old = $d;
		if ( '' === $d['key'] ) {
			$d['key'] = bin2hex( random_bytes( 16 ) );
		}
		if ( ! in_array( 'google', $d['seen'], true ) ) {
			$d['seen'][] = 'google';
			foreach ( (array) $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE '%googlesitekit\\_site\\_verification\\_%'", ARRAY_A ) as $m ) {
				$v = trim( (string) $m['meta_value'] );
				if ( str_ends_with( $m['meta_key'], '_meta' ) && preg_match( '/^[\w-]{20,100}$/', $v ) ) {
					$d['google'][] = $v;
				} elseif ( str_ends_with( $m['meta_key'], '_file' ) && preg_match( '/^google[a-z0-9]{8,40}\.html$/', $v ) ) {
					$d['files'][] = $v;
				}
			}
			$rm = get_option( 'rank-math-options-general', array() );
			if ( is_array( $rm ) ) {
				if ( preg_match( '/([\w-]{20,100})/', (string) ( $rm['google_verify'] ?? '' ), $m ) ) {
					$d['google'][] = $m[1];
				}
				$d['bing'] = preg_match( '/([A-F0-9]{32})/i', (string) ( $rm['bing_verify'] ?? '' ), $m ) ? $m[1] : $d['bing'];
			}
			$d['google'] = array_values( array_unique( $d['google'] ) );
			$d['files']  = array_values( array_unique( $d['files'] ) );
		}
		$t = $wpdb->prefix . 'redirection_items';
		if ( ! in_array( 'redirects', $d['seen'], true ) ) {
			$d['seen'][] = 'redirects';
			if ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
				foreach ( (array) $wpdb->get_results( "SELECT url, action_data FROM {$t} WHERE status = 'enabled' AND action_type = 'url' AND match_type = 'url' AND regex = 0", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$a = self::path( (string) $r['url'] );
					if ( '' !== $a && '/welcome-guest' !== $a && '' !== trim( (string) $r['action_data'] ) ) {
						$d['redirects'][ $a ] = self::target( (string) $r['action_data'] );
					}
				}
			}
			$gone = '/2018/07/20/6-mete-dove-bere-laperitivo-in-su';
			if ( ! get_page_by_path( '6-mete-dove-bere-laperitivo-in-su', OBJECT, 'post' ) && get_page_by_path( '5-enoteche-dove-bere-di-qualita', OBJECT, 'post' ) ) {
				$d['redirects'][ $gone ] = '/5-enoteche-dove-bere-di-qualita/';
				foreach ( $d['redirects'] as $a => $b ) {
					$d['redirects'][ $a ] = untrailingslashit( $b ) === $gone ? '/5-enoteche-dove-bere-di-qualita/' : $b;
				}
			}
		}
		if ( $d !== $old ) {
			self::put( $d );
		}
		if ( ! $d['sent'] && Routes::on() && doing_action( 'cvm_tick' ) ) {
			preg_match_all( '#<loc>([^<]+)</loc>#', Routes::sitemap(), $m );
			self::ping( array_map( 'html_entity_decode', $m[1] ) );
		}
	}

	private static function path( string $u ): string {
		$p = rawurldecode( (string) wp_parse_url( trim( $u ), PHP_URL_PATH ) );
		return '' === trim( $p, '/' ) ? '' : '/' . trim( $p, '/' );
	}

	/** Verso questo sito si tiene solo il percorso. */
	private static function target( string $u ): string {
		$u = trim( $u );
		$h = (string) wp_parse_url( $u, PHP_URL_HOST );
		$b = static fn( string $x ): string => (string) preg_replace( '/^www\./', '', strtolower( $x ) );
		if ( '' !== $h && $b( $h ) === $b( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) ) ) {
			$q = wp_parse_url( $u );
			return ( $q['path'] ?? '/' ) . ( isset( $q['query'] ) ? '?' . $q['query'] : '' ) . ( isset( $q['fragment'] ) ? '#' . $q['fragment'] : '' );
		}
		return $u;
	}

	private static function uri(): string {
		return rawurldecode( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/** Piccoli file che i motori di ricerca leggono per riconoscere il sito. */
	public static function files(): void {
		$u = self::uri();
		if ( ! preg_match( '#^/([\w-]+\.(?:txt|html|xml))$#', $u, $m ) ) {
			return;
		}
		$d = self::data();
		$t = '' !== $d['key'] && $d['key'] . '.txt' === $m[1] ? $d['key'] : ( in_array( $m[1], $d['files'], true ) ? 'google-site-verification: ' . $m[1] : '' );
		if ( '' !== $t ) {
			status_header( 200 );
			header( 'Content-Type: ' . ( str_ends_with( $m[1], '.txt' ) ? 'text/plain' : 'text/html' ) . '; charset=utf-8' );
			echo esc_html( $t );
			exit;
		}
		if ( Routes::on() && preg_match( self::MAPS, $u ) ) {
			wp_safe_redirect( untrailingslashit( (string) get_option( 'home' ) ) . '/sitemap-casa.xml', 301 );
			exit;
		}
	}

	public static function redirect(): void {
		$to = self::data()['redirects'][ self::path( self::uri() ) ] ?? '';
		if ( '' === $to || is_admin() ) {
			return;
		}
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$m    = Routes::on() && str_starts_with( $to, '/' ) ? Routes::match( (string) wp_parse_url( $home, PHP_URL_PATH ) . $to ) : null;
		if ( isset( $m['to'] ) ) {
			$to = $m['to']; // Un salto solo.
		}
		if ( str_starts_with( $to, '/' ) ) {
			wp_safe_redirect( $home . $to, 301 );
			exit;
		}
		wp_redirect( $to, 301 ); // phpcs:ignore WordPress.Security.SafeRedirect -- Indirizzo scritto da chi gestisce.
		exit;
	}

	/** Per la testata di ogni pagina. */
	public static function meta(): string {
		$d = self::data();
		$h = '';
		foreach ( $d['google'] as $v ) {
			$h .= '<meta name="google-site-verification" content="' . esc_attr( $v ) . '">';
		}
		return $h . ( '' !== $d['bing'] ? '<meta name="msvalidate.01" content="' . esc_attr( $d['bing'] ) . '">' : '' );
	}

	/** @param mixed $p */
	public static function changed( string $new, string $old, $p ): void {
		if ( ! $p instanceof \WP_Post || 'post' !== $p->post_type || ( 'publish' !== $new && 'publish' !== $old ) || ! Routes::on() || '' !== $p->post_password ) {
			return;
		}
		$u = array( Routes::url( 'it', 'articolo', $p->ID ), Routes::url( 'it', 'news' ) );
		add_action( 'shutdown', static fn() => self::ping( $u ), 90 );
	}

	/** IndexNow: Bing e gli altri vengono avvisati subito. Google legge la mappa da solo. @param string[] $urls */
	public static function ping( array $urls ): void {
		$d = self::data();
		if ( '' === $d['key'] || ! $urls ) {
			return;
		}
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$r    = wp_remote_post( 'https://api.indexnow.org/indexnow', array( 'timeout' => 10, 'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ), 'body' => wp_json_encode( array( 'host' => wp_parse_url( $home, PHP_URL_HOST ), 'key' => $d['key'], 'keyLocation' => $home . '/' . $d['key'] . '.txt', 'urlList' => array_slice( array_values( array_unique( $urls ) ), 0, 5000 ) ), JSON_UNESCAPED_SLASHES ) ) );
		$c    = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		self::put( array( 'sent' => time(), 'answer' => $c ) );
		if ( ! in_array( $c, array( 200, 202 ), true ) ) {
			Log::warning( 'site', 'Avviso ai motori di ricerca non riuscito: ' . ( $c ?: $r->get_error_message() ) );
		}
	}

	public static function save(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_search' );
		$map = array();
		foreach ( explode( "\n", sanitize_textarea_field( wp_unslash( $_POST['redirects'] ?? '' ) ) ) as $l ) {
			$x = preg_split( '/\s+/', trim( $l ) );
			$a = self::path( (string) ( $x[0] ?? '' ) );
			$b = self::target( (string) ( $x[1] ?? '' ) );
			if ( '' !== $a && 2 === count( $x ) && ( str_starts_with( $b, '/' ) || preg_match( '#^https?://#', $b ) ) && $a !== self::path( $b ) && ! str_starts_with( $a, '/wp-' ) ) {
				$map[ $a ] = $b;
			}
		}
		if ( isset( $_POST['ga'] ) ) {
			$ga = strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['ga'] ) ) ) );
			if ( $ga !== Consent::id() ) {
				$ga_new = true;
				update_option( 'cvm_analytics', preg_match( '/^G-[A-Z0-9]{4,20}$/', $ga ) ? $ga : '', true );
			}
		}
		$was = array( Consent::id(), Visits::on() );
		$key = trim( sanitize_text_field( wp_unslash( $_POST['ga_key'] ?? '' ) ) );
		if ( ! empty( $_POST['ga_key_off'] ) ) {
			\CVM\Secrets::set( Visits::SECRET, '' );
		} elseif ( preg_match( '/^[\w-]{12,80}$/', $key ) ) {
			\CVM\Secrets::set( Visits::SECRET, $key );
		}
		if ( ( $was !== array( Consent::id(), Visits::on() ) || isset( $ga_new ) ) && get_page_by_path( 'privacy-ospiti' ) && 'publish' === get_post_status( get_page_by_path( 'privacy-ospiti' ) ) ) {
			try { // Il testo pubblicato deve dire quello che il sito fa davvero.
				\CVM\Direct\LegalPages::publish_privacy();
			} catch ( \Throwable $e ) {
				Log::warning( 'site', 'Privacy da ripubblicare a mano: ' . $e->getMessage() );
			}
		}
		preg_match_all( '/[\w-]{20,100}/', sanitize_text_field( wp_unslash( $_POST['google'] ?? '' ) ), $m );
		self::put( array( 'redirects' => $map, 'google' => array_values( array_diff( array_unique( $m[0] ), array( 'google-site-verification' ) ) ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-site&salvato=1#ricerca' ) );
		exit;
	}

	public static function card(): void {
		$d = self::data();
		echo '<section class="cvm-card cvm-section" id="ricerca"><h2>Google e vecchi indirizzi</h2><p>Mappa del sito: <a href="' . esc_url( home_url( '/sitemap-casa.xml' ) ) . '" target="_blank" rel="noopener">sitemap-casa.xml</a>. ' . ( $d['sent'] ? 'Bing e gli altri motori sono stati avvisati l\'ultima volta il ' . esc_html( wp_date( 'j F Y, H:i', (int) $d['sent'] ) ) . ( in_array( $d['answer'] ?? 0, array( 200, 202 ), true ) ? '' : ', ma non hanno accettato' ) . '.' : 'I motori di ricerca verranno avvisati al prossimo giro.' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_search_save">';
		wp_nonce_field( 'cvm_search' );
		echo '<p><label><strong>Google Analytics</strong><br><input type="text" class="regular-text" name="ga" placeholder="G-XXXXXXXXXX" value="' . esc_attr( Consent::id() ) . '"></label></p><p class="description">Vuoto: niente Analytics e niente banner.</p>';
		echo '<p><label><strong>Chiave per contare tutte le visite</strong><br><input type="password" class="regular-text" name="ga_key" autocomplete="off" placeholder="' . esc_attr( Visits::on() ? \CVM\Secrets::masked( Visits::SECRET ) : 'Incolla la chiave' ) . '"></label>' . ( \CVM\Secrets::has( Visits::SECRET ) ? ' <label><input type="checkbox" name="ga_key_off" value="1"> Togli la chiave</label>' : '' ) . '</p><p class="description">' . ( Visits::on() ? 'Attiva: si contano tutte le visite, anche di chi non accetta i cookie.' : 'Senza chiave si contano solo le visite di chi accetta i cookie. Si crea in Google Analytics: Amministrazione → Stream di dati → il sito → Chiavi API Measurement Protocol → Crea.' ) . ' Quando salvi, la pagina privacy si aggiorna da sola.</p>';
		echo '<p><label><strong>Codice di verifica di Search Console</strong><br><input type="text" class="large-text" name="google" value="' . esc_attr( implode( ' ', $d['google'] ) ) . '"></label></p>' . ( $d['files'] ? '<p class="description">Verifica anche con il file ' . esc_html( implode( ', ', $d['files'] ) ) . '.</p>' : '' );
		$t = '';
		foreach ( $d['redirects'] as $a => $b ) {
			$t .= $a . ' ' . $b . "\n";
		}
		echo '<p><label><strong>Indirizzi spostati</strong><br><textarea class="large-text code" rows="8" name="redirects">' . esc_textarea( $t ) . '</textarea></label></p><p class="description">Uno per riga: vecchio, spazio, nuovo. Per esempio: /vecchia-pagina /la-casa/</p><p><button class="button button-primary">Salva</button></p></form></section>';
	}
}
