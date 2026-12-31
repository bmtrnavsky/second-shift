<?php
/**
 * Security packet tests.
 *
 * Real plugin classes (notice/onboarding, lifecycle, capabilities, presets,
 * audit, registry, trust) against the WordPress model in b9-stubs.php plus
 * security-stubs.php. Every assertion goes through a shipped code path.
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

function has( $needle, $haystack, $label ) {
	return ok( false !== strpos( (string) $haystack, (string) $needle ), $label . ' (missing "' . $needle . '")' );
}

function sec_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function sec_capture( $cb ) {
	ob_start();
	call_user_func( $cb );
	return (string) ob_get_clean();
}

/* ------------------------------------------------------------------ */
/* t_1b733f9c: adapter-missing notice + connect guide                 */
/* ------------------------------------------------------------------ */

function test_onboarding() {
	security_reset();

	// Everything present: no notice at all.
	$GLOBALS['filters']['bt_mcp_adapter_present'] = static function () {
		return true;
	};
	eq( array(), BT_MCP_Onboarding::missing(), 'adapter present + pinned: nothing missing' );
	eq( '', BT_MCP_Onboarding::notice_html(), 'adapter present: no notice markup' );
	eq( '', BT_MCP_Onboarding::summary( BT_MCP_Onboarding::missing() ), 'adapter present: no summary' );

	// Adapter missing is the headline case.
	$GLOBALS['filters']['bt_mcp_adapter_present'] = static function () {
		return false;
	};
	$missing = BT_MCP_Onboarding::missing();
	ok( isset( $missing['adapter'] ), 'adapter absent: adapter is listed' );
	ok( ! isset( $missing['connecting_user'] ), 'adapter absent: pinned user is not listed' );
	has( 'MCP Adapter plugin is not active', $missing['adapter']['label'], 'adapter absent: label names the plugin' );
	has( '404', $missing['adapter']['detail'], 'adapter absent: detail names the failure mode' );
	has( 'mcp-adapter', $missing['adapter']['fix'], 'adapter absent: fix names the plugin slug' );

	$html = BT_MCP_Onboarding::notice_html();
	has( 'not reachable yet', $html, 'notice: headline says not reachable' );
	has( 'MCP Adapter plugin is not active', $html, 'notice: lists the adapter step' );
	has( BT_MCP_Onboarding::GUIDE_URL, $html, 'notice: links the connect guide' );
	has( 'options-general.php?page=bt-mcp', $html, 'notice: links the settings screen' );
	has( 'bt-mcp/mcp', $html, 'notice: shows the endpoint' );
	has( 'notice-error', $html, 'notice: renders as an error notice' );
	ok( false === strpos( $html, '<script' ), 'notice: no script tag' );

	// Escaping: the notice never prints raw option text.
	$GLOBALS['options']['permalink_structure'] = '';
	$plain = BT_MCP_Onboarding::notice_html();
	has( 'Permalinks are set to Plain', $plain, 'plain permalinks: listed' );
	$GLOBALS['options']['permalink_structure'] = '/%postname%/';

	// App passwords unavailable (HTTPS missing or filtered off).
	$GLOBALS['app_passwords_available'] = false;
	ok( isset( BT_MCP_Onboarding::missing()['app_passwords'] ), 'app passwords off: listed' );
	$GLOBALS['app_passwords_available'] = true;

	// No pin: transport gate fails closed, so the notice must say so.
	$GLOBALS['options']['bt_mcp_connecting_user'] = 0;
	ok( isset( BT_MCP_Onboarding::missing()['connecting_user'] ), 'no pin: connecting user listed' );
	has( 'bt_mcp_no_connecting_user', BT_MCP_Onboarding::missing()['connecting_user']['detail'], 'no pin: names the transport code' );
	$GLOBALS['options']['bt_mcp_connecting_user'] = 1;

	// Two missing steps: the summary counts them.
	$GLOBALS['filters']['bt_mcp_adapter_present'] = static function () {
		return false;
	};
	$GLOBALS['options']['permalink_structure'] = '';
	has( '2 setup steps', BT_MCP_Onboarding::notice_html(), 'two gaps: summary counts two steps' );
	has( 'setup steps are missing', BT_MCP_Onboarding::notice_html(), 'two gaps: plural wording' );
	$GLOBALS['options']['permalink_structure'] = '/%postname%/';

	// render_notice(): owner + our screen prints; everyone else is silent.
	$out = sec_capture( array( 'BT_MCP_Onboarding', 'render_notice' ) );
	has( 'not reachable yet', $out, 'render: owner on settings screen sees it' );

	$GLOBALS['current_screen_id'] = 'dashboard';
	eq( '', sec_capture( array( 'BT_MCP_Onboarding', 'render_notice' ) ), 'render: other admin screens stay clean' );

	$GLOBALS['current_screen_id'] = 'plugins';
	has( 'not reachable yet', sec_capture( array( 'BT_MCP_Onboarding', 'render_notice' ) ), 'render: plugins screen shows it' );

	$GLOBALS['current_screen_id'] = 'settings_page_bt-mcp';
	$GLOBALS['caps']['manage_options'] = false;
	eq( '', sec_capture( array( 'BT_MCP_Onboarding', 'render_notice' ) ), 'render: no manage_options, no notice' );
	$GLOBALS['caps']['manage_options'] = true;

	eq( 'https://example.test/wp-json/bt-mcp/mcp', BT_MCP_Onboarding::endpoint_url(), 'endpoint: rest_url without trailing slash' );
}

