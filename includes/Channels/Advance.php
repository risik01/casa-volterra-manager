<?php
namespace CVM\Channels;

use CVM\Direct\Availability;
use CVM\Log;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Porta sui portali l'anticipo minimo della prenotazione diretta.
 *
 * Nei giorni in cui non si può più arrivare (oggi, con un giorno di anticipo) chiude
 * l'arrivo sul calendario di Beds24, che lo passa ai portali collegati. Non tocca
 * prezzi né notti minime, e non tocca i blocchi messi a mano su Beds24: riapre
 * soltanto i giorni che ha chiuso lui.
 */
final class Advance {

	public const STATE = 'cvm_advance_closed';

	/** Valore di Beds24 per "arrivo non ammesso". */
	public const CLOSED = 'noCheckIn';

	private const RECHECK = 6 * HOUR_IN_SECONDS;

	/**
	 * Giorni in cui l'arrivo va chiuso: da oggi al giorno prima del primo arrivo prenotabile.
	 *
	 * @return array<int,string>
	 */
	public static function dates( ?int $now = null ): array {
		if ( ! Settings::get( 'direct.advance_portals', true ) ) {
			return array();
		}
		$now   = $now ?? time();
		$first = Availability::first_arrival( $now );
		$out   = array();
		for ( $d = wp_date( 'Y-m-d', $now ), $i = 0; $d < $first && $i < 60; $d = Util::add_days( $d, 1 ), $i++ ) {
			$out[] = $d;
		}
		return $out;
	}

	/**
	 * @return array{want:array<int,string>,own:array<int,string>,checked:int,error:string}
	 */
	public static function state( ?int $now = null ): array {
		$today = wp_date( 'Y-m-d', $now ?? time() );
		$raw   = get_option( self::STATE, array() );
		$raw   = is_array( $raw ) ? $raw : array();
		$days  = static function ( $list ) use ( $today ): array {
			$list = array_filter( (array) $list, static fn( $d ) => is_string( $d ) && Util::is_date( $d ) && $d >= $today );
			sort( $list );
			return array_values( array_unique( $list ) );
		};
		return array(
			'want'    => $days( $raw['want'] ?? array() ),
			'own'     => $days( $raw['own'] ?? array() ),
			'checked' => (int) ( $raw['checked'] ?? 0 ),
			'error'   => (string) ( $raw['error'] ?? '' ),
		);
	}

	public static function tick(): void {
		self::apply();
	}

	/**
	 * Allinea Beds24. Chiama Beds24 solo quando i giorni cambiano (a mezzanotte, o se cambia
	 * l'impostazione) e per un controllo ogni sei ore.
	 *
	 * @return array{changed:bool,closed:array<int,string>,opened:array<int,string>,skipped:bool}
	 */
	public static function apply( bool $force = false, ?int $now = null ): array {
		$now   = $now ?? time();
		$none  = array(
			'changed' => false,
			'closed'  => array(),
			'opened'  => array(),
			'skipped' => true,
		);
		$state = self::state( $now );
		$want  = self::dates( $now );
		if ( ! $force && $want === $state['want'] && '' === $state['error'] && $now - $state['checked'] < self::RECHECK ) {
			return $none;
		}
		if ( ! $want && ! $state['own'] ) {
			update_option( self::STATE, array( 'want' => array(), 'own' => array(), 'checked' => $now, 'error' => '' ), false );
			return $none;
		}
		$adapter = Beds24Adapter::make();
		if ( ! $adapter->is_ready() ) {
			return $none;
		}

		$all = array_values( array_unique( array_merge( $want, $state['own'] ) ) );
		sort( $all );
		$closed = array();
		$opened = array();
		$own    = array();
		try {
			$current = $adapter->fetch_overrides( $all[0], $all[ count( $all ) - 1 ] );
			$set     = array();
			foreach ( $want as $d ) {
				$o = strtolower( (string) ( $current[ $d ] ?? '' ) );
				if ( '' === $o || 'none' === $o ) {
					$set[ $d ] = self::CLOSED;
					$closed[]  = $d;
					$own[]     = $d;
				} elseif ( strtolower( self::CLOSED ) === $o && in_array( $d, $state['own'], true ) ) {
					$own[] = $d; // Già chiuso da noi.
				}
				// Qualsiasi altro blocco è stato messo a mano su Beds24: resta com'è.
			}
			foreach ( array_diff( $state['own'], $want ) as $d ) {
				if ( strtolower( self::CLOSED ) === strtolower( (string) ( $current[ $d ] ?? '' ) ) ) {
					$set[ $d ] = 'none';
					$opened[]  = $d;
				}
			}
			if ( $set ) {
				$adapter->push_overrides( $set );
			}
		} catch ( \Throwable $e ) {
			// Lo stato resta quello di prima: si riprova al prossimo giro. Nel registro una volta sola.
			if ( $e->getMessage() !== $state['error'] ) {
				Log::warning( 'beds24', 'Anticipo minimo non portato sui portali, riprovo: ' . $e->getMessage() );
			}
			update_option(
				self::STATE,
				array(
					'want'    => $state['want'],
					'own'     => $state['own'],
					'checked' => $state['checked'],
					'error'   => $e->getMessage(),
				),
				false
			);
			return $none;
		}

		update_option(
			self::STATE,
			array(
				'want'    => $want,
				'own'     => $own,
				'checked' => $now,
				'error'   => '',
			),
			false
		);
		if ( $closed ) {
			Log::info( 'beds24', 'Arrivo chiuso sui portali nei giorni troppo vicini (anticipo minimo)', array( 'giorni' => $closed ) );
		}
		if ( $opened ) {
			Log::info( 'beds24', 'Arrivo riaperto sui portali', array( 'giorni' => $opened ) );
		}
		return array(
			'changed' => (bool) ( $closed || $opened ),
			'closed'  => $closed,
			'opened'  => $opened,
			'skipped' => false,
		);
	}

	/**
	 * Riga per le pagine di amministrazione.
	 */
	public static function line( ?int $now = null ): string {
		$state = self::state( $now );
		if ( ! Settings::get( 'direct.advance_portals', true ) ) {
			return 'Sui portali l\'anticipo minimo non viene imposto dal plugin.';
		}
		if ( '' !== $state['error'] ) {
			return 'Sui portali: Beds24 non ha ancora accettato la chiusura dell\'arrivo, riprovo ogni 5 minuti.';
		}
		$days = self::dates( $now );
		if ( ! $days ) {
			return 'Sui portali: oggi si può ancora arrivare.';
		}
		$n = count( $days );
		return 1 === $n
			? 'Sui portali: arrivo chiuso per oggi, si prenota da domani in poi.'
			: sprintf( 'Sui portali: arrivo chiuso per i prossimi %d giorni.', $n );
	}
}
