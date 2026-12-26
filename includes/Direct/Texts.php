<?php
namespace CVM\Direct;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Tutti i testi che vede l'ospite (widget, pagina della prenotazione, email),
 * in italiano e inglese. Ognuno si può riscrivere in Prenotazione diretta → Testi.
 * I segnaposto tra graffe ({n}, {amount}, {date}…) vengono sostituiti.
 */
final class Texts {

	/**
	 * @return array<string,string>
	 */
	public static function languages(): array {
		return array(
			'it' => 'Italiano',
			'en' => 'English',
		);
	}

	/**
	 * Gruppi per la schermata di modifica.
	 *
	 * @return array<string,array{label:string,keys:string[]}>
	 */
	public static function groups(): array {
		$d    = self::defaults()['it'];
		$keys = array_keys( $d );
		$pick = static fn( string $prefix ) => array_values( array_filter( $keys, static fn( $k ) => str_starts_with( $k, $prefix ) ) );
		$email = $pick( 'email_' );
		$manage = array_merge( $pick( 'manage_' ), $pick( 'status_' ), $pick( 'cancel_' ), $pick( 'pay_balance' ), $pick( 'balance_' ) );
		$errors = $pick( 'err_' );
		$widget = array_values( array_diff( $keys, $email, $manage, $errors ) );
		return array(
			'widget' => array(
				'label' => 'Modulo di prenotazione',
				'keys'  => $widget,
			),
			'errors' => array(
				'label' => 'Messaggi di errore',
				'keys'  => $errors,
			),
			'manage' => array(
				'label' => 'Pagina "La tua prenotazione"',
				'keys'  => $manage,
			),
			'email'  => array(
				'label' => 'Email all\'ospite',
				'keys'  => $email,
			),
		);
	}

	public static function is_multiline( string $key ): bool {
		return str_ends_with( $key, '_intro' ) || in_array( $key, array( 'email_signature', 'cancel_policy', 'tax_note', 'security_note', 'pay_later_note' ), true );
	}

