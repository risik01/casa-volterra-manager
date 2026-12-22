<?php
namespace CVM\Admin;

use CVM\Site\Content;
use CVM\Site\Module;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Sito nuovo: anteprima, testi nelle due lingue, foto. */
final class SitePage {

	public static function render(): void {
		echo '<div class="wrap cvm-wrap cvm-site"><div class="cvm-head"><h1 class="cvm-title">Sito nuovo</h1><span class="cvm-subtitle">In preparazione: il sito pubblico non cambia</span></div><hr class="wp-header-end">';
		if ( isset( $_GET['salvato'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success inline"><p>Salvato.</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Anteprima</h2><p>La vedi solo tu, dopo l\'accesso.</p><p><a class="button button-primary" target="_blank" href="' . esc_url( Module::preview_url( 'it' ) ) . '">Apri in italiano</a> <a class="button" target="_blank" href="' . esc_url( Module::preview_url( 'en' ) ) . '">Apri in inglese</a></p><p class="description">Prezzi, date, regole, telefono, CIN ed eventi arrivano dal resto del plugin: non vanno riscritti qui.</p></section>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_site_save">';
		wp_nonce_field( 'cvm_site_save' );
		echo '<section class="cvm-card cvm-section"><h2>Foto</h2><p>La prima di ogni stanza è quella grande.</p><table class="form-table cvm-form-table"><tbody>';
		foreach ( array( 'hero' => 'In apertura', 'where' => 'Veduta di Volterra' ) + array_combine( Content::ROOMS, array_map( static fn( $r ) => Content::text( $r, 'it' ), Content::ROOMS ) ) as $k => $l ) {
			$ids = Content::photos( $k );
			echo '<tr><th scope="row">' . esc_html( $l ) . '</th><td data-photos><input type="hidden" name="site[photos][' . esc_attr( $k ) . ']" value="' . esc_attr( implode( ',', $ids ) ) . '"><span data-pics>';
			foreach ( $ids as $id ) {
				echo wp_get_attachment_image( $id, array( 90, 90 ), false, array( 'style' => 'width:90px;height:64px;object-fit:cover;margin-right:4px' ) );
			}
			echo '</span> <button type="button" class="button" data-pick' . ( in_array( $k, array( 'hero', 'where' ), true ) ? '' : ' data-many' ) . '>Cambia</button></td></tr>';
		}
		echo '</tbody></table></section><section class="cvm-card cvm-section"><h2>Testi</h2><p>Se svuoti un campo torna il testo di partenza.</p><table class="form-table cvm-form-table"><thead><tr><th></th><th>Italiano</th><th>Inglese</th></tr></thead><tbody>';
		foreach ( Content::fields() as $k => $f ) {
			echo '<tr><th scope="row">' . esc_html( $f[0] ) . '</th>';
			foreach ( array_keys( Content::LANGS ) as $l ) {
				$n = 'site[text][' . $l . '][' . $k . ']';
				$v = Content::text( $k, $l );
				echo '<td>' . ( strlen( $f[1] ) > 60 ? '<textarea class="large-text" rows="' . ( strlen( $f[1] ) > 300 ? 9 : 3 ) . '" name="' . esc_attr( $n ) . '" aria-label="' . esc_attr( $f[0] . ' ' . $l ) . '">' . esc_textarea( $v ) . '</textarea>' : '<input type="text" class="large-text" name="' . esc_attr( $n ) . '" aria-label="' . esc_attr( $f[0] . ' ' . $l ) . '" value="' . esc_attr( $v ) . '">' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table><p class="submit"><button class="button button-primary">Salva</button></p></section></form></div>';
	}
}
