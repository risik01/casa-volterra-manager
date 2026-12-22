<?php
namespace CVM\Repo;

use CVM\Installer;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Eventi che spostano i prezzi: tuoi, trovati dal radar, ricorrenti.
 * status: proposed (da approvare) · confirmed (entra nel prezzo) · rejected
 */
final class Events {

	public const STATUS_LABELS = array(
		'proposed'  => 'Da approvare',
		'confirmed' => 'Confermato',
		'rejected'  => 'Scartato',
	);

	public const SOURCE_LABELS = array(
		'manual'    => 'Inserito da te',
		'radar'     => 'Radar',
		'recurring' => 'Ricorrente',
		'holiday'   => 'Festività',
	);

	public const AUDIENCES = array(
		'small'  => 'Piccolo (locale)',
		'medium' => 'Medio (regionale)',
		'large'  => 'Grande (nazionale)',
		'huge'   => 'Enorme (internazionale)',
	);

	private const FIELDS = array(
		'name', 'start_date', 'end_date', 'location', 'distance_km', 'category', 'impact', 'min_stay', 'status',
		'confidence', 'source', 'audience', 'recurring', 'source_url', 'notes', 'observed_impact', 'observed_at', 'history',
	);

	public static function table(): string {
		return Installer::table( 'events' );
	}

	/**
	 * @param array<string,mixed> $e
	 * @return array<string,mixed>
	 */
	public static function normalize( array $e ): array {
		$row = array_intersect_key( $e, array_flip( self::FIELDS ) );
		if ( isset( $row['name'] ) ) {
			$row['name'] = mb_substr( sanitize_text_field( (string) $row['name'] ), 0, 190 );
		}
		foreach ( array( 'location', 'audience' ) as $k ) {
			if ( isset( $row[ $k ] ) ) {
				$row[ $k ] = mb_substr( sanitize_text_field( (string) $row[ $k ] ), 0, 'audience' === $k ? 20 : 190 );
			}
		}
		if ( isset( $row['category'] ) && ! isset( Settings::event_categories()[ $row['category'] ] ) ) {
			$row['category'] = 'altro';
		}
		if ( isset( $row['status'] ) && ! isset( self::STATUS_LABELS[ $row['status'] ] ) ) {
			$row['status'] = 'proposed';
		}
		if ( isset( $row['source_url'] ) ) {
			$url               = esc_url_raw( (string) $row['source_url'], array( 'http', 'https' ) );
			$row['source_url'] = mb_substr( $url, 0, 255 );
		}
		if ( isset( $row['history'] ) && ! is_string( $row['history'] ) ) {
			$row['history'] = wp_json_encode( $row['history'] );
		}
		if ( isset( $row['impact'] ) && null !== $row['impact'] ) {
			$row['impact'] = round( max( -50, min( 300, (float) $row['impact'] ) ), 2 );
		}
		if ( isset( $row['confidence'] ) && null !== $row['confidence'] ) {
			$row['confidence'] = round( max( 0, min( 1, (float) $row['confidence'] ) ), 2 );
		}
		if ( isset( $row['recurring'] ) ) {
			$row['recurring'] = $row['recurring'] ? 1 : 0;
		}
		return $row;
	}

