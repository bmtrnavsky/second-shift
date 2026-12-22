<?php
/**
 * BT-MCP uninstall: drop the audit table, remove options.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove plugin tables, options, and cron hooks for the current site.
 */
function bt_mcp_uninstall_site() {
	global $wpdb;
	$bt_mcp_table = $wpdb->prefix . 'bt_mcp_audit';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- uninstall drops our own table; the name is $wpdb->prefix plus a constant.
	$wpdb->query( "DROP TABLE IF EXISTS {$bt_mcp_table}" );
	foreach ( array( 'bt_mcp_undo', 'bt_mcp_pending', 'bt_mcp_tokens' ) as $bt_mcp_smart_table ) {
		$bt_mcp_smart_table = $wpdb->prefix . $bt_mcp_smart_table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- uninstall drops our own table; the name is $wpdb->prefix plus a constant.
		$wpdb->query( "DROP TABLE IF EXISTS {$bt_mcp_smart_table}" );
	}
	delete_option( 'bt_mcp_connecting_user' );
	delete_option( 'bt_mcp_admin_user' );
	delete_option( 'bt_mcp_app_password_uuid' );
	delete_option( 'bt_mcp_mode' );
	delete_option( 'bt_mcp_admin_autonomy' );
	delete_option( 'bt_mcp_approvals' );
	delete_option( 'bt_mcp_yolo_ack' );
	delete_option( 'bt_mcp_queue_expiry_hours' );
	delete_option( 'bt_mcp_queue_disabled' );
	delete_option( 'bt_mcp_abilities_bridge' );
	delete_option( 'bt_mcp_db_version' );
	delete_option( 'bt_mcp_snapshot_ledger' );
	delete_option( 'bt_mcp_snapshot_before_update' );
	delete_option( 'bt_mcp_snippet_backups' );
	delete_option( 'bt_mcp_feedback' );
	delete_option( 'bt_mcp_cache_site_purge_at' );
	foreach ( array( 'bt_mcp_appr_', 'bt_mcp_undo_post_', 'bt_mcp_precise_backups_' ) as $bt_mcp_option_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall deletes our own dynamic option rows; prefix is a constant escaped with esc_like().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $bt_mcp_option_prefix ) . '%' ) );
	}
	wp_clear_scheduled_hook( 'bt_mcp_prune_audit_twice_daily' );
	wp_clear_scheduled_hook( 'bt_mcp_queue_digest_daily' );
}

if ( is_multisite() ) {
	$bt_mcp_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $bt_mcp_site_ids as $bt_mcp_site_id ) {
		switch_to_blog( (int) $bt_mcp_site_id );
		bt_mcp_uninstall_site();
		restore_current_blog();
	}
} else {
	bt_mcp_uninstall_site();
}
