<?php
namespace CVM\Admin;

use CVM\Audit\Checks;
use CVM\Audit\Module;
use CVM\Audit\Shelf;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Controllo sito. */
final class AuditPage {

	public static function render(): void {
		$s = Module::state();
		$n = array( 'bad' => 0, 'warn' => 0, 'ok' => 0 );
		foreach ( (array) ( $s['steps'] ?? array() ) as $x ) {
			foreach ( $x['items'] as $i ) {
				++$n[ $i['level'] ];
			}
		}
		echo '<div class="wrap cvm-wrap" data-audit><div class="cvm-head"><h1 class="cvm-title">Controllo sito</h1><span class="cvm-subtitle">Sicurezza, errori e plugin</span></div><hr class="wp-header-end">';
		echo '<section class="cvm-card cvm-section"><h2>' . ( empty( $s['at'] ) ? 'Ancora nessun controllo' : ( $n['bad'] ? esc_html( $n['bad'] . ( 1 === $n['bad'] ? ' cosa da sistemare' : ' cose da sistemare' ) ) : 'Niente di urgente' ) ) . '</h2><p>' . ( empty( $s['at'] ) ? '' : esc_html( 'Ultimo controllo: ' . wp_date( 'j M Y, H:i', (int) $s['at'] ) . '. ' . $n['warn'] . ' avvisi, ' . $n['ok'] . ' a posto. ' ) ) . 'Si ripete da solo: completo ogni lunedì, pagine e accessi ogni giorno. Ti avviso solo se compare un problema nuovo.</p>';
		echo '<p><button type="button" class="button button-primary" data-audit-run="' . esc_attr( implode( ',', array_keys( Checks::STEPS ) ) ) . '">Controlla adesso</button> <span class="cvm-result" aria-live="polite"></span></p></section>';
		foreach ( Checks::STEPS as $k => $l ) {
			if ( empty( $s['steps'][ $k ] ) ) {
				continue;
			}
			$items = $s['steps'][ $k ]['items'];
			usort( $items, static fn( $a, $b ) => array_search( $a['level'], array( 'bad', 'warn', 'ok' ), true ) <=> array_search( $b['level'], array( 'bad', 'warn', 'ok' ), true ) );
			echo '<section class="cvm-card cvm-section"><h2>' . esc_html( $l ) . '</h2>';
			foreach ( $items as $i ) {
				$t = array( 'bad' => array( 'notice-error', 'Da sistemare' ), 'warn' => array( 'notice-warning', 'Avviso' ), 'ok' => array( '', '✓' ) )[ $i['level'] ];
				echo 'ok' === $i['level'] ? '<p>✓ ' . esc_html( $i['title'] ) . ( '' !== $i['text'] ? ' <span class="cvm-muted">' . esc_html( $i['text'] ) . '</span>' : '' ) . '</p>' : '<div class="notice inline ' . esc_attr( $t[0] ) . '"><p><strong>' . esc_html( $t[1] . ': ' . $i['title'] ) . '</strong>' . ( '' !== $i['text'] ? '<br>' . nl2br( esc_html( $i['text'] ) ) : '' ) . '</p>' . ( 'admins' === $i['id'] && 'bad' === $i['level'] ? '<p><button type="button" class="button" data-audit-run="admins">È tutto giusto</button></p>' : '' ) . ( 'root-php' === $i['id'] ? '<p><button type="button" class="button" data-audit-run="radice">Li conosco, vanno bene</button></p>' : '' ) . ( 'open' === $i['id'] && str_contains( $i['text'], 'debug.log' ) ? '<p><button type="button" class="button button-primary" data-audit-run="log">Chiudi il registro errori</button></p>' : '' ) . '</div>';
			}
			echo '</section>';
		}
		self::shelf();
		self::plugins( $s );
		echo '</div>';
	}

	private static function shelf(): void {
		$rows = array();
		foreach ( Shelf::idle() as $slug => $p ) {
			$rows[] = array( 'via:plugin/' . $slug, $p['name'] . ' ' . $p['version'], 'Plugin spento', ! str_starts_with( $slug, 'casa-volterra-tv' ) );
		}
		foreach ( Shelf::strays() as $f ) {
			$rows[] = array( 'via:file/' . $f, $f, 'File nella cartella principale', true );
		}
		$kept = Shelf::all();
		if ( ! $rows && ! $kept ) {
			return;
		}
		echo '<section class="cvm-card cvm-section"><h2>Plugin e file da togliere</h2><p>Li tolgo dal sito e ne tengo una copia che dal web non si apre. Impostazioni e dati restano: puoi rimetterli quando vuoi.</p>';
		if ( $rows ) {
			echo '<div data-audit-list>';
			foreach ( $rows as $r ) {
				echo '<p><label><input type="checkbox" value="' . esc_attr( $r[0] ) . '"' . checked( $r[3], true, false ) . '> ' . esc_html( $r[1] ) . ' <span class="cvm-muted">' . esc_html( $r[2] ) . '</span></label></p>';
			}
			echo '<p><button type="button" class="button button-primary" data-audit-run="scelti">Togli quelli scelti</button> <span class="cvm-result" aria-live="polite"></span></p></div>';
		}
		if ( $kept ) {
			echo '<h3>Copie conservate</h3>';
			foreach ( $kept as $id => $x ) {
				echo '<p>' . esc_html( $x['title'] ) . ' <span class="cvm-muted">' . esc_html( wp_date( 'j M Y', (int) $x['at'] ) . ', ' . size_format( (int) $x['size'] ) ) . '</span> <button type="button" class="button button-small" data-audit-run="torna:' . esc_attr( $id ) . '">Rimetti</button></p>';
			}
		}
		echo '</section>';
	}

	/** @param array<string,mixed> $s */
	private static function plugins( array $s ): void {
		echo '<section class="cvm-card cvm-section"><h2>Dove sono usati i plugin</h2><p>Cerca nei contenuti pubblicati gli elementi di ogni plugin attivo. "Nessuna pagina" vuol dire che non mostra nulla ai visitatori: può comunque lavorare dietro le quinte.</p><p><button type="button" class="button" data-audit-run="usage">' . ( isset( $s['usage'] ) ? 'Cerca di nuovo' : 'Cerca' ) . '</button> <span class="cvm-result" aria-live="polite"></span></p>';
		if ( isset( $s['usage'] ) ) {
			echo '<div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Plugin</th><th>Usato in</th></tr></thead><tbody>';
			foreach ( Checks::plugins() as $p ) {
				if ( $p['active'] && CVM_SLUG !== $p['slug'] ) {
					$u = (array) ( $s['usage'][ $p['slug'] ] ?? array() );
					echo '<tr><td>' . esc_html( $p['name'] . ' ' . $p['version'] ) . '</td><td>' . esc_html( $u ? implode( ', ', array_slice( $u, 0, 8 ) ) . ( count( $u ) > 8 ? ' e altre ' . ( count( $u ) - 8 ) : '' ) : 'Nessuna pagina' ) . '</td></tr>';
				}
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';
	}
}
