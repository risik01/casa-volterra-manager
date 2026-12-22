<?php
namespace CVM\Police;

use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Schedina alloggiati: 168 caratteri per persona, tracciato del manuale ufficiale. */
final class Record {

	private static function name( string $s ): string {
		return trim( (string) preg_replace( "/[^A-Z' -]+/", ' ', strtoupper( remove_accents( str_replace( '’', "'", $s ) ) ) ) );
	}

	private static function pad( string $s, int $n ): string {
		return str_pad( substr( $s, 0, $n ), $n );
	}

	/**
	 * @param array<string,mixed>            $b
	 * @param array<int,array<string,mixed>> $guests
	 * @param array<string,string>           $fix Correzioni a mano, "indice.campo" => valore.
	 * @return array{lines:string[],problems:array<int,array{key:string,label:string,value:string,options:array<int,array{0:string,1:string}>}>}
	 */
	public static function build( array $b, array $guests, array $fix = array() ): array {
		$bad   = array();
		$lines = array();
		$dmy   = static fn( string $d ): string => substr( $d, 8, 2 ) . '/' . substr( $d, 5, 2 ) . '/' . substr( $d, 0, 4 );
		$who   = static fn( int $i ): string => 'Persona ' . ( $i + 1 ) . ': ';
		foreach ( array_values( $guests ) as $i => $g ) {
			$text = static function ( string $k, string $label ) use ( $i, $g, $fix, &$bad, $who ): string {
				$v = self::name( $fix[ "$i.$k" ] ?? (string) $g[ $k ] );
				if ( strlen( $v ) < 1 || ! preg_match( '/[A-Z]/', $v ) ) {
					$bad[] = array( 'key' => "$i.$k", 'label' => $who( $i ) . $label . ' da scrivere in lettere latine', 'value' => (string) $g[ $k ], 'options' => array() );
				}
				return $v;
			};
			$place = static function ( string $k, bool $state, string $label ) use ( $i, $g, $fix, &$bad, $who ): string {
				$key  = "$i.$k";
				$code = $fix[ $key ] ?? '';
				$code = '' !== $code && Tables::valid( $code, $state ) ? $code : ( $state ? Tables::state( (string) $g[ $k ] ) : Tables::town( (string) $g[ $k ], (string) $g[ str_replace( '_town', '_prov', $k ) ] ) );
				if ( '' === $code ) {
					$prov  = $state ? '' : (string) $g[ str_replace( '_town', '_prov', $k ) ];
					$bad[] = array( 'key' => $key, 'label' => $who( $i ) . $label . ' non trovato nella tabella ufficiale', 'value' => $g[ $k ] . ( $prov ? " ({$prov})" : '' ), 'options' => Tables::options( $state, (string) $g[ $k ], $prov ) );
				}
				return $code;
			};
			$it = 'IT' === $g['birth_country'];
			$l  = self::pad( (string) $g['role'], 2 )
				. $dmy( (string) $b['arrival'] )
				. sprintf( '%02d', min( 30, max( 1, Util::nights( (string) $b['arrival'], (string) $b['departure'] ) ) ) )
				. self::pad( $text( 'last', 'cognome' ), 50 )
				. self::pad( $text( 'first', 'nome' ), 30 )
				. ( 'M' === $g['sex'] ? '1' : '2' )
				. $dmy( (string) $g['birth'] )
				. self::pad( $it ? $place( 'birth_town', false, 'comune di nascita' ) : '', 9 )
				. self::pad( $it ? (string) $g['birth_prov'] : '', 2 )
				. self::pad( $place( 'birth_country', true, 'Stato di nascita' ), 9 )
				. self::pad( $place( 'citizenship', true, 'cittadinanza' ), 9 );
			if ( isset( $g['doc'] ) ) {
				$l .= self::pad( Tables::doc( (string) $g['doc'] ), 5 ) . self::pad( (string) $g['num'], 20 ) . self::pad( 'IT' === $g['doc_country'] ? $place( 'doc_town', false, 'comune di rilascio' ) : $place( 'doc_country', true, 'Stato di rilascio' ), 9 );
			} else {
				$l .= str_repeat( ' ', 34 );
			}
			$lines[] = $l;
		}
		return array( 'lines' => $lines, 'problems' => $bad );
	}
}
