<?php
namespace CVM\Admin;

use CVM\Channels;
use CVM\Guide\Chat;
use CVM\Mail\Box;
use CVM\Mail\Mime;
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
		'portali' => 'Portali',
	);

	private static function url( array $args ): string {
		return add_query_arg( array( 'page' => 'cvm-messages' ) + $args, admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'posta'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'posta';
		$c   = Messages::counts();
		$n   = array( 'posta' => $c['unread'] + Box::unread(), 'coda' => $c['draft'] + $c['failed'] );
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
		} elseif ( 'portali' === $tab ) {
			self::portals();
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
		\CVM\Live::nudge();
		$id      = isset( $_GET['booking'] ) ? (int) $_GET['booking'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$open    = $id ? Bookings::find( $id ) : null;
		$threads = Messages::threads();
		$boxes   = Box::boxes();
		$mail    = isset( $_GET['mail'] ) ? Box::find( (int) $_GET['mail'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$new     = isset( $_GET['scrivi'] ) && $boxes; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state   = (array) get_option( Service::STATE, array() );
		echo '<p class="cvm-msg-bar"><button type="button" class="button" data-msg-pull>Controlla ora</button> ' . ( $boxes ? '<a class="button" href="' . esc_url( self::url( array( 'scrivi' => 1 ) ) ) . '">Scrivi un\'email</a> ' : '' ) . '<span class="cvm-muted">' . ( empty( $state['last'] ) ? 'Non ancora letti.' : 'Ultima lettura: ' . esc_html( Admin::format_dt( (string) $state['last'] ) ) ) . '</span> <span class="cvm-result" aria-live="polite"></span></p>';
		if ( ! empty( $state['error'] ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) $state['error'] ) . '</p></div>';
		}
		echo '<div class="cvm-msg-layout' . ( $open || $mail || $new ? ' is-open' : '' ) . '"><aside class="cvm-card cvm-msg-list">';
		if ( ! $threads && ! Box::threads( 1 ) ) {
			echo '<p class="cvm-muted">Ancora nessun messaggio. I nuovi messaggi di Airbnb e Booking.com compaiono qui da soli. Per scrivere tu per primo, apri una prenotazione e premi "Messaggi".</p>';
		}
		$rows = array();
		foreach ( $threads as $t ) {
			ob_start();
			echo '<a class="cvm-msg-thread' . ( (int) $t['id'] === $id ? ' is-active' : '' ) . ( (int) $t['unread'] ? ' is-unread' : '' ) . '" href="' . esc_url( self::url( array( 'booking' => (int) $t['id'] ) ) ) . '"><strong>' . esc_html( self::name( $t ) ) . '</strong>' . self::chip( (string) $t['channel'] ) . ( (int) $t['unread'] ? '<span class="cvm-count">' . (int) $t['unread'] . '</span>' : '' ) . '<small>' . esc_html( self::dates( $t ) ) . '</small><span class="cvm-msg-preview">' . esc_html( wp_html_excerpt( (string) $t['last_body'], 90, '…' ) ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$rows[] = array( (string) $t['last_at'], (string) ob_get_clean() );
		}
		foreach ( Box::threads() as $t ) {
			$on     = $mail && $mail['box'] === $t['box'] && $mail['other'] === $t['other'];
			$rows[] = array( (string) $t['message_at'], '<a class="cvm-msg-thread' . ( $on ? ' is-active' : '' ) . ( (int) $t['unread'] && ! $on ? ' is-unread' : '' ) . '" href="' . esc_url( self::url( array( 'mail' => (int) $t['id'] ) ) ) . '"><strong>' . esc_html( '' !== (string) $t['who'] ? $t['who'] : $t['other'] ) . '</strong><span class="cvm-msg-chip" style="background:#3c6e71">' . esc_html( strtok( (string) ( $boxes[ $t['box'] ]['user'] ?? 'email' ), '@' ) . '@' ) . '</span>' . ( (int) $t['unread'] && ! $on ? '<span class="cvm-count">' . (int) $t['unread'] . '</span>' : '' ) . '<small>' . esc_html( Admin::format_dt( (string) $t['message_at'] ) ) . '</small><span class="cvm-msg-preview">' . esc_html( wp_html_excerpt( $t['subject'] . ' · ' . $t['body'], 90, '…' ) ) . '</span></a>' );
		}
		usort( $rows, static fn( $a, $z ) => strcmp( $z[0], $a[0] ) );
		echo implode( '', array_column( $rows, 1 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</aside><section class="cvm-card cvm-msg-conv">';
		if ( $mail || $new ) {
			$mail ? self::mail( $mail, $boxes ) : self::compose( $boxes );
			echo '</section></div>';
			return;
		}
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
			echo '<p class="notice notice-warning inline">' . esc_html( Service::why_not( $open ) ) . '</p></section></div>';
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
		echo '</select> <select data-msg-lang aria-label="Lingua dell\'ospite">';
		foreach ( Templates::LANGS as $l => $x ) {
			echo '<option value="' . esc_attr( $l ) . '"' . selected( Templates::lang( $open ), $l, false ) . '>' . esc_html( $x ) . '</option>';
		}
		echo '</select><textarea rows="6" maxlength="5000" required aria-label="Messaggio"></textarea><p><button class="button button-primary">' . ( 'email' === $route ? 'Invia per email' : 'Invia su ' . esc_html( Channels::label( (string) $open['channel'] ) ) ) . '</button> <span class="cvm-result" aria-live="polite"></span></p></form></section></div>';
	}

	/** @param array<string,mixed> $m @param array<string,array<string,string>> $boxes */
	private static function mail( array $m, array $boxes ): void {
		$flow = Box::flow( $m );
		$name = $m['other'];
		foreach ( $flow as $x ) {
			$name = '' !== (string) $x['name'] ? $x['name'] : $name;
		}
		$b = (int) $m['booking_id'] ? Bookings::find( (int) $m['booking_id'] ) : null;
		echo '<a class="cvm-msg-back" href="' . esc_url( self::url( array() ) ) . '">‹ Conversazioni</a><h2>' . esc_html( $name ) . '</h2><p class="cvm-muted">' . esc_html( $m['other'] ) . ( $b ? ' · <a href="' . esc_url( admin_url( 'admin.php?page=cvm-bookings&booking=' . (int) $b['id'] ) ) . '">' . esc_html( self::dates( $b ) ) . '</a>' : '' ) . '</p><div class="cvm-msg-flow">';
		foreach ( $flow as $x ) {
			$f = Mime::fresh( (string) $x['body'] );
			echo '<div class="cvm-msg cvm-msg-' . ( 'in' === $x['direction'] ? 'guest' : 'host' ) . '"><strong>' . esc_html( (string) $x['subject'] ) . '</strong><div>' . nl2br( make_clickable( esc_html( $f ) ) ) . '</div>' . ( $f !== $x['body'] ? '<details><summary>Messaggio completo</summary><div>' . nl2br( esc_html( (string) $x['body'] ) ) . '</div></details>' : '' );
			foreach ( (array) json_decode( (string) $x['files'], true ) as $n => $file ) {
				echo '<p>📎 <a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cvm_mail_file&id=' . (int) $x['id'] . '&n=' . (int) $n ), 'cvm_mail_file_' . (int) $x['id'] ) ) . '">' . esc_html( (string) $file ) . '</a></p>';
			}
			echo '<small>' . esc_html( Admin::format_dt( (string) $x['message_at'] ) ) . '</small></div>';
		}
		echo '</div>';
		Box::mark_read( $m );
		if ( isset( $boxes[ $m['box'] ] ) ) {
			echo '<form class="cvm-msg-form" data-mail-reply="' . (int) $m['id'] . '"><textarea rows="7" maxlength="20000" required aria-label="Risposta"></textarea><p><button class="button button-primary">Rispondi da ' . esc_html( $boxes[ $m['box'] ]['user'] ) . '</button> <span class="cvm-result" aria-live="polite"></span></p></form>';
		}
	}

	/** @param array<string,array<string,string>> $boxes */
	private static function compose( array $boxes ): void {
		echo '<a class="cvm-msg-back" href="' . esc_url( self::url( array() ) ) . '">‹ Conversazioni</a><h2>Nuova email</h2><form class="cvm-msg-form" data-mail-new><p><label>Da<br><select name="box">';
		foreach ( array_reverse( $boxes, true ) as $k => $c ) {
			echo '<option value="' . esc_attr( $k ) . '">' . esc_html( $c['user'] ) . '</option>';
		}
		echo '</select></label></p><p><label>A<br><input type="email" class="regular-text" name="to" required></label></p><p><label>Oggetto<br><input type="text" class="large-text" name="subject" maxlength="200" required></label></p><label>Testo<textarea rows="9" maxlength="20000" required></textarea></label><p><button class="button button-primary">Invia</button> <span class="cvm-result" aria-live="polite"></span></p></form>';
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

	/** Come arrivano i messaggi da ogni portale, e cosa resta fuori. */
	private static function portals(): void {
		$s = Service::status();
		echo '<section class="cvm-card cvm-section"><h2>Come arrivano i messaggi</h2><p>Un solo percorso, uguale nei due sensi: portale, Beds24, qui. Quando un ospite scrive, Beds24 avvisa il sito e il messaggio compare subito, con la notifica sul telefono; quando rispondi da qui, o risponde l\'assistente, la risposta va sul portale. Se rispondi dall\'app del portale, la risposta compare anche qui.</p>';
		if ( ! $s['ready'] ) {
			echo '<p class="notice notice-warning inline">Beds24 non è collegato: senza, i messaggi dei portali non possono arrivare. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections' ) ) . '">Vai a Collegamenti</a>.</p></section>';
			return;
		}
		echo '<table class="widefat striped"><tbody>';
		foreach ( $s['portals'] as $p ) {
			if ( $p['direct'] ) {
				$t = '✓ Collegato: i messaggi arrivano qui appena scritti e le risposte partono da qui.' . ( $p['calendar'] ? ' ' . $p['calendar'] . ' ' . ( 1 === $p['calendar'] ? 'prenotazione arriva' : 'prenotazioni arrivano' ) . ' però solo dal calendario: per quelle i messaggi restano nell\'app di ' . $p['label'] . '.' : '' );
			} elseif ( $p['calendar'] ) {
				$t = '⚠ Collegato solo con il calendario: passano le date, non i messaggi. Restano nell\'app di ' . $p['label'] . ' finché ' . $p['label'] . ' non sarà collegato direttamente a Beds24; da quel momento arrivano qui, per le prenotazioni fatte dopo.';
			} else {
				$t = 'Nessuna prenotazione in questo periodo.';
			}
			echo '<tr><td style="width:150px"><strong>' . esc_html( $p['label'] ) . '</strong></td><td>' . esc_html( $t ) . ( '' !== $p['last'] ? '<br><small>Ultimo messaggio di un ospite: ' . esc_html( Admin::format_dt( $p['last'] ) ) . '</small>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table><dl class="cvm-dl">';
		echo '<dt>Ultimo avviso di Beds24</dt><dd>' . esc_html( $s['webhook'] ? wp_date( 'j M Y, H:i', $s['webhook'] ) : 'ancora nessuno' ) . ( ! empty( $s['live']['at'] ) ? esc_html( ' · trattato in ' . number_format_i18n( max( 0.1, (int) $s['live']['ms'] / 1000 ), 1 ) . ' secondi' . ( empty( $s['live']['ok'] ) ? ', da ripetere al prossimo giro' : '' ) ) : '' ) . '</dd>';
		echo '<dt>Controllo di riserva</dt><dd>' . esc_html( 'Ogni 5 minuti si rilegge tutto, nel caso un avviso si perda' . ( '' !== $s['read'] ? '. Ultimo: ' . Admin::format_dt( $s['read'] ) : '' ) ) . '</dd>';
		if ( '' !== $s['error'] ) {
			echo '<dt>Ultimo errore</dt><dd>' . esc_html( $s['error'] ) . '</dd>';
		}
		echo '</dl>';
		if ( $s['outside']['n'] ) {
			echo '<p class="notice notice-info inline">' . esc_html( sprintf( '%d %s prima del collegamento con Beds24 (ultima partenza: %s): Beds24 non le conosce, quindi i messaggi di quegli ospiti restano solo nell\'app del portale. Vale finché quegli ospiti possono ancora scrivere; da chi è arrivato dopo il collegamento in poi passa tutto di qui.', $s['outside']['n'], 1 === $s['outside']['n'] ? 'prenotazione recente è stata fatta' : 'prenotazioni recenti sono state fatte', Util::format_date_it( $s['outside']['until'], false ) ) ) . '</p>';
		}
		echo '</section>';
	}

	private static function assistant(): void {
		$p = array_keys( Assistant::schema() );
		if ( ! Claude::configured() ) {
			echo '<div class="notice notice-warning inline"><p>Manca la chiave API di Anthropic. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-pricing&tab=eventi' ) ) . '">Inseriscila in Prezzi → Eventi</a>.</p></div>';
		}
		echo '<section class="cvm-card cvm-section"><h2>Assistente per le risposte</h2><p>Legge i messaggi degli ospiti, decide se serve rispondere e prepara la risposta. ' . ( 'auto' === Settings::get( 'messages.ai_mode', 'off' ) ? '<strong>Le risposte semplici partono da sole</strong>; sconti, reclami, guasti e ogni decisione restano a te.' : '<strong>Adesso non invia niente da solo.</strong>' ) . '</p>';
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

		echo '<section class="cvm-card cvm-section"><h2>Giro completo di prova</h2><p>Due ospiti inventati, uno di Booking.com e uno di Airbnb, dalla prenotazione al dopo partenza. I messaggi automatici e l\'assistente sono quelli veri, con le impostazioni salvate. Non si salva e non parte niente.</p><p><button type="button" class="button button-primary" data-giro>Fai il giro</button> <span class="cvm-result" aria-live="polite"></span></p><div data-giro-out hidden><h3>Booking.com, ospite italiana</h3><div class="cvm-msg-flow" style="max-height:none" data-ch="booking"></div><h3>Airbnb, ospite inglese</h3><div class="cvm-msg-flow" style="max-height:none" data-ch="airbnb"></div></div></section>';
		echo '<section class="cvm-card cvm-section"><h2>Provalo</h2><p>Scrivi come farebbe un ospite. Non si salva e non parte niente. Usa le schede già salvate.</p><form data-ai-test><p><label>L\'ospite <select name="phase"><option value="before">arriva tra 5 giorni</option><option value="during">è in casa</option><option value="after">è già partito</option></select></label></p><textarea rows="4" class="large-text" maxlength="2000" required aria-label="Messaggio di prova"></textarea><p><button class="button button-primary">Vedi cosa risponderebbe</button> <span class="cvm-result" aria-live="polite"></span></p><div class="cvm-ai-out" hidden><p><strong></strong> <span></span></p><blockquote style="white-space:pre-wrap;margin:0;padding:12px 16px;background:#f6f7f7;border-radius:8px"></blockquote></div></form></section>';
	}

	/** @param array<string,mixed> $c */
	private static function card( array $c, bool $open = false ): void {
		echo '<details class="cvm-ai-card" data-card="' . esc_attr( (string) $c['id'] ) . '"' . ( $open ? ' open' : '' ) . '><summary><strong>' . esc_html( $c['title'] ?: 'Nuova scheda' ) . '</strong>' . ( empty( $c['active'] ) ? ' <span class="cvm-muted">spenta</span>' : '' ) . '</summary><p><label>Titolo<br><input type="text" class="regular-text" maxlength="80" data-f="title" value="' . esc_attr( (string) $c['title'] ) . '"></label></p><p><label>Testo<br><textarea class="large-text" rows="6" maxlength="4000" data-f="body">' . esc_textarea( (string) $c['body'] ) . '</textarea></label></p><p><label><input type="checkbox" data-f="active" ' . checked( ! empty( $c['active'] ), true, false ) . '> Accesa</label> &nbsp; <button type="button" class="button-link" data-card-del>Elimina</button></p></details>';
	}

	/** "7 giorni prima dell'arrivo, alle 11:00" @param array<string,mixed> $t */
	private static function when( string $k, array $t ): string {
		$fixed = array( 'booked' => 'Appena arriva la prenotazione', 'completed' => 'Appena l\'ospite finisce il check-in', 'accepted' => 'Appena accetti i documenti', 'manual' => 'Lo mandi tu dalla conversazione, con "Parti da un modello"' );
		if ( isset( $fixed[ $t['anchor'] ] ) ) {
			return $fixed[ $t['anchor'] ];
		}
		$d = (int) Settings::get( "messages.{$k}_days", $t['days'] );
		$w = 'arrival' === $t['anchor'] ? 'arrivo' : 'partenza';
		$x = 0 === $d ? 'Il giorno dell' . ( 'arrivo' === $w ? '\'' : 'a ' ) . $w : abs( $d ) . ( 1 === abs( $d ) ? ' giorno ' : ' giorni ' ) . ( $d < 0 ? 'prima dell' : 'dopo l' ) . ( 'arrivo' === $w ? '\'' : 'a ' ) . $w;
		return $x . ', alle ' . Settings::get( "messages.{$k}_time", $t['time'] );
	}

	private static function templates(): void {
		$schema = Templates::schema();
		$paths  = array_values( array_diff( array_keys( $schema ), array_keys( Assistant::schema() ) ) );
		$langs  = array( 'it' => 'Italiano', 'en' => 'English', 'de' => 'Deutsch', 'fr' => 'Français', 'es' => 'Español', 'nl' => 'Nederlands' );
		$sample = array();
		foreach ( $langs as $l => $x ) {
			$sample[ $l ] = Templates::sample( $l );
		}
		$notes = array(
			'documents'  => 'Solo se il check-in non è ancora completo.',
			'documents2' => 'Solo se il check-in non è ancora completo.',
			'documents3' => 'Solo se il check-in non è ancora completo.',
			'guide'      => 'Le stesse cose del messaggio che parte quando accetti i documenti: accendilo solo se vuoi ripeterle.',
			'info'       => 'Contiene il codice della cassetta. Se cambi il codice, rimandalo a chi lo ha già ricevuto: Adempimenti, apri la prenotazione, "Rimanda le informazioni".',
			'confirm'    => 'Chi prenota dal tuo sito riceve già l\'email di conferma: a loro non si ripete.',
		);
		Form::open( 'messages', $paths, 'cvm-messages&tab=modelli' );
		$on = (bool) Settings::get( 'messages.auto_enabled', false );
		echo '<section class="cvm-card cvm-section"><h2>Messaggi automatici</h2>' . ( $on ? '' : '<p class="cvm-tpl-off">Ora sono spenti: niente parte a orario. Prepara testi e orari con calma e accendili quando Smoobu e MyVikey non scrivono più. "Check-in completato" e "Istruzioni per il soggiorno" rispondono solo a chi usa il check-in di questo plugin.</p>' );
		Form::table( array( 'messages.auto_enabled', 'messages.quiet_from', 'messages.quiet_to', 'messages.signature' ) );
		echo '<details><summary>Altre opzioni</summary>';
		Form::table( array( 'messages.notify_email', 'messages.guide_url', 'messages.checkin_url', 'messages.retention_months' ) );
		echo '<p class="description">Come arrivare, al posto di {directions}. Vuoto = si usa la guida.</p>';
		Form::table( array_map( static fn( $l ) => "messages.directions_{$l}", array_keys( $langs ) ) );
		echo '</details></section><div class="cvm-tpls" data-sample="' . esc_attr( (string) wp_json_encode( $sample, JSON_UNESCAPED_UNICODE ) ) . '"><h2>Cosa riceve l\'ospite, in ordine</h2>';
		foreach ( Templates::defaults() as $k => $t ) {
			$has  = isset( $schema[ "messages.{$k}_mode" ] );
			$mode = $has ? (string) Settings::get( "messages.{$k}_mode", $schema[ "messages.{$k}_mode" ]['default'] ) : ( 'manual' === $t['anchor'] ? 'off' : 'auto' );
			echo '<details class="cvm-card cvm-tpl" data-tpl="' . esc_attr( $k ) . '"><summary><span class="cvm-tpl-dot is-' . esc_attr( $mode ) . '"></span><span><strong>' . esc_html( $t['label'] ) . '</strong><small>' . esc_html( self::when( $k, $t ) ) . '</small></span><em>' . esc_html( $has ? $schema[ "messages.{$k}_mode" ]['options'][ $mode ] : ( 'manual' === $t['anchor'] ? 'Solo a mano' : 'Sempre attivo' ) ) . '</em></summary><div class="cvm-tpl-in"><div>';
			if ( $has ) {
				echo '<p class="cvm-tpl-row"><label for="' . esc_attr( Form::id( "messages.{$k}_mode" ) ) . '">Invio</label> ';
				Form::control( "messages.{$k}_mode", $schema[ "messages.{$k}_mode" ] );
				echo '</p>';
			}
			if ( isset( $schema[ "messages.{$k}_days" ] ) ) {
				$d = (int) Settings::get( "messages.{$k}_days", $t['days'] );
				$w = 'arrival' === $t['anchor'] ? 'l\'arrivo' : 'la partenza';
				echo '<p class="cvm-tpl-row" data-days><span>Quando</span> <input type="number" class="small-text" min="0" max="60" value="' . (int) abs( $d ) . '" aria-label="Giorni"> <select aria-label="Prima o dopo"><option value="-1">giorni prima del' . esc_html( $w ) . '</option><option value="1" ' . selected( $d > 0, true, false ) . '>giorni dopo ' . esc_html( $w ) . '</option></select> alle ';
				Form::control( "messages.{$k}_time", $schema[ "messages.{$k}_time" ] );
				echo '<input type="hidden" name="' . esc_attr( Form::name( "messages.{$k}_days" ) ) . '" value="' . (int) $d . '"></p><p class="description">0 = il giorno stesso.</p>';
			}
			if ( isset( $notes[ $k ] ) ) {
				echo '<p class="description">' . esc_html( $notes[ $k ] ) . '</p>';
			}
			echo '<div class="cvm-tpl-langs" role="tablist">';
			foreach ( $langs as $l => $x ) {
				echo '<button type="button" role="tab" data-l="' . esc_attr( $l ) . '" aria-selected="' . ( 'it' === $l ? 'true' : 'false' ) . '">' . esc_html( $x ) . '</button>';
			}
			echo '</div>';
			foreach ( $langs as $l => $x ) {
				$def = $schema[ "messages.{$k}_{$l}" ];
				echo '<textarea rows="14" data-l="' . esc_attr( $l ) . '" data-default="' . esc_attr( (string) $def['default'] ) . '" name="' . esc_attr( Form::name( "messages.{$k}_{$l}" ) ) . '" aria-label="' . esc_attr( $t['label'] . ', ' . $x ) . '"' . ( 'it' === $l ? '' : ' hidden' ) . '>' . esc_textarea( (string) Settings::get( "messages.{$k}_{$l}", $def['default'] ) ) . '</textarea>';
			}
			echo '<p class="cvm-tpl-vars"><span>Inserisci:</span> ';
			foreach ( array( 'name' => 'nome', 'property' => 'casa', 'arrival' => 'arrivo', 'departure' => 'partenza', 'countdown' => 'tra quanto', 'nights' => 'notti', 'guests' => 'ospiti', 'checkin_time' => 'ora check-in', 'checkout_time' => 'ora check-out', 'address' => 'indirizzo', 'directions' => 'come arrivare', 'phone' => 'telefono', 'host' => 'firma', 'checkin_link' => 'link check-in', 'guide_link' => 'link guida', 'lockbox_code' => 'codice cassetta', 'wifi_name' => 'rete Wi-Fi', 'wifi_password' => 'password Wi-Fi', 'code_from' => 'codice visibile dal' ) as $v => $lab ) {
				echo '<button type="button" data-var="{' . esc_attr( $v ) . '}">' . esc_html( $lab ) . '</button>';
			}
			echo '</p></div><div class="cvm-tpl-view"><div class="cvm-tpl-phone"><b>' . esc_html( (string) Settings::get( 'property.name', 'Casa Volterra' ) ) . '</b><div class="cvm-tpl-bubble"></div></div><p><button type="button" class="button" data-tpl-test>Mandami una prova per email</button> <button type="button" class="button-link" data-tpl-reset>Torna al testo di partenza</button></p><p class="cvm-result" aria-live="polite"></p></div></div></details>';
		}
		echo '</div><p class="description">Sui portali il messaggio arriva come testo semplice, con questi a capo ed emoji. Per email ha la testata e i pulsanti. Se manca un dato, per esempio il link, il messaggio non parte da solo e resta in "Da inviare".</p>';
		Form::close( 'Salva i messaggi automatici' );
	}
}
