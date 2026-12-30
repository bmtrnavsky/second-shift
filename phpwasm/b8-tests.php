<?php
/**
 * B8 functional tests: pages, comments (CRUD + moderation + bulk), reusable
 * blocks and the block/pattern registries, custom post types, the REST
 * handlers, and the surgical-edit protocol (replace + block ops, including the
 * rollback path).
 *
 * Runs against the real handler sources under php-wasm; the stubs model core
 * behaviour, not WordPress itself. Every group resets the fixture state first.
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
	return ok( $actual === $expected, $label . ' (got ' . var_export( $actual, true ) . ')' );
}

function err( $result, $label ) {
	return ok( is_wp_error( $result ), $label . ' (got ' . var_export( $result, true ) . ')' );
}

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		ok( false, $label . ' expected WP_Error ' . $expected );
		return false;
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function seed_post( $fields = array() ) {
	$id  = ++$GLOBALS['next_post_id'];
	$row = bt_mcp_test_post_row( $fields );
	$row['ID'] = $id;
	if ( '' === $row['post_name'] && '' !== $row['post_title'] ) {
		$row['post_name'] = sanitize_title( $row['post_title'] );
	}
	$GLOBALS['posts'][ $id ] = $row;
	return $id;
}

function seed_page( $fields = array() ) {
	return seed_post( array_merge( array( 'post_type' => 'page', 'post_status' => 'publish' ), $fields ) );
}

function seed_block( $fields = array() ) {
	return seed_post( array_merge( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Reusable' ), $fields ) );
}

function seed_comment( $fields = array() ) {
	$id  = ++$GLOBALS['next_comment_id'];
	$row = bt_mcp_test_comment_row( $fields );
	$row['comment_ID'] = $id;
	$GLOBALS['comments'][ $id ] = $row;
	return $id;
}

function count_gate( $tool ) {
	return in_array( $tool, $GLOBALS['gate_calls'], true );
}

/* ------------------------------------------------------------------ */
/* Surgical-edit protocol helpers                                      */
/* ------------------------------------------------------------------ */

function test_precise_flags() {
	bt_mcp_test_reset();
	eq( bt_mcp_precise_flag( array(), array( 'dry_run' ), true ), true, 'flag default' );
	eq( bt_mcp_precise_flag( array( 'dry_run' => false ), array( 'dry_run' ), true ), false, 'flag bool false' );
	eq( bt_mcp_precise_flag( array( 'dry_run' => 'false' ), array( 'dry_run' ), true ), false, 'flag string false' );
	eq( bt_mcp_precise_flag( array( 'dry_run' => '0' ), array( 'dry_run' ), true ), false, 'flag string zero' );
	eq( bt_mcp_precise_flag( array( 'dry_run' => 1 ), array( 'dry_run' ), false ), true, 'flag int one' );
	eq( bt_mcp_precise_flag( array( 'dry_run' => 'yes' ), array( 'dry_run' ), false ), true, 'flag yes' );
	eq( bt_mcp_precise_flag( array( 'other' => true ), array( 'dry_run' ), false ), false, 'flag absent' );

	eq( bt_mcp_precise_is_dry_run( array() ), true, 'dry run defaults to true' );
	eq( bt_mcp_precise_is_dry_run( array( 'dry_run' => false ) ), false, 'dry_run false writes' );
	eq( bt_mcp_precise_is_dry_run( array( 'apply' => true ) ), false, 'apply true writes' );
	eq( bt_mcp_precise_is_dry_run( array( 'apply' => false ) ), true, 'apply false stays dry' );
	eq( bt_mcp_precise_is_dry_run( array( 'preview' => false ) ), false, 'preview false writes' );
}

function test_precise_expected() {
	bt_mcp_test_reset();
	eq( bt_mcp_precise_expected( array() ), null, 'expected absent' );
	eq( bt_mcp_precise_expected( array( 'expected_matches' => '3' ) ), 3, 'expected string int' );
	eq( bt_mcp_precise_expected( array( 'expected_match_count' => 0 ) ), 0, 'expected alias' );
	eq( bt_mcp_precise_expected( array( 'expected_replacements' => 2 ) ), 2, 'expected third alias' );
	code( bt_mcp_precise_expected( array( 'expected_matches' => 'many' ) ), 'bt_mcp_bad_expected', 'expected rejects text' );
	code( bt_mcp_precise_expected( array( 'expected_matches' => -1 ) ), 'bt_mcp_bad_expected', 'expected rejects negative' );
	code( bt_mcp_precise_expected( array( 'expected_matches' => 1.5 ) ), 'bt_mcp_bad_expected', 'expected rejects float' );
	code( bt_mcp_precise_expected( array( 'expected_matches' => 999999 ) ), 'bt_mcp_bad_expected', 'expected rejects over cap' );

	eq( bt_mcp_precise_pattern( 'abc', false ), '', 'literal has no pattern' );
	eq( bt_mcp_precise_pattern( 'a.c', true ), '/a.c/u', 'regex body is wrapped' );
	code( bt_mcp_precise_pattern( '(a+)+', true ), 'bt_mcp_bad_pattern', 'nested quantifier refused' );
	code( bt_mcp_precise_pattern( 'a(', true ), 'bt_mcp_bad_pattern', 'invalid regex refused' );
}

function test_precise_count() {
	bt_mcp_test_reset();
	eq( bt_mcp_precise_count( 'one two one', 'one', '' ), 2, 'literal count' );
	eq( bt_mcp_precise_count( 'one two', 'three', '' ), 0, 'literal zero' );
	code( bt_mcp_precise_count( 'abc', '', '' ), 'bt_mcp_empty_search', 'empty search refused' );
	eq( bt_mcp_precise_count( 'a1 b2', '[0-9]', '/[0-9]/u' ), 2, 'regex count' );

	ok( true === bt_mcp_precise_assert( 2, 2, 'post_content' ), 'assert equal passes' );
	$mismatch = bt_mcp_precise_assert( 3, 2, 'post_content' );
	code( $mismatch, 'bt_mcp_match_mismatch', 'assert mismatch fails' );
	eq( $mismatch->get_error_data()['expected'], 3, 'mismatch carries expected' );
	eq( $mismatch->get_error_data()['found'], 2, 'mismatch carries found' );
	eq( $mismatch->get_error_data()['status'], 409, 'mismatch is 409' );

	ok( true === bt_mcp_precise_uniqueness( null, 1, 'post_content' ), 'unique single match passes' );
	ok( true === bt_mcp_precise_uniqueness( 4, 4, 'post_content' ), 'unique skips asserted multi' );
	code( bt_mcp_precise_uniqueness( null, 3, 'post_content' ), 'bt_mcp_ambiguous_match', 'multi match without assertion refused' );
}

function test_precise_backup_store() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'Original body' ) );

	$entry = bt_mcp_precise_backup( $post_id, array( 'post_content' => 'Original body' ), 'test', 'unit' );
	ok( is_array( $entry ) && 0 === strpos( $entry['token'], 'pe_' ), 'backup returns a token' );
	eq( $entry['bytes'], 13, 'backup records byte size' );
	eq( $entry['sha256']['post_content'], hash( 'sha256', 'Original body' ), 'backup records sha256' );
	eq( count( bt_mcp_precise_backups( $post_id ) ), 1, 'one live backup' );

	$second = bt_mcp_precise_backup( $post_id, array( 'post_content' => 'Second' ), 'test' );
	$list   = bt_mcp_precise_backups( $post_id );
	eq( $list[0]['token'], $second['token'], 'newest backup first' );

	for ( $i = 0; $i < 12; $i++ ) {
		bt_mcp_precise_backup( $post_id, array( 'post_content' => 'x' . $i ), 'test' );
	}
	eq( count( bt_mcp_precise_backups( $post_id ) ), BT_MCP_PRECISE_MAX_BACKUPS, 'backup list capped' );

	$found = bt_mcp_precise_backup_get( $post_id, $entry['token'] );
	ok( is_wp_error( $found ) && 'bt_mcp_backup_not_found' === $found->get_error_code(), 'old token pruned by cap' );
	$fresh = bt_mcp_precise_backup_get( $post_id, $second['token'] );
	ok( is_wp_error( $fresh ), 'second token also pruned after 14 backups' );

	code( bt_mcp_precise_backup_get( $post_id, 'pe_missing' ), 'bt_mcp_backup_not_found', 'unknown token 404' );

	$big = str_repeat( 'a', BT_MCP_PRECISE_MAX_BACKUP_BYTES + 1 );
	code( bt_mcp_precise_backup( $post_id, array( 'post_content' => $big ), 'test' ), 'bt_mcp_backup_too_large', 'oversize backup refused' );

	$GLOBALS['caps']['edit_post'] = false;
	$GLOBALS['caps']['delete_post'] = false;
	code( bt_mcp_precise_backup( $post_id, array( 'post_content' => 'x' ), 'test' ), 'bt_mcp_forbidden', 'backup needs a cap' );
}

function test_precise_verify_restore() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'Keep me', 'post_title' => 'Title' ) );

	$entry    = bt_mcp_precise_backup( $post_id, array( 'post_content' => 'Keep me' ), 'test' );
	$verified = bt_mcp_precise_verify( $post_id, array( 'post_content' => 'Keep me' ) );
	ok( $verified['ok'], 'verify matches' );
	eq( $verified['observed']['post_content'], 7, 'verify reports length' );

	$GLOBALS['posts'][ $post_id ]['post_content'] = 'Changed';
	$bad = bt_mcp_precise_verify( $post_id, array( 'post_content' => 'Keep me' ) );
	ok( ! $bad['ok'], 'verify detects drift' );
	eq( $bad['mismatched'], array( 'post_content' ), 'verify names the field' );

	$restored = bt_mcp_precise_restore( $post_id, $entry['token'] );
	ok( is_array( $restored ) || is_wp_error( $restored ), 'restore returns' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'Keep me', 'restore rewrites the field' );

	code( bt_mcp_precise_restore( $post_id, 'pe_nope' ), 'bt_mcp_backup_not_found', 'restore needs a live token' );
	$GLOBALS['caps']['edit_post'] = false;
	$GLOBALS['caps']['delete_post'] = false;
	code( bt_mcp_precise_restore( $post_id, $entry['token'] ), 'bt_mcp_forbidden', 'restore needs a cap' );
}

/* ------------------------------------------------------------------ */
/* wp_replace_in_post                                                  */
/* ------------------------------------------------------------------ */

function test_replace_args() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'alpha beta' ) );

	code( bt_mcp_handle_wp_replace_in_post( array( 'field' => 'post_content', 'search' => 'alpha', 'replace' => 'x' ) ), 'bt_mcp_missing_id', 'replace needs an id' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => 9999, 'field' => 'post_content', 'search' => 'a', 'replace' => 'b' ) ), 'bt_mcp_not_found', 'replace unknown post' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_author', 'search' => 'a', 'replace' => 'b' ) ), 'bt_mcp_bad_field', 'replace field allowlist' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_content', 'search' => '', 'replace' => 'b' ) ), 'bt_mcp_empty_search', 'replace empty search' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_content', 'search' => 'a' ) ), 'bt_mcp_missing_args', 'replace needs replace key' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_content', 'search' => 'a', 'replace' => 'b', 'max_replacements' => 0 ) ), 'bt_mcp_bad_max', 'replace max_replacements 0 refused' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_content', 'search' => str_repeat( 'a', 501 ), 'replace' => 'b' ) ), 'bt_mcp_pattern_too_long', 'replace pattern cap' );

	$GLOBALS['caps']['edit_post'] = false;
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_content', 'search' => 'a', 'replace' => 'b' ) ), 'bt_mcp_forbidden', 'replace needs edit_post' );
}

function test_replace_dry_run() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'alpha beta' ) );

	$dry = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'alpha', 'replace' => 'omega' ) );
	ok( is_array( $dry ), 'dry run returns an array' );
	eq( $dry['dry_run'], true, 'dry run flagged' );
	eq( $dry['applied'], false, 'dry run applies nothing' );
	eq( $dry['match_count'], 1, 'dry run counts matches' );
	eq( $dry['replacements_count'], 1, 'dry run counts replacements' );
	eq( $dry['would_change'], true, 'dry run says it would change' );
	eq( $dry['content_length_before'], 10, 'dry run reports length before' );
	eq( $dry['content_length_after'], 10, 'dry run reports length after (alpha and omega are the same length)' );
	ok( $dry['sha256_before'] !== $dry['sha256_after'], 'dry run hashes both sides' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'alpha beta', 'dry run left content alone' );
	eq( count( bt_mcp_precise_backups( $post_id ) ), 0, 'dry run made no backup' );

	$noop = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'nothing', 'replace' => 'x' ) );
	eq( $noop['match_count'], 0, 'zero matches counted' );
	eq( $noop['changed'], false, 'zero matches changed false' );
	eq( $noop['replacements_count'], 0, 'zero matches replaced 0' );
}

function test_replace_write() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'alpha beta', 'post_title' => 'Title' ) );

	$out = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'alpha', 'replace' => 'omega', 'dry_run' => false ) );
	ok( is_array( $out ), 'write returns an array' );
	eq( $out['applied'], true, 'write applied' );
	eq( $out['verified'], true, 'write verified' );
	eq( $out['changed'], true, 'write changed' );
	ok( 0 === strpos( (string) $out['backup_token'], 'pe_' ), 'write returns a backup token' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'omega beta', 'content rewritten' );
	eq( count( bt_mcp_precise_backups( $post_id ) ), 1, 'write stored one backup' );
	eq( bt_mcp_precise_backups( $post_id )[0]['fields']['post_content'], 'alpha beta', 'backup holds the old content' );
	eq( $out['saved_fields']['content_sha256'], hash( 'sha256', 'omega beta' ), 'saved_fields read back' );

	$excerpt = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_excerpt', 'search' => 'zzz', 'replace' => 'y' ) );
	eq( $excerpt['field'], 'post_excerpt', 'excerpt field accepted' );

	$title = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'field' => 'post_title', 'search' => 'Title', 'replace' => 'Renamed', 'dry_run' => false ) );
	eq( $GLOBALS['posts'][ $post_id ]['post_title'], 'Renamed', 'title replacement written' );
	eq( $title['verified'], true, 'title replacement verified' );
}

function test_replace_expected() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'red red blue' ) );

	$ambiguous = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'red', 'replace' => 'green' ) );
	code( $ambiguous, 'bt_mcp_ambiguous_match', 'two matches without assertion refused' );
	eq( $ambiguous->get_error_data()['found'], 2, 'ambiguity reports the count' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'red red blue', 'refused replace wrote nothing' );

	$wrong = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'red', 'replace' => 'green', 'expected_matches' => 3 ) );
	code( $wrong, 'bt_mcp_match_mismatch', 'wrong expected count refused' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'red red blue', 'mismatch wrote nothing' );

	$out = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'red', 'replace' => 'green', 'expected_matches' => 2, 'dry_run' => false ) );
	eq( $out['replacements_count'], 2, 'asserted multi replace ran twice' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'green green blue', 'both occurrences replaced' );

	$one = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'green', 'replace' => 'blue', 'expected_matches' => 2, 'max_replacements' => 1, 'dry_run' => false ) );
	eq( $one['match_count'], 2, 'max_replacements still reports all matches' );
	eq( $one['replacements_count'], 1, 'max_replacements caps the write' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'blue green blue', 'only the first match replaced' );
}

