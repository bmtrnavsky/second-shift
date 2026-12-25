<?php
/**
 * WP stubs + functional tests for the B3 SEO handlers, run under php-wasm 8.3.
 * Not a WordPress environment: enough surface to execute the handler logic.
 */

define( 'ABSPATH', '/tmp/wp/' );

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

$GLOBALS['meta']           = array();
$GLOBALS['posts']          = array();
$GLOBALS['caps']           = array();
$GLOBALS['active_plugins'] = array();
$GLOBALS['actions']        = array();
$GLOBALS['passes']         = 0;
$GLOBALS['fails']          = 0;

function get_post( $id ) {
	return $GLOBALS['posts'][ (int) $id ] ?? null;
}
function wp_is_post_revision( $id ) {
	$p = get_post( $id );
	return ( $p && 'revision' === $p->post_type ) ? (int) $id : false;
}
function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['meta'][ (int) $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$value = is_array( $value ) ? array_map( 'stripslashes_deep', $value ) : stripslashes( (string) $value );
	if ( array_key_exists( $key, $GLOBALS['meta'][ (int) $id ] ?? array() ) && $GLOBALS['meta'][ (int) $id ][ $key ] === $value ) {
		return false;
	}
	$GLOBALS['meta'][ (int) $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) {
	$had = array_key_exists( $key, $GLOBALS['meta'][ (int) $id ] ?? array() );
	unset( $GLOBALS['meta'][ (int) $id ][ $key ] );
	return $had;
}
function stripslashes_deep( $value ) {
	return is_array( $value ) ? array_map( 'stripslashes_deep', $value ) : stripslashes( (string) $value );
}
function wp_slash( $value ) {
	return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value );
}
function absint( $n ) {
	return abs( (int) $n );
}
function sanitize_text_field( $s ) {
	$s = strip_tags( (string) $s );
	return trim( preg_replace( '/[\r\n	 ]+/', ' ', $s ) );
}
function wp_strip_all_tags( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_title( $s ) {
	$s = strtolower( trim( (string) $s ) );
	return trim( preg_replace( '/[^a-z0-9\-]+/', '-', $s ), '-' );
}
function esc_url_raw( $u ) {
	$u = trim( (string) $u );
	return false !== strpos( $u, ' ' ) ? '' : $u;
}
function wp_parse_url( $u, $c = -1 ) {
	return parse_url( $u, $c );
}
function apply_filters( $tag, $value ) {
	return $value;
}
function do_action( ...$a ) {
	$GLOBALS['actions'][] = $a;
}
function current_user_can( $cap, $id = null, $key = null ) {
	if ( 'edit_post_meta' === $cap && null !== $key && bt_mcp_test_protected_meta( (string) $key ) ) {
		return false;
	}
	return in_array( '*', $GLOBALS['caps'], true ) || in_array( $cap, $GLOBALS['caps'], true );
}

/**
 * Core's map_meta_cap denies edit_post_meta for protected meta with no
 * auth_callback. Rank Math protects every rank_math_ key that way
 * (includes/class-common.php:48,185) whenever it is active.
 *
 * shortcut: core's own '_' prefix rule is applied only to keys a test declares
 * in protected_extra, so the Yoast/AIOSEO direct-meta paths keep their existing
 * coverage; model it fully when those providers move to REST too.
 */
$GLOBALS['protected_extra'] = array();
function bt_mcp_test_protected_meta( $meta_key ) {
	if ( in_array( $meta_key, (array) $GLOBALS['protected_extra'], true ) ) {
		return true;
	}
	return defined( 'RANK_MATH_VERSION' ) && 0 === strpos( $meta_key, 'rank_math_' );
}

/**
 * Rank Math's REST surface, as Shared::update_metadata() behaves
 * (includes/rest/class-shared.php:123-171).
 */
$GLOBALS['rest_calls']     = array();
$GLOBALS['rest_route_off'] = false;
$GLOBALS['rest_deny']      = false;

class WP_REST_Request {
	public $method;
	public $route;
	public $params = array();
	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public function set_param( $key, $value ) {
		$this->params[ (string) $key ] = $value;
	}
	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

class WP_REST_Response {
	public $data;
	public function __construct( $data ) {
		$this->data = $data;
	}
	public function is_error() {
		return $this->data instanceof WP_Error;
	}
	public function as_error() {
		return $this->data instanceof WP_Error ? $this->data : new WP_Error( 'bt_mcp_no_error', '' );
	}
	public function get_data() {
		return $this->data;
	}
}

function rest_do_request( $request ) {
	$GLOBALS['rest_calls'][] = $request->route;
	if ( $GLOBALS['rest_route_off'] || '/rankmath/v1/updateMeta' !== $request->route ) {
		return new WP_REST_Response( new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) ) );
	}
	$object_id = (int) $request->get_param( 'objectID' );
	if ( $GLOBALS['rest_deny'] ) {
		return new WP_REST_Response( new WP_Error( 'rest_cannot_edit', 'Sorry, you are not allowed to edit this post.', array( 'status' => 401 ) ) );
	}
	if ( ! current_user_can( 'edit_post', $object_id ) ) {
		return new WP_REST_Response( new WP_Error( 'rest_cannot_edit', 'Sorry, you are not allowed to edit this post.', array( 'status' => 401 ) ) );
	}
	foreach ( (array) $request->get_param( 'meta' ) as $meta_key => $meta_value ) {
		if ( empty( $meta_value ) ) {
			delete_post_meta( $object_id, (string) $meta_key );
			continue;
		}
		// only_this_plugin(): every other key stays refused.
		if ( 0 !== strpos( (string) $meta_key, 'rank_math_' ) ) {
			continue;
		}
		update_post_meta( $object_id, (string) $meta_key, $meta_value );
	}
	return new WP_REST_Response( array( 'slug' => true ) );
}
function clean_post_cache( $id ) {}
function wp_cache_delete( $group, $key ) {
	return true;
}
function taxonomy_exists( $t ) {
	return in_array( $t, array( 'category', 'post_tag' ), true );
}
function is_object_in_taxonomy( $type, $tax ) {
	return in_array( $tax, array( 'category', 'post_tag' ), true );
}
function term_exists( $id, $tax = '' ) {
	return in_array( (int) $id, array( 7, 8 ), true ) ? array( 'term_id' => (int) $id ) : null;
}
function wp_update_post( $arr, $wp_error = false ) {
	$id = (int) ( $arr['ID'] ?? 0 );
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid', 'no post' ) : 0;
	}
	if ( isset( $arr['post_name'] ) ) {
		$GLOBALS['posts'][ $id ]->post_name = $arr['post_name'];
	}
	return $id;
}
function is_plugin_active( $file ) {
	return in_array( $file, $GLOBALS['active_plugins'], true );
}
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function plugin_dir_path( ...$a ) {
	return '';
}
function wp_json_encode( $v ) {
	return json_encode( $v );
}

