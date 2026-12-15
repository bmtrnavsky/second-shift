<?php
/**
 * Functional tests for the B6 revision + history handlers (php-wasm 8.3).
 *
 * Each group drives the real handler functions with decoded MCP arguments and
 * asserts the refusal, both gates, the snapshot, the read-back, and the failure
 * branches. No WordPress: see revisions-stubs.php for the surface.
 */

function ok( $cond, $name, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['passes']++;
	} else {
		$GLOBALS['fails']++;
		echo 'FAIL ' . $name . ( '' !== $extra ? ' :: ' . $extra : '' ) . "\n";
	}
}

function err_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'not-an-error';
}

function err_status( $r ) {
	if ( ! is_wp_error( $r ) ) {
		return 0;
	}
	$data = $r->get_error_data();
	return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
}

function opt_entries( $post_id ) {
	$row = get_option( 'bt_mcp_undo_post_' . (int) $post_id );
	return ( is_array( $row ) && isset( $row['entries'] ) && is_array( $row['entries'] ) ) ? $row['entries'] : array();
}

/* ---------------------------------------------------------------- args */

function test_args() {
	harness_reset();

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42, 'foo' => 1 ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: list_revisions refuses an unknown argument' );
	ok( 400 === err_status( $r ), 'args: unknown argument is 400' );
	ok( false !== strpos( $r->get_error_message(), 'per_page' ), 'args: the refusal names the accepted arguments' );

	$r = bt_mcp_handle_wp_list_revisions( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: list_revisions needs post_id' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 0 ) );
	ok( 'bt_mcp_invalid_id' === err_code( $r ), 'args: a zero post_id is an invalid id, not a 404' );

	$r = bt_mcp_handle_wp_get_revision( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: get_revision needs revision_id' );

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 700, 'id' => 701 ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'args: revision_id and id that disagree are refused' );
	ok( 400 === err_status( $r ), 'args: conflicting ids are 400' );

	$r = bt_mcp_handle_wp_get_revision( array( 'id' => 700 ) );
	ok( is_array( $r ) && 700 === $r['revision_id'], 'args: id alone is accepted as the upstream alias' );

	$r = bt_mcp_handle_wp_restore_revision( array( 'post_id' => 42, 'swap' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: restore_revision refuses an unknown argument' );

	$r = bt_mcp_handle_wp_history_get( array( 'token' => str_repeat( 'a', 32 ) ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: a snapshot token needs post_id' );

	$r = bt_mcp_handle_wp_history_get( array( 'post_id' => 42, 'token' => 'nothex' ) );
	ok( 'bt_mcp_invalid_token' === err_code( $r ), 'args: a malformed token is refused by shape' );

	$r = bt_mcp_handle_wp_history_get( array( 'post_id' => 42, 'token' => str_repeat( 'a', 32 ), 'revision_id' => 700 ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'args: history_get refuses a token and a revision together' );

	$r = bt_mcp_handle_wp_history_apply( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: history_apply needs a revision or a token' );

	$r = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'revision_id' => 700, 'token' => str_repeat( 'b', 32 ) ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'args: history_apply refuses a revision and a token together' );

	$r = bt_mcp_handle_wp_history_diff( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: history_diff needs from_revision_id' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'fields' => array( 'slug' ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: diff refuses an unknown field' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'fields' => array() ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: diff refuses an empty fields list' );

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42, 'limit' => 1000 ) );
	ok( is_array( $r ) && 200 === $r['limit'], 'args: history limit clamps to 200' );

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42, 'page' => 1 ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: history_list refuses page (it pages by offset)' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42, 'per_page' => 1000 ) );
	ok( is_array( $r ) && 100 === $r['per_page'], 'args: per_page clamps to 100' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42, 'per_page' => 0 ) );
	ok( is_array( $r ) && 1 === $r['per_page'], 'args: per_page 0 clamps up to 1' );
}

/* --------------------------------------------------------------- gates */

function test_gates() {
	$calls = array(
		'wp_list_revisions'   => array( 'post_id' => 42 ),
		'wp_get_revision'     => array( 'revision_id' => 700 ),
		'wp_restore_revision' => array( 'revision_id' => 702 ),
		'wp_delete_revision'  => array( 'revision_id' => 700 ),
		'wp_history_list'     => array( 'post_id' => 42 ),
		'wp_history_get'      => array( 'revision_id' => 700 ),
		'wp_history_diff'     => array( 'from_revision_id' => 700 ),
		'wp_history_apply'    => array( 'revision_id' => 701 ),
	);

	foreach ( $calls as $tool => $args ) {
		harness_reset();
		$GLOBALS['gate_calls'] = array();
		$r                     = call_user_func( 'bt_mcp_handle_' . $tool, $args );
		ok( is_array( $r ), 'gates: ' . $tool . ' succeeds with full caps', err_code( $r ) );
		ok( array( $tool ) === $GLOBALS['gate_calls'], 'gates: ' . $tool . ' calls check_call exactly once with its own name', implode( ',', $GLOBALS['gate_calls'] ) );
	}

	harness_reset();
	$GLOBALS['gate_deny']['wp_restore_revision'] = true;
	$r = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 702 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ) && 403 === err_status( $r ), 'gates: gate 1 denial is a 403' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'gates: gate 1 denial writes no snapshot' );
	ok( 'Live body' === get_post( 42 )->post_content, 'gates: gate 1 denial leaves the post alone' );

	$dangerous = array();
	foreach ( array_keys( $calls ) as $tool ) {
		if ( in_array( $tool, $GLOBALS['dangerous'], true ) ) {
			$dangerous[] = $tool;
		}
	}
	ok( array() === $dangerous, 'gates: no revisions tool is dangerous-flagged (PORT-PLAN section 2 B6)' );
}

/* ---------------------------------------------------------------- list */

function test_list() {
	harness_reset();

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42 ) );
	ok( 3 === $r['total'], 'list: total counts every revision' );
	ok( 3 === $r['count'], 'list: count matches the page' );
	ok( 702 === $r['latest_revision_id'], 'list: latest_revision_id is the newest revision' );
	ok( 702 === $r['revisions'][0]['revision_id'], 'list: newest first' );
	ok( true === $r['revisions'][0]['is_latest'], 'list: is_latest on the newest' );
	ok( false === $r['revisions'][1]['is_latest'], 'list: older revisions are not latest' );
	ok( 7 === $r['revisions'][2]['content_length'], 'list: content_length is the body length' );
	ok( ! isset( $r['revisions'][0]['content'] ), 'list: the body is never included' );
	ok( 1 === $r['revisions'][0]['author'], 'list: author id is reported' );
	ok( 2 === $r['revisions'][1]['author'], 'list: the per-revision author is reported' );
	ok( '2026-10-19 03:00:00' === $r['revisions'][0]['date_gmt'], 'list: date_gmt is reported (3rd revision = +3h)' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42, 'per_page' => 2, 'page' => 2 ) );
	ok( 1 === $r['count'] && 700 === $r['revisions'][0]['revision_id'], 'list: page 2 holds the oldest revision' );
	ok( 2 === $r['total_pages'], 'list: total_pages is computed from total and per_page' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42, 'per_page' => 2, 'page' => 9 ) );
	ok( 0 === $r['count'] && array() === $r['revisions'], 'list: a page past the end is empty, not an error' );

	$GLOBALS['caps_denied'] = array( 'edit_post' );
	$r                     = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 42 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ) && 403 === err_status( $r ), 'list: read_post is not enough; edit_post is required' );
	$GLOBALS['caps_denied'] = array();

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 999 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'list: an unknown post is a 404' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 55 ) );
	ok( 'bt_mcp_unsupported_post_type' === err_code( $r ), 'list: an attachment id is refused' );

	$r = bt_mcp_handle_wp_list_revisions( array( 'post_id' => 44 ) );
	ok( 0 === $r['total'] && 0 === $r['latest_revision_id'], 'list: a post with no revisions is empty, not an error' );
}

