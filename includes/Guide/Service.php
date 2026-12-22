<?php
namespace CVM\Guide;

use CVM\Direct\Frontend;
use CVM\Installer;
use CVM\Messages\Templates;
use CVM\Repo\Bookings;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Chi vede cosa: indirizzo personale, sblocco, lingua, momento del soggiorno, segnaposto.
 */
final class Service {

	/** @param array<string,mixed> $b */
	public static function url( array $b ): string {
		return add_query_arg( 'cvm_guide', self::token( $b ), home_url( '/' ) );
	}

	/** Chiave personale dell'ospite, la stessa per guida e check-in. @param array<string,mixed> $b */
	public static function token( array $b ): string {
		global $wpdb;
		$token = (string) ( $b['guide_token'] ?? '' );
		if ( '' === $token ) {
			$token = Installer::random_key( 32 );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Bookings::table() . " SET guide_token = %s WHERE id = %d AND guide_token = ''", $token, (int) $b['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$token = (string) ( Bookings::find( (int) $b['id'] )['guide_token'] ?? '' );
		}
		return $token;
	}

	/** @return array<string,mixed>|null */
	public static function find( string $token ): ?array {
		global $wpdb;
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			return null;
		}
		$b = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Bookings::table() . ' WHERE guide_token = %s', $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $b && hash_equals( (string) $b['guide_token'], $token ) ? $b : null;
	}

	/** @param array<string,mixed> $b */
	public static function unlocked( array $b ): bool {
		if ( ! Store::get()['settings']['require_unlock'] ) {
			return true;
		}
		/** Il check-in online completo sblocca da solo la guida. */
		return (bool) apply_filters( 'cvm_guide_unlocked', ! empty( $b['guide_unlocked'] ), $b );
	}

	public static function set_unlocked( int $id, bool $on ): void {
		global $wpdb;
		$wpdb->update( Bookings::table(), array( 'guide_unlocked' => $on ? Util::now_mysql() : null ), array( 'id' => $id ) );
	}

	private static function ts( string $date, string $path, string $default ): int {
		return ( new \DateTimeImmutable( $date . ' ' . Settings::get( $path, $default ), wp_timezone() ) )->getTimestamp();
	}

	/** @param array<string,mixed> $b */
	public static function phase( array $b, ?int $now = null ): string {
		$now = $now ?? time();
		if ( $now < self::ts( (string) $b['arrival'], 'property.checkin_time', '15:00' ) ) {
			return 'before';
		}
		return $now <= self::ts( (string) $b['departure'], 'property.checkout_time', '10:00' ) ? 'during' : 'after';
	}

	/** @param array<string,mixed> $b */
	public static function expired( array $b, ?int $now = null ): bool {
		return ( $now ?? time() ) > self::ts( (string) $b['departure'], 'property.checkout_time', '10:00' ) + (int) Store::get()['settings']['after_days'] * DAY_IN_SECONDS;
	}

	/** Da quando si vede il codice. @param array<string,mixed> $b */
	public static function code_from( array $b ): int {
		return self::ts( (string) $b['arrival'], 'property.checkin_time', '15:00' ) - (int) Store::get()['settings']['code_hours'] * HOUR_IN_SECONDS;
	}

	/** Guida sbloccata e soggiorno vicino. @param array<string,mixed> $b */
	public static function code_window( array $b, ?int $now = null ): bool {
		$now  = $now ?? time();
		return 'confirmed' === $b['status'] && self::unlocked( $b ) && $now >= self::code_from( $b ) && 'after' !== self::phase( $b, $now );
	}

	/** Il codice della cassetta si vede solo a guida sbloccata e a ridosso del soggiorno. @param array<string,mixed> $b */
	public static function code_visible( array $b, ?int $now = null ): bool {
		$now  = $now ?? time();
		return self::code_window( $b, $now );
	}

	/**
	 * Lingua scelta dall'ospite, poi portale, Paese, prefisso, browser; altrimenti inglese.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function lang( array $b, string $asked = '', string $browser = '' ): string {
		$s    = Store::get()['settings'];
		$have = array_merge( array( $s['source'] ), $s['langs'] );
		$pick = static fn( string $l ): string => in_array( $l, $have, true ) ? $l : '';
		if ( '' !== $pick( $asked ) ) {
			return $asked;
		}
		$fallback = $pick( 'en' ) ?: $s['source'];
		$lang     = strtolower( substr( (string) ( $b['lang'] ?? '' ), 0, 2 ) );
		if ( '' !== $lang ) {
			return $pick( $lang ) ?: $fallback;
		}
		$by_country = array( 'IT' => 'it', 'SM' => 'it', 'DE' => 'de', 'AT' => 'de', 'FR' => 'fr', 'ES' => 'es', 'MX' => 'es', 'AR' => 'es', 'NL' => 'nl', 'GB' => 'en', 'IE' => 'en', 'US' => 'en', 'AU' => 'en' );
		$country    = strtoupper( (string) ( $b['country'] ?? '' ) );
		if ( '' !== $country ) {
			return $pick( $by_country[ $country ] ?? 'en' ) ?: $fallback;
		}
		$phone = (string) preg_replace( '/^00/', '+', (string) preg_replace( '/[^\d+]/', '', (string) ( $b['phone'] ?? '' ) ) );
		foreach ( array( '+39' => 'it', '+49' => 'de', '+43' => 'de', '+33' => 'fr', '+34' => 'es', '+31' => 'nl', '+44' => 'en', '+1' => 'en' ) as $pre => $l ) {
			if ( str_starts_with( $phone, $pre ) ) {
				return $pick( $l ) ?: $fallback;
			}
		}
		return $pick( strtolower( substr( $browser, 0, 2 ) ) ) ?: $fallback;
	}

	/**
	 * Sostituisce i segnaposto in un testo già ripulito.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function fill( string $html, array $b, string $lang, bool $code ): string {
		$vars = Templates::vars( $b, 'it' === $lang ? 'it' : 'en' );
		unset( $vars['guide_link'], $vars['directions'] );
		$vars['arrival']       = Page::date( (string) $b['arrival'], $lang );
		$vars['departure']     = Page::date( (string) $b['departure'], $lang );
		$vars['wifi_name']     = (string) Store::get()['settings']['wifi_name'];
		$vars['wifi_password'] = Secrets::get( 'wifi_password' );
		$secret                = Secrets::get( 'lockbox_code' );
		$vars['lockbox_code']  = $code && '' !== $secret ? $secret : Texts::get( 'code_later', $lang );
		return (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static fn( array $m ): string => isset( $vars[ $m[1] ] ) ? esc_html( $vars[ $m[1] ] ) : '',
			$html
		);
	}

	public static function rebook_url(): string {
		return \CVM\Modules::enabled( 'direct' ) ? Frontend::booking_page_url() : home_url( '/' );
	}
}
