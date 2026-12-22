<?php
namespace CVM\Channels;

use CVM\Channels;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Sync;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Verifica guidata del collegamento Beds24: risponde alla domanda "Beds24 fa
 * davvero quello che serve?" con prove sul proprio account, prima di disdire Smoobu.
 *
 * Ogni controllo dà ok, warn (funziona ma c'è da sistemare), fail o skip.
 * Le prove di scrittura sono facoltative e non cambiano nulla di visibile:
 * un prezzo riscritto uguale e un blocco di una notte su una data lontana,
 * creato e subito cancellato.
 */
final class Beds24Verifier {

	public const RESULT_OPTION = 'cvm_beds24_verify';

	/** @var array<int,array{id:string,label:string,status:string,detail:string}> */
	private array $checks = array();

	/** @var Beds24Client|Beds24Simulator */
	private object $api;

	public function __construct( private Beds24Adapter $adapter ) {
		$this->api = $adapter->api();
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function last(): ?array {
		$r = get_option( self::RESULT_OPTION );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * @return array{ts:int,simulated:bool,write:bool,checks:array<int,array<string,string>>,summary:array<string,int>,credits:float}
	 */
	public function run( bool $write_tests ): array {
		$this->checks = array();
		$sim          = $this->adapter->is_simulated();

		$connected = $this->check_connection();
		if ( $connected ) {
			$this->check_scopes();
			$room_ok  = $this->check_room();
			$bookings = $room_ok ? $this->check_bookings() : null;
			if ( null !== $bookings ) {
				$this->check_guest_data( $bookings );
				$this->check_amounts( $bookings );
				$this->check_channels( $bookings );
			}
			$calendar = $room_ok ? $this->check_rates() : null;
			if ( $room_ok ) {
				$this->check_channel_slots( $calendar );
			}
			if ( $write_tests && $room_ok ) {
				$this->check_rate_write( $calendar );
				$this->check_block_write( $calendar );
			} else {
				$this->add( 'write_rates', 'Scrittura prezzi', 'skip', 'Prova non richiesta.' );
				$this->add( 'write_block', 'Blocco date verso i portali', 'skip', 'Prova non richiesta.' );
			}
			if ( null !== $bookings ) {
				$this->check_messages( $bookings );
			}
		}
		$this->check_webhook();
		$this->check_credits();
		$this->check_sync();

		$summary = array(
			'ok'   => 0,
			'warn' => 0,
			'fail' => 0,
			'skip' => 0,
		);
		foreach ( $this->checks as $c ) {
			++$summary[ $c['status'] ];
		}
		$result = array(
			'ts'        => time(),
			'simulated' => $sim,
			'write'     => $write_tests,
			'checks'    => $this->checks,
			'summary'   => $summary,
			'credits'   => round( (float) $this->api->credits_used, 2 ),
		);
		update_option( self::RESULT_OPTION, $result, false );
		return $result;
	}

	private function add( string $id, string $label, string $status, string $detail ): void {
		$this->checks[] = array(
			'id'     => $id,
			'label'  => $label,
			'status' => $status,
			'detail' => $detail,
		);
	}

	private function check_connection(): bool {
		if ( $this->adapter->is_simulated() ) {
			$this->add( 'connection', 'Collegamento', 'warn', 'Simulazione attiva: la verifica gira sui dati finti. Spegni la simulazione e collega l\'account per la verifica vera.' );
			return true;
		}
		if ( ! $this->api->is_connected() ) {
			$this->add( 'connection', 'Collegamento', 'fail', 'Beds24 non è collegato: inserisci un codice invito al punto 1.' );
			return false;
		}
		try {
			$this->api->get_auth_details();
			$this->add( 'connection', 'Collegamento', 'ok', 'Token valido, rinnovo automatico attivo.' );
			return true;
		} catch ( \Throwable $e ) {
			$this->add( 'connection', 'Collegamento', 'fail', $e->getMessage() );
			return false;
		}
	}

	/**
	 * Cerca la chiave "scopes" ovunque nella risposta: il formato non è documentato in dettaglio.
	 *
	 * @param mixed $node
	 * @return string[]|null
	 */
	private static function find_scopes( $node ): ?array {
		if ( ! is_array( $node ) ) {
			return null;
		}
		foreach ( $node as $k => $v ) {
			if ( 'scopes' === $k ) {
				if ( is_string( $v ) ) {
					return preg_split( '/[\s,]+/', $v, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
				}
				if ( is_array( $v ) ) {
					$out = array();
					foreach ( $v as $kk => $vv ) {
						$out[] = is_string( $vv ) ? $vv : (string) $kk;
					}
					return $out;
				}
			}
			$found = self::find_scopes( $v );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * @param string[] $scopes
	 */
	public static function has_scope( array $scopes, string $access, string $area ): bool {
		$scopes = array_map( 'strtolower', $scopes );
		return in_array( "{$access}:{$area}", $scopes, true ) || in_array( "all:{$area}", $scopes, true ) || in_array( $area, $scopes, true );
	}

	private function check_scopes(): void {
		try {
			$scopes = self::find_scopes( $this->api->get_auth_details() );
		} catch ( \Throwable $e ) {
			$scopes = null;
		}
		if ( null === $scopes ) {
			$this->add( 'scopes', 'Permessi del codice invito', 'warn', 'Beds24 non elenca i permessi: li verifico con le prove qui sotto.' );
			return;
		}
		$needed  = array(
			array( 'read', 'bookings', 'leggere le prenotazioni' ),
			array( 'write', 'bookings', 'creare blocchi e prenotazioni dal sito' ),
			array( 'read', 'bookings-personal', 'leggere nomi e contatti degli ospiti' ),
			array( 'read', 'inventory', 'leggere prezzi e disponibilità' ),
			array( 'write', 'inventory', 'scrivere i prezzi' ),
			array( 'read', 'properties', 'leggere struttura e camere' ),
		);
		$missing = array();
		foreach ( $needed as [ $access, $area, $why ] ) {
			if ( ! self::has_scope( $scopes, $access, $area ) ) {
				$missing[] = "{$access}:{$area} ({$why})";
			}
		}
		$financial = self::has_scope( $scopes, 'read', 'bookings-financial' );
		if ( $missing ) {
			$this->add( 'scopes', 'Permessi del codice invito', 'fail', 'Mancano: ' . implode( ', ', $missing ) . '. Genera un nuovo codice invito con questi permessi e ricollega.' );
		} elseif ( ! $financial ) {
			$this->add( 'scopes', 'Permessi del codice invito', 'warn', 'Tutti quelli necessari, ma manca read:bookings-financial: senza, importi e commissioni non arrivano.' );
		} else {
			$this->add( 'scopes', 'Permessi del codice invito', 'ok', 'Presenti tutti: ' . implode( ', ', $scopes ) . '.' );
		}
	}

	private function check_room(): bool {
		$room = $this->adapter->room_id();
		if ( '' === $room ) {
			$this->add( 'room', 'Struttura e camera', 'fail', 'Nessuna camera scelta: completa il punto 2.' );
			return false;
		}
		try {
			foreach ( $this->api->get_properties() as $p ) {
				foreach ( (array) ( $p['roomTypes'] ?? $p['rooms'] ?? array() ) as $r ) {
					if ( (string) ( $r['id'] ?? '' ) === $room ) {
						$this->add( 'room', 'Struttura e camera', 'ok', sprintf( '%s · %s (camera %s).', (string) ( $p['name'] ?? 'Struttura' ), (string) ( $r['name'] ?? 'Camera' ), $room ) );
						return true;
					}
				}
			}
			$this->add( 'room', 'Struttura e camera', 'fail', sprintf( 'La camera %s non esiste più nell\'account: ricarica le camere e scegline una.', $room ) );
		} catch ( \Throwable $e ) {
			$this->add( 'room', 'Struttura e camera', 'fail', $e->getMessage() );
		}
		return false;
	}

	/**
	 * @return array<int,array<string,mixed>>|null Prenotazioni già convertite.
	 */
	private function check_bookings(): ?array {
		$today = Util::today();
		try {
			$res = $this->adapter->fetch_bookings( Util::add_days( $today, -60 ), Util::add_days( $today, 365 ) );
		} catch ( \Throwable $e ) {
			$this->add( 'bookings', 'Lettura prenotazioni', 'fail', $e->getMessage() );
			return null;
		}
		$items = $res['items'];
		$real  = array_values( array_filter( $items, static fn( $b ) => 'block' !== $b['status'] ) );
		if ( ! $items ) {
			$this->add( 'bookings', 'Lettura prenotazioni', 'warn', 'La lettura funziona ma non ci sono prenotazioni negli ultimi 60 giorni e nei prossimi 12 mesi: i controlli sui dati restano da ripetere quando ne arriva una.' );
		} else {
			$this->add(
				'bookings',
				'Lettura prenotazioni',
				$res['complete'] ? 'ok' : 'warn',
				sprintf( '%d prenotazioni e %d blocchi letti%s.', count( $real ), count( $items ) - count( $real ), $res['complete'] ? '' : ' (lettura interrotta: troppe pagine)' )
			);
		}
		return $real;
	}

	/**
	 * @param array<int,array<string,mixed>> $bookings
	 */
	private function check_guest_data( array $bookings ): void {
		$active = array_values( array_filter( $bookings, static fn( $b ) => 'cancelled' !== $b['status'] ) );
		if ( ! $active ) {
			$this->add( 'guest_data', 'Dati degli ospiti', 'skip', 'Nessuna prenotazione attiva su cui provare.' );
			return;
		}
		$n      = count( $active );
		$names  = count( array_filter( $active, static fn( $b ) => '' !== trim( $b['first_name'] . $b['last_name'] ) ) );
		$emails = count( array_filter( $active, static fn( $b ) => '' !== $b['email'] ) );
		$phones = count( array_filter( $active, static fn( $b ) => '' !== $b['phone'] ) );
		$detail = sprintf( 'Su %d prenotazioni: nome in %d, email in %d, telefono in %d.', $n, $names, $emails, $phones );
		if ( 0 === $names ) {
			$this->add( 'guest_data', 'Dati degli ospiti', 'fail', $detail . ' Nessun nome: manca il permesso read:bookings-personal.' );
		} elseif ( $emails < $n ) {
			$this->add( 'guest_data', 'Dati degli ospiti', 'warn', $detail . ' Airbnb e Booking spesso danno un\'email "alias" o nessuna: i messaggi passeranno dalla chat del portale.' );
		} else {
			$this->add( 'guest_data', 'Dati degli ospiti', 'ok', $detail );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $bookings
	 */
	private function check_amounts( array $bookings ): void {
		$active = array_values( array_filter( $bookings, static fn( $b ) => 'cancelled' !== $b['status'] ) );
		if ( ! $active ) {
			$this->add( 'amounts', 'Importi', 'skip', 'Nessuna prenotazione attiva su cui provare.' );
			return;
		}
		$priced = count( array_filter( $active, static fn( $b ) => (float) $b['total'] > 0 ) );
		$comm   = count( array_filter( $active, static fn( $b ) => (float) $b['commission'] > 0 ) );
		if ( 0 === $priced ) {
			$this->add( 'amounts', 'Importi', 'warn', 'Nessun importo: aggiungi il permesso read:bookings-financial per avere incassi e statistiche.' );
		} else {
			$this->add( 'amounts', 'Importi', 'ok', sprintf( 'Importo presente in %d prenotazioni su %d, commissione in %d.', $priced, count( $active ), $comm ) );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $bookings
	 */
	private function check_channels( array $bookings ): void {
		if ( ! $bookings ) {
			$this->add( 'channels', 'Riconoscimento dei portali', 'skip', 'Nessuna prenotazione su cui provare.' );
			return;
		}
		$counts  = array();
		$unknown = array();
		foreach ( $bookings as $b ) {
			$counts[ $b['channel'] ] = ( $counts[ $b['channel'] ] ?? 0 ) + 1;
			if ( 'other' === $b['channel'] ) {
				$raw       = is_array( $b['raw'] ) ? $b['raw'] : array();
				$unknown[] = trim( (string) ( $raw['apiSource'] ?? '' ) . ' ' . (string) ( $raw['channel'] ?? '' ) . ' ' . (string) ( $raw['referer'] ?? '' ) ) ?: '(vuoto)';
			}
		}
		arsort( $counts );
		$parts = array();
		foreach ( $counts as $ch => $n ) {
			$parts[] = Channels::label( (string) $ch ) . ' ' . $n;
		}
		if ( $unknown ) {
			$this->add( 'channels', 'Riconoscimento dei portali', 'warn', implode( ', ', $parts ) . '. Non riconosciuti: ' . implode( ', ', array_slice( array_unique( $unknown ), 0, 5 ) ) . ' — mandami questi valori e li aggiungo.' );
		} else {
			$this->add( 'channels', 'Riconoscimento dei portali', 'ok', implode( ', ', $parts ) . '.' );
		}
	}

	/**
	 * @return array<int,array<string,mixed>> Voci di calendario lette (grezze).
	 */
	private function check_rates(): array {
		$today = Util::today();
		$slot  = 'price' . max( 1, min( 16, (int) Settings::get( 'beds24.price_slot', 1 ) ) );
		try {
			$rooms = $this->api->get_calendar( $this->adapter->room_id(), $today, Util::add_days( $today, 400 ) );
		} catch ( \Throwable $e ) {
			$this->add( 'rates', 'Prezzi e disponibilità', 'fail', $e->getMessage() );
			return array();
		}
		$entries = array();
		foreach ( $rooms as $room ) {
			foreach ( (array) ( $room['calendar'] ?? array() ) as $e ) {
				$entries[] = $e;
			}
		}
		$days = $this->adapter->with_availability( $this->adapter->fetch_rates_from( $entries, $today, Util::add_days( $today, 400 ) ), $today, Util::add_days( $today, 400 ) );
		$n    = count( $days );
		if ( 0 === $n ) {
			$this->add( 'rates', 'Prezzi e disponibilità', 'warn', 'Il calendario di Beds24 è vuoto per i prossimi mesi: imposta i prezzi base in Beds24 (o con il calendario qui).' );
			return $entries;
		}
		$priced = count( array_filter( $days, static fn( $d ) => null !== $d['price'] ) );
		$min    = count( array_filter( $days, static fn( $d ) => null !== $d['min_stay'] ) );
		$avail  = count( array_filter( $days, static fn( $d ) => null !== $d['available'] ) );
		if ( 0 === $priced ) {
			$other = array();
			foreach ( $entries as $e ) {
				foreach ( $e as $k => $v ) {
					if ( preg_match( '/^price(\d+)$/', (string) $k ) && is_numeric( $v ) && (float) $v > 0 ) {
						$other[ $k ] = true;
					}
				}
			}
			$hint = $other ? ' Ci sono prezzi in: ' . implode( ', ', array_keys( $other ) ) . ' — scegli quello giusto nelle opzioni avanzate.' : '';
			$this->add( 'rates', 'Prezzi e disponibilità', 'fail', sprintf( 'Nessun prezzo nello slot %s.%s', $slot, $hint ) );
		} else {
			$this->add( 'rates', 'Prezzi e disponibilità', $avail ? 'ok' : 'warn', sprintf( '%d giorni letti: prezzo in %d, soggiorno minimo in %d, disponibilità in %d.', $n, $priced, $min, $avail ) );
		}
		return $entries;
	}

	/**
	 * Ogni portale con prezzo dedicato deve avere pieno il suo prezzo giornaliero.
	 *
	 * @param array<int,array<string,mixed>>|null $entries
	 */
	private function check_channel_slots( ?array $entries ): void {
		$rules = \CVM\Pricing\ChannelPricing::rules();
		if ( ! $rules ) {
			$this->add( 'channel_prices', 'Prezzi per portale', 'skip', 'Nessun portale con prezzo dedicato: tutti ricevono il prezzo base.' );
			return;
		}
		$today = Util::today();
		$limit = Util::add_days( $today, 60 );
		$empty = array();
		foreach ( $rules as $ch => $r ) {
			$key   = 'price' . $r['slot'];
			$found = 0;
			$days  = 0;
			foreach ( (array) $entries as $e ) {
				$from = Util::to_date( (string) ( $e['from'] ?? '' ) );
				if ( '' === $from || $from > $limit ) {
					continue;
				}
				++$days;
				if ( isset( $e[ $key ] ) && is_numeric( $e[ $key ] ) && (float) $e[ $key ] > 0 ) {
					++$found;
				}
			}
			if ( 0 === $found ) {
				$empty[] = $r['label'] . ' (prezzo giornaliero ' . $r['slot'] . ')';
			}
		}
		if ( $empty ) {
			$this->add( 'channel_prices', 'Prezzi per portale', 'warn', 'Vuoti nei prossimi 60 giorni: ' . implode( ', ', $empty ) . '. Premi "Reinvia i prezzi" in Prezzi → Portali.' );
		} else {
			$this->add( 'channel_prices', 'Prezzi per portale', 'ok', 'Pieni i prezzi giornalieri di ' . implode( ', ', array_map( static fn( $r ) => $r['label'] . ' (' . $r['slot'] . ')', $rules ) ) . '. Controlla in Beds24 che ognuno sia collegato solo al suo portale.' );
		}
	}

	/**
	 * Riscrive su un giorno lontano lo stesso prezzo che c'è già: prova i permessi senza cambiare nulla.
	 *
	 * @param array<int,array<string,mixed>>|null $entries
	 */
	private function check_rate_write( ?array $entries ): void {
		$today = Util::today();
		$days  = $this->adapter->fetch_rates_from( (array) $entries, Util::add_days( $today, 300 ), Util::add_days( $today, 400 ) );
		$pick  = null;
		foreach ( $days as $d => $v ) {
			if ( null !== $v['price'] ) {
				$pick = $d;
				break;
			}
		}
		if ( null === $pick ) {
			$this->add( 'write_rates', 'Scrittura prezzi', 'skip', 'Nessun prezzo tra 10 e 13 mesi da oggi da riscrivere uguale.' );
			return;
		}
		try {
			$this->adapter->push_rates(
				array(
					$pick => array(
						'price'    => $days[ $pick ]['price'],
						'min_stay' => $days[ $pick ]['min_stay'],
					),
				)
			);
			$this->add( 'write_rates', 'Scrittura prezzi', 'ok', sprintf( 'Riscritto il prezzo del %s (%s, invariato).', Util::format_date_it( $pick ), Util::money( (float) $days[ $pick ]['price'] ) ) );
		} catch ( \Throwable $e ) {
			$this->add( 'write_rates', 'Scrittura prezzi', 'fail', $e->getMessage() . ' Serve il permesso write:inventory.' );
		}
	}

	/**
	 * Crea e cancella subito un blocco di una notte su una data libera lontana.
	 *
	 * @param array<int,array<string,mixed>>|null $entries
	 */
	private function check_block_write( ?array $entries ): void {
		$today = Util::today();
		$from  = Util::add_days( $today, 300 );
		$to    = Util::add_days( $today, 400 );
		$days  = $this->adapter->with_availability( $this->adapter->fetch_rates_from( (array) $entries, $from, $to ), $from, $to );
		$busy  = array();
		foreach ( Bookings::in_range( $from, $to ) as $b ) {
			for ( $d = $b['arrival']; $d < $b['departure']; $d = Util::add_days( $d, 1 ) ) {
				$busy[ $d ] = true;
			}
		}
		$pick = null;
		for ( $d = $from; $d < $to; $d = Util::add_days( $d, 1 ) ) {
			if ( ! isset( $busy[ $d ] ) && false !== ( $days[ $d ]['available'] ?? null ) ) {
				$pick = $d;
				break;
			}
		}
		if ( null === $pick ) {
			$this->add( 'write_block', 'Blocco date verso i portali', 'skip', 'Nessuna notte libera tra 10 e 13 mesi da oggi.' );
			return;
		}
		try {
			$id = $this->adapter->create_block( $pick, Util::add_days( $pick, 1 ), 'Prova Casa Volterra Manager: si cancella da sola' );
		} catch ( \Throwable $e ) {
			$this->add( 'write_block', 'Blocco date verso i portali', 'fail', $e->getMessage() . ' Serve il permesso write:bookings.' );
			return;
		}
		try {
			$this->adapter->cancel_booking( $id );
			$this->add( 'write_block', 'Blocco date verso i portali', 'ok', sprintf( 'Creato e cancellato un blocco sulla notte del %s (ID Beds24 %s).', Util::format_date_it( $pick ), $id ) );
		} catch ( \Throwable $e ) {
			$this->add( 'write_block', 'Blocco date verso i portali', 'warn', sprintf( 'Il blocco %s del %s è stato creato ma non cancellato: toglilo a mano in Beds24. %s', $id, Util::format_date_it( $pick ), $e->getMessage() ) );
		}
	}

	/**
	 * @param array<int,array<string,mixed>> $bookings
	 */
	private function check_messages( array $bookings ): void {
		$per_channel = array();
		foreach ( $bookings as $b ) {
			if ( in_array( $b['channel'], array( 'airbnb', 'booking', 'vrbo' ), true ) && ! isset( $per_channel[ $b['channel'] ] ) && 'cancelled' !== $b['status'] ) {
				$per_channel[ $b['channel'] ] = $b;
			}
		}
		if ( ! $per_channel ) {
			$this->add( 'messages', 'Messaggi con gli ospiti', 'skip', 'Nessuna prenotazione da Airbnb, Booking o Vrbo su cui provare la lettura.' );
			return;
		}
		$ok   = array();
		$fail = array();
		foreach ( $per_channel as $ch => $b ) {
			try {
				$n    = count( $this->api->get_messages( (string) $b['external_id'] ) );
				$ok[] = Channels::label( $ch ) . " ({$n} messaggi)";
			} catch ( \Throwable $e ) {
				$fail[] = Channels::label( $ch ) . ': ' . $e->getMessage();
			}
		}
		$note = ' Le prenotazioni Vrbo nate su Expedia non hanno la chat.';
		if ( $fail ) {
			$this->add( 'messages', 'Messaggi con gli ospiti', $ok ? 'warn' : 'fail', 'Lettura riuscita: ' . ( $ok ? implode( ', ', $ok ) : 'nessuna' ) . '. Errori: ' . implode( '; ', $fail ) . '.' );
		} else {
			$this->add( 'messages', 'Messaggi con gli ospiti', 'ok', 'Lettura riuscita: ' . implode( ', ', $ok ) . '. L\'invio si prova dalla fase 4, su una prenotazione vera.' . $note );
		}
	}

	private function check_webhook(): void {
		$state = Beds24Client::state();
		$ts    = (int) ( $state['webhook_confirmed'] ?? 0 );
		if ( $this->adapter->is_simulated() ) {
			$this->add( 'webhook', 'Notifiche immediate', 'skip', 'In simulazione non arrivano webhook.' );
		} elseif ( 0 === $ts ) {
			$this->add( 'webhook', 'Notifiche immediate', 'warn', 'Nessun webhook ricevuto finora. Funziona lo stesso (controllo ogni pochi minuti), ma con il webhook le nuove prenotazioni arrivano subito: chiedi al supporto Beds24 di attivarlo (punto 3).' );
		} else {
			$age = time() - $ts;
			$this->add( 'webhook', 'Notifiche immediate', $age < 14 * DAY_IN_SECONDS ? 'ok' : 'warn', 'Ultimo webhook ricevuto ' . human_time_diff( $ts ) . ' fa.' );
		}
	}

	private function check_credits(): void {
		$limits = $this->api->limits ?: (array) ( Beds24Client::state()['limits'] ?? array() );
		$used   = round( (float) $this->api->credits_used, 1 );
		if ( ! isset( $limits['remaining'] ) || null === $limits['remaining'] ) {
			$this->add( 'credits', 'Limite di chiamate', 'skip', 'Beds24 non ha indicato i crediti rimasti.' );
			return;
		}
		$rem = (float) $limits['remaining'];
		$this->add(
			'credits',
			'Limite di chiamate',
			$rem >= 30 ? 'ok' : 'warn',
			sprintf( 'Questa verifica ha usato %s crediti; ne restano %s nella finestra di 5 minuti.%s', $used, $rem, $rem < 30 ? ' Pochi: allunga l\'intervallo di sincronizzazione o chiedi a Beds24 un limite più alto.' : '' )
		);
	}

	private function check_sync(): void {
		$state = Sync::state();
		$last  = (string) ( $state['last_success'] ?? '' );
		$cron  = (bool) get_transient( 'cvm_cron_seen' );
		if ( '' === $last ) {
			$this->add( 'sync', 'Sincronizzazione automatica', 'warn', 'Nessuna sincronizzazione riuscita finora: premi "Sincronizza ora".' );
			return;
		}
		$age = time() - Util::mysql_to_ts( $last );
		if ( ! $cron ) {
			$this->add( 'sync', 'Sincronizzazione automatica', 'warn', 'Il controllo periodico di WordPress non risulta attivo nell\'ultima ora: se il sito ha poche visite, imposta un cron di sistema sul server.' );
		} elseif ( $age > 2 * HOUR_IN_SECONDS ) {
			$this->add( 'sync', 'Sincronizzazione automatica', 'warn', 'Ultima sincronizzazione riuscita ' . human_time_diff( time() - $age ) . ' fa.' );
		} else {
			$this->add( 'sync', 'Sincronizzazione automatica', 'ok', 'Ultima sincronizzazione riuscita ' . human_time_diff( time() - $age ) . ' fa.' );
		}
	}
}
