<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Guests\Offers;
use CVM\Guests\Page;
use CVM\Guests\Reviews;
use CVM\Guests\Store;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Ospiti e offerte. */
final class GuestsPage {

	private const TABS = array( 'ospiti' => 'Ospiti', 'recensioni' => 'Recensioni', 'offerte' => 'Offerte', 'importa' => 'Importa e opzioni' );

	private static function url( array $a ): string {
		return add_query_arg( array( 'page' => 'cvm-guests' ) + $a, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'ospiti'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'ospiti';
		echo '<div class="wrap cvm-wrap cvm-guests"><div class="cvm-head"><h1 class="cvm-title">Ospiti e offerte</h1><span class="cvm-subtitle">Chi è già stato da te, come si è trovato e chi vuole tornare</span></div><hr class="wp-header-end"><nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		self::{$tab}();
		echo '</div>';
	}

	private static function button( string $do, string $label, string $class = '' ): string {
		return '<button type="button" class="button ' . $class . '" data-guests="' . esc_attr( $do ) . '">' . esc_html( $label ) . '</button> <span class="cvm-result" aria-live="polite"></span>';
	}

	private static function ospiti(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$q = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$f = isset( $_GET['f'] ) ? sanitize_key( wp_unslash( $_GET['f'] ) ) : '';
		$p = max( 1, (int) ( $_GET['p'] ?? 1 ) );
		// phpcs:enable
		$c = Store::counts();
		echo '<section class="cvm-card cvm-section"><p class="cvm-guest-counts">';
		foreach ( array( '' => array( $c['tot'], 'ospiti' ), 'mail' => array( $c['mail'], 'con email vera' ), 'yes' => array( $c['yes'], 'vogliono le offerte' ), 'list' => array( $c['list'], 'già in MailPoet' ), 'happy' => array( $c['happy'], 'voto 9 o 10' ), 'low' => array( $c['low'], 'voto sotto 8' ), 'back' => array( $c['back'], 'sono tornati' ) ) as $k => [ $n, $l ] ) {
			echo '<a href="' . esc_url( self::url( array( 'f' => $k ) ) ) . '"' . ( $k === $f ? ' aria-current="true"' : '' ) . '><strong>' . (int) $n . '</strong> ' . esc_html( $l ) . '</a>';
		}
		echo '</p><form method="get"><input type="hidden" name="page" value="cvm-guests"><input type="hidden" name="f" value="' . esc_attr( $f ) . '"><input type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="Nome o email" aria-label="Cerca"> <button class="button">Cerca</button></form></section>';
		$rows = Store::search( $q, $f, $p );
		if ( ! $rows ) {
			echo '<section class="cvm-card cvm-section"><p>Nessun ospite qui. Parti da <a href="' . esc_url( self::url( array( 'tab' => 'importa' ) ) ) . '">Importa</a>.</p></section>';
			return;
		}
		echo '<div class="cvm-card cvm-table-scroll"><table class="widefat striped cvm-table"><thead><tr><th>Ospite</th><th>Soggiorni</th><th>Portale</th><th>Voto</th><th>Offerte</th></tr></thead><tbody>';
		foreach ( $rows as $g ) {
			$st = array( 'yes' => '✓ Sì', 'no' => 'No, si è cancellato', 'list' => 'Già in MailPoet', 'bad' => 'Email che non funziona' )[ $g['consent'] ] ?? 'Non ha detto sì';
			echo '<tr data-guest="' . (int) $g['id'] . '"><td><strong>' . esc_html( $g['name'] ?: '—' ) . '</strong><br><small>' . esc_html( $g['email'] ?: 'nessuna email vera' ) . '</small></td><td>' . (int) $g['stays'] . '<br><small>' . esc_html( $g['last_stay'] ? 'ultimo ' . Util::format_date_it( (string) $g['last_stay'], false ) : '' ) . '</small></td><td>' . esc_html( $g['channel'] ? Channels::label( (string) $g['channel'] ) : '—' ) . '</td><td><input type="number" class="small-text" min="0" max="10" step="0.5" value="' . esc_attr( null === $g['score'] ? '' : (string) (float) $g['score'] ) . '" data-score aria-label="Voto su 10"></td><td title="' . esc_attr( (string) $g['consent_how'] ) . '">' . esc_html( $st ) . '<br>' . ( 'yes' === $g['consent'] ? '<button type="button" class="button-link" data-consent="0">Togli</button>' : ( $g['email'] ? '<button type="button" class="button-link" data-consent="1">Ha detto sì…</button>' : '' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div><p>' . ( $p > 1 ? '<a class="button" href="' . esc_url( self::url( array( 'f' => $f, 's' => $q, 'p' => $p - 1 ) ) ) . '">‹ Prima</a> ' : '' ) . ( 50 === count( $rows ) ? '<a class="button" href="' . esc_url( self::url( array( 'f' => $f, 's' => $q, 'p' => $p + 1 ) ) ) . '">Dopo ›</a>' : '' ) . ' <span class="cvm-result" data-guests-out aria-live="polite"></span></p>';
	}

	private static function recensioni(): void {
		$s = (array) get_option( Reviews::STATE, array() );
		echo '<section class="cvm-card cvm-section"><h2>Recensioni di Booking.com e Airbnb</h2><p>Si leggono da Beds24 ogni ora e quando ne arriva una nuova parte l\'avviso sul telefono. Le recensioni sono dell\'alloggio, non della singola prenotazione: arrivano anche quelle di chi ha soggiornato prima del collegamento con Beds24. Il numero di prenotazione le collega all\'ospite. Il voto di Airbnb è raddoppiato, per averlo su 10.</p><p>' . self::button( 'reviews', 'Leggi adesso' ) . ( empty( $s['at'] ) ? '' : ' <span class="cvm-muted">Ultima lettura: ' . esc_html( Admin::format_dt( (string) $s['at'] ) ) . '</span>' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( (array) ( $s['errors'] ?? array() ) as $e ) {
			echo '<p class="cvm-tpl-off">' . esc_html( (string) $e ) . '</p>';
		}
		echo '</section>';
		$rows = Reviews::all();
		if ( ! $rows ) {
			return;
		}
		echo '<div class="cvm-card cvm-table-scroll"><table class="widefat striped cvm-table"><thead><tr><th>Voto</th><th>Ospite</th><th>Recensione</th><th>Data</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td><strong>' . esc_html( null === $r['score'] ? '—' : str_replace( '.', ',', (string) (float) $r['score'] ) ) . '</strong></td><td>' . esc_html( $r['guest'] ?: ( $r['name'] ?: '—' ) ) . '<br><small>' . esc_html( Channels::label( (string) $r['channel'] ) . ( $r['arrival'] ? '' : ' · non collegata' ) ) . '</small></td><td>' . ( $r['title'] ? '<strong>' . esc_html( $r['title'] ) . '</strong><br>' : '' ) . nl2br( esc_html( (string) $r['good'] ) ) . ( $r['bad'] ? '<br><em>' . ( 'airbnb' === $r['channel'] ? 'Messaggio privato:' : 'Da migliorare:' ) . '</em> ' . nl2br( esc_html( (string) $r['bad'] ) ) : '' ) . '</td><td>' . esc_html( Admin::format_dt( (string) $r['reviewed_at'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function offerte(): void {
		$id    = (int) ( $_GET['offerta'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$o     = $id ? Offers::find( $id ) : null;
		$draft = ! $o || 'draft' === $o['status'];
		$v     = $o ?? array(
			'id'            => 0,
			'subject_it'    => 'Torna a Volterra: uno sconto per te',
			'body_it'       => "Ciao {name},\nè stato un piacere averti a {property}. Se ti va di tornare, prenotando direttamente da noi spendi meno che sui portali.\n\nCon il codice {code} hai un altro sconto.\n\n{booking_link}\n\nA presto!",
			'subject_en'    => 'Come back to Volterra: a discount for you',
			'body_en'       => "Hi {name},\nit was a pleasure to host you at {property}. If you would like to come back, booking directly with us costs less than on the booking sites.\n\nWith the code {code} you get a further discount.\n\n{booking_link}\n\nSee you soon!",
			'code'          => '',
			'min_score'     => 9,
			'reviewed_only' => 0,
			'with_list'     => 0,
		);
		echo '<section class="cvm-card cvm-section"><h2>' . ( $o ? 'Offerta' : 'Nuova offerta' ) . '</h2><form data-offer="' . (int) $v['id'] . '">';
		foreach ( array( 'it' => 'italiano', 'en' => 'inglese, per tutti gli altri' ) as $l => $n ) {
			echo '<p><label>Oggetto, ' . esc_html( $n ) . '<br><input class="large-text" name="subject_' . esc_attr( $l ) . '" maxlength="190" value="' . esc_attr( (string) $v[ "subject_{$l}" ] ) . '"></label></p><p><label>Testo<br><textarea class="large-text" rows="9" name="body_' . esc_attr( $l ) . '">' . esc_textarea( (string) $v[ "body_{$l}" ] ) . '</textarea></label></p>';
		}
		echo '<p class="description">Puoi usare {name} {property} {code} {booking_link}. Il link per cancellarsi si aggiunge da solo.</p><p><label>Codice sconto <select name="code"><option value="">Nessuno</option>';
		foreach ( (array) Settings::get( 'direct.promos', array() ) as $p ) {
			if ( ! empty( $p['active'] ) ) {
				echo '<option ' . selected( $v['code'], $p['code'], false ) . '>' . esc_html( (string) $p['code'] ) . '</option>';
			}
		}
		$n = count( Store::sendable( (float) $v['min_score'], (bool) $v['reviewed_only'], (bool) $v['with_list'] ) );
		echo '</select></label> <a href="' . esc_url( admin_url( 'admin.php?page=cvm-direct&tab=extra' ) ) . '">Crea un codice</a></p><h3>A chi</h3><p>A chi ha detto sì alle offerte. Mai a chi si è cancellato.</p><p><label><input type="checkbox" name="with_list" value="1" ' . checked( (bool) $v['with_list'], true, false ) . '> Anche a chi era già nella lista di MailPoet (' . (int) Store::counts()['list'] . ')</label><br><span class="description">Di loro non abbiamo la prova del sì. Usalo se sai che avevano accettato quando li hai iscritti.</span></p><p><label>Escludi chi ha dato un voto sotto <input type="number" class="small-text" name="min_score" min="0" max="10" step="0.5" value="' . esc_attr( (string) (float) $v['min_score'] ) . '"></label></p><p><label><input type="checkbox" name="reviewed_only" value="1" ' . checked( (bool) $v['reviewed_only'], true, false ) . '> Escludi anche chi non ha lasciato una recensione</label></p><p><strong>' . (int) $n . '</strong> ' . ( 1 === $n ? 'persona la riceverebbe' : 'persone la riceverebbero' ) . ' con le scelte salvate.</p>';
		if ( $draft ) {
			echo '<p><button class="button button-primary">Salva la bozza</button> ' . ( $o ? '<button type="button" class="button" data-offer-do="offer_test">Mandami una prova</button> <button type="button" class="button" data-offer-do="offer_send" data-n="' . (int) $n . '">Invia l\'offerta…</button> ' : '' ) . '<span class="cvm-result" aria-live="polite"></span></p>';
			if ( $o ) {
				$bad = Offers::problems( $o );
				echo $bad ? '<div class="cvm-tpl-off"><strong>Prima di inviarla</strong><ul class="ul-disc"><li>' . implode( '</li><li>', array_map( 'esc_html', $bad ) ) . '</li></ul></div>' : '<p>✓ Pronta da inviare.</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		echo '</form></section>';
		$all = Offers::all();
		if ( $all ) {
			echo '<div class="cvm-card cvm-table-scroll"><table class="widefat striped cvm-table"><thead><tr><th>Offerta</th><th>Stato</th><th>Inviate</th></tr></thead><tbody>';
			foreach ( $all as $x ) {
				echo '<tr><td><a href="' . esc_url( self::url( array( 'tab' => 'offerte', 'offerta' => (int) $x['id'] ) ) ) . '">' . esc_html( $x['subject_it'] ?: 'Senza oggetto' ) . '</a><br><small>' . esc_html( Admin::format_dt( (string) $x['created_at'] ) ) . '</small></td><td>' . esc_html( array( 'draft' => 'Bozza', 'sending' => 'In partenza', 'sent' => 'Inviata' )[ $x['status'] ] ?? '' ) . '</td><td>' . (int) $x['sent'] . ' di ' . (int) $x['total'] . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	private static function importa(): void {
		$k = 'cvm_guests_msg_' . get_current_user_id();
		$m = get_transient( $k );
		if ( $m ) {
			delete_transient( $k );
			echo '<div class="notice notice-info inline"><p>' . esc_html( (string) $m ) . '</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Da MyVikey</h2><p>In MyVikey: Prenotazioni, Esporta, <strong>Lista prenotazioni</strong>, con "Includi dati extra del checkin". Il file arriva per email: caricalo qui (CSV o Excel). Puoi ripeterlo: non crea doppioni. Se il file ha la tassa di soggiorno, la salvo nel registro.</p><p>Prendo solo nome, email, lingua, Paese, portale e date. Documenti e dati di nascita non si leggono, e il file si cancella subito.</p><form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_guests_import">';
		wp_nonce_field( 'cvm_guests_import' );
		echo '<p><input type="file" name="file" accept=".csv,.xlsx,.txt" required aria-label="File di MyVikey"> <button class="button button-primary">Importa</button></p></form></section>';
		echo '<section class="cvm-card cvm-section"><h2>Da MailPoet</h2><p>Porta qui gli iscritti della mailing list che hai già sul sito. Chi si era cancellato resta cancellato. Si aggiorna da solo ogni notte.</p><p>' . self::button( 'mailpoet', 'Importa da MailPoet', 'button-primary' ) . '</p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<section class="cvm-card cvm-section"><h2>Dalle prenotazioni del plugin</h2><p>Aggiunge chi ha già soggiornato e risulta qui. Si aggiorna da solo ogni notte.</p><p>' . self::button( 'fill', 'Aggiorna adesso' ) . '</p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<section class="cvm-card cvm-section"><h2>Come si raccoglie il sì</h2><p>Aver soggiornato non basta: per mandare pubblicità serve che l\'ospite lo abbia chiesto. Anche una email che chiede solo il permesso conta come pubblicità. Ecco i modi pronti:</p><ul class="ul-disc"><li>una casella facoltativa nel check-in online, dove l\'ospite scrive la sua email;</li><li>la <a href="' . esc_url( Page::url() ) . '" target="_blank" rel="noopener">pagina di iscrizione</a>, da mettere sul sito o su un cartoncino in casa;</li><li>a mano, nell\'elenco ospiti, se te l\'ha chiesto lui: scrivi quando e come.</li></ul>';
		$paths = array_keys( \CVM\Guests\Module::schema() );
		Form::open( 'guests', $paths, 'cvm-guests&tab=importa' );
		Form::table( $paths );
		Form::close();
		echo '</section>';
	}
}
