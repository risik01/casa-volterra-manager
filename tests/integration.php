<?php
/**
 * Test di integrazione su un WordPress vero.
 *
 * Uso: php tests/integration.php /percorso/di/wp-load.php
 * Il plugin deve trovarsi in wp-content/plugins/casa-volterra-manager.
 * ATTENZIONE: scrive nel database del sito indicato. Usarlo solo su un sito di prova.
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	fwrite( STDERR, "Uso: php tests/integration.php /percorso/wp-load.php\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use CVM\Channels;
use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Client;
use CVM\Channels\Beds24Simulator;
use CVM\Channels\ICal;
use CVM\Channels\ICalAdapter;
use CVM\Crypto;
use CVM\HomeAssistant;
use CVM\Import\SmoobuClient;
use CVM\Import\SmoobuImporter;
use CVM\Installer;
use CVM\Repo\Bookings;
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

function rest( string $method, string $route, array $params = array(), array $headers = array() ): WP_REST_Response {
	$req = new WP_REST_Request( $method, $route );
	foreach ( $headers as $k => $v ) {
		$req->set_header( $k, $v );
	}
	if ( 'GET' === $method ) {
		$req->set_query_params( $params );
	} else {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $req );
}

// Pulizia per rendere il test ripetibile.
global $wpdb;
deactivate_plugins( 'casa-volterra-manager/casa-volterra-manager.php', true );
foreach ( array( 'bookings', 'rates', 'events', 'log', 'payments' ) as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cvm_{$t}" );
}
foreach ( array( 'cvm_settings', 'cvm_secrets', 'cvm_db_version', 'cvm_sync_state', 'cvm_beds24_state', 'cvm_sim_anchor', 'cvm_sim_extra', 'cvm_sim_rates', 'cvm_sim_purged', 'cvm_beds24_verify', 'cvm_direct_push_queue', 'cvm_direct_cancel_queue', 'cvm_direct_lock' ) as $o ) {
	delete_option( $o );
}
\CVM\Settings::flush_cache();

/* ---------- Attivazione ---------- */
$res = activate_plugin( 'casa-volterra-manager/casa-volterra-manager.php' );
check( null === $res, 'attivazione senza errori', is_wp_error( $res ) ? $res->get_error_message() : null );
do_action( 'plugins_loaded' );
do_action( 'init' );
foreach ( array( 'bookings', 'rates', 'events', 'log', 'payments' ) as $t ) {
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'cvm_' . $t ) );
	check( (bool) $exists, "tabella cvm_{$t} creata" );
}
check( (int) get_option( 'cvm_db_version' ) === CVM_DB_VERSION, 'versione schema salvata' );
check( get_role( Installer::ROLE_STAFF ) !== null, 'ruolo staff creato' );
check( get_role( 'administrator' )->has_cap( Installer::CAP_MANAGE ), 'admin ha cvm_manage' );
check( strlen( Secrets::get( 'ha_token' ) ) === 40, 'token Home Assistant generato' );
check( strlen( (string) Settings::get( 'ical.export_key' ) ) === 24, 'chiave feed iCal generata' );
check( (bool) wp_next_scheduled( 'cvm_sync_tick' ), 'cron di sincronizzazione pianificato' );

/* ---------- Impostazioni ---------- */
check( Settings::get( 'property.checkin_time' ) === '15:00', 'default check-in' );
$errs = Settings::save_paths(
	array( 'beds24.sync_minutes', 'channels.airbnb.color', 'ha.webhook_url', 'property.checkin_time', 'ical.feeds', 'ha.events', 'channels.booking.markup' ),
	array(
		'beds24'   => array( 'sync_minutes' => '1' ),
		'channels' => array( 'airbnb' => array( 'color' => 'rosso' ), 'booking' => array( 'markup' => '12,5' ) ),
		'ha'       => array( 'webhook_url' => 'javascript:alert(1)', 'events' => array( 'booking_created', 'hack' ) ),
		'property' => array( 'checkin_time' => '25:99' ),
		'ical'     => array( 'feeds' => array( array( 'channel' => 'airbnb', 'url' => 'webcal://www.airbnb.com/calendar/ical/1.ics', 'label' => 'Airbnb' ), array( 'channel' => 'x', 'url' => '' ) ) ),
	)
);
check( 5 === Settings::get( 'beds24.sync_minutes' ), 'minuti limitati al minimo 5' );
check( '#D9474D' === Settings::get( 'channels.airbnb.color' ), 'colore non valido torna al default' );
check( 12.5 === Settings::get( 'channels.booking.markup' ), 'virgola decimale accettata' );
check( '15:00' === Settings::get( 'property.checkin_time' ), 'orario non valido torna al default' );
check( array( 'booking_created' ) === Settings::get( 'ha.events' ), 'eventi sconosciuti scartati' );
check( count( $errs ) === 1, 'URL pericoloso segnalato come errore', $errs );
$feeds = Settings::get( 'ical.feeds' );
check( 1 === count( $feeds ) && str_starts_with( $feeds[0]['url'], 'https://' ), 'feed webcal convertito e riga vuota scartata', $feeds );
$exp = Settings::export();
check( ! isset( $exp['settings']['ical']['export_key'] ), 'export senza chiave iCal' );
Settings::save_paths( array( 'channels.booking.markup' ), array( 'channels' => array( 'booking' => array( 'markup' => '0' ) ) ) );
$imp = Settings::import( $exp );
check( 12.5 === Settings::get( 'channels.booking.markup' ) && is_array( $imp ), 'import della configurazione' );
check( Settings::import( array( 'plugin' => 'altro' ) ) !== array(), 'import di un file estraneo rifiutato' );

