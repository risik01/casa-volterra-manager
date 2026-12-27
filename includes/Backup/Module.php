<?php
namespace CVM\Backup;

use CVM\Checkin\Documents;
use CVM\Direct\Mailer;
use CVM\Installer;
use CVM\Log;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * Copia di sicurezza del sito. Database ogni notte, foto quando cambiano. Lavora a piccoli passi, così nessuna
 * richiesta dura troppo. I file stanno in una cartella che dal web non si apre e si scaricano solo da qui.
 */
final class Module {

	private const OPTION = 'cvm_backup';
	private const LOCK   = 'cvm_backup_lock';
	public const GUARD   = "<?php http_response_code( 404 ); exit; __halt_compiler();";
	/** Registri che si riempiono da soli: si salva la tabella, non le righe. */
	private const LOGS   = '/(actionscheduler_(actions|logs|claims|groups)|redirection_(logs|404)|rank_math_analytics_|litespeed_|wpforms_logs|jetpack_sync_queue|statistics_)/';

	public static function init(): void {
		add_action( 'cvm_tick', array( self::class, 'tick' ), 99 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'admin_post_cvm_backup', array( self::class, 'download' ) );
	}

	public static function dir(): string {
		return WP_CONTENT_DIR . '/cvm-archivio/copie';
	}

	/** @return array<string,mixed> */
	public static function state(): array {
		$s = get_option( self::OPTION, array() );
		return ( is_array( $s ) ? $s : array() ) + array( 'run' => null, 'db' => array(), 'photos' => array(), 'ok_at' => 0, 'error' => '', 'got_at' => 0, 'told' => 0 );
	}

	/** @param array<string,mixed> $x */
	private static function save( array $x ): void {
		wp_cache_delete( self::OPTION, 'options' );
		update_option( self::OPTION, $x + self::state(), false );
	}

	private static function lock(): bool {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s", self::LOCK, (string) ( time() - 180 ) ) );
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return add_option( self::LOCK, (string) time(), '', false );
	}

	/** Ogni notte dopo le 3, o alla prima occasione. */
	public static function tick(): void {
		$s = self::state();
		if ( ! $s['run'] && (int) wp_date( 'G' ) >= 3 && ( ! $s['ok_at'] || wp_date( 'Ymd', $s['ok_at'] ) !== wp_date( 'Ymd' ) ) && ( ! $s['error'] || time() - (int) ( $s['error_at'] ?? 0 ) > 4 * HOUR_IN_SECONDS ) ) {
			self::start();
		}
		if ( self::state()['run'] ) {
			self::work( 18 );
		}
		self::remind();
	}

	private static function remind(): void {
		$s = self::state();
		$n = '';
		if ( $s['ok_at'] && time() - $s['ok_at'] > 3 * DAY_IN_SECONDS ) {
			$n = 'La copia di sicurezza non riesce da ' . (int) floor( ( time() - $s['ok_at'] ) / DAY_IN_SECONDS ) . ' giorni';
		} elseif ( $s['ok_at'] && $s['db'] && time() - max( (int) $s['got_at'], (int) reset( $s['db'] )['at'] ) > 35 * DAY_IN_SECONDS ) {
			$n = 'Scarica la copia di sicurezza sul computer';
		}
		if ( '' !== $n && time() - (int) $s['told'] > 7 * DAY_IN_SECONDS ) {
			self::save( array( 'told' => time() ) );
			Mailer::notice( $n, array_filter( array( $s['error'] ? 'Ultimo errore: ' . $s['error'] : 'La copia sul server aiuta in caso di errore, non se si perde il server.', admin_url( 'admin.php?page=cvm-backup' ) ) ) );
		}
	}

