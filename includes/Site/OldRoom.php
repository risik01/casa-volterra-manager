<?php
namespace CVM\Site;

defined( 'ABSPATH' ) || exit;

/** La pagina dell'appartamento del sito di prima (/accommodation/casa-volterra/) era di Hotel Booking: se quel plugin è spento la mostra questo, con lo stesso indirizzo e la stessa voce di menu. */
final class OldRoom {

	private const TYPE = 'mphb_room_type';
	private const DONE = 'cvm_old_room';

	public static function init(): void {
		add_action( 'init', array( self::class, 'register' ), 30 );
		add_filter( 'template_include', array( self::class, 'template' ), 99 );
		add_action( 'init', static function (): void { // I codici di plugin tolti non devono comparire come testo nelle pagine.
			foreach ( array( 'location-weather', 'wpforecast', 'kaya_qrcode', 'testimonial_view', 'mphb_availability_search', 'mphb_rooms' ) as $c ) {
				if ( ! shortcode_exists( $c ) ) {
					add_shortcode( $c, '__return_empty_string' );
				}
			}
		}, 99 );
	}

	public static function register(): void {
		if ( post_type_exists( self::TYPE ) ) {
			delete_option( self::DONE );
			return;
		}
		if ( ! get_option( self::DONE ) && ! self::any() ) {
			return;
		}
		register_post_type( self::TYPE, array( 'labels' => array( 'name' => 'Appartamento', 'singular_name' => 'Appartamento' ), 'public' => true, 'show_in_menu' => false, 'has_archive' => false, 'rewrite' => array( 'slug' => 'accommodation', 'with_front' => false ), 'supports' => array( 'title', 'editor', 'thumbnail', 'excerpt' ) ) );
		if ( ! get_option( self::DONE ) ) {
			flush_rewrite_rules( false );
			update_option( self::DONE, 1 );
		}
	}

	private static function any(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' LIMIT 1", self::TYPE ) );
	}

	/** Il modello del tema per gli alloggi chiama Hotel Booking: si usa quello delle pagine normali. @param mixed $t @return mixed */
	public static function template( $t ) {
		if ( get_option( self::DONE ) && is_singular( self::TYPE ) ) {
			$p = locate_template( array( 'page.php', 'singular.php', 'index.php' ) );
			return '' !== $p ? $p : $t;
		}
		return $t;
	}
}
