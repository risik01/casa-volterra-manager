<?php
namespace CVM\Site;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Testi e foto del sito nuovo, modificabili dalla pagina "Sito nuovo". Italiano e inglese. */
final class Content {

	public const OPTION = 'cvm_site';
	public const LANGS  = array( 'it' => 'Italiano', 'en' => 'English' );
	public const ROOMS  = array( 'principale', 'arte', 'cucina', 'soggiorno', 'bagno' );

	/** Testi: chiave → etichetta, italiano, inglese. @return array<string,array{0:string,1:string,2:string}> */
	public static function fields(): array {
		return array(
			'hero'         => array( 'Titolo', 'Una casa di Volterra, sotto le sue volte di mattoni', 'A Volterra home beneath its own brick vaults' ),
			'lead'         => array( 'Sotto il titolo', 'Tutto l\'appartamento per voi: due camere matrimoniali, cucina vera e un vicolo silenzioso a pochi metri da Piazza dei Priori.', 'The whole apartment is yours: two double bedrooms, a proper kitchen and a quiet lane a few metres from Piazza dei Priori.' ),
			'house'        => array( 'La casa: titolo', 'Novantasei metri quadri su tre piani', 'Ninety-six square metres on three floors' ),
			'house_text'   => array( 'La casa: testo', 'Ristrutturata tenendo quello che c\'era: soffitti a volta, pietra a vista, scuri in legno. Il resto è nuovo e funziona.', 'Restored around what was already there: vaulted ceilings, exposed stone, wooden shutters. Everything else is new, and works.' ),
			'principale'   => array( 'Camera principale: nome', 'Camera principale', 'Main bedroom' ),
			'principale_t' => array( 'Camera principale: testo', 'Letto matrimoniale sotto la volta di mattoni, armadio a specchio a tutta parete, cuscini e rivestimenti antiacaro.', 'A double bed under the brick vault, a full wall of mirrored wardrobe, anti-mite pillows and covers.' ),
			'arte'         => array( 'Seconda camera: nome', 'Camera arte', 'Art bedroom' ),
			'arte_t'       => array( 'Seconda camera: testo', 'Materasso in memory foam, una poltrona per leggere e un grande quadro che dà il nome alla stanza.', 'Memory foam mattress, an armchair for reading, and the large painting the room is named after.' ),
			'cucina'       => array( 'Cucina: nome', 'Cucina', 'Kitchen' ),
			'cucina_t'     => array( 'Cucina: testo', 'Tavolo grande, frigo capiente, forno, microonde, lavastoviglie, bollitore e macchina del caffè con qualche cialda di benvenuto.', 'A big table, large fridge, oven, microwave, dishwasher, kettle, and a coffee machine with a few pods to start you off.' ),
			'soggiorno'    => array( 'Soggiorno: nome', 'Soggiorno', 'Living room' ),
			'soggiorno_t'  => array( 'Soggiorno: testo', 'Divano ad angolo, libri, e una TV con Netflix e le altre app. Il camino è solo da guardare: per sicurezza non si accende.', 'Corner sofa, books, and a TV with Netflix and the usual apps. The fireplace is for looking at only: for safety it is never lit.' ),
			'bagno'        => array( 'Bagno: nome', 'Bagno e lavanderia', 'Bathroom and laundry' ),
			'bagno_t'      => array( 'Bagno: testo', 'Doccia grande con soffione, due lavabi, lavatrice e asciugatrice.', 'Large shower, two basins, washing machine and dryer.' ),
			'know'         => array( 'Da sapere: titolo', 'Meglio saperlo prima', 'Good to know before you book' ),
			'know_text'    => array( 'Da sapere: una cosa per riga, nel formato Titolo | spiegazione', "Ci sono le scale | La casa è su tre piani, senza ascensore.\nNiente aria condizionata | Trovate i ventilatori. I muri spessi aiutano.\nL'auto resta fuori | Il centro è zona a traffico limitato. Il parcheggio più vicino è a Porta San Francesco, ma i posti sono pochi.\nCulla e seggiolone su richiesta | Chiedeteli prima di arrivare e li fate trovare pronti.\nNiente animali, fumo o feste | Il vicolo è abitato e silenzioso.", "There are stairs | The house is on three floors, with no lift.\nNo air conditioning | You will find fans. The thick walls help.\nThe car stays outside | The centre is a restricted traffic zone. The nearest car park is Porta San Francesco, with only a few spaces.\nCot and high chair on request | Ask before you arrive and they will be ready.\nNo pets, smoking or parties | People live on this lane, and it is quiet." ),
			'where'        => array( 'Dove siamo: titolo', 'Dentro le mura, a due passi da tutto', 'Inside the walls, steps from everything' ),
			'where_text'   => array( 'Dove siamo: testo', 'Si esce a piedi: Piazza dei Priori è a pochi metri, il Teatro romano, il museo etrusco e le botteghe dell\'alabastro sono nel centro storico.', 'You go out on foot: Piazza dei Priori is a few metres away, and the Roman theatre, the Etruscan museum and the alabaster workshops are all in the old town.' ),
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
		$slugs = array(
			'hero'       => array( 'foto-camera-da-letto-principale-6' ),
			'principale' => array( 'foto-camera-da-letto-principale-5', 'foto-camera-da-letto-principale-2', 'foto-camera-da-letto-principale-7' ),
			'arte'       => array( 'foto-camera-da-letto-arte-3', 'foto-camera-da-letto-arte-1' ),
			'cucina'     => array( 'casa-volterra-la-cucina-3', 'casa-volterra-la-cucina-5', 'casa-volterra-la-cucina-7' ),
			'soggiorno'  => array( 'casa-volterra-living-room-3', 'casa-volterra-living-room-5' ),
			'bagno'      => array( 'casa-volterra-il-bagno-7', 'casa-volterra-il-bagno-3', 'casa-volterra-il-bagno-8' ),
			'where'      => array( 'home' ),
		)[ $key ] ?? array();
		$out = array();
		foreach ( $slugs as $s ) {
			$p = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'name' => $s, 'numberposts' => 1, 'fields' => 'ids' ) );
			if ( $p && wp_attachment_is_image( $p[0] ) ) {
				$out[] = (int) $p[0];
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
		foreach ( array_merge( array( 'hero', 'where' ), self::ROOMS ) as $k ) {
			$ids = array_values( array_filter( array_map( 'absint', explode( ',', (string) ( $in['photos'][ $k ] ?? '' ) ) ), 'wp_attachment_is_image' ) );
			if ( $ids && $ids !== self::photos_default( $k ) ) {
				$out['photos'][ $k ] = array_slice( $ids, 0, 12 );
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
