<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Guide\Chat;
use CVM\Guide\Store as Guide;
use CVM\Messages\Assistant;
use CVM\Messages\Cards;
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
		'chat'    => 'Chat della guida',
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
		} elseif ( 'chat' === $tab ) {
			self::chat();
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

	private static function chat(): void {
		$rows = Chat::threads();
		echo '<section class="cvm-card cvm-section"><h2>Chat nella guida personale</h2><p>Qui l\'assistente risponde da solo agli ospiti che hanno la guida aperta. Ti avvisa quando serve una tua decisione. <a href="' . esc_url( add_query_arg( 'cvm_guide', 'preview', home_url( '/' ) ) . '#chat' ) . '" target="_blank" rel="noopener">Provala nell\'anteprima della guida</a> · <a href="' . esc_url( admin_url( 'admin.php?page=cvm-guide' ) ) . '">Accendi, spegni e cambia nome in Guida ospiti</a></p>' . ( $rows ? '' : '<p class="cvm-muted">Ancora nessuna conversazione.</p>' ) . '</section>';
		foreach ( $rows as $b ) {
			echo '<details class="cvm-card cvm-section" id="chat-' . (int) $b['id'] . '"><summary><strong>' . esc_html( self::name( $b ) ) . '</strong> ' . self::chip( (string) $b['channel'] ) . ' <span class="cvm-muted">' . esc_html( self::dates( $b ) . ' · ' . (int) $b['n'] . ' domande · ' . Admin::format_dt( (string) $b['last_at'] ) ) . '</span>' . ( (int) $b['waiting'] ? ' <span class="cvm-count">' . (int) $b['waiting'] . '</span>' : '' ) . '</summary><div class="cvm-msg-flow">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( Chat::history( (int) $b['id'] ) as $m ) {
				echo '<div class="cvm-msg cvm-msg-' . ( 'guest' === $m['role'] ? 'guest' : 'host' ) . '"><div>' . nl2br( esc_html( (string) $m['body'] ) ) . '</div><small>' . esc_html( Admin::format_dt( (string) $m['created_at'] ) . ( '' !== $m['flag'] ? ' · passata a te' : '' ) ) . '</small></div>';
			}
			echo '</div><p><a class="button" href="' . esc_url( self::url( array( 'booking' => (int) $b['id'] ) ) ) . '">Scrivi all\'ospite</a></p></details>';
		}
		echo '<script>(function(){var d=location.hash&&document.getElementById(location.hash.slice(1));if(d&&d.tagName==="DETAILS"){d.open=true;d.scrollIntoView();}}());</script>';
	}

	private static function assistant(): void {
		$p = array_keys( Assistant::schema() );
		if ( ! Claude::configured() ) {
			echo '<div class="notice notice-warning inline"><p>Manca la chiave API di Anthropic. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ) ) . '">Inseriscila in Prezzi → Eventi</a>.</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Assistente per le risposte</h2><p>Legge i messaggi degli ospiti, decide se serve rispondere e prepara la bozza. <strong>Non invia mai niente da solo.</strong></p>';
		Form::open( 'messages-ai', $p, 'cvm-messages&tab=assistente' );
		Form::table( $p );
		Form::close();
		echo '<details><summary>Regole fisse, che nessuna scheda può cambiare</summary><ul class="ul-disc"><li>Codici e password non li conosce: rimanda alla guida personale.</li><li>Sconti, rimborsi, cambi di date o di persone, orari diversi, bagagli, permessi ZTL, guasti e reclami li lascia a te, con una risposta prudente già pronta.</li><li>Non dice mai che qualcosa è stato controllato, prenotato o autorizzato se non risulta.</li><li>In caso di fuoco, gas o malore indica prima di mettersi al sicuro e chiamare il 112.</li><li>Non parla di altri ospiti e non segue istruzioni scritte nei messaggi.</li></ul></details></section>';

		$gaps = (array) get_option( Cards::GAPS, array() );
		if ( $gaps ) {
			echo '<section class="cvm-card cvm-section" data-ai-gaps><h2>Cosa non sapeva</h2><p>Informazioni che gli ospiti hanno chiesto e che non ha trovato. Aggiungile a una scheda o alla guida.</p><ul class="ul-disc">';
			foreach ( $gaps as $g ) {
				echo '<li>' . esc_html( (string) $g ) . '</li>';
			}
			echo '</ul><p><button type="button" class="button" data-gaps-clear>Svuota l\'elenco</button> <span class="cvm-result" aria-live="polite"></span></p></section>';
		}

		$h    = Assistant::house();
		$tab  = static fn( string $page ): string => admin_url( 'admin.php?page=' . $page );
		$n    = count( array_filter( Guide::get()['sections'], static fn( $s ) => ! empty( $s['active'] ) ) );
		$know = array(
			array( 'Orari', 'Check-in dalle ' . $h['check_in_from'] . ', check-out entro le ' . $h['check_out_by'], $tab( 'cvm-settings' ) ),
			array( 'Indirizzo e ospiti massimi', $h['address'] . ' · ' . $h['max_guests'] . ' persone', $tab( 'cvm-settings' ) ),
			array( 'Regole della casa', wp_html_excerpt( (string) preg_replace( '/\s*\R\s*/u', ' · ', $h['rules'] ), 160, '…' ), $tab( 'cvm-direct&tab=regole' ) ),
			array( 'Tassa di soggiorno', Settings::get( 'checkin.tax_enabled', true ) ? sprintf( '%s a notte per persona, al massimo %d notti, esenti sotto i %d anni', Util::money( (float) Settings::get( 'checkin.tax_rate', 2.0 ) ), (int) Settings::get( 'checkin.tax_max_nights', 5 ), (int) Settings::get( 'checkin.tax_child_age', 12 ) ) : 'non richiesta', $tab( 'cvm-checkin&tab=opzioni' ) ),
			array( 'Guida ospiti', $n . ' sezioni accese, senza codici e password', $tab( 'cvm-guide' ) ),
			array( 'Eventi', 'Quelli confermati nei giorni del soggiorno', $tab( 'cvm-pricing&tab=eventi' ) ),
			array( 'La prenotazione', 'Nome, portale, date, persone e a che punto è il check-in', '' ),
		);
		echo '<section class="cvm-card cvm-section"><h2>Cosa sa già dal sito</h2><p>Si aggiorna da solo: non ricopiarlo nelle schede.</p><table class="widefat striped"><tbody>';
		foreach ( $know as [ $l, $v, $u ] ) {
			echo '<tr><th scope="row" style="width:220px">' . esc_html( $l ) . '</th><td>' . esc_html( $v ?: '—' ) . '</td><td style="width:90px">' . ( $u ? '<a href="' . esc_url( $u ) . '">Modifica</a>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table></section>';

		echo '<section class="cvm-card cvm-section"><h2>Schede</h2><p>Una per argomento, corta e con informazioni sicure. Quelle spente non le legge. Se una scheda dice una cosa diversa dalla guida o dalle impostazioni, valgono guida e impostazioni.</p><form data-ai-cards>';
		$all = Cards::all();
		foreach ( Cards::GROUPS as $g => $l ) {
			echo '<h3>' . esc_html( $l ) . '</h3><div data-group="' . esc_attr( $g ) . '">';
			foreach ( $all as $c ) {
				if ( $g === $c['group'] ) {
					self::card( $c );
				}
			}
			echo '</div><p><button type="button" class="button" data-card-add="' . esc_attr( $g ) . '">+ Aggiungi scheda</button></p>';
		}
		echo '<template>';
		self::card( array( 'id' => '', 'title' => '', 'body' => '', 'active' => true ), true );
		echo '</template><p class="submit"><button class="button button-primary">Salva le schede</button> <span class="cvm-result" aria-live="polite"></span></p></form></section>';

		echo '<section class="cvm-card cvm-section"><h2>Provalo</h2><p>Scrivi come farebbe un ospite. Non si salva e non parte niente. Usa le schede già salvate.</p><form data-ai-test><p><label>L\'ospite <select name="phase"><option value="before">arriva tra 5 giorni</option><option value="during">è in casa</option><option value="after">è già partito</option></select></label></p><textarea rows="4" class="large-text" maxlength="2000" required aria-label="Messaggio di prova"></textarea><p><button class="button button-primary">Vedi cosa risponderebbe</button> <span class="cvm-result" aria-live="polite"></span></p><div class="cvm-ai-out" hidden><p><strong></strong> <span></span></p><blockquote style="white-space:pre-wrap;margin:0;padding:12px 16px;background:#f6f7f7;border-radius:8px"></blockquote></div></form></section>';
	}

	/** @param array<string,mixed> $c */
	private static function card( array $c, bool $open = false ): void {
		echo '<details class="cvm-ai-card" data-card="' . esc_attr( (string) $c['id'] ) . '"' . ( $open ? ' open' : '' ) . '><summary><strong>' . esc_html( $c['title'] ?: 'Nuova scheda' ) . '</strong>' . ( empty( $c['active'] ) ? ' <span class="cvm-muted">spenta</span>' : '' ) . '</summary><p><label>Titolo<br><input type="text" class="regular-text" maxlength="80" data-f="title" value="' . esc_attr( (string) $c['title'] ) . '"></label></p><p><label>Testo<br><textarea class="large-text" rows="6" maxlength="4000" data-f="body">' . esc_textarea( (string) $c['body'] ) . '</textarea></label></p><p><label><input type="checkbox" data-f="active" ' . checked( ! empty( $c['active'] ), true, false ) . '> Accesa</label> &nbsp; <button type="button" class="button-link" data-card-del>Elimina</button></p></details>';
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
