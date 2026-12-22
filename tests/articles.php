<?php
/** Test degli articoli. Solo su un sito di prova. Uso: php tests/articles.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
require_once ABSPATH . 'wp-admin/includes/admin.php';
use CVM\Articles\{Module, Service};
use CVM\Repo\Events;
use CVM\{Secrets, Settings, Util};
$p = $f = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
function rest( array $q ): WP_REST_Response {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/admin/articles' );
	$r->set_header( 'content-type', 'application/json' );
	$r->set_body( wp_json_encode( $q ) );
	return rest_do_request( $r );
}
foreach ( get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'meta_key' => Service::META, 'numberposts' => -1 ) ) as $x ) {
	wp_delete_post( $x->ID, true );
}
global $wpdb;
$wpdb->query( 'DELETE FROM ' . Events::table() );
foreach ( array( Service::TOPICS, Service::USAGE, 'cvm_ai_credit' ) as $o ) {
	delete_option( $o );
}
$key = Secrets::get( 'anthropic_api_key' );
Secrets::set( 'anthropic_api_key', 'finta' );
Settings::update( array( 'modules' => array( 'articles' => true ), 'articles' => array( 'max_month' => 4, 'photos' => 4, 'photo_sites' => '', 'noindex_days' => 30, 'cta_text' => 'Dove dormire?' ) ) );
$answer = array();
$seen   = array();
$sent   = array();
$fake   = static function ( $u, $h, $body ) use ( &$answer, &$seen, &$sent ) {
	$sent[] = json_decode( $body, true );
	return array( 'status' => 200, 'body' => wp_json_encode( array( 'stop_reason' => 'end_turn', 'content' => array( array( 'type' => 'web_search_tool_result', 'content' => array_map( static fn( $x ) => array( 'type' => 'web_search_result', 'url' => $x ), $seen ) ), array( 'type' => 'text', 'text' => is_string( $answer ) ? $answer : 'Ecco: ' . wp_json_encode( $answer ) ) ) ) ) );
};
add_filter( 'cvm_anthropic_transport', static fn() => $fake );
add_filter( 'pre_wp_mail', '__return_true' );

check( array( '2027-01-09', '2027-01-10' ) === array_slice( Service::period( 'weekend', '2027-01-06' ), 0, 2 ) && '2027-01-16' === Service::period( 'weekend', '2027-01-10' )[0] && '2027-01-09' === Service::period( 'weekend', '2027-01-09' )[0], 'fine settimana giusto anche di sabato e domenica' );
check( array( '2027-02-01', '2027-02-28' ) === array_slice( Service::period( 'month', '2027-01-25' ), 0, 2 ) && '2027-01-05' === Service::period( 'month', '2027-01-05' )[0], 'mese: a fine mese si passa al prossimo' );
$t = Service::topics();
check( 3 === count( $t ) && ! $t['notizie']['active'] && ! $t['weekend']['active'] && ! $t['mese']['active'], 'le rubriche nascono spente' );
Service::daily();
check( ! $sent && ! wp_next_scheduled( Service::HOOK, array( 'weekend' ) ), 'spente: non parte nulla' );

[ $sat, $sun ] = Service::period( 'weekend' );
Events::create( array( 'name' => 'Mercato di prova', 'start_date' => $sat, 'end_date' => $sat, 'location' => 'Volterra', 'category' => 'fiera', 'status' => 'confirmed', 'source' => 'manual', 'source_url' => 'https://www.esempio.it/mercato/' ) );
$sec    = static fn( string $n, string $s, string $e, string $u, string $x = 'Dura due ore.' ): array => array( 'title' => $n, 'start' => $s, 'end' => $e, 'time' => 'ore 10', 'place' => 'Piazza dei Priori', 'text' => $x, 'url' => $u );
$seen   = array( 'https://volterratur.it/evento/?idevent=1', 'https://volterratur.it/evento/?idevent=2' );
$answer = array( 'title' => 'Volterra nel weekend <b>', 'description' => 'Due giorni', 'intro' => 'Ecco cosa fare.', 'sections' => array(
	$sec( 'Concerto', $sun, $sun, 'https://www.volterratur.it/evento/?idevent=1', "Primo.\n\n<script>alert(1)</script>Secondo." ),
	$sec( 'Mercato di prova', $sat, $sat, 'https://esempio.it/mercato' ),
	$sec( 'Inventato', $sat, $sat, 'https://inventato.example/evento' ),
	$sec( 'Fuori data', Util::add_days( $sun, 9 ), '', 'https://volterratur.it/evento/?idevent=2' ),
	$sec( 'Senza data', '', '', 'https://volterratur.it/evento/?idevent=2' ),
	$sec( 'Mostra lunga', Util::add_days( $sat, -40 ), Util::add_days( $sat, 40 ), 'https://volterratur.it/evento/?idevent=2' ),
) );
$r  = Service::write( 'weekend' );
$po = get_post( $r['post'] ?? 0 );
$m  = $po ? get_post_meta( $po->ID, Service::META, true ) : array();
check( $r['ok'] && $po && 'draft' === $po->post_status && 3 === $m['sections'] && 3 === $m['dropped'], 'bozza con i soli eventi verificati e nel periodo', array( $r, $m ) );
check( $po && ! str_contains( $po->post_content, 'Inventato' ) && ! str_contains( $po->post_content, 'Fuori data' ) && ! str_contains( $po->post_content, 'script' ) && ! str_contains( $po->post_content, '<img' ) && str_contains( $po->post_content, '<p>Secondo.</p>' ) && ! str_contains( $po->post_title, '<' ), 'testo pulito, senza eventi inventati, script o foto altrui', $po->post_content ?? '' );
check( str_contains( $sent[0]['messages'][0]['content'], 'Mercato di prova' ) && str_contains( $sent[0]['messages'][0]['content'], $sat ), 'all\'IA arrivano periodo ed eventi del radar' );
$r2 = Service::write( 'weekend' );
check( $r2['post'] === $r['post'] && 1 === count( Service::drafts() ), 'riscrivere aggiorna la bozza, non ne crea un\'altra' );

$answer['sections'] = array( $answer['sections'][2] );
wp_delete_post( $r['post'], true );
$r3 = Service::write( 'weekend' );
check( $r3['ok'] && empty( $r3['post'] ) && ! Service::drafts() && str_contains( $r3['message'], 'Nessun articolo' ), 'niente di verificabile: nessun articolo', $r3 );
$answer = 'Mi dispiace, non riesco.';
check( ! Service::write( 'weekend' )['ok'] && 4 === Service::used(), 'risposta illeggibile: errore chiaro' );
$n = count( $sent );
check( ! Service::write( 'weekend' )['ok'] && $n === count( $sent ), 'limite mensile: nessuna chiamata in più' );
delete_option( Service::USAGE );

wp_set_current_user( 0 );
check( in_array( rest( array( 'do' => 'write', 'id' => 'weekend' ) )->get_status(), array( 401, 403 ), true ), 'senza accesso non si fa nulla' );
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
$seen   = array( 'https://a.it/1', 'https://a.it/2', 'https://a.it/3' );
$answer = array( 'title' => 'Volterra con i bambini', 'description' => 'd', 'intro' => 'i', 'sections' => array( $sec( 'Uno', '', '', 'https://a.it/1' ), $sec( 'Due', '', '', 'https://a.it/2' ), $sec( 'Tre', '', '', 'https://a.it/3' ) ) );
check( 200 === rest( array( 'do' => 'save', 'id' => '', 'topic' => array( 'kind' => 'guide', 'title' => 'Volterra con i bambini', 'same' => true, 'post' => 1, 'state' => 'writing' ) ) )->get_status(), 'nuovo argomento' );
$g = (string) array_key_last( Service::topics() );
check( 0 === Service::topics()[ $g ]['post'] && '' === Service::topics()[ $g ]['state'], 'dal modulo non si scrivono i campi interni' );
$w = Service::write( $g );
$a = get_post( $w['post'] );
check( $w['ok'] && str_contains( $a->post_content, 'Fonti:' ) && ! str_contains( $a->post_content, 'Quando:' ), 'guida con le fonti in fondo' );
check( 200 === rest( array( 'do' => 'publish', 'id' => (string) $a->ID ) )->get_status() && 'publish' === get_post_status( $a->ID ) && Service::topics()[ $g ]['post'] === $a->ID, 'pubblica' );
$link = get_permalink( $a->ID );
$answer['title'] = 'Volterra con i bambini, aggiornata';
$w2 = Service::write( $g );
check( $w2['post'] !== $a->ID && 'Volterra con i bambini' === get_post( $a->ID )->post_title, 'l\'aggiornamento resta una bozza: online non cambia nulla' );
rest( array( 'do' => 'publish', 'id' => (string) $w2['post'] ) );
check( 'Volterra con i bambini, aggiornata' === get_post( $a->ID )->post_title && get_permalink( $a->ID ) === $link && 'trash' === get_post_status( $w2['post'] ), 'stessa pagina, stesso indirizzo', array( get_post( $a->ID )->post_title, get_permalink( $a->ID ), $link, get_post_status( $w2['post'] ), get_option( 'permalink_structure' ) ) );
$plain = wp_insert_post( array( 'post_title' => 'Mio', 'post_status' => 'draft' ) );
check( 404 === rest( array( 'do' => 'discard', 'id' => (string) $plain ) )->get_status() && 404 === rest( array( 'do' => 'publish', 'id' => (string) $plain ) )->get_status(), 'le bozze scritte da te non si toccano' );
wp_delete_post( $plain, true );

// Foto.
$im = imagecreatetruecolor( 1200, 800 );
imagefill( $im, 0, 0, imagecolorallocate( $im, 90, 120, 60 ) );
ob_start();
imagejpeg( $im );
$jpg  = (string) ob_get_clean();
$urls = array();
$file = static fn( int $n, string $t, string $l, int $w = 4000 ): array => array( 'index' => $n, 'title' => "File:$t.jpg", 'imageinfo' => array( array( 'mime' => 'image/jpeg', 'width' => $w, 'height' => 800, 'thumburl' => 'https://thumb.wikimedia.org/' . rawurlencode( $t ) . '.jpg', 'descriptionurl' => 'https://commons.wikimedia.org/wiki/' . rawurlencode( $t ), 'extmetadata' => array( 'LicenseShortName' => array( 'value' => $l ), 'LicenseUrl' => array( 'value' => 'https://creativecommons.org/x' ), 'Artist' => array( 'value' => '<a href="x">Diego</a><script>1</script>' ) ) ) ) );
$net  = static function ( $pre, $args, $u ) use ( &$urls, $jpg, $file ) {
	$urls[] = $u;
	$b      = '';
	if ( str_contains( $u, 'api.php' ) ) {
		$b = wp_json_encode( array( 'query' => array( 'pages' => array( '9' => $file( 3, 'Teatro romano Volterra buona', 'CC BY-SA 4.0' ), '1' => $file( 1, 'Teatro romano Volterra vietata', 'CC BY-NC 4.0' ), '2' => $file( 2, 'Teatro romano Verona', 'CC BY 4.0' ), '4' => $file( 4, 'Teatro romano Volterra piccola', 'CC0', 500 ) ) ) ) );
	} elseif ( str_contains( $u, 'permesso.it/evento' ) || str_contains( $u, 'altri.it' ) ) {
		$b = '<html><head><meta content="https://cdn.permesso.it/foto.jpg" property="og:image"></head></html>';
	} elseif ( str_contains( $u, '.jpg' ) ) {
		$b = $jpg;
	}
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => $b, 'cookies' => array() );
};
add_filter( 'pre_http_request', $net, 10, 3 );
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'meta_key' => '_cvm_photo', 'numberposts' => -1 ) ) as $x ) {
	wp_delete_attachment( $x->ID, true );
}
$one = static fn( string $u, string $ph ): array => array( 'url' => $u, 'photo' => $ph );
$ph  = CVM\Articles\Photos::find( array( $one( 'https://altri.it/evento', 'Teatro romano Volterra' ), $one( 'https://altri.it/2', 'Teatro romano Volterra' ), $one( 'https://altri.it/3', '' ) ) );
check( array( 0 ) === array_keys( $ph ) && str_contains( $ph[0]['credit'], 'Diego' ) && str_contains( $ph[0]['credit'], 'CC BY-SA 4.0' ) && ! str_contains( $ph[0]['credit'], '<script' ) && str_contains( get_the_title( $ph[0]['id'] ), 'buona' ), 'foto libera giusta, con autore e licenza; mai due volte la stessa', $ph );
check( ! array_filter( $urls, static fn( $u ) => str_contains( $u, 'altri.it' ) || str_contains( $u, 'vietata' ) || str_contains( $u, 'Verona' ) ), 'niente da siti senza permesso, licenze non libere o altri luoghi', $urls );
$n0 = count( $urls );
CVM\Articles\Photos::find( array( $one( 'https://altri.it/evento', 'Teatro romano Volterra' ) ) );
check( 1 === count( $urls ) - $n0, 'già importata: non si riscarica' );
Settings::update( array( 'articles' => array( 'photo_sites' => "https://www.permesso.it/\nnon valido" ) ) );
$pp = CVM\Articles\Photos::find( array( $one( 'https://permesso.it/evento/1', '' ) ) );
check( $pp && str_contains( $pp[0]['credit'], 'permesso.it' ), 'sito con permesso: foto della pagina', $pp );
$answer = array( 'title' => 'Novità', 'description' => 'd', 'intro' => 'i', 'sections' => array( $sec( 'A', Util::today(), '', 'https://a.it/1' ) + array( 'photo' => 'Teatro romano Volterra' ), $sec( 'B', Util::add_days( Util::today(), -3 ), '', 'https://permesso.it/evento/1' ), $sec( 'Vecchia', Util::add_days( Util::today(), -30 ), '', 'https://a.it/2' ) ) );
$seen[] = 'https://permesso.it/evento/1';
$nw     = Service::write( 'notizie' );
$np     = get_post( $nw['post'] ?? 0 );
check( $np && has_post_thumbnail( $np ) && 1 === substr_count( $np->post_content, '<figure' ) && 2 === substr_count( $np->post_content, 'Foto:' ) && ! str_contains( $np->post_content, 'Vecchia' ) && str_contains( $np->post_content, 'Leggi la notizia' ), 'notizie recenti, foto in alto e nel testo, tutte con il credito', $np->post_content ?? $nw );
wp_delete_post( $nw['post'], true );
remove_filter( 'pre_http_request', $net, 10 );

$html = Module::events( array() );
check( str_contains( $html, 'Mercato di prova' ) && str_contains( $html, 'application/ld+json' ), 'elenco eventi con dati per Google' );
update_post_meta( $a->ID, Service::META, array( 'topic' => $g, 'until' => Util::add_days( Util::today(), -31 ) ) );
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query( array( 'p' => $a->ID ) );
check( ! empty( Module::robots( array() )['noindex'] ), 'eventi passati da 31 giorni: fuori da Google' );
the_post();
$c = Module::content( 'TESTO' );
check( str_contains( $c, 'già passati' ) && str_contains( $c, 'Dove dormire?' ), 'avviso eventi passati e invito a prenotare', $c );
update_post_meta( $a->ID, Service::META, array( 'topic' => $g, 'until' => '' ) );
check( empty( Module::robots( array() )['noindex'] ), 'le guide restano su Google' );

wp_delete_post( $a->ID, true );
Secrets::set( 'anthropic_api_key', $key );
delete_option( Service::TOPICS );
echo "\n{$p} superati, {$f} falliti\n";
exit( $f ? 1 : 0 );
