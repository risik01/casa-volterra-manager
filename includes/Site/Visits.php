<?php
namespace CVM\Site;

use CVM\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Le visite di chi non ha accettato i cookie, inviate a Google Analytics dal nostro server (Measurement Protocol).
 * Nel browser non si salva e non si legge nulla. A Google arrivano pagina, provenienza, tipo di dispositivo e lingua:
 * mai l'indirizzo IP. Il numero che distingue un visitatore dall'altro cambia ogni giorno e non si può ricondurre a nessuno,
 * perché il valore casuale da cui nasce viene buttato.
 */
final class Visits {

	public const SECRET = 'ga_mp_secret';
	private const SALT  = 'cvm_visit_salt';
	private const URL   = 'https://www.google-analytics.com/mp/collect';
	/** Evento → parametri ammessi. */
	private const EVENTS = array(
		'page_view'          => array(),
		'guest_button_click' => array( 'button_id', 'button_label', 'destination' ),
		'guest_smoobu_start' => array( 'component' ),
		'begin_checkout'     => array(),
	);

	public static function init(): void {
		add_action( 'rest_api_init', static function (): void {
			register_rest_route( 'cvm/v1', '/visit', array( 'methods' => 'POST', 'callback' => array( self::class, 'take' ), 'permission_callback' => '__return_true' ) );
		} );
	}

	public static function on(): bool {
		return '' !== Consent::id() && Secrets::has( self::SECRET );
	}

	public static function url(): string {
		return self::on() ? rest_url( 'cvm/v1/visit' ) : '';
	}

	private static function salt(): string {
		$s = get_option( self::SALT );
		$d = gmdate( 'Y-m-d' );
		if ( ! is_array( $s ) || ( $s['day'] ?? '' ) !== $d ) {
			$s = array( 'day' => $d, 'salt' => bin2hex( random_bytes( 32 ) ) );
			update_option( self::SALT, $s, false );
		}
		return (string) $s['salt'];
	}

	private static function who( string $ip, string $ua ): string {
		return hash_hmac( 'sha256', $ip . '|' . $ua, self::salt() );
	}

