<?php
/**
 * Functional tests for the B7 cache + diagnostics handlers (php-wasm 8.3).
 *
 * Each group drives the real handler functions with decoded MCP arguments and
 * asserts the refusals, both gates, the purge layers, the allowlist, the cron
 * semantics and the audit scoping. No WordPress: see system-stubs.php.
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

function layer_of( $reply, $id ) {
	foreach ( (array) $reply['layers'] as $layer ) {
		if ( $layer['id'] === $id ) {
			return $layer;
		}
	}
	return null;
}

function statuses( $reply ) {
	$out = array();
	foreach ( (array) $reply['layers'] as $layer ) {
		$out[ $layer['id'] ] = $layer['status'];
	}
	return $out;
}

function add_litespeed() {
	$noop = static function () {};
	$GLOBALS['actions']['litespeed_purge'][10][]      = $noop;
	$GLOBALS['actions']['litespeed_purge_post'][10][] = $noop;
	$GLOBALS['actions']['litespeed_purge_url'][10][]  = $noop;
}

function add_cron_event( $ts, $hook, $args, $schedule = false, $interval = 0 ) {
	$key = md5( serialize( $args ) );
	$GLOBALS['cron'][ $ts ][ $hook ][ $key ] = array(
		'schedule' => $schedule,
		'args'     => $args,
		'interval' => $interval,
	);
	return $key;
}

/* ---------------------------------------------------------------- args */

