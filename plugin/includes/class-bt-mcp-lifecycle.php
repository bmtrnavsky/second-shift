<?php
/**
 * BT-MCP lifecycle: deactivation and uninstall cleanup.
 *
 * Deactivation stops the plugin's background work but keeps every record:
 * re-activating must find its audit log, undo ledger, approvals and seats
 * exactly where it left them.
 *
 * Uninstall removes everything the plugin created: the four tables (audit,
 * undo, approvals queue, seats), every bt_mcp_* option, and every bt_mcp_*
 * transient (including the rate-limit transients whose names carry a hash
 * suffix). It never touches the user's Application Passwords: those belong
 * to the user account, and WordPress exposes no "created by plugin" marker,
 * so revoking them is left to the owner (see docs/security/TRUSTED-PROXIES.md
 * and the uninstall note in readme.txt).
 *
 * Multisite: uninstall.php runs once for the network, so uninstall() visits
 * every site and cleans each one's prefix and options.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Lifecycle {

	/**
	 * Every CRON hook this plugin schedules. Clearing an unregistered hook is
	 * a no-op, so the list is safe on a site that never ran that feature.
	 *
	 * @var string[]
	 */
	const CRON_HOOKS = array(
		'bt_mcp_prune_audit_twice_daily',
		'bt_mcp_queue_digest_daily',
		'bt_mcp_snapshot_run_restore',
	);

	/**
	 * Tables created by the plugin, without the site prefix.
	 *
	 * @var string[]
	 */
	const TABLES = array(
		'bt_mcp_audit',
		'bt_mcp_undo',
		'bt_mcp_pending',
		'bt_mcp_tokens',
	);

	/**
	 * Options owned by the plugin. Anything not listed here is not ours and
	 * is left alone.
	 *
	 * @var string[]
	 */
	const OPTIONS = array(
		'bt_mcp_connecting_user',
		'bt_mcp_connecting_users',
		'bt_mcp_admin_user',
		'bt_mcp_app_password_uuid',
		'bt_mcp_mode',
		'bt_mcp_admin_autonomy',
		'bt_mcp_approvals',
		'bt_mcp_yolo_ack',
		'bt_mcp_queue_expiry_hours',
		'bt_mcp_queue_disabled',
		'bt_mcp_abilities_bridge',
		'bt_mcp_ability_policy',
		'bt_mcp_ability_policy_lock',
		'bt_mcp_extra_switches',
		'bt_mcp_yolo_switches',
		'bt_mcp_yolo_backup',
		'bt_mcp_yolo_backup_used',
		'bt_mcp_last_morning_report',
		'bt_mcp_change_lock',
		'bt_mcp_open_change',
		'bt_mcp_db_version',
		'bt_mcp_upgraded_from_legacy',
		'bt_mcp_snapshot_ledger',
		'bt_mcp_snapshot_before_update',
		'bt_mcp_snippet_backups',
		'bt_mcp_feedback',
		'bt_mcp_cache_site_purge_at',
	);

	/**
	 * Option families whose names end in a hash or a post id.
	 *
	 * @var string[]
	 */
	const OPTION_PREFIXES = array(
		'bt_mcp_appr_',
		'bt_mcp_undo_post_',
		'bt_mcp_precise_backups_',
	);

	/**
	 * Deactivation: unschedule the plugin's jobs and drop per-request
	 * transients, nothing else. All records survive.
	 */
	public static function deactivate() {
		self::clear_cron();
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( 'bt_mcp_snapshot_kicked' );
		}
	}

	/**
	 * Remove every scheduled event the plugin owns.
	 *
	 * @return string[] Hooks that were cleared (for tests and the audit trail).
	 */
	public static function clear_cron() {
		$cleared = array();
		foreach ( self::CRON_HOOKS as $hook ) {
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( $hook );
			}
			$cleared[] = $hook;
		}
		return $cleared;
	}

	/**
	 * Uninstall: tables, options, transients, crons. Idempotent, so a second
	 * run (or a run on a site that never activated) is harmless.
	 */
	public static function uninstall() {
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			// uninstall.php runs once for the whole network, so visit every site.
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
			return;
		}
		self::uninstall_site();
	}

	/**
	 * Remove everything the plugin stored on the current site.
	 */
	private static function uninstall_site() {
		global $wpdb;

		self::clear_cron();

		foreach ( self::TABLES as $name ) {
			$table = $wpdb->prefix . $name;
			// Table names are the plugin's own constants, never user input.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
		}

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		// Per-user look choice saved by the settings screen.
		if ( function_exists( 'delete_metadata' ) ) {
			delete_metadata( 'user', 0, 'bt_mcp_look', '', true );
		}

		foreach ( self::OPTION_PREFIXES as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall deletes our own dynamic option rows; the prefix is a constant escaped with esc_like().
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}

		self::delete_transients();
		self::delete_change_copies();
	}

	/**
	 * Remove temporary copies a crashed or unverified update left in
	 * wp-content.
	 */
	private static function delete_change_copies() {
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
		$dirs    = @glob( rtrim( (string) $content, '/\\' ) . '/bt-mcp-rollback-*', GLOB_ONLYDIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort cleanup.
		if ( ! $dirs ) {
			return;
		}
		if ( ! class_exists( 'BT_MCP_Change_Guard' ) && file_exists( __DIR__ . '/class-bt-mcp-change-guard.php' ) ) {
			require_once __DIR__ . '/class-bt-mcp-change-guard.php';
		}
		foreach ( $dirs as $dir ) {
			if ( class_exists( 'BT_MCP_Change_Guard' ) ) {
				BT_MCP_Change_Guard::remove_path( $dir );
			}
		}
	}

	/**
	 * Delete the per-user notice, error and token transients for one account.
	 * Hooked to deleted_user, so a deleted account's cached keys do not
	 * outlive the user enumeration that uninstall runs.
	 *
	 * @param int $user_id User id.
	 */
	public static function clear_user_transients( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! function_exists( 'delete_transient' ) ) {
			return;
		}
		foreach ( array( 'bt_mcp_activity_msg_', 'bt_mcp_activity_ok_', 'bt_mcp_decision_error_', 'bt_mcp_issued_token_' ) as $prefix ) {
			delete_transient( $prefix . $user_id );
		}
	}

	/**
	 * Delete every transient whose name starts with bt_mcp_.
	 *
	 * A LIKE delete covers the options table rows. Named transients and the
	 * per-user notice keys are also deleted through delete_transient(), because
	 * a persistent object cache keeps them out of the options table.
	 */
	private static function delete_transients() {
		global $wpdb;
		if ( function_exists( 'delete_transient' ) ) {
			$names = array( 'bt_mcp_screen_health', 'bt_mcp_snapshot_kicked', 'bt_mcp_orphan_sweep', 'bt_mcp_spectra_census' );
			if ( function_exists( 'get_users' ) ) {
				foreach ( (array) get_users( array( 'fields' => 'ID', 'number' => -1 ) ) as $user_id ) {
					$user_id = (int) ( is_object( $user_id ) && isset( $user_id->ID ) ? $user_id->ID : $user_id );
					self::clear_user_transients( $user_id );
				}
			}
			foreach ( array_unique( $names ) as $name ) {
				delete_transient( $name );
			}
			if ( ! class_exists( 'BT_MCP_Server' ) && file_exists( __DIR__ . '/class-bt-mcp-server.php' ) ) {
				require_once __DIR__ . '/class-bt-mcp-server.php';
			}
			if ( class_exists( 'BT_MCP_Server' ) ) {
				foreach ( BT_MCP_Server::DENY_CODES as $code ) {
					delete_transient( BT_MCP_Server::deny_rate_key( $code ) );
				}
			}
		}
		$options = $wpdb->options;
		$like    = $wpdb->esc_like( '_transient_bt_mcp_' ) . '%';
		$timeout = $wpdb->esc_like( '_transient_timeout_bt_mcp_' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$options} WHERE option_name LIKE %s OR option_name LIKE %s", $like, $timeout ) );
	}
}
