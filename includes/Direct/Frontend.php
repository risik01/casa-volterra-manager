<?php
namespace CVM\Direct;

use CVM\Repo\Bookings;
use CVM\Repo\Payments;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Tutto quello che vede l'ospite sul sito: shortcode, blocco Gutenberg, pagina
 * incorporabile in iframe, pagina "La tua prenotazione".
 */
final class Frontend {

	public const WIDGETS = array( 'booking', 'calendar', 'search' );

	private static bool $styles_printed = false;

	public static function register(): void {
		wp_register_style( 'cvm-booking', CVM_URL . 'assets/front/booking.css', array(), CVM_VERSION );
		wp_register_script( 'cvm-booking', CVM_URL . 'assets/front/booking.js', array(), CVM_VERSION, true );

		add_shortcode( 'cvm_booking', static fn( $atts ) => self::widget( 'booking', (array) $atts ) );
		add_shortcode( 'cvm_calendar', static fn( $atts ) => self::widget( 'calendar', (array) $atts ) );
		add_shortcode( 'cvm_search', static fn( $atts ) => self::widget( 'search', (array) $atts ) );
		add_shortcode( 'cvm_booking_manage', array( self::class, 'manage_shortcode' ) );

		if ( function_exists( 'register_block_type' ) ) {
			wp_register_script( 'cvm-block', CVM_URL . 'assets/front/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components' ), CVM_VERSION, true );
			register_block_type(
				'cvm/booking',
				array(
					'api_version'     => 2,
					'editor_script'   => 'cvm-block',
					'render_callback' => array( self::class, 'render_block' ),
					'supports'        => array(
						'html'  => false,
						'align' => array( 'wide', 'full' ),
					),
					'attributes'      => array(
						'align'  => array(
							'type'    => 'string',
							'default' => '',
						),
						'widget' => array(
							'type'    => 'string',
							'default' => 'booking',
						),
						'lang'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'months' => array(
							'type'    => 'number',
							'default' => 0,
						),
						'layout' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				)
			);
		}
	}

	/**
	 * Il blocco porta con sé allineamento (largo, pieno) e classi aggiunte nell'editor.
	 *
	 * @param array<string,mixed> $attrs
	 */
	public static function render_block( $attrs ): string {
		$attrs = (array) $attrs;
		$html  = self::widget( (string) ( $attrs['widget'] ?? 'booking' ), $attrs );
		$wrap  = function_exists( 'get_block_wrapper_attributes' ) ? get_block_wrapper_attributes( array( 'class' => 'cvm-block' ) ) : 'class="cvm-block"';
		return '<div ' . $wrap . '>' . $html . '</div>';
	}

	/* ---------- Indirizzi ---------- */

	public static function manage_url( string $token ): string {
		$page = (int) Settings::get( 'direct.manage_page', 0 );
		$base = $page && get_post_status( $page ) === 'publish' ? (string) get_permalink( $page ) : home_url( '/?cvm_embed=manage' );
		return add_query_arg( 'cvm_t', rawurlencode( $token ), $base );
	}

	public static function booking_page_url(): string {
		$page = (int) Settings::get( 'direct.booking_page', 0 );
		return $page && get_post_status( $page ) === 'publish' ? (string) get_permalink( $page ) : home_url( '/?cvm_embed=booking' );
	}

	public static function embed_url( string $type, array $args = array() ): string {
		return add_query_arg( array( 'cvm_embed' => $type ) + array_filter( $args, static fn( $v ) => '' !== $v && null !== $v && 0 !== $v ), home_url( '/' ) );
	}

