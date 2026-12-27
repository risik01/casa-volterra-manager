<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Channels\Beds24Client;
use CVM\Channels\Beds24Verifier;
use CVM\Installer;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Payments;
use CVM\Rest\PublicApi;
use CVM\Secrets;
use CVM\Settings;
use CVM\Sync;
use CVM\Updater;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Le schermate dell'area amministrativa.
 */
final class Pages {

	public const STATUS_LABELS = array(
		'confirmed' => 'Confermata',
		'request'   => 'Richiesta',
		'pending'   => 'In pagamento',
		'cancelled' => 'Cancellata',
		'block'     => 'Blocco',
	);

	private const SOURCE_LABELS = array(
		'beds24' => 'Beds24',
		'ical'   => 'iCal',
		'smoobu' => 'Smoobu (storico)',
		'manual' => 'Inserita qui',
		'direct' => 'Sito',
	);

	/* ---------- Componenti ---------- */

	private static function header( string $title, string $subtitle = '' ): void {
		echo '<div class="wrap cvm-wrap"><div class="cvm-head"><h1 class="cvm-title">' . esc_html( $title ) . '</h1>';
		if ( '' !== $subtitle ) {
			echo '<span class="cvm-subtitle">' . esc_html( $subtitle ) . '</span>';
		}
		echo '</div><hr class="wp-header-end">';
		Admin::sim_banner();
	}

	private static function footer(): void {
		echo '<p class="cvm-version">Casa Volterra Manager ' . esc_html( CVM_VERSION ) . '</p></div>';
	}

	public static function channel_badge( string $channel ): string {
		$channels = Settings::channels();
		$c        = $channels[ $channel ] ?? $channels['other'];
		return sprintf(
			'<span class="cvm-badge" style="--cvm-c:%s">%s</span>',
			esc_attr( $c['color'] ),
			esc_html( $c['label'] )
		);
	}

	public static function status_badge( string $status ): string {
		return sprintf( '<span class="cvm-status cvm-status-%1$s">%2$s</span>', esc_attr( $status ), esc_html( self::STATUS_LABELS[ $status ] ?? $status ) );
	}

	private static function guest_name( array $b ): string {
		if ( 'block' === $b['status'] ) {
			$n = trim( (string) $b['last_name'] );
			return '' !== $n ? $n : 'Blocco';
		}
		$n = trim( $b['first_name'] . ' ' . $b['last_name'] );
		return '' !== $n ? $n : 'Ospite ' . Channels::label( (string) $b['channel'] );
	}

	private static function guests_label( array $b ): string {
		$a = (int) $b['adults'];
		$c = (int) $b['children'];
		if ( 0 === $a && 0 === $c ) {
			return '—';
		}
		return $a . ( 1 === $a ? ' adulto' : ' adulti' ) . ( $c ? ', ' . $c . ( 1 === $c ? ' bambino' : ' bambini' ) : '' );
	}

	private static function copy_field( string $value, string $label ): void {
		$id = 'cvm-copy-' . substr( md5( $label . $value ), 0, 8 );
		echo '<div class="cvm-copy"><input type="text" readonly class="large-text code" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" aria-label="' . esc_attr( $label ) . '">';
		echo '<button type="button" class="button" data-cvm-copy="#' . esc_attr( $id ) . '">Copia</button></div>';
	}

