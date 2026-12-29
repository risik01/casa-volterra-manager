<?php
/**
 * Test dei messaggi con gli ospiti, con un Beds24 finto. Solo su un sito di prova: riscrive prenotazioni e messaggi.
 * Uso: php tests/messages.php /percorso/di/wp-load.php (dopo integration.php)
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
$cvm_go = get_option( 'cvm_golive' );
CVM\GoLive::set( true );
register_shutdown_function( static fn() => update_option( 'cvm_golive', $GLOBALS['cvm_go'] ) );
require_once ABSPATH . 'wp-admin/includes/admin.php';

use CVM\Messages\Module;
use CVM\Messages\Service;
use CVM\Messages\Templates;
use CVM\Messages\Translations;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

$GLOBALS['p'] = 0;
$GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( string $route, array $body = array() ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/admin/messages/' . $route );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $body ) );
	return rest_do_request( $r );
}
function book( string $id, string $arr, string $dep, array $x = array() ): array {
	$r = Bookings::upsert( $x + array( 'uid' => "beds24:{$id}", 'source' => 'beds24', 'channel' => 'airbnb', 'external_id' => $id, 'status' => 'confirmed', 'arrival' => $arr, 'departure' => $dep, 'first_name' => 'Anna', 'last_name' => 'Rossi', 'lang' => 'it', 'adults' => 2, 'booked_at' => Util::ts_to_mysql( time() - 30 * DAY_IN_SECONDS ) ) );
	return Bookings::find( $r['id'] );
}

global $wpdb;
wp_set_current_user( 1 );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
delete_option( Service::STATE );
$room = Settings::get( 'beds24.room_id' );
$prop = Settings::get( 'beds24.property_id' );
Secrets::set( 'beds24_refresh_token', 'finto' );
$modes = array();
foreach ( array_keys( Templates::defaults() ) as $k ) {
	$modes[ "{$k}_mode" ] = 'off';
	foreach ( array( 'it', 'en' ) as $l ) {
		$modes[ "{$k}_{$l}" ] = Templates::defaults()[ $k ][ $l ];
	}
}
Settings::update( array( 'modules' => array( 'messages' => true, 'guide' => false ), 'beds24' => array( 'simulation' => false, 'room_id' => '777', 'property_id' => '55' ), 'property' => array( 'phone' => '+39 000 1', 'address' => 'Vicolo Chinzica 28' ), 'messages' => $modes + array( 'auto_enabled' => false, 'quiet_from' => '21:00', 'quiet_to' => '08:00', 'guide_url' => '', 'checkin_url' => '', 'directions_it' => '', 'directions_en' => '', 'notify_email' => true ) ) );

$GLOBALS['inbox'] = array();
$GLOBALS['posts'] = array();
$GLOBALS['reply'] = null;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$code = 200;
		$b    = array( 'token' => 't', 'expiresIn' => 86400 );
		if ( str_contains( $url, '/bookings/messages' ) ) {
			if ( 'POST' === $args['method'] ) {
				$GLOBALS['posts'][] = json_decode( $args['body'], true );
				if ( 'down' === $GLOBALS['reply'] ) {
					return new WP_Error( 'http', 'timeout' );
				}
				$b = 'refuse' === $GLOBALS['reply'] ? array( array( 'success' => false, 'errors' => 'no' ) ) : array( array( 'success' => true ) );
			} else {
				$b = array( 'success' => true, 'data' => $GLOBALS['inbox'], 'pages' => array( 'nextPageExists' => false ) );
			}
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $b ), 'response' => array( 'code' => $code, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
$GLOBALS['mails'] = array();
add_filter( 'pre_wp_mail', static function ( $n, $a ) { $GLOBALS['mails'][] = $a; return true; }, 10, 2 );
$msg = static fn( $id, $b, $t, $s = 'guest', $read = false ) => array( 'id' => $id, 'bookingId' => $b, 'message' => $t, 'source' => $s, 'read' => $read, 'time' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) );
$today = Util::today();
$noon  = ( new DateTimeImmutable( $today . ' 12:00', wp_timezone() ) )->getTimestamp();

/* Lettura */
$a = book( '101', Util::add_days( $today, 20 ), Util::add_days( $today, 23 ) );
$GLOBALS['inbox'] = array( $msg( 1, 101, 'Ciao, c\'è parcheggio?' ) );
$r = Service::pull();
check( 1 === $r['new'] && 0 === count( $GLOBALS['mails'] ), 'primo giro: messaggi letti senza avvisi a raffica', $r );
$GLOBALS['inbox'][] = $msg( 2, 101, 'E il wifi?' );
$GLOBALS['inbox'][] = $msg( 3, 999, 'Prenotazione sconosciuta' );
$r = Service::pull();
check( 1 === $r['new'] && 1 === count( $GLOBALS['mails'] ) && str_contains( $GLOBALS['mails'][0]['message'], 'wifi' ), 'messaggio nuovo: avviso per email', $r );
check( 0 === Service::pull()['new'] && 1 === count( $GLOBALS['mails'] ), 'stesso messaggio riletto: niente doppioni' );
check( 2 === Messages::counts()['unread'], 'due da leggere', Messages::counts() );

