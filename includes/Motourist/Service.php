<?php
namespace CVM\Motourist;

use CVM\Checkin\Service as Checkin;
use CVM\Checkin\Store;
use CVM\Checkin\Tax;
use CVM\Crypto;
use CVM\GoLive;
use CVM\Log;
use CVM\Police\Service as Police;
use CVM\Police\Tables;
use CVM\Repo\Bookings;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Statistiche e imposta per il Comune, dagli stessi dati del check-in. */
final class Service {

	public const LABELS  = array( '' => 'Da inviare', 'error' => 'Da correggere', 'sending' => 'Invio in corso', 'sent' => 'Inviata', 'stale' => 'Da aggiornare', 'uncertain' => 'Esito incerto', 'manual' => 'Inviata dal portale' );
	private const RULES  = 'cvm_motourist_rules';
	public const TOURISM = array( '' => 'Non indicare', 'Arte e cultura' => 'Arte e cultura', 'Enogastronomia' => 'Enogastronomia', 'Altro' => 'Altro' );
	public const MEANS   = array( '' => 'Non indicare', 'Auto' => 'Auto', 'Treno' => 'Treno', 'Altro' => 'Altro' );

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		$s = array(
			'motourist.url'       => array( 'type' => 'url', 'default' => '', 'label' => 'Indirizzo del web service', 'help' => 'Lo assegna ws.unicom.uno dopo la registrazione: prima quello di prova, poi quello vero.' ),
			'motourist.channel'   => array( 'type' => 'text', 'default' => '', 'label' => 'Codice del canale' ),
			'motourist.structure' => array( 'type' => 'text', 'default' => '', 'label' => 'Codice della struttura', 'help' => 'Si compila da solo quando premi Collega.' ),
			'motourist.send_tax'  => array( 'type' => 'bool', 'default' => true, 'label' => 'Manda anche l\'imposta di soggiorno' ),
			'motourist.tourism'   => array( 'type' => 'select', 'default' => '', 'options' => self::TOURISM, 'label' => 'Motivo del viaggio' ),
			'motourist.means'     => array( 'type' => 'select', 'default' => '', 'options' => self::MEANS, 'label' => 'Mezzo di trasporto' ),
		);
		$s['motourist.exercise'] = array( 'type' => 'text', 'default' => '', 'label' => 'Codice esercizio', 'help' => 'Vuoto = uguale al codice della struttura.' );
		foreach ( array( 'child', 'resident', 'hospital', 'group', 'student', 'other' ) as $k ) {
			$s[ "motourist.code_{$k}" ] = array( 'type' => 'text', 'default' => 'child' === $k ? 'MN' : ( 'resident' === $k ? 'RES' : '' ), 'label' => 'Codice esenzione: ' . ( 'other' === $k ? 'le tue aggiuntive' : Tax::label( $k ) ) );
		}
		return $s;
	}

	/** @return array<string,string> */
	public static function rules(): array {
		return (array) get_option( self::RULES, array() );
	}

	/** Codici veri del canale, struttura e prova in un colpo solo. Se qualcosa non va, resta tutto come prima. */
	public static function setup( string $url, string $user, string $pass, string $id = '', string $key = '' ): string {
		[ $url, $user, $pass ] = array( trim( $url ), trim( $user ), trim( $pass ) );
		[ $id, $key ]           = array( strtoupper( trim( $id ) ), trim( $key ) );
		$pass                  = '' !== $pass ? $pass : ( str_ends_with( (string) Settings::get( 'motourist.channel', '' ), '_stg' ) ? '' : Secrets::get( 'motourist_channel' ) );
		if ( '' === $url || '' === $user || '' === $pass ) {
			throw new \RuntimeException( 'Mancano i dati di Unicom: compila le caselle 3, 4 e 5.' );
		}
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
			throw new \RuntimeException( '3 · L\'indirizzo deve iniziare con https://' );
		}
		if ( str_contains( $url, '//ws2.' ) || str_contains( $url, '//test.' ) ) {
			throw new \RuntimeException( '3 · Questo è l\'indirizzo di prova. Copia quello nella parte Produzione della Dashboard.' );
		}
		if ( str_ends_with( $user, '_stg' ) ) {
			throw new \RuntimeException( '4 · Questo è l\'utente di prova, perché finisce con _stg. Copia quello nella parte Produzione della Dashboard.' );
		}
		if ( str_starts_with( $id, 'SBX' ) ) {
			throw new \RuntimeException( '1 · Questa è la struttura di prova. Copia quella che vedi su Motourist.' );
		}
		$old = array( Settings::get( 'motourist.url', '' ), Settings::get( 'motourist.channel', '' ), Settings::get( 'motourist.structure', '' ), Settings::get( 'motourist.exercise', '' ), Secrets::get( 'motourist_channel' ), Secrets::get( 'motourist_structure' ) );
		try {
			Settings::update( array( 'motourist' => array( 'url' => $url, 'channel' => $user ) ) );
			Secrets::set( 'motourist_channel', $pass );
			if ( '' !== $id && ( '' !== $key || ( $id === $old[2] && '' !== $old[5] ) ) ) {
				Settings::update( array( 'motourist' => array( 'structure' => $id, 'exercise' => $id === $old[2] ? $old[3] : '' ) ) );
				Secrets::set( 'motourist_structure', '' !== $key ? $key : $old[5] );
				$a = 'Struttura collegata: ' . $id . '.';
			} else {
				$a = self::link();
			}
			self::connect();
			return $a . ' Collegamento con il Comune riuscito.';
		} catch ( \Throwable $e ) {
			Settings::update( array( 'motourist' => array( 'url' => $old[0], 'channel' => $old[1], 'structure' => $old[2], 'exercise' => $old[3] ) ) );
			Secrets::set( 'motourist_channel', $old[4] );
			Secrets::set( 'motourist_structure', $old[5] );
			throw $e;
		}
	}

	/** Prende da Unicom codice e password della struttura che ha scelto questo gestionale. */
	public static function link(): string {
		if ( '' === (string) Settings::get( 'motourist.channel', '' ) || ! Secrets::has( 'motourist_channel' ) ) {
			throw new \RuntimeException( 'Prima salva codice e password del canale.' );
		}
		if ( str_ends_with( (string) Settings::get( 'motourist.channel', '' ), '_stg' ) ) {
			throw new \RuntimeException( 'Questo è il canale di prova: serve quello vero.' );
		}
		$all = array_values( array_filter( ( new Client() )->structures(), static fn( $s ) => $s['active'] && '' !== $s['id'] && '' !== $s['password'] ) );
		if ( ! $all ) {
			throw new \RuntimeException( 'Il canale funziona, ma su Motourist nessuna struttura ha ancora scelto questo gestionale.' );
		}
		if ( count( $all ) > 1 ) {
			throw new \RuntimeException( 'Unicom restituisce più strutture (' . implode( ', ', array_column( $all, 'id' ) ) . '): scrivi a mano quella giusta.' );
		}
		Settings::update( array( 'motourist' => array( 'structure' => $all[0]['id'], 'exercise' => $all[0]['exercise'] === $all[0]['id'] ? '' : $all[0]['exercise'] ) ) );
		Secrets::set( 'motourist_structure', $all[0]['password'] );
		Log::info( 'motourist', 'Struttura collegata', array( 'codice' => $all[0]['id'] ) );
		return 'Struttura collegata: ' . $all[0]['id'] . '.';
	}

	/** Dichiara o revoca un mese senza ospiti. @param string $ym AAAA-MM */
	public static function empty_month( string $ym, bool $revoke ): string {
		if ( ! preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $ym ) ) {
			throw new \RuntimeException( 'Scegli un mese.' );
		}
		if ( ! GoLive::live() ) {
			throw new \RuntimeException( GoLive::WHY );
		}
		if ( ! Client::configured() || Certification::sandbox() ) {
			throw new \RuntimeException( 'Prima collega la struttura vera.' );
		}
		$first = $ym . '-01';
		$last  = gmdate( 'Y-m-t', (int) strtotime( $first . ' UTC' ) );
		if ( ! $revoke && $last >= Util::today() ) {
			throw new \RuntimeException( 'Si dichiara solo un mese già finito.' );
		}
		foreach ( $revoke ? array() : Bookings::in_range( $first, Util::add_days( $last, 1 ) ) as $b ) {
			if ( 'confirmed' === $b['status'] && ! Police::is_test( $b ) && $b['arrival'] <= $last && $b['departure'] > $first ) {
				throw new \RuntimeException( 'In quel mese c\'è almeno una prenotazione: non è un mese senza ospiti.' );
			}
		}
		$r = ( new Client() )->month( $revoke ? 'EliminazioneEvento' : 'InserimentoEvento', (int) substr( $ym, 0, 4 ), (int) substr( $ym, 5 ), $revoke ? '' : 'MovimentoNullo' );
		if ( 'duplicato' === $r['state'] ) {
			return 'Quel mese era già dichiarato.';
		}
		if ( 'ok' !== $r['state'] ) {
			throw new \RuntimeException( $revoke && 'non_trovato' === $r['state'] ? 'Quel mese non era dichiarato.' : 'Il Comune non ha accettato: ' . ( implode( ' · ', $r['errors'] ) ?: 'risposta non riconosciuta' ) );
		}
		Log::info( 'motourist', $revoke ? 'Mese senza ospiti revocato' : 'Mese senza ospiti dichiarato', array( 'mese' => $ym ) );
		return $revoke ? 'Dichiarazione tolta.' : 'Mese senza ospiti dichiarato.';
	}

	public static function connect(): string {
		$town = Tables::town( 'Volterra', 'PI' );
		if ( '' === $town ) {
			throw new \RuntimeException( 'Prima collega Alloggiati Web e scarica le tabelle ufficiali: i codici sono gli stessi.' );
		}
		$r = ( new Client() )->rules( $town );
		update_option( self::RULES, $r, false );
		return 'Collegato a Motourist. ' . ( $r ? count( $r ) . ' esenzioni previste dal Comune.' : 'Il Comune non ha pubblicato le esenzioni: chiedi i codici all\'ufficio tributi.' );
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $row
	 * @return array{people:array<int,string>,problems:array<int,array<string,mixed>>}
	 */
	public static function build( array $b, array $row ): array {
		$fix = (array) json_decode( Crypto::decrypt( (string) ( $row['police_fix'] ?? '' ) ), true );
		$all = array_values( Store::guests( $row ) );
		$bad = array();
		$out = array();
		$on  = empty( $b['no_tax'] ) && Settings::get( 'checkin.tax_enabled', true ) && Settings::get( 'motourist.send_tax', true ) && ! Settings::get( 'checkin.tax_by_' . $b['channel'], false );
		foreach ( $all as $i => $g ) {
			// Chi non ha indicato una residenza diversa abita dove abita l'ospite principale.
			$home = '' !== (string) ( $g['residence_country'] ?? '' ) ? $g : $all[0];
			$from = array( 'residence_country' => (string) ( $home['residence_country'] ?? '' ), 'residence_town' => (string) ( $home['residence_town'] ?? '' ), 'residence_prov' => (string) ( $home['residence_prov'] ?? '' ) );
			$src  = $home === $g ? $i : 0;
			$find = static function ( array $d, string $k, bool $state, string $label, int $at ) use ( $fix, &$bad ): string {
				$c = $fix[ "$at.$k" ] ?? '';
				$p = $state ? '' : (string) $d[ str_replace( '_town', '_prov', $k ) ];
				$c = '' !== $c && Tables::valid( $c, $state ) ? $c : ( $state ? Tables::state( (string) $d[ $k ] ) : Tables::town( (string) $d[ $k ], $p ) );
				if ( '' === $c ) {
					$bad[ "$at.$k" ] = array( 'key' => "$at.$k", 'label' => 'Persona ' . ( $at + 1 ) . ': ' . $label . ' non trovato nella tabella ufficiale', 'value' => '' !== (string) $d[ $k ] ? $d[ $k ] . ( $p ? " ({$p})" : '' ) : 'niente', 'options' => Tables::options( $state, (string) $d[ $k ], $p ) );
				}
				return $c;
			};
			$place = static function ( string $tag, array $d, string $pre, string $label, int $at ) use ( $find, $fix ): string {
				$st = $find( $d, $pre . '_country', true, 'Stato di ' . $label, $at );
				if ( '100000100' !== $st ) {
					return "<{$tag}><Estero Stato=\"{$st}\"/></{$tag}>";
				}
				$c = $find( $d, $pre . '_town', false, 'comune di ' . $label, $at );
				return "<{$tag}><Italia CodiceComune=\"{$c}\" Provincia=\"" . substr( $c, 0, 6 ) . "\" Stato=\"100000100\"/></{$tag}>";
			};
			$x = '<DataDiArrivo>' . $b['arrival'] . '</DataDiArrivo><DataDiPartenza>' . $b['departure'] . '</DataDiPartenza><DataDiNascita>' . $g['birth'] . '</DataDiNascita><Sesso>' . ( 'M' === $g['sex'] ? 1 : 2 ) . '</Sesso>'
				. $place( 'Provenienza', $from, 'residence', 'residenza', $src )
				. $place( 'Nascita', $g, 'birth', 'nascita', $i )
				. '<Cittadinanza Stato="' . $find( $g, 'citizenship', true, 'Stato di cittadinanza', $i ) . '"/>';
			if ( isset( $g['tax'] ) ) { // Importo, notti ed esenzione decisi a mano.
				$tx = (array) $g['tax'];
				$x .= '<ImpostaDiSoggiorno>' . ( ! empty( $tx['code'] ) ? '<CodiceImpostaSoggiorno>' . esc_html( (string) $tx['code'] ) . '</CodiceImpostaSoggiorno>' : '' )
					. ( isset( $tx['rate'] ) ? '<ValoreImpostaUnitaria>' . number_format( (float) $tx['rate'], 2, '.', '' ) . '</ValoreImpostaUnitaria>' : '' )
					. ( isset( $tx['nights'] ) ? '<NottiImponibili>' . (int) $tx['nights'] . '</NottiImponibili>' : '' ) . '</ImpostaDiSoggiorno>';
			} elseif ( $on ) {
				$why = Tax::reason( $g, (string) $b['arrival'] );
				if ( '' !== $why ) {
					$code = trim( (string) Settings::get( 'motourist.code_' . ( isset( Tax::LABELS[ $why ] ) ? $why : 'other' ), '' ) );
					if ( '' === $code ) {
						$bad[ "$i.exempt" ] = array( 'key' => '', 'label' => 'Persona ' . ( $i + 1 ) . ': manca il codice del Comune per l\'esenzione "' . Tax::label( $why ) . '"', 'value' => 'scrivilo in Collegamenti', 'options' => array() );
					}
					$x .= '<ImpostaDiSoggiorno><CodiceImpostaSoggiorno>' . esc_html( $code ) . '</CodiceImpostaSoggiorno></ImpostaDiSoggiorno>';
				} else {
					$x .= '<ImpostaDiSoggiorno><ValoreImpostaUnitaria>' . number_format( Tax::rate( (string) $b['arrival'] ), 2, '.', '' ) . '</ValoreImpostaUnitaria><NottiImponibili>' . min( Util::nights( $b['arrival'], $b['departure'] ), (int) Settings::get( 'checkin.tax_max_nights', 5 ) ) . '</NottiImponibili></ImpostaDiSoggiorno>';
				}
			}
			$t  = (string) Settings::get( 'motourist.tourism', '' );
			$m  = (string) Settings::get( 'motourist.means', '' );
			$x .= '<CampiStatistici>' . ( $t ? "<TipoTurismo>{$t}</TipoTurismo>" : '' ) . ( $m ? "<MezzoDiTrasporto>{$m}</MezzoDiTrasporto>" : '' ) . '<TipoPrenotazione>' . ( in_array( $b['channel'], array( 'airbnb', 'booking', 'vrbo', 'expedia' ), true ) ? 'Portale' : ( 'direct' === $b['channel'] ? 'Sito web privato' : 'Altro' ) ) . '</TipoPrenotazione></CampiStatistici>';
			$out[] = '<Ospite Id="' . self::id( self::ref( $b, $row ), $i ) . '" IdCamera="' . (int) ( $g['room'] ?? 1 ) . '" TipoAlloggiato="' . $g['role'] . '"{grp}>' . $x . '</Ospite>';
		}
		return array( 'people' => $out, 'problems' => array_values( $bad ) );
	}

	/** Impronta dei dati inviati, senza i campi statistici: cambiarli nelle impostazioni non riapre il passato. @param string[] $people */
	private static function hash( array $people ): string {
		return md5( (string) preg_replace( '#<CampiStatistici>.*?</CampiStatistici>#', '', implode( '', $people ) ) );
	}

	/** Resta quello del primo invio anche se la prenotazione cambia sorgente. @param array<string,mixed> $b @param array<string,mixed> $row */
	private static function ref( array $b, array $row ): string {
		return (string) $row['stat_ref'] ?: 'CVM' . (int) $b['id'];
	}

	public static function id( string $ref, int $i ): string {
		return $ref . '-' . ( $i + 1 );
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $row */
	public static function status( array $b, array $row ): string {
		$s = (string) ( $row['stat_status'] ?? '' );
		if ( 'sending' === $s && (string) $row['stat_at'] < Util::ts_to_mysql( time() - 10 * MINUTE_IN_SECONDS ) ) {
			return 'uncertain';
		}
		if ( 'sent' === $s && '' !== (string) $row['stat_hash'] && Store::guests( $row ) ) {
			$x = self::build( $b, $row );
			return $x['problems'] || self::hash( $x['people'] ) === $row['stat_hash'] ? 'sent' : 'stale'; // Date o dati cambiati dopo l'invio.
		}
		return $s;
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $s */
	public static function blocker( array $b, array $s ): string {
		if ( Police::is_test( $b ) ) {
			return 'È una prova: non si invia al Comune.';
		}
		if ( ! GoLive::live() ) {
			return GoLive::WHY;
		}
		if ( ! Client::configured() ) {
			return 'Motourist da collegare.';
		}
		if ( Certification::sandbox() ) {
			return 'Motourist è ancora collegato all\'ambiente di prova: gli ospiti veri non si inviano.';
		}
		if ( ! in_array( self::status( $b, $s['row'] ), array( '', 'error', 'stale' ), true ) ) {
			return self::LABELS[ self::status( $b, $s['row'] ) ] . '.';
		}
		if ( ! $s['submitted'] ) {
			return 'L\'ospite non ha ancora inserito i dati.';
		}
		if ( Settings::get( 'checkin.require_id', true ) && ! $s['identified'] ) {
			return 'Prima accetta i documenti dell\'ospite.';
		}
		return $b['arrival'] > Util::today() ? 'Si invia dal giorno di arrivo.' : '';
	}

	/** @param string[] $people */
	public static function wrap_new( string $grp, array $people ): string {
		$ppl = str_replace( '{grp}', '', implode( '', $people ) );
		return count( $people ) > 1 ? "<Gruppo IdGruppo=\"{$grp}\">{$ppl}</Gruppo>" : "<OspiteSingolo>{$ppl}</OspiteSingolo>";
	}

	/** @param string[] $people */
	public static function wrap_update( string $grp, array $people ): string {
		return str_replace( '{grp}', count( $people ) > 1 ? " IdGruppo=\"{$grp}\"" : '', implode( '', $people ) );
	}

	/** @param array<string,mixed> $b @return array{ok:bool,message:string} */
	public static function send( array $b ): array {
		global $wpdb;
		$id  = (int) $b['id'];
		$s   = Checkin::state( $b );
		$why = self::blocker( $b, $s );
		if ( '' !== $why ) {
			return array( 'ok' => false, 'message' => $why );
		}
		$new = 'stale' !== self::status( $b, $s['row'] );
		$old = (string) $s['row']['stat_status'];
		if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . Store::table() . " SET stat_status = 'sending', stat_at = %s WHERE booking_id = %d AND stat_status = %s", Util::now_mysql(), $id, $old ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			return array( 'ok' => false, 'message' => 'Un altro invio è già in corso.' );
		}
		$end = static function ( string $st, string $note, string $hash = '' ) use ( $id, $b ): array {
			Store::put( $id, array( 'stat_status' => $st, 'stat_at' => Util::now_mysql(), 'stat_note' => $note ) + ( '' !== $hash ? array( 'stat_hash' => $hash, 'stat_ref' => self::ref( array( 'id' => $id ), Store::get( $id ) ) ) : array() ) );
			Log::write( 'sent' === $st ? 'info' : 'error', 'motourist', 'Comune: ' . self::LABELS[ $st ], array( 'booking_id' => $id, 'esito' => $note ) );
			do_action( 'cvm_office', 'dati al Comune', $b, '' !== $hash, $note ); // Solo l'invio riuscito ha l'impronta.
			return array( 'ok' => 'sent' === $st, 'message' => $note );
		};
		$back = $new ? 'error' : 'sent'; // Un aggiornamento fallito lascia sul portale la versione di prima.
		$x    = self::build( $b, $s['row'] );
		if ( $x['problems'] ) {
			return $end( $back, 'Alcuni dati non corrispondono alle tabelle ufficiali: correggili qui.' );
		}
		$grp = self::ref( $b, $s['row'] );
		if ( $new ) {
			$xml = self::wrap_new( $grp, $x['people'] );
		} else {
			$xml = self::wrap_update( $grp, $x['people'] );
		}
		$c = new Client();
		try {
			$err = Client::errors( $c->call( $new ? 'InserimentoAlloggiati' : 'Aggiornamento', $xml ) );
		} catch ( \Throwable $e ) {
			return $end( $new ? 'uncertain' : 'sent', $e->getMessage() );
		}
		if ( $err ) {
			return $end( $back, implode( ' · ', $err ) );
		}
		// Rilettura: conta ciò che il portale ha davvero registrato.
		try {
			$have = $c->ids( Util::add_days( (string) $b['arrival'], -1 ), (string) $b['arrival'] );
			$want = array_map( static fn( $i ) => self::id( $grp, $i ), array_keys( $x['people'] ) );
			if ( array_diff( $want, $have ) ) {
				return $end( 'uncertain', 'Il portale ha accettato l\'invio, ma non mostra tutte le persone: controlla su Motourist.' );
			}
			$note = count( $want ) . ' persone registrate, controllate sul portale.';
		} catch ( \Throwable $e ) {
			$note = 'Inviata. Non sono riuscito a rileggerla sul portale: ' . $e->getMessage();
		}
		return $end( 'sent', $note, self::hash( $x['people'] ) );
	}

	/** Prenotazione cancellata o invio sbagliato. @param array<string,mixed> $b @return array{ok:bool,message:string} */
	public static function remove( array $b ): array {
		$row = Store::get( (int) $b['id'] );
		$n   = count( Store::guests( $row ) );
		if ( 'sent' !== (string) $row['stat_status'] || ! $n ) {
			return array( 'ok' => false, 'message' => 'Non risulta inviata.' );
		}
		$x = '';
		for ( $i = 0; $i < $n; $i++ ) {
			$x .= '<Alloggiato Id="' . self::id( self::ref( $b, $row ), $i ) . '"/>';
		}
		try {
			$err = Client::errors( ( new Client() )->call( 'Eliminazione', $x ) );
		} catch ( \Throwable $e ) {
			$err = array( $e->getMessage() );
		}
		if ( $err ) {
			return array( 'ok' => false, 'message' => implode( ' · ', $err ) );
		}
		Store::put( (int) $b['id'], array( 'stat_status' => '', 'stat_note' => 'Tolta dal portale del Comune.', 'stat_hash' => '' ) );
		Log::info( 'motourist', 'Tolta dal portale del Comune', array( 'booking_id' => (int) $b['id'] ) );
		return array( 'ok' => true, 'message' => 'Tolta dal portale del Comune.' );
	}

	/** Invio automatico: arrivi degli ultimi 30 giorni, un tentativo ogni 3 ore. */
	public static function tick(): void {
		if ( ! GoLive::live() || 'auto' !== Settings::get( 'police.mode', 'manual' ) || ! Client::configured() ) {
			return;
		}
		$n = 0;
		foreach ( Police::arrivals( 30, 1 ) as $b ) {
			$s   = Checkin::state( $b );
			$old = (string) $s['row']['stat_at'];
			if ( $n < 5 && $b['arrival'] <= Util::today() && ( '' === $old || $old < Util::ts_to_mysql( time() - 3 * HOUR_IN_SECONDS ) ) && '' === self::blocker( $b, $s ) ) {
				++$n;
				self::send( $b );
			}
		}
	}
}
