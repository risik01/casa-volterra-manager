<?php
namespace CVM\Guests;

use CVM\Direct\Mailer;
use CVM\Guide\Page as GuidePage;
use CVM\Guide\Service as Guide;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/** Pagina pubblica: iscriversi alle offerte, confermare dall'email, cancellarsi. */
final class Page {

	private const T = array(
		'title'   => array( 'Offerte per chi torna', 'Offers for returning guests', 'Angebote für Stammgäste', 'Offres pour nos hôtes fidèles', 'Ofertas para quienes vuelven', 'Aanbiedingen voor terugkerende gasten' ),
		'intro'   => array( 'Poche email l\'anno, con sconti per prenotare direttamente da noi. Ti cancelli quando vuoi.', 'A few emails a year, with discounts for booking directly with us. Unsubscribe whenever you like.', 'Wenige E-Mails im Jahr mit Rabatten für Direktbuchungen. Abmeldung jederzeit möglich.', 'Quelques e-mails par an, avec des remises pour réserver directement chez nous. Désinscription à tout moment.', 'Pocos correos al año, con descuentos por reservar directamente. Puedes darte de baja cuando quieras.', 'Een paar e-mails per jaar met korting als je direct bij ons boekt. Afmelden kan altijd.' ),
		'name'    => array( 'Nome', 'Name', 'Name', 'Nom', 'Nombre', 'Naam' ),
		'email'   => array( 'Email', 'Email', 'E-Mail', 'E-mail', 'Correo', 'E-mail' ),
		'agree'   => array( 'Sì, voglio ricevere le offerte di {p} per email.', 'Yes, I would like to receive offers from {p} by email.', 'Ja, ich möchte Angebote von {p} per E-Mail erhalten.', 'Oui, je souhaite recevoir les offres de {p} par e-mail.', 'Sí, quiero recibir las ofertas de {p} por correo.', 'Ja, ik wil aanbiedingen van {p} per e-mail ontvangen.' ),
		'promo'   => array( 'Sì, voglio ricevere per email promozioni riservate esclusivamente a me. I miei dati non saranno mai ceduti a terzi e posso cancellarmi quando voglio.', 'Yes, I would like to receive by email promotions reserved exclusively for me. My data will never be passed on to third parties and I can unsubscribe at any time.', 'Ja, ich möchte per E-Mail Angebote erhalten, die nur für mich bestimmt sind. Meine Daten werden niemals an Dritte weitergegeben und ich kann mich jederzeit abmelden.', 'Oui, je souhaite recevoir par e-mail des promotions qui me sont exclusivement réservées. Mes données ne seront jamais cédées à des tiers et je peux me désinscrire à tout moment.', 'Sí, quiero recibir por correo promociones reservadas exclusivamente para mí. Mis datos nunca se cederán a terceros y puedo darme de baja cuando quiera.', 'Ja, ik wil per e-mail aanbiedingen ontvangen die uitsluitend voor mij zijn. Mijn gegevens worden nooit aan derden doorgegeven en ik kan me altijd afmelden.' ),
		'mail'    => array( 'La tua email', 'Your email', 'Ihre E-Mail', 'Votre e-mail', 'Tu correo', 'Je e-mailadres' ),
		'why'     => array( 'Per le comunicazioni sul tuo soggiorno.', 'For messages about your stay.', 'Für Mitteilungen zu Ihrem Aufenthalt.', 'Pour les communications sur votre séjour.', 'Para las comunicaciones sobre tu estancia.', 'Voor berichten over je verblijf.' ),
		'go'      => array( 'Iscrivimi', 'Sign me up', 'Anmelden', 'M\'inscrire', 'Apuntarme', 'Aanmelden' ),
		'sent'    => array( 'Ti abbiamo mandato un\'email: premi il pulsante per confermare.', 'We have sent you an email: press the button to confirm.', 'Wir haben Ihnen eine E-Mail gesendet: Bitte bestätigen Sie dort.', 'Nous vous avons envoyé un e-mail : appuyez sur le bouton pour confirmer.', 'Te hemos enviado un correo: pulsa el botón para confirmar.', 'We hebben je een e-mail gestuurd: druk op de knop om te bevestigen.' ),
		'q_yes'   => array( 'Confermi di voler ricevere le nostre offerte?', 'Do you confirm that you want to receive our offers?', 'Möchten Sie unsere Angebote erhalten?', 'Confirmez-vous vouloir recevoir nos offres ?', '¿Confirmas que quieres recibir nuestras ofertas?', 'Bevestig je dat je onze aanbiedingen wilt ontvangen?' ),
		'b_yes'   => array( 'Sì, confermo', 'Yes, I confirm', 'Ja, bestätigen', 'Oui, je confirme', 'Sí, confirmo', 'Ja, ik bevestig' ),
		'd_yes'   => array( 'Fatto, grazie! Ti scriveremo quando c\'è un\'offerta.', 'Done, thank you! We will write when there is an offer.', 'Fertig, vielen Dank!', 'C\'est fait, merci !', '¡Listo, gracias!', 'Klaar, bedankt!' ),
		'q_no'    => array( 'Vuoi smettere di ricevere le nostre offerte?', 'Do you want to stop receiving our offers?', 'Möchten Sie keine Angebote mehr erhalten?', 'Voulez-vous ne plus recevoir nos offres ?', '¿Quieres dejar de recibir nuestras ofertas?', 'Wil je onze aanbiedingen niet meer ontvangen?' ),
		'b_no'    => array( 'Sì, cancellami', 'Yes, unsubscribe me', 'Ja, abmelden', 'Oui, me désinscrire', 'Sí, darme de baja', 'Ja, meld me af' ),
		'd_no'    => array( 'Fatto: non riceverai più offerte.', 'Done: you will not receive any more offers.', 'Fertig: Sie erhalten keine Angebote mehr.', 'C\'est fait : vous ne recevrez plus d\'offres.', 'Listo: no recibirás más ofertas.', 'Klaar: je ontvangt geen aanbiedingen meer.' ),
		'bad'     => array( 'Controlla email e casella, poi riprova.', 'Please check the email and the box, then try again.', 'Bitte prüfen Sie E-Mail und Häkchen.', 'Vérifiez l\'e-mail et la case, puis réessayez.', 'Revisa el correo y la casilla.', 'Controleer het e-mailadres en het vakje.' ),
		'gone'    => array( 'Questo link non è più valido.', 'This link is no longer valid.', 'Dieser Link ist nicht mehr gültig.', 'Ce lien n\'est plus valable.', 'Este enlace ya no es válido.', 'Deze link is niet meer geldig.' ),
		'm_subj'  => array( 'conferma l\'iscrizione alle offerte', 'confirm your subscription to our offers', 'Anmeldung zu unseren Angeboten bestätigen', 'confirmez votre inscription aux offres', 'confirma tu suscripción a las ofertas', 'bevestig je aanmelding voor aanbiedingen' ),
		'm_body'  => array( "Ciao {n},\n\nhai chiesto di ricevere le offerte di {p}. Per confermare apri questo link:\n\n{u}\n\nSe non sei stato tu, ignora questa email: non ti scriveremo più.", "Hi {n},\n\nyou asked to receive offers from {p}. To confirm, open this link:\n\n{u}\n\nIf it was not you, ignore this email: we will not write again.", "Hallo {n},\n\nSie möchten Angebote von {p} erhalten. Zum Bestätigen öffnen Sie diesen Link:\n\n{u}\n\nFalls Sie das nicht waren, ignorieren Sie diese E-Mail.", "Bonjour {n},\n\nvous avez demandé à recevoir les offres de {p}. Pour confirmer, ouvrez ce lien :\n\n{u}\n\nSi ce n'était pas vous, ignorez cet e-mail.", "Hola {n},\n\nhas pedido recibir las ofertas de {p}. Para confirmar abre este enlace:\n\n{u}\n\nSi no has sido tú, ignora este correo.", "Hallo {n},\n\nje hebt gevraagd om aanbiedingen van {p}. Open deze link om te bevestigen:\n\n{u}\n\nWas jij dit niet? Negeer dan deze e-mail." ),
	);

