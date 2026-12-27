<?php
namespace CVM\Repo;

use CVM\Channels;
use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Accesso alla tabella delle prenotazioni.
 *
 * Una prenotazione normalizzata è un array con le colonne della tabella.
 * "uid" identifica la prenotazione tra le sincronizzazioni: sorgente:id_esterno.
 */
final class Bookings {

	/** Campi che, se cambiano, rendono la prenotazione "modificata". */
	private const TRACKED = array( 'status', 'arrival', 'departure', 'adults', 'children', 'first_name', 'last_name', 'channel', 'total', 'arrival_time' );

	/** Campi scrivibili da una sincronizzazione. */
	private const FIELDS = array(
		'uid', 'source', 'channel', 'external_id', 'channel_ref', 'unit_id', 'status', 'arrival', 'departure',
		'adults', 'children', 'first_name', 'last_name', 'email', 'phone', 'country', 'lang', 'arrival_time',
		'total', 'commission', 'currency', 'guest_notes', 'is_simulated', 'raw', 'booked_at',
	);

	public const STATUSES = array( 'confirmed', 'request', 'pending', 'cancelled', 'block' );

	/** Stati che occupano le date. "pending" = prenotazione dal sito in attesa di pagamento. */
	public const OCCUPYING = array( 'confirmed', 'request', 'pending', 'block' );

	/** Campi aggiornabili fuori dalla sincronizzazione (prenotazione diretta). */
	private const DIRECT_FIELDS = array(
		'status', 'public_token', 'quote', 'hold_expires', 'payment_status', 'amount_paid', 'balance_due',
		'external_id', 'total', 'first_name', 'last_name', 'email', 'phone', 'country', 'lang', 'arrival_time',
		'guest_notes', 'adults', 'children', 'channel_ref',
	);

	public static function table(): string {
		return Installer::table( 'bookings' );
	}

	/**
	 * Inserisce o aggiorna. Le note interne non vengono mai toccate dalla sincronizzazione.
	 *
	 * @param array<string,mixed> $b
	 * @return array{id:int,change:string,before:?array,after:array}
	 */
	public static function upsert( array $b ): array {
		global $wpdb;
		$b = self::normalize( $b );
		if ( '' === $b['uid'] || ! Util::is_date( $b['arrival'] ) || ! Util::is_date( $b['departure'] ) ) {
			throw new \InvalidArgumentException( 'Prenotazione senza uid o con date non valide.' );
		}

		if ( 'smoobu' === $b['source'] && 'confirmed' === $b['status'] && in_array( $b['uid'], (array) get_option( 'cvm_cancelled_by_hand', array() ), true ) ) {
			$b['status'] = 'cancelled'; // Su Smoobu è rimasta confermata, sul portale no.
		}

		$existing = self::find_by_uid( $b['uid'] );
		$now      = Util::now_mysql();
		$row      = array_intersect_key( $b, array_flip( self::FIELDS ) );
		$row['nights']    = Util::nights( $b['arrival'], $b['departure'] );
		$row['synced_at'] = $now;

		if ( '' === $row['lang'] ) { // Beds24 spesso non la manda: si tiene quella già nota.
			$row['lang'] = $existing && '' !== (string) $existing['lang'] ? $existing['lang'] : self::twin_lang( $b );
		}

		if ( ! $existing ) {
			$row['created_at'] = $now;
			$row['updated_at'] = $now;
			$wpdb->insert( self::table(), $row );
			$id = (int) $wpdb->insert_id;
			return array(
				'id'     => $id,
				'change' => 'created',
				'before' => null,
				'after'  => self::find( $id ) ?? $row,
			);
		}

		// L'email scritta dall'ospite nel check-in vale più di quella finta del portale.
		if ( '' === \CVM\Guests\Store::real_email( (string) $row['email'] ) && '' !== \CVM\Guests\Store::real_email( (string) $existing['email'] ) ) {
			$row['email'] = $existing['email'];
		}

		$changed = false;
		foreach ( self::TRACKED as $f ) {
			if ( (string) $existing[ $f ] !== (string) $row[ $f ] ) {
				// I decimali arrivano dal DB come "120.00".
				if ( in_array( $f, array( 'total' ), true ) && (float) $existing[ $f ] === (float) $row[ $f ] ) {
					continue;
				}
				$changed = true;
				break;
			}
		}
		if ( $changed ) {
			$row['updated_at'] = $now;
		}
		$wpdb->update( self::table(), $row, array( 'id' => (int) $existing['id'] ) );

		$change = 'unchanged';
		if ( $changed ) {
			$change = ( 'cancelled' === $row['status'] && 'cancelled' !== $existing['status'] ) ? 'cancelled' : 'updated';
		}
		return array(
			'id'     => (int) $existing['id'],
			'change' => $change,
			'before' => $existing,
			'after'  => self::find( (int) $existing['id'] ) ?? $row,
		);
	}

