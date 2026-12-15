// Runs the B6 revision + history handler tests under real PHP 8.3 (php-wasm, no
// host PHP). Same shape as appearance-runner.js (B5): lint every plugin file with
// TOKEN_PARSE, then execute the harness against the real handler sources.
//
// Plugin path: BT_MCP_PLUGIN env var, else the repo tree (B6 works in the repo,
// not the scratch copy). The scratch copy of the plugin is not read here.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = path.join(__dirname, 'revisions-stubs.php');
const TESTS = path.join(__dirname, 'revisions-tests.php');

// Load order matters only for constants; PHP hoists top-level functions.
const SOURCES = [
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-revisions-snapshots.php',
  'class-bt-mcp-handlers-revisions.php',
  'class-bt-mcp-handlers-revisions-history.php',
];

const GROUPS = [
  'test_args',
  'test_gates',
  'test_list',
  'test_get',
  'test_restore',
  'test_delete',
  'test_history_list',
  'test_history_diff',
  'test_history_apply',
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
const stripRequire = (src) =>
  src.replace(/^\s*require_once __DIR__ \. '\/class-bt-mcp-handlers-revisions(-history|-snapshots)?\.php';\s*$/gm, '');

(async () => {
  let procId = 131;
  const makePhp = async () => {
    const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } });
    return new PHP(runtime);
  };

  // --- 1. syntax check every plugin PHP file (php -l equivalent via TOKEN_PARSE)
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
  const stubs = stripOpen(fs.readFileSync(STUBS, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const sources = SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');

  const footer =
    "\n$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + tests + '\n' + sources + '\n' + footer;

  const php = await makePhp();
  let text = '';
  try {
    const r = await php.run({ code });
    text = r.text || '';
    if (!text.includes('RESULT')) {
      console.log('no RESULT line; stderr/output tail follows');
      console.log((r.errors || '').slice(-3000));
    }
  } catch (err) {
    text = String(err && err.message ? err.message : err);
    console.log('PHP run threw');
    console.log(text.slice(-3000));
  }

  const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
  const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
  console.log('revisions functional: passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
  const groups = text.split('\n').filter((l) => l.startsWith('GROUP '));
  console.log(groups.join('\n'));
  if (fails.length) console.log(fails.join('\n'));
  if (!fails.length && !result.length) console.log(text.split('\n').slice(-40).join('\n'));
  process.exit(bad || fails.length || !result.length ? 1 : 0);
})();
