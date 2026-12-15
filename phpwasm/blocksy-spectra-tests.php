<?php
/**
 * Blocksy + Spectra tools: functional tests under php-wasm 8.3.
 *
 * Real sources: bt-mcp-text, posts, precise-edit, block-tree and the
 * blocksy-spectra handlers. Stubs: b8-stubs.php + blocksy-spectra-stubs.php
 * (theme fixtures, Spectra seed registry, transient helpers). ok/eq/code are
 * defined in the stubs file, so they are not redefined here.
 */

function run_blockspec( $tool, $args = array() ) {
	$fn = 'bt_mcp_handle_' . $tool;
	return $fn( $args );
}

function blockspec_faq_single() {
	return bt_mcp_blockspec_seed_post( '<!-- wp:uagb/faq {"question":"Q?","columns":2} /-->' );
}

function blockspec_faq_saved() {
	return bt_mcp_blockspec_seed_post( '<!-- wp:uagb/faq {"question":"Q"} --><div class="uagb-faq">Q</div><!-- /wp:uagb/faq -->' );
}

function blockspec_faq_pair() {
	return bt_mcp_blockspec_seed_post( '<!-- wp:uagb/faq {"question":"One"} /--><!-- wp:uagb/faq {"question":"Two"} /-->' );
}

/* ------------------------------------------------------------------ */

function test_blockspec_status() {
	bt_mcp_blockspec_reset();

	$r = run_blockspec( 'wp_get_blocksy_status', array() );
	ok( ! is_wp_error( $r ), 'status ok' );
	eq( $r['blocksy_version'], '2.1.9', 'theme version read' );
	// WP_PLUGIN_DIR is undefined in the harness, so the Companion file scan
	// cannot run: version stays null and companion reads inactive.
	eq( $r['companion_version'], null, 'no companion scan without WP_PLUGIN_DIR' );
	eq( $r['companion_active'], false, 'companion inactive' );
	ok( false !== strpos( $r['theme_mods_note'], 'theme_mods_' ), 'theme-mods note names the option prefix' );
	eq( $r['active_extensions'], array(), 'no extensions active by default' );
	eq( count( $r['extensions'] ), 5, 'five filtered extras listed' );
	foreach ( $r['extensions'] as $row ) {
		ok( isset( $row['extension'] ) && array_key_exists( 'active', $row ), 'extension row shape' );
		eq( $row['active'], false, $row['extension'] . ' inactive' );
	}

	$r = run_blockspec( 'wp_get_blocksy_status', array( 'extensions' => false ) );
	ok( ! is_wp_error( $r ), 'extensions=false ok' );
	eq( $r['active_extensions'], array(), 'active list still returned' );
	ok( ! isset( $r['extensions'] ), 'full list omitted' );

	code( run_blockspec( 'wp_get_blocksy_status', array( 'nope' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown arg refused by name' );

	$GLOBALS['caps']['edit_theme_options'] = false;
	code( run_blockspec( 'wp_get_blocksy_status', array() ), 'bt_mcp_forbidden', 'status forbidden without the cap' );
	$GLOBALS['caps']['edit_theme_options'] = true;

	$GLOBALS['gate_deny']['wp_get_blocksy_status'] = true;
	code( run_blockspec( 'wp_get_blocksy_status', array() ), 'bt_mcp_forbidden', 'status gate denial' );
	unset( $GLOBALS['gate_deny']['wp_get_blocksy_status'] );
}

function test_blockspec_toggle() {
	bt_mcp_blockspec_reset();

	code( run_blockspec( 'wp_toggle_blocksy_extension', array() ), 'bt_mcp_missing_args', 'extension required' );
	code( run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent' ) ), 'bt_mcp_missing_args', 'enable required' );
	code( run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => array( 'x' ), 'enable' => true ) ), 'bt_mcp_missing_args', 'non-string extension refused' );
	code( run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent', 'enable' => true, 'demo' => 1 ) ), 'bt_mcp_unsupported_arg', 'no import arg exists' );

	$bad = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'nope', 'enable' => true ) );
	code( $bad, 'bt_mcp_unknown_extension', 'unknown slug refused' );
	ok( is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), 'cookies-consent' ), 'refusal names a valid slug' );

	// Dry run is the default: preview names the pending change, stores nothing.
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent', 'enable' => true ) );
	ok( ! is_wp_error( $r ), 'dry-run preview ok' );
	eq( $r['changed'], false, 'preview changes nothing' );
	eq( $r['would_change'], true, 'preview reports the pending change' );
	eq( $r['previous'], false, 'preview names the previous state' );
	ok( isset( $r['next_step'] ), 'preview tells the caller the next step' );
	eq( get_option( 'blocksy_active_extensions', array() ), array(), 'option untouched by preview' );

	// Real write, then read-back.
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent', 'enable' => true, 'dry_run' => false ) );
	ok( ! is_wp_error( $r ), 'enable ok' );
	eq( $r['changed'], true, 'enable changed' );
	eq( $r['applied'], true, 'enable applied' );
	eq( $r['stored'], true, 'stored reads back active' );
	eq( $r['verified'], true, 'read-back verified' );
	eq( $r['sha256_before'], hash( 'sha256', wp_json_encode( array() ) ), 'before hash honest' );
	eq( get_option( 'blocksy_active_extensions' ), array( 'cookies-consent' ), 'option written' );

	// Enabling twice is a no-op success; slugs compare case-insensitively.
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'Cookies-Consent', 'enable' => true, 'dry_run' => false ) );
	ok( ! is_wp_error( $r ), 'case-insensitive slug ok' );
	eq( $r['changed'], false, 'already active is a no-op' );
	eq( $r['would_change'], false, 'no-op reports no pending change' );

	// Loose truthy enable values are accepted the way a JSON client sends them.
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'trending', 'enable' => 'yes', 'dry_run' => false ) );
	ok( ! is_wp_error( $r ), 'string enable accepted' );
	eq( get_option( 'blocksy_active_extensions' ), array( 'cookies-consent', 'trending' ), 'second extension stored' );

	// Disable round-trips.
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent', 'enable' => false, 'dry_run' => false ) );
	ok( ! is_wp_error( $r ), 'disable ok' );
	eq( $r['changed'], true, 'disable changed' );
	eq( $r['stored'], false, 'stored reads back inactive' );
	eq( get_option( 'blocksy_active_extensions' ), array( 'trending' ), 'disable removed only its slug' );

	// Safe mode is preview-only even with dry_run false.
	$GLOBALS['bt_mcp_mode'] = 'safe';
	$r = run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'cookies-consent', 'enable' => true, 'dry_run' => false ) );
	code( $r, 'bt_mcp_safe_preview_only', 'safe mode refuses the write' );
	eq( get_option( 'blocksy_active_extensions' ), array( 'trending' ), 'safe mode stored nothing' );
	$GLOBALS['bt_mcp_mode'] = 'smart';

	$GLOBALS['gate_deny']['wp_toggle_blocksy_extension'] = true;
	code( run_blockspec( 'wp_toggle_blocksy_extension', array( 'extension' => 'x', 'enable' => true ) ), 'bt_mcp_forbidden', 'toggle gate denial' );
	unset( $GLOBALS['gate_deny']['wp_toggle_blocksy_extension'] );
}

