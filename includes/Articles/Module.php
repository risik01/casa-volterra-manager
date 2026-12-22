<?php
namespace CVM\Articles;

use CVM\Installer;
use CVM\Repo\Events;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'cvm_daily_tasks', array( Service::class, 'daily' ), 30 );
		add_action( Service::HOOK, array( Service::class, 'write' ) );
		add_shortcode( 'cvm_eventi', array( self::class, 'events' ) );
		add_filter( 'the_content', array( self::class, 'content' ), 20 );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'rank_math/frontend/robots', static fn( $r ) => self::hidden() ? array( 'index' => 'noindex', 'follow' => 'follow' ) : $r );
	}

	public static function routes(): void {
		register_rest_route( 'cvm/v1', '/admin/articles', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) && current_user_can( 'publish_posts' ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $q ) {
		$do  = (string) $q->get_param( 'do' );
		$id  = sanitize_key( (string) $q->get_param( 'id' ) );
		$ok  = static fn( string $m ) => new \WP_REST_Response( array( 'ok' => true, 'message' => $m ) );
		$err = static fn( string $m, int $s = 422 ) => new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
		if ( 'publish' === $do ) {
			$p = Service::publish( (int) $id );
			return $p ? $ok( 'Pubblicato.' ) : $err( 'Bozza non trovata.', 404 );
		}
		if ( 'discard' === $do ) {
			return Service::discard( (int) $id ) ? $ok( 'Spostato nel cestino.' ) : $err( 'Bozza non trovata.', 404 );
		}
		if ( 'save' === $do ) {
			$t = array_intersect_key( (array) $q->get_param( 'topic' ), array_flip( array( 'kind', 'title', 'notes', 'sources', 'every', 'category', 'image', 'same', 'active' ) ) );
			if ( '' === trim( (string) ( $t['title'] ?? '' ) ) ) {
				return $err( 'Scrivi l\'argomento.' );
			}
			$new = '' === $id;
			if ( $new ) {
				$id = 'a' . strtolower( wp_generate_password( 8, false ) );
			} elseif ( ! isset( Service::topics()[ $id ] ) ) {
				return $err( 'Argomento non trovato.', 404 );
			}
			Service::put( $id, $t );
			return $ok( 'Salvato.' );
		}
		if ( ! isset( Service::topics()[ $id ] ) ) {
			return $err( 'Argomento non trovato.', 404 );
		}
		if ( 'remove' === $do ) {
			Service::remove( $id );
			return $ok( 'Tolto. Gli articoli già scritti restano.' );
		}
		if ( 'write' === $do ) {
			if ( ! \CVM\Pricing\Claude::configured() ) {
				return $err( 'Manca la chiave Anthropic.' );
			}
			if ( get_option( 'cvm_ai_credit' ) && ! $q->get_param( 'force' ) ) {
				return $err( 'Il credito Anthropic è finito: ricaricalo su platform.claude.com, poi riprova.', 409 );
			}
			Service::queue( $id );
			return $ok( 'In preparazione: servono un paio di minuti. Ricarica la pagina tra poco.' );
		}
		return $err( 'Azione sconosciuta.', 400 );
	}

	/** Pagina per prenotare: quella della prenotazione diretta, se c'è. */
	private static function booking_url(): string {
		$u = (string) Settings::get( 'articles.cta_url', '' );
		$p = (int) Settings::get( 'direct.booking_page', 0 );
		return '' !== $u ? $u : ( $p && 'publish' === get_post_status( $p ) ? (string) get_permalink( $p ) : home_url( '/' ) );
	}

	/** Invito a prenotare e avviso sugli eventi passati: aggiunti alla visualizzazione, non salvati nel testo. */
	public static function content( $html ) {
		if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $html;
		}
		$m = get_post_meta( get_the_ID(), Service::META, true );
		if ( ! is_array( $m ) ) {
			return $html;
		}
		if ( '' !== (string) ( $m['until'] ?? '' ) && $m['until'] < Util::today() ) {
			$html = '<p><strong>Questi eventi sono già passati.</strong> Controlla le date dei prossimi prima di partire.</p>' . $html;
		}
		$text = trim( (string) Settings::get( 'articles.cta_text', '' ) );
		return '' === $text ? $html : $html . '<p><strong>' . esc_html( $text ) . '</strong> <a href="' . esc_url( self::booking_url() ) . '">Guarda le date libere di ' . esc_html( (string) Settings::get( 'property.name', 'Casa Volterra' ) ) . '</a></p>';
	}

	/** Articolo a scadenza passato da un pezzo: resta leggibile ma esce da Google. */
	private static function hidden(): bool {
		$days = (int) Settings::get( 'articles.noindex_days', 30 );
		if ( $days < 1 || ! is_singular( 'post' ) ) {
			return false;
		}
		$id = (int) get_queried_object_id();
		$m  = get_post_meta( $id, Service::META, true );
		return is_array( $m ) && '' !== (string) ( $m['until'] ?? '' ) && $m['until'] < Util::add_days( Util::today(), -$days );
	}

	/** @param array<string,mixed> $r @return array<string,mixed> */
	public static function robots( $r ): array {
		$r = (array) $r;
		if ( self::hidden() ) {
			unset( $r['index'] );
			$r['noindex'] = true;
			$r['follow']  = true;
		}
		return $r;
	}

	/** [cvm_eventi giorni="90"]: eventi approvati nel radar, sempre aggiornati, senza IA. */
	public static function events( $a ): string {
		$a    = shortcode_atts( array( 'giorni' => 90 ), (array) $a );
		$t    = Util::today();
		$list = Events::between( $t, Util::add_days( $t, max( 7, min( 400, (int) $a['giorni'] ) ) ) );
		usort( $list, static fn( $x, $y ) => $x['start_date'] <=> $y['start_date'] );
		if ( ! $list ) {
			return '<p>Nessun evento in programma in questo periodo.</p>';
		}
		$h  = '<div class="cvm-eventi">';
		$ld = array();
		foreach ( $list as $e ) {
			$url = esc_url_raw( (string) $e['source_url'], array( 'https', 'http' ) );
			$h  .= '<h3>' . esc_html( (string) $e['name'] ) . '</h3><p><strong>' . esc_html( Service::span( (string) $e['start_date'], (string) $e['end_date'] ) ) . '</strong>' . ( '' !== (string) $e['location'] ? ', ' . esc_html( (string) $e['location'] ) : '' ) . ( '' !== $url ? ' · <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Informazioni</a>' : '' ) . '</p>';
			if ( '' !== (string) $e['location'] ) {
				$ld[] = array( '@type' => 'Event', 'name' => (string) $e['name'], 'startDate' => (string) $e['start_date'], 'endDate' => (string) $e['end_date'], 'location' => array( '@type' => 'Place', 'name' => (string) $e['location'], 'address' => (string) $e['location'] ) ) + ( '' !== $url ? array( 'url' => $url ) : array() );
			}
		}
		$h .= '<p><small>Date da confermare sui siti degli organizzatori.</small></p></div>';
		return $h . ( $ld ? '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $ld ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . '</script>' : '' );
	}
}
