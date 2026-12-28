<?php
/**
 * Snapshot tools: functional tests under php-wasm 8.3.
 *
 * Real sources: catalog, capabilities (incl. Safe mode), audit, registry,
 * admin (apply_mode / snapshot_card), system-base, plugins, plugins-write,
 * snapshots, snapshots-write. Stubs: b9-stubs.php + snapshots-stubs.php.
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
function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 400 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}
function noerr( $result, $label ) {
	return ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}
function last_audit() {
	return $GLOBALS['audit_rows'] ? $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ] : null;
}
function run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}
function state_hash() {
	return hash( 'sha256', serialize( array( $GLOBALS['options'], $GLOBALS['site_options'], $GLOBALS['cron'] ) ) );
}
function ledger() {
	return get_option( 'bt_mcp_snapshot_ledger', array() );
}
function src( $file ) {
	return file_get_contents( $GLOBALS['plugin_tools'] . '/' . $file );
}

/* ------------------------------------------------------------------ */

function test_catalog() {
	bt_mcp_snap_reset();
	$c = bt_mcp_get_tool_catalog();
	eq( count( $c ), 179, 'catalog is 179 tools' );
	$dz = 0;
	foreach ( $c as $def ) {
		$dz += empty( $def['dangerous'] ) ? 0 : 1;
	}
	eq( $dz, 26, '26 dangerous tools' );
	$map = BT_MCP_Registry::handler_map();
	foreach ( array( 'wp_list_snapshots', 'wp_get_snapshot', 'wp_create_snapshot', 'wp_restore_snapshot' ) as $t ) {
		eq( $c[ $t ]['domain'], 'backups', $t . ' domain backups' );
		eq( $c[ $t ]['cap'], 'manage_options', $t . ' gate-1 cap manage_options' );
		ok( isset( $map[ $t ] ), $t . ' is ported' );
	}
	ok( ! empty( $c['wp_restore_snapshot']['dangerous'] ), 'restore is dangerous' );
	ok( empty( $c['wp_create_snapshot']['dangerous'] ), 'create is not dangerous' );
	ok( ! empty( $c['wp_create_snapshot']['dry_run_default'] ) && ! empty( $c['wp_restore_snapshot']['dry_run_default'] ), 'create + restore flagged dry_run_default' );
	eq( count( $map ), count( $c ), 'every catalog tool has a handler' );
	$s = BT_MCP_Registry::search_tools( array( 'domain' => 'backups', 'include_dangerous' => true ) );
	eq( $s['count'], 4, 'search by domain backups finds 4' );
}

function test_gates() {
	// Not logged in.
	bt_mcp_snap_reset();
	$GLOBALS['user_id'] = 0;
	code( run( 'wp_list_snapshots' ), 'bt_mcp_not_logged_in', 'logged out refused' );
	eq( last_audit()['result'], 'denied', 'logged-out denial audited' );

	// No capability: same error with and without a provider.
	foreach ( array( true, false ) as $with ) {
		bt_mcp_snap_reset( $with );
		$GLOBALS['user_id']                = 2;
		$GLOBALS['caps']['manage_options'] = false;
		foreach ( array( 'wp_list_snapshots', 'wp_get_snapshot', 'wp_create_snapshot', 'wp_restore_snapshot' ) as $t ) {
			$before = count( $GLOBALS['audit_rows'] );
			code( run( $t, array( 'nonce' => 'abcdef123456' ) ), 'bt_mcp_forbidden', $t . ' editor refused (provider ' . ( $with ? 'on' : 'off' ) . ')' );
			eq( count( $GLOBALS['audit_rows'] ), $before + 1, $t . ' denial wrote one audit row' );
			eq( last_audit()['detail'], 'bt_mcp_forbidden', $t . ' denial audit detail is the code' );
		}
	}

	// Restore: an administrator who is not the pinned admin.
	bt_mcp_snap_reset();
	bt_mcp_test_add_user( 5, 'admin2', 'a2@example.test', array( 'administrator' ) );
	$GLOBALS['user_id'] = 5;
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'abcdef123456' ) ), 'bt_mcp_admin_only', 'restore pinned to the admin user' );
	eq( last_audit()['result'], 'denied', 'admin_only denial audited denied' );
	noerr( run( 'wp_list_snapshots' ), 'a non-pinned administrator may list' );

	// Multisite, not super admin.
	bt_mcp_snap_reset();
	$GLOBALS['is_multisite'] = true;
	$GLOBALS['user_id']      = 5;
	bt_mcp_test_add_user( 5, 'admin2', 'a2@example.test', array( 'administrator' ) );
	code( run( 'wp_list_snapshots' ), 'bt_mcp_forbidden', 'multisite non-super-admin refused' );
	eq( last_audit()['result'], 'error', 'handler-level refusal audited as error' );

	// Direct handler call re-runs check_call (two-gate rule).
	bt_mcp_snap_reset();
	$GLOBALS['user_id']                = 2;
	$GLOBALS['caps']['manage_options'] = false;
	code( bt_mcp_handle_wp_create_snapshot( array() ), 'bt_mcp_forbidden', 'handler re-checks gate 1 when called directly' );

	// Unknown args.
	bt_mcp_snap_reset();
	code( run( 'wp_list_snapshots', array( 'bogus' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown arg refused' );
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'abcdef123456', 'confirm' => 'RESTORE x' ) ), 'bt_mcp_unsupported_arg', 'restore takes no confirm phrase (D1)' );
}

function test_list() {
	bt_mcp_snap_reset( false );
	$r = run( 'wp_list_snapshots' );
	noerr( $r, 'core fallback list works' );
	eq( $r['provider']['id'], 'core', 'provider is core without UpdraftPlus' );
	eq( $r['provider']['full_snapshots'], false, 'core: no full snapshots' );
	eq( $r['provider']['update_rollback'], true, 'core: update rollback on WP 6.8' );
	eq( $r['total'], 0, 'core: empty list' );
	eq( $r['schedule'], null, 'core: no schedule' );

	bt_mcp_snap_reset();
	bt_mcp_snap_add_set( 'aaaaaa000001', 1700000000, array( 'db' ) );
	bt_mcp_snap_add_set( 'aaaaaa000002', 1700000500, array( 'db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins' ), true, array( 'label' => 'nightly', 'always_keep' => 1 ) );
	bt_mcp_snap_add_set( 'aaaaaa000003', 1700000200, array( 'plugins' ) );
	$r = run( 'wp_list_snapshots' );
	noerr( $r, 'updraft list works' );
	eq( $r['provider']['id'], 'updraftplus', 'provider is updraftplus' );
	eq( $r['total'], 3, 'three sets' );
	eq( $r['backups'][0]['nonce'], 'aaaaaa000002', 'newest first' );
	eq( $r['backups'][2]['nonce'], 'aaaaaa000001', 'oldest last' );
	eq( $r['backups'][0]['label'], 'nightly', 'label carried' );
	eq( $r['backups'][0]['always_keep'], true, 'always_keep carried' );
	eq( $r['backups'][0]['date_utc'], '2023-11-14T22:21:40Z', 'date_utc ISO' );
	eq( $r['backups'][1]['entities'], array( 'db' => false, 'plugins' => true, 'themes' => false, 'uploads' => false, 'others' => false, 'mu-plugins' => false ), 'entities as six booleans' );
	eq( $r['backups'][0]['by_bt_mcp'], false, 'not started by BT-MCP' );
	$json = json_encode( $r );
	ok( false === strpos( $json, '.zip' ), 'no archive file names in the list' );
	ok( false === strpos( $json, BT_MCP_TEST_UPDRAFT_DIR ), 'no backup directory path in the list' );
	eq( $r['schedule']['files']['interval'], 'daily', 'files schedule' );
	eq( $r['schedule']['database']['retention_count'], 7, 'db retention' );
	$r = run( 'wp_list_snapshots', array( 'limit' => 1, 'offset' => 1, 'include_schedule' => false ) );
	eq( $r['count'], 1, 'limit 1' );
	eq( $r['backups'][0]['nonce'], 'aaaaaa000003', 'offset 1' );
	ok( ! isset( $r['schedule'] ), 'include_schedule false omits schedule' );
	$r = run( 'wp_list_snapshots', array( 'limit' => 5000 ) );
	eq( $r['limit'], 100, 'limit clamps to 100' );
	eq( last_audit()['result'], 'ok', 'list audited ok' );
}