/* ----------------------------------------------------------------- get */

function test_get() {
	harness_reset();

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 701 ) );
	ok( 'Body v2' === $r['content'], 'get: the body is returned raw' );
	ok( 7 === $r['content_length'] && 7 === $r['content_bytes'], 'get: content_length and content_bytes agree' );
	ok( 700 === $r['previous_revision_id'], 'get: previous_revision_id is the older revision' );
	ok( false === $r['is_latest'], 'get: a middle revision is not latest' );
	ok( 42 === $r['post_id'], 'get: the parent post id is reported' );
	ok( 'Excerpt v2' === $r['excerpt'], 'get: the excerpt is returned' );

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 702 ) );
	ok( true === $r['is_latest'] && 701 === $r['previous_revision_id'], 'get: the newest revision points at the one before it' );

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 700 ) );
	ok( 0 === $r['previous_revision_id'], 'get: the oldest revision has no previous' );

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 700, 'post_id' => 43 ) );
	ok( 'bt_mcp_revision_mismatch' === err_code( $r ) && 400 === err_status( $r ), 'get: a wrong post_id is refused, not ignored' );

	$r = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 42 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'get: a post id is not a revision id' );

	$GLOBALS['caps_denied'] = array( 'edit_post' );
	$r                     = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'get: edit_post is required to read the body' );
	$GLOBALS['caps_denied'] = array( 'edit_post:42' );
	$r                     = bt_mcp_handle_wp_get_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'get: the parent object cap is checked, not a global cap' );
	$GLOBALS['caps_denied'] = array();
}

