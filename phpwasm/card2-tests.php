<?php
/**
 * Card 2 tests: the email hold, snippet YOLO rules, snippet switches and
 * bridged WPCode-shaped snippet check. Runs through BT_MCP_Registry.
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

function noerr( $result, $label ) {
	return ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function edata( $result, $key ) {
	if ( ! is_wp_error( $result ) ) {
		return null;
	}
	$data = $result->get_error_data();
	return is_array( $data ) && array_key_exists( $key, $data ) ? $data[ $key ] : null;
}

function run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function ab( $ability, $input = array(), $extra = array() ) {
	$args = array_merge( array( 'ability' => $ability, 'input' => $input, 'dry_run' => false ), $extra );
	return run( 'wp_run_ability', $args );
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

function c2_reset( $mode = 'yolo' ) {
	card2_reset();
	set_mode( $mode );
}

function c2_set_choice( $name, $choice ) {
	$a = bt_mcp_abilities_lookup( $name );
	if ( ! $a ) {
		ok( false, 'fixture ability lookup ' . $name );
		return;
	}
	$rows = get_option( 'bt_mcp_ability_policy', array() );
	$rows = is_array( $rows ) ? $rows : array();
	$rows[ $name ] = array(
		'choice'      => $choice,
		'fingerprint' => bt_mcp_ability_fingerprint( $a ),
		'set_by'      => 1,
		'set_at'      => 1700000000,
	);
	update_option( 'bt_mcp_ability_policy', $rows );
}

function c2_switches( $on ) {
	$values = array();
	foreach ( $on as $key ) {
		$values[ $key ] = '1';
	}
	noerr( BT_MCP_Admin::apply_extra_switches( $values ), 'save switches' );
}

function c2_pending( $type = null ) {
	$rows = BT_MCP_Queue::pending( 100 );
	if ( null === $type ) {
		return $rows;
	}
	return array_values( array_filter( $rows, static function ( $r ) use ( $type ) {
		return isset( $r['type'] ) && $r['type'] === $type;
	} ) );
}

function c2_audit_last() {
	$rows = $GLOBALS['audit_rows'];
	return $rows ? end( $rows ) : array();
}

function c2_snip( $id, $code, $scope = 'global' ) {
	$GLOBALS['snips'][ $id ] = (object) array( 'id' => $id, 'code' => $code, 'scope' => $scope, 'active' => 0, 'name' => 'S' . $id, 'type' => '', 'tags' => array() );
}

function c2_verdict( $id ) {
	$v = BT_MCP_Risk::classify( 'wp_activate_snippet', array( 'id' => $id, 'dry_run' => false ) );
	return is_array( $v ) ? $v : array( 'verdict' => 'error' );
}

/* ------------------------------------------------------------------ */

function test_scan_answers() {
	$labels = array_keys( BT_MCP_Risk::snippet_patterns() );
	$labels = array_merge( $labels, array_values( array_unique( array_values( BT_MCP_Risk::snippet_functions() ) ) ) );
	foreach ( array( 'js', 'css', 'html' ) as $type ) {
		$labels = array_merge( $labels, array_keys( BT_MCP_Risk::web_patterns( $type ) ) );
	}
	// Every literal label the scanner source emits (inline findings, the
	// code_ops map and ternary label expressions), so adding a new scanner
	// label fails this test until it gets a YOLO answer.
	$risk_src = isset( $GLOBALS['plugin_sources']['includes/class-bt-mcp-risk-rules.php'] ) ? $GLOBALS['plugin_sources']['includes/class-bt-mcp-risk-rules.php'] : '';
	preg_match_all( "/'label'\\s*=>\\s*(.+?)(?:,\\s*'detail'|\\n)/", $risk_src, $lm );
	$emitted = array();
	foreach ( $lm[1] as $expr ) {
		if ( preg_match_all( "/'([^']+)'/", $expr, $q ) ) {
			foreach ( $q[1] as $lit ) {
				if ( '' !== trim( $lit ) && 0 !== strpos( $lit, ' (as a callback)' ) && 0 !== strpos( $lit, ' (named as a string)' ) ) {
					$emitted[] = $lit;
				}
			}
		}
	}
	if ( preg_match( '/\$code_ops\s*=\s*array\(([^;]+)\);/', $risk_src, $cm ) && preg_match_all( "/'([^']+)'/", $cm[1], $q ) ) {
		$emitted = array_merge( $emitted, $q[1] );
	}
	ok( ! empty( $emitted ), 'scanner source labels were extracted' );
	$labels = array_merge( $labels, $emitted );
	$seen = array();
	foreach ( $labels as $label ) {
		$base = BT_MCP_Snippet_Check::base_label( $label );
		if ( isset( $seen[ $base ] ) ) {
			continue;
		}
		$seen[ $base ] = true;
		ok( '' !== BT_MCP_Snippet_Check::yolo_answer( $base ), 'YOLO answer exists for label: ' . $base );
	}
	eq( BT_MCP_Snippet_Check::yolo_answer( 'eval' ), 'wait', 'eval waits' );
	eq( BT_MCP_Snippet_Check::yolo_answer( 'nonexistent label' ), '', 'unknown label fails closed' );
	eq( BT_MCP_Snippet_Check::base_label( 'eval (as a callback)' ), 'eval', 'suffix stripped' );
	eq( BT_MCP_Snippet_Check::base_label( 'eval (named as a string)' ), 'eval', 'string suffix stripped' );
	eq( bt_mcp_ability_keyword_category( 'x/y', 'Snippet manager', 'Creates snippets and sends email' ), 'code', 'snippet ability with email in its description is code' );
	eq( bt_mcp_ability_keyword_category( 'x/y', 'Snippet manager', 'Creates snippets for user accounts' ), 'code', 'snippet ability mentioning user accounts is code' );
	eq( bt_mcp_ability_keyword_category( 'shop/refund-order', 'Refund PHP order', 'Refunds an order.' ), 'money', 'refund ability with PHP in its label stays money' );
}

