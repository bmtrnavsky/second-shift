<?php
/**
 * Card 5B tests: more than one account (allowed list, transport, role and
 * password limits, dangerous pin, removal/password deletion, approvals,
 * activity isolation, upgrade from 1.0.2, uninstall and kept options).
 */

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

$GLOBALS['passes'] = isset( $GLOBALS['passes'] ) ? $GLOBALS['passes'] : 0;
$GLOBALS['fails']  = isset( $GLOBALS['fails'] ) ? $GLOBALS['fails'] : 0;

function c5b_ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function c5b_eq( $expected, $actual, $label ) {
	return c5b_ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 200 ) . ', want ' . substr( var_export( $expected, true ), 0, 200 ) . ')' );
}

function c5b_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return c5b_ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 200 ) );
	}
	return c5b_eq( $result->get_error_code(), $expected, $label );
}

const C5B_OWN   = '11111111-1111-4111-8111-111111111111';
const C5B_ED    = '22222222-2222-4222-8222-222222222222';
const C5B_AD2   = '44444444-4444-4444-8444-444444444444';
const C5B_OTHER = '99999999-9999-4999-8999-999999999999';
const C5B_ED2   = '22222222-2222-4222-8222-999999999999';

function c5b_reset() {
	smart_reset();
	$GLOBALS['settings_errors']            = array();
	$GLOBALS['authenticated_app_password'] = null;
	$GLOBALS['user_id']                    = 1;
	update_option( 'bt_mcp_mode', 'smart' );
	update_option( 'bt_mcp_admin_user', 1 );
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_app_password_uuid', '' );
	delete_option( 'bt_mcp_connecting_users' );
	$GLOBALS['app_passwords'] = array(
		1 => array( C5B_OWN => array( 'uuid' => C5B_OWN, 'name' => 'owner agent' ) ),
		2 => array(
			C5B_ED  => array( 'uuid' => C5B_ED, 'name' => 'editor agent' ),
			C5B_ED2 => array( 'uuid' => C5B_ED2, 'name' => 'editor second' ),
		),
		4 => array( C5B_AD2 => array( 'uuid' => C5B_AD2, 'name' => 'second admin' ) ),
	);
	$GLOBALS['users'][4] = new WP_User( 4 );
	$GLOBALS['users'][4]->user_login = 'secondadmin';
	$GLOBALS['users'][4]->user_email = 'second@example.test';
	$GLOBALS['users'][4]->roles      = array( 'administrator' );
	BT_MCP_Server::reset_request_state();
}

function c5b_set_accounts( $entries ) {
	return BT_MCP_Accounts::save( $entries );
}

function c5b_entry( $user_id, $uuid = '', $limit = '' ) {
	return array( 'user_id' => (int) $user_id, 'uuid' => (string) $uuid, 'limit' => (string) $limit );
}

function c5b_editor_caps() {
	$GLOBALS['caps'] = array(
		'read'               => true,
		'edit_posts'         => true,
		'edit_others_posts'  => true,
		'manage_options'     => false,
		'activate_plugins'   => false,
		'switch_themes'      => false,
		'edit_theme_options' => false,
		'list_users'         => false,
		'create_users'       => false,
		'edit_users'         => false,
		'delete_users'       => false,
		'promote_users'      => false,
		'update_plugins'     => false,
		'install_plugins'    => false,
	);
}

function c5b_transport( $user_id, $uuid ) {
	$GLOBALS['user_id']                    = (int) $user_id;
	$GLOBALS['authenticated_app_password'] = $uuid;
	BT_MCP_Server::reset_request_state();
	return BT_MCP_Server::transport_check();
}

function c5b_add_audit( $user_id, $tool, $result = 'ok' ) {
	$GLOBALS['user_id'] = (int) $user_id;
	return BT_MCP_Audit::log( $tool, array( 'id' => 1 ), $result, 'test' );
}

function c5b_pending_row( $user_id, $uuid, $tool = 'wp_activate_plugin', $args = array( 'plugin' => 'hello-dolly/hello.php' ) ) {
	$enc = BT_MCP_Queue::encrypt( $args );
	$row = array(
		'type'              => 'call',
		'approval_id'       => substr( md5( $user_id . $uuid . $tool . wp_json_encode( $args ) ), 0, 16 ),
		'token_hash'        => str_repeat( '0', 64 ),
		'user_id'           => $user_id,
		'tool_name'         => $tool,
		'binding'           => BT_MCP_Queue::binding( $tool, $args ),
		'args_enc'          => $enc,
		'target'            => 'plugin=hello-dolly/hello.php',
		'rule'              => 'RI',
		'reason'            => 'test hold',
		'mode'              => 'smart',
		'scope'             => 'full',
		'app_password_uuid' => $uuid,
		'before_sha'        => '',
		'created_at'        => gmdate( 'Y-m-d H:i:s' ),
		'expires_at'        => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
		'status'            => 'pending',
		'decided_by'        => 0,
		'decided_at'        => null,
		'attempts'          => 0,
		'result_audit_id'   => 0,
		'undo_id'           => 0,
		'result'            => '',
	);
	bt_mcp_test_table_insert( 'wp_bt_mcp_pending', $row, $GLOBALS['wpdb'] );
	$id = (int) $GLOBALS['wpdb']->insert_id;
	$row['id'] = $id;
	return $row;
}

function c5b_audit_rows_for( $tool ) {
	return array_values( array_filter( $GLOBALS['audit_rows'], static function ( $r ) use ( $tool ) {
		return isset( $r['tool_name'] ) && $r['tool_name'] === $tool;
	} ) );
}

/* ------------------------------------------------------------------ */

