<?php
namespace CVM\Admin;

use CVM\Installer;
use CVM\Log;
use CVM\Modules;
use CVM\Pricing\ChannelPricing;
use CVM\Pricing\Claude;
use CVM\Pricing\Engine;
use CVM\Pricing\Holidays;
use CVM\Pricing\Learning;
use CVM\Pricing\Radar;
use CVM\Repo\Events;
use CVM\Repo\Rates;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Casa Volterra → Prezzi: proposte del giorno per giorno, regole, prezzi per portale, eventi e radar.
 */
final class PricingPage {

	public const TABS = array(
		'proposte' => 'Proposte',
		'regole'   => 'Regole',
		'portali'  => 'Portali',
		'eventi'   => 'Eventi e radar',
	);

	private const MONTHS = array( 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre' );

	public static function init(): void {
		add_action( 'admin_post_cvm_save_anthropic', array( self::class, 'save_key' ) );
	}

	private static function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'proposte'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( self::TABS[ $tab ] ) ? $tab : 'proposte';
	}

	private static function url( string $tab, array $args = array() ): string {
		return add_query_arg( array( 'page' => 'cvm-pricing', 'tab' => $tab ) + $args, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		$tab = self::tab();
		echo '<div class="wrap cvm-wrap"><div class="cvm-head"><h1 class="cvm-title">Prezzi</h1><span class="cvm-subtitle">Dinamici, per portale, con gli eventi intorno a Volterra</span></div><hr class="wp-header-end">';
		Admin::sim_banner();
		self::strip();
		echo '<nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $label ) {
			$badge = '';
			if ( 'eventi' === $k ) {
				$n     = Events::count_by_status()['proposed'] ?? 0;
				$badge = $n ? ' <span class="cvm-count">' . (int) $n . '</span>' : '';
			}
			echo '<a href="' . esc_url( self::url( $k ) ) . '" class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . $badge . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</nav>';
		switch ( $tab ) {
			case 'regole':
				self::rules_tab();
				break;
			case 'portali':
				self::channels_tab();
				break;
			case 'eventi':
				self::events_tab();
				break;
			default:
				self::proposals_tab();
		}
		echo '<p class="cvm-version">Casa Volterra Manager ' . esc_html( CVM_VERSION ) . '</p></div>';
	}

	private static function strip(): void {
		$mode   = Engine::mode();
		$labels = array(
			'off'     => array( 'err', 'Pricing spento' ),
			'suggest' => array( 'info', 'Propone, tu approvi' ),
			'auto'    => array( 'ok', 'Automatico' ),
		);
		$state  = Engine::state();
		$rules  = ChannelPricing::rules();
		echo '<div class="cvm-strip">';
		echo '<span class="cvm-pill cvm-pill-' . esc_attr( $labels[ $mode ][0] ) . '">' . esc_html( $labels[ $mode ][1] ) . '</span>';
		if ( ! empty( $state['computed_at'] ) ) {
			echo '<span class="cvm-pill">Ricalcolo: ' . esc_html( wp_date( 'j M, H:i', (int) $state['computed_at'] ) ) . '</span>';
		}
		echo '<span class="cvm-pill cvm-pill-' . ( $rules ? 'ok' : 'info' ) . '">' . esc_html( $rules ? 'Prezzo dedicato: ' . implode( ', ', array_column( $rules, 'label' ) ) : 'Stesso prezzo su tutti i portali' ) . '</span>';
		$conf = Events::count_by_status();
		echo '<span class="cvm-pill">' . esc_html( sprintf( 'Eventi: %d confermati, %d da approvare', $conf['confirmed'] ?? 0, $conf['proposed'] ?? 0 ) ) . '</span>';
		echo '</div>';
	}

	/* ---------- Proposte ---------- */

	private static function proposals_tab(): void {
		if ( Modules::enabled( 'smoobu' ) && Settings::get( 'smoobu.live', true ) && \CVM\Secrets::has( 'smoobu_api_key' ) ) {
			\CVM\Import\SmoobuRates::card();
		}
		echo '<section class="cvm-card cvm-section"><h2>Come cambiano i prezzi</h2>';
		Form::open( 'pricing-mode', array( 'pricing.mode', 'pricing.auto_ask_pct' ), 'cvm-pricing' );
		Form::table( array( 'pricing.mode', 'pricing.auto_ask_pct' ) );
		Form::close( 'Salva' );
		echo '</section>';
		$today = Util::today();
		$horiz = Util::add_days( $today, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) );
		$all   = Engine::stored( $today, $horiz );
		$ch    = Engine::changes( $all );

		echo '<section class="cvm-card cvm-section"><div class="cvm-row cvm-row-between"><div>';
		if ( ! $all ) {
			echo '<h2>Nessuna proposta ancora</h2><p class="cvm-lead">Imposta le regole (stagioni, limiti) e premi <strong>Ricalcola ora</strong>: vedrai giorno per giorno il prezzo proposto e il perché.</p>';
		} else {
			$up   = count( array_filter( $ch, static fn( $r ) => null !== $r['current'] && $r['price'] > $r['current'] ) );
			$down = count( array_filter( $ch, static fn( $r ) => null !== $r['current'] && $r['price'] < $r['current'] ) );
			echo '<h2>' . esc_html( sprintf( '%d giorni da cambiare', count( $ch ) ) ) . '</h2><p class="cvm-lead">' . esc_html( sprintf( '%d in aumento, %d in diminuzione, %d senza prezzo attuale. I giorni prenotati e quelli bloccati a mano non si toccano.', $up, $down, count( $ch ) - $up - $down ) ) . '</p>';
		}
		echo '</div><div class="cvm-actions">';
		echo '<button type="button" class="button" data-cvm-post="pricing/compute" data-reload="1">Ricalcola ora</button>';
		if ( $ch ) {
			echo '<button type="button" class="button button-primary" data-cvm-post="pricing/apply" data-reload="1" data-confirm="Applicare ' . count( $ch ) . ' prezzi e inviarli ai portali?">Applica tutte le proposte</button>';
		}
		echo '<button type="button" class="button-link" data-cvm-post="pricing/apply" data-input="#cvm-nolimit:no_limit" data-reload="1" data-confirm="Ricalcolare senza il limite di variazione e applicare subito? Utile la prima volta.">Applica senza limite di variazione</button><input type="hidden" id="cvm-nolimit" value="1">';
		echo '</div></div><div class="cvm-result" aria-live="polite"></div>';
		if ( $all ) {
			self::chart( $all );
		}
		echo '</section>';

		if ( ! $all ) {
			return;
		}
		// Mese da vedere.
		$month = isset( $_GET['month'] ) && preg_match( '/^\d{4}-\d{2}$/', (string) $_GET['month'] ) ? (string) $_GET['month'] : substr( $today, 0, 7 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$first = $month . '-01';
		$next  = wp_date( 'Y-m', strtotime( $first . ' +1 month 12:00' ) );
		$prev  = wp_date( 'Y-m', strtotime( $first . ' -1 month 12:00' ) );
		$label = ucfirst( self::MONTHS[ (int) substr( $month, 5, 2 ) - 1 ] ) . ' ' . substr( $month, 0, 4 );

		echo '<section class="cvm-card cvm-section cvm-price-days" id="giorni"><div class="cvm-row cvm-row-between"><h2>' . esc_html( $label ) . '</h2><div class="cvm-actions">';
		if ( $prev >= substr( $today, 0, 7 ) ) {
			echo '<a class="button" href="' . esc_url( self::url( 'proposte', array( 'month' => $prev ) ) . '#giorni' ) . '">‹ Mese prima</a>';
		}
		echo '<a class="button" href="' . esc_url( self::url( 'proposte', array( 'month' => $next ) ) . '#giorni' ) . '">Mese dopo ›</a>';
		echo '</div></div>';

		$rules = ChannelPricing::rules();
		echo '<div class="cvm-table-scroll"><table class="widefat cvm-table cvm-price-table"><thead><tr><td class="check-column"><input type="checkbox" data-cvm-check-all></td><th>Giorno</th><th>Stato</th><th class="num">Attuale</th><th class="num">Proposto</th><th class="num">Notti min.</th><th>Perché</th>';
		foreach ( $rules as $r ) {
			echo '<th class="num">' . esc_html( $r['label'] ) . '</th>';
		}
		echo '<th></th></tr></thead><tbody>';
		$end = $next . '-01';
		for ( $d = max( $first, $today ); $d < $end; $d = Util::add_days( $d, 1 ) ) {
			$r = $all[ $d ] ?? null;
			if ( ! $r ) {
				continue;
			}
			$changed = isset( $ch[ $d ] );
			$state   = $r['booked'] ? '<span class="cvm-pill">Prenotata</span>' : ( $r['locked'] ? '<span class="cvm-pill cvm-pill-info">Bloccato a mano</span>' : '<span class="cvm-pill cvm-pill-ok">Libera</span>' );
			$delta   = '';
			if ( null !== $r['current'] && abs( $r['price'] - $r['current'] ) >= 0.01 ) {
				$pct   = $r['current'] > 0 ? round( ( $r['price'] / $r['current'] - 1 ) * 100 ) : 0;
				$delta = ' <span class="cvm-delta ' . ( $pct > 0 ? 'is-up' : 'is-down' ) . '">' . ( $pct > 0 ? '+' : '−' ) . abs( (int) $pct ) . '%</span>';
			}
			$reasons = array_slice( (array) ( $r['factors']['reasons'] ?? array() ), 1 );
			$dow     = wp_date( 'D j', strtotime( $d . ' 12:00' ) );
			echo '<tr class="' . ( $changed ? 'is-changed' : '' ) . ( $r['booked'] ? ' is-booked' : '' ) . '">';
			echo '<th class="check-column">' . ( $changed ? '<input type="checkbox" value="' . esc_attr( $d ) . '" data-cvm-day>' : '' ) . '</th>';
			echo '<td><strong>' . esc_html( $dow ) . '</strong></td><td>' . $state . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td class="num">' . ( null === $r['current'] ? '—' : esc_html( Util::money( (float) $r['current'] ) ) ) . '</td>';
			echo '<td class="num"><strong>' . esc_html( Util::money( (float) $r['price'] ) ) . '</strong>' . $delta . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$ms_now = null === $r['current_min_stay'] ? '—' : (string) $r['current_min_stay'];
			echo '<td class="num">' . esc_html( (string) $r['min_stay'] ) . ( (int) $r['current_min_stay'] !== (int) $r['min_stay'] ? ' <span class="cvm-muted">(ora ' . esc_html( $ms_now ) . ')</span>' : '' ) . '</td>';
			echo '<td class="cvm-reasons">' . ( $reasons ? '<span>' . implode( '</span><span>', array_map( 'esc_html', $reasons ) ) . '</span>' : '<span class="cvm-muted">Solo prezzo di stagione</span>' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( $rules as $rule ) {
				echo '<td class="num">' . esc_html( Util::money( ChannelPricing::price( (float) $r['price'], $rule ) ) ) . '</td>';
			}
			echo '<td>';
			if ( ! $r['booked'] ) {
				echo '<button type="button" class="button-link" data-cvm-lock="' . esc_attr( $d ) . '" data-locked="' . ( $r['locked'] ? '0' : '1' ) . '">' . ( $r['locked'] ? 'Sblocca' : 'Blocca' ) . '</button>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<div class="cvm-actions"><button type="button" class="button button-primary" data-cvm-apply-selected disabled>Applica i giorni selezionati</button></div><div class="cvm-result" aria-live="polite"></div>';
		echo '<p class="description">Il prezzo dei portali è calcolato dal proposto con le regole della scheda Portali. "Blocca" tiene il prezzo attuale di quel giorno: il pricing non lo cambia finché non lo sblocchi (succede anche quando lo cambi a mano dal calendario).</p>';
		echo '</section>';
	}

	/**
	 * Grafico dei prossimi 12 mesi: prezzo attuale, proposto, eventi.
	 *
	 * @param array<string,array<string,mixed>> $all
	 */
	private static function chart( array $all ): void {
		$days = array_slice( $all, 0, 366, true );
		if ( count( $days ) < 2 ) {
			return;
		}
		$vals = array();
		foreach ( $days as $r ) {
			$vals[] = (float) $r['price'];
			if ( null !== $r['current'] ) {
				$vals[] = (float) $r['current'];
			}
		}
		$max = max( $vals ) * 1.08;
		$min = max( 0, min( $vals ) * 0.9 );
		$w   = 1000;
		$h   = 220;
		$n   = count( $days );
		$x   = static fn( int $i ) => round( 40 + $i * ( $w - 50 ) / max( 1, $n - 1 ), 1 );
		$y   = static fn( float $v ) => round( 10 + ( $h - 40 ) * ( 1 - ( $v - $min ) / max( 1, $max - $min ) ), 1 );
		$cur = '';
		$pro = '';
		$i   = 0;
		$ev  = '';
		$ticks = '';
		foreach ( $days as $d => $r ) {
			$pro .= ( '' === $pro ? 'M' : 'L' ) . $x( $i ) . ',' . $y( (float) $r['price'] );
			if ( null !== $r['current'] ) {
				$cur .= ( '' === $cur || ! isset( $prev_cur ) ? 'M' : 'L' ) . $x( $i ) . ',' . $y( (float) $r['current'] );
				$prev_cur = true;
			} else {
				unset( $prev_cur );
			}
			if ( (float) ( $r['factors']['E'] ?? 1 ) > 1 ) {
				$ev .= '<rect x="' . ( $x( $i ) - 1.3 ) . '" y="10" width="2.6" height="' . ( $h - 40 ) . '" class="cvm-chart-ev"><title>' . esc_html( $d . ': ' . implode( ', ', (array) ( $r['factors']['events'] ?? array() ) ) ) . '</title></rect>';
			}
			if ( '01' === substr( $d, 8, 2 ) ) {
				$ticks .= '<text x="' . $x( $i ) . '" y="' . ( $h - 12 ) . '" class="cvm-chart-t">' . esc_html( substr( self::MONTHS[ (int) substr( $d, 5, 2 ) - 1 ], 0, 3 ) ) . '</text>';
			}
			++$i;
		}
		$grid = '';
		foreach ( array( $min, ( $min + $max ) / 2, $max ) as $v ) {
			$grid .= '<line x1="40" x2="' . ( $w - 10 ) . '" y1="' . $y( $v ) . '" y2="' . $y( $v ) . '" class="cvm-chart-g"/><text x="34" y="' . ( $y( $v ) + 4 ) . '" class="cvm-chart-t" text-anchor="end">' . (int) round( $v ) . '</text>';
		}
		echo '<figure class="cvm-chart"><svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Prezzo attuale e proposto nei prossimi 12 mesi" preserveAspectRatio="none">' . $grid . $ev . '<path d="' . esc_attr( $cur ) . '" class="cvm-chart-cur"/><path d="' . esc_attr( $pro ) . '" class="cvm-chart-pro"/>' . $ticks . '</svg>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<figcaption><span class="cvm-leg cvm-leg-pro">Proposto</span><span class="cvm-leg cvm-leg-cur">Attuale</span><span class="cvm-leg cvm-leg-ev">Eventi e festività</span></figcaption></figure>';
	}

	/* ---------- Regole ---------- */

	private static function rules_tab(): void {
		$groups = array(
			'Come lavora'              => array( 'Calcola ogni notte e dopo ogni prenotazione. In "Propone" decidi tu cosa applicare; in "Automatico" i prezzi partono da soli verso i portali, sempre dentro i limiti qui sotto.', array( 'pricing.mode', 'pricing.auto_ask_pct', 'pricing.horizon_days', 'pricing.min_change', 'pricing.email_summary' ) ),
			'Prezzo base e limiti'     => array( 'Il prezzo base di partenza e i paletti che nessuna regola supera.', array( 'pricing.base_price', 'pricing.min_price', 'pricing.max_price', 'pricing.event_max_price', 'pricing.absolute_min', 'pricing.min_stay', 'pricing.max_change_pct', 'pricing.rounding' ) ),
			'Stagioni'                 => array( '', array( 'pricing.seasons' ) ),
			'Giorni della settimana'   => array( 'Variazione rispetto al prezzo di stagione per la notte di quel giorno (la notte di venerdì è quella tra venerdì e sabato).', array( 'pricing.dow_mon', 'pricing.dow_tue', 'pricing.dow_wed', 'pricing.dow_thu', 'pricing.dow_fri', 'pricing.dow_sat', 'pricing.dow_sun' ) ),
			'Anticipo'                 => array( 'Le notti ancora libere a ridosso dell\'arrivo scendono un po\' alla volta; quelle molto lontane partono un filo più alte.', array( 'pricing.lastminute_days', 'pricing.lastminute_pct', 'pricing.far_days', 'pricing.far_pct' ) ),
			'Ritmo di prenotazione'    => array( 'Guarda quanto sono già prenotate le notti intorno: se si riempiono, il prezzo sale; se restano vuote quando manca poco, scende.', array( 'pricing.pace_enabled', 'pricing.pace_window', 'pricing.pace_high', 'pricing.pace_high_pct', 'pricing.pace_low', 'pricing.pace_low_within', 'pricing.pace_low_pct' ) ),
			'Notti isolate'            => array( 'Una o due notti libere tra due prenotazioni, più corte del soggiorno minimo, altrimenti resterebbero vuote.', array( 'pricing.gap_enabled', 'pricing.gap_pct', 'pricing.gap_min_stay' ) ),
			'Festività, eventi e mercato' => array( 'Quanto pesano gli eventi lo decidi in Eventi e radar, per categoria e per singolo evento.', array( 'pricing.holidays_enabled', 'pricing.event_ramp_days', 'pricing.market_pct' ) ),
		);
		$paths  = array();
		foreach ( $groups as $g ) {
			$paths = array_merge( $paths, $g[1] );
		}
		$schema = Settings::schema();
		Form::open( 'pricing-rules', $paths, 'cvm-pricing&tab=regole' );
		echo '<div class="cvm-grid-2">';
		foreach ( $groups as $title => [ $lead, $ps ] ) {
			$wide = in_array( 'pricing.seasons', $ps, true );
			echo '<section class="cvm-card cvm-section' . ( $wide ? ' cvm-span-2' : '' ) . '"><h2>' . esc_html( $title ) . '</h2>';
			if ( '' !== $lead ) {
				echo '<p class="cvm-lead">' . esc_html( $lead ) . '</p>';
			}
			if ( $wide ) {
				Form::control( 'pricing.seasons', $schema['pricing.seasons'] );
			} else {
				Form::table( $ps );
			}
			echo '</section>';
		}
		echo '</div>';
		Form::close( 'Salva le regole e ricalcola' );
	}

	/* ---------- Portali ---------- */

	private static function channels_tab(): void {
		$base_slot = ChannelPricing::base_slot();
		echo '<section class="cvm-card cvm-section"><h2>Un prezzo per ogni portale</h2>';
		echo '<p class="cvm-lead">Il prezzo base (calendario e pricing) va a Beds24 nel <strong>prezzo giornaliero ' . (int) $base_slot . '</strong>. Ogni portale con il prezzo dedicato ne riceve uno suo, calcolato dal base: <em>base × (1 + ricarico) ÷ (1 − commissione, se la copri) + ritocco</em>, arrotondato e tenuto tra minimo e massimo.</p>';
		foreach ( ChannelPricing::conflicts() as $c ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $c ) . '</p></div>';
		}
		$paths = array();
		foreach ( Settings::ota_channels() as $ch ) {
			foreach ( array( 'own_price', 'price_slot', 'markup', 'compensate', 'fixed', 'min_price', 'max_price' ) as $f ) {
				$paths[] = "channels.{$ch}.{$f}";
			}
		}
		$schema = Settings::schema();
		Form::open( 'pricing-channels', $paths, 'cvm-pricing&tab=portali' );
		echo '<div class="cvm-table-scroll"><table class="widefat cvm-table cvm-channel-prices"><thead><tr><th>Portale</th><th>Prezzo dedicato</th><th>Prezzo giornaliero Beds24</th><th>Ricarico %</th><th>Copri la commissione</th><th>Ritocco €/notte</th><th>Minimo €</th><th>Massimo €</th><th class="num">Con base 100 €</th></tr></thead><tbody>';
		foreach ( Settings::ota_channels() as $ch ) {
			$commission = (float) Settings::get( "channels.{$ch}.commission", 0 );
			echo '<tr data-channel="' . esc_attr( $ch ) . '" data-commission="' . esc_attr( (string) $commission ) . '"><td>' . Pages::channel_badge( $ch ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( array( 'own_price', 'price_slot', 'markup', 'compensate', 'fixed', 'min_price', 'max_price' ) as $f ) {
				$path = "channels.{$ch}.{$f}";
				echo '<td>';
				Form::control( $path, $schema[ $path ] );
				if ( 'compensate' === $f ) {
					echo '<br><span class="description">' . esc_html( $commission > 0 ? 'commissione ' . rtrim( rtrim( number_format( $commission, 1, ',', '' ), '0' ), ',' ) . '%' : 'imposta la commissione in Collegamenti → Canali' ) . '</span>';
				}
				echo '</td>';
			}
			$rules = ChannelPricing::rules();
			echo '<td class="num" data-example>' . ( isset( $rules[ $ch ] ) ? esc_html( Util::money( ChannelPricing::price( 100, $rules[ $ch ] ) ) ) : '<span class="cvm-muted">= base</span>' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( Modules::enabled( 'direct' ) ) {
			echo '<tr><td>' . Pages::channel_badge( 'direct' ) . '</td><td colspan="7">Sconto per chi prenota sul sito: <strong>' . esc_html( rtrim( rtrim( number_format( (float) Settings::get( 'direct.discount_pct', 5 ), 1, ',', '' ), '0' ), ',' ) ) . '%</strong> sul prezzo base (<a href="' . esc_url( admin_url( 'admin.php?page=cvm-direct' ) ) . '">cambia</a>).</td><td class="num">' . esc_html( Util::money( (float) \CVM\Direct\Availability::direct_price( 100.0 ) ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table></div>';
		Form::close( 'Salva e invia i prezzi ai portali' );
		echo '</section>';

		if ( Modules::enabled( 'direct' ) ) {
			echo '<section class="cvm-card cvm-section"><h2>Terzo e quarto ospite</h2><p>Supplemento sui portali: <strong>' . esc_html( Util::money( \CVM\Pricing\GuestExtra::euro() ) ) . '</strong> a notte per ogni ospite in più. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-direct#supplemento' ) ) . '">Consiglio e impostazioni</a></p></section>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Prova con un prezzo</h2><div class="cvm-row"><label>Prezzo base <input type="number" min="1" step="1" value="120" id="cvm-preview-base" class="small-text"> €</label> <button type="button" class="button" data-cvm-preview>Calcola</button></div><div class="cvm-preview-out" aria-live="polite"></div></section>';

		echo '<section class="cvm-card cvm-section"><h2>Da fare una volta in Beds24</h2><ol class="cvm-steps">';
		echo '<li>In Beds24 apri <em>Prezzi → Prezzi giornalieri</em> (<em>Daily Prices</em>) e, nelle impostazioni dei prezzi giornalieri, attiva tanti prezzi quanti portali con prezzo dedicato.</li>';
		echo '<li>Per ogni prezzo giornaliero spunta <strong>solo il canale</strong> a cui è destinato: il ' . (int) $base_slot . ' per il sito Beds24 e i portali senza prezzo dedicato, gli altri uno per portale, come nella tabella sopra.</li>';
		echo '<li>Nelle impostazioni di ogni canale (<em>Impostazioni → Channel Manager</em>) controlla che il prezzo inviato sia quello giornaliero giusto e togli eventuali moltiplicatori di prezzo, altrimenti il ricarico si applica due volte.</li>';
		echo '<li>Torna qui, premi <strong>Reinvia i prezzi</strong> e poi <em>Collegamenti → Beds24 → Verifica il collegamento</em>: controlla che ogni prezzo giornaliero sia pieno.</li>';
		echo '</ol><p class="description">I nomi dei menu di Beds24 possono cambiare leggermente: se non trovi una voce, cerca "Daily Price" nella loro guida.</p>';
		echo '<div class="cvm-actions"><button type="button" class="button" data-cvm-post="pricing/resync">Reinvia i prezzi</button></div><div class="cvm-result" aria-live="polite"></div></section>';

		// Prossimi 14 giorni.
		$today = Util::today();
		$rates = Rates::range( 1, $today, Util::add_days( $today, 14 ) );
		$rules = ChannelPricing::rules();
		if ( $rates && $rules ) {
			echo '<section class="cvm-card cvm-section"><h2>Prossimi 14 giorni</h2><div class="cvm-table-scroll"><table class="widefat cvm-table"><thead><tr><th>Giorno</th><th class="num">Base</th>';
			foreach ( $rules as $r ) {
				echo '<th class="num">' . esc_html( $r['label'] ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rates as $d => $r ) {
				if ( null === $r['price'] ) {
					continue;
				}
				echo '<tr><td>' . esc_html( wp_date( 'D j M', strtotime( $d . ' 12:00' ) ) ) . '</td><td class="num">' . esc_html( Util::money( (float) $r['price'] ) ) . '</td>';
				foreach ( $rules as $rule ) {
					echo '<td class="num">' . esc_html( Util::money( ChannelPricing::price( (float) $r['price'], $rule ) ) ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div></section>';
		}
	}

	/* ---------- Eventi e radar ---------- */

	/**
	 * @param array<string,mixed> $e
	 */
	private static function event_json( array $e ): string {
		return (string) wp_json_encode( array_intersect_key( $e, array_flip( array( 'id', 'name', 'start_date', 'end_date', 'location', 'category', 'impact', 'min_stay', 'distance_km', 'recurring', 'source_url', 'notes' ) ) ) );
	}

	private static function events_tab(): void {
		$cats  = Settings::event_categories();
		$today = Util::today();

		// Da approvare.
		$proposed = Events::by_status( 'proposed' );
		echo '<section class="cvm-card cvm-section"><h2>Da approvare <span class="cvm-count">' . count( $proposed ) . '</span></h2>';
		if ( ! $proposed ) {
			echo '<p class="cvm-muted">Niente da approvare. Il radar mette qui gli eventi che trova; tu confermi quelli che contano.</p>';
		} else {
			echo '<div class="cvm-event-cards">';
			foreach ( $proposed as $e ) {
				self::event_card( $e, true );
			}
			echo '</div>';
		}
		echo '<div class="cvm-result" aria-live="polite"></div></section>';

		// Confermati futuri.
		$confirmed = array_filter( Events::by_status( 'confirmed' ), static fn( $e ) => $e['end_date'] >= $today );
		echo '<section class="cvm-card cvm-section"><h2>Confermati</h2>';
		self::events_table( $confirmed, false );
		echo '<div class="cvm-result" aria-live="polite"></div></section>';

		// Aggiungi o modifica.
		echo '<section class="cvm-card cvm-section" id="evento"><h2>Aggiungi un evento</h2><form class="cvm-event-form" data-cvm-event-form><input type="hidden" name="id" value="">';
		echo '<div class="cvm-form-grid">';
		echo '<label>Nome<input type="text" name="name" required maxlength="190" class="regular-text"></label>';
		echo '<label>Dal<input type="date" name="start_date" required></label><label>Al<input type="date" name="end_date"></label>';
		echo '<label>Categoria<select name="category">';
		foreach ( $cats as $k => $c ) {
			if ( 'festivo' === $k ) {
				continue;
			}
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $c['label'] ) . '</option>';
		}
		echo '</select></label>';
		echo '<label>Aumento %<input type="number" name="impact" min="-50" max="300" step="1" placeholder="dalla categoria"></label>';
		echo '<label>Soggiorno minimo<input type="number" name="min_stay" min="1" max="14" placeholder="dalla categoria"></label>';
		echo '<label>Luogo<input type="text" name="location" maxlength="190"></label>';
		echo '<label>Distanza km<input type="number" name="distance_km" min="0" step="1"></label>';
		echo '<label>Fonte (link)<input type="url" name="source_url" placeholder="https://"></label>';
		echo '<label class="cvm-check"><input type="checkbox" name="recurring" value="1"> Si ripete ogni anno</label>';
		echo '</div><label>Note<textarea name="notes" rows="2" class="large-text"></textarea></label>';
		echo '<p><button type="submit" class="button button-primary">Salva evento</button> <button type="reset" class="button-link">Svuota</button></p><div class="cvm-result" aria-live="polite"></div></form></section>';

		// Festività.
		$hol = Holidays::between( $today, Util::add_days( $today, 365 ) );
		echo '<section class="cvm-card cvm-section"><h2>Festività dei prossimi 12 mesi</h2>';
		if ( ! Settings::get( 'pricing.holidays_enabled', true ) ) {
			echo '<p class="cvm-muted">Spente in Regole.</p>';
		} else {
			echo '<p class="cvm-lead">Calcolate in automatico (Pasqua compresa), con la notte prima. Aumento ' . esc_html( (string) Settings::get( 'pricing.cat_festivo_impact', 15 ) ) . '% e soggiorno minimo dalla categoria "Festività e ponti" qui sotto.</p><ul class="cvm-inline-list">';
			foreach ( $hol as $h ) {
				echo '<li><strong>' . esc_html( $h['name'] ) . '</strong> ' . esc_html( Util::format_date_it( $h['start_date'] ) . ' → ' . Util::format_date_it( $h['end_date'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</section>';

		// Categorie e apprendimento.
		$obs   = Learning::category_observed();
		$paths = array( 'pricing.learn_weight', 'pricing.event_ramp_days' );
		foreach ( array_keys( $cats ) as $k ) {
			$paths[] = "pricing.cat_{$k}_impact";
			$paths[] = "pricing.cat_{$k}_min_stay";
		}
		$schema = Settings::schema();
		echo '<section class="cvm-card cvm-section" id="categorie"><h2>Categorie e apprendimento</h2><p class="cvm-lead">Ogni evento parte dall\'aumento della sua categoria, corretto da pubblico e distanza. Dopo ogni evento il plugin misura l\'effetto vero (ricavo per notte contro le settimane intorno) e corregge la stima.</p>';
		Form::open( 'pricing-cats', $paths, 'cvm-pricing&tab=eventi' );
		echo '<table class="widefat cvm-table"><thead><tr><th>Categoria</th><th>Aumento %</th><th>Soggiorno minimo</th><th>Osservato</th><th>Usato ora</th></tr></thead><tbody>';
		foreach ( $cats as $k => $c ) {
			echo '<tr><td>' . esc_html( $c['label'] ) . '</td><td>';
			Form::control( "pricing.cat_{$k}_impact", $schema[ "pricing.cat_{$k}_impact" ] );
			echo '</td><td>';
			Form::control( "pricing.cat_{$k}_min_stay", $schema[ "pricing.cat_{$k}_min_stay" ] );
			echo '</td><td>' . ( isset( $obs[ $k ] ) ? esc_html( sprintf( '%+.0f%% su %d eventi', $obs[ $k ]['avg'], $obs[ $k ]['n'] ) ) : '<span class="cvm-muted">—</span>' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td>' . esc_html( sprintf( '%+.0f%%', Learning::category_impact( $k ) ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		Form::table( array( 'pricing.learn_weight', 'pricing.event_ramp_days' ) );
		Form::close( 'Salva categorie' );
		echo '<div class="cvm-actions"><button type="button" class="button" data-cvm-post="pricing/learn" data-reload="1">Misura ora gli eventi passati</button></div><div class="cvm-result" aria-live="polite"></div></section>';

		// Radar.
		self::radar_section();

		// Passati e scartati.
		$past = array_filter( Events::by_status( 'confirmed', 'DESC', 60 ), static fn( $e ) => $e['end_date'] < $today );
		echo '<section class="cvm-card cvm-section"><h2>Passati</h2>';
		self::events_table( $past, true );
		echo '<div class="cvm-result" aria-live="polite"></div></section>';
		$rejected = Events::by_status( 'rejected', 'DESC', 50 );
		if ( $rejected ) {
			echo '<details class="cvm-card cvm-section"><summary><strong>Scartati</strong> (' . count( $rejected ) . ')</summary>';
			self::events_table( $rejected, false, true );
			echo '<div class="cvm-result" aria-live="polite"></div></details>';
		}
	}

	/**
	 * @param array<string,mixed> $e
	 */
	private static function event_card( array $e, bool $actions ): void {
		$cats = Settings::event_categories();
		$aud  = Events::AUDIENCES[ $e['audience'] ] ?? '';
		echo '<article class="cvm-event-card"><header><strong>' . esc_html( (string) $e['name'] ) . '</strong><span class="cvm-pill">' . esc_html( $cats[ $e['category'] ]['label'] ?? $e['category'] ) . '</span></header>';
		echo '<p>' . esc_html( Util::format_date_it( (string) $e['start_date'] ) . ( $e['end_date'] !== $e['start_date'] ? ' → ' . Util::format_date_it( (string) $e['end_date'] ) : '' ) ) . ( '' !== (string) $e['location'] ? ' · ' . esc_html( (string) $e['location'] ) : '' ) . ( null !== $e['distance_km'] ? ' · ' . esc_html( (string) round( (float) $e['distance_km'] ) ) . ' km' : '' ) . '</p>';
		echo '<p class="cvm-event-meta">Aumento proposto <strong>' . esc_html( sprintf( '%+.0f%%', Engine::event_impact( $e ) ) ) . '</strong> · soggiorno minimo ' . (int) Engine::event_min_stay( $e ) . ( '' !== $aud ? ' · ' . esc_html( $aud ) : '' ) . ( null !== $e['confidence'] ? ' · affidabilità ' . (int) round( (float) $e['confidence'] * 100 ) . '%' : '' ) . ' · ' . esc_html( Events::SOURCE_LABELS[ $e['source'] ] ?? $e['source'] ) . '</p>';
		if ( '' !== (string) $e['notes'] ) {
			echo '<p class="cvm-muted">' . esc_html( (string) $e['notes'] ) . '</p>';
		}
		if ( '' !== (string) $e['source_url'] ) {
			echo '<p><a href="' . esc_url( (string) $e['source_url'] ) . '" target="_blank" rel="noopener noreferrer">Fonte ↗</a></p>';
		}
		if ( $actions ) {
			echo '<footer class="cvm-actions"><button type="button" class="button button-primary" data-cvm-event-status="confirmed" data-id="' . (int) $e['id'] . '">Approva</button><button type="button" class="button" data-cvm-event-edit="' . esc_attr( self::event_json( $e ) ) . '">Modifica</button><button type="button" class="button-link" data-cvm-event-status="rejected" data-id="' . (int) $e['id'] . '">Scarta</button></footer>';
		}
		echo '</article>';
	}

	/**
	 * @param array<int,array<string,mixed>> $events
	 */
	private static function events_table( array $events, bool $past, bool $rejected = false ): void {
		if ( ! $events ) {
			echo '<p class="cvm-muted">' . ( $past ? 'Nessun evento passato ancora.' : 'Nessun evento.' ) . '</p>';
			return;
		}
		$cats = Settings::event_categories();
		echo '<div class="cvm-table-scroll"><table class="widefat cvm-table"><thead><tr><th>Evento</th><th>Date</th><th>Categoria</th><th class="num">' . ( $past ? 'Previsto' : 'Aumento' ) . '</th>' . ( $past ? '<th class="num">Osservato</th>' : '<th class="num">Notti min.</th>' ) . '<th>Fonte</th><th></th></tr></thead><tbody>';
		foreach ( $events as $e ) {
			$hist = '';
			foreach ( array_slice( array_reverse( (array) $e['history'] ), 0, 4 ) as $h ) {
				$hist .= wp_date( 'j M Y', strtotime( (string) ( $h['at'] ?? '' ) ) ) . ': ' . ( $h['note'] ?? ( isset( $h['observed'] ) ? sprintf( 'osservato %+.0f%%, nuova stima %+.0f%%', $h['observed'], $h['new'] ) : '' ) ) . "\n";
			}
			echo '<tr><td><strong>' . esc_html( (string) $e['name'] ) . '</strong>' . ( $e['recurring'] ? ' <span class="cvm-pill">ogni anno</span>' : '' ) . ( '' !== $hist ? '<br><span class="cvm-muted" title="' . esc_attr( $hist ) . '">storia ⓘ</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( Util::format_date_it( (string) $e['start_date'] ) . ( $e['end_date'] !== $e['start_date'] ? ' → ' . Util::format_date_it( (string) $e['end_date'] ) : '' ) ) . '</td>';
			echo '<td>' . esc_html( $cats[ $e['category'] ]['label'] ?? $e['category'] ) . '</td>';
			echo '<td class="num">' . esc_html( sprintf( '%+.0f%%', Engine::event_impact( $e ) ) ) . '</td>';
			if ( $past ) {
				echo '<td class="num">' . ( null !== $e['observed_impact'] ? esc_html( sprintf( '%+.0f%%', (float) $e['observed_impact'] ) ) : '<span class="cvm-muted">' . ( $e['observed_at'] ? 'dati scarsi' : 'da misurare' ) . '</span>' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			} else {
				echo '<td class="num">' . (int) Engine::event_min_stay( $e ) . '</td>';
			}
			echo '<td>' . esc_html( Events::SOURCE_LABELS[ $e['source'] ] ?? $e['source'] ) . ( '' !== (string) $e['source_url'] ? ' <a href="' . esc_url( (string) $e['source_url'] ) . '" target="_blank" rel="noopener noreferrer">↗</a>' : '' ) . '</td><td class="cvm-row-actions">';
			if ( $rejected ) {
				echo '<button type="button" class="button-link" data-cvm-event-status="proposed" data-id="' . (int) $e['id'] . '">Riprendi</button>';
			} else {
				echo '<button type="button" class="button-link" data-cvm-event-edit="' . esc_attr( self::event_json( $e ) ) . '">Modifica</button> ';
			}
			echo '<button type="button" class="button-link cvm-danger" data-cvm-event-delete="' . (int) $e['id'] . '">Elimina</button></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function radar_section(): void {
		$state = Radar::state();
		$usage = Radar::usage();
		echo '<section class="cvm-card cvm-section" id="radar"><h2>Radar eventi</h2>';
		echo '<p class="cvm-lead">Ogni settimana Claude cerca sul web gli eventi intorno a Volterra nei prossimi mesi e li mette tra quelli da approvare, con date, fonte e affidabilità. L\'aumento lo calcola la formula, non l\'IA.</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-form"><input type="hidden" name="action" value="cvm_save_anthropic">';
		wp_nonce_field( 'cvm_save_anthropic' );
		$masked = Secrets::masked( 'anthropic_api_key' );
		echo '<table class="form-table"><tbody><tr><th scope="row"><label for="cvm-anthropic">Chiave API di Anthropic</label></th><td><input type="password" id="cvm-anthropic" name="cvm_anthropic_key" class="regular-text code" autocomplete="off" placeholder="' . esc_attr( '' !== $masked ? $masked . ' (salvata)' : 'sk-ant-…' ) . '">';
		if ( '' !== $masked ) {
			echo ' <label class="cvm-check"><input type="checkbox" name="cvm_anthropic_clear" value="1"> Rimuovi</label>';
		}
		echo '<p class="description">La crei su console.anthropic.com → API Keys. Imposta lì anche un tetto di spesa mensile.</p></td></tr></tbody></table><p class="submit"><button class="button">Salva chiave</button></p></form>';

		$paths = array( 'pricing.radar_enabled', 'pricing.radar_model', 'pricing.radar_radius_km', 'pricing.radar_months', 'pricing.radar_frequency', 'pricing.radar_searches', 'pricing.radar_max_scans', 'pricing.radar_auto', 'pricing.radar_seed' );
		Form::open( 'pricing-radar', $paths, 'cvm-pricing&tab=eventi' );
		Form::table( $paths );
		Form::close( 'Salva il radar' );

		$last = $state['last'] ?? null;
		echo '<div class="cvm-radar-state" data-cvm-radar>';
		if ( ! empty( $state['finished_at'] ) ) {
			echo '<p>Ultima scansione: <strong>' . esc_html( wp_date( 'j M Y, H:i', (int) $state['finished_at'] ) ) . '</strong>';
			if ( is_array( $last ) ) {
				echo esc_html( sprintf( ' · %d eventi letti, %d nuovi, %d date aggiornate, %d già noti o scartati', $last['found'] ?? 0, $last['added'] ?? 0, $last['updated'] ?? 0, $last['skipped'] ?? 0 ) );
			}
			echo '</p>';
		}
		if ( ! empty( $state['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $state['error'] ) . '</p></div>';
		}
		echo '<p class="description">' . esc_html( sprintf( 'Questo mese: %d scansioni, %d ricerche web (circa %s $), %s token.', $usage['scans'], $usage['searches'], number_format( $usage['searches'] * 0.01, 2, ',', '' ), number_format_i18n( $usage['input'] + $usage['output'] ) ) ) . '</p>';
		echo '</div>';
		echo '<div class="cvm-actions"><button type="button" class="button" data-cvm-post="pricing/radar-test"' . ( Claude::configured() ? '' : ' disabled' ) . '>Prova la chiave</button><button type="button" class="button button-primary" data-cvm-radar-run' . ( Claude::configured() ? '' : ' disabled' ) . '>Cerca ora</button></div><div class="cvm-result" aria-live="polite"></div>';
		echo '</section>';
	}

	public static function save_key(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non hai i permessi per questa operazione.', 403 );
		}
		check_admin_referer( 'cvm_save_anthropic' );
		$msg  = 'Nessuna modifica.';
		$type = 'info';
		if ( ! empty( $_POST['cvm_anthropic_clear'] ) ) {
			Secrets::set( 'anthropic_api_key', '' );
			$msg  = 'Chiave rimossa: il radar si ferma.';
			$type = 'success';
		} else {
			$key = isset( $_POST['cvm_anthropic_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['cvm_anthropic_key'] ) ) ) : '';
			if ( '' !== $key ) {
				if ( preg_match( '/^sk-ant-[A-Za-z0-9_-]{20,}$/', $key ) ) {
					Secrets::set( 'anthropic_api_key', $key );
					$msg  = 'Chiave salvata. Premi "Prova la chiave", poi attiva il radar.';
					$type = 'success';
					Log::info( 'admin', 'Chiave Anthropic aggiornata' );
				} else {
					$msg  = 'La chiave non ha il formato atteso (sk-ant-…).';
					$type = 'error';
				}
			}
		}
		Admin::flash( $msg, $type );
		wp_safe_redirect( self::url( 'eventi' ) . '#radar' );
		exit;
	}
}
