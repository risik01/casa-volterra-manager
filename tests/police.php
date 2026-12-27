<?php
/** Test di archivio protetto, Alloggiati Web e ricevute con un portale finto. Solo su un sito di prova. Uso: php tests/police.php /percorso/di/wp-load.php (dopo integration.php) */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '10.3.0.1';
require $argv[1];
$cvm_go = get_option( 'cvm_golive' );
CVM\GoLive::set( true );
register_shutdown_function( static fn() => update_option( 'cvm_golive', $GLOBALS['cvm_go'] ) );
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
Settings::update( array( 'modules' => array( 'checkin' => true, 'compliance' => true ), 'checkin' => array( 'require_id' => true, 'doc_mode' => 'off' ), 'police' => array( 'user' => 'PI000001', 'mode' => 'manual' ), 'motourist' => array( 'url' => '', 'channel' => '', 'structure' => '', 'tourism' => '' ), 'property' => array( 'max_guests' => 4, 'checkin_time' => '00:00' ) ) );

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

$main = array( 'last' => "D'Àvila", 'first' => 'José María', 'sex' => 'M', 'birth' => '1980-02-03', 'citizenship' => 'IT', 'birth_country' => 'IT', 'birth_town' => 'Pisa', 'birth_prov' => 'PI', 'doc' => 'id', 'num' => 'CA12345ZZ', 'doc_country' => 'IT', 'doc_town' => 'Volterra', 'doc_prov' => 'PI', 'residence_country' => 'IT', 'residence_town' => 'Pisa', 'residence_prov' => 'PI' );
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
check( str_contains( rest( 'police', array( 'do' => 'send', 'booking' => $b['id'] ) )->get_data()['message'], 'accetta' ) && ! in_array( 'Send', $GLOBALS['log'], true ), 'senza riconoscimento non si invia' );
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
// Arrivo di ieri senza check-in qui: l'avviso parte, tranne se il check-in è stato fatto con un altro servizio.
$r6 = Bookings::upsert( array( 'uid' => 't:6', 'source' => 'beds24', 'external_id' => '606', 'channel' => 'booking', 'status' => 'confirmed', 'first_name' => 'Ada', 'adults' => 2, 'arrival' => Util::add_days( Util::today(), -1 ), 'departure' => Util::add_days( Util::today(), 2 ) ) );
delete_transient( 'cvm_police_warn_' . (int) $r6['id'] );
CVM\Checkin\Module::set_elsewhere( (int) $r6['id'], true );
$w6 = static fn() => count( array_filter( $GLOBALS['mails'], static fn( $x ) => str_contains( (string) $x['subject'], 'Schedina da inviare' ) ) );
$n6 = $w6();
Service::tick();
check( $n6 === $w6(), 'check-in fatto con un altro servizio: nessun falso allarme sulla schedina' );
CVM\Checkin\Module::set_elsewhere( (int) $r6['id'], false );
Service::tick();
check( $n6 + 1 === $w6(), 'senza quel segno l\'avviso della schedina parte' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Bookings::table() . ' WHERE id = %d', (int) $r6['id'] ) );
Checkin::test_booking( true );
$tb = Checkin::test_booking();
check( $tb && str_contains( Service::blocker( $tb, Checkin::state( $tb ) ), 'prova' ), 'la prenotazione di prova non va alla Polizia' );
Checkin::test_remove();
check( null === Checkin::test_booking(), 'prova tolta' );

/* In preparazione */
CVM\GoLive::set( false );
$bg = $mk( 't:8', 0, array( $main ) );
$n  = count( $GLOBALS['log'] );
$ml = count( $GLOBALS['mails'] );
Settings::update( array( 'police' => array( 'mode' => 'auto' ), 'messages' => array( 'auto_enabled' => true ) ) );
Service::tick();
CVM\Messages\Service::automate();
$r = rest( 'police', array( 'do' => 'send', 'booking' => $bg['id'] ) );
$bx = array( 'email' => 'x@example.com', 'uid' => 'x' ) + $bg;
check( 422 === $r->get_status() && $n === count( $GLOBALS['log'] ) && $ml === count( $GLOBALS['mails'] ) && ! CVM\Messages\Service::send_template( 'info', $bx, 'it' )['ok'], 'in preparazione: nulla parte verso ospiti e Polizia' );
check( 409 === rest( 'golive', array( 'do' => 'on' ) )->get_status() && ! CVM\GoLive::live(), 'non si mette in servizio con passi aperti' );
rest( 'golive', array( 'do' => 'tick', 'id' => 'licence', 'on' => true ) );
check( ! in_array( 'Abbonamento Beds24 attivo', CVM\GoLive::open_steps(), true ) && in_array( 'Stripe in modalità reale', CVM\GoLive::open_steps(), true ), 'passi confermati a mano e controllati da soli' );
ob_start();
CVM\Admin\GoLivePage::render();
check( str_contains( (string) ob_get_clean(), 'In preparazione' ), 'pagina Messa in servizio' );
Settings::update( array( 'police' => array( 'mode' => 'manual' ), 'messages' => array( 'auto_enabled' => false ) ) );
CVM\GoLive::set( true );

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

