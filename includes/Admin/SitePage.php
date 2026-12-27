<?php
namespace CVM\Admin;

use CVM\Site\Content;
use CVM\Site\English;
use CVM\Site\Module;
use CVM\Site\Routes;
use CVM\Site\Theme;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Sito nuovo: anteprima, testi nelle due lingue, foto. */
final class SitePage {

	private static function online(): void {
		$ok = Theme::install();
		echo '<section class="cvm-card cvm-section"><h2>' . ( Theme::active() ? 'Il sito nuovo è online' : 'Mettere online' ) . '</h2>';
		if ( ! $ok ) {
			echo '<p>Non riesco a creare il tema: la cartella dei temi non è scrivibile.</p></section>';
			return;
		}
		echo '<p>' . ( Theme::active() ? 'Per tornare al sito di prima, vai nei temi e riattiva quello vecchio. Testi, foto e articoli restano.' : 'Il sito nuovo è un tema di WordPress, "Casa Volterra": quando lo attivi va online subito, quando riattivi il vecchio torna tutto come prima.' ) . '</p>';
		if ( ! Theme::active() ) {
			$miss = array_filter( array( '' === (string) \CVM\Settings::get( 'direct.terms_url', '' ) ? 'pubblicare le condizioni di prenotazione' : '', \CVM\GoLive::live() ? '' : 'mettere in servizio il plugin: sul sito nuovo si prenota e si paga davvero' ) );
			echo $miss ? '<div class="notice notice-warning inline"><p>Prima conviene ' . esc_html( implode( ' e ', $miss ) ) . '.</p></div>' : '';
		}
		echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'themes.php' ) ) . '">Vai ai temi</a></p></section>';
	}

	private static function addresses(): void {
		$go = wp_nonce_url( admin_url( 'admin-post.php?action=cvm_site_try' ), 'cvm_site_try' );
		echo '<section class="cvm-card cvm-section"><h2>Indirizzi</h2><p>Quando il sito nuovo andrà online, gli indirizzi di oggi restano gli stessi, inglese compreso. Le pagine che spariscono rimandano a quella nuova.</p><p>';
		echo Routes::trying()
			? '<strong>Prova attiva nel tuo browser.</strong> Gli altri vedono il sito di sempre. <a class="button button-primary" target="_blank" href="' . esc_url( Routes::url( 'it' ) ) . '">Apri il sito</a> <a class="button" href="' . esc_url( $go . '&stop=1' ) . '">Ferma la prova</a>'
			: '<a class="button button-primary" href="' . esc_url( $go ) . '">Prova con gli indirizzi veri</a> <span class="description">Solo nel tuo browser, per 12 ore.</span>';
		echo '</p><details><summary>Vedi gli indirizzi</summary><table class="widefat striped" style="margin-top:10px"><thead><tr><th>Pagina</th><th>Indirizzo</th></tr></thead><tbody>';
		$names = array( 'home' => 'Home', 'casa' => 'La casa', 'servizi' => 'Servizi', 'dintorni' => 'Cosa vedere', 'eventi' => 'Eventi', 'news' => 'News', 'contatti' => 'Contatti' );
		foreach ( Routes::PATHS as $k => $p ) {
			echo '<tr><td>' . esc_html( $names[ $k ] ) . '</td><td><code>/' . esc_html( $p ) . '</code>' . ( in_array( $k, array( 'casa', 'dintorni', 'eventi' ), true ) ? ' nuovo' : ' come oggi' ) . '</td></tr>';
		}
		foreach ( Content::AREA as $k => $a ) {
			echo '<tr><td>' . esc_html( Content::text( $k, 'it' ) ) . '</td><td><code>/' . esc_html( $a[0] ) . '</code> come oggi</td></tr>';
		}
		echo '<tr><td>Articoli</td><td>come oggi</td></tr>';
		foreach ( Routes::MOVED as $old => [ $p, $x ] ) {
			echo '<tr><td><code>/' . esc_html( $old ) . '</code></td><td>rimanda a <code>/' . esc_html( Routes::PATHS[ $p ] . $x ) . '</code></td></tr>';
		}
		echo '</tbody></table></details></section>';
	}

	private static function english(): void {
		$c = English::count();
		echo '<section class="cvm-card cvm-section"><h2>Articoli in inglese</h2><p><strong data-en-count>' . (int) $c['have'] . ' su ' . (int) $c['total'] . '</strong> pronti. Quando pubblichi o cambi un articolo la versione inglese si fa da sola, entro pochi minuti.</p>';
		echo English::available() ? '<p><button type="button" class="button" data-site-en="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cvm_site_english' ), 'cvm_site_english' ) ) . '">Traduci adesso quelli che mancano</button> <span aria-live="polite" data-en-msg></span></p>' : '<p>Per tradurre i nuovi serve la chiave Anthropic con del credito. Quelli già fatti restano.</p>';
		echo '</section>';
	}

	public static function render(): void {
		echo '<div class="wrap cvm-wrap cvm-site"><div class="cvm-head"><h1 class="cvm-title">Sito nuovo</h1><span class="cvm-subtitle">' . ( Routes::on() ? 'Online: lo vedono tutti' : 'In preparazione: il sito pubblico non cambia' ) . '</span></div><hr class="wp-header-end">';
		if ( isset( $_GET['salvato'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success inline"><p>Salvato.</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Anteprima</h2><p>La vedi solo tu, dopo l\'accesso.</p><p><a class="button button-primary" target="_blank" href="' . esc_url( Module::preview_url( 'it' ) ) . '">Apri in italiano</a> <a class="button" target="_blank" href="' . esc_url( Module::preview_url( 'en' ) ) . '">Apri in inglese</a></p><p class="description">Prezzi, date, regole, telefono, CIN ed eventi arrivano dal resto del plugin: non vanno riscritti qui.</p></section>';
		\CVM\Site\Sources::card();
		self::online();
		self::addresses();
		self::english();
		\CVM\Site\Search::card();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_site_save">';
		wp_nonce_field( 'cvm_site_save' );
		echo '<section class="cvm-card cvm-section"><h2>Foto</h2><p>La prima di ogni stanza è quella grande.</p><table class="form-table cvm-form-table"><tbody>';
		foreach ( Content::photo_keys() as $k => [ $l, $many ] ) {
			$ids = Content::photos( $k );
			echo '<tr><th scope="row">' . esc_html( $l ) . '</th><td data-photos><input type="hidden" name="site[photos][' . esc_attr( $k ) . ']" value="' . esc_attr( implode( ',', $ids ) ) . '"><span data-pics>';
			foreach ( $ids as $id ) {
				echo wp_get_attachment_image( $id, array( 90, 90 ), false, array( 'style' => 'width:90px;height:64px;object-fit:cover;margin-right:4px' ) );
			}
			echo '</span> <button type="button" class="button" data-pick' . ( $many ? ' data-many' : '' ) . '>Cambia</button></td></tr>';
		}
		echo '</tbody></table></section><section class="cvm-card cvm-section"><h2>Testi</h2><p>Se svuoti un campo torna il testo di partenza. Icone disponibili: ' . esc_html( implode( ', ', array_keys( \CVM\Site\Icons::ALL ) ) ) . '.</p><table class="form-table cvm-form-table"><thead><tr><th></th><th>Italiano</th><th>Inglese</th></tr></thead><tbody>';
		foreach ( Content::fields() as $k => $f ) {
			echo '<tr><th scope="row">' . esc_html( $f[0] ) . '</th>';
			foreach ( array_keys( Content::LANGS ) as $l ) {
				$n = 'site[text][' . $l . '][' . $k . ']';
				$v = Content::text( $k, $l );
				echo '<td>' . ( strlen( $f[1] ) > 60 ? '<textarea class="large-text" rows="' . ( str_contains( $f[1], ' | ' ) ? 10 : 4 ) . '" name="' . esc_attr( $n ) . '" aria-label="' . esc_attr( $f[0] . ' ' . $l ) . '">' . esc_textarea( $v ) . '</textarea>' : '<input type="text" class="large-text" name="' . esc_attr( $n ) . '" aria-label="' . esc_attr( $f[0] . ' ' . $l ) . '" value="' . esc_attr( $v ) . '">' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table><p class="submit"><button class="button button-primary">Salva</button></p></section></form></div>';
	}
}
