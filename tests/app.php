<?php
/**
 * Test dell'app e delle notifiche. Solo su un sito di prova.
 * Uso: php tests/app.php /percorso/di/wp-load.php
 */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];

use CVM\App\Module;
use CVM\App\Push;
use CVM\Messages\Assistant;
use CVM\Messages\Cards;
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
function rest( string $m, string $route, array $body = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $m, '/cvm/v1/admin/' . $route );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $body ) );
	return rest_do_request( $r );
}
/** Un telefono finto: le sue chiavi e la decifratura come la fa il browser (RFC 8291). */
$ua   = openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) );
$ec   = openssl_pkey_get_details( $ua )['ec'];
$pub  = "\x04" . str_pad( $ec['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $ec['y'], 32, "\0", STR_PAD_LEFT );
$auth = random_bytes( 16 );
$sub  = static fn( string $u ): array => array( 'endpoint' => $u, 'keys' => array( 'p256dh' => Push::b64( $pub ), 'auth' => Push::b64( $auth ) ) );
$pem  = static fn( string $raw ): string => "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( hex2bin( '3059301306072a8648ce3d020106082a8648ce3d030107034200' ) . $raw ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
$open = static function ( string $c ) use ( $ua, $pub, $auth, $pem ): string {
	$salt = substr( $c, 0, 16 );
	$as   = substr( $c, 21, 65 );
	$ikm  = hash_hkdf( 'sha256', openssl_pkey_derive( openssl_pkey_get_public( $pem( $as ) ), $ua, 32 ), 32, "WebPush: info\0" . $pub . $as, $auth );
	$t    = substr( $c, 86 );
	$x    = openssl_decrypt( substr( $t, 0, -16 ), 'aes-128-gcm', hash_hkdf( 'sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt ), OPENSSL_RAW_DATA, hash_hkdf( 'sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt ), substr( $t, -16 ) );
	return rtrim( (string) $x, "\x02" );
};
$GLOBALS['code'] = 201;
$GLOBALS['out']  = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( str_contains( $url, 'push' ) || str_contains( $url, 'fcm.' ) ) {
		$GLOBALS['out'][] = array( $url, $args );
		return 0 === $GLOBALS['code'] ? new WP_Error( 'x', 'timeout' ) : array( 'response' => array( 'code' => $GLOBALS['code'] ), 'body' => '', 'headers' => array(), 'cookies' => array() );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '{}', 'headers' => array(), 'cookies' => array() );
}, 10, 3 );
add_filter( 'pre_wp_mail', '__return_true' );

global $wpdb;
$go = get_option( 'cvm_golive' );
wp_set_current_user( 0 );
foreach ( array( array( 'GET', 'app/home' ), array( 'GET', 'app/threads' ), array( 'GET', 'app/guest/1' ), array( 'POST', 'app/device' ), array( 'POST', 'app/prefs' ), array( 'POST', 'messages/ai-cards' ) ) as [ $m, $r ] ) {
	check( in_array( rest( $m, $r )->get_status(), array( 401, 403 ), true ), "senza accesso: {$r} chiuso" );
}
wp_set_current_user( 1 );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
delete_option( 'cvm_push' );
delete_option( 'cvm_push_retry' );
Secrets::set( 'vapid_private', '' );
Settings::update( array( 'modules' => array( 'app' => true, 'messages' => true, 'checkin' => true, 'guide' => true ), 'app' => array( 'events' => array_keys( Module::EVENTS ), 'private' => false ) ) );

/* Dispositivi */
$k = rest( 'POST', 'app/device', array( 'do' => 'key' ) )->get_data()['key'] ?? '';
check( 65 === strlen( Push::unb64( $k ) ) && $k === Push::public_key(), 'chiave pubblica valida e stabile' );
foreach ( array( 'http://web.push.apple.com/x', 'https://localhost/x', 'https://evil.test/push.apple.com', 'https://web.push.apple.com:8443/x', 'https://a@web.push.apple.com/x', 'https://web.push.apple.com.evil.test/x' ) as $u ) {
	check( 422 === rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( $u ) ) )->get_status(), "indirizzo rifiutato: {$u}" );
}
check( 422 === rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => array( 'endpoint' => 'https://web.push.apple.com/x', 'keys' => array( 'p256dh' => 'AAAA', 'auth' => 'BBBB' ) ) ) )->get_status(), 'chiavi del telefono non valide: rifiutate' );
$a = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/abc' ), 'label' => 'iPhone<script>' ) )->get_data();
check( 1 === count( $a['devices'] ) && ! str_contains( $a['devices'][0]['label'], '<' ) && ! str_contains( wp_json_encode( $a ), 'push.apple' ), 'telefono collegato, indirizzo non esposto', $a );
rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/abc' ), 'label' => 'iPhone' ) );
check( 1 === count( Push::devices() ), 'stesso telefono: una sola riga' );

