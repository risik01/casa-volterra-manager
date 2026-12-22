<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Messages\Assistant;
use CVM\Messages\Service;
use CVM\Messages\Templates;
use CVM\Pricing\Claude;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Casa Volterra → Messaggi: conversazioni, coda da approvare, modelli.
 */
final class MessagesPage {

	public const TABS = array(
		'posta'   => 'Conversazioni',
		'coda'    => 'Da inviare',
		'modelli' => 'Messaggi automatici',
		'assistente' => 'Assistente',
	);

	private static function url( array $args ): string {
		return add_query_arg( array( 'page' => 'cvm-messages' ) + $args, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'posta'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'posta';
		$c   = Messages::counts();
		$n   = array( 'posta' => $c['unread'], 'coda' => $c['draft'] + $c['failed'] );
		echo '<div class="wrap cvm-wrap cvm-messages"><div class="cvm-head"><h1 class="cvm-title">Messaggi</h1><span class="cvm-subtitle">Airbnb, Booking.com, Vrbo ed email in un posto solo</span></div><hr class="wp-header-end">';
		Admin::sim_banner();
		echo '<nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $label ) {
			echo '<a href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '" class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . ( ! empty( $n[ $k ] ) ? ' <span class="cvm-count">' . (int) $n[ $k ] . '</span>' : '' ) . '</a>';
		}
		echo '</nav>';
		if ( 'coda' === $tab ) {
			self::queue();
		} elseif ( 'modelli' === $tab ) {
			self::templates();
		} elseif ( 'assistente' === $tab ) {
			self::assistant();
		} else {
			self::inbox();
		}
		echo '</div>';
	}

	private static function name( array $b ): string {
		$n = trim( $b['first_name'] . ' ' . $b['last_name'] );
		return '' !== $n ? $n : 'Ospite';
	}

	private static function dates( array $b ): string {
		return Util::format_date_it( (string) $b['arrival'], false ) . ' → ' . Util::format_date_it( (string) $b['departure'], false );
	}

	private static function chip( string $channel ): string {
		return '<span class="cvm-msg-chip" style="background:' . esc_attr( (string) Settings::get( "channels.{$channel}.color", '#7A6F8F' ) ) . '">' . esc_html( Channels::label( $channel ) ) . '</span>';
	}

