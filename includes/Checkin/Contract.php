<?php
namespace CVM\Checkin;

use CVM\Crypto;
use CVM\Direct\Mailer;
use CVM\Guide\Page as GuidePage;
use CVM\Installer;
use CVM\Log;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/**
 * Contratto di soggiorno nel check-in. La firma sono due codici usa e getta mandati per email:
 * uno per il contratto, uno per le clausole da approvare a parte (articoli 1341 e 1342 c.c.),
 * perché una casella spuntata per quelle non basta. Testo, codici e prova restano cifrati.
 */
final class Contract {

	private const TTL   = 1200;
	private const TRIES = 5;
	private const SENDS = 5;

	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'public_page' ), 0 );
		add_action( 'admin_post_cvm_contract', array( self::class, 'print_page' ) );
	}

	/** Acceso e senza parti ancora da decidere. */
	public static function active(): bool {
		return (bool) Settings::get( 'checkin.contract_on', false ) && ! self::unfinished();
	}

	public static function unfinished(): bool {
		return str_contains( self::source( 'it' ) . self::source( 'en' ), '[' );
	}

	private static function source( string $l ): string {
		$t = trim( (string) Settings::get( 'checkin.contract_' . $l, '' ) );
		return '' !== $t ? $t : ( 'it' === $l ? ContractText::IT : ContractText::EN );
	}

	/**
	 * Cosa si chiede a questa prenotazione. "must" vale solo per chi ha prenotato dopo l'inizio:
	 * a chi aveva già prenotato il contratto si propone, non si impone.
	 *
	 * @param array<string,mixed> $b
	 * @return array{mode:string,must:bool}
	 */
	public static function need( array $b ): array {
		$test = str_starts_with( (string) ( $b['uid'] ?? '' ), 'test:' );
		if ( ! self::active() && ! ( $test && Settings::get( 'checkin.contract_test', true ) ) ) {
			return array( 'mode' => '', 'must' => false );
		}
		$ch   = (string) $b['channel'];
		$ch   = in_array( $ch, array( 'airbnb', 'booking', 'vrbo' ), true ) ? $ch : ( in_array( $ch, array( 'direct', 'manual', '' ), true ) ? 'direct' : 'other' );
		$mode = 'other' === $ch ? 'read' : (string) Settings::get( 'checkin.contract_' . $ch, 'read' );
		$from = (string) Settings::get( 'checkin.contract_from', '' );
		$day  = substr( (string) ( $b['booked_at'] ?? '' ), 0, 10 );
		return array( 'mode' => 'off' === $mode ? '' : $mode, 'must' => 'sign' === $mode && ( $test || ( '' !== $from && '' !== $day && $day >= $from ) ) );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	public static function data( array $row ): array {
		$d = json_decode( Crypto::decrypt( (string) ( $row['contract'] ?? '' ) ), true );
		return is_array( $d ) ? $d : array();
	}

	/** @param array<string,mixed> $d */
	private static function save( int $id, array $d ): void {
		Store::put( $id, array( 'contract' => Crypto::encrypt( (string) wp_json_encode( $d, JSON_UNESCAPED_UNICODE ) ) ) );
	}

	/** @param array<string,mixed> $row */
	private static function name( array $row ): string {
		$g = Store::guests( $row )[0] ?? null;
		return $g ? trim( $g['first'] . ' ' . $g['last'] ) : '';
	}

	/** Firmato, o letto, dalla persona che risulta adesso ospite principale. @param array<string,mixed> $row @return array<string,mixed>|null */
	public static function signed( array $row ): ?array {
		$d = self::data( $row )['done'] ?? null;
		$n = self::name( $row );
		return is_array( $d ) && ( '' === $n || $n === $d['name'] ) ? $d : null;
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $row */
	public static function ok( array $b, array $row ): bool {
		$n = self::need( $b );
		if ( ! $n['must'] ) {
			return true;
		}
		$d = self::signed( $row );
		return ( $d && 'sign' === $d['kind'] ) || ! empty( self::data( $row )['waived'] );
	}

	/** Testo con i dati della prenotazione; senza prenotazione è la versione pubblica. @param array<string,mixed>|null $b */
	public static function text( string $l, ?array $b = null, string $guest = '', bool $private = false ): string {
		$l  = 'it' === $l ? 'it' : 'en';
		$it = 'it' === $l;
		$cf = trim( (string) Settings::get( 'checkin.contract_cf', '' ) );
		return strtr(
			self::source( $l ),
			array(
				'{titolare}'     => (string) Settings::get( 'property.owner', '' ),
				'{indirizzo}'    => (string) Settings::get( 'property.address', '' ),
				'{email}'        => (string) Settings::get( 'property.owner_email', '' ),
				'{cf}'           => $private && '' !== $cf ? ( $it ? ', codice fiscale ' : ', Italian tax code ' ) . $cf : '',
				'{casa}'         => (string) Settings::get( 'property.name', 'Casa Volterra' ),
				'{cin}'          => (string) Settings::get( 'property.cin', '' ),
				'{ospite}'       => '' !== $guest ? $guest : ( $it ? 'la persona' : 'the person' ),
				'{arrivo}'       => $b ? GuidePage::date( (string) $b['arrival'], $l ) : ( $it ? 'giorno di arrivo' : 'the arrival day' ),
				'{partenza}'     => $b ? GuidePage::date( (string) $b['departure'], $l ) : ( $it ? 'giorno di partenza' : 'the departure day' ),
				'{ora_arrivo}'   => (string) Settings::get( 'property.checkin_time', '15:00' ),
				'{ora_partenza}' => (string) Settings::get( 'property.checkout_time', '11:00' ),
				'{max}'          => (string) (int) Settings::get( 'property.max_guests', 4 ),
			)
		);
	}

	/** Titoli delle clausole da approvare a parte. @return array<int,string> */
	public static function special( string $text ): array {
		preg_match_all( '/^###\s*(\d+)\.\s*(.+)$/m', $text, $m, PREG_SET_ORDER );
		$want = array_map( 'intval', preg_split( '/\D+/', (string) Settings::get( 'checkin.contract_special', '' ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		$out  = array();
		foreach ( $m as $x ) {
			if ( in_array( (int) $x[1], $want, true ) ) {
				$out[ (int) $x[1] ] = trim( $x[2] );
			}
		}
		return $out;
	}

	public static function html( string $text ): string {
		$h    = '';
		$open = '';
		foreach ( preg_split( '/\R/', $text ) ?: array() as $line ) {
			$line = trim( $line );
			$tag  = str_starts_with( $line, '- ' ) ? 'ul' : ( preg_match( '/^\d+\. /', $line ) ? 'ol' : '' );
			if ( $open !== $tag ) {
				$h   .= ( $open ? "</{$open}>" : '' ) . ( $tag ? "<{$tag}>" : '' );
				$open = $tag;
			}
			if ( '' === $line ) {
				continue;
			}
			if ( $tag ) {
				$h .= '<li>' . esc_html( (string) preg_replace( '/^(?:-|\d+\.) /', '', $line ) ) . '</li>';
			} elseif ( str_starts_with( $line, '###' ) ) {
				$h .= '<h3>' . esc_html( trim( substr( $line, 3 ) ) ) . '</h3>';
			} else {
				$h .= '<p>' . esc_html( $line ) . '</p>';
			}
		}
		return $h . ( $open ? "</{$open}>" : '' );
	}

	/** Frase che accompagna il secondo codice. */
	private static function approval( string $l, string $text ): string {
		$list = array();
		foreach ( self::special( $text ) as $n => $t ) {
			$list[] = $n . ' (' . mb_strtolower( $t ) . ')';
		}
		return ( 'it' === $l ? 'Ai sensi degli articoli 1341 e 1342 del codice civile approvo specificamente le clausole ' : 'Under articles 1341 and 1342 of the Italian Civil Code, I specifically approve clauses ' ) . implode( ', ', $list ) . '.';
	}

	/* ---------- Pagina dell'ospite ---------- */

	/** @param array<string,mixed> $b @param array<string,mixed> $row */
	public static function card( array $b, array $row, callable $t, string $attr, string $lang ): string {
		$need = self::need( $b );
		$name = self::name( $row );
		$l    = 'it' === $lang ? 'it' : 'en';
		$done = self::signed( $row );
		if ( $done && ( 'sign' === $done['kind'] || 'read' === $need['mode'] ) ) {
			return '<p>' . $t( 'sign' === $done['kind'] ? 'ct_done' : 'ct_seen' ) . '</p><details class="more"><summary>' . $t( 'ct_open' ) . '</summary><div class="contract">' . self::html( $done['text'] ) . '</div></details>';
		}
		$text = self::text( $l, $b, $name );
		$h    = '<p>' . $t( 'sign' === $need['mode'] ? 'ct_intro' : 'ct_read_intro' ) . ( 'sign' === $need['mode'] && ! $need['must'] ? ' ' . $t( 'ct_optional' ) : '' ) . '</p>'
			. '<div class="contract" tabindex="0" role="region" aria-label="' . $t( 'step_ct' ) . '" style="max-height:20em;overflow:auto;border:1px solid #cfc8bd;border-radius:8px;padding:0 14px;margin:12px 0">' . self::html( $text ) . '</div>';
		if ( 'it' !== $l ) {
			$h .= '<details class="more"><summary>' . $t( 'ct_italian' ) . '</summary><div class="contract" lang="it">' . self::html( self::text( 'it', $b, $name ) ) . '</div></details>';
		}
		$h .= '<form id="cvm-contract" novalidate ' . $attr . ' data-mode="' . $need['mode'] . '" data-t="' . esc_attr( (string) wp_json_encode( Texts::all( $lang ) ) ) . '"><div class="check"><input type="checkbox" id="ct-ok"><label for="ct-ok">' . $t( 'sign' === $need['mode'] ? 'ct_accept' : 'ct_seen_ok' ) . '</label></div>';
		if ( 'sign' === $need['mode'] ) {
			$h .= '<div class="field"><label for="ct-mail">' . $t( 'ct_email' ) . '</label><small>' . $t( 'ct_email_why' ) . '</small><input id="ct-mail" type="email" autocomplete="email" maxlength="190"></div>'
				. '<div id="ct-codes" hidden><p>' . $t( 'ct_sent' ) . '</p><div class="field"><label for="ct-a">' . $t( 'ct_code_a' ) . '</label><input id="ct-a" inputmode="numeric" autocomplete="one-time-code" maxlength="6"></div>'
				. '<p lang="' . $l . '">' . esc_html( self::approval( $l, $text ) ) . '</p><div class="field"><label for="ct-b">' . $t( 'ct_code_b' ) . '</label><input id="ct-b" inputmode="numeric" autocomplete="off" maxlength="6"></div></div>';
		}
		return $h . '<button type="submit" class="act main">' . $t( 'sign' === $need['mode'] ? 'ct_get' : 'ct_go' ) . '</button> <button type="button" class="link" id="ct-again" hidden>' . $t( 'ct_again' ) . '</button><p class="err" role="alert"></p></form>';
	}

	/** @param array<string,mixed> $b @return string '' se riuscito, altrimenti il codice dell'errore. */
	public static function send( array $b, string $email, string $lang ): string {
		if ( ! is_email( $email ) ) {
			return 'email';
		}
		$id  = (int) $b['id'];
		$key = 'cvm_ct_sends_' . $id;
		$n   = (int) get_transient( $key );
		if ( $n >= self::SENDS ) {
			return 'slow';
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		$row  = Store::get( $id );
		$name = self::name( $row );
		$l    = 'it' === $lang ? 'it' : 'en';
		$text = self::text( $l, $b, $name );
		$a    = (string) random_int( 100000, 999999 );
		do {
			$c = (string) random_int( 100000, 999999 );
		} while ( $c === $a );
		$salt = bin2hex( random_bytes( 16 ) );
		$d    = self::data( $row );
		$d['wait'] = array( 'a' => hash_hmac( 'sha256', 'a' . $a, $salt ), 'b' => hash_hmac( 'sha256', 'b' . $c, $salt ), 'salt' => $salt, 'until' => time() + self::TTL, 'tries' => 0, 'email' => $email, 'name' => $name, 'lang' => $l, 'text' => $text, 'it' => self::text( 'it', $b, $name ), 'sent' => gmdate( 'c' ) );
		self::save( $id, $d );
		$house = (string) Settings::get( 'property.name', 'Casa Volterra' );
		$body  = strtr( Texts::get( 'ct_mail', $lang ), array( '{name}' => $name, '{house}' => $house, '{dates}' => GuidePage::date( (string) $b['arrival'], $lang ) . ' → ' . GuidePage::date( (string) $b['departure'], $lang ), '{a}' => $a, '{b}' => $c ) );
		$body .= "\n\n" . self::approval( $l, $text );
		if ( ! Mailer::plain( $email, $house . ' · ' . Texts::get( 'ct_mail_subject', $lang ), $body ) ) {
			return 'mail';
		}
		return '';
	}

	/** @param array<string,mixed> $b @return string '' se riuscito, altrimenti il codice dell'errore. */
	public static function sign( array $b, string $a, string $c, string $lang ): string {
		$id  = (int) $b['id'];
		$row = Store::get( $id );
		$d   = self::data( $row );
		$w   = $d['wait'] ?? null;
		if ( ! is_array( $w ) || $w['until'] < time() || $w['tries'] >= self::TRIES || $w['name'] !== self::name( $row ) ) {
			return 'code_old';
		}
		$clean = static fn( string $x ): string => (string) preg_replace( '/\D/', '', $x );
		$ok_a  = hash_equals( $w['a'], hash_hmac( 'sha256', 'a' . $clean( $a ), $w['salt'] ) );
		$ok_b  = hash_equals( $w['b'], hash_hmac( 'sha256', 'b' . $clean( $c ), $w['salt'] ) );
		if ( ! $ok_a || ! $ok_b ) {
			++$d['wait']['tries'];
			self::save( $id, $d );
			return 'code';
		}
		self::store( $id, $d, array( 'kind' => 'sign', 'email' => $w['email'], 'sent' => $w['sent'], 'special' => self::special( $w['text'] ), 'approval' => self::approval( $w['lang'], $w['text'] ), 'name' => $w['name'], 'lang' => $w['lang'], 'text' => $w['text'], 'it' => $w['it'] ) );
		$d = self::data( Store::get( $id ) )['done'];
		if ( ! Mailer::plain( $w['email'], Settings::get( 'property.name', 'Casa Volterra' ) . ' · ' . Texts::get( 'ct_copy_subject', $lang ), Texts::get( 'ct_copy', $lang ) . "\n\n" . self::certificate( $d ) . "\n\n" . str_replace( '### ', '', $d['text'] ) . ( 'it' === $d['lang'] ? '' : "\n\n----------\n\n" . str_replace( '### ', '', $d['it'] ) ) ) ) {
			Log::warning( 'checkin', 'Contratto firmato, ma la copia per email non è partita', array( 'booking_id' => $id ) );
		}
		Log::info( 'checkin', 'Contratto firmato dall\'ospite', array( 'booking_id' => $id ) );
		return '';
	}

	/** Presa visione, dove la firma non si può chiedere. @param array<string,mixed> $b */
	public static function read( array $b, string $lang ): void {
		$row  = Store::get( (int) $b['id'] );
		$name = self::name( $row );
		$l    = 'it' === $lang ? 'it' : 'en';
		self::store( (int) $b['id'], self::data( $row ), array( 'kind' => 'read', 'name' => $name, 'lang' => $l, 'text' => self::text( $l, $b, $name ), 'it' => self::text( 'it', $b, $name ) ) );
		Log::info( 'checkin', 'Regole lette dall\'ospite', array( 'booking_id' => (int) $b['id'] ) );
	}

	/** Deciso da chi gestisce: si va avanti senza firma. */
	public static function waive( int $id ): void {
		self::save( $id, array( 'waived' => gmdate( 'c' ) ) + self::data( Store::get( $id ) ) );
	}

	/** @param array<string,mixed> $d @param array<string,mixed> $new */
	private static function store( int $id, array $d, array $new ): void {
		// Una firma precedente non si butta: resta tra le vecchie.
		$old = $d['old'] ?? array();
		if ( ! empty( $d['done'] ) ) {
			$old[] = $d['done'];
		}
		$new += array( 'at' => gmdate( 'c' ), 'ip' => sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ), 'ua' => mb_substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 250 ), 'hash' => hash( 'sha256', $new['it'] . "\n" . $new['text'] ) );
		self::save( $id, array_filter( array( 'done' => $new, 'old' => $old ) ) );
	}

	/** @param array<string,mixed> $d */
	private static function certificate( array $d ): string {
		$when = wp_date( 'd/m/Y H:i:s T', (int) strtotime( $d['at'] ) );
		return 'it' === $d['lang']
			? "Firmato da: {$d['name']}\nEmail che ha ricevuto i codici: {$d['email']}\nData e ora: {$when}\nFirma: due codici usa e getta, uno per il contratto e uno per le clausole approvate a parte\n{$d['approval']}\nImpronta del testo (SHA-256): {$d['hash']}"
			: "Signed by: {$d['name']}\nEmail that received the codes: {$d['email']}\nDate and time: {$when}\nSignature: two one-time codes, one for the contract and one for the clauses approved separately\n{$d['approval']}\nText fingerprint (SHA-256): {$d['hash']}";
	}

	/* ---------- Altre pagine ---------- */

	private static function shell( string $title, string $body, string $lang ): string {
		return '<!doctype html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title><style>body{font:16px/1.6 system-ui,sans-serif;color:#222;max-width:46em;margin:0 auto;padding:24px 18px}h1{font-size:1.6em;line-height:1.25}h3{margin:1.5em 0 .3em}p{margin:.5em 0}.meta{white-space:pre-line;border:1px solid #bbb;padding:12px 16px;overflow-wrap:anywhere}@media print{.no{display:none}}</style></head><body>' . $body . '</body></html>';
	}

	/** Testo pubblico, da mostrare prima della prenotazione e da collegare negli annunci: /?cvm_contratto=1&l=en */
	public static function public_page(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['cvm_contratto'] ) || ( ! self::active() && ! current_user_can( Installer::CAP_MANAGE ) ) ) {
			return;
		}
		$l = isset( $_GET['l'] ) && 'en' === $_GET['l'] ? 'en' : 'it';
		// phpcs:enable
		$text = self::text( $l );
		$t    = 'it' === $l ? array( 'Contratto di soggiorno', 'English', 'en', 'Si firma online durante il check-in, prima dell\'arrivo.' ) : array( 'Holiday rental agreement', 'Italiano', 'it', 'It is signed online during check-in, before arrival.' );
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		echo self::shell( $t[0] . ' · ' . Settings::get( 'property.name', 'Casa Volterra' ), ( self::active() ? '' : '<p class="meta no">Bozza: la vedi solo tu.</p>' ) . '<p class="no"><a href="' . esc_url( add_query_arg( array( 'cvm_contratto' => 1, 'l' => $t[2] ), home_url( '/' ) ) ) . '">' . $t[1] . '</a></p><h1>' . esc_html( $t[0] ) . '</h1><p>' . esc_html( $t[3] ) . '</p>' . self::html( $text ) . '<p><strong>' . esc_html( self::approval( $l, $text ) ) . '</strong></p>', $l ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @param array<string,mixed> $d */
	public static function printable( array $d ): string {
		$cf = trim( (string) Settings::get( 'checkin.contract_cf', '' ) );
		$h  = '<p class="no"><button onclick="print()">Stampa o salva in PDF</button></p><h1>' . ( 'sign' === $d['kind'] ? 'Contratto di soggiorno firmato' : 'Regole lette dall\'ospite' ) . '</h1><div class="meta">';
		$h .= esc_html( 'sign' === $d['kind'] ? self::certificate( $d ) : 'Presa visione di: ' . $d['name'] . "\nData e ora: " . wp_date( 'd/m/Y H:i:s T', (int) strtotime( $d['at'] ) ) . "\nNon è una firma.\nImpronta del testo (SHA-256): " . $d['hash'] );
		$h .= esc_html( "\nIndirizzo di rete: {$d['ip']}\nDispositivo: {$d['ua']}" . ( isset( $d['sent'] ) ? "\nCodici inviati: " . wp_date( 'd/m/Y H:i:s T', (int) strtotime( $d['sent'] ) ) : '' ) . ( '' !== $cf ? "\nCodice fiscale del locatore: {$cf}" : '' ) );
		$h .= '</div>' . self::html( $d['it'] );
		return self::shell( 'Contratto · ' . $d['name'], $h . ( 'it' === $d['lang'] ? '' : '<hr><h2>Versione letta dall\'ospite</h2>' . self::html( $d['text'] ) ), 'it' );
	}

	/** Copia firmata, solo ad archivio aperto. */
	public static function print_page(): void {
		check_admin_referer( 'cvm_contract' );
		$d = current_user_can( Installer::CAP_MANAGE ) && Vault::open() ? ( self::data( Store::get( absint( $_GET['booking'] ?? 0 ) ) )['done'] ?? null ) : null;
		if ( ! $d ) {
			wp_die( 'Contratto non disponibile: apri prima l\'archivio.', 403 );
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::printable( $d ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		$m = array( 'sign' => 'Firma con i codici', 'read' => 'Solo presa visione', 'off' => 'Niente' );
		return array(
			'checkin.contract_on'      => array( 'type' => 'bool', 'default' => false, 'label' => 'Chiedi il contratto nel check-in', 'help' => 'Accendilo solo dopo il via libera dell\'avvocato. Finché nel testo ci sono parti tra [parentesi quadre] non parte.' ),
			'checkin.contract_test'    => array( 'type' => 'bool', 'default' => true, 'label' => 'Mostralo nella prenotazione di prova', 'help' => 'Così lo provi tu, anche da spento. I codici arrivano all\'email che scrivi.' ),
			'checkin.contract_from'    => array( 'type' => 'date', 'default' => '', 'label' => 'Obbligatorio per chi prenota dal', 'help' => 'A chi ha prenotato prima viene proposto, ma non blocca il check-in. Vuoto = mai obbligatorio. Metti il giorno da cui il contratto compare sul sito e negli annunci.' ),
			'checkin.contract_direct'  => array( 'type' => 'select', 'default' => 'sign', 'options' => $m, 'label' => 'Prenotazioni dirette' ),
			'checkin.contract_booking' => array( 'type' => 'select', 'default' => 'read', 'options' => $m, 'label' => 'Booking.com', 'help' => 'La firma va annunciata nella scheda prima della prenotazione.' ),
			'checkin.contract_vrbo'    => array( 'type' => 'select', 'default' => 'read', 'options' => $m, 'label' => 'Vrbo', 'help' => 'Come per Booking.com.' ),
			'checkin.contract_airbnb'  => array( 'type' => 'select', 'default' => 'read', 'options' => $m, 'label' => 'Airbnb', 'help' => 'Per le prenotazioni dal 20 novembre 2026 Airbnb di norma non ammette contratti a parte: passa alla firma solo se l\'avvocato conferma.' ),
			'checkin.contract_special' => array( 'type' => 'text', 'default' => '5, 6, 9, 10, 11, 12', 'label' => 'Clausole da approvare a parte', 'help' => 'I numeri degli articoli, separati da virgola.' ),
			'checkin.contract_cf'      => array( 'type' => 'text', 'default' => '', 'label' => 'Il tuo codice fiscale', 'help' => 'Compare solo nella copia che stampi tu.' ),
			'checkin.contract_it'      => array( 'type' => 'textarea', 'default' => ContractText::IT, 'label' => 'Testo italiano', 'help' => 'È quello che prevale. I titoli cominciano con ###, gli elenchi con un trattino. Le parole tra {graffe} si riempiono da sole.' ),
			'checkin.contract_en'      => array( 'type' => 'textarea', 'default' => ContractText::EN, 'label' => 'Testo inglese', 'help' => 'Lo leggono tutti gli ospiti non italiani, insieme all\'originale.' ),
		);
	}
}
