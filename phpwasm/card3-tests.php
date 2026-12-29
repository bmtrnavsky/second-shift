<?php
/**
 * Card 3 tests: overnight YOLO. The backup acknowledgment, the nightly
 * backup before risky calls, the one-at-a-time lock, the 7 a.m. email and
 * the MCP Adapter refusals.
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

function last_audit() {
	return $GLOBALS['audit_rows'] ? $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ] : array();
}

function c3_reset( $with_updraft = true ) {
	bt_mcp_snap_reset( $with_updraft );
	$GLOBALS['mail'] = array();
}

function c3_mode( $mode, $backup = null ) {
	if ( 'yolo' === $mode ) {
		$ack = array( 'user_id' => 1, 'time' => time() );
		if ( null !== $backup ) {
			$ack['backup'] = $backup;
		}
		update_option( 'bt_mcp_mode', 'yolo' );
		update_option( 'bt_mcp_yolo_ack', $ack );
		return;
	}
	delete_option( 'bt_mcp_yolo_ack' );
	update_option( 'bt_mcp_mode', $mode );
}

function c3_ledger() {
	$rows = get_option( 'bt_mcp_snapshot_ledger', array() );
	return is_array( $rows ) ? $rows : array();
}

function c3_morning() {
	return BT_MCP_Morning_Report::build( time() - 3600 );
}

/* ------------------------------------------------------------------ */

function test_yolo_ack() {
	c3_reset( true );
	noerr( BT_MCP_Admin::apply_mode( 'yolo', '0', true ), 'provider active: yolo with confirm box saves' );
	$ack = get_option( 'bt_mcp_yolo_ack' );
	ok( is_array( $ack ) && 'provider' === $ack['backup'] && (int) $ack['user_id'] > 0 && ! empty( $ack['time'] ), 'ack stores user, time and backup=provider' );
	eq( BT_MCP_Yolo_Night::backup_ack(), 'provider', 'backup_ack reads provider' );
	eq( BT_MCP_Capabilities::mode(), 'yolo', 'acked yolo resolves to yolo' );
	noerr( BT_MCP_Admin::apply_mode( 'smart', '0' ), 'back to smart' );
	eq( get_option( 'bt_mcp_yolo_ack', false ), false, 'leaving yolo clears the ack' );

	// No backup plugin: no free ride. The second box is required.
	c3_reset( false );
	code( BT_MCP_Admin::apply_mode( 'yolo', '0', true ), 'bt_mcp_yolo_backup_choice', 'no backup plugin: no choice refused' );
	code( BT_MCP_Admin::apply_mode( 'yolo', '0', true, null, 'provider' ), 'bt_mcp_yolo_backup_unavailable', 'provider choice without UpdraftPlus refused' );
	code( BT_MCP_Admin::apply_mode( 'yolo', '0', true, null, 'owner_confirmed' ), 'bt_mcp_yolo_backup_confirm', 'owner choice needs the second box' );
	eq( get_option( 'bt_mcp_mode', 'unset' ), 'unset', 'refused yolo wrote nothing' );
	noerr( BT_MCP_Admin::apply_mode( 'yolo', '0', true, null, 'owner_confirmed', true ), 'owner-confirmed yolo saves' );
	eq( BT_MCP_Yolo_Night::backup_ack(), 'owner_confirmed', 'backup_ack reads owner_confirmed' );

	// The separate confirm button (unlocked yolo path).
	c3_reset( true );
	c3_mode( 'yolo', 'owner_confirmed' );
	$GLOBALS['audit_rows'] = array();
	noerr( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'confirm button switches to provider' );
	eq( BT_MCP_Yolo_Night::backup_ack(), 'provider', 'button wrote provider' );
	$row = last_audit();
	eq( $row['tool_name'], 'bt-mcp/admin-yolo-ack', 'button audited' );
	eq( $row['result'], 'ok', 'button audit ok' );
	ok( false !== strpos( $row['detail'], 'owner_confirmed->provider' ), 'button audit names old and new' );
	code( BT_MCP_Admin::apply_yolo_backup_confirm( 'owner_confirmed', false ), 'bt_mcp_yolo_backup_confirm', 'button owner choice needs box' );
	$GLOBALS['mangle_option']['bt_mcp_yolo_ack'] = 'bad';
	code( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'bt_mcp_write_mismatch', 'button verifies by read-back' );
	bt_mcp_snap_reset( true );
	$GLOBALS['caps']['manage_options'] = false;
	code( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'bt_mcp_forbidden', 'button needs manage_options' );
	$GLOBALS['caps']['manage_options'] = true;
	c3_reset( true );
	code( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'bt_mcp_not_yolo', 'button refuses outside YOLO' );

	// Nonce and form fields exist in the settings screen source.
	$src = (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'];
	$screen = (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'];
	ok( false !== strpos( $src . $screen, "wp_nonce_field( 'bt_mcp_confirm_yolo_backup' )" ), 'confirm button form has a nonce field' );
	ok( false !== strpos( $src, "check_admin_referer( 'bt_mcp_confirm_yolo_backup' )" ), 'confirm button POST checks the nonce' );
}

/* ------------------------------------------------------------------ */

function test_nightly_backup() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );

	// First risky call: no fresh backup, so it starts one and asks for a retry.
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'N3w-pass' ) );
	code( $r, 'bt_mcp_backup_running', 'first risky call returns backup_running' );
	eq( edata( $r, 'retry_after' ), 120, 'backup_running carries retry_after 120' );
	eq( edata( $r, 'status' ), 409, 'backup_running is 409' );
	ok( false !== strpos( $r->get_error_message(), 'Carry on with other work' ) && false !== strpos( $r->get_error_message(), 'repeat this same call' ), 'backup_running message says carry on and repeat' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'nothing changed while backup takes off' );
	eq( count( BT_MCP_Queue::pending() ), 0, 'nothing queued while backup takes off' );
	$ledger = c3_ledger();
	eq( count( $ledger ), 1, 'one nightly backup scheduled' );
	eq( $ledger[0]['purpose'], 'on_demand', 'nightly backup is on_demand' );
	eq( $ledger[0]['entities'], array( 'db', 'plugins', 'themes' ), 'nightly backup covers db, plugins and themes' );
	$nonce = $ledger[0]['nonce'];
	ok( count( cron_events_for( 'updraft_backupnow_backup_all' ) ) + count( cron_events_for( 'updraft_backupnow_backup' ) ) + count( cron_events_for( 'updraft_backupnow_backup_database' ) ) >= 1 || count( $GLOBALS['cron'] ) >= 1, 'backup event scheduled' );

	// A second call while it runs: same answer, no second backup.
	$r2 = run( 'wp_update_user', array( 'id' => 2, 'password' => 'N3w-pass' ) );
	code( $r2, 'bt_mcp_backup_running', 'repeat call still backup_running' );
	eq( count( c3_ledger() ), 1, 'a second call starts no second backup' );

	// The backup finishes: the call runs and records the backup id.
	bt_mcp_snap_add_set( $nonce, time(), array( 'db', 'plugins', 'themes' ) );
	$r3 = run( 'wp_update_user', array( 'id' => 2, 'password' => 'N3w-pass' ) );
	noerr( $r3, 'call runs once the backup is finished' );
	eq( isset( $r3['backup'] ) ? $r3['backup'] : null, $nonce, 'result records the backup id' );
	ok( false !== strpos( last_audit()['detail'], 'backup=' . $nonce ), 'audit detail records the backup id' );
	$noted = BT_MCP_Queue::noted_since( 0 );
	eq( count( $noted ), 1, 'risky call noted for the morning report' );
	eq( $noted[0]['tool_name'], 'wp_update_user', 'note row names the tool' );
	eq( $noted[0]['target'], 'id=2', 'note row records the target summary' );
	ok( (int) $noted[0]['undo_id'] > 0, 'note row records the undo id' );
	eq( get_option( 'bt_mcp_yolo_backup', false ), false, 'backup state cleared after a finished backup' );

	// A second risky call uses the same fresh backup and starts nothing.
	$r4 = run( 'wp_update_user', array( 'id' => 2, 'password' => 'An0ther-pass' ) );
	noerr( $r4, 'second risky call runs on the same fresh backup' );
	eq( isset( $r4['backup'] ) ? $r4['backup'] : null, $nonce, 'second call records the same backup' );
	eq( count( c3_ledger() ), 1, 'second risky call starts no new backup' );
	eq( count( BT_MCP_Queue::noted_since( 0 ) ), 2, 'second risky call noted too' );
}

