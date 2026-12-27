<?php
namespace CVM\Messages;

use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Modelli dei messaggi, in italiano e in inglese, con segnaposto.
 */
final class Templates {

	public const LANGS = array( 'it' => 'Italiano', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español', 'nl' => 'Nederlands' );

	/**
	 * anchor: booked = subito dopo la prenotazione; completed = l'ospite ha finito il check-in; accepted = hai accettato i documenti; manual = solo a mano; arrival / departure = giorni rispetto alla data.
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
				'it'     => "Ciao {name},\ngrazie per la tua prenotazione!\n\nQuesto messaggio riguarda l'appartamento {property}, in {address}.\n📅 Dal {arrival} al {departure}\n\nIl check-in si fa online, prima di arrivare. Poi entri in casa in completa autonomia, senza aspettare nessuno.\n\n👉 Completa il check-in qui:\n{checkin_link}\n\nCi vogliono solo un paio di minuti: ti chiediamo i documenti per la registrazione e il pagamento della tassa di soggiorno, se non sei residente a Volterra.\n\nRicorda che il check-in è obbligatorio per legge. Dopo ti mandiamo le informazioni per entrare nell'appartamento.\n\nTi auguriamo un piacevole viaggio! Per qualsiasi domanda rispondi qui o scrivimi su WhatsApp: {phone}\n\n{host}",
				'en'     => "Hi {name},\nthank you for your booking!\n\nThis message is about your reservation for the apartment {property}, {address}.\n📅 From {arrival} to {departure}\n\nCheck-in is done online, before you arrive. Then you can let yourself in, without waiting for anyone.\n\n👉 Complete your check-in here:\n{checkin_link}\n\nIt only takes a couple of minutes: we ask for your IDs for the registration and for the tourist tax payment.\n\nPlease remember that online check-in is required by law. After that, we will send you the information to get into the apartment.\n\nHave a pleasant journey! If you have any questions, reply here or write to me on WhatsApp: {phone}\n\n{host}",
			),
			'documents' => array(
				'label'  => 'Promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -7,
				'time'   => '11:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}.\n\nPer il check-in online vai a questo indirizzo:\n{checkin_link}\n\n⚠️ Il check-in è obbligatorio per legge. E se lo fai adesso, non avrai nessuna scocciatura al momento dell'arrivo!\n\nGrazie,\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}.\n\nTo check in online, go to this address:\n{checkin_link}\n\n⚠️ Check-in is required by law. And if you do it now, you will have no hassle when you arrive!\n\nThank you,\n{host}",
			),
			'documents2' => array(
				'label'  => 'Secondo promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -3,
				'time'   => '11:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}.\n\nPer il check-in online vai a questo indirizzo:\n{checkin_link}\n\n⚠️ Il check-in è obbligatorio per legge. E se lo fai adesso, non avrai nessuna scocciatura al momento dell'arrivo!\n\nGrazie,\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}.\n\nTo check in online, go to this address:\n{checkin_link}\n\n⚠️ Check-in is required by law. And if you do it now, you will have no hassle when you arrive!\n\nThank you,\n{host}",
			),
			'documents3' => array(
				'label'  => 'Ultimo promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -1,
				'time'   => '09:00',
				'it'     => "Ricordati di fare il check-in! 📝\n\nCiao {name},\nil tuo soggiorno a {property} inizia {countdown}, il {arrival}.\n\nPer il check-in online vai a questo indirizzo:\n{checkin_link}\n\n⚠️ Il check-in è obbligatorio per legge. E se lo fai adesso, non avrai nessuna scocciatura al momento dell'arrivo!\n\nGrazie,\n{host}",
				'en'     => "Don't forget your check-in! 📝\n\nHi {name},\nyour stay at {property} starts {countdown}, on {arrival}.\n\nTo check in online, go to this address:\n{checkin_link}\n\n⚠️ Check-in is required by law. And if you do it now, you will have no hassle when you arrive!\n\nThank you,\n{host}",
			),
			'completed' => array(
				'label'  => 'Check-in completato',
				'anchor' => 'completed',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Check-in completato! ✅\n\nCiao {name},\nhai completato il check-in online con successo, grazie!\n\nAdesso controllo i documenti. Poi ti mando le informazioni per entrare nell'appartamento, con il codice di accesso.\n\nTi auguro un piacevole soggiorno!\n{host}",
				'en'     => "Check-in completed! ✅\n\nHi {name},\nyou have successfully completed your online check-in, thank you!\n\nI will now check the documents. Then I will send you the information to get into the apartment, with the access code.\n\nI wish you a pleasant stay!\n{host}",
			),
			'info'     => array(
				'label'  => 'Istruzioni per il soggiorno',
				'anchor' => 'accepted',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Ciao {name},\ni documenti sono a posto, grazie! Il tuo check-in è confermato. ✅\n\nEcco tutte le informazioni necessarie per il tuo soggiorno a {property}.\n\n📍 Indirizzo\n{address}\nhttps://www.google.com/maps/search/?api=1&query=Vicolo+Chinzica+28+Volterra\n\n🕒 Orari\n• Check-in: {arrival} dalle ore {checkin_time}\n• Check-out: {departure} entro le ore {checkout_time}\n\n🔑 Accesso all'appartamento\nAccanto alla porta d'ingresso troverai una cassetta di sicurezza contenente le chiavi.\nIl codice per aprirla è {lockbox_code}.\nUna volta ritirate le chiavi, ricordati di richiudere la cassetta e di modificare la combinazione.\n\n🚗 Parcheggio\nIn auto non si arriva alla porta. Ti consiglio il parcheggio Gioconovo, in Viale Franco Porretti, a pochi minuti a piedi dall'appartamento.\nhttps://www.google.com/maps/search/?api=1&query=Parcheggio+Gioconovo+Volterra\n\n📶 Wi-Fi\n• Rete: {wifi_name}\n• Password: {wifi_password}\n\n📖 La tua guida\n{guide_link}\n\n🌐 Sito web\nhttps://www.casa-volterra.it/\n\nPer qualsiasi necessità, prima o durante il soggiorno, rispondi qui o scrivimi su WhatsApp: {phone}\n\n{host}",
				'en'     => "Hi {name},\nyour documents are in order, thank you! Your check-in is confirmed. ✅\n\nHere is all the information you need for your stay at {property}.\n\n📍 Address\n{address}\nhttps://www.google.com/maps/search/?api=1&query=Vicolo+Chinzica+28+Volterra\n\n🕒 Times\n• Check-in: {arrival} from {checkin_time}\n• Check-out: {departure} by {checkout_time}\n\n🔑 Getting into the apartment\nNext to the front door you will find a key box with the keys inside.\nThe code to open it is {lockbox_code}.\nOnce you have taken the keys, please close the box and scramble the code.\n\n🚗 Parking\nYou cannot drive up to the door. I recommend the Gioconovo car park, in Viale Franco Porretti, a few minutes' walk from the apartment.\nhttps://www.google.com/maps/search/?api=1&query=Parcheggio+Gioconovo+Volterra\n\n📶 Wi-Fi\n• Network: {wifi_name}\n• Password: {wifi_password}\n\n📖 Your guide\n{guide_link}\n\n🌐 Website\nhttps://www.casa-volterra.it/\n\nIf you need anything, before or during your stay, reply here or write to me on WhatsApp: {phone}\n\n{host}",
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
				'label'  => 'Tutte le informazioni, il giorno prima',
				'anchor' => 'arrival',
				'days'   => -1,
				'time'   => '15:05',
				'it'     => "Ciao {name},\nstai per arrivare a Volterra! Ecco tutte le informazioni necessarie per il tuo soggiorno a {property}.\n\n📍 Indirizzo\n{address}\nhttps://www.google.com/maps/search/?api=1&query=Vicolo+Chinzica+28+Volterra\n\n🕒 Orari\n• Check-in: {arrival} dalle ore {checkin_time}\n• Check-out: {departure} entro le ore {checkout_time}\n\n🔑 Accesso all'appartamento\nAccanto alla porta d'ingresso troverai una cassetta di sicurezza contenente le chiavi.\nIl codice per aprirla è {lockbox_code}.\nUna volta ritirate le chiavi, ricordati di richiudere la cassetta e di modificare la combinazione.\n\n🚗 Parcheggio\nIn auto non si arriva alla porta. Ti consiglio il parcheggio Gioconovo, in Viale Franco Porretti, a pochi minuti a piedi dall'appartamento.\nhttps://www.google.com/maps/search/?api=1&query=Parcheggio+Gioconovo+Volterra\n\n📶 Wi-Fi\n• Rete: {wifi_name}\n• Password: {wifi_password}\n\n📖 La tua guida\n{guide_link}\n\n🌐 Sito web\nhttps://www.casa-volterra.it/\n\nPer qualsiasi necessità, prima o durante il soggiorno, rispondi qui o scrivimi su WhatsApp: {phone}\n\n{host}",
				'en'     => "Hi {name},\nyou are about to arrive in Volterra! Here is all the information you need for your stay at {property}.\n\n📍 Address\n{address}\nhttps://www.google.com/maps/search/?api=1&query=Vicolo+Chinzica+28+Volterra\n\n🕒 Times\n• Check-in: {arrival} from {checkin_time}\n• Check-out: {departure} by {checkout_time}\n\n🔑 Getting into the apartment\nNext to the front door you will find a key box with the keys inside.\nThe code to open it is {lockbox_code}.\nOnce you have taken the keys, please close the box and scramble the code.\n\n🚗 Parking\nYou cannot drive up to the door. I recommend the Gioconovo car park, in Viale Franco Porretti, a few minutes' walk from the apartment.\nhttps://www.google.com/maps/search/?api=1&query=Parcheggio+Gioconovo+Volterra\n\n📶 Wi-Fi\n• Network: {wifi_name}\n• Password: {wifi_password}\n\n📖 Your guide\n{guide_link}\n\n🌐 Website\nhttps://www.casa-volterra.it/\n\nIf you need anything, before or during your stay, reply here or write to me on WhatsApp: {phone}\n\n{host}",
			),
			'welcome' => array(
				'label'  => 'Benvenuto, il giorno dell\'arrivo',
				'anchor' => 'arrival',
				'days'   => 0,
				'time'   => '08:30',
				'it'     => "Ciao {name},\noggi è il giorno del tuo arrivo! 🏡\n\nLa casa è pronta per il check-in dalle ore {checkin_time}. Da quel momento puoi arrivare quando vuoi, in completa autonomia.\n\nIl codice, il parcheggio e il Wi-Fi sono anche nella tua guida:\n{guide_link}\n\nBuon viaggio!\n{host}",
				'en'     => "Hi {name},\ntoday is the day you arrive! 🏡\n\nThe house is ready for check-in from {checkin_time}. From then on you can arrive whenever you like and let yourself in.\n\nThe code, parking and Wi-Fi are also in your guide:\n{guide_link}\n\nHave a good trip!\n{host}",
			),
			'checkout' => array(
				'label'  => 'Saluti e istruzioni per la partenza',
				'anchor' => 'departure',
				'days'   => -1,
				'time'   => '17:00',
				'it'     => "Ciao {name},\ngrazie per aver scelto {property}! Spero che vi siate trovati bene.\n\nTi ricordo che domani il check-out è entro le ore {checkout_time}.\n\n🔑 Prima di partire\nChiudi la porta, rimetti le chiavi nella cassetta di sicurezza accanto all'ingresso, richiudila e modifica la combinazione.\n\nSe hai bisogno di aiuto, rispondi qui o scrivimi su WhatsApp: {phone}\n\nBuon viaggio e a presto!\n{host}",
				'en'     => "Hi {name},\nthank you for choosing {property}! I hope you have enjoyed your stay.\n\nA quick reminder that check-out tomorrow is by {checkout_time}.\n\n🔑 Before you leave\nClose the door, put the keys back in the key box next to the entrance, close it and scramble the code.\n\nIf you need any help, reply here or write to me on WhatsApp: {phone}\n\nHave a good trip and see you soon!\n{host}",
			),
			'thanks'   => array(
				'label'  => 'Ringraziamento e recensione',
				'anchor' => 'departure',
				'days'   => 1,
				'time'   => '11:00',
				'it'     => "Ciao {name},\ngrazie per aver soggiornato a {property}!\n\nSe ti è piaciuta la casa, una recensione ci aiuta molto.\n\nSperiamo di rivederti a Volterra!\n{host}",
				'en'     => "Hi {name},\nthank you for staying at {property}!\n\nIf you liked the house, a review helps us a lot.\n\nWe hope to see you again in Volterra!\n{host}",
			),
			'switch'   => array(
				'label'  => 'Nuovo check-in al posto di MyVikey',
				'anchor' => 'manual', // Parte solo se lo scegli tu.
				'days'   => 0,
				'time'   => '',
				'it'     => "Ciao {name},\nti scrivo per il tuo soggiorno a {property}, dal {arrival} al {departure}.\n\nDal 1° gennaio 2027 il check-in online cambia sistema: non useremo più MyVikey, ma quello del nostro sito. Ti chiedo quindi di non considerare le email di MyVikey che hai ricevuto finora e di tenere conto solo di questo messaggio.\n\n👉 Il tuo nuovo link personale per il check-in:\n{checkin_link}\n\nLa tua prenotazione è confermata e non cambia. Il check-in si completa prima dell'arrivo e bastano pochi minuti: servono i documenti degli ospiti e il pagamento della tassa di soggiorno. Dopo ti mando le informazioni per entrare in casa.\n\nPer qualsiasi dubbio rispondi pure qui.\n{host}",
				'en'     => "Hi {name},\nI am writing about your stay at {property}, from {arrival} to {departure}.\n\nFrom 1 January 2027 our online check-in moves to a new system: we will no longer use MyVikey, but the one on our own website. Please disregard the MyVikey emails you have received so far and rely only on this message.\n\n👉 Your new personal check-in link:\n{checkin_link}\n\nYour booking is confirmed and nothing about it changes. Check-in is completed before you arrive and takes a few minutes: we need the guests' ID documents and the payment of the tourist tax. After that I will send you the information to enter the house.\n\nIf you have any questions, just reply here.\n{host}",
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
			if ( ! in_array( $t['anchor'], array( 'accepted', 'manual' ), true ) ) {
				$s[ "messages.{$k}_mode" ] = array( 'type' => 'select', 'default' => 'completed' === $t['anchor'] ? 'auto' : ( in_array( $k, array( 'documents3', 'arrival', 'guide', 'welcome', 'thanks' ), true ) ? 'off' : 'suggest' ), 'options' => 'completed' === $t['anchor'] ? array( 'off' => 'Spento', 'auto' => 'Lo invia da solo' ) : array( 'off' => 'Spento', 'suggest' => 'Lo prepara, approvo io', 'auto' => 'Lo invia da solo' ), 'label' => 'Modalità' );
			}
			if ( ! in_array( $t['anchor'], array( 'booked', 'completed', 'accepted', 'manual' ), true ) ) {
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
			'lockbox_code' => '••••', // Mai quello vero nelle anteprime e nelle prove.
			'wifi_name'    => (string) \CVM\Guide\Store::get()['settings']['wifi_name'] ?: 'Wi-Fi',
			'wifi_password' => '••••••••',
			'code_from'    => \CVM\Guide\Page::date( Util::add_days( (string) $b['arrival'], -1 ), $lang ) . ', 15:00',
		) + self::vars( $b, $lang );
	}

	/** Impronte dei testi di partenza fino alla 0.35: chi non li aveva cambiati riceve quelli nuovi. */
	private const OLD = array( '14c0359b2bbf', '4a3d5fe1976d', 'fada2ccedc9a', 'faee73ca8c07', '9d18f87aa45a', '528be5eaf281', '4727478a0ea9', '88ab886e227b', '9064f90b93df', '85b7fb989ca4', '4058c5bfebb3', 'b8257beaaad9', '22563ebc7eff', '25f6bbcc62b4', 'fb74910c246c', '55450d93238a', '1a3d2043502d', '9d4d123bfdc7', 'f765fe87268a', '39dc0bcb1fb1', '9c0d99ee310c', '61f3d221872a', '25966cd048db', '86c5690b11cd', '98b405a79fb4', 'b3d7a8268098', '9e474978f30b', 'c2f127065c7d', '72425f1e4d8e', '871cba7b8696', 'e3abd6eb72db', '291183c8c88c', '1c7de4cb4b16', '642c97dc57c4', 'f4b9a3c44e0c', '253897b5ee63', '4f4c2601c3b9', '3fb266f6e8dc', '1fbd6787a32e', 'b592a2b419fb', '32166c9a9910', '6e0db4df99fc', '491d28cf7f2b', '1fe82560fb09', '02c3646d66dd', '89c619c5b497', '2b2f8e2d0bc8', '052f15b2da56', 'a70677200529', '90c6e2d0c765', 'ba83f3fa01b1', 'f2da9422a08e', 'd6f4131781b8', 'f2e84db76faf', 'e547274f9dc0', '7f3670b4f80b', '54c4c8078aad', '285a9d48549e', 'd45c1f2c5290', '0010e9e94a38', '7c09d244088f', '238f83c73ca6', 'f00c6ec2f688', '529d8be30543', '2d51f5a2760a', '29255172552b', 'e0aa5235b860', '445a0aa23eb5', '05dae533dd75', '8799337e7ccf', '5e336eb0c3f5', 'cca32496c0c7', 'df757f901abc', '6bbc2ec18168', '85f0eb3f33c3', 'e12d99ed453f', 'bbdb5666413d', 'fd43a2d7a3b5', '8e80c04e31c7', 'af92ca6d4e60', '4d06ecb38c7f', '32fdedd2bed1', '015684c56a01', '84929e6b447d', '5f1607e84105', '719c07a0ea98', '5087a19ead29', '5aff28d29c76', 'c260a00e9543', 'f38aa965a1e7', '1aa67a070a0f', '86a45a2796d3', '627a458f2cbd', '39bd57171d9d', 'bcafb0ad169f', '1e63044646cd' );

	public static function migrate(): void {
		$o = get_option( Settings::OPTION, array() );
		if ( empty( $o['messages'] ) || ! is_array( $o['messages'] ) ) {
			return;
		}
		$m = $o['messages'];
		foreach ( array( 'confirm', 'documents', 'documents2', 'documents3', 'completed', 'info', 'guide', 'welcome', 'checkout', 'thanks' ) as $k ) {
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
		return self::fill( $text, self::access( $b, 'info' === $key ) + self::vars( $b, $lang ) );
	}

	/**
	 * Codice e Wi-Fi, solo a documenti accettati. Il messaggio con le istruzioni parte in quel momento e ha già il codice;
	 * in ogni altro messaggio il codice resta vuoto (e il messaggio non parte) fino a ridosso dell'arrivo.
	 *
	 * @param array<string,mixed> $b
	 * @return array<string,string>
	 */
	private static function access( array $b, bool $now ): array {
		$ok   = \CVM\Modules::enabled( 'guide' ) && ! empty( $b['id'] ) && 'confirmed' === ( $b['status'] ?? '' ) && \CVM\Guide\Service::unlocked( $b );
		$code = $ok && ( $now ? 'after' !== \CVM\Guide\Service::phase( $b ) : \CVM\Guide\Service::code_visible( $b ) );
		return array(
			'lockbox_code'  => $code ? \CVM\Secrets::get( 'lockbox_code' ) : '',
			'wifi_name'     => $ok ? (string) \CVM\Guide\Store::get()['settings']['wifi_name'] : '',
			'wifi_password' => $ok ? \CVM\Secrets::get( 'wifi_password' ) : '',
		);
	}

	/** Il testo di questo modello, nella lingua dell'ospite, usa il segnaposto? @param array<string,mixed> $b */
	public static function uses( string $key, array $b, string $var ): bool {
		$l = self::lang( $b );
		return str_contains( (string) Settings::get( "messages.{$key}_{$l}", self::defaults()[ $key ][ $l ] ?? Translations::get( $key, $l ) ), $var );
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
