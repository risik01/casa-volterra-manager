<?php
namespace CVM\Cleaning;

use CVM\Channels;
use CVM\Installer;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Pulizie: una per ogni partenza, calcolate dalle prenotazioni, più quelle aggiunte a mano.
 * In tabella resta solo ciò che si aggiunge (fatto, note, voto, costo diverso), legato al giorno:
 * così non si perde niente quando la stessa prenotazione arriva da un altro collegamento.
 */
final class Service {

	private const RATES    = 'cvm_clean_rates';
	private const INVOICES = 'cvm_clean_invoices';

	public static function table(): string {
		return Installer::table( 'cleanings' );
	}

	/* ---------- Tariffe e fatture ---------- */

	/** @return array<int,array{from:string,cost:float}> Dalla più vecchia. Si parte dal costo del vecchio plugin. */
	public static function rates(): array {
		$r = get_option( self::RATES, null );
		return is_array( $r ) && $r ? $r : array( array( 'from' => '2000-01-01', 'cost' => (float) get_option( 'cvcal_cleaning_cost', 0 ) ) );
	}

	public static function rate( string $day ): float {
		$c = 0.0;
		foreach ( self::rates() as $i => $r ) {
			$c = 0 === $i || $r['from'] <= $day ? (float) $r['cost'] : $c;
		}
		return $c;
	}

	/** @param mixed $in */
	public static function save_rates( $in ): void {
		$out = array();
		foreach ( array_slice( is_array( $in ) ? $in : array(), 0, 30 ) as $r ) {
			$r    = (array) $r;
			$from = (string) ( $r['from'] ?? '' );
			$cost = str_replace( ',', '.', (string) ( $r['cost'] ?? '' ) );
			if ( ! Util::is_date( $from ) || ! is_numeric( $cost ) || (float) $cost < 0 || (float) $cost > 1000 ) {
				throw new \InvalidArgumentException( 'Ogni tariffa ha bisogno di una data e di un importo.' );
			}
			$out[ $from ] = array( 'from' => $from, 'cost' => round( (float) $cost, 2 ) );
		}
		if ( ! $out ) {
			throw new \InvalidArgumentException( 'Serve almeno una tariffa.' );
		}
		ksort( $out );
		update_option( self::RATES, array_values( $out ), false );
	}

	/** @return array<string,array{amount:?float,paid:bool}> */
	public static function invoices(): array {
		$i = get_option( self::INVOICES, array() );
		return is_array( $i ) ? $i : array();
	}

