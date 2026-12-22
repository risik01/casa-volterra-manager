<?php
/** Test di archivio protetto, Alloggiati Web e ricevute con un portale finto. Solo su un sito di prova. Uso: php tests/police.php /percorso/di/wp-load.php (dopo integration.php) */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '10.3.0.1';
require $argv[1];
use CVM\Checkin\{Service as Checkin, Store};
use CVM\Police\{Client, Receipts, Record, Service, Tables};
use CVM\Repo\Bookings;
use CVM\{Secrets, Settings, Util, Vault};
$GLOBALS['p'] = $GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( string $route, array $body ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/admin/' . $route );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $body ) );
	return rest_do_request( $r );
}
global $wpdb;
$adm  = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
$keep = array( get_option( 'cvm_settings' ), get_option( 'cvm_secrets' ) );
foreach ( array( Bookings::table(), Store::table(), Receipts::table() ) as $t ) {
	$wpdb->query( "DELETE FROM {$t}" );
}
delete_option( 'cvm_vault' );
delete_option( 'cvm_police_tables' );
delete_option( 'cvm_police_map' );
delete_transient( 'cvm_police_receipts' );
Secrets::set( 'vault_totp', '' );
$GLOBALS['mails'] = array();
add_filter( 'pre_wp_mail', static function ( $n, $a ) { $GLOBALS['mails'][] = $a; return true; }, 10, 2 );
Settings::update( array( 'modules' => array( 'checkin' => true, 'compliance' => true ), 'checkin' => array( 'require_id' => true, 'doc_mode' => 'off' ), 'police' => array( 'user' => 'PI000001', 'mode' => 'manual' ), 'property' => array( 'max_guests' => 4, 'checkin_time' => '00:00' ) ) );

/* Archivio protetto */
check( '94287082' === '94' . Vault::code( 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1 ) && '005924' === Vault::code( 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv( 1234567890, 30 ) ), 'codici uguali agli esempi dello standard RFC 6238' );
check( 401 === rest( 'vault', array( 'do' => 'start' ) )->get_status(), 'archivio: solo per chi gestisce' );
wp_set_current_user( $adm );
check( 403 === rest( 'vault', array( 'do' => 'start' ) )->get_status() && ! Vault::open(), 'senza sessione del browser non si apre' );
$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $adm, time() + 3600, 'logged_in', WP_Session_Tokens::get_instance( $adm )->create( time() + 3600 ) );
check( 403 === rest( 'police', array( 'do' => 'connect' ) )->get_status(), 'adempimenti chiusi senza authenticator' );
$d   = rest( 'vault', array( 'do' => 'start' ) )->get_data();
$sec = str_replace( ' ', '', $d['secret'] );
$now = static fn(): int => intdiv( time(), 30 );
check( 32 === strlen( $sec ) && str_starts_with( $d['uri'], 'otpauth://totp/' ) && ! Vault::configured(), 'attivazione da confermare con un codice' );
check( 422 === rest( 'vault', array( 'do' => 'confirm', 'code' => '000000' ) )->get_status() && ! Vault::configured(), 'codice sbagliato: non si attiva' );
$used = Vault::code( $sec, $now() );
$rec  = rest( 'vault', array( 'do' => 'confirm', 'code' => $used ) )->get_data()['recovery'];
check( 8 === count( $rec ) && Vault::open() && ! str_contains( wp_json_encode( array( get_option( 'cvm_vault' ), get_option( 'cvm_secrets' ) ) ), $sec ) && ! str_contains( wp_json_encode( get_option( 'cvm_vault' ) ), $rec[0] ), 'attivato: segreto cifrato, codici di recupero non leggibili' );
rest( 'vault', array( 'do' => 'lock' ) );
check( ! Vault::open() && 403 === rest( 'vault', array( 'do' => 'start' ) )->get_status(), 'chiuso: non si può registrare un altro telefono' );
check( 422 === rest( 'vault', array( 'do' => 'unlock', 'code' => $used ) )->get_status(), 'un codice già usato non vale più' );
check( 200 === rest( 'vault', array( 'do' => 'unlock', 'code' => $rec[0] ) )->get_status() && Vault::open(), 'codice di recupero valido' );
rest( 'vault', array( 'do' => 'lock' ) );
check( 422 === rest( 'vault', array( 'do' => 'unlock', 'code' => $rec[0] ) )->get_status(), 'codice di recupero valido una volta sola' );
for ( $i = 0; $i < 4; $i++ ) {
	rest( 'vault', array( 'do' => 'unlock', 'code' => '111111' ) );
}
check( 429 === rest( 'vault', array( 'do' => 'unlock', 'code' => $rec[1] ) )->get_status() && str_contains( wp_json_encode( $GLOBALS['mails'] ), 'Troppi codici' ), 'cinque errori: blocco e avviso' );
$v          = get_option( 'cvm_vault' );
$v['fails'] = array();
update_option( 'cvm_vault', $v );
rest( 'vault', array( 'do' => 'unlock', 'code' => $rec[1] ) );
check( Vault::open(), 'sblocco dopo l\'attesa' );

