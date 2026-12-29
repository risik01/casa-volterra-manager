<?php
/** Test di ospiti, recensioni, offerte e garanzia di prezzo. Uso: php tests/guests.php /percorso/di/wp-load.php (dopo integration.php) */
require $argv[1];
use CVM\Direct\Guard;
use CVM\Direct\Quote;
use CVM\Guests\Importer;
use CVM\Guests\Offers;
use CVM\Guests\Page;
use CVM\Guests\Reviews;
use CVM\Guests\Store;
use CVM\Repo\Bookings;
use CVM\Repo\Rates;
use CVM\Settings;
use CVM\Util;

$GLOBALS['p'] = 0;
$GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
global $wpdb;
wp_set_current_user( 1 );
$keep = get_option( 'cvm_settings' );
foreach ( array( 'guests', 'guest_stays', 'reviews', 'offers', 'offer_sends' ) as $t ) {
	$wpdb->query( 'DELETE FROM ' . Store::table( $t ) );
}
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$GLOBALS['mails'] = array();
add_filter( 'pre_wp_mail', static function ( $x, $a ) { $GLOBALS['mails'][] = $a; return true; }, 10, 2 );

/* Garanzia di prezzo */
$from = Util::add_days( Util::today(), 40 );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Rates::table() . ' WHERE day >= %s', Util::today() ) );
for ( $i = 0; $i < 400; $i++ ) {
	$wpdb->insert( Rates::table(), array( 'unit_id' => 1, 'day' => Util::add_days( Util::today(), $i ), 'price' => 100, 'min_stay' => 2, 'available' => 1, 'source' => 'manual', 'updated_at' => Util::now_mysql() ) );
}
$base = array( 'direct' => array( 'guard' => true, 'guard_margin' => 5, 'discount_pct' => 5, 'cleaning_fee' => 50, 'extra_guest_from' => 2, 'extra_guest_fee' => 15, 'extra_guest_unit' => 'eur', 'weekly_discount_pct' => 0, 'monthly_discount_pct' => 0, 'promos' => array( array( 'code' => 'TORNA10', 'type' => 'percent', 'value' => 10, 'min_nights' => 0, 'valid_until' => '', 'max_uses' => 0, 'active' => true ) ), 'arrival_days' => array( '0', '1', '2', '3', '4', '5', '6' ), 'departure_days' => array( '0', '1', '2', '3', '4', '5', '6' ), 'min_advance_days' => 0 ), 'property' => array( 'max_guests' => 4 ), 'modules' => array( 'guests' => true, 'direct' => true, 'checkin' => true ), 'guard' => array( 'airbnb_on' => true, 'airbnb_cleaning' => 40, 'airbnb_extra' => 15, 'airbnb_d3' => 5, 'airbnb_d5' => 10, 'airbnb_d7' => 18, 'airbnb_last_days' => 5, 'airbnb_last' => 10, 'booking_on' => false, 'vrbo_on' => false ) );
Settings::update( $base );
Settings::update( array( 'channels' => array( 'airbnb' => array( 'own_price' => false ) ) ) );
$ask = static fn( int $n, int $g, string $promo = '' ) => Quote::calculate( Quote::input( array( 'arrival' => $from, 'departure' => Util::add_days( $from, $n ), 'adults' => $g, 'promo' => $promo ) ), 'it' );
$q   = $ask( 7, 2 );
check( $q['ok'] && abs( Guard::portals( array_fill( 0, 7, 100.0 ), $from, 2 )['airbnb'] - 614 ) < 0.01, 'totale Airbnb: notti, sconto settimana, pulizie', array( $q['errors'], Guard::portals( array_fill( 0, 7, 100.0 ), $from, 2 ) ) );
check( 583.0 === $q['total'], '7 notti: il sito scende sotto Airbnb di almeno il 5%', $q['lines'] );
check( abs( Guard::portals( array_fill( 0, 3, 100.0 ), Util::add_days( Util::today(), 2 ), 4 )['airbnb'] - ( ( 300 + 90 ) * 0.95 * 0.9 + 40 ) ) < 0.01, 'supplementi e ultimo minuto' );
check( $ask( 7, 2, 'TORNA10' )['total'] < 583 - 60, 'il codice sconto si toglie in più', $ask( 7, 2, 'TORNA10' )['lines'] );
$c = Guard::check();
check( $c['checked'] > 60 && 0 === $c['bad'] && $c['helped'] > 0, 'controllo su un anno: il sito è sempre più economico', array( $c['checked'], $c['bad'] ) );
Settings::update( array( 'direct' => array( 'guard' => false ) ) );
check( Guard::check()['bad'] > 0, 'senza garanzia il controllo avvisa' );
Settings::update( array( 'direct' => array( 'guard' => true ), 'guard' => array( 'vrbo_on' => true, 'vrbo_fixed' => 60 ) ) );
check( $ask( 3, 2 )['total'] < 180, 'portale a prezzo fisso' );
Settings::update( array( 'guard' => array( 'vrbo_on' => false ) ) );

