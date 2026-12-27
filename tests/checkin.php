<?php
/** Test del check-in online con uno Stripe finto. Solo su un sito di prova. Uso: php tests/checkin.php /percorso/di/wp-load.php (dopo integration.php) */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '10.1.' . random_int( 1, 250 ) . '.' . random_int( 1, 250 );
require $argv[1];
$cvm_go = get_option( 'cvm_golive' );
CVM\GoLive::set( true );
register_shutdown_function( static fn() => update_option( 'cvm_golive', $GLOBALS['cvm_go'] ) );
use CVM\Checkin\{Module, Page, Service, Store, Tax};
use CVM\Guide\{Page as GuidePage, Service as Guide, Store as GuideStore};
use CVM\Messages\{Service as Msg, Templates};
use CVM\Repo\{Bookings, Messages};
use CVM\{Secrets, Settings, Util};
$GLOBALS['p'] = $GLOBALS['f'] = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( string $route, array $body = array(), array $h = array(), ?string $raw = null ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/' . $route );
	$r->set_header( 'content-type', 'application/json' );
	foreach ( $h as $k => $v ) {
		$r->set_header( $k, $v );
	}
	$r->set_body( $raw ?? wp_json_encode( $body ) );
	return rest_do_request( $r );
}
global $wpdb;
delete_option( 'cvm_vault' );
CVM\Secrets::set( 'vault_totp', '' );
$keep = array( get_option( 'cvm_settings' ), get_option( 'cvm_secrets' ), get_option( GuideStore::OPTION ) );
$adm  = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
$wpdb->query( 'DELETE FROM ' . Bookings::table() );
$wpdb->query( 'DELETE FROM ' . Messages::table() );
$wpdb->query( 'DELETE FROM ' . Store::table() );
$wpdb->query( 'DELETE FROM ' . CVM\Checkin\Documents::table() );
$GLOBALS['mails'] = array();
add_filter( 'pre_wp_mail', static function ( $n, $a ) { $GLOBALS['mails'][] = $a; return true; }, 10, 2 );
$def = array();
foreach ( Module::schema() as $k => $d ) {
	$def[ substr( $k, 8 ) ] = $d['default'];
}
$def['require_id'] = false;
$def['doc_mode'] = 'off'; // I primi controlli riguardano dati e tassa; il documento ha i suoi più sotto.
$set = static fn( array $x ) => Settings::update( array( 'checkin' => $x ) );
Settings::update( array( 'checkin' => $def, 'modules' => array( 'checkin' => true, 'guide' => true, 'messages' => true, 'direct' => true ), 'property' => array( 'max_guests' => 4, 'phone' => '+39 000 1', 'checkin_time' => '15:00' ), 'direct' => array( 'stripe_mode' => 'test' ), 'messages' => array( 'checkin_url' => '', 'guide_url' => '', 'auto_enabled' => true, 'documents_mode' => 'suggest', 'documents_days' => 0, 'documents_time' => '09:00' ) ) );
Secrets::set( 'stripe_test_secret', 'sk_test_x' );
Secrets::set( 'stripe_test_webhook', 'whsec_t' );
Secrets::set( 'lockbox_code', '9341' );
Secrets::set( 'wifi_password', 'segreta1' );
update_option( GuideStore::OPTION, array( 'settings' => array( 'show_weather' => false, 'wifi_name' => 'Rete' ), 'sections' => array( array( 'id' => 'a', 'icon' => '🔑', 'title' => 'Accesso', 'body' => 'Codice {lockbox_code}', 'when' => array( 'before', 'during', 'after' ), 'active' => true, 'tr' => array() ) ) ), false );

$GLOBALS['st'] = array();
$GLOBALS['calls'] = 0;
add_filter( 'cvm_stripe_transport', static fn() => static function ( $m, $url, $h, $body ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( str_ends_with( $path, '/checkout/sessions' ) ) {
		parse_str( (string) $body, $q );
		++$GLOBALS['calls'];
		$id = 'cs_test_' . $GLOBALS['calls'];
		$GLOBALS['st'][ $id ] = array( 'id' => $id, 'status' => 'open', 'payment_status' => 'unpaid', 'amount_total' => (int) $q['line_items'][0]['price_data']['unit_amount'], 'url' => 'https://checkout.stripe.test/' . $id, 'payment_intent' => 'pi_' . $GLOBALS['calls'], 'locale' => $q['locale'] );
		return array( 'status' => 200, 'body' => wp_json_encode( $GLOBALS['st'][ $id ] ) );
	}
	preg_match( '#/sessions/([^/]+)(/expire)?$#', $path, $x );
	if ( ! empty( $x[2] ) ) {
		$GLOBALS['st'][ $x[1] ]['status'] = 'expired';
	}
	return array( 'status' => 200, 'body' => wp_json_encode( $GLOBALS['st'][ $x[1] ] ) );
} );
$paid = static function ( string $id ): void {
	$GLOBALS['st'][ $id ]['status'] = 'complete';
	$GLOBALS['st'][ $id ]['payment_status'] = 'paid';
};
$mk = static function ( string $id, int $from, int $to, array $x = array() ): array {
	$r = Bookings::upsert( $x + array( 'uid' => "t:{$id}", 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'email' => 'a@example.com', 'first_name' => 'Eva', 'adults' => 2, 'arrival' => Util::add_days( Util::today(), $from ), 'departure' => Util::add_days( Util::today(), $to ) ) );
	return Bookings::find( $r['id'] );
};
$born = static fn( int $y, int $d = 0 ): string => ( new DateTimeImmutable( Util::today() ) )->modify( "-{$y} years" )->modify( "{$d} days" )->format( 'Y-m-d' );
$main = array( 'last' => ' Rossi ', 'first' => 'Maria', 'sex' => 'F', 'birth' => '1980-02-03', 'citizenship' => 'IT', 'birth_country' => 'IT', 'birth_town' => 'Pisa', 'birth_prov' => 'pi', 'doc' => 'id', 'num' => 'ca 12-345 zz', 'doc_country' => 'IT', 'doc_town' => 'Volterra', 'doc_prov' => 'PI', 'residence_country' => 'IT', 'residence_town' => 'Pisa', 'residence_prov' => 'PI' );
$two  = array( 'last' => 'Müller', 'first' => 'Jörg', 'sex' => 'M', 'birth' => '1979-01-01', 'citizenship' => 'DE', 'birth_country' => 'DE' );