/**
 * ------------------------------------------------------- fake AIOSEO model
 * Mirrors the AIOSEO free Post model behaviors the handler depends on
 * (app/Common/Models/Post.php): getPost() returns a model with defaults when
 * no row exists (robots_default true); savePost() has patch semantics,
 * nulls a title/description equal to the post type's default format,
 * sanitizes text with `! empty ? sanitize_text_field : null`, maps
 * default/noindex to robots_default/robots_noindex, and mirrors
 * title/description into postmeta WITHOUT slashing (as AIOSEO does).
 */
$GLOBALS['aioseo_posts']         = array();
$GLOBALS['aioseo_saves']         = array();
$GLOBALS['aioseo_save_error']    = null;
$GLOBALS['aioseo_default_title'] = '#post_title #separator_sa #site_title';

function fake_aioseo_get( $post_id ) {
	$row = $GLOBALS['aioseo_posts'][ (int) $post_id ] ?? array(
		'post_id'        => (int) $post_id,
		'title'          => null,
		'description'    => null,
		'focus_keyword'  => null,
		'keyphrases'     => null,
		'robots_default' => true,
		'robots_noindex' => false,
	);
	return (object) $row;
}

function fake_aioseo_save( $post_id, $data ) {
	$GLOBALS['aioseo_saves'][] = $data;
	if ( null !== $GLOBALS['aioseo_save_error'] ) {
		return $GLOBALS['aioseo_save_error'];
	}
	$row = (array) fake_aioseo_get( $post_id );
	if ( array_key_exists( 'title', $data ) ) {
		$data['title'] = trim( (string) $data['title'] );
		if ( '' !== $data['title'] && $data['title'] === $GLOBALS['aioseo_default_title'] ) {
			$data['title'] = null;
		}
	}
	foreach ( array( 'title', 'description' ) as $k ) {
		if ( array_key_exists( $k, $data ) ) {
			$row[ $k ] = ! empty( $data[ $k ] ) ? sanitize_text_field( $data[ $k ] ) : null;
		}
	}
	if ( array_key_exists( 'focus_keyword', $data ) ) {
		$row['focus_keyword'] = ! empty( $data['focus_keyword'] ) && is_string( $data['focus_keyword'] ) ? sanitize_text_field( $data['focus_keyword'] ) : null;
	}
	if ( array_key_exists( 'keyphrases', $data ) ) {
		$row['keyphrases'] = ! empty( $data['keyphrases'] ) ? json_decode( json_encode( $data['keyphrases'] ) ) : null;
	}
	if ( array_key_exists( 'default', $data ) ) {
		$row['robots_default'] = (bool) $data['default'];
	}
	if ( array_key_exists( 'noindex', $data ) ) {
		$row['robots_noindex'] = (bool) $data['noindex'];
	}
	// updatePostMeta(): raw update_post_meta, so backslashes are unslashed away.
	foreach ( array( 'title' => '_aioseo_title', 'description' => '_aioseo_description' ) as $k => $meta ) {
		if ( array_key_exists( $k, $data ) ) {
			update_post_meta( $post_id, $meta, $data[ $k ] );
		}
	}
	$GLOBALS['aioseo_posts'][ (int) $post_id ] = $row;
	return null;
}

