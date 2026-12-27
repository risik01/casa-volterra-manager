<?php
namespace CVM\Site;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Testi e foto del sito nuovo, modificabili dalla pagina "Sito nuovo". Italiano e inglese. */
final class Content {

	public const OPTION = 'cvm_site';
	public const LANGS  = array( 'it' => 'Italiano', 'en' => 'English' );
	public const ROOMS  = array( 'principale', 'arte', 'cucina', 'soggiorno', 'bagno' );

	/** Zone con foto: chiave → etichetta, più foto. @return array<string,array{0:string,1:bool}> */
	public static function photo_keys(): array {
		return array(
			'hero'       => array( 'Slide in apertura', true ),
			'welcome'    => array( 'Benvenuti', false ),
			'principale' => array( 'Camera principale', true ),
			'arte'       => array( 'Seconda camera', true ),
			'cucina'     => array( 'Cucina', true ),
			'soggiorno'  => array( 'Soggiorno', true ),
			'bagno'      => array( 'Bagno', true ),
			'gallery'    => array( 'Galleria: le prime 6 si vedono in pagina', true ),
			'ristoranti' => array( 'Vicinanze: ristoranti', false ),
			'musei'      => array( 'Vicinanze: musei', false ),
			'luoghi'     => array( 'Vicinanze: luoghi', false ),
			'cultura'    => array( 'Vicinanze: cultura', false ),
		);
	}

	/** Pagine già scritte sulla città: chiave → indirizzo della pagina, icona. @return array<string,array{0:string,1:string}> */
	public const AREA = array(
		'ristoranti' => array( 'dinning-retail', 'fork' ),
		'musei'      => array( 'musei-pinacoteche', 'museum' ),
		'luoghi'     => array( 'luoghi', 'tower' ),
		'cultura'    => array( 'volterra-attrazioni-culturali', 'mask' ),
	);