/* Tassa */
$b = $mk( 'a', 0, 7 );
$k = static fn( string $d, string $e = '' ): array => array( 'birth' => $d, 'exempt' => $e );
$t = Tax::compute( $b, array( $k( '1980-01-01' ), $k( '1981-01-01' ), $k( $born( 12, 1 ) ), $k( $born( 12 ) ), $k( '1950-01-01', 'hospital' ) ) );
check( 30.0 === $t['amount'] && 5 === $t['nights'] && 3 === $t['paying'] && array( 'child' => 1, 'hospital' => 1 ) === $t['exempt'], 'tassa: 3 paganti × 5 notti × 2 €, 11 anni esente e 12 compiuti no', $t );
$set( array( 'tax_next_from' => Util::add_days( Util::today(), 5 ), 'tax_next_rate' => 3.5 ) );
check( 2.0 === Tax::rate( Util::add_days( Util::today(), 4 ) ) && 3.5 === Tax::rate( Util::add_days( Util::today(), 5 ) ), 'nuova tariffa dalla data scelta' );
$set( array( 'tax_next_rate' => 0 ) );
check( 2.0 === Tax::rate( Util::add_days( Util::today(), 9 ) ), 'data senza importo: resta la tariffa attuale' );
$set( array( 'tax_next_from' => '', 'tax_rate' => 1.5, 'tax_max_nights' => 3, 'tax_child_age' => 17 ) );
check( 9.0 === Tax::compute( $b, array( $k( '1980-01-01' ), $k( '1981-01-01' ), $k( $born( 16 ) ) ) )['amount'], 'tariffa, notti ed età presi dalle impostazioni' );
$set( array( 'tax_exempt' => array( 'student' ), 'tax_exempt_more' => "Forze dell'ordine | Police on duty\n\nVolontari" ) );
$x = Tax::exemptions();
check( 3 === count( $x ) && isset( $x['student'] ) && 'Police on duty' === array_values( $x )[1]['en'] && 'Volontari' === array_values( $x )[2]['en'], 'esenzioni modificabili', $x );
$set( array( 'tax_by_booking' => true ) );
check( 0.0 === Tax::compute( $b, array( $k( '1980-01-01' ) ) )['amount'], 'portale che incassa la tassa: niente da chiedere' );
$set( $def );

