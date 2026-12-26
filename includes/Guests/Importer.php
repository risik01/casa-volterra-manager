<?php
namespace CVM\Guests;

defined( 'ABSPATH' ) || exit;

/**
 * Legge la "Lista prenotazioni" di MyVikey (CSV o Excel). Prende solo nome, email, lingua, Paese, portale e date:
 * documenti, nascita e indirizzo non si leggono nemmeno.
 */
final class Importer {

	private const COLS = array(
		'code'      => '/^(codice|code|codice prenotazione|reservation code|local ?id|resv key)$/',
		'arrival'   => '/^(arrivo|check ?in|data (di )?arrivo|data check ?in|arrival|from|dal|date from)( date)?$/',
		'departure' => '/^(partenza|check ?out|data (di )?partenza|data check ?out|departure|to|al|date to)( date)?$/',
		'name'      => '/^(ospite|nome ospite|guest|guest name|nome e cognome|intestatario|nome completo)$/',
		'first'     => '/^(nome|first name|name)$/',
		'last'      => '/^(cognome|last name|surname)$/',
		'fname'     => '/^guest filled fname$/',
		'lname'     => '/^guest filled lname$/',
		'channel'   => '/^(sorgente|source|canale|portale|channel|ota)$/',
		'lang'      => '/^(lingua|language|lang)$/',
		'country'   => '/^(paese|nazione|country|nazionalita)$/',
		'cancelled' => '/^(cancellata|cancelled|canceled)$/',
		'service'   => '/^(manutenzione.*|maintenance.*)$/',
	);

