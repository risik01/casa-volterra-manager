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
		return self::html(
			array_filter( array(
				array( 'Chi tratta i tuoi dati', 'Titolare del trattamento: ' . self::owner() . '. Gestisce la locazione turistica ' . $name . '.' ),
				array( 'Quali dati raccogliamo', array( 'Prenotazione: nome, contatti, date, numero di ospiti e importi, ricevuti da te o dal portale su cui hai prenotato.', 'Check-in online: per ogni ospite nome, cognome, sesso, data e luogo di nascita, cittadinanza, residenza; per l\'ospite principale anche tipo, numero e luogo di rilascio del documento.', 'Foto del documento dell\'ospite principale, fronte e retro.', 'Tassa di soggiorno: importo, esito del pagamento ed eventuale motivo di esenzione. I dati della carta li tratta solo Stripe: noi non li vediamo.', 'Messaggi che ci scambiamo.' ) ),
				array( 'Perché li usiamo', array( 'Per gestire la prenotazione e il soggiorno: è necessario per eseguire il contratto.', 'Per comunicare le persone alloggiate alla Polizia di Stato (articolo 109 del TULPS): è un obbligo di legge.', 'Per la rilevazione statistica del turismo e per l\'imposta di soggiorno: è un obbligo di legge.', 'Per controllare che i dati inseriti corrispondano al documento, tramite le foto.', 'Per gli obblighi fiscali e contabili.' ) ),
				array( 'È obbligatorio?', 'I dati degli ospiti richiesti dalla legge sono obbligatori: senza, non possiamo ospitarti.' ),
				array( 'Chi li riceve', array_values( array_filter( array( 'Polizia di Stato, attraverso il portale Alloggiati Web.', 'Comune di Volterra e Regione Toscana, attraverso la piattaforma Motourist/Unicom: ricevono dati statistici e imposta, senza nome né documento.', 'Stripe, per i pagamenti.', 'Beds24, che collega il nostro calendario ai portali.', 'Aruba, che ospita il sito.', 'off' !== Settings::get( 'messages.ai_mode', 'off' ) ? 'Anthropic, fornitore del servizio di intelligenza artificiale che prepara le bozze di risposta ai tuoi messaggi. Ogni risposta la controlla una persona prima dell\'invio.' : null, \CVM\Modules::enabled( 'guide' ) && ! empty( \CVM\Guide\Store::get()['settings']['show_chat'] ) ? 'Anthropic, anche per la chat facoltativa nella guida personale: le domande che scrivi lì ricevono una risposta automatica e possiamo leggerle. Non prende decisioni sulla tua prenotazione.' : null, 'Il portale su cui hai prenotato, che tratta i dati per conto proprio.', 'Il consulente fiscale e le autorità, quando la legge lo richiede.' ) ) ) ),
				array( 'Trasferimenti fuori dall\'Unione Europea', 'Alcuni fornitori, come Stripe, possono trattare dati fuori dall\'Unione Europea con le garanzie previste dagli articoli 45 e 46 del GDPR.' ),
				array( 'Per quanto tempo', array( 'Foto del documento: fino alla ricevuta della Polizia, e comunque non oltre 7 giorni dopo la partenza.', 'Dati degli ospiti per la Polizia: fino alla ricevuta della comunicazione, poi si cancellano.', 'Ricevute di Alloggiati Web: 5 anni.', 'Documenti fiscali e dell\'imposta di soggiorno: 10 anni.', 'Messaggi e chat della guida: ' . (int) Settings::get( 'messages.retention_months', 24 ) . ' mesi dopo la partenza.' ) ),
				$cam ? array( 'Telecamera', 'All\'esterno c\'è una sola telecamera, che inquadra soltanto gli accessi. Serve per la sicurezza e per verificare gli arrivi, nel nostro legittimo interesse. Non ci sono telecamere all\'interno. Le registrazioni si cancellano dopo ' . $cam . ( 1 === $cam ? ' giorno' : ' giorni' ) . '.' ) : null,
				array( 'I tuoi diritti', 'Puoi chiedere accesso, correzione, cancellazione, limitazione e copia dei tuoi dati, oppure opporti, scrivendo a ' . self::v( 'property.owner_email', 'email per la privacy' ) . '. Alcuni dati non si possono cancellare finché la legge ci obbliga a tenerli. Puoi anche presentare reclamo al Garante per la protezione dei dati personali (garanteprivacy.it).' ),
				array( 'Aggiornamenti', 'Versione del ' . wp_date( 'j F Y' ) . '.' ),
			) )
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
				array( 'Cancellazione', ( $days > 0 ? 'Fino a ' . $days . ' giorni prima dell\'arrivo ricevi il rimborso completo.' : 'Il rimborso completo non è previsto.' ) . ' Dopo, il rimborso è del ' . $late . '%. Per i soggiorni con date fissate non si applica il recesso di 14 giorni previsto per gli acquisti online.' ),
				array( 'Arrivo e partenza', 'Arrivo dalle ' . esc_html( (string) Settings::get( 'property.checkin_time', '' ) ) . ', partenza entro le ' . esc_html( (string) Settings::get( 'property.checkout_time', '' ) ) . '. Prima dell\'arrivo ogni ospite va registrato con il check-in online, come chiede la legge. Senza registrazione non possiamo consegnare l\'accesso.' ),
				array( 'Uso della casa', array_merge( array( 'Possono soggiornare al massimo ' . (int) Settings::get( 'property.max_guests', 4 ) . ' persone, tutte registrate.', 'Rispetta le regole della casa scritte nella guida e la quiete dei vicini.', 'I danni causati durante il soggiorno sono a carico di chi ha prenotato.' ), array_map( 'esc_html', array_values( array_filter( array_map( 'trim', explode( "\n", (string) Settings::get( 'direct.house_rules', '' ) ) ) ) ) ?: array( '[DA SCRIVERE: regole su animali, fumo e feste]' ) ) ) ),
				array( 'Legge applicabile', 'Si applica la legge italiana. Se sei un consumatore, è competente il giudice del luogo in cui risiedi.' ),
			)
		);
	}
}
