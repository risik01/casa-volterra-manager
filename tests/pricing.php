<?php
/**
 * Test dei prezzi: prezzi per portale, motore dinamico, festività, eventi, radar (Claude finto), apprendimento.
 *
 * Uso: php tests/pricing.php /percorso/di/wp-load.php
 * Da lanciare dopo tests/integration.php. ATTENZIONE: cancella e riscrive prenotazioni, prezzi ed eventi
 * del sito indicato. Solo su un sito di prova.
 */

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	fwrite( STDERR, "Uso: php tests/pricing.php /percorso/wp-load.php\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Simulator;
use CVM\Modules;
use CVM\Pricing\ChannelPricing;
use CVM\Pricing\Engine;
use CVM\Pricing\Holidays;
use CVM\Pricing\Learning;
use CVM\Pricing\Publisher;
use CVM\Pricing\Radar;
use CVM\Repo\Bookings;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Secrets;
use CVM\Settings;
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

function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
	$req = new WP_REST_Request( $method, $route );
	if ( 'GET' === $method ) {
		$req->set_query_params( $params );
	} else {
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $req );
}

function sim_rates(): array {
	$o = get_option( Beds24Simulator::RATES_OPTION, array() );
	return is_array( $o ) ? $o : array();
}

/** Primo giorno dopo $from con il giorno della settimana voluto (0 = domenica). */
function next_dow( string $from, int $dow ): string {
	$d = $from;
	while ( (int) gmdate( 'w', strtotime( $d . ' 12:00 UTC' ) ) !== $dow ) {
		$d = Util::add_days( $d, 1 );
	}
	return $d;
}

global $wpdb;
$today = Util::today();
wp_set_current_user( 1 );

/* ---------- Preparazione: niente prenotazioni, regole note ---------- */
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Rates::table() );
$wpdb->query( 'DELETE FROM ' . Events::table() );
delete_option( Beds24Simulator::RATES_OPTION );
delete_option( Engine::STATE_OPTION );
delete_option( Radar::STATE_OPTION );
delete_option( Radar::USAGE_OPTION );
$no_dow = array();
foreach ( array( 'mon', 'tue', 'wed', 'thu', 'fri', 'sun' ) as $k ) {
	$no_dow[ "dow_{$k}" ] = 0;
}
Settings::update(
	array(
		'modules'  => array(
			'pricing' => true,
			'beds24'  => true,
		),
		'beds24'   => array(
			'simulation' => true,
			'push_rates' => true,
			'price_slot' => 1,
		),
		'pricing'  => $no_dow + array(
			'mode'             => 'suggest',
			'horizon_days'     => 365,
			'base_price'       => 100,
			'min_price'        => 50,
			'max_price'        => 300,
			'event_max_price'  => 500,
			'absolute_min'     => 40,
			'min_stay'         => 2,
			'seasons'          => array(),
			'dow_sat'          => 20,
			'lastminute_days'  => 7,
			'lastminute_pct'   => -14,
			'far_days'         => 180,
			'far_pct'          => 5,
			'pace_enabled'     => true,
			'pace_window'      => 3,
			'pace_high'        => 60,
			'pace_high_pct'    => 10,
			'pace_low'         => 20,
			'pace_low_within'  => 45,
			'pace_low_pct'     => -8,
			'gap_enabled'      => true,
			'gap_pct'          => -15,
			'gap_min_stay'     => true,
			'holidays_enabled' => false,
			'market_pct'       => 0,
			'event_ramp_days'  => 1,
			'max_change_pct'   => 0,
			'min_change'       => 1,
			'rounding'         => 'int',
			'radar_enabled'    => true,
			'radar_auto'       => false,
			'radar_max_scans'  => 50,
			'learn_weight'     => 70,
			'cat_concerto_impact' => 40,
			'cat_rievocazione_impact' => 20,
		),
		'channels' => array(
			'airbnb'  => array( 'own_price' => true, 'price_slot' => 2, 'markup' => 15, 'fixed' => 0, 'compensate' => false, 'min_price' => 0, 'max_price' => 0, 'commission' => 3 ),
			'booking' => array( 'own_price' => true, 'price_slot' => 3, 'markup' => 0, 'fixed' => 5, 'compensate' => true, 'min_price' => 90, 'max_price' => 400, 'commission' => 15 ),
			'vrbo'    => array( 'own_price' => false, 'price_slot' => 4, 'markup' => 10 ),
			'expedia' => array( 'own_price' => false, 'price_slot' => 5 ),
		),
	)
);

check( Modules::enabled( 'pricing' ), 'modulo prezzi attivo' );

