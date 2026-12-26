<?php
/**
 * Plugin Name:       Casa Volterra Manager
 * Plugin URI:        https://github.com/risik01/casa-volterra-manager
 * Description:       Gestionale unico di Casa Volterra, a moduli: calendario, collegamento ai portali tramite Beds24, prenotazione diretta con Stripe, prezzi dinamici e per portale con radar eventi, iCal, import da Smoobu, Home Assistant.
 * Version:           0.39.2
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Riccardo
 * License:           GPL-2.0-or-later
 * Text Domain:       casa-volterra-manager
 * Update URI:        https://github.com/risik01/casa-volterra-manager
 */

defined( 'ABSPATH' ) || exit;

define( 'CVM_VERSION', '0.39.2' );
define( 'CVM_DB_VERSION', 22 );
define( 'CVM_FILE', __FILE__ );
define( 'CVM_DIR', plugin_dir_path( __FILE__ ) );
define( 'CVM_URL', plugin_dir_url( __FILE__ ) );
define( 'CVM_SLUG', 'casa-volterra-manager' );

/*
 * Autoload: CVM\Repo\Bookings -> includes/Repo/Bookings.php
 */
spl_autoload_register(
	static function ( string $class ): void {
		if ( strpos( $class, 'CVM\\' ) !== 0 ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class, 4 ) );
		$path     = CVM_DIR . 'includes/' . $relative . '.php';
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

CVM\Audit\Shield::early();

register_activation_hook( __FILE__, array( 'CVM\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CVM\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'CVM\\Plugin', 'boot' ) );
