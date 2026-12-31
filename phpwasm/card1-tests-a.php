<?php
/**
 * One-click approvals: park phase.
 *
 * Runs in its own PHP process against the REAL core classes with no tool
 * handler file concatenated. The runner writes the plugin's includes/ tree
 * into the wasm filesystem, so the registry's normal lazy require_once loads
 * each tool's file when the call parks.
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

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function card1_pending() {
	return isset( $GLOBALS['tables']['wp_bt_mcp_pending'] ) ? array_values( $GLOBALS['tables']['wp_bt_mcp_pending'] ) : array();
}

function card1_pending_by_tool( $tool ) {
	foreach ( card1_pending() as $row ) {
		if ( $tool === $row['tool_name'] ) {
			return $row;
		}
	}
	return null;
}

function card1_park() {
	require_once '/fake/code-snippets.php';
	bt_mcp_snip_reset();
	update_option( 'bt_mcp_mode', 'smart' );
	update_option( 'bt_mcp_admin_user', 1 );
	$GLOBALS['user_id'] = 1;

	ok( ! function_exists( 'bt_mcp_handle_wp_activate_snippet' ), 'no tool files loaded before parking' );
	ok( ! class_exists( 'BT_MCP_Snippets_Adapter' ), 'snippets adapter not loaded before parking' );

	// Snippet activation: a snippet the scan stops waits for the owner. The
	// secret literal is masked in the stored state, so the stale check must
	// hash the real target.
	$GLOBALS['cs_table'][1]['code'] = "\$password = 'first-placeholder';\nwp_mail( 'customer@example.test', 'Hi', 'Body' );\nadd_filter( 'sanitize_file_name', 'strtolower' );";
	$r = run( 'wp_activate_snippet', array( 'id' => 1, 'dry_run' => false ) );
	code( $r, 'bt_mcp_approval_pending', 'snippet activation parks' );
	eq( $r->get_error_data()['status'], 202, 'snippet park is 202' );
	$row = card1_pending_by_tool( 'wp_activate_snippet' );
	ok( is_array( $row ) && (bool) preg_match( '/^[0-9a-f]{64}$/', (string) $row['before_sha'] ), 'snippet before_sha is a captured state hash' );

	// Account password change: rule B1.
	$u = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Card1-pass-123' ) );
	code( $u, 'bt_mcp_approval_pending', 'password change parks' );
	$urow = card1_pending_by_tool( 'wp_update_user' );
	ok( is_array( $urow ) && (bool) preg_match( '/^[0-9a-f]{64}$/', (string) $urow['before_sha'] ), 'user before_sha is a captured state hash' );

	$state = array(
		'tables'          => $GLOBALS['tables'],
		'options'         => $GLOBALS['options'],
		'audit_rows'      => $GLOBALS['audit_rows'],
		'cs_table'        => $GLOBALS['cs_table'],
		'cs_locked'       => $GLOBALS['cs_locked'],
		'cs_next_id'      => $GLOBALS['cs_next_id'],
		'user_id'         => $GLOBALS['user_id'],
	);
	echo 'STATE:' . base64_encode( (string) wp_json_encode( $state ) ) . "\n";
}
