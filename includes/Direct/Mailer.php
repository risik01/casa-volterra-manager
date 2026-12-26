<?php
namespace CVM\Direct;

use CVM\Log;
use CVM\Repo\Payments;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Email agli ospiti (nella loro lingua, testi modificabili) e avvisi a te.
 */
final class Mailer {

	public const TEMPLATES = array( 'confirm', 'balance_paid', 'balance_failed', 'cancel' );

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $extra amount, refund.
	 */
	public static function guest( string $template, array $b, array $extra = array() ): bool {
		if ( ! in_array( $template, self::TEMPLATES, true ) || ! is_email( (string) ( $b['email'] ?? '' ) ) ) {
			return false;
		}
		[ $subject, $html, $text ] = self::render( $template, $b, $extra );
		$ok = self::send( (string) $b['email'], $subject, $html, $text );
		Log::info( 'direct', $ok ? 'Email inviata all\'ospite' : 'Email all\'ospite NON inviata', array( 'template' => $template, 'booking_id' => (int) ( $b['id'] ?? 0 ) ) );
		return $ok;
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $extra
	 * @return array{0:string,1:string,2:string} Oggetto, HTML, testo semplice.
	 */
	public static function render( string $template, array $b, array $extra = array() ): array {
		$lang     = Texts::lang( (string) ( $b['lang'] ?? '' ) );
		$t        = Texts::all( $lang );
		$property = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$dates    = Texts::date( (string) $b['arrival'], $lang ) . ' – ' . Texts::date( (string) $b['departure'], $lang );
		$vars     = array(
			'name'     => trim( (string) $b['first_name'] ),
			'property' => $property,
			'dates'    => $dates,
			'amount'   => Texts::money( (float) ( $extra['amount'] ?? 0 ), $lang, (string) $b['currency'] ),
			'ref'      => (string) $b['channel_ref'],
		);
		$subject  = Texts::format( $t[ "email_{$template}_subject" ], $vars );
		$intro    = Texts::format( $t[ "email_{$template}_intro" ], $vars );
		if ( 'cancel' === $template && (float) ( $extra['refund'] ?? 0 ) > 0 ) {
			$intro .= "\n" . Texts::format( $t['email_refund_line'], array( 'amount' => Texts::money( (float) $extra['refund'], $lang, (string) $b['currency'] ) ) );
		}
		$summary = 'cancel' !== $template ? self::summary_rows( $b, $lang ) : array();
		$button  = array(
			'label' => $t['email_manage_button'],
			'url'   => Frontend::manage_url( (string) $b['public_token'] ),
		);
		$signature = Texts::format( $t['email_signature'], $vars );
		$color     = (string) Settings::get( 'direct.color_primary', '#8B4A2B' );

		$rows = '';
		foreach ( $summary as [ $label, $value ] ) {
			$rows .= '<tr><td style="padding:6px 0;color:#6b6b6b">' . esc_html( $label ) . '</td><td style="padding:6px 0;text-align:right;font-weight:600">' . esc_html( $value ) . '</td></tr>';
		}
		$contact = array_filter( array( (string) Settings::get( 'property.email', '' ), (string) Settings::get( 'property.phone', '' ) ) );
		$address = (string) Settings::get( 'property.address', '' );

		$html  = '<!doctype html><html><body style="margin:0;background:#f4f1ec;font-family:Georgia,\'Times New Roman\',serif;color:#222">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1ec;padding:24px 12px"><tr><td align="center">';
		$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:12px;overflow:hidden">';
		$html .= '<tr><td style="background:' . esc_attr( $color ) . ';color:#fff;padding:20px 28px;font-size:20px;letter-spacing:.5px">' . esc_html( $property ) . '</td></tr>';
		$html .= '<tr><td style="padding:28px;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55">';
		$html .= '<p style="margin:0 0 16px">' . nl2br( esc_html( $intro ) ) . '</p>';
		if ( $rows ) {
			$html .= '<table role="presentation" width="100%" style="border-top:1px solid #eee;border-bottom:1px solid #eee;margin:8px 0 20px;font-size:14px">' . $rows . '</table>';
		}
		$html .= '<p style="margin:0 0 24px"><a href="' . esc_url( $button['url'] ) . '" style="display:inline-block;background:' . esc_attr( $color ) . ';color:#fff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:600">' . esc_html( $button['label'] ) . '</a></p>';
		$html .= '<p style="margin:0">' . nl2br( esc_html( $signature ) ) . '</p>';
		$html .= '</td></tr><tr><td style="padding:16px 28px;background:#faf8f5;color:#8a8a8a;font-size:12px;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif">' . esc_html( implode( ' · ', array_filter( array( $property, $address ) ) ) );
		if ( $contact ) {
			$html .= '<br>' . esc_html( implode( ' · ', $contact ) );
		}
		$html .= '</td></tr></table></td></tr></table></body></html>';

		$text = $intro . "\n\n";
		foreach ( $summary as [ $label, $value ] ) {
			$text .= $label . ': ' . $value . "\n";
		}
		$text .= "\n" . $button['label'] . ': ' . $button['url'] . "\n\n" . $signature . "\n";
		return array( $subject, $html, $text );
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function summary_rows( array $b, string $lang ): array {
		$t       = Texts::all( $lang );
		$guests  = (int) $b['adults'] + (int) $b['children'];
		$rows    = array(
			array( $t['manage_ref'], (string) $b['channel_ref'] ),
			array( $t['arrival'], Texts::date( (string) $b['arrival'], $lang, true ) . ' · ' . Settings::get( 'property.checkin_time', '15:00' ) ),
			array( $t['departure'], Texts::date( (string) $b['departure'], $lang, true ) . ' · ' . Settings::get( 'property.checkout_time', '10:00' ) ),
			array( $t['manage_guests'], (string) $guests ),
			array( $t['total'], Texts::money( (float) $b['total'], $lang, (string) $b['currency'] ) ),
		);
		$paid = Payments::net_paid( array_filter( Payments::for_booking( (int) $b['id'] ), static fn( $p ) => 'security' !== $p['kind'] ) );
		if ( $paid > 0 ) {
			$rows[] = array( $t['manage_paid'], Texts::money( $paid, $lang, (string) $b['currency'] ) );
		}
		$bal = Payments::latest( (int) $b['id'], 'balance' );
		if ( $bal && in_array( $bal['status'], array( 'scheduled', 'failed' ), true ) ) {
			$rows[] = array( Texts::format( $t['pay_later'], array( 'date' => Texts::date( (string) $bal['due_date'], $lang ) ) ), Texts::money( (float) $bal['amount'], $lang, (string) $b['currency'] ) );
		}
		return $rows;
	}

	/**
	 * Avviso a te, in italiano.
	 *
	 * @param string[]                 $lines
	 * @param array<string,mixed>|null $b
	 */
	public static function admin( string $subject, array $lines, ?array $b = null ): bool {
		if ( ! Settings::get( 'direct.email_admin_enabled', true ) ) {
			return false;
		}
		$to = (string) Settings::get( 'direct.email_admin', '' );
		$to = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		if ( $b ) {
			$lines[] = 'Scheda: ' . admin_url( 'admin.php?page=cvm-bookings&booking=' . (int) $b['id'] );
		}
		$text = implode( "\n", $lines ) . "\n\n— Casa Volterra Manager";
		$html = '<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5">' . nl2br( make_clickable( esc_html( $text ) ) ) . '</div>';
		return self::send( $to, '[' . Settings::get( 'property.name', 'Casa Volterra' ) . '] ' . $subject, $html, $text );
	}

	/**
	 * Avviso a te che non dipende dalle opzioni della prenotazione diretta.
	 *
	 * @param string[] $lines
	 */
	public static function notice( string $subject, array $lines, string $kind = 'alert' ): bool {
		do_action( 'cvm_notice', $subject, $lines, $kind );
		$to   = (string) Settings::get( 'direct.email_admin', '' );
		$to   = is_email( $to ) ? $to : (string) get_option( 'admin_email' );
		$text = implode( "\n", $lines ) . "\n\n— Casa Volterra Manager";
		return self::plain( $to, '[' . Settings::get( 'property.name', 'Casa Volterra' ) . '] ' . $subject, $text );
	}

	/** Email semplice, solo testo. */
	public static function plain( string $to, string $subject, string $text ): bool {
		$html = '<div style="font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:15px;line-height:1.55">' . nl2br( make_clickable( esc_html( $text ) ) ) . '</div>';
		return self::send( $to, $subject, $html, $text );
	}

	/** Email a un ospite: nome della casa in testa, i link da soli su una riga diventano pulsanti. */
	public static function letter( string $to, string $subject, string $text, array $foot = array(), array $headers = array() ): bool {
		$name  = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$color = preg_match( '/^#[0-9a-fA-F]{6}$/', (string) ( \CVM\Guide\Store::get()['settings']['color'] ?? '' ) ) ? \CVM\Guide\Store::get()['settings']['color'] : '#1061FE';
		$html  = '';
		foreach ( preg_split( '/\n{2,}/', trim( str_replace( "\r", '', $text ) ) ) as $p ) {
			$lines = array();
			foreach ( explode( "\n", $p ) as $l ) {
				$l       = trim( $l );
				$lines[] = preg_match( '#^https?://\S+$#', $l )
					? '<a href="' . esc_url( $l ) . '" style="display:inline-block;margin:8px 0;padding:12px 26px;border-radius:100px;background:' . $color . ';color:#ffffff;font-weight:600;text-decoration:none">' . esc_html( self::button( $l ) ) . '</a>'
					: make_clickable( esc_html( $l ) );
			}
			$html .= '<p style="margin:0 0 16px">' . implode( '<br>', $lines ) . '</p>';
		}
		$html = '<div style="padding:24px 12px;background:#f2f5fa"><div style="max-width:560px;margin:0 auto;border-radius:20px;background:#ffffff;overflow:hidden;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;font-size:16px;line-height:1.6;color:#21272a"><div style="padding:20px 28px;border-bottom:1px solid #dde1e6;font-size:18px;font-weight:600">' . esc_html( $name ) . '</div><div style="padding:24px 28px 10px">' . $html . '</div>' . ( $foot ? '<div style="padding:14px 28px 20px;border-top:1px solid #dde1e6;font-size:13px;color:#5b646c">' . nl2br( esc_html( $foot['text'] ) ) . '<a href="' . esc_url( $foot['link'] ) . '" style="color:#5b646c">' . esc_html( $foot['label'] ) . '</a></div>' : '' ) . '</div></div>';
		return self::send( $to, $subject, $html, $text . ( $foot ? "\n\n" . $foot['text'] . $foot['link'] : '' ), $headers );
	}

	/** Scritta del pulsante: uguale in tutte le lingue. */
	private static function button( string $url ): string {
		return str_contains( $url, 'cvm_checkin=' ) ? 'Check-in online' : ( str_contains( $url, 'cvm_offers=si' ) ? 'OK ✓' : ( str_contains( $url, 'cvm_guide=' ) ? (string) Settings::get( 'property.name', 'Casa Volterra' ) . ' →' : (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	private static function send( string $to, string $subject, string $html, string $text, array $extra = array() ): bool {
		$from_name  = (string) Settings::get( 'direct.email_from_name', '' );
		$from_name  = '' !== $from_name ? $from_name : (string) Settings::get( 'property.name', 'Casa Volterra' );
		$from_email = (string) Settings::get( 'direct.email_from', '' );
		$headers    = array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), $extra );
		if ( is_email( $from_email ) ) {
			$headers[] = 'From: ' . str_replace( array( "\r", "\n", '"' ), '', $from_name ) . ' <' . $from_email . '>';
		}
		$reply = (string) Settings::get( 'property.email', '' );
		if ( is_email( $reply ) ) {
			$headers[] = 'Reply-To: ' . $reply;
		}
		$alt = static function ( $phpmailer ) use ( $text ) {
			$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		};
		add_action( 'phpmailer_init', $alt );
		$ok = wp_mail( $to, $subject, $html, $headers );
		remove_action( 'phpmailer_init', $alt );
		return (bool) $ok;
	}

	/**
	 * Email di prova all'amministratore con dati finti.
	 */
	public static function test( string $template, string $lang, string $to ): bool {
		$fake = array(
			'id'           => 0,
			'first_name'   => 'Anna',
			'last_name'    => 'Rossi',
			'email'        => $to,
			'lang'         => $lang,
			'arrival'      => Util::add_days( Util::today(), 40 ),
			'departure'    => Util::add_days( Util::today(), 44 ),
			'adults'       => 2,
			'children'     => 1,
			'total'        => 640.0,
			'currency'     => (string) Settings::get( 'property.currency', 'EUR' ),
			'channel_ref'  => 'CV-' . wp_date( 'Y' ) . '-0000',
			'public_token' => str_repeat( 'x', 40 ),
		);
		[ $subject, $html, $text ] = self::render( $template, $fake, array( 'amount' => 448.0, 'refund' => 192.0 ) );
		return self::send( $to, '[Prova] ' . $subject, $html, $text );
	}
}