function test_get() {
	bt_mcp_snap_reset();
	code( run( 'wp_get_snapshot', array( 'nonce' => 'xyz' ) ), 'bt_mcp_bad_nonce', 'bad nonce' );
	code( run( 'wp_get_snapshot', array() ), 'bt_mcp_bad_nonce', 'missing nonce' );
	code( run( 'wp_get_snapshot', array( 'nonce' => 'abcdef999999' ) ), 'bt_mcp_snapshot_not_found', 'unknown nonce 404' );
	bt_mcp_snap_add_set( 'aaaaaa000002', 1700000500, array( 'db', 'plugins' ) );
	$r = run( 'wp_get_snapshot', array( 'nonce' => 'AAAAAA000002' ) );
	eq( $r['state'], 'finished', 'finished set (nonce case-insensitive)' );
	eq( $r['files_local']['files'], 2, 'two archives' );
	eq( $r['files_local']['present'], 2, 'both present' );
	eq( $r['files_local']['bytes'], 200, 'bytes summed' );
	ok( ! isset( $r['complete'] ), 'no complete flag for a non-BT-MCP set' );
	unlink( glob( BT_MCP_TEST_UPDRAFT_DIR . '/*plugins.zip' )[0] );
	$r = run( 'wp_get_snapshot', array( 'nonce' => 'aaaaaa000002' ) );
	eq( $r['files_local']['missing'], 1, 'missing archive counted' );
	eq( $r['files_local']['missing_entities'], array( 'plugins' ), 'missing entity named' );
	ok( false === strpos( json_encode( $r ), '.zip' ), 'get never returns archive names' );

	update_site_option( 'updraft_jobdata_bbbbbb000001', array( 'jobstatus' => 'filescreating', 'run_times' => array( 1700000000 ) ) );
	$r = run( 'wp_get_snapshot', array( 'nonce' => 'bbbbbb000001' ) );
	eq( $r['state'], 'in_progress', 'job data not finished -> in_progress' );
	eq( $r['jobstatus'], 'filescreating', 'jobstatus passed through' );
	eq( $r['updated_at'], '2023-11-14T22:13:20Z', 'updated_at from run_times' );
	update_option( 'updraft_jobdata_bbbbbb000001', array( 'jobstatus' => 'finished' ) );
	ok( 'in_progress' === run( 'wp_get_snapshot', array( 'nonce' => 'bbbbbb000001' ) )['state'], 'job data is read with get_site_option, not get_option' );

	bt_mcp_snap_reset( false );
	$r = run( 'wp_get_snapshot', array( 'nonce' => 'abcdef123456' ) );
	code( $r, 'bt_mcp_snapshot_not_found', 'core fallback: not found' );
	ok( false !== strpos( $r->get_error_message(), 'No snapshot provider' ), 'core fallback says why' );
}

function test_create() {
	bt_mcp_snap_reset();
	$h = state_hash();
	$r = run( 'wp_create_snapshot', array() );
	eq( $r['dry_run'], true, 'dry run is the default' );
	eq( $r['would_schedule'], true, 'dry run says it would schedule' );
	eq( $r['hook'], 'updraft_backupnow_backup_all', 'all entities -> backup_all hook' );
	eq( $r['entities'], bt_mcp_snapshot_entities(), 'default entities: all six' );
	eq( state_hash(), $h, 'dry run wrote nothing and scheduled nothing' );
	eq( $GLOBALS['spawned'], 0, 'dry run spawned no cron' );
	$h = state_hash();
	code( run( 'wp_create_snapshot', array( 'entities' => array( 'db', 'database' ), 'dry_run' => false ) ), 'bt_mcp_bad_entity', 'unknown entity refused' );
	eq( state_hash(), $h, 'unknown entity: nothing scheduled' );
	code( run( 'wp_create_snapshot', array( 'entities' => 42 ) ), 'bt_mcp_bad_entity', 'non-list entities refused' );
	code( run( 'wp_create_snapshot', array( 'label' => str_repeat( 'x', 101 ) ) ), 'bt_mcp_bad_label', 'label over 100 refused' );
	code( run( 'wp_create_snapshot', array( 'for_update' => array( 'kind' => 'bogus', 'target' => 'x' ) ) ), 'bt_mcp_bad_for_update', 'bad for_update kind' );
	code( run( 'wp_create_snapshot', array( 'for_update' => array( 'kind' => 'plugin' ) ) ), 'bt_mcp_bad_for_update', 'plugin for_update needs target' );
	code( run( 'wp_create_snapshot', array( 'for_update' => array( 'kind' => 'plugin', 'target' => 'a b' ) ) ), 'bt_mcp_bad_for_update', 'for_update target charset' );
	eq( run( 'wp_create_snapshot', array( 'entities' => 'db' ) )['hook'], 'updraft_backupnow_backup_database', 'db only -> database hook' );
	eq( run( 'wp_create_snapshot', array( 'entities' => 'plugins, themes' ) )['hook'], 'updraft_backupnow_backup', 'files only -> files hook (comma string)' );

	// Apply.
	$r = run( 'wp_create_snapshot', array( 'entities' => array( 'themes', 'db', 'plugins' ), 'label' => 'pre <b>update</b>', 'dry_run' => 'false' ) );
	noerr( $r, 'apply works' );
	eq( $r['state'], 'scheduled', 'state scheduled' );
	eq( $r['entities'], array( 'db', 'plugins', 'themes' ), 'entities canonical order' );
	eq( $r['verified'], true, 'ledger verified' );
	eq( $r['poll_with'], 'wp_get_snapshot', 'poll_with' );
	$events = cron_events_for( 'updraft_backupnow_backup_all' );
	eq( count( $events ), 1, 'one cron event scheduled' );
	eq( $events[0][0]['use_nonce'], $r['nonce'], 'event carries the nonce' );
	eq( $events[0][0]['nocloud'], false, 'nocloud false' );
	eq( $events[0][0]['restrict_files_to_override'], array( 'plugins', 'themes' ), 'strict file subset restricted' );
	eq( $events[0][0]['label'], 'pre update', 'label sanitized' );
	eq( $GLOBALS['updraftplus']->backups_ran, 0, 'backup never ran inline' );
	eq( $GLOBALS['spawned'], 1, 'spawn_cron called once' );
	$l = ledger();
	eq( count( $l ), 1, 'one ledger row' );
	eq( $l[0]['nonce'], $r['nonce'], 'ledger row nonce' );
	eq( $l[0]['purpose'], 'on_demand', 'purpose on_demand' );
	eq( $l[0]['user_id'], 1, 'ledger row user' );
	eq( $r['ledger_sha256'], hash( 'sha256', wp_json_encode( get_option( 'bt_mcp_snapshot_ledger' ) ) ), 'ledger_sha256 is the hash of the read-back value' );
	eq( last_audit()['result'], 'ok', 'create audited ok' );
	eq( strlen( last_audit()['args_hash'] ), 64, 'create audit stores the args as a sha256' );

	$g = run( 'wp_get_snapshot', array( 'nonce' => $r['nonce'] ) );
	eq( $g['state'], 'scheduled', 'get: scheduled' );
	ok( null !== $g['starts_at'], 'get: starts_at' );
	$lst = run( 'wp_list_snapshots' );
	eq( $lst['running'][0]['jobstatus'], 'scheduled', 'list: running shows scheduled' );

	// Busy: the event is still queued.
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_backup_running', 'queued backup -> busy' );
	eq( run( 'wp_create_snapshot', array() )['would_schedule'], false, 'dry run reports busy' );
	$GLOBALS['cron'] = array();
	$GLOBALS['backup_running'] = 'job_scheduled_x';
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_backup_running', 'running backup -> busy' );
	$GLOBALS['backup_running'] = false;
	update_site_option( 'updraft_restore_in_progress', 'cafe00000000' );
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_restore_running', 'restore in progress -> busy' );
	delete_site_option( 'updraft_restore_in_progress' );

	// Finished BT-MCP set: complete flag.
	$nonce = $r['nonce'];
	bt_mcp_snap_add_set( $nonce, 1700001000, array( 'db', 'plugins' ) );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['by_bt_mcp'], true, 'by_bt_mcp' );
	eq( $g['requested_entities'], array( 'db', 'plugins', 'themes' ), 'requested entities' );
	eq( $g['complete'], false, 'missing themes -> not complete' );

	// Schedule failure: no ledger row.
	bt_mcp_snap_reset();
	$GLOBALS['cron_refuse'] = true;
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_schedule_failed', 'schedule failure' );
	eq( ledger(), array(), 'schedule failure: no ledger row' );

	// Write mismatch: event stays, error says so.
	bt_mcp_snap_reset();
	$GLOBALS['mangle_option']['bt_mcp_snapshot_ledger'] = array( 'tampered' );
	$r = run( 'wp_create_snapshot', array( 'dry_run' => false ) );
	code( $r, 'bt_mcp_write_mismatch', 'ledger read-back mismatch detected' );
	ok( false !== strpos( $r->get_error_message(), 'will still run' ), 'mismatch message says the backup still runs' );
	eq( count( cron_events_for( 'updraft_backupnow_backup_all' ) ), 1, 'mismatch: event stays' );
	eq( last_audit()['detail'], 'bt_mcp_write_mismatch', 'mismatch audited' );

	// Ledger cap.
	bt_mcp_snap_reset();
	$rows = array();
	for ( $i = 0; $i < 60; $i++ ) {
		$rows[] = array( 'nonce' => sprintf( '%012x', $i + 1 ), 'created' => 1, 'entities' => array( 'db' ) );
	}
	update_option( 'bt_mcp_snapshot_ledger', $rows );
	noerr( run( 'wp_create_snapshot', array( 'entities' => 'db', 'dry_run' => false ) ), 'apply with a full ledger' );
	eq( count( ledger() ), 50, 'ledger capped at 50' );

	// Core fallback.
	bt_mcp_snap_reset( false );
	$h = state_hash();
	code( run( 'wp_create_snapshot', array() ), 'bt_mcp_snapshot_unavailable', 'core fallback: create unavailable' );
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_snapshot_unavailable', 'core fallback: apply unavailable' );
	eq( state_hash(), $h, 'core fallback changed nothing' );
}

