// Runs the B8 handler tests under real PHP 8.3 (php-wasm, no host PHP).
// Same shape as system-runner.js (B7): lint every plugin file with
// TOKEN_PARSE, then execute the harness against the real handler sources.
//
// Two passes: the main pass (EMPTY_TRASH_DAYS undefined, so core defaults to
// 30) runs every group; the second defines EMPTY_TRASH_DAYS as 0 and runs only
// the trash-disabled group, because a PHP constant cannot be redefined inside
// one process.
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const TOOLS = path.join(PLUGIN, 'includes', 'tools');
const STUBS = path.join(__dirname, 'b8-stubs.php');
const TESTS = path.join(__dirname, 'b8-tests.php');

const SOURCES = [
  '../bt-mcp-text.php', // shared NUL helper (A-6), always loaded by bt-mcp.php
  '../bt-mcp-trash.php', // shared trash guard (F-4), always loaded by bt-mcp.php
  '../bt-mcp-args.php', // shared unknown-arg validator, always loaded by bt-mcp.php
  '../bt-mcp-redact.php', // shared secret-key test, always loaded by bt-mcp.php
  'class-bt-mcp-handlers-posts.php',
  'class-bt-mcp-precise-edit.php',
  'class-bt-mcp-handlers-posts-write.php',
  'class-bt-mcp-block-tree.php',
  'class-bt-mcp-handlers-posts-blocks.php',
  'class-bt-mcp-handlers-pages.php',
  'class-bt-mcp-handlers-comments.php',
  'class-bt-mcp-handlers-comments-moderation.php',
  'class-bt-mcp-handlers-blocks.php',
  'class-bt-mcp-handlers-cpt.php',
  'class-bt-mcp-handlers-rest.php',
  'class-bt-mcp-handlers-system-base.php', // one live redact consumer, for the masking pin
  'class-bt-mcp-handlers-taxonomy.php',
  'class-bt-mcp-handlers-taxonomy-read.php',
  'class-bt-mcp-handlers-taxonomy-write.php',
  '../class-bt-mcp-registry.php',
];

const MAIN_GROUPS = [
  'test_precise_flags',
  'test_precise_expected',
  'test_precise_count',
  'test_precise_backup_store',
  'test_precise_verify_restore',
  'test_replace_args',
  'test_replace_dry_run',
  'test_replace_write',
  'test_replace_expected',
  'test_replace_regex',
  'test_replace_rollback',
  'test_blockops_args',
  'test_blockops_dry',
  'test_blockops_write',
  'test_blockops_rollback',
  'test_page_create',
  'test_page_create_fields',
  'test_page_get',
  'test_page_update',
  'test_page_delete',
  'test_page_list',
  'test_comment_create',
  'test_comment_get_list',
  'test_comment_reply',
  'test_comment_update',
  'test_comment_delete',
  'test_post_delete',
  'test_comment_moderation',
  'test_comment_bulk',
  'test_block_tools',
  'test_block_update_precise',
  'test_block_delete_precise',
  'test_cpt_args',
  'test_cpt_crud',
  'test_cpt_list',
  'test_rest_routes',
  'test_rest_read',
  'test_rest_write',
  'test_mustfix_a4',
  'test_mustfix_a6',
  'test_content_stack_equivalence',
  'test_taxonomy_alias_equivalence',
  'test_args_validator_equivalence',
  'test_redact_union_equivalence',
  'test_moderate_alias_equivalence',
  'test_last_editor_recorded',
];

const TRASH_GROUPS = ['test_trash_disabled_comment', 'test_trash_disabled_posts'];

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

let procId = 311;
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
  const stubs = stripOpen(fs.readFileSync(STUBS, 'utf8'));
  const tests = stripOpen(fs.readFileSync(TESTS, 'utf8'));
  const sources = SOURCES.map((name) =>
    stripRequire(stripOpen(fs.readFileSync(path.join(TOOLS, name), 'utf8')))
  ).join('\n');

  const runPass = async (label, groups, prefix = '') => {
    const footer =
      "\n$groups = array('" + groups.join("','") + "');\n" +
      "foreach ($groups as $t) {\n" +
      "  $p0 = $GLOBALS['passes']; $f0 = $GLOBALS['fails'];\n" +
      "  try { $t(); } catch (Throwable $e) { echo 'FAIL ' . $t . ' threw ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine() . \"\\n\"; $GLOBALS['fails']++; }\n" +
      "  echo 'GROUP ' . $t . ' passes=' . ($GLOBALS['passes'] - $p0) . ' fails=' . ($GLOBALS['fails'] - $f0) . \"\\n\";\n" +
      "}\n" +
      "echo 'RESULT passes=' . $GLOBALS['passes'] . ' fails=' . $GLOBALS['fails'] . \"\\n\";\n";

    const code = '<?php\n' + prefix + stubs + '\n' + tests + '\n' + sources + '\n' + footer;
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
    console.log(label + ': passes=' + (result[0] || '?') + ' fails=' + (result[1] || '?'));
    console.log(text.split('\n').filter((l) => l.startsWith('GROUP ')).join('\n'));
    if (fails.length) console.log(fails.join('\n'));
    return {
      ok: !fails.length && !!result.length,
      passes: parseInt(result[0] || '0', 10),
      fails: parseInt(result[1] || '0', 10) + fails.length,
    };
  };

  const main = await runPass('b8 main', MAIN_GROUPS);
  const trash = await runPass('b8 trash-disabled', TRASH_GROUPS, "define('EMPTY_TRASH_DAYS', 0);\n");

  const total = main.passes + trash.passes;
  const totalFails = main.fails + trash.fails;
  console.log('b8 functional: passes=' + total + ' fails=' + totalFails);
  process.exit(totalFails === 0 ? 0 : 1);
})();
