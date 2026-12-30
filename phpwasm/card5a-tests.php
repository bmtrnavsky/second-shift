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
	$GLOBALS['pagenow'] = 'options-general.php';
	$_GET = array( 'page' => 'bt-mcp' );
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
	$_GET = array();
	unset( $GLOBALS['pagenow'] );
}

function test_timing_hours_save() {
	c5_reset();
	update_option( 'bt_mcp_mode', 'smart' );
	$GLOBALS['pagenow'] = 'options-general.php';
	$_GET = array( 'page' => 'bt-mcp' );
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
	$_GET = array();
	unset( $GLOBALS['pagenow'] );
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
	c5_ok( false === strpos( $out, 'name="bt_mcp_extra_switches[snippet_email]"' ), 'the Smart extras form does not post hidden snippet switches' );
	c5_ok( false !== strpos( $out, 'class="ss-mode-tag" data-tag="' ), 'each mode tag carries its default label for the keyboard update' );
	c5_ok( false !== strpos( $out, '<input type="hidden" form="bt-mcp-mode-form" name="bt_mcp_yolo_owner_confirm" value="1" />' ), 'the save bar sends the owner backup confirm when no backup plugin is active' );
	c5_ok( false !== strpos( $out, 'id="ss-savebar-yolo-box" form="bt-mcp-mode-form" name="bt_mcp_yolo_confirm"' ), 'the save bar YOLO box sends the standard confirm too' );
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
	c5_ok( false !== strpos( $out, '>Run</button>' ) && false !== strpos( $out, '>Ask</button>' ) && false !== strpos( $out, '>Block</button>' ), 'group buttons are labeled Run, Ask, Block' );
	c5_ok( false !== strpos( $out, 'bt_mcp_ability_policy_all_confirm[' ), 'the group-wide Run keeps its money/email confirm box' );
	c5_ok( false !== strpos( $out, 'is-on">' ), 'default rows mark their active Run/Ask/Block choice' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'advanced' );
	BT_MCP_Audit::log( 'bt-mcp/admin-pin', array( 'user_id' => 1 ), 'ok', 'connecting 2->2 admin 1->1 uuid a1b2c3d4->e5f60708' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$adv = ob_get_clean();
	c5_ok( false !== strpos( $adv, 'data-submit-name="bt_mcp_save_admin"' ), 'Advanced admin-account form wires savebar submit name' );
	c5_ok( false === strpos( $adv, 'a1b2c3d4' ) && false === strpos( $adv, 'e5f60708' ) && false !== strpos( $adv, 'uuid [masked]' ), 'Advanced audit table masks old admin-pin password UUIDs' );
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

function test_undo_after_sha_under_lock() {
	c5_reset();
	update_option( 'blogname', 'Old name' );
	$args    = array( 'settings' => array( 'blogname' => 'New name' ) );
	$capture = BT_MCP_Undo::capture( 'wp_update_site_settings', $args );
	$id      = BT_MCP_Undo::store( 1, 'wp_update_site_settings', $args, $capture );
	c5_ok( (int) $id > 0, 'lock test: ledger row stored' );
	BT_MCP_Change_Guard::arm_after( (int) $id, 'wp_update_site_settings', $args );
	$guard = BT_MCP_Change_Guard::begin_change( 'wp_update_site_settings', array(), array( 'target' => 'site_settings', 'option_names' => array( 'blogname' ) ) );
	c5_noerr( $guard, 'lock test: guarded change opens' );
	if ( ! is_wp_error( $guard ) ) {
		update_option( 'blogname', 'New name' );
		BT_MCP_Change_Guard::complete_change( $guard );
	}
	$row = BT_MCP_Undo::row( $id );
	$now = BT_MCP_Undo::capture( 'wp_update_site_settings', $args );
	c5_eq( (string) $row['after_sha'], (string) $now['state_sha'], 'guarded change records the after fingerprint before returning' );
	update_option( 'blogname', 'Later edit' );
	c5_code( BT_MCP_Activity::undo( (int) $id ), 'bt_mcp_undo_stale', 'a later edit after the guarded change refuses undo' );
}

function test_undo_eligibility_theme_mod_and_template_title() {
	c5_reset();
	update_option( 'theme_mods_blocksy', array( 'existing' => 'yes' ) );
	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'key' => 'missing_key' ) );
	c5_noerr( $r, 'deleting an absent theme mod succeeds' );
	c5_ok( is_array( $r ) && false === $r['deleted'] && false === $r['changed'], 'an absent theme mod reports changed false' );
	$capture = BT_MCP_Undo::capture( 'wp_delete_theme_mod', array( 'key' => 'missing_key' ) );
	$id      = BT_MCP_Undo::store( 1, 'wp_delete_theme_mod', array( 'key' => 'missing_key' ), $capture );
	BT_MCP_Undo::record_after( (int) $id, 'wp_delete_theme_mod', array( 'key' => 'missing_key' ) );
	BT_MCP_Undo::clear_after( (int) $id );
	c5_eq( (string) BT_MCP_Undo::row( $id )['after_sha'], '', 'a no-op change is cleared of its fingerprint' );

	$content = '<!-- wp:paragraph --><p>same</p><!-- /wp:paragraph -->';
	$GLOBALS['posts'][55] = (object) array( 'ID' => 55, 'post_type' => 'wp_template', 'post_title' => 'Old title', 'post_content' => $content, 'post_status' => 'publish' );
	$GLOBALS['c4b_block_templates']['twentytwentyfive//home'] = (object) array(
		'id'      => 'twentytwentyfive//home',
		'type'    => 'wp_template',
		'title'   => 'Old title',
		'content' => $content,
		'source'  => 'theme',
		'wp_id'   => 55,
	);
	$args    = array( 'id' => 'twentytwentyfive//home', 'type' => 'wp_template', 'content' => $content, 'title' => 'New title' );
	$capture = BT_MCP_Undo::capture( 'wp_update_template', $args );
	$id      = BT_MCP_Undo::store( 1, 'wp_update_template', $args, $capture );
	BT_MCP_Change_Guard::arm_after( (int) $id, 'wp_update_template', $args );
	$r = bt_mcp_handle_wp_update_template( $args );
	c5_noerr( $r, 'title-only template change succeeds' );
	c5_ok( is_array( $r ) && true === $r['changed'], 'title-only template change reports changed true' );
	c5_ok( '' !== (string) BT_MCP_Undo::row( $id )['after_sha'], 'title-only template change gets a fingerprint' );
}