function test_yolo_snippets() {
	c2_reset( 'yolo' );
	$cases = array(
		array( 'second shift settings', "update_option( 'bt_' . 'mcp_mode', 'yolo' );" ),
		array( 'second shift settings', "update_option( 'bt-mcp-yolo_ack', 1 );" ),
		array( 'option write', "update_option( 'default_role', 'administrator' );" ),
		array( 'option write', "update_option( 'users_can_register', 1 );" ),
		array( 'option write', "update_option( 'admin_email', 'x@example.test' );" ),
		array( 'option write', "update_option( 'active_plugins', array() );" ),
		array( 'option write', "update_option( 'wp_user_roles', array() );" ),
		array( 'option write', "update_option( \$n, 'x' );" ),
		array( 'code execution', "eval( '1;' );" ),
		array( 'shell command', "exec( 'id' );" ),
		array( 'shell command', "\$x = `id`;" ),
		array( 'wp_delete_*', "wp_delete_user( 2 );" ),
		array( 'files', "file_put_contents( '/tmp/x', 'y' );" ),
		array( 'plugin or theme', "delete_plugins( array( 'x/x.php' ) );" ),
		array( 'plugin or theme', "switch_theme( 'x' );" ),
		array( 'user or role write', "wp_create_user( 'a', 'b', 'c@example.test' );" ),
		array( 'user or role write', "add_role( 'x', 'X', array() );" ),
		array( 'option, login or capability hook', "add_filter( 'user_has_cap', 'x' );" ),
		array( 'option, login or capability hook', "add_filter( 'pre_wp_mail', 'x' );" ),
		array( 'remote call to a non-site host', "wp_remote_post( 'https://api.sendgrid.com/v3/mail/send', array() );" ),
		array( 'include/require', "include '/tmp/x.php';" ),
		array( 'include/require', "require_once __DIR__ . '/x.php';" ),
		array( 'variable variable', "\$\$a = 1;" ),
		array( 'variable function call', "\$f('id');" ),
	);
	$i = 0;
	foreach ( $cases as $case ) {
		$i++;
		c2_snip( $i, $case[1] );
		$v = c2_verdict( $i );
		eq( isset( $v['verdict'] ) ? $v['verdict'] : '', 'park', 'snippet waits in YOLO: ' . $case[1] );
		ok( false !== strpos( isset( $v['reason'] ) ? $v['reason'] : '', 'snippet' ) || false !== strpos( isset( $v['reason'] ) ? $v['reason'] : '', 'option' ) || false !== strpos( isset( $v['reason'] ) ? $v['reason'] : '', 'waits' ), 'wait reason names the problem: ' . $case[1] );
	}

	$allowed = array(
		"update_option( 'blogname', 'X' );",
		"wp_cache_set( 'k', 1 );",
		"set_transient( 'k', 'v', 60 );",
		"\$wpdb->query( \"UPDATE wp_posts SET post_title = 'x'\" );",
		"\$wpdb->query( 'DELETE FROM wp_posts WHERE ID = 1' );",
		"\$c = file_get_contents( '/etc/hosts' );",
		"wp_remote_get( 'https://example.com/api' );",
		"wp_remote_post( 'https://example.com/api', array() );",
		"wp_delete_post( 5, true );",
		"wp_delete_comment( 5, true );",
		"include ABSPATH . 'wp-admin/includes/file.php';",
		"add_filter( 'the_title', 'strtoupper' );",
	);
	foreach ( $allowed as $code ) {
		$i++;
		c2_snip( $i, $code );
		$v = c2_verdict( $i );
		eq( isset( $v['verdict'] ) ? $v['verdict'] : '', 'run', 'snippet runs in YOLO: ' . $code );
		ok( empty( $v['hard'] ), 'run verdict is not hard: ' . $code );
	}

	// HTML tracking script runs; JS calling REST waits.
	$i++;
	c2_snip( $i, '<script>window.dataLayer = window.dataLayer || [];</script>', 'head-content' );
	eq( c2_verdict( $i )['verdict'], 'run', 'YOLO: HTML tracking script runs' );
	$i++;
	c2_snip( $i, "fetch('/wp-json/wp/v2/posts');", 'site-footer-js' );
	eq( c2_verdict( $i )['verdict'], 'park', 'YOLO: JS calling REST waits' );
	$i++;
	c2_snip( $i, "body { color: #222; }", 'site-css' );
	eq( c2_verdict( $i )['verdict'], 'run', 'YOLO: plain CSS runs' );
	$i++;
	c2_snip( $i, '[code_snippet php="echo 1;"]', 'content' );
	eq( c2_verdict( $i )['verdict'], 'park', 'YOLO: shortcode PHP waits' );

	// Switches: snippet email off waits; on runs a mail-only snippet; a
	// snippet that sends mail and creates a user still waits. Customer email
	// switch does not change either verdict.
	$i++;
	c2_snip( $i, "wp_mail( 'a@b.test', 'Hi', 'Body' );" );
	eq( c2_verdict( $i )['verdict'], 'park', 'snippet_email off: mail snippet waits' );
	c2_switches( array( 'customer_email' ) );
	eq( c2_verdict( $i )['verdict'], 'park', 'customer email on does not change snippet email rule' );
	c2_switches( array( 'snippet_email' ) );
	eq( c2_verdict( $i )['verdict'], 'run', 'snippet_email on: mail-only snippet runs' );
	$j = $i + 1;
	c2_snip( $j, "wp_mail( 'a@b.test', 'Hi', 'Body' ); wp_create_user( 'x', 'y', 'z@a.test' );" );
	eq( c2_verdict( $j )['verdict'], 'park', 'snippet_email on: mail + user create still waits' );
	$k = $j + 1;
	c2_snip( $k, "wp_remote_post( 'https://api.sendgrid.com/v3/mail/send', array() );" );
	eq( c2_verdict( $k )['verdict'], 'run', 'snippet_email on: SendGrid post runs' );
	$m = $k + 1;
	c2_snip( $m, "add_filter( 'pre_wp_mail', 'x' );" );
	eq( c2_verdict( $m )['verdict'], 'park', 'snippet_email on: mail hook still waits' );

	// File switch: off waits; on runs a file-only snippet; file + shell waits;
	// Smart waits either way.
	$f = $m + 1;
	c2_snip( $f, "file_put_contents( '/tmp/x', 'y' );" );
	eq( c2_verdict( $f )['verdict'], 'park', 'snippet_files off: file write waits' );
	c2_switches( array( 'snippet_files' ) );
	eq( c2_verdict( $f )['verdict'], 'run', 'snippet_files on: file-only snippet runs' );
	$f2 = $f + 1;
	c2_snip( $f2, "file_put_contents( '/tmp/x', 'y' ); exec( 'id' );" );
	eq( c2_verdict( $f2 )['verdict'], 'park', 'snippet_files on: file + shell still waits' );
	set_mode( 'smart' );
	$s1 = $f2 + 1;
	c2_snip( $s1, "file_put_contents( '/tmp/x', 'y' );" );
	eq( c2_verdict( $s1 )['verdict'], 'park', 'Smart: clean file snippet waits even with switch on' );
	$s2 = $s1 + 1;
	c2_snip( $s2, "update_option( 'blogname', 'X' );" );
	eq( c2_verdict( $s2 )['verdict'], 'park', 'Smart: option-writing snippet waits' );
	$s3 = $s2 + 1;
	c2_snip( $s3, "add_filter( 'the_title', function ( \$t ) { return strtoupper( \$t ); } );" );
	eq( c2_verdict( $s3 )['verdict'], 'park', 'Smart: clean PHP snippet parks for owner approval' );
	set_mode( 'yolo' );
	$s4 = $s3 + 1;
	c2_snip( $s4, "include '/tmp/evil/wp-includes/x.php';" );
	eq( c2_verdict( $s4 )['verdict'], 'park', 'YOLO: include outside the install with wp-includes in the path waits' );
	$s5 = $s4 + 1;
	c2_snip( $s5, "\$wpdb->query( 'DELETE FROM wp_posts WHERE ID = 1' ); \$wpdb->query( \$sql );" );
	eq( c2_verdict( $s5 )['verdict'], 'park', 'YOLO: one named and one unreadable database query waits' );
	$s6 = $s5 + 1;
	c2_snip( $s6, "wp.apiFetch({ path: '/wp/v2/posts' });", 'site-footer-js' );
	eq( c2_verdict( $s6 )['verdict'], 'park', 'YOLO: JS wp.apiFetch call waits' );

	set_mode( 'yolo' );
	$s7 = $s6 + 1;
	c2_snip( $s7, "include 'wp-includes/x.php';" );
	eq( c2_verdict( $s7 )['verdict'], 'park', 'YOLO: relative core-looking include waits' );
	$s8 = $s7 + 1;
	c2_snip( $s8, "\$GLOBALS['wpdb']->query( 'DELETE FROM wp_options' );" );
	eq( c2_verdict( $s8 )['verdict'], 'park', 'YOLO: \$GLOBALS wpdb query on options waits' );
	$s9 = $s8 + 1;
	c2_snip( $s9, "<script>fetch('https://api.sendgrid.com/v3/mail/send');</script>", 'head-content' );
	eq( c2_verdict( $s9 )['verdict'], 'park', 'YOLO: HTML inline fetch to a known mail service waits' );

	// A core-looking include that is a symlink resolving outside the install waits.
	if ( function_exists( 'symlink' ) ) {
		@mkdir( '/tmp/wp/wp-includes', 0777, true );
		@file_put_contents( '/tmp/outside-2b.php', '<?php' );
		@unlink( '/tmp/wp/wp-includes/p2b-link.php' );
		if ( @symlink( '/tmp/outside-2b.php', '/tmp/wp/wp-includes/p2b-link.php' ) ) {
			c2_snip( 9001, "include '/tmp/wp/wp-includes/p2b-link.php';" );
			eq( c2_verdict( 9001 )['verdict'], 'park', 'YOLO: symlinked include resolving outside core waits' );
			@unlink( '/tmp/wp/wp-includes/p2b-link.php' );
		}
		@unlink( '/tmp/outside-2b.php' );
	}

	// Malformed switch option reads as all off.
	update_option( 'bt_mcp_extra_switches', 'garbage' );
	set_mode( 'yolo' );
	eq( BT_MCP_Mail_File_Switches::all(), array( 'customer_email' => false, 'snippet_email' => false, 'snippet_files' => false, 'run_php_js' => false, 'snippet_tools_off' => false ), 'malformed switch option means all off' );
	eq( c2_verdict( $f )['verdict'], 'park', 'malformed option: file write waits again' );
}