/* ------------------------------------------------------------------ */
/* t_e4e7d044: deactivation, uninstall leftovers, proxy-aware IP      */
/* ------------------------------------------------------------------ */

function test_lifecycle() {
	security_reset();

	// Something scheduled, plus an unrelated event that must survive.
	foreach ( BT_MCP_Lifecycle::CRON_HOOKS as $hook ) {
		$GLOBALS['cron'][ $hook ] = time() + 60;
	}
	$GLOBALS['cron']['wp_version_check'] = time() + 60;
	$GLOBALS['options']['bt_mcp_mode']   = 'smart';
	$GLOBALS['transients']['bt_mcp_snapshot_kicked'] = 1;

	BT_MCP_Lifecycle::deactivate();
	$cleared = $GLOBALS['cron_cleared'];
	foreach ( BT_MCP_Lifecycle::CRON_HOOKS as $hook ) {
		ok( in_array( $hook, $cleared, true ), 'deactivate: cleared ' . $hook );
		ok( ! isset( $GLOBALS['cron'][ $hook ] ), 'deactivate: unscheduled ' . $hook );
	}
	ok( isset( $GLOBALS['cron']['wp_version_check'] ), 'deactivate: leaves core events alone' );
	ok( ! isset( $GLOBALS['transients']['bt_mcp_snapshot_kicked'] ), 'deactivate: drops the kicked transient' );
	eq( 'smart', $GLOBALS['options']['bt_mcp_mode'], 'deactivate: keeps options (records survive)' );
	eq( 1, $GLOBALS['options']['bt_mcp_connecting_user'], 'deactivate: keeps the pin' );

	// Uninstall removes the four tables, every option, the transients.
	security_reset();
	foreach ( BT_MCP_Lifecycle::OPTIONS as $option ) {
		$GLOBALS['options'][ $option ] = 'x';
	}
	$GLOBALS['options']['unrelated_plugin_option'] = 'keep-me';
	$GLOBALS['transients']['bt_mcp_deny_rl_abc123'] = 3;
	$GLOBALS['transients']['bt_mcp_screen_health'] = array( 'site' => 'ok' );
	foreach ( BT_MCP_Server::DENY_CODES as $code ) {
		$GLOBALS['transients'][ BT_MCP_Server::deny_rate_key( $code ) ] = 2;
	}
	$GLOBALS['transients']['bt_mcp_issued_token_999'] = array( 'approval_id' => 1 );
	$GLOBALS['transients']['bt_mcp_issued_token_1000'] = array( 'approval_id' => 2 );
	BT_MCP_Lifecycle::clear_user_transients( 999 );
	ok( ! isset( $GLOBALS['transients']['bt_mcp_issued_token_999'] ), 'deleted_user hook clears that account\'s per-user transients' );
	ok( isset( $GLOBALS['transients']['bt_mcp_issued_token_1000'] ), 'deleted_user hook leaves other accounts\' transients alone' );
	$GLOBALS['cron']['bt_mcp_prune_audit_twice_daily'] = time();

	BT_MCP_Lifecycle::uninstall();
	$queries = implode( "\n", $GLOBALS['wpdb']->queries );
	foreach ( BT_MCP_Lifecycle::TABLES as $table ) {
		has( 'DROP TABLE IF EXISTS wp_' . $table, $queries, 'uninstall: drops ' . $table );
	}
	foreach ( BT_MCP_Lifecycle::OPTIONS as $option ) {
		ok( ! isset( $GLOBALS['options'][ $option ] ), 'uninstall: deleted option ' . $option );
	}
	eq( 'keep-me', $GLOBALS['options']['unrelated_plugin_option'], 'uninstall: leaves other plugins alone' );
	has( "DELETE FROM wp_options WHERE option_name LIKE", $queries, 'uninstall: deletes bt_mcp transients by prefix' );
	ok( ! isset( $GLOBALS['transients']['bt_mcp_screen_health'] ), 'uninstall: deletes named transients through delete_transient (persistent caches)' );
	foreach ( BT_MCP_Server::DENY_CODES as $code ) {
		ok( ! isset( $GLOBALS['transients'][ BT_MCP_Server::deny_rate_key( $code ) ] ), 'uninstall: deletes transport rate-limit transient for ' . $code );
	}
	eq( 2 + count( BT_MCP_Lifecycle::OPTION_PREFIXES ), substr_count( $queries, 'option_name LIKE' ), 'uninstall: deletes both transient name shapes and every option family' );
	has( 'transient', $queries, 'uninstall: transient keys' );
	ok( false === strpos( $queries, "LIKE %s" ), 'uninstall: LIKE patterns are prepared, not left as placeholders' );
	ok( ! isset( $GLOBALS['cron']['bt_mcp_prune_audit_twice_daily'] ), 'uninstall: clears cron' );

	// A second uninstall is harmless (never activated, or deleted twice).
	BT_MCP_Lifecycle::uninstall();
	ok( true, 'uninstall: idempotent' );
}