function test_activity_undo_wpcode() {
	c5_reset();
	if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( 'wpcode/set-snippet-status' ) ) {
		do_action( 'wp_abilities_api_categories_init' );
		do_action( 'wp_abilities_api_init' );
	}
	update_option( 'bt_mcp_mode', 'yolo' );
	update_option( 'c2_wpcode_snippets', array( 5 => array( 'code' => 'echo 1;', 'code_type' => 'php', 'active' => false ) ) );
	$args   = array( 'ability' => 'wpcode/set-snippet-status', 'input' => array( 'id' => 5, 'active' => true ), 'dry_run' => false );
	$stored = c5_store_and_change( 'wp_run_ability', $args, function () use ( $args ) {
		bt_mcp_handle_wp_run_ability( $args );
	} );
	c5_ok( $stored['id'] > 0, 'wpcode activation ledger row exists' );
	BT_MCP_Audit::log( 'wp_run_ability', array( 'ability' => 'wpcode/set-snippet-status' ), 'ok', 'undo=' . $stored['id'] );
	$saved = get_option( 'c2_wpcode_snippets', array() );
	c5_ok( ! empty( $saved[5]['active'] ), 'wpcode snippet is on after the call' );
	$found = null;
	foreach ( BT_MCP_Activity::rows( 'done' ) as $row ) {
		if ( 'wp_run_ability' === $row['tool'] && $row['undo_id'] > 0 ) {
			$found = $row;
			break;
		}
	}
	c5_ok( null !== $found, 'activity offers one-click undo for the WPCode snippet' );
	if ( $found ) {
		$r = BT_MCP_Activity::undo( (int) $found['undo_id'] );
		c5_noerr( $r, 'one-click undo of a WPCode snippet succeeds' );
		$saved = get_option( 'c2_wpcode_snippets', array() );
		c5_ok( empty( $saved[5]['active'] ), 'WPCode snippet is off again after undo' );
	}

	// A theme_mods option absent before the first mod change is deleted again on undo.
	c5_reset();
	unset( $GLOBALS['options']['theme_mods_blocksy'] );
	$stored = c5_store_and_change( 'wp_update_theme_mod', array( 'key' => 'first', 'value' => 'one' ), function () {
		update_option( 'theme_mods_blocksy', array( 'first' => 'one' ) );
	} );
	$r = BT_MCP_Activity::undo( (int) $stored['id'] );
	c5_noerr( $r, 'one-click undo of a first theme mod succeeds' );
	c5_ok( ! array_key_exists( 'theme_mods_blocksy', $GLOBALS['options'] ), 'a theme_mods option absent before is deleted again on undo' );
}

