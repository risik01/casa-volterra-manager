<?php
namespace CVM\Import;

use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Client Smoobu con firma HMAC-SHA256 (obbligatoria dall'autunno 2026).
 *
 * Stringa canonica, una voce per riga:
 *   METODO \n PERCORSO \n QUERY ORDINATA \n TIMESTAMP \n NONCE \n SHA256(BODY) esadecimale \n API_KEY
 * Firma: base64( HMAC-SHA256( canonica, API_SECRET ) ).
 * Header: X-API-Key, X-Timestamp (ISO 8601 UTC), X-Nonce (UUID v4), X-Signature.
 * Documentazione: https://docs.smoobu.com/#hmac-authentication
 */
final class SmoobuClient {

	/** @var callable */
	private $transport;

	public function __construct( private string $base_url, private string $api_key, private string $api_secret, ?callable $transport = null ) {
		$this->transport = $transport ?? array( \CVM\Channels\Beds24Client::class, 'wp_transport' );
	}

	public static function from_settings(): self {
		return new self(
			(string) Settings::get( 'smoobu.base_url', 'https://login.smoobu.com' ),
			Secrets::get( 'smoobu_api_key' ),
			Secrets::get( 'smoobu_api_secret' )
		);
	}

	public function is_configured(): bool {
		return '' !== $this->api_key && '' !== $this->api_secret;
	}

	/**
	 * Query ordinata per chiave, con codifica RFC 3986 di chiavi e valori.
	 *
	 * @param array<string,mixed> $query
	 */
	public static function canonical_query( array $query ): string {
		$pairs = array();
		foreach ( $query as $k => $v ) {
			if ( null === $v ) {
				continue;
			}
			$values = is_array( $v ) ? $v : array( $v );
			$key    = is_array( $v ) ? $k . '[]' : (string) $k;
			foreach ( $values as $one ) {
				if ( is_bool( $one ) ) {
					$one = $one ? 'true' : 'false';
				}
				$pairs[] = array( rawurlencode( $key ), rawurlencode( (string) $one ) );
			}
		}
		usort( $pairs, static fn( $a, $b ) => strcmp( $a[0], $b[0] ) ?: strcmp( $a[1], $b[1] ) );
		return implode( '&', array_map( static fn( $p ) => $p[0] . '=' . $p[1], $pairs ) );
	}

	public static function canonical_string( string $method, string $path, string $sorted_query, string $timestamp, string $nonce, string $body, string $api_key ): string {
		return implode(
			"\n",
			array( strtoupper( $method ), $path, $sorted_query, $timestamp, $nonce, hash( 'sha256', $body ), $api_key )
		);
	}

	public static function sign( string $canonical, string $secret ): string {
		return base64_encode( hash_hmac( 'sha256', $canonical, $secret, true ) );
	}

	/**
	 * @param array<string,mixed> $query
	 * @param mixed               $body
	 * @return array<mixed>
	 */
	public function request( string $method, string $path, array $query = array(), $body = null ): array {
		if ( ! $this->is_configured() ) {
			throw new \RuntimeException( 'Inserisci chiave API e segreto di Smoobu in Collegamenti.' );
		}
		$payload   = null === $body ? '' : (string) wp_json_encode( $body );
		$sorted    = self::canonical_query( $query );
		$timestamp = gmdate( 'Y-m-d\TH:i:s\Z' );
		$nonce     = Util::uuid4();
		$signature = self::sign( self::canonical_string( $method, $path, $sorted, $timestamp, $nonce, $payload, $this->api_key ), $this->api_secret );

		$headers = array(
			'X-API-Key'    => $this->api_key,
			'X-Timestamp'  => $timestamp,
			'X-Nonce'      => $nonce,
			'X-Signature'  => $signature,
			'Accept'       => 'application/json',
			'Cache-Control' => 'no-cache',
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		$url = rtrim( $this->base_url, '/' ) . $path . ( '' !== $sorted ? '?' . $sorted : '' );
		$r   = call_user_func( $this->transport, $method, $url, $headers, null === $body ? null : $payload );
		if ( ! empty( $r['error'] ) ) {
			throw new \RuntimeException( 'Connessione a Smoobu non riuscita: ' . $r['error'] );
		}
		$status = (int) ( $r['status'] ?? 0 );
		$json   = json_decode( (string) ( $r['body'] ?? '' ), true );
		if ( $status >= 400 ) {
			$detail = is_array( $json ) ? ( $json['detail'] ?? $json['title'] ?? $json['message'] ?? '' ) : '';
			throw new \RuntimeException( sprintf( 'Smoobu %s %s: HTTP %d %s', $method, $path, $status, is_string( $detail ) ? $detail : '' ) );
		}
		return is_array( $json ) ? $json : array();
	}

	/**
	 * @return array<int,array{id:int|string,name:string}>
	 */
	public function apartments(): array {
		$json = $this->request( 'GET', '/api/apartments' );
		$out  = array();
		foreach ( (array) ( $json['apartments'] ?? array() ) as $a ) {
			if ( isset( $a['id'] ) ) {
				$out[] = array(
					'id'   => $a['id'],
					'name' => (string) ( $a['name'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Tutte le prenotazioni (anche cancellate) che toccano [from, to].
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function reservations( string $from, string $to, string $apartment_id = '' ): array {
		$all  = array();
		$page = 1;
		do {
			$query = array(
				'from'             => $from,
				'to'               => $to,
				'page'             => $page,
				'pageSize'         => 100,
				'showCancellation' => 'true',
				'includePriceElements' => 'true',
			);
			if ( '' !== $apartment_id ) {
				$query['apartmentId'] = $apartment_id;
			}
			$json  = $this->request( 'GET', '/api/reservations', $query );
			$items = (array) ( $json['bookings'] ?? array() );
			foreach ( $items as $b ) {
				if ( is_array( $b ) ) {
					$all[] = $b;
				}
			}
			$pages = (int) ( $json['page_count'] ?? $json['pageCount'] ?? 1 );
			++$page;
		} while ( $page <= $pages && $page <= 200 );
		return $all;
	}
}
