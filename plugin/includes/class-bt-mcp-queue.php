<?php
/**
 * Morning approval queue (Smart Mode Build Spec section 6).
 *
 * A parked call returns at once (202 bt_mcp_approval_pending). The row holds
 * the call's arguments encrypted (libsodium secretbox, key derived from
 * wp_salt('auth')); only a human admin request can approve or reject it.
 * No MCP tool reaches approve() or reject(): approval needs the designated
 * admin user, manage_options and the admin screen's nonce.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Queue {

	const CAP_PENDING     = 100;
	const DEFAULT_HOURS   = 48;  // D3.
	const MIN_HOURS       = 12;
	const MAX_HOURS       = 168;
	const RETENTION_DAYS  = 30;
	const EXPIRY_OPTION   = 'bt_mcp_queue_expiry_hours';
	const DIGEST_HOOK     = 'bt_mcp_queue_digest_daily';
	const APPROVED_HOURS  = 6;   // Window for the next step of an approved multi-step call.

	/**
	 * Set only by execute_approved() while it re-runs an approved call. The
	 * registry lets the matching rule through for exactly that binding.
	 *
	 * @var array|null
	 */
	private static $executing = null;

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bt_mcp_pending';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function create_table() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			type varchar(12) NOT NULL DEFAULT 'call',
			approval_id char(16) NOT NULL DEFAULT '',
			token_hash char(64) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			tool_name varchar(120) NOT NULL DEFAULT '',
			binding char(64) NOT NULL DEFAULT '',
			args_enc longtext NOT NULL,
			target varchar(190) NOT NULL DEFAULT '',
			rule varchar(8) NOT NULL DEFAULT '',
			reason varchar(255) NOT NULL DEFAULT '',
			mode varchar(8) NOT NULL DEFAULT '',
			scope varchar(8) NOT NULL DEFAULT 'full',
			app_password_uuid varchar(64) NOT NULL DEFAULT '',
			before_sha char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			status varchar(12) NOT NULL DEFAULT 'pending',
			decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
			decided_at datetime NULL DEFAULT NULL,
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			result_audit_id bigint(20) unsigned NOT NULL DEFAULT 0,
			undo_id bigint(20) unsigned NOT NULL DEFAULT 0,
			result text NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY approval_id (approval_id),
			KEY status (status),
			KEY binding (binding)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Whether the pending table has the credential scope column. The schema
	 * marker only advances when the ALTER succeeded.
	 *
	 * @return bool
	 */
	public static function has_scope_column() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a constant; the column name is a bound value.
		$col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'scope' ) );
		return 'scope' === $col;
	}

	/**
	 * Whether the pending table has the held-email type column.
	 *
	 * @return bool
	 */
	public static function has_type_column() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a constant; the column name is a bound value.
		$col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'type' ) );
		return 'type' === $col;
	}

	/**
	 * Whether the pending table has the Application Password column.
	 *
	 * @return bool
	 */
	public static function has_app_password_column() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a constant; the column name is a bound value.
		$col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'app_password_uuid' ) );
		return 'app_password_uuid' === $col;
	}

	/**
	 * Application Password UUID of the current request, or ''.
	 *
	 * @return string
	 */
	private static function current_app_password_uuid() {
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'current_uuid' ) ) {
			return (string) BT_MCP_Accounts::current_uuid();
		}
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		return is_string( $uuid ) ? strtolower( trim( $uuid ) ) : '';
	}

	/**
	 * Whether parking into the queue is possible (table writes and crypto).
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' ) && '1' !== (string) get_option( 'bt_mcp_queue_disabled', '' );
	}

	/**
	 * Expiry hours (12-168, default 48).
	 *
	 * @return int
	 */
	public static function expiry_hours() {
		$h = (int) get_option( self::EXPIRY_OPTION, self::DEFAULT_HOURS );
		return ( $h < self::MIN_HOURS || $h > self::MAX_HOURS ) ? self::DEFAULT_HOURS : $h;
	}

	/**
	 * Binding of a call: tool + canonical args (minus the token).
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return string
	 */
	public static function binding( $tool, $args ) {
		unset( $args['approval_token'], $args['untrusted_ack'] );
		ksort( $args );
		return hash( 'sha256', $tool . '|' . wp_json_encode( $args ) );
	}

	/**
	 * 32-byte key from the auth salt.
	 *
	 * @return string
	 */
	private static function key() {
		return hash( 'sha256', 'bt-mcp-queue|' . wp_salt( 'auth' ), true );
	}

	/**
	 * Encrypt args.
	 *
	 * @param array $args Args.
	 * @return string|false base64(nonce . box)
	 */
	public static function encrypt( $args ) {
		if ( ! self::available() ) {
			return false;
		}
		$nonce = random_bytes( 24 );
		$json  = wp_json_encode( $args );
		if ( false === $json ) {
			return false;
		}
		return base64_encode( $nonce . sodium_crypto_secretbox( $json, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext.
	}

	/**
	 * Decrypt args; null when the key no longer opens the box.
	 *
	 * @param string $blob Blob.
	 * @return array|null
	 */
	public static function decrypt( $blob ) {
		$raw = base64_decode( (string) $blob, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary ciphertext.
		if ( false === $raw || strlen( $raw ) < 25 || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), self::key() );
		if ( false === $plain ) {
			return null;
		}
		$args = json_decode( $plain, true );
		return is_array( $args ) ? $args : null;
	}

	/**
	 * Fresh before-state hash of the call's target (stale check).
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return string
	 */
	public static function target_sha( $tool, $args ) {
		$sha = self::fresh_target_sha( $tool, $args );
		return is_wp_error( $sha ) ? 'capture_failed' : $sha;
	}

	/**
	 * Fresh before-state hash, or the plain reason it cannot be read (a
	 * missing tool file or plugin is not a changed target).
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return string|WP_Error
	 */
	public static function fresh_target_sha( $tool, $args ) {
		$hashes = self::fresh_target_shas( $tool, $args );
		return is_wp_error( $hashes ) ? $hashes : (string) $hashes[0];
	}

	/**
	 * Hashes a stamped row may carry: the real target hash first, plus the
	 * older redacted-state hash so rows parked before the fix still match.
	 * A snippet whose masked code changed cannot prove the hidden literal
	 * is untouched, so snippets accept only the real-target hash.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return string[]|WP_Error
	 */
	public static function fresh_target_shas( $tool, $args ) {
		$cap = BT_MCP_Undo::capture( $tool, $args );
		if ( is_wp_error( $cap ) ) {
			return $cap;
		}
		if ( is_array( $cap ) ) {
			$redacted = isset( $cap['redacted_sha'] ) ? (string) $cap['redacted_sha'] : BT_MCP_Undo::state_sha( $cap['state'] );
			$raw      = isset( $cap['state_sha'] ) ? (string) $cap['state_sha'] : $redacted;
			$catalog  = bt_mcp_get_tool_catalog();
			$snippets = isset( $catalog[ $tool ]['domain'] ) && 'snippets' === $catalog[ $tool ]['domain'];
			if ( $snippets || $raw === $redacted ) {
				return array( $raw );
			}
			return array_values( array_unique( array( $raw, $redacted ) ) );
		}
		$why = BT_MCP_Undo::capture_unavailable( $tool );
		if ( '' !== $why ) {
			return new WP_Error( 'bt_mcp_capture_missing', 'The plugin behind ' . $tool . ' is missing or inactive (' . $why . '), so the target state could not be read.' );
		}
		return array( 'none' );
	}

	/**
	 * Fresh hashes for a parked row. Rows parked while capture failed carry
	 * 'capture_failed', so any capture error other than a missing file or
	 * plugin still matches them for every rule; availability errors are
	 * reported plainly instead.
	 *
	 * @param array $row  Queue row.
	 * @param array $args Args.
	 * @return string[]|WP_Error
	 */
	public static function row_target_shas( $row, $args ) {
		$hashes = self::fresh_target_shas( (string) $row['tool_name'], $args );
		$plain  = array( 'bt_mcp_capture_missing', 'bt_mcp_litespeed_unavailable' );
		if ( is_wp_error( $hashes ) && ! in_array( $hashes->get_error_code(), $plain, true ) ) {
			return array( 'capture_failed' );
		}
		return $hashes;
	}

	/* ---------------------------------------------------------------- */
	/* Storage                                                          */
	/* ---------------------------------------------------------------- */

	/**
	 * @param string $where SQL after WHERE, with placeholders.
	 * @param array  $vals  Values.
	 * @return array|null
	 */
	private static function find( $where, $vals ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; $where is a fixed clause from this class (all callers pass literals) whose placeholders bind $vals; queue rows are read live.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT 1", $vals ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Row by approval id.
	 *
	 * @param string $approval_id 16 hex.
	 * @return array|null
	 */
	public static function get( $approval_id ) {
		if ( ! is_string( $approval_id ) || ! preg_match( '/^[0-9a-f]{16}$/', $approval_id ) ) {
			return null;
		}
		return self::find( 'approval_id = %s', array( $approval_id ) );
	}

	/**
	 * Update a row (by id) and verify by read-back.
	 *
	 * @param int   $id   Row id.
	 * @param array $data Columns.
	 * @return bool
	 */
	private static function update( $id, $data ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our table; $wpdb->update() escapes every value; a write is never cached.
		$ok = $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
		if ( false === $ok ) {
			return false;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); queue state is read live, never cached.
		$back = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		if ( ! is_array( $back ) ) {
			return false;
		}
		foreach ( $data as $key => $value ) {
			if ( (string) $back[ $key ] !== (string) $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Pending rows (status pending or stale).
	 *
	 * @param int $limit  Limit.
	 * @param int $offset Offset.
	 * @return array
	 */
	public static function pending( $limit = 100, $offset = 0 ) {
		global $wpdb;
		self::sweep();
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); queue state is read live, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status IN ('pending','stale') ORDER BY id ASC LIMIT %d OFFSET %d", max( 1, (int) $limit ), max( 0, (int) $offset ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count of pending rows (badge, cap, digest). Expired rows are left
	 * out even before the next sweep.
	 *
	 * @return int
	 */
	public static function pending_count() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; the cut-off is bound; the count is read live.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status IN ('pending','stale') AND expires_at > %s", gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Waiting-call count for the current screen viewer: everyone for the
	 * designated admin, only the viewer's own calls for any other account.
	 *
	 * @return int
	 */
	public static function pending_count_for_current_user() {
		$uid = (int) get_current_user_id();
		if ( $uid > 0 && class_exists( 'BT_MCP_Capabilities' ) && $uid === (int) BT_MCP_Capabilities::admin_user_id() ) {
			return self::pending_count();
		}
		$n = 0;
		foreach ( self::pending() as $row ) {
			if ( (int) $row['user_id'] === $uid ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Expire overdue rows (args wiped) and prune rows past retention.
	 * Approved multi-step rows expire too, and a row left executing past its
	 * window (a crash mid-run) fails with its args wiped: never replayed.
	 */
	public static function sweep() {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired', args_enc = '' WHERE status IN ('pending','stale','approved') AND expires_at < %s", $now ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'failed', args_enc = '', result = 'interrupted' WHERE status = 'executing' AND expires_at < %s", $now ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/* ---------------------------------------------------------------- */
	/* Agent side                                                       */
	/* ---------------------------------------------------------------- */

	/**
	 * Park one call. Same user + binding while pending returns the same row.
	 *
	 * @param string $tool    Tool.
	 * @param array  $args    Args (approval_token stripped).
	 * @param array  $verdict Classifier verdict.
	 * @param string $mode    Mode.
	 * @return array|WP_Error Row.
	 */
	public static function park( $tool, $args, $verdict, $mode ) {
		global $wpdb;
		unset( $args['approval_token'] );
		self::sweep();
		$user    = (int) get_current_user_id();
		$binding = self::binding( $tool, $args );
		$dup     = self::find( "user_id = %d AND binding = %s AND type = 'call' AND status IN ('pending','stale')", array( $user, $binding ) );
		if ( $dup ) {
			return $dup;
		}
		if ( self::pending_count() >= self::CAP_PENDING ) {
			return new WP_Error( 'bt_mcp_queue_full', 'The approval queue holds ' . self::CAP_PENDING . ' pending calls. Nothing was changed and nothing was parked. Stop and wait for the owner.', array( 'status' => 429 ) );
		}
		$enc = self::encrypt( $args );
		if ( false === $enc ) {
			return new WP_Error( 'bt_mcp_queue_unavailable', 'The approval queue cannot encrypt arguments on this site.', array( 'status' => 500 ) );
		}
		$approval_id = bin2hex( random_bytes( 8 ) );
		$scope       = ( class_exists( 'BT_MCP_Presets' ) && method_exists( 'BT_MCP_Presets', 'request_scope' ) ) ? BT_MCP_Presets::request_scope() : 'full';
		$scope       = in_array( $scope, array( 'full', 'content', 'read' ), true ) ? $scope : 'read';
		$row         = array(
			'type'            => 'call',
			'approval_id'     => $approval_id,
			'token_hash'      => hash( 'sha256', bin2hex( random_bytes( 24 ) ) ),
			'user_id'         => $user,
			'tool_name'       => substr( (string) $tool, 0, 120 ),
			'binding'         => $binding,
			'args_enc'        => $enc,
			'target'          => BT_MCP_Audit::target_summary( $args ),
			'rule'            => substr( (string) $verdict['rule'], 0, 8 ),
			'reason'          => substr( (string) $verdict['reason'], 0, 255 ),
			'mode'            => (string) $mode,
			'scope'           => $scope,
			'app_password_uuid' => self::current_app_password_uuid(),
			'before_sha'      => self::target_sha( $tool, $args ),
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + self::expiry_hours() * HOUR_IN_SECONDS ),
			'status'          => 'pending',
			'decided_by'      => 0,
			'attempts'        => 0,
			'result_audit_id' => 0,
			'undo_id'         => 0,
			'result'          => '',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our table.
		$ok = $wpdb->insert( self::table(), $row );
		if ( false === $ok ) {
			return new WP_Error( 'bt_mcp_queue_unavailable', 'The approval queue table could not be written.', array( 'status' => 500 ) );
		}
		$back = self::get( $approval_id );
		if ( ! $back || ! hash_equals( $binding, (string) $back['binding'] ) || $back['args_enc'] !== $enc ) {
			return new WP_Error( 'bt_mcp_write_mismatch', 'The parked call did not read back as written. Nothing was changed.', array( 'status' => 500 ) );
		}
		$still = self::parked_row_allowed( $back );
		if ( is_wp_error( $still ) ) {
			self::decline_row( (int) $back['id'], $still );
			return $still;
		}
		return $back;
	}

	/**
	 * Whether a just-parked row still belongs to an allowed account and
	 * password. A call already in flight when its account is removed must
	 * not leave a waiting row behind.
	 *
	 * @param array $row Queue row.
	 * @return true|WP_Error
	 */
	private static function parked_row_allowed( $row ) {
		if ( ! class_exists( 'BT_MCP_Accounts' ) || ! method_exists( 'BT_MCP_Accounts', 'approval_error' ) || ! method_exists( 'BT_MCP_Accounts', 'stored' ) ) {
			return true;
		}
		if ( null === BT_MCP_Accounts::stored() || '' === (string) $row['app_password_uuid'] ) {
			return true;
		}
		$still = BT_MCP_Accounts::approval_error( $row );
		return is_wp_error( $still ) ? $still : true;
	}

	/**
	 * Decline one queue row that can no longer be approved.
	 *
	 * @param int      $id    Row id.
	 * @param WP_Error $error Refusal.
	 */
	private static function decline_row( $id, $error ) {
		$ok = self::update(
			(int) $id,
			array(
				'status'     => 'rejected',
				'args_enc'   => '',
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'result'     => substr( 'declined: ' . $error->get_error_code(), 0, 1000 ),
			)
		);
		if ( ! $ok && class_exists( 'BT_MCP_Audit' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'error', 'waiting call not declined' );
		}
	}

	/**
	 * Record a call that ran without waiting, for the morning report: the
	 * rule that would have parked it, the args, and the audit and undo ids
	 * the run produced. Never blocks or fails the call (it already ran): a
	 * site without the crypto helpers just gets no row.
	 *
	 * @param string $tool      Tool.
	 * @param array  $args      Args (approval_token stripped).
	 * @param array  $verdict   Classifier verdict that would have parked it.
	 * @param string $mode      Mode.
	 * @param int    $audit_id  Audit row id.
	 * @param int    $undo_id   Undo ledger id (0 when nothing to undo).
	 * @return int|false Row id.
	 */
	public static function note( $tool, $args, $verdict, $mode, $audit_id, $undo_id ) {
		global $wpdb;
		unset( $args['approval_token'] );
		$enc = self::encrypt( $args );
		if ( false === $enc ) {
			return false;
		}
		$now  = gmdate( 'Y-m-d H:i:s' );
		$user = (int) get_current_user_id();
		$row  = array(
			'type'            => 'call',
			'approval_id'     => bin2hex( random_bytes( 8 ) ),
			'token_hash'      => hash( 'sha256', bin2hex( random_bytes( 24 ) ) ),
			'user_id'         => $user,
			'tool_name'       => substr( (string) $tool, 0, 120 ),
			'binding'         => self::binding( $tool, $args ),
			'args_enc'        => $enc,
			'target'          => BT_MCP_Audit::target_summary( $args ),
			'rule'            => substr( (string) $verdict['rule'], 0, 8 ),
			'reason'          => substr( (string) $verdict['reason'], 0, 255 ),
			'mode'            => (string) $mode,
			'app_password_uuid' => self::current_app_password_uuid(),
			'before_sha'      => '', // The undo ledger holds the before-state.
			'created_at'      => $now,
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + self::RETENTION_DAYS * DAY_IN_SECONDS ),
			'status'          => 'noted',
			'decided_by'      => $user,
			'decided_at'      => $now,
			'attempts'        => 1,
			'result_audit_id' => (int) $audit_id,
			'undo_id'         => (int) $undo_id,
			'result'          => 'ran without waiting; Smart would have asked',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our table.
		$ok = $wpdb->insert( self::table(), $row );
		return false === $ok ? false : (int) $wpdb->insert_id;
	}

	/**
	 * Store one held email message, encrypted, as a pending queue row of
	 * type email with rule H4. Returns false when the row cannot be saved.
	 *
	 * @param array  $atts      wp_mail() attributes.
	 * @param string $tool      Tool that was running.
	 * @param array  $call_args Arguments of the call that tried to send.
	 * @return bool
	 */
	public static function hold_email( $atts, $tool = '', $call_args = array() ) {
		global $wpdb;
		$atts    = is_array( $atts ) ? $atts : array();
		$files   = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		if ( is_string( $files ) ) {
			// wp_mail() accepts a newline-delimited string; store it as a list.
			$files = array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $files ) ), 'strlen' ) );
		} elseif ( ! is_array( $files ) ) {
			$files = array();
		}
		$message = array(
			'to'          => isset( $atts['to'] ) ? $atts['to'] : '',
			'subject'     => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
			'message'     => isset( $atts['message'] ) ? (string) $atts['message'] : '',
			'headers'     => isset( $atts['headers'] ) ? $atts['headers'] : array(),
			'attachments' => $files,
			'embeds'      => isset( $atts['embeds'] ) ? $atts['embeds'] : array(),
		);
		if ( self::pending_count() >= self::CAP_PENDING ) {
			return false;
		}
		$enc = self::encrypt( $message );
		if ( false === $enc ) {
			return false;
		}
		$approval_id = bin2hex( random_bytes( 8 ) );
		$scope       = ( class_exists( 'BT_MCP_Presets' ) && method_exists( 'BT_MCP_Presets', 'request_scope' ) ) ? BT_MCP_Presets::request_scope() : 'full';
		$scope       = in_array( $scope, array( 'full', 'content', 'read' ), true ) ? $scope : 'read';
		// Keep the call's binding so the owner's one-time code can be
		// redeemed by repeating that exact call.
		$binding     = '' !== (string) $tool ? self::binding( (string) $tool, (array) $call_args ) : hash( 'sha256', 'email|' . $approval_id );
		$row         = array(
			'type'            => 'email',
			'approval_id'     => $approval_id,
			'token_hash'      => hash( 'sha256', bin2hex( random_bytes( 24 ) ) ),
			'user_id'         => (int) get_current_user_id(),
			'tool_name'       => substr( (string) $tool, 0, 120 ),
			'binding'         => $binding,
			'args_enc'        => $enc,
			'target'          => __( 'Held email', 'bt-mcp' ),
			'rule'            => 'H4',
			'reason'          => __( 'Outgoing email held for your approval.', 'bt-mcp' ),
			'mode'            => (string) BT_MCP_Capabilities::mode(),
			'scope'           => $scope,
			'app_password_uuid' => self::current_app_password_uuid(),
			'before_sha'      => '',
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + self::expiry_hours() * HOUR_IN_SECONDS ),
			'status'          => 'pending',
			'decided_by'      => 0,
			'attempts'        => 0,
			'result_audit_id' => 0,
			'undo_id'         => 0,
			'result'          => '',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- direct write to the plugin's own approval table; never cached.
		if ( false === $wpdb->insert( self::table(), $row ) ) {
			return false;
		}
		$back = self::get( $approval_id );
		if ( ! $back || ! hash_equals( $enc, (string) $back['args_enc'] ) ) {
			return false;
		}
		$still = self::parked_row_allowed( $back );
		if ( is_wp_error( $still ) ) {
			self::decline_row( (int) $back['id'], $still );
			return false;
		}
		return true;
	}

	/**
	 * Atomically claim a pending held email for sending, so two requests
	 * cannot both dispatch it.
	 *
	 * @param int $id Row id.
	 * @return bool
	 */
	public static function claim_held_email( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table is prefix plus constant; row id is bound; state is read live.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'executing' WHERE id = %d AND type = 'email' AND status IN ('pending','stale') AND expires_at > %s", (int) $id, gmdate( 'Y-m-d H:i:s' ) ) );
		return 1 === (int) $n;
	}

	/**
	 * Held emails that expired without sending since a timestamp.
	 *
	 * @param int|null $since UTC timestamp (null: last day).
	 * @return int
	 */
	public static function expired_emails_count( $since = null ) {
		global $wpdb;
		$table = self::table();
		$since = null === $since ? time() - DAY_IN_SECONDS : (int) $since;
		$since = gmdate( 'Y-m-d H:i:s', $since );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table is prefix plus constant; cutoff is bound; count is read live.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE type = 'email' AND status = 'expired' AND expires_at >= %s", $since ) );
	}

	/**
	 * Waiting calls that expired without an answer since a timestamp.
	 *
	 * @param int $since UTC timestamp.
	 * @return int
	 */
	public static function expired_calls_count( $since ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table is prefix plus constant; cutoff is bound; count is read live.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE type = 'call' AND status = 'expired' AND expires_at >= %s", gmdate( 'Y-m-d H:i:s', (int) $since ) ) );
	}

	/**
	 * Noted rows (calls that ran in YOLO without waiting) since a timestamp.
	 *
	 * @param int $since UTC timestamp.
	 * @return array
	 */
	public static function noted_since( $since ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); queue state is read live, never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'noted' AND created_at >= %s ORDER BY id ASC LIMIT 200", gmdate( 'Y-m-d H:i:s', (int) $since ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count noted rows since a time, so a long list is never dropped quietly.
	 *
	 * @param int $since UTC timestamp.
	 * @return int
	 */
	public static function noted_count_since( $since ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); queue state is read live, never cached.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'noted' AND created_at >= %s", gmdate( 'Y-m-d H:i:s', (int) $since ) ) );
	}

	/**
	 * Settle a held email row after Send: executed or failed, args wiped.
	 *
	 * @param int    $id     Row id.
	 * @param bool   $sent   Whether wp_mail returned true.
	 * @param string $result Short result label.
	 * @return bool
	 */
	public static function settle_held_email( $id, $sent, $result ) {
		return self::update(
			(int) $id,
			array(
				'status'     => $sent ? 'executed' : 'failed',
				'args_enc'   => '',
				'decided_by' => (int) get_current_user_id(),
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'result'     => substr( (string) $result, 0, 1000 ),
			)
		);
	}

	/**
	 * Settle the held email row a one-time code was issued for after that
	 * call sends its email. Only that row, the asking account and its
	 * password are settled, so other held emails stay waiting.
	 *
	 * @param string $binding     Call binding.
	 * @param string $approval_id Queue row the token was issued for.
	 * @return int Rows settled.
	 */
	public static function settle_emails_for_binding( $binding, $approval_id = '' ) {
		global $wpdb;
		$binding     = (string) $binding;
		$approval_id = (string) $approval_id;
		if ( '' === $approval_id ) {
			return 0;
		}
		$table = self::table();
		$user  = (int) get_current_user_id();
		$uuid  = self::current_app_password_uuid();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefix plus constant; values are bound by prepare(); a write is never cached.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'executed', args_enc = '', decided_by = %d, decided_at = %s, result = 'sent with a one-time code' WHERE type = 'email' AND approval_id = %s AND binding = %s AND user_id = %d AND app_password_uuid = %s AND status IN ('pending','stale')", $user, gmdate( 'Y-m-d H:i:s' ), $approval_id, $binding, $user, $uuid ) );
		return (int) $n;
	}

	/**
	 * Noted rows: calls noted with note(), newest first.
	 *
	 * @param int $limit Max rows.
	 * @return array
	 */
	public static function noted( $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); queue state is read live, never cached.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'noted' ORDER BY id DESC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A );
	}

	/**
	 * Claim an approved (not yet final) row for this binding: a multi-step
	 * apply (restore apply 1 then apply 2) runs on one approval. Only a row
	 * inside its window is claimed, and the claim flips it approved ->
	 * executing in one conditional UPDATE, so each approval runs one step
	 * at a time and a crash mid-step leaves nothing replayable (the sweep
	 * fails an executing row once its window closes).
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @param string $rule Rule the call parks under now ('' = any).
	 * @return array|null The claimed row.
	 */
	public static function approved_open( $tool, $args, $rule = '' ) {
		global $wpdb;
		$row = self::find( "user_id = %d AND binding = %s AND status = 'approved' AND expires_at > %s", array( (int) get_current_user_id(), self::binding( $tool, $args ), gmdate( 'Y-m-d H:i:s' ) ) );
		if ( ! $row || ( '' !== $rule && $row['rule'] !== $rule ) ) {
			return null;
		}
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'approval_error' ) ) {
			$still = BT_MCP_Accounts::approval_error( $row );
			if ( is_wp_error( $still ) ) {
				self::update(
					(int) $row['id'],
					array(
						'status'     => 'rejected',
						'args_enc'   => '',
						'decided_at' => gmdate( 'Y-m-d H:i:s' ),
						'result'     => substr( 'declined: ' . $still->get_error_code(), 0, 1000 ),
					)
				);
				BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $row['approval_id'], 'tool' => $row['tool_name'] ), 'denied', $still->get_error_code() );
				return null;
			}
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'executing' WHERE id = %d AND status = 'approved'", (int) $row['id'] ) );
		if ( 1 !== (int) $n ) {
			return null;
		}
		$row['status'] = 'executing';
		return $row;
	}

	/**
	 * Pending or stale queue row for this exact call, if one exists.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return array|null
	 */
	private static function pending_row( $tool, $args ) {
		return self::find( "user_id = %d AND binding = %s AND type = 'call' AND status IN ('pending','stale')", array( (int) get_current_user_id(), self::binding( $tool, $args ) ) );
	}

	/**
	 * The error that stops a parked row from running when its target moved,
	 * or null when the stored before-state still matches. Read-only.
	 *
	 * @param array $row  Queue row.
	 * @param array $args Args.
	 * @return WP_Error|null
	 */
	private static function row_fresh_error( $row, $args ) {
		$fresh = self::row_target_shas( $row, $args );
		if ( is_wp_error( $fresh ) ) {
			return new WP_Error( $fresh->get_error_code(), $fresh->get_error_message() . ' Nothing was changed.', array( 'status' => 409 ) );
		}
		if ( ! in_array( (string) $row['before_sha'], $fresh, true ) ) {
			return new WP_Error( 'bt_mcp_approval_stale', 'The target changed since the call was held. The owner must confirm it again on the Approvals tab; this code stays used.', array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Read-only staleness check for a pending row behind an approval token.
	 * Mirrors the check close_by_binding() makes at run time.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return true|WP_Error
	 */
	public static function approval_fresh( $tool, $args ) {
		$row = self::pending_row( $tool, $args );
		if ( ! $row ) {
			return true;
		}
		$error = self::row_fresh_error( $row, $args );
		return null === $error ? true : $error;
	}

	/**
	 * Mark the pending row of a binding executed through the interactive
	 * Safe-mode token, so the morning queue does not run it twice. The
	 * token path gets the same stale-target confirmation as the screen
	 * path: when the target changed since parking, the row goes stale and
	 * a bt_mcp_approval_stale error is returned instead of executing.
	 *
	 * @param string $tool        Tool.
	 * @param array  $args        Args.
	 * @param string $approval_id Queue row the token was issued for ('' = any).
	 * @return true|WP_Error
	 */
	public static function close_by_binding( $tool, $args, $approval_id = '' ) {
		global $wpdb;
		if ( '' !== (string) $approval_id ) {
			$row = self::find( "user_id = %d AND approval_id = %s AND type = 'call' AND status IN ('pending','stale')", array( (int) get_current_user_id(), (string) $approval_id ) );
		} else {
			$row = self::pending_row( $tool, $args );
		}
		if ( ! $row ) {
			return true;
		}
		$table = self::table();
		$fresh = self::row_fresh_error( $row, $args );
		if ( null !== $fresh ) {
			if ( 'bt_mcp_approval_stale' !== $fresh->get_error_code() ) {
				BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $row['approval_id'], 'tool' => $tool ), 'error', $fresh->get_error_code() );
				return $fresh;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
			$n = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'stale' WHERE id = %d AND status IN ('pending','stale')", (int) $row['id'] ) );
			if ( 1 !== (int) $n ) {
				return self::lost_race( $row );
			}
			BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $row['approval_id'], 'tool' => $tool ), 'denied', 'bt_mcp_approval_stale' );
			return $fresh;
		}
		// Pending/stale -> executed in one conditional UPDATE: the find
		// above and this write are not atomic, so two token uses racing
		// each other (or racing a screen approve) must not both run the
		// call. Only the winner (one affected row) proceeds.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$n = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'executed', args_enc = '', decided_by = %d, decided_at = %s, result = 'executed through the interactive approval_token' WHERE id = %d AND status IN ('pending','stale')",
				(int) get_current_user_id(),
				gmdate( 'Y-m-d H:i:s' ),
				(int) $row['id']
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( 1 !== (int) $n ) {
			return self::lost_race( $row );
		}
		return true;
	}

	/**
	 * The find-then-update lost: another path settled the row between the
	 * find and the conditional UPDATE (0 affected rows), so this path
	 * must not run. Reports the row as no longer pending.
	 *
	 * @param array $row Row as found.
	 * @return WP_Error
	 */
	private static function lost_race( $row ) {
		$now = self::get( (string) $row['approval_id'] );
		$at  = $now && isset( $now['status'] ) ? (string) $now['status'] : 'gone';
		BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $row['approval_id'] ), 'denied', 'bt_mcp_approval_not_pending:' . $at );
		return new WP_Error( 'bt_mcp_approval_not_pending', 'That row is ' . $at . ' and cannot be closed by token.', array( 'status' => 409 ) );
	}

	/**
	 * Context of the approved call the registry is re-running, if any.
	 *
	 * @return array|null
	 */
	public static function executing() {
		return self::$executing;
	}

	/**
	 * Agent-facing row (wp_get_approval). Never the args.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function public_row( $row ) {
		return array(
			'approval_id'     => (string) $row['approval_id'],
			'tool'            => (string) $row['tool_name'],
			'target'          => (string) $row['target'],
			'rule'            => (string) $row['rule'],
			'reason'          => (string) $row['reason'],
			'status'          => (string) $row['status'],
			'created_at'      => (string) $row['created_at'],
			'expires_at'      => (string) $row['expires_at'],
			'decided_at'      => isset( $row['decided_at'] ) ? (string) $row['decided_at'] : '',
			'result'          => (string) $row['result'],
			'result_audit_id' => (int) $row['result_audit_id'],
			'undo_id'         => (int) $row['undo_id'],
		);
	}

	/* ---------------------------------------------------------------- */
	/* Owner side (admin screen only)                                   */
	/* ---------------------------------------------------------------- */

	/**
	 * Rule code of the pending row for this exact call, or ''.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return string
	 */
	public static function pending_rule( $tool, $args ) {
		$row = self::pending_row( $tool, $args );
		return $row ? (string) $row['rule'] : '';
	}

	/**
	 * Whether the current user may decide queue rows (D4: the designated
	 * admin user, with manage_options).
	 *
	 * @return true|WP_Error
	 */
	public static function can_decide() {
		$admin = BT_MCP_Capabilities::admin_user_id();
		if ( ! is_user_logged_in() || 0 === $admin || (int) get_current_user_id() !== $admin || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'bt_mcp_admin_only', __( 'Only the designated admin user can approve or decline waiting calls.', 'bt-mcp' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Reject one row (args wiped).
	 *
	 * @param string $approval_id Approval id.
	 * @return true|WP_Error
	 */
	public static function reject( $approval_id ) {
		global $wpdb;
		$can = self::can_decide();
		$row = self::get( $approval_id );
		if ( is_wp_error( $can ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-reject', array( 'id' => (string) $approval_id ), 'denied', $can->get_error_code() );
			return $can;
		}
		if ( ! $row || ! in_array( $row['status'], array( 'pending', 'stale' ), true ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-reject', array( 'id' => (string) $approval_id ), 'error', 'bt_mcp_approval_not_pending' );
			return new WP_Error( 'bt_mcp_approval_not_pending', __( 'That row is not pending.', 'bt-mcp' ), array( 'status' => 409 ) );
		}
		// Conditional update so a row that Send already claimed cannot be rejected too.
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table is prefix plus constant; id and time are bound; state is read live.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'rejected', args_enc = '', decided_by = %d, decided_at = %s WHERE id = %d AND status IN ('pending','stale')", (int) get_current_user_id(), gmdate( 'Y-m-d H:i:s' ), (int) $row['id'] ) );
		$ok      = 1 === (int) $changed;
		BT_MCP_Audit::log( 'bt-mcp/queue-reject', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), $ok ? 'ok' : 'error', 'approval=' . $row['approval_id'] . ' rule=' . $row['rule'] . ( $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', __( 'The rejection did not read back.', 'bt-mcp' ), array( 'status' => 500 ) );
	}

	/**
	 * Mark a row stale by approval id (target moved since parking).
	 *
	 * @param string $approval_id Approval id.
	 */
	public static function mark_stale( $approval_id ) {
		$row = self::get( $approval_id );
		if ( $row && in_array( $row['status'], array( 'pending', 'stale' ), true ) ) {
			self::update( (int) $row['id'], array( 'status' => 'stale' ) );
		}
	}

	/**
	 * Decline every waiting call for an account, optionally only those made
	 * by one Application Password. Used when an account is removed or its
	 * Application Password is deleted.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Application Password UUID, or '' for every call.
	 * @param string $result  Short result note.
	 * @return int|false Rows declined, or false when the database write failed.
	 */
	public static function decline_pending( $user_id, $uuid = '', $result = '' ) {
		global $wpdb;
		$table = self::table();
		$sql   = "UPDATE {$table} SET status = 'rejected', args_enc = '', decided_at = %s, result = %s WHERE user_id = %d AND status IN ('pending','stale','approved','failed')";
		$now   = gmdate( 'Y-m-d H:i:s' );
		$note  = substr( (string) $result, 0, 1000 );
		$user  = (int) $user_id;
		if ( '' === (string) $uuid ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefix plus a constant; all values are bound by prepare(); a write is never cached.
			$n = $wpdb->query( $wpdb->prepare( $sql, array( $now, $note, $user ) ) );
			return false === $n ? false : (int) $n;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefix plus a constant; all values are bound by prepare(); a write is never cached.
		$n = $wpdb->query( $wpdb->prepare( $sql . ' AND app_password_uuid = %s', array( $now, $note, $user, strtolower( trim( (string) $uuid ) ) ) ) );
		if ( false === $n ) {
			return false;
		}
		// A row with no recorded password (carried over from 1.0.2) cannot
		// be attributed: a password delete declines it too.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is prefix plus a constant; all values are bound by prepare(); a write is never cached.
		$m = $wpdb->query( $wpdb->prepare( $sql . " AND app_password_uuid = ''", array( $now, $note, $user ) ) );
		return false === $m ? false : (int) $n + (int) $m;
	}

	/**
	 * Refuse an approval when the asking account or its password is no longer
	 * allowed. Declines the row so it cannot be approved later either.
	 *
	 * @param array $row Queue row.
	 * @return true|WP_Error
	 */
	public static function account_approval_check( $row ) {
		if ( ! class_exists( 'BT_MCP_Accounts' ) || ! method_exists( 'BT_MCP_Accounts', 'approval_error' ) ) {
			return true;
		}
		$allowed = BT_MCP_Accounts::approval_error( $row );
		if ( ! is_wp_error( $allowed ) ) {
			return true;
		}
		self::update(
			(int) $row['id'],
			array(
				'status'     => 'rejected',
				'args_enc'   => '',
				'decided_by' => (int) get_current_user_id(),
				'decided_at' => gmdate( 'Y-m-d H:i:s' ),
				'result'     => substr( 'declined: ' . $allowed->get_error_code(), 0, 1000 ),
			)
		);
		BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $row['approval_id'], 'tool' => $row['tool_name'] ), 'denied', $allowed->get_error_code() );
		return $allowed;
	}

	/**
	 * Approve one row: stale check, then re-run the original call as the
	 * original user with every gate.
	 *
	 * @param string $approval_id   Approval id.
	 * @param bool   $confirm_stale Second confirm for a stale row.
	 * @return array|WP_Error Result summary.
	 */
	public static function approve( $approval_id, $confirm_stale = false ) {
		$can = self::can_decide();
		if ( is_wp_error( $can ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'denied', $can->get_error_code() );
			return $can;
		}
		self::sweep();
		$row = self::get( $approval_id );
		if ( ! $row ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'error', 'bt_mcp_approval_not_found' );
			return new WP_Error( 'bt_mcp_approval_not_found', 'No such waiting call.', array( 'status' => 404 ) );
		}
		$retry = 'failed' === $row['status'] && (int) $row['attempts'] < 2 && '' !== (string) $row['args_enc'];
		if ( ! in_array( $row['status'], array( 'pending', 'stale' ), true ) && ! $retry ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'error', 'bt_mcp_approval_not_pending:' . $row['status'] );
			return new WP_Error( 'bt_mcp_approval_not_pending', 'That row is ' . $row['status'] . ' and cannot be approved.', array( 'status' => 409 ) );
		}
		$still_allowed = self::account_approval_check( $row );
		if ( is_wp_error( $still_allowed ) ) {
			return $still_allowed;
		}
		$args = self::decrypt( $row['args_enc'] );
		if ( null === $args ) {
			self::update(
				(int) $row['id'],
				array(
					'status'   => 'failed',
					'args_enc' => '',
					'result'   => 'key_rotated',
				)
			);
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'error', 'key_rotated' );
			return new WP_Error( 'bt_mcp_key_rotated', 'The stored arguments can no longer be decrypted (the auth salt changed). The call has to be sent again.', array( 'status' => 409 ) );
		}
		$fresh = self::row_target_shas( $row, $args );
		if ( is_wp_error( $fresh ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), 'error', $fresh->get_error_code() );
			return new WP_Error( $fresh->get_error_code(), $fresh->get_error_message() . ' Nothing was run.', array( 'status' => 409 ) );
		}
		if ( ! in_array( (string) $row['before_sha'], $fresh, true ) && ! $confirm_stale ) {
			self::update( (int) $row['id'], array( 'status' => 'stale' ) );
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'denied', 'bt_mcp_approval_stale' );
			return new WP_Error( 'bt_mcp_approval_stale', 'The target changed since the call was held. Review the fresh before-state and confirm again to run it anyway.', array( 'status' => 409 ) );
		}
		$approver = (int) get_current_user_id();
		// Pending -> executing in one conditional UPDATE: the read above
		// and this write are not atomic, so two owners approving at once
		// must not both run the call. Only the winner (one affected row)
		// executes; the loser is told the row is no longer pending. A
		// crash mid-run leaves the row executing, never approved, so
		// nothing can replay it; the sweep fails it once the window below
		// closes.
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$until = gmdate( 'Y-m-d H:i:s', time() + self::APPROVED_HOURS * HOUR_IN_SECONDS );
		$tries = (int) $row['attempts'] + 1;
		if ( $retry ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
			$n = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'executing', decided_by = %d, decided_at = %s, attempts = %d, expires_at = %s WHERE id = %d AND status = 'failed' AND attempts = %d AND args_enc <> ''",
					$approver,
					$now,
					$tries,
					$until,
					(int) $row['id'],
					(int) $row['attempts']
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		} else {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
			$n = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = 'executing', decided_by = %d, decided_at = %s, attempts = %d, expires_at = %s WHERE id = %d AND status IN ('pending','stale')",
					$approver,
					$now,
					$tries,
					$until,
					(int) $row['id']
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		}
		if ( false === $n ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'error', 'bt_mcp_write_mismatch' );
			return new WP_Error( 'bt_mcp_write_mismatch', 'The approval did not read back. Nothing was run.', array( 'status' => 500 ) );
		}
		if ( 1 !== (int) $n ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id ), 'error', 'bt_mcp_approval_not_pending:race' );
			return new WP_Error( 'bt_mcp_approval_not_pending', 'That row is no longer pending and cannot be approved.', array( 'status' => 409 ) );
		}
		$summary = self::execute_approved( $row, $args );
		BT_MCP_Audit::log( 'bt-mcp/queue-approve', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), 'ok', 'approval=' . $row['approval_id'] . ' rule=' . $row['rule'] . ' outcome=' . $summary['status'] );
		return $summary;
	}

	/**
	 * Run the approved call as the original user, every gate on.
	 *
	 * @param array $row  Row.
	 * @param array $args Decrypted args.
	 * @return array
	 */
	private static function execute_approved( $row, $args ) {
		$approver = (int) get_current_user_id();
		$switch   = (int) $row['user_id'] !== $approver;
		if ( $switch ) {
			wp_set_current_user( (int) $row['user_id'] );
		}
		self::$executing = array(
			'binding' => (string) $row['binding'],
			'rule'    => (string) $row['rule'],
			'id'      => (int) $row['id'],
		);
		$before = BT_MCP_Audit::max_id_for_user( (int) $row['user_id'] );
		$scope  = isset( $row['scope'] ) && in_array( $row['scope'], array( 'full', 'content', 'read' ), true ) ? (string) $row['scope'] : 'full';
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'limit_for_user' ) ) {
			$scope = BT_MCP_Presets::stricter_scope( $scope, BT_MCP_Accounts::limit_for_user( (int) $row['user_id'] ) );
		}
		if ( class_exists( 'BT_MCP_Presets' ) ) {
			// The admin approval request has no Application Password, so
			// restore the scope the parked call was made under.
			BT_MCP_Presets::set_scope_override( $scope );
		}
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'set_request_uuid' ) ) {
			// Rows created during the replay (a held email) keep the
			// password that asked, not the admin screen's blank one.
			BT_MCP_Accounts::set_request_uuid( isset( $row['app_password_uuid'] ) ? (string) $row['app_password_uuid'] : '' );
		}
		try {
			$result = BT_MCP_Registry::execute_tool(
				array(
					'name'      => (string) $row['tool_name'],
					'arguments' => $args,
				)
			);
		} finally {
			if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'set_request_uuid' ) ) {
				BT_MCP_Accounts::set_request_uuid( null );
			}
			if ( class_exists( 'BT_MCP_Presets' ) ) {
				BT_MCP_Presets::set_scope_override( null );
			}
			self::$executing = null;
			if ( $switch ) {
				wp_set_current_user( $approver );
			}
		}
		$audit_id    = BT_MCP_Audit::max_id_for_user( (int) $row['user_id'] );
		$undo_id     = is_array( $result ) && isset( $result['undo_id'] ) ? (int) $result['undo_id'] : 0;
		$held_emails = is_array( $result ) && ! empty( $result['held_emails'] ) ? (int) $result['held_emails'] : 0;
		$final       = ! ( is_array( $result ) && isset( $result['approval_final'] ) && false === $result['approval_final'] );
		if ( is_wp_error( $result ) ) {
			$status = 'failed';
			$text   = $result->get_error_code() . ': ' . wp_strip_all_tags( (string) $result->get_error_message() );
		} elseif ( ! $final ) {
			$status = 'approved';
			$text   = 'step done; repeat the same call to finish (this approval covers it)';
		} else {
			$status = 'executed';
			$text   = $held_emails > 0 ? 'ok; ' . $held_emails . ' email(s) held for approval' : 'ok';
		}
		$data = array(
			'status'          => $status,
			'result'          => substr( $text, 0, 1000 ),
			'result_audit_id' => $audit_id > $before ? $audit_id : 0,
			'undo_id'         => $undo_id,
		);
		if ( 'approved' === $status ) {
			$data['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + self::APPROVED_HOURS * HOUR_IN_SECONDS );
		}
		if ( 'executed' === $status || ( 'failed' === $status && (int) $row['attempts'] + 1 >= 2 ) ) {
			$data['args_enc'] = '';
		}
		self::update( (int) $row['id'], $data );
		$summary = array(
			'approval_id' => (string) $row['approval_id'],
			'status'      => $status,
			'result'      => $text,
			'undo_id'     => $undo_id,
		);
		if ( $held_emails > 0 ) {
			$summary['held_emails'] = $held_emails;
		}
		return $summary;
	}

	/**
	 * Settle a claimed multi-step row: executed or failed (final, args
	 * wiped), or approved again for the next step (window refreshed, never
	 * past APPROVED_HOURS from now).
	 *
	 * @param int    $id     Row id.
	 * @param string $status executed, failed or approved.
	 * @param string $text   Summary.
	 */
	public static function finish_open( $id, $status, $text ) {
		$data = array(
			'status' => $status,
			'result' => substr( (string) $text, 0, 1000 ),
		);
		if ( 'approved' === $status ) {
			$data['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + self::APPROVED_HOURS * HOUR_IN_SECONDS );
		} else {
			$data['args_enc'] = '';
		}
		self::update( (int) $id, $data );
	}

	/**
	 * Reject every expired row's leftovers (screen action): expire sweep.
	 *
	 * @return int Rows still pending.
	 */
	public static function reject_expired() {
		$can = self::can_decide();
		if ( is_wp_error( $can ) ) {
			return 0;
		}
		self::sweep();
		return self::pending_count();
	}

	/* ---------------------------------------------------------------- */
	/* Morning digest                                                   */
	/* ---------------------------------------------------------------- */

	/**
	 * Next 07:00 site time as a UTC timestamp.
	 *
	 * @return int
	 */
	public static function next_digest_time() {
		$offset = (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS;
		$local  = time() + (int) $offset;
		$today  = gmmktime( 7, 0, 0, (int) gmdate( 'n', $local ), (int) gmdate( 'j', $local ), (int) gmdate( 'Y', $local ) );
		$next   = $today > $local ? $today : $today + DAY_IN_SECONDS;
		return $next - (int) $offset;
	}

	/**
	 * Emails sent with the customer email switch on since a timestamp.
	 *
	 * @param int|null $since UTC timestamp (null: last day).
	 * @return int
	 */
	public static function sent_emails_count( $since = null ) {
		$since = null === $since ? (int) current_time( 'timestamp' ) - DAY_IN_SECONDS : (int) $since;
		$since = gmdate( 'Y-m-d H:i:s', $since + (int) ( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS ) );
		return BT_MCP_Audit::count(
			array(
				'tool_name' => 'bt-mcp/mail-hold',
				'result'    => 'ok',
				'detail'    => 'message sent',
				'since'     => $since,
			)
		);
	}

	/**
	 * Cron callback: email the admin user the morning report.
	 *
	 * @return bool Sent.
	 */
	public static function send_digest() {
		$sent = BT_MCP_Morning_Report::send();
		if ( function_exists( 'wp_clear_scheduled_hook' ) && function_exists( 'wp_schedule_single_event' ) ) {
			// Schedule the next local 7 a.m. so DST does not shift the send.
			wp_clear_scheduled_hook( self::DIGEST_HOOK );
			wp_schedule_single_event( self::next_digest_time(), self::DIGEST_HOOK );
		}
		return $sent;
	}
}
