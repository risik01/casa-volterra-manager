<?php
/**
 * Test della prenotazione diretta, della verifica Beds24 e dei moduli, con uno Stripe finto.
 *
 * Uso: php tests/direct.php /percorso/di/wp-load.php
 * Da lanciare dopo tests/integration.php (che attiva il plugin su un sito di prova).
 * ATTENZIONE: scrive nel database del sito indicato. Usarlo solo su un sito di prova.
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	fwrite( STDERR, "Uso: php tests/direct.php /percorso/wp-load.php\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . wp_rand_fallback();
function wp_rand_fallback(): int {
	return random_int( 2, 250 );
}
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Simulator;
use CVM\Direct\Availability;
use CVM\Direct\Frontend;
use CVM\Direct\Mailer;
use CVM\Direct\Quote;
use CVM\Direct\Service;
use CVM\Direct\Stripe;
use CVM\Direct\Texts;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Payments;
use CVM\Repo\Rates;
use CVM\Secrets;
use CVM\Settings;
use CVM\Sync;
use CVM\Util;

$GLOBALS['cvm_passed'] = 0;
$GLOBALS['cvm_failed'] = 0;

function check( bool $cond, string $name, $detail = null ): void {
	if ( $cond ) {
		++$GLOBALS['cvm_passed'];
		echo "ok - {$name}\n";
	} else {
		++$GLOBALS['cvm_failed'];
		echo "NOT OK - {$name}" . ( null !== $detail ? ' :: ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail ) ) : '' ) . "\n";
	}
}

function rest( string $method, string $route, array $params = array(), array $headers = array(), ?string $raw = null ): WP_REST_Response {
	$req = new WP_REST_Request( $method, $route );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	if ( 'GET' === $method ) {
		$req->set_query_params( $params );
	} else {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( $raw ?? wp_json_encode( $params ) );
	}
	return rest_do_request( $req );
}

/* ---------- Stripe finto ---------- */

final class FakeStripe {
	public static array $sessions = array();
	public static array $intents  = array();
	public static array $refunds  = array();
	public static array $calls    = array();
	private static int $n         = 0;

	public static function id( string $prefix ): string {
		return $prefix . '_test_' . ( ++self::$n ) . bin2hex( random_bytes( 3 ) );
	}

	private static function ok( array $data ): array {
		return array( 'status' => 200, 'body' => wp_json_encode( $data ) );
	}

	private static function err( int $status, string $message, string $code = '', array $extra = array() ): array {
		return array( 'status' => $status, 'body' => wp_json_encode( array( 'error' => array( 'message' => $message, 'code' => $code, 'type' => 'card_error' ) + $extra ) ) );
	}

	public static function transport( string $method, string $url, array $headers, ?string $body ): array {
		$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path   = substr( $path, strlen( '/v1' ) );
		$params = array();
		if ( null !== $body ) {
			parse_str( $body, $params );
		}
		self::$calls[] = array( $method, $path, $params, $headers['Idempotency-Key'] ?? '' );
		if ( ! str_starts_with( (string) ( $headers['Authorization'] ?? '' ), 'Bearer sk_test_' ) ) {
			return array( 'status' => 401, 'body' => wp_json_encode( array( 'error' => array( 'message' => 'Invalid API Key provided' ) ) ) );
		}
		if ( 'POST' === $method && '/checkout/sessions' === $path ) {
			$id                    = self::id( 'cs' );
			$amount                = (int) $params['line_items'][0]['price_data']['unit_amount'];
			self::$sessions[ $id ] = array(
				'id'             => $id,
				'object'         => 'checkout.session',
				'url'            => 'https://checkout.stripe.test/c/pay/' . $id,
				'status'         => 'open',
				'payment_status' => 'unpaid',
				'amount_total'   => $amount,
				'customer'       => $params['customer'] ?? null,
				'payment_intent' => null,
				'metadata'       => $params['metadata'] ?? array(),
				'params'         => $params,
			);
			return self::ok( self::$sessions[ $id ] );
		}
		if ( preg_match( '#^/checkout/sessions/([^/]+)(/expire)?$#', $path, $m ) ) {
			$s = self::$sessions[ $m[1] ] ?? null;
			if ( ! $s ) {
				return self::err( 404, 'No such checkout session' );
			}
			if ( ! empty( $m[2] ) ) {
				if ( 'open' !== $s['status'] ) {
					return self::err( 400, 'Session is not open' );
				}
				self::$sessions[ $m[1] ]['status'] = 'expired';
				return self::ok( self::$sessions[ $m[1] ] );
			}
			if ( $s['payment_intent'] && isset( self::$intents[ $s['payment_intent'] ] ) ) {
				$s['payment_intent'] = self::$intents[ $s['payment_intent'] ];
			}
			return self::ok( $s );
		}
		if ( 'POST' === $method && '/payment_intents' === $path ) {
			$id     = self::id( 'pi' );
			$manual = 'manual' === ( $params['capture_method'] ?? '' );
			if ( 'pm_card_declined' === ( $params['payment_method'] ?? '' ) ) {
				self::$intents[ $id ] = array( 'id' => $id, 'status' => 'requires_payment_method', 'amount' => (int) $params['amount'] );
				return self::err( 402, 'Your card was declined.', 'card_declined', array( 'decline_code' => 'insufficient_funds', 'payment_intent' => self::$intents[ $id ] ) );
			}
			self::$intents[ $id ] = array(
				'id'             => $id,
				'object'         => 'payment_intent',
				'status'         => $manual ? 'requires_capture' : 'succeeded',
				'amount'         => (int) $params['amount'],
				'customer'       => $params['customer'] ?? null,
				'payment_method' => $params['payment_method'] ?? null,
				'capture_method' => $manual ? 'manual' : 'automatic',
			);
			return self::ok( self::$intents[ $id ] );
		}
		if ( preg_match( '#^/payment_intents/([^/]+)(/capture|/cancel)?$#', $path, $m ) ) {
			$pi = self::$intents[ $m[1] ] ?? null;
			if ( ! $pi ) {
				return self::err( 404, 'No such payment_intent' );
			}
			if ( '/capture' === ( $m[2] ?? '' ) ) {
				self::$intents[ $m[1] ]['status']          = 'succeeded';
				self::$intents[ $m[1] ]['amount_received'] = (int) ( $params['amount_to_capture'] ?? $pi['amount'] );
			} elseif ( '/cancel' === ( $m[2] ?? '' ) ) {
				self::$intents[ $m[1] ]['status'] = 'canceled';
			}
			return self::ok( self::$intents[ $m[1] ] );
		}
		if ( 'POST' === $method && '/refunds' === $path ) {
			$id                   = self::id( 're' );
			self::$refunds[ $id ] = array( 'id' => $id, 'payment_intent' => $params['payment_intent'], 'amount' => (int) $params['amount'], 'status' => 'succeeded' );
			return self::ok( self::$refunds[ $id ] );
		}
		if ( '/account' === $path ) {
			return self::ok( array( 'id' => 'acct_test', 'country' => 'it', 'charges_enabled' => true, 'settings' => array( 'dashboard' => array( 'display_name' => 'Casa Volterra' ) ) ) );
		}
		return self::err( 404, 'Unknown endpoint ' . $method . ' ' . $path );
	}

	/** L'ospite paga sulla pagina di Stripe. */
	public static function pay( string $session_id, string $method = 'pm_card_visa' ): array {
		$s  = &self::$sessions[ $session_id ];
		$pi = self::id( 'pi' );
		self::$intents[ $pi ] = array( 'id' => $pi, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $s['amount_total'], 'customer' => 'cus_test_1', 'payment_method' => $method );
		$s['status']          = 'complete';
		$s['payment_status']  = 'paid';
		$s['payment_intent']  = $pi;
		$s['customer']        = $s['customer'] ?? 'cus_test_1';
		return $s;
	}

	public static function count( string $method, string $prefix ): int {
		return count( array_filter( self::$calls, static fn( $c ) => $c[0] === $method && str_starts_with( $c[1], $prefix ) ) );
	}
}
add_filter( 'cvm_stripe_transport', static fn() => array( FakeStripe::class, 'transport' ) );

// Email catturate invece che spedite.
$GLOBALS['cvm_mails'] = array();
add_filter(
	'pre_wp_mail',
	static function ( $null, $atts ) {
		$GLOBALS['cvm_mails'][] = $atts;
		return true;
	},
	10,
	2
);
function mails_to( string $to, string $contains = '' ): int {
	return count( array_filter( $GLOBALS['cvm_mails'], static fn( $m ) => ( is_array( $m['to'] ) ? in_array( $to, $m['to'], true ) : str_contains( (string) $m['to'], $to ) ) && ( '' === $contains || str_contains( (string) $m['subject'], $contains ) ) ) );
}

