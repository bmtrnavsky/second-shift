<?php
/**
 * Module registry for plugin-specific integrations.
 *
 * Each module lives in its own file under includes/modules/ (or a folder an
 * add-on supplies) and claims its tool handlers through the
 * bt_mcp_register_modules action. Built-in modules use the same action, so an
 * add-on can plug in without editing core.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Modules {

	/** @var array Tool name => absolute handler file. */
	private static $files = array();

	/** @var array Tool name => relative handler file name. */
	private static $names = array();

	/** @var array Module id => true. */
	private static $registered = array();

	/** @var bool */
	private static $booted = false;

	/** @var array Module ids shipped here; an add-on cannot take one. */
	private static $builtin_ids = array(
		'blocksy-spectra' => true,
		'rankmath'        => true,
		'litespeed'       => true,
		'code-snippets'   => true,
	);

	/**
	 * Fire the registration action so built-in and add-on modules claim tools.
	 */
	public static function init() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		// Shipped modules claim their files before any add-on callback runs.
		add_action( 'bt_mcp_register_modules', array( __CLASS__, 'register_builtin' ), -1000000 );
		do_action( 'bt_mcp_register_modules', __CLASS__ );
		// Test harnesses without live hooks skip the action; core modules must still load.
		if ( ! isset( self::$registered['blocksy-spectra'] ) ) {
			self::register_builtin();
		}
	}

	/**
	 * Claim the tool handlers of the plugin-specific modules shipped here.
	 */
	public static function register_builtin() {
		self::claim(
			'blocksy-spectra',
			array(
				'wp_get_blocksy_status'       => 'class-bt-mcp-handlers-blocksy-spectra.php',
				'wp_toggle_blocksy_extension' => 'class-bt-mcp-handlers-blocksy-spectra.php',
				'wp_get_spectra_census'       => 'class-bt-mcp-handlers-blocksy-spectra.php',
				'wp_update_spectra_attrs'     => 'class-bt-mcp-handlers-blocksy-spectra.php',
			),
			'',
			true
		);
		self::claim(
			'rankmath',
			array(
				'wp_get_rankmath_globals'    => 'class-bt-mcp-handlers-rankmath-globals.php',
				'wp_update_rankmath_globals' => 'class-bt-mcp-handlers-rankmath-globals.php',
				'wp_get_author_social'       => 'class-bt-mcp-handlers-author-social.php',
				'wp_update_author_social'    => 'class-bt-mcp-handlers-author-social.php',
			),
			'',
			true
		);
		self::claim(
			'litespeed',
			array(
				'wp_get_litespeed_config'    => 'class-bt-mcp-handlers-litespeed-config.php',
				'wp_update_litespeed_config' => 'class-bt-mcp-handlers-litespeed-config.php',
			),
			'',
			true
		);
		self::claim(
			'code-snippets',
			array(
				'wp_list_snippets'      => 'class-bt-mcp-handlers-snippets.php',
				'wp_get_snippet'        => 'class-bt-mcp-handlers-snippets.php',
				'wp_save_snippet'       => 'class-bt-mcp-handlers-snippets.php',
				'wp_activate_snippet'   => 'class-bt-mcp-handlers-snippets.php',
				'wp_deactivate_snippet' => 'class-bt-mcp-handlers-snippets.php',
			),
			'',
			true
		);
	}

	/**
	 * Register one module and the tools it handles.
	 *
	 * Shipped module ids and handlers are reserved. Among add-on modules,
	 * the first to claim a tool keeps it.
	 *
	 * @param string $id       Module id.
	 * @param array  $handlers Tool name => file name inside the module folder.
	 * @param string $dir      Optional absolute module folder; defaults to
	 *                         includes/modules/.
	 * @return bool False when the id is empty, reserved, or already registered.
	 */
	public static function register( $id, $handlers, $dir = '' ) {
		return self::claim( $id, $handlers, $dir, false );
	}

	/**
	 * Claim a module's handlers. A shipped module overwrites any earlier
	 * claim on its tools, so an add-on cannot displace it.
	 *
	 * @param string $id      Module id.
	 * @param array  $handlers Tool name => file name.
	 * @param string $dir     Optional absolute module folder.
	 * @param bool   $builtin True for a module shipped with the plugin.
	 * @return bool
	 */
	private static function claim( $id, $handlers, $dir, $builtin ) {
		$id = function_exists( 'sanitize_key' ) ? sanitize_key( (string) $id ) : preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $id ) );
		if ( '' === $id ) {
			return false;
		}
		if ( ! $builtin && ( isset( self::$builtin_ids[ $id ] ) || isset( self::$registered[ $id ] ) ) ) {
			return false;
		}
		$base = '' === $dir ? BT_MCP_DIR . 'includes/modules/' : trailingslashit( $dir );
		foreach ( (array) $handlers as $tool => $file ) {
			if ( ! is_string( $tool ) || ! is_string( $file ) || '' === $tool || '' === $file ) {
				continue;
			}
			if ( ! $builtin && isset( self::$names[ $tool ] ) ) {
				continue;
			}
			self::$names[ $tool ] = $file;
			self::$files[ $tool ] = $base . ltrim( $file, '/\\' );
		}
		self::$registered[ $id ] = true;
		return true;
	}

	/**
	 * Tool name => module file name, for the registry's handler map.
	 *
	 * @return array
	 */
	public static function handler_map() {
		return self::$names;
	}

	/**
	 * Absolute handler file for a tool, or '' when no module claims it.
	 *
	 * @param string $tool Tool name.
	 * @return string
	 */
	public static function file( $tool ) {
		return isset( self::$files[ $tool ] ) ? self::$files[ $tool ] : '';
	}

	/**
	 * Forget every registration. Used by tests that boot the registry twice.
	 */
	public static function reset() {
		self::$files      = array();
		self::$names      = array();
		self::$registered = array();
		self::$booted     = false;
	}
}
