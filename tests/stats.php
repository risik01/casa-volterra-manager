<?php
/** Statistiche: import da Smoobu, conti, pagina. Uso: php tests/stats.php /percorso/wp-load.php */
$_SERVER['HTTP_HOST'] = 'localhost:8088';
require $argv[1];
use CVM\Admin\StatsPage;
use CVM\Import\SmoobuClient;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Stats\{Money, Report};

$n = array( 0, 0 );
function check( bool $ok, string $t, $x = null ): void {
	global $n;
	++$n[ $ok ? 0 : 1 ];
	echo ( $ok ? 'ok - ' : 'NOT OK - ' ) . $t . ( $ok || null === $x ? '' : ' :: ' . wp_json_encode( $x ) ) . "\n";
}
global $wpdb;
wp_set_current_user( 1 );
CVM\Installer::maybe_upgrade();
Money::create_table();
foreach ( array( Bookings::table(), Money::table(), CVM\Checkin\History::table(), CVM\Checkin\Store::table() ) as $t ) {
	$wpdb->query( "DELETE FROM {$t}" );
}
Settings::update( array( 'smoobu' => array( 'apartment_id' => '' ), 'channels' => array( 'booking' => array( 'commission' => 15 ), 'airbnb' => array( 'commission' => 0 ), 'vrbo' => array( 'commission' => 0 ) ), 'stats' => array( 'cleaning_cost' => 0 ) ) );
$el   = static fn( string $t, float $a, $in = null ) => array( 'id' => wp_rand(), 'type' => $t, 'name' => $t, 'amount' => $a, 'priceIncludedInId' => $in );
$mk   = static fn( int $id, string $in, string $out, string $ch, float $p, string $who, array $e = array(), string $type = 'reservation' ) => array( 'id' => $id, 'type' => $type, 'arrival' => $in, 'departure' => $out, 'guest-name' => $who, 'channel' => array( 'name' => $ch ), 'price' => $p, 'adults' => 2, 'children' => 1, 'language' => 'de', 'created-at' => '2023-12-01 10:00', 'is-blocked-booking' => false, 'priceElements' => $e );
$list = array(
	$mk( 1, '2024-03-10', '2024-03-13', 'Airbnb', 340, 'Anna Rossi', array( $el( 'basePrice', 300 ), $el( 'cleaningFee', 40 ), $el( 'addon', 99, 5 ) ) ),
	$mk( 2, '2024-05-30', '2024-06-02', 'Booking.com', 200, 'Karl Weiss' ),
	$mk( 3, '2024-07-01', '2024-07-03', 'Booking.com', 500, 'Via Via', array(), 'cancellation' ),
	$mk( 4, '2025-03-10', '2025-03-12', 'HomeAway', 250, 'Anna Rossi', array( $el( 'basePrice', 250 ), $el( 'coupon', -20 ) ) ),
	$mk( 5, '2024-08-01', '2024-08-03', 'Blocked channel', 0, 'Io' ),
);
$one  = array( 1 => array( 'commission-included' => 51.5, 'city-tax' => null ), 4 => array( 'commission-included' => null ) );
$log  = array();
$cl   = new SmoobuClient( 'https://login.smoobu.com', 'K', 'S', static function ( $m, $u ) use ( $list, $one, &$log ) {
	$log[] = $u;
	if ( preg_match( '~/api/reservations/(\d+)~', $u, $x ) ) {
		return 2 === (int) $x[1] ? array( 'status' => 404, 'body' => '{"detail":"no"}' ) : array( 'status' => 200, 'body' => wp_json_encode( $one[ (int) $x[1] ] ?? array() ) );
	}
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'page_count' => 1, 'bookings' => $list ) ) );
} );
$s = Money::start( $cl );
check( 5 === $s['read'] && 3 === $s['left'] && str_contains( $log[0], 'includePriceElements=true' ), 'import: legge tutto, restano tre dettagli', $s );
check( 0 === Money::next( $cl ) && '' !== get_option( 'cvm_stats_imported', '' ), 'import: dettagli letti, una prenotazione sparita non lo blocca' );
$m = Money::all();
check( 40.0 === (float) $m['smoobu:1']['cleaning'] && 300.0 === (float) $m['smoobu:1']['base'] && null === $m['smoobu:1']['extras'] && 51.5 === (float) $m['smoobu:1']['commission'] && -20.0 === (float) $m['smoobu:4']['discount'], 'import: pulizie, sconto e commissione al posto giusto, voci comprese non contate due volte', $m );
Money::put( 'smoobu:1', array( 'cleaning' => null, 'commission' => null ) );
check( 40.0 === (float) Money::all()['smoobu:1']['cleaning'], 'un valore che non arriva più non cancella quello salvato' );

