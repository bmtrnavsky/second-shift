<?php
/**
 * BT-MCP post meta handlers (3 tools): get, update, delete.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/meta/class-{get,update,delete}-post-meta.php (GPLv2+) as
 * base: only meta registered with show_in_rest is visible or writable,
 * ignored keys are reported with a notice, nothing-saved is an error naming
 * accepted keys, delete takes an optional exact value.
 *
 * Rewritten, not copied: core meta APIs instead of Easy's REST round-trip:
 * capability checks are edit_post plus edit_post_meta/delete_post_meta per
 * key, and values are wp_slash'ed once. `_`-prefixed keys are refused
 * outright even when registered (plan section 4 item 7), and a post_type
 * argument must match the post.
 *
 * wp_delete_post_meta deletes every row of the key unless an exact value is
 * given; protected and unregistered keys are refused.
 *
 * Shared helpers live in class-bt-mcp-handlers-posts.php, which this file
 * require_once's: only the executed tool's file is loaded on the wire.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';

function bt_mcp_handle_wp_get_post_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_post_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'read_post', $post->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this post.', array( 'status' => 403 ) );
	}
	$type_ok = bt_mcp_posts_type_arg_ok( $post, $args );
	if ( is_wp_error( $type_ok ) ) {
		return $type_ok;
	}

	$visible = bt_mcp_posts_visible_meta( $post->ID );
	if ( isset( $args['key'] ) && '' !== (string) $args['key'] ) {
		$key = (string) $args['key'];
		if ( is_protected_meta( $key, 'post' ) ) {
			return new WP_Error( 'bt_mcp_protected_meta', 'Protected meta keys are refused.', array( 'status' => 403 ) );
		}
		$out = array(
			'post_id' => (int) $post->ID,
			'key'     => $key,
			'value'   => array_key_exists( $key, $visible ) ? $visible[ $key ] : null,
		);
		if ( ! array_key_exists( $key, $visible ) ) {
			$out['notice'] = 'This key is not registered with show_in_rest for this post type, so it is not exposed.';
		}
		return $out;
	}

	$out = array(
		'post_id' => (int) $post->ID,
		'meta'    => $visible,
	);
	if ( empty( $visible ) ) {
		$out['notice'] = 'No meta fields returned: nothing is registered with show_in_rest=true for this post type.';
	}
	return $out;
}

/**
 * wp_update_post_meta: write registered, unprotected meta keys.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_post_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_post_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	$type_ok = bt_mcp_posts_type_arg_ok( $post, $args );
	if ( is_wp_error( $type_ok ) ) {
		return $type_ok;
	}
	if ( ! isset( $args['meta'] ) || ! is_array( $args['meta'] ) || empty( $args['meta'] ) ) {
		return new WP_Error( 'bt_mcp_missing_meta', 'meta (object of key/value pairs) is required.', array( 'status' => 400 ) );
	}

	$registered = bt_mcp_posts_registered_meta( $post->post_type );
	$refused    = array();
	$saved      = array();
	$position   = 0;
	foreach ( $args['meta'] as $key => $value ) {
		++$position;
		$key = (string) $key;
		if ( $position > BT_MCP_POSTS_MAX_META_KEYS ) {
			$refused[] = $key;
			continue;
		}
		if ( '' === $key || is_protected_meta( $key, 'post' ) || ! isset( $registered[ $key ] ) ) {
			$refused[] = $key;
			continue;
		}
		$schema = isset( $registered[ $key ]['show_in_rest']['schema']['type'] ) ? $registered[ $key ]['show_in_rest']['schema']['type'] : '';
		if ( '' !== $schema && ! bt_mcp_posts_meta_type_matches( $value, $schema ) ) {
			return new WP_Error(
				'bt_mcp_meta_type',
				'Meta value for "' . $key . '" must be of type ' . implode( '|', (array) $schema ) . '.',
				array( 'status' => 400 )
			);
		}
		if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
			$refused[] = $key;
			continue;
		}
		$written = bt_mcp_posts_write_meta( $post_id, $key, $value, $registered[ $key ] );
		if ( is_wp_error( $written ) ) {
			$refused[] = $key;
			continue;
		}
		$saved[ $key ] = $written;
	}

	if ( empty( $saved ) ) {
		return new WP_Error(
			'bt_mcp_meta_not_writable',
			'Nothing was saved. Not writable through this tool: ' . implode( ', ', array_unique( $refused ) ) . '. Accepted keys: ' . ( $registered ? implode( ', ', array_keys( $registered ) ) : 'none' ) . '.',
			array( 'status' => 400 )
		);
	}

	$out = array(
		'post_id'      => $post_id,
		'updated_meta' => $saved,
	);
	if ( $refused ) {
		$out['ignored_keys'] = array_values( array_unique( $refused ) );
		$out['notice']       = 'Some keys were not persisted (not registered with show_in_rest, protected, or unauthorized).';
	}
	return $out;
}

/**
 * wp_delete_post_meta: delete registered, unprotected meta rows.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_post_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_post_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	if ( empty( $args['key'] ) ) {
		return new WP_Error( 'bt_mcp_missing_key', 'key is required.', array( 'status' => 400 ) );
	}
	$key = (string) $args['key'];
	if ( is_protected_meta( $key, 'post' ) ) {
		return new WP_Error( 'bt_mcp_protected_meta', 'Protected meta keys are refused.', array( 'status' => 403 ) );
	}
	$registered = bt_mcp_posts_registered_meta( $post->post_type );
	if ( ! isset( $registered[ $key ] ) ) {
		return new WP_Error( 'bt_mcp_meta_not_writable', 'This key is not registered with show_in_rest, so this tool will not delete it.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'delete_post_meta', $post_id, $key ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this meta key.', array( 'status' => 403 ) );
	}

	$value_provided = array_key_exists( 'value', $args );
	if ( $value_provided ) {
		$deleted = delete_post_meta( $post_id, wp_slash( $key ), wp_slash( $args['value'] ) );
	} else {
		$deleted = delete_post_meta( $post_id, wp_slash( $key ) );
	}

	$remaining = get_post_meta( $post_id, $key, false );
	return array(
		'deleted'        => (bool) $deleted,
		'post_id'        => $post_id,
		'key'            => $key,
		'value_provided' => $value_provided,
		'remaining'      => array_map( 'maybe_unserialize', (array) $remaining ),
	);
}
