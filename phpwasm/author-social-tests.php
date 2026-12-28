<?php
/**
 * Author social upddater: functional tests under php-wasm 8.3.
 *
 * Tools under test: wp_get_author_social / wp_update_author_social (175, 176).
 *
 * Real sources: catalog, capabilities, audit, registry, undo, queue,
 * bt-mcp-args.php, class-bt-mcp-handlers-rankmath-globals.php (the shared
 * host -> network map) and class-bt-mcp-handlers-author-social.php.
 * Stubs: b9-stubs.php (users, user meta, caps) + rankmath-globals-stubs.php
 * (wp_parse_url). No new stub file: the fixture layer these tools need is
 * already the one the users/globals harnesses use, and a second copy would
 * drift.
 *
 * D4: Rank Math prefixes https://twitter.com/ onto the stored author meta
 * (class-author.php:73), so the stored value must be the bare handle.
 * Storage key for extra URLs is additional_profile_urls, space-separated,
 * which is what Rank Math's own admin save path writes
 * (class-admin.php:81-82); additional_profiles is accepted as an alias.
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

/* ------------------------------------------------------------------ */
/* T3.1 — normalization                                                */
/* ------------------------------------------------------------------ */

function test_as_normalize() {
	bt_mcp_rankmath_test_reset();

	$good = array(
		'https://x.com/bmtrnavsky'                              => 'bmtrnavsky',
		'https://twitter.com/bmtrnavsky'                        => 'bmtrnavsky',
		'https://www.x.com/bmtrnavsky'                          => 'bmtrnavsky',
		'https://m.twitter.com/bmtrnavsky'                      => 'bmtrnavsky',
		'https://x.com/bmtrnavsky/'                             => 'bmtrnavsky',
		'https://x.com/bmtrnavsky?lang=en'                      => 'bmtrnavsky',
		'@bmtrnavsky'                                           => 'bmtrnavsky',
		'  bmtrnavsky  '                                        => 'bmtrnavsky',
		'bmtrnavsky'                                            => 'bmtrnavsky',
		'BMTRNAVSKY'                                            => 'BMTRNAVSKY',
		'https://twitter.com/https://x.com/bmtrnavsky'           => 'bmtrnavsky',
	);
	foreach ( $good as $raw => $want ) {
		$got = bt_mcp_author_social_validate( 'twitter', $raw );
		if ( is_wp_error( $got ) ) {
			ok( false, 'twitter ' . var_export( $raw, true ) . ' refused: ' . $got->get_error_code() );
			continue;
		}
		eq( $got, $want, 'twitter ' . var_export( $raw, true ) . ' normalizes' );
	}

	eq( bt_mcp_author_social_validate( 'twitter', '' ), '', 'twitter empty clears the value' );

	$bad = array( 'bad handle!', '@', 'https://example.com/bmtrnavsky', 'https://xx.com/bmtrnavsky', 'https://x.com.evil.test/bmtrnavsky', 'bmtrnavsky1234567890', array( 'x' ) );
	foreach ( $bad as $raw ) {
		code( bt_mcp_author_social_validate( 'twitter', $raw ), 'bt_mcp_bad_value', 'twitter ' . var_export( $raw, true ) . ' is refused' );
	}

	// facebook: http(s) URL only, empty clears.
	eq( bt_mcp_author_social_validate( 'facebook', 'https://www.facebook.com/brad' ), 'https://www.facebook.com/brad', 'facebook URL is kept' );
	eq( bt_mcp_author_social_validate( 'facebook', '' ), '', 'facebook empty clears' );
	eq( bt_mcp_author_social_validate( 'facebook', null ), null, 'facebook null unsets' );
	foreach ( array( 'bradtrnavsky', 'facebook.com/brad', 'ftp://facebook.com/brad', 'https://example.com/brad' ) as $raw ) {
		code( bt_mcp_author_social_validate( 'facebook', $raw ), 'bt_mcp_bad_value', 'facebook ' . var_export( $raw, true ) . ' is refused' );
	}

	// additional_profile_urls: network-mapped URLs, space-joined (Rank Math shape).
	eq(
		bt_mcp_author_social_validate( 'additional_profile_urls', array( 'https://www.instagram.com/brad', 'https://youtube.com/@brad', 'https://www.instagram.com/brad' ) ),
		'https://www.instagram.com/brad https://youtube.com/@brad',
		'profiles are network-checked, deduped and space-joined'
	);
	eq( bt_mcp_author_social_validate( 'additional_profile_urls', "https://linkedin.com/in/brad\nhttps://github.com/brad" ), 'https://linkedin.com/in/brad https://github.com/brad', 'newline input is accepted and re-joined with spaces' );
	eq( bt_mcp_author_social_validate( 'additional_profile_urls', '' ), '', 'empty profile list clears' );
	foreach ( array( 'https://example.com/brad', array( array( 'network' => 'myspace', 'url' => 'https://example.com/brad' ) ) ) as $raw ) {
		code( bt_mcp_author_social_validate( 'additional_profile_urls', $raw ), 'bt_mcp_bad_value', 'profiles ' . var_export( $raw, true ) . ' is refused' );
	}

	eq( bt_mcp_author_social_meta_key( 'additional_profiles' ), 'additional_profile_urls', 'additional_profiles aliases the stored key' );
	eq( bt_mcp_author_social_meta_key( 'twitter' ), 'twitter', 'twitter key passes through' );
	eq( bt_mcp_author_social_meta_key( 'description' ), '', 'description is not an allowlisted key' );
}

