<?php
namespace CVM\Messages;

use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Modelli dei messaggi, in italiano e in inglese, con segnaposto.
 */
final class Templates {

	/**
	 * anchor: booked = subito dopo la prenotazione; completed = l'ospite ha finito il check-in; accepted = hai accettato i documenti; arrival / departure = giorni rispetto alla data.
	 *
	 * @return array<string,array{label:string,anchor:string,days:int,time:string,it:string,en:string}>
	 */
	public static function defaults(): array {
		return array(
			'confirm' => array(
				'label'  => 'Prenotazione ricevuta',
				'anchor' => 'booked',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Ciao {name},\ngrazie per la tua prenotazione!\n\n🏡 {property}, {address}\n📅 Dal {arrival} al {departure}\n🕒 Check-in dalle {checkin_time}, check-out entro le {checkout_time}\n\nPrima dell'arrivo serve il check-in online: è obbligatorio per legge e richiede pochi minuti. Registri tutti gli ospiti, invii la foto di un documento e paghi la tassa di soggiorno.\n\n👉 Completa il check-in qui:\n{checkin_link}\n\nAppena è tutto a posto ricevi la guida della casa, con le indicazioni per entrare.\n\nPer qualsiasi domanda rispondi pure qui.\nA presto,\n{host}",
				'en'     => "Hi {name},\nthank you for your booking!\n\n🏡 {property}, {address}\n📅 From {arrival} to {departure}\n🕒 Check-in from {checkin_time}, check-out by {checkout_time}\n\nBefore you arrive, please complete the online check-in: it is required by Italian law and only takes a few minutes. You register all guests, send a photo of an ID and pay the tourist tax.\n\n👉 Complete your check-in here:\n{checkin_link}\n\nOnce everything is in order you will receive the house guide, with the instructions to get in.\n\nIf you have any questions, just reply here.\nSee you soon,\n{host}",
			),
			'documents' => array(
				'label'  => 'Promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -7,
				'time'   => '11:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}, e manca ancora il check-in online.\n\n👉 Bastano pochi minuti:\n{checkin_link}\n\nÈ obbligatorio per legge. Appena è tutto a posto ricevi la guida con le indicazioni per entrare in casa.\n\nGrazie!\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}, and your online check-in is still missing.\n\n👉 It only takes a few minutes:\n{checkin_link}\n\nIt is required by Italian law. Once everything is in order you will receive the guide with the instructions to get in.\n\nThank you!\n{host}",
			),
			'documents2' => array(
				'label'  => 'Secondo promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -3,
				'time'   => '11:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}, e manca ancora il check-in online.\n\n👉 Bastano pochi minuti:\n{checkin_link}\n\nÈ obbligatorio per legge. Appena è tutto a posto ricevi la guida con le indicazioni per entrare in casa.\n\nGrazie!\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}, and your online check-in is still missing.\n\n👉 It only takes a few minutes:\n{checkin_link}\n\nIt is required by Italian law. Once everything is in order you will receive the guide with the instructions to get in.\n\nThank you!\n{host}",
			),
			'documents3' => array(
				'label'  => 'Ultimo promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -1,
				'time'   => '09:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}, e manca ancora il check-in online.\n\n👉 Bastano pochi minuti:\n{checkin_link}\n\nÈ obbligatorio per legge. Appena è tutto a posto ricevi la guida con le indicazioni per entrare in casa.\n\nGrazie!\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}, and your online check-in is still missing.\n\n👉 It only takes a few minutes:\n{checkin_link}\n\nIt is required by Italian law. Once everything is in order you will receive the guide with the instructions to get in.\n\nThank you!\n{host}",
			),
			'completed' => array(
				'label'  => 'Check-in completato',
				'anchor' => 'completed',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Check-in completato! ✅\n\nCiao {name},\nabbiamo ricevuto il tuo check-in online, grazie.\n\nOra controlliamo i documenti. Appena è tutto a posto ti mandiamo la guida della casa, con le indicazioni per entrare.\n\nA presto,\n{host}",
				'en'     => "Check-in completed! ✅\n\nHi {name},\nwe have received your online check-in, thank you.\n\nWe will now check the documents. Once everything is in order we will send you the house guide, with the instructions to get in.\n\nSee you soon,\n{host}",
			),
			'info'     => array(
				'label'  => 'Documenti accettati, ecco la guida',
				'anchor' => 'accepted',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Ciao {name},\nè tutto a posto, grazie! Qui trovi tutte le informazioni per il tuo soggiorno dal {arrival} al {departure}: come arrivare, codice di accesso, Wi-Fi e regole della casa.\n{guide_link}\n\nIl check-in è dalle {checkin_time}. Il codice della cassetta delle chiavi compare nella guida dal {code_from}.\n\nPer qualsiasi cosa rispondi pure qui. A presto!",
				'en'     => "Hi {name},\neverything is in order, thank you! Here is all the information for your stay from {arrival} to {departure}: how to get here, access code, Wi-Fi and house rules.\n{guide_link}\n\nCheck-in is from {checkin_time}. The key box code appears in the guide from {code_from}.\n\nIf you need anything, just reply here. See you soon!",
			),
			'arrival'  => array(
				'label'  => 'Come arrivare',
				'anchor' => 'arrival',
				'days'   => -2,
				'time'   => '10:00',
				'it'     => "Ciao {name},\nti aspettiamo il {arrival} dalle {checkin_time}.\n\nIndirizzo: {address}\n\n{directions}\n\nA che ora pensi di arrivare?",
				'en'     => "Hi {name},\nwe look forward to seeing you on {arrival} from {checkin_time}.\n\nAddress: {address}\n\n{directions}\n\nWhat time do you expect to arrive?",
			),
			'guide' => array(
				'label'  => 'Guida della casa',
				'anchor' => 'arrival',
				'days'   => -1,
				'time'   => '11:00',
				'it'     => "Ciao {name},\nstai per arrivare a Volterra!\n\nQuesto messaggio è per darti alcune informazioni che potrebbero esserti utili durante il tuo soggiorno a {property}. Nella tua guida trovi come entrare, Wi-Fi, parcheggio e dove mangiare:\n{guide_link}\n\nBuono a sapersi:\n• La casa è su tre piani, con scale interne. Le camere sono in alto e il bagno al piano di mezzo.\n• In auto non si arriva alla porta. I parcheggi più vicini sono a 150-200 metri, a pagamento di giorno.\n• D'estate trovi i ventilatori: non c'è l'aria condizionata.\n\nTi aspettiamo {countdown} dalle {checkin_time}. A che ora pensi di arrivare?\n\nA presto,\n{host}",
				'en'     => "Hi {name},\nyou are about to arrive in Volterra!\n\nHere is some information that may be useful during your stay at {property}. In your guide you will find how to get in, Wi-Fi, parking and where to eat:\n{guide_link}\n\nGood to know:\n• The house is on three floors, with stairs inside. The bedrooms are at the top and the bathroom is on the middle floor.\n• You cannot drive up to the door. The nearest car parks are 150-200 metres away and you pay during the day.\n• In summer there are fans: there is no air conditioning.\n\nWe look forward to seeing you {countdown}, from {checkin_time}. What time do you expect to arrive?\n\nSee you soon,\n{host}",
			),
			'welcome' => array(
				'label'  => 'Benvenuto, il giorno dell\'arrivo',
				'anchor' => 'arrival',
				'days'   => 0,
				'time'   => '08:30',
				'it'     => "🏡 Benvenuti a {property}!\n\nCiao {name}, siamo felicissimi di ospitarvi. Ecco le informazioni per arrivare in completa autonomia.\n\n📍 INDIRIZZO\n{address}\nL'appartamento è dentro le mura medievali, in un vicolo tranquillo a pochi passi da Piazza dei Priori.\n\n🕒 CHECK-IN E CHECK-OUT\n• Check-in: dalle {checkin_time}\n• Check-out: entro le {checkout_time}\n\n🚗 DOVE PARCHEGGIARE\nVi consiglio il parcheggio Gioconovo.\n1. Prendete le scale che portano al tunnel dentro le mura.\n2. Proseguite lungo Via San Lino per circa 100 metri.\n3. Girate a destra in Vicolo Chinzica, fino al civico 28.\nTutti i parcheggi: https://www.casa-volterra.it/dove-parcheggiare-a-volterra/\n\n⚠️ ATTENZIONE ALLA ZTL\nLa casa è nel centro storico: non entrate in auto senza aver letto orari e permessi sui cartelli.\n\n🔑 COME ENTRARE\nAccanto alla porta c'è la cassetta con le chiavi. Il codice, il Wi-Fi e tutto il resto sono nella vostra guida personale:\n{guide_link}\n\n🧳 IL GIORNO DELLA PARTENZA\n• Spegnete luci, televisore ed elettrodomestici.\n• Chiudete finestre e porta d'ingresso.\n• Riponete le chiavi nella cassetta e cambiate la combinazione visualizzata.\n\n📞 CONTATTI\n{host}, telefono e WhatsApp: {phone}\nEmergenze: 112\n\nSentitevi a casa e buon soggiorno! ❤️",
				'en'     => "🏡 Welcome to {property}!\n\nHi {name}, we are delighted to host you. Here is what you need to arrive on your own.\n\n📍 ADDRESS\n{address}\nThe apartment is inside the medieval walls, in a quiet lane a few steps from Piazza dei Priori.\n\n🕒 CHECK-IN AND CHECK-OUT\n• Check-in: from {checkin_time}\n• Check-out: by {checkout_time}\n\n🚗 WHERE TO PARK\nI recommend the Gioconovo car park.\n1. Take the stairs to the tunnel inside the walls.\n2. Walk along Via San Lino for about 100 metres.\n3. Turn right into Vicolo Chinzica, up to number 28.\n\n⚠️ LIMITED TRAFFIC ZONE (ZTL)\nThe house is in the old town: do not drive in without reading the times and permits on the signs.\n\n🔑 GETTING IN\nThe key box is next to the door. The code, the Wi-Fi and everything else are in your personal guide:\n{guide_link}\n\n🧳 ON DEPARTURE DAY\n• Turn off lights, TV and appliances.\n• Close the windows and the front door.\n• Put the keys back in the box and scramble the code.\n\n📞 CONTACTS\n{host}, phone and WhatsApp: {phone}\nEmergencies: 112\n\nMake yourselves at home and enjoy your stay! ❤️",
			),
			'checkout' => array(
				'label'  => 'Promemoria per la partenza',
				'anchor' => 'departure',
				'days'   => -1,
				'time'   => '17:00',
				'it'     => "Ciao {name},\nspero che il soggiorno stia andando bene! Ti ricordo che domani il check-out è entro le {checkout_time}.\n\nPrima di uscire, per favore:\n• Spegni luci, televisore, fornelli ed elettrodomestici.\n• Chiudi le finestre e la porta d'ingresso.\n• Per i rifiuti segui le indicazioni della guida.\n• Rimetti le chiavi nella cassetta e cambia la combinazione visualizzata.\n• Controlla di avere tutto: caricabatterie, documenti, cose in bagno.\n\nQuando esci, un messaggio qui mi aiuta con le pulizie.\n\nGrazie e buona serata,\n{host}",
				'en'     => "Hi {name},\nI hope you are enjoying your stay! A quick reminder that check-out tomorrow is by {checkout_time}.\n\nBefore you leave, please:\n• Turn off the lights, TV, hob and appliances.\n• Close the windows and the front door.\n• For the rubbish, follow the instructions in the guide.\n• Put the keys back in the box and scramble the code.\n• Check you have everything: chargers, documents, things in the bathroom.\n\nA quick message here once you have left helps me with the cleaning.\n\nThank you and have a lovely evening,\n{host}",
			),
			'thanks'   => array(
				'label'  => 'Ringraziamento e recensione',
				'anchor' => 'departure',
				'days'   => 1,
				'time'   => '11:00',
				'it'     => "Ciao {name},\ngrazie per aver soggiornato a {property}! Spero che tu abbia fatto buon viaggio.\n\nSe ti va, una recensione ci aiuta molto. E se qualcosa si può migliorare, scrivimelo pure qui: lo leggo volentieri.\n\nSperiamo di rivederti a Volterra!\n{host}",
				'en'     => "Hi {name},\nthank you for staying at {property}! I hope you had a good trip.\n\nIf you have a moment, a review helps us a lot. And if anything could be better, please tell me here: I am glad to read it.\n\nWe hope to see you again in Volterra!\n{host}",
			),
		);
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		$s = array(
			'messages.auto_enabled'     => array( 'type' => 'bool', 'default' => false, 'label' => 'Prepara i messaggi automatici', 'help' => 'Spento: nessun messaggio viene preparato o inviato da solo. Accendilo dopo aver spento gli automatismi di Smoobu e MyVikey, altrimenti gli ospiti ricevono tutto due volte.' ),
			'messages.signature'        => array( 'type' => 'text', 'default' => '', 'label' => 'Firma dei messaggi', 'help' => 'Va al posto di {host}. Vuoto = il nome della casa.' ),
			'messages.notify_email'     => array( 'type' => 'bool', 'default' => true, 'label' => 'Avvisami per email quando scrive un ospite' ),
			'messages.quiet_from'       => array( 'type' => 'time', 'default' => '21:00', 'label' => 'Non inviare da solo dalle' ),
			'messages.quiet_to'         => array( 'type' => 'time', 'default' => '08:00', 'label' => 'fino alle' ),
			'messages.directions_it'    => array( 'type' => 'textarea', 'default' => '', 'label' => 'Come arrivare (italiano)', 'help' => 'Va al posto di {directions}. Vuoto = parcheggio e ZTL presi dalla guida, nella lingua dell\'ospite. Non scrivere qui codici di accesso: arriveranno con il check-in online.' ),
			'messages.directions_en'    => array( 'type' => 'textarea', 'default' => '', 'label' => 'Come arrivare (inglese)' ),
			'messages.guide_url'        => array( 'type' => 'url', 'default' => '', 'label' => 'Indirizzo di un\'altra guida', 'help' => 'Vuoto = la guida personale del plugin, che parte solo dopo lo sblocco. Compila solo se usi una guida esterna.' ),
			'messages.checkin_url'      => array( 'type' => 'url', 'default' => '', 'label' => 'Indirizzo di un altro check-in', 'help' => 'Vuoto = il check-in del plugin. Compila solo se usi un servizio esterno.' ),
			'messages.retention_months' => array( 'type' => 'int', 'default' => 24, 'min' => 1, 'max' => 120, 'label' => 'Conserva i messaggi per (mesi dopo la partenza)' ),
		);
		foreach ( self::defaults() as $k => $t ) {
			if ( 'accepted' !== $t['anchor'] ) {
				$s[ "messages.{$k}_mode" ] = array( 'type' => 'select', 'default' => 'completed' === $t['anchor'] ? 'auto' : ( in_array( $k, array( 'arrival', 'documents3' ), true ) ? 'off' : 'suggest' ), 'options' => 'completed' === $t['anchor'] ? array( 'off' => 'Spento', 'auto' => 'Lo invia da solo' ) : array( 'off' => 'Spento', 'suggest' => 'Lo prepara, approvo io', 'auto' => 'Lo invia da solo' ), 'label' => 'Modalità' );
			}
			if ( ! in_array( $t['anchor'], array( 'booked', 'completed', 'accepted' ), true ) ) {
				$s[ "messages.{$k}_days" ] = array( 'type' => 'int', 'default' => $t['days'], 'min' => -60, 'max' => 30, 'label' => 'arrival' === $t['anchor'] ? 'Giorni dall\'arrivo (−2 = due giorni prima)' : 'Giorni dalla partenza (1 = il giorno dopo)' );
				$s[ "messages.{$k}_time" ] = array( 'type' => 'time', 'default' => $t['time'], 'label' => 'Ora' );
			}
			$s[ "messages.{$k}_it" ] = array( 'type' => 'textarea', 'default' => $t['it'], 'label' => 'Testo italiano' );
			$s[ "messages.{$k}_en" ] = array( 'type' => 'textarea', 'default' => $t['en'], 'label' => 'Testo inglese (e lingue non previste)' );
			foreach ( Translations::LANGS as $l => $name ) {
				$s[ "messages.{$k}_{$l}" ] = array( 'type' => 'textarea', 'default' => Translations::get( $k, $l ), 'label' => 'Testo ' . $name );
			}
		}
		$s += Assistant::schema();
		foreach ( Translations::LANGS as $l => $name ) {
			$s[ "messages.directions_{$l}" ] = array( 'type' => 'textarea', 'default' => '', 'label' => 'Come arrivare (' . $name . ')' );
		}
		return $s;
	}

