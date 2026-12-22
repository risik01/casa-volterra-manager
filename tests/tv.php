<?php
/** Test del passaggio ScreenTV, con richieste HTTP vere. Solo su un sito di prova con anche il vecchio plugin nella cartella.
 *  Il server va avviato con PHP_CLI_SERVER_WORKERS=4. Uso: php tests/tv.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/admin.php';
use CVM\Repo\Bookings;
use CVM\Util;
$p = $f = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . substr( (string) wp_json_encode( $d, JSON_UNESCAPED_UNICODE ), 0, 1500 ) ) . "\n";
}
const OLD = 'casa-volterra-tv-launcher-fixed/casa-volterra-tv-launcher.php';
$uid = get_user_by( 'login', 'admin' )->ID;
$exp = time() + 3600;
$tok = WP_Session_Tokens::get_instance( $uid )->create( $exp );
$ck  = wp_generate_auth_cookie( $uid, $exp, 'logged_in', $tok );
$_COOKIE[ LOGGED_IN_COOKIE ] = $ck;
wp_set_current_user( $uid );
$nonce = wp_create_nonce( 'wp_rest' );
$jar   = LOGGED_IN_COOKIE . '=' . rawurlencode( $ck ) . '; ' . AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $uid, $exp, 'auth', $tok ) );
function http( string $m, string $url, array $h = array(), $body = null ): array {
	$r = wp_remote_request( $url, array( 'method' => $m, 'timeout' => 90, 'redirection' => 0, 'headers' => $h, 'body' => $body ) );
	return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( (int) wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
}
function tv( array $b, bool $auth = true ): array {
	[ $c, $t ] = http( 'POST', home_url( '/?rest_route=/cvm/v1/admin/tv' ), ( $auth ? array( 'Cookie' => $GLOBALS['jar'], 'X-WP-Nonce' => $GLOBALS['nonce'] ) : array() ) + array( 'Content-Type' => 'application/json' ), wp_json_encode( $b ) );
	return array( $c, json_decode( $t, true ) ?: substr( $t, 0, 600 ) );
}
/** Rilegge un'opzione scritta da un altro processo. */
function opt( string $k ) {
	wp_cache_flush();
	return get_option( $k );
}
function active(): bool {
	return in_array( OLD, (array) opt( 'active_plugins' ), true );
}

global $wpdb;
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
update_option( 'permalink_structure', '/%postname%/' );
foreach ( array( 'cvm_tv_on', 'cvm_tv_source', 'cvm_tv_old', 'cvm_tv_photo', 'cvm_tv_check' ) as $o ) {
	delete_option( $o );
}
update_option( 'active_plugins', array_values( array_diff( (array) get_option( 'active_plugins' ), array( OLD ) ) ) );
foreach ( get_posts( array( 'post_type' => array( 'cv_tv_screen', 'cv_tv_playlist', 'cv_tv_guide', 'cv_tv_kb' ), 'numberposts' => -1, 'post_status' => 'any' ) ) as $x ) {
	wp_delete_post( $x->ID, true );
}
update_option( 'cv_tv_settings', array( 'launcher_path' => 'tv', 'auth_token' => 'prova-1234', 'footer_text' => 'Piede di prova', 'current_guest_name' => 'Anna' ) );

// Il vecchio si attiva come farebbe WordPress, dalla pagina Plugin.
$r = http( 'GET', admin_url( 'plugins.php' ), array( 'Cookie' => $jar ) );
preg_match( '#action=activate(?:&amp;|&)plugin=casa-volterra-tv-launcher-fixed[^"]+#', $r[1], $m );
$go = admin_url( 'plugins.php?' . html_entity_decode( $m[0] ?? '' ) );
http( 'GET', $go, array( 'Cookie' => $jar ) );
check( active(), 'il vecchio plugin si attiva' );
wp_insert_post( array( 'post_type' => 'cv_tv_screen', 'post_status' => 'publish', 'post_title' => 'Benvenuto', 'meta_input' => array( '_cv_tv_template' => 'welcome' ) ) );
wp_insert_post( array( 'post_type' => 'cv_tv_guide', 'post_status' => 'publish', 'post_title' => 'Caldaia' ) );
[ $c, $before ] = http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) );
check( 200 === $c && str_contains( $before, 'Piede di prova' ) && str_contains( $before, 'casa-volterra-tv-launcher-fixed/assets/tv-player.js' ), 'con il plugin installato e basta, la TV usa il vecchio', $c );