/* Invio */
$tok = Guide::token( $b );
check( str_contains( Service::url( $b ), $tok ) && str_contains( Templates::render( 'confirm', $b, 'it' )['body'], 'cvm_checkin=' . $tok ) && ! Templates::render( 'confirm', $b, 'it' )['missing'], 'il messaggio di ringraziamento contiene il link personale' );
$h = Page::html( $b, $tok, 'fr' );
check( str_contains( $h, 'id="cvm-checkin"' ) && str_contains( $h, 'loi italienne' ), 'pagina in francese con il modulo' );
check( str_contains( $h, 'id="cvm-start"' ) && 1 === substr_count( $h, 'aria-current="step"' ) && ! str_contains( $h, 'Fait<' ), 'mappa dei passaggi: niente ancora fatto' );
check( str_contains( $h, 'Total prévu' ) && str_contains( $h, 'carte de crédit' ), 'mappa: totale della tassa e cosa preparare' );
$r = rest( 'checkin/submit', array( 'token' => $tok, 'guests' => array( array( 'birth' => $born( 17 ), 'birth_country' => 'IT' ) + $main, array() ) ) );
$e = $r->get_data()['errors'];
check( 422 === $r->get_status() && 'adult' === $e['0.birth'] && 'required' === $e['1.last'] && 'required' === $e['confirm'] && ! isset( $e['1.num'] ), 'errori campo per campo, documento solo per il primo', $e );
check( 404 === rest( 'checkin/submit', array( 'token' => str_repeat( 'x', 32 ) ) )->get_status() && 404 === rest( 'checkin/submit', array( 'token' => array( 'a' ) ) )->get_status(), 'link inventato rifiutato' );
check( 422 === rest( 'checkin/submit', array( 'token' => $tok, 'confirm' => 1, 'email' => 'a@example.com', 'guests' => array_fill( 0, 9, $main ) ) )->get_status(), 'troppe persone rifiutate' );
$noon = ( new DateTimeImmutable( Util::today() . ' 12:00', wp_timezone() ) )->getTimestamp();
$r = rest( 'checkin/submit', array( 'token' => $tok, 'lang' => 'de', 'confirm' => true, 'email' => 'a@example.com', 'party' => 'family', 'guests' => array( $main, $two ) ) );
$g = Store::guests( Store::get( (int) $b['id'] ) );
check( 200 === $r->get_status() && 'Rossi' === $g[0]['last'] && 'PI' === $g[0]['birth_prov'] && 'CA12345ZZ' === $g[0]['num'] && '17' === $g[0]['role'] && '19' === $g[1]['role'], 'dati ripuliti, capofamiglia e familiare', $g );
$raw = wp_json_encode( Store::get( (int) $b['id'] ) );
check( ! str_contains( $raw, 'Rossi' ) && ! str_contains( $raw, 'CA12345' ), 'dati cifrati nel database' );
check( ! $GLOBALS['mails'], 'nessuna email finché l\'ospite non ha finito' );
check( 409 === rest( 'checkin/submit', array( 'token' => $tok, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) )->get_status(), 'non si sovrascrive un check-in già inviato' );
$h = Page::html( $b, $tok, 'it' );
check( str_contains( $h, '<em>Fatto</em>' ) && ! str_contains( $h, 'cvm-start' ), 'mappa dei passaggi: segna quello che è fatto' );
check( ! str_contains( $h, 'Rossi' ) && ! str_contains( $h, 'CA12345' ) && str_contains( $h, '€ 20,00' ), 'dopo l\'invio la pagina non mostra i dati, ma l\'importo' );
check( ! Guide::unlocked( Bookings::find( (int) $b['id'] ) ), 'tassa da pagare: guida ancora chiusa' );
$set( array( 'guide_needs_tax' => false ) );
check( Guide::unlocked( $b ) && '' !== Module::link( '', $b ), 'opzione: guida aperta anche senza tassa, il link per pagare resta' );
$set( $def );

/* Pagamento */
$u = rest( 'checkin/pay', array( 'token' => $tok, 'lang' => 'de' ) )->get_data()['url'];
check( str_contains( $u, 'cs_test_1' ) && 2000 === $GLOBALS['st']['cs_test_1']['amount_total'] && 'de' === $GLOBALS['st']['cs_test_1']['locale'], 'pagina Stripe da 20 € in tedesco' );
check( $u === rest( 'checkin/pay', array( 'token' => $tok ) )->get_data()['url'] && 1 === $GLOBALS['calls'], 'due clic, una sola pagina di pagamento' );
Service::on_stripe( 'cs_test_1', null );
check( 0.0 === Service::state( $b )['paid'], 'non pagato: resta da pagare' );
$paid( 'cs_test_1' );
$pl  = wp_json_encode( array( 'type' => 'checkout.session.completed', 'data' => array( 'object' => $GLOBALS['st']['cs_test_1'] ) ) );
$now = time();
$sig = array( 'Stripe-Signature' => "t={$now},v1=" . hash_hmac( 'sha256', "{$now}.{$pl}", 'whsec_t' ) );
rest( 'stripe/webhook', array(), $sig, $pl );
rest( 'stripe/webhook', array(), $sig, $pl );
Service::on_stripe( 'cs_test_1', $GLOBALS['st']['cs_test_1'] );
$s = Service::state( $b );
check( 20.0 === $s['paid'] && $s['complete'], 'webhook ripetuto: pagamento contato una volta', $s );
check( '' === rest( 'checkin/pay', array( 'token' => $tok ) )->get_data()['url'], 'già pagato: niente nuova pagina' );
$b = Bookings::find( (int) $b['id'] );
check( Guide::unlocked( $b ) && '' !== Templates::vars( $b, 'it' )['guide_link'] && '' === Templates::vars( $b, 'it' )['checkin_link'], 'guida aperta da sola' );
Msg::automate( $noon );
check( ! Messages::find_by_dedupe( "auto:documents:{$b['id']}" ), 'nessun promemoria a chi ha finito' );
$mail = array_values( array_filter( $GLOBALS['mails'], static fn( $m ) => 'a@example.com' === ( is_array( $m['to'] ) ? $m['to'][0] : $m['to'] ) ) );
check( 1 === count( $mail ) && str_contains( $mail[0]['message'], 'cvm_guide' ), 'senza accettazione: finito il check-in, le informazioni partono da sole, una volta', count( $mail ) );

