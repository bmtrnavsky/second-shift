// Code Snippets tools (hand-built, no abilities bridge, no core fallback) under
// real PHP 8.3 (php-wasm, no host PHP).
//
// Same shape as snapshots-runner.js: lint every plugin file with TOKEN_PARSE,
// then run the harness against the real sources: catalog, capabilities, audit,
// registry (lazy load stripped), system-base and the snippets handlers. Stubs:
// b9-stubs.php, then snippets-stubs.php. The namespaced fake Code Snippets
// plugin is written to /fake/code-snippets.php and required by the tests after
// the plugin-absent group.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php'), path.join(__dirname, 'snippets-stubs.php')]
const FAKE = path.join(__dirname, 'snippets-fake-plugin.php');
const TESTS = path.join(__dirname, 'snippets-tests.php');

const TOOL_SOURCES = [
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  '../bt-mcp-redact.php', // shared secret-key test, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-system-base.php',
  '../modules/class-bt-mcp-handlers-snippets.php',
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
  path.join(PLUGIN, 'includes', 'class-bt-mcp-modules.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-risk-rules.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-ability-policy.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-mail-file-switches.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-snippet-check.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-undo.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-queue.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-registry.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-lifecycle.php'),
  path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin-approvals.php'),
];

const GROUPS = [
  'test_unavailable',
  'test_catalog',
  'test_gates',
  'test_list',
  'test_get',
  'test_save_create',
  'test_save_update',
  'test_activate',
  'test_deactivate',
  'test_safe_mode',
  'test_no_execution',
  'test_comment_stripping',
  'test_change_guard',
  'test_sentinel_snippet_lock',
  'test_code_rules_and_switch',
  'test_safe_html_attribute_order',
  'test_snippet_tools_off',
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
const stripRequire = (src) => src.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];\n/g, "\t\t// lazy load stubbed: every handler source is concatenated.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

let procId = 711;
const makePhp = async () => {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } });
  return new PHP(runtime);
};

(async () => {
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

  const php = await makePhp();
  // Real source files inside the wasm FS, for the source-shape assertions.
  php.mkdir('/src/includes/tools');
  php.mkdir('/src/includes/admin');
  php.mkdir('/src/includes/modules');
  for (const f of files) {
    const rel = path.relative(PLUGIN, f).replace(/\\/g, '/');
    if (rel.startsWith('includes/tools/') || rel.startsWith('includes/modules/') || rel.startsWith('includes/admin/') || rel === 'uninstall.php') {
      php.writeFile('/src/' + rel, fs.readFileSync(f, 'utf8'));
    }
  }

  php.mkdir('/fake');
  php.writeFile('/fake/code-snippets.php', fs.readFileSync(FAKE, 'utf8'));

  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const handlers = TOOL_SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');
  const core = CORE_SOURCES.map((f) => stripLazyLoad(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');

  const footer =
    "\n$GLOBALS['plugin_root'] = '/src'; $GLOBALS['plugin_tools'] = '/src/includes/tools'; $GLOBALS['plugin_modules'] = '/src/includes/modules';\n" +
    "BT_MCP_Modules::init();\n" +
    "$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + tests + '\n' + handlers + '\n' + core + '\n' + footer;
  let text = '';
  try {
    const r = await php.run({ code });
    text = r.text || '';
    if (!text.includes('RESULT')) {
      console.log('no RESULT line; output tail follows');
      console.log(text.slice(-3000));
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
  if (fails.length) console.log(fails.join('\n'));
  console.log('snippets functional: passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
  process.exit(result.length && !fails.length && bad === 0 ? 0 : 1);
})();
