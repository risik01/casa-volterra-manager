<?php
namespace CVM\Site;

defined( 'ABSPATH' ) || exit;

/** Copie leggere delle foto, in WebP. Se ne preparano poche per volta; intanto si usa l'originale. */
final class Images {

	private const WIDTHS = array( 640, 1100, 1800 );
	private static int $made = 0;

	public static function tag( int $id, string $sizes, string $alt = '', bool $eager = false ): string {
		$meta = wp_get_attachment_metadata( $id );
		$w    = (int) ( $meta['width'] ?? 0 );
		$h    = (int) ( $meta['height'] ?? 0 );
		$set  = array();
		foreach ( self::WIDTHS as $x ) {
			$u = self::url( $id, $w ? min( $x, $w ) : $x );
			if ( '' !== $u ) {
				$set[ min( $x, $w ?: $x ) ] = $u;
			}
		}
		$src = $set ? ( $set[1100] ?? end( $set ) ) : (string) wp_get_attachment_image_url( $id, 'large' );
		$out = '<img src="' . esc_url( $src ) . '"';
		if ( count( $set ) > 1 ) {
			$out .= ' srcset="' . esc_attr( implode( ', ', array_map( static fn( $x, $u ) => esc_url( $u ) . " {$x}w", array_keys( $set ), $set ) ) ) . '" sizes="' . esc_attr( $sizes ) . '"';
		}
		return $out . ( $w ? " width=\"{$w}\" height=\"{$h}\"" : '' ) . ' alt="' . esc_attr( $alt ) . '" decoding="async" ' . ( $eager ? 'fetchpriority="high"' : 'loading="lazy"' ) . '>';
	}

	public static function big( int $id ): string {
		$w = (int) ( wp_get_attachment_metadata( $id )['width'] ?? 1800 );
		return self::url( $id, min( 1800, $w ) ) ?: (string) wp_get_attachment_image_url( $id, 'full' );
	}

	private static function url( int $id, int $w ): string {
		$file = (string) get_attached_file( $id );
		$up   = wp_upload_dir( null, false );
		$name = 'cvm-site/' . $id . '-' . $w . '.webp';
		$to   = trailingslashit( $up['basedir'] ) . $name;
		if ( '' === $file || ! is_file( $file ) ) {
			return '';
		}
		if ( ! is_file( $to ) || filemtime( $to ) < filemtime( $file ) ) {
			if ( self::$made >= 6 || ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) || ! wp_mkdir_p( dirname( $to ) ) ) {
				return is_file( $to ) ? trailingslashit( $up['baseurl'] ) . $name : '';
			}
			++self::$made;
			$e = wp_get_image_editor( $file );
			if ( is_wp_error( $e ) ) {
				return '';
			}
			$e->set_quality( 80 );
			$e->resize( $w, null );
			if ( is_wp_error( $e->save( $to, 'image/webp' ) ) ) {
				return '';
			}
		}
		return trailingslashit( $up['baseurl'] ) . $name;
	}
}
