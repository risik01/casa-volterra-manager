<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Checkin\Contract;
use CVM\Checkin\Documents;
use CVM\Checkin\Module;
use CVM\Checkin\Service;
use CVM\Checkin\Store;
use CVM\Checkin\Tax;
use CVM\GoLive;
use CVM\Modules;
use CVM\Motourist\Service as Motourist;
use CVM\Police\Service as Police;
use CVM\Repo\Bookings;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Adempimenti: chi ha fatto il check-in, documenti, Polizia, Comune, tassa. Tutto in una pagina. */
final class CheckinPage {

	private const TABS = array( 'arrivi' => 'Cruscotto', 'ricevute' => 'Ricevute', 'tassa' => 'Registro tassa', 'collegamenti' => 'Collegamenti', 'opzioni' => 'Impostazioni' );
	public const STEPS = array( 'todo' => 'Non ha iniziato', 'partial' => 'A metà', 'review' => 'Da accettare', 'send' => 'Da inviare', 'done' => 'A posto' );
	private const HINTS = array( 'todo' => 'Aspettano il check-in online', 'partial' => 'Manca ancora qualcosa', 'review' => 'Guarda i documenti e accetta', 'send' => 'Polizia o Comune', 'done' => 'Non devi fare nulla' );
	public const DOCS = array( 'passport' => 'Passaporto', 'id' => 'Carta d\'identità', 'licence' => 'Patente' );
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
		echo '<div class="wrap cvm-wrap cvm-checkin"><div class="cvm-head"><h1 class="cvm-title">Adempimenti</h1><span class="cvm-subtitle">Check-in, documenti, Polizia, Comune e tassa di soggiorno</span></div><hr class="wp-header-end">';
		Admin::sim_banner();
		echo '<nav class="nav-tab-wrapper cvm-navtabs">';
		$tabs = Modules::enabled( 'compliance' ) ? self::TABS : array_diff_key( self::TABS, array( 'ricevute' => 1, 'collegamenti' => 1 ) );
		foreach ( $tabs as $k => $l ) {
			echo '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		echo '</nav>';
		if ( 'opzioni' === $tab ) {
			$p = array_keys( Module::schema() );
			Form::open( 'checkin', $p, 'cvm-checkin&tab=opzioni' );
			echo '<section class="cvm-card cvm-section"><h2>Documenti e guida</h2>';
			Form::table( array_slice( $p, 0, 4 ) );
			echo '</section><section class="cvm-card cvm-section"><h2>Tassa di soggiorno</h2><p class="description">Valori del Comune di Volterra per le locazioni brevi, in vigore dal 1° marzo 2025. Se cambiano, aggiornali qui.</p>';
			Form::table( array_values( array_filter( array_slice( $p, 4 ), static fn( string $k ): bool => ! str_starts_with( $k, 'checkin.contract_' ) ) ) );
			echo '</section><section class="cvm-card cvm-section"><h2>Contratto di soggiorno</h2><p class="description">L\'ospite lo firma nel check-in con due codici ricevuti per email: uno per il contratto, uno per le clausole da approvare a parte. <a href="' . esc_url( add_query_arg( 'cvm_contratto', 1, home_url( '/' ) ) ) . '" target="_blank" rel="noopener">Vedi il testo</a></p>' . ( Contract::unfinished() ? '<div class="notice notice-warning inline"><p>Nel testo ci sono parti tra [parentesi quadre] da decidere: finché restano, agli ospiti non compare.</p></div>' : '' );
			Form::table( array_keys( Contract::schema() ) );
			echo '</section>';
			Form::close( 'Salva' );
		} elseif ( isset( $tabs[ $tab ] ) && in_array( $tab, array( 'ricevute', 'collegamenti' ), true ) ) {
			Vault::card();
			if ( Vault::open() ) {
				CompliancePage::$tab();
			}
		} elseif ( 'tassa' === $tab ) {
			self::register();
		} elseif ( $open ) {
			self::detail( $open );
		} else {
			self::arrivals();
		}
		echo '</div>';
	}