/* ------------------------------------------------------------- restore */

function test_restore() {
	harness_reset();

	$r = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701, 'post_id' => 42 ) );
	ok( is_array( $r ) && true === $r['restored'], 'restore: succeeds', err_code( $r ) );
	ok( 42 === $r['post_id'] && 701 === $r['revision_id'], 'restore: reports the parent and the revision' );
	ok( 'Body v2' === get_post( 42 )->post_content, 'restore: the live body is the revision body' );
	ok( 'Title v2' === get_post( 42 )->post_title, 'restore: the live title is the revision title' );
	ok( 'Excerpt v2' === get_post( 42 )->post_excerpt, 'restore: the live excerpt is the revision excerpt' );
	ok( true === $r['changed'] && in_array( 'content', $r['fields_restored'], true ), 'restore: changed fields are reported' );
	ok( 7 === $r['state']['content_length'], 'restore: the read-back state is the post after the restore' );

	$entries = opt_entries( 42 );
	ok( 1 === count( $entries ), 'restore: exactly one snapshot was stored before the write' );
	$snap = $entries[0];
	ok( 'Live body' === $snap['state']['content'], 'restore: the snapshot holds the PRE-restore body' );
	ok( 'wp_restore_revision' === $snap['op'], 'restore: the snapshot names the tool that took it' );
	ok( 1 === $snap['user_id'], 'restore: the snapshot is owned by the caller' );
	ok( bt_mcp_revisions_is_token( $snap['token'] ), 'restore: the token is 32 lowercase hex characters' );
	ok( BT_MCP_REVISIONS_SNAPSHOT_TTL === ( $snap['expires_at'] - $snap['created_at'] ), 'restore: the snapshot has a 72h TTL' );
	ok( false === $GLOBALS['option_autoload']['bt_mcp_undo_post_42'], 'restore: the snapshot option is written with autoload off' );
	ok( $snap['token'] === $r['undo']['token'], 'restore: the response carries the snapshot token' );
	ok( 72 === $r['undo']['ttl_hours'], 'restore: the undo envelope reports the TTL in hours' );
	ok( 701 !== $r['new_revision_id'] && $r['new_revision_id'] > 702, 'restore: the restore saved a new revision' );
	$new = wp_get_post_revision( $r['new_revision_id'] );
	ok( $new && 'Live body' === $new->post_content, 'restore: the new revision holds the pre-restore body (the undo path)' );

	// Restoring the same body again is a no-op and says so.
	$r = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( false === $r['changed'], 'restore: restoring identical content reports changed false' );
	ok( array() === $r['fields_restored'], 'restore: no fields are claimed when nothing changed' );

	// Core can return a WP_Error, which the draft treated as success.
	harness_reset();
	$GLOBALS['restore_result'] = 'error';
	$r                         = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_restore_failed' === err_code( $r ), 'restore: a core WP_Error is reported as an error, not restored:true' );
	ok( 500 === err_status( $r ), 'restore: a core refusal is a 500' );
	ok( 'Live body' === get_post( 42 )->post_content, 'restore: nothing is written on a core refusal' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'restore: the unused snapshot is discarded on failure' );

	$GLOBALS['restore_result'] = 'false';
	$r                         = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_restore_failed' === err_code( $r ), 'restore: a false return is an error' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'restore: the snapshot is discarded on a false return' );

	// Fail closed: no snapshot, no restore.
	$GLOBALS['restore_result']    = null;
	$GLOBALS['option_write_fail'] = array( 'bt_mcp_undo_post_42' );
	$r                            = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_snapshot_failed' === err_code( $r ), 'restore: fails closed when the snapshot cannot be stored' );
	ok( 500 === err_status( $r ), 'restore: snapshot failure is a 500' );
	ok( 'Live body' === get_post( 42 )->post_content, 'restore: no write happens when the snapshot failed' );
	$GLOBALS['option_write_fail'] = array();

	// Ring cap.
	harness_reset();
	for ( $i = 0; $i < 6; $i++ ) {
		bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 700 ) );
	}
	$entries = opt_entries( 42 );
	ok( BT_MCP_REVISIONS_MAX_SNAPSHOTS === count( $entries ), 'restore: the snapshot ring is capped at 5 entries' );
	ok( (int) $entries[0]['created_at'] >= (int) $entries[4]['created_at'], 'restore: the ring is ordered newest first' );

	// Attachment revisions are not ours to restore.
	harness_reset();
	$r = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 704 ) );
	ok( 'bt_mcp_unsupported_post_type' === err_code( $r ), 'restore: an attachment revision is refused' );

	// Orphan revision.
	$orphan = harness_add_revision( 999, 'Orphan', 'Orphan body' );
	$r      = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => $orphan ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'restore: a revision whose parent post is gone is a 404' );
	ok( false !== strpos( $r->get_error_message(), 'no longer exists' ), 'restore: the message says the parent is gone' );

	// Gate 2.
	harness_reset();
	$GLOBALS['caps_denied'] = array( 'edit_post' );
	$r                     = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'restore: gate 2 refuses a post the caller cannot edit' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'restore: a refused restore takes no snapshot' );
	$GLOBALS['caps_denied'] = array();
}

