<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Date nel fuso orario del sito. Le date di soggiorno sono sempre stringhe Y-m-d,
 * con la partenza esclusa (come negli iCal e nei portali).
 */
final class Util {

	public static function today(): string {
		return wp_date( 'Y-m-d' );
	}

	public static function now_mysql(): string {
		return current_time( 'mysql' );
	}

	/**
	 * Data e ora locale (come now_mysql) → timestamp.
	 */
	public static function mysql_to_ts( string $mysql ): int {
		if ( '' === $mysql || str_starts_with( $mysql, '0000' ) ) {
			return 0;
		}
		try {
			return ( new \DateTimeImmutable( $mysql, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}

	/**
	 * Timestamp → data e ora locale per il database.
	 */
	public static function ts_to_mysql( int $ts ): string {
		return wp_date( 'Y-m-d H:i:s', $ts );
	}

	public static function is_date( $value ): bool {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	public static function add_days( string $date, int $days ): string {
		$d = new \DateTimeImmutable( $date . ' 12:00:00', new \DateTimeZone( 'UTC' ) );
		return $d->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
	}

	public static function nights( string $arrival, string $departure ): int {
		if ( ! self::is_date( $arrival ) || ! self::is_date( $departure ) ) {
			return 0;
		}
		$a = new \DateTimeImmutable( $arrival . ' 12:00:00', new \DateTimeZone( 'UTC' ) );
		$d = new \DateTimeImmutable( $departure . ' 12:00:00', new \DateTimeZone( 'UTC' ) );
		return max( 0, (int) $a->diff( $d )->format( '%r%a' ) );
	}

	/**
	 * Converte formati comuni (2027-07-22, 2027-07-22T10:00:00Z, 22/07/2027, 20270722) in Y-m-d.
	 */
	public static function to_date( $value ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return '';
		}
		$v = trim( $value );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $v, $m ) ) {
			$d = "{$m[1]}-{$m[2]}-{$m[3]}";
			return self::is_date( $d ) ? $d : '';
		}
		if ( preg_match( '/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $m ) ) {
			$d = "{$m[3]}-{$m[2]}-{$m[1]}";
			return self::is_date( $d ) ? $d : '';
		}
		if ( preg_match( '/^(\d{4})(\d{2})(\d{2})/', $v, $m ) ) {
			$d = "{$m[1]}-{$m[2]}-{$m[3]}";
			return self::is_date( $d ) ? $d : '';
		}
		return '';
	}

	/**
	 * Converte una data/ora (anche ISO 8601 con fuso) nel formato MySQL locale del sito.
	 */
	public static function to_mysql_datetime( $value ): ?string {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}
		try {
			$dt = new \DateTimeImmutable( trim( $value ), wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}
		return $dt->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	public static function format_date_it( string $date, bool $with_weekday = true ): string {
		if ( ! self::is_date( $date ) ) {
			return '';
		}
		$ts = ( new \DateTimeImmutable( $date . ' 12:00:00', wp_timezone() ) )->getTimestamp();
		return wp_date( $with_weekday ? 'D j M Y' : 'j M Y', $ts );
	}

	public static function money( float $amount, string $currency = 'EUR' ): string {
		$symbol = array(
			'EUR' => '€',
			'GBP' => '£',
			'USD' => '$',
			'CHF' => 'CHF',
		)[ $currency ] ?? $currency;
		return $symbol . ' ' . number_format_i18n( $amount, 2 );
	}

	/**
	 * Uuid v4 per nonce e chiavi interne.
	 */
	public static function uuid4(): string {
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}
}
