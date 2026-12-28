// Runs the access-presets tests under real PHP 8.3 (php-wasm, no host PHP).
//
// Same shape as b9-runner.js: lint every plugin file with TOKEN_PARSE, then
// execute the harness against the REAL classes (catalog, capabilities,
// audit, risk rules, presets, undo, queue, registry, admin) with the
// registry's single lazy-load require_once stripped. b9-stubs.php models
// WordPress only; its wpdb shim answers the wp_bt_mcp_tokens table the same
// way it answers the undo and pending tables.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php')];
const TESTS = path.join(__dirname, 'presets-tests.php');

const CORE_SOURCES = [
  path.join(PLUGIN, 'includes', 'bt-mcp-tool-catalog.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-capabilities.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-yolo-switches.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-change-lock.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-site-check.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-change-guard.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-yolo-night.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-audit.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-risk-rules.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-presets.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-undo.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-queue.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-registry.php'),
  path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin.php'),
];

const GROUPS = [
  'test_templates',
  'test_preset_for_user',
  'test_mint',
  'test_revoke',
  'test_migrate',
  'test_strict_list',
  'test_abilities_follow_caps',
  'test_presets_free',
];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else if (e.name.endsWith('.php')) out.push(full);
  }
  return out;
}

const stripOpen = (src) => src.replace(/^<\?php\s*/, '');
// The registry's single lazy-load require: no handler sources are needed
// on the presets paths (search works off the catalog alone).
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];\n/g, "\t\t// lazy load stubbed: presets paths never execute handlers.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

let procId = 511;
const makePhp = async () => {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } });
  return new PHP(runtime);
};

(async () => {
  // --- 1. syntax check every plugin PHP file
  const files = walk(PLUGIN).sort();
  let bad = 0;
  for (const f of files) {
    const src = fs.readFileSync(f, 'utf8');
    const b64 = Buffer.from(src, 'utf8').toString('base64');
    const code =
      "<?php $c = base64_decode('" + b64 + "');\n" +
      "try { token_get_all($c, TOKEN_PARSE); echo 'OK'; }" +
      " catch (Throwable $e) { echo 'FAIL ' . $e->getMessage() . ' line ' . $e->getLine(); }";
    const php = await makePhp();
    const r = await php.run({ code });
    const out = (r.text || '').trim();
    if (!out.startsWith('OK')) {
      bad++;
      console.log('LINT FAIL ' + path.relative(PLUGIN, f) + ' :: ' + out);
    }
  }
  console.log('php syntax: ' + files.length + ' files, ' + bad + ' failures');

  // --- 2. functional tests
  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const core = CORE_SOURCES.map((f) => stripLazyLoad(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');

  const footer =
    "\n$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' + $t + ' threw ' + $e->getMessage() + ' @' + $e->getFile() + ':' + $e->getLine() + \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'AUDIT rows=' . ( isset( $GLOBALS['audit_total'] ) ? $GLOBALS['audit_total'] : 0 ) . \"\\n\";\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + tests + '\n' + core + '\n' + footer;
  const php = await makePhp();
  let text = '';
  try {
    const r = await php.run({ code });
    text = r.text || '';
    if (!text.includes('RESULT')) {
      console.log('no RESULT line; stderr/output tail follows');
      console.log((r.errors || '').slice(-4000));
    }
  } catch (err) {
    text = String(err && err.message ? err.message : err);
    console.log('PHP run threw');
    console.log(text.slice(-4000));
  }
  const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
  const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
  console.log(text.split('\n').filter((l) => l.startsWith('GROUP ')).join('\n'));
  console.log(text.split('\n').filter((l) => l.startsWith('AUDIT ')).join('\n'));
  if (fails.length) console.log(fails.join('\n'));
  console.log('presets functional: passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
  process.exit(result.length && !fails.length && bad === 0 ? 0 : 1);
})();
