<?php
namespace CVM\Import;

use CVM\Channels;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Importa lo storico prenotazioni da Smoobu. Serve al pricing (stagionalità,
 * anticipo, effetto eventi) e ai report. Le prenotazioni importate hanno
 * sorgente "smoobu" e cedono il passo a Beds24 se la stessa permanenza esiste in entrambi.
 */
final class SmoobuImporter {

	/**
	 * @return array{read:int,created:int,updated:int,skipped:int}
	 */
	public static function run( string $from, string $to, bool $include_future = false, ?SmoobuClient $client = null ): array {
		$client = $client ?? SmoobuClient::from_settings();
		$items  = $client->reservations( $from, $to, (string) Settings::get( 'smoobu.apartment_id', '' ) );
		$today  = Util::today();
		$stats  = array(
			'read'    => count( $items ),
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
		);
		$news   = array();
		foreach ( $items as $r ) {
			$b = self::map( $r );
			if ( null === $b || ( ! $include_future && $b['arrival'] >= $today ) ) {
				++$stats['skipped'];
				continue;
			}
			$res = Bookings::upsert( $b );
			\CVM\Stats\Money::from_list( $b['uid'], $r );
			if ( 'unchanged' !== $res['change'] ) {
				$news[] = $res;
			}
			if ( 'created' === $res['change'] ) {
				++$stats['created'];
			} elseif ( 'unchanged' !== $res['change'] ) {
				++$stats['updated'];
			}
		}
		Log::info( 'smoobu', 'Import storico Smoobu completato', $stats + array( 'from' => $from, 'to' => $to ) );
		if ( $include_future && $news && count( $news ) <= 5 ) { // Di più è un import iniziale: niente raffica di avvisi.
			do_action( 'cvm_imported', $news );
		}
		return $stats;
	}

	/** Ogni ora: prenotazioni in corso e future, solo lettura. */
	public static function live(): void {
		$c = SmoobuClient::from_settings();
		if ( ! Settings::get( 'smoobu.live', true ) || ! $c->is_configured() || get_transient( 'cvm_smoobu_live' ) ) {
			return;
		}
		set_transient( 'cvm_smoobu_live', 1, HOUR_IN_SECONDS - 60 );
		try {
			self::run( Util::add_days( Util::today(), -35 ), Util::add_days( Util::today(), 540 ), true, $c );
			delete_option( 'cvm_smoobu_error' );
		} catch ( \Throwable $e ) {
			update_option( 'cvm_smoobu_error', $e->getMessage(), false );
			Log::warning( 'smoobu', 'Prenotazioni in arrivo non lette: ' . $e->getMessage() );
		}
	}

	/**
	 * Smoobu usa nomi con il trattino ("guest-name") in alcune risposte e
	 * camelCase in altre: si leggono entrambi.
	 *
	 * @param array<string,mixed> $r
	 * @return array<string,mixed>|null
	 */
	public static function map( array $r ): ?array {
		$get = static function ( array $r, string ...$keys ) {
			foreach ( $keys as $k ) {
				if ( isset( $r[ $k ] ) && '' !== $r[ $k ] ) {
					return $r[ $k ];
				}
			}
			return null;
		};

		$id        = (string) ( $get( $r, 'id' ) ?? '' );
		$arrival   = Util::to_date( (string) ( $get( $r, 'arrival', 'arrivalDate' ) ?? '' ) );
		$departure = Util::to_date( (string) ( $get( $r, 'departure', 'departureDate' ) ?? '' ) );
		if ( '' === $id || '' === $arrival || '' === $departure ) {
			return null;
		}

		$type    = strtolower( (string) ( $get( $r, 'type' ) ?? '' ) );
		$blocked = (bool) ( $get( $r, 'is-blocked-booking', 'isBlockedBooking' ) ?? false );
		$status  = 'confirmed';
		if ( str_contains( $type, 'cancel' ) ) {
			$status = 'cancelled';
		} elseif ( $blocked ) {
			$status = 'block';
		}

		$channel_name = '';
		$channel      = $r['channel'] ?? null;
		if ( is_array( $channel ) ) {
			$channel_name = (string) ( $channel['name'] ?? '' );
		} elseif ( is_string( $channel ) ) {
			$channel_name = $channel;
		}
		$detected = 'block' === $status ? 'block' : Channels::detect( $channel_name );
		if ( 'block' !== $status && str_contains( strtolower( $channel_name ), 'blocked' ) ) {
			$status   = 'block';
			$detected = 'block';
		}

		$first = (string) ( $get( $r, 'firstname', 'firstName' ) ?? '' );
		$last  = (string) ( $get( $r, 'lastname', 'lastName' ) ?? '' );
		if ( '' === $first && '' === $last ) {
			$full  = trim( (string) ( $get( $r, 'guest-name', 'guestName' ) ?? '' ) );
			$parts = preg_split( '/\s+/', $full, 2 );
			$first = $parts[0] ?? '';
			$last  = $parts[1] ?? '';
		}

		$language = (string) ( $get( $r, 'language' ) ?? '' );

		return array(
			'uid'          => 'smoobu:' . $id,
			'source'       => 'smoobu',
			'channel'      => $detected,
			'external_id'  => $id,
			'channel_ref'  => (string) ( $get( $r, 'reference-id', 'referenceId' ) ?? '' ),
			'status'       => $status,
			'arrival'      => $arrival,
			'departure'    => $departure,
			'adults'       => (int) ( $get( $r, 'adults' ) ?? 0 ),
			'children'     => (int) ( $get( $r, 'children' ) ?? 0 ),
			'first_name'   => $first,
			'last_name'    => $last,
			'email'        => (string) ( $get( $r, 'email' ) ?? '' ),
			'phone'        => (string) ( $get( $r, 'phone' ) ?? '' ),
			'lang'         => strlen( $language ) <= 5 ? $language : '',
			'arrival_time' => (string) ( $get( $r, 'check-in', 'checkIn' ) ?? '' ),
			'total'        => (float) ( $get( $r, 'price' ) ?? 0 ),
			'guest_notes'  => (string) ( $get( $r, 'notice' ) ?? '' ),
			'is_simulated' => false,
			'raw'          => $r,
			'booked_at'    => Util::to_mysql_datetime( (string) ( $get( $r, 'created-at', 'createdAt' ) ?? '' ) ),
		);
	}
}