function test_replace_regex() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'v1 v22 v333' ) );

	$out = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'v[0-9]+', 'replace' => 'v', 'regex' => true, 'expected_matches' => 3, 'dry_run' => false ) );
	eq( $out['replacements_count'], 3, 'regex replaced every match' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'v v v', 'regex result written' );

	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => '(a+)+', 'replace' => 'b', 'regex' => true ) ), 'bt_mcp_bad_pattern', 'nested quantifier refused' );
	code( bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'v(', 'replace' => 'b', 'regex' => true ) ), 'bt_mcp_bad_pattern', 'invalid regex refused' );

	$regex = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => '(?i)V', 'replace' => 'w', 'regex' => true, 'expected_matches' => 3, 'dry_run' => false ) );
	ok( is_array( $regex ) || is_wp_error( $regex ), 'inline modifier handled' );
}

function test_replace_rollback() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'stable text' ) );

	$GLOBALS['mangle_fields'] = array( 'post_content' );
	$GLOBALS['mangle_once']   = true;
	$result = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'stable', 'replace' => 'unstable', 'dry_run' => false ) );
	code( $result, 'bt_mcp_write_mismatch', 'read-back mismatch surfaces' );
	ok( ! empty( $result->get_error_data()['rolled_back'] ), 'mismatch reports the rollback' );
	ok( 0 === strpos( (string) $result->get_error_data()['backup_token'], 'pe_' ), 'mismatch reports the token' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], 'stable text', 'rollback restored the original' );

	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'stable text' ) );
	$GLOBALS['mangle_fields'] = array( 'post_content' );
	$GLOBALS['mangle_once']   = true;
	$kept = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'stable', 'replace' => 'unstable', 'dry_run' => false, 'rollback_on_mismatch' => false ) );
	eq( $kept['applied'], true, 'opt-out still applies' );
	eq( $kept['verified'], false, 'opt-out reports verified false' );
	eq( $kept['mismatched'], array( 'post_content' ), 'opt-out names the field' );

	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => 'stable text' ) );
	$GLOBALS['update_fail'] = true;
	$failed = bt_mcp_handle_wp_replace_in_post( array( 'id' => $post_id, 'search' => 'stable', 'replace' => 'x', 'dry_run' => false ) );
	code( $failed, 'bt_mcp_replace_failed', 'core write error surfaces' );
	ok( false !== strpos( $failed->get_error_message(), 'Backup token' ), 'write error names the token' );
}

/* ------------------------------------------------------------------ */
/* wp_update_post_blocks (block ops)                                   */
/* ------------------------------------------------------------------ */

function test_blockops_args() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_content' => '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' ) );

	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id ) ), 'bt_mcp_missing_ops', 'block ops need ops' );
	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id, 'ops' => array() ) ), 'bt_mcp_missing_ops', 'empty ops refused' );
	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id, 'ops' => array( array( 'op' => 'explode', 'path' => '0' ) ) ) ), 'bt_mcp_bad_op', 'unknown op refused' );
	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id, 'ops' => array( array( 'op' => 'remove', 'path' => '9' ) ) ) ), 'bt_mcp_bad_op', 'out of range path refused' );
	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id, 'ops' => array( array( 'op' => 'replace', 'path' => '0', 'content' => '<!-- wp:core/nope --><p>x</p><!-- /wp:core/nope -->' ) ) ) ), 'bt_mcp_bad_op', 'unregistered block type refused' );

	$many = array();
	for ( $i = 0; $i < 51; $i++ ) {
		$many[] = array( 'op' => 'remove', 'path' => '0' );
	}
	code( bt_mcp_handle_wp_update_post_blocks( array( 'id' => $post_id, 'ops' => $many ) ), 'bt_mcp_too_many_ops', 'ops cap enforced' );
}

function test_blockops_dry() {
	bt_mcp_test_reset();
	$content = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';
	$post_id = seed_post( array( 'post_content' => $content ) );

	$dry = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'  => $post_id,
			'ops' => array(
				array( 'op' => 'remove', 'path' => '1' ),
			),
		)
	);
	ok( is_array( $dry ), 'block dry run returns an array' );
	eq( $dry['dry_run'], true, 'block dry run flagged' );
	eq( $dry['saved'], false, 'block dry run saves nothing' );
	eq( $dry['applied'], false, 'block dry run applies nothing' );
	eq( $dry['ops_applied'], 1, 'block dry run counts ops' );
	eq( $dry['block_count'], 1, 'block dry run counts the result blocks' );
	eq( $dry['would_change'], true, 'block dry run says it would change' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], $content, 'block dry run left content alone' );
	eq( count( bt_mcp_precise_backups( $post_id ) ), 0, 'block dry run made no backup' );
	eq( $dry['changes'][0]['block'], 'core/paragraph', 'block dry run names the block' );

	$unchanged = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'  => $post_id,
			'ops' => array(
				array( 'op' => 'set_attributes', 'path' => '0', 'attrs' => array( 'metadata' => array( 'name' => 'x' ) ) ),
			),
		)
	);
	ok( is_array( $unchanged ) && $unchanged['changes'][0]['set'] === array( 'metadata' ), 'metadata-only attribute change is allowed' );
}

function test_blockops_write() {
	bt_mcp_test_reset();
	$content = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->';
	$post_id = seed_post( array( 'post_content' => $content ) );

	$out = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'       => $post_id,
			'ops'      => array(
				array( 'op' => 'remove', 'path' => '1' ),
			),
			'dry_run'  => false,
		)
	);
	ok( is_array( $out ), 'block write returns an array' );
	eq( $out['saved'], true, 'block write saved' );
	eq( $out['applied'], true, 'block write applied' );
	eq( $out['verified'], true, 'block write verified' );
	eq( $out['block_count'], 1, 'block write counts blocks' );
	ok( 0 === strpos( (string) $out['backup_token'], 'pe_' ), 'block write returns a token' );
	eq( bt_mcp_precise_backups( $post_id )[0]['fields']['post_content'], $content, 'block backup holds the old tree' );
	ok( false === strpos( $GLOBALS['posts'][ $post_id ]['post_content'], 'Two' ), 'removed block is gone' );

	$insert = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'      => $post_id,
			'ops'     => array(
				array( 'op' => 'insert', 'at' => 'after', 'path' => '0', 'content' => '<!-- wp:paragraph --><p>Three</p><!-- /wp:paragraph -->' ),
			),
			'dry_run' => false,
		)
	);
	if ( is_wp_error( $insert ) ) {
		ok( false, 'insert block write (got WP_Error ' . $insert->get_error_code() . ': ' . $insert->get_error_message() . ')' );
	} else {
		eq( $insert['block_count'], 2, 'insert adds a block' );
	}
	ok( false !== strpos( $GLOBALS['posts'][ $post_id ]['post_content'], 'Three' ), 'inserted markup stored' );

	$count_ok = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'                   => $post_id,
			'ops'                  => array(
				array( 'op' => 'remove', 'path' => '0' ),
			),
			'expected_block_count' => 1,
			'dry_run'              => false,
		)
	);
	if ( is_wp_error( $count_ok ) ) {
		ok( false, 'expected_block_count matched (got WP_Error ' . $count_ok->get_error_code() . ': ' . $count_ok->get_error_message() . ')' );
	} else {
		eq( $count_ok['block_count'], 1, 'expected_block_count matched' );
	}

	$count_bad = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'                   => $post_id,
			'ops'                  => array(
				array( 'op' => 'remove', 'path' => '0' ),
			),
			'expected_block_count' => 5,
		)
	);
	code( $count_bad, 'bt_mcp_match_mismatch', 'expected_block_count mismatch refused' );
}

function test_blockops_rollback() {
	bt_mcp_test_reset();
	$content = '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->';
	$post_id = seed_post( array( 'post_content' => $content ) );

	$GLOBALS['mangle_fields'] = array( 'post_content' );
	$GLOBALS['mangle_once']   = true;
	$result = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'      => $post_id,
			'ops'     => array(
				array( 'op' => 'remove', 'path' => '0' ),
			),
			'dry_run' => false,
		)
	);
	code( $result, 'bt_mcp_write_mismatch', 'block read-back mismatch surfaces' );
	ok( ! empty( $result->get_error_data()['rolled_back'] ), 'block mismatch reports rollback' );
	eq( $GLOBALS['posts'][ $post_id ]['post_content'], $content, 'block rollback restored the tree' );
}

/* ------------------------------------------------------------------ */
/* Pages                                                               */
/* ------------------------------------------------------------------ */

function test_page_create() {
	bt_mcp_test_reset();

	code( bt_mcp_handle_wp_create_page( array() ), 'bt_mcp_empty_post', 'page needs a title' );
	ok( count_gate( 'wp_create_page' ), 'page create gate called' );

	$GLOBALS['gate_deny']['wp_create_page'] = true;
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X' ) ), 'bt_mcp_forbidden', 'page create gate denial' );
	unset( $GLOBALS['gate_deny']['wp_create_page'] );

	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'status' => 'trash' ) ), 'bt_mcp_bad_status', 'page cannot be created trashed' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'status' => 'nope' ) ), 'bt_mcp_bad_status', 'unknown page status refused' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'date' => '2026-01-02 09:00:00', 'date_gmt' => '2026-01-02 14:00:00' ) ), 'bt_mcp_date_conflict', 'page date conflict refused' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'status' => 'future' ) ), 'bt_mcp_missing_date', 'future page needs a date' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'date' => 'not-a-date' ) ), 'bt_mcp_bad_date', 'unparseable date refused' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'comment_status' => 'sometimes' ) ), 'bt_mcp_bad_comment_status', 'bad comment_status refused' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'parent' => 9999 ) ), 'bt_mcp_bad_parent', 'unknown parent refused' );
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'author' => 9999 ) ), 'bt_mcp_bad_author', 'unknown author refused' );

	$GLOBALS['caps']['edit_others_pages'] = false;
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'author' => 2 ) ), 'bt_mcp_forbidden', 'author needs edit_others_pages' );
	$GLOBALS['caps']['publish_pages'] = false;
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X', 'status' => 'publish' ) ), 'bt_mcp_cannot_publish', 'publish needs publish_pages' );
	$GLOBALS['caps']['edit_pages'] = false;
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'X' ) ), 'bt_mcp_forbidden', 'create needs edit_pages' );
}

function test_page_create_fields() {
	bt_mcp_test_reset();

	$created = bt_mcp_handle_wp_create_page(
		array(
			'title'          => 'About',
			'content'        => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			'excerpt'        => 'Short',
			'status'         => 'draft',
			'slug'           => 'About Us',
			'template'       => 'templates/wide.php',
			'menu_order'     => 4,
			'password'       => 'secret',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'date'           => '2026-02-03 10:00:00',
			'meta'           => array( 'subtitle' => 'Kept', '_hidden' => 'dropped' ),
		)
	);
	ok( is_array( $created ), 'page created' );
	eq( $created['created'], true, 'created flag' );
	eq( $created['slug'], 'about-us', 'slug sanitized' );
	eq( $created['template'], 'templates/wide.php', 'template stored' );
	eq( $created['order'], 4, 'menu order stored' );
	eq( $created['status'], 'draft', 'status stored' );
	eq( $created['excerpt'], 'Short', 'excerpt stored' );
	eq( $created['comment_status'], 'closed', 'comment status stored' );
	eq( $created['ping_status'], 'closed', 'ping status stored' );
	eq( $created['date'], '2026-02-03 10:00:00', 'date stored' );
	ok( isset( $created['saved_fields']['content_sha256'] ), 'page returns saved_fields' );
	eq( $created['meta_saved'], array( 'subtitle' ), 'registered meta saved' );
	eq( $created['meta_ignored'], array( '_hidden' ), 'protected meta ignored' );
	ok( isset( $created['notice'] ), 'dropped meta carries a notice' );

	$empty = bt_mcp_handle_wp_create_page( array( 'allow_empty_title' => true, 'content' => '<p>x</p>' ) );
	ok( is_array( $empty ), 'allow_empty_title with content works' );
	code( bt_mcp_handle_wp_create_page( array( 'allow_empty_title' => true ) ), 'bt_mcp_empty_post', 'allow_empty_title still needs content' );

	$child = seed_page( array( 'post_title' => 'Parent' ) );
	$with_parent = bt_mcp_handle_wp_create_page( array( 'title' => 'Child', 'parent' => $child ) );
	eq( $with_parent['parent'], $child, 'parent stored' );

	$bad_thumb = bt_mcp_handle_wp_create_page( array( 'title' => 'Thumb', 'featured_media' => 4242 ) );
	code( $bad_thumb, 'bt_mcp_bad_featured_media', 'unknown attachment refused' );

	$attachment = seed_post( array( 'post_type' => 'attachment', 'post_mime_type' => 'image/png' ) );
	$GLOBALS['object_caps']['edit_post'][ $attachment ] = false;
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'Thumb', 'featured_media' => $attachment ) ), 'bt_mcp_forbidden_media', 'attachment needs edit_post' );
	unset( $GLOBALS['object_caps']['edit_post'][ $attachment ] );
	$thumb = bt_mcp_handle_wp_create_page( array( 'title' => 'Thumb', 'featured_media' => $attachment ) );
	eq( $thumb['featured_media'], $attachment, 'featured image set' );
}

function test_page_get() {
	bt_mcp_test_reset();
	$page_id = seed_page( array( 'post_title' => 'About', 'post_content' => 'Body', 'post_excerpt' => 'Ex' ) );

	code( bt_mcp_handle_wp_get_page( array() ), 'bt_mcp_missing_id', 'page get needs an id' );
	code( bt_mcp_handle_wp_get_page( array( 'page_id' => 9999 ) ), 'bt_mcp_not_found', 'unknown page 404' );
	$post_id = seed_post( array( 'post_title' => 'Not a page' ) );
	code( bt_mcp_handle_wp_get_page( array( 'id' => $post_id ) ), 'bt_mcp_not_found', 'a post is not a page' );

	$page = bt_mcp_handle_wp_get_page( array( 'page_id' => $page_id ) );
	eq( $page['id'], $page_id, 'page_id alias accepted' );
	eq( $page['content'], 'Body', 'content returned' );
	eq( $page['excerpt'], 'Ex', 'excerpt returned' );
	ok( isset( $page['meta'] ), 'meta returned' );

	$GLOBALS['object_caps']['read_post'][ $page_id ] = false;
	code( bt_mcp_handle_wp_get_page( array( 'id' => $page_id ) ), 'bt_mcp_forbidden', 'read_post enforced' );
}

