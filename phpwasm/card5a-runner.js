// Card 4B tests: roll back or shut off every other change that can break the
// site, under real PHP 8.3. Modeled on card4a-runner.js.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const CORE = path.join(__dirname, 'wp-core-7.1.3');
const STUBS = ['b9-stubs.php', 'theme-stubs.php', 'smart-stubs.php', 'abilities-stubs.php', 'card2-stubs.php', 'snapshots-stubs.php', 'card4b-stubs.php', 'card5a-stubs.php'].map((f) => path.join(__dirname, f));
const FIXTURE = path.join(__dirname, 'card2-fixture.php');
const TESTS = path.join(__dirname, 'card5a-tests.php');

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
  'class-bt-mcp-handlers-appearance.php',
  'class-bt-mcp-handlers-appearance-css.php',
  'class-bt-mcp-handlers-appearance-templates.php',
  'class-bt-mcp-handlers-appearance-themes.php',
  '../modules/class-bt-mcp-handlers-blocksy-spectra.php',
];

const PLUGIN_SOURCES = [
  'includes/bt-mcp-tool-catalog.php',
  'includes/class-bt-mcp-accounts.php',
  'includes/class-bt-mcp-capabilities.php',
  'includes/class-bt-mcp-yolo-switches.php',
  'includes/class-bt-mcp-change-lock.php',
  'includes/class-bt-mcp-site-check.php',
  'includes/class-bt-mcp-change-guard.php',
  'includes/class-bt-mcp-yolo-night.php',
  'includes/class-bt-mcp-audit.php',
  'includes/class-bt-mcp-risk-rules.php',
  'includes/class-bt-mcp-ability-policy.php',
  'includes/class-bt-mcp-ability-owner.php',
  'includes/class-bt-mcp-mail-file-switches.php',
  'includes/class-bt-mcp-snippet-check.php',
  'includes/class-bt-mcp-mail-hold.php',
  'includes/class-bt-mcp-presets.php',
  'includes/class-bt-mcp-undo.php',
  'includes/class-bt-mcp-queue.php',
  'includes/class-bt-mcp-registry.php',
  'includes/class-bt-mcp-lifecycle.php',
  'includes/class-bt-mcp-server.php',
  'includes/class-bt-mcp-activity.php',
  'includes/admin/class-bt-mcp-admin.php',
  'includes/admin/class-bt-mcp-admin-screen.php',
  'includes/admin/class-bt-mcp-admin-approvals.php',
];

const GROUPS = [
  'test_after_sha_recorded',
  'test_activity_undo_plugin_off',
  'test_activity_undo_plugin_on',
  'test_activity_undo_settings',
  'test_activity_undo_template',
  'test_activity_undo_refusals',
  'test_activity_rows',
  'test_look_save',
  'test_timing_hours_save',
  'test_old_approvals_address',
  'test_render_screen',
  'test_group_run_control',
  'test_activity_rollback_and_hints',
  'test_activity_undo_deletes_absent_option',
  'test_undo_permission_parity',
  'test_last_night_counts_changes_only',
  'test_undo_after_sha_under_lock',
  'test_undo_eligibility_theme_mod_and_template_title',
  'test_activity_undo_wpcode',
  'test_undo_per_target_plugin_and_permalink_probe',
  'test_activity_rollback_labels_and_args_hints',
  'test_held_email_token_and_queue_limits',
  'test_health_unknown_backup_chip_and_look_readback',
  'test_approve_failure_message_and_b7_reason',
  'test_screen_truth_fixes',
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

let procId = 961;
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
  const assetB64 = Buffer.from(JSON.stringify({
    css: fs.readFileSync(path.join(PLUGIN, 'includes/admin/assets/bt-mcp-admin.css'), 'utf8'),
    js: fs.readFileSync(path.join(PLUGIN, 'includes/admin/assets/bt-mcp-admin.js'), 'utf8'),
  }), 'utf8').toString('base64');
  const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
  const coreApi = CORE_API.map((f) => stripDeclare(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n');
  const fixture = stripOpen(fs.readFileSync(FIXTURE, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const handlers = TOOL_SOURCES.map((n) => stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, n), 'utf8')))).join('\n');
  const plugin = PLUGIN_SOURCES.map((rel) => stripLazyLoad(stripOpen(sources[rel]))).join('\n');
  const categoryTable = stripOpen(sources['includes/data/ability-categories.php'])
    .replace(/\breturn\s+array\(/, "$GLOBALS['bt_mcp_ability_category_table_override'] = array(");

  const footer =
    "\n$GLOBALS['plugin_sources'] = json_decode( base64_decode('" + srcB64 + "'), true );\n" +
    "$GLOBALS['card5a_assets'] = json_decode( base64_decode('" + assetB64 + "'), true );\n" +
    "BT_MCP_Ability_Owner::watch();\n" +
    "add_action( 'wp_abilities_api_categories_init', 'c2_register_categories' );\n" +
    "add_action( 'wp_abilities_api_init', 'c2_register_abilities' );\n" +
    "do_action( 'init' );\n" +
    "$groups = array('" + GROUPS.join("','") + "');\n" +
    "foreach ($groups as $t) {\n" +
    "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
    "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
    "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
    "}\n" +
    "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

  const code = '<?php\n' + stubs + '\n' + coreApi + '\n' + fixture + '\n' + tests + '\n' + handlers + '\n' + plugin + '\n' + categoryTable + '\n' + footer;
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
  const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
  const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
  console.log(text.split('\n').filter((l) => l.startsWith('GROUP ')).join('\n'));
  if (fails.length) console.log(fails.slice(0, 160).join('\n'));
  const passes = parseInt(result[0] || '0', 10);
  const failCount = parseInt(result[1] || '0', 10);
  console.log('card5a functional: passes=' + (result.length ? passes : '?') + ' fails=' + (result.length ? failCount : '?'));
  process.exit(result.length && !fails.length && !failCount ? 0 : 1);
})();
