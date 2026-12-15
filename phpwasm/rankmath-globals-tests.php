<?php
/**
 * Rank Math globals: functional tests under php-wasm 8.3.
 *
 * Real sources: catalog, capabilities, audit, registry, undo, queue,
 * bt-mcp-args.php and class-bt-mcp-handlers-rankmath-globals.php.
 * Stubs: b9-stubs.php + rankmath-globals-stubs.php.
 *
 * Phase 1 (T1.1-T1.3): host-to-network mapping and the newline-separated
 * storage shape Rank Math actually reads.
 * Phase 2 (T2.1-T2.2): the pt_* rich-snippet / article-type allowlist.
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
/* T1.1 / T1.2 / T1.3 — profile network mapping and storage shape      */
/* ------------------------------------------------------------------ */

function test_rm_network_map() {
	$map = array(
		'x.com'          => 'x',
		'twitter.com'    => 'twitter',
		'facebook.com'   => 'facebook',
		'www.facebook.com' => 'facebook',
		'm.facebook.com' => 'facebook',
		'www.instagram.com' => 'instagram',
		'youtube.com'    => 'youtube',
		'www.linkedin.com' => 'linkedin',
		'pinterest.com'  => 'pinterest',
		'tiktok.com'     => 'tiktok',
		'tumblr.com'     => 'tumblr',
		'vimeo.com'      => 'vimeo',
		'reddit.com'     => 'reddit',
		'threads.net'    => 'threads',
		'github.com'     => 'github',
		'X.COM'          => 'x',
	);
	foreach ( $map as $host => $network ) {
		eq( bt_mcp_social_network_for_host( $host ), $network, 'host ' . $host . ' maps to ' . $network );
	}
	foreach ( array( 'xx.com', 'x.com.evil.test', 'example.com', '' ) as $host ) {
		eq( bt_mcp_social_network_for_host( $host ), '', 'host ' . var_export( $host, true ) . ' is refused' );
	}
}

function test_rm_profiles_storage() {
	bt_mcp_rankmath_test_reset( array() );

	// URL input derives the network from the host, and stores one URL per line.
	$cases = array(
		'https://x.com/bmtrnavsky'       => 'x',
		'https://www.x.com/a'            => 'x',
		'https://twitter.com/a'          => 'twitter',
		'https://www.linkedin.com/in/a'  => 'linkedin',
		'https://m.facebook.com/a'       => 'facebook',
	);
	foreach ( $cases as $url => $network ) {
		$clean = bt_mcp_rankmath_validate( 'social_additional_profiles', array( $url ) );
		if ( ! noerr( $clean, 'profile ' . $url . ' is accepted' ) ) {
			continue;
		}
		eq( $clean, $url, 'profile ' . $url . ' stores the URL as a bare string' );
		$parsed = bt_mcp_rankmath_profiles_parse( $clean );
		noerr( $parsed, 'stored profiles parse for ' . $url );
		if ( ! is_wp_error( $parsed ) ) {
			eq( $parsed[0]['network'], $network, 'stored profile ' . $url . ' reports network ' . $network );
		}
	}

	// Unknown or lookalike hosts are refused, not guessed.
	code( bt_mcp_rankmath_validate( 'social_additional_profiles', array( 'https://xx.com/a' ) ), 'bt_mcp_bad_value', 'xx.com refused' );
	code( bt_mcp_rankmath_validate( 'social_additional_profiles', array( 'https://x.com.evil.test/a' ) ), 'bt_mcp_bad_value', 'x.com.evil.test refused' );

	// An explicit network is normalized and accepted; storage stays URL-only,
	// because Rank Math persists nothing else for this field.
	$clean = bt_mcp_rankmath_validate( 'social_additional_profiles', array( array( 'network' => 'X', 'url' => 'https://example.com/a' ) ) );
	if ( noerr( $clean, 'explicit network X accepted' ) ) {
		eq( $clean, 'https://example.com/a', 'explicit network stores the URL' );
	}
	code( bt_mcp_rankmath_validate( 'social_additional_profiles', array( array( 'network' => 'myspace2', 'url' => 'https://x.com/a' ) ) ), 'bt_mcp_bad_value', 'unknown explicit network refused' );

	// Multiple URLs keep their order, one per line.
	$clean = bt_mcp_rankmath_validate( 'social_additional_profiles', array( 'https://x.com/a', 'https://www.linkedin.com/in/b' ) );
	if ( noerr( $clean, 'two URLs accepted' ) ) {
		eq( $clean, "https://x.com/a\nhttps://www.linkedin.com/in/b", 'two URLs join with a newline in order' );
	}

	// Duplicates are deduped.
	$clean = bt_mcp_rankmath_validate( 'social_additional_profiles', array( 'https://x.com/a', 'https://x.com/a' ) );
	if ( noerr( $clean, 'duplicate URLs accepted' ) ) {
		eq( $clean, 'https://x.com/a', 'duplicate URLs dedupe to one line' );
	}

	// Garbage rows are still refused.
	code( bt_mcp_rankmath_validate( 'social_additional_profiles', array( array( 'network' => 'x' ) ) ), 'bt_mcp_bad_value', 'row without url refused' );
	code( bt_mcp_rankmath_validate( 'social_additional_profiles', array( 'not-a-url' ) ), 'bt_mcp_bad_value', 'bare text refused' );
}

