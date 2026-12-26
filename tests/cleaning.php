<?php
/** Test delle pulizie. Solo su un sito di prova. Uso: php tests/cleaning.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/admin.php';
use CVM\App\Push;
use CVM\Cleaning\{Module, Service};
use CVM\Repo\Bookings;
use CVM\{Installer, Settings, Util};
$GLOBALS['p'] = $GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( string $m, string $route, array $q = array() ): WP_REST_Response {
	$r = new WP_REST_Request( $m, '/cvm/v1/admin/' . $route );
	if ( 'GET' === $m ) {
		$r->set_query_params( $q );
	} else {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( $q ) );
	}
	return rest_do_request( $r );
}
global $wpdb;
if ( ! get_role( 'pulizie' ) ) {
	add_role( 'pulizie', 'Pulizie', array( 'read' => true ) );
}
Installer::add_roles();
$old = get_user_by( 'login', 'pulitrice' );
$uid = $old ? $old->ID : wp_insert_user( array( 'user_login' => 'pulitrice', 'user_pass' => 'pulitrice-123', 'role' => 'pulizie', 'display_name' => 'Maria' ) );
$none = get_user_by( 'login', 'nessuno' );
$none = $none ? $none->ID : wp_insert_user( array( 'user_login' => 'nessuno', 'user_pass' => 'x', 'role' => 'subscriber' ) );
Settings::update( array( 'modules' => array( 'cleaning' => true, 'app' => true ), 'property' => array( 'checkin_time' => '15:00', 'checkout_time' => '11:00' ), 'calendar' => array( 'staff_sees_names' => true ), 'app' => array( 'private' => false ) ) );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Service::table() );
foreach ( array( 'cvm_clean_rates', 'cvm_clean_invoices', 'cvm_push' ) as $o ) {
	delete_option( $o );
}
update_option( 'cvcal_cleaning_cost', 25.0 );
$t    = Util::today();
$d    = static fn( int $n ): string => Util::add_days( $t, $n );
$book = static fn( string $u, int $a, int $z, array $x = array() ): array => Bookings::upsert( $x + array( 'uid' => $u, 'source' => strtok( $u, ':' ), 'channel' => 'booking', 'external_id' => substr( strrchr( $u, ':' ), 1 ), 'status' => 'confirmed', 'arrival' => $d( $a ), 'departure' => $d( $z ), 'first_name' => 'Anna', 'last_name' => 'Rossi', 'phone' => '+39 333 000111', 'adults' => 2, 'children' => 1, 'total' => 300 ) );
$book( 'smoobu:11', -3, 0 );
$book( 'smoobu:12', 0, 4, array( 'first_name' => 'Lukas', 'adults' => 4, 'children' => 0 ) );
$book( 'smoobu:13', 6, 9 );
$book( 'smoobu:14', 10, 12, array( 'status' => 'cancelled' ) );
$book( 'smoobu:15', 14, 15, array( 'status' => 'block', 'channel' => 'block' ) );
$j = Service::jobs( $t, $d( 30 ) );
check( array( $t, $d( 4 ), $d( 9 ) ) === array_column( $j, 'day' ), 'una pulizia per partenza, senza cancellate e blocchi', array_column( $j, 'day' ) );
check( $j[0]['same'] && ! $j[1]['same'] && $d( 6 ) === $j[1]['next']['arrival'] && null === $j[2]['next'], 'cambio ospite nello stesso giorno e prossimo arrivo' );
$book( 'beds24:99', -3, 0 );
check( 3 === count( Service::jobs( $t, $d( 30 ) ) ), 'stessa prenotazione da due collegamenti: una pulizia sola' );

/* Accessi */
wp_set_current_user( 0 );
check( 401 === rest( 'GET', 'clean/list' )->get_status() && 401 === rest( 'POST', 'clean/mark' )->get_status(), 'senza accesso: chiuso' );
wp_set_current_user( $none );
check( 403 === rest( 'GET', 'clean/list' )->get_status() && 403 === rest( 'POST', 'app/device', array( 'do' => 'key' ) )->get_status(), 'un utente qualunque non entra' );
wp_set_current_user( $uid );
$l = rest( 'GET', 'clean/list' );
$s = wp_json_encode( $l->get_data() );
check( 200 === $l->get_status() && 3 === count( $l->get_data()['jobs'] ) && ! preg_match( '/"cost"|333 000111|"channel"|300/', $s ) && str_contains( $s, 'Anna' ), 'chi pulisce vede il programma, senza costi né recapiti', $s );
foreach ( array( array( 'POST', 'clean/edit' ), array( 'POST', 'clean/money' ), array( 'GET', 'clean/text' ), array( 'GET', 'app/home' ), array( 'GET', 'app/guests' ), array( 'GET', 'app/threads' ), array( 'POST', 'app/prefs' ), array( 'POST', 'rates' ), array( 'POST', 'vault' ) ) as [ $m, $r ] ) {
	check( 403 === rest( $m, $r )->get_status(), "chi pulisce non può usare {$r}" );
}
Settings::update( array( 'calendar' => array( 'staff_sees_names' => false ) ) );
check( ! str_contains( wp_json_encode( rest( 'GET', 'clean/list' )->get_data() ), 'Anna' ), 'nomi nascosti se lo scegli' );

