<?php
namespace CVM\Messages;

use CVM\Installer;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		$routes = array(
			array( '/admin/messages/pull', 'pull' ),
			array( '/admin/messages/render', 'render' ),
			array( '/admin/messages/booking/(?P<id>\d+)', 'reply' ),
			array( '/admin/messages/booking/(?P<id>\d+)/suggest', 'suggest' ),
			array( '/admin/messages/template-test', 'template_test' ),
			array( '/admin/messages/ai-test', 'ai_test' ),
			array( '/admin/messages/ai-cards', 'ai_cards' ),
			array( '/admin/messages/giro', 'trial' ),
			array( '/admin/messages/(?P<id>\d+)/send', 'send' ),
			array( '/admin/messages/(?P<id>\d+)/skip', 'skip' ),
		);
		foreach ( $routes as [ $path, $cb ] ) {
			register_rest_route(
				'cvm/v1',
				$path,
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, $cb ),
					'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ),
				)
			);
		}
	}

	private static function error( string $m, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $m, array( 'status' => $status ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function pull() {
		$r = Service::pull();
		$m = \CVM\Mail\Box::pull();
		$r['new']  += $m['new'];
		$r['error'] = '' !== $r['error'] ? $r['error'] : $m['error'];
		return '' !== $r['error'] ? self::error( $r['error'], 502 ) : new \WP_REST_Response( array( 'ok' => true, 'message' => $r['new'] ? sprintf( '%d messaggi nuovi.', $r['new'] ) : 'Nessun messaggio nuovo.' ) + $r );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function render( \WP_REST_Request $req ) {
		$b   = Bookings::find( (int) $req->get_param( 'booking' ) );
		$key = (string) $req->get_param( 'template' );
		if ( ! $b || ! isset( Templates::defaults()[ $key ] ) ) {
			return self::error( 'Prenotazione o modello non trovati.', 404 );
		}
		$lang = (string) $req->get_param( 'lang' );
		if ( isset( Templates::LANGS[ $lang ] ) && Templates::lang( $b ) !== $lang ) { // Scelta a mano: vale anche per i prossimi messaggi.
			Bookings::set_lang( (int) $b['id'], $lang );
			$b['lang'] = $lang;
		}
		return new \WP_REST_Response( array( 'ok' => true ) + Templates::render( $key, $b ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function suggest( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req['id'] );
		if ( ! $b ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		try {
			$r = Assistant::prepare( $b );
		} catch ( \Throwable $e ) {
			return self::error( 'Assistente: ' . $e->getMessage(), 502 );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'message' => Assistant::ACTIONS[ $r['action'] ] . '. ' . $r['reason'] ) + $r );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function ai_test( \WP_REST_Request $req ) {
		$t = self::body( $req );
		if ( '' === $t || mb_strlen( $t ) > 2000 ) {
			return self::error( 'Scrivi una frase di prova.' );
		}
		try {
			$r = Assistant::rehearse( $t, (string) $req->get_param( 'phase' ) );
		} catch ( \Throwable $e ) {
			return self::error( 'Assistente: ' . $e->getMessage(), 502 );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'label' => Assistant::ACTIONS[ $r['action'] ] ) + $r );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function trial( \WP_REST_Request $req ) {
		try {
			return new \WP_REST_Response( array( 'ok' => true ) + Trial::step( (string) $req->get_param( 'channel' ), max( 0, (int) $req->get_param( 'step' ) ) ) );
		} catch ( \Throwable $e ) {
			return self::error( 'Assistente: ' . $e->getMessage(), 502 );
		}
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function ai_cards( \WP_REST_Request $req ) {
		if ( $req->get_param( 'clear_gaps' ) ) {
			delete_option( Cards::GAPS );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Elenco svuotato.' ) );
		}
		if ( ! is_array( $req->get_param( 'cards' ) ) ) {
			return self::error( 'Schede non ricevute.' );
		}
		try {
			$c = Cards::save( $req->get_param( 'cards' ) );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage(), 422 );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Schede salvate.', 'cards' => $c ) );
	}

	/** Prova di un modello con dati inventati, solo a chi gestisce. @return \WP_REST_Response|\WP_Error */
	public static function template_test( \WP_REST_Request $req ) {
		$lang = sanitize_key( (string) $req->get_param( 'lang' ) );
		$r    = Templates::fill( self::body( $req ), Templates::sample( $lang ) );
		$to   = (string) Settings::get( 'direct.email_admin', '' );
		$to   = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		if ( $r['missing'] ) {
			return self::error( 'Manca il valore di ' . implode( ', ', $r['missing'] ) . '.' );
		}
		return \CVM\Direct\Mailer::letter( $to, 'Prova: ' . (string) Settings::get( 'property.name', 'Casa Volterra' ), $r['body'] ) ? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Prova inviata a ' . $to . '.' ) ) : self::error( 'WordPress non è riuscito a inviare l\'email.', 502 );
	}

	private static function body( \WP_REST_Request $req ): string {
		return trim( sanitize_textarea_field( (string) $req->get_param( 'body' ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function reply( \WP_REST_Request $req ) {
		$b    = Bookings::find( (int) $req['id'] );
		$body = self::body( $req );
		if ( ! $b ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		if ( '' === $body || mb_strlen( $body ) > 5000 ) {
			return self::error( 'Scrivi un messaggio (al massimo 5000 caratteri).' );
		}
		if ( preg_match( '/\{[a-z_]+\}/', $body, $m ) ) {
			return self::error( 'Completa il testo: c\'è ancora ' . $m[0] . '.' );
		}
		if ( null === Service::route( $b ) ) {
			return self::error( 'Nessun modo per scrivere a questo ospite: manca il portale o un indirizzo email.' );
		}
		$r = Service::reply( $b, $body );
		return $r['ok'] ? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Messaggio inviato.' ) ) : self::error( $r['error'], 502 );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function send( \WP_REST_Request $req ) {
		$m = Messages::find( (int) $req['id'] );
		if ( ! $m || ! in_array( $m['status'], array( 'draft', 'failed', 'unknown' ), true ) ) {
			return self::error( 'Questo messaggio non si può inviare: forse è già partito.', 409 );
		}
		$body = null !== $req->get_param( 'body' ) ? self::body( $req ) : (string) $m['body'];
		if ( '' === $body || mb_strlen( $body ) > 5000 ) {
			return self::error( 'Scrivi un messaggio (al massimo 5000 caratteri).' );
		}
		if ( preg_match( '/\{[a-z_]+\}/', $body, $x ) ) {
			return self::error( 'Completa il testo: c\'è ancora ' . $x[0] . '.' );
		}
		if ( $body !== $m['body'] ) {
			Messages::update( (int) $m['id'], array( 'body' => $body ) );
		}
		$r = Service::send( (int) $m['id'] );
		return $r['ok'] ? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Messaggio inviato.' ) ) : self::error( $r['error'], 502 );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function skip( \WP_REST_Request $req ) {
		$m = Messages::find( (int) $req['id'] );
		if ( ! $m || ! in_array( $m['status'], array( 'draft', 'failed', 'unknown' ), true ) ) {
			return self::error( 'Messaggio non trovato o già inviato.', 409 );
		}
		Messages::update( (int) $m['id'], array( 'status' => 'skipped' ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Messaggio scartato.' ) );
	}
}
