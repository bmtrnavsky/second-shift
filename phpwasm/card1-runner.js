// One-click approvals: fresh-process harness.
//
// Park runs in one PHP process with no tool handler file concatenated; the
// plugin's includes/ tree is written into the wasm filesystem, so the
// registry's normal lazy require_once loads each tool file. Approve then runs
// in a NEW PHP process that concatenates only the core classes (no tool
// files). Four approve passes cover: one-click approve, a really changed
// target refused, a missing tool file said plainly, and a missing Code
// Snippets plugin said plainly.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php'), path.join(__dirname, 'snippets-stubs.php')];
const FAKE = path.join(__dirname, 'snippets-fake-plugin.php');
const TESTS_A = path.join(__dirname, 'card1-tests-a.php');
const TESTS_B = path.join(__dirname, 'card1-tests-b.php');

const CORE_SOURCES = [
  'includes/bt-mcp-tool-catalog.php',
  'includes/class-bt-mcp-capabilities.php',
  'includes/class-bt-mcp-yolo-switches.php',
  'includes/class-bt-mcp-change-lock.php',
  'includes/class-bt-mcp-site-check.php',
  'includes/class-bt-mcp-change-guard.php',
  'includes/class-bt-mcp-yolo-night.php',
  'includes/class-bt-mcp-audit.php',
  'includes/class-bt-mcp-modules.php',
  'includes/class-bt-mcp-risk-rules.php',
  'includes/class-bt-mcp-undo.php',
  'includes/class-bt-mcp-queue.php',
  'includes/class-bt-mcp-registry.php',
  'includes/admin/class-bt-mcp-admin-approvals.php',
  'includes/bt-mcp-args.php',
  'includes/bt-mcp-redact.php',
].map((p) => path.join(PLUGIN, p));

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else if (e.name.endsWith('.php')) out.push(full);
  }
  return out;
}

const stripOpen = (src) => src.replace(/\r\n/g, '\n').replace(/^<\?php\s*/, '');

let procId = 911;
const makePhp = async () => {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } });
  return new PHP(runtime);
};

function filesPayload(skip = []) {
  const out = {};
  for (const f of walk(path.join(PLUGIN, 'includes')).sort()) {
    const rel = path.relative(PLUGIN, f).replace(/\\/g, '/');
    if (skip.includes(rel)) continue;
    out[rel] = fs.readFileSync(f, 'utf8').replace(/\r\n/g, '\n');
  }
  return out;
}

function buildPass(label, testsFile, groups, state, skip) {
  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const tests = stripOpen(fs.readFileSync(testsFile, 'utf8'));
  const core = CORE_SOURCES.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const filesB64 = Buffer.from(JSON.stringify(filesPayload(skip)), 'utf8').toString('base64');
  const fakeB64 = Buffer.from(fs.readFileSync(FAKE, 'utf8'), 'utf8').toString('base64');
  const stateLine = state
    ? "$GLOBALS['card1_state'] = json_decode( base64_decode('" + Buffer.from(JSON.stringify(state), 'utf8').toString('base64') + "'), true );\n"
    : '';
  const footer =
    "\n$GLOBALS['card1_files'] = json_decode( base64_decode('" + filesB64 + "'), true );\n" +
    "foreach ( $GLOBALS['card1_files'] as $rel => $src ) {\n" +
    "  $path = BT_MCP_DIR . $rel;\n" +
    "  if ( ! is_dir( dirname( $path ) ) ) { @mkdir( dirname( $path ), 0777, true ); }\n" +
    "  file_put_contents( $path, $src );\n" +
    "}\n" +
    "$fake = base64_decode('" + fakeB64 + "');\n" +
    "if ( ! is_dir( '/fake' ) ) { @mkdir( '/fake', 0777, true ); }\n" +
    "file_put_contents( '/fake/code-snippets.php', $fake );\n" +
    stateLine +
    "BT_MCP_Modules::init();\n" +
    "$groups = array('" + groups.join("','") + "');\n" +
    "foreach ( $groups as $t ) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch ( Throwable $e ) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $label . ':' . $t . ' passes=' . ( $GLOBALS['passes'] - $p0 ) . ' fails=' . ( $GLOBALS['fails'] - $f0 ) . \"\\n\";\n" +
    "}\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";
  return { code: '<?php\n' + stubs + '\n' + tests + '\n' + core + '\n' + footer, label };
}

