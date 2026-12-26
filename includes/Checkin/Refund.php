<?php
namespace CVM\Checkin;

use CVM\Admin\Admin;
use CVM\Direct\Stripe;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * Rimborso della tassa di soggiorno: tutta, per persona o un importo a scelta.
 *
 * tax_paid è quanto resta incassato. Quello che si restituisce oltre l'eventuale
 * eccedenza finisce in tax_waived, così all'ospite non viene richiesto di pagare di nuovo.
 */
final class Refund {

	/** @param array<string,mixed> $row @return array{payments:array<int,array<string,mixed>>,refunds:array<int,array<string,mixed>>} */
	public static function log( array $row ): array {
		$l = json_decode( (string) ( $row['tax_log'] ?? '' ), true );
		$l = array( 'payments' => array_values( (array) ( $l['payments'] ?? array() ) ), 'refunds' => array_values( (array) ( $l['refunds'] ?? array() ) ) );
		$i = (string) $row['stripe_intent'];
		if ( '' !== $i && 'stripe' === $row['tax_method'] && ! in_array( $i, array_column( $l['payments'], 'intent' ), true ) ) {
			// Pagamenti registrati prima che esistesse questo elenco.
			$known           = array_sum( array_map( static fn( $p ) => $p['amount'] - $p['refunded'], $l['payments'] ) );
			$l['payments'][] = array( 'intent' => $i, 'mode' => (string) $row['stripe_mode'], 'amount' => max( 0.0, round( (float) $row['tax_paid'] - $known, 2 ) ), 'refunded' => 0.0 );
		}
		return $l;
	}

	/** Un pagamento con la carta appena registrato. */
	public static function paid( int $id, string $intent, string $mode, float $amount ): void {
		$l = json_decode( (string) ( Store::get( $id )['tax_log'] ?? '' ), true );
		$l = is_array( $l ) ? $l : array( 'payments' => array(), 'refunds' => array() );
		$l['payments'][] = array( 'intent' => $intent, 'mode' => $mode, 'amount' => $amount, 'refunded' => 0.0 );
		Store::put( $id, array( 'tax_log' => (string) wp_json_encode( $l ) ) );
	}

	/** Quanto si può ancora restituire sulla carta. @param array<string,mixed> $row */
	public static function on_card( array $row ): float {
		return round( min( (float) $row['tax_paid'], array_sum( array_map( static fn( $p ) => max( 0.0, $p['amount'] - $p['refunded'] ), self::log( $row )['payments'] ) ) ), 2 );
	}

	/** @param array<string,mixed> $row */
	public static function max( array $row ): float {
		$card = self::on_card( $row );
		return $card > 0 ? $card : round( (float) $row['tax_paid'], 2 );
	}

	/** Impronta della persona: serve a non rimborsarla due volte, senza salvarne il nome. @param array<string,mixed> $g */
	private static function key( array $g ): string {
		return substr( wp_hash( 'cvm-tax|' . wp_json_encode( array( $g['last'] ?? '', $g['first'] ?? '', $g['birth'] ?? '' ) ) ), 0, 12 );
	}

	/** Le persone che pagano, con la loro quota. @param array<string,mixed> $b @param array<string,mixed> $row @return array<int,array{key:string,name:string,share:float,done:bool}> */
	public static function people( array $b, array $row ): array {
		$g = Store::guests( $row );
		if ( ! $g ) {
			return array();
		}
		$share = round( Tax::compute( $b, $g )['nights'] * Tax::rate( (string) $b['arrival'] ), 2 );
		$done  = array_merge( array(), ...array_map( static fn( $r ) => (array) ( $r['guests'] ?? array() ), self::log( $row )['refunds'] ) );
		$out   = array();
		foreach ( $g as $i => $p ) {
			if ( '' === Tax::reason( $p, (string) $b['arrival'] ) ) {
				$k     = self::key( $p );
				$out[] = array( 'key' => $k, 'name' => Vault::open() ? trim( ( $p['first'] ?? '' ) . ' ' . ( $p['last'] ?? '' ) ) : ( 'Ospite ' . ( $i + 1 ) ), 'share' => $share, 'done' => in_array( $k, $done, true ) );
			}
		}
		return $out;
	}

