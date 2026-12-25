// Host battery harness: lints plugin/scripts/host-battery.php, then runs its
// --dry-run path under php-wasm against the REAL media URL guard, with WP
// modelled by stubs. Proves three things:
//   1. every hostile URL in the battery table is refused with the expected code;
//   2. the control URL is still allowed (the battery is not a blanket deny);
//   3. the battery's own checker reports failures when handed a broken guard
//      (a test that cannot fail proves nothing).
// Network probes (DNS, loopback) are SKIPped by --dry-run and are covered by
// docs/security/HOST-BATTERY.md for the real host run.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || require('path').resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const SCRIPT = path.join(PLUGIN, 'scripts', 'host-battery.php');
const DOC = path.join(PLUGIN, '..', 'docs', 'security', 'HOST-BATTERY.md');
const MEDIA = [
  path.join(PLUGIN, 'includes', 'tools', 'class-bt-mcp-handlers-media.php'),
  path.join(PLUGIN, 'includes', 'tools', 'class-bt-mcp-handlers-media-remote.php'),
];

const stripOpen = (s) => s.replace(/\r\n/g, '\n').replace(/^<\?php\s*/, '');
const stripGuards = (s) => s.replace(/if \( ! defined\( 'ABSPATH' \) \) \{\s*exit;\s*\}/g, '');
// media-remote.php require_once's media.php from __DIR__. Both files are
// concatenated below, so that include would load a second copy of every media
// function from a path that does not exist inside php-wasm. Drop it and keep
// the concatenated definitions (same pattern as b9-runner's stripRequire).
const stripRequire = (s) => s.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');

const STUBS = `
define('ABSPATH', '/');
class WP_Error {
  public $code; public $message; public $data;
  function __construct($code = '', $message = '', $data = array()) { $this->code = $code; $this->message = $message; $this->data = $data; }
  function get_error_code() { return $this->code; }
  function get_error_message() { return $this->message; }
  function get_error_data() { return $this->data; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function apply_filters($hook, $value) { return $value; }
function esc_url_raw($url, $schemes = null) { return (string) $url; }
function wp_http_validate_url($url) { return (string) $url; }
function wp_json_encode($v) { return json_encode($v); }
function home_url($p = '') { return 'https://example.test' . $p; }
function get_bloginfo($k = '') { return '7.1.3'; }
function wp_using_ext_object_cache() { return false; }
function wp_remote_get($url, $args = array()) { return new WP_Error('host_battery_network_disabled', 'stub'); }
function wp_remote_retrieve_response_code($r) { return 0; }
function printf_ok() {}
`;

// Flags must exist BEFORE the battery body: the script reads $args where it
// sits in eval-file order, and everything below is concatenated top to bottom.
const ARGS = `
$args = array('--dry-run');
`;

const NEGATIVE = `
// Negative control: a guard that allows everything must make the battery red.
$cases = bt_mcp_hostbattery_url_cases();
$lenient = function ($url) { return true; };
$broken = bt_mcp_hostbattery_check_urls($lenient, $cases);
$bad = 0;
foreach ($broken as $row) { if (!$row['ok']) { $bad++; } }
echo 'NEGATIVE detected=' . $bad . ' of ' . count($broken) . "\\n";
`;

(async () => {
  let fails = 0;
  const lint = async (file) => {
    const src = fs.readFileSync(file, 'utf8');
    const b64 = Buffer.from(src, 'utf8').toString('base64');
    const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1201 } });
    const php = new PHP(runtime);
    const r = await php.run({
      code:
        "<?php $c = base64_decode('" + b64 + "');\n" +
        "try { token_get_all($c, TOKEN_PARSE); echo 'OK'; } catch (Throwable $e) { echo 'FAIL ' . $e->getMessage() . ' line ' . $e->getLine(); }",
    });
    const out = (r.text || '').trim();
    console.log('php syntax: ' + path.basename(file) + ' ' + (out.startsWith('OK') ? 'ok' : out));
    if (!out.startsWith('OK')) fails++;
  };

  await lint(SCRIPT);
  await lint(MEDIA[0]);
  await lint(MEDIA[1]);

  const stubs = STUBS;
  const media = MEDIA.map((f) => stripRequire(stripGuards(stripOpen(fs.readFileSync(f, 'utf8'))))).join('\n');
  const battery = stripOpen(fs.readFileSync(SCRIPT, 'utf8')).replace(/^exit\( \$\w+ > 0 \? 1 : 0 \);\s*$/m, '');
  const code = '<?php\n' + stubs + '\n' + ARGS + '\n' + media + '\n' + battery + '\n';

  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1202 } });
  const php = new PHP(runtime);
  const r = await php.run({ code });
  const text = (r.text || '').trim();
  console.log(text);
  if (r.errors) console.log('PHP ERRORS: ' + String(r.errors).slice(0, 2000));

  const summary = text.match(/BATTERY pass=(\d+) fail=(\d+) skip=(\d+)/);
  if (!summary) {
    console.log('FAIL battery: no BATTERY summary line');
    fails++;
  } else {
    const [, pass, bad, skip] = summary;
    console.log(`CHECK battery summary pass=${pass} fail=${bad} skip=${skip}`);
    if (bad !== '0') fails++;
    if (Number(pass) < 9) { console.log('FAIL battery: fewer URL cases ran than expected'); fails++; }
    if (skip !== '1') { console.log('FAIL battery: dry-run must skip exactly the live block'); fails++; }
    if (text.includes('ssrf.url') && /ssrf\.url\s+FAIL/.test(text)) { console.log('FAIL battery: a hostile URL was not refused'); fails++; }
  }

  // The negative control runs in a second process (the first one ends in exit()).
  const runtime2 = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 1203 } });
  const php2 = new PHP(runtime2);
  const r2 = await php2.run({ code: '<?php\n' + stubs + '\n' + ARGS + '\n' + media + '\n' + battery + '\n' + NEGATIVE });
  const neg = (r2.text || '').trim();
  const negLine = (neg.match(/NEGATIVE detected=(\d+) of (\d+)/) || []);
  if (!negLine.length) {
    console.log('FAIL battery: negative control did not run');
    fails++;
  } else {
    const detected = Number(negLine[1]);
    const total = Number(negLine[2]);
    console.log(`CHECK negative control detected=${detected}/${total}`);
    if (detected < total - 1) { console.log('FAIL battery: a permissive guard would slip through'); fails++; }
  }

  // Doc drift: every probe family the script prints must be explained.
  if (!fs.existsSync(DOC)) {
    console.log('DOC MISSING docs/security/HOST-BATTERY.md');
    fails++;
  } else {
    const doc = fs.readFileSync(DOC, 'utf8');
    const needs = [
      ['ssrf.url', 'probe: URL table'],
      ['ssrf.resolve', 'probe: live resolution'],
      ['loopback.guard', 'probe: self-origin SSRF'],
      ['env.transport', 'env: WP_Http transport'],
      ['--dry-run', 'flag: dry-run'],
      ['wp eval-file', 'how to run'],
      ['Hostinger', 'host named'],
      ['LiteSpeed', 'stack named'],
    ];
    for (const [needle, label] of needs) {
      if (doc.includes(needle)) console.log('DOC OK ' + label);
      else { console.log('DOC FAIL ' + label); fails++; }
    }
  }

  console.log('HOST BATTERY RESULT fails=' + fails);
  process.exit(fails === 0 ? 0 : 1);
})();