$wpdb->insert( CVM\Checkin\History::table(), array( 'code' => 'A', 'arrival' => '2024-03-10', 'channel' => 'Airbnb', 'paying' => 2, 'exempt' => 1, 'nights' => 3, 'amount' => 9 ) );
$wpdb->insert( CVM\Checkin\History::table(), array( 'code' => 'B', 'arrival' => '2024-04-01', 'channel' => 'Booking.com', 'name' => 'Senza', 'paying' => 1, 'exempt' => 0, 'nights' => 2, 'amount' => 3 ) );
// Lo stesso soggiorno su Beds24: conta una volta sola, con le pulizie lette da Smoobu.
$tw = Bookings::upsert( array( 'uid' => 'beds24:9', 'source' => 'beds24', 'channel' => 'airbnb', 'status' => 'confirmed', 'arrival' => '2024-03-10', 'departure' => '2024-03-13', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'adults' => 2, 'children' => 1, 'total' => 340 ) );
CVM\Checkin\Store::put( $tw['id'], array( 'status' => 'submitted', 'tax_paid' => 12, 'tax_refunded' => 2, 'summary' => wp_json_encode( array( 'paying' => 2, 'nights' => 3, 'exempt' => array( 'child' => 1 ) ) ) ) );
Report::reset();
$d = Report::data();
check( 3 === count( $d['stays'] ) && 1 === count( $d['cancelled'] ) && 1 === count( $d['orphans'] ), 'niente doppioni tra Smoobu e Beds24, blocchi fuori', array( count( $d['stays'] ), $d['cancelled'], $d['orphans'] ) );
$a = Report::pick( $d['stays'], '2024', 'airbnb' )[0];
check( 40.0 === $a['cleaning'] && 51.5 === $a['commission'] && 'vera' === $a['how'] && 288.5 === $a['net'] && 10.0 === $a['tax'] && 6 === $a['taxed'], 'una riga: pulizie, commissione vera, tassa senza rimborsi', $a );
$b = Report::pick( $d['stays'], '2024', 'booking' )[0];
check( 30.0 === $b['commission'] && 'stima' === $b['how'], 'commissione stimata con la percentuale del canale', $b );
$y = Report::sum( Report::pick( $d['stays'], '2024' ), Report::pick( $d['orphans'], '2024' ), 1 );
check( 540.0 === $y['gross'] && 81.5 === $y['commission'] && 458.5 === $y['net'] && 13.0 === $y['tax'] && 6.0 === $y['nights'] && round( 500 / 6, 2 ) === $y['adr'] && 1 === $y['estimated'], 'totali del 2024', $y );
$sl = Report::slept();
check( 2 === $sl['2024-05'] && 1 === $sl['2024-06'], 'notti contate nel mese in cui si dorme', $sl );
check( 2 === ( Report::returning()[0]['times'] ?? 0 ), 'ospite tornato riconosciuto' );
$page = static function ( array $g ): string {
	$_GET = array( 'page' => 'cvm-stats' ) + $g;
	Report::reset();
	ob_start();
	StatsPage::render();
	return (string) ob_get_clean();
};
$h = $page( array( 'anno' => '2024' ) );
check( str_contains( $h, '€ 540' ) && str_contains( $h, 'Booking.com' ) && str_contains( $h, 'Anna Rossi' ) && ! str_contains( $h, 'Via Via' ) && 24 === substr_count( $h, 'cvm-st-col"' ), 'pagina del 2024', substr_count( $h, 'cvm-st-col"' ) );
$h = $page( array( 'anno' => '2025', 'portale' => 'vrbo' ) );
check( str_contains( $h, 'la commissione non si conosce' ) && str_contains( $h, 'sul 2024' ) === false, 'commissione sconosciuta: lo dice', null );
check( str_contains( $page( array( 'anno' => 'tutto' ) ), '€ 790' ) && str_contains( $page( array( 'anno' => '<x>', 'portale' => '"x' ) ), 'cvm-stats' ), 'tutti gli anni, filtri sbagliati ignorati' );
$zero = Bookings::upsert( array( 'uid' => 'beds24:vr', 'source' => 'beds24', 'channel' => 'vrbo', 'status' => 'confirmed', 'arrival' => '2024-11-01', 'departure' => '2024-11-04', 'first_name' => 'Zoe', 'total' => 0 ) );
$h = $page( array( 'anno' => '2024' ) );
check( str_contains( $h, 'Importi da completare: 1' ) && str_contains( $h, 'Prenotazioni senza importo: 1' ) && str_contains( $h, '€ 83,33' ) || str_contains( $h, '€ 83.33' ), 'senza prezzo: lo dice e il prezzo medio non cala' );
check( 1 === Money::by_hand( array( 'beds24:vr' => array( 'gross' => '1.220,97', 'commission' => '232.88', 'cleaning' => '', 'guests' => '2' ), 'finta:1' => array( 'gross' => '5' ), 'smoobu:1' => array( 'gross' => 'x' ) ) ), 'importi a mano: solo quelli validi' );
Report::reset();
$z = Report::pick( Report::data()['stays'], '2024-11' )[0];
check( 1220.97 === $z['gross'] && 232.88 === $z['commission'] && 988.09 === $z['net'] && 2 === $z['guests'] && 'vera' === $z['how'], 'importi a mano nei conti', $z );
Bookings::upsert( array( 'uid' => 'smoobu:vr', 'source' => 'smoobu', 'channel' => 'vrbo', 'status' => 'confirmed', 'arrival' => '2024-11-01', 'departure' => '2024-11-04', 'first_name' => 'Zoe', 'total' => 0 ) );
Money::put( 'smoobu:vr', array( 'elements' => '[]' ) );
Report::reset();
check( 1220.97 === Report::pick( Report::data()['stays'], '2024-11' )[0]['gross'], 'importo a mano trovato anche con la copia di Smoobu' );
$gx = Bookings::upsert( array( 'uid' => 'beds24:gx', 'source' => 'beds24', 'channel' => 'booking', 'channel_ref' => '1000000001', 'status' => 'confirmed', 'arrival' => '2024-12-01', 'departure' => '2024-12-03', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'total' => 200, 'raw' => array( 'infoItems' => array( array( 'code' => 'BOOKINGCOMFLAG', 'text' => 'Genius booker' ) ) ) ) );
Report::reset();
$g = Report::of( $gx['id'] );
check( true === $g['genius'] && null === Report::pick( Report::data()['stays'], '2024', 'airbnb' )[0]['genius'] && array( '2024-03-10' ) === Report::before( $g ), 'Genius da Beds24 e volte precedenti', $g );
use CVM\Stats\Portal;
$b24 = static fn( array $x ) => Portal::from_beds24( (string) wp_json_encode( $x ) );
check( null === $b24( array() )['genius'] && null === $b24( array( 'infoItems' => array( array( 'code' => 'PAID', 'text' => '' ) ) ) )['genius'] && 0 === $b24( array( 'infoItems' => array( array( 'code' => 'BOOKINGCOMBANKTRANS', 'text' => 'x' ) ) ) )['genius'], 'Genius: non si sa, no' );
check( array( 'genius' => null, 'pct' => null, 'refundable' => null, 'rate' => '11111111' ) == $b24( array( 'rateDescription' => "2026-12-31 Rate (11111111) EUR 100.00", 'apiMessage' => 'Imported booking summary' ) ) && 0 === $b24( array( 'rateDescription' => 'Non-refundable (11111111) genius 15%' ) )['refundable'], 'tariffa da Beds24' );
$two = Bookings::upsert( array( 'uid' => 'beds24:g2', 'source' => 'beds24', 'channel' => 'booking', 'channel_ref' => '1000000002', 'status' => 'confirmed', 'arrival' => '2024-12-10', 'departure' => '2024-12-12', 'first_name' => 'Leo', 'last_name' => 'Blu', 'total' => 170, 'raw' => array( 'rateDescription' => '2024-12-10 Rate (11111111) EUR 85' ) ) );
Bookings::upsert( array( 'uid' => 'beds24:gx', 'source' => 'beds24', 'channel' => 'booking', 'channel_ref' => '1000000001', 'status' => 'confirmed', 'arrival' => '2024-12-01', 'departure' => '2024-12-03', 'first_name' => 'Anna', 'last_name' => 'Rossi', 'total' => 200, 'raw' => array( 'rateDescription' => '2024-12-01 Rate (11111111) EUR 100' ) ) );
$fp = Portal::rows( "1000000001; 20%; 30,50; non rimborsabile\n9999999999;sì;3\n\nciao" );
Report::reset();
$g = Report::of( $gx['id'] );
check( 1 === $fp['ok'] && array( '9999999999' ) === $fp['unknown'] && true === $g['genius'] && 20 === $g['pct'] && false === $g['refund'] && 30.5 === $g['commission'] && 'vera' === $g['how'], 'righe copiate da Booking', array( $fp, $g ) );
check( false === Report::of( $two['id'] )['refund'] && null === Report::of( $two['id'] )['genius'], 'il numero di tariffa imparato vale per le altre' );
$h = $page( array( 'anno' => '2024' ) );
check( str_contains( $h, 'Booking: sconto Genius' ) && str_contains( $h, '€ 50,00' ) || str_contains( $h, '€ 50.00' ), 'quanto è costato Genius: 20% su 200 fa 50' );
$dep  = CVM\Util::add_days( CVM\Util::today(), 3 );
$fut  = Bookings::upsert( array( 'uid' => 'beds24:fu', 'source' => 'beds24', 'channel' => 'booking', 'channel_ref' => '1000000003', 'status' => 'confirmed', 'arrival' => CVM\Util::add_days( $dep, -2 ), 'departure' => $dep, 'first_name' => 'Ospite', 'last_name' => 'Prova', 'total' => 160 ) );
$fb   = Bookings::find( $fut['id'] );
$box  = "Info su Ospite Prova\nInfo da Booking.com sull’ospite\n\n* L’ospite ha creato un account su Booking.com nel 2022\n* L'ospite ha completato 6-10 soggiorni\n* L'ospite non è mai stato segnalato per cattiva condotta\n\nQuesta prenotazione\n* Mostra numero di telefono\n";
$full = "Numero prenotazione\n\n1000000003\n\nCommissione e costi:\n\n€ 31,20 \nData\tPrezzo\tPrezzo a notte\n03 - 04 gennaio\t\nFlessibile, Mobile(App) Rate (Flessibile -10%), sconto Pricing Dinamico Genius del 11%\n\t€ 80,00\nSubtotale\t€ 160,00\nConversazione con l'ospite\nCommissione e costi: € 1,00 non rimborsabile\n";
check( 'altra' === Portal::paste( $fb, str_replace( '1000000003', '1111111111', $full ) ) && 'vuota' === Portal::paste( $fb, 'ciao' ), 'pagina di un altro o vuota: non salva' );
check( 'ok' === Portal::paste( $fb, $box ) && 3 === count( Report::of( $fut['id'] )['profile'] ) && CVM\Util::add_days( $dep, 10 ) === Report::of( $fut['id'] )['profile_until'], 'solo il riquadro', Report::of( $fut['id'] ) );
check( 'ok' === Portal::paste( $fb, $full . $box ), 'pagina intera' );
$g = Report::of( $fut['id'] );
check( true === $g['genius'] && 11 === $g['pct'] && true === $g['refund'] && 31.2 === $g['commission'], 'pagina intera: tariffa, sconto, commissione; i messaggi non contano', $g );
Settings::update( array( 'stats' => array( 'booking_id' => '1234567' ) ) );
ob_start();
StatsPage::guest_card( $fb );
$k = (string) ob_get_clean();
check( str_contains( $k, 'hotel_id=1234567' ) && str_contains( $k, 'Ha completato 6-10 soggiorni' ) && str_contains( $k, 'prima volta' ) && str_contains( $k, 'Rimbors' ), 'riquadro Chi è', $k );
$tg = Report::tag( array( 'id' => $fut['id'], 'status' => 'confirmed' ) );
check( 'Genius −11%' === $tg['genius'] && 'past' === $tg['kind'] && '' !== $tg['paid'], 'etichetta: pagato, Genius, rimborso scaduto a pochi giorni', $tg );
check( 'Non rimborsabile' === Report::tag( array( 'id' => $gx['id'], 'status' => 'confirmed' ) )['refund'], 'etichetta: non rimborsabile' );
$wpdb->query( 'UPDATE ' . Money::table() . " SET profile_until = '2020-01-01' WHERE uid = 'beds24:fu'" );
Report::reset();
$hid = Report::of( $fut['id'] )['profile'];
check( false !== has_action( 'cvm_daily', array( Portal::class, 'forget' ) ), 'scadenza controllata ogni giorno' );
Portal::forget();
$row = Money::all()['beds24:fu'];
check( array() === $hid && null === $row['profile'] && null === $row['profile_until'] && 11 === (int) $row['genius_pct'] && 31.2 === (float) $row['portal_commission'], 'profilo scaduto: via solo quello', $row );
Settings::update( array( 'stats' => array( 'booking_id' => '' ) ) );
$sm = array( 'uid' => 'smoobu:cx', 'source' => 'smoobu', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => '2024-12-20', 'departure' => '2024-12-22', 'first_name' => 'Ugo', 'last_name' => 'Prova', 'total' => 100 );
$cx = Bookings::upsert( $sm );
check( Bookings::mark_cancelled( $cx['id'], true ) && 'cancelled' === Bookings::upsert( $sm )['after']['status'], 'segnata cancellata: Smoobu non la rimette confermata' );
Report::reset();
check( null === Report::of( $cx['id'] ) && Bookings::mark_cancelled( $cx['id'], false ) && 'confirmed' === Bookings::upsert( $sm )['after']['status'], 'fuori dalle statistiche, e si torna indietro' );
check( ! Bookings::mark_cancelled( $fut['id'], true ), 'le prenotazioni future o di Beds24 non si toccano' );
delete_option( 'cvm_cancelled_by_hand' );
$c = StatsPage::csv_text( array( array( 'name' => '=1+1' ) + $a ) );
check( str_contains( $c, "'=1+1" ) && str_contains( $c, '340,00;40,00' ), 'file per Excel', $c );
foreach ( array( Bookings::table(), Money::table(), CVM\Checkin\History::table(), CVM\Checkin\Store::table() ) as $t ) {
	$wpdb->query( "DELETE FROM {$t}" );
}
delete_option( 'cvm_stats_imported' );
echo "{$n[0]} superati, {$n[1]} falliti\n";