$_COOKIE['cvm_phone'] = str_repeat( 'a', 32 );
rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/abc' ), 'label' => 'iPhone' ) );
$_COOKIE['cvm_phone'] = str_repeat( 'b', 32 );
rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/altro' ), 'label' => 'iPhone' ) );
$two = count( Push::devices() );
$z   = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/altro2' ), 'label' => 'iPhone' ) )->get_data();
check( 2 === $two && 2 === count( Push::devices() ) && $z['id'] === Push::mine() && true === rest( 'GET', 'app/home' )->get_data()['push'], 'iscrizione rinnovata da iPhone: lo stesso telefono non si raddoppia, due telefoni restano due', array( $two, Push::devices() ) );
Push::remove( $z['id'] );
check( '' === Push::mine() && false === rest( 'GET', 'app/home' )->get_data()['push'], 'telefono tolto: il sito non lo conosce più' );
$v = Push::devices();
unset( $v[ $a['id'] ]['phone'] );
update_option( 'cvm_push', $v );
$z = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/nuovo' ), 'label' => 'iPhone' ) )->get_data();
check( 1 === count( Push::devices() ), 'doppioni salvati prima del segno: spariscono' );
Push::remove( $z['id'] );
$a = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/abc' ), 'label' => 'iPhone' ) )->get_data();
foreach ( array( 'more', 'money', 'money?year=2025', 'prices', 'articles', 'reviews', 'site' ) as $s ) {
	$q = explode( '?year=', $s );
	$x = new WP_REST_Request( 'GET', '/cvm/v1/admin/app/' . $q[0] );
	$x->set_query_params( isset( $q[1] ) ? array( 'year' => $q[1] ) : array() );
	$x = rest_do_request( $x );
	check( 200 === $x->get_status() && ( 'money' !== $q[0] || 12 === count( $x->get_data()['rows'] ) ), "schermata {$s}", $x->get_data() );
}

/* Cifratura e firma */
$t = rest( 'POST', 'app/device', array( 'do' => 'test', 'id' => $a['id'] ) );
[ $url, $req ] = $GLOBALS['out'][0];
$n = json_decode( $open( $req['body'] ), true );
check( 200 === $t->get_status() && 'Le notifiche funzionano' === ( $n['title'] ?? '' ) && isset( $n['count'] ), 'il telefono decifra la notifica', $n );
check( ! str_contains( $req['body'], 'notifiche' ), 'contenuto cifrato in viaggio' );
preg_match( '/^vapid t=([^.]+)\.([^.]+)\.([^,]+), k=(.+)$/', $req['headers']['Authorization'], $j );
$raw = Push::unb64( $j[3] );
$int = static function ( string $x ): string {
	$x = ltrim( $x, "\0" );
	$x = ord( $x[0] ) > 127 ? "\0" . $x : $x;
	return "\x02" . chr( strlen( $x ) ) . $x;
};
$der = $int( substr( $raw, 0, 32 ) ) . $int( substr( $raw, 32 ) );
$c   = json_decode( Push::unb64( $j[2] ), true );
check( 64 === strlen( $raw ) && 1 === openssl_verify( "{$j[1]}.{$j[2]}", "\x30" . chr( strlen( $der ) ) . $der, $pem( Push::unb64( $j[4] ) ), OPENSSL_ALGO_SHA256 ), 'firma del sito verificata' );
check( 'https://web.push.apple.com' === $c['aud'] && $c['exp'] > time() && $c['exp'] <= time() + DAY_IN_SECONDS, 'firma con destinatario e scadenza', $c );
$bad = 0;
for ( $i = 0; $i < 60; $i++ ) { // Coordinate e firme con zeri iniziali capitano una volta su 128.
	$bad += 'prova' === $open( Push::encrypt( 'prova', Push::b64( $pub ), Push::b64( $auth ) ) ) ? 0 : 1;
}
check( 0 === $bad, 'cifratura corretta 60 volte su 60' );

