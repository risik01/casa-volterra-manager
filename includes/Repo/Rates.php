<?php
namespace CVM\Repo;

use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Prezzo, soggiorno minimo e disponibilità per giorno.
 * Nella fase prezzi (M5) la stessa tabella ospiterà prezzo proposto e fattori.
 */
final class Rates {

	public static function table(): string {
		return Installer::table( 'rates' );
	}

	/**
	 * @param array<string,array{price?:float|null,min_stay?:int|null,available?:bool|int|null}> $days giorno => valori
	 */
	public static function upsert_many( int $unit_id, array $days, string $source, bool $simulated = false, bool $pushed = false ): int {
		global $wpdb;
		$table = self::table();
		$now   = Util::now_mysql();
		$count = 0;
		foreach ( $days as $day => $v ) {
			if ( ! Util::is_date( (string) $day ) ) {
				continue;
			}
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE unit_id = %d AND day = %s", $unit_id, $day ), ARRAY_A ); // phpcs:ignore
			$row      = array(
				'unit_id'      => $unit_id,
				'day'          => $day,
				'source'       => substr( $source, 0, 20 ),
				'is_simulated' => $simulated ? 1 : 0,
				'updated_at'   => $now,
			);
			if ( array_key_exists( 'price', $v ) ) {
				$row['price'] = null === $v['price'] ? null : round( (float) $v['price'], 2 );
			}
			if ( array_key_exists( 'min_stay', $v ) ) {
				$row['min_stay'] = null === $v['min_stay'] ? null : max( 0, (int) $v['min_stay'] );
			}
			if ( array_key_exists( 'available', $v ) ) {
				$row['available'] = null === $v['available'] ? null : ( $v['available'] ? 1 : 0 );
			}
			if ( array_key_exists( 'locked', $v ) && null !== $v['locked'] ) {
				$row['locked'] = $v['locked'] ? 1 : 0;
			}
			if ( $pushed ) {
				$row['pushed_at'] = $now;
			}
			if ( $existing ) {
				$wpdb->update( $table, $row, array( 'unit_id' => $unit_id, 'day' => $day ) );
			} else {
				$wpdb->insert( $table, $row );
			}
			++$count;
		}
		return $count;
	}

	/**
	 * @return array<string,array{price:?float,min_stay:?int,available:?bool,source:string}>
	 */
	public static function range( int $unit_id, string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE unit_id = %d AND day >= %s AND day < %s ORDER BY day", $unit_id, $from, $to ), // phpcs:ignore
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['day'] ] = array(
				'price'     => null === $r['price'] ? null : (float) $r['price'],
				'min_stay'  => null === $r['min_stay'] ? null : (int) $r['min_stay'],
				'available' => null === $r['available'] ? null : (bool) (int) $r['available'],
				'source'    => (string) $r['source'],
				'locked'    => ! empty( $r['locked'] ),
				'proposed'  => isset( $r['proposed_price'] ) && null !== $r['proposed_price'] ? (float) $r['proposed_price'] : null,
			);
		}
		return $out;
	}

	/**
	 * Come range(), con proposte, fattori e stato dell'invio.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function range_full( int $unit_id, string $from, string $to ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE unit_id = %d AND day >= %s AND day < %s ORDER BY day", $unit_id, $from, $to ), // phpcs:ignore
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$f                = json_decode( (string) ( $r['factors'] ?? '' ), true );
			$out[ $r['day'] ] = array(
				'price'             => null === $r['price'] ? null : (float) $r['price'],
				'min_stay'          => null === $r['min_stay'] ? null : (int) $r['min_stay'],
				'available'         => null === $r['available'] ? null : (bool) (int) $r['available'],
				'source'            => (string) $r['source'],
				'locked'            => ! empty( $r['locked'] ),
				'proposed_price'    => null === ( $r['proposed_price'] ?? null ) ? null : (float) $r['proposed_price'],
				'proposed_min_stay' => null === ( $r['proposed_min_stay'] ?? null ) ? null : (int) $r['proposed_min_stay'],
				'proposed_at'       => (string) ( $r['proposed_at'] ?? '' ),
				'factors'           => is_array( $f ) ? $f : array(),
				'pushed_at'         => (string) ( $r['pushed_at'] ?? '' ),
				'pushed_hash'       => (string) ( $r['pushed_hash'] ?? '' ),
			);
		}
		return $out;
	}

	public static function mark_pushed( int $unit_id, string $day, string $hash ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'pushed_hash' => $hash,
				'pushed_at'   => Util::now_mysql(),
			),
			array(
				'unit_id' => $unit_id,
				'day'     => $day,
			)
		);
	}

	/**
	 * Salva le proposte del pricing senza toccare il prezzo attivo.
	 *
	 * @param array<string,array{price:?float,min_stay:?int,factors:array<string,mixed>}> $days
	 */
	public static function save_proposals( int $unit_id, array $days, bool $simulated ): void {
		global $wpdb;
		$table = self::table();
		$now   = Util::now_mysql();
		foreach ( $days as $day => $v ) {
			$row = array(
				'proposed_price'    => null === $v['price'] ? null : round( (float) $v['price'], 2 ),
				'proposed_min_stay' => null === $v['min_stay'] ? null : (int) $v['min_stay'],
				'proposed_at'       => $now,
				'factors'           => wp_json_encode( $v['factors'] ),
			);
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE unit_id = %d AND day = %s", $unit_id, $day ) ); // phpcs:ignore
			if ( $exists ) {
				$wpdb->update( $table, $row, array( 'unit_id' => $unit_id, 'day' => $day ) );
			} else {
				$wpdb->insert(
					$table,
					$row + array(
						'unit_id'      => $unit_id,
						'day'          => $day,
						'source'       => 'pricing',
						'is_simulated' => $simulated ? 1 : 0,
						'updated_at'   => $now,
					)
				);
			}
		}
	}

	/**
	 * Sblocca i giorni: il pricing torna a deciderli.
	 */
	public static function set_locked( int $unit_id, string $from, string $to, bool $locked ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET locked = %d WHERE unit_id = %d AND day >= %s AND day <= %s', $locked ? 1 : 0, $unit_id, $from, $to ) ); // phpcs:ignore
	}

	public static function purge_simulated(): int {
		global $wpdb;
		return (int) $wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE is_simulated = 1' ); // phpcs:ignore
	}
}
