<?php
namespace CVM\App;

use CVM\Installer;
use CVM\Log;
use CVM\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Notifiche Web Push senza servizi intermedi: firma VAPID (RFC 8292) e contenuto cifrato (RFC 8291),
 * così Apple, Google e Mozilla recapitano il messaggio ma non possono leggerlo.
 */
final class Push {

	private const OPTION = 'cvm_push';
	private const RETRY  = 'cvm_push_retry';
	public const LOG     = 'cvm_push_log';
	private const KEEP   = 80;
	private const MAX    = 10;
	private const COOKIE = 'cvm_phone';
	/** Solo i servizi di notifica dei browser: l'indirizzo arriva dal telefono, il server non deve chiamarne altri. */
	private const HOSTS  = '/^(fcm\.googleapis\.com|web\.push\.apple\.com|[a-z0-9-]+\.push\.apple\.com|updates\.push\.services\.mozilla\.com|[a-z0-9-]+\.notify\.windows\.com)$/';

	/** @var array<string,array<string,mixed>> In attesa di partire a fine richiesta, una per argomento. */
	private static array $queue = array();
	private static bool $hooked = false;

	public static function b64( string $s ): string {
		return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
	}

	public static function unb64( string $s ): string {
		return (string) base64_decode( strtr( $s, '-_', '+/' ), true );
	}

	/** Chiave pubblica del sito; la coppia si crea la prima volta. */
	public static function public_key(): string {
		if ( '' === Secrets::get( 'vapid_private' ) ) {
			$k = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
			if ( ! $k || ! openssl_pkey_export( $k, $pem ) ) {
				throw new \RuntimeException( 'Il server non riesce a creare la chiave per le notifiche.' );
			}
			Secrets::set( 'vapid_private', $pem );
			update_option( self::OPTION, array(), false ); // Chiave nuova: le vecchie iscrizioni non valgono più.
		}
		return self::b64( self::point( openssl_pkey_get_private( Secrets::get( 'vapid_private' ) ) ) );
	}

	/** Punto pubblico non compresso, 65 byte. @param \OpenSSLAsymmetricKey|false $key */
	private static function point( $key ): string {
		$d = $key ? openssl_pkey_get_details( $key ) : false;
		if ( ! $d || empty( $d['ec']['x'] ) ) {
			throw new \RuntimeException( 'Chiave delle notifiche non leggibile.' );
		}
		return "\x04" . str_pad( $d['ec']['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $d['ec']['y'], 32, "\0", STR_PAD_LEFT );
	}

	/** Contenuto cifrato per un solo dispositivo (aes128gcm). */
	public static function encrypt( string $plain, string $p256dh, string $auth ): string {
		$ua = self::unb64( $p256dh );
		$au = self::unb64( $auth );
		if ( 65 !== strlen( $ua ) || "\x04" !== $ua[0] || 16 !== strlen( $au ) ) {
			throw new \InvalidArgumentException( 'Iscrizione non valida.' );
		}
		$pem   = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $ua ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
		$mine  = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
		$as    = self::point( $mine );
		$other = openssl_pkey_get_public( $pem );
		$ecdh  = $other ? openssl_pkey_derive( $other, $mine, 32 ) : false;
		if ( false === $ecdh ) {
			throw new \InvalidArgumentException( 'Iscrizione non valida.' );
		}
		$ikm  = hash_hkdf( 'sha256', str_pad( $ecdh, 32, "\0", STR_PAD_LEFT ), 32, "WebPush: info\0" . $ua . $as, $au );
		$salt = random_bytes( 16 );
		$cek  = hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt );
		$non  = hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt );
		$tag  = '';
		$c    = openssl_encrypt( $plain . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $non, $tag );
		return $salt . pack( 'N', 4096 ) . chr( 65 ) . $as . $c . $tag;
	}

	private static function jwt( string $endpoint ): string {
		$h   = self::b64( (string) wp_json_encode( array( 'typ' => 'JWT', 'alg' => 'ES256' ) ) );
		$c   = self::b64( (string) wp_json_encode( array( 'aud' => 'https://' . wp_parse_url( $endpoint, PHP_URL_HOST ), 'exp' => time() + 12 * HOUR_IN_SECONDS, 'sub' => home_url( '/' ) ), JSON_UNESCAPED_SLASHES ) );
		$der = '';
		openssl_sign( "$h.$c", $der, openssl_pkey_get_private( Secrets::get( 'vapid_private' ) ), OPENSSL_ALGO_SHA256 );
		$o   = 2; // SEQUENCE: due INTEGER di lunghezza variabile, da portare a 32 byte ciascuno.
		$raw = '';
		for ( $i = 0; $i < 2; $i++ ) {
			$n    = ord( $der[ $o + 1 ] );
			$raw .= str_pad( ltrim( substr( $der, $o + 2, $n ), "\0" ), 32, "\0", STR_PAD_LEFT );
			$o   += 2 + $n;
		}
		return "$h.$c." . self::b64( $raw );
	}

