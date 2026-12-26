<?php
namespace CVM\Guests;

use CVM\Direct\Frontend;
use CVM\Direct\Guard;
use CVM\Direct\Mailer;
use CVM\Direct\Quote;
use CVM\Direct\Stripe;
use CVM\Log;
use CVM\Modules;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Offerte per email, solo a chi ha detto sì. Partono poche alla volta, ognuna con il link per non riceverne più. */
final class Offers {

	private const PER_RUN = 15;

	/** @return array<string,mixed>|null */
	public static function find( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Store::table( 'offers' ) . ' WHERE id = %d', $id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		global $wpdb;
		$s = Store::table( 'offer_sends' );
		return (array) $wpdb->get_results( 'SELECT o.*, (SELECT COUNT(*) FROM ' . $s . ' x WHERE x.offer_id = o.id) total, (SELECT COUNT(*) FROM ' . $s . " x WHERE x.offer_id = o.id AND x.status = 'sent') sent FROM " . Store::table( 'offers' ) . ' o ORDER BY o.id DESC LIMIT 50', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @param array<string,mixed> $x */
	public static function save( array $x ): int {
		global $wpdb;
		$d = array(
			'subject_it'    => mb_substr( sanitize_text_field( (string) ( $x['subject_it'] ?? '' ) ), 0, 190 ),
			'body_it'       => mb_substr( sanitize_textarea_field( (string) ( $x['body_it'] ?? '' ) ), 0, 6000 ),
			'subject_en'    => mb_substr( sanitize_text_field( (string) ( $x['subject_en'] ?? '' ) ), 0, 190 ),
			'body_en'       => mb_substr( sanitize_textarea_field( (string) ( $x['body_en'] ?? '' ) ), 0, 6000 ),
			'code'          => strtoupper( mb_substr( sanitize_text_field( (string) ( $x['code'] ?? '' ) ), 0, 40 ) ),
			'min_score'     => max( 0, min( 10, (float) ( $x['min_score'] ?? 9 ) ) ),
			'reviewed_only' => empty( $x['reviewed_only'] ) ? 0 : 1,
			'with_list'     => empty( $x['with_list'] ) ? 0 : 1,
		);
		$o = self::find( (int) ( $x['id'] ?? 0 ) );
		if ( $o ) {
			if ( 'draft' !== $o['status'] ) {
				throw new \InvalidArgumentException( 'Questa offerta è già partita: creane una nuova.' );
			}
			$wpdb->update( Store::table( 'offers' ), $d, array( 'id' => $o['id'] ) );
			return (int) $o['id'];
		}
		$wpdb->insert( Store::table( 'offers' ), $d + array( 'created_at' => Util::now_mysql() ) );
		return (int) $wpdb->insert_id;
	}

	/** Cosa impedisce di mandarla. @param array<string,mixed> $o @return string[] */
	public static function problems( array $o ): array {
		$p = array();
		foreach ( array( 'subject_it', 'body_it', 'subject_en', 'body_en' ) as $k ) {
			if ( '' === trim( (string) $o[ $k ] ) ) {
				$p[] = 'Mancano oggetto o testo in una delle due lingue.';
				break;
			}
		}
		foreach ( array( 'body_it', 'body_en' ) as $k ) {
			if ( preg_match_all( '/\{([a-z_]+)\}/', (string) $o[ $k ], $m ) && array_diff( $m[1], array( 'name', 'property', 'code', 'booking_link' ) ) ) {
				$p[] = 'Segnaposto non riconosciuto: ' . implode( ', ', array_diff( $m[1], array( 'name', 'property', 'code', 'booking_link' ) ) ) . '.';
			}
		}
		if ( '' !== (string) $o['code'] ) {
			$c = Quote::find_promo( (string) $o['code'] );
			if ( ! $c || ( '' !== (string) $c['valid_until'] && $c['valid_until'] < Util::today() ) ) {
				$p[] = 'Il codice sconto non esiste, è spento o è scaduto.';
			}
		} elseif ( str_contains( $o['body_it'] . $o['body_en'], '{code}' ) ) {
			$p[] = 'Il testo parla di un codice sconto, ma non ne hai scelto uno.';
		}
		if ( ! Modules::enabled( 'direct' ) || 'live' !== Stripe::mode() ) {
			$p[] = 'La prenotazione sul sito non accetta ancora pagamenti veri: chi clicca non potrebbe prenotare.';
		}
		if ( ! Settings::get( 'direct.guard', true ) || Guard::check()['bad'] ) {
			$p[] = 'Il sito non è sempre più economico dei portali: controlla in Prenotazione diretta.';
		}
		if ( ! Store::sendable( (float) $o['min_score'], (bool) $o['reviewed_only'], (bool) $o['with_list'] ) ) {
			$p[] = 'Nessun ospite può riceverla: serve almeno una persona che ha detto sì alle offerte.';
		}
		return $p;
	}

	public static function start( int $id ): int {
		global $wpdb;
		$o = self::find( $id );
		if ( ! $o || 'draft' !== $o['status'] ) {
			throw new \InvalidArgumentException( 'Offerta non trovata o già partita.' );
		}
		$p = self::problems( $o );
		if ( $p ) {
			throw new \InvalidArgumentException( implode( ' ', $p ) );
		}
		if ( 1 !== $wpdb->query( $wpdb->prepare( 'UPDATE ' . Store::table( 'offers' ) . " SET status = 'sending', started_at = %s WHERE id = %d AND status = 'draft'", Util::now_mysql(), $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			throw new \InvalidArgumentException( 'Offerta già partita.' );
		}
		$n = 0;
		foreach ( Store::sendable( (float) $o['min_score'], (bool) $o['reviewed_only'], (bool) $o['with_list'] ) as $g ) {
			$n += (int) $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . Store::table( 'offer_sends' ) . ' (offer_id, guest_id) VALUES (%d, %d)', $id, $g ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $n;
	}

	/** @param array<string,mixed> $o @param array<string,mixed> $g */
	private static function mail( array $o, array $g, string $to ): bool {
		$l    = 'it' === $g['lang'] || ( '' === $g['lang'] && 'IT' === $g['country'] ) ? 'it' : 'en';
		$name = trim( (string) strtok( (string) $g['name'], ' ' ) );
		$text = strtr( (string) $o[ "body_{$l}" ], array( '{name}' => $name, '{property}' => (string) Settings::get( 'property.name', 'Casa Volterra' ), '{code}' => (string) $o['code'], '{booking_link}' => Frontend::booking_page_url() ) );
		$out  = Page::url( 'no.' . $g['token'], $l );
		$foot = 'it' === $l ? "Ricevi questa email perché sei nella lista delle nostre offerte.\nNon vuoi più riceverle? " : "You receive this email because you are on our offers list.\nNo longer interested? ";
		return Mailer::letter( $to, (string) $o[ "subject_{$l}" ], $text, array( 'text' => $foot, 'link' => $out, 'label' => 'it' === $l ? 'Cancellati qui' : 'Unsubscribe' ), array( 'List-Unsubscribe: <' . rest_url( 'cvm/v1/offers/out/' . $g['token'] ) . '>', 'List-Unsubscribe-Post: List-Unsubscribe=One-Click' ) );
	}

	/** Prova a te, nelle due lingue. */
	public static function test( int $id ): string {
		$o  = self::find( $id );
		$to = (string) Settings::get( 'direct.email_admin', '' );
		$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		if ( ! $o ) {
			throw new \InvalidArgumentException( 'Offerta non trovata.' );
		}
		foreach ( array( 'it', 'en' ) as $l ) {
			if ( ! self::mail( $o, array( 'lang' => $l, 'country' => '', 'name' => 'Anna Rossi', 'token' => 'esempio' ), $to ) ) {
				throw new \InvalidArgumentException( 'WordPress non è riuscito a inviare l\'email.' );
			}
		}
		return $to;
	}

	/** @return int Email inviate in questo giro. */
	public static function tick(): int {
		global $wpdb;
		$s = Store::table( 'offer_sends' );
		$n = 0;
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$s} WHERE status = 'queued' ORDER BY id LIMIT %d", self::PER_RUN ), ARRAY_A ) as $x ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// Prima si segna e poi si manda: se qualcosa si blocca, nessuno la riceve due volte.
			if ( 1 !== $wpdb->query( $wpdb->prepare( "UPDATE {$s} SET status = 'sending' WHERE id = %d AND status = 'queued'", $x['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				continue;
			}
			$g  = Store::find( (int) $x['guest_id'] );
			$o  = self::find( (int) $x['offer_id'] );
			$ok = $g && $o && ( 'yes' === $g['consent'] || ( 'list' === $g['consent'] && $o['with_list'] ) ) && '' !== (string) $g['email']; // Può aver detto no nel frattempo.
			$ok = $ok ? ( self::mail( $o, $g, (string) $g['email'] ) ? 'sent' : 'failed' ) : 'skipped';
			$wpdb->update( $s, array( 'status' => $ok, 'sent_at' => Util::now_mysql() ), array( 'id' => $x['id'] ) );
			if ( 'sent' === $ok ) {
				++$n;
				$wpdb->update( Store::table(), array( 'last_offer' => Util::now_mysql() ), array( 'id' => $g['id'] ) );
			}
		}
		$wpdb->query( 'UPDATE ' . Store::table( 'offers' ) . " o SET o.status = 'sent' WHERE o.status = 'sending' AND NOT EXISTS (SELECT 1 FROM {$s} x WHERE x.offer_id = o.id AND x.status = 'queued')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $n ) {
			Log::info( 'guests', 'Offerte inviate', array( 'email' => $n ) );
		}
		return $n;
	}
}