	/**
	 * @return array<string,array<string,string>>
	 */
	public static function defaults(): array {
		return array(
			'it' => array(
				'title'              => 'Prenota direttamente',
				'subtitle'           => 'Il prezzo migliore è qui: nessuna commissione dei portali.',
				'arrival'            => 'Arrivo',
				'departure'          => 'Partenza',
				'select_dates'       => 'Scegli la data di arrivo',
				'select_departure'   => 'Ora scegli la data di partenza',
				'clear'              => 'Cambia date',
				'prev_month'         => 'Mese precedente',
				'next_month'         => 'Mese successivo',
				'legend_available'   => 'Libero',
				'legend_unavailable' => 'Occupato',
				'per_night'          => '/notte',
				'from_price'         => 'da {amount} a notte',
				'guests'             => 'Ospiti',
				'adults'             => 'Adulti',
				'children'           => 'Bambini (2-{child} anni)',
				'infants'            => 'Neonati (0-2 anni)',
				'pets'               => 'Animali',
				'nights_one'         => '{n} notte',
				'nights_many'        => '{n} notti',
				'min_stay'           => 'minimo {n} notti',
				'extras_title'       => 'Servizi extra',
				'per_stay'           => 'a soggiorno',
				'per_night_unit'     => 'a notte',
				'per_guest'          => 'a persona',
				'per_guest_night'    => 'a persona a notte',
				'promo_label'        => 'Hai un codice sconto?',
				'promo_apply'        => 'Applica',
				'summary_title'      => 'Riepilogo',
				'line_accommodation' => 'Soggiorno, {nights}',
				'line_los_discount'  => 'Sconto soggiorno lungo ({pct}%)',
				'line_promo'         => 'Codice {code}',
				'line_cleaning'      => 'Pulizie finali',
				'line_guard'         => 'Sconto prenotazione diretta',
				'line_extra_guests'  => 'Ospiti in più',
				'line_pets'          => 'Animali',
				'total'              => 'Totale',
				'pay_now'            => 'Da pagare ora',
				'pay_later'          => 'Saldo il {date}',
				'pay_later_note'     => 'Il saldo viene addebitato in automatico sulla stessa carta.',
				'security_note'      => 'Cauzione di {amount}: bloccata sulla carta il giorno prima dell\'arrivo, non addebitata, e liberata dopo la partenza.',
				'tax_note'           => 'Imposta di soggiorno esclusa: si paga a parte prima dell\'arrivo.',
				'your_details'       => 'I tuoi dati',
				'first_name'         => 'Nome',
				'last_name'          => 'Cognome',
				'email'              => 'Email',
				'phone'              => 'Telefono',
				'country'            => 'Paese',
				'arrival_time'       => 'Orario di arrivo previsto',
				'notes'              => 'Richieste o domande',
				'invoice'            => 'Dati per la fattura (ragione sociale, P. IVA o codice fiscale, indirizzo)',
				'optional'           => 'facoltativo',
				'accept_terms'       => 'Ho letto e accetto le condizioni di prenotazione',
				'terms_link'         => 'Condizioni',
				'privacy_link'       => 'Privacy',
				'book_button'        => 'Prenota e paga {amount}',
				'secure_payment'     => 'Pagamento sicuro con Stripe. Le date restano bloccate per te {minutes} minuti.',
				'loading'            => 'Un momento…',
				'redirecting'        => 'Ti porto al pagamento sicuro…',
				'check_availability' => 'Verifica disponibilità',
				'book_these_dates'   => 'Prenota queste date',
				'contact_us'         => 'Scrivici',
				'payment_cancelled'  => 'Pagamento annullato: le date sono di nuovo libere, puoi riprovare quando vuoi.',
				'choose_dates_first' => 'Scegli le date per vedere il prezzo.',
				'go_to_payment'      => 'Vai al pagamento',
				'continue'           => 'Continua',
				'err_unavailable'    => 'Le date scelte non sono disponibili.',
				'err_min_stay'       => 'Per questo arrivo il soggiorno minimo è di {n} notti.',
				'err_max_stay'       => 'Il soggiorno massimo prenotabile online è di {n} notti.',
				'err_arrival_day'    => 'In questo giorno non sono previsti arrivi.',
				'err_departure_day'  => 'In questo giorno non sono previste partenze.',
				'err_advance'        => 'Questa data non è più prenotabile online: scrivici.',
				'err_too_far'        => 'Le prenotazioni per queste date non sono ancora aperte.',
				'err_guests'         => 'Il numero massimo di ospiti è {n}.',
				'err_no_children'    => 'La casa non è adatta ai bambini.',
				'err_no_infants'     => 'La casa non è adatta ai neonati.',
				'err_no_pets'        => 'Gli animali non sono ammessi.',
				'err_no_price'       => 'Alcune notti non hanno ancora un prezzo: scrivici per un preventivo.',
				'err_promo'          => 'Codice sconto non valido o scaduto.',
				'err_promo_min'      => 'Questo codice vale per soggiorni da almeno {n} notti.',
				'err_fields'         => 'Controlla i campi evidenziati.',
				'err_terms'          => 'Per continuare accetta le condizioni.',
				'err_rate'           => 'Troppi tentativi: riprova tra qualche minuto.',
				'err_generic'        => 'Qualcosa non ha funzionato. Riprova tra poco o scrivici.',
				'err_payment_setup'  => 'I pagamenti online non sono ancora attivi: scrivici per prenotare.',
				'err_price_changed'  => 'Il prezzo è stato aggiornato proprio ora: controlla il nuovo totale e riprova.',
				'err_adults'         => 'Serve almeno un adulto.',
				'manage_title'       => 'La tua prenotazione',
				'manage_ref'         => 'Codice prenotazione',
				'manage_thanks'      => 'Grazie, {name}!',
				'manage_processing'  => 'Stiamo registrando il pagamento: la pagina si aggiorna da sola.',
				'manage_expired'     => 'Il tempo per il pagamento è scaduto e le date sono state liberate. Puoi prenotare di nuovo.',
				'manage_not_found'   => 'Prenotazione non trovata. Controlla il link nella email.',
				'manage_paid'        => 'Pagato',
				'manage_checkin'     => 'Check-in dalle {checkin} · check-out entro le {checkout}',
				'manage_contact'     => 'Per qualsiasi cosa: {contact}',
				'manage_dates'       => 'Date',
				'manage_guests'      => 'Ospiti',
				'status_confirmed'   => 'Confermata',
				'status_pending'     => 'In attesa del pagamento',
				'status_cancelled'   => 'Cancellata',
				'balance_due'        => 'Saldo di {amount} il {date}',
				'balance_failed'     => 'Il pagamento del saldo non è riuscito. Puoi pagarlo qui sotto.',
				'balance_paid'       => 'Tutto pagato. A presto!',
				'pay_balance_button' => 'Paga il saldo di {amount}',
				'cancel_title'       => 'Cancellazione',
				'cancel_policy'      => 'Cancellazione gratuita fino a {days} giorni prima dell\'arrivo. Dopo, rimborso del {pct}% di quanto pagato.',
				'cancel_button'      => 'Cancella la prenotazione',
				'cancel_confirm'     => 'Vuoi davvero cancellare? Ti rimborseremo {amount}.',
				'cancel_done'        => 'Prenotazione cancellata. Il rimborso di {amount} arriverà sulla carta in 5-10 giorni lavorativi.',
				'email_confirm_subject'        => 'Prenotazione confermata · {property} · {dates}',
				'email_confirm_intro'          => "Ciao {name},\ngrazie per aver prenotato direttamente da noi! Ecco il riepilogo del soggiorno.",
				'email_balance_paid_subject'   => 'Saldo ricevuto · {property}',
				'email_balance_paid_intro'     => "Ciao {name},\nabbiamo ricevuto il saldo di {amount}. Non resta che partire!",
				'email_balance_failed_subject' => 'Pagamento del saldo non riuscito · {property}',
				'email_balance_failed_intro'   => "Ciao {name},\nnon siamo riusciti ad addebitare il saldo di {amount} sulla carta. Puoi pagarlo dal pulsante qui sotto: senza saldo la prenotazione potrebbe essere cancellata.",
				'email_cancel_subject'         => 'Prenotazione cancellata · {property}',
				'email_cancel_intro'           => "Ciao {name},\nla prenotazione per {dates} è stata cancellata.",
				'email_refund_line'            => 'Ti abbiamo rimborsato {amount}: arriverà sulla carta in 5-10 giorni lavorativi.',
				'email_manage_button'          => 'Vedi la tua prenotazione',
				'email_signature'              => "A presto,\n{property}",
			),
			'en' => array(
				'title'              => 'Book direct',
				'subtitle'           => 'The best price is here: no booking site fees.',
				'arrival'            => 'Check-in',
				'departure'          => 'Check-out',
				'select_dates'       => 'Choose your check-in date',
				'select_departure'   => 'Now choose your check-out date',
				'clear'              => 'Change dates',
				'prev_month'         => 'Previous month',
				'next_month'         => 'Next month',
				'legend_available'   => 'Available',
				'legend_unavailable' => 'Booked',
				'per_night'          => '/night',
				'from_price'         => 'from {amount} per night',
				'guests'             => 'Guests',
				'adults'             => 'Adults',
				'children'           => 'Children (2-{child})',
				'infants'            => 'Infants (0-2)',
				'pets'               => 'Pets',
				'nights_one'         => '{n} night',
				'nights_many'        => '{n} nights',
				'min_stay'           => 'minimum {n} nights',
				'extras_title'       => 'Extras',
				'per_stay'           => 'per stay',
				'per_night_unit'     => 'per night',
				'per_guest'          => 'per person',
				'per_guest_night'    => 'per person per night',
				'promo_label'        => 'Have a promo code?',
				'promo_apply'        => 'Apply',
				'summary_title'      => 'Summary',
				'line_accommodation' => 'Stay, {nights}',
				'line_los_discount'  => 'Long stay discount ({pct}%)',
				'line_promo'         => 'Code {code}',
				'line_cleaning'      => 'Cleaning fee',
				'line_guard'         => 'Direct booking discount',
				'line_extra_guests'  => 'Extra guests',
				'line_pets'          => 'Pets',
				'total'              => 'Total',
				'pay_now'            => 'Due now',
				'pay_later'          => 'Balance on {date}',
				'pay_later_note'     => 'The balance is charged automatically to the same card.',
				'security_note'      => 'Security deposit of {amount}: held on your card the day before arrival, not charged, and released after check-out.',
				'tax_note'           => 'City tax not included: it is paid separately before arrival.',
				'your_details'       => 'Your details',
				'first_name'         => 'First name',
				'last_name'          => 'Last name',
				'email'              => 'Email',
				'phone'              => 'Phone',
				'country'            => 'Country',
				'arrival_time'       => 'Expected arrival time',
				'notes'              => 'Requests or questions',
				'invoice'            => 'Invoice details (company, VAT or tax code, address)',
				'optional'           => 'optional',
				'accept_terms'       => 'I have read and accept the booking terms',
				'terms_link'         => 'Terms',
				'privacy_link'       => 'Privacy',
				'book_button'        => 'Book and pay {amount}',
				'secure_payment'     => 'Secure payment with Stripe. Your dates are held for {minutes} minutes.',
				'loading'            => 'One moment…',
				'redirecting'        => 'Taking you to secure payment…',
				'check_availability' => 'Check availability',
				'book_these_dates'   => 'Book these dates',
				'contact_us'         => 'Contact us',
				'payment_cancelled'  => 'Payment cancelled: the dates are free again, you can try again any time.',
				'choose_dates_first' => 'Choose your dates to see the price.',
				'go_to_payment'      => 'Go to payment',
				'continue'           => 'Continue',
				'err_unavailable'    => 'These dates are not available.',
				'err_min_stay'       => 'The minimum stay for this check-in date is {n} nights.',
				'err_max_stay'       => 'The maximum stay bookable online is {n} nights.',
				'err_arrival_day'    => 'Check-in is not possible on this day.',
				'err_departure_day'  => 'Check-out is not possible on this day.',
				'err_advance'        => 'This date can no longer be booked online: please contact us.',
				'err_too_far'        => 'Bookings for these dates are not open yet.',
				'err_guests'         => 'The maximum number of guests is {n}.',
				'err_no_children'    => 'The house is not suitable for children.',
				'err_no_infants'     => 'The house is not suitable for infants.',
				'err_no_pets'        => 'Pets are not allowed.',
				'err_no_price'       => 'Some nights have no price yet: contact us for a quote.',
				'err_promo'          => 'Invalid or expired promo code.',
				'err_promo_min'      => 'This code is valid for stays of at least {n} nights.',
				'err_fields'         => 'Please check the highlighted fields.',
				'err_terms'          => 'Please accept the terms to continue.',
				'err_rate'           => 'Too many attempts: please try again in a few minutes.',
				'err_generic'        => 'Something went wrong. Please try again shortly or contact us.',
				'err_payment_setup'  => 'Online payment is not active yet: please contact us to book.',
				'err_price_changed'  => 'The price has just been updated: please check the new total and try again.',
				'err_adults'         => 'At least one adult is required.',
				'manage_title'       => 'Your booking',
				'manage_ref'         => 'Booking reference',
				'manage_thanks'      => 'Thank you, {name}!',
				'manage_processing'  => 'We are recording your payment: this page refreshes by itself.',
				'manage_expired'     => 'The payment time ran out and the dates were released. You can book again.',
				'manage_not_found'   => 'Booking not found. Please check the link in your email.',
				'manage_paid'        => 'Paid',
				'manage_checkin'     => 'Check-in from {checkin} · check-out by {checkout}',
				'manage_contact'     => 'Any questions: {contact}',
				'manage_dates'       => 'Dates',
				'manage_guests'      => 'Guests',
				'status_confirmed'   => 'Confirmed',
				'status_pending'     => 'Awaiting payment',
				'status_cancelled'   => 'Cancelled',
				'balance_due'        => 'Balance of {amount} on {date}',
				'balance_failed'     => 'The balance payment did not go through. You can pay it below.',
				'balance_paid'       => 'Fully paid. See you soon!',
				'pay_balance_button' => 'Pay the balance of {amount}',
				'cancel_title'       => 'Cancellation',
				'cancel_policy'      => 'Free cancellation up to {days} days before arrival. After that, {pct}% of the amount paid is refunded.',
				'cancel_button'      => 'Cancel booking',
				'cancel_confirm'     => 'Do you really want to cancel? We will refund {amount}.',
				'cancel_done'        => 'Booking cancelled. The refund of {amount} will reach your card in 5-10 business days.',
				'email_confirm_subject'        => 'Booking confirmed · {property} · {dates}',
				'email_confirm_intro'          => "Hi {name},\nthank you for booking direct! Here is your stay summary.",
				'email_balance_paid_subject'   => 'Balance received · {property}',
				'email_balance_paid_intro'     => "Hi {name},\nwe have received the balance of {amount}. All set for your trip!",
				'email_balance_failed_subject' => 'Balance payment failed · {property}',
				'email_balance_failed_intro'   => "Hi {name},\nwe could not charge the balance of {amount} to your card. You can pay it with the button below: without it the booking may be cancelled.",
				'email_cancel_subject'         => 'Booking cancelled · {property}',
				'email_cancel_intro'           => "Hi {name},\nyour booking for {dates} has been cancelled.",
				'email_refund_line'            => 'We have refunded {amount}: it will reach your card in 5-10 business days.',
				'email_manage_button'          => 'View your booking',
				'email_signature'              => "See you soon,\n{property}",
			),
		);
	}