	private static function action_button( string $label, string $endpoint, array $attrs = array(), string $class = 'button' ): void {
		$extra = '';
		foreach ( $attrs as $k => $v ) {
			$extra .= ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		echo '<button type="button" class="' . esc_attr( $class ) . '" data-cvm-post="' . esc_attr( $endpoint ) . '"' . $extra . '>' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/* ---------- Calendario ---------- */

	public static function calendar(): void {
		self::header( 'Calendario', Settings::get( 'property.name', '' ) );
		echo '<div id="cvm-calendar" class="cvm-cal" aria-live="polite"><div class="cvm-cal-loading">Caricamento del calendario…</div></div>';
		echo '<noscript><p>Il calendario ha bisogno di JavaScript.</p></noscript>';
		self::footer();
	}

	/* ---------- Cruscotto ---------- */

	public static function dashboard(): void {
		self::header( 'Cruscotto', Admin::today_label() );

		$health = Admin::health();
		if ( $health ) {
			echo '<div class="cvm-health">';
			foreach ( $health as $h ) {
				echo '<div class="cvm-alert cvm-alert-' . esc_attr( $h['type'] ) . '">' . esc_html( $h['text'] );
				if ( ! empty( $h['link'] ) ) {
					echo ' <a href="' . esc_url( $h['link'] ) . '">Apri</a>';
				}
				echo '</div>';
			}
			echo '</div>';
		}

		$today    = Util::today();
		$tomorrow = Util::add_days( $today, 1 );
		$current  = Bookings::current( $today );
		$next     = Bookings::next_arrival( Util::add_days( $today, $current ? 1 : 0 ) );

		echo '<div class="cvm-grid">';

		// In casa ora.
		echo '<section class="cvm-card"><h2>In casa ora</h2>';
		if ( $current ) {
			echo '<p class="cvm-big">' . esc_html( self::guest_name( $current ) ) . '</p>';
			echo '<p>' . self::channel_badge( (string) $current['channel'] ) . ' ' . esc_html( self::guests_label( $current ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<p class="cvm-muted">Partenza ' . esc_html( Util::format_date_it( (string) $current['departure'] ) ) . ' entro le ' . esc_html( (string) Settings::get( 'property.checkout_time' ) ) . '</p>';
		} else {
			echo '<p class="cvm-big cvm-free">Libera</p>';
		}
		if ( $next ) {
			echo '<p class="cvm-next"><span class="cvm-muted">Prossimo arrivo</span><br><strong>' . esc_html( Util::format_date_it( (string) $next['arrival'] ) ) . '</strong> · ' . esc_html( self::guest_name( $next ) ) . ' ' . self::channel_badge( (string) $next['channel'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</section>';

		// Oggi e domani.
		foreach ( array( $today => 'Oggi', $tomorrow => 'Domani' ) as $day => $label ) {
			$arr = Bookings::arrivals( $day );
			$dep = Bookings::departures( $day );
			echo '<section class="cvm-card"><h2>' . esc_html( $label ) . ' <span class="cvm-muted">' . esc_html( Util::format_date_it( $day ) ) . '</span></h2>';
			if ( ! $arr && ! $dep ) {
				echo '<p class="cvm-muted">Nessun arrivo né partenza.</p>';
			}
			foreach ( $dep as $b ) {
				echo '<div class="cvm-move cvm-move-out"><span class="cvm-move-tag">Partenza</span> <strong>' . esc_html( self::guest_name( $b ) ) . '</strong> ' . self::channel_badge( (string) $b['channel'] ) . '<span class="cvm-muted"> entro le ' . esc_html( (string) Settings::get( 'property.checkout_time' ) ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			foreach ( $arr as $b ) {
				$time = '' !== (string) $b['arrival_time'] ? 'arrivo previsto ' . $b['arrival_time'] : 'check-in dalle ' . Settings::get( 'property.checkin_time' );
				echo '<div class="cvm-move cvm-move-in"><span class="cvm-move-tag">Arrivo</span> <strong>' . esc_html( self::guest_name( $b ) ) . '</strong> ' . self::channel_badge( (string) $b['channel'] ) . '<span class="cvm-muted"> ' . esc_html( self::guests_label( $b ) . ' · ' . $time ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</section>';
		}

		// Occupazione.
		$m0_from = wp_date( 'Y-m-01' );
		$m1_from = Util::add_days( wp_date( 'Y-m-t' ), 1 );
		$m2_from = Util::add_days( substr( $m1_from, 0, 8 ) . gmdate( 't', strtotime( $m1_from ) ), 1 );
		$currency = (string) Settings::get( 'property.currency', 'EUR' );
		echo '<section class="cvm-card"><h2>Occupazione</h2>';
		foreach ( array( array( $m0_from, $m1_from ), array( $m1_from, $m2_from ) ) as [ $f, $t ] ) {
			$o    = Bookings::occupancy( $f, $t );
			$pct  = (int) round( $o['occupancy'] * 100 );
			$name = wp_date( 'F Y', strtotime( $f . ' 12:00:00' ) );
			echo '<div class="cvm-occ"><div class="cvm-occ-head"><span>' . esc_html( ucfirst( $name ) ) . '</span><strong>' . esc_html( (string) $pct ) . '%</strong></div>';
			echo '<div class="cvm-bar" role="img" aria-label="' . esc_attr( $pct . '% occupato' ) . '"><span style="width:' . esc_attr( (string) min( 100, $pct ) ) . '%"></span></div>';
			echo '<div class="cvm-muted">' . esc_html( sprintf( '%d notti su %d · %s lordi', $o['nights'], $o['available'], Util::money( $o['revenue'], $currency ) ) ) . '</div></div>';
		}
		echo '</section>';

		// Prossimi arrivi.
		$upcoming = array_values(
			array_filter(
				Bookings::dedupe( Bookings::in_range( $today, Util::add_days( $today, 120 ) ) ),
				static fn( $b ) => $b['arrival'] >= $today && in_array( $b['status'], array( 'confirmed', 'request' ), true )
			)
		);
		echo '<section class="cvm-card cvm-card-wide"><h2>Prossimi arrivi</h2>';
		if ( ! $upcoming ) {
			echo '<p class="cvm-muted">Nessun arrivo nei prossimi 120 giorni.</p>';
		} else {
			echo '<table class="widefat striped cvm-table"><thead><tr><th>Arrivo</th><th>Notti</th><th>Ospite</th><th>Canale</th><th>Ospiti</th><th class="num">Totale</th></tr></thead><tbody>';
			foreach ( array_slice( $upcoming, 0, 8 ) as $b ) {
				echo '<tr><td>' . esc_html( Util::format_date_it( (string) $b['arrival'] ) ) . '</td><td>' . esc_html( (string) $b['nights'] ) . '</td>';
				echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings&booking=' . (int) $b['id'] ) ) . '">' . esc_html( self::guest_name( $b ) ) . '</a></td>';
				echo '<td>' . self::channel_badge( (string) $b['channel'] ) . '</td><td>' . esc_html( self::guests_label( $b ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td class="num">' . esc_html( (float) $b['total'] > 0 ? Util::money( (float) $b['total'], (string) $b['currency'] ) : '—' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</section>';

		// Sincronizzazione.
		self::sync_card();

		echo '</div>';
		self::footer();
	}

	private static function sync_card(): void {
		$s    = Sync::state();
		$mode = Settings::get( 'beds24.simulation', true ) ? 'Simulazione' : ( Secrets::has( 'beds24_refresh_token' ) ? 'Beds24' : 'Beds24 non collegato' );
		echo '<section class="cvm-card"><h2>Sincronizzazione</h2>';
		echo '<dl class="cvm-dl"><dt>Modalità</dt><dd>' . esc_html( $mode ) . '</dd>';
		echo '<dt>Ultima riuscita</dt><dd>' . esc_html( Admin::format_dt( (string) ( $s['last_success'] ?? '' ) ) ) . '</dd>';
		echo '<dt>Ultimo giro</dt><dd>' . esc_html( Admin::format_dt( (string) ( $s['last_run'] ?? '' ) ) ) . ( ! empty( $s['last_reason'] ) ? ' <span class="cvm-muted">(' . esc_html( (string) $s['last_reason'] ) . ')</span>' : '' ) . '</dd>';
		$sum = (array) ( $s['last_summary'] ?? array() );
		foreach ( array( 'beds24' => 'Beds24', 'ical' => 'iCal' ) as $k => $label ) {
			if ( ! isset( $sum[ $k ] ) ) {
				continue;
			}
			$x = (array) $sum[ $k ];
			$t = ! empty( $x['error'] ) ? 'Errore: ' . $x['error'] : sprintf( '%d lette, %d nuove, %d modificate, %d cancellate', $x['read'] ?? 0, $x['created'] ?? 0, $x['updated'] ?? 0, $x['cancelled'] ?? 0 );
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $t ) . '</dd>';
		}
		echo '</dl><p>';
		self::action_button( 'Sincronizza ora', 'sync', array( 'data-reload' => '1' ), 'button button-primary' );
		echo '</p><div class="cvm-result" aria-live="polite"></div></section>';
	}

	/* ---------- Prenotazioni ---------- */

	/**
	 * @return array<string,string>
	 */
	public static function booking_filters(): array {
		$src = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$get = static fn( string $k ): string => isset( $src[ $k ] ) ? sanitize_text_field( wp_unslash( (string) $src[ $k ] ) ) : '';
		$f   = array(
			'from'    => $get( 'from' ),
			'to'      => $get( 'to' ),
			'channel' => sanitize_key( $get( 'channel' ) ),
			'status'  => sanitize_key( $get( 'status' ) ),
			'source'  => sanitize_key( $get( 'source' ) ),
			'search'  => $get( 's' ),
			'order'   => 'asc' === $get( 'order' ) ? 'asc' : 'desc',
		);
		if ( '' !== $f['from'] && ! Util::is_date( $f['from'] ) ) {
			$f['from'] = '';
		}
		if ( '' !== $f['to'] && ! Util::is_date( $f['to'] ) ) {
			$f['to'] = '';
		}
		return $f;
	}

	public static function bookings(): void {
		$id = isset( $_GET['booking'] ) ? (int) $_GET['booking'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $id ) {
			self::booking_detail( $id );
			return;
		}
		self::header( 'Prenotazioni' );
		$f      = self::booking_filters();
		$page   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = Bookings::search( $f, $page, 25 );

		echo '<form method="get" class="cvm-filters"><input type="hidden" name="page" value="cvm-bookings">';
		echo '<label>Dal <input type="date" name="from" value="' . esc_attr( $f['from'] ) . '"></label>';
		echo '<label>Al <input type="date" name="to" value="' . esc_attr( $f['to'] ) . '"></label>';
		echo '<label>Canale <select name="channel"><option value="">Tutti</option>';
		foreach ( Settings::channels() as $k => $c ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $f['channel'], $k, false ) . '>' . esc_html( $c['label'] ) . '</option>';
		}
		echo '</select></label><label>Stato <select name="status"><option value="">Tutti</option>';
		foreach ( self::STATUS_LABELS as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $f['status'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label><label>Sorgente <select name="source"><option value="">Tutte</option>';
		foreach ( self::SOURCE_LABELS as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $f['source'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label><label>Cerca <input type="search" name="s" value="' . esc_attr( $f['search'] ) . '" placeholder="Nome, email, codice"></label>';
		echo '<label>Ordine <select name="order"><option value="desc" ' . selected( $f['order'], 'desc', false ) . '>Più recenti</option><option value="asc" ' . selected( $f['order'], 'asc', false ) . '>Più vecchie</option></select></label>';
		echo '<button class="button">Filtra</button> <a class="button-link" href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings' ) ) . '">Azzera</a></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-inline-form"><input type="hidden" name="action" value="cvm_export_bookings">';
		foreach ( array( 'from', 'to', 'channel', 'status', 'source', 'order' ) as $k ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $f[ $k ] ) . '">';
		}
		echo '<input type="hidden" name="s" value="' . esc_attr( $f['search'] ) . '">';
		wp_nonce_field( 'cvm_export_bookings' );
		echo '<button class="button">Esporta CSV</button> <span class="cvm-muted">' . esc_html( sprintf( '%d prenotazioni', $result['total'] ) ) . '</span></form>';

		if ( ! $result['items'] ) {
			echo '<div class="cvm-empty">Nessuna prenotazione con questi filtri.</div>';
		} else {
			echo '<table class="widefat striped cvm-table cvm-bookings"><thead><tr><th>Arrivo</th><th>Partenza</th><th class="num">Notti</th><th>Ospite</th><th>Canale</th><th>Ospiti</th><th class="num">Totale</th><th>Stato</th><th>Riferimento</th></tr></thead><tbody>';
			foreach ( $result['items'] as $b ) {
				$url = admin_url( 'admin.php?page=cvm-bookings&booking=' . (int) $b['id'] );
				echo '<tr class="' . ( 'cancelled' === $b['status'] ? 'cvm-row-cancelled' : '' ) . '">';
				echo '<td>' . esc_html( Util::format_date_it( (string) $b['arrival'] ) ) . '</td>';
				echo '<td>' . esc_html( Util::format_date_it( (string) $b['departure'] ) ) . '</td>';
				echo '<td class="num">' . esc_html( (string) $b['nights'] ) . '</td>';
				echo '<td><a href="' . esc_url( $url ) . '"><strong>' . esc_html( self::guest_name( $b ) ) . '</strong></a>' . ( (int) $b['is_simulated'] ? ' <span class="cvm-sim-tag">prova</span>' : '' ) . '</td>';
				echo '<td>' . self::channel_badge( (string) $b['channel'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( self::guests_label( $b ) ) . '</td>';
				echo '<td class="num">' . esc_html( (float) $b['total'] > 0 ? Util::money( (float) $b['total'], (string) $b['currency'] ) : '—' ) . '</td>';
				echo '<td>' . self::status_badge( (string) $b['status'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td class="cvm-muted">' . esc_html( (string) ( $b['channel_ref'] ?: $b['external_id'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			$pages = (int) ceil( $result['total'] / 25 );
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				);
				echo '</div></div>';
			}
		}
		self::footer();
	}

	private static function booking_detail( int $id ): void {
		$b = Bookings::find( $id );
		self::header( 'Prenotazione' );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings' ) ) . '">← Tutte le prenotazioni</a></p>';
		if ( ! $b ) {
			echo '<div class="cvm-empty">Prenotazione non trovata.</div>';
			self::footer();
			return;
		}
		$currency = (string) $b['currency'];
		echo '<div class="cvm-detail-head"><h2>' . esc_html( self::guest_name( $b ) ) . '</h2> ' . self::channel_badge( (string) $b['channel'] ) . ' ' . self::status_badge( (string) $b['status'] ) . ( (int) $b['is_simulated'] ? ' <span class="cvm-sim-tag">prova</span>' : '' ) . ( Modules::enabled( 'messages' ) && 'block' !== $b['status'] ? ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=cvm-messages&booking=' . (int) $b['id'] ) ) . '">Messaggi</a>' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="cvm-grid">';

		echo '<section class="cvm-card"><h2>Soggiorno</h2><dl class="cvm-dl">';
		echo '<dt>Arrivo</dt><dd>' . esc_html( Util::format_date_it( (string) $b['arrival'] ) ) . ( '' !== (string) $b['arrival_time'] ? ' · ore ' . esc_html( (string) $b['arrival_time'] ) : '' ) . '</dd>';
		echo '<dt>Partenza</dt><dd>' . esc_html( Util::format_date_it( (string) $b['departure'] ) ) . '</dd>';
		echo '<dt>Notti</dt><dd>' . esc_html( (string) $b['nights'] ) . '</dd>';
		echo '<dt>Ospiti</dt><dd>' . esc_html( self::guests_label( $b ) ) . '</dd>';
		echo '<dt>Lingua · paese</dt><dd>' . esc_html( trim( strtoupper( (string) $b['lang'] ) . ' · ' . (string) $b['country'], ' ·' ) ?: '—' ) . '</dd>';
		echo '</dl></section>';

		echo '<section class="cvm-card"><h2>Contatti</h2><dl class="cvm-dl">';
		echo '<dt>Email</dt><dd>' . ( '' !== (string) $b['email'] ? '<a href="mailto:' . esc_attr( (string) $b['email'] ) . '">' . esc_html( (string) $b['email'] ) . '</a>' : '—' ) . '</dd>';
		echo '<dt>Telefono</dt><dd>' . ( '' !== (string) $b['phone'] ? '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', (string) $b['phone'] ) ) . '">' . esc_html( (string) $b['phone'] ) . '</a>' : '—' ) . '</dd>';
		echo '</dl></section>';

		StatsPage::guest_card( $b );
		$stay = 'confirmed' === $b['status'] ? \CVM\Stats\Report::of( (int) $b['id'] ) : null;
		if ( $stay ) { // Anche gli importi letti sul portale o da Smoobu.
			$b['total']      = $stay['gross'];
			$b['commission'] = $stay['commission'];
		}
		$net = (float) $b['total'] - (float) $b['commission'];
		echo '<section class="cvm-card"><h2>Importi</h2><dl class="cvm-dl">';
		echo '<dt>Totale</dt><dd>' . esc_html( Util::money( (float) $b['total'], $currency ) ) . '</dd>';
		echo '<dt>Commissione</dt><dd>' . esc_html( $stay && 'manca' === $stay['how'] ? 'Non si sa' : Util::money( (float) $b['commission'], $currency ) . ( $stay && 'stima' === $stay['how'] ? ' (stimata)' : '' ) ) . '</dd>';
		echo '<dt>Netto</dt><dd><strong>' . esc_html( Util::money( $net, $currency ) ) . '</strong></dd>';
		echo '</dl></section>';

		echo '<section class="cvm-card"><h2>Riferimenti</h2><dl class="cvm-dl">';
		echo '<dt>Codice portale</dt><dd>' . esc_html( (string) $b['channel_ref'] ?: '—' ) . '</dd>';
		echo '<dt>ID esterno</dt><dd>' . esc_html( (string) $b['external_id'] ?: '—' ) . '</dd>';
		echo '<dt>Sorgente</dt><dd>' . esc_html( self::SOURCE_LABELS[ $b['source'] ] ?? (string) $b['source'] ) . '</dd>';
		echo '<dt>Prenotata il</dt><dd>' . esc_html( Admin::format_dt( (string) ( $b['booked_at'] ?? '' ) ) ) . '</dd>';
		echo '<dt>Aggiornata il</dt><dd>' . esc_html( Admin::format_dt( (string) $b['updated_at'] ) ) . '</dd>';
		echo '</dl>';
		if ( Bookings::can_mark( $b ) ) {
			$on = 'confirmed' === $b['status'];
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_booking_mark"><input type="hidden" name="booking_id" value="' . (int) $b['id'] . '"><input type="hidden" name="on" value="' . ( $on ? '1' : '' ) . '">';
			wp_nonce_field( 'cvm_booking_mark' );
			echo '<p><button class="button">' . ( $on ? 'Segna come cancellata' : 'Rimetti confermata' ) . '</button></p><p class="description">' . ( $on ? 'Se sul portale risulta cancellata e qui no. Esce dalle statistiche, i dati restano e l\'ospite non riceve niente.' : 'L\'hai segnata tu come cancellata.' ) . '</p></form>';
		}
		echo '</section>';

		if ( 'direct' === $b['source'] && Modules::enabled( 'direct' ) ) {
			self::direct_payments( $b );
		}

		echo '<section class="cvm-card cvm-card-wide"><h2>Note</h2>';
		if ( '' !== trim( (string) $b['guest_notes'] ) ) {
			echo '<h3>Dall\'ospite</h3><blockquote class="cvm-quote">' . nl2br( esc_html( trim( (string) $b['guest_notes'] ) ) ) . '</blockquote>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_booking_notes"><input type="hidden" name="booking_id" value="' . (int) $b['id'] . '">';
		wp_nonce_field( 'cvm_booking_notes' );
		echo '<label for="cvm-internal-notes"><h3>Note interne</h3></label><textarea id="cvm-internal-notes" name="internal_notes" rows="4" class="large-text" placeholder="Visibili solo a te. Non vengono mai inviate ai portali.">' . esc_textarea( (string) $b['internal_notes'] ) . '</textarea>';
		echo '<p><button class="button button-primary">Salva note</button></p></form></section>';

		echo '</div>';
		self::footer();
	}

	/**
	 * Pagamenti e azioni di una prenotazione fatta sul sito.
	 *
	 * @param array<string,mixed> $b
	 */
	private static function direct_payments( array $b ): void {
		$id       = (int) $b['id'];
		$payments = Payments::for_booking( $id );
		$quote    = \CVM\Direct\Service::quote_of( $b );
		$cur      = (string) $b['currency'];
		$mode     = (string) ( $quote['stripe'] ?? 'test' );
		echo '<section class="cvm-card cvm-card-wide cvm-direct-box" data-booking="' . $id . '"><h2>Prenotazione dal sito ' . ( 'test' === $mode ? '<span class="cvm-pill cvm-pill-info">Stripe test</span>' : '' ) . '</h2>';

		if ( ! empty( $quote['lines'] ) ) {
			echo '<details><summary>Preventivo accettato dall\'ospite</summary><table class="widefat cvm-table"><tbody>';
			foreach ( (array) $quote['lines'] as $l ) {
				echo '<tr><td>' . esc_html( (string) $l['label'] ) . '</td><td class="num">' . esc_html( Util::money( (float) $l['amount'], $cur ) ) . '</td></tr>';
			}
			echo '<tr><td><strong>Totale</strong></td><td class="num"><strong>' . esc_html( Util::money( (float) ( $quote['total'] ?? 0 ), $cur ) ) . '</strong></td></tr>';
			$g = (array) ( $quote['guests'] ?? array() );
			if ( ! empty( $g['infants'] ) || ! empty( $g['pets'] ) ) {
				echo '<tr><td colspan="2">' . esc_html( trim( ( ! empty( $g['infants'] ) ? $g['infants'] . ' neonati ' : '' ) . ( ! empty( $g['pets'] ) ? $g['pets'] . ' animali' : '' ) ) ) . '</td></tr>';
			}
			if ( ! empty( $quote['invoice'] ) ) {
				echo '<tr><td colspan="2"><strong>Dati fattura:</strong> ' . nl2br( esc_html( (string) $quote['invoice'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></details>';
		}

		echo '<table class="widefat cvm-table"><thead><tr><th>Tipo</th><th>Stato</th><th class="num">Importo</th><th class="num">Rimborsato</th><th>Data</th><th></th></tr></thead><tbody>';
		if ( ! $payments ) {
			echo '<tr><td colspan="6">Nessun pagamento.</td></tr>';
		}
		foreach ( $payments as $p ) {
			$date = 'paid' === $p['status'] || 'refunded' === $p['status'] ? Admin::format_dt( (string) $p['paid_at'] ) : ( '' !== (string) $p['due_date'] ? 'previsto il ' . Util::format_date_it( (string) $p['due_date'] ) : Admin::format_dt( (string) $p['created_at'] ) );
			echo '<tr><td>' . esc_html( Payments::KIND_LABELS[ $p['kind'] ] ?? $p['kind'] ) . '</td><td>' . esc_html( Payments::STATUS_LABELS[ $p['status'] ] ?? $p['status'] ) . ( '' !== (string) $p['error'] && in_array( $p['status'], array( 'failed', 'processing' ), true ) ? '<br><small class="cvm-err">' . esc_html( (string) $p['error'] ) . '</small>' : '' ) . '</td>';
			echo '<td class="num">' . esc_html( Util::money( (float) $p['amount'], $cur ) ) . '</td><td class="num">' . ( (float) $p['refunded'] > 0 ? esc_html( Util::money( (float) $p['refunded'], $cur ) ) : '—' ) . '</td><td>' . esc_html( $date ) . '</td><td>';
			if ( in_array( $p['status'], array( 'paid', 'refunded' ), true ) && 'security' !== $p['kind'] && (float) $p['amount'] - (float) $p['refunded'] > 0.009 ) {
				echo '<button type="button" class="button-link" data-cvm-refund="' . (int) $p['id'] . '" data-max="' . esc_attr( number_format( (float) $p['amount'] - (float) $p['refunded'], 2, '.', '' ) ) . '">Rimborsa</button>';
			}
			if ( '' !== (string) $p['stripe_intent'] ) {
				$dash = 'https://dashboard.stripe.com/' . ( 'test' === $p['mode'] ? 'test/' : '' ) . 'payments/' . rawurlencode( (string) $p['stripe_intent'] );
				echo ( in_array( $p['status'], array( 'paid', 'refunded' ), true ) && 'security' !== $p['kind'] ? ' · ' : '' ) . '<a href="' . esc_url( $dash ) . '" target="_blank" rel="noopener">Stripe</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$paid = Payments::net_paid( $payments );
		echo '<p>Incassato finora: <strong>' . esc_html( Util::money( $paid, $cur ) ) . '</strong> su ' . esc_html( Util::money( (float) $b['total'], $cur ) ) . '.</p>';

		echo '<div class="cvm-actions">';
		$balance  = Payments::latest( $id, 'balance' );
		$security = Payments::latest( $id, 'security' );
		if ( 'confirmed' === $b['status'] ) {
			if ( $balance && in_array( $balance['status'], array( 'scheduled', 'failed' ), true ) ) {
				self::action_button( 'Addebita il saldo ora', 'direct/bookings/' . $id . '/charge-balance', array( 'data-confirm' => 'Addebitare adesso ' . Util::money( (float) $balance['amount'], $cur ) . ' sulla carta salvata?', 'data-reload' => '1' ) );
			}
			if ( $security && 'authorized' === $security['status'] ) {
				echo '<button type="button" class="button" data-cvm-security="capture" data-max="' . esc_attr( (string) $security['amount'] ) . '">Trattieni dalla cauzione…</button>';
				self::action_button( 'Libera la cauzione', 'direct/bookings/' . $id . '/security', array( 'data-input' => '#cvm-sec-release:action', 'data-confirm' => 'Liberare la cauzione sulla carta dell\'ospite?', 'data-reload' => '1' ) );
				echo '<input type="hidden" id="cvm-sec-release" value="release">';
			}
			self::action_button( 'Rimanda l\'email di conferma', 'direct/bookings/' . $id . '/resend' );
			if ( '' === (string) $b['external_id'] && Modules::enabled( 'beds24' ) ) {
				self::action_button( 'Invia a Beds24', 'direct/bookings/' . $id . '/push', array( 'data-reload' => '1' ) );
			}
			$suggest = \CVM\Direct\Service::policy_refund( $b );
			echo '<button type="button" class="button cvm-button-danger" data-cvm-cancel="' . $id . '" data-suggest="' . esc_attr( number_format( $suggest, 2, '.', '' ) ) . '" data-paid="' . esc_attr( number_format( $paid, 2, '.', '' ) ) . '">Cancella prenotazione…</button>';
		} elseif ( 'pending' === $b['status'] ) {
			echo '<p class="description">In attesa del pagamento fino a ' . esc_html( Admin::format_dt( (string) $b['hold_expires'] ) ) . '. Poi le date si liberano da sole.</p>';
			echo '<button type="button" class="button" data-cvm-cancel="' . $id . '" data-suggest="0" data-paid="0">Libera subito le date</button>';
		}
		echo '</div><div class="cvm-result" aria-live="polite"></div>';
		$link = \CVM\Direct\Frontend::manage_url( (string) $b['public_token'] );
		echo '<p class="description">Pagina dell\'ospite: <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener">apri</a></p>';
		echo '</section>';
	}

	/* ---------- Collegamenti ---------- */

	public static function connections(): void {
		self::header( 'Collegamenti' );
		$sections = array(
			'beds24'        => array( 'Beds24', 'beds24_section' ),
			'canali'        => array( 'Canali', 'channels_section' ),
			'homeassistant' => array( 'Home Assistant', 'ha_section' ),
			'ical'          => array( 'iCal', 'ical_section' ),
			'smoobu'        => array( 'Smoobu', 'smoobu_section' ),
		);
		$anchors  = array(
			'homeassistant' => 'ha',
		);
		$active   = array();
		foreach ( $sections as $id => $s ) {
			if ( 'canali' === $id || Modules::enabled( $id ) ) {
				$active[ $id ] = $s;
			}
		}
		echo '<nav class="cvm-tabs">';
		foreach ( $active as $id => $s ) {
			echo '<a href="#' . esc_attr( $anchors[ $id ] ?? $id ) . '">' . esc_html( $s[0] ) . '</a>';
		}
		echo '</nav>';
		foreach ( $active as $s ) {
			self::{$s[1]}();
		}
		$off = array_diff_key( $sections, $active );
		if ( $off ) {
			echo '<p class="description">Spenti: ' . esc_html( implode( ', ', array_map( static fn( $s ) => $s[0], $off ) ) ) . '. Si accendono in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-modules' ) ) . '">Moduli</a>.</p>';
		}
		self::footer();
	}

	/* ---------- Moduli ---------- */

	public static function modules(): void {
		self::header( 'Moduli', 'Un unico plugin, funzioni da accendere quando servono' );
		$toggle = array_map( static fn( $id ) => "modules.{$id}", Modules::toggleable() );
		Form::open( 'modules', $toggle, 'cvm-modules' );
		echo '<div class="cvm-modules">';
		foreach ( Modules::all() as $id => $m ) {
			$planned = ! empty( $m['planned'] );
			$core    = ! empty( $m['core'] );
			echo '<div class="cvm-module' . ( $planned ? ' cvm-module-planned' : '' ) . '"><div class="cvm-module-text"><h3>' . esc_html( $m['name'] ) . '</h3><p>' . esc_html( $m['description'] ) . '</p></div><div class="cvm-module-ctl">';
			if ( $core ) {
				echo '<span class="cvm-pill cvm-pill-ok">Sempre attivo</span>';
			} elseif ( $planned ) {
				echo '<span class="cvm-pill cvm-pill-info">In arrivo · ' . esc_html( $m['planned'] ) . '</span>';
			} else {
				Form::control( "modules.{$id}", Settings::schema()[ "modules.{$id}" ] );
			}
			echo '</div></div>';
		}
		echo '</div>';
		echo '<p class="description">Spegnere un modulo non cancella dati né impostazioni: si nascondono le sue pagine e si fermano le sue attività automatiche.</p>';
		Form::close( 'Salva moduli' );
		self::footer();
	}

	private static function beds24_section(): void {
		$sim       = (bool) Settings::get( 'beds24.simulation', true );
		$connected = Secrets::has( 'beds24_refresh_token' );
		$state     = Beds24Client::state();

		echo '<section class="cvm-card cvm-section" id="beds24"><h2>Beds24 <span class="cvm-pill ' . esc_attr( $sim ? 'cvm-pill-info' : ( $connected ? 'cvm-pill-ok' : 'cvm-pill-err' ) ) . '">' . esc_html( $sim ? 'Simulazione' : ( $connected ? 'Collegato' : 'Non collegato' ) ) . '</span></h2>';
		echo '<p class="cvm-lead">Beds24 è il collegamento certificato con Airbnb, Booking.com e Vrbo. Il plugin legge da lì prenotazioni e prezzi e ci scrive blocchi e prezzi.</p>';

		Form::open( 'beds24-mode', array( 'beds24.simulation' ), 'cvm-connections' );
		Form::table( array( 'beds24.simulation' ) );
		Form::close( 'Salva modalità' );

		echo '<div class="cvm-sub"><h3>1. Collega l\'account</h3>';
		if ( $connected ) {
			echo '<p>Collegato il ' . esc_html( wp_date( 'j M Y, H:i', (int) ( $state['connected_at'] ?? time() ) ) ) . '.</p>';
		}
		echo '<ol class="cvm-steps"><li>In Beds24 apri <em>Impostazioni → Marketplace → API</em> (o <em>Apps &amp; Integrations → API</em>) e genera un <strong>codice invito</strong>.</li>';
		echo '<li>Concedi i permessi: lettura e scrittura su <code>bookings</code>, <code>bookings-personal</code>, <code>inventory</code>; lettura e scrittura su <code>properties</code> (la scrittura serve solo al supplemento ospiti).</li>';
		echo '<li>Incolla qui il codice entro 15 minuti e premi Collega.</li></ol>';
		echo '<div class="cvm-row"><input type="text" class="regular-text code" id="cvm-beds24-code" placeholder="Codice invito" autocomplete="off">';
		self::action_button( $connected ? 'Ricollega' : 'Collega', 'beds24/setup', array( 'data-input' => '#cvm-beds24-code:code', 'data-fill-properties' => '1' ), 'button button-primary' );
		if ( $connected ) {
			self::action_button( 'Scollega', 'beds24/disconnect', array( 'data-confirm' => 'Scollegare Beds24? Le prenotazioni già salvate restano.', 'data-reload' => '1' ) );
		}
		echo '</div><div class="cvm-result" aria-live="polite"></div></div>';

		echo '<div class="cvm-sub"><h3>2. Scegli struttura e camera</h3>';
		Form::open( 'beds24-room', array( 'beds24.property_id', 'beds24.room_id' ), 'cvm-connections' );
		echo '<div class="cvm-row"><select id="cvm-beds24-rooms" data-current="' . esc_attr( Settings::get( 'beds24.property_id', '' ) . '|' . Settings::get( 'beds24.room_id', '' ) ) . '"><option value="">— Premi "Carica camere" —</option>';
		if ( '' !== (string) Settings::get( 'beds24.room_id', '' ) ) {
			echo '<option value="' . esc_attr( Settings::get( 'beds24.property_id', '' ) . '|' . Settings::get( 'beds24.room_id', '' ) ) . '" selected>Struttura ' . esc_html( (string) Settings::get( 'beds24.property_id', '' ) ) . ' · camera ' . esc_html( (string) Settings::get( 'beds24.room_id', '' ) ) . '</option>';
		}
		echo '</select>';
		echo '<button type="button" class="button" data-cvm-get="beds24/properties" data-fill-select="#cvm-beds24-rooms">Carica camere</button></div>';
		echo '<input type="hidden" name="' . esc_attr( Form::name( 'beds24.property_id' ) ) . '" id="cvm-beds24-property" value="' . esc_attr( (string) Settings::get( 'beds24.property_id', '' ) ) . '">';
		echo '<input type="hidden" name="' . esc_attr( Form::name( 'beds24.room_id' ) ) . '" id="cvm-beds24-room" value="' . esc_attr( (string) Settings::get( 'beds24.room_id', '' ) ) . '">';
		echo '<div class="cvm-result" aria-live="polite"></div>';
		Form::close( 'Salva camera' );
		echo '</div>';

		echo '<div class="cvm-sub"><h3>3. Notifiche immediate (webhook)</h3>';
		echo '<p>Chiedi al supporto Beds24 di attivare i <em>booking webhooks</em> dell\'API v2 e di inviarli a questo indirizzo. Senza webhook le prenotazioni arrivano comunque, al controllo periodico.</p>';
		self::copy_field( PublicApi::webhook_url(), 'URL webhook Beds24' );
		if ( ! empty( $state['webhook_confirmed'] ) ) {
			echo '<p class="cvm-ok">Ultimo webhook ricevuto: ' . esc_html( wp_date( 'j M Y, H:i', (int) $state['webhook_confirmed'] ) ) . '</p>';
		}
		echo '</div>';

		self::verify_block();

		echo '<details class="cvm-sub"><summary>Opzioni avanzate</summary>';
		$adv = array( 'beds24.base_url', 'beds24.sync_minutes', 'beds24.lookback_days', 'beds24.lookahead_days', 'beds24.rates_days', 'beds24.rates_hours', 'beds24.price_slot', 'beds24.push_blocks', 'beds24.push_rates' );
		Form::open( 'beds24-advanced', $adv, 'cvm-connections' );
		Form::table( $adv );
		Form::close();
		echo '</details>';

		echo '<div class="cvm-actions">';
		self::action_button( 'Prova connessione', 'test/beds24' );
		self::action_button( 'Sincronizza ora', 'sync', array( 'data-reload' => '0' ) );
		echo '</div><div class="cvm-result" aria-live="polite"></div>';
		echo '</section>';
	}

	private static function verify_block(): void {
		echo '<div class="cvm-sub" id="beds24-verify"><h3>4. Verifica il collegamento</h3>';
		echo '<p>Prova sul tuo account tutto quello che serve prima di disdire Smoobu: permessi, camera, prenotazioni, dati degli ospiti, importi, portali riconosciuti, prezzi, messaggi, webhook e limite di chiamate.</p>';
		echo '<p><label class="cvm-check"><input type="checkbox" id="cvm-verify-write" value="1"> Includi le prove di scrittura</label><br><span class="description">Riscrive uguale un prezzo tra 10 e 13 mesi e crea un blocco di una notte libera in quel periodo, cancellandolo subito. I portali possono vedere quella notte chiusa per qualche secondo.</span></p>';
		echo '<div class="cvm-actions">';
		self::action_button( 'Avvia la verifica', 'beds24/verify', array( 'data-input' => '#cvm-verify-write:write', 'data-render' => 'verify' ), 'button button-primary' );
		echo '</div><div class="cvm-result" aria-live="polite"></div>';
		echo '<div class="cvm-verify" data-cvm-verify>';
		$last = Beds24Verifier::last();
		if ( $last ) {
			self::verify_list( $last );
		}
		echo '</div></div>';
	}

	/**
	 * @param array<string,mixed> $r
	 */
	public static function verify_list( array $r ): void {
		$icons = array(
			'ok'   => '✓',
			'warn' => '!',
			'fail' => '✕',
			'skip' => '–',
		);
		$s     = $r['summary'];
		echo '<p class="cvm-verify-head">' . esc_html( sprintf( 'Verifica del %s%s: %d ok, %d da sistemare, %d non riuscite.', wp_date( 'j M Y, H:i', (int) $r['ts'] ), $r['simulated'] ? ' (simulazione)' : '', $s['ok'], $s['warn'], $s['fail'] ) ) . '</p>';
		echo '<ul class="cvm-checklist">';
		foreach ( $r['checks'] as $c ) {
			echo '<li class="cvm-check-' . esc_attr( $c['status'] ) . '"><span class="cvm-check-icon" aria-hidden="true">' . esc_html( $icons[ $c['status'] ] ?? '' ) . '</span><div><strong>' . esc_html( $c['label'] ) . '</strong><span>' . esc_html( $c['detail'] ) . '</span></div></li>';
		}
		echo '</ul>';
	}

	private static function channels_section(): void {
		$paths = Settings::paths_with_prefix( 'channels.' );
		echo '<section class="cvm-card cvm-section" id="canali"><h2>Canali</h2>';
		echo '<p class="cvm-lead">Etichetta e colore nel calendario; la commissione serve ai report e, se vuoi, a coprirla nel prezzo del portale. Ricarichi e prezzi per portale sono in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-pricing&tab=portali' ) ) . '">Prezzi → Portali</a>.</p>';
		$paths = array_values( array_filter( $paths, static fn( $p ) => (bool) preg_match( '/\.(label|color|commission)$/', $p ) ) );
		Form::open( 'channels', $paths, 'cvm-connections' );
		echo '<table class="widefat cvm-table cvm-channels"><thead><tr><th>Canale</th><th>Etichetta</th><th>Colore</th><th>Commissione %</th></tr></thead><tbody>';
		$schema = Settings::schema();
		foreach ( array_keys( Settings::channel_defaults() ) as $key ) {
			echo '<tr><td>' . self::channel_badge( $key ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( array( 'label', 'color', 'commission' ) as $field ) {
				$path = "channels.{$key}.{$field}";
				echo '<td>';
				Form::control( $path, $schema[ $path ] );
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		Form::close( 'Salva canali' );
		echo '</section>';
	}

	private static function ha_section(): void {
		$token = Secrets::get( 'ha_token' );
		echo '<section class="cvm-card cvm-section" id="ha"><h2>Home Assistant</h2>';
		echo '<p class="cvm-lead">Home Assistant legge lo stato della casa ogni pochi minuti con il token. In più, se è raggiungibile da internet, il sito può avvisarlo subito con un webhook.</p>';

		echo '<div class="cvm-sub"><h3>Lettura dello stato</h3>';
		echo '<p>Indirizzo da interrogare:</p>';
		self::copy_field( PublicApi::status_url(), 'URL stato' );
		echo '<p>Token (header <code>Authorization: Bearer …</code>):</p>';
		echo '<div class="cvm-copy"><input type="password" readonly class="large-text code" id="cvm-ha-token" value="' . esc_attr( $token ) . '" aria-label="Token Home Assistant">';
		echo '<button type="button" class="button" data-cvm-toggle-secret="#cvm-ha-token">Mostra</button><button type="button" class="button" data-cvm-copy="#cvm-ha-token">Copia</button>';
		self::action_button( 'Rigenera', 'ha/regenerate-token', array( 'data-confirm' => 'Il token attuale smetterà di funzionare. Continuare?', 'data-fill-input' => '#cvm-ha-token:token' ) );
		echo '</div><div class="cvm-result" aria-live="polite"></div>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cvm_ha_yaml' ), 'cvm_ha_yaml' ) ) . '">Scarica il pacchetto YAML per Home Assistant</a></p>';
		echo '<details><summary>Prova da terminale</summary><pre class="cvm-pre">curl -H "Authorization: Bearer ' . esc_html( substr( $token, 0, 4 ) ) . '…" ' . esc_html( PublicApi::status_url() ) . '</pre></details>';
		echo '</div>';

		echo '<div class="cvm-sub"><h3>Notifiche immediate</h3>';
		$paths = array( 'ha.enabled', 'ha.webhook_url', 'ha.events', 'ha.include_guest_data' );
		Form::open( 'ha', $paths, 'cvm-connections' );
		Form::table( $paths );
		Form::close();
		echo '<div class="cvm-actions">';
		self::action_button( 'Invia un messaggio di prova', 'test/ha' );
		echo '</div><div class="cvm-result" aria-live="polite"></div></div>';
		echo '</section>';
	}

	private static function ical_section(): void {
		echo '<section class="cvm-card cvm-section" id="ical"><h2>Calendari iCal</h2>';
		echo '<p class="cvm-lead">Riserva quando un portale non passa da Beds24. Un iCal porta solo le date occupate: niente prezzi, niente messaggi.</p>';
		$paths = array( 'ical.enabled', 'ical.feeds', 'ical.export_include_blocks' );
		Form::open( 'ical', $paths, 'cvm-connections' );
		Form::table( $paths );
		Form::close();
		echo '<div class="cvm-sub"><h3>Calendario in uscita</h3><p>Da incollare nei portali che sincronizzano via iCal. Contiene solo le date occupate, senza nomi.</p>';
		self::copy_field( PublicApi::ical_url(), 'URL iCal in uscita' );
		echo '</div><div class="cvm-actions">';
		self::action_button( 'Prova i calendari', 'test/ical' );
		echo '</div><div class="cvm-result" aria-live="polite"></div></section>';
	}

	private static function smoobu_section(): void {
		echo '<section class="cvm-card cvm-section" id="smoobu"><h2>Smoobu <span class="cvm-pill cvm-pill-info">solo import</span></h2>';
		echo '<p class="cvm-lead">Serve per portare qui lo storico delle prenotazioni prima di disdire Smoobu. Le chiamate usano la firma HMAC richiesta da Smoobu.</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-form"><input type="hidden" name="action" value="cvm_save_secrets"><input type="hidden" name="cvm_redirect" value="cvm-connections">';
		wp_nonce_field( 'cvm_save_secrets' );
		echo '<table class="form-table"><tbody>';
		foreach ( array( 'smoobu_api_key' => 'Chiave API', 'smoobu_api_secret' => 'Segreto API (HMAC)' ) as $key => $label ) {
			$masked = Secrets::masked( $key );
			echo '<tr><th scope="row"><label for="cvm-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<input type="password" class="regular-text code" id="cvm-' . esc_attr( $key ) . '" name="cvm_secret_' . esc_attr( $key ) . '" autocomplete="off" placeholder="' . esc_attr( '' !== $masked ? $masked . ' (salvata)' : 'Non impostata' ) . '">';
			if ( '' !== $masked ) {
				echo ' <label class="cvm-check"><input type="checkbox" name="cvm_clear_' . esc_attr( $key ) . '" value="1"> Rimuovi</label>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table><p class="description">In Smoobu: <em>Avanzate → Chiavi API</em>. Lascia vuoto per non cambiare.</p>';
		echo '<p class="submit"><button class="button button-primary">Salva credenziali</button></p></form>';

		$paths = array( 'smoobu.live', 'smoobu.apartment_id', 'smoobu.base_url' );
		Form::open( 'smoobu', $paths, 'cvm-connections' );
		Form::table( $paths );
		Form::close();
		echo '<div class="cvm-actions">';
		self::action_button( 'Prova connessione ed elenca appartamenti', 'test/smoobu' );
		echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=cvm-tools#import' ) ) . '">Vai all\'import dello storico</a>';
		echo '</div><div class="cvm-result" aria-live="polite"></div></section>';
	}

	/* ---------- Impostazioni ---------- */

	public static function settings(): void {
		self::header( 'Impostazioni' );

		echo '<section class="cvm-card cvm-section"><h2>Struttura</h2>';
		$p = Settings::paths_with_prefix( 'property.' );
		Form::open( 'property', $p, 'cvm-settings' );
		Form::table( $p );
		Form::close();
		echo '</section>';

		echo '<section class="cvm-card cvm-section"><h2>Calendario</h2>';
		$p = Settings::paths_with_prefix( 'calendar.' );
		Form::open( 'calendar', $p, 'cvm-settings' );
		Form::table( $p );
		Form::close();
		echo '<p class="description">Colori ed etichette dei canali si trovano in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections#canali' ) ) . '">Collegamenti → Canali</a>. Il ruolo <strong>Casa Volterra · Staff</strong> vede solo il calendario.</p>';
		echo '</section>';

		echo '<section class="cvm-card cvm-section"><h2>Generale</h2>';
		$p = Settings::paths_with_prefix( 'general.' );
		Form::open( 'general', $p, 'cvm-settings' );
		Form::table( $p );
		Form::close();
		$rel = Updater::enabled() ? Updater::latest() : null;
		if ( $rel ) {
			echo '<p class="description">Ultima release su GitHub: <strong>' . esc_html( $rel['version'] ) . '</strong> (installata ' . esc_html( CVM_VERSION ) . ').</p>';
		}
		echo '</section>';

		echo '<section class="cvm-card cvm-section"><h2>Esporta e importa la configurazione</h2>';
		echo '<p>Il file contiene tutte le impostazioni tranne credenziali e token.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-inline-form"><input type="hidden" name="action" value="cvm_export_settings">';
		wp_nonce_field( 'cvm_export_settings' );
		echo '<button class="button">Esporta configurazione</button></form>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-inline-form"><input type="hidden" name="action" value="cvm_import_settings">';
		wp_nonce_field( 'cvm_import_settings' );
		echo '<input type="file" name="cvm_config" accept="application/json,.json" required> <button class="button">Importa</button></form>';
		echo '</section>';

		self::footer();
	}

	/* ---------- Strumenti ---------- */

	public static function tools(): void {
		self::header( 'Strumenti' );
		echo '<div class="cvm-grid">';
		self::sync_card();

		if ( Modules::enabled( 'smoobu' ) ) {
			self::smoobu_import_card();
		}

		echo '<section class="cvm-card"><h2>Dati di prova</h2><p>Cancella prenotazioni e prezzi di simulazione. Se la simulazione è attiva, al prossimo giro verranno rigenerati.</p>';
		self::action_button( 'Cancella i dati di prova', 'tools/purge-simulated', array( 'data-confirm' => 'Cancellare i dati di simulazione?' ) );
		echo '<div class="cvm-result" aria-live="polite"></div></section>';
		self::tools_rest();
	}

	private static function smoobu_import_card(): void {
		echo '<section class="cvm-card" id="import"><h2>Import storico da Smoobu</h2>';
		if ( ! Secrets::has( 'smoobu_api_key' ) || ! Secrets::has( 'smoobu_api_secret' ) ) {
			echo '<p class="cvm-alert cvm-alert-warning">Prima inserisci chiave e segreto in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections#smoobu' ) ) . '">Collegamenti → Smoobu</a>.</p>';
		}
		$default_from = gmdate( 'Y-01-01', strtotime( '-2 years' ) );
		echo '<p>Porta qui le prenotazioni passate. Ripeterlo è sicuro: aggiorna quelle già importate.</p>';
		echo '<div class="cvm-row"><label>Dal <input type="date" id="cvm-imp-from" value="' . esc_attr( $default_from ) . '"></label>';
		echo '<label>Al <input type="date" id="cvm-imp-to" value="' . esc_attr( Util::today() ) . '"></label></div>';
		echo '<p><label class="cvm-check"><input type="checkbox" id="cvm-imp-future" value="1"> Importa anche le prenotazioni future</label><br><span class="description">Solo se Beds24 non è ancora collegato: dopo il passaggio le future arrivano da Beds24.</span></p>';
		self::action_button( 'Importa', 'import/smoobu', array( 'data-input' => '#cvm-imp-from:from,#cvm-imp-to:to,#cvm-imp-future:include_future' ), 'button button-primary' );
		echo '<div class="cvm-result" aria-live="polite"></div></section>';
	}

	private static function tools_rest(): void {

		echo '<section class="cvm-card"><h2>Pianificazione</h2><dl class="cvm-dl">';
		foreach ( array( 'cvm_sync_tick' => 'Controllo sincronizzazione', 'cvm_daily' => 'Attività giornaliere', 'cvm_sync_now' => 'Sincronizzazione immediata' ) as $hook => $label ) {
			$next = wp_next_scheduled( $hook );
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $next ? wp_date( 'j M Y, H:i:s', $next ) : 'non pianificata' ) . '</dd>';
		}
		echo '<dt>WP-Cron</dt><dd>' . esc_html( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'disattivato (serve un cron di sistema)' : 'attivo' ) . '</dd>';
		echo '</dl></section>';

		global $wpdb;
		echo '<section class="cvm-card"><h2>Sistema</h2><dl class="cvm-dl">';
		echo '<dt>Plugin</dt><dd>' . esc_html( CVM_VERSION . ' · schema ' . get_option( 'cvm_db_version' ) ) . '</dd>';
		echo '<dt>WordPress</dt><dd>' . esc_html( get_bloginfo( 'version' ) ) . '</dd>';
		echo '<dt>PHP</dt><dd>' . esc_html( PHP_VERSION ) . '</dd>';
		echo '<dt>Database</dt><dd>' . esc_html( (string) $wpdb->db_server_info() ) . '</dd>';
		echo '<dt>Fuso orario</dt><dd>' . esc_html( wp_timezone_string() ) . '</dd>';
		echo '<dt>Cifratura</dt><dd>' . esc_html( function_exists( 'sodium_crypto_secretbox' ) ? 'libsodium disponibile' : 'libsodium MANCANTE' ) . ( defined( 'CVM_SECRET_KEY' ) ? ' · chiave CVM_SECRET_KEY' : ' · chiave dai salt di WordPress' ) . '</dd>';
		echo '</dl></section>';

		echo '</div>';
		self::log_section();
		self::footer();
	}

	private static function log_section(): void {
		$level   = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$channel = isset( $_GET['channel'] ) ? sanitize_key( wp_unslash( $_GET['channel'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page    = isset( $_GET['lpage'] ) ? max( 1, (int) $_GET['lpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$res     = Log::query( $level, $channel, $page, 50 );

		echo '<section class="cvm-card cvm-section" id="log"><h2>Registro attività</h2>';
		echo '<form method="get" class="cvm-filters"><input type="hidden" name="page" value="cvm-tools">';
		echo '<label>Livello <select name="level"><option value="">Tutti</option>';
		foreach ( array( 'info' => 'Info', 'warning' => 'Avvisi', 'error' => 'Errori' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $level, $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></label><label>Area <select name="channel"><option value="">Tutte</option>';
		foreach ( array( 'sync', 'beds24', 'ical', 'smoobu', 'ha', 'admin' ) as $c ) {
			echo '<option value="' . esc_attr( $c ) . '" ' . selected( $channel, $c, false ) . '>' . esc_html( $c ) . '</option>';
		}
		echo '</select></label><button class="button">Filtra</button></form>';

		if ( ! $res['items'] ) {
			echo '<div class="cvm-empty">Nessuna voce.</div>';
		} else {
			echo '<table class="widefat striped cvm-table cvm-log"><thead><tr><th>Quando</th><th>Livello</th><th>Area</th><th>Messaggio</th></tr></thead><tbody>';
			foreach ( $res['items'] as $row ) {
				echo '<tr><td class="cvm-nowrap">' . esc_html( Admin::format_dt( (string) $row['created_at'] ) ) . '</td><td><span class="cvm-level cvm-level-' . esc_attr( (string) $row['level'] ) . '">' . esc_html( (string) $row['level'] ) . '</span></td><td>' . esc_html( (string) $row['channel'] ) . '</td><td>' . esc_html( (string) $row['message'] );
				if ( ! empty( $row['context'] ) ) {
					echo '<details><summary>Dettagli</summary><pre class="cvm-pre">' . esc_html( (string) wp_json_encode( json_decode( (string) $row['context'], true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
			$pages = (int) ceil( $res['total'] / 50 );
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'base'    => add_query_arg( 'lpage', '%#%' ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				);
				echo '</div></div>';
			}
		}
		echo '</section>';
	}
}