	/** Solo soggiorni passati letti da Smoobu: le date future non si liberano da qui. @param array<string,mixed> $b */
	public static function can_mark( array $b ): bool {
		return 'smoobu' === $b['source'] && in_array( $b['status'], array( 'confirmed', 'cancelled' ), true ) && (string) $b['departure'] <= Util::today() && ( 'confirmed' === $b['status'] || in_array( $b['uid'], (array) get_option( 'cvm_cancelled_by_hand', array() ), true ) );
	}

	/** Segna cancellato un soggiorno passato, o torna indietro. Non cancella dati e non avvisa nessuno. */
	public static function mark_cancelled( int $id, bool $on ): bool {
		global $wpdb;
		$b = self::find( $id );
		if ( ! $b || ! self::can_mark( $b ) ) {
			return false;
		}
		$list = array_values( array_diff( (array) get_option( 'cvm_cancelled_by_hand', array() ), array( $b['uid'] ) ) );
		update_option( 'cvm_cancelled_by_hand', $on ? array_merge( $list, array( $b['uid'] ) ) : $list, false );
		$wpdb->update( self::table(), array( 'status' => $on ? 'cancelled' : 'confirmed', 'updated_at' => Util::now_mysql() ), array( 'id' => $id ) );
		\CVM\Log::info( 'admin', $on ? 'Prenotazione segnata come cancellata' : 'Prenotazione rimessa confermata', array( 'booking_id' => $id ) );
		return true;
	}

	/** Lingua della stessa prenotazione letta da Smoobu. @param array<string,mixed> $b */
	private static function twin_lang( array $b ): string {
		global $wpdb;
		if ( 'smoobu' === $b['source'] || 'direct' === $b['source'] || 'confirmed' !== $b['status'] ) {
			return '';
		}
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT lang FROM ' . self::table() . " WHERE source = 'smoobu' AND lang <> '' AND unit_id = %d AND ( ( channel_ref <> '' AND channel_ref = %s ) OR ( status = 'confirmed' AND arrival = %s AND departure = %s ) ) ORDER BY channel_ref = %s DESC LIMIT 1", $b['unit_id'], $b['channel_ref'], $b['arrival'], $b['departure'], $b['channel_ref'] ) ); // phpcs:ignore
	}

