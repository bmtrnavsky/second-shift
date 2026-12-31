// Runs the Abilities bridge tests under real PHP 8.3 (php-wasm, no host PHP).
//
// Sources, in order: b9-stubs.php + abilities-stubs.php (WordPress model),
// then core's Abilities API copied verbatim from WordPress 7.1.3
// (wp-core-7.1.3/: abilities-api.php, abilities-api/*.php,
// class-wp-filter-sentinel.php, and rest-schema.php, the extracted
// rest_validate_value_from_schema closure), so permission and validation
// semantics are core's own. Then the fixture plugin, the tests, and the REAL
// plugin sources: catalog, capabilities, audit, risk rules, undo, queue,
// registry, admin, and the handler files below, with the registry's
// lazy-load require_once stripped (everything is concatenated).
//
// Passes:
//   no-api   core's Abilities API not loaded (WordPress < 6.9)
//   main     every other group
//   faults   seeded faults, each applied in memory to one plugin source; the
//            main pass must turn red for every one (mutation check)
//
// The plugin directory sha (sorted file hashes) is taken before and after
// the run: the fixture must work without touching a plugin file (F3).
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const CORE = path.join(__dirname, 'wp-core-7.1.3');
const STUBS = [path.join(__dirname, 'b9-stubs.php'), path.join(__dirname, 'theme-stubs.php'), path.join(__dirname, 'abilities-stubs.php')];
const FIXTURE = path.join(__dirname, 'abilities-fixture.php');
const TESTS = path.join(__dirname, 'abilities-tests.php');
const SKIP_FAULTS = process.argv.includes('--no-faults');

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
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  '../bt-mcp-redact.php', // shared secret-key test, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-system-base.php',
  'class-bt-mcp-handlers-rest.php',
  'class-bt-mcp-handlers-smart.php',
  'class-bt-mcp-handlers-abilities.php',
];

const PLUGIN_SOURCES = [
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
  path.join(PLUGIN, 'includes', 'class-bt-mcp-ability-owner.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-presets.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-undo.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-queue.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-registry.php'),
  path.join(PLUGIN, 'includes', 'class-bt-mcp-activity.php'),
  path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin.php'),
  path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin-approvals.php'),
];

const MAIN_GROUPS = [
  'test_catalog',
  'test_classify',
  'test_risk_cache',
  'test_exclusions',
  'test_list',
  'test_get',
  'test_permissions',
  'test_modes',
  'test_errors',
  'test_output',
  'test_audit',
  'test_no_elevation',
  'test_zero_plugin_code',
  'test_lookups_not_writes',
  'test_bridged_read_taints_by_author',
  'test_read_scope_abilities',
  'test_ability_policy',
  'test_ability_change_guard',
];

// Seeded faults (spec section 11 asks for the first four).
const HANDLER = 'includes/tools/class-bt-mcp-handlers-abilities.php';
const FAULTS = [
  {
    label: 'skip the bridge permission pre-check',
    file: HANDLER,
    find: "\t\t$permission = bt_mcp_abilities_permission( $ability, $normalized );\n",
    replace: "\t\t$permission = array( 'ok' => true, 'why' => 'allowed' );\n",
  },
  {
    label: 'classify unknown as additive',
    file: HANDLER,
    find: "\t} else {\n\t\t$risk = 'unknown';\n\t}\n",
    replace: "\t} else {\n\t\t$risk = 'additive';\n\t}\n",
  },
  {
    label: 'drop the bt-mcp/* self exclusion',
    file: HANDLER,
    find: "\tif ( 0 === strpos( $name, 'bt-mcp/' ) ) {\n\t\treturn 'self';\n\t}\n",
    replace: '',
  },
  {
    label: 'report executed false after a callback error',
    file: HANDLER,
    find: "\t\t\t'status'       => 502,\n\t\t\t'executed'     => true,\n",
    replace: "\t\t\t'status'       => 502,\n\t\t\t'executed'     => false,\n",
  },
  {
    label: 'drop the shared-gate admin pin',
    file: 'includes/class-bt-mcp-capabilities.php',
    find: "\tpublic static function check_call_risk( $tool_name, $args ) {\n\t\tif ( ! BT_MCP_Risk::ability_bridged( $tool_name ) ) {\n",
    replace: "\tpublic static function check_call_risk( $tool_name, $args ) {\n\t\tif ( true ) {\n",
  },
  {
    label: 'skip result redaction',
    file: HANDLER,
    find: "\t$clean    = BT_MCP_Undo::redact( $result, $redacted );\n",
    replace: "\t$clean    = $result;\n",
  },
  {
    label: 'match secret words anywhere in a key name',
    file: 'includes/class-bt-mcp-undo.php',
    find: "\t\treturn in_array( $head, $words, true );\n",
    replace: "\t\treturn (bool) array_intersect( $segments, $words );\n",
  },
  {
    label: 'Smart stops parking destructive abilities',
    file: HANDLER,
    find: "\treturn bt_mcp_abilities_risk_is_destructive( $risk );\n}\n\n/**\n * Admin pin",
    replace: "\treturn false;\n}\n\n/**\n * Admin pin",
  },
];

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, e.name);
    if (e.isDirectory()) walk(full, out);
    else out.push(full);
  }
  return out;
}

