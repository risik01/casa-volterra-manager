<?php
namespace CVM\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Toglie dal sito plugin spenti e file dimenticati tenendone una copia chiusa, che si può rimettere.
 * Non avvia mai la disinstallazione del plugin: impostazioni e dati nel database restano.
 */
final class Shelf {

	private const OPTION = 'cvm_shelf';
	private const GUARD  = "<?php http_response_code( 404 ); exit; __halt_compiler();"; // Dal web il file non mostra nulla.

	public static function dir(): string {
		return WP_CONTENT_DIR . '/cvm-archivio';
	}

	/** @return array<string,array<string,mixed>> */
	public static function all(): array {
		$l = get_option( self::OPTION, array() );
		return is_array( $l ) ? $l : array();
	}

	/** File della cartella principale che si possono togliere. @return string[] */
	public static function strays(): array {
		return array_values( array_filter( (array) scandir( ABSPATH ), static fn( $f ) => ( preg_match( '/\.(zip|gz|tar|tgz|rar|7z|sql)$/i', (string) $f ) || self::info( (string) $f ) ) && is_file( ABSPATH . $f ) && ! is_link( ABSPATH . $f ) ) );
	}

	/** Pagina di prova che mostra a chiunque la configurazione del server (phpinfo). */
	private static function info( string $f ): bool {
		return str_ends_with( strtolower( $f ), '.php' ) && is_file( ABSPATH . $f ) && filesize( ABSPATH . $f ) < 1000 && (bool) preg_match( '/\bphpinfo\s*\(/i', (string) file_get_contents( ABSPATH . $f ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Cartelle di plugin in cui è tutto spento. @return array<string,array<string,mixed>> */
	public static function idle(): array {
		$o = array();
		$on = array( CVM_SLUG => true );
		foreach ( Checks::plugins() as $p ) {
			$p['slug'] = explode( '/', $p['slug'] )[0]; // Con una barra rovesciata nel nome del file WordPress vede una cartella in più.
			if ( $p['active'] ) {
				$on[ $p['slug'] ] = true;
			}
			if ( str_contains( $p['file'], '/' ) ) {
				$o[ $p['slug'] ] = $p;
			}
		}
		// Cartelle rimaste senza un plugin dentro: resti di installazioni non riuscite.
		foreach ( (array) scandir( WP_PLUGIN_DIR ) as $d ) {
			if ( '.' !== $d[0] && is_dir( WP_PLUGIN_DIR . '/' . $d ) && ! is_link( WP_PLUGIN_DIR . '/' . $d ) && ! isset( $o[ $d ] ) ) {
				$o[ $d ] = array( 'file' => $d . '/', 'slug' => $d, 'name' => 'Cartella ' . $d, 'version' => '(senza plugin)', 'active' => false );
			}
		}
		return array_diff_key( $o, $on );
	}

	/** @return true|\WP_Error */
	public static function away( string $kind, string $name ) {
		self::sweep();
		$plugin = 'plugin' === $kind;
		$idle   = $plugin ? self::idle() : array();
		if ( $plugin ? ! isset( $idle[ $name ] ) : ! in_array( $name, self::strays(), true ) ) {
			return self::no( $plugin ? 'Il plugin è acceso o non c\'è più: si tolgono solo quelli spenti.' : 'Il file non c\'è più.' );
		}
		$src = $plugin ? WP_PLUGIN_DIR . '/' . $name : ABSPATH . $name;
		if ( is_link( $src ) || ! self::ready() ) {
			return self::no( 'Non riesco a preparare la cartella delle copie.' );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$id  = $kind . '-' . sanitize_file_name( $name ) . '-' . strtolower( wp_generate_password( 16, false ) );
		$tmp = self::dir() . '/' . $id . '.tmp.php';
		$out = self::dir() . '/' . $id . '.php';
		$n   = 1;
		if ( $plugin ) {
			try {
				$n = self::pack( $src, $tmp );
			} catch ( \Throwable $e ) { // Cartella che il server non lascia leggere.
				$n = 0;
			}
			if ( ! $n ) {
				@unlink( $tmp );
				$bad = self::closed( $src );
				return self::no( 'La copia non è riuscita, non ho tolto niente. ' . ( $bad ? 'Il server non lascia leggere: ' . implode( '; ', $bad ) . '.' : 'Forse manca spazio.' ) );
			}
		}
		$from = $plugin ? $tmp : $src;
		$sum  = (string) hash_file( 'sha256', $from );
		$done = self::copy( $from, $out, self::GUARD, 0 ) && self::sum( $out ) === $sum;
		if ( $plugin ) {
			@unlink( $tmp );
		}
		if ( ! $done ) {
			@unlink( $out );
			return self::no( 'La copia non è riuscita, non ho tolto niente. Forse manca spazio.' );
		}
		$l        = self::all();
		$l[ $id ] = array( 'kind' => $kind, 'name' => $name, 'title' => $plugin ? $idle[ $name ]['name'] . ' ' . $idle[ $name ]['version'] : $name, 'sum' => $sum, 'files' => $n, 'size' => (int) filesize( $out ), 'at' => time() );
		update_option( self::OPTION, $l, false ); // Prima si annota la copia, poi si toglie l'originale.
		if ( $plugin ) {
			$gone = self::dir() . '/.via-' . $id;
			$ok   = @rename( $src, $gone );
			$ok   = $ok && ! file_exists( $src );
			self::wipe( $gone );
			wp_clean_plugins_cache( false );
		} else {
			$ok = @unlink( $src );
		}
		// phpcs:enable
		if ( ! $ok ) {
			unset( $l[ $id ] );
			update_option( self::OPTION, $l, false );
			@unlink( $out ); // phpcs:ignore
			return self::no( 'Il server non mi lascia togliere questi file: è rimasto tutto com\'era.' );
		}
		return true;
	}

	/** @return true|\WP_Error */
	public static function back( string $id ) {
		$l = self::all();
		$x = $l[ $id ] ?? null;
		$f = self::dir() . '/' . $id . '.php';
		if ( ! $x || ! is_file( $f ) || self::sum( $f ) !== $x['sum'] ) {
			return self::no( 'La copia non c\'è o è rovinata.' );
		}
		$to = 'plugin' === $x['kind'] ? WP_PLUGIN_DIR . '/' . $x['name'] : ABSPATH . $x['name'];
		if ( file_exists( $to ) ) {
			return self::no( 'Sul sito c\'è già: prima toglilo.' );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( 'plugin' === $x['kind'] ) {
			$tmp = self::dir() . '/' . $id . '.tmp.php';
			$new = self::dir() . '/.via-' . $id;
			$z   = new \ZipArchive();
			$ok  = self::copy( $f, $tmp, '', strlen( self::GUARD ) ) && true === $z->open( $tmp ) && $z->extractTo( $new ) && $z->close() && @rename( $new, $to );
			@unlink( $tmp );
			self::wipe( $new );
			wp_clean_plugins_cache( false );
		} else {
			$ok = self::copy( $f, $to, '', strlen( self::GUARD ) );
		}
		if ( ! $ok ) {
			return self::no( 'Non riesco a rimetterlo. La copia è ancora qui.' );
		}
		unset( $l[ $id ] );
		update_option( self::OPTION, $l, false );
		@unlink( $f );
		// phpcs:enable
		return true;
	}

	/** Che cosa non si può leggere, con proprietario e permessi: serve per chiedere aiuto ad Aruba. @return string[] */
	private static function closed( string $dir ): array {
		if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return array( basename( $dir ) );
		}
		$o = array();
		$i = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $i as $f ) {
			$p = $f->getPathname();
			if ( $f->isLink() || ! is_readable( $p ) ) {
				$o[] = substr( $p, strlen( $dir ) + 1 ) . ( $f->isLink() ? ' (collegamento)' : ' (permessi ' . substr( decoct( (int) fileperms( $p ) ), -4 ) . ', utente ' . (int) fileowner( $p ) . ', il sito è ' . ( function_exists( 'posix_geteuid' ) ? posix_geteuid() : '?' ) . ')' );
			}
			if ( count( $o ) > 4 ) {
				break;
			}
		}
		return $o;
	}

	/** Quanti file ha messo nella copia; 0 = non riuscita. */
	private static function pack( string $src, string $to ): int {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return 0;
		}
		$z = new \ZipArchive();
		if ( true !== $z->open( $to, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			return 0;
		}
		$n = 0;
		$i = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $i as $f ) {
			if ( ! $f->isLink() && ! is_readable( $f->getPathname() ) ) {
				@chmod( $f->getPathname(), $f->isDir() ? 0755 : 0644 ); // phpcs:ignore
				clearstatcache( true, $f->getPathname() );
			}
			$rel = substr( $f->getPathname(), strlen( $src ) + 1 );
			$rel = '\\' === DIRECTORY_SEPARATOR ? str_replace( '\\', '/', $rel ) : $rel; // Su Linux la barra rovesciata fa parte del nome.
			if ( $f->isLink() || ! ( $f->isDir() ? $z->addEmptyDir( $rel ) : $z->addFile( $f->getPathname(), $rel ) ) ) {
				$z->unchangeAll();
				@$z->close(); // phpcs:ignore
				return 0;
			}
			++$n;
		}
		if ( ! $n || ! $z->close() ) {
			return 0;
		}
		$z  = new \ZipArchive();
		$ok = true === $z->open( $to, \ZipArchive::CHECKCONS ) && $z->numFiles === $n; // phpcs:ignore WordPress.NamingConventions
		return $ok ? $n : 0;
	}

	private static function copy( string $from, string $to, string $head, int $skip ): bool {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$a = @fopen( $from, 'rb' );
		$b = $a ? @fopen( $to, 'xb' ) : false;
		if ( ! $b ) {
			return false;
		}
		fseek( $a, $skip );
		$want = (int) filesize( $from ) - $skip;
		$ok   = strlen( $head ) === (int) fwrite( $b, $head ) && stream_copy_to_stream( $a, $b ) === $want;
		fclose( $a );
		return fclose( $b ) && $ok;
		// phpcs:enable
	}

	/** Impronta di una copia, senza la riga di protezione. */
	private static function sum( string $f ): string {
		$h = hash_init( 'sha256' );
		$a = fopen( $f, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fseek( $a, strlen( self::GUARD ) );
		hash_update_stream( $h, $a );
		fclose( $a ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return hash_final( $h );
	}

	private static function ready(): bool {
		$d = self::dir();
		return wp_mkdir_p( $d ) && ( is_file( "$d/index.php" ) || false !== file_put_contents( "$d/index.php", "<?php\n" ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Quello che un'operazione interrotta ha lasciato a metà. */
	public static function sweep(): void {
		foreach ( (array) glob( self::dir() . '/{.via-*,*.tmp.php}', GLOB_BRACE ) as $f ) {
			if ( filemtime( $f ) < time() - 600 || str_contains( $f, '/.via-' ) ) {
				self::wipe( $f );
			}
		}
	}

	private static function wipe( string $p ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! str_starts_with( $p, self::dir() . '/' ) ) {
			return;
		}
		if ( is_dir( $p ) && ! is_link( $p ) ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $p, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $f ) {
				$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
			}
			@rmdir( $p );
		} elseif ( file_exists( $p ) ) {
			@unlink( $p );
		}
		// phpcs:enable
	}

	private static function no( string $m ): \WP_Error {
		return new \WP_Error( 'cvm_error', $m, array( 'status' => 409 ) );
	}
}
