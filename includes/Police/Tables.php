<?php
namespace CVM\Police;

defined( 'ABSPATH' ) || exit;

/** Tabelle ufficiali di luoghi e documenti, scaricate dal web service. */
final class Tables {

	private const OPTION = 'cvm_police_tables';
	private const MAP    = 'cvm_police_map';

	/** @var array<int,array{0:string,1:string,2:string,3:bool}>|null codice, nome, provincia, cessato */
	private static ?array $places = null;

	public static function norm( string $s ): string {
		return trim( (string) preg_replace( '/[^A-Z0-9]+/', ' ', strtoupper( remove_accents( $s ) ) ) );
	}

	public static function updated(): string {
		$o = get_option( self::OPTION, array() );
		return (string) ( $o['at'] ?? '' );
	}

	/** @return array<int,string[]> */
	private static function csv( string $csv ): array {
		$out = array();
		foreach ( preg_split( '/\R/u', $csv ) ?: array() as $l ) {
			if ( str_contains( $l, ';' ) ) {
				$out[] = array_map( 'trim', str_getcsv( $l, ';', '"', '' ) );
			}
		}
		return $out;
	}

	public static function refresh( Client $c ): int {
		$places = array();
		foreach ( self::csv( $c->table( 'Luoghi' ) ) as $r ) {
			if ( preg_match( '/^\d{9}$/', $r[0] ) ) {
				$places[] = array( $r[0], $r[1], strtoupper( $r[2] ?? '' ), '' !== ( $r[3] ?? '' ) );
			}
		}
		$docs = array();
		foreach ( self::csv( $c->table( 'Tipi_Documento' ) ) as $r ) {
			if ( preg_match( '/^[A-Z0-9]{5}$/', $r[0] ) ) {
				$docs[ $r[0] ] = $r[1];
			}
		}
		if ( count( $places ) < 1000 || ! $docs ) {
			throw new \RuntimeException( 'Tabelle ufficiali incomplete: tengo quelle di prima.' );
		}
		update_option( self::OPTION, array( 'at' => \CVM\Util::now_mysql(), 'places' => base64_encode( (string) gzcompress( (string) wp_json_encode( $places ) ) ), 'docs' => $docs ), false );
		self::$places = null;
		return count( $places );
	}

	/** @return array<int,array{0:string,1:string,2:string,3:bool}> */
	private static function places(): array {
		if ( null === self::$places ) {
			$o = get_option( self::OPTION, array() );
			$j = empty( $o['places'] ) ? array() : json_decode( (string) gzuncompress( (string) base64_decode( $o['places'] ) ), true );
			self::$places = is_array( $j ) ? $j : array();
		}
		return self::$places;
	}

	/** Gli Stati hanno codici che iniziano per 1, i comuni per 4. */
	private static function is_state( array $p ): bool {
		return '1' === $p[0][0];
	}

	public static function valid( string $code, bool $state ): bool {
		foreach ( self::places() as $p ) {
			if ( $p[0] === $code ) {
				return self::is_state( $p ) === $state;
			}
		}
		return false;
	}

	public static function state( string $iso ): string {
		$map = get_option( self::MAP, array() );
		if ( ! empty( $map[ $iso ] ) ) {
			return (string) $map[ $iso ];
		}
		$names = Countries::names( $iso );
		$best  = '';
		foreach ( self::places() as $p ) {
			if ( self::is_state( $p ) && in_array( self::norm( $p[1] ), $names, true ) ) {
				if ( ! $p[3] ) {
					return $p[0];
				}
				$best = $p[0];
			}
		}
		return $best;
	}

	public static function remember( string $iso, string $code ): void {
		$map         = (array) get_option( self::MAP, array() );
		$map[ $iso ] = $code;
		update_option( self::MAP, $map, false );
	}

	public static function town( string $name, string $prov ): string {
		$n    = self::norm( $name );
		$best = '';
		foreach ( self::places() as $p ) {
			if ( ! self::is_state( $p ) && $p[2] === $prov && self::norm( $p[1] ) === $n ) {
				if ( ! $p[3] ) {
					return $p[0];
				}
				$best = $p[0];
			}
		}
		return $best;
	}

	/** Scelte per correggere a mano: tutti gli Stati, o i comuni della provincia con i più simili in testa. @return array<int,array{0:string,1:string}> */
	public static function options( bool $state, string $name, string $prov ): array {
		$out = array();
		$n   = self::norm( $name );
		foreach ( self::places() as $p ) {
			if ( self::is_state( $p ) === $state && ( $state || $p[2] === $prov ) ) {
				similar_text( $n, self::norm( $p[1] ), $s );
				$out[] = array( $p[0], $p[1] . ( $p[3] ? ' (cessato)' : '' ), $s );
			}
		}
		usort( $out, static fn( $a, $b ) => $state ? strcmp( $a[1], $b[1] ) : $b[2] <=> $a[2] );
		return array_map( static fn( $x ) => array( $x[0], $x[1] ), $out );
	}

	public static function doc( string $kind ): string {
		$want = array( 'id' => array( 'IDENT', 'CARTA DI IDENTITA' ), 'passport' => array( 'PASOR', 'PASSAPORTO ORDINARIO' ), 'licence' => array( 'PATEN', 'PATENTE DI GUIDA' ) )[ $kind ] ?? null;
		$docs = (array) ( get_option( self::OPTION, array() )['docs'] ?? array() );
		if ( ! $want || isset( $docs[ $want[0] ] ) ) {
			return $want[0] ?? '';
		}
		foreach ( $docs as $c => $l ) {
			if ( self::norm( $l ) === $want[1] ) {
				return (string) $c;
			}
		}
		return '';
	}
}