	/* ---------- Dispositivi ---------- */

	/** @return array<string,array<string,mixed>> */
	public static function devices(): array {
		$d = get_option( self::OPTION, array() );
		return is_array( $d ) ? $d : array();
	}

	/** Segno di questo telefono, in un cookie: l'iscrizione di iPhone cambia da sola, questo no. */
	public static function phone(): string {
		$c = $_COOKIE[ self::COOKIE ] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return is_string( $c ) && preg_match( '/^[a-f0-9]{32}$/', $c ) ? $c : '';
	}

	/** Lo scrive o lo rinnova a ogni apertura dell'app. */
	public static function mark_phone(): void {
		$c = self::phone() ?: bin2hex( random_bytes( 16 ) );
		$_COOKIE[ self::COOKIE ] = $c;
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, $c, array( 'expires' => time() + 390 * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		}
	}

	/** Il dispositivo collegato da questo telefono, se c'è. */
	public static function mine(): string {
		$p = self::phone();
		foreach ( '' !== $p ? self::devices() : array() as $id => $d ) {
			if ( ( $d['phone'] ?? '' ) === $p && (int) $d['user'] === get_current_user_id() ) {
				return (string) $id;
			}
		}
		return '';
	}

	/** @param array<string,mixed> $s Iscrizione così come la dà il browser. */
	public static function subscribe( array $s, string $label ): string {
		$url = is_string( $s['endpoint'] ?? null ) ? $s['endpoint'] : '';
		$k   = (array) ( $s['keys'] ?? array() );
		$p   = wp_parse_url( $url );
		if ( strlen( $url ) > 1000 || 'https' !== ( $p['scheme'] ?? '' ) || isset( $p['port'] ) || isset( $p['user'] ) || ! preg_match( self::HOSTS, strtolower( $p['host'] ?? '' ) ) ) {
			throw new \InvalidArgumentException( 'Questo browser usa un servizio di notifiche che non conosco.' );
		}
		self::encrypt( 'x', (string) ( $k['p256dh'] ?? '' ), (string) ( $k['auth'] ?? '' ) );
		$all = self::devices();
		$id  = substr( hash( 'sha256', $url ), 0, 16 );
		$me  = self::phone();
		$label = mb_substr( sanitize_text_field( $label ), 0, 60 );
		foreach ( '' !== $me ? $all : array() as $k2 => $d ) {
			// Lo stesso telefono con un'iscrizione vecchia. Quelle salvate prima del segno si riconoscono da utente e modello.
			$old = (string) ( $d['phone'] ?? '' );
			if ( (string) $k2 !== $id && (int) $d['user'] === get_current_user_id() && ( $old === $me || ( '' === $old && $d['label'] === $label ) ) ) {
				unset( $all[ $k2 ] );
			}
		}
		if ( ! isset( $all[ $id ] ) && count( $all ) >= self::MAX ) {
			throw new \InvalidArgumentException( 'Ci sono già ' . self::MAX . ' dispositivi: togline uno.' );
		}
		$all[ $id ] = array( 'endpoint' => $url, 'p256dh' => (string) $k['p256dh'], 'auth' => (string) $k['auth'], 'user' => get_current_user_id(), 'label' => $label, 'phone' => $me, 'since' => $all[ $id ]['since'] ?? time(), 'seen' => $all[ $id ]['seen'] ?? 0, 'ack' => ! empty( $all[ $id ]['ack'] ) );
		update_option( self::OPTION, $all, false );
		return $id;
	}

	public static function remove( string $id ): void {
		$all = self::devices();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
	}

	/* ---------- Invio ---------- */

