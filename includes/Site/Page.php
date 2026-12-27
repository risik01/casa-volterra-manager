<?php
namespace CVM\Site;

use CVM\Articles\Service as Articles;
use CVM\Direct\Availability;
use CVM\Direct\Frontend;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Le pagine del sito nuovo, complete e senza tema. Niente caratteri, foto o script da altri siti. */
final class Page {

	public const PAGES = array( 'home', 'casa', 'servizi', 'dintorni', 'zona', 'eventi', 'news', 'articolo', 'contatti', 'testo', 'ospiti', 'guida', 'niente' );
	private const MENU = array( 'home', 'casa', 'servizi', 'dintorni', 'eventi', 'news', 'contatti' );

	private const UI = array(
		'home'     => array( 'Home', 'Home' ),
		'casa'     => array( 'La casa', 'The house' ),
		'servizi'  => array( 'Servizi', 'Amenities' ),
		'dintorni' => array( 'Cosa vedere', 'What to see' ),
		'eventi'   => array( 'Eventi', 'Events' ),
		'news'     => array( 'News', 'News' ),
		'contatti' => array( 'Contatti', 'Contact' ),
		'skip'     => array( 'Vai al contenuto', 'Skip to content' ),
		'menu'     => array( 'Menu', 'Menu' ),
		'book'     => array( 'Prenota', 'Book' ),
		'arrival'  => array( 'Arrivo', 'Arrival' ),
		'leave'    => array( 'Partenza', 'Departure' ),
		'guests'   => array( 'Ospiti', 'Guests' ),
		'check'    => array( 'Cerca', 'Search' ),
		'close'    => array( 'Chiudi', 'Close' ),
		'ospiti'   => array( 'Benvenuti', 'Welcome' ),
		'guida'    => array( 'La vostra guida è personale', 'Your guide is personal' ),
		'g_text'   => array( 'Ogni ospite ha la sua: con il codice per entrare, il Wi-Fi e le istruzioni della casa. Il link è nei messaggi della prenotazione. Se non lo trovate, scriveteci e ve lo rimandiamo.', 'Every guest has their own, with the entry code, the Wi-Fi and the house instructions. The link is in your booking messages. If you cannot find it, write to us and we will send it again.' ),
		'niente'   => array( 'Questa pagina non c\'è', 'This page is not here' ),
		'n_text'   => array( 'Forse è stata spostata o l\'indirizzo ha un errore. Da qui si riparte.', 'It may have moved, or the address has a typo. You can start again from here.' ),
		'n_home'   => array( 'Pagina iniziale', 'Home page' ),
		'q_guide'  => array( 'La vostra guida', 'Your guide' ),
		'q_park'   => array( 'Dove parcheggiare', 'Where to park' ),
		'q_map'    => array( 'Mappa di Volterra', 'Map of Volterra' ),
		'q_write'  => array( 'Scriveteci', 'Write to us' ),
		'q_story'  => array( 'Storia di Volterra', 'History of Volterra' ),
		'q_home'   => array( 'Volterra, mappe e consigli', 'Volterra, maps and tips' ),
		'do'       => array( 'Volterra, da vicino', 'Volterra, up close' ),
		'off'      => array( 'di sconto sul soggiorno', 'off your stay' ),
		'off_n'    => array( 'Si aggiunge allo sconto che il sito applica già. Le pulizie sono escluse.', 'On top of the discount already applied on this website. Cleaning is not included.' ),
		'copy'     => array( 'Copia il codice', 'Copy the code' ),
		'copied'   => array( 'Copiato', 'Copied' ),
		'dates'    => array( 'Scegliete le date', 'Choose your dates' ),
		'prev'     => array( 'Precedente', 'Previous' ),
		'next'     => array( 'Successiva', 'Next' ),
		'pause'    => array( 'Ferma le foto', 'Pause the photos' ),
		'photos'   => array( 'Foto', 'Photo' ),
		'all'      => array( 'Vedi tutte le foto', 'See all photos' ),
		'discover' => array( 'Scopri la casa', 'Discover the house' ),
		'more'     => array( 'Scopri di più', 'Find out more' ),
		'read'     => array( 'Leggi l\'articolo', 'Read the article' ),
		'all_news' => array( 'Tutte le news', 'All news' ),
		'all_ev'   => array( 'Tutti gli eventi', 'All events' ),
		'info'     => array( 'Informazioni', 'Details' ),
		'faq'      => array( 'Domande frequenti', 'Frequently asked questions' ),
		'map'      => array( 'Apri la mappa', 'Open the map' ),
		'sqm'      => array( 'Metri quadri', 'Square metres' ),
		'beds'     => array( 'Ospiti', 'Guests' ),
		'rooms'    => array( 'Camere', 'Bedrooms' ),
		'baths'    => array( 'Bagno', 'Bathroom' ),
		'none_ev'  => array( 'Nessun evento in programma per ora.', 'No events scheduled for now.' ),
		'none_nw'  => array( 'Ancora nessun articolo.', 'No articles yet.' ),
		'older'    => array( 'Articoli precedenti', 'Older articles' ),
		'newer'    => array( 'Articoli più recenti', 'Newer articles' ),
		'others'   => array( 'Leggi anche', 'Read next' ),
		'past'     => array( 'Questi eventi sono già passati.', 'These events are over.' ),
		'only_it'  => array( '', 'This page is available in Italian only.' ),
		'preview'  => array( 'Anteprima: la vedi solo tu. Il sito pubblico non è cambiato.', 'Preview: only you can see this. The public site has not changed.' ),
	);

	private static string $l = 'it';
	/** @var callable(string,string,int):string */
	private static $url;

	private static function t( string $k ): string {
		return esc_html( self::UI[ $k ][ 'en' === self::$l ? 1 : 0 ] );
	}

	private static function c( string $k ): string {
		return esc_html( Content::text( $k, self::$l ) );
	}

	private static function link( string $p, int $id = 0 ): string {
		return esc_url( ( self::$url )( self::$l, $p, $id ) );
	}

	/** Titolo, testo e riassunto nella lingua della pagina; in italiano se la traduzione manca. @return array{title:string,content:string,excerpt:string,lang:string} */
	private static function words( \WP_Post $p ): array {
		$en = 'en' === self::$l ? English::get( $p->ID ) : null;
		return $en ? array( 'title' => $en['title'], 'content' => $en['content'], 'excerpt' => $en['excerpt'], 'lang' => 'en' ) : array( 'title' => wp_strip_all_tags( get_the_title( $p ) ), 'content' => $p->post_content, 'excerpt' => $p->post_excerpt, 'lang' => 'it' );
	}

