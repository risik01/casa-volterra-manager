<?php
namespace CVM\Pricing;

use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Client minimo per l'API Messages di Anthropic, con la ricerca web lato server.
 * Il trasporto si sostituisce con il filtro "cvm_anthropic_transport" (test).
 */
final class Claude {

	public const API     = 'https://api.anthropic.com/v1/messages';
	public const VERSION = '2023-06-01';

	/** @var callable */
	private $transport;

	public function __construct( private string $key, ?callable $transport = null ) {
		$this->transport = $transport ?? apply_filters( 'cvm_anthropic_transport', array( self::class, 'wp_transport' ) );
	}

	public static function configured(): bool {
		return '' !== Secrets::get( 'anthropic_api_key' );
	}

	public static function make(): self {
		$key = Secrets::get( 'anthropic_api_key' );
		if ( '' === $key ) {
			throw new \RuntimeException( 'Manca la chiave API di Anthropic (Prezzi → Eventi → Radar).' );
		}
		return new self( $key );
	}

	public static function model(): string {
		$m = (string) Settings::get( 'pricing.radar_model', 'claude-sonnet-5-5' );
		return preg_match( '/^claude-[a-z0-9.-]+$/', $m ) ? $m : 'claude-sonnet-5-5';
	}

	/**
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	public function messages( array $body, int $timeout = 240 ): array {
		$r = call_user_func(
			$this->transport,
			self::API,
			array(
				'x-api-key'         => $this->key,
				'anthropic-version' => self::VERSION,
				'content-type'      => 'application/json',
			),
			(string) wp_json_encode( $body ),
			$timeout
		);
		if ( ! empty( $r['error'] ) ) {
			throw new \RuntimeException( 'Connessione ad Anthropic non riuscita: ' . $r['error'] );
		}
		$json = json_decode( (string) ( $r['body'] ?? '' ), true );
		$code = (int) ( $r['status'] ?? 0 );
		if ( $code >= 400 || ! is_array( $json ) ) {
			$msg = is_array( $json ) ? (string) ( $json['error']['message'] ?? '' ) : '';
			if ( str_contains( $msg, 'credit balance' ) ) {
				if ( ! get_option( 'cvm_ai_credit' ) ) {
					update_option( 'cvm_ai_credit', time(), false );
					\CVM\Direct\Mailer::notice( 'Credito Anthropic finito', array( 'Assistente, chat della guida, traduzioni e radar eventi sono fermi. Ricaricalo su platform.claude.com, alla voce Billing.' ) );
				}
				throw new \RuntimeException( 'il credito Anthropic è finito: ricaricalo su platform.claude.com, alla voce Billing.' );
			}
			throw new \RuntimeException( 'Anthropic ha risposto HTTP ' . $code . ( '' !== $msg ? ': ' . $msg : '' ) );
		}
		if ( get_option( 'cvm_ai_credit' ) ) {
			delete_option( 'cvm_ai_credit' );
		}
		return $json;
	}

	/**
	 * Testo finale di una risposta (blocchi di testo concatenati).
	 *
	 * @param array<string,mixed> $response
	 */
	public static function text( array $response ): string {
		$out = '';
		foreach ( (array) ( $response['content'] ?? array() ) as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$out .= (string) ( $block['text'] ?? '' );
			}
		}
		return $out;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string,error?:string}
	 */
	public static function wp_transport( string $url, array $headers, string $body, int $timeout ): array {
		$r = wp_remote_post(
			$url,
			array(
				'headers' => $headers,
				'body'    => $body,
				'timeout' => $timeout,
			)
		);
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
