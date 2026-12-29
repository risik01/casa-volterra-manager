<?php
namespace CVM\Guests;

use CVM\Installer;
use CVM\Settings;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'template_redirect', array( Page::class, 'maybe_render' ), 0 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'cvm_sync_tick', array( Offers::class, 'tick' ), 40 );
		add_action( 'cvm_daily_tasks', array( self::class, 'daily' ), 40 );
		// Le recensioni si rileggono ogni ora: Beds24 non avvisa quando ne arriva una.
		add_action( 'cvm_tick', array( Reviews::class, 'tick' ), 60 );
		add_action( 'admin_post_cvm_guests_import', array( self::class, 'import' ) );
		\CVM\Checkin\History::init();
	}

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		return array(
			'guests.ask_checkin' => array( 'type' => 'bool', 'default' => true, 'label' => 'Chiedi nel check-in online', 'help' => 'Una casella facoltativa, mai già spuntata, per ricevere promozioni riservate. L\'email la scrive l\'ospite.' ),
			'guests.ask_airbnb'  => array( 'type' => 'bool', 'default' => false, 'label' => 'Anche a chi arriva da Airbnb', 'help' => 'Airbnb vieta di usare i contatti dei suoi ospiti per pubblicità e di iscriverli a elenchi: accendilo solo se accetti il rischio per il tuo annuncio.' ),
		);
	}

	/** Mostrare la casella nel check-in? @param array<string,mixed> $b */
	public static function ask( array $b ): bool {
		return \CVM\Modules::enabled( 'guests' ) && Settings::get( 'guests.ask_checkin', true ) && ( 'airbnb' !== $b['channel'] || Settings::get( 'guests.ask_airbnb', false ) );
	}

	public static function daily(): void {
		Store::from_bookings();
		Store::from_mailpoet();
		Reviews::pull();
	}

	public static function routes(): void {
		register_rest_route( 'cvm/v1', '/admin/guests', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
		// Cancellazione con un clic dal programma di posta (RFC 8058).
		register_rest_route(
			'cvm/v1',
			'/offers/out/(?P<t>[A-Za-z0-9]{32})',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => static function ( \WP_REST_Request $r ): \WP_REST_Response {
					$g = Store::by_token( (string) $r['t'] );
					if ( $g ) {
						Store::consent( (int) $g['id'], false, 'si è cancellato dal programma di posta' );
					}
					return new \WP_REST_Response( array( 'ok' => true ) );
				},
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		$do = (string) $req->get_param( 'do' );
		$id = (int) $req->get_param( 'id' );
		$ok = static fn( string $m, array $x = array() ) => new \WP_REST_Response( array( 'ok' => true, 'message' => $m ) + $x );
		try {
			switch ( $do ) {
				case 'fill':
					$r = Store::from_bookings();
					Reviews::relink();
					return $ok( sprintf( '%d ospiti nuovi, %d completati.', $r['new'], $r['updated'] ) );
				case 'mailpoet':
					$r = Store::from_mailpoet();
					Reviews::relink();
					return $ok( sprintf( '%d iscritti letti, %d nuovi in rubrica. Già in lista: %d. Hanno confermato dal sito: %d. Si erano cancellati: %d. Indirizzi che non funzionano: %d.', $r['read'], $r['new'], $r['list'], $r['yes'], $r['no'], $r['bad'] ) );
				case 'reviews':
					$r = Reviews::pull();
					if ( $r['errors'] && ! $r['read'] ) {
						throw new \InvalidArgumentException( implode( ' ', $r['errors'] ) );
					}
					return $ok( $r['read'] . ' recensioni lette.' . ( $r['errors'] ? ' Non tutte: ' . implode( ' ', $r['errors'] ) : '' ) );
				case 'consent':
					$how = trim( sanitize_text_field( (string) $req->get_param( 'how' ) ) );
					if ( ! Store::find( $id ) || ( $req->get_param( 'yes' ) && mb_strlen( $how ) < 8 ) ) {
						throw new \InvalidArgumentException( 'Scrivi quando e come ha detto sì: è la prova che ti serve.' );
					}
					Store::consent( $id, (bool) $req->get_param( 'yes' ), 'segnato a mano: ' . ( '' !== $how ? $how : 'non vuole offerte' ) );
					return $ok( 'Salvato.' );
				case 'score':
					global $wpdb;
					$v = $req->get_param( 'score' );
					$wpdb->update( Store::table(), array( 'score' => is_numeric( $v ) ? max( 0, min( 10, (float) $v ) ) : null ), array( 'id' => $id ) );
					return $ok( 'Voto salvato.' );
				case 'offer':
					return $ok( 'Bozza salvata.', array( 'id' => Offers::save( (array) $req->get_param( 'offer' ) ) ) );
				case 'offer_test':
					return $ok( 'Prova inviata a ' . Offers::test( $id ) . ', in italiano e in inglese.' );
				case 'offer_send':
					return $ok( sprintf( 'Partita: %d email, poche alla volta.', Offers::start( $id ) ) );
			}
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'cvm_error', $e->getMessage(), array( 'status' => 422 ) );
		}
		return new \WP_Error( 'cvm_error', 'Richiesta non valida.', array( 'status' => 400 ) );
	}

	public static function import(): void {
		check_admin_referer( 'cvm_guests_import' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( 'Non autorizzato.', 403 );
		}
		$f = $_FILES['file'] ?? array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		try {
			if ( empty( $f['tmp_name'] ) || ! is_uploaded_file( $f['tmp_name'] ) || $f['size'] > 20 * MB_IN_BYTES ) {
				throw new \InvalidArgumentException( 'Scegli il file da importare (al massimo 20 MB).' );
			}
			$x = Importer::read( $f['tmp_name'], (string) $f['name'] );
			$r = Importer::run( $x );
			$t = \CVM\Checkin\History::import( $x );
			Reviews::relink();
			$m = sprintf( 'Righe lette: %d. Ospiti nuovi: %d, completati: %d. Con email vera: %d. Saltate (cancellate o senza data): %d. Soggiorni futuri: %d, entreranno dopo la partenza.', $r['rows'], $r['new'], $r['updated'], $r['emails'], $r['skipped'], $r['future'] );
			$m .= $r['clash'] ? ' Lasciate fuori, perché per quell\'arrivo c\'è già un altro ospite: ' . implode( ', ', array_slice( $r['clash'], 0, 20 ) ) . '.' : ' Nessun doppione.';
			$m .= $t ? sprintf( ' Tassa di soggiorno: %d prenotazioni salvate in Adempimenti, Registro tassa.', $t ) : '';
		} catch ( \Throwable $e ) {
			$m = 'Non importato. ' . $e->getMessage();
		}
		if ( ! empty( $f['tmp_name'] ) && is_file( $f['tmp_name'] ) ) {
			wp_delete_file( $f['tmp_name'] );
		}
		set_transient( 'cvm_guests_msg_' . get_current_user_id(), $m, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-guests&tab=importa' ) );
		exit;
	}
}