/* Segnare */
$GLOBALS['ev'] = array();
add_action( 'cvm_cleaning_done', static function ( ...$a ) { $GLOBALS['ev'][] = $a; }, 10, 2 );
add_action( 'cvm_cleaning_issue', static function ( ...$a ) { $GLOBALS['ev'][] = $a; }, 10, 3 );
check( 200 === rest( 'POST', 'clean/mark', array( 'ref' => "d:{$t}", 'do' => 'done' ) )->get_status() && 'Maria' === $GLOBALS['ev'][0][1], 'segnata come fatta, con chi' );
check( 409 === rest( 'POST', 'clean/mark', array( 'ref' => 'd:' . $d( 4 ), 'do' => 'done' ) )->get_status(), 'una pulizia futura non si segna' );
check( 404 === rest( 'POST', 'clean/mark', array( 'ref' => 'd:' . $d( 2 ), 'do' => 'done' ) )->get_status() && 404 === rest( 'POST', 'clean/mark', array( 'ref' => "d:x' OR 1=1", 'do' => 'done' ) )->get_status(), 'riferimenti inventati rifiutati' );
rest( 'POST', 'clean/mark', array( 'ref' => "d:{$t}", 'do' => 'issue', 'issue' => 'Manca il <b>detersivo</b>' ) );
check( 'Manca il detersivo' === ( Service::find( "d:{$t}" )['row']['issue'] ?? '' ) && 'Manca il detersivo' === $GLOBALS['ev'][1][2] && 'done' === Service::find( "d:{$t}" )['row']['status'], 'problema segnalato' );

/* Gestione */
wp_set_current_user( 1 );
rest( 'POST', 'clean/edit', array( 'ref' => 'd:' . $d( 9 ), 'do' => 'note', 'note' => 'Preparare la culla' ) );
$x = $book( 'smoobu:13', 6, 10 );
Module::booking( 'updated', $x['after'], $x['before'] );
check( 'Preparare la culla' === ( Service::find( 'd:' . $d( 10 ) )['row']['note'] ?? '' ) && null === Service::find( 'd:' . $d( 9 ) ), 'cambia la partenza: la nota segue' );
rest( 'POST', 'clean/edit', array( 'do' => 'extra', 'day' => $d( 20 ), 'note' => 'A fondo' ) );
$e = array_values( array_filter( Service::jobs( $t, $d( 30 ) ), static fn( $j ) => 'extra' === $j['row']['kind'] ) );
check( 1 === count( $e ) && 25.0 === $e[0]['cost'], 'pulizia aggiunta a mano, con la tariffa del vecchio plugin' );
check( 409 === rest( 'POST', 'clean/edit', array( 'ref' => 'd:' . $d( 4 ), 'do' => 'remove' ) )->get_status() && 200 === rest( 'POST', 'clean/edit', array( 'ref' => $e[0]['ref'], 'do' => 'remove' ) )->get_status(), 'si toglie solo quella aggiunta' );
rest( 'POST', 'clean/edit', array( 'ref' => 'd:' . $d( 4 ), 'do' => 'cost', 'cost' => '40,5' ) );
rest( 'POST', 'clean/money', array( 'rates' => array( array( 'from' => $d( 8 ), 'cost' => '30' ), array( 'from' => '2000-01-01', 'cost' => '25' ) ) ) );
$c = array_column( Service::jobs( $t, $d( 30 ) ), 'cost', 'day' );
check( 25.0 === $c[ $t ] && 40.5 === $c[ $d( 4 ) ] && 30.0 === $c[ $d( 10 ) ], 'tariffa per data e costo singolo', $c );
check( 422 === rest( 'POST', 'clean/money', array( 'rates' => array( array( 'from' => 'x', 'cost' => '1' ) ) ) )->get_status() && 2 === count( Service::rates() ), 'tariffa sbagliata: resta quella di prima' );
rest( 'POST', 'clean/edit', array( 'ref' => 'd:' . $d( 4 ), 'do' => 'skip' ) );
$m = Service::months( $t, $d( 30 ) );
check( 2 === array_sum( array_column( $m, 'n' ) ) && 55.0 === (float) array_sum( array_column( $m, 'cost' ) ), 'le non necessarie non si pagano', array_map( static fn( $x ) => array( $x['n'], $x['cost'] ), $m ) );
rest( 'POST', 'clean/money', array( 'month' => substr( $t, 0, 7 ), 'amount' => '125,00', 'paid' => true ) );
check( array( 'amount' => 125.0, 'paid' => true ) === Service::invoices()[ substr( $t, 0, 7 ) ], 'fattura del mese' );
$x = rest( 'GET', 'clean/text', array( 'month' => substr( $t, 0, 7 ) ) )->get_data()['text'];
check( str_contains( $x, 'dalle 11:00 alle 15:00 (stesso giorno arrivano in 4)' ) && ! str_contains( $x, 'Anna' ), 'programma per WhatsApp', $x );

