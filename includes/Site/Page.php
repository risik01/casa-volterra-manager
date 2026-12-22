<?php
namespace CVM\Site;

use CVM\Direct\Availability;
use CVM\Direct\Frontend;
use CVM\Articles\Service as Articles;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** La pagina del sito nuovo, completa e senza tema: niente Elementor, niente caratteri o script da altri siti. */
final class Page {

	private const UI = array(
		'skip'    => array( 'Vai al contenuto', 'Skip to content' ),
		'house'   => array( 'La casa', 'The house' ),
		'know'    => array( 'Da sapere', 'Good to know' ),
		'where'   => array( 'Dove siamo', 'Where we are' ),
		'faq'     => array( 'Domande', 'Questions' ),
		'book'    => array( 'Prenota', 'Book' ),
		'arrival' => array( 'Arrivo', 'Arrival' ),
		'leave'   => array( 'Partenza', 'Departure' ),
		'guests'  => array( 'Ospiti', 'Guests' ),
		'check'   => array( 'Guarda se è libera', 'Check availability' ),
		'photos'  => array( 'Guarda le foto', 'See the photos' ),
		'close'   => array( 'Chiudi', 'Close' ),
		'prev'    => array( 'Foto precedente', 'Previous photo' ),
		'next'    => array( 'Foto successiva', 'Next photo' ),
		'dates'   => array( 'Scegliete le date', 'Choose your dates' ),
		'direct'  => array( 'Prenotate direttamente da noi, senza commissioni di mezzo.', 'You book directly with us, with no commission in between.' ),
		'map'     => array( 'Apri la mappa', 'Open the map' ),
		'events'  => array( 'Cosa succede in città', 'What is on in town' ),
		'info'    => array( 'Informazioni', 'Details' ),
		'write'   => array( 'Scriveteci', 'Get in touch' ),
		'preview' => array( 'Anteprima: la vedi solo tu. Il sito pubblico non è cambiato.', 'Preview: only you can see this. The public site has not changed.' ),
	);

