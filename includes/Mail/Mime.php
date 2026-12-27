<?php
namespace CVM\Mail;

defined( 'ABSPATH' ) || exit;

/** Da un messaggio grezzo a testo leggibile e allegati. */
final class Mime {

	/** @return array<string,string> nomi minuscoli */
	private static function headers( string $h ): array {
		$o = array();
		foreach ( explode( "\n", (string) preg_replace( '/\r?\n[ \t]+/', ' ', str_replace( "\r\n", "\n", $h ) ) ) as $l ) {
			$x = explode( ':', $l, 2 );
			if ( 2 === count( $x ) && ! isset( $o[ strtolower( trim( $x[0] ) ) ] ) ) {
				$o[ strtolower( trim( $x[0] ) ) ] = trim( $x[1] );
			}
		}
		return $o;
	}

	public static function word( string $v ): string {
		$v = (string) preg_replace( '/\?=\s+=\?/', '?==?', $v );
		$v = (string) preg_replace_callback(
			'/=\?([^?*]+)(?:\*[^?]*)?\?([QB])\?([^?]*)\?=/i',
			static fn( $m ) => self::utf8( 'B' === strtoupper( $m[2] ) ? (string) base64_decode( $m[3] ) : quoted_printable_decode( str_replace( '_', ' ', $m[3] ) ), $m[1] ),
			$v
		);
		return trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_check_invalid_utf8( $v, true ) ) );
	}

	private static function utf8( string $v, string $set ): string {
		$set = strtolower( trim( $set, "\"' " ) );
		if ( '' !== $set && 'utf-8' !== $set && 'us-ascii' !== $set ) {
			$c = @iconv( $set, 'UTF-8//IGNORE', $v ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$v = false === $c ? mb_convert_encoding( $v, 'UTF-8', 'ISO-8859-1' ) : $c;
		}
		return mb_check_encoding( $v, 'UTF-8' ) ? $v : mb_convert_encoding( $v, 'UTF-8', 'ISO-8859-1' );
	}

	private static function param( string $h, string $p ): string {
		if ( preg_match( '/;\s*' . $p . '\*(?:0\*)?=\s*"?([\w-]*)\'[^\']*\'([^;"]+)/i', $h, $m ) ) {
			return self::utf8( rawurldecode( $m[2] ), $m[1] );
		}
		return preg_match( '/;\s*' . $p . '\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]+))/i', $h, $m ) ? stripslashes( '' !== $m[1] ? $m[1] : ( $m[2] ?? '' ) ) : '';
	}

	/** @return array{0:string,1:string} nome, indirizzo */
	public static function address( string $v ): array {
		if ( preg_match( '/^(.*?)<\s*([^<>\s]+@[^<>\s]+)\s*>/s', $v, $m ) ) {
			return array( trim( self::word( trim( $m[1], " \"\t" ) ), ' "' ), strtolower( sanitize_email( $m[2] ) ) );
		}
		return array( '', preg_match( '/[^\s<>,;"]+@[^\s<>,;"]+/', $v, $m ) ? strtolower( sanitize_email( $m[0] ) ) : '' );
	}

	/** @return array<string,mixed> */
	public static function parse( string $raw ): array {
		$x = preg_split( '/\r?\n\r?\n/', $raw, 2 );
		$h = self::headers( $x[0] );
		$o = array( 'text' => '', 'html' => '', 'files' => array() );
		self::part( $h, $x[1] ?? '', $o, 0 );
		$t           = '' !== trim( $o['text'] ) ? $o['text'] : self::plain( $o['html'] );
		[ $n, $a ]   = self::address( $h['from'] ?? '' );
		[ , $reply ] = self::address( $h['reply-to'] ?? '' );
		[ , $to ]    = self::address( $h['to'] ?? '' );
		$ts          = strtotime( (string) preg_replace( '/\s*\([^)]*\)\s*$/', '', $h['date'] ?? '' ) );
		return array(
			'from_name' => mb_substr( $n, 0, 150 ),
			'from'      => $a,
			'reply'     => is_email( $reply ) ? $reply : $a,
			'to'        => $to,
			'subject'   => mb_substr( self::word( $h['subject'] ?? '' ), 0, 250 ),
			'msgid'     => preg_match( '/<[^<>\s]{3,240}>/', $h['message-id'] ?? '', $m ) ? $m[0] : '',
			'time'      => $ts && $ts <= time() + HOUR_IN_SECONDS ? $ts : time(),
			'auto'      => ! empty( $h['list-unsubscribe'] ) || ! empty( $h['list-id'] ) || preg_match( '/auto-(generated|replied|notified)/i', $h['auto-submitted'] ?? '' ) || preg_match( '/bulk|list|junk/i', $h['precedence'] ?? '' ) || preg_match( '/^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounce)/i', $a ),
			'body'      => trim( mb_substr( (string) preg_replace( "/\n{3,}/", "\n\n", (string) preg_replace( '/[ \t\x{00A0}\x{200B}-\x{200F}\x{034F}\x{00AD}\x{FEFF}]+$/mu', '', str_replace( array( "\r\n", "\r", "\0" ), array( "\n", "\n", '' ), $t ) ) ), 0, 60000 ) ),
			'files'     => $o['files'],
		);
	}

	/** @param array<string,string> $h @param array<string,mixed> $o */
	private static function part( array $h, string $b, array &$o, int $deep ): void {
		$ct   = $h['content-type'] ?? 'text/plain';
		$type = strtolower( trim( explode( ';', $ct )[0] ) );
		if ( str_starts_with( $type, 'multipart/' ) && $deep < 8 ) {
			$d = self::param( $ct, 'boundary' );
			if ( '' === $d ) {
				return;
			}
			$x = preg_split( '/(?:^|\r?\n)--' . preg_quote( $d, '/' ) . '(?:--)?[ \t]*(?:\r?\n|$)/', $b );
			foreach ( array_slice( $x ? $x : array(), 1, 60 ) as $p ) {
				if ( '' !== trim( $p ) ) {
					$y = str_starts_with( ltrim( $p, "\r" ), "\n" ) ? array( '', $p ) : preg_split( '/\r?\n\r?\n/', $p, 2 );
					self::part( self::headers( $y[0] ), $y[1] ?? '', $o, $deep + 1 );
				}
			}
			return;
		}
		$enc  = strtolower( trim( $h['content-transfer-encoding'] ?? '' ) );
		$b    = 'base64' === $enc ? (string) base64_decode( (string) preg_replace( '/[^A-Za-z0-9+\/=]/', '', $b ) ) : ( 'quoted-printable' === $enc ? quoted_printable_decode( $b ) : $b );
		$disp = $h['content-disposition'] ?? '';
		$name = self::word( self::param( $disp, 'filename' ) ?: self::param( $ct, 'name' ) );
		if ( '' !== $name || preg_match( '/^attachment/i', $disp ) || ! preg_match( '#^text/(plain|html)$#', $type ) ) {
			if ( ! ( preg_match( '#^image/#', $type ) && ! empty( $h['content-id'] ) && ! preg_match( '/^attachment/i', $disp ) ) && 'message/delivery-status' !== $type ) {
				$name         = sanitize_file_name( '' !== $name ? $name : 'allegato' );
				$o['files'][] = array( 'name' => '' !== $name ? $name : 'allegato', 'data' => $b );
			}
			return;
		}
		$k        = 'text/html' === $type ? 'html' : 'text';
		$o[ $k ] .= ( '' === $o[ $k ] ? '' : "\n\n" ) . self::utf8( $b, self::param( $ct, 'charset' ) );
	}

	private static function plain( string $h ): string {
		$h = (string) preg_replace( '#<(style|script|head|title)\b.*?</\1>|<!--.*?-->#is', '', $h );
		$h = (string) preg_replace( '/\s+/', ' ', $h );
		$h = (string) preg_replace( '#<(?:br|/p|/div|/tr|/h[1-6]|/li|/blockquote)\b[^>]*>#i', "\n", $h );
		$h = (string) preg_replace( '#<(?:p|h[1-6]|blockquote)\b[^>]*>#i', "\n", $h );
		return (string) preg_replace( '/^[ \t]+/m', '', html_entity_decode( wp_strip_all_tags( $h ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/** Solo quello che è stato scritto adesso, senza il messaggio citato sotto. */
	public static function fresh( string $b ): string {
		$re = array(
			'/^\s*(On|Le|Am|El|Op) .{6,200}(wrote|écrit|schrieb|escribió|schreef)\b[^\n]{0,120}:/msu',
			'/^\s*(Il|Il giorno) .{6,200}ha scritto:/msu',
			'/^\s*-{2,}\s*(Original Message|Messaggio originale|Ursprüngliche Nachricht|Message d\'origine|Forwarded message)\s*-{2,}/miu',
			'/^\s*_{10,}\s*$/m',
			'/^\s*(From|Da|Von|De):\s.{3,200}\n\s*(Sent|Inviato|Gesendet|Envoyé|Date|Data|To|A):/miu',
			'/^(>.*\n?){2,}/m',
		);
		$at = strlen( $b );
		foreach ( $re as $r ) {
			if ( preg_match( $r, $b, $m, PREG_OFFSET_CAPTURE ) ) {
				$at = min( $at, $m[0][1] );
			}
		}
		$f = trim( substr( $b, 0, $at ) );
		return '' !== $f ? $f : $b;
	}
}
