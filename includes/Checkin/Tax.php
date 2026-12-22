<?php
namespace CVM\Checkin;

use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Imposta di soggiorno: calcolo per persona, con tetto di notti ed esenzioni. */
final class Tax {

	public const LABELS = array(
		''         => 'Paga',
		'child'    => 'Minore esente',
		'resident' => 'Residente nel Comune',
		'hospital' => 'Assiste un ricoverato',
		'group'    => 'Autista, accompagnatore o docente di gruppo',
		'student'  => 'Studente in corso accreditato',
	);

	/**
	 * Esenzioni accese nelle impostazioni, più quelle scritte a mano ("italiano | inglese").
	 *
	 * @return array<string,array{it:string,en:string}> Le voci note hanno testo vuoto: la traduzione sta in Texts.
	 */
	public static function exemptions(): array {
		$out = array();
		foreach ( (array) Settings::get( 'checkin.tax_exempt', array( 'resident', 'hospital', 'group', 'student' ) ) as $k ) {
			$out[ $k ] = array( 'it' => '', 'en' => '' );
		}
		foreach ( preg_split( '/\R/u', (string) Settings::get( 'checkin.tax_exempt_more', '' ) ) ?: array() as $line ) {
			$p = array_map( 'trim', explode( '|', $line, 2 ) );
			if ( '' !== $p[0] ) {
				$out[ 'x' . substr( md5( $p[0] ), 0, 8 ) ] = array( 'it' => $p[0], 'en' => ! empty( $p[1] ) ? $p[1] : $p[0] );
			}
		}
		return $out;
	}

	public static function label( string $k ): string {
		return self::LABELS[ $k ] ?? ( self::exemptions()[ $k ]['it'] ?? 'Altra esenzione' );
	}

	/** Perché una persona non paga, '' se paga. @param array<string,mixed> $g */
	public static function reason( array $g, string $arrival ): string {
		return self::age( (string) $g['birth'], $arrival ) < (int) Settings::get( 'checkin.tax_child_age', 12 ) ? 'child' : (string) ( $g['exempt'] ?? '' );
	}

	/** Tariffa in vigore il giorno dell'arrivo. */
	public static function rate( string $arrival ): float {
		$from = (string) Settings::get( 'checkin.tax_next_from', '' );
		$next = (float) Settings::get( 'checkin.tax_next_rate', 0 );
		return $next > 0 && '' !== $from && $arrival >= $from ? $next : (float) Settings::get( 'checkin.tax_rate', 2.0 ); // Data senza importo: vale ancora la tariffa attuale.
	}

	public static function age( string $birth, string $on ): int {
		return (int) ( new \DateTimeImmutable( $birth ) )->diff( new \DateTimeImmutable( $on ) )->y;
	}

	/**
	 * @param array<string,mixed>            $b
	 * @param array<int,array<string,mixed>> $guests
	 * @return array{amount:float,nights:int,paying:int,exempt:array<string,int>,portal:bool}
	 */
	public static function compute( array $b, array $guests ): array {
		$nights = min( Util::nights( (string) $b['arrival'], (string) $b['departure'] ), (int) Settings::get( 'checkin.tax_max_nights', 5 ) );
		$paying = 0;
		$exempt = array();
		foreach ( $guests as $g ) {
			$why = self::reason( $g, (string) $b['arrival'] );
			if ( '' === $why ) {
				++$paying;
			} else {
				$exempt[ $why ] = ( $exempt[ $why ] ?? 0 ) + 1;
			}
		}
		$portal = (bool) Settings::get( 'checkin.tax_by_' . $b['channel'], false );
		return array(
			'amount' => Settings::get( 'checkin.tax_enabled', true ) && ! $portal ? round( $paying * $nights * self::rate( (string) $b['arrival'] ), 2 ) : 0.0,
			'nights' => $nights,
			'paying' => $paying,
			'exempt' => $exempt,
			'portal' => $portal,
		);
	}
}