/* ------------------------------------------------------------------ */
/* T3.3 — catalog rows                                                 */
/* ------------------------------------------------------------------ */

function test_as_catalog() {
	bt_mcp_rankmath_test_reset();
	$catalog = bt_mcp_get_tool_catalog();

	ok( isset( $catalog['wp_get_author_social'] ), 'wp_get_author_social is catalogued' );
	ok( isset( $catalog['wp_update_author_social'] ), 'wp_update_author_social is catalogued' );
	eq( count( $catalog ), 178, 'catalog is 178 tools' );

	$get = isset( $catalog['wp_get_author_social'] ) ? $catalog['wp_get_author_social'] : array();
	eq( isset( $get['domain'] ) ? $get['domain'] : '', 'users', 'get lives in the users domain' );
	eq( isset( $get['cap'] ) ? $get['cap'] : '', 'edit_users', 'get requires edit_users' );
	eq( ! empty( $get['writes'] ), false, 'get is not a write' );

	$set = isset( $catalog['wp_update_author_social'] ) ? $catalog['wp_update_author_social'] : array();
	ok( ! empty( $set['dangerous'] ), 'update is flagged dangerous' );
	ok( ! empty( $set['writes'] ), 'update is flagged as a write' );
	ok( ! empty( $set['dry_run_default'] ), 'update is dry-run by default' );
	ok( empty( $set['requires_interaction'] ), 'update is no longer requires_interaction (rule A3 instead)' );
	eq( isset( $set['capture'] ) ? $set['capture'] : '', 'bt_mcp_capture_author_social', 'update declares its capture function' );
}

/* ------------------------------------------------------------------ */
/* T3.2 — read path                                                    */
/* ------------------------------------------------------------------ */

function test_as_read() {
	bt_mcp_rankmath_test_reset();
	$GLOBALS['user_meta'][1]['twitter']                 = array( 'https://x.com/bmtrnavsky' );
	$GLOBALS['user_meta'][1]['facebook']                = array( 'https://www.facebook.com/brad' );
	$GLOBALS['user_meta'][1]['additional_profile_urls'] = array( 'https://www.instagram.com/brad https://youtube.com/@brad' );

	$r = bt_mcp_handle_wp_get_author_social( array( 'user_id' => 1 ) );
	noerr( $r, 'read returns' );
	eq( $r['user_id'], 1, 'read echoes user_id' );
	eq( $r['user_login'], 'brad', 'read includes the login' );
	eq( $r['stored']['twitter'], 'https://x.com/bmtrnavsky', 'stored twitter is the raw value' );
	eq( $r['social']['twitter'], 'bmtrnavsky', 'normalized handle is derived' );
	eq( count( $r['profiles'] ), 2, 'two extra profiles are parsed' );
	eq( $r['profiles'][0]['network'], 'instagram', 'first profile network' );
	eq( $r['profiles'][1]['network'], 'youtube', 'second profile network' );

	// Alias read by id, limited fields.
	$r2 = bt_mcp_handle_wp_get_author_social( array( 'id' => 1, 'fields' => array( 'twitter' ) ) );
	noerr( $r2, 'read by id with fields returns' );
	eq( array_keys( $r2['stored'] ), array( 'twitter' ), 'fields limits the read' );
	code( bt_mcp_handle_wp_get_author_social( array( 'user_id' => 1, 'fields' => array( 'user_email' ) ) ), 'bt_mcp_unknown_field', 'unknown read field is refused' );

	// Absent keys read as empty, not null.
	$r3 = bt_mcp_handle_wp_get_author_social( array( 'user_id' => 2, 'fields' => array( 'facebook' ) ) );
	noerr( $r3, 'read of an account with no social meta returns' );
	eq( $r3['stored']['facebook'], '', 'absent key reads as empty string' );
	eq( $r3['exists']['facebook'], false, 'absent key is reported as absent' );
}

/* ------------------------------------------------------------------ */
/* T3.2 — dry run, apply, no-op                                        */
/* ------------------------------------------------------------------ */

