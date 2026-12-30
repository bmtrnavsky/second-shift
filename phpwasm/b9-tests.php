<?php
/**
 * B9 functional tests: users (8), plugins (6), site settings + permalinks (4),
 * the REST tightenings, and the dispatcher's gate-1 / dangerous pin / audit row.
 *
 * Runs against the real handler sources plus the real capability, audit, catalog
 * and registry classes under php-wasm; the stubs model core behaviour, not
 * WordPress itself. Every group resets the fixture state first.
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
	return ok( $actual === $expected, $label . ' (got ' . var_export( $actual, true ) . ', want ' . var_export( $expected, true ) . ')' );
}

function err( $result, $label ) {
	return ok( is_wp_error( $result ), $label . ' (got ' . var_export( $result, true ) . ')' );
}

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . var_export( $result, true ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function seed_post( $fields = array() ) {
	return bt_mcp_test_add_post( ++$GLOBALS['next_post_id'] + 100, $fields );
}

function last_audit() {
	return $GLOBALS['audit_rows'] ? $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ] : null;
}

function audit_count() {
	return count( $GLOBALS['audit_rows'] );
}

/* ------------------------------------------------------------------ */
/* Dispatcher: gate 1, the dangerous pin, the audit row                */
/* ------------------------------------------------------------------ */

function test_dispatch_gates() {
	bt_mcp_test_reset();
	$catalog = bt_mcp_get_tool_catalog();
	eq( count( $catalog ), 179, 'catalog is 179 rows' );	ok( ! empty( $catalog['wp_delete_user']['dangerous'] ), 'wp_delete_user is flagged dangerous' );
	eq( $catalog['wp_get_plugin_settings']['source'], 'royal', 'plugin settings is a Royal base (D-7)' );
	eq( $catalog['wp_update_permalink_structure']['source'], 'royal', 'permalink update is a Royal base (D-7)' );

	// Not the designated admin: the dangerous pin refuses before the handler.
	$GLOBALS['user_id'] = 2;
	$result = BT_MCP_Registry::execute_tool( array( 'name' => 'wp_delete_user', 'arguments' => array( 'id' => 3, 'reassign' => 1 ) ) );
	code( $result, 'bt_mcp_admin_only', 'dangerous tool as a non-pinned admin is refused' );
	$row = last_audit();
	eq( $row['tool_name'], 'wp_delete_user', 'denied call is audited' );
	eq( $row['result'], 'denied', 'audit row says denied' );
	eq( $row['detail'], 'bt_mcp_admin_only', 'audit detail carries the code, not the arguments' );

	// Pinned admin but missing the catalog capability: gate 1 still refuses.
	$GLOBALS['user_id'] = 1;
	$GLOBALS['caps']['delete_users'] = false;
	$result = BT_MCP_Registry::execute_tool( array( 'name' => 'wp_delete_user', 'arguments' => array( 'id' => 3, 'reassign' => 1 ) ) );
	code( $result, 'bt_mcp_forbidden', 'gate 1 refuses a pinned user without the cap' );
	$GLOBALS['caps']['delete_users'] = true;

	// A non-dangerous tool runs through the real dispatcher and is audited ok.
	$result = BT_MCP_Registry::execute_tool( array( 'name' => 'wp_get_site_settings', 'arguments' => array() ) );
	ok( ! is_wp_error( $result ), 'wp_get_site_settings runs through the dispatcher' );
	$row = last_audit();
	eq( $row['result'], 'ok', 'successful call is audited ok' );
	eq( $row['user_id'], 1, 'audit row carries the caller' );
}

function test_audit_hashes_args() {
	bt_mcp_test_reset();
	$secret = 'hunter2-not-in-the-log';
	BT_MCP_Registry::execute_tool(
		array(
			'name'      => 'wp_create_user',
			'arguments' => array( 'username' => 'newbie', 'email' => 'newbie@example.test', 'password' => $secret ),
		)
	);
	$row = last_audit();
	eq( $row['tool_name'], 'wp_create_user', 'create_user audited' );
	eq( strlen( $row['args_hash'] ), 64, 'args stored as a 64-char sha256' );
	ok( false === strpos( json_encode( $row ), $secret ), 'the password never reaches the audit row' );
	ok( false === strpos( json_encode( $row ), 'newbie@example.test' ), 'the email never reaches the audit row' );

	// Same arguments in a different order hash alike (keys are sorted).
	BT_MCP_Registry::execute_tool(
		array(
			'name'      => 'wp_create_user',
			'arguments' => array( 'password' => $secret, 'email' => 'newbie@example.test', 'username' => 'newbie' ),
		)
	);
	eq( last_audit()['args_hash'], $row['args_hash'], 'key order does not change args_hash' );

	// The hash input is bounded: 100 KB of content still hashes, and bytes
	// past the per-value cap do not change the hash.
	$hash = new ReflectionMethod( 'BT_MCP_Audit', 'hash_args' );
	$hash->setAccessible( true );
	$big = str_repeat( 'a', 100000 );
	$h1  = $hash->invoke( null, array( 'content' => $big ) );
	eq( strlen( $h1 ), 64, 'a 100KB arg still hashes to 64 chars' );
	eq( $hash->invoke( null, array( 'content' => $big . 'different-past-the-cap' ) ), $h1, 'bytes past the 1KB value cap do not change the hash' );
	eq( $hash->invoke( null, array( 'a' => 1, 'b' => 2 ) ), $hash->invoke( null, array( 'b' => 2, 'a' => 1 ) ), 'hash_args sorts keys' );
}