	/** @return array<int,array<int,string>> */
	public static function read( string $file, string $name ): array {
		$raw = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( str_starts_with( $raw, "PK\x03\x04" ) ) {
			return self::xlsx( $file );
		}
		if ( ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			$raw = mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' );
		}
		$raw  = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $raw );
		$head = (string) strtok( $raw, "\n" );
		$n    = array( ';' => substr_count( $head, ';' ), ',' => substr_count( $head, ',' ), "\t" => substr_count( $head, "\t" ) );
		arsort( $n );
		$f = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $f, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $f );
		$out = array();
		while ( false !== ( $r = fgetcsv( $f, 0, (string) array_key_first( $n ), '"', '' ) ) && count( $out ) < 20000 ) { // phpcs:ignore
			$out[] = array_map( 'strval', $r );
		}
		fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $out;
	}

	/** @return array<int,array<int,string>> */
	private static function xlsx( string $file ): array {
		$z = new \ZipArchive();
		if ( true !== $z->open( $file ) ) {
			throw new \InvalidArgumentException( 'Il file Excel non si apre.' );
		}
		$load = static function ( string $p ) use ( $z ): ?\SimpleXMLElement {
			$st = $z->statName( $p );
			if ( ! $st || $st['size'] > 60 * MB_IN_BYTES ) {
				return null;
			}
			$x = simplexml_load_string( (string) $z->getFromName( $p ), \SimpleXMLElement::class, LIBXML_NONET );
			return $x ?: null;
		};
		$strings = array();
		$sst     = $load( 'xl/sharedStrings.xml' );
		foreach ( $sst ? $sst->si : array() as $si ) {
			$t = (string) $si->t;
			foreach ( $si->r as $r ) {
				$t .= (string) $r->t;
			}
			$strings[] = $t;
		}
		$sheet = '';
		for ( $i = 0; $i < $z->numFiles && '' === $sheet; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$sheet = preg_match( '#^xl/worksheets/[^/]+\.xml$#', (string) $z->getNameIndex( $i ) ) ? (string) $z->getNameIndex( $i ) : '';
		}
		$x   = '' !== $sheet ? $load( $sheet ) : null;
		$out = array();
		foreach ( $x ? $x->sheetData->row : array() as $row ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$line = array();
			$next = 0;
			foreach ( $row->c as $c ) {
				$at = $next;
				if ( preg_match( '/^([A-Z]+)/', (string) $c['r'], $m ) ) {
					$at = 0;
					foreach ( str_split( $m[1] ) as $l ) {
						$at = $at * 26 + ord( $l ) - 64;
					}
					--$at;
				}
				$v           = 'inlineStr' === (string) $c['t'] ? (string) $c->is->t : (string) $c->v;
				$line[ $at ] = 's' === (string) $c['t'] ? ( $strings[ (int) $v ] ?? '' ) : $v;
				$next        = $at + 1;
			}
			$full = array();
			for ( $k = 0; $k < $next && $k < 300; $k++ ) {
				$full[] = $line[ $k ] ?? '';
			}
			$out[] = $full;
			if ( count( $out ) >= 20000 ) {
				break;
			}
		}
		$z->close();
		return $out;
	}

	public static function date( string $v ): string {
		$v = trim( $v );
		if ( preg_match( '#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})#', $v, $m ) ) {
			[ , $y, $mo, $d ] = $m;
		} elseif ( preg_match( '#^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})#', $v, $m ) ) {
			[ , $d, $mo, $y ] = $m;
		} elseif ( is_numeric( $v ) && $v > 30000 && $v < 80000 ) {
			return gmdate( 'Y-m-d', (int) ( ( (int) $v - 25569 ) * DAY_IN_SECONDS ) ); // Data di Excel.
		} else {
			return '';
		}
		return checkdate( (int) $mo, (int) $d, (int) $y ) ? sprintf( '%04d-%02d-%02d', $y, $mo, $d ) : '';
	}

	private static function channel( string $v ): string {
		$v = strtolower( $v );
		foreach ( array( 'airbnb' => 'airbnb', 'booking' => 'booking', 'vrbo' => 'vrbo', 'homeaway' => 'vrbo', 'expedia' => 'expedia', 'diret' => 'direct', 'direct' => 'direct' ) as $k => $c ) {
			if ( str_contains( $v, $k ) ) {
				return $c;
			}
		}
		return '';
	}

	/**
	 * @param array<int,array<int,string>> $rows
	 * @return array{rows:int,new:int,updated:int,emails:int,skipped:int,future:int,clash:string[]}
	 */
	public static function run( array $rows ): array {
		$map  = array();
		$mail = array();
		$at   = -1;
		foreach ( array_slice( $rows, 0, 15 ) as $i => $r ) { // La riga dei titoli può non essere la prima.
			$map  = array();
			$mail = array();
			foreach ( $r as $k => $h ) {
				$h = trim( (string) preg_replace( '/[^a-z0-9\/]+/', ' ', strtolower( remove_accents( $h ) ) ) );
				if ( str_contains( $h, 'mail' ) ) {
					$mail[] = $k;
					continue;
				}
				foreach ( self::COLS as $c => $re ) {
					if ( ! isset( $map[ $c ] ) && preg_match( $re, $h ) ) {
						$map[ $c ] = $k;
						break;
					}
				}
			}
			if ( isset( $map['arrival'] ) && ( isset( $map['name'] ) || isset( $map['first'] ) ) ) {
				$at = $i;
				break;
			}
		}
		if ( $at < 0 ) {
			throw new \InvalidArgumentException( 'Non trovo le colonne con arrivo e nome dell\'ospite. Titoli letti: ' . mb_substr( implode( ' | ', $rows[0] ?? array() ), 0, 400 ) );
		}
		if ( isset( $map['fname'], $map['first'] ) ) { // Esportazione grezza: "name" è già il nome intero di chi ha prenotato.
			$map['name'] = $map['name'] ?? $map['first'];
			unset( $map['first'], $map['last'] );
			$mail = array_reverse( $mail ); // Prima l'email scritta dall'ospite, poi quella del portale.
		}
		$out   = array( 'rows' => 0, 'new' => 0, 'updated' => 0, 'emails' => 0, 'skipped' => 0, 'future' => 0, 'clash' => array() );
		$today = \CVM\Util::today();
		$todo  = array( array(), array() );
		$seen  = array();
		foreach ( array_slice( $rows, $at + 1 ) as $r ) {
			$g = static fn( string $c ): string => isset( $map[ $c ] ) ? trim( (string) ( $r[ $map[ $c ] ] ?? '' ) ) : '';
			if ( '' === trim( implode( '', $r ) ) ) {
				continue;
			}
			if ( '' !== $g( 'code' ) ) { // Una riga per ogni persona della stessa prenotazione: ne basta una.
				if ( isset( $seen[ $g( 'code' ) ] ) ) {
					continue;
				}
				$seen[ $g( 'code' ) ] = true;
			}
			++$out['rows'];
			$arr = self::date( $g( 'arrival' ) );
			if ( '' === $arr || preg_match( '/^(si|sì|yes|true|1)$/i', $g( 'cancelled' ) ) || preg_match( '/^(si|sì|yes|true|1)$/i', $g( 'service' ) ) ) {
				++$out['skipped'];
				continue;
			}
			if ( $arr > $today ) {
				++$out['future']; // Entrerà in rubrica dopo il soggiorno.
				continue;
			}
			$email = '';
			foreach ( $mail as $k ) {
				$v     = (string) ( $r[ $k ] ?? '' );
				$email = '' !== $email || preg_match( '/^(no|nomail|noemail|nessuna)@/i', trim( $v ) ) ? $email : Store::real_email( $v );
			}
			$alt  = trim( $g( 'fname' ) . ' ' . $g( 'lname' ) );
			$name = $g( 'name' ) ?: trim( $g( 'first' ) . ' ' . $g( 'last' ) );
			if ( '' === $name || preg_match( '/^(reserved|blocked|bloccat[oa]|occupato|not available|casa vacanze|airbnb.*|booking.*|vrbo.*)$/i', $name ) ) {
				$name = $alt;
			}
			if ( '' === $name ) { // Un blocco del calendario, non una persona.
				++$out['skipped'];
				continue;
			}
			$lang = $g( 'lang' );

			$todo[ '' !== $email ? 0 : 1 ][] = array( 'name' => $name, 'alt' => $alt, 'email' => $email, 'lang' => preg_match( '/^[a-z]{2}([-_].*)?$/i', $lang ) ? $lang : '', 'country' => preg_match( '/^[a-z]{2}$/i', $g( 'country' ) ) ? $g( 'country' ) : '', 'channel' => self::channel( $g( 'channel' ) ), 'source' => 'myvikey', 'arrival' => $arr, 'departure' => self::date( $g( 'departure' ) ), 'ref' => $g( 'code' ) );
		}
		foreach ( array_merge( ...$todo ) as $x ) { // Prima chi ha l'email: ha fatto il check-in, quindi è venuto davvero.
			$did = Store::put( $x );
			if ( 'clash' === $did ) {
				$out['clash'][] = wp_date( 'd/m/Y', (int) strtotime( $x['arrival'] . ' 12:00' ) ) . ' ' . $x['name'];
				continue;
			}
			$out['emails'] += '' !== $x['email'] ? 1 : 0;
			if ( isset( $out[ $did ] ) ) {
				++$out[ $did ];
			}
		}
		return $out;
	}
}
