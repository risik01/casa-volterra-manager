<?php
namespace CVM;

use CVM\Messages\Service as Messages;

defined( 'ABSPATH' ) || exit;

/**
 * Avvisi di Beds24 trattati subito, nella stessa richiesta, senza aspettare il giro pianificato.
 *
 * Ogni avviso lascia una riga con il numero della prenotazione; chi lavora le legge tutte insieme,
 * così dieci avvisi in pochi secondi diventano una sola sincronizzazione. Il giro pianificato resta
 * come riserva: se questa richiesta venisse interrotta, la riga è ancora lì e la tratta lui.
 */
final class Live {

	private const PREFIX = 'cvm_whq_';
	public const STATE   = 'cvm_live_state';

	private static bool $hooked = false;
	/** @var string[] Le prenotazioni annotate da questa richiesta. */
	private static array $mine = array();

	/** Beds24 ha avvisato che su una prenotazione è successo qualcosa. */
	public static function arrived( string $booking_id ): void {
		$key = self::PREFIX . ( 1 === preg_match( '/^[0-9]{1,20}$/', $booking_id ) ? $booking_id : 'all' );
		self::note( $key );
		self::$mine[] = substr( $key, strlen( self::PREFIX ) );
		if ( ! wp_next_scheduled( 'cvm_sync_now' ) ) {
			wp_schedule_single_event( time() + 90, 'cvm_sync_now' );
		}
		self::later();
	}

	/**
	 * Quando apri i messaggi, dal sito o dall'app: una rilettura in più dietro le quinte, al massimo una al minuto.
	 */
	public static function nudge(): void {
		if ( ! Modules::enabled( 'messages' ) || ! Modules::enabled( 'beds24' ) || get_transient( 'cvm_live_nudge' ) ) {
			return;
		}
		set_transient( 'cvm_live_nudge', 1, MINUTE_IN_SECONDS );
		self::note( self::PREFIX . 'msgs' );
		self::later();
	}

