<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Guide\Service;
use CVM\Guide\Store;
use CVM\Pricing\Claude;
use CVM\Repo\Bookings;
use CVM\Secrets;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Guida ospiti. La maschera la disegna guide-admin.js. */
final class GuidePage {

	/** @return array<string,mixed> */
	public static function data(): array {
		$guests = array();
		$rows   = Bookings::dedupe( Bookings::in_range( Util::today(), Util::add_days( Util::today(), 365 ) ) );
		foreach ( $rows as $b ) {
			if ( 'confirmed' !== $b['status'] ) {
				continue;
			}
			$guests[] = array(
				'id'       => (int) $b['id'],
				'name'     => trim( $b['first_name'] . ' ' . $b['last_name'] ),
				'channel'  => Channels::label( (string) $b['channel'] ),
				'dates'    => Util::format_date_it( (string) $b['arrival'], false ) . ' → ' . Util::format_date_it( (string) $b['departure'], false ),
				'lang'     => Service::lang( $b ),
				'unlocked' => Service::unlocked( $b ),
				'url'      => Service::url( $b ),
			);
			if ( count( $guests ) >= 20 ) {
				break;
			}
		}
		return Store::get() + array(
			'lockbox_code'  => Secrets::get( 'lockbox_code' ),
			'wifi_password' => Secrets::get( 'wifi_password' ),
			'icons'         => Store::ICONS,
			'languages'     => Store::LANGS,
			'pending'       => Store::pending(),
			'guests'        => $guests,
			'preview'       => add_query_arg( 'cvm_guide', 'preview', home_url( '/' ) ),
			'ai'            => Claude::configured(),
		);
	}

	public static function render(): void {
		echo '<div class="wrap cvm-wrap cvm-guide"><div class="cvm-head"><h1 class="cvm-title">Guida ospiti</h1><span class="cvm-subtitle">Una guida personale per ogni ospite, nella sua lingua</span></div><hr class="wp-header-end">';
		$old = \CVM\Guide\OldPage::info();
		if ( ! empty( $old['at'] ) ) {
			echo '<details class="cvm-card cvm-section"><summary>La vecchia pagina pubblica della guida è chiusa dal ' . esc_html( wp_date( 'j F Y', (int) $old['at'] ) ) . '</summary><p>Resta in Pagine come "privata", la vedi solo tu. Chi apre il vecchio link trova un avviso.</p><p>Il suo indirizzo compariva in: ' . esc_html( $old['used'] ? implode( '; ', $old['used'] ) : 'nessun altro punto del sito' ) . '.</p></details>';
		}
		Admin::sim_banner();
		echo '<div id="cvm-guide-app"><p>Caricamento…</p></div></div>';
	}
}