function test_rm_profiles_roundtrip() {
	$text = "https://x.com/bmtrnavsky\nhttps://www.linkedin.com/in/bt";
	bt_mcp_rankmath_test_reset( array( 'social_additional_profiles' => $text ) );

	$out = bt_mcp_handle_wp_get_rankmath_globals( array( 'fields' => array( 'social_additional_profiles' ) ) );
	noerr( $out, 'get returns the stored profiles string' );
	eq( $out['settings']['social_additional_profiles'], $text, 'stored string round-trips byte-for-byte' );
	eq( $out['profiles'], array(
		array( 'network' => 'x', 'url' => 'https://x.com/bmtrnavsky' ),
		array( 'network' => 'linkedin', 'url' => 'https://www.linkedin.com/in/bt' ),
	), 'get also returns the parsed profiles list' );

	// Apply through the handler: the same string is written and read back.
	bt_mcp_rankmath_test_reset( array() );
	$out = bt_mcp_handle_wp_update_rankmath_globals( array(
		'social_additional_profiles' => array( 'https://x.com/bmtrnavsky' ),
		'dry_run'                    => false,
	) );
	noerr( $out, 'apply writes social_additional_profiles' );
	eq( $out['saved']['social_additional_profiles'], 'https://x.com/bmtrnavsky', 'apply reports the stored string' );
	eq( bt_mcp_rankmath_test_stored()['social_additional_profiles'], 'https://x.com/bmtrnavsky', 'option row holds the string, not an array' );

	// A legacy {network,url} array already stored is read without error and
	// normalizes to the canonical string, so a read-back never mismatches.
	bt_mcp_rankmath_test_reset( array(
		'social_additional_profiles' => array(
			array( 'network' => 'x', 'url' => 'https://x.com/a' ),
			array( 'network' => 'linkedin', 'url' => 'https://www.linkedin.com/in/b' ),
		),
	) );
	$out = bt_mcp_handle_wp_get_rankmath_globals( array( 'fields' => array( 'social_additional_profiles' ) ) );
	noerr( $out, 'legacy array read does not error' );
	eq( $out['settings']['social_additional_profiles'], "https://x.com/a\nhttps://www.linkedin.com/in/b", 'legacy array reads as the canonical string' );
	eq( count( $out['profiles'] ), 2, 'legacy array parses to two profiles' );

	// The undo shape for an absent key: null removes the key, it does not
	// leave an empty string behind (so an apply→undo cycle is byte-exact).
	bt_mcp_rankmath_test_reset( array( 'social_additional_profiles' => 'https://x.com/a' ) );
	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'values' => array( 'social_additional_profiles' => null ), 'dry_run' => false ) );
	noerr( $out, 'null restores an absent key' );
	ok( ! array_key_exists( 'social_additional_profiles', bt_mcp_rankmath_test_stored() ), 'null removes the key instead of storing an empty string' );
	$out = bt_mcp_handle_wp_get_rankmath_globals( array( 'fields' => array( 'social_additional_profiles' ) ) );
	eq( $out['settings']['social_additional_profiles'], null, 'removed key reads as null' );
	eq( $out['profiles'], array(), 'removed key parses to no profiles' );

	// null on an already absent key is a no-op, not a change.
	bt_mcp_rankmath_test_reset( array() );
	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'values' => array( 'social_additional_profiles' => null ), 'dry_run' => false ) );
	noerr( $out, 'null on an absent key returns' );
	eq( $out['changed'], false, 'null on an absent key changes nothing' );
	ok( ! array_key_exists( 'social_additional_profiles', bt_mcp_rankmath_test_stored() ), 'null on an absent key does not create it' );

	// Empty is a valid target state (a cleared textarea / an undo restore).
	bt_mcp_rankmath_test_reset( array( 'social_additional_profiles' => 'https://x.com/a' ) );
	eq( bt_mcp_rankmath_validate( 'social_additional_profiles', '' ), '', 'empty string clears the field' );
	eq( bt_mcp_rankmath_validate( 'social_additional_profiles', array() ), '', 'empty list clears the field' );
	eq( bt_mcp_rankmath_profiles_parse( '' ), array(), 'empty string parses to no profiles' );

	// Dry run writes nothing.
	bt_mcp_rankmath_test_reset( array( 'social_additional_profiles' => 'https://x.com/old' ) );
	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'social_additional_profiles' => array( 'https://x.com/new' ) ) );
	noerr( $out, 'dry run returns' );
	eq( $out['dry_run'], true, 'dry run defaults to true' );
	eq( $out['would_change'], array( 'social_additional_profiles' ), 'dry run names the changed field' );
	eq( bt_mcp_rankmath_test_stored()['social_additional_profiles'], 'https://x.com/old', 'dry run wrote nothing' );
}