function test_nightly_backup_entities() {
	// A backup over 24 hours old does not count.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	bt_mcp_snap_add_set( 'aaaaaa111111', time() - 25 * 3600, array( 'db', 'plugins', 'themes' ) );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Later-pass' ) );
	code( $r, 'bt_mcp_backup_running', 'backup older than 24 hours does not count' );

	// A backup missing plugins/themes does not count.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	bt_mcp_snap_add_set( 'aaaaaa222222', time(), array( 'db' ) );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Db-only' ) );
	code( $r, 'bt_mcp_backup_running', 'database-only backup does not count' );

	// Permanent media deletion also needs uploads.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	bt_mcp_snap_add_set( 'aaaaaa333333', time(), array( 'db', 'plugins', 'themes' ) );
	eq( BT_MCP_Yolo_Night::required_entities( 'wp_delete_media', array( 'id' => 5 ) ), array( 'db', 'plugins', 'themes', 'uploads' ), 'permanent media delete needs uploads' );
	$need = BT_MCP_Yolo_Night::ensure_backup( 'wp_delete_media', array( 'id' => 5 ) );
	code( $need, 'bt_mcp_backup_running', 'db/plugins/themes backup is not enough for media delete' );
	$ledger = c3_ledger();
	ok( in_array( 'uploads', $ledger[0]['entities'], true ), 'backup started for media delete includes uploads' );
	bt_mcp_snap_add_set( $ledger[0]['nonce'], time(), array( 'db', 'plugins', 'themes', 'uploads' ) );
	$need = BT_MCP_Yolo_Night::ensure_backup( 'wp_delete_media', array( 'id' => 5 ) );
	ok( is_array( $need ) && $ledger[0]['nonce'] === $need['backup'], 'backup with uploads satisfies media delete' );
}

