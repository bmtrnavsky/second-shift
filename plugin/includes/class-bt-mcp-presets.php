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

	/** Replay override set by queue approval so a parked call keeps its original credential scope. */
	private static $scope_override = null;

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
	 * Credential scope per preset: what a credential bound to a seat may do
	 * across the whole server, independent of the user's role.
	 *
	 * This is the agency half of the feature: hand a client a read-only or
	 * content-only Application Password and a prompt-injected or buggy agent
	 * cannot reach users, plugins, themes, settings or the site itself, even
	 * though the WordPress user technically can. Scope never widens access —
	 * it is applied on top of the capability gates — and an unbound
	 * credential keeps the previous behaviour ('full').
	 *
	 * @var array<string,string> Preset id => scope.
	 */
	const SCOPE_BY_PRESET = array(
		'admin'       => 'full',
		'editor'      => 'content',
		'author'      => 'content',
		'contributor' => 'content',
		'subscriber'  => 'read',
	);

	/**
	 * Catalog domains a 'content' credential may touch. Everything else
	 * (users, plugins, appearance, system, rest, cache, snippets, backups,
	 * abilities, audit, seo) is refused.
	 *
	 * @var string[]
	 */
	const CONTENT_DOMAINS = array(
		'posts',
		'pages',
		'taxonomy',
		'comments',
		'media',
		'blocks',
		'revisions',
		'cpt',
		'meta',
		'search',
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
			app_password_uuid varchar(64) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			expires_at datetime NULL DEFAULT NULL,
			revoked tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash),
			KEY user_id (user_id),
			KEY app_password_uuid (app_password_uuid)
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
		// Read the new row id before anything else touches $wpdb: the audit
		// insert below has its own insert_id, and bind/list need the real one.
		$seat_id = (int) $wpdb->insert_id;
		BT_MCP_Audit::log( 'bt-mcp/preset-mint', array( 'user_id' => $user_id ), 'ok', 'preset=' . $preset . ' row=' . $seat_id );
		return array(
			'id'      => $seat_id,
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
		$rows = $wpdb->get_results( 'SELECT id, user_id, preset, app_password_uuid, created_by, created_at, revoked FROM ' . self::table() . ' WHERE revoked = 0 ORDER BY id DESC', ARRAY_A );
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
		$connecting = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::first_user_id() : (int) get_option( 'bt_mcp_connecting_user', 0 );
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
		$seat_id = (int) $wpdb->insert_id;
		BT_MCP_Audit::log( 'bt-mcp/preset-migrate', array( 'user_id' => $connecting ), 'ok', 'preset=' . $preset . ' row=' . $seat_id );
		return array(
			'migrated' => true,
			'id'       => $seat_id,
			'user_id'  => $connecting,
			'preset'   => $preset,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Scoped credentials (per-preset Application Passwords)               */
	/* ------------------------------------------------------------------ */

	/**
	 * Scope a preset hands to a bound credential.
	 *
	 * @param string $preset Preset id.
	 * @return string 'full', 'content' or 'read'; 'full' for anything unknown.
	 */
	public static function scope_for_preset( $preset ) {
		$preset = (string) $preset;
		return isset( self::SCOPE_BY_PRESET[ $preset ] ) ? self::SCOPE_BY_PRESET[ $preset ] : 'full';
	}

	/**
	 * Human-readable scope table for the admin screen and docs.
	 *
	 * @return array<string,string> Preset id => scope.
	 */
	public static function scopes() {
		return self::SCOPE_BY_PRESET;
	}

	/**
	 * Scope of the credential that authenticated the current request.
	 *
	 * Reads the Application Password UUID WordPress authenticated with. No
	 * Application Password (cron, WP-CLI, a direct call in a test) or an
	 * unbound password means 'full': scope is opt-in, it never appears by
	 * accident. Binding a password is the only way to narrow it.
	 *
	 * @return string 'full', 'content' or 'read'.
	 */
	public static function request_scope() {
		if ( null !== self::$scope_override ) {
			return self::$scope_override;
		}
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return 'full';
		}
		$scope = self::scope_for_app_password( $uuid );
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'request_limit' ) ) {
			$scope = self::stricter_scope( $scope, BT_MCP_Accounts::request_limit() );
		}
		return $scope;
	}

	/**
	 * The tighter of two credential scopes; '' means no limit.
	 *
	 * @param string $a First scope.
	 * @param string $b Second scope, or '' for none.
	 * @return string
	 */
	public static function stricter_scope( $a, $b ) {
		$rank = array( 'read' => 1, 'content' => 2, 'full' => 3 );
		$a    = isset( $rank[ $a ] ) ? (string) $a : 'read';
		if ( '' === (string) $b ) {
			return $a;
		}
		$b = isset( $rank[ $b ] ) ? (string) $b : 'read';
		return $rank[ $b ] < $rank[ $a ] ? $b : $a;
	}

	/**
	 * Override the request scope while an approved queue row replays, then
	 * clear it again with null. Unknown values fail closed as 'read'.
	 *
	 * @param string|null $scope full, content, read or null to clear.
	 */
	public static function set_scope_override( $scope ) {
		if ( null === $scope ) {
			self::$scope_override = null;
			return;
		}
		self::$scope_override = in_array( $scope, array( 'full', 'content', 'read' ), true ) ? (string) $scope : 'read';
	}

	/**
	 * Scope of one Application Password UUID.
	 *
	 * @param string $uuid Application Password UUID.
	 * @return string 'full' when the password is not bound to a live seat.
	 */
	public static function scope_for_app_password( $uuid ) {
		global $wpdb;
		$uuid = strtolower( trim( (string) $uuid ) );
		if ( '' === $uuid ) {
			return 'full';
		}
		$preset = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT preset FROM ' . self::table() . ' WHERE app_password_uuid = %s AND revoked = 0 ORDER BY id DESC LIMIT 1',
				$uuid
			)
		);
		if ( ! is_string( $preset ) || '' === $preset ) {
			return 'full';
		}
		return self::scope_for_preset( $preset );
	}

	/**
	 * Bind (or clear) the Application Password a seat's scope applies to.
	 *
	 * D4: like every seat change, this needs the explicit confirmation.
	 * The UUID must belong to the seat's own user, so a manager cannot scope
	 * someone else's credential, and one password can back only one live
	 * seat. An empty UUID clears the binding, returning that credential to
	 * full access.
	 *
	 * @param int    $id      Seat row id.
	 * @param string $uuid    Application Password UUID, or '' to clear.
	 * @param bool   $confirm Explicit are-you-sure confirmation.
	 * @return array|WP_Error array( id, user_id, preset, scope, bound ) or error.
	 */
	public static function bind_app_password( $id, $uuid, $confirm ) {
		$id   = (int) $id;
		$uuid = strtolower( trim( (string) $uuid ) );

		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-bind', array( 'id' => $id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Binding a credential needs manage_options.', array( 'status' => 403 ) );
		}
		if ( true !== $confirm ) {
			BT_MCP_Audit::log( 'bt-mcp/preset-bind', array( 'id' => $id ), 'denied', 'bt_mcp_confirm_required' );
			return new WP_Error( 'bt_mcp_confirm_required', 'Tick the are-you-sure confirmation to change this binding. Nothing changed.', array( 'status' => 409 ) );
		}

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
		if ( ! $row || ! empty( $row['revoked'] ) ) {
			return new WP_Error( 'bt_mcp_bad_seat', 'No live seat with that id. Nothing changed.', array( 'status' => 404 ) );
		}

		if ( '' !== $uuid ) {
			if ( ! self::valid_uuid( $uuid ) ) {
				BT_MCP_Audit::log( 'bt-mcp/preset-bind', array( 'id' => $id ), 'denied', 'bt_mcp_bad_app_password_uuid' );
				return new WP_Error( 'bt_mcp_bad_app_password_uuid', 'That is not an Application Password UUID.', array( 'status' => 400 ) );
			}
			$user_id = (int) $row['user_id'];
			if ( ! self::uuid_belongs_to( $user_id, $uuid ) ) {
				BT_MCP_Audit::log( 'bt-mcp/preset-bind', array( 'id' => $id, 'user_id' => $user_id ), 'denied', 'bt_mcp_bad_app_password_uuid owner=' . $user_id );
				return new WP_Error( 'bt_mcp_bad_app_password_uuid', 'That Application Password does not belong to the seat user.', array( 'status' => 400 ) );
			}
			$other = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE app_password_uuid = %s AND revoked = 0 AND id <> %d',
					$uuid,
					$id
				)
			);
			if ( $other > 0 ) {
				BT_MCP_Audit::log( 'bt-mcp/preset-bind', array( 'id' => $id ), 'denied', 'bt_mcp_uuid_in_use row=' . $other );
				return new WP_Error( 'bt_mcp_uuid_in_use', 'That Application Password already backs seat ' . $other . '. Revoke or clear that seat first.', array( 'status' => 409 ) );
			}
		}

		$ok = $wpdb->update( self::table(), array( 'app_password_uuid' => $uuid ), array( 'id' => $id ) );
		if ( false === $ok ) {
			return new WP_Error( 'bt_mcp_preset_store_failed', 'The binding could not be stored. Nothing changed.', array( 'status' => 500 ) );
		}
		$scope = self::scope_for_preset( (string) $row['preset'] );
		BT_MCP_Audit::log(
			'bt-mcp/preset-bind',
			array( 'id' => $id ),
			'ok',
			'row=' . $id . ' scope=' . $scope . ' bound=' . ( '' !== $uuid ? 'yes' : 'no' )
		);
		return array(
			'id'      => $id,
			'user_id' => (int) $row['user_id'],
			'preset'  => (string) $row['preset'],
			'scope'   => $scope,
			'bound'   => '' !== $uuid,
		);
	}

	/**
	 * Whether a string is a canonical Application Password UUID.
	 *
	 * @param string $uuid Candidate.
	 * @return bool
	 */
	public static function valid_uuid( $uuid ) {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', (string) $uuid );
	}

	/**
	 * Whether a UUID is one of a user's Application Passwords.
	 *
	 * Fails closed when core's password store is unavailable.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    UUID (lower case).
	 * @return bool
	 */
	private static function uuid_belongs_to( $user_id, $uuid ) {
		if ( ! class_exists( 'WP_Application_Passwords' ) || ! method_exists( 'WP_Application_Passwords', 'get_user_application_passwords' ) ) {
			return false;
		}
		foreach ( (array) WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
			if ( isset( $item['uuid'] ) && strtolower( (string) $item['uuid'] ) === $uuid ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Short display form of a bound UUID: last block only. The UUID is not a
	 * secret, but the screen does not need to print it in full.
	 *
	 * @param string $uuid UUID.
	 * @return string
	 */
	public static function mask_uuid( $uuid ) {
		$uuid = (string) $uuid;
		if ( strlen( $uuid ) < 4 ) {
			return '';
		}
		return '…' . substr( $uuid, -4 );
	}
}