	private static function inbox(): void {
		$id      = isset( $_GET['booking'] ) ? (int) $_GET['booking'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$open    = $id ? Bookings::find( $id ) : null;
		$threads = Messages::threads();
		$state   = (array) get_option( Service::STATE, array() );
		echo '<p class="cvm-msg-bar"><button type="button" class="button" data-msg-pull>Controlla ora</button> <span class="cvm-muted">' . ( empty( $state['last'] ) ? 'Non ancora letti.' : 'Ultima lettura: ' . esc_html( Admin::format_dt( (string) $state['last'] ) ) ) . '</span> <span class="cvm-result" aria-live="polite"></span></p>';
		if ( ! empty( $state['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $state['error'] ) . '</p></div>';
		}
		echo '<div class="cvm-msg-layout' . ( $open ? ' is-open' : '' ) . '"><aside class="cvm-card cvm-msg-list">';
		if ( ! $threads ) {
			echo '<p class="cvm-muted">Nessuna conversazione. Compariranno qui quando i portali saranno collegati a Beds24. Per scrivere tu per primo, apri una prenotazione e premi "Messaggi".</p>';
		}
		foreach ( $threads as $t ) {
			echo '<a class="cvm-msg-thread' . ( (int) $t['id'] === $id ? ' is-active' : '' ) . ( (int) $t['unread'] ? ' is-unread' : '' ) . '" href="' . esc_url( self::url( array( 'booking' => (int) $t['id'] ) ) ) . '"><strong>' . esc_html( self::name( $t ) ) . '</strong>' . self::chip( (string) $t['channel'] ) . ( (int) $t['unread'] ? '<span class="cvm-count">' . (int) $t['unread'] . '</span>' : '' ) . '<small>' . esc_html( self::dates( $t ) ) . '</small><span class="cvm-msg-preview">' . esc_html( wp_html_excerpt( (string) $t['last_body'], 90, '…' ) ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</aside><section class="cvm-card cvm-msg-conv">';
		if ( ! $open ) {
			echo '<p class="cvm-muted">Scegli una conversazione.</p></section></div>';
			return;
		}
		$rows = Messages::for_booking( $id );
		Service::mark_read( $id );
		echo '<a class="cvm-msg-back" href="' . esc_url( self::url( array() ) ) . '">‹ Conversazioni</a><h2>' . esc_html( self::name( $open ) ) . ' ' . self::chip( (string) $open['channel'] ) . '</h2><p class="cvm-muted">' . esc_html( self::dates( $open ) ) . ' · <a href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings&booking=' . $id ) ) . '">Scheda prenotazione</a></p><div class="cvm-msg-flow">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $rows as $m ) {
			if ( in_array( $m['status'], array( 'draft', 'skipped' ), true ) ) {
				continue;
			}
			$note = array( Admin::format_dt( (string) $m['message_at'] ) );
			if ( isset( Templates::defaults()[ $m['template'] ] ) ) {
				$note[] = Templates::defaults()[ $m['template'] ]['label'];
			}
			if ( 'host' === $m['direction'] && 'email' === $m['via'] ) {
				$note[] = 'email';
			}
			if ( in_array( $m['status'], array( 'failed', 'unknown', 'sending' ), true ) ) {
				$note[] = Messages::STATUS_LABELS[ $m['status'] ];
			}
			echo '<div class="cvm-msg cvm-msg-' . esc_attr( sanitize_html_class( strtolower( $m['direction'] ) ) ) . ' is-' . esc_attr( $m['status'] ) . '"><div>' . nl2br( esc_html( (string) $m['body'] ) ) . '</div><small>' . esc_html( implode( ' · ', $note ) ) . '</small></div>';
		}
		echo '</div>';
		$route = Service::route( $open );
		if ( null === $route ) {
			echo '<p class="notice notice-warning inline">Da qui non si può scrivere a questo ospite: non arriva da un portale collegato e manca l\'email.</p></section></div>';
			return;
		}
		$ai = null;
		foreach ( $rows as $m ) {
			$ai = Assistant::TEMPLATE === $m['template'] && 'draft' === $m['status'] && ! Assistant::stale( $m ) ? $m : $ai;
		}
		if ( $ai ) {
			echo '<form class="cvm-msg-form cvm-msg-ai" data-msg-send="' . (int) $ai['id'] . '" data-status="draft"><p><strong>Bozza dell\'assistente</strong>' . ( '' !== (string) $ai['error'] ? ' · ' . esc_html( (string) $ai['error'] ) : '' ) . '</p><textarea rows="6" maxlength="5000" aria-label="Bozza dell\'assistente">' . esc_textarea( (string) $ai['body'] ) . '</textarea><p><button class="button button-primary">Approva e invia</button> <button type="button" class="button-link" data-msg-skip="' . (int) $ai['id'] . '">Scarta</button> <span class="cvm-result" aria-live="polite"></span></p></form>';
		} elseif ( Claude::configured() ) {
			echo '<p><button type="button" class="button" data-msg-suggest="' . (int) $id . '">Prepara una risposta</button> <span class="cvm-result" aria-live="polite"></span></p>';
		}
		echo '<form class="cvm-msg-form" data-msg-reply="' . (int) $id . '"><label for="cvm-msg-tpl">Parti da un modello</label> <select id="cvm-msg-tpl" data-msg-template="' . (int) $id . '"><option value="">—</option>';
		foreach ( Templates::defaults() as $k => $t ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $t['label'] ) . '</option>';
		}
		echo '</select><textarea rows="6" maxlength="5000" required aria-label="Messaggio"></textarea><p><button class="button button-primary">' . ( 'email' === $route ? 'Invia per email' : 'Invia su ' . esc_html( Channels::label( (string) $open['channel'] ) ) ) . '</button> <span class="cvm-result" aria-live="polite"></span></p></form></section></div>';
	}

	private static function queue(): void {
		$rows = Messages::by_status( array( 'draft', 'failed', 'unknown' ) );
		if ( ! $rows ) {
			echo '<section class="cvm-card cvm-section"><h2>Niente da inviare</h2><p class="cvm-muted">' . ( Settings::get( 'messages.auto_enabled', false ) ? 'I messaggi pronti compariranno qui.' : 'I messaggi automatici sono spenti: si accendono dalla scheda "Messaggi automatici".' ) . '</p></section>';
			return;
		}
		foreach ( $rows as $m ) {
			$label = Templates::defaults()[ $m['template'] ]['label'] ?? ( Assistant::TEMPLATE === $m['template'] ? 'Risposta preparata dall\'assistente' : 'Risposta scritta da te' );
			echo '<form class="cvm-card cvm-section cvm-msg-queue" data-msg-send="' . (int) $m['id'] . '" data-status="' . esc_attr( $m['status'] ) . '"><h2>' . esc_html( $label ) . '</h2><p>' . esc_html( self::name( $m ) ) . ' ' . self::chip( (string) $m['channel'] ) . ' <span class="cvm-muted">' . esc_html( self::dates( $m ) ) . '</span></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( '' !== (string) $m['error'] ) {
				echo '<p class="cvm-msg-error"><strong>' . esc_html( Messages::STATUS_LABELS[ $m['status'] ] ) . '.</strong> ' . esc_html( (string) $m['error'] ) . '</p>';
			}
			echo '<textarea rows="8" maxlength="5000" aria-label="Messaggio">' . esc_textarea( (string) $m['body'] ) . '</textarea><p><button class="button button-primary">Invia</button> <button type="button" class="button-link" data-msg-skip="' . (int) $m['id'] . '">Scarta</button> <span class="cvm-result" aria-live="polite"></span></p></form>';
		}
	}

