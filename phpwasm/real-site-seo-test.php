<?php
/**
 * Real-WordPress proof for wp_update_seo_meta on Rank Math (0.2.3).
 *
 * Run with the test site's own PHP, not php-wasm:
 *   php.exe -c <scratch ini> phpwasm/real-site-seo-test.php
 * (see phpwasm/README-REAL-SITE.md for the exact command)
 *
 * Writes only to the Local test site's database. Creates two fixture pages
 * (small body, 70KB body) on first run and reuses them after.
 *
 * Rank Math on this test site is installed but NOT registered, so Rank Math's
 * own bootstrap bails before instantiating RankMath\Common (the
 * is_protected_meta filter, includes/class-common.php:48) and its REST routes
 * (rank-math.php:188-300 instantiate() -> init_actions()). Production is
 * registered. bt_mcp_test_rankmath_production_state() restores that state using
 * Rank Math's own class, so the write goes through real Rank Math code:
 *   - add_filter( 'is_protected_meta', ... ) — the rule from
 *     includes/class-common.php:185 hide_rank_math_meta().
 *   - new \RankMath\Rest\Shared() + register_routes() — the real
 *     POST /rankmath/v1/updateMeta handler, permission callback and sanitizer
 *     from includes/rest/class-shared.php.
 */

define( 'WP_USE_THEMES', false );
require 'C:/Users/bmtrn/Local Sites/test-site/app/public/wp-load.php';

// The handler files are lazy-loaded per tool by the registry; load the one
// under test the same way the registry would.
require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-seo-write.php';

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;

function ok( $cond, $name, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['pass']++;
		echo "PASS {$name}\n";
	} else {
		$GLOBALS['fail']++;
		echo "FAIL {$name} " . $extra . "\n";
	}
}

function code_of( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : 'not-an-error';
}

/**
 * Put Rank Math back into the registered state that production runs in.
 */
function bt_mcp_test_rankmath_production_state() {
	$GLOBALS['rm_route_calls'] = 0;
	add_filter(
		'rest_request_before_callbacks',
		function ( $response, $handler, $request ) {
			if ( '/rankmath/v1/updateMeta' === $request->get_route() ) {
				$GLOBALS['rm_route_calls']++;
			}
			return $response;
		},
		10,
		3
	);
	add_filter(
		'is_protected_meta',
		function ( $protected, $meta_key ) {
			return 0 === strpos( (string) $meta_key, 'rank_math_' ) ? true : $protected;
		},
		10,
		2
	);
	add_action(
		'rest_api_init',
		function () {
			$shared = new \RankMath\Rest\Shared();
			$shared->register_routes();
		}
	);
	// Force rest_api_init so the route exists before the first rest_do_request.
	rest_get_server();
}

function fixture( $slug, $body ) {
	$found = get_page_by_path( $slug, OBJECT, 'page' );
	if ( $found ) {
		return (int) $found->ID;
	}
	$id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'BT-MCP SEO fixture ' . $slug,
			'post_name'    => $slug,
			'post_content' => $body,
		)
	);
	if ( is_wp_error( $id ) || ! $id ) {
		echo "FATAL could not create fixture {$slug}\n";
		exit( 2 );
	}
	return (int) $id;
}

echo '== environment' . "\n";
echo 'wp ' . get_bloginfo( 'version' ) . "\n";
echo 'bt-mcp ' . ( defined( 'BT_MCP_VERSION' ) ? BT_MCP_VERSION : 'not loaded' ) . "\n";
echo 'rank math ' . ( defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : 'not loaded' ) . "\n";
echo 'provider ' . bt_mcp_seo_detect() . "\n";
echo 'rank math registered here: ' . ( isset( rank_math()->registration ) && rank_math()->registration->invalid ? 'no (bootstrap bails early)' : 'unknown' ) . "\n";

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
if ( ! $admins ) {
	echo "FATAL no administrator on this site\n";
	exit( 2 );
}
wp_set_current_user( (int) $admins[0] );
echo 'user ' . get_current_user_id() . ' is_admin=' . ( current_user_can( 'manage_options' ) ? 'yes' : 'no' ) . "\n\n";

