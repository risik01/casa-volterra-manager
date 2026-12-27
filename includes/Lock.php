<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Blocco tra processi: lo prende uno solo, anche se due richieste arrivano nello stesso istante.
 * Usa una riga della tabella delle opzioni, senza passare dalla cache di WordPress.
 */
final class Lock {

	private const PREFIX = 'cvm_lock_';

	/** Lo prende se è libero o se chi lo aveva è sparito da più di $ttl secondi. */
	public static function take( string $name, int $ttl ): bool {
		global $wpdb;
		$key  = self::PREFIX . $name;
		$now  = time();
		$prev = $wpdb->suppress_errors( true );
		$ok   = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $key, (string) ( $now + $ttl ) ) );
		if ( ! $ok ) {
			$ok = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) ( $now + $ttl ), $key, $now ) );
		}
		$wpdb->suppress_errors( $prev );
		return $ok > 0;
	}

	/** Come take(), ma aspetta fino a $seconds che si liberi. */
	public static function wait( string $name, int $ttl, int $seconds ): bool {
		$until = microtime( true ) + $seconds;
		do {
			if ( self::take( $name, $ttl ) ) {
				return true;
			}
			if ( microtime( true ) >= $until ) {
				return false;
			}
			usleep( 400000 );
		} while ( true );
	}

	public static function held( string $name ): bool {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $name ) ) >= time();
	}

	public static function release( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $name ) );
	}
}
