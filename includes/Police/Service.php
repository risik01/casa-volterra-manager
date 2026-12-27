<?php
namespace CVM\Police;

use CVM\Checkin\Service as Checkin;
use CVM\Checkin\Store;
use CVM\Direct\Mailer;
use CVM\GoLive;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Dalla prenotazione alla schedina trasmessa. Mai due invii della stessa prenotazione. */
final class Service {

	public const LABELS = array( '' => 'Da inviare', 'error' => 'Da correggere', 'sending' => 'Invio in corso', 'sent' => 'Inviata', 'partial' => 'Inviata in parte', 'uncertain' => 'Esito incerto', 'manual' => 'Inviata dal portale' );

	/** @param array<string,mixed> $b */
	public static function is_test( array $b ): bool {
		return str_starts_with( (string) $b['uid'], 'test:' );
	}

	/** @param array<string,mixed> $row */
	public static function status( array $row ): string {
		$s = (string) ( $row['police_status'] ?? '' );
		return 'sending' === $s && (string) $row['police_at'] < Util::ts_to_mysql( time() - 10 * MINUTE_IN_SECONDS ) ? 'uncertain' : $s;
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $row @return array{lines:string[],problems:array<int,array<string,mixed>>} */
	public static function build( array $b, array $row ): array {
		return Record::build( $b, Store::guests( $row ), (array) json_decode( \CVM\Crypto::decrypt( (string) ( $row['police_fix'] ?? '' ) ), true ) );
	}

	/** Perché non si può inviare adesso, '' se si può. @param array<string,mixed> $b @param array<string,mixed> $s */
	public static function blocker( array $b, array $s ): string {
		$st = self::status( $s['row'] );
		if ( self::is_test( $b ) ) {
			return 'È una prova: non si invia alla Polizia.';
		}
		if ( ! GoLive::live() ) {
			return GoLive::WHY;
		}
		if ( ! in_array( $st, array( '', 'error' ), true ) ) {
			return 'Stato: ' . self::LABELS[ $st ] . '.';
		}
		if ( ! Client::configured() ) {
			return 'Mancano le credenziali di Alloggiati Web.';
		}
		if ( '' === Tables::updated() ) {
			return 'Scarica prima le tabelle ufficiali.';
		}
		if ( ! $s['submitted'] ) {
			return 'L\'ospite non ha ancora inserito i dati.';
		}
		if ( Settings::get( 'checkin.require_id', true ) && ! $s['identified'] ) {
			return 'Prima accetta i documenti dell\'ospite.';
		}
		if ( $b['arrival'] > Util::today() ) {
			return 'Si invia dal giorno di arrivo.';
		}
		if ( $b['arrival'] < Util::add_days( Util::today(), -1 ) ) {
			return 'Il portale accetta solo arrivi di oggi o di ieri: contatta la Questura.';
		}
		return '';
	}

	/** Controlla e invia. @param array<string,mixed> $b @return array{ok:bool,message:string} */
	public static function send( array $b ): array {
		global $wpdb;
		$id  = (int) $b['id'];
		$s   = Checkin::state( $b );
		$why = self::blocker( $b, $s );
		if ( '' !== $why ) {
			return array( 'ok' => false, 'message' => $why );
		}
		$old = (string) $s['row']['police_status'];
		$now = Util::now_mysql();
		$won = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Store::table() . " SET police_status = 'sending', police_at = %s WHERE booking_id = %d AND police_status = %s", $now, $id, $old ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== (int) $won ) {
			return array( 'ok' => false, 'message' => 'Un altro invio è già in corso.' );
		}
		$end = static function ( string $st, string $note ) use ( $id, $b ): array {
			Store::put( $id, array( 'police_status' => $st, 'police_at' => Util::now_mysql(), 'police_note' => $note ) );
			Log::write( 'sent' === $st ? 'info' : 'error', 'police', 'Schedine: ' . self::LABELS[ $st ], array( 'booking_id' => $id, 'esito' => $note ) );
			if ( 'sent' !== $st ) {
				Mailer::notice( 'Alloggiati Web: ' . self::LABELS[ $st ], array( $note, '', 'Apri: ' . admin_url( 'admin.php?page=cvm-checkin' ) ) );
			} else {
				do_action( 'cvm_office', 'schedina alla Polizia', $b, true, $note );
			}
			return array( 'ok' => 'sent' === $st, 'message' => $note );
		};
		$x = self::build( $b, $s['row'] );
		if ( $x['problems'] ) {
			return $end( 'error', 'Alcuni dati non corrispondono alle tabelle ufficiali: correggili qui.' );
		}
		$say = static function ( array $res ): string {
			$m = array();
			foreach ( $res as $i => $e ) {
				if ( '' !== $e ) {
					$m[] = 'Persona ' . ( $i + 1 ) . ': ' . $e;
				}
			}
			return implode( ' · ', $m );
		};
		$c = new Client();
		try {
			$bad = $say( $c->lines( 'Test', $x['lines'] ) );
		} catch ( \Throwable $e ) {
			return $end( 'error', $e->getMessage() . ' Nulla è stato inviato.' );
		}
		if ( '' !== $bad ) {
			return $end( 'error', $bad );
		}
		try {
			$bad = $say( $c->lines( 'Send', $x['lines'] ) );
		} catch ( \Throwable $e ) {
			return $end( 'uncertain', $e->getMessage() . ' Controlla sul portale se la schedina c\'è, poi scegli qui come segnarla.' );
		}
		return '' === $bad ? $end( 'sent', count( $x['lines'] ) . ' persone trasmesse.' ) : $end( 'partial', $bad . ' · Completa sul portale le persone mancanti.' );
	}

