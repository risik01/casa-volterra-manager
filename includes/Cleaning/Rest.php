<?php
namespace CVM\Cleaning;

use CVM\Installer;
use CVM\Log;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		$can    = static fn(): bool => Module::can();
		$manage = static fn(): bool => current_user_can( Installer::CAP_MANAGE );
		foreach ( array( array( 'GET', 'list', $can ), array( 'POST', 'mark', $can ), array( 'POST', 'edit', $manage ), array( 'POST', 'money', $manage ), array( 'GET', 'text', $manage ) ) as [ $m, $cb, $perm ] ) {
			register_rest_route( 'cvm/v1', "/admin/clean/{$cb}", array( 'methods' => $m, 'callback' => array( self::class, 'text' === $cb ? 'text' : ( 'list' === $cb ? 'index' : $cb ) ), 'permission_callback' => $perm ) );
		}
	}

	private static function ok( array $d = array() ): \WP_REST_Response {
		$r = new \WP_REST_Response( $d + array( 'ok' => true ) );
		$r->header( 'Cache-Control', 'no-store, private' );
		return $r;
	}

	private static function error( string $m, int $s = 422 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function index( \WP_REST_Request $req ) {
		$manage = current_user_can( Installer::CAP_MANAGE );
		$month  = (string) $req->get_param( 'month' );
		$t      = Util::today();
		if ( '' !== $month && ! preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $month ) ) {
			return self::error( 'Mese non valido.' );
		}
		$from = '' !== $month ? $month . '-01' : Util::add_days( $t, -7 );
		$to   = '' !== $month ? gmdate( 'Y-m-t', (int) strtotime( $from . ' UTC' ) ) : Util::add_days( $t, 120 );
		return self::ok( array( 'today' => $t, 'manage' => $manage, 'push' => '' !== \CVM\App\Push::mine(), 'jobs' => array_map( static fn( $j ) => Service::view( $j, $manage ), Service::jobs( $from, $to ) ) ) );
	}

	/** Fatto, annulla, problema: li usa chi pulisce. @return \WP_REST_Response|\WP_Error */
	public static function mark( \WP_REST_Request $req ) {
		$ref = (string) $req->get_param( 'ref' );
		$j   = Service::find( $ref );
		if ( ! $j ) {
			return self::error( 'Pulizia non trovata: forse la prenotazione è cambiata.', 404 );
		}
		$do    = (string) $req->get_param( 'do' );
		$issue = mb_substr( trim( sanitize_textarea_field( is_string( $req->get_param( 'issue' ) ) ? $req->get_param( 'issue' ) : '' ) ), 0, 600 );
		$day   = wp_date( 'D j M', (int) strtotime( $j['day'] . ' 12:00 UTC' ) );
		$who   = wp_get_current_user()->display_name;
		if ( 'done' === $do ) {
			if ( $j['day'] > Util::today() ) {
				return self::error( 'Questa pulizia non è ancora arrivata.', 409 );
			}
			Service::put( $ref, $j['day'], array( 'status' => 'done', 'done_at' => Util::now_mysql(), 'done_by' => get_current_user_id() ) );
			do_action( 'cvm_cleaning_done', $day, $who );
			$msg = 'Segnata come fatta.';
		} elseif ( 'undo' === $do ) {
			Service::put( $ref, $j['day'], array( 'status' => '', 'done_at' => null, 'done_by' => 0 ) );
			$msg = 'Riaperta.';
		} elseif ( 'issue' === $do ) {
			Service::put( $ref, $j['day'], array( 'issue' => $issue ) );
			if ( '' !== $issue ) {
				do_action( 'cvm_cleaning_issue', $day, $who, $issue );
			}
			$msg = '' !== $issue ? 'Segnalazione inviata.' : 'Segnalazione tolta.';
		} else {
			return self::error( 'Azione sconosciuta.', 400 );
		}
		Log::info( 'cleaning', $msg, array( 'giorno' => $j['day'], 'utente' => $who ) );
		return self::ok( array( 'message' => $msg ) );
	}

	/** Note, costo, voto, pulizie in più: solo chi gestisce. @return \WP_REST_Response|\WP_Error */
	public static function edit( \WP_REST_Request $req ) {
		$do   = (string) $req->get_param( 'do' );
		$note = mb_substr( trim( sanitize_textarea_field( is_string( $req->get_param( 'note' ) ) ? $req->get_param( 'note' ) : '' ) ), 0, 400 );
		if ( 'extra' === $do ) {
			$day = (string) $req->get_param( 'day' );
			if ( ! Util::is_date( $day ) ) {
				return self::error( 'Scegli il giorno.' );
			}
			Service::add_extra( $day, $note );
			return self::ok( array( 'message' => 'Pulizia aggiunta.' ) );
		}
		$ref = (string) $req->get_param( 'ref' );
		$j   = Service::find( $ref );
		if ( ! $j ) {
			return self::error( 'Pulizia non trovata.', 404 );
		}
		switch ( $do ) {
			case 'remove':
				return Service::remove_extra( $ref ) ? self::ok( array( 'message' => 'Tolta.' ) ) : self::error( 'Si possono togliere solo le pulizie aggiunte a mano.', 409 );
			case 'note':
				Service::put( $ref, $j['day'], array( 'note' => $note ) );
				return self::ok( array( 'message' => 'Nota salvata.' ) );
			case 'skip':
				Service::put( $ref, $j['day'], array( 'status' => 'skipped' === $j['row']['status'] ? '' : 'skipped' ) );
				return self::ok( array( 'message' => 'skipped' === $j['row']['status'] ? 'Rimessa in elenco.' : 'Segnata come non necessaria.' ) );
			case 'cost':
				$c = str_replace( ',', '.', trim( (string) $req->get_param( 'cost' ) ) );
				if ( '' !== $c && ( ! is_numeric( $c ) || (float) $c < 0 || (float) $c > 1000 ) ) {
					return self::error( 'Importo non valido.' );
				}
				Service::put( $ref, $j['day'], array( 'cost' => '' === $c ? null : round( (float) $c, 2 ) ) );
				return self::ok( array( 'message' => 'Costo salvato.' ) );
			case 'score':
				$s = (int) $req->get_param( 'score' );
				Service::put( $ref, $j['day'], array( 'score' => max( 0, min( 5, $s ) ), 'score_note' => $note ) );
				return self::ok( array( 'message' => 'Voto salvato.' ) );
		}
		return self::error( 'Azione sconosciuta.', 400 );
	}

	/** Tariffe e fatture. @return \WP_REST_Response|\WP_Error */
	public static function money( \WP_REST_Request $req ) {
		try {
			if ( null !== $req->get_param( 'rates' ) ) {
				Service::save_rates( $req->get_param( 'rates' ) );
			} else {
				Service::save_invoice( (string) $req->get_param( 'month' ), (string) $req->get_param( 'amount' ), (bool) $req->get_param( 'paid' ) );
			}
		} catch ( \InvalidArgumentException $e ) {
			return self::error( $e->getMessage() );
		}
		return self::ok( array( 'message' => 'Salvato.' ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function text( \WP_REST_Request $req ) {
		$m = (string) $req->get_param( 'month' );
		return preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $m ) ? self::ok( array( 'text' => Service::text( $m ) ) ) : self::error( 'Mese non valido.' );
	}
}
