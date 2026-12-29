// Runs the B9 handler tests under real PHP 8.3 (php-wasm, no host PHP).
//
// Same shape as b8-runner.js: lint every plugin file with TOKEN_PARSE, then
// execute the harness against the real handler sources. B9 additionally loads
// the REAL capabilities, audit, catalog and registry classes, with the
// registry's single lazy-load require_once stripped (every handler source is
// concatenated into the same file), so the dispatcher's gate 1, dangerous pin
// and audit row are the shipped code paths rather than a test double.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php')];
const TESTS = path.join(__dirname, 'b9-tests.php');

const TOOL_SOURCES = [
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  '../bt-mcp-redact.php', // shared secret-key test, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-system-base.php',
  'class-bt-mcp-handlers-users.php',
  'class-bt-mcp-handlers-users-write.php',
  'class-bt-mcp-handlers-users-meta.php',
  'class-bt-mcp-handlers-plugins.php',
  'class-bt-mcp-handlers-plugins-write.php',
  'class-bt-mcp-handlers-plugins-install.php',
  'class-bt-mcp-handlers-snapshots.php',
  'class-bt-mcp-handlers-site.php',
  'class-bt-mcp-handlers-rest.php',
  '../modules/class-bt-mcp-handlers-rankmath-globals.php', // 2 globals tools (seo domain)
  '../modules/class-bt-mcp-handlers-author-social.php', // 2 author social tools (users domain)
  '../modules/class-bt-mcp-handlers-litespeed-config.php', // 2 config tools (cache domain)
];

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
  path.join(PLUGIN, 'includes', 'class-bt-mcp-undo.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-queue.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-registry.php'),
];

const GROUPS = [
  'test_dispatch_gates',
  'test_audit_hashes_args',
  'test_dispatch_unknown_tool',
  'test_strict_args',
  'test_users_list_get',
  'test_user_create',
  'test_user_update',
  'test_user_delete',
  'test_user_meta_keys',
  'test_user_meta_write',
  'test_plugins_list',
  'test_plugins_toggle',
  'test_plugins_update',
  'test_plugins_install',
  'test_plugins_delete',
  'test_plugin_settings',
  'test_site_get',
  'test_site_update',
  'test_permalink_get',
  'test_permalink_update',
  'test_rest_guard',
  'test_prompt_injection',
  'test_sonnet_fixes',
];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else if (e.name.endsWith('.php')) out.push(full);
  }
  return out;
}

// Normalise CRLF first: a Windows checkout is CRLF while the index is LF, and
// stripLazyLoad()/stripRequire() below anchor on ";\n", so a CRLF working tree
// would leave the registry's require_once in place and fail on /tmp/wp paths.
const stripOpen = (src) => src.replace(/\r\n/g, '\n').replace(/^<\?php\s*/, '');
// Top-level require_once of a sibling handler file: the sources are concatenated.
const stripRequire = (src) => src.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');
// The registry's single lazy-load require: handlers are already in this file.
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];\n/g, "\t\t// lazy load stubbed: every handler source is concatenated.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

let procId = 411;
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
  const handlers = TOOL_SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');
  const core = CORE_SOURCES.map((f) => stripLazyLoad(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');

  const footer =
    "\n$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'AUDIT rows=' . ( isset( $GLOBALS['audit_total'] ) ? $GLOBALS['audit_total'] : 0 ) . \"\\n\";\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + tests + '\n' + handlers + '\n' + core + '\n' + footer;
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
  console.log('b9 functional: passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
  process.exit(result.length && !fails.length && bad === 0 ? 0 : 1);
})();
