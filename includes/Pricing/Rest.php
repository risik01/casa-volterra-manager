<?php
namespace CVM\Pricing;

use CVM\Installer;
use CVM\Log;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Azioni della pagina Prezzi.
 */
final class Rest {

	public const NS = 'cvm/v1';

	public static function register(): void {
		$routes = array(
			array( '/admin/pricing/compute', 'POST', 'compute' ),
			array( '/admin/pricing/apply', 'POST', 'apply' ),
			array( '/admin/pricing/lock', 'POST', 'lock' ),
			array( '/admin/pricing/resync', 'POST', 'resync' ),
			array( '/admin/pricing/preview', 'GET', 'preview' ),
			array( '/admin/pricing/radar', 'POST', 'radar_run' ),
			array( '/admin/pricing/radar', 'GET', 'radar_state' ),
			array( '/admin/pricing/radar-test', 'POST', 'radar_test' ),
			array( '/admin/pricing/learn', 'POST', 'learn' ),
			array( '/admin/pricing/events', 'POST', 'event_save' ),
			array( '/admin/pricing/events/(?P<id>\d+)/status', 'POST', 'event_status' ),
			array( '/admin/pricing/events/(?P<id>\d+)', 'DELETE', 'event_delete' ),
		);
		foreach ( $routes as [ $path, $method, $cb ] ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ),
				)
			);
		}
	}

	private static function error( string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $message, array( 'status' => $status ) );
	}

	public static function compute( \WP_REST_Request $req ): \WP_REST_Response {
		$results = Engine::compute( null, null, filter_var( $req->get_param( 'no_limit' ), FILTER_VALIDATE_BOOLEAN ) );
		$changes = Engine::changes( $results );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'days'    => count( $results ),
				'changes' => count( $changes ),
				'message' => sprintf( 'Ricalcolati %d giorni: %d con una proposta diversa dal prezzo attuale.', count( $results ), count( $changes ) ),
			)
		);
	}

	public static function apply( \WP_REST_Request $req ): \WP_REST_Response {
		$dates = $req->get_param( 'dates' );
		$only  = null;
		if ( is_array( $dates ) ) {
			$only = array_values( array_filter( array_map( 'strval', $dates ), array( Util::class, 'is_date' ) ) );
		}
		$results = null;
		if ( filter_var( $req->get_param( 'no_limit' ), FILTER_VALIDATE_BOOLEAN ) ) {
			$results = Engine::compute( null, null, true );
		}
		$res = Engine::apply( $only, $results );
		$msg = 0 === $res['applied'] ? 'Niente da applicare: i prezzi sono già quelli proposti.' : sprintf( 'Applicati %d giorni%s.', $res['applied'], $res['pushed'] ? ' e inviati a Beds24 con i prezzi dei portali' : '' );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'applied' => $res['applied'],
				'pushed'  => $res['pushed'],
				'message' => '' !== $res['warning'] ? $res['warning'] : $msg,
			)
		);
	}

	public static function lock( \WP_REST_Request $req ) {
		$from = (string) $req->get_param( 'from' );
		$to   = (string) $req->get_param( 'to' );
		if ( ! Util::is_date( $from ) || ! Util::is_date( $to ) || $to < $from ) {
			return self::error( 'Date non valide.' );
		}
		$locked = filter_var( $req->get_param( 'locked' ), FILTER_VALIDATE_BOOLEAN );
		$n      = Rates::set_locked( 1, $from, $to, $locked );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'days'    => $n,
				'message' => $locked ? 'Giorni bloccati: il pricing non li cambia.' : 'Giorni sbloccati: al prossimo ricalcolo li decide il pricing.',
			)
		);
	}

	public static function resync() {
		$r = Publisher::resync();
		if ( '' !== $r['error'] ) {
			return self::error( $r['error'], 502 );
		}
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'message' => 0 === $r['pushed'] ? sprintf( 'Tutto allineato: %d giorni controllati, niente da inviare.', $r['checked'] ) : sprintf( 'Inviati a Beds24 %d giorni su %d.', $r['pushed'], $r['checked'] ),
			)
		);
	}

	public static function preview( \WP_REST_Request $req ): \WP_REST_Response {
		$base   = max( 1.0, (float) str_replace( ',', '.', (string) $req->get_param( 'base' ) ) );
		$prices = array();
		foreach ( ChannelPricing::prices_for( $base ) as $ch => $p ) {
			$prices[] = array(
				'channel' => $ch,
				'label'   => (string) Settings::get( "channels.{$ch}.label", $ch ),
				'price'   => $p,
			);
		}
		$direct = null;
		if ( \CVM\Modules::enabled( 'direct' ) ) {
			$direct = \CVM\Direct\Availability::direct_price( $base );
		}
		return new \WP_REST_Response(
			array(
				'ok'     => true,
				'base'   => $base,
				'prices' => $prices,
				'direct' => $direct,
			)
		);
	}

	public static function radar_run(): \WP_REST_Response {
		if ( ! Claude::configured() ) {
			return new \WP_REST_Response( array( 'ok' => false, 'message' => 'Inserisci prima la chiave API di Anthropic.' ), 400 );
		}
		Radar::queue();
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'state'   => self::radar_view(),
				'message' => 'Scansione avviata: di solito ci mette uno o due minuti. Puoi lasciare la pagina, ti arriva un\'email se trova eventi nuovi.',
			)
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function radar_view(): array {
		$s = Radar::state();
		return array(
			'running'     => ! empty( $s['running'] ) && time() - (int) ( $s['started_at'] ?? 0 ) < 900,
			'queued'      => (bool) wp_next_scheduled( Radar::HOOK ),
			'finished_at' => (int) ( $s['finished_at'] ?? 0 ),
			'error'       => (string) ( $s['error'] ?? '' ),
			'last'        => $s['last'] ?? null,
			'usage'       => Radar::usage(),
		);
	}

	public static function radar_state(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => true, 'state' => self::radar_view() ) );
	}

	public static function radar_test() {
		try {
			$r = Claude::make()->messages(
				array(
					'model'      => Claude::model(),
					'max_tokens' => 20,
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => 'Rispondi solo con la parola OK.',
						),
					),
				),
				30
			);
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Chiave valida: ' . Claude::model() . ' risponde "' . trim( Claude::text( $r ) ) . '".' ) );
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 502 );
		}
	}

	public static function learn(): \WP_REST_Response {
		$res = Learning::run();
		$n   = count( array_filter( $res, static fn( $r ) => null !== ( $r['observed'] ?? null ) ) );
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'message' => $res ? sprintf( 'Misurati %d eventi passati (%d con dati sufficienti).', count( $res ), $n ) : 'Nessun evento passato da misurare.',
			)
		);
	}

	public static function event_save( \WP_REST_Request $req ) {
		$p     = $req->get_json_params() ?: $req->get_body_params();
		$name  = trim( sanitize_text_field( (string) ( $p['name'] ?? '' ) ) );
		$start = Util::to_date( (string) ( $p['start_date'] ?? '' ) );
		$end   = Util::to_date( (string) ( $p['end_date'] ?? '' ) );
		if ( '' === $name || '' === $start ) {
			return self::error( 'Servono almeno nome e data di inizio.' );
		}
		if ( '' === $end || $end < $start ) {
			$end = $start;
		}
		$fields = array(
			'name'        => $name,
			'start_date'  => $start,
			'end_date'    => $end,
			'location'    => (string) ( $p['location'] ?? '' ),
			'category'    => (string) ( $p['category'] ?? 'altro' ),
			'impact'      => '' === (string) ( $p['impact'] ?? '' ) ? null : (float) str_replace( ',', '.', (string) $p['impact'] ),
			'min_stay'    => '' === (string) ( $p['min_stay'] ?? '' ) ? null : max( 1, min( 14, (int) $p['min_stay'] ) ),
			'distance_km' => '' === (string) ( $p['distance_km'] ?? '' ) ? null : max( 0, (float) $p['distance_km'] ),
			'recurring'   => ! empty( $p['recurring'] ),
			'source_url'  => (string) ( $p['source_url'] ?? '' ),
			'notes'       => sanitize_textarea_field( (string) ( $p['notes'] ?? '' ) ),
		);
		$id = (int) ( $p['id'] ?? 0 );
		if ( $id ) {
			$old = Events::find( $id );
			if ( ! $old ) {
				return self::error( 'Evento non trovato.', 404 );
			}
			Events::update( $id, $fields );
			Events::add_history( (array) Events::find( $id ), array( 'type' => 'edit', 'note' => 'Modificato da te.' ) );
		} else {
			$id = Events::create( $fields + array( 'status' => 'confirmed', 'source' => 'manual', 'confidence' => 1 ) );
			Events::add_history( (array) Events::find( $id ), array( 'type' => 'created', 'note' => 'Inserito da te.' ) );
		}
		do_action( 'cvm_events_changed' );
		return new \WP_REST_Response( array( 'ok' => true, 'id' => $id, 'message' => 'Evento salvato. I prezzi si ricalcolano tra un minuto.' ) );
	}

	public static function event_status( \WP_REST_Request $req ) {
		$id     = (int) $req['id'];
		$status = (string) $req->get_param( 'status' );
		$e      = Events::find( $id );
		if ( ! $e || ! isset( Events::STATUS_LABELS[ $status ] ) ) {
			return self::error( 'Evento o stato non valido.' );
		}
		Events::update( $id, array( 'status' => $status ) );
		Events::add_history( (array) Events::find( $id ), array( 'type' => 'status', 'note' => Events::STATUS_LABELS[ $status ] . ' da te.' ) );
		do_action( 'cvm_events_changed' );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'confirmed' === $status ? 'Evento confermato: entra nei prezzi.' : ( 'rejected' === $status ? 'Evento scartato: il radar non lo ripropone.' : 'Evento rimesso tra quelli da approvare.' ) ) );
	}

	public static function event_delete( \WP_REST_Request $req ) {
		$id = (int) $req['id'];
		if ( ! Events::find( $id ) ) {
			return self::error( 'Evento non trovato.', 404 );
		}
		Events::delete( $id );
		do_action( 'cvm_events_changed' );
		Log::info( 'pricing', 'Evento eliminato', array( 'id' => $id ) );
		return new \WP_REST_Response( array( 'ok' => true, 'message' => 'Evento eliminato.' ) );
	}
}