	/** Una volta sola: rimette la lingua alle prenotazioni passate da Smoobu a Beds24. */
	public static function inherit_lang(): void {
		global $wpdb;
		foreach ( (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE source = 'beds24' AND lang = '' AND status = 'confirmed'", ARRAY_A ) as $b ) { // phpcs:ignore
			$l = self::twin_lang( $b );
			if ( '' !== $l ) {
				self::set_lang( (int) $b['id'], $l );
			}
		}
	}

	public static function set_lang( int $id, string $lang ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'lang' => strtolower( substr( $lang, 0, 10 ) ) ), array( 'id' => $id ) );
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,mixed>
	 */
	public static function normalize( array $b ): array {
		$status = (string) ( $b['status'] ?? 'confirmed' );
		$out    = array(
			'uid'          => substr( (string) ( $b['uid'] ?? '' ), 0, 120 ),
			'source'       => substr( (string) ( $b['source'] ?? '' ), 0, 20 ),
			'channel'      => substr( (string) ( $b['channel'] ?? 'other' ), 0, 20 ),
			'external_id'  => substr( (string) ( $b['external_id'] ?? '' ), 0, 64 ),
			'channel_ref'  => substr( (string) ( $b['channel_ref'] ?? '' ), 0, 100 ),
			'unit_id'      => (int) ( $b['unit_id'] ?? 1 ),
			'status'       => in_array( $status, self::STATUSES, true ) ? $status : 'confirmed',
			'arrival'      => Util::to_date( (string) ( $b['arrival'] ?? '' ) ),
			'departure'    => Util::to_date( (string) ( $b['departure'] ?? '' ) ),
			'adults'       => max( 0, min( 255, (int) ( $b['adults'] ?? 0 ) ) ),
			'children'     => max( 0, min( 255, (int) ( $b['children'] ?? 0 ) ) ),
			'first_name'   => mb_substr( trim( (string) ( $b['first_name'] ?? '' ) ), 0, 100 ),
			'last_name'    => mb_substr( trim( (string) ( $b['last_name'] ?? '' ) ), 0, 100 ),
			'email'        => mb_substr( trim( (string) ( $b['email'] ?? '' ) ), 0, 190 ),
			'phone'        => mb_substr( trim( (string) ( $b['phone'] ?? '' ) ), 0, 50 ),
			'country'      => strtoupper( substr( trim( (string) ( $b['country'] ?? '' ) ), 0, 2 ) ),
			'lang'         => strtolower( substr( trim( (string) ( $b['lang'] ?? '' ) ), 0, 10 ) ),
			'arrival_time' => substr( trim( (string) ( $b['arrival_time'] ?? '' ) ), 0, 10 ),
			'total'        => round( (float) ( $b['total'] ?? 0 ), 2 ),
			'commission'   => round( (float) ( $b['commission'] ?? 0 ), 2 ),
			'currency'     => strtoupper( substr( (string) ( $b['currency'] ?? 'EUR' ), 0, 3 ) ),
			'guest_notes'  => isset( $b['guest_notes'] ) ? (string) $b['guest_notes'] : null,
			'is_simulated' => empty( $b['is_simulated'] ) ? 0 : 1,
			'raw'          => isset( $b['raw'] ) ? ( is_string( $b['raw'] ) ? $b['raw'] : wp_json_encode( $b['raw'] ) ) : null,
			'booked_at'    => $b['booked_at'] ?? null,
		);
		if ( 'block' === $out['status'] ) {
			$out['channel'] = 'block';
		}
		if ( null === $out['booked_at'] && 'direct' === $out['source'] ) {
			$out['booked_at'] = Util::now_mysql();
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_by_uid( string $uid ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE uid = %s', $uid ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/**
	 * Condizione SQL: lascia fuori la copia di Smoobu di una prenotazione arrivata anche da Beds24 con lo stesso
	 * riferimento. Da quel momento fa fede Beds24, anche se la prenotazione viene spostata o cancellata. La copia resta salvata.
	 */
	private static function current_copy(): string {
		$t = self::table();
		// Vrbo arriva a Beds24 da un calendario, con un riferimento diverso: lì valgono le date.
		return "NOT ({$t}.source = 'smoobu' AND EXISTS (SELECT 1 FROM {$t} bx WHERE bx.source = 'beds24' AND (({$t}.channel_ref <> '' AND bx.channel_ref = {$t}.channel_ref) OR ({$t}.channel = 'vrbo' AND bx.channel = 'vrbo' AND bx.status = {$t}.status AND bx.arrival = {$t}.arrival AND bx.departure = {$t}.departure))))";
	}

	/**
	 * Prenotazioni che toccano l'intervallo [from, to) di notti.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function in_range( string $from, string $to, bool $include_cancelled = false, int $unit_id = 0 ): array {
		global $wpdb;
		$sql    = 'SELECT * FROM ' . self::table() . ' WHERE departure > %s AND arrival < %s AND ' . self::current_copy();
		$params = array( $from, $to );
		if ( ! $include_cancelled ) {
			$sql .= " AND status <> 'cancelled'";
		}
		if ( $unit_id > 0 ) {
			$sql     .= ' AND unit_id = %d';
			$params[] = $unit_id;
		}
		$sql .= ' ORDER BY arrival ASC, id ASC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Se la stessa permanenza arriva da più sorgenti (per esempio storico Smoobu e Beds24),
	 * tiene quella con priorità più alta. Le cancellate non nascondono nulla.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function dedupe( array $rows ): array {
		$best = array();
		$out  = array();
		foreach ( $rows as $r ) {
			if ( 'cancelled' === $r['status'] ) {
				$out[] = $r;
				continue;
			}
			$key = $r['unit_id'] . '|' . $r['arrival'] . '|' . $r['departure'];
			if ( ! isset( $best[ $key ] ) || Channels::priority( (string) $r['source'] ) > Channels::priority( (string) $best[ $key ]['source'] ) ) {
				$best[ $key ] = $r;
			}
		}
		$out = array_merge( array_values( $best ), $out );
		usort( $out, static fn( $a, $b ) => strcmp( $a['arrival'], $b['arrival'] ) ?: ( (int) $a['id'] <=> (int) $b['id'] ) );
		return $out;
	}

	/**
	 * Segna come cancellate le prenotazioni future di una sorgente che non sono più
	 * arrivate in una sincronizzazione completa (eliminate o annullate sul portale).
	 *
	 * @param string[] $seen_uids
	 * @return array<int,array<string,mixed>> Le prenotazioni cancellate.
	 */
	public static function cancel_missing( string $source, array $seen_uids, string $from, string $to, ?string $uid_prefix = null ): array {
		global $wpdb;
		$sql    = 'SELECT * FROM ' . self::table() . " WHERE source = %s AND status <> 'cancelled' AND departure > %s AND arrival < %s";
		$params = array( $source, $from, $to );
		if ( null !== $uid_prefix ) {
			$sql     .= ' AND uid LIKE %s';
			$params[] = $wpdb->esc_like( $uid_prefix ) . '%';
		}
		$rows      = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore
		$seen      = array_flip( $seen_uids );
		$cancelled = array();
		foreach ( (array) $rows as $r ) {
			if ( isset( $seen[ $r['uid'] ] ) ) {
				continue;
			}
			$wpdb->update(
				self::table(),
				array(
					'status'     => 'cancelled',
					'updated_at' => Util::now_mysql(),
				),
				array( 'id' => (int) $r['id'] )
			);
			$r['status'] = 'cancelled';
			$cancelled[] = $r;
		}
		return $cancelled;
	}

	public static function set_internal_notes( int $id, string $notes ): bool {
		global $wpdb;
		return false !== $wpdb->update(
			self::table(),
			array(
				'internal_notes' => $notes,
				'updated_at'     => Util::now_mysql(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Dopo aver inviato a Beds24 un blocco creato qui, la riga prende l'identità
	 * Beds24: così la sincronizzazione aggiorna la stessa riga invece di duplicarla.
	 */
	public static function set_identity( int $id, string $uid, string $source, string $external_id, bool $simulated ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'uid'          => substr( $uid, 0, 120 ),
				'source'       => $source,
				'external_id'  => $external_id,
				'is_simulated' => $simulated ? 1 : 0,
				'updated_at'   => Util::now_mysql(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Aggiorna campi della prenotazione diretta (pagamenti, stato, token).
	 *
	 * @param array<string,mixed> $fields
	 */
	public static function set_email( int $id, string $email ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'email' => $email, 'updated_at' => Util::now_mysql() ), array( 'id' => $id ) );
	}

	public static function update_fields( int $id, array $fields ): bool {
		global $wpdb;
		$row = array_intersect_key( $fields, array_flip( self::DIRECT_FIELDS ) );
		if ( isset( $row['quote'] ) && ! is_string( $row['quote'] ) ) {
			$row['quote'] = wp_json_encode( $row['quote'] );
		}
		if ( isset( $row['status'] ) && ! in_array( $row['status'], self::STATUSES, true ) ) {
			unset( $row['status'] );
		}
		if ( ! $row ) {
			return false;
		}
		$row['updated_at'] = Util::now_mysql();
		return false !== $wpdb->update( self::table(), $row, array( 'id' => $id ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_by_token( string $token ): ?array {
		global $wpdb;
		if ( strlen( $token ) < 20 ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE public_token = %s AND source = 'direct'", $token ), ARRAY_A ); // phpcs:ignore
		if ( ! $row || ! hash_equals( (string) $row['public_token'], $token ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Prenotazioni del sito già copiate in Beds24, indicizzate per ID Beds24.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function direct_mirrors(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT id, external_id, status FROM ' . self::table() . " WHERE source = 'direct' AND external_id <> ''", ARRAY_A ); // phpcs:ignore
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['external_id'] ] = $r;
		}
		return $out;
	}

	/**
	 * Prenotazioni del sito in attesa di pagamento con il tempo scaduto.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function expired_holds( string $now ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE source = 'direct' AND status = 'pending' AND hold_expires IS NOT NULL AND hold_expires < %s", $now ), ARRAY_A ); // phpcs:ignore
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Quante prenotazioni confermate hanno usato un codice sconto.
	 */
	public static function promo_uses( string $code ): int {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"promo_code":"' . $code . '"' ) . '%';
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE source = 'direct' AND status IN ('confirmed','pending') AND quote LIKE %s", $like ) ); // phpcs:ignore
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( self::table(), array( 'id' => $id ) );
	}

	public static function purge_simulated(): int {
		global $wpdb;
		$n = (int) $wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE is_simulated = 1' ); // phpcs:ignore
		// I pagamenti delle prenotazioni di prova se ne vanno con loro.
		$wpdb->query( 'DELETE FROM ' . Installer::table( 'payments' ) . ' WHERE booking_id NOT IN (SELECT id FROM ' . self::table() . ')' ); // phpcs:ignore
		return $n;
	}

	/**
	 * Prenotazione in corso in una data (arrivo <= giorno < partenza).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function current( string $day ): ?array {
		$rows = self::dedupe( self::in_range( $day, Util::add_days( $day, 1 ) ) );
		foreach ( $rows as $r ) {
			if ( in_array( $r['status'], array( 'confirmed', 'request' ), true ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Primo arrivo da oggi (compreso) in avanti.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function next_arrival( string $from_day ): ?array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . " WHERE arrival >= %s AND status IN ('confirmed','request') AND " . self::current_copy() . ' ORDER BY arrival ASC LIMIT 5', // phpcs:ignore
				$from_day
			),
			ARRAY_A
		);
		$rows = self::dedupe( (array) $rows );
		return $rows[0] ?? null;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function arrivals( string $day ): array {
		return array_values(
			array_filter(
				self::dedupe( self::in_range( $day, Util::add_days( $day, 1 ) ) ),
				static fn( $r ) => $r['arrival'] === $day && in_array( $r['status'], array( 'confirmed', 'request' ), true )
			)
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function departures( string $day ): array {
		$rows = self::dedupe( self::in_range( Util::add_days( $day, -1 ), $day ) );
		return array_values(
			array_filter(
				$rows,
				static fn( $r ) => $r['departure'] === $day && in_array( $r['status'], array( 'confirmed', 'request' ), true )
			)
		);
	}

	/**
	 * Notti occupate e ricavo nel periodo [from, to).
	 *
	 * @return array{nights:int,available:int,revenue:float,occupancy:float}
	 */
	public static function occupancy( string $from, string $to ): array {
		$total_nights = Util::nights( $from, $to );
		$booked       = 0;
		$revenue      = 0.0;
		foreach ( self::dedupe( self::in_range( $from, $to ) ) as $r ) {
			if ( ! in_array( $r['status'], array( 'confirmed', 'request' ), true ) ) {
				continue;
			}
			$start   = max( $r['arrival'], $from );
			$end     = min( $r['departure'], $to );
			$n       = Util::nights( $start, $end );
			$booked += $n;
			$all     = max( 1, (int) $r['nights'] );
			$revenue += (float) $r['total'] * ( $n / $all );
		}
		return array(
			'nights'    => $booked,
			'available' => $total_nights,
			'revenue'   => round( $revenue, 2 ),
			'occupancy' => $total_nights > 0 ? round( $booked / $total_nights, 4 ) : 0.0,
		);
	}

	/**
	 * Elenco paginato per la schermata Prenotazioni.
	 *
	 * @param array<string,string> $f Filtri: from, to, channel, status, search.
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function search( array $f, int $page = 1, int $per_page = 25 ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $f['from'] ) && Util::is_date( $f['from'] ) ) {
			$where[]  = 'departure > %s';
			$params[] = $f['from'];
		}
		if ( ! empty( $f['to'] ) && Util::is_date( $f['to'] ) ) {
			$where[]  = 'arrival <= %s';
			$params[] = $f['to'];
		}
		if ( ! empty( $f['channel'] ) ) {
			$where[]  = 'channel = %s';
			$params[] = $f['channel'];
		}
		if ( ! empty( $f['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $f['status'];
		}
		if ( ! empty( $f['source'] ) ) {
			$where[]  = 'source = %s';
			$params[] = $f['source'];
		} else {
			$where[] = self::current_copy();
		}
		if ( ! empty( $f['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $f['search'] ) . '%';
			$where[]  = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR channel_ref LIKE %s OR external_id LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like, $like ) );
		}
		$order = ( isset( $f['order'] ) && 'asc' === $f['order'] ) ? 'ASC' : 'DESC';
		$w     = implode( ' AND ', $where );
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$w}";
		$total     = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$list_sql  = "SELECT * FROM {$table} WHERE {$w} ORDER BY arrival {$order}, id {$order} LIMIT %d OFFSET %d";
		$items     = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, max( 0, ( $page - 1 ) * $per_page ) ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Vista ridotta per API e calendario.
	 *
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	public static function to_public( array $r, bool $full = true ): array {
		$out = array(
			'id'           => (int) $r['id'],
			'uid'          => (string) $r['uid'],
			'source'       => (string) $r['source'],
			'channel'      => (string) $r['channel'],
			'status'       => (string) $r['status'],
			'arrival'      => (string) $r['arrival'],
			'departure'    => (string) $r['departure'],
			'nights'       => (int) $r['nights'],
			'adults'       => (int) $r['adults'],
			'children'     => (int) $r['children'],
			'first_name'   => (string) $r['first_name'],
			'last_name'    => (string) $r['last_name'],
			'lang'         => (string) $r['lang'],
			'country'      => (string) $r['country'],
			'arrival_time' => (string) $r['arrival_time'],
			'simulated'    => (bool) (int) $r['is_simulated'],
		);
		if ( $full ) {
			$out += array(
				'external_id'    => (string) $r['external_id'],
				'channel_ref'    => (string) $r['channel_ref'],
				'email'          => (string) $r['email'],
				'phone'          => (string) $r['phone'],
				'total'          => (float) $r['total'],
				'commission'     => (float) $r['commission'],
				'currency'       => (string) $r['currency'],
				'guest_notes'    => (string) ( $r['guest_notes'] ?? '' ),
				'internal_notes' => (string) ( $r['internal_notes'] ?? '' ),
				'booked_at'      => (string) ( $r['booked_at'] ?? '' ),
				'updated_at'     => (string) ( $r['updated_at'] ?? '' ),
				'payment_status' => (string) ( $r['payment_status'] ?? '' ),
				'amount_paid'    => (float) ( $r['amount_paid'] ?? 0 ),
			);
		}
		return $out;
	}
}
