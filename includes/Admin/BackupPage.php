<?php
namespace CVM\Admin;

use CVM\Backup\Module;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Copia di sicurezza. */
final class BackupPage {

	private static function link( string $f ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=cvm_backup&f=' . rawurlencode( $f ) ), 'cvm_backup' );
	}

	public static function render(): void {
		$s    = Module::state();
		$last = $s['db'] ? end( $s['db'] ) : null;
		$when = static fn( int $t ): string => wp_date( 'j F Y, H:i', $t );
		$size = $last ? $last['size'] + array_sum( array_column( $s['photos'], 'size' ) ) : 0;
		echo '<div class="wrap cvm-wrap"><div class="cvm-head"><h1 class="cvm-title">Copia di sicurezza</h1><span class="cvm-subtitle">Prenotazioni, ospiti, ricevute, pagine e foto</span></div><hr class="wp-header-end">';
		echo '<section class="cvm-card cvm-section"><h2>' . esc_html( $s['ok_at'] ? 'Ultima copia: ' . $when( (int) $s['ok_at'] ) : 'Ancora nessuna copia' ) . '</h2>';
		if ( $s['error'] ) {
			echo '<div class="notice notice-error inline"><p>L\'ultimo tentativo non è riuscito: ' . esc_html( $s['error'] ) . '</p></div>';
		}
		echo '<p>Si fa da sola ogni notte. Ti avviso se non riesce per tre giorni.</p><p><button type="button" class="button' . ( $last ? '' : ' button-primary' ) . '" data-backup' . ( $s['run'] ? ' data-running' : '' ) . '>Fai una copia adesso</button> <span class="cvm-result" aria-live="polite"></span></p></section>';
		if ( $last ) {
			echo '<section class="cvm-card cvm-section"><h2>Tienine una sul computer</h2><p>Le copie stanno sul server del sito: bastano per rimediare a un errore, non se si perde il server. Scaricane una al mese. ' . esc_html( $s['got_at'] ? 'Ultima scaricata: ' . $when( (int) $s['got_at'] ) . '.' : 'Non ne hai ancora scaricata nessuna.' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( self::link( 'tutto' ) ) . '">Scarica la copia completa, ' . esc_html( size_format( $size ) ) . '</a></p>';
			echo '<p><a class="button" href="' . esc_url( self::link( 'chiave' ) ) . '">Scarica la chiave di ripristino</a></p><p class="description">Basta una volta. Serve a rileggere documenti e ricevute se il sito va ricreato altrove. Chiede il codice dell\'authenticator. Conservala in un posto diverso dalla copia.</p></section>';
			echo '<section class="cvm-card cvm-section"><h2>Copie del database</h2><p>Le ultime sette notti, poi una a settimana per un mese.</p><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Quando</th><th>Contenuto</th><th></th></tr></thead><tbody>';
			foreach ( array_reverse( $s['db'] ) as $x ) {
				echo '<tr><td>' . esc_html( $when( (int) $x['at'] ) ) . '</td><td>' . esc_html( number_format_i18n( $x['rows'] ) . ' righe in ' . $x['tables'] . ' tabelle, ' . size_format( $x['size'] ) ) . '</td><td><a href="' . esc_url( self::link( $x['file'] ) ) . '">Scarica</a></td></tr>';
			}
			echo '</tbody></table></div><p>Foto e file: ' . esc_html( number_format_i18n( array_sum( array_column( $s['photos'], 'n' ) ) ) . ' in ' . count( $s['photos'] ) . ' archivi, ' . size_format( array_sum( array_column( $s['photos'], 'size' ) ) ) ) . '.</p></section>';
		}
		echo '</div>';
	}
}