function install_fake_aioseo() {
	eval(
		'namespace AIOSEO\\Plugin\\Common\\Models;
		class Post {
			public static function getPost( $postId ) { return \\fake_aioseo_get( $postId ); }
			public static function savePost( $postId, $data ) {
				if ( empty( $data ) ) { return false; }
				return \\fake_aioseo_save( $postId, $data );
			}
			public static function getKeyphrasesFromKeywordColumns( $focus, $additional, $existing = null, $truseo = null ) {
				$k = [ "focus" => [], "additional" => [] ];
				$focus = is_string( $focus ) ? trim( $focus ) : "";
				if ( "" !== $focus ) { $k["focus"] = [ "keyphrase" => $focus, "score" => 0 ]; }
				return $k;
			}
		}'
	);
	$GLOBALS['fake_aioseo'] = (object) array(
		'access' => new class() {
			public function hasCapability( $cap ) {
				return in_array( '*', $GLOBALS['caps'], true ) || in_array( $cap, $GLOBALS['caps'], true );
			}
		},
	);
}

class BT_MCP_Capabilities {
	public static function check_call( $tool ) {
		return true;
	}
}

/**
 * Rank Math's permission callback class, as our handler asks it before writing
 * (Rest_Helper::get_post_permissions_check: edit_post on the post, or
 * has_cap('titles') for the objectID 0 homepage).
 */
function install_fake_rankmath_rest() {
	eval(
		'namespace RankMath\Rest;
		class Rest_Helper {
			public static function get_post_permissions_check( $request ) {
				$id = (int) $request->get_param( "objectID" );
				if ( 0 === $id ) {
					return in_array( "rank_math_titles", (array) $GLOBALS["caps"], true ) || in_array( "*", (array) $GLOBALS["caps"], true );
				}
				return \current_user_can( "edit_post", $id );
			}
		}'
	);
}

/**
 * Assertion helper.
 */
function ok( $cond, $name, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['passes']++;
		echo "PASS {$name}\n";
	} else {
		$GLOBALS['fails']++;
		echo "FAIL {$name} {$extra}\n";
	}
}

function err_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'not-an-error';
}

function seed_post( $id, $type = 'post', $name = 'seed' ) {
	$GLOBALS['posts'][ $id ] = (object) array(
		'ID'          => $id,
		'post_type'   => $type,
		'post_name'   => $name,
		'post_status' => 'publish',
		'post_author' => 1,
	);
}

