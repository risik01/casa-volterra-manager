<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Registro attività in tabella propria. Canali: sync, beds24, ical, smoobu, ha, api, admin, update.
 */
final class Log {

	public static function info( string $channel, string $message, array $context = array() ): void {
		self::write( 'info', $channel, $message, $context );
	}

	public static function warning( string $channel, string $message, array $context = array() ): void {
		self::write( 'warning', $channel, $message, $context );
	}

	public static function error( string $channel, string $message, array $context = array() ): void {
		self::write( 'error', $channel, $message, $context );
	}

	public static function write( string $level, string $channel, string $message, array $context = array() ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		$table = Installer::table( 'log' );
		// Durante l'attivazione la tabella potrebbe non esistere ancora: in quel caso si tace.
		$suppress = $wpdb->suppress_errors( true );
		$wpdb->insert(
			$table,
			array(
				'created_at' => current_time( 'mysql' ),
				'level'      => substr( $level, 0, 10 ),
				'channel'    => substr( $channel, 0, 20 ),
				'message'    => $message,
				'context'    => $context ? wp_json_encode( self::redact( $context ) ) : null,
			)
		);
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Toglie dal contesto le chiavi che potrebbero contenere segreti.
	 *
	 * @param array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function redact( array $context ): array {
		$sensitive = array( 'token', 'refreshtoken', 'refresh_token', 'code', 'password', 'secret', 'api_key', 'apikey', 'authorization', 'x-api-key', 'x-signature' );
		foreach ( $context as $k => $v ) {
			if ( in_array( strtolower( (string) $k ), $sensitive, true ) ) {
				$context[ $k ] = '***';
			} elseif ( is_array( $v ) ) {
				$context[ $k ] = self::redact( $v );
			}
		}
		return $context;
	}

	public static function prune( int $days ): void {
		global $wpdb;
		$table  = Installer::table( 'log' );
		$cutoff = wp_date( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function query( string $level = '', string $channel = '', int $page = 1, int $per_page = 50 ): array {
		global $wpdb;
		$table  = Installer::table( 'log' );
		$where  = array( '1=1' );
		$params = array();
		if ( '' !== $level ) {
			$where[]  = 'level = %s';
			$params[] = $level;
		}
		if ( '' !== $channel ) {
			$where[]  = 'channel = %s';
			$params[] = $channel;
		}
		$sql_where = implode( ' AND ', $where );
		$offset    = max( 0, ( $page - 1 ) * $per_page );
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$list_sql  = "SELECT * FROM {$table} WHERE {$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";
		// phpcs:disable WordPress.DB.PreparedSQL
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
		$items = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}
}
