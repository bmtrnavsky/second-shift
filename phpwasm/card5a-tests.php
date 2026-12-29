<?php
/**
 * Card 5A tests: the new settings screen (tabs, look), the after-change
 * fingerprint on undo rows, and one-click Activity undo.
 */

$GLOBALS['passes'] = isset( $GLOBALS['passes'] ) ? $GLOBALS['passes'] : 0;
$GLOBALS['fails']  = isset( $GLOBALS['fails'] ) ? $GLOBALS['fails'] : 0;

function c5_ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function c5_eq( $actual, $expected, $label ) {
	return c5_ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 200 ) . ', want ' . substr( var_export( $expected, true ), 0, 200 ) . ')' );
}

function c5_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return c5_ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 200 ) );
	}
	return c5_eq( $result->get_error_code(), $expected, $label );
}

function c5_noerr( $result, $label ) {
	return c5_ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function c5_site_handler( $url, $args = array() ) {
	if ( ! empty( $GLOBALS['c5_site_down'] ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'down' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '<html>home with content</html>' );
}

function c5_write_plugin( $plugin, $text ) {
	$file = WP_PLUGIN_DIR . '/' . $plugin;
	if ( ! is_dir( dirname( $file ) ) ) {
		@mkdir( dirname( $file ), 0777, true );
	}
	file_put_contents( $file, $text );
}

function c5_reset() {
	smart_reset();
	$GLOBALS['filters']       = array();
	$GLOBALS['wp_filter']     = array();
	$GLOBALS['settings_errors'] = array();
	$GLOBALS['user_meta']     = array();
	$GLOBALS['users']         = array();
	$GLOBALS['user_id']       = 1;
	$GLOBALS['c5_site_down']  = false;
	$GLOBALS['redirect']      = '';
	$GLOBALS['active_plugins'] = array();
	$GLOBALS['plugins']       = array();
	$GLOBALS['active']        = 'blocksy';
	$GLOBALS['themes']        = array( 'blocksy' => array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'block' => true ) );
	update_option( 'stylesheet', 'blocksy' );
	update_option( 'template', 'blocksy' );
	c5_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.7.2\n" );
	$GLOBALS['plugins']['hello-dolly/hello.php'] = array( 'Name' => 'Hello Dolly', 'Version' => '1.7.2', 'RequiresPlugins' => '' );
	$GLOBALS['remote_get_handler'] = 'c5_site_handler';
	update_option( 'bt_mcp_mode', 'smart' );
	update_option( 'bt_mcp_admin_user', 1 );
	update_option( 'bt_mcp_connecting_user', 1 );
	$GLOBALS['roles']['administrator'] = array( 'name' => 'Administrator', 'capabilities' => array( 'read' => true, 'manage_options' => true ) );
	$GLOBALS['caps']['edit_post']      = true;
	$GLOBALS['caps']['edit_css']       = true;
}

/**
 * Store a ledger row for one tool call and simulate the handler's change.
 *
 * @return array{id:int,capture:array}
 */
function c5_store_and_change( $tool, $args, $change ) {
	$capture = BT_MCP_Undo::capture( $tool, $args );
	$id      = BT_MCP_Undo::store( 1, $tool, $args, $capture );
	if ( is_wp_error( $id ) ) {
		return array( 'id' => 0, 'capture' => $capture );
	}
	call_user_func( $change );
	BT_MCP_Undo::record_after( $id, $tool, $args );
	return array( 'id' => (int) $id, 'capture' => $capture );
}

function test_after_sha_recorded() {
	c5_reset();
	$capture = BT_MCP_Undo::capture( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	c5_noerr( $capture, 'before-state capture works for plugin activate' );
	$id = BT_MCP_Undo::store( 1, 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), $capture );
	c5_ok( (int) $id > 0, 'ledger row stored' );
	$row = BT_MCP_Undo::row( $id );
	c5_eq( (string) $row['after_sha'], '', 'new row has no after-change fingerprint yet' );
	activate_plugin( 'hello-dolly/hello.php' );
	BT_MCP_Undo::record_after( $id, 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	$row = BT_MCP_Undo::row( $id );
	$now = BT_MCP_Undo::capture( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	c5_eq( (string) $row['after_sha'], (string) $now['state_sha'], 'after-change fingerprint matches the changed item' );
	c5_ok( (string) $row['after_sha'] !== (string) $row['state_sha'], 'after-change fingerprint differs from before-state' );
}

function test_activity_undo_plugin_off() {
	c5_reset();
	$stored = c5_store_and_change( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), function () {
		activate_plugin( 'hello-dolly/hello.php' );
	} );
	c5_ok( $stored['id'] > 0, 'undo row exists' );
	c5_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'plugin is on after the agent call' );
	$r = BT_MCP_Activity::undo( $stored['id'] );
	c5_noerr( $r, 'one-click undo of a plugin activation succeeds' );
	c5_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'plugin is off again after undo' );
	c5_eq( (string) BT_MCP_Undo::row( $stored['id'] )['status'], 'undone', 'undo row is marked undone' );
	$last = end( $GLOBALS['audit_rows'] );
	c5_eq( (string) $last['tool_name'], 'bt-mcp/admin-undo', 'undo writes an audit row' );
	c5_code( BT_MCP_Activity::undo( $stored['id'] ), 'bt_mcp_undo_done', 'a second undo is refused' );
}