function test_args() {
	harness_reset();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'force' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: clear_cache refuses an unknown argument' );
	ok( false !== strpos( $r->get_error_message(), 'include_cdn' ), 'args: the refusal names the accepted arguments' );

	$r = bt_mcp_handle_wp_clear_cache( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: scope is required' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'nonsense' ) );
	ok( 'bt_mcp_bad_scope' === err_code( $r ), 'args: an unknown scope is refused' );
	// Documented alias: 'everything' folds onto 'site' rather than refusing.
	ok( 'site' === bt_mcp_cache_scope( array( 'scope' => 'everything' ) ), 'args: everything aliases site' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: scope posts needs post_ids' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => range( 1, 51 ) ) );
	ok( 'bt_mcp_too_many' === err_code( $r ), 'args: 51 post_ids are refused' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 0 ) ) );
	ok( 'bt_mcp_invalid_id' === err_code( $r ), 'args: a zero post id is invalid' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'urls', 'urls' => 'https://example.test/' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: scope urls needs a list, not a string' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'urls', 'urls' => array( 42 ) ) );
	ok( 'bt_mcp_invalid_url' === err_code( $r ), 'args: a non-string URL is refused' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'urls' => array( '/x/' ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: urls is refused with scope site' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 42 ), 'include_object_cache' => true ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: include_object_cache is refused outside scope site' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'include_cdn' => true ) );
	ok( 'bt_mcp_not_supported' === err_code( $r ), 'args: include_cdn is refused because no CDN adapter exists' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'caches' => array( 'cloudflare' ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: an unknown cache id is refused' );

	$r = bt_mcp_handle_wp_audit_list( array( 'since' => '2026-13-45' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: audit refuses an unparseable datetime' );

	$r = bt_mcp_handle_wp_audit_list( array( 'result' => 'maybe' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: audit refuses an unknown result value' );

	$r = bt_mcp_handle_wp_audit_list( array( 'since' => '2026-06-02', 'until' => '2026-06-01' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: audit refuses since after until' );

	$r = bt_mcp_handle_wp_audit_list( array( 'before_id' => 0 ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: audit refuses before_id 0' );

	$r = bt_mcp_handle_wp_audit_list( array( 'limit' => 1000 ) );
	ok( is_array( $r ) && 200 === $r['limit'], 'args: audit clamps limit to 200' );

	$r = bt_mcp_handle_wp_send_feedback( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: feedback needs a message' );

	$r = bt_mcp_handle_wp_send_feedback( array( 'message' => str_repeat( 'x', 2001 ) ) );
	ok( 'bt_mcp_message_too_long' === err_code( $r ), 'args: feedback refuses a message over 2000 characters' );

	$r = bt_mcp_handle_wp_send_feedback( array( 'message' => 'hi', 'kind' => 'rant' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: feedback refuses an unknown kind' );

	$r = bt_mcp_handle_wp_get_skill( array( 'name' => 'nope' ) );
	ok( 'bt_mcp_unknown_skill' === err_code( $r ), 'args: an unknown skill name is refused' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'path' => '/etc/passwd' ) );
	ok( 'bt_mcp_path_not_allowed' === err_code( $r ), 'args: a path argument is refused by name' );
	ok( 400 === err_status( $r ), 'args: the path refusal is a 400' );
	$data = $r->get_error_data();
	ok( is_array( $data ) && in_array( 'path', (array) $data['refused'], true ), 'args: the refusal names the refused path field' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'tail' => 10 ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: an unknown log argument is refused' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'source' => 'apache' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: an unknown log source is refused' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'grep' => str_repeat( 'g', 201 ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: grep is capped at 200 characters' );

	$r = bt_mcp_handle_wp_list_cron_events( array( 'offset' => 'second' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'args: cron offset must be a whole number' );

	$r = bt_mcp_handle_wp_run_cron_event( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'args: run_cron_event needs a hook' );

	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'x', 'force' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'args: run_cron_event refuses an unknown argument' );
}

/* --------------------------------------------------------------- gates */

function test_gates() {
	add_litespeed();
	add_cron_event( time() + 300, 'gate_hook', array(), 'hourly', 3600 );
	$GLOBALS['actions']['gate_hook'][10][] = static function () {};
	$GLOBALS['posts'][42]                 = new BT_MCP_Test_Post( 42 );
	$GLOBALS['permalinks'][42]            = 'https://example.test/hello/';
	$GLOBALS['audit_rows']                = array(
		array( 'id' => 1, 'logged_at' => '2026-06-01 10:00:00', 'user_id' => 1, 'tool_name' => 'wp_create_post', 'result' => 'ok', 'args_hash' => 'a', 'detail' => '', 'ip' => '203.0.113.9' ),
	);

	$calls = array(
		'wp_clear_cache'             => array( 'scope' => 'urls', 'urls' => array( '/hello/' ) ),
		'wp_get_site_health'         => array(),
		'wp_get_error_log'           => array(),
		'wp_get_easy_mcp_diagnostics' => array(),
		'wp_list_cron_events'        => array(),
		'wp_run_cron_event'          => array( 'hook' => 'gate_hook' ),
		'wp_audit_list'              => array(),
		'wp_list_disabled_tools'     => array(),
		'wp_get_skill'               => array(),
		'wp_send_feedback'           => array( 'message' => 'gate check' ),
	);
	foreach ( $calls as $tool => $args ) {
		harness_reset();
		add_litespeed();
		add_cron_event( time() + 300, 'gate_hook', array(), 'hourly', 3600 );
		$GLOBALS['actions']['gate_hook'][10][] = static function () {};
		$GLOBALS['posts'][42]              = new BT_MCP_Test_Post( 42 );
		$GLOBALS['permalinks'][42]         = 'https://example.test/hello/';
		$GLOBALS['audit_rows']             = array(
			array( 'id' => 1, 'logged_at' => '2026-06-01 10:00:00', 'user_id' => 1, 'tool_name' => 'wp_create_post', 'result' => 'ok', 'args_hash' => 'a', 'detail' => '', 'ip' => '203.0.113.9' ),
		);
		$GLOBALS['gate_calls'] = array();
		$r                     = call_user_func( 'bt_mcp_handle_' . $tool, $args );
		ok( is_array( $r ), 'gates: ' . $tool . ' succeeds with full caps', err_code( $r ) );
		ok( array( $tool ) === $GLOBALS['gate_calls'], 'gates: ' . $tool . ' calls check_call exactly once with its own name', implode( ',', $GLOBALS['gate_calls'] ) );
	}

	harness_reset();
	$GLOBALS['user_id'] = 2;
	add_cron_event( time() + 300, 'gate_hook', array() );
	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'gate_hook' ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'gates: run_cron_event is denied for a non-pinned admin' );
	ok( 403 === err_status( $r ), 'gates: the admin pin is a 403' );

	harness_reset();
	$GLOBALS['caps']['manage_options'] = false;
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'gates: a site purge without manage_options is refused' );

	foreach ( array( 'wp_get_error_log', 'wp_get_site_health', 'wp_list_cron_events', 'wp_run_cron_event' ) as $tool ) {
		harness_reset();
		$GLOBALS['multisite']   = true;
		$GLOBALS['super_admin'] = false;
		add_cron_event( time() + 300, 'multi_hook', array() );
		$args = 'wp_run_cron_event' === $tool ? array( 'hook' => 'multi_hook' ) : array();
		$r    = call_user_func( 'bt_mcp_handle_' . $tool, $args );
		ok( 'bt_mcp_network_admin_only' === err_code( $r ), 'gates: ' . $tool . ' needs a network administrator on multisite' );
	}
}

/* ---------------------------------------------------------- cache purge */

function test_cache_purge() {
	harness_reset();
	add_litespeed();
	$GLOBALS['posts'][42]      = new BT_MCP_Test_Post( 42 );
	$GLOBALS['permalinks'][42] = 'https://example.test/hello/';

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( is_array( $r ) && true === $r['changed'], 'cache: a site purge reports changed' );
	ok( 'cleared' === layer_of( $r, 'litespeed-cache' )['status'], 'cache: LiteSpeed reports cleared through litespeed_purge' );
	ok( 'skipped' === layer_of( $r, 'object-cache' )['status'], 'cache: the object cache is skipped unless include_object_cache is set' );
	ok( 0 === $GLOBALS['flush_calls'], 'cache: a site purge does not flush the object cache by default' );
	ok( isset( $r['not_covered']['hostinger-cdn'] ), 'cache: the Hostinger CDN is reported as observed, not purged' );
	ok( count( $r['verify']['urls'] ) >= 1, 'cache: a site purge still returns a verify URL' );
	ok( isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: the site purge stamps the cooldown option' );

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( 'bt_mcp_cache_cooldown' === err_code( $r ), 'cache: a second site purge inside 300 seconds is refused' );
	ok( 429 === err_status( $r ), 'cache: the cooldown is a 429' );
	$data = $r->get_error_data();
	ok( is_array( $data ) && isset( $data['retry_after'] ) && $data['retry_after'] > 0, 'cache: the cooldown carries retry_after' );

	harness_reset();
	add_litespeed();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'dry_run' => true ) );
	ok( is_array( $r ) && false === $r['changed'], 'cache: a dry run changes nothing' );
	ok( 'would_clear' === layer_of( $r, 'litespeed-cache' )['status'], 'cache: a dry run reports would_clear' );
	ok( ! isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: a dry run does not claim the cooldown' );

	// Any other truthy value previews too, the same reading the classifier uses.
	harness_reset();
	add_litespeed();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'dry_run' => 'look' ) );
	ok( is_array( $r ) && false === $r['changed'] && 'would_clear' === layer_of( $r, 'litespeed-cache' )['status'], 'cache: an odd truthy dry_run value still previews' );
	ok( ! isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: an odd truthy dry_run value does not claim the cooldown' );

	harness_reset();
	add_litespeed();
	$GLOBALS['posts'][42]      = new BT_MCP_Test_Post( 42 );
	$GLOBALS['permalinks'][42] = 'https://example.test/hello/';
	$fired = array();
	$GLOBALS['actions']['litespeed_purge_post'][10][] = static function ( $id ) use ( &$fired ) {
		$fired[] = 'post:' . $id;
	};
	$GLOBALS['actions']['litespeed_purge_url'][10][] = static function ( $path ) use ( &$fired ) {
		$fired[] = 'url:' . $path;
	};
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 42 ) ) );
	ok( is_array( $r ) && 'posts' === $r['scope'], 'cache: a post purge succeeds' );
	ok( in_array( 'post:42', $fired, true ), 'cache: a post purge calls litespeed_purge_post with the id' );
	ok( in_array( 'url:/hello/', $fired, true ), 'cache: a post purge purges its permalink path' );
	ok( 0 === $GLOBALS['flush_calls'], 'cache: a post purge never flushes the whole object cache' );
	ok( ! isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: a post purge does not touch the site cooldown' );

	harness_reset();
	add_litespeed();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'include_object_cache' => true ) );
	ok( 'cleared' === layer_of( $r, 'object-cache' )['status'], 'cache: include_object_cache flushes the object cache' );
	ok( 1 === $GLOBALS['flush_calls'], 'cache: the object cache is flushed exactly once' );

	harness_reset();
	add_litespeed();
	$GLOBALS['object_flush_ok'] = false;
	$r                          = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'include_object_cache' => true ) );
	ok( 'failed' === layer_of( $r, 'object-cache' )['status'], 'cache: a false wp_cache_flush is a failed layer' );

	harness_reset();
	add_litespeed();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site', 'caches' => array( 'litespeed-cache' ) ) );
	ok( 'skipped' === layer_of( $r, 'object-cache' )['status'], 'cache: a cache outside the caches list is skipped' );
	ok( 'not_selected' === layer_of( $r, 'object-cache' )['reason'], 'cache: the skip reason is not_selected' );

	harness_reset();
	$GLOBALS['ext_object_cache'] = false;
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( is_array( $r ) && array() === $r['layers'], 'cache: with no cache present there are no layers' );
	ok( false !== strpos( $r['summary'], 'No cache' ), 'cache: the summary says no cache was cleared' );
	ok( ! isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: an un-attempted site purge releases the cooldown' );

	harness_reset();
	$GLOBALS['actions']['litespeed_purge'][10][] = static function () {
		throw new RuntimeException( 'vendor exploded token=abc123' );
	};
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( is_array( $r ), 'cache: an adapter exception does not become a 500' );
	ok( 'failed' === layer_of( $r, 'litespeed-cache' )['status'], 'cache: an adapter exception is a failed layer' );
	ok( false === strpos( layer_of( $r, 'litespeed-cache' )['detail'], 'abc123' ), 'cache: the failure detail is redacted' );

	harness_reset();
	add_litespeed();
	$GLOBALS['caps_denied'][] = 'read_post:42';
	$GLOBALS['posts'][42]     = new BT_MCP_Test_Post( 42 );
	$r                        = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 42 ) ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'cache: a post the caller cannot read is refused' );

	harness_reset();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 99 ) ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'cache: an unknown post id is a 404' );
}

/* ------------------------------------------------------------ cache urls */

function test_cache_urls() {
	harness_reset();

	ok( 'https://example.test/about/' === bt_mcp_cache_guard_url( '/about/' ), 'urls: a path is resolved against home_url' );
	ok( 'https://example.test/about/' === bt_mcp_cache_guard_url( 'https://example.test/about/' ), 'urls: an absolute URL is accepted' );
	ok( 'https://example.test/about/' === bt_mcp_cache_guard_url( 'https://EXAMPLE.test/about/' ), 'urls: the host is lowercased' );

	$bad = array(
		'https://evil.test/about/'          => 'another host',
		'/about/?x=1'                       => 'a query string',
		'/about/#top'                       => 'a fragment',
		'/a/../b/'                          => 'a dot segment',
		'/a/%2e%2e/b/'                      => 'an encoded dot segment',
		'/a\\b/'                            => 'a backslash',
		"/a\tb/"                            => 'a control character',
		'/a*b/'                             => 'a wildcard',
		'//evil.test/x'                     => 'a protocol-relative URL',
		'ftp://example.test/x'              => 'a non-http scheme',
		'https://user:pass@example.test/x'  => 'credentials',
		'https://example.test/a//b/'        => 'an empty path segment',
	);
	foreach ( $bad as $input => $why ) {
		$r = bt_mcp_cache_guard_url( $input );
		ok( is_wp_error( $r ) && 'bt_mcp_invalid_url' === $r->get_error_code(), 'urls: refuses ' . $why, is_wp_error( $r ) ? 'accepted' : '' );
	}

	harness_reset();
	add_litespeed();
	$GLOBALS['posts'][42]       = new BT_MCP_Test_Post( 42 );
	$GLOBALS['permalinks'][42]  = 'https://example.test/hello/';
	$GLOBALS['archives']['post'] = 'https://example.test/blog/';
	$GLOBALS['taxonomies']['post'] = array( 'category' );
	$GLOBALS['terms'][42]['category'] = array( (object) array( 'term_id' => 7, 'slug' => 'news' ) );
	$GLOBALS['term_links'][7]   = 'https://example.test/category/news/';
	$GLOBALS['options']['page_for_posts'] = 0;

	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 42 ) ) );
	$sources = array_column( $r['urls'], 'source' );
	ok( in_array( 'permalink', $sources, true ), 'urls: a post contributes its permalink' );
	ok( in_array( 'post_type_archive', $sources, true ), 'urls: a post contributes its post-type archive' );
	ok( in_array( 'term_archive', $sources, true ), 'urls: a post contributes its term archives' );
	ok( in_array( 'home', $sources, true ), 'urls: a post purge also clears the home page' );

	harness_reset();
	add_litespeed();
	$GLOBALS['posts'][42]      = new BT_MCP_Test_Post( 42 );
	$GLOBALS['permalinks'][42] = 'https://evil.test/hello/';
	$r                         = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'posts', 'post_ids' => array( 42 ) ) );
	ok( isset( $r['dropped_urls'] ) && count( $r['dropped_urls'] ) >= 1, 'urls: a permalink the guard refuses is reported, not silently dropped' );
	ok( false !== strpos( $r['dropped_urls'][0]['reason'], 'not on this site' ), 'urls: the dropped row carries the guard reason' );
}