function reset_state() {
	$GLOBALS['meta']  = array();
	$GLOBALS['posts'] = array();
	seed_post( 10, 'post', 'hello-world' );
	seed_post( 12, 'page', 'about' );
	$GLOBALS['posts'][11] = (object) array(
		'ID'          => 11,
		'post_type'   => 'revision',
		'post_name'   => '10-revision-v1',
		'post_status' => 'inherit',
		'post_author' => 1,
	);
}

/**
 * ---------------------------------------------------------------- read tests
 */
function test_read( $provider ) {
	reset_state();
	$GLOBALS['caps'] = array( '*' );
	$title_key       = 'yoast' === $provider ? '_yoast_wpseo_title' : 'rank_math_title';
	$r               = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( ! is_wp_error( $r ), 'get: returns array' );
	ok( $provider === $r['plugin'], 'get: plugin detected', $r['plugin'] ?? '' );
	ok( 'hello-world' === $r['slug'], 'get: native slug returned' );
	ok( isset( $r['supported_fields'] ) && in_array( 'slug', $r['supported_fields'], true ), 'get: supported_fields lists slug' );
	ok( false === $r['noindex'], 'get: noindex false on empty meta' );
	if ( 'rankmath' === $provider ) {
		ok( array() === $r['robots'], 'get: robots tokens empty array' );
	}

	$GLOBALS['meta'][10][ $title_key ] = 'Stored %%title%% %%sep%% %%sitename%%';
	$r = bt_mcp_handle_wp_get_seo_meta( array( 'id' => 10 ) );
	ok( true === $r['raw_templates'], 'get: template markup flagged' );
	ok( isset( $r['templates_note'] ), 'get: template note present' );
	ok( 'Stored %%title%% %%sep%% %%sitename%%' === $r['title'], 'get: raw template returned unchanged' );

	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 11 ) );
	ok( 'bt_mcp_revision_target' === err_code( $r ), 'get: revision refused' );

	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 999 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'get: missing post 404' );

	$r = bt_mcp_handle_wp_get_seo_meta( array() );
	ok( 'bt_mcp_missing_id' === err_code( $r ), 'get: missing id' );

	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10, 'fields' => 'all' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'get: unknown arg refused' );

	$GLOBALS['caps'] = array( 'edit_posts' );
	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'get: read_post required' );
}

/**
 * -------------------------------------------------------- rank math behavior
 */
