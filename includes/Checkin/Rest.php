<?php
namespace CVM\Checkin;

use CVM\Direct\Stripe;
use CVM\Guide\Service as Guide;
use CVM\Guide\Store as GuideStore;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		foreach ( array( 'submit', 'pay', 'document', 'identity', 'contract' ) as $cb ) {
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
		$mail = $req->get_param( 'email' );
		$mail = is_string( $mail ) ? \CVM\Guests\Store::real_email( $mail ) : ''; // L'indirizzo finto del portale non vale: scade.
		if ( '' === $mail && ! Module::elsewhere( (int) $b['id'] ) ) { // Chi arriva da un altro servizio lo registra chi gestisce, che l'email può non averla.
			$err['email'] = 'ct_email';
		}
		if ( $err ) {
			return self::fail( 'invalid', 422, array( 'errors' => $err ) );
		}
		if ( '' !== $mail ) {
			\CVM\Repo\Bookings::set_email( (int) $b['id'], $mail );
			$b['email'] = $mail;
		}
		Service::submit( $b, $guests, self::lang( $req ) );
		if ( $req->get_param( 'promo' ) && \CVM\Guests\Module::ask( $b ) ) {
			\CVM\Guests\Store::from_checkin( $b, self::lang( $req ) );
		}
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

	public static function document( \WP_REST_Request $req ): \WP_REST_Response {
		$b = self::booking( $req );
		if ( $b instanceof \WP_REST_Response ) {
			return $b;
		}
		$s = Service::state( $b );
		if ( ! $s['submitted'] || $s['docs'] || 'photo' !== Documents::info( $s['row'] )['mode'] ) {
			return self::fail( 'already', 409 );
		}
		try {
			Documents::upload( $b, $s['row'], (array) $req->get_json_params() );
		} catch ( \InvalidArgumentException $e ) {
			[ $side, $why ] = explode( '.', $e->getMessage() );
			return self::fail( $why, 422, array( 'side' => $side ) );
		} catch ( \Throwable $e ) {
			Log::error( 'checkin', $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return self::fail( 'generic', 500 );
		}
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	public static function identity( \WP_REST_Request $req ): \WP_REST_Response {
		$b = self::booking( $req );
		if ( $b instanceof \WP_REST_Response ) {
			return $b;
		}
		$s = Service::state( $b );
		if ( ! $s['submitted'] || $s['docs'] || 'stripe' !== Documents::info( $s['row'] )['mode'] ) {
			return self::fail( 'already', 409 );
		}
		try {
			return new \WP_REST_Response( array( 'ok' => true, 'url' => Documents::start( $b, $s['row'], self::lang( $req ) ) ) );
		} catch ( \Throwable $e ) {
			// Stripe Identity spento o fermo: l'ospite non resta bloccato, passa alle foto.
			Log::error( 'checkin', 'Stripe Identity non disponibile, uso le foto: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			Documents::put( (int) $b['id'], array( 'status' => '', 'mode' => 'photo' ) );
			return new \WP_REST_Response( array( 'ok' => true, 'url' => '' ) );
		}
	}

	public static function contract( \WP_REST_Request $req ): \WP_REST_Response {
		$b = self::booking( $req );
		if ( $b instanceof \WP_REST_Response ) {
			return $b;
		}
		$s    = Service::state( $b );
		$need = Contract::need( $b )['mode'];
		$done = Contract::signed( $s['row'] );
		if ( ! $s['submitted'] || '' === $need || ( $done && ( 'sign' === $done['kind'] || 'read' === $need ) ) ) {
			return self::fail( 'already', 409 );
		}
		if ( true !== $req->get_param( 'accept' ) ) {
			return self::fail( 'ct_accept', 422 );
		}
		$str  = static fn( string $k ): string => is_string( $req->get_param( $k ) ) ? $req->get_param( $k ) : '';
		$lang = self::lang( $req );
		if ( 'read' === $need ) {
			Contract::read( $b, $lang );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		$sign = '' !== $str( 'a' ) || '' !== $str( 'b' );
		$err  = $sign ? Contract::sign( $b, $str( 'a' ), $str( 'b' ), $lang ) : Contract::send( $b, sanitize_email( $str( 'email' ) ), $lang );
		if ( '' !== $err ) {
			return self::fail( 'ct_' . $err, 'slow' === $err ? 429 : ( 'mail' === $err ? 502 : 422 ) );
		}
		if ( $sign ) {
			Service::advance( $b );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'sent' => ! $sign ) );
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
		if ( 'elsewhere' === $do || 'elsewhere-off' === $do ) {
			Module::set_elsewhere( $id, 'elsewhere' === $do );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'elsewhere' === $do ? 'Segnato: niente promemoria.' : 'Riceverà di nuovo i promemoria.' ) );
		}
		if ( ! in_array( $do, array( 'reopen', 'remind' ), true ) && ! $s['submitted'] ) {
			return new \WP_Error( 'cvm_error', 'L\'ospite non ha ancora compilato il check-in.', array( 'status' => 409 ) );
		}
		switch ( $do ) {
			case 'identify':
				if ( ! $s['docs'] ) {
					return new \WP_Error( 'cvm_error', 'L\'ospite non ha ancora mandato il documento.', array( 'status' => 409 ) );
				}
				Store::put( $id, array( 'identified_at' => Util::now_mysql() ) );
				$msg = trim( 'Documenti accettati. ' . ( ! $s['contract'] ? 'Le informazioni partono appena firma il contratto.' : ''  ) . ( ! $s['contract'] ? '' : ( $s['left'] >= 0.01 && Settings::get( 'checkin.guide_needs_tax', true ) ? 'Le informazioni partono appena paga la tassa.' : Service::advance( $b ) ) ) );
				break;
			case 'migrated': // Documenti e tassa già a posto su un altro servizio: si completa senza scrivere all'ospite.
				if ( ! Module::elsewhere( $id ) ) {
					return new \WP_Error( 'cvm_error', 'Prima segna che ha già fatto il check-in altrove.', array( 'status' => 409 ) );
				}
				$now = Util::now_mysql();
				Documents::put( $id, array( 'status' => 'done', 'mode' => 'manuale' ) );
				if ( ! $s['contract'] ) {
					Contract::waive( $id );
				}
				Store::put( $id, ( $s['left'] >= 0.01 ? array( 'tax_paid' => $s['paid'] + $s['left'], 'tax_method' => 'manuale', 'paid_at' => $now ) : array() ) + array( 'identified_at' => $now, 'notified_at' => $now, 'info_at' => $now ) );
				$msg = 'Completato. All\'ospite non è partito niente; schedina e Comune partono da qui.';
				break;
			case 'contract-skip':
				Contract::waive( $id );
				$msg = trim( 'Si va avanti senza contratto firmato. ' . Service::advance( $b ) );
				break;
			case 'remind':
				if ( $s['review'] ) {
					return new \WP_Error( 'cvm_error', 'Ha già finito.', array( 'status' => 409 ) );
				}
				$r = \CVM\Modules::enabled( 'messages' ) ? \CVM\Messages\Service::send_template( 'documents', $b, \CVM\Messages\Templates::lang( $b ) ) : array( 'ok' => false, 'error' => 'il modulo Messaggi è spento' );
				if ( ! $r['ok'] ) {
					return new \WP_Error( 'cvm_error', 'Promemoria non inviato: ' . rtrim( $r['error'], '.' ) . '.', array( 'status' => 422 ) );
				}
				$msg = 'Promemoria inviato.';
				break;
			case 'info':
				if ( ! $s['ready'] ) {
					return new \WP_Error( 'cvm_error', 'Mancano ancora dei passi.', array( 'status' => 409 ) );
				}
				$msg = Service::send_info( $b );
				break;
			case 'doc-redo':
				Documents::drop( $id );
				Documents::put( $id, array( 'status' => 'redo', 'mode' => Documents::mode() ) );
				Store::put( $id, array( 'identified_at' => null, 'notified_at' => null, 'info_at' => null ) );
				$msg = 'Foto rifiutate: sulla sua pagina l\'ospite trova la richiesta di rifarle.';
				break;
			case 'doc-ok':
				Documents::put( $id, array( 'status' => 'done', 'mode' => 'manuale' ) );
				$msg = 'Documento segnato come ricevuto.';
				break;
			case 'unidentify':
				Store::put( $id, array( 'identified_at' => null ) );
				$msg = 'Accettazione annullata: la guida è di nuovo chiusa.';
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
				$msg = trim( 'Tassa segnata come pagata. ' . Service::advance( $b ) );
				break;
			case 'refund':
				try {
					$msg = Refund::run( $b, $req->get_params() );
				} catch ( \Throwable $e ) {
					return new \WP_Error( 'cvm_error', $e->getMessage(), array( 'status' => 409 ) );
				}
				return new \WP_REST_Response( array( 'ok' => true, 'message' => $msg ) );
			case 'erase':
				$why = Service::erase_blocker( $b, $s['row'] );
				if ( '' !== $why ) {
					return new \WP_Error( 'cvm_error', $why, array( 'status' => 409 ) );
				}
				Service::erase_now( $b );
				$msg = 'Dati delle persone cancellati. Restano le ricevute e il riepilogo della tassa.';
				break;
			case 'reopen':
				Store::put( $id, array( 'status' => 'open', 'identified_at' => null, 'notified_at' => null, 'info_at' => null ) );
				$msg = 'Check-in riaperto: l\'ospite può compilarlo di nuovo.';
				break;
			default:
				return new \WP_Error( 'cvm_error', 'Azione sconosciuta.', array( 'status' => 400 ) );
		}
		Log::info( 'checkin', $msg, array( 'booking_id' => $id ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $msg ) );
	}
}
