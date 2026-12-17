<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Credenziali e token, salvati cifrati in un'opzione separata dalle impostazioni.
 *
 * La chiave di cifratura deriva dai "salt" di wp-config.php. Se li cambi, i
 * segreti non sono più leggibili: per evitarlo puoi definire in wp-config.php
 * una costante CVM_SECRET_KEY lunga e casuale, che ha la precedenza.
 */
final class Secrets {

	public const OPTION = 'cvm_secrets';

	public static function get( string $key ): string {
		$all = get_option( self::OPTION, array() );
		if ( ! is_array( $all ) || ! isset( $all[ $key ] ) ) {
			return '';
		}
		return Crypto::decrypt( (string) $all[ $key ] );
	}

	public static function set( string $key, string $value ): void {
		$all = get_option( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		if ( '' === $value ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = Crypto::encrypt( $value );
		}
		update_option( self::OPTION, $all, false );
	}

	public static function has( string $key ): bool {
		return '' !== self::get( $key );
	}

	/**
	 * Versione mascherata per l'interfaccia: "••••••a1b2".
	 */
	public static function masked( string $key ): string {
		$v = self::get( $key );
		if ( '' === $v ) {
			return '';
		}
		return str_repeat( '•', 6 ) . substr( $v, -4 );
	}
}