	/**
	 * @param array<string,mixed> $b
	 */
	public static function lang( array $b ): string {
		$have = array( 'it', 'en', 'de', 'fr', 'es', 'nl' );
		$lang = strtolower( substr( (string) ( $b['lang'] ?? '' ), 0, 2 ) );
		if ( '' !== $lang ) {
			return in_array( $lang, $have, true ) ? $lang : 'en';
		}
		if ( '' !== (string) ( $b['country'] ?? '' ) ) {
			return array( 'IT' => 'it', 'SM' => 'it', 'DE' => 'de', 'AT' => 'de', 'FR' => 'fr', 'ES' => 'es', 'MX' => 'es', 'AR' => 'es', 'NL' => 'nl' )[ strtoupper( (string) $b['country'] ) ] ?? 'en';
		}
		$phone = (string) preg_replace( '/^00/', '+', (string) preg_replace( '/[^\d+]/', '', (string) ( $b['phone'] ?? '' ) ) );
		foreach ( array( '+39' => 'it', '+49' => 'de', '+43' => 'de', '+33' => 'fr', '+34' => 'es', '+31' => 'nl' ) as $pre => $l ) {
			if ( str_starts_with( $phone, $pre ) ) {
				return $l;
			}
		}
		return 'en';
	}

	/** Valori di esempio per anteprima e prove. @return array<string,string> */
	public static function sample( string $lang ): array {
		$b = \CVM\Guide\Page::sample( 'before' );
		return array(
			'guide_link'   => add_query_arg( 'cvm_guide', 'preview', home_url( '/' ) ),
			'checkin_link' => add_query_arg( 'cvm_checkin', 'esempio', home_url( '/' ) ),
			'code_from'    => \CVM\Guide\Page::date( Util::add_days( (string) $b['arrival'], -1 ), $lang ) . ', 15:00',
		) + self::vars( $b, $lang );
	}

