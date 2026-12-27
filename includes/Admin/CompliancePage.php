<?php
namespace CVM\Admin;

use CVM\Motourist\Client as MClient;
use CVM\Motourist\Service as Motourist;
use CVM\Police\Client;
use CVM\Police\Receipts;
use CVM\Police\Service;
use CVM\Police\Tables;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Parti della pagina Ospiti che riguardano Polizia e Comune. */
final class CompliancePage {

	private static function btn( string $do, string $label, bool $main = false, string $ask = '' ): string {
		return '<button type="button" class="button' . ( $main ? ' button-primary' : '' ) . '" data-police="' . esc_attr( $do ) . '" data-ask="' . esc_attr( $ask ) . '">' . esc_html( $label ) . '</button> ';
	}

	/** Riquadro unico nella scheda dell'ospite: Polizia e Comune, stessi dati, un clic. @param array<string,mixed> $b @param array<string,mixed> $s */
	public static function booking( array $b, array $s ): void {
		if ( ! $s['submitted'] || ! Client::configured() || '' === Tables::updated() ) {
			echo '<section class="cvm-card cvm-section" id="invio"><h2>Polizia e Comune</h2><p>' . ( $s['submitted'] ? 'Prima collega Alloggiati Web: <a href="' . esc_url( admin_url( 'admin.php?page=cvm-checkin&tab=collegamenti' ) ) . '">apri Collegamenti</a>.' : 'L\'ospite non ha ancora inserito i dati.' ) . '</p></section>';
			return;
		}
		$p    = Service::status( $s['row'] );
		$m    = Motourist::status( $b, $s['row'] );
		$pw   = Service::blocker( $b, $s );
		$mw   = Motourist::blocker( $b, $s );
		$on   = MClient::configured();
		$line = static fn( string $who, string $label, bool $ok, string $note ): string => '<p><strong>' . $who . '</strong> <span class="cvm-ci ' . ( $ok ? 'is-ok' : 'is-no' ) . '">' . esc_html( $label ) . '</span> ' . esc_html( $note ) . '</p>';
		echo '<section class="cvm-card cvm-section" id="invio" data-police-booking="' . (int) $b['id'] . '"><h2>Polizia e Comune</h2>';
		echo $line( 'Polizia', Service::LABELS[ $p ], in_array( $p, array( 'sent', 'manual' ), true ), (string) $s['row']['police_note'] ?: $pw ) . $line( 'Comune', $on ? Motourist::LABELS[ $m ] : 'Da collegare', in_array( $m, array( 'sent', 'manual' ), true ), $on ? ( (string) $s['row']['stat_note'] ?: $mw ) : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$bad = array();
		if ( in_array( $p, array( '', 'error' ), true ) ) {
			foreach ( Service::build( $b, $s['row'] )['problems'] as $x ) {
				$bad[ $x['key'] ] = $x;
			}
		}
		if ( $on && in_array( $m, array( '', 'error', 'stale' ), true ) ) {
			foreach ( Motourist::build( $b, $s['row'] )['problems'] as $x ) {
				$bad[ $x['key'] ?: $x['label'] ] ??= $x;
			}
		}
		$fix = false;
		if ( $bad ) {
			echo '<table class="form-table cvm-form-table"><tbody>';
			foreach ( array_values( $bad ) as $i => $x ) {
				$id = 'cvm-fix-' . $i;
				echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $x['label'] ) . '</label></th><td>';
				if ( $x['options'] ) {
					echo '<select id="' . esc_attr( $id ) . '" data-fix="' . esc_attr( $x['key'] ) . '"><option value="">Scegli…</option>';
					foreach ( $x['options'] as [ $c, $l ] ) {
						echo '<option value="' . esc_attr( $c ) . '">' . esc_html( $l ) . '</option>';
					}
					echo '</select>';
				} elseif ( '' !== $x['key'] ) {
					echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" data-fix="' . esc_attr( $x['key'] ) . '">';
				}
				$fix = $fix || '' !== $x['key'];
				echo '<p class="description">L\'ospite ha scritto: ' . esc_html( $x['value'] ) . '</p></td></tr>';
			}
			echo '</tbody></table>';
		}
		$h    = $fix ? self::btn( 'fix', 'Salva correzioni', true ) : '';
		$to   = array_keys( array_filter( array( 'Polizia' => '' === $pw, 'Comune' => '' === $mw ) ) );
		$h   .= ! $bad && $to ? self::btn( 'send', 'Controlla e invia a ' . implode( ' e ', $to ), true, 'I dati vengono controllati e trasmessi a ' . implode( ' e ', $to ) . '. Alla Polizia l\'invio non si può annullare. Continuare?' ) : '';
		$real = ! Service::is_test( $b ) && $b['arrival'] <= Util::today();
		$more = '';
		if ( in_array( $p, array( 'uncertain', 'manual' ), true ) ) {
			$more .= self::btn( 'retry', 'Polizia: non risulta, reinvia', false, 'Hai controllato su Alloggiati Web che questa schedina non c\'è?' );
		}
		if ( $real && in_array( $p, array( '', 'error', 'uncertain', 'partial' ), true ) ) {
			$more .= self::btn( 'manual', 'Polizia: l\'ho già inviata', false, 'Segnare la schedina come già inviata alla Polizia?' );
		}
		if ( $on && $real && in_array( $m, array( '', 'error', 'uncertain' ), true ) ) {
			$more .= self::btn( 'stat-manual', 'Comune: l\'ho già inserita', false, 'Segnare questo soggiorno come già inserito su Motourist?' );
		}
		if ( $on && in_array( $m, array( 'uncertain', 'manual' ), true ) ) {
			$more .= self::btn( 'stat-retry', 'Comune: non risulta, reinvia', false, 'Hai controllato su Motourist che questo soggiorno non c\'è?' );
		}
		if ( $on && in_array( $m, array( 'sent', 'stale' ), true ) ) {
			$more .= self::btn( 'stat-remove', 'Comune: togli', false, 'Togliere questo soggiorno da Motourist? Serve se la prenotazione è stata cancellata.' );
		}
		echo '<p>' . $h . '</p>' . ( $more ? '<details><summary>Altre azioni</summary><p>' . $more . '</p></details>' : '' ) . '<p class="cvm-result" aria-live="polite"></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function ricevute(): void {
		$all  = Receipts::all();
		$miss = Receipts::missing();
		echo '<section class="cvm-card cvm-section" data-police-booking="0"><h2>Ricevute della Polizia</h2><p>Una per ogni giorno di invio. Il plugin le scarica da solo il giorno dopo e non le cancella mai.</p>';
		if ( $miss ) {
			echo '<p><strong>Ancora da scaricare:</strong> ' . esc_html( implode( ', ', array_map( static fn( $d ) => Util::format_date_it( $d, false ), $miss ) ) ) . '</p>';
		}
		if ( Client::configured() ) {
			echo '<p>' . self::btn( 'receipts', 'Recupera gli ultimi 30 giorni' ) . '</p><p class="description">Trova anche le ricevute degli invii fatti dal portale o con MyVikey.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<p class="cvm-result" aria-live="polite"></p>';
		$link  = static fn( array $a ): string => wp_nonce_url( add_query_arg( array( 'action' => 'cvm_receipt' ) + $a, admin_url( 'admin-post.php' ) ), 'cvm_receipt' );
		$years = array();
		foreach ( $all as $d => $r ) {
			$years[ substr( $d, 0, 4 ) ][ $d ] = $r;
		}
		if ( ! $all ) {
			echo '<p>Ancora nessuna ricevuta.</p>';
		}
		foreach ( $years as $y => $list ) {
			echo '<h3>' . (int) $y . ( class_exists( 'ZipArchive' ) ? ' <a class="button" href="' . esc_url( $link( array( 'year' => $y ) ) ) . '">Scarica tutto l\'anno</a>' : '' ) . '</h3><table class="widefat striped"><thead><tr><th>Giorno di invio</th><th>Salvata il</th><th></th></tr></thead><tbody>';
			foreach ( $list as $d => $r ) {
				echo '<tr><td>' . esc_html( Util::format_date_it( (string) $d ) ) . '</td><td>' . esc_html( Util::format_date_it( substr( (string) $r['fetched_at'], 0, 10 ), false ) ) . '</td><td><a href="' . esc_url( $link( array( 'day' => $d ) ) ) . '">Scarica PDF</a></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</section>';
	}

	public static function collegamenti(): void {
		echo '<section class="cvm-card cvm-section"><h2>Alloggiati Web</h2><p>Servono utente, password e WSKEY. La WSKEY si genera sul portale, nel menu <em>Account → Chiave Web Service</em>.</p>';
		Form::open( 'police', array( 'police.user', 'police.mode' ), 'cvm-checkin&tab=collegamenti' );
		Form::table( array( 'police.user', 'police.mode' ) );
		Form::close( 'Salva' );
		echo '<form class="cvm-police-keys" autocomplete="off"><table class="form-table cvm-form-table"><tbody>';
		foreach ( array( 'password' => 'Password', 'wskey' => 'WSKEY' ) as $k => $l ) {
			echo '<tr><th><label for="cvm-police-' . esc_attr( $k ) . '">' . esc_html( $l ) . '</label></th><td><input type="password" class="regular-text" id="cvm-police-' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" autocomplete="new-password" placeholder="' . ( Secrets::has( 'police_' . $k ) ? 'Salvata. Lascia vuoto per non cambiare' : '' ) . '"></td></tr>';
		}
		echo '</tbody></table><p><button class="button button-primary">Salva password e WSKEY</button></p><p class="cvm-result" aria-live="polite"></p></form></section>';
		if ( Client::configured() ) {
			$t = Tables::updated();
			echo '<section class="cvm-card cvm-section" data-police-booking="0"><h2>Prova del collegamento</h2><p>' . self::btn( 'connect', 'Prova e scarica le tabelle', '' === $t ) . '</p><p class="description">Non trasmette nessuna schedina. ' . ( $t ? 'Tabelle aggiornate il ' . esc_html( Util::format_date_it( substr( $t, 0, 10 ), false ) ) . '.' : 'Le tabelle di comuni e Stati servono per compilare le schedine.' ) . '</p><p class="cvm-result" aria-live="polite"></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		$real = MClient::configured() && ! \CVM\Motourist\Certification::sandbox();
		echo '<section class="cvm-card cvm-section"><h2>Comune: Motourist</h2><p>Manda statistiche e imposta di soggiorno con gli stessi dati della Polizia.</p>';
		if ( $real ) {
			echo '<p><strong>🟢 Collegato.</strong> Struttura ' . esc_html( (string) Settings::get( 'motourist.structure', '' ) ) . '.</p><div data-police-booking="0"><p>' . self::btn( 'motourist-connect', 'Prova il collegamento', true ) . '</p><p class="description">Legge solo le esenzioni del Comune: non trasmette nulla.</p><p class="cvm-result" aria-live="polite"></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<details><summary>Cambia i codici del canale</summary>';
		} else {
			echo '<p><strong>🟠 Non ancora collegato.</strong> Servono cinque dati: due sono su Motourist, tre su Unicom.</p>';
		}
		echo '<form class="cvm-police-keys" data-do="motourist-setup" autocomplete="off">';
		$row = static function ( string $k, string $type, string $label, string $help, string $val, string $extra ): void {
			echo '<tr><th><label for="cvm-mts-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input type="' . esc_attr( $type ) . '" class="regular-text" id="cvm-mts-' . esc_attr( $k ) . '" name="' . esc_attr( $k ) . '" value="' . esc_attr( $val ) . '" autocomplete="' . ( 'password' === $type ? 'new-password' : 'off' ) . '" aria-describedby="cvm-mts-' . esc_attr( $k ) . '-d"' . $extra . '><p class="description" id="cvm-mts-' . esc_attr( $k ) . '-d">' . esc_html( $help ) . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		};
		$keep = ' placeholder="Salvata. Lascia vuoto per non cambiare"';
		$val  = static fn( string $k ): string => $real ? (string) Settings::get( 'motourist.' . $k, '' ) : '';
		echo '<h3>Da Motourist</h3><p>Sono nella tabella dove hai scelto Casa Volterra Manager: <em>Webcheckin → Utilità → Gestionali</em>.</p><table class="form-table cvm-form-table"><tbody>';
		$row( 'id', 'text', '1 · Hotel / ID Struttura Ricettiva', 'La prima colonna della tabella.', $val( 'structure' ), '' );
		$row( 'key', 'password', '2 · Password', 'La seconda colonna, accanto all\'ID. Se lasci vuote la 1 e la 2, il plugin prova a prenderle da Unicom.', '', $real ? $keep : '' );
		echo '</tbody></table><h3>Da Unicom</h3><p>Apri la <a href="https://ws.unicom.uno/certif/dashboard.php" target="_blank" rel="noopener">Dashboard di Unicom</a> e cerca la parte <strong>Produzione</strong>. Quella chiamata <em>sandbox</em> è solo per le prove: non usarla.</p><table class="form-table cvm-form-table"><tbody>';
		$row( 'url', 'url', '3 · Indirizzo', 'Inizia con https:// e finisce con .php. Se inizia con https://ws2 è quello di prova: non va bene.', $val( 'url' ), ' required' );
		$row( 'user', 'text', '4 · Utente del canale', 'Se finisce con _stg è quello di prova: non va bene.', $val( 'channel' ), ' required' );
		$row( 'pass', 'password', '5 · Password del canale', 'È scritta accanto all\'utente del canale. Non è la password con cui entri su Unicom.', '', $real ? $keep : ' required' );
		echo '</tbody></table><p><button class="button button-primary button-hero">Collega Motourist</button></p><p class="description">Salva tutto e prova subito il collegamento. Non viene inviato nessun ospite.</p><p class="cvm-result" aria-live="polite"></p></form>' . ( $real ? '</details>' : '' );
		$p = array_keys( Motourist::schema() );
		$r = Motourist::rules();
		echo '<details><summary>Imposta, esenzioni e statistiche</summary>';
		Form::open( 'motourist', array_slice( $p, 3 ), 'cvm-checkin&tab=collegamenti' );
		echo ( $r ? '<p class="description">Codici pubblicati dal Comune: ' . esc_html( implode( ' · ', array_map( static fn( $k, $v ) => "{$k} = {$v}", array_keys( $r ), $r ) ) ) . '</p>' : '' );
		Form::table( array_slice( $p, 3 ) );
		Form::close( 'Salva' );
		echo '</details>';
		if ( MClient::configured() && ! $real ) {
			echo '<details><summary>Vecchie prove di certificazione (già superate, non servono più)</summary>';
			\CVM\Motourist\Certification::render();
			echo '</details>';
		}
		if ( $real ) {
			echo '<div data-police-booking="0"><h3>Mese senza ospiti</h3><p><label for="cvm-mt-month">Mese</label> <input type="month" id="cvm-mt-month" data-send="month" max="' . esc_attr( gmdate( 'Y-m', (int) strtotime( substr( Util::today(), 0, 8 ) . '01 -1 day UTC' ) ) ) . '"> ' . self::btn( 'month-empty', 'Dichiara', false, 'Dichiarare al Comune che in quel mese non c\'era nessuno?' ) . self::btn( 'month-undo', 'Annulla dichiarazione', false, 'Togliere la dichiarazione di quel mese?' ) . '</p><p class="cvm-result" aria-live="polite"></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</section>';
	}
}