/* ---------- Cifratura ---------- */
$enc = Crypto::encrypt( 'segreto-ü-€' );
check( str_starts_with( $enc, 'cvm1:' ) && Crypto::decrypt( $enc ) === 'segreto-ü-€', 'cifratura andata e ritorno' );
check( '' === Crypto::decrypt( 'cvm1:' . base64_encode( str_repeat( 'x', 60 ) ) ), 'testo cifrato alterato rifiutato' );
$raw = get_option( 'cvm_secrets' );
check( ! str_contains( wp_json_encode( $raw ), Secrets::get( 'ha_token' ) ), 'token non salvato in chiaro' );

/* ---------- Canali ---------- */
$cases = array(
	array( array( 'Airbnb' ), 'airbnb' ),
	array( array( 'Booking.com' ), 'booking' ),
	array( array( 'booking' ), 'booking' ),
	array( array( 'HomeAway' ), 'vrbo' ),
	array( array( 'Vrbo' ), 'vrbo' ),
	array( array( 'Expedia' ), 'expedia' ),
	array( array( 'Direct booking' ), 'direct' ),
	array( array( '', 'Booking Page' ), 'direct' ),
	array( array( '' ), 'other' ),
);
foreach ( $cases as [ $in, $out ] ) {
	check( Channels::detect( ...$in ) === $out, 'canale "' . implode( '|', $in ) . '" → ' . $out, Channels::detect( ...$in ) );
}

/* ---------- iCal ---------- */
$airbnb_ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nDTEND;VALUE=DATE:20270725\r\nDTSTART;VALUE=DATE:20270721\r\nUID:1418fb94e984-abc@airbnb.com\r\nDESCRIPTION:Reservation URL: https://www.airbnb.com/hosting/reservations/d\r\n etails/HMABCD1234\\nPhone Number (Last 4 Digits): 4321\r\nSUMMARY:Reserved\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nDTEND;VALUE=DATE:20270802\r\nDTSTART;VALUE=DATE:20270730\r\nUID:x2@airbnb.com\r\nSUMMARY:Airbnb (Not available)\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$events     = ICal::parse( $airbnb_ics );
check( 2 === count( $events ), 'iCal: due eventi letti' );
check( '2027-07-21' === $events[0]['start'] && '2027-07-25' === $events[0]['end'], 'iCal: date all-day' );
$m = ICalAdapter::map_event( $events[0], 'airbnb', 'https://www.airbnb.com/calendar/ical/1.ics' );
check( 'HMABCD1234' === $m['channel_ref'] && 'confirmed' === $m['status'] && '…4321' === $m['phone'], 'iCal Airbnb: codice e telefono (riga piegata)', $m );
$m2 = ICalAdapter::map_event( $events[1], 'airbnb', 'https://www.airbnb.com/calendar/ical/1.ics' );
check( 'block' === $m2['status'], 'iCal Airbnb: "Not available" è un blocco' );
$bk = ICalAdapter::map_event( array( 'uid' => 'b1', 'summary' => 'CLOSED - Not available', 'description' => '', 'start' => '2027-08-01', 'end' => '2027-08-04', 'status' => '' ), 'booking', 'u' );
check( 'confirmed' === $bk['status'], 'iCal Booking: "CLOSED - Not available" è una prenotazione' );
$vr = ICalAdapter::map_event( array( 'uid' => 'v1', 'summary' => 'Reserved - Emma Schneider', 'description' => '', 'start' => '2027-08-01', 'end' => '2027-08-04', 'status' => '' ), 'vrbo', 'u' );
check( 'Emma' === $vr['first_name'] && 'Schneider' === $vr['last_name'], 'iCal Vrbo: nome dall\'oggetto' );
$out = ICal::export(
	array( array( 'uid' => 'beds24:1', 'arrival' => '2027-07-21', 'departure' => '2027-07-25' ) ),
	str_repeat( 'Casa Volterra, appartamento nel centro storico; ', 3 ),
	'example.com'
);
$lines_ok = true;
foreach ( explode( "\r\n", rtrim( $out, "\r\n" ) ) as $line ) {
	if ( strlen( $line ) > 75 ) {
		$lines_ok = false;
	}
}
check( $lines_ok && str_contains( $out, 'DTSTART;VALUE=DATE:20270721' ), 'export iCal: righe piegate a 75 ottetti' );
$re = ICal::parse( $out );
check( 1 === count( $re ) && '2027-07-25' === $re[0]['end'], 'export iCal rileggibile' );