function test_undo_per_target_plugin_and_permalink_probe() {
	c5_reset();
	$args = array( 'plugin' => 'hello-dolly/hello.php' );
	$capture = BT_MCP_Undo::capture( 'wp_activate_plugin', $args );
	$id = BT_MCP_Undo::store( 1, 'wp_activate_plugin', $args, $capture );
	$row = BT_MCP_Undo::row( $id );
	$GLOBALS['tables']['wp_bt_mcp_undo'][ $id ]['after_sha'] = (string) $row['state_sha'];
	$GLOBALS['caps']['activate_plugins'] = true;
	$GLOBALS['caps']['activate_plugin_deny'] = array( 'hello-dolly/hello.php' );
	c5_code( BT_MCP_Activity::undo( (int) $id ), 'bt_mcp_forbidden', 'plugin undo needs activate_plugin for that target' );
	unset( $GLOBALS['caps']['activate_plugin_deny'] );

	c5_reset();
	update_option( 'permalink_structure', '' );
	update_option( 'category_base', '' );
	update_option( 'tag_base', '' );
	bt_mcp_test_add_post( 60, array( 'post_name' => 'hello', 'post_status' => 'publish', 'post_type' => 'post' ) );
	$state = array(
		'options' => array(
			'permalink_structure' => '%postname%/',
			'category_base'       => '',
			'tag_base'            => '',
		),
		'exists'  => array(
			'permalink_structure' => true,
			'category_base'       => true,
			'tag_base'            => true,
		),
	);
	$id = BT_MCP_Undo::store( 1, 'wp_update_permalink_structure', array(), array( 'state' => $state, 'hint' => array() ) );
	$now = BT_MCP_Undo::capture( 'wp_update_permalink_structure', array() );
	$GLOBALS['tables']['wp_bt_mcp_undo'][ $id ]['after_sha'] = (string) $now['state_sha'];
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$code = false !== strpos( (string) $url, 'hello' ) ? 404 : 200;
		return array( 'response' => array( 'code' => $code ), 'body' => 404 === $code ? 'not found' : 'home content' );
	};
	c5_code( BT_MCP_Activity::undo( (int) $id ), 'bt_mcp_undo_site_failed', 'permalink undo fails when the post URL probe fails' );
}

function test_activity_rollback_labels_and_args_hints() {
	c5_reset();
	BT_MCP_Audit::log( 'wp_update_plugin', array( 'plugin' => 'x/x.php' ), 'error', 'bt_mcp_update_rolled_back rolled_back=0' );
	BT_MCP_Audit::log( 'wp_update_site_settings', array(), 'error', 'bt_mcp_change_reverted still_broken=1' );
	$needs = 0;
	foreach ( BT_MCP_Activity::rows( 'all' ) as $row ) {
		if ( 'failed' === $row['state_key'] && 'Needs a look' === $row['state'] ) {
			++$needs;
		}
	}
	c5_ok( $needs >= 2, 'failed rollback and still-broken reverts read Needs a look' );

	$GLOBALS['tables']['wp_bt_mcp_undo'][93] = array(
		'id'           => 93,
		'tool_name'    => 'wp_update_site_settings',
		'state'        => '{}',
		'after_sha'    => '',
		'status'       => 'linked',
		'state_sha'    => '',
		'restore_hint' => wp_json_encode( array( 'tool' => 'wp_update_site_settings', 'args' => array( 'settings' => array( 'blogname' => 'Old' ) ) ) ),
	);
	BT_MCP_Audit::log( 'wp_update_site_settings', array(), 'ok', 'undo=93' );
	$found = null;
	foreach ( BT_MCP_Activity::rows( 'done' ) as $row ) {
		if ( 'wp_update_site_settings' === $row['tool'] ) {
			$found = $row;
			break;
		}
	}
	c5_ok( null !== $found && false !== strpos( $found['undo'], 'blogname' ) && false === strpos( $found['undo'], 'Undo by hand' ), 'an args-only settings hint names what to put back' );
}