/* Comune: Motourist */
$mt = CVM\Motourist\Service::class;
check( str_contains( $mt::blocker( $b, Checkin::state( $b ) ), 'collegare' ), 'Comune: senza credenziali non parte nulla' );
Settings::update( array( 'motourist' => array( 'url' => 'https://sandbox.test/ws', 'channel' => 'canale', 'structure' => 'PIS&1' ), 'checkin' => array( 'tax_rate' => 2.0, 'tax_max_nights' => 5, 'tax_child_age' => 12 ) ) );
rest( 'police', array( 'do' => 'motourist-keys', 'channel' => 'pc', 'structure' => 'ps<' ) );
$GLOBALS['portal'] = array( 'log' => array(), 'have' => array(), 'err' => '', 'down' => false );
$xsd = '/tmp/ricestat/repo/webci.xsd';
add_filter( 'cvm_motourist_transport', static fn() => static function ( string $url, string $body ) use ( $xsd ): array {
	$x = new DOMDocument();
	$x->loadXML( $body );
	if ( is_file( $xsd ) && 'MTO_PmsRQ' !== $x->documentElement->nodeName && ! @$x->schemaValidate( $xsd ) ) {
		$GLOBALS['portal']['invalid'][] = libxml_get_last_error() ? libxml_get_last_error()->message : $body;
	}
	if ( 'MTO_PmsRQ' === $x->documentElement->nodeName ) {
		return array( 200, '<MTO_PmsRS Version="1.0" PrimaryLangID="it">' . ( $GLOBALS['portal']['pms'] ?? '<Errors><Error Type="No results" Code="902" ShortText="No results"/></Errors>' ) . '</MTO_PmsRS>' );
	}
	$act = $x->documentElement->lastChild->nodeName;
	$GLOBALS['portal']['log'][]  = $act;
	$GLOBALS['portal']['body']   = 'RequestSegments' === $act ? $GLOBALS['portal']['body'] ?? '' : $body;
	$w = static fn( $in ) => array( 200, '<?xml version="1.0" encoding="UTF-8"?><MTO_SchedineRS xmlns:xs="http://www.w3.org/2001/XMLSchema" xsi:schemaLocation="http://ws.webci.it/webci.xsd" Version="1.0" PrimaryLangID="it">' . $in . '</MTO_SchedineRS>' );
	if ( $GLOBALS['portal']['down'] && 'RequestSegments' !== $act ) {
		throw new RuntimeException( 'rete caduta' );
	}
	if ( str_contains( $body, '<ImpostaSoggiorno ' ) ) {
		return $w( '<Regolamento Comune="409050039"><Regola><CodiceImpostaSoggiorno>MN</CodiceImpostaSoggiorno><Valore>12</Valore><Label>Minorenne</Label></Regola></Regolamento>' );
	}
	if ( 'RichiestaPresenze' === $act ) {
		return $w( '<RispostaPresenze><Totale Arrivi="7" Partenze="7" Presenze="20"/></RispostaPresenze>' );
	}
	if ( str_contains( $body, '<Eventi ' ) ) {
		return $w( '<Eventi><Evento Tipo="MovimentoNullo" Anno="2026" Mese="02" DataDichiarazione="2026-08-01"/></Eventi>' );
	}
	if ( str_contains( $act, 'Evento' ) ) {
		$m  = $x->getElementsByTagName( 'Evento' )->item( 0 )->getAttribute( 'Mese' );
		$on = isset( $GLOBALS['portal']['ev'][ $m ] );
		[ $st, $co ] = 'InserimentoEvento' === $act ? ( $on ? array( 'duplicato', '401v' ) : array( 'ok', '' ) ) : ( $on ? array( 'ok', '' ) : array( 'non_trovato', '401w' ) );
		$GLOBALS['portal']['ev'][ $m ] = 'non_trovato' === $st ? null : 1;
		return $w( "<Risposta{$act}><Evento Mese=\"{$m}\" Stato=\"{$st}\"/></Risposta{$act}>" . ( $co ? "<Errors><Error Type=\"x\" Code=\"{$co}\"/></Errors>" : '' ) );
	}
	if ( 'RequestSegments' === $act ) {
		return $w( $GLOBALS['portal']['have'] ? implode( '', array_map( static fn( $i ) => "<Ospite Id=\"{$i}\"/>", $GLOBALS['portal']['have'] ) ) : '<Errors><Error Type="No results" Code="902" ShortText="No results"/></Errors>' );
	}
	if ( $GLOBALS['portal']['err'] ) {
		return $w( '<Errors><Error Code="410" ShortText="' . $GLOBALS['portal']['err'] . '"/></Errors>' );
	}
	foreach ( $x->getElementsByTagName( 'Eliminazione' === $act ? 'Alloggiato' : 'Ospite' ) as $o ) {
		$i = $o->getAttribute( 'Id' );
		$GLOBALS['portal']['have'] = 'Eliminazione' === $act ? array_values( array_diff( $GLOBALS['portal']['have'], array( $i ) ) ) : array_values( array_unique( array_merge( $GLOBALS['portal']['have'], array( $i ) ) ) );
	}
	return $w( '<Inseriti/>' );
} );
check( str_contains( rest( 'police', array( 'do' => 'motourist-connect' ) )->get_data()['message'] ?? '', '1 esenzioni' ), 'Comune: collegato, esenzioni lette' );
$kid = array( 'last' => 'Rossi', 'first' => 'Ugo', 'sex' => 'M', 'birth' => ( new DateTimeImmutable() )->modify( '-8 years' )->format( 'Y-m-d' ), 'citizenship' => 'IT', 'birth_country' => 'IT', 'birth_town' => 'Volterra', 'birth_prov' => 'PI' );
$bm  = $mk( 't:9', 0, array( $main, array( 'residence_country' => 'DE' ) + $two, $kid ) );
$r   = rest( 'police', array( 'do' => 'send', 'booking' => $bm['id'] ) );
$m   = $r->get_data()['message'];
check( 200 === $r->get_status() && str_contains( $m, 'Polizia: 3' ) && str_contains( $m, 'Comune: 3 persone' ), 'un clic: Polizia e Comune insieme', $m );
$x = $GLOBALS['portal']['body'];
check( 1 === substr_count( $x, '<Gruppo ' ) && 2 === substr_count( $x, '<Provenienza><Italia CodiceComune="409050026"' ) && 1 === substr_count( $x, '<Provenienza><Estero Stato="100000216"/>' ) && 1 === substr_count( $x, '>MN<' ) && 2 === substr_count( $x, '<ValoreImpostaUnitaria>2.00</ValoreImpostaUnitaria><NottiImponibili>5<' ) && str_contains( $x, 'Portale' ) && ! str_contains( $x, 'ROSSI' ) && ! str_contains( $x, 'CA12345' ), 'residenza, tassa ed esenzioni giuste; niente nomi né documenti al Comune', $x );
check( empty( $GLOBALS['portal']['invalid'] ), 'messaggi conformi allo schema ufficiale', $GLOBALS['portal']['invalid'] ?? null );
Settings::update( array( 'motourist' => array( 'tourism' => 'Altro' ) ) );
check( 'sent' === $mt::status( $bm, Store::get( (int) $bm['id'] ) ), 'cambiare i campi statistici non riapre il passato' );
$wpdb->update( Bookings::table(), array( 'departure' => Util::add_days( $bm['departure'], -9 ) ), array( 'id' => (int) $bm['id'] ) );
$bm = Bookings::find( (int) $bm['id'] );
check( 'stale' === $mt::status( $bm, Store::get( (int) $bm['id'] ) ), 'soggiorno cambiato: da aggiornare' );
$GLOBALS['portal']['err'] = 'Dato errato';
$mt::send( $bm );
check( 'stale' === $mt::status( $bm, Store::get( (int) $bm['id'] ) ), 'aggiornamento rifiutato: resta da aggiornare' );
$GLOBALS['portal']['err'] = '';
rest( 'police', array( 'do' => 'send', 'booking' => $bm['id'] ) );
check( 'sent' === $mt::status( $bm, Store::get( (int) $bm['id'] ) ) && str_contains( $GLOBALS['portal']['body'], '<Aggiornamento' ) && 3 === substr_count( $GLOBALS['portal']['body'], 'IdGruppo=' ) && empty( $GLOBALS['portal']['invalid'] ), 'aggiornato, non inserito due volte', $GLOBALS['portal']['invalid'] ?? null );
$nb = Bookings::upsert( array( 'uid' => 'beds24:77', 'source' => 'beds24', 'external_id' => '77', 'channel' => 'booking', 'status' => 'confirmed', 'arrival' => $bm['arrival'], 'departure' => $bm['departure'] ) )['after'];
$wpdb->update( Bookings::table(), array( 'source' => 'smoobu', 'guide_token' => str_repeat( 'k', 32 ) ), array( 'id' => (int) $bm['id'] ) );
Checkin::adopt( $nb );
$nb = Bookings::find( (int) $nb['id'] );
check( 'submitted' === Store::get( (int) $nb['id'] )['status'] && str_repeat( 'k', 32 ) === $nb['guide_token'] && 'sent' === $mt::status( $nb, Store::get( (int) $nb['id'] ) ), 'da Smoobu a Beds24: check-in, link e invii seguono la prenotazione' );
rest( 'police', array( 'do' => 'stat-remove', 'booking' => $nb['id'] ) );
check( ! preg_grep( '/^CVM' . $bm['id'] . '-/', $GLOBALS['portal']['have'] ), 'tolta dal portale con lo stesso codice del primo invio' );
$GLOBALS['portal']['down'] = true;
$mt::send( $nb );
check( 'uncertain' === $mt::status( $nb, Store::get( (int) $nb['id'] ) ) && str_contains( $mt::blocker( $nb, Checkin::state( $nb ) ), 'incerto' ), 'rete caduta: esito incerto, non si ripete da solo' );
$GLOBALS['portal']['down'] = false;

