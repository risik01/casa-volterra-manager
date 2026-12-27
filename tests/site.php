<?php
/** Test dell'anteprima del sito. Solo su un sito di prova. Uso: php tests/site.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
use CVM\Repo\Events;
use CVM\Settings;
use CVM\Util;
use CVM\Site\{Content, Module, Page};
$p = $f = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
delete_option( Content::OPTION );
Settings::update( array( 'modules' => array( 'site' => true, 'direct' => true ), 'property' => array( 'address' => 'Vicolo Chinzica 28, 56048 Volterra (PI)', 'cin' => 'IT000', 'checkin_time' => '15:00', 'checkout_time' => '11:00' ), 'checkin' => array( 'tax_enabled' => true, 'tax_rate' => 2, 'tax_max_nights' => 5, 'tax_child_age' => 12 ), 'direct' => array( 'late_refund_pct' => 0, 'free_cancel_days' => 30, 'custom_css' => '' ) ) );
$u  = array( Module::class, 'preview_url' );
$it = Page::html( 'it', $u, true ) . Page::html( 'it', $u, true, 'contatti' );
$en = Page::html( 'en', $u, true ) . Page::html( 'en', $u, true, 'servizi' );
check( str_contains( $it, 'noindex' ) && str_contains( $it, 'la vedi solo tu' ) && ! str_contains( Page::html( 'it', $u, false ), 'la vedi solo tu' ), 'anteprima dichiarata e fuori da Google' );
check( str_contains( $it, 'Si entra dalle 15:00 e si esce entro le 11:00' ) && str_contains( $it, '2 € a persona a notte, per le prime 5 notti' ) && str_contains( $it, 'Sotto i 12 anni' ) && str_contains( $it, 'Dopo non c&#039;è rimborso' ), 'regole prese dalle impostazioni' );
check( str_contains( $en, '€2 per person per night' ) && ! preg_match( '/>[^<]*(Prenota|Domande|Camera da letto|Benvenuti|Buono a sapersi|Servizi)[^<]*</', $en ), 'inglese senza resti in italiano' );
preg_match( '#application/ld\+json">(.*?)</script>#s', $it, $m );
$ld = json_decode( $m[1] ?? '', true );
check( 'Vicolo Chinzica 28' === ( $ld['address']['streetAddress'] ?? '' ) && '56048' === $ld['address']['postalCode'] && 'IT000' === $ld['identifier'], 'dati per Google con l\'indirizzo della casa', $ld );
preg_match_all( '#(?:src|href)="(https?://[^"]+)"#', $it, $m );
$ext = array_filter( $m[1], static fn( $x ) => ! str_starts_with( $x, home_url() ) && ! preg_match( '#google\.com/maps|wa\.me|x\.it|esempio\.it|festa\.it#', $x ) );
check( ! $ext, 'nessun file caricato da altri siti', array_values( $ext ) );
Content::save( array( 'text' => array( 'it' => array( 'hero' => '<b>Ciao</b> <script>x</script>', 'lead' => Content::fields()['lead'][1] ) ) ) );
check( 'Ciao' === Content::text( 'hero', 'it' ) && ! isset( Content::data()['text']['it']['lead'] ) && Content::fields()['hero'][2] === Content::text( 'hero', 'en' ), 'testi modificabili, salvati solo se diversi', Content::data() );
Content::save( array() );
check( Content::fields()['hero'][1] === Content::text( 'hero', 'it' ) && Content::photos( 'cucina' ), 'campo vuoto: torna il testo di partenza, e le foto restano' );
// Articoli ed eventi.
$cat = static fn( string $n ): int => (int) ( get_term_by( 'name', $n, 'category' )->term_id ?? wp_insert_term( $n, 'category' )['term_id'] );
$mk  = static fn( string $t, int $d, string $c, string $x = 'Testo' ): int => (int) wp_insert_post( array( 'post_title' => $t, 'post_content' => $x, 'post_status' => 'publish', 'post_date' => Util::add_days( Util::today(), -$d ) . ' 10:00:00', 'post_category' => array( $cat( $c ) ) ) );
$ids = array( $mk( 'ZZ cronaca vecchia', 150, 'News Volterra' ), $mk( 'ZZ guida sempre buona', 900, 'Guide Volterra', '<p>Ciao</p><script>alert(1)</script><p onclick="x">Due</p>' ), $mk( 'ZZ dal generatore', 3, 'Eventi Volterra' ), $mk( 'ZZ generatore scaduto', 20, 'Eventi Volterra' ) );
update_post_meta( $ids[2], '_cvm_article', array( 'until' => Util::add_days( Util::today(), 5 ) ) );
update_post_meta( $ids[3], '_cvm_article', array( 'until' => Util::add_days( Util::today(), -5 ) ) );
$e = Events::create( array( 'name' => 'ZZ Festa <b>x</b>', 'start_date' => Util::add_days( Util::today(), 9 ), 'end_date' => Util::add_days( Util::today(), 9 ), 'location' => 'Volterra', 'category' => 'festival', 'status' => 'confirmed', 'source' => 'manual', 'source_url' => 'https://festa.it/' ) );
$h = Page::html( 'it', $u, true );
check( str_contains( $h, 'ZZ dal generatore' ) && ! str_contains( $h, 'ZZ cronaca vecchia' ) && ! str_contains( $h, 'ZZ generatore scaduto' ) && ( ! str_contains( $h, 'ZZ guida' ) || strpos( $h, 'ZZ dal generatore' ) < strpos( $h, 'ZZ guida' ) ), 'in prima pagina gli articoli del generatore ancora validi, niente cronache vecchie' );
check( str_contains( $h, 'ZZ Festa' ) && str_contains( Page::html( 'it', $u, true, 'eventi' ), 'ZZ Festa' ), 'eventi del radar in prima pagina e nella loro pagina' );
check( str_contains( Page::html( 'it', $u, true, 'news' ), 'ZZ dal generatore' ), 'pagina News' );
$a = Page::html( 'it', $u, true, 'articolo', $ids[1] );
check( str_contains( $a, 'ZZ guida sempre buona' ) && ! str_contains( $a, 'alert(1)</script>' ) && ! str_contains( $a, 'onclick' ), 'articolo con testo ripulito' );
$dr = wp_insert_post( array( 'post_title' => 'ZZ segreta', 'post_name' => 'zz-segreta', 'post_status' => 'draft' ) );
check( ! str_contains( Page::html( 'it', $u, true, 'articolo', $dr ), 'ZZ segreta' ), 'le bozze non si aprono' );
foreach ( Page::PAGES as $pg ) {
	$x = Page::html( 'en', $u, true, $pg );
	check( 1 === substr_count( $x, '<h1' ) && str_ends_with( $x, '</html>' ), "pagina {$pg}: completa, con un solo titolo", substr_count( $x, '<h1' ) );
}
// Indirizzi veri.
use CVM\Site\{Routes, English};
$H    = untrailingslashit( get_option( 'home' ) );
$slug = get_post_field( 'post_name', $ids[1] );
$pg   = array();
foreach ( array( 'musei-pinacoteche', 'terms-conditions', 'cookie-policy-ue', 'tv-games' ) as $x ) {
	if ( ! get_page_by_path( $x ) ) {
		$pg[] = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'ZZ ' . $x, 'post_name' => $x, 'post_content' => '<p>Vedi <a href="' . $H . '/' . $slug . '/">la guida</a>, <a href="https://www.google.it/x">fuori</a> e <a href="/casa-volterra-la-cucina/">cucina</a>.</p>' ) );
	}
}
$all = array( array( 'home', 0 ), array( 'casa', 0 ), array( 'servizi', 0 ), array( 'dintorni', 0 ), array( 'eventi', 0 ), array( 'news', 0 ), array( 'news', 3 ), array( 'contatti', 0 ), array( 'zona', 1 ), array( 'articolo', $ids[1] ), array( 'testo', get_page_by_path( 'terms-conditions' )->ID ) );
$bad = array();
foreach ( array( 'it', 'en' ) as $l ) {
	foreach ( $all as [ $a1, $n1 ] ) {
		$m = Routes::match( Routes::url( $l, $a1, $n1 ) );
		if ( array( 'lang' => $l, 'page' => $a1, 'id' => $n1 ) !== $m ) {
			$bad[] = array( $l, $a1, $n1, $m );
		}
	}
}
check( ! $bad, 'ogni indirizzo torna alla sua pagina, in due lingue', $bad );
check( $H . '/en/' . $slug . '/' === Routes::url( 'en', 'articolo', $ids[1] ) && $H . '/dotazioni/' === Routes::url( 'it', 'servizi' ) && $H . '/en/contact-us/' === Routes::url( 'en', 'contatti' ), 'indirizzi di oggi mantenuti' );
check( $H . '/en/la-casa/#cucina' === ( Routes::match( '/en/casa-volterra-la-cucina/' )['to'] ?? '' ) && $H . '/la-casa/' === Routes::match( '/accommodation/casa-volterra/' )['to'] && $H . '/news/' === Routes::match( '/category/eventi/' )['to'], 'pagine sparite: rimando a quella giusta' );
check( $H . '/welcome/' === ( Routes::match( '/tv-games/' )['to'] ?? '' ) && 'ospiti' === Routes::match( '/welcome-guest/' )['page'] && 'guida' === Routes::match( '/en/la-tua-guida-personale/' )['page'] && ! str_contains( Routes::sitemap(), '/welcome' ), 'pagine dei QR: indirizzi stampati validi, fuori dalla mappa' );
check( null === Routes::match( '/calendario-pulizie/' ) && null === Routes::match( '/tv/' ) && null === Routes::match( '/wp-login.php' ) && null === Routes::match( '/english-breakfast/' ) && null === Routes::match( '/category/eventi/feed/' ) && null === Routes::match( '/zz-segreta/' ), 'TV, pulizie e altre pagine non si toccano' );
// Inglese: TranslatePress finto.
$GLOBALS['tr'] = static fn( $x, $html ) => str_replace( array( 'ZZ guida sempre buona', 'Ciao', 'Vedi', 'la guida' ), array( 'ZZ evergreen guide', 'Hello', 'See', 'the guide' ), $html );
add_filter( 'cvm_site_translate', $GLOBALS['tr'], 10, 2 );
check( in_array( $ids[1], English::todo(), true ) && English::import( $ids[1] ) && 'ZZ evergreen guide' === English::get( $ids[1] )['title'] && ! in_array( $ids[1], English::todo(), true ), 'traduzione copiata nel sito' );
$x = Page::html( 'en', array( Routes::class, 'url' ), false, 'articolo', $ids[1] );
check( str_contains( $x, 'ZZ evergreen guide</h1>' ) && str_contains( $x, 'Hello' ) && ! str_contains( $x, 'Ciao' ) && ! str_contains( $x, '<script>alert' ) && str_contains( $x, 'hreflang="x-default"' ) && str_contains( $x, '<link rel="canonical" href="' . $H . '/en/' . $slug . '/">' ) && str_contains( $x, '"@type":"Article"' ), 'articolo inglese con i dati per Google', substr( $x, 0, 2500 ) . strstr( $x, '<article' ) );
check( str_contains( Page::html( 'it', array( Routes::class, 'url' ), false, 'articolo', $ids[1] ), 'Ciao' ), 'quello italiano resta italiano' );
$x = Page::html( 'en', array( Routes::class, 'url' ), false, 'articolo', $ids[2] );
check( str_contains( $x, 'Italian only' ) && str_contains( $x, 'rel="canonical" href="' . Routes::url( 'it', 'articolo', $ids[2] ) ) && ! str_contains( $x, 'rel="alternate"' ), 'senza traduzione: testo italiano dichiarato, niente doppioni' );
wp_update_post( array( 'ID' => $ids[1], 'post_content' => '<p>Ciao di nuovo</p>' ) );
$q = get_post_meta( $ids[1], English::META, true );
update_post_meta( $ids[1], English::META, array( 'last' => 1 ) + $q );
check( in_array( $ids[1], English::todo(), true ) && null !== English::get( $ids[1] ), 'articolo cambiato: si ritraduce, intanto resta la copia' );
$long = str_repeat( 'Frase italiana lunga. ', 30 );
wp_update_post( array( 'ID' => $ids[0], 'post_content' => $long ) );
check( ! English::import( $ids[0] ) && null === English::get( $ids[0] ) && ! in_array( $ids[0], English::todo(), true ), 'traduzione non riuscita: non si salva l\'italiano al suo posto' );
remove_filter( 'cvm_site_translate', $GLOBALS['tr'], 10 );
wp_update_post( array( 'ID' => $ids[3], 'post_content' => '<p>Vedi <a href="' . $H . '/' . $slug . '/">la guida</a>, <a href="https://www.google.it/x">fuori</a> e <a href="/casa-volterra-la-cucina/">cucina</a>.</p>' ) );
$x = Page::html( 'en', array( Routes::class, 'url' ), false, 'articolo', $ids[3] );
check( str_contains( $x, 'href="' . $H . '/en/' . $slug . '/"' ) && str_contains( $x, 'https://www.google.it/x' ) && str_contains( $x, '/en/la-casa/#cucina' ), 'collegamenti nei testi: stessa lingua e pagina giusta' );
$sm = Routes::sitemap();
$xm = new DOMDocument();
check( $xm->loadXML( $sm ) && str_contains( $sm, '/en/la-casa/' ) && str_contains( $sm, '/en/' . $slug . '/' ) && ! str_contains( $sm, '/en/' . get_post_field( 'post_name', $ids[2] ) . '/' ) && ! str_contains( $sm, 'tv-games' ), 'mappa per Google' );
// Dal vero, via rete.
$get = static function ( string $u, array $a = array() ) {
	$r = wp_remote_get( $GLOBALS['H'] . $u, array( 'redirection' => 0, 'timeout' => 20 ) + $a );
	return array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ), (string) wp_remote_retrieve_body( $r ) );
};
$off = $get( '/la-casa/' );
check( ! str_contains( $off[2], 'site.css' ) && ! str_contains( $get( '/news/', array( 'cookies' => array( 'cvm_site_try' => '1' ) ) )[2], 'site.css' ), 'spento: niente cambia, neanche con il cookie di prova senza accesso', $off[0] );
update_option( 'cvm_site_on', 1 );
$bad = array();
foreach ( array( '/', '/en/', '/la-casa/', '/en/eventi/', '/news/page/2/', '/' . $slug . '/', '/en/' . $slug . '/', '/?utm_source=x', '/?cvm_from=2027-01-10&cvm_to=2027-01-12&cvm_adults=2' ) as $x ) {
	$r = $get( $x );
	if ( 200 !== $r[0] || ! str_contains( $r[2], 'site.css' ) || str_contains( $r[2], 'noindex,nofollow' ) ) {
		$bad[] = array( $x, $r[0], $r[1] );
	}
}
check( ! $bad, 'acceso: le pagine rispondono ai loro indirizzi', $bad );
$r = array( $get( '/casa-volterra-la-cucina/' ), $get( '/la-casa' ), $get( '/en' ) );
check( 301 === $r[0][0] && $H . '/la-casa/#cucina' === $r[0][1] && 301 === $r[1][0] && $H . '/en/' === $r[2][1], 'acceso: rimandi definitivi', array_map( static fn( $z ) => array_slice( $z, 0, 2 ), $r ) );
check( ! str_contains( $get( '/?s=volterra' )[2], 'site.css' ) && ! str_contains( $get( '/tv-games/' )[2], 'site.css' ) && str_contains( $get( '/sitemap-casa.xml' )[2], '<urlset' ) && 404 === $get( '/zz-non-esiste/' )[0] && 302 === $get( '/?cvm_app=1' )[0], 'acceso: ricerca, TV, app e pagine inesistenti restano come prima' );
delete_option( 'cvm_site_on' );
// Come tema: si accende e si spegne da Aspetto → Temi.
$was = get_option( 'stylesheet' );
set_theme_mod( 'cvm_prova', 'x' );
check( \CVM\Site\Theme::install() && wp_get_theme( 'casa-volterra' )->exists() && $was === wp_get_theme( 'casa-volterra' )->get_template() && ! \CVM\Site\Routes::on(), 'tema creato, sito ancora spento' );
switch_theme( 'casa-volterra' );
check( \CVM\Site\Routes::on() && 'x' === get_theme_mod( 'cvm_prova' ) && str_contains( $get( '/la-casa/' )[2], 'site.css' ) && ! str_contains( $get( '/?s=volterra' )[2], 'site.css' ) && 200 === $get( '/?s=volterra' )[0], 'tema attivato: sito nuovo online, le altre pagine restano' );
\CVM\Site\Theme::install();
check( str_contains( (string) file_get_contents( get_theme_root() . '/casa-volterra/style.css' ), "Template: {$was}\n" ), 'il tema figlio non diventa figlio di se stesso' );
switch_theme( $was );
remove_theme_mod( 'cvm_prova' );
check( ! \CVM\Site\Routes::on() && ! str_contains( $get( '/la-casa/' )[2], 'site.css' ), 'tema di prima riattivato: torna tutto come prima' );
foreach ( $pg as $x ) {
	wp_delete_post( $x, true );
}
foreach ( array_merge( $ids, array( $dr ) ) as $x ) {
	wp_delete_post( $x, true );
}
Events::delete( $e );
$r = wp_remote_get( home_url( '/?cvm_site=it' ), array( 'redirection' => 0 ) );
check( 302 === (int) wp_remote_retrieve_response_code( $r ), 'chi non gestisce non vede l\'anteprima' );
$r = wp_remote_get( home_url( '/' ) );
check( ! str_contains( wp_remote_retrieve_body( $r ), 'assets/site/site.css' ), 'il sito pubblico non cambia' );
/* Quello che facevano Rank Math, Site Kit e Redirection */
use CVM\Site\Search;
delete_option( 'cvm_search' );
global $wpdb;
$wpdb->query( "CREATE TABLE {$wpdb->prefix}redirection_items (id int, url text, action_data text, status varchar(20), action_type varchar(20), match_type varchar(20), regex int)" );
$wpdb->insert( $wpdb->prefix . 'redirection_items', array( 'id' => 1, 'url' => '/vecchia-prova/', 'action_data' => home_url( '/dotazioni/' ), 'status' => 'enabled', 'action_type' => 'url', 'match_type' => 'url', 'regex' => 0 ) );
$wpdb->insert( $wpdb->prefix . 'redirection_items', array( 'id' => 2, 'url' => '/spenta/', 'action_data' => '/x/', 'status' => 'disabled', 'action_type' => 'url', 'match_type' => 'url', 'regex' => 0 ) );
update_user_meta( 1, $wpdb->prefix . 'googlesitekit_site_verification_meta', 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde' );
Search::adopt();
$d = Search::data();
update_option( 'cvm_site_on', 1 );
wp_cache_flush();
$net = static fn( string $u ) => wp_remote_get( home_url( $u ), array( 'redirection' => 0 ) );
$r   = $net( '/vecchia-prova' );
check( 301 === (int) wp_remote_retrieve_response_code( $r ) && home_url( '/dotazioni/' ) === wp_remote_retrieve_header( $r, 'location' ) && ! isset( $d['redirects']['/spenta'] ), 'vecchi indirizzi copiati da Redirection', $d );
check( str_contains( wp_remote_retrieve_body( $net( '/' ) ), 'content="AbCdEfGhIjKlMnOpQrStUvWxYz0123456789_-abcde"' ), 'verifica di Google in home' );
check( $d['key'] === trim( wp_remote_retrieve_body( $net( '/' . $d['key'] . '.txt' ) ) ), 'chiave per i motori di ricerca' );
$r = $net( '/sitemap_index.xml' );
check( 301 === (int) wp_remote_retrieve_response_code( $r ) && str_ends_with( (string) wp_remote_retrieve_header( $r, 'location' ), '/sitemap-casa.xml' ), 'vecchia mappa: porta alla nuova' );
$one = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish', 'has_password' => false ) )[0];
$r   = $net( '/2018/07/19/' . $one->post_name );
check( 301 === (int) wp_remote_retrieve_response_code( $r ) && home_url( '/' . $one->post_name . '/' ) === wp_remote_retrieve_header( $r, 'location' ), 'indirizzo con la data: porta all\'articolo', wp_remote_retrieve_header( $r, 'location' ) );
$r = $net( '/2018/07/19/mai-esistito/' );
check( 404 === (int) wp_remote_retrieve_response_code( $r ) && str_contains( wp_remote_retrieve_body( $r ), 'Questa pagina non c' ) && str_contains( wp_remote_retrieve_body( $r ), 'noindex' ), 'pagina che non esiste: grafica del sito' );
check( str_contains( wp_remote_retrieve_body( $net( '/en/never-there/' ) ), 'This page is not here' ), 'pagina che non esiste in inglese' );
check( ! str_contains( wp_remote_retrieve_body( $net( '/' ) ), 's-cookie' ), 'senza Analytics niente banner' );
update_option( 'googlesitekit_analytics-4_settings', array( 'measurementID' => 'G-PROVA12345', 'useSnippet' => true ) );
$b = wp_remote_retrieve_body( $net( '/en/' ) );
check( str_contains( $b, 'data-ga="G-PROVA12345"' ) && str_contains( $b, 'Cookie choice' ) && ! str_contains( $b, 'googletagmanager' ), 'Analytics: banner col codice di Site Kit, nulla verso Google prima del consenso' );
use CVM\Site\Visits;
CVM\Secrets::set( Visits::SECRET, 'chiave-di-prova-1234' );
$sent = array();
$cap  = static function ( $p, $a, $u ) use ( &$sent ) {
	if ( str_contains( $u, 'google-analytics.com' ) ) {
		$sent[] = array( $u, json_decode( $a['body'], true ), $a['body'] );
		return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'cookies' => array(), 'body' => '' );
	}
	return $p;
};
add_filter( 'pre_http_request', $cap, 10, 3 );
$_SERVER['REMOTE_ADDR']     = '203.0.113.77';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605 Version/18.0 Mobile/15E148 Safari/604.1';
$hit = static function ( array $x ) {
	$r = new WP_REST_Request( 'POST', '/cvm/v1/visit' );
	$r->set_body( wp_json_encode( $x ) );
	return rest_do_request( $r )->get_status();
};
$hit( array( 'e' => 'page_view', 'u' => home_url( '/welcome/?cvm_token=SEGRETO&utm_source=qr' ), 't' => 'Benvenuti', 'r' => 'https://www.google.com/search?q=privato', 'l' => 'it-IT' ) );
$hit( array( 'e' => 'guest_button_click', 'u' => home_url( '/welcome/' ), 't' => 'B', 'p' => array( 'button_id' => 'guest-guida', 'destination' => 'https://wa.me/39000?text=ciao', 'altro' => 'no' ) ) );
$hit( array( 'e' => 'purchase', 'u' => home_url( '/' ) ) );
$hit( array( 'e' => 'page_view', 'u' => 'https://altro.example/' ) );
$ua = $_SERVER['HTTP_USER_AGENT'];
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
$hit( array( 'e' => 'page_view', 'u' => home_url( '/' ) ) );
$_SERVER['HTTP_USER_AGENT'] = $ua;
$e0 = $sent[0][1]['events'][0]['params'] ?? array();
check( 2 === count( $sent ) && $sent[0][1]['client_id'] === $sent[1][1]['client_id'] && $e0['session_id'] === $sent[1][1]['events'][0]['params']['session_id'], 'visite senza cookie: stesso visitatore, stessa visita; robot, altri siti ed eventi sconosciuti esclusi', $sent );
$raw = wp_json_encode( array_column( $sent, 2 ) );
check( ! str_contains( $raw, 'SEGRETO' ) && ! str_contains( $raw, '203.0.113' ) && ! str_contains( $raw, 'privato' ) && ! str_contains( $raw, 'text=ciao' ) && ! str_contains( $raw, 'altro' ) && str_contains( $e0['page_location'], 'utm_source=qr' ) && 'mobile' === $sent[0][1]['device']['category'], 'visite senza cookie: niente IP, link personali o ricerche verso Google', $sent );
$was = $sent[0][1]['client_id'];
update_option( 'cvm_visit_salt', array( 'day' => '2000-01-01', 'salt' => 'x' ) );
$hit( array( 'e' => 'page_view', 'u' => home_url( '/' ) ) );
check( 3 === count( $sent ) && $was !== $sent[2][1]['client_id'], 'visite senza cookie: il giorno dopo il numero è un altro' );
// Provenienza di visite e prenotazioni.
use CVM\Site\Sources;
check( 'ChatGPT' === Sources::name( '', 'chatgpt.com' ) && 'ChatGPT' === Sources::name( 'https://chatgpt.com/' ) && 'Google' === Sources::name( 'https://www.google.it/' ) && 'Gemini' === Sources::name( 'https://gemini.google.com/app' ) && 'Email' === Sources::name( 'https://mail.google.com/' ) && 'Booking.com' === Sources::name( 'https://www.booking.com/x' ) && 'volterratur.it' === Sources::name( 'https://volterratur.it/' ) && 'Diretto o sconosciuto' === Sources::name( home_url( '/x' ) ) && 'notgoogle.evil.com' === Sources::name( 'https://notgoogle.evil.com' ), 'provenienza riconosciuta', array_map( static fn( $x ) => Sources::name( $x ), array( 'https://mail.google.com/', 'https://gemini.google.com/app', 'https://notgoogle.evil.com' ) ) );
delete_option( 'cvm_sources' );
delete_option( 'cvm_sources_book' );
$_SERVER['REMOTE_ADDR'] = '203.0.113.78';
$n0 = count( $sent );
$hit( array( 'e' => 'page_view', 'u' => home_url( '/?utm_source=chatgpt.com' ), 'g' => 1 ) );
$hit( array( 'e' => 'guest_smoobu_start', 'u' => home_url( '/' ), 'r' => home_url( '/' ), 'g' => 1 ) );
$hit( array( 'e' => 'begin_checkout', 'u' => home_url( '/' ), 'g' => 1 ) );
$bid = (int) CVM\Repo\Bookings::upsert( array( 'uid' => 'direct:zz-src', 'source' => 'direct', 'channel' => 'direct', 'status' => 'confirmed', 'arrival' => Util::add_days( Util::today(), 200 ), 'departure' => Util::add_days( Util::today(), 202 ) ) )['id'];
Sources::booked( $bid );
$t = Sources::table( 30 );
check( $n0 === count( $sent ) && array( 'v' => 1, 's' => 1, 'b' => 1 ) === ( $t['ChatGPT'] ?? null ), 'visita da ChatGPT, prenotazione iniziata e pagata; chi ha accettato i cookie non va due volte a Google', array( $t, $bid ) );
$wpdb->delete( $wpdb->prefix . 'cvm_bookings', array( 'id' => $bid ) );
remove_filter( 'pre_http_request', $cap, 10 );
wp_cache_flush();
$ok1 = wp_remote_retrieve_body( $net( '/la-casa/?form=QBLH&mc_cid=1' ) );
$ok2 = wp_remote_retrieve_body( $net( '/?s=parcheggio' ) );
check( str_contains( $ok1, 'Casa Volterra in breve' ) && ! str_contains( $ok2, 'class="s-head"' ), 'parametri sconosciuti: la pagina resta; quelli di WordPress restano a WordPress' );
$b = wp_remote_retrieve_body( $net( '/' ) );
check( str_contains( $b, 'data-all=' ) && str_contains( $b, 'Contiamo tutte le visite' ) && ! str_contains( $b, 'chiave-di-prova' ), 'banner: dice che si contano tutte, senza mostrare la chiave' );
CVM\Secrets::set( Visits::SECRET, '' );
delete_option( 'cvm_visit_salt' );
delete_option( 'googlesitekit_analytics-4_settings' );
delete_option( 'cvm_site_on' );
delete_option( 'cvm_search' );
delete_user_meta( 1, $wpdb->prefix . 'googlesitekit_site_verification_meta' );
$wpdb->query( "DROP TABLE {$wpdb->prefix}redirection_items" );
// Casella che spedisce.
update_option( 'cvm_smtp', array( 'on' => true, 'user' => 'info@example.it' ) );
CVM\Secrets::set( 'smtp_password', 'zz-parola' );
CVM\Direct\Smtp::init();
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
$GLOBALS['phpmailer'] = new class( true ) extends PHPMailer\PHPMailer\PHPMailer { public $altrui = 1; };
$seen = null;
add_action( 'phpmailer_init', static function ( $m ) use ( &$seen ) { $seen = array( $m->Mailer, $m->From, $m->FromName, $m->Host, $m->Port, $m->SMTPSecure, isset( $m->altrui ), array_keys( $m->getReplyToAddresses() ) ); $m->Host = '127.0.0.1'; $m->Port = 9; $m->Timeout = 1; }, PHP_INT_MAX );
$r1 = wp_mail( 'x@example.com', 'Prova', 'Ciao', array( 'From: Altro <altro@example.com>' ) );
check( ! $r1 && array( 'smtp', 'info@example.it', 'Altro', 'smtps.aruba.it', 465, 'ssl', false, array( 'altro@example.com' ) ) === $seen && '' !== CVM\Direct\Smtp::data()['error'], 'email dalla casella, anche con un altro plugin di posta; se non parte lo dice', $seen );
ob_start(); CVM\Direct\Smtp::card(); $c = ob_get_clean();
check( ! str_contains( $c, 'zz-parola' ), 'la password della casella non si vede' );
// Prova di accesso con un server finto: deve arrivare fino alla password.
$py = tempnam( sys_get_temp_dir(), 'smtp' );
file_put_contents( $py, 'import socket
s=socket.socket(); s.setsockopt(1,2,1); s.bind(("127.0.0.1",2587)); s.listen(1); s.settimeout(15); c,_=s.accept(); f=c.makefile("rwb",0); f.write(b"220 ok\\r\\n")
for l in f:
    u=l.strip().upper()
    if u.startswith(b"EHLO"): f.write(b"250-ok\\r\\n250 AUTH LOGIN\\r\\n")
    elif u.startswith(b"AUTH"): f.write(b"334 VXNlcm5hbWU6\\r\\n"); f.readline(); f.write(b"334 UGFzc3dvcmQ6\\r\\n"); f.readline(); f.write(b"535 no\\r\\n")
    elif u.startswith(b"QUIT"): f.write(b"221 ok\\r\\n"); break
    else: f.write(b"250 ok\\r\\n")
' );
$pr = proc_open( array( 'python3', $py ), array(), $pp );
usleep( 700000 );
$try = new ReflectionMethod( CVM\Direct\Smtp::class, 'try_login' );
$err = $try->invoke( null, static function ( $m ) { $m->Host = '127.0.0.1'; $m->Port = 2587; $m->SMTPSecure = ''; $m->SMTPAutoTLS = false; } );
proc_terminate( $pr ); unlink( $py );
check( 'La casella o la password non sono giuste.' === $err, 'prova di accesso: arriva al server e capisce la password sbagliata', $err );
delete_option( 'cvm_smtp' ); CVM\Secrets::set( 'smtp_password', '' );
// Testi per chi cerca casa.
$h = Page::html( 'it', $u, false, 'casa' );
check( str_contains( $h, 'Appartamento per 4 persone nel centro storico di Volterra' ) && str_contains( $h, 'FAQPage' ) && str_contains( $h, 'VacationRental' ) && str_contains( $h, 'Casa Volterra in breve' ), 'pagina della casa: titolo, breve, domande e dati per i motori' );
$aid = wp_insert_post( array( 'post_title' => 'ZZ parcheggi', 'post_status' => 'publish', 'post_content' => '<p>Uno</p><p><strong>Titolo</strong></p><p>Due</p><p>Tre</p>' ) );
$h = Page::html( 'it', $u, false, 'articolo', $aid );
check( 1 === substr_count( $h, 'class="s-stay"' ) && preg_match( '#Due</p>\s*<aside.*</aside>\s*<p>Tre#s', $h ), 'invito dentro l\'articolo, dopo due paragrafi' );
wp_delete_post( $aid, true );
echo "\n{$p} superati, {$f} falliti\n";
exit( $f ? 1 : 0 );