	private static function t( string $k, string $l ): string {
		return self::UI[ $k ][ 'en' === $l ? 1 : 0 ];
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

	private static function img( int $id, string $size, string $sizes, string $alt, bool $first = false ): string {
		return wp_get_attachment_image( $id, $size, false, array( 'sizes' => $sizes, 'alt' => $alt, 'loading' => $first ? 'eager' : 'lazy', 'decoding' => 'async', 'class' => '' ) + ( $first ? array( 'fetchpriority' => 'high' ) : array() ) );
	}

	/** @param callable(string):string $url indirizzo della pagina in una lingua */
	public static function html( string $l, callable $url, bool $preview ): string {
		$c     = static fn( string $k ): string => esc_html( Content::text( $k, $l ) );
		$t     = static fn( string $k ): string => esc_html( self::t( $k, $l ) );
		$name  = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$addr  = (string) Settings::get( 'property.address', '' );
		$phone = (string) Settings::get( 'property.phone', '' );
		$mail  = (string) Settings::get( 'property.email', '' );
		$cin   = (string) Settings::get( 'property.cin', '' );
		$max   = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$desc  = Content::text( 'lead', $l );
		$title = $name . ', ' . ( 'en' === $l ? 'holiday apartment in the old town of Volterra' : 'casa vacanze nel centro storico di Volterra' );
		$hero  = Content::photos( 'hero' );
		$price = self::from_price();
		$map   = '' !== $addr ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $name . ', ' . $addr ) : '';

		$h  = '<!doctype html><html lang="' . esc_attr( $l ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . '</title><meta name="description" content="' . esc_attr( $desc ) . '">';
		$h .= $preview ? '<meta name="robots" content="noindex,nofollow">' : '<link rel="canonical" href="' . esc_url( $url( $l ) ) . '">';
		if ( ! $preview ) {
			foreach ( Content::LANGS as $k => $n ) {
				$h .= '<link rel="alternate" hreflang="' . esc_attr( $k ) . '" href="' . esc_url( $url( $k ) ) . '">';
			}
		}
		$h .= '<meta name="theme-color" content="#1f4552"><meta property="og:type" content="website"><meta property="og:title" content="' . esc_attr( $title ) . '"><meta property="og:description" content="' . esc_attr( $desc ) . '">' . ( $hero ? '<meta property="og:image" content="' . esc_url( (string) wp_get_attachment_image_url( $hero[0], 'large' ) ) . '">' : '' );
		$h .= '<link rel="preload" as="font" type="font/woff2" crossorigin href="' . esc_url( CVM_URL . 'assets/site/marcellus.woff2' ) . '">';
		$h .= '<link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/front/booking.css?ver=' . CVM_VERSION ) . '"><style>' . Frontend::inline_css() . '</style><link rel="stylesheet" href="' . esc_url( CVM_URL . 'assets/site/site.css?ver=' . CVM_VERSION ) . '">';
		$h .= '<script type="application/ld+json">' . wp_json_encode( self::schema( $l, $url( $l ), $name, $desc, $addr, $phone, $mail, $max, $hero ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . '</script></head><body>';
		$h .= $preview ? '<p class="s-preview">' . $t( 'preview' ) . '</p>' : '';
		$h .= '<a class="s-skip" href="#main">' . $t( 'skip' ) . '</a><header class="s-head"><a class="s-name" href="' . esc_url( $url( $l ) ) . '">' . esc_html( $name ) . '</a><nav aria-label="' . esc_attr( $name ) . '">';
		foreach ( array( 'casa' => 'house', 'sapere' => 'know', 'dove' => 'where', 'domande' => 'faq' ) as $id => $k ) {
			$h .= '<a href="#' . $id . '">' . $t( $k ) . '</a>';
		}
		$h .= '</nav><span class="s-lang">';
		foreach ( Content::LANGS as $k => $n ) {
			$h .= '<a href="' . esc_url( $url( $k ) ) . '" lang="' . esc_attr( $k ) . '" hreflang="' . esc_attr( $k ) . '"' . ( $k === $l ? ' aria-current="true"' : '' ) . '>' . esc_html( $n ) . '</a>';
		}
		$h .= '</span><a class="s-btn" href="#prenota">' . $t( 'book' ) . '</a></header><main id="main">';

		// Apertura: la foto ha la forma delle volte della casa.
		$h .= '<section class="s-hero"><div class="s-hero-text"><h1>' . $c( 'hero' ) . '</h1><p class="s-lead">' . $c( 'lead' ) . '</p>';
		$h .= '<form class="s-search" method="get" action="' . esc_url( strtok( $url( $l ), '?' ) ?: '' ) . '#prenota">';
		wp_parse_str( (string) wp_parse_url( $url( $l ), PHP_URL_QUERY ), $args );
		foreach ( $args as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( (string) $k ) . '" value="' . esc_attr( (string) $v ) . '">';
		}
		$h .= '<label>' . $t( 'arrival' ) . '<input type="date" name="cvm_from" min="' . esc_attr( Util::today() ) . '" required></label><label>' . $t( 'leave' ) . '<input type="date" name="cvm_to" min="' . esc_attr( Util::add_days( Util::today(), 1 ) ) . '" required></label><label>' . $t( 'guests' ) . '<select name="cvm_adults">';
		for ( $i = 1; $i <= $max; $i++ ) {
			$h .= '<option' . ( min( 2, $max ) === $i ? ' selected' : '' ) . '>' . $i . '</option>';
		}
		$h .= '</select></label><button class="s-btn">' . $t( 'check' ) . '</button></form>';
		if ( $price > 0 ) {
			$h .= '<p class="s-price">' . esc_html( 'en' === $l ? 'From €' . (int) ceil( $price ) . ' a night for two, plus cleaning and tourist tax.' : 'Da ' . (int) ceil( $price ) . ' € a notte in due, più pulizie e tassa di soggiorno.' ) . '</p>';
		}
		$h .= '</div>' . ( $hero ? '<div class="s-vault">' . self::img( $hero[0], 'large', '(min-width: 900px) 52vw, 100vw', Content::text( 'principale', $l ), true ) . '</div>' : '' ) . '</section>';

		// La casa, stanza per stanza.
		$h .= '<section id="casa" class="s-house"><div class="s-intro"><h2>' . $c( 'house' ) . '</h2><p>' . $c( 'house_text' ) . '</p></div>';
		foreach ( Content::ROOMS as $r ) {
			$p    = Content::photos( $r );
			$room = Content::text( $r, $l );
			$h   .= '<article class="s-room" data-room="' . esc_attr( $room ) . '"><div class="s-room-text"><h3>' . esc_html( $room ) . '</h3><p>' . $c( $r . '_t' ) . '</p></div>';
			if ( $p ) {
				$h .= '<div class="s-room-photos s-n' . min( 3, count( $p ) ) . '">';
				foreach ( $p as $i => $id ) {
					$h .= '<button type="button" data-photo="' . esc_url( (string) wp_get_attachment_image_url( $id, 'full' ) ) . '" aria-label="' . esc_attr( self::t( 'photos', $l ) . ': ' . $room . ', ' . ( $i + 1 ) . '/' . count( $p ) ) . '"' . ( $i > 2 ? ' hidden' : '' ) . '>' . self::img( $id, 'large', 0 === $i ? '(min-width: 900px) 44vw, 100vw' : '(min-width: 900px) 22vw, 50vw', '' ) . '</button>';
				}
				$h .= '</div>';
			}
			$h .= '</article>';
		}
		$h .= '</section><section id="sapere" class="s-know"><h2>' . $c( 'know' ) . '</h2><dl>';
		foreach ( explode( "\n", Content::text( 'know_text', $l ) ) as $line ) {
			$x  = array_map( 'trim', explode( '|', $line, 2 ) );
			$h .= '' !== $x[0] ? '<div><dt>' . esc_html( $x[0] ) . '</dt><dd>' . esc_html( $x[1] ?? '' ) . '</dd></div>' : '';
		}
		$h .= '</dl></section>';

		// Dove siamo ed eventi.
		$w  = Content::photos( 'where' );
		$h .= '<section id="dove" class="s-where">' . ( $w ? '<div class="s-wide">' . self::img( $w[0], 'full', '100vw', 'Volterra' ) . '</div>' : '' ) . '<div class="s-where-in"><div><h2>' . $c( 'where' ) . '</h2><p>' . $c( 'where_text' ) . '</p>' . ( '' !== $addr ? '<p><strong>' . esc_html( $addr ) . '</strong><br><a href="' . esc_url( $map ) . '" target="_blank" rel="noopener">' . $t( 'map' ) . '</a></p>' : '' ) . '</div>';
		$ev = array_slice( Events::between( Util::today(), Util::add_days( Util::today(), 200 ) ), 0, 4 );
		if ( $ev ) {
			$h .= '<div class="s-events"><h3>' . $t( 'events' ) . '</h3><ul>';
			foreach ( $ev as $e ) {
				$u  = esc_url( (string) $e['source_url'], array( 'https', 'http' ) );
				$h .= '<li><span>' . esc_html( self::dates( (string) $e['start_date'], (string) $e['end_date'], $l ) ) . '</span> ' . ( $u ? '<a href="' . $u . '" target="_blank" rel="noopener">' . esc_html( (string) $e['name'] ) . '</a>' : esc_html( (string) $e['name'] ) ) . '</li>';
			}
			$h .= '</ul></div>';
		}
		$h .= '</div></section>';

		$h .= '<section id="prenota" class="s-book"><h2>' . $t( 'dates' ) . '</h2><p>' . $t( 'direct' ) . '</p>' . Frontend::container( 'booking', $l, Frontend::config( 'booking', $l, array( 'lang' => $l, 'title' => '0' ) ) ) . '</section>';
		$h .= '<section id="domande" class="s-faq"><h2>' . $t( 'faq' ) . '</h2><div>';
		foreach ( Content::faq( $l ) as [ $q, $a ] ) {
			$h .= '<details><summary>' . esc_html( $q ) . '</summary><p>' . esc_html( $a ) . '</p></details>';
		}
		$h .= '</div></section></main><footer class="s-foot"><div><p class="s-name">' . esc_html( $name ) . '</p><p>' . esc_html( $addr ) . ( '' !== $cin ? '<br>CIN ' . esc_html( $cin ) : '' ) . '</p></div><div><h2>' . $t( 'write' ) . '</h2><p>';
		$wa = preg_replace( '/\D/', '', $phone );
		$h .= ( $wa ? '<a href="https://wa.me/' . esc_attr( strlen( $wa ) <= 10 ? '39' . $wa : $wa ) . '" target="_blank" rel="noopener">WhatsApp ' . esc_html( $phone ) . '</a><br>' : '' ) . ( '' !== $mail ? '<a href="mailto:' . esc_attr( antispambot( $mail ) ) . '">' . esc_html( antispambot( $mail ) ) . '</a>' : '' ) . '</p></div><p class="s-legal">';
		foreach ( array( 'direct.terms_url' => array( 'Condizioni', 'Terms' ), 'direct.privacy_url' => array( 'Privacy', 'Privacy' ) ) as $k => $n ) {
			$u  = (string) Settings::get( $k, '' );
			$h .= '' !== $u ? '<a href="' . esc_url( $u ) . '">' . esc_html( $n[ 'en' === $l ? 1 : 0 ] ) . '</a> ' : '';
		}
		$h .= '</p></footer><dialog class="s-photo" aria-label="' . esc_attr( self::t( 'photos', $l ) ) . '"><button type="button" class="s-x">' . $t( 'close' ) . '</button><img alt=""><p aria-live="polite"></p><button type="button" class="s-prev" aria-label="' . esc_attr( self::t( 'prev', $l ) ) . '">‹</button><button type="button" class="s-next" aria-label="' . esc_attr( self::t( 'next', $l ) ) . '">›</button></dialog>';
		return $h . '<script src="' . esc_url( CVM_URL . 'assets/front/booking.js?ver=' . CVM_VERSION ) . '"></script><script src="' . esc_url( CVM_URL . 'assets/site/site.js?ver=' . CVM_VERSION ) . '"></script></body></html>';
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
		$zip  = preg_match( '/\b(\d{5})\b/', $addr, $m ) ? $m[1] : '';
		$imgs = array_values( array_filter( array_map( static fn( $id ) => wp_get_attachment_image_url( $id, 'large' ), array_merge( $hero, ...array_map( array( Content::class, 'photos' ), Content::ROOMS ) ) ) ) );
		return array_filter(
			array(
				'@context'     => 'https://schema.org',
				'@type'        => 'LodgingBusiness',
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
				'containsPlace' => array( '@type' => 'Accommodation', 'numberOfBedrooms' => 2, 'numberOfBathroomsTotal' => 1, 'floorSize' => array( '@type' => 'QuantitativeValue', 'value' => 96, 'unitCode' => 'MTK' ), 'occupancy' => array( '@type' => 'QuantitativeValue', 'maxValue' => $max ) ),
			),
			static fn( $v ) => '' !== $v && array() !== $v
		);
	}
}
