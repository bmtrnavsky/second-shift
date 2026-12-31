<?php
/**
 * BT-MCP audit log: one row per tool call, success or denial.
 *
 * Personal v1 storage: a small custom table (no token tables, no post-type
 * clutter). Retention capped at BT_MCP_AUDIT_RETENTION_DAYS; prune runs on
 * twice-daily cron. Readable from the BT-MCP settings screen.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Audit {

	/**
	 * Table name (without prefix placeholder resolved at call time).
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bt_mcp_audit';
	}

	/**
	 * Create the audit table. Safe to run on every activation.
	 */
	public static function create_table() {
		global $wpdb;
		$table          = self::table();
		$charset_collate = $wpdb->get_charset_collate();
		$sql            = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			logged_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			tool_name varchar(120) NOT NULL DEFAULT '',
			args_hash char(64) NOT NULL DEFAULT '',
			result varchar(20) NOT NULL DEFAULT '',
			detail varchar(255) NOT NULL DEFAULT '',
			target varchar(190) NOT NULL DEFAULT '',
			ip varchar(64) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY tool_name (tool_name),
			KEY logged_at (logged_at)
		) {$charset_collate};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Hash the arguments. wp_json_encode() returns false on invalid UTF-8, which
	 * would make every such call hash alike, so fall back to serialize().
	 *
	 * The hashed input is canonicalized first: array keys are sorted (PHP
	 * arrays and wp_json_encode preserve insertion order, so the same
	 * arguments in a different order would otherwise hash differently),
	 * every string value is truncated to 1 kB, and the encoded form is
	 * capped at 4 kB. A post's full content must never change what lands
	 * in the audit row: only a bounded prefix feeds the hash.
	 *
	 * @param array $args Tool arguments.
	 * @return string
	 */
	private static function hash_args( $args ) {
		$json = wp_json_encode( self::hash_canonical( (array) $args ) );
		if ( false === $json || null === $json ) {
			$json = serialize( (array) $args ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- hashing only.
		}
		$json = (string) $json;
		if ( strlen( $json ) > 4096 ) {
			$json = substr( $json, 0, 4096 );
		}
		return hash( 'sha256', $json );
	}

	/**
	 * Canonical form of the hashed arguments: sorted keys, truncated
	 * strings, bounded depth. Anything unexpected (resources, closures,
	 * runaway nesting) collapses to a short marker instead of breaking
	 * the encode or smuggling unbounded bytes into the hash input.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private static function hash_canonical( $value, $depth = 0 ) {
		if ( $depth > 20 ) {
			return '[...]';
		}
		if ( is_string( $value ) ) {
			return strlen( $value ) > 1024 ? substr( $value, 0, 1024 ) : $value;
		}
		if ( is_array( $value ) ) {
			ksort( $value );
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::hash_canonical( $item, $depth + 1 );
			}
			return $value;
		}
		if ( is_object( $value ) ) {
			return self::hash_canonical( (array) $value, $depth + 1 );
		}
		if ( is_resource( $value ) ) {
			return '[resource]';
		}
		return $value;
	}

	/**
	 * Short, redacted description of what a call touched, e.g.
	 * "id=12", "plugin=akismet/akismet.php", "method=POST route=/wp/v2/posts".
	 * Only identifier-like arguments are read; values, passwords, content and
	 * anything unlisted are never copied.
	 *
	 * @param array $args Tool arguments.
	 * @return string At most 190 characters.
	 */
	public static function target_summary( $args ) {
		$keys  = array( 'method', 'route', 'id', 'user_id', 'post_id', 'term_id', 'comment_id', 'plugin', 'theme', 'stylesheet', 'template', 'slug', 'taxonomy', 'key', 'hook', 'event', 'structure', 'url', 'nonce', 'pre', 'ability' );
		$parts = array();
		foreach ( $keys as $key ) {
			if ( ! isset( $args[ $key ] ) || ! is_scalar( $args[ $key ] ) || is_bool( $args[ $key ] ) ) {
				continue;
			}
			$value = preg_replace( '/[^ -~]/', '', (string) $args[ $key ] );
			if ( 'url' === $key ) {
				// Never log userinfo or a query string (signed-URL secrets).
				$value = preg_replace( '#^([a-z][a-z0-9+.\-]*://)[^/@]*@#i', '$1', (string) $value );
				$value = preg_replace( '/[?#].*$/', '', (string) $value );
			}
			$parts[] = $key . '=' . substr( (string) $value, 0, 80 );
		}
		return substr( implode( ' ', $parts ), 0, 190 );
	}

	/**
	 * Build the row.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Arguments.
	 * @param string $result    Result.
	 * @param string $detail    Detail.
	 * @return array
	 */
	private static function row( $tool_name, $args, $result, $detail ) {
		// Crash recovery logs before pluggable.php loads, where these two do not exist yet.
		$logged_in = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
		return array(
			'logged_at' => current_time( 'mysql' ),
			'user_id'   => $logged_in && function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'tool_name' => substr( (string) $tool_name, 0, 120 ),
			'args_hash' => self::hash_args( $args ),
			'result'    => substr( (string) $result, 0, 20 ),
			'detail'    => substr( (string) $detail, 0, 255 ),
			'target'    => self::target_summary( (array) $args ),
			'ip'        => substr( self::client_ip(), 0, 64 ),
		);
	}

	/**
	 * Insert a row, tolerating a table that predates the target column.
	 *
	 * @param array $row Row.
	 * @return int Row id, or 0 when the insert failed.
	 */
	private static function insert_row( $row ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- audit table is ours.
		$ok = $wpdb->insert( self::table(), $row );
		if ( false === $ok ) {
			unset( $row['target'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- audit table is ours.
			$ok = $wpdb->insert( self::table(), $row );
		}
		return ( false === $ok ) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Record one tool call. Never throws — audit failure must not break the call.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Tool arguments (stored as SHA-256 hash, not cleartext).
	 * @param string $result    'ok' or 'denied' or 'error'.
	 * @param string $detail    Short detail (capability, error code, handler stub note).
	 * @return int Row id (0 if the insert failed).
	 */
	public static function log( $tool_name, $args, $result, $detail = '' ) {
		return self::insert_row( self::row( $tool_name, $args, $result, $detail ) );
	}

	/**
	 * Write an 'attempt' row BEFORE a dangerous handler runs, so a fatal,
	 * timeout or OOM mid-call still leaves a record.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Arguments.
	 * @return int Row id (0 if the insert failed).
	 */
	public static function begin( $tool_name, $args ) {
		return self::insert_row( self::row( $tool_name, $args, 'attempt', '' ) );
	}

	/**
	 * Close an attempt row with its outcome; falls back to a fresh row when the
	 * attempt row could not be written or updated.
	 *
	 * @param int    $id        Row id from begin().
	 * @param string $tool_name Tool name.
	 * @param array  $args      Arguments.
	 * @param string $result    'ok' or 'error'.
	 * @param string $detail    Detail.
	 */
	public static function finish( $id, $tool_name, $args, $result, $detail = '' ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id > 0 && method_exists( $wpdb, 'update' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- audit table is ours; a write is never cached.
			$ok = $wpdb->update(
				self::table(),
				array(
					'result' => substr( (string) $result, 0, 20 ),
					'detail' => substr( (string) $detail, 0, 255 ),
				),
				array( 'id' => $id )
			);
			if ( false !== $ok ) {
				return;
			}
		}
		self::log( $tool_name, $args, $result, $detail );
	}

	/**
	 * Best-effort client IP (log only, never auth).
	 *
	 * Default: REMOTE_ADDR, because X-Forwarded-For is client-controlled and
	 * would let a caller write any address into the forensic record.
	 *
	 * Behind a proxy the default is useless (every row shows the proxy), so
	 * a site can declare its proxy hops. Only when REMOTE_ADDR is itself a
	 * declared proxy is X-Forwarded-For read, and then the chain is walked
	 * from the right (the hop nearest us) leftwards: trusted hops are
	 * skipped and the first untrusted address wins. A malformed hop makes
	 * the whole chain unusable and the function falls back to REMOTE_ADDR —
	 * the proxy's own address — rather than guessing.
	 *
	 * Declare hops in wp-config.php:
	 *   define( 'BT_MCP_TRUSTED_PROXIES', array( '10.0.0.0/8', '2400:cb00::/32' ) );
	 * or from a small plugin:
	 *   add_filter( 'bt_mcp_trusted_proxies', fn( $list ) => array_merge( $list, array( '172.16.0.0/12' ) ) );
	 *
	 * @return string At most 45 characters, or '' when unknown.
	 */
	public static function client_ip() {
		$remote = self::clean_ip( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '' );
		if ( '' === $remote || ! self::is_trusted_proxy( $remote ) ) {
			return $remote;
		}

		$chain = self::forwarded_chain();
		if ( null === $chain ) {
			return $remote;
		}
		for ( $i = count( $chain ) - 1; $i >= 0; $i-- ) {
			$ip = $chain[ $i ];
			if ( self::is_trusted_proxy( $ip ) ) {
				continue;
			}
			return $ip;
		}
		return $remote;
	}

	/**
	 * Parse X-Forwarded-For into a clean hop list.
	 *
	 * @return string[]|null Hops left-to-right, or null when the header is
	 *                       oversized, empty, or contains a non-IP element.
	 */
	private static function forwarded_chain() {
		$raw = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		if ( '' === $raw || strlen( $raw ) > 1024 ) {
			return null;
		}
		$parts = explode( ',', $raw );
		if ( count( $parts ) > 20 ) {
			return null;
		}
		$chain = array();
		foreach ( $parts as $part ) {
			$ip = self::clean_ip( $part );
			if ( '' === $ip ) {
				return null;
			}
			$chain[] = $ip;
		}
		return $chain;
	}

	/**
	 * Normalise one address: trim, drop an optional port, validate.
	 *
	 * @param mixed $value Raw value.
	 * @return string Canonical IP, or '' when it is not one.
	 */
	private static function clean_ip( $value ) {
		$ip = trim( (string) $value, " 	\n\r\0\x0B\"'" );
		if ( '' === $ip ) {
			return '';
		}
		// "203.0.113.9:4711" and "[2001:db8::1]:443".
		if ( preg_match( '/^\[([0-9a-fA-F:.]+)\](?::\d{1,5})?$/', $ip, $m ) ) {
			$ip = $m[1];
		} elseif ( preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/', $ip, $m ) ) {
			$ip = $m[1];
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		return substr( $ip, 0, 45 );
	}

	/**
	 * Whether an address is a declared proxy hop.
	 *
	 * @param string $ip Address.
	 * @return bool
	 */
	private static function is_trusted_proxy( $ip ) {
		$list = array();
		if ( defined( 'BT_MCP_TRUSTED_PROXIES' ) && is_array( BT_MCP_TRUSTED_PROXIES ) ) {
			$list = BT_MCP_TRUSTED_PROXIES;
		}
		if ( function_exists( 'apply_filters' ) ) {
			$list = (array) apply_filters( 'bt_mcp_trusted_proxies', $list );
		}
		foreach ( $list as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false === strpos( $entry, '/' ) ) {
				if ( $entry === $ip ) {
					return true;
				}
				continue;
			}
			if ( self::ip_in_cidr( $ip, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * CIDR membership for IPv4 and IPv6. Family mismatch is false.
	 *
	 * @param string $ip   Address.
	 * @param string $cidr Network, e.g. 10.0.0.0/8.
	 * @return bool
	 */
	private static function ip_in_cidr( $ip, $cidr ) {
		$parts = explode( '/', $cidr, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		$net   = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input is handled below.
		$addr  = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validated by clean_ip().
		$bits  = (int) $parts[1];
		if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
			return false;
		}
		$max = strlen( $net ) * 8;
		if ( $bits < 0 || $bits > $max ) {
			return false;
		}
		$whole = intdiv( $bits, 8 );
		$rest  = $bits % 8;
		if ( substr( $net, 0, $whole ) !== substr( $addr, 0, $whole ) ) {
			return false;
		}
		if ( 0 === $rest ) {
			return true;
		}
		$mask = 0xFF << ( 8 - $rest ) & 0xFF;
		return ( ord( $net[ $whole ] ) & $mask ) === ( ord( $addr[ $whole ] ) & $mask );
	}

	/**
	 * Recent rows for the admin screen.
	 *
	 * @param int $limit Row count.
	 * @return array
	 */
	public static function recent( $limit = 100 ) {
		global $wpdb;
		$table = self::table();
		$limit = max( 1, min( 500, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; the limit is bound by prepare(); audit reads must be live.
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
	}

	/**
	 * WHERE clause and values for the allowlisted audit filters.
	 *
	 * Only these keys are ever read, and every value is bound with prepare();
	 * a filter name outside this list is ignored, not interpolated.
	 *
	 * @param array $filters user_id, tool_name, result, detail, since, until, before_id.
	 * @return array Keys: sql, values.
	 */
	private static function where( $filters ) {
		$clauses = array();
		$values  = array();
		foreach ( (array) $filters as $key => $value ) {
			if ( 'user_id' === $key ) {
				$clauses[] = 'user_id = %d';
				$values[]  = (int) $value;
			} elseif ( 'tool_name' === $key ) {
				$clauses[] = 'tool_name = %s';
				$values[]  = (string) $value;
			} elseif ( 'result' === $key ) {
				$clauses[] = 'result = %s';
				$values[]  = (string) $value;
			} elseif ( 'detail' === $key ) {
				$clauses[] = 'detail = %s';
				$values[]  = (string) $value;
			} elseif ( 'since' === $key ) {
				$clauses[] = 'logged_at >= %s';
				$values[]  = (string) $value;
			} elseif ( 'until' === $key ) {
				$clauses[] = 'logged_at <= %s';
				$values[]  = (string) $value;
			} elseif ( 'before_id' === $key ) {
				$clauses[] = 'id <= %d';
				$values[]  = (int) $value;
			}
		}
		return array(
			'sql'    => $clauses ? ' WHERE ' . implode( ' AND ', $clauses ) : '',
			'values' => $values,
		);
	}

	/**
	 * One page of audit rows, newest first, with allowlisted filters.
	 *
	 * @param array $filters user_id, tool_name, result, detail, since, until, before_id.
	 * @param int   $limit   Rows.
	 * @param int   $offset  Rows to skip.
	 * @return array
	 */
	public static function query( $filters, $limit = 50, $offset = 0 ) {
		global $wpdb;
		$table  = self::table();
		$limit  = max( 1, min( 5000, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$where  = self::where( $filters );
		$sql    = "SELECT * FROM {$table}" . $where['sql'] . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$values = array_merge( $where['values'], array( $limit, $offset ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prefixed table plus fixed clauses from the where() allowlist; every value is bound by prepare() here.
		return $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
	}

	/**
	 * Row count for the same filters.
	 *
	 * @param array $filters Filters.
	 * @return int
	 */
	public static function count( $filters ) {
		global $wpdb;
		$table  = self::table();
		$where  = self::where( $filters );
		$sql    = "SELECT COUNT(*) FROM {$table}" . $where['sql'];
		if ( ! $where['values'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prefixed table only; this branch has no values to bind.
			return (int) $wpdb->get_var( $sql );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is the prefixed table plus fixed clauses from the where() allowlist; every value is bound by prepare() here.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $where['values'] ) );
	}

	/**
	 * Highest row id, for the audit tool's paging snapshot.
	 *
	 * @return int
	 */
	public static function max_id() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; no input.
		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
	}

	/**
	 * Highest row id for one user, so an approval replay reports only its
	 * own account's audit row.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public static function max_id_for_user( $user_id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; the user id is bound.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$table} WHERE user_id = %d", (int) $user_id ) );
	}

	/**
	 * Delete rows older than the retention window.
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( BT_MCP_AUDIT_RETENTION_DAYS * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a constant; the cutoff is bound by prepare().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE logged_at < %s", $cutoff ) );
	}
}