	private static function note( string $key ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $key, sprintf( '%.6f', microtime( true ) ) ) );
	}

	private static function later(): void {
		if ( ! self::$hooked && 'cli' !== PHP_SAPI ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'after_response' ), 100 );
		}
	}

	public static function can_finish_early(): bool {
		return function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );
	}

	/**
	 * A richiesta finita. Dove il server sa chiudere la risposta prima di lavorare, si fa tutto qui.
	 * Dove non lo sa fare, qui si fa solo la parte veloce (leggere il messaggio e mandare la notifica)
	 * e il resto parte in una richiesta a parte: così Beds24 non resta ad aspettare.
	 */
	public static function after_response(): void {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		try {
			if ( self::can_finish_early() ) {
				function_exists( 'fastcgi_finish_request' ) ? fastcgi_finish_request() : litespeed_finish_request();
				self::work( 20, true );
			} else {
				self::quick();
				self::notify_now();
				self::kick();
			}
		} catch ( \Throwable $e ) {
			Log::error( 'beds24', 'Avviso di Beds24 non trattato subito: ' . $e->getMessage() . ' Lo riprende il giro di riserva.' );
		}
		self::notify_now(); // Siamo già dentro la chiusura della richiesta: le notifiche in coda non partirebbero da sole.
	}

	/** La parte veloce: la conversazione delle prenotazioni di questo avviso, una chiamata ciascuna. */
	private static function quick(): void {
		if ( ! Modules::enabled( 'messages' ) || ! Modules::enabled( 'beds24' ) ) {
			return;
		}
		foreach ( array_unique( self::$mine ) as $id ) {
			if ( ctype_digit( $id ) ) {
				Messages::pull_booking( $id );
			}
		}
	}

	/** Fa partire il resto del lavoro in un'altra richiesta al sito, senza aspettarla (come fa WordPress con wp-cron). */
	private static function kick(): void {
		$token = wp_generate_password( 32, false );
		set_transient( 'cvm_live_kick', $token, 2 * MINUTE_IN_SECONDS );
		wp_remote_post(
			rest_url( 'cvm/v1/live' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array( 'token' => $token ),
			)
		);
	}

	/** Vale solo il gettone appena creato dal sito stesso. */
	public static function rest_allowed( \WP_REST_Request $req ): bool {
		$want = (string) get_transient( 'cvm_live_kick' );
		$got  = (string) $req->get_param( 'token' );
		return '' !== $want && '' !== $got && hash_equals( $want, $got );
	}

	public static function rest(): \WP_REST_Response {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		$r = self::work( 20, false );
		self::notify_now();
		return new \WP_REST_Response( array( 'ok' => $r['ok'] ) );
	}

	private static function notify_now(): void {
		if ( Modules::enabled( 'app' ) ) {
			\CVM\App\Push::flush();
		}
	}

	/**
	 * @return array<string,string> Righe in attesa: nome della riga => segno dell'ultimo avviso.
	 */
	public static function queue(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ), ARRAY_A );
		return array_column( $rows, 'option_value', 'option_name' );
	}

	/**
	 * Tratta tutto quello che è in attesa.
	 *
	 * @return array{ids:int,new:int,ok:bool}
	 */
	public static function work( int $wait = 20, bool $early = true ): array {
		global $wpdb;
		$out = array( 'ids' => 0, 'new' => 0, 'ok' => true );
		if ( ! self::queue() ) {
			return $out;
		}
		if ( ! Lock::wait( 'live', 2 * MINUTE_IN_SECONDS, $wait ) ) {
			$out['ok'] = false; // Sta già lavorando un altro avviso; se non vede questa riga resta il giro di riserva.
			return $out;
		}
		$t0   = microtime( true );
		$real = false; // C'era almeno un avviso vero di Beds24, non solo la rilettura chiesta aprendo i messaggi.
		try {
			for ( $round = 0; $round < 4; ++$round ) {
				$rows = self::queue();
				if ( ! $rows ) {
					break;
				}
				$ids         = array_map( static fn( $n ) => substr( (string) $n, strlen( self::PREFIX ) ), array_keys( $rows ) );
				$real        = $real || (bool) array_diff( $ids, array( 'msgs' ) );
				$r           = self::handle( $ids );
				$out['ids'] += count( $rows );
				$out['new'] += $r['new'];
				if ( ! $r['ok'] ) {
					$out['ok'] = false; // Beds24 non ha risposto: le righe restano e ci riprova il giro di riserva.
					foreach ( $rows as $name => $token ) {
						// Non all'infinito: dopo un quarto d'ora il giro di controllo ha già riletto tutto.
						if ( (float) $token < microtime( true ) - 15 * MINUTE_IN_SECONDS ) {
							$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
						}
					}
					break;
				}
				foreach ( $rows as $name => $token ) {
					// Se nel frattempo è arrivato un altro avviso per la stessa prenotazione il segno è cambiato: la riga resta.
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
				}
			}
		} finally {
			Lock::release( 'live' );
		}
		// Il giro di riserva resta pianificato: quando parte vede da qui che il lavoro è già fatto e non lo ripete.
		$ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( $real ) {
			update_option( self::STATE, array( 'at' => time(), 'ms' => $ms, 'ok' => $out['ok'], 'early' => $early ), false );
			Log::info( 'beds24', $out['ok'] ? 'Avviso di Beds24 trattato subito' : 'Avviso di Beds24 da riprendere', array( 'prenotazioni' => $out['ids'], 'messaggi_nuovi' => $out['new'], 'millisecondi' => $ms, 'risposta_chiusa_prima' => $early ) );
		}
		return $out;
	}

	/**
	 * Prima i messaggi delle prenotazioni già note (una chiamata ciascuna: la notifica parte subito),
	 * poi le prenotazioni, poi i messaggi di quelle appena arrivate.
	 *
	 * @param string[] $ids Numeri di prenotazione di Beds24, oppure "all" se l'avviso non lo diceva.
	 * @return array{ok:bool,new:int}
	 */
	private static function handle( array $ids ): array {
		$msgs  = Modules::enabled( 'messages' ) && Modules::enabled( 'beds24' );
		$ok    = true;
		$new   = 0;
		$later = array();
		$whole = array_intersect( array( 'all', 'msgs' ), $ids ); // Avviso senza numero, o rilettura chiesta aprendo i messaggi.
		foreach ( $msgs ? array_diff( $ids, array( 'all', 'msgs' ) ) : array() as $id ) {
			$r    = Messages::pull_booking( (string) $id );
			$new += $r['new'];
			$ok   = $ok && '' === $r['error'];
			if ( $r['waiting'] ) {
				$later[] = (string) $id;
			}
		}
		if ( $msgs && $whole ) {
			$r    = Messages::pull();
			$new += $r['new'];
			$ok   = $ok && '' === $r['error'];
		}
		self::notify_now(); // La notifica sul telefono parte adesso, prima del resto del lavoro.
		if ( array_diff( $ids, array( 'msgs' ) ) ) {
			$s  = Sync::run( 'webhook', false, 20 );
			$ok = $ok && ! isset( $s['skipped'] ) && empty( $s['beds24']['error'] );
		}
		if ( $msgs ) {
			foreach ( $later as $id ) {
				$r    = Messages::pull_booking( $id );
				$new += $r['new'];
				$ok   = $ok && '' === $r['error'];
			}
			\CVM\Messages\Module::follow();
			self::notify_now();
		}
		return array( 'ok' => $ok, 'new' => $new );
	}
}
