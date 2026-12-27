<?php
namespace CVM\Site;

use CVM\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Da dove arrivano le visite e le prenotazioni del sito: Google, ChatGPT, portali, altri siti.
 * Si tengono solo conteggi al giorno, più la provenienza accanto alla prenotazione diretta. Niente si salva nel browser.
 */
final class Sources {

	private const DAYS  = 'cvm_sources';
	private const BOOKS = 'cvm_sources_book';
	private const BOTS  = 'cvm_bots';
	private const REV   = 'cvm_privacy_rev';
	private const TEXT  = 1;
	/** Robot da riconoscere: pezzo del nome → come lo mostro. */
	private const ROBOTS = array(
		'OAI-SearchBot'   => 'ChatGPT, ricerca',
		'ChatGPT-User'    => 'ChatGPT, quando qualcuno chiede',
		'GPTBot'          => 'ChatGPT, addestramento',
		'PerplexityBot'   => 'Perplexity, ricerca',
		'Perplexity-User' => 'Perplexity, quando qualcuno chiede',
		'Claude-SearchBot' => 'Claude, ricerca',
		'Claude-User'     => 'Claude, quando qualcuno chiede',
		'ClaudeBot'       => 'Claude, addestramento',
		'bingbot'         => 'Bing e Copilot',
		'Googlebot'       => 'Google e Gemini',
	);

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'robot' ), 0 );
		add_action( 'cvm_tick', array( self::class, 'privacy' ), 85 );
	}

	/** Nome della provenienza, da indirizzo di partenza e utm_source. */
	public static function name( string $ref, string $utm = '' ): string {
		$h = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( $ref, PHP_URL_HOST ) ) );
		$u = strtolower( trim( $utm ) );
		$own = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$h   = $h === $own ? '' : $h;
		foreach ( array(
			'ChatGPT'            => '/(^|\.)(chatgpt|openai)\.com$|^chatgpt$/',
			'Perplexity'         => '/(^|\.)perplexity(\.ai)?$/',
			'Gemini'             => '/^gemini(\.google\.com)?$/',
			'Copilot'            => '/^copilot(\.microsoft\.com)?$/',
			'Claude'             => '/^claude(\.ai)?$/',
			'QR in casa'         => '/^qr$/',
			'Email'              => '/^(email|newsletter|offerta)$|^mail\.|(^|\.)(outlook|mail\.yahoo)\./',
			'Google'             => '/^google$|(^|\.)google\.[a-z.]{2,6}$|^com\.google\./',
			'Bing'               => '/^bing$|(^|\.)bing\.com$/',
			'Altri motori'       => '/(^|\.)(duckduckgo\.com|ecosia\.org|yahoo\.[a-z.]+|qwant\.com|search\.brave\.com|startpage\.com)$/',
			'Facebook'           => '/^facebook$|(^|\.)(facebook\.com|fb\.me)$/',
			'Instagram'          => '/^(instagram|ig)$|(^|\.)instagram\.com$/',
			'Airbnb'             => '/(^|\.)airbnb\.[a-z.]+$/',
			'Booking.com'        => '/(^|\.)booking\.com$/',
			'Vrbo'               => '/(^|\.)(vrbo|homeaway)\.[a-z.]+$/',
		) as $n => $re ) {
			if ( ( '' !== $u && preg_match( $re, $u ) ) || ( '' !== $h && preg_match( $re, $h ) ) ) {
				return $n;
			}
		}
		return '' !== $h && preg_match( '/^[a-z0-9.-]{4,60}$/', $h ) ? $h : 'Diretto o sconosciuto';
	}

	/** @param string $what v = visita, s = prenotazione iniziata */
	public static function add( string $src, string $what ): void {
		$d   = get_option( self::DAYS, array() );
		$d   = is_array( $d ) ? $d : array();
		$day = wp_date( 'Y-m-d' );
		if ( ! isset( $d[ $day ] ) ) {
			$old = wp_date( 'Y-m-d', time() - 400 * DAY_IN_SECONDS );
			$d   = array_filter( $d, static fn( $k ) => $k >= $old, ARRAY_FILTER_USE_KEY );
		}
		if ( ! isset( $d[ $day ][ $src ] ) && count( $d[ $day ] ?? array() ) >= 60 ) {
			$src = 'Altri siti';
		}
		$d[ $day ][ $src ][ $what ] = (int) ( $d[ $day ][ $src ][ $what ] ?? 0 ) + 1;
		update_option( self::DAYS, $d, false );
	}

	/** Accanto alla prenotazione appena iniziata si scrive da dove è arrivato chi prenota. */
	public static function booked( int $id ): void {
		$v = Visits::current();
		if ( $id && $v ) {
			$b        = (array) get_option( self::BOOKS, array() );
			$b[ $id ] = (string) ( $v['src'] ?? '' );
			update_option( self::BOOKS, $b, false );
		}
	}

	public static function of( int $id ): string {
		return (string) ( ( (array) get_option( self::BOOKS, array() ) )[ $id ] ?? '' );
	}

	public static function robot(): void {
		$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		foreach ( self::ROBOTS as $k => $n ) {
			if ( false !== stripos( $ua, $k ) ) {
				$b = (array) get_option( self::BOTS, array() );
				if ( time() - (int) ( $b[ $k ] ?? 0 ) > 10 * MINUTE_IN_SECONDS ) {
					$b[ $k ] = time();
					update_option( self::BOTS, $b, false );
				}
				return;
			}
		}
	}

	/** Il testo pubblicato deve dire quello che il sito fa davvero. */
	public static function privacy(): void {
		if ( ! Visits::on() || (int) get_option( self::REV, 0 ) >= self::TEXT ) {
			return;
		}
		update_option( self::REV, self::TEXT, true );
		$p = get_page_by_path( 'privacy-ospiti' );
		if ( $p && 'publish' === $p->post_status ) {
			try {
				\CVM\Direct\LegalPages::publish_privacy();
			} catch ( \Throwable $e ) {
				Log::warning( 'site', 'Privacy da ripubblicare a mano: ' . $e->getMessage() );
			}
		}
	}

	/** @return array<string,array{v:int,s:int,b:int}> provenienza → visite, prenotazioni iniziate, confermate */
	public static function table( int $days ): array {
		global $wpdb;
		$from = wp_date( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$t    = array();
		$zero = array( 'v' => 0, 's' => 0, 'b' => 0 );
		foreach ( (array) get_option( self::DAYS, array() ) as $d => $x ) {
			foreach ( $d >= $from ? $x : array() as $n => $c ) {
				$t[ $n ]      ??= $zero;
				$t[ $n ]['v'] += (int) ( $c['v'] ?? 0 );
				$t[ $n ]['s'] += (int) ( $c['s'] ?? 0 );
			}
		}
		$b = array_filter( (array) get_option( self::BOOKS, array() ) );
		if ( $b ) {
			$ids = implode( ',', array_map( 'intval', array_keys( $b ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}cvm_bookings WHERE id IN ({$ids}) AND status = 'confirmed' AND created_at >= %s", $from ) ) as $id ) {
				$n            = $b[ (int) $id ];
				$t[ $n ]      ??= $zero;
				$t[ $n ]['b'] += 1;
			}
		}
		uasort( $t, static fn( $a, $c ) => array( $c['b'], $c['v'], $c['s'] ) <=> array( $a['b'], $a['v'], $a['s'] ) );
		return $t;
	}

	public static function card(): void {
		echo '<section class="cvm-card cvm-section" id="provenienza"><h2>Da dove arrivano</h2>';
		if ( ! Visits::on() ) {
			echo '<p>Per contare serve la chiave di Google Analytics, più sotto in Google e vecchi indirizzi.</p></section>';
			return;
		}
		$t = self::table( 30 );
		if ( $t ) {
			echo '<p>Ultimi 30 giorni, senza robot e senza le tue visite.</p><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Provenienza</th><th>Visite</th><th>Prenotazioni iniziate</th><th>Prenotazioni pagate</th></tr></thead><tbody>';
			foreach ( $t as $n => $x ) {
				echo '<tr><td><strong>' . esc_html( (string) $n ) . '</strong></td><td>' . (int) $x['v'] . '</td><td>' . (int) $x['s'] . '</td><td>' . (int) $x['b'] . '</td></tr>';
			}
			echo '</tbody></table></div>';
		} else {
			echo '<p>Ancora nessuna visita contata: il conteggio è appena partito.</p>';
		}
		$b = (array) get_option( self::BOTS, array() );
		echo '<h3>Motori di ricerca e IA che leggono il sito</h3><ul>';
		foreach ( self::ROBOTS as $k => $n ) {
			echo '<li>' . ( isset( $b[ $k ] ) ? '✓ ' : '' ) . esc_html( $n ) . ': ' . esc_html( isset( $b[ $k ] ) ? 'ultima visita ' . wp_date( 'd/m/Y H:i', (int) $b[ $k ] ) : 'non ancora visto' ) . '</li>';
		}
		echo '</ul><p class="description">Alcuni passaggi possono mancare: se una pagina è già in memoria, il server la consegna senza avvisare il plugin.</p></section>';
	}
}
