<?php
namespace CVM\Channels;

use CVM\Log;
use CVM\Secrets;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Client per l'API v2 di Beds24.
 *
 * Autenticazione: il codice invito si scambia una volta con GET /authentication/setup
 * (header "code") per un refresh token; il refresh token genera token di accesso
 * da 24 ore con GET /authentication/token (header "refreshToken"); ogni chiamata
 * porta l'header "token". Il refresh token scade se non usato per 30 giorni.
 *
 * Nomi di campi e parametri seguono la documentazione Swagger di Beds24
 * (https://beds24.com/api/v2). Dove la documentazione non è esplicita la
 * lettura è difensiva: vedi Beds24Adapter::map_booking().
 */
final class Beds24Client {

	public const STATE_OPTION = 'cvm_beds24_state';

	/** @var callable */
	private $transport;

	/** Crediti consumati dalle chiamate di questa istanza (header x-request-cost). */
	public float $credits_used = 0.0;

	/** @var array<string,mixed> Ultimi limiti letti dagli header. */
	public array $limits = array();

	public function __construct( private string $base_url, ?callable $transport = null ) {
		$this->transport = $transport ?? array( self::class, 'wp_transport' );
	}

	public static function from_settings(): self {
		return new self( (string) Settings::get( 'beds24.base_url', 'https://beds24.com/api/v2' ) );
	}

	public function is_connected(): bool {
		return Secrets::has( 'beds24_refresh_token' );
	}

	/**
	 * Scambia il codice invito con refresh token e token.
	 *
	 * @return array{expires_in:int}
	 */
	public function setup( string $invite_code ): array {
		$invite_code = trim( $invite_code );
		if ( '' === $invite_code ) {
			throw new Beds24Exception( 'Inserisci il codice invito generato in Beds24.' );
		}
		$res  = $this->raw( 'GET', '/authentication/setup', array(), null, array( 'code' => $invite_code ) );
		$data = $res['json'] ?? array();
		if ( $res['status'] >= 400 || empty( $data['refreshToken'] ) ) {
			throw new Beds24Exception( 'Beds24 ha rifiutato il codice invito: ' . self::error_text( $res ) );
		}
		Secrets::set( 'beds24_refresh_token', (string) $data['refreshToken'] );
		$expires = (int) ( $data['expiresIn'] ?? 86400 );
		if ( ! empty( $data['token'] ) ) {
			Secrets::set( 'beds24_token', (string) $data['token'] );
		}
		self::save_state(
			array(
				'token_expires' => time() + $expires,
				'connected_at'  => time(),
			)
		);
		Log::info( 'beds24', 'Beds24 collegato con codice invito' );
		return array( 'expires_in' => $expires );
	}

	public function disconnect(): void {
		Secrets::set( 'beds24_refresh_token', '' );
		Secrets::set( 'beds24_token', '' );
		delete_option( self::STATE_OPTION );
		Log::info( 'beds24', 'Beds24 scollegato' );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	public static function mark_webhook_received(): void {
		self::save_state( array( 'webhook_confirmed' => time() ) );
	}

	/**
	 * @param array<string,mixed> $values
	 */
	private static function save_state( array $values ): void {
		update_option( self::STATE_OPTION, array_merge( self::state(), $values ), false );
	}

	private function token( bool $force = false ): string {
		$token = Secrets::get( 'beds24_token' );
		$state = self::state();
		if ( ! $force && '' !== $token && (int) ( $state['token_expires'] ?? 0 ) > time() + 300 ) {
			return $token;
		}
		$refresh = Secrets::get( 'beds24_refresh_token' );
		if ( '' === $refresh ) {
			throw new Beds24Exception( 'Beds24 non è collegato: inserisci un codice invito in Collegamenti.' );
		}
		$res  = $this->raw( 'GET', '/authentication/token', array(), null, array( 'refreshToken' => $refresh ) );
		$data = $res['json'] ?? array();
		if ( $res['status'] >= 400 || empty( $data['token'] ) ) {
			throw new Beds24Exception( 'Rinnovo del token Beds24 non riuscito: ' . self::error_text( $res ) . '. Se il refresh token è scaduto (30 giorni senza uso) genera un nuovo codice invito.' );
		}
		Secrets::set( 'beds24_token', (string) $data['token'] );
		self::save_state( array( 'token_expires' => time() + (int) ( $data['expiresIn'] ?? 86400 ) ) );
		return (string) $data['token'];
	}

	/**
	 * Chiamata autenticata. Rinnova il token una volta se Beds24 risponde 401.
	 *
	 * @param array<string,mixed> $query
	 * @param mixed               $body
	 * @return array<mixed>
	 */
	public function request( string $method, string $path, array $query = array(), $body = null ): array {
		$res = $this->raw( $method, $path, $query, $body, array( 'token' => $this->token() ) );
		if ( 401 === $res['status'] ) {
			$res = $this->raw( $method, $path, $query, $body, array( 'token' => $this->token( true ) ) );
		}
		if ( $res['status'] >= 400 || 0 === $res['status'] ) {
			throw new Beds24Exception( sprintf( 'Beds24 %s %s: %s', $method, $path, self::error_text( $res ) ) );
		}
		return is_array( $res['json'] ) ? $res['json'] : array();
	}

	/**
	 * @param array<string,mixed> $query
	 * @param mixed               $body
	 * @param array<string,string> $headers
	 * @return array{status:int,json:?array,body:string}
	 */
	private function raw( string $method, string $path, array $query, $body, array $headers ): array {
		$url = rtrim( $this->base_url, '/' ) . $path;
		if ( $query ) {
			$url .= '?' . self::build_query( $query );
		}
		$headers['accept'] = 'application/json';
		$payload           = null;
		if ( null !== $body ) {
			$headers['content-type'] = 'application/json';
			$payload                 = (string) wp_json_encode( $body );
		}
		$r = call_user_func( $this->transport, $method, $url, $headers, $payload );
		if ( ! empty( $r['error'] ) ) {
			throw new Beds24Exception( 'Connessione a Beds24 non riuscita: ' . $r['error'] );
		}
		$this->read_limits( (array) ( $r['headers'] ?? array() ) );
		$json = json_decode( (string) ( $r['body'] ?? '' ), true );
		return array(
			'status' => (int) ( $r['status'] ?? 0 ),
			'json'   => is_array( $json ) ? $json : null,
			'body'   => (string) ( $r['body'] ?? '' ),
		);
	}

	/**
	 * Beds24 limita le chiamate con crediti per finestra di 5 minuti e lo dice negli header.
	 *
	 * @param array<string,mixed> $headers
	 */
	private function read_limits( array $headers ): void {
		$h = array_change_key_case( $headers, CASE_LOWER );
		$get = static function ( string $k ) use ( $h ) {
			$v = $h[ $k ] ?? null;
			if ( is_array( $v ) ) {
				$v = reset( $v );
			}
			return is_numeric( $v ) ? (float) $v : null;
		};
		$cost      = $get( 'x-request-cost' );
		$remaining = $get( 'x-five-min-limit-remaining' );
		$resets    = $get( 'x-five-min-limit-resets-in' );
		if ( null !== $cost ) {
			$this->credits_used += $cost;
		}
		if ( null === $remaining && null === $cost ) {
			return;
		}
		$this->limits = array(
			'remaining' => $remaining,
			'resets_in' => $resets,
			'cost'      => $cost,
			'at'        => time(),
		);
		self::save_state( array( 'limits' => $this->limits ) );
	}

	/**
	 * @param array<string,mixed> $query
	 */
	public static function build_query( array $query ): string {
		$parts = array();
		foreach ( $query as $k => $v ) {
			if ( null === $v || '' === $v ) {
				continue;
			}
			$values = is_array( $v ) ? $v : array( $v );
			foreach ( $values as $one ) {
				if ( is_bool( $one ) ) {
					$one = $one ? 'true' : 'false';
				}
				$parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $one );
			}
		}
		return implode( '&', $parts );
	}

	/**
	 * @param array{status:int,json:?array,body:string} $res
	 */
	private static function error_text( array $res ): string {
		$json = $res['json'];
		if ( is_array( $json ) ) {
			foreach ( array( 'error', 'message', 'errors' ) as $k ) {
				if ( ! empty( $json[ $k ] ) ) {
					return 'HTTP ' . $res['status'] . ' ' . ( is_string( $json[ $k ] ) ? $json[ $k ] : wp_json_encode( $json[ $k ] ) );
				}
			}
		}
		$snippet = trim( wp_strip_all_tags( substr( $res['body'], 0, 200 ) ) );
		return 'HTTP ' . $res['status'] . ( '' !== $snippet ? ' ' . $snippet : '' );
	}

	/**
	 * Controlla l'esito di una POST: Beds24 risponde con un elenco di oggetti
	 * {success, new, modified, errors, warnings}.
	 *
	 * @param array<mixed> $json
	 * @return array<string,mixed> Il primo elemento.
	 */
	public static function first_result( array $json ): array {
		$first = array_is_list( $json ) ? ( $json[0] ?? array() ) : $json;
		if ( ! is_array( $first ) ) {
			throw new Beds24Exception( 'Risposta di Beds24 non riconosciuta.' );
		}
		if ( isset( $first['success'] ) && ! $first['success'] ) {
			$err = $first['errors'] ?? $first['error'] ?? 'errore non specificato';
			throw new Beds24Exception( 'Beds24 ha rifiutato la richiesta: ' . ( is_string( $err ) ? $err : wp_json_encode( $err ) ) );
		}
		return $first;
	}

	/* ---------- Chiamate di alto livello ---------- */

	/**
	 * Tutte le pagine di GET /bookings.
	 *
	 * @param array<string,mixed> $query
	 * @return array{items:array<int,array<string,mixed>>,complete:bool}
	 */
	public function get_bookings( array $query ): array {
		$items = array();
		$page  = 1;
		$next  = false;
		do {
			$json = $this->request( 'GET', '/bookings', $query + array( 'page' => $page ) );
			$data = $json['data'] ?? ( array_is_list( $json ) ? $json : array() );
			foreach ( (array) $data as $b ) {
				if ( is_array( $b ) ) {
					$items[] = $b;
				}
			}
			$next = ! empty( $json['pages']['nextPageExists'] );
			++$page;
		} while ( $next && $page <= 50 );
		return array(
			'items'    => $items,
			'complete' => ! $next,
		);
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_calendar( string $room_id, string $start, string $end ): array {
		$json = $this->request(
			'GET',
			'/inventory/rooms/calendar',
			array(
				'roomId'          => $room_id,
				'startDate'       => $start,
				'endDate'         => $end,
				'includePrices'   => true,
				'includeMinStay'  => true,
				'includeNumAvail' => true,
			)
		);
		return (array) ( $json['data'] ?? array() );
	}

	/**
	 * Blocchi del calendario giorno per giorno (none, blackout, noCheckIn, noCheckOut...).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_overrides( string $room_id, string $start, string $end ): array {
		$json = $this->request(
			'GET',
			'/inventory/rooms/calendar',
			array(
				'roomId'          => $room_id,
				'startDate'       => $start,
				'endDate'         => $end,
				'includeOverride' => true,
			)
		);
		return (array) ( $json['data'] ?? array() );
	}

	/**
	 * Notti prenotabili secondo Beds24. È il dato affidabile: il campo numAvail del calendario
	 * può valere 0 anche con la camera libera.
	 *
	 * @return array<string,bool> giorno => libero
	 */
	public function get_availability( string $room_id, string $start, string $end ): array {
		$json = $this->request(
			'GET',
			'/inventory/rooms/availability',
			array(
				'roomId'    => $room_id,
				'startDate' => $start,
				'endDate'   => $end,
			)
		);
		$out  = array();
		foreach ( (array) ( $json['data'] ?? array() ) as $room ) {
			if ( ! is_array( $room ) || ( isset( $room['roomId'] ) && (string) $room['roomId'] !== $room_id ) ) {
				continue;
			}
			foreach ( (array) ( $room['availability'] ?? array() ) as $day => $free ) {
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $day ) ) {
					$out[ (string) $day ] = (bool) $free;
				}
			}
		}
		return $out;
	}

	/**
	 * @param array<int,array<string,mixed>> $calendar Voci {from, to, price1..price16, minStay, override}.
	 * @return array<string,mixed>
	 */
	public function set_calendar( string $room_id, array $calendar ): array {
		$json = $this->request(
			'POST',
			'/inventory/rooms/calendar',
			array(),
			array(
				array(
					'roomId'   => is_numeric( $room_id ) ? (int) $room_id : $room_id,
					'calendar' => $calendar,
				),
			)
		);
		return self::first_result( $json );
	}

	/**
	 * Crea o aggiorna una prenotazione. Con "id" aggiorna, senza crea.
	 *
	 * @param array<string,mixed> $booking
	 * @return array<string,mixed>
	 */
	public function save_booking( array $booking ): array {
		$json = $this->request( 'POST', '/bookings', array(), array( $booking ) );
		return self::first_result( $json );
	}

	/**
	 * Dettagli del token (validità e permessi).
	 *
	 * @return array<mixed>
	 */
	public function get_auth_details(): array {
		return $this->request( 'GET', '/authentication/details' );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_properties(): array {
		$json = $this->request( 'GET', '/properties', array( 'includeAllRooms' => true ) );
		return (array) ( $json['data'] ?? array() );
	}

	/** Struttura con le regole dei prezzi giornalieri. @return array<int,array<string,mixed>> */
	public function get_price_rules(): array {
		$json = $this->request( 'GET', '/properties', array( 'includeAllRooms' => true, 'includePriceRules' => true ) );
		return (array) ( $json['data'] ?? array() );
	}

	/** @param array<int,array<string,mixed>> $rules @return array<string,mixed> */
	public function set_price_rules( int $property, int $room, array $rules ): array {
		return self::first_result( $this->request( 'POST', '/properties', array(), array( array( 'id' => $property, 'roomTypes' => array( array( 'id' => $room, 'priceRules' => $rules ) ) ) ) ) );
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public function get_messages( string $booking_id ): array {
		$json = $this->request( 'GET', '/bookings/messages', array( 'bookingId' => $booking_id ) );
		return (array) ( $json['data'] ?? array() );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function send_message( string $booking_id, string $message ): array {
		$json = $this->request(
			'POST',
			'/bookings/messages',
			array(),
			array(
				array(
					'bookingId' => is_numeric( $booking_id ) ? (int) $booking_id : $booking_id,
					'message'   => $message,
				),
			)
		);
		return self::first_result( $json );
	}

	/**
	 * Messaggi recenti di tutta la struttura, tutte le pagine.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_messages( string $property_id, int $max_age ): array {
		return $this->message_pages( array( 'propertyId' => $property_id, 'maxAge' => max( 1, min( 999, $max_age ) ) ) );
	}

	/**
	 * Messaggi recenti di una sola prenotazione: una chiamata, quando Beds24 avvisa.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function booking_messages( string $booking_id, int $max_age ): array {
		return $this->message_pages( array( 'bookingId' => $booking_id, 'maxAge' => max( 1, min( 999, $max_age ) ) ) );
	}

	/**
	 * @param array<string,mixed> $query
	 * @return array<int,array<string,mixed>>
	 */
	private function message_pages( array $query ): array {
		$items = array();
		$page  = 1;
		do {
			$json = $this->request( 'GET', '/bookings/messages', $query + array( 'page' => $page ) );
			foreach ( (array) ( $json['data'] ?? array() ) as $m ) {
				if ( is_array( $m ) ) {
					$items[] = $m;
				}
			}
			++$page;
		} while ( ! empty( $json['pages']['nextPageExists'] ) && $page <= 20 );
		return $items;
	}

	/**
	 * @param string[] $ids
	 */
	public function mark_messages_read( array $ids ): void {
		$body = array_map( static fn( $id ) => array( 'id' => (int) $id, 'read' => true ), $ids );
		$this->request( 'POST', '/bookings/messages', array(), $body );
	}

	/**
	 * Trasporto HTTP predefinito (WordPress HTTP API).
	 *
	 * @param array<string,string> $headers
	 * @return array{status:int,body:string,error?:string}
	 */
	public static function wp_transport( string $method, string $url, array $headers, ?string $body ): array {
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 25,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$r = wp_remote_request( $url, $args );
		if ( is_wp_error( $r ) ) {
			return array(
				'status' => 0,
				'body'   => '',
				'error'  => $r->get_error_message(),
			);
		}
		$headers = wp_remote_retrieve_headers( $r );
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $r ),
			'body'    => (string) wp_remote_retrieve_body( $r ),
			'headers' => is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers,
		);
	}
}