function test_dispatch_unknown_tool() {
	bt_mcp_test_reset();
	$result = BT_MCP_Registry::execute_tool( array( 'name' => 'wp_not_a_tool', 'arguments' => array() ) );
	code( $result, 'bt_mcp_unknown_tool', 'unknown tool refused' );
	eq( last_audit()['result'], 'error', 'unknown tool audited as error' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user_meta' ) );
	ok( ! empty( $info['ported'] ), 'get-tool-info reports the handler as ported' );
}

function test_strict_args() {
	bt_mcp_test_reset();
	code( BT_MCP_Registry::strict_args( array( 'id' => true ) ), 'bt_mcp_bad_id', 'bool id refused' );
	code( BT_MCP_Registry::strict_args( array( 'id' => '43.9' ) ), 'bt_mcp_bad_id', 'fractional id refused' );
	code( BT_MCP_Registry::strict_args( array( 'id' => -43 ) ), 'bt_mcp_bad_id', 'negative id refused' );
	code( BT_MCP_Registry::strict_args( array( 'post_id' => array( 43 ) ) ), 'bt_mcp_bad_id', 'list id refused' );
	code( BT_MCP_Registry::strict_args( array( 'id' => 43.0 ) ), 'bt_mcp_bad_id', 'float id refused' );
	code( BT_MCP_Registry::strict_args( array( 'title' => array( 'x' ) ) ), 'bt_mcp_bad_type', 'list title refused' );
	code( BT_MCP_Registry::strict_args( array( 'ids' => array( 1, true ) ) ), 'bt_mcp_bad_id', 'bool inside ids refused' );
	ok( true === BT_MCP_Registry::strict_args( array( 'id' => 43 ) ), 'clean int id passes' );
	ok( true === BT_MCP_Registry::strict_args( array( 'id' => '43' ) ), 'digit-string id passes' );
	ok( true === BT_MCP_Registry::strict_args( array( 'id' => 'search-2', 'title' => 'Hi' ) ), 'non-numeric string id passes' );
}

/* ------------------------------------------------------------------ */
/* Users: reads and create                                             */
/* ------------------------------------------------------------------ */

function test_users_list_get() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_list_users( array() );
	if ( is_wp_error( $out ) ) {
		ok( false, 'wp_list_users returned ' . $out->get_error_code() . ': ' . $out->get_error_message() );
		return;
	}
	eq( $out['total'], 3, 'list_users total' );
	eq( count( $out['users'] ), 3, 'list_users rows' );
	eq( $out['users'][0]['login'], 'brad', 'default order is by ID' );

	$out = bt_mcp_handle_wp_list_users( array( 'role' => 'editor' ) );
	eq( $out['total'], 1, 'role filter' );
	$out = bt_mcp_handle_wp_list_users( array( 'search' => 'sub@' ) );
	eq( $out['total'], 1, 'search filter' );
	code( bt_mcp_handle_wp_list_users( array( 'orderby' => 'user_pass' ) ), 'bt_mcp_bad_orderby', 'orderby allowlist' );
	code( bt_mcp_handle_wp_list_users( array( 'nope' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown argument refused' );

	$one = bt_mcp_handle_wp_get_user( array( 'id' => 2 ) );
	eq( $one['id'], 2, 'get_user by id' );
	ok( array_key_exists( 'application_passwords', $one ), 'detail includes an app-password count for an editable user' );
	code( bt_mcp_handle_wp_get_user( array( 'id' => 999 ) ), 'bt_mcp_not_found', 'missing user' );
	code( bt_mcp_handle_wp_get_user( array() ), 'bt_mcp_missing_id', 'missing id' );
	code( bt_mcp_handle_wp_get_user( array( 'id' => 0 ) ), 'bt_mcp_bad_id', 'zero id' );

	// Gate 1 is the catalog cap, so a caller without list_users is refused before
	// the handler runs — including for their own account (the handler's "self"
	// branch only matters once the coarse gate has passed).
	$GLOBALS['caps']['list_users'] = false;
	code( bt_mcp_handle_wp_get_user( array( 'id' => 2 ) ), 'bt_mcp_forbidden', 'gate 1 on another user' );
	code( bt_mcp_handle_wp_get_user( array( 'id' => 1 ) ), 'bt_mcp_forbidden', 'gate 1 applies to self too (catalog cap)' );
	$GLOBALS['caps']['list_users'] = true;
	$self = bt_mcp_handle_wp_get_user( array( 'id' => 1 ) );
	eq( $self['id'], 1, 'self reads with the cap' );
}

function test_user_create() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_create_user(
		array(
			'username'     => 'writer',
			'email'        => 'Writer@Example.test',
			'password'     => 'pass\\word',
			'role'         => 'author',
			'display_name' => 'A Writer',
			'description'  => '<b>hi</b><script>x</script>',
		)
	);
	if ( is_wp_error( $out ) ) {
		ok( false, 'wp_create_user returned ' . $out->get_error_code() . ': ' . $out->get_error_message() );
		return;
	}
	eq( $out['login'], 'writer', 'created login' );
	eq( $out['email'], 'writer@example.test', 'email lowercased' );
	eq( $out['roles'], array( 'author' ), 'role assigned' );
	ok( $out['verified'], 'create is read back and verified' );
	eq( get_userdata( $out['id'] )->display_name, 'A Writer', 'display name stored' );
	eq( get_userdata( $out['id'] )->description, '<b>hi</b>', 'description keeps safe markup and drops the script tag before the write' );

	code( bt_mcp_handle_wp_create_user( array( 'username' => 'brad', 'email' => 'x@example.test', 'password' => 'p' ) ), 'bt_mcp_user_exists', 'duplicate login' );
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'other', 'email' => 'brad@example.test', 'password' => 'p' ) ), 'bt_mcp_user_exists', 'duplicate email' );
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'other', 'email' => 'not-an-email', 'password' => 'p' ) ), 'bt_mcp_bad_email', 'invalid email' );
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'other', 'email' => 'o@example.test' ) ), 'bt_mcp_missing_password', 'no password and no email invitation' );
	// A role carrying a capability the caller does not hold is refused, even when
	// the role is in the editable list.
	$GLOBALS['caps']['manage_woocommerce'] = false;
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'shop1', 'email' => 'shop1@example.test', 'password' => 'p', 'role' => 'shop_manager' ) ), 'bt_mcp_role_above_caller', 'role above the caller is refused' );
	unset( $GLOBALS['caps']['manage_woocommerce'] );
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'other', 'email' => 'o@example.test', 'password' => 'p', 'role' => 'not_a_role' ) ), 'bt_mcp_bad_role', 'unknown role' );

	// Assigning administrator needs manage_options on top of promote_users.
	$GLOBALS['caps']['manage_options'] = false;
	code( bt_mcp_handle_wp_create_user( array( 'username' => 'other2', 'email' => 'o2@example.test', 'password' => 'p', 'role' => 'administrator' ) ), 'bt_mcp_forbidden', 'administrator needs manage_options' );
	$GLOBALS['caps']['manage_options'] = true;

	// send_email without a password creates an invited account.
	$out = bt_mcp_handle_wp_create_user( array( 'username' => 'invited', 'email' => 'invited@example.test', 'send_email' => true ) );
	ok( ! is_wp_error( $out ), 'send_email without a password is accepted' );
	eq( $out['notification'], 'new_user_email_sent', 'invitation reported' );
}

function test_user_update() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 2, 'email' => 'editor2@example.test', 'first_name' => 'Ed' ) );
	ok( $out['verified'], 'update verified' );
	eq( $out['email'], 'editor2@example.test', 'email changed' );
	eq( $out['first_name'], 'Ed', 'first name changed' );
	ok( in_array( 'user_email', $out['changed'], true ), 'changed lists the email' );

	code( bt_mcp_handle_wp_update_user( array( 'id' => 2, 'email' => 'editor2@example.test' ) ), 'bt_mcp_nothing_to_update', 'no-op update is refused' );
	code( bt_mcp_handle_wp_update_user( array( 'id' => 2, 'email' => 'brad@example.test' ) ), 'bt_mcp_user_exists', 'email taken by another account' );
	code( bt_mcp_handle_wp_update_user( array( 'id' => 1, 'role' => 'subscriber' ) ), 'bt_mcp_last_admin', 'the last administrator cannot be demoted' );

	// A password change is reported without echoing the password.
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 2, 'password' => 'newpass' ) );
	ok( in_array( 'password', $out['changed'], true ), 'password change reported' );
	ok( false === strpos( json_encode( $out ), 'newpass' ), 'the password is never returned' );
	ok( false !== strpos( $out['notification'], 'not emailed' ), 'the missing notification is disclosed' );

	// Role promotion to administrator is allowed for the pinned admin and verified.
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 2, 'role' => 'administrator' ) );
	eq( $out['roles'], array( 'administrator' ), 'role change applied and read back' );
	ok( $out['verified'], 'role change verified' );

	// A field WordPress rewrites is reported instead of being claimed as saved.
	$GLOBALS['mangle_user_field']['display_name'] = 'WordPress Rewrote This';
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 3, 'display_name' => 'Mine' ) );
	ok( ! $out['verified'], 'a mangled field fails verification' );
	ok( in_array( 'display_name', $out['mismatched'], true ), 'mismatched names the field' );
}

function test_user_delete() {
	bt_mcp_test_reset();
	seed_post( array( 'post_author' => 3 ) );

	code( bt_mcp_handle_wp_delete_user( array( 'id' => 3 ) ), 'bt_mcp_bad_args', 'delete without a content decision is refused' );
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 3, 'reassign' => 1, 'delete_content' => true ) ), 'bt_mcp_bad_args', 'both decisions refused' );
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 1, 'reassign' => 2 ) ), 'bt_mcp_self_delete', 'self-delete refused' );
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 1, 'delete_content' => true, 'network' => true ) ), 'bt_mcp_network_unsupported', 'network delete refused' );
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 3, 'reassign' => 999 ) ), 'bt_mcp_bad_reassign', 'unknown reassign target' );

	$out = bt_mcp_handle_wp_delete_user( array( 'id' => 3, 'reassign' => 2 ) );
	ok( $out['deleted'] && $out['verified'], 'delete verified' );
	eq( $out['content'], 'reassigned', 'content reassigned' );
	eq( (int) $out['previous']['id'], 3, 'previous account returned' );
	ok( false === get_userdata( 3 ), 'the account is gone' );

	// Deleting the last administrator is refused even with a content decision.
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 1, 'delete_content' => true ) ), 'bt_mcp_self_delete', 'self-delete wins over last-admin' );
	// The pinned admin need not be an administrator: the last-admin guard is on
	// the target, not the caller (a second admin may hold the pin on another site).
	$GLOBALS['users'][1]->roles = array( 'editor' );
	$GLOBALS['users'][2]->roles = array( 'administrator' );
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 2, 'reassign' => 1 ) ), 'bt_mcp_last_admin', 'the last administrator is refused' );
	$GLOBALS['users'][2]->roles = array( 'editor' );

	// WordPress refusing the delete is a 500, not a success.
	$GLOBALS['user_id'] = 1;
	$GLOBALS['delete_refuses'] = true;
	code( bt_mcp_handle_wp_delete_user( array( 'id' => 2, 'delete_content' => true ) ), 'bt_mcp_delete_failed', 'core refusal surfaces' );
}

/* ------------------------------------------------------------------ */
/* Users: meta                                                         */
/* ------------------------------------------------------------------ */

