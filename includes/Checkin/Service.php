<?php
namespace CVM\Checkin;

use CVM\Crypto;
use CVM\Direct\Mailer;
use CVM\Direct\Stripe;
use CVM\Guide\Service as Guide;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Service {

	public const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';
	public const DOCS = array( 'passport', 'id', 'licence' );

	/** @param array<string,mixed> $b */
	public static function url( array $b ): string {
		return add_query_arg( 'cvm_checkin', Guide::token( $b ), home_url( '/' ) );
	}

	/**
	 * Situazione di una prenotazione.
	 *
	 * @param array<string,mixed> $b
	 * @return array{row:array<string,mixed>,submitted:bool,docs:bool,contract:bool,due:float,paid:float,left:float,identified:bool,complete:bool,review:bool,ready:bool}
	 */
	public static function state( array $b ): array {
		$row       = Store::get( (int) $b['id'] );
		$submitted = 'submitted' === $row['status'];
		$due       = (float) $row['tax_due'];
		if ( $submitted && '' !== (string) $row['guests'] ) {
			$g   = Store::guests( $row );
			$due = $g ? Tax::compute( $b, $g )['amount'] : $due; // Le date possono essere cambiate dopo l'invio.
		}
		$docs = Documents::ok( $row );
		$left = max( 0.0, round( $due - (float) $row['tax_paid'] - (float) $row['tax_waived'], 2 ) );
		// L'ospite ha fatto la sua parte: tocca a chi gestisce guardare i documenti.
		$signed = Contract::ok( $b, $row );
		$review = $submitted && $docs && $signed && ( $left < 0.01 || ! Settings::get( 'checkin.guide_needs_tax', true ) );
		return array(
			'row'        => $row,
			'submitted'  => $submitted,
			'due'        => $due,
			'paid'       => (float) $row['tax_paid'],
			'left'       => $left,
			'identified' => ! empty( $row['identified_at'] ),
			'docs'       => $docs,
			'contract'   => $signed,
			'complete'   => $submitted && $docs && $signed && $left < 0.01,
			'review'     => $review,
			'ready'      => $review && ( ! empty( $row['identified_at'] ) || ! Settings::get( 'checkin.require_id', true ) ),
		);
	}

	private static function clean( $v, int $max ): string {
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( is_scalar( $v ) ? (string) $v : '' ) ) ), 0, $max );
	}

	/**
	 * Controlla e ripulisce. Errori come "indice.campo" => codice.
	 *
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $in
	 * @return array{0:array<int,array<string,mixed>>,1:array<string,string>}
	 */
	public static function validate( array $b, array $in ): array {
		$err  = array();
		$out  = array();
		$raw  = array_values( array_filter( (array) ( $in['guests'] ?? array() ), 'is_array' ) );
		$max  = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$iso  = explode( ' ', self::COUNTRIES );
		$fam  = 'group' !== ( $in['party'] ?? '' );
		if ( ! $raw || count( $raw ) > $max + 2 ) { // I neonati possono superare la capienza.
			return array( array(), array( 'guests' => 'count' ) );
		}
		foreach ( $raw as $i => $g ) {
			$r = array( 'role' => 1 === count( $raw ) ? '16' : ( 0 === $i ? ( $fam ? '17' : '18' ) : ( $fam ? '19' : '20' ) ) );
			foreach ( array( 'last' => 50, 'first' => 30 ) as $k => $len ) {
				$r[ $k ] = self::clean( $g[ $k ] ?? '', $len );
				if ( ! preg_match( '/\p{L}/u', $r[ $k ] ) ) {
					$err[ "$i.$k" ] = 'required';
				}
			}
			$r['sex']   = in_array( $g['sex'] ?? '', array( 'M', 'F' ), true ) ? $g['sex'] : '';
			$r['birth'] = is_string( $g['birth'] ?? null ) && Util::is_date( $g['birth'] ) ? $g['birth'] : '';
			if ( '' === $r['sex'] ) {
				$err[ "$i.sex" ] = 'required';
			}
			if ( '' === $r['birth'] || $r['birth'] > Util::today() || $r['birth'] < '1900-01-01' ) {
				$err[ "$i.birth" ] = 'date';
			} elseif ( 0 === $i && Tax::age( $r['birth'], (string) $b['arrival'] ) < 18 ) {
				$err[ "$i.birth" ] = 'adult';
			}
			foreach ( array( 'citizenship', 'birth_country' ) as $k ) {
				$r[ $k ] = in_array( $g[ $k ] ?? '', $iso, true ) ? $g[ $k ] : '';
				if ( '' === $r[ $k ] ) {
					$err[ "$i.$k" ] = 'required';
				}
			}
			$place = static function ( string $pre ) use ( $g, &$r, &$err, $i ): void {
				$r[ $pre . '_town' ] = '';
				$r[ $pre . '_prov' ] = '';
				if ( 'IT' !== ( $r[ $pre . '_country' ] ?? '' ) ) {
					return;
				}
				$r[ $pre . '_town' ] = self::clean( $g[ $pre . '_town' ] ?? '', 60 );
				$r[ $pre . '_prov' ] = strtoupper( self::clean( $g[ $pre . '_prov' ] ?? '', 2 ) );
				if ( mb_strlen( $r[ $pre . '_town' ] ) < 2 ) {
					$err[ "$i.{$pre}_town" ] = 'required';
				}
				if ( ! preg_match( '/^[A-Z]{2}$/', $r[ $pre . '_prov' ] ) ) {
					$err[ "$i.{$pre}_prov" ] = 'prov';
				}
			};
			$place( 'birth' );
			// Residenza: la chiede il Comune per le statistiche. Agli altri basta se è diversa da quella dell'ospite principale.
			$r['residence_country'] = in_array( $g['residence_country'] ?? '', $iso, true ) ? $g['residence_country'] : '';
			if ( 0 === $i && '' === $r['residence_country'] ) {
				$err[ "$i.residence_country" ] = 'required';
			}
			$place( 'residence' );
			if ( 0 === $i ) {
				$r['doc'] = in_array( $g['doc'] ?? '', self::DOCS, true ) ? $g['doc'] : '';
				$r['num'] = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', self::clean( $g['num'] ?? '', 40 ) ) );
				$r['num'] = substr( $r['num'], 0, 20 );
				$r['doc_country'] = in_array( $g['doc_country'] ?? '', $iso, true ) ? $g['doc_country'] : '';
				foreach ( array( 'doc', 'doc_country' ) as $k ) {
					if ( '' === $r[ $k ] ) {
						$err[ "$i.$k" ] = 'required';
					}
				}
				if ( strlen( $r['num'] ) < 4 ) {
					$err[ "$i.num" ] = 'required';
				}
				$place( 'doc' );
			}
			$r['exempt'] = is_string( $g['exempt'] ?? null ) && isset( Tax::exemptions()[ $g['exempt'] ] ) ? $g['exempt'] : '';
			$out[]       = $r;
		}
		if ( empty( $in['confirm'] ) ) {
			$err['confirm'] = 'required';
		}
		return array( $out, $err );
	}

	/** @param array<string,mixed> $b @param array<int,array<string,mixed>> $guests */
	public static function submit( array $b, array $guests, string $lang ): void {
		$t = Tax::compute( $b, $guests );
		Store::put(
			(int) $b['id'],
			array(
				'status'       => 'submitted',
				'guests'       => Crypto::encrypt( (string) wp_json_encode( $guests, JSON_UNESCAPED_UNICODE ) ),
				'summary'      => (string) wp_json_encode( $t + array( 'guests' => count( $guests ) ) ),
				'tax_due'      => $t['amount'],
				'submitted_at' => Util::now_mysql(),
				'lang'         => $lang,
			)
		);
		Log::info( 'checkin', 'Check-in compilato', array( 'booking_id' => (int) $b['id'], 'ospiti' => count( $guests ) ) );
		do_action( 'cvm_checkin_submitted', $b, count( $guests ) );
		self::advance( $b );
	}

	/**
	 * Dopo ogni passo: se l'ospite ha finito ti avviso una volta sola; se hai già accettato, gli mando tutto.
	 *
	 * @param array<string,mixed> $b
	 * @return string Messaggio per chi gestisce, '' se non è successo nulla.
	 */
	public static function advance( array $b ): string {
		global $wpdb;
		$id = (int) $b['id'];
		$s  = self::state( $b );
		if ( $s['ready'] && empty( $s['row']['info_at'] ) ) {
			return self::send_info( $b );
		}
		if ( ! $s['review'] || $s['identified'] || ! Settings::get( 'checkin.require_id', true ) ) {
			return '';
		}
		$won = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Store::table() . ' SET notified_at = %s WHERE booking_id = %d AND notified_at IS NULL', Util::now_mysql(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( 1 !== (int) $won ) {
			return '';
		}
		if ( \CVM\Modules::enabled( 'messages' ) && 'off' !== Settings::get( 'messages.completed_mode', 'auto' ) ) {
			\CVM\Messages\Service::send_template( 'completed', $b, (string) $s['row']['lang'] ); // Se non parte non è grave: tu vieni avvisato lo stesso.
		}
		$sum   = (array) json_decode( (string) $s['row']['summary'], true );
		$lines = array( Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ), 'Persone registrate: ' . (int) ( $sum['guests'] ?? 0 ), 'Tassa di soggiorno: ' . Util::money( $s['due'] ) );
		if ( array_diff_key( (array) ( $sum['exempt'] ?? array() ), array( 'child' => 1 ) ) ) {
			$lines[] = 'Attenzione: ha dichiarato un\'esenzione da verificare.';
		}
		$lines[] = '';
		$lines[] = 'Guarda i documenti e accetta: le informazioni partono da sole.';
		$lines[] = admin_url( 'admin.php?page=cvm-checkin&booking=' . $id );
		Mailer::notice( 'Documenti da accettare: ' . trim( $b['first_name'] . ' ' . $b['last_name'] ), $lines, 'review' );
		do_action( 'cvm_checkin_review', $b );
		if ( \CVM\Modules::enabled( 'homeassistant' ) ) {
			\CVM\HomeAssistant::notify( 'checkin_ready', $b );
		}
		return '';
	}

	/** Manda all'ospite la guida con tutte le informazioni. @param array<string,mixed> $b */
	public static function send_info( array $b ): string {
		$id  = (int) $b['id'];
		$row = Store::get( $id );
		if ( \CVM\Police\Service::is_test( $b ) && ! is_email( (string) $b['email'] ) ) {
			$to         = (string) Settings::get( 'direct.email_admin', '' );
			$b['email'] = is_email( $to ) ? $to : (string) get_option( 'admin_email' ); // La prova la ricevi tu.
			Bookings::set_email( $id, $b['email'] );
		}
		$r = \CVM\Modules::enabled( 'messages' ) ? \CVM\Messages\Service::send_template( 'info', $b, (string) $row['lang'] ) : array( 'ok' => false, 'error' => 'il modulo Messaggi è spento' );
		if ( $r['ok'] ) {
			Store::put( $id, array( 'info_at' => Util::now_mysql() ) );
			return 'Informazioni inviate all\'ospite.';
		}
		Log::warning( 'checkin', 'Informazioni non inviate: ' . $r['error'], array( 'booking_id' => $id ) );
		return 'Le informazioni non sono partite: ' . rtrim( $r['error'], '.' ) . '. Copia il link della guida e mandalo tu.';
	}

	/** Indirizzo della pagina di pagamento Stripe. @param array<string,mixed> $b */
	public static function checkout( array $b, string $lang ): string {
		$s = self::state( $b );
		if ( ! $s['submitted'] || $s['left'] < 0.01 ) {
			throw new \RuntimeException( 'nothing_due' );
		}
		$row = $s['row'];
		if ( '' !== (string) $row['stripe_session'] ) {
			// Una pagina già aperta si riusa: due schede non devono portare a due pagamenti.
			$old = Stripe::make( (string) $row['stripe_mode'] )->retrieve_checkout( (string) $row['stripe_session'] );
			if ( self::apply( $row, $old ) ) {
				throw new \RuntimeException( 'nothing_due' );
			}
			if ( 'open' === ( $old['status'] ?? '' ) ) {
				if ( Stripe::cents( $s['left'] ) === (int) ( $old['amount_total'] ?? 0 ) && ! empty( $old['url'] ) ) {
					return (string) $old['url'];
				}
				Stripe::make( (string) $row['stripe_mode'] )->expire_checkout( (string) $old['id'] );
			}
		}
		$back = add_query_arg( 'l', $lang, self::url( $b ) );
		$meta = array( 'cvm_booking' => (string) $b['id'], 'cvm_kind' => 'tax' );
		$p    = array(
			'mode'                => 'payment',
			'locale'              => $lang,
			'success_url'         => $back . '&pagato={CHECKOUT_SESSION_ID}',
			'cancel_url'          => $back,
			'client_reference_id' => (string) $b['id'],
			'line_items'          => array( array( 'quantity' => 1, 'price_data' => array( 'currency' => 'eur', 'unit_amount' => Stripe::cents( $s['left'] ), 'product_data' => array( 'name' => Settings::get( 'property.name', 'Casa Volterra' ) . ' · ' . Texts::get( 'tax', $lang ) ) ) ) ),
			'metadata'            => $meta,
			'payment_intent_data' => array( 'description' => 'Imposta di soggiorno · prenotazione ' . $b['id'], 'metadata' => $meta ),
		);
		if ( is_email( (string) $b['email'] ) ) {
			$p['customer_email'] = (string) $b['email'];
		}
		$mode = Stripe::mode();
		$new  = Stripe::make( $mode )->create_checkout( $p, 'cvm-tax-' . $b['id'] . '-' . Util::uuid4() );
		Store::put( (int) $b['id'], array( 'stripe_session' => (string) $new['id'], 'stripe_mode' => $mode ) );
		return (string) $new['url'];
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $session */
	public static function apply( array $row, array $session ): bool {
		$id = (string) ( $session['id'] ?? '' );
		if ( '' === $id || $id !== (string) $row['stripe_session'] || 'paid' !== ( $session['payment_status'] ?? '' ) ) {
			return false;
		}
		$pi = $session['payment_intent'] ?? '';
		$ok = Store::settle( (int) $row['booking_id'], $id, Stripe::from_cents( (int) ( $session['amount_total'] ?? 0 ) ), is_array( $pi ) ? (string) ( $pi['id'] ?? '' ) : (string) $pi );
		if ( $ok ) {
			Refund::paid( (int) $row['booking_id'], is_array( $pi ) ? (string) ( $pi['id'] ?? '' ) : (string) $pi, (string) $row['stripe_mode'], Stripe::from_cents( (int) ( $session['amount_total'] ?? 0 ) ) );
			Log::info( 'checkin', 'Tassa di soggiorno pagata', array( 'booking_id' => (int) $row['booking_id'] ) );
			$b = Bookings::find( (int) $row['booking_id'] );
			if ( $b ) {
				do_action( 'cvm_checkin_paid', $b, Stripe::from_cents( (int) ( $session['amount_total'] ?? 0 ) ) );
				self::advance( $b );
			}
		}
		return true;
	}

	/** Stesso soggiorno arrivato da un'altra sorgente (Smoobu → Beds24): check-in e link già mandati passano alla nuova. @param mixed $b */
	public static function adopt( $b ): void {
		global $wpdb;
		if ( ! is_array( $b ) || empty( $b['id'] ) || 'confirmed' !== ( $b['status'] ?? '' ) || '' !== Store::get( (int) $b['id'] )['status'] ) {
			return;
		}
		$t   = Bookings::table();
		$old = $wpdb->get_row( $wpdb->prepare( "SELECT b.id, b.guide_token FROM {$t} b LEFT JOIN " . Store::table() . " c ON c.booking_id = b.id WHERE b.id <> %d AND b.unit_id = %d AND b.arrival = %s AND b.departure = %s AND b.status = 'confirmed' AND b.source = 'smoobu' AND ( c.booking_id IS NOT NULL OR b.guide_token <> '' ) LIMIT 1", (int) $b['id'], (int) $b['unit_id'], $b['arrival'], $b['departure'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $old || 'smoobu' === $b['source'] ) {
			return;
		}
		$wpdb->delete( Store::table(), array( 'booking_id' => (int) $b['id'], 'status' => '' ) );
		$wpdb->update( Store::table(), array( 'booking_id' => (int) $b['id'] ), array( 'booking_id' => (int) $old['id'] ) );
		$wpdb->update( Documents::table(), array( 'booking_id' => (int) $b['id'] ), array( 'booking_id' => (int) $old['id'] ) );
		$wpdb->update( \CVM\Guide\Chat::table(), array( 'booking_id' => (int) $b['id'] ), array( 'booking_id' => (int) $old['id'] ) );
		if ( '' !== (string) $old['guide_token'] ) {
			$wpdb->update( $t, array( 'guide_token' => '' ), array( 'id' => (int) $old['id'] ) );
			$wpdb->update( $t, array( 'guide_token' => $old['guide_token'] ), array( 'id' => (int) $b['id'] ) );
		}
		Log::info( 'checkin', 'Check-in passato alla prenotazione arrivata dal nuovo collegamento', array( 'da' => (int) $old['id'], 'a' => (int) $b['id'] ) );
	}

	/** Prenotazione finta per provare il percorso: oltre un anno avanti, così non tocca il calendario vero. @return array<string,mixed>|null */
	public static function test_booking( bool $create = false ): ?array {
		global $wpdb;
		$find = static fn(): ?array => ( $id = (int) $wpdb->get_var( 'SELECT id FROM ' . Bookings::table() . " WHERE uid = 'test:checkin'" ) ) ? Bookings::find( $id ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$b    = $find();
		if ( ! $b && $create ) {
			$from = Util::add_days( Util::today(), 500 );
			Bookings::upsert( array( 'uid' => 'test:checkin', 'source' => 'manual', 'channel' => 'direct', 'status' => 'confirmed', 'first_name' => 'Ospite', 'last_name' => 'di prova', 'adults' => 2, 'arrival' => $from, 'departure' => Util::add_days( $from, 3 ) ) );
			$b = $find();
		}
		return $b;
	}

	public static function test_remove(): void {
		global $wpdb;
		$b = self::test_booking();
		if ( $b ) {
			Documents::drop( (int) $b['id'] );
			$wpdb->delete( Store::table(), array( 'booking_id' => (int) $b['id'] ) );
			$wpdb->delete( Bookings::table(), array( 'id' => (int) $b['id'] ) );
		}
	}

	/** Dal webhook di Stripe. @param array<string,mixed>|null $session */
	public static function on_stripe( string $id, ?array $session ): void {
		$row = '' !== $id ? ( Store::where( 'stripe_session = %s', array( $id ) )[0] ?? null ) : null;
		if ( $row ) {
			self::apply( $row, $session ?? Stripe::make( (string) $row['stripe_mode'] )->retrieve_checkout( $id ) );
		}
	}

	/** L'ospite che paga e chiude la pagina non deve restare "non pagato" se il webhook manca. */
	public static function recheck(): void {
		foreach ( Store::where( "stripe_session <> '' AND updated_at > %s ORDER BY updated_at DESC LIMIT 5", array( Util::ts_to_mysql( time() - 2 * DAY_IN_SECONDS ) ) ) as $row ) {
			try {
				self::on_stripe( (string) $row['stripe_session'], null );
			} catch ( \Throwable $e ) {
				Log::warning( 'checkin', 'Pagamento non verificato: ' . $e->getMessage() );
			}
		}
	}

	/** Toglie i dati delle persone; restano ricevute, invii e riepilogo della tassa. @param array<string,mixed> $row @param array<string,mixed>|null $b */
	private static function erase( array $row, ?array $b ): void {
		$f = array( 'guests' => '' );
		$g = $b && 'submitted' === $row['status'] ? Store::guests( $row ) : array();
		if ( $g ) {
			$t  = Tax::compute( $b, $g );
			$f += array( 'tax_due' => $t['amount'], 'summary' => (string) wp_json_encode( $t + array( 'guests' => count( $g ) ) ) );
		}
		Store::put( (int) $row['booking_id'], $f );
	}

	/** Perché i dati delle persone non si possono ancora cancellare; vuoto = si può. @param array<string,mixed> $b @param array<string,mixed> $row */
	public static function erase_blocker( array $b, array $row ): string {
		if ( ! Store::guests( $row ) ) {
			return 'Non ci sono dati di persone da cancellare.';
		}
		if ( str_starts_with( (string) $b['uid'], 'test:' ) ) {
			return '';
		}
		if ( $b['departure'] >= Util::today() ) {
			return 'Il soggiorno non è ancora finito.';
		}
		foreach ( array( 'police_status' => 'alla Polizia', 'stat_status' => 'al Comune' ) as $k => $who ) {
			if ( ! in_array( (string) $row[ $k ], array( 'sent', 'manual' ), true ) ) {
				return "I dati non risultano ancora inviati {$who}.";
			}
		}
		return '';
	}

	/** @param array<string,mixed> $b */
	public static function erase_now( array $b ): void {
		self::erase( Store::get( (int) $b['id'] ), $b );
	}

	/** Cancella i dati delle persone solo se è impostato un numero di giorni; resta il riepilogo della tassa. */
	public static function purge(): int {
		$n    = 0;
		$keep = (int) Settings::get( 'checkin.retention_days', 0 );
		if ( $keep < 1 ) {
			return 0; // 0 = non cancellare mai.
		}
		foreach ( Store::where( "guests <> ''" ) as $row ) {
			$b = Bookings::find( (int) $row['booking_id'] );
			if ( ! $b || Util::add_days( (string) $b['departure'], $keep ) < Util::today() ) {
				self::erase( $row, $b );
				++$n;
			}
		}
		if ( $n ) {
			Log::info( 'checkin', 'Dati degli ospiti cancellati dopo il soggiorno', array( 'prenotazioni' => $n ) );
		}
		return $n;
	}
}