/* ---------- Smoobu: firma HMAC ---------- */
$canonical = SmoobuClient::canonical_string( 'GET', '/api/reservations', SmoobuClient::canonical_query( array( 'to' => '2026-04-10', 'from' => '2026-04-01' ) ), '2026-04-01T12:00:00Z', 'nonce-1', '', 'KEY' );
check( "GET\n/api/reservations\nfrom=2026-04-01&to=2026-04-10\n2026-04-01T12:00:00Z\nnonce-1\ne3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855\nKEY" === $canonical, 'Smoobu: stringa canonica come da documentazione' );
$openssl = trim( (string) shell_exec( 'printf %s ' . escapeshellarg( $canonical ) . ' | openssl dgst -sha256 -hmac SECRET -binary | base64' ) );
check( '' !== $openssl && SmoobuClient::sign( $canonical, 'SECRET' ) === $openssl, 'Smoobu: firma identica a openssl', array( SmoobuClient::sign( $canonical, 'SECRET' ), $openssl ) );
check( 'a%5B%5D=1&a%5B%5D=2&b=x%20y' === SmoobuClient::canonical_query( array( 'b' => 'x y', 'a' => array( 2, 1 ) ) ), 'Smoobu: codifica RFC 3986 e array' );

$captured = array();
$pages    = array(
	1 => array( 'page_count' => 2, 'bookings' => array(
		array( 'id' => 501, 'arrival' => '2025-07-20', 'departure' => '2025-07-24', 'guest-name' => 'Mario Rossi', 'adults' => 2, 'children' => 1, 'channel' => array( 'id' => 1, 'name' => 'Booking.com' ), 'price' => 480, 'type' => 'reservation', 'reference-id' => '4455667788', 'language' => 'it', 'created-at' => '2025-05-01 10:00' ),
		array( 'id' => 502, 'arrival' => '2025-08-01', 'departure' => '2025-08-03', 'firstName' => 'Anna', 'lastName' => 'Berg', 'adults' => 2, 'channel' => array( 'name' => 'Airbnb' ), 'price' => 300, 'type' => 'cancellation' ),
	) ),
	2 => array( 'page_count' => 2, 'bookings' => array(
		array( 'id' => 503, 'arrival' => '2025-09-10', 'departure' => '2025-09-12', 'channel' => array( 'name' => 'Blocked channel' ), 'is-blocked-booking' => true ),
		array( 'id' => 504, 'arrival' => Util::add_days( Util::today(), 10 ), 'departure' => Util::add_days( Util::today(), 12 ), 'guest-name' => 'Futuro Ospite', 'channel' => array( 'name' => 'Airbnb' ) ),
	) ),
);
$transport = static function ( $method, $url, $headers, $body ) use ( &$captured, $pages ) {
	$captured[] = compact( 'method', 'url', 'headers' );
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
	return array( 'status' => 200, 'body' => wp_json_encode( $pages[ (int) $q['page'] ] ) );
};
$cvm_urls = array();
Settings::update( array( 'smoobu' => array( 'apartment_id' => '77' ) ) );
$rc = new SmoobuClient( 'https://login.smoobu.com', 'KEY', 'SECRET', static function ( $m, $u ) use ( &$cvm_urls ) {
	$cvm_urls[] = $m . ' ' . $u;
	parse_str( (string) wp_parse_url( $u, PHP_URL_QUERY ), $q );
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'data' => array( '77' => array( $q['start_date'] => array( 'price' => 127, 'min_length_of_stay' => 3, 'available' => 1 ), $q['end_date'] => array( 'price' => null ) ) ) ) ) );
} );
$rr = CVM\Import\SmoobuRates::read( $rc, '2027-01-01', '2027-04-30' );
check( 2 === count( $cvm_urls ) && str_starts_with( $cvm_urls[0], 'GET ' ) && array( 'price' => 127.0, 'min_stay' => 3 ) === $rr['2027-01-01'] && 2 === count( $rr ), 'Smoobu: prezzi letti a blocchi, vuoti saltati', array( $cvm_urls, $rr ) );
Settings::update( array( 'smoobu' => array( 'apartment_id' => '' ) ) );
$client = new SmoobuClient( 'https://login.smoobu.com', 'KEY', 'SECRET', $transport );
$stats  = SmoobuImporter::run( '2025-01-01', Util::today(), false, $client );
check( 2 === count( $captured ), 'Smoobu: due pagine lette' );
$h = $captured[0]['headers'];
check( isset( $h['X-API-Key'], $h['X-Timestamp'], $h['X-Nonce'], $h['X-Signature'] ) && ! isset( $h['Api-Key'] ), 'Smoobu: header HMAC presenti, niente Api-Key' );
$u = $captured[0]['url'];
check( str_contains( $u, '?from=2025-01-01&includePriceElements=true&page=1&pageSize=100&showCancellation=true&to=' ), 'Smoobu: query ordinata nell\'URL', $u );
$expected_sig = SmoobuClient::sign( SmoobuClient::canonical_string( 'GET', '/api/reservations', (string) wp_parse_url( $u, PHP_URL_QUERY ), $h['X-Timestamp'], $h['X-Nonce'], '', 'KEY' ), 'SECRET' );
check( $expected_sig === $h['X-Signature'], 'Smoobu: firma coerente con la richiesta inviata' );
check( 3 === $stats['created'] && 1 === $stats['skipped'], 'Smoobu: 3 importate, la futura saltata', $stats );
$s501 = Bookings::find_by_uid( 'smoobu:501' );
check( $s501 && 'booking' === $s501['channel'] && 'Mario' === $s501['first_name'] && 'Rossi' === $s501['last_name'] && 1 === (int) $s501['children'], 'Smoobu: nome diviso e canale riconosciuto', $s501 );
check( 'cancelled' === Bookings::find_by_uid( 'smoobu:502' )['status'], 'Smoobu: cancellazione riconosciuta' );
check( 'block' === Bookings::find_by_uid( 'smoobu:503' )['status'], 'Smoobu: blocco riconosciuto' );
$stats2 = SmoobuImporter::run( '2025-01-01', Util::today(), false, $client );
check( 0 === $stats2['created'] && 0 === $stats2['updated'], 'Smoobu: import ripetuto non duplica', $stats2 );