/* ---------- Prezzi per portale ---------- */
$rules = ChannelPricing::rules();
check( array( 'airbnb', 'booking' ) === array_keys( $rules ), 'solo i portali con prezzo dedicato', array_keys( $rules ) );
check( 115.0 === ChannelPricing::price( 100, $rules['airbnb'] ), 'Airbnb: base 100 + 15% = 115' );
// Booking: 100 / 0,85 = 117,65 + 5 = 122,65 → 123.
check( 123.0 === ChannelPricing::price( 100, $rules['booking'] ), 'Booking: copre il 15% di commissione e aggiunge 5 €', ChannelPricing::price( 100, $rules['booking'] ) );
check( 90.0 === ChannelPricing::price( 50, $rules['booking'] ) && 400.0 === ChannelPricing::price( 500, $rules['booking'] ), 'Booking: minimo 90 e massimo 400' );
check( array( 'price2' => 115.0, 'price3' => 123.0 ) == ChannelPricing::slots_for( 100 ), 'prezzi giornalieri Beds24 2 e 3', ChannelPricing::slots_for( 100 ) );
check( 119.0 === ChannelPricing::round( 123, 'nine' ) && 129.0 === ChannelPricing::round( 125, 'nine' ) && 119.0 === ChannelPricing::round( 119, 'nine' ), 'arrotondamento a finale 9' );
check( 119.0 === ChannelPricing::round_within( 126, 50, 126, 'nine' ) && 139.0 === ChannelPricing::round_within( 134, 134, 200, 'nine' ) && 126.5 === ChannelPricing::round_within( 126.5, 126, 127, 'nine' ), 'arrotondamento dentro i limiti' );
check( 125.0 === ChannelPricing::round( 123, 'five' ) && 122.5 === ChannelPricing::round( 122.5, 'none' ) && 123.0 === ChannelPricing::round( 122.5, 'int' ), 'arrotondamento ai 5 euro, ai centesimi, all\'euro' );
Settings::update( array( 'channels' => array( 'vrbo' => array( 'own_price' => true, 'price_slot' => 2 ) ) ) );
check( ! isset( ChannelPricing::rules()['vrbo'] ) && 1 === count( ChannelPricing::conflicts() ) && str_contains( ChannelPricing::conflicts()[0], 'Airbnb' ), 'stesso prezzo giornaliero per due portali: segnalato e ignorato', ChannelPricing::conflicts() );
Settings::update( array( 'channels' => array( 'vrbo' => array( 'own_price' => false, 'price_slot' => 4 ) ) ) );
$entries = Beds24Adapter::group_calendar(
	array(
		'2030-01-01' => array( 'price' => 100, 'slots' => array( 'price2' => 115 ) ),
		'2030-01-02' => array( 'price' => 100, 'slots' => array( 'price2' => 115 ) ),
		'2030-01-03' => array( 'price' => 100, 'slots' => array( 'price2' => 116 ) ),
	)
);
check( 2 === count( $entries ) && '2030-01-02' === $entries[0]['to'] && 116.0 === $entries[1]['price2'], 'giorni uguali raggruppati anche con i prezzi dei portali', $entries );

/* ---------- Prezzo dal calendario: base + portali verso Beds24 ---------- */
$d1 = Util::add_days( $today, 30 );
$d2 = Util::add_days( $today, 31 );
$r  = rest( 'POST', '/cvm/v1/admin/rates', array( 'from' => $d1, 'to' => $d2, 'price' => 100, 'min_stay' => 3 ) );
$sr = sim_rates();
check( 200 === $r->get_status() && true === $r->get_data()['pushed'], 'prezzo dal calendario inviato', $r->get_data() );
check( 100 == ( $sr[ $d1 ]['price1'] ?? 0 ) && 115 == ( $sr[ $d1 ]['price2'] ?? 0 ) && 123 == ( $sr[ $d1 ]['price3'] ?? 0 ) && 3 == ( $sr[ $d1 ]['minStay'] ?? 0 ), 'Beds24 riceve base, Airbnb e Booking in un colpo', $sr[ $d1 ] ?? null );
$rf = Rates::range_full( 1, $d1, Util::add_days( $d2, 1 ) );
check( $rf[ $d1 ]['locked'] && 'manual' === $rf[ $d1 ]['source'] && ChannelPricing::hash( 100.0, 3 ) === $rf[ $d1 ]['pushed_hash'], 'prezzo a mano: giorno bloccato e invio registrato', $rf[ $d1 ] );
$r = rest( 'POST', '/cvm/v1/admin/rates', array( 'from' => $d2, 'to' => $d2, 'price' => 110, 'lock' => false ) );
check( ! Rates::range_full( 1, $d2, Util::add_days( $d2, 1 ) )[ $d2 ]['locked'], 'senza la spunta il giorno resta al pricing' );

// Cambio delle regole: il riallineamento rimanda solo quello che serve.
Settings::update( array( 'channels' => array( 'airbnb' => array( 'markup' => 20 ) ) ) );
$res = Publisher::resync( $today, Util::add_days( $today, 60 ) );
$sr  = sim_rates();
check( 2 === $res['pushed'] && 120 == ( $sr[ $d1 ]['price2'] ?? 0 ), 'regole dei portali cambiate: rimandati i 2 giorni con prezzo', $res );
check( 0 === Publisher::resync( $today, Util::add_days( $today, 60 ) )['pushed'], 'secondo riallineamento: niente da inviare' );

$r = rest( 'GET', '/cvm/v1/admin/pricing/preview', array( 'base' => 150 ) );
$p = array_column( $r->get_data()['prices'], 'price', 'channel' );
check( 180.0 === $p['airbnb'] && 182.0 === $p['booking'], 'anteprima dei prezzi dei portali (150/0,85 + 5 = 181,5 → 182, per eccesso)', $r->get_data() );
check( 119.0 === ChannelPricing::round_up( 112, 'nine' ) && 109.0 === ChannelPricing::round_up( 109, 'nine' ) && 115.0 === ChannelPricing::round_up( 112, 'five' ) && 112.0 === ChannelPricing::round_up( 112.0, 'int' ), 'portali: arrotondamento per eccesso' );

/* ---------- Festività ---------- */
check( '2027-03-28' === Holidays::easter( 2027 ) && '2026-04-05' === Holidays::easter( 2026 ) && '2028-04-16' === Holidays::easter( 2028 ), 'Pasqua calcolata (2026, 2027, 2028)' );
Settings::update( array( 'pricing' => array( 'holidays_enabled' => true ) ) );
$h     = Holidays::between( '2027-08-01', '2027-08-31' );
$names = array_column( $h, 'name' );
check( in_array( 'Ferragosto', $names, true ) && '2027-08-14' === $h[ array_search( 'Ferragosto', $names, true ) ]['start_date'], 'Ferragosto con la notte prima', $h );
$cal = rest( 'GET', '/cvm/v1/admin/calendar', array( 'from' => '2027-08-01', 'to' => '2027-09-01' ) )->get_data();
check( in_array( 'Ferragosto', array_column( $cal['events'], 'name' ), true ) && ! empty( $cal['pricing']['enabled'] ) && isset( $cal['pricing']['channels']['airbnb'] ), 'calendario: festività e regole dei portali' );
Settings::update( array( 'pricing' => array( 'holidays_enabled' => false ) ) );