/* Prove di Motourist */
$prova = static fn( string $k ) => rest( 'motourist-prove', array( 'step' => $k ) );
check( 422 === $prova( 'I01' )->get_status(), 'prove: mai sulla struttura vera' );
Settings::update( array( 'motourist' => array( 'structure' => 'SBX0001' ) ) );
check( str_contains( $mt::blocker( $nb, Checkin::state( $nb ) ), 'ambiente di prova' ), 'ospiti veri mai nell\'ambiente di prova' );
$GLOBALS['portal']['have'] = array( 'VECCHIA-1' );
$out = array();
foreach ( array_keys( CVM\Motourist\Certification::STEPS ) as $k ) {
	$r = $prova( $k );
	$out[ $k ] = array( $r->get_status(), $r->get_data()['message'] ?? '', $GLOBALS['portal']['body'], count( $GLOBALS['portal']['have'] ) );
}
check( array( 200 ) === array_values( array_unique( array_column( $out, 0 ) ) ), 'dieci prove inviate', array_column( $out, 1 ) );
check( empty( $GLOBALS['portal']['invalid'] ), 'prove conformi allo schema ufficiale', $GLOBALS['portal']['invalid'] ?? null );
check( 1 === substr_count( $out['I03'][2], '<OspiteSingolo>' ) && 4 === substr_count( $out['I03'][2], 'TipoAlloggiato="19"' ) && 6 === substr_count( $out['I04'][2], '<OspiteSingolo>' ) && 2 === substr_count( $out['G01'][2], 'IdCamera="3"' ) && 1 === substr_count( $out['G01'][2], '<Gruppo ' ), 'composizione dei messaggi di prova' );
check( 7 === count( $GLOBALS['portal']['have'] ) && ! in_array( 'VECCHIA-1', $GLOBALS['portal']['have'], true ), 'prova finale: archivio pulito e ricostruito' );
$GLOBALS['portal']['ev'] = array();
$out = array();
foreach ( array_keys( CVM\Motourist\Certification::EXTRA ) as $k ) {
	$r         = $prova( $k );
	$out[ $k ] = array( $r->get_status(), $r->get_data()['message'] ?? '', $GLOBALS['portal']['body'] );
}
check( array( 200 ) === array_values( array_unique( array_column( $out, 0 ) ) ) && empty( $GLOBALS['portal']['invalid'] ), 'prove di tassa, presenze e mesi', array( array_column( $out, 1 ), $GLOBALS['portal']['invalid'] ?? null ) );
check( str_contains( $out['M01'][2], '<ValoreImpostaUnitaria>2.50</ValoreImpostaUnitaria><NottiImponibili>3<' ) && str_contains( $out['M01'][2], '<ImpostaDiSoggiorno><CodiceImpostaSoggiorno>MN</CodiceImpostaSoggiorno></ImpostaDiSoggiorno>' ) && 2 === substr_count( $out['M07'][2], '>TFG<' ), 'blocco della tassa scritto bene' );
Settings::update( array( 'motourist' => array( 'structure' => 'PIS&1' ) ) );
delete_option( 'cvm_motourist_cert' );