function test_rankmath_write() {
	reset_state();
	$GLOBALS['caps'] = array( '*' );

	$r = bt_mcp_handle_wp_update_seo_meta(
		array(
			'post_id'     => 10,
			'title'       => 'SEO Title',
			'description' => 'Meta description here.',
			'focus_keyword' => 'mcp wordpress',
		)
	);
	ok( ! is_wp_error( $r ), 'rm update: success', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 'SEO Title' === $GLOBALS['meta'][10]['rank_math_title'], 'rm update: rank_math_title written' );
	ok( 'Meta description here.' === $GLOBALS['meta'][10]['rank_math_description'], 'rm update: description written' );
	ok( true === $r['fields']['title']['verified'], 'rm update: verified true' );
	ok( 'SEO Title' === $r['saved_fields']['title'], 'rm update: saved_fields read-back' );
	ok( in_array( 'title', $r['changed'], true ), 'rm update: changed lists title' );

	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'SEO Title' === $read['title'] && 'Meta description here.' === $read['description'], 'rm update: read == written' );

	// 0.2.3: core refuses edit_post_meta for every rank_math_ key (Rank Math
	// filters is_protected_meta true and registers no auth_callback), so the
	// write has to travel Rank Math's own REST route.
	ok( false === current_user_can( 'edit_post_meta', 10, 'rank_math_title' ), 'rm: core refuses edit_post_meta on rank_math_title' );
	ok( in_array( '/rankmath/v1/updateMeta', $GLOBALS['rest_calls'], true ), 'rm: write went through /rankmath/v1/updateMeta' );

	// Unregistered Rank Math registers neither the route nor the filter; the
	// direct write has to land instead of failing.
	$GLOBALS['rest_route_off'] = true;
	$r                         = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'description' => 'Direct fallback description.' ) );
	$GLOBALS['rest_route_off'] = false;
	ok( ! is_wp_error( $r ) && 'Direct fallback description.' === $GLOBALS['meta'][10]['rank_math_description'], 'rm: route-absent fallback writes', is_wp_error( $r ) ? $r->get_error_message() : '' );

	// A refusing route names the key and the route's own error code.
	$GLOBALS['rest_deny'] = true;
	$r                    = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'description' => 'Denied description.' ) );
	$GLOBALS['rest_deny'] = false;
	ok( 'bt_mcp_seo_write_failed' === err_code( $r ) && false !== strpos( $r->get_error_message(), 'rank_math_description' ) && false !== strpos( $r->get_error_message(), 'rest_cannot_edit' ), 'rm: route refusal names the key and the code', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 'Direct fallback description.' === $GLOBALS['meta'][10]['rank_math_description'], 'rm: refused route changed nothing' );

	// Backslash / quote / unicode round-trip.
	$hard = 'C:\\temp\\u00e9 "quoted" — dash';
	$r    = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => $hard ) );
	ok( $hard === $GLOBALS['meta'][10]['rank_math_title'], 'rm update: backslashes survive', var_export( $GLOBALS['meta'][10]['rank_math_title'], true ) );
	ok( true === $r['fields']['title']['verified'], 'rm update: backslash value verified' );

	// robots token array (draft stringified this; must stay an array).
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'robots' => array( 'noindex', 'nofollow' ) ) );
	ok( ! is_wp_error( $r ), 'rm robots: accepted' );
	ok( array( 'noindex', 'nofollow' ) === $GLOBALS['meta'][10]['rank_math_robots'], 'rm robots: stored as array' );
	ok( true === $r['fields']['robots']['verified'], 'rm robots: verified' );
	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( true === $read['noindex'], 'rm robots: get reports noindex true' );

	// noindex=false preserves unrelated tokens (Royal behavior).
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => false ) );
	ok( in_array( 'nofollow', $GLOBALS['meta'][10]['rank_math_robots'], true ), 'rm noindex: nofollow preserved' );
	ok( in_array( 'index', $GLOBALS['meta'][10]['rank_math_robots'], true ), 'rm noindex: index token added' );
	ok( ! in_array( 'noindex', $GLOBALS['meta'][10]['rank_math_robots'], true ), 'rm noindex: noindex removed' );
	ok( true === $r['fields']['noindex']['verified'], 'rm noindex: verified false value' );

	// Comma string also accepted for robots.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'robots' => 'noindex,noarchive' ) );
	ok( array( 'noindex', 'noarchive' ) === $GLOBALS['meta'][10]['rank_math_robots'], 'rm robots: comma string accepted' );

	// Bad token refused, nothing written.
	$before = $GLOBALS['meta'][10]['rank_math_robots'];
	$r      = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'robots' => array( 'nonsense' ) ) );
	ok( 'bt_mcp_invalid_robots' === err_code( $r ), 'rm robots: invalid token refused' );
	ok( $before === $GLOBALS['meta'][10]['rank_math_robots'], 'rm robots: invalid token wrote nothing' );

	// robots + noindex together is ambiguous.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'robots' => array( 'noindex' ), 'noindex' => true ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'rm: robots+noindex conflict refused' );

	// Unknown field is refused by name, with the accepted list.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'seo_score' => 92 ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'rm: unknown field refused' );
	ok( false !== strpos( $r->get_error_message(), 'canonical_url' ), 'rm: error names accepted fields' );

	// canonical alias hint.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'canonical' => 'https://example.com/x' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ) && false !== strpos( $r->get_error_message(), 'canonical_url' ), 'rm: canonical alias hint' );

	// meta object refused explicitly (draft contract).
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'meta' => array( 'title' => 'x' ) ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'rm: meta object refused' );

	// Field the provider cannot store -> unsupported_fields, not an error.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'ok', 'nofollow' => true ) );
	ok( ! is_wp_error( $r ) && array( 'nofollow' ) === $r['unsupported_fields'], 'rm: yoast-only field reported unsupported' );
	ok( isset( $r['unsupported_note'] ), 'rm: unsupported_note present' );

	// Only-unsupported request writes nothing and errors.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'advanced_robots' => 'nosnippet' ) );
	ok( 'bt_mcp_no_supported_fields' === err_code( $r ), 'rm: only-unsupported request refused' );

	// Caps.
	$GLOBALS['caps'] = array( 'edit_posts' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'nope' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'rm: edit_post required' );
	ok( ! isset( $GLOBALS['meta'][12]['rank_math_title'] ), 'rm: denied write wrote nothing' );

	// Rank Math marks every rank_math_* key protected, so edit_post_meta always
	// denies; its own save gate is edit_post + rank_math_onpage_general.
	$GLOBALS['caps'] = array( 'edit_post' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'no cap' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ) && false !== strpos( $r->get_error_message(), 'rank_math_onpage_general' ), 'rm caps: missing rank_math_onpage_general refused' );
	ok( ! isset( $GLOBALS['meta'][12]['rank_math_title'] ), 'rm caps: missing cap wrote nothing' );
	$GLOBALS['caps'] = array( 'rank_math_onpage_general' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'no edit' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'rm caps: missing edit_post refused' );
	$GLOBALS['caps'] = array( 'edit_post', 'rank_math_onpage_general' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'allowed' ) );
	ok( ! is_wp_error( $r ) && true === $r['verified'], 'rm caps: edit_post + rank_math_onpage_general enough (no edit_post_meta needed)' );
	ok( 'allowed' === $GLOBALS['meta'][12]['rank_math_title'], 'rm caps: allowed write stored' );
	$GLOBALS['caps'] = array( 'edit_post' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'slug' => 'slug-only' ) );
	ok( ! is_wp_error( $r ), 'rm caps: slug-only does not require rank_math_onpage_general' );

	// Size cap.
	$GLOBALS['caps'] = array( '*' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'description' => str_repeat( 'a', 5001 ) ) );
	ok( 'bt_mcp_value_too_large' === err_code( $r ) && 413 === $r->get_error_data()['status'], 'rm: over-cap description refused 413' );

	// URL validation.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'canonical_url' => 'mailto:x@example.com' ) );
	ok( 'bt_mcp_invalid_url' === err_code( $r ), 'rm: non-http canonical refused' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'canonical_url' => 'https://bradtrnavsky.com/x' ) );
	ok( 'https://bradtrnavsky.com/x' === $GLOBALS['meta'][10]['rank_math_canonical_url'], 'rm: canonical written' );

	// primary_term needs taxonomy, then a real term.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'primary_term' => 7 ) );
	ok( 'bt_mcp_missing_taxonomy' === err_code( $r ), 'rm primary_term: taxonomy required' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'primary_term' => 7, 'taxonomy' => 'category' ) );
	ok( '7' === $GLOBALS['meta'][10]['rank_math_primary_category'], 'rm primary_term: rank_math_primary_category written' );
	ok( 7 === $r['fields']['primary_term']['saved'], 'rm primary_term: read back as int' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'primary_term' => 999, 'taxonomy' => 'category' ) );
	ok( 'bt_mcp_invalid_term' === err_code( $r ), 'rm primary_term: missing term refused' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'primary_term' => 7, 'taxonomy' => 'post_tag' ) );
	ok( ! is_wp_error( $r ), 'rm primary_term: tag taxonomy allowed' );

	// pillar_content flag.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'pillar_content' => true ) );
	ok( 'on' === $GLOBALS['meta'][10]['rank_math_pillar_content'], 'rm: pillar_content on' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'pillar_content' => false ) );
	ok( '' === get_post_meta( 10, 'rank_math_pillar_content', true ), 'rm: pillar_content cleared' );
	ok( true === $r['fields']['pillar_content']['verified'], 'rm: pillar_content clear verified' );

	// Revisions.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 11, 'title' => 'x' ) );
	ok( 'bt_mcp_revision_target' === err_code( $r ), 'rm update: revision refused' );

	// Slug.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'slug' => 'Hello World!' ) );
	ok( 'hello-world' === $GLOBALS['posts'][10]->post_name, 'rm slug: sanitized and stored' );
	ok( true === $r['fields']['slug']['verified'], 'rm slug: verified' );
	ok( false === $r['fields']['slug']['modified_by_wp'], 'rm slug: modified_by_wp false on exact write' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'slug' => '' ) );
	ok( 'bt_mcp_invalid_slug' === err_code( $r ), 'rm slug: empty refused' );

	// No fields.
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10 ) );
	ok( 'bt_mcp_no_fields' === err_code( $r ), 'rm update: no fields refused' );

	// Hook fired.
	ok( ! empty( $GLOBALS['actions'] ), 'rm update: bt_mcp_seo_meta_updated fired' );
}

