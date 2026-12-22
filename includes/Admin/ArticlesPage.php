<?php
namespace CVM\Admin;

use CVM\Articles\Service;
use CVM\Pricing\Claude;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Articoli: bozze da approvare, argomenti, opzioni. */
final class ArticlesPage {

	public static function render(): void {
		echo '<div class="wrap cvm-wrap cvm-articles"><div class="cvm-head"><h1 class="cvm-title">Articoli</h1><span class="cvm-subtitle">L\'IA prepara, tu approvi</span></div><hr class="wp-header-end">';
		if ( ! Claude::configured() ) {
			echo '<div class="notice notice-warning inline"><p>Manca la chiave Anthropic: si mette in Prezzi → Eventi e radar.</p></div>';
		} elseif ( get_option( 'cvm_ai_credit' ) ) {
			echo '<div class="notice notice-warning inline"><p>Il credito Anthropic è finito: per scrivere ricaricalo su platform.claude.com, alla voce Billing. L\'elenco eventi funziona lo stesso.</p></div>';
		}
		if ( class_exists( 'CVAI_Plugin', false ) || in_array( 'casa-volterra-ai-editor/casa-volterra-ai-editor.php', (array) get_option( 'active_plugins', array() ), true ) ) {
			echo '<div class="notice notice-info inline"><p>Il vecchio Casa Volterra AI Editor è ancora acceso e pubblica da solo. Quando usi questa pagina, disattivalo per non avere doppioni.</p></div>';
		}
		echo '<p class="cvm-result" aria-live="polite"></p>';
		self::drafts();
		self::topics();
		echo '<section class="cvm-card cvm-section"><h2>Elenco eventi per il sito</h2><p>Metti <code>[cvm_eventi]</code> in una pagina: mostra gli eventi che hai approvato in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ) ) . '">Prezzi → Eventi e radar</a> e si aggiorna da solo. Non usa l\'IA. Per un periodo diverso: <code>[cvm_eventi giorni="180"]</code>.</p></section>';
		$paths = array( 'articles.instructions', 'articles.max_month', 'articles.searches', 'articles.photos', 'articles.photo_sites', 'articles.cta_text', 'articles.cta_url', 'articles.noindex_days' );
		echo '<section class="cvm-card cvm-section" id="opzioni"><h2>Opzioni</h2>';
		Form::open( 'articles', $paths, 'cvm-articles' );
		Form::table( $paths );
		Form::close();
		echo '</section></div>';
	}

	private static function drafts(): void {
		$list = Service::drafts();
		echo '<section class="cvm-card cvm-section"><h2>Da approvare' . ( $list ? ' (' . count( $list ) . ')' : '' ) . '</h2>';
		if ( ! $list ) {
			echo '<p class="cvm-muted">Nessuna bozza.</p></section>';
			return;
		}
		foreach ( $list as $p ) {
			$m = (array) get_post_meta( $p->ID, Service::META, true );
			echo '<article data-article="' . (int) $p->ID . '" style="border-top:1px solid #dcdcde;padding:12px 0"><h3 style="margin:0 0 4px">' . esc_html( $p->post_title ) . '</h3><p class="description">' . (int) str_word_count( wp_strip_all_tags( $p->post_content ) ) . ' parole, ' . (int) ( $m['sections'] ?? 0 ) . ' argomenti con fonte, ' . (int) ( $m['photos'] ?? 0 ) . ' foto' . ( ! empty( $m['dropped'] ) ? ', ' . (int) $m['dropped'] . ' scartati perché non verificabili' : '' ) . ( ! empty( $m['target'] ) ? '. Aggiorna la pagina <a href="' . esc_url( (string) get_permalink( (int) $m['target'] ) ) . '">già pubblicata</a>' : '' ) . '.</p>';
			echo '<details><summary>Leggi</summary><div style="max-width:720px;padding:8px 0">' . get_the_post_thumbnail( $p, 'medium' ) . wp_kses_post( $p->post_content ) . '</div></details>';
			echo '<p><button type="button" class="button button-primary" data-art="publish">Pubblica</button> <a class="button" href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '">Modifica</a> <button type="button" class="button-link" data-art="discard" data-ask="Spostare la bozza nel cestino?">Scarta</button></p></article>';
		}
		echo '</section>';
	}