/* Rimborso della tassa */
$GLOBALS['re_list'] = array();
$GLOBALS['rfail'] = false;
add_filter( 'cvm_stripe_transport', static fn( $old ) => static function ( $m, $url, $h, $body ) use ( $old ) {
	if ( ! str_contains( $url, '/refunds' ) ) {
		return $old( $m, $url, $h, $body );
	}
	if ( 'GET' === $m ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		return array( 'status' => 200, 'body' => wp_json_encode( array( 'data' => array_values( array_filter( $GLOBALS['re_list'], static fn( $r ) => $r['payment_intent'] === $q['payment_intent'] ) ) ) ) );
	}
	if ( $GLOBALS['rfail'] ) {
		return array( 'status' => 402, 'body' => wp_json_encode( array( 'error' => array( 'message' => 'Saldo insufficiente' ) ) ) );
	}
	parse_str( (string) $body, $q );
	$GLOBALS['re_list'][] = array( 'payment_intent' => $q['payment_intent'], 'amount' => (int) $q['amount'], 'status' => 'succeeded' );
	return array( 'status' => 200, 'body' => '{"id":"re_1"}' );
}, 20 );
$rf = static fn( array $bk, array $x ) => rest( 'admin/checkin', array( 'booking' => (int) $bk['id'], 'do' => 'refund' ) + $x );
check( 401 === $rf( $b, array( 'what' => 'all' ) )->get_status() && ! $GLOBALS['re_list'], 'rimborso riservato a chi gestisce' );
wp_set_current_user( $adm );
$pp = \CVM\Checkin\Refund::people( $b, Store::get( (int) $b['id'] ) );
check( $pp && ! str_contains( wp_json_encode( $pp ), 'Rossi' ), 'archivio chiuso: niente nomi nel rimborso', $pp );
check( 409 === $rf( $b, array( 'what' => 'amount', 'amount' => '20,01' ) )->get_status() && 409 === $rf( $b, array( 'what' => 'amount', 'amount' => '-3' ) )->get_status() && 409 === $rf( $b, array( 'what' => 'guests', 'guests' => array( 'x' ) ) )->get_status() && ! $GLOBALS['re_list'], 'importi sbagliati rifiutati' );
$GLOBALS['rfail'] = true;
check( 409 === $rf( $b, array( 'what' => 'amount', 'amount' => '4' ) )->get_status() && 20.0 === Service::state( $b )['paid'], 'Stripe rifiuta: nulla registrato' );
$GLOBALS['rfail'] = false;
$rf( $b, array( 'what' => 'amount', 'amount' => '4,50' ) );
$s = Service::state( $b );
check( 450 === $GLOBALS['re_list'][0]['amount'] && 'pi_1' === $GLOBALS['re_list'][0]['payment_intent'] && 15.5 === $s['paid'] && 0.0 === $s['left'] && $s['complete'], 'importo a mano: rimborsato e non richiesto di nuovo', $s );
$hook = static function ( int $c ): void {
	$pl  = wp_json_encode( array( 'type' => 'charge.refunded', 'data' => array( 'object' => array( 'payment_intent' => 'pi_1', 'amount_refunded' => $c ) ) ) );
	$now = time();
	rest( 'stripe/webhook', array(), array( 'Stripe-Signature' => "t={$now},v1=" . hash_hmac( 'sha256', "{$now}.{$pl}", 'whsec_t' ) ), $pl );
};
$hook( 450 );
check( 15.5 === Service::state( $b )['paid'], 'avviso di Stripe dello stesso rimborso: contato una volta' );
$k = $pp[0];
$rf( $b, array( 'what' => 'guests', 'guests' => array( $k['key'] ), 'expect' => $k['share'] ) );
check( round( 15.5 - $k['share'], 2 ) === Service::state( $b )['paid'] && \CVM\Checkin\Refund::people( $b, Store::get( (int) $b['id'] ) )[0]['done'], 'rimborso per persona', array( $k, Service::state( $b )['paid'] ) );
check( 409 === $rf( $b, array( 'what' => 'guests', 'guests' => array( $k['key'] ) ) )->get_status(), 'la stessa persona non si rimborsa due volte' );
$GLOBALS['re_list'][] = array( 'payment_intent' => 'pi_1', 'amount' => 100, 'status' => 'succeeded' );
$n = count( $GLOBALS['re_list'] );
$left = Service::state( $b )['paid'];
check( 409 === $rf( $b, array( 'what' => 'all' ) )->get_status() && $n === count( $GLOBALS['re_list'] ) && round( $left - 1, 2 ) === Service::state( $b )['paid'], 'già rimborsato su Stripe: si allinea e si ferma' );
$rf( $b, array( 'what' => 'all' ) );
$s = Service::state( $b );
check( 0.0 === $s['paid'] && 0.0 === $s['left'] && 2000 === array_sum( array_column( $GLOBALS['re_list'], 'amount' ) ) && 20.0 === (float) $s['row']['tax_refunded'], 'rimborso totale: esattamente quanto pagato', $s );
check( 409 === $rf( $b, array( 'what' => 'all' ) )->get_status(), 'finito: niente altro da rimborsare' );
ob_start();
\CVM\Checkin\Refund::card( $b, $s );
check( str_contains( (string) ob_get_clean(), 'rimborsati sulla carta' ), 'scheda con i rimborsi fatti' );
wp_set_current_user( 0 );