/**
 * -------------------------------------------------------------- yoast behavior
 */
function test_yoast_write() {
	reset_state();
	$GLOBALS['caps'] = array( '*' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'Y title', 'description' => 'Y desc' ) );
	ok( 'Y title' === $GLOBALS['meta'][10]['_yoast_wpseo_title'], 'yoast: title key' );
	ok( 'Y desc' === $GLOBALS['meta'][10]['_yoast_wpseo_metadesc'], 'yoast: description key' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => true ) );
	ok( '1' === $GLOBALS['meta'][10]['_yoast_wpseo_meta-robots-noindex'], 'yoast: noindex true stores 1' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => false ) );
	ok( '0' === $GLOBALS['meta'][10]['_yoast_wpseo_meta-robots-noindex'], 'yoast: noindex false stores 0 (default)' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'noindex' => '2' ) );
	ok( 'bt_mcp_unsupported_value' === err_code( $r ), 'yoast: tri-state 2 refused explicitly' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'advanced_robots' => 'nosnippet, noarchive' ) );
	ok( 'nosnippet,noarchive' === $GLOBALS['meta'][10]['_yoast_wpseo_meta-robots-adv'], 'yoast: advanced_robots csv stored' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'advanced_robots' => 'max-snippet' ) );
	ok( 'bt_mcp_invalid_robots' === err_code( $r ), 'yoast: bad advanced token refused' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'nofollow' => true ) );
	ok( '1' === $GLOBALS['meta'][10]['_yoast_wpseo_meta-robots-nofollow'], 'yoast: nofollow flag' );
	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'is_cornerstone' => true ) );
	ok( '1' === $GLOBALS['meta'][10]['_yoast_wpseo_is_cornerstone'], 'yoast: cornerstone flag' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'robots' => array( 'noindex' ) ) );
	ok( 'bt_mcp_no_supported_fields' === err_code( $r ), 'yoast: rank-math robots field refused' );

	$read = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'yoast' === $read['plugin'], 'yoast: detected' );
	ok( false === $read['noindex'], 'yoast: noindex read from 0' );

	// The pre-flight edit_post_meta guard is unchanged for other providers: a
	// protected key with no auth_callback is still refused, by field and key.
	$GLOBALS['protected_extra'] = array( '_yoast_wpseo_title' );
	$r                          = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 12, 'title' => 'protected' ) );
	$GLOBALS['protected_extra'] = array();
	ok( 'bt_mcp_protected_meta' === err_code( $r ), 'yoast: protected key still refused' );
	ok( false !== strpos( $r->get_error_message(), '_yoast_wpseo_title' ) && false !== strpos( $r->get_error_message(), 'auth_callback' ), 'yoast: refusal names key and the check', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( ! isset( $GLOBALS['meta'][12]['_yoast_wpseo_title'] ), 'yoast: protected refusal wrote nothing' );
}

/**
 * ------------------------------------------------------------- no provider
 */
function test_no_provider() {
	reset_state();
	$GLOBALS['caps'] = array( '*' );

	$r = bt_mcp_handle_wp_get_seo_meta( array( 'post_id' => 10 ) );
	ok( 'none' === $r['plugin'], 'none: plugin none' );
	ok( array( 'slug' ) === $r['supported_fields'], 'none: only slug supported' );
	ok( 'hello-world' === $r['slug'] && isset( $r['note'] ), 'none: slug + note returned' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'title' => 'x' ) );
	ok( 'bt_mcp_no_supported_fields' === err_code( $r ), 'none: seo field refused' );

	$r = bt_mcp_handle_wp_update_seo_meta( array( 'post_id' => 10, 'slug' => 'renamed' ) );
	ok( ! is_wp_error( $r ) && 'renamed' === $GLOBALS['posts'][10]->post_name, 'none: slug still works' );
}