/* --------------------------------------------------------- site health */

function test_site_health() {
	harness_reset();
	$r = bt_mcp_handle_wp_get_site_health( array() );
	ok( is_array( $r ), 'health: the report runs' );
	ok( 2 === count( $r['tests'] ), 'health: only the direct tests run by default' );
	ok( 0 === $GLOBALS['async_calls'], 'health: async tests are not run by default' );
	ok( 1 === $r['counts']['good'], 'health: a good test is counted good' );
	ok( 1 === $r['counts']['recommended'], 'health: a recommended test is counted recommended' );
	ok( false === strpos( $r['tests'][0]['description'], '<' ), 'health: descriptions are stripped of HTML' );
	ok( '' !== $r['tests'][1]['actions'], 'health: actions are returned as plain text' );
	$skipped_tests = array_column( $r['skipped'], 'test' );
	ok( in_array( 'loopback', $skipped_tests, true ), 'health: the loopback test is listed as skipped' );
	ok( in_array( 'session', $skipped_tests, true ), 'health: a skip_cron test is listed as skipped' );
	ok( in_array( 'missing', $skipped_tests, true ), 'health: a test with no runner is listed as skipped' );
	ok( false !== strpos( $r['note'], 'Site Health Info' ), 'health: the note says info is not returned' );

	$r = bt_mcp_handle_wp_get_site_health( array( 'include_async' => true ) );
	ok( 4 === count( $r['tests'] ), 'health: include_async runs the two async tests' );
	ok( 2 === $GLOBALS['async_calls'], 'health: both async runners were called' );
	ok( 1 === $r['counts']['critical'], 'health: a critical async test is counted' );
	ok( 1 === $r['counts']['error'], 'health: a WP_Error test becomes status error' );
	$by_test = array();
	foreach ( $r['tests'] as $row ) {
		$by_test[ $row['test'] ] = $row;
	}
	ok( false !== strpos( $by_test['dotorg']['description'], 'unreachable' ), 'health: a WP_Error message is carried into the row' );
}