/* ---------- Beds24: client con trasporto finto ---------- */
Secrets::set( 'beds24_refresh_token', '' );
Secrets::set( 'beds24_token', '' );
delete_option( Beds24Client::STATE_OPTION );
$calls = array();
$b24t  = static function ( $method, $url, $headers, $body ) use ( &$calls ) {
	$calls[] = compact( 'method', 'url', 'headers', 'body' );
	$path    = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( str_ends_with( $path, '/authentication/setup' ) ) {
		return 'INVITE-OK' === ( $headers['code'] ?? '' )
			? array( 'status' => 200, 'body' => wp_json_encode( array( 'token' => 'T1', 'expiresIn' => 86400, 'refreshToken' => 'R1' ) ) )
			: array( 'status' => 400, 'body' => wp_json_encode( array( 'success' => false, 'error' => 'Invalid code' ) ) );
	}
	if ( str_ends_with( $path, '/authentication/token' ) ) {
		return array( 'status' => 200, 'body' => wp_json_encode( array( 'token' => 'T2', 'expiresIn' => 86400 ) ) );
	}
	if ( 'T1' === ( $headers['token'] ?? '' ) && str_ends_with( $path, '/properties' ) ) {
		return array( 'status' => 401, 'body' => '{"error":"expired"}' );
	}
	if ( str_ends_with( $path, '/properties' ) ) {
		return array( 'status' => 200, 'body' => wp_json_encode( array( 'success' => true, 'data' => array( array( 'id' => 11, 'name' => 'Casa', 'roomTypes' => array( array( 'id' => 22, 'name' => 'Appartamento' ) ) ) ) ) ) );
	}
	if ( str_ends_with( $path, '/bookings' ) && 'GET' === $method ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$page = (int) $q['page'];
		return array( 'status' => 200, 'body' => wp_json_encode( array( 'success' => true, 'data' => array( array( 'id' => 1000 + $page, 'arrival' => '2027-07-2' . $page, 'departure' => '2027-07-2' . ( $page + 2 ) ) ), 'pages' => array( 'nextPageExists' => $page < 3 ) ) ) );
	}
	if ( str_ends_with( $path, '/inventory/rooms/calendar' ) && 'POST' === $method ) {
		return array( 'status' => 200, 'body' => wp_json_encode( array( array( 'success' => true, 'modified' => array() ) ) ) );
	}
	if ( str_ends_with( $path, '/bookings' ) && 'POST' === $method ) {
		return array( 'status' => 200, 'body' => wp_json_encode( array( array( 'success' => false, 'errors' => array( array( 'message' => 'room not found' ) ) ) ) ) );
	}
	return array( 'status' => 404, 'body' => '{}' );
};
$b24 = new Beds24Client( 'https://beds24.com/api/v2', $b24t );
$err = '';
try {
	$b24->setup( 'BAD' );
} catch ( \Throwable $e ) {
	$err = $e->getMessage();
}
check( str_contains( $err, 'Invalid code' ), 'Beds24: codice invito errato segnalato', $err );
$b24->setup( 'INVITE-OK' );
check( 'R1' === Secrets::get( 'beds24_refresh_token' ) && 'T1' === Secrets::get( 'beds24_token' ), 'Beds24: refresh token e token salvati cifrati' );
check( 'INVITE-OK' === $calls[1]['headers']['code'] && 'GET' === $calls[1]['method'], 'Beds24: setup con header "code"' );
$props = $b24->get_properties();
check( 11 === $props[0]['id'], 'Beds24: dopo un 401 rinnova il token e riprova' );
check( 'T2' === Secrets::get( 'beds24_token' ), 'Beds24: token rinnovato salvato' );
$refresh = array_values( array_filter( $calls, static fn( $c ) => str_contains( $c['url'], '/authentication/token' ) ) );
check( 1 === count( $refresh ) && 'R1' === $refresh[0]['headers']['refreshToken'], 'Beds24: rinnovo con header "refreshToken"' );
$all = $b24->get_bookings( array( 'roomId' => '22' ) );
check( 3 === count( $all['items'] ) && $all['complete'], 'Beds24: paginazione fino a nextPageExists=false' );
$err = '';
try {
	$b24->save_booking( array( 'roomId' => 99, 'status' => 'black' ) );
} catch ( \Throwable $e ) {
	$err = $e->getMessage();
}
check( str_contains( $err, 'room not found' ), 'Beds24: esito success=false trasformato in errore', $err );
$bk_calls = array_values( array_filter( $calls, static fn( $c ) => str_contains( $c['url'], '/bookings?' ) ) );
check( str_ends_with( $bk_calls[0]['url'], '/bookings?roomId=22&page=1' ), 'Beds24: query di GET /bookings', $bk_calls[0]['url'] );
Secrets::set( 'beds24_refresh_token', '' );
Secrets::set( 'beds24_token', '' );
delete_option( Beds24Client::STATE_OPTION );

