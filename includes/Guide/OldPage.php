<?php
namespace CVM\Guide;

use CVM\Installer;
use CVM\Log;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * La vecchia "La tua Guida Personale" era una pagina pubblica con codice delle chiavi e Wi-Fi.
 * Si mette in privato una volta sola, senza cancellarla; chi apre il vecchio link trova un avviso.
 * La guida vera è quella personale del plugin, che si apre dopo il check-in.
 */
final class OldPage {

	private const SLUG = 'la-tua-guida-personale';
	private const DONE = 'cvm_old_guide';

	public static function init(): void {
		add_action( 'admin_init', array( self::class, 'close' ) );
		add_action( 'cvm_tick', array( self::class, 'close' ), 1 );
		add_action( 'template_redirect', array( self::class, 'notice' ), 1 );
	}

	/** @return array{at?:int,used?:string[]} */
	public static function info(): array {
		$d = get_option( self::DONE, array() );
		return is_array( $d ) ? $d : array();
	}

	private static function page(): ?\WP_Post {
		$p = get_posts( array( 'post_type' => 'page', 'name' => self::SLUG, 'post_status' => array( 'publish', 'private' ), 'numberposts' => 1 ) );
		return $p[0] ?? null;
	}

	public static function close(): void {
		if ( false !== get_option( self::DONE, false ) ) {
			return;
		}
		$p = self::page();
		if ( ! $p ) {
			update_option( self::DONE, array( 'at' => 0, 'used' => array() ), true );
			return;
		}
		update_option( self::DONE, array( 'at' => time(), 'used' => self::users( $p->ID ) ), true );
		if ( 'publish' === $p->post_status ) {
			wp_update_post( array( 'ID' => $p->ID, 'post_status' => 'private' ) );
			do_action( 'litespeed_purge_all' );
			Log::info( 'guide', 'Vecchia pagina della guida messa in privato' );
		}
	}

	/** Dove compare il vecchio indirizzo: pagine, menu, schermate e guide della TV, impostazioni. @return string[] */
	private static function users( int $id ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( self::SLUG ) . '%';
		$out  = array();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT p.ID, p.post_title, p.post_type FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_value LIKE %s WHERE p.ID <> %d AND p.post_status IN ('publish','private','draft','future') AND p.post_type NOT IN ('revision','jp_act_log_event') AND ( p.post_content LIKE %s OR m.meta_id IS NOT NULL ) LIMIT 30", $like, $id, $like ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$out[] = $r['post_title'] . ' (' . $r['post_type'] . ' ' . $r['ID'] . ')';
		}
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_value LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT 20", $like, '%transient%', 'rewrite_rules' ) ) as $o ) {
			$out[] = 'impostazione ' . $o;
		}
		return $out;
	}

	public static function notice(): void {
		if ( \CVM\Site\Routes::on() ) {
			return; // Il sito nuovo ha la sua pagina a questo indirizzo.
		}
		$path = trim( rawurldecode( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! preg_match( '#(?:^|/)(en/)?' . preg_quote( self::SLUG, '#' ) . '$#', $path, $m ) || current_user_can( Installer::CAP_MANAGE ) ) {
			return;
		}
		$p = self::page();
		if ( ! $p || 'private' !== $p->post_status ) {
			return;
		}
		$en = ! empty( $m[1] );
		$t  = $en
			? array( 'Your guide is personal', 'Every guest gets a private link to their own guide with the booking messages. If you have a booking and cannot find it, write to us.', 'Write on WhatsApp', 'Go to the website' )
			: array( 'La tua guida è personale', 'Ogni ospite riceve il link privato alla sua guida con i messaggi della prenotazione. Se hai prenotato e non lo trovi, scrivici.', 'Scrivici su WhatsApp', 'Vai al sito' );
		$n  = (string) preg_replace( '/\D/', '', (string) Settings::get( 'property.phone', '' ) );
		add_filter( 'trp_stop_translating_page', '__return_true', 99 );
		status_header( 404 );
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'guida chiusa' );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, noarchive' );
		echo '<!doctype html><html lang="' . ( $en ? 'en' : 'it' ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,noarchive"><title>' . esc_html( $t[0] ) . '</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font:18px/1.6 system-ui,sans-serif;color:#234b5e;background:#f3f4f1}main{max-width:30em;padding:2em;text-align:center}h1{font-size:1.7em;line-height:1.2}a{display:inline-block;margin:.4em;padding:.7em 1.3em;border-radius:6px;background:#008a35;color:#fff;text-decoration:none}a+a{background:none;color:#234b5e;text-decoration:underline}</style></head><body><main><h1>' . esc_html( $t[0] ) . '</h1><p>' . esc_html( $t[1] ) . '</p><p>' . ( '' !== $n ? '<a href="' . esc_url( 'https://wa.me/' . ( strlen( $n ) <= 10 ? '39' . $n : $n ) ) . '">' . esc_html( $t[2] ) . '</a>' : '' ) . '<a href="' . esc_url( untrailingslashit( (string) get_option( 'home' ) ) . ( $en ? '/en/' : '/' ) ) . '">' . esc_html( $t[3] ) . '</a></p></main></body></html>';
		exit;
	}
}
