<?php
namespace CVM\Pricing;

use CVM\Channels\Beds24Adapter;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Motore prezzi: una formula trasparente, sempre dentro i limiti che imposti.
 *
 *   P(d) = arrotonda( limita( B · W · E · K · L · G · M ) )
 *
 *   B base di stagione · W giorno della settimana · E eventi e festività · K ritmo di prenotazione
 *   L anticipo (last minute, date lontane) · G notti isolate · M posizionamento sul mercato
 *
 * Ogni giorno conserva fattori e motivi, così si vede sempre perché un prezzo è quello.
 * I giorni bloccati a mano e quelli già prenotati non si toccano.
 */
final class Engine {

	public const STATE_OPTION = 'cvm_pricing_state';

	private const DOW = array( 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' );

	private const DOW_LABELS = array( 'Domenica', 'Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato' );

	/**
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * @param array<string,mixed> $patch
	 */
	private static function save_state( array $patch ): void {
		update_option( self::STATE_OPTION, array_merge( self::state(), $patch ), false );
	}

	public static function mode(): string {
		$m = (string) Settings::get( 'pricing.mode', 'suggest' );
		return in_array( $m, array( 'off', 'suggest', 'auto' ), true ) ? $m : 'suggest';
	}

	/**
	 * Stagione che contiene il giorno (gestisce i periodi a cavallo dell'anno).
	 *
	 * @return array{name:string,base:float,min:float,max:float,min_stay:int}
	 */
	public static function season_for( string $d ): array {
		$md      = substr( $d, 5, 5 );
		$default = array(
			'name'     => '',
			'base'     => (float) Settings::get( 'pricing.base_price', 100 ),
			'min'      => (float) Settings::get( 'pricing.min_price', 70 ),
			'max'      => (float) Settings::get( 'pricing.max_price', 250 ),
			'min_stay' => (int) Settings::get( 'pricing.min_stay', 2 ),
		);
		foreach ( (array) Settings::get( 'pricing.seasons', array() ) as $s ) {
			$from = (string) $s['from'];
			$to   = (string) $s['to'];
			$in   = $from <= $to ? ( $md >= $from && $md <= $to ) : ( $md >= $from || $md <= $to );
			if ( ! $in ) {
				continue;
			}
			return array(
				'name'     => (string) $s['name'],
				'base'     => (float) $s['base'] > 0 ? (float) $s['base'] : $default['base'],
				'min'      => (float) $s['min'] > 0 ? (float) $s['min'] : $default['min'],
				'max'      => (float) $s['max'] > 0 ? (float) $s['max'] : $default['max'],
				'min_stay' => (int) $s['min_stay'] > 0 ? (int) $s['min_stay'] : $default['min_stay'],
			);
		}
		return $default;
	}

	public static function dow_pct( string $d ): float {
		$w = (int) gmdate( 'w', strtotime( $d . ' 12:00:00 UTC' ) );
		return (float) Settings::get( 'pricing.dow_' . self::DOW[ $w ], 0 );
	}

	/**
	 * Impatto di un evento: il suo, o quello della categoria (corretto da quanto osservato).
	 *
	 * @param array<string,mixed> $e
	 */
	public static function event_impact( array $e ): float {
		if ( null !== ( $e['impact'] ?? null ) && '' !== $e['impact'] ) {
			return (float) $e['impact'];
		}
		return Learning::category_impact( (string) ( $e['category'] ?? 'altro' ) );
	}

	/**
	 * @param array<string,mixed> $e
	 */
	public static function event_min_stay( array $e ): int {
		if ( ! empty( $e['min_stay'] ) ) {
			return (int) $e['min_stay'];
		}
		$cat = (string) ( $e['category'] ?? 'altro' );
		return (int) Settings::get( "pricing.cat_{$cat}_min_stay", 1 );
	}

	private static function pct( float $factor ): string {
		$p = round( ( $factor - 1 ) * 100 );
		return ( $p > 0 ? '+' : ( $p < 0 ? '−' : '' ) ) . abs( (int) $p ) . '%';
	}

	/**
	 * Calcola le proposte e le salva accanto ai prezzi attivi.
	 *
	 * @return array<string,array<string,mixed>> giorno → proposta
	 */
	public static function compute( ?string $from = null, ?string $to = null, bool $no_limit = false, ?int $now = null ): array {
		$today   = wp_date( 'Y-m-d', $now ?? time() );
		$horizon = max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) );
		$from    = null === $from || $from < $today ? $today : $from;
		$to      = $to ?? Util::add_days( $today, $horizon );
		if ( $to <= $from ) {
			return array();
		}
		$window = max( 2, (int) Settings::get( 'pricing.pace_window', 7 ) );
		$ramp   = max( 0, (int) Settings::get( 'pricing.event_ramp_days', 1 ) );