$small = fixture( 'bt-mcp-seo-fixture-small', 'Small body.' );
$large = fixture( 'bt-mcp-seo-fixture-large', str_repeat( 'Large body paragraph. ', 3500 ) );
echo 'fixtures small=' . $small . ' large=' . $large . ' (large post_content bytes=' . strlen( (string) get_post( $large )->post_content ) . ')' . "\n\n";

$mode = $argv[1] ?? 'protected';

if ( 'fallback' === $mode ) {
	echo '== unregistered Rank Math: no route, no is_protected_meta filter' . "\n";
	$routes = rest_get_server()->get_routes();
	echo 'updateMeta route: ' . ( isset( $routes['/rankmath/v1/updateMeta'] ) ? 'registered' : 'missing (as expected)' ) . "\n";
	ok( false === is_protected_meta( 'rank_math_description', 'post' ), 'no Rank Math filter in this state' );
	ok( true === current_user_can( 'edit_post_meta', $small, 'rank_math_description' ), 'edit_post_meta allowed in this state' );
	$r = bt_mcp_handle_wp_update_seo_meta(
		array(
			'post_id'     => $small,
			'title'       => 'Fallback title',
			'description' => 'Fallback description.',
		)
	);
	ok( ! is_wp_error( $r ), 'fallback: write succeeded', code_of( $r ) );
	ok( 'Fallback description.' === get_post_meta( $small, 'rank_math_description', true ), 'fallback: description stored' );
	echo 'RESULT passes=' . $GLOBALS['pass'] . ' fails=' . $GLOBALS['fail'] . "\n";
	exit( $GLOBALS['fail'] > 0 ? 1 : 0 );
}

bt_mcp_test_rankmath_production_state();
$routes = rest_get_server()->get_routes();
echo '== production state restored' . "\n";
echo 'updateMeta route: ' . ( isset( $routes['/rankmath/v1/updateMeta'] ) ? 'registered' : 'MISSING' ) . "\n";
echo "\n";

echo '== root cause: what core refuses' . "\n";
ok( current_user_can( 'edit_post', $small ), 'edit_post passes for the admin' );
ok( true === is_protected_meta( 'rank_math_description', 'post' ), 'is_protected_meta true for rank_math_description' );
ok( false === current_user_can( 'edit_post_meta', $small, 'rank_math_description' ), 'edit_post_meta false for rank_math_description' );
echo "\n";

$fields = bt_mcp_seo_fields( 'rankmath' );

echo '== small page: title + description + focus_keyword' . "\n";
$r = bt_mcp_handle_wp_update_seo_meta(
	array(
		'post_id'       => $small,
		'title'         => 'Small page SEO title',
		'description'   => 'Small page meta description.',
		'focus_keyword' => 'small page keyword',
	)
);
ok( ! is_wp_error( $r ), 'small: write succeeded', code_of( $r ) );
ok( 3 === $GLOBALS['rm_route_calls'], 'small: all three fields went through /rankmath/v1/updateMeta', (string) $GLOBALS['rm_route_calls'] );
if ( ! is_wp_error( $r ) ) {
	ok( true === $r['fields']['title']['verified'], 'small: title verified' );
	ok( true === $r['fields']['description']['verified'], 'small: description verified' );
	ok( true === $r['fields']['focus_keyword']['verified'], 'small: focus_keyword verified' );
	ok( 'Small page meta description.' === get_post_meta( $small, 'rank_math_description', true ), 'small: stored in rank_math_description' );
	ok( 'small page keyword' === get_post_meta( $small, 'rank_math_focus_keyword', true ), 'small: stored in rank_math_focus_keyword' );
}
echo "\n";

echo '== large page (70KB body): the same three fields' . "\n";
$r = bt_mcp_handle_wp_update_seo_meta(
	array(
		'post_id'       => $large,
		'title'         => 'Large page SEO title',
		'description'   => 'Large page meta description.',
		'focus_keyword' => 'large page keyword',
	)
);
ok( ! is_wp_error( $r ), 'large: write succeeded', code_of( $r ) );
if ( ! is_wp_error( $r ) ) {
	ok( true === $r['fields']['description']['verified'], 'large: description verified' );
	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => $large ) );
	ok( 'Large page meta description.' === $read['description'], 'large: read back equal' );
}
echo "\n";