function test_yolo_bk_and_approval() {
	// owner_confirmed skips the nightly backup entirely.
	c3_reset( true );
	c3_mode( 'yolo', 'owner_confirmed' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Owner-pass' ) );
	noerr( $r, 'owner_confirmed: risky call runs with no backup' );
	eq( c3_ledger(), array(), 'owner_confirmed: no backup started' );
	eq( count( BT_MCP_Queue::noted_since( 0 ) ), 1, 'owner_confirmed: risky call noted' );

	// Provider ack with the plugin turned off: BK.
	c3_reset( false );
	c3_mode( 'yolo', 'provider' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'No-plugin' ) );
	code( $r, 'bt_mcp_approval_pending', 'backup plugin off: risky call parks' );
	eq( edata( $r, 'rule' ), 'BK', 'backup plugin off parks under BK' );
	ok( false !== strpos( (string) edata( $r, 'reason' ), 'backup plugin is turned off' ), 'BK reason names the turned-off backup plugin' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'BK held call changed nothing' );

	// A legacy ack without a backup choice counts as no usable backup.
	c3_reset( true );
	c3_mode( 'yolo', null );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Legacy-pass' ) );
	code( $r, 'bt_mcp_approval_pending', 'legacy ack: risky call parks' );
	eq( edata( $r, 'rule' ), 'BK', 'legacy ack parks under BK' );

	// A call the owner approved by hand runs without a backup and is noted.
	c3_reset( true );
	c3_mode( 'smart' );
	$p = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Human-pass' ) );
	code( $p, 'bt_mcp_approval_pending', 'Smart parks the password change' );
	c3_mode( 'yolo', 'provider' );
	$out = BT_MCP_Queue::approve( edata( $p, 'approval_id' ) );
	eq( isset( $out['status'] ) ? $out['status'] : '', 'executed', 'approved call runs without a backup' );
	ok( $GLOBALS['users'][2]->user_pass !== '$P$Bhash2', 'approved call changed the user' );
	eq( c3_ledger(), array(), 'approved call started no backup' );
	eq( count( BT_MCP_Queue::noted_since( 0 ) ), 1, 'approved call is noted for the report' );
}

/* ------------------------------------------------------------------ */

function test_backup_failures_and_bk() {
	// First attempt stalls past an hour: one retry starts.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Stall-1' ) );
	code( $r, 'bt_mcp_backup_running', 'first attempt started' );
	$state = get_option( 'bt_mcp_yolo_backup' );
	eq( $state['attempts'], 1, 'first attempt counted' );
	$GLOBALS['cron'] = array();
	$l = c3_ledger();
	$l[0]['created'] = time() - 4000;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$state['started'] = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Stall-1' ) );
	code( $r, 'bt_mcp_backup_running', 'stalled backup retried once' );
	eq( count( c3_ledger() ), 2, 'a second backup was started' );
	$state = get_option( 'bt_mcp_yolo_backup' );
	eq( $state['attempts'], 2, 'second attempt counted' );

	// Second attempt stalls too: BK, and nothing changes.
	$GLOBALS['cron'] = array();
	$l = c3_ledger();
	$l[0]['created'] = time() - 4000;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$state['started'] = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Stall-1' ) );
	code( $r, 'bt_mcp_approval_pending', 'two failed backups: risky call parks' );
	eq( edata( $r, 'rule' ), 'BK', 'two failed backups park under BK' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'nothing changed after two failures' );
	$pending = BT_MCP_Queue::pending();
	eq( count( $pending ), 1, 'one BK row queued' );
	eq( $pending[0]['rule'], 'BK', 'queued row rule BK' );

	// Safe calls keep running under BK.
	$safe = run( 'wp_get_site_settings', array() );
	noerr( $safe, 'safe call still runs when backups failed twice' );
}

function test_backup_reset_and_lock() {
	// The count starts over 24 hours after the last failure.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	update_option(
		'bt_mcp_yolo_backup',
		array(
			'attempts'     => 2,
			'last_failure' => time() - DAY_IN_SECONDS - 60,
			'nonce'        => '',
			'started'      => 0,
		)
	);
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Fresh-count' ) );
	code( $r, 'bt_mcp_backup_running', '24 hours after the last failure the count resets' );
	eq( count( c3_ledger() ), 1, 'a new backup starts after the reset' );

	// Any finished backup resets the count.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	update_option(
		'bt_mcp_yolo_backup',
		array(
			'attempts'     => 2,
			'last_failure' => time(),
			'nonce'        => 'cccccc444444',
			'started'      => time(),
		)
	);
	bt_mcp_snap_add_set( 'cccccc444444', time(), array( 'db', 'plugins', 'themes' ) );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Finished-pass' ) );
	noerr( $r, 'a finished backup resets the failure count' );
	eq( get_option( 'bt_mcp_yolo_backup', false ), false, 'failure state cleared when a backup finishes' );

	// Only one backup start at a time: a held lock gets change_in_progress.
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	$GLOBALS['lock_busy'] = true;
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Locked-start' ) );
	code( $r, 'bt_mcp_change_in_progress', 'held lock: backup start returns change_in_progress' );
	eq( edata( $r, 'retry_after' ), 15, 'change_in_progress carries retry_after 15' );
	eq( edata( $r, 'status' ), 409, 'change_in_progress is 409' );
	eq( c3_ledger(), array(), 'held lock started no backup' );
	eq( count( BT_MCP_Queue::pending() ), 0, 'held lock queued nothing' );
	$GLOBALS['lock_busy'] = false;
}

/* ------------------------------------------------------------------ */