		// Notti occupate (con margine per buchi e ritmo).
		$busy = array();
		foreach ( Bookings::in_range( Util::add_days( $from, -40 ), Util::add_days( $to, 40 ) ) as $b ) {
			if ( ! in_array( $b['status'], Bookings::OCCUPYING, true ) ) {
				continue;
			}
			for ( $d = $b['arrival']; $d < $b['departure']; $d = Util::add_days( $d, 1 ) ) {
				$busy[ $d ] = true;
			}
		}

		$events = array_merge(
			Events::between( Util::add_days( $from, -$ramp ), Util::add_days( $to, $ramp ) ),
			Holidays::between( Util::add_days( $from, -$ramp ), Util::add_days( $to, $ramp ) )
		);
		$rates  = Rates::range_full( 1, $from, $to );

		$cfg = array(
			'lm_days'    => (int) Settings::get( 'pricing.lastminute_days', 7 ),
			'lm_pct'     => (float) Settings::get( 'pricing.lastminute_pct', -12 ),
			'far_days'   => (int) Settings::get( 'pricing.far_days', 180 ),
			'far_pct'    => (float) Settings::get( 'pricing.far_pct', 5 ),
			'pace'       => (bool) Settings::get( 'pricing.pace_enabled', true ),
			'high'       => (int) Settings::get( 'pricing.pace_high', 70 ) / 100,
			'high_pct'   => (float) Settings::get( 'pricing.pace_high_pct', 10 ),
			'low'        => (int) Settings::get( 'pricing.pace_low', 20 ) / 100,
			'low_within' => (int) Settings::get( 'pricing.pace_low_within', 45 ),
			'low_pct'    => (float) Settings::get( 'pricing.pace_low_pct', -8 ),
			'gap'        => (bool) Settings::get( 'pricing.gap_enabled', true ),
			'gap_pct'    => (float) Settings::get( 'pricing.gap_pct', -15 ),
			'gap_ms'     => (bool) Settings::get( 'pricing.gap_min_stay', true ),
			'floor'      => max( 1, (int) Settings::get( 'pricing.min_stay', 2 ) ),
			'market'     => (float) Settings::get( 'pricing.market_pct', 0 ),
			'abs_min'    => (float) Settings::get( 'pricing.absolute_min', 60 ),
			'ev_max'     => (float) Settings::get( 'pricing.event_max_price', 450 ),
			'max_change' => $no_limit ? 0.0 : (float) Settings::get( 'pricing.max_change_pct', 20 ),
		);