/* Azioni */
$do = static fn( array $bk, string $a ) => rest( 'admin/checkin', array( 'booking' => (int) $bk['id'], 'do' => $a ) );
check( 401 === $do( $b, 'identify' )->get_status(), 'azioni riservate a chi gestisce' );
wp_set_current_user( $adm );
$b2 = $mk( 'b', 3, 5 );
check( 409 === $do( $b2, 'cash' )->get_status(), 'niente incasso senza dati' );
$tk2 = Guide::token( $b2 );
$_SERVER['REMOTE_ADDR'] = '10.5.' . random_int( 1, 250 ) . '.' . random_int( 1, 250 );
rest( 'checkin/submit', array( 'token' => $tk2, 'confirm' => true, 'email' => 'a@example.com', 'party' => 'group', 'guests' => array( $main, $two ) ) );
$g = Store::guests( Store::get( (int) $b2['id'] ) );
check( '18' === $g[0]['role'] && '20' === $g[1]['role'], 'capogruppo e membro del gruppo' );
rest( 'checkin/pay', array( 'token' => $tk2 ) );
$do( $b2, 'cash' );
$s = Service::state( $b2 );
check( 8.0 === $s['paid'] && 'expired' === $GLOBALS['st']['cs_test_2']['status'], 'incasso a mano: la pagina Stripe aperta viene chiusa', $s );
$rf( $b2, array( 'what' => 'amount', 'amount' => '3' ) );
$s = Service::state( $b2 );
check( 5.0 === $s['paid'] && 0.0 === $s['left'] && 'manuale' === \CVM\Checkin\Refund::log( $s['row'] )['refunds'][0]['how'], 'incasso a mano: la restituzione si segna soltanto', $s );
Store::put( (int) $b2['id'], array( 'tax_paid' => 8, 'tax_waived' => 0 ) );
Bookings::upsert( array( 'uid' => 't:b', 'source' => 'manual', 'channel' => 'booking', 'status' => 'confirmed', 'first_name' => 'Eva', 'arrival' => $b2['arrival'], 'departure' => Util::add_days( $b2['departure'], 1 ) ) );
$b2 = Bookings::find( (int) $b2['id'] );
check( 4.0 === Service::state( $b2 )['left'], 'soggiorno allungato: manca la differenza' );
$do( $b2, 'reopen' );
check( ! Service::state( $b2 )['submitted'] && Store::guests( Store::get( (int) $b2['id'] ) ) && 8.0 === Service::state( $b2 )['paid'], 'riaperto: dati e incasso conservati' );

/* Cancellazione dati */
$b3 = $mk( 'c', 0, 2 );
Service::submit( $b3, Service::validate( $b3, array( 'confirm' => 1, 'email' => 'a@example.com', 'guests' => array( $main ) ) )[0], 'it' );
$wpdb->update( Bookings::table(), array( 'arrival' => Util::add_days( Util::today(), -40 ), 'departure' => Util::add_days( Util::today(), -38 ) ), array( 'id' => (int) $b3['id'] ) );
check( 0 === Service::purge() && Store::guests( Store::get( (int) $b3['id'] ) ), 'di base i dati non si cancellano mai' );
$set( array( 'retention_days' => 30 ) );
check( 1 === Service::purge() && ! Store::guests( Store::get( (int) $b3['id'] ) ) && Store::guests( Store::get( (int) $b['id'] ) ), 'dati vecchi cancellati, recenti no' );
$s = Service::state( Bookings::find( (int) $b3['id'] ) );
check( 4.0 === $s['due'], 'riepilogo della tassa conservato' );
/* Documento e porta */
$set( array( 'doc_mode' => 'photo' ) );
$_SERVER['REMOTE_ADDR'] = '10.4.' . random_int( 1, 250 ) . '.' . random_int( 1, 250 );
$b4 = $mk( 'd', 0, 2, array( 'channel' => 'airbnb' ) );
$tk = Guide::token( $b4 );
$set( array( 'tax_by_airbnb' => true, 'require_id' => true ) );
$GLOBALS['mails'] = array();
$jpg = static function ( int $w, int $h, bool $colour, int $seed = 1 ): string {
	$i = imagecreatetruecolor( $w, $h );
	mt_srand( $seed );
	for ( $n = 0; $n < 400; $n++ ) {
		$c = mt_rand( 40, 220 );
		imagefilledrectangle( $i, $x = mt_rand( 0, $w ), $y = mt_rand( 0, $h ), $x + 90, $y + 60, $colour ? imagecolorallocate( $i, $c, 255 - $c, mt_rand( 0, 255 ) ) : imagecolorallocate( $i, $c, $c, $c ) );
	}
	ob_start();
	imagejpeg( $i, null, 85 );
	return 'data:image/jpeg;base64,' . base64_encode( ob_get_clean() );
};
$send = static fn( $f, $r = null ) => rest( 'checkin/document', array( 'token' => $tk, 'front' => $f, 'back' => $r ) );
check( 409 === $send( $jpg( 1600, 1000, true ), $jpg( 1600, 1000, true, 2 ) )->get_status(), 'foto solo dopo i dati' );
rest( 'checkin/submit', array( 'token' => $tk, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) );
check( ! Guide::unlocked( $b4 ) && str_contains( Page::html( $b4, $tk, 'it' ), 'data-side="back"' ), 'manca la foto: guida chiusa, fronte e retro richiesti' );
$r = $send( $jpg( 1600, 1000, true ), $jpg( 400, 300, true ) );
check( 422 === $r->get_status() && 'small' === $r->get_data()['code'] && 'back' === $r->get_data()['side'], 'foto troppo piccola rifiutata' );
check( 'photo' === $send( 'data:image/jpeg;base64,' . base64_encode( '<?php echo 1;' ), 'x' )->get_data()['code'], 'file che non è una foto rifiutato' );
check( 'same' === $send( $jpg( 1600, 1000, true ), $jpg( 1600, 1000, true ) )->get_data()['code'], 'stessa foto due volte rifiutata' );
check( 200 === $send( $jpg( 3200, 2000, false ), $jpg( 1600, 1000, false, 2 ) )->get_status(), 'foto ricevute' );
$before = $GLOBALS['mails'];
$doc = CVM\Checkin\Documents::class;
$im  = getimagesizefromstring( $doc::image( (int) $b4['id'], 'front' ) );
check( 2000 === $im[0] && ! str_contains( (string) $wpdb->get_var( 'SELECT img FROM ' . $doc::table() ), 'JFIF' ) && array( 'grey' ) === $doc::info( Store::get( (int) $b4['id'] ) )['flags'], 'foto ridotte, cifrate, sospetta fotocopia segnalata' );
$GLOBALS['mails'] = $before;
check( 1 === count( $before ) && str_contains( $before[0]['subject'], 'Documenti da accettare' ), 'finito: un solo avviso per chi gestisce', array_column( $before, 'subject' ) );
check( ! Guide::unlocked( $b4 ) && str_contains( Page::html( $b4, $tk, 'it' ), 'Non devi fare altro' ) && ! str_contains( GuidePage::html( $b4, $tk, 'it' ), '9341' ), 'in attesa: guida chiusa, l\'ospite sa che non deve fare altro' );
check( 401 !== $do( $b4, 'identify' )->get_status() && Guide::unlocked( $b4 ), 'accettato: guida aperta' );
$m2 = end( $GLOBALS['mails'] );
check( 2 === count( $GLOBALS['mails'] ) && str_contains( wp_json_encode( $m2['to'] ), 'a@example.com' ) && str_contains( $m2['message'], 'cvm_guide' ) && ! str_contains( $m2['message'], '{' ) && str_contains( $m2['message'], '9341' ), 'accettato: parte il messaggio con tutte le informazioni', $m2['message'] ?? '' );
Service::advance( $b4 );
check( 2 === count( $GLOBALS['mails'] ), 'le informazioni non partono due volte' );
check( Guide::code_visible( $b4 ) && str_contains( GuidePage::html( $b4, $tk, 'it' ), '9341' ), 'codice nella guida a ridosso dell\'arrivo, senza altri clic' );
$do( $b4, 'info' );
check( 3 === count( $GLOBALS['mails'] ), 'si possono rimandare con un clic' );
$do( $b4, 'doc-redo' );
check( ! $doc::stored( (int) $b4['id'] ) && ! Guide::unlocked( $b4 ) && str_contains( Page::html( $b4, $tk, 'it' ), 'rifalle' ), 'foto rifiutate: da rifare' );
$send( $jpg( 1600, 1000, true ), $jpg( 1600, 1000, true, 2 ) );
$do( $b4, 'identify' );
check( 0 === $doc::cleanup(), 'soggiorno in corso: foto conservate' );
Store::put( (int) $b4['id'], array( 'police_status' => 'sent', 'police_at' => Util::now_mysql() ) );
$wpdb->replace( CVM\Police\Receipts::table(), array( 'day' => Util::today(), 'pdf' => 'x', 'fetched_at' => Util::now_mysql() ) );
check( 1 === $doc::cleanup() && ! $doc::stored( (int) $b4['id'] ) && Store::guests( Store::get( (int) $b4['id'] ) ) && Guide::unlocked( $b4 ), 'ricevuta arrivata: via le foto, restano i dati' );
$wpdb->query( 'DELETE FROM ' . CVM\Police\Receipts::table() );

