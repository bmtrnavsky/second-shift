# B3 — SEO domain: audit / harden record (reconstructed)

> Provenance: the original per-batch B3 record is missing from the repo.
> Reconstructed 2026-12-15 from the B4, B9, and FULL-SUITE-VERIFY references.
> Anything here that those files do not support is marked [inferred].

Scope: 2 tools, SEO (Rank Math / Yoast provider variants).
Static status: **clean** (B9 rollup table).

## Tools hardened (2/2)

| Tool | Gate-1 | Gate-2 (object) | Key changes |
|---|---|---|---|
| `wp_get_seo_meta` | edit_posts | per-post read | Provider auto-detect (Rank Math, Yoast, AIOSEO, SEOPress, SEObolt); title, description, focus keyword, noindex, og/twitter fields; credential-shaped values never returned |
| `wp_update_seo_meta` | edit_posts | per-post edit | PATCH semantics with `saved_fields` read-back; unknown argument names refused by name (B2/B3 pattern, `bt_mcp_unsupported_arg`); sanitize then `wp_slash()` exactly once before `wp_update_post()`/`update_post_meta()` (the B3 rule — MCP arguments arrive JSON-decoded, already unslashed, so an extra `wp_unslash()` ate backslashes) |

## Harness

91 assertions, 3 provider variants, 0 failures: `rankmath 61/0`,
`yoast 25/0`, `none 5/0` [per B4 regression note and FULL-SUITE-VERIFY].

## Known follow-up (post-B3)

Rank Math returns true from `is_protected_meta` for every `rank_math_*`
key, so the core `edit_post_meta` capability check always denied those
writes. Fixed in 1.0.0: a Rank Math branch mirroring the AIOSEO one
requires `edit_post` plus `rank_math_onpage_general`, then skips the
protected-meta gate for those keys.
