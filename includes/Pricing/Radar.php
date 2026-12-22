<?php
namespace CVM\Pricing;

use CVM\Log;
use CVM\Repo\Events;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Radar eventi: chiede a Claude, con la ricerca web, gli eventi intorno a Volterra
 * nei prossimi mesi. Claude trova e descrive gli eventi; l'impatto sul prezzo lo
 * decide la formula (categoria, pubblico, distanza) e l'approvazione resta tua.
 */
final class Radar {

	public const STATE_OPTION = 'cvm_radar_state';
	public const USAGE_OPTION = 'cvm_radar_usage';
	public const HOOK         = 'cvm_radar_scan';

	/**
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * @param array<string,mixed> $patch
	 */
	private static function save_state( array $patch ): void {
		update_option( self::STATE_OPTION, array_merge( self::state(), $patch ), false );
	}

	/**
	 * @return array{scans:int,searches:int,input:int,output:int}
	 */
	public static function usage( ?string $month = null ): array {
		$month = $month ?? wp_date( 'Y-m' );
		$all   = get_option( self::USAGE_OPTION, array() );
		$u     = is_array( $all ) && isset( $all[ $month ] ) ? (array) $all[ $month ] : array();
		return array(
			'scans'    => (int) ( $u['scans'] ?? 0 ),
			'searches' => (int) ( $u['searches'] ?? 0 ),
			'input'    => (int) ( $u['input'] ?? 0 ),
			'output'   => (int) ( $u['output'] ?? 0 ),
		);
	}

	/**
	 * @param array<string,int> $add
	 */
	private static function add_usage( array $add ): void {
		$month = wp_date( 'Y-m' );
		$all   = get_option( self::USAGE_OPTION, array() );
		$all   = is_array( $all ) ? $all : array();
		$u     = self::usage( $month );
		foreach ( $add as $k => $v ) {
			$u[ $k ] = (int) ( $u[ $k ] ?? 0 ) + (int) $v;
		}
		$all[ $month ] = $u;
		// Tiene gli ultimi 12 mesi.
		krsort( $all );
		update_option( self::USAGE_OPTION, array_slice( $all, 0, 12, true ), false );
	}

	public static function due(): bool {
		if ( ! Settings::get( 'pricing.radar_enabled', false ) || ! Claude::configured() ) {
			return false;
		}
		$freq = (string) Settings::get( 'pricing.radar_frequency', 'weekly' );
		$days = array(
			'weekly'   => 7,
			'biweekly' => 14,
			'monthly'  => 30,
		)[ $freq ] ?? 0;
		if ( 0 === $days ) {
			return false;
		}
		return time() - (int) ( self::state()['finished_at'] ?? 0 ) >= $days * DAY_IN_SECONDS - HOUR_IN_SECONDS;
	}

