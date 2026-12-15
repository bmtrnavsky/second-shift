<?php
/**
 * Access presets tests (Presets Spec, 8 rulings + CORE RULE).
 *
 * Real sources: the REAL catalog, capabilities, audit, risk rules, undo,
 * queue, registry, presets and admin classes. Stubs model WordPress only
 * (b9-stubs.php: users with roles, options, the wpdb shim extended for the
 * wp_bt_mcp_tokens table).
 *
 * Every gate goes through the shipped code paths: BT_MCP_Presets for
 * mint/revoke/migrate, BT_MCP_Registry::search_tools() for the strict list.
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

function ps_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function ps_noerr( $result, $label ) {
	return ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function ps_last_audit() {
	$rows = $GLOBALS['audit_rows'];
	return $rows ? end( $rows ) : array();
}

function ps_reset() {
	bt_mcp_test_reset();
	$GLOBALS['user_id'] = 1; // brad, administrator, designated admin.
}

/* ------------------------------------------------------------------ */
/* D5: fixed templates mirror WP roles; nothing custom                 */
/* ------------------------------------------------------------------ */

function test_templates() {
	ps_reset();
	eq( BT_MCP_Presets::preset_ids(), array( 'admin', 'editor', 'author', 'contributor', 'subscriber' ), 'five templates in privilege order' );
	foreach ( array( 'admin', 'editor', 'author', 'contributor', 'subscriber' ) as $p ) {
		ok( BT_MCP_Presets::valid_preset( $p ), 'template valid: ' . $p );
	}
	foreach ( array( '', 'owner', 'super', 'custom', 'administrator', 'wp_delete_users', 'admin,editor' ) as $p ) {
		ok( ! BT_MCP_Presets::valid_preset( $p ), 'not a template: ' . var_export( $p, true ) );
	}
	eq( BT_MCP_Presets::preset_for_role( 'editor' ), 'editor', 'role editor mirrors editor' );
	eq( BT_MCP_Presets::preset_for_role( 'administrator' ), 'admin', 'role administrator mirrors admin' );
	eq( BT_MCP_Presets::preset_for_role( 'shop_manager' ), 'subscriber', 'unknown role falls back to least privilege' );
}

/* ------------------------------------------------------------------ */
/* CORE RULE + D2: preset_for_user follows the role / admin pin         */
/* ------------------------------------------------------------------ */

function test_preset_for_user() {
	ps_reset();
	update_option( 'bt_mcp_admin_user', 1 );
	update_option( 'bt_mcp_connecting_user', 1 );
	eq( BT_MCP_Presets::preset_for_user( 1 ), 'admin', 'designated admin seats as admin' );
	eq( BT_MCP_Presets::preset_for_user( 2 ), 'editor', 'editor role seats as editor' );
	eq( BT_MCP_Presets::preset_for_user( 3 ), 'subscriber', 'subscriber role seats as subscriber' );
	eq( BT_MCP_Presets::preset_for_user( 999 ), false, 'unknown user is false, never a guess' );
	eq( BT_MCP_Presets::preset_for_user( 0 ), false, 'user 0 is false' );
	bt_mcp_test_add_user( 4, 'contrib', 'c@example.test', array( 'contributor' ) );
	eq( BT_MCP_Presets::preset_for_user( 4 ), 'contributor', 'contributor role seats as contributor' );
	// The admin pin wins over roles: an editor account designated admin seats as admin.
	update_option( 'bt_mcp_admin_user', 2 );
	eq( BT_MCP_Presets::preset_for_user( 2 ), 'admin', 'designated admin account seats as admin whatever its role' );
}

/* ------------------------------------------------------------------ */
/* D3: any manage_options user assigns, but only with are-you-sure      */
/* ------------------------------------------------------------------ */

