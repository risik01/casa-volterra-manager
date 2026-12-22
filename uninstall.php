<?php
/**
 * Disinstallazione: i dati restano, a meno che nelle Impostazioni sia attiva
 * "Cancella tutti i dati quando disinstalli il plugin".
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$cvm_settings = get_option( 'cvm_settings', array() );
if ( empty( $cvm_settings['general']['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;
foreach ( array( 'bookings', 'rates', 'events', 'log', 'payments', 'messages', 'checkins' ) as $cvm_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cvm_{$cvm_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
foreach ( array( 'cvm_settings', 'cvm_secrets', 'cvm_db_version', 'cvm_sync_state', 'cvm_beds24_state', 'cvm_sim_anchor', 'cvm_sim_extra', 'cvm_sim_rates', 'cvm_sim_purged', 'cvm_beds24_verify', 'cvm_direct_lock', 'cvm_direct_push_queue', 'cvm_direct_cancel_queue', 'cvm_stripe_webhook_seen', 'cvm_messages_state', 'cvm_guide' ) as $cvm_option ) {
	delete_option( $cvm_option );
}
delete_site_transient( 'cvm_update_release' );
remove_role( 'cvm_staff' );
$cvm_admin = get_role( 'administrator' );
if ( $cvm_admin ) {
	$cvm_admin->remove_cap( 'cvm_manage' );
	$cvm_admin->remove_cap( 'cvm_view_calendar' );
}
