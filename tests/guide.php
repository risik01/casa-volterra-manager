<?php
/** Test della guida ospiti con un Claude finto. Solo su un sito di prova. Uso: php tests/guide.php /percorso/di/wp-load.php (dopo integration.php) */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
$cvm_go = get_option( 'cvm_golive' );
CVM\GoLive::set( true );
register_shutdown_function( static fn() => update_option( 'cvm_golive', $GLOBALS['cvm_go'] ) );
use CVM\Guide\{Module, Page, Service, Store, Translator};
use CVM\Messages\{Service as Msg, Templates};
use CVM\Repo\{Bookings, Messages};
use CVM\{Secrets, Settings, Util};
$GLOBALS['p'] = $GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( string $route, array $body = array() ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/admin/guide/' . $route );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $body ) );
	return rest_do_request( $r );
}
global $wpdb;
$adm = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
wp_set_current_user( $adm );
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
$keep = array( get_option( Store::OPTION ), get_option( 'cvm_settings' ), get_option( 'cvm_secrets' ) );
Settings::update( array( 'modules' => array( 'guide' => true, 'messages' => true ), 'property' => array( 'phone' => '+39 000 111', 'address' => 'Via Prova 1' ), 'messages' => array( 'auto_enabled' => true, 'guide_url' => '', 'documents3_mode' => 'suggest', 'documents3_days' => 0, 'documents3_time' => '09:00', 'documents3_de' => 'Hallo {guide_link} {lockbox_code} {wifi_password}' ) ) );
Secrets::set( 'anthropic_api_key', 'finta' );
$mk = static function ( string $id, int $from, int $to, array $x = array() ): array {
	$r = Bookings::upsert( $x + array( 'uid' => "t:{$id}", 'source' => 'manual', 'channel' => 'airbnb', 'status' => 'confirmed', 'email' => 'a@example.com', 'first_name' => '<b>Eva</b>', 'arrival' => Util::add_days( Util::today(), $from ), 'departure' => Util::add_days( Util::today(), $to ) ) );
	return Bookings::find( $r['id'] );
};
$r = rest( 'save', array( 'settings' => array( 'source' => 'it', 'langs' => array( 'en', 'de', 'it', 'xx' ), 'wifi_name' => 'Rete', 'hero' => 'javascript:alert(1)', 'show_weather' => false ), 'lockbox_code' => '9341', 'wifi_password' => 'segretissima', 'sections' => array(
	array( 'id' => 'access', 'icon' => '🔑', 'title' => 'Accesso', 'body' => '<p>Codice: <strong>{lockbox_code}</strong> <a href="https://x.it/a">qui</a></p><script>alert(1)</script>', 'when' => array( 'before', 'during' ), 'active' => true ),
	array( 'id' => 'access', 'icon' => 'zzz', 'title' => 'WiFi', 'body' => '{wifi_name} / {wifi_password}', 'active' => true ),
	array( 'title' => 'Spenta', 'body' => 'INVISIBILE', 'active' => false ),
	array( 'title' => '', 'body' => 'x' ),
) ) );
$d = $r->get_data();
check( 200 === $r->get_status() && 3 === count( $d['sections'] ) && $d['sections'][0]['id'] !== $d['sections'][1]['id'], 'salvataggio: senza titolo scartata, id unici', $d );
check( array( 'en', 'de' ) === $d['settings']['langs'] && '' === $d['settings']['hero'] && 'ℹ️' === $d['sections'][1]['icon'], 'opzioni ripulite', $d['settings'] );
check( ! str_contains( $d['sections'][0]['body'], '<script' ), 'niente script nei testi' );
check( 4 === count( $d['pending'] ), 'traduzioni da fare: solo sezioni accese', $d['pending'] );
check( ! str_contains( (string) wp_json_encode( get_option( Store::OPTION ) ) . wp_json_encode( Settings::export() ) . wp_json_encode( get_option( 'cvm_secrets' ) ), '9341' ), 'codice mai in chiaro nel database o nell\'esportazione' );

