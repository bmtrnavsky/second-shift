# Changelog

## 1.1.0 — 2026-12-31

- Holds follow who wrote the text. After an agent reads outside content
  (comments, form entries, order notes, low-role users' text, off-site pages,
  or anything with an unknown author), risky actions wait for the owner in
  every mode. Text written by Editors and Admins is trusted, and ordinary
  undoable edits still run. Agents can no longer acknowledge the hold
  themselves.
- In Smart, turning on a PHP or JavaScript snippet waits for the owner, and so
  does HTML that WordPress's safe-HTML filter would change. The approval card
  shows the code. An approval covers that exact code; a changed snippet waits
  again. CSS and plain HTML run when the scan is clean.
- Safe / Smart / YOLO decision order in one place: the stop list (user
  deletion, Second Shift's own settings, money, outgoing email, owner logins)
  waits in every mode; owner Run, Ask or Block choices for other plugins'
  actions and one category per ability; the old full-autonomy checkbox is
  retired. Lookups run without `untrusted_ack`, and a read-only password may
  run read-only abilities.
- Outgoing email is held before it is sent (customer mail waits in every mode
  until the owner sends or declines it), and PHP snippets are scanned before
  they run. Four extra switches skip a check: customer email, snippet email,
  snippet files, and running clean PHP and JavaScript without asking. A fifth
  turns the snippet tools off in every mode; running snippets keep working.
- YOLO has eight owner switches: Write and edit content, Change the design,
  Install and update plugins, Delete plugins, Run code snippets, Permanently
  delete content, Change site settings and regular users, and Use other
  plugins' actions. All start on. Turning one off makes that kind of action
  wait for approval in YOLO under rule Y1; Smart and Safe ignore the switches,
  and an owner's Run choice for one action still beats a group switch.
- New tool (catalog 178 -> 179): `wp_install_theme` installs one theme from
  WordPress.org by slug, previews by default, checks a child theme's parent
  download link, and parks in Safe and Smart (rule I3). `activate: true`
  records the previous theme first and returns an undo id for the switch.
- New tools (2, catalog 176 -> 178): `wp_install_plugin` installs from
  WordPress.org by slug only, and `wp_delete_plugin` deletes an inactive
  plugin. Both preview by default, ask the owner in Safe and Smart, and run in
  YOLO. A delete needs a finished database and plugins backup from the last 24
  hours when UpdraftPlus is active; YOLO refuses to delete without a backup
  plugin. Second Shift and the MCP Adapter cannot be deleted through it.
- Brought in from the 0.2.x line, which 1.0.0 was released without: the
  untrusted-content check, undo copies for pages over 64 KB, Application
  Passwords limited to a seat's scope, setup notices and the connect guide,
  deactivation cleanup, proxy-aware audit addresses, and Rank Math writes
  through its own REST route.
- Overnight YOLO: a backup gate before the first risky change, a database
  named lock so two changes never overlap, a 7 a.m. email listing what ran,
  what waited and what was rolled back, and up-to-date refusals for the MCP
  Adapter.
- A shared site check before and after risky changes: updates, plugin on/off,
  theme switches, snippets, templates, styles, CSS, permalinks and settings are
  rolled back or shut off when the site breaks. Crash recovery finishes the
  rollback on the next request.
- The settings screen is rebuilt as five tabs (Overview, Approvals, Other
  plugins, Activity, Advanced) with Dark / Light / Match device looks, one-click
  approval, and one-click undo for what the site check can put back.
- More than one WordPress account can connect, each with its own Application
  Password and optional limit; roles still apply, the designated admin keeps
  dangerous tools, and activity and waiting calls stay per account.
- Small items and honest docs: the plugin header declares
  `Requires Plugins: mcp-adapter`; plugin-specific tool modules live under
  `includes/modules/` and register through the `bt_mcp_register_modules`
  action; a "Work with me" link appears on the settings screen only; README,
  settings copy, the connect guide and the `wp_rest_write` description match
  the code; version 1.1.0.
- Uninstall covers every site on a network and the option families whose names
  end in a hash or post id.

## 1.0.2 — Plugin Check clean (2026-12-21)

- Admin settings forms and the Authorization-header preflight read their
  input through `sanitize_text_field( wp_unslash() )`; the strict digit and
  range checks are unchanged. The audit log's client IP is read the same way.
  Edge: an admin value wrapped in HTML tags (e.g. `<b>5</b>`) is now cleaned
  to `5` before the digit check instead of being refused.
- uninstall.php globals are prefixed (`$bt_mcp_table`, `$bt_mcp_smart_table`).
- Every `$wpdb` call on the plugin's own tables lists all the sniffs it
  trips, with a reason; multi-line statements use disable/enable pairs.
  No query changed.
- Fixed two ignore comments that named a non-existent sniff
  (`slow_query_meta_*` → `slow_db_query_meta_*`), and annotated the
  deliberate meta queries, third-party hook names (LiteSpeed, UpdraftPlus,
  Code Snippets, Blocksy, core cron/SSL filters), the VIP exclude params, and
  the core-pattern `.maintenance` write.
- Test harness: 3 mustfix assertions pin the sanitized client IP.

- Uninstall now also drops the `bt_mcp_tokens` table and deletes the
  remaining `bt_mcp_*` options it writes: `bt_mcp_feedback`,
  `bt_mcp_cache_site_purge_at`, `bt_mcp_queue_disabled`, and the dynamic
  `bt_mcp_appr_*`, `bt_mcp_undo_post_*`, `bt_mcp_precise_backups_*` rows.

- On multisite, uninstall now runs the same table drops, option deletes and
  cron cleanup on every site (`get_sites()` + `switch_to_blog()`), not just
  the main site. The `apache_request_headers()` authorization fallback is
  sanitized like the two header reads above it.

## 1.0.1 — WordPress.org Plugin Check fixes (2026-12-21)

- Widget tools (`wp_list_sidebars`, `wp_list_widgets`, and sidebar validation in
  create/update) read the stored `sidebars_widgets` option instead of the
  core-private `wp_get_sidebars_widgets()`. Plugin Check forbids that function.
  The `sidebars_widgets` display filter no longer applies to these reads;
  writes are unchanged.
- Database ignore annotations in the audit log used an em dash where PHPCS
  needs ` -- `, so most were never honoured. They are fixed and list every
  sniff on their statement. The seat-table reads in presets are annotated too.
  No query changed.
- readme: `Tested up to: 7.2` (was the invalid `7.13`); the `wordpress` tag is
  gone (not permitted) and tags were added.
- Test harness: the widget stubs record any call to the private function, plus
  `array_version` assertions.
- Every user-visible name now reads `Second Shift MCP` (Settings menu and
  notices, ability and tool labels, server denials, snapshot labels and notes,
  readme). Slugs, hooks, options, error codes, class and file names and the
  `/wp-json/bt-mcp/mcp` route are unchanged.

## 1.0.0 — first public release (2026-12-15)

- Public release as Second Shift MCP, from the live 0.2.1 plugin code (176-tool
  catalog behind 3 wire tools), on fresh repository history.
- Server instructions and the search-tools description now advertise the
  176-tool catalog instead of the stale 165-tool string.
- `wp_update_seo_meta`: Rank Math field writes now require `edit_post` plus
  `rank_math_onpage_general` and bypass core's protected-meta check, because
  Rank Math marks every `rank_math_*` key protected.
- Test harness plugin paths resolve relative to the checkout; added
  `phpwasm/run-full-suite.sh`; the mustfix adapter check skips with a notice
  unless `BT_MCP_ADAPTER_SITE` points at a local adapter copy.
- README rewritten; GPL-2.0 license file added at the root; attribution ledger
  extended for the post-B9 modules (snapshots, snippets, smart mode, abilities,
  Blocksy/Spectra, Rank Math globals, LiteSpeed config, author social).

## 0.2.1 — Rank Math schema fixes (2026-11-19)

- `wp_update_rankmath_globals` can now turn Rank Math's default schema off per
  post type. Four new writable keys: `pt_page_default_rich_snippet`,
  `pt_post_default_rich_snippet` (Rank Math enum, including `off`), and
  `pt_page_default_article_type` / `pt_post_default_article_type` (`Article`,
  `BlogPosting`, `NewsArticle`, exact case). Page and post only — `pt_product_*`
  and other CPT wildcards stay refused. Setting the page pair to `off` drops the
  `#richSnippet` BlogPosting node from the static front page while the post pair
  keeps its article schema.
- `social_additional_profiles` is written the way Rank Math stores it: a
  newline-separated string of URLs in its textarea, not a `{network,url}` array.
  The read path returns that string byte-for-byte and also a parsed `profiles`
  list; legacy array values are still accepted and normalized on write.
- Network detection now maps the host (`x.com`, `www.x.com`, `twitter.com`)
  instead of guessing from the whole string, via one shared
  `bt_mcp_social_network_for_host()` helper. Lookalike hosts (`xx.com`,
  `x.com.evil.test`) are refused. Bare-URL profiles that Rank Math used to
  reject now save.
- New tools (2, catalog 174 -> 176): `wp_get_author_social` /
  `wp_update_author_social` — read and write the author profile's social
  fields. Twitter/X URLs normalize to a bare handle (`bmtrnavsky`, `@` removed,
  double-prefixed shapes repaired); the other networks store URLs. Dry-run by
  default, dangerous + owner approval on apply, undo token back to the exact
  pre-write shape, secret-shaped values masked.
- Test harness: new `rankmath-globals-runner.js` (118 passes) and
  `author-social-runner.js` (117 passes), catalog counts moved to 176, and the
  undo helper gained a normalized-write restore path.

## 0.2.0 — envelope fix plus globals (2026-11-18)

- `bt-mcp/execute-tool` accepts the three shapes clients actually send:
  `arguments` as an object, `arguments` as a JSON object string, or the tool
  arguments flat at the top level (`{"name":"wp_get_seo_meta","post_id":14}`).
  A key sent in both places with different values is refused by name. Fixes the
  false "post_id is required" / "scope is required" errors that came from an
  empty `arguments` array, not from the caller's args.
- Argument aliases: `wp_get_post_meta` (and every post tool sharing
  `bt_mcp_posts_id`) accepts `id`, `post`, `postId`, `page_id`, `object_id`;
  `wp_get_plugin_settings` accepts `plugin`, `plugin_file`, `plugin_name`,
  `plugin_dir`, and `dir/plugin.php` paths; `wp_clear_cache` accepts
  `type`/`cache_type` for `scope`, `all`/`everything`/`full` for `site`, and
  single `url`/`post_id`/`ids` values.
- New tools (4, catalog 170 -> 174):
  - `wp_get_rankmath_globals` / `wp_update_rankmath_globals` — allowlisted
    Rank Math Titles & Meta values (separator, homepage and archive titles,
    social URLs, schema knowledge-graph defaults); dry_run by default,
    dangerous + owner approval on apply, audit row, secret-shaped values
    masked, read-back with restore on mismatch.
  - `wp_get_litespeed_config` / `wp_update_litespeed_config` — allowlisted
    LiteSpeed Cache settings through `Conf::update_confs()`; same guardrails,
    CDN/QUIC.cloud/object-cache credentials excluded.
- Test harness catalog counts updated to 174; the two new handler files are in
  the `b9-runner.js` source list (and therefore in the generated
  `combined.php`).

## 0.1.0 — staging proven (2026-10-26)

- Full 151-tool catalog, lazy 3-tool wire on own route `/wp-json/bt-mcp/mcp`.
- App-password-only transport with pinned connecting user + admin user.
- SSRF-hardened media fetch with IP pinning and fail-closed option.
- Surgical edits: dry-run default, match counts, backups, rollback.
- Surgical revisions with snapshot ring + undo tokens.
- AIOSEO writes via its own save path; Yoast + SEOPress + Rank Math verified live.
- NUL-byte stripping on all text writes.
- Audit log with pre-call rows and target column.
- Staging: Local WP 7.1.3 proof, sabotage denial, publish flow, break-test round.
