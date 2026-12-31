// Runs the B3 SEO handler tests under real PHP 8.3 (php-wasm, no host PHP).
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const HARNESS = path.join(__dirname, 'seo-harness.php');
const AIOSEO_TESTS = path.join(__dirname, 'seo-aioseo-tests.php');
const BASE = path.join(TOOLS, 'class-bt-mcp-handlers-seo.php');
const WRITE = path.join(TOOLS, 'class-bt-mcp-handlers-seo-write.php');
const ARGS_LIB = path.join(PLUGIN, 'includes', 'bt-mcp-args.php');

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
  src.replace(/require_once __DIR__ \. '\/class-bt-mcp-handlers-seo\.php';/, '');

(async () => {
  let procId = 1;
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

  // --- 2. functional tests per provider variant
  const harness =
    stripOpen(fs.readFileSync(HARNESS, 'utf8')) + '\n' + stripOpen(fs.readFileSync(AIOSEO_TESTS, 'utf8'));
  const base = stripOpen(fs.readFileSync(BASE, 'utf8'));
  const argsLib = stripOpen(fs.readFileSync(ARGS_LIB, 'utf8'));
  const write = stripRequire(stripOpen(fs.readFileSync(WRITE, 'utf8')));

  const variants = {
    rankmath: "define('RANK_MATH_VERSION', '1.0.201'); install_fake_rankmath_rest();",
    yoast: "define('WPSEO_VERSION', '22.0');",
    aioseo:
      "define('AIOSEO_VERSION', '4.9.0'); install_fake_aioseo();" +
      " function aioseo() { return $GLOBALS['fake_aioseo']; }",
    'aioseo-noapi': "define('AIOSEO_VERSION', '4.9.0'); // model classes absent",
    none: '// no SEO plugin active',
  };

  let failedVariants = 0;
  for (const [name, setup] of Object.entries(variants)) {
    const footer =
      "\n$p_ = $GLOBALS['passes']; $f_ = $GLOBALS['fails'];\n" +
      "if ('rankmath' === '" + name + "') { test_read('rankmath'); test_rankmath_write(); }\n" +
      "if ('yoast' === '" + name + "') { test_read('yoast'); test_yoast_write(); }\n" +
      "if ('aioseo' === '" + name + "') { test_aioseo_write(); }\n" +
      "if ('aioseo-noapi' === '" + name + "') { test_aioseo_fallback(); }\n" +
      "if ('none' === '" + name + "') { test_no_provider(); }\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

    const code = '<?php\n' + harness + '\n' + setup + '\n' + argsLib + '\n' + base + '\n' + write + '\n' + footer;
    const php = await makePhp();
    let text = '';
    try {
      const r = await php.run({ code });
      text = r.text || '';
    } catch (err) {
      text = String(err && err.message ? err.message : err);
      console.log('PHP run failed for variant ' + name);
      console.log(text.split('\n').slice(0, 40).join('\n'));
    }
    if (process.env.DEBUG_VARIANT) {
      console.log('text tail:', JSON.stringify(text.slice(-300)));
    }
    const fails = text.split('\n').filter((l) => l.startsWith('FAIL '));
    const result = (text.match(/RESULT passes=(\d+) fails=(\d+)/) || []).slice(1);
    console.log('--- provider: ' + name + ' -> passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
    if (fails.length) {
      console.log(fails.join('\n'));
      failedVariants++;
    }
    const stderr = text.includes('PHP.run() failed') ? text.split('Stdout ===')[1] || '' : '';
    if (stderr) {
      console.log('php stderr tail: ' + stderr.slice(-600));
    }
  }

  console.log('functional: ' + (Object.keys(variants).length - failedVariants) + '/' + Object.keys(variants).length + ' variants clean');
  process.exit(bad || failedVariants ? 1 : 0);
})();
