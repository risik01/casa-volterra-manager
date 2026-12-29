<?php
namespace CVM\App;

use CVM\Channels;
use CVM\Messages\Assistant;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** App per il telefono: pagina a tutto schermo installabile, con notifiche. Usa le stesse regole dell'area admin. */
final class Module {

	public const EVENTS = array(
		'message'   => 'Messaggi degli ospiti e domande dalla chat',
		'created'   => 'Nuove prenotazioni',
		'updated'   => 'Prenotazioni modificate',
		'cancelled' => 'Prenotazioni cancellate',
		'checkin'   => 'Check-in compilato e tassa pagata',
		'review'    => 'Documenti da accettare',
		'late'      => 'Ospite in arrivo che non ha finito il check-in',
		'sent'      => 'Schedina e dati al Comune inviati',
		'prices'    => 'Prezzi cambiati o da approvare',
		'rating'    => 'Nuove recensioni',
		'alert'     => 'Problemi con Polizia, Comune o sicurezza',
		'clean'     => 'Pulizia finita',
		'today'     => 'Riepilogo del mattino, se arriva o parte qualcuno',
	);

	public const TABS  = array( 'calendario' => 'Calendario', 'messaggi' => 'Messaggi', 'statistiche' => 'Statistiche', 'ospiti' => 'Ospiti', 'pulizie' => 'Pulizie', 'prezzi' => 'Prezzi' );
	public const HOME  = array( 'todo' => 'Da fare', 'house' => 'Chi è in casa', 'next' => 'Prossimi arrivi', 'clean' => 'Pulizie', 'month' => 'Il mese in numeri', 'prices' => 'Prezzi' );
	public const GUEST = array( 'steps' => 'Che cosa manca', 'stay' => 'Soggiorno e contatti', 'money' => 'Importi', 'who' => 'Chi è (Genius, volte già stato qui, Booking)', 'people' => 'Persone e documenti', 'notes' => 'Note' );

	/** Avvisi nuovi: chi aveva già scelto i suoi li trova accesi. */
	public static function migrate(): void {
		Settings::update( array( 'app' => array( 'events' => array_values( array_unique( array_merge( (array) Settings::get( 'app.events', array_keys( self::EVENTS ) ), array( 'checkin', 'late', 'sent', 'prices', 'rating' ) ) ) ) ) ) );
	}

	/** Avviso delle recensioni, nato dopo: acceso per chi aveva già scelto i suoi, senza toccare gli altri. */
	public static function migrate_rating(): void {
		$chosen = Settings::get( 'app.events', null );
		if ( is_array( $chosen ) && ! in_array( 'rating', $chosen, true ) ) {
			Settings::update( array( 'app' => array( 'events' => array_values( array_merge( $chosen, array( 'rating' ) ) ) ) ) );
		}
	}

