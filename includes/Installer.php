<?php
namespace CVM;

defined( 'ABSPATH' ) || exit;

/**
 * Creazione e aggiornamento delle tabelle, ruoli, chiavi iniziali e cron.
 */
final class Installer {

	public const CAP_MANAGE   = 'cvm_manage';
	public const CAP_CALENDAR = 'cvm_view_calendar';
	public const CAP_CLEAN    = 'cvm_clean';
	public const ROLE_STAFF   = 'cvm_staff';

	public static function activate(): void {
		// Le impostazioni potrebbero essere già state lette (e messe in memoria) prima dell'attivazione.
		Settings::flush_cache();
		self::create_tables();
		self::create_payments_table();
		self::add_roles();
		self::init_secrets();
		update_option( 'cvm_db_version', CVM_DB_VERSION, false );
		if ( ! wp_next_scheduled( 'cvm_sync_tick' ) ) {
			// La pianificazione vera avviene su "init" (Plugin::ensure_cron), qui basta un primo giro.
			wp_schedule_single_event( time() + 30, 'cvm_sync_now' );
		}
		Log::info( 'admin', 'Plugin attivato', array( 'version' => CVM_VERSION ) );
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'cvm_sync_tick' );
		wp_clear_scheduled_hook( 'cvm_daily' );
		wp_clear_scheduled_hook( 'cvm_sync_now' );
	}

	public static function maybe_upgrade(): void {
		$installed = (int) get_option( 'cvm_db_version', 0 );
		if ( $installed < CVM_DB_VERSION ) {
			self::create_tables();
			self::create_payments_table();
			Guests\Store::create_tables();
			Checkin\History::create_table();
			Stats\Money::create_table();
			Mail\Box::create_table();
			self::add_roles();
			self::init_secrets();
			update_option( 'cvm_db_version', CVM_DB_VERSION, false );
			Messages\Templates::migrate();
			Repo\Bookings::inherit_lang();
			if ( $installed && $installed < 28 ) {
				App\Module::migrate();
			} elseif ( 28 === $installed ) {
				App\Module::migrate_rating();
			}
		}
	}

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'cvm_' . $name;
	}

	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset  = $wpdb->get_charset_collate();
		$bookings = self::table( 'bookings' );
		$rates    = self::table( 'rates' );
		$events   = self::table( 'events' );
		$log      = self::table( 'log' );
		$payments = self::table( 'payments' );

		dbDelta(
			"CREATE TABLE {$bookings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid varchar(120) NOT NULL,
  source varchar(20) NOT NULL DEFAULT '',
  channel varchar(20) NOT NULL DEFAULT 'other',
  external_id varchar(64) NOT NULL DEFAULT '',
  channel_ref varchar(100) NOT NULL DEFAULT '',
  unit_id int(11) NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL DEFAULT 'confirmed',
  arrival date NOT NULL,
  departure date NOT NULL,
  nights smallint(5) unsigned NOT NULL DEFAULT 0,
  adults tinyint(3) unsigned NOT NULL DEFAULT 0,
  children tinyint(3) unsigned NOT NULL DEFAULT 0,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  phone varchar(50) NOT NULL DEFAULT '',
  country varchar(2) NOT NULL DEFAULT '',
  lang varchar(10) NOT NULL DEFAULT '',
  arrival_time varchar(10) NOT NULL DEFAULT '',
  total decimal(10,2) NOT NULL DEFAULT 0.00,
  commission decimal(10,2) NOT NULL DEFAULT 0.00,
  currency varchar(3) NOT NULL DEFAULT 'EUR',
  guest_notes text NULL,
  internal_notes text NULL,
  is_simulated tinyint(1) NOT NULL DEFAULT 0,
  raw longtext NULL,
  booked_at datetime NULL,
  public_token varchar(64) NOT NULL DEFAULT '',
  quote longtext NULL,
  hold_expires datetime NULL,
  payment_status varchar(20) NOT NULL DEFAULT '',
  amount_paid decimal(10,2) NOT NULL DEFAULT 0.00,
  balance_due date NULL,
  guide_token varchar(32) NOT NULL DEFAULT '',
  guide_unlocked datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  synced_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  KEY public_token (public_token),
  KEY guide_token (guide_token),
  KEY stay (unit_id,arrival,departure),
  KEY status (status),
  KEY source (source)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$rates} (
  unit_id int(11) NOT NULL DEFAULT 1,
  day date NOT NULL,
  price decimal(10,2) NULL,
  min_stay smallint(5) unsigned NULL,
  available tinyint(1) NULL,
  proposed_price decimal(10,2) NULL,
  proposed_min_stay smallint(5) unsigned NULL,
  proposed_at datetime NULL,
  factors text NULL,
  locked tinyint(1) NOT NULL DEFAULT 0,
  source varchar(20) NOT NULL DEFAULT '',
  is_simulated tinyint(1) NOT NULL DEFAULT 0,
  pushed_at datetime NULL,
  pushed_hash varchar(40) NOT NULL DEFAULT '',
  updated_at datetime NOT NULL,
  PRIMARY KEY  (unit_id,day)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  start_date date NOT NULL,
  end_date date NOT NULL,
  location varchar(190) NOT NULL DEFAULT '',
  distance_km decimal(6,1) NULL,
  category varchar(40) NOT NULL DEFAULT '',
  impact decimal(6,2) NULL,
  min_stay smallint(5) unsigned NULL,
  status varchar(20) NOT NULL DEFAULT 'proposed',
  confidence decimal(4,2) NULL,
  source varchar(20) NOT NULL DEFAULT 'manual',
  audience varchar(20) NOT NULL DEFAULT '',
  recurring tinyint(1) NOT NULL DEFAULT 0,
  source_url varchar(255) NOT NULL DEFAULT '',
  notes text NULL,
  observed_impact decimal(6,2) NULL,
  observed_at datetime NULL,
  history text NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY dates (start_date,end_date),
  KEY status (status)
) {$charset};"
		);

		$messages = self::table( 'messages' );
		dbDelta(
			"CREATE TABLE {$messages} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  external_id varchar(64) NOT NULL DEFAULT '',
  dedupe varchar(120) NOT NULL,
  direction varchar(20) NOT NULL DEFAULT 'host',
  via varchar(10) NOT NULL DEFAULT 'portal',
  template varchar(30) NOT NULL DEFAULT '',
  body longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  is_read tinyint(1) NOT NULL DEFAULT 0,
  error text NULL,
  message_at datetime NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY dedupe (dedupe),
  KEY booking (booking_id),
  KEY status (status)
) {$charset};"
		);

		$checkins = self::table( 'checkins' );
		$receipts = self::table( 'receipts' );
		$docs = self::table( 'docs' );
		dbDelta(
			"CREATE TABLE {$docs} (
  booking_id bigint(20) unsigned NOT NULL,
  side varchar(5) NOT NULL,
  img longtext NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (booking_id,side)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$receipts} (
  day date NOT NULL,
  pdf longtext NOT NULL,
  size int(10) unsigned NOT NULL DEFAULT 0,
  sha256 varchar(64) NOT NULL DEFAULT '',
  fetched_at datetime NOT NULL,
  PRIMARY KEY  (day)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$checkins} (
  booking_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT '',
  guests longtext NULL,
  summary text NULL,
  tax_due decimal(10,2) NOT NULL DEFAULT 0.00,
  tax_paid decimal(10,2) NOT NULL DEFAULT 0.00,
  tax_refunded decimal(10,2) NOT NULL DEFAULT 0.00,
  tax_waived decimal(10,2) NOT NULL DEFAULT 0.00,
  tax_log text NULL,
  tax_method varchar(20) NOT NULL DEFAULT '',
  stripe_session varchar(255) NOT NULL DEFAULT '',
  stripe_mode varchar(4) NOT NULL DEFAULT '',
  stripe_intent varchar(255) NOT NULL DEFAULT '',
  submitted_at datetime NULL,
  paid_at datetime NULL,
  identified_at datetime NULL,
  police_status varchar(12) NOT NULL DEFAULT '',
  police_at datetime NULL,
  police_note text NULL,
  police_fix text NULL,
  stat_status varchar(12) NOT NULL DEFAULT '',
  stat_at datetime NULL,
  stat_note text NULL,
  stat_hash varchar(32) NOT NULL DEFAULT '',
  stat_ref varchar(40) NOT NULL DEFAULT '',
  docs text NULL,
  contract longtext NULL,
  notified_at datetime NULL,
  info_at datetime NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (booking_id),
  KEY session (stripe_session(64))
) {$charset};"
		);

		$clean = self::table( 'cleanings' );
		dbDelta(
			"CREATE TABLE {$clean} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ref varchar(60) NOT NULL,
  day date NOT NULL,
  kind varchar(8) NOT NULL DEFAULT 'stay',
  status varchar(10) NOT NULL DEFAULT '',
  cost decimal(10,2) NULL,
  note text NULL,
  issue text NULL,
  done_at datetime NULL,
  done_by bigint(20) unsigned NOT NULL DEFAULT 0,
  score tinyint(3) unsigned NOT NULL DEFAULT 0,
  score_src varchar(30) NOT NULL DEFAULT '',
  score_note text NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY ref (ref),
  KEY day (day)
) {$charset};"
		);

		$chat = self::table( 'chat' );
		dbDelta(
			"CREATE TABLE {$chat} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  role varchar(10) NOT NULL DEFAULT 'guest',
  body text NOT NULL,
  flag varchar(10) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY booking_id (booking_id),
  KEY created_at (created_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  level varchar(10) NOT NULL DEFAULT 'info',
  channel varchar(20) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY level (level)
) {$charset};"
		);
	}

	/**
	 * Tabella dei pagamenti (fase 2). Separata per poterla creare anche negli aggiornamenti.
	 */
	public static function create_payments_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$payments = self::table( 'payments' );
		dbDelta(
			"CREATE TABLE {$payments} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL DEFAULT '',
  amount decimal(10,2) NOT NULL DEFAULT 0.00,
  currency varchar(3) NOT NULL DEFAULT 'EUR',
  status varchar(20) NOT NULL DEFAULT 'pending',
  mode varchar(4) NOT NULL DEFAULT 'test',
  stripe_session varchar(255) NOT NULL DEFAULT '',
  stripe_intent varchar(255) NOT NULL DEFAULT '',
  stripe_customer varchar(255) NOT NULL DEFAULT '',
  stripe_method varchar(255) NOT NULL DEFAULT '',
  refunded decimal(10,2) NOT NULL DEFAULT 0.00,
  captured decimal(10,2) NOT NULL DEFAULT 0.00,
  due_date date NULL,
  attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  last_attempt datetime NULL,
  error text NULL,
  paid_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY booking (booking_id),
  KEY session (stripe_session(64)),
  KEY intent (stripe_intent(64)),
  KEY status (status)
) {$charset};"
		);
	}

	public static function add_roles(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP_MANAGE );
			$admin->add_cap( self::CAP_CALENDAR );
			$admin->add_cap( self::CAP_CLEAN );
		}
		if ( ! get_role( self::ROLE_STAFF ) ) {
			add_role(
				self::ROLE_STAFF,
				'Casa Volterra · Staff',
				array(
					'read'             => true,
					self::CAP_CALENDAR => true,
				)
			);
		}
		// "pulizie" è il ruolo del vecchio Calendario Pulizie: gli account che esistono già continuano a funzionare.
		foreach ( array( self::ROLE_STAFF, 'pulizie' ) as $r ) {
			$role = get_role( $r );
			if ( $role ) {
				$role->add_cap( self::CAP_CLEAN );
			}
		}
	}

	/**
	 * Genera una sola volta le chiavi casuali: token per Home Assistant,
	 * chiave del webhook Beds24 e chiave del feed iCal in uscita.
	 */
	public static function init_secrets(): void {
		if ( Secrets::get( 'ha_token' ) === '' ) {
			Secrets::set( 'ha_token', self::random_key( 40 ) );
		}
		if ( Secrets::get( 'webhook_key' ) === '' ) {
			Secrets::set( 'webhook_key', self::random_key( 32 ) );
		}
		if ( (string) Settings::get( 'ical.export_key', '' ) === '' ) {
			Settings::update( array( 'ical' => array( 'export_key' => self::random_key( 24 ) ) ) );
		}
	}

	public static function random_key( int $length ): string {
		$alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$max      = strlen( $alphabet ) - 1;
		$out      = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $alphabet[ random_int( 0, $max ) ];
		}
		return $out;
	}
}