function test_accounts_add_remove() {
	c5b_reset();
	$r = BT_MCP_Accounts::add( 2, C5B_ED, '', true );
	c5b_ok( is_array( $r ) && 2 === $r['user_id'] && C5B_ED === $r['uuid'], 'add editor account succeeds with its password id' );
	$list = BT_MCP_Accounts::all();
	c5b_eq( 2, count( $list ), 'list holds the old account first and the added one' );
	c5b_eq( 1, $list[0]['user_id'], 'old single account stays first' );
	$rows = c5b_audit_rows_for( 'bt-mcp/admin-accounts' );
	$last = $rows ? $rows[ count( $rows ) - 1 ] : array( 'result' => '', 'detail' => '', 'target' => '' );
	c5b_ok( ! empty( $rows ) && 'ok' === $last['result'], 'add writes an audit row' );
	c5b_ok( false === strpos( $last['detail'], 'account=' ) && false === strpos( $last['detail'], 'limit=' ) && '' === (string) $last['target'], 'audit row does not expose account membership or limit' );

	$GLOBALS['user_id']                    = 1;
	$GLOBALS['authenticated_app_password'] = C5B_OWN;
	$al = bt_mcp_handle_wp_audit_list( array() );
	$exposed = false;
	foreach ( (array) ( $al['items'] ?? array() ) as $item ) {
		if ( isset( $item['tool_name'] ) && 'bt-mcp/admin-accounts' === $item['tool_name'] ) {
			if ( false !== strpos( (string) $item['detail'], 'account=' ) || false !== strpos( (string) $item['detail'], 'limit=' ) || '' !== (string) ( $item['target'] ?? '' ) ) {
				$exposed = true;
			}
		}
	}
	c5b_ok( ! $exposed, 'wp_audit_list does not expose account list membership or limits' );

	$r = BT_MCP_Accounts::add( 3, '', 'content', true );
	c5b_ok( is_array( $r ) && 'content' === $r['limit'], 'add subscriber account with a content limit' );
	$r = BT_MCP_Accounts::remove( 3, true );
	c5b_ok( true === $r, 'remove subscriber account succeeds' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'removed account is gone from the list' );

	$r = BT_MCP_Accounts::remove( 2, false );
	c5b_code( $r, 'bt_mcp_confirm_required', 'remove needs the confirm box' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'refused remove changed nothing' );

	$r = BT_MCP_Accounts::add( 2, '', '', true );
	c5b_code( $r, 'bt_mcp_account_exists', 'duplicate account is refused' );
}

function test_accounts_validation() {
	c5b_reset();
	c5b_code( BT_MCP_Accounts::add( 99, '', '', true ), 'bt_mcp_bad_user', 'nonexistent account is refused' );
	c5b_code( BT_MCP_Accounts::add( 2, 'not-a-uuid', '', true ), 'bt_mcp_bad_app_password_uuid', 'malformed Application Password id is refused' );
	c5b_code( BT_MCP_Accounts::add( 2, C5B_OWN, '', true ), 'bt_mcp_bad_app_password_uuid', 'another account\'s Application Password id is refused' );
	c5b_code( BT_MCP_Accounts::add( 2, '', 'admin', true ), 'bt_mcp_bad_account_limit', 'unknown password limit is refused' );
	c5b_code( BT_MCP_Accounts::add( 2, '', '', false ), 'bt_mcp_confirm_required', 'add needs the confirm box' );

	$GLOBALS['user_id'] = 2;
	c5b_editor_caps();
	c5b_code( BT_MCP_Accounts::add( 2, '', '', true ), 'bt_mcp_forbidden', 'add needs manage_options' );
	$GLOBALS['user_id']                    = 1;
	$GLOBALS['caps']['manage_options']     = true;
	$GLOBALS['users'][1]->roles            = array( 'administrator' );

	$r = BT_MCP_Accounts::add( 2, C5B_ED, 'full', true );
	c5b_ok( is_array( $r ) && '' === $r['limit'], 'a full limit is stored as no limit' );
	c5b_code( BT_MCP_Accounts::remove( 99, true ), 'bt_mcp_account_missing', 'removing an account not on the list is refused' );
	c5b_code( BT_MCP_Accounts::remove( 2, false ), 'bt_mcp_confirm_required', 'remove validates confirm before looking up' );
	$denied = c5b_audit_rows_for( 'bt-mcp/admin-accounts' );
	c5b_ok( count( $denied ) >= 4, 'refused changes leave audit rows' );
}

function test_upgrade_migration() {
	c5b_reset();
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_app_password_uuid', C5B_OWN );
	delete_option( 'bt_mcp_connecting_users' );
	c5b_ok( true === BT_MCP_Accounts::migrate(), 'upgrade writes the old account into the list' );
	$stored = BT_MCP_Accounts::stored();
	c5b_ok( is_array( $stored ) && 1 === count( $stored ), 'migrated list has one account' );
	c5b_eq( 1, $stored[0]['user_id'], 'migrated first account is the old connecting user' );
	c5b_eq( C5B_OWN, $stored[0]['uuid'], 'migrated first account keeps the old password pin' );
	c5b_ok( true === c5b_transport( 1, C5B_OWN ), 'upgraded owner still connects with the same password' );
	c5b_code( c5b_transport( 1, C5B_OTHER ), 'bt_mcp_wrong_credential', 'upgraded owner still refuses another password' );
	c5b_code( c5b_transport( 2, C5B_ED ), 'bt_mcp_wrong_user', 'upgraded site keeps its one account' );
	c5b_ok( false === BT_MCP_Accounts::migrate(), 'migration runs once' );
	$mig = c5b_audit_rows_for( 'bt-mcp/admin-accounts' );
	$last_mig = $mig ? $mig[ count( $mig ) - 1 ] : array( 'detail' => '', 'target' => '' );
	c5b_ok( false === strpos( $last_mig['detail'], 'account=' ) && '' === (string) $last_mig['target'], 'migration audit row does not expose the account id' );
}

function test_transport_accounts() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ) ) );
	c5b_ok( true === c5b_transport( 1, C5B_OWN ), 'owner connects with its own password' );
	c5b_ok( true === c5b_transport( 2, C5B_ED ), 'editor connects at the same time with its own password' );
	c5b_code( c5b_transport( 4, C5B_AD2 ), 'bt_mcp_wrong_user', 'an account not on the list is refused' );
	c5b_code( c5b_transport( 2, C5B_OWN ), 'bt_mcp_wrong_credential', 'an allowed account still needs its pinned password' );
	c5b_code( c5b_transport( 1, C5B_OTHER ), 'bt_mcp_wrong_credential', 'the wrong password of an allowed account is refused' );
	c5b_code( c5b_transport( 1, '' ), 'bt_mcp_app_password_required', 'cookie or OAuth login stays refused' );

	c5b_set_accounts( array() );
	c5b_code( c5b_transport( 1, C5B_OWN ), 'bt_mcp_no_connecting_user', 'an empty list lets nobody in' );

	// 1.0.2 legacy options (no stored list yet) still work.
	delete_option( 'bt_mcp_connecting_users' );
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_app_password_uuid', '' );
	c5b_ok( true === c5b_transport( 1, C5B_OTHER ), 'legacy single account accepts any of its passwords' );
	c5b_code( c5b_transport( 2, C5B_ED ), 'bt_mcp_wrong_user', 'legacy single account still refuses everyone else' );
}