function test_activity_undo_plugin_on() {
	c5_reset();
	activate_plugin( 'hello-dolly/hello.php' );
	$stored = c5_store_and_change( 'wp_deactivate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), function () {
		deactivate_plugins( array( 'hello-dolly/hello.php' ) );
	} );
	c5_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'plugin is off after the agent call' );
	$r = BT_MCP_Activity::undo( $stored['id'] );
	c5_noerr( $r, 'one-click undo of a plugin deactivation succeeds' );
	c5_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'plugin is back on after undo' );
}

function test_activity_undo_settings() {
	c5_reset();
	update_option( 'blogname', 'Old name' );
	$args   = array( 'settings' => array( 'blogname' => 'New name' ) );
	$stored = c5_store_and_change( 'wp_update_site_settings', $args, function () {
		update_option( 'blogname', 'New name' );
	} );
	$r = BT_MCP_Activity::undo( $stored['id'] );
	c5_noerr( $r, 'one-click undo of a settings change succeeds' );
	c5_eq( get_option( 'blogname' ), 'Old name', 'the saved option value is back' );
}

function test_activity_undo_template() {
	c5_reset();
	$GLOBALS['posts'][55] = (object) array( 'ID' => 55, 'post_type' => 'wp_template', 'post_title' => 'Home', 'post_content' => '<!-- wp:paragraph --><p>new</p><!-- /wp:paragraph -->', 'post_status' => 'publish' );
	$GLOBALS['c4b_block_templates']['twentytwentyfive//home'] = (object) array(
		'id'      => 'twentytwentyfive//home',
		'type'    => 'wp_template',
		'title'   => 'Home',
		'content' => '<!-- wp:paragraph --><p>old</p><!-- /wp:paragraph -->',
		'source'  => 'theme',
		'wp_id'   => 55,
	);
	$args   = array( 'id' => 'twentytwentyfive//home', 'type' => 'wp_template', 'content' => '<!-- wp:paragraph --><p>new</p><!-- /wp:paragraph -->' );
	$stored = c5_store_and_change( 'wp_update_template', $args, function () {
		$GLOBALS['posts'][55]->post_content = '<!-- wp:paragraph --><p>new</p><!-- /wp:paragraph -->';
	} );
	c5_ok( $stored['id'] > 0, 'template undo row exists' );
	$r = BT_MCP_Activity::undo( $stored['id'] );
	c5_noerr( $r, 'one-click undo of a template change succeeds' );
	c5_ok( false !== strpos( (string) $GLOBALS['posts'][55]->post_content, 'old' ), 'old template content is back' );
}