/* ----------------------------------------------------------- error log */

function test_error_log() {
	harness_reset();
	$GLOBALS['debug_log'] = WP_CONTENT_DIR . '/debug.log';
	file_put_contents(
		$GLOBALS['debug_log'],
		"[20-Oct-2026 10:00:00 UTC] PHP Notice:  first notice\n" .
		"[20-Oct-2026 10:01:00 UTC] PHP Warning:  password=hunter2 in /tmp/wp/x.php\n" .
		"[20-Oct-2026 10:02:00 UTC] PHP Fatal error:  last fatal\n"
	);
	ini_set( 'error_log', '' );

	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( 'wp-content/debug.log' === $r['path_source'], 'log: debug.log is the fallback source' );
	ok( 'wp-content/debug.log' === $r['path'], 'log: the path is shown relative to ABSPATH' );
	ok( 3 === $r['returned'], 'log: all three lines are returned' );
	ok( false !== strpos( $r['lines'][2], 'last fatal' ), 'log: the newest line is last' );
	ok( false === strpos( wp_json_encode( $r ), '/tmp/wp' ), 'log: no absolute host path appears in the response' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'lines' => 2 ) );
	ok( 2 === $r['returned'] && false !== strpos( $r['lines'][1], 'last fatal' ), 'log: lines limits the tail to the newest lines' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'grep' => 'notice' ) );
	ok( 1 === $r['returned'] && false !== strpos( $r['lines'][0], 'first notice' ), 'log: grep filters case-insensitively' );

	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( false === strpos( wp_json_encode( $r ), 'hunter2' ), 'log: a password value is redacted' );
	ok( false !== strpos( wp_json_encode( $r ), '[REDACTED]' ), 'log: the redaction marker is present' );

	ini_set( 'error_log', ABSPATH . 'inside.log' );
	file_put_contents( ABSPATH . 'inside.log', "[20-Oct-2026 11:00:00 UTC] inside root\n" );
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( 'error_log ini' === $r['path_source'], 'log: an ini path inside a root is read' );
	ok( 'inside.log' === $r['path'], 'log: the ini path is shown by its path under ABSPATH' );

	ini_set( 'error_log', '/tmp/outside.log' );
	file_put_contents( '/tmp/outside.log', "OUTSIDE-SECRET-TOKEN\n" );
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( 'wp-content/debug.log' === $r['path_source'], 'log: an ini path outside the roots is not read' );
	ok( isset( $r['note'] ) && false !== strpos( $r['note'], 'outside the allowed roots' ), 'log: the fallback note says why the ini path was refused' );
	ok( false === strpos( wp_json_encode( $r ), 'OUTSIDE-SECRET-TOKEN' ), 'log: a file outside the roots never leaks its content' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'source' => 'php' ) );
	ok( null === $r['path_source'], 'log: source php does not fall back to debug.log' );
	ok( false !== strpos( $r['reason'], 'cannot be read' ), 'log: source php explains why the ini path was refused' );
	ok( array() === $r['lines'], 'log: a refused ini path returns no lines' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'source' => 'debug' ) );
	ok( 'wp-content/debug.log' === $r['path_source'], 'log: source debug ignores the ini path' );

	$r = bt_mcp_handle_wp_get_error_log( array( 'lines' => 'lots' ) );
	ok( 3 === $r['returned'], 'log: a non-numeric lines value falls back to the default' );

	file_put_contents( $GLOBALS['debug_log'], str_repeat( 'abc xyz ', 700 ) . "\n" );
	ini_set( 'error_log', '' );
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( false !== strpos( $r['lines'][0], '…line truncated' ), 'log: an oversized line is truncated' );

	// Redaction gaps: plain hex keys, and the server's absolute paths.
	file_put_contents( $GLOBALS['debug_log'], 'API key 0123456789abcdef0123456789abcdef0123 fail in ' . ABSPATH . "wp-content/plugins/x.php\n" );
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( false === strpos( wp_json_encode( $r ), '0123456789abcdef0123456789abcdef' ), 'log: a plain hex key is redacted' );
	ok( false === strpos( wp_json_encode( $r ), rtrim( ABSPATH, '/' ) ), 'log: ABSPATH is scrubbed from log lines' );
	ok( false !== strpos( $r['lines'][0], '[wp-content]' ) || false !== strpos( $r['lines'][0], '[abspath]' ), 'log: scrubbed paths are labelled' );
	ok( '[REDACTED]' === bt_mcp_system_redact( str_repeat( 'a1', 20 ) ), 'redact: 32+ alphanumerics mixing letters and digits are masked' );
	ok( 'plainwordsonlynodigitsplainwordsonlynodigits' === bt_mcp_system_redact( 'plainwordsonlynodigitsplainwordsonlynodigits' ), 'redact: long digit-free words are left alone' );
	ok( strlen( $r['lines'][0] ) < 5000, 'log: the truncated line is shorter than the source line' );

	unlink( $GLOBALS['debug_log'] );
	ini_set( 'error_log', '' );
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( null === $r['path_source'] && 0 === $r['returned'], 'log: no log is a structured answer, not an error' );
	ok( false !== strpos( $r['reason'], 'No readable error log' ), 'log: the reason names the missing logs' );

	$GLOBALS['caps']['manage_options'] = false;
	$r = bt_mcp_handle_wp_get_error_log( array() );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'log: a non-administrator is refused' );
}