/* ---------- Stagioni ---------- */
$errs = Settings::save_paths(
	array( 'pricing.seasons' ),
	array(
		'pricing' => array(
			'seasons' => array(
				array( 'name' => 'Alta', 'from' => '01/07', 'to' => '31/08', 'base' => '150', 'min' => '100', 'max' => '320', 'min_stay' => '3' ),
				array( 'name' => 'Feste', 'from' => '20/12', 'to' => '06/01', 'base' => '130', 'min' => '', 'max' => '', 'min_stay' => '' ),
				array( 'name' => '', 'from' => '01/01', 'to' => '02/01' ),
				array( 'name' => 'Sbagliata', 'from' => '31/02x', 'to' => '01/03' ),
			),
		),
	)
);
$seasons = Settings::get( 'pricing.seasons' );
check( 2 === count( $seasons ) && '07-01' === $seasons[0]['from'] && '01-06' === $seasons[1]['to'], 'stagioni salvate (gg/mm), righe incomplete scartate', $seasons );
check( 'Alta' === Engine::season_for( '2027-07-10' )['name'] && 3 === Engine::season_for( '2027-07-10' )['min_stay'] && 'Feste' === Engine::season_for( '2028-01-03' )['name'] && 'Feste' === Engine::season_for( '2027-12-24' )['name'] && '' === Engine::season_for( '2027-03-10' )['name'], 'stagione giusta, anche a cavallo dell\'anno' );
check( 50.0 === Engine::season_for( '2027-12-24' )['min'], 'campi vuoti della stagione: valori generali' );
Settings::update( array( 'pricing' => array( 'seasons' => array() ) ) );

/* ---------- Motore ---------- */
$wed   = next_dow( Util::add_days( $today, 100 ), 3 );
$sat   = next_dow( Util::add_days( $today, 100 ), 6 );
$far   = next_dow( Util::add_days( $today, 200 ), 3 );
$res   = Engine::compute( null, null, true );
check( 365 === count( $res ), 'proposte per 365 giorni', count( $res ) );
check( 100.0 === $res[ $wed ]['price'] && 2 === $res[ $wed ]['min_stay'], 'mercoledì qualsiasi: prezzo base', $res[ $wed ] );
check( 120.0 === $res[ $sat ]['price'] && str_contains( implode( ' ', $res[ $sat ]['factors']['reasons'] ), 'Sabato +20%' ), 'sabato +20% con il motivo', $res[ $sat ]['factors']['reasons'] );
check( 105.0 === $res[ $far ]['price'], 'data lontana +5%', $res[ $far ] );
$w0       = 1 + Engine::dow_pct( $today ) / 100;
$expected = ChannelPricing::round( max( 50, 100 * $w0 * 0.86 * 0.92 ) );
check( $expected === $res[ $today ]['price'], 'oggi: last minute −14% e date vuote −8%', array( $res[ $today ]['price'], $expected, $res[ $today ]['factors']['reasons'] ) );
$t3 = Util::add_days( $today, 3 );
$l3 = 1 - 0.14 * ( 1 - 3 / 7 );
check( abs( $res[ $t3 ]['factors']['L'] - round( $l3, 4 ) ) < 0.0001, 'last minute cresce piano piano (a 3 giorni −8%)', $res[ $t3 ]['factors']['L'] );

// Evento con salita e discesa.
$ev_day = next_dow( Util::add_days( $today, 120 ), 3 );
$ev_id  = Events::create( array( 'name' => 'Concerto di prova', 'start_date' => $ev_day, 'end_date' => $ev_day, 'category' => 'concerto', 'impact' => 40, 'min_stay' => 3, 'status' => 'confirmed', 'source' => 'manual' ) );
Events::create( array( 'name' => 'Proposto ignorato', 'start_date' => $wed, 'end_date' => $wed, 'category' => 'fiera', 'impact' => 50, 'status' => 'proposed', 'source' => 'radar' ) );
$res = Engine::compute( null, null, true );
check( 140.0 === $res[ $ev_day ]['price'] && 3 === $res[ $ev_day ]['min_stay'], 'evento +40% e soggiorno minimo 3', $res[ $ev_day ] );
check( 120.0 === $res[ Util::add_days( $ev_day, -1 ) ]['price'] && 2 === $res[ Util::add_days( $ev_day, -1 ) ]['min_stay'], 'giorno prima dell\'evento: metà effetto', $res[ Util::add_days( $ev_day, -1 ) ] );
check( 100.0 === $res[ $wed ]['price'], 'gli eventi da approvare non toccano i prezzi' );
Events::update( $ev_id, array( 'impact' => 300 ) );
Settings::update( array( 'pricing' => array( 'event_max_price' => 350 ) ) );
$res = Engine::compute( null, null, true );
check( 350.0 === $res[ $ev_day ]['price'] && str_contains( (string) $res[ $ev_day ]['factors']['limited'], 'Tetto' ), 'evento enorme: fermo al massimo per gli eventi', $res[ $ev_day ]['factors'] );
Events::update( $ev_id, array( 'impact' => 40 ) );

