<?php
namespace CVM\Articles;

use CVM\Log;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Foto per gli articoli, importate da sole nella libreria. Due strade:
 * - Wikimedia Commons, solo licenze che permettono l'uso commerciale, con autore e licenza sotto la foto;
 * - la pagina della fonte, ma solo per i siti che il proprietario ha messo tra quelli che gli hanno dato il permesso.
 */
final class Photos {

	private const API = 'https://commons.wikimedia.org/w/api.php';
	private const KEY = '_cvm_photo';

	/** @param array<int,array<string,string>> $sections @return array<int,array{id:int,credit:string}> indice della sezione → foto */
	public static function find( array $sections ): array {
		$max = (int) Settings::get( 'articles.photos', 4 );
		$out = array();
		$had = array();
		foreach ( $sections as $i => $s ) {
			if ( count( $out ) >= $max ) {
				break;
			}
			try {
				$f = self::from_source( $s['url'] ) ?? ( '' !== $s['photo'] ? self::from_commons( $s['photo'], $had ) : null );
			} catch ( \Throwable $e ) {
				Log::write( 'warning', 'articles', 'Foto non importata: ' . $e->getMessage() );
				$f = null;
			}
			if ( $f && ! in_array( $f['id'], $had, true ) ) {
				$had[]     = $f['id'];
				$out[ $i ] = $f;
			}
		}
		return $out;
	}