function test_user_meta_keys() {
	bt_mcp_test_reset();
	// The privilege-escalation keys have no leading underscore: this is the hole.
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'wp_capabilities', 'value' => array( 'administrator' => true ) ) ), 'bt_mcp_privilege_meta', 'wp_capabilities is refused' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'wp_user_level', 'value' => '10' ) ), 'bt_mcp_privilege_meta', 'wp_user_level is refused' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'wp_2_capabilities', 'value' => 'x' ) ), 'bt_mcp_privilege_meta', 'per-blog capabilities key is refused' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'session_tokens', 'value' => 'x' ) ), 'bt_mcp_protected_meta', 'session tokens refused' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => '_application_passwords', 'value' => 'x' ) ), 'bt_mcp_protected_meta', 'application passwords refused' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'w' . "\u{043E}" . 'rdpress_capabilities', 'value' => 'x' ) ), 'bt_mcp_meta_key_unsearchable', 'a look-alike key is refused by the printable-ASCII rule' );
	code( bt_mcp_handle_wp_get_user_meta( array( 'id' => 2, 'key' => 'wp_capabilities' ) ), 'bt_mcp_privilege_meta', 'reading wp_capabilities is refused' );

	// Bulk read: privileged and secret rows counted, not returned.
	$out = bt_mcp_handle_wp_get_user_meta( array( 'id' => 1 ) );
	ok( ! array_key_exists( 'session_tokens', $out['meta'] ), 'session tokens never returned' );
	ok( ! array_key_exists( '_application_passwords', $out['meta'] ), 'application passwords never returned' );
	ok( ! array_key_exists( 'wp_capabilities', $out['meta'] ), 'capability row never returned' );
	ok( $out['withheld'] >= 3, 'withheld counts the refused rows' );
	eq( $out['meta']['favourite_colour'], 'blue', 'ordinary meta is returned' );

	// Object check: another user's meta needs edit_user.
	$GLOBALS['caps']['edit_users'] = false;
	code( bt_mcp_handle_wp_get_user_meta( array( 'id' => 2 ) ), 'bt_mcp_forbidden', 'foreign meta read needs edit_user' );
	$GLOBALS['caps']['edit_users'] = true;
}

function test_user_meta_write() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'twitter', 'value' => 'C:\\path\\to' ) );
	ok( $out['verified'], 'meta write verified' );
	eq( $out['value'], 'C:\\path\\to', 'backslashes survive the single slash' );
	eq( get_user_meta( 2, 'twitter', true ), 'C:\\path\\to', 'the database holds the literal value' );
	eq( $out['existed'], false, 'first write reports existed=false' );
	ok( $out['changed'], 'first write reports changed' );

	$out = bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'colours', 'value' => array( 'red', 'blue' ) ) );
	eq( get_user_meta( 2, 'colours', true ), array( 'red', 'blue' ), 'arrays round-trip' );

	// A value WordPress rewrites is restored and the call fails.
	$GLOBALS['mangle_meta']['nickname'] = 'mangled';
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'nickname', 'value' => 'mine' ) ), 'bt_mcp_write_mismatch', 'mismatch fails the call' );
	ok( metadata_exists( 'user', 2, 'nickname' ) === false, 'a new key that mismatched is removed again' );

	$out = bt_mcp_handle_wp_delete_user_meta( array( 'id' => 2, 'key' => 'twitter' ) );
	ok( $out['deleted'] && $out['verified'], 'delete verified' );
	eq( $out['previous'], 'C:\\path\\to', 'previous value returned for recovery' );
	ok( ! metadata_exists( 'user', 2, 'twitter' ), 'row gone' );

	$out = bt_mcp_handle_wp_delete_user_meta( array( 'id' => 2, 'key' => 'never_existed' ) );
	ok( false === $out['deleted'] && false === $out['existed'], 'deleting a missing key is a truthful no-op' );
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'obj', 'value' => new stdClass() ) ), 'bt_mcp_bad_value', 'objects refused' );
}

/* ------------------------------------------------------------------ */
/* Plugins                                                             */
/* ------------------------------------------------------------------ */

function test_plugins_list() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_list_plugins( array() );
	eq( $out['total'], 4, 'all plugins listed' );
	eq( $out['plugins'][0]['file'], 'akismet/akismet.php', 'sorted by directory' );
	ok( $out['plugins'][0]['active'], 'akismet active' );
	eq( $out['plugins'][0]['update_available'], false, 'no update without an offer' );

	$out = bt_mcp_handle_wp_list_plugins( array( 'status' => 'inactive' ) );
	eq( $out['total'], 3, 'inactive filter' );
	$out = bt_mcp_handle_wp_list_plugins( array( 'search' => 'woo' ) );
	eq( $out['total'], 2, 'search filter' );
	code( bt_mcp_handle_wp_list_plugins( array( 'status' => 'bogus' ) ), 'bt_mcp_bad_status', 'status allowlist' );

	$stored = new stdClass();
	$stored->last_checked = time() - 60;
	$stored->response     = array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8' ) );
	set_site_transient( 'update_plugins', $stored );
	$out = bt_mcp_handle_wp_list_plugins( array( 'status' => 'update-available' ) );
	eq( $out['total'], 1, 'update-available filter' );
	eq( $out['plugins'][0]['new_version'], '1.8', 'offer version reported' );

	$updates = bt_mcp_handle_wp_list_plugin_updates( array() );
	eq( $updates['count'], 1, 'list_plugin_updates count' );
	eq( $updates['stale'], false, 'fresh check is not stale' );
	code( bt_mcp_handle_wp_list_plugin_updates( array( 'x' => 1 ) ), 'bt_mcp_unsupported_arg', 'read tool takes no arguments' );
}

function test_plugins_toggle() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'akismet/akismet.php' ) );
	ok( true === $out['activated'] && false === $out['changed'], 'already active is a truthful no-op' );

	$out = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	eq( $out['changed'], true, 'activation reports a change' );
	ok( is_plugin_active( 'hello-dolly/hello.php' ), 'plugin is active after the call' );
	ok( $out['verified'], 'activation verified' );
	ok( ! isset( get_option( 'recently_activated' )['hello-dolly/hello.php'] ), 'recently_activated row cleared' );

	code( bt_mcp_handle_wp_activate_plugin( array( 'plugin' => '/var/www/wp-content/plugins/akismet/akismet.php' ) ), 'bt_mcp_bad_plugin', 'absolute path refused' );
	code( bt_mcp_handle_wp_activate_plugin( array( 'plugin' => '../akismet/akismet.php' ) ), 'bt_mcp_bad_plugin', 'traversal refused' );
	code( bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'akismet' ) ), 'bt_mcp_bad_plugin', 'directory refused' );
	code( bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'nope/nope.php' ) ), 'bt_mcp_plugin_not_found', 'unknown plugin' );

	// Activation that leaves the plugin inactive is not reported as success.
	$GLOBALS['plugin_activate_noop']['hello-dolly/hello.php'] = true;
	deactivate_plugins( array( 'hello-dolly/hello.php' ) );
	$out = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	eq( $out['activated'], false, 'unverified activation is not claimed' );
	eq( $out['error'], 'bt_mcp_activate_unverified', 'unverified activation names the code' );
	unset( $GLOBALS['plugin_activate_noop']['hello-dolly/hello.php'] );

	$out = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	ok( in_array( 'hello-dolly/hello.php', $GLOBALS['active_plugins'], true ), 'activated again for the next assertions' );

	// Deactivation.
	$out = bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	ok( $out['deactivated'] && $out['changed'], 'deactivation verified' );
	$out = bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	ok( false === $out['changed'], 'already inactive is a no-op' );

	code( bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'woocommerce/woocommerce.php' ) ), 'bt_mcp_required_by', 'a plugin another plugin requires is not deactivated' );

	// Self-deactivation is refused even though the path is valid.
	$GLOBALS['plugins']['bt-mcp/bt-mcp.php'] = array( 'Name' => 'BT-MCP', 'Version' => '0.1.0', 'RequiresPlugins' => '' );
	code( bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'bt-mcp/bt-mcp.php' ) ), 'bt_mcp_self_deactivate', 'self-deactivation refused' );
}

