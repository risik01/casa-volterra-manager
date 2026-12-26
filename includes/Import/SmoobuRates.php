<?php
namespace CVM\Import;

use CVM\Log;
use CVM\Pricing\Publisher;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Copia nel calendario i prezzi che oggi ci sono su Smoobu (quelli di PriceLabs). Su Smoobu legge soltanto. */
final class SmoobuRates {

	/** @return array<string,array{price:float,min_stay?:int}> */
	public static function read( SmoobuClient $c, string $from, string $to ): array {
		$apt = (string) Settings::get( 'smoobu.apartment_id', '' );
		if ( '' === $apt ) {
			throw new \RuntimeException( 'Scegli prima l\'appartamento in Collegamenti → Smoobu.' );
		}
		$out = array();
		for ( $a = $from; $a <= $to; $a = Util::add_days( $b, 1 ) ) {
			$b    = min( Util::add_days( $a, 89 ), $to );
			$json = $c->request( 'GET', '/api/rates', array( 'apartments' => array( $apt ), 'start_date' => $a, 'end_date' => $b ) );
			foreach ( (array) ( $json['data'][ $apt ] ?? array() ) as $d => $v ) {
				$p = is_array( $v ) ? (float) ( $v['price'] ?? 0 ) : 0.0;
				if ( ! Util::is_date( (string) $d ) || $d < $from || $d > $to || $p <= 0 ) {
					continue;
				}
				$out[ $d ] = array( 'price' => round( $p, 2 ) );
				$m         = (int) ( $v['min_length_of_stay'] ?? 0 );
				if ( $m >= 1 && $m <= 60 ) {
					$out[ $d ]['min_stay'] = $m;
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		$t = Util::today();
		try {
			$days = self::read( SmoobuClient::from_settings(), $t, Util::add_days( $t, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) ) );
			if ( ! $days ) {
				throw new \RuntimeException( 'Smoobu non ha restituito nessun prezzo.' );
			}
			$now = Rates::range( 1, $t, Util::add_days( $t, 800 ) );
			$sum = array();
			foreach ( $days as $d => $v ) {
				$m = substr( $d, 0, 7 );
				$sum[ $m ][0][] = $v['price'];
				if ( ! empty( $now[ $d ]['price'] ) ) {
					$sum[ $m ][1][] = (float) $now[ $d ]['price'];
				}
			}
			$txt = array();
			foreach ( $sum as $m => $s ) {
				$avg   = static fn( array $x ): string => $x ? (string) round( array_sum( $x ) / count( $x ) ) : '—';
				$txt[] = wp_date( 'M', (int) strtotime( $m . '-15 12:00 UTC' ) ) . ' ' . $avg( $s[1] ?? array() ) . '→' . $avg( $s[0] );
			}
			$line = count( $days ) . ' giorni. Prezzo medio, adesso→Smoobu: ' . implode( ', ', $txt ) . '.';
			if ( 'copy' !== $req->get_param( 'do' ) ) {
				return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Da copiare ' . $line ) );
			}
			$r = Publisher::publish( $days, 'smoobu', null );
			Log::info( 'pricing', 'Prezzi copiati da Smoobu', array( 'giorni' => count( $days ), 'inviati' => $r['pushed'] ) );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Copiati ' . $line . ( $r['pushed'] ? ' Inviati a Beds24.' : ' NON inviati a Beds24. ' . $r['warning'] ) ) );
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'cvm_error', $e->getMessage(), array( 'status' => 502 ) );
		}
	}

	public static function card(): void {
		echo '<section class="cvm-card cvm-section" id="copia-smoobu"><h2>Porta qui i prezzi di Smoobu</h2><p>Copia i prezzi e i soggiorni minimi che oggi vedono gli ospiti, compresi quelli calcolati da PriceLabs, e li manda a Beds24. Serve per il passaggio: così sui portali non cambia nulla. Su Smoobu non viene modificato niente.</p><div class="cvm-actions"><button type="button" class="button" data-cvm-post="smoobu-rates?do=preview">Confronta</button> <button type="button" class="button button-primary" data-cvm-post="smoobu-rates?do=copy" data-confirm="Sostituire i prezzi del calendario con quelli di Smoobu?">Copia i prezzi</button></div><div class="cvm-result" aria-live="polite"></div></section>';
	}
}