/* La conversazione intera di una prenotazione: i messaggi vecchi entrano in silenzio */
$h_book  = book( '150', Util::add_days( $today, 1 ), Util::add_days( $today, 4 ) );
$h_at    = static fn( int $ago ) => gmdate( 'Y-m-d\TH:i:s\Z', time() - $ago );
$h_msg   = static fn( $id, $t, int $ago, $s = 'guest', $read = false ) => array( 'id' => $id, 'bookingId' => 150, 'message' => $t, 'source' => $s, 'read' => $read, 'time' => $h_at( $ago ) );
$h_keep = $GLOBALS['inbox'];
$h_n = count( $GLOBALS['mails'] );
$GLOBALS['inbox'] = array(
	$h_msg( 501, 'Ci sono le lenzuola?', 9 * DAY_IN_SECONDS ),
	$h_msg( 502, 'Sì, incluse.', 9 * DAY_IN_SECONDS - 600, 'host', true ),
	$h_msg( 503, 'A che ora si entra?', 5 * HOUR_IN_SECONDS ),
	$h_msg( 504, 'Dalle 15.', 4 * HOUR_IN_SECONDS, 'host', true ),
	$h_msg( 505, 'Promemoria della partenza', 60, 'host', true ),
);
$r    = Service::pull_booking( '150' );
$h_rows = Messages::for_booking( (int) $h_book['id'] );
check( 5 === $r['new'] && 5 === count( $h_rows ) && $h_n === count( $GLOBALS['mails'] ) && 0 === count( array_filter( $h_rows, static fn( $x ) => 'guest' === $x['direction'] && ! (int) $x['is_read'] ) ), 'conversazione arrivata intera: messaggi vecchi in archivio, già letti e senza avvisi', array( $r, count( $GLOBALS['mails'] ) - $h_n ) );
// Uno scritto adesso avvisa, anche in mezzo alla storia.
$GLOBALS['inbox'][] = $h_msg( 506, 'Siamo arrivati, grazie!', 30 );
$r = Service::pull_booking( '150' );
check( 1 === $r['new'] && $h_n + 1 === count( $GLOBALS['mails'] ) && str_contains( $GLOBALS['mails'][ $h_n ]['message'], 'Siamo arrivati' ), 'messaggio appena scritto: avviso subito', array( $r, count( $GLOBALS['mails'] ) - $h_n ) );
// Di qualche ora fa, non letto e senza una tua risposta dopo: avvisa ancora (un avviso perso si recupera).
$h_late = book( '151', Util::add_days( $today, 6 ), Util::add_days( $today, 8 ) );
$GLOBALS['inbox'] = array( array( 'id' => 510, 'bookingId' => 151, 'message' => 'Si può parcheggiare vicino?', 'source' => 'guest', 'read' => false, 'time' => $h_at( 5 * HOUR_IN_SECONDS ) ) );
$r = Service::pull_booking( '151' );
check( 1 === $r['new'] && $h_n + 2 === count( $GLOBALS['mails'] ) && 1 === count( array_filter( Messages::for_booking( (int) $h_late['id'] ), static fn( $x ) => ! (int) $x['is_read'] ) ), 'messaggio di qualche ora fa rimasto senza risposta: avviso e resta da leggere', $r );
// Più vecchio di tre giorni: mai un avviso, anche se sul portale risulta non letto.
$GLOBALS['inbox'] = array( array( 'id' => 511, 'bookingId' => 151, 'message' => 'Messaggio di una settimana fa', 'source' => 'guest', 'read' => false, 'time' => $h_at( 7 * DAY_IN_SECONDS ) ) );
$r = Service::pull_booking( '151' );
check( 1 === $r['new'] && $h_n + 2 === count( $GLOBALS['mails'] ), 'messaggio di una settimana fa: in archivio senza avviso', $r );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Messages::table() . ' WHERE booking_id IN (%d, %d)', (int) $h_book['id'], (int) $h_late['id'] ) );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Bookings::table() . ' WHERE id IN (%d, %d)', (int) $h_book['id'], (int) $h_late['id'] ) );
$GLOBALS['inbox'] = $h_keep;
$GLOBALS['mails'] = array_slice( $GLOBALS['mails'], 0, $h_n );

/* Risposta */
$GLOBALS['posts'] = array();
$r = rest( 'booking/' . $a['id'], array( 'body' => "Sì!\nA 100 metri." ) );
check( 200 === $r->get_status() && 1 === count( $GLOBALS['posts'] ) && 101 === $GLOBALS['posts'][0][0]['bookingId'] && "Sì!\nA 100 metri." === $GLOBALS['posts'][0][0]['message'], 'risposta inviata al portale', $r->get_data() );
$GLOBALS['inbox'][] = $msg( 4, 101, "Sì! A 100 metri.", 'host', true );
$n = count( Messages::for_booking( (int) $a['id'] ) );
Service::pull();
Service::pull();
check( count( Messages::for_booking( (int) $a['id'] ) ) === $n, 'la mia risposta che torna dal portale non si duplica' );
check( 400 === rest( 'booking/' . $a['id'], array( 'body' => 'Link: {guide_link}' ) )->get_status() && 400 === rest( 'booking/' . $a['id'], array( 'body' => '  ' ) )->get_status(), 'testo vuoto o con segnaposto: rifiutato' );
$GLOBALS['posts'] = array();
Service::mark_read( (int) $a['id'] );
check( 0 === Messages::counts()['unread'] && 2 === count( $GLOBALS['posts'][0] ) && true === $GLOBALS['posts'][0][0]['read'], 'segnati come letti anche sul portale' );
wp_set_current_user( 0 );
check( 401 === rest( 'booking/' . $a['id'], array( 'body' => 'x' ) )->get_status(), 'senza accesso non si invia' );
wp_set_current_user( 1 );

/* Errori */
$GLOBALS['reply'] = 'down';
rest( 'booking/' . $a['id'], array( 'body' => 'Prova rete' ) );
$last = Messages::by_status( array( 'unknown' ) )[0] ?? null;
check( $last && 'Prova rete' === $last['body'], 'connessione caduta: esito incerto' );
$GLOBALS['reply'] = 'refuse';
rest( 'booking/' . $a['id'], array( 'body' => 'Rifiutato' ) );
check( 1 === count( Messages::by_status( array( 'failed' ) ) ), 'rifiutato da Beds24: non inviato' );
$GLOBALS['reply'] = null;
$GLOBALS['posts'] = array();
Settings::update( array( 'messages' => array( 'auto_enabled' => true ) ) );
Service::automate( $noon );
check( 0 === count( $GLOBALS['posts'] ), 'i messaggi falliti o incerti non si ripetono da soli' );
$id = (int) $last['id'];
check( 200 === rest( "{$id}/send" )->get_status() && 409 === rest( "{$id}/send" )->get_status() && 1 === count( $GLOBALS['posts'] ), 'reinvio a mano una volta sola' );