function pluginSha() {
  const files = walk(PLUGIN).map((f) => path.relative(PLUGIN, f).replace(/\\/g, '/')).sort();
  const h = crypto.createHash('sha256');
  for (const rel of files) {
    h.update(rel + '\0' + crypto.createHash('sha256').update(fs.readFileSync(path.join(PLUGIN, rel))).digest('hex') + '\n');
  }
  return h.digest('hex');
}

const stripOpen = (src) => src.replace(/^\uFEFF?<\?php\s*/, '');
const stripDeclare = (src) => src.replace(/^declare\(\s*strict_types\s*=\s*1\s*\);\s*$/m, '');
const stripRequire = (src) => src.replace(/^\s*require_once __DIR__ \. '[^']+';\s*$/gm, '');
const stripLazyLoad = (src) =>
  src
    .replace(/\t\trequire_once BT_MCP_DIR \. 'includes\/tools\/' \. \$map\[ \$name \];[^\n]*\n/g, "\t\t// lazy load stubbed: every handler source is concatenated.\n")
    .replace(/BT_MCP_Undo::load_tool_file\( \$name \)/g, 'true');

(async () => {
  let procId = 811;
  const shaBefore = pluginSha();

  const readSources = () => {
    const sources = {};
    for (const f of walk(PLUGIN).filter((f) => f.endsWith('.php'))) {
      sources[path.relative(PLUGIN, f).replace(/\\/g, '/')] = fs.readFileSync(f, 'utf8').replace(/\r\n/g, '\n');
    }
    return sources;
  };

  const build = (sources, groups, withCore) => {
    const srcB64 = Buffer.from(JSON.stringify(sources), 'utf8').toString('base64');
    const rel = (f) => path.relative(PLUGIN, f).replace(/\\/g, '/');
    const stubs = STUBS.map((f) => stripOpen(fs.readFileSync(f, 'utf8'))).join('\n');
    const core = withCore ? CORE_API.map((f) => stripDeclare(stripOpen(fs.readFileSync(f, 'utf8')))).join('\n') : '';
    const fixture = stripOpen(fs.readFileSync(FIXTURE, 'utf8'));
    const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
    const handlers = TOOL_SOURCES.map((n) => stripRequire(stripOpen(sources[path.posix.normalize('includes/tools/' + n)]))).join('\n');
    const plugin = PLUGIN_SOURCES.map((f) => stripLazyLoad(stripOpen(sources[rel(f)]))).join('\n');
    // The shipped category table is loaded from disk in production; in the
    // concatenated harness turn its `return array(...)` into the override the
    // loader reads, so the real table is exercised.
    const categoryTable = stripOpen(sources['includes/data/ability-categories.php'])
      .replace(/\breturn\s+array\(/, "$GLOBALS['bt_mcp_ability_category_table_override'] = array(");
    const footer =
      "\n$GLOBALS['plugin_sources'] = json_decode( base64_decode('" + srcB64 + "'), true );\n" +
      "BT_MCP_Modules::init();\n" +
      "$GLOBALS['plugin_sha_before'] = '" + shaBefore + "';\n" +
      "$GLOBALS['plugin_sha_now'] = '" + pluginSha() + "';\n" +
      (withCore
        ? "add_action( 'wp_abilities_api_categories_init', 'zt_register_categories' );\n" +
          "add_action( 'wp_abilities_api_init', 'zt_register_abilities' );\n" +
          "add_action( 'wp_abilities_api_init', 'zt_register_bulk' );\n" +
          "do_action( 'init' );\n"
        : '') +
      "abilities_reset();\n" +
      "$groups = array('" + groups.join("','") + "');\n" +
      "foreach ($groups as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . get_class($e) . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "if ( $GLOBALS['doing_it_wrong'] ) { echo 'NOTE doing_it_wrong ' . count( $GLOBALS['doing_it_wrong'] ) . \"\\n\"; }\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";
    return '<?php\n' + stubs + '\n' + core + '\n' + fixture + '\n' + tests + '\n' + handlers + '\n' + plugin + '\n' + categoryTable + '\n' + footer;
  };

  const runPhp = async (code) => {
    const php = new PHP(await loadNodeRuntime('8.3', { emscriptenOptions: { processId: procId++ } }));
    try {
      const r = await php.run({ code });
      const text = r.text || '';
      if (!text.includes('RESULT')) {
        return { text, broken: (text.slice(-2500) + '\n' + (r.errors || '').slice(-2500)) };
      }
      return { text };
    } catch (err) {
      return { text: '', broken: String(err && err.message ? err.message : err).slice(-4000) };
    }
  };

  const parse = (text) => {
    const m = text.match(/RESULT passes=(\d+) fails=(\d+)/);
    return m ? { passes: +m[1], fails: +m[2] } : null;
  };

  const base = readSources();
  let total = 0;
  let bad = 0;
  let ok = true;

  for (const pass of [
    { label: 'no-api', groups: ['test_unavailable'], core: false },
    { label: 'main', groups: MAIN_GROUPS, core: true },
  ]) {
    const { text, broken } = await runPhp(build(base, pass.groups, pass.core));
    const lines = text.split('\n');
    console.log('--- pass ' + pass.label);
    console.log(lines.filter((l) => l.startsWith('GROUP ') || l.startsWith('NOTE ')).join('\n'));
    const fails = lines.filter((l) => l.startsWith('FAIL '));
    if (fails.length) console.log(fails.slice(0, 120).join('\n'));
    const res = parse(text);
    if (!res) {
      ok = false;
      console.log('no RESULT line; output tail follows\n' + broken);
      continue;
    }
    console.log('PASS ' + pass.label + ': passes=' + res.passes + ' fails=' + res.fails);
    total += res.passes;
    bad += res.fails;
  }

  // Directory sha after the run (F3: zero plugin code).
  const shaAfter = pluginSha();
  const shaSame = shaAfter === shaBefore;
  console.log('plugin dir sha before=' + shaBefore.slice(0, 16) + ' after=' + shaAfter.slice(0, 16) + (shaSame ? ' (unchanged)' : ' (CHANGED)'));
  if (shaSame) total += 1;
  else bad += 1;

  let caught = 0;
  if (!SKIP_FAULTS) {
    console.log('--- seeded faults (each must turn the main pass red)');
    for (const fault of FAULTS) {
      const src = base[fault.file];
      const hits = src ? src.split(fault.find).length - 1 : 0;
      if (hits !== 1) {
        console.log('FAULT INVALID ' + fault.label + ': target found ' + hits + ' times');
        ok = false;
        continue;
      }
      const mutated = Object.assign({}, base, { [fault.file]: src.replace(fault.find, fault.replace) });
      const { text, broken } = await runPhp(build(mutated, MAIN_GROUPS, true));
      const res = parse(text);
      const red = !res || res.fails > 0;
      const first = text.split('\n').filter((l) => l.startsWith('FAIL ')).slice(0, 2).map((l) => l.slice(0, 140));
      console.log((red ? 'FAULT CAUGHT ' : 'FAULT MISSED ') + fault.label + ': ' + (res ? 'fails=' + res.fails : 'run broke') + (first.length ? ' | ' + first.join(' | ') : broken ? ' | ' + broken.slice(0, 200) : ''));
      if (red) caught += 1;
      else ok = false;
    }
    console.log('faults caught: ' + caught + '/' + FAULTS.length);
  }

  console.log('abilities functional: passes=' + total + ' fails=' + bad + (SKIP_FAULTS ? '' : ' faults=' + caught + '/' + FAULTS.length));
  process.exit(ok && !bad && (SKIP_FAULTS || caught === FAULTS.length) ? 0 : 1);
})();