$mapped = Beds24Adapter::map_booking(
	array( 'id' => 77, 'status' => 'confirmed', 'arrival' => '2027-07-21', 'departure' => '2027-07-25', 'numAdult' => 2, 'numChild' => 1, 'firstName' => 'Lars', 'lastName' => 'Jensen', 'apiSource' => 'Booking.com', 'apiReference' => '123', 'price' => 640.5, 'country2' => 'dk', 'lang' => 'DA', 'bookingTime' => '2027-03-01T10:00:00Z', 'mobile' => '+45 1', 'phone' => '+45 2' )
);
check( 'beds24:77' === $mapped['uid'] && 'booking' === $mapped['channel'] && 4 === Util::nights( $mapped['arrival'], $mapped['departure'] ) && '+45 1' === $mapped['phone'], 'Beds24: mappatura prenotazione', $mapped );
$legacy = Beds24Adapter::map_booking( array( 'bookId' => 5, 'firstNight' => '2027-07-21', 'lastNight' => '2027-07-23', 'status' => '0' ) );
check( '2027-07-24' === $legacy['departure'] && 'cancelled' === $legacy['status'], 'Beds24: firstNight/lastNight e stato numerico' );
check( 'direct' === Beds24Adapter::map_booking( array( 'id' => 6, 'arrival' => '2027-01-01', 'departure' => '2027-01-02' ) )['channel'], 'Beds24: senza sorgente è diretta' );
check( 'block' === Beds24Adapter::map_booking( array( 'id' => 7, 'arrival' => '2027-01-01', 'departure' => '2027-01-02', 'status' => 'black' ) )['channel'], 'Beds24: black è un blocco' );
$grouped = Beds24Adapter::group_calendar(
	array(
		'2027-07-21' => array( 'price' => 150, 'min_stay' => 2 ),
		'2027-07-22' => array( 'price' => 150, 'min_stay' => 2 ),
		'2027-07-23' => array( 'price' => 180, 'min_stay' => 2 ),
		'2027-07-25' => array( 'price' => 180, 'min_stay' => 2 ),
	),
	'price3'
);
check( 3 === count( $grouped ) && '2027-07-22' === $grouped[0]['to'] && 150.0 === $grouped[0]['price3'] && 2 === $grouped[0]['minStay'], 'Beds24: giorni consecutivi uguali raggruppati', $grouped );

/* ---------- Sincronizzazione in simulazione ---------- */
Settings::save_paths( array( 'beds24.simulation' ), array( 'beds24' => array( 'simulation' => '1' ) ) );
$fired = array( 'created' => 0, 'updated' => 0, 'cancelled' => 0 );
add_action( 'cvm_booking_created', static function () use ( &$fired ) { ++$fired['created']; } );
add_action( 'cvm_booking_updated', static function () use ( &$fired ) { ++$fired['updated']; } );
add_action( 'cvm_booking_cancelled', static function () use ( &$fired ) { ++$fired['cancelled']; } );

$sum = Sync::run( 'test', true );
check( empty( $sum['beds24']['error'] ) && $sum['beds24']['created'] > 30, 'simulazione: prenotazioni create', $sum );
check( 0 === $fired['created'], 'primo giro: nessuna notifica a raffica' );
check( ( $sum['rates']['days'] ?? 0 ) >= 365, 'simulazione: prezzi letti', $sum['rates'] ?? null );
$sum2 = Sync::run( 'test', false );
check( 0 === $sum2['beds24']['created'] && 0 === $sum2['beds24']['updated'], 'secondo giro: nessun cambiamento', $sum2['beds24'] );
check( ! empty( $sum2['rates']['skipped'] ), 'prezzi non riletti prima dell\'intervallo' );

// Una prenotazione cambia sul "portale".
$any = Bookings::dedupe( Bookings::in_range( Util::today(), Util::add_days( Util::today(), 200 ) ) );
$target = null;
foreach ( $any as $r ) {
	if ( 'confirmed' === $r['status'] && 'beds24' === $r['source'] ) {
		$target = $r;
		break;
	}
}
$wpdb->update( Bookings::table(), array( 'adults' => 9 ), array( 'id' => $target['id'] ) );
$sum3 = Sync::run( 'test', false );
check( 1 === $sum3['beds24']['updated'] && 1 === $fired['updated'], 'modifica rilevata e notificata', array( $sum3['beds24'], $fired ) );

/* ---------- API amministrazione ---------- */
wp_set_current_user( 0 );
$r = rest( 'GET', '/cvm/v1/admin/calendar', array( 'from' => Util::today(), 'to' => Util::add_days( Util::today(), 35 ) ) );
check( 401 === $r->get_status(), 'calendario: anonimo rifiutato' );

