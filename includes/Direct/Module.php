<?php
namespace CVM\Direct;

use CVM\Modules;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Modulo "Prenotazione diretta": aggancia widget, REST, attività pianificate.
 */
final class Module {

	public static function init(): void {
		Smtp::init();
		add_action( 'init', array( Frontend::class, 'register' ) );
		add_action( 'template_redirect', array( Frontend::class, 'maybe_embed' ), 1 );
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );

		// Ogni 5 minuti: date non pagate da liberare, invii a Beds24 da riprovare.
		add_action( 'cvm_tick', array( self::class, 'tick' ) );
		// Stesso anticipo minimo anche sui portali: a mezzanotte chiude l'arrivo del giorno.
		add_action( 'cvm_tick', array( \CVM\Channels\Advance::class, 'tick' ), 12 );
		// Ogni mattina: saldi, cauzioni.
		add_action( 'cvm_daily_tasks', array( self::class, 'daily' ) );

		// Una prenotazione dei portali cancellata libera date: rilegge la disponibilità da Beds24.
		add_action( 'cvm_booking_cancelled', array( self::class, 'on_cancelled' ), 20, 1 );
	}

	public static function tick(): void {
		Service::expire_holds( true );
		Service::retry_queues();
	}

	public static function daily(): void {
		Service::charge_due_balances();
		Service::authorize_security();
		Service::release_security();
	}

	/**
	 * @param array<string,mixed> $b
	 */
	public static function on_cancelled( $b ): void {
		if ( is_array( $b ) && 'direct' !== ( $b['source'] ?? '' ) && ! empty( $b['arrival'] ) && ! empty( $b['departure'] ) && $b['departure'] > wp_date( 'Y-m-d' ) ) {
			Service::refresh_rates( (string) $b['arrival'], (string) $b['departure'] );
		}
	}

	/**
	 * Avvisi per il cruscotto.
	 *
	 * @return array<int,array{type:string,text:string,link?:string}>
	 */
	public static function health(): array {
		$out  = array();
		$link = admin_url( 'admin.php?page=cvm-direct&tab=pagamento' );
		if ( ! Stripe::is_configured() ) {
			$out[] = array(
				'type' => 'warning',
				'text' => 'Prenotazione diretta: manca la chiave Stripe, il sito non può ancora incassare.',
				'link' => $link,
			);
		} elseif ( '' === Stripe::webhook_secret() ) {
			$out[] = array(
				'type' => 'info',
				'text' => 'Prenotazione diretta: imposta il webhook di Stripe per conferme immediate anche se l\'ospite chiude la pagina.',
				'link' => $link,
			);
		}
		if ( 'test' === Stripe::mode() && Stripe::is_configured() ) {
			$out[] = array(
				'type' => 'info',
				'text' => 'Prenotazione diretta in modalità test: nessun pagamento reale.',
				'link' => $link,
			);
		}
		if ( '' === (string) Settings::get( 'direct.terms_url', '' ) ) {
			$out[] = array(
				'type' => 'info',
				'text' => 'Prenotazione diretta: collega la pagina delle condizioni di prenotazione.',
				'link' => admin_url( 'admin.php?page=cvm-direct&tab=condizioni' ),
			);
		}
		$q = Service::queue_sizes();
		if ( $q['push'] || $q['cancel'] ) {
			$out[] = array(
				'type' => 'warning',
				'text' => sprintf( 'Prenotazioni del sito da sincronizzare con Beds24: %d da inviare, %d da liberare. Riprovo ogni 5 minuti.', $q['push'], $q['cancel'] ),
				'link' => admin_url( 'admin.php?page=cvm-tools' ),
			);
		}
		if ( ! Modules::enabled( 'beds24' ) ) {
			$out[] = array(
				'type' => 'warning',
				'text' => 'Prenotazione diretta senza Beds24: le prenotazioni dal sito non chiudono le date sui portali.',
				'link' => admin_url( 'admin.php?page=cvm-modules' ),
			);
		}
		return $out;
	}
}