function test_page_update() {
	bt_mcp_test_reset();
	$page_id = seed_page( array( 'post_title' => 'Old', 'post_content' => 'Body', 'post_excerpt' => 'Ex' ) );

	$patched = bt_mcp_handle_wp_update_page( array( 'page_id' => $page_id, 'title' => 'New' ) );
	eq( $patched['title'], 'New', 'title updated' );
	eq( $patched['content'], 'Body', 'content preserved on patch' );
	eq( $patched['updated'], true, 'updated flag' );

	$cleared = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'clear' => array( 'excerpt' ) ) );
	eq( $cleared['excerpt'], '', 'clear empties the excerpt' );
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'clear' => array( 'author' ) ) ), 'bt_mcp_bad_clear', 'clear allowlist' );
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'excerpt' => 'X', 'clear' => array( 'excerpt' ) ) ), 'bt_mcp_clear_conflict', 'clear conflict refused' );
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'status' => 'trash' ) ), 'bt_mcp_use_delete', 'update refuses trash status' );
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'parent' => $page_id ) ), 'bt_mcp_bad_parent', 'a page cannot parent itself' );
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'status' => 'future' ) ), 'bt_mcp_missing_date', 'future needs a date' );

	$status = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'status' => 'publish' ) );
	eq( $status['status'], 'publish', 'status updated' );
	$password = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'password' => 'newpass' ) );
	eq( $GLOBALS['posts'][ $page_id ]['post_password'], 'newpass', 'password updated' );
	$removed = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'password' => '' ) );
	eq( $GLOBALS['posts'][ $page_id ]['post_password'], '', 'empty password removes it' );
	$dates = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'date_gmt' => '2026-03-04 12:00:00' ) );
	eq( $GLOBALS['posts'][ $page_id ]['post_date_gmt'], '2026-03-04 12:00:00', 'date_gmt stored' );

	$GLOBALS['object_caps']['edit_post'][ $page_id ] = false;
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'title' => 'Nope' ) ), 'bt_mcp_forbidden', 'update needs edit_post' );
}

function test_page_delete() {
	bt_mcp_test_reset();
	$parent = seed_page( array( 'post_title' => 'Parent' ) );
	$child  = seed_page( array( 'post_title' => 'Child', 'post_parent' => $parent ) );

	$trashed = bt_mcp_handle_wp_delete_page( array( 'id' => $parent ) );
	eq( $trashed['trashed'], true, 'page trashed by default' );
	eq( $trashed['deleted'], true, 'trash reports deleted' );
	eq( $trashed['previous_status'], 'publish', 'previous status reported' );
	eq( $trashed['children_orphaned'], array( $child ), 'children reported' );
	eq( $GLOBALS['posts'][ $parent ]['post_status'], 'trash', 'page in the trash' );

	$forced = bt_mcp_handle_wp_delete_page( array( 'id' => $child, 'force' => true ) );
	eq( $forced['trashed'], false, 'force does not trash' );
	ok( ! isset( $GLOBALS['posts'][ $child ] ), 'force removed the page' );

	$GLOBALS['object_caps']['delete_post'][ $parent ] = false;
	code( bt_mcp_handle_wp_delete_page( array( 'id' => $parent, 'force' => true ) ), 'bt_mcp_forbidden', 'delete needs delete_post' );

	$post_id = seed_post( array( 'post_title' => 'Post' ) );
	code( bt_mcp_handle_wp_delete_page( array( 'id' => $post_id ) ), 'bt_mcp_not_found', 'delete refuses a post' );
}

function test_page_list() {
	bt_mcp_test_reset();
	seed_page( array( 'post_title' => 'Alpha' ) );
	seed_page( array( 'post_title' => 'Beta', 'post_status' => 'draft' ) );
	seed_post( array( 'post_title' => 'Gamma' ) );

	$list = bt_mcp_handle_wp_list_pages( array() );
	eq( $list['total'], 2, 'list counts pages only' );
	eq( $list['count'], 2, 'list returns both' );
	eq( $list['per_page'], 20, 'default per_page' );

	$drafts = bt_mcp_handle_wp_list_pages( array( 'status' => 'draft' ) );
	eq( $drafts['count'], 1, 'status filter' );
	eq( $drafts['pages'][0]['title'], 'Beta', 'status filter row' );

	$search = bt_mcp_handle_wp_list_pages( array( 'search' => 'Alp' ) );
	eq( $search['count'], 1, 'search filter' );

	$paged = bt_mcp_handle_wp_list_pages( array( 'per_page' => 1, 'page' => 2 ) );
	eq( $paged['per_page'], 1, 'per_page honoured' );
	eq( $paged['total_pages'], 2, 'total_pages computed' );
	eq( count( $paged['pages'] ), 1, 'second page has one row' );

	$capped = bt_mcp_handle_wp_list_pages( array( 'per_page' => 500 ) );
	eq( $capped['per_page'], BT_MCP_PAGES_MAX_PER_PAGE, 'per_page capped' );

	$GLOBALS['object_caps']['read_post'][ $list['pages'][0]['id'] ] = false;
	$filtered = bt_mcp_handle_wp_list_pages( array() );
	eq( $filtered['count'], 1, 'unreadable rows filtered' );
	eq( $filtered['total'], 2, 'total still reports the query count' );
}

/* ------------------------------------------------------------------ */
/* Comments                                                            */
/* ------------------------------------------------------------------ */

function test_comment_create() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_title' => 'Post', 'post_status' => 'publish' ) );

	code( bt_mcp_handle_wp_create_comment( array( 'content' => 'Hi' ) ), 'bt_mcp_missing_args', 'comment needs a post' );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id ) ), 'bt_mcp_missing_args', 'comment needs content' );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => 9999, 'content' => 'Hi' ) ), 'bt_mcp_not_found', 'unknown post 404' );

	$trashed_post = seed_post( array( 'post_status' => 'trash' ) );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $trashed_post, 'content' => 'Hi' ) ), 'bt_mcp_post_trashed', 'trashed post refused' );

	$created = bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => 'Hello there' ) );
	eq( $created['created'], true, 'comment created' );
	eq( $created['content'], 'Hello there', 'content stored' );
	eq( $created['status'], 'hold', 'new comment held for moderation' );
	eq( $created['post_id'], $post_id, 'comment tied to the post' );
	eq( $created['author'], 'Brad', 'author defaults to the current user' );
	eq( $created['user_id'], 1, 'user id recorded' );

	$approved = bt_mcp_handle_wp_create_comment( array( 'post' => $post_id, 'content' => 'Live', 'approved' => true, 'author' => 'Guest', 'author_email' => 'g@example.test', 'author_url' => 'https://example.test' ) );
	eq( $approved['status'], 'approved', 'approved flag honoured' );
	eq( $approved['author'], 'Guest', 'author override' );
	eq( $approved['author_email'], 'g@example.test', 'email stored' );

	$parent = $created['comment_id'];
	$reply  = bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => 'Reply', 'parent' => $parent ) );
	eq( $reply['parent'], $parent, 'parent recorded' );

	$other_post = seed_post( array() );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $other_post, 'content' => 'x', 'parent' => $parent ) ), 'bt_mcp_bad_parent', 'parent on another post refused' );

	$note = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_type' => 'note' ) );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => 'x', 'parent' => $note ) ), 'bt_mcp_comment_is_note', 'note cannot be a parent' );
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => 'x', 'date' => '2026-01-01', 'date_gmt' => '2026-01-01' ) ), 'bt_mcp_date_conflict', 'comment date conflict' );

	$GLOBALS['object_caps']['read_post'][ $post_id ] = false;
	code( bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => 'x' ) ), 'bt_mcp_forbidden', 'comment needs read_post' );

	$GLOBALS['object_caps']['read_post'][ $post_id ] = true;
	$GLOBALS['caps']['unfiltered_html']               = false;
	$xss                                              = bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => '<script>alert(1)</script><p onclick="x()">hi</p>' ) );
	eq( strpos( $xss['content'], '<script>' ), false, 'script stripped without unfiltered_html' );
	eq( strpos( $xss['content'], 'onclick' ), false, 'event handler stripped without unfiltered_html' );

	$GLOBALS['caps']['unfiltered_html'] = true;
	$raw                                 = bt_mcp_handle_wp_create_comment( array( 'post_id' => $post_id, 'content' => '<b>kept</b>' ) );
	eq( $raw['content'], '<b>kept</b>', 'markup kept with unfiltered_html' );
}

function test_comment_get_list() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_title' => 'Post' ) );
	$a       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_content' => 'First', 'comment_approved' => '1' ) );
	$b       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_content' => 'Second', 'comment_approved' => '0' ) );
	$c       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_content' => 'Spammy', 'comment_approved' => 'spam' ) );

	code( bt_mcp_handle_wp_get_comment( array() ), 'bt_mcp_missing_id', 'comment get needs an id' );
	code( bt_mcp_handle_wp_get_comment( array( 'id' => 99999 ) ), 'bt_mcp_not_found', 'unknown comment 404' );
	$one = bt_mcp_handle_wp_get_comment( array( 'comment_id' => $a ) );
	eq( $one['comment_id'], $a, 'comment_id alias' );
	eq( $one['status'], 'approved', 'status shaped' );
	eq( $one['post_title'], 'Post', 'post title returned' );
	ok( ! isset( $one['comment_author_IP'] ), 'author IP never returned' );
	ok( ! isset( $one['comment_agent'] ), 'user agent never returned' );

	$list = bt_mcp_handle_wp_list_comments( array() );
	eq( $list['total'], 3, 'list total' );
	eq( $list['count'], 3, 'list count' );
	eq( $list['withheld'], 0, 'nothing withheld' );
	eq( $list['per_page'], 20, 'default per_page' );

	$held = bt_mcp_handle_wp_list_comments( array( 'status' => 'hold' ) );
	eq( $held['count'], 1, 'status filter' );
	eq( $held['comments'][0]['comment_id'], $b, 'held comment returned' );

	$spam = bt_mcp_handle_wp_list_comments( array( 'status' => 'spam' ) );
	eq( $spam['count'], 1, 'spam filter' );

	$search = bt_mcp_handle_wp_list_comments( array( 'search' => 'Second' ) );
	eq( $search['count'], 1, 'search filter' );

	$paged = bt_mcp_handle_wp_list_comments( array( 'per_page' => 2, 'page' => 2 ) );
	eq( $paged['per_page'], 2, 'per_page honoured' );
	eq( $paged['total_pages'], 2, 'total_pages' );
	eq( count( $paged['comments'] ), 1, 'second page size' );

	code( bt_mcp_handle_wp_list_comments( array( 'status' => 'weird' ) ), 'bt_mcp_bad_status', 'status allowlist' );
	code( bt_mcp_handle_wp_list_comments( array( 'type' => 'weird' ) ), 'bt_mcp_bad_type', 'type allowlist' );

	$GLOBALS['object_caps']['edit_comment'][ $a ] = false;
	$withheld = bt_mcp_handle_wp_list_comments( array() );
	eq( $withheld['withheld'], 1, 'uneditable rows counted as withheld' );
	eq( $withheld['count'], 2, 'withheld row not returned' );
	code( bt_mcp_handle_wp_get_comment( array( 'id' => $a ) ), 'bt_mcp_forbidden', 'get needs edit_comment' );
}

function test_comment_reply() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_status' => 'publish' ) );
	$parent  = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '1' ) );

	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $parent ) ), 'bt_mcp_missing_args', 'reply needs content' );
	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => 99999, 'content' => 'x' ) ), 'bt_mcp_not_found', 'reply needs a parent' );

	$reply = bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $parent, 'content' => 'Thanks' ) );
	eq( $reply['created'], true, 'reply created' );
	eq( $reply['parent_id'], $parent, 'reply parent reported' );
	eq( $reply['parent'], $parent, 'parent column set' );
	eq( $reply['status'], 'approved', 'reply approved' );
	eq( $reply['author'], 'Brad', 'reply author is the current user' );

	$draft_post = seed_post( array( 'post_status' => 'draft' ) );
	$draft_comment = seed_comment( array( 'comment_post_ID' => $draft_post ) );
	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $draft_comment, 'content' => 'x' ) ), 'bt_mcp_post_unpublished', 'draft post refused' );

	$trash_comment = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => 'trash' ) );
	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $trash_comment, 'content' => 'x' ) ), 'bt_mcp_parent_status', 'trashed parent refused' );

	$note = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_type' => 'note' ) );
	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $note, 'content' => 'x' ) ), 'bt_mcp_comment_is_note', 'note cannot be replied to' );

	$GLOBALS['object_caps']['read_post'][ $post_id ] = false;
	code( bt_mcp_handle_wp_reply_to_comment( array( 'comment_id' => $parent, 'content' => 'x' ) ), 'bt_mcp_forbidden', 'reply needs read_post' );
}

function test_comment_update() {
	bt_mcp_test_reset();
	$post_id   = seed_post( array() );
	$comment   = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_content' => 'Old', 'comment_approved' => '0' ) );

	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment ) ), 'bt_mcp_nothing_to_update', 'empty update refused' );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'status' => 'weird' ) ), 'bt_mcp_bad_status', 'bad status refused' );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'date' => '2026-01-01', 'date_gmt' => '2026-01-01' ) ), 'bt_mcp_date_conflict', 'date conflict refused' );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'parent' => $comment ) ), 'bt_mcp_bad_parent', 'self parent refused' );

	$updated = bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'content' => 'New body', 'author' => 'Someone', 'author_email' => 's@example.test', 'author_url' => 'https://example.test/x' ) );
	eq( $updated['updated'], true, 'comment updated' );
	eq( $updated['content'], 'New body', 'content updated' );
	eq( $updated['author'], 'Someone', 'author updated' );
	eq( $updated['changed'], array( 'content', 'author', 'author_email', 'author_url' ), 'changed fields listed' );
	eq( $updated['status_changed'], false, 'no status change' );

	$approved = bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'status' => 'approve' ) );
	eq( $approved['status'], 'approved', 'status transition applied' );
	eq( $approved['status_changed'], true, 'status change reported' );

	$again = bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'status' => 'approve' ) );
	eq( $again['status_changed'], false, 'noop transition not reported as changed' );

	$spammed = bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'status' => 'spam' ) );
	eq( $spammed['status'], 'spam', 'spam transition through comment status' );

	$note = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_type' => 'note' ) );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $note, 'content' => 'x' ) ), 'bt_mcp_comment_is_note', 'notes are not editable here' );

	$trashed_post = seed_post( array( 'post_status' => 'trash' ) );
	$on_trashed   = seed_comment( array( 'comment_post_ID' => $trashed_post ) );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $on_trashed, 'content' => 'x' ) ), 'bt_mcp_post_trashed', 'comment on a trashed post refused' );

	$GLOBALS['object_caps']['edit_comment'][ $comment ] = false;
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'content' => 'x' ) ), 'bt_mcp_forbidden', 'update needs edit_comment' );
}