/* Accesso con lo stesso codice */
$usr = get_user_by( 'id', $adm );
check( Vault::gate( $usr ) === $usr, 'accesso: senza doppia verifica basta la password' );
rest( 'vault', array( 'do' => 'login-on' ) );
check( Vault::login_on() && is_wp_error( Vault::gate( $usr ) ) && is_wp_error( Vault::gate( new WP_Error( 'x' ) ) ), 'accesso: da fuori la pagina di login la sola password non basta' );
$sub = new WP_User( (object) array( 'ID' => 0, 'user_login' => 'ospite' ) );
check( Vault::gate( $sub ) === $sub, 'accesso: chi non gestisce il sito non cambia' );

/* Portale finto */
$GLOBALS['log'] = array();
$GLOBALS['fail'] = '';
$GLOBALS['pdf'] = array();
add_filter( 'cvm_police_transport', static fn() => static function ( string $m, string $url, string $body ): array {
	$GLOBALS['log'][] = $m;
	if ( $m === $GLOBALS['fail'] ) {
		throw new RuntimeException( 'rete caduta' );
	}
	$x = new DOMDocument();
	$x->loadXML( $body );
	$val = static fn( $n ) => $x->getElementsByTagNameNS( 'AlloggiatiService', $n )->item( 0 )?->textContent;
	$ok  = '<esito>true</esito><ErroreCod/><ErroreDes/><ErroreDettaglio/>';
	$w   = static fn( string $in ) => array( 200, '<?xml version="1.0" encoding="utf-8"?><s:Envelope xmlns:s="http://www.w3.org/2003/05/soap-envelope"><s:Body><' . $m . 'Response xmlns="AlloggiatiService">' . $in . '</' . $m . 'Response></s:Body></s:Envelope>' );
	if ( 'GenerateToken' === $m ) {
		return $w( 'segreta&<' === $val( 'Password' ) && 'chiave' === $val( 'WsKey' ) ? '<GenerateTokenResult><issued>x</issued><expires>x</expires><token>TOK</token></GenerateTokenResult><result>' . $ok . '</result>' : '<GenerateTokenResult/><result><esito>false</esito><ErroreDes>Credenziali errate</ErroreDes></result>' );
	}
	if ( 'TOK' !== $val( 'token' ) ) {
		return array( 500, '' );
	}
	if ( 'Tabella' === $m ) {
		$csv = "Codice;Descrizione;Provincia;DataFineVal\n";
		if ( 'Luoghi' === $val( 'tipo' ) ) {
			$csv .= "100000100;ITALIA;ES;\n100000216;GERMANIA;ES;\n100000999;REPUBBLICA CECA;ES;\n409050026;PISA;PI;\n409050039;VOLTERRA;PI;\n409050001;FORLI';FC;\n409050002;CASTELNUOVO DI VAL DI CECINA;PI;\n409050003;VOLTERRA;PI;01/01/1950\n";
			for ( $i = 0; $i < 1100; $i++ ) {
				$csv .= ( 401100000 + $i ) . ";COMUNE {$i};TO;\n";
			}
		} else {
			$csv = "Codice;Descrizione\nIDENT;CARTA DI IDENTITA'\nPASOR;PASSAPORTO ORDINARIO\nPATEN;PATENTE DI GUIDA\n";
		}
		return $w( '<TabellaResult>' . $ok . '</TabellaResult><CSV>' . $csv . '</CSV>' );
	}
	if ( 'Ricevuta' === $m ) {
		$p = $GLOBALS['pdf'][ substr( $val( 'Data' ), 0, 10 ) ] ?? '';
		return $w( $p ? "<RicevutaResult>{$ok}</RicevutaResult><PDF>" . base64_encode( $p ) . '</PDF>' : '<RicevutaResult><esito>false</esito><ErroreDes>Nessuna ricevuta</ErroreDes></RicevutaResult>' );
	}
	if ( 'Authentication_Test' === $m ) {
		return $w( "<{$m}Result>{$ok}</{$m}Result>" );
	}
	$det = '';
	$n   = 0;
	foreach ( $x->getElementsByTagNameNS( 'AlloggiatiService', 'string' ) as $l ) {
		$GLOBALS['last'][ $m ][] = $l->textContent;
		$good = ! str_contains( $l->textContent, 'RIFIUTATO' );
		$n   += $good ? 1 : 0;
		$det .= '<EsitoOperazioneServizio>' . ( $good ? $ok : '<esito>false</esito><ErroreDes>Dato errato</ErroreDes>' ) . '</EsitoOperazioneServizio>';
	}
	return $w( "<{$m}Result>{$ok}</{$m}Result><result><SchedineValide>{$n}</SchedineValide><Dettaglio>{$det}</Dettaglio></result>" );
} );
rest( 'police', array( 'do' => 'keys', 'password' => 'sbagliata', 'wskey' => 'chiave' ) );
check( 502 === rest( 'police', array( 'do' => 'connect' ) )->get_status(), 'credenziali errate segnalate' );
rest( 'police', array( 'do' => 'keys', 'password' => 'segreta&<' ) );
$r = rest( 'police', array( 'do' => 'connect' ) )->get_data();
check( str_contains( $r['message'] ?? '', '1108 luoghi' ), 'collegato, tabelle scaricate', $r );
check( '409050039' === Tables::town( 'volterra', 'PI' ) && '409050001' === Tables::town( 'Forlì', 'FC' ) && '' === Tables::town( 'Volterra', 'FI' ) && '100000216' === Tables::state( 'DE' ) && '100000999' === Tables::state( 'CZ' ), 'comuni e Stati riconosciuti' );

