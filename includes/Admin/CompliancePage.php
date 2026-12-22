<?php
namespace CVM\Admin;

use CVM\Checkin\Service as Checkin;
use CVM\Police\Client;
use CVM\Police\Receipts;
use CVM\Police\Service;
use CVM\Police\Tables;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Adempimenti: schedine per la Polizia, ricevute, collegamento. */
final class CompliancePage {

	private const TABS = array( 'schedine' => 'Schedine', 'ricevute' => 'Ricevute', 'opzioni' => 'Collegamento' );

	private static function url( array $a = array() ): string {
		return add_query_arg( array( 'page' => 'cvm-compliance' ) + $a, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'schedine'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'schedine';
		echo '<div class="wrap cvm-wrap cvm-compliance"><div class="cvm-head"><h1 class="cvm-title">Adempimenti</h1><span class="cvm-subtitle">Schedine per la Polizia e archivio delle ricevute</span></div><hr class="wp-header-end"><nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		Vault::card();
		if ( Vault::open() ) {
			self::$tab();
		}
		echo '</div>';
	}

	private static function btn( string $do, string $label, bool $main = false, string $ask = '' ): string {
		return '<button type="button" class="button' . ( $main ? ' button-primary' : '' ) . '" data-police="' . esc_attr( $do ) . '" data-ask="' . esc_attr( $ask ) . '">' . esc_html( $label ) . '</button> ';
	}

	private static function schedine(): void {
		if ( ! Client::configured() || '' === Tables::updated() ) {
			echo '<section class="cvm-card cvm-section"><p>Prima collega Alloggiati Web: <a href="' . esc_url( self::url( array( 'tab' => 'opzioni' ) ) ) . '">apri Collegamento</a>. Finché manca, continua a inviare le schedine come fai ora.</p></section>';
			return;
		}
		$rows = Service::arrivals( 30, 30 );
		if ( ! $rows ) {
			echo '<section class="cvm-card cvm-section"><p>Nessun arrivo tra 30 giorni fa e i prossimi 30.</p></section>';
		}
		usort( $rows, static fn( $a, $b ) => abs( strtotime( $a['arrival'] ) - time() ) <=> abs( strtotime( $b['arrival'] ) - time() ) );
		foreach ( $rows as $b ) {
			$s   = Checkin::state( $b );
			$st  = Service::status( $s['row'] );
			$why = Service::blocker( $b, $s );
			$cls = in_array( $st, array( 'sent', 'manual' ), true ) ? 'is-ok' : 'is-no';
			echo '<section class="cvm-card cvm-section" data-police-booking="' . (int) $b['id'] . '"><h2>' . esc_html( trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite' ) . ' <span class="cvm-ci ' . esc_attr( $cls ) . '">' . esc_html( Service::LABELS[ $st ] ) . '</span></h2><p>' . esc_html( 'Arrivo ' . Util::format_date_it( (string) $b['arrival'] ) . ' · ' . Util::nights( $b['arrival'], $b['departure'] ) . ' notti' ) . '</p>';
			if ( '' !== (string) $s['row']['police_note'] ) {
				echo '<p>' . esc_html( (string) $s['row']['police_note'] ) . '</p>';
			}
			$open = in_array( $st, array( '', 'error' ), true );
			$x    = $s['submitted'] && $open ? Service::build( $b, $s['row'] ) : array( 'problems' => array() );
			if ( $x['problems'] ) {
				echo '<table class="form-table cvm-form-table"><tbody>';
				foreach ( $x['problems'] as $i => $p ) {
					$id = 'cvm-fix-' . (int) $b['id'] . '-' . $i;
					echo '<tr><th><label for="' . esc_attr( $id ) . '">' . esc_html( $p['label'] ) . '</label></th><td>';
					if ( $p['options'] ) {
						echo '<select id="' . esc_attr( $id ) . '" data-fix="' . esc_attr( $p['key'] ) . '"><option value="">Scegli…</option>';
						foreach ( $p['options'] as [ $c, $l ] ) {
							echo '<option value="' . esc_attr( $c ) . '">' . esc_html( $l ) . '</option>';
						}
						echo '</select>';
					} else {
						echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" data-fix="' . esc_attr( $p['key'] ) . '">';
					}
					echo '<p class="description">L\'ospite ha scritto: ' . esc_html( $p['value'] ) . '</p></td></tr>';
				}
				echo '</tbody></table>';
			}
			$h = $x['problems'] ? self::btn( 'fix', 'Salva correzioni', true ) : ( '' === $why ? self::btn( 'send', 'Controlla e invia alla Polizia', true, 'Le schedine vengono controllate e trasmesse ad Alloggiati Web. L\'invio non si può annullare. Continuare?' ) : '' );
			if ( in_array( $st, array( 'uncertain', 'manual' ), true ) ) {
				$h .= self::btn( 'retry', 'Non risulta sul portale: reinvia', false, 'Hai controllato sul portale che questa schedina non c\'è?' );
			}
			if ( ! Service::is_test( $b ) && $b['arrival'] <= Util::today() && in_array( $st, array( '', 'error', 'uncertain', 'partial' ), true ) ) {
				$h .= self::btn( 'manual', 'L\'ho inviata dal portale', false, 'Segnare questa schedina come già inviata?' );
			}
			echo '<p>' . $h . '</p>' . ( '' !== $why && $open ? '<p class="description">' . esc_html( $why ) . '</p>' : '' ) . '<p class="cvm-result" aria-live="polite"></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	private static function ricevute(): void {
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

	private static function opzioni(): void {
		echo '<section class="cvm-card cvm-section"><h2>Alloggiati Web</h2><p>Servono utente, password e WSKEY. La WSKEY si genera sul portale, nel menu <em>Account → Chiave Web Service</em>.</p>';
		Form::open( 'police', array( 'police.user', 'police.mode' ), 'cvm-compliance&tab=opzioni' );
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
	}
}
