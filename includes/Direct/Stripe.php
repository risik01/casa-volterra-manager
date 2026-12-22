<?php
namespace CVM\Direct;

use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Client minimo per l'API Stripe (form-encoded, chiave segreta come Bearer).
 * Il trasporto si sostituisce con il filtro "cvm_stripe_transport" (test).
 */
final class Stripe {

	public const API = 'https://api.stripe.com/v1';

	/** @var callable */
	private $transport;

	public function __construct( private string $secret, ?callable $transport = null ) {
		$this->transport = $transport ?? apply_filters( 'cvm_stripe_transport', array( self::class, 'wp_transport' ) );
	}

	public static function mode(): string {
		return 'live' === Settings::get( 'direct.stripe_mode', 'test' ) ? 'live' : 'test';
	}

	public static function secret_key( ?string $mode = null ): string {
		$mode = $mode ?? self::mode();
		return Secrets::get( "stripe_{$mode}_secret" );
	}

	public static function webhook_secret( ?string $mode = null ): string {
		$mode = $mode ?? self::mode();
		return Secrets::get( "stripe_{$mode}_webhook" );
	}

	public static function is_configured( ?string $mode = null ): bool {
		return '' !== self::secret_key( $mode );
	}

	public static function make( ?string $mode = null ): self {
		$key = self::secret_key( $mode );
		if ( '' === $key ) {
			throw new StripeException( 'Stripe non è configurato: inserisci la chiave segreta in Prenotazione diretta → Pagamento.' );
		}
		return new self( $key );
	}

