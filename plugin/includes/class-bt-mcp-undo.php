<?php
/**
 * Undo ledger (Smart Mode Build Spec section 5): before-state rows written
 * before a write call runs, linked to its audit attempt row.
 *
 * The registry calls the capture function named in the catalog row, never
 * the handler, so no handler can skip it. A capture function takes the
 * validated args and returns array( 'state' => ..., 'hint' => ... ), null
 * when there is nothing to capture (the target does not exist; the handler
 * will refuse), or a WP_Error.
 *
 * Never stored: password hashes, plaintext passwords, session tokens,
 * application passwords, snippet secrets (redact() by key name and by
 * hash shape).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Undo {

	const ROW_MAX_BYTES  = 1048576;   // 1 MB (D8).
	const SITE_MAX_BYTES = 52428800;  // 50 MB (D8).
	const RETENTION_DAYS = 30;
	const MASK           = '[REDACTED]';

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bt_mcp_undo';
	}

	/**
	 * Create or upgrade the table (dbDelta is idempotent).
	 */
	public static function create_table() {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			audit_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			tool_name varchar(120) NOT NULL DEFAULT '',
			target varchar(190) NOT NULL DEFAULT '',
			state longtext NOT NULL,
			state_sha char(64) NOT NULL DEFAULT '',
			after_sha char(64) NOT NULL DEFAULT '',
			bytes int(10) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'captured',
			restore_hint longtext NOT NULL,
			previous longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY audit_id (audit_id),
			KEY created_at (created_at)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Tools that write but have no before-state capture, each with the
	 * reviewed reason. Short and reviewed, not inferred.
	 *
	 * @return array Tool => reason.
	 */
	public static function no_capture_reviewed() {
		return array(
			'wp_create_post'            => 'creation: the undo is a delete',
			'wp_create_page'            => 'creation: the undo is a delete',
			'wp_create_cpt_item'        => 'creation: the undo is a delete',
			'wp_create_block'           => 'creation: the undo is a delete',
			'wp_create_category'        => 'creation: the undo is a delete',
			'wp_create_tag'             => 'creation: the undo is a delete',
			'wp_create_term'            => 'creation: the undo is a delete',
			'wp_create_comment'         => 'creation: the undo is a delete',
			'wp_reply_to_comment'       => 'creation: the undo is a delete',
			'wp_create_menu'            => 'creation: the undo is a delete',
			'wp_create_menu_item'       => 'creation: the undo is a delete',
			'wp_create_widget'          => 'creation: the undo is a delete',
			'wp_create_user'            => 'creation: the undo is a delete (B2 parks privileged roles)',
			'wp_install_plugin'         => 'creation: the undo is a delete (I1 parks it in Safe and Smart)',
			'wp_upload_media'           => 'creation: the undo is a delete',
			'wp_upload_media_from_url'  => 'creation: the undo is a delete',
			'wp_create_preview_link'    => 'issues a preview token only; expires on its own',
			'wp_regenerate_media_sizes' => 'derived files only; regenerating again restores them',
			'wp_clear_cache'            => 'cache only; it rebuilds itself',
			'wp_run_cron_event'         => 'side effects belong to the hook (B5 parks non-core hooks)',
			'wp_send_feedback'          => 'sends feedback; changes no site state',
			'wp_create_snapshot'        => 'is itself a backup',
			'wp_restore_snapshot'       => 'takes its own pre-restore snapshot (A2 always parks)',
			'wp_run_ability'            => 'plugin code has no generic before-state; AD and AU park and the prompt points at wp_create_snapshot',
		);
	}

	/**
	 * Redact secrets recursively: by key name, and any value shaped like a
	 * WordPress password hash.
	 *
	 * @param mixed $value Value.
	 * @param int   $count Redaction counter.
	 * @return mixed
	 */
	public static function redact( $value, &$count = 0 ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				if ( is_string( $key ) && self::secret_key( $key ) ) {
					$out[ $key ] = self::MASK;
					++$count;
					continue;
				}
				$out[ $key ] = self::redact( $item, $count );
			}
			return $out;
		}
		if ( is_string( $value ) && self::hash_shaped( $value ) ) {
			++$count;
			return self::MASK;
		}
		return $value;
	}

	/**
	 * Whether a key name holds a secret.
	 *
	 * Matches whole name tokens, not substrings: the name is split into
	 * segments (on any non-alphanumeric and on camelCase humps) and the
	 * secret word must be the name's head, its last segment once trailing
	 * value carriers (value, hash, plain, ...) are dropped. So DB_PASSWORD,
	 * refresh_token, client_secret, accessToken and indexnow_api_key are
	 * secrets, while a flag that only mentions one as a modifier, such as
	 * Rank Math's titles.noindex_password_protected or
	 * password_reset_enabled, passes through.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function secret_key( $key ) {
		$k = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $key ) );
		if ( in_array( $k, array( 'meta_key', 'option_key', 'key' ), true ) ) {
			return false;
		}
		if ( in_array( $k, array( 'session_tokens', '_application_passwords', 'application_passwords', 'api_key', 'user_activation_key' ), true ) ) {
			return true;
		}
		$segments = array_values( array_filter( (array) preg_split( '/[^a-z0-9]+/', $k ), 'strlen' ) );
		$carriers = array( 'value', 'val', 'hash', 'hashed', 'plain', 'plaintext', 'raw', 'enc', 'encrypted', 'str', 'string', 'text', 'data', 'b64', 'base64', 'hex', 'cookie' );
		while ( count( $segments ) > 1 && in_array( end( $segments ), $carriers, true ) ) {
			array_pop( $segments );
		}
		if ( ! $segments ) {
			return false;
		}
		$head = end( $segments );
		// Any *_key name (api_key, license_key, AUTH_KEY, indexnow_api_key).
		if ( 'key' === $head && count( $segments ) > 1 ) {
			return true;
		}
		$words = array( 'pass', 'passwd', 'password', 'passwords', 'passphrase', 'pwd', 'secret', 'secrets', 'token', 'tokens', 'salt', 'auth', 'apikey' );
		return in_array( $head, $words, true );
	}

	/**
	 * Password-hash shapes (phpass, bcrypt, WP 6.8 $wp$ prefix, argon).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function hash_shaped( $value ) {
		return (bool) preg_match( '/^(\$P\$|\$H\$|\$wp\$|\$2[abxy]\$|\$argon2)/', $value );
	}

	/**
	 * Load the tool's own handler file before running or capturing it.
	 *
	 * Approve, token, preview and execute paths can run with no tool file
	 * loaded, so a capture function or handler that relies on its tool's
	 * helpers must load that file first. A concatenated test harness that
	 * already defined the handler counts as loaded. A missing file, or a
	 * helper the file requires, is reported as missing rather than thrown.
	 *
	 * @param string $tool Tool.
	 * @return true|WP_Error
	 */
	public static function load_tool_file( $tool ) {
		if ( ! class_exists( 'BT_MCP_Registry' ) ) {
			return new WP_Error( 'bt_mcp_capture_missing', 'The tool registry is not loaded, so ' . $tool . ' cannot run.' );
		}
		$map  = BT_MCP_Registry::handler_map();
		$file = isset( $map[ $tool ] ) ? (string) $map[ $tool ] : '';
		$path = '';
		if ( '' !== $file && defined( 'BT_MCP_DIR' ) ) {
			$core = BT_MCP_DIR . 'includes/tools/' . $file;
			if ( file_exists( $core ) ) {
				$path = $core;
			}
		}
		if ( '' === $path && class_exists( 'BT_MCP_Modules' ) ) {
			$path = BT_MCP_Modules::file( $tool );
		}
		if ( '' !== $path && defined( 'BT_MCP_DIR' ) && file_exists( $path ) ) {
			try {
				require_once $path;
			} catch ( Throwable $e ) {
				return new WP_Error( 'bt_mcp_capture_missing', 'The tool file for ' . $tool . ' is missing a file it needs, so it cannot run.' );
			}
		}
		// The entry function check also catches a half-loaded file on a later call in the same request.
		$fn = 'bt_mcp_handle_' . str_replace( '-', '_', sanitize_key( $tool ) );
		if ( '' !== $file && function_exists( $fn ) ) {
			return true;
		}
		return new WP_Error( 'bt_mcp_capture_missing', 'The tool file for ' . $tool . ' is missing, so the target state could not be read.' );
	}

	/**
	 * Why a tool's backing plugin cannot supply a state right now ('' when
	 * it can). Used to tell a missing plugin apart from a changed target.
	 *
	 * @param string $tool Tool.
	 * @return string
	 */
	public static function capture_unavailable( $tool ) {
		$catalog = bt_mcp_get_tool_catalog();
		if ( ! isset( $catalog[ $tool ]['domain'] ) || 'snippets' !== $catalog[ $tool ]['domain'] ) {
			return '';
		}
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) ) {
			return 'the Code Snippets plugin files are missing';
		}
		return (string) BT_MCP_Snippets_Adapter::unavailable_reason();
	}

	/**
	 * Run the catalog capture for one call.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Validated args.
	 * @return array|null|WP_Error
	 */
	public static function capture( $tool, $args ) {
		$catalog = bt_mcp_get_tool_catalog();
		$fn      = isset( $catalog[ $tool ]['capture'] ) ? (string) $catalog[ $tool ]['capture'] : '';
		if ( '' === $fn && 'wp_run_ability' === $tool && isset( $args['ability'] ) && ( 0 === strpos( (string) $args['ability'], 'wpcode/' ) || 'woocommerce/settings-update' === $args['ability'] ) ) {
			// Only a WPCode snippet's status or WooCommerce store settings can be
			// put back; other abilities keep no generic capture.
			$fn = 'bt_mcp_capture_ability';
		}
		$loaded  = self::load_tool_file( $tool );
		if ( is_wp_error( $loaded ) ) {
			return $loaded;
		}
		if ( '' === $fn ) {
			return null;
		}
		if ( ! function_exists( $fn ) ) {
			return new WP_Error( 'bt_mcp_capture_missing', 'Capture function ' . $fn . ' is missing.' );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			// Read the item fresh: another request may have changed it since the cache filled.
			wp_cache_delete( 'alloptions', 'options' );
		}
		try {
			$out = call_user_func( $fn, (array) $args, $tool );
		} catch ( Throwable $e ) {
			return new WP_Error( 'bt_mcp_capture_failed', 'Capture threw ' . get_class( $e ) . '.' );
		}
		if ( null === $out || is_wp_error( $out ) ) {
			return $out;
		}
		if ( ! is_array( $out ) || ! array_key_exists( 'state', $out ) ) {
			return new WP_Error( 'bt_mcp_capture_failed', 'Capture returned no state.' );
		}
		// Hash the real target before secrets are masked, so editing only a masked literal still counts as a change.
		$out['state_sha'] = isset( $out['raw_sha'] ) ? (string) $out['raw_sha'] : self::state_sha( $out['state'] );
		unset( $out['raw_sha'] );
		$out['state']     = self::redact( $out['state'] );
		$out['redacted_sha'] = self::state_sha( $out['state'] );
		if ( ! isset( $out['hint'] ) ) {
			$out['hint'] = array();
		}
		return $out;
	}

	/**
	 * Canonical sha of a captured state (for stale checks and read-back).
	 *
	 * @param mixed $state State.
	 * @return string
	 */
	public static function state_sha( $state ) {
		$json = wp_json_encode( $state );
		return hash( 'sha256', false === $json || null === $json ? serialize( $state ) : $json ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashing only.
	}

	/**
	 * Total ledger bytes still held.
	 *
	 * @return int
	 */
	public static function site_bytes() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; fixed query, no input; the byte cap must see live rows.
		return (int) $wpdb->get_var( "SELECT SUM(bytes) FROM {$table} WHERE status <> 'expired'" );
	}

	/**
	 * Store one captured state and verify it by read-back.
	 *
	 * @param int    $audit_id Audit attempt row.
	 * @param string $tool     Tool.
	 * @param array  $args     Args.
	 * @param array  $capture  Output of capture().
	 * @return int|WP_Error Ledger id; WP_Error code bt_mcp_capture_too_large or bt_mcp_write_mismatch.
	 */
	public static function store( $audit_id, $tool, $args, $capture ) {
		global $wpdb;
		$json = wp_json_encode( $capture['state'] );
		if ( false === $json || null === $json ) {
			return new WP_Error( 'bt_mcp_capture_failed', 'The before-state could not be encoded.' );
		}
		$bytes = strlen( $json );
		$hint  = wp_json_encode( $capture['hint'] );
		$hint  = false === $hint ? '' : (string) $hint;
		$hint_bytes = strlen( $hint );
		// restore_hint is LONGTEXT too; the row cap keeps one snapshot bounded,
		// so refuse here instead of letting the insert fail.
		if ( $bytes > self::ROW_MAX_BYTES || $hint_bytes > self::ROW_MAX_BYTES ) {
			$size = max( $bytes, $hint_bytes );
			return new WP_Error( 'bt_mcp_capture_too_large', 'The undo snapshot is ' . $size . ' bytes; the ledger row cap is ' . self::ROW_MAX_BYTES . ' bytes. Nothing was changed.' );
		}
		if ( self::site_bytes() + $bytes > self::SITE_MAX_BYTES ) {
			return new WP_Error( 'bt_mcp_capture_too_large', 'The undo ledger is at its ' . self::SITE_MAX_BYTES . '-byte site cap.' );
		}
		$sha = hash( 'sha256', $json );
		$row  = array(
			'audit_id'     => (int) $audit_id,
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + self::RETENTION_DAYS * DAY_IN_SECONDS ),
			'user_id'      => (int) get_current_user_id(),
			'tool_name'    => substr( (string) $tool, 0, 120 ),
			'target'       => BT_MCP_Audit::target_summary( (array) $args ),
			'state'        => $json,
			'state_sha'    => $sha,
			'bytes'        => $bytes,
			'status'       => 'captured',
			'restore_hint' => $hint,
			'previous'     => '',
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our table.
		$ok = $wpdb->insert( self::table(), $row );
		$id = false === $ok ? 0 : (int) $wpdb->insert_id;
		if ( $id <= 0 ) {
			$db = trim( preg_replace( '/\s+/', ' ', (string) $wpdb->last_error ) );
			$db = '' === $db ? '' : ': ' . substr( $db, 0, 200 );
			return new WP_Error( 'bt_mcp_write_mismatch', 'The undo ledger row could not be written (' . $bytes . '-byte snapshot, ' . $hint_bytes . '-byte hint' . $db . '). Nothing was changed.', array( 'status' => 500 ) );
		}
		$back = self::row( $id );
		if ( ! $back || ! hash_equals( $sha, hash( 'sha256', (string) $back['state'] ) ) || ! hash_equals( $sha, (string) $back['state_sha'] ) ) {
			return new WP_Error( 'bt_mcp_write_mismatch', 'The undo ledger row did not read back as written. Nothing was changed.', array( 'status' => 500 ) );
		}
		return $id;
	}

	/**
	 * Whether the ledger has the after-change fingerprint column.
	 *
	 * @return bool
	 */
	public static function has_after_sha_column() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is prefix plus a constant; the column name is a bound value.
		$col = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'after_sha' ) );
		return 'after_sha' === $col;
	}

	/**
	 * Store the item's fingerprint right after the agent's change, so the
	 * one-click undo can refuse when the item moved again since.
	 *
	 * @param int    $id   Ledger id.
	 * @param string $sha  Fingerprint after the change.
	 * @return bool
	 */
	public static function set_after( $id, $sha ) {
		global $wpdb;
		$sha = substr( (string) $sha, 0, 64 );
		if ( (int) $id <= 0 || '' === $sha ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our table; a write is never cached.
		$wpdb->update( self::table(), array( 'after_sha' => $sha ), array( 'id' => (int) $id ) );
		$row = self::row( $id );
		return $row && hash_equals( $sha, (string) $row['after_sha'] );
	}

	/**
	 * Re-run the tool's capture after a successful change and store that
	 * fingerprint. A missing tool file or an unavailable target just leaves
	 * the row without a fingerprint, so the screen shows the manual hint.
	 *
	 * @param int    $id   Ledger id.
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 */
	public static function record_after( $id, $tool, $args ) {
		$capture = self::capture( $tool, $args );
		if ( is_array( $capture ) && ! empty( $capture['state_sha'] ) ) {
			self::set_after( $id, (string) $capture['state_sha'] );
		}
	}

	/**
	 * Remove the after-change fingerprint again when the handler reported
	 * that nothing changed, so a no-op offers no one-click undo.
	 *
	 * @param int $id Ledger id.
	 */
	public static function clear_after( $id ) {
		global $wpdb;
		if ( (int) $id <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our table; a write is never cached.
		$wpdb->update( self::table(), array( 'after_sha' => '' ), array( 'id' => (int) $id ) );
	}

	/**
	 * Mark a row as undone by the owner so the list stops offering the
	 * button.
	 *
	 * @param int $id Ledger id.
	 * @return bool True when the row reads back as undone.
	 */
	public static function mark_undone( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our table; a write is never cached.
		$wpdb->update( self::table(), array( 'status' => 'undone' ), array( 'id' => (int) $id ) );
		$row = self::row( $id );
		return $row && 'undone' === (string) $row['status'];
	}

	/**
	 * After the handler: mark linked and keep the handler's own `previous`.
	 *
	 * @param int   $id     Ledger id.
	 * @param mixed $result Handler result.
	 */
	public static function link( $id, $result ) {
		global $wpdb;
		$previous = '';
		if ( is_array( $result ) && array_key_exists( 'previous', $result ) ) {
			$enc      = wp_json_encode( self::redact( $result['previous'] ) );
			$previous = false === $enc ? '' : (string) $enc;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our table; $wpdb->update() escapes every value; a write is never cached.
		$wpdb->update(
			self::table(),
			array(
				'status'   => 'linked',
				'previous' => $previous,
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * One ledger row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function row( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); ledger state is read live, never cached.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Public shape for wp_get_undo.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function public_row( $row ) {
		$state    = json_decode( (string) $row['state'], true );
		$hint     = json_decode( (string) $row['restore_hint'], true );
		$previous = '' === (string) $row['previous'] ? null : json_decode( (string) $row['previous'], true );
		return array(
			'undo_id'      => (int) $row['id'],
			'audit_id'     => (int) $row['audit_id'],
			'tool'         => (string) $row['tool_name'],
			'target'       => (string) $row['target'],
			'status'       => (string) $row['status'],
			'created_at'   => (string) $row['created_at'],
			'expires_at'   => (string) $row['expires_at'],
			'bytes'        => (int) $row['bytes'],
			'state_sha'    => (string) $row['state_sha'],
			'state'        => $state,
			'previous'     => $previous,
			'restore_hint' => $hint,
		);
	}

	/**
	 * Expire and prune (runs on the audit prune cron).
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; values are bound by prepare(); a write is never cached.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires_at < %s", $now ) );
	}
}

/* ------------------------------------------------------------------ */
/* Capture functions (catalog 'capture' key)                            */
/* ------------------------------------------------------------------ */

/**
 * First positive integer among the alias keys.
 *
 * @param array    $args Args.
 * @param string[] $keys Aliases in order.
 * @return int
 */
function bt_mcp_capture_id( $args, $keys ) {
	foreach ( $keys as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && is_numeric( $args[ $key ] ) && (int) $args[ $key ] > 0 ) {
			return (int) $args[ $key ];
		}
	}
	return 0;
}

/**
 * Full state of one post: row, all meta, terms per taxonomy.
 *
 * @param int $post_id Post id.
 * @return array|null
 */
function bt_mcp_capture_post_state( $post_id ) {
	$post = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post ) {
		return null;
	}
	$row = is_object( $post ) ? get_object_vars( $post ) : (array) $post;
	unset( $row['filter'] );
	$meta = function_exists( 'get_post_meta' ) ? get_post_meta( $post_id ) : array();
	$meta = is_array( $meta ) ? array_map( static function ( $rows ) {
		return array_map( 'maybe_unserialize', (array) $rows );
	}, $meta ) : array();
	$terms = array();
	if ( function_exists( 'get_object_taxonomies' ) && function_exists( 'wp_get_object_terms' ) ) {
		foreach ( (array) get_object_taxonomies( (string) $row['post_type'] ) as $tax ) {
			$ids = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $ids ) ) {
				$terms[ $tax ] = array_map( 'intval', (array) $ids );
			}
		}
	}
	return array(
		'post'  => $row,
		'meta'  => $meta,
		'terms' => $terms,
	);
}

/**
 * Restore hint for a post.
 *
 * @param array  $state State.
 * @param string $tool  Update tool to replay through.
 * @return array
 */
function bt_mcp_capture_post_hint( $state, $tool = 'wp_update_post' ) {
	$p = $state['post'];
	return array(
		'tool' => $tool,
		'args' => array(
			'id'      => (int) $p['ID'],
			'title'   => (string) $p['post_title'],
			'content' => (string) $p['post_content'],
			'excerpt' => (string) $p['post_excerpt'],
			'status'  => (string) $p['post_status'],
		),
		'note' => 'Trashed items: untrash first (status was ' . (string) $p['post_status'] . '). Meta and terms are in state.',
	);
}

/**
 * Posts, pages, CPT items, reusable blocks.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array|null
 */
function bt_mcp_capture_post( $args, $tool = '' ) {
	$id    = bt_mcp_capture_id( $args, array( 'page_id', 'post_id', 'id', 'item_id', 'block_id' ) );
	$state = bt_mcp_capture_post_state( $id );
	if ( null === $state ) {
		return null;
	}
	$update = array(
		'wp_delete_page'     => 'wp_update_page',
		'wp_update_page'     => 'wp_update_page',
		'wp_delete_cpt_item' => 'wp_update_cpt_item',
		'wp_update_cpt_item' => 'wp_update_cpt_item',
		'wp_delete_block'    => 'wp_update_block',
		'wp_update_block'    => 'wp_update_block',
	);
	return array(
		'state' => $state,
		'hint'  => bt_mcp_capture_post_hint( $state, isset( $update[ $tool ] ) ? $update[ $tool ] : 'wp_update_post' ),
	);
}

/**
 * Media (attachment post + meta; files on disk are not captured).
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_media( $args ) {
	$state = bt_mcp_capture_post_state( bt_mcp_capture_id( $args, array( 'id', 'media_id', 'attachment_id' ) ) );
	if ( null === $state ) {
		return null;
	}
	$state['files'] = 'not captured (size); a trash delete keeps them';
	return array(
		'state' => $state,
		'hint'  => bt_mcp_capture_post_hint( $state, 'wp_update_media' ),
	);
}

/**
 * Featured image: the post's _thumbnail_id.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_featured( $args ) {
	$id = bt_mcp_capture_id( $args, array( 'post_id', 'id' ) );
	if ( $id <= 0 || ! get_post( $id ) ) {
		return null;
	}
	$thumb = (int) get_post_meta( $id, '_thumbnail_id', true );
	return array(
		'state' => array(
			'post_id'      => $id,
			'thumbnail_id' => $thumb,
		),
		'hint'  => array(
			'tool' => 'wp_set_featured_image',
			'args' => array(
				'post_id'  => $id,
				'media_id' => $thumb,
			),
		),
	);
}

/**
 * Revisions: the parent post, plus the revision row itself.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_revision( $args ) {
	$rev_id  = bt_mcp_capture_id( $args, array( 'revision_id', 'id' ) );
	$post_id = bt_mcp_capture_id( $args, array( 'post_id' ) );
	$rev     = $rev_id > 0 ? get_post( $rev_id ) : null;
	if ( $post_id <= 0 && $rev ) {
		$post_id = (int) $rev->post_parent;
	}
	$state = bt_mcp_capture_post_state( $post_id );
	if ( null === $state ) {
		return null;
	}
	$state['revision'] = $rev ? get_object_vars( $rev ) : null;
	return array(
		'state' => $state,
		'hint'  => bt_mcp_capture_post_hint( $state ),
	);
}

/**
 * Post meta rows for the touched key(s).
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_post_meta( $args ) {
	$id = bt_mcp_capture_id( $args, array( 'post_id', 'id' ) );
	if ( $id <= 0 || ! get_post( $id ) ) {
		return null;
	}
	$keys = array();
	if ( isset( $args['key'] ) && is_scalar( $args['key'] ) ) {
		$keys[] = (string) $args['key'];
	}
	if ( isset( $args['meta'] ) && is_array( $args['meta'] ) ) {
		$keys = array_merge( $keys, array_map( 'strval', array_keys( $args['meta'] ) ) );
	}
	$rows = array();
	foreach ( array_unique( $keys ) as $key ) {
		$rows[ $key ] = array_map( 'maybe_unserialize', (array) get_post_meta( $id, $key, false ) );
	}
	return array(
		'state' => array(
			'post_id' => $id,
			'meta'    => $rows,
		),
		'hint'  => array(
			'tool' => 'wp_update_post_meta',
			'args' => array(
				'post_id' => $id,
				'meta'    => $rows,
			),
			'note' => 'Each key lists every stored row; multi-row keys need one add per row.',
		),
	);
}

/**
 * One comment (row + meta).
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_comment( $args ) {
	$id      = bt_mcp_capture_id( $args, array( 'id', 'comment_id' ) );
	$comment = $id > 0 && function_exists( 'get_comment' ) ? get_comment( $id, ARRAY_A ) : null;
	if ( ! $comment ) {
		return null;
	}
	$meta = function_exists( 'get_comment_meta' ) ? get_comment_meta( $id ) : array();
	return array(
		'state' => array(
			'comment' => $comment,
			'meta'    => $meta,
		),
		'hint'  => array(
			'tool' => 'wp_update_comment',
			'args' => array(
				'id'      => $id,
				'content' => (string) $comment['comment_content'],
				'status'  => (string) $comment['comment_approved'],
			),
		),
	);
}

/**
 * Bulk moderation: each comment's status.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_comments_bulk( $args ) {
	$ids = array();
	foreach ( array( 'comment_ids', 'ids' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
			$ids = $args[ $key ];
			break;
		}
	}
	$state = array();
	foreach ( array_slice( $ids, 0, 100 ) as $id ) {
		$id = is_numeric( $id ) ? (int) $id : 0;
		$c  = $id > 0 && function_exists( 'get_comment' ) ? get_comment( $id ) : null;
		if ( $c ) {
			$state[ $id ] = (string) $c->comment_approved;
		}
	}
	if ( ! $state ) {
		return null;
	}
	return array(
		'state' => array( 'statuses' => $state ),
		'hint'  => array(
			'tool' => 'wp_update_comment',
			'note' => 'Set each comment back to its listed status.',
		),
	);
}

/**
 * The term a term tool will act on, resolved exactly as the handler resolves
 * it (bt_mcp_tax_term: id aliases, slug, by=slug, a non-numeric id), so a
 * call by slug is captured and size-checked like a call by id. Without this
 * a slug delete ran with no before-state and skipped the U10-U12 count cap.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return object|null WP_Term, or null when the handler would not find one.
 */
function bt_mcp_capture_term_target( $args, $tool = '' ) {
	$args = (array) $args;
	if ( ! function_exists( 'bt_mcp_tax_term' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-taxonomy.php' ) ) {
		require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-taxonomy.php';
	}
	$fixed = array(
		'wp_delete_category' => 'category',
		'wp_update_category' => 'category',
		'wp_delete_tag'      => 'post_tag',
		'wp_update_tag'      => 'post_tag',
	);
	$taxonomy = '';
	if ( isset( $fixed[ $tool ] ) ) {
		$taxonomy = $fixed[ $tool ];
	} elseif ( ! in_array( $tool, array( 'wp_update_term_meta', 'wp_delete_term_meta' ), true ) && isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) && '' !== trim( (string) $args['taxonomy'] ) ) {
		$taxonomy = function_exists( 'bt_mcp_tax_resolve' ) ? bt_mcp_tax_resolve( $args['taxonomy'] ) : sanitize_key( (string) $args['taxonomy'] );
		if ( is_wp_error( $taxonomy ) ) {
			return null;
		}
	}
	if ( function_exists( 'bt_mcp_tax_term' ) ) {
		$term = bt_mcp_tax_term( $args, $taxonomy );
		return $term && ! is_wp_error( $term ) ? $term : null;
	}
	$id   = bt_mcp_capture_id( $args, array( 'term_id', 'id', 'category_id', 'tag_id' ) );
	$term = $id > 0 ? get_term( $id ) : null;
	return $term && ! is_wp_error( $term ) ? $term : null;
}

/**
 * One term: row, meta, attached objects.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_term( $args, $tool = '' ) {
	$term = bt_mcp_capture_term_target( $args, $tool );
	if ( ! $term ) {
		return null;
	}
	$id = (int) $term->term_id;
	$row     = get_object_vars( $term );
	$meta    = function_exists( 'get_term_meta' ) ? get_term_meta( $id ) : array();
	$objects = function_exists( 'get_objects_in_term' ) ? get_objects_in_term( $id, $row['taxonomy'] ) : array();
	return array(
		'state' => array(
			'term'       => $row,
			'meta'       => is_array( $meta ) ? $meta : array(),
			'object_ids' => is_wp_error( $objects ) ? array() : array_map( 'intval', (array) $objects ),
		),
		'hint'  => array(
			'tool' => 'wp_update_term',
			'args' => array(
				'id'          => $id,
				'taxonomy'    => (string) $row['taxonomy'],
				'name'        => (string) $row['name'],
				'slug'        => (string) $row['slug'],
				'description' => (string) $row['description'],
				'parent'      => (int) $row['parent'],
			),
			'note' => 'After a delete: re-create with wp_create_term, then wp_add_post_terms for each object_id.',
		),
	);
}

/**
 * Term meta rows for one key.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_term_meta( $args, $tool = '' ) {
	$term = bt_mcp_capture_term_target( $args, '' === $tool ? 'wp_update_term_meta' : $tool );
	if ( ! $term ) {
		return null;
	}
	$id = (int) $term->term_id;
	$key  = isset( $args['key'] ) && is_scalar( $args['key'] ) ? (string) $args['key'] : '';
	$rows = '' === $key ? array() : (array) get_term_meta( $id, $key, false );
	return array(
		'state' => array(
			'term_id' => $id,
			'key'     => $key,
			'rows'    => $rows,
		),
		'hint'  => array(
			'tool' => 'wp_update_term_meta',
			'args' => array(
				'term_id' => $id,
				'key'     => $key,
			),
			'note' => 'Re-add each listed row.',
		),
	);
}

/**
 * A nav menu: term, every item post + meta, location map.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_menu( $args ) {
	$id   = bt_mcp_capture_id( $args, array( 'menu_id', 'id' ) );
	$menu = $id > 0 && function_exists( 'wp_get_nav_menu_object' ) ? wp_get_nav_menu_object( $id ) : null;
	if ( ! $menu ) {
		return null;
	}
	$items = array();
	$list  = function_exists( 'wp_get_nav_menu_items' ) ? wp_get_nav_menu_items( $id, array( 'post_status' => 'any' ) ) : array();
	foreach ( (array) $list as $item ) {
		$item_id = (int) ( is_object( $item ) ? $item->ID : 0 );
		if ( $item_id > 0 ) {
			$items[] = bt_mcp_capture_post_state( $item_id );
		}
	}
	return array(
		'state' => array(
			'menu'      => get_object_vars( $menu ),
			'items'     => $items,
			'locations' => function_exists( 'get_nav_menu_locations' ) ? (array) get_nav_menu_locations() : array(),
		),
		'hint'  => array(
			'tool' => 'wp_create_menu',
			'args' => array( 'name' => (string) $menu->name ),
			'note' => 'Re-create the menu, then wp_create_menu_item per item in order, then reassign the listed locations.',
		),
	);
}

/**
 * One nav menu item and the children that point at it.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_menu_item( $args ) {
	$id    = bt_mcp_capture_id( $args, array( 'menu_item_id', 'id' ) );
	$state = bt_mcp_capture_post_state( $id );
	if ( null === $state ) {
		return null;
	}
	$children = array();
	if ( function_exists( 'get_posts' ) ) {
		foreach ( (array) get_posts(
			array(
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'any',
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'meta_key'       => '_menu_item_menu_item_parent', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- children of one menu item, capped at 500; the core nav-menu pattern.
				'meta_value'     => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- children of one menu item, capped at 500; the core nav-menu pattern.
			)
		) as $child ) {
			$children[] = (int) ( is_object( $child ) ? $child->ID : $child );
		}
	}
	$state['children'] = $children;
	return array(
		'state' => $state,
		'hint'  => array(
			'tool' => 'wp_create_menu_item',
			'note' => 'Re-create from state.meta (_menu_item_*), then point the listed children back at the new id.',
		),
	);
}

/**
 * Reorder: the whole menu's item order.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_menu_order( $args ) {
	$id    = bt_mcp_capture_id( $args, array( 'menu_id', 'id' ) );
	$list  = $id > 0 && function_exists( 'wp_get_nav_menu_items' ) ? wp_get_nav_menu_items( $id, array( 'post_status' => 'any' ) ) : false;
	if ( ! $list ) {
		return null;
	}
	$order = array();
	foreach ( (array) $list as $item ) {
		$order[] = array(
			'id'         => (int) $item->ID,
			'menu_order' => (int) $item->menu_order,
			'parent'     => (int) get_post_meta( (int) $item->ID, '_menu_item_menu_item_parent', true ),
		);
	}
	return array(
		'state' => array(
			'menu_id' => $id,
			'order'   => $order,
		),
		'hint'  => array(
			'tool' => 'wp_reorder_menu_items',
			'args' => array(
				'menu_id' => $id,
				'items'   => $order,
			),
		),
	);
}

/**
 * One widget: its instance and its sidebar position.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_widget( $args ) {
	$widget_id = isset( $args['widget_id'] ) && is_string( $args['widget_id'] ) ? trim( $args['widget_id'] ) : '';
	if ( ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $m ) ) {
		return null;
	}
	$all      = get_option( 'widget_' . $m[1], array() );
	$instance = is_array( $all ) && isset( $all[ (int) $m[2] ] ) ? $all[ (int) $m[2] ] : null;
	$sidebars = get_option( 'sidebars_widgets', array() );
	$where    = null;
	foreach ( (array) $sidebars as $sidebar => $ids ) {
		if ( is_array( $ids ) ) {
			$pos = array_search( $widget_id, $ids, true );
			if ( false !== $pos ) {
				$where = array(
					'sidebar'  => (string) $sidebar,
					'position' => (int) $pos,
				);
			}
		}
	}
	if ( null === $instance && null === $where ) {
		return null;
	}
	return array(
		'state' => array(
			'widget_id' => $widget_id,
			'id_base'   => $m[1],
			'instance'  => $instance,
			'placement' => $where,
		),
		'hint'  => array(
			'tool' => 'wp_create_widget',
			'args' => array(
				'id_base'  => $m[1],
				'instance' => $instance,
				'sidebar'  => $where ? $where['sidebar'] : '',
			),
		),
	);
}

/**
 * Theme mods of the active theme.
 *
 * @param array $args Args.
 * @return array
 */
function bt_mcp_capture_theme_mods( $args ) {
	$stylesheet = (string) get_option( 'stylesheet' );
	$option     = 'theme_mods_' . $stylesheet;
	$missing    = new stdClass();
	if ( function_exists( 'wp_cache_delete' ) ) {
		wp_cache_delete( $option, 'options' );
	}
	$raw     = get_option( $option, $missing );
	$present = $raw !== $missing;
	$mods    = is_array( $raw ) ? $raw : array();
	return array(
		'state' => array(
			'stylesheet'        => $stylesheet,
			'theme_mods'        => $mods,
			'theme_mods_exists' => $present,
		),
		'hint'  => array(
			'tool' => 'wp_update_theme_mod',
			'note' => 'Set each touched key back to its listed value (absent keys: wp_delete_theme_mod).',
		),
	);
}

/**
 * Additional CSS of the active theme.
 *
 * @param array $args Args.
 * @return array
 */
function bt_mcp_capture_custom_css( $args ) {
	$stylesheet = (string) get_option( 'stylesheet' );
	// Raw post_content, never the filtered wp_get_custom_css(): the hint must
	// replay byte-identical through wp_update_custom_css (which stores the
	// css argument exactly as sent).
	$post = function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( $stylesheet ) : null;
	$css  = $post ? (string) $post->post_content : '';
	return array(
		'state' => array(
			'stylesheet' => $stylesheet,
			'css'        => $css,
			'post_id'    => $post ? (int) $post->ID : 0,
		),
		'hint'  => array(
			'tool' => 'wp_update_custom_css',
			'args' => array(
				'css'  => $css,
				'mode' => 'replace',
			),
		),
	);
}

/**
 * User global styles (the stored wp_global_styles object).
 *
 * @param array $args Args.
 * @return array
 */
function bt_mcp_capture_global_styles( $args ) {
	$post_id = 0;
	$content = '';
	if ( class_exists( 'WP_Theme_JSON_Resolver' ) && method_exists( 'WP_Theme_JSON_Resolver', 'get_user_global_styles_post_id' ) ) {
		$post_id = (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		$content = $post ? (string) $post->post_content : '';
	}
	return array(
		'state' => array(
			'post_id' => $post_id,
			'content' => $content,
		),
		'hint'  => array(
			'tool' => 'wp_update_global_styles',
			'args' => json_decode( '' === $content ? '{}' : $content, true ),
			'note' => 'Send styles and settings from state.content with merge false.',
		),
	);
}

/**
 * One block template or part.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_template( $args ) {
	$id   = '';
	foreach ( array( 'id', 'template_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$id = $args[ $key ];
			break;
		}
	}
	$type = isset( $args['type'] ) && 'wp_template_part' === $args['type'] ? 'wp_template_part' : 'wp_template';
	$tpl  = '' !== $id && function_exists( 'get_block_template' ) ? get_block_template( $id, $type ) : null;
	if ( ! $tpl ) {
		return null;
	}
	return array(
		'state' => array(
			'id'      => (string) $tpl->id,
			'type'    => $type,
			'title'   => (string) $tpl->title,
			'content' => (string) $tpl->content,
			'source'  => (string) $tpl->source,
			'wp_id'   => isset( $tpl->wp_id ) ? (int) $tpl->wp_id : 0,
		),
		'hint'  => array(
			'tool' => 'wp_update_template',
			'args' => array(
				'id'      => (string) $tpl->id,
				'type'    => $type,
				'content' => (string) $tpl->content,
			),
			'note' => 'A theme-file template (source theme) can also be reverted by deleting the DB copy.',
		),
	);
}

/**
 * Active theme state when an install also switches the theme, else null.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_theme_install( $args ) {
	if ( empty( $args['activate'] ) || ! BT_MCP_Risk::truthy( $args['activate'] ) ) {
		return null;
	}
	return bt_mcp_capture_theme_state( array(), 'wp_switch_theme' );
}

/**
 * Active theme pair, and the target theme's version for updates.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array
 */
function bt_mcp_capture_theme_state( $args, $tool = '' ) {
	$target  = isset( $args['stylesheet'] ) && is_string( $args['stylesheet'] ) ? $args['stylesheet'] : '';
	$version = '';
	if ( '' !== $target && function_exists( 'wp_get_theme' ) ) {
		$theme   = wp_get_theme( $target );
		$version = $theme && $theme->exists() ? (string) $theme->get( 'Version' ) : '';
	}
	$stylesheet = (string) get_option( 'stylesheet' );
	return array(
		'state' => array(
			'stylesheet'     => $stylesheet,
			'template'       => (string) get_option( 'template' ),
			'target'         => $target,
			'target_version' => $version,
		),
		'hint'  => 'wp_update_theme' === $tool
			? array(
				'tool' => 'wp_restore_snapshot',
				'note' => 'Theme files are not in the ledger; roll back from the covering snapshot (B7) or core\'s upgrader copy.',
			)
			: array(
				'tool' => 'wp_switch_theme',
				'args' => array( 'stylesheet' => $stylesheet ),
			),
	);
}

/**
 * Named options touched by settings writes.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array
 */
function bt_mcp_capture_options( $args, $tool = '' ) {
	if ( 'wp_update_permalink_structure' === $tool ) {
		$names = array( 'permalink_structure', 'category_base', 'tag_base' );
	} else {
		$names = array();
		foreach ( (array) $args as $key => $value ) {
			if ( 'settings' !== $key && 'dry_run' !== $key ) {
				$names[] = (string) $key;
			}
		}
		if ( isset( $args['settings'] ) && is_array( $args['settings'] ) ) {
			$names = array_merge( $names, array_map( 'strval', array_keys( $args['settings'] ) ) );
		}
	}
	$values = array();
	$exists = array();
	$missing = new stdClass();
	foreach ( array_unique( $names ) as $name ) {
		if ( 0 === strpos( $name, 'bt_mcp_' ) ) {
			continue;
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $name, 'options' );
		}
		$raw             = get_option( $name, $missing );
		$present         = $raw !== $missing;
		$values[ $name ] = $present ? $raw : null;
		$exists[ $name ] = $present;
	}
	$hint_args = 'wp_update_permalink_structure' === $tool
		? array(
			'structure'     => (string) $values['permalink_structure'],
			'category_base' => (string) $values['category_base'],
			'tag_base'      => (string) $values['tag_base'],
			'dry_run'       => false,
		)
		: array( 'settings' => $values );
	return array(
		'state' => array( 'options' => $values, 'exists' => $exists ),
		'hint'  => array(
			'tool' => '' === $tool ? 'wp_update_site_settings' : $tool,
			'args' => $hint_args,
		),
	);
}

/**
 * Plugin activation state and version.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array
 */
function bt_mcp_capture_plugin_state( $args, $tool = '' ) {
	$plugin  = isset( $args['plugin'] ) && is_string( $args['plugin'] ) ? $args['plugin'] : '';
	$all     = function_exists( 'get_plugins' ) ? get_plugins() : array();
	$version = isset( $all[ $plugin ]['Version'] ) ? (string) $all[ $plugin ]['Version'] : '';
	$active  = (array) get_option( 'active_plugins', array() );
	$was     = in_array( $plugin, $active, true );
	$hint    = array(
		'tool' => $was ? 'wp_activate_plugin' : 'wp_deactivate_plugin',
		'args' => array( 'plugin' => $plugin ),
	);
	if ( 'wp_update_plugin' === $tool ) {
		$hint = array(
			'tool' => 'wp_restore_snapshot',
			'note' => 'Plugin files are not in the ledger; roll back from the covering snapshot (B7) or core\'s upgrader copy.',
		);
	}
	if ( 'wp_delete_plugin' === $tool ) {
		$hint = array(
			'tool' => 'wp_restore_snapshot',
			'note' => 'Plugin files and data are not in the ledger; restore the plugins and db entities from the backup named in the delete result, or reinstall with wp_install_plugin.',
		);
	}
	return array(
		'state' => array(
			'plugin'         => $plugin,
			'version'        => $version,
			'was_active'     => $was,
			'active_plugins' => $active,
		),
		'hint'  => $hint,
	);
}

/**
 * One user: profile fields and roles, never the hash; meta for deletes.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array|null
 */
function bt_mcp_capture_user( $args, $tool = '' ) {
	$id   = bt_mcp_capture_id( $args, array( 'id', 'user_id' ) );
	$user = $id > 0 ? get_userdata( $id ) : false;
	if ( ! $user ) {
		return null;
	}
	$data = isset( $user->data ) && is_object( $user->data ) ? get_object_vars( $user->data ) : array();
	unset( $data['user_pass'], $data['user_activation_key'] );
	$fields = array();
	foreach ( array( 'first_name', 'last_name', 'nickname', 'description', 'locale' ) as $key ) {
		$fields[ $key ] = (string) get_user_meta( $id, $key, true );
	}
	$state = array(
		'user'   => $data,
		'roles'  => array_values( (array) $user->roles ),
		'fields' => $fields,
	);
	if ( 'wp_delete_user' === $tool ) {
		$meta = get_user_meta( $id );
		unset( $meta['session_tokens'], $meta['_application_passwords'] );
		$state['meta'] = is_array( $meta ) ? $meta : array();
	}
	$note = 'wp_delete_user' === $tool
		? 'Passwords are never captured. A deleted user is re-created with wp_create_user.'
		: 'Passwords are never captured. Put the old profile fields or role back under Users.';
	return array(
		'state' => $state,
		'hint'  => array(
			'tool' => 'wp_update_user',
			'args' => array_merge(
				array(
					'id'    => $id,
					'roles' => $state['roles'],
				),
				$fields
			),
			'note' => $note,
		),
	);
}

/**
 * One user meta key.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_user_meta( $args ) {
	$id = bt_mcp_capture_id( $args, array( 'id', 'user_id' ) );
	if ( $id <= 0 || ! get_userdata( $id ) ) {
		return null;
	}
	$key    = isset( $args['key'] ) && is_scalar( $args['key'] ) ? (string) $args['key'] : '';
	$exists = '' !== $key && function_exists( 'metadata_exists' ) ? metadata_exists( 'user', $id, $key ) : null;
	$rows   = '' === $key ? array() : (array) get_user_meta( $id, $key, false );
	return array(
		'state' => array(
			'user_id' => $id,
			'key'     => $key,
			'exists'  => $exists,
			'rows'    => $rows,
		),
		'hint'  => array(
			'tool' => $exists ? 'wp_update_user_meta' : 'wp_delete_user_meta',
			'args' => array_merge(
				array(
					'user_id' => $id,
					'key'     => $key,
				),
				$exists && $rows ? array( 'value' => $rows[0] ) : array()
			),
		),
	);
}

/**
 * One Code Snippets snippet (secrets masked; the snippet tools keep their
 * own full backup ring).
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_snippet( $args ) {
	if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) || '' !== BT_MCP_Snippets_Adapter::unavailable_reason() ) {
		return null;
	}
	$id      = bt_mcp_capture_id( $args, array( 'id' ) );
	$snippet = $id > 0 ? BT_MCP_Snippets_Adapter::find( $id ) : null;
	if ( ! $snippet ) {
		return null;
	}
	$fields  = bt_mcp_snippets_fields( $snippet );
	$raw_sha = BT_MCP_Undo::state_sha(
		array(
			'id'     => $id,
			'fields' => $fields,
		)
	);
	if ( function_exists( 'bt_mcp_snippets_redact' ) ) {
		$fields['code'] = bt_mcp_snippets_redact( $fields['code'] );
	}
	return array(
		'state'   => array(
			'id'     => $id,
			'fields' => $fields,
		),
		'raw_sha' => $raw_sha,
		'hint'    => array(
			'tool' => empty( $fields['active'] ) ? 'wp_deactivate_snippet' : 'wp_activate_snippet',
			'args' => array(
				'id'      => $id,
				'dry_run' => false,
			),
			'note' => 'Code edits: restore from the snippet backup ring (wp_save_snippet backups).',
		),
	);
}

/**
 * wp_rest_write: capture the addressed object for the allowlisted routes.
 *
 * @param array $args Args.
 * @return array|null
 */
function bt_mcp_capture_rest( $args ) {
	$route = isset( $args['route'] ) && is_string( $args['route'] ) ? strtolower( rtrim( $args['route'], '/' ) ) : '';
	if ( ! preg_match( '#^/wp/v2/(posts|pages|media|comments|categories|tags)/(\d+)$#', $route, $m ) ) {
		return null;
	}
	$id = (int) $m[2];
	switch ( $m[1] ) {
		case 'comments':
			return bt_mcp_capture_comment( array( 'id' => $id ) );
		case 'categories':
		case 'tags':
			return bt_mcp_capture_term( array( 'id' => $id ) );
		case 'media':
			return bt_mcp_capture_media( array( 'id' => $id ) );
		default:
			return bt_mcp_capture_post( array( 'id' => $id ) );
	}
}

/**
 * SEO fields of one post, read through wp_get_seo_meta (plugin-agnostic),
 * with the post's SEO-plugin meta as the fallback.
 *
 * @param array $args Args.
 * @return array|null|WP_Error
 */
function bt_mcp_capture_seo( $args ) {
	$id = bt_mcp_capture_id( $args, array( 'post_id', 'id' ) );
	if ( $id <= 0 || ! get_post( $id ) ) {
		return null;
	}
	$read = array( 'post_id' => $id );
	if ( isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) ) {
		$read['taxonomy'] = (string) $args['taxonomy'];
	}
	$seo = function_exists( 'bt_mcp_handle_wp_get_seo_meta' ) ? bt_mcp_handle_wp_get_seo_meta( $read ) : null;
	if ( is_wp_error( $seo ) ) {
		return $seo;
	}
	$meta = array();
	foreach ( (array) get_post_meta( $id ) as $key => $rows ) {
		if ( preg_match( '/^(rank_math_|_yoast_wpseo_|_aioseo_)/', (string) $key ) ) {
			$meta[ $key ] = array_map( 'maybe_unserialize', (array) $rows );
		}
	}
	return array(
		'state' => array(
			'post_id' => $id,
			'seo'     => $seo,
			'meta'    => $meta,
		),
		'hint'  => array(
			'tool' => 'wp_update_seo_meta',
			'args' => array_merge( array( 'post_id' => $id ), is_array( $seo ) && isset( $seo['fields'] ) && is_array( $seo['fields'] ) ? $seo['fields'] : array() ),
			'note' => 'Send the listed fields back; state.seo is the wp_get_seo_meta shape.',
		),
	);
}

/**
 * Before-state of the Rank Math Titles & Meta option row.
 *
 * Stores the whole option row (a few KB) plus the previous values of the
 * fields this call names, so the restore hint is a ready-to-send reverse
 * call. Values are redacted by the ledger on store.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array
 */
function bt_mcp_capture_rankmath_globals( $args, $tool = '' ) {
	if ( ! defined( 'RANK_MATH_VERSION' ) && ! class_exists( 'RankMath' ) && ! function_exists( 'rank_math' ) ) {
		return new WP_Error( 'bt_mcp_capture_missing', 'The Rank Math plugin is not active, so its settings cannot be read.' );
	}
	$option = get_option( 'rank-math-options-titles', null );
	$option = is_array( $option ) ? $option : array();

	$names = array();
	if ( isset( $args['values'] ) && is_array( $args['values'] ) ) {
		$names = array_map( 'strval', array_keys( $args['values'] ) );
	} else {
		foreach ( (array) $args as $key => $value ) {
			if ( in_array( (string) $key, array( 'dry_run', 'approval_token' ), true ) ) {
				continue;
			}
			$names[] = (string) $key;
		}
	}
	$previous = array();
	foreach ( array_unique( $names ) as $name ) {
		$previous[ $name ] = array_key_exists( $name, $option ) ? $option[ $name ] : null;
	}

	return array(
		'state' => array(
			'option' => 'rank-math-options-titles',
			'values' => $option,
		),
		'hint'  => array(
			'tool' => '' === $tool ? 'wp_update_rankmath_globals' : $tool,
			'args' => array( 'values' => $previous, 'dry_run' => false ),
			'note' => 'Send values back with dry_run false to restore the fields this call changed; state.values is the whole option row.',
		),
	);
}

/**
 * Before-state of the author social meta this call names.
 *
 * Stores the previous value and existence of each allowlisted key for the
 * target account, so the restore hint is a ready-to-send reverse call: a key
 * that was not stored hints null, which wp_update_author_social deletes.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array|WP_Error
 */
function bt_mcp_capture_author_social( $args, $tool = '' ) {
	$user_id = 0;
	foreach ( array( 'user_id', 'id' ) as $name ) {
		if ( isset( $args[ $name ] ) && '' !== $args[ $name ] && is_numeric( $args[ $name ] ) ) {
			$user_id = (int) $args[ $name ];
			break;
		}
	}
	if ( $user_id <= 0 ) {
		return new WP_Error( 'bt_mcp_bad_args', 'wp_update_author_social needs user_id, so there is no before-state to capture.', array( 'status' => 400 ) );
	}

	$names = array();
	if ( isset( $args['values'] ) && is_array( $args['values'] ) ) {
		$names = array_map( 'strval', array_keys( $args['values'] ) );
	} else {
		foreach ( (array) $args as $key => $value ) {
			if ( in_array( (string) $key, array( 'dry_run', 'approval_token', 'user_id', 'id', 'values' ), true ) ) {
				continue;
			}
			$names[] = (string) $key;
		}
	}

	// Only the three allowlisted keys reach the ledger; the alias resolves to
	// the key Rank Math actually reads.
	if ( function_exists( 'bt_mcp_author_social_meta_key' ) ) {
		$canonical = array();
		foreach ( array_unique( $names ) as $name ) {
			$key = bt_mcp_author_social_meta_key( $name );
			if ( '' !== $key ) {
				$canonical[] = $key;
			}
		}
		$names = $canonical;
	} else {
		$names = array();
	}

	$meta   = array();
	$hint   = array();
	foreach ( array_unique( $names ) as $name ) {
		$exists         = metadata_exists( 'user', $user_id, $name );
		$value          = $exists ? get_user_meta( $user_id, $name, true ) : null;
		$meta[ $name ]  = array( 'exists' => $exists, 'value' => $value );
		$hint[ $name ]  = $exists ? $value : null;
	}

	return array(
		'state' => array(
			'user_id' => $user_id,
			'meta'    => $meta,
		),
		'hint'  => array(
			'tool' => '' === $tool ? 'wp_update_author_social' : $tool,
			'args' => array( 'user_id' => $user_id, 'values' => $hint, 'dry_run' => false ),
			'note' => 'Send values back with dry_run false to restore the keys this call changed; null deletes a key that was not stored before.',
		),
	);
}

/**
 * Before-state of the LiteSpeed settings this call names.
 *
 * Read through LiteSpeed's Conf API (the same path the handler uses), so the
 * captured values are the plugin's own typed values, not raw option rows.
 *
 * @param array  $args Args.
 * @param string $tool Tool.
 * @return array|WP_Error
 */
function bt_mcp_capture_litespeed_config( $args, $tool = '' ) {
	if ( ! class_exists( '\LiteSpeed\Conf' ) || ! method_exists( '\LiteSpeed\Conf', 'cls' ) ) {
		return new WP_Error( 'bt_mcp_litespeed_unavailable', 'LiteSpeed Cache is not active, so there is no configuration to capture.', array( 'status' => 501 ) );
	}
	$conf = \LiteSpeed\Conf::cls();
	if ( ! is_object( $conf ) || ! method_exists( $conf, 'conf' ) ) {
		return new WP_Error( 'bt_mcp_litespeed_unavailable', 'LiteSpeed Cache did not expose a configuration object.', array( 'status' => 501 ) );
	}

	$names = array();
	if ( isset( $args['values'] ) && is_array( $args['values'] ) ) {
		$names = array_map( 'strval', array_keys( $args['values'] ) );
	} else {
		foreach ( (array) $args as $key => $value ) {
			if ( in_array( (string) $key, array( 'dry_run', 'approval_token' ), true ) ) {
				continue;
			}
			$names[] = (string) $key;
		}
	}

	$previous = array();
	foreach ( array_unique( $names ) as $name ) {
		$value            = $conf->conf( $name );
		$previous[ $name ] = is_array( $value ) ? array_values( $value ) : $value;
	}

	return array(
		'state' => array(
			'plugin'  => 'litespeed-cache',
			'version' => defined( 'LSCWP_V' ) ? (string) LSCWP_V : '',
			'values'  => $previous,
		),
		'hint'  => array(
			'tool' => '' === $tool ? 'wp_update_litespeed_config' : $tool,
			'args' => array( 'values' => $previous, 'dry_run' => false ),
			'note' => 'Send the listed ids back with dry_run false to restore them; LiteSpeed re-purges on the reverse write.',
		),
	);
}

/**
 * WooCommerce store settings before a change, read through WooCommerce's own
 * settings-query ability, for the one-click undo of woocommerce/settings-update.
 * Null when the current values cannot all be read, so no undo is offered.
 *
 * @param array $input settings-update input (group, settings).
 * @return array|null
 */
function bt_mcp_wc_settings_before( $input ) {
	$group = isset( $input['group'] ) && is_string( $input['group'] ) ? trim( $input['group'] ) : '';
	$ids   = array();
	foreach ( (array) ( isset( $input['settings'] ) ? $input['settings'] : array() ) as $item ) {
		if ( is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) && '' !== trim( $item['id'] ) ) {
			$ids[] = trim( $item['id'] );
		}
	}
	if ( '' === $group || ! $ids || ! function_exists( 'wp_get_ability' ) ) {
		return null;
	}
	$reader = wp_get_ability( 'woocommerce/settings-query' );
	if ( ! $reader || ! method_exists( $reader, 'execute' ) ) {
		return null;
	}
	try {
		$got = $reader->execute( array( 'group' => $group, 'include' => array_values( array_unique( $ids ) ), 'per_page' => 100 ) );
	} catch ( Throwable $e ) {
		return null;
	}
	if ( ! is_array( $got ) || empty( $got['settings'] ) || ! is_array( $got['settings'] ) ) {
		return null;
	}
	$current = array();
	foreach ( $got['settings'] as $row ) {
		if ( is_array( $row ) && isset( $row['id'], $row['value'] ) ) {
			$current[ (string) $row['id'] ] = array(
				'type'  => isset( $row['type'] ) ? (string) $row['type'] : '',
				'value' => $row['value'],
			);
		}
	}
	$previous = array();
	foreach ( $ids as $id ) {
		if ( ! isset( $current[ $id ] ) ) {
			return null; // Cannot rebuild the whole change, so offer no one-click undo.
		}
		$list       = in_array( $current[ $id ]['type'], array( 'multiselect', 'multi_select_countries' ), true );
		$previous[] = $list
			? array( 'id' => $id, 'values' => $current[ $id ]['value'] )
			: array( 'id' => $id, 'value' => $current[ $id ]['value'] );
	}
	return array(
		'state' => array(
			'ability'  => 'woocommerce/settings-update',
			'group'    => $group,
			'settings' => $previous,
		),
		'hint'  => array(
			'note' => 'Put the old store settings back under WooCommerce → Settings.',
		),
	);
}