/* Promemoria e testi */
$x = book( '900', Util::add_days( Util::today(), 7 ), Util::add_days( Util::today(), 9 ) );
Settings::update( array( 'messages' => array( 'documents_days' => -7, 'documents_time' => '11:00', 'documents2_days' => -3, 'documents2_time' => '11:00' ) ) );
check( Service::due_at( 'documents2', $x ) - Service::due_at( 'documents', $x ) >= 4 * DAY_IN_SECONDS - 3600, 'ogni promemoria ha il suo giorno' );
check( null === Service::due_at( 'documents', array( 'booked_at' => Util::now_mysql() ) + array( 'arrival' => Util::add_days( Util::today(), 1 ) ) + $x ) && null === Service::due_at( 'completed', $x ), 'ultimo minuto: nessun promemoria doppio; "completato" non va a orario' );
check( str_contains( Templates::render( 'documents', $x, 'it' )['body'], 'tra 7 giorni' ) && str_contains( Templates::render( 'documents3', $x, 'de' )['body'], 'in 7 Tagen' ) && 'domani' === Templates::countdown( Util::add_days( Util::today(), 1 ), 'it' ), 'quanto manca, nella lingua giusta' );
foreach ( Templates::defaults() as $k => $t ) {
	foreach ( array( 'it', 'en', 'de', 'fr', 'es', 'nl' ) as $l ) {
		$r = Templates::fill( Templates::defaults()[ $k ][ $l ] ?? Translations::get( $k, $l ), array( 'directions' => 'x', 'address' => 'x', 'phone' => 'x' ) + Templates::sample( $l ) );
		if ( $r['missing'] || mb_strlen( $r['body'] ) > 2500 ) {
			check( false, "testo {$k}/{$l}", $r['missing'] );
		}
	}
}
$keep = get_option( Settings::OPTION );
$o    = $keep;
$o['messages'] = array( 'guide_it' => "Buongiorno {name},\r\noggi si parte! Qui trovi la guida della casa, con tutto quello che serve e i nostri consigli su Volterra:\n{guide_link}\n\nBuon viaggio!", 'confirm_it' => 'Testo mio', 'guide_days' => 0, 'guide_time' => '09:00', 'checkout_it' => "Ciao {name},\nspero che il soggiorno stia andando bene. Ti ricordo che domani il check-out è entro le {checkout_time}.\n\nGrazie e buona serata!" ) + $o['messages'];
update_option( Settings::OPTION, $o );
update_option( 'cvm_db_version', CVM_DB_VERSION - 1 );
CVM\Installer::maybe_upgrade();
$n = get_option( Settings::OPTION )['messages'];
check( ! isset( $n['guide_it'] ) && 'off' === Templates::schema()['messages.guide_mode']['default'] && 'off' === Templates::schema()['messages.welcome_mode']['default'] && 'off' === Templates::schema()['messages.thanks_mode']['default'] && 'off' === Templates::schema()['messages.arrival_mode']['default'] && ! isset( $n['checkout_it'] ) && 'Testo mio' === $n['confirm_it'] && str_contains( (string) Settings::get( 'messages.checkout_it' ), 'grazie per aver scelto' ), 'aggiornamento: testi vecchi sostituiti, i tuoi restano' );
update_option( Settings::OPTION, $keep );
Settings::flush_cache();
check( 200 === rest( 'template-test', array( 'lang' => 'it', 'body' => 'Ciao {name}, {guide_link}' ) )->get_status() && 400 === rest( 'template-test', array( 'lang' => 'it', 'body' => '{boh}' ) )->get_status(), 'prova per email' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Bookings::table() . ' WHERE id = %d', $x['id'] ) );

/* Automatismi */
$wpdb->query( 'DELETE FROM ' . Messages::table() );
$GLOBALS['posts'] = array();
$b = book( '102', Util::add_days( $today, 2 ), Util::add_days( $today, 5 ) );
$m = array( 'documents3_mode' => 'auto', 'documents3_days' => -2, 'documents3_time' => '10:00', 'documents3_it' => 'Ciao {name}, {directions}', 'documents3_en' => 'Hi {name}, {directions}', 'documents3_de' => '' );
Settings::update( array( 'messages' => $m + array( 'auto_enabled' => false ) ) );
check( 0 === array_sum( Service::automate( $noon ) ), 'interruttore generale spento: non prepara nulla' );
Settings::update( array( 'messages' => array( 'auto_enabled' => true ) ) );
$r = Service::automate( $noon );
$d = Messages::by_status( array( 'draft' ) );
check( 1 === $r['drafted'] && 0 === count( $GLOBALS['posts'] ) && str_contains( (string) $d[0]['error'], '{directions}' ), 'manca {directions}: resta da completare, non parte', $r );
check( 400 === rest( $d[0]['id'] . '/send' )->get_status() && 0 === count( $GLOBALS['posts'] ), 'bozza incompleta: invio rifiutato' );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
Settings::update( array( 'messages' => array( 'directions_it' => 'Suona al numero 28.', 'directions_en' => 'Ring number 28.' ) ) );
$morning = $noon - 3 * HOUR_IN_SECONDS;
check( 0 === array_sum( Service::automate( $morning ) ), 'prima dell\'ora prevista: niente' );
$r = Service::automate( $noon );
check( 1 === $r['sent'] && str_contains( $GLOBALS['posts'][0][0]['message'], 'Suona al numero 28.' ) && str_contains( $GLOBALS['posts'][0][0]['message'], 'Ciao Anna' ), 'due giorni prima: inviato, in italiano', $r );
Service::automate( $noon );
Service::automate( $noon + 600 );
check( 1 === count( $GLOBALS['posts'] ), 'mai inviato due volte' );
$c = book( '103', Util::add_days( $today, 1 ), Util::add_days( $today, 4 ), array( 'lang' => 'de', 'booked_at' => Util::ts_to_mysql( $noon - 1200 ) ) );
$r = Service::automate( $noon );
check( 0 === array_sum( $r ) && str_contains( Templates::render( 'documents3', $c )['body'], 'Ring number 28.' ), 'ultimo minuto: niente promemoria; lingua senza testo: inglese', $r );
book( '104', Util::add_days( $today, 1 ), Util::add_days( $today, 6 ) );
check( 0 === array_sum( Service::automate( $noon ) ), 'prenotazione importata col momento già passato: nessun arretrato' );
Settings::update( array( 'messages' => array( 'confirm_mode' => 'auto' ) ) );
check( 1 === Service::automate( $noon )['sent'], 'conferma solo alla prenotazione appena arrivata' );
for ( $i = 0; $i < 15; $i++ ) {
	book( (string) ( 200 + $i ), Util::add_days( $today, 60 + $i * 5 ), Util::add_days( $today, 63 + $i * 5 ) );
}
check( 0 === array_sum( Service::automate( $noon ) ), 'importazione di 15 prenotazioni vecchie: nessuna conferma a raffica' );
$e = book( '300', Util::add_days( $today, 200 ), Util::add_days( $today, 203 ), array( 'booked_at' => Util::ts_to_mysql( $noon - 300 ) ) );
$night = $noon + 10 * HOUR_IN_SECONDS;
check( 0 === array_sum( Service::automate( $night ) ), 'di notte non invia' );
$dawn = $noon + 21 * HOUR_IN_SECONDS;
check( 1 === Service::automate( $dawn )['sent'], 'la mattina dopo recupera' );
Settings::update( array( 'messages' => array( 'confirm_mode' => 'off', 'checkout_mode' => 'suggest', 'checkout_days' => -1, 'checkout_time' => '10:00' ) ) );
$g = book( '301', Util::add_days( $today, -2 ), Util::add_days( $today, 1 ) );
$r = Service::automate( $noon );
$q = Messages::by_status( array( 'draft' ) );
check( 1 === $r['drafted'] && 1 === count( $q ), 'modalità "approvo io": resta in coda', $r );
Bookings::update_fields( (int) $g['id'], array( 'status' => 'cancelled' ) );
$n = count( $GLOBALS['posts'] );
rest( $q[0]['id'] . '/send' );
check( count( $GLOBALS['posts'] ) === $n && 'skipped' === Messages::find( (int) $q[0]['id'] )['status'], 'prenotazione cancellata: il messaggio si annulla' );