$main = array( 'last' => "D'Àvila", 'first' => 'José María', 'sex' => 'M', 'birth' => '1980-02-03', 'citizenship' => 'IT', 'birth_country' => 'IT', 'birth_town' => 'Pisa', 'birth_prov' => 'PI', 'doc' => 'id', 'num' => 'CA12345ZZ', 'doc_country' => 'IT', 'doc_town' => 'Volterra', 'doc_prov' => 'PI' );
$two  = array( 'last' => 'Müller', 'first' => 'Jörg', 'sex' => 'F', 'birth' => '1979-01-01', 'citizenship' => 'DE', 'birth_country' => 'DE' );
$mk   = static function ( string $uid, int $from, array $guests, bool $id = true ): array {
	$r = Bookings::upsert( array( 'uid' => $uid, 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'first_name' => 'Eva', 'adults' => 2, 'arrival' => Util::add_days( Util::today(), $from ), 'departure' => Util::add_days( Util::today(), $from + 3 + (int) substr( $uid, 2 ) ) ) );
	$b = Bookings::find( $r['id'] );
	[ $g, $e ] = Checkin::validate( $b, array( 'confirm' => 1, 'party' => 'family', 'guests' => $guests ) );
	if ( $e ) {
		throw new RuntimeException( wp_json_encode( $e ) );
	}
	Checkin::submit( $b, $g, 'it' );
	if ( $id ) {
		Store::put( (int) $b['id'], array( 'identified_at' => Util::now_mysql() ) );
	}
	return $b;
};
$st = static fn( array $b ): string => Service::status( Store::get( (int) $b['id'] ) );
$b  = $mk( 't:1', 0, array( $main, $two ), false );
$l  = Service::build( $b, Store::get( (int) $b['id'] ) );
$a  = $l['lines'][0];
check( ! $l['problems'] && 168 === strlen( $a ) && 168 === strlen( $l['lines'][1] ), 'schedine di 168 caratteri', $l );
check( '17' === substr( $a, 0, 2 ) && wp_date( 'd/m/Y' ) === substr( $a, 2, 10 ) && '04' === substr( $a, 12, 2 ) && "D'AVILA" === trim( substr( $a, 14, 50 ) ) && 'JOSE MARIA' === trim( substr( $a, 64, 30 ) ) && '1' === $a[94] && '03/02/1980' === substr( $a, 95, 10 ) && '409050026PI100000100100000100IDENTCA12345ZZ' === substr( $a, 105, 43 ) && '409050039' === substr( $a, 159, 9 ), 'ogni campo al suo posto', $a );
$a = $l['lines'][1];
check( '19' === substr( $a, 0, 2 ) && 'MULLER' === trim( substr( $a, 14, 50 ) ) && str_repeat( ' ', 11 ) . '100000216100000216' . str_repeat( ' ', 34 ) === substr( $a, 105 ), 'nato all\'estero e familiare senza documento', $a );
check( str_contains( rest( 'police', array( 'do' => 'send', 'booking' => $b['id'] ) )->get_data()['message'], 'identità' ) && ! in_array( 'Send', $GLOBALS['log'], true ), 'senza riconoscimento non si invia' );
Store::put( (int) $b['id'], array( 'identified_at' => Util::now_mysql() ) );
$r = rest( 'police', array( 'do' => 'send', 'booking' => $b['id'] ) );
check( 200 === $r->get_status() && 'sent' === $st( $b ) && $GLOBALS['last']['Test'] === $GLOBALS['last']['Send'], 'prima controllate, poi inviate', $r->get_data() );
rest( 'police', array( 'do' => 'send', 'booking' => $b['id'] ) );
rest( 'police', array( 'do' => 'retry', 'booking' => $b['id'] ) );
Settings::update( array( 'police' => array( 'mode' => 'auto' ) ) );
Service::tick();
check( 1 === count( array_keys( $GLOBALS['log'], 'Send', true ) ), 'mai due invii della stessa prenotazione' );
Settings::update( array( 'police' => array( 'mode' => 'manual' ) ) );