/* Importazione */
Store::put( array( 'email' => 'clara@example.com', 'name' => 'Vidal', 'source' => 'mailpoet' ) );
$csv = "\xEF\xBB\xBFCodice;Arrivo;Partenza;Ospite;Email ospite;Email;Sorgente;Cancellata;Lingua;Numero documento\n";
$csv .= "A1;13-09-2024;20-09-2024;Clara Vidal;L.1@GUEST.BOOKING.COM;Clara@Example.com;BOOKING;No;es;ZZ999\n";
$csv .= "A2;01-02-2025;03-02-2025;Clara Vidal;x@guest.booking.com;clara@example.com;BOOKING;No;es;ZZ999\n";
$csv .= "A3;05-03-2025;07-03-2025;\"Rossi; Mario\";m@guest.booking.com;;AIRBNB;No;it;\n";
$csv .= "A4;05-04-2025;07-04-2025;Tolto Tizio;;t@example.com;BOOKING;Sì;it;\n";
$csv .= 'A5;' . gmdate( 'd-m-Y', time() + 90 * DAY_IN_SECONDS ) . ";;Futura Ospite;;f@example.com;BOOKING;No;it;\n";
$tmp = tempnam( sys_get_temp_dir(), 'x' );
file_put_contents( $tmp, $csv );
$r = Importer::run( Importer::read( $tmp, 'x.csv' ) );
check( 5 === $r['rows'] && 1 === $r['new'] && 1 === $r['skipped'] && 1 === $r['future'], 'importa CSV di MyVikey', $r );
$g = Store::by_email( 'clara@example.com' );
check( $g && 'Clara Vidal' === $g['name'] && 2 === (int) $g['stays'] && 'es' === $g['lang'] && '' === $g['consent'] && ! str_contains( (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . Store::table() ) ), 'ZZ999' ), 'un ospite, due soggiorni, email vera, niente documento' );
$r = Importer::run( Importer::read( $tmp, 'x.csv' ) );
check( 0 === $r['new'] && 0 === $r['updated'], 'ripetere non crea doppioni', $r );
file_put_contents( $tmp, "resv_key;date_from;date_to;checkin_status;name;guest_email;channel;guest_filled_fname;guest_filled_lname;guest_filled_mail;lang;local_name;first_name;last_name;country\n"
	. "K1;2022-05-01 15:00:00;2022-05-03 11:00:00;OK;민준 박;;AIRBNB;Minjun;Park;minjun@example.com;en;Casa;Minjun;Park;SOUTH KOREA\n"
	. "K1;2022-05-01 15:00:00;2022-05-03 11:00:00;OK;민준 박;;AIRBNB;Minjun;Park;minjun@example.com;en;Casa;Altra;Persona;SOUTH KOREA\n"
	. "K2;2022-05-01 15:00:00;2022-05-03 11:00:00;WAIT;Zeno Doppio;;BOOKING;;;;it;Casa;;;\n"
	. "K3;2023-05-01 15:00:00;2023-05-03 11:00:00;OK;Vidal Clara;x@guest.booking.com;BOOKING;Clara;Vidal;altra@example.com;es;Casa;Clara;Vidal;\n"
	. "K4;2023-06-01 15:00:00;2023-06-03 11:00:00;BLOCKED;Reserved;nomail@gmail.com;;;;;it;Casa;;;\n" );