	/** Testi: chiave → etichetta, italiano, inglese. @return array<string,array{0:string,1:string,2:string}> */
	public static function fields(): array {
		return array(
			'hero'         => array( 'Titolo sulle foto', 'La tua casa nel cuore di Volterra', 'Your home in the heart of Volterra' ),
			'lead'         => array( 'Sotto il titolo', 'Appartamento intero nel centro storico, a pochi metri da Piazza dei Priori', 'A whole apartment in the old town, a few metres from Piazza dei Priori' ),
			'welcome'      => array( 'Benvenuti: titolo', 'Benvenuti a Volterra!', 'Welcome to Volterra!' ),
			'welcome_text' => array( 'Benvenuti: testo', "Volterra è una delle dodici città etrusche: un borgo toscano tra la Val d'Elsa e la Val di Cecina, da girare tutto a piedi.\n\nCasa Volterra è in un vicolo tranquillo dentro le mura. Uscite dalla porta e siete già in centro.", "Volterra was one of the twelve Etruscan cities: a Tuscan hill town between Val d'Elsa and Val di Cecina, made to be explored on foot.\n\nCasa Volterra stands on a quiet lane inside the walls. Step out of the door and you are already in the centre." ),
			'house'        => array( 'La casa: titolo', "L'appartamento Casa Volterra", 'The Casa Volterra apartment' ),
			'house_text'   => array( 'La casa: testo', 'Ristrutturato su tre piani, con soffitti a volta in mattoni e pietra a vista: due camere matrimoniali, cucina con penisola, soggiorno, bagno con doccia grande e lavanderia. Si entra da soli, con il self check-in.', 'Restored over three floors, with vaulted brick ceilings and exposed stone: two double bedrooms, a kitchen with peninsula, living room, bathroom with a large shower, and laundry. You let yourselves in, with self check-in.' ),
			'brief'        => array( 'In breve: titolo', 'Casa Volterra in breve', 'Casa Volterra at a glance' ),
			'brief_text'   => array( 'In breve: testo', "Casa Volterra è un appartamento intero di 96 metri quadri nel centro storico di Volterra, in Toscana, a pochi metri da Piazza dei Priori. Ospita fino a 4 persone in due camere matrimoniali, con cucina, soggiorno e un bagno.\n\nÈ adatta a coppie, famiglie e amici che vogliono visitare Volterra a piedi: musei, ristoranti e botteghe sono fuori dalla porta. È su tre piani senza ascensore, quindi è meno adatta a chi fatica con le scale.\n\nSi prenota direttamente su questo sito, senza passare dai portali, e si parla con chi la gestisce.", "Casa Volterra is a whole 96-square-metre apartment in the old town of Volterra, Tuscany, a few metres from Piazza dei Priori. It sleeps up to 4 people in two double bedrooms, with a kitchen, a living room and one bathroom.\n\nIt suits couples, families and friends who want to explore Volterra on foot: museums, restaurants and shops are right outside the door. It is on three floors with no lift, so it suits you less if stairs are difficult.\n\nYou book directly on this website, without going through the portals, and you deal with the people who run it." ),
			'brief_desc'   => array( 'Descrizione per Google', 'Appartamento intero per 4 persone nel centro storico di Volterra, a pochi metri da Piazza dei Priori. Due camere, cucina e self check-in. Prenoti direttamente da noi.', 'Whole apartment for 4 in the old town of Volterra, a few metres from Piazza dei Priori. Two bedrooms, kitchen and self check-in. Book directly with us.' ),
			'principale'   => array( 'Camera principale: nome', 'Camera da letto principale', 'Main bedroom' ),
			'principale_t' => array( 'Camera principale: testo', 'Letto matrimoniale sotto la volta di mattoni, mobili in legno, quattro cuscini e rivestimenti antiacaro per dormire bene anche con le allergie.', 'A double bed under the brick vault, wooden furniture, four pillows and anti-mite covers, so allergy sufferers sleep well too.' ),
			'arte'         => array( 'Seconda camera: nome', 'Seconda camera matrimoniale', 'Second double bedroom' ),
			'arte_t'       => array( 'Seconda camera: testo', 'Materasso in memory foam, cuscini antiallergici e un grande quadro pieno di colore sopra il letto.', 'Memory foam mattress, anti-allergy pillows and a large, colourful painting above the bed.' ),
			'cucina'       => array( 'Cucina: nome', 'La cucina', 'The kitchen' ),
			'cucina_t'     => array( 'Cucina: testo', 'Tavolo grande, frigo capiente, forno, microonde, lavastoviglie, bollitore e macchina del caffè. Tutto quello che serve per cucinare davvero.', 'A big table, large fridge, oven, microwave, dishwasher, kettle and coffee machine. All you need to cook properly.' ),
			'soggiorno'    => array( 'Soggiorno: nome', 'Il soggiorno', 'The living room' ),
			'soggiorno_t'  => array( 'Soggiorno: testo', 'Divano ad angolo e TV con Netflix e le altre app, con luci che seguono le immagini. Il camino è decorativo e non si accende.', 'Corner sofa and a TV with Netflix and other apps, with lights that follow the picture. The fireplace is decorative and is never lit.' ),
			'bagno'        => array( 'Bagno: nome', 'Il bagno', 'The bathroom' ),
			'bagno_t'      => array( 'Bagno: testo', 'Doccia grande a cascata con cromoterapia, doppio lavabo, lavatrice e asciugatrice.', 'Large rain shower with colour lighting, two basins, washing machine and dryer.' ),
			'services'     => array( 'Servizi: titolo', 'Tutto quello che trovate', 'What you will find' ),
			'services_t'   => array( 'Servizi: uno per riga, icona | nome', "key | Self check-in\nwifi | Wi-Fi\ntv | TV con Netflix\nfork | Cucina completa\ncoffee | Macchina del caffè\ndish | Lavastoviglie\nwash | Lavatrice\nwind | Asciugatrice\nshower | Doccia con cromoterapia\nfan | Ventilatori\niron | Ferro e asse da stiro\nshield | Estintore e sensore CO", "key | Self check-in\nwifi | Wi-Fi\ntv | TV with Netflix\nfork | Full kitchen\ncoffee | Coffee machine\ndish | Dishwasher\nwash | Washing machine\nwind | Dryer\nshower | Shower with colour lighting\nfan | Fans\niron | Iron and ironing board\nshield | Extinguisher and CO alarm" ),
			'gallery'      => array( 'Galleria: titolo', 'Gli spazi di Casa Volterra', 'Inside Casa Volterra' ),
			'around'       => array( 'Vicinanze: titolo', 'Nelle vicinanze', 'Nearby' ),
			'ristoranti'   => array( 'Vicinanze 1: nome', 'Ristoranti', 'Restaurants' ),
			'ristoranti_t' => array( 'Vicinanze 1: testo', 'Trattorie di famiglia, enoteche e botteghe lungo le vie del centro.', 'Family-run trattorias, wine bars and shops along the old streets.' ),
			'musei'        => array( 'Vicinanze 2: nome', 'Musei', 'Museums' ),
			'musei_t'      => array( 'Vicinanze 2: testo', 'Il Guarnacci con le urne etrusche, la Pinacoteca, l\'Ecomuseo dell\'alabastro.', 'The Guarnacci with its Etruscan urns, the art gallery, the alabaster museum.' ),
			'luoghi'       => array( 'Vicinanze 3: nome', 'Luoghi', 'Places' ),
			'luoghi_t'     => array( 'Vicinanze 3: testo', 'Piazza dei Priori, il Teatro romano, la Porta all\'Arco, le Balze.', 'Piazza dei Priori, the Roman theatre, Porta all\'Arco, the Balze cliffs.' ),
			'cultura'      => array( 'Vicinanze 4: nome', 'Cultura e feste', 'Culture and festivals' ),
			'cultura_t'    => array( 'Vicinanze 4: testo', 'Volterra AD 1398, il teatro, le rievocazioni e le feste durante l\'anno.', 'Volterra AD 1398, theatre, historical re-enactments and festivals all year.' ),
			'events'       => array( 'Eventi: titolo', 'Prossimi eventi', 'Coming up' ),
			'news'         => array( 'News: titolo', 'News e consigli', 'News and tips' ),
			'book'         => array( 'Prenota: titolo', 'Prenota il tuo soggiorno', 'Book your stay' ),
			'book_text'    => array( 'Prenota: testo', 'Scegli le date sul calendario: vedi subito il prezzo e prenoti direttamente da noi.', 'Pick your dates on the calendar: you see the price at once and book directly with us.' ),
			'inhouse'      => array( 'QR in casa: titolo', 'Benvenuti a Casa Volterra', 'Welcome to Casa Volterra' ),
			'inhouse_text' => array( 'QR in casa: sotto il titolo', 'Mappe, consigli ed eventi per girare Volterra. E in fondo un regalo per quando tornate.', 'Maps, tips and events for exploring Volterra. And, further down, a gift for when you come back.' ),
			'gift'         => array( 'QR in casa: titolo del regalo', 'Tornate a trovarci', 'Come back and see us' ),
			'gift_text'    => array( 'QR in casa: testo del regalo', 'Avete già scelto Casa Volterra una volta: la prossima vi costa meno. Prenotate dal nostro sito e usate questo codice.', 'You have already chosen Casa Volterra once: next time costs less. Book on our website and use this code.' ),
			'gift_code'    => array( 'QR in casa: codice sconto', 'FAVORITEGUEST', 'FAVORITEGUEST' ),
			'gift_list'    => array( 'QR in casa: vantaggi, uno per riga, icona | titolo | testo', "coffee | Un cestino di benvenuto | Prodotti locali scelti da noi, pronti al vostro arrivo.\nkey | Prima degli altri | Se siete iscritti alle nostre email vi avvisiamo in anticipo per estate, ponti e feste.\ntower | Un ricordo di Volterra | Una cartolina o un piccolo oggetto da portare a casa.", "coffee | A welcome basket | Local products we have chosen, ready when you arrive.\nkey | Before everyone else | If you are on our mailing list we tell you early about summer, long weekends and holidays.\ntower | A keepsake from Volterra | A postcard or a small object to take home." ),
			'know'         => array( 'Da sapere: titolo', 'Buono a sapersi', 'Good to know' ),
			'know_text'    => array( 'Da sapere: uno per riga, icona | titolo | testo', "stairs | Ci sono le scale | La casa è su tre piani, senza ascensore.\nfan | Niente aria condizionata | Ci sono i ventilatori.\ncar | Zona a traffico limitato | Il parcheggio più vicino è a Porta San Francesco, con pochi posti.\nbaby | Culla e seggiolone | Su richiesta, prima dell'arrivo.\nnopet | Niente animali, fumo e feste | Il vicolo è abitato e silenzioso.\nkey | Arrivate quando volete | Dopo l'orario di check-in entrate da soli.", "stairs | There are stairs | The house is on three floors, with no lift.\nfan | No air conditioning | Fans are provided.\ncar | Restricted traffic zone | The nearest car park is Porta San Francesco, with few spaces.\nbaby | Cot and high chair | On request, before you arrive.\nnopet | No pets, smoking or parties | People live on this quiet lane.\nkey | Arrive when you like | After check-in time you let yourselves in." ),
		);
	}