	/** Un rimborso alla volta per prenotazione. Scade da solo dopo due minuti, se il server si ferma a metà. */
	private static function lock( int $id ): void {
		global $wpdb;
		for ( $i = 0; $i < 20; $i++ ) {
			$now = time();
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s", 'cvm_taxrf_' . $id, (string) $now ) );
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'cvm_taxrf_' . $id, (string) ( $now + 120 ) ) ) ) {
				return;
			}
			usleep( 500000 );
		}
		throw new \RuntimeException( 'C\'è già un rimborso in corso: aspetta un minuto e ricarica la pagina.' );
	}

	private static function unlock( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", 'cvm_taxrf_' . $id ) );
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $in what: all | guests | amount
	 */
	public static function run( array $b, array $in ): string {
		$id = (int) $b['id'];
		self::lock( $id );
		try {
			$row  = Store::get( $id );
			$max  = self::max( $row );
			$card = self::on_card( $row ) > 0;
			if ( $max < 0.01 ) {
				throw new \RuntimeException( 'Non c\'è nulla da rimborsare.' );
			}
			$keys = array();
			switch ( (string) ( $in['what'] ?? '' ) ) {
				case 'all':
					$amount = $max;
					$keys   = array_column( array_filter( self::people( $b, $row ), static fn( $p ) => ! $p['done'] ), 'key' );
					break;
				case 'guests':
					$pick   = array_map( 'strval', array_filter( (array) ( $in['guests'] ?? array() ), 'is_scalar' ) );
					$sel    = array_filter( self::people( $b, $row ), static fn( $p ) => ! $p['done'] && in_array( $p['key'], $pick, true ) );
					$keys   = array_column( $sel, 'key' );
					$amount = round( array_sum( array_column( $sel, 'share' ) ), 2 );
					if ( ! $keys ) {
						throw new \RuntimeException( 'Scegli almeno una persona.' );
					}
					break;
				case 'amount':
					$v = str_replace( ',', '.', trim( is_scalar( $in['amount'] ?? null ) ? (string) $in['amount'] : '' ) );
					if ( ! preg_match( '/^\d{1,5}(\.\d{1,2})?$/', $v ) || (float) $v < 0.01 ) {
						throw new \RuntimeException( 'Scrivi un importo, per esempio 4,00.' );
					}
					$amount = (float) $v;
					break;
				default:
					throw new \RuntimeException( 'Scegli quanto rimborsare.' );
			}
			if ( $amount > $max + 0.001 ) {
				throw new \RuntimeException( 'Puoi rimborsare al massimo ' . Util::money( $max ) . '.' );
			}
			// L'importo confermato sullo schermo deve essere quello che parte.
			if ( isset( $in['expect'] ) && abs( (float) $in['expect'] - $amount ) > 0.001 ) {
				throw new \RuntimeException( 'L\'importo nel frattempo è cambiato: ricarica la pagina.' );
			}
			if ( ! $card ) {
				self::book( $b, $amount, 'manuale', $keys );
				Log::info( 'checkin', 'Tassa di soggiorno restituita a mano', array( 'booking_id' => $id, 'importo' => $amount ) );
				return Util::money( $amount ) . ' segnati come restituiti.';
			}
			$todo = self::log( $row )['payments'];
			foreach ( $todo as $p ) {
				// Se qualcuno ha già rimborsato da Stripe, prima ci si allinea e si fa ricontrollare.
				$real = self::on_stripe_refunded( $p );
				if ( $real > $p['refunded'] + 0.001 ) {
					self::record( $b, (string) $p['intent'], $real );
					throw new \RuntimeException( 'Su Stripe risultano già rimborsati ' . Util::money( $real ) . ' che qui mancavano. Ora sono registrati: ricarica la pagina e controlla. Non ho rimborsato altro.' );
				}
			}
			$left = $amount;
			foreach ( array_reverse( $todo ) as $p ) {
				$part = round( min( $left, $p['amount'] - $p['refunded'] ), 2 );
				if ( $part < 0.01 ) {
					continue;
				}
				Stripe::make( (string) $p['mode'] )->refund( (string) $p['intent'], Stripe::cents( $part ), 'cvm-taxrf-' . Util::uuid4() );
				self::record( $b, (string) $p['intent'], round( $p['refunded'] + $part, 2 ), $keys );
				$left = round( $left - $part, 2 );
			}
			Log::info( 'checkin', 'Tassa di soggiorno rimborsata', array( 'booking_id' => $id, 'importo' => $amount ) );
			return 'Rimborsati ' . Util::money( $amount ) . ' sulla carta dell\'ospite.';
		} finally {
			self::unlock( $id );
		}
	}

	/** @param array<string,mixed> $p */
	private static function on_stripe_refunded( array $p ): float {
		$sum = 0;
		foreach ( (array) ( Stripe::make( (string) $p['mode'] )->request( 'GET', '/refunds', array( 'payment_intent' => (string) $p['intent'], 'limit' => 100 ) )['data'] ?? array() ) as $r ) {
			$sum += in_array( $r['status'] ?? '', array( 'failed', 'canceled' ), true ) ? 0 : (int) $r['amount'];
		}
		return Stripe::from_cents( $sum );
	}

	/** Porta il rimborsato di un pagamento al totale detto da Stripe: ripeterlo non cambia nulla. @param array<string,mixed> $b @param string[] $keys */
	private static function record( array $b, string $intent, float $total, array $keys = array() ): void {
		$l = self::log( Store::get( (int) $b['id'] ) );
		foreach ( $l['payments'] as &$p ) {
			if ( $p['intent'] === $intent && $total > $p['refunded'] + 0.001 ) {
				$delta         = round( $total - $p['refunded'], 2 );
				$p['refunded'] = $total;
				unset( $p );
				self::book( $b, $delta, 'stripe', $keys, $l );
				return;
			}
		}
	}

	/** @param array<string,mixed> $b @param string[] $keys @param array<string,mixed>|null $l */
	private static function book( array $b, float $amount, string $how, array $keys, ?array $l = null ): void {
		$s              = Service::state( $b );
		$row            = $s['row'];
		$l            ??= self::log( $row );
		$l['refunds'][] = array( 'at' => Util::now_mysql(), 'amount' => $amount, 'how' => $how, 'guests' => array_values( $keys ) );
		$over           = max( 0.0, $s['paid'] - $s['due'] );
		Store::put(
			(int) $b['id'],
			array(
				'tax_paid'     => max( 0.0, round( $s['paid'] - $amount, 2 ) ),
				'tax_refunded' => round( (float) $row['tax_refunded'] + $amount, 2 ),
				'tax_waived'   => round( (float) $row['tax_waived'] + max( 0.0, $amount - $over ), 2 ),
				'tax_log'      => (string) wp_json_encode( $l ),
			)
		);
	}

	/** Rimborso fatto direttamente su Stripe (webhook charge.refunded). */
	public static function from_stripe( string $intent, float $total ): void {
		global $wpdb;
		if ( '' === $intent ) {
			return;
		}
		$row = Store::where( 'stripe_intent = %s OR tax_log LIKE %s LIMIT 1', array( $intent, '%' . $wpdb->esc_like( '"' . $intent . '"' ) . '%' ) )[0] ?? null;
		$b   = $row ? Bookings::find( (int) $row['booking_id'] ) : null;
		if ( ! $b ) {
			return;
		}
		self::lock( (int) $b['id'] );
		try {
			self::record( $b, $intent, $total );
		} finally {
			self::unlock( (int) $b['id'] );
		}
	}

	/** Riquadro nella scheda dell'ospite. @param array<string,mixed> $b @param array<string,mixed> $s */
	public static function card( array $b, array $s ): void {
		$row = $s['row'];
		$max = self::max( $row );
		$log = self::log( $row )['refunds'];
		if ( $max < 0.01 && ! $log ) {
			return;
		}
		echo '<section class="cvm-card cvm-section" id="rimborso" data-ci-booking="' . (int) $b['id'] . '"><h2>Rimborso tassa di soggiorno</h2>';
		echo '<p>Dovuta ' . esc_html( Util::money( $s['due'] ) ) . ' · incassata ' . esc_html( Util::money( $s['paid'] ) ) . ( $row['tax_refunded'] > 0 ? ' · già rimborsata ' . esc_html( Util::money( (float) $row['tax_refunded'] ) ) : '' ) . '</p>';
		foreach ( $log as $r ) {
			echo '<p>✓ ' . esc_html( Util::money( (float) $r['amount'] ) . ( 'stripe' === $r['how'] ? ' rimborsati sulla carta' : ' restituiti a mano' ) . ' il ' . Admin::format_dt( (string) $r['at'] ) ) . '</p>';
		}
		if ( $max >= 0.01 ) {
			$card   = self::on_card( $row ) > 0;
			$people = self::people( $b, $row );
			$over   = min( $max, max( 0.0, round( $s['paid'] - $s['due'], 2 ) ) );
			echo '<fieldset data-ci-refund data-max="' . esc_attr( number_format( $max, 2, '.', '' ) ) . '" data-card="' . ( $card ? 1 : 0 ) . '">';
			echo '<label class="cvm-check"><input type="radio" name="cvm_rf" value="all"' . ( $over > 0 ? '' : ' checked' ) . '> Tutta: ' . esc_html( Util::money( $max ) ) . '</label>';
			if ( $people ) {
				echo '<label class="cvm-check"><input type="radio" name="cvm_rf" value="guests"> Solo per alcune persone</label><div style="margin:0 0 8px 26px">';
				foreach ( $people as $p ) {
					echo '<label class="cvm-check"><input type="checkbox" value="' . esc_attr( $p['key'] ) . '" data-share="' . esc_attr( number_format( $p['share'], 2, '.', '' ) ) . '"' . disabled( $p['done'], true, false ) . '> ' . esc_html( $p['name'] . ' · ' . Util::money( $p['share'] ) . ( $p['done'] ? ' (già rimborsata)' : '' ) ) . '</label>';
				}
				echo '</div>';
			}
			echo '<label class="cvm-check"><input type="radio" name="cvm_rf" value="amount"' . ( $over > 0 ? ' checked' : '' ) . '> Un altro importo <input type="text" inputmode="decimal" class="small-text" aria-label="Importo da rimborsare" placeholder="0,00" value="' . ( $over > 0 ? esc_attr( number_format( $over, 2, ',', '' ) ) : '' ) . '"> €</label></fieldset>';
			echo '<p><button type="button" class="button button-primary" data-ci-refund-go>' . ( $card ? 'Rimborsa sulla carta' : 'Segna come restituita' ) . '</button> <span class="cvm-result" aria-live="polite"></span></p>';
			echo '<p class="description">' . ( $card ? 'I soldi tornano sulla carta usata dall\'ospite.' : 'Era stata incassata a mano: qui la segni soltanto, i soldi li restituisci tu.' ) . ' Le persone comunicate al Comune non cambiano: se qualcuno non è venuto, correggi anche il modulo.</p>';
		}
		echo '</section>';
	}
}