/* -------------------------------------------------------------- delete */

function test_delete() {
	harness_reset();

	$GLOBALS['caps_denied'] = array( 'delete_post' );
	$r                     = bt_mcp_handle_wp_delete_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'delete: edit_post alone is not enough; delete_post is required' );
	ok( null !== wp_get_post_revision( 701 ), 'delete: a refused delete leaves the revision in place' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'delete: a refused delete takes no snapshot' );
	$GLOBALS['caps_denied'] = array();

	$r = bt_mcp_handle_wp_delete_revision( array( 'revision_id' => 701 ) );
	ok( is_array( $r ) && true === $r['deleted'], 'delete: succeeds with delete_post', err_code( $r ) );
	ok( null === wp_get_post_revision( 701 ), 'delete: the revision row is gone' );
	ok( 2 === $r['remaining'], 'delete: the remaining count is reported' );
	ok( false !== strpos( $r['note'], 'map_meta_cap' ), 'delete: the response discloses the core capability refusal it bypasses' );

	$entries = opt_entries( 42 );
	ok( 1 === count( $entries ) && 'wp_delete_revision' === $entries[0]['op'], 'delete: the deleted revision was snapshotted first' );
	ok( 'Body v2' === $entries[0]['state']['content'], 'delete: the snapshot holds the deleted body' );

	$get = bt_mcp_handle_wp_history_get( array( 'post_id' => 42, 'token' => $r['undo']['token'] ) );
	ok( is_array( $get ) && 'Body v2' === $get['content'], 'delete: the deleted body is recoverable through wp_history_get' );
	ok( 'Body v2' === $get['content'] && 7 === $get['content_length'], 'delete: the recovered body reports its length' );

	// Oversize body: metadata only, and the response says so.
	harness_reset();
	$big = harness_add_revision( 42, 'Big', str_repeat( 'x', BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES + 10 ) );
	$r   = bt_mcp_handle_wp_delete_revision( array( 'revision_id' => $big ) );
	ok( false === $r['undo']['content_stored'], 'delete: a body over the snapshot cap is reported as not stored' );
	ok( false !== strpos( $r['note'], 'not recoverable' ), 'delete: the note says an oversize body is not recoverable' );
	$entries = opt_entries( 42 );
	ok( '' === $entries[0]['state']['content'], 'delete: an oversize body is not truncated into the snapshot' );

	// Core delete failure discards the snapshot.
	harness_reset();
	$GLOBALS['delete_result'] = 'false';
	$r                        = bt_mcp_handle_wp_delete_revision( array( 'revision_id' => 701 ) );
	ok( 'bt_mcp_delete_failed' === err_code( $r ), 'delete: a core failure is reported' );
	ok( ! get_option( 'bt_mcp_undo_post_42' ), 'delete: the snapshot is discarded when the delete fails' );
	$GLOBALS['delete_result'] = null;
}

