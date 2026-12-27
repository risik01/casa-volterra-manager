<?php
namespace CVM\Repo;

use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Messaggi con gli ospiti: ricevuti, inviati e in attesa.
 *
 * "dedupe" è unico: impedisce di salvare due volte lo stesso messaggio del portale
 * e di preparare due volte lo stesso messaggio automatico per una prenotazione.
 */
final class Messages {

	public const STATUS_LABELS = array(
		'received' => 'Ricevuto',
		'draft'    => 'Da approvare',
		'sending'  => 'Invio in corso',
		'sent'     => 'Inviato',
		'failed'   => 'Non inviato',
		'unknown'  => 'Esito incerto',
		'skipped'  => 'Annullato',
	);

	public static function table(): string {
		return Installer::table( 'messages' );
	}

	/**
	 * Inserisce se "dedupe" non esiste già. Restituisce 0 se c'era.
	 *
	 * @param array<string,mixed> $m
	 */
	public static function insert( array $m ): int {
		global $wpdb;
		$row = array(
			'booking_id'  => (int) $m['booking_id'],
			'external_id' => substr( (string) ( $m['external_id'] ?? '' ), 0, 64 ),
			'dedupe'      => substr( (string) $m['dedupe'], 0, 120 ),
			'direction'   => (string) ( $m['direction'] ?? 'host' ),
			'via'         => (string) ( $m['via'] ?? 'portal' ),
			'template'    => substr( (string) ( $m['template'] ?? '' ), 0, 30 ),
			'body'        => (string) $m['body'],
			'status'      => (string) ( $m['status'] ?? 'draft' ),
			'is_read'     => empty( $m['is_read'] ) ? 0 : 1,
			'message_at'  => (string) ( $m['message_at'] ?? Util::now_mysql() ),
			'created_at'  => Util::now_mysql(),
			'updated_at'  => Util::now_mysql(),
		);
		if ( self::find_by_dedupe( $row['dedupe'] ) ) {
			return 0;
		}
		// L'indice unico protegge anche da due giri contemporanei: in quel caso l'inserimento fallisce e basta.
		$prev = $wpdb->suppress_errors( true );
		$ok   = $wpdb->insert( self::table(), $row );
		$id   = (int) $wpdb->insert_id;
		$wpdb->suppress_errors( $prev );
		return $ok ? $id : 0;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $r ?: null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_by_dedupe( string $key ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE dedupe = %s', $key ), ARRAY_A ); // phpcs:ignore
		return $r ?: null;
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	public static function update( int $id, array $fields ): void {
		global $wpdb;
		$fields['updated_at'] = Util::now_mysql();
		$wpdb->update( self::table(), $fields, array( 'id' => $id ) );
	}

	/**
	 * Prenota l'invio: solo un processo alla volta passa da "da inviare" a "invio in corso".
	 *
	 * @param string[] $from
	 */
	public static function claim( int $id, array $from ): bool {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $from ), '%s' ) );
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'sending', updated_at = %s WHERE id = %d AND status IN ({$in})", array_merge( array( Util::now_mysql(), $id ), $from ) ) ); // phpcs:ignore
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_booking( int $booking_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d ORDER BY message_at ASC, id ASC', $booking_id ), ARRAY_A ); // phpcs:ignore
	}