function test_client_ip() {
	security_reset();
	$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

	// No proxy declared: the header is ignored, even a spoofed one.
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	eq( '203.0.113.7', BT_MCP_Audit::client_ip(), 'ip: REMOTE_ADDR by default' );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
	eq( '203.0.113.7', BT_MCP_Audit::client_ip(), 'ip: spoofed XFF ignored when REMOTE_ADDR is not a proxy' );

	// Declare the proxy subnet; now the header is read.
	$GLOBALS['filters']['bt_mcp_trusted_proxies'] = static function () {
		return array( '10.0.0.0/8', '192.0.2.5' );
	};
	$_SERVER['REMOTE_ADDR'] = '10.0.0.9';
	eq( '1.2.3.4', BT_MCP_Audit::client_ip(), 'ip: trusted proxy, single hop' );

	$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9, 10.0.0.2';
	eq( '198.51.100.9', BT_MCP_Audit::client_ip(), 'ip: walks right-to-left past trusted hops' );

	$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.0.2, 10.0.0.3';
	eq( '203.0.113.9', BT_MCP_Audit::client_ip(), 'ip: multi-hop chain' );

	// A client-supplied chain in front of a real hop: the rightmost untrusted wins.
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 198.51.100.9';
	eq( '198.51.100.9', BT_MCP_Audit::client_ip(), 'ip: forged left hop cannot override the real right hop' );

	// Malformed / oversized / too many hops: fall back to the proxy address.
	$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip';
	eq( '10.0.0.9', BT_MCP_Audit::client_ip(), 'ip: garbage hop falls back to REMOTE_ADDR' );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9:4711';
	eq( '198.51.100.9', BT_MCP_Audit::client_ip(), 'ip: IPv4 with port is normalised' );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = str_repeat( '1.2.3.4,', 30 ) . '1.2.3.4';
	eq( '10.0.0.9', BT_MCP_Audit::client_ip(), 'ip: over-long chain falls back' );
	$_SERVER['HTTP_X_FORWARDED_FOR'] = str_repeat( 'a', 2000 );
	eq( '10.0.0.9', BT_MCP_Audit::client_ip(), 'ip: oversized header falls back' );

	// IPv6, bracketed with a port.
	$GLOBALS['filters']['bt_mcp_trusted_proxies'] = static function () {
		return array( '2001:db8::/32' );
	};
	$_SERVER['REMOTE_ADDR'] = '2001:db8::9';
	$_SERVER['HTTP_X_FORWARDED_FOR'] = '[2001:db9::1]:443';
	eq( '2001:db9::1', BT_MCP_Audit::client_ip(), 'ip: IPv6 bracketed hop' );

	// The audit row carries it.
	$GLOBALS['audit_rows'] = array();
	BT_MCP_Audit::log( 'wp_update_post', array( 'id' => 5 ), 'ok', 'test' );
	$rows = $GLOBALS['audit_rows'];
	eq( '2001:db9::1', $rows[0]['ip'], 'ip: audit row stores the resolved client' );

	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
}

