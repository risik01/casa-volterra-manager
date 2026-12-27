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

	private static string $who = '';

	private const OPTION   = 'cvm_vault';
	private const MINUTES  = 15;
	private const FAILURES = 5;
	private const PHONE    = 'cvm_phone';
	private const DAYS     = 90;
	private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

	public static function init(): void {
		add_filter( 'authenticate', array( self::class, 'gate' ), 9999, 1 );
		add_action( 'login_form_login', array( self::class, 'already_in' ) );
		add_filter( 'login_message', static fn( $m ) => isset( $_GET['cvm_scaduto'] ) ? $m . '<p class="message">Il tempo per il codice è scaduto: accedi di nuovo.</p>' : $m ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		add_action( 'login_form_cvm_2fa', array( self::class, 'second_step' ) );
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

	private static function session( string $t = '', int $user = 0 ): string {
		$t = '' !== $t ? $t : wp_get_session_token();
		return '' === $t ? '' : 'cvm_vault_' . substr( hash_hmac( 'sha256', ( $user ?: get_current_user_id() ) . '|' . $t, wp_salt( 'nonce' ) ), 0, 32 );
	}

	public static function open(): bool {
		$k = self::session();
		return '' !== $k && self::configured() && current_user_can( Installer::CAP_MANAGE ) && (int) get_transient( $k ) > time();
	}

	private static function grant( string $key = '' ): void {
		set_transient( '' !== $key ? $key : self::session(), time() + self::MINUTES * MINUTE_IN_SECONDS, self::MINUTES * MINUTE_IN_SECONDS );
	}

	public static function lock(): void {
		if ( '' !== self::session() ) {
			delete_transient( self::session() );
		}
	}

	/** @return array<string,mixed> */
	private static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'recovery' => array(), 'step' => 0, 'fails' => array(), 'login' => false, 'key_saved' => false, 'phones' => array() );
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
		$who = wp_get_current_user()->user_login ?: self::$who;
		Log::warning( 'vault', $title, array( 'utente' => $who ) );
		Mailer::notice( $title, array_merge( array( 'Utente: ' . $who, '' ), $lines, array( '', 'Se non sei stato tu, cambia subito la password di WordPress.' ) ) );
	}

	/** Prova un codice. '' se va bene, altrimenti il motivo. */
	private static function attempt( string $code ): string {
		$fails = array_values( array_filter( (array) self::data()['fails'], static fn( $t ) => $t > time() - 15 * MINUTE_IN_SECONDS ) );
		if ( count( $fails ) >= self::FAILURES ) {
			return 'Troppi tentativi: riprova tra 15 minuti.';
		}
		if ( self::check( $code ) ) {
			self::put( array( 'fails' => array() ) );
			return '';
		}
		$fails[] = time();
		self::put( array( 'fails' => $fails ) );
		if ( count( $fails ) >= self::FAILURES ) {
			self::tell( 'Troppi codici sbagliati per l\'archivio protetto', array( 'Archivio e accesso con codice restano chiusi per 15 minuti.' ) );
		}
		return 'Codice non valido o già usato.';
	}

	/* ---------- Accesso a WordPress ---------- */

	/** Chi è già dentro e apre la pagina di login va dove voleva andare, invece di rivedere utente e password. */
	public static function already_in(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && empty( $_GET['reauth'] ) && ! isset( $_GET['interim-login'] ) && is_user_logged_in() ) {
			$to = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';
			wp_safe_redirect( '' !== $to ? $to : admin_url() );
			exit;
		}
		// Telefono già riconosciuto: basta il codice. Con ?cvm_password=1 si torna alla password.
		if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && empty( $_GET['cvm_password'] ) && ! isset( $_GET['cvm_scaduto'] ) && ! isset( $_GET['loggedout'] ) ) {
			$user = self::phone_user();
			if ( $user ) {
				self::form( self::ticket( $user, true ) );
			}
		}
		// phpcs:enable
	}

	/* ---------- Telefoni ricordati: il cookie segreto fa da primo fattore, il codice da secondo ---------- */

	private static function phone_user(): ?\WP_User {
		$c = isset( $_COOKIE[ self::PHONE ] ) && is_string( $_COOKIE[ self::PHONE ] ) ? explode( '.', $_COOKIE[ self::PHONE ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 2 !== count( $c ) || ! self::login_on() ) {
			return null;
		}
		$t = self::data()['phones'][ $c[0] ] ?? null;
		if ( ! is_array( $t ) || $t['until'] < time() || ! hash_equals( $t['hash'], hash( 'sha256', $c[1] ) ) ) {
			return null;
		}
		$user = get_user_by( 'id', $t['user'] );
		// Password cambiata: il telefono va riconosciuto di nuovo.
		return $user && hash_equals( $t['pass'], substr( $user->user_pass, -12 ) ) ? $user : null;
	}

	/** Ricorda il telefono, o ne allunga la durata. Il segreto si ricava dalla chiave del passaggio, così un doppio invio dà lo stesso cookie. */
	private static function remember_phone( \WP_User $user, string $key ): void {
		$id  = substr( hash( 'sha256', 'id|' . $key ), 0, 16 );
		$sec = hash_hmac( 'sha256', 'cvm-phone|' . $key, wp_salt( 'auth' ) );
		$all = array_filter( (array) self::data()['phones'], static fn( $t ) => $t['until'] > time() );
		$new = ! isset( $all[ $id ] );
		$all[ $id ] = array( 'user' => $user->ID, 'hash' => hash( 'sha256', $sec ), 'pass' => substr( $user->user_pass, -12 ), 'until' => time() + self::DAYS * DAY_IN_SECONDS, 'made' => time() );
		self::put( array( 'phones' => array_slice( $all, -5, null, true ) ) );
		setcookie( self::PHONE, $id . '.' . $sec, array( 'expires' => time() + self::DAYS * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		if ( $new ) {
			self::tell( 'Un telefono ora entra con il solo codice', array( 'Vale ' . self::DAYS . ' giorni, solo su quel telefono. Per toglierlo: Adempimenti → archivio → Sicurezza → Dimentica i telefoni.' ) );
		}
	}

	private static function renew_phone(): void {
		$id  = explode( '.', (string) ( $_COOKIE[ self::PHONE ] ?? '' ) )[0]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$all = self::data()['phones'];
		if ( isset( $all[ $id ] ) && self::phone_user() ) {
			$all[ $id ]['until'] = time() + self::DAYS * DAY_IN_SECONDS;
			self::put( array( 'phones' => $all ) );
			setcookie( self::PHONE, (string) $_COOKIE[ self::PHONE ], array( 'expires' => $all[ $id ]['until'], 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
	}

	/** Due invii insieme si mettono in fila; il blocco cade da solo a fine richiesta. */
	private static function queue( string $id ): void {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', substr( $id, 0, 60 ) ) );
		$wpdb->suppress_errors( $quiet );
		if ( '1' !== (string) $got ) {
			static $file;
			$file = @fopen( get_temp_dir() . 'cvm-accesso.lock', 'c' ); // phpcs:ignore
			if ( $file ) {
				flock( $file, LOCK_EX );
			}
		}
	}

	public static function login_on(): bool {
		return self::configured() && ! empty( self::data()['login'] );
	}

	/**
	 * Dopo la password giusta, chi gestisce il sito deve dare anche il codice. Le password per applicazioni non passano da qui.
	 *
	 * @param mixed $user
	 * @return mixed
	 */
	public static function gate( $user ) {
		if ( ! $user instanceof \WP_User || ! self::login_on() || did_action( 'application_password_did_authenticate' ) || ! ( $user->has_cap( Installer::CAP_MANAGE ) || $user->has_cap( 'manage_options' ) ) ) {
			return $user;
		}
		if ( 'wp-login.php' !== ( $GLOBALS['pagenow'] ?? '' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return new \WP_Error( 'cvm_2fa', 'Per questo utente serve il codice dell\'authenticator: accedi da wp-login.php.' );
		}
		self::form( self::ticket( $user, false ) );
	}

	/** Passaggio aperto per 10 minuti in attesa del codice. */
	private static function ticket( \WP_User $user, bool $phone ): string {
		// phpcs:disable WordPress.Security.NonceVerification
		$key = bin2hex( random_bytes( 20 ) );
		set_transient(
			'cvm_2fa_' . hash( 'sha256', $key ),
			array(
				'user'     => $user->ID,
				'remember' => $phone || ! empty( $_POST['rememberme'] ),
				'to'       => isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '',
				'interim'  => isset( $_REQUEST['interim-login'] ),
				'pass'     => substr( $user->user_pass, -12 ),
				'phone'    => $phone,
			),
			10 * MINUTE_IN_SECONDS
		);
		// phpcs:enable
		return $key;
	}

	private static function form( string $key, string $error = '' ): void {
		nocache_headers();
		wp_enqueue_style( 'cvm-otp', CVM_URL . 'assets/css/otp.css', array(), CVM_VERSION );
		wp_register_script( 'cvm-otp', CVM_URL . 'assets/js/otp.js', array(), CVM_VERSION, true );
		login_header( 'Codice di verifica', '' !== $error ? '' : '<p class="message">Scrivi il codice dell\'app authenticator, lo stesso dell\'archivio di Casa Volterra. </p>', '' !== $error ? new \WP_Error( 'cvm_2fa', $error ) : null );
		echo '<form method="post" action="' . esc_url( site_url( 'wp-login.php?action=cvm_2fa', 'login_post' ) ) . '"><input type="hidden" name="cvm_key" value="' . esc_attr( $key ) . '"><p><label for="cvm_code">Codice a 6 cifre</label><input type="text" name="cvm_code" id="cvm_code" class="input" size="20" maxlength="20" autocomplete="one-time-code" data-otp="recovery" autofocus required></p>';
		$p = get_transient( 'cvm_2fa_' . hash( 'sha256', $key ) );
		if ( is_array( $p ) && empty( $p['phone'] ) && wp_is_mobile() ) {
			echo '<p class="forgetmenot" style="float:none;margin-bottom:16px"><label><input type="checkbox" name="cvm_phone" value="1" checked> Su questo telefono, la prossima volta chiedi solo il codice</label></p>';
		}
		echo '<p class="submit"><button class="button button-primary button-large">Accedi</button></p></form>';
		if ( is_array( $p ) && ! empty( $p['phone'] ) ) {
			echo '<p id="nav"><a href="' . esc_url( add_query_arg( 'cvm_password', 1, wp_login_url( $p['to'] ) ) ) . '">Entra con utente e password</a></p>';
		}
		wp_print_scripts( 'cvm-otp' );
		login_footer();
		exit;
	}

	public static function second_step(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		$key = isset( $_POST['cvm_key'] ) && is_string( $_POST['cvm_key'] ) ? preg_replace( '/[^a-f0-9]/', '', $_POST['cvm_key'] ) : '';
		$in  = isset( $_POST['cvm_code'] ) && is_string( $_POST['cvm_code'] ) ? sanitize_text_field( wp_unslash( $_POST['cvm_code'] ) ) : '';
		// phpcs:enable
		$id   = 'cvm_2fa_' . hash( 'sha256', (string) $key );
		if ( '' !== $key ) {
			self::queue( $id );
		}
		$p    = '' !== $key ? get_transient( $id ) : false;
		$user = is_array( $p ) ? get_user_by( 'id', $p['user'] ) : false;
		if ( ! $user || substr( $user->user_pass, -12 ) !== $p['pass'] || ( ! empty( $p['phone'] ) && self::phone_user()?->ID !== $user->ID ) || ! self::configured() ) {
			wp_safe_redirect( is_user_logged_in() ? admin_url() : add_query_arg( 'cvm_scaduto', 1, wp_login_url() ) );
			exit;
		}
		self::$who = $user->user_login;
		// Lo stesso invio arrivato due volte (sesta cifra e poi pulsante) deve entrare, non tornare al login.
		$same  = hash_hmac( 'sha256', $in, (string) $key );
		$again = static fn( $x ): bool => is_array( $x ) && isset( $x['done'] ) && hash_equals( $x['done'], $same );
		if ( isset( $p['done'] ) && ! $again( $p ) ) {
			wp_safe_redirect( wp_login_url() );
			exit;
		}
		if ( ! $again( $p ) ) {
			$bad = self::attempt( $in );
			if ( '' !== $bad ) {
				self::form( (string) $key, $bad );
			}
		}
		$repeat = $again( $p );
		$token  = $repeat ? (string) $p['token'] : \WP_Session_Tokens::get_instance( $user->ID )->create( time() + ( $p['remember'] ? 14 : 2 ) * DAY_IN_SECONDS );
		if ( ! $repeat ) {
			set_transient( $id, array( 'done' => $same, 'token' => $token ) + $p, MINUTE_IN_SECONDS );
		}
		wp_set_auth_cookie( $user->ID, (bool) $p['remember'], '', $token );
		if ( ! empty( $p['phone'] ) ) {
			self::renew_phone();
		} elseif ( ! empty( $_POST['cvm_phone'] ) && wp_is_mobile() ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::remember_phone( $user, (string) $key );
		}
		wp_set_current_user( $user->ID );
		self::grant( self::session( $token, $user->ID ) );
		if ( ! $repeat ) {
			do_action( 'wp_login', $user->user_login, $user );
		}
		if ( $p['interim'] ) {
			$GLOBALS['interim_login'] = 'success'; // La finestrella "sessione scaduta" si chiude da sola.
			login_header( '', '<p class="message">Accesso eseguito.</p>' );
			echo '</div></body></html>';
			exit;
		}
		wp_safe_redirect( '' !== $p['to'] ? $p['to'] : admin_url() );
		exit;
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
			self::put( array( 'step' => $step, 'fails' => array(), 'phones' => array() ) );
			self::grant();
			self::tell( 'Authenticator attivato per l\'archivio protetto', array() );
			return $ok( array( 'recovery' => self::new_recovery() ) );
		}
		if ( self::open() && in_array( $do, array( 'login-on', 'login-off' ), true ) ) {
			self::put( array( 'login' => 'login-on' === $do ) );
			self::tell( 'login-on' === $do ? 'Doppia verifica all\'accesso attivata' : 'Doppia verifica all\'accesso disattivata', array() );
			return $ok();
		}
		if ( 'phones-forget' === $do && self::open() ) {
			self::put( array( 'phones' => array() ) );
			return $ok();
		}
		if ( 'key' === $do && self::open() ) {
			Log::warning( 'vault', 'Chiave di cifratura mostrata', array( 'utente' => wp_get_current_user()->user_login ) );
			return defined( 'CVM_SECRET_KEY' ) && '' !== (string) CVM_SECRET_KEY ? $ok( array( 'line' => "define( 'CVM_SECRET_KEY', '" . CVM_SECRET_KEY . "' );" ) ) : $err( 'In wp-config.php manca CVM_SECRET_KEY.' );
		}
		if ( 'key-saved' === $do && self::open() ) {
			self::put( array( 'key_saved' => true ) );
			return $ok();
		}
		if ( 'recovery' === $do && self::open() ) {
			return $ok( array( 'recovery' => self::new_recovery() ) );
		}
		if ( 'unlock' === $do && self::configured() ) {
			$bad = self::attempt( $code );
			if ( '' !== $bad ) {
				return $err( $bad, str_starts_with( $bad, 'Troppi' ) ? 429 : 422 );
			}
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
			$on  = self::login_on();
			$who = array_map( static fn( $u ) => $u->user_login, get_users( array( 'capability' => 'manage_options' ) ) );
			echo '<details' . ( $on && self::data()['key_saved'] ? '' : ' open' ) . '><summary><strong>Sicurezza</strong></summary><p><strong>Accesso a WordPress:</strong> ' . ( $on ? 'password più codice, attivo. <button type="button" class="button" data-vault="login-off">Disattiva</button>' : 'solo password. <button type="button" class="button button-primary" data-vault="login-on">Chiedi il codice anche all\'accesso</button>' ) . '</p><p class="description">Usa lo stesso codice di questo archivio, nessuna voce in più nell\'app. Vale per gli amministratori: ' . esc_html( implode( ', ', $who ) ) . '. Chi non ha il codice sul telefono non entra più.</p>';
			$ph = array_filter( (array) self::data()['phones'], static fn( $t ) => $t['until'] > time() );
			if ( $on ) {
				echo '<p><strong>Telefoni che entrano con il solo codice:</strong> ' . ( $ph ? esc_html( implode( ', ', array_map( static fn( $t ) => ( get_userdata( $t['user'] )->user_login ?? '?' ) . ' dal ' . wp_date( 'j M Y', $t['made'] ), $ph ) ) ) . ' <button type="button" class="button" data-vault="phones-forget">Dimentica i telefoni</button>' : 'nessuno. Si aggiungono entrando una volta dal telefono con password e codice.' ) . '</p>';
			}
			echo '<p><strong>Chiave di cifratura:</strong> ' . ( self::data()['key_saved'] ? 'copia messa al sicuro ✓ ' : 'da copiare una volta. ' ) . '<button type="button" class="button" data-vault="key">Mostra e copia</button></p><p class="description">È la chiave che apre dati e ricevute. Se il sito si perde e va ripristinato altrove, senza questa riga restano illeggibili.</p></details>';
		} elseif ( 'locked' === $state ) {
			echo '<h2>🔒 Archivio protetto</h2><p>Scrivi il codice a 6 cifre dell\'app authenticator.</p><form class="cvm-vault-form"><label class="screen-reader-text" for="cvm-vault-code">Codice</label><input type="text" id="cvm-vault-code" class="regular-text" autocomplete="one-time-code" maxlength="20" data-otp="recovery" required> <button class="button button-primary">Apri</button></form>';
		} else {
			echo '<h2>🔒 Attiva la protezione</h2><p>Dati degli ospiti e ricevute si apriranno solo con il codice di un\'app authenticator sul tuo telefono, oltre alla password di WordPress.</p><p><button type="button" class="button button-primary" data-vault="start">Attiva l\'authenticator</button></p>';
		}
		echo '<div class="cvm-vault-box"></div><p class="cvm-result" aria-live="polite"></p></section>';
	}
}
