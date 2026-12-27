<?php
namespace CVM\Stats;

use CVM\Admin\StatsPage;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Quello che Booking dice di una prenotazione: tariffa scelta, sconto Genius, profilo dell'ospite.
 * Tariffa e sconto restano. Il profilo no: Booking lo mostra per pochi giorni dopo la partenza, e qui si toglie lo stesso giorno.
 */
final class Portal {

	private const MONTHS = array( 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre' );

	public static function init(): void {
		add_action( 'cvm_daily', array( self::class, 'forget' ) );
		add_action( 'admin_post_cvm_booking_page', array( self::class, 'save_page' ) );
	}

	private static function amount( string $s ): ?float {
		$s = preg_replace( '/[^\d.,]/', '', $s );
		$s = str_contains( $s, ',' ) ? str_replace( ',', '.', str_replace( '.', '', $s ) ) : $s;
		return is_numeric( $s ) && (float) $s > 0 && (float) $s < 100000 ? round( (float) $s, 2 ) : null;
	}

	/** Rimborsabile: 1 sì, 0 no, null non si capisce. */
	public static function refundable( string $t ): ?int {
		if ( preg_match( '/non[\s_-]*(rimborsabil|refundable)/iu', $t ) ) {
			return 0;
		}
		return preg_match( '/flessibil|flexible|rimborsabil|refundable/iu', $t ) ? 1 : null;
	}

	/** @return array{genius:?int,pct:?int} */
	private static function discount( string $t ): array {
		if ( preg_match( '/genius\D{0,40}?(\d{1,2})\s*%/iu', $t, $m ) ) {
			return array( 'genius' => 1, 'pct' => (int) $m[1] );
		}
		return array( 'genius' => preg_match( '/genius/i', $t ) ? 1 : null, 'pct' => null );
	}

	/** Che cosa dice Beds24 della tariffa. @return array{genius:?int,pct:?int,refundable:?int,rate:string} */
	public static function from_beds24( string $raw ): array {
		$r = (array) json_decode( $raw, true );
		$i = array_filter( (array) ( $r['infoItems'] ?? array() ), static fn( $x ) => is_array( $x ) && str_starts_with( strtoupper( (string) ( $x['code'] ?? '' ) ), 'BOOKINGCOM' ) );
		$d = is_scalar( $r['rateDescription'] ?? null ) ? (string) $r['rateDescription'] : '';
		$t = $d . "\n" . ( is_scalar( $r['apiMessage'] ?? null ) ? (string) $r['apiMessage'] : '' ) . "\n" . implode( "\n", array_map( static fn( $x ) => (string) ( $x['text'] ?? '' ), $i ) );
		$g = self::discount( $t );
		if ( null === $g['genius'] && $i ) {
			$g['genius'] = 0; // Le informazioni del portale ci sono e Genius non compare.
		}
		return $g + array( 'refundable' => self::refundable( $t ), 'rate' => preg_match( '/\((\d{5,})\)/', $d, $m ) ? $m[1] : '' );
	}

	/**
	 * Righe copiate dal portale: numero; Genius (sì, no o lo sconto, 16%); commissione; rimborsabile o non rimborsabile.
	 *
	 * @return array{ok:int,unknown:string[]}
	 */
	public static function rows( string $text ): array {
		$o = array( 'ok' => 0, 'unknown' => array() );
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) {
			$p = array_map( 'trim', explode( ';', $line ) );
			if ( ! preg_match( '/^[A-Za-z0-9-]{6,40}$/', $p[0] ) ) {
				continue;
			}
			$g   = mb_strtolower( $p[1] ?? '' );
			$pct = preg_match( '/^(\d{1,2})\s*%?$/', $g, $m ) && (int) $m[1] > 0 ? (int) $m[1] : null;
			$yes = $pct || in_array( $g, array( 'sì', 'si', 's' ), true ) ? 1 : ( in_array( $g, array( 'no', 'n' ), true ) ? 0 : null );
			if ( self::store( $p[0], array( 'genius' => $yes, 'genius_pct' => $pct, 'portal_commission' => self::amount( $p[2] ?? '' ), 'refundable' => self::refundable( $p[3] ?? '' ) ) ) ) {
				++$o['ok'];
			} else {
				$o['unknown'][] = $p[0];
			}
		}
		return $o;
	}