function webhook_event( string $type, array $object ): WP_REST_Response {
	$payload = wp_json_encode( array( 'id' => 'evt_' . wp_generate_password( 8, false ), 'type' => $type, 'livemode' => false, 'data' => array( 'object' => $object ) ) );
	$t       = time();
	$sig     = 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $payload, 'whsec_testsecret' );
	return rest( 'POST', '/cvm/v1/stripe/webhook', array(), array( 'Stripe-Signature' => $sig ), $payload );
}

/* ---------- Preparazione ---------- */
global $wpdb;
wp_set_current_user( 0 );
$wpdb->query( 'DELETE FROM ' . Bookings::table() . " WHERE source = 'direct'" );
$wpdb->query( 'DELETE FROM ' . Payments::table() );
delete_option( 'cvm_direct_push_queue' );
delete_option( 'cvm_direct_cancel_queue' );
delete_option( 'cvm_direct_lock' );
Beds24Simulator::reset();
Settings::update(
	array(
		'beds24'   => array(
			'simulation'  => true,
			'push_blocks' => true,
		),
		'modules'  => array(
			'beds24' => true,
			'direct' => true,
		),
		'property' => array(
			'max_guests' => 4,
			'email'      => 'ciao@casavolterra.test',
		),
		'direct'   => array(
			'discount_pct'        => 5,
			'weekly_discount_pct' => 10,
			'cleaning_fee'        => 50,
			'extra_guest_from'    => 0,
			'min_nights_default'  => 2,
			'max_nights'          => 30,
			'min_advance_days'    => 1,
			'arrival_days'        => array( '0', '1', '2', '3', '4', '5', '6' ),
			'departure_days'      => array( '0', '1', '2', '3', '4', '5', '6' ),
			'allow_pets'          => false,
			'payment_mode'        => 'deposit',
			'deposit_pct'         => 30,
			'balance_days'        => 14,
			'hold_minutes'        => 30,
			'security_enabled'    => false,
			'stripe_mode'         => 'test',
			'guest_can_cancel'    => true,
			'free_cancel_days'    => 30,
			'late_refund_pct'     => 50,
			'email_admin'         => 'admin@casavolterra.test',
			'extras'              => array(
				array( 'id' => 'colazione', 'name' => 'Colazione', 'name_en' => 'Breakfast', 'price' => 10, 'unit' => 'guest_night', 'max' => 1, 'active' => true ),
				array( 'id' => 'bici', 'name' => 'Bicicletta', 'name_en' => 'Bike', 'price' => 15, 'unit' => 'night', 'max' => 2, 'active' => true ),
				array( 'id' => 'spento', 'name' => 'Spento', 'name_en' => '', 'price' => 99, 'unit' => 'stay', 'max' => 1, 'active' => false ),
			),
			'promos'              => array(
				array( 'code' => 'AMICI10', 'type' => 'percent', 'value' => 10, 'min_nights' => 3, 'valid_until' => '', 'max_uses' => 0, 'active' => true ),
				array( 'code' => 'SCADUTO', 'type' => 'amount', 'value' => 50, 'min_nights' => 0, 'valid_until' => '2020-01-01', 'max_uses' => 0, 'active' => true ),
			),
		),
	)
);
Secrets::set( 'stripe_test_secret', 'sk_test_fake123' );
Secrets::set( 'stripe_test_webhook', 'whsec_testsecret' );
Sync::reset_initialized( 'beds24' );
Sync::run( 'test', true );

check( Modules::enabled( 'direct' ) && Modules::enabled( 'beds24' ), 'moduli attivi' );
check( Modules::enabled( 'compliance' ) && Modules::enabled( 'pricing' ), 'adempimenti e prezzi attivi' );
check( Stripe::is_configured() && 'test' === Stripe::mode(), 'Stripe finto configurato' );

/* ---------- Testi ---------- */
check( count( Texts::defaults()['it'] ) === count( Texts::defaults()['en'] ) && ! array_diff_key( Texts::defaults()['it'], Texts::defaults()['en'] ), 'testi: stesse chiavi in italiano e inglese' );
check( 'it' === Texts::lang( 'it' ) && 'en' === Texts::lang( 'en' ) && 'en' === Texts::lang( 'en-GB' ), 'lingua scelta dal parametro' );
check( '3 notti' === Texts::nights( 3, 'it' ) && '1 night' === Texts::nights( 1, 'en' ), 'notti al singolare e plurale' );
check( '1.250 €' === Texts::money( 1250, 'it', 'EUR' ) && '€1,250.50' === Texts::money( 1250.5, 'en', 'EUR' ), 'importi formattati per lingua', array( Texts::money( 1250, 'it', 'EUR' ), Texts::money( 1250.5, 'en', 'EUR' ) ) );
$errs = Settings::save_paths( array( 'direct.texts' ), array( 'direct' => array( 'texts' => array( 'it' => array( 'title' => 'Prenota da noi', 'subtitle' => Texts::defaults()['it']['subtitle'], 'sconosciuto' => 'x' ) ) ) ) );
check( 'Prenota da noi' === Texts::get( 'title', 'it' ) && array( 'title' ) === array_keys( (array) Settings::get( 'direct.texts.it' ) ), 'testo personalizzato salvato, uguali e sconosciuti scartati', Settings::get( 'direct.texts' ) );

/* ---------- Impostazioni del modulo ---------- */
$errs = Settings::save_paths(
	array( 'direct.embed_domains', 'direct.custom_css', 'direct.promos' ),
	array(
		'direct' => array(
			'embed_domains' => "https://www.esempio.it/pagina\n*.altro.com, javascript:x\nesempio.it",
			'custom_css'    => '.cvm-bw{color:red}</style><script>alert(1)</script>',
			'promos'        => array(
				array( 'code' => 'amici 10!', 'type' => 'percent', 'value' => '150', 'active' => '1' ),
				array( 'code' => 'AMICI10', 'type' => 'amount', 'value' => '5', 'active' => '1' ),
				array( 'code' => 'SCADUTO', 'type' => 'amount', 'value' => '50', 'valid_until' => '2020-01-01', 'active' => '1' ),
			),
		),
	)
);
check( "www.esempio.it\n*.altro.com\nesempio.it" === Settings::get( 'direct.embed_domains' ), 'domini per l\'iframe ripuliti', Settings::get( 'direct.embed_domains' ) );
check( ! str_contains( (string) Settings::get( 'direct.custom_css' ), '<' ), 'CSS personalizzato senza tag' );
$promos = Settings::get( 'direct.promos' );
check( 2 === count( $promos ) && 'AMICI10' === $promos[0]['code'] && 90.0 === $promos[0]['value'], 'codici sconto ripuliti (maiuscolo, doppioni, massimo 90%)', $promos );
Settings::update( array( 'direct' => array( 'promos' => array( array( 'code' => 'AMICI10', 'type' => 'percent', 'value' => 10, 'min_nights' => 3, 'valid_until' => '', 'max_uses' => 0, 'active' => true ), array( 'code' => 'SCADUTO', 'type' => 'amount', 'value' => 50, 'min_nights' => 0, 'valid_until' => '2020-01-01', 'max_uses' => 0, 'active' => true ) ) ) ) );
check( Frontend::host_allowed( 'www.esempio.it' ) && Frontend::host_allowed( 'shop.altro.com' ) && ! Frontend::host_allowed( 'malevolo.it' ), 'domini ammessi per l\'iframe' );
check( str_starts_with( Frontend::safe_return_url( 'https://malevolo.it/x' ), home_url() ) && 'https://www.esempio.it/prenota' === Frontend::safe_return_url( 'https://www.esempio.it/prenota?cvm_back=abc' ), 'indirizzo di ritorno solo verso siti ammessi' );

/* ---------- Disponibilità ---------- */
$today = Util::today();
$r     = rest( 'GET', '/cvm/v1/direct/availability', array( 'from' => $today, 'to' => Util::add_days( $today, 120 ) ) );
$days  = $r->get_data()['days'] ?? array();
check( 200 === $r->get_status() && 121 === count( $days ), 'disponibilità: un giorno per data', count( $days ) );
check( false === $days[ $today ]['a'], 'anticipo minimo: oggi non si arriva' );
$busy = Availability::occupied( $today, Util::add_days( $today, 120 ) );
$bad  = array_filter( array_keys( $busy ), static fn( $d ) => isset( $days[ $d ] ) && $days[ $d ]['n'] );
check( $busy && ! $bad, 'notti occupate dai portali non prenotabili', array_slice( $bad, 0, 3 ) );
$base = Rates::range( 1, $today, Util::add_days( $today, 2 ) );
$d1   = Util::add_days( $today, 1 );
check( isset( $base[ $d1 ]['price'] ) && abs( $days[ $d1 ]['p'] - round( $base[ $d1 ]['price'] * 0.95, 2 ) ) < 0.01, 'prezzo diretto = base Beds24 meno 5%', array( $base[ $d1 ] ?? null, $days[ $d1 ] ) );
check( 400 === rest( 'GET', '/cvm/v1/direct/availability', array( 'from' => $today, 'to' => Util::add_days( $today, 900 ) ) )->get_status(), 'intervallo troppo lungo rifiutato' );