// Notte isolata tra due prenotazioni.
$gap = next_dow( Util::add_days( $today, 80 ), 3 );
Bookings::upsert( array( 'uid' => 'test:g1', 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => Util::add_days( $gap, -3 ), 'departure' => $gap, 'last_name' => 'Prima', 'total' => 300 ) );
Bookings::upsert( array( 'uid' => 'test:g2', 'source' => 'manual', 'channel' => 'airbnb', 'status' => 'confirmed', 'arrival' => Util::add_days( $gap, 1 ), 'departure' => Util::add_days( $gap, 4 ), 'last_name' => 'Dopo', 'total' => 300 ) );
$res = Engine::compute( null, null, true );
check( 94.0 === $res[ $gap ]['price'] && 2 === $res[ $gap ]['min_stay'], 'notte isolata: −15%, date intorno piene +10%, il minimo non scende sotto quello generale', $res[ $gap ] );
Settings::update( array( 'pricing' => array( 'min_stay' => 1 ) ) );
check( 1 === Engine::compute( null, null, true )[ $gap ]['min_stay'], 'notte isolata con minimo generale 1: si vende da sola' );
Settings::update( array( 'pricing' => array( 'min_stay' => 2 ) ) );
// Due notti libere in una stagione da 3 notti: il minimo scende a 2, non sotto.
$gap2 = Util::add_days( $gap, 4 );
Bookings::upsert( array( 'uid' => 'test:g3', 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => Util::add_days( $gap2, 2 ), 'departure' => Util::add_days( $gap2, 5 ), 'last_name' => 'Ancora', 'total' => 300 ) );
$md = static fn( string $d ) => substr( $d, 5, 5 );
Settings::update( array( 'pricing' => array( 'seasons' => array( array( 'name' => 'Alta', 'from' => $md( Util::add_days( $gap, -10 ) ), 'to' => $md( Util::add_days( $gap, 20 ) ), 'base' => 100, 'min' => 0, 'max' => 0, 'min_stay' => 3 ) ) ) ) );
$res2 = Engine::compute( null, null, true );
check( 2 === $res2[ $gap2 ]['min_stay'] && 2 === $res2[ Util::add_days( $gap2, 1 ) ]['min_stay'] && 2 === $res2[ $gap ]['min_stay'] && 3 === $res2[ Util::add_days( $gap2, 7 ) ]['min_stay'], 'stagione da 3 notti: il buco di 2 si vende a 2, la notte singola resta a 2, fuori dal buco restano 3', array( $res2[ $gap2 ]['min_stay'], $res2[ $gap ]['min_stay'], $res2[ Util::add_days( $gap2, 7 ) ]['min_stay'] ) );
Settings::update( array( 'pricing' => array( 'seasons' => array() ) ) );
Bookings::upsert( array( 'uid' => 'test:g3', 'source' => 'manual', 'channel' => 'booking', 'status' => 'cancelled', 'arrival' => Util::add_days( $gap2, 2 ), 'departure' => Util::add_days( $gap2, 5 ), 'last_name' => 'Ancora', 'total' => 300 ) );
$res = Engine::compute( null, null, true );
check( $res[ Util::add_days( $gap, 1 ) ]['booked'] && ! isset( Engine::changes( $res )[ Util::add_days( $gap, 1 ) ] ), 'notti prenotate: nessuna modifica' );

// Limite di variazione e giorni bloccati.
Settings::update( array( 'pricing' => array( 'max_change_pct' => 20 ) ) );
Rates::upsert_many( 1, array( $ev_day => array( 'price' => 100.0 ) ), 'beds24' );
$res = Engine::compute();
check( 120.0 === $res[ $ev_day ]['price'] && str_contains( (string) $res[ $ev_day ]['factors']['limited'], 'Passo massimo' ), 'passo massimo ±20% sul prezzo attuale', $res[ $ev_day ]['factors'] );
Settings::update( array( 'pricing' => array( 'max_change_pct' => 0 ) ) );
$res = Engine::compute();
check( $res[ $d1 ]['locked'] && ! isset( Engine::changes( $res )[ $d1 ] ), 'giorno bloccato a mano: proposto ma non cambiato' );

// Minimo assoluto.
Settings::update( array( 'pricing' => array( 'base_price' => 30, 'min_price' => 20 ) ) );
$res = Engine::compute();
check( 40.0 === $res[ $wed ]['price'] && str_contains( (string) $res[ $wed ]['factors']['limited'], 'Minimo assoluto' ), 'mai sotto il minimo assoluto', $res[ $wed ] );
Settings::update( array( 'pricing' => array( 'base_price' => 100, 'min_price' => 50 ) ) );