	public static function start(): void {
		global $wpdb;
		$all = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$d   = self::dir();
		if ( ! $all || ! wp_mkdir_p( $d ) ) {
			self::fail( 'La cartella delle copie non è scrivibile.' );
			return;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions
		foreach ( array( dirname( $d ), $d ) as $x ) {
			if ( ! is_file( "$x/index.php" ) ) {
				file_put_contents( "$x/index.php", "<?php\n" );
			}
		}
		foreach ( (array) glob( $d . '/tmp-*' ) as $f ) {
			unlink( $f );
		}
		$name = 'tmp-db-' . wp_date( 'Ymd-Hi' ) . '-' . strtolower( wp_generate_password( 20, false ) ) . '.php';
		file_put_contents( "$d/$name", self::GUARD . gzencode( "-- Casa Volterra, copia del " . wp_date( 'j F Y, H:i' ) . "\n-- " . home_url() . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET TIME_ZONE = '+00:00';\n\n" ) );
		// phpcs:enable
		self::save( array( 'run' => array( 'at' => time(), 'file' => $name, 'tables' => array_values( $all ), 'n' => count( $all ), 'last' => null, 'off' => 0, 'rows' => 0, 'photos' => null ) ) );
	}

	private static function fail( string $m ): void {
		$r = self::state()['run'];
		if ( $r && is_file( self::dir() . '/' . $r['file'] ) ) {
			wp_delete_file( self::dir() . '/' . $r['file'] );
		}
		self::save( array( 'run' => null, 'error' => $m, 'error_at' => time() ) );
		Log::error( 'admin', 'Copia di sicurezza non riuscita: ' . $m );
	}

	/** Un pezzo di lavoro. @return bool finito */
	public static function work( int $seconds ): bool {
		if ( ! self::lock() ) {
			return false;
		}
		$end = microtime( true ) + $seconds;
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $seconds + 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		ignore_user_abort( true );
		try {
			do {
				wp_cache_delete( self::OPTION, 'options' );
				$r = self::state()['run'];
				if ( ! $r ) {
					break;
				}
				if ( time() - $r['at'] > 6 * HOUR_IN_SECONDS ) {
					throw new \RuntimeException( 'ci ha messo troppo tempo.' );
				}
				if ( $r['tables'] ) {
					$r = self::table( $r, $end );
				} elseif ( null === $r['photos'] ) {
					self::close_db( $r );
					$r['photos'] = array_keys( self::groups() );
				} elseif ( $r['photos'] ) {
					self::photos( (string) array_shift( $r['photos'] ) );
				} else {
					self::save( array( 'run' => null, 'ok_at' => time(), 'error' => '' ) );
					Log::info( 'admin', 'Copia di sicurezza fatta' );
					break;
				}
				self::save( array( 'run' => $r ) );
			} while ( microtime( true ) < $end );
		} catch ( \Throwable $e ) {
			self::fail( $e->getMessage() );
		}
		delete_option( self::LOCK );
		return ! self::state()['run'];
	}

	/* ---------- Database ---------- */

	/** @param array<string,mixed> $r @return array<string,mixed> */
	private static function table( array $r, float $end ): array {
		global $wpdb;
		$t    = $r['tables'][0];
		$q    = '`' . str_replace( '`', '``', $t ) . '`';
		$cols = (array) $wpdb->get_results( "SHOW COLUMNS FROM {$q}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = '';
		if ( null === $r['last'] && 0 === $r['off'] ) {
			$c = $wpdb->get_row( "SHOW CREATE TABLE {$q}", ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( empty( $c[1] ) || ! $cols ) {
				throw new \RuntimeException( "non riesco a leggere la tabella {$t}." );
			}
			$out = "\nDROP TABLE IF EXISTS {$q};\n{$c[1]};\n\n";
		}
		$pk   = array_values( array_filter( $cols, static fn( $c ) => 'PRI' === $c['Key'] ) );
		$sort = $pk ? ' ORDER BY ' . implode( ', ', array_map( static fn( $c ) => '`' . $c['Field'] . '`', $pk ) ) : '';
		$pk   = 1 === count( $pk ) && preg_match( '/int/i', $pk[0]['Type'] ) ? $pk[0]['Field'] : '';
		$kind = array();
		foreach ( $cols as $c ) {
			$kind[ $c['Field'] ] = preg_match( '/blob|binary/i', $c['Type'] ) ? 'hex' : ( preg_match( '/^(tiny|small|medium|big)?int|^(decimal|float|double|bit)/i', $c['Type'] ) ? 'num' : 'text' );
		}
		$n    = 250;
		// Le foto dei documenti restano fuori: vanno cancellate pochi giorni dopo la partenza, e una copia le terrebbe in vita.
		$done = preg_match( self::LOGS, $t ) || Documents::table() === $t;
		$size = 0;
		while ( ! $done && $size < 4 * MB_IN_BYTES && microtime( true ) < $end + 5 ) {
			// phpcs:disable WordPress.DB.PreparedSQL
			$rows = '' !== $pk
				? $wpdb->get_results( "SELECT * FROM {$q}" . ( null === $r['last'] ? '' : " WHERE `{$pk}` > " . preg_replace( '/[^0-9-]/', '', (string) $r['last'] ) ) . " ORDER BY `{$pk}` LIMIT {$n}", ARRAY_A )
				: $wpdb->get_results( "SELECT * FROM {$q}{$sort} LIMIT " . (int) $r['off'] . ", {$n}", ARRAY_A );
			// phpcs:enable
			if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
				throw new \RuntimeException( "errore leggendo {$t}." );
			}
			$sql = array();
			foreach ( $rows as $row ) {
				$v = array();
				foreach ( $row as $k => $x ) {
					if ( null === $x ) {
						$v[] = 'NULL';
					} elseif ( 'num' === $kind[ $k ] && is_numeric( $x ) ) {
						$v[] = $x;
					} elseif ( 'hex' === $kind[ $k ] ) {
						$v[] = '' === $x ? "''" : '0x' . bin2hex( $x );
					} else {
						$v[] = "'" . $wpdb->remove_placeholder_escape( $wpdb->_real_escape( $x ) ) . "'";
					}
				}
				$sql[] = '(' . implode( ',', $v ) . ')';
			}
			foreach ( array_chunk( $sql, 50 ) as $part ) {
				$x     = "INSERT INTO {$q} VALUES\n" . implode( ",\n", $part ) . ";\n";
				$out  .= $x;
				$size += strlen( $x );
			}
			$r['rows'] += count( $rows );
			$r['off']  += count( $rows );
			if ( $rows && '' !== $pk ) {
				$r['last'] = end( $rows )[ $pk ];
			}
			$done = count( $rows ) < $n;
			$wpdb->flush();
		}
		if ( $done ) {
			array_shift( $r['tables'] );
			$r['last'] = null;
			$r['off']  = 0;
		}
		self::append( $r['file'], $out );
		return $r;
	}

	private static function append( string $file, string $text ): void {
		if ( '' === $text ) {
			return;
		}
		$z = (string) gzencode( $text, 6 );
		if ( strlen( $z ) !== file_put_contents( self::dir() . '/' . $file, $z, FILE_APPEND ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			throw new \RuntimeException( 'spazio finito sul server.' );
		}
	}

	/** @param array<string,mixed> $r */
	private static function close_db( array $r ): void {
		self::append( $r['file'], "\nSET FOREIGN_KEY_CHECKS = 1;\n-- Fine, {$r['rows']} righe\n" );
		$tail = self::inflate( self::dir() . '/' . $r['file'] );
		if ( ! str_contains( $tail, "-- Fine, {$r['rows']} righe" ) ) {
			throw new \RuntimeException( 'la copia del database è incompleta.' );
		}
		$name = substr( $r['file'], 4 );
		rename( self::dir() . '/' . $r['file'], self::dir() . '/' . $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$db   = self::state()['db'];
		$db[] = array( 'file' => $name, 'at' => $r['at'], 'size' => (int) filesize( self::dir() . '/' . $name ), 'rows' => $r['rows'], 'tables' => $r['n'] );
		self::save( array( 'db' => self::prune( $db ) ) );
	}

	/** Le ultime 7 notti, poi una a settimana per altre 4. @param array<int,array<string,mixed>> $db @return array<int,array<string,mixed>> */
	public static function prune( array $db, bool $files = true ): array {
		usort( $db, static fn( $a, $b ) => $a['at'] <=> $b['at'] );
		$new  = array_slice( $db, -7 );
		$old  = array_slice( $db, 0, -7 );
		$week = array();
		foreach ( $old as $x ) {
			$week[ wp_date( 'oW', $x['at'] ) ] = $x;
		}
		$keep = array_merge( array_slice( array_values( $week ), -4 ), $new );
		foreach ( $files ? $db : array() as $x ) {
			if ( ! in_array( $x['file'], array_column( $keep, 'file' ), true ) ) {
				wp_delete_file( self::dir() . '/' . $x['file'] );
			}
		}
		return $keep;
	}

	/** Rilegge tutta la copia, controllando ogni blocco. Restituisce la fine del testo. */
	public static function inflate( string $path ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$f = fopen( $path, 'rb' );
		fseek( $f, strlen( self::GUARD ) );
		$buf  = '';
		$tail = '';
		$c    = null;
		while ( true ) {
			if ( '' === $buf ) {
				$buf = (string) fread( $f, 262144 );
				if ( '' === $buf ) {
					break;
				}
			}
			if ( null === $c ) {
				$c    = inflate_init( ZLIB_ENCODING_GZIP );
				$read = 0;
			}
			$x = @inflate_add( $c, $buf ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $x ) {
				fclose( $f );
				throw new \RuntimeException( 'la copia del database è rovinata.' );
			}
			$tail = substr( $tail . substr( $x, -300 ), -300 );
			$used = inflate_get_read_len( $c ) - $read;
			$read = inflate_get_read_len( $c );
			if ( ZLIB_STREAM_END === inflate_get_status( $c ) ) {
				$buf = (string) substr( $buf, $used );
				$c   = null;
			} else {
				$buf = '';
			}
		}
		fclose( $f );
		// phpcs:enable
		return null === $c ? $tail : '';
	}

	/* ---------- Foto ---------- */

	/** Gruppi di file caricati, per anno e mese, senza le miniature che WordPress rifà da solo. @return array<string,array<int,string>> */
	private static function groups(): array {
		$base = wp_get_upload_dir()['basedir'];
		$out  = array();
		$skip = '#^(elementor/(css|thumbs|tmp)|cache|litespeed|complianz/tmp|cvm-|wpcode|rank-math)#';
		if ( ! is_dir( $base ) ) {
			return $out;
		}
		$i = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $i as $f ) {
			$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) + 1 ) );
			if ( ! $f->isFile() || $f->isLink() || ! $f->isReadable() || preg_match( $skip, $rel ) || preg_match( '/^(.+)-\d+x\d+(\.\w+)(\.webp)?$/', $f->getPathname(), $m ) && ( is_file( $m[1] . $m[2] ) || is_file( $m[1] . '-scaled' . $m[2] ) ) ) {
				continue;
			}
			$out[ preg_match( '#^(\d{4})/(\d\d)/#', $rel, $m ) ? "{$m[1]}-{$m[2]}" : 'altro' ][] = $rel;
		}
		ksort( $out );
		return $out;
	}

	private static function photos( string $group ): void {
		$base = wp_get_upload_dir()['basedir'];
		$list = self::groups()[ $group ] ?? array();
		if ( ! $list || ! class_exists( \ZipArchive::class ) ) {
			return;
		}
		sort( $list );
		$sig  = md5( implode( '|', array_map( static fn( $r ) => $r . filesize( "$base/$r" ) . filemtime( "$base/$r" ), $list ) ) );
		$all  = self::state()['photos'];
		$have = $all[ $group ] ?? null;
		if ( $have && $have['sig'] === $sig && is_file( self::dir() . '/' . $have['file'] ) ) {
			return;
		}
		$rand = strtolower( wp_generate_password( 20, false ) );
		$tmp  = self::dir() . "/tmp-{$rand}.php";
		$name = "foto-{$group}-{$rand}.php";
		$z    = new \ZipArchive();
		$ok   = true === $z->open( $tmp, \ZipArchive::CREATE );
		foreach ( $ok ? $list : array() as $r ) {
			$ok = $ok && $z->addFile( "$base/$r", $r ) && $z->setCompressionName( $r, \ZipArchive::CM_STORE ); // Sono già compresse.
		}
		$ok = $ok && $z->close();
		$c  = new \ZipArchive();
		$ok = $ok && true === $c->open( $tmp, \ZipArchive::CHECKCONS ) && count( $list ) === $c->numFiles; // phpcs:ignore WordPress.NamingConventions
		// phpcs:disable WordPress.WP.AlternativeFunctions
		$a  = $ok ? fopen( $tmp, 'rb' ) : false;
		$b  = $a ? fopen( self::dir() . '/' . $name, 'xb' ) : false;
		$ok = $b && fwrite( $b, self::GUARD ) && stream_copy_to_stream( $a, $b ) === filesize( $tmp ) && fclose( $b );
		if ( is_file( $tmp ) ) {
			unlink( $tmp );
		}
		// phpcs:enable
		if ( ! $ok ) {
			wp_delete_file( self::dir() . '/' . $name );
			throw new \RuntimeException( "foto di {$group} non copiate: forse manca spazio." );
		}
		if ( $have ) {
			wp_delete_file( self::dir() . '/' . $have['file'] );
		}
		$all[ $group ] = array( 'file' => $name, 'sig' => $sig, 'n' => count( $list ), 'size' => (int) filesize( self::dir() . '/' . $name ), 'at' => time() );
		ksort( $all );
		self::save( array( 'photos' => $all ) );
	}

	/* ---------- Comandi e download ---------- */

	private static function can(): bool {
		return current_user_can( Installer::CAP_MANAGE ) && current_user_can( 'manage_options' );
	}

	public static function routes(): void {
		register_rest_route( 'cvm/v1', '/admin/backup', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => self::can() ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $r ) {
		if ( 'start' === $r->get_param( 'do' ) && ! self::state()['run'] ) {
			self::start();
		}
		$done = self::work( 15 );
		$s    = self::state();
		if ( $done && $s['error'] ) {
			return new \WP_Error( 'cvm_error', 'Copia non riuscita: ' . $s['error'], array( 'status' => 500 ) );
		}
		return new \WP_REST_Response( array( 'ok' => true, 'done' => $done, 'text' => self::progress() ) );
	}

	public static function progress(): string {
		$r = self::state()['run'];
		if ( ! $r ) {
			return 'Fatta.';
		}
		return $r['tables'] ? 'Database: ' . ( $r['n'] - count( $r['tables'] ) ) . ' tabelle su ' . $r['n'] . '…' : 'Foto: ' . ( null === $r['photos'] ? '' : 'mancano ' . count( $r['photos'] ) . ' cartelle' ) . '…';
	}

	private static function readme(): string {
		return "Copia di sicurezza di " . home_url() . " del " . wp_date( 'j F Y, H:i' ) . "\r\n\r\n"
			. "database.sql.gz: tutto il database. Si importa da phpMyAdmin, scheda Importa, in un database vuoto o al posto di quello attuale.\r\n"
			. "foto-ANNO-MESE.zip: i file caricati. Si aprono dentro wp-content/uploads, tenendo le cartelle.\r\n"
			. "WordPress e i plugin si riscaricano: non sono qui dentro. Casa Volterra Manager: github.com/risik01/casa-volterra-manager\r\n\r\n"
			. "Per rileggere documenti degli ospiti, ricevute e chiavi salvate serve anche il file \"chiave di ripristino\", che si scarica a parte.\r\n"
			. "Questo archivio contiene dati personali degli ospiti: tienilo in un posto protetto.\r\n";
	}

	/** Intestazione tar: un solo file scaricato in un colpo, senza doverlo prima costruire sul server. */
	private static function tar( string $name, int $size ): string {
		$h = str_pad( $name, 100, "\0" ) . "0000644\0" . "0000000\0" . "0000000\0" . sprintf( "%011o\0", $size ) . sprintf( "%011o\0", time() ) . '        ' . '0' . str_repeat( "\0", 100 ) . "ustar\0" . '00' . str_repeat( "\0", 247 );
		return substr_replace( $h, sprintf( "%06o\0 ", array_sum( array_map( 'ord', str_split( $h ) ) ) ), 148, 8 );
	}

	public static function download(): void {
		if ( ! self::can() ) {
			wp_die( 'Non autorizzato.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'cvm_backup' );
		$what = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : '';
		$s    = self::state();
		if ( 'chiave' === $what ) {
			if ( ! Vault::open() ) {
				wp_die( 'Prima apri l\'archivio protetto con il codice dell\'app authenticator: Adempimenti → Ricevute. Poi torna qui.', '', array( 'response' => 403, 'back_link' => true ) );
			}
			$t = "Chiave di ripristino di " . home_url() . "\r\nServe solo se il sito va ricreato altrove: queste righe sostituiscono quelle uguali in wp-config.php.\r\nTienila lontana dalla copia di sicurezza: insieme aprono i documenti degli ospiti.\r\n\r\n";
			foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'CVM_SECRET_KEY' ) as $k ) {
				$t .= defined( $k ) ? "define( '{$k}', " . var_export( constant( $k ), true ) . " );\r\n" : ''; // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			self::headers( 'casa-volterra-chiave-di-ripristino.txt', strlen( $t ) );
			echo $t; // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}
		$list = array();
		$last = end( $s['db'] );
		if ( 'tutto' === $what && $last ) {
			$list['database.sql.gz'] = $last['file'];
			foreach ( $s['photos'] as $g => $p ) {
				$list[ "foto-{$g}.zip" ] = $p['file'];
			}
		} else {
			foreach ( $s['db'] as $x ) {
				if ( $x['file'] === $what ) {
					$list[ 'casa-volterra-database-' . wp_date( 'Y-m-d', $x['at'] ) . '.sql.gz' ] = $x['file'];
				}
			}
		}
		$list = array_filter( $list, static fn( $f ) => is_file( self::dir() . '/' . $f ) );
		if ( ! $list ) {
			wp_die( 'Questa copia non c\'è più.', '', array( 'response' => 404, 'back_link' => true ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$g = strlen( self::GUARD );
		if ( 'tutto' !== $what ) {
			self::headers( (string) key( $list ), filesize( self::dir() . '/' . current( $list ) ) - $g );
			self::pour( (string) current( $list ), $g );
			exit;
		}
		$pad  = static fn( int $n ): int => ( 512 - $n % 512 ) % 512;
		$note = self::readme();
		$size = 512 + strlen( $note ) + $pad( strlen( $note ) ) + 1024;
		foreach ( $list as $f ) {
			$n     = filesize( self::dir() . '/' . $f ) - $g;
			$size += 512 + $n + $pad( $n );
		}
		self::headers( 'casa-volterra-copia-' . wp_date( 'Y-m-d', $last['at'] ) . '.tar', $size );
		// phpcs:disable WordPress.Security.EscapeOutput
		echo self::tar( 'LEGGIMI.txt', strlen( $note ) ) . $note . str_repeat( "\0", $pad( strlen( $note ) ) );
		foreach ( $list as $name => $f ) {
			$n = filesize( self::dir() . '/' . $f ) - $g;
			echo self::tar( $name, $n );
			self::pour( $f, $g );
			echo str_repeat( "\0", $pad( $n ) );
		}
		echo str_repeat( "\0", 1024 );
		// phpcs:enable
		if ( ! connection_aborted() ) {
			self::save( array( 'got_at' => time() ) );
		}
		exit;
	}

	private static function headers( string $name, int $size ): void {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . $size );
		header( 'X-Accel-Buffering: no' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	private static function pour( string $file, int $skip ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput
		$f = fopen( self::dir() . '/' . $file, 'rb' );
		fseek( $f, $skip );
		while ( ! feof( $f ) && ! connection_aborted() ) {
			echo fread( $f, 1048576 );
			flush();
		}
		fclose( $f );
		// phpcs:enable
	}
}