/* Voti dal vecchio plugin */
$book( 'smoobu:777', -30, -27 );
update_option( 'cvcal_reviews', array( '777' => array( 'score' => 4, 'note' => 'ok', 'src' => 'Airbnb' ), '888' => array( 'score' => 5 ) ) );
check( 1 === Service::import_scores() && 0 === Service::import_scores() && 4 === (int) Service::find( 'd:' . $d( -27 ) )['row']['score'] && 2 === count( get_option( 'cvcal_reviews' ) ), 'voti copiati una volta, il vecchio plugin resta com\'è' );

/* Notifiche: a ciascuno le sue */
$k    = openssl_pkey_get_details( openssl_pkey_new( array( 'curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC ) ) )['ec'];
$keys = array( 'p256dh' => Push::b64( "\x04" . str_pad( $k['x'], 32, "\0", STR_PAD_LEFT ) . str_pad( $k['y'], 32, "\0", STR_PAD_LEFT ) ), 'auth' => Push::b64( random_bytes( 16 ) ) );
$GLOBALS['to'] = array();
add_filter( 'pre_http_request', static function ( $p, $a, $u ) { $GLOBALS['to'][] = basename( $u ); return array( 'response' => array( 'code' => 201 ), 'body' => '', 'headers' => array(), 'cookies' => array() ); }, 10, 3 );
rest( 'POST', 'app/device', array( 'do' => 'key' ) );
rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => array( 'endpoint' => 'https://web.push.apple.com/capo', 'keys' => $keys ), 'label' => 'A' ) );
$capo = array_key_first( Push::devices() );
wp_set_current_user( $uid );
$dv = rest( 'POST', 'app/device', array( 'do' => 'add', 'sub' => array( 'endpoint' => 'https://web.push.apple.com/maria', 'keys' => $keys ), 'label' => 'B' ) )->get_data();
check( 1 === count( $dv['devices'] ) && array() === $dv['events'] && 404 === rest( 'POST', 'app/device', array( 'do' => 'remove', 'id' => $capo ) )->get_status() && 2 === count( Push::devices() ), 'chi pulisce vede e toglie solo il suo telefono' );
$send = static function (): array { $GLOBALS['to'] = array(); Push::flush(); return $GLOBALS['to']; };
$send();
$n = $book( 'smoobu:50', 25, 28 );
Module::booking( 'created', $n['after'], null );
check( array( 'maria' ) === $send(), 'nuova pulizia: avvisa solo chi pulisce' );
Module::booking( 'updated', $n['after'], $n['after'] );
check( array() === $send(), 'partenza invariata: nessun avviso' );
$n = $book( 'smoobu:50', 25, 28, array( 'status' => 'cancelled' ) );
Module::booking( 'cancelled', $n['after'], $n['before'] );
check( array( 'maria' ) === $send(), 'annullata: avvisa chi pulisce' );
do_action( 'cvm_cleaning_done', 'oggi', 'Maria' );
check( array( 'capo' ) === $send(), 'pulizia fatta: avvisa solo te' );

/* Pagine */
wp_set_current_user( 1 );
$_GET = array( 'page' => 'cvm-cleaning' );
set_error_handler( static function ( $no, $str, $file, $line ) { throw new ErrorException( $str, 0, $no, $file, $line ); } );
try {
	ob_start();
	CVM\Admin\CleaningPage::render();
	$o = ob_get_clean();
	check( str_contains( $o, 'Manca il detersivo' ) && str_contains( $o, 'Maria' ) && 1 === substr_count( $o, 'Problema:' ), 'pagina Pulizie' );
} catch ( Throwable $e ) {
	ob_end_clean();
	check( false, 'pagina Pulizie', $e->getMessage() . ' ' . $e->getLine() );
}
restore_error_handler();
check( 1 === count( array_filter( rest( 'GET', 'app/home' )->get_data()['clean'], static fn( $x ) => $x['day'] === $t ) ), 'app: pulizia nella schermata Oggi' );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Service::table() );
foreach ( array( 'cvm_clean_rates', 'cvm_clean_invoices', 'cvm_push', 'cvcal_reviews', 'cvcal_cleaning_cost' ) as $o ) {
	delete_option( $o );
}
Settings::update( array( 'calendar' => array( 'staff_sees_names' => true ) ) );
/* La pagina di sempre */
remove_all_filters( 'pre_http_request' );
use CVM\Cleaning\Classic;
$pg = get_page_by_path( 'calendario-pulizie' );
$pg = $pg ? $pg->ID : wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Calendario Pulizie', 'post_name' => 'calendario-pulizie', 'post_content' => '[cvcal]' ) );
update_option( 'cvcal_page_id', $pg );
Bookings::upsert( array( 'uid' => 'classic:1', 'source' => 'manual', 'channel' => 'booking', 'arrival' => Util::add_days( Util::today(), 1 ), 'departure' => Util::add_days( Util::today(), 4 ), 'adults' => 2, 'children' => 1, 'first_name' => 'Anna', 'last_name' => 'Verdi<b>', 'email' => 'segreta@example.com', 'phone' => '+39000111', 'total' => 987 ) );
wp_cache_flush();
$go = static function ( int $who, string $q = '' ) use ( $pg ) {
	$ck = array();
	if ( $who ) {
		$e  = time() + 3600;
		$k  = WP_Session_Tokens::get_instance( $who )->create( $e );
		$ck = array( new WP_Http_Cookie( array( 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( $who, $e, 'logged_in', $k ) ) ) );
	}
	return wp_remote_get( home_url( '/calendario-pulizie/' . $q ), array( 'redirection' => 0, 'cookies' => $ck ) );
};
$r = $go( 0 );
check( 302 === (int) wp_remote_retrieve_response_code( $r ) && str_contains( (string) wp_remote_retrieve_header( $r, 'location' ), 'wp-login.php' ), 'pagina di sempre: senza accesso si va al login' );
$h = wp_remote_retrieve_body( $go( $uid, '?view=list' ) );
check( str_contains( $h, 'Calendario Pulizie' ) && str_contains( $h, 'Anna Verdi' ) && str_contains( $h, 'Domani' ) && ! str_contains( $h, 'segreta@' ) && ! str_contains( $h, '000111' ) && ! str_contains( $h, '987' ) && ! str_contains( $h, 'Verdi<b>' ), 'pagina di sempre: chi pulisce vede le nostre prenotazioni, senza recapiti né importi' );
check( 403 === (int) wp_remote_retrieve_response_code( $go( $none ) ), 'pagina di sempre: gli altri account restano fuori' );
$u = get_user_by( 'id', $uid );
check( get_permalink( $pg ) === apply_filters( 'login_redirect', admin_url(), '', $u ) && str_contains( apply_filters( 'login_redirect', admin_url(), home_url( '/?cvm_app=1' ), $u ), 'cvm_app' ), 'dopo il login: alla pagina di sempre, o nell\'app se veniva da lì' );
delete_option( 'cvcal_page_id' );
wp_delete_post( $pg, true );
$wpdb->delete( Bookings::table(), array( 'uid' => 'classic:1' ) );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
