<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Installer;
use CVM\Secrets;
use CVM\Settings;
use CVM\Stats\Report;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Statistiche. */
final class StatsPage {

	private const HOW = array( 'stima' => '≈', 'manca' => '?' );

	public static function init(): void {
		add_action( 'admin_post_cvm_stats_csv', array( self::class, 'csv' ) );
		add_action( 'admin_post_cvm_stats_portal', array( self::class, 'save_portal' ) );
		add_action( 'admin_post_cvm_stats_hand', array( self::class, 'save_hand' ) );
	}

	private static function eur( float $v, int $dec = 0 ): string {
		return ( $v < 0 ? '−' : '' ) . '€ ' . number_format_i18n( abs( $v ), $dec );
	}

	private static function num( float $v, int $dec = 0 ): string {
		return number_format_i18n( $v, $dec );
	}

	/** @return array{0:string,1:string} anno (vuoto = tutto) e portale */
	private static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$years = Report::years();
		$now   = (int) substr( Util::today(), 0, 4 );
		$y     = isset( $_GET['anno'] ) ? sanitize_key( wp_unslash( $_GET['anno'] ) ) : ( in_array( $now, $years, true ) ? (string) $now : '' );
		$c     = isset( $_GET['portale'] ) ? sanitize_key( wp_unslash( $_GET['portale'] ) ) : '';
		// phpcs:enable
		return array( in_array( (int) $y, $years, true ) ? (string) (int) $y : '', isset( Report::CHANNELS[ $c ] ) ? $c : '' );
	}

	/** @return array{rows:array<int,array<string,mixed>>,orphans:array<int,array<string,mixed>>,gone:int,sum:array<string,float|int>} */
	private static function slice( string $prefix, string $ch ): array {
		$d = Report::data();
		$r = Report::pick( $d['stays'], $prefix, $ch );
		$o = Report::pick( $d['orphans'], $prefix, $ch );
		$g = count( Report::pick( $d['cancelled'], $prefix, $ch ) );
		return array( 'rows' => $r, 'orphans' => $o, 'gone' => $g, 'sum' => Report::sum( $r, $o, $g ) );
	}

	private static function dot( string $ch ): string {
		return '<i class="cvm-st-dot" style="background:' . esc_attr( Report::CHANNELS[ $ch ] ) . '"></i>' . esc_html( Channels::label( $ch ) );
	}

	/** Prima voce: valore di adesso, seconda: anno prima. */
	private static function delta( float $a, float $b, string $year, bool $good = true ): string {
		if ( $b <= 0 || '' === $year ) {
			return '';
		}
		$p = (int) round( ( $a - $b ) / $b * 100 );
		return '<span class="cvm-st-delta ' . ( 0 === $p ? '' : ( ( $p > 0 ) === $good ? 'is-up' : 'is-down' ) ) . '">' . ( $p > 0 ? '▲ +' : ( $p < 0 ? '▼ −' : '= ' ) ) . abs( $p ) . '% sul ' . esc_html( $year ) . '</span>';
	}

	private static function tile( string $label, string $value, string $note = '', string $delta = '', string $cls = '' ): void {
		echo '<div class="cvm-st-tile ' . esc_attr( $cls ) . '"><span class="cvm-st-l">' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong>' . $delta . ( $note ? '<small>' . esc_html( $note ) . '</small>' : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Colonne in pila.
	 *
	 * @param array<string,array<string,float>> $cols etichetta => serie => valore
	 * @param array<string,string> $names serie => nome
	 */
	private static function columns( array $cols, array $names, callable $fmt, string $title, float $top = 0 ): void {
		if ( ! array_filter( array_map( 'array_sum', $cols ) ) ) {
			return;
		}
		$max = max( $top, 1, ...array_map( 'array_sum', array_values( $cols ) ?: array( array( 1 ) ) ) );
		$mag = 10 ** floor( log10( $max ) );
		$st  = $mag;
		foreach ( array( 0.25, 0.5, 1, 2 ) as $f ) {
			if ( $max / ( $mag * $f ) <= 4 ) {
				$st = $mag * $f;
				break;
			}
		}
		$n = (int) ceil( $max / $st );
		echo '<figure class="cvm-st-chart"><figcaption>' . esc_html( $title ) . '</figcaption>';
		if ( count( $names ) > 1 ) {
			echo '<p class="cvm-st-legend">';
			foreach ( $names as $k => $l ) {
				echo '<span><i class="cvm-st-dot" style="background:' . esc_attr( Report::CHANNELS[ $k ] ?? '#257de0' ) . '"></i>' . esc_html( $l ) . '</span>';
			}
			echo '</p>';
		}
		echo '<div class="cvm-st-plot"><div class="cvm-st-grid" aria-hidden="true">';
		for ( $i = $n; $i >= 0; $i-- ) {
			echo '<div style="bottom:' . esc_attr( (string) round( $i / $n * 100, 3 ) ) . '%"><span>' . esc_html( $fmt( $st * $i ) ) . '</span></div>';
		}
		echo '</div><div class="cvm-st-cols">';
		foreach ( $cols as $label => $vals ) {
			$sum = array_sum( $vals );
			$tip = array( $label );
			foreach ( $names as $k => $l ) {
				if ( ! empty( $vals[ $k ] ) ) {
					$tip[] = $l . ': ' . $fmt( $vals[ $k ] );
				}
			}
			if ( count( array_filter( $vals ) ) > 1 ) {
				$tip[] = 'Totale: ' . $fmt( $sum );
			}
			echo '<div class="cvm-st-col" tabindex="0" data-tip="' . esc_attr( implode( "\n", count( $tip ) > 1 ? $tip : array( $label, 'Niente' ) ) ) . '"><div class="cvm-st-bar">';
			foreach ( array_reverse( array_keys( $names ) ) as $k ) {
				if ( ! empty( $vals[ $k ] ) && $vals[ $k ] > 0 ) {
					echo '<b style="height:' . esc_attr( (string) round( $vals[ $k ] / ( $st * $n ) * 100, 3 ) ) . '%;background:' . esc_attr( Report::CHANNELS[ $k ] ?? '#257de0' ) . '"></b>';
				}
			}
			echo '</div><span>' . esc_html( (string) $label ) . '</span></div>';
		}
		echo '</div></div></figure>';
	}

	/** @param array<int,string> $head @param array<int,array<int,string>> $rows celle già sicure @param array<int,string> $foot */
	private static function table( array $head, array $rows, array $foot = array() ): void {
		echo '<div class="cvm-table-scroll"><table class="widefat striped cvm-table cvm-st-table"><thead><tr>';
		foreach ( $head as $i => $h ) {
			echo '<th' . ( $i ? ' class="num"' : '' ) . '>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( $r as $i => $c ) {
				echo $i ? '<td class="num">' . $c . '</td>' : '<th scope="row">' . $c . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr>';
		}
		echo '</tbody>';
		if ( $foot ) {
			echo '<tfoot><tr>';
			foreach ( $foot as $i => $c ) {
				echo '<th' . ( $i ? ' class="num"' : '' ) . '>' . $c . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr></tfoot>';
		}
		echo '</table></div>';
	}

	/** @param array<string,float|int> $s @return array<int,string> */
	private static function line( string $label, array $s ): array {
		return array( $label, self::num( $s['n'] ), self::num( $s['nights'] ), self::eur( $s['gross'], 2 ), self::eur( $s['commission'], 2 ), self::eur( $s['net'], 2 ), self::eur( $s['cleaning'], 2 ), self::eur( $s['adr'], 2 ), self::eur( $s['tax'], 2 ) );
	}

	private const HEAD = array( 'Prenotazioni', 'Notti', 'Incassato', 'Commissioni', 'Ti resta', 'di cui pulizie', 'A notte', 'Tassa di soggiorno' );

	public static function render(): void {
		[ $y, $ch ] = self::filters();
		$now   = self::slice( $y, $ch );
		$prevy = '' !== $y ? (string) ( (int) $y - 1 ) : '';
		$prev  = '' !== $y ? self::slice( $prevy, $ch )['sum'] : null;
		$prevy = $prev && $prev['n'] ? $prevy : '';
		$s     = $now['sum'];
		$today = Util::today();
		$next  = Report::sum( array_filter( $now['rows'], static fn( $r ) => $r['arrival'] > $today ) );
		echo '<div class="wrap cvm-wrap cvm-stats"><div class="cvm-head"><h1 class="cvm-title">Statistiche</h1><span class="cvm-subtitle">Quanto ha reso la casa, portale per portale</span></div><hr class="wp-header-end">';
		self::import_card();
		if ( ! Report::data()['stays'] ) {
			echo '<p class="cvm-empty">Ancora nessuna prenotazione da contare.</p></div>';
			return;
		}
		if ( isset( $_GET['letti'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success inline"><p>Prenotazioni aggiornate: ' . (int) $_GET['letti'] . '. Numeri non trovati: ' . (int) ( $_GET['ignoti'] ?? 0 ) . '.</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		self::missing();
		echo '<form class="cvm-st-filters" method="get"><input type="hidden" name="page" value="cvm-stats"><label>Periodo <select name="anno"><option value="tutto">Tutti gli anni</option>';
		foreach ( Report::years() as $o ) {
			echo '<option value="' . (int) $o . '"' . selected( $y, (string) $o, false ) . '>' . (int) $o . '</option>';
		}
		echo '</select></label><label>Portale <select name="portale"><option value="">Tutti</option>';
		foreach ( array_keys( Report::CHANNELS ) as $c ) {
			if ( Report::pick( Report::data()['stays'], '', $c ) ) {
				echo '<option value="' . esc_attr( $c ) . '"' . selected( $ch, $c, false ) . '>' . esc_html( Channels::label( $c ) ) . '</option>';
			}
		}
		$csv = wp_nonce_url( add_query_arg( array( 'action' => 'cvm_stats_csv', 'anno' => $y ?: 'tutto', 'portale' => $ch ), admin_url( 'admin-post.php' ) ), 'cvm_stats_csv' );
		echo '</select></label><button class="button">Mostra</button> <a class="button" href="' . esc_url( $csv ) . '">Scarica per Excel (CSV)</a></form>';

		$slept = Report::slept();
		$days  = 0;
		$occ   = 0;
		$first = $now['rows'] ? substr( $now['rows'][0]['arrival'], 0, 7 ) : substr( $today, 0, 7 );
		$to    = '' !== $y ? $y . '-12' : substr( $today, 0, 7 );
		foreach ( $slept as $m => $n ) {
			$occ += ( '' === $y || str_starts_with( $m, $y ) ) && $m >= $first && $m <= $to ? $n : 0;
		}
		for ( $m = $first; $m <= $to; $m = gmdate( 'Y-m', (int) strtotime( $m . '-01 +1 month UTC' ) ) ) {
			$days += (int) gmdate( 't', (int) strtotime( $m . '-01 UTC' ) );
		}

		echo '<section class="cvm-st-tiles">';
		self::tile( 'Incassato dagli ospiti', self::eur( $s['gross'] ), $next['n'] ? 'di cui ' . self::eur( $next['gross'] ) . ' da ' . $next['n'] . ( 1 === $next['n'] ? ' arrivo futuro' : ' arrivi futuri' ) : 'pulizie comprese, tassa esclusa', self::delta( $s['gross'], (float) ( $prev['gross'] ?? 0 ), $prevy ), 'is-main' );
		self::tile( 'Commissioni dei portali', self::eur( $s['commission'] ), $s['gross'] > 0 ? self::num( $s['commission'] / $s['gross'] * 100, 1 ) . '% dell\'incassato' : '' );
		self::tile( 'Ti resta', self::eur( $s['net'] - $s['cost'] ), $s['cost'] > 0 ? 'tolte anche ' . self::eur( $s['cost'] ) . ' di pulizie pagate' : 'incassato meno commissioni', self::delta( $s['net'] - $s['cost'], (float) ( $prev ? $prev['net'] - $prev['cost'] : 0 ), $prevy ), 'is-main' );
		self::tile( 'Tassa di soggiorno', self::eur( $s['tax'], 2 ), 'va al Comune, non è un guadagno' );
		self::tile( 'Pulizie pagate dagli ospiti', self::eur( $s['cleaning'] ), 'in ' . $s['with_cleaning'] . ' prenotazioni su ' . $s['n'] );
		self::tile( 'Prenotazioni', self::num( $s['n'] ), $s['cancelled'] . ( 1 === $s['cancelled'] ? ' cancellata' : ' cancellate' ), self::delta( $s['n'], (float) ( $prev['n'] ?? 0 ), $prevy ) );
		self::tile( 'Notti', self::num( $s['nights'] ), 'in media ' . self::num( $s['stay'], 1 ) . ' a soggiorno', self::delta( $s['nights'], (float) ( $prev['nights'] ?? 0 ), $prevy ) );
		self::tile( 'Prezzo medio a notte', self::eur( $s['adr'], 2 ), 'pulizie escluse', self::delta( $s['adr'], (float) ( $prev['adr'] ?? 0 ), $prevy ) );
		if ( '' === $ch && $days ) {
			self::tile( 'Occupazione', self::num( min( 100, $occ / $days * 100 ) ) . '%', $occ . ' notti su ' . self::num( $days ) );
		}
		self::tile( 'Ospiti', self::num( $s['guests'] ), $s['n'] ? 'in media ' . self::num( $s['guests'] / $s['n'], 1 ) . ' a prenotazione' : '' );
		echo '</section>';
		self::notes( $s );

		// Grafico: mese per mese, o anno per anno.
		$names = array();
		foreach ( array_keys( Report::CHANNELS ) as $c ) {
			if ( Report::pick( $now['rows'], '', $c ) ) {
				$names[ $c ] = Channels::label( $c );
			}
		}
		$cols = array();
		$keys = array();
		if ( '' !== $y ) {
			for ( $i = 1; $i <= 12; $i++ ) {
				$keys[ sprintf( '%s-%02d', $y, $i ) ] = ucfirst( wp_date( 'M', (int) strtotime( sprintf( '%s-%02d-15 12:00 UTC', $y, $i ) ) ) );
			}
		} else {
			foreach ( array_reverse( Report::years() ) as $o ) {
				$keys[ (string) $o ] = (string) $o;
			}
		}
		$rows = array();
		foreach ( $keys as $k => $l ) {
			$x = self::slice( (string) $k, $ch );
			foreach ( array_keys( $names ) as $c ) {
				$cols[ $l . ' ' ][ $c ] = (float) array_sum( array_column( Report::pick( $x['rows'], '', $c ), 'gross' ) );
			}
			$rows[] = self::line( '' !== $y ? esc_html( ucfirst( wp_date( 'F', (int) strtotime( $k . '-15 12:00 UTC' ) ) ) ) : '<a href="' . esc_url( admin_url( 'admin.php?page=cvm-stats&anno=' . $k . ( $ch ? '&portale=' . $ch : '' ) ) ) . '">' . esc_html( $l ) . '</a>', $x['sum'] );
		}
		echo '<section class="cvm-card cvm-section">';
		self::columns( $cols, $names ?: array( 'other' => '' ), static fn( $v ) => self::eur( (float) $v ), '' !== $y ? 'Incassato mese per mese, ' . $y : 'Incassato anno per anno' );
		self::table( array_merge( array( '' !== $y ? 'Mese di arrivo' : 'Anno' ), self::HEAD ), $rows, self::line( 'Totale', $s ) );
		echo '</section>';

		if ( '' === $ch ) {
			echo '<section class="cvm-card cvm-section"><h2>Per portale</h2>';
			$rows = array();
			foreach ( array_keys( $names ) as $c ) {
				$x      = self::slice( $y, $c )['sum'];
				$rows[] = array_merge( self::line( self::dot( $c ), $x ), array( $s['gross'] > 0 ? self::num( $x['gross'] / $s['gross'] * 100 ) . '%' : '—', self::num( $x['stay'], 1 ), self::num( $x['cancelled'] ) ) );
			}
			self::table( array_merge( array( 'Portale' ), self::HEAD, array( 'Peso', 'Notti medie', 'Cancellate' ) ), $rows, array_merge( self::line( 'Totale', $s ), array( '100%', self::num( $s['stay'], 1 ), self::num( $s['cancelled'] ) ) ) );
			echo '</section>';
		}
		self::tax( $y, $ch, $keys, $s, $now['orphans'] );
		self::cleaning( $s );
		self::people( $now['rows'], $slept, $y, $ch );
		self::stays( $now['rows'] );
		echo '</div>';
	}

	/** @param array<string,float|int> $s */
	private static function notes( array $s ): void {
		$n = array();
		if ( $s['estimated'] ) {
			$n[] = '≈ In ' . $s['estimated'] . ' prenotazioni il portale non ha comunicato la commissione: è calcolata con la percentuale scritta in Collegamenti → Canali.';
		}
		if ( $s['unknown'] ) {
			$n[] = '? In ' . $s['unknown'] . ' prenotazioni la commissione non si conosce e conta zero: "Ti resta" è più alto del vero. Scrivi la percentuale in Collegamenti → Canali per averla stimata.';
		}
		if ( $s['no_price'] ) {
			$n[] = 'Prenotazioni senza importo: ' . $s['no_price'] . '. Contano zero nell\'incassato e non entrano nel prezzo medio.';
		}
		$n[] = 'Ogni prenotazione è contata per intero nel mese in cui l\'ospite arriva. Le cancellate non entrano negli importi.';
		echo '<p class="description cvm-st-notes">' . implode( '<br>', array_map( 'esc_html', $n ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** @param array<string,string> $keys @param array<string,float|int> $s @param array<int,array<string,mixed>> $orphans */
	private static function tax( string $y, string $ch, array $keys, array $s, array $orphans ): void {
		echo '<section class="cvm-card cvm-section"><h2>Tassa di soggiorno</h2><p class="description">Quella pagata qui e, prima, su MyVikey. È contata a parte: non entra nell\'incassato.</p>';
		$rows = array();
		foreach ( $keys as $k => $l ) {
			$x = self::slice( (string) $k, $ch )['sum'];
			if ( $x['tax'] > 0 || $x['paying'] > 0 ) {
				$rows[] = array( esc_html( '' !== $y ? ucfirst( wp_date( 'F', (int) strtotime( $k . '-15 12:00 UTC' ) ) ) : $l ), self::num( $x['paying'] ), self::num( $x['exempt'] ), self::num( $x['taxed'] ), self::eur( $x['tax'], 2 ) );
			}
		}
		if ( ! $rows ) {
			echo '<p>In questo periodo non risulta nessun pagamento.</p></section>';
			return;
		}
		self::table( array( '' !== $y ? 'Mese di arrivo' : 'Anno', 'Persone paganti', 'Esenti', 'Notti tassate', 'Incassata' ), $rows, array( 'Totale', self::num( $s['paying'] ), self::num( $s['exempt'] ), self::num( $s['taxed'] ), self::eur( $s['tax'], 2 ) ) );
		if ( $orphans ) {
			echo '<details><summary>' . esc_html( self::eur( array_sum( array_column( $orphans, 'tax' ) ), 2 ) . ' vengono da ' . count( $orphans ) . ' soggiorni di MyVikey che non hanno una prenotazione qui' ) . '</summary><ul>';
			foreach ( $orphans as $o ) {
				echo '<li>' . esc_html( Util::format_date_it( $o['arrival'], false ) . ' · ' . $o['name'] . ' · ' . self::eur( $o['tax'], 2 ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		echo '</section>';
	}

	/** @param array<string,float|int> $s */
	private static function cleaning( array $s ): void {
		$cost = (float) Settings::get( 'stats.cleaning_cost', 0 );
		echo '<section class="cvm-card cvm-section"><h2>Pulizie</h2><p>Gli ospiti hanno pagato <strong>' . esc_html( self::eur( $s['cleaning'], 2 ) ) . '</strong> di pulizie, in ' . (int) $s['with_cleaning'] . ' prenotazioni su ' . (int) $s['n'] . '.';
		if ( $cost > 0 ) {
			$d = $s['cleaning'] - $s['cost'];
			echo ' A te sono costate <strong>' . esc_html( self::eur( $s['cost'], 2 ) ) . '</strong> (' . (int) $s['n'] . ' × ' . esc_html( self::eur( $cost, 2 ) ) . '): ' . esc_html( $d >= 0 ? 'avanzano ' : 'ne hai aggiunti di tasca tua ' ) . '<strong>' . esc_html( self::eur( abs( $d ), 2 ) ) . '</strong>.';
		}
		echo '</p><p class="description">Dove il portale non le dichiara a parte, sono comprese nell\'incassato ma qui non compaiono.</p><details' . ( $cost > 0 ? '' : ' open' ) . '><summary>Costo di una pulizia</summary>';
		Form::open( 'stats', array( 'stats.cleaning_cost' ), 'cvm-stats' );
		Form::table( array( 'stats.cleaning_cost' ) );
		Form::close( 'Salva' );
		echo '</details></section>';
	}

	/** @param array<int,array<string,mixed>> $rows @param array<string,int> $slept */
	private static function people( array $rows, array $slept, string $y, string $ch ): void {
		if ( ! $rows ) {
			return;
		}
		$n    = count( $rows );
		$list = static function ( array $c, string $h ) use ( $n ): void {
			$r = array();
			foreach ( $c as $k => $v ) {
				$r[] = array( esc_html( (string) $k ), self::num( $v ), self::num( $v / $n * 100 ) . '%' );
			}
			self::table( array( $h, 'Prenotazioni', 'Peso' ), $r );
		};
		$size = array( '1 persona' => 0, '2 persone' => 0, '3 persone' => 0, '4 o più' => 0 );
		$len  = array( '1 notte' => 0, '2 notti' => 0, '3 notti' => 0, 'da 4 a 6 notti' => 0, '7 notti o più' => 0 );
		$lead = array( 'Ultima settimana' => 0, 'Da 1 a 4 settimane prima' => 0, 'Da 1 a 3 mesi prima' => 0, 'Più di 3 mesi prima' => 0 );
		$lang = array();
		foreach ( $rows as $r ) {
			if ( $r['guests'] ) {
				++$size[ array_keys( $size )[ min( 4, $r['guests'] ) - 1 ] ];
			}
			++$len[ array_keys( $len )[ $r['nights'] >= 7 ? 4 : ( $r['nights'] >= 4 ? 3 : max( 0, $r['nights'] - 1 ) ) ] ];
			if ( null !== $r['lead'] ) {
				++$lead[ array_keys( $lead )[ $r['lead'] <= 7 ? 0 : ( $r['lead'] <= 28 ? 1 : ( $r['lead'] <= 90 ? 2 : 3 ) ) ] ];
			}
			$l          = '' === $r['lang'] ? 'Non indicata' : ( class_exists( 'Locale' ) ? ucfirst( (string) \Locale::getDisplayLanguage( $r['lang'], 'it' ) ) : strtoupper( $r['lang'] ) );
			$lang[ $l ] = ( $lang[ $l ] ?? 0 ) + 1;
		}
		arsort( $lang );
		if ( count( $lang ) > 8 ) {
			$lang = array_slice( $lang, 0, 7, true ) + array( 'Altre' => array_sum( array_slice( $lang, 7 ) ) );
		}
		echo '<section class="cvm-card cvm-section"><h2>Chi viene e come prenota</h2>';
		if ( '' !== $y && '' === $ch ) {
			$c = array();
			for ( $i = 1; $i <= 12; $i++ ) {
				$m = sprintf( '%s-%02d', $y, $i );
				$c[ ucfirst( wp_date( 'M', (int) strtotime( $m . '-15 12:00 UTC' ) ) ) . ' ' ] = array( 'booking' => round( ( $slept[ $m ] ?? 0 ) / (int) gmdate( 't', (int) strtotime( $m . '-01 UTC' ) ) * 100 ) );
			}
			self::columns( $c, array( 'booking' => 'Occupazione' ), static fn( $v ) => self::num( (float) $v ) . '%', 'Occupazione mese per mese, ' . $y, 100 );
		}
		echo '<div class="cvm-st-half">';
		$list( $size, 'Quanti sono' );
		$list( $len, 'Quanto restano' );
		$list( $lead, 'Quando prenotano' );
		$list( $lang, 'Lingua' );
		echo '</div>';
		self::genius( $rows );
		$back = Report::returning();
		if ( $back ) {
			echo '<details><summary>' . count( $back ) . ( 1 === count( $back ) ? ' ospite è tornato' : ' ospiti sono tornati' ) . ' (tutti gli anni)</summary>';
			self::table( array( 'Ospite', 'Volte', 'Speso in tutto', 'Ultimo arrivo' ), array_map( static fn( $b ) => array( esc_html( $b['name'] ), self::num( $b['times'] ), self::eur( $b['gross'], 2 ), esc_html( Util::format_date_it( $b['last'], false ) ) ), array_slice( $back, 0, 50 ) ) );
			echo '</details>';
		}
		echo '</section>';
	}

	/** @param array<int,array<string,mixed>> $rows */
	private static function genius( array $rows ): void {
		$b = array_filter( $rows, static fn( $r ) => 'booking' === $r['channel'] );
		if ( ! $b ) {
			return;
		}
		$split = static function ( string $key, array $names, string $head ) use ( $b ): void {
			$known = array_filter( $b, static fn( $r ) => null !== $r[ $key ] );
			$out   = array();
			foreach ( $names as $l => $v ) {
				$x = array_filter( $known, static fn( $r ) => $v === $r[ $key ] );
				if ( $x ) {
					$s     = Report::sum( $x );
					$out[] = array( esc_html( $l ), self::num( $s['n'] ), self::num( $s['n'] / count( $known ) * 100 ) . '%', self::eur( $s['gross'], 2 ), self::eur( $s['adr'], 2 ), self::num( $s['stay'], 1 ) );
				}
			}
			if ( $out ) {
				self::table( array( $head, 'Prenotazioni', 'Peso', 'Incassato', 'A notte', 'Notti medie' ), $out );
			}
			if ( count( $known ) < count( $b ) ) {
				echo '<p class="description">Si sa per ' . count( $known ) . ' prenotazioni di Booking su ' . count( $b ) . '.</p>';
			}
		};
		echo '<h3>Booking: sconto Genius</h3>';
		$split( 'genius', array( 'Con sconto Genius' => true, 'Senza' => false ), 'Ospiti' );
		$with = array_filter( $b, static fn( $r ) => $r['pct'] && $r['gross'] > 0 );
		if ( $with ) {
			$lost = array_sum( array_map( array( self::class, 'genius_cost' ), $with ) );
			echo '<p>In ' . count( $with ) . ( 1 === count( $with ) ? ' prenotazione' : ' prenotazioni' ) . ' di cui si conosce la percentuale, lo sconto Genius ti è costato circa <strong>' . esc_html( self::eur( $lost, 2 ) ) . '</strong> (in media ' . esc_html( self::num( array_sum( array_column( $with, 'pct' ) ) / count( $with ) ) ) . '%).</p>';
		}
		echo '<h3>Booking: cancellazione</h3>';
		$split( 'refund', array( 'Cancellazione gratuita' => true, 'Non rimborsabile' => false ), 'Tariffa scelta' );
		echo '<details><summary>Completa con i dati di Booking</summary><p class="description">Una riga per prenotazione: <code>numero; sconto Genius; commissione; tariffa</code>, per esempio <code>1234567890; 15%; 30,00; non rimborsabile</code>. Al posto dello sconto puoi scrivere sì o no. Quello che non sai, lascialo vuoto.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_stats_portal">';
		wp_nonce_field( 'cvm_stats_portal' );
		echo '<label class="screen-reader-text" for="cvm-st-portal">Righe da Booking</label><textarea id="cvm-st-portal" name="righe" rows="5" class="large-text code"></textarea><p><button class="button">Salva i dati di Booking</button></p></form>';
		Form::open( 'stats-booking', array( 'stats.booking_id' ), 'cvm-stats' );
		Form::table( array( 'stats.booking_id' ) );
		Form::close( 'Salva' );
		echo '</details>';
	}

	/** Quanto avrebbe pagato in più senza lo sconto. @param array<string,mixed> $r */
	private static function genius_cost( array $r ): float {
		return $r['pct'] > 0 && $r['pct'] < 100 ? round( ( $r['gross'] - (float) $r['cleaning'] ) * $r['pct'] / ( 100 - $r['pct'] ), 2 ) : 0.0;
	}

	public static function save_portal(): void {
		check_admin_referer( 'cvm_stats_portal' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		$r = \CVM\Stats\Portal::rows( sanitize_textarea_field( wp_unslash( $_POST['righe'] ?? '' ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-stats&anno=tutto&portale=booking&letti=' . $r['ok'] . '&ignoti=' . count( $r['unknown'] ) ) );
		exit;
	}

	/** Che cosa si sa dell'ospite, nella scheda della prenotazione. @param array<string,mixed> $b */
	public static function guest_card( array $b ): void {
		$r = 'confirmed' === $b['status'] ? Report::of( (int) $b['id'] ) : null;
		if ( ! $r ) {
			return;
		}
		$past = Report::before( $r );
		$book = 'booking' === $r['channel'];
		echo '<section class="cvm-card" id="cvm-chi"><h2>Chi è</h2>';
		$msg = isset( $_GET['profilo'] ) ? sanitize_key( wp_unslash( $_GET['profilo'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$say = array( 'ok' => 'Salvato.', 'altra' => 'Questa pagina è di un\'altra prenotazione: il numero non corrisponde. Non ho salvato niente.', 'vuota' => 'Nel testo non ho trovato né la tariffa né le info sull\'ospite. Copia di nuovo la pagina di Booking, in italiano.', 'tardi' => 'Queste info su Booking sono già scadute: non si possono tenere.' );
		if ( isset( $say[ $msg ] ) ) {
			echo '<div class="notice inline notice-' . ( 'ok' === $msg ? 'success' : 'error' ) . '"><p>' . esc_html( $say[ $msg ] ) . '</p></div>';
		}
		echo '<dl class="cvm-dl"><dt>Già stato qui</dt><dd>' . ( $past ? count( $past ) . ( 1 === count( $past ) ? ' volta' : ' volte' ) . ', l\'ultima il ' . esc_html( Util::format_date_it( max( $past ), false ) ) : 'No, è la prima volta' ) . '</dd>';
		if ( $book ) {
			$cost = $r['gross'] > 0 && $r['pct'] ? self::genius_cost( $r ) : 0;
			echo '<dt>Sconto Genius</dt><dd>' . esc_html( null === $r['genius'] ? 'Non si sa' : ( $r['genius'] ? ( $r['pct'] ? $r['pct'] . '%, circa ' . self::eur( $cost, 2 ) . ' in meno' : 'Sì' ) : 'No' ) ) . '</dd>';
			echo '<dt>Cancellazione</dt><dd>' . esc_html( null === $r['refund'] ? 'Non si sa' : ( $r['refund'] ? 'Gratuita entro il limite' : 'Non rimborsabile' ) ) . '</dd>';
		}
		echo '</dl>';
		if ( $r['profile'] ) {
			echo '<h3>Secondo Booking</h3><ul class="cvm-st-profile">';
			foreach ( $r['profile'] as $l ) {
				$l = preg_replace( "/^L'ospite /u", '', (string) $l );
				echo '<li>' . esc_html( mb_strtoupper( mb_substr( $l, 0, 1 ) ) . mb_substr( $l, 1 ) ) . '</li>';
			}
			echo '</ul><p class="description">Visibile fino al ' . esc_html( Util::format_date_it( $r['profile_until'], false ) ) . ', come su Booking. Poi si toglie da solo.</p>';
		}
		$ref = (string) $b['channel_ref'];
		if ( $book && preg_match( '/^\d{6,}$/', $ref ) ) {
			$hid = preg_replace( '/\D/', '', (string) Settings::get( 'stats.booking_id', '' ) );
			echo '<details' . ( $r['profile'] ? '' : ' open' ) . '><summary>Porta qui le info di Booking</summary><ol><li>' . ( $hid ? '<a target="_blank" rel="noopener noreferrer" href="' . esc_url( 'https://admin.booking.com/hotel/hoteladmin/extranet_ng/manage/booking.html?lang=it&hotel_id=' . $hid . '&res_id=' . $ref ) . '">Apri la prenotazione su Booking</a>' : 'Apri la prenotazione su Booking' ) . ' e clicca sul nome dell\'ospite.</li><li>Premi Ctrl+A e poi Ctrl+C: copia tutta la pagina.</li><li>Incolla qui e salva. Prendo solo info sull\'ospite, tariffa, sconto e commissione.</li></ol><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_booking_page"><input type="hidden" name="booking_id" value="' . (int) $b['id'] . '">';
			wp_nonce_field( 'cvm_booking_page' );
			echo '<label class="screen-reader-text" for="cvm-chi-testo">Pagina di Booking</label><textarea id="cvm-chi-testo" name="pagina" rows="3" class="large-text" placeholder="Incolla qui"></textarea><p><button class="button">Salva le info</button></p></form></details>';
		}
		echo '</section>';
	}

	/** @param array<int,array<string,mixed>> $rows */
	private static function stays( array $rows ): void {
		echo '<section class="cvm-card cvm-section"><h2>Ospite per ospite</h2><p><label for="cvm-st-find">Cerca</label> <input type="search" id="cvm-st-find" placeholder="Nome o portale"></p>';
		$out = array();
		foreach ( array_reverse( $rows ) as $r ) {
			$out[] = array( '<a href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings&booking=' . $r['id'] ) ) . '">' . esc_html( $r['name'] ) . '</a>' . ( $r['genius'] ? ' <span class="cvm-st-genius">Genius' . ( $r['pct'] ? ' −' . (int) $r['pct'] . '%' : '' ) . '</span>' : '' ) . ( false === $r['refund'] ? ' <span class="cvm-st-nr">Non rimborsabile</span>' : '' ), esc_html( Util::format_date_it( $r['arrival'], false ) ), self::dot( $r['channel'] ) . ( $r['via'] ? ' (' . esc_html( $r['via'] ) . ')' : '' ), self::num( $r['nights'] ), $r['guests'] ? self::num( $r['guests'] ) : '—', self::eur( $r['gross'], 2 ), null === $r['cleaning'] ? '—' : self::eur( $r['cleaning'], 2 ), ( self::HOW[ $r['how'] ] ?? '' ) . ( 'manca' === $r['how'] ? '' : ' ' . self::eur( $r['commission'], 2 ) ), self::eur( $r['net'], 2 ), null === $r['tax'] ? '—' : self::eur( $r['tax'], 2 ) );
		}
		echo '<div class="cvm-st-stays">';
		self::table( array( 'Ospite', 'Arrivo', 'Portale', 'Notti', 'Persone', 'Ha pagato', 'di cui pulizie', 'Commissione', 'Ti resta', 'Tassa' ), $out );
		echo '</div></section>';
	}

	/** Vrbo via iCal, per esempio, manda le date ma non i prezzi. */
	private static function missing(): void {
		$rows = array_values( array_filter( Report::data()['stays'], static fn( $r ) => $r['gross'] <= 0 ) );
		if ( isset( $_GET['scritti'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success inline"><p>Importi salvati: ' . (int) $_GET['scritti'] . '.</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( ! $rows ) {
			return;
		}
		echo '<details class="cvm-card cvm-section cvm-st-missing"><summary><strong>Importi da completare: ' . count( $rows ) . '</strong> ' . esc_html( 1 === count( $rows ) ? 'prenotazione è arrivata' : 'prenotazioni sono arrivate' ) . ' senza prezzo</summary><p class="description">Succede con i portali collegati solo con il calendario, come Vrbo. Copia gli importi dal portale: basta "Pagato", il resto se lo sai.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cvm_stats_hand">';
		wp_nonce_field( 'cvm_stats_hand' );
		echo '<div class="cvm-table-scroll"><table class="widefat striped cvm-table"><thead><tr><th>Ospite</th><th>Arrivo</th><th>Notti</th><th>Portale</th><th>Pagato €</th><th>Commissione €</th><th>di cui pulizie €</th><th>Persone</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r['name'] ) . '</td><td>' . esc_html( Util::format_date_it( $r['arrival'], false ) ) . '</td><td>' . (int) $r['nights'] . '</td><td>' . self::dot( $r['channel'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( array( 'gross' => 'Pagato', 'commission' => 'Commissione', 'cleaning' => 'Pulizie', 'guests' => 'Persone' ) as $k => $l ) {
				echo '<td><input type="text" inputmode="decimal" size="8" name="importi[' . esc_attr( $r['uid'] ) . '][' . esc_attr( $k ) . ']" aria-label="' . esc_attr( $l . ', ' . $r['name'] . ' ' . $r['arrival'] ) . '"' . ( 'guests' === $k && $r['guests'] ? ' value="' . (int) $r['guests'] . '"' : '' ) . '></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p><button class="button button-primary">Salva importi</button></p></form></details>';
	}

	public static function save_hand(): void {
		check_admin_referer( 'cvm_stats_hand' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		$in = array();
		foreach ( (array) wp_unslash( $_POST['importi'] ?? array() ) as $u => $f ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$in[ sanitize_text_field( (string) $u ) ] = array_map( static fn( $v ) => is_string( $v ) ? sanitize_text_field( $v ) : '', (array) $f );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-stats&anno=tutto&scritti=' . \CVM\Stats\Money::by_hand( $in ) ) );
		exit;
	}

	private static function import_card(): void {
		if ( ! Secrets::has( 'smoobu_api_key' ) || ! Secrets::has( 'smoobu_api_secret' ) ) {
			return;
		}
		$at = (string) get_option( 'cvm_stats_imported', '' );
		echo '<section class="cvm-card cvm-section" id="cvm-st-import"><p>' . ( $at ? '✓ Storico di Smoobu importato il ' . esc_html( Util::format_date_it( substr( $at, 0, 10 ), false ) ) . '. ' : '<strong>Manca lo storico di Smoobu.</strong> Importalo prima che l\'abbonamento finisca: poi resta qui per sempre. ' ) . '<button type="button" class="button' . ( $at ? '' : ' button-primary' ) . '" data-stats-import>' . ( $at ? 'Aggiorna' : 'Importa tutto da Smoobu' ) . '</button></p><p class="cvm-result" aria-live="polite" hidden></p></section>';
	}

	public static function csv(): void {
		check_admin_referer( 'cvm_stats_csv' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		[ $y, $ch ] = self::filters();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="statistiche-casa-volterra-' . ( $y ?: 'tutti-gli-anni' ) . '.csv"' );
		echo self::csv_text( Report::pick( Report::data()['stays'], $y, $ch ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @param array<int,array<string,mixed>> $rows */
	public static function csv_text( array $rows ): string {
		$f = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $f, array( 'Arrivo', 'Partenza', 'Ospite', 'Portale', 'Notti', 'Persone', 'Ha pagato', 'di cui pulizie', 'di cui supplementi', 'Sconti', 'Commissione', 'Origine commissione', 'Ti resta', 'Tassa di soggiorno', 'Persone paganti', 'Esenti', 'Genius', 'Sconto Genius %', 'Cancellazione' ), ';', '"', '' );
		$m = static fn( $v ): string => null === $v ? '' : number_format( (float) $v, 2, ',', '' );
		foreach ( $rows as $r ) {
			$name = preg_match( '/^[=+\-@\t]/', $r['name'] ) ? "'" . $r['name'] : $r['name']; // In Excel diventerebbe una formula.
			fputcsv( $f, array( $r['arrival'], $r['departure'], $name, Channels::label( $r['channel'] ) . ( ! empty( $r['via'] ) ? ' (' . $r['via'] . ')' : '' ), $r['nights'], $r['guests'], $m( $r['gross'] ), $m( $r['cleaning'] ), $m( $r['extras'] ), $m( $r['discount'] ), 'manca' === $r['how'] ? '' : $m( $r['commission'] ), array( 'vera' => 'dal portale', 'stima' => 'stimata', 'manca' => 'non nota' )[ $r['how'] ], $m( $r['net'] ), $m( $r['tax'] ), $r['paying'], $r['exempt'], null === ( $r['genius'] ?? null ) ? '' : ( $r['genius'] ? 'sì' : 'no' ), (string) ( $r['pct'] ?? '' ), null === ( $r['refund'] ?? null ) ? '' : ( $r['refund'] ? 'gratuita' : 'non rimborsabile' ) ), ';', '"', '' );
		}
		rewind( $f );
		$o = "\xEF\xBB\xBF" . stream_get_contents( $f );
		fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $o;
	}
}