// YOLO with the owner ack: previews and unflagged tools run directly, but an
// actual restore still parks (requires interaction) and needs a fresh owner
// token per apply. Smart (the default) parks every restore apply under A2;
// that path is asserted in test_restore_flow and test_safe_mode.
function yolo_on() {
	$GLOBALS['options']['bt_mcp_mode']     = 'yolo';
	$GLOBALS['options']['bt_mcp_yolo_ack'] = array( 'user_id' => 1, 'time' => 1700000000, 'backup' => 'owner_confirmed' );
}

/**
 * Run one restore apply step. In YOLO an actual restore runs without an
 * approval (A2 is a rule park, not a stop-list hold).
 */
function restore_apply( $args ) {
	return run( 'wp_restore_snapshot', $args );
}

function restore_fixture( $yolo = true ) {
	bt_mcp_snap_reset();
	bt_mcp_snap_add_set( 'aaaaaa000002', 1700000500, array( 'db', 'plugins', 'themes' ) );
	if ( $yolo ) {
		yolo_on();
	}
}

function test_restore_flow() {
	// Smart (the default): a dry run never parks; every apply parks under A2
	// at once (202) and changes nothing.
	restore_fixture( false );
	eq( BT_MCP_Capabilities::mode(), 'smart', 'Smart is the default' );
	$h = state_hash();
	$r = run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002' ) );
	noerr( $r, 'Smart: restore dry run is not parked' );
	eq( $r['mode'], 'smart', 'Smart: dry run reports mode smart' );
	$r = run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002', 'dry_run' => false ) );
	code( $r, 'bt_mcp_approval_pending', 'Smart: restore apply parked' );
	eq( $r->get_error_data()['status'], 202, 'Smart: park is a 202' );
	eq( $r->get_error_data()['rule'], 'A2', 'Smart: parked under A2' );
	ok( (bool) preg_match( '/^[0-9a-f]{16}$/', $r->get_error_data()['approval_id'] ), 'Smart: approval_id is 16 hex' );
	ok( false !== strpos( $r->get_error_message(), 'Do not retry' ), 'Smart: park tells the agent not to retry' );
	eq( last_audit()['result'], 'parked', 'Smart: park audited parked' );
	eq( ledger(), array(), 'Smart: parked apply wrote no ledger row' );
	eq( $GLOBALS['cron'], array(), 'Smart: parked apply scheduled nothing' );

	restore_fixture();
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'abcdef999999' ) ), 'bt_mcp_snapshot_not_found', 'restore unknown nonce' );
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002', 'entities' => array( 'uploads' ) ) ), 'bt_mcp_bad_entity', 'entity not in the set refused' );

	$h = state_hash();
	$r = run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002' ) );
	eq( $r['dry_run'], true, 'restore dry run is the default' );
	eq( $r['entities'], array( 'db', 'plugins', 'themes' ), 'default: every entity in the set' );
	eq( $r['pre_restore_entities'], array( 'db', 'plugins', 'themes' ), 'pre-restore entities' );
	eq( $r['mode'], 'yolo', 'mode yolo (acked)' );
	ok( ! isset( $r['approval_token'] ), 'YOLO dry run issues no token' );
	eq( state_hash(), $h, 'restore dry run wrote nothing' );
	ok( 'attempt' !== last_audit()['result'] && 'ok' === last_audit()['result'], 'dangerous dry run: attempt row closed ok' );

	$r = run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002', 'entities' => array( 'plugins' ) ) );
	eq( $r['pre_restore_entities'], array( 'db', 'plugins' ), 'pre-restore always adds db' );

	// Apply 1: pre-restore snapshot. YOLO runs an actual restore directly.
	$args = array( 'nonce' => 'aaaaaa000002', 'entities' => array( 'plugins' ), 'dry_run' => false );
	$a1   = run( 'wp_restore_snapshot', $args );
	noerr( $a1, 'apply 1' );
	eq( $a1['state'], 'pre_restore_snapshot_started', 'apply 1 starts the pre-restore snapshot' );
	$pre = $a1['pre_restore_nonce'];
	// Regression (local proof): UpdraftPlus retain=2 pruned the source while
	// taking the pre-restore snapshot. The source is pinned for the window.
	eq( $GLOBALS['options']['updraft_backup_history'][1700000500]['always_keep'], true, 'apply 1 pins the source against retention' );
	eq( ledger()[0]['restore']['unprotect'], true, 'ledger remembers to unpin' );
	$l   = ledger();
	eq( $l[0]['purpose'], 'pre_restore', 'ledger purpose pre_restore' );
	eq( $l[0]['source_nonce'], 'aaaaaa000002', 'ledger links the source nonce' );
	eq( $l[0]['restore']['state'], 'awaiting_snapshot', 'restore record awaiting' );
	eq( $l[0]['entities'], array( 'db', 'plugins' ), 'pre-restore snapshot entities' );
	eq( count( cron_events_for( 'updraft_backupnow_backup_all' ) ), 1, 'pre-restore backup scheduled' );
	eq( cron_events_for( BT_MCP_SNAPSHOT_RESTORE_HOOK ), array(), 'no restore scheduled yet' );

	// Repeat while pending.
	$GLOBALS['cron'] = array(); // cron picked the backup up.
	update_site_option( 'updraft_jobdata_' . $pre, array( 'jobstatus' => 'dbcreating' ) );
	$p = restore_apply( $args );
	code( $p, 'bt_mcp_pre_restore_pending', 'apply 2 before the snapshot finishes' );
	eq( $p->get_error_data()['state'], 'in_progress', 'pending error carries the state' );
	eq( count( ledger() ), 1, 'pending: no second pre-restore snapshot' );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $pre ) );
	eq( $g['restore_for']['state'], 'awaiting_snapshot', 'get on the pre-restore nonce shows the job' );

	// Pre-restore finished but incomplete (backup_finish deletes the job data).
	delete_site_option( 'updraft_jobdata_' . $pre );
	bt_mcp_snap_add_set( $pre, 1700002000, array( 'db' ) );
	code( restore_apply( $args ), 'bt_mcp_pre_restore_incomplete', 'incomplete pre-restore snapshot refused' );
	bt_mcp_snap_add_set( $pre, 1700002000, array( 'db', 'plugins' ) );

	// Apply 2: schedule the restore.
	$a2 = restore_apply( $args );
	noerr( $a2, 'apply 2' );
	eq( $a2['state'], 'restore_scheduled', 'restore scheduled' );
	eq( $a2['rollback']['automatic'], true, 'automatic rollback promised' );
	eq( $a2['rollback']['pre_restore_nonce'], $pre, 'rollback points at the pre-restore snapshot' );
	eq( $a2['verified'], true, 'apply 2 ledger verified' );
	eq( cron_events_for( BT_MCP_SNAPSHOT_RESTORE_HOOK ), array( array( $pre ) ), 'restore event scheduled with the pre nonce' );
	eq( ledger()[0]['restore']['state'], 'scheduled', 'ledger state scheduled' );
	eq( $GLOBALS['restore_calls'], array(), 'handler never restores inline' );

	// Busy while the restore is queued.
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_restore_running', 'create refused while a restore is queued' );
	$again = restore_apply( $args );
	eq( $again['state'], 'restore_scheduled', 'repeat reports the queued restore' );
	eq( count( cron_events_for( BT_MCP_SNAPSHOT_RESTORE_HOOK ) ), 1, 'repeat schedules nothing new' );
	eq( run( 'wp_get_snapshot', array( 'nonce' => 'aaaaaa000002' ) )['restore']['state'], 'scheduled', 'get on the source shows the restore' );

	// Run it (cron).
	$GLOBALS['user_id'] = 0;
	$GLOBALS['options']['bt_mcp_mode'] = 'yolo';
	$state = bt_mcp_snapshot_run_restore( $pre );
	eq( $state, 'done', 'runner: done' );
	eq( count( $GLOBALS['restore_calls'] ), 1, 'runner: one restorer call' );
	eq( $GLOBALS['restore_calls'][0]['nonce'], 'aaaaaa000002', 'runner restored the source set' );
	eq( $GLOBALS['restore_calls'][0]['entities'], array( 'plugins' ), 'runner restored only the chosen entities' );
	eq( $GLOBALS['restore_calls'][0]['skip'], array( 'wp_bt_mcp_audit', 'wp_bt_mcp_undo', 'wp_bt_mcp_pending' ), 'audit, undo ledger and approval queue tables left untouched' );
	eq( $GLOBALS['restore_calls'][0]['maintenance'], true, 'maintenance mode on during restore' );
	ok( ! empty( $GLOBALS['restore_calls'][0]['in_progress'] ), 'restore-in-progress marker set during restore' );
	ok( ! file_exists( ABSPATH . '.maintenance' ), 'maintenance mode off after restore' );
	eq( $GLOBALS['cleanup_browser'], false, 'cleanup runs headless' );
	eq( ledger()[0]['restore']['state'], 'done', 'ledger state done' );
	$row = last_audit();
	eq( $row['tool_name'], 'bt-mcp/restore-run', 'runner audit row' );
	eq( $row['result'], 'ok', 'runner audit ok' );
	ok( false !== strpos( $row['target'], 'nonce=aaaaaa000002' ) && false !== strpos( $row['target'], 'pre=' . $pre ), 'runner audit target names both nonces' );
	eq( bt_mcp_snapshot_run_restore( $pre ), 'refused', 'a finished job cannot run twice' );
	eq( last_audit()['detail'], 'bt_mcp_restore_not_scheduled', 'refused run audited' );
}