	private static function assistant(): void {
		$p = array_keys( Assistant::schema() );
		if ( ! Claude::configured() ) {
			echo '<div class="notice notice-warning inline"><p>Manca la chiave API di Anthropic. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ) ) . '">Inseriscila in Prezzi → Eventi</a>.</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Assistente per le risposte</h2><p>Legge i messaggi degli ospiti, decide se serve rispondere e prepara la bozza con le informazioni della guida. <strong>Non invia mai niente da solo.</strong> Sconti, rimborsi, cambi e reclami li lascia a te. Codici e password non li conosce.</p>';
		Form::open( 'messages-ai', $p, 'cvm-messages&tab=assistente' );
		Form::table( $p );
		Form::close();
		echo '</section><section class="cvm-card cvm-section"><h2>Provalo</h2><p>Scrivi come farebbe un ospite che arriva tra 5 giorni. Non si salva e non parte niente.</p><form data-ai-test><textarea rows="4" class="large-text" maxlength="2000" required aria-label="Messaggio di prova"></textarea><p><button class="button button-primary">Vedi cosa risponderebbe</button> <span class="cvm-result" aria-live="polite"></span></p><div class="cvm-ai-out" hidden><p><strong></strong> <span></span></p><blockquote style="white-space:pre-wrap;margin:0;padding:12px 16px;background:#f6f7f7;border-radius:8px"></blockquote></div></form></section>';
	}

	private static function templates(): void {
		$paths = array_values( array_diff( array_keys( Templates::schema() ), array_keys( Assistant::schema() ) ) );
		$gen   = array_slice( $paths, 0, 9 );
		Form::open( 'messages', $paths, 'cvm-messages&tab=modelli' );
		echo '<section class="cvm-card cvm-section"><h2>Generale</h2>';
		Form::table( $gen );
		echo '<details><summary>Come arrivare nelle altre lingue</summary><p class="description">Vuoto = si usa la guida, oppure il testo inglese.</p>';
		Form::table( array_values( array_filter( $paths, static fn( $x ) => preg_match( '/directions_(de|fr|es|nl)$/', $x ) ) ) );
		echo '</details></section>';
		$when = array( 'booked' => 'Appena arriva la prenotazione', 'arrival' => 'Rispetto all\'arrivo', 'departure' => 'Rispetto alla partenza', 'accepted' => 'Appena accetti i documenti' );
		foreach ( Templates::defaults() as $k => $t ) {
			$p = array_values( array_filter( $paths, static fn( $x ) => str_starts_with( $x, "messages.{$k}_" ) ) );
			echo '<details class="cvm-card cvm-section cvm-msg-tpl"><summary><strong>' . esc_html( $t['label'] ) . '</strong> <span class="cvm-muted">' . esc_html( $when[ $t['anchor'] ] ) . '</span></summary>';
			$more = array_values( array_filter( $p, static fn( $x ) => preg_match( '/_(de|fr|es|nl)$/', $x ) ) );
			Form::table( array_values( array_diff( $p, $more ) ) );
			echo '<details><summary>Tedesco, francese, spagnolo, olandese</summary>';
			Form::table( $more );
			echo '</details></details>';
		}
		echo '<p class="description">Segnaposto: {name} {property} {arrival} {departure} {nights} {guests} {checkin_time} {checkout_time} {address} {phone} {directions} {guide_link} {checkin_link} {code_from}. Se un segnaposto non ha valore il messaggio non parte da solo: resta in "Da inviare".</p>';
		Form::close( 'Salva i messaggi automatici' );
	}
}
