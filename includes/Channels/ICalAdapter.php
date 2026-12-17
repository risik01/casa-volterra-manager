<?php
namespace CVM\Channels;

use CVM\Log;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Legge i calendari iCal dei portali (riserva o portali minori).
 * Un iCal porta solo le date: niente prezzi, niente messaggi, quasi nessun dato dell'ospite.
 */
final class ICalAdapter implements ChannelAdapter {

	/** @var callable|null */
	private $fetcher;

	public function __construct( ?callable $fetcher = null ) {
		$this->fetcher = $fetcher;
	}

	public function id(): string {
		return 'ical';
	}

	public function is_simulated(): bool {
		return false;
	}

	public function is_ready(): bool {
		return (bool) Settings::get( 'ical.enabled', false ) && ! empty( Settings::get( 'ical.feeds', array() ) );
	}

	public function supports( string $capability ): bool {
		return false;
	}

	public function fetch_bookings( string $from, string $to ): array {
		$items    = array();
		$complete = true;
		foreach ( (array) Settings::get( 'ical.feeds', array() ) as $feed ) {
			$url     = (string) ( $feed['url'] ?? '' );
			$channel = (string) ( $feed['channel'] ?? 'other' );
			if ( '' === $url ) {
				continue;
			}
			$body = $this->download( $url );
			if ( null === $body ) {
				$complete = false;
				continue;
			}
			foreach ( ICal::parse( $body ) as $ev ) {
				if ( $ev['end'] <= $from || $ev['start'] >= $to ) {
					continue;
				}
				$items[] = self::map_event( $ev, $channel, $url );
			}
		}
		return array(
			'items'      => $items,
			'complete'   => $complete,
			'uid_prefix' => 'ical:',
		);
	}

	private function download( string $url ): ?string {
		if ( $this->fetcher ) {
			return call_user_func( $this->fetcher, $url );
		}
		$r = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 20,
				'user-agent' => 'CasaVolterraManager/' . CVM_VERSION,
			)
		);
		if ( is_wp_error( $r ) || wp_remote_retrieve_response_code( $r ) >= 400 ) {
			Log::warning(
				'ical',
				'Calendario iCal non scaricato',
				array(
					'host'  => wp_parse_url( $url, PHP_URL_HOST ),
					'error' => is_wp_error( $r ) ? $r->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $r ),
				)
			);
			return null;
		}
		return (string) wp_remote_retrieve_body( $r );
	}

	/**
	 * @param array{uid:string,summary:string,description:string,start:string,end:string,status:string} $ev
	 * @return array<string,mixed>
	 */
	public static function map_event( array $ev, string $channel, string $feed_url ): array {
		$summary = trim( $ev['summary'] );
		$lower   = strtolower( $summary );
		$status  = 'confirmed';
		if ( 'CANCELLED' === $ev['status'] ) {
			$status = 'cancelled';
		} elseif ( str_contains( $lower, 'blocked' ) || str_contains( $lower, 'bloccat' ) || ( 'airbnb' === $channel && str_contains( $lower, 'not available' ) ) ) {
			// Airbnb esporta "Reserved" per le prenotazioni e "Not available" per le date chiuse dall'host.
			$status = 'block';
		}

		$first = '';
		$last  = '';
		if ( preg_match( '/^reserved\s*[-–:]\s*(.+)$/i', $summary, $m ) ) {
			$parts = preg_split( '/\s+/', trim( $m[1] ), 2 );
			$first = $parts[0] ?? '';
			$last  = $parts[1] ?? '';
		}

		$ref = '';
		if ( preg_match( '#/details/([A-Z0-9]{6,14})#', $ev['description'], $m ) ) {
			$ref = $m[1];
		} elseif ( preg_match( '/\b(HM[A-Z0-9]{6,10})\b/', $ev['description'] . ' ' . $summary, $m ) ) {
			$ref = $m[1];
		}
		$phone_last4 = preg_match( '/Last 4 Digits\)?:\s*(\d{4})/i', $ev['description'], $m ) ? $m[1] : '';

		$event_key = strlen( $ev['uid'] ) > 60 ? md5( $ev['uid'] ) : $ev['uid'];
		$feed_key  = substr( md5( $feed_url ), 0, 6 );

		return array(
			'uid'          => 'ical:' . $channel . ':' . $feed_key . ':' . $event_key,
			'source'       => 'ical',
			'channel'      => 'block' === $status ? 'block' : $channel,
			'external_id'  => substr( $ev['uid'], 0, 64 ),
			'channel_ref'  => $ref,
			'status'       => $status,
			'arrival'      => $ev['start'],
			'departure'    => $ev['end'],
			'first_name'   => $first,
			'last_name'    => $last,
			'phone'        => '' !== $phone_last4 ? '…' . $phone_last4 : '',
			'guest_notes'  => '',
			'is_simulated' => false,
			'raw'          => $ev,
		);
	}
}