function test_email_hold() {
	c2_reset( 'yolo' );
	// Completing a WooCommerce order waits under H3 hard in YOLO.
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 10, 'status' => 'completed', 'customer_email' => 'customer@example.test' ) );
	code( $r, 'bt_mcp_approval_pending', 'order completion waits in YOLO' );
	eq(	edata( $r, 'rule' ), 'H3', 'order completion parked H3' );
	$h3 = BT_MCP_Capabilities::parks( 'wp_run_ability', array( 'ability' => 'woocommerce/order-update-status', 'input' => array( 'id' => 10 ), 'dry_run' => false ) );
	ok( is_array( $h3 ) && ! empty( $h3['hard'] ), 'H3 is hard' );
	eq( $GLOBALS['mail'], array(), 'no mail while parked' );

	$row = c2_pending()[0];
	$ok  = BT_MCP_Queue::approve( $row['approval_id'] );
	noerr( $ok, 'approval executes order action' );
	eq( $ok['held_emails'], 1, 'approval result reports one held email' );
	ok( false !== strpos( $ok['result'], 'held for approval' ), 'approval result text says email is held' );
	eq( $GLOBALS['mail'], array(), 'customer mail held after approval' );
	$emails = c2_pending( 'email' );
	eq( count( $emails ), 1, 'one held email row' );
	eq( $emails[0]['rule'], 'H4', 'held row rule H4' );
	eq( $emails[0]['type'], 'email', 'row type email' );
	ok( false === strpos( $emails[0]['target'], 'customer@example.test' ), 'target does not store the recipient address' );
	$msg = BT_MCP_Queue::decrypt( $emails[0]['args_enc'] );
	ok( is_array( $msg ), 'held message decrypts' );
	eq( $msg['subject'], 'Your order is complete', 'held subject' );
	eq( $msg['message'], 'Thanks for your order.', 'held body' );
	// A viewer who cannot decide never gets the held message body.
	$m = new ReflectionMethod( 'BT_MCP_Admin_Approvals', 'render_email_row' );
	$m->setAccessible( true );
	ob_start();
	$m->invoke( null, $emails[0], null, new WP_Error( 'bt_mcp_admin_only', 'Only the designated admin user can approve or reject parked calls.' ) );
	$html = (string) ob_get_clean();
	ok( false === strpos( $html, 'Thanks for your order.' ), 'non-decider sees no held email body' );
	ok( false !== strpos( $html, 'Only the designated admin' ), 'non-decider sees restriction notice' );

	// Send from the review screen: once, content decrypted, row wiped.
	$sent = BT_MCP_Admin_Approvals::decide( 'send_email', $emails[0]['approval_id'] );
	noerr( $sent, 'Send email executes' );
	eq( count( $GLOBALS['mail'] ), 1, 'one email sent' );
	eq( $GLOBALS['mail'][0]['to'], 'customer@example.test', 'sent to customer' );
	eq( $GLOBALS['mail'][0]['subject'], 'Your order is complete', 'sent subject' );
	eq( $GLOBALS['mail'][0]['body'], 'Thanks for your order.', 'sent body' );
	$after = BT_MCP_Queue::get( $emails[0]['approval_id'] );
	eq( $after['status'], 'executed', 'held email row executed' );
	eq( $after['args_enc'], '', 'held args wiped after send' );
	code( BT_MCP_Admin_Approvals::decide( 'send_email', $emails[0]['approval_id'] ), 'bt_mcp_approval_not_pending', 'second send refused' );
	eq( count( $GLOBALS['mail'] ), 1, 'no second email' );
	// Decline on another held row sends nothing.
	$GLOBALS['mail'] = array();
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 11, 'customer_email' => 'c2@example.test' ) );
	noerr( $r, 'Run action executes in YOLO' );
	eq( $r['held_emails'], 1, 'result reports one held email' );
	$held = c2_pending( 'email' );
	eq( count( $held ), 1, 'Run action still holds customer email' );
	noerr( BT_MCP_Admin_Approvals::decide( 'reject', $held[0]['approval_id'] ), 'Decline works' );
	eq( $GLOBALS['mail'], array(), 'declined email sends nothing' );

	// Expired held email refuses to send.
	$GLOBALS['mail'] = array();
	$GLOBALS['tables'][ BT_MCP_Queue::table() ][0]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 3600 );
	code( BT_MCP_Mail_Hold::send_held( $held[0]['approval_id'] ), 'bt_mcp_approval_not_pending', 'expired held email refused' );
	eq( $GLOBALS['mail'], array(), 'expired held email sends nothing' );

	// Missing attachment refuses to send and leaves the message in place.
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	eq( wp_mail( 'customer@example.test', 'With file', 'See attached', '', array( '/no/such/file.pdf' ) ), true, 'wp_mail returns true for held message' );
	BT_MCP_Mail_Hold::finish();
	$held = c2_pending( 'email' );
	eq( count( $held ), 1, 'message with missing attachment held' );
	code( BT_MCP_Mail_Hold::send_held( $held[0]['approval_id'] ), 'bt_mcp_email_attachment_missing', 'missing attachment refused' );
	eq( $GLOBALS['mail'], array(), 'missing attachment sent nothing' );
	eq( count( c2_pending( 'email' ) ), 1, 'message left pending for review' );

	// Decryption failure keeps the row pending, so Decline still works.
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'customer@example.test', 'Key', 'Body' );
	BT_MCP_Mail_Hold::finish();
	$heldk = c2_pending( 'email' );
	$rowk  = (int) $heldk[0]['id'];
	$GLOBALS['tables'][ BT_MCP_Queue::table() ][ $rowk ]['args_enc'] = 'not-a-valid-box';
	code( BT_MCP_Mail_Hold::send_held( $heldk[0]['approval_id'] ), 'bt_mcp_key_rotated', 'undecryptable held email refused' );
	eq( BT_MCP_Queue::get( $heldk[0]['approval_id'] )['status'], 'pending', 'decryption failure leaves the row pending' );
	noerr( BT_MCP_Queue::reject( $heldk[0]['approval_id'] ), 'undecryptable row can still be declined' );

	// Cannot save: encryption/save failure makes wp_mail return false and logs.
	c2_reset( 'yolo' );
	update_option( 'bt_mcp_queue_disabled', '1' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	eq( wp_mail( 'customer@example.test', 'Hi', 'Body' ), false, 'cannot-save hold refuses the send' );
	BT_MCP_Mail_Hold::finish();
	eq( $GLOBALS['mail'], array(), 'cannot-save sent nothing' );
	eq( c2_audit_last()['result'], 'error', 'cannot-save logged error' );
	delete_option( 'bt_mcp_queue_disabled' );

	// Admin recipients send normally; admin in To + customer in Bcc is held.
	c2_reset( 'yolo' );
	c2_set_choice( 'c2/order-copy', 'run' );
	$r = ab( 'c2/order-copy', array( 'admin_email' => 'brad@example.test', 'bcc' => 'customer@example.test' ) );
	noerr( $r, 'order copy action runs' );
	eq( $GLOBALS['mail'], array(), 'Bcc customer message held even though To is admin' );
	eq( count( c2_pending( 'email' ) ), 1, 'Bcc hold row created' );

	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 12, 'admin_email' => 'brad@example.test' ) );
	noerr( $r, 'admin-only action runs' );
	eq( count( $GLOBALS['mail'] ), 1, 'admin-only message sent normally' );
	eq( $GLOBALS['mail'][0]['to'], 'brad@example.test', 'admin got the mail' );
	ok( empty( c2_pending( 'email' ) ), 'admin-only message created no hold row' );

	// Another pre_wp_mail sender: while a customer message is held, the other
	// sender is detached and never runs. After the hold it is restored.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	$GLOBALS['sr_mail'] = array();
	add_filter( 'pre_wp_mail', function ( $return, $atts ) {
		$GLOBALS['sr_mail'][] = $atts;
		return true;
	}, 10, 2 );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 13, 'customer_email' => 'customer@example.test' ) );
	noerr( $r, 'Run order runs with second sender registered' );
	eq( $r['held_emails'], 1, 'customer email held' );
	eq( $GLOBALS['sr_mail'], array(), 'other pre_wp_mail sender never ran for held message' );
	eq( $GLOBALS['mail'], array(), 'default sender did not run for held message' );
	// Admin message after hold goes through the other sender again.
	add_filter( 'pre_wp_mail', function ( $return, $atts ) {
		if ( 'brad@example.test' === $atts['to'] ) {
			$GLOBALS['sr_mail'][] = $atts;
			return true;
		}
		return $return;
	}, 20, 2 );
	$ok = wp_mail( 'brad@example.test', 'Admin note', 'Hello' );
	eq( $ok, true, 'admin mail accepted by other sender' );
	eq( count( $GLOBALS['sr_mail'] ), 2, 'both restored senders ran for admin mail' );
	eq( end( $GLOBALS['sr_mail'] )['to'], 'brad@example.test', 'restored sender got admin mail' );

	// A tool action that sends an allowed admin message then a customer
	// message sends the first and holds the second.
	c2_reset( 'yolo' );
	$r = ab( 'c2/two-notices', array( 'admin_email' => 'brad@example.test', 'customer_email' => 'customer@example.test' ) );
	noerr( $r, 'two-notice action runs in YOLO' );
	eq( $r['held_emails'], 1, 'one of two messages held' );
	eq( count( $GLOBALS['mail'] ), 1, 'first message sent' );
	eq( $GLOBALS['mail'][0]['to'], 'brad@example.test', 'first message was the admin one' );
	eq( count( c2_pending( 'email' ) ), 1, 'second message held as a row' );

	// Redispatched ability email in non-email action: customer email held
	// after approval, then Send sends once.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-send-email', 'run' );
	$r = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Hi', 'body' => 'Body' ) );
	noerr( $r, 'email action set Run sends normally with switch off' );
	eq( count( $GLOBALS['mail'] ), 1, 'email action Run sent once' );

	c2_reset( 'yolo' );
	$r = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Hi', 'body' => 'Body' ) );
	code( $r, 'bt_mcp_approval_pending', 'email action waits with switch off' );
	eq( edata( $r, 'rule' ), 'H4', 'email action parked H4' );
	noerr( BT_MCP_Queue::approve( c2_pending()[0]['approval_id'] ), 'approved email action executes' );
	eq( count( $GLOBALS['mail'] ), 1, 'approved email action sends once' );
	ok( empty( c2_pending( 'email' ) ), 'approved email action creates no hold row' );

	// Customer email switch on: approved order sends once with no second
	// click; order-send-email runs without asking; Ask waits again.
	c2_reset( 'yolo' );
	c2_switches( array( 'customer_email' ) );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 14, 'customer_email' => 'customer@example.test' ) );
	code( $r, 'bt_mcp_approval_pending', 'switch on: order still waits H3 as money' );
	noerr( BT_MCP_Queue::approve( c2_pending()[0]['approval_id'] ), 'switch on: approve order' );
	eq( count( $GLOBALS['mail'] ), 1, 'switch on: approved order sends customer email once' );
	ok( empty( c2_pending( 'email' ) ), 'switch on: no second approval needed' );
	$e = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Update', 'body' => 'Done' ) );
	noerr( $e, 'switch on: email action runs without asking' );
	eq( count( $GLOBALS['mail'] ), 2, 'switch on: email action sent its message' );
	c2_set_choice( 'woocommerce/order-send-email', 'ask' );
	$e = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Update', 'body' => 'Done' ) );
	code( $e, 'bt_mcp_approval_pending', 'switch on + Ask waits again' );
	eq( edata( $e, 'rule' ), 'OA', 'Ask parks OA' );

	// Email hold only listens during an agent call: a normal wp_mail after
	// the call (a snippet running on a page visit) is not held.
	c2_reset( 'yolo' );
	$GLOBALS['mail'] = array();
	wp_mail( 'customer@example.test', 'Visit', 'Not during a call' );
	eq( count( $GLOBALS['mail'] ), 1, 'mail outside an agent call is not held' );
	ok( empty( c2_pending( 'email' ) ), 'no hold row outside a call' );

	// Repeated Cc headers and an unreadable recipient are held.
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'brad@example.test', 'X', 'Y', array( 'Cc: customer@example.test', 'Cc: brad@example.test' ) );
	BT_MCP_Mail_Hold::finish();
	eq( count( c2_pending( 'email' ) ), 1, 'customer on first Cc line is held even with admin on second' );
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'brad@example.test, not-an-address', 'X', 'Y' );
	BT_MCP_Mail_Hold::finish();
	eq( count( c2_pending( 'email' ) ), 1, 'unreadable recipient is held' );
	c2_reset( 'yolo' );
	update_option( 'admin_email', 'contact@example.test' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'contact@example.test', 'X', 'Y' );
	BT_MCP_Mail_Hold::finish();
	eq( count( c2_pending( 'email' ) ), 1, 'site contact address that belongs to no administrator account is held' );

	// A sender already at the earliest priority never sees a held message,
	// and is still called for a message that may go out.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	$GLOBALS['early_mail'] = 0;
	add_filter( 'pre_wp_mail', function ( $return, $atts ) {
		$GLOBALS['early_mail']++;
		return true;
	}, PHP_INT_MIN, 2 );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 15, 'customer_email' => 'customer@example.test' ) );
	noerr( $r, 'run order with early sender' );
	eq( $GLOBALS['early_mail'], 0, 'earliest-priority sender did not run for held message' );
	eq( count( c2_pending( 'email' ) ), 1, 'message held despite early sender' );
	wp_mail( 'brad@example.test', 'Admin', 'Hello' );
	eq( $GLOBALS['early_mail'], 1, 'earliest-priority sender ran for allowed message' );

	// A minimum-priority callback that removes itself runs once, and its
	// removal takes effect for the next allowed message.
	c2_reset( 'yolo' );
	$GLOBALS['self_rm'] = 0;
	$self_rm            = function ( $return, $atts ) use ( &$self_rm ) {
		++$GLOBALS['self_rm'];
		remove_filter( 'pre_wp_mail', $self_rm, PHP_INT_MIN );
		return $return;
	};
	add_filter( 'pre_wp_mail', $self_rm, PHP_INT_MIN, 2 );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'brad@example.test', 'One', 'A' );
	wp_mail( 'brad@example.test', 'Two', 'B' );
	BT_MCP_Mail_Hold::finish();
	eq( $GLOBALS['self_rm'], 1, 'self-removing minimum-priority callback runs once' );

	// Claiming a held email atomically prevents a second send.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	noerr( ab( 'woocommerce/order-update-status', array( 'id' => 15, 'customer_email' => 'customer@example.test' ) ), 'run order for claim test' );
	$held = c2_pending( 'email' );
	ok( BT_MCP_Queue::claim_held_email( (int) $held[0]['id'] ), 'first claim succeeds' );
	ok( ! BT_MCP_Queue::claim_held_email( (int) $held[0]['id'] ), 'second claim fails' );

	// Expired held email is counted in the morning email.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 16, 'customer_email' => 'customer@example.test' ) );
	noerr( $r, 'run order for expiry digest test' );
	$held = c2_pending( 'email' );
	$GLOBALS['tables'][ BT_MCP_Queue::table() ][ (int) $held[0]['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	$GLOBALS['mail'] = array();
	noerr( BT_MCP_Queue::send_digest(), 'digest sends when expired held email exists' );
	eq( count( $GLOBALS['mail'] ), 1, 'digest sent one email' );
	ok( false !== strpos( $GLOBALS['mail'][0]['body'], 'expired without sending' ), 'digest body counts expired held email' );

	// Malformed recipient token containing an admin address is held.
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	wp_mail( 'brad@example.test!junk', 'X', 'Y' );
	BT_MCP_Mail_Hold::finish();
	eq( count( c2_pending( 'email' ) ), 1, 'malformed recipient token is held' );

	// Newline-delimited attachment string is stored and replayed as a list.
	c2_reset( 'yolo' );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	eq( wp_mail( 'customer@example.test', 'Files', 'Body', '', "/tmp/a.pdf\n/tmp/b.pdf" ), true, 'newline attachment message held' );
	BT_MCP_Mail_Hold::finish();
	$held = c2_pending( 'email' );
	$msg  = BT_MCP_Queue::decrypt( $held[0]['args_enc'] );
	eq( count( $msg['attachments'] ), 2, 'newline attachments stored as a list' );

	// Expired held email cannot be claimed; a claimed row cannot be rejected.
	c2_reset( 'yolo' );
	c2_set_choice( 'woocommerce/order-update-status', 'run' );
	noerr( ab( 'woocommerce/order-update-status', array( 'id' => 17, 'customer_email' => 'customer@example.test' ) ), 'run order for claim race' );
	$held = c2_pending( 'email' );
	$GLOBALS['tables'][ BT_MCP_Queue::table() ][ (int) $held[0]['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
	ok( ! BT_MCP_Queue::claim_held_email( (int) $held[0]['id'] ), 'expired held email cannot be claimed' );
	$GLOBALS['tables'][ BT_MCP_Queue::table() ][ (int) $held[0]['id'] ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() + 3600 );
	ok( BT_MCP_Queue::claim_held_email( (int) $held[0]['id'] ), 'unexpired held email claimed' );
	code( BT_MCP_Queue::reject( $held[0]['approval_id'] ), 'bt_mcp_approval_not_pending', 'claimed row cannot be rejected' );

	// Switch-on sends log the transport outcome in the audit log.
	c2_reset( 'yolo' );
	c2_switches( array( 'customer_email' ) );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	BT_MCP_Mail_Hold::on_mail_sent();
	eq( c2_audit_last()['result'], 'ok', 'switch-on send audit records ok' );
	eq( c2_audit_last()['detail'], 'message sent', 'switch-on send audit detail' );
	BT_MCP_Mail_Hold::finish();

	// Switch on: a sender that short-circuits pre_wp_mail handled the message,
	// so the audit records it; a day with only sends still gets a digest.
	c2_reset( 'yolo' );
	c2_switches( array( 'customer_email' ) );
	add_filter( 'pre_wp_mail', function ( $return, $atts ) {
		return true;
	}, 10, 2 );
	BT_MCP_Mail_Hold::start( 'wp_run_ability', array(), array( 'email_action' => false, 'covered' => false ) );
	eq( wp_mail( 'customer@example.test', 'Alt', 'Body' ), true, 'alternate sender short-circuits' );
	BT_MCP_Mail_Hold::finish();
	$alt = c2_audit_last();
	ok( 'bt-mcp/mail-hold' === $alt['tool_name'] && 'ok' === $alt['result'] && 'message sent' === $alt['detail'], 'alternate sender send is audited' );
	c2_reset( 'yolo' );
	BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'ok', 'message sent' );
	$GLOBALS['mail'] = array();
	ok( BT_MCP_Queue::send_digest(), 'digest sends on a day with only successful sends' );
	ok( isset( $GLOBALS['mail'][0] ) && false !== strpos( $GLOBALS['mail'][0]['body'], 'email(s) were sent' ), 'sends-only digest body counts the send' );
}

function test_wpcode_snippet_check() {
	c2_reset( 'yolo' );
	$snippets = array(
		5 => array( 'code' => "wp_mail( 'c@example.test', 'Hi', 'Body' );", 'code_type' => 'php', 'active' => false ),
		6 => array( 'code' => "update_option( 'blogname', 'New' );", 'code_type' => 'php', 'active' => false ),
		7 => array( 'code' => '<script>window.x = 1;</script>', 'code_type' => 'html', 'active' => false ),
	);
	update_option( 'c2_wpcode_snippets', $snippets );
	c2_set_choice( 'wpcode/set-snippet-status', 'run' );
	c2_set_choice( 'wpcode/create-snippet', 'run' );

	// Turning on a saved snippet that sends email waits under B6, even
	// though the owner set the action to Run.
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 5, 'active' => true ) );
	code( $r, 'bt_mcp_approval_pending', 'saved email snippet waits even with action Run' );
	eq( edata( $r, 'rule' ), 'B6', 'parked under B6' );
	eq( c2_calls( 'wpcode/set-snippet-status' ), 0, 'ability did not run while parked' );

	// With the snippet email switch on it runs.
	c2_switches( array( 'snippet_email' ) );
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 5, 'active' => true ) );
	noerr( $r, 'saved email snippet runs with switch on' );
	eq( c2_calls( 'wpcode/set-snippet-status' ), 1, 'ability ran once' );
	$saved = get_option( 'c2_wpcode_snippets', array() );
	eq( $saved[5]['active'], true, 'snippet switched on' );

	// Turning it off does not read the saved code and is not stopped.
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 5, 'active' => false ) );
	noerr( $r, 'turning a snippet off runs' );
	eq( c2_calls( 'wpcode/set-snippet-status' ), 2, 'off call ran' );

	// Create with code in the input is scanned too (inactive still scanned).
	c2_switches( array() );
	$r = ab( 'wpcode/create-snippet', array( 'code' => "wp_mail( 'a@b.test', 'x', 'y' );", 'code_type' => 'php', 'active' => false ) );
	code( $r, 'bt_mcp_approval_pending', 'create with email code waits' );
	eq( edata( $r, 'rule' ), 'B6', 'create parked B6' );
	eq( c2_calls( 'wpcode/create-snippet' ), 0, 'create did not run' );

	// Chained calls (input code calls the scan) that include mail + user
	// create still wait; HTML tracking code is allowed in YOLO.
	$r = ab( 'wpcode/create-snippet', array( 'code' => "wp_mail( 'a@b.test', 'x', 'y' ); wp_create_user( 'a', 'b', 'c@a.test' );", 'code_type' => 'php' ) );
	code( $r, 'bt_mcp_approval_pending', 'create mail + user code waits' );
	$r = ab( 'wpcode/create-snippet', array( 'code' => '<script>window.x = 1;</script>', 'code_type' => 'html' ) );
	noerr( $r, 'HTML tracking create runs in YOLO' );

	// Blank code in the input still reads and scans the saved snippet.
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 5, 'active' => true, 'code' => '' ) );
	code( $r, 'bt_mcp_approval_pending', 'blank code input still scans saved snippet' );
	eq( edata( $r, 'rule' ), 'B6', 'blank code input parked B6' );

	// A nonblank code field the status ability ignores does not skip the
	// saved-snippet scan.
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 5, 'active' => true, 'code' => 'echo 1;' ) );
	code( $r, 'bt_mcp_approval_pending', 'incidental input code still scans the saved snippet' );
	eq( edata( $r, 'rule' ), 'B6', 'incidental input code parked B6' );

	// Turning on an unreadable saved snippet waits.
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 99, 'active' => true ) );
	code( $r, 'bt_mcp_approval_pending', 'unreadable saved snippet waits' );
	eq( edata( $r, 'rule' ), 'B6', 'unreadable snippet parked B6' );
	ok( false !== strpos( edata( $r, 'reason' ), 'could not be read' ), 'reason says code could not be read' );

	// Owner Ask still parks OA after the snippet check passes.
	c2_set_choice( 'wpcode/set-snippet-status', 'ask' );
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 6, 'active' => true ) );
	code( $r, 'bt_mcp_approval_pending', 'Ask waits after clean check' );
	eq( edata( $r, 'rule' ), 'OA', 'Ask parked OA' );

	// Smart with owner Run: clean code runs; code category would otherwise
	// wait in Smart.
	c2_set_choice( 'wpcode/set-snippet-status', 'run' );
	set_mode( 'smart' );
	$r = ab( 'wpcode/set-snippet-status', array( 'id' => 6, 'active' => true ) );
	noerr( $r, 'Smart + Run: clean option snippet runs' );
}

