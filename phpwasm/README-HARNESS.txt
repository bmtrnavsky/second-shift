# Harness scripts (runners, stubs, tests) for the php-wasm verification suite.
#
# Install: npm i @php-wasm/node  (inside phpwasm/, or point NODE_PATH at a
# node_modules directory that holds it).
# Run one runner:  node phpwasm/runner.js
# Run everything:  bash phpwasm/run-full-suite.sh
# The runners resolve the plugin at ../plugin; override with BT_MCP_PLUGIN.
# mustfix-runner.js checks the real mcp-adapter exposure code: set
# BT_MCP_ADAPTER_SITE to a WordPress wp-content/plugins directory holding
# mcp-adapter 0.7.1 and Rank Math's vendored mcp-adapter 0.5.0, or it prints
# SKIP and exits 0.
# Re-runnable evidence outputs (*.out) are excluded; see each B*-AUDIT.md.
# snippets-runner.js: Code Snippets tools (fake plugin in snippets-fake-plugin.php, required after the plugin-absent group).
# media-runner.js / smart-runner.js / b8-runner.js run extra passes because MEDIA_TRASH and EMPTY_TRASH_DAYS cannot be redefined: media-trash-off (MEDIA_TRASH false) and trash-disabled (EMPTY_TRASH_DAYS 0).
# abilities-runner.js: Abilities bridge (wp_list_abilities / wp_get_ability / wp_run_ability) on core's own Abilities API copied verbatim from WP 7.1.3 into wp-core-7.1.3/ (re-vendor with abilities-vendor.js <path-to-wp-includes>). Passes: no-api, main, then 7 seeded faults that must each turn main red; --no-faults skips them. abilities-fixture.php is the zero-plugin-code third-party stand-in.
# generate-combined.js: rebuilds combined.php from the b9-runner.js file lists (single source of truth); --check fails when combined.php is stale.