/* Email per le dirette, blocchi, invii interrotti, pulizia */
$h = book( 'x1', Util::add_days( $today, 90 ), Util::add_days( $today, 92 ), array( 'uid' => 'direct:x1', 'source' => 'direct', 'channel' => 'direct', 'external_id' => '', 'email' => 'anna@example.org' ) );
$GLOBALS['mails'] = array();
check( 200 === rest( 'booking/' . $h['id'], array( 'body' => 'Ciao!' ) )->get_status() && 'anna@example.org' === $GLOBALS['mails'][0]['to'], 'prenotazione diretta: risposta per email' );
check( null === Service::route( array( 'status' => 'block' ) + $h ) && null === Service::route( array( 'email' => '' ) + $h ), 'blocchi e ospiti senza contatti: nessun invio' );
$s = Messages::insert( array( 'booking_id' => $a['id'], 'dedupe' => 'stuck', 'body' => 'x', 'status' => 'sending' ) );
$wpdb->update( Messages::table(), array( 'updated_at' => Util::ts_to_mysql( time() - 3600 ) ), array( 'id' => $s ) );
Messages::release_stuck();
check( 'unknown' === Messages::find( $s )['status'], 'invio interrotto: esito incerto, non ripetuto' );
check( 0 === Messages::insert( array( 'booking_id' => $a['id'], 'dedupe' => 'stuck', 'body' => 'y' ) ), 'chiave unica rispettata' );
$old = book( 'old', Util::add_days( $today, -900 ), Util::add_days( $today, -897 ) );
$o   = Messages::insert( array( 'booking_id' => $old['id'], 'dedupe' => 'old', 'body' => 'x', 'status' => 'sent' ) );
Messages::prune( 24 );
check( null === Messages::find( $o ) && null !== Messages::find( $s ), 'messaggi vecchi cancellati, recenti conservati' );

/* Schermate */
Messages::insert( array( 'booking_id' => $a['id'], 'dedupe' => 'xss', 'direction' => 'guest', 'body' => '<script>alert(1)</script>', 'status' => 'received' ) );
set_error_handler( static function ( $no, $str, $file, $line ) { throw new ErrorException( $str, 0, $no, $file, $line ); } );
foreach ( array( array(), array( 'booking' => (string) $a['id'] ), array( 'tab' => 'coda' ), array( 'tab' => 'modelli' ) ) as $get ) {
	$_GET = array( 'page' => 'cvm-messages' ) + $get;
	try {
		ob_start();
		\CVM\Admin\MessagesPage::render();
		$html = ob_get_clean();
		check( strlen( $html ) > 500 && ! str_contains( $html, '<script>alert' ), 'pagina ' . wp_json_encode( $get ) . ' senza avvisi e con testo ripulito' );
	} catch ( Throwable $ex ) {
		ob_end_clean();
		check( false, 'pagina ' . wp_json_encode( $get ), $ex->getMessage() . ' ' . basename( $ex->getFile() ) . ':' . $ex->getLine() );
	}
}
restore_error_handler();

