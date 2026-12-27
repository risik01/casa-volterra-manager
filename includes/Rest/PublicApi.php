<?php
namespace CVM\Rest;

use CVM\Channels\ICal;
use CVM\HomeAssistant;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint per sistemi esterni: Home Assistant (token), webhook Beds24 (chiave),
 * feed iCal in uscita (chiave nel percorso).
 */
final class PublicApi {

	public const NS = 'cvm/v1';

	public static function register(): void {
		if ( Modules::enabled( 'homeassistant' ) ) {
			self::register_ha();
		}
		if ( Modules::enabled( 'beds24' ) ) {
			register_rest_route(
				self::NS,
				'/webhook/beds24',
				array(
					'methods'             => array( 'POST', 'GET' ),
					'callback'            => array( self::class, 'beds24_webhook' ),
					'permission_callback' => array( self::class, 'check_webhook_key' ),
				)
			);
		}
		// Il seguito di un avviso di Beds24, chiamato dal sito stesso con un gettone usa e getta.
		register_rest_route(
			self::NS,
			'/live',
			array(
				'methods'             => 'POST',
				'callback'            => array( \CVM\Live::class, 'rest' ),
				'permission_callback' => array( \CVM\Live::class, 'rest_allowed' ),
			)
		);
		if ( Modules::enabled( 'ical' ) ) {
			register_rest_route(
				self::NS,
				'/ical/(?P<key>[A-Za-z0-9]{12,64})',
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'ical' ),
					'permission_callback' => '__return_true',
				)
			);
			add_filter( 'rest_pre_serve_request', array( self::class, 'serve_ical' ), 10, 4 );
		}
	}

	private static function register_ha(): void {
		register_rest_route(
			self::NS,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => array( self::class, 'check_token' ),
			)
		);

		register_rest_route(
			self::NS,
			'/bookings',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'bookings' ),
				'permission_callback' => array( self::class, 'check_token' ),
				'args'                => array(
					'from' => array( 'type' => 'string' ),
					'to'   => array( 'type' => 'string' ),
				),
			)
		);

	}

	public static function check_token( \WP_REST_Request $req ): bool {
		$expected = Secrets::get( 'ha_token' );
		if ( '' === $expected ) {
			return false;
		}
		$given = '';
		$auth  = (string) $req->get_header( 'authorization' );
		if ( preg_match( '/^Bearer\s+(\S+)$/i', $auth, $m ) ) {
			$given = $m[1];
		}
		if ( '' === $given ) {
			$given = (string) $req->get_header( 'x_cvm_token' );
		}
		return '' !== $given && hash_equals( $expected, $given );
	}

	public static function check_webhook_key( \WP_REST_Request $req ): bool {
		$expected = Secrets::get( 'webhook_key' );
		$given    = (string) $req->get_param( 'key' );
		return '' !== $expected && '' !== $given && hash_equals( $expected, $given );
	}

	public static function status(): \WP_REST_Response {
		$res = new \WP_REST_Response( HomeAssistant::status() );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function bookings( \WP_REST_Request $req ): \WP_REST_Response {
		$from = Util::is_date( (string) $req->get_param( 'from' ) ) ? (string) $req->get_param( 'from' ) : Util::today();
		$to   = Util::is_date( (string) $req->get_param( 'to' ) ) ? (string) $req->get_param( 'to' ) : Util::add_days( $from, 60 );
		$rows = Bookings::dedupe( Bookings::in_range( $from, $to ) );
		return new \WP_REST_Response(
			array(
				'from'     => $from,
				'to'       => $to,
				'bookings' => array_map( array( HomeAssistant::class, 'booking_view' ), $rows ),
			)
		);
	}

	/**
	 * Beds24 avvisa che qualcosa è cambiato su una prenotazione (anche un messaggio dell'ospite):
	 * si risponde subito e si lavora appena chiusa la risposta, senza aspettare il giro pianificato.
	 */
	public static function beds24_webhook( \WP_REST_Request $req ): \WP_REST_Response {
		$body = $req->get_json_params();
		$body = is_array( $body ) ? $body : array();
		$id   = $body['booking']['id'] ?? $body['id'] ?? $body['bookingId'] ?? '';
		\CVM\Channels\Beds24Client::mark_webhook_received();
		// Nel registro solo il numero e la forma dell'avviso: mai nomi o testi.
		Log::info(
			'beds24',
			'Webhook ricevuto',
			array(
				'booking'  => is_scalar( $id ) && '' !== (string) $id ? $id : null,
				'parts'    => array_slice( array_keys( $body ), 0, 12 ),
				'messages' => is_array( $body['messages'] ?? null ) ? count( $body['messages'] ) : null,
			)
		);
		\CVM\Live::arrived( is_scalar( $id ) ? (string) $id : '' );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	public static function ical( \WP_REST_Request $req ) {
		$expected = (string) Settings::get( 'ical.export_key', '' );
		if ( '' === $expected || ! hash_equals( $expected, (string) $req['key'] ) ) {
			return new \WP_Error( 'cvm_ical_key', 'Feed non trovato.', array( 'status' => 404 ) );
		}
		$today = Util::today();
		$rows  = array_values(
			array_filter(
				Bookings::dedupe( Bookings::in_range( Util::add_days( $today, -30 ), Util::add_days( $today, 730 ) ) ),
				static function ( $b ) {
					if ( 'cancelled' === $b['status'] ) {
						return false;
					}
					return 'block' !== $b['status'] || (bool) Settings::get( 'ical.export_include_blocks', true );
				}
			)
		);
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return new \WP_REST_Response(
			array(
				'__cvm_ical' => ICal::export( $rows, (string) Settings::get( 'property.name', 'Casa Volterra' ), '' !== $host ? $host : 'localhost' ),
			)
		);
	}

	/**
	 * Restituisce il feed come text/calendar invece che JSON.
	 *
	 * @param mixed $result
	 */
	public static function serve_ical( $served, $result, \WP_REST_Request $request, \WP_REST_Server $server ) {
		if ( $served || ! ( $result instanceof \WP_REST_Response ) ) {
			return $served;
		}
		$data = $result->get_data();
		if ( ! is_array( $data ) || ! isset( $data['__cvm_ical'] ) ) {
			return $served;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/calendar; charset=utf-8' );
			header( 'Content-Disposition: inline; filename="casa-volterra.ics"' );
			header( 'Cache-Control: no-store' );
		}
		echo $data['__cvm_ical']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return true;
	}

	public static function status_url(): string {
		return rest_url( self::NS . '/status' );
	}

	public static function webhook_url(): string {
		return add_query_arg( 'key', rawurlencode( Secrets::get( 'webhook_key' ) ), rest_url( self::NS . '/webhook/beds24' ) );
	}

	public static function ical_url(): string {
		return rest_url( self::NS . '/ical/' . Settings::get( 'ical.export_key', '' ) );
	}
}