function test_partial_backup_retry() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	bt_mcp_snap_add_set( 'dddddd111111', time(), array( 'db', 'plugins', 'themes' ) );
	$args = array( 'id' => 5 );
	$need = BT_MCP_Yolo_Night::ensure_backup( 'wp_delete_media', $args );
	code( $need, 'bt_mcp_backup_running', 'media delete starts an uploads backup' );
	$state = get_option( 'bt_mcp_yolo_backup' );
	eq( $state['attempts'], 1, 'first uploads attempt counted' );
	// Stall the tracked uploads backup past the hour while the older
	// db/plugins/themes backup stays fresh.
	$GLOBALS['cron'] = array();
	$l = c3_ledger();
	$l[0]['created'] = time() - 4000;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$state['started'] = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	code( BT_MCP_Yolo_Night::ensure_backup( 'wp_delete_media', $args ), 'bt_mcp_backup_running', 'stalled uploads backup retried once' );
	eq( get_option( 'bt_mcp_yolo_backup' )['attempts'], 2, 'second uploads attempt counted, not reset' );
	$GLOBALS['cron'] = array();
	$l = c3_ledger();
	$l[0]['created'] = time() - 4000;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$state = get_option( 'bt_mcp_yolo_backup' );
	$state['started'] = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	code( BT_MCP_Yolo_Night::ensure_backup( 'wp_delete_media', $args ), 'bt_mcp_no_usable_backup', 'two stalled uploads backups stop retrying' );
}

function test_yolo_busy_retry() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	$GLOBALS['backup_running'] = true;
	$args = array( 'id' => 2, 'password' => 'Busy-pass' );
	code( run( 'wp_update_user', $args ), 'bt_mcp_backup_running', 'busy provider: first call waits' );
	eq( get_option( 'bt_mcp_yolo_backup' )['attempts'], 0, 'busy provider is not a failed attempt yet' );
	code( run( 'wp_update_user', $args ), 'bt_mcp_backup_running', 'fresh busy provider still waits' );
	eq( get_option( 'bt_mcp_yolo_backup' )['attempts'], 0, 'fresh busy minute still not counted' );
	$state                = get_option( 'bt_mcp_yolo_backup' );
	$state['busy_since']  = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	code( run( 'wp_update_user', $args ), 'bt_mcp_backup_running', 'busy past an hour records one failure' );
	eq( get_option( 'bt_mcp_yolo_backup' )['attempts'], 1, 'busy past an hour counted once' );
	code( run( 'wp_update_user', $args ), 'bt_mcp_backup_running', 'fresh busy provider after first failure waits instead of eating attempt two' );
	eq( get_option( 'bt_mcp_yolo_backup' )['attempts'], 1, 'second busy wait does not immediately consume attempt two' );
	$state               = get_option( 'bt_mcp_yolo_backup' );
	$state['busy_since'] = time() - 4000;
	update_option( 'bt_mcp_yolo_backup', $state );
	$r = run( 'wp_update_user', $args );
	code( $r, 'bt_mcp_approval_pending', 'second busy hour parks the call' );
	eq( edata( $r, 'rule' ), 'BK', 'second busy hour parks under BK' );
	$GLOBALS['backup_running'] = false;
}

function test_yolo_l1_risk() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	$GLOBALS['user_meta'][2]['description'] = array( str_repeat( 'd', BT_MCP_Undo::ROW_MAX_BYTES + 5 ) );
	$r = run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Big' ) );
	code( $r, 'bt_mcp_backup_running', 'YOLO L1 capture failure starts the nightly backup' );
	ok( 'Big' !== $GLOBALS['users'][2]->first_name, 'L1 risky call did not run before the backup' );
	$ledger = c3_ledger();
	bt_mcp_snap_add_set( $ledger[0]['nonce'], time(), array( 'db', 'plugins', 'themes' ) );
	noerr( run( 'wp_update_user', array( 'id' => 2, 'first_name' => 'Big' ) ), 'L1 capture failure runs on a fresh backup' );
	eq( BT_MCP_Queue::noted_since( 0 )[0]['rule'], 'L1', 'L1 capture failure is noted as risky' );
}

function test_approved_gate_bypass() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	update_option( 'bt_mcp_snapshot_before_update', 30 );
	code( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), 'bt_mcp_snapshot_required', 'provider ack without a fresh backup still hits the update gate' );
	$prop = new ReflectionProperty( 'BT_MCP_Registry', 'approved_call' );
	$prop->setAccessible( true );
	$prop->setValue( null, true );
	eq( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), true, 'approved call skips the update gate' );
	$prop->setValue( null, false );
	update_option( 'bt_mcp_snapshot_before_update', 0 );
}

function test_provider_revocation() {
	c3_reset( true );
	c3_mode( 'yolo', 'provider' );
	BT_MCP_Yolo_Night::revoke_provider_ack();
	eq( BT_MCP_Yolo_Night::backup_ack(), '', 'deactivating the provider revokes the acknowledgment' );
	eq( BT_MCP_Capabilities::mode(), 'yolo', 'mode stays yolo after revocation' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'After-revoke' ) );
	code( $r, 'bt_mcp_approval_pending', 'risky call waits after revocation' );
	eq( edata( $r, 'rule' ), 'BK', 'revoked ack parks under BK' );
	$src = (string) $GLOBALS['plugin_sources']['bt-mcp.php'];
	ok( false !== strpos( $src, "add_action( 'deactivated_plugin', 'bt_mcp_yolo_provider_deactivated' )" ), 'provider deactivation hook is wired' );
}

