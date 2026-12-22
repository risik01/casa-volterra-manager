<?php
namespace CVM\Motourist;

use CVM\Checkin\Store;
use CVM\Crypto;
use CVM\Installer;
use CVM\Log;
use CVM\Police\Client as PoliceClient;
use CVM\Police\Tables;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Prove obbligatorie di ws.unicom.uno: ospiti inventati, stesso codice degli invii veri, solo ambiente di prova.
 * L'ordine conta: ogni prova va verificata sul portale prima di passare alla successiva.
 */
final class Certification {

	private const OPTION = 'cvm_motourist_cert';
	public const STEPS   = array(
		'I01' => 'Ospite singolo italiano',
		'I02' => 'Ospite singolo straniero',
		'I03' => 'Singolo italiano e famiglia di 5, insieme',
		'I04' => 'Famiglia straniera e 6 singoli, insieme',
		'G01' => 'Gruppo di 6 in 3 camere',
		'U01' => 'Cambio arrivo dello straniero (I02)',
		'U02' => 'Cambio partenza della famiglia (I03)',
		'D01' => 'Cancellazione dei singoli italiani (I01, I03)',
		'D02' => 'Cancellazione della famiglia straniera (I04)',
		'Q01' => 'Pulizia completa e nuovo invio di I02 e I03',
	);
	public const EXTRA   = array(
		'M01' => 'Tassa: un pagante e un esente',
		'M02' => 'Tassa: 10 notti, 4 da pagare',
		'M03' => 'Tassa: un esente per ogni codice del Comune',
		'M04' => 'Tassa: notti non indicate e pari al massimo',
		'M05' => 'Tassa: 9 notti, 3 da pagare',
		'M06' => 'Tassa: due tariffe diverse',
		'M07' => 'Tassa: forfait unico per il gruppo',
		'M08' => 'Tassa: forfait a persona e ritorno',
		'M09' => 'Tassa: già riscossa da Airbnb',
		'P01' => 'Presenze contate dal Comune',
		'E01' => 'Mese senza ospiti: dichiara',
		'E02' => 'Mese senza ospiti: già dichiarato',
		'E03' => 'Mesi dichiarati: rilettura',
		'E04' => 'Mese senza ospiti: diventa chiusura',
		'E05' => 'Correzione di un mese mai dichiarato',
		'E06' => 'Mese dichiarato: revoca',
	);

	/** Comune inventato dell'ambiente di prova, con il suo regolamento. */
	private const TOWN = '409099999';