	/** Gli avvisi scelti, nell'ordine di partenza. @return string[] */
	public static function tabs(): array {
		return array_slice( array_values( array_intersect( (array) Settings::get( 'app.tabs', array() ), array_keys( self::TABS ) ) ), 0, 3 );
	}

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		return array(
			'app.events'  => array( 'type' => 'multi', 'default' => array_keys( self::EVENTS ), 'options' => self::EVENTS, 'label' => 'Avvisami per' ),
			'app.tabs'    => array( 'type' => 'multi', 'default' => array( 'calendario', 'messaggi', 'statistiche' ), 'options' => self::TABS, 'label' => 'Pulsanti in basso', 'help' => 'Oggi e Altro ci sono sempre. Gli altri sono al massimo tre: i primi che scegli. Quello che non sta in basso resta in Altro.' ),
			'app.home'    => array( 'type' => 'multi', 'default' => array_keys( self::HOME ), 'options' => self::HOME, 'label' => 'Che cosa vedi in Oggi' ),
			'app.guest'   => array( 'type' => 'multi', 'default' => array_keys( self::GUEST ), 'options' => self::GUEST, 'label' => 'Che cosa vedi nella scheda dell\'ospite' ),
			'app.private' => array( 'type' => 'bool', 'default' => false, 'label' => 'Nascondi nomi e testi nelle notifiche', 'help' => 'Sulla schermata bloccata si legge solo che c\'è una novità.' ),
		);
	}

	public static function init(): void {
		add_action( 'template_redirect', array( Page::class, 'maybe_render' ), 0 );
		add_action( 'login_footer', array( Page::class, 'remember' ) );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'cvm_tick', array( Push::class, 'retry' ) );
		add_action( 'cvm_tick', array( Push::class, 'watch' ), 30 );
		add_action( 'cvm_daily', array( self::class, 'morning' ), 20 );
		add_action( 'cvm_message_received', array( self::class, 'message' ), 20, 2 );
		add_action( 'cvm_mail_received', static fn( int $id, string $who, string $sub, string $text ) => self::push( 'message', $who . ' · email', $sub . "\n" . mb_substr( $text, 0, 220 ), '#/messaggi/m' . $id, 'mail-' . $id, Assistant::urgent( $text ) ), 10, 4 );
		add_action( 'cvm_assistant_ready', array( self::class, 'draft' ), 10, 2 );
		add_action( 'cvm_chat_handoff', array( self::class, 'chat' ), 10, 4 );
		add_action( 'cvm_checkin_review', array( self::class, 'review' ) );
		add_action( 'cvm_checkin_submitted', array( self::class, 'compiled' ), 10, 2 );
		add_action( 'cvm_checkin_paid', static fn( array $b, float $eur ) => self::push( 'checkin', 'Tassa di soggiorno pagata', self::name( $b ) . ', ' . Util::money( $eur ), '#/ospiti/' . (int) $b['id'], 'tax-' . (int) $b['id'] ), 10, 2 );
		add_action( 'cvm_office', array( self::class, 'office' ), 10, 4 );
		add_action( 'cvm_prices', array( self::class, 'prices' ), 10, 2 );
		add_action( 'cvm_review_received', array( self::class, 'rating' ) );
		add_action( 'cvm_cleaning_done', static fn( string $day, string $who ) => self::push( 'clean', 'Pulizia fatta', "{$day}, {$who}", '#/pulizie', 'clean-done' ), 10, 2 );
		add_action( 'cvm_cleaning_issue', static fn( string $day, string $who, string $what ) => self::push( 'alert', 'Problema segnalato dalle pulizie', "{$day}, {$who}: {$what}", '#/pulizie', 'clean-issue' ), 10, 3 );
		add_action( 'cvm_notice', array( self::class, 'notice' ), 10, 3 );
		foreach ( array( 'created', 'updated', 'cancelled' ) as $k ) {
			add_action( "cvm_booking_{$k}", static fn( $b, $before = null ) => self::booking( $k, (array) $b, is_array( $before ) ? $before : null ), 20, 2 );
		}
		add_action(
			'cvm_imported',
			static function ( array $news ): void {
				foreach ( $news as $r ) {
					self::booking( $r['change'], (array) $r['after'], $r['before'] );
				}
			}
		);
	}

	public static function url( string $hash = '' ): string {
		return home_url( '/?cvm_app=1' ) . $hash;
	}

	/** Cose che aspettano te: è il numero sull'icona. */
	public static function count(): int {
		$c = Modules::enabled( 'messages' ) ? Messages::counts() : array( 'unread' => 0, 'draft' => 0, 'failed' => 0 );
		return ( Modules::enabled( 'messages' ) ? \CVM\Mail\Box::unread() : 0 ) + $c['unread'] + $c['draft'] + $c['failed'] + count( Rest::to_review() );
	}

	private static function push( string $event, string $title, string $body, string $hash, string $tag, bool $urgent = false ): void {
		if ( ! $urgent && ! in_array( $event, (array) Settings::get( 'app.events', array_keys( self::EVENTS ) ), true ) ) {
			return;
		}
		if ( Settings::get( 'app.private', false ) ) {
			$title = $urgent ? 'Serve subito la tua attenzione' : 'Casa Volterra';
			$body  = array( 'message' => 'Nuovo messaggio da un ospite', 'created' => 'Nuova prenotazione', 'updated' => 'Prenotazione modificata', 'cancelled' => 'Prenotazione cancellata', 'review' => 'Documenti da accettare', 'today' => 'Il programma di oggi', 'clean' => 'Pulizia fatta', 'checkin' => 'Un ospite ha compilato il check-in', 'late' => 'Un ospite non ha finito il check-in', 'sent' => 'Invio riuscito', 'prices' => 'Novità sui prezzi', 'rating' => 'Nuova recensione' )[ $event ] ?? 'C\'è qualcosa da controllare';
		}
		Push::queue( array( 'title' => $title, 'body' => $body, 'url' => self::url( $hash ), 'tag' => $tag, 'urgent' => $urgent ) );
	}

	/** @param array<string,mixed> $b */
	public static function name( array $b ): string {
		return trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite';
	}

	/** @param array<string,mixed> $b */
	public static function dates( array $b ): string {
		// Sul telefono lo spazio è poco: l'anno solo quando non è questo.
		$f = static fn( string $d ): string => wp_date( substr( $d, 0, 4 ) === substr( Util::today(), 0, 4 ) ? 'j M' : 'j M Y', (int) strtotime( $d . ' 12:00 UTC' ) );
		$a = (string) $b['arrival'];
		$z = (string) $b['departure'];
		return ( substr( $a, 0, 7 ) === substr( $z, 0, 7 ) ? (int) substr( $a, 8 ) : $f( $a ) ) . ' → ' . $f( $z );
	}

	/** @param array<string,mixed> $b */
	public static function message( array $b, string $body = '' ): void {
		$u = Assistant::urgent( $body );
		self::push( 'message', ( $u ? '⚠️ ' : '' ) . self::name( $b ) . ' · ' . Channels::label( (string) $b['channel'] ), mb_substr( $body, 0, 300 ), '#/messaggi/' . (int) $b['id'], 'msg-' . (int) $b['id'], $u );
	}

	/** Stesso argomento del messaggio: al telefono ne arriva una sola. @param array<string,mixed> $b @param array<string,mixed> $r */
	public static function draft( array $b, array $r ): void {
		$last = '';
		foreach ( Messages::for_booking( (int) $b['id'] ) as $m ) {
			$last = 'guest' === $m['direction'] ? (string) $m['body'] : $last;
		}
		$say = array( 'reply' => empty( $r['sent'] ) ? 'Bozza pronta da approvare.' : 'L\'assistente ha risposto.', 'owner' => 'Decidi tu: ' . $r['reason'], 'none' => 'Non serve rispondere.' )[ $r['action'] ];
		self::push( 'message', ( $r['urgent'] ? '⚠️ ' : '' ) . self::name( $b ) . ' · ' . Channels::label( (string) $b['channel'] ), mb_substr( $last, 0, 220 ) . "\n" . $say, '#/messaggi/' . (int) $b['id'], 'msg-' . (int) $b['id'], (bool) $r['urgent'] );
	}

	/** Domanda che la chat della guida passa a te. @param array<string,mixed> $b */
	public static function chat( array $b, string $text, string $why, bool $urgent ): void {
		self::push( 'message', ( $urgent ? '⚠️ ' : '' ) . self::name( $b ) . ' · chat della guida', mb_substr( $text, 0, 220 ) . "\n" . $why, '#/chat/' . (int) $b['id'], 'chat-' . (int) $b['id'], $urgent );
	}

	/** @param array<string,mixed> $b */
	public static function review( array $b ): void {
		self::push( 'review', 'Documenti da accettare', self::name( $b ) . ', ' . self::dates( $b ), '#/ospiti/' . (int) $b['id'], 'doc-' . (int) $b['id'] );
	}

	/** @param array<string,mixed> $b */
	public static function compiled( array $b, int $people ): void {
		$s    = \CVM\Checkin\Service::state( $b );
		$miss = array_filter( array( $s['docs'] ? '' : 'foto del documento', $s['left'] >= 0.01 ? 'tassa di ' . Util::money( $s['left'] ) : '', $s['contract'] ? '' : 'contratto' ) );
		self::push( 'checkin', 'Check-in compilato', self::name( $b ) . ', ' . self::dates( $b ) . "\n" . $people . ( 1 === $people ? ' persona' : ' persone' ) . ( $miss ? '. Manca: ' . implode( ', ', $miss ) : '. Non manca niente' ), '#/ospiti/' . (int) $b['id'], 'doc-' . (int) $b['id'] );
	}

	/** Esito di un invio a Polizia o Comune. */
	public static function office( string $where, array $b, bool $ok, string $note ): void {
		if ( ! $ok ) {
			$k = 'cvm_office_' . md5( $where . $b['id'] . $note );
			if ( get_transient( $k ) ) {
				return; // Si riprova ogni tre ore: lo stesso errore si dice due volte al giorno.
			}
			set_transient( $k, 1, 12 * HOUR_IN_SECONDS );
		}
		self::push( $ok ? 'sent' : 'alert', $ok ? "Inviato: {$where}" : "Non inviato: {$where}", self::name( $b ) . ', ' . self::dates( $b ) . "\n" . mb_substr( $note, 0, 200 ), '#/ospiti/' . (int) $b['id'], 'office-' . md5( $where . $b['id'] ) );
	}

	/** Una recensione appena arrivata da un portale. @param array<string,mixed> $r */
	public static function rating( array $r ): void {
		$score = null === ( $r['score'] ?? null ) ? '' : rtrim( rtrim( number_format( (float) $r['score'], 1, ',', '' ), '0' ), ',' );
		$low   = '' !== $score && (float) $r['score'] < 8;
		$who   = (string) ( ( $r['guest'] ?? '' ) ?: ( ( $r['name'] ?? '' ) ?: 'Un ospite' ) );
		$text  = trim( (string) ( $r['title'] ?? '' ) . "\n" . (string) ( $r['good'] ?? '' ) . ( ! empty( $r['bad'] ) ? "\nDa migliorare: " . $r['bad'] : '' ) );
		self::push( 'rating', ( $low ? '⚠️ ' : '' ) . 'Nuova recensione' . ( '' !== $score ? ': ' . $score : '' ) . ' · ' . Channels::label( (string) $r['channel'] ), $who . ( '' !== $text ? "\n" . mb_substr( $text, 0, 260 ) : '' ), '#/recensioni', 'rating-' . md5( (string) $r['channel'] . ( $r['ext_id'] ?? '' ) ) );
	}

	/** Dopo il calcolo della notte. */
	public static function prices( int $applied, int $wait ): void {
		$n   = static fn( int $x ): string => 1 === $x ? 'una notte' : $x . ' notti';
		$say = array_filter( array( $applied ? 'Aggiornato da solo il prezzo di ' . $n( $applied ) . '.' : '', $wait ? 'Aspettano il tuo sì: ' . $n( $wait ) . '.' : '' ) );
		if ( ! $applied && (int) get_option( 'cvm_prices_told', -1 ) === $wait ) {
			return; // Le stesse proposte di ieri: già detto.
		}
		update_option( 'cvm_prices_told', $wait, false );
		if ( $say ) {
			self::push( 'prices', $wait ? 'Prezzi da approvare' : 'Prezzi aggiornati', implode( ' ', $say ), '#/prezzi', 'prices' );
		}
	}

	/** Chi arriva entro due giorni e non ha finito. */
	private static function late(): void {
		if ( ! Modules::enabled( 'checkin' ) || ! \CVM\GoLive::live() ) {
			return;
		}
		$t = Util::today();
		foreach ( Bookings::dedupe( Bookings::in_range( $t, Util::add_days( $t, 3 ) ) ) as $b ) {
			if ( 'confirmed' !== $b['status'] || $b['arrival'] < $t || str_starts_with( (string) $b['uid'], 'test:' ) || \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) || \CVM\Checkin\Service::state( $b )['review'] ) {
				continue;
			}
			$d = Util::nights( $t, (string) $b['arrival'] );
			self::push( 'late', 0 === $d ? 'Arriva oggi senza check-in' : ( 1 === $d ? 'Arriva domani senza check-in' : 'Arriva tra due giorni senza check-in' ), self::name( $b ) . "\nManca: " . implode( ', ', array_map( static fn( $x ) => mb_strtolower( $x['text'] ), array_filter( Todo::of( $b ), static fn( $x ) => 'ospite' === $x['who'] ) ) ), '#/ospiti/' . (int) $b['id'], 'late-' . (int) $b['id'] );
		}
	}

	/** @param array<string,mixed> $b @param array<string,mixed>|null $before */
	public static function booking( string $change, array $b, ?array $before = null ): void {
		if ( 'block' === ( $b['status'] ?? '' ) || 'block' === ( $b['channel'] ?? '' ) || str_starts_with( (string) ( $b['uid'] ?? '' ), 'test:' ) || (string) ( $b['departure'] ?? '' ) < Util::today() ) {
			return;
		}
		// La stessa prenotazione può arrivare da due collegamenti, per esempio Smoobu e Beds24 durante il passaggio.
		$key = 'cvm_seen_' . md5( $change . $b['arrival'] . $b['departure'] . $b['channel'] . ( 'updated' === $change ? $b['updated_at'] ?? '' : '' ) );
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, 'created' === $change ? 7 * DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS );
		$title = array( 'created' => 'confirmed' === $b['status'] ? 'Nuova prenotazione' : 'Nuova richiesta', 'updated' => 'Prenotazione modificata', 'cancelled' => 'Prenotazione cancellata' )[ $change ] ?? '';
		if ( '' === $title ) {
			return;
		}
		$people = (int) $b['adults'] + (int) $b['children'];
		$body   = self::name( $b ) . ', ' . self::dates( $b );
		if ( 'updated' === $change && $before ) {
			$diff = array();
			if ( $before['arrival'] !== $b['arrival'] || $before['departure'] !== $b['departure'] ) {
				$diff[] = 'date prima: ' . self::dates( $before );
			}
			if ( (int) $before['adults'] + (int) $before['children'] !== $people ) {
				$diff[] = 'ora ' . $people . ' persone';
			}
			if ( abs( (float) $before['total'] - (float) $b['total'] ) >= 0.01 ) {
				$diff[] = 'totale ' . Util::money( (float) $b['total'] );
			}
			if ( ! $diff ) {
				return; // Telefono, note e simili: non vale una notifica.
			}
			$body .= "\n" . ucfirst( implode( ', ', $diff ) );
		} elseif ( 'created' === $change ) {
			$body .= "\n" . $people . ( 1 === $people ? ' persona' : ' persone' ) . ( (float) $b['total'] > 0 ? ', ' . Util::money( (float) $b['total'] ) : '' );
		}
		self::push( $change, $title . ' · ' . Channels::label( (string) $b['channel'] ), $body, '#/prenotazione/' . (int) $b['id'], 'book-' . (int) $b['id'] );
	}

	/** Gli avvisi che oggi arrivano per email. @param string[] $lines */
	public static function notice( string $subject, array $lines, string $kind = 'alert' ): void {
		if ( 'alert' !== $kind ) {
			return;
		}
		$text = trim( implode( ' ', array_filter( $lines, static fn( $l ) => '' !== $l && ! str_contains( $l, 'http' ) ) ) );
		self::push( 'alert', $subject, mb_substr( $text, 0, 240 ), '#/oggi', 'alert-' . md5( $subject ) );
	}

	public static function morning(): void {
		self::late();
		$t    = Util::today();
		$ok   = static fn( $b ) => 'confirmed' === $b['status'];
		$say  = array();
		foreach ( array( 'Arriva' => Bookings::arrivals( $t ), 'Parte' => Bookings::departures( $t ) ) as $l => $rows ) {
			foreach ( array_filter( Bookings::dedupe( $rows ), $ok ) as $b ) {
				$say[] = $l . ' ' . self::name( $b );
			}
		}
		if ( $say ) {
			self::push( 'today', 'Oggi', implode( "\n", $say ), '#/oggi', 'today' );
		}
	}
}
