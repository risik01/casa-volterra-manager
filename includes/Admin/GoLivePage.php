<?php
namespace CVM\Admin;

use CVM\GoLive;

defined( 'ABSPATH' ) || exit;

/** Casa Volterra → Messa in servizio: cosa manca per lasciare Smoobu e MyVikey. */
final class GoLivePage {

	public static function render(): void {
		$live = GoLive::live();
		$open = GoLive::open_steps();
		echo '<div class="wrap cvm-wrap cvm-golive"><div class="cvm-head"><h1 class="cvm-title">Messa in servizio</h1><span class="cvm-subtitle">Il passaggio da Smoobu e MyVikey</span></div><hr class="wp-header-end">';
		echo '<section class="cvm-card cvm-section"><h2>' . ( $live ? '🟢 In servizio' : '🟠 In preparazione' ) . '</h2><p>' . ( $live ? 'Messaggi agli ospiti e invii a Polizia e Comune possono partire.' : 'Le prenotazioni si vedono e tutto si può provare, ma <strong>nulla parte</strong> verso ospiti, Polizia e Comune. Continua a usare Smoobu, MyVikey e Motourist come sempre.' ) . '</p>';
		echo '<p>' . ( $live ? '<button type="button" class="button" data-golive="off" data-ask="Fermare messaggi e invii?">Torna in preparazione</button>' : '<button type="button" class="button button-primary" data-golive="on" data-ask="Da ora messaggi e invii possono partire davvero. Continuare?"' . ( $open ? ' disabled' : '' ) . '>Metti in servizio</button> ' . ( $open ? count( $open ) . ' passi obbligatori ancora aperti.' : 'Tutto pronto.' ) ) . '</p><p class="cvm-result" aria-live="polite"></p></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( GoLive::groups() as $g ) {
			echo '<section class="cvm-card cvm-section"><h2>' . esc_html( $g['title'] ) . '</h2><ul class="cvm-steps">';
			foreach ( $g['steps'] as $s ) {
				$id = 'cvm-go-' . $s['id'];
				echo '<li class="' . ( $s['ok'] ? 'is-ok' : ( $s['need'] ? 'is-open' : 'is-opt' ) ) . '">';
				if ( $s['manual'] ) {
					echo '<input type="checkbox" id="' . esc_attr( $id ) . '" data-golive-tick="' . esc_attr( $s['id'] ) . '"' . checked( $s['ok'], true, false ) . '><label for="' . esc_attr( $id ) . '">';
				} else {
					echo '<span class="cvm-step-ic" aria-hidden="true">' . ( $s['ok'] ? '✓' : '•' ) . '</span><span>';
				}
				echo '<strong>' . esc_html( $s['label'] ) . '</strong>' . ( $s['need'] ? '' : ' <em>(facoltativo)</em>' ) . ( '' !== $s['note'] ? '<br><small>' . esc_html( $s['note'] ) . '</small>' : '' ) . ( $s['manual'] ? '</label>' : '</span>' );
				if ( ! $s['ok'] && '' !== $s['link'] ) {
					echo '<a class="button" href="' . esc_url( $s['link'] ) . '">Apri</a>';
				}
				echo '</li>';
			}
			echo '</ul></section>';
		}
		echo '<section class="cvm-card cvm-section"><h2>3. Dopo</h2><p>Quando le prenotazioni arrivano da Beds24 e i primi check-in vanno bene, spegni la lettura da Smoobu in <a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections#smoobu' ) ) . '">Collegamenti</a>, poi disdici Smoobu e MyVikey. Prima di disdire Smoobu, la TV deve prendere gli ospiti da qui e non più da Smoobu.</p></section></div>';
	}
}
