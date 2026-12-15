<?php
/**
 * Smart-mode read tools: wp_get_approval and wp_get_undo.
 *
 * Both are read-only, not dangerous, and scoped to the caller's own rows.
 * Neither can approve, reject or list another user's parked calls: the
 * queue's decision path lives only behind the admin screen.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * wp_get_approval: status of one of the caller's parked calls.
 *
 * @param array $args Arguments (approval_id).
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_approval( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_approval' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = array_diff( array_keys( (array) $args ), array( 'approval_id' ) );
	if ( $unknown ) {
		return new WP_Error( 'bt_mcp_unsupported_arg', 'Unsupported argument(s) for wp_get_approval: ' . implode( ', ', $unknown ) . '. Accepted: approval_id.', array( 'status' => 400 ) );
	}
	$id = isset( $args['approval_id'] ) && is_string( $args['approval_id'] ) ? strtolower( trim( $args['approval_id'] ) ) : '';
	if ( ! preg_match( '/^[0-9a-f]{16}$/', $id ) ) {
		return new WP_Error( 'bt_mcp_bad_args', 'approval_id must be the 16-hex id from bt_mcp_approval_pending.', array( 'status' => 400 ) );
	}
	BT_MCP_Queue::sweep();
	$row = BT_MCP_Queue::get( $id );
	// Same answer for another user's row and a missing one.
	if ( ! $row || (int) $row['user_id'] !== (int) get_current_user_id() ) {
		return new WP_Error( 'bt_mcp_approval_not_found', 'No parked call with that approval_id for this user.', array( 'status' => 404 ) );
	}
	return BT_MCP_Queue::public_row( $row );
}

/**
 * wp_get_undo: one of the caller's undo ledger rows (state + restore_hint).
 *
 * @param array $args Arguments (id or undo_id).
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_undo( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_undo' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = array_diff( array_keys( (array) $args ), array( 'id', 'undo_id' ) );
	if ( $unknown ) {
		return new WP_Error( 'bt_mcp_unsupported_arg', 'Unsupported argument(s) for wp_get_undo: ' . implode( ', ', $unknown ) . '. Accepted: id (or undo_id).', array( 'status' => 400 ) );
	}
	$raw = isset( $args['undo_id'] ) ? $args['undo_id'] : ( isset( $args['id'] ) ? $args['id'] : null );
	$id  = is_int( $raw ) ? $raw : ( is_string( $raw ) && ctype_digit( trim( $raw ) ) ? (int) trim( $raw ) : 0 );
	if ( $id <= 0 ) {
		return new WP_Error( 'bt_mcp_bad_args', 'id (the undo_id from a write result) is required.', array( 'status' => 400 ) );
	}
	$row = BT_MCP_Undo::row( $id );
	if ( ! $row || (int) $row['user_id'] !== (int) get_current_user_id() ) {
		return new WP_Error( 'bt_mcp_undo_not_found', 'No undo row with that id for this user.', array( 'status' => 404 ) );
	}
	return BT_MCP_Undo::public_row( $row );
}