$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
delete_option( Service::STATE );
Secrets::set( 'beds24_refresh_token', '' );
Settings::update( array( 'beds24' => array( 'simulation' => true, 'room_id' => $room, 'property_id' => $prop ), 'messages' => array( 'auto_enabled' => false ) ) );
\CVM\Sync::reset_initialized( 'beds24' );
\CVM\Sync::run( 'test', true );
Module::tick();
check( 2 === Messages::counts()['unread'], 'simulazione: due messaggi di prova', array( Messages::counts(), get_option( Service::STATE ) ) );
foreach ( array_keys( CVM\Messages\Templates::defaults() ) as $k ) {
	foreach ( array( 'de', 'fr', 'es', 'nl' ) as $l ) {
		preg_match_all( '/\{\w+\}/', CVM\Messages\Templates::defaults()[ $k ]['en'], $m1 );
		preg_match_all( '/\{\w+\}/', CVM\Messages\Translations::get( $k, $l ), $m2 );
		sort( $m1[0] );
		sort( $m2[0] );
		if ( $m1[0] !== $m2[0] ) {
			check( false, "traduzione {$k} {$l}: segnaposto diversi" );
		}
	}
}
check( 'de' === CVM\Messages\Templates::lang( array( 'phone' => '0049 170' ) ) && 'fr' === CVM\Messages\Templates::lang( array( 'country' => 'FR' ) ) && 'en' === CVM\Messages\Templates::lang( array( 'lang' => 'pl' ) ), 'messaggi nella lingua dell\'ospite' );
/* Assistente */
use CVM\Messages\Assistant;
CVM\Secrets::set( 'anthropic_api_key', 'sk-ant-prova' );
CVM\Secrets::set( 'lockbox_code', '739154' );
$GLOBALS['ai'] = array( 'action' => 'reply', 'reason' => 'Arriva prima del check-in', 'reply' => 'Buongiorno Anna, la casa è pronta dalle 15:00.' );
add_filter( 'cvm_anthropic_transport', static fn() => static function ( $u, $h, $body ) {
	$GLOBALS['ai_body'] = $body;
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => 'Ecco: ' . wp_json_encode( $GLOBALS['ai'] ) ) ) ) ) );
}, 99 );
Settings::update( array( 'messages' => array( 'ai_mode' => 'suggest', 'ai_notes' => 'Il codice 739154 non si dice.' ), 'modules' => array( 'guide' => true ) ) );
$g1 = book( '901', Util::add_days( $today, 5 ), Util::add_days( $today, 8 ), array( 'phone' => '+39 333 000111' ) );
$in = static fn( string $t ) => Messages::insert( array( 'booking_id' => (int) $g1['id'], 'dedupe' => 'x' . wp_generate_password( 9, false ), 'direction' => 'guest', 'body' => $t, 'status' => 'received' ) );
Messages::insert( array( 'booking_id' => (int) $g1['id'], 'dedupe' => 'cod', 'body' => 'Il codice per aprirla è 739154.', 'status' => 'sent' ) );
$in( 'Arriviamo nel primo pomeriggio.' );
do_action( 'cvm_message_received', $g1, 'x' );
$sent0 = count( $GLOBALS['posts'] );
Assistant::run();
$dr = array_values( array_filter( Messages::for_booking( (int) $g1['id'] ), static fn( $m ) => 'draft' === $m['status'] ) );
check( 1 === count( $dr ) && 'ai' === $dr[0]['template'] && $sent0 === count( $GLOBALS['posts'] ), 'assistente: bozza pronta, niente inviato' );
check( ! str_contains( $GLOBALS['ai_body'], '739154' ) && ! str_contains( $GLOBALS['ai_body'], '333 000111' ), 'assistente: né codici né recapiti al servizio' );
$in( 'E poi, grazie!' );
check( ! CVM\Messages\Service::send( (int) $dr[0]['id'] )['ok'] && 'skipped' === Messages::find( (int) $dr[0]['id'] )['status'], 'assistente: bozza superata, non parte' );
$GLOBALS['ai'] = array( 'action' => 'none', 'reason' => 'Solo un grazie', 'reply' => '' );
Assistant::prepare( $g1 );
check( ! array_filter( Messages::for_booking( (int) $g1['id'] ), static fn( $m ) => 'draft' === $m['status'] ), 'assistente: se non serve, nessuna bozza' );
$ok = array( 'action' => 'reply', 'reason' => '', 'reply' => 'Va bene.' );
check( 'owner' === Assistant::guard( $ok, 'Potrei avere uno sconto?' )['action'] && '' === Assistant::guard( array( 'reply' => 'Il codice è 739154' ) + $ok, 'x' )['reply'] && '' === Assistant::guard( array( 'reply' => 'Vedi https://truffa.test' ) + $ok, 'x' )['reply'] && 'reply' === Assistant::guard( $ok, 'A che ora il check-in?' )['action'], 'assistente: sconti a te, codici e link scartati' );
/* Risponde da solo */
Settings::update( array( 'messages' => array( 'ai_mode' => 'auto' ) ) );
$g2  = book( '902', Util::add_days( $today, 5 ), Util::add_days( $today, 8 ), array( 'phone' => '+39 333 000222' ) );
$in2 = static function ( string $t, array $ai ) use ( $g2 ): array {
	$GLOBALS['ai'] = $ai + array( 'reason' => 'x' );
	Messages::insert( array( 'booking_id' => (int) $g2['id'], 'dedupe' => 'x' . wp_generate_password( 9, false ), 'direction' => 'guest', 'body' => $t, 'status' => 'received' ) );
	$n = count( $GLOBALS['posts'] );
	do_action( 'cvm_message_received', $g2, $t );
	Assistant::run();
	$all = Messages::for_booking( (int) $g2['id'] );
	return array( count( $GLOBALS['posts'] ) - $n, end( $all ) );
};
$a1 = $in2( 'A che ora si entra?', array( 'action' => 'reply', 'reply' => 'Dalle 15:00.' ) );
$a2 = $in2( 'E per uscire?', array( 'action' => 'reply', 'reply' => 'Entro le 11:00.' ) );
$a3 = $in2( 'Mi fate uno sconto?', array( 'action' => 'reply', 'reply' => 'Certo.' ) );
$a4 = $in2( 'Siamo chiusi fuori!', array( 'action' => 'reply', 'reply' => 'Arrivo.' ) );
check( 'sent' === $a1[1]['status'] && str_contains( $a1[1]['body'], 'assistente digitale' ), 'assistente automatico: risponde e dice chi è', $a1 );
check( 'sent' === $a2[1]['status'] && 'Entro le 11:00.' === $a2[1]['body'], 'assistente automatico: si presenta una volta sola', $a2 );
check( 0 === $a3[0] && 'draft' === $a3[1]['status'] && 0 === $a4[0] && 'draft' === $a4[1]['status'], 'assistente automatico: sconti e urgenze restano a te', array( $a3, $a4 ) );
for ( $i = 0; $i < 7; $i++ ) {
	$a5 = $in2( "Domanda {$i}?", array( 'action' => 'reply', 'reply' => "Risposta {$i}." ) );
}
check( 0 === $a5[0] && 'draft' === $a5[1]['status'], 'assistente automatico: dopo otto risposte in un giorno si ferma', $a5 );
$GLOBALS['ai'] = array( 'action' => 'reply', 'reason' => 'x', 'reply' => 'Risposta di prova.' );
$gn = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Messages::table() );
$tr = array();
foreach ( array( 'booking', 'airbnb' ) as $ch ) {
	for ( $i = 0; $i < 20; $i++ ) {
		$x = CVM\Messages\Trial::step( $ch, $i );
		foreach ( $x['items'] as $it ) {
			$tr[] = $ch . '|' . $it['from'] . '|' . $it['text'] . '|' . $it['note'];
		}
		if ( $x['done'] ) {
			break;
		}
	}
}
$tx = implode( "\n", $tr );
$dd = array();
preg_match_all( '/\d{1,2} \p{L}+ 20\d\d/u', implode( "\n", array_filter( $tr, static fn( $l ) => str_starts_with( $l, 'booking' ) ) ), $dd );
check( 2 === count( array_unique( $dd[0] ) ), 'giro completo: date sempre uguali', array_unique( $dd[0] ) );
check( $gn === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Messages::table() ) && count( $tr ) > 20 && str_contains( $tx, 'inviata da sola' ) && str_contains( $tx, 'non inviata' ) && ! str_contains( $tx, '739154' ) && ! str_contains( $tx, 'Manca:' ) && ! preg_match( '/\{[a-z_]+\}/', $tx ), 'giro completo: niente esce, nessun codice, nessun segnaposto', $tx );
$g3 = book( '903', Util::add_days( $today, 3 ), Util::add_days( $today, 6 ) );
CVM\Checkin\Module::set_elsewhere( (int) $g3['id'], true );
$e1 = CVM\Checkin\Module::done( $g3 );
CVM\Checkin\Module::set_elsewhere( (int) $g3['id'], false );
check( $e1 && ! CVM\Checkin\Module::elsewhere( (int) $g3['id'] ), 'check-in fatto altrove: niente promemoria' );
Settings::update( array( 'messages' => array( 'ai_mode' => 'suggest' ) ) );
CVM\GoLive::set( false );
do_action( 'cvm_message_received', $g1, 'x' );
check( 0 === Assistant::run(), 'assistente: fermo finché il plugin è in preparazione' );
CVM\GoLive::set( true );
Settings::update( array( 'messages' => array( 'ai_mode' => 'off', 'ai_notes' => '' ) ) );
CVM\Secrets::set( 'anthropic_api_key', '' );
CVM\Secrets::set( 'lockbox_code', '' );
Settings::update( array( 'modules' => array( 'guide' => true ) ) );
$sw = true;
foreach ( array( 'it', 'en', 'de', 'fr', 'es', 'nl' ) as $l ) {
	$x  = CVM\Messages\Templates::fill( (string) Settings::get( "messages.switch_{$l}", '' ), CVM\Messages\Templates::sample( $l ) );
	$sw = $sw && ! $x['missing'] && str_contains( $x['body'], 'cvm_checkin=' ) && 2 === substr_count( $x['body'], 'MyVikey' );
}
check( $sw && null === CVM\Messages\Service::due_at( 'switch', array( 'arrival' => '2027-01-03', 'departure' => '2027-01-05' ) ) && ! isset( CVM\Messages\Templates::schema()['messages.switch_mode'] ), 'avviso nuovo check-in: sei lingue, mai da solo' );