/**
 * WPCode snippet status read through WPCode's own get-snippet ability, for
 * the one-click undo of wpcode/set-snippet-status, and WooCommerce store
 * settings through bt_mcp_wc_settings_before. Null for every other
 * ability: other plugins' code has no generic before-state.
 *
 * @param array $args Call arguments (ability, input).
 * @return array|null
 */
function bt_mcp_capture_ability( $args ) {
	$ability = isset( $args['ability'] ) && is_string( $args['ability'] ) ? $args['ability'] : '';
	$input   = isset( $args['input'] ) && is_array( $args['input'] ) ? $args['input'] : array();
	if ( 'woocommerce/settings-update' === $ability ) {
		return bt_mcp_wc_settings_before( $input );
	}
	if ( 'wpcode/set-snippet-status' !== $ability || empty( $input['id'] ) || ! is_numeric( $input['id'] ) ) {
		return null;
	}
	$id   = absint( $input['id'] );
	$read = null;
	if ( $id > 0 && function_exists( 'wp_get_ability' ) ) {
		try {
			$reader = wp_get_ability( 'wpcode/get-snippet' );
			if ( $reader && method_exists( $reader, 'execute' ) ) {
				$got = $reader->execute( array( 'id' => $id ) );
				if ( is_array( $got ) ) {
					$read = $got;
				}
			}
		} catch ( Throwable $e ) {
			$read = null;
		}
	}
	if ( $id <= 0 || ! is_array( $read ) || ! array_key_exists( 'active', $read ) ) {
		return null;
	}
	return array(
		'state' => array(
			'ability' => $ability,
			'id'      => $id,
			'active'  => (bool) $read['active'],
			'snippet' => $read,
		),
		'hint'  => array(
			'note' => 'Switch the snippet back under Code Snippets.',
		),
	);
}