function test_comment_delete() {
	bt_mcp_test_reset();
	$post_id = seed_post( array() );
	$trash   = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '1' ) );
	$forced  = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '1' ) );

	$trashed = bt_mcp_handle_wp_delete_comment( array( 'id' => $trash ) );
	eq( $trashed['trashed'], true, 'comment trashed by default' );
	eq( $trashed['previous_status'], 'approved', 'previous status reported' );
	eq( $GLOBALS['comments'][ $trash ]['comment_approved'], 'trash', 'comment in the trash' );

	$deleted = bt_mcp_handle_wp_delete_comment( array( 'id' => $forced, 'force' => true ) );
	eq( $deleted['trashed'], false, 'force does not trash' );
	ok( ! isset( $GLOBALS['comments'][ $forced ] ), 'force removed the comment' );

	$GLOBALS['object_caps']['edit_comment'][ $trash ] = false;
	code( bt_mcp_handle_wp_delete_comment( array( 'id' => $trash ) ), 'bt_mcp_forbidden', 'delete needs edit_comment' );
	unset( $GLOBALS['object_caps']['edit_comment'][ $trash ] );

	// F-3: a non-forced delete of a trashed or spam comment is permanent in
	// core; the response must say so instead of claiming a trash.
	eq( $trashed['permanent'], false, 'F-3 plain trash reports permanent false' );
	$again = bt_mcp_handle_wp_delete_comment( array( 'id' => $trash ) );
	ok( ! isset( $GLOBALS['comments'][ $trash ] ), 'F-3 already-trashed comment: core deleted it for good' );
	eq( $again['trashed'], false, 'F-3 already-trashed comment: not reported as trashed' );
	eq( $again['permanent'], true, 'F-3 already-trashed comment: reported permanent' );
	eq( $again['previous_status'], 'trash', 'F-3 already-trashed comment: previous status trash' );
	ok( false !== strpos( $again['note'], 'Deleted permanently' ) && false !== strpos( $again['note'], 'already in trash' ), 'F-3 already-trashed comment: note says permanent' );
	$spam = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => 'spam' ) );
	$gone = bt_mcp_handle_wp_delete_comment( array( 'comment_id' => $spam, 'force' => false ) );
	ok( ! isset( $GLOBALS['comments'][ $spam ] ), 'F-3 spam comment: core deleted it for good' );
	ok( false === $gone['trashed'] && true === $gone['permanent'] && false !== strpos( $gone['note'], 'already in spam' ), 'F-3 spam comment: reported permanent, not trashed' );
	eq( $deleted['permanent'], true, 'F-3 force delete reports permanent' );
}

/* F-4: wp_delete_post had no handler coverage; main-pass trash and force. */
function test_post_delete() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_title' => 'Trash me', 'post_status' => 'publish' ) );
	$r       = bt_mcp_handle_wp_delete_post( array( 'id' => $post_id ) );
	ok( is_array( $r ) && true === $r['trashed'], 'post trashed by default' );
	eq( $GLOBALS['posts'][ $post_id ]['post_status'], 'trash', 'post in the trash' );
	$two = seed_post( array( 'post_title' => 'Force me' ) );
	$r   = bt_mcp_handle_wp_delete_post( array( 'id' => $two, 'force' => true ) );
	ok( is_array( $r ) && false === $r['trashed'] && ! isset( $GLOBALS['posts'][ $two ] ), 'post force delete removes it' );
}

function test_comment_moderation() {
	bt_mcp_test_reset();
	$post_id = seed_post( array() );

	$held = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '0' ) );
	$approved = bt_mcp_handle_wp_approve_comment( array( 'id' => $held ) );
	eq( $approved['status'], 'approved', 'approve sets approved' );
	eq( $approved['changed'], true, 'approve reports changed' );
	eq( $approved['previous_status'], 'hold', 'previous status reported' );
	ok( count_gate( 'wp_approve_comment' ), 'approve gate called with its own name' );

	$again = bt_mcp_handle_wp_approve_comment( array( 'comment_id' => $held ) );
	eq( $again['changed'], false, 'second approve is a no-op' );

	$unapproved = bt_mcp_handle_wp_unapprove_comment( array( 'id' => $held ) );
	eq( $unapproved['status'], 'hold', 'unapprove sets hold' );

	$spammed = bt_mcp_handle_wp_spam_comment( array( 'id' => $held ) );
	eq( $spammed['status'], 'spam', 'spam sets spam' );
	$unspammed = bt_mcp_handle_wp_unspam_comment( array( 'id' => $held ) );
	eq( $unspammed['status'], 'approved', 'unspam restores' );

	$trashed = bt_mcp_handle_wp_trash_comment( array( 'id' => $held ) );
	eq( $trashed['status'], 'trash', 'trash sets trash' );
	$untrashed = bt_mcp_handle_wp_untrash_comment( array( 'id' => $held ) );
	eq( $untrashed['status'], 'approved', 'untrash restores' );

	$note = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_type' => 'note' ) );
	code( bt_mcp_handle_wp_approve_comment( array( 'id' => $note ) ), 'bt_mcp_comment_is_note', 'notes are not moderated' );

	$trashed_post = seed_post( array( 'post_status' => 'trash' ) );
	$orphan       = seed_comment( array( 'comment_post_ID' => $trashed_post ) );
	code( bt_mcp_handle_wp_trash_comment( array( 'id' => $orphan ) ), 'bt_mcp_post_trashed', 'post in trash refused' );

	$other = seed_comment( array( 'comment_post_ID' => $post_id ) );
	$GLOBALS['object_caps']['edit_comment'][ $other ] = false;
	code( bt_mcp_handle_wp_spam_comment( array( 'id' => $other ) ), 'bt_mcp_forbidden', 'moderation needs edit_comment' );

	$GLOBALS['gate_deny']['wp_unspam_comment'] = true;
	code( bt_mcp_handle_wp_unspam_comment( array( 'id' => $held ) ), 'bt_mcp_forbidden', 'moderation gate denial' );
	unset( $GLOBALS['gate_deny']['wp_unspam_comment'] );
}

function test_comment_bulk() {
	bt_mcp_test_reset();
	$post_id = seed_post( array() );
	$a       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '0' ) );
	$b       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '0' ) );
	$c       = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '1' ) );

	code( bt_mcp_handle_wp_bulk_moderate_comments( array( 'action' => 'approve' ) ), 'bt_mcp_missing_args', 'bulk needs ids' );
	code( bt_mcp_handle_wp_bulk_moderate_comments( array( 'ids' => array( $a ), 'action' => 'nuke' ) ), 'bt_mcp_bad_action', 'bulk action allowlist' );
	code( bt_mcp_handle_wp_bulk_moderate_comments( array( 'ids' => array( $a ), 'action' => 'delete' ) ), 'bt_mcp_bulk_delete_refused', 'bulk delete refused' );
	code( bt_mcp_handle_wp_bulk_moderate_comments( array( 'comment_ids' => array_fill( 0, 101, $a ), 'action' => 'approve' ) ), 'bt_mcp_too_many_ids', 'bulk cap enforced' );

	$out = bt_mcp_handle_wp_bulk_moderate_comments( array( 'comment_ids' => array( $a, $b, $c, 99999 ), 'action' => 'approve' ) );
	eq( $out['count'], 3, 'three comments handled' );
	eq( $out['changed'], 2, 'two comments actually changed' );
	eq( $out['errors'], 1, 'one failure recorded' );
	eq( $out['failed'][0]['error'], 'bt_mcp_not_found', 'failure carries the code' );
	eq( $GLOBALS['comments'][ $a ]['comment_approved'], '1', 'first comment approved' );
	eq( $out['done'][2]['changed'], false, 'already-approved row reports no change' );

	$spam = bt_mcp_handle_wp_bulk_moderate_comments( array( 'ids' => array( $a, $b ), 'action' => 'spam' ) );
	eq( $spam['action'], 'spam', 'bulk action reported' );
	eq( $GLOBALS['comments'][ $b ]['comment_approved'], 'spam', 'bulk spam applied' );

	$note = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_type' => 'note' ) );
	$mixed = bt_mcp_handle_wp_bulk_moderate_comments( array( 'ids' => array( $note, $c ), 'action' => 'trash' ) );
	eq( $mixed['errors'], 1, 'note refused inside the bulk run' );
	eq( $mixed['failed'][0]['error'], 'bt_mcp_comment_is_note', 'note error code recorded' );
	eq( $GLOBALS['comments'][ $c ]['comment_approved'], 'trash', 'valid id still trashed' );
}

/* ------------------------------------------------------------------ */
/* Reusable blocks + registries (B8 tools)                             */
/* ------------------------------------------------------------------ */

function test_block_tools() {
	bt_mcp_test_reset();

	code( bt_mcp_handle_wp_create_block( array( 'title' => 'Block' ) ), 'bt_mcp_missing_args', 'block needs content' );
	code( bt_mcp_handle_wp_create_block( array( 'title' => '', 'content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) ), 'bt_mcp_missing_args', 'block needs a title' );
	code( bt_mcp_handle_wp_create_block( array( 'title' => 'B', 'content' => 'x', 'status' => 'private' ) ), 'bt_mcp_bad_status', 'block status allowlist' );

	$created = bt_mcp_handle_wp_create_block(
		array(
			'title'   => 'Reusable CTA',
			'content' => '<!-- wp:paragraph --><p>Buy</p><!-- /wp:paragraph -->',
			'slug'    => 'Reusable CTA',
			'meta'    => array( 'subtitle' => 'Hi' ),
		)
	);
	ok( is_array( $created ), 'block created' );
	eq( $created['created'], true, 'block created flag' );
	eq( $created['status'], 'publish', 'block published' );
	eq( $created['slug'], 'reusable-cta', 'block slug sanitized' );
	eq( $created['block_count'], 1, 'block count reported' );
	eq( $created['meta_saved'], array( 'subtitle' ), 'block meta saved' );
	$block_id = $created['block_id'];

	$read = bt_mcp_handle_wp_get_block( array( 'id' => $block_id ) );
	eq( $read['block_id'], $block_id, 'block id alias' );
	ok( false !== strpos( $read['content'], 'Buy' ), 'block content returned' );
	eq( $read['block_count'], 1, 'block count on read' );

	$post_id = seed_post( array() );
	code( bt_mcp_handle_wp_get_block( array( 'id' => $post_id ) ), 'bt_mcp_not_found', 'a post is not a reusable block' );

	$updated = bt_mcp_handle_wp_update_block( array( 'id' => $block_id, 'title' => 'New title', 'dry_run' => false ) );
	eq( $updated['updated'], true, 'block title update applied' );

	$list = bt_mcp_handle_wp_list_blocks( array() );
	eq( $list['total'], 1, 'block list total' );
	eq( $list['blocks'][0]['title'], 'New title', 'block list row' );

	$search = bt_mcp_handle_wp_list_blocks( array( 'search' => 'New' ) );
	eq( $search['count'], 1, 'block search' );
	$miss = bt_mcp_handle_wp_list_blocks( array( 's' => 'absent' ) );
	eq( $miss['count'], 0, 'block search miss' );

	$types = bt_mcp_handle_wp_list_block_types( array() );
	ok( $types['count'] >= 4, 'block types listed' );
	$filtered = bt_mcp_handle_wp_list_block_types( array( 'search' => 'heading' ) );
	eq( $filtered['count'], 1, 'block type search' );
	eq( $filtered['block_types'][0]['name'], 'core/heading', 'block type row' );
	$by_cat = bt_mcp_handle_wp_list_block_types( array( 'category' => 'media' ) );
	eq( $by_cat['count'], 1, 'block type category filter' );

	$patterns = bt_mcp_handle_wp_list_patterns( array() );
	eq( $patterns['count'], 2, 'patterns listed' );
	$cat = bt_mcp_handle_wp_list_patterns( array( 'category' => 'media' ) );
	eq( $cat['count'], 1, 'pattern category filter' );
	$q = bt_mcp_handle_wp_list_patterns( array( 'q' => 'callout' ) );
	eq( $q['count'], 1, 'pattern search' );
}

function test_block_update_precise() {
	bt_mcp_test_reset();
	$content = '<!-- wp:paragraph --><p>Buy now</p><!-- /wp:paragraph -->';
	$block_id = seed_block( array( 'post_title' => 'CTA', 'post_content' => $content ) );

	$dry = bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'search' => 'Buy', 'replace' => 'Order' ) );
	eq( $dry['dry_run'], true, 'block patch is dry by default' );
	eq( $dry['applied'], false, 'block patch applied false' );
	eq( $dry['match_count'], 1, 'block patch counts matches' );
	eq( $GLOBALS['posts'][ $block_id ]['post_content'], $content, 'block patch wrote nothing' );

	$write = bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'search' => 'Buy', 'replace' => 'Order', 'dry_run' => false ) );
	eq( $write['applied'], true, 'block patch applied' );
	eq( $write['verified'], true, 'block patch verified' );
	eq( $GLOBALS['posts'][ $block_id ]['post_content'], '<!-- wp:paragraph --><p>Order now</p><!-- /wp:paragraph -->', 'block patch written' );
	ok( 0 === strpos( (string) $write['backup_token'], 'pe_' ), 'block patch token' );

	code( bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'search' => 'now', 'replace' => 'x', 'expected_matches' => 2 ) ), 'bt_mcp_match_mismatch', 'block patch expected count' );
	code( bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'search' => 'r', 'replace' => 'x' ) ), 'bt_mcp_ambiguous_match', 'block patch ambiguity' );
	code( bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'content' => 'x', 'search' => 'y', 'replace' => 'z' ) ), 'bt_mcp_bad_args', 'content and patch together refused' );
	code( bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id ) ), 'bt_mcp_nothing_to_update', 'empty block update refused' );
	code( bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'content' => str_repeat( 'a', BT_MCP_BLOCKS_MAX_MARKUP_BYTES + 1 ) ) ), 'bt_mcp_too_large', 'block markup cap' );

	$GLOBALS['mangle_fields'] = array( 'post_content' );
	$GLOBALS['mangle_once']   = true;
	$mismatch = bt_mcp_handle_wp_update_block( array( 'block_id' => $block_id, 'content' => '<!-- wp:paragraph --><p>Fresh</p><!-- /wp:paragraph -->', 'dry_run' => false ) );
	code( $mismatch, 'bt_mcp_write_mismatch', 'block write mismatch surfaces' );
	ok( false !== strpos( $GLOBALS['posts'][ $block_id ]['post_content'], 'Order now' ), 'block write rolled back' );
}

