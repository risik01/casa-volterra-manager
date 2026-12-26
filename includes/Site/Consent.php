<?php
namespace CVM\Site;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Google Analytics sul sito nuovo, solo dopo il consenso. Prima della scelta non parte nulla verso Google.
 * Il codice G-… arriva da Site Kit, che serve a leggere i numeri in bacheca.
 */
final class Consent {

	private const SITEKIT = 'googlesitekit_analytics-4_settings';

	private const UI = array(
		'title'  => array( 'Possiamo contare le visite?', 'May we count visits?' ),
		'text'   => array( 'Con il tuo consenso usiamo Google Analytics, che salva dei cookie, per sapere quante persone visitano il sito. Senza, il sito funziona allo stesso modo.', 'With your consent we use Google Analytics, which stores cookies, to know how many people visit this website. Without it, the website works just the same.' ),
		'title2' => array( 'Ricordiamo la tua visita?', 'May we remember your visit?' ),
		'text2'  => array( 'Contiamo tutte le visite in forma anonima, senza cookie. Se accetti, Google Analytics salva anche dei cookie e sappiamo se torni.', 'We count every visit anonymously, without cookies. If you accept, Google Analytics also stores cookies, so we know when you come back.' ),
		'yes'    => array( 'Accetta', 'Accept' ),
		'no'     => array( 'Rifiuta', 'Decline' ),
		'more'   => array( 'Leggi la privacy', 'Read the privacy notice' ),
		'change' => array( 'Scelta sui cookie', 'Cookie choice' ),
	);

	public static function init(): void {
		// Il codice lo mette questa classe, dopo il consenso: quello di Site Kit partirebbe subito.
		add_filter( 'googlesitekit_analytics-4_tag_blocked', '__return_true' );
		add_filter( 'option_' . self::SITEKIT, static function ( $s ) {
			if ( is_array( $s ) && ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && did_action( 'wp' ) ) {
				$s['useSnippet'] = false;
			}
			return $s;
		}, 99 );
	}

	/** Vuoto = Analytics spento: niente banner e niente cookie. */
	public static function id(): string {
		$x  = get_option( 'cvm_analytics', null );
		$sk = get_option( self::SITEKIT, array() );
		$id = is_string( $x ) ? $x : (string) ( is_array( $sk ) ? ( $sk['measurementID'] ?? '' ) : '' );
		return preg_match( '/^G-[A-Z0-9]{4,20}$/', $id ) ? $id : '';
	}

	private static function t( string $k, string $l ): string {
		return esc_html( self::UI[ $k ][ 'en' === $l ? 1 : 0 ] );
	}

	/** Voce nel piede di ogni pagina: la scelta si può sempre cambiare. */
	public static function link( string $l ): string {
		return '' === self::id() ? '' : '<button type="button" class="s-link" data-cookie>' . self::t( 'change', $l ) . '</button>';
	}

	public static function banner( string $l, string $privacy ): string {
		$id = self::id();
		if ( '' === $id ) {
			return '';
		}
		$all = Visits::on() ? '2' : '';
		return '<section class="s-cookie" data-ga="' . esc_attr( $id ) . '"' . ( $all ? ' data-all="' . esc_url( Visits::url() ) . '"' : '' ) . ' aria-labelledby="s-cookie-t" hidden><div><h2 id="s-cookie-t" tabindex="-1">' . self::t( 'title' . $all, $l ) . '</h2><p>' . self::t( 'text' . $all, $l ) . ( '' !== $privacy ? ' <a href="' . esc_url( $privacy ) . '">' . self::t( 'more', $l ) . '</a>' : '' ) . '</p></div><p class="s-cookie-b"><button type="button" class="s-btn s-line" data-no>' . self::t( 'no', $l ) . '</button><button type="button" class="s-btn s-line" data-yes>' . self::t( 'yes', $l ) . '</button></p></section>';
	}
}
