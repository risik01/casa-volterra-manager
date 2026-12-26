<?php
namespace CVM\Checkin;

use CVM\Crypto;
use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Una riga per prenotazione. I dati delle persone sono cifrati; il riepilogo della tassa resta per i cinque anni di legge. */
final class Store {

	public static function table(): string {
		return Installer::table( 'checkins' );
	}

	/** @return array<string,mixed> */
	public static function get( int $booking_id ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE booking_id = %d', $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $r ?: array( 'booking_id' => $booking_id, 'status' => '', 'guests' => '', 'summary' => '', 'tax_due' => 0, 'tax_paid' => 0, 'tax_refunded' => 0, 'tax_waived' => 0, 'tax_log' => '', 'tax_method' => '', 'stripe_session' => '', 'stripe_mode' => '', 'stripe_intent' => '', 'identified_at' => null, 'police_status' => '', 'police_at' => null, 'police_note' => '', 'police_fix' => '', 'stat_status' => '', 'stat_at' => null, 'stat_note' => '', 'stat_hash' => '', 'stat_ref' => '', 'docs' => '', 'contract' => '', 'notified_at' => null, 'info_at' => null, 'submitted_at' => null, 'paid_at' => null );
	}

	/** @param array<string,mixed> $f */
	public static function put( int $booking_id, array $f ): void {
		global $wpdb;
		$f['updated_at'] = Util::now_mysql();
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (booking_id, updated_at) VALUES (%d, %s)', $booking_id, $f['updated_at'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->update( self::table(), $f, array( 'booking_id' => $booking_id ) );
	}

	/** @param array<string,mixed> $row @return array<int,array<string,mixed>> */
	public static function guests( array $row ): array {
		$g = json_decode( Crypto::decrypt( (string) $row['guests'] ), true );
		return is_array( $g ) ? $g : array();
	}

	/** Un pagamento si registra una volta sola, anche se webhook e ritorno dell'ospite arrivano insieme. */
	public static function settle( int $booking_id, string $session, float $amount, string $intent ): bool {
		global $wpdb;
		$now = Util::now_mysql();
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET tax_paid = tax_paid + %f, stripe_session = '', stripe_intent = %s, tax_method = 'stripe', paid_at = %s, updated_at = %s WHERE booking_id = %d AND stripe_session = %s", $amount, $intent, $now, $now, $booking_id, $session ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<int,array<string,mixed>> */
	public static function where( string $sql, array $args = array() ): array {
		global $wpdb;
		$q = 'SELECT * FROM ' . self::table() . ' WHERE ' . $sql;
		return (array) $wpdb->get_results( $args ? $wpdb->prepare( $q, $args ) : $q, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
