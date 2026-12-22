<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Checkin\Documents;
use CVM\Checkin\Module;
use CVM\Checkin\Service;
use CVM\Checkin\Store;
use CVM\Checkin\Tax;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Check-in: arrivi, scheda, registro della tassa, impostazioni. */
final class CheckinPage {

	private const TABS = array( 'arrivi' => 'Arrivi', 'tassa' => 'Registro tassa', 'opzioni' => 'Impostazioni' );
	private const DOCS = array( 'passport' => 'Passaporto', 'id' => 'Carta d\'identità', 'licence' => 'Patente' );
	private const ROLES = array( '16' => 'Ospite singolo', '17' => 'Capofamiglia', '18' => 'Capogruppo', '19' => 'Familiare', '20' => 'Membro del gruppo' );

	private static function url( array $a = array() ): string {
		return add_query_arg( array( 'page' => 'cvm-checkin' ) + $a, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'arrivi';
		$tab  = isset( self::TABS[ $tab ] ) ? $tab : 'arrivi';
		$open = isset( $_GET['booking'] ) ? Bookings::find( (int) $_GET['booking'] ) : null;
		// phpcs:enable
		echo '<div class="wrap cvm-wrap cvm-checkin"><div class="cvm-head"><h1 class="cvm-title">Check-in</h1><span class="cvm-subtitle">Dati degli ospiti, tassa di soggiorno, documenti</span></div><hr class="wp-header-end">';
		Admin::sim_banner();
		echo '<nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		if ( 'opzioni' === $tab ) {
			$p = array_keys( Module::schema() );
			Form::open( 'checkin', $p, 'cvm-checkin&tab=opzioni' );
			echo '<section class="cvm-card cvm-section"><h2>Documenti e guida</h2>';
			Form::table( array_slice( $p, 0, 4 ) );
			echo '</section><section class="cvm-card cvm-section"><h2>Tassa di soggiorno</h2><p class="description">Valori del Comune di Volterra per le locazioni brevi, in vigore dal 1° marzo 2025. Se cambiano, aggiornali qui.</p>';
			Form::table( array_slice( $p, 4 ) );
			echo '</section>';
			Form::close( 'Salva' );
		} elseif ( 'tassa' === $tab ) {
			self::register();
		} elseif ( $open ) {
			self::detail( $open );
		} else {
			self::arrivals();
		}
		echo '</div>';
	}

	private static function name( array $b ): string {
		return trim( $b['first_name'] . ' ' . $b['last_name'] ) ?: 'Ospite';
	}

	private static function pill( bool $ok, string $yes, string $no ): string {
		return '<span class="cvm-ci ' . ( $ok ? 'is-ok' : 'is-no' ) . '">' . ( $ok ? '✓ ' : '• ' ) . esc_html( $ok ? $yes : $no ) . '</span>';
	}

	/** @param array<string,mixed> $s */
	private static function pills( array $s ): string {
		$h = self::pill( $s['submitted'], 'Dati', 'Dati mancanti' );
		if ( $s['submitted'] && Settings::get( 'checkin.tax_enabled', true ) ) {
			$h .= ' ' . self::pill( $s['left'] < 0.01, $s['paid'] > 0 ? 'Tassa ' . Util::money( $s['paid'] ) : 'Tassa: niente da pagare', 'Tassa da pagare ' . Util::money( $s['left'] ) );
		}
		if ( $s['submitted'] && 'off' !== Documents::mode() ) {
			$h .= ' ' . self::pill( $s['docs'], 'Documento', 'Documento mancante' );
		}
		return Settings::get( 'checkin.require_id', true ) ? $h . ' ' . self::pill( $s['identified'], 'Accettato', $s['review'] ? 'Da accettare' : 'Non ancora accettato' ) : $h;
	}

	/** @param array<string,mixed> $b */
	private static function waiting( array $b ): bool {
		$s = Service::state( $b );
		return $s['review'] && ! $s['identified'] && Settings::get( 'checkin.require_id', true );
	}