/* Eventi */
$today = Util::today();
$book  = static function ( string $id, int $from, int $to, array $x = array() ) use ( $today ): array {
	return Bookings::upsert( $x + array( 'uid' => "beds24:{$id}", 'source' => 'beds24', 'channel' => 'booking', 'external_id' => $id, 'status' => 'confirmed', 'arrival' => Util::add_days( $today, $from ), 'departure' => Util::add_days( $today, $to ), 'first_name' => 'Sabrina', 'last_name' => 'Prova', 'adults' => 2, 'total' => 300, 'booked_at' => Util::now_mysql() ) );
};
$last = static function () use ( $open ): array {
	$GLOBALS['out'] = array();
	Push::flush();
	return array_map( static fn( $x ) => json_decode( $open( $x[1]['body'] ), true ), $GLOBALS['out'] );
};
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cvm_seen_%'" );
wp_cache_flush();
$r = $book( '1', 5, 8 );
do_action( 'cvm_booking_created', $r['after'] );
$x = $last();
check( 1 === count( $x ) && str_contains( $x[0]['title'], 'Nuova prenotazione · Booking' ) && str_contains( $x[0]['body'], 'Sabrina Prova' ) && str_contains( $x[0]['body'], '2 persone' ), 'nuova prenotazione: avviso', $x );
do_action( 'cvm_booking_created', array( 'uid' => 'smoobu:9' ) + $r['after'] );
check( array() === $last(), 'stessa prenotazione da un altro collegamento: nessun doppione' );
$r = $book( '1', 5, 8, array( 'phone' => '+39 1' ) );
do_action( 'cvm_booking_updated', $r['after'], $r['before'] );
check( array() === $last(), 'cambia solo il telefono: nessun avviso' );
$r = $book( '1', 5, 9 );
do_action( 'cvm_booking_updated', $r['after'], $r['before'] );
$x = $last();
check( 1 === count( $x ) && str_contains( $x[0]['body'], 'Date prima' ), 'date cambiate: avviso con quelle di prima', $x );
do_action( 'cvm_booking_cancelled', array( 'status' => 'cancelled' ) + $r['after'], $r['after'] );
$x = $last();
check( str_contains( $x[0]['title'] ?? '', 'cancellata' ), 'cancellazione: avviso' );
do_action( 'cvm_booking_created', array( 'status' => 'block', 'channel' => 'block' ) + $r['after'] );
check( array() === $last(), 'blocchi: nessun avviso' );
$b = Bookings::find( $r['id'] );
Messages::insert( array( 'booking_id' => $b['id'], 'dedupe' => 'g1', 'direction' => 'guest', 'body' => 'Dove si parcheggia?', 'status' => 'received' ) );
do_action( 'cvm_message_received', $b, 'Dove si parcheggia?' );
do_action( 'cvm_assistant_ready', $b, array( 'action' => 'reply', 'reason' => '', 'reply' => 'x', 'urgent' => false ) );
$x = $last();
check( 1 === count( $x ) && str_contains( $x[0]['body'], 'Dove si parcheggia?' ) && str_contains( $x[0]['body'], 'Bozza pronta' ) && str_ends_with( $x[0]['url'], '#/messaggi/' . $b['id'] ) && $x[0]['count'] >= 1, 'messaggio e bozza: una notifica sola', $x );
\CVM\Direct\Mailer::notice( 'Alloggiati Web: Rifiutata', array( 'Motivo', 'Apri: http://x' ) );
\CVM\Direct\Mailer::notice( 'Nuovo messaggio da X', array( 'ciao' ), 'message' );
$x = $last();
check( 1 === count( $x ) && 'Motivo' === $x[0]['body'], 'problemi: avviso; i messaggi non arrivano due volte', $x );
rest( 'POST', 'app/prefs', array( 'events' => array( 'created', 'finto' ), 'private' => true ) );
check( array( 'created' ) === Settings::get( 'app.events' ), 'preferenze: solo voci note' );
do_action( 'cvm_message_received', $b, 'Dove si parcheggia?' );
check( array() === $last(), 'avviso spento: non parte' );
do_action( 'cvm_message_received', $b, 'Non riusciamo ad entrare, il codice non funziona' );
$x = $last();
check( 1 === count( $x ) && $x[0]['urgent'] && ! str_contains( wp_json_encode( $x ), 'Sabrina' ) && ! str_contains( $x[0]['body'], 'codice' ), 'urgenza: arriva comunque, con nomi e testo nascosti', $x );
rest( 'POST', 'app/prefs', array( 'events' => array_keys( Module::EVENTS ), 'private' => false ) );