function scheduled_restore( $entities = array( 'db', 'plugins' ) ) {
	restore_fixture();
	$args = array( 'nonce' => 'aaaaaa000002', 'entities' => $entities, 'dry_run' => false );
	$a1   = restore_apply( $args );
	$pre  = $a1['pre_restore_nonce'];
	$GLOBALS['cron'] = array();
	bt_mcp_snap_add_set( $pre, 1700002000, array( 'db', 'plugins' ) );
	restore_apply( $args );
	$GLOBALS['options']['bt_mcp_mode'] = 'safe';
	$GLOBALS['options']['bt_mcp_snapshot_before_update'] = 15;
	return $pre;
}

function test_restore_runner() {
	// DB restore clobbers BT-MCP options: the runner puts them back.
	$pre = scheduled_restore();
	$policy = array( 'woocommerce/order-update' => array( 'choice' => 'block', 'fingerprint' => 'fp', 'set_by' => 1, 'set_at' => 1 ) );
	$GLOBALS['options']['bt_mcp_ability_policy'] = $policy;
	eq( $GLOBALS['options']['updraft_backup_history'][1700000500]['always_keep'], true, 'source pinned while the restore is scheduled' );
	eq( bt_mcp_snapshot_run_restore( $pre ), 'done', 'db restore done' );
	eq( get_option( 'bt_mcp_ability_policy' ), $policy, 'policy kept after the DB restore' );
	eq( empty( $GLOBALS['options']['updraft_backup_history'][1700000500]['always_keep'] ), true, 'source unpinned after the restore' );
	eq( get_option( 'bt_mcp_admin_user' ), 1, 'admin pin restored after the DB restore' );
	eq( get_option( 'bt_mcp_mode' ), 'safe', 'mode restored after the DB restore' );
	eq( get_option( 'bt_mcp_snapshot_before_update' ), 15, 'gate window restored' );
	eq( ledger()[0]['restore']['state'], 'done', 'ledger survives the DB restore' );
	ok( $GLOBALS['rebuilds'] >= 1, 'history rescanned after the restore' );

	// Failure -> automatic rollback to the pre-restore snapshot.
	$pre = scheduled_restore();
	$GLOBALS['restore_results'] = array( new WP_Error( 'x', 'disk full' ), true );
	eq( bt_mcp_snapshot_run_restore( $pre ), 'rolled_back', 'failed restore rolled back' );
	eq( count( $GLOBALS['restore_calls'] ), 2, 'two restorer calls' );
	eq( $GLOBALS['restore_calls'][1]['nonce'], $pre, 'second call restores the pre-restore snapshot' );
	eq( $GLOBALS['restore_calls'][1]['entities'], array( 'db', 'plugins' ), 'rollback restores the pre-restore entities' );
	eq( $GLOBALS['restore_calls'][1]['skip'], array( 'wp_bt_mcp_audit', 'wp_bt_mcp_undo', 'wp_bt_mcp_pending' ), 'rollback leaves the audit, undo and queue tables' );
	ok( ! file_exists( ABSPATH . '.maintenance' ), 'maintenance off after rollback' );
	eq( last_audit()['result'], 'error', 'rolled_back audited as error' );
	ok( 0 === strpos( last_audit()['detail'], 'rolled_back: bt_mcp_restore_failed' ), 'audit detail names the failure' );
	eq( ledger()[0]['restore']['state'], 'rolled_back', 'ledger state rolled_back' );

	// Restorer throws, rollback fails too.
	$pre = scheduled_restore();
	$GLOBALS['restore_results'] = array( 'throw', false );
	eq( bt_mcp_snapshot_run_restore( $pre ), 'rollback_failed', 'both failed' );
	ok( false !== strpos( last_audit()['detail'], 'bt_mcp_restore_exception' ), 'exception caught and audited' );
	ok( ! file_exists( ABSPATH . '.maintenance' ), 'maintenance off even when everything fails' );
	eq( get_site_option( 'updraft_restore_in_progress', false ), false, 'in-progress marker cleared after failure' );
	eq( get_option( 'bt_mcp_admin_user' ), 1, 'pins restored even when everything fails' );

	// Attempt row: begin then finish (a fatal mid-restore leaves 'attempt').
	$pre = scheduled_restore();
	$n0  = count( $GLOBALS['audit_rows'] );
	bt_mcp_snapshot_run_restore( $pre );
	eq( count( $GLOBALS['audit_rows'] ), $n0 + 1, 'runner writes one row (begin, then finish updates it)' );

	// Regression (local proof): UpdraftPlus's db stage reads the restorer from
	// the global $updraftplus_restorer; unset, it fatals on use_wpdb().
	eq( $GLOBALS['restore_calls'][0]['global'], true, 'restorer published as $updraftplus_restorer' );
	ok( empty( $GLOBALS['bt_mcp_restore_running'] ), 'shutdown guard disarmed after a normal finish' );

	// A fatal inside the restorer ends the request: the shutdown guard turns
	// maintenance off, clears the provider marker and marks the row.
	$pre = scheduled_restore();
	$l   = ledger();
	$l[0]['restore']['state'] = 'running';
	update_option( 'bt_mcp_snapshot_ledger', $l );
	bt_mcp_snapshot_maintenance( true );
	update_site_option( 'updraft_restore_in_progress', 'deadbeef0001' );
	$policy = array( 'woocommerce/order-update' => array( 'choice' => 'block', 'fingerprint' => 'fp', 'set_by' => 1, 'set_at' => 1 ) );
	$GLOBALS['options']['bt_mcp_ability_policy'] = array( 'woocommerce/order-update' => array( 'choice' => 'run', 'fingerprint' => 'old', 'set_by' => 1, 'set_at' => 1 ) );
	$GLOBALS['bt_mcp_restore_kept'] = array( 'bt_mcp_ability_policy' => $policy );
	$GLOBALS['bt_mcp_restore_running'] = $pre;
	bt_mcp_snapshot_restore_shutdown( $pre, 0, array( 'nonce' => 'x' ) );
	eq( get_option( 'bt_mcp_ability_policy' ), $policy, 'fatal: the policy from before the restore is put back' );
	ok( ! file_exists( ABSPATH . '.maintenance' ), 'fatal: maintenance off' );
	eq( get_site_option( 'updraft_restore_in_progress', false ), false, 'fatal: provider marker cleared (busy() not stuck)' );
	eq( ledger()[0]['restore']['state'], 'interrupted', 'fatal: ledger row interrupted, not stuck running' );
	ok( false !== strpos( ledger()[0]['restore']['detail'], $pre ), 'fatal: detail names the way back' );
	eq( bt_mcp_snapshot_busy( bt_mcp_snapshot_provider() ), '', 'fatal: next job not refused' );
	$GLOBALS['bt_mcp_restore_running'] = null;
	bt_mcp_snapshot_maintenance( true );
	bt_mcp_snapshot_restore_shutdown( $pre, 0, array() );
	ok( file_exists( ABSPATH . '.maintenance' ), 'guard is a no-op when no restore is running' );
	bt_mcp_snapshot_maintenance( false );

	// A provider whose unprotect throws must not stop cleanup: the runner
	// and the shutdown guard still record the state and finish the audit.
	$pre = scheduled_restore();
	$GLOBALS['filters']['bt_mcp_snapshot_provider'] = static function ( $provider ) {
		return new class( $GLOBALS['updraftplus'] ) extends BT_MCP_Snapshot_Provider_UpdraftPlus {
			public function protect( $nonce, $on ) {
				throw new RuntimeException( 'unpin exploded' );
			}
		};
	};
	eq( bt_mcp_snapshot_run_restore( $pre ), 'done', 'unpin-throw: restore still done' );
	ok( false !== strpos( last_audit()['detail'], 'backup unpin failed' ), 'unpin-throw: audit names the failed unpin' );
	eq( ledger()[0]['restore']['state'], 'done', 'unpin-throw: ledger row done' );
	ok( empty( $GLOBALS['bt_mcp_restore_running'] ), 'unpin-throw: guard disarmed after the runner' );
	$l = ledger();
	$l[0]['restore']['state'] = 'running';
	update_option( 'bt_mcp_snapshot_ledger', $l );
	bt_mcp_snapshot_maintenance( true );
	$GLOBALS['bt_mcp_restore_kept']    = array( 'bt_mcp_ability_policy' => array() );
	$GLOBALS['bt_mcp_restore_running'] = $pre;
	bt_mcp_snapshot_restore_shutdown( $pre, 0, array( 'nonce' => 'x' ) );
	eq( ledger()[0]['restore']['state'], 'interrupted', 'unpin-throw guard: interrupted recorded' );
	ok( false !== strpos( ledger()[0]['restore']['detail'], 'backup unpin failed' ), 'unpin-throw guard: detail names the failed unpin' );
	ok( false !== strpos( last_audit()['detail'], 'interrupted' ), 'unpin-throw guard: audit finished' );
	ok( ! file_exists( ABSPATH . '.maintenance' ), 'unpin-throw guard: maintenance off' );
	unset( $GLOBALS['filters']['bt_mcp_snapshot_provider'] );
	// A set the user already marked always-keep stays pinned afterwards.
	restore_fixture();
	$GLOBALS['options']['updraft_backup_history'][1700000500]['always_keep'] = true;
	$a = restore_apply( array( 'nonce' => 'aaaaaa000002', 'entities' => array( 'db' ), 'dry_run' => false ) );
	eq( ledger()[0]['restore']['unprotect'], false, 'user keep flag: not ours to unpin' );
	$GLOBALS['cron'] = array();
	bt_mcp_snap_add_set( $a['pre_restore_nonce'], 1700002000, array( 'db' ) );
	restore_apply( array( 'nonce' => 'aaaaaa000002', 'entities' => array( 'db' ), 'dry_run' => false ) );
	eq( bt_mcp_snapshot_run_restore( $a['pre_restore_nonce'] ), 'done', 'restore of a user-pinned set done' );
	eq( $GLOBALS['options']['updraft_backup_history'][1700000500]['always_keep'], true, 'user keep flag left in place' );

	// Garbage hook argument.
	bt_mcp_snap_reset();
	eq( bt_mcp_snapshot_run_restore( array( 'x' ) ), 'refused', 'non-string hook arg refused' );
	eq( last_audit()['result'], 'error', 'refused run audited' );
}