	/**
	 * Prenota una scansione appena possibile (dal cron).
	 */
	public static function queue(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
		self::save_state(
			array(
				'queued_at' => time(),
				'error'     => '',
			)
		);
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	public static function prompt(): string {
		$today   = Util::today();
		$months  = max( 3, (int) Settings::get( 'pricing.radar_months', 15 ) );
		$until   = wp_date( 'Y-m-d', strtotime( "+{$months} months", strtotime( $today . ' 12:00:00' ) ) );
		$radius  = (int) Settings::get( 'pricing.radar_radius_km', 40 );
		$cats    = array_keys( array_diff_key( Settings::event_categories(), array( 'festivo' => 1 ) ) );
		$seed    = array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( 'pricing.radar_seed', '' ) ) ) );
		$known   = array();
		foreach ( Events::between( $today, $until, array( 'confirmed', 'proposed' ) ) as $e ) {
			$known[] = sprintf( '- %s: %s → %s', $e['name'], $e['start_date'], $e['end_date'] );
		}
		$p  = "Sei l'assistente di un appartamento per vacanze nel centro storico di Volterra (provincia di Pisa, Toscana). ";
		$p .= "Cerca sul web gli eventi che fanno arrivare visitatori che dormono in zona, entro {$radius} km da Volterra, tra il {$today} e il {$until}: ";
		$p .= "concerti e spettacoli grandi, festival, rievocazioni storiche, fiere e mostre mercato, sagre importanti, eventi sportivi, congressi.\n\n";
		$p .= "Regole:\n";
		$p .= "- Riporta solo eventi con date pubblicate da una fonte affidabile (sito ufficiale, ente del turismo, comune, testata nota). Se le date di un'edizione futura non sono ancora uscite, non inventarle: lascia fuori l'evento.\n";
		$p .= "- Una riga per evento, anche se dura più giorni. Massimo 30 eventi, i più importanti per i pernottamenti.\n";
		$p .= "- distance_km è la distanza stradale approssimativa da Volterra.\n";
		$p .= "- category è una di: " . implode( ', ', $cats ) . ".\n";
		$p .= "- audience è small (locale), medium (regionale), large (nazionale) o huge (internazionale).\n";
		$p .= "- confidence da 0 a 1: quanto sei sicuro delle date.\n";
		$p .= "- notes: una frase in italiano, utile a chi gestisce i prezzi.\n\n";
		if ( $seed ) {
			$p .= "Controlla sempre questi eventi, e riportali se trovi le date nel periodo:\n- " . implode( "\n- ", $seed ) . "\n\n";
		}
		if ( $known ) {
			$p .= "Eventi già in elenco (riportali solo se le date sono cambiate, con le date nuove):\n" . implode( "\n", array_slice( $known, 0, 60 ) ) . "\n\n";
		}
		$p .= "Alla fine rispondi SOLO con un array JSON tra i tag <json> e </json>, con oggetti di questa forma:\n";
		$p .= '{"name":"…","start_date":"AAAA-MM-GG","end_date":"AAAA-MM-GG","location":"…","distance_km":0,"category":"…","audience":"…","confidence":0.9,"source_url":"https://…","notes":"…"}';
		return $p;
	}

	/**
	 * Estrae l'array di eventi dalla risposta di Claude.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function parse( string $text ): array {
		$json = null;
		if ( preg_match( '/<json>(.*?)<\/json>/s', $text, $m ) ) {
			$json = $m[1];
		} elseif ( preg_match( '/```(?:json)?\s*(\[.*?\])\s*```/s', $text, $m ) ) {
			$json = $m[1];
		} else {
			$a = strpos( $text, '[' );
			$b = strrpos( $text, ']' );
			if ( false !== $a && false !== $b && $b > $a ) {
				$json = substr( $text, $a, $b - $a + 1 );
			}
		}
		$data = null === $json ? null : json_decode( trim( $json ), true );
		if ( is_array( $data ) && isset( $data['events'] ) && is_array( $data['events'] ) ) {
			$data = $data['events'];
		}
		return is_array( $data ) ? array_values( array_filter( $data, 'is_array' ) ) : array();
	}

	/**
	 * Impatto proposto: categoria (corretta dall'esperienza) × pubblico × distanza.
	 */
	public static function suggest_impact( string $category, string $audience, ?float $distance ): float {
		$base = Learning::category_impact( $category );
		$aud  = array(
			'small'  => 0.5,
			'medium' => 1.0,
			'large'  => 1.5,
			'huge'   => 2.0,
		)[ $audience ] ?? 1.0;
		if ( null === $distance ) {
			$dist = 0.8;
		} elseif ( $distance <= 10 ) {
			$dist = 1.0;
		} elseif ( $distance <= 25 ) {
			$dist = 0.85;
		} elseif ( $distance <= 45 ) {
			$dist = 0.6;
		} else {
			$dist = 0.35;
		}
		return (float) max( 0, min( 150, round( $base * $aud * $dist ) ) );
	}

	/**
	 * Scansione completa. Restituisce il riepilogo.
	 *
	 * @return array<string,mixed>
	 */
	public static function scan( string $why = 'cron' ): array {
		$max = max( 1, (int) Settings::get( 'pricing.radar_max_scans', 6 ) );
		if ( self::usage()['scans'] >= $max && 'test' !== $why ) {
			$msg = sprintf( 'Limite di %d scansioni al mese raggiunto: la prossima parte il mese prossimo (lo cambi in Prezzi → Eventi).', $max );
			self::save_state( array( 'error' => $msg, 'running' => false ) );
			return array( 'ok' => false, 'error' => $msg );
		}
		self::save_state(
			array(
				'running'    => true,
				'started_at' => time(),
				'error'      => '',
			)
		);
		try {
			$claude   = Claude::make();
			$messages = array(
				array(
					'role'    => 'user',
					'content' => self::prompt(),
				),
			);
			$body     = array(
				'model'      => Claude::model(),
				'max_tokens' => 8000,
				'tools'      => array(
					array(
						'type'          => 'web_search_20250305',
						'name'          => 'web_search',
						'max_uses'      => max( 1, min( 20, (int) Settings::get( 'pricing.radar_searches', 8 ) ) ),
						'user_location' => array(
							'type'     => 'approximate',
							'city'     => 'Volterra',
							'region'   => 'Tuscany',
							'country'  => 'IT',
							'timezone' => 'Europe/Rome',
						),
					),
				),
				'messages'   => $messages,
			);
			$usage    = array(
				'searches' => 0,
				'input'    => 0,
				'output'   => 0,
			);
			$response = array();
			$text     = '';
			// Le ricerche lunghe possono fermarsi a metà ("pause_turn"): si riprende rimandando la risposta.
			for ( $round = 0; $round < 4; $round++ ) {
				$response           = $claude->messages( $body );
				$usage['input']    += (int) ( $response['usage']['input_tokens'] ?? 0 );
				$usage['output']   += (int) ( $response['usage']['output_tokens'] ?? 0 );
				$usage['searches'] += (int) ( $response['usage']['server_tool_use']['web_search_requests'] ?? 0 );
				$text              .= Claude::text( $response );
				if ( 'pause_turn' !== ( $response['stop_reason'] ?? '' ) ) {
					break;
				}
				$body['messages'][] = array(
					'role'    => 'assistant',
					'content' => $response['content'] ?? array(),
				);
			}
			self::add_usage( $usage + array( 'scans' => 1 ) );
			$items   = self::parse( $text );
			$summary = self::store( $items );
		} catch ( \Throwable $e ) {
			Log::error( 'pricing', 'Radar eventi non riuscito: ' . $e->getMessage() );
			self::save_state(
				array(
					'running'     => false,
					'finished_at' => time(),
					'error'       => $e->getMessage(),
				)
			);
			return array(
				'ok'    => false,
				'error' => $e->getMessage(),
			);
		}
		$summary += array(
			'ok'       => true,
			'searches' => $usage['searches'],
			'tokens'   => $usage['input'] + $usage['output'],
		);
		self::save_state(
			array(
				'running'     => false,
				'finished_at' => time(),
				'error'       => '' === $text ? 'Risposta vuota.' : ( ! $items ? 'Nessun evento leggibile nella risposta.' : '' ),
				'last'        => $summary,
			)
		);
		Log::info( 'pricing', 'Radar eventi', $summary + array( 'why' => $why ) );
		if ( $summary['added'] > 0 ) {
			wp_mail(
				(string) get_option( 'admin_email' ),
				'[' . Settings::get( 'property.name', 'Casa Volterra' ) . '] Radar: ' . $summary['added'] . ' eventi nuovi',
				"Il radar ha trovato eventi nuovi intorno a Volterra:\n\n- " . implode( "\n- ", $summary['added_names'] ) . "\n\nApprovali o scartali in " . admin_url( 'admin.php?page=cvm-pricing&tab=eventi' )
			);
		}
		if ( $summary['added'] > 0 || $summary['updated'] > 0 ) {
			do_action( 'cvm_events_changed' );
		}
		return $summary;
	}

	/**
	 * Salva gli eventi trovati: nuovi come "da approvare", date aggiornate per quelli noti.
	 *
	 * @param array<int,array<string,mixed>> $items
	 * @return array<string,mixed>
	 */
	public static function store( array $items ): array {
		$today   = Util::today();
		$cats    = Settings::event_categories();
		$auto    = (bool) Settings::get( 'pricing.radar_auto', false );
		$out     = array(
			'found'       => count( $items ),
			'added'       => 0,
			'updated'     => 0,
			'skipped'     => 0,
			'added_names' => array(),
		);
		// Ogni evento in archivio vale per una sola voce della scansione: due date diverse restano due eventi.
		$used = array();
		foreach ( $items as $it ) {
			$name  = trim( sanitize_text_field( (string) ( $it['name'] ?? '' ) ) );
			$start = Util::to_date( (string) ( $it['start_date'] ?? '' ) );
			$end   = Util::to_date( (string) ( $it['end_date'] ?? $it['start_date'] ?? '' ) );
			if ( '' === $name || '' === $start ) {
				++$out['skipped'];
				continue;
			}
			if ( '' === $end || $end < $start ) {
				$end = $start;
			}
			if ( $end < $today || Util::nights( $start, $end ) > 31 ) {
				++$out['skipped'];
				continue;
			}
			$cat      = isset( $cats[ $it['category'] ?? '' ] ) ? (string) $it['category'] : 'altro';
			$audience = in_array( $it['audience'] ?? '', array( 'small', 'medium', 'large', 'huge' ), true ) ? (string) $it['audience'] : 'medium';
			$distance = isset( $it['distance_km'] ) && is_numeric( $it['distance_km'] ) ? max( 0, (float) $it['distance_km'] ) : null;
			$conf     = isset( $it['confidence'] ) && is_numeric( $it['confidence'] ) ? max( 0, min( 1, (float) $it['confidence'] ) ) : 0.5;
			$url      = esc_url_raw( (string) ( $it['source_url'] ?? '' ), array( 'http', 'https' ) );
			$notes    = mb_substr( sanitize_text_field( (string) ( $it['notes'] ?? '' ) ), 0, 400 );

			$match = Events::find_similar( $name, $start, $used );
			if ( $match ) {
				$used[] = (int) $match['id'];
				if ( 'rejected' === $match['status'] || ( $match['start_date'] === $start && $match['end_date'] === $end ) ) {
					++$out['skipped'];
					continue;
				}
				if ( in_array( $match['source'], array( 'radar', 'recurring' ), true ) ) {
					Events::update(
						(int) $match['id'],
						array(
							'start_date' => $start,
							'end_date'   => $end,
							'source_url' => '' !== $url ? $url : $match['source_url'],
							'confidence' => $conf,
						)
					);
					Events::add_history( (array) Events::find( (int) $match['id'] ), array( 'type' => 'dates', 'note' => sprintf( 'Date aggiornate dal radar: %s → %s (prima %s → %s).', $start, $end, $match['start_date'], $match['end_date'] ), 'url' => $url ) );
					++$out['updated'];
				} else {
					++$out['skipped'];
				}
				continue;
			}
			$status = $auto && $conf >= 0.8 && '' !== $url ? 'confirmed' : 'proposed';
			$id     = Events::create(
				array(
					'name'        => $name,
					'start_date'  => $start,
					'end_date'    => $end,
					'location'    => sanitize_text_field( (string) ( $it['location'] ?? '' ) ),
					'distance_km' => $distance,
					'category'    => $cat,
					'impact'      => self::suggest_impact( $cat, $audience, $distance ),
					'min_stay'    => (int) Settings::get( "pricing.cat_{$cat}_min_stay", 1 ),
					'status'      => $status,
					'confidence'  => $conf,
					'source'      => 'radar',
					'audience'    => $audience,
					'source_url'  => $url,
					'notes'       => $notes,
				)
			);
			Events::add_history( (array) Events::find( $id ), array( 'type' => 'created', 'note' => 'Trovato dal radar' . ( 'confirmed' === $status ? ' e approvato da solo (fonte e affidabilità alte).' : '.' ), 'url' => $url ) );
			$used[] = (int) $id;
			++$out['added'];
			$out['added_names'][] = $name . ' (' . Util::format_date_it( $start ) . ')';
		}
		return $out;
	}
}