function test_lock() {
	c3_reset( true );
	ok( 0 === strpos( BT_MCP_Change_Lock::name(), 'bt_mcp_wp_' ), 'lock name carries the table prefix' );
	eq( BT_MCP_Change_Lock::held(), false, 'not held at start' );
	noerr( BT_MCP_Change_Lock::acquire(), 'named lock acquired' );
	eq( BT_MCP_Change_Lock::held(), true, 'held after acquire' );
	$busy = BT_MCP_Change_Lock::acquire();
	code( $busy, 'bt_mcp_change_in_progress', 'second acquire is refused' );
	eq( edata( $busy, 'retry_after' ), 15, 'lock refusal retry_after 15' );
	// Dropping the connection releases the named lock; held() must notice.
	$GLOBALS['lock_busy']  = true;
	$GLOBALS['lock_owner'] = 999;
	eq( BT_MCP_Change_Lock::held(), false, 'lost database lock is detected' );
	code( BT_MCP_Change_Lock::acquire(), 'bt_mcp_change_in_progress', 'another holder after a drop is refused' );
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;
	noerr( BT_MCP_Change_Lock::acquire(), 'takes the lost lock back when it is free' );
	BT_MCP_Change_Lock::release();
	eq( BT_MCP_Change_Lock::held(), false, 'released' );
	noerr( BT_MCP_Change_Lock::acquire(), 'can acquire again after release' );
	BT_MCP_Change_Lock::release();

	// Another request holds the database lock.
	$GLOBALS['lock_busy'] = true;
	code( BT_MCP_Change_Lock::acquire(), 'bt_mcp_change_in_progress', 'database lock held elsewhere: refused' );
	eq( BT_MCP_Change_Lock::held(), false, 'not held when refused' );
	$GLOBALS['lock_busy'] = false;

	// Option-row fallback on a host without named locks.
	c3_reset( true );
	$GLOBALS['no_named_lock'] = true;
	noerr( BT_MCP_Change_Lock::acquire(), 'fallback lock acquired' );
	$row = get_option( 'bt_mcp_change_lock' );
	ok( is_array( $row ) && ! empty( $row['token'] ) && (int) $row['expires'] > time(), 'fallback lock row has token and expiry' );
	code( BT_MCP_Change_Lock::acquire(), 'bt_mcp_change_in_progress', 'fallback lock held: refused' );
	$GLOBALS['options']['bt_mcp_change_lock'] = array( 'token' => 'other', 'expires' => time() + 100 );
	eq( BT_MCP_Change_Lock::held(), false, 'fallback lock changed elsewhere is detected' );
	BT_MCP_Change_Lock::release();
	eq( get_option( 'bt_mcp_change_lock' )['token'], 'other', 'release leaves a lock owned by another request' );
	delete_option( 'bt_mcp_change_lock' );

	// Expired fallback row is replaced; an unexpired one blocks.
	update_option( 'bt_mcp_change_lock', array( 'token' => 'other', 'expires' => time() + 100 ) );
	code( BT_MCP_Change_Lock::acquire(), 'bt_mcp_change_in_progress', 'unexpired fallback row blocks' );
	update_option( 'bt_mcp_change_lock', array( 'token' => 'old', 'expires' => time() - 10 ) );
	noerr( BT_MCP_Change_Lock::acquire(), 'expired fallback row is replaced' );
	BT_MCP_Change_Lock::release();
	$GLOBALS['no_named_lock'] = false;
}

/* ------------------------------------------------------------------ */

function test_mcp_adapter_refusal() {
	c3_reset( true );
	$GLOBALS['plugins']['mcp-adapter/mcp-adapter.php'] = array( 'Name' => 'MCP Adapter', 'Version' => '0.7.4', 'RequiresPlugins' => '' );
	$GLOBALS['active_plugins'][] = 'mcp-adapter/mcp-adapter.php';
	code( bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'mcp-adapter/mcp-adapter.php' ) ), 'bt_mcp_self_deactivate', 'deactivating the MCP Adapter is refused' );
	ok( is_plugin_active( 'mcp-adapter/mcp-adapter.php' ), 'MCP Adapter stays active' );
	code( bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'mcp-adapter/mcp-adapter.php' ) ), 'bt_mcp_self_update', 'updating the MCP Adapter is refused' );
	$GLOBALS['plugins']['bt-mcp/bt-mcp.php'] = array( 'Name' => 'Second Shift MCP', 'Version' => '1.1.0', 'RequiresPlugins' => '' );
	code( bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'bt-mcp/bt-mcp.php' ) ), 'bt_mcp_self_deactivate', 'Second Shift itself still refused' );
}

/* ------------------------------------------------------------------ */

/**
 * Activity fixture covering every morning-report section.
 *
 * @return array|null Report.
 */