async function runPass(pass) {
  const php = await makePhp();
  let text = '';
  try {
    const r = await php.run({ code: pass.code });
    text = r.text || '';
    if (!text.includes('RESULT')) {
      console.log('no RESULT line in pass ' + pass.label + '; output tail:');
      console.log((text + '\n' + (r.errors || '')).slice(-4000));
    }
  } catch (err) {
    text = String(err && err.message ? err.message : err);
    console.log('PHP run threw in pass ' + pass.label + '\n' + text.slice(-4000));
  }
  const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
  const res = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
  console.log(text.split('\n').filter((l) => l.startsWith('GROUP ')).join('\n'));
  if (fails.length) console.log(fails.slice(0, 40).join('\n'));
  return { text, passes: res.length ? +res[0] : 0, fails: res.length ? +res[1] : 1, ok: res.length && fails.length === 0 && +res[1] === 0 };
}

(async () => {
  const files = walk(PLUGIN).sort();
  let lintBad = 0;
  for (const f of files) {
    const src = fs.readFileSync(f, 'utf8');
    const b64 = Buffer.from(src, 'utf8').toString('base64');
    const code =
      "<?php $c = base64_decode('" + b64 + "');\n" +
      "try { token_get_all($c, TOKEN_PARSE); echo 'OK'; }" +
      " catch (Throwable $e) { echo 'FAIL ' . $e->getMessage() . ' line ' . $e->getLine(); }";
    const php = await makePhp();
    const r = await php.run({ code });
    if (!(r.text || '').trim().startsWith('OK')) {
      lintBad++;
      console.log('LINT FAIL ' + path.relative(PLUGIN, f));
    }
  }
  console.log('php syntax: ' + files.length + ' files, ' + lintBad + ' failures');

  const park = await runPass(buildPass('park', TESTS_A, ['card1_park'], null, []));
  const m = park.text.match(/STATE:([A-Za-z0-9+/=]+)/);
  if (!m) {
    console.log('park pass produced no STATE line');
    process.exit(1);
  }
  const state = JSON.parse(Buffer.from(m[1], 'base64').toString('utf8'));

  const passes = [
    ['approve', ['card1_approve_fresh'], [], {}],
    ['changed', ['card1_changed_refused'], [], {}],
    ['missing-file', ['card1_missing_file_plain'], ['includes/modules/class-bt-mcp-handlers-snippets.php'], {}],
    ['missing-plugin', ['card1_missing_plugin_plain'], [], {}],
    ['missing-helper', ['card1_missing_helper_plain'], ['includes/tools/class-bt-mcp-handlers-system-base.php'], {}],
    ['legacy-snippet', ['card1_legacy_snippet_hash'], [], {}],
    ['legacy-capture-failed', ['card1_legacy_capture_failed'], [], {}],
    ['rankmath-missing', ['card1_rankmath_missing_plain'], [], {}],
    ['missing-no-capture', ['card1_missing_no_capture'], ['includes/tools/class-bt-mcp-handlers-users.php'], {}],
    ['every-tool', ['card1_every_tool'], [], {}],
  ];
  let totalPasses = park.passes;
  let totalFails = park.fails;
  let allOk = park.ok;
  for (const [label, groups, skip, opts] of passes) {
    const passState = Object.assign({}, state);
    const built = buildPass(label, TESTS_B, groups, passState, skip);
    const res = await runPass(built);
    totalPasses += res.passes;
    totalFails += res.fails;
    allOk = allOk && res.ok;
  }
  // The missing-plugin pass runs without the fake Code Snippets plugin; the
  // other passes require it. It is controlled by the test, not the runner.
  console.log('card1 functional: passes=' + (allOk ? totalPasses : '?') + ' fails=' + (allOk ? totalFails : '?'));
  process.exit(allOk && totalFails === 0 && lintBad === 0 ? 0 : 1);
})();
