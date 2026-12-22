<?php
namespace CVM\Guide;

use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		register_rest_route( 'cvm/v1', '/guide/chat', array( 'methods' => 'POST', 'callback' => array( Chat::class, 'rest' ), 'permission_callback' => '__return_true' ) );
		foreach ( array( 'save' => '/admin/guide/save', 'translate' => '/admin/guide/translate', 'unlock' => '/admin/guide/unlock' ) as $cb => $path ) {
			register_rest_route( 'cvm/v1', $path, array( 'methods' => 'POST', 'callback' => array( self::class, $cb ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
		}
	}

	public static function save( \WP_REST_Request $req ): \WP_REST_Response {
		$g = Store::save( (array) $req->get_json_params() );
		Log::info( 'guide', 'Guida salvata', array( 'sezioni' => count( $g['sections'] ) ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Guida salvata.', 'pending' => Store::pending() ) + $g );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function translate( \WP_REST_Request $req ) {
		$g    = Store::get();
		$lang = (string) $req->get_param( 'lang' );
		$s    = array_values( array_filter( $g['sections'], static fn( $x ) => $x['id'] === (string) $req->get_param( 'id' ) ) )[0] ?? null;
		if ( ! $s || ! in_array( $lang, $g['settings']['langs'], true ) ) {
			return new \WP_Error( 'cvm_error', 'Sezione o lingua non trovata.', array( 'status' => 404 ) );
		}
		try {
			$t = Translator::translate( $s, $g['settings']['source'], $lang );
		} catch ( \Throwable $e ) {
			Log::warning( 'guide', 'Traduzione non riuscita: ' . $e->getMessage(), array( 'sezione' => $s['id'], 'lingua' => $lang ) );
			return new \WP_Error( 'cvm_error', $e->getMessage(), array( 'status' => 502 ) );
		}
		$hash = Store::hash( $s );
		if ( ! Store::put_translation( $s['id'], $lang, $t, $hash ) ) {
			return new \WP_Error( 'cvm_error', 'Il testo è cambiato durante la traduzione: riprova.', array( 'status' => 409 ) );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'translation' => $t + array( 'hash' => $hash ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function unlock( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req->get_param( 'booking' ) );
		if ( ! $b || 'confirmed' !== $b['status'] ) {
			return new \WP_Error( 'cvm_error', 'Prenotazione non trovata o non confermata.', array( 'status' => 404 ) );
		}
		$on = (bool) $req->get_param( 'on' );
		Service::set_unlocked( (int) $b['id'], $on );
		Log::info( 'guide', $on ? 'Guida sbloccata' : 'Guida bloccata', array( 'booking_id' => (int) $b['id'] ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $on ? 'Guida sbloccata.' : 'Guida bloccata.' ) );
	}
}
