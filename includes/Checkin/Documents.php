<?php
namespace CVM\Checkin;

use CVM\Crypto;
use CVM\Direct\Stripe;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Terzo passo: il documento dell'ospite principale.
 * "photo": fronte e retro salvati qui, cifrati, guardati da te. "stripe": Stripe Identity controlla che sia autentico e fisicamente presente.
 * Le immagini si cancellano a registrazione conclusa: il Garante vieta di conservare copie dei documenti.
 */
final class Documents {

	private const MAX = 3500000;

	public static function table(): string {
		return Installer::table( 'docs' );
	}

	public static function mode(): string {
		$m = (string) Settings::get( 'checkin.doc_mode', 'photo' );
		return 'stripe' === $m && ! Stripe::is_configured() ? 'photo' : $m;
	}

	/** @param array<string,mixed> $row @return array{status:string,mode:string,sid:string,smode:string,flags:string[],error:string} status: '' | check | done | redo */
	public static function info( array $row ): array {
		$d = json_decode( (string) ( $row['docs'] ?? '' ), true );
		return ( is_array( $d ) ? $d : array() ) + array( 'status' => '', 'mode' => self::mode(), 'sid' => '', 'smode' => '', 'flags' => array(), 'error' => '' );
	}

	/** @param array<string,mixed> $row */
	public static function ok( array $row ): bool {
		return 'off' === self::mode() || 'done' === self::info( $row )['status'];
	}

	/** @param array<string,mixed> $d */
	public static function put( int $id, array $d ): void {
		Store::put( $id, array( 'docs' => (string) wp_json_encode( $d ) ) );
	}

	/** Il passaporto ha una sola pagina utile. @param array<string,mixed> $row @return string[] */
	public static function sides( array $row ): array {
		return 'passport' === ( Store::guests( $row )[0]['doc'] ?? '' ) ? array( 'front' ) : array( 'front', 'back' );
	}