/* ------------------------------------------------------------------ */
/* Phase 2 — pt_* schema defaults (T2.1)                               */
/* ------------------------------------------------------------------ */

function test_rm_pt_fields() {
	bt_mcp_rankmath_test_reset( array( 'pt_page_default_rich_snippet' => 'article' ) );
	$fields = bt_mcp_rankmath_fields();
	$rich   = array( 'off', 'article', 'book', 'course', 'event', 'jobposting', 'music', 'product', 'recipe', 'restaurant', 'video', 'person', 'service', 'software' );
	$types  = array( 'Article', 'BlogPosting', 'NewsArticle' );

	foreach ( array( 'pt_page_default_rich_snippet', 'pt_post_default_rich_snippet' ) as $field ) {
		ok( isset( $fields[ $field ] ), $field . ' is allowlisted' );
		if ( ! isset( $fields[ $field ] ) ) {
			continue;
		}
		eq( $fields[ $field ]['type'], 'enum', $field . ' is an enum' );
		eq( $fields[ $field ]['values'], $rich, $field . ' carries the Rank Math value list' );
		foreach ( array( 'off', 'article', 'product' ) as $value ) {
			eq( bt_mcp_rankmath_validate( $field, $value ), $value, $field . ' accepts ' . $value );
		}
		code( bt_mcp_rankmath_validate( $field, 'review' ), 'bt_mcp_bad_value', $field . ' refuses review (not shipped)' );
		code( bt_mcp_rankmath_validate( $field, 'nonsense' ), 'bt_mcp_bad_value', $field . ' refuses nonsense' );
	}
	foreach ( array( 'pt_page_default_article_type', 'pt_post_default_article_type' ) as $field ) {
		ok( isset( $fields[ $field ] ), $field . ' is allowlisted' );
		if ( ! isset( $fields[ $field ] ) ) {
			continue;
		}
		eq( $fields[ $field ]['values'], $types, $field . ' carries the exact-case type list' );
		eq( bt_mcp_rankmath_validate( $field, 'BlogPosting' ), 'BlogPosting', $field . ' accepts BlogPosting' );
		code( bt_mcp_rankmath_validate( $field, 'article' ), 'bt_mcp_bad_value', $field . ' is case sensitive' );
	}

	// No CPT wildcard: a product/default sweep is not reachable.
	ok( ! isset( $fields['pt_product_default_rich_snippet'] ), 'pt_product_default_rich_snippet is not allowlisted' );

	// A bad enum writes nothing and leaves the row byte-identical.
	$before = bt_mcp_rankmath_test_stored();
	$out    = bt_mcp_handle_wp_update_rankmath_globals( array( 'pt_page_default_rich_snippet' => 'nonsense', 'dry_run' => false ) );
	code( $out, 'bt_mcp_bad_value', 'bad enum refused by the update tool' );
	eq( bt_mcp_rankmath_test_stored(), $before, 'bad enum wrote nothing' );

	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'values' => array( 'pt_product_default_rich_snippet' => 'off' ), 'dry_run' => false ) );
	code( $out, 'bt_mcp_unknown_field', 'unknown CPT key refused inside values' );
	eq( bt_mcp_rankmath_test_stored(), $before, 'unknown CPT key wrote nothing' );

	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'pt_product_default_rich_snippet' => 'off', 'dry_run' => false ) );
	code( $out, 'bt_mcp_unsupported_arg', 'unknown CPT key refused as a top-level arg' );

	// The fix path: dry run then apply moves page schema off, posts stay article.
	bt_mcp_rankmath_test_reset( array( 'pt_page_default_rich_snippet' => 'article', 'pt_page_default_article_type' => 'BlogPosting', 'pt_post_default_rich_snippet' => 'article', 'pt_post_default_article_type' => 'BlogPosting' ) );
	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'values' => array( 'pt_page_default_rich_snippet' => 'off' ) ) );
	noerr( $out, 'dry run accepts the page fix' );
	eq( $out['dry_run'], true, 'page fix dry run defaults to true' );
	eq( $out['would_change'], array( 'pt_page_default_rich_snippet' ), 'dry run diff is only the page key' );
	eq( bt_mcp_rankmath_test_stored()['pt_page_default_rich_snippet'], 'article', 'page fix dry run wrote nothing' );

	$out = bt_mcp_handle_wp_update_rankmath_globals( array( 'values' => array( 'pt_page_default_rich_snippet' => 'off' ), 'dry_run' => false ) );
	noerr( $out, 'page fix applies' );
	eq( $out['saved']['pt_page_default_rich_snippet'], 'off', 'page rich snippet is off after apply' );
	eq( $out['saved']['pt_post_default_rich_snippet'], 'article', 'post rich snippet is untouched' );
	eq( bt_mcp_rankmath_test_stored()['pt_page_default_rich_snippet'], 'off', 'option row carries off' );

	// T2.3: the catalog advertises the new coverage (and the absence of CPTs).
	$catalog = bt_mcp_get_tool_catalog();
	ok( false !== strpos( $catalog['wp_update_rankmath_globals']['description'], 'pt_page_default_rich_snippet' ), 'update description names the page schema keys' );
	ok( false !== strpos( $catalog['wp_update_rankmath_globals']['description'], 'no CPT wildcard' ), 'update description scopes to page/post' );
	ok( false !== strpos( $catalog['wp_get_rankmath_globals']['description'], 'page/post schema defaults' ), 'get description names the page/post schema defaults' );

	// The get schema advertises the new fields.
	$out = bt_mcp_handle_wp_get_rankmath_globals( array( 'fields' => array( 'pt_page_default_rich_snippet', 'pt_post_default_article_type' ) ) );
	noerr( $out, 'get returns the pt_* fields' );
	ok( isset( $out['fields']['pt_page_default_rich_snippet']['values'] ), 'get schema lists the rich-snippet values' );
	ok( isset( $out['fields']['pt_post_default_article_type']['values'] ), 'get schema lists the article-type values' );
}
