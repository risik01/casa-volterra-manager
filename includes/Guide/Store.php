<?php
namespace CVM\Guide;

use CVM\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Contenuti e opzioni della guida, in un'unica opzione. Codice della cassetta e password Wi-Fi stanno tra i segreti cifrati.
 */
final class Store {

	public const OPTION = 'cvm_guide';
	public const PHASES = array( 'before', 'during', 'after' );
	public const ICONS  = array( '🔑', '🅿️', '📶', '📺', '💬', '🍽️', '🍷', '♻️', '🏠', '🛏️', '🚿', '🍳', '🔥', '❄️', '🧺', '🧳', '🚗', '🚌', '🗺️', '🏛️', '🎭', '🛒', '💊', '🚑', '☎️', '👶', '🐾', '🚭', '🕙', 'ℹ️', '⚠️', '⭐' );
	/** Lingue in cui sono pronti anche i testi fissi della pagina. */
	public const LANGS  = array( 'it' => 'Italiano', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español', 'nl' => 'Nederlands' );

	/** @return array<string,mixed> */
	public static function default_settings(): array {
		return array(
			'source'         => 'it',
			'langs'          => array( 'en', 'de', 'fr', 'es', 'nl' ),
			'hero'           => '',
			'color'          => '#1061FE',
			'require_unlock' => true,
			'code_hours'     => 24,
			'after_days'     => 7,
			'wifi_name'      => '',
			'whatsapp'       => '',
			'review_url'     => '',
			'lat'            => 43.4029,
			'lng'            => 10.8564,
			'show_map'       => true,
			'show_weather'   => true,
			'show_whatsapp'  => true,
			'show_checkin'   => true,
			'show_review'    => false,
			'show_rebook'    => false,
			'show_chat'      => true,
			'chat_name'      => 'Sofia',
			'chat_max'       => 30,
		);
	}

	/** @return array{settings:array<string,mixed>,sections:array<int,array<string,mixed>>} */
	public static function get(): array {
		$o = get_option( self::OPTION, array() );
		$o = is_array( $o ) ? $o : array();
		return array(
			'settings' => array_merge( self::default_settings(), (array) ( $o['settings'] ?? array() ) ),
			'sections' => array_values( (array) ( $o['sections'] ?? array() ) ),
		);
	}

	/** Impronta del testo di partenza: se cambia, la traduzione è da rifare. */
	public static function hash( array $s ): string {
		// L'editor aggiunge e toglie a capo tra un paragrafo e l'altro: non è una modifica del testo.
		return md5( $s['title'] . "\n" . trim( (string) preg_replace( '/(>)\s+|\s+(?=<(?:p|h[1-6]|ul|ol|li|\/ul|\/ol)\b)/', '$1', $s['body'] ) ) );
	}

	/** @param array<string,mixed> $s @param array<string,mixed>|null $t */
	private static function is_current( array $s, ?array $t ): bool {
		return $t && in_array( $t['hash'], array( self::hash( $s ), md5( $s['title'] . "\n" . $s['body'] ) ), true );
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array{settings:array<string,mixed>,sections:array<int,array<string,mixed>>}
	 */
	public static function save( array $data ): array {
		$in  = (array) ( $data['settings'] ?? array() );
		$def = self::default_settings();
		$set = array();
		foreach ( $def as $k => $d ) {
			$v = $in[ $k ] ?? $d;
			$set[ $k ] = match ( true ) {
				is_bool( $d )             => (bool) $v,
				'code_hours' === $k       => max( 0, min( 168, (int) $v ) ),
				'chat_max' === $k         => max( 1, min( 100, (int) $v ) ),
				'chat_name' === $k        => mb_substr( sanitize_text_field( (string) $v ), 0, 30 ) ?: 'Sofia',
				'after_days' === $k       => max( 0, min( 90, (int) $v ) ),
				'lat' === $k              => max( -90.0, min( 90.0, (float) $v ) ),
				'lng' === $k              => max( -180.0, min( 180.0, (float) $v ) ),
				'source' === $k           => isset( self::LANGS[ $v ] ) ? $v : 'it',
				'langs' === $k            => array_values( array_intersect( array_keys( self::LANGS ), (array) $v ) ),
				in_array( $k, array( 'hero', 'review_url' ), true ) => esc_url_raw( (string) $v, array( 'https', 'http' ) ),
				'color' === $k            => sanitize_hex_color( (string) $v ) ?: '#1061FE',
				'whatsapp' === $k         => (string) preg_replace( '/[^\d+ ]/', '', (string) $v ),
				default                   => sanitize_text_field( (string) $v ),
			};
		}
		$set['langs'] = array_values( array_diff( $set['langs'], array( $set['source'] ) ) );

		$sections = array();
		$seen     = array();
		foreach ( array_slice( (array) ( $data['sections'] ?? array() ), 0, 60 ) as $s ) {
			$s     = (array) $s;
			$title = sanitize_text_field( (string) ( $s['title'] ?? '' ) );
			if ( '' === $title ) {
				continue;
			}
			$id = sanitize_key( (string) ( $s['id'] ?? '' ) );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = 's' . strtolower( wp_generate_password( 8, false ) );
			}
			$seen[ $id ] = true;
			$row         = array(
				'id'     => $id,
				'icon'   => in_array( $s['icon'] ?? '', self::ICONS, true ) ? $s['icon'] : 'ℹ️',
				'title'  => $title,
				'body'   => trim( wp_kses_post( (string) ( $s['body'] ?? '' ) ) ),
				'when'   => array_values( array_intersect( self::PHASES, (array) ( $s['when'] ?? self::PHASES ) ) ),
				'active' => ! empty( $s['active'] ),
				'tr'     => array(),
			);
			$hash = self::hash( $row );
			foreach ( (array) ( $s['tr'] ?? array() ) as $l => $t ) {
				$t = (array) $t;
				if ( ! isset( self::LANGS[ $l ] ) || $l === $set['source'] || '' === trim( (string) ( $t['title'] ?? '' ) ) ) {
					continue;
				}
				$row['tr'][ $l ] = array(
					'title' => sanitize_text_field( (string) $t['title'] ),
					'body'  => trim( wp_kses_post( (string) ( $t['body'] ?? '' ) ) ),
					'hash'  => ! empty( $t['touched'] ) || empty( $t['hash'] ) ? $hash : preg_replace( '/[^a-f0-9]/', '', (string) $t['hash'] ),
				);
			}
			$sections[] = $row;
		}
		$out = array( 'settings' => $set, 'sections' => $sections );
		update_option( self::OPTION, $out, false );
		foreach ( array( 'lockbox_code', 'wifi_password' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$v = sanitize_text_field( (string) $data[ $k ] );
				if ( $v !== Secrets::get( $k ) ) {
					Secrets::set( $k, $v );
				}
			}
		}
		return $out;
	}

	/**
	 * Traduzioni mancanti o non più allineate al testo di partenza.
	 *
	 * @return array<int,array{id:string,lang:string,stale:bool}>
	 */
	public static function pending(): array {
		$g   = self::get();
		$out = array();
		foreach ( $g['sections'] as $s ) {
			if ( empty( $s['active'] ) ) {
				continue;
			}
			foreach ( $g['settings']['langs'] as $l ) {
				$t = $s['tr'][ $l ] ?? null;
				if ( ! self::is_current( $s, $t ) ) {
					$out[] = array( 'id' => $s['id'], 'lang' => $l, 'stale' => (bool) $t );
				}
			}
		}
		return $out;
	}

	/** @param array{title:string,body:string} $t */
	public static function put_translation( string $id, string $lang, array $t, string $hash ): bool {
		$g = self::get();
		foreach ( $g['sections'] as $i => $s ) {
			// Se nel frattempo il testo di partenza è cambiato, la traduzione è già vecchia.
			if ( $s['id'] === $id && self::hash( $s ) === $hash ) {
				$g['sections'][ $i ]['tr'][ $lang ] = array( 'title' => $t['title'], 'body' => $t['body'], 'hash' => $hash );
				update_option( self::OPTION, $g, false );
				return true;
			}
		}
		return false;
	}
}