function test_restore_refusals() {
	restore_fixture();
	unlink( glob( BT_MCP_TEST_UPDRAFT_DIR . '/*themes.zip' )[0] );
	$h = state_hash();
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002' ) ), 'bt_mcp_snapshot_incomplete', 'missing archive refused at dry run' );
	noerr( run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002', 'entities' => 'db,plugins' ) ), 'entities whose archives are local still pass' );
	eq( state_hash(), $h, 'refusals and dry runs wrote nothing' );

	restore_fixture();
	update_site_option( 'updraft_jobdata_cccccc000001', array( 'jobstatus' => 'begun' ) );
	update_option( 'bt_mcp_snapshot_ledger', array( array( 'nonce' => 'cccccc000001', 'created' => time(), 'entities' => array( 'db' ) ) ) );
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'cccccc000001' ) ), 'bt_mcp_snapshot_not_finished', 'unfinished set cannot be restored' );

	restore_fixture();
	$GLOBALS['backup_running'] = 'job';
	$args = array( 'nonce' => 'aaaaaa000002', 'dry_run' => false );
	code( restore_apply( $args ), 'bt_mcp_backup_running', 'busy site: apply refused' );
	eq( ledger(), array(), 'busy: no ledger row' );

	// Stale awaiting job: a fresh pre-restore snapshot is taken.
	restore_fixture();
	$a1   = restore_apply( $args );
	$l    = ledger();
	$l[0]['restore']['created'] = time() - 7200;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$GLOBALS['cron'] = array();
	$a1b = restore_apply( $args );
	eq( $a1b['state'], 'pre_restore_snapshot_started', 'stale awaiting job -> fresh pre-restore snapshot' );
	ok( $a1b['pre_restore_nonce'] !== $a1['pre_restore_nonce'], 'fresh pre-restore nonce' );

	// Restore-record write mismatch: the restore is unscheduled.
	$pre = $a1b['pre_restore_nonce'];
	$GLOBALS['cron'] = array();
	bt_mcp_snap_add_set( $pre, 1700003000, array( 'db', 'plugins', 'themes' ) );
	$GLOBALS['mangle_option']['bt_mcp_snapshot_ledger'] = array();
	code( restore_apply( $args ), 'bt_mcp_write_mismatch', 'restore record mismatch refused' );
	eq( cron_events_for( BT_MCP_SNAPSHOT_RESTORE_HOOK ), array(), 'mismatch: restore unscheduled' );

	// Core fallback.
	bt_mcp_snap_reset( false );
	$r = run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002' ) );
	code( $r, 'bt_mcp_snapshot_unavailable', 'core fallback: restore unavailable' );
	ok( false !== strpos( $r->get_error_message(), 'Nothing was changed' ), 'unavailable says nothing changed' );
}