function test_role_and_limit() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ), c5b_entry( 4, C5B_AD2, 'content' ) ) );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	c5b_editor_caps();
	c5b_ok( true === BT_MCP_Capabilities::check_call( 'wp_update_post' ), 'editor with no password limit can edit posts' );
	foreach ( array( 'wp_activate_plugin', 'wp_switch_theme', 'wp_list_users', 'wp_update_site_settings' ) as $tool ) {
		$r = BT_MCP_Capabilities::check_call( $tool );
		c5b_ok( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'bt_mcp_forbidden', 'bt_mcp_admin_only' ), true ), 'editor is refused ' . $tool );
	}
	c5b_code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/users' ) ), 'bt_mcp_route_refused', 'an editor is refused the REST users collection' );

	// A read-only limit on the editor's password narrows what the role allows.
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED, 'read' ) ) );
	c5b_eq( 'read', BT_MCP_Presets::request_scope(), 'read limit becomes the request scope' );
	c5b_code( BT_MCP_Capabilities::check_call( 'wp_update_post' ), 'bt_mcp_scope_denied', 'read limit refuses an editor post update' );

	// A content limit still allows content and refuses users/settings for an administrator.
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 4, C5B_AD2, 'content' ) ) );
	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$GLOBALS['caps']                       = array( 'read' => true, 'edit_posts' => true, 'manage_options' => true, 'list_users' => true, 'activate_plugins' => true, 'switch_themes' => true );
	c5b_eq( 'content', BT_MCP_Presets::request_scope(), 'content limit becomes the request scope' );
	c5b_ok( true === BT_MCP_Capabilities::check_call( 'wp_update_post' ), 'content limit allows an administrator to edit posts' );
	c5b_code( BT_MCP_Capabilities::check_call( 'wp_list_users' ), 'bt_mcp_scope_denied', 'content limit refuses a users-domain lookup' );
}

function test_dangerous_pin_unchanged() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 4, C5B_AD2 ) ) );
	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$GLOBALS['caps']                       = array( 'read' => true, 'manage_options' => true, 'activate_plugins' => true );
	c5b_code( BT_MCP_Capabilities::check_call( 'wp_activate_plugin' ), 'bt_mcp_admin_only', 'a second administrator still cannot run a dangerous tool' );
	c5b_eq( 1, BT_MCP_Capabilities::admin_user_id(), 'adding an administrator account never changes the designated admin' );

	$GLOBALS['user_id'] = 1;
	c5b_ok( true === BT_MCP_Capabilities::check_call( 'wp_activate_plugin' ), 'the designated admin still runs a dangerous tool' );
	$GLOBALS['caps'] = array( 'read' => true, 'manage_options' => true, 'activate_plugins' => true );
	// A second administrator cannot make themselves the designated approver.
	$GLOBALS['user_id'] = 4;
	c5b_code( BT_MCP_Admin::apply_admin_user( 4 ), 'bt_mcp_owner_only', 'a second administrator cannot take over approvals' );
	c5b_eq( 1, (int) get_option( 'bt_mcp_admin_user', 0 ), 'refused takeover left the designated admin alone' );
	$GLOBALS['user_id'] = 1;
	c5b_ok( true === BT_MCP_Admin::apply_admin_user( 4 ), 'the designated admin can hand over the role' );
	c5b_eq( 4, (int) get_option( 'bt_mcp_admin_user', 0 ), 'new designated admin is stored' );
	$GLOBALS['user_id'] = 4;
	c5b_ok( true === BT_MCP_Admin::apply_admin_user( 1 ), 'the new designated admin can hand it back' );
	$GLOBALS['user_id'] = 1;
	c5b_code( BT_MCP_Admin::apply_admin_user( 99 ), 'bt_mcp_bad_admin_user', 'unknown designated admin is refused' );

	// On a site where the admin option is unset, the connecting user is the
	// effective owner and a second administrator cannot take over.
	delete_option( 'bt_mcp_admin_user' );
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_app_password_uuid', C5B_OWN );
	$GLOBALS['user_id']                = 4;
	$GLOBALS['caps']['manage_options'] = true;
	c5b_code( BT_MCP_Admin::apply_admin_user( 4 ), 'bt_mcp_owner_only', 'a second administrator cannot take over when the admin option is unset' );
	c5b_eq( 0, (int) get_option( 'bt_mcp_admin_user', 0 ), 'fallback handoff refusal wrote nothing' );
	c5b_code( BT_MCP_Admin::apply_pins( 1, 4, C5B_OWN ), 'bt_mcp_owner_only', 'old save cannot hand over the fallback owner role' );
	$GLOBALS['user_id'] = 1;
}

function test_remove_and_password_delete() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$a = c5b_pending_row( 2, C5B_ED );
	$b = c5b_pending_row( 2, C5B_ED2, 'wp_update_post', array( 'id' => 7 ) );
	$c = c5b_pending_row( 1, C5B_OWN );
	c5b_ok( true === BT_MCP_Accounts::remove( 2, true ), 'account removal succeeds' );
	$row_a = BT_MCP_Queue::get( $a['approval_id'] );
	$row_b = BT_MCP_Queue::get( $b['approval_id'] );
	$row_c = BT_MCP_Queue::get( $c['approval_id'] );
	c5b_eq( 'rejected', (string) $row_a['status'], 'removed account waiting call A is declined' );
	c5b_eq( 'rejected', (string) $row_b['status'], 'removed account waiting call B is declined' );
	c5b_eq( 'pending', (string) $row_c['status'], 'another account\'s waiting call is untouched' );

	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$d = c5b_pending_row( 2, C5B_ED );
	$e = c5b_pending_row( 2, C5B_ED2, 'wp_update_post', array( 'id' => 8 ) );
	BT_MCP_Accounts::on_password_deleted( 2, array( 'uuid' => C5B_ED ) );
	$row_d = BT_MCP_Queue::get( $d['approval_id'] );
	$row_e = BT_MCP_Queue::get( $e['approval_id'] );
	c5b_eq( 'rejected', (string) $row_d['status'], 'deleting a password declines its waiting call' );
	c5b_eq( 'pending', (string) $row_e['status'], 'deleting one password leaves another password\'s call waiting' );

	// A failed decline during password deletion is audited; Approve still refuses.
	$f = c5b_pending_row( 2, C5B_ED2, 'wp_update_post', array( 'id' => 13 ) );
	$GLOBALS['query_fail_pattern'] = '/^UPDATE wp_bt_mcp_pending SET status = \'rejected\'/';
	BT_MCP_Accounts::on_password_deleted( 2, array( 'uuid' => C5B_ED2 ) );
	$GLOBALS['query_fail_pattern'] = '';
	$audit = c5b_audit_rows_for( 'bt-mcp/admin-accounts' );
	$last  = $audit ? $audit[ count( $audit ) - 1 ] : array( 'result' => '', 'detail' => '' );
	c5b_ok( 'error' === $last['result'] && false !== strpos( $last['detail'], 'not declined' ), 'failed password-deletion decline writes an error audit row' );
}