function test_activity_undo_refusals() {
	c5_reset();
	$stored = c5_store_and_change( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), function () {
		activate_plugin( 'hello-dolly/hello.php' );
	} );
	$GLOBALS['caps']['manage_options'] = false;
	$GLOBALS['users'][2] = array( 'ID' => 2, 'user_login' => 'editor', 'roles' => array() );
	$GLOBALS['user_id']  = 2;
	c5_code( BT_MCP_Activity::undo( $stored['id'] ), 'bt_mcp_forbidden', 'undo needs manage_options' );
	$GLOBALS['user_id'] = 1;
	$GLOBALS['caps']['manage_options'] = true;
	deactivate_plugins( array( 'hello-dolly/hello.php' ) );
	c5_code( BT_MCP_Activity::undo( $stored['id'] ), 'bt_mcp_undo_stale', 'changed item refuses one-click undo' );
	c5_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'stale refusal changed nothing' );

	$old = array(
		'id'           => 77,
		'tool_name'    => 'wp_activate_plugin',
		'state'        => wp_json_encode( array( 'plugin' => 'hello-dolly/hello.php', 'was_active' => false ) ),
		'after_sha'    => '',
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => '{}',
	);
	$GLOBALS['tables']['wp_bt_mcp_undo'][77] = $old;
	c5_code( BT_MCP_Activity::undo( 77 ), 'bt_mcp_undo_manual', 'a row from before the update has no one-click undo' );
	c5_code( BT_MCP_Activity::undo( 999 ), 'bt_mcp_undo_missing', 'missing row is refused' );
}

function test_activity_rows() {
	c5_reset();
	$stored = c5_store_and_change( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), function () {
		activate_plugin( 'hello-dolly/hello.php' );
	} );
	BT_MCP_Audit::log( 'wp_activate_plugin', array(), 'ok', 'undo=' . $stored['id'] );
	BT_MCP_Audit::log( 'wp_update_plugin', array(), 'error', 'bt_mcp_update_rolled_back undo=none' );
	BT_MCP_Audit::log( 'wp_activate_plugin', array(), 'denied', 'rule=H3' );
	$rows = BT_MCP_Activity::rows( 'all' );
	$done = array_values( array_filter( $rows, static function ( $r ) { return 'done' === $r['state_key']; } ) );
	$rolled = array_values( array_filter( $rows, static function ( $r ) { return 'rolled_back' === $r['state_key']; } ) );
	c5_ok( count( $done ) >= 1, 'done row is listed' );
	c5_ok( count( $rolled ) >= 1, 'rolled back row is listed' );
	c5_ok( $done[0]['undo_id'] > 0, 'done row with a fingerprint offers one-click undo' );
	c5_eq( $done[0]['undo'], '', 'one-click undo shows no manual note' );
	c5_eq( $rolled[0]['undo'], 'Already fixed', 'rolled back row says already fixed' );
	c5_eq( $rolled[0]['state'], 'Rolled back', 'rolled back row label' );
	foreach ( $rows as $r ) {
		c5_ok( false === strpos( $r['what'], 'park' ), 'activity text has no park word: ' . $r['what'] );
	}
}

function test_look_save() {
	c5_reset();
	c5_eq( BT_MCP_Admin_Screen::look(), 'dark', 'dark is the default look' );
	$_POST = array( 'bt_mcp_save_look' => '1', 'bt_mcp_look' => 'light' );
	BT_MCP_Admin::save();
	c5_eq( BT_MCP_Admin_Screen::look(), 'light', 'saved light look reads back' );
	$_POST = array( 'bt_mcp_save_look' => '1', 'bt_mcp_look' => 'purple' );
	$GLOBALS['settings_errors'] = array();
	BT_MCP_Admin::save();
	c5_eq( BT_MCP_Admin_Screen::look(), 'light', 'an unknown look is refused and changes nothing' );
	c5_ok( ! empty( $GLOBALS['settings_errors'] ), 'refused look reports a settings error' );
	$_POST = array( 'bt_mcp_save_look' => '1', 'bt_mcp_look' => 'auto' );
	BT_MCP_Admin::save();
	c5_eq( BT_MCP_Admin_Screen::look(), 'auto', 'saved Match device look reads back' );
	$_POST = array();
}

