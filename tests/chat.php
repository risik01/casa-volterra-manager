<?php
/** Test della chat nella guida, con un Claude finto. Solo su un sito di prova. Uso: php tests/chat.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/admin.php';
use CVM\Guide\{Chat, Page, Service, Store};
use CVM\Messages\Cards;
use CVM\Repo\Bookings;
use CVM\{GoLive, Secrets, Settings, Util};
$GLOBALS['p'] = $GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function ask( array $x ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/guide/chat' );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $x ) );
	return rest_do_request( $r );
}
global $wpdb;
$keep = array( get_option( 'cvm_golive' ), get_option( Store::OPTION ), get_option( 'cvm_settings' ), get_option( 'cvm_secrets' ) );
$GLOBALS['mail'] = array();
$GLOBALS['mail_ok'] = true;
add_filter( 'pre_wp_mail', static function ( $n, $a ) { $GLOBALS['mail'][] = $a; return $GLOBALS['mail_ok']; }, 10, 2 );
$GLOBALS['ai'] = array( 'action' => 'reply', 'urgent' => false, 'reason' => 'ok', 'missing' => '', 'reply' => 'Il parcheggio è a 150 metri.' );
add_filter( 'cvm_anthropic_transport', static fn() => static function ( $u, $h, $body ) {
	$GLOBALS['sent'] = $body;
	return $GLOBALS['ai'] ? array( 'status' => 200, 'body' => wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $GLOBALS['ai'] ) ) ) ) ) ) : array( 'status' => 400, 'body' => '{"error":{"message":"credito finito"}}' );
}, 99 );
GoLive::set( true );
Settings::update( array( 'modules' => array( 'guide' => true, 'checkin' => true, 'messages' => true ) ) );
Secrets::set( 'anthropic_api_key', 'sk-ant-prova' );
Secrets::set( 'lockbox_code', '739154' );
Secrets::set( 'wifi_password', 'segretissima' );
Store::save( array( 'settings' => array( 'source' => 'it', 'langs' => array( 'en', 'de' ), 'chat_max' => 5, 'chat_name' => 'Sofia' ), 'sections' => array( array( 'id' => 'wifi', 'title' => 'Wi-Fi', 'active' => true, 'body' => '<p>{wifi_password} {lockbox_code} segretissima</p>' ) ) ) );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Chat::table() );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cvm_chat_told%'" );
wp_cache_flush();
$t    = Util::today();
$book = static fn( string $u, int $a, int $d, array $x = array() ): array => Bookings::find( Bookings::upsert( $x + array( 'uid' => "beds24:{$u}", 'source' => 'beds24', 'channel' => 'airbnb', 'external_id' => $u, 'status' => 'confirmed', 'arrival' => Util::add_days( $t, $a ), 'departure' => Util::add_days( $t, $d ), 'first_name' => 'Anna', 'last_name' => 'Rossi', 'phone' => '+39 333 000111', 'email' => 'anna@example.org', 'adults' => 2 ) )['id'] );
$b    = $book( 'c1', -1, 3 );
$tok  = Service::token( $b );
wp_set_current_user( 0 );
check( 404 === ask( array( 'token' => $tok, 'text' => 'Ciao' ) )->get_status(), 'guida chiusa: niente chat' );
Service::set_unlocked( (int) $b['id'], true );
$b = Bookings::find( (int) $b['id'] );
$r = ask( array( 'token' => $tok, 'text' => 'Dove parcheggio?' ) )->get_data();
check( $r['ok'] && 'Il parcheggio è a 150 metri.' === $r['reply'] && '' === $r['note'] && ! isset( $r['why'] ) && 2 === Chat::count( (int) $b['id'] ), 'risponde e salva la conversazione', $r );
check( ! preg_match( '/739154|segretissima|333 000111|anna@example|Rossi/', $GLOBALS['sent'] ), 'né codici, né password, né recapiti al servizio' );
check( array() === $GLOBALS['mail'], 'domanda semplice: nessun avviso' );
$GLOBALS['ai'] = array( 'action' => 'owner', 'reason' => 'Chiede di uscire tardi', 'reply' => 'Il check-out è entro le 11:00, decidono gli host.' ) + $GLOBALS['ai'];
$r = ask( array( 'token' => $tok, 'text' => 'Possiamo uscire alle 13?' ) )->get_data();
check( 'told' === $r['note'] && 1 === count( $GLOBALS['mail'] ) && str_contains( $GLOBALS['mail'][0]['subject'], 'Anna Rossi' ), 'serve una decisione: avviso a chi gestisce', $r );
ask( array( 'token' => $tok, 'text' => 'Allora?' ) );
check( 1 === count( $GLOBALS['mail'] ), 'niente raffica di email' );
$GLOBALS['ai']['reply'] = 'Il codice è 739154.';
$r = ask( array( 'token' => $tok, 'text' => 'Che codice ha la cassetta?' ) )->get_data();
check( '' === $r['reply'] && 'told' === $r['note'], 'una risposta con il codice non esce', $r );
$GLOBALS['ai'] = null;
$x = ask( array( 'token' => $tok, 'text' => 'Siamo chiusi fuori!' ) );
check( 502 === $x->get_status() && 'told' === $x->get_data()['note'] && str_contains( end( $GLOBALS['mail'] )['subject'], 'URGENTE' ), 'servizio fermo: l\'urgenza ti arriva lo stesso', $x->get_data() );
$n = count( $GLOBALS['mail'] );
$x = ask( array( 'token' => $tok, 'text' => 'Un\'altra' ) );
check( 429 === $x->get_status() && 'limit' === $x->get_data()['code'] && $n === count( $GLOBALS['mail'] ), 'limite giornaliero per prenotazione' );
$x = ask( array( 'token' => $tok, 'text' => 'C\'è odore di gas' ) );
check( 429 === $x->get_status() && 'told' === $x->get_data()['note'] && $n + 1 === count( $GLOBALS['mail'] ), 'oltre il limite un pericolo passa comunque' );
$b2 = $book( 'c2', 5, 8 );
Service::set_unlocked( (int) $b2['id'], true );
$GLOBALS['mail_ok'] = false;
delete_option( 'cvm_push' );
$x = ask( array( 'token' => Service::token( $b2 ), 'text' => 'Culla?' ) )->get_data();
check( 'write' === $x['note'], 'avviso non partito: non dice di averti avvisato', $x );
$GLOBALS['mail_ok'] = true;
check( 422 === ask( array( 'token' => Service::token( $b2 ), 'text' => str_repeat( 'a', 700 ) ) )->get_status() && 422 === ask( array( 'token' => Service::token( $b2 ), 'text' => array( 'x' ) ) )->get_status() && 404 === ask( array( 'token' => 'preview', 'text' => 'x' ) )->get_status() && 404 === ask( array( 'token' => str_repeat( 'a', 32 ), 'text' => 'x' ) )->get_status(), 'testi e indirizzi non validi rifiutati' );
$h = Page::html( Bookings::find( (int) $b['id'] ), $tok, 'de' );
check( str_contains( $h, 'Fragen Sie Sofia' ) && str_contains( $h, 'data-chat' ) && ! str_contains( (string) strstr( $h, 'data-chat' ), '"nonce":"' . wp_create_nonce( 'wp_rest' ) ), 'riquadro nella guida, nella lingua dell\'ospite' );
GoLive::set( false );
check( ! Chat::available( $b ) && 404 === ask( array( 'token' => $tok, 'text' => 'Ciao' ) )->get_status(), 'plugin in preparazione: chat chiusa agli ospiti' );
GoLive::set( true );
$old = $book( 'c3', -40, -37 );
Service::set_unlocked( (int) $old['id'], true );
check( 404 === ask( array( 'token' => Service::token( $old ), 'text' => 'Ciao' ) )->get_status(), 'soggiorno finito: il link non funziona più' );
wp_set_current_user( 1 );
$GLOBALS['ai'] = array( 'action' => 'reply', 'urgent' => false, 'reason' => 'ok', 'missing' => 'Ferro da stiro', 'reply' => 'Ciao!' );
$c = Chat::count( 0 );
$x = ask( array( 'token' => 'preview', 'text' => 'Ciao', 'fase' => 'during', 'log' => array( array( 'from' => 'guest', 'text' => 'prima' ) ) ) )->get_data();
check( $x['ok'] && isset( $x['why'] ) && $c === Chat::count( 0 ) && str_contains( $GLOBALS['sent'], 'prima' ), 'anteprima: risponde senza salvare', $x );
foreach ( array( 'app/threads', 'app/chat/' . $b['id'], 'app/guest/' . $b['id'] ) as $u ) {
	$q = rest_do_request( new WP_REST_Request( 'GET', '/cvm/v1/admin/' . $u ) );
	check( 200 === $q->get_status() && str_contains( wp_json_encode( $q->get_data() ), 'chat' ) || str_contains( $u, 'chat' ) && count( $q->get_data()['flow'] ) > 3, "app: {$u}" );
}
$_GET = array( 'page' => 'cvm-messages', 'tab' => 'chat' );
ob_start();
CVM\Admin\MessagesPage::render();
$o = ob_get_clean();
check( str_contains( $o, 'chat-' . $b['id'] ) && str_contains( $o, 'uscire alle 13' ), 'pagina Chat della guida' );
$wpdb->update( Bookings::table(), array( 'departure' => '2020-01-05' ), array( 'id' => (int) $b2['id'] ) );
Chat::prune();
check( 0 === Chat::count( (int) $b2['id'] ) && Chat::count( (int) $b['id'] ) > 0, 'conversazioni vecchie cancellate con i messaggi' );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Chat::table() );
delete_option( Cards::GAPS );
update_option( 'cvm_golive', $keep[0] );
update_option( Store::OPTION, $keep[1] ?: array(), false );
update_option( 'cvm_settings', $keep[2] );
update_option( 'cvm_secrets', $keep[3] ?: array(), false );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