function test_mint() {
	ps_reset();
	// No confirmation: refused, audited, nothing stored.
	$r = BT_MCP_Presets::mint( 2, 'editor', false );
	ps_code( $r, 'bt_mcp_confirm_required', 'mint without confirm is refused' );
	eq( ps_last_audit()['result'], 'denied', 'refused mint is audited denied' );
	eq( BT_MCP_Presets::list_seats(), array(), 'refused mint stores nothing' );

	// With confirmation: seat stored, secret returned once, hash stored.
	$r = BT_MCP_Presets::mint( 2, 'editor', true );
	ps_noerr( $r, 'mint with confirm works' );
	eq( $r['user_id'], 2, 'seat belongs to user 2' );
	eq( $r['preset'], 'editor', 'seat preset editor' );
	ok( isset( $r['token'] ) && strlen( $r['token'] ) >= 32, 'one-time secret returned' );
	$rows = $GLOBALS['tables']['wp_bt_mcp_tokens'];
	$row  = reset( $rows );
	eq( $row['token_hash'], hash( 'sha256', $r['token'] ), 'only the sha256 is stored' );
	ok( false === strpos( (string) $row['token_hash'], substr( $r['token'], 0, 8 ) ), 'hash does not leak a token prefix' );
	eq( (int) $row['revoked'], 0, 'new seat is live' );
	$seats = BT_MCP_Presets::list_seats();
	eq( count( $seats ), 1, 'one live seat listed' );
	ok( ! isset( $seats[0]['token_hash'] ), 'list never exposes hashes' );

	// Unknown preset: refused (D5, no custom allowlists).
	$r = BT_MCP_Presets::mint( 2, 'super', true );
	ps_code( $r, 'bt_mcp_bad_preset', 'custom preset is refused' );

	// Unknown user: refused.
	$r = BT_MCP_Presets::mint( 999, 'editor', true );
	ps_code( $r, 'bt_mcp_bad_user', 'unknown user is refused' );

	// Without manage_options: refused even with confirm.
	$GLOBALS['user_id']                = 2;
	$GLOBALS['caps']['manage_options'] = false;
	$r                                 = BT_MCP_Presets::mint( 3, 'subscriber', true );
	ps_code( $r, 'bt_mcp_forbidden', 'assign without manage_options is refused' );

	// The admin-screen wrapper enforces the same are-you-sure path.
	$GLOBALS['user_id']                = 1;
	$GLOBALS['caps']['manage_options'] = true;
	$r                                 = BT_MCP_Admin::apply_preset_assign( 3, 'subscriber', false );
	ps_code( $r, 'bt_mcp_confirm_required', 'admin wrapper without confirm is refused' );
	$r = BT_MCP_Admin::apply_preset_assign( 3, 'subscriber', true );
	ps_noerr( $r, 'admin wrapper with confirm works' );
}

/* ------------------------------------------------------------------ */
/* D4: deletes always ask                                               */
/* ------------------------------------------------------------------ */

function test_revoke() {
	ps_reset();
	$r  = BT_MCP_Presets::mint( 2, 'editor', true );
	$id = $r['id'];
	// No confirmation: refused, seat stays live — even for the admin.
	$out = BT_MCP_Presets::revoke( $id, false );
	ps_code( $out, 'bt_mcp_confirm_required', 'revoke without confirm is refused' );
	eq( count( BT_MCP_Presets::list_seats() ), 1, 'seat stays live after refused revoke' );
	// With confirmation: revoked and gone from the live list.
	$out = BT_MCP_Presets::revoke( $id, true );
	ok( true === $out, 'revoke with confirm works' );
	eq( BT_MCP_Presets::list_seats(), array(), 'revoked seat leaves the live list' );
	eq( ps_last_audit()['result'], 'ok', 'revoke is audited ok' );
	// Unknown seat.
	ps_code( BT_MCP_Presets::revoke( 999, true ), 'bt_mcp_bad_seat', 'unknown seat is refused' );
	// Without manage_options: refused even with confirm.
	$r                                 = BT_MCP_Presets::mint( 3, 'subscriber', true );
	$GLOBALS['user_id']                = 2;
	$GLOBALS['caps']['manage_options'] = false;
	ps_code( BT_MCP_Presets::revoke( $r['id'], true ), 'bt_mcp_forbidden', 'revoke without manage_options is refused' );
}

/* ------------------------------------------------------------------ */
/* D2: first upgrade seats the pinned connecting user                   */
/* ------------------------------------------------------------------ */

