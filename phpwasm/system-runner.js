// Runs the B7 cache + diagnostics handler tests under real PHP 8.3 (php-wasm,
// no host PHP). Same shape as revisions-runner.js (B6): lint every plugin file
// with TOKEN_PARSE, then execute the harness against the real handler sources.
//
// Two passes: the main pass (no LSWCP_EMPTYCACHE) runs every group except the
// network-scope one; the second defines LSWCP_EMPTYCACHE and runs only that
// group, because a PHP constant cannot be undefined inside one process.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = path.join(__dirname, 'system-stubs.php');
const TESTS = path.join(__dirname, 'system-tests.php');

const SOURCES = [
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  '../bt-mcp-redact.php', // shared secret-key test, always loaded by bt-mcp.php
  '../class-bt-mcp-risk-rules.php', // dry_run reading shared with the classifier
  'class-bt-mcp-handlers-system-base.php',
  'class-bt-mcp-handlers-cache-urls.php',
  'class-bt-mcp-handlers-cache-system.php',
  'class-bt-mcp-handlers-system-health.php',
  'class-bt-mcp-handlers-system-log-cron.php',
  'class-bt-mcp-handlers-system-meta.php',
];

const MAIN_GROUPS = [
  'test_args',
  'test_gates',
  'test_cache_purge',
  'test_cache_urls',
  'test_site_health',
  'test_error_log',
  'test_cron_list',
  'test_cron_run',
  'test_audit',
  'test_meta',
  'test_diagnostics',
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
const stripRequire = (src) => src.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');

let procId = 141;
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
  const stubs = stripOpen(fs.readFileSync(STUBS, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const sources = SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');

  const runPass = async (label, groups, prefix = '') => {
    const footer =
      "\n$groups = array('" + groups.join("','") + "');\n" +
      "foreach ($groups as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

    const code = '<?php\n' + prefix + stubs + '\n' + tests + '\n' + sources + '\n' + footer;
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
    console.log(label + ': passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
    const groupsOut = text.split('\n').filter((l) => l.startsWith('GROUP '));
    console.log(groupsOut.join('\n'));
    if (fails.length) console.log(fails.join('\n'));
    if (!fails.length && !result.length) console.log(text.split('\n').slice(-40).join('\n'));
    return {
      ok: !fails.length && !!result.length,
      passes: parseInt(result[0] || '0', 10),
      fails: parseInt(result[1] || '0', 10) + fails.length,
    };
  };

  const main = await runPass('system functional', MAIN_GROUPS);
  const net = await runPass(
    'network-scope functional',
    ['test_cache_network_scope'],
    "define('LSWCP_EMPTYCACHE', true);\n"
  );

  const totalPasses = main.passes + net.passes;
  const totalFails = main.fails + net.fails;
  console.log('TOTAL passes=' + totalPasses + ' fails=' + totalFails);
  process.exit(bad || totalFails || !main.ok || !net.ok ? 1 : 0);
})();