	/** Impronte dei testi di partenza fino alla 0.35: chi non li aveva cambiati riceve quelli nuovi. */
	private const OLD = array( '14c0359b2bbf', '4a3d5fe1976d', 'fada2ccedc9a', 'faee73ca8c07', '9d18f87aa45a', '528be5eaf281', '4727478a0ea9', '88ab886e227b', '9064f90b93df', '85b7fb989ca4', '4058c5bfebb3', 'b8257beaaad9', '22563ebc7eff', '25f6bbcc62b4', 'fb74910c246c', '55450d93238a', '1a3d2043502d', '9d4d123bfdc7', 'f765fe87268a', '39dc0bcb1fb1', '9c0d99ee310c', '61f3d221872a', '25966cd048db', '86c5690b11cd', '98b405a79fb4', 'b3d7a8268098', '9e474978f30b', 'c2f127065c7d', '72425f1e4d8e', '871cba7b8696', 'e3abd6eb72db', '291183c8c88c', '1c7de4cb4b16', '642c97dc57c4', 'f4b9a3c44e0c', '253897b5ee63' );

	public static function migrate(): void {
		$o = get_option( Settings::OPTION, array() );
		if ( empty( $o['messages'] ) || ! is_array( $o['messages'] ) ) {
			return;
		}
		$m = $o['messages'];
		foreach ( array( 'confirm', 'documents', 'guide', 'checkout', 'thanks' ) as $k ) {
			foreach ( array( 'it', 'en', 'de', 'fr', 'es', 'nl' ) as $l ) {
				$t = (string) preg_replace( '/\s+/', ' ', trim( (string) ( $m[ "{$k}_{$l}" ] ?? '' ) ) );
				if ( '' !== $t && in_array( substr( md5( $t ), 0, 12 ), self::OLD, true ) ) {
					unset( $m[ "{$k}_{$l}" ] );
				}
			}
		}
		foreach ( array( 'documents' => array( -7, '10:00' ), 'guide' => array( 0, '09:00' ) ) as $k => [ $d, $h ] ) {
			if ( isset( $m[ "{$k}_days" ] ) && $d === (int) $m[ "{$k}_days" ] && $h === ( $m[ "{$k}_time" ] ?? $h ) ) {
				unset( $m[ "{$k}_days" ], $m[ "{$k}_time" ] );
			}
		}
		$o['messages'] = $m;
		update_option( Settings::OPTION, $o, false );
		Settings::flush_cache();
	}

