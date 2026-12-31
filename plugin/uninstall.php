<?php
/**
 * BT-MCP uninstall: remove everything the plugin created.
 *
 * The work lives in BT_MCP_Lifecycle so the same code is unit-tested and so
 * the table, option and transient lists cannot drift between the running
 * plugin and the uninstaller.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-bt-mcp-lifecycle.php';

BT_MCP_Lifecycle::uninstall();