Store::put( array( 'name' => '민준 박', 'arrival' => '2022-05-01', 'source' => 'plugin' ) );
$r = Importer::run( Importer::read( $tmp, 'x.csv' ) );
check( 4 === $r['rows'] && 0 === $r['new'] && 1 === count( $r['clash'] ) && 1 === $r['skipped'] && ! Store::by_email( 'altra@example.com' ) && 3 === (int) Store::by_email( 'clara@example.com' )['stays'] && 1 === (int) Store::by_email( 'minjun@example.com' )['stays'], 'esportazione grezza di MyVikey senza doppioni', $r );
\CVM\Checkin\History::create_table();
$wpdb->query( 'DELETE FROM ' . \CVM\Checkin\History::table() );
$hx = array( array( 'resv_key', 'date_from', 'date_to', 'name', 'channel', 'guests_num', 'iddoc', 'guests_num', 'num_paganti', 'num_esenti', 'nights_count', 'perperson_price', 'citytax_tot', 'citytax_tot_net' ), array( 'T1', '2025-07-01 15:00:00', '2025-07-04 11:00:00', '=Prova', 'BOOKING', '4', 'ZZ999', '3', '3', '1', '3', '2', '18.56', '18.0' ), array( 'T1', '2025-07-01 15:00:00', '2025-07-04 11:00:00', '=Prova', 'BOOKING', '4', '', '3', '3', '1', '3', '2', '18.56', '18.0' ), array( 'T2', '2024-07-01', '2024-07-02', 'Vuota Prova', 'AIRBNB', '2', '', '', '', '', '', '', '', '' ) );
$n1 = \CVM\Checkin\History::import( $hx );
\CVM\Checkin\History::import( $hx );
$ha = \CVM\Checkin\History::all();
check( 2 === $n1 && 2 === count( $ha ) && null === $ha[0]['amount'] && 18.0 === (float) $ha[1]['amount'] && 4 === (int) $ha[1]['guests'] && str_contains( \CVM\Checkin\History::csv(), "'=Prova;BOOKING;4;3;1;3;2,00;18,00" ) && ! str_contains( \CVM\Checkin\History::csv(), 'ZZ999' ) && 0 === \CVM\Checkin\History::import( array( array( 'resv_key', 'date_from' ) ) ), 'storico della tassa senza doppioni né documenti', $ha );
$wpdb->query( 'DELETE FROM ' . \CVM\Checkin\History::table() );
$hd = array( array( 'resv_key', 'date_from', 'checkin_status', 'name', 'citytax_tot' ), array( 'D1', '2024-05-01 15:00:00', 'BLOCKED', 'Blocco', '' ), array( 'D2', '2024-05-01 15:00:00', 'PEND', 'Vero', '' ), array( 'D3', '2024-06-01 15:00:00', 'WAIT', 'Casa Vacanze', '' ), array( 'D4', '2024-06-01 15:00:00', 'BLOCKED', 'Pagante', '18' ) );
\CVM\Checkin\History::import( $hd );
\CVM\Checkin\History::import( $hd );
check( array( 'Vero', 'Pagante' ) === array_column( \CVM\Checkin\History::all(), 'name' ), 'storico: lo stesso soggiorno registrato due volte entra una volta sola' );
$wpdb->query( 'DELETE FROM ' . \CVM\Checkin\History::table() );
$x = new ZipArchive();
$x->open( $tmp, ZipArchive::OVERWRITE );
$x->addFromString( 'xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Check-in</t></si><si><t>Nome ospite</t></si><si><t>E-mail</t></si><si><r><t>Eva </t></r><r><t>Klein</t></r></si></sst>' );
$x->addFromString( 'xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row><c r="A1" t="s"><v>0</v></c><c r="C1" t="s"><v>1</v></c><c r="D1" t="s"><v>2</v></c></row><row><c r="A2"><v>45000</v></c><c r="C2" t="s"><v>3</v></c><c r="D2" t="inlineStr"><is><t>eva@example.com</t></is></c></row></sheetData></worksheet>' );
$x->close();
$r = Importer::run( Importer::read( $tmp, 'x.xlsx' ) );
check( 1 === $r['new'] && '2023-03-15' === Store::by_email( 'eva@example.com' )['last_stay'], 'importa Excel', $r );

