<?php
namespace CVM\Mail;

defined( 'ABSPATH' ) || exit;

/** Lettura di una casella IMAP con le sole funzioni di rete di PHP: l'estensione imap non c'è più da PHP 8.4. */
final class Imap {

	/** @var resource */
	private $s;
	private int $n = 0;

	public function __construct( string $server, string $user, string $pass, int $wait = 12 ) {
		$s = @stream_socket_client( $server, $no, $err, $wait ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $s ) {
			throw new \RuntimeException( 'Il server della posta non risponde.' );
		}
		stream_set_timeout( $s, $wait );
		$this->s = $s;
		if ( ! str_starts_with( $this->line(), '* OK' ) ) {
			throw new \RuntimeException( 'Il server della posta ha rifiutato il collegamento.' );
		}
		try {
			$this->cmd( 'LOGIN ' . self::q( $user ) . ' ' . self::q( $pass ) );
		} catch ( \RuntimeException $e ) {
			throw new \RuntimeException( 'La casella o la password non sono giuste.' );
		}
	}

	public function close(): void {
		if ( is_resource( $this->s ) ) {
			@fwrite( $this->s, "Z LOGOUT\r\n" ); // phpcs:ignore
			fclose( $this->s ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}

	private static function q( string $v ): string {
		return '"' . addcslashes( str_replace( array( "\r", "\n" ), '', $v ), '"\\' ) . '"';
	}

	private function line(): string {
		$l = '';
		do {
			$p = fgets( $this->s, 8192 );
			if ( false === $p ) {
				throw new \RuntimeException( 'Il server della posta ha interrotto la risposta.' );
			}
			$l .= $p;
		} while ( ! str_ends_with( $p, "\n" ) );
		return rtrim( $l, "\r\n" );
	}

	private function read( int $n ): string {
		$o = '';
		while ( strlen( $o ) < $n ) {
			$p = fread( $this->s, min( 65536, $n - strlen( $o ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $p || '' === $p ) {
				throw new \RuntimeException( 'Il server della posta ha interrotto la risposta.' );
			}
			$o .= $p;
		}
		return $o;
	}

	/** @return array<int,array{0:string,1:string[]}> righe della risposta, con i blocchi di testo che contengono */
	private function cmd( string $c, ?string $data = null ): array {
		$t = 'A' . ( ++$this->n );
		fwrite( $this->s, "{$t} {$c}\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$out = array();
		while ( true ) {
			$l   = $this->line();
			$lit = array();
			while ( preg_match( '/\{(\d+)\}$/', $l, $m ) ) {
				if ( (int) $m[1] > 40 * MB_IN_BYTES ) {
					throw new \RuntimeException( 'Messaggio troppo grande.' );
				}
				$lit[] = $this->read( (int) $m[1] );
				$l     = substr( $l, 0, -strlen( $m[0] ) ) . $this->line();
			}
			if ( null !== $data && str_starts_with( $l, '+' ) ) {
				fwrite( $this->s, $data . "\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$data = null;
				continue;
			}
			if ( str_starts_with( $l, $t . ' ' ) ) {
				if ( ! str_starts_with( $l, $t . ' OK' ) ) {
					throw new \RuntimeException( 'La casella ha risposto: ' . substr( $l, strlen( $t ) + 1, 120 ) );
				}
				return $out;
			}
			$out[] = array( $l, $lit );
		}
	}

	/** Apre la posta in arrivo. @return int numero che cambia se la casella viene ricreata */
	public function inbox(): int {
		foreach ( $this->cmd( 'SELECT INBOX' ) as [ $l ] ) {
			if ( preg_match( '/UIDVALIDITY (\d+)/', $l, $m ) ) {
				return (int) $m[1];
			}
		}
		return 1;
	}

	/** @return int[] */
	public function search( string $q ): array {
		$o = array();
		foreach ( $this->cmd( 'UID SEARCH ' . $q ) as [ $l ] ) {
			if ( preg_match( '/^\* SEARCH ([\d ]+)/', $l, $m ) ) {
				$o = array_merge( $o, array_map( 'intval', explode( ' ', trim( $m[1] ) ) ) );
			}
		}
		sort( $o );
		return $o;
	}

	public function get( int $uid, int $max = 0 ): string {
		foreach ( $this->cmd( "UID FETCH {$uid} (BODY.PEEK[]" . ( $max ? "<0.{$max}>" : '' ) . ')' ) as [ , $lit ] ) {
			if ( $lit ) {
				return $lit[0];
			}
		}
		return '';
	}

	/** @param int[] $uids */
	public function seen( array $uids ): void {
		if ( $uids ) {
			$this->cmd( 'UID STORE ' . implode( ',', array_map( 'intval', $uids ) ) . ' +FLAGS.SILENT (\Seen)' );
		}
	}

	/** Mette una copia nella cartella della posta inviata. */
	public function sent( string $mime ): void {
		$box = '';
		foreach ( $this->cmd( 'LIST "" "*"' ) as [ $l, $lit ] ) {
			if ( preg_match( '/^\* LIST \(([^)]*)\) (?:"[^"]*"|NIL) (.+)$/', $l, $m ) ) {
				$name = $lit[0] ?? trim( stripslashes( trim( $m[2], '"' ) ) );
				if ( false !== stripos( $m[1], '\Sent' ) ) {
					$box = $name;
					break;
				}
				if ( preg_match( '/(^|[.\/])(sent|sent items|sent messages|inviati|posta inviata)$/i', $name ) ) {
					$box = $name;
				}
			}
		}
		if ( '' !== $box ) {
			$this->cmd( 'APPEND ' . self::q( $box ) . ' (\Seen) {' . strlen( $mime ) . '}', $mime );
		}
	}
}