function test_as_dry_run_apply() {
	bt_mcp_rankmath_test_reset();
	$GLOBALS['user_meta'][1]['twitter'] = array( 'https://x.com/bmtrnavsky' );

	$dry = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => 'https://x.com/bmtrnavsky' ) );
	noerr( $dry, 'dry run returns' );
	eq( $dry['dry_run'], true, 'no dry_run argument means a dry run' );
	eq( $dry['changed'], false, 'dry run reports no change' );
	eq( $dry['changes']['twitter']['to'], 'bmtrnavsky', 'dry run shows the normalized target' );
	eq( $GLOBALS['user_meta'][1]['twitter'][0], 'https://x.com/bmtrnavsky', 'dry run writes nothing' );

	$apply = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'values' => array( 'twitter' => '@bmtrnavsky' ), 'dry_run' => false ) );
	noerr( $apply, 'apply returns' );
	eq( $apply['dry_run'], false, 'apply reports dry_run false' );
	eq( $apply['changed'], true, 'apply reports the change' );
	eq( $apply['verified'], true, 'apply is verified by read-back' );
	eq( $apply['saved']['twitter'], 'bmtrnavsky', 'apply stores the bare handle' );
	eq( $GLOBALS['user_meta'][1]['twitter'][0], 'bmtrnavsky', 'the meta row holds the handle' );

	$noop = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => 'bmtrnavsky', 'dry_run' => false ) );
	noerr( $noop, 'no-op returns' );
	eq( $noop['changed'], false, 'an identical value reports no change' );

	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => 'a', 'values' => array( 'twitter' => 'b' ) ) ), 'bt_mcp_conflicting_args', 'the same key twice is refused' );
}

/* ------------------------------------------------------------------ */
/* T3.4 — null delete and undo capture                                 */
/* ------------------------------------------------------------------ */

function test_as_delete_and_restore() {
	bt_mcp_rankmath_test_reset();
	$GLOBALS['user_meta'][1]['twitter'] = array( 'https://x.com/bmtrnavsky' );

	$del = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => null, 'dry_run' => false ) );
	noerr( $del, 'null delete returns' );
	eq( metadata_exists( 'user', 1, 'twitter' ), false, 'null deletes the meta row' );
	eq( get_user_meta( 1, 'twitter', true ), '', 'deleted key reads as empty' );

	// Capture before an apply, then replay the hint.
	bt_mcp_rankmath_test_reset();
	$GLOBALS['user_meta'][1]['twitter'] = array( 'https://x.com/bmtrnavsky' );

	$cap = BT_MCP_Undo::capture( 'wp_update_author_social', array( 'user_id' => 1, 'twitter' => '@newname' ) );
	noerr( $cap, 'capture returns' );
	eq( $cap['hint']['tool'], 'wp_update_author_social', 'hint names the updater' );
	eq( $cap['hint']['args']['user_id'], 1, 'hint carries the user' );
	eq( $cap['hint']['args']['values']['twitter'], 'https://x.com/bmtrnavsky', 'hint carries the previous value' );
	eq( $cap['hint']['args']['dry_run'], false, 'hint applies without a dry run' );
	eq( $cap['state']['meta']['twitter']['exists'], true, 'state records that the key existed' );

	$apply = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => '@newname', 'dry_run' => false ) );
	noerr( $apply, 'apply before restore returns' );
	eq( get_user_meta( 1, 'twitter', true ), 'newname', 'apply wrote the new handle' );

	// The capture stores the raw previous value, but every write goes through
	// validation: the restore puts the field back in the shape Rank Math
	// expects (the handle), never the broken URL. The rendered sameAs is
	// therefore unchanged by the undo, and a follow-up dry run reports no diff.
	$restore = bt_mcp_handle_wp_update_author_social( $cap['hint']['args'] );
	noerr( $restore, 'hint args restore' );
	eq( get_user_meta( 1, 'twitter', true ), 'bmtrnavsky', 'hint restores the previous value in the normalized shape' );
	$undo_dry = bt_mcp_handle_wp_update_author_social( $cap['hint']['args'] );
	noerr( $undo_dry, 'replayed hint is idempotent' );
	eq( $undo_dry['changed'], false, 'a replayed hint has nothing left to change' );

	// A key that did not exist before the write is deleted by the restore.
	bt_mcp_rankmath_test_reset();
	$cap2 = BT_MCP_Undo::capture( 'wp_update_author_social', array( 'user_id' => 2, 'facebook' => 'https://facebook.com/x' ) );
	noerr( $cap2, 'capture of an absent key returns' );
	eq( $cap2['state']['meta']['facebook']['exists'], false, 'absent key is recorded as absent' );
	eq( $cap2['hint']['args']['values']['facebook'], null, 'absent key hints null' );

	$w = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 2, 'facebook' => 'https://facebook.com/x', 'dry_run' => false ) );
	noerr( $w, 'write of a new key returns' );
	eq( get_user_meta( 2, 'facebook', true ), 'https://facebook.com/x', 'new key is stored' );

	$back = bt_mcp_handle_wp_update_author_social( $cap2['hint']['args'] );
	noerr( $back, 'restore of an absent key returns' );
	eq( metadata_exists( 'user', 2, 'facebook' ), false, 'restore deletes the key that did not exist' );
}