	/** Prenotazioni che contano: arrivi da ieri a un mese, più gli invii recenti. @return array<int,array<string,mixed>> */
	public static function arrivals( int $back = 1, int $ahead = 1 ): array {
		return array_filter( Bookings::dedupe( Bookings::in_range( Util::add_days( Util::today(), -$back ), Util::add_days( Util::today(), $ahead ) ) ), static fn( $b ) => 'confirmed' === $b['status'] && $b['arrival'] >= Util::add_days( Util::today(), -$back ) );
	}

	public static function tick(): void {
		$after = (string) Settings::get( 'property.checkin_time', '15:00' );
		foreach ( GoLive::live() ? self::arrivals( 1, 1 ) : array() as $b ) {
			if ( $b['arrival'] > Util::today() || self::is_test( $b ) ) {
				continue;
			}
			$s  = Checkin::state( $b );
			$st = self::status( $s['row'] );
			if ( ! in_array( $st, array( '', 'error' ), true ) ) {
				continue;
			}
			$late = $b['arrival'] < Util::today() || wp_date( 'H:i' ) >= $after;
			if ( 'auto' === Settings::get( 'police.mode', 'manual' ) && $late && ( '' === $st || (string) $s['row']['police_at'] < Util::ts_to_mysql( time() - 3 * HOUR_IN_SECONDS ) ) && '' === self::blocker( $b, $s ) && self::send( $b )['ok'] ) {
				continue;
			}
			$key = 'cvm_police_warn_' . (int) $b['id'];
			// Check-in fatto con un altro servizio (per esempio MyVikey): la schedina è partita da lì, niente falsi allarmi.
			$other = ! $s['submitted'] && ( 'smoobu' === $b['source'] || \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) );
			if ( Client::configured() && ! $other && ( $b['arrival'] < Util::today() || wp_date( 'H:i' ) >= '20:00' ) && ! get_transient( $key ) ) {
				set_transient( $key, 1, 12 * HOUR_IN_SECONDS );
				Mailer::notice( 'Schedina da inviare alla Polizia', array( 'Un arrivo del ' . Util::format_date_it( (string) $b['arrival'] ) . ' non è ancora stato trasmesso ad Alloggiati Web. Il termine è di 24 ore dall\'arrivo.', '', admin_url( 'admin.php?page=cvm-checkin' ) ) );
			}
		}
		Receipts::auto();
	}

	public static function tables_monthly(): void {
		if ( Client::configured() && Tables::updated() < Util::ts_to_mysql( time() - 30 * DAY_IN_SECONDS ) ) {
			try {
				Tables::refresh( new Client() );
			} catch ( \Throwable $e ) {
				Log::warning( 'police', 'Tabelle ufficiali non aggiornate: ' . $e->getMessage() );
			}
		}
	}
}
