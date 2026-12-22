<?php
namespace CVM\Admin;

use CVM\Tv\Service;
use CVM\Tv\Source;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → ScreenTV: chi fa funzionare la TV, confronto e passaggio. */
final class TvPage {

	private static function day( string $d ): string {
		return wp_date( 'j F', (int) strtotime( $d . ' 12:00 UTC' ) );
	}

	public static function render(): void {
		$e = Service::engine();
		$f = Service::files();
		$p = Service::last_photo();
		$c = Service::last_check();
		echo '<div class="wrap cvm-wrap cvm-tv"><div class="cvm-head"><h1 class="cvm-title">ScreenTV</h1><span class="cvm-subtitle">La TV dell\'appartamento</span></div><hr class="wp-header-end">';

		echo '<section class="cvm-card cvm-section"><h2>' . esc_html( array( 'old' => 'La TV usa ancora il vecchio plugin', 'new' => 'La TV usa Casa Volterra Manager', 'none' => 'Nessuno fa funzionare la TV' )[ $e ] ) . '</h2>';
		$n = array();
		foreach ( Service::counts() as $k => $v ) {
			$n[] = $v . ' ' . $k;
		}
		if ( 'none' !== $e ) {
			echo '<p>' . esc_html( implode( ', ', $n ) ) . '. <a href="' . esc_url( admin_url( 'edit.php?post_type=cv_tv_screen' ) ) . '">Schermate</a> · <a href="' . esc_url( admin_url( 'edit.php?post_type=cv_tv_screen&page=cv-tv-settings' ) ) . '">Impostazioni della TV</a></p>';
		}
		if ( 'old' === $e ) {
			echo '<p>La copia qui dentro è spenta. Userà le stesse schermate, impostazioni, indirizzo e chiave: sul Raspberry non dovrebbe servire nessuna modifica.</p>';
		}
		if ( $f['found'] ) {
			echo '<p>' . ( $f['same'] ? '✓ Codice uguale al vecchio plugin: ' . (int) $f['count'] . ' file confrontati.' : '<strong style="color:#b32d2e">Il codice non è uguale</strong> al vecchio plugin: ' . esc_html( implode( ', ', $f['diff'] ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</section>';

		if ( 'new' !== $e ) {
			$w    = array_map( static fn( $x ) => $x['from'] === $x['to'] ? 'il ' . self::day( $x['from'] ) : 'dal ' . self::day( $x['from'] ) . ' al ' . self::day( $x['to'] ), Service::windows() );
			$busy = Service::busy();
			echo '<section class="cvm-card cvm-section"><h2>Il passaggio</h2><p>Da fare a casa vuota, con qualcuno davanti alla TV. Giorni senza ospiti: <strong>' . esc_html( $w ? implode( ', ', $w ) : 'nessuno nei prossimi 60 giorni' ) . '</strong>.</p>';
			echo '<p>Il pulsante fotografa quello che la TV riceve ora, spegne il vecchio plugin, accende il nuovo e confronta. Il vecchio resta installato, per poter tornare indietro.</p>';
			echo '<p><button type="button" class="button button-primary" data-tv="new" data-ask="' . esc_attr( ( '' !== $busy ? $busy . ' Meglio aspettare. ' : '' ) . 'Passare la TV al nuovo plugin?' ) . '"' . ( $f['found'] && ! $f['same'] ? ' disabled' : '' ) . '>Passa la TV al nuovo</button> ' . ( 'old' === $e ? '<button type="button" class="button" data-tv="photo">Solo fotografia di prova</button>' : '' ) . '</p>';
			if ( 'none' === $e && $f['found'] ) {
				echo '<p><button type="button" class="button" data-tv="old" data-ask="Riaccendere il vecchio plugin?">Riaccendi il vecchio</button></p>';
			}
			if ( $p ) {
				echo '<p class="description">Ultima fotografia: ' . esc_html( wp_date( 'j M Y, H:i', (int) $p['ts'] ) ) . ', ' . count( $p['probes'] ) . ' controlli' . ( $p['bad'] ? '. <strong>Problemi:</strong> ' . esc_html( implode( '; ', $p['bad'] ) ) : ', tutti a posto' ) . '.</p>';
			}
			echo '<p class="cvm-result" aria-live="polite"></p></section>';
		} else {
			echo '<section class="cvm-card cvm-section"><h2>Se qualcosa non va</h2><p>' . ( $f['found'] ? '<button type="button" class="button" data-tv="old" data-ask="Tornare al vecchio plugin?">Torna al vecchio</button> <button type="button" class="button" data-tv="check">Ripeti il confronto</button></p><p class="description">Le impostazioni sono le stesse: tornando indietro non si perde nulla.' : 'Il vecchio plugin non è più installato.' ) . '</p>';
			echo '<p>Sulla TV guarda: schermata di benvenuto, frecce e OK del telecomando, Netflix, Kodi, ricerca, Sofia.</p><p class="cvm-result" aria-live="polite"></p></section>';
		}

		if ( $c ) {
			echo '<section class="cvm-card cvm-section"><h2>' . ( $c['ok'] ? '✓ Ultimo confronto: tutto uguale' : 'Ultimo confronto: ci sono differenze' ) . '</h2><p class="description">' . esc_html( wp_date( 'j M Y, H:i', (int) $c['ts'] ) ) . '. Subito dopo il passaggio deve essere tutto uguale. Nei giorni seguenti è normale che cambi ciò che dipende dall\'ospite e dall\'ora.</p><table class="widefat striped"><tbody>';
			foreach ( $c['rows'] as $r ) {
				echo '<tr><td>' . ( $r['ok'] ? '✓' : '<strong style="color:#b32d2e">✕</strong>' ) . ' ' . esc_html( $r['name'] ) . '</td><td>' . esc_html( $r['note'] ) . '</td></tr>';
			}
			echo '</tbody></table></section>';
		}
		self::source( 'new' === $e );
		echo '</div>';
	}

	private static function source( bool $ready ): void {
		$on = $ready && Source::on();
		echo '<section class="cvm-card cvm-section" id="ospiti"><h2>' . ( $on ? 'Gli ospiti sulla TV arrivano da questo plugin' : 'Gli ospiti sulla TV arrivano da Smoobu' ) . '</h2>';
		if ( $on ) {
			echo '<p>Nome, date e guida si aggiornano da soli, senza Smoobu. <button type="button" class="button" data-tv="source-smoobu" data-ask="Tornare a leggere Smoobu?">Torna a Smoobu</button></p></section>';
			return;
		}
		echo '<p>Qui sotto vedi cosa mostra la TV ora e cosa mostrerebbe con le prenotazioni di questo plugin. Va cambiato <strong>prima di disdire Smoobu</strong>.</p>';
		$rows = Source::compare();
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th></th><th></th><th>Ora, da Smoobu</th><th>Da questo plugin</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				echo '<tr><td>' . esc_html( $r['who'] ) . '</td><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( $r['now'] ?: '—' ) . '</td><td>' . ( $r['same'] ? '✓ ' : '<strong style="color:#996800">≠</strong> ' ) . esc_html( $r['new'] ?: '—' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p class="cvm-muted">Nessun ospite in casa o in arrivo.</p>';
		}
		echo '<p style="margin-top:12px"><button type="button" class="button" data-tv="source-plugin" data-ask="Prendere gli ospiti da questo plugin?"' . disabled( $ready, false, false ) . '>Prendi gli ospiti da qui</button> ' . ( $ready ? '' : '<span class="description">Si può premere solo dopo il passaggio della TV.</span>' ) . '</p></section>';
	}
}
