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
// Dati degli ospiti e ricevute della Polizia non si cancellano mai: restano, cifrati, con le loro prenotazioni e le chiavi.
$cvm_keep = array();
foreach ( array( 'checkins', 'receipts' ) as $cvm_table ) {
	if ( $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}cvm_{$cvm_table}'" ) && $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}cvm_{$cvm_table}" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cvm_keep = array( 'bookings', 'checkins', 'receipts', 'cvm_secrets', 'cvm_vault' );
	}
}
foreach ( array( 'bookings', 'rates', 'events', 'log', 'payments', 'messages', 'checkins', 'receipts', 'docs', 'chat', 'cleanings', 'mail' ) as $cvm_table ) {
	if ( in_array( $cvm_table, $cvm_keep, true ) ) {
		continue;
	}
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}cvm_{$cvm_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
foreach ( array( 'cvm_settings', 'cvm_secrets', 'cvm_db_version', 'cvm_sync_state', 'cvm_beds24_state', 'cvm_sim_anchor', 'cvm_sim_extra', 'cvm_sim_rates', 'cvm_sim_purged', 'cvm_beds24_verify', 'cvm_direct_lock', 'cvm_direct_push_queue', 'cvm_direct_cancel_queue', 'cvm_stripe_webhook_seen', 'cvm_messages_state', 'cvm_guide', 'cvm_police_tables', 'cvm_police_map', 'cvm_vault', 'cvm_golive', 'cvm_ai_queue', 'cvm_ai_cards', 'cvm_ai_gaps', 'cvm_push', 'cvm_push_retry', 'cvm_clean_rates', 'cvm_clean_invoices', 'cvm_ai_credit', 'cvm_articles', 'cvm_site', 'cvm_audit', 'cvm_old_room', 'cvm_audit_fatal', 'cvm_site_theme', 'cvm_articles_usage', 'cvm_tv_on', 'cvm_tv_source', 'cvm_tv_old', 'cvm_tv_photo', 'cvm_tv_check', 'cvm_motourist_cert', 'cvm_motourist_rules', 'cvm_smoobu_error', 'cvm_smtp', 'cvm_mail2', 'cvm_mail_state', 'cvm_sources', 'cvm_sources_book', 'cvm_bots', 'cvm_checkin_elsewhere', 'cvm_stats_imported' ) as $cvm_option ) {
	if ( in_array( $cvm_option, $cvm_keep, true ) ) {
		continue;
	}
	delete_option( $cvm_option );
}
delete_site_transient( 'cvm_update_release' );
remove_role( 'cvm_staff' );
$cvm_admin = get_role( 'administrator' );
if ( $cvm_admin ) {
	$cvm_admin->remove_cap( 'cvm_manage' );
	$cvm_admin->remove_cap( 'cvm_view_calendar' );
	$cvm_admin->remove_cap( 'cvm_clean' );
}
