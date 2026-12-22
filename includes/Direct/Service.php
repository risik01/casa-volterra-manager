<?php
namespace CVM\Direct;

use CVM\Channels\Beds24Adapter;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Payments;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Ciclo di vita di una prenotazione diretta.
 *
 * 1. create(): controlla date e prezzo, crea la prenotazione "in pagamento", blocca le
 *    date in Beds24 (così i portali non le vendono), apre il pagamento Stripe.
 * 2. reconcile_session(): quando Stripe conferma il pagamento (webhook o ritorno
 *    dell'ospite) la prenotazione diventa confermata e in Beds24 il blocco diventa
 *    la prenotazione vera, con i dati dell'ospite.
 * 3. expire_holds(): se il pagamento non arriva in tempo, le date si liberano.
 * 4. charge_due_balances(): il saldo si addebita da solo sulla carta salvata.
 * 5. authorize_security() / release_security(): cauzione bloccata e liberata.
 * 6. cancel(): cancellazione con rimborso.
 */
final class Service {

	private const LOCK_OPTION  = 'cvm_direct_lock';
	private const PUSH_QUEUE   = 'cvm_direct_push_queue';
	private const CANCEL_QUEUE = 'cvm_direct_cancel_queue';

	/* ---------- Utilità ---------- */

	public static function beds24(): ?Beds24Adapter {
		if ( ! Modules::enabled( 'beds24' ) ) {
			return null;
		}
		$a = Beds24Adapter::make();
		return $a->is_ready() ? $a : null;
	}

	private static function simulated(): bool {
		return Modules::enabled( 'beds24' ) && (bool) Settings::get( 'beds24.simulation', true );
	}

	/**
	 * Mutex semplice: una prenotazione alla volta, per non vendere due volte le stesse date.
	 */
	private static function lock(): bool {
		$deadline = microtime( true ) + 8;
		do {
			if ( add_option( self::LOCK_OPTION, time() + 30, '', false ) ) {
				return true;
			}
			$until = (int) get_option( self::LOCK_OPTION );
			if ( $until < time() ) {
				delete_option( self::LOCK_OPTION );
				continue;
			}
			usleep( 250000 );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	private static function unlock(): void {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function quote_of( array $booking ): array {
		$q = json_decode( (string) ( $booking['quote'] ?? '' ), true );
		return is_array( $q ) ? $q : array();
	}

	/**
	 * Testo dell'errore per l'ospite.
	 */
	private static function fail( string $code, string $lang, array $vars = array(), array $extra = array() ): DirectException {
		return new DirectException( Texts::get( 'err_' . $code, $lang, $vars ), $code, $extra['fields'] ?? array(), $extra['quote'] ?? null, $extra['errors'] ?? array(), $extra['status'] ?? 400 );
	}

	/* ---------- 1. Nuova prenotazione ---------- */

	/**
	 * @param array<string,mixed> $raw   Parametri del widget (date, ospiti, extra, codice, totale atteso).
	 * @param array<string,mixed> $guest Dati dell'ospite già letti dal modulo.
	 * @return array{booking_id:int,token:string,url:string}
	 */
	public static function create( array $raw, array $guest, string $lang, string $return_url = '' ): array {
		if ( ! Stripe::is_configured() ) {
			throw self::fail( 'payment_setup', $lang, array(), array( 'status' => 503 ) );
		}
		$fields = self::validate_guest( $guest, $lang );
		if ( $fields ) {
			throw self::fail( 'fields', $lang, array(), array( 'fields' => $fields ) );
		}
		$in = Quote::input( $raw );

		if ( ! self::lock() ) {
			throw self::fail( 'generic', $lang, array(), array( 'status' => 503 ) );
		}
		try {
			self::expire_holds( true );
			self::refresh_live( $in['arrival'], $in['departure'] );
			$quote = Quote::calculate( $in, $lang );
			if ( ! $quote['ok'] ) {
				throw new DirectException( $quote['errors'][0]['message'], $quote['errors'][0]['code'], array(), $quote, $quote['errors'], 409 );
			}
			$expected = isset( $raw['expected_total'] ) ? (float) $raw['expected_total'] : null;
			if ( null !== $expected && abs( $expected - $quote['total'] ) > 0.009 ) {
				throw self::fail( 'price_changed', $lang, array(), array( 'quote' => $quote, 'status' => 409 ) );
			}
			$booking = self::insert_pending( $quote, $guest, $lang );
		} finally {
			self::unlock();
		}

		// Fuori dal lucchetto: le date sono già prese dalla prenotazione "in pagamento".
		self::push_hold( $booking );
		try {
			$url = self::open_checkout( $booking, $quote, $lang, $return_url );
		} catch ( \Throwable $e ) {
			Log::error( 'direct', 'Pagamento Stripe non avviato: ' . $e->getMessage(), array( 'booking_id' => (int) $booking['id'] ) );
			self::release( (int) $booking['id'], 'stripe_error' );
			throw self::fail( 'generic', $lang, array(), array( 'status' => 502 ) );
		}
		return array(
			'booking_id' => (int) $booking['id'],
			'token'      => (string) $booking['public_token'],
			'url'        => $url,
		);
	}

	/**
	 * @param array<string,mixed> $g
	 * @return array<string,string> Campo → messaggio.
	 */
	public static function validate_guest( array $g, string $lang ): array {
		$err = array();
		$req = static fn( string $k ) => '' === trim( (string) ( $g[ $k ] ?? '' ) );
		foreach ( array( 'first_name', 'last_name' ) as $k ) {
			if ( $req( $k ) ) {
				$err[ $k ] = Texts::get( $k, $lang );
			}
		}
		if ( ! is_email( (string) ( $g['email'] ?? '' ) ) ) {
			$err['email'] = Texts::get( 'email', $lang );
		}
		foreach ( array( 'phone', 'country', 'arrival_time', 'notes', 'invoice' ) as $k ) {
			if ( 'required' === Settings::get( "direct.ask_{$k}", 'optional' ) && $req( $k ) ) {
				$err[ $k ] = Texts::get( $k, $lang );
			}
		}
		if ( ! empty( $g['phone'] ) && ! preg_match( '/^[0-9 +().\/-]{6,25}$/', (string) $g['phone'] ) ) {
			$err['phone'] = Texts::get( 'phone', $lang );
		}
		if ( empty( $g['terms'] ) ) {
			$err['terms'] = Texts::get( 'err_terms', $lang );
		}
		return $err;
	}

	/**
	 * Rilegge da Beds24 disponibilità e prezzi delle notti richieste, se Beds24 è collegato:
	 * il calendario locale può essere indietro di qualche minuto.
	 */
	private static function refresh_live( string $arrival, string $departure ): void {
		$a = self::beds24();
		if ( ! $a || ! Util::is_date( $arrival ) || ! Util::is_date( $departure ) || $departure <= $arrival ) {
			return;
		}
		try {
			$days = $a->fetch_rates( $arrival, Util::add_days( $departure, -1 ) );
			if ( $days ) {
				Rates::upsert_many( 1, $days, 'beds24', $a->is_simulated() );
			}
		} catch ( \Throwable $e ) {
			Log::warning( 'direct', 'Controllo in tempo reale su Beds24 non riuscito, uso il calendario locale: ' . $e->getMessage() );
		}
	}

	/**
	 * @param array<string,mixed> $quote
	 * @param array<string,mixed> $g
	 * @return array<string,mixed>
	 */
	private static function insert_pending( array $quote, array $g, string $lang ): array {
		$notes = trim( (string) ( $g['notes'] ?? '' ) );
		$res   = Bookings::upsert(
			array(
				'uid'          => 'direct:' . Util::uuid4(),
				'source'       => 'direct',
				'channel'      => 'direct',
				'status'       => 'pending',
				'arrival'      => $quote['arrival'],
				'departure'    => $quote['departure'],
				'adults'       => $quote['guests']['adults'],
				'children'     => $quote['guests']['children'],
				'first_name'   => sanitize_text_field( (string) $g['first_name'] ),
				'last_name'    => sanitize_text_field( (string) $g['last_name'] ),
				'email'        => sanitize_email( (string) $g['email'] ),
				'phone'        => sanitize_text_field( (string) ( $g['phone'] ?? '' ) ),
				'country'      => strtoupper( substr( sanitize_text_field( (string) ( $g['country'] ?? '' ) ), 0, 2 ) ),
				'lang'         => $lang,
				'arrival_time' => substr( sanitize_text_field( (string) ( $g['arrival_time'] ?? '' ) ), 0, 10 ),
				'total'        => $quote['total'],
				'commission'   => 0,
				'currency'     => $quote['currency'],
				'guest_notes'  => $notes,
				'is_simulated' => self::simulated(),
				'booked_at'    => Util::now_mysql(),
			)
		);
		$id    = (int) $res['id'];
		$quote['invoice']   = sanitize_textarea_field( (string) ( $g['invoice'] ?? '' ) );
		$quote['stripe']    = Stripe::mode();
		$minutes            = max( 30, (int) Settings::get( 'direct.hold_minutes', 30 ) );
		Bookings::update_fields(
			$id,
			array(
				'public_token'   => wp_generate_password( 40, false, false ),
				'quote'          => $quote,
				'hold_expires'   => Util::ts_to_mysql( time() + $minutes * 60 + 120 ),
				'payment_status' => 'pending',
				'channel_ref'    => self::reference( $id ),
			)
		);
		Log::info( 'direct', 'Nuova prenotazione dal sito in attesa di pagamento', array( 'booking_id' => $id, 'arrival' => $quote['arrival'], 'departure' => $quote['departure'], 'total' => $quote['total'] ) );
		return (array) Bookings::find( $id );
	}

	/**
	 * Codice prenotazione leggibile: CV-2027-0042.
	 */
	public static function reference( int $id ): string {
		return 'CV-' . wp_date( 'Y' ) . '-' . str_pad( (string) $id, 4, '0', STR_PAD_LEFT );
	}

	/**
	 * Blocca subito le date in Beds24, così i portali non le vendono durante il pagamento.
	 *
	 * @param array<string,mixed> $b
	 */
	private static function push_hold( array $b ): void {
		$a = self::beds24();
		if ( ! $a || ! Settings::get( 'beds24.push_blocks', true ) ) {
			return;
		}
		try {
			$ext = $a->create_block( (string) $b['arrival'], (string) $b['departure'], 'Prenotazione dal sito in pagamento · ' . $b['channel_ref'] );
			Bookings::update_fields( (int) $b['id'], array( 'external_id' => $ext ) );
		} catch ( \Throwable $e ) {
			Log::warning( 'direct', 'Date non bloccate in Beds24 durante il pagamento: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
		}
	}

	/**
	 * @param array<string,mixed> $b
	 * @param array<string,mixed> $quote
	 */
	private static function open_checkout( array $b, array $quote, string $lang, string $return_url ): string {
		$stripe   = Stripe::make();
		$schedule = $quote['schedule'];
		$kind     = 'deposit' === $schedule['mode'] ? 'deposit' : 'full';
		$pay_id   = Payments::create(
			array(
				'booking_id' => (int) $b['id'],
				'kind'       => $kind,
				'amount'     => $schedule['now'],
				'currency'   => $quote['currency'],
				'status'     => 'pending',
				'mode'       => Stripe::mode(),
			)
		);
		$minutes  = max( 30, (int) Settings::get( 'direct.hold_minutes', 30 ) );
		$property = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$dates    = Texts::date( (string) $b['arrival'], $lang ) . ' – ' . Texts::date( (string) $b['departure'], $lang );
		$label    = 'deposit' === $kind
			? ( 'it' === $lang ? 'Acconto' : 'Deposit' ) . ' · ' . Texts::nights( (int) $b['nights'], $lang )
			: Texts::nights( (int) $b['nights'], $lang );
		$save     = 'deposit' === $kind || Settings::get( 'direct.security_enabled', false );
		$token    = (string) $b['public_token'];
		$back     = Frontend::safe_return_url( $return_url );

		$params = array(
			'mode'                => 'payment',
			'locale'              => 'it' === $lang ? 'it' : 'en',
			'customer_email'      => (string) $b['email'],
			'customer_creation'   => 'always',
			'client_reference_id' => (string) $b['id'],
			'expires_at'          => time() + $minutes * 60,
			'success_url'         => Frontend::manage_url( $token ) . '&cvm_session={CHECKOUT_SESSION_ID}',
			'cancel_url'          => add_query_arg( 'cvm_back', $token, $back ),
			'line_items'          => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( (string) $quote['currency'] ),
						'unit_amount'  => Stripe::cents( (float) $schedule['now'] ),
						'product_data' => array(
							'name'        => $property . ' · ' . $dates,
							'description' => $label . ' · ' . $b['channel_ref'],
						),
					),
				),
			),
			'metadata'            => array(
				'cvm_booking' => (string) $b['id'],
				'cvm_payment' => (string) $pay_id,
				'cvm_ref'     => (string) $b['channel_ref'],
			),
			'payment_intent_data' => array(
				'description' => $property . ' ' . $b['channel_ref'] . ' · ' . $label,
				'metadata'    => array(
					'cvm_booking' => (string) $b['id'],
					'cvm_payment' => (string) $pay_id,
				),
			),
		);
		$suffix = Stripe::statement_suffix();
		if ( '' !== $suffix ) {
			$params['payment_intent_data']['statement_descriptor_suffix'] = $suffix;
		}
		if ( $save ) {
			$params['payment_intent_data']['setup_future_usage'] = 'off_session';
		}
		$params  = apply_filters( 'cvm_direct_checkout_params', $params, $b, $quote );
		$session = $stripe->create_checkout( $params, 'cvm-checkout-' . $pay_id );
		if ( empty( $session['id'] ) || empty( $session['url'] ) ) {
			throw new StripeException( 'Stripe non ha restituito la pagina di pagamento.' );
		}
		Payments::update( $pay_id, array( 'stripe_session' => (string) $session['id'] ) );
		return (string) $session['url'];
	}

	/* ---------- 2. Pagamento ricevuto ---------- */

	/**
	 * Allinea il pagamento allo stato della sessione Stripe. Idempotente.
	 *
	 * @param array<string,mixed>|null $session Oggetto sessione (dal webhook); se manca lo legge da Stripe.
	 * @return array<string,mixed>|null La prenotazione aggiornata.
	 */
	public static function reconcile_session( string $session_id, ?array $session = null ): ?array {
		$pay = Payments::find_by_session( $session_id );
		if ( ! $pay ) {
			do_action( 'cvm_stripe_session', $session_id, $session ); // Per esempio la tassa di soggiorno.
			return null;
		}
		if ( in_array( $pay['status'], array( 'paid', 'refunded' ), true ) ) {
			return Bookings::find( (int) $pay['booking_id'] );
		}
		if ( null === $session ) {
			$session = Stripe::make( (string) $pay['mode'] )->retrieve_checkout( $session_id );
		}
		$paid = 'paid' === ( $session['payment_status'] ?? '' ) || ( 'complete' === ( $session['status'] ?? '' ) && 'no_payment_required' === ( $session['payment_status'] ?? '' ) );
		if ( $paid ) {
			self::mark_paid( $pay, $session );
		} elseif ( 'expired' === ( $session['status'] ?? '' ) ) {
			if ( 'pending' === $pay['status'] ) {
				Payments::update( (int) $pay['id'], array( 'status' => 'expired' ) );
			}
			$b = Bookings::find( (int) $pay['booking_id'] );
			if ( $b && 'pending' === $b['status'] ) {
				self::release( (int) $b['id'], 'expired' );
			}
		}
		return Bookings::find( (int) $pay['booking_id'] );
	}

	/**
	 * @param array<string,mixed> $pay
	 * @param array<string,mixed> $session
	 */
	private static function mark_paid( array $pay, array $session ): void {
		$intent   = $session['payment_intent'] ?? '';
		$intent_o = is_array( $intent ) ? $intent : null;
		$intent   = is_array( $intent ) ? (string) ( $intent['id'] ?? '' ) : (string) $intent;
		if ( null === $intent_o && '' !== $intent ) {
			try {
				$intent_o = Stripe::make( (string) $pay['mode'] )->retrieve_intent( $intent );
			} catch ( \Throwable $e ) {
				$intent_o = null;
			}
		}
		$method   = is_array( $intent_o ) ? $intent_o['payment_method'] ?? '' : '';
		$method   = is_array( $method ) ? (string) ( $method['id'] ?? '' ) : (string) $method;
		$customer = $session['customer'] ?? ( is_array( $intent_o ) ? ( $intent_o['customer'] ?? '' ) : '' );
		$customer = is_array( $customer ) ? (string) ( $customer['id'] ?? '' ) : (string) $customer;
		$amount   = isset( $session['amount_total'] ) ? Stripe::from_cents( (int) $session['amount_total'] ) : (float) $pay['amount'];

		Payments::update(
			(int) $pay['id'],
			array(
				'status'          => 'paid',
				'amount'          => $amount,
				'stripe_intent'   => $intent,
				'stripe_customer' => $customer,
				'stripe_method'   => $method,
				'paid_at'         => Util::now_mysql(),
				'error'           => '',
			)
		);
		$pay = (array) Payments::find( (int) $pay['id'] );
		if ( 'balance' === $pay['kind'] ) {
			self::balance_paid( $pay );
		} else {
			self::confirm( (int) $pay['booking_id'], $pay );
		}
	}

	/**
	 * Prenotazione pagata: conferma, saldo programmato, Beds24, email.
	 *
	 * @param array<string,mixed> $pay Pagamento iniziale (acconto o totale).
	 */
	private static function confirm( int $booking_id, array $pay ): void {
		$b = Bookings::find( $booking_id );
		if ( ! $b || 'confirmed' === $b['status'] ) {
			return;
		}
		$quote = self::quote_of( $b );
		$lang  = (string) ( $quote['lang'] ?? $b['lang'] ?: 'it' );

		// Pagato dopo che le date erano state liberate: se sono ancora libere va bene, altrimenti rimborso.
		if ( 'cancelled' === $b['status'] ) {
			$check = Availability::check( (string) $b['arrival'], (string) $b['departure'], $booking_id, 0 );
			$taken = array_filter( $check['errors'], static fn( $e ) => 'unavailable' === $e['code'] );
			if ( $taken ) {
				self::refund_payment( $pay, (float) $pay['amount'], 'Date non più disponibili al momento del pagamento' );
				Log::error( 'direct', 'Pagamento arrivato dopo la scadenza e date già occupate: rimborsato.', array( 'booking_id' => $booking_id ) );
				Mailer::admin( 'Pagamento rimborsato: date non più libere', array( 'Prenotazione ' . $b['channel_ref'] . ' di ' . $b['first_name'] . ' ' . $b['last_name'] . ': il pagamento è arrivato dopo la scadenza e le date erano già state prese. Rimborsato in automatico ' . Util::money( (float) $pay['amount'] ) . '. Contatta l\'ospite.' ), $b );
				return;
			}
			Bookings::update_fields( $booking_id, array( 'external_id' => '' ) );
		}

		$schedule = (array) ( $quote['schedule'] ?? array() );
		$later    = (float) ( $schedule['later'] ?? 0 );
		$status   = $later > 0 ? 'deposit_paid' : 'paid';
		Bookings::update_fields(
			$booking_id,
			array(
				'status'         => 'confirmed',
				'hold_expires'   => null,
				'payment_status' => $status,
				'amount_paid'    => (float) $pay['amount'],
				'balance_due'    => $later > 0 ? (string) $schedule['later_date'] : null,
			)
		);
		if ( $later > 0 ) {
			Payments::create(
				array(
					'booking_id'      => $booking_id,
					'kind'            => 'balance',
					'amount'          => $later,
					'currency'        => (string) $b['currency'],
					'status'          => 'scheduled',
					'mode'            => (string) $pay['mode'],
					'stripe_customer' => (string) $pay['stripe_customer'],
					'stripe_method'   => (string) $pay['stripe_method'],
					'due_date'        => (string) $schedule['later_date'],
				)
			);
		}
		$b = (array) Bookings::find( $booking_id );
		self::push_confirmed( $b );
		Log::info( 'direct', 'Prenotazione dal sito confermata', array( 'booking_id' => $booking_id, 'paid' => (float) $pay['amount'] ) );
		Mailer::guest( 'confirm', $b );
		Mailer::admin(
			'Nuova prenotazione dal sito: ' . $b['first_name'] . ' ' . $b['last_name'],
			array(
				Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ) . ' (' . $b['nights'] . ' notti)',
				'Ospiti: ' . $b['adults'] . ' adulti' . ( (int) $b['children'] ? ', ' . $b['children'] . ' bambini' : '' ),
				'Totale ' . Util::money( (float) $b['total'] ) . ' · pagato ora ' . Util::money( (float) $pay['amount'] ) . ( $later > 0 ? ' · saldo ' . Util::money( $later ) . ' il ' . Util::format_date_it( (string) $schedule['later_date'] ) : '' ),
				'Email ' . $b['email'] . ( '' !== $b['phone'] ? ' · tel. ' . $b['phone'] : '' ),
			),
			$b
		);
		do_action( 'cvm_booking_created', $b );
	}

	/**
	 * In Beds24 il blocco diventa la prenotazione vera (o la crea se il blocco non c'era).
	 *
	 * @param array<string,mixed> $b
	 */
	public static function push_confirmed( array $b ): bool {
		$a = self::beds24();
		if ( ! $a ) {
			return false;
		}
		$quote   = self::quote_of( $b );
		$payload = array(
			'status'    => 'confirmed',
			'arrival'   => (string) $b['arrival'],
			'departure' => (string) $b['departure'],
			'numAdult'  => (int) $b['adults'],
			'numChild'  => (int) $b['children'],
			'firstName' => (string) $b['first_name'],
			'lastName'  => (string) $b['last_name'],
			'email'     => (string) $b['email'],
			'mobile'    => (string) $b['phone'],
			'country2'  => (string) $b['country'],
			'lang'      => (string) $b['lang'],
			'price'     => (float) $b['total'],
			'comments'  => (string) $b['guest_notes'],
			'notes'     => 'Prenotazione dal sito ' . $b['channel_ref'] . ' · pagamento Stripe' . ( ! empty( $quote['promo_code'] ) ? ' · codice ' . $quote['promo_code'] : '' ),
			'referer'   => 'Sito web',
		);
		if ( '' !== (string) $b['arrival_time'] ) {
			$payload['arrivalTime'] = (string) $b['arrival_time'];
		}
		try {
			if ( '' !== (string) $b['external_id'] ) {
				$a->api()->save_booking( array( 'id' => is_numeric( $b['external_id'] ) ? (int) $b['external_id'] : $b['external_id'] ) + $payload );
			} else {
				$room = $a->room_id();
				$res  = $a->api()->save_booking( array( 'roomId' => is_numeric( $room ) ? (int) $room : $room ) + $payload );
				$ext  = (string) ( $res['new']['id'] ?? $res['id'] ?? '' );
				if ( '' === $ext ) {
					throw new \RuntimeException( 'Beds24 non ha restituito l\'ID della prenotazione.' );
				}
				Bookings::update_fields( (int) $b['id'], array( 'external_id' => $ext ) );
			}
			self::dequeue( self::PUSH_QUEUE, (int) $b['id'] );
			return true;
		} catch ( \Throwable $e ) {
			self::enqueue( self::PUSH_QUEUE, (int) $b['id'] );
			Log::error( 'direct', 'Prenotazione dal sito non inviata a Beds24 (riprovo in automatico): ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return false;
		}
	}

	/* ---------- 3. Tempo scaduto ---------- */

	/**
	 * Libera le date delle prenotazioni non pagate in tempo. Prima chiede a Stripe:
	 * un pagamento arrivato all'ultimo secondo vince sulla scadenza.
	 */
	public static function expire_holds( bool $force = false ): int {
		if ( ! $force && get_transient( 'cvm_holds_checked' ) ) {
			return 0;
		}
		set_transient( 'cvm_holds_checked', 1, 45 );
		$n = 0;
		foreach ( Bookings::expired_holds( Util::now_mysql() ) as $b ) {
			$pay = Payments::latest( (int) $b['id'], 'deposit' ) ?? Payments::latest( (int) $b['id'], 'full' );
			if ( $pay && '' !== (string) $pay['stripe_session'] && Stripe::is_configured( (string) $pay['mode'] ) ) {
				try {
					$stripe  = Stripe::make( (string) $pay['mode'] );
					$session = $stripe->retrieve_checkout( (string) $pay['stripe_session'] );
					if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
						self::reconcile_session( (string) $pay['stripe_session'], $session );
						continue;
					}
					if ( 'open' === ( $session['status'] ?? '' ) ) {
						$stripe->expire_checkout( (string) $pay['stripe_session'] );
					}
				} catch ( \Throwable $e ) {
					// Se Stripe non risponde si riprova al prossimo giro, senza liberare le date.
					Log::warning( 'direct', 'Controllo del pagamento scaduto non riuscito: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
					continue;
				}
			}
			if ( $pay && 'pending' === $pay['status'] ) {
				Payments::update( (int) $pay['id'], array( 'status' => 'expired' ) );
			}
			self::release( (int) $b['id'], 'expired' );
			++$n;
		}
		return $n;
	}

	/**
	 * L'ospite è tornato indietro dalla pagina di pagamento: libera subito le date.
	 */
	public static function release_by_token( string $token ): bool {
		$b = Bookings::find_by_token( $token );
		if ( ! $b || 'pending' !== $b['status'] ) {
			return false;
		}
		$pay = Payments::latest( (int) $b['id'], 'deposit' ) ?? Payments::latest( (int) $b['id'], 'full' );
		if ( $pay && '' !== (string) $pay['stripe_session'] ) {
			try {
				$stripe  = Stripe::make( (string) $pay['mode'] );
				$session = $stripe->retrieve_checkout( (string) $pay['stripe_session'] );
				if ( 'paid' === ( $session['payment_status'] ?? '' ) ) {
					self::reconcile_session( (string) $pay['stripe_session'], $session );
					return false;
				}
				if ( 'open' === ( $session['status'] ?? '' ) ) {
					$stripe->expire_checkout( (string) $pay['stripe_session'] );
				}
			} catch ( \Throwable $e ) {
				return false;
			}
			Payments::update( (int) $pay['id'], array( 'status' => 'expired' ) );
		}
		self::release( (int) $b['id'], 'guest_back' );
		return true;
	}

	/**
	 * Cancella una prenotazione mai pagata e libera le date anche in Beds24.
	 */
	public static function release( int $booking_id, string $reason ): void {
		$b = Bookings::find( $booking_id );
		if ( ! $b || 'pending' !== $b['status'] ) {
			return;
		}
		Bookings::update_fields(
			$booking_id,
			array(
				'status'         => 'cancelled',
				'hold_expires'   => null,
				'payment_status' => 'expired',
			)
		);
		self::cancel_remote( $b );
		Log::info( 'direct', 'Date liberate: pagamento non completato', array( 'booking_id' => $booking_id, 'reason' => $reason ) );
	}

	/**
	 * @param array<string,mixed> $b
	 */
	private static function cancel_remote( array $b ): void {
		if ( '' === (string) $b['external_id'] ) {
			return;
		}
		$a = self::beds24();
		if ( ! $a ) {
			return;
		}
		try {
			$a->cancel_booking( (string) $b['external_id'] );
			self::dequeue( self::CANCEL_QUEUE, (int) $b['id'] );
		} catch ( \Throwable $e ) {
			self::enqueue( self::CANCEL_QUEUE, (int) $b['id'] );
			Log::error( 'direct', 'Date non liberate in Beds24 (riprovo in automatico): ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
		}
		self::refresh_rates( (string) $b['arrival'], (string) $b['departure'] );
	}

	/**
	 * Rilegge da Beds24 la disponibilità di date appena liberate.
	 */
	public static function refresh_rates( string $arrival, string $departure ): void {
		$a = self::beds24();
		if ( ! $a || ! Util::is_date( $arrival ) || ! Util::is_date( $departure ) || $departure <= $arrival ) {
			return;
		}
		try {
			$days = $a->fetch_rates( $arrival, Util::add_days( $departure, -1 ) );
			Rates::upsert_many( 1, $days, 'beds24', $a->is_simulated() );
		} catch ( \Throwable $e ) {
			// Ci pensa la sincronizzazione periodica.
			unset( $e );
		}
	}

	/* ---------- 4. Saldo ---------- */

	/**
	 * Addebita i saldi in scadenza sulla carta salvata. Massimo 3 tentativi, uno al giorno.
	 *
	 * @return array{paid:int,failed:int}
	 */
	public static function charge_due_balances(): array {
		$out   = array(
			'paid'   => 0,
			'failed' => 0,
		);
		$today = Util::today();
		foreach ( Payments::due_balances( $today ) as $p ) {
			if ( (int) $p['attempts'] >= 3 || ( '' !== (string) $p['last_attempt'] && substr( (string) $p['last_attempt'], 0, 10 ) === $today ) ) {
				continue;
			}
			$b = Bookings::find( (int) $p['booking_id'] );
			if ( ! $b || 'confirmed' !== $b['status'] ) {
				Payments::update( (int) $p['id'], array( 'status' => 'cancelled' ) );
				continue;
			}
			self::charge_balance( $p, $b ) ? ++$out['paid'] : ++$out['failed'];
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $p
	 * @param array<string,mixed> $b
	 */
	public static function charge_balance( array $p, array $b ): bool {
		$attempt = (int) $p['attempts'] + 1;
		Payments::update(
			(int) $p['id'],
			array(
				'attempts'     => $attempt,
				'last_attempt' => Util::now_mysql(),
				'status'       => 'processing',
			)
		);
		if ( '' === (string) $p['stripe_customer'] || '' === (string) $p['stripe_method'] ) {
			return self::balance_failed( $p, $b, 'Nessuna carta salvata per il saldo.', $attempt );
		}
		try {
			$intent = Stripe::make( (string) $p['mode'] )->create_intent(
				array(
					'amount'                      => Stripe::cents( (float) $p['amount'] ),
					'currency'                    => strtolower( (string) $p['currency'] ),
					'customer'                    => (string) $p['stripe_customer'],
					'payment_method'              => (string) $p['stripe_method'],
					'off_session'                 => true,
					'confirm'                     => true,
					'description'                 => Settings::get( 'property.name', 'Casa Volterra' ) . ' ' . $b['channel_ref'] . ' · saldo',
					'statement_descriptor_suffix' => Stripe::statement_suffix() ?: null,
					'metadata'                    => array(
						'cvm_booking' => (string) $b['id'],
						'cvm_payment' => (string) $p['id'],
					),
				),
				'cvm-balance-' . $p['id'] . '-' . $attempt
			);
		} catch ( StripeException $e ) {
			return self::balance_failed( $p, $b, $e->getMessage(), $attempt );
		} catch ( \Throwable $e ) {
			Payments::update( (int) $p['id'], array( 'status' => 'failed', 'error' => $e->getMessage() ) );
			Log::error( 'direct', 'Addebito del saldo non riuscito (rete): ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
			return false;
		}
		Payments::update( (int) $p['id'], array( 'stripe_intent' => (string) ( $intent['id'] ?? '' ) ) );
		if ( 'succeeded' === ( $intent['status'] ?? '' ) ) {
			self::balance_paid( (array) Payments::find( (int) $p['id'] ) );
			return true;
		}
		if ( 'processing' === ( $intent['status'] ?? '' ) ) {
			return true; // Lo chiude il webhook payment_intent.succeeded.
		}
		return self::balance_failed( $p, $b, 'Stato del pagamento: ' . ( $intent['status'] ?? '?' ), $attempt );
	}

	/**
	 * @param array<string,mixed> $p
	 * @param array<string,mixed> $b
	 */
	private static function balance_failed( array $p, array $b, string $error, int $attempt ): bool {
		Payments::update(
			(int) $p['id'],
			array(
				'status' => 'failed',
				'error'  => $error,
			)
		);
		Bookings::update_fields( (int) $b['id'], array( 'payment_status' => 'balance_failed' ) );
		Log::warning( 'direct', 'Saldo non addebitato: ' . $error, array( 'booking_id' => (int) $b['id'], 'attempt' => $attempt ) );
		if ( 1 === $attempt ) {
			Mailer::guest( 'balance_failed', (array) Bookings::find( (int) $b['id'] ), array( 'amount' => (float) $p['amount'] ) );
			Mailer::admin( 'Saldo non addebitato: ' . $b['first_name'] . ' ' . $b['last_name'], array( 'Prenotazione ' . $b['channel_ref'] . ', arrivo ' . Util::format_date_it( (string) $b['arrival'] ) . '.', 'Motivo: ' . $error, 'All\'ospite è arrivata un\'email con il link per pagare. Riprovo in automatico per altri 2 giorni.' ), $b );
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $p Pagamento del saldo, già segnato come pagato o da segnare.
	 */
	public static function balance_paid( array $p ): void {
		if ( 'paid' !== $p['status'] ) {
			Payments::update(
				(int) $p['id'],
				array(
					'status'  => 'paid',
					'paid_at' => Util::now_mysql(),
					'error'   => '',
				)
			);
		}
		$b = Bookings::find( (int) $p['booking_id'] );
		if ( ! $b ) {
			return;
		}
		Bookings::update_fields(
			(int) $b['id'],
			array(
				'payment_status' => 'paid',
				'amount_paid'    => Payments::net_paid( Payments::for_booking( (int) $b['id'] ) ),
			)
		);
		$b = (array) Bookings::find( (int) $b['id'] );
		Log::info( 'direct', 'Saldo incassato', array( 'booking_id' => (int) $b['id'], 'amount' => (float) $p['amount'] ) );
		Mailer::guest( 'balance_paid', $b, array( 'amount' => (float) $p['amount'] ) );
		Mailer::admin( 'Saldo incassato: ' . $b['first_name'] . ' ' . $b['last_name'], array( Util::money( (float) $p['amount'] ) . ' per la prenotazione ' . $b['channel_ref'] . '.' ), $b );
	}

	/**
	 * Pagina di pagamento Stripe per il saldo (quando l'addebito automatico non è riuscito
	 * o l'ospite vuole pagare prima).
	 */
	public static function balance_checkout( array $b, string $lang ): string {
		$p = Payments::latest( (int) $b['id'], 'balance' );
		if ( ! $p || ! in_array( $p['status'], array( 'scheduled', 'failed' ), true ) || 'confirmed' !== $b['status'] ) {
			throw self::fail( 'generic', $lang );
		}
		$property = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$params   = array(
			'mode'                => 'payment',
			'locale'              => 'it' === $lang ? 'it' : 'en',
			'client_reference_id' => (string) $b['id'],
			'success_url'         => Frontend::manage_url( (string) $b['public_token'] ) . '&cvm_session={CHECKOUT_SESSION_ID}',
			'cancel_url'          => Frontend::manage_url( (string) $b['public_token'] ),
			'line_items'          => array(
				array(
					'quantity'   => 1,
					'price_data' => array(
						'currency'     => strtolower( (string) $p['currency'] ),
						'unit_amount'  => Stripe::cents( (float) $p['amount'] ),
						'product_data' => array(
							'name' => $property . ' · ' . ( 'it' === $lang ? 'Saldo' : 'Balance' ) . ' · ' . $b['channel_ref'],
						),
					),
				),
			),
			'metadata'            => array(
				'cvm_booking' => (string) $b['id'],
				'cvm_payment' => (string) $p['id'],
			),
			'payment_intent_data' => array(
				'description' => $property . ' ' . $b['channel_ref'] . ' · saldo',
				'metadata'    => array(
					'cvm_booking' => (string) $b['id'],
					'cvm_payment' => (string) $p['id'],
				),
			),
		);
		if ( '' !== (string) $p['stripe_customer'] ) {
			$params['customer'] = (string) $p['stripe_customer'];
		} else {
			$params['customer_email'] = (string) $b['email'];
		}
		$session = Stripe::make( (string) $p['mode'] )->create_checkout( $params, 'cvm-balance-checkout-' . $p['id'] . '-' . time() );
		Payments::update( (int) $p['id'], array( 'stripe_session' => (string) $session['id'] ) );
		return (string) $session['url'];
	}

	/* ---------- 5. Cauzione ---------- */

	/**
	 * Il giorno prima dell'arrivo blocca la cauzione sulla carta (senza addebitarla).
	 *
	 * @return int Cauzioni bloccate.
	 */
	public static function authorize_security(): int {
		if ( ! Settings::get( 'direct.security_enabled', false ) ) {
			return 0;
		}
		$amount = (float) Settings::get( 'direct.security_amount', 0 );
		if ( $amount <= 0 ) {
			return 0;
		}
		$today = Util::today();
		$n     = 0;
		foreach ( Bookings::in_range( $today, Util::add_days( $today, 2 ) ) as $b ) {
			if ( 'direct' !== $b['source'] || 'confirmed' !== $b['status'] || $b['arrival'] < $today || $b['arrival'] > Util::add_days( $today, 1 ) ) {
				continue;
			}
			if ( Payments::latest( (int) $b['id'], 'security' ) ) {
				continue;
			}
			$first = Payments::latest( (int) $b['id'], 'deposit' ) ?? Payments::latest( (int) $b['id'], 'full' );
			if ( ! $first || '' === (string) $first['stripe_method'] ) {
				continue;
			}
			$id = Payments::create(
				array(
					'booking_id'      => (int) $b['id'],
					'kind'            => 'security',
					'amount'          => $amount,
					'currency'        => (string) $b['currency'],
					'status'          => 'processing',
					'mode'            => (string) $first['mode'],
					'stripe_customer' => (string) $first['stripe_customer'],
					'stripe_method'   => (string) $first['stripe_method'],
					'attempts'        => 1,
					'last_attempt'    => Util::now_mysql(),
				)
			);
			try {
				$intent = Stripe::make( (string) $first['mode'] )->create_intent(
					array(
						'amount'         => Stripe::cents( $amount ),
						'currency'       => strtolower( (string) $b['currency'] ),
						'customer'       => (string) $first['stripe_customer'],
						'payment_method' => (string) $first['stripe_method'],
						'capture_method' => 'manual',
						'off_session'    => true,
						'confirm'        => true,
						'description'    => Settings::get( 'property.name', 'Casa Volterra' ) . ' ' . $b['channel_ref'] . ' · cauzione',
						'metadata'       => array(
							'cvm_booking' => (string) $b['id'],
							'cvm_payment' => (string) $id,
						),
					),
					'cvm-security-' . $id
				);
				$ok = 'requires_capture' === ( $intent['status'] ?? '' );
				Payments::update(
					$id,
					array(
						'status'        => $ok ? 'authorized' : 'failed',
						'stripe_intent' => (string) ( $intent['id'] ?? '' ),
						'error'         => $ok ? '' : 'Stato: ' . ( $intent['status'] ?? '?' ),
					)
				);
				if ( $ok ) {
					++$n;
					Log::info( 'direct', 'Cauzione bloccata sulla carta', array( 'booking_id' => (int) $b['id'], 'amount' => $amount ) );
				}
			} catch ( \Throwable $e ) {
				Payments::update( $id, array( 'status' => 'failed', 'error' => $e->getMessage() ) );
				Log::warning( 'direct', 'Cauzione non bloccata: ' . $e->getMessage(), array( 'booking_id' => (int) $b['id'] ) );
				Mailer::admin( 'Cauzione non bloccata: ' . $b['first_name'] . ' ' . $b['last_name'], array( 'Prenotazione ' . $b['channel_ref'] . ', arrivo ' . Util::format_date_it( (string) $b['arrival'] ) . '.', 'Motivo: ' . $e->getMessage() ), $b );
			}
		}
		return $n;
	}

	/**
	 * Libera le cauzioni dopo la partenza (salvo quelle trattenute a mano).
	 */
	public static function release_security(): int {
		$days = max( 0, (int) Settings::get( 'direct.security_release_days', 2 ) );
		$n    = 0;
		foreach ( Payments::by_status( 'security', 'authorized' ) as $p ) {
			$b = Bookings::find( (int) $p['booking_id'] );
			if ( $b && 'cancelled' !== $b['status'] && Util::add_days( (string) $b['departure'], $days ) > Util::today() ) {
				continue;
			}
			if ( self::security_release( $p ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * @param array<string,mixed> $p
	 */
	public static function security_release( array $p ): bool {
		try {
			Stripe::make( (string) $p['mode'] )->cancel_intent( (string) $p['stripe_intent'] );
		} catch ( StripeException $e ) {
			// Già annullata o scaduta da Stripe: va bene lo stesso.
			if ( ! str_contains( strtolower( $e->getMessage() ), 'cancel' ) && 400 !== $e->http_status ) {
				Log::warning( 'direct', 'Cauzione non liberata: ' . $e->getMessage(), array( 'payment_id' => (int) $p['id'] ) );
				return false;
			}
		}
		Payments::update( (int) $p['id'], array( 'status' => 'released' ) );
		return true;
	}

	/**
	 * Trattiene in tutto o in parte la cauzione (danni).
	 *
	 * @param array<string,mixed> $p
	 */
	public static function security_capture( array $p, float $amount ): void {
		$amount = min( $amount, (float) $p['amount'] );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( 'Importo non valido.' );
		}
		Stripe::make( (string) $p['mode'] )->capture_intent( (string) $p['stripe_intent'], Stripe::cents( $amount ) );
		Payments::update(
			(int) $p['id'],
			array(
				'status'   => 'captured',
				'captured' => $amount,
				'paid_at'  => Util::now_mysql(),
			)
		);
		Bookings::update_fields( (int) $p['booking_id'], array( 'amount_paid' => Payments::net_paid( Payments::for_booking( (int) $p['booking_id'] ) ) ) );
		Log::info( 'direct', 'Cauzione trattenuta', array( 'payment_id' => (int) $p['id'], 'amount' => $amount ) );
	}

	/* ---------- 6. Cancellazione e rimborsi ---------- */

	/**
	 * Rimborso previsto dalle regole di cancellazione.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function policy_refund( array $b, ?string $today = null ): float {
		$paid  = Payments::net_paid( array_filter( Payments::for_booking( (int) $b['id'] ), static fn( $p ) => 'security' !== $p['kind'] ) );
		$today = $today ?? Util::today();
		$days  = Util::nights( $today, (string) $b['arrival'] );
		if ( $days >= (int) Settings::get( 'direct.free_cancel_days', 30 ) ) {
			return $paid;
		}
		return round( $paid * max( 0, min( 100, (float) Settings::get( 'direct.late_refund_pct', 0 ) ) ) / 100, 2 );
	}

	/**
	 * Cancella una prenotazione confermata, rimborsa l'importo indicato, ferma saldo e cauzione.
	 *
	 * @return float Importo rimborsato.
	 */
	public static function cancel( int $booking_id, float $refund, string $by, bool $notify = true ): float {
		$b = Bookings::find( $booking_id );
		if ( ! $b || 'cancelled' === $b['status'] ) {
			throw new \RuntimeException( 'Prenotazione non trovata o già cancellata.' );
		}
		if ( 'pending' === $b['status'] ) {
			self::release( $booking_id, 'cancelled_by_' . $by );
			return 0.0;
		}
		$payments = Payments::for_booking( $booking_id );
		$refunded = 0.0;
		$left     = round( max( 0, $refund ), 2 );
		// Dal pagamento più recente al più vecchio.
		foreach ( array_reverse( $payments ) as $p ) {
			if ( $left <= 0 ) {
				break;
			}
			if ( 'security' === $p['kind'] || ! in_array( $p['status'], array( 'paid', 'refunded' ), true ) ) {
				continue;
			}
			$available = round( (float) $p['amount'] - (float) $p['refunded'], 2 );
			$amount    = min( $available, $left );
			if ( $amount <= 0 ) {
				continue;
			}
			self::refund_payment( $p, $amount, 'Cancellazione' );
			$refunded += $amount;
			$left      = round( $left - $amount, 2 );
		}
		foreach ( $payments as $p ) {
			if ( 'balance' === $p['kind'] && in_array( $p['status'], array( 'scheduled', 'failed', 'pending' ), true ) ) {
				Payments::update( (int) $p['id'], array( 'status' => 'cancelled' ) );
			}
			if ( 'security' === $p['kind'] && 'authorized' === $p['status'] ) {
				self::security_release( $p );
			}
		}
		Bookings::update_fields(
			$booking_id,
			array(
				'status'         => 'cancelled',
				'payment_status' => $refunded > 0 ? 'refunded' : 'cancelled',
				'amount_paid'    => Payments::net_paid( Payments::for_booking( $booking_id ) ),
			)
		);
		self::cancel_remote( $b );
		$after = (array) Bookings::find( $booking_id );
		Log::info( 'direct', 'Prenotazione dal sito cancellata', array( 'booking_id' => $booking_id, 'by' => $by, 'refunded' => $refunded ) );
		if ( $notify ) {
			Mailer::guest( 'cancel', $after, array( 'refund' => $refunded ) );
		}
		Mailer::admin( 'Prenotazione cancellata: ' . $b['first_name'] . ' ' . $b['last_name'], array( 'Prenotazione ' . $b['channel_ref'] . ' (' . Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ) . ') cancellata ' . ( 'guest' === $by ? 'dall\'ospite' : 'da te' ) . '.', 'Rimborsato: ' . Util::money( $refunded ) . '.' ), $b );
		do_action( 'cvm_booking_cancelled', $after, $b );
		return $refunded;
	}

	/**
	 * @param array<string,mixed> $p
	 */
	public static function refund_payment( array $p, float $amount, string $why ): void {
		$amount = round( min( $amount, (float) $p['amount'] - (float) $p['refunded'] ), 2 );
		if ( $amount <= 0 || '' === (string) $p['stripe_intent'] ) {
			return;
		}
		$total = round( (float) $p['refunded'] + $amount, 2 );
		Stripe::make( (string) $p['mode'] )->refund( (string) $p['stripe_intent'], Stripe::cents( $amount ), 'cvm-refund-' . $p['id'] . '-' . Stripe::cents( $total ) );
		Payments::update(
			(int) $p['id'],
			array(
				'refunded' => $total,
				'status'   => 'refunded',
			)
		);
		Bookings::update_fields( (int) $p['booking_id'], array( 'amount_paid' => Payments::net_paid( Payments::for_booking( (int) $p['booking_id'] ) ) ) );
		Log::info( 'direct', 'Rimborso: ' . $why, array( 'payment_id' => (int) $p['id'], 'amount' => $amount ) );
	}

	/* ---------- Code di riprova verso Beds24 ---------- */

	private static function enqueue( string $queue, int $id ): void {
		$q        = (array) get_option( $queue, array() );
		$q[ $id ] = time();
		update_option( $queue, $q, false );
	}

	private static function dequeue( string $queue, int $id ): void {
		$q = (array) get_option( $queue, array() );
		if ( isset( $q[ $id ] ) ) {
			unset( $q[ $id ] );
			update_option( $queue, $q, false );
		}
	}

	public static function retry_queues(): void {
		foreach ( array_keys( (array) get_option( self::PUSH_QUEUE, array() ) ) as $id ) {
			$b = Bookings::find( (int) $id );
			if ( ! $b || 'confirmed' !== $b['status'] ) {
				self::dequeue( self::PUSH_QUEUE, (int) $id );
				continue;
			}
			self::push_confirmed( $b );
		}
		foreach ( array_keys( (array) get_option( self::CANCEL_QUEUE, array() ) ) as $id ) {
			$b = Bookings::find( (int) $id );
			if ( ! $b || 'cancelled' !== $b['status'] ) {
				self::dequeue( self::CANCEL_QUEUE, (int) $id );
				continue;
			}
			self::cancel_remote( $b );
		}
	}

	/**
	 * @return array{push:int,cancel:int}
	 */
	public static function queue_sizes(): array {
		return array(
			'push'   => count( (array) get_option( self::PUSH_QUEUE, array() ) ),
			'cancel' => count( (array) get_option( self::CANCEL_QUEUE, array() ) ),
		);
	}
}
