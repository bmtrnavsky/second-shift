// N-37a probe: transport gate fails closed on an unset/0 pin, and activation
// never stores 0. Runs the real BT_MCP_Server class and the real
// bt_mcp_activate() body (extracted from bt-mcp.php) under php-wasm 8.3.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const stripOpen = (s) => s.replace(/^<\?php\s*/, '');

const server = stripOpen(fs.readFileSync(path.join(PLUGIN, 'includes', 'class-bt-mcp-server.php'), 'utf8'));
const boot = fs.readFileSync(path.join(PLUGIN, 'bt-mcp.php'), 'utf8');
const m = boot.match(/function bt_mcp_activate\(\) \{[\s\S]*?\r?\n\}\r?\n/);
if (!m) { console.log('could not extract bt_mcp_activate'); process.exit(1); }
// Smart mode: activation runs bt_mcp_upgrade_schema() (tables + yolo->smart migration).
const u = boot.match(/function bt_mcp_upgrade_schema\(\) \{[\s\S]*?\r?\n\}\r?\n/);
if (!u) { console.log('could not extract bt_mcp_upgrade_schema'); process.exit(1); }

const stubs = `
define('ABSPATH', '/');
$GLOBALS['opts'] = array(); $GLOBALS['uid'] = 0; $GLOBALS['logged'] = false;
$GLOBALS['passes'] = 0; $GLOBALS['fails'] = 0;
class WP_Error { public $c; public $d; function __construct($c='', $m='', $d=array()) { $this->c=$c; $this->d=$d; } function get_error_code() { return $this->c; } function get_error_data() { return $this->d; } }
function is_wp_error($x) { return $x instanceof WP_Error; }
function get_option($k, $d=false) { return array_key_exists($k, $GLOBALS['opts']) ? $GLOBALS['opts'][$k] : $d; }
function update_option($k, $v) { $GLOBALS['opts'][$k] = $v; return true; }
function get_current_user_id() { return $GLOBALS['uid']; }
function is_user_logged_in() { return $GLOBALS['logged']; }
class BT_MCP_Audit { static function create_table() {} static function log($t,$a,$r,$d='') { $GLOBALS['audit'][] = array($t,$r,$d); return 1; } }
class BT_MCP_Undo { public static $after = true; static function create_table() { $GLOBALS['tables_made'][] = 'undo'; } static function has_after_sha_column() { return self::$after; } }
class BT_MCP_Queue { public static $scope = true; public static $type = true; public static $apppw = true; static function create_table() { $GLOBALS['tables_made'][] = 'pending'; } static function has_scope_column() { return self::$scope; } static function has_type_column() { return self::$type; } static function has_app_password_column() { return self::$apppw; } }
class BT_MCP_Presets { static function create_table() { $GLOBALS['tables_made'][] = 'tokens'; } static function migrate_existing() { $GLOBALS['migrated'][] = true; return array('migrated' => false, 'reason' => 'stub'); } }
class BT_MCP_Capabilities { static function yolo_acked() { $a = get_option('bt_mcp_yolo_ack', false); return is_array($a) && !empty($a['user_id']) && !empty($a['time']); } }
function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
function set_transient($k, $v, $ttl = 0) { $GLOBALS['transients'][$k] = $v; return true; }
// M-1: these N-37 cases model an Application-Password request (mustfix-runner.js covers the credential gate).
function rest_get_authenticated_app_password() { return '0b7c4a7e-1111-4222-8333-944455556666'; }
function ok($c, $l) { if ($c) { $GLOBALS['passes']++; } else { $GLOBALS['fails']++; echo "FAIL $l\\n"; } }
function code($r) { return is_wp_error($r) ? $r->get_error_code() : 'true'; }
`;

