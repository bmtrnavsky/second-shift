// Card 3 tests: overnight YOLO (backup acknowledgment, nightly backup, the
// lock, morning report, MCP Adapter refusals) under real PHP 8.3.
// Sources: b9-stubs, theme-stubs, smart-stubs, abilities-stubs, card2-stubs,
// snapshots-stubs; core Abilities API; card2 fixture abilities; card3-tests;
// then the real plugin sources (registry lazy load stripped). Lints every
// plugin file first. A second pass pins BT_MCP_MODE to yolo.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const CORE = path.join(__dirname, 'wp-core-7.1.3');
const STUBS = ['b9-stubs.php', 'theme-stubs.php', 'smart-stubs.php', 'abilities-stubs.php', 'card2-stubs.php', 'snapshots-stubs.php'].map((f) => path.join(__dirname, f));
const FIXTURE = path.join(__dirname, 'card2-fixture.php');
const TESTS = path.join(__dirname, 'card3-tests.php');

const CORE_API = [
  path.join(CORE, 'class-wp-filter-sentinel.php'),
  path.join(CORE, 'rest-schema.php'),
  path.join(CORE, 'abilities-api', 'class-wp-ability-category.php'),
  path.join(CORE, 'abilities-api', 'class-wp-ability-categories-registry.php'),
  path.join(CORE, 'abilities-api', 'class-wp-ability.php'),
  path.join(CORE, 'abilities-api', 'class-wp-abilities-registry.php'),
  path.join(CORE, 'abilities-api.php'),
];

const TOOL_SOURCES = [
  '../bt-mcp-args.php',
  '../bt-mcp-redact.php',
  'class-bt-mcp-handlers-system-base.php',
  'class-bt-mcp-handlers-users.php',
  'class-bt-mcp-handlers-users-write.php',
  'class-bt-mcp-handlers-users-meta.php',
  'class-bt-mcp-handlers-plugins.php',
  'class-bt-mcp-handlers-plugins-write.php',
  'class-bt-mcp-handlers-plugins-install.php',
  'class-bt-mcp-handlers-snapshots.php',
  'class-bt-mcp-handlers-snapshots-write.php',
  'class-bt-mcp-handlers-site.php',
  'class-bt-mcp-handlers-rest.php',
  'class-bt-mcp-handlers-smart.php',
  'class-bt-mcp-handlers-abilities.php',
];

const PLUGIN_SOURCES = [
  'includes/bt-mcp-tool-catalog.php',
  'includes/class-bt-mcp-capabilities.php',
  'includes/class-bt-mcp-yolo-switches.php',
  'includes/class-bt-mcp-change-lock.php',
  'includes/class-bt-mcp-site-check.php',
  'includes/class-bt-mcp-change-guard.php',
  'includes/class-bt-mcp-yolo-night.php',
  'includes/class-bt-mcp-audit.php',
  'includes/class-bt-mcp-risk-rules.php',
  'includes/class-bt-mcp-ability-policy.php',
  'includes/class-bt-mcp-mail-file-switches.php',
  'includes/class-bt-mcp-snippet-check.php',
  'includes/class-bt-mcp-mail-hold.php',
  'includes/class-bt-mcp-presets.php',
  'includes/class-bt-mcp-undo.php',
  'includes/class-bt-mcp-queue.php',
  'includes/class-bt-mcp-registry.php',
  'includes/class-bt-mcp-lifecycle.php',
  'includes/admin/class-bt-mcp-admin.php',
  'includes/admin/class-bt-mcp-admin-approvals.php',
];

const GROUPS = [
  'test_yolo_ack',
  'test_nightly_backup',
  'test_nightly_backup_entities',
  'test_yolo_bk_and_approval',
  'test_backup_failures_and_bk',
  'test_backup_reset_and_lock',
  'test_partial_backup_retry',
  'test_yolo_busy_retry',
  'test_yolo_l1_risk',
  'test_approved_gate_bypass',
  'test_provider_revocation',
  'test_lock',
  'test_mcp_adapter_refusal',
  'test_morning_report',
  'test_morning_report_privacy',
  'test_report_overflow',
  'test_morning_report_delivery',
  'test_settings_screen',
  'test_abilities_verdict_mode',
];