$b2 = $mk( 't:2', 0, array( array( 'last' => 'Rifiutato' ) + $main ) );
rest( 'police', array( 'do' => 'send', 'booking' => $b2['id'] ) );
check( 'error' === $st( $b2 ) && 1 === count( array_keys( $GLOBALS['log'], 'Send', true ) ), 'dati rifiutati al controllo: niente invio' );
$b3 = $mk( 't:3', 0, array( array( 'birth_town' => 'Castelnuovo Val Cecina', 'last' => 'Иванов' ) + $main ) );
$pr = Service::build( $b3, Store::get( (int) $b3['id'] ) )['problems'];
check( 2 === count( $pr ) && '409050002' === $pr[1]['options'][0][0], 'comune e nome da correggere, con il più simile per primo', $pr );
rest( 'police', array( 'do' => 'fix', 'booking' => $b3['id'], 'fix' => array( '0.last' => 'Ivanov', '0.birth_town' => '409050002', '0.role' => '99' ) ) );
$l = Service::build( $b3, Store::get( (int) $b3['id'] ) );
check( ! $l['problems'] && str_contains( $l['lines'][0], 'IVANOV' ) && str_starts_with( $l['lines'][0], '16' ), 'correzioni applicate' );
$GLOBALS['fail'] = 'Send';
rest( 'police', array( 'do' => 'send', 'booking' => $b3['id'] ) );
$n = count( $GLOBALS['log'] );
Settings::update( array( 'police' => array( 'mode' => 'auto' ) ) );
Service::tick();
check( 'uncertain' === $st( $b3 ) && 1 === count( array_keys( array_slice( $GLOBALS['log'], 0, $n ), 'Send', true ) ) - 1 && ! in_array( 'Send', array_slice( $GLOBALS['log'], $n ), true ), 'rete caduta durante l\'invio: esito incerto, nessuna ripetizione da sola' );
$GLOBALS['fail'] = '';
check( 200 === rest( 'police', array( 'do' => 'retry', 'booking' => $b3['id'] ) )->get_status(), 'reinvio solo se lo decidi tu' );
Service::tick();
check( 'sent' === $st( $b3 ), 'invio automatico' );
$old = $mk( 't:4', -3, array( $main ) );
$fut = $mk( 't:5', 9, array( $main ) );
Service::tick();
check( '' === $st( $old ) . $st( $fut ), 'fuori dai termini non si invia' );
Checkin::test_booking( true );
$tb = Checkin::test_booking();
check( $tb && str_contains( Service::blocker( $tb, Checkin::state( $tb ) ), 'prova' ), 'la prenotazione di prova non va alla Polizia' );
Checkin::test_remove();
check( null === Checkin::test_booking(), 'prova tolta' );