function c3_report_fixture() {
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'yolo', 'provider' );
	BT_MCP_Yolo_Night::record_used( 'abc123000001', time() - 120 );

	// Rolled back or failed, including an asynchronous restore rollback.
	BT_MCP_Audit::log( 'wp_create_post', array( 'content' => 'SECRET-CONTENT' ), 'error', 'bt_mcp_update_rolled_back: front page failed' );
	BT_MCP_Audit::log( 'bt-mcp/restore-run', array(), 'error', 'rolled_back: restore failed' );

	// Waiting: one parked call and one expired held email.
	c3_mode( 'smart' );
	$parked = run( 'wp_update_user', array( 'id' => 2, 'password' => 'SECRET-PW' ) );
	code( $parked, 'bt_mcp_approval_pending', 'smart parks one call for the report' );
	$held = BT_MCP_Queue::hold_email( array( 'to' => 'customer@example.test', 'subject' => 'Hi', 'message' => 'SECRET-MAIL' ), 'wp_run_ability' );
	ok( true === $held, 'held email stored' );
	foreach ( $GLOBALS['tables'][ BT_MCP_Queue::table() ] as $id => $row ) {
		if ( 'email' === $row['type'] ) {
			$GLOBALS['tables'][ BT_MCP_Queue::table() ][ $id ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
		}
	}
	BT_MCP_Queue::sweep();

	// Ran, but Smart would have asked: one noted call with an undo id and
	// one noted row with no undo.
	c3_mode( 'yolo', 'provider' );
	$ran = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Another-SECRET-PW' ) );
	code( $ran, 'bt_mcp_backup_running', 'no fresh backup for the risky run in this report' );
	bt_mcp_snap_add_set( 'abc123000001', time() - 120, array( 'db', 'plugins', 'themes' ) );
	$ran = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Another-SECRET-PW' ) );
	noerr( $ran, 'risky call runs on the recorded fresh backup' );
	BT_MCP_Queue::note( 'wp_restore_snapshot', array( 'nonce' => 'abcdef' ), array( 'rule' => 'A2', 'reason' => 'restore' ), 'yolo', 0, 0 );
	BT_MCP_Queue::note( 'wp_rest_write', array( 'url' => 'https://secret.example/path' ), array( 'rule' => 'A1', 'reason' => 'rest' ), 'yolo', 0, 0 );

	// Emails sent without asking and everything else.
	BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'ok', 'message sent' );
	BT_MCP_Audit::log( 'wp_update_post', array( 'post_id' => 9 ), 'ok', 'undo=4' );
	BT_MCP_Audit::log( 'wp_rest_write', array( 'url' => 'https://secret.example/other' ), 'ok', 'undo=6' );
	BT_MCP_Audit::log( 'wp_rest_write', array( 'url' => 'mailto:owner@example.test' ), 'ok', 'undo=7' );
	BT_MCP_Audit::log( 'wp_rest_write', array( 'url' => 'bare@example.test' ), 'ok', 'undo=8' );
	BT_MCP_Audit::log( 'wp_rest_write', array( 'url' => '//example.test/path' ), 'ok', 'undo=9' );
	return c3_morning();
}

function test_morning_report() {
	$report = c3_report_fixture();
	ok( is_array( $report ) && isset( $report['body'] ), 'report builds' );
	$body = $report['body'];
	$p1 = strpos( $body, 'Rolled back or failed' );
	$p2 = strpos( $body, 'Waiting for you' );
	$p3 = strpos( $body, 'Ran, but Smart would have asked' );
	$p4 = strpos( $body, 'Backup:' );
	$p5 = strpos( $body, 'Emails sent without asking' );
	$p6 = strpos( $body, 'Everything else' );
	ok( false !== $p1 && false !== $p2 && $p1 < $p2, 'rolled back/failed comes before waiting' );
	ok( false !== $p3 && $p2 < $p3, 'waiting comes before risky ran' );
	ok( false !== $p4 && $p3 < $p4, 'risky ran comes before backup' );
	ok( false !== $p5 && $p4 < $p5, 'backup comes before emails sent' );
	ok( false !== $p6 && $p5 < $p6, 'emails sent comes before everything else' );
	ok( false !== strpos( $body, 'wp_create_post' ) && false !== strpos( $body, 'bt_mcp_update_rolled_back' ), 'failed section lists the failed tool and code' );
	ok( false !== strpos( $body, 'bt-mcp/restore-run' ), 'failed section lists an asynchronous restore rollback' );
	ok( false !== strpos( $body, 'wp_update_user (rule B1' ), 'waiting section lists the parked call' );
	ok( false !== strpos( $body, 'expired without sending' ), 'waiting section counts the expired held email' );
	ok( false !== strpos( $body, 'wp_update_user on id=2 at ' ), 'risky section lists tool, target and time' );
	ok( false !== strpos( $body, 'undo ' ), 'risky section shows the undo number' );
	ok( false !== strpos( $body, "can't be undone" ), 'risky section says can\'t be undone when there is no undo' );
	ok( false !== strpos( $body, 'Backup: abc123000001 finished at ' ), 'backup section shows id and time' );
	ok( false !== strpos( $body, 'email(s) were sent without asking' ), 'sent section counts emails sent without asking' );
	ok( false !== strpos( $body, 'other call(s) ran' ), 'everything else is a count' );
}

function test_morning_report_privacy() {
	$report = c3_report_fixture();
	$body   = (string) $report['body'];
	ok( false === strpos( $body, 'SECRET-PW' ) && false === strpos( $body, 'SECRET-CONTENT' ) && false === strpos( $body, 'SECRET-MAIL' ), 'report never shows arguments or content' );
	ok( false === stripos( $body, 'approval_token' ) && false === strpos( $body, 'customer@example.test' ), 'report never shows a token or a held recipient' );
	ok( false === stripos( $body, 'http' ) && false === strpos( $body, 'secret.example' ) && false === strpos( $body, 'page=bt-mcp-approvals' ), 'report contains no links' );
	ok( false === stripos( $body, 'mailto:' ) && false === strpos( $body, 'owner@example.test' ), 'report hides mailto links and addresses' );
	ok( false === strpos( $body, 'bare@example.test' ) && false === strpos( $body, 'example.test' ), 'report hides bare addresses and schemeless links' );
}

