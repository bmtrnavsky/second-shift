// Runs the Smart Mode tests under real PHP 8.3 (php-wasm, no host PHP).
//
// Same shape as b9-runner.js, on the same stubs (b9-stubs.php: users,
// plugins, site, permalinks, REST, in-memory undo/pending tables) plus
// smart-stubs.php (terms, post meta, menus, a Code Snippets double, a
// filterable snapshot provider, wp_mail). Loads the REAL catalog,
// capabilities, audit, risk rules, undo ledger, queue, registry, smart read
// tools and approvals screen, with the registry's lazy-load require_once
// stripped. Every plugin PHP source is also handed to the tests as text for
// the no-self-approval scan.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php'), path.join(__dirname, 'smart-stubs.php')];
const TESTS = path.join(__dirname, 'smart-tests.php');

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
  'class-bt-mcp-handlers-taxonomy.php',
  'class-bt-mcp-handlers-taxonomy-read.php',
  'class-bt-mcp-handlers-taxonomy-write.php',
  'class-bt-mcp-handlers-taxonomy-meta.php',
  'class-bt-mcp-handlers-posts.php',
  'class-bt-mcp-handlers-posts-write.php',
  'class-bt-mcp-precise-edit.php',
  'class-bt-mcp-handlers-smart.php',
  '../modules/class-bt-mcp-handlers-blocksy-spectra.php', // capture coverage needs bt_mcp_capture_blocksy_extension
  'class-bt-mcp-handlers-appearance.php',
  'class-bt-mcp-handlers-appearance-themes.php',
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
  path.join(PLUGIN, 'includes', 'class-bt-mcp-mail-hold.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-undo.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-queue.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-registry.php'),
  path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin-approvals.php'),
];

const GROUPS = [
  'test_mode',
  'test_no_mode_write_path',
  'test_rules',
  'test_modes',
  'test_plugin_activation_modes',
  'test_install_activate_approval',
  'test_theme_install_registry',
  'test_requires_interaction',
  'test_stop_list',
  'test_autonomy_retired',
  'test_undo_longtext',
  'test_capture',
  'test_order',
  'test_queue',
  'test_queue_race',
  'test_token_attacks',
  'test_no_self_approve',
  'test_overnight',
  'test_trash_rules',
  'test_taint_by_author',
  'test_media_list_taint_by_author',
  'test_approval_snippet_card',
  'test_constant_override', // defines BT_MCP_MODE: keep last in the main pass
];

// Extra passes: the trash constants cannot be redefined inside one run. The
// main pass models a site with MEDIA_TRASH on; the others model core's
// default MEDIA_TRASH false (F-1) and EMPTY_TRASH_DAYS 0 (F-4).
const MAIN_PREFIX = "define('MEDIA_TRASH', true);\n";
const EXTRA_PASSES = [
  { label: 'media-trash-off', groups: ['test_trash_rules_media_off'], prefix: "define('MEDIA_TRASH', false);\n" },
  { label: 'trash-disabled', groups: ['test_trash_rules_disabled'], prefix: "define('MEDIA_TRASH', false);\ndefine('EMPTY_TRASH_DAYS', 0);\n" },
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
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];\r?\n/g, "\t\t// lazy load stubbed: every handler source is concatenated.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

(async () => {
  let procId = 611;

  const sources = {};
  for (const f of walk(PLUGIN)) {
    sources[path.relative(PLUGIN, f).replace(/\\/g, '/')] = fs.readFileSync(f, 'utf8');
  }
  const srcB64 = Buffer.from(JSON.stringify(sources), 'utf8').toString('base64');

  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const handlers = TOOL_SOURCES.map((name) => stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))).join('\n');
  const core = CORE_SOURCES.map((f) => stripLazyLoad(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');

  const runPass = async (groups, prefix) => {
    const footer =
      "\n$GLOBALS['plugin_sources'] = json_decode( base64_decode('" + srcB64 + "'), true );\n" +
      "BT_MCP_Modules::init();\n" +
      "$groups = array('" + groups.join("','") + "');\n" +
      "foreach ($groups as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";
    const code = '<?php\n' + prefix + stubs + '\n' + tests + '\n' + handlers + '\n' + core + '\n' + footer;
    const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } }));
    let text = '';
    try {
      const r = await php.run({ code });
      text = r.text || '';
      if (!text.includes('RESULT')) {
        console.log('no RESULT line; output tail follows');
        console.log(text.slice(-3000));
        console.log((r.errors || '').slice(-3000));
      }
    } catch (err) {
      text = String(err && err.message ? err.message : err);
      console.log('PHP run threw');
      console.log(text.slice(-4000));
    }
    return text;
  };

  const texts = [await runPass(GROUPS, MAIN_PREFIX)];
  for (const p of EXTRA_PASSES) {
    const t = await runPass(p.groups, p.prefix);
    const res = (t.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
    console.log('PASS ' + p.label + ': passes=' + (res[0] || '?') + ' fails=' + (res[1] || '?'));
    texts.push(t);
  }
  let passes = 0;
  let failCount = 0;
  let allResults = true;
  const fails = [];
  for (const text of texts) {
    const lines = text.split('\n');
    fails.push(...lines.filter((l) => l.startsWith('FAIL ')));
    const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
    if (!result.length) allResults = false;
    passes += parseInt(result[0] || '0', 10);
    failCount += parseInt(result[1] || '0', 10);
    console.log(lines.filter((l) => l.startsWith('GROUP ') || l.startsWith('OVERNIGHT ')).join('\n'));
  }
  if (fails.length) console.log(fails.slice(0, 80).join('\n'));
  console.log('smart functional: passes=' + (allResults ? passes : '?') + ' fails=' + (allResults ? failCount : '?'));
  process.exit(allResults && !fails.length && !failCount ? 0 : 1);
})();