wp_set_current_user( 1 );
$from = Util::today();
$to   = Util::add_days( $from, 42 );
$r    = rest( 'GET', '/cvm/v1/admin/calendar', array( 'from' => $from, 'to' => $to ) );
$d    = $r->get_data();
check( 200 === $r->get_status() && count( $d['bookings'] ) > 3 && count( $d['rates'] ) === 42, 'calendario: prenotazioni e prezzi', array( $r->get_status(), count( $d['bookings'] ?? array() ), count( $d['rates'] ?? array() ) ) );
check( isset( $d['bookings'][0]['email'] ) && true === $d['canManage'], 'calendario admin: dati completi' );
$r = rest( 'GET', '/cvm/v1/admin/calendar', array( 'from' => $to, 'to' => $from ) );
check( 400 === $r->get_status(), 'calendario: intervallo invertito rifiutato' );

$staff = wp_insert_user( array( 'user_login' => 'pulizie' . wp_rand( 1000, 9999 ), 'user_pass' => wp_generate_password(), 'role' => Installer::ROLE_STAFF ) );
wp_set_current_user( $staff );
$r = rest( 'GET', '/cvm/v1/admin/calendar', array( 'from' => $from, 'to' => $to ) );
$d = $r->get_data();
check( 200 === $r->get_status() && ! isset( $d['bookings'][0]['email'] ) && ! isset( $d['bookings'][0]['total'] ) && false === $d['canManage'], 'calendario staff: senza email né importi' );
$r = rest( 'POST', '/cvm/v1/admin/blocks', array( 'arrival' => $from, 'departure' => Util::add_days( $from, 1 ) ) );
check( 403 === $r->get_status(), 'staff non può creare blocchi' );
wp_set_current_user( 1 );

// Blocco sopra una prenotazione: rifiutato.
$r = rest( 'POST', '/cvm/v1/admin/blocks', array( 'arrival' => $target['arrival'], 'departure' => $target['departure'] ) );
check( 409 === $r->get_status(), 'blocco sopra una prenotazione rifiutato' );

// Blocco su date libere.
$free = null;
for ( $d0 = Util::add_days( Util::today(), 400 ); $d0 < Util::add_days( Util::today(), 700 ); $d0 = Util::add_days( $d0, 1 ) ) {
	if ( ! Bookings::in_range( $d0, Util::add_days( $d0, 2 ) ) ) {
		$free = $d0;
		break;
	}
}
$r  = rest( 'POST', '/cvm/v1/admin/blocks', array( 'arrival' => $free, 'departure' => Util::add_days( $free, 2 ), 'note' => 'Manutenzione caldaia' ) );
$bd = $r->get_data();
check( 200 === $r->get_status() && true === $bd['pushed'] && str_starts_with( $bd['booking']['uid'], 'beds24:sim:' ), 'blocco creato e inviato (simulazione)', $bd );
Settings::update( array( 'beds24' => array( 'lookahead_days' => 800 ) ) );
Settings::flush_cache();
$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Bookings::table() );
Sync::run( 'test', false );
$after = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Bookings::table() );
check( $before === $after, 'il blocco tornato da Beds24 non si duplica', array( $before, $after ) );
$r = rest( 'DELETE', '/cvm/v1/admin/blocks/' . $bd['booking']['id'] );
check( 200 === $r->get_status() && 'cancelled' === Bookings::find( (int) $bd['booking']['id'] )['status'], 'blocco eliminato (cancellato su Beds24)' );

// Prezzi.
$pday = Util::add_days( Util::today(), 20 );
$r    = rest( 'POST', '/cvm/v1/admin/rates', array( 'from' => $pday, 'to' => Util::add_days( $pday, 2 ), 'price' => '199', 'min_stay' => '3' ) );
check( 200 === $r->get_status() && true === $r->get_data()['pushed'] && 3 === $r->get_data()['days'], 'prezzi salvati e inviati' );
$rr = Rates::range( 1, $pday, Util::add_days( $pday, 3 ) );
check( 199.0 === $rr[ $pday ]['price'] && 3 === $rr[ $pday ]['min_stay'], 'prezzi salvati in tabella' );
Sync::run( 'test', true );
$rr = Rates::range( 1, $pday, Util::add_days( $pday, 3 ) );
check( 199.0 === $rr[ $pday ]['price'], 'il prezzo resta dopo la rilettura da Beds24' );
$r = rest( 'POST', '/cvm/v1/admin/rates', array( 'from' => $pday, 'to' => $pday ) );
check( 400 === $r->get_status(), 'prezzi: richiesta vuota rifiutata' );
$r = rest( 'POST', '/cvm/v1/admin/rates', array( 'from' => $pday, 'to' => $pday, 'price' => '-5' ) );
check( 400 === $r->get_status(), 'prezzi: prezzo negativo rifiutato' );