/* --------------------------------------------------------- history list */

function test_history_list() {
	harness_reset();
	bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42 ) );
	ok( 4 === $r['total_revisions'], 'history: total_revisions counts the three revisions plus the one the restore saved' );
	ok( 5 === $r['total'], 'history: total merges revisions and snapshots' );
	ok( 'pre_change_snapshot' === $r['history'][0]['kind'], 'history: the newest entry is the pre-change snapshot' );
	ok( bt_mcp_revisions_is_token( $r['history'][0]['token'] ), 'history: a snapshot entry carries its token' );
	ok( ! isset( $r['history'][0]['content'] ), 'history: the list never returns a body' );
	ok( 'revision' === $r['history'][1]['kind'], 'history: revisions follow the snapshot' );
	ok( isset( $r['history'][1]['content_length'] ), 'history: revision entries carry content_length' );

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42, 'include_snapshots' => false ) );
	ok( 4 === $r['total'] && false === $r['snapshots_included'], 'history: include_snapshots false drops snapshots' );

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42, 'limit' => 2, 'offset' => 1 ) );
	ok( 2 === $r['count'] && 1 === $r['offset'], 'history: limit and offset page the merged list' );

	$GLOBALS['user_id'] = 2;
	$r2                 = bt_mcp_handle_wp_history_list( array( 'post_id' => 42 ) );
	ok( 4 === $r2['total'], 'history: another user does not see my snapshots' );
	$GLOBALS['user_id'] = 1;

	$row                              = get_option( 'bt_mcp_undo_post_42' );
	$row['entries'][0]['expires_at']  = time() - 10;
	update_option( 'bt_mcp_undo_post_42', $row );
	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 42 ) );
	ok( 4 === $r['total'], 'history: an expired snapshot is not listed' );
	ok( false === get_option( 'bt_mcp_undo_post_42' ), 'history: the expired snapshot is pruned from the option' );

	$GLOBALS['caps_denied'] = array( 'edit_post' );
	$r                     = bt_mcp_handle_wp_history_list( array( 'post_id' => 42 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'history: edit_post is required to read a history' );
	$GLOBALS['caps_denied'] = array();

	$r = bt_mcp_handle_wp_history_list( array( 'post_id' => 999 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'history: an unknown post is a 404' );
}

/* --------------------------------------------------------- history diff */

function test_history_diff() {
	harness_reset();

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'to_revision_id' => 700 ) );
	ok( true === $r['identical'] && array() === $r['changed_fields'], 'diff: the same revision is identical' );
	ok( false === $r['fields']['content']['changed'], 'diff: an unchanged field reports changed false' );
	ok( array() === $r['fields']['content']['removed'], 'diff: an unchanged field has no preview' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'to_revision_id' => 702 ) );
	ok( array( 'title', 'content', 'excerpt' ) === $r['changed_fields'], 'diff: every differing field is listed' );
	$c = $r['fields']['content'];
	ok( true === $c['changed'] && 1 === $c['lines_removed'] && 1 === $c['lines_added'], 'diff: one line replaced on each side' );
	ok( array( 'Body v1' ) === $c['removed'] && array( 'Body v3' ) === $c['added'], 'diff: the preview holds the changed lines' );
	ok( 7 === $c['from_length'] && 7 === $c['to_length'], 'diff: lengths are reported per side' );
	ok( 0 === $c['common_prefix_lines'] && 0 === $c['common_suffix_lines'], 'diff: the whole single line is the changed region' );
	ok( false === $r['against_live'], 'diff: revision-to-revision is not a live comparison' );

	// Multi-line bodies: prefix/suffix trimming and line counts.
	$multi_a = harness_add_revision( 42, 'Multi', "one\ntwo\nthree\nfour\nend" );
	$multi_b = harness_add_revision( 42, 'Multi', "one\ntwo\nTHREE\nfour\nend" );
	$r       = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => $multi_a, 'to_revision_id' => $multi_b, 'fields' => array( 'content' ) ) );
	$c       = $r['fields']['content'];
	ok( 2 === $c['common_prefix_lines'], 'diff: the common prefix is trimmed' );
	ok( 2 === $c['common_suffix_lines'], 'diff: the common suffix is trimmed' );
	ok( 1 === $c['lines_removed'] && 1 === $c['lines_added'], 'diff: only the changed middle is counted' );
	ok( array( 'three' ) === $c['removed'] && array( 'THREE' ) === $c['added'], 'diff: the preview is the changed middle only' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 702 ) );
	ok( true === $r['against_live'] && 'live' === $r['to'], 'diff: omitting to_revision_id compares with the live post' );
	ok( in_array( 'content', $r['changed_fields'], true ), 'diff: the live comparison sees the live body' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'to_revision_id' => 702, 'fields' => array( 'title' ) ) );
	ok( array( 'title' ) === array_keys( $r['fields'] ), 'diff: a fields subset limits the comparison' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700, 'to_revision_id' => 703 ) );
	ok( 'bt_mcp_revision_mismatch' === err_code( $r ) && 400 === err_status( $r ), 'diff: revisions of different posts are a 400, not a 403' );

	$r = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 42 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'diff: a post id is not a revision' );

	harness_reset();
	$big = harness_add_revision( 42, 'Big', str_repeat( 'a', BT_MCP_REVISIONS_MAX_DIFF_BYTES + 1 ) );
	$r   = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => $big, 'to_revision_id' => 700 ) );
	ok( 'bt_mcp_too_large' === err_code( $r ) && 413 === err_status( $r ), 'diff: bodies over the size cap are refused' );
	ok( false !== strpos( $r->get_error_message(), 'wp_get_revision' ), 'diff: the refusal points at the narrower tool' );

	$GLOBALS['caps_denied'] = array( 'edit_post' );
	$r                     = bt_mcp_handle_wp_history_diff( array( 'from_revision_id' => 700 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'diff: edit_post is required' );
	$GLOBALS['caps_denied'] = array();
}

