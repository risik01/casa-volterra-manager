<?php
namespace CVM\Guests;

use CVM\Channels\Beds24Adapter;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Recensioni di Booking.com e Airbnb, lette da Beds24 e collegate all'ospite con il numero di prenotazione. */
final class Reviews {

	public const STATE = 'cvm_reviews_state';

	/** @param array<string,mixed> $a */
	private static function pick( array $a, string ...$paths ): string {
		foreach ( $paths as $p ) {
			$v = $a;
			foreach ( explode( '.', $p ) as $k ) {
				$v = is_array( $v ) ? ( $v[ $k ] ?? null ) : null;
			}
			if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
				return trim( (string) $v );
			}
		}
		return '';
	}

	/** Recensioni scritte da poco: sono le sole per cui parte l'avviso. */
	private const FRESH_DAYS = 21;

	/** Ogni quanto si rilegge da Beds24, in secondi. */
	private const EVERY = HOUR_IN_SECONDS;

	/** Righe nuove dell'ultima lettura. @var array<int,array<string,mixed>> */
	private static array $fresh = array();

	/** Recensioni già in archivio prima della lettura in corso (portale:id). @var array<string,bool>|null */
	private static ?array $known = null;

	/** @param array<string,mixed> $r */
	public static function store( string $channel, array $r ): bool {
		global $wpdb;
		$id  = self::pick( $r, 'review_id', 'reviewId', 'id' );
		$ref = self::pick( $r, 'reservation_id', 'reservationId', 'reservation_confirmation_code', 'reservationConfirmationCode', 'confirmation_code', 'apiReference' );
		if ( '' === $id ) {
			return false;
		}
		$sc = self::pick( $r, 'scoring.review_score', 'scoring.reviewScore', 'review_score', 'overall_rating', 'overallRating', 'rating', 'score' );
		$sc = is_numeric( $sc ) ? (float) $sc : null;
		if ( null !== $sc && 'airbnb' === $channel ) {
			$sc *= 2; // Airbnb vota fino a 5.
		}
		$arr = '' !== $ref ? $wpdb->get_var( $wpdb->prepare( 'SELECT arrival FROM ' . Bookings::table() . ' WHERE channel_ref = %s LIMIT 1', $ref ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$ts  = strtotime( self::pick( $r, 'created_timestamp', 'createdTimestamp', 'submitted_at', 'submittedAt', 'last_change_timestamp', 'created_at', 'createdAt' ) );
		$ok  = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . Store::table( 'reviews' ) . ' (channel, ext_id, ref, arrival, name, score, title, good, bad, reviewed_at) VALUES (%s, %s, %s, NULLIF(%s, \'\'), %s, NULLIF(%s, \'\'), %s, %s, %s, %s) ON DUPLICATE KEY UPDATE score = VALUES(score), title = VALUES(title), good = VALUES(good), bad = VALUES(bad), arrival = COALESCE(VALUES(arrival), arrival)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$channel,
				$id,
				$ref,
				(string) $arr,
				sanitize_text_field( self::pick( $r, 'reviewer.name', 'reviewer_name', 'reviewerName', 'guest_name', 'reviewer.first_name' ) ),
				null === $sc ? '' : (string) min( 10, max( 0, $sc ) ),
				sanitize_text_field( self::pick( $r, 'content.headline', 'headline', 'title' ) ),
				sanitize_textarea_field( self::pick( $r, 'content.positive', 'positive', 'public_review', 'publicReview', 'comments' ) ),
				sanitize_textarea_field( self::pick( $r, 'content.negative', 'negative', 'private_feedback', 'privateFeedback' ) ),
				Util::ts_to_mysql( $ts ? $ts : time() )
			)
		);
		if ( null !== self::$known && $ok && ! isset( self::$known[ "{$channel}:{$id}" ] ) ) {
			// Non era in archivio prima di questa lettura: è una recensione nuova.
			self::$known[ "{$channel}:{$id}" ] = true;
			self::$fresh[]                     = array(
				'channel' => $channel,
				'ext_id'  => $id,
			);
		}
		if ( $arr ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT guest_id FROM ' . Store::table( 'guest_stays' ) . ' WHERE arrival = %s', $arr ) ) as $g ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				Store::refresh( (int) $g );
			}
		}
		return (bool) $ok;
	}

	/** Collega di nuovo le recensioni senza ospite: la prenotazione può essere arrivata dopo. */
	public static function relink(): void {
		global $wpdb;
		Store::merge_names();
		$rv = Store::table( 'reviews' );
		$wpdb->query( "UPDATE {$rv} r INNER JOIN " . Bookings::table() . " b ON b.channel_ref = r.ref AND r.ref <> '' SET r.arrival = b.arrival WHERE r.arrival IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$rv} r INNER JOIN " . Store::table( 'guest_stays' ) . " s ON s.ref = r.ref AND r.ref <> '' SET r.arrival = s.arrival WHERE r.arrival IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Prenotazioni più vecchie del plugin: stesso nome e soggiorno finito da poco. Solo se il candidato è uno.
		foreach ( (array) $wpdb->get_results( "SELECT id, name, reviewed_at FROM {$rv} WHERE arrival IS NULL AND name <> ''", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$day  = substr( (string) $r['reviewed_at'], 0, 10 );
			$hits = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.arrival, g.name FROM ' . Store::table( 'guest_stays' ) . ' s INNER JOIN ' . Store::table() . ' g ON g.id = s.guest_id WHERE s.arrival < %s AND s.departure >= %s', $day, Util::add_days( $day, -75 ) ), ARRAY_A ) as $x ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( Store::same_person( (string) $r['name'], (string) $x['name'] ) ) {
					$hits[ $x['arrival'] ] = true;
				}
			}
			if ( 1 === count( $hits ) ) {
				$wpdb->update( $rv, array( 'arrival' => array_key_first( $hits ) ), array( 'id' => $r['id'] ) );
			}
		}
		foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT s.guest_id FROM ' . Store::table( 'guest_stays' ) . " s INNER JOIN {$rv} r ON r.arrival = s.arrival" ) as $g ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			Store::refresh( (int) $g );
		}
	}

	/** Ogni ora, dal giro dei 5 minuti: le recensioni non hanno un avviso immediato da Beds24. */
	public static function tick(): void {
		if ( get_transient( 'cvm_reviews_tick' ) ) {
			return;
		}
		set_transient( 'cvm_reviews_tick', 1, self::EVERY - 2 * MINUTE_IN_SECONDS );
		self::pull( true );
	}

	/**
	 * Legge le recensioni da Beds24. Con $recent solo quelle degli ultimi due mesi (giro di ogni ora);
	 * senza, anche lo storico di tre anni (una volta al giorno e da "Leggi adesso").
	 *
	 * Booking ne restituisce al massimo 100 per richiesta, partendo dalla data chiesta: per questo
	 * le ultime si chiedono sempre a parte, così non restano fuori quando lo storico è lungo.
	 *
	 * @return array{read:int,new:int,channels:array<string,int>,errors:array<string,string>,at:string}
	 */
	public static function pull( bool $recent = false ): array {
		$before = (array) get_option( self::STATE, array() );
		$out    = array( 'read' => 0, 'new' => 0, 'channels' => array(), 'errors' => array(), 'at' => Util::now_mysql() );
		$a      = Modules::enabled( 'beds24' ) ? Beds24Adapter::make() : null;
		if ( ! $a || ! $a->is_ready() || $a->is_simulated() ) {
			$out['errors']['beds24'] = 'Beds24 non è collegato.';
			return $out;
		}
		global $wpdb;
		self::$fresh = array();
		self::$known = array_fill_keys( (array) $wpdb->get_col( "SELECT CONCAT(channel, ':', ext_id) FROM " . Store::table( 'reviews' ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$prop        = (string) Settings::get( 'beds24.property_id', '' );
		$q           = array(
			array( 'booking', array( 'propertyId' => $prop, 'from' => gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ) ) ),
			array( 'airbnb', array( 'roomId' => (string) Settings::get( 'beds24.room_id', '' ) ) ),
		);
		if ( ! $recent ) {
			$q[] = array( 'booking', array( 'propertyId' => $prop, 'from' => gmdate( 'Y-m-d', time() - 3 * YEAR_IN_SECONDS ) ) );
		}
		$seen = array();
		foreach ( $q as [ $ch, $args ] ) {
			try {
				$page = 1;
				do {
					$new  = 0;
					$j    = $a->api()->request( 'GET', "/channels/{$ch}/reviews", $args + ( $page > 1 ? array( 'page' => $page ) : array() ) );
					$list = $j['data'] ?? ( array_is_list( $j ) ? $j : array() );
					$list = is_array( $list ) && isset( $list['reviews'] ) ? $list['reviews'] : $list;
					foreach ( (array) $list as $r ) {
						foreach ( is_array( $r ) && isset( $r['reviews'] ) && is_array( $r['reviews'] ) ? $r['reviews'] : array( $r ) as $x ) {
							$k = is_array( $x ) ? self::pick( $x, 'review_id', 'reviewId', 'id' ) : '';
							if ( '' !== $k && ! isset( $seen[ "{$ch}:{$k}" ] ) ) {
								$seen[ "{$ch}:{$k}" ] = true;
								self::store( $ch, $x );
								++$new;
								++$out['read'];
								$out['channels'][ $ch ] = ( $out['channels'][ $ch ] ?? 0 ) + 1;
							}
						}
					}
					// Beds24 dice se c'è un'altra pagina; dove non lo dice ci si ferma quando non arriva niente di nuovo.
					$more = isset( $j['pages']['nextPageExists'] ) ? (bool) $j['pages']['nextPageExists'] && $new > 0 : $new >= 50;
				} while ( $more && ++$page <= 20 );
			} catch ( \Throwable $e ) {
				$out['errors'][ $ch ] = $e->getMessage();
				if ( ( $before['errors'][ $ch ] ?? '' ) !== $e->getMessage() ) {
					Log::warning( 'guests', "Recensioni {$ch} non lette: " . $e->getMessage() );
				}
			}
		}
		self::$known = null;
		self::relink();
		$out['new'] = count( self::$fresh );
		update_option( self::STATE, $out, false );
		if ( $out['new'] ) {
			Log::info( 'guests', 'Recensioni nuove', array( 'nuove' => $out['new'], 'lette' => $out['channels'] ) );
		}
		// Alla prima lettura in assoluto arrivano tutte insieme: niente avvisi. Poi solo per quelle scritte da poco.
		if ( ! empty( $before['at'] ) ) {
			self::announce();
		}
		self::$fresh = array();
		return $out;
	}

	/** Avvisa delle recensioni appena arrivate, al massimo tre per lettura. */
	private static function announce(): void {
		global $wpdb;
		$told = 0;
		foreach ( self::$fresh as $f ) {
			$r = $wpdb->get_row( $wpdb->prepare( 'SELECT r.*, (SELECT g.name FROM ' . Store::table() . ' g INNER JOIN ' . Store::table( 'guest_stays' ) . ' s ON s.guest_id = g.id WHERE s.arrival = r.arrival LIMIT 1) guest FROM ' . Store::table( 'reviews' ) . ' r WHERE r.channel = %s AND r.ext_id = %s', $f['channel'], $f['ext_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! $r || strtotime( (string) $r['reviewed_at'] . ' UTC' ) < time() - self::FRESH_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			if ( ++$told > 3 ) {
				break;
			}
			/**
			 * Una recensione nuova è arrivata da un portale.
			 *
			 * @param array<string,mixed> $r Riga della recensione, con "guest" se è collegata a un ospite.
			 */
			do_action( 'cvm_review_received', $r );
		}
	}

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT r.*, (SELECT g.name FROM ' . Store::table() . ' g INNER JOIN ' . Store::table( 'guest_stays' ) . ' s ON s.guest_id = g.id WHERE s.arrival = r.arrival LIMIT 1) guest FROM ' . Store::table( 'reviews' ) . ' r ORDER BY r.reviewed_at DESC LIMIT 300', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
