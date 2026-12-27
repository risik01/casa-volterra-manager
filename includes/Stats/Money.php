<?php
namespace CVM\Stats;

use CVM\Import\SmoobuClient;
use CVM\Import\SmoobuImporter;
use CVM\Installer;
use CVM\Log;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Di che cosa è fatto il prezzo di ogni prenotazione: pulizie, supplementi, sconti, commissione. Arriva da Smoobu e resta qui anche dopo la disdetta. Nessuna funzione lo cancella, tranne il profilo Booking dell'ospite che scade (Portal::forget). */
final class Money {

	public const FROM  = '2015-01-01';
	private const STEP = 20;

	public static function table(): string {
		return Installer::table( 'booking_money' );
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  uid varchar(120) NOT NULL,
  base decimal(10,2) NULL,
  cleaning decimal(10,2) NULL,
  extras decimal(10,2) NULL,
  discount decimal(10,2) NULL,
  commission decimal(10,2) NULL,
  city_tax decimal(10,2) NULL,
  gross decimal(10,2) NULL,
  guests tinyint(3) unsigned NULL,
  genius tinyint(1) unsigned NULL,
  genius_pct tinyint(3) unsigned NULL,
  refundable tinyint(1) unsigned NULL,
  portal_commission decimal(10,2) NULL,
  profile text NULL,
  profile_until date NULL,
  elements longtext NULL,
  details text NULL,
  fetched_at datetime NULL,
  PRIMARY KEY  (uid)
) {$wpdb->get_charset_collate()};"
		);
	}

	/** Somma le voci del prezzo per tipo. @param mixed $list @return array<string,float|null> */
	public static function split( $list ): array {
		$o = array( 'base' => null, 'cleaning' => null, 'extras' => null, 'discount' => null );
		foreach ( is_array( $list ) ? $list : array() as $e ) {
			if ( ! is_array( $e ) || ! is_numeric( $e['amount'] ?? null ) || ! empty( $e['priceIncludedInId'] ) ) {
				continue; // Una voce compresa in un'altra non si conta due volte.
			}
			$t = (string) ( $e['type'] ?? '' );
			$a = (float) $e['amount'];
			$k = 'basePrice' === $t ? 'base' : ( 'cleaningFee' === $t || preg_match( '/pulizi|cleaning/i', (string) ( $e['name'] ?? '' ) ) ? 'cleaning' : ( in_array( $t, array( 'longStayDiscount', 'coupon' ), true ) || $a < 0 ? 'discount' : 'extras' ) );
			$o[ $k ] = round( (float) $o[ $k ] + $a, 2 );
		}
		return $o;
	}

	/** Dall'elenco: le voci del prezzo. @param array<string,mixed> $r */
	public static function from_list( string $uid, array $r ): void {
		$list = $r['priceElements'] ?? $r['price-elements'] ?? null;
		if ( is_array( $list ) ) {
			self::put( $uid, self::split( $list ) + array( 'elements' => (string) wp_json_encode( $list ) ) );
		}
	}

	/** @param array<string,mixed> $f */
	public static function put( string $uid, array $f ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (uid) VALUES (%s)', $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$f = array_filter( $f, static fn( $v ) => null !== $v ); // Un valore che non arriva più non toglie quello già salvato.
		if ( $f ) {
			$wpdb->update( self::table(), $f, array( 'uid' => $uid ) );
		}
	}

	/** Primo passo: tutte le prenotazioni passate, dalla prima. @return array<string,int> */
	public static function start( ?SmoobuClient $c = null ): array {
		global $wpdb;
		$s = SmoobuImporter::run( self::FROM, Util::today(), false, $c );
		// Le più recenti si rileggono: la commissione a volte arriva dopo.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' m JOIN ' . \CVM\Repo\Bookings::table() . ' b ON b.uid = m.uid SET m.fetched_at = NULL WHERE b.arrival >= %s', Util::add_days( Util::today(), -60 ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $s + array( 'left' => self::left() );
	}

	private static function sql(): string {
		return 'FROM ' . \CVM\Repo\Bookings::table() . ' b LEFT JOIN ' . self::table() . " m ON m.uid = b.uid WHERE b.source = 'smoobu' AND b.status = 'confirmed' AND m.fetched_at IS NULL";
	}

	public static function left(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) ' . self::sql() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Secondo passo, a gruppi: commissione e tassa si leggono una prenotazione alla volta. */
	public static function next( ?SmoobuClient $c = null ): int {
		global $wpdb;
		$c = $c ?? SmoobuClient::from_settings();
		foreach ( (array) $wpdb->get_results( 'SELECT b.uid, b.external_id ' . self::sql() . ' ORDER BY b.arrival DESC LIMIT ' . self::STEP, ARRAY_A ) as $b ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			try {
				$r = $c->request( 'GET', '/api/reservations/' . rawurlencode( (string) $b['external_id'] ), array( 'includePriceElements' => 'true' ) );
			} catch ( \RuntimeException $e ) {
				if ( ! str_contains( $e->getMessage(), 'HTTP 404' ) ) {
					throw $e;
				}
				$r = array(); // Su Smoobu non c'è più: resta quello che sappiamo.
			}
			$num = static fn( string $k ): ?float => is_numeric( $r[ $k ] ?? null ) ? round( (float) $r[ $k ], 2 ) : null;
			self::from_list( (string) $b['uid'], $r );
			self::put( (string) $b['uid'], array( 'commission' => $num( 'commission-included' ), 'city_tax' => $num( 'city-tax' ), 'details' => is_string( $r['price-details'] ?? null ) ? mb_substr( $r['price-details'], 0, 4000 ) : null, 'fetched_at' => Util::now_mysql() ) );
		}
		$n = self::left();
		if ( ! $n ) {
			update_option( 'cvm_stats_imported', Util::now_mysql(), false );
			Log::info( 'smoobu', 'Statistiche: prezzi, pulizie e commissioni lette' );
		}
		return $n;
	}

	/** Importi scritti a mano, per le prenotazioni arrivate senza prezzo. @param array<string,array<string,string>> $in uid => campi */
	public static function by_hand( array $in ): int {
		$n = 0;
		foreach ( $in as $uid => $f ) {
			$v = static function ( string $k ) use ( $f ): ?float {
				$x = str_replace( ' ', '', (string) ( $f[ $k ] ?? '' ) );
				$x = str_contains( $x, ',' ) ? str_replace( ',', '.', str_replace( '.', '', $x ) ) : $x; // 1.234,50 oppure 1234.50
				return is_numeric( $x ) && (float) $x >= 0 && (float) $x < 100000 ? round( (float) $x, 2 ) : null;
			};
			if ( null === $v( 'gross' ) || $v( 'gross' ) <= 0 || ! \CVM\Repo\Bookings::find_by_uid( (string) $uid ) ) {
				continue;
			}
			self::put( (string) $uid, array( 'gross' => $v( 'gross' ), 'commission' => $v( 'commission' ), 'cleaning' => $v( 'cleaning' ), 'guests' => null === $v( 'guests' ) ? null : (int) min( 30, $v( 'guests' ) ) ) );
			++$n;
		}
		if ( $n ) {
			Log::info( 'admin', 'Statistiche: importi scritti a mano', array( 'prenotazioni' => $n ) );
		}
		return $n;
	}

	/** @return array<string,array<string,mixed>> */
	public static function all(): array {
		global $wpdb;
		return array_column( (array) $wpdb->get_results( 'SELECT * FROM ' . self::table(), ARRAY_A ), null, 'uid' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $q ) {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		try {
			$left = 'start' === $q->get_param( 'step' ) ? self::start()['left'] : self::next();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'cvm_error', $e->getMessage(), array( 'status' => 502 ) );
		}
		return new \WP_REST_Response( array( 'left' => $left ) );
	}
}
