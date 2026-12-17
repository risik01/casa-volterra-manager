<?php
namespace CVM\Repo;

use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Pagamenti delle prenotazioni dirette.
 *
 * kind:   deposit (acconto) · full (tutto) · balance (saldo) · security (cauzione)
 * status: pending (checkout aperto) · scheduled (saldo da addebitare) · processing ·
 *         paid · failed · expired · cancelled · refunded (anche parziale: vedi refunded) ·
 *         authorized (cauzione bloccata) · captured (cauzione trattenuta) · released
 */
final class Payments {

	public const KIND_LABELS = array(
		'deposit'  => 'Acconto',
		'full'     => 'Pagamento',
		'balance'  => 'Saldo',
		'security' => 'Cauzione',
	);

	public const STATUS_LABELS = array(
		'pending'    => 'In attesa',
		'scheduled'  => 'Programmato',
		'processing' => 'In corso',
		'paid'       => 'Pagato',
		'failed'     => 'Non riuscito',
		'expired'    => 'Scaduto',
		'cancelled'  => 'Annullato',
		'refunded'   => 'Rimborsato',
		'authorized' => 'Bloccata sulla carta',
		'captured'   => 'Trattenuta',
		'released'   => 'Liberata',
	);

	private const FIELDS = array(
		'booking_id', 'kind', 'amount', 'currency', 'status', 'mode', 'stripe_session', 'stripe_intent',
		'stripe_customer', 'stripe_method', 'refunded', 'captured', 'due_date', 'attempts', 'last_attempt',
		'error', 'paid_at',
	);

	public static function table(): string {
		return Installer::table( 'payments' );
	}

	/**
	 * @param array<string,mixed> $p
	 */
	public static function create( array $p ): int {
		global $wpdb;
		$row               = array_intersect_key( $p, array_flip( self::FIELDS ) );
		$row['amount']     = round( (float) ( $row['amount'] ?? 0 ), 2 );
		$row['created_at'] = Util::now_mysql();
		$row['updated_at'] = $row['created_at'];
		$wpdb->insert( self::table(), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string,mixed> $fields
	 */
	public static function update( int $id, array $fields ): void {
		global $wpdb;
		$row = array_intersect_key( $fields, array_flip( self::FIELDS ) );
		if ( ! $row ) {
			return;
		}
		$row['updated_at'] = Util::now_mysql();
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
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
	public static function find_by_session( string $session_id ): ?array {
		global $wpdb;
		if ( '' === $session_id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE stripe_session = %s', $session_id ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_by_intent( string $intent_id ): ?array {
		global $wpdb;
		if ( '' === $intent_id ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE stripe_intent = %s ORDER BY id DESC', $intent_id ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_booking( int $booking_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d ORDER BY id ASC', $booking_id ), ARRAY_A ); // phpcs:ignore
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Il pagamento di un certo tipo più recente.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function latest( int $booking_id, string $kind ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d AND kind = %s ORDER BY id DESC LIMIT 1', $booking_id, $kind ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	/**
	 * Saldi da addebitare oggi o già scaduti, compresi quelli falliti da riprovare.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function due_balances( string $today ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE kind = 'balance' AND status IN ('scheduled','failed') AND due_date IS NOT NULL AND due_date <= %s ORDER BY due_date ASC", $today ), ARRAY_A ); // phpcs:ignore
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function by_status( string $kind, string $status ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE kind = %s AND status = %s ORDER BY id ASC', $kind, $status ), ARRAY_A ); // phpcs:ignore
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Somma incassata (pagato meno rimborsato), cauzione esclusa salvo quanto trattenuto.
	 *
	 * @param array<int,array<string,mixed>> $payments
	 */
	public static function net_paid( array $payments ): float {
		$sum = 0.0;
		foreach ( $payments as $p ) {
			if ( 'security' === $p['kind'] ) {
				$sum += (float) $p['captured'] - (float) $p['refunded'];
				continue;
			}
			if ( in_array( $p['status'], array( 'paid', 'refunded' ), true ) ) {
				$sum += (float) $p['amount'] - (float) $p['refunded'];
			}
		}
		return round( $sum, 2 );
	}

	public static function delete_for_booking( int $booking_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'booking_id' => $booking_id ) );
	}
}
