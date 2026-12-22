<?php
// Must-fix tests: M-1 (app-password-only transport), M-2 (own server on
// mcp_adapter_init at /wp-json/bt-mcp/mcp, abilities not public), M-3
// (validated + audited admin pin save), A-5 (transport denials audited,
// rate-limited). Plugin sources are spliced in at the marker below.

define( 'ABSPATH', '/tmp/wp/' );
define( 'BT_MCP_VERSION', '0.1.0' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'BT_MCP_AUDIT_RETENTION_DAYS', 90 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;
function ok( $c, $l, $extra = '' ) {
	if ( $c ) {
		$GLOBALS['passes']++;
	} else {
		$GLOBALS['fails']++;
		echo "FAIL $l" . ( '' !== $extra ? " [$extra]" : '' ) . "\n";
	}
}
function code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : ( true === $r ? 'true' : var_export( $r, true ) );
}

/* ---------------------------------------------------------------- core stubs */
class WP_Error {
	public $c; public $m; public $d;
	function __construct( $c = '', $m = '', $d = array() ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	function get_error_code() { return $this->c; }
	function get_error_message() { return $this->m; }
	function get_error_data() { return $this->d; }
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opts'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = $v; $GLOBALS['transient_ttl'][ $k ] = $ttl; return true; }
function is_user_logged_in() { return $GLOBALS['uid'] > 0; }
function get_current_user_id() { return $GLOBALS['uid']; }
function wp_set_current_user( $id ) { $GLOBALS['uid'] = (int) $id; }
function get_userdata( $id ) { return isset( $GLOBALS['users'][ (int) $id ] ) ? (object) array( 'ID' => (int) $id, 'user_login' => 'u' . (int) $id ) : false; }
function get_user_by( $f, $id ) { return get_userdata( $id ); }
function user_can( $id, $cap ) { return in_array( $cap, $GLOBALS['users'][ (int) $id ] ?? array(), true ); }
function current_user_can( $cap ) { return user_can( $GLOBALS['uid'], $cap ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_is_uuid( $u ) { return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $u ); }
function rest_get_authenticated_app_password() { return $GLOBALS['app_uuid']; }
class WP_Application_Passwords {
	static function get_user_application_password( $uid, $uuid ) { return $GLOBALS['app_pw'][ (int) $uid ][ $uuid ] ?? null; }
}
function check_admin_referer( $a ) { $GLOBALS['nonce_checked'] = $a; return 1; }
function add_settings_error( $s, $c, $m, $t ) { $GLOBALS['settings_errors'][] = array( $c, $t, $m ); }
function current_time( $t ) { return '2026-10-21 10:00:00'; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_next_scheduled( $h ) { return true; }
function wp_schedule_event() {}
class FakeWpdb {
	public $prefix = 'wp_'; public $insert_id = 0; public $rows = array();
	function insert( $t, $r ) { $this->rows[ ++$this->insert_id ] = $r; return 1; }
	function update( $t, $d, $w ) { $this->rows[ $w['id'] ] = array_merge( $this->rows[ $w['id'] ], $d ); return 1; }
}
$GLOBALS['wpdb'] = new FakeWpdb();

/* hooks with doing_action() */
$GLOBALS['actions'] = array(); $GLOBALS['doing'] = array();
function add_action( $tag, $cb, $prio = 10, $n = 1 ) { $GLOBALS['actions'][ $tag ][] = $cb; return true; }
function do_action( $tag, ...$args ) {
	$GLOBALS['doing'][] = $tag;
	foreach ( $GLOBALS['actions'][ $tag ] ?? array() as $cb ) { call_user_func_array( $cb, $args ); }
	array_pop( $GLOBALS['doing'] );
}
function doing_action( $tag ) { return in_array( $tag, $GLOBALS['doing'], true ); }

/* Abilities API */
class WP_Ability {
	private $n; private $a;
	function __construct( $n, $a ) { $this->n = $n; $this->a = $a; }
	function get_name() { return $this->n; }
	function get_meta() { return $this->a['meta'] ?? array(); }
	function args() { return $this->a; }
}
function wp_register_ability( $n, $a ) { $GLOBALS['abilities'][ $n ] = new WP_Ability( $n, $a ); }
function wp_register_ability_category( $n, $a ) { $GLOBALS['categories'][ $n ] = $a; }
function wp_get_abilities() { return $GLOBALS['abilities']; }

/* REST + adapter stub. create_server() reproduces mcp-adapter 0.7.1
 * McpAdapter::create_server(): timing guard, duplicate guard, then the
 * HttpTransport registers POST/GET/DELETE on namespace/route with the
 * server's transport_permission_callback as permission_callback. */
function register_rest_route( $ns, $route, $args ) { $GLOBALS['routes'][ '/' . $ns . '/' . $route ] = $args; }
class FakeAdapter {
	public $servers = array();
	function get_server( $id ) { return $this->servers[ $id ] ?? null; }
	function create_server( $id, $ns, $route, $name, $desc, $ver, $transports, $eh, $oh, $tools = array(), $res = array(), $prompts = array(), $perm = null ) {
		if ( ! doing_action( 'mcp_adapter_init' ) ) {
			return new WP_Error( 'invalid_timing', 'MCP Server creation must be done during mcp_adapter_init action.' );
		}
		if ( isset( $this->servers[ $id ] ) ) {
			return new WP_Error( 'duplicate_server_id', 'dup' );
		}
		$this->servers[ $id ] = compact( 'id', 'ns', 'route', 'tools', 'transports', 'perm' );
		register_rest_route( $ns, $route, array( 'methods' => array( 'POST', 'GET', 'DELETE' ), 'permission_callback' => $perm ) );
		return $this;
	}
	// rest_api_init@15 -> McpAdapter::init() -> do_action( 'mcp_adapter_init', $this ).
	function init() { do_action( 'mcp_adapter_init', $this ); }
}
class FakeRequest { private $r; function __construct( $r ) { $this->r = $r; } function get_route() { return $this->r; } }
class BT_MCP_Registry {
	static function search_tools( $a ) { return array( 'count' => 151 ); }
	static function get_tool_info( $a ) { return array( 'name' => $a['name'] ?? '' ); }
	static function execute_tool( $a ) { return array( 'ran' => $a['name'] ?? '' ); }
	static function handler_map() { return array(); }
}
// Smart mode: BT_MCP_Server::init() hooks the undo prune, queue sweep and
// morning digest. The queue itself is exercised by smart-runner.js.
class BT_MCP_Undo { static function prune() {} }
class BT_MCP_Queue {
	const DIGEST_HOOK = 'bt_mcp_queue_digest_daily';
	static function sweep() {}
	static function send_digest() {}
	static function next_digest_time() { return 0; }
}

/* Simulated JSON-RPC on our route: transport permission, then the ability's
 * own permission_callback, then execute (what HttpTransport + ToolsHandler do). */
function mcp_call( $adapter, $route, $method, $params = array() ) {
	$def = $GLOBALS['routes'][ $route ] ?? null;
	if ( ! $def ) { return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.' ); }
	$perm = $def['permission_callback'] ? call_user_func( $def['permission_callback'], new FakeRequest( $route ) ) : is_user_logged_in();
	if ( true !== $perm ) { return new WP_Error( 'rest_forbidden', 'transport denied', array( 'inner' => code( $perm ) ) ); }
	$server = null;
	foreach ( $adapter->servers as $s ) { if ( '/' . $s['ns'] . '/' . $s['route'] === $route ) { $server = $s; } }
	if ( 'tools/list' === $method ) { return $server['tools']; }
	if ( 'tools/call' === $method ) {
		if ( ! in_array( $params['name'], $server['tools'], true ) ) { return new WP_Error( 'tool_not_found', 'nope' ); }
		$a = $GLOBALS['abilities'][ $params['name'] ]->args();
		$p = call_user_func( $a['permission_callback'] );
		if ( true !== $p ) { return $p; }
		return call_user_func( $a['execute_callback'], $params['arguments'] ?? array() );
	}
}

function fresh() {
	$GLOBALS['opts'] = array( 'bt_mcp_connecting_user' => 5, 'bt_mcp_admin_user' => 1 );
	$GLOBALS['transients'] = array(); $GLOBALS['transient_ttl'] = array();
	$GLOBALS['uid'] = 5; $GLOBALS['app_uuid'] = null;
	$GLOBALS['users'] = array( 1 => array( 'manage_options', 'edit_posts' ), 5 => array( 'edit_posts' ), 7 => array( 'edit_posts' ) );
	$GLOBALS['app_pw'] = array( 5 => array( 'a1b2c3d4-0000-4000-8000-000000000005' => array( 'name' => 'mcp' ) ), 7 => array( 'b1b2c3d4-0000-4000-8000-000000000007' => array( 'name' => 'other' ) ) );
	$GLOBALS['wpdb']->rows = array();
	$GLOBALS['settings_errors'] = array();
	$_POST = array();
	reset_req();
}
// Guards so the negative control (HEAD classes) reports FAILs instead of fataling.
function reset_req() { if ( method_exists( 'BT_MCP_Server', 'reset_request_state' ) ) { call_user_func( array( 'BT_MCP_Server', 'reset_request_state' ) ); } }
function m( $class, $method, ...$args ) {
	return method_exists( $class, $method ) ? call_user_func_array( array( $class, $method ), $args ) : new WP_Error( 'missing_method_' . $method, 'n/a' );
}
function audit_rows( $tool = null ) {
	return array_values( array_filter( $GLOBALS['wpdb']->rows, function ( $r ) use ( $tool ) { return null === $tool || $r['tool_name'] === $tool; } ) );
}

/*__SOURCES__*/

require '/tmp/adapter/exposure071.php';
require '/tmp/adapter/trait050.php';
require '/tmp/adapter/trait050-wrap.php';

const APW = 'a1b2c3d4-0000-4000-8000-000000000005';

/* =============================================================== M-2 */
fresh();
$GLOBALS['actions'] = array(); $GLOBALS['routes'] = array(); $GLOBALS['abilities'] = array();
BT_MCP_Server::init();
ok( ! empty( $GLOBALS['actions']['mcp_adapter_init'] ), 'M-2 create_server hooked to mcp_adapter_init' );
$on_init = false;
foreach ( $GLOBALS['actions']['init'] ?? array() as $cb ) { if ( is_array( $cb ) && 'BT_MCP_Server' === $cb[0] ) { $on_init = true; } }
ok( ! $on_init, 'M-2 nothing of BT_MCP_Server left on init' );

$adapter = new FakeAdapter();
do_action( 'init' );
ok( ! isset( $GLOBALS['routes']['/bt-mcp/mcp'] ), 'M-2 no route after init alone (server waits for the adapter)' );
// Negative control: the pre-fix call site (outside mcp_adapter_init) is refused, as on Local.
$bad = m( 'BT_MCP_Server', 'create_server', $adapter );
ok( 'invalid_timing' === code( $bad ) && 'invalid_timing' === m( 'BT_MCP_Server', 'server_status' ), 'M-2 control: create_server outside mcp_adapter_init -> invalid_timing (the A-1 bug)' );
ok( ! isset( $GLOBALS['routes']['/bt-mcp/mcp'] ), 'M-2 control: refused creation registers no route' );

do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );
$adapter->init(); // rest_api_init -> McpAdapter::init() -> mcp_adapter_init
ok( isset( $GLOBALS['routes']['/bt-mcp/mcp'] ), 'M-2 route /wp-json/bt-mcp/mcp registered on mcp_adapter_init' );
ok( true === m( 'BT_MCP_Server', 'server_status' ), 'M-2 server_status true' );
$srv = $adapter->get_server( 'bt-mcp-personal' );
ok( array( 'bt-mcp/search-tools', 'bt-mcp/get-tool-info', 'bt-mcp/execute-tool' ) === $srv['tools'], 'M-2 server lists exactly the 3 meta abilities' );
ok( array( 'BT_MCP_Server', 'transport_check' ) === $srv['perm'], 'M-2 transport_permission_callback is transport_check' );
ok( array( 'POST', 'GET', 'DELETE' ) === $GLOBALS['routes']['/bt-mcp/mcp']['methods'], 'M-2 route methods POST/GET/DELETE' );
$adapter->init();
ok( 1 === count( $adapter->servers ) && true === m( 'BT_MCP_Server', 'server_status' ), 'M-2 second mcp_adapter_init is idempotent (no duplicate_server_id)' );

ok( 3 === count( $GLOBALS['abilities'] ) && isset( $GLOBALS['categories']['bt-mcp'] ), 'M-2 3 abilities + category registered' );
$all_private = true; $all_071 = true; $all_050 = true;
foreach ( $GLOBALS['abilities'] as $ab ) {
	$m = $ab->get_meta();
	$all_private = $all_private && false === $m['mcp']['public'];
	$all_071     = $all_071 && false === \WP\MCP\Abilities\McpAbilityExposure::is_public( $ab );
	$all_050     = $all_050 && false === \WP\MCP\Abilities\RankMathExposureProbe::probe( $ab );
}
ok( $all_private, 'M-2 every ability meta.mcp.public === false' );
ok( $all_071, 'M-2 REAL mcp-adapter 0.7.1 McpAbilityExposure: not public -> off the default server' );
ok( $all_050, 'M-2 REAL Rank Math vendored adapter 0.5.0 helper: not public -> off the OAuth execute-ability' );
$head_meta = new WP_Ability( 'x', array( 'meta' => array( 'mcp' => array( 'public' => true, 'type' => 'tool' ) ) ) );
ok( true === \WP\MCP\Abilities\McpAbilityExposure::is_public( $head_meta ) && true === \WP\MCP\Abilities\RankMathExposureProbe::probe( $head_meta ), 'M-2 control: HEAD meta (public=true) IS exposed by both adapters' );
$default_list = array();
foreach ( wp_get_abilities() as $ab ) { if ( \WP\MCP\Abilities\McpAbilityExposure::is_public( $ab ) ) { $default_list[] = $ab->get_name(); } }
ok( array() === $default_list, 'M-2 default-server discover (DefaultServerFactory filter) returns 0 BT-MCP abilities' );

// Discovery on the new route, end to end through the transport gate.
$GLOBALS['app_uuid'] = APW;
$list = mcp_call( $adapter, '/bt-mcp/mcp', 'tools/list' );
ok( is_array( $list ) && 3 === count( $list ), 'M-2 discovery: tools/list on /bt-mcp/mcp returns 3 tools', code( $list ) );
$run = mcp_call( $adapter, '/bt-mcp/mcp', 'tools/call', array( 'name' => 'bt-mcp/search-tools' ) );
ok( is_array( $run ) && 151 === $run['count'], 'M-2 discovery: tools/call search-tools executes', code( $run ) );
$run = mcp_call( $adapter, '/bt-mcp/mcp', 'tools/call', array( 'name' => 'bt-mcp/execute-tool', 'arguments' => array( 'name' => 'wp_count_posts' ) ) );
ok( is_array( $run ) && 'wp_count_posts' === $run['ran'], 'M-2 discovery: tools/call execute-tool reaches the registry', code( $run ) );
ok( 'rest_no_route' === code( mcp_call( $adapter, '/mcp/mcp-adapter-default-server', 'tools/list' ) ), 'M-2 stub sanity: unknown route -> rest_no_route' );

/* =============================================================== M-1 */
fresh();
ok( 'bt_mcp_app_password_required' === code( BT_MCP_Server::transport_check() ), 'M-1 pinned user WITHOUT app password (cookie/OAuth) refused' );
$r = BT_MCP_Server::transport_check();
ok( is_wp_error( $r ) && 401 === $r->get_error_data()['status'], 'M-1 refusal is 401' );
// OAuth path: a bearer transport calls wp_set_current_user() for the pinned user, no app password.
fresh(); $GLOBALS['uid'] = 0; wp_set_current_user( 5 );
ok( 'bt_mcp_app_password_required' === code( BT_MCP_Server::transport_check() ), 'M-1 OAuth-style wp_set_current_user(pinned) refused' );
fresh(); $GLOBALS['app_uuid'] = '';
ok( 'bt_mcp_app_password_required' === code( BT_MCP_Server::transport_check() ), 'M-1 empty uuid refused' );
fresh(); $GLOBALS['app_uuid'] = APW;
ok( true === BT_MCP_Server::transport_check(), 'M-1 app password + pinned user allowed' );
fresh(); $GLOBALS['app_uuid'] = APW; $GLOBALS['opts']['bt_mcp_app_password_uuid'] = APW;
ok( true === BT_MCP_Server::transport_check(), 'M-1 UUID pin: matching credential allowed' );
fresh(); $GLOBALS['app_uuid'] = strtoupper( APW ); $GLOBALS['opts']['bt_mcp_app_password_uuid'] = APW;
ok( true === BT_MCP_Server::transport_check(), 'M-1 UUID pin: case-insensitive match' );
fresh(); $GLOBALS['app_uuid'] = 'ffffffff-0000-4000-8000-000000000005'; $GLOBALS['opts']['bt_mcp_app_password_uuid'] = APW;
$r = BT_MCP_Server::transport_check();
ok( 'bt_mcp_wrong_credential' === code( $r ) && is_wp_error( $r ) && 403 === $r->get_error_data()['status'], 'M-1 UUID pin: other app password of the same user refused 403' );
fresh(); $GLOBALS['uid'] = 7; $GLOBALS['app_uuid'] = 'b1b2c3d4-0000-4000-8000-000000000007';
ok( 'bt_mcp_wrong_user' === code( BT_MCP_Server::transport_check() ), 'M-1 other user with own app password still wrong_user' );
fresh(); $GLOBALS['app_uuid'] = null;
ok( 'rest_forbidden' === code( mcp_call( $adapter, '/bt-mcp/mcp', 'tools/list' ) ), 'M-1 discovery on /bt-mcp/mcp without app password -> transport denied' );
fresh(); $GLOBALS['app_uuid'] = APW; $GLOBALS['opts']['bt_mcp_connecting_user'] = 0;
ok( 'bt_mcp_no_connecting_user' === code( BT_MCP_Server::transport_check() ), 'M-1 N-37a still holds: unset pin denies before credential check' );

/* =============================================================== A-5 */
fresh(); $GLOBALS['uid'] = 0;
BT_MCP_Server::transport_check( new FakeRequest( '/bt-mcp/mcp' ) );
$rows = audit_rows( 'bt-mcp/transport' );
ok( 1 === count( $rows ), 'A-5 anon denial writes one audit row' );
ok( 'denied' === $rows[0]['result'] && 'bt_mcp_not_logged_in' === $rows[0]['detail'], 'A-5 row result=denied detail=code' );
ok( 'route=/bt-mcp/mcp' === $rows[0]['target'], 'A-5 row target carries the route', $rows[0]['target'] );
fresh(); $GLOBALS['uid'] = 7;
BT_MCP_Server::transport_check();
$rows = audit_rows( 'bt-mcp/transport' );
ok( 1 === count( $rows ) && 'bt_mcp_wrong_user' === $rows[0]['detail'] && 7 === $rows[0]['user_id'], 'A-5 wrong_user denial audited with the caller id' );
fresh(); BT_MCP_Server::transport_check();
ok( 'bt_mcp_app_password_required' === ( audit_rows( 'bt-mcp/transport' )[0]['detail'] ?? '' ), 'A-5 credential denial audited' );
fresh(); $GLOBALS['opts']['bt_mcp_connecting_user'] = 0; BT_MCP_Server::transport_check();
ok( 'bt_mcp_no_connecting_user' === ( audit_rows( 'bt-mcp/transport' )[0]['detail'] ?? '' ), 'A-5 no_connecting_user denial audited' );
fresh(); $GLOBALS['app_uuid'] = 'ffffffff-0000-4000-8000-000000000005'; $GLOBALS['opts']['bt_mcp_app_password_uuid'] = APW; BT_MCP_Server::transport_check();
ok( 'bt_mcp_wrong_credential' === ( audit_rows( 'bt-mcp/transport' )[0]['detail'] ?? '' ), 'A-5 wrong_credential denial audited' );
// Same request: transport + ability permission callbacks run the gate repeatedly -> one row.
fresh(); $GLOBALS['uid'] = 7;
for ( $i = 0; $i < 4; $i++ ) { BT_MCP_Server::transport_check(); }
ok( 1 === count( audit_rows( 'bt-mcp/transport' ) ), 'A-5 repeated gate runs in one request -> one row' );
reset_req();
BT_MCP_Server::transport_check();
ok( 2 === count( audit_rows( 'bt-mcp/transport' ) ), 'A-5 next request -> next row' );
// Rate limit: 30 rows per code per window, then silent (denial itself unchanged).
fresh(); $GLOBALS['uid'] = 0;
for ( $i = 0; $i < 45; $i++ ) { reset_req(); $r = BT_MCP_Server::transport_check(); }
ok( 30 === count( audit_rows( 'bt-mcp/transport' ) ), 'A-5 flood capped at 30 rows per window', (string) count( audit_rows( 'bt-mcp/transport' ) ) );
ok( 'bt_mcp_not_logged_in' === code( $r ), 'A-5 capped calls are still denied' );
$k = 'bt_mcp_deny_rl_' . substr( md5( 'bt_mcp_not_logged_in' ), 0, 12 );
ok( 600 === $GLOBALS['transient_ttl'][ $k ], 'A-5 window is 600 s' );
// Cap is per code: another code still logs.
$GLOBALS['uid'] = 7; reset_req(); BT_MCP_Server::transport_check();
ok( 31 === count( audit_rows( 'bt-mcp/transport' ) ), 'A-5 cap is per code' );
fresh(); $GLOBALS['app_uuid'] = APW; BT_MCP_Server::transport_check();
ok( 0 === count( audit_rows() ), 'A-5 allowed call writes no transport row' );

/* =============================================================== M-3 */
fresh();
ok( 'bt_mcp_bad_connecting_user' === code( m( 'BT_MCP_Admin', 'validate_pins',  99, 1, '' ) ), 'M-3 nonexistent connecting user refused' );
ok( 'bt_mcp_bad_connecting_user' === code( m( 'BT_MCP_Admin', 'validate_pins',  0, 1, '' ) ), 'M-3 connecting 0 refused' );
ok( 'bt_mcp_bad_admin_user' === code( m( 'BT_MCP_Admin', 'validate_pins',  5, 99, '' ) ), 'M-3 nonexistent admin user refused' );
ok( 'bt_mcp_admin_lacks_cap' === code( m( 'BT_MCP_Admin', 'validate_pins',  5, 7, '' ) ), 'M-3 admin user without manage_options refused' );
ok( 'bt_mcp_bad_app_password_uuid' === code( m( 'BT_MCP_Admin', 'validate_pins',  5, 1, 'not-a-uuid' ) ), 'M-3 malformed uuid refused' );
ok( 'bt_mcp_bad_app_password_uuid' === code( m( 'BT_MCP_Admin', 'validate_pins',  5, 1, 'b1b2c3d4-0000-4000-8000-000000000007' ) ), 'M-3 uuid of another user refused' );
$v = m( 'BT_MCP_Admin', 'validate_pins',  5, 1, strtoupper( APW ) );
ok( is_array( $v ) && APW === $v['uuid'] && 5 === $v['connecting'] && 1 === $v['admin'], 'M-3 Editor connecting + admin pin + own uuid accepted (uuid lower-cased)' );
ok( is_array( m( 'BT_MCP_Admin', 'validate_pins',  1, 1, '' ) ), 'M-3 admin as both pins accepted (Phase 2)' );

// Refusal writes nothing and is audited.
fresh(); $before = $GLOBALS['opts'];
$r = m( 'BT_MCP_Admin', 'apply_pins',  7, 7, '' );
ok( 'bt_mcp_admin_lacks_cap' === code( $r ) && $before === $GLOBALS['opts'], 'M-3 refused save changes no option' );
$rows = audit_rows( 'bt-mcp/admin-pin' );
ok( 1 === count( $rows ) && 'denied' === $rows[0]['result'] && 0 === strpos( $rows[0]['detail'], 'bt_mcp_admin_lacks_cap' ), 'M-3 refused save audited (denied + code)' );
// Accepted save writes all three and is audited with old->new.
fresh();
$r = m( 'BT_MCP_Admin', 'apply_pins',  5, 1, APW );
ok( true === $r && 5 === $GLOBALS['opts']['bt_mcp_connecting_user'] && 1 === $GLOBALS['opts']['bt_mcp_admin_user'] && APW === $GLOBALS['opts']['bt_mcp_app_password_uuid'], 'M-3 accepted save writes connecting/admin/uuid' );
$rows = audit_rows( 'bt-mcp/admin-pin' );
ok( 1 === count( $rows ) && 'ok' === $rows[0]['result'] && 'connecting 5->5 admin 1->1 uuid any->a1b2c3d4' === $rows[0]['detail'], 'M-3 accepted save audited old->new', $rows[0]['detail'] ?? '' );
ok( 'user_id=5' === $rows[0]['target'], 'M-3 audit target names the pinned user', $rows[0]['target'] ?? '' );
$r = m( 'BT_MCP_Admin', 'apply_pins',  5, 1, '' );
ok( ! isset( $GLOBALS['opts']['bt_mcp_app_password_uuid'] ), 'M-3 empty uuid clears the credential pin' );

// save() from $_POST.
fresh(); $GLOBALS['uid'] = 1;
$_POST = array( 'bt_mcp_save' => '1', 'bt_mcp_connecting_user' => ' 5 ', 'bt_mcp_admin_user' => '1', 'bt_mcp_app_password_uuid' => APW );
BT_MCP_Admin::save();
ok( 'bt_mcp_save' === $GLOBALS['nonce_checked'], 'M-3 save checks the nonce' );
ok( 5 === $GLOBALS['opts']['bt_mcp_connecting_user'] && 'success' === $GLOBALS['settings_errors'][0][1], 'M-3 save() via POST accepted' );
foreach ( array( '-3', '5abc', '1e3', '', 'x' ) as $bad ) {
	fresh(); $GLOBALS['uid'] = 1; $GLOBALS['users'][3] = array( 'manage_options' );
	$_POST = array( 'bt_mcp_save' => '1', 'bt_mcp_connecting_user' => $bad, 'bt_mcp_admin_user' => '1' );
	$before = $GLOBALS['opts'];
	BT_MCP_Admin::save();
	ok( $before === $GLOBALS['opts'] && 'error' === ( $GLOBALS['settings_errors'][0][1] ?? '' ), 'M-3 non-digit id "' . $bad . '" refused, nothing written' );
}
fresh(); $GLOBALS['uid'] = 7;
$_POST = array( 'bt_mcp_save' => '1', 'bt_mcp_connecting_user' => '7', 'bt_mcp_admin_user' => '7' );
$before = $GLOBALS['opts'];
BT_MCP_Admin::save();
ok( $before === $GLOBALS['opts'] && 0 === count( audit_rows() ), 'M-3 non-admin POST ignored entirely' );
fresh(); $GLOBALS['uid'] = 1;
$_POST = array( 'bt_mcp_save' => '1', 'bt_mcp_connecting_user' => '1' );
BT_MCP_Admin::save();
ok( 1 === $GLOBALS['opts']['bt_mcp_admin_user'], 'M-3 admin field omitted -> defaults to connecting user (then validated)' );

// 1.0.2: client_ip() sanitizes REMOTE_ADDR (Plugin Check InputNotSanitized / MissingUnslash).
$ip_row = static function ( $addr ) {
	fresh();
	if ( null === $addr ) {
		unset( $_SERVER['REMOTE_ADDR'] );
	} else {
		$_SERVER['REMOTE_ADDR'] = $addr;
	}
	BT_MCP_Audit::log( 'bt-mcp/ip-test', array(), 'ok', '' );
	$rows = audit_rows( 'bt-mcp/ip-test' );
	return 1 === count( $rows ) ? (string) $rows[0]['ip'] : 'NO-ROW';
};
$got = $ip_row( '203.0.113.9' );
ok( '203.0.113.9' === $got, '1.0.2 audit: a plain REMOTE_ADDR is logged unchanged', $got );
$got = $ip_row( '<b>203.0.113.9</b>' );
ok( '203.0.113.9' === $got, '1.0.2 audit: REMOTE_ADDR goes through sanitize_text_field()', $got );
$got = $ip_row( null );
ok( '' === $got, '1.0.2 audit: no REMOTE_ADDR logs an empty ip', $got );
unset( $_SERVER['REMOTE_ADDR'] );

echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . "\n";
