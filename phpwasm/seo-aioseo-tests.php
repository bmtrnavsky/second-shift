<?php
/**
 * AIOSEO write-path tests for wp_update_seo_meta (php-wasm 8.3).
 * Appended after seo-harness.php + the SEO handlers by runner.js.
 * Variants: aioseo (fake model API installed) and aioseo-noapi (constant only).
 */

function aioseo_reset() {
	reset_state();
	$GLOBALS['aioseo_posts']      = array();
	$GLOBALS['aioseo_saves']      = array();
	$GLOBALS['aioseo_save_error'] = null;
	$GLOBALS['actions']           = array();
	$GLOBALS['caps']              = array( '*' );
}

/**
 * ------------------------------------------- aioseo with model API (write)
 */
function test_aioseo_write() {
	aioseo_reset();
	ok( true === bt_mcp_seo_aioseo_api(), 'aioseo: model API detected' );

	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'aioseo' === $r['plugin'], 'aioseo get: provider detected', $r['plugin'] ?? '' );
	ok( false !== strpos( $r['note'], 'aioseo_posts' ), 'aioseo get: note names the authoritative table' );
	ok( false === $r['noindex'] && '' === $r['title'], 'aioseo get: empty model reads as defaults' );

	// title / description / focus_keyword in one savePost call.
	$r = bt_mcp_handle_wp_update_seo_meta(
		array(
			'post_id'       => 10,
			'title'         => 'A AIOSEO Title',
			'description'   => 'A AIOSEO description.',
			'focus_keyword' => 'mcp wordpress',
		)
	);
	ok( ! is_wp_error( $r ), 'aioseo update: success', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 1 === count( $GLOBALS['aioseo_saves'] ), 'aioseo update: exactly one savePost call' );
	$data = $GLOBALS['aioseo_saves'][0] ?? array();
	ok( array( 'title', 'description', 'focus_keyword', 'keyphrases' ) === array_keys( $data ), 'aioseo update: $data keys mapped', implode( ',', array_keys( $data ) ) );
	ok( 'mcp wordpress' === ( $data['keyphrases']['focus']['keyphrase'] ?? '' ), 'aioseo update: legacy keyphrases kept in sync' );
	$row = $GLOBALS['aioseo_posts'][10];
	ok( 'A AIOSEO Title' === $row['title'] && 'A AIOSEO description.' === $row['description'] && 'mcp wordpress' === $row['focus_keyword'], 'aioseo update: model columns written' );
	foreach ( array( 'title', 'description', 'focus_keyword' ) as $f ) {
		ok( true === $r['fields'][ $f ]['verified'], "aioseo update: {$f} verified" );
		ok( '' === $r['fields'][ $f ]['before'], "aioseo update: {$f} before read from model" );
	}
	ok( true === $r['verified'] && 'aioseo' === $r['plugin'], 'aioseo update: overall verified' );
	ok( 'A AIOSEO Title' === $GLOBALS['meta'][10]['_aioseo_title'], 'aioseo update: AIOSEO mirrored _aioseo_title itself' );
	ok( ! isset( $GLOBALS['meta'][10]['_aioseo_focus_keyphrase'] ), 'aioseo update: no direct protected postmeta write' );
	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'A AIOSEO Title' === $read['title'] && 'mcp wordpress' === $read['focus_keyword'], 'aioseo update: get == written' );

	// Sanitization matches updatePosts (sanitize_text_field strips tags).
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => '<b>Bold</b> <script>x</script>title' ) );
	ok( 'Bold xtitle' === $GLOBALS['aioseo_posts'][10]['title'], 'aioseo sanitize: tags stripped', var_export( $GLOBALS['aioseo_posts'][10]['title'], true ) );
	ok( true === $r['fields']['title']['verified'], 'aioseo sanitize: sanitized value verified' );

	// Backslashes survive in the model (the authoritative read).
	$hard = 'C:\\temp "quoted" — dash';
	$r    = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => $hard ) );
	ok( $hard === $GLOBALS['aioseo_posts'][10]['title'] && true === $r['fields']['title']['verified'], 'aioseo: backslash title verified from model' );

	// noindex true -> robots_default off + robots_noindex on.
	$GLOBALS['aioseo_saves'] = array();
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => true ) );
	ok( array( 'default' => false, 'noindex' => true ) === ( $GLOBALS['aioseo_saves'][0] ?? null ), 'aioseo noindex: default=false + noindex=true sent' );
	ok( false === $GLOBALS['aioseo_posts'][10]['robots_default'] && true === $GLOBALS['aioseo_posts'][10]['robots_noindex'], 'aioseo noindex: model robots columns' );
	ok( false === $r['fields']['noindex']['before'] && true === $r['fields']['noindex']['verified'], 'aioseo noindex: before false, verified true' );
	ok( ! isset( $GLOBALS['meta'][10]['_aioseo_noindex'] ), 'aioseo noindex: no _aioseo_noindex postmeta write' );
	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( true === $read['noindex'], 'aioseo noindex: get reports true' );

	// noindex false -> only noindex=false, robots_default untouched.
	$GLOBALS['aioseo_saves'] = array();
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => false ) );
	ok( array( 'noindex' => false ) === ( $GLOBALS['aioseo_saves'][0] ?? null ), 'aioseo noindex false: only noindex sent' );
	ok( false === $GLOBALS['aioseo_posts'][10]['robots_noindex'] && true === $r['fields']['noindex']['verified'], 'aioseo noindex false: verified' );

	// Effective noindex: robots_noindex alone is ignored while robots_default is on.
	$GLOBALS['aioseo_posts'][12] = array(
		'post_id'        => 12,
		'title'          => null,
		'description'    => null,
		'focus_keyword'  => null,
		'keyphrases'     => null,
		'robots_default' => true,
		'robots_noindex' => true,
	);
	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 12 ) );
	ok( false === $read['noindex'], 'aioseo noindex: robots_default on means not noindexed' );

	// Clearing a field stores null, reads back ''.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'description' => '' ) );
	ok( null === $GLOBALS['aioseo_posts'][10]['description'] && true === $r['fields']['description']['verified'], 'aioseo clear: description nulled + verified' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'focus_keyword' => '' ) );
	ok( null === $GLOBALS['aioseo_posts'][10]['focus_keyword'] && '' === $r['fields']['focus_keyword']['saved'] && true === $r['fields']['focus_keyword']['verified'], 'aioseo clear: focus_keyword nulled + verified' );

	// Title equal to AIOSEO's default format is nulled by AIOSEO -> honest unverified.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => $GLOBALS['aioseo_default_title'], 'description' => 'kept' ) );
	ok( ! is_wp_error( $r ) && false === $r['fields']['title']['verified'] && false === $r['verified'], 'aioseo default-format title: verified false' );
	ok( isset( $r['warnings'][0] ) && false !== strpos( $r['warnings'][0], 'default format' ), 'aioseo default-format title: specific warning' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => $GLOBALS['aioseo_default_title'] ) );
	ok( 'bt_mcp_seo_write_failed' === err_code( $r ), 'aioseo default-format title alone: write_failed (0 verified)' );

	// focus_keyword over AIOSEO's varchar(255) refused before any save.
	$GLOBALS['aioseo_saves'] = array();
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'focus_keyword' => str_repeat( 'k', 256 ) ) );
	ok( 'bt_mcp_value_too_large' === err_code( $r ) && array() === $GLOBALS['aioseo_saves'], 'aioseo: 256-char focus_keyword refused, nothing saved' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'focus_keyword' => str_repeat( 'k', 255 ) ) );
	ok( ! is_wp_error( $r ) && true === $r['fields']['focus_keyword']['verified'], 'aioseo: 255-char focus_keyword accepted' );

	// Validation runs before the save: a bad noindex leaves the title unsaved.
	$GLOBALS['aioseo_saves'] = array();
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'half', 'noindex' => '2' ) );
	ok( 'bt_mcp_unsupported_value' === err_code( $r ) && array() === $GLOBALS['aioseo_saves'], 'aioseo: invalid value -> no half-written save' );

	// og_title is not routed for AIOSEO -> unsupported_fields.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'ok', 'og_title' => 'x' ) );
	ok( ! is_wp_error( $r ) && array( 'og_title' ) === $r['unsupported_fields'], 'aioseo: og_title reported unsupported' );

	// Slug alongside AIOSEO fields.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'with slug', 'slug' => 'new-slug' ) );
	ok( 'new-slug' === $GLOBALS['posts'][10]->post_name && true === $r['verified'], 'aioseo: slug + title together' );

	// savePost failure surfaces as 500.
	$GLOBALS['aioseo_save_error'] = 'Duplicate entry';
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'boom' ) );
	ok( 'bt_mcp_seo_write_failed' === err_code( $r ) && 500 === $r->get_error_data()['status'], 'aioseo: savePost error -> 500' );
	$GLOBALS['aioseo_save_error'] = null;

	// Caps: AIOSEO cap required on top of edit_post, and vice versa.
	$GLOBALS['aioseo_saves'] = array();
	$GLOBALS['caps']         = array( 'edit_post', 'edit_post_meta' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'nope' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ) && false !== strpos( $r->get_error_message(), 'aioseo_page_general_settings' ), 'aioseo caps: missing aioseo_page_general_settings refused' );
	$GLOBALS['caps'] = array( 'aioseo_page_general_settings' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'nope' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'aioseo caps: missing edit_post refused' );
	ok( array() === $GLOBALS['aioseo_saves'], 'aioseo caps: denied calls never reached savePost' );
	$GLOBALS['caps'] = array( 'edit_post', 'aioseo_page_general_settings' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'allowed' ) );
	ok( ! is_wp_error( $r ) && true === $r['verified'], 'aioseo caps: edit_post + aioseo cap is enough (no edit_post_meta needed)' );

	$last = end( $GLOBALS['actions'] );
	ok( is_array( $last ) && 'bt_mcp_seo_meta_updated' === $last[0] && 'aioseo' === $last[3], 'aioseo: bt_mcp_seo_meta_updated fired with provider' );
}

/**
 * ---------------------------------- aioseo without model API (fallback)
 */
function test_aioseo_fallback() {
	aioseo_reset();
	ok( false === bt_mcp_seo_aioseo_api(), 'aioseo fallback: no model API' );
	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'aioseo' === $r['plugin'] && false !== strpos( $r['note'], 'not loaded' ), 'aioseo fallback: detected, note says API not loaded' );

	// Protected-meta refusal stays (core refuses _aioseo_* for every role on real WP).
	$GLOBALS['caps'] = array( 'edit_post' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'x' ) );
	ok( 'bt_mcp_protected_meta' === err_code( $r ), 'aioseo fallback: protected-meta refusal kept' );
	ok( ! isset( $GLOBALS['meta'][10]['_aioseo_title'] ), 'aioseo fallback: refused write wrote nothing' );

	// noindex has no meta key in the gate, so the legacy postmeta path still runs.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => true ) );
	ok( '1' === ( $GLOBALS['meta'][10]['_aioseo_noindex'] ?? null ), 'aioseo fallback: noindex via _aioseo_noindex postmeta' );
}
