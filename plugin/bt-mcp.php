<?php
/**
 * Plugin Name:       Second Shift MCP
 * Plugin URI:        https://bradtrnavsky.com/
 * Description:       WordPress MCP server: 179 tools behind 3 wire tools on its own /wp-json/bt-mcp/mcp route. Application-Passwords-only auth, two-gate capability checks, audit logging.
 * Version:           1.1.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Requires Plugins:  mcp-adapter
 * Author:            Brad Trnavsky
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/old-licenses/gpl-2.0.txt
 * Text Domain:       bt-mcp
 *
 * @package BT_MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BT_MCP_VERSION', '1.1.0' );
define( 'BT_MCP_FILE', __FILE__ );
define( 'BT_MCP_DIR', plugin_dir_path( __FILE__ ) );
define( 'BT_MCP_AUDIT_RETENTION_DAYS', 90 );

require_once BT_MCP_DIR . 'includes/class-bt-mcp-change-lock.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-site-check.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-change-guard.php';
BT_MCP_Change_Guard::early_recovery();
add_filter( 'pre_update_option_active_plugins', array( 'BT_MCP_Change_Guard', 'force_plugin_first' ) );

require_once BT_MCP_DIR . 'includes/bt-mcp-tool-catalog.php';
require_once BT_MCP_DIR . 'includes/bt-mcp-text.php';
require_once BT_MCP_DIR . 'includes/bt-mcp-trash.php';
require_once BT_MCP_DIR . 'includes/bt-mcp-args.php';
require_once BT_MCP_DIR . 'includes/bt-mcp-redact.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-modules.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-accounts.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-capabilities.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-audit.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-risk-rules.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-ability-policy.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-ability-owner.php';
BT_MCP_Ability_Owner::watch();
require_once BT_MCP_DIR . 'includes/class-bt-mcp-mail-file-switches.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-yolo-switches.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-change-lock.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-yolo-night.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-snippet-check.php';

/**
 * Turning off the backup plugin drops a provider acknowledgment, so turning
 * it back on cannot silently revive the old choice.
 *
 * @param string $plugin Deactivated plugin file.
 */
function bt_mcp_yolo_provider_deactivated( $plugin ) {
	if ( 0 === strpos( (string) $plugin, 'updraftplus/' ) && class_exists( 'BT_MCP_Yolo_Night' ) ) {
		BT_MCP_Yolo_Night::revoke_provider_ack();
	}
}
add_action( 'deactivated_plugin', 'bt_mcp_yolo_provider_deactivated' );
require_once BT_MCP_DIR . 'includes/class-bt-mcp-mail-hold.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-lifecycle.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-presets.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-onboarding.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-undo.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-queue.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-registry.php';
require_once BT_MCP_DIR . 'includes/class-bt-mcp-server.php';

if ( is_admin() ) {
	require_once BT_MCP_DIR . 'includes/class-bt-mcp-activity.php';
	require_once BT_MCP_DIR . 'includes/admin/class-bt-mcp-admin.php';
	require_once BT_MCP_DIR . 'includes/admin/class-bt-mcp-admin-screen.php';
	require_once BT_MCP_DIR . 'includes/admin/class-bt-mcp-admin-approvals.php';
}

/**
 * Activation: create audit table, pin the connecting user to whoever activates.
 */
/**
 * Schema v9: the approval queue gains the password column, and the one
 * allowed account moves into the account list.
 * Schema v7: the approval queue gains the row type for held emails.
 * Schema v6: the approval queue keeps the credential scope so an approved
 * replay stays within the original password's limit.
 * Schema v5 (0.2.2): undo restore_hint becomes LONGTEXT.
 * Schema v4 (scoped credentials): the seat table gains app_password_uuid.
 * Schema v3 (Smart mode): audit, undo ledger and approval queue tables, and
 * the one-time mode migration. A stored 'yolo' with no owner ack becomes
 * 'smart': the old admin form stored 'yolo' as its default, so the value
 * alone does not prove the owner chose it.
 */
