<?php
/**
 * One-at-a-time lock for a checked change or a backup start.
 *
 * Uses the database's named lock (GET_LOCK) with the site's table prefix in
 * the name, so the database releases it by itself when the request dies. A
 * host without named locks falls back to one option row that expires after
 * five minutes.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Change_Lock {

	/** Seconds the option fallback stays held before it expires. */
	const OPTION_TTL = 300;

	/** Option row name for the fallback lock. */
	const OPTION = 'bt_mcp_change_lock';

	/**
	 * How this request holds the lock: null, 'db' or 'option'.
	 *
	 * @var string|null
	 */
	private static $held = null;

	/**
	 * Token written to the option fallback row.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Named lock name: prefix plus a fixed suffix, capped for MySQL.
	 *
	 * @return string
	 */
	public static function name() {
		global $wpdb;
		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '';
		return substr( 'bt_mcp_' . $prefix . 'change', 0, 64 );
	}

	/**
	 * The refusal when another request already holds the lock.
	 *
	 * @return WP_Error
	 */
	public static function busy_error() {
		return new WP_Error(
			'bt_mcp_change_in_progress',
			'Another checked change or backup start is already running on this site. Nothing was changed and nothing was queued. Try again in about 15 seconds.',
			array( 'status' => 409, 'retry_after' => 15 )
		);
	}

	/**
	 * Take the lock for this request.
	 *
	 * @return true|WP_Error
	 */
	public static function acquire() {
		global $wpdb;
		if ( null !== self::$held && self::held() ) {
			return self::busy_error();
		}
		self::$held = null;
		$name = self::name();
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- SELECT GET_LOCK is a locking call, not a row read; the name is bound by prepare().
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			if ( '1' === (string) $got || 1 === $got ) {
				// A host that falls back on another connection may hold the
				// option row while this one can use the named lock.
				wp_cache_delete( self::OPTION, 'options' );
				$row = get_option( self::OPTION, null );
				if ( is_array( $row ) && isset( $row['expires'] ) && (int) $row['expires'] > time() ) {
					self::$held = 'db';
					self::release();
					return self::busy_error();
				}
				self::$held = 'db';
				return true;
			}
			if ( '0' === (string) $got || 0 === $got ) {
				return self::busy_error();
			}
			// Null or false means the host does not support named locks.
		}
		return self::acquire_option();
	}

	/**
	 * Option-row fallback: add_option() fails when the row already exists.
	 *
	 * @return true|WP_Error
	 */
	private static function acquire_option() {
		global $wpdb;
		$current = get_option( self::OPTION, null );
		if ( is_array( $current ) && isset( $current['expires'] ) && (int) $current['expires'] <= time() ) {
			// Compare-and-delete so a racing request cannot remove a fresh
			// row this one never saw.
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- deletes one expired lock row; both values are bound by prepare().
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, maybe_serialize( $current ) ) );
			} else {
				delete_option( self::OPTION );
			}
			// The direct delete skipped the option cache; drop the expired
			// row there so the check below sees it gone.
			wp_cache_delete( self::OPTION, 'options' );
		}
		if ( false !== get_option( self::OPTION, false ) ) {
			return self::busy_error();
		}
		$token = bin2hex( random_bytes( 8 ) );
		$row   = array(
			'token'   => $token,
			'expires' => time() + self::OPTION_TTL,
		);
		if ( ! add_option( self::OPTION, $row, '', false ) ) {
			return self::busy_error();
		}
		$back = get_option( self::OPTION, null );
		if ( ! is_array( $back ) || ! isset( $back['token'] ) || ! hash_equals( $token, (string) $back['token'] ) ) {
			delete_option( self::OPTION );
			return self::busy_error();
		}
		self::$held  = 'option';
		self::$token = $token;
		return true;
	}

	/**
	 * Release the lock this request holds.
	 */
	public static function release() {
		global $wpdb;
		if ( 'db' === self::$held ) {
			$name = self::name();
			if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- RELEASE_LOCK releases the named lock; the name is bound by prepare().
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		} elseif ( 'option' === self::$held ) {
			wp_cache_delete( self::OPTION, 'options' );
			$current = get_option( self::OPTION, null );
			if ( is_array( $current ) && isset( $current['token'] ) && hash_equals( self::$token, (string) $current['token'] ) ) {
				if ( is_object( $wpdb ) && method_exists( $wpdb, 'query' ) && isset( $wpdb->options ) ) {
					// Compare-and-delete so a successor row that replaced this
					// one between the read and delete is left alone.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- deletes one lock row; both values are bound by prepare().
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::OPTION, maybe_serialize( $current ) ) );
				} else {
					delete_option( self::OPTION );
				}
				wp_cache_delete( self::OPTION, 'options' );
			}
		}
		self::$held  = null;
		self::$token = '';
	}

	/**
	 * Whether this request still holds the lock. A dropped database
	 * connection releases the named lock, so recheck before each step.
	 *
	 * @return bool
	 */
	public static function held() {
		if ( null === self::$held ) {
			return false;
		}
		$still = 'db' === self::$held ? self::db_still_held() : self::option_still_held();
		if ( ! $still ) {
			self::$held  = null;
			self::$token = '';
		}
		return $still;
	}

	/**
	 * Whether the database still shows this connection holding the lock.
	 *
	 * @return bool
	 */
	private static function db_still_held() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- IS_USED_LOCK is a locking check, not a row read; the name is bound by prepare().
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), 1, 0)', self::name() ) );
		return '1' === (string) $got || 1 === $got;
	}

	/**
	 * Whether the fallback option row still carries this request's token.
	 *
	 * @return bool
	 */
	private static function option_still_held() {
		wp_cache_delete( self::OPTION, 'options' );
		$current = get_option( self::OPTION, null );
		return is_array( $current )
			&& isset( $current['token'], $current['expires'] )
			&& (int) $current['expires'] > time()
			&& hash_equals( self::$token, (string) $current['token'] );
	}
}