function test_safe_mode() {
	restore_fixture( false );
	eq( BT_MCP_Capabilities::mode(), 'smart', 'Smart is the default' );
	$GLOBALS['options']['bt_mcp_mode'] = 'yolo';
	eq( BT_MCP_Capabilities::mode(), 'smart', 'stored yolo without the ack resolves to smart' );
	$GLOBALS['options']['bt_mcp_mode'] = 'safe';
	eq( BT_MCP_Capabilities::mode(), 'safe', 'safe mode read' );
	noerr( run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002' ) ), 'safe: dry run needs no approval' );
	noerr( run( 'wp_create_snapshot', array( 'dry_run' => false, 'entities' => 'db' ) ), 'safe: non-dangerous create needs no approval' );
	$GLOBALS['cron'] = array();
	update_option( 'bt_mcp_snapshot_ledger', array() );

	$args = array( 'nonce' => 'aaaaaa000002', 'dry_run' => false );
	$h    = hash( 'sha256', serialize( array( ledger(), $GLOBALS['cron'] ) ) );
	$r    = run( 'wp_restore_snapshot', $args );
	code( $r, 'bt_mcp_approval_required', 'safe: apply without a token refused' );
	eq( last_audit()['result'], 'parked', 'safe: approval_required audited parked (queue row too, D13)' );
	ok( (bool) preg_match( '/^bt_mcp_approval_required rule=A2 approval=[0-9a-f]{16}$/', last_audit()['detail'] ), 'approval_required audit detail names the rule and queue row' );
	ok( ! array_key_exists( 'approval_token', $r->get_error_data() ), 'safe: the 409 carries no token (owner issues it on the screen)' );
	$token = bt_mcp_test_owner_token( $r );
	ok( (bool) preg_match( '/^[0-9a-f]{48}$/', $token ), 'token is 48 hex' );
	ok( (bool) preg_match( '/^[0-9a-f]{16}$/', (string) ( $r->get_error_data()['approval_id'] ?? '' ) ), 'safe: 409 also carries the queue approval_id' );
	eq( $r->get_error_data()['status'], 409, 'safe: interactive path stays a 409' );
	eq( hash( 'sha256', serialize( array( ledger(), $GLOBALS['cron'] ) ) ), $h, 'refusal changed nothing' );
	ok( false === strpos( serialize( get_option( 'bt_mcp_approvals' ) ), $token ), 'only the token hash is stored' );

	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => str_repeat( 'a', 48 ) ) ), 'bt_mcp_approval_invalid', 'unknown token refused' );
	eq( last_audit()['result'], 'denied', 'invalid token audited denied' );
	code( run( 'wp_restore_snapshot', array( 'nonce' => 'aaaaaa000002', 'entities' => 'db', 'dry_run' => false, 'approval_token' => $token ) ), 'bt_mcp_approval_invalid', 'token bound to the arguments' );
	bt_mcp_test_add_user( 1, 'brad', 'brad@example.test', array( 'administrator' ) );

	$a1 = run( 'wp_restore_snapshot', $args + array( 'approval_token' => $token ) );
	noerr( $a1, 'safe: approved apply 1 acts' );
	eq( $a1['state'], 'pre_restore_snapshot_started', 'approved apply 1 started the pre-restore snapshot' );
	ok( false === strpos( json_encode( $GLOBALS['audit_rows'] ), $token ), 'token never in an audit row' );
	$pre = $a1['pre_restore_nonce'];
	$GLOBALS['cron'] = array();
	bt_mcp_snap_add_set( $pre, 1700002000, array( 'db', 'plugins', 'themes' ) );
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $token ) ), 'bt_mcp_approval_used', 'consumed token stays consumed on the retry' );
	// Step 2 needs a fresh owner token (single-use tokens never carry through).
	$r2 = run( 'wp_restore_snapshot', $args );
	code( $r2, 'bt_mcp_approval_required', 'safe: step 2 parks again for a fresh token' );
	$token2 = bt_mcp_test_owner_token( $r2 );
	$a2 = run( 'wp_restore_snapshot', $args + array( 'approval_token' => $token2 ) );
	noerr( $a2, 'fresh token carries the multi-step restore through' );
	eq( $a2['state'], 'restore_scheduled', 'approved apply 2 scheduled the restore' );
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $token2 ) ), 'bt_mcp_approval_used', 'token is single use once final' );

	// A non-final step burns its token too: the retry is refused.
	restore_fixture();
	$GLOBALS['options']['bt_mcp_mode'] = 'safe';
	$t = bt_mcp_test_owner_token( run( 'wp_restore_snapshot', $args ) );
	run( 'wp_restore_snapshot', $args + array( 'approval_token' => $t ) );
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $t ) ), 'bt_mcp_approval_used', 'consumed token stays consumed mid-restore' );
	$t2 = bt_mcp_test_owner_token( run( 'wp_restore_snapshot', $args ) );
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $t2 ) ), 'bt_mcp_pre_restore_pending', 'pending with a fresh token' );
	$GLOBALS['user_id'] = 5;
	bt_mcp_test_add_user( 5, 'admin2', 'a2@example.test', array( 'administrator' ) );
	$GLOBALS['options']['bt_mcp_admin_user'] = 5;
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $t ) ), 'bt_mcp_approval_invalid', 'token bound to the user' );
	$GLOBALS['user_id'] = 1;
	$GLOBALS['options']['bt_mcp_admin_user'] = 1;

	// Expiry (a fresh, unused token past its time).
	$t3 = bt_mcp_test_owner_token( run( 'wp_restore_snapshot', $args ) );
	$rows = get_option( 'bt_mcp_approvals' );
	foreach ( $rows as $i => $row ) {
		$rows[ $i ]['expires'] = time() - 5;
	}
	update_option( 'bt_mcp_approvals', $rows );
	code( run( 'wp_restore_snapshot', $args + array( 'approval_token' => $t3 ) ), 'bt_mcp_approval_expired', 'expired token refused' );

	// Other dangerous tools in Safe mode.
	code( run( 'wp_delete_user', array( 'id' => 3, 'reassign' => 1 ) ), 'bt_mcp_approval_required', 'safe mode covers every dangerous tool' );
	eq( isset( $GLOBALS['users'][3] ), true, 'user not deleted without approval' );

	// YOLO: an actual restore runs (A2 is a rule park, not a stop-list hold).
	restore_fixture();
	$ya = run( 'wp_restore_snapshot', $args );
	noerr( $ya, 'YOLO: apply runs without approval' );
	eq( isset( $ya['state'] ) ? $ya['state'] : null, 'pre_restore_snapshot_started', 'YOLO: apply 1 started' );

	// Mode switch: free, validated, audited.
	bt_mcp_snap_reset();
	code( BT_MCP_Admin::apply_mode( 'yolo', '0' ), 'bt_mcp_yolo_confirm', 'yolo without the confirm box refused' );
	eq( get_option( 'bt_mcp_mode', 'unset' ), 'unset', 'refused yolo stored nothing' );
	noerr( BT_MCP_Admin::apply_mode( 'safe', '30' ), 'switch to safe' );
	eq( get_option( 'bt_mcp_mode' ), 'safe', 'mode stored' );
	eq( get_option( 'bt_mcp_snapshot_before_update' ), 30, 'window stored' );
	eq( last_audit()['tool_name'], 'bt-mcp/admin-mode', 'mode switch audited' );
	eq( last_audit()['detail'], 'mode smart->safe window 0->30', 'mode audit detail' );
	code( BT_MCP_Admin::apply_mode( 'reckless', '0' ), 'bt_mcp_bad_mode', 'bad mode refused' );
	eq( last_audit()['result'], 'denied', 'bad mode audited denied' );
	code( BT_MCP_Admin::apply_mode( 'yolo', '-1', true ), 'bt_mcp_bad_window', 'bad window refused' );
	eq( get_option( 'bt_mcp_mode' ), 'safe', 'refusal changed nothing' );
	noerr( BT_MCP_Admin::apply_mode( 'yolo', '0', true ), 'yolo with the confirm box saved' );
	$ack = get_option( 'bt_mcp_yolo_ack' );
	ok( is_array( $ack ) && (int) $ack['user_id'] > 0 && ! empty( $ack['time'] ), 'yolo ack records user and time' );
	eq( BT_MCP_Capabilities::mode(), 'yolo', 'acked yolo resolves to yolo' );
	noerr( BT_MCP_Admin::apply_mode( 'smart', '0' ), 'back to smart' );
	eq( get_option( 'bt_mcp_yolo_ack', false ), false, 'leaving yolo clears the ack' );
	// The old autonomy option is not written by the mode form any more.
	eq( get_option( 'bt_mcp_admin_autonomy', '0' ), '0', 'autonomy option untouched by apply_mode' );
	ok( ! method_exists( 'BT_MCP_Capabilities', 'admin_autonomy' ), 'admin_autonomy() removed' );
	$GLOBALS['mangle_option']['bt_mcp_mode'] = 'x';
	code( BT_MCP_Admin::apply_mode( 'yolo', '0', true ), 'bt_mcp_write_mismatch', 'mode write verified by read-back' );
	unset( $GLOBALS['mangle_option']['bt_mcp_mode'] );
}

