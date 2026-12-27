<?php
namespace CVM\Mail;

use CVM\Direct\Smtp;
use CVM\Installer;
use CVM\Log;
use CVM\Messages\Service;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Le caselle email dentro Messaggi: si leggono ogni 5 minuti e si risponde da qui.
 * Chi scrive dall'indirizzo di una prenotazione diretta finisce nella conversazione di quella prenotazione.
 */
final class Box {

	public const SECOND = 'cvm_mail2';
	public const SECRET = 'mail2_password';
	private const STATE = 'cvm_mail_state';

	public static function init(): void {
		add_action( 'cvm_sync_tick', array( self::class, 'tick' ), 25 );
		add_action( 'admin_post_cvm_mail2_save', array( self::class, 'save' ) );
		add_action( 'admin_post_cvm_mail_file', array( self::class, 'file' ) );
		add_action( 'cvm_daily_tasks', array( self::class, 'prune' ), 35 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function table(): string {
		return Installer::table( 'mail' );
	}

	public static function create_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  box varchar(10) NOT NULL,
  dedupe varchar(80) NOT NULL,
  uid bigint(20) unsigned NOT NULL DEFAULT 0,
  other varchar(190) NOT NULL,
  name varchar(190) NOT NULL DEFAULT '',
  direction varchar(5) NOT NULL DEFAULT 'in',
  subject varchar(255) NOT NULL DEFAULT '',
  msgid varchar(255) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  files text NULL,
  is_read tinyint(1) NOT NULL DEFAULT 0,
  booking_id bigint(20) unsigned NOT NULL DEFAULT 0,
  moved tinyint(1) NOT NULL DEFAULT 0,
  message_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY thread (box,other),
  KEY message_at (message_at)
) {$wpdb->get_charset_collate()};"
		);
	}

	/* ---------- Caselle ---------- */

	/** @return array<string,array{user:string,pass:string}> */
	public static function boxes(): array {
		$o = array();
		if ( Smtp::on() ) {
			$o['main'] = array( 'user' => (string) Smtp::data()['user'], 'pass' => Secrets::get( Smtp::SECRET ) );
			$u         = (string) get_option( self::SECOND, '' );
			if ( '' !== $u && Secrets::has( self::SECRET ) ) {
				$o['info'] = array( 'user' => $u, 'pass' => Secrets::get( self::SECRET ) );
			}
		}
		return $o;
	}

	private static function open( array $c ): Imap {
		$h = (string) preg_replace( '/^smtps?\./', 'smtps.aruba.it' === Smtp::data()['host'] ? 'imaps.' : 'imap.', (string) Smtp::data()['host'] );
		return new Imap( (string) apply_filters( 'cvm_imap_server', "ssl://{$h}:993" ), $c['user'], $c['pass'] );
	}

	/* ---------- Lettura ---------- */

	public static function tick(): void {
		if ( get_transient( 'cvm_mail_lock' ) ) {
			return;
		}
		set_transient( 'cvm_mail_lock', 1, 4 * MINUTE_IN_SECONDS );
		try {
			self::pull();
		} finally {
			delete_transient( 'cvm_mail_lock' );
		}
	}

	/** @return array{new:int,error:string} */
	public static function pull(): array {
		$out = array( 'new' => 0, 'error' => '' );
		$st  = (array) get_option( self::STATE, array() );
		foreach ( self::boxes() as $k => $c ) {
			$s = (array) ( $st[ $k ] ?? array() );
			try {
				$i     = self::open( $c );
				$v     = $i->inbox();
				$first = ( $s['user'] ?? '' ) !== $c['user'] || (int) ( $s['v'] ?? 0 ) !== $v;
				$last  = $first ? 0 : (int) ( $s['last'] ?? 0 );
				$ids   = $first ? array_slice( $i->search( 'SINCE ' . gmdate( 'j-M-Y', time() - 30 * DAY_IN_SECONDS ) ), -40 ) : array_filter( $i->search( 'UID ' . ( $last + 1 ) . ':*' ), static fn( $u ) => $u > $last );
				foreach ( array_slice( $ids, 0, 40 ) as $u ) {
					$out['new'] += self::take( $k, $c['user'], $v, $u, Mime::parse( $i->get( $u, 400000 ) ), $first ) ? 1 : 0;
					$last        = max( $last, $u );
				}
				$i->close();
				$s = array( 'user' => $c['user'], 'v' => $v, 'last' => $last, 'at' => Util::now_mysql(), 'error' => '' );
			} catch ( \Throwable $e ) {
				if ( ( $s['error'] ?? '' ) !== $e->getMessage() ) {
					Log::warning( 'messages', "Posta di {$c['user']} non letta: " . $e->getMessage() );
				}
				$s['error']   = $e->getMessage();
				$out['error'] = $c['user'] . ': ' . $e->getMessage();
			}
			$st[ $k ] = $s;
			update_option( self::STATE, $st, false );
		}
		return $out;
	}

	/** @param array<string,mixed> $m */
	private static function take( string $box, string $me, int $v, int $uid, array $m, bool $first ): bool {
		global $wpdb;
		$other = is_email( $m['reply'] ) ? $m['reply'] : $m['from'];
		if ( ! is_email( $other ) || strtolower( $me ) === $m['from'] ) {
			return false;
		}
		$b    = $m['auto'] ? null : self::booking( $m['from'] );
		$move = $b && ! $first && 'email' === Service::route( $b );
		$prev = $wpdb->suppress_errors( true );
		$ok   = $wpdb->insert(
			self::table(),
			array(
				'box'        => $box,
				'dedupe'     => substr( md5( strtolower( $me ) ), 0, 12 ) . ":{$v}:{$uid}",
				'uid'        => $uid,
				'other'      => substr( $other, 0, 190 ),
				'name'       => $m['from_name'],
				'subject'    => $m['subject'],
				'msgid'      => $m['msgid'],
				'body'       => $m['body'],
				'files'      => wp_json_encode( array_column( $m['files'], 'name' ), JSON_UNESCAPED_UNICODE ),
				'is_read'    => $first || $move ? 1 : 0,
				'booking_id' => $b ? (int) $b['id'] : 0,
				'moved'      => $move ? 1 : 0,
				'message_at' => Util::ts_to_mysql( $m['time'] ),
			)
		);
		$id = (int) $wpdb->insert_id;
		$wpdb->suppress_errors( $prev );
		if ( ! $ok ) {
			return false;
		}
		$text = Mime::fresh( $m['body'] );
		if ( $move ) {
			$say = $text . ( $m['files'] ? "\n\nAllegati: " . implode( ', ', array_column( $m['files'], 'name' ) ) . ' (nella casella email)' : '' );
			if ( Messages::insert( array( 'booking_id' => (int) $b['id'], 'dedupe' => "mail:{$id}", 'direction' => 'guest', 'via' => 'email', 'body' => $say, 'status' => 'received', 'message_at' => Util::ts_to_mysql( $m['time'] ) ) ) ) {
				do_action( 'cvm_message_received', $b, $text );
			}
		} elseif ( ! $first && ! $m['auto'] ) {
			do_action( 'cvm_mail_received', $id, '' !== $m['from_name'] ? $m['from_name'] : $other, $m['subject'], $text );
		}
		return true;
	}

	/** La prenotazione più vicina di chi scrive da questo indirizzo. @return array<string,mixed>|null */
	private static function booking( string $mail ): ?array {
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Bookings::table() . " WHERE email = %s AND status = 'confirmed' ORDER BY (departure >= %s) DESC, ABS(DATEDIFF(arrival, %s)) ASC LIMIT 1", $mail, Util::today(), Util::today() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $id ? Bookings::find( $id ) : null;
	}

	/* ---------- Conversazioni ---------- */

	/** @return array<int,array<string,mixed>> l'ultima email di ogni conversazione */
	public static function threads( int $limit = 60 ): array {
		global $wpdb;
		$t = self::table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.*, x.unread, x.who FROM {$t} m INNER JOIN (SELECT box, other, MAX(id) AS last, MAX(name) AS who, SUM(direction = 'in' AND is_read = 0) AS unread FROM {$t} WHERE moved = 0 GROUP BY box, other) x ON x.last = m.id ORDER BY m.message_at DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @return array<string,mixed>|null */
	public static function find( int $id ): ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @param array<string,mixed> $m @return array<int,array<string,mixed>> */
	public static function flow( array $m ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE box = %s AND other = %s AND moved = 0 ORDER BY message_at ASC, id ASC', $m['box'], $m['other'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function unread(): int {
		global $wpdb;
		return Smtp::on() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE direction = 'in' AND is_read = 0 AND moved = 0" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** @param array<string,mixed> $m */
	public static function mark_read( array $m ): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT uid FROM ' . self::table() . " WHERE box = %s AND other = %s AND direction = 'in' AND is_read = 0 AND uid > 0", $m['box'], $m['other'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $ids ) {
			return;
		}
		$wpdb->update( self::table(), array( 'is_read' => 1 ), array( 'box' => $m['box'], 'other' => $m['other'] ) );
		$c = self::boxes()[ $m['box'] ] ?? null;
		if ( $c ) {
			try {
				$i = self::open( $c );
				$i->inbox();
				$i->seen( array_map( 'intval', $ids ) );
				$i->close();
			} catch ( \Throwable $e ) {
				unset( $e ); // Sulla casella resta da leggere: qui no.
			}
		}
	}

	/** Oggetto e riferimento dell'ultima email di chi ha prenotato, per rispondere nella stessa conversazione. @return array{0:string,1:string} */
	public static function last_of( int $booking_id ): array {
		global $wpdb;
		$m = $wpdb->get_row( $wpdb->prepare( 'SELECT subject, msgid FROM ' . self::table() . ' WHERE booking_id = %d AND moved = 1 ORDER BY id DESC LIMIT 1', $booking_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $m ? array( self::re( (string) $m['subject'] ), (string) $m['msgid'] ) : array( '', '' );
	}

	private static function re( string $s ): string {
		return preg_match( '/^\s*(re|r|aw|sv|antw)\s*:/i', $s ) ? $s : 'Re: ' . ( '' !== $s ? $s : (string) Settings::get( 'property.name', 'Casa Volterra' ) );
	}

	/* ---------- Invio ---------- */

	/** @return array{ok:bool,error:string,id:int} */
	public static function send( string $box, string $to, string $subject, string $body, string $msgid = '', int $booking = 0 ): array {
		global $wpdb;
		$c = self::boxes()[ $box ] ?? null;
		if ( ! $c || ! is_email( $to ) ) {
			return array( 'ok' => false, 'error' => ! $c ? 'Questa casella non è collegata.' : 'Controlla l\'indirizzo email.', 'id' => 0 );
		}
		$head = array( 'Content-Type: text/html; charset=UTF-8', 'From: ' . str_replace( array( "\r", "\n", '"', '<', '>' ), '', (string) Settings::get( 'property.name', 'Casa Volterra' ) ) . ' <' . $c['user'] . '>' );
		if ( '' !== $msgid ) {
			$head[] = 'In-Reply-To: ' . $msgid;
			$head[] = 'References: ' . $msgid;
		}
		$html = '<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55">' . nl2br( make_clickable( esc_html( $body ) ) ) . '</div>';
		$raw  = '';
		$err  = '';
		$text = static function ( $p ) use ( $body ): void {
			$p->AltBody = $body; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		$fail = static function ( $e ) use ( &$err ): void {
			$err = wp_strip_all_tags( $e->get_error_message() );
		};
		add_action( 'phpmailer_init', $text );
		add_action( 'wp_mail_failed', $fail );
		$ok = Smtp::using( $c, static function () use ( $to, $subject, $html, $head, &$raw ): bool {
			$r   = wp_mail( $to, $subject, $html, $head );
			$raw = $r && isset( $GLOBALS['phpmailer'] ) ? (string) $GLOBALS['phpmailer']->getSentMIMEMessage() : '';
			return (bool) $r;
		} );
		remove_action( 'phpmailer_init', $text );
		remove_action( 'wp_mail_failed', $fail );
		if ( ! $ok ) {
			return array( 'ok' => false, 'error' => 'Email non partita. ' . $err, 'id' => 0 );
		}
		$wpdb->insert( self::table(), array( 'box' => $box, 'dedupe' => 'out:' . Util::uuid4(), 'other' => strtolower( $to ), 'direction' => 'out', 'subject' => mb_substr( $subject, 0, 250 ), 'body' => $body, 'is_read' => 1, 'booking_id' => $booking, 'message_at' => Util::now_mysql() ) );
		$id = (int) $wpdb->insert_id;
		try { // La copia in "Inviati" fa vedere la risposta anche da webmail e telefono.
			$i = self::open( $c );
			$i->sent( $raw );
			$i->close();
		} catch ( \Throwable $e ) {
			Log::warning( 'messages', 'Email inviata, ma senza copia nella posta inviata: ' . $e->getMessage() );
		}
		return array( 'ok' => true, 'error' => '', 'id' => $id );
	}

	/* ---------- Comandi ---------- */

	public static function routes(): void {
		$can = static fn(): bool => current_user_can( Installer::CAP_MANAGE );
		register_rest_route( 'cvm/v1', '/admin/mail/(?P<id>\d+)', array( 'methods' => 'POST', 'callback' => array( self::class, 'reply' ), 'permission_callback' => $can ) );
		register_rest_route( 'cvm/v1', '/admin/mail/new', array( 'methods' => 'POST', 'callback' => array( self::class, 'write' ), 'permission_callback' => $can ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	private static function answer( array $r ) {
		return $r['ok'] ? new \WP_REST_Response( array( 'ok' => true, 'message' => 'Email inviata.', 'id' => $r['id'] ) ) : new \WP_Error( 'cvm_error', $r['error'], array( 'status' => 502 ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function reply( \WP_REST_Request $q ) {
		$m    = self::find( (int) $q['id'] );
		$body = trim( sanitize_textarea_field( (string) $q->get_param( 'body' ) ) );
		if ( ! $m || '' === $body || mb_strlen( $body ) > 20000 ) {
			return new \WP_Error( 'cvm_error', $m ? 'Scrivi prima la risposta.' : 'Conversazione non trovata.', array( 'status' => 400 ) );
		}
		$last = $m;
		foreach ( self::flow( $m ) as $x ) {
			$last = 'in' === $x['direction'] ? $x : $last;
		}
		return self::answer( self::send( (string) $m['box'], (string) $m['other'], self::re( (string) $last['subject'] ), $body, (string) $last['msgid'], (int) $m['booking_id'] ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function write( \WP_REST_Request $q ) {
		$to   = sanitize_email( (string) $q->get_param( 'to' ) );
		$sub  = trim( sanitize_text_field( (string) $q->get_param( 'subject' ) ) );
		$body = trim( sanitize_textarea_field( (string) $q->get_param( 'body' ) ) );
		if ( ! is_email( $to ) || '' === $sub || '' === $body || mb_strlen( $body ) > 20000 ) {
			return new \WP_Error( 'cvm_error', 'Servono un indirizzo valido, l\'oggetto e il testo.', array( 'status' => 400 ) );
		}
		return self::answer( self::send( sanitize_key( (string) $q->get_param( 'box' ) ), $to, $sub, $body ) );
	}

	/** Allegato, letto al momento dalla casella: qui non se ne tiene copia. */
	public static function file(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		$id = (int) ( $_GET['id'] ?? 0 );
		$n  = (int) ( $_GET['n'] ?? 0 );
		check_admin_referer( 'cvm_mail_file_' . $id );
		$m = self::find( $id );
		$c = $m ? self::boxes()[ $m['box'] ] ?? null : null;
		try {
			if ( ! $c || ! $m['uid'] ) {
				throw new \RuntimeException( 'Casella non collegata.' );
			}
			$i = self::open( $c );
			if ( (int) explode( ':', (string) $m['dedupe'] )[1] !== $i->inbox() ) {
				throw new \RuntimeException( 'L\'email non è più nella casella.' );
			}
			$f = Mime::parse( $i->get( (int) $m['uid'] ) )['files'][ $n ] ?? null;
			$i->close();
			if ( ! $f ) {
				throw new \RuntimeException( 'L\'email non è più nella casella.' );
			}
		} catch ( \Throwable $e ) {
			wp_die( esc_html( 'Allegato non disponibile. ' . $e->getMessage() ), '', array( 'response' => 502, 'back_link' => true ) );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $f['name'] ) . '"' );
		header( 'Content-Length: ' . strlen( $f['data'] ) );
		echo $f['data']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function save(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_mail2' );
		$back = static function ( string $r ): void {
			set_transient( 'cvm_mail2_msg_' . get_current_user_id(), $r, 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=cvm-direct&tab=email#seconda' ) );
			exit;
		};
		$u = sanitize_email( wp_unslash( $_POST['user'] ?? '' ) );
		$p = (string) wp_unslash( $_POST['pass'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$p = '' !== $p ? $p : Secrets::get( self::SECRET );
		if ( ! empty( $_POST['off'] ) ) {
			delete_option( self::SECOND );
			Secrets::set( self::SECRET, '' );
			$back( 'ok:Scollegata. Le email già lette restano.' );
		}
		if ( ! is_email( $u ) || '' === $p || 0 === strcasecmp( $u, (string) Smtp::data()['user'] ) ) {
			$back( 'no:Servono un\'altra casella e la sua password.' );
		}
		try {
			self::open( array( 'user' => $u, 'pass' => $p ) )->close();
		} catch ( \Throwable $e ) {
			$back( 'no:Accesso non riuscito. ' . $e->getMessage() );
		}
		update_option( self::SECOND, $u, true );
		Secrets::set( self::SECRET, $p );
		self::pull();
		$back( 'ok:Collegata: le email di ' . $u . ' compaiono in Messaggi.' );
	}

	public static function card(): void {
		if ( ! Smtp::on() ) {
			return;
		}
		$k = 'cvm_mail2_msg_' . get_current_user_id();
		$r = (string) get_transient( $k );
		delete_transient( $k );
		$u  = (string) get_option( self::SECOND, '' );
		$st = (array) get_option( self::STATE, array() );
		echo '<section class="cvm-card cvm-section" id="seconda"><h2>Le email dentro Messaggi</h2>';
		if ( '' !== $r ) {
			echo '<div class="notice notice-' . ( str_starts_with( $r, 'ok:' ) ? 'success' : 'error' ) . ' inline"><p>' . esc_html( substr( $r, 3 ) ) . '</p></div>';
		}
		echo '<ul>';
		foreach ( self::boxes() as $b => $c ) {
			$s = (array) ( $st[ $b ] ?? array() );
			echo '<li>' . ( ! empty( $s['error'] ) ? '✗ ' . esc_html( $c['user'] . ': ' . $s['error'] ) : '✓ ' . esc_html( $c['user'] ) . ( ! empty( $s['at'] ) ? ', letta ' . esc_html( \CVM\Admin\Admin::format_dt( (string) $s['at'] ) ) : ', si legge entro 5 minuti' ) ) . '</li>';
		}
		echo '</ul><p>Puoi aggiungere una seconda casella, per esempio quella da cui scrivi tu.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_mail2_save">';
		wp_nonce_field( 'cvm_mail2' );
		echo '<p><label><strong>Seconda casella</strong><br><input type="email" class="regular-text" name="user" required value="' . esc_attr( '' !== $u ? $u : (string) Settings::get( 'property.owner_email', '' ) ) . '"></label></p><p><label><strong>Password della seconda casella</strong><br><input type="password" class="regular-text" name="pass" autocomplete="new-password" placeholder="' . esc_attr( '' !== $u ? 'Salvata: scrivi solo per cambiarla' : '' ) . '"></label></p><p><button class="button button-primary">' . ( '' !== $u ? 'Salva' : 'Collega' ) . '</button>' . ( '' !== $u ? ' <button class="button" name="off" value="1" formnovalidate>Scollega</button>' : '' ) . '</p></form></section>';
	}

	public static function prune(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE message_at < %s', Util::ts_to_mysql( time() - max( 1, (int) Settings::get( 'messages.retention_months', 24 ) ) * 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}
}