/* Guasti */
$GLOBALS['code'] = 0;
Push::send( array( 'title' => 'a', 'body' => 'b', 'url' => 'u', 'tag' => 't' ) );
check( 1 === count( get_option( 'cvm_push_retry' ) ), 'rete assente: si riprova più tardi' );
$GLOBALS['code'] = 201;
$GLOBALS['out']  = array();
Push::retry();
check( 1 === count( $GLOBALS['out'] ) && ! get_option( 'cvm_push_retry' ), 'riprovata e consegnata' );
$GLOBALS['code'] = 410;
Push::send( array( 'title' => 'a', 'body' => 'b', 'url' => 'u', 'tag' => 't' ) );
check( array() === Push::devices(), 'app tolta dal telefono: dispositivo rimosso' );

/* Schermate */
$b2 = Bookings::find( $book( '2', 0, 3, array( 'first_name' => '<b>Eva</b>' ) )['id'] );
$h  = rest( 'GET', 'app/home' )->get_data();
check( 1 === count( $h['today'] ) && 'Arriva oggi' === $h['today'][0]['when'] && $h['count'] >= 1, 'oggi: arrivo e cose da fare', $h );
$t = rest( 'GET', 'app/thread/' . $b['id'] )->get_data();
check( 1 === count( $t['flow'] ) && 0 === Messages::counts()['unread'], 'conversazione letta' );
$g = rest( 'GET', 'app/guest/' . $b2['id'] )->get_data();
check( isset( $g['checkin'] ) && ! $g['checkin']['open'] && array() === $g['checkin']['people'] && array() === $g['checkin']['photos'], 'ospite: persone e foto chiuse senza il codice' );
check( 404 === rest( 'GET', 'app/guest/999999' )->get_status() && 1 <= count( rest( 'GET', 'app/guests' )->get_data()['guests'] ), 'elenco ospiti' );