check( in_array( tv( array( 'do' => 'new' ), false )[0], array( 401, 403 ), true ), 'senza accesso non si tocca nulla' );
$r = tv( array( 'do' => 'new', 'force' => true ) );
check( 422 === $r[0] && active(), 'senza fotografia non passa', $r );
$r = tv( array( 'do' => 'photo' ) );
check( 200 === $r[0], 'fotografia del vecchio', $r );
check( ! str_contains( (string) wp_json_encode( opt( 'cvm_tv_photo' ) ), 'prova-1234' ), 'la fotografia non contiene la chiave' );
$r = tv( array( 'do' => 'check' ) );
check( 200 === $r[0] && $r[1]['same'], 'vecchio contro vecchio: tutto uguale', opt( 'cvm_tv_check' ) );

$t = Util::today();
Bookings::upsert( array( 'uid' => 'smoobu:1', 'source' => 'smoobu', 'channel' => 'booking', 'external_id' => '1', 'status' => 'confirmed', 'arrival' => Util::add_days( $t, -1 ), 'departure' => Util::add_days( $t, 2 ), 'first_name' => 'A', 'last_name' => 'B', 'adults' => 2, 'children' => 0, 'total' => 1 ) );
$r = tv( array( 'do' => 'new' ) );
check( 409 === $r[0] && active(), 'con un ospite in casa si ferma', $r );
$w = CVM\Tv\Service::windows();
check( $w && $w[0]['from'] === Util::add_days( $t, 3 ), 'i giorni liberi partono dopo la partenza', $w );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );

$ajs = WP_PLUGIN_DIR . '/' . dirname( OLD ) . '/assets/admin-playlist.js';
$js  = file_get_contents( $ajs );
file_put_contents( $ajs, $js . "\n// cambiato" );
$r = tv( array( 'do' => 'new' ) );
check( 422 === $r[0] && active() && array( 'assets/admin-playlist.js' ) === CVM\Tv\Service::files()['diff'], 'se il vecchio codice è diverso non passa', $r );
file_put_contents( $ajs, $js );
check( CVM\Tv\Service::files()['same'], 'codice identico al vecchio', CVM\Tv\Service::files() );

$set = md5( serialize( opt( 'cv_tv_settings' ) ) );
$cr  = wp_next_scheduled( 'cv_tv_smoobu_cron' );
$r   = tv( array( 'do' => 'new' ) );
check( 200 === $r[0] && ! active() && 1 === (int) opt( 'cvm_tv_on' ), 'passaggio al nuovo', $r );
[ $c, $after ] = http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) );
check( 200 === $c && str_contains( $after, 'casa-volterra-manager/tv/assets/tv-player.js' ), 'la TV risponde dal nuovo', $c );
$r = tv( array( 'do' => 'check' ) );
check( 200 === $r[0] && $r[1]['same'], 'nuovo contro vecchio: tutto uguale', opt( 'cvm_tv_check' ) );
check( $set === md5( serialize( opt( 'cv_tv_settings' ) ) ) && $cr === wp_next_scheduled( 'cv_tv_smoobu_cron' ), 'impostazioni e lettura da Smoobu invariate' );
check( 403 === http( 'GET', home_url( '/tv/' ) )[0], 'senza chiave resta chiusa' );
check( 200 === http( 'GET', admin_url( 'edit.php?post_type=cv_tv_screen&page=cv-tv-settings' ), array( 'Cookie' => $jar ) )[0], 'le impostazioni della TV si aprono' );

