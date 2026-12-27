<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Impostazioni guidate da uno schema: ogni voce ha tipo, valore predefinito,
 * etichetta e aiuto. Le maschere dell'area admin e la validazione usano lo
 * stesso schema, quindi aggiungere un'opzione significa aggiungere una riga qui.
 */
final class Settings {

	public const OPTION = 'cvm_settings';

	/** @var array<string,mixed>|null */
	private static ?array $cache = null;

	/** @var array<string,array<string,mixed>>|null */
	private static ?array $schema = null;

	/**
	 * Canali gestiti, con i valori predefiniti di etichetta e colore.
	 *
	 * @return array<string,array{label:string,color:string}>
	 */
	public static function channel_defaults(): array {
		return array(
			'airbnb'  => array( 'label' => 'Airbnb', 'color' => '#D9474D' ),
			'booking' => array( 'label' => 'Booking.com', 'color' => '#1F4E9C' ),
			'vrbo'    => array( 'label' => 'Vrbo', 'color' => '#2F6BC0' ),
			'expedia' => array( 'label' => 'Expedia', 'color' => '#E3B21B' ),
			'direct'  => array( 'label' => 'Diretta', 'color' => '#2E7D4F' ),
			'other'   => array( 'label' => 'Altro', 'color' => '#7A6F8F' ),
			'block'   => array( 'label' => 'Blocco', 'color' => '#8A8F98' ),
		);
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		if ( null !== self::$schema ) {
			return self::$schema;
		}

		$s = array(
			// Struttura.
			'property.name'          => array( 'type' => 'text', 'default' => 'Casa Volterra', 'label' => 'Nome della struttura' ),
			'property.owner'         => array( 'type' => 'text', 'default' => '', 'label' => 'Titolare', 'help' => 'Nome e cognome: compare in privacy e condizioni.' ),
			'property.owner_email'   => array( 'type' => 'email', 'default' => '', 'label' => 'Email del titolare', 'help' => 'Per le richieste sulla privacy.' ),
			'property.camera_days'   => array( 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 365, 'label' => 'Telecamera esterna: giorni di registrazione', 'help' => 'Per la pagina privacy. 0 = nessuna telecamera.' ),
			'property.address'       => array( 'type' => 'text', 'default' => '', 'label' => 'Indirizzo' ),
			'property.cin'           => array( 'type' => 'text', 'default' => '', 'label' => 'Codice CIN', 'help' => 'Codice identificativo nazionale della locazione.' ),
			'property.checkin_time'  => array( 'type' => 'time', 'default' => '15:00', 'label' => 'Check-in dalle' ),
			'property.checkout_time' => array( 'type' => 'time', 'default' => '10:00', 'label' => 'Check-out entro le' ),
			'property.max_guests'    => array( 'type' => 'int', 'default' => 4, 'min' => 1, 'max' => 30, 'label' => 'Ospiti massimi' ),
			'property.currency'      => array( 'type' => 'select', 'default' => 'EUR', 'options' => array( 'EUR' => 'Euro (EUR)', 'CHF' => 'Franco svizzero (CHF)', 'GBP' => 'Sterlina (GBP)', 'USD' => 'Dollaro (USD)' ), 'label' => 'Valuta' ),

			// Calendario.
			'calendar.week_start'          => array( 'type' => 'select', 'default' => '1', 'options' => array( '1' => 'Lunedì', '0' => 'Domenica' ), 'label' => 'Primo giorno della settimana' ),
			'calendar.default_view'        => array( 'type' => 'select', 'default' => 'month', 'options' => array( 'month' => 'Mese', 'agenda' => 'Agenda' ), 'label' => 'Vista predefinita', 'help' => 'Sul telefono il calendario passa comunque all\'agenda se lo schermo è stretto, a meno che tu non scelga il mese.' ),
			'calendar.show_prices'         => array( 'type' => 'bool', 'default' => true, 'label' => 'Mostra il prezzo in ogni giorno' ),
			'calendar.show_min_stay'       => array( 'type' => 'bool', 'default' => true, 'label' => 'Mostra il soggiorno minimo' ),
			'calendar.show_cancelled'      => array( 'type' => 'bool', 'default' => false, 'label' => 'Mostra le prenotazioni cancellate' ),
			'calendar.staff_sees_names'    => array( 'type' => 'bool', 'default' => true, 'label' => 'Lo staff vede i nomi degli ospiti', 'help' => 'Per il ruolo "Casa Volterra · Staff" (per esempio chi fa le pulizie). Email e telefono non sono mai visibili allo staff.' ),

			// Beds24.
			'beds24.simulation'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Modalità simulazione', 'help' => 'Usa prenotazioni e prezzi di prova finché Beds24 non è collegato. Nessuna chiamata reale.' ),
			'beds24.base_url'       => array( 'type' => 'url', 'default' => 'https://beds24.com/api/v2', 'label' => 'Indirizzo API' ),
			'beds24.property_id'    => array( 'type' => 'text', 'default' => '', 'label' => 'ID struttura Beds24' ),
			'beds24.room_id'        => array( 'type' => 'text', 'default' => '', 'label' => 'ID camera Beds24' ),
			'beds24.sync_minutes'   => array( 'type' => 'int', 'default' => 10, 'min' => 5, 'max' => 240, 'label' => 'Controllo ogni (minuti)', 'help' => 'Rete di sicurezza: con i webhook attivi le prenotazioni arrivano subito.' ),
			'beds24.lookback_days'  => array( 'type' => 'int', 'default' => 30, 'min' => 0, 'max' => 3650, 'label' => 'Giorni nel passato da sincronizzare' ),
			'beds24.lookahead_days' => array( 'type' => 'int', 'default' => 540, 'min' => 30, 'max' => 1095, 'label' => 'Giorni nel futuro da sincronizzare' ),
			'beds24.rates_days'     => array( 'type' => 'int', 'default' => 365, 'min' => 30, 'max' => 730, 'label' => 'Giorni di prezzi da leggere' ),
			'beds24.rates_hours'    => array( 'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 48, 'label' => 'Rilettura prezzi ogni (ore)' ),
			'beds24.price_slot'     => array( 'type' => 'int', 'default' => 1, 'min' => 1, 'max' => 16, 'label' => 'Prezzo Beds24 di riferimento', 'help' => 'Beds24 gestisce fino a 16 prezzi per camera (price1…price16). Indica quale è il prezzo base.' ),
			'beds24.push_blocks'    => array( 'type' => 'bool', 'default' => true, 'label' => 'Invia a Beds24 i blocchi creati qui' ),
			'beds24.push_rates'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Invia a Beds24 i prezzi impostati qui' ),

			// iCal.
			'ical.enabled'               => array( 'type' => 'bool', 'default' => false, 'label' => 'Leggi i calendari iCal', 'help' => 'Riserva o portali minori. Con Beds24 collegato di solito non serve.' ),
			'ical.feeds'                 => array( 'type' => 'feeds', 'default' => array(), 'label' => 'Calendari in ingresso' ),
			'ical.export_key'            => array( 'type' => 'key', 'default' => '', 'label' => 'Chiave del feed in uscita' ),
			'ical.export_include_blocks' => array( 'type' => 'bool', 'default' => true, 'label' => 'Includi i blocchi nel feed in uscita' ),

			// Home Assistant.
			'ha.enabled'            => array( 'type' => 'bool', 'default' => false, 'label' => 'Invia notifiche a Home Assistant' ),
			'ha.webhook_url'        => array( 'type' => 'url', 'default' => '', 'label' => 'URL del webhook', 'help' => 'Per esempio https://<tuo-home-assistant>/api/webhook/casa_volterra. Serve che Home Assistant sia raggiungibile dal server del sito. Se non lo è, basta la lettura periodica con il token.' ),
			'ha.events'             => array(
				'type'    => 'multi',
				'default' => array( 'booking_created', 'booking_updated', 'booking_cancelled', 'arrival_today', 'departure_today', 'checkin_ready' ),
				'options' => array(
					'booking_created'   => 'Nuova prenotazione',
					'booking_updated'   => 'Prenotazione modificata',
					'booking_cancelled' => 'Prenotazione cancellata',
					'arrival_today'     => 'Arrivo oggi (alle 7:00)',
					'departure_today'   => 'Partenza oggi (alle 7:00)',
					'checkin_ready'     => 'Documenti da accettare',
				),
				'label'   => 'Eventi da inviare',
			),
			'ha.include_guest_data' => array( 'type' => 'bool', 'default' => true, 'label' => 'Includi nome e lingua dell\'ospite', 'help' => 'Servono per il messaggio di benvenuto sulla TV.' ),

			// Smoobu (solo import dello storico).
			'smoobu.base_url'     => array( 'type' => 'url', 'default' => 'https://login.smoobu.com', 'label' => 'Indirizzo API Smoobu' ),
			'smoobu.live'         => array( 'type' => 'bool', 'default' => true, 'label' => 'Tieni aggiornate le prenotazioni in arrivo da Smoobu', 'help' => 'Sola lettura, ogni ora. Serve finché i portali restano su Smoobu: spegnilo quando passano a Beds24.' ),
			'smoobu.apartment_id' => array( 'type' => 'text', 'default' => '', 'label' => 'ID appartamento Smoobu' ),

			// Articoli.
			'articles.instructions' => array( 'type' => 'textarea', 'default' => "Italiano naturale, come un padrone di casa che consiglia un amico.\nSpiega sempre come arrivare a piedi dal centro, se lo sai.\nNiente superlativi.", 'label' => 'Stile', 'help' => 'Vale per tutti gli articoli. Non inventare e citare la fonte sono regole fisse.' ),
			'articles.max_month'    => array( 'type' => 'int', 'default' => 8, 'min' => 1, 'max' => 60, 'label' => 'Articoli al mese, al massimo', 'help' => 'Limite di spesa: ogni articolo usa il credito Anthropic.' ),
			'articles.searches'     => array( 'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 15, 'label' => 'Ricerche web per articolo' ),
			'articles.photos'       => array( 'type' => 'int', 'default' => 4, 'min' => 0, 'max' => 12, 'label' => 'Foto da importare per articolo', 'help' => 'Da Wikimedia Commons, solo con licenza libera: autore e licenza compaiono sotto la foto. 0 = nessuna.' ),
			'articles.photo_sites'  => array( 'type' => 'textarea', 'default' => '', 'label' => 'Siti che ti hanno dato il permesso', 'help' => 'Uno per riga, per esempio volterratur.it. Da questi importa anche la foto dell\'evento. Chiedi prima il permesso scritto, basta una email.' ),
			'articles.cta_text'     => array( 'type' => 'text', 'default' => 'Cerchi dove dormire nel centro storico di Volterra?', 'label' => 'Invito in fondo', 'help' => 'Vuoto = nessun invito.' ),
			'articles.cta_url'      => array( 'type' => 'url', 'default' => '', 'label' => 'Pagina per prenotare', 'help' => 'Vuoto = quella scelta in Prenotazione diretta, o la pagina iniziale.' ),
			'articles.noindex_days' => array( 'type' => 'int', 'default' => 30, 'min' => 0, 'max' => 365, 'unit' => 'giorni', 'label' => 'Togli da Google gli eventi passati dopo', 'help' => 'La pagina resta sul sito. Vale solo per gli articoli scritti da qui. 0 = mai.' ),

			// Generale.
			'general.log_retention_days'       => array( 'type' => 'int', 'default' => 30, 'min' => 7, 'max' => 365, 'label' => 'Conserva il registro per (giorni)' ),
			'general.updater_enabled'          => array( 'type' => 'bool', 'default' => true, 'label' => 'Aggiornamenti da GitHub' ),
			'general.updater_repo'             => array( 'type' => 'text', 'default' => 'risik01/casa-volterra-manager', 'label' => 'Repository GitHub', 'help' => 'Formato utente/repository. Il plugin controlla l\'ultima release.' ),
			'general.delete_data_on_uninstall' => array( 'type' => 'bool', 'default' => false, 'label' => 'Cancella tutti i dati quando disinstalli il plugin' ),
		);

		$s += array(
			'property.email' => array( 'type' => 'email', 'default' => '', 'label' => 'Email per gli ospiti', 'help' => 'Compare nelle email e nella pagina della prenotazione.' ),
			'property.phone' => array( 'type' => 'text', 'default' => '', 'label' => 'Telefono per gli ospiti' ),
		);

		$s += self::direct_schema();

		$s += Messages\Templates::schema();
		$s += Direct\Guard::schema();
		$s += Guests\Module::schema();
		$s += Checkin\Module::schema();
		$s += Police\Module::schema();
		$s += Motourist\Service::schema();
		$s += App\Module::schema();
		$s['stats.cleaning_cost'] = array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 1000, 'step' => 1, 'unit' => '€ a soggiorno', 'label' => 'Quanto ti costa una pulizia', 'help' => 'Se lo scrivi, il guadagno viene calcolato tolta anche questa spesa.' );
		$s['stats.booking_free_days'] = array( 'type' => 'int', 'default' => 14, 'min' => 0, 'max' => 365, 'label' => 'Cancellazione gratuita su Booking (giorni prima dell\'arrivo)', 'help' => 'Come su Booking → Struttura → Condizioni di prenotazione. Serve a dirti fino a quando un ospite può cancellare senza pagare.' );
		$s['stats.booking_id'] = array( 'type' => 'text', 'default' => '', 'label' => 'Numero della struttura su Booking', 'help' => 'È accanto al nome della casa, in alto su Booking. Serve al pulsante "Vedi il profilo su Booking" nelle prenotazioni.' );
		foreach ( Modules::all() as $id => $m ) {
			if ( empty( $m['core'] ) && empty( $m['planned'] ) ) {
				$s[ "modules.{$id}" ] = array( 'type' => 'bool', 'default' => $m['default'] ?? true, 'label' => $m['name'] );
			}
		}

		foreach ( self::channel_defaults() as $key => $def ) {
			$s[ "channels.{$key}.label" ]      = array( 'type' => 'text', 'default' => $def['label'], 'label' => 'Etichetta' );
			$s[ "channels.{$key}.color" ]      = array( 'type' => 'color', 'default' => $def['color'], 'label' => 'Colore' );
			$s[ "channels.{$key}.markup" ]     = array( 'type' => 'float', 'default' => 0.0, 'min' => -50, 'max' => 100, 'step' => 0.5, 'label' => 'Ricarico %' );
			$s[ "channels.{$key}.commission" ] = array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 50, 'step' => 0.1, 'label' => 'Commissione %' );
		}

		// Prezzo dedicato per ogni portale (scheda Prezzi → Portali).
		$slots = array( 'airbnb' => 2, 'booking' => 3, 'vrbo' => 4, 'expedia' => 5 );
		foreach ( $slots as $key => $slot ) {
			$s[ "channels.{$key}.own_price" ]  = array( 'type' => 'bool', 'default' => false, 'label' => 'Prezzo dedicato' );
			$s[ "channels.{$key}.price_slot" ] = array( 'type' => 'int', 'default' => $slot, 'min' => 1, 'max' => 16, 'label' => 'Prezzo giornaliero Beds24' );
			$s[ "channels.{$key}.fixed" ]      = array( 'type' => 'float', 'default' => 0.0, 'min' => -500, 'max' => 500, 'step' => 1, 'label' => 'Ritocco fisso a notte' );
			$s[ "channels.{$key}.compensate" ] = array( 'type' => 'bool', 'default' => false, 'label' => 'Copri la commissione' );
			$s[ "channels.{$key}.min_price" ]  = array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 10000, 'step' => 1, 'label' => 'Minimo' );
			$s[ "channels.{$key}.max_price" ]  = array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 10000, 'step' => 1, 'label' => 'Massimo' );
		}

		$s += self::pricing_schema();

		self::$schema = $s;
		return $s;
	}

	/**
	 * Canali che ricevono il prezzo da Beds24 (possono avere un prezzo dedicato).
	 *
	 * @return string[]
	 */
	public static function ota_channels(): array {
		return array( 'airbnb', 'booking', 'vrbo', 'expedia' );
	}

	/**
	 * Categorie degli eventi con impatto e soggiorno minimo di partenza.
	 *
	 * @return array<string,array{label:string,impact:float,min_stay:int}>
	 */
	public static function event_categories(): array {
		return array(
			'concerto'    => array( 'label' => 'Concerto o spettacolo grande', 'impact' => 40.0, 'min_stay' => 2 ),
			'festival'    => array( 'label' => 'Festival', 'impact' => 20.0, 'min_stay' => 2 ),
			'rievocazione' => array( 'label' => 'Rievocazione storica', 'impact' => 20.0, 'min_stay' => 2 ),
			'fiera'       => array( 'label' => 'Fiera o mostra mercato', 'impact' => 15.0, 'min_stay' => 2 ),
			'sagra'       => array( 'label' => 'Sagra o festa locale', 'impact' => 8.0, 'min_stay' => 1 ),
			'sport'       => array( 'label' => 'Evento sportivo', 'impact' => 10.0, 'min_stay' => 1 ),
			'congresso'   => array( 'label' => 'Congresso o evento aziendale', 'impact' => 10.0, 'min_stay' => 1 ),
			'festivo'     => array( 'label' => 'Festività e ponti', 'impact' => 15.0, 'min_stay' => 2 ),
			'altro'       => array( 'label' => 'Altro', 'impact' => 10.0, 'min_stay' => 1 ),
		);
	}

	/**
	 * Impostazioni del modulo Prezzi.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function pricing_schema(): array {
		$days = array(
			'mon' => 'Lunedì',
			'tue' => 'Martedì',
			'wed' => 'Mercoledì',
			'thu' => 'Giovedì',
			'fri' => 'Venerdì',
			'sat' => 'Sabato',
			'sun' => 'Domenica',
		);
		$dow  = array( 'mon' => 0, 'tue' => 0, 'wed' => 0, 'thu' => 0, 'fri' => 10, 'sat' => 15, 'sun' => -5 );
		$s    = array(
			'pricing.mode'             => array( 'type' => 'select', 'default' => 'suggest', 'options' => array( 'off' => 'Spento: decido io i prezzi', 'suggest' => 'Propone: calcola, tu approvi', 'auto' => 'Automatico: applica da solo ogni notte' ), 'label' => 'Modalità' ),
			'pricing.auto_ask_pct'     => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 100, 'step' => 1, 'label' => 'In automatico, chiedimi se il prezzo cambia più del (%)', 'help' => '0 = non chiedere mai. Per esempio 15: le variazioni piccole partono da sole, quelle grandi aspettano il tuo sì.' ),
			'pricing.horizon_days'     => array( 'type' => 'int', 'default' => 365, 'min' => 30, 'max' => 540, 'label' => 'Calcola per i prossimi (giorni)' ),
			'pricing.base_price'       => array( 'type' => 'float', 'default' => 100.0, 'min' => 1, 'max' => 10000, 'step' => 1, 'label' => 'Prezzo base', 'help' => 'Vale fuori dalle stagioni qui sotto.' ),
			'pricing.min_price'        => array( 'type' => 'float', 'default' => 70.0, 'min' => 1, 'max' => 10000, 'step' => 1, 'label' => 'Minimo' ),
			'pricing.max_price'        => array( 'type' => 'float', 'default' => 250.0, 'min' => 1, 'max' => 10000, 'step' => 1, 'label' => 'Massimo' ),
			'pricing.event_max_price'  => array( 'type' => 'float', 'default' => 450.0, 'min' => 1, 'max' => 20000, 'step' => 1, 'label' => 'Massimo nei giorni di evento' ),
			'pricing.absolute_min'     => array( 'type' => 'float', 'default' => 60.0, 'min' => 1, 'max' => 10000, 'step' => 1, 'label' => 'Minimo assoluto', 'help' => 'Sotto questa cifra non si scende mai, qualunque cosa dicano le regole.' ),
			'pricing.min_stay'         => array( 'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 30, 'label' => 'Soggiorno minimo' ),
			'pricing.seasons'          => array( 'type' => 'seasons', 'default' => array(), 'label' => 'Stagioni' ),
			'pricing.lastminute_days'  => array( 'type' => 'int', 'default' => 7, 'min' => 0, 'max' => 60, 'label' => 'Last minute: ultimi giorni', 'help' => '0 = spento.' ),
			'pricing.lastminute_pct'   => array( 'type' => 'float', 'default' => -12.0, 'min' => -50, 'max' => 0, 'step' => 1, 'label' => 'Sconto massimo il giorno stesso (%)', 'help' => 'Cresce piano piano: a metà periodo vale metà.' ),
			'pricing.far_days'         => array( 'type' => 'int', 'default' => 180, 'min' => 30, 'max' => 540, 'label' => 'Date lontane: oltre (giorni)' ),
			'pricing.far_pct'          => array( 'type' => 'float', 'default' => 5.0, 'min' => 0, 'max' => 30, 'step' => 1, 'label' => 'Aumento per le date lontane (%)' ),
			'pricing.pace_enabled'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Ritmo di prenotazione' ),
			'pricing.pace_window'      => array( 'type' => 'int', 'default' => 7, 'min' => 2, 'max' => 21, 'label' => 'Giorni prima e dopo da guardare' ),
			'pricing.pace_high'        => array( 'type' => 'int', 'default' => 70, 'min' => 30, 'max' => 100, 'label' => 'Se intorno è già prenotato oltre il (%)' ),
			'pricing.pace_high_pct'    => array( 'type' => 'float', 'default' => 10.0, 'min' => 0, 'max' => 30, 'step' => 1, 'label' => '…aumenta del (%)' ),
			'pricing.pace_low'         => array( 'type' => 'int', 'default' => 20, 'min' => 0, 'max' => 70, 'label' => 'Se intorno è prenotato meno del (%)' ),
			'pricing.pace_low_within'  => array( 'type' => 'int', 'default' => 45, 'min' => 7, 'max' => 180, 'label' => '…e mancano meno di (giorni)' ),
			'pricing.pace_low_pct'     => array( 'type' => 'float', 'default' => -8.0, 'min' => -30, 'max' => 0, 'step' => 1, 'label' => '…sconta del (%)' ),
			'pricing.gap_enabled'      => array( 'type' => 'bool', 'default' => true, 'label' => 'Notti isolate tra due prenotazioni' ),
			'pricing.gap_pct'          => array( 'type' => 'float', 'default' => -15.0, 'min' => -50, 'max' => 0, 'step' => 1, 'label' => 'Sconto (%)' ),
			'pricing.gap_min_stay'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Soggiorno minimo pari alla lunghezza del buco', 'help' => 'Mai sotto il soggiorno minimo generale: con minimo 2, due notti libere in una stagione da 3 si vendono a 2; una notte singola resta a 2.' ),
			'pricing.holidays_enabled' => array( 'type' => 'bool', 'default' => true, 'label' => 'Festività italiane e Pasqua', 'help' => 'Capodanno, Epifania, Pasqua e Pasquetta, 25 aprile, 1 maggio, 2 giugno, Ferragosto, Ognissanti, Immacolata, Natale, con la notte prima.' ),
			'pricing.market_pct'       => array( 'type' => 'float', 'default' => 0.0, 'min' => -10, 'max' => 10, 'step' => 0.5, 'label' => 'Posizionamento sul mercato (%)', 'help' => 'Correzione fissa finché non colleghi i dati di mercato.' ),
			'pricing.event_ramp_days'  => array( 'type' => 'int', 'default' => 1, 'min' => 0, 'max' => 5, 'label' => 'Giorni di salita e discesa intorno agli eventi', 'help' => 'In questi giorni l\'evento vale metà.' ),
			'pricing.max_change_pct'   => array( 'type' => 'float', 'default' => 20.0, 'min' => 0, 'max' => 100, 'step' => 1, 'label' => 'Variazione massima per ricalcolo (%)', 'help' => '0 = nessun limite. Evita salti bruschi: il prezzo si muove a passi.' ),
			'pricing.min_change'       => array( 'type' => 'float', 'default' => 2.0, 'min' => 0, 'max' => 100, 'step' => 0.5, 'label' => 'Ignora variazioni sotto (€)' ),
			'pricing.rounding'         => array( 'type' => 'select', 'default' => 'int', 'options' => array( 'none' => 'Nessuno (centesimi)', 'int' => 'All\'euro', 'five' => 'Ai 5 euro', 'nine' => 'Finale 9 (119, 129…)' ), 'label' => 'Arrotondamento' ),
			'pricing.email_summary'    => array( 'type' => 'bool', 'default' => false, 'label' => 'Email di riepilogo quando i prezzi cambiano in automatico' ),

			// Eventi e radar.
			'pricing.radar_enabled'    => array( 'type' => 'bool', 'default' => false, 'label' => 'Radar eventi con Claude' ),
			'pricing.radar_model'      => array( 'type' => 'select', 'default' => 'claude-sonnet-5-5', 'options' => array( 'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (consigliato)', 'claude-haiku-5-5' => 'Claude Haiku 5.5 (economico)', 'claude-opus-5-5' => 'Claude Opus 5.5 (più accurato)' ), 'label' => 'Modello' ),
			'pricing.radar_radius_km'  => array( 'type' => 'int', 'default' => 40, 'min' => 5, 'max' => 150, 'label' => 'Raggio da Volterra (km)' ),
			'pricing.radar_months'     => array( 'type' => 'int', 'default' => 15, 'min' => 3, 'max' => 24, 'label' => 'Mesi da coprire' ),
			'pricing.radar_frequency'  => array( 'type' => 'select', 'default' => 'weekly', 'options' => array( 'weekly' => 'Ogni settimana', 'biweekly' => 'Ogni due settimane', 'monthly' => 'Ogni mese', 'manual' => 'Solo quando premo "Cerca ora"' ), 'label' => 'Frequenza' ),
			'pricing.radar_searches'   => array( 'type' => 'int', 'default' => 8, 'min' => 1, 'max' => 20, 'label' => 'Ricerche web per scansione', 'help' => 'Ogni ricerca costa 1 centesimo di dollaro, più i token.' ),
			'pricing.radar_max_scans'  => array( 'type' => 'int', 'default' => 6, 'min' => 1, 'max' => 60, 'label' => 'Scansioni massime al mese' ),
			'pricing.radar_auto'       => array( 'type' => 'bool', 'default' => false, 'label' => 'Approva da solo gli eventi sicuri', 'help' => 'Solo con fonte e affidabilità alta (80% o più).' ),
			'pricing.radar_seed'       => array( 'type' => 'textarea', 'default' => "Teatro del Silenzio di Andrea Bocelli, Lajatico (luglio)\nVolterra AD 1398, rievocazione medievale (agosto)\nVolterragusto, mostra mercato del tartufo bianco (ottobre-novembre)\nFestival Internazionale del Teatro Romano di Volterra (estate)\nPalio di Siena (2 luglio e 16 agosto)", 'label' => 'Eventi da tenere d\'occhio', 'help' => 'Uno per riga. Il radar ne cerca e verifica le date ogni volta, oltre a cercare eventi nuovi.' ),
			'pricing.learn_weight'     => array( 'type' => 'int', 'default' => 70, 'min' => 0, 'max' => 100, 'label' => 'Peso della stima precedente (%)', 'help' => 'Dopo un evento: nuova stima = questo peso sulla vecchia + il resto su quanto osservato.' ),
		);
		foreach ( $days as $k => $label ) {
			$s[ "pricing.dow_{$k}" ] = array( 'type' => 'float', 'default' => (float) $dow[ $k ], 'min' => -30, 'max' => 40, 'step' => 1, 'label' => $label . ' (%)' );
		}
		foreach ( self::event_categories() as $k => $c ) {
			$s[ "pricing.cat_{$k}_impact" ]   = array( 'type' => 'float', 'default' => $c['impact'], 'min' => 0, 'max' => 200, 'step' => 1, 'label' => $c['label'] );
			$s[ "pricing.cat_{$k}_min_stay" ] = array( 'type' => 'int', 'default' => $c['min_stay'], 'min' => 1, 'max' => 14, 'label' => 'Soggiorno minimo' );
		}
		return $s;
	}

	/**
	 * Impostazioni del modulo Prenotazione diretta.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function direct_schema(): array {
		$weekdays = array(
			'1' => 'Lunedì',
			'2' => 'Martedì',
			'3' => 'Mercoledì',
			'4' => 'Giovedì',
			'5' => 'Venerdì',
			'6' => 'Sabato',
			'0' => 'Domenica',
		);
		$ask      = array(
			'required' => 'Obbligatorio',
			'optional' => 'Facoltativo',
			'hidden'   => 'Non chiedere',
		);
		return array(
			// Prezzi e regole.
			'direct.discount_pct'         => array( 'type' => 'float', 'default' => 5.0, 'min' => 0, 'max' => 50, 'step' => 0.5, 'unit' => '%', 'label' => 'Sconto per chi prenota sul sito', 'help' => 'Tolto dal prezzo di ogni notte del calendario. Non tocca Airbnb, Booking e Vrbo.' ),
			'direct.weekly_discount_pct'  => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 50, 'step' => 0.5, 'unit' => '%', 'label' => 'Altro sconto da 7 notti in su', 'help' => 'Si aggiunge allo sconto qui sopra. 0 = nessuno.' ),
			'direct.monthly_discount_pct' => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 60, 'step' => 0.5, 'unit' => '%', 'label' => 'Altro sconto da 28 notti in su', 'help' => 'Da 28 notti vale il più alto tra questo e quello da 7. 0 = nessuno.' ),
			'direct.cleaning_fee'         => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 1000, 'step' => 1, 'unit' => '€ a soggiorno', 'label' => 'Pulizie finali, pagate dall\'ospite', 'help' => 'Si aggiunge una volta sola al totale, qualunque sia il numero di notti. Non è quanto paghi tu a chi pulisce: quello sta in Pulizie → Tariffa.' ),
			'direct.extra_guest_from'     => array( 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 30, 'unit' => 'ospiti', 'label' => 'Ospiti compresi nel prezzo della notte', 'help' => 'Chi è in più paga il supplemento qui sotto. 0 = compresi tutti, nessun supplemento.' ),
			'direct.extra_guest_unit'     => array( 'type' => 'select', 'default' => 'eur', 'options' => array( 'eur' => 'Euro a notte per ospite', 'pct' => 'Percentuale sul prezzo della notte' ), 'label' => 'Supplemento calcolato in', 'help' => 'La percentuale segue le stagioni: in estate, quando la notte costa di più, sale anche il supplemento.' ),
			'direct.extra_guest_fee'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 500, 'step' => 0.5, 'unit' => 'pct' === self::raw_extra_unit() ? '% per ogni ospite in più' : '€ a notte per ogni ospite in più', 'label' => 'Supplemento per ogni ospite in più', 'help' => 'Per il terzo e il quarto ospite. Vale per il sito; ai portali va con il pulsante qui sotto.' ),
			'direct.child_free_age'       => array( 'type' => 'int', 'default' => 12, 'min' => 0, 'max' => 18, 'unit' => 'anni', 'label' => 'Bambini senza supplemento sotto i', 'help' => 'Con 12: chi ha 11 anni non paga, chi ne ha 12 paga come un adulto. 0 = pagano tutti dai 2 anni.' ),
			'direct.cost_bed'             => array( 'type' => 'float', 'default' => 12.0, 'min' => 0, 'max' => 200, 'step' => 0.5, 'unit' => '€', 'label' => 'Quanto ti costa preparare il secondo letto', 'help' => 'Lenzuola e lavaggio. È una stima: metti la cifra vera. Serve solo per il consiglio.' ),
			'direct.cost_towels'          => array( 'type' => 'float', 'default' => 4.0, 'min' => 0, 'max' => 100, 'step' => 0.5, 'unit' => '€ a persona', 'label' => 'Quanto ti costa un cambio di asciugamani', 'help' => 'Anche questa è una stima. Serve solo per il consiglio.' ),
			'direct.allow_children'       => array( 'type' => 'bool', 'default' => true, 'label' => 'Bambini ammessi' ),
			'direct.allow_infants'        => array( 'type' => 'bool', 'default' => true, 'label' => 'Neonati ammessi (sotto i 2 anni)' ),
			'direct.infants_count'        => array( 'type' => 'bool', 'default' => false, 'label' => 'I neonati contano negli ospiti massimi' ),
			'direct.allow_pets'           => array( 'type' => 'bool', 'default' => false, 'label' => 'Animali ammessi' ),
			'direct.pet_fee'              => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 500, 'step' => 1, 'unit' => '€ a soggiorno', 'label' => 'Supplemento animali' ),
			'direct.min_nights_default'   => array( 'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 60, 'label' => 'Soggiorno minimo predefinito', 'help' => 'Usato quando Beds24 non indica un minimo per il giorno di arrivo.' ),
			'direct.max_nights'           => array( 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'label' => 'Soggiorno massimo (notti)' ),
			'direct.min_advance_days'     => array( 'type' => 'int', 'default' => 0, 'min' => 0, 'max' => 60, 'label' => 'Anticipo minimo (giorni)', 'help' => '0 = si può arrivare anche oggi, entro l\'orario sotto.' ),
			'direct.advance_portals'      => array( 'type' => 'bool', 'default' => true, 'label' => 'Stesso anticipo anche sui portali', 'help' => 'Nei giorni in cui non si può più arrivare il plugin chiude l\'arrivo su Beds24, che lo passa a Booking e Airbnb. Vrbo si imposta nel suo pannello.' ),
			'direct.max_advance_days'     => array( 'type' => 'int', 'default' => 540, 'min' => 30, 'max' => 1095, 'label' => 'Prenotabile fino a (giorni da oggi)' ),
			'direct.same_day_cutoff'      => array( 'type' => 'time', 'default' => '12:00', 'label' => 'Arrivo in giornata prenotabile fino alle' ),
			'direct.arrival_days'         => array( 'type' => 'multi', 'default' => array( '1', '2', '3', '4', '5', '6', '0' ), 'options' => $weekdays, 'label' => 'Giorni di arrivo ammessi' ),
			'direct.departure_days'       => array( 'type' => 'multi', 'default' => array( '1', '2', '3', '4', '5', '6', '0' ), 'options' => $weekdays, 'label' => 'Giorni di partenza ammessi' ),
			'direct.fallback_price'       => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 10000, 'step' => 1, 'unit' => '€ a notte', 'label' => 'Prezzo di riserva', 'help' => 'Si usa solo per i giorni che nel calendario non hanno un prezzo. 0 = quei giorni non si possono prenotare dal sito.' ),

			// Pagamento.
			'direct.stripe_mode'          => array( 'type' => 'select', 'default' => 'test', 'options' => array( 'test' => 'Test (nessun addebito reale)', 'live' => 'Reale' ), 'label' => 'Modalità Stripe' ),
			'direct.payment_mode'         => array( 'type' => 'select', 'default' => 'deposit', 'options' => array( 'deposit' => 'Acconto subito e saldo automatico prima dell\'arrivo', 'full' => 'Tutto subito' ), 'label' => 'Pagamento' ),
			'direct.deposit_pct'          => array( 'type' => 'float', 'default' => 30.0, 'min' => 10, 'max' => 90, 'step' => 5, 'label' => 'Acconto (%)' ),
			'direct.balance_days'         => array( 'type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'label' => 'Saldo addebitato giorni prima dell\'arrivo', 'help' => 'Se si prenota più tardi di così, si paga tutto subito.' ),
			'direct.hold_minutes'         => array( 'type' => 'int', 'default' => 30, 'min' => 30, 'max' => 120, 'label' => 'Date trattenute durante il pagamento (minuti)', 'help' => 'Stripe chiede almeno 30 minuti.' ),
			'direct.statement_suffix'     => array( 'type' => 'text', 'default' => 'CASA VOLTERRA', 'label' => 'Testo sull\'estratto conto', 'help' => 'Massimo 22 caratteri, senza < > \\ \' " *.' ),
			'direct.security_enabled'     => array( 'type' => 'bool', 'default' => false, 'label' => 'Cauzione con pre-autorizzazione', 'help' => 'Il giorno prima dell\'arrivo viene bloccato l\'importo sulla carta, senza addebitarlo. Una pre-autorizzazione dura circa 7 giorni: per soggiorni lunghi può scadere prima della partenza.' ),
			'direct.security_amount'      => array( 'type' => 'float', 'default' => 300.0, 'min' => 0, 'max' => 5000, 'step' => 10, 'label' => 'Importo della cauzione' ),
			'direct.security_release_days' => array( 'type' => 'int', 'default' => 2, 'min' => 0, 'max' => 5, 'label' => 'Rilascio automatico, giorni dopo la partenza' ),

			// Cancellazione.
			'direct.free_cancel_days'     => array( 'type' => 'int', 'default' => 30, 'min' => 0, 'max' => 365, 'label' => 'Cancellazione gratuita fino a (giorni prima dell\'arrivo)' ),
			'direct.late_refund_pct'      => array( 'type' => 'float', 'default' => 0.0, 'min' => 0, 'max' => 100, 'step' => 5, 'label' => 'Rimborso dopo quella data (% del pagato)' ),
			'direct.guest_can_cancel'     => array( 'type' => 'bool', 'default' => false, 'label' => 'L\'ospite può cancellare da solo', 'help' => 'Dalla pagina "La tua prenotazione", con il rimborso calcolato secondo queste regole. Se spento, l\'ospite ti scrive e cancelli tu dalla scheda.' ),

			// Extra e codici sconto.
			'direct.extras'               => array( 'type' => 'extras', 'default' => array(), 'label' => 'Servizi extra' ),
			'direct.promos'               => array( 'type' => 'promos', 'default' => array(), 'label' => 'Codici sconto' ),

			// Aspetto.
			'direct.color_primary'        => array( 'type' => 'color', 'default' => '#8B4A2B', 'label' => 'Colore principale' ),
			'direct.color_bg'             => array( 'type' => 'color', 'default' => '#FFFFFF', 'label' => 'Sfondo' ),
			'direct.color_text'           => array( 'type' => 'color', 'default' => '#1F2328', 'label' => 'Testo' ),
			'direct.radius'               => array( 'type' => 'int', 'default' => 12, 'min' => 0, 'max' => 28, 'label' => 'Arrotondamento angoli (px)' ),
			'direct.font'                 => array( 'type' => 'select', 'default' => 'inherit', 'options' => array( 'inherit' => 'Quello del tema', 'system' => 'Sistema (sans-serif)', 'serif' => 'Serif elegante' ), 'label' => 'Carattere' ),
			'direct.layout'               => array( 'type' => 'select', 'default' => 'horizontal', 'options' => array( 'horizontal' => 'Calendario a sinistra, riepilogo a destra', 'vertical' => 'Tutto in colonna', 'compact' => 'Compatto' ), 'label' => 'Disposizione' ),
			'direct.theme'                => array( 'type' => 'select', 'default' => 'light', 'options' => array( 'light' => 'Chiaro', 'dark' => 'Scuro', 'auto' => 'Come il dispositivo' ), 'label' => 'Tema' ),
			'direct.months'               => array( 'type' => 'int', 'default' => 2, 'min' => 1, 'max' => 3, 'label' => 'Mesi visibili' ),
			'direct.show_prices'          => array( 'type' => 'bool', 'default' => true, 'label' => 'Mostra il prezzo nei giorni del calendario' ),
			'direct.custom_css'           => array( 'type' => 'css', 'default' => '', 'label' => 'CSS personalizzato', 'help' => 'Le regole partono da .cvm-bw (il contenitore del widget).' ),

			// Condizioni, campi, pagine.
			'direct.house_rules'          => array( 'type' => 'textarea', 'default' => "Gli animali non sono ammessi.\nÈ vietato fumare in tutta la casa.\nFeste ed eventi non sono ammessi.", 'label' => 'Regole della casa', 'help' => 'Una per riga. Compaiono nella bozza delle condizioni.' ),
			'direct.terms_url'            => array( 'type' => 'url', 'default' => '', 'label' => 'Pagina dei termini e condizioni' ),
			'direct.privacy_url'          => array( 'type' => 'url', 'default' => '', 'label' => 'Pagina della privacy' ),
			'direct.ask_phone'            => array( 'type' => 'select', 'default' => 'required', 'options' => $ask, 'label' => 'Telefono' ),
			'direct.ask_country'          => array( 'type' => 'select', 'default' => 'optional', 'options' => $ask, 'label' => 'Paese' ),
			'direct.ask_arrival_time'     => array( 'type' => 'select', 'default' => 'optional', 'options' => $ask, 'label' => 'Orario di arrivo' ),
			'direct.ask_notes'            => array( 'type' => 'select', 'default' => 'optional', 'options' => $ask, 'label' => 'Richieste dell\'ospite' ),
			'direct.ask_invoice'          => array( 'type' => 'select', 'default' => 'hidden', 'options' => $ask, 'label' => 'Dati per la fattura' ),
			'direct.booking_page'         => array( 'type' => 'page', 'default' => 0, 'label' => 'Pagina con il modulo di prenotazione', 'help' => 'Serve ai widget "calendario" e "ricerca" per portare l\'ospite alla prenotazione.' ),
			'direct.manage_page'          => array( 'type' => 'page', 'default' => 0, 'label' => 'Pagina "La tua prenotazione"', 'help' => 'Una pagina con lo shortcode [cvm_booking_manage]. Se non la scegli si usa una pagina semplice del plugin.' ),
			'direct.embed_domains'        => array( 'type' => 'domains', 'default' => '', 'label' => 'Siti che possono incorporare l\'iframe', 'help' => 'Un dominio per riga, per esempio www.esempio.it. Vuoto = solo questo sito.' ),
			'direct.default_lang'         => array( 'type' => 'select', 'default' => 'browser', 'options' => array( 'browser' => 'Come il browser del visitatore (italiano o inglese)', 'auto' => 'Come la lingua del sito', 'it' => 'Sempre italiano', 'en' => 'Sempre inglese' ), 'label' => 'Lingua del modulo', 'help' => 'Con un plugin multilingua (Polylang, WPML) scegli "Come la lingua del sito". Lo shortcode accetta anche lang="it" o lang="en".' ),

			// Email.
			'direct.email_from_name'      => array( 'type' => 'text', 'default' => '', 'label' => 'Nome del mittente', 'help' => 'Vuoto = nome della struttura.' ),
			'direct.email_from'           => array( 'type' => 'email', 'default' => '', 'label' => 'Email del mittente', 'help' => 'Vuoto = email dell\'amministratore del sito. Meglio un indirizzo del tuo dominio.' ),
			'direct.email_admin'          => array( 'type' => 'email', 'default' => '', 'label' => 'Avvisi a', 'help' => 'Vuoto = email dell\'amministratore del sito.' ),
			'direct.email_admin_enabled'  => array( 'type' => 'bool', 'default' => true, 'label' => 'Avvisami di ogni prenotazione e pagamento' ),

			// Testi (lingua → chiave → testo); i valori mancanti vengono da Direct\Texts.
			'direct.texts'                => array( 'type' => 'texts', 'default' => array(), 'label' => 'Testi' ),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		$out = array();
		foreach ( self::schema() as $path => $def ) {
			self::set_path( $out, $path, $def['default'] );
		}
		return $out;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * @param mixed $fallback
	 * @return mixed
	 */
	public static function get( string $path, $fallback = null ) {
		$node = self::all();
		foreach ( explode( '.', $path ) as $part ) {
			if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
				return $fallback;
			}
			$node = $node[ $part ];
		}
		return $node;
	}

	/**
	 * Scrittura interna, già validata a monte.
	 *
	 * @param array<string,mixed> $partial
	 */
	public static function update( array $partial ): void {
		$stored = get_option( self::OPTION, array() );
		$merged = self::merge( is_array( $stored ) ? $stored : array(), $partial );
		update_option( self::OPTION, $merged, false );
		self::$cache = null;
	}

	/**
	 * Salva le voci indicate prendendole dal form, validate secondo lo schema.
	 *
	 * @param string[]            $paths
	 * @param array<string,mixed> $input Struttura annidata come cvm[property][name].
	 * @return string[] Errori leggibili.
	 */
	public static function save_paths( array $paths, array $input ): array {
		$schema  = self::schema();
		$partial = array();
		$errors  = array();
		foreach ( $paths as $path ) {
			if ( ! isset( $schema[ $path ] ) || 'key' === $schema[ $path ]['type'] ) {
				continue;
			}
			$raw = self::get_path( $input, $path );
			$val = self::sanitize( $schema[ $path ], $raw, $errors, $path );
			self::set_path( $partial, $path, $val );
		}
		if ( $partial ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			// Le liste si sostituiscono, non si fondono.
			foreach ( $paths as $path ) {
				if ( isset( $schema[ $path ] ) && in_array( $schema[ $path ]['type'], array( 'feeds', 'multi', 'extras', 'promos', 'texts', 'seasons' ), true ) ) {
					self::set_path( $stored, $path, array() );
				}
			}
			update_option( self::OPTION, self::merge( $stored, $partial ), false );
			self::$cache = null;
		}
		return $errors;
	}

	/**
	 * Voci dello schema che iniziano con un prefisso (per esempio "beds24.").
	 *
	 * @return string[]
	 */
	public static function paths_with_prefix( string $prefix ): array {
		return array_values(
			array_filter(
				array_keys( self::schema() ),
				static fn( string $p ): bool => strpos( $p, $prefix ) === 0
			)
		);
	}

	/**
	 * @param array<string,mixed> $def
	 * @param mixed               $raw
	 * @param string[]            $errors
	 * @return mixed
	 */
	public static function sanitize( array $def, $raw, array &$errors = array(), string $path = '' ) {
		$type = $def['type'];
		switch ( $type ) {
			case 'bool':
				return ! empty( $raw ) && '0' !== $raw;
			case 'int':
				$v = is_numeric( $raw ) ? (int) $raw : (int) $def['default'];
				if ( isset( $def['min'] ) && $v < $def['min'] ) {
					$v = (int) $def['min'];
				}
				if ( isset( $def['max'] ) && $v > $def['max'] ) {
					$v = (int) $def['max'];
				}
				return $v;
			case 'float':
				$raw = is_string( $raw ) ? str_replace( ',', '.', $raw ) : $raw;
				$v   = is_numeric( $raw ) ? (float) $raw : (float) $def['default'];
				if ( isset( $def['min'] ) && $v < $def['min'] ) {
					$v = (float) $def['min'];
				}
				if ( isset( $def['max'] ) && $v > $def['max'] ) {
					$v = (float) $def['max'];
				}
				return round( $v, 2 );
			case 'url':
				$v = trim( (string) $raw );
				if ( '' === $v ) {
					return '';
				}
				$clean = esc_url_raw( $v, array( 'http', 'https' ) );
				if ( '' === $clean ) {
					$errors[] = sprintf( 'Indirizzo non valido in "%s".', $def['label'] ?? $path );
					return (string) self::get( $path, $def['default'] );
				}
				return untrailingslashit( $clean );
			case 'color':
				$v = sanitize_hex_color( (string) $raw );
				return $v ? $v : (string) $def['default'];
			case 'time':
				$v = trim( (string) $raw );
				return preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $v ) ? $v : (string) $def['default'];
			case 'date':
				$v = trim( (string) $raw );
				return Util::is_date( $v ) ? $v : '';
			case 'select':
				$v = (string) $raw;
				return array_key_exists( $v, $def['options'] ) ? $v : (string) $def['default'];
			case 'multi':
				$v = is_array( $raw ) ? array_map( 'strval', $raw ) : array();
				return array_values( array_intersect( $v, array_keys( $def['options'] ) ) );
			case 'textarea':
				return sanitize_textarea_field( (string) $raw );
			case 'feeds':
				return self::sanitize_feeds( $raw, $errors );
			case 'email':
				$v = sanitize_email( (string) $raw );
				if ( '' !== trim( (string) $raw ) && '' === $v ) {
					$errors[] = sprintf( 'Email non valida in "%s".', $def['label'] ?? $path );
				}
				return $v;
			case 'page':
				$id = absint( $raw );
				return ( $id && get_post_type( $id ) === 'page' ) ? $id : 0;
			case 'css':
				// Niente tag: il CSS finisce dentro un elemento <style>.
				return trim( str_ireplace( array( '</style', '<script', '<' ), '', (string) $raw ) );
			case 'domains':
				$lines = preg_split( '/[\s,]+/', strtolower( (string) $raw ) ) ?: array();
				$clean = array();
				foreach ( $lines as $line ) {
					$host = preg_replace( '#^https?://#', '', trim( $line ) );
					$host = rtrim( (string) preg_replace( '#/.*$#', '', (string) $host ), '.' );
					if ( '' !== $host && preg_match( '/^(\*\.)?[a-z0-9.-]+(:\d+)?$/', $host ) ) {
						$clean[] = $host;
					}
				}
				return implode( "\n", array_unique( $clean ) );
			case 'extras':
				return self::sanitize_extras( $raw );
			case 'seasons':
				return self::sanitize_seasons( $raw );
			case 'promos':
				return self::sanitize_promos( $raw );
			case 'texts':
				return self::sanitize_texts( $raw );
			case 'text':
			default:
				return sanitize_text_field( (string) $raw );
		}
	}

	/**
	 * @param mixed    $raw
	 * @param string[] $errors
	 * @return array<int,array{channel:string,url:string,label:string}>
	 */
	private static function sanitize_feeds( $raw, array &$errors ): array {
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url = trim( (string) ( $row['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$clean = esc_url_raw( $url, array( 'http', 'https', 'webcal' ) );
			if ( '' === $clean ) {
				$errors[] = 'Un indirizzo iCal non è valido ed è stato ignorato.';
				continue;
			}
			$channel = sanitize_key( (string) ( $row['channel'] ?? 'other' ) );
			if ( ! array_key_exists( $channel, self::channel_defaults() ) ) {
				$channel = 'other';
			}
			$out[] = array(
				'channel' => $channel,
				'url'     => preg_replace( '#^webcal://#i', 'https://', $clean ),
				'label'   => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
			);
		}
		return $out;
	}

	/** Letta direttamente dall'opzione: lo schema non può chiamare se stesso. */
	private static function raw_extra_unit(): string {
		$o = get_option( 'cvm_settings', array() );
		return is_array( $o ) && 'pct' === ( $o['direct']['extra_guest_unit'] ?? '' ) ? 'pct' : 'eur';
	}

	/**
	 * @param mixed $raw
	 * @return array<int,array<string,mixed>>
	 */
	private static function sanitize_extras( $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}
			$id = sanitize_key( (string) ( $row['id'] ?? '' ) );
			if ( '' === $id ) {
				$id = sanitize_key( remove_accents( $name ) );
			}
			$base = $id;
			$n    = 2;
			while ( isset( $seen[ $id ] ) ) {
				$id = $base . '-' . $n++;
			}
			$seen[ $id ] = true;
			$unit        = (string) ( $row['unit'] ?? 'stay' );
			$out[]       = array(
				'id'      => $id,
				'name'    => $name,
				'name_en' => sanitize_text_field( (string) ( $row['name_en'] ?? '' ) ),
				'price'   => round( max( 0, (float) str_replace( ',', '.', (string) ( $row['price'] ?? 0 ) ) ), 2 ),
				'unit'    => in_array( $unit, array( 'stay', 'night', 'guest', 'guest_night' ), true ) ? $unit : 'stay',
				'max'     => max( 1, min( 20, (int) ( $row['max'] ?? 1 ) ) ),
				'active'  => ! empty( $row['active'] ),
			);
		}
		return $out;
	}

	/**
	 * Stagioni: periodo giorno-mese (anche a cavallo dell'anno), prezzo base, limiti, soggiorno minimo.
	 *
	 * @param mixed $raw
	 * @return array<int,array<string,mixed>>
	 */
	private static function sanitize_seasons( $raw ): array {
		$out = array();
		$md  = static function ( $v ): string {
			$v = trim( (string) $v );
			if ( preg_match( '/^(\d{1,2})[\/.-](\d{1,2})$/', $v, $m ) ) {
				// Accetta anche "15/07" (giorno/mese).
				$v = sprintf( '%02d-%02d', (int) $m[2], (int) $m[1] );
			}
			if ( preg_match( '/^\d{4}-(\d{2}-\d{2})$/', $v, $m ) ) {
				$v = $m[1];
			}
			return preg_match( '/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $v ) ? $v : '';
		};
		$num = static fn( $v ) => '' === trim( (string) $v ) ? 0.0 : round( max( 0, (float) str_replace( ',', '.', (string) $v ) ), 2 );
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			$from = $md( $row['from'] ?? '' );
			$to   = $md( $row['to'] ?? '' );
			if ( '' === $name || '' === $from || '' === $to ) {
				continue;
			}
			$out[] = array(
				'name'     => $name,
				'from'     => $from,
				'to'       => $to,
				'base'     => $num( $row['base'] ?? 0 ),
				'min'      => $num( $row['min'] ?? 0 ),
				'max'      => $num( $row['max'] ?? 0 ),
				'min_stay' => max( 0, min( 30, (int) ( $row['min_stay'] ?? 0 ) ) ),
			);
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<int,array<string,mixed>>
	 */
	private static function sanitize_promos( $raw ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$code = strtoupper( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $row['code'] ?? '' ) ) );
			if ( '' === $code || isset( $seen[ $code ] ) ) {
				continue;
			}
			$seen[ $code ] = true;
			$type          = 'amount' === ( $row['type'] ?? '' ) ? 'amount' : 'percent';
			$value         = max( 0, (float) str_replace( ',', '.', (string) ( $row['value'] ?? 0 ) ) );
			if ( 'percent' === $type ) {
				$value = min( 90, $value );
			}
			$until = (string) ( $row['valid_until'] ?? '' );
			$out[] = array(
				'code'        => substr( $code, 0, 30 ),
				'type'        => $type,
				'value'       => round( $value, 2 ),
				'min_nights'  => max( 0, min( 60, (int) ( $row['min_nights'] ?? 0 ) ) ),
				'valid_until' => Util::is_date( $until ) ? $until : '',
				'max_uses'    => max( 0, (int) ( $row['max_uses'] ?? 0 ) ),
				'active'      => ! empty( $row['active'] ),
			);
		}
		return $out;
	}

	/**
	 * @param mixed $raw
	 * @return array<string,array<string,string>>
	 */
	private static function sanitize_texts( $raw ): array {
		$out      = array();
		$defaults = \CVM\Direct\Texts::defaults();
		foreach ( \CVM\Direct\Texts::languages() as $lang => $label ) {
			if ( ! isset( $raw[ $lang ] ) || ! is_array( $raw[ $lang ] ) ) {
				continue;
			}
			foreach ( $raw[ $lang ] as $key => $value ) {
				$key = (string) $key;
				if ( ! isset( $defaults[ $lang ][ $key ] ) ) {
					continue;
				}
				$value = \CVM\Direct\Texts::is_multiline( $key ) ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
				if ( '' !== trim( $value ) && $value !== $defaults[ $lang ][ $key ] ) {
					$out[ $lang ][ $key ] = $value;
				}
			}
		}
		return $out;
	}

	/**
	 * Configurazione esportabile (senza segreti).
	 *
	 * @return array<string,mixed>
	 */
	public static function export(): array {
		$all = self::all();
		unset( $all['ical']['export_key'] );
		return array(
			'plugin'   => CVM_SLUG,
			'version'  => CVM_VERSION,
			'exported' => gmdate( 'c' ),
			'settings' => $all,
		);
	}

	/**
	 * @param array<string,mixed> $data
	 * @return string[] Errori.
	 */
	public static function import( array $data ): array {
		if ( ( $data['plugin'] ?? '' ) !== CVM_SLUG || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			return array( 'Il file non è una configurazione di Casa Volterra Manager.' );
		}
		$paths = array_filter(
			array_keys( self::schema() ),
			static fn( string $p ): bool => 'ical.export_key' !== $p
		);
		return self::save_paths( array_values( $paths ), $data['settings'] );
	}

	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * @param array<string,mixed> $base
	 * @param array<string,mixed> $over
	 * @return array<string,mixed>
	 */
	public static function merge( array $base, array $over ): array {
		foreach ( $over as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) && ! array_is_list( $v ) && ! array_is_list( $base[ $k ] ) ) {
				$base[ $k ] = self::merge( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}

	/**
	 * @param array<string,mixed> $arr
	 * @param mixed               $value
	 */
	public static function set_path( array &$arr, string $path, $value ): void {
		$node  = &$arr;
		$parts = explode( '.', $path );
		$last  = array_pop( $parts );
		foreach ( $parts as $p ) {
			if ( ! isset( $node[ $p ] ) || ! is_array( $node[ $p ] ) ) {
				$node[ $p ] = array();
			}
			$node = &$node[ $p ];
		}
		$node[ $last ] = $value;
	}

	/**
	 * @param array<string,mixed> $arr
	 * @return mixed
	 */
	public static function get_path( array $arr, string $path ) {
		$node = $arr;
		foreach ( explode( '.', $path ) as $p ) {
			if ( ! is_array( $node ) || ! array_key_exists( $p, $node ) ) {
				return null;
			}
			$node = $node[ $p ];
		}
		return $node;
	}

	/**
	 * Etichette e colori dei canali, pronti per il calendario.
	 *
	 * @return array<string,array{label:string,color:string,markup:float,commission:float}>
	 */
	public static function channels(): array {
		$out = array();
		foreach ( array_keys( self::channel_defaults() ) as $key ) {
			$out[ $key ] = array(
				'label'      => (string) self::get( "channels.{$key}.label" ),
				'color'      => (string) self::get( "channels.{$key}.color" ),
				'markup'     => (float) self::get( "channels.{$key}.markup" ),
				'commission' => (float) self::get( "channels.{$key}.commission" ),
			);
		}
		return $out;
	}
}
