<?php
namespace CVM\Guide;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		OldPage::init();
		add_action( 'template_redirect', array( Page::class, 'maybe_render' ), 0 );
		add_filter( 'cvm_code_from', static fn( string $v, array $b, callable $date ): string => $date( wp_date( 'Y-m-d', Service::code_from( $b ) ) ) . ', ' . wp_date( 'H:i', Service::code_from( $b ) ), 10, 3 );
		add_action( 'cvm_daily_tasks', array( Chat::class, 'prune' ), 30 );
		add_filter( 'cvm_guide_link', array( self::class, 'link' ), 10, 2 );
	}

	/**
	 * {guide_link} dei messaggi: vuoto finché la guida è chiusa, così il messaggio non parte.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function link( string $url, array $b ): string {
		if ( '' !== $url || empty( $b['id'] ) || ! array_filter( Store::get()['sections'], static fn( $s ) => ! empty( $s['active'] ) ) ) {
			return $url;
		}
		return Service::unlocked( $b ) ? Service::url( $b ) : '';
	}

	/** Il messaggio automatico con la guida aspetta lo sblocco, invece di diventare una bozza incompleta. @param array<string,mixed> $b */
	public static function waiting( array $b ): bool {
		return \CVM\Modules::enabled( 'guide' ) && '' === (string) Settings::get( 'messages.guide_url', '' ) && ! Service::unlocked( $b );
	}

	/** @return array<int,array{type:string,text:string,link?:string}> */
	public static function health(): array {
		$n = count( Store::pending() );
		return $n ? array( array( 'type' => 'info', 'text' => sprintf( 'Guida: %d traduzioni da fare o da aggiornare.', $n ), 'link' => admin_url( 'admin.php?page=cvm-guide' ) ) ) : array();
	}
}