const EXTRA_PASSES = [
  { label: 'constant-yolo', groups: ['test_constant_locked'], prefix: "define('BT_MCP_MODE', 'yolo');\n" },
];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else if (e.name.endsWith('.php')) out.push(full);
  }
  return out;
}

const stripOpen = (src) => src.replace(/\r\n/g, '\n').replace(/^\uFEFF?<\?php\s*/, '');
const stripDeclare = (src) => src.replace(/^declare\(\s*strict_types\s*=\s*1\s*\);\s*$/m, '');
const stripRequire = (src) => src.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];[^\n]*\n/g, '\t\t// lazy load stubbed\n')
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

let procId = 931;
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
  if (bad) process.exit(1);

  const sources = {};
  for (const f of files) {
    sources[path.relative(PLUGIN, f).replace(/\\/g, '/')] = fs.readFileSync(f, 'utf8').replace(/\r\n/g, '\n');
  }
  const srcB64 = Buffer.from(JSON.stringify(sources), 'utf8').toString('base64');
  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const coreApi = CORE_API.map((f) => stripDeclare(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');
  const fixture = stripOpen(fs.readFileSync(FIXTURE, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const handlers = TOOL_SOURCES.map((n) => stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, n), 'utf8')))).join('\n');
  const plugin = PLUGIN_SOURCES.map((rel) => stripLazyLoad(stripOpen(sources[rel]))).join('\n');
  const categoryTable = stripOpen(sources['includes/data/ability-categories.php'])
    .replace(/\breturn\s+array\(/, "$GLOBALS['bt_mcp_ability_category_table_override'] = array(");

  const runPass = async (groups, prefix) => {
    const footer =
      "\n$GLOBALS['plugin_sources'] = json_decode( base64_decode('" + srcB64 + "'), true );\n" +
      "add_action( 'wp_abilities_api_categories_init', 'c2_register_categories' );\n" +
      "add_action( 'wp_abilities_api_init', 'c2_register_abilities' );\n" +
      "do_action( 'init' );\n" +
      "$groups = array('" + groups.join("','") + "');\n" +
      "foreach ($groups as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";
    const code = '<?php\n' + prefix + stubs + '\n' + coreApi + '\n' + fixture + '\n' + tests + '\n' + handlers + '\n' + plugin + '\n' + categoryTable + '\n' + footer;
    const php = await makePhp();
    let text = '';
    try {
      const r = await php.run({ code });
      text = r.text || '';
      if (!text.includes('RESULT')) {
        console.log('no RESULT line; output tail follows');
        console.log(text.slice(-3500));
        console.log((r.errors || '').slice(-4000));
      }
    } catch (err) {
      text = String(err && err.message ? err.message : err);
      console.log('PHP run threw');
      console.log(text.slice(-4000));
    }
    return text;
  };

  const texts = [await runPass(GROUPS, '')];
  for (const p of EXTRA_PASSES) {
    texts.push(await runPass(p.groups, p.prefix));
  }
  let passes = 0;
  let failCount = 0;
  const fails = [];
  let allResults = true;
  texts.forEach((text, i) => {
    const lines = text.split('\n');
    fails.push(...lines.filter((l) => l.startsWith('FAIL ')));
    const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
    if (!result.length) allResults = false;
    passes += parseInt(result[0] || '0', 10);
    failCount += parseInt(result[1] || '0', 10);
    console.log((i ? 'PASS ' + EXTRA_PASSES[i - 1].label + '\n' : '') + lines.filter((l) => l.startsWith('GROUP ')).join('\n'));
  });
  if (fails.length) console.log(fails.slice(0, 120).join('\n'));
  console.log('card3 functional: passes=' + (allResults ? passes : '?') + ' fails=' + (allResults ? failCount : '?'));
  process.exit(allResults && !fails.length && !failCount ? 0 : 1);
})();