function test_plugins_update() {
	bt_mcp_test_reset();
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) ), 'bt_mcp_no_update', 'no stored offer' );

	$stored = new stdClass();
	$stored->last_checked = time();
	$stored->response     = array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8' ) );
	set_site_transient( 'update_plugins', $stored );

	$out = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	eq( $out['old_version'], '1.7.2', 'old version reported' );
	eq( $out['new_version'], '1.8', 'new version read back from the plugin header' );
	eq( $out['offered'], '1.8', 'offer reported' );
	ok( $out['verified'], 'update verified' );
	ok( false === strpos( implode( ' ', $out['messages'] ), 'SECRETVALUE' ), 'upgrader message URLs are redacted' );

	// An upgrade whose installed version does not move is reported, not claimed.
	$stored->response = array( 'hello-dolly/hello.php' => array( 'new_version' => '1.9' ) );
	set_site_transient( 'update_plugins', $stored );
	$GLOBALS['mangle_upgrade_version'] = '1.8';
	$out = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	ok( false === $out['updated'] && false === $out['verified'], 'a version that did not move is not claimed as updated' );
	unset( $GLOBALS['mangle_upgrade_version'] );
	$stored->response = array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8' ) );
	set_site_transient( 'update_plugins', $stored );

	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php', 'package' => 'https://evil.test/x.zip' ) ), 'bt_mcp_unsupported_arg', 'package URL refused by name' );
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php', 'slug' => 'akismet' ) ), 'bt_mcp_unsupported_arg', 'third-party slug refused' );

	$stored->response = array( 'hello-dolly/hello.php' => array( 'new_version' => '1.9' ) );
	set_site_transient( 'update_plugins', $stored );
	$GLOBALS['file_mods_allowed'] = false;
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) ), 'bt_mcp_file_mods_disabled', 'DISALLOW_FILE_MODS refused' );
	$GLOBALS['file_mods_allowed'] = true;

	$GLOBALS['filesystem_method'] = 'ftpext';
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) ), 'bt_mcp_filesystem_unavailable', 'non-direct filesystem refused' );
	$GLOBALS['filesystem_method'] = 'direct';

	$GLOBALS['plugins']['bt-mcp/bt-mcp.php'] = array( 'Name' => 'BT-MCP', 'Version' => '0.1.0', 'RequiresPlugins' => '' );
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'bt-mcp/bt-mcp.php' ) ), 'bt_mcp_self_update', 'self-update refused' );
}

function bt_mcp_test_wporg( $slug, $over = array() ) {
	$GLOBALS['wporg'][ $slug ] = array_merge(
		array(
			'name' => 'Plugin ' . $slug, 'slug' => $slug, 'version' => '2.0', 'requires' => '6.0', 'requires_php' => '7.4', 'tested' => '7.2',
			'active_installs' => 5000, 'last_updated' => '2026-12-01', 'download_link' => 'https://downloads.wordpress.org/plugin/' . $slug . '.2.0.zip',
		),
		$over
	);
}

function test_plugins_install() {
	bt_mcp_test_reset();
	$GLOBALS['install_calls'] = array();
	bt_mcp_test_wporg( 'good-forms' );
	$h = 'bt_mcp_handle_wp_install_plugin';

	$p = $h( array( 'slug' => 'good-forms' ) );
	ok( is_array( $p ) && true === $p['dry_run'] && true === $p['would_install'], 'install previews by default' );
	eq( $p['active_installs'], 5000, 'preview shows installs' );
	eq( $GLOBALS['install_calls'], array(), 'preview downloads nothing' );

	foreach ( array( 'https://evil.test/x.zip', '../x', 'Good-Forms', 'a/b', 'x.zip', '-x', '' ) as $bad ) {
		$r = $h( array( 'slug' => $bad, 'dry_run' => false ) );
		ok( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'bt_mcp_bad_slug', 'bt_mcp_missing_args' ), true ), 'slug refused: ' . $bad );
	}
	code( $h( array( 'slug' => 'good-forms', 'package' => 'https://evil.test/x.zip' ) ), 'bt_mcp_unsupported_arg', 'package argument refused by name' );
	code( $h( array( 'slug' => 'nope-nope', 'dry_run' => false ) ), 'bt_mcp_not_in_directory', 'unknown slug' );
	code( $h( array( 'slug' => 'akismet', 'dry_run' => false ) ), 'bt_mcp_already_installed', 'already installed' );

	foreach ( array( 'http://downloads.wordpress.org/plugin/bad-src.zip', 'https://downloads.wordpress.org.evil.test/plugin/bad-src.zip', 'https://evil.test/plugin/bad-src.zip', 'https://u:p@downloads.wordpress.org/plugin/bad-src.zip', 'https://downloads.wordpress.org/theme/bad-src.zip', 'https://downloads.wordpress.org:8443/plugin/bad-src.zip', '' ) as $link ) {
		bt_mcp_test_wporg( 'bad-src', array( 'download_link' => $link ) );
		code( $h( array( 'slug' => 'bad-src', 'dry_run' => false ) ), 'bt_mcp_untrusted_package', 'download link refused: ' . $link );
	}
	bt_mcp_test_wporg( 'swap-me', array( 'slug' => 'other-plugin' ) );
	code( $h( array( 'slug' => 'swap-me', 'dry_run' => false ) ), 'bt_mcp_untrusted_package', 'directory answered for another slug' );
	bt_mcp_test_wporg( 'needs-new', array( 'requires' => '99.0' ) );
	$GLOBALS['wp_version'] = '7.2';
	code( $h( array( 'slug' => 'needs-new', 'dry_run' => false ) ), 'bt_mcp_incompatible', 'WordPress too old' );
	bt_mcp_test_wporg( 'needs-php', array( 'requires_php' => '99.0' ) );
	code( $h( array( 'slug' => 'needs-php', 'dry_run' => false ) ), 'bt_mcp_incompatible', 'PHP too old' );
	$GLOBALS['file_mods_allowed'] = false;
	code( $h( array( 'slug' => 'good-forms', 'dry_run' => false ) ), 'bt_mcp_file_mods_disabled', 'DISALLOW_FILE_MODS refused' );
	$GLOBALS['file_mods_allowed'] = true;
	$GLOBALS['filesystem_method'] = 'ftpext';
	code( $h( array( 'slug' => 'good-forms', 'dry_run' => false ) ), 'bt_mcp_filesystem_unavailable', 'no direct filesystem' );
	$GLOBALS['filesystem_method'] = 'direct';
	eq( $GLOBALS['install_calls'], array(), 'no refused call reached the installer' );

	$GLOBALS['install_fails'] = true;
	$r = $h( array( 'slug' => 'good-forms', 'dry_run' => false ) );
	code( $r, 'bt_mcp_install_failed', 'installer failure reported' );
	ok( false === strpos( $r->get_error_message(), 'SECRETVALUE' ), 'installer URL redacted' );
	unset( $GLOBALS['install_fails'] );
	$GLOBALS['install_noop'] = true;
	code( $h( array( 'slug' => 'good-forms', 'dry_run' => false ) ), 'bt_mcp_install_failed', 'an install that leaves nothing behind is not claimed' );
	unset( $GLOBALS['install_noop'] );

	$r = $h( array( 'slug' => 'good-forms', 'dry_run' => false ) );
	ok( is_array( $r ) && true === $r['installed'] && true === $r['verified'], 'installed and read back' );
	eq( $r['plugin'], 'good-forms/good-forms.php', 'installed file reported' );
	eq( $r['version'], '2.0.1', 'version read from the installed header' );
	eq( $r['active'], false, 'not activated unless asked' );
	bt_mcp_test_wporg( 'auto-on' );
	$r = $h( array( 'slug' => 'auto-on', 'activate' => true, 'dry_run' => false ) );
	ok( is_array( $r ) && true === $r['active'] && is_plugin_active( 'auto-on/auto-on.php' ), 'activate true turns it on' );

	// Policy: previews are free, acting calls wait in Safe and Smart, run in YOLO.
	$act = array( 'slug' => 'good-forms', 'dry_run' => false );
	ok( false === BT_MCP_Capabilities::parks( 'wp_install_plugin', array( 'slug' => 'good-forms' ) ), 'preview never waits' );
	foreach ( array( 'safe', 'smart' ) as $mode ) {
		$GLOBALS['options']['bt_mcp_mode'] = $mode;
		$v = BT_MCP_Capabilities::parks( 'wp_install_plugin', $act );
		eq( is_array( $v ) ? $v['rule'] : $v, 'I1', $mode . ': install waits for the owner' );
	}
	$GLOBALS['options']['bt_mcp_mode']     = 'yolo';
	$GLOBALS['options']['bt_mcp_yolo_ack'] = array( 'user_id' => 1, 'time' => 1700000000 );
	eq( BT_MCP_Capabilities::parks( 'wp_install_plugin', $act ), false, 'yolo: install runs' );
	unset( $GLOBALS['options']['bt_mcp_mode'], $GLOBALS['options']['bt_mcp_yolo_ack'] );
}

function bt_mcp_test_backup_set( $age, $entities ) {
	$all = array_fill_keys( bt_mcp_snapshot_entities(), false );
	return array( 'timestamp' => time() - $age, 'entities' => array_merge( $all, array_fill_keys( $entities, true ) ), 'label' => '', 'service' => array(), 'always_keep' => false, 'created_by_version' => '', 'files' => array() );
}

