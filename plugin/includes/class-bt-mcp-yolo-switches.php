<?php
/**
 * YOLO group switches: the owner can turn off a group of actions so that
 * kind of action waits for approval in YOLO. All eight start on and Smart
 * and Safe ignore them.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Yolo_Switches {

	const OPTION = 'bt_mcp_yolo_switches';

	/**
	 * Every switch key, in the order the screen shows them.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array( 'content', 'design', 'plugins', 'plugin_delete', 'snippets', 'permanent_delete', 'settings', 'bridge' );
	}

	/**
	 * Plain labels for the settings screen and hold reasons.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return array(
			'content'          => __( 'Write and edit content', 'bt-mcp' ),
			'design'           => __( 'Change the design', 'bt-mcp' ),
			'plugins'          => __( 'Install and update plugins', 'bt-mcp' ),
			'plugin_delete'    => __( 'Delete plugins', 'bt-mcp' ),
			'snippets'         => __( 'Run code snippets', 'bt-mcp' ),
			'permanent_delete' => __( 'Permanently delete content', 'bt-mcp' ),
			'settings'         => __( 'Change site settings and regular users', 'bt-mcp' ),
			'bridge'           => __( 'Use other plugins\' actions', 'bt-mcp' ),
		);
	}

	/**
	 * Current switch values. A never-saved site has all eight on; a stored
	 * value that is unreadable reads as off so YOLO asks first.
	 *
	 * @return array<string,bool>
	 */
	public static function all() {
		$raw = get_option( self::OPTION, null );
		if ( null === $raw || false === $raw ) {
			return array_fill_keys( self::keys(), true );
		}
		if ( ! is_array( $raw ) ) {
			return array_fill_keys( self::keys(), false );
		}
		$out = array();
		foreach ( self::keys() as $key ) {
			$value       = isset( $raw[ $key ] ) ? $raw[ $key ] : false;
			$out[ $key ] = ( true === $value || 1 === $value || '1' === $value );
		}
		return $out;
	}

	/**
	 * Whether one switch is on.
	 *
	 * @param string $key Switch key.
	 * @return bool
	 */
	public static function is_on( $key ) {
		$all = self::all();
		return ! empty( $all[ $key ] );
	}

	/**
	 * Normalise a submitted set to the stored shape.
	 *
	 * @param array $enabled key => truthy.
	 * @return array<string,string>
	 */
	public static function normalize( $enabled ) {
		$enabled = is_array( $enabled ) ? $enabled : array();
		$out     = array();
		foreach ( self::keys() as $key ) {
			$out[ $key ] = ! empty( $enabled[ $key ] ) ? '1' : '0';
		}
		return $out;
	}

	/**
	 * Tools that always wait in every mode, so no switch covers them.
	 *
	 * @return string[]
	 */
	public static function stop_tools() {
		return array( 'wp_delete_user' );
	}

	/**
	 * Writing tools a switch does not cover: making a backup and sending
	 * feedback.
	 *
	 * @return string[]
	 */
	public static function exempt_tools() {
		return array( 'wp_create_snapshot', 'wp_send_feedback' );
	}

	/**
	 * Every native writing tool's switch keys, without the conditional
	 * permanent-delete and REST-route additions.
	 *
	 * @return array<string,string[]>
	 */
	public static function map() {
		return array(
			// Write and edit content: posts, pages, media, menus, comments, terms, SEO fields, blocks.
			'wp_add_post_terms'           => array( 'content' ),
			'wp_approve_comment'          => array( 'content' ),
			'wp_bulk_moderate_comments'   => array( 'content' ),
			'wp_create_block'             => array( 'content' ),
			'wp_create_category'          => array( 'content' ),
			'wp_create_comment'           => array( 'content' ),
			'wp_create_cpt_item'          => array( 'content' ),
			'wp_create_menu'              => array( 'content' ),
			'wp_create_menu_item'         => array( 'content' ),
			'wp_create_page'              => array( 'content' ),
			'wp_create_post'              => array( 'content' ),
			'wp_create_preview_link'      => array( 'content' ),
			'wp_create_tag'               => array( 'content' ),
			'wp_create_term'              => array( 'content' ),
			'wp_delete_block'             => array( 'content' ),
			'wp_delete_category'          => array( 'content' ),
			'wp_delete_comment'           => array( 'content' ),
			'wp_delete_cpt_item'          => array( 'content' ),
			'wp_delete_media'             => array( 'content' ),
			'wp_delete_menu'              => array( 'content' ),
			'wp_delete_menu_item'         => array( 'content' ),
			'wp_delete_page'              => array( 'content' ),
			'wp_delete_post'              => array( 'content' ),
			'wp_delete_post_meta'         => array( 'content' ),
			'wp_delete_revision'          => array( 'content' ),
			'wp_delete_tag'               => array( 'content' ),
			'wp_delete_term'              => array( 'content' ),
			'wp_delete_term_meta'         => array( 'content' ),
			'wp_edit_media_image'         => array( 'content' ),
			'wp_history_apply'            => array( 'content' ),
			'wp_moderate_comment'         => array( 'content' ),
			'wp_regenerate_media_sizes'   => array( 'content' ),
			'wp_reorder_menu_items'       => array( 'content' ),
			'wp_replace_in_post'          => array( 'content' ),
			'wp_reply_to_comment'         => array( 'content' ),
			'wp_restore_revision'         => array( 'content' ),
			'wp_set_featured_image'       => array( 'content' ),
			'wp_spam_comment'             => array( 'content' ),
			'wp_trash_comment'            => array( 'content' ),
			'wp_unapprove_comment'        => array( 'content' ),
			'wp_unspam_comment'           => array( 'content' ),
			'wp_untrash_comment'          => array( 'content' ),
			'wp_update_block'             => array( 'content' ),
			'wp_update_category'          => array( 'content' ),
			'wp_update_comment'           => array( 'content' ),
			'wp_update_cpt_item'          => array( 'content' ),
			'wp_update_media'             => array( 'content' ),
			'wp_update_menu'              => array( 'content' ),
			'wp_update_menu_item'         => array( 'content' ),
			'wp_update_page'              => array( 'content' ),
			'wp_update_post'              => array( 'content' ),
			'wp_update_post_blocks'       => array( 'content' ),
			'wp_update_post_meta'         => array( 'content' ),
			'wp_update_seo_meta'          => array( 'content' ),
			'wp_update_spectra_attrs'     => array( 'content' ),
			'wp_update_tag'               => array( 'content' ),
			'wp_update_term'              => array( 'content' ),
			'wp_update_term_meta'         => array( 'content' ),
			'wp_upload_media'             => array( 'content' ),
			'wp_upload_media_from_url'    => array( 'content' ),
			// Change the design: themes, templates, styles, CSS, widgets, Blocksy.
			'wp_create_widget'            => array( 'design' ),
			'wp_delete_theme_mod'         => array( 'design', 'plugins' ),
			'wp_delete_widget'            => array( 'design' ),
			'wp_install_theme'            => array( 'design' ),
			'wp_switch_theme'             => array( 'design' ),
			'wp_toggle_blocksy_extension' => array( 'design' ),
			'wp_update_custom_css'        => array( 'design' ),
			'wp_update_global_styles'     => array( 'design' ),
			'wp_update_template'          => array( 'design' ),
			'wp_update_theme_mod'         => array( 'design', 'plugins' ),
			'wp_update_widget'            => array( 'design' ),
			// Install and update plugins; theme updates need design and plugins.
			'wp_activate_plugin'          => array( 'plugins' ),
			'wp_deactivate_plugin'        => array( 'plugins' ),
			'wp_install_plugin'           => array( 'plugins' ),
			'wp_update_plugin'            => array( 'plugins' ),
			'wp_update_theme'             => array( 'design', 'plugins' ),
			// Delete plugins.
			'wp_delete_plugin'            => array( 'plugin_delete' ),
			// Run code snippets.
			'wp_save_snippet'             => array( 'snippets' ),
			'wp_activate_snippet'         => array( 'snippets' ),
			'wp_deactivate_snippet'       => array( 'snippets' ),
			// Site settings and regular users; anything that fits no other row.
			'wp_clear_cache'              => array( 'settings' ),
			'wp_create_user'              => array( 'settings' ),
			'wp_delete_user_meta'         => array( 'settings' ),
			'wp_restore_snapshot'         => array( 'settings' ),
			'wp_run_cron_event'           => array( 'settings' ),
			'wp_update_author_social'     => array( 'settings' ),
			'wp_update_litespeed_config'  => array( 'settings' ),
			'wp_update_permalink_structure' => array( 'settings' ),
			'wp_update_rankmath_globals'  => array( 'settings' ),
			'wp_update_site_settings'     => array( 'settings' ),
			'wp_update_user'              => array( 'settings' ),
			'wp_update_user_meta'         => array( 'settings' ),
		);
	}

	/**
	 * Switch keys that cover one tool call.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return string[]
	 */
	public static function switches_for( $tool, $args = array() ) {
		$tool = (string) $tool;
		$args = is_array( $args ) ? $args : array();
		if ( '' === $tool || in_array( $tool, self::stop_tools(), true ) || in_array( $tool, self::exempt_tools(), true ) ) {
			return array();
		}
		if ( 'wp_run_ability' === $tool ) {
			return array( 'bridge' );
		}
		if ( 'wp_rest_write' === $tool ) {
			return self::rest_switches( $args );
		}
		$map  = self::map();
		$keys = isset( $map[ $tool ] ) ? $map[ $tool ] : array();
		// Writing theme.json settings is a theme settings change too.
		if ( 'wp_update_global_styles' === $tool && array_key_exists( 'settings', $args ) && ! in_array( 'plugins', $keys, true ) ) {
			$keys[] = 'plugins';
		}
		if ( self::is_permanent_delete( $tool, $args ) && ! in_array( 'permanent_delete', $keys, true ) ) {
			$keys[] = 'permanent_delete';
		}
		if ( empty( $keys ) ) {
			$catalog = function_exists( 'bt_mcp_get_tool_catalog' ) ? bt_mcp_get_tool_catalog() : array();
			if ( ! empty( $catalog[ $tool ]['writes'] ) ) {
				// An unmapped write belongs to the site settings group.
				$keys = array( 'settings' );
			}
		}
		return $keys;
	}

	/**
	 * The first switched-off key covering this call, or '' when it may run.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return string Switch key or ''.
	 */
	public static function stopped_by( $tool, $args = array() ) {
		$all = self::all();
		foreach ( self::switches_for( $tool, $args ) as $key ) {
			if ( empty( $all[ $key ] ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Hold reason naming the switch that stopped a call.
	 *
	 * @param string $key Switch key.
	 * @return string
	 */
	public static function hold_reason( $key ) {
		$labels = self::labels();
		$label  = isset( $labels[ $key ] ) ? $labels[ $key ] : (string) $key;
		return 'The "' . $label . '" YOLO switch is off, so this action waits for the owner in YOLO. One approval covers this call only.';
	}

	/**
	 * Whether a delete skips the trash on this site, so permanent_delete also
	 * applies.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return bool
	 */
	public static function is_permanent_delete( $tool, $args = array() ) {
		$always = array(
			'wp_delete_menu',
			'wp_delete_menu_item',
			'wp_delete_category',
			'wp_delete_tag',
			'wp_delete_term',
			'wp_delete_revision',
			'wp_delete_post_meta',
			'wp_delete_term_meta',
			'wp_delete_user_meta',
			'wp_delete_widget',
			'wp_delete_theme_mod',
		);
		if ( in_array( $tool, $always, true ) ) {
			return true;
		}
		$args = is_array( $args ) ? $args : array();
		// The delete handlers treat any non-empty force as true (! empty()),
		// so the switch check must agree with them, not parse the value.
		$forced = ! empty( $args['force'] );
		if ( in_array( $tool, array( 'wp_delete_post', 'wp_delete_page', 'wp_delete_cpt_item', 'wp_delete_block' ), true ) ) {
			return $forced;
		}
		if ( 'wp_delete_media' === $tool ) {
			$trash = defined( 'MEDIA_TRASH' ) && MEDIA_TRASH;
			return ! $trash || $forced;
		}
		if ( 'wp_delete_comment' === $tool ) {
			if ( $forced ) {
				return true;
			}
			if ( function_exists( 'get_comment' ) ) {
				foreach ( array( 'id', 'comment_id' ) as $key ) {
					if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
						$comment = get_comment( absint( $args[ $key ] ) );
						return $comment && in_array( (string) $comment->comment_approved, array( 'trash', 'spam' ), true );
					}
				}
			}
		}
		return false;
	}

	/**
	 * Switch keys for a wp_rest_write call, from its route and method.
	 *
	 * @param array $args Call arguments.
	 * @return string[]
	 */
	private static function rest_switches( $args ) {
		// Mirror the handler's route and method normalization exactly.
		$route = isset( $args['route'] ) && is_scalar( $args['route'] ) ? (string) $args['route'] : '';
		$route = strtolower( trim( $route ) );
		$parts = explode( '/', trim( $route, '/' ) );
		$res   = isset( $parts[2] ) ? $parts[2] : '';
		$keys  = array( 'content' );
		if ( ! in_array( $res, array( 'posts', 'pages', 'media', 'categories', 'tags', 'comments', 'taxonomies' ), true ) ) {
			return array( 'settings' );
		}
		$raw_method = isset( $args['method'] ) && is_scalar( $args['method'] ) ? (string) $args['method'] : '';
		if ( '' === $raw_method ) {
			$method = 'POST';
		} elseif ( function_exists( 'sanitize_key' ) ) {
			$method = strtoupper( sanitize_key( $raw_method ) );
		} else {
			$method = strtoupper( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $raw_method ) ) );
		}
		if ( 'DELETE' === $method ) {
			// The handler merges params, then body, then query; the last value wins.
			$params = array();
			foreach ( array( 'params', 'body', 'query' ) as $box ) {
				if ( isset( $args[ $box ] ) && is_array( $args[ $box ] ) ) {
					$params = array_merge( $params, $args[ $box ] );
				}
			}
			$force = array_key_exists( 'force', $params ) && BT_MCP_Risk::truthy( $params['force'] );
			// Terms have no trash, so a REST delete of one is always permanent.
			if ( $force || in_array( $res, array( 'categories', 'tags', 'taxonomies' ), true ) ) {
				$keys[] = 'permanent_delete';
			}
		}
		return $keys;
	}
}