	/** @return string[] */
	public static function allowed(): array {
		$out = array();
		foreach ( preg_split( '/[\s,]+/', (string) Settings::get( 'articles.photo_sites', '' ) ) ?: array() as $h ) {
			$h = strtolower( (string) preg_replace( '#^(https?://)?(www\.)?|/.*$#i', '', trim( $h ) ) );
			if ( preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $h ) ) {
				$out[] = $h;
			}
		}
		return $out;
	}

	private static function host( string $u ): string {
		return strtolower( (string) preg_replace( '/^www\./i', '', (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
	}

	/** @return array<string,mixed> */
	private static function http( string $url, int $max = 0 ): array {
		$r = wp_safe_remote_get( $url, array( 'timeout' => 20, 'user-agent' => 'CasaVolterraManager/' . CVM_VERSION . ' (' . home_url( '/' ) . ')' ) + ( $max ? array( 'limit_response_size' => $max ) : array() ) );
		return is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ? array() : array( 'body' => (string) wp_remote_retrieve_body( $r ) );
	}

	/** Foto principale della pagina, solo dai siti con permesso. @return array{id:int,credit:string}|null */
	private static function from_source( string $page ): ?array {
		$host = self::host( $page );
		if ( '' === $host || ! in_array( $host, self::allowed(), true ) ) {
			return null;
		}
		$html = self::http( $page, 600000 )['body'] ?? '';
		$img  = '';
		foreach ( preg_match_all( '/<meta\s[^>]*>/i', $html, $m ) ? $m[0] : array() as $tag ) {
			if ( preg_match( '/(?:property|name)\s*=\s*["\'](?:og:image(?::secure_url)?|twitter:image)["\']/i', $tag ) && preg_match( '/content\s*=\s*["\']([^"\']+)["\']/i', $tag, $c ) ) {
				$img = html_entity_decode( $c[1], ENT_QUOTES );
				break;
			}
		}
		if ( ! preg_match( '#^https?://#i', $img ) ) {
			return null;
		}
		$name = esc_html( $host );
		return self::import( $img, 'src:' . $img, 'Foto da ' . $host, 'Foto: <a href="' . esc_url( $page ) . '" target="_blank" rel="noopener">' . $name . '</a>' );
	}

	/** Licenze che permettono anche l'uso commerciale. */
	private static function free( string $l ): bool {
		return (bool) preg_match( '/^(public domain|pd\b.*|cc0.*|cc by(-sa)? [1-4]\.\d.*)$/i', trim( $l ) );
	}

	/** @param int[] $had @return array{id:int,credit:string}|null */
	private static function from_commons( string $subject, array $had ): ?array {
		$url  = self::API . '?' . http_build_query( array( 'action' => 'query', 'format' => 'json', 'generator' => 'search', 'gsrnamespace' => 6, 'gsrlimit' => 12, 'gsrsearch' => $subject . ' filetype:bitmap', 'prop' => 'imageinfo', 'iiprop' => 'url|mime|size|extmetadata', 'iiurlwidth' => 1600 ) );
		$json = json_decode( (string) ( self::http( $url )['body'] ?? '' ), true );
		$list = is_array( $json ) ? array_values( (array) ( $json['query']['pages'] ?? array() ) ) : array();
		usort( $list, static fn( $a, $b ) => ( $a['index'] ?? 99 ) <=> ( $b['index'] ?? 99 ) );
		$fold  = static fn( string $s ): string => strtolower( remove_accents( $s ) );
		$words = array_filter( preg_split( '/[^a-z0-9]+/', $fold( $subject ) ) ?: array(), static fn( $w ) => strlen( $w ) > 3 );
		foreach ( $list as $p ) {
			$i    = $p['imageinfo'][0] ?? array();
			$meta = static fn( string $k ): string => trim( wp_strip_all_tags( is_scalar( $i['extmetadata'][ $k ]['value'] ?? '' ) ? (string) ( $i['extmetadata'][ $k ]['value'] ?? '' ) : '' ) );
			$lic  = $meta( 'LicenseShortName' );
			$src  = (string) ( ( $i['thumburl'] ?? '' ) ?: ( $i['url'] ?? '' ) );
			$name = trim( (string) preg_replace( '/^File:|\.[a-z]+$/i', '', (string) ( $p['title'] ?? '' ) ) );
			$text = $fold( $name . ' ' . $meta( 'ImageDescription' ) );
			// Tutte le parole del soggetto devono esserci: meglio nessuna foto che quella di un altro posto.
			$fits = $words && ! array_filter( $words, static fn( $w ) => ! str_contains( $text, $w ) );
			if ( ! $fits || ! self::free( $lic ) || ! in_array( $i['mime'] ?? '', array( 'image/jpeg', 'image/png' ), true ) || (int) ( $i['width'] ?? 0 ) < 1000 || (int) ( $i['width'] ?? 0 ) < (int) ( $i['height'] ?? 0 ) || ! str_ends_with( '.' . self::host( $src ), '.wikimedia.org' ) ) {
				continue;
			}
			$who  = $meta( 'Artist' ) ?: 'autore non indicato';
			$link = esc_url( (string) ( $i['descriptionurl'] ?? '' ) );
			$lurl = esc_url( $meta( 'LicenseUrl' ) );
			$cred = 'Foto: ' . esc_html( mb_substr( $who, 0, 80 ) ) . ', ' . ( $lurl ? '<a href="' . $lurl . '" target="_blank" rel="noopener license">' . esc_html( $lic ) . '</a>' : esc_html( $lic ) ) . ', ' . ( $link ? '<a href="' . $link . '" target="_blank" rel="noopener">Wikimedia Commons</a>' : 'Wikimedia Commons' );
			$f    = self::import( $src, 'commons:' . ( $p['title'] ?? $src ), $name, $cred );
			if ( $f && ! in_array( $f['id'], $had, true ) ) {
				return $f;
			}
		}
		return null;
	}

	/** Una foto si scarica una volta sola. @return array{id:int,credit:string}|null */
	private static function import( string $url, string $key, string $alt, string $credit ): ?array {
		$key = md5( $key );
		$old = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => self::KEY, 'meta_value' => $key ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $old ) {
			return array( 'id' => (int) $old[0], 'credit' => $credit );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$body = self::http( $url, 12000000 )['body'] ?? '';
		$tmp  = '' === $body ? '' : wp_tempnam( 'cvm-foto' );
		if ( ! $tmp || false === file_put_contents( $tmp, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return null;
		}
		$size = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ext  = array( IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp' )[ $size[2] ?? 0 ] ?? '';
		if ( '' === $ext || $size[0] < 600 ) {
			wp_delete_file( $tmp );
			return null;
		}
		$id = media_handle_sideload( array( 'name' => ( sanitize_title( mb_substr( $alt, 0, 60 ) ) ?: 'foto' ) . '.' . $ext, 'tmp_name' => $tmp ), 0, null, array( 'post_title' => $alt, 'post_excerpt' => wp_strip_all_tags( $credit ) ) );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return null;
		}
		update_post_meta( $id, self::KEY, $key );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		return array( 'id' => (int) $id, 'credit' => $credit );
	}
}