	/**
	 * Codifica annidata come la vuole Stripe: a[b][0][c]=1.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function encode( array $params, string $prefix = '' ): string {
		$parts = array();
		foreach ( $params as $k => $v ) {
			$key = '' === $prefix ? (string) $k : $prefix . '[' . $k . ']';
			if ( null === $v ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$inner = self::encode( $v, $key );
				if ( '' !== $inner ) {
					$parts[] = $inner;
				}
				continue;
			}
			if ( is_bool( $v ) ) {
				$v = $v ? 'true' : 'false';
			}
			$parts[] = rawurlencode( $key ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $parts );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function request( string $method, string $path, array $params = array(), string $idempotency = '' ): array {
		$url     = self::API . $path;
		$body    = null;
		$headers = array(
			'Authorization' => 'Bearer ' . $this->secret,
			'Accept'        => 'application/json',
		);
		if ( 'GET' === $method || 'DELETE' === $method ) {
			if ( $params ) {
				$url .= '?' . self::encode( $params );
			}
		} else {
			$headers['Content-Type'] = 'application/x-www-form-urlencoded';
			$body                    = self::encode( $params );
			if ( '' !== $idempotency ) {
				$headers['Idempotency-Key'] = substr( $idempotency, 0, 255 );
			}
		}
		$r = call_user_func( $this->transport, $method, $url, $headers, $body );
		if ( ! empty( $r['error'] ) ) {
			throw new StripeException( 'Connessione a Stripe non riuscita: ' . $r['error'] );
		}
		$json = json_decode( (string) ( $r['body'] ?? '' ), true );
		$code = (int) ( $r['status'] ?? 0 );
		if ( $code >= 400 || ! is_array( $json ) ) {
			$err = is_array( $json ) ? (array) ( $json['error'] ?? array() ) : array();
			throw new StripeException(
				(string) ( $err['message'] ?? ( 'Stripe ha risposto HTTP ' . $code ) ),
				(string) ( $err['code'] ?? '' ),
				(string) ( $err['decline_code'] ?? '' ),
				$code,
				is_array( $err['payment_intent'] ?? null ) ? $err['payment_intent'] : null
			);
		}
		return $json;
	}

	/* ---------- Chiamate ---------- */

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function create_checkout( array $params, string $idempotency ): array {
		return $this->request( 'POST', '/checkout/sessions', $params, $idempotency );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function retrieve_checkout( string $id ): array {
		return $this->request( 'GET', '/checkout/sessions/' . rawurlencode( $id ), array( 'expand' => array( 'payment_intent' ) ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function expire_checkout( string $id ): array {
		return $this->request( 'POST', '/checkout/sessions/' . rawurlencode( $id ) . '/expire' );
	}

	/**
	 * @param array<string,mixed> $params
	 * @return array<string,mixed>
	 */
	public function create_intent( array $params, string $idempotency ): array {
		return $this->request( 'POST', '/payment_intents', $params, $idempotency );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function retrieve_intent( string $id ): array {
		return $this->request( 'GET', '/payment_intents/' . rawurlencode( $id ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function capture_intent( string $id, ?int $amount_cents = null ): array {
		$params = null === $amount_cents ? array() : array( 'amount_to_capture' => $amount_cents );
		return $this->request( 'POST', '/payment_intents/' . rawurlencode( $id ) . '/capture', $params, 'capture-' . $id . '-' . (int) $amount_cents );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function cancel_intent( string $id ): array {
		return $this->request( 'POST', '/payment_intents/' . rawurlencode( $id ) . '/cancel' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function refund( string $intent_id, int $amount_cents, string $idempotency, string $reason = 'requested_by_customer' ): array {
		return $this->request(
			'POST',
			'/refunds',
			array(
				'payment_intent' => $intent_id,
				'amount'         => $amount_cents,
				'reason'         => $reason,
			),
			$idempotency
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function account(): array {
		return $this->request( 'GET', '/account' );
	}

	/** Eventi che servono al plugin. */
	public const EVENTS = array( 'checkout.session.completed', 'checkout.session.expired', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.canceled', 'charge.refunded' );

	/** Crea il webhook su Stripe e restituisce il segreto di firma. Stripe lo mostra solo alla creazione: quello vecchio allo stesso indirizzo si sostituisce. */
	public function create_webhook( string $url ): string {
		$old = array();
		foreach ( (array) ( $this->request( 'GET', '/webhook_endpoints', array( 'limit' => 100 ) )['data'] ?? array() ) as $w ) {
			if ( ( $w['url'] ?? '' ) === $url ) {
				$old[] = (string) $w['id'];
			}
		}
		$new = $this->request( 'POST', '/webhook_endpoints', array( 'url' => $url, 'enabled_events' => self::EVENTS, 'description' => 'Casa Volterra Manager' ) );
		if ( empty( $new['secret'] ) ) {
			throw new StripeException( 'Stripe non ha restituito il segreto di firma.' );
		}
		foreach ( $old as $id ) {
			$this->request( 'DELETE', '/webhook_endpoints/' . rawurlencode( $id ) );
		}
		return (string) $new['secret'];
	}

	/* ---------- Utilità ---------- */

	public static function cents( float $amount ): int {
		return (int) round( $amount * 100 );
	}

	public static function from_cents( int $cents ): float {
		return round( $cents / 100, 2 );
	}

	/**
	 * Verifica la firma di un webhook (header Stripe-Signature "t=…,v1=…").
	 */
	public static function verify_signature( string $payload, string $header, string $secret, int $tolerance = 300, ?int $now = null ): bool {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$t      = null;
		$sigs   = array();
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$sigs[] = $kv[1];
			}
		}
		if ( null === $t || ! $sigs ) {
			return false;
		}
		$now = $now ?? time();
		if ( $tolerance > 0 && abs( $now - $t ) > $tolerance ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $sigs as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Testo per l'estratto conto: massimo 22 caratteri, senza simboli vietati.
	 */
	public static function statement_suffix(): string {
		$s = strtoupper( remove_accents( (string) Settings::get( 'direct.statement_suffix', 'CASA VOLTERRA' ) ) );
		$s = trim( (string) preg_replace( '/[<>\\\\\'"*]/', '', $s ) );
		return substr( $s, 0, 22 );
	}

	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string,error?:string}
	 */
	public static function wp_transport( string $method, string $url, array $headers, ?string $body ): array {
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 30,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$r = wp_remote_request( $url, $args );
		if ( is_wp_error( $r ) ) {
			return array(
				'status' => 0,
				'body'   => '',
				'error'  => $r->get_error_message(),
			);
		}
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $r ),
			'body'   => (string) wp_remote_retrieve_body( $r ),
		);
	}
}