function test_timing_hours_save() {
	c5_reset();
	update_option( 'bt_mcp_mode', 'smart' );
	$_POST = array(
		'bt_mcp_save_mode'          => '1',
		'bt_mcp_timing_only'        => '1',
		'bt_mcp_snapshot_hours'     => '2',
		'bt_mcp_queue_expiry_hours' => '48',
	);
	BT_MCP_Admin::save();
	c5_eq( (int) get_option( 'bt_mcp_snapshot_before_update', 0 ), 120, 'saving the backup window in hours stores minutes' );
	c5_eq( get_option( 'bt_mcp_mode' ), 'smart', 'saving timing leaves the mode alone' );
	$_POST = array();
	c5_eq( BT_MCP_Admin_Screen::window_display( 120 ), array( 'unit' => 'hours', 'value' => 2 ), 'whole hours display as hours' );
	c5_eq( BT_MCP_Admin_Screen::window_display( 90 ), array( 'unit' => 'minutes', 'value' => 90 ), 'a part-hour value displays in minutes' );
	c5_eq( BT_MCP_Admin_Screen::window_display( 0 ), array( 'unit' => 'hours', 'value' => 0 ), 'zero displays as 0 hours' );

	// The mode form no longer carries timing fields, so a stale tab cannot restore them.
	$_POST = array( 'bt_mcp_save_mode' => '1', 'bt_mcp_mode' => 'smart', 'bt_mcp_queue_expiry_hours' => '12', 'bt_mcp_snapshot_before_update' => '5' );
	BT_MCP_Admin::save();
	c5_eq( (int) get_option( 'bt_mcp_snapshot_before_update', 0 ), 120, 'the mode form does not overwrite the backup window' );
	c5_eq( (int) BT_MCP_Queue::expiry_hours(), 48, 'the mode form does not overwrite the approval expiry' );
	$_POST = array();
}

function test_old_approvals_address() {
	c5_reset();
	$url = BT_MCP_Admin_Approvals::redirect_target();
	c5_ok( false !== strpos( $url, 'page=bt-mcp' ), 'old approvals address points at the settings screen' );
	c5_ok( false !== strpos( $url, 'tab=approvals' ), 'old approvals address opens the Approvals tab' );
}

function test_render_screen() {
	c5_reset();
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	update_option( 'bt_mcp_mode', 'smart' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, 'data-look="dark"' ), 'screen wrapper carries the default dark look' );
	foreach ( array( 'Overview', 'Approvals', 'Other plugins', 'Activity', 'Advanced' ) as $tab ) {
		c5_ok( false !== strpos( $out, $tab ), 'tab link present: ' . $tab );
	}
	c5_ok( false !== strpos( $out, 'How much can your agent do on its own?' ), 'mode question present' );
	c5_ok( false !== strpos( $out, 'What Smart asks about' ), 'Smart explanation shown in Smart' );
	c5_ok( false !== strpos( $out, 'Skip the extra checks' ), 'extras section present' );
	c5_ok( false !== strpos( $out, 'Always asks you' ), 'always asks section present' );
	c5_ok( false !== strpos( $out, 'Connection check' ), 'connection check renamed' );
	c5_ok( false !== strpos( $out, 'bt_mcp_save_mode' ), 'a real mode form Save button exists without JavaScript' );
	c5_ok( false !== strpos( $out, 'WordPress has the Abilities API' ), 'connection check lists the Abilities API diagnostic' );
	c5_ok( false !== strpos( $out, 'cannot be confirmed here' ), 'the authorization check does not claim a pass it cannot confirm' );
	$formpos = strpos( $out, 'id="bt-mcp-extras-form"' );
	$hidpos  = strpos( $out, 'name="bt_mcp_extra_switches[snippet_email]"' );
	c5_ok( false !== $formpos && false !== $hidpos && $hidpos > $formpos, 'hidden snippet switches post inside the extras form' );
	c5_ok( false === strpos( $out, 'name="bt_mcp_snapshot_before_update"' ), 'the mode form carries no stale timing field' );
	c5_ok( false === stripos( $out, 'preflight' ), 'no preflight jargon outside Advanced' );
	c5_ok( false === strpos( $out, 'UUID' ), 'no UUID jargon on Overview' );
	c5_ok( false === stripos( $out, 'park' ), 'no park jargon on Overview' );

	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'advanced' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$adv = ob_get_clean();
	c5_ok( false !== strpos( $adv, 'Who can connect an agent' ), 'Advanced accounts card present' );
	c5_ok( false !== strpos( $adv, 'Timing' ), 'Advanced timing card present' );
	c5_ok( false !== strpos( $adv, 'A backup counts as fresh for' ), 'Advanced backup window present' );
	c5_ok( false !== strpos( $adv, 'Let the agent use other plugins' ), 'Advanced bridge switch present' );
	c5_ok( false !== strpos( $adv, 'Which app can do what' ), 'Advanced seats card present' );
	c5_ok( false !== strpos( $adv, 'For connecting an app' ), 'Advanced connection card present' );
	c5_ok( false !== strpos( $adv, '/wp-json/bt-mcp/mcp' ), 'connection address shown in Advanced' );
	$_GET = array();
}

