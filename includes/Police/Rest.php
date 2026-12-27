<?php
namespace CVM\Police;

use CVM\Checkin\Service as Checkin;
use CVM\Checkin\Store;
use CVM\Crypto;
use CVM\Installer;
use CVM\Log;
use CVM\Motourist\Service as Motourist;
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
				case 'motourist-keys':
					$n = 0;
					foreach ( array( 'motourist_channel' => 'channel', 'motourist_structure' => 'structure' ) as $k => $p ) {
						$v = $req->get_param( $p );
						if ( is_string( $v ) && '' !== trim( $v ) ) {
							Secrets::set( $k, trim( $v ) );
							++$n;
						}
					}
					return $n ? $ok( 'Password salvate, cifrate.' ) : $err( 'Nessun valore scritto.' );
				case 'motourist-setup':
					return $ok( Motourist::setup( (string) $req->get_param( 'url' ), (string) $req->get_param( 'user' ), (string) $req->get_param( 'pass' ), (string) $req->get_param( 'id' ), (string) $req->get_param( 'key' ) ) );
				case 'motourist-link':
					return $ok( Motourist::link() );
				case 'month-empty':
				case 'month-undo':
					return $ok( Motourist::empty_month( (string) $req->get_param( 'month' ), 'month-undo' === $do ) );
				case 'motourist-connect':
					return $ok( Motourist::connect() );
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
		$ss  = Motourist::status( $b, $row );
		if ( 'stat-remove' === $do ) {
			$r = Motourist::remove( $b );
			return $r['ok'] ? $ok( $r['message'] ) : $err( $r['message'] );
		}
		if ( 'stat-manual' === $do && in_array( $ss, array( '', 'error', 'uncertain' ), true ) ) {
			Store::put( $id, array( 'stat_status' => 'manual', 'stat_at' => Util::now_mysql(), 'stat_note' => 'Segnata a mano come inviata.' ) );
			return $ok( 'Segnata come inviata al Comune.' );
		}
		if ( 'stat-retry' === $do && in_array( $ss, array( 'uncertain', 'manual' ), true ) ) {
			Store::put( $id, array( 'stat_status' => '', 'stat_note' => '' ) );
			return $ok( 'Pronta per un nuovo invio al Comune.' );
		}
		$st  = Service::status( $row );
		if ( 'send' === $do ) {
			// Un clic, due uffici. Ognuno va per conto suo: se uno rifiuta, l'altro parte lo stesso.
			$out = array();
			$bad = false;
			$s   = Checkin::state( $b );
			foreach ( array( 'Polizia' => array( Service::blocker( $b, $s ), array( Service::class, 'send' ) ), 'Comune' => array( Motourist::blocker( $b, $s ), array( Motourist::class, 'send' ) ) ) as $who => [ $why, $send ] ) {
				if ( '' === $why ) {
					$r     = $send( $b );
					$out[] = $who . ': ' . $r['message'];
					$bad   = $bad || ! $r['ok'];
				}
			}
			$msg = $out ? implode( ' — ', $out ) : Service::blocker( $b, $s );
			return $bad || ! $out ? $err( $msg ) : $ok( $msg );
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
		if ( 'fix' === $do && ( in_array( $st, array( '', 'error' ), true ) || in_array( $ss, array( '', 'error', 'stale' ), true ) ) ) {
			$fix = (array) json_decode( Crypto::decrypt( (string) ( $row['police_fix'] ?? '' ) ), true );
			$g   = Store::guests( $row );
			foreach ( (array) $req->get_param( 'fix' ) as $k => $v ) {
				if ( ! is_string( $v ) || '' === trim( $v ) || ! preg_match( '/^(\d)\.(last|first|birth_town|doc_town|birth_country|citizenship|doc_country|residence_country|residence_town)$/', (string) $k, $m ) || ! isset( $g[ (int) $m[1] ] ) ) {
					continue;
				}
				if ( str_contains( $m[2], 'country' ) || 'citizenship' === $m[2] ) {
					if ( '' === (string) ( $g[ (int) $m[1] ][ $m[2] ] ?? '' ) ) {
						$fix[ $k ] = sanitize_text_field( $v ); // Dato mancante: vale solo per questa persona.
					} elseif ( Tables::valid( $v, true ) ) {
						Tables::remember( (string) $g[ (int) $m[1] ][ $m[2] ], $v ); // Lo stesso Stato non si chiede due volte.
					}
				} else {
					$fix[ $k ] = mb_substr( sanitize_text_field( $v ), 0, 50 );
				}
			}
			Store::put( $id, array( 'police_fix' => Crypto::encrypt( (string) wp_json_encode( $fix ) ) ) + ( 'error' === $st ? array( 'police_status' => '', 'police_note' => '' ) : array() ) + ( 'error' === $ss ? array( 'stat_status' => '', 'stat_note' => '' ) : array() ) );
			return $ok( 'Correzioni salvate.' );
		}
		return $err( 'Azione non disponibile in questo stato.', 409 );
	}
}