/* ------------------------------------------------------------------ */
/* T3.2 — guards                                                       */
/* ------------------------------------------------------------------ */

function test_as_guard_errors() {
	bt_mcp_rankmath_test_reset();

	code( bt_mcp_handle_wp_get_author_social( array() ), 'bt_mcp_bad_args', 'read without a user_id is refused' );
	code( bt_mcp_handle_wp_get_author_social( array( 'user_id' => 999 ) ), 'bt_mcp_not_found', 'read of a missing user 404s' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 999, 'twitter' => 'brad' ) ), 'bt_mcp_not_found', 'update of a missing user 404s' );
	code( bt_mcp_handle_wp_update_author_social( array( 'twitter' => 'brad' ) ), 'bt_mcp_bad_args', 'update without a user_id is refused' );

	$GLOBALS['caps']['edit_users'] = false;
	code( bt_mcp_handle_wp_get_author_social( array( 'user_id' => 2 ) ), 'bt_mcp_forbidden', 'read without edit_user is 403' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 2, 'twitter' => 'brad', 'dry_run' => false ) ), 'bt_mcp_forbidden', 'write without edit_user is 403' );
	eq( get_user_meta( 2, 'twitter', true ), '', 'the refused write stored nothing' );
	$GLOBALS['caps']['edit_users'] = true;

	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'nope' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown top-level argument is refused' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1 ) ), 'bt_mcp_nothing_to_update', 'an empty update is refused' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'values' => array( 'description' => 'x' ) ) ), 'bt_mcp_unknown_field', 'description is not writable here' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'values' => array( 'wp_capabilities' => array( 'administrator' => true ) ) ) ), 'bt_mcp_unknown_field', 'wp_capabilities is not writable here' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => 'bad handle!' ) ), 'bt_mcp_bad_value', 'a bad handle is refused' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'facebook' => 'not-a-url' ) ), 'bt_mcp_bad_value', 'a non-URL facebook value is refused' );

	// A refused value writes nothing, even with dry_run false.
	$GLOBALS['user_meta'][1]['twitter'] = array( 'https://x.com/bmtrnavsky' );
	code( bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => 'bad handle!', 'dry_run' => false ) ), 'bt_mcp_bad_value', 'a bad handle is refused on apply' );
	eq( get_user_meta( 1, 'twitter', true ), 'https://x.com/bmtrnavsky', 'the refused apply left the stored value alone' );

	// additional_profiles (alias) writes the key Rank Math reads.
	$alias = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'additional_profiles' => array( 'https://instagram.com/brad' ), 'dry_run' => false ) );
	noerr( $alias, 'alias write returns' );
	eq( get_user_meta( 1, 'additional_profile_urls', true ), 'https://instagram.com/brad', 'alias writes additional_profile_urls' );
	eq( metadata_exists( 'user', 1, 'additional_profiles' ), false, 'alias never creates a phantom key' );
}

/* ------------------------------------------------------------------ */
/* T3.2 — read-back mismatch restores                                  */
/* ------------------------------------------------------------------ */

function test_as_mismatch() {
	bt_mcp_rankmath_test_reset();
	$GLOBALS['user_meta'][1]['twitter'] = array( 'https://x.com/bmtrnavsky' );
	$GLOBALS['mangle_meta']['twitter']  = 'junk';

	$r = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 1, 'twitter' => '@newmark', 'dry_run' => false ) );
	code( $r, 'bt_mcp_write_mismatch', 'a read-back mismatch fails' );
	eq( get_user_meta( 1, 'twitter', true ), 'https://x.com/bmtrnavsky', 'the previous value is restored' );

	// A key that did not exist: the restore must delete, not store ''.
	bt_mcp_rankmath_test_reset();
	$GLOBALS['mangle_meta']['facebook'] = 'junk';
	$r2 = bt_mcp_handle_wp_update_author_social( array( 'user_id' => 2, 'facebook' => 'https://facebook.com/x', 'dry_run' => false ) );
	code( $r2, 'bt_mcp_write_mismatch', 'a mismatch on a new key fails' );
	eq( metadata_exists( 'user', 2, 'facebook' ), false, 'the restore removed the key that was absent before' );
}
