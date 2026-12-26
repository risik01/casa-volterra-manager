<?php
namespace CVM\Site;

use CVM\Guide\Translator;
use CVM\Log;
use CVM\Pricing\Claude;

defined( 'ABSPATH' ) || exit;

/**
 * Inglese di articoli e pagine. Copia le traduzioni che TranslatePress ha già e le tiene
 * nel post: il sito nuovo le usa anche se un domani quel plugin viene tolto.
 */
final class English {

	public const META = '_cvm_en';
	/** Altre pagine da tradurre oltre a quelle sulla città. */
	private const PAGES = array( 'terms-conditions', 'privacy-ospiti' );

	/** @return array{title:string,content:string,excerpt:string}|null */
	public static function get( int $id ): ?array {
		$m = get_post_meta( $id, self::META, true );
		return is_array( $m ) && ! empty( $m['title'] ) && isset( $m['content'] ) ? $m + array( 'excerpt' => '' ) : null;
	}

	/** Traduzione scritta a mano: vale finché il testo italiano non cambia. */
	public static function set( int $id, string $title, string $content ): void {
		update_post_meta( $id, self::META, wp_slash( array( 'title' => $title, 'content' => wp_kses_post( $content ), 'excerpt' => '', 'sign' => self::sign( get_post( $id ) ), 'last' => time() ) ) );
	}

	private static function sign( \WP_Post $p ): string {
		return md5( $p->post_title . '|' . $p->post_content . '|' . $p->post_excerpt );
	}

	/** Contenuti da avere in inglese. @return int[] */
	public static function ids(): array {
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => -1, 'fields' => 'ids', 'has_password' => false ) );
		foreach ( array_merge( array_column( Content::AREA, 0 ), self::PAGES ) as $slug ) {
			$p = get_page_by_path( $slug );
			if ( $p && 'publish' === $p->post_status ) {
				$ids[] = $p->ID;
			}
		}
		return array_map( 'intval', $ids );
	}

	/** Mancanti o cambiati dopo l'ultima copia. @return int[] */
	public static function todo(): array {
		return array_values(
			array_filter(
				self::ids(),
				static function ( int $id ): bool {
					$m = get_post_meta( $id, self::META, true );
					return ! is_array( $m ) || ( $m['sign'] ?? '' ) !== self::sign( get_post( $id ) ) && ( $m['last'] ?? 0 ) < time() - DAY_IN_SECONDS;
				}
			)
		);
	}

	public static function available(): bool {
		return function_exists( 'trp_translate' ) || has_filter( 'cvm_site_translate' ) || ( Claude::configured() && ! get_option( 'cvm_ai_credit' ) );
	}

	/** Un pezzo di HTML in inglese, '' se non riesce. */
	private static function translate( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		$out = has_filter( 'cvm_site_translate' ) ? (string) apply_filters( 'cvm_site_translate', '', $html ) : (string) trp_translate( $html, 'en_GB', false );
		$out = (string) preg_replace( array( '#</?trp-[^>]*>#', '#\sdata-(?:trp|no)-[a-z-]+(?:="[^"]*")?#', '/#TRPLINKPROCESSED/' ), '', $out );
		return trim( $out );
	}

	/** Copia la traduzione di un articolo. Il testo passa dagli stessi ritocchi del tema, altrimenti le frasi già tradotte non si riconoscono. */
	public static function import( int $id ): bool {
		$p = get_post( $id );
		if ( ! $p || ! self::available() ) {
			return false;
		}
		$old  = get_post_meta( $id, self::META, true );
		$old  = is_array( $old ) ? $old : array();
		$html = (string) preg_replace( '/<!--.*?-->/s', '', strip_shortcodes( $p->post_content ) );
		$html = wptexturize( wpautop( $html ) );
		if ( ! function_exists( 'trp_translate' ) && ! has_filter( 'cvm_site_translate' ) ) {
			return self::ask( $p, $html, $old );
		}
		$t    = trim( wp_strip_all_tags( self::translate( '<h1>' . wptexturize( $p->post_title ) . '</h1>' ) ) );
		$c    = self::translate( '<div>' . $html . '</div>' );
		$x    = '' !== $p->post_excerpt ? trim( wp_strip_all_tags( self::translate( '<p>' . wptexturize( $p->post_excerpt ) . '</p>' ) ) ) : '';
		$a    = strlen( wp_strip_all_tags( $html ) );
		$b    = strlen( wp_strip_all_tags( $c ) );
		// Uguale all'originale o monca: si tiene la copia di prima, se c'è, e si riprova domani.
		if ( '' === $t || ( $a > 200 && ( $b < $a * 0.5 || trim( wp_strip_all_tags( $c ) ) === trim( wp_strip_all_tags( $html ) ) ) ) ) {
			update_post_meta( $id, self::META, wp_slash( array( 'last' => time() ) + $old ) );
			return false;
		}
		update_post_meta( $id, self::META, wp_slash( array( 'title' => $t, 'content' => wp_kses_post( $c ), 'excerpt' => $x, 'sign' => self::sign( $p ), 'last' => time() ) ) );
		return true;
	}

	/** Senza TranslatePress traduce Claude: solo articoli nuovi o cambiati. @param array<string,mixed> $old */
	private static function ask( \WP_Post $p, string $html, array $old ): bool {
		update_post_meta( $p->ID, self::META, wp_slash( array( 'last' => time() ) + $old ) ); // Prima di partire: se qualcosa va storto si riprova domani.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		try {
			$r = Translator::translate( array( 'title' => wp_strip_all_tags( $p->post_title ), 'body' => $html ), 'it', 'en' );
			$x = '' !== $p->post_excerpt ? Translator::translate( array( 'title' => wp_strip_all_tags( $p->post_excerpt ), 'body' => '' ), 'it', 'en' )['title'] : '';
		} catch ( \Throwable $e ) {
			Log::warning( 'site', 'Articolo non tradotto in inglese: ' . $e->getMessage(), array( 'articolo' => $p->ID ) );
			return false;
		}
		update_post_meta( $p->ID, self::META, wp_slash( array( 'title' => $r['title'], 'content' => $r['body'], 'excerpt' => $x, 'sign' => self::sign( $p ), 'last' => time() ) ) );
		return true;
	}

	/** Pochi per volta. @return array{done:int,left:int,total:int} */
	public static function run( int $max = 3 ): array {
		$todo = self::available() ? self::todo() : array();
		$ok   = 0;
		foreach ( array_slice( $todo, 0, $max ) as $id ) {
			$ok += self::import( $id ) ? 1 : 0;
		}
		return array( 'done' => $ok, 'left' => max( 0, count( $todo ) - $max ) ) + self::count();
	}

	/** @return array{have:int,total:int} */
	public static function count(): array {
		$ids = self::ids();
		return array( 'have' => count( array_filter( $ids, static fn( $i ) => null !== self::get( $i ) ) ), 'total' => count( $ids ) );
	}
}