$b = $mk( 'a', 0, 3, array( 'lang' => 'de' ) );
$u = Service::url( $b );
parse_str( (string) wp_parse_url( $u, PHP_URL_QUERY ), $q );
check( 32 === strlen( $q['cvm_guide'] ) && Service::url( Bookings::find( (int) $b['id'] ) ) === $u && (int) Service::find( $q['cvm_guide'] )['id'] === (int) $b['id'], 'indirizzo personale stabile' );
check( null === Service::find( 'preview' ) && null === Service::find( str_repeat( 'a', 32 ) ) && null === Service::find( '' ), 'indirizzi inventati rifiutati' );
$b = Bookings::find( (int) $b['id'] );
$h = Page::html( $b, 'x' );
check( ! str_contains( $h, '9341' ) && ! str_contains( $h, 'segretissima' ) && ! str_contains( $h, 'Accesso' ) && str_contains( $h, 'Kurtaxe' ), 'guida chiusa: nessun contenuto, avviso in tedesco' );
check( Module::waiting( $b ) && '' === Templates::vars( $b, 'it' )['guide_link'], 'guida chiusa: nessun link nei messaggi' );
$noon = ( new DateTimeImmutable( Util::today() . ' 12:00', wp_timezone() ) )->getTimestamp();
Msg::automate( $noon );
check( ! Messages::find_by_dedupe( "auto:documents3:{$b['id']}" ), 'messaggio guida in attesa dello sblocco' );
check( 200 === rest( 'unlock', array( 'booking' => (int) $b['id'], 'on' => true ) )->get_status(), 'sblocco' );
$b = Bookings::find( (int) $b['id'] );
Msg::automate( $noon );
$m = Messages::find_by_dedupe( "auto:documents3:{$b['id']}" );
check( $m && str_contains( $m['body'], 'cvm_guide=' ), 'dopo lo sblocco il messaggio ha il link', $m );
$h = Page::html( $b, 'x' );
check( str_contains( $h, '9341' ) && str_contains( $h, 'segretissima' ) && ! str_contains( $h, 'INVISIBILE' ), 'guida aperta: codice e Wi-Fi, sezione spenta nascosta' );
check( ! str_contains( $h, '<b>Eva' ) && str_contains( $h, 'Willkommen, &lt;b&gt;Eva' ), 'nome ripulito' );
check( str_contains( $h, 'wa.me/39000111' ), 'WhatsApp con il telefono delle impostazioni' );

$far = $mk( 'b', 10, 12 );
Service::set_unlocked( (int) $far['id'], true );
$far = Bookings::find( (int) $far['id'] );
$h   = Page::html( $far, 'x', 'it' );
check( ! str_contains( $h, '9341' ) && str_contains( $h, 'poco prima del tuo arrivo' ), 'codice nascosto troppo in anticipo' );
check( str_contains( $m['body'], '9341' ) && str_contains( $m['body'], 'segretissima' ) && ! str_contains( $m['body'], '{' ), 'messaggio della vigilia con codice e Wi-Fi', $m['body'] );
$rf = Templates::render( 'documents3', $far, 'de' );
$rl = Templates::render( 'info', array( 'guide_unlocked' => null ) + $b, 'it' );
check( array( '{lockbox_code}' ) === $rf['missing'] && in_array( '{lockbox_code}', $rl['missing'], true ) && in_array( '{wifi_password}', $rl['missing'], true ) && ! str_contains( $rl['body'], '9341' ), 'codice nei messaggi: né in anticipo né senza documenti', array( $rf['missing'], $rl['missing'] ) );
$ri = Templates::render( 'info', $far, 'it' );
check( ! $ri['missing'] && str_contains( $ri['body'], '9341' ) && str_contains( $ri['body'], 'segretissima' ) && str_contains( $ri['body'], 'Gioconovo' ) && ! str_contains( Templates::render( 'info', array( 'status' => 'cancelled' ) + $far, 'it' )['body'], '9341' ), 'documenti accettati: un solo messaggio con tutto; prenotazione cancellata: niente codice', $ri );
$sa = Templates::render( 'info', array( 'id' => 0 ) + $b, 'it' )['body'] . wp_json_encode( Templates::sample( 'it' ) );
check( ! str_contains( $sa, '9341' ) && ! str_contains( $sa, 'segretissima' ), 'anteprime senza codici veri' );
$arr = ( new DateTimeImmutable( $far['arrival'] . ' ' . Settings::get( 'property.checkin_time' ), wp_timezone() ) )->getTimestamp();
$dep = ( new DateTimeImmutable( $far['departure'] . ' ' . Settings::get( 'property.checkout_time' ), wp_timezone() ) )->getTimestamp();
check( ! Service::code_visible( $far, $arr - 24 * 3600 - 60 ) && Service::code_visible( $far, $arr - 24 * 3600 + 60 ) && Service::code_visible( $far, $dep - 60 ) && ! Service::code_visible( $far, $dep + 60 ), 'codice: da 24 ore prima al check-out' );
check( ! Service::expired( $far, $dep + 6 * DAY_IN_SECONDS ) && Service::expired( $far, $dep + 8 * DAY_IN_SECONDS ), 'guida chiusa una settimana dopo' );
check( ! Service::code_visible( array( 'status' => 'cancelled' ) + $far, $arr ), 'prenotazione cancellata: niente codice' );
$past = $mk( 'c', -4, -1 );
Service::set_unlocked( (int) $past['id'], true );
check( ! str_contains( Page::html( Bookings::find( (int) $past['id'] ), 'x', 'it' ), 'Accesso' ), 'dopo la partenza sparisce la sezione "prima e durante"' );

