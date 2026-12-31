# B7-AUDIT — cache + diagnostics (written by Alfred from the batch report; code by Flash, docs ran out of iterations)

Tools hardened (10): `wp_clear_cache`, `wp_get_site_health`, `wp_get_error_log`,
`wp_get_easy_mcp_diagnostics`, `wp_list_cron_events`, `wp_run_cron_event`,
`wp_audit_list`, `wp_list_disabled_tools`, `wp_get_skill`, `wp_send_feedback`.
handler_map 151, dangerous 17, 3-tool wire untouched.

Files: `tools/class-bt-mcp-handlers-system-base.php` (arg refusal, flags, bounds,
ISO UTC, safe display path, network-admin gate, redaction port, IP mask, cron walk);
`tools/class-bt-mcp-handlers-cache-urls.php` (URL guard + post→URL expansion);
`tools/class-bt-mcp-handlers-cache-system.php` rewritten — `wp_clear_cache` only
(LiteSpeed + object cache, cooldown, dry run, per-layer envelope);
`tools/class-bt-mcp-handlers-system-health.php`; `tools/class-bt-mcp-handlers-system-log-cron.php`;
`tools/class-bt-mcp-handlers-system-meta.php`;
`tools/class-bt-mcp-handlers-site.php` (B9 draft site/permalink code moved verbatim);
`class-bt-mcp-audit.php` gained allowlisted `query()`/`count()`/`max_id()` with prepared SQL.

Defects fixed (probe-confirmed, B7-draft-probe.out):
1. Error-log confinement: draft read any path and leaked secrets. Now allowlist roots
   (`WP_CONTENT_DIR`, `ABSPATH`, `bt_mcp_error_log_roots` filter) + realpath containment;
   any `path`/`file` arg → 400; relative only; secrets redacted; 4 KB line / 64 KB
   response / 16 MB scan caps.
2. Post-scope purge flushed the whole object cache → posts/urls never touch it now.
3. Site purge had no cooldown and reported success with nothing purged → atomic 300 s
   claim, 429 + `retry_after`, honest layers/summary.
4. URL scope purged a foreign host → strict guard (host match, no query/fragment,
   dot segments, encoded ASCII, path under home).
5. `wp_run_cron_event` ran unscheduled hooks with caller args → scheduled events only,
   stored args only, `bt_mcp_*` refused, fail-closed rescheduling, capped output.
6. Diagnostics hard-coded passes → every check measured; opt-in loopback probe.
7. `wp_audit_list` leaked IP + detail to `read` users → own rows unless `manage_options`,
   IP withheld by default, masked only on `include_ip`.
8. Cron list leaked stored args, silently capped at 200 → redacted args, limit 1–500.
9. Site health ran async tests by default → direct-only default, opt-in async, HTML stripped.
10. Feedback stored 200 KB → 2000-char caps, kind allowlist, 10/hour.
11. `include_cdn` silently ignored → refused `bt_mcp_not_supported`; CDN observed-only.

Verification: `system-runner.js`, 49 plugin files token-parse clean,
231 + 4 = 235 assertions, 0 failures. `verify_scaffold.py` ERRORS 0 (re-run after
final two patches before relying).

Staging must prove: post purge flips cache headers to a real miss; site purge 429
`retry_after` on repeat; error-log out-of-root refusal with no secret in output;
diagnostics FAIL when Authorization is stripped; cron run of a harmless hook with
stored args; audit own-rows scoping + masked IP on request; feedback stored locally
with no outbound traffic; full 401/403 negative matrix.