function test_block_delete_precise() {
	bt_mcp_test_reset();
	$block_id = seed_block( array( 'post_title' => 'Trash me', 'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) );

	$dry = bt_mcp_handle_wp_delete_block( array( 'id' => $block_id ) );
	eq( $dry['dry_run'], true, 'block delete dry by default' );
	eq( $dry['would_trash'], true, 'block delete plans a trash' );
	ok( isset( $GLOBALS['posts'][ $block_id ] ), 'block delete dry kept the block' );

	$trashed = bt_mcp_handle_wp_delete_block( array( 'id' => $block_id, 'dry_run' => false ) );
	eq( $trashed['trashed'], true, 'block trashed' );
	eq( $trashed['verified'], true, 'block trash verified' );
	eq( $GLOBALS['posts'][ $block_id ]['post_status'], 'trash', 'block status trash' );
	eq( bt_mcp_precise_backups( $block_id )[0]['fields']['post_title'], 'Trash me', 'delete backup holds the title' );

	$block_two = seed_block( array( 'post_title' => 'Force me' ) );
	$forced    = bt_mcp_handle_wp_delete_block( array( 'id' => $block_two, 'force' => true, 'dry_run' => false ) );
	eq( $forced['trashed'], false, 'force delete not trashed' );
	ok( ! isset( $GLOBALS['posts'][ $block_two ] ), 'force delete removed the block' );

	$block_three = seed_block( array() );
	$GLOBALS['object_caps']['delete_post'][ $block_three ] = false;
	code( bt_mcp_handle_wp_delete_block( array( 'id' => $block_three, 'dry_run' => false ) ), 'bt_mcp_forbidden', 'block delete needs delete_post' );

	$GLOBALS['trash_fail'] = true;
	$block_four = seed_block( array() );
	code( bt_mcp_handle_wp_delete_block( array( 'id' => $block_four, 'dry_run' => false ) ), 'bt_mcp_trash_failed', 'failed trash surfaces' );
	$GLOBALS['trash_fail'] = false;
}

/* ------------------------------------------------------------------ */
/* Custom post types                                                   */
/* ------------------------------------------------------------------ */

function test_cpt_args() {
	bt_mcp_test_reset();

	code( bt_mcp_handle_wp_create_cpt_item( array( 'title' => 'X' ) ), 'bt_mcp_missing_args', 'cpt needs a type' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'nope', 'title' => 'X' ) ), 'bt_mcp_bad_post_type', 'unknown type 404' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'post', 'title' => 'X' ) ), 'bt_mcp_use_dedicated_tool', 'built-in type refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'wp_block', 'title' => 'X' ) ), 'bt_mcp_use_dedicated_tool', 'wp_block refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'secret', 'title' => 'X' ) ), 'bt_mcp_not_rest_visible', 'non-REST type refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'acme_item', 'title' => 'X' ) ), 'bt_mcp_foreign_namespace', 'foreign namespace refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'bad name!', 'title' => 'X' ) ), 'bt_mcp_bad_post_type', 'illegal slug refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'rest_base' => 'books' ) ), 'bt_mcp_empty_post', 'rest_base resolves and needs a title' );

	$GLOBALS['caps']['edit_books'] = false;
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => 'X' ) ), 'bt_mcp_forbidden', 'cpt create needs its own cap' );
}

function test_cpt_crud() {
	bt_mcp_test_reset();

	$created = bt_mcp_handle_wp_create_cpt_item(
		array(
			'post_type' => 'book',
			'title'     => 'Dune',
			'content'   => 'Spice',
			'excerpt'   => 'Desert',
			'status'    => 'publish',
			'slug'      => 'Dune',
			'author'    => 2,
			'meta'      => array( 'subtitle' => 'Book one' ),
		)
	);
	ok( is_array( $created ), 'cpt item created' );
	eq( $created['created'], true, 'cpt created flag' );
	eq( $created['post_type'], 'book', 'cpt type reported' );
	eq( $created['status'], 'publish', 'cpt published' );
	eq( $created['author'], 2, 'cpt author assigned' );
	eq( $created['meta_saved'], array( 'subtitle' ), 'cpt meta saved' );
	ok( isset( $created['saved_fields'] ), 'cpt returns saved_fields' );
	$book_id = $created['id'];

	$read = bt_mcp_handle_wp_get_cpt_item( array( 'rest_base' => 'books', 'id' => $book_id ) );
	eq( $read['id'], $book_id, 'cpt get by rest_base' );
	eq( $read['content'], 'Spice', 'cpt content returned' );
	eq( $read['post_type'], 'book', 'cpt type on read' );

	$updated = bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book_id, 'title' => 'Dune Messiah' ) );
	eq( $updated['title'], 'Dune Messiah', 'cpt title updated' );
	eq( $updated['content'], 'Spice', 'cpt content preserved' );
	code( bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book_id ) ), 'bt_mcp_nothing_to_update', 'empty cpt update refused' );
	code( bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book_id, 'status' => 'trash' ) ), 'bt_mcp_use_delete', 'cpt update refuses trash' );
	code( bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book_id, 'menu_order' => 2 ) ), 'bt_mcp_unsupported_field', 'unsupported field refused' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'snippet', 'title' => 'S', 'content' => 'x' ) ), 'bt_mcp_unsupported_field', 'type without editor refuses content' );
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'snippet', 'title' => 'S', 'meta' => array( 'subtitle' => 'x' ) ) ), 'bt_mcp_unsupported_field', 'type without custom-fields refuses meta' );

	$other = seed_post( array( 'post_title' => 'Not a book' ) );
	code( bt_mcp_handle_wp_get_cpt_item( array( 'post_type' => 'book', 'id' => $other ) ), 'bt_mcp_not_found', 'wrong type 404' );

	$GLOBALS['caps']['edit_others_books'] = false;
	code( bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => 'X', 'author' => 2 ) ), 'bt_mcp_forbidden', 'cpt author needs edit_others' );

	$GLOBALS['object_caps']['edit_post'][ $book_id ] = false;
	code( bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book_id, 'title' => 'Nope' ) ), 'bt_mcp_forbidden', 'cpt update needs edit_post' );
	unset( $GLOBALS['object_caps']['edit_post'][ $book_id ] );

	$trashed = bt_mcp_handle_wp_delete_cpt_item( array( 'post_type' => 'book', 'id' => $book_id ) );
	eq( $trashed['trashed'], true, 'cpt trashed' );
	eq( $trashed['post_type'], 'book', 'cpt delete reports type' );
	$forced = bt_mcp_handle_wp_delete_cpt_item( array( 'post_type' => 'book', 'id' => $book_id, 'force' => true ) );
	eq( $forced['trashed'], false, 'cpt force delete' );
	ok( ! isset( $GLOBALS['posts'][ $book_id ] ), 'cpt force removed' );
}

function test_cpt_list() {
	bt_mcp_test_reset();
	seed_post( array( 'post_type' => 'book', 'post_title' => 'One', 'post_status' => 'publish' ) );
	seed_post( array( 'post_type' => 'book', 'post_title' => 'Two', 'post_status' => 'draft' ) );
	seed_post( array( 'post_title' => 'Post' ) );

	$list = bt_mcp_handle_wp_list_cpt_items( array( 'post_type' => 'book' ) );
	eq( $list['total'], 2, 'cpt list total' );
	eq( $list['post_type'], 'book', 'cpt list type' );
	eq( $list['count'], 2, 'cpt list count' );

	$drafts = bt_mcp_handle_wp_list_cpt_items( array( 'post_type' => 'book', 'status' => 'draft' ) );
	eq( $drafts['count'], 1, 'cpt status filter' );

	$search = bt_mcp_handle_wp_list_cpt_items( array( 'rest_base' => 'books', 'search' => 'Two' ) );
	eq( $search['count'], 1, 'cpt search by rest_base' );

	$paged = bt_mcp_handle_wp_list_cpt_items( array( 'post_type' => 'book', 'per_page' => 1, 'page' => 2 ) );
	eq( $paged['per_page'], 1, 'cpt per_page' );
	eq( $paged['total_pages'], 2, 'cpt total_pages' );

	$capped = bt_mcp_handle_wp_list_cpt_items( array( 'post_type' => 'book', 'per_page' => 500 ) );
	eq( $capped['per_page'], BT_MCP_CPT_MAX_PER_PAGE, 'cpt per_page capped' );

	$GLOBALS['gate_deny']['wp_list_cpt_items'] = true;
	code( bt_mcp_handle_wp_list_cpt_items( array( 'post_type' => 'book' ) ), 'bt_mcp_forbidden', 'cpt list gate' );
}

/* ------------------------------------------------------------------ */
/* REST                                                               */
/* ------------------------------------------------------------------ */

function rest_fixture() {
	$GLOBALS['rest_routes'] = array(
		'/wp/v2/posts'          => array(),
		'/wp/v2/posts/(?P<id>\d+)' => array(),
		'/wp/v2/users'          => array(),
		'/wp/v2/settings'       => array(),
		'/other/v1/thing'       => array(),
	);
	$GLOBALS['rest_handlers'] = array(
		'/wp/v2/posts' => array(
			'GET'  => static function ( $request ) {
				return new WP_REST_Response( array( array( 'id' => 7, 'title' => 'Hello' ) ), 200 );
			},
			'POST' => static function ( $request ) {
				return new WP_REST_Response(
					array(
						'id'     => 7,
						'title'  => array( 'raw' => $request->get_param( 'title' ) ),
						'status' => $request->get_param( 'status' ),
					),
					201
				);
			},
		),
		'/wp/v2/posts/7' => array(
			'GET' => static function ( $request ) {
				return new WP_REST_Response(
					array(
						'id'     => 7,
						'title'  => array( 'raw' => 'Stored differently' ),
						'status' => 'draft',
					),
					200
				);
			},
			'PUT' => static function ( $request ) {
				return new WP_REST_Response( array( 'id' => 7 ), 200 );
			},
		),
		'/wp/v2/users' => array(
			'GET' => static function ( $request ) {
				return new WP_REST_Response( array( 'code' => 'rest_forbidden' ), 403 );
			},
		),
		'/wp/v2/settings' => array(
			'POST' => static function ( $request ) {
				return new WP_REST_Response( array( 'ok' => true ), 200 );
			},
		),
	);
}

function test_rest_routes() {
	bt_mcp_test_reset();
	rest_fixture();

	$all = bt_mcp_handle_wp_rest_routes( array() );
	eq( $all['total'], 5, 'route total' );
	eq( $all['count'], 5, 'route count' );
	eq( $all['truncated'], false, 'not truncated' );
	ok( in_array( 'wp', $all['namespaces'], true ), 'namespaces listed' );
	ok( in_array( 'other', $all['namespaces'], true ), 'all namespaces listed' );

	$filtered = bt_mcp_handle_wp_rest_routes( array( 'q' => 'posts' ) );
	eq( $filtered['total'], 2, 'route text filter' );

	$ns = bt_mcp_handle_wp_rest_routes( array( 'namespace' => 'other' ) );
	eq( $ns['total'], 1, 'route namespace filter' );

	$limit = bt_mcp_handle_wp_rest_routes( array( 'limit' => 2 ) );
	eq( $limit['count'], 2, 'route limit' );
	eq( $limit['truncated'], true, 'limit reports truncation' );
	eq( $limit['total'], 5, 'limit keeps the total' );

	$GLOBALS['gate_deny']['wp_rest_routes'] = true;
	code( bt_mcp_handle_wp_rest_routes( array() ), 'bt_mcp_forbidden', 'routes gate' );
}

function test_rest_read() {
	bt_mcp_test_reset();
	rest_fixture();

	code( bt_mcp_handle_wp_rest_read( array() ), 'bt_mcp_missing_args', 'read needs a route' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/other/v1/thing' ) ), 'bt_mcp_route_refused', 'foreign namespace refused' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/../secrets' ) ), 'bt_mcp_bad_route', 'dot segments refused' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/posts?x=1' ) ), 'bt_mcp_bad_route', 'query string refused' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/posts', 'params' => 'nope' ) ), 'bt_mcp_bad_params', 'params must be an object' );
	code( bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/posts', 'params' => array( 'bad key' => 1 ) ) ), 'bt_mcp_bad_params', 'param keys validated' );

	$ok = bt_mcp_handle_wp_rest_read( array( 'route' => 'wp/v2/posts' ) );
	eq( $ok['route'], '/wp/v2/posts', 'route normalized' );
	eq( $ok['status'], 200, 'read status' );
	eq( $ok['ok'], true, 'read ok' );
	ok( $ok['bytes'] > 0, 'read reports bytes' );

	$forbidden = bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/users' ) );
	eq( $forbidden['status'], 403, 'core permission result passed through' );
	eq( $forbidden['ok'], false, 'forbidden is not ok' );

	$missing = bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/nothing' ) );
	eq( $missing['status'], 404, 'unknown route 404' );

	$params = bt_mcp_handle_wp_rest_read( array( 'route' => '/wp/v2/posts', 'params' => array( 'per_page' => 5 ) ) );
	eq( $params['params'], array( 'per_page' ), 'params echoed' );
}

function test_rest_write() {
	bt_mcp_test_reset();
	rest_fixture();

	code( bt_mcp_handle_wp_rest_write( array() ), 'bt_mcp_missing_args', 'write needs a route' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/other/v1/thing', 'method' => 'POST' ) ), 'bt_mcp_route_refused', 'write refuses foreign namespace' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts/7', 'method' => 'DELETE' ) ), 'bt_mcp_confirm_required', 'delete needs confirm' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts', 'method' => 'HEAD' ) ), 'bt_mcp_bad_method', 'method allowlist' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/settings', 'params' => array( 'url' => 'https://evil.test' ) ) ), 'bt_mcp_setting_refused', 'site url refused' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/settings', 'body' => array( 'email' => 'x@example.test' ) ) ), 'bt_mcp_setting_refused', 'admin email refused' );

	$dry = bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts', 'params' => array( 'title' => 'T' ), 'dry_run' => true ) );
	eq( $dry['dry_run'], true, 'rest write dry run' );
	eq( $dry['sent'], false, 'rest dry run sends nothing' );
	eq( $dry['method'], 'POST', 'method defaults to POST' );

	$created = bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts', 'body' => array( 'title' => 'T', 'status' => 'draft' ) ) );
	eq( $created['status'], 201, 'rest write status' );
	eq( $created['ok'], true, 'rest write ok' );
	eq( $created['readback']['read_route'], '/wp/v2/posts/7', 'read-back route built' );
	eq( $created['verified'], false, 'read-back detects a stored difference' );
	eq( $created['mismatched'], array( 'title' ), 'read-back names the mismatched field' );

	$item = bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts/7', 'method' => 'PUT', 'params' => array( 'id' => 7 ) ) );
	eq( $item['readback']['read_route'], '/wp/v2/posts/7', 'item route read back in place' );

	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/settings', 'params' => array( 'blogname' => 'X' ) ) ), 'bt_mcp_route_refused', 'settings route is hard-denied for wp_rest_write (use wp_update_site_settings)' );
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/users/7', 'method' => 'PUT' ) ), 'bt_mcp_route_refused', 'users route refused' );

	$GLOBALS['gate_deny']['wp_rest_write'] = true;
	code( bt_mcp_handle_wp_rest_write( array( 'route' => '/wp/v2/posts' ) ), 'bt_mcp_forbidden', 'rest write gate' );
}

