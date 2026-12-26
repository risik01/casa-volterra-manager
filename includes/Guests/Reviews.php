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

	/** @return array{read:int,errors:array<string,string>,at:string} */
	public static function pull(): array {
		$out = array( 'read' => 0, 'errors' => array(), 'at' => Util::now_mysql() );
		$a   = Modules::enabled( 'beds24' ) ? Beds24Adapter::make() : null;
		if ( ! $a || ! $a->is_ready() || $a->is_simulated() ) {
			$out['errors']['beds24'] = 'Beds24 non è collegato.';
			return $out;
		}
		$q = array(
			'booking' => array( 'propertyId' => (string) Settings::get( 'beds24.property_id', '' ), 'from' => gmdate( 'Y-m-d', time() - 3 * YEAR_IN_SECONDS ) ),
			'airbnb'  => array( 'roomId' => (string) Settings::get( 'beds24.room_id', '' ) ),
		);
		foreach ( $q as $ch => $args ) {
			try {
				$page = 1;
				$seen = array();
				do {
					$new  = 0;
					$j    = $a->api()->request( 'GET', "/channels/{$ch}/reviews", $args + ( $page > 1 ? array( 'page' => $page ) : array() ) );
					$list = $j['data'] ?? ( array_is_list( $j ) ? $j : array() );
					$list = is_array( $list ) && isset( $list['reviews'] ) ? $list['reviews'] : $list;
					foreach ( (array) $list as $r ) {
						foreach ( is_array( $r ) && isset( $r['reviews'] ) && is_array( $r['reviews'] ) ? $r['reviews'] : array( $r ) as $x ) {
							$k = is_array( $x ) ? self::pick( $x, 'review_id', 'reviewId', 'id' ) : '';
							if ( '' !== $k && ! isset( $seen[ $k ] ) ) {
								$seen[ $k ] = true;
								self::store( $ch, $x );
								++$new;
								++$out['read'];
							}
						}
					}
				} while ( $new >= 50 && ++$page <= 20 ); // Beds24 non sempre dice se c'è un'altra pagina: ci si ferma quando non arriva niente di nuovo.
			} catch ( \Throwable $e ) {
				$out['errors'][ $ch ] = $e->getMessage();
				Log::warning( 'guests', "Recensioni {$ch} non lette: " . $e->getMessage() );
			}
		}
		self::relink();
		update_option( self::STATE, $out, false );
		return $out;
	}

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT r.*, (SELECT g.name FROM ' . Store::table() . ' g INNER JOIN ' . Store::table( 'guest_stays' ) . ' s ON s.guest_id = g.id WHERE s.arrival = r.arrival LIMIT 1) guest FROM ' . Store::table( 'reviews' ) . ' r ORDER BY r.reviewed_at DESC LIMIT 300', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
