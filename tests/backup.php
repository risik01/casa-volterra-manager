<?php
/** Test della copia di sicurezza. Solo su un sito di prova. Uso: php tests/backup.php /percorso/di/wp-load.php [file.sql.gz in uscita] */
require $argv[1];
use CVM\Backup\Module;
$ok = $ko = 0;
function check( $c, $l, $x = null ) { global $ok, $ko; $c ? ++$ok : ++$ko; echo ( $c ? 'ok' : 'NOT OK' ) . " - $l" . ( $c || null === $x ? '' : ' :: ' . wp_json_encode( $x, JSON_UNESCAPED_UNICODE ) ) . "\n"; }
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
delete_option( 'cvm_backup' );
$evil = "Perché l'olio costa il 20%? \"sì\" \\ fine\n; DROP TABLE x; -- 😀 %s {\x01}";
update_option( 'cvm_prova_copia', $evil, false );
$up = wp_get_upload_dir();
wp_mkdir_p( $up['basedir'] . '/2019/03' );
file_put_contents( $up['basedir'] . '/2019/03/foto.jpg', 'originale' );
file_put_contents( $up['basedir'] . '/2019/03/foto-300x200.jpg', 'miniatura' );
Module::start();
$n = 0;
while ( ! Module::work( 1 ) && ++$n < 400 ) { wp_cache_flush(); }
$s = Module::state();
check( ! $s['run'] && $s['ok_at'] && '' === $s['error'] && 1 === count( $s['db'] ), 'copia finita a piccoli passi', array( $n, $s['error'] ) );
$p = Module::dir() . '/' . $s['db'][0]['file'];
$r = wp_remote_get( content_url( 'cvm-archivio/copie/' . $s['db'][0]['file'] ) );
check( 404 === wp_remote_retrieve_response_code( $r ) && '' === trim( wp_remote_retrieve_body( $r ) ), 'dal web non si apre', array( content_url( 'x' ), is_wp_error( $r ) ? $r->get_error_message() : wp_remote_retrieve_response_code( $r ) ) );
$raw = substr( file_get_contents( $p ), strlen( Module::GUARD ) );
$gz  = $argv[2] ?? tempnam( sys_get_temp_dir(), 'cvm' );
file_put_contents( $gz, $raw );
$h = gzopen( $gz, 'rb' ); $sql = ''; while ( ! gzeof( $h ) ) { $sql .= gzread( $h, 1 << 20 ); }
check( str_contains( $sql, '-- Fine, ' . $s['db'][0]['rows'] . ' righe' ) && str_contains( $sql, 'cvm_prova_copia' ) && str_contains( $sql, 'il 20%?' ) && ! str_contains( $sql, 'INSERT INTO `' . CVM\Checkin\Documents::table() . '`' ), 'contenuto completo, senza foto dei documenti' );
$z = new ZipArchive();
file_put_contents( $gz . '.zip', substr( file_get_contents( Module::dir() . '/' . $s['photos']['2019-03']['file'] ), strlen( Module::GUARD ) ) );
check( true === $z->open( $gz . '.zip' ) && 'originale' === $z->getFromName( '2019/03/foto.jpg' ) && false === $z->locateName( '2019/03/foto-300x200.jpg' ), 'foto originali, senza miniature' );
unlink( $gz . '.zip' );
$was = $s['photos']['2019-03']['file'];
Module::start(); $n = 0; while ( ! Module::work( 5 ) && ++$n < 100 ) { wp_cache_flush(); }
check( $was === Module::state()['photos']['2019-03']['file'] && 2 === count( Module::state()['db'] ), 'foto non cambiate: non si rifanno' );
$x = file_get_contents( $p ); $x[ (int) ( strlen( $x ) / 2 ) ] = chr( ord( $x[ (int) ( strlen( $x ) / 2 ) ] ) ^ 85 ); file_put_contents( $p, $x );
try { $bad = Module::inflate( $p ); } catch ( Throwable $e ) { $bad = ''; }
check( ! str_contains( $bad, 'Fine' ) , 'copia rovinata: se ne accorge' );
$t0 = strtotime( '2026-12-31 03:00 UTC' ); $l = array();
for ( $i = 0; $i < 60; $i++ ) { $l[] = array( 'file' => "f$i", 'at' => $t0 - $i * 86400 ); }
$k = Module::prune( $l, false );
check( 11 === count( $k ) && 'f0' === end( $k )['file'] && $k[0]['at'] > $t0 - 45 * 86400, 'sette notti e quattro settimane', count( $k ) );
wp_set_current_user( 0 );
$q = new WP_REST_Request( 'POST', '/cvm/v1/admin/backup' );
check( in_array( rest_do_request( $q )->get_status(), array( 401, 403 ), true ), 'senza accesso non si comanda' );
foreach ( Module::state()['db'] as $d ) { @unlink( Module::dir() . '/' . $d['file'] ); }
foreach ( Module::state()['photos'] as $d ) { @unlink( Module::dir() . '/' . $d['file'] ); }
unlink( $up['basedir'] . '/2019/03/foto.jpg' ); unlink( $up['basedir'] . '/2019/03/foto-300x200.jpg' );
if ( empty( $argv[2] ) ) { unlink( $gz ); delete_option( 'cvm_prova_copia' ); }
array_map( 'unlink', (array) glob( Module::dir() . '/*' ) ); @rmdir( Module::dir() );
delete_option( 'cvm_backup' );
echo "\n$ok superati, $ko falliti\n";
