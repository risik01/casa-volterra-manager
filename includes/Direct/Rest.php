<?php
namespace CVM\Direct;

use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Repo\Payments;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Endpoint della prenotazione diretta: pubblici per il widget e la pagina dell'ospite,
 * il webhook di Stripe, e le azioni dell'amministratore sulle prenotazioni del sito.
 */
final class Rest {

	public const NS = 'cvm/v1';

	public static function register(): void {
		$public = array(
			array( '/direct/availability', 'GET', 'availability' ),
			array( '/direct/quote', 'POST', 'quote' ),
			array( '/direct/book', 'POST', 'book' ),
			array( '/direct/release', 'POST', 'release' ),
			array( '/direct/booking', 'GET', 'booking' ),
			array( '/direct/pay-balance', 'POST', 'pay_balance' ),
			array( '/direct/cancel', 'POST', 'guest_cancel' ),
			array( '/stripe/webhook', 'POST', 'webhook' ),
		);
		foreach ( $public as [ $path, $method, $cb ] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => '__return_true',
				)
			);
		}

		$manage = static fn(): bool => current_user_can( Installer::CAP_MANAGE );
		$admin  = array(
			array( '/admin/direct/test-stripe', 'POST', 'admin_test_stripe' ),
			array( '/admin/direct/stripe-webhook', 'POST', 'admin_stripe_webhook' ),
			array( '/admin/direct/legal-privacy', 'POST', 'admin_legal_privacy' ),
			array( '/admin/direct/legal-terms', 'POST', 'admin_legal_terms' ),
			array( '/admin/direct/legal-terms-publish', 'POST', 'admin_publish_terms' ),
			array( '/admin/direct/legal-privacy-publish', 'POST', 'admin_publish_privacy' ),
			array( '/admin/direct/test-email', 'POST', 'admin_test_email' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/cancel', 'POST', 'admin_cancel' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/refund', 'POST', 'admin_refund' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/resend', 'POST', 'admin_resend' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/charge-balance', 'POST', 'admin_charge_balance' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/security', 'POST', 'admin_security' ),
			array( '/admin/direct/bookings/(?P<id>\d+)/push', 'POST', 'admin_push' ),
		);
		foreach ( $admin as [ $path, $method, $cb ] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => $manage,
				)
			);
		}
	}

	/* ---------- Supporto ---------- */

	private static function lang( \WP_REST_Request $req ): string {
		return Texts::lang( (string) $req->get_param( 'lang' ) );
	}

	/**
	 * @param array<string,mixed> $extra
	 */
	private static function error( string $code, string $message, int $status = 400, array $extra = array() ): \WP_REST_Response {
		$res = new \WP_REST_Response( array( 'ok' => false, 'code' => $code, 'message' => $message ) + $extra, $status );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * Limite di richieste per indirizzo (salvato come hash, mai in chiaro).
	 */
	private static function limited( string $action, int $max, int $window ): bool {
		$ip  = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$key = 'cvm_rl_' . $action . '_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 20 );
		$n   = (int) get_transient( $key );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $key, $n + 1, $window );
		return false;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function body( \WP_REST_Request $req ): array {
		$json = $req->get_json_params();
		return is_array( $json ) ? $json : (array) $req->get_body_params();
	}

	/* ---------- Pubblici ---------- */

	public static function availability( \WP_REST_Request $req ): \WP_REST_Response {
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) || $to < $from || Util::nights( $from, $to ) > Availability::MAX_RANGE ) {
			return self::error( 'range', 'Intervallo non valido.' );
		}
		if ( self::limited( 'avail', 240, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', Texts::get( 'err_rate', self::lang( $req ) ), 429 );
		}
		$days = Availability::days( $from, $to );
		$res  = new \WP_REST_Response(
			array(
				'ok'           => true,
				'from'         => $from,
				'to'           => $to,
				'today'        => Util::today(),
				'firstArrival' => Availability::first_arrival(),
				'lastArrival'  => Availability::last_arrival(),
				'days'         => $days,
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function quote( \WP_REST_Request $req ): \WP_REST_Response {
		if ( self::limited( 'quote', 120, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', Texts::get( 'err_rate', self::lang( $req ) ), 429 );
		}
		$lang  = self::lang( $req );
		$quote = Quote::calculate( Quote::input( self::body( $req ) ), $lang );
		$res   = new \WP_REST_Response( array( 'ok' => true, 'quote' => self::public_quote( $quote ) ) );
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	/**
	 * @param array<string,mixed> $q
	 * @return array<string,mixed>
	 */
	private static function public_quote( array $q ): array {
		unset( $q['nightly'] );
		return $q;
	}

	public static function book( \WP_REST_Request $req ): \WP_REST_Response {
		$lang = self::lang( $req );
		$body = self::body( $req );
		// Campo trappola: i bot lo compilano, le persone non lo vedono.
		if ( '' !== trim( (string) ( $body['website'] ?? '' ) ) ) {
			return self::error( 'generic', Texts::get( 'err_generic', $lang ), 400 );
		}
		if ( self::limited( 'book', 12, 30 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', Texts::get( 'err_rate', $lang ), 429 );
		}
		$guest = array();
		foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'country', 'arrival_time', 'notes', 'invoice', 'terms' ) as $k ) {
			$guest[ $k ] = is_scalar( $body['guest'][ $k ] ?? null ) ? trim( (string) $body['guest'][ $k ] ) : '';
		}
		$guest['terms'] = ! empty( $body['guest']['terms'] ) && 'false' !== $body['guest']['terms'];
		try {
			$out = Service::create( (array) ( $body['stay'] ?? array() ), $guest, $lang, (string) ( $body['return_url'] ?? '' ) );
			\CVM\Site\Sources::booked( (int) $out['booking_id'] );
		} catch ( DirectException $e ) {
			return self::error(
				$e->error_code,
				$e->getMessage(),
				$e->http_status,
				array(
					'fields' => (object) $e->fields,
					'quote'  => $e->quote ? self::public_quote( $e->quote ) : null,
				)
			);
		} catch ( \Throwable $e ) {
			Log::error( 'direct', 'Prenotazione dal sito non riuscita: ' . $e->getMessage() );
			return self::error( 'generic', Texts::get( 'err_generic', $lang ), 500 );
		}
		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'url'   => $out['url'],
				'token' => $out['token'],
			)
		);
	}

	public static function release( \WP_REST_Request $req ): \WP_REST_Response {
		if ( self::limited( 'release', 30, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', 'Troppe richieste.', 429 );
		}
		$token = (string) ( self::body( $req )['token'] ?? '' );
		return new \WP_REST_Response( array( 'ok' => true, 'released' => Service::release_by_token( $token ) ) );
	}

	public static function booking( \WP_REST_Request $req ): \WP_REST_Response {
		if ( self::limited( 'manage', 120, 10 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', 'Troppe richieste.', 429 );
		}
		$b = Bookings::find_by_token( (string) $req->get_param( 't' ) );
		if ( ! $b ) {
			return self::error( 'not_found', Texts::get( 'manage_not_found', self::lang( $req ) ), 404 );
		}
		$session = (string) $req->get_param( 'session' );
		if ( 'pending' === $b['status'] && '' !== $session ) {
			try {
				$pay = Payments::find_by_session( $session );
				if ( $pay && (int) $pay['booking_id'] === (int) $b['id'] ) {
					$b = Service::reconcile_session( $session ) ?? $b;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		$res = new \WP_REST_Response(
			array(
				'ok'             => true,
				'status'         => (string) $b['status'],
				'payment_status' => (string) $b['payment_status'],
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	public static function pay_balance( \WP_REST_Request $req ): \WP_REST_Response {
		$lang = self::lang( $req );
		if ( self::limited( 'paybal', 10, 30 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', Texts::get( 'err_rate', $lang ), 429 );
		}
		$b = Bookings::find_by_token( (string) ( self::body( $req )['token'] ?? '' ) );
		if ( ! $b ) {
			return self::error( 'not_found', Texts::get( 'manage_not_found', $lang ), 404 );
		}
		try {
			return new \WP_REST_Response( array( 'ok' => true, 'url' => Service::balance_checkout( $b, $lang ) ) );
		} catch ( \Throwable $e ) {
			Log::error( 'direct', 'Pagina di pagamento del saldo non creata: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return self::error( 'generic', Texts::get( 'err_generic', $lang ), 502 );
		}
	}

	public static function guest_cancel( \WP_REST_Request $req ): \WP_REST_Response {
		$lang = self::lang( $req );
		if ( self::limited( 'cancel', 10, 30 * MINUTE_IN_SECONDS ) ) {
			return self::error( 'rate', Texts::get( 'err_rate', $lang ), 429 );
		}
		$body = self::body( $req );
		$b    = Bookings::find_by_token( (string) ( $body['token'] ?? '' ) );
		if ( ! $b ) {
			return self::error( 'not_found', Texts::get( 'manage_not_found', $lang ), 404 );
		}
		if ( ! Settings::get( 'direct.guest_can_cancel', false ) || 'confirmed' !== $b['status'] || $b['arrival'] <= Util::today() ) {
			return self::error( 'not_allowed', Texts::get( 'err_generic', $lang ), 403 );
		}
		$refund = Service::policy_refund( $b );
		if ( empty( $body['confirm'] ) ) {
			return new \WP_REST_Response(
				array(
					'ok'      => true,
					'refund'  => $refund,
					'message' => Texts::get( 'cancel_confirm', $lang, array( 'amount' => Texts::money( $refund, $lang, (string) $b['currency'] ) ) ),
				)
			);
		}
		try {
			$done = Service::cancel( (int) $b['id'], $refund, 'guest' );
		} catch ( \Throwable $e ) {
			Log::error( 'direct', 'Cancellazione dell\'ospite non riuscita: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return self::error( 'generic', Texts::get( 'err_generic', $lang ), 502 );
		}
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'message' => Texts::get( 'cancel_done', $lang, array( 'amount' => Texts::money( $done, $lang, (string) $b['currency'] ) ) ),
			)
		);
	}

	/* ---------- Webhook Stripe ---------- */

	public static function webhook( \WP_REST_Request $req ): \WP_REST_Response {
		$payload = (string) $req->get_body();
		$header  = (string) $req->get_header( 'stripe_signature' );
		$valid   = false;
		foreach ( array( Stripe::mode(), 'live' === Stripe::mode() ? 'test' : 'live' ) as $mode ) {
			if ( Stripe::verify_signature( $payload, $header, Stripe::webhook_secret( $mode ) ) ) {
				$valid = true;
				break;
			}
		}
		if ( ! $valid ) {
			Log::warning( 'direct', 'Webhook Stripe con firma non valida: ignorato.' );
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$event = json_decode( $payload, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}
		update_option( 'cvm_stripe_webhook_seen', time(), false );
		$obj = (array) ( $event['data']['object'] ?? array() );
		try {
			switch ( $event['type'] ) {
				case 'checkout.session.completed':
				case 'checkout.session.async_payment_succeeded':
				case 'checkout.session.expired':
					Service::reconcile_session( (string) ( $obj['id'] ?? '' ), $obj );
					break;
				case 'checkout.session.async_payment_failed':
					$pay = Payments::find_by_session( (string) ( $obj['id'] ?? '' ) );
					if ( $pay && 'pending' === $pay['status'] ) {
						Payments::update( (int) $pay['id'], array( 'status' => 'failed', 'error' => 'Pagamento rifiutato' ) );
						Service::release( (int) $pay['booking_id'], 'payment_failed' );
					}
					break;
				case 'payment_intent.succeeded':
					$pay = Payments::find_by_intent( (string) ( $obj['id'] ?? '' ) );
					if ( $pay && 'balance' === $pay['kind'] && 'paid' !== $pay['status'] ) {
						Service::balance_paid( $pay );
					}
					break;
				case 'payment_intent.payment_failed':
					$pay = Payments::find_by_intent( (string) ( $obj['id'] ?? '' ) );
					if ( $pay && 'balance' === $pay['kind'] && 'processing' === $pay['status'] ) {
						Payments::update( (int) $pay['id'], array( 'status' => 'failed', 'error' => (string) ( $obj['last_payment_error']['message'] ?? 'Pagamento rifiutato' ) ) );
					}
					break;
				case 'payment_intent.canceled':
					$pay = Payments::find_by_intent( (string) ( $obj['id'] ?? '' ) );
					if ( $pay && 'security' === $pay['kind'] && 'authorized' === $pay['status'] ) {
						Payments::update( (int) $pay['id'], array( 'status' => 'released' ) );
					}
					break;
				case 'charge.refunded':
					if ( isset( $obj['amount_refunded'] ) ) {
						\CVM\Checkin\Refund::from_stripe( (string) ( $obj['payment_intent'] ?? '' ), Stripe::from_cents( (int) $obj['amount_refunded'] ) );
					}
					$pay = Payments::find_by_intent( (string) ( $obj['payment_intent'] ?? '' ) );
					if ( $pay && isset( $obj['amount_refunded'] ) ) {
						$refunded = Stripe::from_cents( (int) $obj['amount_refunded'] );
						if ( abs( $refunded - (float) $pay['refunded'] ) > 0.009 ) {
							Payments::update( (int) $pay['id'], array( 'refunded' => $refunded, 'status' => $refunded > 0 ? 'refunded' : $pay['status'] ) );
							Bookings::update_fields( (int) $pay['booking_id'], array( 'amount_paid' => Payments::net_paid( Payments::for_booking( (int) $pay['booking_id'] ) ) ) );
							Log::info( 'direct', 'Rimborso registrato da Stripe', array( 'payment_id' => (int) $pay['id'], 'refunded' => $refunded ) );
						}
					}
					break;
			}
		} catch ( \Throwable $e ) {
			Log::error( 'direct', 'Errore nel webhook Stripe (' . $event['type'] . '): ' . $e->getMessage() );
			// 500: Stripe riprova più tardi.
			return new \WP_REST_Response( array( 'ok' => false ), 500 );
		}
		return new \WP_REST_Response( array( 'ok' => true ) );
	}

	public static function webhook_url(): string {
		return rest_url( self::NS . '/stripe/webhook' );
	}

	/* ---------- Amministrazione ---------- */

	private static function admin_error( string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $message, array( 'status' => $status ) );
	}

	/**
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function direct_booking( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req['id'] );
		if ( ! $b || 'direct' !== $b['source'] ) {
			return self::admin_error( 'Prenotazione del sito non trovata.', 404 );
		}
		return $b;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function admin_stripe_webhook() {
		$url = self::webhook_url();
		if ( ! str_starts_with( $url, 'https://' ) ) {
			return new \WP_Error( 'cvm_error', 'Stripe accetta solo indirizzi https.', array( 'status' => 422 ) );
		}
		try {
			Secrets::set( 'stripe_' . Stripe::mode() . '_webhook', Stripe::make()->create_webhook( $url ) );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'cvm_error', 'Non riuscito: ' . $e->getMessage() . ' Se usi una chiave limitata, serve il permesso di scrittura su Webhook Endpoints.', array( 'status' => 502 ) );
		}
		Log::info( 'direct', 'Webhook Stripe creato', array( 'modalità' => Stripe::mode() ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Conferma automatica attiva (' . ( 'live' === Stripe::mode() ? 'pagamenti veri' : 'modalità di prova' ) . ').' ) );
	}

	public static function admin_legal_privacy(): \WP_REST_Response {
		return self::legal( 'privacy' );
	}

	public static function admin_legal_terms(): \WP_REST_Response {
		return self::legal( 'terms' );
	}

	public static function admin_publish_terms() {
		try {
			$d = LegalPages::publish_terms();
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Condizioni pubblicate su ' . $d['url'] . ( $d['archive'] ? '. Le vecchie sono in Pagine, private.' : '.' ), 'edit' => admin_url( 'post.php?post=' . $d['id'] . '&action=edit' ) ) );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 422 );
		}
	}

	public static function admin_publish_privacy() {
		try {
			$d = LegalPages::publish_privacy();
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Privacy pubblicata su ' . $d['url'] . ', in italiano e inglese. È già collegata a check-in e prenotazione.', 'edit' => admin_url( 'post.php?post=' . $d['id'] . '&action=edit' ) ) );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 422 );
		}
	}

	private static function legal( string $kind ): \WP_REST_Response {
		$d = LegalPages::draft( $kind );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $d['created'] ? 'Bozza creata: la trovi in Pagine, tra le bozze.' : ( $d['updated'] ? 'Bozza aggiornata con le impostazioni di adesso.' : 'Questa pagina l\'hai già modificata o pubblicata: non la tocco. La trovi in Pagine.' ), 'edit' => $d['url'] ) );
	}

	public static function admin_test_stripe() {
		try {
			$acc  = Stripe::make()->account();
			$name = (string) ( $acc['settings']['dashboard']['display_name'] ?? $acc['business_profile']['name'] ?? $acc['email'] ?? $acc['id'] ?? '' );
			$msg  = sprintf( 'Collegato all\'account Stripe %s (%s), modalità %s.', $name, strtoupper( (string) ( $acc['country'] ?? '' ) ), 'live' === Stripe::mode() ? 'reale' : 'test' );
			if ( isset( $acc['charges_enabled'] ) && ! $acc['charges_enabled'] ) {
				$msg .= ' Attenzione: l\'account non può ancora ricevere pagamenti (completa l\'attivazione su Stripe).';
			}
			return new \WP_REST_Response( array( 'ok' => true, 'message' => $msg ) );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 502 );
		}
	}

	public static function admin_test_email( \WP_REST_Request $req ) {
		$template = (string) $req->get_param( 'template' );
		$lang     = Texts::lang( (string) $req->get_param( 'lang' ) );
		$to       = (string) wp_get_current_user()->user_email;
		if ( ! in_array( $template, Mailer::TEMPLATES, true ) ) {
			$template = 'confirm';
		}
		return Mailer::test( $template, $lang, $to )
			? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Email di prova inviata a ' . $to . '.' ) )
			: self::admin_error( 'Invio non riuscito: controlla la casella che spedisce, in Prenotazione diretta → Email.', 502 );
	}

	public static function admin_cancel( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$refund = $req->get_param( 'refund' );
		$refund = null === $refund || '' === $refund ? Service::policy_refund( $b ) : (float) str_replace( ',', '.', (string) $refund );
		try {
			$done = Service::cancel( (int) $b['id'], max( 0, $refund ), 'admin', filter_var( $req->get_param( 'notify' ) ?? true, FILTER_VALIDATE_BOOLEAN ) );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 502 );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Prenotazione cancellata. Rimborsati ' . Util::money( $done ) . '.' ) );
	}

	public static function admin_refund( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$p      = Payments::find( (int) $req->get_param( 'payment_id' ) );
		$amount = (float) str_replace( ',', '.', (string) $req->get_param( 'amount' ) );
		if ( ! $p || (int) $p['booking_id'] !== (int) $b['id'] || 'security' === $p['kind'] ) {
			return self::admin_error( 'Pagamento non trovato.' );
		}
		if ( $amount <= 0 || $amount > (float) $p['amount'] - (float) $p['refunded'] + 0.001 ) {
			return self::admin_error( 'Importo non valido: al massimo ' . Util::money( (float) $p['amount'] - (float) $p['refunded'] ) . '.' );
		}
		try {
			Service::refund_payment( $p, $amount, 'Rimborso manuale' );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 502 );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Rimborsati ' . Util::money( $amount ) . '.' ) );
	}

	public static function admin_resend( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$template = 'cancelled' === $b['status'] ? 'cancel' : 'confirm';
		return Mailer::guest( $template, $b )
			? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Email inviata a ' . $b['email'] . '.' ) )
			: self::admin_error( 'Invio non riuscito.', 502 );
	}

	public static function admin_charge_balance( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$p = Payments::latest( (int) $b['id'], 'balance' );
		if ( ! $p || ! in_array( $p['status'], array( 'scheduled', 'failed' ), true ) ) {
			return self::admin_error( 'Nessun saldo da addebitare.' );
		}
		$ok = Service::charge_balance( $p, $b );
		$p  = (array) Payments::find( (int) $p['id'] );
		return $ok
			? new \WP_REST_Response( array( 'ok' => true, 'message' => 'paid' === $p['status'] ? 'Saldo addebitato.' : 'Addebito in corso: l\'esito arriva da Stripe.' ) )
			: self::admin_error( 'Addebito non riuscito: ' . $p['error'], 402 );
	}

	public static function admin_security( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		$p = Payments::latest( (int) $b['id'], 'security' );
		if ( ! $p || 'authorized' !== $p['status'] ) {
			return self::admin_error( 'Nessuna cauzione bloccata.' );
		}
		try {
			if ( 'capture' === $req->get_param( 'action' ) ) {
				$amount = (float) str_replace( ',', '.', (string) $req->get_param( 'amount' ) );
				Service::security_capture( $p, $amount );
				return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Trattenuti ' . Util::money( min( $amount, (float) $p['amount'] ) ) . ' dalla cauzione.' ) );
			}
			Service::security_release( $p );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Cauzione liberata.' ) );
		} catch ( \Throwable $e ) {
			return self::admin_error( $e->getMessage(), 502 );
		}
	}

	public static function admin_push( \WP_REST_Request $req ) {
		$b = self::direct_booking( $req );
		if ( is_wp_error( $b ) ) {
			return $b;
		}
		if ( 'confirmed' !== $b['status'] ) {
			return self::admin_error( 'Si invia a Beds24 solo una prenotazione confermata.' );
		}
		return Service::push_confirmed( $b )
			? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Inviata a Beds24.' ) )
			: self::admin_error( 'Invio a Beds24 non riuscito: vedi il registro.', 502 );
	}
}