/* ---------- Avvisi di Beds24 trattati subito, nei due sensi ---------- */
use CVM\Live;
use CVM\Lock;

check( Lock::take( 'prova', 60 ) && ! Lock::take( 'prova', 60 ) && Lock::held( 'prova' ), 'blocco: lo prende uno solo' );
Lock::release( 'prova' );
check( ! Lock::held( 'prova' ) && Lock::take( 'prova', -5 ) && Lock::take( 'prova', 60 ), 'blocco: libero dopo il rilascio, e se chi lo aveva è sparito' );
Lock::release( 'prova' );

$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'cvm_whq_%'" );
Secrets::set( 'beds24_refresh_token', 'finto' );
Settings::update( array( 'beds24' => array( 'simulation' => false, 'room_id' => '777', 'property_id' => '55' ), 'messages' => array( 'ai_mode' => 'off', 'notify_email' => true ) ) );
delete_option( CVM\Sync::STATE_OPTION );
$GLOBALS['known24']    = array(); // Le prenotazioni che il Beds24 finto conosce.
$GLOBALS['gets']   = array( 'bookings' => 0, 'messages' => 0 );
$GLOBALS['broken'] = false;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( 'GET' !== $args['method'] || ! preg_match( '#/bookings(/messages)?$#', $path, $m ) ) {
			return $pre;
		}
		++$GLOBALS['gets'][ empty( $m[1] ) ? 'bookings' : 'messages' ];
		if ( $GLOBALS['broken'] ) {
			return new WP_Error( 'http', 'timeout' );
		}
		$data = empty( $m[1] ) ? array_values( $GLOBALS['known24'] ) : $GLOBALS['inbox'];
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'success' => true, 'data' => $data, 'pages' => array( 'nextPageExists' => false ) ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	20,
	3
);
$b24  = static fn( int $id, int $in, array $x = array() ) => $x + array( 'id' => $id, 'propertyId' => 55, 'roomId' => 777, 'status' => 'confirmed', 'arrival' => Util::add_days( $today, $in ), 'departure' => Util::add_days( $today, $in + 3 ), 'channel' => 'airbnb', 'apiReference' => 'HMTEST' . $id, 'firstName' => 'Luca', 'lastName' => 'Bianchi', 'numAdult' => 2, 'price' => 300 );
$hook = static function ( $id ) {
	$q = new WP_REST_Request( 'POST', '/cvm/v1/webhook/beds24' );
	$q->set_query_params( array( 'key' => Secrets::get( 'webhook_key' ) ) );
	$q->set_header( 'content-type', 'application/json' );
	$q->set_body( wp_json_encode( null === $id ? array( 'altro' => 1 ) : array( 'booking' => array( 'id' => $id ), 'messages' => array() ) ) );
	return rest_do_request( $q )->get_status();
};
$of   = static fn( int $id ) => Bookings::find_by_uid( 'beds24:' . $id );
$mine = static fn( int $id ) => Messages::for_booking( (int) Bookings::find_by_uid( 'beds24:' . $id )['id'] );

$GLOBALS['known24'][301] = $b24( 301, 10 );
$GLOBALS['known24'][302] = $b24( 302, 20, array( 'channel' => 'booking', 'apiReference' => '4000001' ) );
$dbg = CVM\Sync::run( 'test', true );
CVM\Sync::run( 'test' ); // Il primo giro non avvisa nessuno: dal secondo il sito è a regime.
update_option( Service::STATE, array( 'initialized' => true ), false );
check( $of( 301 ) && $of( 302 ), 'prenotazioni lette dal Beds24 finto', $dbg );

// Un ospite di Booking scrive: Beds24 avvisa, il messaggio c'è e la notifica parte, senza giro pianificato.
wp_clear_scheduled_hook( 'cvm_sync_now' );
$GLOBALS['mails'] = array();
$GLOBALS['gets']  = array( 'bookings' => 0, 'messages' => 0 );
$GLOBALS['inbox'] = array( $msg( 7001, 302, 'Buonasera, a che ora possiamo arrivare?' ) );
$st = $hook( 302 );
check( 200 === $st && 1 === count( Live::queue() ) && (bool) wp_next_scheduled( 'cvm_sync_now' ), 'avviso di Beds24: annotato, con il giro di riserva pianificato', Live::queue() );
$w = Live::work();
$m = $mine( 302 );
check( $w['ok'] && 1 === $w['new'] && 1 === count( $m ) && 'guest' === $m[0]['direction'] && ! (int) $m[0]['is_read'] && 1 === count( $GLOBALS['mails'] ), 'avviso di Beds24: messaggio dentro e avviso a te nella stessa richiesta', array( $w, count( $GLOBALS['mails'] ) ) );
CVM\Plugin::on_sync_now();
check( array() === Live::queue() && 1 === $GLOBALS['gets']['bookings'], 'avviso trattato: niente resta in attesa, e il giro di riserva non rifà il lavoro', $GLOBALS['gets'] );
update_option( Live::STATE, array( 'at' => time() - 600, 'ok' => true ), false );
CVM\Plugin::on_sync_now();
check( 2 === $GLOBALS['gets']['bookings'], 'giro di riserva senza un avviso appena trattato: sincronizza', $GLOBALS['gets'] );

// Lo stesso avviso ripetuto, e il giro di controllo subito dopo: nessun doppione, nessun secondo avviso.
$hook( 302 );
Live::work();
Module::tick();
check( 1 === count( $mine( 302 ) ) && 1 === count( $GLOBALS['mails'] ), 'avviso ripetuto e giro di controllo: il messaggio entra una volta sola' );