	/**
	 * Messaggio inviato da qui che torna indietro dal portale: stesso testo, senza ancora l'ID del portale.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function find_echo( int $booking_id, string $body ): ?array {
		foreach ( self::for_booking( $booking_id ) as $m ) {
			if ( 'host' === $m['direction'] && 'portal' === $m['via'] && '' === $m['external_id'] && in_array( $m['status'], array( 'sent', 'sending', 'unknown' ), true ) && self::plain( $m['body'] ) === self::plain( $body ) ) {
				return $m;
			}
		}
		return null;
	}

	public static function has_external( int $booking_id, string $external_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE booking_id = %d AND external_id = %s', $booking_id, $external_id ) ); // phpcs:ignore
	}

	private static function plain( string $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Conversazioni: una riga per prenotazione, la più recente in alto.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function threads( int $limit = 60 ): array {
		global $wpdb;
		$t = self::table();
		$b = Bookings::table();
		return (array) $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				"SELECT b.id, b.first_name, b.last_name, b.channel, b.status, b.arrival, b.departure, x.last_at, x.unread,
				(SELECT m2.body FROM {$t} m2 WHERE m2.booking_id = b.id AND m2.status IN ('received','sent','unknown','failed') ORDER BY m2.message_at DESC, m2.id DESC LIMIT 1) AS last_body
				FROM {$b} b INNER JOIN (
					SELECT booking_id, MAX(message_at) AS last_at, SUM(CASE WHEN direction = 'guest' AND is_read = 0 THEN 1 ELSE 0 END) AS unread
					FROM {$t} WHERE status IN ('received','sent','unknown','failed') GROUP BY booking_id
				) x ON x.booking_id = b.id ORDER BY x.last_at DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * @param string[] $statuses
	 * @return array<int,array<string,mixed>>
	 */
	public static function by_status( array $statuses, int $limit = 100 ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT m.*, b.first_name, b.last_name, b.channel, b.arrival, b.departure FROM ' . self::table() . ' m INNER JOIN ' . Bookings::table() . " b ON b.id = m.booking_id WHERE m.status IN ({$in}) ORDER BY m.message_at ASC, m.id ASC LIMIT %d", array_merge( $statuses, array( $limit ) ) ), ARRAY_A ); // phpcs:ignore
	}

	/**
	 * @return array{unread:int,draft:int,failed:int}
	 */
	public static function counts(): array {
		global $wpdb;
		$r = (array) $wpdb->get_row( "SELECT SUM(CASE WHEN m.direction = 'guest' AND m.is_read = 0 THEN 1 ELSE 0 END) AS unread, SUM(CASE WHEN m.status = 'draft' THEN 1 ELSE 0 END) AS draft, SUM(CASE WHEN m.status IN ('failed','unknown') THEN 1 ELSE 0 END) AS failed FROM " . self::table() . ' m INNER JOIN ' . Bookings::table() . ' b ON b.id = m.booking_id', ARRAY_A ); // phpcs:ignore
		return array(
			'unread' => (int) ( $r['unread'] ?? 0 ),
			'draft'  => (int) ( $r['draft'] ?? 0 ),
			'failed' => (int) ( $r['failed'] ?? 0 ),
		);
	}

	/**
	 * @return string[] ID del portale dei messaggi appena segnati come letti.
	 */
	public static function mark_read( int $booking_id ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT external_id FROM ' . self::table() . " WHERE booking_id = %d AND direction = 'guest' AND is_read = 0", $booking_id ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET is_read = 1 WHERE booking_id = %d AND direction = 'guest'", $booking_id ) ); // phpcs:ignore
		return array_values( array_filter( array_map( 'strval', (array) $ids ) ) );
	}

	/**
	 * Ultimo messaggio ricevuto da un ospite per ogni portale, tra quelli arrivati da Beds24.
	 *
	 * @return array<string,string> portale => data e ora
	 */
	public static function last_guest_by_channel(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( 'SELECT b.channel AS c, MAX(m.message_at) AS t FROM ' . self::table() . ' m JOIN ' . Bookings::table() . " b ON b.id = m.booking_id WHERE m.direction = 'guest' AND m.dedupe LIKE 'b24:%' GROUP BY b.channel", ARRAY_A ); // phpcs:ignore
		return array_column( $rows, 't', 'c' );
	}

	/**
	 * Un invio interrotto a metà (server riavviato) non va ripetuto da solo: potrebbe essere partito.
	 */
	public static function release_stuck(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status = 'unknown', error = %s WHERE status = 'sending' AND updated_at < %s", 'Invio interrotto: controlla sul portale prima di rimandarlo.', Util::ts_to_mysql( time() - 10 * MINUTE_IN_SECONDS ) ) ); // phpcs:ignore
	}

	/**
	 * Cancella i messaggi dei soggiorni conclusi da tempo e quelli senza più prenotazione.
	 */
	public static function prune( int $months ): int {
		global $wpdb;
		$limit = gmdate( 'Y-m-d', strtotime( '-' . max( 1, $months ) . ' months' ) );
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE booking_id NOT IN (SELECT id FROM ' . Bookings::table() . ' WHERE departure >= %s)', $limit ) ); // phpcs:ignore
	}
}