foreach ( array( array( array( 'lang' => 'de' ), 'de' ), array( array( 'lang' => 'pl' ), 'en' ), array( array( 'country' => 'AT' ), 'de' ), array( array( 'country' => 'FR' ), 'en' ), array( array( 'phone' => '0049 170' ), 'de' ), array( array( 'phone' => '+39 347' ), 'it' ), array( array(), 'en' ) ) as [ $x, $exp ] ) {
	check( $exp === Service::lang( $x ), 'lingua ' . wp_json_encode( $x ) . " → {$exp}", Service::lang( $x ) );
}
check( 'it' === Service::lang( array( 'lang' => 'de' ), 'it' ) && 'de' === Service::lang( array(), 'xx', 'de-DE,de' ), 'scelta dell\'ospite e lingua del browser' );

$GLOBALS['fake'] = static fn( array $in ): string => "```json\n" . wp_json_encode( array( 'title' => 'EN ' . $in['title'], 'body' => str_replace( 'Codice', 'Code', $in['body'] ) ) ) . "\n```";
add_filter( 'cvm_anthropic_transport', static fn() => static function ( $url, $h, $body ) {
	$j = json_decode( $body, true );
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'text', 'text' => $GLOBALS['fake']( json_decode( $j['messages'][0]['content'], true ) ) ) ) ) ) );
} );
$r = rest( 'translate', array( 'id' => 'access', 'lang' => 'en' ) );
check( 200 === $r->get_status() && 'EN Accesso' === Store::get()['sections'][0]['tr']['en']['title'] && 3 === count( Store::pending() ), 'traduzione salvata', $r->get_data() );
check( str_contains( Page::html( $b, 'x', 'en' ), 'EN Accesso' ), 'traduzione mostrata' );
check( 404 === rest( 'translate', array( 'id' => 'access', 'lang' => 'fr' ) )->get_status(), 'lingua non attiva rifiutata' );
$GLOBALS['fake'] = static fn( array $in ): string => (string) wp_json_encode( array( 'title' => 'X', 'body' => str_replace( '{lockbox_code}', '0000', $in['body'] ) ) );
check( 502 === rest( 'translate', array( 'id' => 'access', 'lang' => 'de' ) )->get_status() && ! isset( Store::get()['sections'][0]['tr']['de'] ), 'traduzione che tocca il codice scartata' );
$GLOBALS['fake'] = static fn( array $in ): string => (string) wp_json_encode( array( 'title' => 'X', 'body' => str_replace( 'x.it/a', 'x.it/b', $in['body'] ) ) );
check( 502 === rest( 'translate', array( 'id' => 'access', 'lang' => 'de' ) )->get_status(), 'traduzione che cambia un link scartata' );
$g = Store::get();
$g['sections'][0]['body'] .= '<p>Nuovo</p>';
$d = rest( 'save', $g )->get_data();
check( isset( $d['sections'][0]['tr']['en'] ) && in_array( array( 'id' => 'access', 'lang' => 'en', 'stale' => true ), $d['pending'], true ), 'testo cambiato: traduzione da aggiornare' );
check( '9341' === Secrets::get( 'lockbox_code' ), 'salvare senza il codice non lo cancella' );
$g = Store::get();
$g['sections'][0]['tr']['en']['touched'] = true;
check( ! array_filter( rest( 'save', $g )->get_data()['pending'], static fn( $x ) => 'access' === $x['id'] && 'en' === $x['lang'] ), 'traduzione corretta a mano: a posto' );
wp_set_current_user( 0 );
check( 401 === rest( 'save', array() )->get_status() && 401 === rest( 'unlock', array( 'booking' => 1 ) )->get_status(), 'solo chi gestisce può modificare' );
Settings::update( array( 'x' => 1 ) );
update_option( Store::OPTION, $keep[0] ?: array(), false );
update_option( 'cvm_settings', $keep[1] );
update_option( 'cvm_secrets', $keep[2] ?: array(), false );
check( CVM\Guide\Store::hash( array( 'title' => 'A', 'body' => "<p>Uno</p>\n<p>Due <strong>x</strong> y</p>" ) ) === CVM\Guide\Store::hash( array( 'title' => 'A', 'body' => '<p>Uno</p><p>Due <strong>x</strong> y</p>' ) ) && CVM\Guide\Store::hash( array( 'title' => 'A', 'body' => '<p>Uno</p>' ) ) !== CVM\Guide\Store::hash( array( 'title' => 'A', 'body' => '<p>Una</p>' ) ), 'gli a capo non fanno invecchiare le traduzioni' );
$keep = get_option( 'cvm_guide' );
CVM\Guide\Store::save( array( 'settings' => array( 'source' => 'it', 'langs' => array( 'en' ) ), 'sections' => array(
	array( 'id' => 'access', 'title' => 'Accesso', 'active' => true, 'body' => '<p>Codice: {lockbox_code}</p><h3>ZTL</h3><p>Dalle 9 alle 22.</p>', 'tr' => array( 'en' => array( 'title' => 'Access', 'body' => '<p>Code: {lockbox_code}</p><h3>ZTL</h3><p>From 9 to 22.</p>' ) ) ),
	array( 'id' => 'parking', 'title' => 'Parcheggio', 'active' => true, 'body' => '<p>Vicino:</p><ul><li>Uno</li><li>Due</li></ul>' ),
) ) );
$di = CVM\Guide\Service::directions( 'it' );
check( str_contains( $di, "- Uno\n- Due" ) && strpos( $di, 'Vicino' ) < strpos( $di, 'ZTL' ) && ! str_contains( $di, 'Codice' ) && str_contains( CVM\Guide\Service::directions( 'en' ), 'From 9' ), 'indicazioni prese dalla guida, senza codici', $di );
update_option( 'cvm_guide', $keep, false );
/* Vecchia guida pubblica */
delete_option( 'cvm_old_guide' );
$old = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'La tua Guida Personale', 'post_name' => 'la-tua-guida-personale', 'post_content' => '<p>ZZSEGRETO 9876</p>' ) );
$wel = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'ZZ Welcome', 'post_content' => '<a href="/la-tua-guida-personale/">x</a>' ) );
$net = static fn( string $u ) => wp_remote_get( untrailingslashit( get_option( 'home' ) ) . $u, array( 'redirection' => 0, 'timeout' => 20 ) );
CVM\Guide\OldPage::close();
check( 'private' === get_post_status( $old ) && str_contains( get_post( $old )->post_content, 'ZZSEGRETO' ) && str_contains( implode( CVM\Guide\OldPage::info()['used'] ), 'ZZ Welcome' ), 'vecchia guida: privata, non cancellata, e si sa chi la usava', CVM\Guide\OldPage::info() );
$r = $net( '/la-tua-guida-personale/' );
$e = $net( '/en/la-tua-guida-personale/' );
check( 404 === wp_remote_retrieve_response_code( $r ) && str_contains( $r['body'], 'La tua guida è personale' ) && str_contains( $e['body'], 'Your guide is personal' ) && str_contains( $r['body'], 'noindex' ), 'vecchio link: avviso, fuori da Google' );
$leak = array_filter( array( '/la-tua-guida-personale/', '/en/la-tua-guida-personale/', '/?page_id=' . $old, '/?s=ZZSEGRETO', '/?rest_route=/wp/v2/pages/' . $old, '/?rest_route=/wp/v2/search&search=ZZSEGRETO', '/la-tua-guida-personale/feed/' ), static fn( $u ) => str_contains( str_replace( 's=ZZSEGRETO', '', wp_remote_retrieve_body( $net( $u ) ) ), 'ZZSEGRETO 9876' ) );
check( ! $leak, 'il codice non esce da nessuna parte', $leak );
wp_update_post( array( 'ID' => $old, 'post_status' => 'publish' ) );
CVM\Guide\OldPage::close();
check( 'publish' === get_post_status( $old ), 'si chiude una volta sola: poi decide il proprietario' );
wp_delete_post( $old, true );
wp_delete_post( $wel, true );
delete_option( 'cvm_old_guide' );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
