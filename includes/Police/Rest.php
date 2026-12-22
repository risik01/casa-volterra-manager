<?php
namespace CVM\Police;

use CVM\Checkin\Service as Checkin;
use CVM\Checkin\Store;
use CVM\Crypto;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Secrets;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		register_rest_route( 'cvm/v1', '/admin/police', array( 'methods' => 'POST', 'callback' => array( self::class, 'handle' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function handle( \WP_REST_Request $req ) {
		$err = static fn( string $m, int $s = 422 ): \WP_Error => new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
		$ok  = static fn( string $m, array $x = array() ): \WP_REST_Response => new \WP_REST_Response( array( 'ok' => true, 'message' => $m ) + $x );
		if ( ! Vault::open() ) {
			return $err( 'Archivio chiuso: inserisci il codice dell\'authenticator.', 403 );
		}
		$do = (string) $req->get_param( 'do' );
		try {
			switch ( $do ) {
				case 'keys':
					$n = 0;
					foreach ( array( 'police_password' => 'password', 'police_wskey' => 'wskey' ) as $k => $p ) {
						$v = $req->get_param( $p );
						if ( is_string( $v ) && '' !== trim( $v ) ) {
							Secrets::set( $k, trim( $v ) );
							++$n;
						}
					}
					Log::info( 'police', 'Credenziali di Alloggiati Web aggiornate' );
					return $n ? $ok( 'Credenziali salvate, cifrate.' ) : $err( 'Nessun valore scritto.' );
				case 'connect':
					$c = new Client();
					$c->ping();
					return $ok( sprintf( 'Collegato ad Alloggiati Web. Tabelle ufficiali scaricate: %d luoghi.', Tables::refresh( $c ) ) );
				case 'receipts':
					// A blocchi di 6 giorni, per non superare il tempo massimo del server.
					$from = max( 1, min( 30, (int) $req->get_param( 'from' ) ) );
					$days = array();
					for ( $i = $from; $i < $from + 6 && $i <= 30; $i++ ) {
						$days[] = Util::add_days( Util::today(), -$i );
					}
					return $ok( '', array( 'saved' => Receipts::fetch( $days ), 'next' => $from + 6 <= 30 ? $from + 6 : 0 ) );
			}
		} catch ( \Throwable $e ) {
			Log::warning( 'police', $e->getMessage() );
			return $err( $e->getMessage(), 502 );
		}
		$b = Bookings::find( (int) $req->get_param( 'booking' ) );
		if ( ! $b || 'confirmed' !== $b['status'] ) {
			return $err( 'Prenotazione non trovata.', 404 );
		}
		$id  = (int) $b['id'];
		$row = Store::get( $id );
		$st  = Service::status( $row );
		if ( 'send' === $do ) {
			$r = Service::send( $b );
			return $r['ok'] ? $ok( $r['message'] ) : $err( $r['message'] );
		}
		if ( 'manual' === $do && in_array( $st, array( '', 'error', 'uncertain', 'partial' ), true ) ) {
			Store::put( $id, array( 'police_status' => 'manual', 'police_at' => Util::now_mysql(), 'police_note' => 'Segnata a mano come inviata.' ) );
			Log::info( 'police', 'Schedina segnata come inviata dal portale', array( 'booking_id' => $id ) );
			return $ok( 'Segnata come inviata.' );
		}
		if ( 'retry' === $do && in_array( $st, array( 'uncertain', 'manual' ), true ) ) {
			Store::put( $id, array( 'police_status' => '', 'police_note' => '' ) );
			return $ok( 'Pronta per un nuovo invio.' );
		}
		if ( 'fix' === $do && in_array( $st, array( '', 'error' ), true ) ) {
			$fix = (array) json_decode( Crypto::decrypt( (string) ( $row['police_fix'] ?? '' ) ), true );
			$g   = Store::guests( $row );
			foreach ( (array) $req->get_param( 'fix' ) as $k => $v ) {
				if ( ! is_string( $v ) || '' === trim( $v ) || ! preg_match( '/^(\d)\.(last|first|birth_town|doc_town|birth_country|citizenship|doc_country)$/', (string) $k, $m ) || ! isset( $g[ (int) $m[1] ] ) ) {
					continue;
				}
				if ( str_contains( $m[2], 'country' ) || 'citizenship' === $m[2] ) {
					if ( Tables::valid( $v, true ) ) {
						Tables::remember( (string) $g[ (int) $m[1] ][ $m[2] ], $v ); // Lo stesso Stato non si chiede due volte.
					}
				} else {
					$fix[ $k ] = mb_substr( sanitize_text_field( $v ), 0, 50 );
				}
			}
			Store::put( $id, array( 'police_fix' => Crypto::encrypt( (string) wp_json_encode( $fix ) ), 'police_status' => '', 'police_note' => '' ) );
			return $ok( 'Correzioni salvate.' );
		}
		return $err( 'Azione non disponibile in questo stato.', 409 );
	}
}