	public static function save_invoice( string $month, string $amount, bool $paid ): void {
		$amount = str_replace( ',', '.', trim( $amount ) );
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) || ( '' !== $amount && ( ! is_numeric( $amount ) || (float) $amount < 0 || (float) $amount > 100000 ) ) ) {
			throw new \InvalidArgumentException( 'Importo non valido.' );
		}
		$all = self::invoices();
		unset( $all[ $month ] );
		if ( '' !== $amount || $paid ) {
			$all[ $month ] = array( 'amount' => '' === $amount ? null : round( (float) $amount, 2 ), 'paid' => $paid );
		}
		update_option( self::INVOICES, $all, false );
	}

	/* ---------- Righe ---------- */

	/** @return array<string,mixed> */
	private static function blank(): array {
		return array( 'id' => 0, 'kind' => 'stay', 'status' => '', 'cost' => null, 'note' => '', 'issue' => '', 'done_at' => null, 'done_by' => 0, 'score' => 0, 'score_src' => '', 'score_note' => '' );
	}

	/** @return array<string,array<string,mixed>> Per riferimento. */
	private static function rows( string $from, string $to ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE day BETWEEN %s AND %s ORDER BY day, id', $from, $to ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$out[ $r['ref'] ] = $r;
		}
		return $out;
	}

	/** @return array<string,mixed>|null */
	private static function row( string $ref ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE ref = %s', $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: null;
	}

	/** @param array<string,mixed> $f */
	public static function put( string $ref, string $day, array $f ): void {
		global $wpdb;
		$f['updated_at'] = Util::now_mysql();
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (ref, day, kind, updated_at) VALUES (%s, %s, %s, %s)', $ref, $day, str_starts_with( $ref, 'x:' ) ? 'extra' : 'stay', $f['updated_at'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->update( self::table(), $f, array( 'ref' => $ref ) );
	}

	public static function add_extra( string $day, string $note ): string {
		$ref = 'x:' . Util::uuid4();
		self::put( $ref, $day, array( 'note' => $note ) );
		return $ref;
	}

	public static function remove_extra( string $ref ): bool {
		global $wpdb;
		return str_starts_with( $ref, 'x:' ) && 1 === (int) $wpdb->delete( self::table(), array( 'ref' => $ref, 'kind' => 'extra' ) );
	}

	/** La pulizia con questo riferimento, solo se esiste davvero. @return array<string,mixed>|null */
	public static function find( string $ref ): ?array {
		$day = str_starts_with( $ref, 'd:' ) ? substr( $ref, 2 ) : (string) ( self::row( $ref )['day'] ?? '' );
		foreach ( Util::is_date( $day ) ? self::jobs( $day, $day ) : array() as $j ) {
			if ( $ref === $j['ref'] ) {
				return $j;
			}
		}
		return null;
	}

	/** Cambia il giorno di partenza: note e altro seguono la prenotazione. */
	public static function move( string $old, string $new ): void {
		global $wpdb;
		$r = self::row( "d:{$old}" );
		if ( $r && 'done' !== $r['status'] && ! self::find( "d:{$old}" ) && ! self::row( "d:{$new}" ) ) {
			$wpdb->update( self::table(), array( 'ref' => "d:{$new}", 'day' => $new ), array( 'id' => (int) $r['id'] ) );
		}
	}

	/* ---------- Elenco ---------- */

	/**
	 * Pulizie tra due giorni, compresi.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function jobs( string $from, string $to ): array {
		$all  = array_values( array_filter( Bookings::dedupe( Bookings::in_range( Util::add_days( $from, -1 ), Util::add_days( $to, 90 ) ) ), static fn( $b ) => 'confirmed' === $b['status'] && ! str_starts_with( (string) $b['uid'], 'test:' ) ) );
		usort( $all, static fn( $a, $b ) => strcmp( $a['arrival'], $b['arrival'] ) );
		$rows = self::rows( $from, $to );
		$next = static function ( string $day ) use ( $all ): ?array {
			foreach ( $all as $b ) {
				if ( $b['arrival'] >= $day ) {
					return $b;
				}
			}
			return null;
		};
		$out  = array();
		foreach ( $all as $b ) {
			$d = (string) $b['departure'];
			if ( $d < $from || $d > $to || isset( $out[ "d:{$d}" ] ) ) {
				continue;
			}
			$out[ "d:{$d}" ] = self::job( "d:{$d}", $d, $b, $next( $d ), $rows[ "d:{$d}" ] ?? array() );
		}
		foreach ( $rows as $ref => $r ) {
			if ( 'extra' === $r['kind'] ) {
				$out[ $ref ] = self::job( $ref, (string) $r['day'], null, $next( (string) $r['day'] ), $r );
			}
		}
		$out = array_values( $out );
		usort( $out, static fn( $a, $b ) => strcmp( $a['day'] . $a['ref'], $b['day'] . $b['ref'] ) );
		return $out;
	}

	/** @param array<string,mixed>|null $b @param array<string,mixed>|null $n @param array<string,mixed> $r @return array<string,mixed> */
	private static function job( string $ref, string $day, ?array $b, ?array $n, array $r ): array {
		$r += self::blank();
		foreach ( array( 'status', 'note', 'issue', 'score_src', 'score_note' ) as $k ) {
			$r[ $k ] = (string) $r[ $k ]; // In tabella può esserci NULL.
		}
		return array(
			'ref'     => $ref,
			'day'     => $day,
			'booking' => $b,
			'next'    => $n,
			'same'    => $n && $n['arrival'] === $day,
			'cost'    => 'skipped' === $r['status'] ? 0.0 : ( null !== $r['cost'] ? (float) $r['cost'] : self::rate( $day ) ),
			'row'     => $r,
		);
	}

	/** @param array<string,mixed> $b */
	public static function people( array $b ): string {
		$a = (int) $b['adults'];
		$c = (int) $b['children'];
		return implode( ' + ', array_filter( array( $a ? $a . ( 1 === $a ? ' adulto' : ' adulti' ) : '', $c ? $c . ( 1 === $c ? ' bambino' : ' bambini' ) : '' ) ) );
	}

	/** Vista per l'app. Chi pulisce non vede costi, voti, recapiti; i nomi solo se lo permetti. @param array<string,mixed> $j @return array<string,mixed> */
	public static function view( array $j, bool $manage ): array {
		$names = $manage || Settings::get( 'calendar.staff_sees_names', true );
		$who   = static fn( ?array $b ): ?array => $b ? array(
			'name'   => $names ? ( trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite' ) : 'Ospite',
			'people' => self::people( $b ),
		) : null;
		$r     = $j['row'];
		$n     = $j['next'];
		$v     = array(
			'ref'    => $j['ref'],
			'day'    => $j['day'],
			'label'  => ucfirst( wp_date( 'l j F', (int) strtotime( $j['day'] . ' 12:00 UTC' ) ) ),
			'extra'  => 'extra' === $r['kind'],
			'leaves' => $who( $j['booking'] ),
			'from'   => $j['booking'] ? (string) Settings::get( 'property.checkout_time', '11:00' ) : '',
			'next'   => $n ? $who( $n ) + array( 'day' => (string) $n['arrival'], 'label' => wp_date( 'D j M', (int) strtotime( $n['arrival'] . ' 12:00 UTC' ) ) ) : null,
			'same'   => (bool) $j['same'],
			'by'     => $j['same'] ? (string) Settings::get( 'property.checkin_time', '15:00' ) : '',
			'status' => (string) $r['status'],
			'note'   => (string) $r['note'],
			'issue'  => (string) $r['issue'],
			'done'   => $r['done_at'] ? wp_date( 'j M, H:i', Util::mysql_to_ts( (string) $r['done_at'] ) ) : '',
		);
		return $manage ? $v + array( 'cost' => $j['cost'], 'channel' => $j['booking'] ? Channels::label( (string) $j['booking']['channel'] ) : '' ) : $v;
	}

	/**
	 * Riepilogo per mese, dal più recente.
	 *
	 * @return array<string,array{n:int,cost:float,scores:int[],jobs:array<int,array<string,mixed>>}>
	 */
	public static function months( string $from, string $to ): array {
		$out = array();
		foreach ( self::jobs( $from, $to ) as $j ) {
			$m = substr( $j['day'], 0, 7 );
			$out[ $m ] ??= array( 'n' => 0, 'cost' => 0.0, 'scores' => array(), 'jobs' => array() );
			$out[ $m ]['jobs'][] = $j;
			if ( 'skipped' !== $j['row']['status'] ) {
				++$out[ $m ]['n'];
				$out[ $m ]['cost'] += $j['cost'];
			}
			if ( (int) $j['row']['score'] ) {
				$out[ $m ]['scores'][] = (int) $j['row']['score'];
			}
		}
		krsort( $out );
		return $out;
	}

	/** Programma di un mese da incollare su WhatsApp. */
	public static function text( string $month ): string {
		$from  = $month . '-01';
		$to    = gmdate( 'Y-m-t', (int) strtotime( $from . ' UTC' ) );
		$lines = array( Settings::get( 'property.name', 'Casa Volterra' ) . ', pulizie di ' . wp_date( 'F Y', (int) strtotime( $from . ' 12:00 UTC' ) ), '' );
		foreach ( self::jobs( $from, $to ) as $j ) {
			if ( 'skipped' === $j['row']['status'] ) {
				continue;
			}
			$v       = self::view( $j, false );
			$lines[] = wp_date( 'D j', (int) strtotime( $j['day'] . ' 12:00 UTC' ) ) . ( $v['from'] ? ', dalle ' . $v['from'] : '' ) . ( $v['same'] ? ' alle ' . $v['by'] . ' (stesso giorno arrivano in ' . max( 1, (int) $j['next']['adults'] + (int) $j['next']['children'] ) . ')' : ( $v['next'] ? ' (prossimo arrivo ' . $v['next']['label'] . ')' : '' ) ) . ( '' !== $v['note'] ? '. ' . $v['note'] : '' );
		}
		return implode( "\n", count( $lines ) > 2 ? $lines : array_merge( $lines, array( 'Nessuna pulizia.' ) ) );
	}

	/**
	 * Prenotazioni e pulizie da mandare a chi pulisce: date, persone e orari, mai i prezzi.
	 *
	 * @param string $month Primo mese, AAAA-MM.
	 */
	public static function message( string $month, int $months = 1, bool $names = false ): string {
		$from = max( Util::today(), $month . '-01' );
		$last = gmdate( 'Y-m', (int) strtotime( $month . '-01 +' . ( max( 1, min( 6, $months ) ) - 1 ) . ' month UTC' ) );
		$to   = gmdate( 'Y-m-t', (int) strtotime( $last . '-01 UTC' ) );
		$f    = static fn( string $p, string $d ): string => wp_date( $p, (int) strtotime( $d . ' 12:00 UTC' ) );
		$out  = array( '*' . Settings::get( 'property.name', 'Casa Volterra' ) . ', ' . ( $last === $month ? $f( 'F Y', $month . '-01' ) : 'da ' . $f( 'F Y', $month . '-01' ) . ' a ' . $f( 'F Y', $last . '-01' ) ) . '*' );
		$n    = 0;
		foreach ( self::jobs( $from, Util::add_days( $to, 60 ) ) as $j ) {
			$b = $j['booking'];
			if ( 'skipped' === $j['row']['status'] || ( $b ? (string) $b['arrival'] : $j['day'] ) > $to ) {
				continue;
			}
			++$n;
			$l   = array( '' );
			$ends = (string) Settings::get( 'property.checkout_time', '11:00' );
			if ( $b ) {
				$p   = (int) $b['adults'] + (int) $b['children'];
				$l[] = '*' . $n . '. ' . $f( 'D j M', (string) $b['arrival'] ) . ' → ' . $f( 'D j M', (string) $b['departure'] ) . '*';
				$l[] = ( $names ? ( trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite' ) . ', ' : '' ) . ( $p ? $p . ( 1 === $p ? ' persona' : ' persone' ) . ( (int) $b['children'] ? ' (' . self::people( $b ) . ')' : '' ) : 'numero di persone da confermare' ) . ', ' . (int) $b['nights'] . ( 1 === (int) $b['nights'] ? ' notte' : ' notti' );
				$l[] = 'Pulizia: ' . $f( 'l j', $j['day'] ) . ' dalle ' . $ends . ( $j['same'] ? ' alle ' . Settings::get( 'property.checkin_time', '15:00' ) . ' ⚠️ lo stesso giorno arrivano i prossimi' : '' );
			} else {
				$l[] = '*' . $n . '. ' . $f( 'D j M', $j['day'] ) . ', pulizia in più*';
			}
			if ( '' !== $j['row']['note'] ) {
				$l[] = 'Nota: ' . $j['row']['note'];
			}
			array_push( $out, ...$l );
		}
		if ( ! $n ) {
			array_push( $out, '', 'Nessuna prenotazione.' );
		}
		return implode( "\n", $out );
	}

	/** Copia i voti dal vecchio plugin finché c'è, senza toccarlo e senza sovrascrivere quelli messi qui. */
	public static function import_scores(): int {
		$n = 0;
		foreach ( (array) get_option( 'cvcal_reviews', array() ) as $id => $v ) {
			$b = Bookings::find_by_uid( 'smoobu:' . $id );
			$s = (int) ( $v['score'] ?? 0 );
			if ( ! $b || $s < 1 || $s > 5 || (int) ( self::row( 'd:' . $b['departure'] )['score'] ?? 0 ) ) {
				continue;
			}
			self::put( 'd:' . $b['departure'], (string) $b['departure'], array( 'score' => $s, 'score_src' => sanitize_text_field( (string) ( $v['src'] ?? '' ) ), 'score_note' => sanitize_textarea_field( (string) ( $v['note'] ?? '' ) ) ) );
			++$n;
		}
		return $n;
	}
}
