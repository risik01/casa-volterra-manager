<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Cifratura simmetrica con libsodium (XSalsa20-Poly1305).
 * Formato: "cvm1:" + base64(nonce || testo cifrato).
 */
final class Crypto {

	private const PREFIX = 'cvm1:';

	private static function key(): string {
		$material = ( defined( 'CVM_SECRET_KEY' ) && '' !== (string) CVM_SECRET_KEY )
			? (string) CVM_SECRET_KEY
			: wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' );
		return sodium_crypto_generichash( 'cvm-secrets-v1|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function decrypt( string $encoded ): string {
		if ( '' === $encoded || strpos( $encoded, self::PREFIX ) !== 0 ) {
			return '';
		}
		$raw = base64_decode( substr( $encoded, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}
}
