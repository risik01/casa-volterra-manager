<?php
namespace CVM\Site;

use CVM\Installer;

defined( 'ABSPATH' ) || exit;

/** Sito nuovo, per ora solo in anteprima: /?cvm_site=it per chi gestisce. Il sito pubblico non cambia. */
final class Module {

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'preview' ), 1 );
		add_action( 'admin_post_cvm_site_save', array( self::class, 'save' ) );
		add_action( 'cvm_tick', static fn() => English::run( 5 ), 90 );
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route( 'cvm/v1', '/admin/site-english', array( 'methods' => 'POST', 'callback' => static fn() => new \WP_REST_Response( English::run( 4 ) ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
			}
		);
		Routes::init();
	}

	public static function preview_url( string $l = 'it', string $p = 'home', int $id = 0 ): string {
		return add_query_arg( array( 'cvm_site' => $l ) + ( 'home' !== $p ? array( 'p_site' => $p ) : array() ) + ( $id ? array( 'n' => $id ) : array() ), home_url( '/' ) );
	}

	public static function preview(): void {
		if ( empty( $_GET['cvm_site'] ) || ! is_string( $_GET['cvm_site'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		$l = sanitize_key( wp_unslash( $_GET['cvm_site'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'anteprima sito' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		status_header( 200 );
		echo Page::html( isset( Content::LANGS[ $l ] ) ? $l : 'it', array( self::class, 'preview_url' ), true, isset( $_GET['p_site'] ) && is_string( $_GET['p_site'] ) ? sanitize_key( wp_unslash( $_GET['p_site'] ) ) : 'home', isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function save(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_site_save' );
		Content::save( (array) wp_unslash( $_POST['site'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-site&salvato=1' ) );
		exit;
	}
}