// Una finestra libera di 7 notti tra 45 e 200 giorni.
function free_window( int $nights, int $from_offset, array $days_cache = array() ): ?string {
	$today = Util::today();
	for ( $o = $from_offset; $o < 330; $o++ ) {
		$a  = Util::add_days( $today, $o );
		$ck = Availability::check( $a, Util::add_days( $a, $nights ) );
		if ( ! $ck['errors'] ) {
			return $a;
		}
	}
	return null;
}
$arr = free_window( 7, 45 );
check( null !== $arr, 'trovata una settimana libera', $arr );
$dep = Util::add_days( $arr, 7 );

/* ---------- Preventivo ---------- */
$stay = array(
	'arrival'   => $arr,
	'departure' => $dep,
	'adults'    => 2,
	'children'  => 1,
	'extras'    => array( 'colazione' => 1, 'bici' => 2, 'spento' => 1 ),
	'promo'     => 'amici10',
);
$r = rest( 'POST', '/cvm/v1/direct/quote', $stay + array( 'lang' => 'it' ) );
$q = $r->get_data()['quote'] ?? array();
$nightly = 0.0;
foreach ( Rates::range( 1, $arr, $dep ) as $v ) {
	$nightly += round( $v['price'] * 0.95, 2 );
}
$los      = round( $nightly * 0.10, 2 );
$promo    = round( ( $nightly - $los ) * 0.10, 2 );
$expected = round( $nightly - $los - $promo + 50 + 10 * 3 * 7 + 15 * 2 * 7, 2 );
check( 200 === $r->get_status() && $q['ok'], 'preventivo valido', $q['errors'] ?? $r->get_data() );
check( abs( $q['total'] - $expected ) < 0.011, 'totale: notti, sconto settimana, codice, pulizie, extra', array( $q['total'], $expected, $q['lines'] ) );
check( ! in_array( 'extra:spento', array_column( $q['lines'], 'key' ), true ), 'extra spento ignorato' );
check( 'AMICI10' === $q['promo_code'], 'codice sconto in minuscolo accettato' );
check( 'deposit' === $q['schedule']['mode'] && abs( $q['schedule']['now'] - round( $expected * 0.3, 2 ) ) < 0.011 && Util::add_days( $arr, -14 ) === $q['schedule']['later_date'], 'acconto 30% e saldo 14 giorni prima', $q['schedule'] );
check( abs( $q['schedule']['now'] + $q['schedule']['later'] - $q['total'] ) < 0.001, 'acconto + saldo = totale' );
check( ! isset( $q['nightly'] ), 'il widget non riceve il dettaglio interno per notte' );

$r = rest( 'POST', '/cvm/v1/direct/quote', array( 'arrival' => $arr, 'departure' => Util::add_days( $arr, 7 ), 'adults' => 2, 'promo' => 'SCADUTO', 'lang' => 'en' ) );
$codes = array_column( $r->get_data()['quote']['errors'], 'code' );
check( array( 'promo' ) === $codes && str_contains( $r->get_data()['quote']['errors'][0]['message'], 'promo code' ), 'codice scaduto: errore in inglese', $codes );
$r     = rest( 'POST', '/cvm/v1/direct/quote', array( 'arrival' => $arr, 'departure' => Util::add_days( $arr, 1 ), 'adults' => 5, 'pets' => 1, 'promo' => 'AMICI10' ) );
$codes = array_column( $r->get_data()['quote']['errors'], 'code' );
check( in_array( 'min_stay', $codes, true ) && in_array( 'guests', $codes, true ) && in_array( 'no_pets', $codes, true ) && in_array( 'promo_min', $codes, true ), 'errori: soggiorno minimo, ospiti, animali, codice da 3 notti', $codes );
$busy_day = array_key_first( array_filter( $busy, static fn( $v, $d ) => $d > Util::add_days( $today, 2 ), ARRAY_FILTER_USE_BOTH ) );
$r        = rest( 'POST', '/cvm/v1/direct/quote', array( 'arrival' => Util::add_days( $busy_day, -1 ), 'departure' => Util::add_days( $busy_day, 2 ), 'adults' => 2 ) );
check( in_array( 'unavailable', array_column( $r->get_data()['quote']['errors'], 'code' ), true ), 'notti occupate: non disponibile' );
Settings::update( array( 'direct' => array( 'arrival_days' => array( '6' ) ) ) );
$not_sat = $arr;
while ( '6' === gmdate( 'w', strtotime( $not_sat . ' 12:00 UTC' ) ) ) {
	$not_sat = Util::add_days( $not_sat, 1 );
}
check( in_array( 'arrival_day', array_column( Quote::calculate( Quote::input( array( 'arrival' => $not_sat, 'departure' => Util::add_days( $not_sat, 7 ), 'adults' => 2 ) ), 'it' )['errors'], 'code' ), true ), 'arrivo solo il sabato' );
Settings::update( array( 'direct' => array( 'arrival_days' => array( '0', '1', '2', '3', '4', '5', '6' ) ) ) );
Settings::update( array( 'direct' => array( 'payment_mode' => 'deposit' ) ) );
$late = Quote::schedule( 500, Util::add_days( $today, 10 ) );
check( 'full' === $late['mode'] && 500.0 === $late['now'], 'arrivo vicino: si paga tutto subito' );

/* ---------- Prenotazione ---------- */
$guest = array(
	'first_name' => 'Giulia',
	'last_name'  => 'Verdi',
	'email'      => 'giulia@example.com',
	'phone'      => '+39 333 1234567',
	'country'    => 'IT',
	'notes'      => 'Arriviamo in treno',
	'terms'      => true,
);
$r = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $stay + array( 'expected_total' => $q['total'] + 10 ), 'guest' => $guest ) );
check( 409 === $r->get_status() && 'price_changed' === $r->get_data()['code'] && ! empty( $r->get_data()['quote'] ), 'totale cambiato: prenotazione fermata con il nuovo preventivo', $r->get_data() );
$r = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $stay, 'guest' => array( 'first_name' => '', 'email' => 'no', 'terms' => false ) ) );
$f = (array) ( $r->get_data()['fields'] ?? array() );
check( 400 === $r->get_status() && isset( $f['first_name'], $f['last_name'], $f['email'], $f['terms'], $f['phone'] ), 'campi obbligatori segnalati', $f );
$r = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $stay, 'guest' => $guest, 'website' => 'http://spam' ) );
check( 400 === $r->get_status(), 'trappola per i bot' );

$r    = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $stay + array( 'expected_total' => $q['total'] ), 'guest' => $guest, 'return_url' => 'https://malevolo.it/' ) );
$data = $r->get_data();
check( 200 === $r->get_status() && str_starts_with( (string) ( $data['url'] ?? '' ), 'https://checkout.stripe.test/' ), 'prenotazione: pagina di pagamento Stripe', $data );
$b1 = Bookings::find_by_token( (string) ( $data['token'] ?? '' ) );
check( $b1 && 'pending' === $b1['status'] && 'direct' === $b1['channel'] && 'Verdi' === $b1['last_name'] && abs( (float) $b1['total'] - $q['total'] ) < 0.01, 'prenotazione in attesa di pagamento', $b1 );
check( $b1 && preg_match( '/^CV-\d{4}-\d{4,}$/', (string) $b1['channel_ref'] ), 'codice prenotazione leggibile', $b1['channel_ref'] ?? null );
check( $b1 && '' !== (string) $b1['external_id'] && '' !== (string) $b1['hold_expires'], 'date bloccate in Beds24 durante il pagamento', $b1['external_id'] ?? null );
$sim_extra = get_option( 'cvm_sim_extra', array() );
check( isset( $sim_extra[ 'b' . $b1['external_id'] ] ) && 'black' === $sim_extra[ 'b' . $b1['external_id'] ]['status'], 'in Beds24 è un blocco finché non si paga' );
$pay1    = Payments::latest( (int) $b1['id'], 'deposit' );
$session = FakeStripe::$sessions[ $pay1['stripe_session'] ] ?? array();
$sp      = $session['params'] ?? array();
check( $pay1 && 'pending' === $pay1['status'] && abs( (float) $pay1['amount'] - $q['schedule']['now'] ) < 0.01, 'acconto in attesa', $pay1 );
check( 'off_session' === ( $sp['payment_intent_data']['setup_future_usage'] ?? '' ) && 'always' === ( $sp['customer_creation'] ?? '' ), 'carta salvata per il saldo automatico' );
check( (int) $sp['line_items'][0]['price_data']['unit_amount'] === Stripe::cents( (float) $pay1['amount'] ) && 'eur' === $sp['line_items'][0]['price_data']['currency'], 'importo in centesimi' );
check( str_contains( (string) $sp['success_url'], '{CHECKOUT_SESSION_ID}' ) && str_contains( (string) $sp['success_url'], 'cvm_t=' ) && str_starts_with( (string) $sp['cancel_url'], home_url() ), 'ritorno da Stripe sul sito, mai verso domini non ammessi', array( $sp['success_url'] ?? '', $sp['cancel_url'] ?? '' ) );
check( (int) $sp['expires_at'] >= time() + 29 * 60 && 'it' === $sp['locale'], 'scadenza del pagamento almeno 30 minuti, lingua italiana' );
check( 'cvm-checkout-' . $pay1['id'] === end( FakeStripe::$calls )[3], 'chiave di idempotenza sulla creazione' );