function test_group_run_control() {
	c5_reset();
	add_action( 'wp_abilities_api_categories_init', 'c2_register_categories' );
	add_action( 'wp_abilities_api_init', 'c2_register_abilities' );
	do_action( 'wp_abilities_api_categories_init' );
	do_action( 'wp_abilities_api_init' );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'plugins' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, 'bt_mcp_ability_policy_all[' ), 'Other plugins renders a group-wide control' );
	c5_ok( false !== strpos( $out, 'value="run"' ), 'the group-wide control keeps Run' );
	c5_ok( false !== strpos( $out, 'bt_mcp_ability_policy_all_confirm[' ), 'the group-wide Run keeps its money/email confirm box' );
	$_GET = array();

	$GLOBALS['user_id'] = 2;
	$r                  = BT_MCP_Queue::can_decide();
	c5_ok( is_wp_error( $r ) && false === stripos( $r->get_error_message(), 'park' ), 'waiting-call permission message has no park word' );
	$GLOBALS['user_id'] = 1;
}

function test_activity_rollback_and_hints() {
	c5_reset();
	BT_MCP_Audit::log( 'wp_activate_snippet', array( 'id' => 3 ), 'error', 'bt_mcp_snippet_health_failed rolled_back=1' );
	$rolled = BT_MCP_Activity::rows( 'rolled_back' );
	c5_ok( count( $rolled ) >= 1 && 'Rolled back' === $rolled[0]['state'], 'a snippet health failure is listed as rolled back' );
	c5_ok( 'Already fixed' === $rolled[0]['undo'], 'a rolled back snippet says already fixed' );

	$GLOBALS['tables']['wp_bt_mcp_undo'][88] = array(
		'id'           => 88,
		'tool_name'    => 'wp_update_post',
		'state'        => '{}',
		'after_sha'    => '',
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => wp_json_encode( array( 'note' => 'Use the undo table (B7).' ) ),
	);
	BT_MCP_Audit::log( 'wp_update_post', array( 'id' => 5 ), 'ok', 'undo=88' );
	$post = null;
	foreach ( BT_MCP_Activity::rows( 'done' ) as $row ) {
		if ( 'wp_update_post' === $row['tool'] ) {
			$post = $row;
			break;
		}
	}
	c5_ok( null !== $post && 'See post revisions' === $post['undo'], 'a post row points at WordPress revisions instead of a raw ledger hint' );

	$GLOBALS['tables']['wp_bt_mcp_undo'][89] = array(
		'id'           => 89,
		'tool_name'    => 'wp_update_plugin',
		'state'        => '{}',
		'after_sha'    => '',
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => wp_json_encode( array( 'note' => "Plugin files are not in the ledger; roll back from the covering snapshot (B7) or core's upgrader copy." ) ),
	);
	BT_MCP_Audit::log( 'wp_update_plugin', array( 'plugin' => 'x/x.php' ), 'ok', 'undo=89' );
	$plug = null;
	foreach ( BT_MCP_Activity::rows( 'done' ) as $row ) {
		if ( 'wp_update_plugin' === $row['tool'] ) {
			$plug = $row;
			break;
		}
	}
	c5_ok( null !== $plug && false === strpos( $plug['undo'], '(B7)' ) && false !== strpos( $plug['undo'], 'snapshot' ), 'an Activity ledger hint hides the rule code' );

	// A snippet health failure that was not switched off or left the site broken is not "Already fixed".
	BT_MCP_Audit::log( 'wp_activate_snippet', array( 'id' => 4 ), 'error', 'bt_mcp_snippet_health_failed still_broken=1' );
	BT_MCP_Audit::log( 'wp_activate_snippet', array( 'id' => 5 ), 'error', 'bt_mcp_snippet_health_failed rolled_back=0' );
	$needs = 0;
	foreach ( BT_MCP_Activity::rows( 'all' ) as $row ) {
		if ( 'wp_activate_snippet' === $row['tool'] && 'failed' === $row['state_key'] && 'Needs a look' === $row['state'] ) {
			++$needs;
		}
	}
	c5_ok( $needs >= 2, 'a snippet that stayed broken or was not switched off says Needs a look' );

	$GLOBALS['tables']['wp_bt_mcp_undo'][90] = array(
		'id'           => 90,
		'tool_name'    => 'wp_switch_theme',
		'state'        => '{}',
		'after_sha'    => '',
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => wp_json_encode( array( 'tool' => 'wp_switch_theme', 'args' => array( 'stylesheet' => 'blocksy' ) ) ),
	);
	BT_MCP_Audit::log( 'wp_switch_theme', array( 'stylesheet' => 'blocksy' ), 'ok', 'undo=90' );
	$theme = null;
	foreach ( BT_MCP_Activity::rows( 'done' ) as $row ) {
		if ( 'wp_switch_theme' === $row['tool'] ) {
			$theme = $row;
			break;
		}
	}
	c5_ok( null !== $theme && false !== strpos( $theme['undo'], 'Appearance' ), 'an older theme-switch row says how to switch back' );
}

