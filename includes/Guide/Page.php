<?php
namespace CVM\Guide;

use CVM\Installer;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * La pagina che apre l'ospite: /?cvm_guide=TOKEN. "preview" solo per chi gestisce il plugin.
 */
final class Page {

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cvm_guide'] ) || ! is_string( $_GET['cvm_guide'] ) ) {
			return;
		}
		$token   = sanitize_text_field( wp_unslash( $_GET['cvm_guide'] ) );
		$asked   = isset( $_GET['l'] ) && is_string( $_GET['l'] ) ? sanitize_key( wp_unslash( $_GET['l'] ) ) : '';
		$when    = isset( $_GET['fase'] ) && is_string( $_GET['fase'] ) ? sanitize_key( wp_unslash( $_GET['fase'] ) ) : 'during';
		// phpcs:enable
		$browser = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ) );
		$preview = 'preview' === $token && current_user_can( Installer::CAP_MANAGE );
		$b       = $preview ? self::sample( $when ) : Service::find( $token );

		$ok = $b && 'confirmed' === $b['status'] && ! Service::expired( $b );
		self::headers( (bool) $ok );
		echo self::html( $ok ? $b : null, $token, $asked, $browser, $preview ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Intestazioni delle pagine personali: mai in cache, mai nei motori di ricerca. */
	public static function headers( bool $found ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'pagina personale ospite' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' ); // L'indirizzo è personale: non va passato ai siti collegati.
		header( "Content-Security-Policy: frame-ancestors 'self'" );
		status_header( $found ? 200 : 404 );
	}

	/** Testata comune a guida e check-in, con la scelta della lingua. */
	public static function head( string $title, string $lang, string $param, string $token, bool $map = false ): string {
		$s     = Store::get()['settings'];
		$name  = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$color = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $s['color'] ) ? (string) $s['color'] : '#1061FE';
		$h     = '<!doctype html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $name . ' · ' . $title ) . '</title>';
		$h    .= '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/front/guide.css?ver=' . CVM_VERSION ) . '"><style>:root{--accent:' . $color . '}</style></head><body>';
		$h    .= '<header class="top"><strong>' . esc_html( $name ) . '</strong>' . ( $map ? '<a class="pill" href="#mappa">' . Icons::svg( 'globe', 18 ) . esc_html( Texts::get( 'map2', $lang ) ) . '</a>' : '' );
		if ( count( $s['langs'] ) ) {
			$h .= '<details class="langs"><summary class="pill" aria-label="' . esc_attr( Texts::get( 'language', $lang ) ) . '">' . esc_html( strtoupper( $lang ) ) . '</summary><nav>';
			foreach ( array_merge( array( $s['source'] ), $s['langs'] ) as $l ) {
				$h .= '<a href="' . esc_url( add_query_arg( array( $param => $token, 'l' => $l ), home_url( '/' ) ) ) . '" lang="' . esc_attr( $l ) . '"' . ( $l === $lang ? ' aria-current="true"' : '' ) . '>' . esc_html( Store::LANGS[ $l ] ) . '</a>';
			}
			$h .= '</nav></details>';
		}
		return $h . '</header><main>';
	}

	private static function whatsapp_url(): string {
		$s  = Store::get()['settings'];
		$wa = (string) preg_replace( '/\D/', '', '' !== $s['whatsapp'] ? $s['whatsapp'] : (string) Settings::get( 'property.phone', '' ) );
		return $s['show_whatsapp'] && '' !== $wa ? 'https://wa.me/' . $wa : '';
	}

	public static function whatsapp( string $lang ): string {
		$u = self::whatsapp_url();
		return '' !== $u ? '<a class="act" href="' . esc_url( $u ) . '" target="_blank" rel="noopener noreferrer">' . Icons::svg( 'chat', 20 ) . ' ' . esc_html( Texts::get( 'whatsapp', $lang ) ) . '</a>' : '';
	}

	/** @return array<string,mixed> */
	public static function sample( string $when ): array {
		$shift = array( 'before' => 5, 'after' => -4 )[ $when ] ?? -1;
		return array( 'id' => 0, 'first_name' => 'Anna', 'last_name' => 'Rossi', 'status' => 'confirmed', 'arrival' => Util::add_days( Util::today(), $shift ), 'departure' => Util::add_days( Util::today(), $shift + 3 ), 'adults' => 2, 'children' => 0, 'lang' => '', 'guide_unlocked' => Util::now_mysql() );
	}

	public static function date( string $d, string $lang ): string {
		$m  = array(
			'it' => 'gen feb mar apr mag giu lug ago set ott nov dic', 'en' => 'Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec', 'de' => 'Jan. Feb. März Apr. Mai Juni Juli Aug. Sept. Okt. Nov. Dez.',
			'fr' => 'janv. févr. mars avr. mai juin juil. août sept. oct. nov. déc.', 'es' => 'ene feb mar abr may jun jul ago sept oct nov dic', 'nl' => 'jan feb mrt apr mei jun jul aug sep okt nov dec',
		);
		$ts = (int) strtotime( $d . ' 12:00:00 UTC' );
		return (int) gmdate( 'j', $ts ) . ( 'de' === $lang ? '. ' : ' ' ) . explode( ' ', $m[ $lang ] ?? $m['en'] )[ (int) gmdate( 'n', $ts ) - 1 ] . ' ' . gmdate( 'Y', $ts );
	}

	/** "27 - 30 dic 2026" */
	private static function span( string $from, string $to, string $lang ): string {
		$a = explode( ' ', self::date( $from, $lang ) );
		$z = self::date( $to, $lang );
		$b = explode( ' ', $z );
		return ( $a[2] !== $b[2] ? implode( ' ', $a ) : ( $a[1] !== $b[1] ? $a[0] . ' ' . $a[1] : $a[0] ) ) . ' - ' . $z;
	}

	/** Etichetta sulla foto: quanto manca, oppure a che punto è il soggiorno. @param array<string,mixed> $b */
	private static function badge( array $b, string $phase, string $lang ): string {
		if ( 'before' === $phase ) {
			$n = max( 0, Util::nights( Util::today(), (string) $b['arrival'] ) );
			return str_replace( '{n}', (string) $n, Texts::get( $n > 1 ? 'tn' : 't' . $n, $lang ) );
		}
		return Texts::get( 'after' === $phase ? 'bye' : ( Util::today() === (string) $b['departure'] ? 'out' : 'stay' ), $lang );
	}

	/** Temperatura e simbolo, chiesti dal server e tenuti per un'ora: il telefono dell'ospite non contatta altri siti. */
	private static function weather( array $s ): string {
		$key = 'cvm_guide_meteo_' . md5( $s['lat'] . ',' . $s['lng'] );
		$hit = get_transient( $key );
		if ( false !== $hit ) {
			return (string) $hit;
		}
		$out = '';
		$r   = wp_remote_get( add_query_arg( array( 'latitude' => $s['lat'], 'longitude' => $s['lng'], 'current' => 'temperature_2m,weather_code' ), 'https://api.open-meteo.com/v1/forecast' ), array( 'timeout' => 4 ) );
		$j   = is_wp_error( $r ) ? null : json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( isset( $j['current']['temperature_2m'], $j['current']['weather_code'] ) ) {
			$c   = (int) $j['current']['weather_code'];
			$i   = match ( true ) {
				0 === $c => 'sun', $c <= 2 => 'cloudsun', 3 === $c => 'cloud', $c <= 48 => 'fog', $c <= 67 => 'rain', $c <= 77 => 'snow', $c <= 82 => 'rain', $c <= 86 => 'snow', default => 'storm',
			};
			$out = $i . '|' . round( (float) $j['current']['temperature_2m'] ) . ' °C';
		}
		set_transient( $key, $out, '' !== $out ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/** @param array<string,mixed>|null $b */
	public static function html( ?array $b, string $token, string $asked = '', string $browser = '', bool $preview = false ): string {
		$g    = Store::get();
		$s    = $g['settings'];
		$lang = Service::lang( $b ?? array(), $asked, $browser );
		$t    = static fn( string $k ): string => esc_html( Texts::get( $k, $lang ) );
		$open = $b && ( $preview || Service::unlocked( $b ) );
		$btn  = static fn( string $url, string $icon, string $k, string $class = '' ): string => '<a class="act ' . $class . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . Icons::svg( $icon, 20 ) . ' ' . $t( $k ) . '</a>';
		$addr    = (string) Settings::get( 'property.address', '' );
		$map     = $open && $s['show_map'] && '' !== $addr;
		$h       = self::head( Texts::get( 'guide', $lang ), $lang, 'cvm_guide', $token, $map );
		$contact = self::whatsapp( $lang );
		if ( ! $b ) {
			return $h . '<section class="card note"><h1>' . $t( 'missing' ) . '</h1><p>' . $t( 'missing2' ) . '</p>' . $contact . '</section></main></body></html>';
		}

		$first = trim( (string) $b['first_name'] );
		$first = '' !== $first ? $first : trim( (string) $b['last_name'] );
		$phase = Service::phase( $b );
		$n     = Util::nights( (string) $b['arrival'], (string) $b['departure'] );
		$w     = $open && $s['show_weather'] && 'after' !== $phase ? explode( '|', self::weather( $s ) ) : array();
		$h    .= '<section class="hero"' . ( '' !== $s['hero'] ? ' style="background-image:url(\'' . esc_url( $s['hero'] ) . '\')"' : '' ) . '>' . ( 2 === count( $w ) ? '<p class="weather" title="' . $t( 'now' ) . '">' . Icons::svg( $w[0], 22 ) . ' ' . esc_html( $w[1] ) . '</p>' : '' );
		$h    .= '<div class="glass"><span class="tag">' . esc_html( self::badge( $b, $phase, $lang ) ) . '</span><h1>' . esc_html( str_replace( '{n}', $first, Texts::get( 'welcome', $lang ) ) ) . '</h1><p class="when">' . esc_html( self::span( (string) $b['arrival'], (string) $b['departure'], $lang ) . ' · ' . $n . ' ' . Texts::get( 1 === $n ? 'night' : 'nights', $lang ) ) . '</p><p>' . $t( 'arrival' ) . ' ' . $t( 'from' ) . ' ' . esc_html( (string) Settings::get( 'property.checkin_time', '15:00' ) ) . ', ' . esc_html( mb_strtolower( Texts::get( 'departure', $lang ) ) ) . ' ' . $t( 'by' ) . ' ' . esc_html( (string) Settings::get( 'property.checkout_time', '10:00' ) ) . '</p><p>' . $t( 's_' . $phase ) . '</p></div></section>';

		$checkin = (string) apply_filters( 'cvm_checkin_link', (string) Settings::get( 'messages.checkin_url', '' ), $b );
		$checkin = $s['show_checkin'] ? $checkin : '';
		if ( ! $open ) {
			return $h . '<section class="card note"><p>' . $t( 'locked' ) . '</p><div class="acts">' . ( '' !== $checkin ? $btn( $checkin, 'check', 'checkin', 'main' ) : '' ) . $contact . '</div></section></main></body></html>';
		}

		$tiles = array();
		$views = '';
		$tile  = static fn( string $url, string $icon, string $label, string $class = '', string $find = '' ): string => '<a class="tile ' . $class . '" href="' . esc_url( $url ) . '"' . ( str_starts_with( $url, '#' ) ? '' : ' target="_blank" rel="noopener noreferrer"' ) . ' data-find="' . esc_attr( mb_strtolower( $label . ' ' . $find ) ) . '">' . Icons::svg( $icon ) . '<span>' . esc_html( $label ) . '</span></a>';
		$view  = static fn( string $id, string $icon, string $label, string $body ): string => '<article class="sec" id="' . esc_attr( $id ) . '" tabindex="-1"><a class="pill back" href="#guida">' . Icons::svg( 'back', 18 ) . $t( 'back' ) . '</a><h2>' . Icons::svg( $icon, 32 ) . esc_html( $label ) . '</h2>' . $body . '</article>';

		if ( 'before' === $phase && '' !== $checkin ) {
			$tiles[] = $tile( $checkin, 'check', Texts::get( 'checkin', $lang ), 'main' );
		}
		if ( 'after' === $phase && $s['show_review'] && '' !== $s['review_url'] ) {
			$tiles[] = $tile( $s['review_url'], 'review', Texts::get( 'review', $lang ), 'main' );
		}
		$chat = Chat::html( $b, $token, $lang, $preview );
		if ( '' !== $chat ) {
			$tiles[] = $tile( '#chat', 'chat', Chat::title( $lang ) );
			$views  .= $view( 'chat', 'chat', Chat::title( $lang ), $chat );
		}
		$code = Service::code_visible( $b );
		foreach ( $g['sections'] as $x ) {
			if ( empty( $x['active'] ) || ! in_array( $phase, $x['when'], true ) ) {
				continue;
			}
			$tr   = $lang !== $s['source'] ? ( $x['tr'][ $lang ] ?? $x['tr']['en'] ?? $x ) : $x;
			$body = Service::fill( wpautop( wp_kses_post( $tr['body'] ) ), $b, $lang, $code );
			if ( str_contains( $x['body'], '{wifi_password}' ) && '' !== Secrets::get( 'wifi_password' ) ) {
				$body .= '<button type="button" class="copy" data-copy="' . esc_attr( Secrets::get( 'wifi_password' ) ) . '" data-done="' . esc_attr( Texts::get( 'copied', $lang ) ) . '">' . $t( 'copy' ) . '</button>';
			}
			// Il testo per la ricerca è quello con i segnaposto: i codici non si ripetono nella pagina.
			$tiles[] = $tile( '#s-' . $x['id'], (string) $x['icon'], (string) $tr['title'], '', (string) preg_replace( '/\{[a-z_]+\}|\s+/', ' ', wp_strip_all_tags( $tr['body'], true ) ) );
			$views  .= $view( 's-' . $x['id'], (string) $x['icon'], (string) $tr['title'], '<div class="body">' . $body . '</div>' );
		}
		if ( '' !== self::whatsapp_url() ) {
			$tiles[] = $tile( self::whatsapp_url(), 'wa', Texts::get( 'whatsapp', $lang ) );
		}
		if ( 'after' === $phase && $s['show_rebook'] ) {
			$tiles[] = $tile( Service::rebook_url(), 'book', Texts::get( 'rebook', $lang ) );
		}

		$h .= '<div id="guida"><div class="bar"><h2>' . $t( 'guide' ) . '</h2><span>' . count( $tiles ) . ' ' . $t( 'sections' ) . '</span></div>';
		$h .= '<div class="find"><label>' . Icons::svg( 'search', 20 ) . '<input type="search" placeholder="' . $t( 'search' ) . '" aria-label="' . $t( 'search' ) . '"></label><button type="button" class="round" data-all aria-pressed="false" title="' . $t( 'all' ) . '" aria-label="' . $t( 'all' ) . '">' . Icons::svg( 'expand', 20 ) . '</button></div>';
		$h .= '<div class="tiles">' . implode( '', $tiles ) . '</div><p class="none" hidden>' . $t( 'none' ) . '</p></div><div class="views">' . $views . '</div>';
		if ( $map ) {
			$la = (float) $s['lat'];
			$ln = (float) $s['lng'];
			$h .= '<section class="map" id="mappa"><iframe loading="lazy" title="' . $t( 'map2' ) . '" src="' . esc_url( sprintf( 'https://www.openstreetmap.org/export/embed.html?bbox=%F%%2C%F%%2C%F%%2C%F&layer=mapnik&marker=%F%%2C%F', $ln - 0.004, $la - 0.0018, $ln + 0.004, $la + 0.0018, $la, $ln ) ) . '"></iframe><div><p>' . Icons::svg( 'pin', 22 ) . esc_html( $addr ) . '</p><a class="act main" href="' . esc_url( 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $addr ) ) . '" target="_blank" rel="noopener noreferrer">' . $t( 'go' ) . '</a></div></section>';
		}
		return $h . '<footer>' . esc_html( str_replace( '{p}', (string) Settings::get( 'property.name', 'Casa Volterra' ), Texts::get( 'foot', $lang ) ) ) . '</footer></main><script src="' . esc_url( CVM_URL . 'assets/front/guide.js?ver=' . CVM_VERSION ) . '"></script></body></html>';
	}
}