// Le stesse date per un altro ospite non sono più libere.
$r = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $stay, 'guest' => array( 'email' => 'altro@example.com' ) + $guest ) );
check( 409 === $r->get_status() && 'unavailable' === $r->get_data()['code'], 'stesse date: non disponibili durante il pagamento', $r->get_data() );
check( false === Availability::days( $arr, $arr )[ $arr ]['n'], 'il calendario del sito mostra le date occupate' );

/* ---------- Webhook e conferma ---------- */
$paid = FakeStripe::pay( $pay1['stripe_session'] );
$r    = rest( 'POST', '/cvm/v1/stripe/webhook', array(), array( 'Stripe-Signature' => 't=' . time() . ',v1=deadbeef' ), wp_json_encode( array( 'type' => 'checkout.session.completed', 'data' => array( 'object' => $paid ) ) ) );
check( 400 === $r->get_status() && 'pending' === Bookings::find( (int) $b1['id'] )['status'], 'webhook con firma falsa ignorato' );
$old_sig = 't=' . ( time() - 3600 ) . ',v1=' . hash_hmac( 'sha256', ( time() - 3600 ) . '.x', 'whsec_testsecret' );
check( ! Stripe::verify_signature( 'x', $old_sig, 'whsec_testsecret' ), 'firma troppo vecchia rifiutata' );
$mails_before = count( $GLOBALS['cvm_mails'] );
$r            = webhook_event( 'checkout.session.completed', $paid );
$b1           = Bookings::find( (int) $b1['id'] );
check( 200 === $r->get_status() && 'confirmed' === $b1['status'] && 'deposit_paid' === $b1['payment_status'], 'pagamento confermato dal webhook', array( $r->get_status(), $b1['status'], $b1['payment_status'] ) );
$pay1 = Payments::find( (int) $pay1['id'] );
check( 'paid' === $pay1['status'] && 'cus_test_1' === $pay1['stripe_customer'] && 'pm_card_visa' === $pay1['stripe_method'], 'carta e cliente Stripe registrati', $pay1 );
$bal = Payments::latest( (int) $b1['id'], 'balance' );
check( $bal && 'scheduled' === $bal['status'] && Util::add_days( $arr, -14 ) === $bal['due_date'] && abs( (float) $bal['amount'] - $q['schedule']['later'] ) < 0.01, 'saldo programmato', $bal );
$sim_extra = get_option( 'cvm_sim_extra', array() );
$remote    = $sim_extra[ 'b' . $b1['external_id'] ] ?? array();
check( 'confirmed' === ( $remote['status'] ?? '' ) && 'Verdi' === ( $remote['lastName'] ?? '' ) && abs( (float) ( $remote['price'] ?? 0 ) - $q['total'] ) < 0.01, 'in Beds24 il blocco diventa la prenotazione con i dati dell\'ospite', $remote );
check( 1 === mails_to( 'giulia@example.com', 'confermata' ) && 1 === mails_to( 'admin@casavolterra.test', 'Nuova prenotazione' ), 'email di conferma all\'ospite e avviso a te', array_slice( array_column( $GLOBALS['cvm_mails'], 'subject' ), $mails_before ) );
$mail = end( $GLOBALS['cvm_mails'] );
$confirm_mail = array_values( array_filter( $GLOBALS['cvm_mails'], static fn( $m ) => str_contains( (string) $m['subject'], 'confermata' ) ) )[0] ?? array();
check( str_contains( (string) ( $confirm_mail['message'] ?? '' ), (string) $b1['channel_ref'] ) && str_contains( (string) ( $confirm_mail['message'] ?? '' ), 'cvm_t=' ), 'email con codice e link alla prenotazione' );
check( in_array( 'Reply-To: ciao@casavolterra.test', (array) ( $confirm_mail['headers'] ?? array() ), true ), 'le risposte arrivano alla tua email' );
$r = webhook_event( 'checkout.session.completed', $paid );
check( 200 === $r->get_status() && 1 === count( Payments::for_booking( (int) $b1['id'] ) ) - 1 && 1 === mails_to( 'giulia@example.com', 'confermata' ), 'webhook ripetuto: nessun doppione' );

// La sincronizzazione non duplica la prenotazione copiata in Beds24.
Sync::run( 'test', false );
$same = array_filter( Bookings::in_range( $arr, $dep ), static fn( $x ) => 'cancelled' !== $x['status'] );
check( 1 === count( $same ) && 'direct' === array_values( $same )[0]['source'], 'la copia in Beds24 non crea doppioni', array_column( $same, 'source' ) );

// Pagina dell'ospite.
$r = rest( 'GET', '/cvm/v1/direct/booking', array( 't' => $b1['public_token'] ) );
check( 200 === $r->get_status() && 'confirmed' === $r->get_data()['status'], 'stato per la pagina dell\'ospite' );
check( 404 === rest( 'GET', '/cvm/v1/direct/booking', array( 't' => str_repeat( 'x', 40 ) ) )->get_status(), 'token sbagliato: non trovata' );
$_GET = array( 'cvm_t' => $b1['public_token'] );
$html = Frontend::manage_html( 'it' );
check( str_contains( $html, (string) $b1['channel_ref'] ) && str_contains( $html, 'Confermata' ) && str_contains( $html, 'data-cvm-action="pay-balance"' ) && str_contains( $html, 'data-cvm-action="cancel"' ), 'pagina "La tua prenotazione" con saldo e cancellazione' );
$_GET = array();

/* ---------- Ritorno senza pagare e scadenza ---------- */
$arr2 = free_window( 3, 60 );
$st2  = array( 'arrival' => $arr2, 'departure' => Util::add_days( $arr2, 3 ), 'adults' => 2 );
$r    = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'en', 'stay' => $st2, 'guest' => array( 'email' => 'tom@example.com', 'first_name' => 'Tom', 'last_name' => 'Smith' ) + $guest ) );
$b2   = Bookings::find_by_token( (string) ( $r->get_data()['token'] ?? '' ) );
check( $b2 && 'pending' === $b2['status'] && 'en' === $b2['lang'], 'seconda prenotazione in inglese in attesa' );
$r = rest( 'POST', '/cvm/v1/direct/release', array( 'token' => $b2['public_token'] ) );
$b2 = Bookings::find( (int) $b2['id'] );
$p2 = Payments::latest( (int) $b2['id'], 'deposit' ) ?? Payments::latest( (int) $b2['id'], 'full' );
check( true === $r->get_data()['released'] && 'cancelled' === $b2['status'] && 'expired' === $p2['status'] && 'expired' === FakeStripe::$sessions[ $p2['stripe_session'] ]['status'], 'ospite tornato indietro: date liberate e pagamento chiuso' );
$sim_extra = get_option( 'cvm_sim_extra', array() );
check( 'cancelled' === ( $sim_extra[ 'b' . $b2['external_id'] ]['status'] ?? '' ), 'blocco tolto da Beds24' );
check( empty( Availability::check( $arr2, Util::add_days( $arr2, 3 ) )['errors'] ), 'date di nuovo prenotabili' );

$r  = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $st2, 'guest' => array( 'email' => 'luca@example.com', 'first_name' => 'Luca' ) + $guest ) );
$b3 = Bookings::find_by_token( (string) ( $r->get_data()['token'] ?? '' ) );
Bookings::update_fields( (int) $b3['id'], array( 'hold_expires' => Util::ts_to_mysql( time() - 60 ) ) );
$n  = Service::expire_holds( true );
$b3 = Bookings::find( (int) $b3['id'] );
check( 1 === $n && 'cancelled' === $b3['status'], 'tempo scaduto: date liberate', array( $n, $b3['status'] ) );

// Pagamento arrivato dopo la scadenza, con le date ancora libere: la prenotazione torna valida.
$p3   = Payments::latest( (int) $b3['id'], 'deposit' ) ?? Payments::latest( (int) $b3['id'], 'full' );
$late = FakeStripe::pay( $p3['stripe_session'] );
webhook_event( 'checkout.session.completed', $late );
$b3 = Bookings::find( (int) $b3['id'] );
check( 'confirmed' === $b3['status'] && '' !== (string) $b3['external_id'], 'pagamento in ritardo con date libere: confermata e rimandata a Beds24', array( $b3['status'], $b3['external_id'] ) );

