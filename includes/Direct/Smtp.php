<?php
namespace CVM\Direct;

use CVM\Installer;
use CVM\Log;
use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Tutte le email del sito dalla casella del dominio, senza altri plugin. Si accende solo se l'accesso riesce. */
final class Smtp {

	private const OPTION = 'cvm_smtp';
	public const SECRET  = 'smtp_password';
	/** @var array{user:string,pass:string}|null */
	private static ?array $as = null;

	public static function init(): void {
		add_action( 'admin_post_cvm_smtp_save', array( self::class, 'save' ) );
		if ( ! self::on() ) {
			return;
		}
		// Altri plugin sostituiscono l'oggetto che spedisce: se ne crea uno pulito a ogni invio.
		add_filter(
			'wp_mail',
			static function ( $a ) {
				$GLOBALS['phpmailer'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
				return $a;
			},
			PHP_INT_MAX
		);
		add_action( 'phpmailer_init', array( self::class, 'setup' ), PHP_INT_MAX );
		add_action( 'wp_mail_failed', array( self::class, 'failed' ) );
		add_action( 'wp_mail_succeeded', static function (): void {
			if ( '' !== ( self::data()['error'] ?? '' ) ) {
				self::put( array( 'error' => '' ) );
			}
		} );
	}

	/** @return array{on:bool,user:string,host:string,port:int,error:string} */
	public static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'on' => false, 'user' => '', 'host' => 'smtps.aruba.it', 'port' => 465, 'error' => '' );
	}

	/** @param array<string,mixed> $x */
	private static function put( array $x ): void {
		update_option( self::OPTION, $x + self::data(), true );
	}

	public static function on(): bool {
		return ! empty( self::data()['on'] ) && Secrets::has( self::SECRET );
	}

	/** Quello che parte qui dentro parte da un'altra casella dello stesso server. @param array{user:string,pass:string} $c */
	public static function using( array $c, callable $do ): bool {
		self::$as = $c;
		try {
			return (bool) $do();
		} finally {
			self::$as = null;
		}
	}

	/** @param \PHPMailer\PHPMailer\PHPMailer $m */
	public static function setup( $m ): void {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$d = self::data();
		if ( self::$as ) {
			$d['user'] = self::$as['user'];
		}
		if ( is_email( (string) $m->From ) && strcasecmp( (string) $m->From, $d['user'] ) && ! $m->getReplyToAddresses() && ! preg_match( '/^wordpress@/i', (string) $m->From ) ) {
			$m->addReplyTo( $m->From, $m->FromName );
		}
		$m->isSMTP();
		$m->Host       = $d['host'];
		$m->Port       = (int) $d['port'];
		$m->SMTPAuth   = true;
		$m->SMTPSecure = 465 === (int) $d['port'] ? 'ssl' : 'tls';
		$m->Username   = $d['user'];
		$m->Password   = self::$as ? self::$as['pass'] : Secrets::get( self::SECRET );
		$m->Timeout    = 15;
		$n             = 'WordPress' === $m->FromName || '' === $m->FromName ? (string) Settings::get( 'property.name', 'Casa Volterra' ) : $m->FromName;
		$m->setFrom( $d['user'], $n, true );
		// phpcs:enable
	}

	/** @param \WP_Error $e */
	public static function failed( $e ): void {
		$was = self::data()['error'];
		self::put( array( 'error' => mb_substr( wp_strip_all_tags( $e->get_error_message() ), 0, 200 ) ) );
		if ( '' === $was ) {
			Log::error( 'direct', 'Un\'email del sito non è partita: ' . wp_strip_all_tags( $e->get_error_message() ) );
			do_action( 'cvm_notice', 'Un\'email del sito non è partita', array( 'Controlla la casella in Prenotazione diretta → Email.' ), 'alert' );
		}
	}

	public static function save(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_smtp' );
		$user = sanitize_email( wp_unslash( $_POST['user'] ?? '' ) );
		$host = strtolower( trim( sanitize_text_field( wp_unslash( $_POST['host'] ?? '' ) ) ) );
		$port = (int) ( $_POST['port'] ?? 465 );
		$pass = (string) wp_unslash( $_POST['pass'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$back = static function ( string $r ): void {
			set_transient( 'cvm_smtp_msg_' . get_current_user_id(), $r, 60 );
			wp_safe_redirect( admin_url( 'admin.php?page=cvm-direct&tab=email#casella' ) );
			exit;
		};
		if ( ! empty( $_POST['off'] ) ) {
			self::put( array( 'on' => false, 'error' => '' ) );
			$back( 'ok:Spento. Le email partono come prima.' );
		}
		if ( ! is_email( $user ) || ! preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $host ) || ! in_array( $port, array( 465, 587 ), true ) ) {
			$back( 'no:Controlla casella, server e porta.' );
		}
		if ( '' !== $pass ) {
			Secrets::set( self::SECRET, $pass );
		}
		if ( ! Secrets::has( self::SECRET ) ) {
			$back( 'no:Manca la password della casella.' );
		}
		self::put( array( 'user' => $user, 'host' => $host, 'port' => $port, 'error' => '' ) );
		$err = self::try_login();
		self::put( array( 'on' => '' === $err ) );
		$back( '' === $err ? 'ok:Accesso riuscito: da adesso le email partono da ' . $user . '. Mandati una prova qui sotto.' : 'no:Accesso non riuscito, non è cambiato nulla nelle email. ' . $err );
	}

	/** @return string errore, oppure vuoto. @param callable|null $adjust per i test */
	private static function try_login( ?callable $adjust = null ): string {
		require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
		require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
		require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		$m = new \PHPMailer\PHPMailer\PHPMailer( true );
		try {
			self::setup( $m );
			if ( $adjust ) {
				$adjust( $m );
			}
			$ok = $m->smtpConnect();
			$m->smtpClose();
			return $ok ? '' : 'Il server non risponde.';
		} catch ( \Throwable $e ) {
			$t = $e->getMessage();
			return preg_match( '/authenticate/i', $t ) ? 'La casella o la password non sono giuste.' : ( preg_match( '/connect/i', $t ) ? 'Il server di posta non è raggiungibile dal sito.' : wp_strip_all_tags( $t ) );
		}
	}

	public static function card(): void {
		$d = self::data();
		$k = 'cvm_smtp_msg_' . get_current_user_id();
		$r = (string) get_transient( $k );
		delete_transient( $k );
		echo '<section class="cvm-card cvm-section" id="casella"><h2>Casella che spedisce</h2>';
		if ( '' !== $r ) {
			echo '<div class="notice notice-' . ( str_starts_with( $r, 'ok:' ) ? 'success' : 'error' ) . ' inline"><p>' . esc_html( substr( $r, 3 ) ) . '</p></div>';
		}
		echo '<p>' . ( self::on() ? '<strong>✓ Tutte le email del sito partono da ' . esc_html( $d['user'] ) . '</strong>' : 'Le email del sito possono partire dalla tua casella, senza altri plugin. Scrivi la casella e la sua password: provo l\'accesso e, se riesce, la uso subito.' ) . '</p>';
		if ( self::on() && '' !== $d['error'] ) {
			echo '<p class="cvm-tpl-off"><strong>L\'ultima email non è partita:</strong> ' . esc_html( $d['error'] ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_smtp_save">';
		wp_nonce_field( 'cvm_smtp' );
		$user = '' !== $d['user'] ? $d['user'] : (string) Settings::get( 'property.email', '' );
		echo '<p><label><strong>Casella email</strong><br><input type="email" class="regular-text" name="user" required value="' . esc_attr( $user ) . '"></label></p>';
		echo '<p><label><strong>Password della casella</strong><br><input type="password" class="regular-text" name="pass" autocomplete="new-password" placeholder="' . esc_attr( Secrets::has( self::SECRET ) ? 'Salvata: scrivi solo per cambiarla' : '' ) . '"></label></p>';
		echo '<details><summary>Server</summary><p><label>Indirizzo<br><input type="text" class="regular-text" name="host" value="' . esc_attr( $d['host'] ) . '"></label></p><p><label>Porta<br><select name="port"><option' . selected( 465, (int) $d['port'], false ) . '>465</option><option' . selected( 587, (int) $d['port'], false ) . '>587</option></select></label></p></details>';
		echo '<p><button class="button button-primary">Prova l\'accesso e salva</button>' . ( self::on() ? ' <button class="button" name="off" value="1" formnovalidate>Spegni</button>' : '' ) . '</p></form></section>';
	}
}
