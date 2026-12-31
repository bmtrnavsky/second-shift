<?php
/**
 * Extra WordPress stubs for the security harness.
 *
 * Loaded after b9-stubs.php, which already models users, options, caps, the
 * wpdb shim and the Smart tables. This file adds only what the notice,
 * lifecycle, proxy-IP, scope and taint paths touch: URL helpers, the admin
 * screen object, the CRON registry, transients removal, Application Password
 * presence and scoped-credential helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wp/' );
}
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	define( 'WP_UNINSTALL_PLUGIN', true );
}

/* ---------------------------------------------------------------- */
/* URL helpers                                                       */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' );
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return untrailingslashit( $value ) . '/';
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
}

/* ---------------------------------------------------------------- */
/* Admin screen                                                      */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'get_current_screen' ) ) {
	function get_current_screen() {
		if ( empty( $GLOBALS['current_screen_id'] ) ) {
			return null;
		}
		$screen     = new stdClass();
		$screen->id = $GLOBALS['current_screen_id'];
		return $screen;
	}
}

/* ---------------------------------------------------------------- */
/* CRON registry                                                     */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		return isset( $GLOBALS['cron'][ $hook ] ) ? (int) $GLOBALS['cron'][ $hook ] : false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ) {
		$GLOBALS['cron'][ $hook ] = (int) $timestamp;
		return true;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['cron'][ $hook ] = (int) $timestamp;
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		$had = isset( $GLOBALS['cron'][ $hook ] );
		unset( $GLOBALS['cron'][ $hook ] );
		$GLOBALS['cron_cleared'][] = $hook;
		return $had ? 1 : 0;
	}
}
if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, $hook, $args = array() ) {
		unset( $GLOBALS['cron'][ $hook ] );
		return true;
	}
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( $file, $callback ) {
		$GLOBALS['deactivation_hook'] = $callback;
		return true;
	}
}
if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( $file, $callback ) {
		$GLOBALS['activation_hook'] = $callback;
		return true;
	}
}

/* ---------------------------------------------------------------- */
/* Transients (delete only; get/set come from b9-stubs)              */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $name ) {
		$had = isset( $GLOBALS['transients'][ $name ] );
		unset( $GLOBALS['transients'][ $name ] );
		$GLOBALS['transients_deleted'][] = $name;
		return $had;
	}
}

/* ---------------------------------------------------------------- */
/* Application Passwords                                             */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'wp_is_application_passwords_available' ) ) {
	function wp_is_application_passwords_available() {
		return ! isset( $GLOBALS['app_passwords_available'] ) || (bool) $GLOBALS['app_passwords_available'];
	}
}
if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
	function rest_get_authenticated_app_password() {
		return isset( $GLOBALS['authenticated_app_password'] ) ? $GLOBALS['authenticated_app_password'] : null;
	}
}
if ( ! class_exists( 'WP_Application_Passwords' ) ) {
	class WP_Application_Passwords {
		const USERMETA_KEY_APPLICATION_PASSWORDS = '_application_passwords';

		/**
		 * Fixture rows: array of array( 'uuid', 'name', 'password' ).
		 *
		 * @param int $user_id User ID.
		 * @return array
		 */
		public static function get_user_application_passwords( $user_id ) {
			$rows = isset( $GLOBALS['app_passwords'][ (int) $user_id ] ) ? $GLOBALS['app_passwords'][ (int) $user_id ] : array();
			return array_values( $rows );
		}
	}
}

/* ---------------------------------------------------------------- */
/* Misc                                                              */
/* ---------------------------------------------------------------- */

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '' ) {
		throw new RuntimeException( 'wp_die: ' . (string) $message );
	}
}
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $sql ) {
		$GLOBALS['dbdelta'][] = $sql;
		return array();
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return 1;
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return true;
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $text ) {
		return trim( wp_strip_all_tags( (string) $text ) );
	}
}
if ( ! function_exists( 'wp_get_environment_type' ) ) {
	function wp_get_environment_type() {
		return 'local';
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args = array() ) {
		$GLOBALS['abilities'][ $name ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( $slug, $args = array() ) {
		return true;
	}
}

/**
 * Reset the extra fixture state (called by each security test group).
 */
function security_reset() {
	bt_mcp_test_reset();
	$GLOBALS['filters']              = array();
	$GLOBALS['cron']                 = array();
	$GLOBALS['cron_cleared']         = array();
	$GLOBALS['transients_deleted']   = array();
	$GLOBALS['current_screen_id']    = 'settings_page_bt-mcp';
	$GLOBALS['authenticated_app_password'] = null;
	$GLOBALS['app_passwords']        = array();
	$GLOBALS['app_passwords_available'] = true;
	$GLOBALS['dbdelta']              = array();
	$GLOBALS['options']['bt_mcp_connecting_user'] = 1;
	$GLOBALS['options']['bt_mcp_admin_user']      = 1;
	$GLOBALS['options']['permalink_structure']    = '/%postname%/';
	if ( isset( $GLOBALS['wpdb'] ) ) {
		$GLOBALS['wpdb']->queries = array();
	}
}
