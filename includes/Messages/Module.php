<?php
namespace CVM\Messages;

use CVM\Repo\Messages;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

final class Module {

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
		if ( get_transient( 'cvm_messages_lock' ) ) {
			return;
		}
		set_transient( 'cvm_messages_lock', 1, 5 * MINUTE_IN_SECONDS );
		try {
			Messages::release_stuck();
			Service::pull();
			Service::automate();
			Assistant::run();
		} finally {
			delete_transient( 'cvm_messages_lock' );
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
		return $out;
	}
}
