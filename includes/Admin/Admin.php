<?php
namespace CVM\Admin;

use CVM\Channels\Beds24Client;
use CVM\Channels\Beds24Simulator;
use CVM\HomeAssistant;
use CVM\GoLive;
use CVM\Installer;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Rates;
use CVM\Secrets;
use CVM\Settings;
use CVM\Sync;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Menu, risorse e azioni dei form dell'area amministrativa.
 */
final class Admin {

	public const PAGES = array( 'cvm-calendar', 'cvm-dashboard', 'cvm-bookings', 'cvm-stats', 'cvm-messages', 'cvm-checkin', 'cvm-guests', 'cvm-golive', 'cvm-app', 'cvm-cleaning', 'cvm-tv', 'cvm-articles', 'cvm-site', 'cvm-guide', 'cvm-pricing', 'cvm-direct', 'cvm-connections', 'cvm-modules', 'cvm-settings', 'cvm-tools', 'cvm-audit', 'cvm-backup' );

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		StatsPage::init();
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_cvm_save_settings', array( self::class, 'save_settings' ) );
		add_action( 'admin_post_cvm_save_secrets', array( self::class, 'save_secrets' ) );
		add_action( 'admin_post_cvm_export_settings', array( self::class, 'export_settings' ) );
		add_action( 'admin_post_cvm_import_settings', array( self::class, 'import_settings' ) );
		add_action( 'admin_post_cvm_export_bookings', array( self::class, 'export_bookings' ) );
		add_action( 'admin_post_cvm_ha_yaml', array( self::class, 'download_ha_yaml' ) );
		add_action( 'admin_post_cvm_booking_notes', array( self::class, 'save_booking_notes' ) );
		add_action( 'admin_post_cvm_booking_mark', array( self::class, 'mark_booking' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		if ( Modules::enabled( 'direct' ) ) {
			DirectPage::init();
		}
		if ( Modules::enabled( 'pricing' ) ) {
			PricingPage::init();
		}
		add_filter( 'plugin_action_links_' . plugin_basename( CVM_FILE ), array( self::class, 'action_links' ) );
	}

	/** I vecchi indirizzi (email, preferiti) portano alla pagina unica. */
	public static function moved(): void {
		if ( isset( $_GET['page'] ) && 'cvm-compliance' === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tab = array( 'ricevute' => 'ricevute', 'opzioni' => 'collegamenti' )[ sanitize_key( $_GET['tab'] ?? '' ) ] ?? ''; // phpcs:ignore WordPress.Security
			wp_safe_redirect( admin_url( 'admin.php?page=cvm-checkin' . ( $tab ? '&tab=' . $tab : '' ) ) );
			exit;
		}
	}

	public static function menu(): void {
		self::moved();
		add_menu_page( 'Casa Volterra', 'Casa Volterra', Installer::CAP_CALENDAR, 'cvm-calendar', array( Pages::class, 'calendar' ), 'dashicons-calendar-alt', 3 );
		add_submenu_page( 'cvm-calendar', 'Calendario', 'Calendario', Installer::CAP_CALENDAR, 'cvm-calendar', array( Pages::class, 'calendar' ) );
		add_submenu_page( 'cvm-calendar', 'Cruscotto', 'Cruscotto', Installer::CAP_MANAGE, 'cvm-dashboard', array( Pages::class, 'dashboard' ) );
		add_submenu_page( 'cvm-calendar', 'Prenotazioni', 'Prenotazioni', Installer::CAP_MANAGE, 'cvm-bookings', array( Pages::class, 'bookings' ) );
		add_submenu_page( 'cvm-calendar', 'Statistiche', 'Statistiche', Installer::CAP_MANAGE, 'cvm-stats', array( StatsPage::class, 'render' ) );
		if ( Modules::enabled( 'messages' ) ) {
			add_submenu_page( 'cvm-calendar', 'Messaggi', 'Messaggi', Installer::CAP_MANAGE, 'cvm-messages', array( MessagesPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'checkin' ) ) {
			add_submenu_page( 'cvm-calendar', 'Adempimenti', 'Adempimenti', Installer::CAP_MANAGE, 'cvm-checkin', array( CheckinPage::class, 'render' ) );
		}
		add_submenu_page( 'cvm-calendar', 'Messa in servizio', GoLive::live() ? 'Messa in servizio' : 'Messa in servizio ●', Installer::CAP_MANAGE, 'cvm-golive', array( GoLivePage::class, 'render' ) );
		if ( Modules::enabled( 'cleaning' ) ) {
			add_submenu_page( 'cvm-calendar', 'Pulizie', 'Pulizie', Installer::CAP_MANAGE, 'cvm-cleaning', array( CleaningPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'articles' ) ) {
			add_submenu_page( 'cvm-calendar', 'Articoli', 'Articoli', Installer::CAP_MANAGE, 'cvm-articles', array( ArticlesPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'site' ) && Modules::enabled( 'direct' ) ) {
			add_submenu_page( 'cvm-calendar', 'Sito nuovo', 'Sito nuovo', Installer::CAP_MANAGE, 'cvm-site', array( SitePage::class, 'render' ) );
		}
		add_submenu_page( 'cvm-calendar', 'ScreenTV', 'ScreenTV', 'activate_plugins', 'cvm-tv', array( TvPage::class, 'render' ) );
		if ( Modules::enabled( 'app' ) ) {
			add_submenu_page( 'cvm-calendar', 'App per il telefono', 'App per il telefono', Installer::CAP_MANAGE, 'cvm-app', array( AppPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'guests' ) ) {
			add_submenu_page( 'cvm-calendar', 'Ospiti e offerte', 'Ospiti e offerte', Installer::CAP_MANAGE, 'cvm-guests', array( GuestsPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'guide' ) ) {
			add_submenu_page( 'cvm-calendar', 'Guida ospiti', 'Guida ospiti', Installer::CAP_MANAGE, 'cvm-guide', array( GuidePage::class, 'render' ) );
		}
		if ( Modules::enabled( 'pricing' ) ) {
			add_submenu_page( 'cvm-calendar', 'Prezzi', 'Prezzi', Installer::CAP_MANAGE, 'cvm-pricing', array( PricingPage::class, 'render' ) );
		}
		if ( Modules::enabled( 'direct' ) ) {
			add_submenu_page( 'cvm-calendar', 'Prenotazione diretta', 'Prenotazione diretta', Installer::CAP_MANAGE, 'cvm-direct', array( DirectPage::class, 'render' ) );
		}
		add_submenu_page( 'cvm-calendar', 'Controllo sito', 'Controllo sito' . ( ( $n = count( \CVM\Audit\Module::bad() ) ) ? ' <span class="awaiting-mod">' . $n . '</span>' : '' ), 'manage_options', 'cvm-audit', array( AuditPage::class, 'render' ) );
		add_submenu_page( 'cvm-calendar', 'Copia di sicurezza', 'Copia di sicurezza', 'manage_options', 'cvm-backup', array( BackupPage::class, 'render' ) );
		add_submenu_page( 'cvm-calendar', 'Collegamenti', 'Collegamenti', Installer::CAP_MANAGE, 'cvm-connections', array( Pages::class, 'connections' ) );
		add_submenu_page( 'cvm-calendar', 'Moduli', 'Moduli', Installer::CAP_MANAGE, 'cvm-modules', array( Pages::class, 'modules' ) );
		add_submenu_page( 'cvm-calendar', 'Impostazioni', 'Impostazioni', Installer::CAP_MANAGE, 'cvm-settings', array( Pages::class, 'settings' ) );
		add_submenu_page( 'cvm-calendar', 'Strumenti', 'Strumenti', Installer::CAP_MANAGE, 'cvm-tools', array( Pages::class, 'tools' ) );
	}

	/**
	 * @param array<int,string> $links
	 * @return array<int,string>
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections' ) ) . '">Collegamenti</a>' );
		return $links;
	}

	public static function current_page(): string {
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public static function assets(): void {
		$page = self::current_page();
		if ( ! in_array( $page, self::PAGES, true ) ) {
			return;
		}
		wp_enqueue_style( 'cvm-admin', CVM_URL . 'assets/css/admin.css', array(), CVM_VERSION );

		$common = array(
			'rest'      => esc_url_raw( rest_url( 'cvm/v1/admin/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'canManage' => current_user_can( Installer::CAP_MANAGE ),
			'pricing'   => array( 'rounding' => (string) Settings::get( 'pricing.rounding', 'int' ) ),
		);

		if ( 'cvm-calendar' === $page ) {
			wp_enqueue_script( 'cvm-calendar-layout', CVM_URL . 'assets/js/calendar-layout.js', array(), CVM_VERSION, true );
			wp_enqueue_script( 'cvm-calendar', CVM_URL . 'assets/js/calendar.js', array( 'cvm-calendar-layout' ), CVM_VERSION, true );
			wp_localize_script(
				'cvm-calendar',
				'CVM_CAL',
				$common + array(
					'weekStart'     => (int) Settings::get( 'calendar.week_start', 1 ),
					'defaultView'   => (string) Settings::get( 'calendar.default_view', 'month' ),
					'showPrices'    => (bool) Settings::get( 'calendar.show_prices', true ),
					'showMinStay'   => (bool) Settings::get( 'calendar.show_min_stay', true ),
					'showCancelled' => (bool) Settings::get( 'calendar.show_cancelled', false ),
					'currency'      => (string) Settings::get( 'property.currency', 'EUR' ),
					'checkin'       => (string) Settings::get( 'property.checkin_time', '15:00' ),
					'checkout'      => (string) Settings::get( 'property.checkout_time', '10:00' ),
					'bookingUrl'    => esc_url_raw( admin_url( 'admin.php?page=cvm-bookings&booking=' ) ),
					'settingsUrl'   => esc_url_raw( admin_url( 'admin.php?page=cvm-settings' ) ),
				)
			);
		} else {
			wp_enqueue_script( 'cvm-admin', CVM_URL . 'assets/js/admin.js', array(), CVM_VERSION, true );
			wp_localize_script( 'cvm-admin', 'CVM_ADMIN', $common );
			if ( 'cvm-stats' === $page ) {
				wp_enqueue_script( 'cvm-stats-admin', CVM_URL . 'assets/js/stats-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( in_array( $page, array( 'cvm-direct', 'cvm-bookings', 'cvm-pricing' ), true ) ) {
				wp_enqueue_script( 'cvm-direct-admin', CVM_URL . 'assets/js/direct-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-messages' === $page ) {
				wp_enqueue_script( 'cvm-messages-admin', CVM_URL . 'assets/js/messages-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-backup' === $page ) {
				wp_enqueue_script( 'cvm-backup', CVM_URL . 'assets/js/backup.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-audit' === $page ) {
				wp_enqueue_script( 'cvm-audit', CVM_URL . 'assets/js/audit.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-checkin' === $page ) {
				wp_enqueue_script( 'cvm-checkin-admin', CVM_URL . 'assets/js/checkin-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-checkin' === $page ) {
				wp_enqueue_script( 'cvm-qrcode', CVM_URL . 'assets/js/vendor/qrcode.js', array(), CVM_VERSION, true );
				wp_enqueue_style( 'cvm-otp', CVM_URL . 'assets/css/otp.css', array(), CVM_VERSION );
				wp_enqueue_script( 'cvm-otp', CVM_URL . 'assets/js/otp.js', array(), CVM_VERSION, true );
				wp_enqueue_script( 'cvm-vault', CVM_URL . 'assets/js/vault.js', array( 'cvm-admin', 'cvm-qrcode', 'cvm-otp' ), CVM_VERSION, true );
			}
			if ( 'cvm-checkin' === $page ) {
				wp_enqueue_script( 'cvm-police-admin', CVM_URL . 'assets/js/police-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-cleaning' === $page ) {
				wp_enqueue_script( 'cvm-qrcode', CVM_URL . 'assets/js/vendor/qrcode.js', array(), CVM_VERSION, true );
				wp_enqueue_script( 'cvm-cleaning-admin', CVM_URL . 'assets/js/cleaning-admin.js', array( 'cvm-admin', 'cvm-qrcode' ), CVM_VERSION, true );
			}
			if ( 'cvm-articles' === $page ) {
				wp_enqueue_media();
				wp_enqueue_script( 'cvm-articles-admin', CVM_URL . 'assets/js/articles-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-site' === $page ) {
				wp_enqueue_media();
				wp_enqueue_script( 'cvm-site-admin', CVM_URL . 'assets/js/site-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-tv' === $page ) {
				wp_enqueue_script( 'cvm-tv-admin', CVM_URL . 'assets/js/tv-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-app' === $page ) {
				wp_enqueue_script( 'cvm-qrcode', CVM_URL . 'assets/js/vendor/qrcode.js', array(), CVM_VERSION, true );
				wp_enqueue_script( 'cvm-app-admin', CVM_URL . 'assets/js/app-admin.js', array( 'cvm-admin', 'cvm-qrcode' ), CVM_VERSION, true );
			}
			if ( 'cvm-golive' === $page ) {
				wp_enqueue_script( 'cvm-golive', CVM_URL . 'assets/js/golive.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-guests' === $page ) {
				wp_enqueue_script( 'cvm-guests-admin', CVM_URL . 'assets/js/guests-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
			if ( 'cvm-guide' === $page && Modules::enabled( 'guide' ) ) {
				wp_enqueue_editor();
				wp_enqueue_media();
				wp_enqueue_script( 'cvm-guide-admin', CVM_URL . 'assets/js/guide-admin.js', array( 'cvm-admin', 'editor' ), CVM_VERSION, true );
				wp_localize_script( 'cvm-guide-admin', 'CVM_GUIDE', array( 'json' => wp_json_encode( GuidePage::data() ) ) );
			}
			if ( 'cvm-pricing' === $page ) {
				wp_enqueue_script( 'cvm-pricing-admin', CVM_URL . 'assets/js/pricing-admin.js', array( 'cvm-admin' ), CVM_VERSION, true );
			}
		}
	}

	/* ---------- Messaggi dopo un'azione ---------- */

	/**
	 * @param string[] $errors
	 */
	public static function flash( string $message, string $type = 'success', array $errors = array() ): void {
		set_transient(
			'cvm_flash_' . get_current_user_id(),
			array(
				'message' => $message,
				'type'    => $type,
				'errors'  => $errors,
			),
			60
		);
	}

	public static function notices(): void {
		if ( ! in_array( self::current_page(), self::PAGES, true ) ) {
			return;
		}
		$key   = 'cvm_flash_' . get_current_user_id();
		$flash = get_transient( $key );
		if ( ! is_array( $flash ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $flash['type'], array( 'success', 'error', 'warning', 'info' ), true ) ? $flash['type'] : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $flash['message'] ) . '</p>';
		if ( ! empty( $flash['errors'] ) ) {
			echo '<ul class="ul-disc">';
			foreach ( (array) $flash['errors'] as $e ) {
				echo '<li>' . esc_html( (string) $e ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	private static function guard( string $nonce_action ): void {
		if ( ! current_user_can( Installer::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Non hai i permessi per questa operazione.', 'casa-volterra-manager' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	/**
	 * Dopo aver cambiato regole o prezzi dei portali: ricalcola le proposte e,
	 * per i portali, rimanda subito i prezzi a Beds24.
	 *
	 * @param string[] $paths
	 * @return array{0:bool,1:string} riuscito, messaggio
	 */
	private static function after_pricing_save( array $paths ): array {
		$pricing  = (bool) array_filter( $paths, static fn( $p ) => str_starts_with( $p, 'pricing.' ) && ! str_starts_with( $p, 'pricing.radar_' ) );
		$channels = (bool) array_filter( $paths, static fn( $p ) => (bool) preg_match( '/^channels\.[a-z]+\.(own_price|price_slot|markup|fixed|compensate|min_price|max_price)$/', $p ) );
		$applied = 0;
		if ( $pricing && 'auto' === \CVM\Pricing\Engine::mode() ) {
			// Con i prezzi in automatico le regole nuove valgono subito, senza aspettare il ricalcolo del mattino.
			$applied = (int) \CVM\Pricing\Engine::run( 'settings' )['applied'];
		} elseif ( $pricing && 'off' !== \CVM\Pricing\Engine::mode() ) {
			\CVM\Pricing\Engine::compute();
		}
		if ( $channels && Modules::enabled( 'beds24' ) ) {
			$r = \CVM\Pricing\Publisher::resync();
			if ( '' !== $r['error'] ) {
				return array( false, 'Prezzi dei portali salvati ma non inviati a Beds24: ' . $r['error'] );
			}
			return array( true, $r['pushed'] ? sprintf( 'Inviati a Beds24 i prezzi di %d giorni.', $r['pushed'] ) : '' );
		}
		if ( $pricing && 'auto' === \CVM\Pricing\Engine::mode() ) {
			return array( true, $applied ? sprintf( 'Prezzi ricalcolati e aggiornati per %d notti.', $applied ) : 'Prezzi ricalcolati: nessuna notte da cambiare.' );
		}
		return array( true, $pricing && 'off' !== \CVM\Pricing\Engine::mode() ? 'Proposte ricalcolate.' : '' );
	}

	/**
	 * Pagina di ritorno con l'eventuale scheda: "cvm-direct&tab=pagamento".
	 *
	 * @return array{0:string,1:array<string,string>}
	 */
	private static function redirect_target(): array {
		$raw  = isset( $_POST['cvm_redirect'] ) ? (string) wp_unslash( $_POST['cvm_redirect'] ) : 'cvm-settings'; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$args = array();
		if ( preg_match( '/^([a-z0-9-]+)&tab=([a-z0-9_-]+)$/', $raw, $m ) ) {
			$raw         = $m[1];
			$args['tab'] = $m[2];
		}
		$page = sanitize_key( $raw );
		return array( in_array( $page, self::PAGES, true ) ? $page : 'cvm-settings', $args );
	}

	private static function back( string $page, array $args = array() ): void {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . $page ) ) );
		exit;
	}

	private static function redirect_page(): string {
		$page = isset( $_POST['cvm_redirect'] ) ? sanitize_key( wp_unslash( $_POST['cvm_redirect'] ) ) : 'cvm-settings'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return in_array( $page, self::PAGES, true ) ? $page : 'cvm-settings';
	}

	/* ---------- Azioni ---------- */

	public static function save_settings(): void {
		self::guard( 'cvm_save_settings' );
		[ $page, $page_args ] = self::redirect_target();
		$schema = Settings::schema();
		$paths  = array_filter(
			array_map( 'trim', explode( ',', (string) wp_unslash( $_POST['cvm_paths'] ?? '' ) ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			static fn( $p ) => isset( $schema[ $p ] )
		);
		$input  = isset( $_POST['cvm'] ) && is_array( $_POST['cvm'] ) ? wp_unslash( $_POST['cvm'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$sim_before = (bool) Settings::get( 'beds24.simulation', true );
		$room_before = (string) Settings::get( 'beds24.room_id', '' );
		$errors     = Settings::save_paths( array_values( $paths ), $input );
		$sim_after  = (bool) Settings::get( 'beds24.simulation', true );

		if ( $sim_before && ! $sim_after ) {
			$b = Bookings::purge_simulated();
			$r = Rates::purge_simulated();
			Beds24Simulator::reset();
			Sync::reset_initialized( 'beds24' );
			update_option( 'cvm_sim_purged', 1, false );
			Log::info( 'admin', 'Simulazione disattivata: dati di prova rimossi', array( 'bookings' => $b, 'rates' => $r ) );
		} elseif ( ! $sim_before && $sim_after ) {
			delete_option( 'cvm_sim_purged' );
			Sync::reset_initialized( 'beds24' );
			Log::info( 'admin', 'Simulazione attivata' );
		}
		if ( $room_before !== (string) Settings::get( 'beds24.room_id', '' ) ) {
			Sync::reset_initialized( 'beds24' );
		}
		if ( in_array( 'ical.feeds', $paths, true ) || in_array( 'ical.enabled', $paths, true ) ) {
			Sync::reset_initialized( 'ical' );
		}
		$note = '';
		if ( Modules::enabled( 'pricing' ) ) {
			[ $ok, $extra ] = self::after_pricing_save( $paths );
			if ( ! $ok ) {
				$errors[] = $extra;
			} else {
				$note = $extra;
			}
		}
		if ( array_intersect( array( 'direct.min_advance_days', 'direct.same_day_cutoff', 'direct.advance_portals' ), $paths ) && Modules::enabled( 'direct' ) ) {
			// L'anticipo minimo cambiato vale subito anche sui portali.
			\CVM\Channels\Advance::apply( true );
		}
		foreach ( $paths as $p ) {
			if ( str_starts_with( $p, 'modules.' ) ) {
				// Un connettore riacceso riparte come al primo giro, senza notifiche a raffica.
				Sync::reset_initialized( 'beds24' );
				Sync::reset_initialized( 'ical' );
				break;
			}
		}

		Log::info( 'admin', 'Impostazioni salvate', array( 'section' => sanitize_key( (string) ( $_POST['cvm_section'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		self::flash( ( $errors ? 'Impostazioni salvate, con alcune correzioni.' : 'Impostazioni salvate.' ) . ( '' !== $note ? ' ' . $note : '' ), $errors ? 'warning' : 'success', $errors );
		self::back( $page, $page_args );
	}

	public static function save_secrets(): void {
		self::guard( 'cvm_save_secrets' );
		$page    = self::redirect_page();
		$allowed = array( 'smoobu_api_key', 'smoobu_api_secret' );
		$changed = 0;
		foreach ( $allowed as $key ) {
			if ( ! empty( $_POST[ 'cvm_clear_' . $key ] ) ) {
				Secrets::set( $key, '' );
				++$changed;
				continue;
			}
			$value = isset( $_POST[ 'cvm_secret_' . $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ 'cvm_secret_' . $key ] ) ) ) : '';
			if ( '' !== $value ) {
				Secrets::set( $key, $value );
				++$changed;
			}
		}
		self::flash( $changed ? 'Credenziali aggiornate.' : 'Nessuna credenziale modificata.', $changed ? 'success' : 'info' );
		self::back( $page );
	}

	public static function export_settings(): void {
		self::guard( 'cvm_export_settings' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="casa-volterra-manager-config-' . gmdate( 'Ymd' ) . '.json"' );
		echo wp_json_encode( Settings::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function import_settings(): void {
		self::guard( 'cvm_import_settings' );
		$file = $_FILES['cvm_config'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ( $file['size'] ?? 0 ) > 512 * 1024 ) {
			self::flash( 'Seleziona un file di configurazione (JSON, massimo 512 KB).', 'error' );
			self::back( 'cvm-settings' );
		}
		$data = json_decode( (string) file_get_contents( $file['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$errs = is_array( $data ) ? Settings::import( $data ) : array( 'Il file non contiene JSON valido.' );
		$fatal = is_array( $data ) && ( $data['plugin'] ?? '' ) === CVM_SLUG;
		self::flash( $fatal ? 'Configurazione importata.' : 'Importazione non riuscita.', $fatal ? ( $errs ? 'warning' : 'success' ) : 'error', $errs );
		self::back( 'cvm-settings' );
	}

	public static function export_bookings(): void {
		self::guard( 'cvm_export_bookings' );
		$filters = Pages::booking_filters();
		$rows    = Bookings::search( $filters, 1, 10000 )['items'];
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="prenotazioni-' . gmdate( 'Ymd' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // BOM per Excel.
		fputcsv( $out, array( 'ID', 'Canale', 'Stato', 'Arrivo', 'Partenza', 'Notti', 'Adulti', 'Bambini', 'Nome', 'Cognome', 'Email', 'Telefono', 'Paese', 'Lingua', 'Totale', 'Commissione', 'Valuta', 'Riferimento portale', 'ID esterno', 'Sorgente', 'Prenotata il' ), ';' );
		// Evita che un nome come "=HYPERLINK(...)" venga eseguito come formula da Excel.
		$cell = static fn( $v ) => is_string( $v ) && '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ? "'" . $v : $v;
		foreach ( $rows as $r ) {
			fputcsv(
				$out,
				array_map( $cell, array(
					$r['id'],
					\CVM\Channels::label( $r['channel'] ),
					Pages::STATUS_LABELS[ $r['status'] ] ?? $r['status'],
					$r['arrival'],
					$r['departure'],
					$r['nights'],
					$r['adults'],
					$r['children'],
					$r['first_name'],
					$r['last_name'],
					$r['email'],
					$r['phone'],
					$r['country'],
					$r['lang'],
					number_format( (float) $r['total'], 2, ',', '' ),
					number_format( (float) $r['commission'], 2, ',', '' ),
					$r['currency'],
					$r['channel_ref'],
					$r['external_id'],
					$r['source'],
					$r['booked_at'],
				) ),
				';'
			);
		}
		fclose( $out );
		exit;
	}

	public static function download_ha_yaml(): void {
		self::guard( 'cvm_ha_yaml' );
		nocache_headers();
		header( 'Content-Type: text/yaml; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="casa_volterra.yaml"' );
		echo HomeAssistant::yaml_package(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public static function mark_booking(): void {
		self::guard( 'cvm_booking_mark' );
		$id = absint( $_POST['booking_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		\CVM\Repo\Bookings::mark_cancelled( $id, ! empty( $_POST['on'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		wp_safe_redirect( admin_url( 'admin.php?page=cvm-bookings&booking=' . $id ) );
		exit;
	}

	public static function save_booking_notes(): void {
		self::guard( 'cvm_booking_notes' );
		$id = isset( $_POST['booking_id'] ) ? (int) $_POST['booking_id'] : 0;
		if ( $id && Bookings::find( $id ) ) {
			Bookings::set_internal_notes( $id, sanitize_textarea_field( wp_unslash( $_POST['internal_notes'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			self::flash( 'Note salvate.' );
		}
		self::back( 'cvm-bookings', array( 'booking' => $id ) );
	}

	/**
	 * Avvisi per la pagina Cruscotto e Collegamenti.
	 *
	 * @return array<int,array{type:string,text:string,link?:string}>
	 */
	public static function health(): array {
		$out = array();
		if ( ! Modules::enabled( 'beds24' ) ) {
			$out[] = array(
				'type' => 'warning',
				'text' => 'Il modulo Beds24 è spento: nessuna prenotazione arriva dai portali.',
				'link' => admin_url( 'admin.php?page=cvm-modules' ),
			);
		} elseif ( Settings::get( 'beds24.simulation', true ) ) {
			$out[] = array(
				'type' => 'info',
				'text' => 'Modalità simulazione attiva: prenotazioni e prezzi sono di prova.',
				'link' => admin_url( 'admin.php?page=cvm-connections' ),
			);
		} else {
			if ( ! Secrets::has( 'beds24_refresh_token' ) ) {
				$out[] = array(
					'type' => 'error',
					'text' => 'Beds24 non è collegato: nessuna prenotazione arriva dai portali.',
					'link' => admin_url( 'admin.php?page=cvm-connections' ),
				);
			} elseif ( '' === (string) Settings::get( 'beds24.room_id', '' ) ) {
				$out[] = array(
					'type' => 'warning',
					'text' => 'Scegli la camera Beds24 da sincronizzare.',
					'link' => admin_url( 'admin.php?page=cvm-connections' ),
				);
			}
			$state = Beds24Client::state();
			if ( ! empty( $state['connected_at'] ) && empty( $state['webhook_confirmed'] ) ) {
				$out[] = array(
					'type' => 'info',
					'text' => 'Ricordati di chiedere al supporto Beds24 di attivare i webhook delle prenotazioni.',
					'link' => admin_url( 'admin.php?page=cvm-connections#beds24' ),
				);
			}
		}
		$sync = Sync::state();
		if ( ! empty( $sync['last_success'] ) ) {
			$age = time() - strtotime( (string) $sync['last_success'] . ' ' . wp_timezone_string() );
			if ( $age > 2 * HOUR_IN_SECONDS ) {
				$out[] = array(
					'type' => 'warning',
					'text' => 'L\'ultima sincronizzazione riuscita è di oltre 2 ore fa. Controlla il registro.',
					'link' => admin_url( 'admin.php?page=cvm-tools' ),
				);
			}
		}
		if ( Modules::enabled( 'direct' ) ) {
			$out = array_merge( $out, \CVM\Direct\Module::health() );
		}
		if ( Modules::enabled( 'messages' ) ) {
			$out = array_merge( $out, \CVM\Messages\Module::health() );
		}
		if ( Modules::enabled( 'guide' ) ) {
			$out = array_merge( $out, \CVM\Guide\Module::health() );
		}
		if ( Modules::enabled( 'checkin' ) ) {
			$out = array_merge( $out, \CVM\Checkin\Module::health() );
			if ( Modules::enabled( 'compliance' ) ) {
				$out = array_merge( $out, \CVM\Police\Module::health() );
			}
		}
		if ( Modules::enabled( 'pricing' ) ) {
			$out = array_merge( $out, \CVM\Pricing\Module::health() );
		}
		if ( \CVM\Tv\Module::broken() ) {
			$out[] = array( 'type' => 'error', 'text' => 'La TV dell\'appartamento è spenta: né il vecchio né il nuovo ScreenTV sono partiti.', 'link' => admin_url( 'admin.php?page=cvm-tv' ) );
		}
		if ( get_option( 'cvm_ai_credit' ) ) {
			$out[] = array( 'type' => 'warning', 'text' => 'Credito Anthropic finito: assistente, chat, traduzioni e radar eventi sono fermi. Si ricarica su platform.claude.com, alla voce Billing.' );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ! get_transient( 'cvm_cron_seen' ) ) {
			// Con il cron di sistema tutto bene; l'avviso sparisce dopo il primo giro.
			$out[] = array(
				'type' => 'info',
				'text' => 'WP-Cron è disattivato: assicurati che un cron di sistema chiami wp-cron.php ogni 5 minuti.',
			);
		}
		return $out;
	}

	public static function sim_banner(): void {
		if ( ! Modules::enabled( 'beds24' ) || ! Settings::get( 'beds24.simulation', true ) ) {
			return;
		}
		echo '<div class="cvm-sim-banner"><strong>Simulazione</strong> · Dati di prova finché non colleghi Beds24. <a href="' . esc_url( admin_url( 'admin.php?page=cvm-connections' ) ) . '">Vai a Collegamenti</a></div>';
	}

	public static function format_dt( string $mysql ): string {
		if ( '' === $mysql ) {
			return '—';
		}
		$ts = strtotime( $mysql . ' ' . wp_timezone_string() );
		return $ts ? wp_date( 'j M Y, H:i', $ts ) : $mysql;
	}

	public static function today_label(): string {
		return Util::format_date_it( Util::today() );
	}
}