/* Cancellazione a mano dei dati */
$be = $mk( 't:12', -5, array( $main ) );
$wpdb->update( Bookings::table(), array( 'departure' => Util::add_days( Util::today(), -2 ) ), array( 'id' => (int) $be['id'] ) );
$ne = rest( 'checkin', array( 'do' => 'erase', 'booking' => $be['id'] ) )->get_status();
Store::put( (int) $be['id'], array( 'police_status' => 'sent', 'stat_status' => 'manual' ) );
$ye = rest( 'checkin', array( 'do' => 'erase', 'booking' => $be['id'] ) )->get_status();
$re = Store::get( (int) $be['id'] );
check( 409 === $ne && 200 === $ye && array() === Store::guests( $re ) && 'sent' === $re['police_status'] && '' !== (string) $re['summary'], 'dati delle persone cancellati solo dopo gli invii', array( $ne, $ye ) );

/* Struttura vera e mesi senza ospiti */
check( str_contains( (string) ( rest( 'police', array( 'do' => 'motourist-link' ) )->get_data()['message'] ?? '' ), 'nessuna struttura' ), 'gestionale non ancora scelto: lo dice' );
$GLOBALS['portal']['pms'] = '<POS><Source><RequestorID Type="10" ID="STR77" MessagePassword="segreta77" CodiceEsercizio="EX77" Status="1"/></Source></POS>';
check( 200 === rest( 'police', array( 'do' => 'motourist-link' ) )->get_status() && 'STR77' === Settings::get( 'motourist.structure' ) && 'segreta77' === CVM\Secrets::get( 'motourist_structure' ) && str_contains( CVM\Motourist\Client::wrap( 'X', '', '' ), 'CodiceEsercizio="EX77"' ), 'codici della struttura presi da Unicom' );
$ms = static fn( array $a ) => rest( 'police', array( 'do' => 'motourist-setup' ) + $a );
$was = array( Settings::get( 'motourist.url' ), Settings::get( 'motourist.channel' ), CVM\Secrets::get( 'motourist_channel' ) );
check( str_contains( (string) $ms( array( 'url' => 'https://ws2.unicom.uno/x.php', 'user' => 'casa', 'pass' => 'p' ) )->get_data()['message'], 'di prova' ) && str_contains( (string) $ms( array( 'url' => 'https://vero.test/x.php', 'user' => 'casa_stg', 'pass' => 'p' ) )->get_data()['message'], '_stg' ), 'collega: i codici di prova si riconoscono' );
$pms = $GLOBALS['portal']['pms'];
unset( $GLOBALS['portal']['pms'] );
check( 200 !== $ms( array( 'url' => 'https://vero.test/x.php', 'user' => 'casa', 'pass' => 'nuova' ) )->get_status() && array( Settings::get( 'motourist.url' ), Settings::get( 'motourist.channel' ), CVM\Secrets::get( 'motourist_channel' ) ) === $was, 'collega: se non riesce resta tutto come prima' );
$GLOBALS['portal']['pms'] = $pms;
$r = $ms( array( 'url' => ' https://vero.test/x.php ', 'user' => ' casa ', 'pass' => ' nuova ' ) );
check( 200 === $r->get_status() && 'casa' === Settings::get( 'motourist.channel' ) && 'nuova' === CVM\Secrets::get( 'motourist_channel' ) && 'STR77' === Settings::get( 'motourist.structure' ), 'collega: tre valori e un pulsante', $r->get_data() );
$r = $ms( array( 'url' => 'https://vero.test/x.php', 'user' => 'casa', 'pass' => '', 'id' => 'str88', 'key' => 'chiave88' ) );
check( 200 === $r->get_status() && 'STR88' === Settings::get( 'motourist.structure' ) && 'chiave88' === CVM\Secrets::get( 'motourist_structure' ) && 'nuova' === CVM\Secrets::get( 'motourist_channel' ), 'collega: ID e password della struttura scritti a mano', $r->get_data() );
Settings::update( array( 'motourist' => array( 'structure' => 'STR77', 'exercise' => 'EX77' ) ) );
$GLOBALS['portal']['ev'] = array();
check( 200 === rest( 'police', array( 'do' => 'month-empty', 'month' => '2021-02' ) )->get_status() && 200 === rest( 'police', array( 'do' => 'month-undo', 'month' => '2021-02' ) )->get_status() && 200 !== rest( 'police', array( 'do' => 'month-empty', 'month' => substr( Util::today(), 0, 7 ) ) )->get_status(), 'mese senza ospiti: dichiarato, tolto, mai quello in corso' );

