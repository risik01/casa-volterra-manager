<?php
namespace CVM\Police;

use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Web service di Alloggiati Web (Polizia di Stato), SOAP 1.2. Trasporto sostituibile con "cvm_police_transport" nei test. */
final class Client {

	private const URL = 'https://alloggiatiweb.poliziadistato.it/service/service.asmx';
	private const NS  = 'AlloggiatiService';

	private string $token = '';

	public static function configured(): bool {
		return '' !== (string) Settings::get( 'police.user', '' ) && Secrets::has( 'police_password' ) && Secrets::has( 'police_wskey' );
	}

	/** @param array<string,string|string[]> $params */
	private function call( string $method, array $params ): \DOMDocument {
		$x = static fn( string $v ): string => htmlspecialchars( $v, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
		$b = '';
		foreach ( $params as $k => $v ) {
			$b .= "<all:{$k}>" . ( is_array( $v ) ? implode( '', array_map( static fn( $s ) => '<all:string>' . $x( $s ) . '</all:string>', $v ) ) : $x( $v ) ) . "</all:{$k}>";
		}
		$body = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope" xmlns:all="' . self::NS . '"><soap:Header/><soap:Body><all:' . $method . '>' . $b . '</all:' . $method . '></soap:Body></soap:Envelope>';
		$send = apply_filters( 'cvm_police_transport', array( self::class, 'wp_transport' ) );
		[ $status, $text ] = $send( $method, self::URL, $body );
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$good = '' !== $text && ! str_contains( $text, '<!DOCTYPE' ) && $doc->loadXML( $text, LIBXML_NONET | LIBXML_PARSEHUGE );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $good ) {
			throw new \RuntimeException( "Alloggiati Web non risponde come previsto (HTTP {$status})." );
		}
		$fault = $doc->getElementsByTagNameNS( 'http://www.w3.org/2003/05/soap-envelope', 'Text' );
		if ( 200 !== $status || $fault->length ) {
			throw new \RuntimeException( 'Alloggiati Web: ' . mb_substr( $fault->length ? trim( (string) $fault->item( 0 )->textContent ) : "errore HTTP {$status}", 0, 200 ) );
		}
		return $doc;
	}

	/** @return array{0:int,1:string} */
	public static function wp_transport( string $method, string $url, string $body ): array {
		$r = wp_remote_post( $url, array( 'timeout' => 'Tabella' === $method ? 60 : 25, 'redirection' => 0, 'body' => $body, 'headers' => array( 'Content-Type' => 'application/soap+xml; charset=utf-8' ) ) );
		if ( is_wp_error( $r ) ) {
			throw new \RuntimeException( 'Alloggiati Web non raggiungibile: ' . $r->get_error_message() );
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
	}

	private static function text( \DOMNode $n, string $name ): string {
		foreach ( $n->getElementsByTagNameNS( '*', '*' ) as $e ) {
			if ( 0 === strcasecmp( $e->localName, $name ) ) {
				return trim( $e->textContent );
			}
		}
		return '';
	}

	private static function error( \DOMNode $n ): string {
		$t = array_filter( array( self::text( $n, 'ErroreDes' ) ?: self::text( $n, 'errorDes' ), self::text( $n, 'ErroreDettaglio' ) ) );
		return mb_substr( implode( ' — ', array_unique( $t ) ) ?: 'errore senza descrizione', 0, 250 );
	}

	private static function assert( \DOMDocument $d ): void {
		if ( 'true' !== strtolower( self::text( $d, 'esito' ) ) ) {
			throw new \RuntimeException( 'Alloggiati Web: ' . self::error( $d ) );
		}
	}

	/** @return array<string,string> */
	private function auth(): array {
		$u = (string) Settings::get( 'police.user', '' );
		if ( '' === $this->token ) {
			if ( ! self::configured() ) {
				throw new \RuntimeException( 'Mancano le credenziali di Alloggiati Web.' );
			}
			$d = $this->call( 'GenerateToken', array( 'Utente' => $u, 'Password' => Secrets::get( 'police_password' ), 'WsKey' => Secrets::get( 'police_wskey' ) ) );
			self::assert( $d );
			$this->token = self::text( $d, 'token' );
			if ( '' === $this->token ) {
				throw new \RuntimeException( 'Alloggiati Web non ha rilasciato il token.' );
			}
		}
		return array( 'Utente' => $u, 'token' => $this->token );
	}

	public function ping(): void {
		self::assert( $this->call( 'Authentication_Test', $this->auth() ) );
	}

	/**
	 * "Test" controlla soltanto, "Send" trasmette. Un esito per ogni riga: '' = accettata.
	 *
	 * @param string[] $lines
	 * @return string[]
	 */
	public function lines( string $method, array $lines ): array {
		$auth = $this->auth(); // Fuori dalla chiamata: se fallisce l'accesso, di certo non è partito nulla.
		$d    = $this->call( $method, $auth + array( 'ElencoSchedine' => $lines ) );
		$out  = array();
		foreach ( $d->getElementsByTagNameNS( '*', 'Dettaglio' ) as $det ) {
			foreach ( $det->childNodes as $e ) {
				if ( XML_ELEMENT_NODE === $e->nodeType ) {
					$out[] = 'true' === strtolower( self::text( $e, 'esito' ) ) ? '' : self::error( $e );
				}
			}
			break;
		}
		if ( count( $out ) !== count( $lines ) ) {
			self::assert( $d );
			throw new \RuntimeException( 'Alloggiati Web ha risposto senza l\'esito di ogni persona.' );
		}
		return $out;
	}

	public function login(): void {
		$this->auth();
	}

	public function table( string $type ): string {
		$d = $this->call( 'Tabella', $this->auth() + array( 'tipo' => $type ) );
		self::assert( $d );
		return self::text( $d, 'CSV' );
	}

	/** PDF della ricevuta di un giorno, '' se per quel giorno non c'è. */
	public function receipt( string $day ): string {
		$d   = $this->call( 'Ricevuta', $this->auth() + array( 'Data' => $day . 'T00:00:00' ) );
		$pdf = (string) base64_decode( self::text( $d, 'PDF' ), true );
		return str_starts_with( $pdf, '%PDF' ) ? $pdf : '';
	}
}
