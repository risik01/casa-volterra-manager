<?php
namespace CVM\Guests;

use CVM\Installer;
use CVM\Repo\Bookings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Rubrica degli ospiti, recensioni e offerte. L'appartamento è uno solo: il giorno di arrivo dice di chi è una recensione.
 */
final class Store {

	/** Indirizzi finti dei portali: scadono e non si possono usare per le offerte. */
	private const RELAY = '/@(.+\.)?(guest\.booking\.com|guest\.airbnb\.com|reply\.airbnb\.com|messages\.homeaway\.com|messages\.vrbo\.com|expediapartnercentral\.com)$/i';

	public static function table( string $t = 'guests' ): string {
		return Installer::table( $t );
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  email varchar(190) NULL,
  name varchar(190) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT '',
  country varchar(2) NOT NULL DEFAULT '',
  channel varchar(20) NOT NULL DEFAULT '',
  source varchar(20) NOT NULL DEFAULT '',
  stays int(10) unsigned NOT NULL DEFAULT 0,
  first_stay date NULL,
  last_stay date NULL,
  score decimal(4,1) NULL,
  consent varchar(10) NOT NULL DEFAULT '',
  consent_at datetime NULL,
  consent_how text NULL,
  token varchar(40) NOT NULL DEFAULT '',
  asked_at datetime NULL,
  last_offer datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY email (email),
  KEY token (token),
  KEY last_stay (last_stay)
) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'guest_stays' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  guest_id bigint(20) unsigned NOT NULL,
  arrival date NOT NULL,
  departure date NULL,
  channel varchar(20) NOT NULL DEFAULT '',
  ref varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY stay (arrival, guest_id),
  KEY guest (guest_id)
) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'reviews' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  channel varchar(20) NOT NULL DEFAULT '',
  ext_id varchar(100) NOT NULL DEFAULT '',
  ref varchar(100) NOT NULL DEFAULT '',
  arrival date NULL,
  name varchar(190) NOT NULL DEFAULT '',
  score decimal(4,1) NULL,
  title text NULL,
  good text NULL,
  bad text NULL,
  reviewed_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ext (channel, ext_id),
  KEY arrival (arrival)
) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'offers' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subject_it varchar(190) NOT NULL DEFAULT '',
  body_it text NULL,
  subject_en varchar(190) NOT NULL DEFAULT '',
  body_en text NULL,
  code varchar(40) NOT NULL DEFAULT '',
  min_score decimal(4,1) NOT NULL DEFAULT 9.0,
  reviewed_only tinyint(1) NOT NULL DEFAULT 0,
  with_list tinyint(1) NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'draft',
  created_at datetime NOT NULL,
  started_at datetime NULL,
  PRIMARY KEY  (id)
) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table( 'offer_sends' ) . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  offer_id bigint(20) unsigned NOT NULL,
  guest_id bigint(20) unsigned NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'queued',
  sent_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY once (offer_id, guest_id),
  KEY status (status)
) {$c};"
		);
	}

	public static function real_email( string $e ): string {
		$e = strtolower( trim( $e ) );
		return is_email( $e ) && ! preg_match( self::RELAY, $e ) ? $e : '';
	}

	/** @return array<string,mixed>|null */
	public static function find( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<string,mixed>|null */
	public static function by_token( string $t ): ?array {
		global $wpdb;
		return preg_match( '/^[A-Za-z0-9]{32}$/', $t ) ? ( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token = %s', $t ), ARRAY_A ) ?: null ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<string,mixed>|null */
	public static function by_email( string $e ): ?array {
		global $wpdb;
		return '' === $e ? null : ( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE email = %s', $e ), ARRAY_A ) ?: null ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function plain( string $n ): string {
		return trim( (string) preg_replace( '/[^a-z]+/', ' ', strtolower( remove_accents( $n ) ) ) );
	}

	/** Chi scrive la recensione spesso mette solo il nome: basta che ogni sua parola sia nel nome dell'ospite. */
	public static function same_person( string $short, string $full ): bool {
		$a = array_filter( explode( ' ', self::plain( $short ) ), static fn( $w ) => strlen( $w ) > 2 );
		return $a && ! array_diff( $a, explode( ' ', self::plain( $full ) ) );
	}

	/** Unisce chi ha l'email (mailing list) e chi ha i soggiorni (portali), se nome e cognome sono identici e non ci sono omonimi. */
	public static function merge_names(): int {
		global $wpdb;
		$by = array();
		foreach ( (array) $wpdb->get_results( 'SELECT id, name, email, stays, consent FROM ' . self::table(), ARRAY_A ) as $g ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$w = array_filter( explode( ' ', self::plain( (string) $g['name'] ) ) );
			sort( $w );
			if ( count( $w ) > 1 ) {
				$by[ implode( ' ', $w ) ][ '' !== (string) $g['email'] ? 'mail' : 'stay' ][] = $g;
			}
		}
		$n = 0;
		foreach ( $by as $x ) {
			if ( 1 !== count( $x['mail'] ?? array() ) || empty( $x['stay'] ) ) {
				continue;
			}
			$to = (int) $x['mail'][0]['id'];
			foreach ( $x['stay'] as $g ) {
				if ( '' !== (string) $g['consent'] ) {
					continue;
				}
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' a INNER JOIN ' . self::table() . " b ON b.id = %d SET a.lang = IF(a.lang = '', b.lang, a.lang), a.country = IF(a.country = '', b.country, a.country), a.channel = IF(a.channel = '', b.channel, a.channel), a.score = COALESCE(a.score, b.score) WHERE a.id = %d", $g['id'], $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( $wpdb->prepare( 'UPDATE IGNORE ' . self::table( 'guest_stays' ) . ' SET guest_id = %d WHERE guest_id = %d', $to, $g['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$n += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE id = %d AND NOT EXISTS (SELECT 1 FROM ' . self::table( 'guest_stays' ) . ' WHERE guest_id = %d)', $g['id'], $g['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
			self::refresh( $to );
		}
		return $n;
	}

	/** Le parole di un nome, anche se scritto in un altro alfabeto. @return string[] */
	private static function words( string $n ): array {
		$latin = array_filter( explode( ' ', self::plain( $n ) ), static fn( $w ) => strlen( $w ) > 2 );
		$other = array_filter( (array) preg_split( '/\s+/u', mb_strtolower( trim( $n ) ) ), static fn( $w ) => '' !== $w && '' === self::plain( $w ) && preg_match( '/\p{L}/u', $w ) );
		return array_merge( $latin, $other );
	}

	/** Chi è tornato con un'altra email: stesso nome e cognome, e uno solo in elenco. @return array<string,mixed>|null */
	private static function by_name( string $name ): ?array {
		global $wpdb;
		$a = array_unique( self::words( $name ) );
		if ( count( $a ) < 2 ) {
			return null;
		}
		$hit = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE name LIKE %s', '% %' ), ARRAY_A ) as $g ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$b = array_unique( self::words( (string) $g['name'] ) );
			if ( count( $b ) > 1 && ( ! array_diff( $a, $b ) || ! array_diff( $b, $a ) ) ) {
				$hit[] = $g;
			}
		}
		return 1 === count( $hit ) ? $hit[0] : null;
	}

	/** Stesso arrivo e almeno una parola del nome in comune: è lo stesso ospite. @return array<string,mixed>|null */
	private static function by_stay( string $arrival, string $name ): ?array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT g.* FROM ' . self::table() . ' g INNER JOIN ' . self::table( 'guest_stays' ) . ' s ON s.guest_id = g.id WHERE s.arrival = %s', $arrival ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$a    = self::words( $name );
		foreach ( $rows as $r ) {
			if ( array_intersect( $a, self::words( (string) $r['name'] ) ) ) {
				return $r;
			}
		}
		return null;
	}

	/**
	 * Aggiunge o completa un ospite. Non tocca mai il consenso e non cancella nulla.
	 *
	 * @param array<string,mixed> $x name, email, lang, country, channel, source, arrival, departure, ref, alt (altro nome della stessa prenotazione)
	 * @return string new | updated | same | clash (quel giorno c'è già un altro ospite)
	 */
	public static function put( array $x ): string {
		global $wpdb;
		$email = self::real_email( (string) ( $x['email'] ?? '' ) );
		$name  = mb_substr( trim( (string) ( $x['name'] ?? '' ) ), 0, 190 );
		$arr   = Util::is_date( (string) ( $x['arrival'] ?? '' ) ) ? (string) $x['arrival'] : '';
		if ( '' === $email && ( '' === $name || '' === $arr ) ) {
			return 'same';
		}
		$stay = '' !== $arr ? self::by_stay( $arr, trim( $name . ' ' . ( $x['alt'] ?? '' ) ) ) : null;
		$g    = self::by_email( $email );
		$did  = 'same';
		if ( 'myvikey' === ( $x['source'] ?? '' ) && '' !== $arr ) { // Storico: mai due ospiti per lo stesso arrivo, l'appartamento è uno.
			if ( ! $stay && $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table( 'guest_stays' ) . ' WHERE arrival = %s LIMIT 1', $arr ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				if ( ! $g || ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table( 'guest_stays' ) . ' WHERE arrival = %s AND guest_id = %d', $arr, $g['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					return 'clash';
				}
			}
			if ( $stay && '' !== (string) $stay['email'] ) {
				$g = $stay;
			}
			$g = $g ?: $stay ?: self::by_name( $name );
		}
		if ( ! $g && $stay && ( '' === (string) $stay['email'] || '' === $email ) ) {
			$g = $stay;
		}
		if ( ! $g ) {
			$wpdb->insert( self::table(), array( 'email' => '' !== $email ? $email : null, 'name' => $name, 'source' => (string) ( $x['source'] ?? '' ), 'token' => Installer::random_key( 32 ), 'created_at' => Util::now_mysql() ) );
			$g = self::find( (int) $wpdb->insert_id );
			if ( ! $g ) {
				return 'same';
			}
			$did = 'new';
		} elseif ( $stay && (int) $stay['id'] !== (int) $g['id'] && '' === (string) $stay['email'] && '' === (string) $stay['consent'] ) {
			// Lo stesso ospite era già in elenco senza email: i suoi soggiorni passano a questa scheda.
			$wpdb->query( $wpdb->prepare( 'UPDATE IGNORE ' . self::table( 'guest_stays' ) . ' SET guest_id = %d WHERE guest_id = %d', $g['id'], $stay['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE id = %d AND NOT EXISTS (SELECT 1 FROM ' . self::table( 'guest_stays' ) . ' WHERE guest_id = %d)', $stay['id'], $stay['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$did = 'updated';
		}
		$set = array();
		if ( '' === (string) $g['email'] && '' !== $email ) {
			$set['email'] = $email;
		}
		foreach ( array( 'name' => $name, 'lang' => strtolower( substr( (string) ( $x['lang'] ?? '' ), 0, 2 ) ), 'country' => strtoupper( substr( (string) ( $x['country'] ?? '' ), 0, 2 ) ), 'channel' => (string) ( $x['channel'] ?? '' ) ) as $k => $v ) {
			if ( '' === (string) $g[ $k ] && '' !== $v ) {
				$set[ $k ] = $v;
			}
		}
		// "Rossi" diventa "Mario Rossi" quando arriva il nome intero.
		if ( '' !== (string) $g['name'] && str_word_count( self::plain( $name ) ) > str_word_count( self::plain( (string) $g['name'] ) ) && self::same_person( (string) $g['name'], $name ) ) {
			$set['name'] = $name;
		}
		if ( $set ) {
			$wpdb->update( self::table(), $set, array( 'id' => $g['id'] ) );
			$did = 'new' === $did ? $did : 'updated';
		}
		if ( '' !== $arr ) {
			$new = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table( 'guest_stays' ) . ' (guest_id, arrival, departure, channel, ref) VALUES (%d, %s, %s, %s, %s)', $g['id'], $arr, Util::is_date( (string) ( $x['departure'] ?? '' ) ) ? $x['departure'] : $arr, (string) ( $x['channel'] ?? '' ), (string) ( $x['ref'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$did = $new && 'same' === $did ? 'updated' : $did;
		}
		self::refresh( (int) $g['id'] );
		return $did;
	}

	/** Conta i soggiorni e riprende il voto più recente. */
	public static function refresh( int $id ): void {
		global $wpdb;
		$st = self::table( 'guest_stays' );
		$rv = self::table( 'reviews' );
		$s  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) n, MIN(arrival) a, MAX(arrival) z FROM {$st} WHERE guest_id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$v  = $wpdb->get_var( $wpdb->prepare( "SELECT r.score FROM {$rv} r INNER JOIN {$st} s ON s.arrival = r.arrival WHERE s.guest_id = %d AND r.score IS NOT NULL ORDER BY r.arrival DESC LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$d  = array( 'stays' => (int) $s['n'], 'first_stay' => $s['a'], 'last_stay' => $s['z'] );
		if ( null !== $v ) {
			$d['score'] = $v; // Un voto messo a mano resta finché non arriva quello vero.
		}
		$wpdb->update( self::table(), $d, array( 'id' => $id ) );
	}

	/** Chi ha detto sì. La prova resta scritta: quando e come. */
	public static function consent( int $id, bool $yes, string $how ): void {
		global $wpdb;
		$g = self::find( $id );
		if ( ! $g ) {
			return;
		}
		$old = trim( (string) $g['consent_how'] );
		$wpdb->update( self::table(), array( 'consent' => $yes ? 'yes' : 'no', 'consent_at' => Util::now_mysql(), 'consent_how' => ( '' !== $old ? $old . "\n" : '' ) . wp_date( 'Y-m-d H:i' ) . ( $yes ? ' sì: ' : ' no: ' ) . $how ), array( 'id' => $id ) );
	}

	/** Porta in rubrica le prenotazioni già nel plugin, solo soggiorni finiti o in corso. @return array{new:int,updated:int} */
	public static function from_bookings(): array {
		global $wpdb;
		$out = array( 'new' => 0, 'updated' => 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Bookings::table() . " WHERE status = 'confirmed' AND arrival <= %s AND channel <> 'block' AND uid NOT LIKE 'test:%%' ORDER BY arrival", Util::today() ), ARRAY_A ) as $b ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$r = self::put( array( 'name' => trim( $b['first_name'] . ' ' . $b['last_name'] ), 'email' => (string) $b['email'], 'lang' => (string) $b['lang'], 'country' => (string) $b['country'], 'channel' => (string) $b['channel'], 'source' => 'plugin', 'arrival' => (string) $b['arrival'], 'departure' => (string) $b['departure'], 'ref' => (string) $b['channel_ref'] ) );
			if ( isset( $out[ $r ] ) ) {
				++$out[ $r ];
			}
		}
		return $out;
	}

	/** Spunta delle promozioni nel check-in: l'ospite è dentro la sua pagina personale e scrive lui l'email. @param array<string,mixed> $b */
	public static function from_checkin( array $b, string $lang ): void {
		self::put( array( 'name' => trim( $b['first_name'] . ' ' . $b['last_name'] ), 'email' => (string) $b['email'], 'lang' => $lang, 'country' => (string) $b['country'], 'channel' => (string) $b['channel'], 'source' => 'check-in', 'arrival' => (string) $b['arrival'], 'departure' => (string) $b['departure'], 'ref' => (string) $b['channel_ref'] ) );
		$g = self::by_email( self::real_email( (string) $b['email'] ) );
		if ( $g ) {
			self::consent( (int) $g['id'], true, 'spunta nel check-in, prenotazione ' . $b['id'] . '. Testo: ' . Page::t( 'promo', $lang ) );
		}
	}

	/** Iscritti di MailPoet, letti dal database. Chi si era cancellato resta cancellato. @return array{read:int,new:int,list:int,yes:int,no:int,bad:int} */
	public static function from_mailpoet(): array {
		global $wpdb;
		$out = array( 'read' => 0, 'new' => 0, 'list' => 0, 'yes' => 0, 'no' => 0, 'bad' => 0 );
		$t   = $wpdb->prefix . 'mailpoet_subscribers';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) {
			return $out;
		}
		foreach ( (array) $wpdb->get_results( "SELECT email, first_name, last_name, status, source, confirmed_at, created_at FROM {$t} WHERE deleted_at IS NULL AND wp_user_id IS NULL", ARRAY_A ) as $s ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$e = self::real_email( (string) $s['email'] );
			if ( '' === $e ) {
				continue;
			}
			++$out['read'];
			$out['new'] += 'new' === self::put( array( 'email' => $e, 'name' => trim( $s['first_name'] . ' ' . $s['last_name'] ), 'source' => 'mailpoet' ) ) ? 1 : 0;
			$g           = self::by_email( $e );
			// Confermato di persona dal modulo del sito: è un sì. Importato da altri elenchi: era già in lista, ma la prova del sì non c'è.
			$to = match ( (string) $s['status'] ) {
				'unsubscribed'           => 'no',
				'bounced'                => 'bad',
				'subscribed', 'inactive' => 'form' === $s['source'] && $s['confirmed_at'] ? 'yes' : 'list',
				default                  => '',
			};
			if ( '' === $to || ! $g ) {
				continue;
			}
			++$out[ $to ];
			if ( $to === $g['consent'] || 'no' === $g['consent'] || ( 'yes' === $g['consent'] && 'list' === $to ) || ( 'yes' === $g['consent'] && 'no' === $to && ! str_contains( (string) $g['consent_how'], 'MailPoet' ) ) ) {
				continue; // Un sì dato dopo, nel check-in, vale più della vecchia lista.
			}
			$wpdb->update( self::table(), array( 'consent' => $to, 'consent_at' => $s['confirmed_at'] ?: $s['created_at'], 'consent_how' => trim( $g['consent_how'] . "\n" . wp_date( 'Y-m-d H:i' ) . ' da MailPoet: stato ' . $s['status'] . ', origine ' . $s['source'] . ', dal ' . $s['created_at'] ) ), array( 'id' => $g['id'] ) );
		}
		return $out;
	}

	/** Condizione unica per chi può ricevere un'offerta. */
	private static function who( float $min, bool $reviewed, bool $list ): string {
		global $wpdb;
		return $wpdb->prepare( ( $list ? "consent IN ('yes', 'list')" : "consent = 'yes'" ) . " AND email IS NOT NULL AND email <> '' AND " . ( $reviewed ? 'score >= %f' : '(score IS NULL OR score >= %f)' ), $min ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @return int[] */
	public static function sendable( float $min, bool $reviewed, bool $list = false ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . self::table() . ' WHERE ' . self::who( $min, $reviewed, $list ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return array<string,int> */
	public static function counts(): array {
		global $wpdb;
		$r = $wpdb->get_row( "SELECT COUNT(*) tot, SUM(email IS NOT NULL AND email <> '') mail, SUM(consent = 'yes') yes, SUM(consent = 'no') no, SUM(consent = 'list') list, SUM(score >= 9) happy, SUM(score < 8) low, SUM(stays > 1) back FROM " . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return array_map( 'intval', (array) $r );
	}

	/** @return array<int,array<string,mixed>> */
	public static function search( string $q, string $filter, int $page, int $per = 50 ): array {
		global $wpdb;
		$w = array( 'yes' => "consent = 'yes'", 'list' => "consent = 'list'", 'mail' => "email <> ''", 'happy' => 'score >= 9', 'low' => 'score < 8', 'back' => 'stays > 1' )[ $filter ] ?? '1=1';
		$l = '%' . $wpdb->esc_like( $q ) . '%';
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE {$w} AND (name LIKE %s OR email LIKE %s) ORDER BY last_stay DESC, id DESC LIMIT %d OFFSET %d", $l, $l, $per, max( 0, $page - 1 ) * $per ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