/* Stripe Identity */
$set( array( 'doc_mode' => 'stripe', 'require_id' => false ) );
$GLOBALS['vs'] = array( 'id' => 'vs_1', 'status' => 'requires_input', 'url' => 'https://verify.stripe.test/1' );
$GLOBALS['vsn'] = 0;
add_filter( 'cvm_stripe_transport', static fn( $old ) => static function ( $m, $url, $h, $body ) use ( $old ) {
	if ( str_contains( $url, '/identity/' ) ) {
		$GLOBALS['vsn'] += str_ends_with( $url, '/verification_sessions' ) ? 1 : 0;
		$GLOBALS['vsb']  = $body;
		return ! empty( $GLOBALS['vs']['off'] ) ? array( 'status' => 400, 'body' => '{"error":{"message":"not activated"}}' ) : array( 'status' => 200, 'body' => wp_json_encode( $GLOBALS['vs'] ) );
	}
	return $old( $m, $url, $h, $body );
}, 20 );
$b5 = $mk( 'f', 1, 4, array( 'channel' => 'airbnb' ) );
$t5 = Guide::token( $b5 );
rest( 'checkin/submit', array( 'token' => $t5, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) );
$u = rest( 'checkin/identity', array( 'token' => $t5 ) )->get_data()['url'];
rest( 'checkin/identity', array( 'token' => $t5 ) );
check( 'https://verify.stripe.test/1' === $u && 1 === $GLOBALS['vsn'], 'Stripe: una sola verifica anche con due clic' );
$GLOBALS['vs']['last_error'] = array( 'code' => 'document_unverified_other' );
$doc::refresh( Store::get( (int) $b5['id'] ) );
check( ! Guide::unlocked( $b5 ) && str_contains( Page::html( $b5, $t5, 'it' ), 'non è riuscita' ), 'documento non autentico: non passa' );
$GLOBALS['vs'] = array( 'id' => 'vs_1', 'status' => 'verified', 'verified_outputs' => array( 'first_name' => 'MARIA', 'last_name' => 'VERDI' ) );
$doc::refresh( Store::get( (int) $b5['id'] ) );
check( Guide::unlocked( $b5 ) && array( 'name' ) === $doc::info( Store::get( (int) $b5['id'] ) )['flags'], 'documento autentico: passa, e il nome diverso è segnalato' );
/* Già registrato altrove: lo copia chi gestisce, all'ospite non arriva niente. */
$bm = $mk( 'migrato', 2, 4 );
$tm = Guide::token( $bm );
$in = array( 'token' => $tm, 'confirm' => true, 'email' => '', 'party' => 'family', 'guests' => array( $main, $two ) );
check( 422 === rest( 'checkin/submit', $in )->get_status(), 'senza email l\'ospite non passa' );
Module::set_elsewhere( (int) $bm['id'], true );
$nm = count( $GLOBALS['mails'] );
$s1 = rest( 'checkin/submit', $in )->get_status();
$was = get_current_user_id();
wp_set_current_user( $adm );
$r1 = rest( 'admin/checkin', array( 'booking' => (int) $bm['id'], 'do' => 'migrated' ) );
wp_set_current_user( $was );
$sm = Service::state( Bookings::find( (int) $bm['id'] ) );
check( 200 === $s1 && 200 === $r1->get_status() && $sm['ready'] && $sm['complete'] && $sm['paid'] > 0 && $nm === count( $GLOBALS['mails'] ) && '' === Service::advance( $bm ) && ! array_filter( Messages::for_booking( (int) $bm['id'] ) ), 'migrato: completo, pagato e nessun messaggio', array( $s1, $r1->get_data(), $sm ) );
Module::set_elsewhere( (int) $bm['id'], false );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%cvm_rl_checkin_%'" );
wp_cache_flush();
$b6 = $mk( 'g', 2, 6, array( 'channel' => 'airbnb' ) );
$t6 = Guide::token( $b6 );
rest( 'checkin/submit', array( 'token' => $t6, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) );
$GLOBALS['vs'] = array( 'off' => 1 );
rest( 'checkin/identity', array( 'token' => $t6 ) );
check( str_contains( Page::html( $b6, $t6, 'it' ), 'cvm-docs' ), 'Stripe Identity spento: l\'ospite passa alle foto' );