function test_switches_settings() {
	c2_reset( 'smart' );
	delete_option( 'bt_mcp_extra_switches' );
	eq( BT_MCP_Mail_File_Switches::all(), array( 'customer_email' => false, 'snippet_email' => false, 'snippet_files' => false, 'run_php_js' => false, 'snippet_tools_off' => false ), 'all five switches default off' );
	ok( ! BT_MCP_Mail_File_Switches::is_on( 'customer_email' ), 'customer email off by default' );

	// A user without manage_options cannot change switches.
	$GLOBALS['caps']['manage_options'] = false;
	$r = BT_MCP_Admin::apply_extra_switches( array( 'customer_email' => '1' ) );
	code( $r, 'bt_mcp_forbidden', 'non-admin cannot change switches' );
	eq( BT_MCP_Mail_File_Switches::all()['customer_email'], false, 'denied change did not stick' );
	$GLOBALS['caps']['manage_options'] = true;

	$r = BT_MCP_Admin::apply_extra_switches( array( 'customer_email' => '1', 'snippet_files' => '1', 'run_php_js' => '1', 'unknown' => '1' ) );
	noerr( $r, 'admin saves switches' );
	eq( BT_MCP_Mail_File_Switches::all(), array( 'customer_email' => true, 'snippet_email' => false, 'snippet_files' => true, 'run_php_js' => true, 'snippet_tools_off' => false ), 'switches saved with unknown ignored' );
	$audit = c2_audit_last();
	eq( $audit['result'], 'ok', 'switch save audited ok' );
	ok( false !== strpos( $audit['detail'], 'customer_email' ), 'audit detail names enabled switch' );
	// Saving with nothing checked turns them off.
	noerr( BT_MCP_Admin::apply_extra_switches( array() ), 'admin clears switches' );
	eq( BT_MCP_Mail_File_Switches::all(), array( 'customer_email' => false, 'snippet_email' => false, 'snippet_files' => false, 'run_php_js' => false, 'snippet_tools_off' => false ), 'cleared switches all off' );

	// Lifecycle option list and snapshot kept list include the option.
	ok( in_array( 'bt_mcp_extra_switches', BT_MCP_Lifecycle::OPTIONS, true ), 'lifecycle OPTIONS includes extra switches' );
	$snap = isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'] ) ? $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'] : '';
	ok( false !== strpos( $snap, "'bt_mcp_extra_switches'" ), 'snapshot kept options include extra switches' );
	$admin = isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'] ) ? $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'] : '';
	$screen = isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] ) ? $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] : '';
	ok( false !== strpos( $screen, 'replaced WordPress' ), 'settings screen warns when wp_mail is replaced' );
	$unin = isset( $GLOBALS['plugin_sources']['uninstall.php'] ) ? $GLOBALS['plugin_sources']['uninstall.php'] : '';
	ok( false !== strpos( $unin, 'BT_MCP_Lifecycle::uninstall' ) || false !== strpos( $unin, 'uninstall' ), 'uninstall uses lifecycle list' );

	// Stub wp_mail is not pluggable, so the screen detection reports true.
	ok( BT_MCP_Mail_Hold::wp_mail_replaced(), 'wp_mail replacement detection sees non-pluggable stub' );
	c2_switches( array( 'customer_email' ) );
	eq( BT_MCP_Mail_File_Switches::is_on( 'customer_email' ), true, 'customer email switch reads on' );
}