	/** Sulle due copie della prenotazione, Smoobu e Beds24. @param array<string,mixed> $f */
	private static function store( string $ref, array $f ): bool {
		global $wpdb;
		$uids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT uid FROM ' . Bookings::table() . ' WHERE channel_ref = %s', $ref ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $uids as $u ) {
			Money::put( (string) $u, $f );
		}
		return (bool) $uids;
	}

	/**
	 * La pagina di una prenotazione copiata da Booking, tutta o solo il riquadro "Info su…".
	 *
	 * @return array{fields:array<string,mixed>,ref:string}
	 */
	public static function read_page( string $text, string $departure ): array {
		$t   = str_replace( array( "\xC2\xA0", '’' ), array( ' ', "'" ), $text );
		$f   = array();
		$ref = preg_match( '/Numero prenotazione\s+(\d{8,12})/u', $t, $m ) ? $m[1] : '';
		// Solo le righe del portale: quello che l'ospite scrive nei messaggi non conta.
		$own = explode( "Conversazione con l'ospite", $t )[0];
		if ( preg_match( '/Prezzo a notte(.+?)Subtotale/su', $own, $m ) ) {
			$g    = self::discount( $m[1] );
			$f    = array( 'refundable' => self::refundable( $m[1] ), 'genius' => (int) $g['genius'], 'genius_pct' => $g['pct'] );
		}
		if ( preg_match( '/Commissione e costi:?\s*€\s*([\d.,]+)/u', $own, $m ) ) {
			$f['portal_commission'] = self::amount( $m[1] );
		}
		$p   = array();
		$box = strstr( $t, 'Info da Booking.com' );
		if ( $box && preg_match_all( "/^[\s*•-]*(L'ospite (?:ha|non|è)[^\n]{5,140})$/mu", substr( $box, 0, 4000 ), $m ) ) {
			$p = array_slice( array_values( array_unique( array_map( 'trim', $m[1] ) ) ), 0, 8 );
		}
		if ( $p ) {
			$until = Util::add_days( $departure, 10 );
			if ( preg_match( '/scadrà il (\d{1,2}) (\p{L}+) (\d{4})/u', $box, $m ) && false !== array_search( mb_strtolower( $m[2] ), self::MONTHS, true ) ) {
				$until = min( Util::add_days( $departure, 30 ), sprintf( '%04d-%02d-%02d', $m[3], 1 + array_search( mb_strtolower( $m[2] ), self::MONTHS, true ), $m[1] ) );
			}
			$f += array( 'profile' => (string) wp_json_encode( $p ), 'profile_until' => $until );
		}
		return array( 'fields' => array_filter( $f, static fn( $v ) => null !== $v ), 'ref' => $ref );
	}

	/** @return string quello che è successo: ok, altra, vuota, tardi */
	public static function paste( array $b, string $text ): string {
		$r = self::read_page( $text, (string) $b['departure'] );
		if ( '' !== $r['ref'] && $r['ref'] !== (string) $b['channel_ref'] ) {
			return 'altra';
		}
		$f = $r['fields'];
		$late = isset( $f['profile_until'] ) && $f['profile_until'] < Util::today();
		if ( $late ) {
			unset( $f['profile'], $f['profile_until'] );
		}
		if ( ! $f ) {
			return $late ? 'tardi' : 'vuota';
		}
		self::store( (string) $b['channel_ref'], $f );
		Report::reset();
		return 'ok';
	}

	public static function save_page(): void {
		check_admin_referer( 'cvm_booking_page' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		$id = absint( $_POST['booking_id'] ?? 0 );
		$b  = Bookings::find( $id );
		$r  = $b && 'booking' === $b['channel'] && '' !== (string) $b['channel_ref'] ? self::paste( $b, sanitize_textarea_field( wp_unslash( $_POST['pagina'] ?? '' ) ) ) : 'vuota';
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-bookings&booking=' . $id . '&profilo=' . $r . '#cvm-chi' ) );
		exit;
	}

	/** Ogni giorno: via i profili scaduti. Tocca solo quelle due colonne. */
	public static function forget(): void {
		global $wpdb;
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Money::table() . ' SET profile = NULL, profile_until = NULL WHERE profile_until IS NOT NULL AND profile_until < %s', Util::today() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $n ) {
			Log::info( 'admin', 'Profili di Booking scaduti e tolti', array( 'righe' => $n ) );
		}
	}
}
