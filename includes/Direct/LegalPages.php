<?php
namespace CVM\Direct;

use CVM\Log;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Bozze delle pagine privacy e condizioni, riempite con le impostazioni. Restano bozze finché non le pubblica il titolare. */
final class LegalPages {

	/** @return array{id:int,url:string,created:bool,updated:bool} */
	public static function draft( string $kind ): array {
		$key = 'terms' === $kind ? 'terms' : 'privacy';
		$old = get_posts( array( 'post_type' => 'page', 'post_status' => array( 'draft', 'publish', 'pending', 'private' ), 'meta_key' => '_cvm_legal', 'meta_value' => $key, 'numberposts' => 1 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$txt = 'terms' === $key ? self::terms() : self::privacy();
		$id  = $old ? (int) $old[0]->ID : 0;
		$new = ! $id;
		$upd = false;
		if ( $new ) {
			$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'terms' === $key ? 'Condizioni di prenotazione' : 'Privacy degli ospiti', 'post_content' => wp_slash( $txt ), 'meta_input' => array( '_cvm_legal' => $key ) ), true );
			if ( is_wp_error( $id ) ) {
				throw new \RuntimeException( $id->get_error_message() );
			}
		} elseif ( 'draft' === $old[0]->post_status && self::untouched( $old[0] ) ) {
			wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $txt ) ) );
			$upd = true;
		}
		if ( $new || $upd ) {
			update_post_meta( $id, '_cvm_legal_hash', md5( (string) get_post( $id )->post_content ) );
			Log::info( 'direct', ( $new ? 'Bozza creata: ' : 'Bozza aggiornata: ' ) . $key, array( 'pagina' => $id ) );
		}
		return array( 'id' => (int) $id, 'url' => admin_url( 'post.php?post=' . (int) $id . '&action=edit' ), 'created' => $new, 'updated' => $upd );
	}

	/**
	 * Pubblica le condizioni all'indirizzo che il sito usa già (/terms-conditions/), così link e
	 * collegamenti restano validi. Il testo di prima va in una pagina privata: non si perde nulla.
	 */
	public static function publish_terms(): array {
		$d    = get_post( self::draft( 'terms' )['id'] );
		// Già pubblicate e mai ritoccate a mano: si aggiornano con le impostazioni di adesso.
		$text = 'publish' === $d->post_status && self::untouched( $d ) ? self::terms() : (string) $d->post_content;
		if ( str_contains( $text, '[DA SCRIVERE' ) ) {
			throw new \RuntimeException( 'Nella bozza ci sono ancora parti da scrivere.' );
		}
		$old  = get_page_by_path( 'terms-conditions' );
		$id   = (int) $d->ID;
		$kept = 0;
		if ( $old && (int) $old->ID !== $id ) {
			$kept = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'private', 'post_title' => $old->post_title . ' (vecchie, archivio)', 'post_name' => 'vecchie-condizioni-archivio', 'post_content' => $old->post_content ) ), true );
			if ( is_wp_error( $kept ) ) {
				throw new \RuntimeException( $kept->get_error_message() );
			}
			foreach ( get_post_meta( $old->ID ) as $k => $vals ) {
				// Elementor e simili tengono il testo vecchio nei loro campi: va in archivio anche quello.
				if ( preg_match( '/^(_elementor_|_cmplz_|_cvm_en$)/', $k ) ) {
					foreach ( $vals as $v ) {
						add_post_meta( $kept, $k, wp_slash( maybe_unserialize( $v ) ) );
					}
					delete_post_meta( $old->ID, $k );
				}
			}
			$id = (int) $old->ID;
			wp_update_post( array( 'ID' => $id, 'post_title' => 'Condizioni di prenotazione', 'post_content' => wp_slash( $text ), 'post_excerpt' => '', 'post_status' => 'publish' ) );
			update_post_meta( $id, '_cvm_legal', 'terms' );
			delete_post_meta( $d->ID, '_cvm_legal' );
			wp_trash_post( $d->ID );
		} else {
			wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $text ), 'post_status' => 'publish', 'post_name' => 'terms-conditions' ) );
		}
		foreach ( array( 'rank_math_title', 'rank_math_description' ) as $k ) {
			delete_post_meta( $id, $k );
		}
		update_post_meta( $id, '_cvm_legal_hash', md5( (string) get_post( $id )->post_content ) );
		\CVM\Site\English::set( $id, 'Booking terms', self::terms_en() );
		Settings::update( array( 'direct' => array( 'terms_url' => (string) get_permalink( $id ) ) ) );
		do_action( 'litespeed_purge_all' );
		Log::info( 'direct', 'Condizioni di prenotazione pubblicate', array( 'pagina' => $id, 'archivio' => $kept ) );
		return array( 'id' => $id, 'url' => (string) get_permalink( $id ), 'archive' => $kept );
	}

	/** Pubblica la privacy con la versione inglese e la collega a check-in e prenotazione. @return array{id:int,url:string} */
	public static function publish_privacy(): array {
		$p    = get_post( self::draft( 'privacy' )['id'] );
		$mine = ! self::untouched( $p );
		$text = $mine ? (string) $p->post_content : self::privacy();
		$en   = self::privacy_en();
		if ( str_contains( $text . $en, '[DA SCRIVERE' ) ) {
			throw new \RuntimeException( 'Nella bozza ci sono ancora parti da scrivere.' );
		}
		if ( ! str_contains( $text, 'id="english"' ) ) { // Leggibile da tutti anche dove il sito non ha la versione inglese.
			$text = '<p lang="en"><a href="#english">English version below</a></p>' . "\n" . $text . "\n" . '<div lang="en" id="english">' . "\n<h2>English version</h2>\n" . $en . '</div>';
		}
		wp_update_post( wp_slash( array( 'ID' => $p->ID, 'post_status' => 'publish', 'post_name' => 'privacy-ospiti', 'post_content' => $text ) ) );
		if ( ! $mine ) {
			update_post_meta( $p->ID, '_cvm_legal_hash', md5( (string) get_post( $p->ID )->post_content ) );
		}
		\CVM\Site\English::set( $p->ID, 'Guest privacy notice', $en );
		$url = (string) get_permalink( $p->ID );
		Settings::update( array( 'direct' => array( 'privacy_url' => $url ) ) );
		do_action( 'litespeed_purge_all' );
		Log::info( 'direct', 'Pagina privacy pubblicata', array( 'pagina' => $p->ID ) );
		return array( 'id' => (int) $p->ID, 'url' => $url );
	}

	/** Una bozza ritoccata a mano non si sovrascrive mai. */
	private static function untouched( \WP_Post $p ): bool {
		$h = (string) get_post_meta( $p->ID, '_cvm_legal_hash', true );
		// Le prime bozze non avevano l'impronta: valgono come intatte se nessuno le ha più salvate.
		return '' !== $h ? md5( $p->post_content ) === $h : $p->post_date === $p->post_modified;
	}

	private static function v( string $path, string $missing ): string {
		$v = trim( (string) Settings::get( $path, '' ) );
		return '' !== $v ? esc_html( $v ) : '[DA SCRIVERE: ' . $missing . ']';
	}

	/** @param array<int,array{0:string,1:string|string[]}> $blocks Titolo e testo; una lista diventa un elenco. */
	private static function html( array $blocks ): string {
		$o = '';
		foreach ( $blocks as [ $h, $t ] ) {
			$o .= '<h2>' . $h . "</h2>\n" . ( is_array( $t ) ? "<ul>\n<li>" . implode( "</li>\n<li>", $t ) . "</li>\n</ul>\n" : '<p>' . $t . "</p>\n" );
		}
		return $o;
	}

	private static function owner(): string {
		return self::v( 'property.owner', 'nome del titolare' ) . ', ' . self::v( 'property.address', 'indirizzo' ) . ', email ' . self::v( 'property.owner_email', 'email per la privacy' );
	}

	private static function privacy(): string {
		$name = self::v( 'property.name', 'nome' );
		$cam  = (int) Settings::get( 'property.camera_days', 0 );
		$ga   = '' !== \CVM\Site\Consent::id();
		$all  = \CVM\Site\Visits::on();
		return self::html(
			array_filter( array(
				array( 'Chi tratta i tuoi dati', 'Titolare del trattamento: ' . self::owner() . '. Gestisce la locazione turistica ' . $name . '.' ),
				array( 'Quali dati raccogliamo', array( 'Prenotazione: nome, contatti, date, numero di ospiti e importi, ricevuti da te o dal portale su cui hai prenotato.', 'Check-in online: per ogni ospite nome, cognome, sesso, data e luogo di nascita, cittadinanza, residenza; per l\'ospite principale anche tipo, numero e luogo di rilascio del documento.', 'Foto del documento dell\'ospite principale, fronte e retro.', 'Tassa di soggiorno: importo, esito del pagamento ed eventuale motivo di esenzione. I dati della carta li tratta solo Stripe: noi non li vediamo.', 'Messaggi che ci scambiamo.' ) ),
				array( 'Perché li usiamo', array( 'Per gestire la prenotazione e il soggiorno: è necessario per eseguire il contratto.', 'Per comunicare le persone alloggiate alla Polizia di Stato (articolo 109 del TULPS): è un obbligo di legge.', 'Per la rilevazione statistica del turismo e per l\'imposta di soggiorno: è un obbligo di legge.', 'Per controllare che i dati inseriti corrispondano al documento, tramite le foto.', 'Per gli obblighi fiscali e contabili.', 'Per mandarti offerte per email, solo se lo hai chiesto e confermato. Per scegliere a chi scrivere guardiamo anche la recensione che ci hai lasciato. Puoi cancellarti da ogni email, senza conseguenze sul soggiorno.' ) ),
				array( 'È obbligatorio?', 'I dati degli ospiti richiesti dalla legge sono obbligatori: senza, non possiamo ospitarti.' ),
				array( 'Chi li riceve', array_values( array_filter( array( 'Polizia di Stato, attraverso il portale Alloggiati Web.', 'Comune di Volterra e Regione Toscana, attraverso la piattaforma Motourist/Unicom: ricevono dati statistici e imposta, senza nome né documento.', 'Stripe, per i pagamenti.', 'Beds24, che collega il nostro calendario ai portali.', 'Aruba, che ospita il sito.', 'off' !== Settings::get( 'messages.ai_mode', 'off' ) ? 'Anthropic, fornitore del servizio di intelligenza artificiale che prepara le risposte ai tuoi messaggi. ' . ( 'auto' === Settings::get( 'messages.ai_mode', 'off' ) ? 'Le risposte semplici partono in automatico e lo diciamo nel messaggio; una persona legge tutto e prende ogni decisione.' : 'Ogni risposta la controlla una persona prima dell\'invio.' ) : null, \CVM\Modules::enabled( 'guide' ) && ! empty( \CVM\Guide\Store::get()['settings']['show_chat'] ) ? 'Anthropic, anche per la chat facoltativa nella guida personale: le domande che scrivi lì ricevono una risposta automatica e possiamo leggerle. Non prende decisioni sulla tua prenotazione.' : null, 'Il portale su cui hai prenotato, che tratta i dati per conto proprio.', 'Il consulente fiscale e le autorità, quando la legge lo richiede.' ) ) ) ),
				array( 'Trasferimenti fuori dall\'Unione Europea', 'Alcuni fornitori, come Stripe, possono trattare dati fuori dall\'Unione Europea con le garanzie previste dagli articoli 45 e 46 del GDPR.' ),
				array( 'Per quanto tempo', array( 'Foto del documento: fino alla ricevuta della Polizia, e comunque non oltre 7 giorni dopo la partenza.', 'Dati degli ospiti per la Polizia: fino alla ricevuta della comunicazione, poi si cancellano.', 'Ricevute di Alloggiati Web: 5 anni.', 'Documenti fiscali e dell\'imposta di soggiorno: 10 anni.', 'Messaggi e chat della guida: ' . (int) Settings::get( 'messages.retention_months', 24 ) . ' mesi dopo la partenza.', 'Iscrizione alle offerte: finché non ti cancelli.' ) ),
				$cam ? array( 'Telecamera', 'All\'esterno c\'è una sola telecamera, che inquadra soltanto gli accessi. Serve per la sicurezza e per verificare gli arrivi, nel nostro legittimo interesse. Non ci sono telecamere all\'interno. Le registrazioni si cancellano dopo ' . $cam . ( 1 === $cam ? ' giorno' : ' giorni' ) . '.' ) : null,
				array( 'Cookie', ( $ga ? 'Il sito non usa cookie pubblicitari. I cookie tecnici, per esempio quando si entra in un\'area riservata o per ricordare la tua scelta, non richiedono un consenso. Solo se accetti usiamo Google Analytics, di Google Ireland Limited, per contare le visite: salva i cookie _ga e _ga_…, che durano al massimo 2 anni, e i dati possono arrivare anche a Google LLC negli Stati Uniti, che aderisce al Data Privacy Framework. ' . ( $all ? 'Tutte le visite, anche di chi rifiuta, si contano in forma anonima dal nostro server: a Google Analytics arrivano pagina, sito di provenienza, tipo di dispositivo e lingua, senza cookie e senza indirizzo IP, con un numero casuale che cambia ogni giorno. Lo facciamo per sapere quante persone visitano il sito, nel nostro legittimo interesse. Se prenoti, accanto alla prenotazione annotiamo da quale sito sei arrivato, per esempio Google. ' : 'Se rifiuti non parte nulla. ' ) . 'Puoi cambiare idea quando vuoi da “Scelta sui cookie”, in fondo a ogni pagina; dopo 6 mesi te lo richiediamo. ' : 'Il sito non usa cookie pubblicitari né statistiche sui visitatori. Usa solo cookie tecnici, per esempio quando si entra in un\'area riservata: per questi non serve un consenso. ' ) . 'Il pagamento con carta avviene su una pagina di Stripe, che ha la sua informativa.' ),
				array( 'I tuoi diritti', 'Puoi chiedere accesso, correzione, cancellazione, limitazione e copia dei tuoi dati, oppure opporti, scrivendo a ' . self::v( 'property.owner_email', 'email per la privacy' ) . '. Alcuni dati non si possono cancellare finché la legge ci obbliga a tenerli. Puoi anche presentare reclamo al Garante per la protezione dei dati personali (garanteprivacy.it).' ),
				array( 'Aggiornamenti', 'Versione del ' . wp_date( 'j F Y' ) . '.' ),
			) )
		);
	}

	private static function privacy_en(): string {
		$cam = (int) Settings::get( 'property.camera_days', 0 );
		$ga  = '' !== \CVM\Site\Consent::id();
		$all  = \CVM\Site\Visits::on();
		$ai  = 'off' !== Settings::get( 'messages.ai_mode', 'off' );
		$ch  = \CVM\Modules::enabled( 'guide' ) && ! empty( \CVM\Guide\Store::get()['settings']['show_chat'] );
		return self::html(
			array_values( array_filter( array(
				array( 'Who handles your data', 'Data controller: ' . self::owner() . '. The controller runs the holiday rental ' . self::v( 'property.name', 'nome' ) . '.' ),
				array( 'What we collect', array( 'Booking: name, contact details, dates, number of guests and amounts, received from you or from the website where you booked.', 'Online check-in: for every guest, first and last name, sex, date and place of birth, citizenship and residence; for the main guest, also the type, number and place of issue of the ID document.', 'Photos of the main guest\'s ID document, front and back.', 'Tourist tax: amount, payment result and any reason for exemption. Card details are handled only by Stripe: we never see them.', 'Messages we exchange.' ) ),
				array( 'Why we use it', array( 'To manage your booking and stay: this is necessary to perform the contract.', 'To report guests to the Italian State Police (article 109 of the TULPS): this is a legal obligation.', 'For tourism statistics and the tourist tax: this is a legal obligation.', 'To check that the details entered match the document, using the photos.', 'For tax and accounting obligations.', 'To send you offers by email, only if you asked for them and confirmed. To choose who to write to, we also look at the review you left us. You can unsubscribe from every email, with no effect on your stay.' ) ),
				array( 'Is it mandatory?', 'The guest details required by law are mandatory: without them we cannot host you.' ),
				array( 'Who receives it', array_values( array_filter( array( 'The Italian State Police, through the Alloggiati Web portal.', 'The Municipality of Volterra and the Tuscany Region, through the Motourist/Unicom platform: they receive statistics and tax data, without names or documents.', 'Stripe, for payments.', 'Beds24, which connects our calendar to the booking websites.', 'Aruba, which hosts this website.', $ai ? 'Anthropic, the provider of the artificial intelligence service that drafts replies to your messages. ' . ( 'auto' === Settings::get( 'messages.ai_mode', 'off' ) ? 'Simple replies are sent automatically and we say so in the message; a person reads everything and makes every decision.' : 'A person checks every reply before it is sent.' ) : null, $ch ? 'Anthropic, also for the optional chat in your personal guide: the questions you write there get an automatic answer and we can read them. It makes no decisions about your booking.' : null, 'The website where you booked, which handles the data on its own behalf.', 'Our tax adviser and the authorities, when the law requires it.' ) ) ) ),
				array( 'Transfers outside the European Union', 'Some providers, such as Stripe, may process data outside the European Union with the safeguards set out in articles 45 and 46 of the GDPR.' ),
				array( 'How long we keep it', array( 'Photos of the document: until the Police receipt, and in any case no later than 7 days after departure.', 'Guest details for the Police: until the receipt of the report, then they are deleted.', 'Alloggiati Web receipts: 5 years.', 'Tax and tourist tax documents: 10 years.', 'Messages and guide chat: ' . (int) Settings::get( 'messages.retention_months', 24 ) . ' months after departure.', 'Offer subscription: until you unsubscribe.' ) ),
				$cam ? array( 'Camera', 'There is only one camera, outside, and it films only the entrances. It is there for security and to check arrivals, in our legitimate interest. There are no cameras inside. Recordings are deleted after ' . $cam . ( 1 === $cam ? ' day' : ' days' ) . '.' ) : null,
				array( 'Cookies', ( $ga ? 'This website uses no advertising cookies. Technical cookies, for example when someone signs in to a private area or to remember your choice, need no consent. Only if you accept, we use Google Analytics, by Google Ireland Limited, to count visits: it stores the cookies _ga and _ga_…, which last up to 2 years, and data may also reach Google LLC in the United States, which takes part in the Data Privacy Framework. ' . ( $all ? 'Every visit, including those of people who decline, is counted anonymously by our server: Google Analytics receives the page, the referring site, the type of device and the language, without cookies and without the IP address, with a random number that changes every day. We do this to know how many people visit the website, in our legitimate interest. If you book, we note next to the booking which website you came from, for example Google. ' : 'If you decline, nothing is sent. ' ) . 'You can change your mind at any time from “Cookie choice” at the bottom of every page; we ask again after 6 months. ' : 'This website uses no advertising cookies and no visitor statistics. It only uses technical cookies, for example when someone signs in to a private area: these need no consent. ' ) . 'Card payments take place on a Stripe page, which has its own privacy notice.' ),
				array( 'Your rights', 'You can ask to access, correct, delete, restrict or receive a copy of your data, or object to its use, by writing to ' . self::v( 'property.owner_email', 'email per la privacy' ) . '. Some data cannot be deleted while the law requires us to keep it. You can also complain to the Italian data protection authority (garanteprivacy.it). If the two versions differ, the Italian one prevails.' ),
				array( 'Updates', 'Version of ' . gmdate( 'j F Y' ) . '.' ),
			) ) )
		);
	}

	private static function terms(): string {
		$days = (int) Settings::get( 'direct.free_cancel_days', 0 );
		$late = (int) Settings::get( 'direct.late_refund_pct', 0 );
		$dep  = 'deposit' === (string) Settings::get( 'direct.payment_mode', '' ) ? 'Alla prenotazione paghi un acconto del ' . (int) Settings::get( 'direct.deposit_pct', 0 ) . '%. Il saldo si addebita sulla stessa carta ' . (int) Settings::get( 'direct.balance_days', 0 ) . ' giorni prima dell\'arrivo.' : 'Il soggiorno si paga per intero alla prenotazione.';
		return self::html(
			array(
				array( 'Chi affitta', self::owner() . '. Locazione turistica ' . self::v( 'property.name', 'nome' ) . ', CIN ' . self::v( 'property.cin', 'codice CIN' ) . '.' ),
				array( 'Prenotazione', 'La prenotazione è confermata quando il pagamento riesce e ricevi l\'email di conferma.' ),
				array( 'Prezzo e pagamento', $dep . ' Il pagamento con carta è gestito da Stripe. L\'imposta di soggiorno non è compresa e si paga con il check-in online.' ),
				array( 'Cancellazione', ( $days > 0 ? 'Fino a ' . $days . ' giorni prima dell\'arrivo ricevi il rimborso completo.' : 'Il rimborso completo non è previsto.' ) . ( $late > 0 ? ' Dopo, il rimborso è del ' . $late . '%.' : ' Dopo non c\'è rimborso.' ) . ' Per i soggiorni con date fissate non si applica il recesso di 14 giorni previsto per gli acquisti online.' ),
				array( 'Arrivo e partenza', 'Arrivo dalle ' . esc_html( (string) Settings::get( 'property.checkin_time', '' ) ) . ', partenza entro le ' . esc_html( (string) Settings::get( 'property.checkout_time', '' ) ) . '. Prima dell\'arrivo ogni ospite va registrato con il check-in online, come chiede la legge. Senza registrazione non possiamo consegnare l\'accesso.' ),
				array( 'Uso della casa', array_merge( array( 'Possono soggiornare al massimo ' . (int) Settings::get( 'property.max_guests', 4 ) . ' persone, tutte registrate.', 'Rispetta le regole della casa scritte nella guida e la quiete dei vicini.', 'I danni causati durante il soggiorno sono a carico di chi ha prenotato.' ), array_map( 'esc_html', array_values( array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( 'direct.house_rules', '' ) ) ) ) ) ?: array( '[DA SCRIVERE: regole su animali, fumo e feste]' ) ) ) ),
				array( 'Legge applicabile', 'Si applica la legge italiana. Se sei un consumatore, è competente il giudice del luogo in cui risiedi.' ),
			)
		);
	}

	/** Le stesse condizioni in inglese, scritte e non tradotte a macchina. */
	private static function terms_en(): string {
		$days  = (int) Settings::get( 'direct.free_cancel_days', 0 );
		$late  = (int) Settings::get( 'direct.late_refund_pct', 0 );
		$dep   = 'deposit' === (string) Settings::get( 'direct.payment_mode', '' ) ? 'When you book you pay a ' . (int) Settings::get( 'direct.deposit_pct', 0 ) . '% deposit. The balance is charged to the same card ' . (int) Settings::get( 'direct.balance_days', 0 ) . ' days before arrival.' : 'The stay is paid in full when you book.';
		$rules = array( 'At most ' . (int) Settings::get( 'property.max_guests', 4 ) . ' people may stay, all of them registered.', 'Follow the house rules in the guide and respect the neighbours\' quiet.', 'The person who booked pays for any damage caused during the stay.' );
		$it    = strtolower( (string) Settings::get( 'direct.house_rules', '' ) );
		foreach ( array( 'animali' => 'Pets are not allowed.', 'fumare' => 'Smoking is not allowed anywhere in the house.', 'feste' => 'Parties and events are not allowed.' ) as $k => $t ) {
			if ( str_contains( $it, $k ) ) {
				$rules[] = $t;
			}
		}
		return self::html(
			array(
				array( 'Who is renting', self::v( 'property.owner', 'nome del titolare' ) . ', ' . self::v( 'property.address', 'indirizzo' ) . ', Italy, email ' . self::v( 'property.owner_email', 'email' ) . '. Tourist rental ' . self::v( 'property.name', 'nome' ) . ', CIN ' . self::v( 'property.cin', 'codice CIN' ) . '.' ),
				array( 'Booking', 'Your booking is confirmed when the payment succeeds and you receive the confirmation email.' ),
				array( 'Price and payment', $dep . ' Card payments are handled by Stripe. The tourist tax is not included and is paid during online check-in.' ),
				array( 'Cancellation', ( $days > 0 ? 'Up to ' . $days . ' days before arrival you get a full refund.' : 'Full refunds are not available.' ) . ( $late > 0 ? ' After that, the refund is ' . $late . '%.' : ' After that, there is no refund.' ) . ' The 14-day right of withdrawal for online purchases does not apply to stays with fixed dates.' ),
				array( 'Arrival and departure', 'Arrival from ' . esc_html( (string) Settings::get( 'property.checkin_time', '' ) ) . ', departure by ' . esc_html( (string) Settings::get( 'property.checkout_time', '' ) ) . '. Before arrival every guest must be registered through online check-in, as Italian law requires. Without registration we cannot give you access.' ),
				array( 'Using the house', $rules ),
				array( 'Applicable law', 'Italian law applies. If you are a consumer, the court of your place of residence has jurisdiction. If the two versions differ, the Italian one prevails.' ),
			)
		);
	}
}