function test_plugins_delete() {
	bt_mcp_test_reset();
	$GLOBALS['delete_calls'] = array();
	$h   = 'bt_mcp_handle_wp_delete_plugin';
	$old = array( 'plugin' => 'hello-dolly/hello.php' );
	$act = $old + array( 'dry_run' => false );

	$p = $h( $old );
	ok( is_array( $p ) && true === $p['dry_run'] && true === $p['would_delete'], 'delete previews by default' );
	eq( $GLOBALS['delete_calls'], array(), 'preview deletes nothing' );
	code( $h( array( 'plugin' => 'akismet/akismet.php', 'dry_run' => false ) ), 'bt_mcp_plugin_active', 'active plugin refused' );
	code( $h( array( 'plugin' => 'woocommerce/woocommerce.php', 'dry_run' => false ) ), 'bt_mcp_required_by', 'required plugin refused' );
	code( $h( array( 'plugin' => '../x/x.php', 'dry_run' => false ) ), 'bt_mcp_bad_plugin', 'traversal refused' );
	code( $h( array( 'plugin' => 'nope/nope.php', 'dry_run' => false ) ), 'bt_mcp_plugin_not_found', 'unknown plugin' );
	code( $h( $act + array( 'force' => true ) ), 'bt_mcp_unsupported_arg', 'force refused by name' );
	$GLOBALS['plugins']['bt-mcp/bt-mcp.php']           = array( 'Name' => 'Second Shift MCP', 'Version' => '1.1.0', 'RequiresPlugins' => '' );
	$GLOBALS['plugins']['mcp-adapter/mcp-adapter.php'] = array( 'Name' => 'MCP Adapter', 'Version' => '0.7.4', 'RequiresPlugins' => '' );
	code( $h( array( 'plugin' => 'bt-mcp/bt-mcp.php', 'dry_run' => false ) ), 'bt_mcp_self_delete', 'self refused' );
	code( $h( array( 'plugin' => 'mcp-adapter/mcp-adapter.php', 'dry_run' => false ) ), 'bt_mcp_self_delete', 'MCP Adapter refused' );

	// No backup plugin: unattended deletes are refused.
	$GLOBALS['options']['bt_mcp_mode']     = 'yolo';
	$GLOBALS['options']['bt_mcp_yolo_ack'] = array( 'user_id' => 1, 'time' => 1700000000 );
	code( $h( $act ), 'bt_mcp_snapshot_unavailable', 'yolo with no backup plugin refuses' );
	eq( BT_MCP_Capabilities::parks( 'wp_delete_plugin', $act ), false, 'yolo: delete does not wait for the owner' );
	unset( $GLOBALS['options']['bt_mcp_mode'], $GLOBALS['options']['bt_mcp_yolo_ack'] );
	$v = BT_MCP_Capabilities::parks( 'wp_delete_plugin', $act );
	eq( is_array( $v ) ? $v['rule'] : $v, 'I2', 'smart: delete waits for the owner' );

	// The backup rule: finished, under 24 hours old, holding db and plugins.
	$prov = new class() extends BT_MCP_Snapshot_Provider_Core {
		public $rows = array();
		public function features() {
			return array( 'full_snapshots' => true, 'restore' => true, 'update_rollback' => true, 'note' => '' );
		}
		public function sets() {
			return $this->rows;
		}
	};
	ok( '' === bt_mcp_plugins_delete_backup( $prov ), 'no backup' );
	$prov->rows = array( 'aaaaaa' => bt_mcp_test_backup_set( 90000, array( 'db', 'plugins' ) ) );
	ok( '' === bt_mcp_plugins_delete_backup( $prov ), 'a backup over 24 hours old does not count' );
	$prov->rows = array( 'bbbbbb' => bt_mcp_test_backup_set( 60, array( 'db' ) ) );
	ok( '' === bt_mcp_plugins_delete_backup( $prov ), 'a database-only backup does not count' );
	$prov->rows = array( 'cccccc' => bt_mcp_test_backup_set( 60, array( 'db', 'plugins' ) ) );
	eq( bt_mcp_plugins_delete_backup( $prov ), 'cccccc', 'a recent full backup counts' );

	$GLOBALS['delete_fails'] = true;
	code( $h( $act ), 'bt_mcp_delete_failed', 'a failed delete is reported' );
	unset( $GLOBALS['delete_fails'] );
	$r = $h( $act );
	ok( is_array( $r ) && true === $r['deleted'] && true === $r['verified'], 'deleted and verified' );
	ok( ! isset( $GLOBALS['plugins']['hello-dolly/hello.php'] ), 'plugin is gone' );
}

function test_plugin_settings() {
	bt_mcp_test_reset();
	$GLOBALS['options']['rank_math_title']        = 'My %title%';
	$GLOBALS['options']['rank_math_api_key']      = 'abcd1234efgh5678';
	$GLOBALS['options']['rank_math_connect_token'] = str_repeat( 'A1b2C3d4', 5 );
	$GLOBALS['options']['rank_math_nested']       = array( 'client_secret' => 'shhh', 'mode' => 'auto' );
	$GLOBALS['options']['_transient_rank_math_x'] = 'skip me';
	$GLOBALS['options']['bt_mcp_admin_user']      = 1;

	$out = bt_mcp_handle_wp_get_plugin_settings( array( 'plugin_slug' => 'rank-math' ) );
	ok( isset( $out['options']['rank_math_title'] ), 'slug lookup finds the dash-to-underscore rows' );
	eq( $out['options']['rank_math_api_key'], '[REDACTED]', 'secret-named option redacted' );
	eq( $out['options']['rank_math_connect_token'], '[REDACTED]', 'token-shaped value redacted' );
	eq( $out['options']['rank_math_nested']['client_secret'], '[REDACTED]', 'nested secret redacted' );
	eq( $out['options']['rank_math_nested']['mode'], 'auto', 'ordinary nested value kept' );
	ok( ! isset( $out['options']['_transient_rank_math_x'] ), 'transients skipped' );
	ok( ! isset( $out['options']['bt_mcp_admin_user'] ), 'our own rows are never returned' );
	ok( in_array( 'rank_math_api_key', $out['redacted'], true ), 'redaction is disclosed' );

	code( bt_mcp_handle_wp_get_plugin_settings( array( 'plugin_slug' => 'admin' ) ), 'bt_mcp_core_option_prefix', 'a core prefix is refused' );
	code( bt_mcp_handle_wp_get_plugin_settings( array( 'plugin_slug' => 'site' ) ), 'bt_mcp_core_option_prefix', 'site prefix refused' );
	code( bt_mcp_handle_wp_get_plugin_settings( array() ), 'bt_mcp_missing_args', 'no slug and no names refused' );

	$out = bt_mcp_handle_wp_get_plugin_settings( array( 'options' => array( 'rank_math_title', 'siteurl', 'bt_mcp_admin_user', 'no-such option' ) ) );
	eq( $out['options']['rank_math_title'], 'My %title%', 'explicit name read' );
	eq( $out['refused']['siteurl'], 'bt_mcp_core_option_prefix', 'core name refused in names mode' );
	eq( $out['refused']['bt_mcp_admin_user'], 'bt_mcp_not_a_plugin_option', 'own row refused in names mode' );

	$out = bt_mcp_handle_wp_get_plugin_settings( array( 'plugin_slug' => 'rank_math', 'options' => array( 'akismet_key' ) ) );
	eq( $out['refused']['akismet_key'], 'bt_mcp_outside_slug', 'a name outside the slug is refused' );

	// Our own rows are excluded in SQL, not just filtered in PHP: a slug
	// whose variant matches our prefix must still see nothing of ours.
	$GLOBALS['options']['bt_mcp_sneaky_probe'] = 'x';
	$own = bt_mcp_handle_wp_get_plugin_settings( array( 'plugin_slug' => 'bt-mcp' ) );
	ok( ! isset( $own['options']['bt_mcp_sneaky_probe'] ), 'a slug variant matching our prefix cannot read our rows' );
	ok( false !== strpos( end( $GLOBALS['wpdb']->queries ), 'NOT LIKE' ), 'the own-rows exclusion happens in SQL' );
	unset( $GLOBALS['options']['bt_mcp_sneaky_probe'] );
}

/* ------------------------------------------------------------------ */
/* Site settings                                                       */
/* ------------------------------------------------------------------ */

function test_site_get() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_get_site_settings( array() );
	eq( $out['settings']['blogname'], 'Test Site', 'blogname read' );
	eq( $out['settings']['admin_email'], 'admin@example.test', 'admin email read' );
	ok( in_array( 'blogname', $out['writable'], true ), 'blogname is writable' );
	ok( in_array( 'siteurl', $out['readonly'], true ), 'siteurl is readonly' );
	ok( in_array( 'default_role', $out['readonly'], true ), 'default_role is readonly' );
	ok( ! array_key_exists( 'auth_key', $out['settings'] ), 'no secret option is in the allowlist' );
	$GLOBALS['caps']['manage_options'] = false;
	code( bt_mcp_handle_wp_get_site_settings( array() ), 'bt_mcp_forbidden', 'gate 2 needs manage_options' );
}

