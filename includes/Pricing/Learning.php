<?php
namespace CVM\Pricing;

use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Repo\Events;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Apprendimento dopo ogni evento.
 *
 * Effetto osservato = ricavo per notte disponibile nelle notti dell'evento, contro le
 * notti normali delle 4 settimane prima e dopo (stesso periodo, senza eventi).
 * Nuova stima = peso × vecchia + (1 − peso) × osservato. Gli eventi ricorrenti
 * vengono riproposti l'anno dopo con la stima aggiornata, "da confermare".
 */
final class Learning {

	/**
	 * Impatto di partenza di una categoria: quello impostato, corretto dalla media
	 * osservata quando ci sono almeno due eventi misurati.
	 */
	public static function category_impact( string $cat ): float {
		$set = (float) Settings::get( "pricing.cat_{$cat}_impact", 10 );
		$obs = self::category_observed();
		if ( isset( $obs[ $cat ] ) && $obs[ $cat ]['n'] >= 2 ) {
			$w = max( 0, min( 100, (int) Settings::get( 'pricing.learn_weight', 70 ) ) ) / 100;
			return round( $w * $set + ( 1 - $w ) * $obs[ $cat ]['avg'], 1 );
		}
		return $set;
	}

	/**
	 * @return array<string,array{n:int,avg:float}>
	 */
	public static function category_observed(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		global $wpdb;
		$rows  = $wpdb->get_results( 'SELECT category, COUNT(*) AS n, AVG(observed_impact) AS avg FROM ' . Events::table() . ' WHERE observed_impact IS NOT NULL GROUP BY category', ARRAY_A ); // phpcs:ignore
		$cache = array();
		foreach ( (array) $rows as $r ) {
			$cache[ (string) $r['category'] ] = array(
				'n'   => (int) $r['n'],
				'avg' => round( (float) $r['avg'], 1 ),
			);
		}
		return $cache;
	}

	/**
	 * Ricavo per notte disponibile in un insieme di notti.
	 *
	 * @param string[]                          $nights
	 * @param array<string,float>               $revenue notte → ricavo
	 * @return array{revpar:float,occ:float,adr:float,n:int}
	 */
	private static function revpar( array $nights, array $revenue ): array {
		$n    = count( $nights );
		$sold = 0;
		$rev  = 0.0;
		foreach ( $nights as $d ) {
			if ( isset( $revenue[ $d ] ) ) {
				++$sold;
				$rev += $revenue[ $d ];
			}
		}
		return array(
			'revpar' => $n ? $rev / $n : 0.0,
			'occ'    => $n ? $sold / $n : 0.0,
			'adr'    => $sold ? $rev / $sold : 0.0,
			'n'      => $n,
		);
	}