// Pagamento in ritardo ma le date sono state prese: rimborso automatico.
$arr4 = free_window( 3, 100 );
$st4  = array( 'arrival' => $arr4, 'departure' => Util::add_days( $arr4, 3 ), 'adults' => 2 );
$r    = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => $st4, 'guest' => array( 'email' => 'anna@example.com' ) + $guest ) );
$b4   = Bookings::find_by_token( (string) ( $r->get_data()['token'] ?? '' ) );
Bookings::update_fields( (int) $b4['id'], array( 'hold_expires' => Util::ts_to_mysql( time() - 60 ) ) );
Service::expire_holds( true );
$taker = Bookings::upsert( array( 'uid' => 'beds24:sim:999999', 'source' => 'beds24', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => $arr4, 'departure' => Util::add_days( $arr4, 3 ), 'last_name' => 'Altro', 'is_simulated' => true ) );
$p4    = Payments::latest( (int) $b4['id'], 'deposit' ) ?? Payments::latest( (int) $b4['id'], 'full' );
webhook_event( 'checkout.session.completed', FakeStripe::pay( $p4['stripe_session'] ) );
$p4 = Payments::find( (int) $p4['id'] );
check( 'cancelled' === Bookings::find( (int) $b4['id'] )['status'] && abs( (float) $p4['refunded'] - (float) $p4['amount'] ) < 0.01, 'pagamento in ritardo su date occupate: rimborsato', $p4 );
Bookings::delete( (int) $taker['id'] );

/* ---------- Saldo automatico ---------- */
$bal = Payments::latest( (int) $b1['id'], 'balance' );
Payments::update( (int) $bal['id'], array( 'due_date' => $today ) );
$res = Service::charge_due_balances();
$bal = Payments::find( (int) $bal['id'] );
$b1  = Bookings::find( (int) $b1['id'] );
check( 1 === $res['paid'] && 'paid' === $bal['status'] && 'paid' === $b1['payment_status'] && abs( (float) $b1['amount_paid'] - (float) $b1['total'] ) < 0.01, 'saldo addebitato in automatico', array( $res, $bal['status'], $b1['payment_status'], $b1['amount_paid'] ) );
$pi_call = array_values( array_filter( FakeStripe::$calls, static fn( $c ) => 'POST' === $c[0] && '/payment_intents' === $c[1] ) );
$last_pi = end( $pi_call );
check( 'true' === ( $last_pi[2]['off_session'] ?? '' ) && 'true' === ( $last_pi[2]['confirm'] ?? '' ) && 'cus_test_1' === ( $last_pi[2]['customer'] ?? '' ), 'addebito fuori sessione sulla carta salvata', $last_pi[2] ?? null );
check( 1 === mails_to( 'giulia@example.com', 'Saldo ricevuto' ), 'email "saldo ricevuto"' );
check( 0 === Service::charge_due_balances()['paid'], 'saldo non addebitato due volte' );

// Saldo rifiutato: email con link, nuovo tentativo solo il giorno dopo, pagamento dalla pagina.
$bal3 = Payments::latest( (int) $b3['id'], 'balance' );
if ( ! $bal3 ) {
	$bal3_id = Payments::create( array( 'booking_id' => (int) $b3['id'], 'kind' => 'balance', 'amount' => 100, 'status' => 'scheduled', 'mode' => 'test', 'stripe_customer' => 'cus_test_1', 'stripe_method' => 'pm_card_visa', 'due_date' => $today ) );
	$bal3    = Payments::find( $bal3_id );
}
Payments::update( (int) $bal3['id'], array( 'due_date' => $today, 'stripe_method' => 'pm_card_declined' ) );
$res  = Service::charge_due_balances();
$bal3 = Payments::find( (int) $bal3['id'] );
check( 1 === $res['failed'] && 'failed' === $bal3['status'] && 1 === (int) $bal3['attempts'] && str_contains( (string) $bal3['error'], 'declined' ), 'carta rifiutata: saldo segnato come non riuscito', $bal3 );
check( 'balance_failed' === Bookings::find( (int) $b3['id'] )['payment_status'] && 1 === mails_to( 'luca@example.com', 'non riuscito' ), 'email all\'ospite con il link per pagare' );
check( 0 === Service::charge_due_balances()['failed'], 'nuovo tentativo solo il giorno dopo' );
$r = rest( 'POST', '/cvm/v1/direct/pay-balance', array( 'token' => Bookings::find( (int) $b3['id'] )['public_token'] ) );
check( 200 === $r->get_status() && str_starts_with( (string) $r->get_data()['url'], 'https://checkout.stripe.test/' ), 'pagina di pagamento del saldo', $r->get_data() );
$bal3 = Payments::find( (int) $bal3['id'] );
webhook_event( 'checkout.session.completed', FakeStripe::pay( $bal3['stripe_session'] ) );
check( 'paid' === Payments::find( (int) $bal3['id'] )['status'] && 'paid' === Bookings::find( (int) $b3['id'] )['payment_status'], 'saldo pagato dalla pagina dell\'ospite' );

/* ---------- Cauzione ---------- */
Settings::update( array( 'direct' => array( 'security_enabled' => true, 'security_amount' => 300, 'security_release_days' => 2 ) ) );
$wpdb->update( Bookings::table(), array( 'arrival' => Util::add_days( $today, 1 ), 'departure' => Util::add_days( $today, 4 ) ), array( 'id' => (int) $b3['id'] ) );
$n   = Service::authorize_security();
$sec = Payments::latest( (int) $b3['id'], 'security' );
check( 1 === $n && 'authorized' === $sec['status'] && 'requires_capture' === FakeStripe::$intents[ $sec['stripe_intent'] ]['status'], 'cauzione bloccata il giorno prima dell\'arrivo', $sec );
check( 0 === Service::authorize_security(), 'cauzione non bloccata due volte' );
wp_set_current_user( 1 );
$r = rest( 'POST', '/cvm/v1/admin/direct/bookings/' . $b3['id'] . '/security', array( 'action' => 'capture', 'amount' => 80 ) );
$sec = Payments::find( (int) $sec['id'] );
check( 200 === $r->get_status() && 'captured' === $sec['status'] && 80.0 === (float) $sec['captured'] && 8000 === FakeStripe::$intents[ $sec['stripe_intent'] ]['amount_received'], 'trattenuti 80 € dalla cauzione', $r->get_data() );
wp_set_current_user( 0 );
Settings::update( array( 'direct' => array( 'security_enabled' => false ) ) );

/* ---------- Cancellazioni ---------- */
// L'ospite cancella da solo: anteprima del rimborso, poi conferma.
$r = rest( 'POST', '/cvm/v1/direct/cancel', array( 'token' => $b1['public_token'] ) );
$expected_refund = Service::policy_refund( Bookings::find( (int) $b1['id'] ) );
check( 200 === $r->get_status() && abs( $r->get_data()['refund'] - $expected_refund ) < 0.01 && 'confirmed' === Bookings::find( (int) $b1['id'] )['status'], 'cancellazione: prima l\'anteprima del rimborso', $r->get_data() );
$days_to = Util::nights( $today, $arr );
check( $days_to >= 30 ? abs( $expected_refund - (float) $b1['total'] ) < 0.01 : abs( $expected_refund - round( (float) $b1['total'] * 0.5, 2 ) ) < 0.01, 'rimborso secondo le regole (30 giorni, poi 50%)', array( $days_to, $expected_refund ) );
$r  = rest( 'POST', '/cvm/v1/direct/cancel', array( 'token' => $b1['public_token'], 'confirm' => true ) );
$b1 = Bookings::find( (int) $b1['id'] );
$refunded = array_sum( array_column( FakeStripe::$refunds, 'amount' ) );
check( 200 === $r->get_status() && 'cancelled' === $b1['status'] && 'refunded' === $b1['payment_status'], 'cancellata dall\'ospite', $r->get_data() );
check( abs( Payments::net_paid( Payments::for_booking( (int) $b1['id'] ) ) - ( (float) $b1['total'] - $expected_refund ) ) < 0.01, 'incassato netto dopo il rimborso' );
$sim_extra = get_option( 'cvm_sim_extra', array() );
check( 'cancelled' === ( $sim_extra[ 'b' . $b1['external_id'] ]['status'] ?? '' ), 'cancellata anche in Beds24' );
check( 1 === mails_to( 'giulia@example.com', 'cancellata' ) && 1 === mails_to( 'admin@casavolterra.test', 'cancellata' ), 'email di cancellazione' );
check( 403 === rest( 'POST', '/cvm/v1/direct/cancel', array( 'token' => $b1['public_token'], 'confirm' => true ) )->get_status(), 'non si cancella due volte' );