// Note interne.
$r = rest( 'POST', '/cvm/v1/admin/bookings/' . $target['id'] . '/notes', array( 'notes' => "Arrivano tardi <script>x</script>\nChiave sotto il vaso" ) );
$n = Bookings::find( (int) $target['id'] )['internal_notes'];
check( 200 === $r->get_status() && ! str_contains( $n, '<script>' ) && str_contains( $n, "\n" ), 'note interne ripulite, a capo conservati', $n );
Sync::run( 'test', false );
check( Bookings::find( (int) $target['id'] )['internal_notes'] === $n, 'la sincronizzazione non tocca le note interne' );

$r = rest( 'POST', '/cvm/v1/admin/test/beds24' );
check( 200 === $r->get_status() && str_contains( $r->get_data()['message'], 'Simulazione' ), 'prova connessione in simulazione' );
$r = rest( 'GET', '/cvm/v1/admin/beds24/properties' );
check( 200 === $r->get_status() && Beds24Simulator::ROOM_ID === $r->get_data()['properties'][0]['rooms'][0]['id'], 'elenco camere (simulazione)' );

/* ---------- Doppioni tra sorgenti ---------- */
$dup = Bookings::upsert( array( 'uid' => 'smoobu:dup', 'source' => 'smoobu', 'channel' => 'airbnb', 'status' => 'confirmed', 'arrival' => $target['arrival'], 'departure' => $target['departure'], 'first_name' => 'Doppione' ) );
$view = Bookings::dedupe( Bookings::in_range( $target['arrival'], $target['departure'] ) );
$names = array_column( $view, 'first_name' );
check( ! in_array( 'Doppione', $names, true ), 'storico Smoobu nascosto se Beds24 ha la stessa permanenza' );
Bookings::delete( $dup['id'] );

/* ---------- API pubbliche ---------- */
$token = Secrets::get( 'ha_token' );
wp_set_current_user( 0 );
$r = rest( 'GET', '/cvm/v1/status' );
check( 401 === $r->get_status() || 403 === $r->get_status(), 'stato senza token rifiutato', $r->get_status() );
$r = rest( 'GET', '/cvm/v1/status', array(), array( 'Authorization' => 'Bearer sbagliato' ) );
check( in_array( $r->get_status(), array( 401, 403 ), true ), 'stato con token errato rifiutato' );
$r = rest( 'GET', '/cvm/v1/status', array(), array( 'Authorization' => 'Bearer ' . $token ) );
$st = $r->get_data();
check( 200 === $r->get_status() && array_key_exists( 'occupied', $st ) && isset( $st['arrivals']['today'] ) && true === $st['simulation'], 'stato per Home Assistant', $st );
$r = rest( 'GET', '/cvm/v1/status', array(), array( 'X-CVM-Token' => $token ) );
check( 200 === $r->get_status(), 'stato con header X-CVM-Token' );
$r = rest( 'GET', '/cvm/v1/bookings', array( 'from' => Util::today() ), array( 'Authorization' => 'Bearer ' . $token ) );
check( 200 === $r->get_status() && ! isset( $r->get_data()['bookings'][0]['email'] ), 'elenco prenotazioni per HA senza email' );
$r = rest( 'GET', '/cvm/v1/ical/' . Settings::get( 'ical.export_key' ) );
$ics = $r->get_data()['__cvm_ical'] ?? '';
check( 200 === $r->get_status() && str_starts_with( $ics, "BEGIN:VCALENDAR\r\n" ) && ! str_contains( $ics, (string) $target['last_name'] ), 'feed iCal in uscita senza nomi', array( $r->get_status(), substr( $ics, 0, 40 ), $target['last_name'] ) );
$r = rest( 'GET', '/cvm/v1/ical/chiavesbagliata123' );
check( 404 === $r->get_status(), 'feed iCal con chiave errata: 404' );
wp_clear_scheduled_hook( 'cvm_sync_now' );
$r = rest( 'POST', '/cvm/v1/webhook/beds24', array( 'booking' => array( 'id' => 1 ) ) );
check( in_array( $r->get_status(), array( 401, 403 ), true ), 'webhook senza chiave rifiutato' );
$req = new WP_REST_Request( 'POST', '/cvm/v1/webhook/beds24' );
$req->set_query_params( array( 'key' => Secrets::get( 'webhook_key' ) ) );
$r = rest_do_request( $req );
check( 200 === $r->get_status() && (bool) wp_next_scheduled( 'cvm_sync_now' ), 'webhook valido pianifica la sincronizzazione' );
check( ! empty( Beds24Client::state()['webhook_confirmed'] ), 'webhook ricevuto registrato' );

/* ---------- Home Assistant ---------- */
$p = HomeAssistant::payload( 'booking_created', $target );
check( 'booking_created' === $p['event'] && isset( $p['booking']['first_name'] ) && ! isset( $p['booking']['email'] ), 'payload webhook HA' );
Settings::update( array( 'ha' => array( 'include_guest_data' => false ) ) );
Settings::flush_cache();
check( ! isset( HomeAssistant::payload( 'x', $target )['booking']['first_name'] ), 'payload HA senza dati ospite se disattivato' );
$yaml = HomeAssistant::yaml_package();
check( str_contains( $yaml, rest_url( 'cvm/v1/status' ) ) && str_contains( $yaml, 'binary_sensor' ), 'pacchetto YAML per HA' );