function test_before_update_gate() {
	// Stored window 0: Smart (the default) reads an effective 1440 min
	// window, so the gate is ON by default; Safe keeps it off, and YOLO with
	// an owner-confirmed host backup skips it.
	bt_mcp_snap_reset();
	eq( BT_MCP_Capabilities::effective_snapshot_window(), 1440, 'Smart: effective window 1440 when stored 0' );
	$r = bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' );
	code( $r, 'bt_mcp_snapshot_required', 'Smart: gate on by default (effective 1440)' );
	ok( ! is_wp_error( $r ) || false !== strpos( $r->get_error_message(), '1440 minute window' ), 'Smart: message names the 1440 minute window' );
	update_option( 'bt_mcp_mode', 'safe' );
	eq( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), true, 'Safe: gate off when stored 0' );
	yolo_on();
	eq( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), true, 'YOLO owner_confirmed: gate skipped' );
	// The gate checks below run under Smart, where the owner window applies.
	update_option( 'bt_mcp_mode', 'smart' );
	delete_option( 'bt_mcp_yolo_ack' );
	update_option( 'bt_mcp_snapshot_before_update', 30 );
	eq( BT_MCP_Capabilities::effective_snapshot_window(), 30, 'owner-set window wins' );
	$r = bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' );
	code( $r, 'bt_mcp_snapshot_required', 'gate on, no snapshot -> required' );
	ok( false !== strpos( $r->get_error_message(), 'wp_create_snapshot' ) && false !== strpos( $r->get_error_message(), 'hello-dolly' ), 'message names the exact call' );

	$c = run( 'wp_create_snapshot', array( 'entities' => 'db,plugins', 'for_update' => array( 'kind' => 'plugin', 'target' => 'hello-dolly/hello.php' ), 'dry_run' => false ) );
	eq( ledger()[0]['purpose'], 'before_update', 'for_update -> purpose before_update' );
	code( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), 'bt_mcp_snapshot_required', 'scheduled snapshot does not pass' );
	bt_mcp_snap_add_set( $c['nonce'], 1700001000, array( 'db', 'plugins' ) );
	eq( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), true, 'finished tagged snapshot passes' );
	code( bt_mcp_snapshot_before_update_gate( 'plugin', 'akismet/akismet.php' ), 'bt_mcp_snapshot_required', 'tag for another plugin does not pass' );
	code( bt_mcp_snapshot_before_update_gate( 'theme', 'hello-dolly/hello.php' ), 'bt_mcp_snapshot_required', 'tag kind must match' );
	$l = ledger();
	$l[0]['created'] = time() - 3600;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	code( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), 'bt_mcp_snapshot_required', 'outside the window does not pass' );
	$GLOBALS['cron'] = array();
	$c2 = run( 'wp_create_snapshot', array( 'dry_run' => false ) );
	bt_mcp_snap_add_set( $c2['nonce'], 1700005000, bt_mcp_snapshot_entities() );
	eq( bt_mcp_snapshot_before_update_gate( 'theme', 'twentytwentyfive' ), true, 'full snapshot covers any update' );

	// Core fallback: gate on still passes (core rollback copy), no warning.
	bt_mcp_snap_reset( false );
	update_option( 'bt_mcp_snapshot_before_update', 30 );
	eq( bt_mcp_snapshot_before_update_gate( 'plugin', 'hello-dolly/hello.php' ), true, 'core fallback: gate passes' );

	// Smart: with no covering snapshot, B7 parks the update (202) before the
	// gate or the upgrader runs.
	bt_mcp_snap_reset();
	set_site_transient( 'update_plugins', (object) array( 'response' => array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8.0' ) ) ) );
	$r = run( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	code( $r, 'bt_mcp_approval_pending', 'Smart: uncovered update parked' );
	eq( is_wp_error( $r ) ? $r->get_error_data()['rule'] : '', 'B7', 'Smart: parked under B7' );
	eq( $GLOBALS['plugins']['hello-dolly/hello.php']['Version'], '1.7.2', 'Smart: parked update changed nothing' );
	// Smart with a finished, tagged snapshot: B7 runs and the update goes through.
	$GLOBALS['cron'] = array();
	$c = run( 'wp_create_snapshot', array( 'entities' => 'db,plugins', 'for_update' => array( 'kind' => 'plugin', 'target' => 'hello-dolly/hello.php' ), 'dry_run' => false ) );
	bt_mcp_snap_add_set( $c['nonce'], time() - 60, array( 'db', 'plugins' ) );
	$r = run( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	eq( is_array( $r ) ? $r['new_version'] : $r->get_error_code(), '1.8.0', 'Smart: covered update runs without approval' );

	// Wired into wp_update_plugin, before the upgrader. An owner-confirmed
	// YOLO site skips the gate; a provider acknowledgment with no fresh
	// nightly backup still hits the window gate when the handler runs.
	bt_mcp_snap_reset();
	yolo_on();
	update_option( 'bt_mcp_snapshot_before_update', 30 );
	set_site_transient( 'update_plugins', (object) array( 'response' => array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8.0' ) ) ) );
	$r = run( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	eq( is_array( $r ) ? $r['new_version'] : $r->get_error_code(), '1.8.0', 'YOLO owner_confirmed: update runs past the gate' );
	bt_mcp_snap_reset();
	$GLOBALS['options']['bt_mcp_mode']     = 'yolo';
	$GLOBALS['options']['bt_mcp_yolo_ack'] = array( 'user_id' => 1, 'time' => 1700000000, 'backup' => 'provider' );
	update_option( 'bt_mcp_snapshot_before_update', 30 );
	set_site_transient( 'update_plugins', (object) array( 'response' => array( 'hello-dolly/hello.php' => array( 'new_version' => '1.8.0' ) ) ) );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	code( $r, 'bt_mcp_snapshot_required', 'wp_update_plugin refused by the gate' );
	eq( $GLOBALS['plugins']['hello-dolly/hello.php']['Version'], '1.7.2', 'plugin not updated' );

	$theme = src( 'class-bt-mcp-handlers-appearance-themes.php' );
	$g     = strpos( $theme, "bt_mcp_snapshot_before_update_gate( 'theme'" );
	ok( false !== $g && $g < strpos( $theme, 'new Theme_Upgrader' ), 'wp_update_theme calls the gate before the upgrader' );
	$plug = src( 'class-bt-mcp-handlers-plugins-write.php' );
	ok( strpos( $plug, "bt_mcp_snapshot_before_update_gate( 'plugin'" ) < strpos( $plug, 'new Plugin_Upgrader' ), 'wp_update_plugin calls the gate before the upgrader' );
}

/*
 * Regression: a started backup must persist as a real job without a browser.
 * Local proof (UpdraftPlus 1.26.13) showed the backupnow event left queued
 * and never booted: spawn_cron() was refused by the 60 s lock this request's
 * own wp_loaded spawn had just taken, and nothing kicked cron again.
 */
function test_job_persistence() {
	bt_mcp_snap_reset();
	$GLOBALS['cron_locked'] = true; // A runner spawned moments ago holds the lock.
	$r = run( 'wp_create_snapshot', array( 'entities' => 'db', 'dry_run' => false ) );
	noerr( $r, 'start with the cron lock held' );
	$nonce = $r['nonce'];
	$ev    = cron_events_for( 'updraft_backupnow_backup_database' );
	eq( count( $ev ), 1, 'start: backupnow event persisted in the cron table' );
	eq( $ev[0][0]['use_nonce'], $nonce, 'start: event carries the job nonce' );
	eq( $r['cron_kick'], 'handover', 'locked spawn_cron is handed over, not dropped' );
	eq( count( $GLOBALS['loopbacks'] ), 1, 'one loopback to wp-cron.php' );
	ok( false !== strpos( $GLOBALS['loopbacks'][0]['url'], 'wp-cron.php?doing_wp_cron=' ), 'loopback targets wp-cron.php with a lock key' );
	eq( (string) get_transient( 'doing_cron' ), substr( $GLOBALS['loopbacks'][0]['url'], strpos( $GLOBALS['loopbacks'][0]['url'], '=' ) + 1 ), 'hand-over sets the lock the loopback carries' );
	eq( $GLOBALS['loopbacks'][0]['args']['blocking'], false, 'loopback is non-blocking' );
	eq( ledger()[0]['kick'], 'handover', 'ledger records the kick' );
	eq( $GLOBALS['updraftplus']->backups_ran, 0, 'backup still never runs inline' );

	// Unlocked: plain spawn_cron, no hand-over.
	bt_mcp_snap_reset();
	$r = run( 'wp_create_snapshot', array( 'entities' => 'db', 'dry_run' => false ) );
	eq( $r['cron_kick'], 'spawned', 'free lock: spawn_cron' );
	eq( count( $GLOBALS['loopbacks'] ), 0, 'free lock: no forced loopback' );

	// Cron never fired: the poll is the continuation loop.
	$GLOBALS['cron_locked'] = true;
	$g = run( 'wp_get_snapshot', array( 'nonce' => $r['nonce'] ) );
	eq( $g['state'], 'scheduled', 'not yet overdue: scheduled' );
	ok( ! isset( $g['cron_kick'] ), 'not overdue: poll does not kick' );
	bt_mcp_snap_age_cron( 60 );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $r['nonce'] ) );
	eq( $g['cron_kick'], 'handover', 'overdue start event: poll kicks cron' );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $r['nonce'] ) );
	eq( $g['cron_kick'], 'recent', 'second poll inside 20 s does not kick again' );
	eq( count( $GLOBALS['loopbacks'] ), 1, 'one forced kick per window' );

	// Cron fires: UpdraftPlus boots the job and persists job data.
	$nonce = $r['nonce'];
	eq( bt_mcp_snap_run_cron(), array( 'updraft_backupnow_backup_database' ), 'cron runs the backupnow event' );
	$job = get_site_option( 'updraft_jobdata_' . $nonce );
	ok( is_array( $job ) && 'begun' === $job['jobstatus'], 'job data persisted under the nonce after boot' );
	eq( $job['label'], 'Second Shift MCP snapshot', 'label reached the job' );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['state'], 'in_progress', 'booted job reads in_progress' );
	eq( $g['jobstatus'], 'begun', 'jobstatus from job data' );
	$l = run( 'wp_list_snapshots' );
	eq( $l['running'][0]['nonce'], $nonce, 'list shows the running job' );
	code( run( 'wp_create_snapshot', array( 'dry_run' => false ) ), 'bt_mcp_backup_running', 'resumption queued -> busy' );

	// Resumption overdue (its cron never fired): the poll kicks again.
	delete_transient( 'bt_mcp_snapshot_kicked' );
	$GLOBALS['loopbacks'] = array();
	bt_mcp_snap_age_cron( 400 );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['cron_kick'], 'handover', 'overdue resumption: poll kicks cron' );
	eq( count( $GLOBALS['loopbacks'] ), 1, 'resumption kick loopback sent' );

	// UpdraftPlus saves the set to its history as each entity finishes (files
	// before the database), while the job is still running: not finished yet.
	bt_mcp_snap_add_set( $nonce, time(), array( 'plugins' ), true );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['state'], 'in_progress', 'partial set in history + live job data: still in_progress' );
	$l = run( 'wp_list_snapshots' );
	eq( $l['running'][0]['nonce'], $nonce, 'partial set: listed under running' );
	ok( ! in_array( $nonce, array_column( $l['backups'], 'nonce' ), true ), 'partial set: not listed as a finished backup' );
	code( run( 'wp_restore_snapshot', array( 'nonce' => $nonce, 'dry_run' => true ) ), 'bt_mcp_snapshot_not_finished', 'partial set: restore refused' );
	// A DB restore brings back mid-backup job data that never finishes: a set
	// that already covers the request still reads finished.
	bt_mcp_snap_add_set( $nonce, time(), array( 'db' ), true );
	eq( run( 'wp_get_snapshot', array( 'nonce' => $nonce ) )['state'], 'finished', 'covering set + stale job data: finished' );
	bt_mcp_snap_add_set( $nonce, time(), array( 'plugins' ), true );

	// Final chunk: set in history, job data deleted (as backup_finish does).
	eq( bt_mcp_snap_run_cron(), array( 'updraft_backup_resume' ), 'cron runs the resumption' );
	eq( get_site_option( 'updraft_jobdata_' . $nonce ), false, 'job data deleted on finish' );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['state'], 'finished', 'finished after the job data is gone' );
	eq( $g['complete'], true, 'finished set covers the request' );
	ok( ! isset( $g['cron_kick'] ), 'nothing overdue: no kick' );
	eq( run( 'wp_list_snapshots' )['running'], array(), 'list: nothing running' );

	// A BT-MCP row whose set the provider's retention deleted reads gone,
	// not scheduled forever.
	$l = ledger();
	$l[0]['created'] = time() - 3600;
	update_option( 'bt_mcp_snapshot_ledger', $l );
	$GLOBALS['options']['updraft_backup_history'] = array_filter( $GLOBALS['options']['updraft_backup_history'], function ( $s ) use ( $nonce ) { return $s['nonce'] !== $nonce; } );
	$g = run( 'wp_get_snapshot', array( 'nonce' => $nonce ) );
	eq( $g['state'], 'gone', 'pruned set: gone' );
	ok( false !== strpos( $g['detail'], 'retention' ), 'gone: detail names retention' );
	eq( run( 'wp_list_snapshots' )['running'], array(), 'gone: not listed as running' );

	// Refusals: system cron, and an event that did not persist.
	bt_mcp_snap_reset();
	$GLOBALS['cron_noread'] = true;
	$r = run( 'wp_create_snapshot', array( 'entities' => 'db', 'dry_run' => false ) );
	code( $r, 'bt_mcp_schedule_failed', 'event that does not read back is refused' );
	eq( ledger(), array(), 'unpersisted event: no ledger row' );
	eq( $GLOBALS['spawned'], 0, 'unpersisted event: cron not kicked' );
}