// Cancellazione dall'amministrazione con rimborso a scelta.
check( 401 === rest( 'POST', '/cvm/v1/admin/direct/bookings/' . $b3['id'] . '/cancel', array( 'refund' => 10 ) )->get_status(), 'azioni amministrative: anonimo rifiutato' );
wp_set_current_user( 1 );
$before = count( FakeStripe::$refunds );
$r      = rest( 'POST', '/cvm/v1/admin/direct/bookings/' . $b3['id'] . '/cancel', array( 'refund' => 25.5, 'notify' => false ) );
$last   = end( FakeStripe::$refunds );
check( 200 === $r->get_status() && 'cancelled' === Bookings::find( (int) $b3['id'] )['status'] && count( FakeStripe::$refunds ) === $before + 1 && 2550 === $last['amount'], 'cancellata da te con rimborso di 25,50 €', $r->get_data() );
check( 0 === mails_to( 'luca@example.com', 'cancellata' ), 'senza avviso all\'ospite se scelto' );
$r = rest( 'POST', '/cvm/v1/admin/direct/test-stripe' );
check( 200 === $r->get_status() && str_contains( (string) $r->get_data()['message'], 'Casa Volterra' ), 'prova della chiave Stripe' );
$r = rest( 'POST', '/cvm/v1/admin/direct/test-email', array( 'template' => 'balance_failed', 'lang' => 'en' ) );
$m = end( $GLOBALS['cvm_mails'] );
check( 200 === $r->get_status() && str_contains( (string) $m['subject'], '[Prova] Balance payment failed' ), 'email di prova in inglese', $m['subject'] ?? null );
wp_set_current_user( 0 );

/* ---------- Senza Stripe ---------- */
Secrets::set( 'stripe_test_secret', '' );
$arr5 = free_window( 3, 150 );
$r    = rest( 'POST', '/cvm/v1/direct/book', array( 'lang' => 'it', 'stay' => array( 'arrival' => $arr5, 'departure' => Util::add_days( $arr5, 3 ), 'adults' => 2 ), 'guest' => $guest ) );
check( 503 === $r->get_status() && 'payment_setup' === $r->get_data()['code'], 'senza chiave Stripe non si prenota', $r->get_data() );
Secrets::set( 'stripe_test_secret', 'sk_test_fake123' );

/* ---------- Mostrare il modulo ---------- */
$html = do_shortcode( '[cvm_booking lang="en" months="1"]' );
preg_match( '/data-config="([^"]+)"/', $html, $mm );
$cfg = json_decode( html_entity_decode( $mm[1] ?? '' ), true );
check( str_contains( $html, 'data-cvm-widget="booking"' ) && 'en' === ( $cfg['lang'] ?? '' ) && 1 === ( $cfg['months'] ?? 0 ) && 'Book direct' === ( $cfg['texts']['title'] ?? '' ), 'shortcode del modulo in inglese', $cfg['lang'] ?? null );
check( 2 === count( $cfg['extras'] ?? array() ) && 'Breakfast' === $cfg['extras'][0]['name'] && true === $cfg['promos'] && true === $cfg['payable'], 'configurazione del widget: extra in inglese, codici, pagamento', $cfg['extras'] ?? null );
check( ! str_contains( wp_json_encode( $cfg ), 'sk_test' ) && ! str_contains( wp_json_encode( $cfg ), 'whsec' ), 'nessun segreto nel widget' );
check( str_contains( do_shortcode( '[cvm_calendar]' ), 'data-cvm-widget="calendar"' ) && str_contains( do_shortcode( '[cvm_search]' ), 'data-cvm-widget="search"' ), 'shortcode calendario e ricerca' );
check( WP_Block_Type_Registry::get_instance()->is_registered( 'cvm/booking' ), 'blocco Gutenberg registrato' );
$block = render_block( array( 'blockName' => 'cvm/booking', 'attrs' => array( 'widget' => 'calendar' ), 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array() ) );
check( str_contains( $block, 'data-cvm-widget="calendar"' ), 'blocco Gutenberg mostra il widget scelto' );
check( str_contains( Frontend::inline_css(), '--cvm-primary:#8B4A2B' ), 'colori del modulo come variabili CSS' );

/* ---------- Verifica Beds24 (simulazione) ---------- */
wp_set_current_user( 1 );
$r = rest( 'POST', '/cvm/v1/admin/beds24/verify', array( 'write' => true ) );
$v = $r->get_data()['verify'] ?? array();
$by = array_column( $v['checks'] ?? array(), 'status', 'id' );
check( 200 === $r->get_status() && 0 === ( $v['summary']['fail'] ?? 1 ), 'verifica Beds24 in simulazione: nessun controllo fallito', $v['checks'] ?? $r->get_data() );
check( 'ok' === ( $by['scopes'] ?? '' ) && 'ok' === ( $by['room'] ?? '' ) && 'ok' === ( $by['bookings'] ?? '' ) && 'ok' === ( $by['rates'] ?? '' ), 'permessi, camera, prenotazioni e prezzi ok', $by );
check( 'ok' === ( $by['write_rates'] ?? '' ) && 'ok' === ( $by['write_block'] ?? '' ), 'prove di scrittura: prezzo riscritto e blocco creato e cancellato', $by );
check( in_array( $by['channels'] ?? '', array( 'ok', 'warn' ), true ) && isset( $by['credits'] ), 'portali riconosciuti e crediti API controllati', $by );
check( null !== \CVM\Channels\Beds24Verifier::last(), 'esito della verifica salvato' );
check( \CVM\Channels\Beds24Verifier::has_scope( array( 'read:bookings', 'all:inventory' ), 'write', 'inventory' ) && ! \CVM\Channels\Beds24Verifier::has_scope( array( 'read:bookings' ), 'write', 'bookings' ), 'lettura dei permessi Beds24' );
$sim_extra = get_option( 'cvm_sim_extra', array() );
$leftover  = array_filter( $sim_extra, static fn( $x ) => str_contains( (string) ( $x['notes'] ?? '' ), 'Prova Casa Volterra' ) && 'cancelled' !== ( $x['status'] ?? '' ) );
check( ! $leftover, 'nessun blocco di prova lasciato in Beds24' );

/* ---------- Moduli ---------- */
Settings::update( array( 'modules' => array( 'ical' => false ) ) );
$ids = array_map( static fn( $a ) => $a->id(), Sync::adapters() );
check( array( 'beds24' ) === $ids, 'modulo iCal spento: niente sincronizzazione iCal', $ids );
Settings::update( array( 'modules' => array( 'ical' => true ) ) );

