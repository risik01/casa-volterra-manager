<?php
namespace CVM\Checkin;

use CVM\Direct\Stripe;
use CVM\Guide\Page as GuidePage;
use CVM\Guide\Service as Guide;
use CVM\Guide\Store as GuideStore;
use CVM\Guide\Texts as GuideTexts;
use CVM\Log;
use CVM\Modules;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Pagina personale di check-in: /?cvm_checkin=TOKEN. Dopo l'invio non mostra più i dati delle persone. */
final class Page {

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cvm_checkin'] ) || ! is_string( $_GET['cvm_checkin'] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET['cvm_checkin'] ) );
		$asked = isset( $_GET['l'] ) && is_string( $_GET['l'] ) ? sanitize_key( wp_unslash( $_GET['l'] ) ) : '';
		$paid  = isset( $_GET['pagato'] ) && is_string( $_GET['pagato'] ) ? sanitize_text_field( wp_unslash( $_GET['pagato'] ) ) : '';
		// phpcs:enable
		$b = Guide::find( $token );
		$b = $b && 'confirmed' === $b['status'] && $b['departure'] >= Util::today() ? $b : null;
		if ( $b && ! get_transient( 'cvm_doc_poll_' . (int) $b['id'] ) ) {
			set_transient( 'cvm_doc_poll_' . (int) $b['id'], 1, 4 );
			try {
				Documents::refresh( Store::get( (int) $b['id'] ) );
			} catch ( \Throwable $e ) {
				Log::warning( 'checkin', 'Verifica del documento non letta: ' . $e->getMessage() );
			}
		}
		GuidePage::headers( (bool) $b );
		if ( $b && '' !== $paid ) {
			$row = Store::get( (int) $b['id'] );
			if ( $paid === (string) $row['stripe_session'] ) {
				try {
					Service::on_stripe( $paid, null );
				} catch ( \Throwable $e ) {
					Log::warning( 'checkin', 'Pagamento non ancora verificato: ' . $e->getMessage() );
				}
			}
		}
		echo self::html( $b, $token, $asked, sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ) ), '' !== $paid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @param array<string,mixed> $s */
	private static function document( array $s, callable $t, callable $step, string $attr, string $lang ): string {
		if ( 'off' === Documents::mode() ) {
			return '';
		}
		$i = Documents::info( $s['row'] );
		if ( 'done' === $i['status'] ) {
			return $step( 3, 'step3', true, '<p>' . $t( 'doc_done' ) . '</p>' );
		}
		if ( 'stripe' === $i['mode'] ) {
			$wait = 'processing' === $i['error'];
			return $step( 3, 'step3', false, $wait ? '<p data-reload="20">' . $t( 'doc_wait' ) . '</p>' : ( '' !== $i['error'] ? '<p class="err">' . $t( 'doc_fail' ) . '</p>' : '' ) . '<p>' . $t( 'doc_intro' ) . ' ' . $t( 'doc_stripe' ) . '</p><button type="button" class="act main" id="cvm-identity" ' . $attr . ' data-wait="' . $t( 'wait' ) . '" data-error="' . $t( 'e_generic' ) . '">' . $t( 'doc_start' ) . '</button><p class="err" role="alert"></p>' );
		}
		$sides = Documents::sides( $s['row'] );
		$body  = ( 'redo' === $i['status'] ? '<p class="err">' . $t( 'doc_redo' ) . '</p>' : '' ) . '<p>' . $t( 'doc_intro' ) . '</p><p>' . $t( 'doc_tips' ) . '</p><form id="cvm-docs" ' . $attr . ' data-t="' . esc_attr( (string) wp_json_encode( Texts::all( $lang ) ) ) . '">';
		foreach ( $sides as $x ) {
			$body .= '<div class="shot" data-side="' . $x . '"><strong>' . $t( 1 === count( $sides ) ? 'photo_page' : $x ) . '</strong><img alt="" hidden><label class="act"><span>📷 ' . $t( 'take' ) . '</span><input type="file" accept="image/*" capture="environment" class="sr"></label><p class="err" role="alert"></p></div>';
		}
		return $step( 3, 'step3', false, $body . '<button type="submit" class="act main" disabled>' . $t( 'doc_send' ) . '</button><p class="err" role="alert"></p><p class="small">' . $t( 'doc_privacy' ) . '</p></form>' );
	}

	private static function money( float $v ): string {
		return '€ ' . number_format( $v, 2, ',', '.' );
	}

	/** @param array<string,mixed>|null $b */
	public static function html( ?array $b, string $token, string $asked = '', string $browser = '', bool $returned = false ): string {
		$gs   = GuideStore::get()['settings'];
		$lang = Guide::lang( $b ?? array(), $asked, $browser );
		$t    = static fn( string $k, array $v = array() ): string => esc_html( strtr( Texts::get( $k, $lang ), $v ) );
		$h    = GuidePage::head( Texts::get( 'title', $lang ), $lang, 'cvm_checkin', $token );
		$wa   = GuidePage::whatsapp( $lang );
		if ( ! $b ) {
			return $h . '<section class="card note"><h1>' . esc_html( GuideTexts::get( 'missing', $lang ) ) . '</h1><p>' . esc_html( GuideTexts::get( 'missing2', $lang ) ) . '</p>' . $wa . '</section></main></body></html>';
		}
		$s    = Service::state( $b );
		$step = static fn( int $n, string $k, bool $ok, string $body ): string => '<section class="card step' . ( $ok ? ' is-done' : '' ) . '"><h2><span class="num">' . ( $ok ? '✓' : $n ) . '</span>' . $t( $k ) . '</h2>' . $body . '</section>';
		$h   .= '<h1>' . $t( 'title' ) . '</h1><p class="lead">' . esc_html( GuidePage::date( (string) $b['arrival'], $lang ) . ' → ' . GuidePage::date( (string) $b['departure'], $lang ) ) . '</p>';

		if ( ! $s['submitted'] ) {
			$ex = array();
			foreach ( Tax::exemptions() as $k => $l ) {
				$ex[ $k ] = '' !== $l['it'] ? $l[ 'it' === $lang ? 'it' : 'en' ] : Texts::get( 'ex_' . $k, $lang );
			}
			$cfg = array(
				'rest'      => esc_url_raw( rest_url( 'cvm/v1/checkin/' ) ),
				'token'     => $token,
				'lang'      => $lang,
				't'         => Texts::all( $lang ),
				'countries' => explode( ' ', Service::COUNTRIES ),
				'docs'      => Service::DOCS,
				'exempt'    => Settings::get( 'checkin.tax_enabled', true ) && ! Settings::get( 'checkin.tax_by_' . $b['channel'], false ) ? $ex : array(),
				'count'     => max( 1, min( (int) Settings::get( 'property.max_guests', 4 ) + 2, (int) $b['adults'] + (int) $b['children'] ) ),
				'max'       => (int) Settings::get( 'property.max_guests', 4 ) + 2,
				'country'   => (string) $b['country'],
				'privacy'   => esc_url_raw( (string) Settings::get( 'direct.privacy_url', '' ) ),
				'today'     => Util::today(),
				'offers'    => \CVM\Guests\Module::ask( $b ) ? array( 'agree' => \CVM\Guests\Page::t( 'agree', $lang ), 'intro' => \CVM\Guests\Page::t( 'intro', $lang ), 'email' => \CVM\Guests\Page::t( 'email', $lang ), 'value' => \CVM\Guests\Store::real_email( (string) $b['email'] ) ) : null,
			);
			$h  .= '<p>' . $t( 'intro' ) . '</p><form id="cvm-checkin" class="card step" novalidate data-config="' . esc_attr( (string) wp_json_encode( $cfg ) ) . '"><noscript>JavaScript</noscript></form><script src="' . esc_url( CVM_URL . 'assets/front/checkin.js?ver=' . CVM_VERSION ) . '"></script>';
			return $h . $wa . '</main></body></html>';
		}

		$sum = (array) json_decode( (string) $s['row']['summary'], true );
		$h  .= $step( 1, 'step1', true, '<p>' . $t( 'done1', array( '{n}' => (string) ( $sum['guests'] ?? 0 ) ) ) . ' ' . $t( 'fix' ) . '</p>' );
		if ( Settings::get( 'checkin.tax_enabled', true ) ) {
			$g   = Store::guests( $s['row'] );
			$tax = $g ? Tax::compute( $b, $g ) : $sum;
			if ( ! empty( $tax['portal'] ) ) {
				$body = '<p>' . $t( 'tax_portal' ) . '</p>';
			} elseif ( $s['left'] < 0.01 ) {
				$body = '<p>' . ( $s['paid'] > 0 ? $t( 'tax_paid', array( '{a}' => self::money( $s['paid'] ) ) ) : $t( 'tax_zero' ) ) . '</p>';
			} else {
				$body = '<p>' . $t( 'tax_line', array( '{p}' => (string) ( $tax['paying'] ?? 0 ), '{n}' => (string) ( $tax['nights'] ?? 0 ), '{r}' => self::money( Tax::rate( (string) $b['arrival'] ) ) ) ) . '</p>';
				if ( $returned && '' !== (string) $s['row']['stripe_session'] ) {
					$body .= '<p>' . $t( 'tax_check' ) . '</p>';
				}
				$body .= Stripe::is_configured()
					? '<button type="button" class="act main" id="cvm-pay" data-rest="' . esc_url( rest_url( 'cvm/v1/checkin/pay' ) ) . '" data-token="' . esc_attr( $token ) . '" data-lang="' . esc_attr( $lang ) . '" data-wait="' . $t( 'wait' ) . '" data-error="' . $t( 'e_pay' ) . '">' . $t( 'tax_pay', array( '{a}' => self::money( $s['left'] ) ) ) . '</button><p class="err" role="alert"></p>'
					: '<p>' . $t( 'tax_manual', array( '{a}' => self::money( $s['left'] ) ) ) . '</p>';
			}
			$h .= $step( 2, 'step2', $s['left'] < 0.01, $body );
		}
		$attr = 'data-base="' . esc_url( rest_url( 'cvm/v1/checkin/' ) ) . '" data-token="' . esc_attr( $token ) . '" data-lang="' . esc_attr( $lang ) . '"';
		$h   .= self::document( $s, $t, $step, $attr, $lang );
		$n    = 4;
		if ( '' !== Contract::need( $b )['mode'] ) {
			$done = Contract::signed( $s['row'] );
			$h   .= $step( $n++, 'step_ct', $done && ( 'sign' === $done['kind'] || 'sign' !== Contract::need( $b )['mode'] ), Contract::card( $b, $s['row'], $t, $attr, $lang ) );
		}
		if ( Settings::get( 'checkin.require_id', true ) ) {
			$h .= $step( $n, 'step4', $s['identified'], '<p' . ( $s['review'] && ! $s['identified'] ? ' data-reload="30"' : '' ) . '>' . $t( $s['identified'] ? 'review_ok' : ( $s['review'] ? 'review_wait' : 'after' ) ) . '</p>' );
		}
		if ( Modules::enabled( 'guide' ) && array_filter( GuideStore::get()['sections'], static fn( $x ) => ! empty( $x['active'] ) ) && Guide::unlocked( $b ) ) {
			$h .= '<div class="acts"><a class="act main" href="' . esc_url( add_query_arg( 'l', $lang, Guide::url( $b ) ) ) . '">📖 ' . $t( 'guide' ) . '</a></div>';
		}
		$h .= $wa . '<script src="' . esc_url( CVM_URL . 'assets/front/checkin.js?ver=' . CVM_VERSION ) . '"></script>';
		return $h . '</main></body></html>';
	}
}