function test_held_email_token_and_queue_limits() {
	c5_reset();
	$GLOBALS['tables']['wp_bt_mcp_pending'] = array();
	$args = array( 'ability' => 'woocommerce/order-update-status', 'input' => array( 'id' => 7, 'customer_email' => 'cust@example.test' ), 'dry_run' => false );
	c5_ok( BT_MCP_Queue::hold_email( array( 'to' => 'cust@example.test', 'subject' => 'Hi', 'message' => 'Body' ), 'wp_run_ability', $args ), 'held email row stored' );
	$rows = BT_MCP_Queue::pending();
	c5_eq( count( $rows ), 1, 'held email is pending' );
	$email  = $rows[0];
	$issued = BT_MCP_Admin_Approvals::issue_token( (string) $email['approval_id'] );
	c5_noerr( $issued, 'held email can issue a one-time code' );
	if ( is_array( $issued ) ) {
		$replay = $args + array( 'approval_token' => (string) $issued['approval_token'] );
		$check  = BT_MCP_Capabilities::check_approval( 'wp_run_ability', $replay, '', false );
		c5_ok( ! is_wp_error( $check ), 'the held email code is valid for repeating the call' );
	}
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals' );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, 'Use a one-time code instead' ), 'held email card has the one-time code button' );
	$_GET = array();
	BT_MCP_Queue::settle_emails_for_binding( BT_MCP_Queue::binding( 'wp_run_ability', $args ), (string) $email['approval_id'] );
	$row = BT_MCP_Queue::get( (string) $email['approval_id'] );
	c5_eq( (string) $row['status'], 'executed', 'repeating the call settles the held email row' );

	// Expired rows do not count; a full queue refuses another held email.
	$GLOBALS['tables']['wp_bt_mcp_pending'] = array();
	$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
	$past   = gmdate( 'Y-m-d H:i:s', time() - 60 );
	$now    = gmdate( 'Y-m-d H:i:s' );
	for ( $i = 1; $i <= 100; $i++ ) {
		$GLOBALS['tables']['wp_bt_mcp_pending'][ $i ] = array(
			'id'          => $i,
			'type'        => 'call',
			'approval_id' => sprintf( '%016x', $i ),
			'status'      => 'pending',
			'user_id'     => 1,
			'tool_name'   => 'wp_update_user',
			'binding'     => hash( 'sha256', 'b' . $i ),
			'args_enc'    => 'x',
			'target'      => 't',
			'rule'        => 'L1',
			'reason'      => 'r',
			'before_sha'  => '',
			'created_at'  => $now,
			'expires_at'  => $future,
		);
	}
	$GLOBALS['tables']['wp_bt_mcp_pending'][101] = array(
		'id'          => 101,
		'type'        => 'call',
		'approval_id' => sprintf( '%016x', 101 ),
		'status'      => 'pending',
		'user_id'     => 1,
		'tool_name'   => 'wp_update_user',
		'binding'     => hash( 'sha256', 'b101' ),
		'args_enc'    => 'x',
		'target'      => 't',
		'rule'        => 'L1',
		'reason'      => 'r',
		'before_sha'  => '',
		'created_at'  => $now,
		'expires_at'  => $past,
	);
	c5_eq( BT_MCP_Queue::pending_count(), 100, 'pending count leaves out an expired row' );
	c5_ok( false === BT_MCP_Queue::hold_email( array( 'to' => 'x@example.test', 'subject' => 's', 'message' => 'm' ), 'wp_run_ability', array( 'ability' => 'a/b', 'dry_run' => false ) ), 'email hold is refused when the queue is full' );
	$second = BT_MCP_Queue::pending( 10, 10 );
	c5_eq( count( $second ), 10, 'pending list paginates past the first hundred' );
	c5_eq( isset( $second[0]['id'] ) ? (int) $second[0]['id'] : 0, 11, 'pending list offset starts at the eleventh row' );

	// The Approvals tab renders page links when legacy rows exceed one page.
	$GLOBALS['tables']['wp_bt_mcp_pending'][102] = array(
		'id'          => 102,
		'type'        => 'call',
		'approval_id' => sprintf( '%016x', 102 ),
		'status'      => 'pending',
		'user_id'     => 1,
		'tool_name'   => 'wp_update_user',
		'binding'     => hash( 'sha256', 'b102' ),
		'args_enc'    => 'x',
		'target'      => 't',
		'rule'        => 'L1',
		'reason'      => 'r',
		'before_sha'  => '',
		'created_at'  => $now,
		'expires_at'  => $future,
	);
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals', 'paged' => 2 );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$appr = ob_get_clean();
	c5_ok( false !== strpos( $appr, 'Page 2 of 2' ) && false !== strpos( $appr, 'Previous page' ), 'Approvals tab paginates when more than 100 rows exist' );
	$_GET = array();
}