// Ospiti dalle prenotazioni.
CVM\Settings::update( array( 'property' => array( 'checkin_time' => '15:00', 'checkout_time' => '10:00' ) ) );
$mk = static fn( string $id, int $a, int $z, string $n, string $st = 'confirmed' ) => Bookings::upsert( array( 'uid' => "smoobu:$id", 'source' => 'smoobu', 'channel' => 'booking', 'external_id' => $id, 'status' => $st, 'arrival' => Util::add_days( $t, $a ), 'departure' => Util::add_days( $t, $z ), 'first_name' => $n, 'last_name' => 'Rossi', 'adults' => 2, 'children' => 0, 'total' => 1 ) );
$mk( '101', -3, 0, 'Parte' );
$mk( '102', 0, 3, 'Arriva' );
$mk( '103', 5, 7, 'Dopo' );
$mk( '104', 3, 5, 'Annullata', 'cancelled' );
$at = static fn( string $h ): int => ( new DateTimeImmutable( "$t $h", wp_timezone() ) )->getTimestamp();
$nm = static fn( int $ts ): array => array_map( static fn( $b ) => $b['first_name'] ?? '', CVM\Tv\Source::pick( $ts ) );
check( array( 'Parte', 'Arriva' ) === $nm( $at( '09:00' ) ), 'prima dell\'uscita: in casa chi parte, poi chi arriva', $nm( $at( '09:00' ) ) );
check( array( 'Arriva', 'Dopo' ) === $nm( $at( '10:00' ) ), 'dopo l\'uscita: in casa chi arriva', $nm( $at( '10:00' ) ) );
$c0 = opt( 'cv_tv_settings' );
CVM\Tv\Source::write();
check( $c0 === opt( 'cv_tv_settings' ), 'spento: non scrive nulla' );
check( CVM\Tv\Source::compare() && ! str_contains( (string) wp_json_encode( CVM\Tv\Source::compare() ), 'cvm_guide=' ), 'il confronto non mostra i collegamenti alla guida' );
$r  = tv( array( 'do' => 'source-plugin' ) );
$s  = opt( 'cv_tv_settings' );
$ex = array_map( static fn( $b ) => trim( ( $b['first_name'] ?? '' ) . ' Rossi' ), CVM\Tv\Source::pick() );
check( 200 === $r[0] && $s['current_guest_name'] === $ex[0] && $s['next_guest_name'] === $ex[1] && 'prova-1234' === $s['auth_token'] && 'Piede di prova' === $s['footer_text'], 'accesa: scrive gli ospiti e lascia il resto', array( $r, $s ) );
$mk( '103', 5, 8, 'Cambiato' );
http( 'GET', home_url( '/wp-cron.php?doing_wp_cron' ) );
$hooks = http( 'POST', admin_url( 'admin-ajax.php' ), array( 'Cookie' => $jar ), array( 'action' => 'cv_tv_smoobu_sync', 'nonce' => wp_create_nonce( 'cv_tv_smoobu_nonce' ) ) );
check( 200 === $hooks[0] && str_contains( $hooks[1], '"success":true' ) && 'Piede di prova' === opt( 'cv_tv_settings' )['footer_text'] && 'prova-1234' === opt( 'cv_tv_settings' )['auth_token'], '"Sincronizza ora" usa le prenotazioni', $hooks );
check( 200 === http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) )[0], 'la TV risponde con i nuovi ospiti' );
check( 200 === tv( array( 'do' => 'source-smoobu' ) )[0] && 'smoobu' === opt( 'cvm_tv_source' ), 'si torna a Smoobu' );
wp_clear_scheduled_hook( 'cv_tv_smoobu_cron' );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );

// Un altro plugin riscrive gli indirizzi senza quelli della TV.
$rules = array_filter( (array) opt( 'rewrite_rules' ), static fn( $k ) => ! str_contains( $k, 'tv' ), ARRAY_FILTER_USE_KEY );
update_option( 'rewrite_rules', $rules );
http( 'GET', home_url( '/' ) );
check( 200 === http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) )[0], 'gli indirizzi persi si rimettono da soli' );

$r = tv( array( 'do' => 'old' ) );
check( 200 === $r[0] && active() && ! (int) opt( 'cvm_tv_on' ), 'ritorno al vecchio', $r );
$b = http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) );
check( 200 === $b[0] && str_contains( $b[1], 'casa-volterra-tv-launcher-fixed/assets/tv-player.js' ), 'la TV risponde di nuovo dal vecchio' );

check( 422 === tv( array( 'do' => 'source-plugin' ) )[0], 'con il vecchio acceso la fonte non si cambia' );

// Riaccendere il vecchio dalla pagina Plugin mentre il nuovo è acceso.
tv( array( 'do' => 'photo' ) );
tv( array( 'do' => 'new' ) );
check( ! active(), 'di nuovo al nuovo' );
$r = http( 'GET', $go, array( 'Cookie' => $jar ) );
check( 302 === $r[0] && active(), 'da Plugin il vecchio si riaccende senza errori', array( $r[0], substr( wp_strip_all_tags( $r[1] ), 0, 300 ) ) );
$b = http( 'GET', home_url( '/tv/' ), array( 'X-CV-Token' => 'prova-1234' ) );
check( 200 === $b[0] && str_contains( $b[1], 'launcher-fixed/assets/tv-player.js' ) && ! (int) opt( 'cvm_tv_on' ), 'e il nuovo si spegne da solo' );

echo "\n{$p} superati, {$f} falliti\n";
exit( $f ? 1 : 0 );