		$out = array();
		for ( $d = $from; $d < $to; $d = Util::add_days( $d, 1 ) ) {
			$reasons = array();
			$season  = self::season_for( $d );
			$B       = $season['base'];
			$reasons[] = ( '' !== $season['name'] ? 'Stagione ' . $season['name'] . ': ' : 'Prezzo base: ' ) . Util::money( $B );

			$dow = self::dow_pct( $d );
			$W   = 1 + $dow / 100;
			if ( 0.0 !== $dow ) {
				$reasons[] = self::DOW_LABELS[ (int) gmdate( 'w', strtotime( $d . ' 12:00:00 UTC' ) ) ] . ' ' . self::pct( $W );
			}

			// Eventi: vale il più forte; nei giorni di salita e discesa vale metà.
			$E        = 1.0;
			$ev_ms    = 0;
			$ev_names = array();
			$in_event = false;
			foreach ( $events as $e ) {
				$w = 0.0;
				if ( $d >= $e['start_date'] && $d <= $e['end_date'] ) {
					$w = 1.0;
				} elseif ( $ramp > 0 && ( ( $d < $e['start_date'] && $d >= Util::add_days( $e['start_date'], -$ramp ) ) || ( $d > $e['end_date'] && $d <= Util::add_days( $e['end_date'], $ramp ) ) ) ) {
					$w = 0.5;
				}
				if ( $w <= 0 ) {
					continue;
				}
				$impact = self::event_impact( $e ) * $w;
				$ev_names[] = $e['name'] . ( $w < 1 ? ' (vicino)' : '' );
				if ( 1.0 === $w ) {
					$ev_ms    = max( $ev_ms, self::event_min_stay( $e ) );
					$in_event = true;
				}
				$E = max( $E, 1 + $impact / 100 );
			}
			if ( $E > 1 ) {
				$reasons[] = ( count( $ev_names ) > 1 ? 'Eventi: ' : 'Evento: ' ) . implode( ', ', array_slice( $ev_names, 0, 3 ) ) . ' ' . self::pct( $E );
			}

			$t = Util::nights( $today, $d );
			$L = 1.0;
			if ( $cfg['lm_days'] > 0 && $t < $cfg['lm_days'] ) {
				$L         = 1 + $cfg['lm_pct'] / 100 * ( 1 - $t / $cfg['lm_days'] );
				$reasons[] = 'Last minute (mancano ' . $t . ' giorni) ' . self::pct( $L );
			} elseif ( $t >= $cfg['far_days'] && $cfg['far_pct'] > 0 ) {
				$L         = 1 + $cfg['far_pct'] / 100;
				$reasons[] = 'Data lontana ' . self::pct( $L );
			}

			$K   = 1.0;
			$occ = null;
			if ( $cfg['pace'] ) {
				$n = 0;
				$b = 0;
				for ( $i = -$window; $i <= $window; $i++ ) {
					if ( 0 === $i ) {
						continue;
					}
					$x = Util::add_days( $d, $i );
					if ( $x < $today ) {
						continue;
					}
					++$n;
					$b += isset( $busy[ $x ] ) ? 1 : 0;
				}
				$occ = $n > 0 ? $b / $n : 0.0;
				if ( $occ >= $cfg['high'] ) {
					$K         = 1 + $cfg['high_pct'] / 100;
					$reasons[] = 'Date vicine già piene (' . round( $occ * 100 ) . '%) ' . self::pct( $K );
				} elseif ( $t <= $cfg['low_within'] && $occ <= $cfg['low'] ) {
					$K         = 1 + $cfg['low_pct'] / 100;
					$reasons[] = 'Date vicine ancora vuote (' . round( $occ * 100 ) . '%) ' . self::pct( $K );
				}
			}

			$base_ms = max( $season['min_stay'], $ev_ms );
			$min_stay = $base_ms;
			$G       = 1.0;
			$gap_len = 0;
			if ( $cfg['gap'] && ! isset( $busy[ $d ] ) ) {
				$gap_len = self::gap_length( $d, $busy, $today );
				if ( $gap_len > 0 && $gap_len < $base_ms ) {
					$G         = 1 + $cfg['gap_pct'] / 100;
					$reasons[] = 'Notti isolate (' . $gap_len . ' tra due prenotazioni) ' . self::pct( $G );
					if ( $cfg['gap_ms'] ) {
						// Il buco abbassa il minimo di stagione, mai sotto il soggiorno minimo generale.
						$min_stay = min( $base_ms, max( $cfg['floor'], $gap_len ) );
					}
				}
			}

			$M = 1 + $cfg['market'] / 100;
			if ( 1.0 !== $M ) {
				$reasons[] = 'Mercato ' . self::pct( $M );
			}

			$raw     = $B * $W * $E * $K * $L * $G * $M;
			$max     = $in_event || $E > 1 ? max( $season['max'], $cfg['ev_max'] ) : $season['max'];
			$min     = $season['min'];
			$price   = $raw;
			$limited = '';
			if ( $price > $max ) {
				$price   = $max;
				$limited = 'Tetto massimo ' . Util::money( $max );
			} elseif ( $price < $min ) {
				$price   = $min;
				$limited = 'Minimo ' . Util::money( $min );
			}
			$current = $rates[ $d ]['price'] ?? null;
			$upper   = $max;
			$lower   = $min;
			if ( $cfg['max_change'] > 0 && null !== $current && $current > 0 ) {
				$lo    = $current * ( 1 - $cfg['max_change'] / 100 );
				$hi    = $current * ( 1 + $cfg['max_change'] / 100 );
				$upper = min( $upper, $hi );
				$lower = max( $lower, $lo );
				if ( $price > $hi || $price < $lo ) {
					$price   = min( max( $price, $lo ), $hi );
					$limited = 'Passo massimo ±' . rtrim( rtrim( number_format( $cfg['max_change'], 1, ',', '' ), '0' ), ',' ) . '% sul prezzo attuale';
				}
			}
			if ( $lower > $upper ) {
				$lower = $upper = $price;
			}
			// L'arrotondamento non deve scavalcare i limiti appena applicati.
			$price = ChannelPricing::round_within( $price, $lower, $upper );
			if ( $price < $cfg['abs_min'] ) {
				$price   = ChannelPricing::round( ceil( $cfg['abs_min'] ) );
				$price   = max( $price, $cfg['abs_min'] );
				$limited = 'Minimo assoluto ' . Util::money( $cfg['abs_min'] );
			}
			if ( '' !== $limited ) {
				$reasons[] = $limited;
			}

			$out[ $d ] = array(
				'price'    => round( $price, 2 ),
				'min_stay' => $min_stay,
				'current'  => $current,
				'current_min_stay' => $rates[ $d ]['min_stay'] ?? null,
				'booked'   => isset( $busy[ $d ] ),
				'locked'   => (bool) ( $rates[ $d ]['locked'] ?? false ),
				'factors'  => array(
					'B'       => round( $B, 2 ),
					'W'       => round( $W, 4 ),
					'E'       => round( $E, 4 ),
					'K'       => round( $K, 4 ),
					'L'       => round( $L, 4 ),
					'G'       => round( $G, 4 ),
					'M'       => round( $M, 4 ),
					'raw'     => round( $raw, 2 ),
					'season'  => $season['name'],
					'events'  => $ev_names,
					'occ'     => null === $occ ? null : round( $occ, 2 ),
					'gap'     => $gap_len,
					'limited' => $limited,
					'reasons' => $reasons,
				),
			);
		}