	private static function summary( \WP_Post $p, int $n = 22 ): string {
		$w = self::words( $p );
		return '' !== $w['excerpt'] ? $w['excerpt'] : wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) preg_replace( '#(</(?:h\d|p|li|div)>|<br ?/?>)#i', '$1 ', $w['content'] ) ) ), $n );
	}

	private static function title( string $h ): string {
		return '<h2 class="s-title">' . $h . '<svg viewBox="0 0 48 10" aria-hidden="true"><path d="m1 8 6-6 6 6 6-6 6 6 6-6 6 6 6-6 4 4" fill="none" stroke="currentColor" stroke-width="2"/></svg></h2>';
	}

	/** Prezzo più basso prenotabile nei prossimi 120 giorni, con lo sconto del sito. */
	private static function from_price(): float {
		$t    = Util::today();
		$end  = Util::add_days( $t, 120 );
		$busy = Availability::occupied( $t, $end );
		$min  = 0.0;
		foreach ( Rates::range( 1, $t, $end ) as $d => $r ) {
			$d = (string) ( is_array( $r ) && isset( $r['day'] ) ? $r['day'] : $d );
			$p = isset( $busy[ $d ] ) || empty( $r['price'] ) ? null : Availability::direct_price( (float) $r['price'] );
			if ( $p && ( ! $min || $p < $min ) ) {
				$min = $p;
			}
		}
		return $min;
	}

	/** @param callable(string,string,int):string $url indirizzo per lingua, pagina e numero */
	public static function html( string $l, callable $url, bool $preview, string $page = 'home', int $id = 0 ): string {
		self::$l   = isset( Content::LANGS[ $l ] ) ? $l : 'it';
		self::$url = $url;
		$page      = in_array( $page, self::PAGES, true ) ? $page : 'home';
		$name      = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$sub       = '';
		switch ( $page ) {
			case 'casa':
				$body = self::house();
				break;
			case 'servizi':
				$body = self::banner( self::t( 'servizi' ), 'cucina' ) . self::services() . self::know() . self::faq();
				break;
			case 'dintorni':
				$body = self::banner( self::t( 'dintorni' ), 'luoghi' ) . self::around() . self::events( 6 );
				break;
			case 'zona':
				$k    = array_keys( Content::AREA )[ $id ] ?? 'luoghi';
				$sub  = Content::text( $k, self::$l );
				$body = self::area( $k );
				break;
			case 'eventi':
				$body = self::banner( self::t( 'eventi' ), 'cultura' ) . self::events( 0 );
				break;
			case 'news':
				$body = self::banner( self::t( 'news' ), 'hero' ) . self::news( max( 1, $id ) );
				break;
			case 'articolo':
				$p    = get_post( $id );
				$ok   = $p && 'post' === $p->post_type && 'publish' === $p->post_status && ! post_password_required( $p );
				$sub  = $ok ? self::words( $p )['title'] : '';
				$body = $ok ? self::article( $p ) : self::banner( self::t( 'news' ), 'hero' ) . self::news( 1 );
				break;
			case 'testo':
				$p    = get_post( $id );
				$ok   = $p && 'page' === $p->post_type && 'publish' === $p->post_status && ! post_password_required( $p );
				$sub  = $ok ? self::words( $p )['title'] : '';
				$body = $ok ? self::plain( $p ) : self::home();
				$page = $ok ? $page : 'home';
				break;
			case 'ospiti':
				$body = self::inhouse();
				break;
			case 'guida':
				$body = self::personal();
				break;
			case 'niente':
				$pic  = Content::photos( 'hero' );
				$body = '<header class="s-banner s-inhouse">' . ( $pic ? Images::tag( $pic[0], '100vw', '', true ) : '' ) . '<div><h1>' . self::t( 'niente' ) . '</h1><p>' . self::t( 'n_text' ) . '</p></div></header>';
				$body .= self::quick( array( array( 'key', 'n_home', ( self::$url )( self::$l, 'home', 0 ) ), array( 'tower', 'dintorni', ( self::$url )( self::$l, 'dintorni', 0 ) ), array( 'pin', 'contatti', ( self::$url )( self::$l, 'contatti', 0 ) ) ) ) . self::latest( 8 );
				break;
			case 'contatti':
				$body = self::banner( self::t( 'contatti' ), 'hero' ) . self::contact() . self::faq();
				break;
			default:
				$body = self::home();
		}
		$base = 'en' === self::$l ? 'holiday apartment in the old town of Volterra' : 'casa vacanze e appartamento nel centro di Volterra';
		if ( 'casa' === $page ) {
			$n   = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
			$sub = 'en' === self::$l ? "Apartment for {$n} in the old town of Volterra" : "Appartamento per {$n} persone nel centro storico di Volterra";
		}
		$sub  = '' !== $sub ? $sub : ( 'home' === $page ? '' : self::UI[ $page ][ 'en' === self::$l ? 1 : 0 ] ?? '' );
		return self::head( '' === $sub ? "{$name}, {$base}" : "{$sub} | {$name}", $page, $id, $preview, $name ) . '<main id="main">' . $body . '</main>' . self::foot( $name );
	}

	private static function head( string $title, string $page, int $id, bool $preview, string $name ): string {
		$desc = Content::text( 'lead', self::$l );
		$post = in_array( $page, array( 'articolo', 'testo' ), true ) ? get_post( $id ) : ( 'zona' === $page ? get_page_by_path( array_values( Content::AREA )[ $id ][0] ?? '' ) : null );
		$post = $post && 'publish' === $post->post_status && ! post_password_required( $post ) ? $post : null;
		if ( $post ) {
			$rm   = 'it' === self::$l ? (string) get_post_meta( $post->ID, 'rank_math_description', true ) : '';
			$desc = '' !== $rm && ! str_contains( $rm, '%' ) ? $rm : self::summary( $post, 26 );
		}
		if ( in_array( $page, array( 'home', 'casa' ), true ) ) {
			$desc = Content::text( 'brief_desc', self::$l );
		}
		$hero = Content::photos( 'hero' );
		$h    = '<!doctype html><html lang="' . esc_attr( self::$l ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . '</title><meta name="description" content="' . esc_attr( $desc ) . '">';
		if ( $preview || 'niente' === $page || isset( Routes::HIDDEN[ $page ] ) ) {
			$h .= '<meta name="robots" content="noindex,nofollow">';
		} else {
			// Senza traduzione, la versione inglese rimanda a quella italiana.
			$both = Routes::has( 'en', $page, $id );
			$h   .= '<link rel="canonical" href="' . esc_url( ( self::$url )( $both ? self::$l : 'it', $page, $id ) ) . '">' . ( 'articolo' === $page && Routes::stale( $id ) ? '<meta name="robots" content="noindex,follow">' : '' );
			foreach ( $both ? Content::LANGS : array() as $k => $n ) {
				$h .= '<link rel="alternate" hreflang="' . esc_attr( $k ) . '" href="' . esc_url( ( self::$url )( $k, $page, $id ) ) . '">';
			}
			$h .= $both ? '<link rel="alternate" hreflang="x-default" href="' . esc_url( ( self::$url )( 'it', $page, $id ) ) . '">' : '';
		}
		$h .= Search::meta();
		$h .= '<meta property="og:title" content="' . esc_attr( $title ) . '"><meta property="og:description" content="' . esc_attr( $desc ) . '">' . ( ( $post && self::cover( $post ) ) || $hero ? '<meta property="og:image" content="' . esc_url( (string) wp_get_attachment_image_url( $post && get_post_thumbnail_id( $post ) ? (int) get_post_thumbnail_id( $post ) : $hero[0], 'large' ) ) . '">' : '' );
		$h .= '<link rel="preload" as="font" type="font/woff2" crossorigin href="' . esc_url( CVM_URL . 'assets/site/oswald.woff2' ) . '">';
		if ( 'home' === $page ) {
			$h .= '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/front/booking.css?ver=' . CVM_VERSION ) . '"><style>' . Frontend::inline_css() . '</style>';
		}
		$h .= '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/site/site.css?ver=' . CVM_VERSION ) . '">';
		$h .= '<script type="application/ld+json">' . wp_json_encode( self::schema( self::$l, ( self::$url )( self::$l, 'home', 0 ), $name, Content::text( 'lead', self::$l ), (string) Settings::get( 'property.address', '' ), (string) Settings::get( 'property.phone', '' ), (string) Settings::get( 'property.email', '' ), max( 1, (int) Settings::get( 'property.max_guests', 4 ) ), $hero ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' . ( 'articolo' === $page && $post ? '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'Article', 'headline' => self::words( $post )['title'], 'description' => $desc, 'inLanguage' => self::words( $post )['lang'], 'datePublished' => get_the_date( 'c', $post ), 'dateModified' => get_the_modified_date( 'c', $post ), 'image' => array_values( array_filter( array( get_the_post_thumbnail_url( $post, 'large' ) ) ) ), 'mainEntityOfPage' => ( self::$url )( self::$l, $page, $id ), 'author' => array( '@type' => 'Organization', 'name' => $name ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' : '' ) . ( in_array( $page, array( 'casa', 'servizi', 'contatti' ), true ) ? '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map( static fn( $q ) => array( '@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $q[1] ) ), Content::faq( self::$l ) ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script>' : '' ) . '</head><body class="p-' . esc_attr( $page ) . '">';
		$h .= $preview ? '<p class="s-preview">' . self::t( 'preview' ) . '</p>' : '';
		$logo = self::logo();
		$h   .= '<a class="s-skip" href="#main">' . self::t( 'skip' ) . '</a><header class="s-head"><a class="s-logo" href="' . self::link( 'home' ) . '">' . ( $logo ? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '">' : esc_html( $name ) ) . '</a><button type="button" class="s-burger" aria-expanded="false" aria-controls="menu" aria-label="' . self::t( 'menu' ) . '">' . Icons::get( 'menu' ) . '</button><nav id="menu">';
		$on   = array( 'articolo' => 'news', 'zona' => 'dintorni' )[ $page ] ?? $page;
		foreach ( self::MENU as $m ) {
			$h .= '<a href="' . self::link( $m ) . '"' . ( $m === $on ? ' aria-current="page"' : '' ) . '>' . self::t( $m ) . '</a>';
		}
		$h .= '<span class="s-lang">';
		foreach ( Content::LANGS as $k => $n ) {
			$h .= '<a href="' . esc_url( ( self::$url )( $k, $page, $id ) ) . '" hreflang="' . esc_attr( $k ) . '" lang="' . esc_attr( $k ) . '" aria-label="' . esc_attr( $n ) . '"' . ( $k === self::$l ? ' aria-current="true"' : '' ) . '>' . esc_html( strtoupper( $k ) ) . '</a>';
		}
		return $h . '</span></nav><a class="s-btn" href="' . self::link( 'home' ) . '#prenota">' . self::t( 'book' ) . '</a></header>';
	}

	private static function logo(): string {
		$id = (int) get_theme_mod( 'custom_logo' );
		return $id ? (string) wp_get_attachment_image_url( $id, 'full' ) : '';
	}

	/* ---------- Pagine ---------- */

	private static function home(): string {
		$h = self::hero();
		$w = Content::photos( 'welcome' );
		$h .= '<section class="s-welcome"><div class="s-card" data-in="left">' . self::title( self::c( 'welcome' ) ) . self::paras( 'welcome_text' ) . '<a class="s-more" href="' . self::link( 'casa' ) . '">' . self::t( 'discover' ) . Icons::get( 'right' ) . '</a></div><div class="s-pic" data-in="right">' . ( $w ? Images::tag( $w[0], '(min-width: 900px) 60vw, 100vw', self::UI['casa'][0] ) : '' ) . '</div><ul class="s-count" data-in="up">';
		foreach ( array( array( 'area', 96, 'sqm' ), array( 'people', max( 1, (int) Settings::get( 'property.max_guests', 4 ) ), 'beds' ), array( 'bed', 2, 'rooms' ), array( 'bath', 1, 'baths' ) ) as [ $i, $n, $k ] ) {
			$h .= '<li>' . Icons::get( $i ) . '<strong data-count="' . (int) $n . '">' . (int) $n . '</strong><span>' . self::t( $k ) . '</span></li>';
		}
		$h .= '</ul></section>';
		$h .= '<section class="s-house">' . self::title( self::c( 'house' ) ) . '<p class="s-sub">' . self::c( 'house_text' ) . '</p>' . self::rooms() . '</section>';
		$h .= self::services() . self::gallery( 6 ) . self::around() . self::events( 6 ) . self::latest( 6 );
		$h .= '<section id="prenota" class="s-book">' . self::title( self::c( 'book' ) ) . '<p class="s-sub">' . self::c( 'book_text' ) . '</p>' . Frontend::container( 'booking', self::$l, Frontend::config( 'booking', self::$l, array( 'lang' => self::$l, 'title' => '0' ) ) ) . '</section>';
		return $h . self::brief() . self::know();
	}

	private static function hero(): string {
		$h = '<section class="s-hero" data-slides="6500" aria-label="' . esc_attr( Content::text( 'hero', self::$l ) ) . '"><div class="s-slides">';
		$p = Content::photos( 'hero' );
		foreach ( $p as $i => $id ) {
			$h .= '<div class="s-slide' . ( 0 === $i ? ' on' : '' ) . '">' . Images::tag( $id, '100vw', '', 0 === $i ) . '</div>';
		}
		$max = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$h  .= '</div><div class="s-hero-in"><h1>' . self::c( 'hero' ) . '</h1><p>' . self::c( 'lead' ) . '</p><form class="s-search" method="get" action="' . esc_url( (string) strtok( ( self::$url )( self::$l, 'home', 0 ), '?' ) ) . '#prenota">';
		wp_parse_str( (string) wp_parse_url( ( self::$url )( self::$l, 'home', 0 ), PHP_URL_QUERY ), $args );
		foreach ( $args as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( (string) $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		$h .= '<label>' . self::t( 'arrival' ) . '<input type="date" name="cvm_from" min="' . esc_attr( Util::today() ) . '" required></label><label>' . self::t( 'leave' ) . '<input type="date" name="cvm_to" min="' . esc_attr( Util::add_days( Util::today(), 1 ) ) . '" required></label><label>' . self::t( 'guests' ) . '<select name="cvm_adults">';
		for ( $i = 1; $i <= $max; $i++ ) {
			$h .= '<option' . ( min( 2, $max ) === $i ? ' selected' : '' ) . '>' . $i . '</option>';
		}
		$h    .= '</select></label><button class="s-btn">' . self::t( 'check' ) . '</button></form>';
		$price = self::from_price();
		if ( $price > 0 ) {
			$n  = (int) ceil( $price );
			$h .= '<p class="s-price">' . esc_html( 'en' === self::$l ? "From €{$n} a night for two, plus cleaning and tourist tax" : "Da {$n} € a notte in due, più pulizie e tassa di soggiorno" ) . '</p>';
		}
		$h .= '</div>';
		if ( count( $p ) > 1 ) {
			$h .= self::arrows() . '<div class="s-dots">';
			foreach ( $p as $i => $id ) {
				$h .= '<button type="button" data-go="' . (int) $i . '" aria-label="' . self::t( 'photos' ) . ' ' . ( $i + 1 ) . '"' . ( 0 === $i ? ' aria-current="true"' : '' ) . '></button>';
			}
			$h .= '<button type="button" class="s-pause" aria-pressed="false" aria-label="' . self::t( 'pause' ) . '">' . Icons::get( 'pause' ) . Icons::get( 'play' ) . '</button></div>';
		}
		return $h . '</section>';
	}

	private static function arrows(): string {
		return '<button type="button" class="s-arr s-prev" aria-label="' . self::t( 'prev' ) . '">' . Icons::get( 'left' ) . '</button><button type="button" class="s-arr s-next" aria-label="' . self::t( 'next' ) . '">' . Icons::get( 'right' ) . '</button>';
	}

	/** Le stanze a slide: scheda bianca sopra la foto, come nel sito attuale. */
	private static function rooms(): string {
		$n = count( Content::ROOMS );
		$h = '<div class="s-rooms" data-slides="0"><div class="s-slides">';
		foreach ( Content::ROOMS as $i => $r ) {
			$p  = Content::photos( $r );
			$h .= '<article class="s-slide s-room' . ( 0 === $i ? ' on' : '' ) . '"><div class="s-room-pic">' . ( $p ? Images::tag( $p[0], '(min-width: 900px) 60vw, 100vw', Content::text( $r, self::$l ) ) : '' ) . '</div><div class="s-room-card"><p class="s-num">' . ( $i + 1 ) . '<span> / ' . $n . '</span></p><h3>' . self::c( $r ) . '</h3><p>' . self::c( $r . '_t' ) . '</p><a class="s-more" href="' . self::link( 'casa' ) . '#' . esc_attr( $r ) . '">' . self::t( 'more' ) . Icons::get( 'right' ) . '</a></div></article>';
		}
		return $h . '</div>' . self::arrows() . '</div>';
	}

	private static function services(): string {
		$h = '<section class="s-services">' . self::title( self::c( 'services' ) ) . '<ul>';
		foreach ( self::rows( 'services_t', 2 ) as [ $i, $n ] ) {
			$h .= '<li data-in="up">' . Icons::get( $i ) . '<span>' . esc_html( $n ) . '</span></li>';
		}
		return $h . '</ul></section>';
	}

	private static function gallery( int $show ): string {
		$p = Content::photos( 'gallery' );
		if ( ! $p ) {
			return '';
		}
		$h = '<section class="s-gal">' . self::title( self::c( 'gallery' ) ) . '<div class="s-mosaic" data-set>';
		foreach ( $p as $i => $id ) {
			$h .= '<button type="button" data-photo="' . esc_url( Images::big( $id ) ) . '" aria-label="' . self::t( 'photos' ) . ' ' . ( $i + 1 ) . '"' . ( $i >= $show ? ' hidden' : ' data-in="up"' ) . '>' . ( $i < $show ? Images::tag( $id, 0 === $i ? '(min-width: 900px) 60vw, 100vw' : '(min-width: 900px) 33vw, 50vw' ) : '' ) . '</button>';
		}
		return $h . '</div><p class="s-center"><button type="button" class="s-btn s-line" data-open-gal>' . self::t( 'all' ) . ' (' . count( $p ) . ')</button></p></section>';
	}

	private static function around(): string {
		$h = '<section class="s-around">' . self::title( self::c( 'around' ) ) . '<div class="s-four">';
		foreach ( array_keys( Content::AREA ) as $i => $k ) {
			$p  = Content::photos( $k );
			$h .= '<a class="s-place" data-in="up" href="' . self::link( 'zona', $i ) . '">' . ( $p ? Images::tag( $p[0], '(min-width: 900px) 25vw, 50vw' ) : '' ) . '<span class="s-place-in">' . Icons::get( Content::AREA[ $k ][1] ) . '<strong>' . self::c( $k ) . '</strong><span>' . self::c( $k . '_t' ) . '</span></span></a>';
		}
		return $h . '</div></section>';
	}

	/** Eventi approvati nel radar. 0 = tutti, per la pagina. */
	private static function events( int $max ): string {
		$list = array_values( array_filter( Events::between( Util::today(), Util::add_days( Util::today(), 370 ) ), static fn( $e ) => 'festivo' !== $e['category'] ) );
		usort( $list, static fn( $a, $b ) => $a['start_date'] <=> $b['start_date'] );
		if ( ! $list ) {
			return $max ? '' : '<section class="s-events"><p class="s-sub">' . self::t( 'none_ev' ) . '</p></section>';
		}
		$cat = array( 'concerto' => 'mask', 'festival' => 'mask', 'rievocazione' => 'tower', 'fiera' => 'fork', 'sagra' => 'fork', 'sport' => 'people' );
		$h   = '<section class="s-events">' . ( $max ? self::title( self::c( 'events' ) ) : '' ) . ( $max ? '<div class="s-strip-wrap"><div class="s-strip" data-strip>' : '<div class="s-grid">' );
		foreach ( $max ? array_slice( $list, 0, $max ) : $list as $e ) {
			$ts = (int) strtotime( $e['start_date'] . ' 12:00 UTC' );
			$u  = esc_url( (string) $e['source_url'], array( 'https', 'http' ) );
			$h .= '<article class="s-event" data-in="up"><p class="s-date"><strong>' . esc_html( gmdate( 'j', $ts ) ) . '</strong><span>' . esc_html( 'it' === self::$l ? wp_date( 'M', $ts ) : gmdate( 'M', $ts ) ) . '</span></p><div>' . Icons::get( $cat[ $e['category'] ] ?? 'pin' ) . '<h3>' . esc_html( (string) $e['name'] ) . '</h3><p>' . esc_html( self::dates( (string) $e['start_date'], (string) $e['end_date'], self::$l ) . ( '' !== (string) $e['location'] ? ', ' . $e['location'] : '' ) ) . '</p>' . ( $u ? '<a class="s-more" href="' . $u . '" target="_blank" rel="noopener">' . self::t( 'info' ) . Icons::get( 'right' ) . '</a>' : '' ) . '</div></article>';
		}
		return $h . '</div>' . ( $max ? self::arrows() . '</div><p class="s-center"><a class="s-btn s-line" href="' . self::link( 'eventi' ) . '">' . self::t( 'all_ev' ) . '</a></p>' : '' ) . '</section>';
	}

	/** In prima pagina: prima gli articoli del generatore ancora attuali, poi le guide. Mai cronache vecchie. */
	private static function latest( int $max ): string {
		$pick = array();
		foreach ( get_posts( array( 'numberposts' => 120, 'post_status' => 'publish', 'has_password' => false ) ) as $p ) {
			$m    = get_post_meta( $p->ID, Articles::META, true );
			$slug = wp_get_post_categories( $p->ID, array( 'fields' => 'slugs' ) );
			$dated = array_filter( (array) $slug, static fn( $x ) => (bool) preg_match( '/^(news|eventi)/', $x ) );
			if ( is_array( $m ) ) {
				if ( '' !== (string) ( $m['until'] ?? '' ) && $m['until'] < Util::today() ) {
					continue;
				}
				$rank = 0;
			} elseif ( $dated && substr( $p->post_date, 0, 10 ) < Util::add_days( Util::today(), -45 ) ) {
				continue;
			} else {
				$rank = 1;
			}
			$pick[] = array( $rank, $p );
		}
		usort( $pick, static fn( $a, $b ) => array( $a[0], $b[1]->post_date ) <=> array( $b[0], $a[1]->post_date ) );
		if ( ! $pick ) {
			return '';
		}
		$h = '<section class="s-news">' . self::title( self::c( 'news' ) ) . '<div class="s-strip-wrap"><div class="s-strip" data-strip>';
		foreach ( array_slice( $pick, 0, $max ) as $x ) {
			$h .= self::teaser( $x[1] );
		}
		return $h . '</div>' . self::arrows() . '</div><p class="s-center"><a class="s-btn s-line" href="' . self::link( 'news' ) . '">' . self::t( 'all_news' ) . '</a></p></section>';
	}

	/** Copertina di un articolo. Un logo o una miniatura ingranditi stanno male: al loro posto una foto di Volterra. */
	private static function cover( \WP_Post $p ): int {
		$id = (int) get_post_thumbnail_id( $p );
		if ( ! $id ) {
			return 0;
		}
		$m = wp_get_attachment_metadata( $id );
		if ( ! is_array( $m ) || empty( $m['width'] ) || (int) $m['width'] >= 600 ) {
			return $id;
		}
		$alt = array_merge( Content::photos( 'luoghi' ), Content::photos( 'cultura' ), Content::photos( 'musei' ), array_slice( Content::photos( 'hero' ), 0, 1 ) );
		return $alt ? $alt[ $p->ID % count( $alt ) ] : $id;
	}

	private static function teaser( \WP_Post $p ): string {
		$img = self::cover( $p );
		$w   = self::words( $p );
		$txt = self::summary( $p );
		$cat = get_the_category( $p->ID );
		return '<article class="s-post" data-in="up"><a href="' . self::link( 'articolo', $p->ID ) . '"><span class="s-post-pic">' . ( $img ? wp_get_attachment_image( $img, 'medium_large', false, array( 'alt' => '', 'loading' => 'lazy' ) ) : Icons::get( 'tower' ) ) . '</span><span class="s-post-in"><small>' . esc_html( self::day( substr( $p->post_date, 0, 10 ) ) . ( $cat && 'it' === self::$l ? ', ' . $cat[0]->name : '' ) ) . '</small><strong lang="' . $w['lang'] . '">' . esc_html( $w['title'] ) . '</strong><span lang="' . $w['lang'] . '">' . esc_html( $txt ) . '</span><em>' . self::t( 'read' ) . Icons::get( 'right' ) . '</em></span></a></article>';
	}

	private static function news( int $pg ): string {
		$q = new \WP_Query( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 9, 'paged' => $pg, 'has_password' => false, 'ignore_sticky_posts' => true ) );
		if ( ! $q->posts ) {
			return '<section class="s-news"><p class="s-sub">' . self::t( 'none_nw' ) . '</p></section>';
		}
		$h = '<section class="s-news"><div class="s-grid">' . implode( '', array_map( array( self::class, 'teaser' ), $q->posts ) ) . '</div><p class="s-center s-pages">';
		$h .= $pg > 1 ? '<a class="s-btn s-line" href="' . self::link( 'news', $pg - 1 ) . '">' . self::t( 'newer' ) . '</a> ' : '';
		$h .= $pg < $q->max_num_pages ? '<a class="s-btn s-line" href="' . self::link( 'news', $pg + 1 ) . '">' . self::t( 'older' ) . '</a>' : '';
		return $h . '</p></section>';
	}

	/** Collegamento scritto in un testo: se porta a una pagina del sito nuovo, va a quella e nella lingua di chi legge. */
	private static function inside( string $u ): string {
		$h = (string) wp_parse_url( $u, PHP_URL_HOST );
		if ( str_contains( $u, '?' ) || str_starts_with( $u, '#' ) || preg_match( '/^[a-z]+:(?!\/\/)/i', $u ) || ( '' !== $h && preg_replace( '/^www\./', '', $h ) !== preg_replace( '/^www\./', '', (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_HOST ) ) ) ) {
			return $u;
		}
		$m = Routes::match( $u );
		if ( ! $m ) {
			return $u;
		}
		if ( isset( $m['to'] ) ) {
			$frag = (string) wp_parse_url( $m['to'], PHP_URL_FRAGMENT );
			$m    = Routes::match( $m['to'] );
			return $m ? ( self::$url )( self::$l, $m['page'], $m['id'] ) . ( '' !== $frag ? '#' . $frag : '' ) : $u;
		}
		$frag = (string) wp_parse_url( $u, PHP_URL_FRAGMENT );
		return ( self::$url )( self::$l, $m['page'], $m['id'] ) . ( '' !== $frag ? '#' . $frag : '' );
	}

	/** Testo scritto in WordPress, ripulito; le miniature diventano foto vere. */
	private static function prose( string $html ): string {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', strip_shortcodes( $html ) );
		$html = (string) preg_replace( '/>\s*View details\s*</i', '>' . self::t( 'more' ) . '<', wp_kses_post( wpautop( $html ) ) );
		$html = (string) preg_replace_callback(
			'/(<a\b[^>]*\bhref=")([^"]+)(")/i',
			static fn( array $m ): string => $m[1] . esc_url( self::inside( html_entity_decode( $m[2] ) ) ) . $m[3],
			$html
		);
		return (string) preg_replace_callback(
			'/<img[^>]*>/i',
			static function ( array $m ): string {
				$id = preg_match( '/wp-image-(\d+)|data-attachment-id="(\d+)"/', $m[0], $x ) ? (int) ( $x[1] ?: ( $x[2] ?? 0 ) ) : 0;
				return $id && wp_attachment_is_image( $id ) ? Images::tag( $id, '(min-width: 900px) 380px, 100vw', (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) : $m[0];
			},
			$html
		);
	}

	private static function article( \WP_Post $p ): string {
		$img = self::cover( $p );
		$w   = self::words( $p );
		$h   = '<article class="s-article"><header class="s-banner">' . ( $img ? Images::tag( $img, '100vw', '', true ) : '' ) . '<div><p>' . esc_html( self::day( substr( $p->post_date, 0, 10 ) ) ) . '</p><h1 lang="' . $w['lang'] . '">' . esc_html( $w['title'] ) . '</h1></div></header>';
		$m   = get_post_meta( $p->ID, Articles::META, true );
		$old = is_array( $m ) && '' !== (string) ( $m['until'] ?? '' ) && $m['until'] < Util::today();
		$h  .= ( $w['lang'] !== self::$l ? '<p class="s-sub">' . self::t( 'only_it' ) . '</p>' : '' ) . '<div class="s-prose" lang="' . $w['lang'] . '">' . ( $old ? '<p><strong>' . self::t( 'past' ) . '</strong></p>' : '' ) . self::stay( self::prose( $w['content'] ) ) . '</div></article>';
		$h  .= self::cta() . '<section class="s-news">' . self::title( self::t( 'others' ) ) . '<div class="s-grid">';
		foreach ( get_posts( array( 'numberposts' => 3, 'post_status' => 'publish', 'exclude' => array( $p->ID ), 'category__in' => wp_get_post_categories( $p->ID ), 'has_password' => false ) ) as $o ) {
			$h .= self::teaser( $o );
		}
		return $h . '</div></section>';
	}

	/** Condizioni, cookie e simili: solo testo. */
	private static function plain( \WP_Post $p ): string {
		$w = self::words( $p );
		return self::banner( esc_html( $w['title'] ), 'hero' ) . '<div class="s-prose" lang="' . $w['lang'] . '">' . ( 'it' === $w['lang'] && has_shortcode( $p->post_content, 'cmplz-document' ) ? do_shortcode( $p->post_content ) : self::prose( $w['content'] ) ) . '</div>';
	}

	private static function area( string $k ): string {
		$p = get_page_by_path( Content::AREA[ $k ][0] );
		$h = self::banner( self::c( $k ), $k );
		$w = $p ? self::words( $p ) : array();
		$h .= $p && 'publish' === $p->post_status ? '<div class="s-prose s-list" lang="' . $w['lang'] . '">' . self::prose( $w['content'] ) . '</div>' : '<p class="s-sub">' . self::c( $k . '_t' ) . '</p>';
		return $h . self::cta() . self::around();
	}

	private static function house(): string {
		$h = self::banner( self::t( 'casa' ), 'welcome' ) . '<section class="s-house">' . self::title( self::c( 'house' ) ) . '<p class="s-sub">' . self::c( 'house_text' ) . '</p></section>';
		foreach ( Content::ROOMS as $r ) {
			$p  = Content::photos( $r );
			$h .= '<section id="' . esc_attr( $r ) . '" class="s-detail"><div class="s-detail-pics s-p' . min( 3, count( $p ) ) . '" data-set>';
			foreach ( $p as $i => $id ) {
				$h .= '<button type="button" data-photo="' . esc_url( Images::big( $id ) ) . '" aria-label="' . esc_attr( Content::text( $r, self::$l ) ) . ', ' . self::t( 'photos' ) . ' ' . ( $i + 1 ) . '"' . ( $i > 2 ? ' hidden' : ' data-in="up"' ) . '>' . Images::tag( $id, 0 === $i ? '(min-width: 900px) 58vw, 100vw' : '(min-width: 900px) 29vw, 50vw' ) . '</button>';
			}
			$h .= '</div><div class="s-detail-text" data-in="up"><h2>' . self::c( $r ) . '</h2><p>' . self::c( $r . '_t' ) . '</p></div></section>';
		}
		return $h . self::brief() . self::services() . self::know() . self::faq() . self::cta();
	}

	private static function contact(): string {
		$addr  = (string) Settings::get( 'property.address', '' );
		$phone = (string) Settings::get( 'property.phone', '' );
		$mail  = (string) Settings::get( 'property.email', '' );
		$wa    = self::wa( $phone );
		$h     = '<section class="s-contact"><ul>';
		$h    .= $wa ? '<li data-in="up">' . Icons::get( 'chat' ) . '<strong>WhatsApp</strong><a href="' . esc_url( $wa ) . '" target="_blank" rel="noopener">' . esc_html( $phone ) . '</a></li>' : '';
		$h    .= '' !== $mail ? '<li data-in="up">' . Icons::get( 'mail' ) . '<strong>Email</strong><a href="mailto:' . esc_attr( $mail ) . '">' . esc_html( $mail ) . '</a></li>' : '';
		$h    .= '' !== $addr ? '<li data-in="up">' . Icons::get( 'pin' ) . '<strong>' . esc_html( $addr ) . '</strong><a href="' . esc_url( self::map( $addr ) ) . '" target="_blank" rel="noopener">' . self::t( 'map' ) . '</a></li>' : '';
		return $h . '</ul></section>';
	}

	/** Riquadri grandi, da toccare col pollice. @param array<int,array{0:string,1:string,2:string}> $x icona, testo, indirizzo */
	private static function quick( array $x ): string {
		$h = '<nav class="s-quick" aria-label="' . self::t( 'q_home' ) . '">';
		$ev = array( 'q_guide' => 'guest-guida', 'q_park' => 'guest-parcheggio', 'q_map' => 'guest-mappa', 'q_write' => 'guest-whatsapp' );
		foreach ( $x as [ $i, $k, $u ] ) {
			$out = ! str_starts_with( $u, untrailingslashit( (string) get_option( 'home' ) ) ) || str_ends_with( $u, '.pdf' );
			$h  .= '<a href="' . esc_url( $u ) . '"' . ( isset( $ev[ $k ] ) ? ' data-ev="' . $ev[ $k ] . '"' : '' ) . ( $out ? ' target="_blank" rel="noopener"' : '' ) . '>' . Icons::get( $i ) . '<span>' . self::t( $k ) . '</span></a>';
		}
		return $h . '</nav>';
	}

	/** Pagina del QR stampato in casa: niente dati riservati, si apre senza accesso. */
	private static function inhouse(): string {
		$up  = wp_get_upload_dir();
		$pdf = static fn( string $f ): string => is_file( $up['basedir'] . '/2026/02/' . $f ) ? $up['baseurl'] . '/2026/02/' . $f : '';
		$art = static function ( string $slug ): ?\WP_Post {
			$p = get_page_by_path( $slug, OBJECT, 'post' );
			return $p && 'publish' === $p->post_status && ! post_password_required( $p ) ? $p : null;
		};
		$park = $art( 'dove-parcheggiare-a-volterra' );
		$map  = $pdf( 'Cartina_Volterra-2024.pdf' );
		$tale = $pdf( '2017-Volterra-A4-VC-IT-EN-Web.pdf' );
		$wa   = self::wa( (string) Settings::get( 'property.phone', '' ) );
		$pic  = Content::photos( 'hero' );
		$h    = '<header class="s-banner s-inhouse">' . ( $pic ? Images::tag( $pic[0], '100vw', '', true ) : '' ) . '<div><h1>' . self::c( 'inhouse' ) . '</h1><p>' . self::c( 'inhouse_text' ) . '</p></div></header>';
		$h   .= self::quick( array_values( array_filter( array( array( 'key', 'q_guide', ( self::$url )( self::$l, 'guida', 0 ) ), $park ? array( 'car', 'q_park', ( self::$url )( self::$l, 'articolo', $park->ID ) ) : null, '' !== $map ? array( 'pin', 'q_map', $map ) : null, $wa ? array( 'chat', 'q_write', $wa ) : null ) ) ) );
		$h   .= '<section class="s-near">' . self::title( self::t( 'do' ) ) . '<div class="s-four">';
		foreach ( array( 'guest-curiosita' => '7-luoghi-curiosi-di-una-volterra-sotterranea', 'guest-consigli' => '8-consigli-su-cosa-vedere-a-volterra', 'guest-aperitivo' => '5-enoteche-dove-bere-di-qualita', 'guest-tappe' => '20-tappe-per-scoprire-volterra-in-2-giorni' ) as $ev => $slug ) {
			$p = $art( $slug );
			if ( $p ) {
				$img = self::cover( $p ) ?: ( Content::photos( 'cultura' )[0] ?? 0 );
				$w   = self::words( $p );
				$h  .= '<a class="s-place" data-ev="' . $ev . '" data-in="up" href="' . self::link( 'articolo', $p->ID ) . '">' . ( $img ? Images::tag( $img, '(min-width: 1080px) 25vw, 50vw' ) : '' ) . '<div class="s-place-in"><strong lang="' . $w['lang'] . '">' . esc_html( $w['title'] ) . '</strong></div></a>';
			}
		}
		$h .= '</div><p class="s-center s-pages"><a class="s-btn s-line" data-ev="guest-scoprire" href="' . self::link( 'dintorni' ) . '">' . self::t( 'dintorni' ) . '</a>' . ( '' !== $tale ? '<a class="s-btn s-line" data-ev="guest-storia" href="' . esc_url( $tale ) . '" target="_blank" rel="noopener">' . self::t( 'q_story' ) . '</a>' : '' ) . '</p></section>';
		return $h . '<div data-ev-in="guest-eventi">' . self::events( 6 ) . '</div>' . self::gift() . self::contact();
	}

	private static function gift(): string {
		$code  = strtoupper( trim( Content::text( 'gift_code', self::$l ) ) );
		$promo = '' !== $code ? \CVM\Direct\Quote::find_promo( $code ) : null;
		if ( ! $promo || ( '' !== (string) $promo['valid_until'] && $promo['valid_until'] < Util::today() ) ) {
			return ''; // Mai promettere uno sconto che al pagamento non c'è.
		}
		$off = 'percent' === $promo['type'] ? rtrim( rtrim( number_format( (float) $promo['value'], 1, ',', '' ), '0' ), ',' ) . '%' : Util::money( (float) $promo['value'] );
		$pic = Content::photos( 'soggiorno' );
		$h   = '<section class="s-gift"><div class="s-gift-in">' . self::title( self::c( 'gift' ) ) . '<p class="s-sub">' . self::c( 'gift_text' ) . '</p><div class="s-ticket" data-in="up">' . ( $pic ? Images::tag( $pic[0], '(min-width: 760px) 420px, 100vw' ) : '' ) . '<div><p class="s-off"><strong>−' . esc_html( $off ) . '</strong> ' . self::t( 'off' ) . '</p><p class="s-code">' . esc_html( $code ) . '</p><p class="s-ticket-go"><a class="s-btn" data-ev="guest-booking-open" href="' . esc_url( ( self::$url )( self::$l, 'home', 0 ) . '?cvm_promo=' . rawurlencode( $code ) . '#prenota' ) . '">' . self::t( 'dates' ) . '</a><button type="button" class="s-btn s-line" data-ev="guest-codice" data-copy="' . esc_attr( $code ) . '" data-done="' . self::t( 'copied' ) . '">' . self::t( 'copy' ) . '</button></p><small>' . self::t( 'off_n' ) . '</small></div></div><ul>';
		foreach ( self::rows( 'gift_list', 3 ) as [ $i, $t, $x ] ) {
			$h .= '<li data-in="up">' . Icons::get( $i ) . '<div><strong>' . esc_html( $t ) . '</strong><p>' . esc_html( $x ) . '</p></div></li>';
		}
		return $h . '</ul></div></section>';
	}

	/** Il vecchio indirizzo della guida: quella vera è privata e arriva a ogni ospite. */
	private static function personal(): string {
		$pic = Content::photos( 'cucina' );
		$wa  = self::wa( (string) Settings::get( 'property.phone', '' ) );
		return '<header class="s-banner s-inhouse s-tall">' . ( $pic ? Images::tag( $pic[0], '100vw', '', true ) : '' ) . '<div><h1>' . self::t( 'guida' ) . '</h1><p>' . self::t( 'g_text' ) . '</p></div></header>' . self::quick( array_values( array_filter( array( $wa ? array( 'chat', 'q_write', $wa ) : null, array( 'tower', 'q_home', ( self::$url )( self::$l, 'ospiti', 0 ) ) ) ) ) );
	}

	private static function know(): string {
		$h = '<section class="s-know">' . self::title( self::c( 'know' ) ) . '<ul>';
		foreach ( self::rows( 'know_text', 3 ) as [ $i, $t, $x ] ) {
			$h .= '<li data-in="up">' . Icons::get( $i ) . '<div><strong>' . esc_html( $t ) . '</strong><p>' . esc_html( $x ) . '</p></div></li>';
		}
		return $h . '</ul></section>';
	}

	/** La casa in poche frasi complete: utili a chi legge, a Google e agli assistenti che rispondono con un testo. */
	private static function brief(): string {
		return '<section class="s-brief">' . self::title( self::c( 'brief' ) ) . '<div class="s-brief-in">' . self::paras( 'brief_text' ) . '</div></section>';
	}

	/** Dentro gli articoli, dopo i primi paragrafi: chi cerca notizie su Volterra scopre che c'è anche una casa. */
	private static function stay( string $html ): string {
		$en   = 'en' === self::$l;
		$n    = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$from = (int) ceil( self::from_price() );
		$box  = '<aside class="s-stay" lang="' . esc_attr( self::$l ) . '"><p><strong>' . ( $en ? 'Staying in Volterra?' : 'Dormite a Volterra?' ) . '</strong> ' . ( $en ? 'Casa Volterra is a ' : 'Casa Volterra è un ' ) . '<a href="' . self::link( 'casa' ) . '">' . esc_html( $en ? "whole apartment for {$n} in the old town" : "appartamento intero per {$n} persone nel centro storico" ) . '</a>' . ( $from ? ( $en ? ", from €{$from} a night for two" : ", da {$from} € a notte in due" ) : '' ) . '.</p><a class="s-btn" href="' . self::link( 'home' ) . '#prenota">' . ( $en ? 'See dates and prices' : 'Vedi date e prezzi' ) . '</a></aside>';
		// Mai subito dopo un titoletto in grassetto: starebbe tra il titolo e il suo testo.
		if ( preg_match_all( '#(?<!</strong>)(?<!</b>)</p>(?=\s*<(?:p|h2|h3)\b)#i', $html, $m, PREG_OFFSET_CAPTURE ) && count( $m[0] ) > 1 ) {
			$at = $m[0][1][1] + 4;
			return substr( $html, 0, $at ) . $box . substr( $html, $at );
		}
		return $html . $box;
	}

	private static function faq(): string {
		$h = '<section class="s-faq">' . self::title( self::t( 'faq' ) ) . '<div>';
		foreach ( Content::faq( self::$l ) as [ $q, $a ] ) {
			$h .= '<details><summary>' . esc_html( $q ) . '</summary><p>' . esc_html( $a ) . '</p></details>';
		}
		return $h . '</div></section>';
	}

	private static function cta(): string {
		$p = Content::photos( 'hero' );
		return '<section class="s-cta">' . ( $p ? Images::tag( $p[0], '100vw' ) : '' ) . '<div><h2>' . self::c( 'book' ) . '</h2><a class="s-btn" href="' . self::link( 'home' ) . '#prenota">' . self::t( 'book' ) . '</a></div></section>';
	}

	private static function banner( string $title, string $photo ): string {
		$p = Content::photos( $photo );
		return '<header class="s-banner">' . ( $p ? Images::tag( $p[0], '100vw', '', true ) : '' ) . '<div><h1>' . $title . '</h1></div></header>';
	}

	private static function foot( string $name ): string {
		$addr = (string) Settings::get( 'property.address', '' );
		$wa   = self::wa( (string) Settings::get( 'property.phone', '' ) );
		$mail = (string) Settings::get( 'property.email', '' );
		$cin  = (string) Settings::get( 'property.cin', '' );
		$h    = '<footer class="s-foot"><svg class="s-sky" viewBox="0 0 1200 120" preserveAspectRatio="xMidYMax slice" aria-hidden="true"><path d="M0 120V92h40V78h50v14h30V70l25-14 25 14v22h40V80h60v12h30V64h36v-8h6v6h6v-6h6v6h6v-6h6v36h50V74l30-16 30 16v18h34V40h-5v-8h7v5h6v-5h7v5h6v-5h7v5h6v-5h7v8h-5v-3 55h44V76h70v16h26V60h8V44h8V30h4V14h4v16h4v14h8v16h8v32h60V82h40V68l28-14 28 14v24h50V72h44v20h40V84h60v8h46V76h50v16h60v28z" fill="currentColor"/></svg><div class="s-foot-in"><p>' . esc_html( $name ) . '<br>' . esc_html( $addr ) . ( '' !== $cin ? '<br>CIN ' . esc_html( $cin ) : '' ) . '</p><p>' . ( $wa ? '<a href="' . esc_url( $wa ) . '" target="_blank" rel="noopener">' . Icons::get( 'chat' ) . 'WhatsApp</a>' : '' ) . ( '' !== $mail ? '<a href="mailto:' . esc_attr( $mail ) . '">' . Icons::get( 'mail' ) . esc_html( $mail ) . '</a>' : '' ) . ( '' !== $addr ? '<a href="' . esc_url( self::map( $addr ) ) . '" target="_blank" rel="noopener">' . Icons::get( 'pin' ) . self::t( 'map' ) . '</a>' : '' ) . '</p><p>';
		foreach ( self::MENU as $m ) {
			$h .= '<a href="' . self::link( $m ) . '">' . self::t( $m ) . '</a>';
		}
		foreach ( array( 'direct.terms_url' => array( 'Condizioni', 'Terms' ), 'direct.privacy_url' => array( 'Privacy', 'Privacy' ) ) as $k => $n ) {
			$u  = (string) Settings::get( $k, '' );
			$h .= '' !== $u ? '<a href="' . esc_url( self::inside( $u ) ) . '">' . esc_html( $n[ 'en' === self::$l ? 1 : 0 ] ) . '</a>' : '';
		}
		$pv = (string) Settings::get( 'direct.privacy_url', '' );
		$h .= Consent::link( self::$l ) . '</p></div></footer>' . Consent::banner( self::$l, '' !== $pv ? self::inside( $pv ) : '' ) . '<dialog class="s-photo"><button type="button" class="s-x" aria-label="' . self::t( 'close' ) . '">' . Icons::get( 'close' ) . '</button><img alt=""><p aria-live="polite"></p>' . self::arrows() . '</dialog>';
		return $h . '<script src="' . esc_url( CVM_URL . 'assets/front/booking.js?ver=' . CVM_VERSION ) . '"></script><script src="' . esc_url( CVM_URL . 'assets/site/site.js?ver=' . CVM_VERSION ) . '"></script></body></html>';
	}

	/* ---------- Aiuti ---------- */

	private static function wa( string $phone ): string {
		$n = (string) preg_replace( '/\D/', '', $phone );
		return '' === $n ? '' : 'https://wa.me/' . ( strlen( $n ) <= 10 ? '39' . $n : $n );
	}

	private static function map( string $addr ): string {
		return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( Settings::get( 'property.name', 'Casa Volterra' ) . ', ' . $addr );
	}

	private static function paras( string $k ): string {
		return '<p>' . implode( '</p><p>', array_map( 'esc_html', preg_split( '/\n\s*\n/', Content::text( $k, self::$l ) ) ?: array() ) ) . '</p>';
	}

	/** @return array<int,string[]> */
	private static function rows( string $k, int $n ): array {
		$out = array();
		foreach ( explode( "\n", Content::text( $k, self::$l ) ) as $line ) {
			$x = array_map( 'trim', explode( '|', $line, $n ) );
			if ( count( $x ) === $n ) {
				$out[] = $x;
			}
		}
		return $out;
	}

	private static function day( string $d ): string {
		return 'it' === self::$l ? wp_date( 'j F Y', (int) strtotime( $d . ' 12:00 UTC' ) ) : gmdate( 'j F Y', (int) strtotime( $d . ' UTC' ) );
	}

	private static function dates( string $a, string $b, string $l ): string {
		if ( 'it' === $l ) {
			return Articles::span( $a, $b );
		}
		$f = static fn( string $d ): string => gmdate( 'j F', (int) strtotime( $d . ' UTC' ) );
		return $a === $b || '' === $b ? $f( $a ) : $f( $a ) . ' to ' . $f( $b );
	}

	/** @param int[] $hero @return array<string,mixed> */
	private static function schema( string $l, string $url, string $name, string $desc, string $addr, string $phone, string $mail, int $max, array $hero ): array {
		$s    = \CVM\Guide\Store::get()['settings'];
		$zip  = preg_match( '/\b(\d{5})\b/', $addr, $m ) ? $m[1] : '';
		$imgs = array_values( array_filter( array_map( static fn( $id ) => wp_get_attachment_image_url( $id, 'large' ), array_merge( $hero, ...array_map( array( Content::class, 'photos' ), Content::ROOMS ) ) ) ) );
		return array_filter(
			array(
				'@context'     => 'https://schema.org',
				'@type'        => 'VacationRental',
				'additionalType' => 'Apartment',
				'name'         => $name,
				'url'          => $url,
				'description'  => $desc,
				'image'        => array_slice( $imgs, 0, 8 ),
				'telephone'    => $phone,
				'email'        => $mail,
				'address'      => array_filter( array( '@type' => 'PostalAddress', 'streetAddress' => trim( explode( ',', $addr )[0] ), 'postalCode' => $zip, 'addressLocality' => 'Volterra', 'addressRegion' => 'PI', 'addressCountry' => 'IT' ) ),
				'checkinTime'  => (string) Settings::get( 'property.checkin_time', '15:00' ),
				'checkoutTime' => (string) Settings::get( 'property.checkout_time', '10:00' ),
				'petsAllowed'  => (bool) Settings::get( 'direct.allow_pets', false ),
				'identifier'   => (string) Settings::get( 'property.cin', '' ),
				'geo'          => array( '@type' => 'GeoCoordinates', 'latitude' => (float) $s['lat'], 'longitude' => (float) $s['lng'] ),
				'amenityFeature' => array_map( static fn( $r ) => array( '@type' => 'LocationFeatureSpecification', 'name' => $r[1], 'value' => true ), self::rows( 'services_t', 2 ) ),
				'containsPlace' => array( '@type' => 'Accommodation', 'additionalType' => 'EntirePlace', 'bed' => array( '@type' => 'BedDetails', 'numberOfBeds' => 2, 'typeOfBed' => 'Double' ), 'numberOfBedrooms' => 2, 'numberOfBathroomsTotal' => 1, 'floorSize' => array( '@type' => 'QuantitativeValue', 'value' => 96, 'unitCode' => 'MTK' ), 'occupancy' => array( '@type' => 'QuantitativeValue', 'maxValue' => $max ) ),
			),
			static fn( $v ) => '' !== $v && array() !== $v
		);
	}
}