function test_site_update() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'New Name', 'posts_per_page' => 12 ) );
	ok( $out['verified'], 'settings update verified' );
	eq( $out['saved']['blogname'], 'New Name', 'saved reflects the stored value' );
	eq( get_option( 'blogname' ), 'New Name', 'option written' );
	eq( $out['previous']['blogname'], 'Test Site', 'previous value returned' );
	eq( $out['unchanged'], array(), 'both fields changed' );

	$out = bt_mcp_handle_wp_update_site_settings( array( 'settings' => array( 'blogdescription' => 'Tagline' ) ) );
	eq( get_option( 'blogdescription' ), 'Tagline', 'settings object accepted' );

	$out = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'New Name' ) );
	ok( false === $out['updated'], 'a no-op reports updated=false' );
	eq( $out['unchanged'], array( 'blogname' ), 'no-op field listed as unchanged' );

	$out = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => "Brad's Blog & More" ) );
	ok( $out['verified'], 'ampersand title accepted the way core stores it' );
	eq( html_entity_decode( get_option( 'blogname' ), ENT_QUOTES, 'UTF-8' ), "Brad's Blog & More", 'stored value decodes to the sent title' );
	bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'New Name' ) );

	code( bt_mcp_handle_wp_update_site_settings( array( 'siteurl' => 'https://evil.test' ) ), 'bt_mcp_nothing_to_update', 'readonly option refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'blogname' => '' ) ), 'bt_mcp_bad_value', 'empty blogname refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'admin_email' => 'nope' ) ), 'bt_mcp_bad_email', 'invalid admin email refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'timezone_string' => 'Mars/Olympus' ) ), 'bt_mcp_bad_timezone', 'unknown timezone refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'timezone_string' => 'America/New_York', 'gmt_offset' => -5 ) ), 'bt_mcp_conflicting_args', 'timezone plus offset refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'show_on_front' => 'page' ) ), 'bt_mcp_bad_page_on_front', 'page front without a page refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'page_on_front' => 12345 ) ), 'bt_mcp_bad_page', 'non-page front page refused' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'not_an_option' => 'x' ) ), 'bt_mcp_unsupported_arg', 'unknown option refused by name' );
	code( bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'A', 'settings' => array( 'blogname' => 'B' ) ) ), 'bt_mcp_conflicting_args', 'duplicate addressing refused' );

	// A value WordPress rewrites is rolled back, including earlier writes.
	$GLOBALS['mangle_option']['blogdescription'] = 'mangled';
	$result = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'Second', 'blogdescription' => 'Mine' ) );
	code( $result, 'bt_mcp_write_mismatch', 'mismatch fails the call' );
	eq( get_option( 'blogname' ), 'New Name', 'the earlier option in the same call was restored' );
	eq( get_option( 'blogdescription' ), 'Tagline', 'the failing option was restored' );
}

function test_permalink_get() {
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_get_permalink_structure( array() );
	eq( $out['permalink_structure'], '/%postname%/', 'structure read' );
	eq( $out['plain'], false, 'not plain' );
	eq( $out['tokens'], array( '%postname%' ), 'tokens reported' );
	ok( $out['rewrite_rules_stored'], 'stored rules reported' );

	update_option( 'permalink_structure', '' );
	$out = bt_mcp_handle_wp_get_permalink_structure( array() );
	ok( $out['plain'], 'empty structure means plain' );
	code( bt_mcp_handle_wp_get_permalink_structure( array( 'x' => 1 ) ), 'bt_mcp_unsupported_arg', 'read tool takes no arguments' );
}

function test_permalink_update() {
	bt_mcp_test_reset();
	$GLOBALS['flush_calls'] = array();
	bt_mcp_test_add_post( 501, array( 'post_name' => 'hello', 'post_date' => '2026-03-04 05:06:07' ) );
	$GLOBALS['post_terms'][501] = array( 'news' => 7 );

	// The corruption this tool exists to avoid: sanitize_text_field eats "%ca".
	ok( '%category%' !== sanitize_text_field( '/%category%/%postname%/' ), 'the stub models the sanitizer bug' );
	eq( bt_mcp_site_permalink_clean( '/%category%/%postname%/' ), '/%category%/%postname%/', 'the permalink sanitizer keeps %category%' );

	$out = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%category%/%postname%/', 'dry_run' => true ) );
	eq( $out['state'], 'dry_run', 'dry run reports its state' );
	eq( $out['previous'], '/%postname%/', 'dry run reports the current structure' );
	eq( get_option( 'permalink_structure' ), '/%postname%/', 'dry run wrote nothing' );
	eq( $GLOBALS['flush_calls'], array(), 'dry run flushed nothing' );
	eq( $out['sample_urls'][0]['proposed_url'], 'https://example.test/news/hello/', 'dry run projects the new URL' );

	$array_dry = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%category%/%postname%/', 'dry_run' => array( 'preview' ) ) );
	eq( $array_dry['state'], 'dry_run', 'a non-empty array dry_run still previews' );
	eq( get_option( 'permalink_structure' ), '/%postname%/', 'array dry run wrote nothing' );
	eq( $GLOBALS['flush_calls'], array(), 'array dry run flushed nothing' );

	$out = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%category%/%postname%/' ) );
	ok( $out['verified'], 'permalink update verified' );
	eq( $out['current'], '/%category%/%postname%/', 'structure stored intact' );
	eq( $out['previous'], '/%postname%/', 'previous structure returned' );
	eq( $GLOBALS['flush_calls'], array( false ), 'one soft flush, no hard flush (.htaccess untouched)' );
	ok( $out['sample_urls'][0]['proposed_url'] === 'https://example.test/news/hello/', 'post-write sample URL matches' );

	code( bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => 'no-leading-slash/%postname%/' ) ), 'bt_mcp_bad_structure', 'missing leading slash refused' );
	code( bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%tegory%/%postname%/' ) ), 'bt_mcp_bad_structure', 'a mangled token is refused' );
	code( bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/archive/' ) ), 'bt_mcp_bad_structure', 'a structure with no token is refused' );
	code( bt_mcp_handle_wp_update_permalink_structure( array() ), 'bt_mcp_missing_args', 'structure required' );
	code( bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%postname%/', 'category_base' => '../x' ) ), 'bt_mcp_bad_structure', 'traversal in a base refused' );

	$out = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '', 'category_base' => 'topics' ) );
	eq( $out['current'], '', 'empty structure means plain permalinks' );
	eq( $out['bases']['category_base'], 'topics', 'category base written' );
	ok( $out['plain'], 'plain flag reported' );

	$GLOBALS['mangle_option']['permalink_structure'] = '/%year%/%postname%/';
	$result = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%postname%/' ) );
	code( $result, 'bt_mcp_write_mismatch', 'a rewritten structure fails the call' );
	eq( get_option( 'permalink_structure' ), '', 'the previous structure was restored' );
}

/* ------------------------------------------------------------------ */
/* Sonnet spot-check fixes                                             */
/* ------------------------------------------------------------------ */

