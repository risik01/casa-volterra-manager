<?php
namespace CVM\Checkin;

use CVM\Direct\Stripe;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'template_redirect', array( Page::class, 'maybe_render' ), 0 );
		add_action( 'cvm_tick', array( Service::class, 'recheck' ) );
		add_action( 'cvm_daily_tasks', array( Service::class, 'purge' ) );
		add_action( 'cvm_daily_tasks', array( Documents::class, 'cleanup' ) );
		add_action( 'cvm_tick', array( Documents::class, 'tick' ) );
		add_action( 'admin_post_cvm_doc', array( self::class, 'image' ) );
		add_action( 'cvm_stripe_session', array( Service::class, 'on_stripe' ), 10, 2 );
		add_filter( 'cvm_checkin_link', array( self::class, 'link' ), 10, 2 );
		add_filter( 'cvm_guide_unlocked', static fn( bool $on, array $b ): bool => $on || ( ! empty( $b['id'] ) && Service::state( $b )['ready'] ), 10, 2 );
		add_filter( 'cvm_guide_code', array( self::class, 'code' ), 10, 2 );
	}

	/** @param array<string,mixed> $b */
	public static function link( string $url, array $b ): string {
		if ( '' !== $url || empty( $b['id'] ) || 'confirmed' !== ( $b['status'] ?? '' ) || $b['departure'] < Util::today() ) {
			return $url;
		}
		return Service::state( $b )['complete'] ? '' : Service::url( $b );
	}

	/** Il codice della cassetta aspetta il riconoscimento, a meno che la guida non sia stata sbloccata a mano. @param array<string,mixed> $b */
	public static function code( bool $ok, array $b ): bool {
		if ( ! $ok || ! empty( $b['guide_unlocked'] ) || empty( $b['id'] ) || ! Settings::get( 'checkin.require_id', true ) ) {
			return $ok;
		}
		return Service::state( $b )['identified'];
	}

	/** @param array<string,mixed> $b */
	public static function done( array $b ): bool {
		return \CVM\Modules::enabled( 'checkin' ) && '' === (string) Settings::get( 'messages.checkin_url', '' ) && Service::state( $b )['complete'];
	}

	/** Foto del documento, solo ad archivio aperto. */
	public static function image(): void {
		check_admin_referer( 'cvm_doc' );
		$side = isset( $_GET['side'] ) && 'back' === $_GET['side'] ? 'back' : 'front';
		$jpg  = current_user_can( \CVM\Installer::CAP_MANAGE ) && \CVM\Vault::open() ? Documents::image( absint( $_GET['booking'] ?? 0 ), $side ) : '';
		if ( '' === $jpg ) {
			wp_die( 'Immagine non disponibile.', 403 );
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'Content-Type: image/jpeg' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $jpg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		$s = array(
			'checkin.guide_needs_tax' => array( 'type' => 'bool', 'default' => true, 'label' => 'Apri la guida solo a tassa pagata', 'help' => 'Spento: bastano i dati degli ospiti, e la tassa si può pagare più tardi.' ),
			'checkin.require_id'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Mostra il codice solo quando ho visto l\'ospite alla porta', 'help' => 'L\'ospite preme "Sono alla porta", tu guardi la telecamera e confermi: il codice compare sul suo telefono. Spento: il codice compare da solo, dopo i tre passi, a ridosso dell\'arrivo.' ),
			'checkin.doc_mode'       => array( 'type' => 'select', 'default' => 'photo', 'options' => array( 'photo' => 'Foto fronte e retro, le controllo io', 'stripe' => 'Stripe Identity: verifica che sia autentico (a pagamento)', 'off' => 'Nessuna foto' ), 'label' => 'Documento dell\'ospite', 'help' => 'Stripe Identity va prima attivato sul tuo account Stripe. Le foto si cancellano appena c\'è la ricevuta della Polizia, o 7 giorni dopo la partenza.' ),
			'checkin.retention_days' => array( 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 3650, 'label' => 'Cancella i dati delle persone dopo (giorni dalla partenza)', 'help' => '0 = mai: i dati restano, cifrati nell\'archivio protetto. Con un numero, dopo quei giorni resta solo il riepilogo della tassa.' ),
			'checkin.tax_enabled'    => array( 'type' => 'bool', 'default' => true, 'label' => 'Chiedi la tassa di soggiorno' ),
			'checkin.tax_rate'       => array( 'type' => 'float', 'default' => 2.0, 'min' => 0, 'max' => 20, 'step' => 0.5, 'label' => 'Euro a notte per persona' ),
			'checkin.tax_next_rate'  => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 20, 'step' => 0.5, 'label' => 'Nuova tariffa (se il Comune la cambia)' ),
			'checkin.tax_next_from'  => array( 'type' => 'date', 'default' => '', 'label' => 'In vigore dagli arrivi del', 'help' => 'Vuoto = nessun cambio previsto.' ),
			'checkin.tax_max_nights' => array( 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 365, 'label' => 'Notti al massimo' ),
			'checkin.tax_child_age'  => array( 'type' => 'int', 'default' => 12, 'min' => 0, 'max' => 18, 'label' => 'Esenti sotto i (anni)', 'help' => 'Con 12: chi ha 11 anni all\'arrivo è esente, chi ne ha 12 compiuti paga.' ),
			'checkin.tax_exempt'     => array( 'type' => 'multi', 'default' => array( 'resident', 'hospital', 'group', 'student' ), 'options' => array_diff_key( Tax::LABELS, array( '' => 1, 'child' => 1 ) ), 'label' => 'Altre esenzioni che l\'ospite può scegliere' ),
			'checkin.tax_exempt_more' => array( 'type' => 'textarea', 'default' => '', 'label' => 'Esenzioni aggiuntive', 'help' => 'Una per riga: italiano | inglese. Le altre lingue mostrano l\'inglese.' ),
		);
		foreach ( array( 'airbnb' => 'Airbnb', 'booking' => 'Booking.com', 'vrbo' => 'Vrbo' ) as $k => $l ) {
			$s[ "checkin.tax_by_{$k}" ] = array( 'type' => 'bool', 'default' => false, 'label' => $l . ' incassa già la tassa', 'help' => 'airbnb' === $k ? 'Se il portale la incassa e la versa lui, qui non va chiesta di nuovo.' : '' );
		}
		return $s;
	}

	/** @return array<int,array{type:string,text:string,link?:string}> */
	public static function health(): array {
		$out  = array();
		$soon = 0;
		$id   = 0;
		foreach ( Bookings::dedupe( Bookings::in_range( Util::today(), Util::add_days( Util::today(), 3 ) ) ) as $b ) {
			if ( 'confirmed' !== $b['status'] || $b['departure'] <= Util::today() ) {
				continue;
			}
			$s = Service::state( $b );
			$soon += $s['complete'] ? 0 : 1;
			$id   += $s['submitted'] && ! $s['identified'] && Settings::get( 'checkin.require_id', true ) ? 1 : 0;
		}
		$url = admin_url( 'admin.php?page=cvm-checkin' );
		if ( $soon ) {
			$out[] = array( 'type' => 'warning', 'text' => sprintf( 'Check-in: %d arrivi vicini senza dati completi o tassa pagata.', $soon ), 'link' => $url );
		}
		if ( $id ) {
			$out[] = array( 'type' => 'warning', 'text' => sprintf( 'Check-in: %d ospiti da riconoscere alla porta.', $id ), 'link' => $url );
		}
		if ( Settings::get( 'checkin.tax_enabled', true ) && ! Stripe::is_configured() ) {
			$out[] = array( 'type' => 'info', 'text' => 'Check-in: senza la chiave Stripe la tassa di soggiorno si può solo segnare a mano.', 'link' => admin_url( 'admin.php?page=cvm-direct&tab=pagamento' ) );
		}
		return $out;
	}
}
