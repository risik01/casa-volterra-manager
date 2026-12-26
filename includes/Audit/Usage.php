<?php
namespace CVM\Audit;

defined( 'ABSPATH' ) || exit;

/** Dove è usato ogni plugin attivo: shortcode, blocchi, widget di Elementor e widget del tema trovati nei contenuti pubblicati. */
final class Usage {

	/** @param mixed $cb */
	private static function owner( $cb ): string {
		try {
			if ( is_string( $cb ) && str_contains( $cb, '::' ) ) {
				$cb = explode( '::', $cb );
			}
			$r = is_array( $cb ) ? new \ReflectionMethod( $cb[0], $cb[1] ) : ( is_object( $cb ) && ! $cb instanceof \Closure ? new \ReflectionClass( $cb ) : new \ReflectionFunction( $cb ) );
			return Shield::owner( (string) $r->getFileName() );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** @return array<string,string[]> cartella del plugin → dove compare */
	public static function map(): array {
		global $wpdb, $shortcode_tags, $wp_registered_widgets;
		$seek = array(); // testo da cercare → [ plugin, nome ].
		foreach ( (array) $shortcode_tags as $tag => $cb ) {
			$o = self::owner( $cb );
			if ( '' !== $o ) {
				$seek[] = array( '/\[' . preg_quote( (string) $tag, '/' ) . '(?![\w-])/', $o );
			}
		}
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $b ) {
			$o = is_callable( $b->render_callback ) ? self::owner( $b->render_callback ) : '';
			if ( '' !== $o && ! str_starts_with( $b->name, 'core/' ) ) {
				$seek[] = array( '/<!-- wp:' . preg_quote( $b->name, '/' ) . '[\s\/]/', $o );
			}
		}
		if ( class_exists( '\Elementor\Plugin' ) ) {
			try {
				foreach ( \Elementor\Plugin::$instance->widgets_manager->get_widget_types() as $w ) {
					$o = self::owner( $w );
					if ( '' !== $o ) {
						$seek[] = array( '/"widgetType":"' . preg_quote( $w->get_name(), '/' ) . '"/', $o );
					}
				}
			} catch ( \Throwable $e ) { // Elementor non pronto: il resto vale comunque.
				unset( $e );
			}
		}
		$out  = array();
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, p.post_type, CONCAT( p.post_content, ' ', IFNULL( m.meta_value, '' ) ) AS body FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_data' WHERE p.ID > %d AND p.post_status IN ( 'publish', 'private' ) AND p.post_type NOT IN ( 'revision', 'attachment', 'nav_menu_item', 'customize_changeset' ) ORDER BY p.ID LIMIT 100", $last ) );
			foreach ( (array) $rows as $r ) {
				$last = max( $last, (int) $r->ID );
				$name = ( '' !== $r->post_title ? $r->post_title : '#' . $r->ID ) . ( in_array( $r->post_type, array( 'page', 'post' ), true ) ? '' : ' [' . $r->post_type . ']' );
				foreach ( $seek as [ $re, $o ] ) {
					if ( preg_match( $re, (string) $r->body ) ) {
						$out[ $o ][ $r->ID ] = $name;
					}
				}
			}
		} while ( $rows );
		foreach ( (array) wp_get_sidebars_widgets() as $bar => $ids ) {
			foreach ( 'wp_inactive_widgets' === $bar || ! is_array( $ids ) ? array() : $ids as $id ) {
				$o = self::owner( $wp_registered_widgets[ $id ]['callback'] ?? '' );
				if ( '' !== $o ) {
					$out[ $o ][ 'w' . $id ] = 'widget nella barra ' . $bar;
				}
			}
		}
		return array_map( 'array_values', $out );
	}
}