/* -------------------------------------------------------- history apply */

function test_history_apply() {
	harness_reset();

	$r = bt_mcp_handle_wp_history_apply( array( 'revision_id' => 701 ) );
	ok( is_array( $r ) && true === $r['applied'], 'apply: the revision path applies', err_code( $r ) );
	ok( 'revision' === $r['source'], 'apply: the source is the revision timeline' );
	ok( 'Body v2' === get_post( 42 )->post_content, 'apply: the live body is the revision body' );
	$entries = opt_entries( 42 );
	ok( 1 === count( $entries ) && 'wp_history_apply' === $entries[0]['op'], 'apply: one snapshot, tagged with this tool' );

	// Undo it through the snapshot token.
	$token = $r['undo']['token'];
	$r2    = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $token ) );
	ok( is_array( $r2 ) && 'snapshot' === $r2['source'], 'apply: the token path applies a stored snapshot', err_code( $r2 ) );
	ok( 'Live body' === get_post( 42 )->post_content, 'apply: the snapshot body is written back' );
	ok( true === $r2['changed'] && in_array( 'content', $r2['fields_applied'], true ), 'apply: changed fields are reported' );
	ok( true === $r2['consumed'], 'apply: the applied token is marked consumed' );
	ok( 2 === count( opt_entries( 42 ) ), 'apply: the undo of an undo was snapshotted too' );

	$r3 = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $token ) );
	ok( 'bt_mcp_not_found' === err_code( $r3 ), 'apply: a consumed token cannot be replayed' );
	$r4 = bt_mcp_handle_wp_history_get( array( 'post_id' => 42, 'token' => $token ) );
	ok( 'bt_mcp_not_found' === err_code( $r4 ), 'apply: a consumed token is not readable either' );

	// Token binding.
	harness_reset();
	$rest = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	$tok  = $rest['undo']['token'];
	$r    = bt_mcp_handle_wp_history_apply( array( 'post_id' => 43, 'token' => $tok ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'apply: a token is bound to its post' );
	$GLOBALS['user_id'] = 2;
	$r                  = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $tok ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'apply: a token is bound to its owner' );
	$GLOBALS['user_id'] = 1;

	// Applying an identical state reports changed false.
	$r = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	ok( false === $r['changed'], 'apply: a second identical restore reports changed false' );
	$r = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $r['undo']['token'] ) );
	ok( false === $r['changed'] && array() === $r['fields_applied'], 'apply: applying an identical state writes nothing new' );

	// Core write failure.
	harness_reset();
	$rest = bt_mcp_handle_wp_restore_revision( array( 'revision_id' => 701 ) );
	$tok  = $rest['undo']['token'];
	$GLOBALS['update_result'] = 'error';
	$r                        = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $tok ) );
	ok( 'bt_mcp_apply_failed' === err_code( $r ) && 500 === err_status( $r ), 'apply: a core write error is reported' );
	ok( 'Body v2' === get_post( 42 )->post_content, 'apply: nothing is written on a core write error' );
	ok( 1 === count( opt_entries( 42 ) ), 'apply: the failed apply discards its own snapshot' );
	$GLOBALS['update_result'] = null;

	// Metadata-only snapshot cannot be applied.
	harness_reset();
	$big = harness_add_revision( 42, 'Big', str_repeat( 'y', BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES + 5 ) );
	$del = bt_mcp_handle_wp_delete_revision( array( 'revision_id' => $big ) );
	$r   = bt_mcp_handle_wp_history_apply( array( 'post_id' => 42, 'token' => $del['undo']['token'] ) );
	ok( 'bt_mcp_snapshot_incomplete' === err_code( $r ) && 409 === err_status( $r ), 'apply: a metadata-only snapshot cannot be applied' );
}
