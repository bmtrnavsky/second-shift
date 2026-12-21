<?php
/**
 * BT-MCP access presets (Presets Spec, Second Shift free tier).
 *
 * CORE RULE: every user gets everything their WordPress role allows,
 * presets and abilities alike. Enforcement is always WordPress
 * capabilities (gate-1 cap + the dangerous admin pin + each handler's
 * object checks + each ability's own permission_callback). Presets never
 * grant more than the role allows and never carry their own tool lists.
 *
 * - D1: seat records live in a real table (wp_bt_mcp_tokens), created now.
 * - D2: on first upgrade the pinned connecting user is migrated: preset
 *   'admin' when they are the designated admin user, else 'editor'.
 * - D3: any user with manage_options may assign, but only with an explicit
 *   are-you-sure confirmation ($confirm true).
 * - D4: revokes (deletes) always require the explicit confirmation too.
 * - D5: v1 ships fixed templates that mirror WordPress roles. Anything not
 *   in the template list (custom per-tool allowlists) is refused.
 * - D6: abilities follow role caps automatically: the bridge runs each
 *   ability's own permission check, so no preset config exists for them.
 * - D7: bt-mcp/search-tools lists strictly what the caller may run, plus a
 *   hidden count (implemented in BT_MCP_Registry::search_tools()).
 * - D8: presets are free. Nothing here checks a licence or a plan.
 *
 * Transport is unchanged: only Application Passwords reach the tools
 * (CONTRACTS.md section 2, frozen). Token rows are seat/assignment records
 * bound to WP users, not bearer credentials, so mint() returns the secret
 * once for the owner's records and stores only its sha256 hash.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Presets {

	/**
	 * Fixed v1 templates: each mirrors a WordPress role (D5). The preset
	 * carries no tool list; the effective tool set is whatever the role's
	 * capabilities allow through the normal gates (CORE RULE).
	 *
	 * @var array Preset id => WP role.
	 */
	const TEMPLATES = array(
		'admin'       => 'administrator',
		'editor'      => 'editor',
		'author'      => 'author',
		'contributor' => 'contributor',
		'subscriber'  => 'subscriber',
	);

	/**
	 * @return string Tokens table name.
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bt_mcp_tokens';
	}

	/**
	 * Create or upgrade the tokens table (D1). No-op where dbDelta is
	 * unavailable (harness); the CRUD below works against the same table
	 * name through $wpdb wherever it exists.
	 */
	public static function create_table() {
		if ( ! function_exists( 'dbDelta' ) ) {
			return;
		}
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			preset varchar(20) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			expires_at datetime NULL DEFAULT NULL,
			revoked tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY user_id (user_id)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Whether a preset id is a shipped template (D5: no custom allowlists).
	 *
	 * @param string $preset Preset id.
	 * @return bool
	 */
	public static function valid_preset( $preset ) {
		return isset( self::TEMPLATES[ (string) $preset ] );
	}

	/**
	 * Preset ids, in privilege order.
	 *
	 * @return string[]
	 */
	public static function preset_ids() {
		return array_keys( self::TEMPLATES );
	}

	/**
	 * Preset that mirrors a WP role slug. Unknown roles fall back to the
	 * least-privilege template rather than inventing access.
	 *
	 * @param string $role Role slug.
	 * @return string Preset id.
	 */
	public static function preset_for_role( $role ) {
		$role = (string) $role;
		foreach ( self::TEMPLATES as $preset => $mapped ) {
			if ( $role === $mapped ) {
				return $preset;
			}
		}
		return 'subscriber';
	}

	/**
	 * Preset that mirrors a user (CORE RULE + D2).
	 *
	 * The designated admin user is always 'admin'. Everyone else gets the
	 * template of their highest-privilege role; a user with no recognised
	 * role reports 'subscriber'. This is descriptive: enforcement stays in
	 * the capability gates, so the answer can never widen access.
	 *
	 * @param int $user_id User ID.
	 * @return string|false Preset id, or false for an unknown user.
	 */
	public static function preset_for_user( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}
		if ( $user_id === (int) BT_MCP_Capabilities::admin_user_id() ) {
			return 'admin';
		}
		$roles = isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : array();
		foreach ( self::preset_ids() as $preset ) {
			if ( in_array( self::TEMPLATES[ $preset ], $roles, true ) ) {
				return $preset;
			}
		}
		return 'subscriber';
	}

	/**
	 * Mint a seat record for a user (D3).
	 *
	 * Any user holding manage_options may assign (not just the designated
	 * admin), but only with $confirm true: the admin screen's are-you-sure
	 * checkbox. Refusals write an audit row and change nothing.
	 *
	 * @param int    $user_id User to seat.
	 * @param string $preset  Template id (D5: must be a shipped template).
	 * @param bool   $confirm Explicit are-you-sure confirmation.
	 * @return array|WP_Error array( id, user_id, preset ), or error.
	 */
	public static function mint( $user_id, $preset, $confirm ) {
		$user_id = (int) $user_id;
		$preset  = (string) $preset;
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-mint', array( 'user_id' => $user_id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Assigning a preset needs manage_options.', array( 'status' => 403 ) );
		}
		if ( true !== $confirm ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-mint', array( 'user_id' => $user_id ), 'denied', 'bt_mcp_confirm_required preset=' . $preset );
			return new WP_Error( 'bt_mcp_confirm_required', 'Tick the are-you-sure confirmation to assign this preset. Nothing was assigned.', array( 'status' => 409 ) );
		}
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'bt_mcp_bad_user', 'That user does not exist. Nothing was assigned.', array( 'status' => 400 ) );
		}
		if ( ! self::valid_preset( $preset ) ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-mint', array( 'user_id' => $user_id ), 'denied', 'bt_mcp_bad_preset preset=' . $preset );
			return new WP_Error( 'bt_mcp_bad_preset', 'Unknown preset "' . $preset . '". v1 ships fixed role templates only; custom allowlists are not supported. Nothing was assigned.', array( 'status' => 400 ) );
		}
		global $wpdb;
		if ( function_exists( 'random_bytes' ) ) {
			try {
				$secret = bin2hex( random_bytes( 32 ) );
			} catch ( Exception $e ) {
				$secret = '';
			}
		} else {
			$secret = '';
		}
		if ( '' === $secret ) {
			$secret = hash( 'sha256', microtime( true ) . '|' . $user_id . '|' . wp_salt( 'auth' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- seat table is ours; $wpdb->insert() escapes every value.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'token_hash' => hash( 'sha256', $secret ),
				'user_id'    => $user_id,
				'preset'     => $preset,
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql' ),
				'revoked'    => 0,
			)
		);
		if ( false === $ok ) {
			return new WP_Error( 'bt_mcp_preset_store_failed', 'The seat record could not be stored. Nothing was assigned.', array( 'status' => 500 ) );
		}
		BT_MCP_Audit::log( 'bt-mcp/preset-mint', array( 'user_id' => $user_id ), 'ok', 'preset=' . $preset . ' row=' . (int) $wpdb->insert_id );
		return array(
			'id'      => (int) $wpdb->insert_id,
			'user_id' => $user_id,
			'preset'  => $preset,
			'token'   => $secret,
		);
	}

	/**
	 * Revoke a seat record (D4: deletes always ask).
	 *
	 * The explicit confirmation is required from everyone, including the
	 * designated admin. The row is kept and flagged revoked so the audit
	 * trail stays complete.
	 *
	 * @param int  $id      Seat row id.
	 * @param bool $confirm Explicit are-you-sure confirmation.
	 * @return true|WP_Error
	 */
	public static function revoke( $id, $confirm ) {
		$id = (int) $id;
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-revoke', array(), 'denied', 'bt_mcp_forbidden row=' . $id );
			return new WP_Error( 'bt_mcp_forbidden', 'Revoking a preset needs manage_options.', array( 'status' => 403 ) );
		}
		if ( true !== $confirm ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-revoke', array(), 'denied', 'bt_mcp_confirm_required row=' . $id );
			return new WP_Error( 'bt_mcp_confirm_required', 'Tick the are-you-sure confirmation to revoke this seat. Nothing was revoked.', array( 'status' => 409 ) );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- self::table() is $wpdb->prefix plus a constant; the id is bound by prepare(); seat rows are read live.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'bt_mcp_bad_seat', 'No such seat record. Nothing was revoked.', array( 'status' => 404 ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- seat table is ours; $wpdb->update() escapes every value; a write is never cached.
		$ok = $wpdb->update( self::table(), array( 'revoked' => 1 ), array( 'id' => $id ) );
		if ( false === $ok ) {
			return new WP_Error( 'bt_mcp_preset_store_failed', 'The seat record could not be revoked. Nothing was revoked.', array( 'status' => 500 ) );
		}
		BT_MCP_Audit::log( 'bt-mcp/preset-revoke', array( 'user_id' => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ), 'ok', 'row=' . $id );
		return true;
	}

	/**
	 * Live (unrevoked) seat rows, newest first. Hashes are never returned.
	 *
	 * @return array
	 */
	public static function list_seats() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- self::table() is $wpdb->prefix plus a constant; fixed query, no input; seat rows are read live.
		$rows = $wpdb->get_results( 'SELECT id, user_id, preset, created_by, created_at, revoked FROM ' . self::table() . ' WHERE revoked = 0 ORDER BY id DESC', ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( array_values( $rows ) as $row ) {
			$row = (array) $row;
			unset( $row['token_hash'] ); // Never leave this function.
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * First-upgrade migration (D2): seat the already-pinned connecting
	 * user. The designated admin user gets 'admin', anyone else 'editor'.
	 * Runs once: when the table holds no rows at all.
	 *
	 * @return array|WP_Error Seat row descriptor, or error.
	 */
	public static function migrate_existing() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- self::table() is $wpdb->prefix plus a constant; fixed query, no input; seat rows are read live.
		$have = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() );
		if ( $have > 0 ) {
			return array( 'migrated' => false, 'reason' => 'table-not-empty' );
		}
		$connecting = (int) get_option( 'bt_mcp_connecting_user', 0 );
		if ( $connecting <= 0 || ! get_userdata( $connecting ) ) {
			return new WP_Error( 'bt_mcp_no_connecting_user', 'No pinned connecting user to migrate.', array( 'status' => 400 ) );
		}
		$preset = $connecting === (int) BT_MCP_Capabilities::admin_user_id() ? 'admin' : 'editor';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- seat table is ours; $wpdb->insert() escapes every value.
		$ok     = $wpdb->insert(
			self::table(),
			array(
				'token_hash' => hash( 'sha256', 'migrated|' . $connecting . '|' . wp_salt( 'auth' ) ),
				'user_id'    => $connecting,
				'preset'     => $preset,
				'created_by' => 0,
				'created_at' => current_time( 'mysql' ),
				'revoked'    => 0,
			)
		);
		if ( false === $ok ) {
			return new WP_Error( 'bt_mcp_preset_store_failed', 'The migration seat could not be stored.', array( 'status' => 500 ) );
		}
		BT_MCP_Audit::log( 'bt-mcp/preset-migrate', array( 'user_id' => $connecting ), 'ok', 'preset=' . $preset . ' row=' . (int) $wpdb->insert_id );
		return array(
			'migrated' => true,
			'id'       => (int) $wpdb->insert_id,
			'user_id'  => $connecting,
			'preset'   => $preset,
		);
	}
}