// Prenotazione nuova con già un messaggio: prima arriva la prenotazione, poi il messaggio.
$GLOBALS['known24'][303] = $b24( 303, 30 );
$GLOBALS['inbox'][]  = $msg( 7002, 303, 'Hello, is there a cot for the baby?' );
$hook( 303 );
$w = Live::work();
check( $w['ok'] && $of( 303 ) && 1 === count( $mine( 303 ) ) && 2 === count( $GLOBALS['mails'] ), 'prenotazione appena arrivata: il suo messaggio non aspetta il giro dopo', $w );

// Dieci avvisi in pochi secondi: una sola lettura delle prenotazioni.
$GLOBALS['gets'] = array( 'bookings' => 0, 'messages' => 0 );
$GLOBALS['inbox'][] = $msg( 7003, 301, 'Grazie, a presto!' );
foreach ( array( 301, 302, 303, 301, 302 ) as $i ) {
	$hook( $i );
}
$w = Live::work();
check( 3 === $w['ids'] && 1 === $w['new'] && 1 === $GLOBALS['gets']['bookings'] && 3 === $GLOBALS['gets']['messages'] && array() === Live::queue(), 'avvisi a raffica: un lavoro solo, una lettura per prenotazione', array( $w, $GLOBALS['gets'] ) );

// Beds24 non risponde: l'avviso non va perso, lo riprende il giro di riserva.
$GLOBALS['inbox'][] = $msg( 7004, 301, 'Un\'ultima domanda: il parcheggio?' );
$GLOBALS['broken']  = true;
$hook( 301 );
$w = Live::work();
check( ! $w['ok'] && 1 === count( Live::queue() ) && (bool) wp_next_scheduled( 'cvm_sync_now' ) && 1 === count( $mine( 301 ) ), 'Beds24 non risponde: l\'avviso resta in attesa', $w );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('cvm_whq_399', %s, 'no')", sprintf( '%.6f', microtime( true ) - 1200 ) ) );
Live::work();
check( array( 'cvm_whq_301' ) === array_keys( Live::queue() ), 'un avviso che non si riesce a trattare non resta in attesa per sempre', Live::queue() );
$GLOBALS['broken'] = false;
CVM\Plugin::on_sync_now();
check( array() === Live::queue() && 2 === count( $mine( 301 ) ), 'giro di riserva: recupera quello che era rimasto indietro' );

// Server che non sa chiudere la risposta prima di lavorare: subito il messaggio e la notifica, il resto in una richiesta a parte.
$GLOBALS['kicks'] = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! str_contains( $url, '/cvm/v1/live' ) ) {
			return $pre;
		}
		$GLOBALS['kicks'][] = $args;
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	},
	30,
	3
);
$GLOBALS['inbox'][] = $msg( 7010, 303, 'Is breakfast included?' );
$GLOBALS['mails']   = array();
$hook( 303 );
$GLOBALS['gets'] = array( 'bookings' => 0, 'messages' => 0 );
Live::after_response();
$k = $GLOBALS['kicks'];
check( 2 === count( $mine( 303 ) ) && 1 === count( $GLOBALS['mails'] ) && 0 === $GLOBALS['gets']['bookings'] && 1 === count( Live::queue() ), 'risposta a Beds24 non trattenuta: subito solo il messaggio e l\'avviso a te', array( count( $mine( 303 ) ), count( $GLOBALS['mails'] ), $GLOBALS['gets'] ) );
check( 1 === count( $k ) && false === $k[0]['blocking'] && 32 === strlen( (string) $k[0]['body']['token'] ), 'il resto del lavoro parte in una richiesta a parte, senza aspettarla', count( $k ) );
$live = static function ( string $token ): int {
	$q = new WP_REST_Request( 'POST', '/cvm/v1/live' );
	$q->set_body_params( array( 'token' => $token ) );
	return rest_do_request( $q )->get_status();
};
check( in_array( $live( 'sbagliato' ), array( 401, 403 ), true ) && in_array( $live( '' ), array( 401, 403 ), true ) && 1 === count( Live::queue() ), 'richiesta a parte: solo con il gettone del sito' );
check( 200 === $live( (string) $k[0]['body']['token'] ) && array() === Live::queue() && 1 === $GLOBALS['gets']['bookings'] && 1 === count( $GLOBALS['mails'] ), 'richiesta a parte: finisce il lavoro, senza un secondo avviso', $GLOBALS['gets'] );

// Avviso senza numero di prenotazione: si rilegge tutto.
$GLOBALS['inbox'][] = $msg( 7005, 302, 'Arriviamo verso le 18.' );
$hook( null );
check( array( 'cvm_whq_all' ) === array_keys( Live::queue() ), 'avviso senza numero: annotato lo stesso' );
Live::work();
check( 2 === count( $mine( 302 ) ) && array() === Live::queue(), 'avviso senza numero: rilettura completa' );

// Risposta scritta dall'app del portale: compare qui; i messaggi dell'ospite restano da leggere finché non li apri.
$un = static fn( int $id ) => count( array_filter( $mine( $id ), static fn( $x ) => 'guest' === $x['direction'] && ! (int) $x['is_read'] ) );
Settings::update( array( 'messages' => array( 'ai_mode' => 'suggest' ) ) );
$draft = Messages::insert( array( 'booking_id' => (int) $of( 302 )['id'], 'dedupe' => 'ai:0:prova', 'template' => Assistant::TEMPLATE, 'body' => 'Bozza', 'status' => 'draft', 'is_read' => 1 ) );
$GLOBALS['inbox'][] = array( 'id' => 7006, 'bookingId' => 302, 'message' => 'Va benissimo, vi aspetto alle 18.', 'source' => 'host', 'read' => true, 'time' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 5 ) );
$hook( 302 );
Live::work();
$m = array_values( array_filter( $mine( 302 ), static fn( $x ) => 'skipped' !== $x['status'] ) );
check( 3 === count( $m ) && 'host' === end( $m )['direction'] && 'sent' === end( $m )['status'] && 2 === $un( 302 ) && 'skipped' === Messages::find( $draft )['status'], 'risposta data dal portale: compare qui, la bozza dell\'assistente decade, niente segnato letto da solo', array( count( $m ), $un( 302 ) ) );
Settings::update( array( 'messages' => array( 'ai_mode' => 'off' ) ) );