	private static function topics(): void {
		echo '<section class="cvm-card cvm-section"><h2>Argomenti</h2><p>Questo mese: ' . (int) Service::used() . ' articoli su ' . (int) Settings::get( 'articles.max_month', 8 ) . '. Le bozze non vanno mai online da sole.</p>';
		foreach ( Service::topics() + array( '' => Service::clean( array( 'kind' => 'guide' ) ) ) as $id => $t ) {
			$id   = (string) $id;
			$busy = Service::busy( $t );
			echo '<details data-topic="' . esc_attr( $id ) . '" style="border-top:1px solid #dcdcde;padding:10px 0"><summary><strong>' . esc_html( '' === $id ? '+ Nuovo argomento' : $t['title'] ) . '</strong>' . ( '' === $id ? '' : ' <span class="cvm-muted">' . esc_html( Service::KINDS[ $t['kind'] ] . ( $t['active'] && $t['every'] ? ', ogni ' . $t['every'] . ' giorni' : ', solo quando lo chiedi' ) . ( $busy ? ' · in preparazione…' : ( '' !== $t['message'] ? ' · ' . $t['message'] : '' ) ) ) . '</span>' ) . '</summary>';
			echo '<table class="form-table cvm-form-table"><tbody>';
			$row = static function ( string $l, string $c, string $h = '' ): void {
				echo '<tr><th scope="row">' . esc_html( $l ) . '</th><td>' . $c . ( '' !== $h ? '<p class="description">' . esc_html( $h ) . '</p>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			};
			$o = '';
			foreach ( Service::KINDS as $k => $l ) {
				$o .= '<option value="' . esc_attr( $k ) . '"' . selected( $t['kind'], $k, false ) . '>' . esc_html( $l ) . '</option>';
			}
			$row( 'Tipo', '<select data-f="kind" aria-label="Tipo">' . $o . '</select>' );
			$row( 'Argomento', '<input type="text" class="large-text" maxlength="160" data-f="title" aria-label="Argomento" value="' . esc_attr( $t['title'] ) . '" placeholder="Per esempio: Volterra con i bambini in un giorno">' );
			$row( 'Indicazioni', '<textarea class="large-text" rows="3" data-f="notes" aria-label="Indicazioni">' . esc_textarea( $t['notes'] ) . '</textarea>', 'Cosa vuoi che ci sia, o che manchi.' );
			$row( 'Siti da guardare', '<textarea class="large-text code" rows="3" data-f="sources" aria-label="Siti da guardare">' . esc_textarea( implode( "\n", $t['sources'] ) ) . '</textarea>', 'Uno per riga. Cerca comunque anche altrove.' );
			$row( 'Da solo', '<label><input type="checkbox" data-f="active"' . checked( $t['active'], true, false ) . '> Prepara la bozza ogni</label> <input type="number" class="small-text" min="0" max="365" data-f="every" aria-label="Giorni" value="' . (int) $t['every'] . '"> giorni', 'Il fine settimana si prepara tra mercoledì e venerdì, il mese dal 24 del mese prima.' );
			$row( 'Pagina', '<label><input type="checkbox" data-f="same"' . checked( $t['same'], true, false ) . '> Aggiorna sempre la stessa pagina</label>', 'Meglio per Google: una pagina che cresce invece di tante quasi uguali.' );
			$row( 'Categoria', (string) wp_dropdown_categories( array( 'echo' => 0, 'hide_empty' => 0, 'show_option_none' => 'Nessuna', 'option_none_value' => 0, 'selected' => $t['category'], 'name' => '', 'id' => 'cvm-art-cat-' . ( $id ?: 'new' ), 'class' => 'cvm-art-cat' ) ) );
			$row( 'Foto in alto', '<input type="hidden" data-f="image" value="' . (int) $t['image'] . '"><span data-pic>' . ( $t['image'] ? wp_get_attachment_image( $t['image'], array( 120, 80 ) ) : '' ) . '</span> <button type="button" class="button" data-art-pic>Scegli</button>', 'Una foto tua, dalla libreria. Se non la scegli, usa la prima importata.' );
			echo '</tbody></table><p><button type="button" class="button button-primary" data-art="save">Salva</button>' . ( '' === $id ? '' : ' <button type="button" class="button" data-art="write"' . disabled( $busy, true, false ) . '>Scrivi adesso</button> <button type="button" class="button-link" data-art="remove" data-ask="Togliere questo argomento?">Togli</button>' ) . '</p></details>';
		}
		echo '</section>';
	}
}
