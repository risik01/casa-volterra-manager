<?php
namespace CVM\Stats;

use CVM\Channels;
use CVM\Checkin\History;
use CVM\Checkin\Store;
use CVM\Guests\Store as Guests;
use CVM\Installer;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** I conti delle prenotazioni. Tutto è assegnato al giorno di arrivo. */
final class Report {

	/** Ordine e colori fissi: un portale ha sempre lo stesso, qualunque filtro sia attivo. */
	public const CHANNELS = array( 'airbnb' => '#f47230', 'booking' => '#257de0', 'vrbo' => '#008a17', 'expedia' => '#f2a600', 'direct' => '#6a4ce2', 'other' => '#8a8f98' );

	/** @var array<string,mixed>|null */
	private static ?array $data = null;

	public static function reset(): void {
		self::$data = null;
	}

	public static function channel( string $c ): string {
		return isset( self::CHANNELS[ $c ] ) ? $c : 'other';
	}

	/**
	 * Una riga per soggiorno, senza doppioni tra Smoobu e Beds24.
	 *
	 * @return array{stays:array<int,array<string,mixed>>,cancelled:array<int,array<string,mixed>>,orphans:array<int,array<string,mixed>>}
	 */
	public static function data(): array {
		if ( null !== self::$data ) {
			return self::$data;
		}
		global $wpdb;
		$all   = (array) $wpdb->get_results( 'SELECT id, uid, source, channel, channel_ref, unit_id, status, arrival, departure, nights, adults, children, first_name, last_name, email, country, lang, total, commission, booked_at, quote, IF(channel = \'other\' OR ( source = \'beds24\' AND channel = \'booking\' ), raw, NULL) AS raw FROM ' . Bookings::table() . " WHERE is_simulated = 0 AND status IN ('confirmed','cancelled') AND channel <> 'block' AND uid NOT LIKE 'test:%' ORDER BY arrival", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$money = Money::all();
		$check = array_column( (array) $wpdb->get_results( 'SELECT booking_id, summary, tax_paid, tax_refunded FROM ' . Installer::table( 'checkins' ), ARRAY_A ), null, 'booking_id' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$old   = array();
		foreach ( History::all() as $h ) {
			if ( null !== $h['amount'] || ! isset( $old[ $h['arrival'] ] ) ) {
				$old[ $h['arrival'] ] = $h;
			}
		}
		$twins = array();
		foreach ( $all as $b ) {
			if ( 'confirmed' === $b['status'] ) {
				$twins[ $b['arrival'] . '|' . $b['departure'] ][] = $b;
			}
		}
		$stays = array();
		foreach ( Bookings::dedupe( array_merge( ...array_values( $twins ) ?: array( array() ) ) ) as $b ) {
			$stays[] = self::stay( $b, $twins[ $b['arrival'] . '|' . $b['departure'] ], $money, $check, $old );
		}
		$known = array(); // Il numero di una tariffa vale per tutte le prenotazioni che ce l'hanno.
		foreach ( $stays as $r ) {
			if ( '' !== $r['rate'] && null !== $r['refund'] ) {
				$known[ $r['rate'] ] = $r['refund'];
			}
		}
		foreach ( $stays as $i => $r ) {
			$stays[ $i ]['refund'] = $r['refund'] ?? $known[ $r['rate'] ] ?? null;
		}
		$gone = array();
		foreach ( $all as $b ) {
			$k = $b['arrival'] . '|' . $b['departure'];
			if ( 'cancelled' === $b['status'] && ! isset( $gone[ $k . '|' . mb_strtolower( $b['last_name'] ) ] ) ) {
				$same = array_filter( $twins[ $k ] ?? array(), static fn( $t ) => mb_strtolower( $t['last_name'] ) === mb_strtolower( $b['last_name'] ) );
				if ( ! $same ) { // Spostata da un collegamento all'altro non vuol dire cancellata.
					$gone[ $k . '|' . mb_strtolower( $b['last_name'] ) ] = array( 'arrival' => $b['arrival'], 'channel' => self::channel( $b['channel'] ) );
				}
			}
		}
		$orphans = array();
		foreach ( $old as $h ) { // Tassa pagata per un arrivo che qui non ha una prenotazione.
			$orphans[] = array( 'arrival' => $h['arrival'], 'channel' => self::channel( Channels::detect( (string) $h['channel'] ) ), 'tax' => (float) $h['amount'], 'name' => $h['name'], 'paying' => (int) $h['paying'], 'exempt' => (int) $h['exempt'], 'taxed' => (int) $h['paying'] * (int) $h['nights'] );
		}
		self::$data = array( 'stays' => $stays, 'cancelled' => array_values( $gone ), 'orphans' => array_values( array_filter( $orphans, static fn( $o ) => $o['tax'] > 0 ) ) );
		return self::$data;
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<int,array<string,mixed>> $twins
	 * @param array<string,array<string,mixed>> $money
	 * @param array<int|string,array<string,mixed>> $check
	 * @param array<string,array<string,mixed>> $old
	 * @return array<string,mixed>
	 */
	private static function stay( array $b, array $twins, array $money, array $check, array &$old ): array {
		$m     = array();
		$gross = (float) $b['total'];
		$comm  = (float) $b['commission'];
		$ci    = null;
		$via   = '';
		$rate  = array( 'genius' => null, 'pct' => null, 'refundable' => null, 'rate' => '' );
		foreach ( $twins as $t ) {
			$m    += array_filter( $money[ $t['uid'] ] ?? array(), static fn( $v ) => null !== $v ); // Le due copie si completano a vicenda.
			$gross = $gross > 0 ? $gross : (float) $t['total'];
			$other = json_decode( (string) $t['raw'], true )['channel'] ?? '';
			$via   = $via ?: ( is_array( $other ) ? (string) ( $other['name'] ?? '' ) : (string) $other );
			$comm  = $comm > 0 ? $comm : (float) $t['commission'];
			$ci    = $ci ?? $check[ $t['id'] ] ?? null;
			if ( 'booking' === $t['channel'] && $t['raw'] ) {
				foreach ( Portal::from_beds24( (string) $t['raw'] ) as $k => $v ) {
					$rate[ $k ] = $rate[ $k ] ?: $v ?? $rate[ $k ];
				}
			}
			foreach ( array( 'adults', 'lang', 'country', 'booked_at' ) as $k ) {
				$b[ $k ] = $b[ $k ] ?: $t[ $k ];
			}
		}
		$gross = $gross > 0 ? $gross : (float) ( $m['gross'] ?? 0 );
		$clean = isset( $m['cleaning'] ) ? (float) $m['cleaning'] : null;
		foreach ( (array) ( json_decode( (string) $b['quote'], true )['lines'] ?? array() ) as $l ) {
			if ( 'cleaning' === ( $l['key'] ?? '' ) ) {
				$clean = (float) ( $l['amount'] ?? 0 );
			}
		}
		$ch   = self::channel( (string) $b['channel'] );
		$how  = 'vera';
		$pct  = (float) Settings::get( "channels.{$ch}.commission", 0 );
		if ( $comm <= 0 ) {
			if ( isset( $m['commission'] ) && (float) $m['commission'] > 0 ) {
				$comm = (float) $m['commission'];
			} elseif ( 'direct' === $ch ) {
				$comm = 0.0;
			} elseif ( $pct > 0 && $gross > 0 ) {
				$comm = round( $gross * $pct / 100, 2 );
				$how  = 'stima';
			} else {
				$comm = 0.0;
				$how  = 'manca';
			}
		}
		if ( (float) ( $m['portal_commission'] ?? 0 ) > 0 ) { // Letta sul portale: vale più di tutte.
			$comm = (float) $m['portal_commission'];
			$how  = 'vera';
		}
		$h   = $old[ $b['arrival'] ] ?? null;
		unset( $old[ $b['arrival'] ] );
		$sum = (array) json_decode( (string) ( $ci['summary'] ?? '' ), true );
		$new = $ci && (float) $ci['tax_paid'] > 0;
		return array(
			'id'       => (int) $b['id'],
			'uid'      => $b['uid'],
			'ids'      => array_map( 'intval', array_column( $twins, 'id' ) ),
			'via'      => 'other' === $ch ? $via : '',
			'genius'   => 'booking' !== $ch ? null : ( isset( $m['genius'] ) ? (bool) $m['genius'] : ( null === $rate['genius'] ? null : (bool) $rate['genius'] ) ),
			'pct'      => 'booking' !== $ch ? null : ( isset( $m['genius_pct'] ) ? (int) $m['genius_pct'] : $rate['pct'] ),
			'refund'   => 'booking' !== $ch ? null : ( isset( $m['refundable'] ) ? (bool) $m['refundable'] : ( null === $rate['refundable'] ? null : (bool) $rate['refundable'] ) ),
			'rate'     => $rate['rate'],
			'profile'  => ( $m['profile_until'] ?? '' ) >= Util::today() ? (array) json_decode( (string) ( $m['profile'] ?? '' ), true ) : array(),
			'profile_until' => (string) ( $m['profile_until'] ?? '' ),
			'arrival'  => $b['arrival'],
			'departure' => $b['departure'],
			'nights'   => (int) $b['nights'],
			'guests'   => ( (int) $b['adults'] + (int) $b['children'] ) ?: (int) ( $m['guests'] ?? 0 ),
			'name'     => trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite',
			'email'    => Guests::real_email( (string) $b['email'] ),
			'lang'     => strtolower( substr( (string) $b['lang'], 0, 2 ) ),
			'channel'  => $ch,
			'gross'    => round( $gross, 2 ),
			'cleaning' => $clean,
			'extras'   => isset( $m['extras'] ) ? (float) $m['extras'] : null,
			'discount' => isset( $m['discount'] ) ? (float) $m['discount'] : null,
			'commission' => $comm,
			'how'      => $how,
			'net'      => round( $gross - $comm, 2 ),
			'tax'      => $new ? (float) $ci['tax_paid'] - (float) $ci['tax_refunded'] : ( $h && null !== $h['amount'] ? (float) $h['amount'] : null ),
			'paying'   => $new ? (int) ( $sum['paying'] ?? 0 ) : (int) ( $h['paying'] ?? 0 ),
			'exempt'   => $new ? (int) array_sum( array_map( 'intval', (array) ( $sum['exempt'] ?? array() ) ) ) : (int) ( $h['exempt'] ?? 0 ),
			'taxed'    => $new ? (int) ( $sum['paying'] ?? 0 ) * (int) ( $sum['nights'] ?? 0 ) : (int) ( $h['paying'] ?? 0 ) * (int) ( $h['nights'] ?? 0 ),
			'lead'     => $b['booked_at'] ? max( 0, Util::nights( substr( (string) $b['booked_at'], 0, 10 ), $b['arrival'] ) ) : null,
		);
	}

	/** @return int[] */
	public static function years(): array {
		$d = self::data();
		$y = array_unique( array_map( static fn( $r ) => (int) substr( $r['arrival'], 0, 4 ), array_merge( $d['stays'], $d['orphans'] ) ) );
		rsort( $y );
		return array_values( $y );
	}

	/** @param array<int,array<string,mixed>> $rows @return array<int,array<string,mixed>> */
	public static function pick( array $rows, string $prefix = '', string $channel = '' ): array {
		return array_values( array_filter( $rows, static fn( $r ) => ( '' === $prefix || str_starts_with( $r['arrival'], $prefix ) ) && ( '' === $channel || $channel === $r['channel'] ) ) );
	}

	/** @param array<int,array<string,mixed>> $rows @param array<int,array<string,mixed>> $orphans @return array<string,float|int> */
	public static function sum( array $rows, array $orphans = array(), int $cancelled = 0 ): array {
		$s = array( 'n' => count( $rows ), 'cancelled' => $cancelled );
		foreach ( array( 'nights', 'guests', 'gross', 'cleaning', 'extras', 'discount', 'commission', 'net', 'tax', 'paying', 'exempt', 'taxed' ) as $k ) {
			$s[ $k ] = round( (float) array_sum( array_map( 'floatval', array_column( $rows, $k ) ) ), 2 );
		}
		foreach ( array( 'tax', 'paying', 'exempt', 'taxed' ) as $k ) {
			$s[ $k ] += array_sum( array_column( $orphans, $k ) );
		}
		$s['with_cleaning'] = count( array_filter( $rows, static fn( $r ) => (float) $r['cleaning'] > 0 ) );
		$s['estimated']     = count( array_filter( $rows, static fn( $r ) => 'stima' === $r['how'] ) );
		$s['unknown']       = count( array_filter( $rows, static fn( $r ) => 'manca' === $r['how'] && $r['gross'] > 0 ) );
		$paid               = array_filter( $rows, static fn( $r ) => $r['gross'] > 0 ); // Chi non ha l'importo abbasserebbe la media.
		$pn                 = array_sum( array_column( $paid, 'nights' ) );
		$s['no_price']      = count( $rows ) - count( $paid );
		$s['adr']           = $pn ? round( ( $s['gross'] - $s['cleaning'] ) / $pn, 2 ) : 0.0;
		$s['stay']          = $s['n'] ? round( $s['nights'] / $s['n'], 1 ) : 0.0;
		$s['cost']          = round( (float) Settings::get( 'stats.cleaning_cost', 0 ) * $s['n'], 2 );
		return $s;
	}

	/** Notti occupate mese per mese, contate nel mese in cui si dorme. @return array<string,int> */
	public static function slept(): array {
		$o = array();
		foreach ( self::data()['stays'] as $r ) {
			for ( $d = $r['arrival'], $i = 0; $d < $r['departure'] && $i < 400; $d = Util::add_days( $d, 1 ), $i++ ) {
				$m       = substr( $d, 0, 7 );
				$o[ $m ] = ( $o[ $m ] ?? 0 ) + 1;
			}
		}
		return $o;
	}

	/** Il soggiorno di una prenotazione. @return array<string,mixed>|null */
	public static function of( int $id ): ?array {
		foreach ( self::data()['stays'] as $r ) {
			if ( in_array( $id, $r['ids'], true ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Quanto ha pagato e che tipo di prenotazione è, in due parole.
	 *
	 * @param array<string,mixed> $b
	 * @return array{paid:string,refund:string,kind:string,genius:string}
	 */
	public static function tag( array $b ): array {
		$r = 'confirmed' === $b['status'] ? self::of( (int) $b['id'] ) : null;
		$o = array( 'paid' => $r && $r['gross'] > 0 ? Util::money( $r['gross'] ) : '', 'refund' => '', 'kind' => '', 'genius' => $r && $r['genius'] ? 'Genius' . ( $r['pct'] ? ' −' . $r['pct'] . '%' : '' ) : '' );
		if ( ! $r || null === $r['refund'] ) {
			return $o;
		}
		if ( ! $r['refund'] ) {
			return array( 'refund' => 'Non rimborsabile', 'kind' => 'no' ) + $o;
		}
		$last = Util::add_days( $r['arrival'], -max( 0, (int) Settings::get( 'stats.booking_free_days', 14 ) ) );
		$day  = wp_date( substr( $last, 0, 4 ) === substr( Util::today(), 0, 4 ) ? 'j M' : 'j M Y', (int) strtotime( $last . ' 12:00 UTC' ) );
		if ( $r['arrival'] <= Util::today() ) {
			return array( 'refund' => 'Tariffa rimborsabile', 'kind' => 'past' ) + $o;
		}
		return ( $last >= Util::today() ? array( 'refund' => 'Rimborsabile fino al ' . $day, 'kind' => 'yes' ) : array( 'refund' => 'Rimborso scaduto il ' . $day, 'kind' => 'past' ) ) + $o;
	}

	/** La stessa persona ha lo stesso valore. Vuoto quando c'è solo il nome: non basta. @param array<string,mixed> $r */
	private static function person( array $r ): string {
		return $r['email'] ?: ( str_contains( $r['name'], ' ' ) ? mb_strtolower( $r['name'] ) : '' );
	}

	/** Le altre volte che è stato qui. @param array<string,mixed> $r @return string[] date di arrivo */
	public static function before( array $r ): array {
		$k = self::person( $r );
		return '' === $k ? array() : array_column( array_filter( self::data()['stays'], static fn( $x ) => $x['arrival'] < $r['arrival'] && self::person( $x ) === $k ), 'arrival' );
	}

	/** Chi è venuto più di una volta. @return array<int,array{name:string,times:int,gross:float,last:string}> */
	public static function returning(): array {
		$g = array();
		foreach ( self::data()['stays'] as $r ) {
			$k = self::person( $r );
			if ( '' === $k ) {
				continue;
			}
			$g[ $k ] = array( 'name' => $r['name'], 'times' => ( $g[ $k ]['times'] ?? 0 ) + 1, 'gross' => ( $g[ $k ]['gross'] ?? 0 ) + $r['gross'], 'last' => $r['arrival'] );
		}
		$g = array_values( array_filter( $g, static fn( $x ) => $x['times'] > 1 ) );
		usort( $g, static fn( $a, $b ) => $b['times'] <=> $a['times'] ?: $b['gross'] <=> $a['gross'] );
		return $g;
	}
}