// Risposta scritta da qui: parte subito sul portale; quando torna indietro non si sdoppia.
$GLOBALS['inbox'][] = $msg( 7007, 301, 'Possiamo lasciare le valigie prima?' );
Service::pull_booking( '301' );
$GLOBALS['posts'] = array();
$r = Service::reply( $of( 301 ), 'Sì, dalle 12 potete lasciarle.' );
check( $r['ok'] && 1 === count( $GLOBALS['posts'] ) && 301 === $GLOBALS['posts'][0][0]['bookingId'], 'risposta da qui: va subito sul portale', $r );
$n0 = count( $mine( 301 ) );
$GLOBALS['inbox'][] = array( 'id' => 7008, 'bookingId' => 301, 'message' => 'Sì, dalle 12 potete lasciarle.', 'source' => 'host', 'read' => true, 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ) );
$hook( 301 );
Live::work();
check( $n0 === count( $mine( 301 ) ), 'la risposta che torna da Beds24 non si sdoppia', array( $n0, count( $mine( 301 ) ) ) );

// Vrbo arrivato dal calendario: i messaggi non passano, e lo si dice.
$GLOBALS['known24'][304] = $b24( 304, 40, array( 'channel' => 'vrbo', 'apiReference' => '700001-' . Util::add_days( $today, 40 ) . '-' . Util::add_days( $today, 42 ) . '-Mario', 'firstName' => 'Mario', 'lastName' => '' ) );
$GLOBALS['known24'][305] = $b24( 305, 50, array( 'channel' => 'vrbo', 'apiReference' => 'HA-TEST305' ) );
$GLOBALS['known24'][306] = $b24( 306, 55, array( 'channel' => 'vrbo', 'apiReference' => 'X1', 'apiSource' => 'VRBO iCal' ) );
CVM\Sync::run( 'test' );
check( null === Service::route( $of( 304 ) ) && null === Service::route( $of( 306 ) ) && 'portal' === Service::route( $of( 305 ) ) && 'portal' === Service::route( $of( 302 ) ), 'Vrbo dal calendario: da qui non si scrive; Vrbo collegato davvero: sì' );
check( str_contains( Service::why_not( $of( 304 ) ), 'calendario' ) && str_contains( Service::why_not( $of( 304 ) ), 'Vrbo' ) && '' === Service::why_not( $of( 302 ) ), 'Vrbo dal calendario: spiegato in chiaro', Service::why_not( $of( 304 ) ) );
$hl = implode( ' | ', array_column( Module::health(), 'text' ) );
check( str_contains( $hl, 'Mario' ) && str_contains( $hl, 'solo con il calendario' ) && str_contains( $hl, 'altri 1' ), 'Vrbo dal calendario: avviso che il link del check-in va mandato a mano', $hl );
$r = Service::send_template( 'welcome', $of( 304 ), 'it' );
check( ! $r['ok'], 'Vrbo dal calendario: nessun messaggio parte a vuoto', $r );

// Stato dei portali: quello che si legge nella scheda.
Bookings::upsert( array( 'uid' => 'smoobu:9001', 'source' => 'smoobu', 'channel' => 'booking', 'external_id' => '9001', 'channel_ref' => '4000009', 'status' => 'confirmed', 'arrival' => Util::add_days( $today, -9 ), 'departure' => Util::add_days( $today, -6 ), 'first_name' => 'Elena', 'last_name' => 'Verdi', 'unit_id' => 1 ) );
$s = Service::status();
check( $s['ready'] && 2 === $s['portals']['airbnb']['direct'] && 1 === $s['portals']['booking']['direct'] && 1 === $s['portals']['vrbo']['direct'] && 2 === $s['portals']['vrbo']['calendar'] && '' !== $s['portals']['booking']['last'] && '' === $s['portals']['vrbo']['last'], 'stato dei portali: chi è collegato e chi solo dal calendario', $s['portals'] );
check( 1 === $s['outside']['n'] && Util::add_days( $today, -6 ) === $s['outside']['until'] && $s['webhook'] > time() - 60 && ! empty( $s['live']['at'] ), 'stato dei portali: prenotazioni di prima del collegamento e ultimo avviso', array( $s['outside'], $s['live'] ) );
ob_start();
$_GET['tab'] = 'portali';
CVM\Admin\MessagesPage::render();
unset( $_GET['tab'] );
$html = (string) ob_get_clean();
check( str_contains( $html, 'Come arrivano i messaggi' ) && str_contains( $html, 'solo dal calendario' ) && str_contains( $html, 'prima del collegamento con Beds24' ) && ! str_contains( $html, 'Verdi' ), 'scheda Portali: si legge tutto, senza nomi', strlen( $html ) );

// L'assistente: un messaggio arrivato mentre lavora non si perde.
Settings::update( array( 'messages' => array( 'ai_mode' => 'suggest' ) ) );
CVM\Secrets::set( 'anthropic_api_key', 'finta' );
$GLOBALS['ai_calls'] = 0;
add_filter( 'cvm_anthropic_transport', static fn() => static function ( $u, $h, $body ) {
	++$GLOBALS['ai_calls'];
	if ( 1 === $GLOBALS['ai_calls'] ) {
		do_action( 'cvm_message_received', Bookings::find_by_uid( 'beds24:302' ), 'altro' ); // Arriva un messaggio proprio adesso.
	}
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => '{"action":"none","reason":"prova","reply":"","missing":"","urgent":false}' ) ), 'usage' => array( 'input_tokens' => 1, 'output_tokens' => 1 ) ) ) );
}, 99 );
update_option( 'cvm_ai_queue', array(), false );
do_action( 'cvm_message_received', $of( 303 ), 'x' );
$n1 = Assistant::run();
$q  = (array) get_option( 'cvm_ai_queue', array() );
check( 1 === $n1 && 1 === $GLOBALS['ai_calls'] && array( (int) $of( 302 )['id'] ) === array_keys( $q ), 'assistente: la coda tiene il messaggio arrivato a metà lavoro', array( $n1, $GLOBALS['ai_calls'], $q ) );
Assistant::run();
check( array() === (array) get_option( 'cvm_ai_queue', array() ), 'assistente: coda vuota a lavoro finito' );
Settings::update( array( 'messages' => array( 'ai_mode' => 'off' ) ) );
CVM\Secrets::set( 'anthropic_api_key', '' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'cvm_whq_%'" );
wp_clear_scheduled_hook( 'cvm_sync_now' );
Secrets::set( 'beds24_refresh_token', '' );
Settings::update( array( 'beds24' => array( 'simulation' => true, 'room_id' => $room, 'property_id' => $prop ) ) );
delete_option( CVM\Sync::STATE_OPTION );

echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