function test_health_unknown_backup_chip_and_look_readback() {
	c5_reset();
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', 'loopback down' );
	};
	delete_transient( 'bt_mcp_screen_health' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	$out = '';
	ob_start();
	try {
		BT_MCP_Admin_Screen::render();
		$out = ob_get_clean();
	} catch ( Throwable $e ) {
		ob_end_clean();
		c5_ok( false, 'health render threw ' . get_class( $e ) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() );
	}
	c5_ok( false !== strpos( $out, 'Site could not be checked' ), 'an unavailable site check is not shown as healthy' );
	c5_ok( false === strpos( $out, 'Site is healthy' ), 'unknown health never claims the site is healthy' );
	delete_transient( 'bt_mcp_screen_health' );
	$GLOBALS['remote_get_handler'] = 'c5_site_handler';
	$_GET = array();

	c5_reset();
	smart_full_provider( true );
	$GLOBALS['smart_sets'] = array( array( 'timestamp' => 1700000000 ) );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, 'Backed up ' . wp_date( 'M j, Y, g:i A', 1700000000 ) ), 'an old backup chip shows the date and site-local clock time' );
	smart_full_provider( false );
	$_GET = array();

	c5_reset();
	$GLOBALS['mangle_meta']['bt_mcp_look'] = 'dark';
	$GLOBALS['pagenow'] = 'options-general.php';
	$_GET = array( 'page' => 'bt-mcp' );
	$_POST = array( 'bt_mcp_save_look' => '1', 'bt_mcp_look' => 'light' );
	BT_MCP_Admin::save();
	c5_eq( BT_MCP_Admin_Screen::look(), 'dark', 'a look that does not read back is not reported saved' );
	$audit = end( $GLOBALS['audit_rows'] );
	c5_ok( is_array( $audit ) && 'bt-mcp/admin-look' === $audit['tool_name'] && 'error' === $audit['result'], 'a failed look save writes an audit row' );
	$errors = end( $GLOBALS['settings_errors'] );
	c5_ok( is_array( $errors ) && false !== strpos( implode( ' ', array_map( 'strval', $errors ) ), 'NOT saved' ), 'a failed look save shows an error' );
	$_POST = array();
	$_GET = array();
	unset( $GLOBALS['pagenow'] );

	$css = isset( $GLOBALS['card5a_assets']['css'] ) ? (string) $GLOBALS['card5a_assets']['css'] : '';
	$js  = isset( $GLOBALS['card5a_assets']['js'] ) ? (string) $GLOBALS['card5a_assets']['js'] : '';
	c5_ok( '' !== $css && false === strpos( $css, 'body.bt-mcp-screen {' ) && false !== strpos( $css, '.ss[data-look="dark"]' ), 'palette variables live on the screen wrapper' );
	c5_ok( false !== strpos( $css, 'outline: 2px solid var(--leadh)' ), 'focus outline uses a light-mode contrast color' );
	c5_ok( false !== strpos( $css, '#wpfooter a { color: #6EA8FF; }' ), 'footer links get the dark link color' );
	c5_ok( '' !== $js && false !== strpos( $js, '.ss-mode-tag' ), 'keyboard mode change updates the visible Selected label' );
}