	/** Polizia e Comune in una riga: collegati o no, e chi fa partire l'invio. */
	private static function senders(): void {
		if ( ! Modules::enabled( 'compliance' ) ) {
			return;
		}
		$auto = 'auto' === Settings::get( 'police.mode', 'manual' );
		$pol  = \CVM\Police\Client::configured();
		$com  = \CVM\Motourist\Client::configured() && ! \CVM\Motourist\Certification::sandbox();
		echo '<section class="cvm-card cvm-section"><h2>Invio a Polizia e Comune</h2><p>' . self::pill( $pol, 'Polizia collegata', 'Polizia da collegare' ) . ' ' . self::pill( $com, 'Comune collegato', 'Comune da collegare' ) . ' ' . self::pill( $auto, 'Invio automatico', 'Invii tu con un clic' ) . ( $pol && $com ? '' : ' <a href="' . esc_url( self::url( array( 'tab' => 'collegamenti' ) ) ) . '">Collega</a>' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<details><summary>Cambia</summary>';
		Form::open( 'police', array( 'police.mode' ), 'cvm-checkin' );
		Form::table( array( 'police.mode' ) );
		Form::close( 'Salva' );
		echo '</details></section>';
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
		if ( $s['submitted'] && ( ! $s['contract'] || Contract::data( $s['row'] ) ) ) {
			$d  = Contract::signed( $s['row'] );
			$h .= ' ' . self::pill( (bool) $d, $d && 'sign' === $d['kind'] ? 'Contratto firmato' : 'Regole lette', $s['contract'] ? 'Contratto non firmato' : 'Contratto da firmare' );
		}
		return Settings::get( 'checkin.require_id', true ) ? $h . ' ' . self::pill( $s['identified'], 'Accettato', $s['review'] ? 'Da accettare' : 'Non ancora accettato' ) : $h;
	}

	/** A che punto è una prenotazione. @param array<string,mixed> $b @param array<string,mixed> $s */
	public static function step( array $b, array $s ): string {
		if ( ! $s['submitted'] ) {
			if ( \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) ) {
				return 'done';
			}
			return 'todo';
		}
		if ( ! $s['review'] ) {
			return 'partial';
		}
		if ( ! $s['ready'] ) {
			return 'review';
		}
		if ( ! Modules::enabled( 'compliance' ) || $b['arrival'] > Util::today() || Police::is_test( $b ) ) {
			return 'done';
		}
		$p = in_array( Police::status( $s['row'] ), array( 'sent', 'manual', 'sending' ), true ) || ! \CVM\Police\Client::configured();
		$m = in_array( Motourist::status( $b, $s['row'] ), array( 'sent', 'manual', 'sending' ), true ) || ! \CVM\Motourist\Client::configured();
		return $p && $m ? 'done' : 'send';
	}

	/** Cosa manca, in parole. @param array<string,mixed> $s @return string[] */
	private static function missing( array $s ): array {
		$m = array();
		if ( $s['left'] >= 0.01 && Settings::get( 'checkin.tax_enabled', true ) ) {
			$m[] = 'tassa (' . Util::money( $s['left'] ) . ')';
		}
		if ( ! $s['docs'] ) {
			$m[] = 'foto del documento';
		}
		if ( ! $s['contract'] ) {
			$m[] = 'contratto da firmare';
		}
		return $m;
	}

	/** Ricerca senza accenti né maiuscole: ogni parola deve comparire. @param array<string,mixed> $b */
	private static function found( array $b, string $q, bool $deep ): bool {
		$t = array( $b['first_name'], $b['last_name'], $b['email'], $b['phone'], preg_replace( '/\D/', '', (string) $b['phone'] ), $b['channel_ref'], $b['external_id'], Channels::label( (string) $b['channel'] ), $b['channel'], $b['arrival'], implode( '/', array_reverse( explode( '-', (string) $b['arrival'] ) ) ), Util::format_date_it( (string) $b['arrival'], false ) );
		if ( $deep ) {
			foreach ( Store::guests( Store::get( (int) $b['id'] ) ) as $g ) {
				$t[] = $g['first'] . ' ' . $g['last'] . ' ' . ( $g['num'] ?? '' );
			}
		}
		$n = static fn( string $x ): string => strtolower( remove_accents( $x ) );
		$h = $n( implode( ' ', array_map( 'strval', $t ) ) );
		foreach ( preg_split( '/\s+/', $n( trim( $q ) ) ) ?: array() as $w ) {
			if ( ! str_contains( $h, $w ) ) {
				return false;
			}
		}
		return true;
	}

