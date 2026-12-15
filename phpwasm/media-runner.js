// Runs the B4 media handler tests under real PHP 8.3 (php-wasm, no host PHP).
// Same shape as runner.js (B3): lint every plugin file, then execute the harness
// against the real handler sources.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const HARNESS = path.join(__dirname, 'media-harness.php');

const SOURCES = [
  '../bt-mcp-trash.php', // shared trash guard, always loaded by bt-mcp.php
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-media.php',
  'class-bt-mcp-handlers-media-read.php',
  'class-bt-mcp-handlers-media-upload.php',
  'class-bt-mcp-handlers-media-remote.php',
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
  src.replace(/^\s*require_once __DIR__ \. '\/class-bt-mcp-handlers-media(-(read|upload|remote))?\.php';\s*$/gm, '');

(async () => {
  let procId = 77;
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
  const harness = stripOpen(fs.readFileSync(HARNESS, 'utf8'));
  const sources = SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');

  const prelude =
    "<?php\n" +
    "@mkdir('/tmp/wp/wp-admin/includes', 0777, true);\n" +
    "foreach (array('media','file','image') as $inc) {\n" +
    "  $p = '/tmp/wp/wp-admin/includes/' . $inc . '.php';\n" +
    "  if (!file_exists($p)) { @file_put_contents($p, \"<?php\\n\"); }\n" +
    "}\n";

  // Three passes, because the trash constants cannot be redefined: main
  // (MEDIA_TRASH on, the trash path really trashes), media-trash-off (core's
  // default MEDIA_TRASH false: a non-forced delete is permanent and says so)
  // and trash-disabled (EMPTY_TRASH_DAYS 0: the trash path refuses).
  const runPass = async (label, tests, prefix) => {
    const footer =
      "\n$tests = array('" + tests.join("','") + "');\n" +
      "foreach ($tests as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";
    const code = prelude + prefix + harness + '\n' + sources + '\n' + footer;
    const php = await makePhp();
    let text = '';
    try {
      const r = await php.run({ code });
      text = r.text || '';
      if (!text.includes('RESULT')) {
        console.log('no RESULT line; stdout tail follows');
        console.log((r.errors || '').slice(-2000));
        console.log(text.slice(-2000));
      }
    } catch (err) {
      text = String(err && err.message ? err.message : err);
      console.log('PHP run threw');
      console.log(text.slice(-3000));
    }
    const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
    const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
    console.log(label + ': passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
    const groups = text.split('\n').filter((l) => l.startsWith('GROUP '));
    if (process.env.B4_VERBOSE) {
      console.log(text.split('\n').filter((l) => l.startsWith('PASS ') || l.startsWith('GROUP ')).join('\n'));
    } else if (groups.length) {
      console.log(groups.join('\n'));
    }
    if (fails.length) console.log(fails.join('\n'));
    if (!fails.length && !result.length) console.log(text.split('\n').slice(-40).join('\n'));
    return { ok: !fails.length && !!result.length, passes: parseInt(result[0] || '0', 10), fails: parseInt(result[1] || '0', 10) + fails.length + (result.length ? 0 : 1) };
  };

  const passes = [
    await runPass('media main', ['test_url_gate','test_from_url','test_base64','test_featured','test_reads','test_writes','test_pin_failclosed'], "define('MEDIA_TRASH', true);\n"),
    await runPass('media media-trash-off', ['test_media_trash_off'], "define('MEDIA_TRASH', false);\n"),
    await runPass('media trash-disabled', ['test_media_trash_disabled'], "define('MEDIA_TRASH', true);\ndefine('EMPTY_TRASH_DAYS', 0);\n"),
  ];
  const total = passes.reduce((n, p) => n + p.passes, 0);
  const totalFails = passes.reduce((n, p) => n + p.fails, 0);
  console.log('media functional: passes=' + total + ' fails=' + totalFails);
  process.exit(bad || totalFails ? 1 : 0);
})();
