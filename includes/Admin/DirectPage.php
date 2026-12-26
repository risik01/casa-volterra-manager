<?php
namespace CVM\Admin;

use CVM\Direct\Availability;
use CVM\Direct\Frontend;
use CVM\Direct\Guard;
use CVM\Direct\Mailer;
use CVM\Direct\Quote;
use CVM\Direct\Rest as DirectRest;
use CVM\Direct\Stripe;
use CVM\Direct\Texts;
use CVM\Installer;
use CVM\Log;
use CVM\Modules;
use CVM\Secrets;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Casa Volterra → Prenotazione diretta: regole e prezzi, pagamento, extra e codici,
 * aspetto, testi, email, condizioni, codice da incorporare.
 */
final class DirectPage {

	public const TABS = array(
		'regole'     => 'Regole e prezzi',
		'pagamento'  => 'Pagamento',
		'extra'      => 'Extra e codici sconto',
		'aspetto'    => 'Aspetto',
		'testi'      => 'Testi',
		'email'      => 'Email',
		'condizioni' => 'Condizioni e campi',
		'incorpora'  => 'Incorpora nel sito',
	);

	private const STRIPE_KEYS = array(
		'stripe_test_secret'  => array( 'Chiave segreta di test', '/^(sk|rk)_test_[A-Za-z0-9]+$/', 'sk_test_…' ),
		'stripe_test_webhook' => array( 'Segreto del webhook di test', '/^whsec_[A-Za-z0-9]+$/', 'whsec_…' ),
		'stripe_live_secret'  => array( 'Chiave segreta reale', '/^(sk|rk)_live_[A-Za-z0-9]+$/', 'sk_live_…' ),
		'stripe_live_webhook' => array( 'Segreto del webhook reale', '/^whsec_[A-Za-z0-9]+$/', 'whsec_…' ),
	);

	public static function init(): void {
		add_action( 'admin_post_cvm_save_stripe', array( self::class, 'save_stripe' ) );
	}

