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
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
