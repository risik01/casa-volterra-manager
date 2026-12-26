<?php
namespace CVM\Cleaning;

use CVM\App\Module as App;
use CVM\App\Push;
use CVM\Installer;
use CVM\Modules;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		Classic::init();
		add_action( 'cvm_daily', array( self::class, 'morning' ), 25 );
		add_action( 'cvm_daily_tasks', array( Service::class, 'import_scores' ) );
		// Il vecchio plugin manda sempre alla sua pagina chi ha il ruolo Pulizie: chi entra dall'app deve tornare nell'app.
		add_filter( 'login_redirect', static fn( $to, $asked, $user ) => $user instanceof \WP_User && is_string( $asked ) && str_contains( $asked, 'cvm_app' ) ? $asked : $to, 99, 3 );
		foreach ( array( 'created', 'updated', 'cancelled' ) as $k ) {
			add_action( "cvm_booking_{$k}", static fn( $b, $before = null ) => self::booking( $k, (array) $b, is_array( $before ) ? $before : null ), 30, 2 );
		}
		add_action(
			'cvm_imported',
			static function ( array $news ): void {
				foreach ( $news as $r ) {
					self::booking( $r['change'], (array) $r['after'], $r['before'] );
				}
			},
			20
		);
	}

	/** Chi può segnare le pulizie: account Pulizie, Staff e chi gestisce. */
	public static function can(): bool {
		return current_user_can( Installer::CAP_CLEAN ) || current_user_can( Installer::CAP_MANAGE );
	}

	private static function tell( string $title, string $body, string $tag ): void {
		if ( Modules::enabled( 'app' ) ) {
			Push::queue( array( 'title' => $title, 'body' => $body, 'url' => App::url( '#/pulizie' ), 'tag' => $tag, 'for' => 'clean' ) );
		}
	}

	private static function day( string $d ): string {
		return wp_date( 'l j F', (int) strtotime( $d . ' 12:00 UTC' ) );
	}

	/** @param array<string,mixed> $b @param array<string,mixed>|null $before */
	public static function booking( string $change, array $b, ?array $before ): void {
		if ( 'confirmed' !== ( ( 'cancelled' === $change ? $before['status'] ?? 'confirmed' : $b['status'] ) ?? '' ) || str_starts_with( (string) $b['uid'], 'test:' ) ) {
			return;
		}
		$day = (string) $b['departure'];
		$old = (string) ( $before['departure'] ?? '' );
		if ( 'updated' === $change && '' !== $old && $old !== $day ) {
			Service::move( $old, $day );
		}
		if ( $day < Util::today() || ( 'updated' === $change && $old === $day ) ) {
			return;
		}
		$job = Service::find( "d:{$day}" );
		if ( 'cancelled' === $change ) {
			if ( ! $job ) {
				self::tell( 'Pulizia annullata', ucfirst( self::day( $day ) ), "clean-{$day}" );
			}
			return;
		}
		if ( ! $job ) {
			return;
		}
		$v = Service::view( $job, false );
		self::tell( 'updated' === $change ? 'Pulizia spostata' : 'Nuova pulizia', ucfirst( self::day( $day ) ) . ( 'updated' === $change ? ', prima era ' . self::day( $old ) : '' ) . ( $v['same'] ? "\nStesso giorno nuovo arrivo: entro le " . $v['by'] : '' ), "clean-{$day}" );
	}

	/** La mattina: pulizia di oggi e di domani. */
	public static function morning(): void {
		$say = array();
		foreach ( Service::jobs( Util::today(), Util::add_days( Util::today(), 1 ) ) as $j ) {
			if ( '' !== $j['row']['status'] ) {
				continue;
			}
			$v     = Service::view( $j, false );
			$say[] = ( $j['day'] === Util::today() ? 'Oggi' : 'Domani' ) . ( $v['from'] ? ' dalle ' . $v['from'] : '' ) . ( $v['same'] ? ' alle ' . $v['by'] . ', poi arrivano: ' . ( $v['next']['people'] ?: 'nuovi ospiti' ) : '' );
		}
		if ( $say ) {
			self::tell( 'Pulizie', implode( "\n", $say ), 'clean-today' );
		}
	}
}