	public static function t( string $k, string $lang ): string {
		$i = array_search( $lang, array( 'it', 'en', 'de', 'fr', 'es', 'nl' ), true );
		return str_replace( '{p}', (string) Settings::get( 'property.name', 'Casa Volterra' ), self::T[ $k ][ false === $i ? 1 : $i ] );
	}

	public static function url( string $what = 'iscriviti', string $lang = '' ): string {
		return add_query_arg( array( 'cvm_offers' => $what ) + ( '' !== $lang ? array( 'l' => $lang ) : array() ), home_url( '/' ) );
	}

	/** Manda l'email di conferma. Senza quel clic non si riceve nulla: così nessuno può iscrivere un altro. */
	public static function ask( string $email, string $name, string $lang, string $how ): bool {
		global $wpdb;
		$email = Store::real_email( $email );
		if ( '' === $email ) {
			return false;
		}
		Store::put( array( 'email' => $email, 'name' => sanitize_text_field( $name ), 'lang' => $lang, 'source' => 'iscrizione' ) );
		$g = Store::by_email( $email );
		if ( ! $g || 'yes' === $g['consent'] || ( $g['asked_at'] && Util::mysql_to_ts( (string) $g['asked_at'] ) > time() - 10 * MINUTE_IN_SECONDS ) ) {
			return true; // Chi guarda da fuori non deve capire se un indirizzo è già in elenco.
		}
		$wpdb->update( Store::table(), array( 'asked_at' => Util::now_mysql(), 'consent_how' => trim( $g['consent_how'] . "\n" . wp_date( 'Y-m-d H:i' ) . ' chiesto da: ' . $how ) ), array( 'id' => $g['id'] ) );
		$n = trim( (string) strtok( (string) ( '' !== $name ? $name : $g['name'] ), ' ' ) );
		return Mailer::letter( $email, (string) Settings::get( 'property.name', 'Casa Volterra' ) . ': ' . self::t( 'm_subj', $lang ), strtr( self::t( 'm_body', $lang ), array( '{n}' => $n, '{u}' => self::url( 'si.' . $g['token'], $lang ) ) ) );
	}

