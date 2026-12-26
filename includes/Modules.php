<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Registro dei moduli. Ogni modulo si accende e si spegne da Casa Volterra → Moduli;
 * il nucleo (calendario, prenotazioni, impostazioni, aggiornamenti) è sempre attivo.
 */
final class Modules {

	/**
	 * @return array<string,array{name:string,description:string,core?:bool,default?:bool,planned?:string,requires?:string[]}>
	 */
	public static function all(): array {
		return array(
			'core'          => array(
				'name'        => 'Calendario e prenotazioni',
				'description' => 'Calendario, elenco prenotazioni, cruscotto, registro attività, aggiornamenti da GitHub.',
				'core'        => true,
			),
			'beds24'        => array(
				'name'        => 'Collegamento Beds24',
				'description' => 'Prenotazioni, prezzi, blocchi e messaggi da e verso Airbnb, Booking.com e Vrbo. Con verifica guidata del collegamento.',
				'default'     => true,
			),
			'ical'          => array(
				'name'        => 'Calendari iCal',
				'description' => 'Calendari dei portali in ingresso (riserva) e feed iCal in uscita.',
				'default'     => true,
			),
			'smoobu'        => array(
				'name'        => 'Import da Smoobu',
				'description' => 'Porta qui lo storico delle prenotazioni prima di disdire Smoobu.',
				'default'     => true,
			),
			'homeassistant' => array(
				'name'        => 'Home Assistant',
				'description' => 'Stato della casa via API con token e notifiche via webhook.',
				'default'     => true,
			),
			'direct'        => array(
				'name'        => 'Prenotazione diretta',
				'description' => 'Motore di prenotazione sul sito con pagamento Stripe, acconto e saldo automatico, cauzione, shortcode, blocco e iframe.',
				'default'     => true,
			),
			'checkin'       => array(
				'name'        => 'Check-in online e tassa di soggiorno',
				'description' => 'L\'ospite registra le persone e paga la tassa con Stripe: la guida si apre da sola. Tu accetti le foto del documento e l\'ospite riceve da solo tutte le informazioni.',
				'default'     => true,
			),
			'compliance'    => array(
				'name'        => 'Polizia e Comune',
				'description' => 'Schedine ad Alloggiati Web e archivio cifrato delle ricevute. Richiede il modulo Check-in. Statistiche e imposta al Comune con Motourist.',
				'default'     => true,
			),
			'messages'      => array(
				'name'        => 'Messaggi e automazioni',
				'description' => 'Casella unica dei portali, modelli in italiano e inglese, invii da approvare o automatici.',
				'default'     => true,
			),
			'guests'        => array(
				'name'        => 'Ospiti e offerte',
				'description' => 'Rubrica di chi ha già soggiornato, recensioni dei portali e offerte per email a chi ha detto sì.',
				'default'     => true,
			),
			'guide'         => array(
				'name'        => 'Guida ospiti',
				'description' => 'Guida personale per ogni prenotazione, a sezioni da accendere e spegnere, tradotta con l\'IA, con il codice della cassetta visibile solo a ridosso dell\'arrivo.',
				'default'     => true,
			),
			'cleaning'      => array(
				'name'        => 'Pulizie',
				'description' => 'Calendario delle pulizie dalle prenotazioni, con app per chi pulisce, conti del mese, fatture e voti. Prende il posto di Calendario Pulizie.',
				'default'     => true,
			),
			'tv'            => array(
				'name'        => 'ScreenTV',
				'description' => 'La TV dell\'appartamento. Il passaggio dal vecchio TV Launcher si fa dalla pagina ScreenTV, a casa vuota.',
				'core'        => true,
			),
			'articles'      => array(
				'name'        => 'Articoli ed eventi',
				'description' => 'Bozze scritte con l\'IA, con fonti verificate e la tua approvazione. Elenco eventi sempre aggiornato per il sito. Prende il posto di AI Editor.',
				'default'     => true,
			),
			'site'          => array(
				'name'        => 'Sito nuovo',
				'description' => 'Il sito rifatto senza Elementor e Hotel Booking, con prezzi, date e regole prese dal plugin. Per ora solo in anteprima.',
				'default'     => true,
			),
			'app'           => array(
				'name'        => 'App per il telefono',
				'description' => 'Oggi, messaggi, ospiti e calendario in un\'app da mettere sulla schermata Home, con notifiche.',
				'default'     => true,
			),
			'pricing'       => array(
				'name'        => 'Prezzi: dinamici, per portale, radar eventi',
				'description' => 'Motore prezzi con stagioni, giorni, eventi, ritmo, anticipo e buchi; un prezzo diverso per ogni portale; radar eventi con IA che impara dopo ogni evento.',
				'default'     => true,
			),
		);
	}

	public static function enabled( string $id ): bool {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		if ( ! empty( $all[ $id ]['core'] ) ) {
			return true;
		}
		if ( ! empty( $all[ $id ]['planned'] ) ) {
			return false;
		}
		return (bool) Settings::get( "modules.{$id}", $all[ $id ]['default'] ?? true );
	}

	/**
	 * Moduli che si possono accendere e spegnere.
	 *
	 * @return string[]
	 */
	public static function toggleable(): array {
		$out = array();
		foreach ( self::all() as $id => $m ) {
			if ( empty( $m['core'] ) && empty( $m['planned'] ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}
}