function test_approve_account_and_password() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ) ) );
	$r1 = c5b_pending_row( 2, C5B_ED );
	// The account is removed from the list directly (race with approval).
	BT_MCP_Accounts::save( array( c5b_entry( 1, C5B_OWN ) ) );
	$GLOBALS['user_id'] = 1;
	$res = BT_MCP_Queue::approve( $r1['approval_id'] );
	c5b_code( $res, 'bt_mcp_account_removed', 'approve refuses a call whose account was removed' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $r1['approval_id'] )['status'], 'approve declines the removed account row' );

	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$r2 = c5b_pending_row( 2, C5B_ED );
	unset( $GLOBALS['app_passwords'][2][ C5B_ED ] );
	$res = BT_MCP_Queue::approve( $r2['approval_id'] );
	c5b_code( $res, 'bt_mcp_password_gone', 'approve refuses a call whose password was deleted' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $r2['approval_id'] )['status'], 'approve declines the password-deleted row' );

	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED2 ) ) );
	$r3 = c5b_pending_row( 2, C5B_ED );
	$res = BT_MCP_Queue::approve( $r3['approval_id'] );
	c5b_code( $res, 'bt_mcp_wrong_credential', 'approve refuses a call whose password is no longer the allowed one' );
}

function test_activity_isolation() {
	c5b_reset();
	c5b_add_audit( 1, 'wp_create_post' );
	c5b_add_audit( 2, 'wp_update_post' );
	c5b_add_audit( 4, 'wp_create_page' );
	c5b_pending_row( 1, C5B_OWN );
	$p2 = c5b_pending_row( 2, C5B_ED );

	$GLOBALS['user_id']                    = 1;
	$GLOBALS['authenticated_app_password'] = C5B_OWN;
	$GLOBALS['caps']['manage_options']     = true;
	$r = bt_mcp_handle_wp_audit_list( array() );
	c5b_eq( 3, (int) $r['total'], 'designated admin audit list sees every account' );
	c5b_eq( 'all users', $r['scope'], 'designated admin sees the all-users scope' );

	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$r = bt_mcp_handle_wp_audit_list( array( 'wp_user_id' => 1 ) );
	c5b_eq( 1, (int) $r['total'], 'a second administrator sees only its own audit rows' );
	c5b_eq( 4, (int) $r['items'][0]['user_id'], 'second administrator gets its own row' );
	c5b_eq( 'your own calls only', $r['scope'], 'second administrator is told the scope' );
	c5b_ok( ! isset( $r['items'][0]['ip'] ), 'second administrator never gets an IP' );

	$rows = BT_MCP_Activity::rows( 'all', 60, 2 );
	c5b_ok( ! empty( $rows ), 'activity rows exist for the editor' );
	$all_editor = true;
	foreach ( $rows as $row ) {
		if ( 'editor' !== (string) $row['account'] ) {
			$all_editor = false;
		}
	}
	c5b_ok( $all_editor, 'activity rows filtered to one account carry only that account' );
	$owner_rows = BT_MCP_Activity::rows( 'all' );
	$accounts   = array();
	foreach ( $owner_rows as $row ) {
		$accounts[ $row['account'] ] = true;
	}
	c5b_ok( isset( $accounts['brad'] ) && isset( $accounts['editor'] ), 'owner activity list names every account' );

	bt_mcp_test_table_insert( 'wp_bt_mcp_undo', array(
		'id'           => 1,
		'audit_id'     => 1,
		'user_id'      => 2,
		'revoked'      => 0,
		'tool_name'    => 'wp_update_site_settings',
		'target'       => 'plugin=x',
		'state'        => '{}',
		'state_sha'    => '',
		'after_sha'    => '',
		'status'       => 'linked',
		'restore_hint' => '{}',
	), $GLOBALS['wpdb'] );
	$undo_id = (int) $GLOBALS['wpdb']->insert_id;
	$GLOBALS['user_id'] = 4;
	c5b_code( BT_MCP_Activity::undo( $undo_id ), 'bt_mcp_forbidden', 'a second administrator cannot undo another account\'s change' );
	$GLOBALS['user_id'] = 1;
	c5b_code( BT_MCP_Activity::undo( $undo_id ), 'bt_mcp_undo_manual', 'the designated admin may action that undo row' );

	// wp_audit_list hides account and password details on pin rows.
	$GLOBALS['user_id']                    = 1;
	$GLOBALS['authenticated_app_password'] = C5B_OWN;
	$GLOBALS['caps']['manage_options']     = true;
	BT_MCP_Audit::log( 'bt-mcp/admin-pin', array( 'user_id' => 5 ), 'ok', 'connecting 5->5 admin 1->1 uuid a1b2c3d4->a1b2c3d4' );
	$al  = bt_mcp_handle_wp_audit_list( array() );
	$pin = null;
	foreach ( (array) ( $al['items'] ?? array() ) as $item ) {
		if ( isset( $item['tool_name'] ) && 'bt-mcp/admin-pin' === $item['tool_name'] ) {
			$pin = $item;
		}
	}
	c5b_ok( $pin && '' === (string) $pin['target'] && 'pin settings changed' === (string) $pin['detail'], 'wp_audit_list hides the allowed account and UUID on pin rows' );
}