	/**
	 * Mette in coda: parte a fine richiesta, senza far aspettare l'ospite. Con lo stesso argomento vale l'ultima.
	 *
	 * @param array{title:string,body:string,url:string,tag:string,urgent?:bool} $n
	 */
	public static function queue( array $n ): void {
		$n['urgent'] = ! empty( $n['urgent'] ) || ! empty( self::$queue[ $n['tag'] ]['urgent'] );
		self::$queue[ $n['tag'] ] = $n;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 100 );
		}
	}

	public static function flush(): void {
		$q           = self::$queue;
		self::$queue = array();
		if ( $q && function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		foreach ( $q as $n ) {
			self::send( $n );
		}
	}

	/** Le ultime notifiche, le più nuove per prime: si rileggono nell'app anche se il telefono non le ha mostrate. @return array<int,array<string,mixed>> */
	public static function log(): array {
		$l = get_option( self::LOG, array() );
		return is_array( $l ) ? $l : array();
	}

	/** Il telefono dice "ricevuta": è l'unica prova che la notifica è arrivata davvero. */
	public static function ack( string $n, string $device ): bool {
		$all = self::devices();
		if ( ! isset( $all[ $device ] ) || ! preg_match( '/^[a-f0-9]{12}$/', $n ) ) {
			return false;
		}
		$all[ $device ] = array( 'seen' => time(), 'ack' => true, 'lost' => 0, 'warned' => 0 ) + $all[ $device ];
		update_option( self::OPTION, $all, false );
		$l = self::log();
		foreach ( $l as $i => $x ) {
			if ( $x['id'] === $n ) {
				$l[ $i ]['got'][ $device ] = time();
				update_option( self::LOG, $l, false );
				break;
			}
		}
		return true;
	}

	/**
	 * Quando una prova non arriva, il telefono racconta com'è messo: permesso, app sulla Home, iscrizione.
	 * Solo parole brevi e senza dati personali; serve a capire dove si ferma la notifica.
	 *
	 * @param array<string,mixed> $info
	 */
	public static function diag( string $device, array $info ): void {
		$all = self::devices();
		if ( ! isset( $all[ $device ] ) ) {
			return;
		}
		$out = array();
		foreach ( array( 'perm', 'home', 'sw', 'sub', 'via', 'ios', 'push', 'local', 'vista' ) as $k ) {
			if ( isset( $info[ $k ] ) && is_scalar( $info[ $k ] ) ) {
				$out[ $k ] = mb_substr( sanitize_text_field( (string) $info[ $k ] ), 0, 80 );
			}
		}
		$all[ $device ]['diag'] = array( 'at' => time() ) + $out;
		update_option( self::OPTION, $all, false );
	}

	/** Una riga leggibile su com'è andato l'ultimo invio a questo telefono. @param array<string,mixed> $d */
	public static function last_line( array $d ): string {
		if ( empty( $d['last']['at'] ) ) {
			return '';
		}
		$host = (string) wp_parse_url( (string) ( $d['endpoint'] ?? '' ), PHP_URL_HOST );
		$who  = str_contains( $host, 'apple' ) ? 'Apple' : ( str_contains( $host, 'google' ) ? 'Google' : ( str_contains( $host, 'mozilla' ) ? 'Mozilla' : 'il servizio di notifiche' ) );
		$code = (int) $d['last']['code'];
		return 'Ultima spedita: ' . wp_date( 'j M, H:i', (int) $d['last']['at'] ) . ' · ' . ( $code >= 200 && $code < 300 ? $who . ' l\'ha accettata (' . $code . ')' : ( $code ? $who . ' l\'ha rifiutata (' . $code . ')' : 'non è partita' ) );
	}

	/** I dati dell'ultima prova non arrivata, in una riga. @param array<string,mixed> $d */
	public static function diag_line( array $d ): string {
		if ( empty( $d['diag']['at'] ) ) {
			return '';
		}
		$x = $d['diag'];
		$l = array( 'perm' => 'permesso', 'home' => 'app sulla Home', 'sw' => 'servizio', 'sub' => 'iscrizione', 'via' => 'fatta dal', 'ios' => 'iOS', 'push' => 'notifica dal sito', 'local' => 'notifica dal telefono', 'vista' => 'vista' );
		$o = array();
		foreach ( $l as $k => $name ) {
			if ( isset( $x[ $k ] ) && '' !== $x[ $k ] ) {
				$o[] = $name . ' ' . $x[ $k ];
			}
		}
		return 'Prova del ' . wp_date( 'j M, H:i', (int) $x['at'] ) . ': ' . implode( ' · ', $o );
	}

	/** Questo telefono sa rispondere "ricevuta": da qui in poi un silenzio vuol dire che qualcosa non va. */
	public static function can_ack( string $device, bool $can = true ): void {
		$all = self::devices();
		if ( ! isset( $all[ $device ] ) || $can === ! empty( $all[ $device ]['ack'] ) ) {
			return;
		}
		// Un iPhone che mostra le notifiche da solo non risponde "ricevuta": il suo silenzio non è un guasto.
		$all[ $device ] = ( $can ? array( 'ack' => true ) : array( 'ack' => false, 'lost' => 0, 'warned' => 0 ) ) + $all[ $device ];
		update_option( self::OPTION, $all, false );
	}

	/** L'ha vista chi ha il telefono in mano: vale come ricevuta. */
	public static function confirm( string $device ): void {
		$all = self::devices();
		if ( isset( $all[ $device ] ) ) {
			$all[ $device ] = array( 'seen' => time(), 'ack' => false, 'lost' => 0, 'warned' => 0 ) + $all[ $device ];
			update_option( self::OPTION, $all, false );
		}
	}

	/** ok, quiet (spedite ma mai ricevute) o '' se non si sa. @param array<string,mixed> $d */
	public static function health( array $d ): string {
		if ( ! empty( $d['lost'] ) && (int) $d['lost'] < time() - 15 * MINUTE_IN_SECONDS ) {
			return 'quiet';
		}
		return empty( $d['seen'] ) ? '' : 'ok';
	}

	/**
	 * Un telefono di chi gestisce ha smesso di confermare le notifiche: lo si dice per email, una volta sola,
	 * perché sul telefono non c'è modo di accorgersene.
	 */
	public static function watch(): void {
		wp_cache_delete( self::OPTION, 'options' );
		$all = self::devices();
		$bad = array();
		foreach ( $all as $id => $d ) {
			if ( 'quiet' === self::health( $d ) && empty( $d['warned'] ) && user_can( (int) $d['user'], Installer::CAP_MANAGE ) ) {
				$bad[]                = (string) $d['label'];
				$all[ $id ]['warned'] = time();
			}
		}
		if ( ! $bad ) {
			return;
		}
		update_option( self::OPTION, $all, false );
		$lines = array(
			'Le ultime notifiche spedite a ' . implode( ', ', array_unique( $bad ) ) . ' non risultano arrivate: il sito le ha consegnate al servizio del telefono, ma il telefono non ha confermato.',
			'',
			'Apri l\'app sul telefono e tocca lo schermo: si ricollega da sola. Poi, in Impostazioni, premi "Manda una prova" per controllare.',
		);
		if ( \CVM\Modules::enabled( 'messages' ) && \CVM\Settings::get( 'messages.notify_email', true ) ) {
			$lines[] = '';
			$lines[] = 'Nel frattempo i messaggi degli ospiti continuano ad arrivarti per email.';
		}
		\CVM\Direct\Mailer::notice( 'Il telefono non conferma più le notifiche', $lines );
		Log::warning( 'app', 'Un telefono non conferma più le notifiche', array( 'dispositivo' => implode( ', ', array_unique( $bad ) ) ) );
	}

	/** Quello che non è partito per un guasto di rete si riprova per un'ora. */
	public static function retry(): void {
		$r = (array) get_option( self::RETRY, array() );
		if ( ! $r ) {
			return;
		}
		delete_option( self::RETRY );
		foreach ( $r as $x ) {
			if ( ( $x['at'] ?? 0 ) > time() - HOUR_IN_SECONDS ) {
				self::send( $x['n'], array( $x['id'] ), (int) $x['at'] );
			}
		}
	}

	/**
	 * @param array<string,mixed> $n
	 * @param string[]            $only
	 * @return array{ok:int,failed:int,error:string}
	 */
	public static function send( array $n, array $only = array(), int $at = 0 ): array {
		$out = array( 'ok' => 0, 'failed' => 0, 'error' => '' );
		$new = empty( $n['nid'] );
		$start = time();
		$n['nid'] = $n['nid'] ?? bin2hex( random_bytes( 6 ) );
		$lost   = array();
		$answer = array(); // Cosa ha risposto il servizio di notifiche, telefono per telefono.
		$title  = mb_substr( '' !== trim( (string) $n['title'] ) ? (string) $n['title'] : 'Casa Volterra', 0, 120 );
		$text   = mb_substr( (string) $n['body'], 0, 500 );
		// Forma "dichiarativa" (web_push 8030): iPhone da iOS 18.4 mostra la notifica da solo, senza dover svegliare
		// l'app, che è il punto in cui le notifiche si perdevano. Gli altri telefoni leggono i campi di sempre, qui sotto.
		$note   = array( 'title' => $title, 'body' => $text, 'navigate' => (string) $n['url'], 'lang' => 'it', 'tag' => (string) $n['tag'], 'silent' => false );
		$body   = array( 'web_push' => 8030, 'notification' => $note, 'n' => $n['nid'], 'title' => $title, 'body' => $text, 'url' => $n['url'], 'tag' => $n['tag'], 'urgent' => ! empty( $n['urgent'] ), 'count' => Module::count() );
		if ( 'clean' === ( $n['for'] ?? '' ) ) {
			unset( $body['count'] );
		} else {
			$body['notification']['app_badge'] = (string) $body['count'];
		}
		foreach ( self::devices() as $id => $d ) {
			if ( $only && ! in_array( $id, $only, true ) ) {
				continue;
			}
			$manage = user_can( (int) $d['user'], Installer::CAP_MANAGE );
			if ( ! $manage && ! user_can( (int) $d['user'], Installer::CAP_CLEAN ) ) {
				self::remove( $id ); // Chi non ha più accesso non deve ricevere altro.
				continue;
			}
			// Le notizie di chi gestisce non arrivano a chi pulisce, e viceversa. Le prove arrivano a tutti.
			if ( 'all' !== ( $n['for'] ?? 'manage' ) && $manage !== ( 'manage' === ( $n['for'] ?? 'manage' ) ) ) {
				continue;
			}
			$msg = (string) wp_json_encode( $body + array( 'd' => $id ), JSON_UNESCAPED_UNICODE );
			try {
				$r = wp_safe_remote_post(
					$d['endpoint'],
					array(
						'timeout'     => 8,
						'redirection' => 0,
						'headers'     => array(
							'Content-Type'     => 'application/octet-stream',
							'Content-Encoding' => 'aes128gcm',
							'TTL'              => (string) DAY_IN_SECONDS,
							'Urgency'          => 'high',
							'Topic'            => substr( hash( 'sha256', (string) $n['tag'] ), 0, 32 ),
							'Authorization'    => 'vapid t=' . self::jwt( $d['endpoint'] ) . ', k=' . self::public_key(),
						),
						'body'        => self::encrypt( $msg, $d['p256dh'], $d['auth'] ),
					)
				);
			} catch ( \Throwable $e ) {
				$r = new \WP_Error( 'cvm', $e->getMessage() );
			}
			$code          = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			$answer[ $id ] = array( 'at' => time(), 'code' => $code );
			if ( $code >= 200 && $code < 300 ) {
				++$out['ok'];
				$lost[] = $id;
				continue;
			}
			++$out['failed'];
			if ( in_array( $code, array( 404, 410 ), true ) ) {
				self::remove( $id ); // App tolta o permesso revocato dal telefono.
				$out['error'] = 'Questo telefono ha tolto il permesso.';
				continue;
			}
			$out['error'] = is_wp_error( $r ) ? $r->get_error_message() : "HTTP {$code} " . mb_substr( wp_strip_all_tags( wp_remote_retrieve_body( $r ) ), 0, 120 );
			Log::warning( 'app', 'Notifica non consegnata: ' . $out['error'], array( 'dispositivo' => $d['label'] ) );
			if ( 0 === $code || 429 === $code || $code >= 500 ) {
				$q   = (array) get_option( self::RETRY, array() );
				$q[] = array( 'id' => $id, 'n' => $n, 'at' => $at ?: time() );
				update_option( self::RETRY, array_slice( $q, -20 ), false );
			}
		}
		wp_cache_delete( self::OPTION, 'options' );
		$all = self::devices(); // Riletti dal database: nel frattempo il telefono può aver già risposto.
		$ch  = false;
		foreach ( $lost as $id ) {
			if ( ! empty( $all[ $id ]['ack'] ) && empty( $all[ $id ]['lost'] ) && (int) ( $all[ $id ]['seen'] ?? 0 ) < $start ) {
				$all[ $id ]['lost'] = $start;
				$ch                 = true;
			}
		}
		foreach ( $answer as $id => $a ) {
			if ( isset( $all[ $id ] ) ) {
				$all[ $id ]['last'] = $a;
				$ch                 = true;
			}
		}
		if ( $ch ) {
			update_option( self::OPTION, $all, false );
		}
		if ( $new && 'test' !== $n['tag'] && 'clean' !== ( $n['for'] ?? '' ) ) {
			$l = self::log();
			array_unshift( $l, array( 'id' => $n['nid'], 'at' => $start, 'title' => $body['title'], 'body' => $body['body'], 'to' => (string) ( explode( '#', $n['url'] )[1] ?? '' ), 'urgent' => $body['urgent'], 'sent' => $out['ok'], 'error' => $out['error'], 'got' => array_filter( array_map( static fn( $d ) => (int) ( $d['seen'] ?? 0 ), $all ), static fn( $x ) => $x >= $start ) ) );
			update_option( self::LOG, array_slice( $l, 0, self::KEEP ), false );
		}
		return $out;
	}
}
