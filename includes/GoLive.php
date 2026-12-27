<?php
namespace CVM;

use CVM\Channels\Beds24Adapter;
use CVM\Channels\Beds24Verifier;
use CVM\Direct\Stripe;
use CVM\Repo\Bookings;

defined( 'ABSPATH' ) || exit;

/**
 * Messa in servizio. Finché è spenta il plugin lavora e si prova, ma nulla esce verso ospiti veri, Polizia e Comune.
 * Resta possibile solo la prenotazione di prova e la risposta scritta a mano.
 */
final class GoLive {

	private const OPTION = 'cvm_golive';
	public const WHY     = 'In preparazione: non parte nulla finché non premi "Metti in servizio".';

	/** Passi che solo una persona può confermare. */
	private const MANUAL = array( 'licence', 'airbnb', 'booking', 'vrbo', 'smoobu_off', 'myvikey_off' );

	public static function init(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				register_rest_route( 'cvm/v1', '/admin/golive', array( 'methods' => 'POST', 'callback' => array( self::class, 'rest' ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) ) );
			}
		);
	}

	/** @return array<string,mixed> */
	private static function data(): array {
		$d = get_option( self::OPTION, array() );
		return ( is_array( $d ) ? $d : array() ) + array( 'live' => false, 'since' => '', 'done' => array() );
	}

	public static function live(): bool {
		return ! empty( self::data()['live'] );
	}

	/** Si può mandare qualcosa per questa prenotazione? @param array<string,mixed> $b */
	public static function allows( array $b ): bool {
		return self::live() || str_starts_with( (string) ( $b['uid'] ?? '' ), 'test:' );
	}

	public static function set( bool $on ): void {
		update_option( self::OPTION, array( 'live' => $on, 'since' => $on ? Util::now_mysql() : '' ) + self::data(), true );
	}

	/** @return array<int,array{title:string,steps:array<int,array{id:string,label:string,ok:bool,need:bool,note:string,link:string,manual:bool}>}> */
	public static function groups(): array {
		$done = (array) self::data()['done'];
		$adm  = static fn( string $q ): string => admin_url( 'admin.php?page=' . $q );
		$row  = static fn( string $id, string $label, bool $ok, bool $need, string $note = '', string $link = '' ): array => array( 'id' => $id, 'label' => $label, 'ok' => $ok, 'need' => $need, 'note' => $note, 'link' => $link, 'manual' => in_array( $id, self::MANUAL, true ) );
		$ver  = Beds24Verifier::last();
		$vok  = $ver && empty( $ver['simulated'] ) && empty( $ver['summary']['fail'] );
		$b24  = ! Settings::get( 'beds24.simulation', true ) && Beds24Adapter::make()->is_ready();
		$seen = array();
		$next = 0;
		foreach ( Bookings::in_range( Util::today(), Util::add_days( Util::today(), 540 ) ) as $b ) {
			if ( 'confirmed' === $b['status'] && ! str_starts_with( (string) $b['uid'], 'test:' ) ) {
				$next                                      += 'smoobu' === $b['source'] ? 1 : 0;
				$seen[ $b['source'] . ':' . $b['channel'] ] = true;
			}
		}
		$portal = static fn( string $k, string $l ): array => $row( $k, $l . ' collegato a Beds24', isset( $seen[ 'beds24:' . $k ] ) || in_array( $k, $done, true ), true, isset( $seen[ 'beds24:' . $k ] ) ? 'Le prenotazioni arrivano già da Beds24.' : 'Spunta quando lo hai spostato.' );
		$guide  = Modules::enabled( 'guide' ) ? Guide\Store::pending() : array();
		return array(
			array(
				'title' => '1. Prima del passaggio',
				'steps' => array(
					$row( 'licence', 'Abbonamento Beds24 attivo', in_array( 'licence', $done, true ), true, 'La prova scade intorno al 29 dicembre.' ),
					$row( 'beds24', 'Beds24 collegato al plugin', $b24, true, '', $adm( 'cvm-connections#beds24' ) ),
					$row( 'verify', 'Verifica di Beds24 senza errori', (bool) $vok, true, $ver ? 'Ultima: ' . wp_date( 'j M Y, H:i', (int) $ver['ts'] ) . '. Rifalla dopo aver collegato il primo portale.' : 'Ancora da fare.', $adm( 'cvm-connections#beds24' ) ),
					$row( 'arrivals', 'Prenotazioni future importate', $next > 0 || isset( $seen['beds24:booking'] ), true, $next . ' arrivi letti da Smoobu.', $adm( 'cvm-checkin' ) ),
					$row( 'secrets', 'Codice della cassetta e Wi-Fi nella guida', Secrets::has( 'lockbox_code' ) && Secrets::has( 'wifi_password' ), true, '', $adm( 'cvm-guide#opzioni' ) ),
					$row( 'guide', 'Guida tradotta', ! $guide, false, $guide ? count( $guide ) . ' traduzioni da rivedere.' : '', $adm( 'cvm-guide' ) ),
					$row( 'directions', 'Indicazioni per arrivare', '' !== Messages\Templates::directions( 'it' ), false, 'Servono al messaggio "Istruzioni per l\'arrivo".', $adm( 'cvm-messages&tab=modelli' ) ),
					$row( 'police', 'Alloggiati Web collegato', Police\Client::configured() && '' !== Police\Tables::updated(), true, Police\Client::configured() && '' === Police\Tables::updated() ? 'Le chiavi ci sono. Mancano le tabelle dei comuni: si scaricano da sole la mattina, oppure premi "Prova e scarica le tabelle".' : '', $adm( 'cvm-checkin&tab=collegamenti' ) ),
					$row( 'login', 'Accesso con codice', Vault::login_on(), true, '', $adm( 'cvm-checkin&tab=ricevute' ) ),
					$row( 'privacy', 'Pagina privacy', '' !== (string) Settings::get( 'direct.privacy_url', '' ), true, 'Compare nel check-in: deve citare documenti, Stripe e Alloggiati Web.', $adm( 'cvm-direct' ) ),
				),
			),
			array(
				'title' => '2. Il giorno del passaggio',
				'steps' => array(
					$row( 'stripe', 'Stripe in modalità reale', 'live' === Stripe::mode() && Stripe::is_configured(), true, 'Con la chiave di prova la tassa non si incassa davvero.', $adm( 'cvm-direct&tab=pagamento' ) ),
					$portal( 'airbnb', 'Airbnb' ),
					$portal( 'booking', 'Booking.com' ),
					$portal( 'vrbo', 'Vrbo' ),
					$row( 'motourist', 'Gestionale attivato su Motourist', Motourist\Client::configured() && ! Motourist\Certification::sandbox(), false, 'Puoi partire anche senza: finché manca, al Comune invia MyVikey per chi si è registrato lì. Va fatto prima del primo ospite che usa il check-in di questo plugin. Su Motourist: Webcheckin → Utilità → Gestionali → Casa Volterra Manager → Attiva. Poi in Adempimenti → Collegamenti compila le cinque caselle e premi "Collega Motourist". Prende il posto di MyVikey, che smette subito di inviare: non farlo prima.', $adm( 'cvm-checkin&tab=collegamenti' ) ),
					$row( 'smoobu_off', 'Messaggi automatici di Smoobu spenti', in_array( 'smoobu_off', $done, true ), true, 'Altrimenti gli ospiti ricevono tutto due volte.' ),
					$row( 'myvikey_off', 'Inviti automatici di MyVikey spenti', in_array( 'myvikey_off', $done, true ), true, 'Tieni l\'account finché non hanno finito gli ospiti già registrati lì.' ),
				),
			),
		);
	}

	/** @return string[] Passi obbligatori ancora aperti. */
	public static function open_steps(): array {
		$o = array();
		foreach ( self::groups() as $g ) {
			foreach ( $g['steps'] as $s ) {
				if ( $s['need'] && ! $s['ok'] ) {
					$o[] = $s['label'];
				}
			}
		}
		return $o;
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function rest( \WP_REST_Request $req ) {
		$do = (string) $req->get_param( 'do' );
		if ( 'tick' === $do && in_array( $req->get_param( 'id' ), self::MANUAL, true ) ) {
			$d    = self::data();
			$id   = (string) $req->get_param( 'id' );
			$list = array_diff( (array) $d['done'], array( $id ) );
			if ( $req->get_param( 'on' ) ) {
				$list[] = $id;
			}
			update_option( self::OPTION, array( 'done' => array_values( $list ) ) + $d, true );
			return new \WP_REST_Response( array( 'ok' => true ) );
		}
		if ( 'on' === $do ) {
			$open = self::open_steps();
			if ( $open ) {
				return new \WP_Error( 'cvm_error', 'Mancano ancora: ' . implode( ', ', $open ) . '.', array( 'status' => 409 ) );
			}
			self::set( true );
			Log::warning( 'admin', 'Plugin messo in servizio' );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'In servizio.' ) );
		}
		if ( 'off' === $do ) {
			self::set( false );
			Log::warning( 'admin', 'Plugin riportato in preparazione' );
			return new \WP_REST_Response( array( 'ok' => true, 'message' => 'In preparazione: non parte più nulla.' ) );
		}
		return new \WP_Error( 'cvm_error', 'Azione sconosciuta.', array( 'status' => 400 ) );
	}
}
