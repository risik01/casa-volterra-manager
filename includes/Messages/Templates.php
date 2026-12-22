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
	 * anchor: booked = subito dopo la prenotazione; arrival / departure = giorni rispetto alla data.
	 *
	 * @return array<string,array{label:string,anchor:string,days:int,time:string,it:string,en:string}>
	 */
	public static function defaults(): array {
		return array(
			'confirm'  => array(
				'label'  => 'Conferma e benvenuto',
				'anchor' => 'booked',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Ciao {name},\ngrazie per aver prenotato {property}! Ti aspettiamo dal {arrival} al {departure}.\n\nIl check-in è dalle {checkin_time}, il check-out entro le {checkout_time}. \n\nPer favore completa qui il check-in online: registra tutti gli ospiti e paga la tassa di soggiorno. Appena fatto riceverai la guida della casa.\n{checkin_link}\n\nPer qualsiasi domanda rispondi pure qui.\nA presto!",
				'en'     => "Hi {name},\nthank you for booking {property}! We look forward to welcoming you from {arrival} to {departure}.\n\nCheck-in is from {checkin_time}, check-out by {checkout_time}. \n\nPlease complete your online check-in here: register all guests and pay the tourist tax. Once done, you will receive the house guide.\n{checkin_link}\n\nIf you have any questions, just reply here.\nSee you soon!",
			),
			'info'     => array(
				'label'  => 'Tutte le informazioni (dopo che hai accettato i documenti)',
				'anchor' => 'accepted',
				'days'   => 0,
				'time'   => '00:00',
				'it'     => "Ciao {name},\nè tutto a posto, grazie! Qui trovi tutte le informazioni per il tuo soggiorno dal {arrival} al {departure}: come arrivare, codice di accesso, Wi-Fi e regole della casa.\n{guide_link}\n\nIl check-in è dalle {checkin_time}. Il codice della cassetta delle chiavi compare nella guida dal {code_from}.\n\nPer qualsiasi cosa rispondi pure qui. A presto!",
				'en'     => "Hi {name},\neverything is in order, thank you! Here is all the information for your stay from {arrival} to {departure}: how to get here, access code, Wi-Fi and house rules.\n{guide_link}\n\nCheck-in is from {checkin_time}. The key box code appears in the guide from {code_from}.\n\nIf you need anything, just reply here. See you soon!",
			),
			'documents' => array(
				'label'  => 'Promemoria check-in',
				'anchor' => 'arrival',
				'days'   => -7,
				'time'   => '10:00',
				'it'     => "Ciao {name},\nmanca poco al tuo arrivo a {property}! Manca ancora il check-in online: la legge italiana chiede di registrare tutti gli ospiti.\n\nCompila qui i dati di ogni persona e paga la tassa di soggiorno, bastano pochi minuti:\n{checkin_link}\n\nGrazie!",
				'en'     => "Hi {name},\nyour stay at {property} is getting close! Your online check-in is still missing: Italian law requires us to register every guest.\n\nPlease fill in the details of each person and pay the tourist tax here, it only takes a few minutes:\n{checkin_link}\n\nThank you!",
			),
			'arrival'  => array(
				'label'  => 'Istruzioni per l\'arrivo',
				'anchor' => 'arrival',
				'days'   => -2,
				'time'   => '10:00',
				'it'     => "Ciao {name},\nti aspettiamo il {arrival} dalle {checkin_time}.\n\nIndirizzo: {address}\n\n{directions}\n\nA che ora pensi di arrivare?",
				'en'     => "Hi {name},\nwe look forward to seeing you on {arrival} from {checkin_time}.\n\nAddress: {address}\n\n{directions}\n\nWhat time do you expect to arrive?",
			),
			'guide'    => array(
				'label'  => 'Guida della casa',
				'anchor' => 'arrival',
				'days'   => 0,
				'time'   => '09:00',
				'it'     => "Buongiorno {name},\noggi si parte! Qui trovi la guida della casa, con tutto quello che serve e i nostri consigli su Volterra:\n{guide_link}\n\nBuon viaggio!",
				'en'     => "Good morning {name},\ntoday is the day! Here is the house guide, with everything you need and our tips for Volterra:\n{guide_link}\n\nHave a safe trip!",
			),
			'checkout' => array(
				'label'  => 'Promemoria per la partenza',
				'anchor' => 'departure',
				'days'   => -1,
				'time'   => '17:00',
				'it'     => "Ciao {name},\nspero che il soggiorno stia andando bene. Ti ricordo che domani il check-out è entro le {checkout_time}.\n\nGrazie e buona serata!",
				'en'     => "Hi {name},\nI hope you are enjoying your stay. A quick reminder that check-out tomorrow is by {checkout_time}.\n\nThank you and have a lovely evening!",
			),
			'thanks'   => array(
				'label'  => 'Ringraziamento e recensione',
				'anchor' => 'departure',
				'days'   => 1,
				'time'   => '11:00',
				'it'     => "Ciao {name},\ngrazie per essere stati a {property}! Se vi siete trovati bene, una recensione ci aiuta molto.\n\nSperiamo di rivedervi a Volterra!",
				'en'     => "Hi {name},\nthank you for staying at {property}! If you enjoyed it, a review would help us a lot.\n\nWe hope to see you again in Volterra!",
			),
		);
	}

	/**
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		$s = array(
			'messages.auto_enabled'     => array( 'type' => 'bool', 'default' => false, 'label' => 'Prepara i messaggi automatici', 'help' => 'Spento: nessun messaggio viene preparato o inviato da solo. Accendilo dopo aver spento gli automatismi di Smoobu e MyVikey, altrimenti gli ospiti ricevono tutto due volte.' ),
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
				$s[ "messages.{$k}_mode" ] = array( 'type' => 'select', 'default' => 'suggest', 'options' => array( 'off' => 'Spento', 'suggest' => 'Lo prepara, approvo io', 'auto' => 'Lo invia da solo' ), 'label' => 'Modalità' );
			}
			if ( ! in_array( $t['anchor'], array( 'booked', 'accepted' ), true ) ) {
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
			'nights'        => (string) Util::nights( (string) $b['arrival'], (string) $b['departure'] ),
			'guests'        => (string) ( (int) ( $b['adults'] ?? 0 ) + (int) ( $b['children'] ?? 0 ) ),
			'checkin_time'  => (string) Settings::get( 'property.checkin_time', '15:00' ),
			'checkout_time' => (string) Settings::get( 'property.checkout_time', '10:00' ),
			'code_from'     => (string) apply_filters( 'cvm_code_from', '', $b, $date ),
			'address'       => (string) Settings::get( 'property.address', '' ),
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
		$vars    = self::vars( $b, $lang );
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