	/**
	 * Domini ammessi: questo sito e quelli scritti in "Siti che possono incorporare".
	 *
	 * @return string[]
	 */
	public static function allowed_hosts(): array {
		$hosts = array( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		foreach ( preg_split( '/\s+/', (string) Settings::get( 'direct.embed_domains', '' ) ) ?: array() as $h ) {
			if ( '' !== $h ) {
				$hosts[] = strtolower( preg_replace( '/:\d+$/', '', $h ) );
			}
		}
		return array_values( array_unique( array_filter( $hosts ) ) );
	}

	public static function host_allowed( string $host ): bool {
		$host = strtolower( $host );
		foreach ( self::allowed_hosts() as $allowed ) {
			if ( $host === $allowed || ( str_starts_with( $allowed, '*.' ) && str_ends_with( $host, substr( $allowed, 1 ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indirizzo a cui tornare se l'ospite annulla il pagamento: solo siti ammessi.
	 */
	public static function safe_return_url( string $url ): string {
		$url  = remove_query_arg( array( 'cvm_back', 'cvm_session', 'cvm_t' ), esc_url_raw( $url ) );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		if ( '' !== $host && in_array( $scheme, array( 'https', 'http' ), true ) && self::host_allowed( $host ) ) {
			return $url;
		}
		return self::booking_page_url();
	}

	/* ---------- Widget ---------- */

	/**
	 * @param array<string,mixed> $atts
	 */
	public static function widget( string $type, array $atts ): string {
		if ( ! in_array( $type, self::WIDGETS, true ) ) {
			$type = 'booking';
		}
		$lang   = Texts::lang( (string) ( $atts['lang'] ?? '' ) );
		$config = self::config( $type, $lang, $atts );
		wp_enqueue_style( 'cvm-booking' );
		wp_enqueue_script( 'cvm-booking' );
		if ( ! self::$styles_printed ) {
			wp_add_inline_style( 'cvm-booking', self::inline_css() );
			self::$styles_printed = true;
		}
		return self::container( $type, $lang, $config );
	}

	/**
	 * @param array<string,mixed> $config
	 */
	public static function container( string $type, string $lang, array $config ): string {
		$layout = (string) $config['layout'];
		$theme  = (string) Settings::get( 'direct.theme', 'light' );
		return sprintf(
			'<div class="cvm-bw cvm-bw-%1$s cvm-bw-layout-%2$s cvm-bw-theme-%3$s" data-cvm-widget="%1$s" data-config="%4$s" lang="%5$s"><div class="cvm-bw-loading">%6$s</div><noscript><p>%7$s</p></noscript></div>',
			esc_attr( $type ),
			esc_attr( $layout ),
			esc_attr( $theme ),
			esc_attr( (string) wp_json_encode( $config ) ),
			esc_attr( $lang ),
			esc_html( Texts::get( 'loading', $lang ) ),
			esc_html( 'it' === $lang ? 'Per prenotare serve JavaScript.' : 'JavaScript is required to book.' )
		);
	}

	/**
	 * @param array<string,mixed> $atts
	 * @return array<string,mixed>
	 */
	public static function config( string $type, string $lang, array $atts ): array {
		$months = (int) ( $atts['months'] ?? 0 );
		$months = $months > 0 ? min( 3, $months ) : (int) Settings::get( 'direct.months', 2 );
		$layout = (string) ( $atts['layout'] ?? '' );
		$layout = in_array( $layout, array( 'horizontal', 'vertical', 'compact' ), true ) ? $layout : (string) Settings::get( 'direct.layout', 'horizontal' );
		if ( 'compact' === $layout ) {
			$months = 1;
		}
		$extras = array();
		foreach ( Quote::extras() as $x ) {
			$extras[] = array(
				'id'     => $x['id'],
				'name'   => ( 'en' === $lang && '' !== $x['name_en'] ) ? $x['name_en'] : $x['name'],
				'names'  => array(
					'it' => $x['name'],
					'en' => '' !== $x['name_en'] ? $x['name_en'] : $x['name'],
				),
				'price'  => (float) $x['price'],
				'unit'   => $x['unit'],
				'max'    => (int) $x['max'],
			);
		}
		$browser = Texts::browser_mode( (string) ( $atts['lang'] ?? '' ) );
		$has_promos = (bool) array_filter( (array) Settings::get( 'direct.promos', array() ), static fn( $p ) => ! empty( $p['active'] ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$initial = array(
			'arrival'   => isset( $_GET['cvm_from'] ) ? Util::to_date( sanitize_text_field( wp_unslash( $_GET['cvm_from'] ) ) ) : '',
			'departure' => isset( $_GET['cvm_to'] ) ? Util::to_date( sanitize_text_field( wp_unslash( $_GET['cvm_to'] ) ) ) : '',
			'adults'    => isset( $_GET['cvm_adults'] ) ? max( 1, (int) $_GET['cvm_adults'] ) : 0,
			'children'  => isset( $_GET['cvm_children'] ) ? max( 0, (int) $_GET['cvm_children'] ) : 0,
			'back'      => isset( $_GET['cvm_back'] ) ? sanitize_text_field( wp_unslash( $_GET['cvm_back'] ) ) : '',
		);
		// phpcs:enable
		$fields = array();
		foreach ( array( 'phone', 'country', 'arrival_time', 'notes', 'invoice' ) as $f ) {
			$fields[ $f ] = (string) Settings::get( "direct.ask_{$f}", 'optional' );
		}
		return array(
			'type'          => $type,
			'lang'          => $lang,
			'rest'          => esc_url_raw( rest_url( 'cvm/v1/direct/' ) ),
			'texts'         => Texts::all( $lang ),
			'textsAll'      => $browser ? array( 'it' => Texts::all( 'it' ), 'en' => Texts::all( 'en' ) ) : null,
			'currency'      => (string) Settings::get( 'property.currency', 'EUR' ),
			'months'        => $months,
			'layout'        => $layout,
			'showPrices'    => (bool) Settings::get( 'direct.show_prices', true ),
			'weekStart'     => (int) Settings::get( 'calendar.week_start', 1 ),
			'maxGuests'     => max( 1, (int) Settings::get( 'property.max_guests', 4 ) ),
			'allowChildren' => (bool) Settings::get( 'direct.allow_children', true ),
			'allowInfants'  => (bool) Settings::get( 'direct.allow_infants', true ),
			'allowPets'     => (bool) Settings::get( 'direct.allow_pets', false ),
			'infantsCount'  => (bool) Settings::get( 'direct.infants_count', false ),
			'maxNights'     => max( 1, (int) Settings::get( 'direct.max_nights', 30 ) ),
			'extras'        => $extras,
			'promos'        => $has_promos,
			'fields'        => $fields,
			'termsUrl'      => esc_url_raw( (string) Settings::get( 'direct.terms_url', '' ) ),
			'privacyUrl'    => esc_url_raw( (string) Settings::get( 'direct.privacy_url', '' ) ),
			'holdMinutes'   => max( 30, (int) Settings::get( 'direct.hold_minutes', 30 ) ),
			'security'      => Settings::get( 'direct.security_enabled', false ) ? (float) Settings::get( 'direct.security_amount', 0 ) : 0,
			'payable'       => Stripe::is_configured(),
			'bookingUrl'    => esc_url_raw( self::booking_page_url() ),
			'contact'       => array_values( array_filter( array( (string) Settings::get( 'property.email', '' ), (string) Settings::get( 'property.phone', '' ) ) ) ),
			'initial'       => $initial,
			'title'         => ! isset( $atts['title'] ) || ! in_array( (string) $atts['title'], array( '0', 'no', 'false' ), true ),
		);
	}

	public static function inline_css(): string {
		$vars = array(
			'--cvm-primary' => self::color( 'direct.color_primary', '#8B4A2B' ),
			'--cvm-bg'      => self::color( 'direct.color_bg', '#FFFFFF' ),
			'--cvm-text'    => self::color( 'direct.color_text', '#1F2328' ),
			'--cvm-radius'  => max( 0, min( 28, (int) Settings::get( 'direct.radius', 12 ) ) ) . 'px',
		);
		$font = (string) Settings::get( 'direct.font', 'inherit' );
		$vars['--cvm-font'] = match ( $font ) {
			'system' => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
			'serif'  => 'Georgia, "Iowan Old Style", "Palatino Linotype", "Times New Roman", serif',
			default  => 'inherit',
		};
		$css = '.cvm-bw{';
		foreach ( $vars as $k => $v ) {
			$css .= $k . ':' . $v . ';';
		}
		$css .= '}';
		$custom = trim( (string) Settings::get( 'direct.custom_css', '' ) );
		return $css . ( '' !== $custom ? "\n" . $custom : '' );
	}

	private static function color( string $path, string $default ): string {
		$c = (string) Settings::get( $path, $default );
		return preg_match( '/^#[0-9a-fA-F]{3,8}$/', $c ) ? $c : $default;
	}

	/* ---------- Pagina incorporabile (iframe) e pagina dell'ospite ---------- */

	public static function maybe_embed(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cvm_embed'] ) ) {
			return;
		}
		$type = sanitize_key( wp_unslash( $_GET['cvm_embed'] ) );
		if ( ! in_array( $type, array_merge( self::WIDGETS, array( 'manage' ) ), true ) ) {
			return;
		}
		$atts = array(
			'lang'   => isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '',
			'months' => isset( $_GET['months'] ) ? (int) $_GET['months'] : 0,
			'layout' => isset( $_GET['layout'] ) ? sanitize_key( wp_unslash( $_GET['layout'] ) ) : '',
			'title'  => isset( $_GET['title'] ) ? sanitize_key( wp_unslash( $_GET['title'] ) ) : '1',
		);
		// phpcs:enable
		$lang = Texts::lang( $atts['lang'] );

		$ancestors = array( "'self'" );
		foreach ( self::allowed_hosts() as $h ) {
			$ancestors[] = 'https://' . $h;
		}
		header( 'Content-Security-Policy: frame-ancestors ' . implode( ' ', array_unique( $ancestors ) ) );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
		nocache_headers();

		if ( 'manage' === $type ) {
			$body  = self::manage_html( $lang );
			$title = Texts::get( 'manage_title', $lang );
		} else {
			$body  = self::container( $type, $lang, self::config( $type, $lang, $atts ) );
			$title = Texts::get( 'title', $lang );
		}
		$theme = (string) Settings::get( 'direct.theme', 'light' );
		echo '<!doctype html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">';
		echo '<title>' . esc_html( $title . ' · ' . Settings::get( 'property.name', 'Casa Volterra' ) ) . '</title>';
		echo '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/front/booking.css?ver=' . CVM_VERSION ) . '">';
		echo '<style>' . self::inline_css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</head><body class="cvm-embed cvm-embed-' . esc_attr( $type ) . ' cvm-embed-theme-' . esc_attr( $theme ) . '">';
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<script src="' . esc_url( CVM_URL . 'assets/front/booking.js?ver=' . CVM_VERSION ) . '"></script>';
		echo '</body></html>';
		exit;
	}

	public static function manage_shortcode( $atts ): string {
		$atts = (array) $atts;
		wp_enqueue_style( 'cvm-booking' );
		wp_enqueue_script( 'cvm-booking' );
		if ( ! self::$styles_printed ) {
			wp_add_inline_style( 'cvm-booking', self::inline_css() );
			self::$styles_printed = true;
		}
		return self::manage_html( Texts::lang( (string) ( $atts['lang'] ?? '' ) ) );
	}

	/**
	 * Pagina "La tua prenotazione": stato, pagamenti, saldo, cancellazione, contatti.
	 */
	public static function manage_html( string $lang ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$token   = isset( $_GET['cvm_t'] ) ? sanitize_text_field( wp_unslash( $_GET['cvm_t'] ) ) : '';
		$session = isset( $_GET['cvm_session'] ) ? sanitize_text_field( wp_unslash( $_GET['cvm_session'] ) ) : '';
		// phpcs:enable
		$b = '' !== $token ? Bookings::find_by_token( $token ) : null;
		if ( $b ) {
			$lang = Texts::lang( (string) $b['lang'] );
		}
		$t     = Texts::all( $lang );
		$theme = (string) Settings::get( 'direct.theme', 'light' );
		$open  = '<div class="cvm-bw cvm-bw-manage cvm-bw-theme-' . esc_attr( $theme ) . '" lang="' . esc_attr( $lang ) . '">';
		if ( ! $b ) {
			return $open . '<div class="cvm-bw-card"><p class="cvm-bw-msg cvm-bw-msg-err">' . esc_html( $t['manage_not_found'] ) . '</p></div></div>';
		}
		// Ritorno da Stripe: se il webhook non è ancora arrivato, chiede a Stripe direttamente.
		if ( 'pending' === $b['status'] && '' !== $session ) {
			$pay = Payments::find_by_session( $session );
			if ( $pay && (int) $pay['booking_id'] === (int) $b['id'] ) {
				try {
					$b = Service::reconcile_session( $session ) ?? $b;
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
		$cur      = (string) $b['currency'];
		$money    = static fn( float $v ) => Texts::money( $v, $lang, $cur );
		$payments = Payments::for_booking( (int) $b['id'] );
		$paid     = Payments::net_paid( array_filter( $payments, static fn( $p ) => 'security' !== $p['kind'] ) );
		$balance  = Payments::latest( (int) $b['id'], 'balance' );
		$config   = array(
			'type'  => 'manage',
			'lang'  => $lang,
			'rest'  => esc_url_raw( rest_url( 'cvm/v1/direct/' ) ),
			'token' => $token,
			'texts' => $t,
			'poll'  => 'pending' === $b['status'] && '' !== $session,
			'session' => $session,
		);
		$status_key = 'status_' . ( in_array( $b['status'], array( 'confirmed', 'pending', 'cancelled' ), true ) ? $b['status'] : 'confirmed' );

		$h  = $open . '<div class="cvm-bw-card" data-cvm-widget="manage" data-config="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$h .= '<p class="cvm-bw-eyebrow">' . esc_html( (string) Settings::get( 'property.name', 'Casa Volterra' ) ) . '</p>';
		$just_paid = '' !== $session && 'confirmed' === $b['status'];
		$h .= '<h2 class="cvm-bw-title">' . esc_html( $just_paid ? Texts::format( $t['manage_thanks'], array( 'name' => $b['first_name'] ) ) : $t['manage_title'] ) . '</h2>';
		$h .= '<p><span class="cvm-bw-status cvm-bw-status-' . esc_attr( (string) $b['status'] ) . '">' . esc_html( $t[ $status_key ] ) . '</span> <span class="cvm-bw-ref">' . esc_html( $t['manage_ref'] . ' ' . $b['channel_ref'] ) . '</span></p>';

		if ( 'pending' === $b['status'] ) {
			$expired = '' !== (string) $b['hold_expires'] && Util::mysql_to_ts( (string) $b['hold_expires'] ) < time();
			$h      .= '<p class="cvm-bw-msg">' . esc_html( $expired ? $t['manage_expired'] : $t['manage_processing'] ) . '</p>';
		}

		$h .= '<dl class="cvm-bw-dl">';
		$h .= '<dt>' . esc_html( $t['manage_dates'] ) . '</dt><dd>' . esc_html( Texts::date( (string) $b['arrival'], $lang, true ) . ' → ' . Texts::date( (string) $b['departure'], $lang, true ) . ' · ' . Texts::nights( (int) $b['nights'], $lang ) ) . '</dd>';
		$h .= '<dt>' . esc_html( $t['manage_guests'] ) . '</dt><dd>' . esc_html( (string) ( (int) $b['adults'] + (int) $b['children'] ) ) . '</dd>';
		$h .= '<dt>' . esc_html( $t['total'] ) . '</dt><dd>' . esc_html( $money( (float) $b['total'] ) ) . '</dd>';
		if ( $paid > 0 ) {
			$h .= '<dt>' . esc_html( $t['manage_paid'] ) . '</dt><dd>' . esc_html( $money( $paid ) ) . '</dd>';
		}
		$h .= '</dl>';

		if ( 'confirmed' === $b['status'] ) {
			$h .= '<p class="cvm-bw-note">' . esc_html( Texts::format( $t['manage_checkin'], array( 'checkin' => Settings::get( 'property.checkin_time', '15:00' ), 'checkout' => Settings::get( 'property.checkout_time', '10:00' ) ) ) ) . '</p>';
			if ( $balance && 'scheduled' === $balance['status'] ) {
				$h .= '<p class="cvm-bw-note">' . esc_html( Texts::format( $t['balance_due'], array( 'amount' => $money( (float) $balance['amount'] ), 'date' => Texts::date( (string) $balance['due_date'], $lang ) ) ) ) . ' · ' . esc_html( $t['pay_later_note'] ) . '</p>';
			}
			if ( $balance && 'failed' === $balance['status'] ) {
				$h .= '<p class="cvm-bw-msg cvm-bw-msg-err">' . esc_html( $t['balance_failed'] ) . '</p>';
			}
			if ( $balance && in_array( $balance['status'], array( 'scheduled', 'failed' ), true ) ) {
				$h .= '<p><button type="button" class="cvm-bw-btn" data-cvm-action="pay-balance">' . esc_html( Texts::format( $t['pay_balance_button'], array( 'amount' => $money( (float) $balance['amount'] ) ) ) ) . '</button></p>';
			} elseif ( $paid > 0 && (float) $b['total'] - $paid < 0.01 ) {
				$h .= '<p class="cvm-bw-note">' . esc_html( $t['balance_paid'] ) . '</p>';
			}
			$sec = (float) Settings::get( 'direct.security_amount', 0 );
			if ( Settings::get( 'direct.security_enabled', false ) && $sec > 0 ) {
				$h .= '<p class="cvm-bw-note">' . esc_html( Texts::format( $t['security_note'], array( 'amount' => $money( $sec ) ) ) ) . '</p>';
			}
			$h .= '<h3 class="cvm-bw-h3">' . esc_html( $t['cancel_title'] ) . '</h3><p class="cvm-bw-note">' . esc_html( Texts::format( $t['cancel_policy'], array( 'days' => (int) Settings::get( 'direct.free_cancel_days', 30 ), 'pct' => (float) Settings::get( 'direct.late_refund_pct', 0 ) ) ) ) . '</p>';
			if ( Settings::get( 'direct.guest_can_cancel', false ) && $b['arrival'] > Util::today() ) {
				$h .= '<p><button type="button" class="cvm-bw-btn cvm-bw-btn-ghost" data-cvm-action="cancel">' . esc_html( $t['cancel_button'] ) . '</button></p>';
			}
		}
		$contact = array_values( array_filter( array( (string) Settings::get( 'property.email', '' ), (string) Settings::get( 'property.phone', '' ) ) ) );
		if ( $contact ) {
			$h .= '<p class="cvm-bw-note">' . esc_html( Texts::format( $t['manage_contact'], array( 'contact' => implode( ' · ', $contact ) ) ) ) . '</p>';
		}
		$h .= '<div class="cvm-bw-result" aria-live="polite"></div>';
		$h .= '</div></div>';
		return $h;
	}
}
