<?php
namespace CVM\Admin;

use CVM\App\Module as App;
use CVM\Cleaning\Service;
use CVM\Installer;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Pulizie: programma, conti del mese, voti, accessi. */
final class CleaningPage {

	private static function name( array $j ): string {
		return $j['booking'] ? ( trim( $j['booking']['first_name'] . ' ' . $j['booking']['last_name'] ) ?: 'Ospite' ) : 'Pulizia aggiunta';
	}

	private static function when( string $day ): string {
		return ucfirst( wp_date( 'D j M', (int) strtotime( $day . ' 12:00 UTC' ) ) );
	}

	private static function month( string $m ): string {
		return ucfirst( wp_date( 'F Y', (int) strtotime( $m . '-15 12:00 UTC' ) ) );
	}

	public static function render(): void {
		Service::import_scores();
		$t = Util::today();
		echo '<div class="wrap cvm-wrap cvm-clean"><div class="cvm-head"><h1 class="cvm-title">Pulizie</h1><span class="cvm-subtitle">Una per ogni partenza, calcolata dalle prenotazioni</span></div><hr class="wp-header-end">';
		Admin::sim_banner();

		echo '<section class="cvm-card cvm-section"><h2>Prossime pulizie</h2>';
		$jobs = Service::jobs( Util::add_days( $t, -3 ), Util::add_days( $t, 45 ) );
		if ( ! $jobs ) {
			echo '<p class="cvm-muted">Nessuna nei prossimi 45 giorni.</p>';
		} else {
			echo '<div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Giorno</th><th>Parte</th><th>Poi arriva</th><th>Nota per chi pulisce</th><th>Stato</th></tr></thead><tbody>';
			foreach ( $jobs as $j ) {
				$r = $j['row'];
				$n = $j['next'];
				echo '<tr data-clean="' . esc_attr( $j['ref'] ) . '"' . ( $j['day'] === $t ? ' style="background:#fff8e5"' : '' ) . '><td><strong>' . esc_html( self::when( $j['day'] ) ) . '</strong></td><td>' . esc_html( self::name( $j ) ) . ( $j['booking'] ? '<br><small>' . esc_html( Service::people( $j['booking'] ) ) . '</small>' : '' ) . '</td><td>' . ( $n ? ( $j['same'] ? '<strong>Stesso giorno</strong>' : esc_html( self::when( (string) $n['arrival'] ) ) ) . '<br><small>' . esc_html( Service::people( $n ) ) . '</small>' : '—' ) . '</td><td><input type="text" class="regular-text" maxlength="400" value="' . esc_attr( (string) $r['note'] ) . '" aria-label="Nota" data-note> <button type="button" class="button" data-do="note">Salva</button></td><td>';
				if ( '' !== $r['issue'] ) {
					echo '<strong style="color:#b32d2e">Problema:</strong> ' . esc_html( (string) $r['issue'] ) . '<br>';
				}
				echo 'done' === $r['status'] ? '✓ Fatta <small>' . esc_html( Admin::format_dt( (string) $r['done_at'] ) ) . '</small>' : ( 'extra' === $r['kind'] ? '<button type="button" class="button-link" data-do="remove">Togli</button>' : '<button type="button" class="button-link" data-do="skip">' . ( 'skipped' === $r['status'] ? 'Non necessaria · rimetti' : 'Non serve' ) . '</button>' );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<form data-extra style="margin-top:14px"><strong>Aggiungi una pulizia</strong> <input type="date" required aria-label="Giorno"> <input type="text" class="regular-text" maxlength="400" placeholder="Per esempio: pulizia a fondo" aria-label="Nota"> <button class="button">Aggiungi</button></form>';
		$ms = array( substr( $t, 0, 7 ), gmdate( 'Y-m', (int) strtotime( substr( $t, 0, 7 ) . '-01 +1 month UTC' ) ) );
		echo '<p>Programma da incollare su WhatsApp: ';
		foreach ( $ms as $m ) {
			echo '<button type="button" class="button" data-copy-month="' . esc_attr( $m ) . '">Copia ' . esc_html( mb_strtolower( self::month( $m ) ) ) . '</button> ';
		}
		echo '</p><p class="cvm-result" aria-live="polite"></p></section>';

		self::money( $t );
		self::access();
		echo '</div>';
	}

	private static function money( string $t ): void {
		$y      = isset( $_GET['anno'] ) ? max( 2020, min( 2100, (int) $_GET['anno'] ) ) : (int) substr( $t, 0, 4 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$months = Service::months( "{$y}-01-01", "{$y}-12-31" );
		$inv    = Service::invoices();
		$url    = static fn( int $a ): string => add_query_arg( array( 'page' => 'cvm-cleaning', 'anno' => $a ), admin_url( 'admin.php' ) ) . '#conti';
		$sum    = array( 'n' => 0, 'cost' => 0.0, 'inv' => 0.0, 'past_n' => 0, 'past' => 0.0 );
		foreach ( $months as $v ) {
			$sum['n']    += $v['n'];
			$sum['cost'] += $v['cost'];
			foreach ( $v['jobs'] as $j ) {
				if ( $j['day'] <= $t && 'skipped' !== $j['row']['status'] ) {
					++$sum['past_n'];
					$sum['past'] += $j['cost'];
				}
			}
		}
		echo '<section class="cvm-card cvm-section" id="conti"><h2>Conti ' . (int) $y . '</h2><p><a class="button" href="' . esc_url( $url( $y - 1 ) ) . '">‹ ' . (int) ( $y - 1 ) . '</a> <a class="button" href="' . esc_url( $url( $y + 1 ) ) . '">' . (int) ( $y + 1 ) . ' ›</a> &nbsp; Finora <strong>' . (int) $sum['past_n'] . '</strong> pulizie, <strong>' . esc_html( Util::money( $sum['past'] ) ) . '</strong>. Con quelle già in programma: ' . (int) $sum['n'] . ', ' . esc_html( Util::money( $sum['cost'] ) ) . '.</p>';
		if ( ! $months ) {
			echo '<p class="cvm-muted">Nessuna pulizia in questo anno.</p></section>';
		} else {
			echo '<div class="cvm-table-scroll"><table class="widefat"><thead><tr><th>Mese</th><th>Pulizie</th><th>Dovuto</th><th>Fattura ricevuta</th><th>Differenza</th><th>Pagata</th><th></th><th>Voto medio</th></tr></thead><tbody>';
			foreach ( $months as $m => $v ) {
				$i   = $inv[ $m ] ?? array( 'amount' => null, 'paid' => false );
				$dif = null === $i['amount'] ? null : round( $i['amount'] - $v['cost'], 2 );
				echo '<tr data-month="' . esc_attr( $m ) . '"><td><button type="button" class="button-link" data-open="' . esc_attr( $m ) . '" aria-expanded="false"><strong>' . esc_html( self::month( $m ) ) . '</strong> ▾</button></td><td>' . (int) $v['n'] . '</td><td>' . esc_html( Util::money( $v['cost'] ) ) . '</td><td><input type="text" inputmode="decimal" class="small-text" value="' . esc_attr( null === $i['amount'] ? '' : number_format( $i['amount'], 2, ',', '' ) ) . '" aria-label="Importo della fattura" data-amount></td><td>' . ( null === $dif ? '—' : ( abs( $dif ) < 0.01 ? '✓ torna' : '<strong style="color:#b32d2e">' . esc_html( ( $dif > 0 ? '+' : '−' ) . Util::money( abs( $dif ) ) ) . '</strong>' ) ) . '</td><td><input type="checkbox" aria-label="Pagata" data-paid ' . checked( ! empty( $i['paid'] ), true, false ) . '></td><td><button type="button" class="button" data-do="invoice">Salva</button></td><td>' . ( $v['scores'] ? esc_html( number_format_i18n( array_sum( $v['scores'] ) / count( $v['scores'] ), 1 ) ) . ' ★' : '—' ) . '</td></tr>';
				echo '<tr hidden data-detail="' . esc_attr( $m ) . '"><td colspan="8"><table class="widefat striped"><tbody>';
				foreach ( $v['jobs'] as $j ) {
					$r = $j['row'];
					echo '<tr data-clean="' . esc_attr( $j['ref'] ) . '"><td>' . esc_html( self::when( $j['day'] ) ) . '</td><td>' . esc_html( self::name( $j ) ) . ( 'skipped' === $r['status'] ? ' <em>non necessaria</em>' : ( 'done' === $r['status'] ? ' ✓' : '' ) ) . '</td><td><label>€ <input type="text" inputmode="decimal" class="small-text" value="' . esc_attr( null === $r['cost'] ? '' : number_format( (float) $r['cost'], 2, ',', '' ) ) . '" placeholder="' . esc_attr( number_format( Service::rate( $j['day'] ), 2, ',', '' ) ) . '" data-cost></label> <button type="button" class="button" data-do="cost">Salva</button></td><td><label>Voto <select data-score><option value="0">—</option>';
					for ( $s = 5; $s > 0; $s-- ) {
						echo '<option value="' . (int) $s . '"' . selected( (int) $r['score'], $s, false ) . '>' . (int) $s . ' ★</option>';
					}
					echo '</select></label> <input type="text" class="regular-text" maxlength="400" placeholder="Cosa ha scritto l\'ospite" value="' . esc_attr( (string) $r['score_note'] ) . '" data-score-note aria-label="Commento"> <button type="button" class="button" data-do="score">Salva</button></td></tr>';
				}
				echo '</tbody></table></td></tr>';
			}
			echo '</tbody></table></div><p class="cvm-result" aria-live="polite"></p></section>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Tariffa</h2><p>Quando cambia, aggiungi una riga con la data: i mesi passati restano com\'erano.</p><form data-rates><div data-rows>';
		foreach ( Service::rates() as $r ) {
			echo '<p><label>Dal <input type="date" value="' . esc_attr( $r['from'] ) . '" data-from required></label> <label>€ <input type="text" inputmode="decimal" class="small-text" value="' . esc_attr( number_format( (float) $r['cost'], 2, ',', '' ) ) . '" data-price required></label> a pulizia <button type="button" class="button-link" data-rate-del>Togli</button></p>';
		}
		echo '</div><p><button type="button" class="button" data-rate-add>+ Nuova tariffa</button> <button class="button button-primary">Salva</button> <span class="cvm-result" aria-live="polite"></span></p></form></section>';
	}

	private static function access(): void {
		$url = App::url();
		$us  = get_users( array( 'capability' => Installer::CAP_CLEAN ) );
		echo '<section class="cvm-card cvm-section"><h2>Per chi pulisce</h2><p>Entra nella stessa app, con il suo account WordPress: vede solo le pulizie, senza costi, telefoni o email. Può segnare "Fatta" e segnalare un problema, e tu ricevi la notifica. Se accende le notifiche, sa subito di pulizie nuove, spostate o annullate.</p><div style="display:flex;gap:24px;flex-wrap:wrap"><div data-app-qr="' . esc_attr( $url ) . '" style="width:160px;background:#fff"></div><div style="flex:1;min-width:240px"><p><a class="button" target="_blank" rel="noopener" href="' . esc_url( 'https://wa.me/?text=' . rawurlencode( 'Calendario pulizie di Casa Volterra: ' . $url . ' Entra con il tuo solito utente, poi aggiungi la pagina alla schermata Home.' ) ) . '">Manda il link su WhatsApp</a></p><p><strong>Chi può entrare:</strong> ';
		$n = array_map( static fn( $u ) => $u->display_name, array_filter( $us, static fn( $u ) => ! user_can( $u, Installer::CAP_MANAGE ) ) );
		echo $n ? esc_html( implode( ', ', $n ) ) : 'nessuno ancora'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '.</p><p class="description">Per aggiungere qualcuno: Utenti → Aggiungi, ruolo "Pulizie" o "Casa Volterra · Staff". Per non mostrare i nomi degli ospiti: Impostazioni → Calendario.</p></div></div></section>';
	}
}
