<?php
namespace CVM;

use CVM\Channels\Beds24Adapter;
use CVM\Channels\ChannelAdapter;
use CVM\Channels\ICalAdapter;
use CVM\Repo\Bookings;
use CVM\Repo\Rates;

defined( 'ABSPATH' ) || exit;

/**
 * Sincronizzazione: porta dentro prenotazioni e prezzi dai connettori, aggiorna
 * la tabella locale e lancia gli eventi (nuova, modificata, cancellata) che
 * usano Home Assistant e, nelle fasi successive, messaggi e check-in.
 */
final class Sync {

	public const STATE_OPTION = 'cvm_sync_state';
	private const LOCK        = 'sync';

	/**
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * @param array<string,mixed> $values
	 */
	private static function save_state( array $values ): void {
		update_option( self::STATE_OPTION, array_merge( self::state(), $values ), false );
	}

	/**
	 * @return ChannelAdapter[]
	 */
	public static function adapters(): array {
		$list = array();
		if ( Modules::enabled( 'beds24' ) ) {
			$list[] = Beds24Adapter::make();
		}
		if ( Modules::enabled( 'ical' ) ) {
			$list[] = new ICalAdapter();
		}
		return apply_filters( 'cvm_channel_adapters', $list );
	}

	/**
	 * @return array<string,mixed> Riepilogo per adattatore.
	 */
	public static function run( string $reason = 'manual', bool $force_rates = false, int $wait = 0 ): array {
		// $wait: quanti secondi aspettare se un altro giro è in corso (gli avvisi di Beds24 non devono andare persi).
		if ( ! Lock::wait( self::LOCK, 5 * MINUTE_IN_SECONDS, $wait ) ) {
			return array( 'skipped' => 'Una sincronizzazione è già in corso.' );
		}

		$summary = array();
		$started = microtime( true );
		try {
			$today = Util::today();
			$from  = Util::add_days( $today, -(int) Settings::get( 'beds24.lookback_days', 30 ) );
			$to    = Util::add_days( $today, (int) Settings::get( 'beds24.lookahead_days', 540 ) );

			foreach ( self::adapters() as $adapter ) {
				if ( ! $adapter->is_ready() ) {
					continue;
				}
				$summary[ $adapter->id() ] = self::sync_adapter( $adapter, $from, $to );

				if ( $adapter instanceof Beds24Adapter ) {
					$summary['rates'] = self::maybe_sync_rates( $adapter, $force_rates );
				}
			}

			self::save_state(
				array(
					'last_run_ts'      => time(),
					'last_run'         => Util::now_mysql(),
					'last_reason'      => $reason,
					'last_summary'     => $summary,
					'last_duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
				)
			);
			$has_error = (bool) array_filter( $summary, static fn( $s ) => is_array( $s ) && ! empty( $s['error'] ) );
			if ( ! $has_error ) {
				self::save_state( array( 'last_success' => Util::now_mysql() ) );
			}
		} finally {
			Lock::release( self::LOCK );
		}
		return $summary;
	}