	private static function slow(): bool {
		$k = 'cvm_rl_offers_' . substr( hash_hmac( 'sha256', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), wp_salt( 'nonce' ) ), 0, 20 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$n = (int) get_transient( $k );
		set_transient( $k, $n + 1, HOUR_IN_SECONDS );
		return $n >= 12;
	}

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( empty( $_GET['cvm_offers'] ) || ! is_string( $_GET['cvm_offers'] ) ) {
			return;
		}
		$what = sanitize_text_field( wp_unslash( $_GET['cvm_offers'] ) );
		$lang = Guide::lang( array(), isset( $_GET['l'] ) && is_string( $_GET['l'] ) ? sanitize_key( wp_unslash( $_GET['l'] ) ) : '', sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '' ) ) );
		$post = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$msg  = '';
		$form = '';
		$e    = static fn( string $k ): string => esc_html( self::t( $k, $lang ) );
		$btn  = static fn( string $k ): string => '<form method="post"><button class="act main">' . $e( $k ) . '</button></form>';
		[ $act, $key ] = array_pad( explode( '.', $what, 2 ), 2, '' );
		if ( 'si' === $act || 'no' === $act ) {
			$g = Store::by_token( $key );
			// Conferma e cancellazione solo premendo il pulsante: i filtri antispam aprono i link da soli.
			if ( ! $g ) {
				$msg = $e( 'gone' );
			} elseif ( $post ) {
				Store::consent( (int) $g['id'], 'si' === $act, 'si' === $act ? 'ha confermato dal link nella sua email' : 'si è cancellato dal link' );
				$msg = $e( 'si' === $act ? 'd_yes' : 'd_no' );
			} else {
				$msg  = $e( 'si' === $act ? 'q_yes' : 'q_no' );
				$form = $btn( 'si' === $act ? 'b_yes' : 'b_no' );
			}
		} else {
			$mail = $post && isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			$name = $post && isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['name'] ) ), 0, 80 ) : '';
			if ( $post && '' === (string) ( $_POST['site'] ?? '' ) && ! empty( $_POST['agree'] ) && ! self::slow() && self::ask( $mail, $name, $lang, 'pagina di iscrizione' ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				$msg = $e( 'sent' );
			} else {
				$priv = (string) Settings::get( 'direct.privacy_url', '' );
				$msg  = $e( 'intro' );
				$form = '<form method="post"><div class="field"><label for="n">' . $e( 'name' ) . '</label><input id="n" name="name" maxlength="80" autocomplete="given-name" value="' . esc_attr( $name ) . '"></div><div class="field"><label for="m">' . $e( 'email' ) . '</label><input id="m" name="email" type="email" required autocomplete="email" value="' . esc_attr( $mail ) . '"></div><input name="site" class="sr" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-9999px"><div class="check"><input type="checkbox" id="a" name="agree" value="1" required><label for="a">' . $e( 'agree' ) . '</label></div>' . ( '' !== $priv ? '<p class="small"><a href="' . esc_url( $priv ) . '">Privacy</a></p>' : '' ) . ( $post ? '<p class="err" role="alert">' . $e( 'bad' ) . '</p>' : '' ) . '<button class="act main">' . $e( 'go' ) . '</button></form>';
			}
		}
		// phpcs:enable
		GuidePage::headers( true );
		echo GuidePage::head( self::t( 'title', $lang ), $lang, 'cvm_offers', $what ) . '<h1>' . $e( 'title' ) . '</h1><section class="card note"><p>' . $msg . '</p>' . $form . '</section></main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}
}
