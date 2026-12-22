<?php
namespace CVM\Police;

use CVM\Crypto;
use CVM\Installer;
use CVM\Log;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Ricevute della Polizia: un PDF per giorno di invio, cifrato nel database. Nessuna funzione le cancella. */
final class Receipts {

	public static function table(): string {
		return Installer::table( 'receipts' );
	}

	/** @return array<string,array<string,mixed>> Giorno => dati, senza il PDF. */
	public static function all(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT day, size, sha256, fetched_at FROM ' . self::table() . ' ORDER BY day DESC', ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$out[ (string) $r['day'] ] = $r;
		}
		return $out;
	}

	public static function pdf( string $day ): string {
		global $wpdb;
		return Crypto::decrypt( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT pdf FROM ' . self::table() . ' WHERE day = %s', $day ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function save( string $day, string $pdf ): bool {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (day, pdf, size, sha256, fetched_at) VALUES (%s, %s, %d, %s, %s)', $day, Crypto::encrypt( $pdf ), strlen( $pdf ), hash( 'sha256', $pdf ), Util::now_mysql() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( false === $n || self::pdf( $day ) !== $pdf && 1 === $n ) {
			Log::error( 'police', 'Ricevuta scaricata ma non salvata: riprovo più tardi', array( 'giorno' => $day ) );
			return false;
		}
		return 1 === $n;
	}

	/** Giorni degli ultimi 30 per cui abbiamo inviato schedine e manca la ricevuta. @return string[] */
	public static function missing(): array {
		global $wpdb;
		$days = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT DATE(police_at) FROM ' . \CVM\Checkin\Store::table() . " WHERE police_status IN ('sent','partial') AND police_at >= %s AND police_at < %s", Util::add_days( Util::today(), -30 ) . ' 00:00:00', Util::today() . ' 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_values( array_diff( $days, array_keys( self::all() ) ) );
	}

	/** @param string[] $days */
	public static function fetch( array $days ): int {
		$c = new Client();
		$n = 0;
		$h = self::all();
		foreach ( $days as $d ) {
			if ( isset( $h[ $d ] ) || $d >= Util::today() ) {
				continue;
			}
			$pdf = $c->receipt( $d );
			$n  += '' !== $pdf && self::save( $d, $pdf ) ? 1 : 0;
		}
		if ( $n ) {
			Log::info( 'police', 'Ricevute di Alloggiati Web salvate', array( 'numero' => $n ) );
		}
		return $n;
	}

	/** Ogni 6 ore finché la ricevuta non c'è: il portale la tiene 30 giorni. */
	public static function auto(): void {
		if ( ! Client::configured() || get_transient( 'cvm_police_receipts' ) ) {
			return;
		}
		$m = self::missing();
		if ( ! $m ) {
			return;
		}
		set_transient( 'cvm_police_receipts', 1, 6 * HOUR_IN_SECONDS );
		try {
			self::fetch( $m );
		} catch ( \Throwable $e ) {
			Log::warning( 'police', 'Ricevute non scaricate: ' . $e->getMessage() );
		}
	}
}