/* ---------------------------------------------------------- cron list */

function test_cron_list() {
	harness_reset();
	$now = time();
	add_cron_event( $now - 7200, 'old_hook', array( 'token' => 'secret-token', 'n' => 1 ) );
	add_cron_event( $now + 600, 'soon_hook', array(), 'daily', 86400 );
	$GLOBALS['cron']['garbage'] = array( 'bad_hook' => array( 'k' => array( 'args' => array() ) ) );

	$r = bt_mcp_handle_wp_list_cron_events( array() );
	ok( 2 === $r['total'], 'cron: two well-formed events are listed' );
	ok( 2 === $r['returned'], 'cron: both fit the default limit' );
	ok( 1 === $r['overdue_count'], 'cron: an event two hours late is overdue' );
	ok( in_array( 'garbage', $r['malformed_timestamps'], true ), 'cron: a malformed timestamp is reported, not listed' );
	ok( false === strpos( wp_json_encode( $r ), 'secret-token' ), 'cron: stored arguments are redacted' );
	ok( false !== strpos( wp_json_encode( $r ), '[REDACTED]' ), 'cron: the redaction marker is present' );
	ok( 86400 === $r['events'][1]['schedule']['interval_seconds'], 'cron: a daily event reports its registered interval' );
	ok( false === $r['cron_disabled'], 'cron: cron_disabled is false without DISABLE_WP_CRON' );

	$r = bt_mcp_handle_wp_list_cron_events( array( 'hook' => 'soon' ) );
	ok( 1 === $r['total'] && 'soon_hook' === $r['events'][0]['hook'], 'cron: the hook filter is a case-insensitive substring' );

	$r = bt_mcp_handle_wp_list_cron_events( array( 'offset' => 1 ) );
	ok( 1 === $r['returned'] && 'soon_hook' === $r['events'][0]['hook'], 'cron: offset skips the soonest event first' );

	$r = bt_mcp_handle_wp_list_cron_events( array( 'limit' => 999 ) );
	ok( 2 === $r['returned'], 'cron: limit is clamped, not refused' );
}

