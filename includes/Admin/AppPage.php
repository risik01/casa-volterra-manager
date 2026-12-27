<?php
namespace CVM\Admin;

use CVM\App\Module;
use CVM\App\Rest;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → App per il telefono: come si installa, quali avvisi, quali dispositivi. */
final class AppPage {

	public static function render(): void {
		$url = Module::url();
		$p   = array_keys( Module::schema() );
		echo '<div class="wrap cvm-wrap"><div class="cvm-head"><h1 class="cvm-title">App per il telefono</h1><span class="cvm-subtitle">Oggi, messaggi, ospiti e calendario, con le notifiche</span></div><hr class="wp-header-end">';
		echo '<section class="cvm-card cvm-section"><h2>Mettila sul telefono</h2><div style="display:flex;gap:28px;flex-wrap:wrap;align-items:flex-start"><div data-app-qr="' . esc_attr( $url ) . '" style="width:190px;background:#fff"></div><ol style="flex:1;min-width:260px;margin-top:0"><li>Inquadra il codice con la fotocamera. Su iPhone aprilo con <strong>Safari</strong>, su Android con <strong>Chrome</strong>.</li><li>iPhone: tasto <strong>Condividi</strong>, poi <strong>Aggiungi alla schermata Home</strong>. Android: menu <strong>⋮</strong>, poi <strong>Aggiungi a schermata Home</strong> o <strong>Installa app</strong>.</li><li>Apri l\'app dalla nuova icona ed entra con password e codice, come sul sito.</li><li>Premi <strong>Attivale</strong> sull\'avviso delle notifiche: arriva subito una prova.</li></ol></div><p><a class="button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">Aprila qui</a> <span class="description">Su iPhone le notifiche richiedono iOS 16.4 o successivo. L\'accesso dura 14 giorni.</span></p></section>';
		echo '<section class="cvm-card cvm-section"><h2>Notifiche e schermate</h2>';
		Form::open( 'app', $p, 'cvm-app' );
		Form::table( $p );
		Form::close();
		echo '</section><section class="cvm-card cvm-section"><h2>Telefoni collegati</h2>';
		$d = Rest::settings()['devices'];
		if ( ! $d ) {
			echo '<p class="cvm-muted">Ancora nessuno.</p>';
		} else {
			echo '<table class="widefat striped"><tbody>';
			foreach ( $d as $x ) {
				echo '<tr><td><strong>' . esc_html( $x['label'] ) . '</strong><br><small>Dal ' . esc_html( $x['since'] . ' · ' . $x['user'] ) . '<br>' . esc_html( 'quiet' === $x['health'] ? '⚠ Le ultime notifiche non risultano ricevute: apri l\'app, si ricollega da sola.' : ( $x['seen'] ? 'Ultima ricevuta: ' . $x['seen'] : 'Ancora nessuna conferma di ricezione' ) ) . ( '' !== $x['sent'] ? '<br>' . esc_html( $x['sent'] ) : '' ) . ( '' !== $x['diag'] ? '<br>' . esc_html( $x['diag'] ) : '' ) . '</small></td><td><button type="button" class="button" data-app-do="test" data-id="' . esc_attr( $x['id'] ) . '">Manda una prova</button> <button type="button" class="button-link" data-app-do="remove" data-id="' . esc_attr( $x['id'] ) . '">Togli</button></td></tr>';
			}
			echo '</tbody></table><p class="description">Hai perso un telefono? Toglilo da qui e cambia la password di WordPress.</p>';
		}
		echo '<p class="cvm-result" aria-live="polite"></p></section></div>';
	}
}