/* ---------- Modalità ---------- */
$run = Engine::run( 'test' );
check( $run['changes'] > 300 && 0 === $run['applied'], 'modalità "propone": calcola senza applicare', $run );
check( 100.0 === (float) Rates::range( 1, $wed, Util::add_days( $wed, 1 ) )[ $wed ]['proposed'], 'proposta salvata accanto al prezzo' );
$r = rest( 'POST', '/cvm/v1/admin/pricing/apply', array( 'dates' => array( $wed, $sat, Util::add_days( $gap, 1 ), $d1 ) ) );
$sr = sim_rates();
check( 200 === $r->get_status() && 2 === $r->get_data()['applied'], 'applicati solo i giorni scelti (non quelli prenotati o bloccati)', $r->get_data() );
check( 120 == ( $sr[ $sat ]['price1'] ?? 0 ) && 144 == ( $sr[ $sat ]['price2'] ?? 0 ) && 2 == ( $sr[ $sat ]['minStay'] ?? 0 ), 'Beds24: sabato a 120, Airbnb 144', $sr[ $sat ] ?? null );
check( 'pricing' === Rates::range_full( 1, $sat, Util::add_days( $sat, 1 ) )[ $sat ]['source'], 'prezzo applicato dal pricing' );
Settings::update( array( 'pricing' => array( 'mode' => 'auto' ) ) );
$run = Engine::run( 'test' );
check( $run['applied'] > 300 && 0 === count( Engine::changes( Engine::compute() ) ), 'modalità automatica: applica tutto, poi niente da cambiare', $run );
// Una rilettura da Beds24 riporta indietro due prezzi: in automatico non aspettano nessun sì e tornano a posto da soli.
$all  = static fn() => Engine::changes( Engine::stored( Util::today(), Util::add_days( Util::today(), 365 ) ) );
$st   = Engine::stored( Util::today(), Util::add_days( Util::today(), 365 ) );
$two  = array_slice( array_keys( array_filter( $st, static fn( $r ) => ! $r['booked'] && ! $r['locked'] && $r['current'] > 0 ) ), 40, 2 );
$back = static fn( array $days ) => Rates::upsert_many( 1, array_fill_keys( $days, array( 'price' => 999.0 ) ), 'beds24' );
$drift = new ReflectionMethod( \CVM\Sync::class, 'note_drift' );
$drift->setAccessible( true );
$drift->invoke( null, array( $two[0] => array( 'price' => 999.0, 'min_stay' => $st[ $two[0] ]['min_stay'] ), $two[1] => array( 'price' => $st[ $two[1] ]['price'], 'min_stay' => $st[ $two[1] ]['min_stay'] ) ), Util::today() );
$lg = (string) wp_json_encode( \CVM\Log::query( 'warning', 'beds24', 1, 3 ), JSON_UNESCAPED_UNICODE );
check( str_contains( $lg, 'Beds24 ha prezzi diversi da quelli mandati' ) && str_contains( $lg, $two[0] ) && ! str_contains( $lg, $two[1] . ': mandato' ), 'prezzo che Beds24 restituisce diverso da quello mandato: scritto nel registro', substr( $lg, 0, 300 ) );
$back( $two );
check( 2 === count( $all() ) && array() === Engine::waiting( $all() ) && 2 === count( Engine::without_asking( $all() ) ), 'automatico: i prezzi tornati indietro non aspettano il tuo sì', count( $all() ) );
delete_transient( 'cvm_pricing_catchup' );
\CVM\Pricing\Module::catch_up();
check( 0 === count( $all() ), 'automatico: si rimettono a posto da soli, senza aspettare il mattino' );
$back( array( $two[0] ) );
\CVM\Pricing\Module::catch_up();
check( 1 === count( $all() ), 'riallineamento: al massimo una volta l\'ora' );
Settings::update( array( 'pricing' => array( 'mode' => 'suggest' ) ) );
delete_transient( 'cvm_pricing_catchup' );
\CVM\Pricing\Module::catch_up();
check( 1 === count( $all() ) && 1 === count( Engine::waiting( $all() ) ), 'se i prezzi li approvi tu, niente cambia da solo e la notte aspetta il tuo sì' );
Engine::apply();
delete_transient( 'cvm_pricing_catchup' );
Settings::update( array( 'pricing' => array( 'mode' => 'auto' ) ) );
// Regole cambiate con i prezzi in automatico: valgono subito, non al ricalcolo del mattino.
$save = new ReflectionMethod( \CVM\Admin\Admin::class, 'after_pricing_save' );
$save->setAccessible( true );
Settings::update( array( 'pricing' => array( 'base_price' => 117 ) ) );
[ $sok, $smsg ] = $save->invoke( null, array( 'pricing.base_price' ) );
check( $sok && 0 === count( $all() ) && str_contains( $smsg, 'aggiornati per' ), 'regole salvate in automatico: i prezzi nuovi partono subito', $smsg );
Settings::update( array( 'pricing' => array( 'mode' => 'suggest', 'base_price' => 121 ) ) );
[ $sok, $smsg ] = $save->invoke( null, array( 'pricing.base_price' ) );
check( $sok && count( $all() ) > 100 && 'Proposte ricalcolate.' === $smsg, 'regole salvate con approvazione: solo proposte, niente cambia da solo', array( count( $all() ), $smsg ) );
Settings::update( array( 'pricing' => array( 'mode' => 'auto', 'base_price' => 100 ) ) );
Engine::run( 'test' );
Settings::update( array( 'pricing' => array( 'mode' => 'auto', 'auto_ask_pct' => 5, 'base_price' => 130 ) ) );
$told = array();
add_action( 'cvm_prices', static function ( $n, $w ) use ( &$told ) { $told[] = array( $n, $w ); }, 10, 2 );
$run  = Engine::run( 'cron' );
$wait = Engine::changes( Engine::stored( Util::today(), Util::add_days( Util::today(), 365 ) ) );
check( count( $wait ) > 0 && ! array_filter( $wait, static fn( $r ) => $r['current'] > 0 && $r['price'] !== $r['current'] && abs( $r['price'] - $r['current'] ) / $r['current'] <= 0.05 ) && $told[0][1] === count( $wait ), 'automatica con soglia: le variazioni grandi aspettano il tuo sì', array( $run, count( $wait ), $told ) );
Settings::update( array( 'pricing' => array( 'auto_ask_pct' => 0, 'base_price' => 100 ) ) );
Settings::update( array( 'pricing' => array( 'mode' => 'off' ) ) );
check( 0 === Engine::run( 'test' )['computed'], 'pricing spento: nessun ricalcolo automatico' );
Settings::update( array( 'pricing' => array( 'mode' => 'suggest' ) ) );

// Una prenotazione nuova programma un ricalcolo.
wp_clear_scheduled_hook( \CVM\Pricing\Module::RECALC_HOOK );
do_action( 'cvm_booking_created', array( 'id' => 1 ) );
check( false !== wp_next_scheduled( \CVM\Pricing\Module::RECALC_HOOK ), 'nuova prenotazione: ricalcolo tra un minuto' );

