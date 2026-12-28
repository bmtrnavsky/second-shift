<?php
/**
 * One-click approvals: approve phase.
 *
 * A fresh PHP process with no tool handler file concatenated: only the core
 * classes are defined, and the runner writes the plugin includes/ tree into
 * the wasm filesystem. Approve must capture the snippet and user state by
 * loading each tool's file itself.
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;

function ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function eq( $actual, $expected, $label ) {
	return ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 300 ) . ', want ' . substr( var_export( $expected, true ), 0, 300 ) . ')' );
}

function card1_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function card1_pending_by_tool( $tool ) {
	$rows = isset( $GLOBALS['tables']['wp_bt_mcp_pending'] ) ? array_values( $GLOBALS['tables']['wp_bt_mcp_pending'] ) : array();
	foreach ( $rows as $row ) {
		if ( $tool === $row['tool_name'] ) {
			return $row;
		}
	}
	return null;
}

function card1_restore() {
	$state = $GLOBALS['card1_state'];
	bt_mcp_snip_reset();
	$GLOBALS['tables']      = $state['tables'];
	$GLOBALS['options']     = $state['options'];
	$GLOBALS['audit_rows']  = $state['audit_rows'];
	$GLOBALS['cs_table']    = $state['cs_table'];
	$GLOBALS['cs_locked']   = $state['cs_locked'];
	$GLOBALS['cs_next_id']  = $state['cs_next_id'];
	$GLOBALS['user_id']     = $state['user_id'];
}

function card1_approve_fresh() {
	require_once '/fake/code-snippets.php';
	card1_restore();
	ok( ! function_exists( 'bt_mcp_handle_wp_activate_snippet' ), 'fresh process: no snippet tool file loaded' );
	ok( ! function_exists( 'bt_mcp_handle_wp_update_user' ), 'fresh process: no user tool file loaded' );
	ok( ! class_exists( 'BT_MCP_Snippets_Adapter' ), 'fresh process: snippets adapter not loaded' );

	$srow = card1_pending_by_tool( 'wp_activate_snippet' );
	$urow = card1_pending_by_tool( 'wp_update_user' );
	ok( is_array( $srow ) && is_array( $urow ), 'fresh process: parked rows restored' );

	$out = BT_MCP_Queue::approve( (string) $srow['approval_id'] );
	ok( ! is_wp_error( $out ), 'one click: snippet approve succeeds' . ( is_wp_error( $out ) ? ' got ' . $out->get_error_code() . ': ' . $out->get_error_message() : '' ) );
	eq( is_array( $out ) ? $out['status'] : '', 'executed', 'one click: snippet executed' );
	eq( $GLOBALS['cs_table'][1]['active'] ?? '', '1', 'one click: snippet is active' );

	$out = BT_MCP_Queue::approve( (string) $urow['approval_id'] );
	ok( ! is_wp_error( $out ), 'one click: user approve succeeds' . ( is_wp_error( $out ) ? ' got ' . $out->get_error_code() . ': ' . $out->get_error_message() : '' ) );
	eq( is_array( $out ) ? $out['status'] : '', 'executed', 'one click: password change executed' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bchanged2', 'one click: password applied' );

	eq( BT_MCP_Queue::pending_count(), 0, 'queue empty after both one-click approvals' );
}

function card1_changed_refused() {
	require_once '/fake/code-snippets.php';
	card1_restore();
	$srow = card1_pending_by_tool( 'wp_activate_snippet' );
	// Change only the secret literal, which the stored state masks.
	$GLOBALS['cs_table'][1]['code'] = str_replace( 'first-placeholder', 'second-placeholder', $GLOBALS['cs_table'][1]['code'] );
	card1_code( BT_MCP_Queue::approve( (string) $srow['approval_id'] ), 'bt_mcp_approval_stale', 'edited snippet: approve refused as stale' );
	eq( BT_MCP_Queue::get( (string) $srow['approval_id'] )['status'], 'stale', 'edited snippet: row marked stale' );
	eq( $GLOBALS['cs_table'][1]['active'], '0', 'edited snippet: not activated' );
}

function card1_missing_file_plain() {
	require_once '/fake/code-snippets.php';
	card1_restore();
	$srow = card1_pending_by_tool( 'wp_activate_snippet' );
	$out  = BT_MCP_Queue::approve( (string) $srow['approval_id'] );
	card1_code( $out, 'bt_mcp_capture_missing', 'missing tool file: plain error code' );
	ok( is_wp_error( $out ) && false !== strpos( $out->get_error_message(), 'missing' ), 'missing tool file: message says it is missing' );
	ok( is_wp_error( $out ) && false === strpos( $out->get_error_message(), 'changed' ), 'missing tool file: not called changed' );
	eq( BT_MCP_Queue::get( (string) $srow['approval_id'] )['status'], 'pending', 'missing tool file: row stays pending' );
}

function card1_missing_plugin_plain() {
	card1_restore();
	$srow = card1_pending_by_tool( 'wp_activate_snippet' );
	$out  = BT_MCP_Queue::approve( (string) $srow['approval_id'] );
	card1_code( $out, 'bt_mcp_capture_missing', 'missing snippet plugin: plain error code' );
	ok( is_wp_error( $out ) && false !== strpos( $out->get_error_message(), 'Code Snippets' ), 'missing snippet plugin: message names the plugin' );
	ok( is_wp_error( $out ) && false === strpos( $out->get_error_message(), 'changed' ), 'missing snippet plugin: not called changed' );
	eq( BT_MCP_Queue::get( (string) $srow['approval_id'] )['status'], 'pending', 'missing snippet plugin: row stays pending' );
}

function card1_missing_no_capture() {
	$cap = BT_MCP_Undo::capture( 'wp_create_user', array( 'username' => 'card1', 'email' => 'card1@example.test', 'password' => 'x', 'role' => 'administrator' ) );
	ok( is_wp_error( $cap ) && 'bt_mcp_capture_missing' === $cap->get_error_code(), 'missing handler for a no-capture tool is a plain error' );
	$sha = BT_MCP_Queue::fresh_target_shas( 'wp_create_user', array( 'username' => 'card1', 'email' => 'card1@example.test', 'password' => 'x', 'role' => 'administrator' ) );
	ok( is_wp_error( $sha ) && 'bt_mcp_capture_missing' === $sha->get_error_code(), 'missing handler: token/approve stale check refuses plainly' );
}

function card1_every_tool() {
	require_once '/fake/code-snippets.php';
	bt_mcp_snip_reset();
	$catalog = bt_mcp_get_tool_catalog();
	$checked = 0;
	foreach ( $catalog as $tool => $def ) {
		if ( empty( $def['capture'] ) ) {
			continue;
		}
		$cap = BT_MCP_Undo::capture( $tool, array() );
		$missing = is_wp_error( $cap ) && 'bt_mcp_capture_missing' === $cap->get_error_code();
		ok( ! $missing, 'tool file loads for capture: ' . $tool );
		++$checked;
	}
	ok( $checked > 50, 'every capture-capable tool checked (' . $checked . ')' );
}
