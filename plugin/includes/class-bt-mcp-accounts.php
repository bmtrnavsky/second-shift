<?php
/**
 * Allowed WordPress accounts that may connect an agent.
 *
 * One list holds every account allowed to use the server, with an optional
 * Application Password pin and an optional credential limit for each. The
 * list is the only thing that decides who may connect; an empty list lets
 * nobody in. Only the settings screen writes it. The old single-account
 * options are read as the first entry on an upgraded site, so 1.0.2 keeps
 * its one account until the owner changes the list.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Accounts {

	const OPTION = 'bt_mcp_connecting_users';

	/**
	 * Password UUID to report as the current one, while an approved call is
	 * replayed from wp-admin. Null means read the request.
	 *
	 * @var string|null
	 */
	private static $request_uuid = null;

	/**
	 * Hook the Application Password deletion cleanup.
	 */
	public static function init() {
		add_action( 'wp_delete_application_password', array( __CLASS__, 'on_password_deleted' ), 10, 2 );
	}

	/**
	 * Stored list, or null when the option has never been saved.
	 *
	 * @return array|null
	 */
	public static function stored() {
		$value = get_option( self::OPTION, null );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Allowed accounts, normalised. A missing list falls back to the old
	 * single connecting account; a saved empty list allows nobody.
	 *
	 * @return array List of {user_id, uuid, limit}.
	 */
	public static function all() {
		$stored = self::stored();
		if ( null !== $stored ) {
			return self::normalize( $stored );
		}
		return self::legacy();
	}

	/**
	 * The 1.0.2 single account as a one-entry list.
	 *
	 * @return array
	 */
	private static function legacy() {
		$user = (int) get_option( 'bt_mcp_connecting_user', 0 );
		if ( $user <= 0 ) {
			return array();
		}
		$uuid = strtolower( trim( (string) get_option( 'bt_mcp_app_password_uuid', '' ) ) );
		return array(
			array(
				'user_id' => $user,
				'uuid'    => self::valid_uuid( $uuid ) ? $uuid : '',
				'limit'   => '',
			),
		);
	}

	/**
	 * Clean a list into the stored shape, one entry per account.
	 *
	 * @param array $rows Raw rows.
	 * @return array
	 */
	public static function normalize( $rows ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $rows as $row ) {
			if ( is_object( $row ) ) {
				$row = (array) $row;
			}
			if ( ! is_array( $row ) ) {
				continue;
			}
			$user = isset( $row['user_id'] ) ? (int) $row['user_id'] : 0;
			if ( $user <= 0 || isset( $seen[ $user ] ) ) {
				continue;
			}
			$uuid  = isset( $row['uuid'] ) ? strtolower( trim( (string) $row['uuid'] ) ) : '';
			$limit = isset( $row['limit'] ) ? strtolower( trim( (string) $row['limit'] ) ) : '';
			if ( ! in_array( $limit, array( 'read', 'content' ), true ) ) {
				$limit = '';
			}
			$out[]          = array(
				'user_id' => $user,
				'uuid'    => self::valid_uuid( $uuid ) ? $uuid : '',
				'limit'   => $limit,
			);
			$seen[ $user ] = true;
		}
		return $out;
	}

	/**
	 * Save a list and verify it by read-back.
	 *
	 * @param array $list List.
	 * @return bool Verified.
	 */
	public static function save( $list ) {
		$list = array_values( self::normalize( $list ) );
		$want = hash( 'sha256', (string) wp_json_encode( $list ) );
		$old  = get_option( self::OPTION, null );
		update_option( self::OPTION, $list, false );
		$back = get_option( self::OPTION, null );
		if ( is_array( $back ) && hash_equals( $want, hash( 'sha256', (string) wp_json_encode( self::normalize( $back ) ) ) ) ) {
			return true;
		}
		// Read-back did not match: put the previous list back so nothing changed.
		if ( null === $old ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $old, false );
		}
		return false;
	}

	/**
	 * The allowed entry for one user, or null.
	 *
	 * @param int $user_id User ID.
	 * @return array|null
	 */
	public static function entry_for_user( $user_id ) {
		$user_id = (int) $user_id;
		foreach ( self::all() as $entry ) {
			if ( (int) $entry['user_id'] === $user_id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Whether any account is allowed.
	 *
	 * @return bool
	 */
	public static function has_any() {
		return ! empty( self::all() );
	}

	/**
	 * First allowed user ID, or 0.
	 *
	 * @return int
	 */
	public static function first_user_id() {
		$list = self::all();
		return $list ? (int) $list[0]['user_id'] : 0;
	}

	/**
	 * Application Password UUID of the current request, lower case.
	 *
	 * @return string
	 */
	public static function current_uuid() {
		if ( null !== self::$request_uuid ) {
			return self::$request_uuid;
		}
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		return is_string( $uuid ) ? strtolower( trim( $uuid ) ) : '';
	}

	/**
	 * Override the request's password UUID while an approved call is replayed
	 * from wp-admin, where no Application Password authenticates the request.
	 *
	 * @param string|null $uuid UUID, or null to go back to the request value.
	 */
	public static function set_request_uuid( $uuid ) {
		self::$request_uuid = null === $uuid ? null : strtolower( trim( (string) $uuid ) );
	}

	/**
	 * Transport check: the current account is allowed and its password is
	 * the allowed one when the entry pins a UUID. The caller has already
	 * required an Application Password.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Authenticated Application Password UUID.
	 * @return true|WP_Error
	 */
	public static function can_connect( $user_id, $uuid ) {
		$list = self::all();
		if ( ! $list ) {
			return new WP_Error( 'bt_mcp_no_connecting_user', 'No WordPress account is allowed to connect. Add one under Settings > Second Shift.', array( 'status' => 403 ) );
		}
		$entry = self::entry_for_user( $user_id );
		if ( ! $entry ) {
			return new WP_Error( 'bt_mcp_wrong_user', 'This MCP server is not allowed to accept this WordPress account.', array( 'status' => 403 ) );
		}
		$uuid = strtolower( trim( (string) $uuid ) );
		if ( '' !== $entry['uuid'] && ! hash_equals( $entry['uuid'], $uuid ) ) {
			return new WP_Error( 'bt_mcp_wrong_credential', 'This account is limited to one specific Application Password.', array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * The current account's optional credential limit, or '' when none is set.
	 *
	 * @return string ''|'read'|'content'
	 */
	public static function request_limit() {
		$uuid = self::current_uuid();
		if ( '' === $uuid ) {
			return '';
		}
		$entry = self::entry_for_user( (int) get_current_user_id() );
		return $entry ? (string) $entry['limit'] : '';
	}

	/**
	 * Optional credential limit for one account, or '' when none is set.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function limit_for_user( $user_id ) {
		$entry = self::entry_for_user( $user_id );
		return $entry ? (string) $entry['limit'] : '';
	}

	/**
	 * Move the 1.0.2 single account into the list on first upgrade.
	 *
	 * @return bool Whether a list was written.
	 */
	public static function migrate() {
		if ( null !== self::stored() ) {
			return false;
		}
		$legacy = self::legacy();
		if ( ! $legacy ) {
			return false;
		}
		$ok = self::save( $legacy );
		if ( ! $ok ) {
			return false;
		}
		if ( class_exists( 'BT_MCP_Queue' ) && method_exists( 'BT_MCP_Queue', 'decline_pending' ) ) {
			// 1.0.2 waiting rows never recorded their password, so they
			// cannot be checked against a deletion or a rotated pin.
			BT_MCP_Queue::decline_pending( (int) $legacy[0]['user_id'], '', 'declined: password not recorded before upgrade' );
		}
		if ( class_exists( 'BT_MCP_Audit' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'ok', 'allowed accounts moved from the old single account' );
		}
		return $ok;
	}

	/**
	 * Lock the list while one change reads, edits and writes it, so two
	 * requests cannot both save a whole list and undo each other. Uses the
	 * database named lock; a host without it refuses the change instead of
	 * risking two writers.
	 *
	 * @return true|WP_Error
	 */
	private static function lock_acquire() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return new WP_Error( 'bt_mcp_accounts_busy', 'The allowed accounts cannot be changed right now. Try again.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- SELECT GET_LOCK is a locking call, not a row read; the name is bound by prepare().
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
		if ( '1' === (string) $got || 1 === $got ) {
			return true;
		}
		return new WP_Error( 'bt_mcp_accounts_busy', 'Another change to the allowed accounts is in progress. Reload the page and try again.' );
	}

	/**
	 * Release the database named lock held for this list write.
	 */
	private static function lock_release() {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- RELEASE_LOCK releases the named lock; the name is bound by prepare().
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
		}
	}

	/**
	 * Named lock name: table prefix plus a fixed suffix, capped for MySQL.
	 *
	 * @return string
	 */
	private static function lock_name() {
		global $wpdb;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return substr( 'bt_mcp_' . $prefix . 'accounts', 0, 64 );
	}

	/**
	 * Add one account to the list.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Optional Application Password UUID.
	 * @param string $limit   Optional credential limit: '', 'read' or 'content'.
	 * @param bool   $confirm Explicit confirmation.
	 * @return array|WP_Error The added entry, or error.
	 */
	public static function add( $user_id, $uuid, $limit, $confirm ) {
		$user_id = (int) $user_id;
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', 'bt_mcp_forbidden add' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing the allowed accounts needs manage_options.', array( 'status' => 403 ) );
		}
		if ( true !== $confirm ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', 'bt_mcp_confirm_required add' );
			return new WP_Error( 'bt_mcp_confirm_required', 'Tick the confirm box to add this account. Nothing changed.', array( 'status' => 409 ) );
		}
		if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'bt_mcp_bad_user', 'That WordPress account does not exist. Nothing changed.', array( 'status' => 400 ) );
		}
		$entry = self::clean_entry( $user_id, $uuid, $limit );
		if ( is_wp_error( $entry ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', $entry->get_error_code() . ' add' );
			return $entry;
		}
		$lock = self::lock_acquire();
		if ( is_wp_error( $lock ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', $lock->get_error_code() . ' add' );
			return $lock;
		}
		try {
			$list = self::all();
			foreach ( $list as $row ) {
				if ( (int) $row['user_id'] === $user_id ) {
					return new WP_Error( 'bt_mcp_account_exists', 'That account is already on the list. Remove it first to change its settings.', array( 'status' => 409 ) );
				}
				if ( '' !== $entry['uuid'] && '' !== $row['uuid'] && hash_equals( $row['uuid'], $entry['uuid'] ) ) {
					return new WP_Error( 'bt_mcp_uuid_in_use', 'That Application Password is already used by another account on the list.', array( 'status' => 409 ) );
				}
			}
			$list[] = $entry;
			$before = self::stored();
			if ( ! self::save( $list ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'error', 'allowed account add read-back mismatch' );
				return new WP_Error( 'bt_mcp_write_mismatch', 'The account list did not read back as written. Nothing changed.', array( 'status' => 500 ) );
			}
			if ( ! BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'ok', 'allowed account added' ) ) {
				self::restore_stored( $before );
				return new WP_Error( 'bt_mcp_audit_failed', 'The audit row could not be written, so the account list was left unchanged. Nothing changed.', array( 'status' => 500 ) );
			}
			return $entry;
		} finally {
			self::lock_release();
		}
	}

	/**
	 * Validate one entry's UUID and limit.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Application Password UUID or ''.
	 * @param string $limit   Limit.
	 * @return array|WP_Error
	 */
	private static function clean_entry( $user_id, $uuid, $limit ) {
		$uuid  = strtolower( trim( (string) $uuid ) );
		$limit = strtolower( trim( (string) $limit ) );
		if ( 'full' === $limit ) {
			$limit = '';
		}
		if ( ! in_array( $limit, array( '', 'read', 'content' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_account_limit', 'The password limit must be none, read-only or content-only. Nothing changed.', array( 'status' => 400 ) );
		}
		if ( '' !== $uuid ) {
			if ( ! self::valid_uuid( $uuid ) || ! self::uuid_belongs_to( $user_id, $uuid ) ) {
				return new WP_Error( 'bt_mcp_bad_app_password_uuid', 'That Application Password id is not one of this account\'s passwords. Nothing changed.', array( 'status' => 400 ) );
			}
		}
		return array(
			'user_id' => $user_id,
			'uuid'    => $uuid,
			'limit'   => $limit,
		);
	}

	/**
	 * Remove one account from the list and decline its waiting calls.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $confirm Explicit confirmation.
	 * @return true|WP_Error
	 */
	public static function remove( $user_id, $confirm ) {
		$user_id = (int) $user_id;
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', 'bt_mcp_forbidden remove' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing the allowed accounts needs manage_options.', array( 'status' => 403 ) );
		}
		if ( true !== $confirm ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', 'bt_mcp_confirm_required remove' );
			return new WP_Error( 'bt_mcp_confirm_required', 'Tick the confirm box to remove this account. Nothing changed.', array( 'status' => 409 ) );
		}
		$lock = self::lock_acquire();
		if ( is_wp_error( $lock ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'denied', $lock->get_error_code() . ' remove' );
			return $lock;
		}
		try {
			$list  = self::all();
			$kept  = array();
			$found = false;
			foreach ( $list as $row ) {
				if ( (int) $row['user_id'] === $user_id ) {
					$found = true;
					continue;
				}
				$kept[] = $row;
			}
			if ( ! $found ) {
				return new WP_Error( 'bt_mcp_account_missing', 'That account is not on the list. Nothing changed.', array( 'status' => 404 ) );
			}
			$before = self::stored();
			if ( ! self::save( $kept ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'error', 'allowed account remove read-back mismatch' );
				return new WP_Error( 'bt_mcp_write_mismatch', 'The account list did not read back as written. Nothing changed.', array( 'status' => 500 ) );
			}
			$declined = class_exists( 'BT_MCP_Queue' ) && method_exists( 'BT_MCP_Queue', 'decline_pending' ) ? BT_MCP_Queue::decline_pending( $user_id, '', 'declined: account removed' ) : 0;
			if ( false === $declined ) {
				self::restore_stored( $before );
				BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'error', 'allowed account remove: waiting calls not declined' );
				return new WP_Error( 'bt_mcp_accounts_decline_failed', 'The waiting calls for this account could not be declined, so the account was left on the list. Try again.', array( 'status' => 500 ) );
			}
			if ( ! BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'ok', 'allowed account removed' ) ) {
				self::restore_stored( $before );
				return new WP_Error( 'bt_mcp_audit_failed', 'The audit row could not be written, so the account list was left unchanged.', array( 'status' => 500 ) );
			}
			return true;
		} finally {
			self::lock_release();
		}
	}

	/**
	 * Put back the raw stored list captured before a failed write.
	 *
	 * @param array|null $before Stored option value, or null when absent.
	 */
	private static function restore_stored( $before ) {
		if ( null === $before ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $before, false );
		}
	}

	/**
	 * Decline waiting calls when WordPress deletes an Application Password.
	 *
	 * @param int   $user_id User ID.
	 * @param array $item    Deleted Application Password row.
	 */
	public static function on_password_deleted( $user_id, $item ) {
		$item = (array) $item;
		$uuid = isset( $item['uuid'] ) ? strtolower( trim( (string) $item['uuid'] ) ) : '';
		if ( '' === $uuid || (int) $user_id <= 0 ) {
			return;
		}
		if ( class_exists( 'BT_MCP_Queue' ) && method_exists( 'BT_MCP_Queue', 'decline_pending' ) ) {
			$declined = BT_MCP_Queue::decline_pending( (int) $user_id, $uuid, 'declined: password deleted' );
			if ( false === $declined && class_exists( 'BT_MCP_Audit' ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-accounts', array(), 'error', 'password deletion: waiting calls not declined' );
			}
		}
	}

	/**
	 * Whether a waiting call may still be approved: its account is on the
	 * list, the password that asked is still allowed, and that password
	 * still exists.
	 *
	 * @param array $row Queue row.
	 * @return true|WP_Error
	 */
	public static function approval_error( $row ) {
		if ( function_exists( 'wp_cache_delete' ) ) {
			// Another request may have changed the list since this one started.
			wp_cache_delete( self::OPTION, 'options' );
		}
		$user_id = isset( $row['user_id'] ) ? (int) $row['user_id'] : 0;
		$list    = self::all();
		$entry   = $list ? self::entry_for_user( $user_id ) : null;
		if ( ! $entry ) {
			return new WP_Error( 'bt_mcp_account_removed', 'The account that asked is no longer allowed to connect. Nothing was run.', array( 'status' => 403 ) );
		}
		$uuid = isset( $row['app_password_uuid'] ) ? strtolower( trim( (string) $row['app_password_uuid'] ) ) : '';
		if ( '' === $uuid ) {
			return new WP_Error( 'bt_mcp_password_gone', 'The password that asked is not recorded, so the call cannot be approved. Nothing was run.', array( 'status' => 403 ) );
		}
		if ( '' !== $entry['uuid'] && ! hash_equals( $entry['uuid'], $uuid ) ) {
			return new WP_Error( 'bt_mcp_wrong_credential', 'The password that asked is no longer the one allowed for this account. Nothing was run.', array( 'status' => 403 ) );
		}
		if ( ! self::password_exists( $user_id, $uuid ) ) {
			return new WP_Error( 'bt_mcp_password_gone', 'The password that asked was deleted. Nothing was run.', array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Whether a string is an Application Password UUID.
	 *
	 * @param string $uuid Candidate.
	 * @return bool
	 */
	public static function valid_uuid( $uuid ) {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower( (string) $uuid ) );
	}

	/**
	 * Whether a UUID is one of a user's current Application Passwords.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    UUID.
	 * @return bool
	 */
	public static function password_exists( $user_id, $uuid ) {
		if ( ! class_exists( 'WP_Application_Passwords' ) || ! method_exists( 'WP_Application_Passwords', 'get_user_application_passwords' ) ) {
			return false;
		}
		$uuid = strtolower( (string) $uuid );
		foreach ( (array) WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $item ) {
			if ( isset( $item['uuid'] ) && strtolower( (string) $item['uuid'] ) === $uuid ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Alias kept descriptive for callers validating an account entry.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    UUID.
	 * @return bool
	 */
	private static function uuid_belongs_to( $user_id, $uuid ) {
		return self::password_exists( $user_id, $uuid );
	}

	/**
	 * Plain account label for screens and the morning email.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	public static function user_label( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( $user && ! empty( $user->user_login ) ) {
			return (string) $user->user_login;
		}
		return sprintf( __( 'user #%d', 'bt-mcp' ), (int) $user_id );
	}
}