/* ---------- Eventi da interfaccia ---------- */
wp_set_current_user( 0 );
check( 401 === rest( 'POST', '/cvm/v1/admin/pricing/compute' )->get_status(), 'azioni dei prezzi: anonimo rifiutato' );
wp_set_current_user( 1 );
$r  = rest( 'POST', '/cvm/v1/admin/pricing/events', array( 'name' => 'Mostra in Pinacoteca', 'start_date' => Util::add_days( $today, 50 ), 'end_date' => Util::add_days( $today, 49 ), 'category' => 'inesistente', 'impact' => '12,5', 'recurring' => true ) );
$id = (int) $r->get_data()['id'];
$e  = Events::find( $id );
check( 200 === $r->get_status() && 'confirmed' === $e['status'] && 'altro' === $e['category'] && 12.5 === $e['impact'] && $e['end_date'] === $e['start_date'] && $e['recurring'], 'evento inserito a mano: confermato, dati ripuliti', $e );
$r = rest( 'POST', "/cvm/v1/admin/pricing/events/{$id}/status", array( 'status' => 'rejected' ) );
check( 'rejected' === Events::find( $id )['status'] && 2 <= count( Events::find( $id )['history'] ), 'evento scartato, con la storia' );
check( 404 === rest( 'DELETE', '/cvm/v1/admin/pricing/events/999999' )->get_status() && 200 === rest( 'DELETE', "/cvm/v1/admin/pricing/events/{$id}" )->get_status() && null === Events::find( $id ), 'evento eliminato' );
$r = rest( 'POST', '/cvm/v1/admin/pricing/lock', array( 'from' => $d1, 'to' => $d1, 'locked' => false ) );
check( 200 === $r->get_status() && ! Rates::range_full( 1, $d1, Util::add_days( $d1, 1 ) )[ $d1 ]['locked'], 'sblocco di un giorno' );

