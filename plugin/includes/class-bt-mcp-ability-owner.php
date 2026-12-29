<?php
/**
 * Remembers which plugin owns each registered Abilities API action, from the
 * file its execute callback is declared in.
 *
 * A settings or code action from another plugin can break the site with no
 * saved before-state to put back. The site check then needs to switch the
 * owning plugin off. This map is the proof of ownership: a callback declared
 * outside an ordinary plugin folder has no proven owner.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Ability_Owner {

	/** Ability name => owner {slug, file}. */
	private static $owners = array();

	/** Whether the registration filter was attached. */
	private static $watching = false;

	/**
	 * Attach the registration filter. Safe to call more than once.
	 */
	public static function watch() {
		if ( self::$watching ) {
			return;
		}
		self::$watching = true;
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'note' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Record one ability's owning plugin at registration time.
	 *
	 * @param array  $args Ability arguments.
	 * @param string $name Ability name.
	 * @return array Unchanged arguments.
	 */
	public static function note( $args, $name ) {
		$name = (string) $name;
		if ( '' !== $name && ! isset( self::$owners[ $name ] ) && is_array( $args ) ) {
			$file = self::callback_file( isset( $args['execute_callback'] ) ? $args['execute_callback'] : null );
			$slug = self::plugin_slug( $file );
			if ( '' !== $slug ) {
				self::$owners[ $name ] = array( 'slug' => $slug, 'file' => $file );
			}
		}
		return $args;
	}

	/**
	 * Declaration file of an execute callback, or '' when it cannot be read.
	 *
	 * @param mixed $callback Callback.
	 * @return string
	 */
	private static function callback_file( $callback ) {
		try {
			if ( $callback instanceof Closure ) {
				$ref = new ReflectionFunction( $callback );
				return (string) $ref->getFileName();
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$ref = new ReflectionMethod( $callback[0], $callback[1] );
				return (string) $ref->getFileName();
			}
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				list( $class, $method ) = explode( '::', $callback, 2 );
				$ref = new ReflectionMethod( $class, $method );
				return (string) $ref->getFileName();
			}
			if ( is_string( $callback ) && function_exists( $callback ) ) {
				$ref = new ReflectionFunction( $callback );
				return (string) $ref->getFileName();
			}
		} catch ( Throwable $e ) {
			return '';
		}
		return '';
	}

	/**
	 * Plugin folder slug when the callback file sits inside a plugin folder.
	 *
	 * @param string $file File path.
	 * @return string Slug, or '' when the file is outside the plugins folder.
	 */
	private static function plugin_slug( $file ) {
		$file = str_replace( '\\', '/', (string) $file );
		if ( '' === $file || ! defined( 'WP_PLUGIN_DIR' ) ) {
			return '';
		}
		$root = rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/';
		if ( 0 !== strpos( $file, $root ) ) {
			return '';
		}
		$rest = substr( $file, strlen( $root ) );
		$slug = strtok( $rest, '/' );
		if ( ! is_string( $slug ) || '' === $slug || '.php' === substr( $slug, -4 ) ) {
			return '';
		}
		return $slug;
	}

	/**
	 * Recorded owner for an ability, or null when it cannot be proven.
	 *
	 * @param string $name Ability name.
	 * @return array|null
	 */
	public static function owner( $name ) {
		$name = (string) $name;
		return isset( self::$owners[ $name ] ) ? self::$owners[ $name ] : null;
	}

	/**
	 * Active plugin entry file for a plugin folder slug.
	 *
	 * @param string $slug Plugin folder slug.
	 * @return string Entry file like "slug/slug.php", or ''.
	 */
	private static function plugin_file( $slug ) {
		$slug = (string) $slug;
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all     = function_exists( 'get_plugins' ) ? (array) get_plugins() : array();
		$active  = (array) get_option( 'active_plugins', array() );
		$network = array();
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
			$network = array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) );
		}
		$hits    = array();
		foreach ( array_keys( $all ) as $file ) {
			if ( $slug === strtok( (string) $file, '/' ) && ( in_array( (string) $file, $active, true ) || in_array( (string) $file, $network, true ) ) ) {
				$hits[] = (string) $file;
			}
		}
		if ( 1 !== count( $hits ) ) {
			return '';
		}
		$file = $hits[0];
		if ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $file ) ) {
			return '';
		}
		return $file;
	}

	/**
	 * Undo recipe for a checked ability action.
	 *
	 * Only settings and code actions are checked. A WPCode snippet is turned
	 * off through WPCode's own status ability instead of deactivating the
	 * plugin. Everything else turns the owning plugin off when ownership is
	 * proven and the plugin is not protected.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input Normalized input.
	 * @return array Undo recipe, or null when the action is not checked.
	 */
	public static function undo_for( $name, $input ) {
		$name = (string) $name;
		if ( 0 === strpos( $name, 'wpcode/' ) ) {
			$input  = is_array( $input ) ? $input : array();
			$active = isset( $input['active'] ) ? $input['active'] : null;
			return array(
				'action'  => ( false === $active || '0' === (string) $active || 0 === $active || 'false' === strtolower( (string) $active ) ) ? 'wpcode_on' : 'wpcode_off',
				'id'      => isset( $input['id'] ) ? (int) $input['id'] : 0,
				'ability' => true,
			);
		}
		$owner = self::owner( $name );
		if ( ! $owner ) {
			return array( 'action' => 'none', 'ability' => true, 'reason' => 'the plugin that owns this action could not be proven' );
		}
		$slug = (string) $owner['slug'];
		if ( self::protected_slug( $slug ) ) {
			return array( 'action' => 'none', 'ability' => true, 'reason' => 'the action belongs to Second Shift or the MCP Adapter, which are never switched off' );
		}
		$file = self::plugin_file( $slug );
		if ( '' === $file ) {
			return array( 'action' => 'none', 'ability' => true, 'reason' => 'the owning plugin could not be matched to one active plugin entry file' );
		}
		return array(
			'action'                => 'plugin_off',
			'plugin'                => $file,
			'ability'               => true,
			'reactivate_if_still'   => true,
			'owner'                 => $slug,
		);
	}

	/**
	 * Whether a plugin folder slug is Second Shift or the MCP Adapter.
	 *
	 * @param string $slug Folder slug.
	 * @return bool
	 */
	public static function protected_slug( $slug ) {
		$slug = (string) $slug;
		return in_array( $slug, array( 'bt-mcp', 'mcp-adapter' ), true );
	}
}