/* Ricevute, elenco, viste, prezzi, statistiche */
$GLOBALS['code'] = 201;
delete_option( Push::LOG );
$ackd = static function ( string $n, string $d ): int {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/app/ack' );
	$r->set_body_params( array( 'n' => $n, 'd' => $d ) );
	return rest_do_request( $r )->get_status();
};
$_COOKIE['cvm_phone'] = str_repeat( 'c', 32 );
$dev = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => $sub( 'https://web.push.apple.com/ack' ), 'label' => 'iPhone' ) )->get_data()['id'];
rest( 'POST', 'app/device', array( 'do' => 'key', 'ack' => 1 ) );
do_action( 'cvm_message_received', $b, 'Ciao' );
$x = $last();
$l = Push::log();
check( 1 === count( $x ) && $x[0]['d'] === $dev && $x[0]['n'] === $l[0]['id'] && 1 === $l[0]['sent'] && array() === $l[0]['got'], 'notifica con numero e dispositivo, salvata in elenco', $l );
check( '' === Push::health( Push::devices()[ $dev ] ), 'appena spedita: ancora nessun giudizio' );
check( 8030 === $x[0]['web_push'] && $x[0]['notification']['title'] === $x[0]['title'] && str_starts_with( $x[0]['notification']['navigate'], 'http' ) && $x[0]['notification']['navigate'] === $x[0]['url'] && is_string( $x[0]['notification']['app_badge'] ) && false === $x[0]['notification']['silent'], 'notifica nella forma che iPhone mostra da solo, con i campi di sempre per gli altri telefoni', $x[0] );
$ll = Push::last_line( Push::devices()[ $dev ] );
check( str_contains( $ll, 'Apple l\'ha accettata' ) && str_contains( rest( 'POST', 'app/device', array( 'do' => 'status', 'id' => $dev ) )->get_data()['sent'], 'Apple' ), 'ultimo invio: si vede cosa ha risposto il servizio di notifiche', $ll );
rest( 'POST', 'app/device', array( 'do' => 'diag', 'id' => $dev, 'info' => array( 'perm' => 'granted', 'home' => 'sì', 'local' => 'mostrata', 'vista' => 'no', 'altro' => 'x', 'sub' => '<b>web.push.apple.com</b>' ) ) );
$dl = Push::diag_line( Push::devices()[ $dev ] );
check( str_contains( $dl, 'permesso granted' ) && str_contains( $dl, 'vista no' ) && str_contains( $dl, 'web.push.apple.com' ) && ! str_contains( $dl, '<b>' ) && ! str_contains( $dl, 'altro' ) && str_contains( implode( ' ', array_column( CVM\App\Rest::settings()['devices'], 'diag' ) ), 'permesso' ), 'prova non arrivata: i dati del telefono restano sul sito', $dl );
$v = Push::devices(); $v[ $dev ]['lost'] = time() - 3600; update_option( 'cvm_push', $v );
check( 'quiet' === Push::health( Push::devices()[ $dev ] ) && true === rest( 'GET', 'app/home' )->get_data()['quiet'], 'spedita e mai ricevuta: l\'app lo dice' );
$GLOBALS['warn'] = array();
$wf = static function ( $n, $a ) { $GLOBALS['warn'][] = $a['subject']; return $n; };
add_filter( 'pre_wp_mail', $wf, 5, 2 );
$keep = get_option( Push::LOG );
Push::watch();
Push::watch();
$last(); // L'avviso parte anche come notifica: fuori dal conto delle prove che seguono.
update_option( Push::LOG, $keep, false );
check( 1 === count( $GLOBALS['warn'] ) && str_contains( $GLOBALS['warn'][0], 'non conferma' ), 'telefono che non conferma: un\'email sola, non a ogni giro', $GLOBALS['warn'] );
wp_set_current_user( 0 );
check( 404 === $ackd( $x[0]['n'], 'inventato' ) && 200 === $ackd( $x[0]['n'], $dev ), 'ricevuta: solo da un telefono collegato' );
wp_set_current_user( 1 );
check( 'ok' === Push::health( Push::devices()[ $dev ] ) && isset( Push::log()[0]['got'][ $dev ] ), 'ricevuta registrata', Push::devices() );
$v = Push::devices(); $v[ $dev ]['lost'] = time() - 3600; update_option( 'cvm_push', $v );
$keep = get_option( Push::LOG );
Push::watch();
check( empty( Push::devices()[ $dev ]['warned'] ) === false && 2 === count( $GLOBALS['warn'] ), 'dopo una conferma, se si stacca di nuovo si avvisa di nuovo', $GLOBALS['warn'] );
$v = Push::devices(); $v[ $dev ]['lost'] = 0; $v[ $dev ]['warned'] = 0; update_option( 'cvm_push', $v );
remove_filter( 'pre_wp_mail', $wf, 5 );
$last();
rest( 'POST', 'app/device', array( 'do' => 'key', 'ack' => 0 ) );
do_action( 'cvm_message_received', $b, 'Ciao di nuovo' );
$last();
check( empty( Push::devices()[ $dev ]['ack'] ) && empty( Push::devices()[ $dev ]['lost'] ) && 'quiet' !== Push::health( Push::devices()[ $dev ] ), 'iPhone che mostra le notifiche da solo: il suo silenzio non è un guasto', Push::devices()[ $dev ] );
$v = Push::devices(); $v[ $dev ]['seen'] = 0; update_option( 'cvm_push', $v );
rest( 'POST', 'app/device', array( 'do' => 'diag', 'id' => $dev, 'info' => array( 'push' => 'vista', 'ios' => '26.2' ) ) );
check( 'ok' === Push::health( Push::devices()[ $dev ] ) && Push::devices()[ $dev ]['seen'] >= time() - 5 && str_contains( Push::diag_line( Push::devices()[ $dev ] ), 'notifica dal sito vista' ), 'notifica vista da chi ha il telefono in mano: vale come ricevuta', Push::devices()[ $dev ] );
rest( 'POST', 'app/device', array( 'do' => 'key', 'ack' => 1 ) );
update_option( Push::LOG, $keep, false );
$nt = rest( 'GET', 'app/notices' )->get_data();
check( $nt['list'][0]['got'] && $nt['list'][0]['new'] && ! rest( 'GET', 'app/notices' )->get_data()['list'][0]['new'], 'elenco avvisi: nuovi solo la prima volta' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cvm_office_%'" );
wp_cache_flush();
do_action( 'cvm_checkin_submitted', $b2, 2 );
do_action( 'cvm_checkin_paid', $b2, 12.0 );
do_action( 'cvm_office', 'schedina alla Polizia', $b2, true, '2 persone trasmesse.' );
do_action( 'cvm_office', 'dati al Comune', $b2, false, 'errore X' );
do_action( 'cvm_office', 'dati al Comune', $b2, false, 'errore X' );
$x = array_column( $last(), 'title' );
check( array( 'Check-in compilato', 'Tassa di soggiorno pagata', 'Inviato: schedina alla Polizia', 'Non inviato: dati al Comune' ) === $x, 'avvisi nuovi', $x );
delete_option( 'cvm_prices_told' );
Module::prices( 0, 3 ); $x1 = $last(); Module::prices( 0, 3 ); $x2 = $last(); Module::prices( 2, 0 ); $x3 = $last();
check( 1 === count( $x1 ) && array() === $x2 && str_contains( $x3[0]['body'], '2 notti' ), 'prezzi: le stesse proposte si dicono una volta', array( $x1, $x2, $x3 ) );
Push::remove( $dev );
do_action( 'cvm_message_received', $b, 'Senza telefono' );
Push::flush();
check( str_contains( Push::log()[0]['body'], 'Senza telefono' ) && 0 === Push::log()[0]['sent'], 'senza telefoni collegati: l\'avviso resta comunque in elenco' );
CVM\Stats\Report::reset();
$g = rest( 'GET', 'app/guest/' . $b2['id'] )->get_data();
check( count( $g['steps'] ) >= 5 && ! $g['steps'][1]['done'] && 'ospite' === $g['steps'][1]['who'] && isset( $g['money']['gross'], $g['who']['before'] ) && is_array( $g['show'] ), 'scheda ospite: passi, importi, chi è', $g['steps'] );
$mid = Messages::insert( array( 'booking_id' => $b2['id'], 'dedupe' => 'hand', 'template' => 'manual', 'direction' => 'host', 'body' => 'Ecco: https://x/?cvm_checkin=abc', 'status' => 'sent' ) );
check( ! $g['steps'][0]['done'] && true === rest( 'GET', 'app/guest/' . $b2['id'] )->get_data()['steps'][0]['done'], 'invito mandato a mano: riconosciuto dal link' );
CVM\Checkin\Module::set_elsewhere( (int) $b2['id'], true );
$e1 = rest( 'GET', 'app/guest/' . $b2['id'] )->get_data()['steps'];
CVM\Checkin\Module::set_elsewhere( (int) $b2['id'], false );
check( 1 === count( $e1 ) && $e1[0]['done'], 'check-in fatto altrove: niente da fare', $e1 );
$w = rest( 'POST', 'app/view', array( 'tabs' => array( 'ospiti', 'finto', 'messaggi', 'prezzi', 'pulizie' ), 'home' => array( 'todo' ) ) )->get_data();
check( array( 'ospiti', 'messaggi', 'prezzi' ) === $w['order'] && array( 'todo' ) === rest( 'GET', 'app/home' )->get_data()['show'], 'viste: ordine tenuto, massimo tre, voci note', $w['order'] );
rest( 'POST', 'app/view', array( 'tabs' => array( 'calendario', 'messaggi', 'statistiche' ), 'home' => array_keys( Module::HOME ) ) );
check( 400 === rest( 'POST', 'app/mode', array( 'mode' => 'x' ) )->get_status() && 200 === rest( 'POST', 'app/mode', array( 'mode' => 'auto', 'ask' => 15 ) )->get_status() && 'auto' === CVM\Pricing\Engine::mode() && 15.0 === (float) Settings::get( 'pricing.auto_ask_pct' ), 'prezzi: modalità dall\'app' );
rest( 'POST', 'app/mode', array( 'mode' => 'suggest', 'ask' => 0 ) );
rest( 'POST', 'app/note', array( 'id' => $b2['id'], 'text' => 'Culla <b>sì</b>' ) );
check( 'Culla sì' === Bookings::find( (int) $b2['id'] )['internal_notes'], 'nota scritta dal telefono' );
$get = static function ( string $r, array $q ) { $z = new WP_REST_Request( 'GET', '/cvm/v1/admin/app/' . $r ); $z->set_query_params( $q ); return rest_do_request( $z )->get_data(); };
Settings::update( array( 'modules' => array( 'cleaning' => true ) ) );
$tx = $get( 'cleantext', array( 'months' => substr( $today, 0, 7 ) . ',' . gmdate( 'Y-m', strtotime( substr( $today, 0, 7 ) . '-01 +1 month UTC' ) ) ) )['text'] ?? '';
$tn = $get( 'cleantext', array( 'months' => substr( $today, 0, 7 ), 'names' => 1 ) )['text'] ?? '';
check( str_contains( $tx, '2 persone' ) && ! str_contains( $tx, 'Pulizia' ) && str_contains( $get( 'cleantext', array( 'months' => gmdate( 'Y-m', strtotime( $today . ' +300 days UTC' ) ) ) )['text'], 'Nessuna prenotazione' ) && ! str_contains( $tx, '€' ) && ! str_contains( $tx, 'Eva' ) && str_contains( $tn, 'Eva' ), 'messaggio per le pulizie: persone e date, mai prezzi, nomi solo se vuoi', $tx );
CVM\Stats\Report::reset();
$st = $get( 'stats', array( 'year' => 'tutto' ) );
check( $st['n'] >= 2 && 'Booking.com' === $st['by'][0]['label'] && abs( array_sum( array_column( $st['by'], 'gross' ) ) - array_sum( array_column( $st['cols'], 'gross' ) ) ) < 0.01, 'statistiche: la torta e i mesi hanno lo stesso totale', $st );
$sy = $get( 'stats', array( 'year' => substr( $today, 0, 4 ) ) );
$labels = array_column( $sy['cols'], 'label' );
$months = array_map( static fn( string $l ) => (int) wp_date( 'n', (int) strtotime( '1 ' . str_replace( array( 'Gennaio', 'Febbraio', 'Marzo', 'Aprile', 'Maggio', 'Giugno', 'Luglio', 'Agosto', 'Settembre', 'Ottobre', 'Novembre', 'Dicembre' ), array( 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December' ), $l ) . ' UTC' ) ), $labels );
$sorted = $months;
rsort( $sorted );
check( $labels && $months === $sorted && 1 === end( $months ) && ! array_filter( $labels, static fn( $l ) => ! str_ends_with( $l, ' ' . substr( $today, 0, 4 ) ) ), 'statistiche: mesi dal più recente al più vecchio, ognuno con il suo anno', $labels );
$all = array_column( $st['cols'], 'label' );
$desc = $all;
rsort( $desc );
check( $all === $desc, 'statistiche: anche gli anni dal più recente', $all );
ob_start();
$sw = (string) file_get_contents( CVM_DIR . 'includes/App/Page.php' );
ob_end_clean();
check( ! str_contains( $sw, "'var VERSION=" ), 'il file delle notifiche non cambia a ogni aggiornamento' );
Settings::update( array( 'app' => array( 'events' => array( 'message' ) ) ) );
Module::migrate();
check( array( 'message', 'checkin', 'late', 'sent', 'prices', 'rating' ) == Settings::get( 'app.events' ) || 6 === count( Settings::get( 'app.events' ) ), 'avvisi nuovi accesi per chi aveva già scelto', Settings::get( 'app.events' ) );
Settings::update( array( 'app' => array( 'events' => array_keys( Module::EVENTS ) ) ) );
delete_option( Push::LOG );

/* Schede dell'assistente */
delete_option( Cards::OPTION );
Secrets::set( 'lockbox_code', '739154' );
check( 3 === count( Cards::all() ) && 3 === count( Cards::active( true ) ), 'schede di partenza' );
check( 422 === rest( 'POST', 'messages/ai-cards', array( 'cards' => array( array( 'title' => 'Chiavi', 'body' => 'Codice 739154' ) ) ) )->get_status(), 'scheda con un codice: rifiutata' );
check( 400 === rest( 'POST', 'messages/ai-cards', array() )->get_status() && 3 === count( Cards::all() ), 'richiesta vuota: le schede restano' );
rest( 'POST', 'messages/ai-cards', array( 'cards' => array( array( 'title' => 'Bagagli', 'group' => 'stay', 'body' => 'Si chiede a chi gestisce.', 'active' => true ), array( 'title' => 'Vecchia', 'group' => 'house', 'body' => 'no', 'active' => false ), array( 'title' => 'Tono', 'group' => 'style', 'body' => 'Breve.', 'active' => true ) ) ) );
check( array( 'Bagagli' => 'Si chiede a chi gestisce.' ) === Cards::active( false ) && array( 'Tono' => 'Breve.' ) === Cards::active( true ), 'schede salvate, le spente non contano' );
Secrets::set( 'anthropic_api_key', 'sk-ant-prova' );
add_filter( 'cvm_anthropic_transport', static fn() => static function ( $u, $h, $body ) {
	$GLOBALS['ai'] = json_decode( $body, true );
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'content' => array( array( 'type' => 'text', 'text' => '{"action":"reply","urgent":false,"reason":"ok","missing":"","reply":"Ciao"}' ) ) ) ) );
}, 99 );
$r = Assistant::rehearse( 'Quanto costa la tassa?', 'during' );
$fx = json_decode( $GLOBALS['ai']['messages'][0]['content'], true )['FACTS'];
check( 'reply' === $r['action'] && isset( $fx['cards']['Bagagli'] ) && str_contains( $fx['house']['tourist_tax'], 'at most' ) && 'staying now' === $fx['booking']['phase'] && str_contains( $GLOBALS['ai']['system'], 'Breve.' ) && ! isset( $GLOBALS['ai']['tools'] ), 'l\'assistente riceve schede, tassa e fase del soggiorno', $fx );
Settings::update( array( 'messages' => array( 'ai_web' => true ) ) );
Assistant::rehearse( 'Eventi?' );
check( 3 === ( $GLOBALS['ai']['tools'][0]['max_uses'] ?? 0 ), 'ricerca web solo se accesa' );
Settings::update( array( 'messages' => array( 'ai_web' => false ) ) );
foreach ( array( 'Non riusciamo ad entrare!' => true, 'We are locked out' => true, 'C\'è odore di gas' => true, 'The code doesn\'t work' => true, 'Siamo senza acqua' => true, 'La cucina è a gas?' => false, 'Can we smoke outside?' => false, 'Is there a fireplace?' => false, 'Non riesco ad aprire il link' => false, 'Is it a brand new flat?' => false ) as $s => $w ) {
	check( $w === Assistant::urgent( $s ), 'urgenza: ' . $s );
}
Cards::gap( 'Forno' );
Cards::gap( 'Forno' );
check( array( 'Forno' ) === get_option( Cards::GAPS ), 'cosa non sapeva: senza doppioni' );
foreach ( array( 'cvm-messages' => array( 'MessagesPage', 'assistente' ), 'cvm-app' => array( 'AppPage', '' ) ) as $pg => [ $cl, $tab ] ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$_GET = array( 'page' => $pg, 'tab' => $tab );
	set_error_handler( static function ( $no, $str, $file, $line ) { throw new ErrorException( $str, 0, $no, $file, $line ); } );
	try {
		ob_start();
		( 'CVM\\Admin\\' . $cl )::render();
		check( strlen( ob_get_clean() ) > 1500, "pagina {$pg}" );
	} catch ( Throwable $e ) {
		ob_end_clean();
		check( false, "pagina {$pg}", $e->getMessage() . ' ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
	restore_error_handler();
}

/* Pulizia */
Secrets::set( 'anthropic_api_key', '' );
Secrets::set( 'lockbox_code', '' );
delete_option( Cards::OPTION );
delete_option( Cards::GAPS );
delete_option( 'cvm_push_retry' );
update_option( 'cvm_golive', $go );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
