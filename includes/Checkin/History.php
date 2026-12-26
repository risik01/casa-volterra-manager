<?php
namespace CVM\Checkin;

use CVM\Guests\Importer;
use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Storico della tassa di soggiorno preso da MyVikey: una riga per prenotazione, senza documenti né date di nascita. Nessuna funzione lo cancella. */
final class History {

	public static function init(): void {
		add_action( 'admin_post_cvm_tax_history', array( self::class, 'download' ) );
	}

	public static function table(): string {
		return Installer::table( 'tax_history' );
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  code varchar(40) NOT NULL,
  arrival date NOT NULL,
  departure date NULL,
  name varchar(190) NOT NULL DEFAULT '',
  channel varchar(40) NOT NULL DEFAULT '',
  guests int(10) unsigned NOT NULL DEFAULT 0,
  paying int(10) unsigned NULL,
  exempt int(10) unsigned NULL,
  nights int(10) unsigned NULL,
  rate decimal(6,2) NULL,
  amount decimal(8,2) NULL,
  police varchar(20) NOT NULL DEFAULT '',
  stats varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY code (code),
  KEY arrival (arrival)
) {$wpdb->get_charset_collate()};"
		);
	}

	/** Legge le colonne della tassa, se il file le ha. Ripetere aggiorna, non raddoppia. @param array<int,array<int,string>> $rows */
	public static function import( array $rows ): int {
		global $wpdb;
		$c = array();
		foreach ( $rows[0] ?? array() as $k => $h ) {
			$h       = trim( $h );
			$c[ $h ] = $c[ $h ] ?? $k; // "guests_num" compare due volte: vale la prima.
		}
		if ( ! isset( $c['resv_key'], $c['date_from'], $c['citytax_tot'] ) ) {
			return 0;
		}
		$seen = array();
		// Lo stesso soggiorno può comparire due volte (prenotazione del portale e blocco a mano): prima chi ha la tassa, poi chi non è un blocco.
		$rows = array_slice( $rows, 1 );
		$rank = static fn( array $r ): int => ( is_numeric( trim( (string) ( $r[ $c['citytax_tot'] ] ?? '' ) ) ) ? 0 : 2 ) + ( isset( $c['checkin_status'] ) && 'BLOCKED' === trim( (string) ( $r[ $c['checkin_status'] ] ?? '' ) ) ? 1 : 0 );
		usort( $rows, static fn( $a, $b ) => $rank( $a ) <=> $rank( $b ) );
		foreach ( $rows as $r ) {
			$g    = static fn( string $h ): string => isset( $c[ $h ] ) ? trim( (string) ( $r[ $c[ $h ] ] ?? '' ) ) : '';
			$code = mb_substr( $g( 'resv_key' ), 0, 40 );
			$arr  = Importer::date( $g( 'date_from' ) );
			if ( '' === $code || '' === $arr || isset( $seen[ $code ] ) || $arr > Util::today() ) {
				continue;
			}
			$seen[ $code ] = true;
			$num           = static fn( string $h ): ?float => is_numeric( $g( $h ) ) ? (float) $g( $h ) : null;
			$d             = array( 'code' => $code, 'arrival' => $arr, 'departure' => Importer::date( $g( 'date_to' ) ) ?: null, 'name' => mb_substr( $g( 'name' ), 0, 190 ), 'channel' => mb_substr( $g( 'channel' ), 0, 40 ), 'guests' => (int) $g( 'guests_num' ) );
			$d            += array( 'paying' => $num( 'num_paganti' ), 'exempt' => $num( 'num_esenti' ), 'nights' => $num( 'nights_count' ), 'rate' => $num( 'perperson_price' ), 'amount' => $num( 'citytax_tot_net' ) ?? $num( 'citytax_tot' ), 'police' => mb_substr( $g( 'portale_alloggiati_status' ), 0, 20 ), 'stats' => mb_substr( $g( 'ricestat_status' ), 0, 20 ) );
			$id            = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE code = %s', $code ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $id && null === $d['amount'] && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE arrival = %s LIMIT 1', $arr ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				unset( $seen[ $code ] );
				continue; // Doppione: l'appartamento è uno e quell'arrivo c'è già.
			}
			if ( $id ) { // Un file con meno colonne non svuota quello che c'è già.
				$wpdb->update( self::table(), array_filter( $d, static fn( $v ) => null !== $v && '' !== $v ), array( 'id' => $id ) );
			} else {
				$wpdb->insert( self::table(), $d );
			}
		}
		return count( $seen );
	}

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY arrival, id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function render(): void {
		$by = array();
		foreach ( self::all() as $r ) {
			$by[ substr( $r['arrival'], 0, 4 ) ][] = $r;
		}
		if ( ! $by ) {
			return;
		}
		krsort( $by );
		echo '<section class="cvm-card cvm-section"><h2>Storico da MyVikey</h2><p class="description">I conti fatti da MyVikey prima di questo plugin, senza documenti né date di nascita. "—" vuol dire che lì il check-in non era stato concluso. Non si cancella.</p><p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cvm_tax_history' ), 'cvm_tax_history' ) ) . '">Scarica tutto (CSV)</a></p>';
		foreach ( $by as $y => $list ) {
			$tot = array_sum( array_map( 'floatval', array_column( $list, 'amount' ) ) );
			echo '<details><summary><strong>' . (int) $y . '</strong>: ' . count( $list ) . ' prenotazioni, ' . esc_html( \CVM\Util::money( $tot ) ) . '</summary><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Arrivo</th><th>Ospite</th><th>Portale</th><th>Persone</th><th>Paganti × notti</th><th>Esenti</th><th>Tassa</th></tr></thead><tbody>';
			foreach ( $list as $r ) {
				$no = null === $r['amount'];
				echo '<tr><td>' . esc_html( Util::format_date_it( $r['arrival'], false ) ) . '</td><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( $r['channel'] ) . '</td><td>' . (int) $r['guests'] . '</td><td>' . ( $no ? '—' : (int) $r['paying'] . ' × ' . (int) $r['nights'] ) . '</td><td>' . ( $no ? '—' : (int) $r['exempt'] ) . '</td><td>' . esc_html( $no ? '—' : Util::money( (float) $r['amount'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div></details>';
		}
		echo '</section>';
	}

	public static function csv(): string {
		$f = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $f, array( 'Codice', 'Arrivo', 'Partenza', 'Ospite', 'Portale', 'Persone', 'Paganti', 'Esenti', 'Notti tassate', 'Tariffa', 'Tassa', 'Polizia (MyVikey)', 'Statistiche (MyVikey)' ), ';', '"', '' );
		foreach ( self::all() as $r ) {
			unset( $r['id'] );
			foreach ( array( 'rate', 'amount' ) as $k ) {
				$r[ $k ] = null === $r[ $k ] ? '' : number_format( (float) $r[ $k ], 2, ',', '' );
			}
			// Una cella che inizia con = + - @ diventerebbe una formula in Excel.
			fputcsv( $f, array_map( static fn( $v ) => preg_match( '/^[=+\-@\t]/', (string) $v ) ? "'" . $v : (string) $v, array_values( $r ) ), ';', '"', '' );
		}
		rewind( $f );
		$o = "\xEF\xBB\xBF" . stream_get_contents( $f );
		fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $o;
	}

	public static function download(): void {
		check_admin_referer( 'cvm_tax_history' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tassa-soggiorno-storico.csv"' );
		echo self::csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
