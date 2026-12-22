<?php
namespace CVM\Checkin;

use CVM\Direct\Stripe;
use CVM\Guide\Service as Guide;
use CVM\Guide\Store as GuideStore;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		foreach ( array( 'submit', 'pay' ) as $cb ) {
			register_rest_route( 'cvm/v1', '/checkin/' . $cb, array( 'methods' => 'POST', 'callback' => array( self::class, $cb ), 'permission_callback' => '__return_true' ) );
		}
		register_rest_route( 'cvm/v1', '/admin/checkin', array( 'methods' => 'POST', 'callback' => array( self::class, 'admin' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
	}

	private static function fail( string $code, int $status, array $extra = array() ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => false, 'code' => $code ) + $extra, $status );
	}

	/** Prenotazione valida per questo indirizzo personale, con un limite di tentativi. @return array<string,mixed>|\WP_REST_Response */
	private static function booking( \WP_REST_Request $req ) {
		$ip  = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$key = 'cvm_rl_checkin_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= 40 ) {
			return self::fail( 'slow', 429 );
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		$t = $req->get_param( 'token' );
		$b = is_string( $t ) ? Guide::find( $t ) : null;
		return $b && 'confirmed' === $b['status'] && $b['departure'] >= Util::today() ? $b : self::fail( 'missing', 404 );
	}

	private static function lang( \WP_REST_Request $req ): string {
		$l = $req->get_param( 'lang' );
		return is_string( $l ) && isset( GuideStore::LANGS[ $l ] ) ? $l : 'en';
	}

	public static function submit( \WP_REST_Request $req ): \WP_REST_Response {
		$b = self::booking( $req );
		if ( $b instanceof \WP_REST_Response ) {
			return $b;
		}
		if ( Service::state( $b )['submitted'] ) {
			return self::fail( 'already', 409 );
		}
		[ $guests, $err ] = Service::validate( $b, (array) $req->get_json_params() );
		if ( $err ) {
			return self::fail( 'invalid', 422, array( 'errors' => $err ) );
		}
		Service::submit( $b, $guests, self::lang( $req ) );
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	public static function pay( \WP_REST_Request $req ): \WP_REST_Response {
		$b = self::booking( $req );
		if ( $b instanceof \WP_REST_Response ) {
			return $b;
		}
		if ( ! Stripe::is_configured() ) {
			return self::fail( 'pay', 503 );
		}
		try {
			return new \WP_REST_Response( array( 'ok' => true, 'url' => Service::checkout( $b, self::lang( $req ) ) ) );
		} catch ( \Throwable $e ) {
			if ( 'nothing_due' === $e->getMessage() ) {
				return new \WP_REST_Response( array( 'ok' => true, 'url' => '' ) );
			}
			Log::error( 'checkin', 'Pagamento della tassa non avviato: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return self::fail( 'pay', 502 );
		}
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function admin( \WP_REST_Request $req ) {
		$do = (string) $req->get_param( 'do' );
		if ( 'test-on' === $do || 'test-off' === $do ) {
			if ( 'test-on' === $do ) {
				Service::test_booking( true );
			} else {
				Service::test_remove();
			}
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		$b = Bookings::find( (int) $req->get_param( 'booking' ) );
		if ( ! $b || 'confirmed' !== $b['status'] ) {
			return new \WP_Error( 'cvm_error', 'Prenotazione non trovata o non confermata.', array( 'status' => 404 ) );
		}
		$s  = Service::state( $b );
		$id = (int) $b['id'];
		if ( 'reopen' !== $do && ! $s['submitted'] ) {
			return new \WP_Error( 'cvm_error', 'L\'ospite non ha ancora compilato il check-in.', array( 'status' => 409 ) );
		}
		switch ( $do ) {
			case 'identify':
				Store::put( $id, array( 'identified_at' => Util::now_mysql() ) );
				$msg = 'Identità verificata.';
				break;
			case 'unidentify':
				Store::put( $id, array( 'identified_at' => null ) );
				$msg = 'Riconoscimento annullato.';
				break;
			case 'cash':
				if ( $s['left'] < 0.01 ) {
					return new \WP_Error( 'cvm_error', 'La tassa risulta già pagata.', array( 'status' => 409 ) );
				}
				if ( '' !== (string) $s['row']['stripe_session'] ) {
					// Con una pagina di pagamento aperta l'ospite potrebbe pagare due volte.
					try {
						$st  = Stripe::make( (string) $s['row']['stripe_mode'] );
						$old = $st->retrieve_checkout( (string) $s['row']['stripe_session'] );
						if ( Service::apply( $s['row'], $old ) ) {
							return new \WP_REST_Response( array( 'ok' => true, 'message' => 'L\'ospite aveva appena pagato con la carta.' ) );
						}
						if ( 'open' === ( $old['status'] ?? '' ) ) {
							$st->expire_checkout( (string) $old['id'] );
						}
					} catch ( \Throwable $e ) {
						return new \WP_Error( 'cvm_error', 'Non riesco a chiudere il pagamento aperto su Stripe: riprova. ' . $e->getMessage(), array( 'status' => 502 ) );
					}
				}
				Store::put( $id, array( 'tax_paid' => $s['paid'] + $s['left'], 'tax_method' => 'manuale', 'stripe_session' => '', 'paid_at' => Util::now_mysql() ) );
				$msg = 'Tassa segnata come pagata.';
				break;
			case 'reopen':
				Store::put( $id, array( 'status' => 'open', 'identified_at' => null ) );
				$msg = 'Check-in riaperto: l\'ospite può compilarlo di nuovo.';
				break;
			default:
				return new \WP_Error( 'cvm_error', 'Azione sconosciuta.', array( 'status' => 400 ) );
		}
		Log::info( 'checkin', $msg, array( 'booking_id' => $id ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $msg ) );
	}
}