function test_host_agnostic() {
	foreach ( array( 'class-bt-mcp-handlers-snapshots.php', 'class-bt-mcp-handlers-snapshots-write.php' ) as $f ) {
		$s = src( $f );
		ok( ! preg_match( '/\bdo_action\s*\(/', $s ), $f . ': never fires an action inline' );
		ok( false === strpos( $s, "get_option( 'updraft_jobdata" ), $f . ': job data never via get_option' );
	}
	$read  = src( 'class-bt-mcp-handlers-snapshots.php' );
	$start = strpos( $read, 'class BT_MCP_Snapshot_Provider_UpdraftPlus' );
	$end   = strpos( $read, 'class BT_MCP_Snapshot_Provider_Core' );
	$out   = substr( $read, 0, $start ) . substr( $read, $end );
	$out  .= src( 'class-bt-mcp-handlers-snapshots-write.php' );
	$out   = preg_replace( '#/\*.*?\*/#s', '', $out );
	$out   = preg_replace( '#//[^\n]*#', '', $out );
	ok( ! preg_match( "/updraft_|UpdraftPlus_|Updraft_Restorer|->up\\b/", $out ), 'no UpdraftPlus code path outside the adapter' );
	ok( 1 === preg_match_all( "/class_exists\\( 'UpdraftPlus' \\)/", $out ), 'one detection point (bt_mcp_snapshot_provider)' );

	// Admin card: recommendation only without a provider, never a notice.
	bt_mcp_snap_reset( false );
	$card = BT_MCP_Admin::snapshot_card();
	eq( $card['title'], 'Snapshots: recommended', 'card recommends a provider when none is active' );
	ok( false !== strpos( $card['body'], 'Updates already work' ), 'card is a recommendation, not a warning' );
	bt_mcp_snap_reset();
	eq( BT_MCP_Admin::snapshot_card()['title'], 'Snapshots: updraftplus', 'card names the active provider' );
	$admin = file_get_contents( $GLOBALS['plugin_root'] . '/includes/admin/class-bt-mcp-admin.php' );
	ok( false === strpos( $admin, 'admin_notices' ), 'no admin notice is registered' );

	// Provider filter: a third-party provider replaces the adapter.
	bt_mcp_snap_reset( false );
	$GLOBALS['wp_version'] = '6.2';
	$f = ( new BT_MCP_Snapshot_Provider_Core() )->features();
	eq( $f['update_rollback'], false, 'core rollback reported only on WP 6.3+' );
}
