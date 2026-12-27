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

	/** Beds24 ha avvisato che su una prenotazione è successo qualcosa. */
	public static function arrived( string $booking_id ): void {
		$key = self::PREFIX . ( 1 === preg_match( '/^[A-Za-z0-9:_-]{1,40}$/', $booking_id ) ? $booking_id : 'all' );
		self::note( $key );
		if ( ! wp_next_scheduled( 'cvm_sync_now' ) ) {
			wp_schedule_single_event( time() + 90, 'cvm_sync_now' );
		}
		self::later();
	}

	/**
	 * Quando apri i messaggi, dal sito o dall'app: una rilettura in più dietro le quinte, al massimo una al minuto.
	 * Solo dove il server sa chiudere la risposta prima di lavorare, così la pagina non rallenta.
	 */
	public static function nudge(): void {
		if ( ! self::can_finish_early() || ! Modules::enabled( 'messages' ) || ! Modules::enabled( 'beds24' ) || get_transient( 'cvm_live_nudge' ) ) {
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

	/** Prima si chiude la risposta a Beds24, poi si lavora. */
	public static function after_response(): void {
		$early = true;
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} else {
			$early = false;
		}
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore
		}
		try {
			self::work( 20, $early );
		} catch ( \Throwable $e ) {
			Log::error( 'beds24', 'Avviso di Beds24 non trattato subito: ' . $e->getMessage() . ' Lo riprende il giro di riserva.' );
		}
		self::notify_now(); // Siamo già dentro la chiusura della richiesta: le notifiche in coda non partirebbero da sole.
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
