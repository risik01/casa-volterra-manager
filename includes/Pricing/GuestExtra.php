<?php
namespace CVM\Pricing;

use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Verifier;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Supplemento per gli ospiti in più: una regola sola per il sito e per i portali.
 * Sul sito può essere in percentuale. Beds24 vuole una cifra fissa: la percentuale diventa euro sul prezzo tipico di una notte.
 */
final class GuestExtra {

	private const STATE = 'cvm_guest_extra';
	private const USE   = 2.0;  // Acqua, luce e consumi a notte per persona.
	private const EARN  = 1.2;  // Margine sul costo.
	private const FEES  = 0.18; // Commissione tipica di un portale.

	/** Sotto questa età il bambino non paga; da questa età conta come un adulto. */
	public static function free_age(): int {
		return max( 0, min( 18, (int) Settings::get( 'direct.child_free_age', 12 ) ) );
	}

	/** Chi paga, tra adulti e bambini del modulo (i bambini sono quelli sotto l'età gratuita). */
	public static function paying( int $adults, int $children ): int {
		return $adults + ( self::free_age() > 0 ? 0 : $children );
	}

	/** Prezzo di mezzo delle notti dei prossimi 12 mesi. */
	public static function typical(): float {
		$t = Util::today();
		$p = array_values( array_filter( array_map( 'floatval', array_column( Rates::range( 1, $t, Util::add_days( $t, 365 ) ), 'price' ) ) ) );
		sort( $p );
		return $p ? $p[ (int) floor( count( $p ) / 2 ) ] : 0.0;
	}

	/** Euro a notte per ospite in più da mandare ai portali. */
	public static function euro(): float {
		if ( (int) Settings::get( 'direct.extra_guest_from', 0 ) < 1 ) {
			return 0.0;
		}
		$fee = (float) Settings::get( 'direct.extra_guest_fee', 0 );
		return 'pct' === Settings::get( 'direct.extra_guest_unit', 'eur' ) ? round( self::typical() * min( 100, $fee ) / 100 ) : round( $fee, 2 );
	}

	/** Consiglio: copre biancheria e consumi del terzo ospite nel soggiorno più corto, più margine e commissione. @return array{cost:float,nights:int,eur:float,pct:float,typical:float} */
	public static function advice(): array {
		$n    = max( 1, (int) Settings::get( 'direct.min_nights_default', 2 ) );
		$cost = (float) Settings::get( 'direct.cost_bed', 12 ) + (float) Settings::get( 'direct.cost_towels', 4 );
		$eur  = ceil( ( $cost / $n + self::USE ) * self::EARN / ( 1 - self::FEES ) );
		$typ  = self::typical();
		return array( 'cost' => $cost, 'nights' => $n, 'eur' => $eur, 'pct' => $typ > 0 ? round( $eur / $typ * 100 ) : 0.0, 'typical' => $typ );
	}