	/**
	 * Misura gli eventi finiti e aggiorna le stime.
	 *
	 * @return array<int,array<string,mixed>> esiti
	 */
	public static function run( ?string $today = null ): array {
		$today = $today ?? Util::today();
		$out   = array();
		foreach ( Events::to_measure( $today ) as $e ) {
			$out[] = self::measure( $e );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $e
	 * @return array<string,mixed>
	 */
	public static function measure( array $e ): array {
		$start = (string) $e['start_date'];
		$end   = (string) $e['end_date'];
		$from  = Util::add_days( $start, -28 );
		$to    = Util::add_days( $end, 29 );

		// Ricavo per notte dalle prenotazioni vere (blocchi esclusi).
		$revenue = array();
		foreach ( Bookings::in_range( $from, $to ) as $b ) {
			if ( ! in_array( $b['status'], array( 'confirmed', 'request' ), true ) || (int) $b['nights'] < 1 ) {
				continue;
			}
			$per = (float) $b['total'] > 0 ? (float) $b['total'] / (int) $b['nights'] : 0.0;
			for ( $d = $b['arrival']; $d < $b['departure']; $d = Util::add_days( $d, 1 ) ) {
				$revenue[ $d ] = $per;
			}
		}
		// Notti con altri eventi o festività non fanno da confronto.
		$other = array();
		foreach ( array_merge( Events::between( $from, $to ), Holidays::between( $from, $to ) ) as $x ) {
			if ( (string) ( $x['id'] ?? '' ) === (string) $e['id'] ) {
				continue;
			}
			for ( $d = $x['start_date']; $d <= $x['end_date']; $d = Util::add_days( $d, 1 ) ) {
				$other[ $d ] = true;
			}
		}
		$event_nights = array();
		for ( $d = $start; $d <= $end; $d = Util::add_days( $d, 1 ) ) {
			$event_nights[] = $d;
		}
		$ramp       = max( 0, (int) Settings::get( 'pricing.event_ramp_days', 1 ) );
		$base_night = array();
		for ( $d = $from; $d < $to; $d = Util::add_days( $d, 1 ) ) {
			if ( $d >= Util::add_days( $start, -$ramp ) && $d <= Util::add_days( $end, $ramp ) ) {
				continue;
			}
			if ( ! isset( $other[ $d ] ) ) {
				$base_night[] = $d;
			}
		}
		$ev   = self::revpar( $event_nights, $revenue );
		$base = self::revpar( $base_night, $revenue );

		$old    = Engine::event_impact( $e );
		$result = array(
			'id'       => (int) $e['id'],
			'name'     => (string) $e['name'],
			'event'    => $ev,
			'baseline' => $base,
			'old'      => $old,
		);
		if ( $base['revpar'] <= 0 || $ev['n'] < 1 ) {
			// Niente con cui confrontare: lo segniamo come misurato senza cambiare la stima.
			Events::update( (int) $e['id'], array( 'observed_at' => Util::now_mysql() ) );
			Events::add_history( (array) Events::find( (int) $e['id'] ), array( 'type' => 'measure', 'note' => 'Dati insufficienti per misurare l\'effetto.' ) );
			$result['observed'] = null;
			return $result;
		}
		$observed = round( max( -50, min( 200, ( $ev['revpar'] / $base['revpar'] - 1 ) * 100 ) ), 1 );
		$w        = max( 0, min( 100, (int) Settings::get( 'pricing.learn_weight', 70 ) ) ) / 100;
		$new      = round( $w * $old + ( 1 - $w ) * $observed, 1 );
		Events::update(
			(int) $e['id'],
			array(
				'observed_impact' => $observed,
				'observed_at'     => Util::now_mysql(),
			)
		);
		Events::add_history(
			(array) Events::find( (int) $e['id'] ),
			array(
				'type'     => 'measure',
				'old'      => $old,
				'observed' => $observed,
				'new'      => $new,
				'occ'      => round( $ev['occ'] * 100 ),
				'base_occ' => round( $base['occ'] * 100 ),
			)
		);
		$result['observed'] = $observed;
		$result['new']      = $new;
		Log::info( 'pricing', 'Evento misurato: ' . $e['name'], array( 'previsto' => $old, 'osservato' => $observed, 'nuovo' => $new ) );

		if ( ! empty( $e['recurring'] ) ) {
			$result['next_id'] = self::propose_next_year( $e, $new );
		}
		return $result;
	}

	/**
	 * Ripropone un evento ricorrente l'anno dopo, stesso giorno della settimana.
	 *
	 * @param array<string,mixed> $e
	 */
	public static function propose_next_year( array $e, float $impact ): int {
		$start = Util::add_days( (string) $e['start_date'], 364 );
		$end   = Util::add_days( (string) $e['end_date'], 364 );
		if ( Events::find_similar( (string) $e['name'], $start ) ) {
			return 0;
		}
		$id = Events::create(
			array(
				'name'       => preg_replace( '/\b(19|20)\d{2}\b/', (string) ( (int) substr( $start, 0, 4 ) ), (string) $e['name'] ),
				'start_date' => $start,
				'end_date'   => $end,
				'location'   => (string) $e['location'],
				'distance_km' => $e['distance_km'],
				'category'   => (string) $e['category'],
				'impact'     => $impact,
				'min_stay'   => $e['min_stay'],
				'status'     => 'proposed',
				'source'     => 'recurring',
				'audience'   => (string) $e['audience'],
				'recurring'  => true,
				'source_url' => (string) $e['source_url'],
				'notes'      => 'Date stimate dall\'anno prima: il radar le verifica appena escono quelle ufficiali.',
			)
		);
		Events::add_history( (array) Events::find( $id ), array( 'type' => 'created', 'note' => 'Riproposto dall\'edizione del ' . substr( (string) $e['start_date'], 0, 4 ) . ' con impatto ' . $impact . '%.' ) );
		return $id;
	}
}