/* Prenotazioni e recensioni */
$up = static fn( string $id, string $arr, string $n, array $o = array() ) => Bookings::upsert( $o + array( 'uid' => "beds24:{$id}", 'source' => 'beds24', 'channel' => 'booking', 'channel_ref' => "R{$id}", 'external_id' => $id, 'status' => 'confirmed', 'arrival' => $arr, 'departure' => Util::add_days( $arr, 2 ), 'first_name' => $n, 'last_name' => 'Prova', 'adults' => 2 ) );
$up( '1', '2025-03-05', 'Mario' ); // Il nome combacia solo in parte.
$wpdb->update( Bookings::table(), array( 'last_name' => 'Rossi' ), array( 'uid' => 'beds24:1' ) );
$up( '2', '2025-05-05', 'Nina' );
Store::from_bookings();
check( 5 === Store::counts()['tot'], 'lo stesso soggiorno da due fonti è un solo ospite', Store::counts() );
Reviews::store( 'booking', array( 'review_id' => 'a', 'reservation_id' => 'R1', 'reviewer' => array( 'name' => 'Mario' ), 'scoring' => array( 'review_score' => 10 ), 'content' => array( 'headline' => 'Top', 'positive' => 'Tutto', 'negative' => '' ), 'created_timestamp' => '2025-03-10 10:00:00' ) );
Reviews::store( 'airbnb', array( 'id' => 'b', 'reservation_confirmation_code' => 'R2', 'overall_rating' => 3, 'public_review' => 'Così così' ) );
$sc = $wpdb->get_col( 'SELECT CONCAT(name, score) FROM ' . Store::table() . ' WHERE score IS NOT NULL ORDER BY score DESC' );
check( 2 === count( $sc ) && str_contains( $sc[0], '10' ) && str_contains( $sc[1], '6' ), 'voti collegati agli ospiti, Airbnb su 10', $sc );

Store::put( array( 'email' => 'nina@example.com', 'name' => 'PROVA Nina', 'source' => 'mailpoet' ) );
Reviews::store( 'booking', array( 'review_id' => 'c', 'reviewer' => array( 'name' => 'Eva' ), 'scoring' => array( 'review_score' => 9 ), 'created_timestamp' => '2023-04-01 10:00:00' ) );
Reviews::store( 'booking', array( 'review_id' => 'd', 'reviewer' => array( 'name' => 'Eva' ), 'scoring' => array( 'review_score' => 2 ), 'created_timestamp' => '2024-04-01 10:00:00' ) );
Reviews::relink();
$ni = Store::by_email( 'nina@example.com' );
check( 1 === (int) $ni['stays'] && 6.0 === (float) $ni['score'] && 5 === Store::counts()['tot'], 'scheda con email e scheda con soggiorno unite', $ni );
check( 9.0 === (float) Store::by_email( 'eva@example.com' )['score'] && null === $wpdb->get_var( 'SELECT arrival FROM ' . Store::table( 'reviews' ) . " WHERE ext_id = 'd'" ), 'recensione senza numero: abbinata per nome e periodo, mai a caso' );
$wpdb->query( 'DELETE FROM ' . Store::table( 'reviews' ) . " WHERE ext_id IN ('c','d')" );