	/** Regole attuali dei prezzi giornalieri su Beds24. @return array<int,array<string,mixed>> */
	private static function remote( object $api ): array {
		$out = array();
		foreach ( $api->get_price_rules() as $p ) {
			foreach ( (array) ( $p['roomTypes'] ?? array() ) as $r ) {
				if ( (string) ( $r['id'] ?? '' ) === (string) Settings::get( 'beds24.room_id', '' ) ) {
					foreach ( (array) ( $r['priceRules'] ?? array() ) as $x ) {
						$out[ (int) ( $x['id'] ?? 0 ) ] = (array) $x;
					}
				}
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $rule */
	private static function matches( array $rule, int $from, float $eur ): bool {
		$for = (array) ( $rule['priceFor'] ?? array() );
		return 'upToPerson' === ( $for['type'] ?? '' ) && $from === (int) ( $for['upToPersonValue'] ?? 0 ) && abs( (float) ( $rule['extraPerson'] ?? 0 ) - $eur ) < 0.005;
	}

	/** Prezzi giornalieri usati dal plugin. @return array<int,string> */
	public static function slots(): array {
		$s = array( ChannelPricing::base_slot() => 'Prezzo base' );
		foreach ( ChannelPricing::rules() as $r ) {
			$s[ $r['slot'] ] = $r['label'];
		}
		return $s;
	}

	/** Legge da Beds24 cosa ricevono i portali. @return array{at:int,ok:bool,eur:float,from:int,wrong:string[]} */
	public static function check(): array {
		$api   = Beds24Adapter::make()->api();
		$from  = (int) Settings::get( 'direct.extra_guest_from', 0 );
		$eur   = self::euro();
		$now   = self::remote( $api );
		$wrong = array();
		foreach ( self::slots() as $id => $label ) {
			if ( ! self::matches( $now[ $id ] ?? array(), $from, $eur ) ) {
				$wrong[] = $label;
			}
		}
		$s = array( 'at' => time(), 'ok' => ! $wrong, 'eur' => $eur, 'from' => $from, 'wrong' => $wrong );
		update_option( self::STATE, $s, false );
		return $s;
	}

	/** Manda la regola a Beds24 e rilegge per controllare. */
	public static function push(): string {
		$from = (int) Settings::get( 'direct.extra_guest_from', 0 );
		if ( $from < 1 ) {
			throw new \RuntimeException( 'Indica prima quanti ospiti sono compresi nel prezzo della notte.' );
		}
		$api = Beds24Adapter::make()->api();
		$eur = self::euro();
		$now = self::remote( $api );
		$new = array();
		foreach ( self::slots() as $id => $label ) {
			if ( ! self::matches( $now[ $id ] ?? array(), $from, $eur ) ) {
				$new[] = array( 'id' => $id, 'priceFor' => array( 'type' => 'upToPerson', 'upToPersonValue' => $from ), 'extraPerson' => $eur );
			}
		}
		if ( $new ) {
			$res = $api->set_price_rules( (int) Settings::get( 'beds24.property_id', 0 ), (int) Settings::get( 'beds24.room_id', 0 ), $new );
			if ( isset( $res['success'] ) && ! $res['success'] ) {
				throw new \RuntimeException( 'Beds24 non ha accettato il supplemento.' );
			}
		}
		$s = self::check();
		if ( ! $s['ok'] ) {
			throw new \RuntimeException( 'Beds24 ha risposto, ma il supplemento non risulta su: ' . implode( ', ', $s['wrong'] ) . '. Controllalo in Beds24 → Prices → Daily Price Rules.' );
		}
		Log::info( 'pricing', 'Supplemento ospiti inviato a Beds24', array( 'euro' => $eur, 'compresi' => $from ) );
		return 'Fatto: prezzo per ' . $from . ' ospiti, poi ' . Util::money( $eur ) . ' a notte per ogni ospite in più.';
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		try {
			if ( 'push' === $req->get_param( 'do' ) ) {
				return new \WP_REST_Response( array( 'ok' => true, 'message' => self::push() ) );
			}
			$s = self::check();
			return new \WP_REST_Response( array( 'ok' => true, 'message' => $s['ok'] ? 'I portali ricevono il supplemento giusto.' : 'Da aggiornare: ' . implode( ', ', $s['wrong'] ) . '.' ) );
		} catch ( \Throwable $e ) {
			$m = $e->getMessage();
			if ( preg_match( '/scope|permission|unauthori[sz]ed|\b40[13]\b/i', $m ) ) {
				$m = 'Il collegamento con Beds24 può leggere la struttura ma non modificarla. Rifai il codice invito aggiungendo la scrittura su "properties", oppure scrivi tu la cifra in Beds24. Risposta: ' . $m;
			}
			return new \WP_Error( 'cvm_error', $m, array( 'status' => 502 ) );
		}
	}

	/** Riquadro con consiglio, esempio e invio ai portali. */
	public static function box(): void {
		$a    = self::advice();
		$from = (int) Settings::get( 'direct.extra_guest_from', 0 );
		$fee  = (float) Settings::get( 'direct.extra_guest_fee', 0 );
		$pct  = 'pct' === Settings::get( 'direct.extra_guest_unit', 'eur' );
		$num  = static fn( float $v ): string => rtrim( rtrim( number_format( $v, 2, ',', '' ), '0' ), ',' );
		echo '<section class="cvm-card cvm-section" id="supplemento"><h2>Ospiti in più: consiglio e portali</h2>';
		echo '<p><strong>Consiglio: ' . esc_html( Util::money( $a['eur'] ) ) . ' a notte per ogni ospite oltre il secondo' . ( $a['pct'] > 0 ? ', circa il ' . esc_html( $num( $a['pct'] ) ) . '%' : '' ) . '.</strong> Preparare il secondo letto e gli asciugamani ti costa ' . esc_html( Util::money( $a['cost'] ) ) . ': in un soggiorno di ' . (int) $a['nights'] . ' notti il terzo ospite deve coprirli, con i consumi, un po\' di margine e la commissione del portale. Se cambi i costi qui sopra, il consiglio cambia.</p>';
		if ( $from > 0 && $a['typical'] > 0 ) {
			$max = max( $from, (int) Settings::get( 'property.max_guests', 4 ) );
			echo '<table class="widefat striped" style="max-width:620px"><thead><tr><th>Una notte da ' . esc_html( Util::money( $a['typical'] ) ) . '</th><th>Adesso</th><th>Con il consiglio</th></tr></thead><tbody>';
			for ( $g = $from; $g <= $max; $g++ ) {
				$x = $g - $from;
				echo '<tr><td>' . (int) $g . ' ospiti che pagano</td><td>' . esc_html( Util::money( $a['typical'] + $x * ( $pct ? $a['typical'] * $fee / 100 : $fee ) ) ) . '</td><td>' . esc_html( Util::money( $a['typical'] + $x * $a['eur'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		if ( Modules::enabled( 'beds24' ) ) {
			$s = get_option( self::STATE, array() );
			echo '<h3>Portali</h3><p>' . ( $from < 1 ? 'Adesso sui portali nessuno paga di più: indica quanti ospiti sono compresi.' : 'Ai portali va: prezzo per ' . (int) $from . ' ospiti, poi <strong>' . esc_html( Util::money( self::euro() ) ) . '</strong> a notte a testa.' . ( $pct ? ' Beds24 accetta solo una cifra fissa: è la tua percentuale sul prezzo di mezzo dell\'anno.' : '' ) ) . '</p>';
			if ( is_array( $s ) && ! empty( $s['at'] ) ) {
				$same = $s['ok'] && abs( $s['eur'] - self::euro() ) < 0.005 && $from === $s['from'];
				echo '<p class="' . ( $same ? 'cvm-ok' : '' ) . '">' . ( $same ? 'Ricevuto da Beds24, controllato il ' : 'Da rimandare. Ultimo controllo il ' ) . esc_html( wp_date( 'j M Y, H:i', (int) $s['at'] ) ) . '</p>';
			}
			echo '<div class="cvm-actions"><button type="button" class="button button-primary" data-cvm-post="guest-extra?do=push" data-reload="1">Invia il supplemento ai portali</button> <button type="button" class="button" data-cvm-post="guest-extra?do=check">Controlla</button></div><div class="cvm-result" aria-live="polite"></div>';
			$age = self::free_age();
			if ( $age > 0 ) {
				echo '<h3>Bambini sotto i ' . (int) $age . ' anni</h3><ul style="list-style:disc;padding-left:1.4em"><li><strong>Sito:</strong> non pagano, lo calcola da solo.</li><li><strong>Booking.com:</strong> l\'età gratuita si imposta nella extranet, tra le regole e le tariffe dei bambini.</li><li><strong>Airbnb:</strong> conta i bambini dai 2 anni come adulti e non si può cambiare. Per una famiglia puoi togliere tu il supplemento con un\'offerta speciale.</li><li><strong>Vrbo:</strong> controlla come li conta quando lo colleghi.</li></ul>';
			}
		}
		echo '</section>';
	}
}