	/** Prenotazioni di prova: notti dall'inizio, durata, persone (Stato, sesso, nascita, camera, tassa). */
	private const STAYS = array(
		'A'  => array( 0, 2, array( array( 'IT', 'M', '1980-05-12' ) ) ),
		'B'  => array( 1, 3, array( array( 'DE', 'M', '1985-07-22' ) ) ),
		'C'  => array( 2, 2, array( array( 'IT', 'F', '1990-03-09' ) ) ),
		'D'  => array( 3, 3, array( array( 'IT', 'M', '1975-03-21' ), array( 'IT', 'F', '1978-08-14' ), array( 'IT', 'F', '2004-11-02' ), array( 'IT', 'M', '2007-01-30' ), array( 'IT', 'F', '2010-06-18' ) ) ),
		'E'  => array( 4, 4, array( array( 'DE', 'M', '1979-02-11' ), array( 'DE', 'F', '1981-09-05' ), array( 'DE', 'M', '2009-12-24' ) ) ),
		'F1' => array( 5, 2, array( array( 'DE', 'F', '1992-04-17' ) ) ),
		'F2' => array( 5, 2, array( array( 'DE', 'M', '1988-10-08' ) ) ),
		'F3' => array( 6, 1, array( array( 'DE', 'F', '1995-01-26' ) ) ),
		'F4' => array( 6, 2, array( array( 'IT', 'M', '1969-07-03' ) ) ),
		'F5' => array( 7, 2, array( array( 'IT', 'F', '1972-05-29' ) ) ),
		'F6' => array( 7, 1, array( array( 'IT', 'M', '1999-08-19' ) ) ),
		'G'  => array( 8, 3, array( array( 'IT', 'M', '1965-06-06', 1 ), array( 'IT', 'F', '1967-02-13', 1 ), array( 'DE', 'M', '1991-03-15', 2 ), array( 'IT', 'F', '1993-12-01', 2 ), array( 'IT', 'M', '2001-09-10', 3 ), array( 'DE', 'F', '2003-04-22', 3 ) ) ),
		'M1A' => array( 0, 3, array( array( 'IT', 'M', '1982-02-02', 1, array( 'rate' => 2.5, 'nights' => 3 ) ) ) ),
		'M1B' => array( 0, 3, array( array( 'IT', 'F', '2019-05-05', 1, array( 'code' => 'MN' ) ) ) ),
		'M2'  => array( 0, 10, array( array( 'DE', 'M', '1977-07-07', 1, array( 'rate' => 2.5, 'nights' => 4 ) ) ) ),
		'M4A' => array( 1, 8, array( array( 'IT', 'F', '1986-06-16', 1, array( 'rate' => 2.5 ) ) ) ),
		'M4B' => array( 1, 8, array( array( 'IT', 'M', '1987-08-17', 2, array( 'rate' => 2.5, 'nights' => 6 ) ) ) ),
		'M5'  => array( 2, 9, array( array( 'DE', 'F', '1970-10-10', 1, array( 'rate' => 0.5, 'nights' => 3 ) ) ) ),
		'M6A' => array( 3, 2, array( array( 'IT', 'M', '1996-01-21', 1, array( 'rate' => 0.5, 'nights' => 2 ) ) ) ),
		'M6B' => array( 3, 2, array( array( 'IT', 'F', '1997-03-23', 2, array( 'rate' => 2.5, 'nights' => 2 ) ) ) ),
		'M7'  => array( 4, 14, array( array( 'IT', 'M', '1960-12-12', 1, array( 'rate' => 120, 'nights' => 1 ) ), array( 'IT', 'F', '1962-11-11', 1, array( 'code' => 'TFG' ) ), array( 'IT', 'M', '1998-09-09', 1, array( 'code' => 'TFG' ) ) ) ),
		'M8A' => array( 0, 5, array( array( 'DE', 'M', '1974-04-14', 1, array( 'rate' => 120, 'nights' => 1 ) ), array( 'DE', 'F', '1976-06-26', 1, array( 'rate' => 120, 'nights' => 1 ) ) ) ),
		'M8B' => array( 9, 3, array( array( 'DE', 'M', '1974-04-14', 1, array( 'code' => 'TFG' ) ) ) ),
		'M9'  => array( 5, 2, array( array( 'IT', 'F', '1994-10-30', 1, array( 'code' => 'ABB' ) ) ) ),
	);