/* ---------- Radar con Claude finto ---------- */
Secrets::set( 'anthropic_api_key', 'sk-ant-test-0123456789abcdefghij' );
$GLOBALS['claude_calls']     = array();
$GLOBALS['claude_responses'] = array();
add_filter(
	'cvm_anthropic_transport',
	static fn() => static function ( string $url, array $headers, string $body, int $timeout ): array {
		$GLOBALS['claude_calls'][] = array( 'url' => $url, 'headers' => $headers, 'body' => json_decode( $body, true ) );
		$next = array_shift( $GLOBALS['claude_responses'] );
		return array( 'status' => 200, 'body' => wp_json_encode( $next ) );
	}
);
$y          = (int) substr( $today, 0, 4 ) + 1;
$bocelli    = array( 'name' => 'Teatro del Silenzio – Andrea Bocelli', 'start_date' => "{$y}-07-22", 'end_date' => "{$y}-07-24", 'location' => 'Lajatico', 'distance_km' => 30, 'category' => 'concerto', 'audience' => 'huge', 'confidence' => 0.95, 'source_url' => 'https://www.teatrodelsilenzio.it/', 'notes' => 'Concerti all\'aperto.' );
$ad1398     = array( 'name' => 'Volterra AD 1398', 'start_date' => "{$y}-08-16", 'end_date' => "{$y}-08-17", 'location' => 'Volterra', 'distance_km' => 0, 'category' => 'rievocazione', 'audience' => 'medium', 'confidence' => 0.7, 'source_url' => 'https://example.org/ad1398', 'notes' => '' );
Events::create( array( 'name' => 'Festa di San Giusto', 'start_date' => "{$y}-06-05", 'end_date' => "{$y}-06-05", 'category' => 'sagra', 'status' => 'confirmed', 'source' => 'manual' ) );
$GLOBALS['claude_responses'] = array(
	array(
		'stop_reason' => 'pause_turn',
		'content'     => array( array( 'type' => 'text', 'text' => 'Cerco gli eventi…' ), array( 'type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => array( 'query' => 'eventi Volterra' ) ) ),
		'usage'       => array( 'input_tokens' => 1000, 'output_tokens' => 50, 'server_tool_use' => array( 'web_search_requests' => 3 ) ),
	),
	array(
		'stop_reason' => 'end_turn',
		'content'     => array(
			array( 'type' => 'text', 'text' => "Ecco gli eventi.\n<json>" . wp_json_encode( array( $bocelli, $ad1398, array( 'name' => 'Festa di S. Giusto', 'start_date' => "{$y}-06-05", 'end_date' => "{$y}-06-05", 'category' => 'sagra' ), array( 'name' => 'Senza data', 'start_date' => 'presto' ), array( 'name' => 'Vecchio', 'start_date' => '2020-01-01' ) ) ) . '</json>' ),
		),
		'usage'       => array( 'input_tokens' => 3000, 'output_tokens' => 800, 'server_tool_use' => array( 'web_search_requests' => 4 ) ),
	),
);
$sum = Radar::scan( 'test' );
check( $sum['ok'] && 5 === $sum['found'] && 2 === $sum['added'] && 3 === $sum['skipped'], 'radar: 2 eventi nuovi, doppione, senza data e passato scartati', $sum );
$first = $GLOBALS['claude_calls'][0];
$tool  = $first['body']['tools'][0] ?? array();
check( 'web_search_20250305' === ( $tool['type'] ?? '' ) && 'Volterra' === ( $tool['user_location']['city'] ?? '' ) && 'sk-ant-test-0123456789abcdefghij' === $first['headers']['x-api-key'] && '2023-06-01' === $first['headers']['anthropic-version'], 'richiesta ad Anthropic con ricerca web e intestazioni giuste', $tool );
check( str_contains( $first['body']['messages'][0]['content'], 'Volterra AD 1398' ) && str_contains( $first['body']['messages'][0]['content'], 'Festa di San Giusto' ), 'nel testo: eventi da tenere d\'occhio e quelli già noti' );
check( 2 === count( $GLOBALS['claude_calls'] ) && 'assistant' === ( end( $GLOBALS['claude_calls'] )['body']['messages'][1]['role'] ?? '' ), 'ricerca lunga in pausa: ripresa rimandando la risposta' );
$found = Events::find_similar( 'Teatro del Silenzio', "{$y}-07-22" );
check( $found && 'proposed' === $found['status'] && 48.0 === $found['impact'] && 2 === (int) $found['min_stay'] && 'huge' === $found['audience'], 'Bocelli: da approvare, +48% (concerto 40 × pubblico 2 × 30 km 0,6)', $found );
$ad = Events::find_similar( 'Volterra AD 1398', "{$y}-08-16" );
check( $ad && 20.0 === $ad['impact'], 'Volterra AD 1398: +20%', $ad );
$u = Radar::usage();
check( 1 === $u['scans'] && 7 === $u['searches'] && 4850 === $u['input'] + $u['output'], 'consumo del mese registrato', $u );

// Seconda scansione: Bocelli con date nuove, AD 1398 scartato prima.
Events::update( (int) $ad['id'], array( 'status' => 'rejected' ) );
$bocelli2                    = array( 'start_date' => "{$y}-07-23", 'end_date' => "{$y}-07-25" ) + $bocelli;
$GLOBALS['claude_responses'] = array(
	array(
		'stop_reason' => 'end_turn',
		'content'     => array( array( 'type' => 'text', 'text' => "```json\n" . wp_json_encode( array( $bocelli2, $ad1398 ) ) . "\n```" ) ),
		'usage'       => array( 'input_tokens' => 10, 'output_tokens' => 10 ),
	),
);
$sum = Radar::scan( 'test' );
$found = Events::find( (int) $found['id'] );
check( 1 === $sum['updated'] && 0 === $sum['added'] && "{$y}-07-23" === $found['start_date'] && str_contains( wp_json_encode( $found['history'] ), 'Date aggiornate' ), 'date cambiate: aggiornate con la storia; scartati non riproposti', $sum );

// Approvazione automatica.
Settings::update( array( 'pricing' => array( 'radar_auto' => true ) ) );
$GLOBALS['claude_responses'] = array(
	array(
		'stop_reason' => 'end_turn',
		'content'     => array( array( 'type' => 'text', 'text' => wp_json_encode( array( array( 'name' => 'Palio di Siena', 'start_date' => "{$y}-08-16", 'end_date' => "{$y}-08-16", 'distance_km' => 55, 'category' => 'festival', 'audience' => 'huge', 'confidence' => 0.9, 'source_url' => 'https://www.ilpalio.org/' ), array( 'name' => 'Sagra incerta', 'start_date' => "{$y}-09-10", 'category' => 'sagra', 'confidence' => 0.5 ) ) ) ) ),
	),
);
$sum   = Radar::scan( 'test' );
$palio = Events::find_similar( 'Palio di Siena', "{$y}-08-16" );
$sagra = Events::find_similar( 'Sagra incerta', "{$y}-09-10" );
check( 'confirmed' === $palio['status'] && 'proposed' === $sagra['status'] && 14.0 === $palio['impact'], 'approvazione automatica solo con fonte e affidabilità alte (Palio +14%)', array( $palio['status'], $sagra['status'], $palio['impact'] ) );
Settings::update( array( 'pricing' => array( 'radar_auto' => false, 'radar_max_scans' => 3 ) ) );
check( false === Radar::scan( 'cron' )['ok'] && str_contains( (string) Radar::state()['error'], 'Limite' ), 'tetto di scansioni al mese rispettato' );
check( array() === Radar::parse( 'niente json qui' ) && 1 === count( Radar::parse( '{"events":[{"name":"x"}]}' ) ), 'lettura robusta della risposta' );
Settings::update( array( 'pricing' => array( 'radar_max_scans' => 50 ) ) );

// Due edizioni con lo stesso nome nella stessa scansione restano due eventi, anche alla scansione dopo.
$prov  = array( 'name' => 'Corsa dei Ceri – Prima', 'start_date' => "{$y}-04-02", 'end_date' => "{$y}-04-02", 'category' => 'rievocazione', 'confidence' => 0.6 );
$assu  = array( 'name' => 'Corsa dei Ceri – Seconda', 'start_date' => "{$y}-05-10", 'end_date' => "{$y}-05-10", 'category' => 'rievocazione', 'confidence' => 0.6 );
$one   = Radar::store( array( $prov, $assu ) );
$two   = Radar::store( array( $prov, $assu ) );
check( 2 === $one['added'] && 0 === $one['updated'] && 0 === $two['added'] && 0 === $two['updated'], 'due edizioni ravvicinate restano due eventi', array( $one, $two ) );

/* ---------- Disponibilità da Beds24 (non da numAvail) ---------- */
$urls = array();
$fake = static function ( $pre, $args, $url ) use ( &$urls ) {
	$urls[] = $url;
	$body   = str_contains( $url, '/availability' )
		? array( 'success' => true, 'data' => array( array( 'roomId' => 777, 'availability' => array( '2030-01-01' => true, '2030-01-02' => false ) ) ) )
		: array( 'success' => true, 'data' => array( array( 'roomId' => 777, 'calendar' => array( array( 'from' => '2030-01-01', 'to' => '2030-01-03', 'price1' => 100, 'numAvail' => 0 ) ) ) ), 'token' => 't', 'expiresIn' => 86400 );
	return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $fake, 10, 3 );
Secrets::set( 'beds24_refresh_token', 'finto' );
$old_room = Settings::get( 'beds24.room_id' );
Settings::update( array( 'beds24' => array( 'simulation' => false, 'room_id' => '777' ) ) );
$fr = Beds24Adapter::make()->fetch_rates( '2030-01-01', '2030-01-03' );
Settings::update( array( 'beds24' => array( 'simulation' => true, 'room_id' => $old_room ) ) );
remove_filter( 'pre_http_request', $fake, 10 );
check( true === ( $fr['2030-01-01']['available'] ?? 0 ) && false === ( $fr['2030-01-02']['available'] ?? 0 ) && array_key_exists( '2030-01-03', $fr ) && null === $fr['2030-01-03']['available'], 'disponibilità vera di Beds24 anche con numAvail 0', array( $fr, $urls ) );

/* ---------- Apprendimento ---------- */
$past_start = Util::add_days( $today, -60 );
$past_end   = Util::add_days( $today, -59 );
$pe         = Events::create( array( 'name' => 'Festival passato 2026', 'start_date' => $past_start, 'end_date' => $past_end, 'category' => 'festival', 'impact' => 20, 'status' => 'confirmed', 'source' => 'manual', 'recurring' => true ) );
// Notti dell'evento vendute a 200, intorno metà notti vendute a 100.
Bookings::upsert( array( 'uid' => 'test:ev', 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => $past_start, 'departure' => Util::add_days( $past_end, 1 ), 'last_name' => 'Evento', 'total' => 400 ) );
for ( $i = 0; $i < 10; $i++ ) {
	$a = Util::add_days( $past_start, -26 + $i * 2 );
	Bookings::upsert( array( 'uid' => 'test:b' . $i, 'source' => 'manual', 'channel' => 'airbnb', 'status' => 'confirmed', 'arrival' => $a, 'departure' => Util::add_days( $a, 1 ), 'last_name' => 'Base', 'total' => 100 ) );
}
$learn = Learning::run();
$pe2   = Events::find( $pe );
$obs   = null === $pe2['observed_impact'] ? null : (float) $pe2['observed_impact'];
check( null !== $obs && $obs > 100 && null !== $pe2['observed_at'], 'evento passato misurato: ricavo per notte molto sopra la norma', array( $obs, $learn ) );
$next = Events::find_similar( 'Festival passato', Util::add_days( $past_start, 364 ) );
check( $next && 'proposed' === $next['status'] && 'recurring' === $next['source'] && abs( $next['impact'] - round( 0.7 * 20 + 0.3 * $obs, 1 ) ) < 0.11 && str_contains( (string) $next['name'], (string) ( (int) substr( $past_start, 0, 4 ) + 1 ) ), 'ricorrente: riproposto l\'anno dopo con la stima corretta (70/30)', $next );
check( array() === Learning::run(), 'un evento si misura una volta sola' );
$empty = Events::create( array( 'name' => 'Evento senza dati', 'start_date' => Util::add_days( $today, -200 ), 'end_date' => Util::add_days( $today, -200 ), 'category' => 'fiera', 'status' => 'confirmed', 'source' => 'manual' ) );
Learning::run();
$em = Events::find( $empty );
check( null === $em['observed_impact'] && null !== $em['observed_at'], 'senza dati di confronto: misurato senza cambiare la stima' );

/* ---------- Verifica Beds24: prezzi dei portali ---------- */
Publisher::resync();
$v  = rest( 'POST', '/cvm/v1/admin/beds24/verify', array( 'write' => false ) )->get_data()['verify'] ?? array();
$by = array_column( $v['checks'] ?? array(), 'status', 'id' );
check( 'ok' === ( $by['channel_prices'] ?? '' ), 'verifica: prezzi giornalieri dei portali pieni', $v['checks'] ?? null );

/* ---------- Schermate ---------- */
Settings::update( array( 'pricing' => array( 'dow_wed' => 5 ) ) );
Engine::compute();
set_error_handler(
	static function ( $no, $str, $file, $line ) {
		throw new ErrorException( $str, 0, $no, $file, $line );
	}
);
foreach ( array_keys( \CVM\Admin\PricingPage::TABS ) as $tab ) {
	$_GET = array( 'page' => 'cvm-pricing', 'tab' => $tab, 'month' => substr( $gap, 0, 7 ) );
	try {
		ob_start();
		\CVM\Admin\PricingPage::render();
		$html = ob_get_clean();
		check( strlen( $html ) > 800 && str_contains( $html, 'nav-tab-active' ), "scheda Prezzi → {$tab} senza avvisi PHP" );
		if ( 'proposte' === $tab ) {
			check( str_contains( $html, '<svg' ) && str_contains( $html, 'Notti isolate' ) && str_contains( $html, 'data-cvm-day' ), 'proposte: grafico, motivi e giorni da applicare' );
		}
		if ( 'eventi' === $tab ) {
			check( str_contains( $html, 'Teatro del Silenzio' ) && str_contains( $html, 'Approva' ) && str_contains( $html, 'Festival passato' ), 'eventi: da approvare e passati' );
		}
	} catch ( \Throwable $e ) {
		ob_end_clean();
		check( false, "scheda Prezzi → {$tab} senza avvisi PHP", $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}
restore_error_handler();
$_GET = array();

// Riporta il sito di prova alla simulazione normale.
$wpdb->query( 'DELETE FROM ' . Bookings::table() . " WHERE uid LIKE 'test:%'" );
\CVM\Sync::reset_initialized( 'beds24' );
\CVM\Sync::run( 'test', true );

echo "\n{$GLOBALS['cvm_passed']} superati, {$GLOBALS['cvm_failed']} falliti\n";
exit( $GLOBALS['cvm_failed'] > 0 ? 1 : 0 );