	private static function ip(): string {
		return trim( explode( ',', (string) ( $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '' ) )[0] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/** La visita in corso di chi sta chiamando, se c'è. @return array<string,mixed> */
	public static function current(): array {
		$v = self::on() ? get_transient( 'cvm_vis_' . substr( self::who( self::ip(), (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 20 ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return is_array( $v ) ? $v : array();
	}

	/** Solo l'indirizzo: date, codici e link personali non escono. Restano i nomi delle campagne. */
	private static function clean( string $u, bool $campaign ): string {
		$p = wp_parse_url( $u );
		if ( ! is_array( $p ) || ! in_array( $p['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $p['host'] ) ) {
			return '';
		}
		$q = array();
		if ( $campaign ) {
			parse_str( (string) ( $p['query'] ?? '' ), $all );
			$q = array_filter( $all, static fn( $v, $k ) => is_string( $v ) && preg_match( '/^utm_[a-z]+$/', (string) $k ), ARRAY_FILTER_USE_BOTH );
		}
		return mb_substr( $p['scheme'] . '://' . $p['host'] . ( $p['path'] ?? '/' ) . ( $q ? '?' . http_build_query( $q ) : '' ), 0, 420 );
	}

	/** @return array{category:string,operating_system:string,browser:string} */
	private static function device( string $ua ): array {
		$pick = static function ( array $m ) use ( $ua ): string {
			foreach ( $m as $re => $n ) {
				if ( preg_match( $re, $ua ) ) {
					return $n;
				}
			}
			return '';
		};
		return array_filter( array(
			'category'         => preg_match( '/iPad|Tablet|Android(?!.*Mobile)/i', $ua ) ? 'tablet' : ( preg_match( '/Mobi|iPhone/i', $ua ) ? 'mobile' : 'desktop' ),
			'operating_system' => $pick( array( '/iPhone|iPad/' => 'iOS', '/Android/' => 'Android', '/Windows/' => 'Windows', '/Mac OS X/' => 'Macintosh', '/Linux/' => 'Linux' ) ),
			'browser'          => $pick( array( '/Edg/' => 'Edge', '/SamsungBrowser/' => 'Samsung Internet', '/Firefox|FxiOS/' => 'Firefox', '/OPR/' => 'Opera', '/Chrome|CriOS/' => 'Chrome', '/Safari/' => 'Safari' ) ),
		) );
	}

	public static function take( \WP_REST_Request $req ): \WP_REST_Response {
		$out = new \WP_REST_Response( null, 204 );
		$out->header( 'Cache-Control', 'no-store' );
		$x = json_decode( (string) $req->get_body(), true );
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput
		$ua  = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
		$ip  = self::ip();
		$own = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		// phpcs:enable
		if ( ! self::on() || ! is_array( $x ) || strlen( (string) $req->get_body() ) > 4000 || isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) || strlen( $ua ) < 20 || preg_match( '/bot|crawl|spider|slurp|preview|headless|lighthouse|monitor|curl|python|wget/i', $ua ) ) {
			return $out;
		}
		$s    = static fn( string $k, int $n ): string => is_string( $x[ $k ] ?? null ) ? mb_substr( sanitize_text_field( $x[ $k ] ), 0, $n ) : '';
		$name = $s( 'e', 40 );
		$page = self::clean( is_string( $x['u'] ?? null ) ? $x['u'] : '', true );
		if ( ! isset( self::EVENTS[ $name ] ) || '' === $page || wp_parse_url( $page, PHP_URL_HOST ) !== $own ) {
			return $out;
		}
		$h = self::who( $ip, $ua );
		$k = 'cvm_vis_' . substr( $h, 0, 20 );
		$v = get_transient( $k );
		$v = is_array( $v ) ? $v : array( 's' => time(), 'n' => 0 );
		if ( ++$v['n'] > 120 ) {
			return $out;
		}
		$ref = self::clean( is_string( $x['r'] ?? null ) ? $x['r'] : '', false );
		if ( ! isset( $v['src'] ) ) {
			parse_str( (string) wp_parse_url( $page, PHP_URL_QUERY ), $q );
			$v['src'] = Sources::name( $ref, (string) ( $q['utm_source'] ?? '' ) );
			Sources::add( $v['src'], 'v' );
		}
		if ( empty( $v['go'] ) && in_array( $name, array( 'guest_smoobu_start', 'begin_checkout' ), true ) ) {
			$v['go'] = 1;
			Sources::add( $v['src'], 's' );
		}
		set_transient( $k, $v, 30 * MINUTE_IN_SECONDS ); // Una visita finisce dopo mezz'ora senza pagine nuove.
		if ( ! empty( $x['g'] ) ) {
			return $out; // Chi ha accettato i cookie è già contato da Google.
		}
		$par = array( 'session_id' => (string) $v['s'], 'engagement_time_msec' => 100, 'page_location' => $page, 'page_title' => $s( 't', 200 ), 'cookies' => 'no' );
		if ( '' !== $ref && wp_parse_url( $ref, PHP_URL_HOST ) !== $own ) {
			$par['page_referrer'] = $ref;
		}
		foreach ( self::EVENTS[ $name ] as $f ) {
			$raw         = is_array( $x['p'] ?? null ) && is_string( $x['p'][ $f ] ?? null ) ? $x['p'][ $f ] : '';
			$par[ $f ] = 'destination' === $f ? mb_substr( self::clean( $raw, false ), 0, 100 ) : mb_substr( sanitize_text_field( $raw ), 0, 100 );
		}
		$body = array(
			'client_id' => hexdec( substr( $h, 24, 8 ) ) . '.' . hexdec( substr( $h, 32, 8 ) ),
			'consent'   => array( 'ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED' ),
			'device'    => self::device( $ua ) + array_filter( array( 'language' => strtolower( substr( (string) preg_replace( '/[^a-zA-Z-]/', '', $s( 'l', 10 ) ), 0, 5 ) ) ) ),
			'events'    => array( array( 'name' => $name, 'params' => array_filter( $par, static fn( $q ) => '' !== $q ) ) ),
		);
		wp_remote_post( add_query_arg( array( 'measurement_id' => Consent::id(), 'api_secret' => rawurlencode( Secrets::get( self::SECRET ) ) ), self::URL ), array( 'timeout' => 3, 'blocking' => false, 'user-agent' => 'CasaVolterraManager', 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( $body ) ) );
		return $out;
	}
}