echo '== backslash / quote / unicode round-trip' . "\n";
$hard = 'C:\\temp\\u00e9 "quoted" - dash';
$r    = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $small, 'title' => $hard ) );
ok( ! is_wp_error( $r ), 'hard value: write succeeded', code_of( $r ) );
ok( $hard === get_post_meta( $small, 'rank_math_title', true ), 'hard value: stored unchanged', var_export( get_post_meta( $small, 'rank_math_title', true ), true ) );
echo "\n";

echo '== robots: noindex on, preserving other directives' . "\n";
update_post_meta( $large, 'rank_math_robots', array( 'nofollow', 'noarchive' ) );
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $large, 'noindex' => true ) );
ok( ! is_wp_error( $r ), 'robots: noindex write succeeded', code_of( $r ) );
$tokens = get_post_meta( $large, 'rank_math_robots', true );
ok( is_array( $tokens ) && in_array( 'noindex', $tokens, true ), 'robots: noindex present', wp_json_encode( $tokens ) );
ok( in_array( 'nofollow', $tokens, true ) && in_array( 'noarchive', $tokens, true ), 'robots: nofollow + noarchive preserved', wp_json_encode( $tokens ) );
$r      = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $large, 'noindex' => false ) );
$tokens = get_post_meta( $large, 'rank_math_robots', true );
ok( in_array( 'index', $tokens, true ) && ! in_array( 'noindex', $tokens, true ), 'robots: noindex off writes index', wp_json_encode( $tokens ) );
ok( in_array( 'nofollow', $tokens, true ), 'robots: nofollow still preserved after toggle', wp_json_encode( $tokens ) );
$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => $large ) );
ok( false === $read['noindex'], 'robots: read reports noindex false' );
echo "\n";

echo '== robots field (token array), the other rank_math write path' . "\n";
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $small, 'robots' => array( 'noindex', 'nofollow' ) ) );
ok( ! is_wp_error( $r ) && true === $r['fields']['robots']['verified'], 'robots field: verified', code_of( $r ) );
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $small, 'robots' => array( 'index' ) ) );
$tokens = get_post_meta( $small, 'rank_math_robots', true );
ok( in_array( 'index', $tokens, true ) && ! in_array( 'noindex', $tokens, true ), 'robots field: back to index', wp_json_encode( $tokens ) );
echo "\n";

echo '== refusals stay refusals' . "\n";
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $small, 'seo_score' => 92 ) );
ok( is_wp_error( $r ) && 'bt_mcp_unsupported_arg' === $r->get_error_code(), 'unknown field refused by name', code_of( $r ) );
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => $small, 'title' => 'Still fine', 'schema_page_type' => 'Article' ) );
ok( ! is_wp_error( $r ) && in_array( 'schema_page_type', (array) ( $r['unsupported_fields'] ?? array() ), true ), 'yoast-only field comes back in unsupported_fields', code_of( $r ) );
ok( 'Still fine' === get_post_meta( $small, 'rank_math_title', true ), 'unsupported_fields did not stop the supported field' );
$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 11, 'title' => 'x' ) );
ok( is_wp_error( $r ), 'missing post still refused', code_of( $r ) );
echo "\n";

echo '== homepage SEO: option path, not postmeta' . "\n";
require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-rankmath-globals.php';
$r = bt_mcp_handle_wp_update_rankmath_globals(
	array(
		'homepage_description' => 'Homepage description probe.',
		'dry_run'              => true,
	)
);
ok( ! is_wp_error( $r ) && true === $r['dry_run'], 'homepage: dry run planned', code_of( $r ) );
ok( isset( $r['option'] ) && BT_MCP_RANKMATH_TITLES_OPTION === $r['option'], 'homepage: writes the Rank Math titles option' );
ok( in_array( 'homepage_description', (array) ( $r['would_change'] ?? array() ), true ), 'homepage: homepage_description is a planned option change' );
echo "\n";

echo '== read-back helper unchanged' . "\n";
$read = bt_mcp_seo_read_field( $small, 'rankmath', 'description', $fields['description'] );
ok( 'Small page meta description.' === $read, 'read_field returns the stored description' );
echo "\n";

echo 'RESULT passes=' . $GLOBALS['pass'] . ' fails=' . $GLOBALS['fail'] . "\n";
exit( $GLOBALS['fail'] > 0 ? 1 : 0 );