	private static function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'regole'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( self::TABS[ $tab ] ) ? $tab : 'regole';
	}

	private static function url( string $tab ): string {
		return admin_url( 'admin.php?page=cvm-direct&tab=' . $tab );
	}

	public static function render(): void {
		$tab = self::tab();
		echo '<div class="wrap cvm-wrap"><div class="cvm-head"><h1 class="cvm-title">Prenotazione diretta</h1><span class="cvm-subtitle">Il motore di prenotazione del sito, senza commissioni</span></div><hr class="wp-header-end">';
		Admin::sim_banner();
		self::status_strip();
		echo '<nav class="nav-tab-wrapper cvm-navtabs">';
		foreach ( self::TABS as $k => $label ) {
			echo '<a href="' . esc_url( self::url( $k ) ) . '" class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		$redirect = 'cvm-direct&tab=' . $tab;
		switch ( $tab ) {
			case 'pagamento':
				self::payment_tab( $redirect );
				break;
			case 'extra':
				self::section( 'Servizi extra', 'L\'ospite li sceglie nel modulo; il prezzo entra nel totale e nel pagamento.', array( 'direct.extras' ), $redirect, 'extras' );
				self::section( 'Codici sconto', '', array( 'direct.promos' ), $redirect, 'promos' );
				break;
			case 'aspetto':
				self::appearance_tab( $redirect );
				break;
			case 'testi':
				self::texts_tab( $redirect );
				break;
			case 'email':
				self::email_tab( $redirect );
				break;
			case 'condizioni':
				self::section( 'Cancellazione', 'Valgono per il rimborso che ti propongo quando cancelli e, se lo permetti, per la cancellazione fatta dall\'ospite.', array( 'direct.free_cancel_days', 'direct.late_refund_pct', 'direct.guest_can_cancel' ), $redirect, 'cancel' );
				self::section( 'Pagine', 'Condizioni e privacy compaiono accanto alla casella da spuntare prima di pagare.', array( 'direct.house_rules', 'direct.terms_url', 'direct.privacy_url', 'direct.booking_page', 'direct.manage_page' ), $redirect, 'pages' );
				echo '<section class="cvm-card cvm-section"><h2>Bozze da controllare</h2><p>Crea le pagine già scritte con i dati delle impostazioni. Restano bozze: le controlli, le pubblichi e poi le scegli qui sopra. Se cambi le impostazioni premi di nuovo: la bozza si aggiorna, a meno che tu non l\'abbia modificata.</p><div class="cvm-actions"><button type="button" class="button" data-cvm-post="direct/legal-privacy">Crea bozza privacy</button> <button type="button" class="button" data-cvm-post="direct/legal-terms">Crea bozza condizioni</button> <button type="button" class="button button-primary" data-cvm-post="direct/legal-privacy-publish">Pubblica la privacy</button> <button type="button" class="button button-primary" data-cvm-post="direct/legal-terms-publish">Pubblica le condizioni</button></div><div class="cvm-result" aria-live="polite"></div></section>';
				self::section( 'Campi del modulo', 'Nome, cognome ed email sono sempre obbligatori.', array( 'direct.ask_phone', 'direct.ask_country', 'direct.ask_arrival_time', 'direct.ask_notes', 'direct.ask_invoice' ), $redirect, 'fields' );
				break;
			case 'incorpora':
				self::embed_tab( $redirect );
				break;
			default:
				self::section( 'Prezzi', 'Quanto paga chi prenota sul tuo sito. Si parte dal prezzo di ogni notte del calendario.', array( 'direct.discount_pct', 'direct.weekly_discount_pct', 'direct.monthly_discount_pct', 'direct.cleaning_fee', 'direct.extra_guest_from', 'direct.extra_guest_unit', 'direct.extra_guest_fee', 'direct.child_free_age', 'direct.cost_bed', 'direct.cost_towels', 'direct.fallback_price' ), $redirect, 'prices' );
				self::guard( $redirect );
				\CVM\Pricing\GuestExtra::box();
				self::example();
				self::section( 'Soggiorno', 'Il soggiorno minimo di ogni giorno arriva da Beds24 e dal calendario; qui c\'è quello di riserva.', array( 'direct.min_nights_default', 'direct.max_nights', 'direct.min_advance_days', 'direct.same_day_cutoff', 'direct.max_advance_days', 'direct.arrival_days', 'direct.departure_days' ), $redirect, 'stay' );
				self::section( 'Ospiti', 'Il numero massimo di ospiti si imposta in Impostazioni → Struttura (ora: ' . (int) Settings::get( 'property.max_guests', 4 ) . ').', array( 'direct.allow_children', 'direct.allow_infants', 'direct.infants_count', 'direct.allow_pets', 'direct.pet_fee' ), $redirect, 'guests' );
		}
		echo '<p class="cvm-version">Casa Volterra Manager ' . esc_html( CVM_VERSION ) . '</p></div>';
	}

	/**
	 * @param string[] $paths
	 */
	private static function section( string $title, string $lead, array $paths, string $redirect, string $id ): void {
		echo '<section class="cvm-card cvm-section" id="' . esc_attr( $id ) . '"><h2>' . esc_html( $title ) . '</h2>';
		if ( '' !== $lead ) {
			echo '<p class="cvm-lead">' . esc_html( $lead ) . '</p>';
		}
		Form::open( 'direct-' . $id, $paths, $redirect );
		if ( 1 === count( $paths ) && in_array( Settings::schema()[ $paths[0] ]['type'], array( 'extras', 'promos' ), true ) ) {
			Form::control( $paths[0], Settings::schema()[ $paths[0] ] );
		} else {
			Form::table( $paths );
		}
		Form::close();
		echo '</section>';
	}

	/** Il sito costa meno dei portali? */
	private static function guard( string $redirect ): void {
		$c  = Guard::check();
		$ch = Settings::channels();
		echo '<section class="cvm-card cvm-section" id="confronto"><h2>Sito o portali: chi costa meno?</h2>';
		if ( ! $c['checked'] ) {
			echo '<p>Nessun soggiorno libero da confrontare.</p>';
		} elseif ( $c['bad'] ) {
			echo '<p class="cvm-tpl-off"><strong>Attenzione:</strong> in ' . (int) $c['bad'] . ' preventivi su ' . (int) $c['checked'] . ' il sito non è il più economico. Accendi la garanzia qui sotto.</p>';
		} else {
			echo '<p><strong>✓ Il sito costa meno in tutti i ' . (int) $c['checked'] . ' preventivi controllati</strong>, pulizie e supplementi compresi.' . ( $c['helped'] ? ' In ' . (int) $c['helped'] . ' casi è servito lo sconto automatico.' : '' ) . '</p>';
		}
		if ( $c['checked'] ) {
			$cols = array_keys( $c['rows'][0]['portals'] );
			echo '<details' . ( $c['bad'] ? ' open' : '' ) . '><summary>Vedi il confronto, data per data</summary><div class="cvm-table-scroll"><table class="widefat striped"><thead><tr><th>Arrivo</th><th>Notti</th><th>Ospiti</th><th>Sito</th>';
			foreach ( $cols as $k ) {
				echo '<th>' . esc_html( $ch[ $k ]['label'] ?? $k ) . '</th>';
			}
			echo '<th>Risparmio minimo</th></tr></thead><tbody>';
			foreach ( $c['rows'] as $r ) {
				echo '<tr><td>' . esc_html( Util::format_date_it( $r['from'] ) ) . '</td><td>' . (int) $r['nights'] . '</td><td>' . (int) $r['guests'] . '</td><td><strong>' . esc_html( Util::money( $r['site'] ) ) . '</strong>' . ( $r['off'] > 0 ? '<br><small>sconto automatico ' . esc_html( Util::money( $r['off'] ) ) . '</small>' : '' ) . '</td>';
				foreach ( $cols as $k ) {
					echo '<td>' . esc_html( Util::money( $r['portals'][ $k ] ) ) . '</td>';
				}
				$d = min( $r['portals'] ) - $r['site'];
				echo '<td>' . ( $d > 0 ? '✓ ' : '✗ ' ) . esc_html( Util::money( $d ) ) . '</td></tr>';
			}
			echo '</tbody></table></div></details>';
		}
		$paths = array_keys( Guard::schema() );
		Form::open( 'direct-guard', $paths, $redirect );
		Form::table( array( 'direct.guard', 'direct.guard_margin' ) );
		echo '<details><summary>Regole dei portali usate nel confronto</summary><p>Copiale da come sono impostate su ogni portale. Se le cambi là, cambiale anche qui.</p>';
		foreach ( Guard::CHANNELS as $k ) {
			echo '<h3>' . esc_html( $ch[ $k ]['label'] ?? $k ) . '</h3>';
			Form::table( array_values( array_filter( $paths, static fn( $p ) => str_starts_with( $p, "guard.{$k}_" ) ) ) );
		}
		echo '</details>';
		Form::close();
		echo '</section>';
	}

	/** Primo soggiorno libero di 3 notti a partire da un giorno. */
	private static function free_stay( string $from ): string {
		for ( $i = 0; $i < 60; $i++ ) {
			$d = Util::add_days( $from, $i );
			if ( ! Availability::check( $d, Util::add_days( $d, 3 ) )['errors'] ) {
				return $d;
			}
		}
		return '';
	}

	/** Preventivi veri, con le date libere e i prezzi del calendario. */
	private static function example(): void {
		$max  = max( 1, (int) Settings::get( 'property.max_guests', 4 ) );
		$t    = Util::today();
		$july = substr( $t, 0, 4 ) . '-07-10';
		$july = $july <= $t ? Util::add_days( $july, 365 ) : $july;
		$when = array_values( array_unique( array_filter( array( self::free_stay( Util::add_days( $t, 1 ) ), self::free_stay( $july ) ) ) ) );
		if ( ! $when ) {
			return;
		}
		echo '<section class="cvm-card cvm-section" id="esempio"><h2>Quanto paga davvero l\'ospite</h2><p class="cvm-lead">Preventivi veri di 3 notti: prime date libere, prezzi del calendario e valori salvati qui sopra. La tassa di soggiorno è a parte.</p>';
		foreach ( $when as $d ) {
			$q = array();
			for ( $g = min( 2, $max ); $g <= $max; $g++ ) {
				$q[ $g ] = Quote::calculate( Quote::input( array( 'arrival' => $d, 'departure' => Util::add_days( $d, 3 ), 'adults' => $g ) ), 'it' );
			}
			$rows = array();
			foreach ( $q as $x ) {
				foreach ( $x['lines'] as $l ) {
					$rows[ $l['key'] ] = 'accommodation' === $l['key'] ? '3 notti, già scontate' : $l['label'];
				}
			}
			echo '<h3>' . esc_html( ucfirst( wp_date( 'D j F Y', (int) strtotime( $d . ' 12:00 UTC' ) ) ) . ', 3 notti' ) . '</h3><table class="widefat striped" style="max-width:620px"><thead><tr><th></th>';
			foreach ( $q as $g => $x ) {
				echo '<th>' . esc_html( 1 === $g ? '1 ospite' : $g . ' ospiti' ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $key => $label ) {
				echo '<tr><td>' . esc_html( $label ) . '</td>';
				foreach ( $q as $x ) {
					$v = array_sum( array_column( array_filter( $x['lines'], static fn( $l ) => $l['key'] === $key ), 'amount' ) );
					echo '<td>' . ( $v ? esc_html( ( $v < 0 ? '−' : '' ) . Util::money( abs( $v ) ) ) : '—' ) . '</td>';
				}
				echo '</tr>';
			}
			foreach ( array( 'Totale' => 1, 'In media a notte' => 3 ) as $label => $n ) {
				echo '<tr><td><strong>' . esc_html( $label ) . '</strong></td>';
				foreach ( $q as $x ) {
					echo '<td><strong>' . esc_html( Util::money( $x['total'] / $n ) ) . '</strong></td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '</section>';
	}

	private static function status_strip(): void {
		$items = array();
		$items[] = Stripe::is_configured() ? array( 'ok', 'Stripe collegato (' . ( 'live' === Stripe::mode() ? 'reale' : 'test' ) . ')' ) : array( 'err', 'Stripe da collegare' );
		$items[] = '' !== Stripe::webhook_secret() ? array( 'ok', 'Webhook Stripe impostato' ) : array( 'info', 'Webhook Stripe da impostare' );
		$items[] = Modules::enabled( 'beds24' ) ? array( 'ok', 'Date bloccate sui portali via Beds24' ) : array( 'err', 'Beds24 spento' );
		$items[] = (int) Settings::get( 'direct.booking_page', 0 ) ? array( 'ok', 'Pagina di prenotazione scelta' ) : array( 'info', 'Pagina di prenotazione da scegliere' );
		echo '<div class="cvm-strip">';
		foreach ( $items as [ $type, $label ] ) {
			echo '<span class="cvm-pill cvm-pill-' . esc_attr( $type ) . '">' . esc_html( $label ) . '</span>';
		}
		echo '</div>';
	}

	/* ---------- Pagamento ---------- */

	private static function payment_tab( string $redirect ): void {
		echo '<section class="cvm-card cvm-section" id="stripe"><h2>Stripe</h2>';
		echo '<p class="cvm-lead">L\'ospite paga su una pagina sicura di Stripe (carte, Apple Pay, Google Pay e gli altri metodi che attivi su Stripe). I soldi vanno sul tuo conto Stripe e da lì in banca. Le carte non passano mai dal sito.</p>';
		$paths = array( 'direct.stripe_mode' );
		Form::open( 'direct-stripe-mode', $paths, $redirect );
		Form::table( $paths );
		Form::close( 'Salva modalità' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-form"><input type="hidden" name="action" value="cvm_save_stripe">';
		wp_nonce_field( 'cvm_save_stripe' );
		echo '<table class="form-table"><tbody>';
		foreach ( self::STRIPE_KEYS as $key => [ $label, $pattern, $ph ] ) {
			$masked = Secrets::masked( $key );
			echo '<tr><th scope="row"><label for="cvm-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			echo '<input type="password" class="regular-text code" id="cvm-' . esc_attr( $key ) . '" name="cvm_secret_' . esc_attr( $key ) . '" autocomplete="off" placeholder="' . esc_attr( '' !== $masked ? $masked . ' (salvata)' : $ph ) . '">';
			if ( '' !== $masked ) {
				echo ' <label class="cvm-check"><input type="checkbox" name="cvm_clear_' . esc_attr( $key ) . '" value="1"> Rimuovi</label>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">Le chiavi si trovano su Stripe in <em>Sviluppatori → Chiavi API</em>. Puoi usare una chiave limitata (rk_…) con permessi di scrittura su Checkout Sessions, PaymentIntents, Refunds e Customers. Lascia vuoto per non cambiare.</p>';
		echo '<p class="submit"><button class="button button-primary">Salva chiavi</button></p></form>';
		echo '<div class="cvm-actions"><button type="button" class="button" data-cvm-post="direct/test-stripe">Prova la chiave</button></div><div class="cvm-result" aria-live="polite"></div>';

		echo '<div class="cvm-sub"><h3>Conferma automatica dei pagamenti</h3><p>Stripe avvisa il sito appena un pagamento riesce, anche se l\'ospite chiude la pagina.</p><div class="cvm-actions"><button type="button" class="button button-primary" data-cvm-post="direct/stripe-webhook">Attiva</button></div><div class="cvm-result" aria-live="polite"></div><p>' . ( '' !== \CVM\Direct\Stripe::webhook_secret() ? '✓ Attiva.' : 'Non ancora attiva.' ) . '</p></div>';
		echo '<div class="cvm-sub"><h3>Webhook a mano</h3><p>Su Stripe apri <em>Sviluppatori → Webhook → Aggiungi endpoint</em>, incolla questo indirizzo e scegli gli eventi qui sotto. Poi copia qui sopra il "segreto di firma" (whsec_…). Fallo sia in modalità test sia in quella reale.</p>';
		$url = DirectRest::webhook_url();
		echo '<div class="cvm-copy"><input type="text" readonly class="large-text code" id="cvm-stripe-webhook" value="' . esc_attr( $url ) . '"><button type="button" class="button" data-cvm-copy="#cvm-stripe-webhook">Copia</button></div>';
		echo '<p><code>checkout.session.completed</code> <code>checkout.session.expired</code> <code>checkout.session.async_payment_succeeded</code> <code>checkout.session.async_payment_failed</code> <code>payment_intent.succeeded</code> <code>payment_intent.payment_failed</code> <code>payment_intent.canceled</code> <code>charge.refunded</code></p>';
		$seen = (int) get_option( 'cvm_stripe_webhook_seen', 0 );
		echo $seen ? '<p class="cvm-ok">Ultimo webhook ricevuto: ' . esc_html( wp_date( 'j M Y, H:i', $seen ) ) . '</p>' : '<p class="description">Nessun webhook ricevuto finora. Senza webhook la prenotazione si conferma comunque quando l\'ospite torna sul sito dopo il pagamento, o al controllo successivo (ogni 5 minuti).</p>';
		echo '</div></section>';

		self::section( 'Acconto e saldo', 'Con l\'acconto, la carta resta salvata su Stripe e il saldo si addebita da solo il giorno indicato. Se l\'addebito non riesce, l\'ospite riceve un\'email con il link per pagare e tu un avviso.', array( 'direct.payment_mode', 'direct.deposit_pct', 'direct.balance_days', 'direct.hold_minutes', 'direct.statement_suffix' ), $redirect, 'schedule' );
		self::section( 'Cauzione', '', array( 'direct.security_enabled', 'direct.security_amount', 'direct.security_release_days' ), $redirect, 'security' );
	}

	public static function save_stripe(): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non hai i permessi per questa operazione.', 403 );
		}
		check_admin_referer( 'cvm_save_stripe' );
		$changed = 0;
		$errors  = array();
		foreach ( self::STRIPE_KEYS as $key => [ $label, $pattern ] ) {
			if ( ! empty( $_POST[ 'cvm_clear_' . $key ] ) ) {
				Secrets::set( $key, '' );
				++$changed;
				continue;
			}
			$value = isset( $_POST[ 'cvm_secret_' . $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ 'cvm_secret_' . $key ] ) ) ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( ! preg_match( $pattern, $value ) ) {
				$errors[] = $label . ': formato non valido.';
				continue;
			}
			Secrets::set( $key, $value );
			++$changed;
		}
		Log::info( 'admin', 'Chiavi Stripe aggiornate', array( 'changed' => $changed ) );
		Admin::flash( $changed ? 'Chiavi Stripe aggiornate.' : ( $errors ? 'Nessuna chiave salvata.' : 'Nessuna chiave modificata.' ), $errors ? 'warning' : ( $changed ? 'success' : 'info' ), $errors );
		wp_safe_redirect( self::url( 'pagamento' ) );
		exit;
	}

	/* ---------- Aspetto ---------- */

	private static function appearance_tab( string $redirect ): void {
		echo '<div class="cvm-direct-split"><div>';
		self::section( 'Aspetto del modulo', 'Le modifiche si vedono nell\'anteprima dopo il salvataggio.', array( 'direct.color_primary', 'direct.color_bg', 'direct.color_text', 'direct.radius', 'direct.font', 'direct.layout', 'direct.theme', 'direct.months', 'direct.show_prices', 'direct.default_lang' ), $redirect, 'look' );
		self::section( 'CSS personalizzato', '', array( 'direct.custom_css' ), $redirect, 'css' );
		echo '</div><div><section class="cvm-card cvm-section cvm-preview"><h2>Anteprima</h2>';
		echo '<iframe title="Anteprima del modulo" src="' . esc_url( Frontend::embed_url( 'booking', array( 'cvm_preview' => time() ) ) ) . '" class="cvm-preview-frame" loading="lazy"></iframe>';
		echo '<p class="description">È la versione da incorporare; sulla pagina del sito prende anche il carattere del tema.</p></section></div></div>';
	}

	/* ---------- Testi ---------- */

	private static function texts_tab( string $redirect ): void {
		$defaults = Texts::defaults();
		$custom   = (array) Settings::get( 'direct.texts', array() );
		$langs    = Texts::languages();
		echo '<section class="cvm-card cvm-section"><h2>Testi per l\'ospite</h2><p class="cvm-lead">Ogni testo ha una versione italiana e una inglese. Lascia un campo uguale al predefinito (o vuoto) per usare quello del plugin. Le parole tra graffe, come {amount} o {date}, vengono sostituite: lasciale.</p>';
		Form::open( 'direct-texts', array( 'direct.texts' ), $redirect );
		foreach ( Texts::groups() as $gid => $group ) {
			echo '<details class="cvm-sub" ' . ( 'widget' === $gid ? 'open' : '' ) . '><summary>' . esc_html( $group['label'] ) . ' <span class="description">(' . count( $group['keys'] ) . ')</span></summary>';
			echo '<table class="widefat cvm-table cvm-texts"><thead><tr><th>Chiave</th>';
			foreach ( $langs as $label ) {
				echo '<th>' . esc_html( $label ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $group['keys'] as $key ) {
				echo '<tr><td><code>' . esc_html( $key ) . '</code></td>';
				foreach ( array_keys( $langs ) as $lang ) {
					$value = (string) ( $custom[ $lang ][ $key ] ?? $defaults[ $lang ][ $key ] ?? '' );
					$name  = Form::name( 'direct.texts' ) . '[' . $lang . '][' . $key . ']';
					$mod   = isset( $custom[ $lang ][ $key ] ) ? ' cvm-text-custom' : '';
					if ( Texts::is_multiline( $key ) ) {
						echo '<td><textarea class="large-text' . esc_attr( $mod ) . '" rows="3" name="' . esc_attr( $name ) . '">' . esc_textarea( $value ) . '</textarea></td>';
					} else {
						echo '<td><input type="text" class="large-text' . esc_attr( $mod ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"></td>';
					}
				}
				echo '</tr>';
			}
			echo '</tbody></table></details>';
		}
		Form::close( 'Salva testi' );
		echo '<p class="description">I campi con il bordo colorato sono stati personalizzati. Per tornare al testo originale svuota il campo e salva.</p></section>';
	}

	/* ---------- Email ---------- */

	private static function email_tab( string $redirect ): void {
		self::section( 'Mittente e avvisi', 'Le email partono con la funzione email di WordPress: per farle arrivare bene (e non nello spam) usa un plugin SMTP e un indirizzo del tuo dominio. Le risposte degli ospiti vanno all\'email impostata in Impostazioni → Struttura.', array( 'direct.email_from_name', 'direct.email_from', 'direct.email_admin', 'direct.email_admin_enabled', 'property.email', 'property.phone' ), $redirect, 'mail' );
		echo '<section class="cvm-card cvm-section"><h2>Prova le email all\'ospite</h2><p>Ricevi tu, con dati finti, l\'email scelta. I testi si cambiano nella scheda Testi.</p>';
		echo '<div class="cvm-row"><select id="cvm-mail-template">';
		$labels = array(
			'confirm'        => 'Conferma della prenotazione',
			'balance_paid'   => 'Saldo ricevuto',
			'balance_failed' => 'Saldo non riuscito',
			'cancel'         => 'Cancellazione',
		);
		foreach ( Mailer::TEMPLATES as $tpl ) {
			echo '<option value="' . esc_attr( $tpl ) . '">' . esc_html( $labels[ $tpl ] ?? $tpl ) . '</option>';
		}
		echo '</select><select id="cvm-mail-lang"><option value="it">Italiano</option><option value="en">English</option></select>';
		echo '<button type="button" class="button" data-cvm-post="direct/test-email" data-input="#cvm-mail-template:template,#cvm-mail-lang:lang">Invia la prova a me</button></div><div class="cvm-result" aria-live="polite"></div></section>';
	}

	/* ---------- Incorpora ---------- */

	private static function embed_tab( string $redirect ): void {
		echo '<section class="cvm-card cvm-section"><h2>Nelle pagine di questo sito</h2>';
		echo '<p class="cvm-lead">Il modo più semplice: nell\'editor aggiungi il blocco <strong>Prenotazione Casa Volterra</strong>, oppure incolla uno shortcode.</p>';
		echo '<table class="widefat cvm-table"><thead><tr><th>Shortcode</th><th>Cosa mostra</th></tr></thead><tbody>';
		$codes = array(
			'[cvm_booking]'        => 'Il modulo completo: calendario, ospiti, extra, riepilogo, dati e pagamento. Opzioni: lang="en", months="1", layout="vertical", title="no".',
			'[cvm_calendar]'       => 'Solo il calendario della disponibilità, con il pulsante per prenotare le date scelte.',
			'[cvm_search]'         => 'Una barra compatta con date e ospiti, da mettere in home page: porta alla pagina di prenotazione.',
			'[cvm_booking_manage]' => 'La pagina "La tua prenotazione" che l\'ospite apre dall\'email (sceglila in Condizioni e campi).',
		);
		foreach ( $codes as $code => $desc ) {
			$id = 'cvm-sc-' . md5( $code );
			echo '<tr><td><div class="cvm-copy"><input type="text" readonly class="code" id="' . esc_attr( $id ) . '" value="' . esc_attr( $code ) . '"><button type="button" class="button" data-cvm-copy="#' . esc_attr( $id ) . '">Copia</button></div></td><td>' . esc_html( $desc ) . '</td></tr>';
		}
		echo '</tbody></table></section>';

		echo '<section class="cvm-card cvm-section" id="iframe"><h2>Su un altro sito (iframe)</h2>';
		echo '<p class="cvm-lead">Per mettere il modulo su un sito diverso (per esempio una landing page). Prima aggiungi quel dominio qui sotto, altrimenti il browser non lo mostra.</p>';
		self::section_inline( array( 'direct.embed_domains' ), $redirect );
		echo '<div class="cvm-embed-gen" data-base="' . esc_attr( home_url( '/' ) ) . '" data-origin="' . esc_attr( untrailingslashit( home_url() ) ) . '">';
		echo '<div class="cvm-row"><label>Cosa <select data-gen="cvm_embed"><option value="booking">Modulo completo</option><option value="calendar">Calendario</option><option value="search">Ricerca</option></select></label>';
		echo '<label>Lingua <select data-gen="lang"><option value="">Automatica</option><option value="it">Italiano</option><option value="en">English</option></select></label>';
		echo '<label>Mesi <select data-gen="months"><option value="">Predefinito</option><option>1</option><option>2</option><option>3</option></select></label>';
		echo '<label>Disposizione <select data-gen="layout"><option value="">Predefinita</option><option value="horizontal">Orizzontale</option><option value="vertical">In colonna</option><option value="compact">Compatta</option></select></label>';
		echo '<label>Titolo <select data-gen="title"><option value="">Sì</option><option value="no">No</option></select></label></div>';
		echo '<p><textarea readonly class="large-text code" rows="7" id="cvm-embed-code"></textarea></p>';
		echo '<p><button type="button" class="button" data-cvm-copy="#cvm-embed-code">Copia il codice</button> <a class="button" id="cvm-embed-open" target="_blank" rel="noopener" href="#">Apri in una scheda</a></p>';
		echo '<p class="description">Il codice adatta da solo l\'altezza dell\'iframe al contenuto. Il pagamento si apre sempre a pagina intera, perché Stripe non funziona dentro un iframe.</p>';
		echo '</div></section>';
	}

	/**
	 * @param string[] $paths
	 */
	private static function section_inline( array $paths, string $redirect ): void {
		Form::open( 'direct-embed', $paths, $redirect );
		Form::table( $paths );
		Form::close();
	}
}
