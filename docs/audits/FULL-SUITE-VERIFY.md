# BT-MCP full-suite verification — 2026-10-20

Historical record from the 151-tool build. The current catalog is 176 tools
(see `CHANGELOG.md`); the wasm harnesses still cover every module listed here.

Scope: static + wasm-harness only. Nothing has run on WordPress.
Repo: repository root (clean working tree; no commits made).
Harnesses: local scratch harness directory.

## 1. verify_scaffold.py — PASS (0 errors)

```
catalog rows: 151      handler_map rows: 151
S1 ok / S2 ok / S6 dangerous 17 / S12 ok / adapter refs ok
ERRORS: 0
```

Notes only (unchanged, not errors):
- S2 ×4: `wp_get_post_types`, `wp_get_post_statuses`, `wp_get_taxonomies`,
  `wp_count_posts` use `bt_mcp_handler_gate('<tool>')` (a wrapper around
  `BT_MCP_Capabilities::check_call`) instead of a literal `check_call('tool')`.
  Verifier blind spot, not a gate hole — every other handler calls check_call directly.
- S10: core/vendor hooks the plugin registers on (`plugins_loaded`, `admin_menu`,
  `admin_init`, `init` ×2) are inherently unprefixed.

## 2. wasm harnesses (real PHP 8.3 via php-wasm)

| Batch | Runner | Assertions | Fails |
|---|---|---|---|
| B3 SEO | runner.js | 91 (61 rankmath + 25 yoast + 5 none) | 0 |
| B4 Media | media-runner.js | 171 | 0 |
| B5 Appearance | appearance-runner.js | 246 | 0 |
| B6 Revisions | revisions-runner.js | 178 | 0 |
| B7 Cache/system | system-runner.js | 235 (231 + 4 network-scope) | 0 |
| B8 Content remainder | b8-runner.js | 466 (460 + 6 trash-disabled) | 0 |
| B9 Admin remainder | b9-runner.js | 219 | 0 |
| **Total** | | **1606** | **0** |

Each run also does a `TOKEN_PARSE` lint of all 55 plugin PHP files: 0 failures, 7/7.

## 3. phplint (php-parser, no PHP runtime)

55 files, 0 failures over `plugin/`.

## 4. Cross-batch regression sweep — 0 real regressions

Checked (`crosscheck.py`, `crossdeps.py`):
- catalog 151 unique keys / handler_map 151 unique keys, sets identical both ways.
- every catalog tool has `bt_mcp_handle_<tool>`, in the file handler_map names; 0 orphans.
- 0 duplicate tool rows, 0 duplicate global functions or classes across all 55 files.
- every handler_map file exists on disk; 6 unmapped files are pure libraries
  (block-tree, taxonomy, cache-urls, system-base, revisions-snapshots, precise-edit).
- 0 references to the deleted B8 name `class-bt-mcp-handlers-blocks-cpt.php`.
- every `require_once __DIR__ . '...'` resolves.
- 443 global `bt_mcp_*` functions: every cross-file call is reachable through the
  caller's own require_once chain (the one failure mode the concatenating harnesses hide).
- admin page reads counts from the catalog at runtime (no hardcoded 151 drift).
- no stray .bak/.orig/.draft/.py files in the repo.

## 5. Fixed

- **B3/B4/B5 runners pointed at the stale scratch plugin copy** (45-file pre-build
  skeleton, 12 files behind the repo, missing 10 handler files incl. system-*,
  site, users-meta, comments-moderation). They now use the same
  `BT_MCP_PLUGIN`-or-repo default as B6–B9. Re-ran all three against the repo
  tree: identical pass counts, 0 fails. No repo files touched.

## 6. Needs Brad / NEEDS-DECISION (unchanged by this pass)

- N-18: dangerous set of 17 needs ratification (D-5).
- N-31..N-34, N-27..N-30: approved but only static-verified.
- No harness exists for B1 posts-meta/posts-search/proof-handlers or the B2
  taxonomy family: those files are static-linted and gated by verify_scaffold
  but never executed (B1/B2 predate the wasm harness). Largest coverage gap.
- Nothing here substitutes for a staging run on WordPress 6.8 / PHP 7.4+.
