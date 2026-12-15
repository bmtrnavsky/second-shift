<?php
/**
 * BT-MCP proof handlers: 4 small read tools proving the lazy pattern
 * end to end. Each handler still runs its own gate check (gate 2 idiom:
 * never trust the dispatcher alone) before touching core functions.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared gate helper for handlers: re-assert the tool's cap at run time.
 *
 * @param string $tool_name Tool name.
 * @return true|WP_Error
 */
function bt_mcp_handler_gate( $tool_name ) {
	return BT_MCP_Capabilities::check_call( $tool_name );
}

function bt_mcp_handle_wp_get_post_types( $args ) {
	$gate = bt_mcp_handler_gate( 'wp_get_post_types' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$types = get_post_types( array(), 'objects' );
	$out   = array();
	foreach ( $types as $slug => $obj ) {
		$out[] = array( 'slug' => $slug, 'label' => $obj->label, 'public' => (bool) $obj->public );
	}
	return array( 'count' => count( $out ), 'post_types' => $out );
}

function bt_mcp_handle_wp_get_post_statuses( $args ) {
	$gate = bt_mcp_handler_gate( 'wp_get_post_statuses' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$statuses = get_post_stati( array(), 'objects' );
	$out      = array();
	foreach ( $statuses as $slug => $obj ) {
		$out[] = array( 'slug' => $slug, 'label' => $obj->label );
	}
	return array( 'count' => count( $out ), 'statuses' => $out );
}

function bt_mcp_handle_wp_get_taxonomies( $args ) {
	$gate = bt_mcp_handler_gate( 'wp_get_taxonomies' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$taxes = get_taxonomies( array(), 'objects' );
	$out   = array();
	foreach ( $taxes as $slug => $obj ) {
		$out[] = array( 'slug' => $slug, 'label' => $obj->label, 'public' => (bool) $obj->public );
	}
	return array( 'count' => count( $out ), 'taxonomies' => $out );
}

function bt_mcp_handle_wp_count_posts( $args ) {
	$gate = bt_mcp_handler_gate( 'wp_count_posts' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post_type = isset( $args['post_type'] ) ? sanitize_key( $args['post_type'] ) : 'post';
	if ( ! post_type_exists( $post_type ) ) {
		return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type.', array( 'status' => 404 ) );
	}
	$counts = (array) wp_count_posts( $post_type );
	return array( 'post_type' => $post_type, 'counts' => $counts );
}