	public static function init(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route( 'cvm/v1', '/admin/motourist-prove', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
			}
		);
	}

	/** Le strutture di prova di Unicom iniziano tutte per SBX. */
	public static function sandbox(): bool {
		return str_starts_with( strtoupper( (string) Settings::get( 'motourist.structure', '' ) ), 'SBX' );
	}

	/** @return array{run:string,base:string,done:array<string,array{ok:bool,note:string,at:string}>} */
	public static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'run' => '', 'base' => '', 'done' => array() );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		$step = (string) $req->get_param( 'step' );
		$r    = 'reset' === $step ? self::reset() : self::run( $step );
		return $r['ok'] ? new \WP_REST_Response( $r ) : new \WP_Error( 'cvm_error', $r['message'], array( 'status' => 422 ) );
	}

	/** @return array{ok:bool,message:string} */
	private static function reset(): array {
		delete_option( self::OPTION );
		return array( 'ok' => true, 'message' => 'Prove azzerate: si riparte con identificativi nuovi.' );
	}

	/** @return array{ok:bool,message:string} */
	public static function run( string $step ): array {
		if ( ! isset( ( self::STEPS + self::EXTRA )[ $step ] ) ) {
			return array( 'ok' => false, 'message' => 'Prova sconosciuta.' );
		}
		if ( ! Client::configured() || ! self::sandbox() ) {
			return array( 'ok' => false, 'message' => 'Le prove si fanno solo con i codici di prova (struttura SBX…).' );
		}
		$d = self::data();
		if ( '' === $d['run'] ) {
			$d['run']  = 'PRV' . strtoupper( wp_generate_password( 5, false ) );
			$d['base'] = Util::add_days( Util::today(), -20 );
		}
		try {
			if ( '' === Tables::updated() ) {
				Tables::refresh( new PoliceClient() );
			}
			$note = self::step( $step, $d );
			$ok   = true;
		} catch ( \Throwable $e ) {
			$note = $e->getMessage();
			$ok   = false;
		}
		$d['done'][ $step ] = array( 'ok' => $ok, 'note' => $note, 'at' => Util::now_mysql() );
		update_option( self::OPTION, $d, false );
		Log::write( $ok ? 'info' : 'warning', 'motourist', "Prova {$step}: " . ( $ok ? 'inviata' : 'non riuscita' ), array( 'esito' => $note ) );
		return array( 'ok' => $ok, 'message' => $note );
	}

	/** @param array<string,mixed> $d */
	private static function step( string $step, array $d ): string {
		switch ( $step ) {
			case 'I01':
				return self::insert( $d, array( 'A' ) );
			case 'I02':
				return self::insert( $d, array( 'B' ) );
			case 'I03':
				return self::insert( $d, array( 'C', 'D' ) );
			case 'I04':
				return self::insert( $d, array( 'E', 'F1', 'F2', 'F3', 'F4', 'F5', 'F6' ) );
			case 'G01':
				return self::insert( $d, array( 'G' ) );
			case 'U01':
				return self::update( $d, 'B', 1, 0 );
			case 'U02':
				return self::update( $d, 'D', 0, 1 );
			case 'D01':
				return self::delete( array_merge( self::ids( $d, 'A' ), self::ids( $d, 'C' ) ) );
			case 'D02':
				return self::delete( self::ids( $d, 'E' ) );
			case 'M01':
				return self::insert( $d, array( 'M1A', 'M1B' ) );
			case 'M02':
				return self::insert( $d, array( 'M2' ) );
			case 'M03':
				$xml   = '';
				$codes = array_diff( array_keys( ( new Client() )->rules( self::TOWN ) ), array( '', 'SP', 'ABB', 'TFG' ) );
				if ( ! $codes ) {
					throw new \RuntimeException( 'Il regolamento di prova non contiene esenzioni.' );
				}
				foreach ( $codes as $code ) {
					$xml .= Service::wrap_new( $d['run'] . 'X' . $code, self::build( $d, 'X' . $code, array( 0, 13, array( array( 'IT', 'M', 'MN' === $code ? '2020-02-20' : '1984-04-04', 1, array( 'code' => $code ) ) ) ) ) );
				}
				self::call( 'InserimentoAlloggiati', $xml );
				return count( $codes ) . ' esenti inviati: ' . implode( ', ', $codes ) . '.';
			case 'M04':
				return self::insert( $d, array( 'M4A', 'M4B' ) );
			case 'M05':
				return self::insert( $d, array( 'M5' ) );
			case 'M06':
				return self::insert( $d, array( 'M6A', 'M6B' ) );
			case 'M07':
				return self::insert( $d, array( 'M7' ) );
			case 'M08':
				self::insert( $d, array( 'M8A' ) );
				self::insert( $d, array( 'M8B' ) );
				return '2 persone inviate, poi il ritorno della prima.';
			case 'M09':
				return self::insert( $d, array( 'M9' ) );
			case 'P01':
				$p = ( new Client() )->presences( $d['base'], Util::add_days( $d['base'], 30 ) );
				return "{$p['arrivals']} arrivi, {$p['departures']} partenze, {$p['nights']} presenze.";
			case 'E01':
				return self::month( 'InserimentoEvento', 2, 'MovimentoNullo', 'ok' );
			case 'E02':
				return self::month( 'InserimentoEvento', 2, 'MovimentoNullo', 'duplicato', '401v' );
			case 'E03':
				$m = ( new Client() )->months( (int) substr( $d['base'], 0, 4 ) );
				if ( ! isset( $m['02'] ) ) {
					throw new \RuntimeException( 'Febbraio non risulta dichiarato.' );
				}
				return 'Febbraio: ' . $m['02'] . '.';
			case 'E04':
				return self::month( 'AggiornamentoEvento', 2, 'ChiusuraTemporanea', 'ok' );
			case 'E05':
				return self::month( 'AggiornamentoEvento', 3, 'ChiusuraTemporanea', 'non_trovato', '401w' );
			case 'E06':
				return self::month( 'EliminazioneEvento', 2, '', 'ok' );
			default:
				$c    = new Client();
				$from = Util::add_days( $d['base'], -400 );
				$to   = Util::add_days( $d['base'], 400 );
				$have = $c->ids( $from, $to );
				if ( $have ) {
					self::delete( $have );
				}
				if ( $c->ids( $from, $to ) ) {
					throw new \RuntimeException( 'L\'archivio di prova non è vuoto dopo la cancellazione.' );
				}
				self::insert( $d, array( 'B' ) );
				self::insert( $d, array( 'C', 'D' ) );
				$want = array_merge( self::ids( $d, 'B' ), self::ids( $d, 'C' ), self::ids( $d, 'D' ) );
				$now  = $c->ids( $from, $to );
				if ( array_diff( $want, $now ) || array_diff( $now, $want ) ) {
					throw new \RuntimeException( 'In archivio non ci sono le persone attese.' );
				}
				return count( $have ) . ' schedine cancellate, ' . count( $want ) . ' rimandate e rilette.';
		}
	}

	/** @param array<string,mixed> $d @return string[] */
	private static function ids( array $d, string $k ): array {
		return array_map( static fn( $i ) => Service::id( $d['run'] . $k, $i ), array_keys( self::STAYS[ $k ][2] ) );
	}

	private static function month( string $action, int $m, string $type, string $want, string $code = '' ): string {
		$r = ( new Client() )->month( $action, (int) substr( self::data()['base'] ?: Util::add_days( Util::today(), -20 ), 0, 4 ), $m, $type );
		if ( $want !== $r['state'] || ( $code ? ! isset( $r['errors'][ $code ] ) : (bool) $r['errors'] ) ) {
			throw new \RuntimeException( 'Risposta inattesa: ' . ( $r['state'] ?: 'nessuno stato' ) . ' ' . implode( ' · ', $r['errors'] ) );
		}
		return 'Il portale risponde "' . $r['state'] . '", come previsto.';
	}

	/** @param array<string,mixed> $d @return string[] */
	private static function people( array $d, string $k, int $later = 0, int $longer = 0 ): array {
		return self::build( $d, $k, self::STAYS[ $k ], $later, $longer );
	}

	/** @param array<string,mixed> $d @param array{0:int,1:int,2:array<int,array<int,mixed>>} $stay @return string[] */
	private static function build( array $d, string $k, array $stay, int $later = 0, int $longer = 0 ): array {
		[ $in, $nights, $list ] = $stay;
		$town                   = array( 'IT' => array( 'Volterra', 'PI' ) );
		$guests                 = array();
		foreach ( $list as $i => $p ) {
			$t        = $town[ $p[0] ] ?? array( '', '' );
			$guests[] = array(
				'role' => 1 === count( $list ) ? '16' : ( 0 === $i ? '17' : '19' ), 'sex' => $p[1], 'birth' => $p[2], 'room' => $p[3] ?? 1, 'citizenship' => $p[0],
				'birth_country' => $p[0], 'birth_town' => $t[0], 'birth_prov' => $t[1], 'residence_country' => $p[0], 'residence_town' => $t[0], 'residence_prov' => $t[1],
			) + ( isset( $p[4] ) ? array( 'tax' => $p[4] ) : array() );
		}
		$arr = Util::add_days( $d['base'], $in );
		$x   = Service::build(
			array( 'id' => 0, 'channel' => 'booking', 'arrival' => Util::add_days( $arr, $later ), 'departure' => Util::add_days( $arr, $nights + $longer ), 'no_tax' => true ),
			array( 'guests' => Crypto::encrypt( (string) wp_json_encode( $guests ) ), 'police_fix' => '', 'stat_ref' => $d['run'] . $k )
		);
		if ( $x['problems'] ) {
			throw new \RuntimeException( $x['problems'][0]['label'] . '.' );
		}
		return $x['people'];
	}

	private static function call( string $action, string $xml ): void {
		$err = Client::errors( ( new Client() )->call( $action, $xml ) );
		if ( $err ) {
			throw new \RuntimeException( implode( ' · ', array_map( static fn( $c, $t ) => "{$c}: {$t}", array_keys( $err ), $err ) ) );
		}
	}

	/** @param array<string,mixed> $d @param string[] $keys */
	private static function insert( array $d, array $keys ): string {
		$xml = '';
		$n   = 0;
		foreach ( $keys as $k ) {
			$p    = self::people( $d, $k );
			$n   += count( $p );
			$xml .= Service::wrap_new( $d['run'] . $k, $p );
		}
		self::call( 'InserimentoAlloggiati', $xml );
		return $n . ( 1 === $n ? ' persona inviata.' : ' persone inviate.' );
	}

	/** @param array<string,mixed> $d */
	private static function update( array $d, string $k, int $later, int $longer ): string {
		$p = self::people( $d, $k, $later, $longer );
		self::call( 'Aggiornamento', Service::wrap_update( $d['run'] . $k, $p ) );
		return count( $p ) . ( 1 === count( $p ) ? ' schedina aggiornata.' : ' schedine aggiornate.' );
	}

	/** @param string[] $ids */
	private static function delete( array $ids ): string {
		self::call( 'Eliminazione', implode( '', array_map( static fn( $i ) => '<Alloggiato Id="' . esc_attr( $i ) . '"/>', $ids ) ) );
		return count( $ids ) . ' schedine cancellate.';
	}

	public static function render(): void {
		$d = self::data();
		echo '<div class="cvm-prove"><h3>Prove</h3><p>Ospiti inventati, solo nell\'ambiente di prova. Una alla volta: dopo ogni invio aspetta che sul portale diventi verde. Le prime dieci sono obbligatorie.</p><ol class="cvm-steps">';
		foreach ( self::STEPS + self::EXTRA as $k => $l ) {
			$s = $d['done'][ $k ] ?? null;
			echo '<li class="' . ( $s ? ( $s['ok'] ? 'is-ok' : 'is-open' ) : 'is-opt' ) . '"><span class="cvm-step-ic" aria-hidden="true">' . ( $s ? ( $s['ok'] ? '✓' : '!' ) : '•' ) . '</span><span><strong>' . esc_html( $k . ' · ' . $l ) . '</strong>' . ( $s ? '<br><small>' . esc_html( $s['note'] ) . '</small>' : '' ) . '</span><button type="button" class="button" data-prova="' . esc_attr( $k ) . '">Invia</button></li>';
		}
		echo '</ol><p><button type="button" class="button-link" data-prova="reset">Ricomincia da capo</button></p><p class="cvm-result" aria-live="polite"></p></div>';
	}
}
