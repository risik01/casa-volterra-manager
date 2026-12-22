<?php
/** Test dell'anteprima del sito. Solo su un sito di prova. Uso: php tests/site.php /percorso/di/wp-load.php */
if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( 2 );
}
$_SERVER['HTTP_HOST']   = 'localhost:8088';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1];
use CVM\Settings;
use CVM\Site\{Content, Module, Page};
$p = $f = 0;
function check( bool $c, string $n, $d = null ): void {
	++$GLOBALS[ $c ? 'p' : 'f' ];
	echo ( $c ? 'ok - ' : 'NOT OK - ' ) . $n . ( $c || null === $d ? '' : ' :: ' . wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) . "\n";
}
delete_option( Content::OPTION );
Settings::update( array( 'modules' => array( 'site' => true, 'direct' => true ), 'property' => array( 'address' => 'Vicolo Chinzica 28, 56048 Volterra (PI)', 'cin' => 'IT000', 'checkin_time' => '15:00', 'checkout_time' => '11:00' ), 'checkin' => array( 'tax_enabled' => true, 'tax_rate' => 2, 'tax_max_nights' => 5, 'tax_child_age' => 12 ), 'direct' => array( 'late_refund_pct' => 0, 'free_cancel_days' => 30, 'custom_css' => '' ) ) );
$u  = array( Module::class, 'preview_url' );
$it = Page::html( 'it', $u, true );
$en = Page::html( 'en', $u, true );
check( str_contains( $it, 'noindex' ) && str_contains( $it, 'la vedi solo tu' ) && ! str_contains( Page::html( 'it', $u, false ), 'la vedi solo tu' ), 'anteprima dichiarata e fuori da Google' );
check( str_contains( $it, 'Si entra dalle 15:00 e si esce entro le 11:00' ) && str_contains( $it, '2 € a persona a notte, per le prime 5 notti' ) && str_contains( $it, 'Sotto i 12 anni' ) && str_contains( $it, 'Dopo non c&#039;è rimborso' ), 'regole prese dalle impostazioni' );
check( str_contains( $en, '€2 per person per night' ) && ! preg_match( '/>[^<]*(Prenota|Domande|Camera principale)[^<]*</', $en ), 'inglese senza resti in italiano' );
preg_match( '#application/ld\+json">(.*?)</script>#s', $it, $m );
$ld = json_decode( $m[1] ?? '', true );
check( 'Vicolo Chinzica 28' === ( $ld['address']['streetAddress'] ?? '' ) && '56048' === $ld['address']['postalCode'] && 'IT000' === $ld['identifier'], 'dati per Google con l\'indirizzo della casa', $ld );
preg_match_all( '#(?:src|href)="(https?://[^"]+)"#', $it, $m );
$ext = array_filter( $m[1], static fn( $x ) => ! str_starts_with( $x, home_url() ) && ! preg_match( '#google\.com/maps|wa\.me|x\.it|esempio\.it#', $x ) );
check( ! $ext, 'nessun file caricato da altri siti', array_values( $ext ) );
Content::save( array( 'text' => array( 'it' => array( 'hero' => '<b>Ciao</b> <script>x</script>', 'lead' => Content::fields()['lead'][1] ) ) ) );
check( 'Ciao' === Content::text( 'hero', 'it' ) && ! isset( Content::data()['text']['it']['lead'] ) && Content::fields()['hero'][2] === Content::text( 'hero', 'en' ), 'testi modificabili, salvati solo se diversi', Content::data() );
Content::save( array() );
check( Content::fields()['hero'][1] === Content::text( 'hero', 'it' ) && Content::photos( 'cucina' ), 'campo vuoto: torna il testo di partenza, e le foto restano' );
$r = wp_remote_get( home_url( '/?cvm_site=it' ), array( 'redirection' => 0 ) );
check( 302 === (int) wp_remote_retrieve_response_code( $r ), 'chi non gestisce non vede l\'anteprima' );
$r = wp_remote_get( home_url( '/' ) );
check( ! str_contains( wp_remote_retrieve_body( $r ), 'assets/site/site.css' ), 'il sito pubblico non cambia' );
echo "\n{$p} superati, {$f} falliti\n";
exit( $f ? 1 : 0 );