/* Contratto */
use CVM\Checkin\Contract;
$_SERVER['REMOTE_ADDR'] = '10.8.' . random_int( 1, 250 ) . '.' . random_int( 1, 250 );
$set( array( 'doc_mode' => 'off', 'require_id' => false, 'tax_enabled' => false, 'contract_on' => true, 'contract_from' => Util::today() ) );
$c1 = $mk( 'ct1', 1, 4, array( 'channel' => 'direct', 'booked_at' => Util::now_mysql() ) );
delete_transient( 'cvm_ct_sends_' . (int) $c1['id'] ); // I numeri delle prenotazioni si ripetono tra un giro di test e l'altro.
check( ! Contract::active() && '' === Contract::need( $c1 )['mode'], 'contratto con parti da decidere: non parte' );
$fix = static fn( string $x ): string => str_replace( array( '[', ']' ), '', $x );
$set( array( 'contract_it' => $fix( CVM\Checkin\ContractText::IT ), 'contract_en' => $fix( CVM\Checkin\ContractText::EN ) ) );
check( Contract::active() && Contract::need( $c1 )['must'] && ! Contract::need( $mk( 'ct2', 5, 7, array( 'channel' => 'direct', 'booked_at' => '2020-01-01 10:00:00' ) ) )['must'], 'obbligatorio solo per chi prenota dopo' );
check( array( 5, 6, 9, 10, 11, 12 ) === array_keys( Contract::special( Contract::text( 'it' ) ) ) && array( 5, 6, 9, 10, 11, 12 ) === array_keys( Contract::special( Contract::text( 'en' ) ) ) && ! preg_match( '/\{\w+\}/', Contract::text( 'it', $c1, 'X' ) . Contract::text( 'en' ) ), 'clausole a parte e testo completo' );
$ct = Guide::token( $c1 );
$cc = static fn( array $x ) => rest( 'checkin/contract', $x + array( 'token' => $ct, 'lang' => 'de', 'accept' => true ) );
check( 409 === $cc( array( 'email' => 'x@example.com' ) )->get_status(), 'contratto: prima i dati' );
rest( 'checkin/submit', array( 'token' => $ct, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) );
$h = Page::html( $c1, $ct, 'de' );
check( ! Guide::unlocked( $c1 ) && str_contains( $h, 'Mietvertrag' ) && str_contains( $h, 'Maria Rossi' ) && str_contains( $h, 'Locatore' ), 'senza firma la guida resta chiusa; tedesco: inglese e originale' );
check( 'ct_accept' === $cc( array( 'accept' => false, 'email' => 'x@example.com' ) )->get_data()['code'] && 'ct_email' === $cc( array( 'email' => 'boh' ) )->get_data()['code'], 'contratto: casella ed email' );
$GLOBALS['mails'] = array();
$cc( array( 'email' => 'x@example.com' ) );
$ml = $GLOBALS['mails'][0]['message'] ?? '';
preg_match_all( '/: (\d{6})/', $ml, $m );
check( 2 === count( $m[1] ) && str_contains( $ml, '1341' ) && ! str_contains( (string) Store::get( (int) $c1['id'] )['contract'], $m[1][0] ), 'due codici per email, cifrati a riposo' );
check( 'ct_code' === $cc( array( 'a' => $m[1][1], 'b' => $m[1][0] ) )->get_data()['code'] && 'ct_code' === $cc( array( 'a' => $m[1][0], 'b' => '-' ) )->get_data()['code'], 'codici scambiati o uno solo: niente firma' );
$GLOBALS['mails'] = array();
$r  = $cc( array( 'a' => $m[1][0], 'b' => $m[1][1] ) );
$sg = Contract::signed( Store::get( (int) $c1['id'] ) );
check( 200 === $r->get_status() && $sg && 'Maria Rossi' === $sg['name'] && $sg['hash'] === hash( 'sha256', $sg['it'] . "\n" . $sg['text'] ) && Guide::unlocked( $c1 ), 'firma valida: si va avanti' );
check( (bool) array_filter( $GLOBALS['mails'], static fn( $x ) => str_contains( $x['message'], $sg['hash'] ) ) && str_contains( Page::html( $c1, $ct, 'de' ), 'Vertrag unterschrieben' ) && str_contains( Contract::printable( $sg ), 'x@example.com' ), 'copia firmata all\'ospite e stampa' );
check( 409 === $cc( array( 'a' => $m[1][0], 'b' => $m[1][1] ) )->get_status(), 'non si firma due volte' );
$do( $c1, 'reopen' );
rest( 'checkin/submit', array( 'token' => $ct, 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( array( 'first' => 'Anna' ) + $main ) ) );
check( ! Contract::signed( Store::get( (int) $c1['id'] ) ) && ! Guide::unlocked( $c1 ) && $sg['at'] === Contract::data( Store::get( (int) $c1['id'] ) )['done']['at'], 'cambia l\'ospite principale: serve una nuova firma, la vecchia resta' );
$cc( array( 'email' => 'x@example.com' ) );
for ( $i = 0; $i < 5; $i++ ) {
	$cc( array( 'a' => '1', 'b' => '2' ) );
}
check( 'ct_code_old' === $cc( array( 'a' => '1', 'b' => '2' ) )->get_data()['code'], 'cinque errori: codici bruciati' );
$do( $c1, 'contract-skip' );
check( Guide::unlocked( $c1 ) && 1 === count( array_filter( array( Contract::data( Store::get( (int) $c1['id'] ) )['done'] ?? null ) ) ), 'si può andare avanti senza, per scelta di chi gestisce' );
$c3 = $mk( 'ct3', 8, 9, array( 'channel' => 'airbnb', 'booked_at' => Util::now_mysql() ) );
$_SERVER['REMOTE_ADDR'] = '10.9.' . random_int( 1, 250 ) . '.' . random_int( 1, 250 );
rest( 'checkin/submit', array( 'token' => Guide::token( $c3 ), 'confirm' => true, 'email' => 'a@example.com', 'guests' => array( $main ) ) );
check( Guide::unlocked( $c3 ) && str_contains( Page::html( $c3, Guide::token( $c3 ), 'it' ), 'non è una firma' ), 'Airbnb: solo presa visione, non blocca' );
rest( 'checkin/contract', array( 'token' => Guide::token( $c3 ), 'accept' => true ) );
check( 'read' === ( Contract::signed( Store::get( (int) $c3['id'] ) )['kind'] ?? '' ), 'presa visione salvata' );
$set( array( 'contract_on' => false, 'tax_enabled' => true ) );

