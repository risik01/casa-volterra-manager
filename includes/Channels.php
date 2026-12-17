<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Riconosce il canale di una prenotazione dai testi che arrivano dalle API
 * (nome del canale, sorgente, referer) e definisce le priorità tra sorgenti.
 */
final class Channels {

	/**
	 * Priorità quando la stessa permanenza arriva da più sorgenti: vince la più alta.
	 */
	public const SOURCE_PRIORITY = array(
		'beds24' => 50,
		'direct' => 40,
		'manual' => 40,
		'smoobu' => 20,
		'ical'   => 10,
	);

	public static function detect( string ...$hints ): string {
		$h = strtolower( implode( ' | ', array_filter( $hints, static fn( $x ) => '' !== trim( (string) $x ) ) ) );
		if ( '' === $h ) {
			return 'other';
		}
		if ( str_contains( $h, 'airbnb' ) ) {
			return 'airbnb';
		}
		if ( str_contains( $h, 'booking.com' ) || str_contains( $h, 'bookingcom' ) || preg_match( '/\bbooking\s*com\b/', $h ) ) {
			return 'booking';
		}
		if ( str_contains( $h, 'vrbo' ) || str_contains( $h, 'homeaway' ) || str_contains( $h, 'abritel' ) || str_contains( $h, 'fewo-direkt' ) || str_contains( $h, 'stayz' ) ) {
			return 'vrbo';
		}
		if ( str_contains( $h, 'expedia' ) || str_contains( $h, 'hotels.com' ) ) {
			return 'expedia';
		}
		if ( preg_match( '/\b(direct|diretta|diretto|website|sito|booking page|bookingpage|homepage|manual|manuale|phone|telefono|email)\b/', $h ) ) {
			return 'direct';
		}
		if ( str_contains( $h, 'booking' ) ) {
			return 'booking';
		}
		return 'other';
	}

	public static function priority( string $source ): int {
		return self::SOURCE_PRIORITY[ $source ] ?? 0;
	}

	public static function label( string $channel ): string {
		$label = Settings::get( "channels.{$channel}.label" );
		return is_string( $label ) && '' !== $label ? $label : ucfirst( $channel );
	}
}