	private static function arrivals(): void {
		$test = Service::test_booking();
		echo '<section class="cvm-card cvm-section" data-ci-booking="' . ( $test ? (int) $test['id'] : 0 ) . '"><h2>Prova il percorso dell\'ospite</h2><p>' . ( $test ? 'La prenotazione di prova è pronta: apri la pagina come la vede l\'ospite.' : 'Crea una prenotazione finta, lontana nel tempo, e fai il check-in come un ospite.' ) . '</p><p>' . ( $test ? '<a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( Service::url( $test ) ) . '">Apri il check-in di prova</a> <button type="button" class="button" data-ci-do="test-off" data-ask="Togliere la prenotazione di prova e i suoi dati?">Togli la prova</button>' : '<button type="button" class="button" data-ci-do="test-on" data-ask="">Crea la prova</button>' ) . '</p><p class="cvm-result" aria-live="polite"></p></section>';
		$rows = array_filter( Bookings::dedupe( Bookings::in_range( Util::today(), Util::add_days( Util::today(), 365 ) ) ), static fn( $b ) => 'confirmed' === $b['status'] );
		if ( $test ) {
			array_unshift( $rows, $test );
		}
		if ( ! $rows ) {
			echo '<section class="cvm-card cvm-section"><p>Nessun arrivo in programma nel plugin. Compariranno quando le prenotazioni passeranno da Beds24.</p></section>';
			return;
		}
		echo '<section class="cvm-card cvm-section"><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Ospite</th><th>Soggiorno</th><th>Stato</th><th>Azioni</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 40 ) as $b ) {
			echo '<tr><td><a href="' . esc_url( self::url( array( 'booking' => (int) $b['id'] ) ) ) . '"><strong>' . esc_html( self::name( $b ) ) . '</strong></a><br>' . esc_html( Channels::label( (string) $b['channel'] ) ) . '</td><td>' . esc_html( Util::format_date_it( (string) $b['arrival'], false ) . ' → ' . Util::format_date_it( (string) $b['departure'], false ) ) . '</td><td>' . self::pills( Service::state( $b ) ) . '</td><td><a class="button' . ( self::waiting( $b ) ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( array( 'booking' => (int) $b['id'] ) ) ) . '">' . ( self::waiting( $b ) ? 'Guarda e accetta' : 'Apri' ) . '</a> <button type="button" class="button" data-ci-copy="' . esc_url( Service::url( $b ) ) . '">Copia link</button></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div></section>';
	}

	private static function detail( array $b ): void {
		$s   = Service::state( $b );
		$g   = Store::guests( $s['row'] );
		$btn = static fn( string $do, string $l, bool $main = false, string $ask = '' ): string => '<button type="button" class="button' . ( $main ? ' button-primary' : '' ) . '" data-ci-do="' . $do . '" data-ask="' . esc_attr( $ask ) . '">' . esc_html( $l ) . '</button> ';
		echo '<p><a href="' . esc_url( self::url() ) . '">‹ Tutti gli arrivi</a></p><section class="cvm-card cvm-section" data-ci-booking="' . (int) $b['id'] . '"><h2>' . esc_html( self::name( $b ) ) . '</h2><p>' . esc_html( Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ) ) . '</p><p>' . self::pills( $s ) . '</p><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$h = '<button type="button" class="button" data-ci-copy="' . esc_url( Service::url( $b ) ) . '">Copia link del check-in</button> ';
		if ( $s['submitted'] ) {
			if ( Settings::get( 'checkin.require_id', true ) ) {
				$h .= $s['identified'] ? $btn( 'unidentify', 'Annulla accettazione', false, 'La guida si chiude di nuovo. Continuare?' ) : '';
			}
			if ( $s['ready'] ) {
				$h .= $btn( 'info', $s['row']['info_at'] ? 'Rimanda le informazioni' : 'Manda le informazioni', ! $s['row']['info_at'] ) . '<button type="button" class="button" data-ci-copy="' . esc_url( \CVM\Guide\Service::url( $b ) ) . '">Copia link della guida</button> ';
			}
			if ( $s['left'] >= 0.01 ) {
				$h .= $btn( 'cash', 'Tassa ricevuta a mano', false, 'Hai già incassato ' . Util::money( $s['left'] ) . '?' );
			}
			$h .= $btn( 'reopen', 'Riapri il modulo', false, 'L\'ospite compilerà di nuovo il modulo. I dati di prima restano salvati finché non invia quelli corretti. Continuare?' );
		}
		echo $h . '<span class="cvm-result" aria-live="polite"></span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $s['ready'] && ! $s['row']['info_at'] ) {
			echo '<div class="notice notice-error inline"><p><strong>Le informazioni non sono ancora partite.</strong> Premi "Manda le informazioni", oppure copia il link della guida e mandalo tu.</p></div>';
		}
		if ( $s['row']['info_at'] ) {
			echo '<p>✓ Informazioni inviate all\'ospite il ' . esc_html( Admin::format_dt( (string) $s['row']['info_at'] ) ) . '</p>';
		}
		if ( $s['paid'] - $s['due'] >= 0.01 ) {
			echo '<div class="notice notice-warning inline"><p>Ha pagato ' . esc_html( Util::money( $s['paid'] - $s['due'] ) ) . ' in più del dovuto: valuta un rimborso.</p></div>';
		}
		if ( 'test' === $s['row']['stripe_mode'] && 'stripe' === $s['row']['tax_method'] ) {
			echo '<div class="notice notice-warning inline"><p>Pagamento fatto con Stripe in modalità test: non è denaro vero.</p></div>';
		}
		echo '</section>';
		if ( ! $s['submitted'] ) {
			return;
		}
		if ( ! $g ) {
			echo '<section class="cvm-card cvm-section"><p>I dati delle persone sono stati cancellati, come da impostazioni. Resta il riepilogo nel registro della tassa.</p></section>';
			return;
		}
		if ( ! Vault::open() ) {
			Vault::card();
			return;
		}
		$place = static fn( array $x, string $p ): string => 'IT' === $x[ $p . '_country' ] ? $x[ $p . '_town' ] . ' (' . $x[ $p . '_prov' ] . ')' : $x[ $p . '_country' ];
		self::document( (int) $b['id'], $s );
		echo '<section class="cvm-card cvm-section"><h2>Persone</h2><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Cognome e nome</th><th>Nascita</th><th>Cittadinanza</th><th>Documento</th><th>Tassa</th></tr></thead><tbody>';
		foreach ( $g as $x ) {
			$child = Tax::age( $x['birth'], (string) $b['arrival'] ) < (int) Settings::get( 'checkin.tax_child_age', 12 );
			echo '<tr><td><strong>' . esc_html( $x['last'] . ' ' . $x['first'] ) . '</strong><br>' . esc_html( self::ROLES[ $x['role'] ] . ' · ' . $x['sex'] ) . '</td><td>' . esc_html( Util::format_date_it( $x['birth'], false ) . ' · ' . $place( $x, 'birth' ) ) . '</td><td>' . esc_html( $x['citizenship'] ) . '</td><td>' . ( isset( $x['doc'] ) ? esc_html( self::DOCS[ $x['doc'] ] . ' ' . $x['num'] . ' · ' . $place( $x, 'doc' ) ) : '—' ) . '</td><td>' . esc_html( Tax::label( $child ? 'child' : $x['exempt'] ) ) . ( ! $child && '' !== $x['exempt'] ? '<br><strong>Da verificare</strong>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
		Vault::card();
	}

	/** @param array<string,mixed> $s */
	private static function document( int $id, array $s ): void {
		if ( 'off' === Documents::mode() ) {
			return;
		}
		$i    = Documents::info( $s['row'] );
		$say  = array( '' => 'L\'ospite non lo ha ancora inviato.', 'redo' => 'Hai chiesto all\'ospite di rifare le foto.', 'check' => 'Stripe sta aspettando o controllando il documento.', 'done' => 'stripe' === $i['mode'] ? 'Stripe ha verificato che il documento è autentico.' : ( 'manuale' === $i['mode'] ? 'Ricevuto fuori dal sito.' : 'Foto ricevute.' ) );
		$warn = array( 'grey' => 'Le foto sono quasi senza colore: potrebbe essere una fotocopia.', 'name' => 'Il nome letto da Stripe è diverso da quello scritto dall\'ospite.' );
		echo '<section class="cvm-card cvm-section" data-ci-booking="' . $id . '"><h2>Documento</h2><p>' . esc_html( $say[ $i['status'] ] ?? '' ) . '</p>';
		foreach ( $i['flags'] as $f ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $warn[ $f ] ?? $f ) . '</p></div>';
		}
		foreach ( Documents::stored( $id ) as $side ) {
			$u = wp_nonce_url( add_query_arg( array( 'action' => 'cvm_doc', 'booking' => $id, 'side' => $side ), admin_url( 'admin-post.php' ) ), 'cvm_doc' );
			echo '<a href="' . esc_url( $u ) . '" target="_blank" rel="noopener"><img class="cvm-doc" src="' . esc_url( $u ) . '" alt="' . ( 'back' === $side ? 'Retro' : 'Fronte' ) . '"></a> ';
		}
		if ( '' !== $i['sid'] ) {
			echo '<p><a class="button" target="_blank" rel="noopener" href="https://dashboard.stripe.com/' . ( 'live' === $i['smode'] ? '' : 'test/' ) . 'identity/verification-sessions/' . esc_attr( $i['sid'] ) . '">Vedi il documento su Stripe</a></p>';
		}
		if ( ! empty( $i['gone'] ) ) {
			echo '<p class="description">Immagini cancellate: la registrazione è conclusa.</p>';
		}
		echo '<p>' . ( 'done' === $i['status'] && ! $s['identified'] && Settings::get( 'checkin.require_id', true ) ? '<button type="button" class="button button-primary button-hero" data-ci-do="identify">Accetta e manda tutte le informazioni</button> ' : '' ) . ( 'done' === $i['status'] ? '<button type="button" class="button" data-ci-do="doc-redo" data-ask="Le foto di adesso vengono cancellate e l\'ospite dovrà rifarle. Continuare?">Non va bene: falle rifare</button>' : '<button type="button" class="button" data-ci-do="doc-ok" data-ask="Segnare il documento come ricevuto senza foto?">Ce l\'ho già: segna come ricevuto</button>' ) . '</p><p class="cvm-result" aria-live="polite"></p></section>';
	}