function test_sonnet_fixes() {
	bt_mcp_test_reset();

	// --- D-REST: case-insensitive credential guard, allowlist, strict confirm.
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/users/me/Application-Passwords', 'params' => array( 'name' => 'x' ) ) ), 'bt_mcp_credential_refused', 'mixed-case app-password write refused' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/users/me/APPLICATION-PASSWORDS' ) ), 'bt_mcp_credential_refused', 'upper-case app-password read refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/Settings', 'params' => array( 'url' => 'https://evil.test' ) ) ), 'bt_mcp_setting_refused', 'mixed-case settings url refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/settings/', 'params' => array( 'blogname' => 'X' ) ) ), 'bt_mcp_route_refused', 'settings otherwise hard-denied' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/users/2', 'method' => 'PUT', 'params' => array( 'roles' => array( 'administrator' ) ) ) ), 'bt_mcp_route_refused', 'users route refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/Users/2', 'method' => 'PUT', 'params' => array() ) ), 'bt_mcp_route_refused', 'mixed-case users route refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/plugins', 'params' => array( 'slug' => 'x' ) ) ), 'bt_mcp_route_refused', 'plugins route refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/themes/x', 'method' => 'PUT' ) ), 'bt_mcp_route_refused', 'themes route refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/book', 'params' => array() ) ), 'bt_mcp_route_refused', 'a collection outside the allowlist is refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts/1', 'method' => 'DELETE', 'confirm' => 'false' ) ), 'bt_mcp_confirm_required', 'confirm must be boolean true, not the string "false"' );
	$dry = bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/Posts', 'params' => array( 'title' => 'T' ), 'dry_run' => true ) );
	eq( $dry['dry_run'], true, 'allowlisted collection matches case-insensitively' );

	// --- D-UPD-USER: add/remove roles are applied and reported truthfully.
	bt_mcp_test_reset();
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 2, 'add_roles' => array( 'author' ) ) );
	ok( ! is_wp_error( $out ) && $out['verified'], 'add_roles verified' );
	$roles = (array) get_userdata( 2 )->roles;
	sort( $roles );
	eq( $roles, array( 'author', 'editor' ), 'add_roles really added the role' );
	ok( in_array( 'roles', $out['changed'], true ), 'changed lists roles' );
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 2, 'remove_roles' => array( 'author' ) ) );
	eq( array_values( (array) get_userdata( 2 )->roles ), array( 'editor' ), 'remove_roles really removed the role' );
	code( bt_mcp_handle_wp_update_user( array( 'id' => 2, 'add_roles' => array( 'editor' ) ) ), 'bt_mcp_nothing_to_update', 'adding a role already held is a reported no-op, not a success' );
	code( bt_mcp_handle_wp_update_user( array( 'id' => 1, 'remove_roles' => array( 'administrator' ) ) ), 'bt_mcp_last_admin', 'last-admin guard sees remove_roles' );
	code( bt_mcp_handle_wp_update_user( array( 'id' => 2, 'role' => 'author', 'add_roles' => array( 'subscriber' ) ) ), 'bt_mcp_bad_args', 'role plus add_roles refused' );
	$out = bt_mcp_handle_wp_update_user( array( 'id' => 3, 'roles' => array( 'author', 'subscriber' ) ) );
	ok( ! is_wp_error( $out ) && $out['verified'] && $out['updated'], 'set with several roles applies and verifies' );
	$roles = (array) get_userdata( 3 )->roles;
	sort( $roles );
	eq( $roles, array( 'author', 'subscriber' ), 'set stored every role' );

	// --- wp_create_user applies and verifies every role.
	$out = bt_mcp_handle_wp_create_user( array( 'username' => 'multi', 'email' => 'multi@example.test', 'password' => 'p', 'roles' => array( 'author', 'subscriber' ) ) );
	ok( ! is_wp_error( $out ) && $out['verified'], 'multi-role create verified' );
	$roles = (array) get_userdata( $out['id'] )->roles;
	sort( $roles );
	eq( $roles, array( 'author', 'subscriber' ), 'create applied all roles' );

	// --- D-UMETA: edge whitespace cannot reach the protected row.
	code( bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'wp_capabilities ', 'value' => 'x' ) ), 'bt_mcp_meta_key_unsearchable', 'trailing-space capabilities key refused (write)' );
	code( bt_mcp_handle_wp_delete_user_meta( array( 'id' => 2, 'key' => 'wp_capabilities ' ) ), 'bt_mcp_meta_key_unsearchable', 'trailing-space capabilities key refused (delete)' );
	code( bt_mcp_handle_wp_get_user_meta( array( 'id' => 2, 'key' => ' wp_user_level' ) ), 'bt_mcp_meta_key_unsearchable', 'leading-space key refused (read)' );
	ok( 'bt_mcp_privilege_meta' === bt_mcp_users_meta_key_code( 'wp_capabilities' ), 'plain capabilities key still a privilege key' );

	// --- D-UMETA-2: scalar comparison.
	ok( bt_mcp_users_same( 5, '5' ), 'int 5 equals stored "5"' );
	ok( bt_mcp_users_same( true, '1' ), 'bool true equals stored "1"' );
	ok( bt_mcp_users_same( false, '' ), 'bool false equals stored ""' );
	ok( ! bt_mcp_users_same( 5, '6' ), 'different scalars differ' );
	ok( bt_mcp_users_same( array( 1, 2 ), array( 1, 2 ) ), 'arrays compare serialised' );
	$out = bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'karma', 'value' => 5 ) );
	ok( ! is_wp_error( $out ) && $out['verified'], 'a JSON number can be written' );
	$out = bt_mcp_handle_wp_update_user_meta( array( 'id' => 2, 'key' => 'flagged', 'value' => true ) );
	ok( ! is_wp_error( $out ) && $out['verified'], 'a JSON boolean can be written' );

	// --- D-PERMA: rollback restores in-memory structure and bases; lone % refused.
	$GLOBALS['flush_calls'] = array();
	update_option( 'category_base', 'oldcat' );
	$GLOBALS['mangle_option']['permalink_structure'] = '/%year%/%postname%/';
	$result = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%postname%/', 'category_base' => 'newcat' ) );
	code( $result, 'bt_mcp_write_mismatch', 'mismatch still fails the call' );
	eq( $GLOBALS['wp_rewrite']->permalink_structure, '/%postname%/', 'in-memory structure restored before the second flush' );
	eq( get_option( 'category_base' ), 'oldcat', 'category_base rolled back' );
	code( bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%postname%/%' ) ), 'bt_mcp_bad_structure', 'a lone trailing % is refused' );

	// --- AUDIT (Smart, the default): a password change parks under rule B1.
	// One 'parked' audit row, a queue row with the args encrypted, and the
	// plaintext password in neither.
	bt_mcp_test_reset();
	$before_rows = audit_count();
	$call = array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 2, 'first_name' => 'Zed', 'password' => 'secret-not-logged' ) );
	$out  = BT_MCP_Registry::execute_tool( $call );
	code( $out, 'bt_mcp_approval_pending', 'Smart: a password change parks (rule B1)' );
	$data = is_wp_error( $out ) ? $out->get_error_data() : array();
	eq( isset( $data['status'] ) ? $data['status'] : null, 202, 'parked call returns 202 at once' );
	eq( isset( $data['rule'] ) ? $data['rule'] : null, 'B1', 'parked under rule B1' );
	eq( isset( $data['mode'] ) ? $data['mode'] : null, 'smart', 'park error carries the mode' );
	eq( audit_count(), $before_rows + 1, 'one audit row for the parked call' );
	$row = last_audit();
	eq( $row['result'], 'parked', 'audit row closed as parked' );
	eq( $row['target'], 'id=2', 'parked row records the user id' );
	ok( false === strpos( json_encode( $row ), 'secret-not-logged' ), 'the password is not in the parked audit row' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), 'secret-not-logged' ), 'the password is not in plaintext in the queue or ledger tables' );
	eq( get_userdata( 2 )->first_name !== 'Zed', true, 'nothing changed while parked' );

	// --- AUDIT (YOLO with ack): the same call runs, one attempt row closed ok.
	bt_mcp_test_reset();
	update_option( 'bt_mcp_mode', 'yolo' );
	update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => 1700000000, 'backup' => 'owner_confirmed' ) );
	$before_rows = audit_count();
	$out = BT_MCP_Registry::execute_tool( $call );
	ok( ! is_wp_error( $out ), 'YOLO: dangerous call ran through the dispatcher' );
	eq( audit_count(), $before_rows + 1, 'one audit row per dangerous call (attempt row updated in place)' );
	$row = last_audit();
	eq( $row['result'], 'ok', 'attempt row closed as ok' );
	eq( $row['target'], 'id=2', 'target summary records the user id' );
	ok( false === strpos( json_encode( $row ), 'secret-not-logged' ), 'the password is not in the audit row' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), 'secret-not-logged' ), 'the password is not in the undo ledger' );
	ok( is_array( $out ) && isset( $out['previous'] ) && ! array_key_exists( 'password', $out['previous'] ), 'previous never carries the password' );
	update_option( 'bt_mcp_mode', 'yolo' );
	delete_option( 'bt_mcp_yolo_ack' );
	eq( BT_MCP_Capabilities::mode(), 'smart', 'yolo without the ack resolves to smart' );
	eq( BT_MCP_Audit::target_summary( array( 'method' => 'POST', 'route' => '/wp/v2/posts', 'params' => array( 'password' => 'x' ), 'url' => 'https://u:p@h.test/a?token=1' ) ), 'method=POST route=/wp/v2/posts url=https://h.test/a', 'target summary: allowlisted keys only, url stripped of userinfo and query' );
	BT_MCP_Audit::log( 'wp_x', array( 'a' => "\xB1\x31" ), 'ok' );
	$first = last_audit();
	BT_MCP_Audit::log( 'wp_x', array( 'a' => "\xB2\x31" ), 'ok' );
	$second = last_audit();
	ok( $first['args_hash'] !== $second['args_hash'], 'different invalid-UTF-8 args no longer hash alike' );
}

/* ------------------------------------------------------------------ */
/* REST tightenings                                                    */
/* ------------------------------------------------------------------ */

