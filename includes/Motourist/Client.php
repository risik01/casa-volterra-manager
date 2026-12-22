<?php
namespace CVM\Motourist;

use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Web service di Motourist/Unicom (statistiche e imposta di soggiorno), protocollo 1.0. Trasporto sostituibile con "cvm_motourist_transport". */
final class Client {

	public static function configured(): bool {
		return '' !== (string) Settings::get( 'motourist.url', '' ) && '' !== (string) Settings::get( 'motourist.channel', '' ) && '' !== (string) Settings::get( 'motourist.structure', '' ) && Secrets::has( 'motourist_channel' ) && Secrets::has( 'motourist_structure' );
	}

	public static function wrap( string $action, string $attrs, string $inner ): string {
		$x   = static fn( string $v ): string => htmlspecialchars( $v, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$id  = (string) Settings::get( 'motourist.structure', '' );
		$src = static fn( string $t, string $i, string $p ): string => '<Source><RequestorID Type="' . $t . '" ID="' . $x( $i ) . '" MessagePassword="' . $x( $p ) . '"/></Source>';
		return '<?xml version="1.0" encoding="UTF-8"?><MTO_SchedineRQ Version="1.0" PrimaryLangID="it"><POS>' . $src( '4', (string) Settings::get( 'motourist.channel', '' ), Secrets::get( 'motourist_channel' ) ) . $src( '10', $id, Secrets::get( 'motourist_structure' ) ) . '</POS><' . $action . ' CodiceEsercizio="' . $x( $id ) . '"' . $attrs . '>' . $inner . '</' . $action . '></MTO_SchedineRQ>';
	}

	public function call( string $action, string $inner, string $attrs = '' ): \SimpleXMLElement {
		if ( ! self::configured() ) {
			throw new \RuntimeException( 'Mancano le credenziali di Motourist.' );
		}
		$send = apply_filters( 'cvm_motourist_transport', array( self::class, 'wp_transport' ) );
		[ $status, $text ] = $send( (string) Settings::get( 'motourist.url', '' ), self::wrap( $action, $attrs, $inner ) );
		$text = (string) preg_replace( '/\sxsi:schemaLocation="[^"]*"/', '', $text ); // Il servizio usa il prefisso senza dichiararlo.
		$prev = libxml_use_internal_errors( true );
		$doc  = str_contains( $text, '<!DOCTYPE' ) ? false : simplexml_load_string( $text, \SimpleXMLElement::class, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( 200 !== $status && 422 !== $status || ! $doc || 'MTO_SchedineRS' !== $doc->getName() ) {
			throw new \RuntimeException( "Motourist non risponde come previsto (HTTP {$status})." );
		}
		return $doc;
	}

	/** @return array{0:int,1:string} */
	public static function wp_transport( string $url, string $body ): array {
		$r = wp_remote_post( $url, array( 'timeout' => 30, 'redirection' => 0, 'body' => $body, 'headers' => array( 'Content-Type' => 'text/xml; charset="utf-8"' ) ) );
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'Motourist non raggiungibile: ' . $r->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	/** Errori della risposta, codice => testo. @return array<string,string> */
	public static function errors( \SimpleXMLElement $d ): array {
		$out = array();
		foreach ( $d->xpath( '//Errors/Error' ) ?: array() as $e ) {
			$t = trim( (string) $e );
			$out[ (string) $e['Code'] ] = mb_substr( '' !== $t ? $t : ( (string) $e['ShortText'] ?: (string) $e['Type'] ), 0, 250 );
		}
		return $out;
	}

	private static function search( string $criterion ): string {
		return '<RequestSegment><SearchCriteria><Criterion>' . $criterion . '</Criterion></SearchCriteria></RequestSegment>';
	}

	/** Regole dell'imposta di un comune: codice => descrizione. @return array<string,string> */
	public function rules( string $town ): array {
		$d = $this->call( 'RequestSegments', self::search( '<ImpostaSoggiorno Comune="' . $town . '"/>' ) );
		$e = self::errors( $d );
		if ( $e && ! isset( $e['902'] ) ) {
			throw new \RuntimeException( 'Motourist: ' . implode( ' · ', $e ) );
		}
		$out = array();
		foreach ( $d->xpath( '//Regola' ) ?: array() as $r ) {
			$out[ (string) $r->CodiceImpostaSoggiorno ] = html_entity_decode( trim( $r->Label . ' ' . $r->Valore ), ENT_QUOTES, 'UTF-8' );
		}
		return $out;
	}

	/**
	 * Mese intero senza ospiti o chiuso: InserimentoEvento, AggiornamentoEvento, EliminazioneEvento.
	 *
	 * @return array{state:string,errors:array<string,string>}
	 */
	public function month( string $action, int $year, int $month, string $type = '' ): array {
		$d = $this->call( $action, '<Evento' . ( $type ? ' Tipo="' . $type . '"' : '' ) . sprintf( ' Anno="%d" Mese="%02d"/>', $year, $month ) );
		$e = $d->xpath( '//Evento[@Stato]' ) ?: array();
		return array( 'state' => $e ? (string) $e[0]['Stato'] : '', 'errors' => self::errors( $d ) );
	}

	/** Mesi dichiarati in un anno: mese => tipo e data. @return array<string,string> */
	public function months( int $year ): array {
		$d = $this->call( 'RequestSegments', self::search( '<Eventi Anno="' . $year . '"/>' ) );
		$e = self::errors( $d );
		if ( $e && ! isset( $e['902'] ) ) {
			throw new \RuntimeException( 'Motourist: ' . implode( ' · ', $e ) );
		}
		$out = array();
		foreach ( $d->xpath( '//Evento' ) ?: array() as $v ) {
			$out[ (string) $v['Mese'] ] = $v['Tipo'] . ' ' . $v['DataDichiarazione'];
		}
		return $out;
	}

	/** Arrivi, partenze e presenze contati dal Comune, al massimo 31 giorni. @return array{arrivals:int,departures:int,nights:int} */
	public function presences( string $from, string $to ): array {
		$d = $this->call( 'RichiestaPresenze', '', ' DataInizio="' . $from . '" DataFine="' . $to . '"' );
		$e = self::errors( $d );
		$t = $d->xpath( '//Totale' ) ?: array();
		if ( $e || ! $t ) {
			throw new \RuntimeException( 'Motourist: ' . ( $e ? implode( ' · ', $e ) : 'presenze non ricevute.' ) );
		}
		return array( 'arrivals' => (int) $t[0]['Arrivi'], 'departures' => (int) $t[0]['Partenze'], 'nights' => (int) $t[0]['Presenze'] );
	}

	/** Identificativi già presenti sul portale tra due date. @return string[] */
	public function ids( string $from, string $to ): array {
		$d = $this->call( 'RequestSegments', self::search( '<DateRange Start="' . $from . '" End="' . $to . '"/>' ) );
		$e = self::errors( $d );
		if ( $e && ! isset( $e['902'] ) ) {
			throw new \RuntimeException( 'Motourist: ' . implode( ' · ', $e ) );
		}
		return array_values( array_unique( array_map( static fn( $o ) => (string) $o['Id'], $d->xpath( '//Ospite' ) ?: array() ) ) );
	}
}
