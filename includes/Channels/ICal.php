<?php
namespace CVM\Channels;

use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Lettura e scrittura di calendari iCalendar (RFC 5545), quanto basta per i
 * feed di disponibilità dei portali.
 */
final class ICal {

	/**
	 * @return array<int,array{uid:string,summary:string,description:string,start:string,end:string,status:string}>
	 */
	public static function parse( string $ics ): array {
		// Ricompone le righe spezzate (CRLF seguito da spazio o tab).
		$ics   = str_replace( array( "\r\n", "\r" ), "\n", $ics );
		$ics   = preg_replace( "/\n[ \t]/", '', $ics ) ?? '';
		$lines = explode( "\n", $ics );

		$events = array();
		$cur    = null;
		foreach ( $lines as $line ) {
			$line = rtrim( $line );
			if ( 'BEGIN:VEVENT' === strtoupper( $line ) ) {
				$cur = array(
					'uid'         => '',
					'summary'     => '',
					'description' => '',
					'start'       => '',
					'end'         => '',
					'status'      => '',
				);
				continue;
			}
			if ( 'END:VEVENT' === strtoupper( $line ) ) {
				if ( null !== $cur && '' !== $cur['start'] ) {
					if ( '' === $cur['end'] ) {
						$cur['end'] = Util::add_days( $cur['start'], 1 );
					}
					if ( '' === $cur['uid'] ) {
						$cur['uid'] = md5( $cur['start'] . '|' . $cur['end'] . '|' . $cur['summary'] );
					}
					$events[] = $cur;
				}
				$cur = null;
				continue;
			}
			if ( null === $cur || ! str_contains( $line, ':' ) ) {
				continue;
			}
			[ $left, $value ] = explode( ':', $line, 2 );
			$name             = strtoupper( explode( ';', $left, 2 )[0] );
			switch ( $name ) {
				case 'UID':
					$cur['uid'] = trim( $value );
					break;
				case 'SUMMARY':
					$cur['summary'] = self::unescape( $value );
					break;
				case 'DESCRIPTION':
					$cur['description'] = self::unescape( $value );
					break;
				case 'STATUS':
					$cur['status'] = strtoupper( trim( $value ) );
					break;
				case 'DTSTART':
					$cur['start'] = Util::to_date( trim( $value ) );
					break;
				case 'DTEND':
					$cur['end'] = Util::to_date( trim( $value ) );
					break;
			}
		}
		return $events;
	}

	public static function unescape( string $v ): string {
		return strtr(
			$v,
			array(
				'\\n'  => "\n",
				'\\N'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
				'\\\\' => '\\',
			)
		);
	}

	public static function escape( string $v ): string {
		return strtr(
			$v,
			array(
				'\\' => '\\\\',
				"\n" => '\\n',
				','  => '\\,',
				';'  => '\\;',
			)
		);
	}

	/**
	 * Piega le righe oltre 75 ottetti come chiede la RFC.
	 */
	public static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out   = '';
		$chunk = '';
		foreach ( mb_str_split( $line ) as $char ) {
			if ( strlen( $chunk . $char ) > ( '' === $out ? 75 : 74 ) ) {
				$out  .= ( '' === $out ? '' : "\r\n " ) . $chunk;
				$chunk = '';
			}
			$chunk .= $char;
		}
		return $out . ( '' === $out ? '' : "\r\n " ) . $chunk;
	}

	/**
	 * Feed in uscita: solo date occupate, nessun dato personale.
	 *
	 * @param array<int,array<string,mixed>> $bookings
	 */
	public static function export( array $bookings, string $calendar_name, string $domain, string $summary = 'Non disponibile' ): string {
		$stamp = gmdate( 'Ymd\THis\Z' );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Casa Volterra Manager//IT',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'X-WR-CALNAME:' . self::escape( $calendar_name ),
		);
		foreach ( $bookings as $b ) {
			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . md5( (string) $b['uid'] ) . '@' . $domain;
			$lines[] = 'DTSTAMP:' . $stamp;
			$lines[] = 'DTSTART;VALUE=DATE:' . str_replace( '-', '', (string) $b['arrival'] );
			$lines[] = 'DTEND;VALUE=DATE:' . str_replace( '-', '', (string) $b['departure'] );
			$lines[] = 'SUMMARY:' . self::escape( $summary );
			$lines[] = 'TRANSP:OPAQUE';
			$lines[] = 'END:VEVENT';
		}
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}
}