	/** Controlla, raddrizza le dimensioni e toglie i metadati. @return array{0:string,1:string[]} JPEG e avvisi per chi guarda. */
	private static function clean( $in ): array {
		if ( ! is_string( $in ) || strlen( $in ) > self::MAX || ! preg_match( '#^data:image/jpeg;base64,#', $in ) ) {
			throw new \InvalidArgumentException( 'photo' );
		}
		$raw  = (string) base64_decode( substr( $in, 23 ), true );
		$size = '' === $raw ? false : getimagesizefromstring( $raw );
		if ( ! $size || IMAGETYPE_JPEG !== $size[2] || $size[0] * $size[1] > 16000000 ) {
			throw new \InvalidArgumentException( 'photo' );
		}
		if ( max( $size[0], $size[1] ) < 900 || min( $size[0], $size[1] ) < 500 ) {
			throw new \InvalidArgumentException( 'small' );
		}
		$img = imagecreatefromstring( $raw );
		if ( ! $img ) {
			throw new \InvalidArgumentException( 'photo' );
		}
		if ( max( $size[0], $size[1] ) > 2000 ) {
			$k   = 2000 / max( $size[0], $size[1] );
			$img = imagescale( $img, (int) round( $size[0] * $k ), (int) round( $size[1] * $k ) );
		}
		$t   = imagescale( $img, 64, 64 );
		$sat = 0;
		for ( $x = 0; $x < 64; $x++ ) {
			for ( $y = 0; $y < 64; $y++ ) {
				$c    = imagecolorat( $t, $x, $y );
				$p    = array( ( $c >> 16 ) & 255, ( $c >> 8 ) & 255, $c & 255 );
				$sat += max( $p ) > 20 ? ( max( $p ) - min( $p ) ) / max( $p ) : 0;
			}
		}
		ob_start();
		imagejpeg( $img, null, 86 );
		return array( (string) ob_get_clean(), $sat / 4096 < 0.05 ? array( 'grey' ) : array() );
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $row @param array<string,mixed> $in */
	public static function upload( array $b, array $row, array $in ): void {
		global $wpdb;
		$flags = array();
		$imgs  = array();
		foreach ( self::sides( $row ) as $s ) {
			try {
				[ $imgs[ $s ], $f ] = self::clean( $in[ $s ] ?? null );
			} catch ( \InvalidArgumentException $e ) {
				throw new \InvalidArgumentException( $s . '.' . $e->getMessage() );
			}
			$flags = array_merge( $flags, $f );
		}
		if ( 2 === count( $imgs ) && hash( 'sha256', $imgs['front'] ) === hash( 'sha256', $imgs['back'] ) ) {
			throw new \InvalidArgumentException( 'back.same' );
		}
		foreach ( $imgs as $s => $jpg ) {
			if ( false === $wpdb->replace( self::table(), array( 'booking_id' => (int) $b['id'], 'side' => $s, 'img' => Crypto::encrypt( $jpg ), 'created_at' => Util::now_mysql() ) ) ) {
				throw new \RuntimeException( 'Foto del documento non salvata nel database.' );
			}
		}
		self::put( (int) $b['id'], array( 'status' => 'done', 'mode' => 'photo', 'flags' => array_values( array_unique( $flags ) ) ) );
		Log::info( 'checkin', 'Foto del documento ricevute', array( 'booking_id' => (int) $b['id'] ) );
		Service::advance( $b );
	}

	public static function image( int $booking_id, string $side ): string {
		global $wpdb;
		return Crypto::decrypt( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT img FROM ' . self::table() . ' WHERE booking_id = %d AND side = %s', $booking_id, $side ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return string[] */
	public static function stored( int $booking_id ): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT side FROM ' . self::table() . ' WHERE booking_id = %d ORDER BY side DESC', $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function drop( int $booking_id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'booking_id' => $booking_id ) );
	}

	/* ---------- Stripe Identity ---------- */

	/** Pagina di Stripe dove l'ospite inquadra il documento. @param array<string,mixed> $b @param array<string,mixed> $row */
	public static function start( array $b, array $row, string $lang ): string {
		$i = self::info( $row );
		if ( '' !== $i['sid'] && $i['smode'] === Stripe::mode() ) {
			$s = Stripe::make( $i['smode'] )->request( 'GET', '/identity/verification_sessions/' . rawurlencode( $i['sid'] ) );
			if ( 'requires_input' === ( $s['status'] ?? '' ) && ! empty( $s['url'] ) ) {
				return (string) $s['url'];
			}
		}
		$type = array( 'passport' => 'passport', 'id' => 'id_card', 'licence' => 'driving_license' )[ Store::guests( $row )[0]['doc'] ?? '' ] ?? 'passport';
		$s    = Stripe::make()->request(
			'POST',
			'/identity/verification_sessions',
			array(
				'type'       => 'document',
				'options'    => array( 'document' => array( 'allowed_types' => array( $type ), 'require_live_capture' => true ) ),
				'metadata'   => array( 'cvm_booking' => (int) $b['id'] ),
				'return_url' => add_query_arg( 'l', $lang, Service::url( $b ) ),
			)
		);
		if ( empty( $s['url'] ) ) {
			throw new \RuntimeException( 'Stripe Identity non ha restituito la pagina di verifica.' );
		}
		self::put( (int) $b['id'], array( 'status' => 'check', 'mode' => 'stripe', 'sid' => (string) $s['id'], 'smode' => Stripe::mode() ) );
		return (string) $s['url'];
	}

	/** Legge l'esito da Stripe. @param array<string,mixed> $row */
	public static function refresh( array $row ): void {
		$i = self::info( $row );
		if ( 'check' !== $i['status'] || '' === $i['sid'] ) {
			return;
		}
		$s  = Stripe::make( $i['smode'] )->request( 'GET', '/identity/verification_sessions/' . rawurlencode( $i['sid'] ), array( 'expand' => array( 'verified_outputs' ) ) );
		$st = (string) ( $s['status'] ?? '' );
		if ( 'verified' === $st ) {
			$g    = Store::guests( $row )[0] ?? array();
			$n    = static fn( $x ): string => trim( (string) preg_replace( '/[^A-Z]+/', ' ', strtoupper( remove_accents( (string) $x ) ) ) );
			$o    = (array) ( $s['verified_outputs'] ?? array() );
			$same = array_intersect( explode( ' ', $n( $g['last'] ?? '' ) ), explode( ' ', $n( $o['last_name'] ?? '' ) ) ) && array_intersect( explode( ' ', $n( $g['first'] ?? '' ) ), explode( ' ', $n( $o['first_name'] ?? '' ) ) );
			self::put( (int) $row['booking_id'], array( 'status' => 'done', 'flags' => $same ? array() : array( 'name' ), 'error' => '' ) + $i );
			Log::info( 'checkin', 'Documento verificato da Stripe', array( 'booking_id' => (int) $row['booking_id'], 'nome_uguale' => (bool) $same ) );
			$b = Bookings::find( (int) $row['booking_id'] );
			if ( $b ) {
				Service::advance( $b );
			}
		} elseif ( 'canceled' === $st ) {
			self::put( (int) $row['booking_id'], array( 'status' => '', 'mode' => 'stripe' ) );
		} else {
			$err = 'requires_input' === $st ? (string) ( $s['last_error']['code'] ?? '' ) : ( 'processing' === $st ? 'processing' : '' );
			if ( $err !== $i['error'] ) {
				self::put( (int) $row['booking_id'], array( 'error' => $err ) + $i );
			}
		}
	}

	public static function tick(): void {
		foreach ( Store::where( "docs LIKE '%\"status\":\"check\"%' AND updated_at > %s ORDER BY updated_at DESC LIMIT 5", array( Util::ts_to_mysql( time() - 2 * DAY_IN_SECONDS ) ) ) as $row ) {
			try {
				self::refresh( $row );
			} catch ( \Throwable $e ) {
				Log::warning( 'checkin', 'Verifica del documento non letta: ' . $e->getMessage() );
			}
		}
	}

	/** Via le immagini appena c'è la ricevuta della Polizia, o al più tardi 7 giorni dopo la partenza. */
	public static function cleanup(): int {
		global $wpdb;
		$n    = 0;
		$have = \CVM\Police\Receipts::all();
		$ids  = array_map( 'intval', (array) $wpdb->get_col( 'SELECT DISTINCT booking_id FROM ' . self::table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( Store::where( "docs LIKE '%\"sid\":\"vs_%' AND docs NOT LIKE '%\"gone\"%'" ) as $r ) {
			$ids[] = (int) $r['booking_id'];
		}
		foreach ( array_unique( $ids ) as $id ) {
			$b   = Bookings::find( $id );
			$row = Store::get( $id );
			$rec = 'sent' === (string) $row['police_status'] && isset( $have[ substr( (string) $row['police_at'], 0, 10 ) ] );
			if ( $b && ! $rec && Util::add_days( (string) $b['departure'], 7 ) >= Util::today() ) {
				continue;
			}
			$i = self::info( $row );
			if ( '' !== $i['sid'] && empty( $i['gone'] ) ) {
				try {
					Stripe::make( $i['smode'] )->request( 'POST', '/identity/verification_sessions/' . rawurlencode( $i['sid'] ) . '/redact' );
				} catch ( \Throwable $e ) {
					Log::warning( 'checkin', 'Stripe non ha cancellato il documento: ' . $e->getMessage(), array( 'booking_id' => $id ) );
					continue;
				}
			}
			self::drop( $id );
			self::put( $id, array( 'gone' => true ) + $i );
			++$n;
		}
		if ( $n ) {
			Log::info( 'checkin', 'Foto dei documenti cancellate a registrazione conclusa', array( 'prenotazioni' => $n ) );
		}
		return $n;
	}
}
