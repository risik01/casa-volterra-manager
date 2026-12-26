<?php
namespace CVM\Tv;

use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Confronto tra vecchio e nuovo ScreenTV e passaggio dall'uno all'altro, nei due sensi. */
final class Service {

	private const PHOTO = 'cvm_tv_photo';
	private const LAST  = 'cvm_tv_check';
	private const OLD   = 'cvm_tv_old';
	private const TYPES = array( 'cv_tv_screen' => 'schermate', 'cv_tv_playlist' => 'playlist', 'cv_tv_guide' => 'guide', 'cv_tv_kb' => 'schede di Sofia' );

	/** Il vecchio plugin come lo conosce WordPress, per esempio "cartella/casa-volterra-tv-launcher.php". */
	public static function old_plugin(): string {
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			if ( basename( (string) $p ) === Module::OLD_FILE ) {
				return (string) $p;
			}
		}
		$p = (string) get_option( self::OLD, '' );
		if ( '' !== $p && is_file( WP_PLUGIN_DIR . '/' . $p ) ) {
			return $p;
		}
		$f = glob( WP_PLUGIN_DIR . '/*/' . Module::OLD_FILE );
		return $f ? basename( dirname( $f[0] ) ) . '/' . Module::OLD_FILE : '';
	}

	/** Chi fa funzionare la TV adesso: old, new, none. */
	public static function engine(): string {
		return Module::loaded() ? 'new' : ( Module::old_running() ? 'old' : 'none' );
	}

	/* ---------- Il codice è lo stesso? ---------- */

	private static function code( string $file ): string {
		$s = str_replace( "\r\n", "\n", (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Nella nostra copia, che è pubblica, il numero di esempio nel campo del telefono è finto.
		return md5( (string) preg_replace( '/placeholder="\+39 [0-9 ]+"/', 'placeholder=""', rtrim( $s ) ) );
	}

	private static function body( string $file ): string {
		$s = str_replace( "\r\n", "\n", (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$a = strpos( $s, 'final class CV_TV_Launcher' );
		$z = strrpos( $s, "\n}\n" );
		$v = preg_match( "/'CV_TV_VERSION',\s*'([^']+)'/", $s, $m ) ? $m[1] : '';
		return false === $a || false === $z ? '' : md5( $v . substr( $s, $a, $z - $a ) );
	}

	/** @return string[] file dentro includes/ e assets/, relativi */
	private static function tree( string $dir ): array {
		$out = array();
		foreach ( array( 'includes', 'assets' ) as $d ) {
			foreach ( glob( "{$dir}/{$d}/*" ) ?: array() as $f ) {
				if ( is_file( $f ) ) {
					$out[] = "{$d}/" . basename( $f );
				}
			}
		}
		return $out;
	}

	/** @return array{found:bool,same:bool,count:int,diff:string[]} */
	public static function files(): array {
		$p = self::old_plugin();
		if ( '' === $p ) {
			return array( 'found' => false, 'same' => false, 'count' => 0, 'diff' => array() );
		}
		$old  = WP_PLUGIN_DIR . '/' . dirname( $p );
		$new  = CVM_DIR . 'tv';
		$all  = array_unique( array_merge( self::tree( $old ), self::tree( $new ) ) );
		$diff = array();
		foreach ( $all as $f ) {
			if ( ! is_file( "{$old}/{$f}" ) || ! is_file( "{$new}/{$f}" ) || self::code( "{$old}/{$f}" ) !== self::code( "{$new}/{$f}" ) ) {
				$diff[] = $f;
			}
		}
		if ( self::body( WP_PLUGIN_DIR . '/' . $p ) !== self::body( "{$new}/launcher.php" ) ) {
			$diff[] = Module::OLD_FILE;
		}
		return array( 'found' => true, 'same' => ! $diff, 'count' => count( $all ) + 1, 'diff' => $diff );
	}

	/* ---------- Cosa riceve la TV ---------- */

	/** @return array<string,mixed> */
	private static function settings(): array {
		$s = get_option( 'cv_tv_settings', array() );
		return is_array( $s ) ? $s : array();
	}

	/** Chiama il sito come farebbe la TV. @return array{status:int,cookie:bool,body:string,error:string} */
	private static function get( string $url, string $token = '' ): array {
		$r = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'headers' => '' !== $token ? array( 'X-CV-Token' => $token ) : array() ) );
		if ( is_wp_error( $r ) ) {
			return array( 'status' => 0, 'cookie' => false, 'body' => '', 'error' => str_replace( $token ?: "\0", '***', $r->get_error_message() ) );
		}
		$c = false;
		foreach ( wp_remote_retrieve_cookies( $r ) as $k ) {
			$c = $c || 'cv_tv_token' === $k->name;
		}
		return array( 'status' => (int) wp_remote_retrieve_response_code( $r ), 'cookie' => $c, 'body' => (string) wp_remote_retrieve_body( $r ), 'error' => '' );
	}

	/** @var array<string,string> Righe lette adesso, solo in memoria: servono a dire quale è cambiata. */
	private static array $lines = array();

	/** Impronte dei pezzi della pagina, senza ciò che cambia a ogni richiesta. Il testo non si conserva. @return string[] */
	private static function prints( string $body ): array {
		$body = str_replace( '\/', '/', $body );
		foreach ( array_filter( array( CVM_URL . 'tv/', self::old_url() ) ) as $u ) {
			$body = str_replace( $u, '{plugin}/', $body );
		}
		$body = (string) preg_replace( array( '/"nonce":"[a-f0-9]+"/', '/"refresh_at":\d+/', '/(_wpnonce=|nonce["\']?\s*[:=]\s*["\'])[a-f0-9]{10}/i' ), array( '"nonce"', '"refresh_at"', '$1' ), $body );
		// Etichetta invisibile di Really Simple SSL: c'è o no secondo l'ordine dei plugin.
		$body = (string) preg_replace( '/\sdata-rsssl=["\']?1["\']?/', '', $body );
		$out  = array();
		foreach ( preg_split( '/\n|(?<=,)(?=")|(?=<)/', $body ) ?: array() as $l ) {
			if ( '' !== trim( $l ) ) {
				$h                 = substr( md5( trim( $l ) ), 0, 10 );
				$out[]             = $h;
				self::$lines[ $h ] = trim( $l );
			}
		}
		return $out;
	}

	private static function old_url(): string {
		$p = self::old_plugin();
		return '' === $p ? '' : trailingslashit( plugins_url( '', WP_PLUGIN_DIR . '/' . $p ) );
	}

	/** @return array<string,array<string,mixed>> */
	private static function probe(): array {
		$s     = self::settings();
		$token = trim( (string) ( $s['auth_token'] ?? '' ) );
		$tv    = home_url( '/' . trim( (string) ( $s['launcher_path'] ?? 'tv' ), '/' ) . '/' );
		$rest  = static fn( string $p ): string => rest_url( 'cv-tv/v1/' . $p );
		$out   = array();
		$add   = static function ( string $id, string $name, array $r, int $want, bool $content = true ) use ( &$out ): void {
			$out[ $id ] = array( 'name' => $name, 'status' => $r['status'], 'want' => $want, 'cookie' => $r['cookie'], 'error' => $r['error'], 'prints' => $content && 200 === $r['status'] ? self::prints( $r['body'] ) : array() );
		};
		$page = self::get( $tv, $token );
		$add( 'page', 'Pagina della TV', $page, 200 );
		$add( 'boot', 'Accensione della TV con la sua chiave', self::get( add_query_arg( 'cv_token', $token, $tv ) ), '1' === (string) ( $s['auth_bypass'] ?? '0' ) ? 200 : 302, false );
		$add( 'now', 'Cosa mostrare adesso', self::get( $rest( 'now' ), $token ), 200 );
		foreach ( get_posts( array( 'post_type' => 'cv_tv_guide', 'post_status' => 'publish', 'numberposts' => 20, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $g ) {
			$add( 'guide' . $g->ID, 'Guida: ' . $g->post_title, self::get( $rest( 'guide/' . $g->ID ), $token ), 200 );
		}
		$add( 'search', 'Ricerca sul web', self::get( home_url( '/tv-search/' ), $token ), 200 );
		if ( '1' !== (string) ( $s['auth_bypass'] ?? '0' ) ) {
			$add( 'locked', 'Chiusa a chi non ha la chiave', self::get( $tv ), 403, false );
		}
		if ( preg_match( '#https?:[^"\']+assets/tv-player\.js[^"\']*#', $page['body'], $m ) ) {
			$add( 'player', 'Programma del telecomando', self::get( html_entity_decode( $m[0] ) ), 200 );
		}
		// Senza il codice del QR la chat risponde 403 in entrambi i casi: conferma che l'indirizzo esiste.
		$add( 'chat', 'Indirizzo della chat di Sofia', self::get( home_url( '/chat-tv/' ) ), 403, false );
		return $out;
	}

	/** @return array<string,int|string> */
	private static function data(): array {
		$s   = self::settings();
		$out = array( 'settings' => md5( (string) wp_json_encode( array_filter( $s, static fn( $k ) => ! str_starts_with( $k, 'current_' ) && ! preg_match( '/^next_/', $k ), ARRAY_FILTER_USE_KEY ) ) ) );
		foreach ( self::TYPES as $t => $n ) {
			$out[ $n ] = self::count( $t );
		}
		return $out;
	}

	private static function count( string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $type ) );
	}

	/** @return array<string,int> */
	public static function counts(): array {
		$out = array();
		foreach ( self::TYPES as $t => $n ) {
			$out[ $n ] = self::count( $t );
		}
		return $out;
	}

	/** Fotografa quello che il motore acceso manda alla TV. @return array<string,mixed> */
	public static function photo(): array {
		$p = array( 'ts' => time(), 'engine' => self::engine(), 'data' => self::data(), 'probes' => self::probe() );
		$bad = array();
		foreach ( $p['probes'] as $r ) {
			if ( $r['status'] !== $r['want'] ) {
				$bad[] = $r['name'] . ': ' . ( $r['error'] ?: 'risposta ' . $r['status'] );
			}
		}
		$p['bad'] = $bad;
		update_option( self::PHOTO, $p, false );
		return $p;
	}

	/** @return array<string,mixed> */
	public static function last_photo(): array {
		return (array) get_option( self::PHOTO, array() );
	}

	/** @return array<string,mixed> */
	public static function last_check(): array {
		return (array) get_option( self::LAST, array() );
	}

	/** Confronta quello che arriva alla TV adesso con la fotografia. @return array<string,mixed> */
	public static function check(): array {
		$was  = self::last_photo();
		$rows = array();
		$now  = self::probe();
		foreach ( $now as $id => $r ) {
			$o    = $was['probes'][ $id ] ?? null;
			$ok   = $r['status'] === $r['want'];
			$note = $ok ? '' : ( $r['error'] ?: 'risposta ' . $r['status'] . ' invece di ' . $r['want'] );
			if ( $ok && $o ) {
				$new  = array_values( array_unique( array_diff( $r['prints'], $o['prints'] ) ) );
				$gone = count( array_unique( array_diff( $o['prints'], $r['prints'] ) ) );
				$d    = count( $new ) + $gone;
				$text = array_map( static fn( $h ) => self::$lines[ $h ] ?? '', $new );
				// I programmi di cache scrivono l'ora in un commento, che la TV non mostra.
				$time = $new && $gone === count( $new ) && ! array_filter( $text, static fn( $l ) => ! str_starts_with( $l, '<!--' ) );
				if ( $o['cookie'] !== $r['cookie'] ) {
					$ok   = false;
					$note = 'la chiave non viene più ricordata';
				} elseif ( $time ) {
					$note = 'identico, cambia solo un commento della cache';
				} elseif ( $d ) {
					$ok   = false;
					$note = $d . ( 1 === $d ? ' punto diverso' : ' punti diversi' );
					if ( $text ) {
						$key   = trim( (string) ( self::settings()['auth_token'] ?? '' ) );
						$note .= '. Adesso: ' . implode( ' … ', array_map( static fn( $l ) => mb_substr( str_replace( '' !== $key ? $key : "\0", '***', $l ), 0, 140 ), array_slice( $text, 0, 3 ) ) );
					}
				} else {
					$note = $o['prints'] ? 'identico' : 'come prima';
				}
			}
			$rows[] = array( 'name' => $r['name'], 'ok' => $ok, 'note' => $note );
		}
		foreach ( array_diff_key( $was['probes'] ?? array(), $now ) as $o ) {
			$rows[] = array( 'name' => $o['name'], 'ok' => false, 'note' => 'non c\'è più' );
		}
		if ( $was ) {
			$same   = $was['data'] === self::data();
			$rows[] = array( 'name' => 'Impostazioni, schermate, playlist e guide', 'ok' => $same, 'note' => $same ? 'identiche' : 'cambiate dopo la fotografia' );
		}
		$out = array( 'ts' => time(), 'engine' => self::engine(), 'compared' => (bool) $was, 'ok' => ! array_filter( $rows, static fn( $r ) => ! $r['ok'] ), 'rows' => $rows );
		update_option( self::LAST, $out, false );
		return $out;
	}

	/* ---------- Passaggio ---------- */

	/** Perché oggi non è il giorno giusto, oppure vuoto. */
	public static function busy(): string {
		$t = Util::today();
		if ( Bookings::current( $t ) ) {
			return 'Oggi in casa c\'è un ospite o ne arriva uno.';
		}
		return Bookings::departures( $t ) ? 'Oggi un ospite parte.' : '';
	}

	/** @return array<int,array{from:string,to:string}> giorni interi senza ospiti */
	public static function windows(): array {
		$out  = array();
		$open = '';
		$t    = Util::today();
		$rows = array_filter( Bookings::dedupe( Bookings::in_range( $t, Util::add_days( $t, 60 ) ) ), static fn( $b ) => in_array( $b['status'], array( 'confirmed', 'request', 'blocked' ), true ) );
		for ( $i = 0; $i <= 60 && count( $out ) < 3; $i++ ) {
			$d    = Util::add_days( $t, $i );
			$free = $i < 60 && ! array_filter( $rows, static fn( $b ) => $b['arrival'] <= $d && $b['departure'] >= $d );
			if ( $free && '' === $open ) {
				$open = $d;
			} elseif ( ! $free && '' !== $open ) {
				$out[] = array( 'from' => $open, 'to' => Util::add_days( $d, -1 ) );
				$open  = '';
			}
		}
		return $out;
	}

	/** @return string errore, oppure vuoto */
	public static function to_new(): string {
		if ( Module::loaded() ) {
			return 'La TV usa già questo plugin.';
		}
		$f = self::files();
		if ( $f['found'] && ! $f['same'] ) {
			return 'Il vecchio plugin non è più uguale alla copia: non faccio il passaggio.';
		}
		if ( ! is_readable( CVM_DIR . 'tv/launcher.php' ) ) {
			return 'Manca la copia dello ScreenTV: aggiorna il plugin.';
		}
		if ( self::engine() === 'old' ) {
			$p = self::last_photo();
			if ( ! $p || 'old' !== $p['engine'] || time() - $p['ts'] > 15 * MINUTE_IN_SECONDS ) {
				return 'Prima serve una fotografia recente del vecchio.';
			}
			if ( $p['bad'] ) {
				return 'La fotografia ha trovato problemi già nel vecchio: ' . implode( '; ', $p['bad'] );
			}
		}
		$old = self::old_plugin();
		update_option( self::OLD, $old, false );
		if ( '' !== $old ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			// Silenzioso: indirizzi della TV e controllo orario restano dove sono.
			deactivate_plugins( $old, true );
		}
		update_option( Module::ON, 1 );
		Log::info( 'tv', 'ScreenTV: ora la TV usa Casa Volterra Manager.' );
		return '';
	}

	/** @return string errore, oppure vuoto */
	public static function to_old(): string {
		$old = self::old_plugin();
		if ( '' === $old ) {
			return 'Il vecchio plugin non è più installato.';
		}
		$on = array_values( (array) get_option( 'active_plugins', array() ) );
		if ( ! in_array( $old, $on, true ) ) {
			// Il file non va incluso adesso: la copia con gli stessi nomi è già in memoria. Parte dalla prossima pagina.
			$on[] = $old;
			sort( $on );
			update_option( 'active_plugins', $on );
		}
		update_option( Module::ON, 0 );
		Log::info( 'tv', 'ScreenTV: la TV è tornata al vecchio plugin.' );
		return '';
	}
}
