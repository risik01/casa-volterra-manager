<?php
namespace CVM\App;

use CVM\Installer;
use CVM\Cleaning\Module as Cleaning;
use CVM\Modules;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** /?cvm_app=1 la pagina, =manifest e =sw i due file che servono al telefono per installarla. */
final class Page {

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cvm_app'] ) || ! is_string( $_GET['cvm_app'] ) ) {
			return;
		}
		$what = sanitize_key( $_GET['cvm_app'] );
		// phpcs:enable
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'app' );
		nocache_headers();
		status_header( 200 );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( 'manifest' === $what ) {
			header( 'Content-Type: application/manifest+json; charset=utf-8' );
			echo wp_json_encode( self::manifest() );
			exit;
		}
		if ( 'sw' === $what ) {
			header( 'Content-Type: text/javascript; charset=utf-8' );
			header( 'Service-Worker-Allowed: /' );
			// Niente numero di versione: se questo file cambia a ogni aggiornamento, iPhone lo sostituisce e può cancellare l'iscrizione alle notifiche.
			echo 'var HOME=' . wp_json_encode( Module::url() ) . ',ACK=' . wp_json_encode( esc_url_raw( rest_url( 'cvm/v1/app/ack' ) ) ) . ',ICON=' . wp_json_encode( CVM_URL . 'assets/app/icon-192.png' ) . ',BADGE=' . wp_json_encode( CVM_URL . 'assets/app/badge.png' ) . ";\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			readfile( CVM_DIR . 'assets/app/sw.js' );
			exit;
		}
		// Il sito risponde con e senza www: accesso e notifiche valgono per un indirizzo solo.
		if ( strtolower( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) !== self::host() ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			wp_safe_redirect( Module::url() );
			exit;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( Module::url() ) );
			exit;
		}
		if ( ! current_user_can( Installer::CAP_MANAGE ) && ! ( Modules::enabled( 'cleaning' ) && Cleaning::can() ) ) {
			wp_die( 'Il tuo utente non può usare questa app.', 403 );
		}
		Push::mark_phone();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Referrer-Policy: same-origin' );
		$src = "'self'"; // I file del plugin e l'area admin possono stare su un indirizzo diverso da quello del sito.
		foreach ( array( CVM_URL, admin_url() ) as $u ) {
			$p    = wp_parse_url( $u );
			$src .= ' ' . $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		}
		header( "Content-Security-Policy: default-src {$src}; img-src {$src} data: blob:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'" );
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private static function host(): string {
		$p = wp_parse_url( home_url() );
		return strtolower( $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
	}

	/** @return array<string,mixed> */
	public static function manifest(): array {
		$i = static fn( string $f, string $s, string $p ): array => array( 'src' => CVM_URL . 'assets/app/' . $f, 'sizes' => $s, 'type' => 'image/png', 'purpose' => $p );
		return array(
			'id'               => '/?cvm_app=1',
			'name'             => (string) Settings::get( 'property.name', 'Casa Volterra' ),
			'short_name'       => (string) Settings::get( 'property.name', 'Casa Volterra' ),
			'lang'             => 'it',
			'start_url'        => Module::url(),
			'scope'            => home_url( '/' ),
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'background_color' => '#F3F4F1',
			'theme_color'      => '#234B5E',
			'icons'            => array( $i( 'icon-192.png', '192x192', 'any' ), $i( 'icon-512.png', '512x512', 'any' ), $i( 'icon-mask.png', '512x512', 'maskable' ) ),
		);
	}

	public static function html(): string {
		$name = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$v    = '?ver=' . CVM_VERSION;
		$data = array(
			'rest'   => esc_url_raw( rest_url( 'cvm/v1/admin/' ) ),
			'nonce'  => wp_create_nonce( 'wp_rest' ),
			'renew'  => admin_url( 'admin-ajax.php?action=rest-nonce' ),
			'app'    => Module::url(),
			'sw'     => home_url( '/?cvm_app=sw' ),
			'scope'  => home_url( '/?cvm_app' ),
			'admin'  => admin_url( 'admin.php?page=' ),
			'logout' => html_entity_decode( wp_logout_url( Module::url() ) ),
			'role'   => current_user_can( Installer::CAP_MANAGE ) ? 'manage' : 'clean',
			'cleaning' => Modules::enabled( 'cleaning' ),
			'name'   => $name,
			'version' => CVM_VERSION,
			'tabs'   => Module::tabs(),
		);
		return '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $name ) . '</title>'
			. '<meta name="theme-color" content="#234B5E" media="(prefers-color-scheme: light)"><meta name="theme-color" content="#1B3A49" media="(prefers-color-scheme: dark)">'
			. '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="' . esc_attr( $name ) . '">'
			. '<link rel="manifest" href="' . esc_url( home_url( '/?cvm_app=manifest' ) ) . '"><link rel="icon" href="' . esc_url( CVM_URL . 'assets/app/icon-192.png' ) . '"><link rel="apple-touch-icon" href="' . esc_url( CVM_URL . 'assets/app/icon-180.png' ) . '">'
			. '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/app/app.css' . $v ) . '"></head>'
			. '<body data-cvm="' . esc_attr( (string) wp_json_encode( $data ) ) . '"><header id="bar"></header><main id="view" tabindex="-1"><p class="wait">Un attimo…</p></main><nav id="tabs" aria-label="Sezioni"></nav><div id="toast" role="status" aria-live="polite"></div><dialog id="sheet"></dialog>'
			. '<noscript>Per usare l\'app serve JavaScript.</noscript><script src="' . esc_url( CVM_URL . 'assets/app/app.js' . $v ) . '"></script></body></html>'; // phpcs:ignore WordPress.WP.EnqueuedResources
	}

	/** Entrando dall'app, "Ricordami" è già spuntato: altrimenti l'accesso scade dopo due giorni. */
	public static function remember(): void {
		$to = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? wp_unslash( $_REQUEST['redirect_to'] ) : ''; // phpcs:ignore WordPress.Security
		if ( str_contains( $to, 'cvm_app' ) ) {
			echo '<script>(function(){var r=document.getElementById("rememberme");if(r){r.checked=true;}}());</script>';
		}
	}
}