function bt_mcp_upgrade_schema() {
	BT_MCP_Audit::create_table();
	BT_MCP_Undo::create_table();
	BT_MCP_Queue::create_table();
	BT_MCP_Presets::create_table();
	BT_MCP_Presets::migrate_existing();
	if ( 'yolo' === get_option( 'bt_mcp_mode', '' ) && ! BT_MCP_Capabilities::yolo_acked() ) {
		update_option( 'bt_mcp_mode', 'smart' );
		BT_MCP_Audit::log( 'bt-mcp/admin-mode', array( 'key' => 'bt_mcp_mode' ), 'ok', 'migration yolo->smart (no ack)' );
	}
	if ( class_exists( 'BT_MCP_Accounts' ) ) {
		BT_MCP_Accounts::migrate();
	}
	$has_scope = BT_MCP_Queue::has_scope_column();
	$has_type  = method_exists( 'BT_MCP_Queue', 'has_type_column' ) && BT_MCP_Queue::has_type_column();
	$has_after = method_exists( 'BT_MCP_Undo', 'has_after_sha_column' ) && BT_MCP_Undo::has_after_sha_column();
	$has_apppw = method_exists( 'BT_MCP_Queue', 'has_app_password_column' ) && BT_MCP_Queue::has_app_password_column();
	$target    = '7';
	if ( $has_scope && $has_type && $has_after && $has_apppw ) {
		$target = '9';
	} elseif ( $has_scope && $has_type && $has_after ) {
		$target = '8';
	} elseif ( ! $has_scope || ! $has_type ) {
		$target = $has_scope ? '6' : '5';
	}
	if ( '9' !== $target ) {
		BT_MCP_Audit::log( 'bt-mcp/schema', array( 'version' => $target ), 'error', 'upgrade incomplete: pending queue scope/type or undo after-state column missing' );
	}
	$prev_db = (string) get_option( 'bt_mcp_db_version', '' );
	if ( ( '' !== $prev_db && version_compare( $prev_db, '9', '<' ) ) || false !== get_option( 'bt_mcp_admin_autonomy', false ) ) {
		update_option( 'bt_mcp_upgraded_from_legacy', '1', false );
	}
	update_option( 'bt_mcp_db_version', $target );
}

function bt_mcp_activate() {
	bt_mcp_upgrade_schema();
	// Never store 0: WP-CLI activation without --user has no current user, and a
	// stored 0 would block every later re-pin. An unset or 0 pin is re-pinned on
	// the next activation by a real user; until then the transport gate denies all.
	$uid = (int) get_current_user_id();
	if ( $uid > 0 ) {
		if ( (int) get_option( 'bt_mcp_connecting_user', 0 ) <= 0 ) {
			update_option( 'bt_mcp_connecting_user', $uid );
		}
		if ( (int) get_option( 'bt_mcp_admin_user', 0 ) <= 0 ) {
			update_option( 'bt_mcp_admin_user', $uid );
		}
	}
}
register_activation_hook( __FILE__, 'bt_mcp_activate' );

/**
 * Deactivation: unschedule the plugin's jobs, keep every record. A
 * re-activated plugin must find its audit log, undo ledger, approvals and
 * seats untouched.
 */
register_deactivation_hook( __FILE__, array( 'BT_MCP_Lifecycle', 'deactivate' ) );

/**
 * Boot after all plugins load so the mcp-adapter (if present) is ready.
 */
function bt_mcp_boot() {
	// Schema upgrade (v2: audit `target`; v3: undo + pending tables; v5:
	// undo restore_hint LONGTEXT; v6: pending queue keeps credential scope;
	// v7: pending queue row type for held emails; v9: queue password column
	// and the allowed-account list); dbDelta is idempotent.
	if ( '9' !== (string) get_option( 'bt_mcp_db_version', '1' ) ) {
		bt_mcp_upgrade_schema();
	}
	BT_MCP_Modules::init();
	add_action( 'deleted_user', array( 'BT_MCP_Lifecycle', 'clear_user_transients' ) );
	BT_MCP_Accounts::init();
	BT_MCP_Server::init();
	if ( is_admin() ) {
		BT_MCP_Admin::init();
		BT_MCP_Admin_Screen::init();
		BT_MCP_Activity::init();
		BT_MCP_Admin_Approvals::init();
		BT_MCP_Onboarding::init();
	}
}
add_action( 'plugins_loaded', 'bt_mcp_boot' );
// Second-part recovery writes posts, which needs the functionality constants
// (WordPress defines those after plugins_loaded). Init is the first hook after.
add_action( 'init', array( 'BT_MCP_Change_Guard', 'after_load_recovery' ), -9999 );

/**
 * Cron runner for a scheduled headless restore (wp_restore_snapshot). The
 * handler file loads only when the event fires.
 *
 * @param string $pre_nonce Pre-restore snapshot nonce that owns the job.
 */
function bt_mcp_snapshot_restore_cron( $pre_nonce ) {
	require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots-write.php';
	bt_mcp_snapshot_run_restore( $pre_nonce );
}
add_action( 'bt_mcp_snapshot_run_restore', 'bt_mcp_snapshot_restore_cron' );