	private static function when( string $arrival, string $departure ): string {
		$d = (int) round( ( strtotime( $arrival . ' 12:00 UTC' ) - strtotime( Util::today() . ' 12:00 UTC' ) ) / DAY_IN_SECONDS );
		if ( $d > 0 ) {
			return 1 === $d ? 'Arriva domani' : "Arriva tra {$d} giorni";
		}
		if ( 0 === $d ) {
			return 'Arriva oggi';
		}
		return $departure > Util::today() ? 'In casa' : ( $departure === Util::today() ? 'Parte oggi' : 'Partito' );
	}

	private static function arrivals(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$get    = static fn( string $k ): string => isset( $_GET[ $k ] ) && is_string( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) : '';
		// phpcs:enable
		$q      = mb_substr( $get( 'cerca' ), 0, 80 );
		$step   = isset( self::STEPS[ $get( 'stato' ) ] ) ? $get( 'stato' ) : '';
		$portal = sanitize_key( $get( 'portale' ) );
		$period = in_array( $get( 'periodo' ), array( 'passati', 'tutti' ), true ) ? $get( 'periodo' ) : 'prossimi';
		$today  = Util::today();
		$rows   = Bookings::dedupe( Bookings::in_range( 'prossimi' === $period && '' === $q ? Util::add_days( $today, -1 ) : '2000-01-01', 'passati' === $period && '' === $q ? $today : '2100-01-01' ) );
		$test   = Service::test_booking();
		$portals = array();
		$deep   = Vault::open();
		$list   = array();
		$count  = array_fill_keys( array_keys( self::STEPS ), 0 );
		foreach ( $rows as $b ) {
			if ( 'confirmed' !== $b['status'] ) {
				continue;
			}
			$portals[ $b['channel'] ] = Channels::label( (string) $b['channel'] );
			if ( '' === $q && ( ( 'prossimi' === $period && $b['departure'] < $today ) || ( 'passati' === $period && $b['departure'] >= $today ) ) ) {
				continue;
			}
			if ( ( '' !== $portal && $portal !== $b['channel'] ) || ( '' !== $q && ! self::found( $b, $q, $deep ) ) ) {
				continue;
			}
			$s = Service::state( $b );
			$k = self::step( $b, $s );
			if ( ! Police::is_test( $b ) ) {
				++$count[ $k ];
			}
			if ( '' === $step || $step === $k ) {
				$list[] = array( $b, $s, $k );
			}
		}
		if ( 'prossimi' !== $period || '' !== $q ) {
			$list = array_reverse( $list );
		}
		$args = array_filter( array( 'cerca' => $q, 'portale' => $portal, 'periodo' => 'prossimi' === $period ? '' : $period ) );
		if ( ! GoLive::live() ) {
			echo '<div class="notice notice-info inline"><p><strong>In preparazione.</strong> Da qui non parte nulla verso ospiti, Polizia e Comune. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-golive' ) ) . '">Cosa manca per partire</a></p></div>';
		}
		echo '<div class="cvm-tiles">';
		foreach ( self::STEPS as $k => $l ) {
			echo '<a class="cvm-tile is-' . esc_attr( $k ) . ( $k === $step ? ' is-on' : '' ) . '" href="' . esc_url( self::url( ( $k === $step ? array() : array( 'stato' => $k ) ) + $args ) ) . '"' . ( $k === $step ? ' aria-current="true"' : '' ) . '><strong>' . (int) $count[ $k ] . '</strong><span>' . esc_html( $l ) . '</span><small>' . esc_html( self::HINTS[ $k ] ) . '</small></a>';
		}
		echo '</div>';
		self::senders();
		echo '<section class="cvm-card cvm-section"><form class="cvm-search" method="get" role="search"><input type="hidden" name="page" value="cvm-checkin">' . ( $step ? '<input type="hidden" name="stato" value="' . esc_attr( $step ) . '">' : '' ) . '<label class="cvm-search-q"><span>Cerca</span><input type="search" name="cerca" value="' . esc_attr( $q ) . '" placeholder="Nome, cognome, numero di prenotazione, email, telefono, data"></label><label><span>Portale</span><select name="portale"><option value="">Tutti</option>';
		asort( $portals );
		foreach ( $portals as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $portal, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label><label><span>Periodo</span><select name="periodo">';
		foreach ( array( 'prossimi' => 'In arrivo e in casa', 'passati' => 'Già partiti', 'tutti' => 'Tutti' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $period, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label><button class="button button-primary">Cerca</button>' . ( $args || $step ? ' <a class="button" href="' . esc_url( self::url() ) . '">Azzera</a>' : '' ) . '</form>';
		if ( '' !== $q ) {
			echo '<p class="description">' . count( $list ) . ' risultati, in tutti i periodi. ' . ( $deep ? 'Ho cercato anche tra le persone registrate.' : 'Per cercare anche tra le persone registrate, <a href="' . esc_url( self::url( array( 'tab' => 'ricevute' ) ) ) . '">apri l\'archivio</a>.' ) . '</p>';
		}
		if ( ! $list ) {
			echo '<p>' . ( $args || $step ? 'Nessuna prenotazione con questi filtri.' : 'Nessun arrivo in programma. Le prenotazioni compaiono da Beds24, oppure da Smoobu se il collegamento è attivo.' ) . '</p>';
		} else {
			$adm = Modules::enabled( 'compliance' );
			echo '<div class="cvm-table-scroll"><table class="widefat striped cvm-guests"><thead><tr><th>Ospite</th><th>Soggiorno</th><th>Check-in online</th>' . ( $adm ? '<th>Polizia</th><th>Comune</th>' : '' ) . '<th>Azioni</th></tr></thead><tbody>';
			foreach ( array_slice( $list, 0, 150 ) as [ $b, $s, $k ] ) {
				self::row( $b, $s, $k, $adm );
			}
			echo '</tbody></table></div>' . ( count( $list ) > 150 ? '<p class="description">Mostro le prime 150: usa la ricerca per le altre.</p>' : '' );
		}
		echo '</section>';
		if ( Settings::get( 'smoobu.live', true ) && array_filter( $list, static fn( $x ) => 'smoobu' === $x[0]['source'] ) ) {
			$err = (string) get_option( 'cvm_smoobu_error', '' );
			echo '' !== $err ? '<div class="notice notice-warning inline"><p>Prenotazioni da Smoobu non aggiornate: ' . esc_html( $err ) . '</p></div>' : '<p class="description">Le prenotazioni arrivano da Smoobu, in sola lettura. I check-in fatti su MyVikey qui non si vedono.</p>';
		}
		echo '<details class="cvm-card cvm-section" data-ci-booking="' . ( $test ? (int) $test['id'] : 0 ) . '"><summary><strong>Prova il percorso dell\'ospite</strong></summary><p>' . ( $test ? 'La prenotazione di prova è pronta: apri la pagina come la vede l\'ospite.' : 'Crea una prenotazione finta, lontana nel tempo, e fai il check-in come un ospite.' ) . '</p><p>' . ( $test ? '<a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( Service::url( $test ) ) . '">Apri il check-in di prova</a> <a class="button" href="' . esc_url( self::url( array( 'booking' => (int) $test['id'] ) ) ) . '">Apri la scheda</a> <button type="button" class="button" data-ci-do="test-off" data-ask="Togliere la prenotazione di prova e i suoi dati?">Togli la prova</button>' : '<button type="button" class="button" data-ci-do="test-on" data-ask="">Crea la prova</button>' ) . '</p><p class="cvm-result" aria-live="polite"></p></details>';
	}

	/** @param array<string,mixed> $b @param array<string,mixed> $s */
	private static function row( array $b, array $s, string $k, bool $adm ): void {
		$url = self::url( array( 'booking' => (int) $b['id'] ) );
		$ref = (string) $b['channel_ref'] ?: ( in_array( $b['source'], array( 'direct', 'beds24' ), true ) ? (string) $b['external_id'] : '' );
		$sub = Channels::label( (string) $b['channel'] ) . ( '' !== $ref ? ' · ' . $ref : '' ) . ( Police::is_test( $b ) ? ' · prova' : '' );
		$chk = '<span class="cvm-ci is-' . $k . '">' . esc_html( 'send' === $k || 'done' === $k ? 'Completato' : self::STEPS[ $k ] ) . '</span>';
		if ( 'done' === $k && ! $s['submitted'] ) {
			$chk .= '<br><small>Fatto con un altro servizio</small>';
		}
		if ( 'partial' === $k ) {
			$chk .= '<br><small>Manca: ' . esc_html( implode( ', ', self::missing( $s ) ) ) . '</small>';
		}
		$off = static function ( string $st, array $labels, string $why, bool $on ) use ( $b, $s ): string {
			if ( ! $on ) {
				return '<small>Da collegare</small>';
			}
			if ( in_array( $st, array( 'sent', 'manual' ), true ) ) {
				return '<span class="cvm-ci is-ok">✓ ' . esc_html( $labels[ $st ] ) . '</span>';
			}
			if ( '' === $st && ( ! $s['ready'] || $b['arrival'] > Util::today() || Police::is_test( $b ) ) ) {
				return '<small>' . esc_html( $s['ready'] && ! Police::is_test( $b ) ? 'Dal giorno di arrivo' : '—' ) . '</small>';
			}
			return '<span class="cvm-ci is-no">' . esc_html( $labels[ $st ] ) . '</span>';
		};
		$act = array(
			'todo'    => '<button type="button" class="button" data-ci-do="remind" data-ask="Mandare all\'ospite il promemoria con il link del check-in?">Manda promemoria</button> ',
			'partial' => '<button type="button" class="button" data-ci-do="remind" data-ask="Mandare all\'ospite il promemoria con il link del check-in?">Manda promemoria</button> ',
			'review'  => '<a class="button button-primary" href="' . esc_url( $url ) . '">Guarda e accetta</a> ',
			'send'    => '<a class="button button-primary" href="' . esc_url( $url ) . '#invio">Controlla e invia</a> ',
			'done'    => '<a class="button" href="' . esc_url( $url ) . '">Apri</a> ',
		)[ $k ];
		if ( in_array( $k, array( 'todo', 'partial' ), true ) ) {
			$act = ( $b['departure'] >= Util::today() && GoLive::allows( $b ) ? $act . '<button type="button" class="button" data-ci-copy="' . esc_url( Service::url( $b ) ) . '">Copia link</button> ' : '' ) . ( 'partial' === $k ? '<a class="button" href="' . esc_url( $url ) . '">Apri</a>' : '' );
		}
		echo '<tr data-ci-booking="' . (int) $b['id'] . '"><td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( self::name( $b ) ) . '</strong></a><br><small>' . esc_html( $sub ) . '</small></td><td>' . esc_html( Util::format_date_it( (string) $b['arrival'], false ) . ' → ' . Util::format_date_it( (string) $b['departure'], false ) ) . '<br><small>' . esc_html( self::when( (string) $b['arrival'], (string) $b['departure'] ) ) . '</small></td><td data-l="Check-in">' . $chk . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $adm ) {
			echo '<td data-l="Polizia">' . $off( Police::status( $s['row'] ), Police::LABELS, '', \CVM\Police\Client::configured() ) . '</td><td data-l="Comune">' . $off( Motourist::status( $b, $s['row'] ), Motourist::LABELS, '', \CVM\Motourist\Client::configured() ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<td>' . $act . '<span class="cvm-result" aria-live="polite"></span></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private static function detail( array $b ): void {
		$s   = Service::state( $b );
		$g   = Store::guests( $s['row'] );
		$btn = static fn( string $do, string $l, bool $main = false, string $ask = '' ): string => '<button type="button" class="button' . ( $main ? ' button-primary' : '' ) . '" data-ci-do="' . $do . '" data-ask="' . esc_attr( $ask ) . '">' . esc_html( $l ) . '</button> ';
		echo '<p><a href="' . esc_url( self::url() ) . '">‹ Tutti gli ospiti</a></p><section class="cvm-card cvm-section" data-ci-booking="' . (int) $b['id'] . '"><h2>' . esc_html( self::name( $b ) ) . '</h2><p>' . esc_html( Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ) ) . '</p><p>' . self::pills( $s ) . '</p><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$h = '<button type="button" class="button" data-ci-copy="' . esc_url( Service::url( $b ) ) . '">Copia link del check-in</button> ';
		if ( ! $s['submitted'] ) {
			$h .= \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) ? '<a class="button button-primary" target="_blank" href="' . esc_url( Service::url( $b ) ) . '">Registra tu gli ospiti</a> ' . $btn( 'elsewhere-off', 'Non l\'ha fatto altrove' ) . '<br><small>Copia qui i dati dall\'altro servizio: poi schedina e Comune partono da questo plugin. Ricorda di spegnere l\'invio di là.</small> ' : $btn( 'elsewhere', 'Ha già fatto il check-in altrove' ) . '<br><small>Se lo ha già fatto con un altro servizio: niente promemoria, e schedina e Comune li mandi da lì.</small> ';
		}
		if ( $s['submitted'] ) {
			if ( ! $s['ready'] && \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) ) {
				$h .= $btn( 'migrated', 'Documenti e tassa già a posto altrove', true );
			}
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
			if ( '' === Service::erase_blocker( $b, $s['row'] ) ) {
				$h .= $btn( 'erase', 'Cancella i dati delle persone', false, 'Nomi, date di nascita e documenti di tutti gli ospiti di questa prenotazione spariscono per sempre. Restano ricevute e riepilogo della tassa. Continuare?' );
			}
		}
		echo $h . '<span class="cvm-result" aria-live="polite"></span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $s['ready'] && ! $s['row']['info_at'] ) {
			echo '<div class="notice notice-error inline"><p><strong>Le informazioni non sono ancora partite.</strong> Premi "Manda le informazioni", oppure copia il link della guida e mandalo tu.</p></div>';
		}
		if ( $s['row']['info_at'] ) {
			echo '<p>✓ Informazioni inviate all\'ospite il ' . esc_html( Admin::format_dt( (string) $s['row']['info_at'] ) ) . '</p>';
		}
		if ( $s['paid'] - $s['due'] >= 0.01 ) {
			echo '<div class="notice notice-warning inline"><p>Ha pagato ' . esc_html( Util::money( $s['paid'] - $s['due'] ) ) . ' in più del dovuto: puoi rimborsarli <a href="#rimborso">qui sotto</a>.</p></div>';
		}
		if ( 'test' === $s['row']['stripe_mode'] && 'stripe' === $s['row']['tax_method'] ) {
			echo '<div class="notice notice-warning inline"><p>Pagamento fatto con Stripe in modalità test: non è denaro vero.</p></div>';
		}
		echo '</section>';
		\CVM\Checkin\Refund::card( $b, $s );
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
		self::contract( (int) $b['id'], $s );
		if ( Modules::enabled( 'compliance' ) ) {
			CompliancePage::booking( $b, $s );
		}
		echo '<section class="cvm-card cvm-section"><h2>Persone</h2><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Cognome e nome</th><th>Nascita</th><th>Cittadinanza</th><th>Residenza</th><th>Documento</th><th>Tassa</th></tr></thead><tbody>';
		foreach ( $g as $x ) {
			$child = Tax::age( $x['birth'], (string) $b['arrival'] ) < (int) Settings::get( 'checkin.tax_child_age', 12 );
			echo '<tr><td><strong>' . esc_html( $x['last'] . ' ' . $x['first'] ) . '</strong><br>' . esc_html( self::ROLES[ $x['role'] ] . ' · ' . $x['sex'] ) . '</td><td>' . esc_html( Util::format_date_it( $x['birth'], false ) . ' · ' . $place( $x, 'birth' ) ) . '</td><td>' . esc_html( $x['citizenship'] ) . '</td><td>' . esc_html( empty( $x['residence_country'] ) ? 'come il primo' : $place( $x, 'residence' ) ) . '</td><td>' . ( isset( $x['doc'] ) ? esc_html( self::DOCS[ $x['doc'] ] . ' ' . $x['num'] . ' · ' . $place( $x, 'doc' ) ) : '—' ) . '</td><td>' . esc_html( Tax::label( $child ? 'child' : $x['exempt'] ) ) . ( ! $child && '' !== $x['exempt'] ? '<br><strong>Da verificare</strong>' : '' ) . '</td></tr>';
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

	/** @param array<string,mixed> $s */
	private static function contract( int $id, array $s ): void {
		$d = Contract::data( $s['row'] );
		if ( $s['contract'] && ! $d ) {
			return;
		}
		$x = $d['done'] ?? null;
		echo '<section class="cvm-card cvm-section" data-ci-booking="' . $id . '"><h2>Contratto</h2>';
		if ( $x ) {
			$u = wp_nonce_url( add_query_arg( array( 'action' => 'cvm_contract', 'booking' => $id ), admin_url( 'admin-post.php' ) ), 'cvm_contract' );
			echo '<p>' . esc_html( ( 'sign' === $x['kind'] ? '✓ Firmato da ' : 'Regole lette da ' ) . $x['name'] . ' il ' . wp_date( 'd/m/Y H:i', (int) strtotime( $x['at'] ) ) ) . '</p>' . ( Contract::signed( $s['row'] ) ? '' : '<div class="notice notice-warning inline"><p>L\'ospite principale adesso è un altro: deve firmare di nuovo.</p></div>' ) . '<p><a class="button" target="_blank" rel="noopener" href="' . esc_url( $u ) . '">Apri e stampa</a></p>';
		}
		if ( ! $s['contract'] ) {
			echo '<p>L\'ospite non lo ha ancora firmato.</p><p><button type="button" class="button" data-ci-do="contract-skip" data-ask="Mandare avanti il check-in senza il contratto firmato?">Vai avanti senza firma</button></p>';
		} elseif ( ! empty( $d['waived'] ) && ! $x ) {
			echo '<p>Hai deciso di andare avanti senza firma.</p>';
		}
		echo '<p class="cvm-result" aria-live="polite"></p></section>';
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
				echo '<tr><td>' . esc_html( Util::format_date_it( (string) $b['arrival'], false ) ) . '</td><td>' . (int) ( $t['guests'] ?? 0 ) . '</td><td>' . (int) ( $t['paying'] ?? 0 ) . ' × ' . (int) ( $t['nights'] ?? 0 ) . '</td><td>' . esc_html( $e ? implode( ', ', $e ) : '—' ) . '</td><td>' . esc_html( ! empty( $t['portal'] ) ? 'Incassa il portale' : Util::money( $a ) ) . '</td><td>' . esc_html( Util::money( (float) $r['tax_paid'] ) ) . ( (float) $r['tax_refunded'] > 0 ? '<br><small>rimborsati ' . esc_html( Util::money( (float) $r['tax_refunded'] ) ) . '</small>' : '' ) . '</td></tr>';
			}
			echo '</tbody><tfoot><tr><th colspan="4">Totale</th><th>' . esc_html( Util::money( $due ) ) . '</th><th>' . esc_html( Util::money( $paid ) ) . '</th></tr></tfoot></table></div>';
		}
		echo '</section>';
		\CVM\Checkin\History::render();
	}
}