/* ----------------------------------------------------------- cron run */

function test_cron_run() {
	harness_reset();
	$received = array();
	$at       = time() - 10;
	$key      = add_cron_event( $at, 'cron_hook', array( 'a' => 1 ) );
	$GLOBALS['actions']['cron_hook'][10][] = static function ( $a ) use ( &$received ) {
		$received[] = $a;
		echo 'ran!' . str_repeat( 'x', 20000 );
	};

	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'cron_hook' ) );
	ok( is_array( $r ), 'run: a scheduled one-off event runs', err_code( $r ) );
	ok( array( 1 ) === $received, 'run: the hook receives the STORED argument' );
	ok( true === $r['had_callbacks'], 'run: had_callbacks is true' );
	ok( isset( $r['args'] ) && 1 === $r['args']['a'], 'run: the returned args echo the stored argument' );
	ok( strlen( $r['output'] ) <= 16384, 'run: captured output is capped' );
	ok( true === $r['output_truncated'], 'run: truncated output is flagged' );
	ok( ! isset( $GLOBALS['cron'][ $at ]['cron_hook'] ), 'run: the due instance is removed' );
	ok( null === $r['next_run'], 'run: a one-off event has no next run' );

	harness_reset();
	$received = array();
	$at       = time() - 10;
	add_cron_event( $at, 'cron_hook', array( 'a' => 1 ) );
	$GLOBALS['actions']['cron_hook'][10][] = static function ( $a ) use ( &$received ) {
		$received[] = $a;
	};
	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'cron_hook', 'args' => array( 'a' => 2 ) ) );
	ok( 'bt_mcp_cron_no_instance' === err_code( $r ), 'run: request arguments that do not match the stored set are refused' );
	ok( array() === $received, 'run: request arguments are never passed to the hook' );

	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'never_scheduled' ) );
	ok( 'bt_mcp_not_scheduled' === err_code( $r ), 'run: an unscheduled hook is refused' );
	ok( 404 === err_status( $r ), 'run: an unscheduled hook is a 404' );

	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'bt_mcp_audit_prune' ) );
	ok( 'bt_mcp_own_hook' === err_code( $r ), 'run: a bt_mcp_* hook is refused' );

	harness_reset();
	$GLOBALS['actions']['multi_hook'][10][] = static function () {};
	add_cron_event( time() - 5, 'multi_hook', array( 'one' => 1 ) );
	$second = add_cron_event( time() + 100, 'multi_hook', array( 'two' => 2 ) );
	$r      = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'multi_hook' ) );
	ok( 'bt_mcp_cron_ambiguous' === err_code( $r ), 'run: an ambiguous hook is refused without a key' );
	ok( false !== strpos( $r->get_error_message(), $second ), 'run: the ambiguity message lists the instance keys' );

	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'multi_hook', 'key' => $second ) );
	ok( is_array( $r ) && $second === $r['key'], 'run: a key selects one instance' );

	harness_reset();
	$GLOBALS['actions']['recurring_hook'][10][] = static function () {
		echo 'tick';
	};
	$at = time() - 10;
	add_cron_event( $at, 'recurring_hook', array(), 'hourly', 3600 );
	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'recurring_hook' ) );
	ok( is_array( $r ) && null !== $r['next_run'], 'run: a recurring event is rescheduled and reports next_run' );
	ok( ! isset( $GLOBALS['cron'][ $at ]['recurring_hook'] ), 'run: the due recurring instance is removed' );
	ok( isset( $GLOBALS['cron'][ $at + 3600 ]['recurring_hook'] ), 'run: the next occurrence is stored one interval later' );

	harness_reset();
	$fired = 0;
	$GLOBALS['actions']['fail_hook'][10][] = static function () use ( &$fired ) {
		$fired++;
	};
	add_cron_event( time() - 5, 'fail_hook', array(), 'hourly', 3600 );
	$GLOBALS['reschedule_fail'] = true;
	$r                          = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'fail_hook' ) );
	ok( 'bt_mcp_cron_reschedule_failed' === err_code( $r ), 'run: a failed reschedule refuses the run' );
	ok( 0 === $fired, 'run: nothing fires when the reschedule failed' );

	harness_reset();
	$fired = 0;
	$GLOBALS['actions']['fail_hook'][10][] = static function () use ( &$fired ) {
		$fired++;
	};
	add_cron_event( time() - 5, 'fail_hook', array() );
	$GLOBALS['unschedule_fail'] = true;
	$r                          = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'fail_hook' ) );
	ok( 'bt_mcp_cron_unschedule_failed' === err_code( $r ), 'run: a failed unschedule refuses the run' );
	ok( 0 === $fired, 'run: nothing fires when the due instance could not be removed' );

	harness_reset();
	$GLOBALS['actions']['boom_hook'][10][] = static function () {
		echo 'before';
		throw new RuntimeException( 'callback exploded token=xyz' );
	};
	add_cron_event( time() - 5, 'boom_hook', array() );
	$r = bt_mcp_handle_wp_run_cron_event( array( 'hook' => 'boom_hook' ) );
	ok( is_array( $r ) && null !== $r['error'], 'run: a callback exception is reported as error, not a 500' );
	ok( false === strpos( $r['error'], 'xyz' ), 'run: the error message is redacted' );
	ok( 'before' === $r['output'], 'run: output before the throw is kept' );
}