/* Consenso */
$GLOBALS['mails'] = array();
check( Page::ask( 'eva@example.com', 'Eva', 'de', 'prova' ) && 1 === count( $GLOBALS['mails'] ) && str_contains( $GLOBALS['mails'][0]['message'], 'cvm_offers=si.' ) && '' === Store::by_email( 'eva@example.com' )['consent'], 'iscrizione: prima la conferma per email' );
Page::ask( 'eva@example.com', 'Eva', 'de', 'prova' );
check( 1 === count( $GLOBALS['mails'] ) && ! Page::ask( 'a@guest.booking.com', '', 'it', 'x' ), 'niente email a raffica, niente indirizzi finti' );
$eva = Store::by_email( 'eva@example.com' );
$net = static fn( string $k, string $m ) => wp_remote_request( untrailingslashit( get_option( 'home' ) ) . '/?cvm_offers=' . $k, array( 'method' => $m, 'timeout' => 20 ) );
$net( 'si.' . $eva['token'], 'GET' );
check( '' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT consent FROM ' . Store::table() . ' WHERE id = %d', $eva['id'] ) ), 'aprire il link non basta' );
$net( 'si.' . $eva['token'], 'POST' );
check( 'yes' === Store::find( (int) $eva['id'] )['consent'], 'il pulsante conferma' );
check( ! CVM\Guests\Module::ask( array( 'channel' => 'airbnb' ) ) && CVM\Guests\Module::ask( array( 'channel' => 'booking' ) ), 'casella nel check-in: non agli ospiti Airbnb' );

/* Spunta nel check-in e MailPoet */
$bk = Bookings::find( $up( '9', Util::add_days( Util::today(), 5 ), 'Olga', array( 'email' => 'o.1@guest.booking.com', 'country' => 'DE' ) )['id'] );
$tk = CVM\Guide\Service::token( $bk );
$pp = array( 'last' => 'Prova', 'first' => 'Olga', 'sex' => 'F', 'birth' => '1980-01-01', 'citizenship' => 'DE', 'birth_country' => 'DE', 'residence_country' => 'DE', 'doc' => 'passport', 'num' => 'C1234', 'doc_country' => 'DE' );
$go = static function ( array $x ) use ( $tk, $pp ) {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/checkin/submit' );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $x + array( 'token' => $tk, 'lang' => 'de', 'confirm' => true, 'guests' => array( $pp ) ) ) );
	return rest_do_request( $r );
};
$r = $go( array( 'email' => 'o.1@guest.booking.com' ) );
check( 422 === $r->get_status() && 'ct_email' === ( $r->get_data()['errors']['email'] ?? '' ), 'check-in: serve l\'email vera', $r->get_data() );
$r = $go( array( 'email' => 'Olga@example.com', 'promo' => true ) );
$ol = Store::by_email( 'olga@example.com' );
check( 200 === $r->get_status() && $ol && 'yes' === $ol['consent'] && str_contains( $ol['consent_how'], 'niemals an Dritte' ), 'spunta: sì registrato con il testo letto dall\'ospite', $r->get_data() );
$up( '9', Util::add_days( Util::today(), 5 ), 'Olga', array( 'email' => 'o.1@guest.booking.com' ) );
check( 'olga@example.com' === Bookings::find( (int) $bk['id'] )['email'], 'la sincronizzazione non rimette l\'email finta' );
$mp = $wpdb->prefix . 'mailpoet_subscribers';
$wpdb->query( "DROP TABLE IF EXISTS {$mp}" );
check( 0 === Store::from_mailpoet()['read'], 'senza MailPoet non succede nulla' );
$wpdb->query( "CREATE TABLE {$mp} (id int, wp_user_id bigint NULL, first_name varchar(50), last_name varchar(50), email varchar(150), status varchar(12), source varchar(40), confirmed_at datetime NULL, created_at datetime NULL, deleted_at datetime NULL)" );
$wpdb->query( "INSERT INTO {$mp} VALUES (1,NULL,'Ada','B','ada@example.com','subscribed','imported',NULL,'2025-08-08',NULL),(2,NULL,'Ugo','C','ugo@example.com','unsubscribed','imported',NULL,'2025-08-08',NULL),(3,NULL,'Pia','D','pia@example.com','subscribed','form','2025-09-01','2025-09-01',NULL),(4,NULL,'','','rotta@example.com','bounced','imported',NULL,'2025-08-08',NULL),(5,1,'WP','','admin@example.com','subscribed','wordpress_user',NULL,'2025-08-08',NULL),(6,NULL,'O','','olga@example.com','subscribed','imported',NULL,'2025-08-08',NULL)" );
$r  = Store::from_mailpoet();
$cs = static fn( string $e ) => Store::by_email( $e )['consent'] ?? null;
check( 5 === $r['read'] && 'list' === $cs( 'ada@example.com' ) && 'no' === $cs( 'ugo@example.com' ) && 'yes' === $cs( 'pia@example.com' ) && 'bad' === $cs( 'rotta@example.com' ) && null === $cs( 'admin@example.com' ) && 'yes' === $cs( 'olga@example.com' ), 'MailPoet: ognuno con il suo stato', $r );
Store::from_mailpoet();
check( 1 === count( array_diff( Store::sendable( 0, false, true ), Store::sendable( 0, false ) ) ), 'la vecchia lista riceve solo se lo scegli' );
$wpdb->query( "DROP TABLE {$mp}" );
$wpdb->query( 'UPDATE ' . Store::table() . " SET consent = '' WHERE email IN ('pia@example.com', 'olga@example.com')" );

/* Offerte */
Store::consent( (int) Store::by_email( 'clara@example.com' )['id'], true, 'prova' );
$wpdb->update( Store::table(), array( 'score' => 5 ), array( 'email' => 'eva@example.com' ) );
check( array( (int) Store::by_email( 'clara@example.com' )['id'] ) === Store::sendable( 9, false ) && array() === Store::sendable( 9, true ), 'solo chi ha detto sì e non si è trovato male' );
$id = Offers::save( array( 'subject_it' => 'S', 'body_it' => 'Ciao {name} {code} {booking_link}', 'subject_en' => 'S', 'body_en' => 'Hi {name} {code}', 'code' => 'torna10', 'min_score' => 9 ) );
Settings::update( array( 'direct' => array( 'stripe_mode' => 'test' ) ) );
$err = '';
try { Offers::start( $id ); } catch ( InvalidArgumentException $e ) { $err = $e->getMessage(); }
check( str_contains( $err, 'pagamenti veri' ), 'bloccata finché il sito non incassa davvero', $err );
Settings::update( array( 'direct' => array( 'stripe_mode' => 'live' ) ) );
$GLOBALS['mails'] = array();
check( 1 === Offers::start( $id ), 'partita', Offers::problems( Offers::find( $id ) ) );
Offers::tick();
Offers::tick();
$m = $GLOBALS['mails'][0] ?? array( 'message' => '', 'headers' => array() );
check( 1 === count( $GLOBALS['mails'] ) && str_contains( $m['message'], 'TORNA10' ) && str_contains( $m['message'], 'cvm_offers=no.' ) && str_contains( implode( $m['headers'] ), 'List-Unsubscribe-Post' ) && 'sent' === Offers::find( $id )['status'], 'una sola email, con codice e cancellazione', $m );
$cla = Store::by_email( 'clara@example.com' );
rest_do_request( new WP_REST_Request( 'POST', '/cvm/v1/offers/out/' . $cla['token'] ) );
check( array() === Store::sendable( 0, false ) || ! in_array( (int) $cla['id'], Store::sendable( 0, false ), true ), 'cancellato: non riceve più' );
wp_set_current_user( 0 );
check( 401 === rest_do_request( new WP_REST_Request( 'POST', '/cvm/v1/admin/guests' ) )->get_status(), 'solo chi gestisce' );

/* Recensioni lette da Beds24: ogni ora, le ultime chieste a parte, avviso solo per quelle nuove */
wp_set_current_user( 1 );
$rv_secret = CVM\Secrets::has( 'beds24_refresh_token' );
CVM\Secrets::set( 'beds24_refresh_token', 'finto' );
Settings::update( array( 'modules' => array( 'beds24' => true, 'guests' => true ), 'beds24' => array( 'simulation' => false, 'room_id' => '777', 'property_id' => '55' ) ) );
$wpdb->query( 'DELETE FROM ' . Store::table( 'reviews' ) );
delete_option( Reviews::STATE );
delete_transient( 'cvm_reviews_tick' );
$GLOBALS['rv_calls'] = array();
$GLOBALS['rv_new']   = array();
$GLOBALS['rv_down']  = false;
$rv_row = static fn( string $id, int $days_ago, string $name = 'Ospite', float $score = 9 ) => array( 'review_id' => $id, 'reviewer' => array( 'name' => $name ), 'scoring' => array( 'review_score' => $score ), 'content' => array( 'headline' => 'Titolo ' . $id, 'positive' => 'Bene', 'negative' => '' ), 'created_timestamp' => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ) );
$rv_old = array();
for ( $i = 0; $i < 100; $i++ ) {
	$rv_old[] = $rv_row( 'old' . $i, 900 - $i );
}
$rv_http = static function ( $pre, $args, $url ) use ( $rv_old ) {
	$b = array( 'token' => 't', 'expiresIn' => 86400 );
	if ( str_contains( $url, '/reviews' ) ) {
		if ( $GLOBALS['rv_down'] ) {
			return new WP_Error( 'http', 'timeout' );
		}
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$GLOBALS['rv_calls'][] = ( str_contains( $url, '/booking/' ) ? 'booking' : 'airbnb' ) . ':' . ( $q['from'] ?? '' );
		$data = array();
		if ( str_contains( $url, '/booking/' ) ) {
			// Come Beds24: al massimo 100, a partire dalla data chiesta. Lo storico lungo taglia fuori le ultime.
			$long = ( $q['from'] ?? '' ) < gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS );
			$data = $long ? $rv_old : array_values( array_filter( $GLOBALS['rv_new'], static fn( $r ) => $r['created_timestamp'] >= ( $q['from'] ?? '' ) ) );
		}
		$b = array( 'success' => true, 'type' => 'bookingReview', 'count' => count( $data ), 'pages' => array( 'nextPageExists' => false ), 'data' => $data );
	}
	return array( 'headers' => array(), 'body' => wp_json_encode( $b ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
};
add_filter( 'pre_http_request', $rv_http, 40, 3 );
$GLOBALS['rv_told'] = array();
add_action( 'cvm_review_received', static function ( array $r ): void { $GLOBALS['rv_told'][] = $r; } );
$GLOBALS['rv_new'] = array( $rv_row( 'n0', 10, 'Primo' ) );
$r = Reviews::pull();
check( 101 === $r['read'] && 101 === $r['new'] && ! $GLOBALS['rv_told'] && 3 === count( $GLOBALS['rv_calls'] ), 'prima lettura: tutto in archivio, storico e ultime, nessun avviso a raffica', array( $r, count( $GLOBALS['rv_told'] ), $GLOBALS['rv_calls'] ) );
// Arriva una recensione di un soggiorno che Beds24 non conosce: lo storico da 100 non la contiene, la finestra recente sì.
$up( '4471', gmdate( 'Y-m-d', time() - 6 * DAY_IN_SECONDS ), 'Giulia', array( 'uid' => 'smoobu:4471', 'source' => 'smoobu', 'last_name' => 'Verdi' ) );
Store::from_bookings();
$GLOBALS['rv_new'][]  = $rv_row( 'n1', 1, 'Giulia', 10 ) + array( 'reservation_id' => 'R4471' );
$GLOBALS['rv_calls'] = array();
$r = Reviews::pull( true );
$got = $wpdb->get_row( 'SELECT * FROM ' . Store::table( 'reviews' ) . " WHERE ext_id = 'n1'", ARRAY_A );
check( 1 === $r['new'] && 2 === count( $GLOBALS['rv_calls'] ) && $got && null !== $got['arrival'] && 1 === count( $GLOBALS['rv_told'] ) && 'n1' === $GLOBALS['rv_told'][0]['ext_id'], 'recensione nuova di un soggiorno fatto prima di Beds24: arriva, collegata all\'ospite, con un avviso', array( $r, $got, count( $GLOBALS['rv_told'] ), $GLOBALS['rv_calls'] ) );
check( str_contains( (string) ( $GLOBALS['rv_told'][0]['guest'] ?? '' ), 'Giulia' ) && 10.0 === (float) $GLOBALS['rv_told'][0]['score'], 'l\'avviso porta ospite e voto', $GLOBALS['rv_told'][0] );
$r = Reviews::pull( true );
check( 0 === $r['new'] && 1 === count( $GLOBALS['rv_told'] ), 'riletta: nessun doppione, nessun secondo avviso', $r );
$GLOBALS['rv_new'][] = $rv_row( 'n2', 40, 'Vecchia' );
$r = Reviews::pull( true );
check( 1 === $r['new'] && 1 === count( $GLOBALS['rv_told'] ), 'recensione scritta più di tre settimane fa: in archivio, senza avviso', $r );
// Giro di ogni ora: una lettura sola finché non passa l'ora.
$GLOBALS['rv_calls'] = array();
Reviews::tick();
Reviews::tick();
check( 2 === count( $GLOBALS['rv_calls'] ) && str_starts_with( $GLOBALS['rv_calls'][0], 'booking:' . gmdate( 'Y-m-d', time() - 60 * DAY_IN_SECONDS ) ), 'giro di ogni ora: una lettura sola, delle ultime', $GLOBALS['rv_calls'] );
// Beds24 non risponde: niente si perde e nel registro l'avviso compare una volta.
$GLOBALS['rv_down'] = true;
$rv_logs = static fn() => count( array_filter( CVM\Log::query( 'warning', '', 1, 100 )['items'], static fn( $l ) => str_contains( (string) $l['message'], 'Recensioni' ) ) );
$l0 = $rv_logs();
$r1 = Reviews::pull( true );
$r2 = Reviews::pull( true );
check( $r1['errors'] && $r2['errors'] && 2 === $rv_logs() - $l0 && 103 === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Store::table( 'reviews' ) ), 'Beds24 giù: archivio intatto, nel registro un avviso per portale e non uno a ogni giro', array( $r1['errors'], $rv_logs() - $l0 ) );
$GLOBALS['rv_down'] = false;
// L'avviso sul telefono.
$chosen = Settings::get( 'app.events', null );
Settings::update( array( 'app' => array( 'events' => array( 'message' ) ) ) );
CVM\App\Module::migrate_rating();
check( in_array( 'rating', (array) Settings::get( 'app.events' ), true ) && in_array( 'message', (array) Settings::get( 'app.events' ), true ) && 2 === count( (array) Settings::get( 'app.events' ) ), 'avviso delle recensioni acceso per chi ha già l\'app, senza toccare gli altri' );
check( isset( CVM\App\Module::EVENTS['rating'] ), 'le recensioni sono tra gli avvisi che si possono scegliere' );
remove_filter( 'pre_http_request', $rv_http, 40 );
if ( ! $rv_secret ) {
	CVM\Secrets::set( 'beds24_refresh_token', '' );
}
delete_option( Reviews::STATE );
delete_transient( 'cvm_reviews_tick' );
$wpdb->query( 'DELETE FROM ' . Store::table( 'reviews' ) );

update_option( 'cvm_settings', $keep );
unlink( $tmp );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