function test_report_overflow() {
	// Waiting: 100 rows listed, 105 pending -> overflow note.
	$rows = array();
	for ( $i = 0; $i < 100; $i++ ) {
		$rows[] = array( 'tool_name' => 'wp_update_post', 'rule' => 'B1', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) );
	}
	$m = new ReflectionMethod( 'BT_MCP_Morning_Report', 'waiting_lines' );
	$m->setAccessible( true );
	$lines = $m->invoke( null, $rows, 105, 0, 0 );
	ok( in_array( '5 more waiting item(s) are not listed here.', $lines, true ), 'waiting overflow is counted' );

	// 201 risky calls: 200 listed + one overflow, not double-counted as other.
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'yolo', 'owner_confirmed' );
	for ( $i = 0; $i < 201; $i++ ) {
		BT_MCP_Audit::log( 'wp_update_post', array( 'post_id' => $i + 1 ), 'ok', 'undo=1' );
		$GLOBALS['wpdb']->insert(
			BT_MCP_Queue::table(),
			array(
				'tool_name'       => 'wp_update_post',
				'target'          => 'post_id=' . ( $i + 1 ),
				'rule'            => 'B1',
				'mode'            => 'yolo',
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'status'          => 'noted',
				'undo_id'         => 1,
				'result_audit_id' => 1,
			)
		);
	}
	$report = c3_morning();
	$body   = (string) $report['body'];
	ok( false !== strpos( $body, '1 more risky call(s) ran' ), 'risky overflow is counted' );
	ok( false === strpos( $body, 'other call(s) ran' ), 'overflow risky call is not counted in everything else' );
}

function test_morning_report_delivery() {
	// owner_confirmed reports the host-backup confirmation line.
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'yolo', 'owner_confirmed' );
	$report = c3_morning();
	ok( false !== strpos( $report['body'], 'No backup plugin. You confirmed a backup on (' ), 'owner_confirmed backup line names the date' );

	// Failed note row: counted from the audit log with a details-missing line.
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'yolo', 'owner_confirmed' );
	$GLOBALS['table_insert_fail'][ BT_MCP_Queue::table() ] = true;
	noerr( run( 'wp_update_user', array( 'id' => 2, 'password' => 'Note-fail' ) ), 'risky call runs even when the note row cannot be saved' );
	unset( $GLOBALS['table_insert_fail'][ BT_MCP_Queue::table() ] );
	$report = c3_morning();
	ok( false !== strpos( $report['body'], 'details are missing' ), 'report says details are missing when note failed' );

	// send(): silent in Smart with no activity, always sent in YOLO.
	c3_reset( true );
	c3_mode( 'smart' );
	eq( BT_MCP_Queue::send_digest(), false, 'smart with no activity sends nothing' );
	eq( $GLOBALS['mail'], array(), 'no mail sent when silent' );
	c3_reset( true );
	c3_mode( 'yolo', 'owner_confirmed' );
	eq( BT_MCP_Queue::send_digest(), true, 'yolo sends every morning even with no activity' );
	eq( count( $GLOBALS['mail'] ), 1, 'one morning email' );
	eq( $GLOBALS['mail'][0]['to'], 'brad@example.test', 'morning email goes to the designated admin' );
	ok( (int) get_option( BT_MCP_Morning_Report::LAST_OPTION, 0 ) > 0, 'last report time recorded' );

	// Subject keeps the waiting count first.
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'smart' );
	run( 'wp_update_user', array( 'id' => 2, 'password' => 'Subj-pass' ) );
	$GLOBALS['mail'] = array();
	eq( BT_MCP_Queue::send_digest(), true, 'report sends for a waiting call' );
	ok( false !== strpos( $GLOBALS['mail'][0]['subject'], '1 call(s)' ), 'subject carries the waiting count' );

	// A backup used during the night is reported even if YOLO was turned off.
	c3_reset( true );
	update_option( BT_MCP_Morning_Report::LAST_OPTION, time() - 3600 );
	c3_mode( 'smart' );
	BT_MCP_Yolo_Night::record_used( 'abc999000001', time() - 60 );
	$report = c3_morning();
	ok( false !== strpos( $report['body'], 'Backup: abc999000001 finished at ' ), 'recorded backup is reported after YOLO is turned off' );
}

/* ------------------------------------------------------------------ */