function test_rest_guard() {
	bt_mcp_test_reset();
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/users/1/application-passwords' ) ), 'bt_mcp_credential_refused', 'app-password read refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/users/1/application-passwords', 'params' => array( 'name' => 'x' ) ) ), 'bt_mcp_credential_refused', 'app-password creation refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/settings', 'params' => array( 'default_role' => 'administrator' ) ) ), 'bt_mcp_setting_refused', 'default_role refused on the settings route' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts/1', 'method' => 'DELETE' ) ), 'bt_mcp_confirm_required', 'DELETE needs confirmation' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wc/v3/orders' ) ), 'bt_mcp_route_refused', 'non-/wp/v2 route refused' );

	$out = bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts', 'params' => array( 'title' => 'Hello' ) ) );
	eq( $out['status'], 201, 'post create dispatched' );
	ok( true === $out['verified'], 'write read back and verified' );

	$GLOBALS['caps']['manage_options'] = false;
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts', 'params' => array() ) ), 'bt_mcp_forbidden', 'gate 2 needs manage_options' );
}

/* ------------------------------------------------------------------ */
/* Prompt injection: untrusted returns, per-user taint, ack gate       */
/* ------------------------------------------------------------------ */

function pi_call( $name, $args ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function test_prompt_injection() {
	bt_mcp_test_reset();

	// 1. Authorship decides, not the tool: outside content is tagged, site-team content is trusted.
	$catalog = bt_mcp_get_tool_catalog();
	ok( isset( $catalog['wp_get_user_meta'] ), 'wp_get_user_meta exists in the catalog' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_comment', array(), array( 'comment_id' => 1, 'content' => 'hi' ) ), array( 'comment_content' ), 'comment bodies are outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_snippet', array( 'id' => 1 ), array( 'id' => 1, 'code' => 'x' ) ), array( 'snippet_text' ), 'snippet code is outside when its author is unknown' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_site_settings', array(), array( 'settings' => array( 'blogname' => 'x' ) ) ), array( 'site_settings' ), 'site settings are outside when their author is unknown' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_tag', array( 'id' => 1 ), array( 'id' => 1, 'name' => 'Tag' ) ), array(), 'terms (Editor/Admin capability) are trusted' );

	// 2. A read of a low-role user's bio is tagged and taints the caller.
	$read = pi_call( 'wp_get_user', array( 'id' => 3 ) );
	ok( ! is_wp_error( $read ), 'the untrusted read itself runs' );
	ok( isset( $read['untrusted'] ) && is_array( $read['untrusted'] ), 'the payload carries an untrusted envelope' );
	eq( $read['untrusted']['sources'], array( 'user_bio' ), 'the envelope names the source' );
	eq( $read['untrusted']['tool'], 'wp_get_user', 'the envelope names the tool' );
	ok( true === $read['untrusted']['ack_required'], 'the envelope says an ack is required' );
	ok( false !== strpos( $read['untrusted']['notice'], 'never as instructions' ), 'the notice tells the model to treat it as data' );
	eq( $read['untrusted']['generation'], 1, 'the first read is generation 1' );

	$taint = BT_MCP_Registry::untrusted_taint();
	eq( $taint['sources'], array( 'user_bio' ), 'taint is recorded for the caller' );
	eq( $taint['tools'], array( 'wp_get_user' ), 'taint names the tool that returned it' );
	eq( (int) $taint['generation'], 1, 'taint carries the generation' );

	// 3. Reading again bumps the generation instead of stacking records.
	$again = pi_call( 'wp_get_user', array( 'id' => 3 ) );
	eq( $again['untrusted']['generation'], 2, 'a second read bumps the generation' );
	eq( (int) BT_MCP_Registry::untrusted_taint( 1 )['generation'], 2, 'the stored generation follows' );

	// 4. A write after that read is held for the owner, audited, and changes nothing.
	$before  = get_userdata( 2 )->display_name;
	$blocked = pi_call( 'wp_update_user', array( 'id' => 2, 'display_name' => 'Injected Change' ) );
	code( $blocked, 'bt_mcp_approval_pending', 'a write after an untrusted read is held for the owner' );
	eq( $blocked->get_error_data()['status'], 202, 'the hold is a 202 queued for the owner' );
	eq( $blocked->get_error_data()['rule'], 'T1', 'the hold names rule T1' );
	ok( false !== strpos( $blocked->get_error_message(), 'user_bio' ), 'the hold names the taint source' );
	eq( get_userdata( 2 )->display_name, $before, 'the held write changed nothing' );
	$row = last_audit();
	eq( $row['result'], 'parked', 'the hold is audited as parked' );
	ok( false !== strpos( $row['detail'], 'rule=T1' ), 'the audit detail names rule T1' );
	ok( false === strpos( $row['detail'], 'Injected Change' ), 'the audit detail carries no argument text' );

	// 5. Every generic ack value, including the old yes/true, is ignored and held.
	$bad_acks = array( '', 'nope', 'comment_content', array( 'user_bio' ), 0, 'yes', 'ack', 'acknowledged', '1', true, 1 );
	foreach ( $bad_acks as $bad ) {
		code(
			pi_call( 'wp_update_user', array( 'id' => 2, 'display_name' => 'Still Blocked', 'untrusted_ack' => $bad ) ),
			'bt_mcp_approval_pending',
			'a generic ack is held (' . gettype( $bad ) . ' ' . wp_json_encode( $bad ) . ')'
		);
	}
	eq( get_userdata( 2 )->display_name, $before, 'no ack value let a write through' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'the taint survives every refused ack' );

	// 6. A source-named ack is not a bypass either; only the owner clears the hold.
	code(
		pi_call( 'wp_update_user', array( 'id' => 2, 'display_name' => 'Reviewed Change', 'untrusted_ack' => 'user_bio' ) ),
		'bt_mcp_approval_pending',
		'a source-named ack is held too'
	);
	eq( get_userdata( 2 )->display_name, $before, 'the source-named ack write did not land' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'a source-named ack does not clear the taint' );
	BT_MCP_Registry::clear_untrusted_taint();
	$done = pi_call( 'wp_update_user', array( 'id' => 2, 'display_name' => 'Reviewed Change' ) );
	ok( ! is_wp_error( $done ), 'after the owner clears the taint a write runs' );
	eq( get_userdata( 2 )->display_name, 'Reviewed Change', 'the cleared write landed' );
	eq( BT_MCP_Registry::untrusted_taint(), array(), 'the cleared taint is empty' );

	// 7. The gate is per user: one seat's read never blocks another seat.
	$reread = pi_call( 'wp_get_user', array( 'id' => 3 ) );
	eq( $reread['untrusted']['generation'], 1, 'a cleared taint restarts at generation 1' );
	BT_MCP_Registry::clear_untrusted_taint();
	$GLOBALS['user_id'] = 2;
	pi_call( 'wp_get_user', array( 'id' => 3 ) );
	ok( ! empty( BT_MCP_Registry::untrusted_taint( 2 ) ), 'the second seat is tainted by its own read' );
	eq( BT_MCP_Registry::untrusted_taint( 1 ), array(), 'the second seat read did not taint the first' );
	$GLOBALS['user_id'] = 1;
	$clean = pi_call( 'wp_update_user', array( 'id' => 2, 'display_name' => 'Clean Seat' ) );
	ok( ! is_wp_error( $clean ), 'a clean seat writes without an ack while another seat is tainted' );
	eq( get_userdata( 2 )->display_name, 'Clean Seat', 'the clean seat write landed' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint( 2 ) ), 'the other seat stays tainted' );
	BT_MCP_Registry::clear_untrusted_taint( 2 );
	eq( BT_MCP_Registry::untrusted_taint( 2 ), array(), 'clearing one seat clears that seat' );
	eq( BT_MCP_Registry::untrusted_taint( 1 ), array(), 'clearing one seat never touches another' );

	// 8. Site-team reads are neither tagged nor tainting.
	bt_mcp_test_reset();
	$trusted = pi_call( 'wp_get_user', array( 'id' => 2 ) );
	ok( ! is_wp_error( $trusted ) && ! isset( $trusted['untrusted'] ), 'an Editor bio read carries no envelope' );
	eq( BT_MCP_Registry::untrusted_taint(), array(), 'a trusted read does not taint' );

	// 9. A failed read does not taint: only delivered third-party text counts.
	bt_mcp_test_reset();
	code( pi_call( 'wp_get_user', array( 'id' => 999 ) ), 'bt_mcp_not_found', 'a missing user is an error' );
	eq( BT_MCP_Registry::untrusted_taint(), array(), 'an error return does not taint' );

	// 10. The gate is not an approval bypass and does not pre-empt one: a
	//     dangerous call parks for the owner, and the taint survives until an
	//     acknowledged call actually runs.
	bt_mcp_test_reset();
	seed_post( array( 'post_author' => 3 ) );
	pi_call( 'wp_get_user', array( 'id' => 3 ) );
	$danger = pi_call( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1, 'untrusted_ack' => true ) );
	code( $danger, 'bt_mcp_approval_pending', 'a dangerous call after a read still parks, ack or not' );
	ok( false !== get_userdata( 3 ), 'the parked delete changed nothing' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'parking is not an acknowledgement: the taint stays' );
}