	/**
	 * Il prossimo giro di quel connettore sarà trattato come il primo (senza notifiche).
	 */
	public static function reset_initialized( string $adapter_id ): void {
		$init = (array) ( self::state()['initialized'] ?? array() );
		unset( $init[ $adapter_id ] );
		self::save_state( array( 'initialized' => $init ) );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function sync_adapter( ChannelAdapter $adapter, string $from, string $to ): array {
		$stats = array(
			'read'      => 0,
			'created'   => 0,
			'updated'   => 0,
			'cancelled' => 0,
			'simulated' => $adapter->is_simulated(),
		);
		try {
			if ( $adapter instanceof Beds24Adapter && ! $adapter->is_simulated() ) {
				self::purge_simulation_once();
			}
			$res     = $adapter->fetch_bookings( $from, $to );
			$seen    = array();
			$initial = empty( self::state()['initialized'][ $adapter->id() ] );
			$mirrors = $adapter instanceof Beds24Adapter ? Bookings::direct_mirrors() : array();
			foreach ( $res['items'] as $b ) {
				++$stats['read'];
				// Le prenotazioni dal sito sono già qui: in Beds24 ne esiste solo la copia.
				$ext = (string) ( $b['external_id'] ?? '' );
				if ( '' !== $ext && isset( $mirrors[ $ext ] ) ) {
					self::check_mirror( $mirrors[ $ext ], $b );
					continue;
				}
				try {
					$out = Bookings::upsert( $b );
				} catch ( \InvalidArgumentException $e ) {
					Log::warning( $adapter->id(), 'Prenotazione scartata: ' . $e->getMessage(), array( 'uid' => $b['uid'] ?? '' ) );
					continue;
				}
				$seen[] = $out['after']['uid'];
				// Al primo giro arrivano tutte le prenotazioni esistenti: niente notifiche a raffica.
				if ( ! $initial ) {
					self::dispatch( $out );
				}
				if ( 'created' === $out['change'] ) {
					++$stats['created'];
				} elseif ( 'cancelled' === $out['change'] ) {
					++$stats['cancelled'];
				} elseif ( 'updated' === $out['change'] ) {
					++$stats['updated'];
				}
			}
			// Solo se la lettura è completa: una pagina persa non deve cancellare nulla.
			if ( $res['complete'] ) {
				$gone = Bookings::cancel_missing( $adapter->id(), $seen, Util::today(), $to, $res['uid_prefix'] ?? null );
				foreach ( $gone as $g ) {
					++$stats['cancelled'];
					if ( ! $initial ) {
						do_action( 'cvm_booking_cancelled', $g, null );
					}
				}
				$init                     = (array) ( self::state()['initialized'] ?? array() );
				$init[ $adapter->id() ]   = Util::now_mysql();
				self::save_state( array( 'initialized' => $init ) );
			}
			Log::info( $adapter->id(), 'Sincronizzazione prenotazioni', $stats );
		} catch ( \Throwable $e ) {
			$stats['error'] = $e->getMessage();
			Log::error( $adapter->id(), 'Sincronizzazione non riuscita: ' . $e->getMessage() );
		}
		return $stats;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function maybe_sync_rates( Beds24Adapter $adapter, bool $force ): array {
		$state = self::state();
		$every = max( 1, (int) Settings::get( 'beds24.rates_hours', 6 ) ) * HOUR_IN_SECONDS;
		if ( ! $force && time() - (int) ( $state['rates_ts'] ?? 0 ) < $every ) {
			return array( 'skipped' => true );
		}
		try {
			$today = Util::today();
			$days  = $adapter->fetch_rates( $today, Util::add_days( $today, (int) Settings::get( 'beds24.rates_days', 365 ) ) );
			self::note_drift( $days, $today );
			$n     = Rates::upsert_many( 1, $days, 'beds24', $adapter->is_simulated() );
			self::save_state( array( 'rates_ts' => time() ) );
			Log::info( 'beds24', 'Prezzi letti da Beds24', array( 'days' => $n ) );
			return array( 'days' => $n );
		} catch ( \Throwable $e ) {
			Log::error( 'beds24', 'Lettura prezzi non riuscita: ' . $e->getMessage() );
			return array( 'error' => $e->getMessage() );
		}
	}

	/**
	 * Beds24 restituisce un prezzo o un soggiorno minimo diverso da quello che gli avevamo mandato: lo si scrive
	 * nel registro, con un giorno di esempio, perché è il segno che un invio non è rimasto o che è stato cambiato là.
	 *
	 * @param array<string,array<string,mixed>> $days
	 */
	private static function note_drift( array $days, string $today ): void {
		$mine = Rates::range_full( 1, $today, Util::add_days( $today, 800 ) );
		$n    = 0;
		$ex   = '';
		foreach ( $days as $d => $v ) {
			$r = $mine[ $d ] ?? null;
			if ( ! $r || null === $r['price'] || '' === $r['pushed_hash'] || Pricing\ChannelPricing::hash( $r['price'], $r['min_stay'] ) !== $r['pushed_hash'] ) {
				continue; // Mai mandato, o cambiato qui dopo l'ultimo invio.
			}
			$price = $v['price'] ?? null;
			$stay  = $v['min_stay'] ?? null;
			if ( null === $price || abs( (float) $price - (float) $r['price'] ) >= 0.01 || (int) $stay !== (int) $r['min_stay'] ) {
				++$n;
				$ex = '' !== $ex ? $ex : sprintf( '%s: mandato %s (minimo %d), Beds24 dice %s (minimo %d)', $d, $r['price'], (int) $r['min_stay'], null === $price ? 'nessun prezzo' : $price, (int) $stay );
			}
		}
		if ( $n ) {
			Log::warning( 'beds24', 'Beds24 ha prezzi diversi da quelli mandati', array( 'giorni' => $n, 'esempio' => $ex ) );
		}
	}

	/**
	 * Una prenotazione del sito cancellata direttamente in Beds24: non la tocchiamo
	 * (potrebbe servire un rimborso), ma lo segnaliamo una volta.
	 *
	 * @param array<string,mixed> $local
	 * @param array<string,mixed> $remote
	 */
	private static function check_mirror( array $local, array $remote ): void {
		if ( 'cancelled' !== ( $remote['status'] ?? '' ) || ! in_array( $local['status'], array( 'confirmed', 'pending' ), true ) ) {
			return;
		}
		$key = 'cvm_mirror_warned_' . (int) $local['id'];
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, WEEK_IN_SECONDS );
		Log::warning(
			'direct',
			'Una prenotazione del sito risulta cancellata in Beds24. Se va annullata davvero, cancellala dalla scheda della prenotazione (così gestisci anche il rimborso).',
			array(
				'booking_id' => (int) $local['id'],
				'beds24_id'  => (string) $local['external_id'],
			)
		);
	}

	/**
	 * Al primo collegamento reale toglie i dati di prova.
	 */
	private static function purge_simulation_once(): void {
		if ( get_option( 'cvm_sim_purged' ) ) {
			return;
		}
		$b = Bookings::purge_simulated();
		$r = Rates::purge_simulated();
		update_option( 'cvm_sim_purged', 1, false );
		Log::info( 'sync', 'Dati di simulazione rimossi al primo collegamento reale', array( 'bookings' => $b, 'rates' => $r ) );
	}

	/**
	 * @param array{id:int,change:string,before:?array,after:array} $out
	 */
	private static function dispatch( array $out ): void {
		switch ( $out['change'] ) {
			case 'created':
				do_action( 'cvm_booking_created', $out['after'] );
				break;
			case 'updated':
				do_action( 'cvm_booking_updated', $out['after'], $out['before'] );
				break;
			case 'cancelled':
				do_action( 'cvm_booking_cancelled', $out['after'], $out['before'] );
				break;
		}
	}
}