	private static function register(): void {
		$by = array();
		foreach ( Store::where( "status = 'submitted'" ) as $r ) {
			$b = Bookings::find( (int) $r['booking_id'] );
			if ( $b && ! \CVM\Police\Service::is_test( $b ) ) {
				$by[ substr( (string) $b['arrival'], 0, 7 ) ][] = array( $b, $r );
			}
		}
		krsort( $by );
		echo '<section class="cvm-card cvm-section"><h2>Registro della tassa di soggiorno</h2><p class="description">Per mese di arrivo. Serve come base per la dichiarazione mensile: controllalo prima di trasmettere.</p>';
		if ( ! $by ) {
			echo '<p>Ancora nessun check-in.</p>';
		}
		foreach ( $by as $m => $list ) {
			usort( $list, static fn( $x, $y ) => strcmp( $x[0]['arrival'], $y[0]['arrival'] ) );
			$due  = 0.0;
			$paid = 0.0;
			echo '<h3>' . esc_html( wp_date( 'F Y', (int) strtotime( $m . '-15 12:00 UTC' ) ) ) . '</h3><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Arrivo</th><th>Persone</th><th>Paganti × notti</th><th>Esenti</th><th>Dovuta</th><th>Incassata</th></tr></thead><tbody>';
			foreach ( $list as [ $b, $r ] ) {
				$g = Store::guests( $r );
				$t = $g ? Tax::compute( $b, $g ) + array( 'guests' => count( $g ) ) : (array) json_decode( (string) $r['summary'], true );
				$e = array();
				foreach ( (array) ( $t['exempt'] ?? array() ) as $k => $n ) {
					$e[] = $n . ' ' . Tax::label( (string) $k );
				}
				$a     = $g ? (float) $t['amount'] : (float) $r['tax_due'];
				$due  += $a;
				$paid += (float) $r['tax_paid'];
				echo '<tr><td>' . esc_html( Util::format_date_it( (string) $b['arrival'], false ) ) . '</td><td>' . (int) ( $t['guests'] ?? 0 ) . '</td><td>' . (int) ( $t['paying'] ?? 0 ) . ' × ' . (int) ( $t['nights'] ?? 0 ) . '</td><td>' . esc_html( $e ? implode( ', ', $e ) : '—' ) . '</td><td>' . esc_html( ! empty( $t['portal'] ) ? 'Incassa il portale' : Util::money( $a ) ) . '</td><td>' . esc_html( Util::money( (float) $r['tax_paid'] ) ) . '</td></tr>';
			}
			echo '</tbody><tfoot><tr><th colspan="4">Totale</th><th>' . esc_html( Util::money( $due ) ) . '</th><th>' . esc_html( Util::money( $paid ) ) . '</th></tr></tfoot></table></div>';
		}
		echo '</section>';
	}
}