function test_morning_report_account() {
	c5b_reset();
	$p = c5b_pending_row( 2, C5B_ED );
	bt_mcp_test_table_insert( 'wp_bt_mcp_pending', array(
		'type'              => 'call',
		'approval_id'       => 'bbbbbbbbbbbbbbbb',
		'user_id'           => 2,
		'tool_name'         => 'wp_update_post',
		'target'            => 'id=9',
		'rule'              => 'B6',
		'reason'            => 'test noted',
		'mode'              => 'yolo',
		'app_password_uuid' => C5B_ED,
		'created_at'        => gmdate( 'Y-m-d H:i:s' ),
		'expires_at'        => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		'status'            => 'noted',
		'decided_by'        => 2,
		'decided_at'        => gmdate( 'Y-m-d H:i:s' ),
		'attempts'          => 1,
		'result_audit_id'   => 0,
		'undo_id'           => 0,
		'result'            => 'ran without waiting',
	), $GLOBALS['wpdb'] );
	$report = BT_MCP_Morning_Report::build( time() - 3600 );
	c5b_ok( is_array( $report ) && ! empty( $report['body'] ), 'morning report builds with waiting and noted calls' );
	if ( is_array( $report ) ) {
		c5b_ok( false !== strpos( $report['body'], 'by editor' ), 'morning report says which account asked' );
		c5b_ok( false !== strpos( $report['body'], $p['tool_name'] ), 'morning report lists the waiting call' );
	}
}

function test_render_accounts() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '', 'content' ) ) );
	$GLOBALS['user_id']                    = 1;
	$GLOBALS['authenticated_app_password'] = C5B_OWN;
	$GLOBALS['caps']['manage_options']     = true;
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'advanced' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$adv = ob_get_clean();
	c5b_ok( false !== strpos( $adv, 'Who can connect an agent' ), 'Advanced shows the allowed accounts card' );
	c5b_ok( false !== strpos( $adv, 'Add account' ), 'Advanced shows Add account' );
	c5b_ok( false !== strpos( $adv, 'Remove' ), 'Advanced shows Remove' );
	c5b_ok( false !== strpos( $adv, 'bt_mcp_account_add_confirm' ), 'Add account has a confirm box' );
	c5b_ok( false !== strpos( $adv, 'bt_mcp_account_remove_confirm' ), 'Remove has a confirm box' );
	c5b_ok( false !== strpos( $adv, 'Posts, pages and media only' ), 'the account password limit is shown' );
	c5b_ok( false !== strpos( $adv, 'Save risky-things account' ), 'the designated risky-things account form is shown' );
	c5b_ok( false === strpos( $adv, 'name="bt_mcp_connecting_user"' ), 'the old single-account field is gone from the screen' );
	c5b_ok( false !== strpos( $adv, 'editor' ), 'the allowed editor account is listed by name' );

	c5b_pending_row( 2, C5B_ED );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$appr = ob_get_clean();
	c5b_ok( false !== strpos( $appr, 'Asked by' ) && false !== strpos( $appr, 'editor' ), 'approvals screen says which account asked' );

	c5b_add_audit( 2, 'wp_update_post' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'activity' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$act = ob_get_clean();
	c5b_ok( false !== strpos( $act, 'by editor' ), 'activity list says which account acted' );
	$_GET = array();
}

function test_approval_code_password_binding() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$args = array( 'id' => 7, 'title' => 'x' );
	$tok  = BT_MCP_Capabilities::issue_approval( 2, 'wp_update_post', $args, null, C5B_ED );
	$tok  = is_array( $tok ) ? $tok['approval_token'] : '';
	c5b_ok( '' !== $tok, 'approval code is issued bound to the asking password' );

	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	$ok = BT_MCP_Capabilities::check_approval( 'wp_update_post', $args + array( 'approval_token' => $tok ), '', false );
	c5b_ok( ! is_wp_error( $ok ), 'approval code is accepted for the same account and password' );

	// The password that asked is deleted: the code must not run, even from
	// another password on the same account.
	unset( $GLOBALS['app_passwords'][2][ C5B_ED ] );
	c5b_code( BT_MCP_Capabilities::check_approval( 'wp_update_post', $args + array( 'approval_token' => $tok ), '', false ), 'bt_mcp_approval_invalid', 'approval code is refused after its password was deleted' );
	$GLOBALS['authenticated_app_password'] = C5B_ED2;
	c5b_code( BT_MCP_Capabilities::check_approval( 'wp_update_post', $args + array( 'approval_token' => $tok ), '', false ), 'bt_mcp_approval_invalid', 'approval code is refused for another password of the same account' );

	// A code with no recorded password cannot be used while the list is on.
	$legacy = BT_MCP_Capabilities::issue_approval( 2, 'wp_update_post', $args, null, '' );
	$legacy = is_array( $legacy ) ? $legacy['approval_token'] : '';
	c5b_code( BT_MCP_Capabilities::check_approval( 'wp_update_post', $args + array( 'approval_token' => $legacy ), '', false ), 'bt_mcp_approval_invalid', 'a code with no recorded password is refused' );
}

function test_legacy_pending_rows() {
	// Pinned 1.0.2 account: a carried-over row has no recorded password, so
	// it cannot be attributed and is declined rather than guessed.
	c5b_reset();
	update_option( 'bt_mcp_connecting_user', 2 );
	update_option( 'bt_mcp_app_password_uuid', C5B_ED );
	delete_option( 'bt_mcp_connecting_users' );
	$row = c5b_pending_row( 2, '' );
	c5b_ok( true === BT_MCP_Accounts::migrate(), 'pinned 1.0.2 upgrade migrates the account' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row['approval_id'] )['status'], 'carried-over pending row is declined on upgrade (password not recorded)' );

	// Unpinned 1.0.2 account: rows cannot be attributed, so upgrade declines them.
	c5b_reset();
	update_option( 'bt_mcp_connecting_user', 2 );
	update_option( 'bt_mcp_app_password_uuid', '' );
	delete_option( 'bt_mcp_connecting_users' );
	$row2 = c5b_pending_row( 2, '' );
	c5b_ok( true === BT_MCP_Accounts::migrate(), 'unpinned 1.0.2 upgrade migrates the account' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row2['approval_id'] )['status'], 'unattributed legacy pending row is declined on upgrade' );

	// A blank-uuid row cannot be approved, and deleting a password declines it.
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$row3 = c5b_pending_row( 2, '', 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	$GLOBALS['user_id'] = 1;
	c5b_code( BT_MCP_Queue::approve( $row3['approval_id'] ), 'bt_mcp_password_gone', 'a waiting call with no recorded password is refused' );
	$row4 = c5b_pending_row( 2, '', 'wp_update_post', array( 'id' => 9 ) );
	BT_MCP_Accounts::on_password_deleted( 2, array( 'uuid' => C5B_ED ) );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row4['approval_id'] )['status'], 'deleting a password declines unattributed legacy rows too' );
}