	/**
	 * Lingua effettiva: parametro esplicito, poi impostazione, poi lingua del sito.
	 * Con "browser" il widget riceve entrambe le lingue e sceglie in base al visitatore.
	 */
	public static function browser_mode( string $requested = '' ): bool {
		return ! isset( self::languages()[ strtolower( substr( $requested, 0, 2 ) ) ] ) && 'browser' === Settings::get( 'direct.default_lang', 'browser' );
	}

	public static function lang( ?string $requested = null ): string {
		$langs = self::languages();
		$req   = strtolower( substr( (string) $requested, 0, 2 ) );
		if ( isset( $langs[ $req ] ) ) {
			return $req;
		}
		$setting = (string) Settings::get( 'direct.default_lang', 'browser' );
		if ( isset( $langs[ $setting ] ) ) {
			return $setting;
		}
		if ( 'browser' === $setting && ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			// Solo per le risposte del server (API, pagina dell'ospite): il widget sceglie da sé nel browser.
			$accept = strtolower( substr( (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'], 0, 2 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			return isset( $langs[ $accept ] ) ? $accept : 'en';
		}
		$locale = strtolower( substr( function_exists( 'determine_locale' ) ? determine_locale() : get_locale(), 0, 2 ) );
		return isset( $langs[ $locale ] ) ? $locale : 'en';
	}

	/**
	 * @return array<string,string>
	 */
	public static function all( string $lang ): array {
		$defaults = self::defaults();
		$lang     = isset( $defaults[ $lang ] ) ? $lang : 'en';
		$custom   = (array) Settings::get( "direct.texts.{$lang}", array() );
		$out      = $defaults[ $lang ];
		foreach ( $custom as $k => $v ) {
			if ( isset( $out[ $k ] ) && is_string( $v ) && '' !== trim( $v ) ) {
				$out[ $k ] = $v;
			}
		}
		$age             = \CVM\Pricing\GuestExtra::free_age();
		$out['children'] = str_replace( '{child}', (string) ( $age > 2 ? $age - 1 : 11 ), $out['children'] );
		return $out;
	}

	/**
	 * @param array<string,string|int|float> $vars
	 */
	public static function get( string $key, string $lang, array $vars = array() ): string {
		$all = self::all( $lang );
		return self::format( $all[ $key ] ?? $key, $vars );
	}

	/**
	 * @param array<string,string|int|float> $vars
	 */
	public static function format( string $text, array $vars ): string {
		$map = array();
		foreach ( $vars as $k => $v ) {
			$map[ '{' . $k . '}' ] = (string) $v;
		}
		return strtr( $text, $map );
	}

	public static function nights( int $n, string $lang ): string {
		return self::get( 1 === $n ? 'nights_one' : 'nights_many', $lang, array( 'n' => $n ) );
	}

	/**
	 * Data breve nella lingua dell'ospite (12 ago 2027 / 12 Aug 2027).
	 */
	public static function date( string $ymd, string $lang, bool $weekday = false ): string {
		$ts = strtotime( $ymd . ' 12:00:00' );
		if ( ! $ts ) {
			return $ymd;
		}
		$months = 'it' === $lang
			? array( 'gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic' )
			: array( 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' );
		$days   = 'it' === $lang
			? array( 'dom', 'lun', 'mar', 'mer', 'gio', 'ven', 'sab' )
			: array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' );
		$out    = (int) gmdate( 'j', $ts ) . ' ' . $months[ (int) gmdate( 'n', $ts ) - 1 ] . ' ' . gmdate( 'Y', $ts );
		return $weekday ? $days[ (int) gmdate( 'w', $ts ) ] . ' ' . $out : $out;
	}

	public static function money( float $amount, string $lang, string $currency = '' ): string {
		$currency = '' !== $currency ? $currency : (string) Settings::get( 'property.currency', 'EUR' );
		$symbol   = array(
			'EUR' => '€',
			'GBP' => '£',
			'USD' => '$',
			'CHF' => 'CHF',
		)[ $currency ] ?? $currency;
		$decimals = abs( $amount - round( $amount ) ) < 0.005 ? 0 : 2;
		$num      = 'it' === $lang ? number_format( $amount, $decimals, ',', '.' ) : number_format( $amount, $decimals, '.', ',' );
		return 'it' === $lang ? $num . ' ' . $symbol : $symbol . $num;
	}
}