/* ------------------------------------------------------------------ */
/* Trash-disabled pass (EMPTY_TRASH_DAYS defined as 0)                 */
/* ------------------------------------------------------------------ */

function test_trash_disabled_comment() {
	bt_mcp_test_reset();
	$post_id  = seed_post( array() );
	$comment  = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '1' ) );

	code( bt_mcp_handle_wp_trash_comment( array( 'id' => $comment ) ), 'bt_mcp_trash_disabled', 'trash refused when trash is off' );
	eq( $GLOBALS['comments'][ $comment ]['comment_approved'], '1', 'nothing changed by the refusal' );
	code( bt_mcp_handle_wp_update_comment( array( 'id' => $comment, 'status' => 'trash' ) ), 'bt_mcp_trash_disabled', 'update refuses trash when off' );
	code( bt_mcp_handle_wp_delete_comment( array( 'id' => $comment ) ), 'bt_mcp_trash_disabled', 'delete without force refused when off' );

	$forced = bt_mcp_handle_wp_delete_comment( array( 'id' => $comment, 'force' => true ) );
	eq( $forced['trashed'], false, 'force delete still works when trash is off' );

	$bulk = bt_mcp_handle_wp_bulk_moderate_comments( array( 'ids' => array( seed_comment( array( 'comment_post_ID' => $post_id ) ) ), 'action' => 'trash' ) );
	code( $bulk, 'bt_mcp_trash_disabled', 'bulk trash refused when off' );
}

/* F-4: the same guard on every post-type trash path (core's wp_trash_post
 * deletes permanently when EMPTY_TRASH_DAYS is 0). */
function test_trash_disabled_posts() {
	bt_mcp_test_reset();
	eq( bt_mcp_trash_days(), 0, 'trash-off pass: helper reads EMPTY_TRASH_DAYS 0' );
	$post  = seed_post( array( 'post_title' => 'P', 'post_status' => 'publish' ) );
	$page  = seed_page( array( 'post_title' => 'G' ) );
	$block = seed_block( array( 'post_title' => 'B' ) );
	$cases = array(
		array( 'bt_mcp_handle_wp_delete_post', array( 'id' => $post ), $post, 'post' ),
		array( 'bt_mcp_handle_wp_delete_page', array( 'id' => $page ), $page, 'page' ),
		array( 'bt_mcp_handle_wp_delete_block', array( 'id' => $block, 'dry_run' => false ), $block, 'block' ),
		array( 'bt_mcp_handle_wp_delete_block', array( 'id' => $block ), $block, 'block preview' ),
	);
	foreach ( $cases as $c ) {
		list( $fn, $args, $id, $label ) = $c;
		$r = $fn( $args );
		code( $r, 'bt_mcp_trash_disabled', 'F-4 ' . $label . ': non-forced delete refused when trash is off' );
		ok( isset( $GLOBALS['posts'][ $id ] ) && 'trash' !== $GLOBALS['posts'][ $id ]['post_status'], 'F-4 ' . $label . ': nothing changed by the refusal' );
		ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'force=true' ), 'F-4 ' . $label . ': refusal names force=true' );
		$args['force'] = false;
		code( $fn( $args ), 'bt_mcp_trash_disabled', 'F-4 ' . $label . ': explicit force false refused' );
	}

	$created = bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => 'Dune', 'status' => 'publish' ) );
	$book    = is_array( $created ) ? (int) $created['id'] : 0;
	ok( $book > 0, 'F-4 cpt fixture created' );
	code( bt_mcp_handle_wp_delete_cpt_item( array( 'post_type' => 'book', 'id' => $book ) ), 'bt_mcp_trash_disabled', 'F-4 cpt: non-forced delete refused when trash is off' );
	ok( isset( $GLOBALS['posts'][ $book ] ), 'F-4 cpt: nothing changed by the refusal' );

	// force=true is the explicit permanent path and still works.
	$r = bt_mcp_handle_wp_delete_post( array( 'id' => $post, 'force' => true ) );
	ok( is_array( $r ) && ! isset( $GLOBALS['posts'][ $post ] ), 'F-4 post force delete still works' );
	$r = bt_mcp_handle_wp_delete_page( array( 'id' => $page, 'force' => true ) );
	ok( is_array( $r ) && ! isset( $GLOBALS['posts'][ $page ] ), 'F-4 page force delete still works' );
	$r = bt_mcp_handle_wp_delete_block( array( 'id' => $block, 'force' => true, 'dry_run' => false ) );
	ok( is_array( $r ) && ! isset( $GLOBALS['posts'][ $block ] ), 'F-4 block force delete still works' );
	$r = bt_mcp_handle_wp_delete_cpt_item( array( 'post_type' => 'book', 'id' => $book, 'force' => true ) );
	ok( is_array( $r ) && ! isset( $GLOBALS['posts'][ $book ] ), 'F-4 cpt force delete still works' );
}


/* ---------------------------------------------------------------------------
 * Opus must-fix batch: A-4 (featured_media/format validated before the write,
 * partial errors carry the post ID) and A-6 (one shared NUL helper on every
 * content writer: posts, pages, CPT, reusable blocks, block ops, surgical
 * replacements).
 * ------------------------------------------------------------------------- */

if ( ! function_exists( 'get_post_format_slugs' ) ) {
	function get_post_format_slugs() {
		$slugs = array( 'standard', 'aside', 'gallery', 'link', 'image', 'quote', 'status', 'video', 'audio', 'chat' );
		return array_combine( $slugs, $slugs );
	}
}

function mf_post_count() {
	return count( $GLOBALS['posts'] );
}

function test_mustfix_a4() {
	bt_mcp_test_reset();

	// Posts: bad featured_media refused before the insert -> no orphan draft.
	$before = mf_post_count();
	$r      = bt_mcp_handle_wp_create_post( array( 'title' => 'Orphan?', 'featured_media' => 4242 ) );
	code( $r, 'bt_mcp_bad_featured_media', 'A-4 create_post: bad featured_media refused' );
	eq( mf_post_count(), $before, 'A-4 create_post: nothing created on featured_media refusal' );

	$r = bt_mcp_handle_wp_create_post( array( 'title' => 'Fmt', 'format' => 'bogus' ) );
	code( $r, 'bt_mcp_bad_format', 'A-4 create_post: unknown format refused (no silent coercion)' );
	eq( mf_post_count(), $before, 'A-4 create_post: nothing created on format refusal' );

	$ok = bt_mcp_handle_wp_create_post( array( 'title' => 'Fmt ok', 'format' => 'aside' ) );
	ok( is_array( $ok ), 'A-4 create_post: known format accepted' );
	$ok2 = bt_mcp_handle_wp_create_post( array( 'title' => 'Std', 'format' => 'standard' ) );
	ok( is_array( $ok2 ), 'A-4 create_post: standard format accepted' );

	$img = seed_post( array( 'post_type' => 'attachment', 'post_mime_type' => 'image/png' ) );
	$withimg = bt_mcp_handle_wp_create_post( array( 'title' => 'Img', 'featured_media' => $img ) );
	ok( is_array( $withimg ), 'A-4 create_post: valid featured_media accepted' );
	eq( get_post_thumbnail_id( $withimg['id'] ), $img, 'A-4 create_post: thumbnail set after insert' );

	// Posts: update with bad featured_media changes nothing.
	$pid = seed_post( array( 'post_title' => 'Keep me' ) );
	$r   = bt_mcp_handle_wp_update_post( array( 'id' => $pid, 'title' => 'Changed', 'featured_media' => 4242 ) );
	code( $r, 'bt_mcp_bad_featured_media', 'A-4 update_post: bad featured_media refused' );
	eq( $GLOBALS['posts'][ $pid ]['post_title'], 'Keep me', 'A-4 update_post: title NOT written on refusal' );
	$r = bt_mcp_handle_wp_update_post( array( 'id' => $pid, 'title' => 'Changed', 'format' => 'bogus' ) );
	code( $r, 'bt_mcp_bad_format', 'A-4 update_post: unknown format refused' );
	eq( $GLOBALS['posts'][ $pid ]['post_title'], 'Keep me', 'A-4 update_post: title NOT written on format refusal' );

	// Pages.
	$before = mf_post_count();
	$r      = bt_mcp_handle_wp_create_page( array( 'title' => 'P', 'featured_media' => 4242 ) );
	code( $r, 'bt_mcp_bad_featured_media', 'A-4 create_page: bad featured_media refused' );
	eq( mf_post_count(), $before, 'A-4 create_page: nothing created' );
	$page = seed_page( array( 'post_title' => 'Page keep' ) );
	$r    = bt_mcp_handle_wp_update_page( array( 'id' => $page, 'title' => 'Page changed', 'featured_media' => 4242 ) );
	code( $r, 'bt_mcp_bad_featured_media', 'A-4 update_page: bad featured_media refused' );
	eq( $GLOBALS['posts'][ $page ]['post_title'], 'Page keep', 'A-4 update_page: title NOT written on refusal' );

	// CPT: an unsupported featured_media / meta used to be checked AFTER the insert.
	$before = mf_post_count();
	$r      = bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => 'Dune', 'featured_media' => $img ) );
	code( $r, 'bt_mcp_unsupported_field', 'A-4 create_cpt: unsupported featured_media refused' );
	eq( mf_post_count(), $before, 'A-4 create_cpt: nothing created on unsupported featured_media' );
	$r = bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'snippet', 'title' => 'S', 'meta' => array( 'subtitle' => 'x' ) ) );
	code( $r, 'bt_mcp_unsupported_field', 'A-4 create_cpt: unsupported meta refused' );
	eq( mf_post_count(), $before, 'A-4 create_cpt: nothing created on unsupported meta' );
	$book = bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => 'Dune' ) );
	$r    = bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $book['id'], 'title' => 'Messiah', 'featured_media' => $img ) );
	code( $r, 'bt_mcp_unsupported_field', 'A-4 update_cpt: unsupported featured_media refused' );
	eq( $GLOBALS['posts'][ $book['id'] ]['post_title'], 'Dune', 'A-4 update_cpt: title NOT written on refusal' );

	// Partial-success errors carry the post ID and say not to retry.
	$e = bt_mcp_posts_partial_error( new WP_Error( 'x_fail', 'Step failed.', array( 'status' => 500 ) ), 77, 'created' );
	eq( $e->get_error_code(), 'x_fail', 'A-4 partial: code preserved' );
	$d = $e->get_error_data();
	eq( $d['post_id'], 77, 'A-4 partial: post_id carried' );
	eq( $d['partial'], true, 'A-4 partial: partial flag' );
	eq( $d['created'], true, 'A-4 partial: created flag' );
	eq( $d['status'], 500, 'A-4 partial: status preserved' );
	ok( false !== strpos( $e->get_error_message(), 'do not retry' ), 'A-4 partial: message warns against retry' );
	$u = bt_mcp_posts_partial_error( new WP_Error( 'y', 'Y.' ), 78, 'updated' );
	eq( $u->get_error_data()['updated'], true, 'A-4 partial: updated flag on update' );
}

function test_mustfix_a6() {
	bt_mcp_test_reset();
	$n   = 0;
	$out = bt_mcp_strip_nul( array( "k\0ey" => array( "a\0b", 3, true, null ), 'c' => "\0\0" ), $n );
	eq( $out, array( 'key' => array( 'ab', 3, true, null ), 'c' => '' ), 'A-6 helper: nested values and keys cleaned, scalars kept' );
	eq( $n, 4, 'A-6 helper: counts removed bytes' );
	eq( bt_mcp_strip_nul( 'clean' ), 'clean', 'A-6 helper: clean text unchanged' );

	$has_nul = function ( $id ) {
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $f ) {
			if ( false !== strpos( (string) $GLOBALS['posts'][ $id ][ $f ], "\0" ) ) {
				return true;
			}
		}
		return false;
	};

	$p = bt_mcp_handle_wp_create_post( array( 'title' => "T\0", 'content' => "c\0c", 'excerpt' => "e\0" ) );
	ok( ! $has_nul( $p['id'] ), 'A-6 create_post: NUL stripped' );
	bt_mcp_handle_wp_update_post( array( 'id' => $p['id'], 'content' => "u\0u" ) );
	eq( $GLOBALS['posts'][ $p['id'] ]['post_content'], 'uu', 'A-6 update_post: NUL stripped' );

	$pg = bt_mcp_handle_wp_create_page( array( 'title' => "Pa\0ge", 'content' => "x\0y", 'excerpt' => "z\0" ) );
	ok( is_array( $pg ) && ! $has_nul( $pg['id'] ), 'A-6 create_page: NUL stripped' );
	eq( $GLOBALS['posts'][ $pg['id'] ]['post_title'], 'Page', 'A-6 create_page: title clean' );
	bt_mcp_handle_wp_update_page( array( 'id' => $pg['id'], 'content' => "n\0ew" ) );
	eq( $GLOBALS['posts'][ $pg['id'] ]['post_content'], 'new', 'A-6 update_page: NUL stripped' );

	$bk = bt_mcp_handle_wp_create_cpt_item( array( 'post_type' => 'book', 'title' => "Du\0ne", 'content' => "Sp\0ice" ) );
	ok( is_array( $bk ) && ! $has_nul( $bk['id'] ), 'A-6 create_cpt: NUL stripped' );
	bt_mcp_handle_wp_update_cpt_item( array( 'post_type' => 'book', 'id' => $bk['id'], 'content' => "Mel\0ange" ) );
	eq( $GLOBALS['posts'][ $bk['id'] ]['post_content'], 'Melange', 'A-6 update_cpt: NUL stripped' );

	$bl = bt_mcp_handle_wp_create_block( array( 'title' => "Bl\0ock", 'content' => "<!-- wp:paragraph --><p>B\0uy</p><!-- /wp:paragraph -->" ) );
	ok( is_array( $bl ) && ! $has_nul( $bl['block_id'] ), 'A-6 create_block: NUL stripped' );
	bt_mcp_handle_wp_update_block( array( 'id' => $bl['block_id'], 'title' => "Ti\0tle", 'dry_run' => false ) );
	eq( $GLOBALS['posts'][ $bl['block_id'] ]['post_title'], 'Title', 'A-6 update_block title: NUL stripped' );
	bt_mcp_handle_wp_update_block( array( 'id' => $bl['block_id'], 'content' => "<!-- wp:paragraph --><p>N\0ew</p><!-- /wp:paragraph -->", 'dry_run' => false ) );
	ok( ! $has_nul( $bl['block_id'] ) && false !== strpos( $GLOBALS['posts'][ $bl['block_id'] ]['post_content'], '<p>New</p>' ), 'A-6 update_block content: NUL stripped (written)' );
	$patched = bt_mcp_handle_wp_update_block( array( 'id' => $bl['block_id'], 'search' => 'New', 'replace' => "Fr\0esh", 'dry_run' => false ) );
	ok( ! $has_nul( $bl['block_id'] ) && false !== strpos( $GLOBALS['posts'][ $bl['block_id'] ]['post_content'], 'Fresh' ), 'A-6 update_block search/replace: NUL stripped' );

	$rp = seed_post( array( 'post_content' => 'alpha beta' ) );
	$r  = bt_mcp_handle_wp_replace_in_post( array( 'id' => $rp, 'search' => 'alpha', 'replace' => "om\0ega", 'dry_run' => false ) );
	eq( $GLOBALS['posts'][ $rp ]['post_content'], 'omega beta', 'A-6 replace_in_post: NUL stripped from replacement' );
	eq( is_array( $r ) ? $r['verified'] : null, true, 'A-6 replace_in_post: write still verifies' );

	$bp = seed_post( array( 'post_content' => '<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' ) );
	$r  = bt_mcp_handle_wp_update_post_blocks(
		array(
			'id'      => $bp,
			'ops'     => array( array( 'op' => 'insert', 'path' => '0', 'at' => 'after', 'content' => "<!-- wp:paragraph --><p>T\0wo</p><!-- /wp:paragraph -->" ) ),
			'dry_run' => false,
		)
	);
	ok( is_array( $r ) && true === $r['verified'], 'A-6 update_post_blocks: write verifies' );
	ok( ! $has_nul( $bp ) && false !== strpos( $GLOBALS['posts'][ $bp ]['post_content'], 'Two' ), 'A-6 update_post_blocks: NUL stripped from op markup' );
}

