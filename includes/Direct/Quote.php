<?php
namespace CVM\Direct;

use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Preventivo di un soggiorno diretto: notti, sconti, extra, pulizie, acconto e saldo.
 * Lo stesso calcolo serve al widget (anteprima) e alla prenotazione (importo da pagare),
 * così l'ospite paga esattamente quello che ha visto.
 */
final class Quote {

	/**
	 * Legge e ripulisce i parametri dal widget.
	 *
	 * @param array<string,mixed> $in
	 * @return array<string,mixed>
	 */
	public static function input( array $in ): array {
		$extras = array();
		foreach ( (array) ( $in['extras'] ?? array() ) as $k => $v ) {
			// Accetta sia [{id, qty}] sia {id: qty}.
			if ( is_array( $v ) ) {
				$id  = sanitize_key( (string) ( $v['id'] ?? '' ) );
				$qty = (int) ( $v['qty'] ?? 0 );
			} else {
				$id  = sanitize_key( (string) $k );
				$qty = (int) $v;
			}
			if ( '' !== $id && $qty > 0 ) {
				$extras[ $id ] = min( 20, $qty );
			}
		}
		return array(
			'arrival'   => Util::to_date( (string) ( $in['arrival'] ?? '' ) ),
			'departure' => Util::to_date( (string) ( $in['departure'] ?? '' ) ),
			'adults'    => max( 0, min( 30, (int) ( $in['adults'] ?? 2 ) ) ),
			'children'  => max( 0, min( 30, (int) ( $in['children'] ?? 0 ) ) ),
			'infants'   => max( 0, min( 10, (int) ( $in['infants'] ?? 0 ) ) ),
			'pets'      => max( 0, min( 5, (int) ( $in['pets'] ?? 0 ) ) ),
			'extras'    => $extras,
			'promo'     => strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $in['promo'] ?? '' ) ) ),
		);
	}

	/**
	 * @param array<string,mixed> $in Parametri già passati da input().
	 * @return array<string,mixed>
	 */
	public static function calculate( array $in, string $lang, int $exclude_id = 0, ?int $now = null ): array {
		$currency = (string) Settings::get( 'property.currency', 'EUR' );
		$errors   = array();
		$add      = static function ( string $code, array $vars = array() ) use ( &$errors, $lang ): void {
			$errors[] = array(
				'code'    => $code,
				'message' => Texts::get( 'err_' . $code, $lang, $vars ),
			);
		};

		$check = Availability::check( $in['arrival'], $in['departure'], $exclude_id, $now );
		foreach ( $check['errors'] as $e ) {
			$add( $e['code'], $e['vars'] );
		}

		// Ospiti.
		$max_guests = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$counted    = $in['adults'] + $in['children'] + ( Settings::get( 'direct.infants_count', false ) ? $in['infants'] : 0 );
		if ( $in['adults'] < 1 ) {
			$add( 'adults' );
		} elseif ( $counted > $max_guests ) {
			$add( 'guests', array( 'n' => $max_guests ) );
		}
		if ( $in['children'] > 0 && ! Settings::get( 'direct.allow_children', true ) ) {
			$add( 'no_children' );
		}
		if ( $in['infants'] > 0 && ! Settings::get( 'direct.allow_infants', true ) ) {
			$add( 'no_infants' );
		}
		if ( $in['pets'] > 0 && ! Settings::get( 'direct.allow_pets', false ) ) {
			$add( 'no_pets' );
		}

		$n_nights = Util::is_date( $in['arrival'] ) && Util::is_date( $in['departure'] ) && $in['departure'] > $in['arrival'] ? Util::nights( $in['arrival'], $in['departure'] ) : 0;
		$nightly  = $check['nights'];
		$lines    = array();
		$accom    = round( array_sum( $nightly ), 2 );

		$lines[] = array(
			'key'    => 'accommodation',
			'label'  => Texts::get( 'line_accommodation', $lang, array( 'nights' => Texts::nights( $n_nights, $lang ) ) ),
			'amount' => $accom,
		);

		// Sconto soggiorno lungo: vale il maggiore.
		$los_pct = 0.0;
		if ( $n_nights >= 28 ) {
			$los_pct = max( $los_pct, (float) Settings::get( 'direct.monthly_discount_pct', 0 ) );
		}
		if ( $n_nights >= 7 ) {
			$los_pct = max( $los_pct, (float) Settings::get( 'direct.weekly_discount_pct', 0 ) );
		}
		$los = $los_pct > 0 ? round( $accom * $los_pct / 100, 2 ) : 0.0;
		if ( $los > 0 ) {
			$lines[] = array(
				'key'    => 'los_discount',
				'label'  => Texts::get( 'line_los_discount', $lang, array( 'pct' => rtrim( rtrim( number_format( $los_pct, 1, ',', '' ), '0' ), ',' ) ) ),
				'amount' => -$los,
			);
		}

		// Codice sconto, sul soggiorno dopo lo sconto lungo.
		$promo_out = null;
		if ( '' !== $in['promo'] ) {
			$promo = self::find_promo( $in['promo'] );
			$valid = $promo && ( '' === $promo['valid_until'] || Util::today() <= $promo['valid_until'] )
				&& ( 0 === (int) $promo['max_uses'] || Bookings::promo_uses( $promo['code'] ) < (int) $promo['max_uses'] );
			if ( ! $valid ) {
				$add( 'promo' );
				$promo_out = array(
					'code' => $in['promo'],
					'ok'   => false,
				);
			} elseif ( $n_nights > 0 && $n_nights < (int) $promo['min_nights'] ) {
				$add( 'promo_min', array( 'n' => (int) $promo['min_nights'] ) );
				$promo_out = array(
					'code' => $in['promo'],
					'ok'   => false,
				);
			} else {
				$base   = $accom - $los;
				$amount = 'percent' === $promo['type'] ? round( $base * (float) $promo['value'] / 100, 2 ) : min( $base, (float) $promo['value'] );
				if ( $amount > 0 ) {
					$lines[] = array(
						'key'    => 'promo',
						'label'  => Texts::get( 'line_promo', $lang, array( 'code' => $promo['code'] ) ),
						'amount' => -$amount,
					);
				}
				$promo_out = array(
					'code'   => $promo['code'],
					'ok'     => true,
					'amount' => $amount,
				);
			}
		}

		// Ospiti oltre la soglia.
		$from = (int) Settings::get( 'direct.extra_guest_from', 0 );
		$fee  = (float) Settings::get( 'direct.extra_guest_fee', 0 );
		$paying_guests = $in['adults'] + $in['children'];
		$over          = \CVM\Pricing\GuestExtra::paying( $in['adults'], $in['children'] ) - $from; // I bambini piccoli non pagano il supplemento.
		if ( $from > 0 && $fee > 0 && $over > 0 && $n_nights > 0 ) {
			$lines[] = array(
				'key'    => 'extra_guests',
				'label'  => Texts::get( 'line_extra_guests', $lang ),
				// In percentuale si calcola sul prezzo delle notti già scontato per il sito.
				'amount' => round( $over * ( 'pct' === Settings::get( 'direct.extra_guest_unit', 'eur' ) ? $accom * min( 100, $fee ) / 100 : $fee * $n_nights ), 2 ),
			);
		}

		$cleaning = (float) Settings::get( 'direct.cleaning_fee', 0 );
		if ( $cleaning > 0 ) {
			$lines[] = array(
				'key'    => 'cleaning',
				'label'  => Texts::get( 'line_cleaning', $lang ),
				'amount' => round( $cleaning, 2 ),
			);
		}

		// Mai più caro di un portale. Si guarda il soggiorno con pulizie e supplementi, prima di animali ed extra.
		if ( $n_nights > 0 ) {
			$guard = Guard::discount( $in['arrival'], $in['departure'], array_values( $nightly ), \CVM\Pricing\GuestExtra::paying( $in['adults'], $in['children'] ), array_sum( array_column( array_filter( $lines, static fn( $l ) => 'promo' !== $l['key'] ), 'amount' ) ) ); // Il codice sconto si toglie in più.
			if ( $guard['off'] > 0 ) {
				$lines[] = array(
					'key'    => 'guard',
					'label'  => Texts::get( 'line_guard', $lang ),
					'amount' => -$guard['off'],
				);
			}
		}

		$pet_fee = (float) Settings::get( 'direct.pet_fee', 0 );
		if ( $in['pets'] > 0 && $pet_fee > 0 ) {
			$lines[] = array(
				'key'    => 'pets',
				'label'  => Texts::get( 'line_pets', $lang ),
				'amount' => round( $pet_fee, 2 ),
			);
		}

		// Extra scelti.
		$extras_out = array();
		foreach ( self::extras() as $x ) {
			$qty = (int) ( $in['extras'][ $x['id'] ] ?? 0 );
			if ( $qty < 1 ) {
				continue;
			}
			$qty    = min( $qty, (int) $x['max'] );
			$amount = match ( $x['unit'] ) {
				'night'       => $x['price'] * $qty * $n_nights,
				'guest'       => $x['price'] * $paying_guests,
				'guest_night' => $x['price'] * $paying_guests * $n_nights,
				default       => $x['price'] * $qty,
			};
			$name         = ( 'en' === $lang && '' !== $x['name_en'] ) ? $x['name_en'] : $x['name'];
			$extras_out[] = array(
				'id'     => $x['id'],
				'name'   => $name,
				'qty'    => in_array( $x['unit'], array( 'stay', 'night' ), true ) ? $qty : 1,
				'amount' => round( $amount, 2 ),
			);
			$lines[]      = array(
				'key'    => 'extra:' . $x['id'],
				'label'  => $name . ( $qty > 1 && in_array( $x['unit'], array( 'stay', 'night' ), true ) ? ' × ' . $qty : '' ),
				'amount' => round( $amount, 2 ),
			);
		}

		$total    = round( max( 0, array_sum( array_column( $lines, 'amount' ) ) ), 2 );
		$schedule = self::schedule( $total, $in['arrival'], $now );

		return array(
			'ok'          => ! $errors,
			'errors'      => $errors,
			'arrival'     => $in['arrival'],
			'departure'   => $in['departure'],
			'nights'      => $n_nights,
			'min_stay'    => $check['min_stay'],
			'guests'      => array(
				'adults'   => $in['adults'],
				'children' => $in['children'],
				'infants'  => $in['infants'],
				'pets'     => $in['pets'],
			),
			'nightly'     => $nightly,
			'lines'       => $lines,
			'extras'      => $extras_out,
			'promo'       => $promo_out,
			'promo_code'  => $promo_out && $promo_out['ok'] ? $promo_out['code'] : '',
			'total'       => $total,
			'currency'    => $currency,
			'schedule'    => $schedule,
			'security'    => Settings::get( 'direct.security_enabled', false ) ? round( (float) Settings::get( 'direct.security_amount', 0 ), 2 ) : 0.0,
			'lang'        => $lang,
		);
	}

	/**
	 * Acconto ora e saldo prima dell'arrivo, oppure tutto subito.
	 *
	 * @return array{mode:string,now:float,later:float,later_date:string}
	 */
	public static function schedule( float $total, string $arrival, ?int $now = null ): array {
		$mode  = (string) Settings::get( 'direct.payment_mode', 'deposit' );
		$days  = max( 1, (int) Settings::get( 'direct.balance_days', 14 ) );
		$today = wp_date( 'Y-m-d', $now ?? time() );
		if ( 'deposit' === $mode && Util::is_date( $arrival ) ) {
			$due = Util::add_days( $arrival, -$days );
			// Il saldo si addebita almeno un giorno dopo la prenotazione.
			if ( $due > $today ) {
				$pct     = max( 10, min( 90, (float) Settings::get( 'direct.deposit_pct', 30 ) ) );
				$deposit = round( $total * $pct / 100, 2 );
				return array(
					'mode'       => 'deposit',
					'now'        => $deposit,
					'later'      => round( $total - $deposit, 2 ),
					'later_date' => $due,
				);
			}
		}
		return array(
			'mode'       => 'full',
			'now'        => $total,
			'later'      => 0.0,
			'later_date' => '',
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function find_promo( string $code ): ?array {
		foreach ( (array) Settings::get( 'direct.promos', array() ) as $p ) {
			if ( ! empty( $p['active'] ) && strtoupper( (string) $p['code'] ) === strtoupper( $code ) ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Extra attivi.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function extras(): array {
		return array_values( array_filter( (array) Settings::get( 'direct.extras', array() ), static fn( $x ) => ! empty( $x['active'] ) ) );
	}
}