		Rates::save_proposals(
			1,
			array_map(
				static fn( $r ) => array(
					'price'    => $r['price'],
					'min_stay' => $r['min_stay'],
					'factors'  => $r['factors'] + array( 'booked' => $r['booked'] ),
				),
				$out
			),
			Beds24Adapter::make()->is_simulated()
		);
		$changes = self::changes( $out );
		self::save_state(
			array(
				'computed_at' => time(),
				'computed'    => count( $out ),
				'changes'     => count( $changes ),
			)
		);
		return $out;
	}

	/**
	 * Lunghezza del tratto libero che contiene il giorno, se è chiuso tra due prenotazioni.
	 *
	 * @param array<string,bool> $busy
	 */
	public static function gap_length( string $d, array $busy, string $today ): int {
		$start = $d;
		for ( $i = 0; $i < 30; $i++ ) {
			$prev = Util::add_days( $start, -1 );
			if ( isset( $busy[ $prev ] ) ) {
				break;
			}
			if ( $prev < $today ) {
				return 0; // Il tratto parte da oggi: non è un buco tra due prenotazioni.
			}
			$start = $prev;
			if ( 29 === $i ) {
				return 0;
			}
		}
		$end = $d;
		for ( $i = 0; $i < 30; $i++ ) {
			$next = Util::add_days( $end, 1 );
			if ( isset( $busy[ $next ] ) ) {
				break;
			}
			$end = $next;
			if ( 29 === $i ) {
				return 0;
			}
		}
		return Util::nights( $start, $end ) + 1;
	}

	/**
	 * Giorni in cui la proposta cambia davvero qualcosa e si può applicare.
	 *
	 * @param array<string,array<string,mixed>> $results
	 * @return array<string,array<string,mixed>>
	 */
	public static function changes( array $results ): array {
		$min_change = (float) Settings::get( 'pricing.min_change', 2 );
		$out        = array();
		foreach ( $results as $d => $r ) {
			if ( $r['booked'] || $r['locked'] || null === $r['price'] ) {
				continue;
			}
			$price_diff = null === $r['current'] || abs( (float) $r['current'] - (float) $r['price'] ) >= max( 0.01, $min_change );
			$ms_diff    = (int) ( $r['current_min_stay'] ?? 0 ) !== (int) $r['min_stay'];
			if ( $price_diff || $ms_diff ) {
				$out[ $d ] = $r;
			}
		}
		return $out;
	}

	/**
	 * In automatico: i cambi che partono senza chiedere. Restano fuori quelli oltre la soglia "chiedimi comunque".
	 *
	 * @param array<string,array<string,mixed>> $changes
	 * @return array<string,array<string,mixed>>
	 */
	public static function without_asking( array $changes ): array {
		$ask = (float) Settings::get( 'pricing.auto_ask_pct', 0 );
		return $ask > 0 ? array_filter( $changes, static fn( $r ) => ! ( $r['current'] > 0 ) || abs( (float) $r['price'] - (float) $r['current'] ) / (float) $r['current'] * 100 <= $ask ) : $changes;
	}

	/**
	 * Le proposte che aspettano davvero un sì: tutte se i prezzi si approvano, solo quelle oltre la soglia se cambiano da soli.
	 *
	 * @param array<string,array<string,mixed>> $changes
	 * @return array<string,array<string,mixed>>
	 */
	public static function waiting( array $changes ): array {
		return 'auto' === self::mode() ? array_diff_key( $changes, self::without_asking( $changes ) ) : $changes;
	}

	/**
	 * Applica le proposte (tutte o solo i giorni indicati) e le manda a Beds24 con i prezzi dei portali.
	 *
	 * @param string[]|null $only
	 * @return array{applied:int,pushed:bool,warning:string}
	 */
	public static function apply( ?array $only = null, ?array $results = null ): array {
		$today   = Util::today();
		$results = $results ?? self::stored( $today, Util::add_days( $today, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) ) );
		$changes = self::changes( $results );
		if ( null !== $only ) {
			$changes = array_intersect_key( $changes, array_flip( $only ) );
		}
		if ( ! $changes ) {
			return array(
				'applied' => 0,
				'pushed'  => false,
				'warning' => '',
			);
		}
		$days = array();
		foreach ( $changes as $d => $r ) {
			$days[ $d ] = array(
				'price'    => (float) $r['price'],
				'min_stay' => (int) $r['min_stay'],
			);
		}
		$res = Publisher::publish( $days, 'pricing' );
		self::save_state(
			array(
				'applied_at' => time(),
				'applied'    => count( $days ),
			)
		);
		Log::info( 'pricing', 'Prezzi applicati', array( 'days' => count( $days ), 'pushed' => $res['pushed'] ) );
		return array(
			'applied' => count( $days ),
			'pushed'  => $res['pushed'],
			'warning' => $res['warning'],
		);
	}

	/**
	 * Proposte salvate, nella stessa forma di compute().
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function stored( string $from, string $to ): array {
		$out = array();
		foreach ( Rates::range_full( 1, $from, $to ) as $d => $r ) {
			if ( null === $r['proposed_price'] ) {
				continue;
			}
			$out[ $d ] = array(
				'price'            => $r['proposed_price'],
				'min_stay'         => $r['proposed_min_stay'],
				'current'          => $r['price'],
				'current_min_stay' => $r['min_stay'],
				'booked'           => (bool) ( $r['factors']['booked'] ?? false ),
				'locked'           => $r['locked'],
				'factors'          => $r['factors'],
			);
		}
		return $out;
	}

	/**
	 * Ricalcolo completo: nella modalità automatica applica anche.
	 *
	 * @return array{computed:int,changes:int,applied:int,warning:string}
	 */
	public static function run( string $why = 'cron' ): array {
		if ( 'off' === self::mode() ) {
			return array(
				'computed' => 0,
				'changes'  => 0,
				'applied'  => 0,
				'warning'  => '',
			);
		}
		$results = self::compute();
		$changes = self::changes( $results );
		$applied = array(
			'applied' => 0,
			'warning' => '',
		);
		$wait = count( $changes );
		if ( 'auto' === self::mode() && $changes ) {
			$changes = self::without_asking( $changes );
			$wait   -= count( $changes );
			$applied = $changes ? self::apply( array_keys( $changes ), $results ) : $applied;
			if ( $applied['applied'] && Settings::get( 'pricing.email_summary', false ) ) {
				self::email_summary( $changes );
			}
		}
		if ( 'cron' === $why || $applied['applied'] ) {
			do_action( 'cvm_prices', (int) $applied['applied'], $wait );
		}
		Log::info( 'pricing', 'Prezzi ricalcolati', array( 'why' => $why, 'days' => count( $results ), 'changes' => count( $changes ), 'applied' => $applied['applied'] ) );
		return array(
			'computed' => count( $results ),
			'changes'  => count( $changes ),
			'applied'  => (int) $applied['applied'],
			'warning'  => (string) $applied['warning'],
		);
	}

	/**
	 * @param array<string,array<string,mixed>> $changes
	 */
	private static function email_summary( array $changes ): void {
		$lines = array();
		foreach ( array_slice( $changes, 0, 40, true ) as $d => $r ) {
			$lines[] = Util::format_date_it( $d ) . ': ' . ( null === $r['current'] ? '—' : Util::money( (float) $r['current'] ) ) . ' → ' . Util::money( (float) $r['price'] ) . ' (' . implode( '; ', array_slice( (array) $r['factors']['reasons'], 1, 3 ) ) . ')';
		}
		if ( count( $changes ) > 40 ) {
			$lines[] = '… e altri ' . ( count( $changes ) - 40 ) . ' giorni.';
		}
		$lines[] = '';
		$lines[] = 'Dettagli: ' . admin_url( 'admin.php?page=cvm-pricing' );
		wp_mail( (string) get_option( 'admin_email' ), '[' . Settings::get( 'property.name', 'Casa Volterra' ) . '] Prezzi aggiornati: ' . count( $changes ) . ' giorni', implode( "\n", $lines ) );
	}
}
