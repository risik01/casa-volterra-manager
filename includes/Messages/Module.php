<?php
namespace CVM\Messages;

use CVM\Lock;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Module {

	private const LOCK = 'messages';

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'cvm_sync_tick', array( self::class, 'tick' ), 20 );
		add_action( 'cvm_sync_now', array( self::class, 'tick' ), 20 ); // Avviso di Beds24: i messaggi si leggono subito.
		Assistant::init();
		\CVM\Mail\Box::init();
		add_action( 'cvm_daily_tasks', array( self::class, 'daily' ), 30 );
	}

	/** Dopo la sincronizzazione delle prenotazioni (stesso hook, priorità più bassa). */
	public static function tick(): void {
		if ( ! Lock::take( self::LOCK, 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}
		try {
			Messages::release_stuck();
			Service::pull();
			Service::automate();
			Assistant::run();
		} finally {
			Lock::release( self::LOCK );
		}
	}

	/** Dopo un avviso di Beds24: messaggi automatici e assistente partono subito, uno alla volta. */
	public static function follow(): void {
		if ( ! Lock::wait( self::LOCK, 5 * MINUTE_IN_SECONDS, 25 ) ) {
			return; // Il giro in corso finisce il lavoro; al più tardi ci pensa il prossimo.
		}
		try {
			Service::automate();
			Assistant::run();
		} finally {
			Lock::release( self::LOCK );
		}
	}

	public static function daily(): void {
		Messages::prune( (int) Settings::get( 'messages.retention_months', 24 ) );
	}

	/**
	 * @return array<int,array{type:string,text:string,link?:string}>
	 */
	public static function health(): array {
		$out = array();
		$c   = Messages::counts();
		$url = admin_url( 'admin.php?page=cvm-messages' );
		if ( $c['unread'] ) {
			$out[] = array( 'type' => 'info', 'text' => sprintf( 'Messaggi: %d da leggere.', $c['unread'] ), 'link' => $url );
		}
		if ( $c['draft'] ) {
			$out[] = array( 'type' => 'info', 'text' => sprintf( 'Messaggi: %d da approvare.', $c['draft'] ), 'link' => $url . '&tab=coda' );
		}
		if ( $c['failed'] ) {
			$out[] = array( 'type' => 'error', 'text' => sprintf( 'Messaggi: %d non inviati o con esito incerto.', $c['failed'] ), 'link' => $url . '&tab=coda' );
		}
		// Ospiti in arrivo a cui da qui non si può scrivere: i messaggi automatici non partono, e bisogna saperlo.
		$today = Util::today();
		$far   = array_values( array_filter( Bookings::in_range( $today, Util::add_days( $today, 60 ) ), static fn( $b ) => 'confirmed' === $b['status'] && Service::calendar_only( $b ) && null === Service::route( $b ) ) );
		if ( $far ) {
			$b     = $far[0];
			$label = \CVM\Channels::label( (string) $b['channel'] );
			$name  = trim( $b['first_name'] . ' ' . $b['last_name'] );
			$out[] = array(
				'type' => 'warning',
				'text' => sprintf( 'Messaggi: a %1$s (arrivo %2$s) da qui non si può scrivere, perché %3$s è collegato solo con il calendario. Il link del check-in va mandato a mano dall\'app di %3$s.', '' !== $name ? $name : 'un ospite', Util::format_date_it( (string) $b['arrival'], false ), $label ) . ( count( $far ) > 1 ? sprintf( ' Vale anche per altri %d.', count( $far ) - 1 ) : '' ),
				'link' => admin_url( 'admin.php?page=cvm-bookings&booking=' . (int) $b['id'] ),
			);
		}
		return $out;
	}
}