	/** @return array<string,mixed> */
	public static function data(): array {
		$d = get_option( self::OPTION, array() );
		return is_array( $d ) ? $d : array();
	}

	public static function text( string $key, string $lang ): string {
		$v = trim( (string) ( self::data()['text'][ $lang ][ $key ] ?? '' ) );
		return '' !== $v ? $v : ( self::fields()[ $key ][ 'en' === $lang ? 2 : 1 ] ?? '' );
	}

	/** Foto di una zona della casa; se non scelte, quelle già caricate per le vecchie pagine. @return int[] */
	public static function photos( string $key ): array {
		$ids = self::data()['photos'][ $key ] ?? null;
		if ( is_array( $ids ) ) {
			return array_values( array_filter( array_map( 'absint', $ids ), 'wp_attachment_is_image' ) );
		}
		$d     = '2020/11/Schermata-2018-05-28-alle-';
		$files = array(
			'hero'       => array( '2020/11/home.jpg', $d . '12.40.04.png', $d . '10.19.54.png', $d . '12.38.34.png', $d . '12.40.55.png' ),
			'welcome'    => array( $d . '12.40.55.png' ),
			'principale' => array( $d . '10.19.54.png', $d . '10.20.17.png' ),
			'arte'       => array( $d . '10.20.46.png', $d . '12.37.46.png', $d . '10.20.54.png' ),
			'cucina'     => array( $d . '12.38.34.png', $d . '12.38.20.png', $d . '12.38.45.png', $d . '12.39.05.png' ),
			'soggiorno'  => array( $d . '10.19.46.png', $d . '12.37.55-1.png', $d . '12.38.11.png' ),
			'bagno'      => array( $d . '12.39.28.png', $d . '12.39.42.png', $d . '12.39.55.png' ),
			'gallery'    => array( $d . '12.40.04.png', $d . '12.38.20.png', $d . '12.40.55.png', $d . '12.39.28.png', $d . '10.20.17.png', $d . '12.37.46.png', $d . '12.38.45.png', $d . '12.38.57.png', $d . '12.39.20.png', $d . '12.38.11.png', $d . '12.39.55.png', $d . '12.40.21.png', $d . '12.40.38.png' ),
			'ristoranti' => array( '2018/07/lacantinadifabio-06.jpg' ),
			'musei'      => array( '2021/01/palazzo-dei-priori-13.jpg' ),
			'luoghi'     => array( '2018/07/piazza-dei-priori.jpg' ),
			'cultura'    => array( '2021/01/Volterra-AD-1398-Piazza-Priori-2-scaled.jpg' ),
		)[ $key ] ?? array();
		global $wpdb;
		$out = array();
		foreach ( $files as $f ) {
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $f ) );
			if ( $id && wp_attachment_is_image( $id ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $in */
	public static function save( array $in ): void {
		$out = array( 'text' => array(), 'photos' => array() );
		foreach ( array_keys( self::LANGS ) as $l ) {
			foreach ( self::fields() as $k => $f ) {
				$v = mb_substr( trim( sanitize_textarea_field( (string) ( $in['text'][ $l ][ $k ] ?? '' ) ) ), 0, 3000 );
				// Si salva solo ciò che è diverso, così i testi migliorati negli aggiornamenti arrivano.
				if ( '' !== $v && str_replace( "\r", '', $v ) !== $f[ 'en' === $l ? 2 : 1 ] ) {
					$out['text'][ $l ][ $k ] = str_replace( "\r", '', $v );
				}
			}
		}
		foreach ( array_keys( self::photo_keys() ) as $k ) {
			$ids = array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $in['photos'][ $k ] ?? '' ) ) ), 'wp_attachment_is_image' ) );
			if ( $ids && $ids !== self::photos_default( $k ) ) {
				$out['photos'][ $k ] = array_slice( $ids, 0, 30 );
			}
		}
		update_option( self::OPTION, $out, false );
	}

	/** @return int[] */
	private static function photos_default( string $k ): array {
		$d = get_option( self::OPTION );
		delete_option( self::OPTION );
		$ids = self::photos( $k );
		if ( false !== $d ) {
			update_option( self::OPTION, $d, false );
		}
		return $ids;
	}

	/** Domande con le risposte prese dalle impostazioni. @return array<int,array{0:string,1:string}> */
	public static function faq( string $l ): array {
		$g   = static fn( string $k, $d = '' ) => Settings::get( $k, $d );
		$in  = (string) $g( 'property.checkin_time', '15:00' );
		$out = (string) $g( 'property.checkout_time', '10:00' );
		$tax = str_replace( '.', ',', rtrim( rtrim( number_format( (float) $g( 'checkin.tax_rate', 0 ), 2, '.', '' ), '0' ), '.' ) );
		$mx  = (int) $g( 'checkin.tax_max_nights', 0 );
		$age = (int) $g( 'checkin.tax_child_age', 0 );
		$dep = (int) $g( 'direct.deposit_pct', 30 );
		$bal = (int) $g( 'direct.balance_days', 14 );
		$fr  = (int) $g( 'direct.free_cancel_days', 30 );
		$late = (int) $g( 'direct.late_refund_pct', 0 );
		if ( ! $g( 'checkin.tax_enabled', true ) ) {
			$tax = '0';
		}
		$q   = 'en' === $l ? array(
			array( 'What time can we arrive and leave?', "Check-in is from {$in}, check-out by {$out}. You let yourselves in, so arriving late is not a problem." ),
			array( 'How do we get in?', 'After you book you complete the online check-in: guest details, a photo of your ID and the tourist tax. Then you receive your personal guide, with everything you need to get in.' ),
			array( 'How do I pay?', 'deposit' === $g( 'direct.payment_mode', 'deposit' ) ? "By card on Stripe's secure page: {$dep}% when you book, the rest {$bal} days before you arrive." : 'By card on Stripe\'s secure page, when you book.' ),
			array( 'Can I cancel?', "Yes, with a full refund up to {$fr} days before arrival. " . ( $late ? "After that we refund {$late}%." : 'After that there is no refund.' ) ),
			array( 'How much is the tourist tax?', "€{$tax} per person per night" . ( $mx ? ", for the first {$mx} nights" : '' ) . ( $age ? ". Children under {$age} do not pay" : '' ) . '.' ),
		) : array(
			array( 'A che ora si arriva e si parte?', "Si entra dalle {$in} e si esce entro le {$out}. Entrate da soli: se arrivate tardi non è un problema." ),
			array( 'Come si entra?', 'Dopo la prenotazione fate il check-in online: dati degli ospiti, foto del documento e tassa di soggiorno. Poi ricevete la vostra guida personale, con tutto quello che serve per entrare.' ),
			array( 'Come si paga?', 'deposit' === $g( 'direct.payment_mode', 'deposit' ) ? "Con carta, sulla pagina sicura di Stripe: {$dep}% quando prenotate, il resto {$bal} giorni prima dell'arrivo." : 'Con carta, sulla pagina sicura di Stripe, quando prenotate.' ),
			array( 'Si può cancellare?', "Sì, con rimborso completo fino a {$fr} giorni prima dell'arrivo. " . ( $late ? "Dopo rimborsiamo il {$late}%." : 'Dopo non c\'è rimborso.' ) ),
			array( 'Quanto costa la tassa di soggiorno?', "{$tax} € a persona a notte" . ( $mx ? ", per le prime {$mx} notti" : '' ) . ( $age ? ". Sotto i {$age} anni non si paga" : '' ) . '.' ),
		);
		if ( '0' === $tax || '' === $tax ) {
			array_pop( $q );
		}
		return $q;
	}
}