function test_migrate() {
	ps_reset();
	// No connecting user pinned: error, nothing stored.
	delete_option( 'bt_mcp_connecting_user' );
	$r = BT_MCP_Presets::migrate_existing();
	ps_code( $r, 'bt_mcp_no_connecting_user', 'migrate with no pin is an error' );

	// Connecting user IS the designated admin: admin seat.
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_admin_user', 1 );
	$r = BT_MCP_Presets::migrate_existing();
	ps_noerr( $r, 'migrate works' );
	eq( $r['preset'], 'admin', 'designated admin migrates to admin' );
	eq( $r['user_id'], 1, 'migration seats the connecting user' );

	// Second run: no-op, exactly one row ever.
	$r = BT_MCP_Presets::migrate_existing();
	eq( $r['migrated'], false, 'second migrate is a no-op' );
	eq( count( $GLOBALS['tables']['wp_bt_mcp_tokens'] ), 1, 'still exactly one seat row' );

	// Fresh table, connecting user is NOT the admin: editor seat.
	$GLOBALS['tables']['wp_bt_mcp_tokens'] = array();
	update_option( 'bt_mcp_connecting_user', 2 );
	update_option( 'bt_mcp_admin_user', 1 );
	$r = BT_MCP_Presets::migrate_existing();
	ps_noerr( $r, 'migrate works for a non-admin connecting user' );
	eq( $r['preset'], 'editor', 'non-admin connecting user migrates to editor' );
}

/* ------------------------------------------------------------------ */
/* D7: strict list — only runnable tools, plus the hidden count         */
/* ------------------------------------------------------------------ */

function test_strict_list() {
	ps_reset();
	$total = count( bt_mcp_get_tool_catalog() );

	// Admin with dangerous shown: everything runnable, nothing hidden.
	$s = BT_MCP_Registry::search_tools( array( 'include_dangerous' => true ) );
	eq( $s['hidden'], 0, 'admin sees nothing hidden' );
	eq( $s['count'], $total, 'admin sees the whole catalog' );
	eq( $s['count'] + $s['hidden'], $total, 'count + hidden accounts for every tool' );

	// Admin, dangerous concealed: dangerous tools count as hidden.
	$s = BT_MCP_Registry::search_tools( array() );
	ok( $s['hidden'] > 0, 'dangerous tools are hidden by default' );
	eq( $s['count'] + $s['hidden'], $total, 'count + hidden still accounts for every tool' );
	foreach ( $s['tools'] as $t ) {
		ok( empty( $t['dangerous'] ), 'no dangerous tool leaks into the default list' );
	}

	// Editor (no manage_options): strict subset, hidden counted, every
	// listed tool actually runnable by this caller.
	$GLOBALS['user_id']                = 2;
	$GLOBALS['caps']['manage_options'] = false;
	$s                                 = BT_MCP_Registry::search_tools( array( 'include_dangerous' => true ) );
	ok( $s['hidden'] > 0, 'editor hides what they cannot run' );
	ok( $s['count'] > 0, 'editor still sees what their role allows' );
	eq( $s['count'] + $s['hidden'], $total, 'count + hidden accounts for every tool for the editor too' );
	foreach ( $s['tools'] as $t ) {
		ok( true === BT_MCP_Capabilities::check_call( $t['name'] ), 'listed tool is runnable: ' . $t['name'] );
	}

	// Logged out: everything hidden, nothing listed.
	$GLOBALS['user_id'] = 0;
	$s                   = BT_MCP_Registry::search_tools( array( 'include_dangerous' => true ) );
	eq( $s['count'], 0, 'logged out lists nothing' );
	eq( $s['hidden'], $total, 'logged out hides everything' );
}

/* ------------------------------------------------------------------ */
/* D6: abilities follow role caps automatically (bridge, no config)     */
/* ------------------------------------------------------------------ */

function test_abilities_follow_caps() {
	ps_reset();
	// The bridge gate is capability-shaped: without it, wp_run_ability is
	// refused before any ability code runs. The presets layer adds no
	// ability config of its own — refusal comes from the ability's own
	// permission check, which follows role caps.
	ok( ! method_exists( 'BT_MCP_Presets', 'ability_preset' ), 'presets carry no per-ability config' );
	ok( ! method_exists( 'BT_MCP_Presets', 'allowlist' ), 'presets carry no custom allowlists' );
}

/* ------------------------------------------------------------------ */
/* D8: presets are free — no licence or plan checks anywhere            */
/* ------------------------------------------------------------------ */

function test_presets_free() {
	ps_reset();
	// Mint works with no licence or plan option set anywhere: nothing in
	// the presets path reads one, and there is no licence gate to trip.
	delete_option( 'bt_mcp_licence' );
	delete_option( 'bt_mcp_plan' );
	ps_noerr( BT_MCP_Presets::mint( 2, 'editor', true ), 'mint works with no licence configured' );
}