function test_settings_screen() {
	$admin = (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin.php'];
	$screen = (string) $GLOBALS['plugin_sources']['includes/admin/class-bt-mcp-admin-screen.php'];
	$life  = (string) $GLOBALS['plugin_sources']['includes/class-bt-mcp-lifecycle.php'];
	$keep  = (string) $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'];
	ok( false !== strpos( $admin, 'Install UpdraftPlus' ), 'settings screen offers Install UpdraftPlus' );
	ok( false !== strpos( $admin, "WordPress's own export is not a full backup" ), 'settings screen says the WordPress export is not a full backup' );
	ok( false !== strpos( $admin, "I have a backup, and I understand some changes can't be undone" ), 'settings screen has the second confirm box' );
	ok( false !== strpos( $admin, 'name="bt_mcp_yolo_backup" value="provider"' ), 'settings form posts the provider choice' );
	ok( false !== strpos( $admin, 'name="bt_mcp_yolo_backup" value="owner_confirmed"' ), 'settings form posts the owner choice' );
	ok( false !== strpos( $screen, 'Confirm backup for YOLO' ), 'settings screen has the separate confirm button' );
	ok( false !== strpos( $screen, 'The 7 a.m. email runs on WordPress cron, so a quiet site may get it late.' ), 'settings screen warns the morning email may be late' );
	foreach ( array( 'bt_mcp_yolo_backup', 'bt_mcp_yolo_backup_used', 'bt_mcp_last_morning_report', 'bt_mcp_change_lock' ) as $opt ) {
		ok( false !== strpos( $life, "'" . $opt . "'" ), 'lifecycle uninstall removes ' . $opt );
		ok( false !== strpos( $keep, "'" . $opt . "'" ), 'restore keeps ' . $opt );
	}
}

/* ------------------------------------------------------------------ */

function test_abilities_verdict_mode() {
	c3_reset( true );
	c3_mode( 'yolo', 'owner_confirmed' );
	eq( BT_MCP_Capabilities::smart_would_park( 'wp_update_user', array( 'id' => 2, 'password' => 'x' ) ), true, 'password change would park in Smart' );
	eq( BT_MCP_Capabilities::smart_would_park( 'wp_update_user', array( 'id' => 2, 'first_name' => 'X' ) ), false, 'first name change would run in Smart' );
	eq( BT_MCP_Capabilities::smart_would_park( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) ), false, 'turning on a plugin would run in Smart' );
	eq( BT_MCP_Capabilities::smart_would_park( 'wp_install_plugin', array( 'slug' => 'good-forms', 'dry_run' => false ) ), true, 'installing a plugin would park in Smart' );

	$args = array( 'ability' => 'wpcode/set-snippet-status', 'input' => array( 'id' => 5, 'active' => false ), 'dry_run' => false );
	$smart = bt_mcp_abilities_verdict( $args, 'smart' );
	eq( isset( $smart['verdict'] ) ? $smart['verdict'] : '', 'park', 'ability verdict asks what Smart would do' );
	eq( isset( $smart['rule'] ) ? $smart['rule'] : '', 'AA', 'Smart would park a code ability under AA' );
	$yolo = bt_mcp_abilities_verdict( $args, 'yolo' );
	eq( isset( $yolo['verdict'] ) ? $yolo['verdict'] : '', 'run', 'the same ability runs in YOLO' );
	$sp = BT_MCP_Capabilities::smart_park_verdict( 'wp_run_ability', $args );
	eq( isset( $sp['rule'] ) ? $sp['rule'] : '', 'AA', 'smart_park_verdict reports the ability rule' );
}

/* ------------------------------------------------------------------ */

/**
 * Runs in a second pass where BT_MCP_MODE is defined as yolo: risky calls
 * wait under BK until the separate confirm button writes the ack.
 */
function test_constant_locked() {
	c3_reset( true );
	eq( BT_MCP_Capabilities::mode_locked(), true, 'BT_MCP_MODE locks the mode' );
	eq( BT_MCP_Capabilities::mode(), 'yolo', 'BT_MCP_MODE yolo resolves to yolo without an ack' );
	eq( BT_MCP_Yolo_Night::backup_ack(), '', 'no backup ack yet' );
	code( BT_MCP_Admin::apply_mode( 'smart', '0' ), 'bt_mcp_mode_locked', 'mode form still refuses to save while locked' );

	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Locked-yolo' ) );
	code( $r, 'bt_mcp_approval_pending', 'locked YOLO without the button: risky call waits' );
	eq( edata( $r, 'rule' ), 'BK', 'locked YOLO without the button parks under BK' );
	eq( $GLOBALS['users'][2]->user_pass, '$P$Bhash2', 'nothing changed before the button is used' );

	// The confirm button works while the mode is locked.
	noerr( BT_MCP_Admin::apply_yolo_backup_confirm( 'owner_confirmed', true ), 'confirm button works while locked' );
	eq( BT_MCP_Yolo_Night::backup_ack(), 'owner_confirmed', 'button wrote owner_confirmed while locked' );
	$GLOBALS['audit_rows'] = array();
	noerr( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'confirm button can switch to provider while locked' );
	eq( last_audit()['tool_name'], 'bt-mcp/admin-yolo-ack', 'locked confirm button audited' );
	eq( last_audit()['result'], 'ok', 'locked confirm button audit ok' );

	// With the provider ack the nightly backup rule now applies.
	c3_reset( true );
	noerr( BT_MCP_Admin::apply_yolo_backup_confirm( 'provider', false, true ), 'confirm provider while locked' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Locked-yolo' ) );
	code( $r, 'bt_mcp_backup_running', 'after the button, the first risky call starts the nightly backup' );
	eq( count( c3_ledger() ), 1, 'locked pass starts one nightly backup' );

	// Owner-confirmed asks nothing and runs.
	c3_reset( true );
	noerr( BT_MCP_Admin::apply_yolo_backup_confirm( 'owner_confirmed', true ), 'confirm owner backup while locked' );
	$r = run( 'wp_update_user', array( 'id' => 2, 'password' => 'Locked-yolo' ) );
	noerr( $r, 'after the owner-confirmed button the risky call runs' );
	ok( $GLOBALS['users'][2]->user_pass !== '$P$Bhash2', 'risky call ran after the button' );
}