function test_undo_permission_parity() {
	c5_reset();
	$GLOBALS['caps']['edit_css'] = false;
	$GLOBALS['tables']['wp_bt_mcp_undo'][91] = array(
		'id'           => 91,
		'tool_name'    => 'wp_update_custom_css',
		'state'        => wp_json_encode( array( 'stylesheet' => 'blocksy', 'css' => 'body{}' ) ),
		'after_sha'    => str_repeat( 'a', 64 ),
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => '{}',
	);
	c5_code( BT_MCP_Activity::undo( 91 ), 'bt_mcp_forbidden', 'undoing CSS needs the edit_css capability' );
	$GLOBALS['caps']['edit_css'] = true;

	$GLOBALS['caps']['edit_post'] = false;
	$GLOBALS['tables']['wp_bt_mcp_undo'][92] = array(
		'id'           => 92,
		'tool_name'    => 'wp_update_template',
		'state'        => wp_json_encode( array( 'wp_id' => 55, 'content' => 'old', 'title' => 'Home' ) ),
		'after_sha'    => str_repeat( 'b', 64 ),
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => '{}',
	);
	c5_code( BT_MCP_Activity::undo( 92 ), 'bt_mcp_forbidden', 'undoing a template needs edit_post on the template' );
	$GLOBALS['caps']['edit_post'] = true;
}

function test_activity_undo_deletes_absent_option() {
	c5_reset();
	unset( $GLOBALS['options']['c5_absent'] );
	$args   = array( 'settings' => array( 'c5_absent' => 'on' ) );
	$stored = c5_store_and_change( 'wp_update_site_settings', $args, function () {
		update_option( 'c5_absent', 'on' );
	} );
	c5_ok( $stored['id'] > 0, 'ledger row for a newly created setting exists' );
	$r = BT_MCP_Activity::undo( $stored['id'] );
	c5_noerr( $r, 'one-click undo of a new site setting succeeds' );
	c5_ok( ! array_key_exists( 'c5_absent', $GLOBALS['options'] ), 'an option that was absent before is deleted again' );
}

function test_last_night_counts_changes_only() {
	c5_reset();
	BT_MCP_Audit::log( 'wp_get_post', array( 'id' => 1 ), 'ok', '' );
	BT_MCP_Audit::log( 'wp_update_post', array( 'id' => 1 ), 'ok', '' );
	BT_MCP_Audit::log( 'wp_update_post', array( 'id' => 2 ), 'ok', 'undo=none no_change=1' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, '1 changes made' ), 'Last night counts changes, not read calls' );
	$_GET = array();
}