/* Ricevute */
$y = Util::add_days( Util::today(), -1 );
$wpdb->query( $wpdb->prepare( 'UPDATE ' . Store::table() . ' SET police_at = %s WHERE booking_id = %d', $y . ' 18:00:00', $b['id'] ) );
check( array( $y ) === Receipts::missing(), 'ricevuta di ieri da scaricare' );
$GLOBALS['pdf'] = array( $y => "%PDF-1.4\n\0prova", Util::add_days( Util::today(), -20 ) => '%PDF vecchia' );
Receipts::auto();
check( "%PDF-1.4\n\0prova" === Receipts::pdf( $y ) && array() === Receipts::missing(), 'scaricata da sola' );
check( ! str_contains( (string) $wpdb->get_var( 'SELECT pdf FROM ' . Receipts::table() ), 'PDF' ), 'ricevuta cifrata' );
$tot = 0;
for ( $from = 1; $from; $from = $x['next'] ) {
	$x    = rest( 'police', array( 'do' => 'receipts', 'from' => $from ) )->get_data();
	$tot += $x['saved'];
}
check( 1 === $tot && 2 === count( Receipts::all() ), 'recuperate anche quelle vecchie, senza doppioni' );
$GLOBALS['pdf'][ $y ] = '%PDF diversa';
Receipts::fetch( array( $y ) );
check( "%PDF-1.4\n\0prova" === Receipts::pdf( $y ), 'una ricevuta salvata non si sovrascrive' );
$page = static function ( array $g ): string {
	$_GET = array( 'page' => 'cvm-compliance' ) + $g;
	ob_start();
	CVM\Admin\CompliancePage::render();
	return (string) ob_get_clean();
};
$h = $page( array() ) . $page( array( 'tab' => 'ricevute' ) ) . $page( array( 'tab' => 'opzioni' ) );
check( str_contains( $h, 'Inviata' ) && str_contains( $h, 'Scarica PDF' ) && ! str_contains( $h, 'segreta' ), 'schermate con archivio aperto' );
rest( 'vault', array( 'do' => 'lock' ) );
$h = $page( array( 'tab' => 'ricevute' ) );
check( ! str_contains( $h, 'Scarica' ) && str_contains( $h, 'Archivio protetto' ), 'archivio chiuso: non si vede nulla' );
check( is_array( CVM\Police\Module::health() ), 'avvisi del cruscotto' );
set_site_transient( 'cvm_update_release', array( 'repo' => CVM\Updater::repo(), 'release' => array( 'version' => '99.0.0', 'package' => 'https://x/y.zip', 'url' => '', 'notes' => '', 'published' => '' ) ) );
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
set_current_screen( 'dashboard' );
$u = CVM\Updater::show( (object) array( 'response' => array() ) );
check( '99.0.0' === $u->response[ plugin_basename( CVM_FILE ) ]->new_version, 'nuova versione sempre visibile in Aggiornamenti' );
delete_site_transient( 'cvm_update_release' );
update_option( 'cvm_settings', $keep[0] );
update_option( 'cvm_secrets', $keep[1] ?: array(), false );
Secrets::set( 'vault_totp', '' );
delete_option( 'cvm_vault' );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