function test_approve_failure_message_and_b7_reason() {
	c5_reset();
	$msg = BT_MCP_Admin_Approvals::failure_message( array( 'status' => 'failed', 'result' => 'bt_mcp_forbidden: You cannot do that.' ) );
	c5_ok( false !== strpos( $msg, 'You cannot do that.' ) && false === strpos( $msg, 'bt_mcp_forbidden' ), 'approve replay failure carries the explanation without the code' );
	c5_eq( BT_MCP_Admin_Approvals::failure_message( array( 'status' => 'executed', 'result' => 'ok' ) ), '', 'a successful approve has no failure message' );

	smart_full_provider( true );
	$GLOBALS['smart_sets'] = array();
	$v = BT_MCP_Risk::classify( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	c5_eq( isset( $v['rule'] ) ? $v['rule'] : '', 'B7', 'update without a covering backup parks under B7' );
	$reason = isset( $v['reason'] ) ? (string) $v['reason'] : '';
	c5_ok( false !== strpos( $reason, 'backup' ) && false === strpos( $reason, 'wp_create_snapshot' ), 'B7 reason is plain words without tool syntax' );
	smart_full_provider( false );

	// Save bar YOLO switch without a backup plugin needs both confirms.
	c5_reset();
	$GLOBALS['pagenow'] = 'options-general.php';
	$_GET = array( 'page' => 'bt-mcp' );
	$_POST = array(
		'bt_mcp_save_mode'          => '1',
		'bt_mcp_mode'               => 'yolo',
		'bt_mcp_yolo_confirm'       => '1',
		'bt_mcp_yolo_backup'        => 'owner_confirmed',
		'bt_mcp_yolo_owner_confirm' => '1',
	);
	BT_MCP_Admin::save();
	c5_eq( BT_MCP_Capabilities::mode(), 'yolo', 'the save bar YOLO switch saves without a backup plugin' );
	$_POST = array();

	// A Smart tab cannot overwrite snippet switches it never showed.
	c5_reset();
	update_option( 'bt_mcp_extra_switches', array( 'customer_email' => '0', 'snippet_email' => '1', 'snippet_files' => '0' ) );
	$_POST = array( 'bt_mcp_save_extra_switches' => '1', 'bt_mcp_extra_switches' => array( 'customer_email' => '1' ) );
	BT_MCP_Admin::save();
	$sw = BT_MCP_Mail_File_Switches::all();
	c5_ok( true === $sw['customer_email'] && true === $sw['snippet_email'] && false === $sw['snippet_files'], 'saving the Smart extras form keeps the hidden snippet switches' );
	$_POST = array();
	$_GET = array();
	unset( $GLOBALS['pagenow'] );
}

function test_screen_truth_fixes() {
	// Item 4: unknown health chip uses neutral icon and says what to do.
	c5_reset();
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'unknown', 'at' => time() ), 300 );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();
	c5_ok( false !== strpos( $out, 'Site could not be checked — click Check again' ), 'unknown health chip tells owner what to do' );
	c5_ok( false !== strpos( $out, 'stroke="var(--hmut)"' ), 'unknown health chip uses neutral icon' );
	c5_ok( false === strpos( $out, '<path d="M3 8.5l3.2 3.2L13 5"/></svg>Site could not be checked' ), 'unknown health chip does not show green tick' );

	// Item 5: Connection check headings match failing / unknown states.
	c5_ok( false !== strpos( $out, 'Web host sign-in header not checked yet' ), 'unknown auth_header heading matches unknown state' );
	$GLOBALS['wp_rewrite'] = new WP_Rewrite();
	$GLOBALS['wp_rewrite']->extra_rules_top = array( '^\.well-known/oauth-protected-resource$' => 'index.php?oauth=1' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$wk_out = ob_get_clean();
	c5_ok( false !== strpos( $wk_out, 'Nothing else claims the connection address' ), 'MCP Adapter well-known rules do not count as a conflict' );
	$GLOBALS['wp_rewrite']->extra_rules_top = array( '^wp-json/bt-mcp/mcp/?$' => 'index.php?someone_else=1' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$wk_out = ob_get_clean();
	c5_ok( false !== strpos( $wk_out, 'Another plugin claims the connection address' ), 'failing well_known heading matches failure' );
	c5_ok( false !== strpos( $wk_out, 'Second Shift and the MCP Adapter must stay on' ), 'conflict advice never says to disable MCP Adapter' );
	c5_ok( false === strpos( $wk_out, 'Nothing else claims the connection address' ), 'failing well_known does not show passing heading' );
	$GLOBALS['wp_rewrite']->extra_rules_top = array();

	// Item 7: automatic rollback (user_id 0) says Second Shift, not user #0.
	c5_reset();
	$GLOBALS['audit_rows'][] = array(
		'id'        => 901,
		'logged_at' => current_time( 'mysql' ),
		'user_id'   => 0,
		'tool_name' => 'wp_update_template',
		'target'    => 'id=twentytwentyfive//home',
		'result'    => 'error',
		'detail'    => 'bt_mcp_change_reverted recovery',
	);
	$rows = BT_MCP_Activity::rows( 'rolled_back', 20, 0 );
	c5_ok( count( $rows ) >= 1 && 'Second Shift' === $rows[0]['account'], 'automatic rollback attributes to Second Shift' );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'activity' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$act_out = ob_get_clean();
	c5_ok( false !== strpos( $act_out, 'by Second Shift' ) && false === strpos( $act_out, 'by user #0' ), 'Activity screen renders by Second Shift' );

	// Item 9: wp_update_user vs wp_delete_user carry distinct recovery notes.
	$GLOBALS['users'][7] = (object) array(
		'ID'    => 7,
		'roles' => array( 'editor' ),
		'data'  => (object) array( 'ID' => 7, 'user_login' => 'alice', 'user_email' => 'alice@example.com' ),
	);
	$upd = bt_mcp_capture_user( array( 'id' => 7 ), 'wp_update_user' );
	$del = bt_mcp_capture_user( array( 'id' => 7 ), 'wp_delete_user' );
	c5_ok( is_array( $upd ) && false === stripos( $upd['hint']['note'], 'deleted user' ), 'wp_update_user note does not mention deleted user' );
	c5_ok( is_array( $del ) && false !== stripos( $del['hint']['note'], 'deleted user' ), 'wp_delete_user note keeps deleted-user guidance' );

	// Item 10: upgraded-only YOLO note hidden on fresh site, shown on upgraded site.
	c5_reset();
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$fresh_ov = ob_get_clean();
	c5_ok( false === strpos( $fresh_ov, 'YOLO replaces the old full-autonomy checkbox' ), 'fresh install hides upgraded-only YOLO note' );
	update_option( 'bt_mcp_upgraded_from_legacy', '1', false );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$upg_ov = ob_get_clean();
	c5_ok( false !== strpos( $upg_ov, 'YOLO replaces the old full-autonomy checkbox' ), 'upgraded site shows YOLO replaces autonomy note' );
	delete_option( 'bt_mcp_upgraded_from_legacy' );

	// Follow-up: Approvals Undo line checks the ability, not only the tool name.
	c5_ok( true === BT_MCP_Activity::is_undoable_call( 'wp_run_ability', array( 'ability' => 'wpcode/set-snippet-status' ) ), 'wpcode/set-snippet-status is undoable' );
	c5_ok( false === BT_MCP_Activity::is_undoable_call( 'wp_run_ability', array( 'ability' => 'woocommerce/order-update-status' ) ), 'woocommerce/order-update-status is not undoable' );
	c5_ok( false === BT_MCP_Activity::is_undoable_call( 'wp_run_ability', array( 'ability' => 'ninjaforms/add-action' ) ), 'ninjaforms/add-action is not undoable' );
	c5_ok( false === BT_MCP_Activity::is_undoable_call( 'wp_run_ability', null ), 'wp_run_ability with unreadable args is not undoable' );
	c5_ok( true === BT_MCP_Activity::is_undoable_call( 'wp_switch_theme', array() ), 'built-in undoable tool stays undoable' );
	c5_ok( false === BT_MCP_Activity::is_undoable_call( 'wp_delete_user', array() ), 'built-in non-undoable tool stays non-undoable' );

	// Render the real Approvals tab for both wp_run_ability cases.
	c5_reset();
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	$future = gmdate( 'Y-m-d H:i:s', time() + 3600 );
	$now    = gmdate( 'Y-m-d H:i:s' );
	$GLOBALS['tables']['wp_bt_mcp_pending'] = array(
		1 => array(
			'id'           => 1,
			'approval_id'  => 'ap_wpcode_undo',
			'type'         => 'call',
			'status'       => 'pending',
			'user_id'      => 1,
			'tool_name'    => 'wp_run_ability',
			'target'       => 'wpcode/set-snippet-status',
			'reason'       => 'Switch snippet status.',
			'args_enc'     => BT_MCP_Queue::encrypt( array( 'ability' => 'wpcode/set-snippet-status', 'input' => array( 'id' => 5, 'active' => true ), 'dry_run' => false ) ),
			'created_at'   => $now,
			'expires_at'   => $future,
		),
	);
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$undo_yes = ob_get_clean();
	c5_ok( false !== strpos( $undo_yes, 'Can be undone after it runs' ), 'Approvals card for wpcode/set-snippet-status says it can be undone' );
	c5_ok( false === strpos( $undo_yes, 'Can&#039;t be undone' ), 'Approvals card for wpcode/set-snippet-status does not say cannot be undone' );

	$GLOBALS['tables']['wp_bt_mcp_pending'] = array(
		2 => array(
			'id'           => 2,
			'approval_id'  => 'ap_wc_noundo',
			'type'         => 'call',
			'status'       => 'pending',
			'user_id'      => 1,
			'tool_name'    => 'wp_run_ability',
			'target'       => 'woocommerce/order-update-status',
			'reason'       => 'Update order status.',
			'args_enc'     => BT_MCP_Queue::encrypt( array( 'ability' => 'woocommerce/order-update-status', 'input' => array( 'id' => 42, 'status' => 'completed' ), 'dry_run' => false ) ),
			'created_at'   => $now,
			'expires_at'   => $future,
		),
	);
	ob_start();
	BT_MCP_Admin_Screen::render();
	$undo_no = ob_get_clean();
	c5_ok( false !== strpos( $undo_no, 'Can&#039;t be undone' ), 'Approvals card for woocommerce/order-update-status says it cannot be undone' );
	c5_ok( false === strpos( $undo_no, 'Can be undone after it runs' ), 'Approvals card for woocommerce/order-update-status does not claim one-click undo' );

	$GLOBALS['tables']['wp_bt_mcp_pending'] = array(
		3 => array(
			'id'           => 3,
			'approval_id'  => 'ap_corrupt_noundo',
			'type'         => 'call',
			'status'       => 'pending',
			'user_id'      => 1,
			'tool_name'    => 'wp_run_ability',
			'target'       => 'unknown/ability',
			'reason'       => 'Unreadable args.',
			'args_enc'     => 'not-valid-ciphertext',
			'created_at'   => $now,
			'expires_at'   => $future,
		),
	);
	ob_start();
	BT_MCP_Admin_Screen::render();
	$undo_corrupt = ob_get_clean();
	c5_ok( false !== strpos( $undo_corrupt, 'Can&#039;t be undone' ), 'Approvals card for wp_run_ability with unreadable args says it cannot be undone' );
	c5_ok( false === strpos( $undo_corrupt, 'Can be undone after it runs' ), 'Approvals card with unreadable args does not claim one-click undo' );
	$GLOBALS['tables']['wp_bt_mcp_pending'] = array();
	$_GET = array();

	// Card 1: Activity never shows plain "Done" for a change with health=unknown;
	// it shows Unverified with a "Site could not be checked" note and still offers Undo.
	c5_reset();
	$GLOBALS['tables']['wp_bt_mcp_undo'][95] = array(
		'id'           => 95,
		'tool_name'    => 'wp_update_site_settings',
		'state'        => wp_json_encode( array( 'options' => array( 'date_format' => 'F j, Y' ) ) ),
		'after_sha'    => str_repeat( 'b', 64 ),
		'status'       => 'linked',
		'state_sha'    => str_repeat( 'a', 64 ),
		'restore_hint' => '{}',
	);
	BT_MCP_Audit::log( 'wp_update_site_settings', array( 'target' => 'site_settings' ), 'ok', 'undo=95 health=unknown' );
	$all_rows = BT_MCP_Activity::rows( 'all' );
	$unk_row  = null;
	foreach ( $all_rows as $r ) {
		if ( 'wp_update_site_settings' === $r['tool'] ) {
			$unk_row = $r;
			break;
		}
	}
	c5_ok( null !== $unk_row && 'Done' !== $unk_row['state'], 'Activity does not show plain Done when health is unknown (got ' . ( $unk_row ? $unk_row['state'] : 'none' ) . ')' );
	c5_ok( null !== $unk_row && 'Unverified' === $unk_row['state'] && 'unverified' === $unk_row['state_key'], 'Activity marks health=unknown row as Unverified' );
	c5_ok( null !== $unk_row && false !== stripos( $unk_row['more'], 'Site could not be checked' ), 'Activity health=unknown row explains site could not be checked' );
	c5_ok( null !== $unk_row && 95 === (int) $unk_row['undo_id'], 'Activity health=unknown row still offers one-click Undo' );

	// Recheck-unverified rollback (e.g. slow server) shows Rolled back — Check the site in a browser.
	BT_MCP_Audit::log( 'wp_activate_snippet', array( 'id' => 7 ), 'error', 'bt_mcp_snippet_health_failed recheck_unverified=1' );
	$rb_rows = BT_MCP_Activity::rows( 'rolled_back' );
	c5_ok( count( $rb_rows ) >= 1 && 'Rolled back' === $rb_rows[0]['state'] && 'Check the site in a browser' === $rb_rows[0]['undo'], 'recheck_unverified snippet rollback says Check the site in a browser' );

	// Card 1 blocker 2: in YOLO mode, a risky ability with no stored choice
	// (woocommerce/settings-update) shows Ask on the Other plugins screen until
	// the owner confirms Run; once confirmed as stored_choice=run it shows Run + checked confirm.
	$pl_row = new ReflectionMethod( 'BT_MCP_Admin_Screen', 'pl_row' );
	$pl_row->setAccessible( true );
	ob_start();
	$pl_row->invoke( null, array(
		'name'           => 'woocommerce/settings-update',
		'label'          => 'Update settings',
		'category'       => 'settings',
		'risky'          => true,
		'stored_choice'  => '',
		'choice'         => '',
		'changed'        => false,
		'default_action' => 'run',
	) );
	$pl_yolo_default = ob_get_clean();
	c5_ok(
		false !== strpos( $pl_yolo_default, 'name="bt_mcp_ability_policy_shown[woocommerce/settings-update]" value="ask"' ),
		'YOLO Other plugins row for unconfirmed risky ability shows Ask until owner confirms Run'
	);
	ob_start();
	$pl_row->invoke( null, array(
		'name'           => 'woocommerce/settings-update',
		'label'          => 'Update settings',
		'category'       => 'settings',
		'risky'          => true,
		'stored_choice'  => 'run',
		'choice'         => 'run',
		'changed'        => false,
		'default_action' => 'run',
	) );
	$pl_yolo_confirmed = ob_get_clean();
	c5_ok(
		false !== strpos( $pl_yolo_confirmed, 'name="bt_mcp_ability_policy_shown[woocommerce/settings-update]" value="run"' )
		&& false !== strpos( $pl_yolo_confirmed, 'checked' ),
		'YOLO Other plugins row shows Run with confirm checked once owner saved Run'
	);
}
