// Opus must-fix harness (M-1, M-2, M-3, A-5) under php-wasm 8.3.
//
// Runs the REAL BT_MCP_Server, BT_MCP_Audit and BT_MCP_Admin classes against
// stubs. Discovery on /wp-json/bt-mcp/mcp is re-proved with a stub adapter that
// reproduces mcp-adapter 0.7.1's create_server() timing guard
// (McpAdapter.php:278, doing_action('mcp_adapter_init') or WP_Error
// invalid_timing) and the adapter's REST registration; exposure on the default
// server and on Rank Math's OAuth server is checked with the REAL adapter
// exposure code loaded from the Local site:
//   - mcp-adapter 0.7.1  includes/Abilities/McpAbilityExposure.php
//   - Rank Math vendored mcp-adapter 0.5.0 includes/Abilities/McpAbilityHelperTrait.php
const fs = require('fs');
const path = require('path');
const { loadNodeRuntime } = require('@php-wasm/node');
const { PHP } = require('@php-wasm/universal');

const PLUGIN = (process.env.BT_MCP_PLUGIN || path.resolve(__dirname, '..', 'plugin')).replace(/\\/g, '/');
const SITE = process.env.BT_MCP_ADAPTER_SITE || '';
const EXPOSURE_071 = SITE ? path.join(SITE, 'mcp-adapter/includes/Abilities/McpAbilityExposure.php') : '';
const TRAIT_050 = SITE ? path.join(SITE, 'seo-by-rank-math/vendor/wordpress/mcp-adapter/includes/Abilities/McpAbilityHelperTrait.php') : '';
if (!SITE || !fs.existsSync(EXPOSURE_071) || !fs.existsSync(TRAIT_050)) {
  console.log('SKIP mustfix: set BT_MCP_ADAPTER_SITE to a WordPress plugins dir holding mcp-adapter 0.7.1 and Rank Math\'s vendored mcp-adapter 0.5.0');
  process.exit(0);
}
const stripOpen = (s) => s.replace(/^\uFEFF?<\?php\s*/, '');

const server = stripOpen(fs.readFileSync(path.join(PLUGIN, 'includes', 'class-bt-mcp-server.php'), 'utf8'));
const audit = stripOpen(fs.readFileSync(path.join(PLUGIN, 'includes', 'class-bt-mcp-audit.php'), 'utf8'));
const admin = stripOpen(fs.readFileSync(path.join(PLUGIN, 'includes', 'admin', 'class-bt-mcp-admin.php'), 'utf8'));
const php = fs.readFileSync(path.join(__dirname, 'mustfix-tests.php'), 'utf8');

(async () => {
  const runtime = await loadNodeRuntime('8.3', { emscriptenOptions: { processId: 4242 } });
  const p = new PHP(runtime);
  p.mkdir('/tmp/adapter');
  p.writeFile('/tmp/adapter/exposure071.php', fs.readFileSync(EXPOSURE_071, 'utf8'));
  // The 0.5.0 trait is wrapped in a class in its own namespace so its
  // protected is_ability_mcp_public() can be called as Rank Math's server would.
  const trait050 = fs.readFileSync(TRAIT_050, 'utf8');
  p.writeFile('/tmp/adapter/trait050.php', trait050);
  p.writeFile(
    '/tmp/adapter/trait050-wrap.php',
    "<?php\nnamespace WP\\MCP\\Abilities;\nfinal class RankMathExposureProbe { use McpAbilityHelperTrait; public static function probe( \\WP_Ability $a ) { return self::is_ability_mcp_public( $a ); } }\n"
  );
  const code = php.replace('/*__SOURCES__*/', audit + '\n' + server + '\n' + admin + '\n');
  const r = await p.run({ code });
  const text = r.text || '';
  console.log(text.trim() || (r.errors || '').slice(-3000));
  if (!text.includes('RESULT')) console.log((r.errors || '').slice(-3000));
  const res = text.match(/RESULT passes=(\d+) fails=(\d+)/);
  process.exit(res && res[2] === '0' ? 0 : 1);
})();
