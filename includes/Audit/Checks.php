<?php
namespace CVM\Audit;

use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/** I controlli, uno per passo. Ogni voce: id, livello (ok, warn, bad), titolo, spiegazione. */
final class Checks {

	public const STEPS = array(
		'updates' => 'Aggiornamenti',
		'known'   => 'Falle conosciute',
		'files'   => 'File del sito',
		'access'  => 'Accessi e impostazioni',
		'pages'   => 'Pagine ed errori',
		'links'   => 'Collegamenti interni',
	);

	/** Versioni a pagamento che negli elenchi pubblici hanno il nome di quella gratuita. */
	private const SAME = array( 'motopress-hotel-booking' => 'motopress-hotel-booking-lite' );

	/** @return array<int,array{id:string,level:string,title:string,text:string}> */
	public static function run( string $step ): array {
		return isset( self::STEPS[ $step ] ) ? self::$step() : array();
	}

	/** @return array{id:string,level:string,title:string,text:string} */
	private static function row( string $id, string $level, string $title, string $text = '' ): array {
		return array( 'id' => $id, 'level' => $level, 'title' => $title, 'text' => $text );
	}

	/** @return array<string,array{file:string,name:string,version:string,active:bool}> */
	public static function plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$o = array();
		foreach ( get_plugins() as $f => $p ) {
			$s       = str_contains( $f, '/' ) ? dirname( $f ) : basename( $f, '.php' );
			$o[ $f ] = array( 'file' => $f, 'slug' => $s, 'name' => (string) $p['Name'], 'version' => (string) $p['Version'], 'active' => is_plugin_active( $f ) );
		}
		return $o;
	}

	private static function updates(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$o    = array();
		$core = array_filter( (array) ( get_site_transient( 'update_core' )->updates ?? array() ), static fn( $u ) => 'upgrade' === ( $u->response ?? '' ) );
		$o[]  = $core ? self::row( 'core', 'bad', 'WordPress va aggiornato', 'Hai la ' . get_bloginfo( 'version' ) . ', è uscita la ' . reset( $core )->version . '.' ) : self::row( 'core', 'ok', 'WordPress è aggiornato', 'Versione ' . get_bloginfo( 'version' ) . '.' );
		$all  = self::plugins();
		$list = array();
		foreach ( (array) ( get_site_transient( 'update_plugins' )->response ?? array() ) as $f => $x ) {
			if ( isset( $all[ $f ] ) ) {
				$list[] = $all[ $f ]['name'] . ' ' . $all[ $f ]['version'] . ' → ' . ( $x->new_version ?? '?' );
			}
		}
		$o[] = $list ? self::row( 'plugins', 'warn', count( $list ) . ' plugin da aggiornare', implode( "\n", $list ) ) : self::row( 'plugins', 'ok', 'Plugin aggiornati' );
		$o[] = version_compare( PHP_VERSION, '8.3', '<' ) ? self::row( 'php', 'warn', 'PHP ' . PHP_VERSION . ' è vecchio', 'Dal pannello di Aruba passa almeno alla 8.3.' ) : self::row( 'php', 'ok', 'PHP ' . PHP_VERSION );
		$off = array_filter( $all, static fn( $p ) => ! $p['active'] );
		if ( $off ) {
			$o[] = self::row( 'inactive', 'warn', count( $off ) . ' plugin spenti ma ancora sul server', "Il loro codice resta raggiungibile: quelli che non servono più vanno tolti, qui sotto.\n" . implode( ', ', array_column( $off, 'name' ) ) );
		}
		return $o;
	}

	/** Una falla vale per questa versione? @param array<string,mixed> $op */
	public static function hits( string $v, array $op ): bool {
		$t = array( 'lt' => '<', 'le' => '<=', 'gt' => '>', 'ge' => '>=', 'eq' => '=', 'ne' => '!=' );
		foreach ( array( 'min', 'max' ) as $k ) {
			$x = (string) ( $op[ $k . '_version' ] ?? '' );
			if ( '' !== $x && ! version_compare( $v, $x, $t[ $op[ $k . '_operator' ] ?? '' ] ?? ( 'max' === $k ? '<=' : '>=' ) ) ) {
				return false;
			}
		}
		return '' !== (string) ( $op['max_version'] ?? '' ) || '1' === (string) ( $op['unfixed'] ?? '' );
	}

	/** @return array<string,mixed>|null null = servizio non raggiungibile */
	private static function ask( string $path ): ?array {
		$k = 'cvm_vuln_' . md5( $path );
		$c = get_transient( $k );
		if ( is_array( $c ) ) {
			return $c;
		}
		$r = wp_remote_get( 'https://www.wpvulnerability.net/' . $path . '/', array( 'timeout' => 8 ) );
		$j = is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $j ) ) {
			return null;
		}
		$d = array( 'closed' => '1' === (string) ( $j['data']['closed'] ?? '' ), 'v' => array() );
		foreach ( (array) ( $j['data']['vulnerability'] ?? array() ) as $v ) {
			$d['v'][] = array( 'op' => (array) ( $v['operator'] ?? array() ), 'id' => (string) ( $v['source'][0]['id'] ?? '' ), 'sev' => (string) ( $v['impact']['cvss3']['score'] ?? ( $v['impact']['cvss']['score'] ?? '' ) ) );
		}
		set_transient( $k, $d, 20 * HOUR_IN_SECONDS );
		return $d;
	}

	private static function known(): array {
		$todo = array( array( 'core/' . get_bloginfo( 'version' ), 'WordPress', get_bloginfo( 'version' ), true, 'core' ) );
		foreach ( self::plugins() as $p ) {
			$todo[] = array( 'plugin/' . rawurlencode( self::SAME[ $p['slug'] ] ?? $p['slug'] ), $p['name'], $p['version'], $p['active'], $p['slug'] );
		}
		foreach ( wp_get_themes() as $s => $t ) {
			$todo[] = array( 'theme/' . rawurlencode( (string) $s ), 'Tema ' . $t->get( 'Name' ), (string) $t->get( 'Version' ), get_template() === $s || get_stylesheet() === $s, (string) $s );
		}
		$o    = array();
		$miss = 0;
		$end  = time() + 40;
		foreach ( $todo as [ $path, $name, $ver, $on, $slug ] ) {
			$d = time() < $end ? self::ask( $path ) : null;
			if ( null === $d ) {
				++$miss;
				continue;
			}
			$hit = array();
			foreach ( $d['v'] as $v ) {
				if ( 'core' === $slug || self::hits( $ver, $v['op'] ) ) { // Per WordPress il servizio risponde già sulla versione chiesta.
					$hit[] = trim( $v['id'] . ( '' !== $v['sev'] ? ' (gravità ' . $v['sev'] . ')' : '' ) ) . ( '1' === (string) ( $v['op']['unfixed'] ?? '' ) ? ', senza correzione' : ( '' !== (string) ( $v['op']['max_version'] ?? '' ) ? ', corretta ' . ( 'lt' === ( $v['op']['max_operator'] ?? '' ) ? 'dalla ' : 'dopo la ' ) . $v['op']['max_version'] : '' ) );
				}
			}
			if ( $hit ) {
				$o[] = self::row( 'v-' . $slug, $on ? 'bad' : 'warn', $name . ' ' . $ver . ': ' . count( $hit ) . ( 1 === count( $hit ) ? ' falla conosciuta' : ' falle conosciute' ) . ( $on ? '' : ' (spento)' ), implode( "\n", $hit ) . ( 'motopress-hotel-booking' === $slug ? "\nLa richiesta usata per sfruttare CVE-2023-5991 è già bloccata da Casa Volterra Manager." : '' ) );
			} elseif ( $d['closed'] && $on ) {
				$o[] = self::row( 'c-' . $slug, 'warn', $name . ' è stato ritirato', 'WordPress.org non lo distribuisce più: non riceverà correzioni.' );
			}
		}
		if ( ! $o ) {
			$o[] = self::row( 'v', 'ok', 'Nessuna falla conosciuta', ( count( $todo ) - $miss ) . ' tra plugin, temi e WordPress controllati su wpvulnerability.net.' );
		}
		if ( $miss ) {
			$o[] = self::row( 'v-miss', 'warn', $miss . ' non controllati', 'Il servizio non ha risposto in tempo: riprova più tardi.' );
		}
		return $o;
	}

	private static function files(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$o   = array();
		$sum = get_core_checksums( get_bloginfo( 'version' ), get_locale() );
		$sum = is_array( $sum ) ? $sum : get_core_checksums( get_bloginfo( 'version' ), 'en_US' );
		if ( is_array( $sum ) ) {
			$bad = array();
			foreach ( $sum as $f => $md5 ) {
				if ( ! str_starts_with( $f, 'wp-content/' ) && is_file( ABSPATH . $f ) && md5_file( ABSPATH . $f ) !== $md5 && ! in_array( $f, array( 'wp-config-sample.php', 'readme.html', 'license.txt', 'wp-includes/version.php' ), true ) ) {
					$bad[] = $f;
				}
			}
			$new = array();
			foreach ( array( 'wp-admin', 'wp-includes' ) as $d ) {
				foreach ( self::walk( ABSPATH . $d, '/\.(php\d?|phtml|phar)$/i', 9000 ) as $f ) {
					$r = substr( $f, strlen( ABSPATH ) );
					if ( ! isset( $sum[ $r ] ) ) {
						$new[] = $r;
					}
				}
			}
			$o[] = $bad ? self::row( 'core-mod', 'bad', count( $bad ) . ' file di WordPress modificati', implode( "\n", array_slice( $bad, 0, 15 ) ) . "\nReinstalla WordPress da Bacheca → Aggiornamenti: contenuti e impostazioni restano." ) : self::row( 'core-mod', 'ok', 'I file di WordPress sono originali', count( $sum ) . ' file confrontati.' );
			if ( $new ) {
				$o[] = self::row( 'core-new', 'bad', count( $new ) . ' file estranei nelle cartelle di WordPress', implode( "\n", array_slice( $new, 0, 15 ) ) );
			}
		} else {
			$o[] = self::row( 'core-mod', 'warn', 'File di WordPress non confrontati', 'L\'elenco ufficiale non è arrivato: riprova più tardi.' );
		}
		if ( is_array( $sum ) ) {
			$odd  = array();
			$seen = (array) ( Module::state()['root_ok'] ?? array() );
			$fine = 0;
			foreach ( (array) scandir( ABSPATH ) as $f ) {
				if ( preg_match( '/\.(php\d?|phtml|phar)$/i', (string) $f ) && 'wp-config.php' !== $f && ! isset( $sum[ $f ] ) && is_file( ABSPATH . $f ) ) {
					if ( ( $seen[ $f ] ?? '' ) === hash_file( 'sha256', ABSPATH . $f ) ) {
						++$fine;
						continue;
					}
					$code  = trim( (string) preg_replace( '/\s+/', ' ', wp_check_invalid_utf8( (string) file_get_contents( ABSPATH . $f, false, null, 0, 1200 ), true ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					$odd[] = $f . ' · ' . size_format( (int) filesize( ABSPATH . $f ), 1 ) . ' · ' . wp_date( 'd/m/Y H:i', (int) filemtime( ABSPATH . $f ) ) . "\n" . mb_substr( $code, 0, 500 );
				}
			}
			$o[] = $odd ? self::row( 'root-php', 'warn', count( $odd ) . ' file PHP in più nella cartella principale', "Non fanno parte di WordPress. Può averli messi Aruba, ma vanno guardati.\n" . implode( "\n", array_slice( $odd, 0, 8 ) ) ) : self::row( 'root-php', 'ok', 'Nessun file PHP in più nella cartella principale', $fine ? $fine . ' già guardati e non cambiati da allora.' : '' );
		}
		$up  = wp_get_upload_dir()['basedir'];
		$php = array();
		foreach ( self::walk( $up, '/\.(php\d?|phtml|phar)$/i', 60000 ) as $f ) {
			$code = trim( (string) preg_replace( '#^<\?php|/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents( $f, false, null, 0, 400 ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( '' !== $code ) { // I segnaposto "Silence is golden" vanno bene.
				$php[] = substr( $f, strlen( $up ) );
			}
		}
		$o[]  = $php ? self::row( 'up-php', 'warn', count( $php ) . ' file eseguibili tra le immagini caricate', "Lì di norma non ce ne sono. Alcuni plugin li creano, ma vanno guardati.\n" . implode( "\n", array_slice( $php, 0, 15 ) ) ) : self::row( 'up-php', 'ok', 'Nessun file eseguibile tra le immagini caricate' );
		$left = array();
		foreach ( (array) scandir( ABSPATH ) as $f ) {
			if ( preg_match( '/(\.(sql|zip|gz|tar|tgz|rar|7z|bak|old|orig|save|swp|log)$|^\.env|^phpinfo|^adminer|^\.git$|~$)/i', (string) $f ) ) {
				$left[] = $f;
			}
		}
		$o[] = $left ? self::row( 'left', 'bad', 'File da togliere dalla cartella principale del sito', "Copie e registri lasciati lì li può scaricare chiunque.\n" . implode( "\n", $left ) ) : self::row( 'left', 'ok', 'Nessuna copia dimenticata nella cartella principale' );
		return $o;
	}

	/** @return string[] */
	private static function walk( string $dir, string $re, int $max ): array {
		$o = array();
		if ( ! is_dir( $dir ) ) {
			return $o;
		}
		$i = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $i as $f ) {
			if ( --$max < 0 ) {
				break;
			}
			if ( preg_match( $re, $f->getFilename() ) ) {
				$o[] = str_replace( '\\', '/', $f->getPathname() );
			}
		}
		return $o;
	}

	private static function get( string $url, int $time = 12 ): array {
		$t = microtime( true );
		$r = wp_remote_get( $url, array( 'timeout' => $time, 'redirection' => 0, 'user-agent' => 'CasaVolterraManager/controllo' ) );
		return array( 'code' => is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r ), 'body' => is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_body( $r ), 'to' => is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' ), 'ms' => (int) ( ( microtime( true ) - $t ) * 1000 ) );
	}

	private static function access(): array {
		$o    = array();
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$adm  = array_column( array_map( static fn( $u ) => array( 'l' => $u->user_login ), get_users( array( 'role' => 'administrator' ) ) ), 'l' );
		$st   = Module::state();
		$was  = $st['admins'] ?? null;
		$new  = is_array( $was ) ? array_diff( $adm, $was ) : array();
		$o[]  = $new ? self::row( 'admins', 'bad', 'Nuovo amministratore: ' . implode( ', ', $new ), 'Se non l\'hai creato tu, toglilo e cambia le password. Se è giusto, premi "È tutto giusto".' ) : self::row( 'admins', count( $adm ) > 2 ? 'warn' : 'ok', count( $adm ) . ( 1 === count( $adm ) ? ' amministratore' : ' amministratori' ), implode( ', ', $adm ) );
		if ( ! is_array( $was ) ) {
			Module::save( array( 'admins' => $adm ) );
		}
		$bk  = \CVM\Backup\Module::state();
		$o[] = ! $bk['ok_at'] ? self::row( 'backup', 'warn', 'Ancora nessuna copia di sicurezza', 'Si fa stanotte, oppure subito da Casa Volterra → Copia di sicurezza.' ) : ( time() - $bk['ok_at'] > 3 * DAY_IN_SECONDS ? self::row( 'backup', 'bad', 'La copia di sicurezza è ferma al ' . wp_date( 'j F', (int) $bk['ok_at'] ), (string) $bk['error'] ) : self::row( 'backup', 'ok', 'Copia di sicurezza fatta', wp_date( 'j F, H:i', (int) $bk['ok_at'] ) ) );
		$o[] = in_array( 'admin', $adm, true ) ? self::row( 'login', 'warn', 'C\'è un utente che si chiama "admin"', 'È il primo nome che viene provato da chi cerca di entrare.' ) : ( Vault::login_on() ? self::row( 'login', 'ok', 'Accesso con codice attivo' ) : self::row( 'login', 'bad', 'Accesso senza codice', 'Attivalo in Adempimenti → Ricevute.' ) );
		$o[] = defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) ? self::row( 'debug', 'warn', 'Gli errori possono comparire ai visitatori', 'In wp-config.php metti WP_DEBUG a false.' ) : self::row( 'debug', 'ok', 'Gli errori non si mostrano ai visitatori' );
		if ( str_starts_with( $home, 'https://' ) ) {
			$r   = self::get( 'http://' . substr( $home, 8 ) . '/' );
			$o[] = in_array( $r['code'], array( 301, 302, 307, 308 ), true ) && str_starts_with( $r['to'], 'https://' ) ? self::row( 'https', 'ok', 'Chi scrive http passa a https' ) : self::row( 'https', 0 === $r['code'] ? 'ok' : 'warn', 0 === $r['code'] ? 'Il sito risponde solo in https' : 'Il sito risponde anche senza https' );
			$h   = (string) wp_parse_url( $home, PHP_URL_HOST );
			$c   = @stream_socket_client( 'ssl://' . $h . ':443', $n, $e, 8, STREAM_CLIENT_CONNECT, stream_context_create( array( 'ssl' => array( 'capture_peer_cert' => true, 'verify_peer' => false, 'SNI_enabled' => true, 'peer_name' => $h ) ) ) ); // phpcs:ignore
			$x   = $c ? openssl_x509_parse( stream_context_get_params( $c )['options']['ssl']['peer_certificate'] ?? '' ) : false;
			if ( $x ) {
				$d   = (int) floor( ( $x['validTo_time_t'] - time() ) / DAY_IN_SECONDS );
				$o[] = self::row( 'cert', $d < 7 ? 'bad' : ( $d < 14 ? 'warn' : 'ok' ), 'Certificato valido ancora ' . $d . ' giorni' );
			}
		}
		$open = array();
		foreach ( array( '/wp-content/debug.log' => '', '/.env' => '', '/.git/HEAD' => 'ref:', '/wp-config.php.bak' => '', '/wp-content/uploads/' => 'Index of' ) as $p => $sig ) {
			$r = self::get( $home . $p . '?cvm=' . time(), 8 );
			if ( 200 === $r['code'] && ( '' === $sig ? ! str_contains( strtolower( substr( $r['body'], 0, 500 ) ), '<html' ) && '' !== trim( $r['body'] ) : str_contains( $r['body'], $sig ) ) ) {
				$open[] = $p;
			}
		}
		$o[] = $open ? self::row( 'open', 'bad', 'File riservati raggiungibili da tutti', implode( "\n", $open ) ) : self::row( 'open', 'ok', 'File riservati non raggiungibili' );
		$r   = self::get( $home . '/?rest_route=/wp/v2/users' );
		$o[] = 200 === $r['code'] && str_contains( $r['body'], '"slug"' ) ? self::row( 'users', 'warn', 'I nomi utente sono pubblici' ) : self::row( 'users', 'ok', 'I nomi utente non sono pubblici' );
		$r   = self::get( $home . '/xmlrpc.php' );
		$o[] = 405 === $r['code'] ? self::row( 'xmlrpc', 'warn', 'XML-RPC è aperto', 'È un vecchio modo di collegarsi, usato per provare password. Serve solo a Jetpack: quando lo togli si può chiudere.' ) : self::row( 'xmlrpc', 'ok', 'XML-RPC chiuso' );
		$o[] = get_option( 'blog_public' ) ? self::row( 'public', 'ok', 'Google può leggere il sito' ) : self::row( 'public', 'bad', 'Il sito chiede a Google di non comparire', 'Impostazioni → Lettura → Visibilità ai motori di ricerca.' );
		return $o;
	}

	private static function pages(): array {
		$base = untrailingslashit( (string) get_option( 'home' ) );
		$list = array( $base . '/' => 'Home', $base . '/en/' => 'Home in inglese' );
		foreach ( array( 'privacy_url' => 'Privacy', 'terms_url' => 'Condizioni' ) as $k => $l ) {
			$u = (string) \CVM\Settings::get( 'direct.' . $k, '' );
			$list += '' !== $u ? array( $u => $l ) : array();
		}
		foreach ( get_posts( array( 'numberposts' => 3 ) ) as $p ) {
			$list[ (string) get_permalink( $p ) ] = 'Articolo: ' . $p->post_title;
		}
		$o    = array();
		$bad  = array();
		$slow = array();
		foreach ( $list as $u => $l ) {
			$r = self::get( $u, 15 );
			if ( 200 !== $r['code'] && ! ( $r['code'] >= 300 && $r['code'] < 400 ) ) {
				$bad[] = $l . ': ' . ( $r['code'] ?: 'non risponde' );
			} elseif ( preg_match( '/(Fatal error|Parse error|Uncaught \w*(Error|Exception)|critical error on this website|errore critico nel tuo sito)/i', $r['body'], $m ) ) {
				$bad[] = $l . ': ' . $m[1];
			} elseif ( 200 === $r['code'] && ! str_contains( $r['body'], '</html>' ) ) {
				$bad[] = $l . ': la pagina si interrompe a metà';
			}
			if ( $r['ms'] > 4000 ) {
				$slow[] = $l . ': ' . number_format( $r['ms'] / 1000, 1, ',', '' ) . ' secondi';
			}
		}
		$o[] = $bad ? self::row( 'pages', 'bad', count( $bad ) . ' pagine con problemi', implode( "\n", $bad ) ) : self::row( 'pages', 'ok', 'Le pagine principali rispondono', implode( ', ', $list ) );
		if ( $slow ) {
			$o[] = self::row( 'slow', 'warn', 'Pagine lente', implode( "\n", $slow ) );
		}
		$err = array_filter( (array) get_option( Shield::FATAL, array() ), static fn( $e ) => $e['at'] > time() - 14 * DAY_IN_SECONDS && ! Shield::solved( $e ) );
		$txt = array_map( static fn( $e ) => wp_date( 'j M H:i', $e['at'] ) . ' · ' . ( $e['who'] ?: 'WordPress' ) . ' · ' . $e['text'] . ' (' . $e['where'] . ( $e['n'] > 1 ? ', ' . $e['n'] . ' volte' : '' ) . ')', $err );
		$o[] = $err ? self::row( 'fatal', 'bad', 'Errori che hanno bloccato una pagina negli ultimi 14 giorni', implode( "\n", array_slice( $txt, 0, 6 ) ) ) + array( 'key' => implode( ',', array_keys( $err ) ) ) : self::row( 'fatal', 'ok', 'Nessun errore bloccante negli ultimi 14 giorni', 'Non contano quelli di plugin poi aggiornati, spenti o tolti.' );
		$t   = (int) wp_next_scheduled( 'cvm_sync_tick' );
		$o[] = $t && $t > time() - HOUR_IN_SECONDS ? self::row( 'cron', 'ok', 'Le operazioni automatiche girano' ) : self::row( 'cron', 'bad', 'Le operazioni automatiche sono ferme', 'Prezzi, messaggi e prenotazioni potrebbero non aggiornarsi.' );
		return $o;
	}

	private static function links(): array {
		$base = untrailingslashit( (string) get_option( 'home' ) );
		$host = (string) wp_parse_url( $base, PHP_URL_HOST );
		$todo = array();
		foreach ( array( '/', '/en/', '/news/' ) as $p ) {
			preg_match_all( '#<a\b[^>]*\bhref=["\']([^"\'\#]+)#i', self::get( $base . $p, 15 )['body'], $m );
			foreach ( $m[1] as $u ) {
				$u = html_entity_decode( $u );
				$u = str_starts_with( $u, '/' ) && ! str_starts_with( $u, '//' ) ? $base . $u : $u;
				if ( $host === wp_parse_url( $u, PHP_URL_HOST ) && ! preg_match( '#/wp-(admin|login)|\?|/feed|\.(jpe?g|png|webp|pdf|svg)$#i', $u ) ) {
					$todo[ $u ] = $p;
				}
			}
		}
		$bad = array();
		$n   = 0;
		$end = time() + 35;
		foreach ( array_slice( $todo, 0, 60, true ) as $u => $from ) {
			if ( time() > $end ) {
				break;
			}
			++$n;
			$c = self::get( $u, 10 )['code'];
			if ( $c >= 400 || 0 === $c ) {
				$bad[] = substr( $u, strlen( $base ) ) . ' (' . ( $c ?: 'non risponde' ) . '), da ' . $from;
			}
		}
		return array( $bad ? self::row( 'links', 'warn', count( $bad ) . ' collegamenti che non portano da nessuna parte', implode( "\n", array_slice( $bad, 0, 15 ) ) ) : self::row( 'links', 'ok', 'Collegamenti interni a posto', $n . ' provati.' ) );
	}
}