	/** "domani", "tra 7 giorni", nella lingua dell'ospite. */
	public static function countdown( string $arrival, string $lang ): string {
		$n = max( 0, (int) round( ( strtotime( $arrival . ' UTC' ) - strtotime( Util::today() . ' UTC' ) ) / DAY_IN_SECONDS ) );
		$w = array(
			'it' => array( 'oggi', 'domani', 'tra %d giorni' ), 'en' => array( 'today', 'tomorrow', 'in %d days' ), 'de' => array( 'heute', 'morgen', 'in %d Tagen' ),
			'fr' => array( "aujourd'hui", 'demain', 'dans %d jours' ), 'es' => array( 'hoy', 'mañana', 'dentro de %d días' ), 'nl' => array( 'vandaag', 'morgen', 'over %d dagen' ),
		)[ $lang ] ?? array( 'today', 'tomorrow', 'in %d days' );
		return sprintf( $w[ min( 2, $n ) ], $n );
	}

	/** Il testo scritto a mano vince; se manca si usa la guida. */
	public static function directions( string $lang ): string {
		$guide = static fn( string $l ): string => \CVM\Modules::enabled( 'guide' ) ? \CVM\Guide\Service::directions( $l ) : '';
		$t     = trim( (string) Settings::get( "messages.directions_{$lang}", '' ) );
		return '' !== $t ? $t : ( $guide( $lang ) ?: ( trim( (string) Settings::get( 'messages.directions_en', '' ) ) ?: $guide( 'en' ) ) );
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array<string,string>
	 */
	public static function vars( array $b, string $lang ): array {
		$date  = static function ( string $d ) use ( $lang ): string {
			$ts = (int) strtotime( $d . ' 12:00:00 UTC' );
			if ( 'it' === $lang ) {
				$m = array( 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre' );
				return (int) gmdate( 'j', $ts ) . ' ' . $m[ (int) gmdate( 'n', $ts ) - 1 ] . ' ' . gmdate( 'Y', $ts );
			}
			return 'en' === $lang ? gmdate( 'j F Y', $ts ) : \CVM\Guide\Page::date( $d, $lang );
		};
		$first = trim( (string) ( $b['first_name'] ?? '' ) );
		return array(
			'name'          => '' !== $first ? $first : trim( (string) ( $b['last_name'] ?? '' ) ),
			'property'      => (string) Settings::get( 'property.name', '' ),
			'arrival'       => $date( (string) $b['arrival'] ),
			'departure'     => $date( (string) $b['departure'] ),
			'countdown'     => self::countdown( (string) $b['arrival'], $lang ),
			'nights'        => (string) Util::nights( (string) $b['arrival'], (string) $b['departure'] ),
			'guests'        => (string) ( (int) ( $b['adults'] ?? 0 ) + (int) ( $b['children'] ?? 0 ) ),
			'checkin_time'  => (string) Settings::get( 'property.checkin_time', '15:00' ),
			'checkout_time' => (string) Settings::get( 'property.checkout_time', '10:00' ),
			'code_from'     => (string) apply_filters( 'cvm_code_from', '', $b, $date ),
			'address'       => (string) Settings::get( 'property.address', '' ),
			'host'          => (string) Settings::get( 'messages.signature', '' ) ?: (string) Settings::get( 'property.name', '' ),
			'phone'         => (string) Settings::get( 'property.phone', '' ),
			'directions'    => self::directions( $lang ),
			'guide_link'    => (string) apply_filters( 'cvm_guide_link', (string) Settings::get( 'messages.guide_url', '' ), $b ),
			'checkin_link'  => (string) apply_filters( 'cvm_checkin_link', (string) Settings::get( 'messages.checkin_url', '' ), $b ),
		);
	}

	/**
	 * @param array<string,mixed> $b
	 * @return array{body:string,missing:string[]} "missing": segnaposto senza valore, il messaggio non deve partire.
	 */
	public static function render( string $key, array $b, ?string $lang = null ): array {
		$lang    = $lang ?? self::lang( $b );
		$text    = (string) Settings::get( "messages.{$key}_{$lang}", self::defaults()[ $key ][ $lang ] ?? Translations::get( $key, $lang ) );
		if ( '' === trim( $text ) ) {
			$lang = 'en';
			$text = (string) Settings::get( "messages.{$key}_en", self::defaults()[ $key ]['en'] );
		}
		return self::fill( $text, self::vars( $b, $lang ) );
	}

	/**
	 * @param array<string,string> $vars
	 * @return array{body:string,missing:string[]}
	 */
	public static function fill( string $text, array $vars ): array {
		$missing = array();
		$body    = (string) preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( array $m ) use ( $vars, &$missing ): string {
				if ( ! isset( $vars[ $m[1] ] ) || '' === $vars[ $m[1] ] ) {
					$missing[] = $m[0];
					return $m[0];
				}
				return $vars[ $m[1] ];
			},
			$text
		);
		if ( '' === trim( $body ) ) {
			$missing[] = 'testo vuoto';
		}
		return array(
			'body'    => trim( $body ),
			'missing' => array_values( array_unique( $missing ) ),
		);
	}
}