/* --------------------------------------------------------------- audit */

function test_audit() {
	harness_reset();
	$GLOBALS['audit_rows'] = array(
		array( 'id' => 1, 'logged_at' => '2026-06-01 10:00:00', 'user_id' => 1, 'tool_name' => 'wp_create_post', 'result' => 'ok', 'args_hash' => str_repeat( 'a', 64 ), 'detail' => 'token=abc123', 'ip' => '203.0.113.9' ),
		array( 'id' => 2, 'logged_at' => '2026-06-02 10:00:00', 'user_id' => 2, 'tool_name' => 'wp_delete_post', 'result' => 'denied', 'args_hash' => str_repeat( 'b', 64 ), 'detail' => 'capability', 'ip' => '198.51.100.7' ),
		array( 'id' => 3, 'logged_at' => '2026-06-03 10:00:00', 'user_id' => 1, 'tool_name' => 'wp_clear_cache', 'result' => 'error', 'args_hash' => str_repeat( 'c', 64 ), 'detail' => '', 'ip' => '203.0.113.9' ),
	);

	$GLOBALS['user_id']               = 2;
	$GLOBALS['caps']['manage_options'] = false;
	$r                                = bt_mcp_handle_wp_audit_list( array( 'wp_user_id' => 1 ) );
	ok( 1 === $r['count'] && 2 === $r['items'][0]['user_id'], 'audit: a subscriber sees only their own rows, even when asking for another user' );
	ok( ! isset( $r['items'][0]['ip'] ), 'audit: a subscriber never receives an IP' );
	ok( isset( $r['ip_withheld'] ), 'audit: the reply says the IP was withheld' );
	ok( 'your own calls only' === $r['scope'], 'audit: the reply states the scope' );

	$GLOBALS['user_id']               = 1;
	$GLOBALS['caps']['manage_options'] = true;
	$r                                = bt_mcp_handle_wp_audit_list( array() );
	ok( 3 === $r['count'], 'audit: an administrator sees every row' );
	ok( ! isset( $r['items'][0]['ip'] ), 'audit: an IP needs include_ip even for an administrator' );
	$r = bt_mcp_handle_wp_audit_list( array( 'include_ip' => true ) );
	ok( isset( $r['items'][0]['ip'] ), 'audit: include_ip returns the IP to an administrator' );
	ok( '203.0.113.x' === $r['items'][0]['ip'], 'audit: the IP is masked' );
	ok( 3 === $r['items'][0]['id'], 'audit: rows are newest first' );

	$r = bt_mcp_handle_wp_audit_list( array( 'tool_name' => 'wp_delete_post' ) );
	ok( 1 === $r['total'] && 'wp_delete_post' === $r['items'][0]['tool_name'], 'audit: the tool filter is exact' );

	$r = bt_mcp_handle_wp_audit_list( array( 'result' => 'error' ) );
	ok( 1 === $r['total'] && 3 === $r['items'][0]['id'], 'audit: the result filter works' );

	$r = bt_mcp_handle_wp_audit_list( array( 'before_id' => 2 ) );
	ok( 2 === $r['count'] && 2 === $r['items'][0]['id'], 'audit: before_id freezes the page at a snapshot id' );

	$r = bt_mcp_handle_wp_audit_list( array( 'since' => '2026-06-02 00:00:00' ) );
	ok( 2 === $r['total'], 'audit: since filters by datetime' );

	$r = bt_mcp_handle_wp_audit_list( array( 'offset' => 2 ) );
	ok( 1 === $r['count'] && 1 === $r['items'][0]['id'], 'audit: offset pages the rows' );

	$r = bt_mcp_handle_wp_audit_list( array() );
	ok( false === strpos( wp_json_encode( $r ), 'abc123' ), 'audit: the detail column is redacted' );
	ok( 64 === strlen( $r['items'][0]['args_hash'] ), 'audit: the argument hash is returned, never cleartext arguments' );

	$GLOBALS['audit_table_exists'] = false;
	$r                             = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array() );
	$checks                        = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 'FAIL' === $checks['audit_table']['status'], 'diag: a missing audit table is a real FAIL' );
}

/* ---------------------------------------------------------------- meta */