/* ------------------------------------------------------------------ */
/* Consolidation equivalence: the five shared-stack refactors          */
/* ------------------------------------------------------------------ */

function seed_term( $fields = array() ) {
	$id  = ++$GLOBALS['next_term_id'];
	$row = bt_mcp_test_term_row( $fields );
	$row['term_id'] = $id;
	if ( '' === $row['slug'] && '' !== $row['name'] ) {
		$row['slug'] = sanitize_title( $row['name'] );
	}
	$GLOBALS['test_terms'][ $id ] = $row;
	return $id;
}

function test_content_stack_equivalence() {
	bt_mcp_test_reset();
	$post_id = seed_post( array( 'post_title' => 'Post', 'post_status' => 'publish' ) );
	$page_id = seed_page( array( 'post_title' => 'Page' ) );

	// Empty-title refusal: same code, noun-specific message from the shared stack.
	$no_post = bt_mcp_handle_wp_create_post( array( 'content' => 'Body only' ) );
	$no_page = bt_mcp_handle_wp_create_page( array( 'content' => 'Body only' ) );
	code( $no_post, 'bt_mcp_empty_post', 'content stack: post empty title refused' );
	eq( $no_post->get_error_code(), $no_page->get_error_code(), 'content stack: empty title shares the code' );
	eq( $no_post->get_error_message(), 'Title is required (pass allow_empty_title to create a post from content or excerpt only).', 'content stack: post noun kept' );
	eq( $no_page->get_error_message(), 'Title is required (pass allow_empty_title to create a page from content or excerpt only).', 'content stack: page noun kept' );

	// Date pair refusal is byte-identical across both creates.
	$dates = array( 'title' => 'Dated', 'date' => '2026-01-01 00:00:00', 'date_gmt' => '2026-01-01 00:00:00' );
	$dp    = bt_mcp_handle_wp_create_post( $dates );
	$dg    = bt_mcp_handle_wp_create_page( $dates );
	code( $dp, 'bt_mcp_date_conflict', 'content stack: post date pair refused' );
	code( $dg, 'bt_mcp_date_conflict', 'content stack: page date pair refused' );
	eq( $dp->get_error_message(), $dg->get_error_message(), 'content stack: date conflict message identical' );

	// Discussion values: same codes and messages.
	code( bt_mcp_handle_wp_create_post( array( 'title' => 'Talk', 'comment_status' => 'sometimes' ) ), 'bt_mcp_bad_comment_status', 'content stack: post discussion refused' );
	$bdg = bt_mcp_handle_wp_create_page( array( 'title' => 'Talk', 'comment_status' => 'sometimes' ) );
	code( $bdg, 'bt_mcp_bad_comment_status', 'content stack: page discussion refused' );
	eq( $bdg->get_error_message(), 'comment_status must be open or closed.', 'content stack: discussion message kept' );

	// Parent validation: cross-type parents refused with the type-specific message.
	code( bt_mcp_handle_wp_create_page( array( 'title' => 'Child', 'parent' => $post_id ) ), 'bt_mcp_bad_parent', 'content stack: page under a post refused' );
	$pp = bt_mcp_handle_wp_create_post( array( 'title' => 'Orphan', 'post_parent' => $page_id ) );
	code( $pp, 'bt_mcp_bad_parent', 'content stack: post under a page refused' );
	eq( $pp->get_error_message(), 'post_parent must be an existing post of the same type.', 'content stack: post parent message kept' );

	// Self-parent and trash-via-update refusals name the right tool.
	code( bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'parent' => $page_id ) ), 'bt_mcp_bad_parent', 'content stack: self parent refused' );
	$tp = bt_mcp_handle_wp_update_post( array( 'id' => $post_id, 'status' => 'trash' ) );
	$tg = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'status' => 'trash' ) );
	code( $tp, 'bt_mcp_use_delete', 'content stack: post trash-via-update refused' );
	code( $tg, 'bt_mcp_use_delete', 'content stack: page trash-via-update refused' );
	eq( $tp->get_error_message(), 'Cannot set status to "trash" here; use wp_delete_post.', 'content stack: post delete tool named' );
	eq( $tg->get_error_message(), 'Cannot set status to "trash" here; use wp_delete_page.', 'content stack: page delete tool named' );

	// Author validation and the clear-to-empty guard match on both paths.
	$ap = bt_mcp_handle_wp_create_post( array( 'title' => 'Mine', 'author' => 999 ) );
	$ag = bt_mcp_handle_wp_create_page( array( 'title' => 'Mine', 'author' => 999 ) );
	code( $ap, 'bt_mcp_bad_author', 'content stack: post author refused' );
	code( $ag, 'bt_mcp_bad_author', 'content stack: page author refused' );
	eq( $ap->get_error_message(), $ag->get_error_message(), 'content stack: author message identical' );
	$ep = bt_mcp_handle_wp_update_post( array( 'id' => $post_id, 'clear' => array( 'title', 'content', 'excerpt' ) ) );
	$eg = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'clear' => array( 'title', 'content', 'excerpt' ) ) );
	code( $ep, 'bt_mcp_empty_post', 'content stack: post clear-to-empty refused' );
	code( $eg, 'bt_mcp_empty_post', 'content stack: page clear-to-empty refused' );
	eq( $ep->get_error_message(), $eg->get_error_message(), 'content stack: empty-update message identical' );
}

function test_taxonomy_alias_equivalence() {
	bt_mcp_test_reset();
	$GLOBALS['caps']['manage_categories']  = true;
	$GLOBALS['object_caps']['edit_term']   = array( '*' => true );
	$GLOBALS['object_caps']['delete_term'] = array( '*' => true );
	$news = seed_term( array( 'name' => 'News', 'slug' => 'news', 'taxonomy' => 'category', 'count' => 3 ) );
	$tech = seed_term( array( 'name' => 'Tech', 'slug' => 'tech', 'taxonomy' => 'category', 'parent' => $news, 'count' => 1 ) );
	seed_term( array( 'name' => 'Empty', 'slug' => 'empty', 'taxonomy' => 'category', 'count' => 0 ) );
	$php = seed_term( array( 'name' => 'PHP', 'slug' => 'php', 'taxonomy' => 'post_tag', 'count' => 5 ) );

	// Get-one parity: the generic tool and each alias return the same row.
	$g = bt_mcp_handle_wp_get_term( array( 'taxonomy' => 'category', 'id' => $news ) );
	$c = bt_mcp_handle_wp_get_category( array( 'id' => $news ) );
	ok( is_array( $g ) && is_array( $c ), 'taxonomy: get-one succeeds on both paths' );
	eq( $c, $g, 'taxonomy: alias and generic return the same row' );
	$gs = bt_mcp_handle_wp_get_term( array( 'taxonomy' => 'category', 'slug' => 'tech' ) );
	$cs = bt_mcp_handle_wp_get_category( array( 'slug' => 'tech' ) );
	eq( $cs, $gs, 'taxonomy: slug lookup matches on both paths' );
	$gt = bt_mcp_handle_wp_get_term( array( 'taxonomy' => 'post_tag', 'id' => $php ) );
	$tt = bt_mcp_handle_wp_get_tag( array( 'id' => $php ) );
	eq( $tt, $gt, 'taxonomy: tag alias matches the generic row' );

	// Each path gates under its own tool name.
	ok( count_gate( 'wp_get_term' ) && count_gate( 'wp_get_category' ) && count_gate( 'wp_get_tag' ), 'taxonomy: every get path gates under its own name' );

	// Error parity: unknown taxonomy, missing term, and the legacy id-without-taxonomy lookup.
	code( bt_mcp_handle_wp_get_term( array( 'taxonomy' => 'nope', 'id' => $news ) ), 'bt_mcp_bad_taxonomy', 'taxonomy: unknown taxonomy 404s' );
	code( bt_mcp_handle_wp_get_term( array( 'taxonomy' => 'category', 'id' => 99999 ) ), 'bt_mcp_not_found', 'taxonomy: missing term 404s' );
	code( bt_mcp_handle_wp_get_category( array( 'id' => 99999 ) ), 'bt_mcp_not_found', 'taxonomy: alias missing term 404s' );
	$legacy = bt_mcp_handle_wp_get_term( array( 'id' => $php ) );
	eq( $legacy['taxonomy'], 'post_tag', 'taxonomy: id-only lookup still resolves the taxonomy' );
	eq( $legacy, $tt, 'taxonomy: id-only lookup matches the alias row' );

	// List parity: generic and alias rows match; only the result key differs.
	$terms = bt_mcp_handle_wp_list_terms( array( 'taxonomy' => 'category' ) );
	$cats  = bt_mcp_handle_wp_list_categories( array() );
	$tags  = bt_mcp_handle_wp_list_tags( array() );
	ok( is_array( $terms ) && is_array( $cats ) && is_array( $tags ), 'taxonomy: lists succeed on all paths' );
	eq( $cats['categories'], $terms['terms'], 'taxonomy: category rows equal the generic rows' );
	eq( $cats['total'], $terms['total'], 'taxonomy: category total equals the generic total' );
	eq( $tags['tags'], bt_mcp_handle_wp_list_terms( array( 'taxonomy' => 'post_tag' ) )['terms'], 'taxonomy: tag rows equal the generic rows' );
	$paged = bt_mcp_handle_wp_list_terms( array( 'taxonomy' => 'category', 'per_page' => 1, 'page' => 2 ) );
	$paged_alias = bt_mcp_handle_wp_list_categories( array( 'per_page' => 1, 'page' => 2 ) );
	eq( $paged_alias['categories'], $paged['terms'], 'taxonomy: paged rows match across paths' );
	eq( $paged['total_pages'], 3, 'taxonomy: honest page count' );

	// Fixed aliases refuse other taxonomies by name with the alias message.
	$refused = bt_mcp_handle_wp_list_categories( array( 'taxonomy' => 'post_tag' ) );
	code( $refused, 'bt_mcp_bad_taxonomy', 'taxonomy: category list refuses post_tag' );
	eq( $refused->get_error_message(), 'wp_list_categories lists the category taxonomy only; use wp_list_terms for post_tag.', 'taxonomy: refusal message kept' );
	code( bt_mcp_handle_wp_list_terms( array() ), 'bt_mcp_missing_args', 'taxonomy: generic list still requires taxonomy' );

	// Unknown-argument refusal keeps the legacy message shape and first-key order.
	$allowed  = array_merge( bt_mcp_tax_list_filters(), array( 'meta_key', 'meta_value', 'meta_compare' ) );
	$expected = 'Argument "bogus" is not supported by this tool. Supported: ' . implode( ', ', $allowed ) . '.';
	$unk      = bt_mcp_handle_wp_list_terms( array( 'taxonomy' => 'category', 'bogus' => 1, 'zzz' => 2 ) );
	code( $unk, 'bt_mcp_unsupported_arg', 'taxonomy: unknown list arg refused' );
	eq( $unk->get_error_message(), $expected, 'taxonomy: legacy unknown-arg message and first-key order kept' );

	// Create parity: generic and fixed alias share output shape; the alias pins its taxonomy.
	$created = bt_mcp_handle_wp_create_term( array( 'taxonomy' => 'category', 'name' => 'Generic' ) );
	ok( is_array( $created ) && true === $created['created'], 'taxonomy: generic create succeeds' );
	eq( $created['taxonomy'], 'category', 'taxonomy: generic create lands in the named taxonomy' );
	$aliased = bt_mcp_handle_wp_create_category( array( 'taxonomy' => 'post_tag', 'name' => 'Aliased' ) );
	ok( is_array( $aliased ) && true === $aliased['created'], 'taxonomy: alias create succeeds' );
	eq( $aliased['taxonomy'], 'category', 'taxonomy: alias pins its own taxonomy over the argument' );
	eq( array_keys( $aliased ), array_keys( $created ), 'taxonomy: create output shape matches' );
	code( bt_mcp_handle_wp_create_term( array( 'taxonomy' => 'category' ) ), 'bt_mcp_missing_args', 'taxonomy: create still needs a name' );
	code( bt_mcp_handle_wp_create_category( array() ), 'bt_mcp_missing_args', 'taxonomy: alias create still needs a name' );
	code( bt_mcp_handle_wp_create_term( array( 'taxonomy' => 'nope', 'name' => 'X' ) ), 'bt_mcp_bad_taxonomy', 'taxonomy: create unknown taxonomy refused' );

	// Flat-taxonomy parent rules: alias wording kept, shared check agrees on the code.
	$flat_alias  = bt_mcp_handle_wp_create_tag( array( 'name' => 'Flat', 'parent' => $news ) );
	$flat_shared = bt_mcp_handle_wp_create_term( array( 'taxonomy' => 'post_tag', 'name' => 'Flat2', 'parent' => $news ) );
	code( $flat_alias, 'bt_mcp_flat_taxonomy', 'taxonomy: tag alias refuses parents' );
	code( $flat_shared, 'bt_mcp_flat_taxonomy', 'taxonomy: shared check refuses tag parents' );
	eq( $flat_alias->get_error_message(), 'Tags are flat (post_tag has no hierarchy), so parent does not apply.', 'taxonomy: alias parent wording kept' );

	// Update parity: same edit through both paths, same no-op refusal.
	$u1 = seed_term( array( 'name' => 'Old One', 'slug' => 'old-one', 'taxonomy' => 'category' ) );
	$u2 = seed_term( array( 'name' => 'Old Two', 'slug' => 'old-two', 'taxonomy' => 'category' ) );
	$up_generic = bt_mcp_handle_wp_update_term( array( 'taxonomy' => 'category', 'id' => $u1, 'name' => 'New One' ) );
	$up_alias   = bt_mcp_handle_wp_update_category( array( 'id' => $u2, 'name' => 'New Two' ) );
	ok( is_array( $up_generic ) && true === $up_generic['updated'], 'taxonomy: generic update verifies' );
	ok( is_array( $up_alias ) && true === $up_alias['updated'], 'taxonomy: alias update verifies' );
	eq( $up_generic['changed'], $up_alias['changed'], 'taxonomy: alias and generic agree on changed' );
	eq( $up_generic['saved_fields']['name'], 'New One', 'taxonomy: generic update persists' );
	eq( $up_alias['saved_fields']['name'], 'New Two', 'taxonomy: alias update persists' );
	eq( $up_alias['taxonomy'], $up_generic['taxonomy'], 'taxonomy: update taxonomy matches' );
	code( bt_mcp_handle_wp_update_term( array( 'taxonomy' => 'category', 'id' => $u1 ) ), 'bt_mcp_no_fields', 'taxonomy: empty update refused' );
	code( bt_mcp_handle_wp_update_category( array( 'id' => $u2 ) ), 'bt_mcp_no_fields', 'taxonomy: alias empty update refused' );
	code( bt_mcp_handle_wp_update_term( array( 'taxonomy' => 'category', 'id' => $u1, 'parent' => $u1 ) ), 'bt_mcp_bad_parent', 'taxonomy: self parent refused' );

	// Delete parity: same output keys, term really gone on both paths.
	$d1 = seed_term( array( 'name' => 'Gone', 'slug' => 'gone-1', 'taxonomy' => 'category' ) );
	$d2 = seed_term( array( 'name' => 'Gone', 'slug' => 'gone-2', 'taxonomy' => 'category' ) );
	$del_generic = bt_mcp_handle_wp_delete_term( array( 'taxonomy' => 'category', 'id' => $d1 ) );
	$del_alias   = bt_mcp_handle_wp_delete_category( array( 'id' => $d2 ) );
	ok( true === $del_generic['deleted'] && true === $del_alias['deleted'], 'taxonomy: both delete paths report deleted' );
	eq( array_keys( $del_alias ), array_keys( $del_generic ), 'taxonomy: delete output shape matches' );
	ok( null === get_term( $d1, 'category' ) && null === get_term( $d2, 'category' ), 'taxonomy: deleted terms are gone' );
}