/* ------------------------------------------------------------------ */
/* t_8e5143fc: per-preset Application Passwords (read / content)      */
/* ------------------------------------------------------------------ */

function test_scoped_credentials() {
	security_reset();

	$editor_uuid = '11111111-2222-3333-4444-555555555555';
	$admin_uuid  = '99999999-8888-7777-6666-555555555555';
	$reader_uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
	// Two passwords on the editor's user (so one can be bound per seat), and
	// one on a different user to prove ownership is checked first.
	$GLOBALS['app_passwords'] = array(
		2 => array(
			array( 'uuid' => $editor_uuid, 'name' => 'Cursor' ),
			array( 'uuid' => $reader_uuid, 'name' => 'Reader' ),
		),
		3 => array( array( 'uuid' => $admin_uuid, 'name' => 'Stranger' ) ),
	);

	// Preset -> scope mapping is fixed and covers every template.
	eq( BT_MCP_Presets::scope_for_preset( 'admin' ), 'full', 'scope: admin is full' );
	eq( BT_MCP_Presets::scope_for_preset( 'editor' ), 'content', 'scope: editor is content' );
	eq( BT_MCP_Presets::scope_for_preset( 'author' ), 'content', 'scope: author is content' );
	eq( BT_MCP_Presets::scope_for_preset( 'contributor' ), 'content', 'scope: contributor is content' );
	eq( BT_MCP_Presets::scope_for_preset( 'subscriber' ), 'read', 'scope: subscriber is read' );
	eq( BT_MCP_Presets::scope_for_preset( 'bogus' ), 'full', 'scope: unknown preset is full' );
	foreach ( BT_MCP_Presets::preset_ids() as $preset ) {
		ok( isset( BT_MCP_Presets::scopes()[ $preset ] ), 'scope: ' . $preset . ' has a scope' );
	}

	// Seat an editor.
	$seat = BT_MCP_Presets::mint( 2, 'editor', true );
	ok( is_array( $seat ), 'seat: editor seat minted' );
	$seat_id = (int) $seat['id'];

	// Binding always needs the explicit confirmation.
	sec_code( BT_MCP_Presets::bind_app_password( $seat_id, $editor_uuid, false ), 'bt_mcp_confirm_required', 'bind: needs confirm' );
	sec_code( BT_MCP_Presets::bind_app_password( 999, $editor_uuid, true ), 'bt_mcp_bad_seat', 'bind: unknown seat' );
	sec_code( BT_MCP_Presets::bind_app_password( $seat_id, 'not-a-uuid', true ), 'bt_mcp_bad_app_password_uuid', 'bind: malformed uuid refused' );
	sec_code( BT_MCP_Presets::bind_app_password( $seat_id, $admin_uuid, true ), 'bt_mcp_bad_app_password_uuid', 'bind: someone else\'s password refused' );

	$bound = BT_MCP_Presets::bind_app_password( $seat_id, $editor_uuid, true );
	ok( ! is_wp_error( $bound ), 'bind: valid uuid accepted' );
	eq( is_array( $bound ) ? $bound['scope'] : '', 'content', 'bind: reports the content scope' );
	ok( is_array( $bound ) && $bound['bound'], 'bind: reports bound' );

	// Duplicate binding is refused (same user, second seat, same password).
	$second = BT_MCP_Presets::mint( 2, 'subscriber', true );
	$second_id = (int) $second['id'];
	sec_code( BT_MCP_Presets::bind_app_password( $second_id, $editor_uuid, true ), 'bt_mcp_uuid_in_use', 'bind: one password, one seat' );

	// Resolution from the request.
	$GLOBALS['authenticated_app_password'] = $editor_uuid;
	eq( BT_MCP_Presets::request_scope(), 'content', 'request: bound password resolves to content' );
	$GLOBALS['authenticated_app_password'] = 'ffffffff-ffff-ffff-ffff-ffffffffffff';
	eq( BT_MCP_Presets::request_scope(), 'full', 'request: unbound password keeps full' );
	$GLOBALS['authenticated_app_password'] = null;
	eq( BT_MCP_Presets::request_scope(), 'full', 'request: no application password keeps full' );

	// Gate 2c on the real check_call path: content can write content, not site.
	$GLOBALS['authenticated_app_password'] = $editor_uuid;
	$GLOBALS['user_id'] = 1; // the designated admin, so only scope can refuse
	ok( true === BT_MCP_Capabilities::check_call( 'wp_create_post' ), 'content scope: post write allowed' );
	ok( true === BT_MCP_Capabilities::check_call( 'wp_update_media' ), 'content scope: media write allowed' );
	ok( true === BT_MCP_Capabilities::check_call( 'wp_list_comments' ), 'content scope: comments read allowed' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_update_site_settings' ), 'bt_mcp_scope_denied', 'content scope: site settings refused' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_activate_plugin' ), 'bt_mcp_scope_denied', 'content scope: plugins refused' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_rest_write' ), 'bt_mcp_scope_denied', 'content scope: raw REST refused' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_update_user' ), 'bt_mcp_scope_denied', 'content scope: users refused' );
	$err = BT_MCP_Capabilities::check_call( 'wp_activate_plugin' );
	$data = is_wp_error( $err ) ? $err->get_error_data() : array();
	eq( isset( $data['scope'] ) ? $data['scope'] : '', 'content', 'content scope: error names the scope' );
	eq( isset( $data['domain'] ) ? $data['domain'] : '', 'plugins', 'content scope: error names the domain' );

	// Read scope: reads anywhere, writes nowhere.
	$reader = BT_MCP_Presets::bind_app_password( $second_id, $reader_uuid, true );
	eq( is_array( $reader ) ? $reader['scope'] : '', 'read', 'bind: subscriber seat reports read' );
	$GLOBALS['authenticated_app_password'] = $reader_uuid;
	ok( true === BT_MCP_Capabilities::check_call( 'wp_get_post' ), 'read scope: post read allowed' );
	ok( true === BT_MCP_Capabilities::check_call( 'wp_list_users' ), 'read scope: user read allowed' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_update_post' ), 'bt_mcp_scope_denied', 'read scope: post write refused' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_update_post_meta' ), 'bt_mcp_scope_denied', 'read scope: meta write refused' );
	sec_code( BT_MCP_Capabilities::check_call( 'wp_delete_comment' ), 'bt_mcp_scope_denied', 'read scope: comment delete refused' );

	// search-tools never advertises a tool this credential cannot run.
	$found    = BT_MCP_Registry::search_tools( array( 'q' => 'plugin', 'include_dangerous' => true ) );
	$catalog  = bt_mcp_get_tool_catalog();
	$advertised_writes = array();
	foreach ( $found['tools'] as $advertised ) {
		$def = isset( $catalog[ $advertised['name'] ] ) ? $catalog[ $advertised['name'] ] : array();
		if ( ! empty( $def['writes'] ) || ! empty( $def['dangerous'] ) ) {
			$advertised_writes[] = $advertised['name'];
		}
	}
	eq( $advertised_writes, array(), 'read scope: search never advertises a write' );
	ok( $found['hidden'] > 0, 'read scope: hidden count is reported' );

	// Revoking the seat lifts the ceiling (the password is full again).
	BT_MCP_Presets::revoke( $second_id, true );
	eq( BT_MCP_Presets::scope_for_app_password( $reader_uuid ), 'full', 'revoke: scope lifts with the seat' );

	// Clearing the binding returns the password to full access.
	BT_MCP_Presets::bind_app_password( $seat_id, '', true );
	eq( BT_MCP_Presets::scope_for_app_password( $editor_uuid ), 'full', 'unbind: back to full' );

	// The seat list exposes the binding without the full UUID being needed.
	$rows = BT_MCP_Presets::list_seats();
	ok( isset( $rows[0]['app_password_uuid'] ), 'list: seats carry the binding column' );
	eq( BT_MCP_Presets::mask_uuid( $editor_uuid ), '…5555', 'mask: last block only' );
	eq( BT_MCP_Presets::mask_uuid( '' ), '', 'mask: empty stays empty' );

	// Audit trail: refusals and acks both left rows.
	$details = array();
	$tools   = array();
	foreach ( $GLOBALS['audit_rows'] as $row ) {
		$details[] = (string) $row['detail'];
		$tools[]   = (string) $row['tool_name'];
	}
	ok( in_array( 'bt_mcp_confirm_required', $details, true ), 'audit: unconfirmed bind recorded' );
	ok( in_array( 'bt_mcp_bad_app_password_uuid', $details, true ), 'audit: bad uuid recorded' );
	ok( in_array( 'bt-mcp/preset-bind', $tools, true ), 'audit: preset-bind rows exist' );
	ok( (bool) preg_grep( '/scope=content/', $details ), 'audit: successful bind records the scope' );

	$GLOBALS['authenticated_app_password'] = null;
}