ob_start();
$_GET = array( 'page' => 'cvm-checkin', 'tab' => 'tassa' );
CVM\Admin\CheckinPage::render();
$_GET = array( 'page' => 'cvm-checkin', 'booking' => (string) $b['id'] );
CVM\Admin\CheckinPage::render();
$_GET = array( 'page' => 'cvm-checkin', 'tab' => 'opzioni' );
CVM\Admin\CheckinPage::render();
$_GET = array( 'page' => 'cvm-checkin' );
CVM\Admin\CheckinPage::render();
$h = ob_get_clean();
check( ! str_contains( $h, 'Rossi' ) && str_contains( $h, 'Attiva la protezione' ) && str_contains( $h, 'Registro della tassa' ) && str_contains( $h, 'tax_next_from' ), 'schermate di gestione' );
check( Module::health() !== null && null === Guide::find( '' ), 'avvisi del cruscotto' );
foreach ( ( new ReflectionClass( CVM\Checkin\Texts::class ) )->getConstant( 'T' ) as $key => $row ) {
	if ( 6 !== count( $row ) || in_array( '', $row, true ) || 1 !== count( array_unique( array_map( static fn( $v ) => implode( ',', preg_match_all( '/\{\w\}/', $v, $m ) ? ( sort( $m[0] ) ? $m[0] : array() ) : array() ), $row ) ) ) ) {
		check( false, "testo {$key} incompleto" );
	}
}
update_option( 'cvm_settings', $keep[0] );
update_option( 'cvm_secrets', $keep[1] ?: array(), false );
update_option( GuideStore::OPTION, $keep[2] ?: array(), false );
echo "\n{$GLOBALS['p']} superati, {$GLOBALS['f']} falliti\n";
exit( $GLOBALS['f'] ? 1 : 0 );