function test_args_validator_equivalence() {
	bt_mcp_test_reset();

	// Unknown names come back in send order, exactly as the old per-domain loops did.
	eq( bt_mcp_unknown_args( array( 'a' => 1, 'b' => 2, 'c' => 3 ), array( 'a', 'c' ) ), array( 'b' ), 'args: single unknown in send order' );
	eq( bt_mcp_unknown_args( array( 'z' => 1, 'y' => 2 ), array( 'ok' ) ), array( 'z', 'y' ), 'args: multiple unknowns keep order' );
	eq( bt_mcp_unknown_args( array( 'a' => 1 ), array( 'a' ) ), array(), 'args: clean request finds nothing' );

	// The 'accepts' message shape (appearance, media, revisions, system, ...).
	$accepts = bt_mcp_reject_unknown_args( array( 'x' => 1, 'y' => 2 ), array( 'ok' ), 'wp_tool' );
	code( $accepts, 'bt_mcp_unsupported_arg', 'args: accepts style refused' );
	eq( $accepts->get_error_message(), 'Unsupported argument(s): x, y. wp_tool accepts: ok.', 'args: accepts message kept' );

	// The 'for' message shape (plugins, site, users, abilities).
	$for = bt_mcp_reject_unknown_args( array( 'x' => 1 ), array( 'ok' ), 'wp_tool', 'for' );
	code( $for, 'bt_mcp_unsupported_arg', 'args: for style refused' );
	eq( $for->get_error_message(), 'Unsupported argument(s) for wp_tool: x. Accepted: ok.', 'args: for message kept' );

	// System's empty-allowlist wording and the plugins install hint ride along.
	$empty = bt_mcp_reject_unknown_args( array( 'x' => 1 ), array(), 'wp_tool', 'accepts', array(), '', 'no arguments' );
	eq( $empty->get_error_message(), 'Unsupported argument(s): x. wp_tool accepts: no arguments.', 'args: empty-allowlist wording kept' );
	$hint = bt_mcp_reject_unknown_args( array( 'path' => 1 ), array( 'slug' ), 'wp_tool', 'for', array( 'path' ), ' Use slug.' );
	eq( $hint->get_error_message(), 'Unsupported argument(s) for wp_tool: path. Accepted: slug. Use slug.', 'args: hint text kept' );
	$no_hint = bt_mcp_reject_unknown_args( array( 'other' => 1 ), array( 'slug' ), 'wp_tool', 'for', array( 'path' ), ' Use slug.' );
	eq( $no_hint->get_error_message(), 'Unsupported argument(s) for wp_tool: other. Accepted: slug.', 'args: hint stays silent without the trigger' );
	ok( true === bt_mcp_reject_unknown_args( array( 'slug' => 'x' ), array( 'slug' ), 'wp_tool' ), 'args: clean request passes' );

	// Thin-delegate parity: the taxonomy refuser reports through the shared helper.
	$allowed = bt_mcp_tax_list_filters();
	$refused = bt_mcp_tax_refuse_unknown( array( 'taxonomy' => 'category', 'bogus' => 1 ), $allowed );
	code( $refused, 'bt_mcp_unsupported_arg', 'args: taxonomy delegate refuses' );
	eq( $refused->get_error_message(), 'Argument "bogus" is not supported by this tool. Supported: ' . implode( ', ', $allowed ) . '.', 'args: delegate message matches' );
	ok( true === bt_mcp_tax_refuse_unknown( array( 'taxonomy' => 'category', 'id' => 1 ), $allowed ), 'args: delegate passes known args' );
}

function test_redact_union_equivalence() {
	bt_mcp_test_reset();

	// Union core: every historical vocabulary fires, plain fields stay visible.
	foreach ( array( 'password', 'passwd', 'pwd', 'secret', 'api_key', 'apikey', 'token', 'auth_token', 'auth_key', 'private_key', 'public_key', 'client_secret', 'consumer_key', 'license_key', 'webhook_secret', 'access_key', 'bearer', 'credential', 'passcode', 'authorization', 'otp_seed', 'db_pass', 'db_password', 'smtp_pass', 'user_pwd', 'admin_pass', 'session_key', 'recovery_code', 'account_key', 'masterkey', 'user_password' ) as $key ) {
		ok( bt_mcp_is_secret_key( $key ), 'redact: secret-looking key "' . $key . '"' );
	}
	foreach ( array( 'title', 'name', 'slug', 'count', 'description', 'post_title', 'author', 'category', 'status', '', 42 ) as $key ) {
		ok( ! bt_mcp_is_secret_key( $key ), 'redact: plain key ' . var_export( $key, true ) . ' stays visible' );
	}

	// The shared alternation drives the literal-context redactors.
	ok( 1 === preg_match( '/(' . bt_mcp_secret_key_alternation() . ')/i', 'api_key' ), 'redact: alternation matches api_key' );
	ok( 1 === preg_match( '/(' . bt_mcp_secret_key_alternation() . ')/i', 'client_secret' ), 'redact: alternation matches client_secret' );
	ok( 0 === preg_match( '/(' . bt_mcp_secret_key_alternation() . ')/i', 'title' ), 'redact: alternation ignores title' );

	// Masking behavior is untouched: the system redactor still keys off the shared test only.
	eq( bt_mcp_system_redact_value( 'hunter2', 'api_key' ), '[REDACTED]', 'redact: system redacts by secret key' );
	eq( bt_mcp_system_redact_value( 'hello', 'title' ), 'hello', 'redact: system keeps plain values' );
	$nested = bt_mcp_system_redact_value( array( 'token' => 'abc', 'title' => 'Hi' ) );
	eq( $nested, array( 'token' => '[REDACTED]', 'title' => 'Hi' ), 'redact: system redacts nested arrays by key' );
}

function test_moderate_alias_equivalence() {
	bt_mcp_test_reset();
	$post_id = seed_post( array() );
	$pair    = static function ( $status ) use ( $post_id ) {
		return array(
			seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => $status ) ),
			seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => $status ) ),
		);
	};
	$pick = static function ( $result ) {
		return array( $result['status'], $result['changed'], $result['previous_status'], $result['action'] );
	};

	// Every alias matches the action-parameterized tool on an identically-seeded comment.
	list( $a1, $a2 ) = $pair( '0' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $a1, 'action' => 'approve' ) ) ), $pick( bt_mcp_handle_wp_approve_comment( array( 'id' => $a2 ) ) ), 'moderate: approve matches' );
	list( $b1, $b2 ) = $pair( '0' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $b1, 'action' => 'approved' ) ) ), $pick( bt_mcp_handle_wp_approve_comment( array( 'id' => $b2 ) ) ), 'moderate: approved spelling matches' );
	list( $c1, $c2 ) = $pair( '1' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $c1, 'action' => 'hold' ) ) ), $pick( bt_mcp_handle_wp_unapprove_comment( array( 'id' => $c2 ) ) ), 'moderate: hold matches unapprove' );
	list( $d1, $d2 ) = $pair( '0' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $d1, 'action' => 'spam' ) ) ), $pick( bt_mcp_handle_wp_spam_comment( array( 'id' => $d2 ) ) ), 'moderate: spam matches' );
	list( $e1, $e2 ) = $pair( 'spam' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $e1, 'action' => 'unspam' ) ) ), $pick( bt_mcp_handle_wp_unspam_comment( array( 'id' => $e2 ) ) ), 'moderate: unspam matches' );
	list( $f1, $f2 ) = $pair( '0' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $f1, 'action' => 'trash' ) ) ), $pick( bt_mcp_handle_wp_trash_comment( array( 'id' => $f2 ) ) ), 'moderate: trash matches' );
	list( $g1, $g2 ) = $pair( 'trash' );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'id' => $g1, 'action' => 'untrash' ) ) ), $pick( bt_mcp_handle_wp_untrash_comment( array( 'id' => $g2 ) ) ), 'moderate: untrash matches' );

	// comment_id and id address the same comment.
	$h = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '0' ) );
	eq( $pick( bt_mcp_handle_wp_moderate_comment( array( 'comment_id' => $h, 'action' => 'spam' ) ) ), array( 'spam', true, 'hold', 'spam' ), 'moderate: comment_id works' );

	// The action allowlist: unknown verbs and delete keep their exact refusals.
	$held = seed_comment( array( 'comment_post_ID' => $post_id, 'comment_approved' => '0' ) );
	$bad  = bt_mcp_handle_wp_moderate_comment( array( 'id' => $held, 'action' => 'nuke' ) );
	code( $bad, 'bt_mcp_bad_action', 'moderate: unknown action refused' );
	eq( $bad->get_error_message(), 'action must be approve, hold, spam, unspam, trash or untrash.', 'moderate: allowlist message kept' );
	$del = bt_mcp_handle_wp_moderate_comment( array( 'id' => $held, 'action' => 'delete' ) );
	code( $del, 'bt_mcp_bad_action', 'moderate: delete refused' );
	eq( $del->get_error_message(), 'Moderation does not delete: use wp_delete_comment for a trash-or-delete with its own preview.', 'moderate: delete message kept' );
	code( bt_mcp_handle_wp_moderate_comment( array( 'id' => $held ) ), 'bt_mcp_bad_action', 'moderate: missing action refused' );
	code( bt_mcp_handle_wp_moderate_comment( array( 'id' => 99999, 'action' => 'approve' ) ), 'bt_mcp_not_found', 'moderate: unknown comment 404s' );

	// Gates stay per-tool: denying the new gate blocks only the new tool.
	$GLOBALS['gate_deny']['wp_moderate_comment'] = true;
	code( bt_mcp_handle_wp_moderate_comment( array( 'id' => $held, 'action' => 'approve' ) ), 'bt_mcp_forbidden', 'moderate: own gate enforced' );
	unset( $GLOBALS['gate_deny']['wp_moderate_comment'] );
	$still = bt_mcp_handle_wp_approve_comment( array( 'id' => $held ) );
	eq( $still['status'], 'approved', 'moderate: alias gate untouched by the new gate' );
	ok( count_gate( 'wp_moderate_comment' ) && count_gate( 'wp_approve_comment' ), 'moderate: both tools gate under their own names' );
}

/**
 * Content writes through Second Shift record `_edit_last` like wp-admin:
 * an Admin edit becomes trusted and a low-role edit stays outside.
 */
function test_last_editor_recorded() {
	bt_mcp_test_reset();
	$GLOBALS['users'][1]['roles'] = array( 'administrator' );
	$GLOBALS['users'][2]['roles'] = array( 'editor' );
	$GLOBALS['users'][7]          = array( 'ID' => 7, 'display_name' => 'Author', 'user_email' => 'author@example.test', 'roles' => array( 'author' ) );
	$page_id = seed_page( array( 'post_author' => 1, 'post_title' => 'Tool edit' ) );
	$GLOBALS['meta'][ $page_id ]['_edit_last'] = array( '7' );

	$GLOBALS['user_id'] = 1;
	$r = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'excerpt' => 'Admin edited via tool' ) );
	ok( is_array( $r ) && true === $r['updated'], 'admin page edit through tool succeeds' );
	eq( (int) get_post_meta( $page_id, '_edit_last', true ), 1, 'admin tool edit records Admin as last editor' );
	ok( ! BT_MCP_Registry::post_is_outside( $page_id ), 'page edited as Admin through tool becomes trusted' );

	$GLOBALS['user_id'] = 7;
	$r = bt_mcp_handle_wp_update_page( array( 'id' => $page_id, 'excerpt' => 'Low-role edited via tool' ) );
	ok( is_array( $r ) && true === $r['updated'], 'low-role page edit through tool succeeds' );
	eq( (int) get_post_meta( $page_id, '_edit_last', true ), 7, 'low-role tool edit records low-role last editor' );
	ok( BT_MCP_Registry::post_is_outside( $page_id ), 'page last edited by a low-role user stays outside' );
}