function test_held_email_password_attribution() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	$atts = array( 'to' => 'customer@example.test', 'subject' => 'First', 'message' => 'Body' );
	c5b_ok( true === BT_MCP_Queue::hold_email( $atts, 'wp_run_ability' ), 'held email row is stored' );
	$email_row = static function ( $subject ) {
		foreach ( BT_MCP_Queue::pending() as $r ) {
			if ( isset( $r['type'] ) && 'email' === $r['type'] ) {
				$m = BT_MCP_Queue::decrypt( $r['args_enc'] );
				if ( is_array( $m ) && isset( $m['subject'] ) && $subject === $m['subject'] ) {
					return $r;
				}
			}
		}
		return null;
	};
	$first = $email_row( 'First' );
	c5b_ok( $first && C5B_ED === (string) $first['app_password_uuid'], 'held email records the asking password' );

	// An approval replay runs in wp-admin with no request password (the user
	// is switched to the requester, the password is not in the request): the
	// override keeps the originating one for any email held during the replay.
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = null;
	BT_MCP_Accounts::set_request_uuid( C5B_ED );
	BT_MCP_Queue::hold_email( array( 'to' => 'customer@example.test', 'subject' => 'Replay', 'message' => 'Body' ), 'wp_run_ability' );
	BT_MCP_Accounts::set_request_uuid( null );
	$replay = $email_row( 'Replay' );
	c5b_ok( $replay && C5B_ED === (string) $replay['app_password_uuid'], 'email held during an approval replay keeps the asking password' );

	unset( $GLOBALS['app_passwords'][2][ C5B_ED ] );
	$GLOBALS['user_id'] = 1;
	$res = BT_MCP_Mail_Hold::send_held( (string) $replay['approval_id'] );
	c5b_code( $res, 'bt_mcp_password_gone', 'Send email refuses a held email whose password was deleted' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $replay['approval_id'] )['status'], 'refused held email is declined' );
}

function test_legacy_save_and_overview_isolation() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED2 ) ) );
	update_option( 'bt_mcp_connecting_user', 1 );
	update_option( 'bt_mcp_app_password_uuid', C5B_OWN );
	$GLOBALS['user_id']                = 1;
	$GLOBALS['caps']['manage_options'] = true;
	$r = BT_MCP_Admin::apply_pins( 2, 1, C5B_ED2 );
	c5b_code( $r, 'bt_mcp_accounts_managed_list', 'old settings save cannot change the allowed account list' );
	c5b_eq( 1, (int) get_option( 'bt_mcp_connecting_user', 0 ), 'refused old save left the connecting account' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'refused old save left the list untouched' );
	c5b_ok( true === BT_MCP_Admin::apply_pins( 1, 1, C5B_OWN ), 'old save with the same values still succeeds' );
	c5b_code( BT_MCP_Admin::apply_pins( 1, 1, '' ), 'bt_mcp_accounts_managed_list', 'old save cannot drop the password pin without the list controls' );

	// The Overview Last night card hides another account's changes from a second admin.
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 4, C5B_AD2 ) ) );
	c5b_add_audit( 1, 'wp_update_site_settings' );
	c5b_add_audit( 4, 'wp_create_post' );
	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$GLOBALS['caps']['manage_options']     = true;
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$ov = ob_get_clean();
	$_GET = array();
	c5b_ok( false === strpos( $ov, 'Changed site settings' ), 'second admin Last night card hides the owner change' );
	c5b_ok( false !== strpos( $ov, 'Create post' ), 'second admin Last night card shows their own change' );
}

function test_approved_continuation_revocation() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	// An approved multi-step row waiting for its next call.
	$row = c5b_pending_row( 2, C5B_ED, 'wp_update_post', array( 'id' => 11 ) );
	$GLOBALS['wpdb']->update( 'wp_bt_mcp_pending', array( 'status' => 'approved', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'id' => $row['id'] ) );
	unset( $GLOBALS['app_passwords'][2][ C5B_ED ] );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	$claimed = BT_MCP_Queue::approved_open( 'wp_update_post', array( 'id' => 11 ), '' );
	c5b_ok( null === $claimed, 'an approved continuation is not claimed after its password was deleted' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row['approval_id'] )['status'], 'the approved continuation is declined' );

	// Deleting a password also declines an approved continuation directly.
	$row2 = c5b_pending_row( 2, C5B_ED2, 'wp_update_post', array( 'id' => 12 ) );
	$GLOBALS['wpdb']->update( 'wp_bt_mcp_pending', array( 'status' => 'approved', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'id' => $row2['id'] ) );
	BT_MCP_Accounts::on_password_deleted( 2, array( 'uuid' => C5B_ED2 ) );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row2['approval_id'] )['status'], 'password deletion declines an approved continuation' );
}

function test_declined_call_token_not_revived() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$row = c5b_pending_row( 2, C5B_ED, 'wp_update_post', array( 'id' => 21 ) );
	$tok = BT_MCP_Capabilities::issue_approval( 2, 'wp_update_post', array( 'id' => 21 ), null, C5B_ED, $row['approval_id'] );
	$tok = is_array( $tok ) ? $tok['approval_token'] : '';
	c5b_ok( '' !== $tok, 'token is issued bound to its waiting row' );
	BT_MCP_Accounts::remove( 2, true );
	BT_MCP_Accounts::add( 2, '', '', true );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	c5b_code(
		BT_MCP_Capabilities::check_approval( 'wp_update_post', array( 'id' => 21, 'approval_token' => $tok ), '', false ),
		'bt_mcp_approval_invalid',
		'a token for a declined waiting call stays invalid after the account is re-added'
	);
}

function test_overview_waiting_count_isolation() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 4, C5B_AD2 ) ) );
	c5b_pending_row( 1, C5B_OWN );
	$GLOBALS['user_id'] = 4;
	c5b_eq( 0, BT_MCP_Queue::pending_count_for_current_user(), 'second admin sees no waiting calls of another account' );
	$GLOBALS['user_id'] = 1;
	c5b_eq( 1, BT_MCP_Queue::pending_count_for_current_user(), 'designated admin sees the waiting call' );
	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$GLOBALS['caps']['manage_options']     = true;
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$ov = ob_get_clean();
	$_GET = array();
	c5b_ok( false === strpos( $ov, 'is waiting for you' ) && false === strpos( $ov, 'things are waiting for you' ), 'second admin Overview does not disclose another account waiting count' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals' );
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
	} catch ( Throwable $e ) {
		ob_end_clean();
		throw $e;
	}
	$ap = ob_get_clean();
	$_GET = array();
	c5b_ok( false !== strpos( $ap, 'Nothing is waiting' ), 'second admin Approvals tab says nothing is waiting' );
}

