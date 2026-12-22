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
	public static function head( string $title, string $lang, string $param, string $token ): string {
		$s     = Store::get()['settings'];
		$name  = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$color = (string) Settings::get( 'direct.color_primary', '#8B4A2B' );
		$color = preg_match( '/^#[0-9a-fA-F]{6}$/', $color ) ? $color : '#8B4A2B';
		$h     = '<!doctype html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $name . ' · ' . $title ) . '</title>';
		$h    .= '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/front/guide.css?ver=' . CVM_VERSION ) . '"><style>:root{--accent:' . $color . '}</style></head><body>';
		$h    .= '<header class="top"><strong>' . esc_html( $name ) . '</strong>';
		if ( count( $s['langs'] ) ) {
			$h .= '<nav class="langs" aria-label="' . esc_attr( Texts::get( 'language', $lang ) ) . '">';
			foreach ( array_merge( array( $s['source'] ), $s['langs'] ) as $l ) {
				$h .= '<a href="' . esc_url( add_query_arg( array( $param => $token, 'l' => $l ), home_url( '/' ) ) ) . '" lang="' . esc_attr( $l ) . '" title="' . esc_attr( Store::LANGS[ $l ] ) . '"' . ( $l === $lang ? ' aria-current="true"' : '' ) . '>' . esc_html( strtoupper( $l ) ) . '</a>';
			}
			$h .= '</nav>';
		}
		return $h . '</header><main>';
	}

	public static function whatsapp( string $lang ): string {
		$s  = Store::get()['settings'];
		$wa = (string) preg_replace( '/\D/', '', '' !== $s['whatsapp'] ? $s['whatsapp'] : (string) Settings::get( 'property.phone', '' ) );
		return $s['show_whatsapp'] && '' !== $wa ? '<a class="act" href="' . esc_url( 'https://wa.me/' . $wa ) . '" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">💬</span> ' . esc_html( Texts::get( 'whatsapp', $lang ) ) . '</a>' : '';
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

	/** Temperatura e simbolo, chiesti dal server e tenuti per un'ora: il telefono dell'ospite non contatta altri siti. */
	private static function weather( array $s ): string {
		$key = 'cvm_guide_weather_' . md5( $s['lat'] . ',' . $s['lng'] );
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
				0 === $c => '☀️', $c <= 2 => '🌤️', 3 === $c => '☁️', $c <= 48 => '🌫️', $c <= 67 => '🌧️', $c <= 77 => '🌨️', $c <= 82 => '🌦️', $c <= 86 => '🌨️', default => '⛈️',
			};
			$out = $i . ' ' . round( (float) $j['current']['temperature_2m'] ) . ' °C';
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
		$btn  = static fn( string $url, string $icon, string $k, string $class = '' ): string => '<a class="act ' . $class . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">' . $icon . '</span> ' . $t( $k ) . '</a>';
		$h       = self::head( Texts::get( 'guide', $lang ), $lang, 'cvm_guide', $token );
		$contact = self::whatsapp( $lang );
		if ( ! $b ) {
			return $h . '<section class="card note"><h1>' . $t( 'missing' ) . '</h1><p>' . $t( 'missing2' ) . '</p>' . $contact . '</section></main></body></html>';
		}

		$first = trim( (string) $b['first_name'] );
		$first = '' !== $first ? $first : trim( (string) $b['last_name'] );
		$hero  = '' !== $s['hero'] ? ' has-img" style="background-image:url(\'' . esc_url( $s['hero'] ) . '\')' : '';
		$h    .= '<section class="hero' . $hero . '"><div><h1>' . esc_html( str_replace( '{n}', $first, Texts::get( 'welcome', $lang ) ) ) . '</h1><dl><div><dt>' . $t( 'arrival' ) . '</dt><dd>' . esc_html( self::date( (string) $b['arrival'], $lang ) ) . '<small>' . $t( 'from' ) . ' ' . esc_html( (string) Settings::get( 'property.checkin_time', '15:00' ) ) . '</small></dd></div><div><dt>' . $t( 'departure' ) . '</dt><dd>' . esc_html( self::date( (string) $b['departure'], $lang ) ) . '<small>' . $t( 'by' ) . ' ' . esc_html( (string) Settings::get( 'property.checkout_time', '10:00' ) ) . '</small></dd></div></dl></div></section>';

		$checkin = (string) apply_filters( 'cvm_checkin_link', (string) Settings::get( 'messages.checkin_url', '' ), $b );
		$ci      = $s['show_checkin'] && '' !== $checkin ? $btn( $checkin, '📝', 'checkin', 'main' ) : '';
		if ( ! $open ) {
			return $h . '<section class="card note"><p>' . $t( 'locked' ) . '</p><div class="acts">' . $ci . $contact . '</div></section></main></body></html>';
		}

		$phase = Service::phase( $b );
		$code  = Service::code_visible( $b );
		$acts  = 'before' === $phase ? $ci : '';
		$addr  = (string) Settings::get( 'property.address', '' );
		if ( $s['show_map'] && '' !== $addr ) {
			$acts .= $btn( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $addr ), '📍', 'map' );
		}
		$acts .= $contact;
		if ( 'after' === $phase ) {
			$acts .= $s['show_review'] && '' !== $s['review_url'] ? $btn( $s['review_url'], '⭐', 'review', 'main' ) : '';
			$acts .= $s['show_rebook'] ? $btn( Service::rebook_url(), '📅', 'rebook' ) : '';
		}
		$w = $s['show_weather'] && 'after' !== $phase ? self::weather( $s ) : '';
		$h .= ( '' !== $w ? '<p class="weather">' . $t( 'now' ) . ': <strong>' . esc_html( $w ) . '</strong></p>' : '' ) . ( '' !== $acts ? '<div class="acts">' . $acts . '</div>' : '' );

		$h .= Chat::html( $b, $token, $lang, $preview );
		$h .= '<h2>' . $t( 'guide' ) . '</h2><div class="sections">';
		foreach ( $g['sections'] as $x ) {
			if ( empty( $x['active'] ) || ! in_array( $phase, $x['when'], true ) ) {
				continue;
			}
			$tr   = $lang !== $s['source'] ? ( $x['tr'][ $lang ] ?? $x['tr']['en'] ?? $x ) : $x;
			$body = Service::fill( wpautop( wp_kses_post( $tr['body'] ) ), $b, $lang, $code );
			if ( str_contains( $x['body'], '{wifi_password}' ) && '' !== Secrets::get( 'wifi_password' ) ) {
				$body .= '<button type="button" class="copy" data-copy="' . esc_attr( Secrets::get( 'wifi_password' ) ) . '" data-done="' . esc_attr( Texts::get( 'copied', $lang ) ) . '">' . $t( 'copy' ) . '</button>';
			}
			$h .= '<details class="card" id="' . esc_attr( $x['id'] ) . '"><summary><span class="ico" aria-hidden="true">' . esc_html( $x['icon'] ) . '</span>' . esc_html( $tr['title'] ) . '</summary><div class="body">' . $body . '</div></details>';
		}
		$h .= '</div>';
		if ( '' !== $addr ) {
			$h .= '<footer>' . esc_html( $addr ) . '</footer>';
		}
		$h .= '</main><script>document.addEventListener("click",function(e){var b=e.target.closest("[data-copy]");if(b&&navigator.clipboard){navigator.clipboard.writeText(b.dataset.copy).then(function(){b.textContent=b.dataset.done})}})</script></body></html>';
		return $h;
	}
}