/* ---------- Riepiloghi ---------- */
$o = Bookings::occupancy( wp_date( 'Y-m-01' ), Util::add_days( wp_date( 'Y-m-t' ), 1 ) );
check( $o['available'] >= 28 && $o['nights'] <= $o['available'] && $o['occupancy'] <= 1, 'occupazione del mese', $o );

/* ---------- Schermate ---------- */
wp_set_current_user( 1 );
set_current_screen( 'toplevel_page_cvm-calendar' );
$pages = array( 'calendar', 'dashboard', 'bookings', 'connections', 'modules', 'settings', 'tools' );
foreach ( $pages as $pg ) {
	$_GET = array( 'page' => 'cvm-' . $pg );
	set_error_handler(
		static function ( $no, $str, $file, $line ) {
			throw new ErrorException( $str, 0, $no, $file, $line );
		}
	);
	try {
		ob_start();
		call_user_func( array( \CVM\Admin\Pages::class, $pg ) );
		$html = ob_get_clean();
		check( strlen( $html ) > 300 && str_contains( $html, 'cvm-wrap' ), "schermata {$pg} senza avvisi PHP" );
	} catch ( \Throwable $e ) {
		ob_end_clean();
		check( false, "schermata {$pg} senza avvisi PHP", $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
	restore_error_handler();
}
$_GET = array( 'page' => 'cvm-bookings', 'booking' => (string) $target['id'] );
ob_start();
\CVM\Admin\Pages::bookings();
$html = ob_get_clean();
check( str_contains( $html, 'Note interne' ) && str_contains( $html, esc_html( (string) $target['last_name'] ) ), 'scheda prenotazione' );

/* ---------- Copia Smoobu di una prenotazione passata a Beds24 ---------- */
$mk = static fn( string $src, string $st, string $a, string $d ) => Bookings::upsert( array( 'uid' => $src . ':twin', 'source' => $src, 'channel' => 'booking', 'channel_ref' => 'TWIN123', 'status' => $st, 'arrival' => $a, 'departure' => $d, 'first_name' => 'Gemello' ) );
$seen = static fn( array $f = array() ) => array_column( Bookings::search( $f + array( 'search' => 'TWIN123' ) )['items'], 'source' );
$near = static fn() => array_column( array_filter( Bookings::in_range( '2031-03-01', '2031-04-01' ), static fn( $b ) => 'TWIN123' === $b['channel_ref'] ), 'arrival' );
$mk( 'smoobu', 'confirmed', '2031-03-10', '2031-03-12' );
check( array( 'smoobu' ) === $seen() && 1 === count( $near() ), 'solo Smoobu: si vede' );
$mk( 'beds24', 'confirmed', '2031-03-15', '2031-03-17' );
check( array( 'beds24' ) === $seen() && array( '2031-03-15' ) === array_values( $near() ), 'spostata su Beds24: vale solo quella nuova' );
$mk( 'beds24', 'cancelled', '2031-03-15', '2031-03-17' );
check( ! $near() && array( 'smoobu' ) === $seen( array( 'source' => 'smoobu' ) ), 'cancellata su Beds24: la copia Smoobu non torna, ma resta salvata' );
$tw = static fn( array $x ) => Bookings::upsert( $x + array( 'channel' => 'booking', 'channel_ref' => 'LANG9', 'status' => 'confirmed', 'arrival' => '2031-05-10', 'departure' => '2031-05-12', 'last_name' => 'L' ) );
$tw( array( 'uid' => 'smoobu:lang', 'source' => 'smoobu', 'lang' => 'de' ) );
$tw( array( 'uid' => 'beds24:lang', 'source' => 'beds24', 'lang' => '' ) );
$l1 = Bookings::find_by_uid( 'beds24:lang' );
Bookings::set_lang( (int) $l1['id'], '' );
Bookings::inherit_lang();
$l2 = Bookings::find_by_uid( 'beds24:lang' )['lang'];
Bookings::set_lang( (int) $l1['id'], 'fr' );
$l3 = $tw( array( 'uid' => 'beds24:lang', 'source' => 'beds24', 'lang' => '' ) );
check( 'de' === $l1['lang'] && 'de' === $l2 && 'fr' === $l3['after']['lang'] && 'unchanged' === $l3['change'], 'la lingua passa da Smoobu a Beds24 e quella scelta a mano resta', array( $l1['lang'], $l2, $l3['after']['lang'], $l3['change'] ) );
foreach ( array( 'smoobu:lang', 'beds24:lang' ) as $u ) {
	Bookings::delete( (int) Bookings::find_by_uid( $u )['id'] );
}
foreach ( array( 'smoobu:twin', 'beds24:twin' ) as $u ) {
	Bookings::delete( (int) Bookings::find_by_uid( $u )['id'] );
}

/* ---------- Simulazione disattivata ---------- */
$sim_count = Bookings::purge_simulated();
check( $sim_count > 0 && 0 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Bookings::table() . ' WHERE is_simulated = 1' ), 'dati di prova eliminabili' );

echo "\n{$GLOBALS['cvm_passed']} superati, {$GLOBALS['cvm_failed']} falliti\n";
$log = WP_CONTENT_DIR . '/../debug.log';
exit( $GLOBALS['cvm_failed'] > 0 ? 1 : 0 );