function test_failed_retry_and_audit_isolated() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	// A failed approval that can still be retried is declined on removal.
	$row = c5b_pending_row( 2, C5B_ED2, 'wp_update_post', array( 'id' => 31 ) );
	$GLOBALS['wpdb']->update(
		'wp_bt_mcp_pending',
		array( 'status' => 'failed', 'attempts' => 1, 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ),
		array( 'id' => $row['id'] )
	);
	c5b_ok( true === BT_MCP_Accounts::remove( 2, true ), 'remove account with a retryable failed approval' );
	c5b_eq( 'rejected', (string) BT_MCP_Queue::get( $row['approval_id'] )['status'], 'retryable failed approval is declined on account removal' );
	c5b_ok( true === is_array( BT_MCP_Accounts::add( 2, '', '', true ) ), 're-add account' );
	$GLOBALS['user_id'] = 1;
	c5b_code( BT_MCP_Queue::approve( $row['approval_id'] ), 'bt_mcp_approval_not_pending', 'declined retryable approval cannot run after re-add' );

	// The audit cursor for a non-owner does not expose the global max id.
	c5b_reset();
	$own_id = (int) c5b_add_audit( 4, 'wp_create_post' );
	$GLOBALS['user_id'] = 1;
	$owner_id = (int) c5b_add_audit( 1, 'wp_update_post' );
	$GLOBALS['user_id']                    = 4;
	$GLOBALS['authenticated_app_password'] = C5B_AD2;
	$r = bt_mcp_handle_wp_audit_list( array() );
	c5b_ok( ! is_wp_error( $r ) && 0 === (int) ( $r['before_id'] ?? -1 ), 'second administrator audit cursor does not expose the global max' );
	c5b_ok( $owner_id > $own_id && $owner_id > 0, 'owner row is newer than the second admin row (cursor would leak)' );
}

function test_account_save_rollback_and_screen() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ) ) );
	$GLOBALS['user_id']                = 1;
	$GLOBALS['caps']['manage_options'] = true;

	// A failed read-back restores the previous list.
	$GLOBALS['mangle_option']['bt_mcp_connecting_users'] = array( c5b_entry( 4, '' ) );
	$r = BT_MCP_Accounts::add( 3, '', '', true );
	c5b_code( $r, 'bt_mcp_write_mismatch', 'add reports a failed list read-back' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'failed read-back left the old list in place' );

	// A failed audit insert rolls the list back and reports failure.
	$GLOBALS['audit_insert_fail'] = true;
	$r = BT_MCP_Accounts::add( 3, '', '', true );
	$GLOBALS['audit_insert_fail'] = false;
	c5b_code( $r, 'bt_mcp_audit_failed', 'add reports a failed audit row' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'failed audit left the old list in place' );

	// A form posted on another wp-admin page is ignored by save().
	$GLOBALS['pagenow'] = 'edit.php';
	$_POST = array( 'bt_mcp_account_add' => '1', 'bt_mcp_account_user' => '3', 'bt_mcp_account_add_confirm' => '1' );
	BT_MCP_Admin::save();
	$_POST = array();
	unset( $GLOBALS['pagenow'] );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'account form on another wp-admin page changes nothing' );

	// options-general.php without the plugin page is ignored too.
	$GLOBALS['pagenow'] = 'options-general.php';
	$_GET = array();
	$_POST = array( 'bt_mcp_account_add' => '1', 'bt_mcp_account_user' => '4', 'bt_mcp_account_add_confirm' => '1' );
	BT_MCP_Admin::save();
	$_POST = array();
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'account form on options-general.php without page changes nothing' );

	// A different page slug is not the plugin screen.
	$_GET = array( 'page' => 'BT-MCP' );
	$_POST = array( 'bt_mcp_account_add' => '1', 'bt_mcp_account_user' => '4', 'bt_mcp_account_add_confirm' => '1' );
	BT_MCP_Admin::save();
	$_POST = array();
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'account form with another page slug changes nothing' );

	// The same form on the plugin screen adds the account.
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'advanced' );
	$_POST = array( 'bt_mcp_account_add' => '1', 'bt_mcp_account_user' => '4', 'bt_mcp_account_add_confirm' => '1' );
	BT_MCP_Admin::save();
	$_POST = array();
	$_GET = array();
	unset( $GLOBALS['pagenow'] );
	c5b_eq( 3, count( BT_MCP_Accounts::all() ), 'account form on the plugin screen adds the account' );

	// A concurrent change is refused while another request holds the lock.
	$GLOBALS['lock_busy'] = true;
	$r = BT_MCP_Accounts::remove( 2, true );
	$GLOBALS['lock_busy'] = false;
	c5b_code( $r, 'bt_mcp_accounts_busy', 'a concurrent account change is refused while the lock is held' );
	c5b_eq( 3, count( BT_MCP_Accounts::all() ), 'busy lock changed nothing' );
	$r = BT_MCP_Accounts::remove( 2, true );
	c5b_ok( true === $r && empty( $GLOBALS['lock_busy'] ), 'account change releases the lock' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'remove after the lock is free succeeds' );

	// A failed decline of waiting calls leaves the account on the list.
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$row = c5b_pending_row( 2, C5B_ED );
	$GLOBALS['user_id']                = 1;
	$GLOBALS['caps']['manage_options'] = true;
	$GLOBALS['query_fail_pattern']     = '/^UPDATE wp_bt_mcp_pending SET status = \'rejected\'/';
	$r = BT_MCP_Accounts::remove( 2, true );
	$GLOBALS['query_fail_pattern']     = '';
	c5b_code( $r, 'bt_mcp_accounts_decline_failed', 'remove reports waiting calls that could not be declined' );
	c5b_eq( 2, count( BT_MCP_Accounts::all() ), 'failed decline left the account on the list' );
	c5b_eq( 'pending', (string) BT_MCP_Queue::get( $row['approval_id'] )['status'], 'failed decline left the waiting call pending' );

	// Without named locks, the change lock falls back to an option row and releases it.
	$GLOBALS['no_named_lock'] = true;
	$r = BT_MCP_Accounts::add( 4, '', '', true );
	$GLOBALS['no_named_lock'] = false;
	c5b_ok( is_array( $r ) && null === get_option( 'bt_mcp_change_lock', null ), 'account change uses the option lock fallback when named locks are unavailable' );
}