function test_blockspec_census() {
	bt_mcp_blockspec_reset();

	$r = run_blockspec( 'wp_get_spectra_census', array() );
	ok( ! is_wp_error( $r ), 'census ok' );
	eq( $r['cached'], false, 'first call is live' );
	eq( $r['counts']['server_registered'], 2, 'two server-registered types' );
	eq( $r['counts']['js_only'], 2, 'two JS-only names' );
	eq( count( $r['server_registered'] ), 2, 'server rows present' );
	eq( $r['server_registered'][0]['name'], 'uagb/advanced-heading', 'sorted by name' );
	eq( $r['server_registered'][0]['title'], 'Advanced Heading', 'title carried' );
	eq( $r['server_registered'][0]['attrs_schema_keys'], array( 'level', 'title' ), 'schema keys listed' );
	eq( $r['server_registered'][1]['name'], 'uagb/faq', 'faq row present' );
	eq( count( $r['js_only'] ), 2, 'js rows present' );
	foreach ( $r['js_only'] as $row ) {
		ok( ! empty( $row['warning'] ), $row['name'] . ' carries a warning' );
		eq( $row['replace_pointer']['tool'], 'wp_update_post_blocks', $row['name'] . ' points at replace' );
		eq( $row['replace_pointer']['op'], 'replace', $row['name'] . ' replace op' );
	}

	$r2 = run_blockspec( 'wp_get_spectra_census', array() );
	ok( ! is_wp_error( $r2 ), 'second census ok' );
	eq( $r2['cached'], true, 'second call served from cache' );
	eq( $r2['counts'], $r['counts'], 'cached counts agree' );

	$r3 = run_blockspec( 'wp_get_spectra_census', array( 'refresh' => true ) );
	ok( ! is_wp_error( $r3 ), 'refresh ok' );
	eq( $r3['cached'], false, 'refresh rebuilds' );

	code( run_blockspec( 'wp_get_spectra_census', array( 'extra' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown census arg refused' );

	$GLOBALS['caps']['read'] = false;
	code( run_blockspec( 'wp_get_spectra_census', array() ), 'bt_mcp_forbidden', 'census forbidden without read' );
	$GLOBALS['caps']['read'] = true;
}

function test_blockspec_attrs_args() {
	bt_mcp_blockspec_reset();
	$id = blockspec_faq_single();

	code( run_blockspec( 'wp_update_spectra_attrs', array() ), 'bt_mcp_missing_id', 'id required' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => 999999, 'path' => '0', 'attrs' => array( 'columns' => 3 ) ) ), 'bt_mcp_not_found', 'missing post 404s' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'attrs' => array( 'columns' => 3 ) ) ), 'bt_mcp_missing_args', 'attrs without path refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0' ) ), 'bt_mcp_bad_op', 'path without attrs refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 3 ), 'blocks' => array() ) ), 'bt_mcp_bad_op', 'path and blocks together refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array() ) ), 'bt_mcp_bad_op', 'empty attrs refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => 'x' ) ), 'bt_mcp_bad_op', 'non-array attrs refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 3 ), 'extra' => 1 ) ), 'bt_mcp_unsupported_arg', 'unknown arg refused' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 3 ), 'expected_sha256' => 'x' ) ), 'bt_mcp_unsupported_arg', 'no expected-sha arg exists' );

	// Non-Spectra and JS-only names are refused before any schema work.
	$pid = bt_mcp_blockspec_seed_post( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $pid, 'path' => '0', 'attrs' => array( 'columns' => 3 ) ) ), 'bt_mcp_not_spectra_block', 'core block refused' );
	$jid = bt_mcp_blockspec_seed_post( '<!-- wp:uagb/table-of-contents {"headings":3} /-->' );
	$jr  = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $jid, 'path' => '0', 'attrs' => array( 'headings' => 4 ) ) );
	code( $jr, 'bt_mcp_js_only_block', 'JS-only name refused' );
	ok( is_wp_error( $jr ) && false !== strpos( $jr->get_error_message(), 'wp_update_post_blocks' ), 'JS refusal points at replace' );

	// Schema and type errors name the key and the declared keys.
	$bad = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'nosuchkey' => 1 ) ) );
	code( $bad, 'bt_mcp_bad_attr', 'unknown key refused' );
	ok( is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), 'Declared: question, answer, columns' ), 'refusal names declared keys' );
	$bad = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 'three' ) ) );
	code( $bad, 'bt_mcp_bad_attr', 'type mismatch refused' );
	ok( is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), 'expects integer' ), 'refusal names the expected type' );

	// Saved markup needs force.
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => blockspec_faq_saved(), 'path' => '0', 'attrs' => array( 'columns' => 2 ) ) ), 'bt_mcp_saved_markup', 'saved markup refuses without force' );

	// Nothing above wrote anything.
	eq( $GLOBALS['posts'][ $id ]['post_content'], '<!-- wp:uagb/faq {"question":"Q?","columns":2} /-->', 'refusals changed nothing' );

	$GLOBALS['gate_deny']['wp_update_spectra_attrs'] = true;
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 3 ) ) ), 'bt_mcp_forbidden', 'attrs gate denial' );
	unset( $GLOBALS['gate_deny']['wp_update_spectra_attrs'] );
}

