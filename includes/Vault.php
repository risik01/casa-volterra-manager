<?php
namespace CVM;

use CVM\Direct\Mailer;

defined( 'ABSPATH' ) || exit;

/**
 * Archivio protetto: dati degli ospiti e ricevute si vedono solo dopo il codice
 * dell'app authenticator (TOTP, RFC 6238), oltre alla password di WordPress.
 * Il segreto è uno per tutto il sito: un nuovo amministratore non può registrarne uno suo.
 *
 * Telefono e codici di recupero persi: define( 'CVM_VAULT_RESET', true ) in wp-config.php,
 * nuova attivazione, poi togliere la riga.
 */
final class Vault {

	private const OPTION   = 'cvm_vault';
	private const MINUTES  = 15;
	private const FAILURES = 5;
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	public static function init(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route( 'cvm/v1', '/admin/vault', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
			}
		);
	}

	public static function configured(): bool {
		return ! ( defined( 'CVM_VAULT_RESET' ) && CVM_VAULT_RESET ) && self::exists();
	}

	/** Guarda il dato grezzo: se la chiave di cifratura cambia, l'archivio resta chiuso invece di tornare "da attivare". */
	private static function exists(): bool {
		$all = get_option( Secrets::OPTION, array() );
		return is_array( $all ) && ! empty( $all['vault_totp'] );
	}

	private static function session(): string {
		$t = wp_get_session_token();
		return '' === $t ? '' : 'cvm_vault_' . substr( hash_hmac( 'sha256', get_current_user_id() . '|' . $t, wp_salt( 'nonce' ) ), 0, 32 );
	}

	public static function open(): bool {
		$k = self::session();
		return '' !== $k && self::configured() && current_user_can( Installer::CAP_MANAGE ) && (int) get_transient( $k ) > time();
	}

	private static function grant(): void {
		set_transient( self::session(), time() + self::MINUTES * MINUTE_IN_SECONDS, self::MINUTES * MINUTE_IN_SECONDS );
	}

	public static function lock(): void {
		if ( '' !== self::session() ) {
			delete_transient( self::session() );
		}
	}

	/** @return array<string,mixed> */
	private static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'recovery' => array(), 'step' => 0, 'fails' => array() );
	}

	/** @param array<string,mixed> $d */
	private static function put( array $d ): void {
		update_option( self::OPTION, $d + self::data(), false );
	}

	/* ---------- Codici ---------- */

	public static function code( string $secret, int $step ): string {
		$bits = '';
		foreach ( str_split( $secret ) as $c ) {
			$bits .= str_pad( decbin( (int) strpos( self::ALPHABET, $c ) ), 5, '0', STR_PAD_LEFT );
		}
		$key = '';
		foreach ( str_split( $bits, 8 ) as $b ) {
			$key .= 8 === strlen( $b ) ? chr( (int) bindec( $b ) ) : '';
		}
		$h = hash_hmac( 'sha1', pack( 'J', $step ), $key, true );
		$o = ord( $h[19] ) & 15;
		return str_pad( (string) ( ( unpack( 'N', substr( $h, $o, 4 ) )[1] & 0x7fffffff ) % 1000000 ), 6, '0', STR_PAD_LEFT );
	}

	/** Passo di 30 secondi a cui corrisponde il codice, 0 se sbagliato. Un codice vale una volta sola. */
	private static function match( string $secret, string $code, int $after ): int {
		$now = intdiv( time(), 30 );
		foreach ( array( 0, -1, 1 ) as $d ) {
			if ( $now + $d > $after && '' !== $secret && hash_equals( self::code( $secret, $now + $d ), $code ) ) {
				return $now + $d;
			}
		}
		return 0;
	}

	/** @return string[] */
	private static function new_recovery(): array {
		$plain = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$plain[] = implode( '-', str_split( bin2hex( random_bytes( 6 ) ), 4 ) );
		}
		self::put( array( 'recovery' => array_map( static fn( $c ) => hash_hmac( 'sha256', str_replace( '-', '', $c ), 'cvm-vault' ), $plain ) ) );
		return $plain;
	}

	private static function check( string $input ): bool {
		$d = self::data();
		$c = strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', $input ) );
		if ( preg_match( '/^\d{6}$/', $c ) ) {
			$s = self::match( Secrets::get( 'vault_totp' ), $c, (int) $d['step'] );
			if ( $s ) {
				self::put( array( 'step' => $s ) );
			}
			return $s > 0;
		}
		$i = array_search( hash_hmac( 'sha256', $c, 'cvm-vault' ), $d['recovery'], true );
		if ( false === $i ) {
			return false;
		}
		unset( $d['recovery'][ $i ] );
		self::put( array( 'recovery' => array_values( $d['recovery'] ) ) );
		self::tell( 'Archivio aperto con un codice di recupero', array( 'Codici di recupero rimasti: ' . count( $d['recovery'] ) . '.' ) );
		return true;
	}

	/** @param string[] $lines */
	private static function tell( string $title, array $lines ): void {
		$who = wp_get_current_user()->user_login;
		Log::warning( 'vault', $title, array( 'utente' => $who ) );
		Mailer::notice( $title, array_merge( array( 'Utente: ' . $who, '' ), $lines, array( '', 'Se non sei stato tu, cambia subito la password di WordPress.' ) ) );
	}

	/* ---------- REST ---------- */

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		$err  = static fn( string $m, int $s = 422 ): \WP_Error => new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
		$ok   = static fn( array $x = array() ): \WP_REST_Response => new \WP_REST_Response( array( 'ok' => true ) + $x );
		$do   = (string) $req->get_param( 'do' );
		$code = is_string( $req->get_param( 'code' ) ) ? $req->get_param( 'code' ) : '';
		if ( '' === self::session() ) {
			return $err( 'Accedi a WordPress dal browser.', 403 );
		}
		if ( 'lock' === $do ) {
			self::lock();
			return $ok();
		}
		$pending = 'cvm_vault_new_' . get_current_user_id();
		if ( in_array( $do, array( 'start', 'confirm' ), true ) && self::configured() && ! self::open() ) {
			return $err( 'Apri prima l\'archivio con il codice attuale.', 403 );
		}
		if ( 'start' === $do ) {
			$s = '';
			for ( $i = 0; $i < 32; $i++ ) {
				$s .= self::ALPHABET[ random_int( 0, 31 ) ];
			}
			set_transient( $pending, Crypto::encrypt( $s ), 15 * MINUTE_IN_SECONDS );
			$name = 'Casa Volterra:' . wp_parse_url( home_url(), PHP_URL_HOST );
			return $ok( array( 'secret' => trim( chunk_split( $s, 4, ' ' ) ), 'uri' => 'otpauth://totp/' . rawurlencode( $name ) . '?secret=' . $s . '&issuer=' . rawurlencode( 'Casa Volterra' ) ) );
		}
		if ( 'confirm' === $do ) {
			$s    = Crypto::decrypt( (string) get_transient( $pending ) );
			$step = self::match( $s, (string) preg_replace( '/\D/', '', $code ), 0 );
			if ( ! $step ) {
				return $err( 'Codice non valido. Controlla che l\'ora del telefono sia automatica e riprova.' );
			}
			Secrets::set( 'vault_totp', $s );
			delete_transient( $pending );
			self::put( array( 'step' => $step, 'fails' => array() ) );
			self::grant();
			self::tell( 'Authenticator attivato per l\'archivio protetto', array() );
			return $ok( array( 'recovery' => self::new_recovery() ) );
		}
		if ( 'recovery' === $do && self::open() ) {
			return $ok( array( 'recovery' => self::new_recovery() ) );
		}
		if ( 'unlock' === $do && self::configured() ) {
			$fails = array_values( array_filter( (array) self::data()['fails'], static fn( $t ) => $t > time() - 15 * MINUTE_IN_SECONDS ) );
			if ( count( $fails ) >= self::FAILURES ) {
				return $err( 'Troppi tentativi: riprova tra 15 minuti.', 429 );
			}
			if ( ! self::check( $code ) ) {
				$fails[] = time();
				self::put( array( 'fails' => $fails ) );
				if ( count( $fails ) >= self::FAILURES ) {
					self::tell( 'Troppi codici sbagliati per l\'archivio protetto', array( 'L\'archivio resta chiuso per 15 minuti.' ) );
				}
				return $err( 'Codice non valido o già usato.' );
			}
			self::put( array( 'fails' => array() ) );
			self::grant();
			Log::info( 'vault', 'Archivio protetto aperto', array( 'utente' => wp_get_current_user()->user_login ) );
			return $ok();
		}
		return $err( 'Azione non disponibile.', 400 );
	}

	/** Riquadro al posto dei dati quando l'archivio è chiuso, o barra "aperto". */
	public static function card(): void {
		$state = self::open() ? 'open' : ( self::configured() ? 'locked' : 'setup' );
		echo '<section class="cvm-card cvm-section cvm-vault" data-state="' . esc_attr( $state ) . '">';
		if ( 'open' === $state ) {
			echo '<p><strong>🔓 Archivio aperto</strong> per 15 minuti. <button type="button" class="button" data-vault="lock">Chiudi ora</button> <button type="button" class="button-link" data-vault="recovery">Nuovi codici di recupero</button> · <button type="button" class="button-link" data-vault="start">Cambia telefono</button></p><p class="description">Codici di recupero rimasti: ' . count( self::data()['recovery'] ) . '</p>';
		} elseif ( 'locked' === $state ) {
			echo '<h2>🔒 Archivio protetto</h2><p>Scrivi il codice a 6 cifre dell\'app authenticator, o un codice di recupero.</p><form class="cvm-vault-form"><label class="screen-reader-text" for="cvm-vault-code">Codice</label><input type="text" id="cvm-vault-code" class="regular-text" autocomplete="one-time-code" maxlength="20" required> <button class="button button-primary">Apri</button></form>';
		} else {
			echo '<h2>🔒 Attiva la protezione</h2><p>Dati degli ospiti e ricevute si apriranno solo con il codice di un\'app authenticator sul tuo telefono, oltre alla password di WordPress.</p><p><button type="button" class="button button-primary" data-vault="start">Attiva l\'authenticator</button></p>';
		}
		echo '<div class="cvm-vault-box"></div><p class="cvm-result" aria-live="polite"></p></section>';
	}
}