function yolo_switch_state( $on ) {
	$values = array();
	foreach ( $on as $key ) {
		$values[ $key ] = '1';
	}
	return BT_MCP_Admin::apply_yolo_switches( $values );
}

function yolo_parks( $mode, $off, $tool, $args ) {
	set_mode( $mode );
	$values = array();
	foreach ( BT_MCP_Yolo_Switches::keys() as $key ) {
		if ( ! in_array( $key, $off, true ) ) {
			$values[ $key ] = '1';
		}
	}
	update_option( 'bt_mcp_yolo_switches', BT_MCP_Yolo_Switches::normalize( $values ) );
	$verdict = BT_MCP_Risk::classify( $tool, $args );
	return BT_MCP_Capabilities::parks( $tool, $args, $verdict );
}

function test_yolo_switches() {
	c2_reset( 'yolo' );
	$keys = BT_MCP_Yolo_Switches::keys();
	eq( $keys, array( 'content', 'design', 'plugins', 'plugin_delete', 'snippets', 'permanent_delete', 'settings', 'bridge' ), 'eight switch keys in spec order' );
	eq( BT_MCP_Yolo_Switches::all(), array_fill_keys( $keys, true ), 'switches missing from storage all start on' );

	// Unreadable stored value fails safe as off; a partial row reads its missing keys as off.
	update_option( 'bt_mcp_yolo_switches', 'broken' );
	eq( BT_MCP_Yolo_Switches::all(), array_fill_keys( $keys, false ), 'unreadable stored switches read as off' );
	update_option( 'bt_mcp_yolo_switches', array( 'content' => '1' ) );
	$partial = BT_MCP_Yolo_Switches::all();
	eq( $partial['content'], true, 'explicit on reads on' );
	eq( $partial['design'], false, 'missing row reads off' );

	// Only the settings screen can write the switches (permission, read-back, audit).
	c2_reset( 'yolo' );
	$GLOBALS['caps']['manage_options'] = false;
	$r = BT_MCP_Admin::apply_yolo_switches( array() );
	code( $r, 'bt_mcp_forbidden', 'non-admin cannot change YOLO switches' );
	eq( BT_MCP_Yolo_Switches::all(), array_fill_keys( $keys, true ), 'denied save changed nothing' );
	$GLOBALS['caps']['manage_options'] = true;
	noerr( yolo_switch_state( array_values( array_diff( $keys, array( 'content' ) ) ) ), 'admin turns content off' );
	eq( BT_MCP_Yolo_Switches::all()['content'], false, 'content off stored' );
	eq( BT_MCP_Yolo_Switches::is_on( 'design' ), true, 'other switches stay on' );
	$audit = c2_audit_last();
	eq( $audit['result'], 'ok', 'switch save audited ok' );
	ok( false !== strpos( $audit['detail'], 'content=off' ), 'audit detail names the changed switch' );
	noerr( BT_MCP_Admin::apply_yolo_switches( array( 'unknown' => '1' ) ), 'unknown switch key ignored' );
	eq( BT_MCP_Yolo_Switches::all(), array_fill_keys( $keys, false ), 'unknown key does not turn anything on' );

	ok( in_array( 'bt_mcp_yolo_switches', BT_MCP_Lifecycle::OPTIONS, true ), 'uninstall option list includes yolo switches' );
	$snap  = isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'] ) ? $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'] : '';
	ok( false !== strpos( $snap, "'bt_mcp_yolo_switches'" ), 'snapshot kept options include yolo switches' );
	$admin = isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'] ) ? $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'] : '';
	$screen = isset( $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] ) ? $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'] : '';
	ok( false !== strpos( $admin, "check_admin_referer( 'bt_mcp_save_yolo_switches' )" ), 'settings save checks nonce' );
	ok( false !== strpos( $screen, "wp_nonce_field( 'bt_mcp_save_yolo_switches' )" ), 'settings form carries nonce' );
	ok( false !== strpos( $screen, 'Always asks you' ), 'settings screen shows the stop list locked' );
	$writers = array();
	foreach ( (array) $GLOBALS['plugin_sources'] as $rel => $src ) {
		if ( false !== strpos( $src, 'update_option( BT_MCP_Yolo_Switches::OPTION' ) ) {
			$writers[] = $rel;
		}
	}
	eq( $writers, array( 'includes/admin/class-bt-mcp-admin.php' ), 'only the settings screen writes yolo switches' );

	// Every writing tool belongs to a switch or is a stop/exception, and a new
	// unmapped tool would fail here.
	$catalog = bt_mcp_get_tool_catalog();
	$map     = BT_MCP_Yolo_Switches::map();
	$special = array( 'wp_run_ability', 'wp_rest_write' );
	$stop    = BT_MCP_Yolo_Switches::stop_tools();
	$exempt  = BT_MCP_Yolo_Switches::exempt_tools();
	$writes  = 0;
	foreach ( $catalog as $name => $def ) {
		if ( empty( $def['writes'] ) ) {
			continue;
		}
		$writes++;
		$known = isset( $map[ $name ] ) || in_array( $name, $special, true ) || in_array( $name, $stop, true ) || in_array( $name, $exempt, true );
		ok( $known, 'writing tool ' . $name . ' has a YOLO switch or is a stop/exception' );
		if ( isset( $map[ $name ] ) ) {
			ok( ! empty( $map[ $name ] ) && ! array_diff( $map[ $name ], $keys ), 'switch keys valid for ' . $name );
		}
		if ( ! in_array( $name, $stop, true ) && ! in_array( $name, $exempt, true ) ) {
			ok( ! empty( BT_MCP_Yolo_Switches::switches_for( $name, array() ) ), 'switches_for returns keys for ' . $name );
		}
	}
	ok( $writes > 0, 'writing tools were checked' );
	eq( $stop, array( 'wp_delete_user' ), 'only delete-user is a native stop tool' );
	eq( $exempt, array( 'wp_create_snapshot', 'wp_send_feedback' ), 'only backup and feedback are exceptions' );

	// Conditional switch keys.
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_delete_post', array( 'force' => false ) ), array( 'content' ), 'non-forced post delete is content only' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_delete_post', array( 'force' => true ) ), array( 'content', 'permanent_delete' ), 'forced post delete also needs permanent_delete' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_delete_post', array( 'force' => 'false' ) ), array( 'content', 'permanent_delete' ), 'non-empty string force matches the handler permanent delete' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_delete_term', array() ), array( 'content', 'permanent_delete' ), 'term delete has no trash so also permanent_delete' );
	$media = BT_MCP_Yolo_Switches::switches_for( 'wp_delete_media', array() );
	if ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH ) {
		eq( $media, array( 'content' ), 'media trash on: plain media delete is content only' );
	} else {
		eq( $media, array( 'content', 'permanent_delete' ), 'media trash off: media delete is content and permanent_delete' );
	}
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_update_theme', array() ), array( 'design', 'plugins' ), 'theme update needs design and plugins' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_update_theme_mod', array() ), array( 'design', 'plugins' ), 'theme settings need design and plugins' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_update_global_styles', array( 'styles' => array( 'color' => array() ) ) ), array( 'design' ), 'global styles design write is design only' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_update_global_styles', array( 'settings' => array( 'layout' => array() ) ) ), array( 'design', 'plugins' ), 'global theme settings need design and plugins' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_update_global_styles', array( 'styles' => array(), 'settings' => array() ) ), array( 'design', 'plugins' ), 'global styles with settings needs both switches' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_create_preview_link', array( 'id' => 1 ) ), array( 'content' ), 'preview link is content' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => '/wp/v2/posts', 'method' => 'POST' ) ), array( 'content' ), 'REST post write is content' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => '/wp/v2/posts/1', 'method' => 'DELETE', 'params' => array( 'force' => true ) ) ), array( 'content', 'permanent_delete' ), 'REST forced delete also needs permanent_delete' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => ' /wp/v2/posts/1 ', 'method' => ' delete ', 'params' => array( 'force' => true ) ) ), array( 'content', 'permanent_delete' ), 'REST route and method normalize like dispatch' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => '/wp/v2/posts', 'method' => 'DELETE!', 'params' => array( 'force' => true ) ) ), array( 'content', 'permanent_delete' ), 'REST method sanitization matches dispatch' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => '/wp/v2/posts/1', 'method' => 'DELETE', 'params' => array( 'force' => true ), 'query' => array( 'force' => false ) ) ), array( 'content' ), 'REST later parameter bag overrides force' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_rest_write', array( 'route' => '/wp/v2/categories/2', 'method' => 'DELETE', 'confirm' => true ) ), array( 'content', 'permanent_delete' ), 'REST term delete has no trash so also permanent_delete' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_create_snapshot', array() ), array(), 'backup is exempt' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_send_feedback', array() ), array(), 'feedback is exempt' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_delete_user', array() ), array(), 'delete user is a locked stop, not a switch' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_run_ability', array() ), array( 'bridge' ), 'bridged abilities use the bridge switch' );
	eq( BT_MCP_Yolo_Switches::switches_for( 'wp_get_post', array() ), array(), 'read tool has no switch' );

	// Each switch: off waits under Y1 in YOLO, on runs, Smart ignores it.
	$labels = BT_MCP_Yolo_Switches::labels();
	$cases  = array(
		'content'          => array( 'wp_update_post', array( 'id' => 1, 'title' => 'x' ) ),
		'design'           => array( 'wp_update_template', array( 'id' => 'theme//slug', 'content' => 'x' ) ),
		'plugins'          => array( 'wp_activate_plugin', array( 'plugin' => 'akismet/akismet.php' ) ),
		'plugin_delete'    => array( 'wp_delete_plugin', array( 'plugin' => 'akismet/akismet.php', 'dry_run' => false ) ),
		'snippets'         => array( 'wp_save_snippet', array( 'name' => 'x', 'code' => 'echo 1;', 'dry_run' => false ) ),
		'permanent_delete' => array( 'wp_delete_post', array( 'id' => 1, 'force' => true ) ),
		'settings'         => array( 'wp_update_site_settings', array( 'blogname' => 'New' ) ),
		'bridge'           => array( 'wp_run_ability', array( 'ability' => 'c2/two-notices', 'input' => array( 'admin_email' => 'brad@example.test', 'customer_email' => 'c@example.test' ), 'dry_run' => false ) ),
	);
	foreach ( $cases as $key => $case ) {
		$tool = $case[0];
		$args = $case[1];
		eq( yolo_parks( 'yolo', array(), $tool, $args ), false, $key . ' on: action runs in YOLO' );
		$held = yolo_parks( 'yolo', array( $key ), $tool, $args );
		ok( is_array( $held ) && 'park' === $held['verdict'] && 'Y1' === $held['rule'], $key . ' off: action waits under Y1 in YOLO' );
		if ( is_array( $held ) ) {
			ok( false !== strpos( $held['reason'], $labels[ $key ] ), $key . ' off: reason names its switch' );
		}
		eq( yolo_parks( 'smart', array( $key ), $tool, $args ), yolo_parks( 'smart', array(), $tool, $args ), $key . ' switch ignored in Smart' );
	}

	// The stop list is not a switch.
	$held_stop = yolo_parks( 'yolo', $keys, 'wp_delete_user', array( 'id' => 2, 'reassign' => 1 ) );
	ok( is_array( $held_stop ) && 'park' === $held_stop['verdict'] && 'Y1' !== $held_stop['rule'], 'delete user is a locked stop, not a switch' );

	// Theme settings (theme.json settings) also wait when plugins is off.
	$held_gs = yolo_parks( 'yolo', array( 'plugins' ), 'wp_update_global_styles', array( 'settings' => array( 'layout' => array( 'contentSize' => '800px' ) ) ) );
	ok( is_array( $held_gs ) && 'park' === $held_gs['verdict'] && 'Y1' === $held_gs['rule'], 'global theme settings wait when plugins is off' );
	eq( yolo_parks( 'yolo', array(), 'wp_update_global_styles', array( 'styles' => array( 'color' => array( 'background' => '#fff' ) ) ) ), false, 'global styles design write runs with switches on' );
	eq( yolo_parks( 'yolo', array( 'plugins' ), 'wp_update_global_styles', array( 'styles' => array( 'color' => array( 'background' => '#fff' ) ) ) ), false, 'global styles design write ignores plugins switch' );

	// Bridge off: an ability waits, approval runs it, owner Run beats the switch, Ask stays Ask.
	$bridge_off = array_values( array_diff( $keys, array( 'bridge' ) ) );
	c2_reset( 'yolo' );
	noerr( yolo_switch_state( $bridge_off ), 'turn bridge off' );
	c2_switches( array( 'customer_email' ) );
	$r = ab( 'c2/two-notices', array( 'admin_email' => 'brad@example.test', 'customer_email' => 'customer@example.test' ) );
	code( $r, 'bt_mcp_approval_pending', 'bridge off: ability action waits' );
	eq( edata( $r, 'rule' ), 'Y1', 'bridge off parked Y1' );
	ok( false !== strpos( edata( $r, 'reason' ), $labels['bridge'] ), 'bridge hold names its switch' );
	eq( c2_calls( 'c2/two-notices' ), 0, 'ability did not run while parked' );
	$row = c2_pending()[0];
	noerr( BT_MCP_Queue::approve( $row['approval_id'] ), 'approving a Y1 call runs it' );
	eq( c2_calls( 'c2/two-notices' ), 1, 'approved ability ran once' );

	c2_reset( 'yolo' );
	noerr( yolo_switch_state( $bridge_off ), 'turn bridge off for owner choice' );
	c2_set_choice( 'c2/two-notices', 'run' );
	$GLOBALS['mail'] = array();
	$r = ab( 'c2/two-notices', array( 'admin_email' => 'brad@example.test', 'customer_email' => 'customer@example.test' ) );
	noerr( $r, 'owner Run beats an off group switch' );
	eq( c2_calls( 'c2/two-notices' ), 1, 'Run action ran with bridge off' );

	c2_reset( 'yolo' );
	noerr( yolo_switch_state( $bridge_off ), 'turn bridge off for Ask' );
	c2_set_choice( 'c2/two-notices', 'ask' );
	$r = ab( 'c2/two-notices', array( 'admin_email' => 'brad@example.test', 'customer_email' => 'customer@example.test' ) );
	code( $r, 'bt_mcp_approval_pending', 'owner Ask still waits with bridge off' );
	eq( edata( $r, 'rule' ), 'OA', 'owner Ask wins before the switch' );

	// Email switch on + bridge off: email action still waits as Y1; bridge on runs.
	c2_reset( 'yolo' );
	noerr( yolo_switch_state( $bridge_off ), 'turn bridge off for email action' );
	c2_switches( array( 'customer_email' ) );
	$r = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Hi', 'body' => 'Body' ) );
	code( $r, 'bt_mcp_approval_pending', 'email switch on + bridge off: email action waits' );
	eq( edata( $r, 'rule' ), 'Y1', 'email switch does not skip the bridge switch' );
	eq( c2_calls( 'woocommerce/order-send-email' ), 0, 'email action did not run while bridge off' );
	eq( $GLOBALS['mail'], array(), 'no mail sent while bridge off' );
	c2_reset( 'yolo' );
	c2_switches( array( 'customer_email' ) );
	$r = ab( 'woocommerce/order-send-email', array( 'email' => 'customer@example.test', 'subject' => 'Hi', 'body' => 'Body' ) );
	noerr( $r, 'email switch on + bridge on: email action runs' );
	eq( count( $GLOBALS['mail'] ), 1, 'email action sent one message' );

	// A stop-list rule wins before the switch.
	c2_reset( 'yolo' );
	noerr( yolo_switch_state( $bridge_off ), 'turn bridge off for money action' );
	$r = ab( 'woocommerce/order-update-status', array( 'id' => 20, 'customer_email' => 'customer@example.test' ) );
	code( $r, 'bt_mcp_approval_pending', 'bridge off: money action still waits' );
	eq( edata( $r, 'rule' ), 'H3', 'money stop wins before the switch' );
}