	/**
	 * @param array<string,mixed> $e
	 */
	public static function create( array $e ): int {
		global $wpdb;
		$row               = self::normalize( $e );
		$row['created_at'] = Util::now_mysql();
		$row['updated_at'] = $row['created_at'];
		$wpdb->insert( self::table(), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param array<string,mixed> $e
	 */
	public static function update( int $id, array $e ): void {
		global $wpdb;
		$row = self::normalize( $e );
		if ( ! $row ) {
			return;
		}
		$row['updated_at'] = Util::now_mysql();
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => $id ) );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>
	 */
	private static function hydrate( array $r ): array {
		$h               = json_decode( (string) ( $r['history'] ?? '' ), true );
		$r['history']    = is_array( $h ) ? $h : array();
		$r['impact']     = null === $r['impact'] ? null : (float) $r['impact'];
		$r['min_stay']   = null === ( $r['min_stay'] ?? null ) ? null : (int) $r['min_stay'];
		$r['confidence'] = null === $r['confidence'] ? null : (float) $r['confidence'];
		$r['recurring']  = ! empty( $r['recurring'] );
		return $r;
	}

	/**
	 * Eventi che toccano l'intervallo [from, to].
	 *
	 * @param string[] $statuses
	 * @return array<int,array<string,mixed>>
	 */
	public static function between( string $from, string $to, array $statuses = array( 'confirmed' ) ): array {
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args = array_merge( array( $to, $from ), $statuses );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE start_date <= %s AND end_date >= %s AND status IN ({$in}) ORDER BY start_date", $args ), ARRAY_A ); // phpcs:ignore
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function by_status( string $status, string $order = 'ASC', int $limit = 200 ): array {
		global $wpdb;
		$order = 'DESC' === $order ? 'DESC' : 'ASC';
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = %s ORDER BY start_date {$order} LIMIT %d", $status, $limit ), ARRAY_A ); // phpcs:ignore
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * Eventi finiti ma non ancora misurati.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function to_measure( string $today ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'confirmed' AND end_date < %s AND end_date >= %s AND observed_at IS NULL ORDER BY end_date", $today, Util::add_days( $today, -400 ) ), ARRAY_A ); // phpcs:ignore
		return array_map( array( self::class, 'hydrate' ), (array) $rows );
	}

	/**
	 * Nome ridotto all'osso per riconoscere lo stesso evento scritto in modi diversi.
	 */
	public static function key( string $name ): string {
		$n = strtolower( remove_accents( $name ) );
		$n = (string) preg_replace( '/\b(19|20)\d{2}\b/', ' ', $n );
		$n = (string) preg_replace( '/\b(\d+[ªa°o]?|edizione|edition|festival|di|del|della|dei|delle|il|la|le|lo|the|of|a|e|and)\b/', ' ', $n );
		$n = (string) preg_replace( '/[^a-z0-9]+/', ' ', $n );
		return trim( (string) preg_replace( '/\s+/', ' ', $n ) );
	}

	/**
	 * Cerca un evento già noto con nome simile e date vicine (entro 45 giorni).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function find_similar( string $name, string $start, array $skip = array() ): ?array {
		global $wpdb;
		$key  = self::key( $name );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE start_date >= %s AND start_date <= %s', Util::add_days( $start, -45 ), Util::add_days( $start, 45 ) ), ARRAY_A ); // phpcs:ignore
		$best = null;
		$best_score = 0.0;
		$best_gap   = INF;
		foreach ( (array) $rows as $r ) {
			if ( in_array( (int) $r['id'], $skip, true ) ) {
				continue;
			}
			$other = self::key( (string) $r['name'] );
			if ( '' === $key || '' === $other ) {
				continue;
			}
			if ( $key === $other || str_contains( $key, $other ) || str_contains( $other, $key ) ) {
				$score = 1.0;
			} else {
				similar_text( $key, $other, $pct );
				$score = $pct / 100;
			}
			// A parità di nome vince la data più vicina (es. i due Palii di Siena, a luglio e ad agosto).
			$gap = abs( strtotime( (string) $r['start_date'] ) - strtotime( $start ) ) / DAY_IN_SECONDS;
			if ( $score > $best_score || ( $score === $best_score && $gap < $best_gap ) ) {
				$best_gap   = $gap;
				$best_score = $score;
				$best       = $r;
			}
		}
		return $best && $best_score >= 0.72 ? self::hydrate( $best ) : null;
	}

	/**
	 * @param array<string,mixed> $e
	 * @param array<string,mixed> $entry
	 */
	public static function add_history( array $e, array $entry ): void {
		$h   = is_array( $e['history'] ?? null ) ? $e['history'] : array();
		$h[] = array( 'at' => Util::now_mysql() ) + $entry;
		self::update( (int) $e['id'], array( 'history' => array_slice( $h, -30 ) ) );
	}

	public static function count_by_status(): array {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT status, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY status', ARRAY_A ); // phpcs:ignore
		$out  = array_fill_keys( array_keys( self::STATUS_LABELS ), 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}
}