/* Pagina unica */
$page = static function ( array $g ): string {
	$_GET = array( 'page' => 'cvm-checkin' ) + $g;
	ob_start();
	CVM\Admin\CheckinPage::render();
	return (string) ob_get_clean();
};
Bookings::upsert( array( 'uid' => 'smoobu:55', 'source' => 'smoobu', 'channel' => 'airbnb', 'channel_ref' => 'HMABC123', 'status' => 'confirmed', 'first_name' => 'Élodie', 'last_name' => 'Martin', 'phone' => '+33 6 12', 'arrival' => Util::add_days( Util::today(), 40 ), 'departure' => Util::add_days( Util::today(), 43 ) ) );
$h = $page( array() );
check( str_contains( $h, 'Non ha iniziato' ) && str_contains( $h, 'Élodie' ) && str_contains( $h, 'HMABC123' ) && str_contains( $h, 'Arriva tra 40 giorni' ) && ! str_contains( $h, 'CA12345' ), 'cruscotto con portale, numero di prenotazione e giorni' );
$hit = static fn( string $q ): bool => str_contains( $page( array( 'cerca' => $q ) ), 'Élodie' );
check( $hit( 'elodie' ) && $hit( 'MARTIN elodie' ) && $hit( 'hmabc' ) && $hit( 'airbnb martin' ) && $hit( '+33 6' ) && ! $hit( 'rossini' ) && ! $hit( "x' OR 1=1" ), 'ricerca per nome, cognome, numero, portale, telefono' );
check( str_contains( $page( array( 'cerca' => 'CA12345ZZ' ) ), 'Eva' ), 'archivio aperto: si cerca anche tra le persone registrate' );
$h = $page( array( 'stato' => 'todo' ) );
check( str_contains( $h, 'Élodie' ) && ! str_contains( $h, 'data-ci-booking="' . $b['id'] . '"' ), 'filtro: solo chi non ha iniziato' );
$h = $page( array( 'tab' => 'ricevute' ) ) . $page( array( 'tab' => 'collegamenti' ) ) . $page( array( 'booking' => (string) $b['id'] ) );
check( str_contains( $h, 'Scarica PDF' ) && str_contains( $h, 'Motourist' ) && str_contains( $h, 'Polizia e Comune' ) && ! str_contains( $h, 'segreta' ), 'schermate con archivio aperto' );
rest( 'vault', array( 'do' => 'lock' ) );
$h = $page( array( 'tab' => 'ricevute' ) ) . $page( array( 'booking' => (string) $b['id'] ) );
check( ! str_contains( $h, 'Scarica' ) && ! str_contains( $h, 'CA12345' ) && str_contains( $h, 'Archivio protetto' ), 'archivio chiuso: non si vede nulla' );
check( ! str_contains( $page( array( 'cerca' => 'CA12345ZZ' ) ), '<strong>Eva' ), 'archivio chiuso: la ricerca non guarda i documenti' );
check( is_array( CVM\Police\Module::health() ), 'avvisi del cruscotto' );
delete_site_transient( 'cvm_update_release' );
$gh = static fn( $x, $a, $u ) => str_contains( $u, 'api.github.com' ) ? array( 'response' => array( 'code' => 403 ), 'headers' => array(), 'body' => '', 'cookies' => array() ) : ( str_contains( $u, 'github.com' ) ? array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'https://github.com/a/b/releases/tag/v98.1.2' ), 'body' => '', 'cookies' => array() ) : $x );
add_filter( 'pre_http_request', $gh, 10, 3 );
$g1 = CVM\Updater::latest( true );
remove_filter( 'pre_http_request', $gh, 10 );
check( ! CVM\Updater::enabled() || ( '98.1.2' === ( $g1['version'] ?? '' ) && str_ends_with( $g1['package'], '/releases/download/v98.1.2/casa-volterra-manager.zip' ) ), 'aggiornamenti: se GitHub limita le richieste si usa la pagina pubblica', $g1 );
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
