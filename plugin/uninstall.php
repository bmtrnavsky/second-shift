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

global $wpdb;
$bt_mcp_table = $wpdb->prefix . 'bt_mcp_audit';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- uninstall drops our own table; the name is $wpdb->prefix plus a constant.
$wpdb->query( "DROP TABLE IF EXISTS {$bt_mcp_table}" );
foreach ( array( 'bt_mcp_undo', 'bt_mcp_pending' ) as $bt_mcp_smart_table ) {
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
delete_option( 'bt_mcp_abilities_bridge' );
delete_option( 'bt_mcp_db_version' );
delete_option( 'bt_mcp_snapshot_ledger' );
delete_option( 'bt_mcp_snapshot_before_update' );
delete_option( 'bt_mcp_snippet_backups' );
wp_clear_scheduled_hook( 'bt_mcp_prune_audit_twice_daily' );
wp_clear_scheduled_hook( 'bt_mcp_queue_digest_daily' );
