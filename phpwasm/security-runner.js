// Security packet harness: notice/onboarding, lifecycle, scoped credentials,
// prompt-injection taint. Real plugin classes, WordPress modelled by
// b9-stubs.php plus security-stubs.php (screens, CRON registry, transients).
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || require('path').resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php')];
const EXTRA = path.join(__dirname, 'security-stubs.php');
const TESTS = path.join(__dirname, 'security-tests.php');

const CORE_SOURCES = [
  'includes/bt-mcp-tool-catalog.php',
  'includes/class-bt-mcp-capabilities.php',
  'includes/class-bt-mcp-yolo-switches.php',
  'includes/class-bt-mcp-change-lock.php',
  'includes/class-bt-mcp-site-check.php',
  'includes/class-bt-mcp-change-guard.php',
  'includes/class-bt-mcp-yolo-night.php',
  'includes/class-bt-mcp-audit.php',
  'includes/class-bt-mcp-risk-rules.php',
  'includes/class-bt-mcp-presets.php',
  'includes/class-bt-mcp-onboarding.php',
  'includes/class-bt-mcp-lifecycle.php',
  'includes/class-bt-mcp-server.php',
  'includes/class-bt-mcp-trust.php',
  'includes/class-bt-mcp-undo.php',
  'includes/class-bt-mcp-queue.php',
  'includes/class-bt-mcp-registry.php',
]
  .map((p) => path.join(PLUGIN, p))
  .filter((p) => fs.existsSync(p));

const GROUPS = [
  'test_onboarding',
  'test_lifecycle',
  'test_client_ip',
  'test_scoped_credentials',
  'test_prompt_injection',
];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else if (e.name.endsWith('.php')) out.push(full);
  }
  return out;
}

const stripOpen = (src) => src.replace(/\r\n/g, '\n').replace(/^<\?php\s*/, '');
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];\n/g, "\t\t// lazy load stubbed: security paths never execute handlers.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

let procId = 611;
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

  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const extra = stripOpen(fs.readFileSync(EXTRA, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const core = CORE_SOURCES.map((f) => stripLazyLoad(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');

  const footer =
    "\n$GLOBALS['missing'] = 0;\n$GLOBALS['skipped'] = 0;\n$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  if (!function_exists($t)) { echo 'GROUP ' . $t . ' SKIPPED (group not in this branch)' . \"\\n\"; $GLOBALS['skipped']++; continue; }\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'MISSING groups=' . $GLOBALS['missing'] . ' skipped=' . $GLOBALS['skipped'] . \"\\n\";\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + extra + '\n' + tests + '\n' + core + '\n' + footer;
  const php = await makePhp();
  const r = await php.run({ code });
  const text = r.text || '';
  console.log(text.trim());
  if (!text.includes('RESULT')) {
    console.log('NO RESULT LINE');
    if (r.errors) console.log(String(r.errors).slice(0, 4000));
  }

  // Node-side artifact checks: php-wasm cannot see host paths, so repo docs
  // are asserted here rather than inside PHP.
  let docFails = 0;
  const guidePath = path.join(PLUGIN, '..', 'docs', 'connect', 'CONNECT-GUIDE.md');
  if (fs.existsSync(guidePath)) {
    const guide = fs.readFileSync(guidePath, 'utf8');
    const needs = [
      ['claude mcp add --transport http', 'guide: Claude Code command'],
      ['.cursor/mcp.json', 'guide: Cursor config path'],
      ['ChatGPT', 'guide: ChatGPT section'],
      ['Authorization: Basic', 'guide: Basic auth header'],
      ['Not supported today', 'guide: ChatGPT limitation stated'],
    ];
    for (const [needle, label] of needs) {
      if (guide.includes(needle)) console.log('DOC OK ' + label);
      else { console.log('DOC FAIL ' + label); docFails++; }
    }
  } else {
    console.log('DOC MISSING docs/connect/CONNECT-GUIDE.md');
    docFails++;
  }

  // Uninstall-list drift guard: every bt_mcp_* option the plugin reads must
  // appear in BT_MCP_Lifecycle::OPTIONS, or uninstall leaves it behind.
  const lifecyclePath = path.join(PLUGIN, 'includes', 'class-bt-mcp-lifecycle.php');
  if (fs.existsSync(lifecyclePath)) {
    const lifecycle = fs.readFileSync(lifecyclePath, 'utf8');
    const block = (lifecycle.match(/const OPTIONS = array\(([\s\S]*?)\);/) || [])[1] || '';
    const listed = new Set([...block.matchAll(/'(bt_mcp_[a-z_]+)'/g)].map((m) => m[1]));
    const read = new Set();
    for (const f of walk(PLUGIN)) {
      const src = fs.readFileSync(f, 'utf8');
      for (const m of src.matchAll(/get_option\(\s*'(bt_mcp_[a-z_]+)'/g)) read.add(m[1]);
    }
    const missing = [...read].filter((o) => !listed.has(o));
    if (missing.length) {
      console.log('DOC FAIL uninstall leaves options: ' + missing.join(', '));
      docFails++;
    } else {
      console.log('DOC OK uninstall covers all ' + read.size + ' bt_mcp_* options');
    }
  }
  console.log('DOC RESULT fails=' + docFails);

  const pass = text.includes('fails=0') && text.includes('MISSING groups=0') && docFails === 0;
  process.exit(pass ? 0 : 1);
})();
