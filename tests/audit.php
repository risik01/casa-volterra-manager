<?php
/** Test del controllo sito. Solo su un sito di prova. Uso: php tests/audit.php /percorso/di/wp-load.php */
require $argv[1];
use CVM\Audit\{Checks,Module,Usage,Shield};
$ok = $ko = 0;
function check( $c, $l, $x = null ) { global $ok, $ko; $c ? ++$ok : ++$ko; echo ( $c ? 'ok' : 'NOT OK' ) . " - $l" . ( $c || null === $x ? '' : ' :: ' . wp_json_encode( $x, JSON_UNESCAPED_UNICODE ) ) . "\n"; }
$H = untrailingslashit( get_option( 'home' ) );
$code = static fn( $u, $a = array() ) => (int) wp_remote_retrieve_response_code( wp_remote_request( $GLOBALS['H'] . $u, array( 'redirection' => 0 ) + $a ) );
check( 403 === $code( '/?filename=../../wp-config.php&mphb_action=download' ) && 403 === $code( '/', array( 'method' => 'POST', 'body' => array( 'mphb_action' => 'Download ', 'filename' => 'x' ) ) ) && 200 === $code( '/' ), 'falla di Hotel Booking bloccata, la home risponde' );
check( 404 === $code( '/?rest_route=/wp/v2/users' ) && 302 === $code( '/?author=1' ), 'nomi utente nascosti' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
check( ! current_user_can( 'edit_plugins' ) && current_user_can( 'activate_plugins' ) && current_user_can( 'update_plugins' ), 'codice non modificabile dalla bacheca, aggiornamenti permessi' );
$op = static fn( $mi, $mio, $ma, $mao, $un = '0' ) => array( 'min_version' => $mi, 'min_operator' => $mio, 'max_version' => $ma, 'max_operator' => $mao, 'unfixed' => $un );
check( Checks::hits( '3.8.3', $op( null, null, '4.8.5', 'lt' ) ) && ! Checks::hits( '4.8.5', $op( null, null, '4.8.5', 'lt' ) ) && Checks::hits( '1.6.9', $op( '1.6.5', 'ge', '1.6.9', 'le' ) ) && ! Checks::hits( '1.6.4', $op( '1.6.5', 'ge', '1.6.9', 'le' ) ) && ! Checks::hits( '9', $op( null, null, null, null ) ), 'versioni con e senza falla' );
$vuln = array( 'motopress-hotel-booking-lite' => array( 'operator' => $op( null, null, '4.8.5', 'lt' ), 'source' => array( array( 'id' => 'CVE-2023-5991' ) ), 'impact' => array( 'cvss3' => array( 'score' => '9.8' ) ) ) );
add_filter( 'pre_http_request', static function ( $p, $a, $u ) use ( $vuln ) {
	if ( str_contains( $u, 'wpvulnerability.net' ) ) {
		$s = basename( rtrim( $u, '/' ) );
		return str_contains( $u, 'theme/' ) ? new WP_Error( 'x', 'giù' ) : array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'cookies' => array(), 'body' => wp_json_encode( array( 'data' => array( 'closed' => '0', 'vulnerability' => isset( $vuln[ $s ] ) ? array( $vuln[ $s ] ) : null ) ) ) );
	}
	if ( str_contains( $u, 'api.wordpress.org/core/checksums' ) ) {
		$c = array();
		foreach ( array( 'wp-login.php', 'wp-includes/post.php' ) as $f ) {
			$c[ $f ] = md5_file( ABSPATH . $f );
		}
		$c['wp-cron.php'] = 'diverso';
		return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'cookies' => array(), 'body' => wp_json_encode( array( 'checksums' => $c ) ) );
	}
	return $p;
}, 10, 3 );
$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%cvm_vuln_%'" );
delete_option( 'cvm_audit' );
wp_cache_flush();
$d = WP_PLUGIN_DIR . '/motopress-hotel-booking';
wp_mkdir_p( $d );
file_put_contents( "$d/motopress-hotel-booking.php", "<?php\n/* Plugin Name: Hotel Prova\nVersion: 3.8.3 */\nadd_shortcode( 'hotel_prova', 'hotel_prova_cb' ); function hotel_prova_cb() { return ''; }" );
wp_cache_delete( 'plugins', 'plugins' );
$k = array_column( Checks::run( 'known' ), null, 'id' );
check( isset( $k['v-motopress-hotel-booking'] ) && 'warn' === $k['v-motopress-hotel-booking']['level'] && str_contains( $k['v-motopress-hotel-booking']['text'], 'CVE-2023-5991 (gravità 9.8), corretta dalla 4.8.5' ) && isset( $k['v-miss'] ), 'falla trovata anche col nome della versione gratuita; temi non raggiunti segnalati', $k );
$up = wp_get_upload_dir()['basedir'];
wp_mkdir_p( "$up/zz" );
file_put_contents( "$up/zz/index.php", "<?php\n// Silence is golden." );
file_put_contents( "$up/zz/cattivo.php", '<?php echo 1;' );
file_put_contents( ABSPATH . 'copia.sql', 'x' );
$f = array_column( Checks::run( 'files' ), null, 'id' );
check( 'bad' === $f['core-mod']['level'] && str_contains( $f['core-mod']['text'], 'wp-cron.php' ) && isset( $f['core-new'] ) && str_contains( $f['up-php']['text'], 'cattivo.php' ) && ! str_contains( $f['up-php']['text'], 'index.php' ) && str_contains( $f['left']['text'], 'copia.sql' ), 'file modificati, estranei, eseguibili e copie dimenticate', $f );
unlink( "$up/zz/index.php" ); unlink( "$up/zz/cattivo.php" ); rmdir( "$up/zz" ); unlink( ABSPATH . 'copia.sql' );
$a = array_column( Checks::run( 'access' ), null, 'id' );
$u = wp_insert_user( array( 'user_login' => 'intruso' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
$b = array_column( Checks::run( 'access' ), null, 'id' );
check( 'bad' !== $a['admins']['level'] && 'bad' === $b['admins']['level'] && 'ok' === $a['users']['level'], 'nuovo amministratore segnalato', array( $a['admins'], $b['admins'] ) );
$mails = array();
add_filter( 'pre_wp_mail', static function ( $n, $m ) use ( &$mails ) { $mails[] = $m; return true; }, 10, 2 );
Module::save( array( 'version' => '0', 'queue' => array( 'access' ), 'steps' => array() ) );
Module::tick();
check( isset( Module::state()['steps']['pages'] ) && array( 'access' ) === Module::state()['queue'] && CVM_VERSION === Module::state()['version'], 'dopo un aggiornamento ricontrolla subito le pagine' );
$mails = array();
Module::save( array( 'queue' => array( 'access' ), 'steps' => array() ) );
Module::tick();
$n1 = count( $mails );
Module::save( array( 'queue' => array( 'access' ) ) );
Module::tick();
Module::tick();
check( 1 === $n1 && 1 === count( $mails ) && ! Module::state()['queue'], 'avviso una volta sola per lo stesso problema', array( $n1, count( $mails ) ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $u );
$was = get_option( CVM\Audit\Shield::FATAL );
$me  = basename( CVM_DIR );
$dir = (int) filemtime( WP_PLUGIN_DIR . '/' . $me );
$e   = static fn( $who, $at ) => array( 'at' => $at, 'who' => $who, 'text' => 'prova', 'where' => 'x.php:1', 'n' => 1 );
$slv = static fn( $x ) => CVM\Audit\Shield::solved( $x );
check( $slv( $e( 'plugin-tolto', time() ) ) && $slv( $e( $me, $dir - 60 ) ) && ! $slv( $e( $me, $dir + 60 ) ) && ! $slv( $e( '', time() ) ), 'errori vecchi: spariscono se il plugin è tolto o aggiornato, restano se si ripetono' );
update_option( CVM\Audit\Shield::FATAL, array( 'a' => $e( 'plugin-tolto', time() ), 'b' => $e( $me, $dir - 60 ) ), false );
check( 'ok' === array_column( Checks::run( 'pages' ), 'level', 'id' )['fatal'], 'solo errori risolti: niente da sistemare' );
$was ? update_option( CVM\Audit\Shield::FATAL, $was, false ) : delete_option( CVM\Audit\Shield::FATAL );
$p = array_column( Checks::run( 'pages' ), null, 'id' );
check( isset( $p['pages'], $p['fatal'], $p['cron'] ) && array_key_exists( 'links', array_column( Checks::run( 'links' ), null, 'id' ) ), 'pagine e collegamenti provati', $p );
include_once "$d/motopress-hotel-booking.php";
$id = wp_insert_post( array( 'post_title' => 'Pagina con prenotazione', 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => 'a [hotel_prova id="1"] b' ) );
$id2 = wp_insert_post( array( 'post_title' => 'Bozza', 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => '[hotel_prova]' ) );
$m = Usage::map();
check( array( 'Pagina con prenotazione' ) === ( $m['motopress-hotel-booking'] ?? null ), 'uso dei plugin nelle pagine pubblicate', $m );
wp_delete_post( $id, true ); wp_delete_post( $id2, true );
unlink( "$d/motopress-hotel-booking.php" ); rmdir( $d );
check( 'x' === Shield::owner( '/a/wp-content/plugins/x/b/c.php' ) && '' === Shield::owner( '/a/wp-includes/x.php' ), 'da dove arriva un errore' );
ob_start(); CVM\Admin\AuditPage::render(); $h = ob_get_clean();
check( str_contains( $h, 'Controlla adesso' ) && str_contains( $h, 'Accessi e impostazioni' ), 'pagina' );
file_put_contents( WP_CONTENT_DIR . '/debug.log', "[x] errore di prova segreto\n" );
$done = Shield::close_log();
$r = wp_remote_get( content_url( 'cvm-errori.php' ) );
check( $done && ! is_file( WP_CONTENT_DIR . '/debug.log' ) && str_contains( (string) file_get_contents( WP_CONTENT_DIR . '/cvm-errori.php' ), 'segreto' ) && '' === trim( wp_remote_retrieve_body( $r ) ), 'registro errori spostato dove il web non lo legge', wp_remote_retrieve_body( $r ) );
unlink( WP_CONTENT_DIR . '/cvm-errori.php' );
$rm = $GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->posts, array( 'post_title' => 'Appartamento prova', 'post_name' => 'app-prova', 'post_content' => 'Testo appartamento', 'post_status' => 'publish', 'post_type' => 'mphb_room_type', 'post_date' => '2026-01-01 00:00:00', 'post_date_gmt' => '2026-01-01 00:00:00', 'post_modified' => '2026-01-01 00:00:00', 'post_modified_gmt' => '2026-01-01 00:00:00', 'post_excerpt' => '', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
$rid = (int) $GLOBALS['wpdb']->insert_id;
$code( '/' );
$r = wp_remote_get( $H . '/accommodation/app-prova/' );
check( 200 === wp_remote_retrieve_response_code( $r ) && str_contains( wp_remote_retrieve_body( $r ), 'Testo appartamento' ), 'pagina dell\'appartamento senza Hotel Booking', wp_remote_retrieve_response_code( $r ) );
$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $rid ) );
delete_option( 'cvm_old_room' );
check( 403 === $code( '/xmlrpc.php', array( 'method' => 'POST', 'body' => '<x/>' ) ), 'XML-RPC chiuso' );
use CVM\Audit\Shelf;
$d = WP_PLUGIN_DIR . '/prova-spento';
wp_mkdir_p( "$d/vuota" ); wp_mkdir_p( "$d/dentro" );
file_put_contents( "$d/prova-spento.php", "<?php\n/* Plugin Name: Prova Spento\nVersion: 1.0 */" );
file_put_contents( "$d/uninstall.php", "<?php update_option( 'cvm_disinstallato', 1 );" );
file_put_contents( "$d/dentro/dati.bin", $bin = random_bytes( 300000 ) . '<?php echo 1; ?> <?= 2' );
wp_cache_delete( 'plugins', 'plugins' );
chmod( "$d/dentro", 0 );
$r = Shelf::away( 'plugin', 'prova-spento' );
$id = (string) array_key_last( Shelf::all() );
$web = wp_remote_get( content_url( "cvm-archivio/$id.php" ) );
check( true === $r && ! file_exists( $d ) && ! get_option( 'cvm_disinstallato' ) && str_starts_with( $id, 'plugin-prova-spento-' ) && '' === trim( wp_remote_retrieve_body( $web ) ) && 404 === wp_remote_retrieve_response_code( $web ), 'plugin tolto senza disinstallarlo, copia chiusa al web', array( $r, $id, strlen( wp_remote_retrieve_body( $web ) ) ) );
check( 2 === count( array_filter( scandir( Shelf::dir() ), static fn( $f ) => ! in_array( $f, array( '.', '..', 'copie' ), true ) ) ), 'nessun resto nella cartella delle copie', scandir( Shelf::dir() ) );
$r = Shelf::back( $id );
check( true === $r && file_get_contents( "$d/dentro/dati.bin" ) === $bin && is_dir( "$d/vuota" ) && ! Shelf::all(), 'plugin rimesso identico', $r );
activate_plugin( 'prova-spento/prova-spento.php' );
check( is_wp_error( Shelf::away( 'plugin', 'prova-spento' ) ) && is_wp_error( Shelf::away( 'plugin', CVM_SLUG ) ) && is_wp_error( Shelf::away( 'plugin', '../uploads' ) ) && is_wp_error( Shelf::away( 'file', 'wp-config.php' ) ) && is_wp_error( Shelf::away( 'file', '../x.zip' ) ) && is_dir( $d ), 'non toglie plugin accesi, se stesso o altri file' );
deactivate_plugins( 'prova-spento/prova-spento.php' );
file_put_contents( ABSPATH . 'vecchio.zip', $bin );
$r = Shelf::away( 'file', 'vecchio.zip' ); $no = ! file_exists( ABSPATH . 'vecchio.zip' ); $id = (string) array_key_last( Shelf::all() );
ob_start(); CVM\Admin\AuditPage::render(); $h = ob_get_clean();
check( true === $r && $no && str_contains( $h, 'Rimetti' ) && str_contains( $h, 'via:plugin/prova-spento' ) && true === Shelf::back( $id ) && file_get_contents( ABSPATH . 'vecchio.zip' ) === $bin, 'file della cartella principale tolto e rimesso', $r );
unlink( ABSPATH . 'vecchio.zip' );
foreach ( array( 'prova-spento.php', 'uninstall.php', 'dentro/dati.bin' ) as $f ) { unlink( "$d/$f" ); }
rmdir( "$d/dentro" ); rmdir( "$d/vuota" ); rmdir( $d ); unlink( Shelf::dir() . '/index.php' ); array_map( 'unlink', (array) glob( Shelf::dir() . '/copie/*' ) ); @rmdir( Shelf::dir() . '/copie' ); @rmdir( Shelf::dir() ); delete_option( 'cvm_shelf' );
delete_option( 'cvm_audit' );
// Resti con la barra rovesciata nel nome, senza plugin dentro.
$bs = WP_PLUGIN_DIR . '/prova-resti_err';
@mkdir( $bs );
file_put_contents( $bs . '/assets\\admin.css', 'x' );
file_put_contents( $bs . '/.vscode\\s.json', '{}' );
file_put_contents( $bs . '/dentro\\dentro.php', "<?php\n/*\nPlugin Name: Resto di prova\nVersion: 1.0\n*/" );
wp_clean_plugins_cache( false );
$idle = array_keys( CVM\Audit\Shelf::idle() );
check( in_array( 'prova-resti_err', $idle, true ) && ! array_filter( $idle, static fn( $x ) => str_contains( $x, '/' ) ), 'un resto con un plugin dentro compare una volta sola', $idle );
file_put_contents( ABSPATH . 'ver.php', '<?php phpinfo(); ?>' );
check( in_array( 'ver.php', CVM\Audit\Shelf::strays(), true ) && ! in_array( 'index.php', CVM\Audit\Shelf::strays(), true ), 'phpinfo pubblico si può togliere' );
unlink( ABSPATH . 'ver.php' );
$r  = CVM\Audit\Shelf::away( 'plugin', 'prova-resti_err' );
$no = ! file_exists( $bs );
$k  = (string) array_key_last( CVM\Audit\Shelf::all() );
$r2 = $no ? CVM\Audit\Shelf::back( $k ) : null;
$in = array();
if ( is_dir( $bs ) ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $bs, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $x ) {
		$in[] = substr( $x->getPathname(), strlen( $bs ) + 1 );
		$x->isDir() ? rmdir( $x->getPathname() ) : unlink( $x->getPathname() );
	}
	rmdir( $bs );
}
check( true === $r && $no && true === $r2, 'cartella senza plugin e con nomi strani: tolta e rimessa', array( $r, $r2, $in ) );
echo "\n$ok superati, $ko falliti\n";