/* ---------- Schermate ---------- */
set_current_screen( 'casa-volterra_page_cvm-direct' );
set_error_handler(
	static function ( $no, $str, $file, $line ) {
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);
foreach ( array_keys( \CVM\Admin\DirectPage::TABS ) as $tab ) {
	$_GET = array( 'page' => 'cvm-direct', 'tab' => $tab );
	try {
		ob_start();
		\CVM\Admin\DirectPage::render();
		$html = ob_get_clean();
		check( strlen( $html ) > 500 && str_contains( $html, 'nav-tab-active' ), "scheda {$tab} senza avvisi PHP" );
	} catch ( \Throwable $e ) {
		ob_end_clean();
		check( false, "scheda {$tab} senza avvisi PHP", $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}
$_GET = array( 'page' => 'cvm-bookings', 'booking' => (string) $b3['id'] );
try {
	ob_start();
	\CVM\Admin\Pages::bookings();
	$html = ob_get_clean();
	check( str_contains( $html, 'Prenotazione dal sito' ) && str_contains( $html, 'Cauzione' ) && str_contains( $html, 'Trattenuta' ), 'scheda della prenotazione con pagamenti' );
} catch ( \Throwable $e ) {
	ob_end_clean();
	check( false, 'scheda della prenotazione con pagamenti', $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
}
$_GET = array( 'page' => 'cvm-modules' );
try {
	ob_start();
	\CVM\Admin\Pages::modules();
	$html = ob_get_clean();
	check( str_contains( $html, 'Prenotazione diretta' ) && str_contains( $html, 'Polizia e Comune' ), 'pagina Moduli' );
} catch ( \Throwable $e ) {
	ob_end_clean();
	check( false, 'pagina Moduli', $e->getMessage() );
}
restore_error_handler();
$_GET = array();

/* ---------- Email ---------- */
foreach ( Mailer::TEMPLATES as $tpl ) {
	foreach ( array( 'it', 'en' ) as $lang ) {
		[ $subject, $html_mail, $text ] = Mailer::render( $tpl, array( 'id' => 0, 'first_name' => 'Anna', 'last_name' => 'Rossi', 'email' => 'a@b.c', 'lang' => $lang, 'arrival' => '2027-07-21', 'departure' => '2027-07-25', 'adults' => 2, 'children' => 0, 'total' => 600.0, 'currency' => 'EUR', 'channel_ref' => 'CV-2027-0001', 'public_token' => str_repeat( 'a', 40 ) ), array( 'amount' => 420.0, 'refund' => 100.0 ) );
		if ( ! ( '' !== $subject && ! str_contains( $subject . $text, '{' ) && str_contains( $html_mail, 'cvm_t=' ) ) ) {
			check( false, "email {$tpl} ({$lang}) senza segnaposto", $subject );
			continue 2;
		}
	}
	check( true, "email {$tpl} in italiano e inglese" );
}

$hooks = array( array( 'id' => 'we_old', 'url' => 'https://x.test/h' ), array( 'id' => 'we_altro', 'url' => 'https://altro.test' ) );
$calls = array();
$sec   = ( new CVM\Direct\Stripe( 'sk_test_x', static function ( string $m, string $u, array $h, ?string $b ) use ( &$calls, $hooks ): array {
	$calls[] = $m . ' ' . basename( (string) wp_parse_url( $u, PHP_URL_PATH ) );
	return array( 'status' => 200, 'body' => wp_json_encode( 'GET' === $m ? array( 'data' => $hooks ) : array( 'id' => 'we_new', 'secret' => 'whsec_nuovo' ) ) );
} ) )->create_webhook( 'https://x.test/h' );
check( 'whsec_nuovo' === $sec && array( 'GET webhook_endpoints', 'POST webhook_endpoints', 'DELETE we_old' ) === $calls, 'webhook creato, il vecchio sostituito e gli altri intatti', $calls );
Settings::update( array( 'property' => array( 'camera_days' => 7 ) ) );
$d1 = CVM\Direct\LegalPages::draft( 'privacy' );
$d2 = CVM\Direct\LegalPages::draft( 'privacy' );
$tp = CVM\Direct\LegalPages::draft( 'terms' );
Settings::update( array( 'direct' => array( 'house_rules' => "Niente animali\nVietato fumare" ) ) );
$tu = CVM\Direct\LegalPages::draft( 'terms' );
check( $tu['updated'] && str_contains( get_post( $tp['id'] )->post_content, 'Vietato fumare' ) && ! str_contains( get_post( $tp['id'] )->post_content, '[DA SCRIVERE: regole' ), 'bozza aggiornata con le regole della casa' );
wp_update_post( array( 'ID' => $tp['id'], 'post_content' => 'Mia versione. Cancellazione' ) );
check( ! CVM\Direct\LegalPages::draft( 'terms' )['updated'] && str_starts_with( get_post( $tp['id'] )->post_content, 'Mia versione' ), 'bozza ritoccata a mano: mai sovrascritta' );
check( $d1['id'] === $d2['id'] && 'draft' === get_post_status( $d1['id'] ) && str_contains( get_post( $d1['id'] )->post_content, 'Alloggiati Web' ) && str_contains( get_post( $d1['id'] )->post_content, 'dopo 7 giorni' ) && str_contains( get_post( $tp['id'] )->post_content, 'Cancellazione' ), 'bozze di privacy e condizioni, mai doppie' );
$pu = CVM\Direct\LegalPages::draft( 'privacy' )['id'];
$oo = array( Settings::get( 'property.owner', '' ), Settings::get( 'property.owner_email', '' ), Settings::get( 'direct.privacy_url', '' ) );
Settings::update( array( 'property' => array( 'owner' => '', 'owner_email' => '' ) ) );
$no = false;
try {
	CVM\Direct\LegalPages::publish_privacy();
} catch ( RuntimeException $e ) {
	$no = 'draft' === get_post_status( $pu );
}
check( $no, 'privacy con parti da scrivere: non si pubblica' );
Settings::update( array( 'property' => array( 'owner' => 'Mario Prova', 'owner_email' => 'mario@example.com', 'name' => 'Casa Prova', 'address' => 'Via Prova 1' ) ) );
$pp = CVM\Direct\LegalPages::publish_privacy();
$pp = CVM\Direct\LegalPages::publish_privacy();
$pc = get_post( $pp['id'] )->post_content;
check( $pu === $pp['id'] && 'publish' === get_post_status( $pu ) && 1 === substr_count( $pc, 'English version</h2>' ) && str_contains( $pc, 'Mario Prova' ) && str_contains( $pc, 'State Police' ) && Settings::get( 'direct.privacy_url' ) === $pp['url'] && ! str_contains( CVM\Site\English::get( $pu )['content'], 'Titolare' ), 'privacy pubblicata in due lingue e collegata' );
Settings::update( array( 'property' => array( 'owner' => $oo[0], 'owner_email' => $oo[1] ), 'direct' => array( 'privacy_url' => $oo[2] ) ) );
wp_delete_post( $d1['id'], true );
wp_delete_post( $tp['id'], true );
// Pubblicazione al posto delle vecchie condizioni.
$was  = get_page_by_path( 'terms-conditions' );
$wasc = $was ? $was->post_content : null;
$oid  = $was ? $was->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'terms-conditions', 'post_title' => 'Terms & Conditions' ) );
wp_update_post( array( 'ID' => $oid, 'post_content' => 'Nato il 01/01/1900' ) );
update_post_meta( $oid, '_elementor_data', '[{"x":"Nato il 01/01/1900"}]' );
Settings::update( array( 'property' => array( 'owner' => 'Mario Prova', 'address' => 'Via Prova 1, 56048 Volterra (PI)', 'owner_email' => 'info@x.it', 'cin' => 'IT1' ), 'direct' => array( 'free_cancel_days' => 30, 'late_refund_pct' => 0, 'house_rules' => "Gli animali non sono ammessi.\nÈ vietato fumare in tutta la casa." ) ) );
$pb = CVM\Direct\LegalPages::publish_terms();
$np = get_post( $oid );
$en = CVM\Site\English::get( $oid );
check( $pb['id'] === $oid && str_contains( $np->post_content, 'Mario Prova' ) && str_contains( $np->post_content, 'Dopo non c\'è rimborso' ) && ! str_contains( $np->post_content . wp_json_encode( get_post_meta( $oid ) ), '1900' ) && 'terms-conditions' === $np->post_name && $pb['url'] === Settings::get( 'direct.terms_url' ), 'condizioni pubblicate allo stesso indirizzo, senza resti delle vecchie', $np->post_content );
check( 'private' === get_post_status( $pb['archive'] ) && str_contains( get_post( $pb['archive'] )->post_content, '1900' ) && str_contains( get_post_meta( $pb['archive'], '_elementor_data', true ), '1900' ), 'le vecchie restano in archivio privato' );
check( str_contains( $en['content'], '30 days before arrival' ) && str_contains( $en['content'], 'Smoking is not allowed' ) && ! str_contains( $en['content'], 'DA SCRIVERE' ), 'condizioni anche in inglese', $en );
$p2 = CVM\Direct\LegalPages::publish_terms();
check( $p2['id'] === $oid && 0 === $p2['archive'], 'ripetere non crea doppioni' );
wp_delete_post( $pb['archive'], true );
delete_post_meta( $oid, '_cvm_legal' );
delete_post_meta( $oid, '_cvm_en' );
if ( $was ) {
	wp_update_post( array( 'ID' => $oid, 'post_content' => $wasc, 'post_title' => $was->post_title ) );
} else {
	wp_delete_post( $oid, true );
}
Settings::update( array( 'direct' => array( 'terms_url' => '' ) ) );
// Supplemento per ospite in più: euro o percentuale.
Settings::update( array( 'direct' => array( 'extra_guest_from' => 2, 'extra_guest_unit' => 'pct', 'extra_guest_fee' => 5, 'arrival_days' => array( '0', '1', '2', '3', '4', '5', '6' ) ) ) );
$day = Util::add_days( Util::today(), 200 );
$amt = static function ( int $g ) use ( $day ): array {
	$l = array_column( Quote::calculate( Quote::input( array( 'arrival' => $day, 'departure' => Util::add_days( $day, 3 ), 'adults' => $g ) ), 'it' )['lines'], 'amount', 'key' );
	return array( (float) $l['accommodation'], (float) ( $l['extra_guests'] ?? 0 ) );
};
check( $amt( 2 )[0] > 0 && 0.0 === $amt( 2 )[1] && abs( $amt( 4 )[1] - round( $amt( 4 )[0] * 0.10, 2 ) ) < 0.011, 'supplemento in percentuale: 2 ospiti in più al 5% fanno 10%', array( $amt( 2 ), $amt( 4 ) ) );
Settings::update( array( 'direct' => array( 'extra_guest_unit' => 'eur', 'extra_guest_fee' => 8 ) ) );
check( 24.0 === $amt( 3 )[1] && 48.0 === $amt( 4 )[1], 'supplemento in euro: 8 € a notte per ospite', array( $amt( 3 ), $amt( 4 ) ) );
$kid = static fn( int $a, int $c ) => (float) ( array_column( Quote::calculate( Quote::input( array( 'arrival' => $day, 'departure' => Util::add_days( $day, 3 ), 'adults' => $a, 'children' => $c ) ), 'it' )['lines'], 'amount', 'key' )['extra_guests'] ?? 0 );
check( 0.0 === $kid( 2, 2 ) && 24.0 === $kid( 3, 1 ), 'bambini sotto i 12 anni senza supplemento, il terzo adulto paga' );
check( 'Bambini (2-11 anni)' === \CVM\Direct\Texts::get( 'children', 'it' ), 'il modulo dice fino a che età' );
Settings::update( array( 'direct' => array( 'child_free_age' => 0 ) ) );
check( 24.0 === $kid( 2, 1 ), 'età 0: pagano anche i bambini' );
Settings::update( array( 'direct' => array( 'child_free_age' => 12 ), 'beds24' => array( 'simulation' => true, 'room_id' => '900001', 'property_id' => '1' ) ) );
delete_option( 'cvm_sim_price_rules' );
use CVM\Pricing\GuestExtra;
$c0 = GuestExtra::check();
$m0 = GuestExtra::push();
check( ! $c0['ok'] && str_contains( $m0, '8.00' ) && GuestExtra::check()['ok'], 'supplemento inviato a Beds24 e riletto', array( $c0, $m0, GuestExtra::check() ) );
Settings::update( array( 'direct' => array( 'extra_guest_unit' => 'pct', 'extra_guest_fee' => 10 ) ) );
check( abs( GuestExtra::euro() - round( GuestExtra::typical() / 10 ) ) < 0.01 && GuestExtra::advice()['eur'] >= 10, 'percentuale tradotta in euro, consiglio calcolato', array( GuestExtra::euro(), GuestExtra::advice() ) );
ob_start();
GuestExtra::box();
$bx = ob_get_clean();
check( str_contains( $bx, 'Consiglio:' ) && str_contains( $bx, 'Prezzi per ospite' ), 'riquadro del consiglio e istruzioni per i portali' );
check( array( \CVM\Pricing\ChannelPricing::base_slot() ) === array_keys( GuestExtra::slots() ), 'il supplemento non va nei prezzi di Airbnb e Booking' );
Settings::update( array( 'direct' => array( 'extra_guest_from' => 0, 'extra_guest_fee' => 0 ) ) );

// Anticipo minimo anche sui portali: l'arrivo di oggi si chiude su Beds24.
use CVM\Channels\Advance;
$adv_keep = array(
	'rates' => get_option( Beds24Simulator::RATES_OPTION, array() ),
	'adv'   => Settings::get( 'direct.min_advance_days', 0 ),
	'cut'   => Settings::get( 'direct.same_day_cutoff', '12:00' ),
);
$ovr   = static fn( string $d ) => (string) ( ( (array) get_option( Beds24Simulator::RATES_OPTION, array() ) )[ $d ]['override'] ?? 'none' );
$noon  = strtotime( wp_date( 'Y-m-d' ) . ' 12:00:00 ' . wp_timezone_string() );
$t0    = wp_date( 'Y-m-d', $noon );
$t1    = Util::add_days( $t0, 1 );
$t2    = Util::add_days( $t0, 2 );
delete_option( Advance::STATE );
Settings::update( array( 'direct' => array( 'min_advance_days' => 1, 'advance_portals' => true ) ) );
check( array( $t0 ) === Advance::dates( $noon ), 'anticipo di 1 giorno: sui portali si chiude l\'arrivo di oggi', Advance::dates( $noon ) );
$r = Advance::apply( false, $noon );
check( $r['changed'] && array( $t0 ) === $r['closed'] && 'noCheckIn' === $ovr( $t0 ) && 'none' === $ovr( $t1 ), 'Beds24 riceve arrivo chiuso per oggi, domani resta aperto', array( $r, $ovr( $t0 ), $ovr( $t1 ) ) );
$sim_rates = (array) get_option( Beds24Simulator::RATES_OPTION, array() );
check( ! isset( $sim_rates[ $t0 ]['price1'] ) || ( $adv_keep['rates'][ $t0 ]['price1'] ?? null ) === $sim_rates[ $t0 ]['price1'], 'prezzi e notti minime non vengono toccati' );
$r = Advance::apply( false, $noon + 600 );
check( $r['skipped'] && ! $r['changed'], 'nessuna chiamata a Beds24 finché il giorno non cambia', $r );
// Qualcuno toglie il blocco su Beds24: al controllo delle sei ore torna.
$sim_rates[ $t0 ]['override'] = 'none';
update_option( Beds24Simulator::RATES_OPTION, $sim_rates, false );
$r = Advance::apply( false, $noon + 7 * HOUR_IN_SECONDS );
check( array( $t0 ) === $r['closed'] && 'noCheckIn' === $ovr( $t0 ), 'blocco tolto a mano: rimesso al controllo successivo', $r );
// Mezzanotte: tocca al giorno nuovo, quello vecchio è passato.
$r = Advance::apply( false, $noon + DAY_IN_SECONDS );
check( array( $t1 ) === $r['closed'] && 'noCheckIn' === $ovr( $t1 ) && array( $t1 ) === Advance::state( $noon + DAY_IN_SECONDS )['own'], 'il giorno dopo si chiude il nuovo oggi', array( $r, Advance::state( $noon + DAY_IN_SECONDS ) ) );
// Un blocco messo a mano su Beds24 non viene sostituito né riaperto.
$sim_rates = (array) get_option( Beds24Simulator::RATES_OPTION, array() );
$sim_rates[ $t2 ]['override'] = 'blackout';
update_option( Beds24Simulator::RATES_OPTION, $sim_rates, false );
$r = Advance::apply( false, $noon + 2 * DAY_IN_SECONDS );
check( ! $r['closed'] && 'blackout' === $ovr( $t2 ) && array() === Advance::state( $noon + 2 * DAY_IN_SECONDS )['own'], 'giorno chiuso a mano su Beds24: resta com\'è', array( $r, $ovr( $t2 ) ) );
// Anticipo tolto: l'arrivo chiuso dal plugin si riapre, entro l'orario limite.
$sim_rates = (array) get_option( Beds24Simulator::RATES_OPTION, array() );
$sim_rates[ $t0 ]['override'] = 'none';
update_option( Beds24Simulator::RATES_OPTION, $sim_rates, false );
delete_option( Advance::STATE );
Advance::apply( false, $noon );
Settings::update( array( 'direct' => array( 'min_advance_days' => 0, 'same_day_cutoff' => '18:00' ) ) );
$r = Advance::apply( false, $noon + 60 );
check( array( $t0 ) === $r['opened'] && 'none' === $ovr( $t0 ), 'anticipo tolto: l\'arrivo di oggi si riapre', array( $r, $ovr( $t0 ) ) );
$r = Advance::apply( false, $noon + 7 * HOUR_IN_SECONDS );
check( array( $t0 ) === $r['closed'] && 'noCheckIn' === $ovr( $t0 ), 'senza anticipo: dopo l\'orario limite l\'arrivo di oggi si chiude', $r );
Settings::update( array( 'direct' => array( 'min_advance_days' => 1, 'advance_portals' => false ) ) );
$r = Advance::apply( false, $noon + 7 * HOUR_IN_SECONDS + 60 );
check( array( $t0 ) === $r['opened'] && 'none' === $ovr( $t0 ) && str_contains( Advance::line( $noon ), 'non viene imposto' ), 'interruttore spento: il plugin riapre e non impone più nulla', $r );
// Beds24 non risponde: lo stato resta, un solo avviso, si riprova.
Settings::update( array( 'direct' => array( 'advance_portals' => true ), 'beds24' => array( 'simulation' => false ) ) );
$adv_http = static fn() => new WP_Error( 'http_request_failed', 'giù' );
add_filter( 'pre_http_request', $adv_http, 99 );
$logs_before = count( \CVM\Log::query( 'warning', 'beds24', 1, 200 )['items'] ?? array() );
$r1 = Advance::apply( false, $noon + 8 * HOUR_IN_SECONDS );
$r2 = Advance::apply( false, $noon + 8 * HOUR_IN_SECONDS + 300 );
remove_filter( 'pre_http_request', $adv_http, 99 );
$adv_state = Advance::state( $noon );
check( $r1['skipped'] && $r2['skipped'] && ( '' !== $adv_state['error'] || ! Beds24Adapter::make()->is_ready() ), 'Beds24 giù: niente cambia e si riprova al giro dopo', array( $r1, $adv_state ) );
Settings::update( array( 'beds24' => array( 'simulation' => true ) ) );
$r = Advance::apply( false, $noon + 8 * HOUR_IN_SECONDS + 600 );
check( 'noCheckIn' === $ovr( $t0 ) && '' === Advance::state( $noon )['error'] && str_contains( Advance::line( $noon ), 'arrivo chiuso per oggi' ), 'Beds24 torna: l\'arrivo di oggi viene chiuso', array( $r, $ovr( $t0 ), Advance::line( $noon ) ) );
// Ripristino.
update_option( Beds24Simulator::RATES_OPTION, $adv_keep['rates'], false );
delete_option( Advance::STATE );
Settings::update( array( 'direct' => array( 'min_advance_days' => $adv_keep['adv'], 'same_day_cutoff' => $adv_keep['cut'], 'advance_portals' => true ) ) );

echo "\n{$GLOBALS['cvm_passed']} superati, {$GLOBALS['cvm_failed']} falliti\n";
exit( $GLOBALS['cvm_failed'] > 0 ? 1 : 0 );
