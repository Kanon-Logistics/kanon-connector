<?php
/**
 * Remove Kanon Connector data when the plugin is deleted.
 *
 * @package KanonConnector
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'kanon_connector_settings' );
delete_option( 'kanon_connector_audit' );
delete_option( 'kanon_connector_audit_run' );
delete_option( 'kanon_connector_audit_lock' );
delete_option( 'kanon_connector_rate_order' );
delete_option( 'kanon_connector_rates_seen' );
delete_site_option( 'kanon_connector_auto_update_initialized' );

$kanon_connector_auto = (array) get_site_option( 'auto_update_plugins', array() );
update_site_option( 'auto_update_plugins', array_values( array_diff( $kanon_connector_auto, array( 'kanon-connector/kanon-connector.php' ) ) ) );

$kanon_connector_hooks = array( 'kanon_connector_audit_start', 'kanon_connector_audit_daily', 'kanon_connector_audit_batch', 'kanon_connector_weekly_email' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( $kanon_connector_hooks as $kanon_connector_hook ) {
		as_unschedule_all_actions( $kanon_connector_hook, null, 'kanon-connector' );
	}
} else {
	// WooCommerce (and its Action Scheduler) is inactive: remove the pending rows directly.
	global $wpdb;
	$kanon_connector_table = $wpdb->prefix . 'actionscheduler_actions';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $kanon_connector_table ) ) === $kanon_connector_table ) {
		$kanon_connector_in = implode( ',', array_fill( 0, count( $kanon_connector_hooks ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table from $wpdb->prefix, placeholders built above.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$kanon_connector_table} WHERE status = 'pending' AND hook IN ($kanon_connector_in)", $kanon_connector_hooks ) );
	}
}

// The per-product "Not fulfilled by Kanon" flag is removed too.
delete_metadata( 'post', 0, '_kanon_not_fulfilled', '', true );