function test_held_email_settle_account_scope() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$args = array( 'to' => 'customer@example.test', 'subject' => 'Shared', 'message' => 'Body' );
	$GLOBALS['user_id']                    = 1;
	$GLOBALS['authenticated_app_password'] = C5B_OWN;
	c5b_ok( true === BT_MCP_Queue::hold_email( $args, 'wp_run_ability' ), 'owner held email stored' );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	c5b_ok( true === BT_MCP_Queue::hold_email( $args, 'wp_run_ability' ), 'editor held email stored for the same call' );
	$emails = array_values( array_filter( BT_MCP_Queue::pending(), static function ( $r ) {
		return isset( $r['type'] ) && 'email' === $r['type'];
	} ) );
	c5b_eq( 2, count( $emails ), 'two accounts have held emails for the same call' );
	$editor_id = '';
	foreach ( $emails as $row ) {
		if ( 2 === (int) $row['user_id'] ) {
			$editor_id = (string) $row['approval_id'];
		}
	}
	$n = BT_MCP_Queue::settle_emails_for_binding( BT_MCP_Queue::binding( 'wp_run_ability', array() ), $editor_id );
	c5b_eq( 1, (int) $n, 'a one-time code settles only the asking account held email' );
	$owner_row  = null;
	$editor_row = null;
	foreach ( $emails as $row ) {
		if ( 1 === (int) $row['user_id'] ) {
			$owner_row = BT_MCP_Queue::get( $row['approval_id'] );
		} else {
			$editor_row = BT_MCP_Queue::get( $row['approval_id'] );
		}
	}
	c5b_eq( 'pending', (string) $owner_row['status'], 'the other account held email stays waiting' );
	c5b_eq( 'executed', (string) $editor_row['status'], 'the asking account held email is settled' );

	// Two held messages for one account and call: a code settles only its row.
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	BT_MCP_Queue::hold_email( array( 'to' => 'a@example.test', 'subject' => 'One', 'message' => 'B' ), 'wp_run_ability' );
	BT_MCP_Queue::hold_email( array( 'to' => 'b@example.test', 'subject' => 'Two', 'message' => 'B' ), 'wp_run_ability' );
	$rows = array_values( array_filter( BT_MCP_Queue::pending(), static function ( $r ) {
		return isset( $r['type'] ) && 'email' === $r['type'];
	} ) );
	$n = BT_MCP_Queue::settle_emails_for_binding( BT_MCP_Queue::binding( 'wp_run_ability', array() ), (string) $rows[0]['approval_id'] );
	c5b_eq( 1, (int) $n, 'a code settles only the held email row it was issued for' );
	c5b_eq( 'pending', (string) BT_MCP_Queue::get( $rows[1]['approval_id'] )['status'], 'the other held email for the same call stays waiting' );

	// An email code does not close a separate waiting call for the same call.
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	$call = c5b_pending_row( 2, C5B_ED, 'wp_run_ability', array() );
	BT_MCP_Queue::hold_email( array( 'to' => 'c@example.test', 'subject' => 'Mail', 'message' => 'B' ), 'wp_run_ability', array() );
	$email_row = null;
	foreach ( BT_MCP_Queue::pending() as $r ) {
		if ( isset( $r['type'] ) && 'email' === $r['type'] ) {
			$email_row = $r;
		}
	}
	$closed = BT_MCP_Queue::close_by_binding( 'wp_run_ability', array(), (string) $email_row['approval_id'] );
	c5b_ok( true === $closed, 'an email token close check succeeds' );
	c5b_eq( 'pending', (string) BT_MCP_Queue::get( $call['approval_id'] )['status'], 'an email code does not close a separate waiting call' );
	BT_MCP_Queue::settle_emails_for_binding( BT_MCP_Queue::binding( 'wp_run_ability', array() ), (string) $email_row['approval_id'] );
	c5b_eq( 'executed', (string) BT_MCP_Queue::get( $email_row['approval_id'] )['status'], 'the email row itself is settled' );
}

function test_late_queue_insert_after_removal() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, '' ) ) );
	$GLOBALS['user_id']                    = 2;
	$GLOBALS['authenticated_app_password'] = C5B_ED;
	BT_MCP_Accounts::save( array( c5b_entry( 1, C5B_OWN ) ) );
	$r = BT_MCP_Queue::park( 'wp_run_ability', array( 'ability' => 'a/b', 'input' => array(), 'dry_run' => true ), array( 'rule' => 'S0', 'reason' => 'late' ), 'safe' );
	c5b_code( $r, 'bt_mcp_account_removed', 'a late parked call after account removal is refused' );
	c5b_eq( 0, BT_MCP_Queue::pending_count(), 'the late parked call is not left pending' );
	$held = BT_MCP_Queue::hold_email( array( 'to' => 'a@example.test', 'subject' => 's', 'message' => 'm' ), 'wp_run_ability' );
	c5b_ok( false === $held, 'a late held email after account removal is refused' );
	c5b_eq( 0, BT_MCP_Queue::pending_count(), 'the late held email is not left pending' );
}

function test_approval_result_audit_scope() {
	c5b_reset();
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ) ) );
	$row = c5b_pending_row( 2, C5B_ED, 'wp_update_site_settings', array( 'blogname' => 'x' ) );
	$GLOBALS['user_id']                = 1;
	$GLOBALS['caps']['manage_options'] = true;
	$GLOBALS['audit_global_max_bump']  = 100;
	BT_MCP_Queue::approve( $row['approval_id'], true );
	$GLOBALS['audit_global_max_bump'] = 0;
	$after     = BT_MCP_Queue::get( $row['approval_id'] );
	$audit_id  = (int) $after['result_audit_id'];
	$audit_row = $audit_id > 0 && isset( $GLOBALS['audit_rows'][ $audit_id - 1 ] ) ? $GLOBALS['audit_rows'][ $audit_id - 1 ] : null;
	c5b_ok( $audit_row && 2 === (int) $audit_row['user_id'], 'approval replay result_audit_id names only the asking account audit row' );
}

function test_uninstall_and_kept_options() {
	c5b_reset();
	c5b_ok( in_array( 'bt_mcp_connecting_users', BT_MCP_Lifecycle::OPTIONS, true ), 'the account list is in the uninstall option list' );
	c5b_ok( in_array( 'bt_mcp_connecting_users', bt_mcp_snapshot_kept_options(), true ), 'the account list is kept across a database restore' );
	c5b_set_accounts( array( c5b_entry( 1, C5B_OWN ), c5b_entry( 2, C5B_ED ) ) );
	BT_MCP_Lifecycle::uninstall();
	c5b_ok( null === BT_MCP_Accounts::stored(), 'uninstall removes the account list option' );
}