function test_meta() {
	harness_reset();
	$r = bt_mcp_handle_wp_list_disabled_tools( array() );
	ok( 0 === $r['count'] && array() === $r['tools'], 'meta: nothing is disabled' );
	ok( 'admin-user-pin' === $r['mechanism'], 'meta: the mechanism is the admin pin' );
	ok( isset( $r['gated_dangerous'] ) && $r['gated_dangerous']['count'] >= 1, 'meta: an administrator sees the gated dangerous list' );

	$GLOBALS['caps']['manage_options'] = false;
	$r                                 = bt_mcp_handle_wp_list_disabled_tools( array() );
	ok( ! isset( $r['gated_dangerous'] ), 'meta: the gated list is hidden from a non-administrator' );

	$GLOBALS['caps']['manage_options'] = true;
	$r                                 = bt_mcp_handle_wp_get_skill( array() );
	ok( 'bt-mcp' === $r['skill'] && 4 === $r['catalog_tools'], 'meta: get_skill describes the plugin' );
	ok( 3 === count( $r['wire_tools'] ), 'meta: the 3 wire tools are named' );
	ok( isset( $r['domains']['cache'] ), 'meta: domain counts are returned' );
	ok( 1 === $r['dangerous_count'], 'meta: an administrator sees the dangerous count' );

	$GLOBALS['caps']['manage_options'] = false;
	$r                                 = bt_mcp_handle_wp_get_skill( array( 'name' => 'bt-mcp' ) );
	ok( ! isset( $r['dangerous_count'] ), 'meta: the dangerous count is hidden from a non-administrator' );

	$GLOBALS['caps']['manage_options'] = true;
	$r                                 = bt_mcp_handle_wp_send_feedback( array( 'message' => 'Add a bulk media tool', 'kind' => 'missing_feature' ) );
	ok( is_array( $r ) && true === $r['stored'], 'feedback: a note is stored' );
	ok( 1 === $r['pending'], 'feedback: pending counts the stored notes' );
	$log = get_option( 'bt_mcp_feedback' );
	ok( is_array( $log ) && 'missing_feature' === $log[0]['kind'], 'feedback: the kind is stored' );
	ok( false !== strpos( $r['note'], 'never transmitted' ), 'feedback: the reply says nothing is transmitted' );

	$r = bt_mcp_handle_wp_send_feedback( array( 'summary' => 'Second note' ) );
	ok( 2 === $r['pending'], 'feedback: summary is accepted as the message alias' );

	$log = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$log[] = array( 'at' => '2026-06-01 10:00:00', 'at_ts' => time() - 60, 'by' => 1, 'kind' => 'other', 'message' => 'x' );
	}
	$GLOBALS['options']['bt_mcp_feedback'] = $log;
	$r                                     = bt_mcp_handle_wp_send_feedback( array( 'message' => 'one too many' ) );
	ok( 'bt_mcp_feedback_rate_limited' === err_code( $r ), 'feedback: the per-user hourly cap is enforced' );

	$GLOBALS['options']['bt_mcp_feedback'] = array();
	$GLOBALS['option_write_fail']          = array( 'bt_mcp_feedback' );
	$r                                     = bt_mcp_handle_wp_send_feedback( array( 'message' => 'cannot store' ) );
	ok( 'bt_mcp_feedback_store_failed' === err_code( $r ), 'feedback: a failed option write is reported, not claimed as stored' );

	$GLOBALS['option_write_fail'] = array();
	$GLOBALS['caps']['manage_options'] = true;
	$GLOBALS['audit_table_exists']     = true;
	$r                                 = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array() );
	$checks                            = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 'PASS' === $checks['audit_table']['status'], 'diag: an existing audit table is a PASS' );
	ok( isset( $r['summary']['pass'], $r['summary']['fail'] ), 'diag: a summary counts the statuses' );
	ok( ! isset( $checks['auth_probe'] ), 'diag: the probe is opt-in' );
}

/* ------------------------------------------- cache: LSWCP_EMPTYCACHE */

function test_cache_network_scope() {
	harness_reset();
	add_litespeed();
	$r = bt_mcp_handle_wp_clear_cache( array( 'scope' => 'site' ) );
	ok( 'skipped' === layer_of( $r, 'litespeed-cache' )['status'], 'cache: LSWCP_EMPTYCACHE makes a site purge skip LiteSpeed' );
	ok( 'network_scope' === layer_of( $r, 'litespeed-cache' )['reason'], 'cache: the skip reason is network_scope' );
	ok( false === $r['changed'] && 0 === strpos( $r['summary'], 'Nothing was cleared' ), 'cache: a skipped network purge is not reported as cleared' );
	ok( ! isset( $GLOBALS['options']['bt_mcp_cache_site_purge_at'] ), 'cache: the refused network purge releases the cooldown' );
}

/* ---------------------------------------------------------- diagnostics */

function test_diagnostics() {
	harness_reset();
	$GLOBALS['probe_response'] = array(
		'response' => array( 'code' => 401 ),
		'body'     => '{"code":"incorrect_password"}',
	);
	$r = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array( 'probe' => true ) );
	ok( 1 === $GLOBALS['probe_calls'], 'diag: probe true makes exactly one loopback request' );
	$checks = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 'PASS' === $checks['auth_probe']['status'], 'diag: incorrect_password means the header reached WordPress' );

	$GLOBALS['probe_response'] = array(
		'response' => array( 'code' => 401 ),
		'body'     => '{"code":"rest_not_logged_in"}',
	);
	$r      = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array( 'probe' => true ) );
	$checks = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 'FAIL' === $checks['auth_probe']['status'], 'diag: rest_not_logged_in is a real FAIL (header stripped)' );

	$GLOBALS['probe_error'] = 'cURL error 28: timed out';
	$r                      = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array( 'probe' => true ) );
	$checks                 = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 'UNKNOWN' === $checks['auth_probe']['status'], 'diag: a transport error is UNKNOWN, never PASS' );

	harness_reset();
	$r      = bt_mcp_handle_wp_get_easy_mcp_diagnostics( array() );
	$checks = array();
	foreach ( $r['checks'] as $check ) {
		$checks[ $check['id'] ] = $check;
	}
	ok( 0 === $GLOBALS['probe_calls'], 'diag: no loopback request without probe' );
	ok( isset( $checks['auth_header'] ), 'diag: the request header check is always present' );
	ok( isset( $checks['well_known_clear'] ), 'diag: the /.well-known check is present' );
	ok( isset( $checks['object_cache'] ) && 'INFO' === $checks['object_cache']['status'], 'diag: the object cache is informational' );
}