function test_blockspec_attrs_write() {
	bt_mcp_blockspec_reset();
	$id     = blockspec_faq_single();
	$before = $GLOBALS['posts'][ $id ]['post_content'];

	// Dry run is the default: validation passes, nothing stored.
	$r = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 4 ) ) );
	ok( ! is_wp_error( $r ), 'dry run ok' );
	eq( $r['applied'], false, 'dry run applies nothing' );
	eq( $r['would_change'], true, 'dry run reports the pending change' );
	eq( $r['blocks'][0]['set'], array( 'columns' ), 'preview names the attribute' );
	eq( $GLOBALS['posts'][ $id ]['post_content'], $before, 'dry run stored nothing' );

	// Real write: set, delete via null, hashes, backup tokens, verified.
	$r = run_blockspec(
		'wp_update_spectra_attrs',
		array( 'id' => $id, 'path' => '0', 'attrs' => array( 'columns' => 4, 'answer' => null ), 'dry_run' => false )
	);
	ok( ! is_wp_error( $r ), 'write ok' );
	eq( $r['applied'], true, 'write applied' );
	eq( $r['blocks'][0]['set'], array( 'columns' ), 'set reported' );
	eq( $r['blocks'][0]['deleted'], array( 'answer' ), 'null deletes' );
	ok( ! empty( $r['blocks'][0]['backup_token'] ), 'backup token issued' );
	eq( $r['sha256_before'], hash( 'sha256', $before ), 'before hash honest' );
	$after = $GLOBALS['posts'][ $id ]['post_content'];
	eq( $r['sha256_after'], hash( 'sha256', $after ), 'after hash honest' );
	eq( $r['verified'], true, 'read-back verified' );
	ok( false !== strpos( $after, '"columns":4' ), 'new value in markup' );

	// Force path on saved markup.
	$sid = blockspec_faq_saved();
	$r   = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $sid, 'path' => '0', 'attrs' => array( 'columns' => 2 ), 'force' => true, 'dry_run' => false ) );
	ok( ! is_wp_error( $r ), 'force write ok' );
	eq( $r['applied'], true, 'force applied' );
	ok( false !== strpos( $GLOBALS['posts'][ $sid ]['post_content'], '<div class="uagb-faq">Q</div>' ), 'saved markup preserved' );

	// Multi-block: one bad entry aborts the whole call before anything writes.
	$mid    = blockspec_faq_pair();
	$before = $GLOBALS['posts'][ $mid ]['post_content'];
	$bad    = run_blockspec(
		'wp_update_spectra_attrs',
		array(
			'id'      => $mid,
			'blocks'  => array(
				array( 'path' => '0', 'attrs' => array( 'question' => 'Uno' ) ),
				array( 'path' => '1', 'attrs' => array( 'nosuchkey' => 1 ) ),
			),
			'dry_run' => false,
		)
	);
	code( $bad, 'bt_mcp_bad_attr', 'multi aborts on the bad block' );
	ok( is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), 'blocks[1]:' ), 'error names block 1' );
	eq( $GLOBALS['posts'][ $mid ]['post_content'], $before, 'all-or-nothing held' );

	// Multi-block write applies every block.
	$r = run_blockspec(
		'wp_update_spectra_attrs',
		array(
			'id'      => $mid,
			'blocks'  => array(
				array( 'path' => '0', 'attrs' => array( 'question' => 'Uno' ) ),
				array( 'path' => '1', 'attrs' => array( 'question' => 'Dos' ) ),
			),
			'dry_run' => false,
		)
	);
	ok( ! is_wp_error( $r ), 'multi write ok' );
	eq( count( $r['blocks'] ), 2, 'one result per block' );
	ok( false !== strpos( $GLOBALS['posts'][ $mid ]['post_content'], '"question":"Uno"' ), 'block 0 applied' );
	ok( false !== strpos( $GLOBALS['posts'][ $mid ]['post_content'], '"question":"Dos"' ), 'block 1 applied' );

	// Eleven blocks exceeds the cap.
	$many = array();
	for ( $i = 0; $i < 11; $i++ ) {
		$many[] = array( 'path' => '0', 'attrs' => array( 'question' => 'x' ) );
	}
	code( run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $mid, 'blocks' => $many ) ), 'bt_mcp_too_many_ops', 'eleven blocks refused' );

	// A read-back mismatch rolls back to the pre-write content.
	$GLOBALS['mangle_once']   = true;
	$GLOBALS['mangle_fields'] = array( 'post_content' );
	$rid                      = blockspec_faq_single();
	$before                   = $GLOBALS['posts'][ $rid ]['post_content'];
	$bad                      = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $rid, 'path' => '0', 'attrs' => array( 'columns' => 9 ), 'dry_run' => false ) );
	code( $bad, 'bt_mcp_rollback', 'mismatch rolls back' );
	eq( $GLOBALS['posts'][ $rid ]['post_content'], $before, 'rollback restored the original' );

	// Safe mode is preview-only even with dry_run false.
	$GLOBALS['bt_mcp_mode'] = 'safe';
	$said                   = blockspec_faq_single();
	$before                 = $GLOBALS['posts'][ $said ]['post_content'];
	$bad                    = run_blockspec( 'wp_update_spectra_attrs', array( 'id' => $said, 'path' => '0', 'attrs' => array( 'columns' => 5 ), 'dry_run' => false ) );
	code( $bad, 'bt_mcp_safe_preview_only', 'safe mode refuses the write' );
	eq( $GLOBALS['posts'][ $said ]['post_content'], $before, 'safe mode stored nothing' );
	$GLOBALS['bt_mcp_mode'] = 'smart';
}

function test_blockspec_capture() {
	bt_mcp_blockspec_reset();
	$c = bt_mcp_capture_blocksy_extension( array( 'extension' => 'trending', 'enable' => true ) );
	eq( $c['hint']['tool'], 'wp_toggle_blocksy_extension', 'capture names its tool' );
	eq( $c['hint']['args']['extension'], 'trending', 'capture keeps the slug' );
	eq( $c['hint']['args']['enable'], false, 'capture inverts enable' );
	eq( $c['hint']['args']['dry_run'], false, 'capture replays as a write' );
	eq( $c['state'], array( BT_MCP_BLOCKSY_EXTENSIONS_OPTION => array() ), 'capture snapshots the option' );
}
