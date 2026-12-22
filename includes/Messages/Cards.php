<?php
namespace CVM\Messages;

use CVM\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Le schede dell'assistente: ciò che deve sapere e come deve scrivere, divise per argomento.
 * Quello che il sito sa già (orari, tassa, regole, guida, prenotazione) non sta qui: vedi Assistant::facts().
 */
final class Cards {

	public const OPTION = 'cvm_ai_cards';
	public const GAPS   = 'cvm_ai_gaps';
	public const GROUPS = array(
		'style' => 'Come scrive e quando risponde',
		'house' => 'La casa',
		'stay'  => 'Arrivo, soggiorno e partenza',
		'area'  => 'Volterra e dintorni',
	);
	private const MAX_BODY = 4000;
	private const MAX_ALL  = 40000;

	/** Punto di partenza, uguale per ogni casa. @return array<int,array<string,mixed>> */
	public static function defaults(): array {
		return array(
			array( 'id' => 'tono', 'group' => 'style', 'title' => 'Tono', 'active' => true, 'body' => "Cordiale, naturale e sintetico, come una persona e non come un servizio clienti.\nA domanda semplice, risposta semplice.\nNon salutare di nuovo a ogni messaggio e non firmare.\nEmoji pochi, e solo se li usa anche l'ospite." ),
			array( 'id' => 'quando', 'group' => 'style', 'title' => 'Quando non rispondere', 'active' => true, 'body' => "A un semplice ok, grazie, perfetto o emoji non si risponde.\nSe dopo il grazie c'è una domanda o un problema, si risponde a quello.\nQuando scrivono che sono entrati o che sono partiti, basta una frase di benvenuto o di saluto, se non è già stata mandata." ),
			array( 'id' => 'problemi', 'group' => 'style', 'title' => 'Problemi e reclami', 'active' => true, 'body' => "Riconosci il disagio, senza difenderti e senza dare la colpa all'ospite.\nChiedi con precisione che cosa succede e, se aiuta, una foto.\nProponi solo tentativi semplici e sicuri: niente quadri elettrici, caldaia, smontaggi o serrature forzate.\nNon promettere tempi di intervento." ),
		);
	}

	/** @return array<int,array<string,mixed>> */
	public static function all(): array {
		$o = get_option( self::OPTION, null );
		return is_array( $o ) ? $o : self::defaults();
	}

	/** Schede accese di un gruppo, come titolo => testo. @return array<string,string> */
	public static function active( bool $style ): array {
		$out = array();
		foreach ( self::all() as $c ) {
			if ( ! empty( $c['active'] ) && '' !== $c['body'] && $style === ( 'style' === $c['group'] ) ) {
				$out[ $c['title'] ] = trim( ( $out[ $c['title'] ] ?? '' ) . "\n" . $c['body'] );
			}
		}
		return $out;
	}

	/**
	 * @param mixed $in
	 * @return array<int,array<string,mixed>>
	 */
	public static function save( $in ): array {
		$out  = array();
		$seen = array();
		$len  = 0;
		foreach ( array_slice( is_array( $in ) ? $in : array(), 0, 60 ) as $c ) {
			$c     = (array) $c;
			$title = mb_substr( sanitize_text_field( is_scalar( $c['title'] ?? '' ) ? (string) $c['title'] : '' ), 0, 80 );
			$body  = trim( sanitize_textarea_field( is_scalar( $c['body'] ?? '' ) ? (string) $c['body'] : '' ) );
			if ( '' === $title && '' === $body ) {
				continue;
			}
			if ( '' === $title ) {
				throw new \InvalidArgumentException( 'Ogni scheda ha bisogno di un titolo.' );
			}
			if ( mb_strlen( $body ) > self::MAX_BODY ) {
				throw new \InvalidArgumentException( "La scheda \"{$title}\" è troppo lunga: dividila in due." );
			}
			foreach ( array( 'lockbox_code', 'wifi_password' ) as $k ) {
				$x = Secrets::get( $k );
				if ( '' !== $x && str_contains( $title . "\n" . $body, $x ) ) {
					throw new \InvalidArgumentException( "La scheda \"{$title}\" contiene un codice o una password: toglili, l'ospite li trova nella sua guida." );
				}
			}
			$id = sanitize_key( (string) ( $c['id'] ?? '' ) );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = 'c' . strtolower( wp_generate_password( 8, false ) );
			}
			$seen[ $id ] = true;
			$len        += mb_strlen( $body );
			$out[]       = array( 'id' => $id, 'group' => isset( self::GROUPS[ $c['group'] ?? '' ] ) ? $c['group'] : 'house', 'title' => $title, 'body' => $body, 'active' => ! empty( $c['active'] ) );
		}
		if ( $len > self::MAX_ALL ) {
			throw new \InvalidArgumentException( 'Le schede sono troppo lunghe tutte insieme: togli i doppioni.' );
		}
		update_option( self::OPTION, $out, false );
		return $out;
	}

	/** Che cosa mancava per rispondere: serve a scrivere la scheda giusta. */
	public static function gap( string $what ): void {
		$what = mb_substr( sanitize_text_field( $what ), 0, 120 );
		if ( '' === $what ) {
			return;
		}
		$g = array_diff( (array) get_option( self::GAPS, array() ), array( $what ) );
		array_unshift( $g, $what );
		update_option( self::GAPS, array_slice( array_values( $g ), 0, 12 ), false );
	}
}