const tests = `
// --- transport gate
$GLOBALS['logged'] = false; $GLOBALS['uid'] = 0;
ok('bt_mcp_not_logged_in' === code(BT_MCP_Server::transport_check()), 'anon refused');
$GLOBALS['logged'] = true; $GLOBALS['uid'] = 5;
$GLOBALS['opts'] = array();
$r = BT_MCP_Server::transport_check();
ok('bt_mcp_no_connecting_user' === code($r) && 403 === $r->get_error_data()['status'], 'unset pin denies (was fail-open)');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => 0);
ok('bt_mcp_no_connecting_user' === code(BT_MCP_Server::transport_check()), 'stored 0 pin denies');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => '-3');
ok('bt_mcp_no_connecting_user' === code(BT_MCP_Server::transport_check()), 'negative pin denies');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => 1);
ok('bt_mcp_wrong_user' === code(BT_MCP_Server::transport_check()), 'other user refused');
$GLOBALS['uid'] = 1;
ok(true === BT_MCP_Server::transport_check(), 'pinned user allowed');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => '1');
ok(true === BT_MCP_Server::transport_check(), 'pinned user allowed (string option)');

// --- activation
$GLOBALS['opts'] = array(); $GLOBALS['uid'] = 0;
bt_mcp_activate();
ok(!array_key_exists('bt_mcp_connecting_user', $GLOBALS['opts']), 'WP-CLI activation (uid 0) stores no connecting user');
ok(!array_key_exists('bt_mcp_admin_user', $GLOBALS['opts']), 'WP-CLI activation (uid 0) stores no admin user');
$GLOBALS['uid'] = 7;
bt_mcp_activate();
ok(7 === $GLOBALS['opts']['bt_mcp_connecting_user'] && 7 === $GLOBALS['opts']['bt_mcp_admin_user'], 'later real-user activation pins');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => 0, 'bt_mcp_admin_user' => 0); $GLOBALS['uid'] = 2;
bt_mcp_activate();
ok(2 === $GLOBALS['opts']['bt_mcp_connecting_user'] && 2 === $GLOBALS['opts']['bt_mcp_admin_user'], 'legacy stored 0 is re-pinned');
$GLOBALS['opts'] = array('bt_mcp_connecting_user' => 1, 'bt_mcp_admin_user' => 1); $GLOBALS['uid'] = 9;
bt_mcp_activate();
ok(1 === $GLOBALS['opts']['bt_mcp_connecting_user'] && 1 === $GLOBALS['opts']['bt_mcp_admin_user'], 'existing pin not overwritten by reactivation');

// --- Smart mode schema v3 + one-time migration (spec section 3)
$GLOBALS['tables_made'] = array();
$GLOBALS['opts'] = array('bt_mcp_mode' => 'yolo'); $GLOBALS['uid'] = 0; $GLOBALS['audit'] = array();
bt_mcp_activate();
ok('smart' === $GLOBALS['opts']['bt_mcp_mode'], 'stored yolo with no ack migrates to smart');
ok('9' === $GLOBALS['opts']['bt_mcp_db_version'], 'db_version bumped to 9 (queue password column and account list)');
ok(array('undo','pending','tokens') === $GLOBALS['tables_made'], 'activation creates the undo, pending and tokens tables');
ok(!empty($GLOBALS['audit']) && false !== strpos(end($GLOBALS['audit'])[2], 'yolo->smart'), 'migration is audited');
$GLOBALS['opts'] = array('bt_mcp_mode' => 'yolo', 'bt_mcp_yolo_ack' => array('user_id' => 1, 'time' => 1700000000));
bt_mcp_activate();
ok('yolo' === $GLOBALS['opts']['bt_mcp_mode'], 'acked yolo is kept');
$GLOBALS['opts'] = array('bt_mcp_mode' => 'safe');
bt_mcp_activate();
ok('safe' === $GLOBALS['opts']['bt_mcp_mode'], 'safe is untouched by the migration');
$GLOBALS['opts'] = array();
bt_mcp_activate();
ok(!array_key_exists('bt_mcp_mode', $GLOBALS['opts']), 'missing mode is left missing (resolves to smart at read time)');

// --- Schema v7 only stamps when the pending queue scope and type columns exist
$GLOBALS['opts'] = array('bt_mcp_db_version' => '5'); $GLOBALS['audit'] = array();
BT_MCP_Queue::$scope = false;
bt_mcp_activate();
ok('5' === $GLOBALS['opts']['bt_mcp_db_version'], 'schema stays at 5 until the scope column exists');
ok(!empty($GLOBALS['audit']) && false !== strpos(end($GLOBALS['audit'])[2], 'upgrade incomplete'), 'incomplete upgrade is audited');
BT_MCP_Queue::$scope = true;
$GLOBALS['opts'] = array('bt_mcp_db_version' => '5');
BT_MCP_Undo::$after = false;
bt_mcp_activate();
ok('7' === $GLOBALS['opts']['bt_mcp_db_version'], 'schema stops at 7 until the after-state column exists');
BT_MCP_Undo::$after = true;
BT_MCP_Queue::$apppw = false;
bt_mcp_activate();
ok('8' === $GLOBALS['opts']['bt_mcp_db_version'], 'schema stops at 8 until the queue password column exists');
BT_MCP_Queue::$apppw = true;
bt_mcp_activate();
ok('9' === $GLOBALS['opts']['bt_mcp_db_version'], 'schema advances to 9 once every column exists');

echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . "\\n";
`;

(async () => {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 937 } });
  const php = new PHP(runtime);
  const r = await php.run({ code: '<?php\n' + stubs + '\n' + server + '\n' + u[0] + '\n' + m[0] + '\n' + tests });
  const text = r.text || '';
  console.log(text.trim() || (r.errors || '').slice(-3000));
  const res = text.match(/RESULT passes=(\d+) fails=(\d+)/);
  process.exit(res && res[2] === '0' ? 0 : 1);
})();
