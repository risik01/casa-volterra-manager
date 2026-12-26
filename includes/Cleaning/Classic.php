<?php
namespace CVM\Cleaning;

use CVM\Channels;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Chi pulisce continua ad aprire la pagina di sempre, con lo stesso indirizzo, lo stesso accesso e lo stesso aspetto.
 * Cambiano solo i dati: arrivano da qui e non più da Smoobu. Finché il vecchio plugin è acceso, questa parte tace.
 */
final class Classic {

	public static function init(): void {
		if ( function_exists( 'cvcal_render' ) ) {
			return;
		}
		add_action( 'template_redirect', array( self::class, 'page' ), 1 );
		add_shortcode( 'cvcal', static fn(): string => '' );
		add_filter( 'login_redirect', array( self::class, 'after_login' ), 10, 3 );
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	/** La pagina scelta nel vecchio plugin; se manca l'opzione, quella col suo indirizzo. */
	private static function id(): int {
		$id = (int) get_option( 'cvcal_page_id', 0 );
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return $id;
		}
		$p = get_page_by_path( 'calendario-pulizie' );
		return $p && 'publish' === $p->post_status ? (int) $p->ID : 0;
	}

	private static function only_cleans( $u ): bool {
		return $u instanceof \WP_User && in_array( 'pulizie', (array) $u->roles, true );
	}

	/** @param mixed $to @param mixed $asked @param mixed $user @return mixed */
	public static function after_login( $to, $asked, $user ) {
		return self::only_cleans( $user ) && self::id() ? get_permalink( self::id() ) : $to;
	}

	/** Nella bacheca il ruolo Pulizie trova la stessa voce di prima. */
	public static function menu(): void {
		if ( self::only_cleans( wp_get_current_user() ) ) {
			add_menu_page( 'Calendario Pulizie', 'Calendario Pulizie', 'read', 'cv-cleaning-calendar', static function (): void {
				echo '<div class="wrap">';
				self::render( admin_url( 'admin.php?page=cv-cleaning-calendar' ) );
				echo '</div>';
			}, 'dashicons-calendar-alt', 3 );
		}
	}

	private static function render( string $url ): void {
		require_once __DIR__ . '/classic-page.php';
		cvm_pul_render( $url );
	}

	public static function page(): void {
		$id = self::id();
		if ( ! $id || ! is_page( $id ) ) {
			return;
		}
		$url = (string) get_permalink( $id );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $url ) );
			exit;
		}
		if ( ! Module::can() ) {
			wp_die( '⛔ Non hai i permessi per accedere al calendario.', 'Accesso negato', array( 'response' => 403 ) );
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		echo '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><meta name="theme-color" content="#1a1a2e"><title>Calendario Pulizie — Casa Volterra</title><style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  html, body { background: #f0f2f5; min-height: 100vh; font-size: 16px; line-height: 1.6; -webkit-text-size-adjust: 100%; }
  #cvcal-app { min-height: 100vh; max-width: 500px; margin: 0 auto; }
  #cvcal-app button { font-family: inherit; } #cvcal-app .ch-btn { text-transform: uppercase; line-height: 1.4; }
</style></head><body><div id="cvcal-app">';
		self::render( $url );
		echo '</div></body></html>';
		exit;
	}

	/**
	 * Prenotazioni nella forma che la pagina si aspetta, da sei mesi fa a un anno avanti.
	 * Niente email, telefoni o importi: la pagina non li mostra e prima finivano comunque nel suo codice.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function bookings(): array {
		$names = current_user_can( \CVM\Installer::CAP_MANAGE ) || Settings::get( 'calendar.staff_sees_names', true );
		$label = array( 'airbnb' => 'Airbnb', 'booking' => 'Booking.com', 'vrbo' => 'VRBO', 'direct' => 'Diretto', 'block' => 'Blocked channel' );
		$t     = Util::today();
		$from  = Util::add_days( $t, -183 );
		$to    = Util::add_days( $t, 366 );
		$note  = array();
		foreach ( Service::jobs( $from, $to ) as $j ) {
			$note[ $j['day'] ] = (string) $j['row']['note'];
		}
		$out = array();
		foreach ( Bookings::dedupe( Bookings::in_range( $from, $to ) ) as $b ) {
			if ( ! in_array( $b['status'], array( 'confirmed', 'block' ), true ) || str_starts_with( (string) $b['uid'], 'test:' ) ) {
				continue;
			}
			$name  = trim( $b['first_name'] . ' ' . $b['last_name'] );
			$block = 'block' === $b['status'];
			$out[] = array(
				'arrival'    => (string) $b['arrival'],
				'departure'  => (string) $b['departure'],
				'guest-name' => $names || $block ? ( '' !== $name ? $name : ( $block ? 'Chiuso' : '' ) ) : 'Ospite',
				'firstname'  => $names ? (string) $b['first_name'] : 'Ospite',
				'lastname'   => $names ? (string) $b['last_name'] : '',
				'adults'     => (int) $b['adults'],
				'children'   => (int) $b['children'],
				'channel'    => array( 'name' => $label[ $b['channel'] ] ?? Channels::label( (string) $b['channel'] ) ),
				'check-in'   => (string) Settings::get( 'property.checkin_time', '15:00' ),
				'check-out'  => (string) Settings::get( 'property.checkout_time', '11:00' ),
				'guestNotes' => $note[ $b['departure'] ] ?? '',
			);
		}
		usort( $out, static fn( $a, $b ) => strcmp( $b['arrival'], $a['arrival'] ) );
		return $out;
	}
}
