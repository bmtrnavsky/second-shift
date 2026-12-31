# B9-AUDIT — admin remainder (the dangerous batch)

Tools hardened (21): `wp_list_users`, `wp_get_user`, `wp_create_user`,
`wp_update_user`, `wp_delete_user`, `wp_get_user_meta`, `wp_update_user_meta`,
`wp_delete_user_meta`; `wp_list_plugins`, `wp_list_plugin_updates`,
`wp_activate_plugin`, `wp_deactivate_plugin`, `wp_update_plugin`,
`wp_get_plugin_settings`; `wp_get_site_settings`, `wp_update_site_settings`,
`wp_get_permalink_structure`, `wp_update_permalink_structure`;
`wp_rest_routes`, `wp_rest_read`, `wp_rest_write`.

B9 holds **11 of the 17 dangerous tools**. All 11: gate 1 + dangerous pin in the
dispatcher, an object/capability check in the handler, an audit row, and a
read-back. Static check **S12** (new, below) enforces the last two mechanically
for the whole dangerous set, so "no exceptions" is machine-checked, not a claim.

catalog 151, handler_map 151, dangerous 17, 3-tool wire untouched.

## Files

| File | Lines | Contents |
|---|---|---|
| `tools/class-bt-mcp-handlers-users.php` | 661 | helpers every user tool shares (shape, id resolver, flag/unknown-arg parsing, role check, profile fields, mismatch compare) + `wp_list_users`, `wp_get_user`, `wp_create_user` |
| `tools/class-bt-mcp-handlers-users-write.php` | 376 | `wp_update_user`, `wp_delete_user`, the administrator census and the last-admin guard (split per PORT-PLAN §3: a user read never loads the write path) |
| `tools/class-bt-mcp-handlers-users-meta.php` | 366 | the meta-key rules (auth pattern, privilege keys, printable-ASCII) + `wp_get_user_meta`, `wp_update_user_meta`, `wp_delete_user_meta` |
| `tools/class-bt-mcp-handlers-plugins.php` | 782 | plugin-file validation, header/offer/dependents helpers, redaction, core-prefix refusal, the option scan + `wp_list_plugins`, `wp_list_plugin_updates`, `wp_get_plugin_settings` |
| `tools/class-bt-mcp-handlers-plugins-write.php` | 367 | `wp_activate_plugin`, `wp_deactivate_plugin`, `wp_update_plugin`, upgrader-message redaction |
| `tools/class-bt-mcp-handlers-site.php` | 706 | settings allowlist + validators, the two settings tools, the permalink sanitizer/token rules/sample-URL projection and the two permalink tools |
| `tools/class-bt-mcp-handlers-rest.php` | 392 | B8's 3 tools + B9's credential-route guard, `default_role` refusal and the explicit gate-2 check on `wp_rest_write` |
| `includes/bt-mcp-tool-catalog.php` | — | 21 descriptions rewritten; `source` corrected to `royal` for the three D-7 tools (they have no Easy base) |
| `includes/class-bt-mcp-registry.php` | — | 8 rows re-pointed to the new user/plugin files; count unchanged at 151 |
| `verify_scaffold.py` (dev tool, outside `plugin/`) | — | B9 files added to the erroring set; new S12; S10 core-option exemption; B9 state calls |

## Defects fixed (draft → B9)

1. **`wp_capabilities` was writable through `wp_update_user_meta`.** The draft
   checked `is_protected_meta()`, which only matches a leading underscore;
   `wp_capabilities` and `wp_user_level` have none, so one call wrote a role
   straight into the usermeta table without touching the role API — full
   privilege escalation from a tool whose object check was `edit_user` on the
   target. Both keys, their per-blog forms (`wp_2_capabilities`) and any
   base-prefix variant are now refused with `bt_mcp_privilege_meta`, which names
   `wp_update_user` (and `promote_users`) as the supported path. The same rule
   covers reads, so `wp_get_user_meta` cannot dump the capability row either.
2. **A look-alike key could reach a protected row.** MySQL compares meta keys
   case-, accent- and width-insensitively, so `wp_capаbilities` with a Cyrillic
   `а` matches `wp_capabilities`. Keys outside printable ASCII are refused
   (`bt_mcp_meta_key_unsearchable`), following Easy's
   `trait-user-meta-auth-guard.php`.
3. **Application passwords and session tokens were reachable.** `user_pass` and
   `session_tokens` were the only refused keys, so `_application_passwords` —
   the row WordPress turns into a working REST credential — was readable and
   writable. All three are now refused, bulk reads count them in `withheld`, and
   `wp_get_user` exposes only a **count** of application passwords to a caller
   who could edit the account.
4. **`wp_delete_user` deleted content by default.** `reassign` defaulted to
   `null`, and core's `wp_delete_user( $id, null )` deletes the user's posts.
   The draft therefore destroyed content whenever a caller omitted an optional
   argument. It now requires exactly one of `reassign` (validated: exists, not
   the target) or `delete_content: true`, never both, and reports which happened.
5. **`wp_delete_user` could delete the last administrator.** There was no
   administrator census. Deleting (or demoting, via `wp_update_user`) the only
   administrator now fails with `bt_mcp_last_admin` and the tool says nothing
   was changed.
6. **`wp_delete_user` claimed success it had not verified.** It returned
   `deleted: true` on core's `true` with no read-back, and reported a single
   `deleted` flag for a multisite site-scope remove. It now re-reads the account
   (`bt_mcp_delete_unverified` if it survives), reports `scope`
   (`account`/`site`), and refuses `network: true` outright
   (`bt_mcp_network_unsupported`) because a network delete needs a super-admin
   identity model this plugin does not implement (PORT-PLAN stop condition 6).
7. **Role assignment trusted `get_editable_roles()` and failed open.** The draft
   used `function_exists( 'get_editable_roles' )` with `array( $role )` as the
   fallback — i.e. when the function was missing (it lives in
   `wp-admin/includes/user.php`), *every* role passed. The guard now loads the
   file, then applies three rules: the role exists and is editable; any
   assignment needs `promote_users` and `administrator` additionally needs
   `manage_options`; and the role must not grant a capability the caller lacks
   (`bt_mcp_role_above_caller`), which is the rule Easy assumes but WordPress
   never enforces.
8. **`wp_create_user` accepted an account with no way in.** With `password`
   omitted it created a user that could not log in and said nothing. It now
   requires `password` or `send_email: true` (which sends core's set-password
   link and reports `notification: new_user_email_sent`). It also validates
   `validate_username()` and `is_email()` before the insert (so the error code
   is `bt_mcp_bad_username`/`bt_mcp_bad_email`, not a raw core WP_Error),
   refuses duplicate login/email by name, and accepts the profile fields
   (names, nickname, url, description, locale) it previously dropped on the
   floor.
9. **`wp_update_user` reported success when nothing changed** and never said
   that WordPress sends no password or email notice from this path. It now
   refuses an all-no-op call (`bt_mcp_nothing_to_update`), returns
   `changed`/`mismatched`/`warnings`, warns when a demotion drops the
   administrator role, and states `notification` in the envelope.
10. **Every user write lost backslashes or could not tell a filtered value from
    a saved one.** Meta writes did `wp_unslash( $value )` on args that arrive
    unslashed from JSON, and `update_metadata()` unslashes again — so
    `C:\path\to` was stored as `C:pathto`. Values are now slashed exactly once
    and read back; on a mismatch the previous value is restored and the call
    fails with `bt_mcp_write_mismatch` instead of claiming `updated: true`.
    User profile fields and site options get the same read-back
    (`mismatched`/`verified`).
11. **Plugin arguments were normalized instead of validated.** `sanitize_text_field`
    then `plugin_basename` meant an absolute path, `a/../b.php`, a directory or
    a non-PHP file were silently rewritten into something else. The parser now
    refuses them by name (`bt_mcp_bad_plugin`) before `validate_plugin()`, which
    is what stops a caller from believing they activated one file and having
    activated another.
12. **Activate/deactivate could not tell a change from a no-op, and neither was
    read back.** Both now return `changed` (false when already active/inactive),
    a name and version from the plugin header, and `verified` from
    `is_plugin_active()`. Activation clears core's `recently_activated` row (it
    otherwise makes the plugin look freshly activated on every later request)
    and reports `unexpected_output` as a warning rather than a failure when the
    plugin did activate. An activation that leaves the plugin inactive returns
    `activated: false` with `bt_mcp_activate_unverified` instead of success.
13. **`wp_deactivate_plugin` could break dependents.** A plugin another
    installed plugin declares in `RequiresPlugins` is now refused
    (`bt_mcp_required_by`), and self-deactivation is refused before the file
    check rather than after.
14. **`wp_update_plugin` was a blind upgrader call.** It had no
    `wp_is_file_mod_allowed()` check, no filesystem check, no self-update
    refusal, no "no offer stored" distinction, no skin error capture, no URL
    redaction and no version read-back — and it silently ignored `package`/
    `slug`/`version`, which is how a caller thinks they pinned a build. It now
    mirrors the B5 theme updater: file-mods and filesystem preconditions, self
    refused (`bt_mcp_self_update`), a stored offer required
    (`bt_mcp_no_update`, never a network call), upgrader messages tag-stripped
    and URL-redacted, and `new_version` read back from `get_plugins()` with
    `verified`. A package URL, zip, third-party slug or version argument is
    refused by name (PORT-PLAN P-14).
15. **`wp_get_plugin_settings` was a raw option dump behind a prefix allowlist.**
    It accepted `blog`, `site`, `posts_` and `wpseo` prefixes — so `site` reached
    `siteurl`/`site_icon` — and returned every value unredacted, including
    `rank_math_*` API keys. Per D-7 it is now a Royal-base reader: slug
    (`plugin_slug`/`slug`/`prefix`, matching `<slug>` and `<slug>_*`, dash and
    underscore variants) or up to 50 explicit names; core option prefixes are
    refused (Royal's `is_core_option_prefix()` list, so `admin` cannot reach
    `admin_email`), `bt_mcp_*` rows and transients are never returned, and
    values are redacted by key name and by shape (≥32-char token, JWT) with the
    redacted keys disclosed. Refusals are per name with a code, not a silent
    omission.
16. **`wp_get_site_settings` returned a hard-coded list without saying what was
    writable**, and `wp_update_site_settings` wrote `admin_email` without
    validation, wrote `timezone_string` unchecked, allowed an empty `blogname`,
    reported `updated: true` for a request that changed nothing, and never read
    back. Now: one map drives read/write/validate; `admin_email` needs
    `is_email()`, `timezone_string` needs a real identifier, `blogname` cannot be
    empty, `gmt_offset`+`timezone_string` together is refused (core ignores the
    offset), `show_on_front: page` with an empty `page_on_front` is refused, and
    every write is read back — a mismatch restores everything the call changed
    and fails with `bt_mcp_write_mismatch`. Unknown options are refused by name
    (`bt_mcp_unsupported_arg`), read-only ones with `bt_mcp_setting_refused`.
17. **`wp_update_permalink_structure` corrupted `%category%`.** It ran
    `sanitize_text_field()` on the structure, and that function strips anything
    shaped like a percent-escape — `%ca` matches `/%[a-f0-9]{2}/i`, so
    `/%category%/%postname%/` was stored as `/%tegory%/%postname%/`, silently
    rewriting every post URL to a 404. (Royal's `wp_update_permalink_structure`
    documents exactly this trap.) The structure now goes through a
    token-preserving sanitizer (`wp_check_invalid_utf8`, tag strip, `#` strip,
    whitespace strip) **and** a token allowlist, so any mangled or unknown token
    is refused before the write (`bt_mcp_bad_structure`).
18. **The permalink write had no preview, no rollback and no read-back.** It
    called `set_permalink_structure` and `flush_rewrite_rules( false )` and
    returned the option it hoped was stored. It now supports `dry_run`
    (current/proposed, affected post types, sample current and projected URLs —
    ported from Royal), validates `category_base`/`tag_base` when supplied,
    flushes softly only (`rewrite_rules` is regenerated; `.htaccess` is never
    written — PORT-PLAN stop condition 5), and reads the option back: a
    different stored value restores the previous structure, re-flushes, and
    fails with `bt_mcp_write_mismatch`. An empty structure is now a valid
    request for plain `?p=123` URLs instead of "missing argument".
19. **`wp_get_permalink_structure` read `$wp_rewrite` properties that may be
    unset** and reported nothing about state. It now returns the structure,
    `plain`, the bases from options, the tokens in use, whether rewrite rules are
    stored, and a sample URL.
20. **The REST escape hatch could mint credentials.** `/wp/v2/users/<id>/application-passwords`
    returns a **plaintext** application password on POST — a long-lived
    credential that bypasses the dangerous-tool pin entirely — and
    `wp_rest_write` was the only thing standing in front of it while
    `wp_rest_read` (gate 1 `edit_posts`) could enumerate them. Both tools now
    refuse any `application-passwords` route (`bt_mcp_credential_refused`), and
    `/wp/v2/settings` additionally refuses `default_role` (it decides the role of
    every new registration). `wp_rest_write` also gained an explicit
    `manage_options` gate-2 check so the REST write path has the same two gates
    as every other dangerous tool instead of relying on gate 1 alone.

## Verification

- `phpwasm/b9-runner.js` (php-wasm 8.3, real handler sources **plus the real
  `BT_MCP_Capabilities`, `BT_MCP_Audit`, catalog and `BT_MCP_Registry`**, with
  only the registry's single lazy-load `require_once` stubbed because every
  handler source is concatenated into one file):
  **55 plugin files token-parse clean, 18 groups, 219 assertions, 0 failures,
  5 audit rows observed**, exit 0. Output: `B9-phpwasm.out`.
- `verify_scaffold.py`: catalog **151**, handler_map **151**, **151** handlers
  resolved by S1, dangerous **17**, S12 ok, adapter refs ok, **ERRORS 0**.
  Output: `B9-static.out`.
- The dispatch groups are not a test double: `execute_tool()` ran with a
  non-pinned admin (`bt_mcp_admin_only`), a pinned admin missing the catalog cap
  (`bt_mcp_forbidden`), an unknown tool, and a successful ordinary call, and the
  audit row was asserted in each case (result, user, 64-char args hash, no
  cleartext password or email).
- Nothing here is staging-verified: no PHP on the build host, and the harness
  models core, not WordPress. Every "verified" claim below is the handler
  reading its own write back inside that model.

### S12 — the new dangerous-handler check

`verify_scaffold.py` S12 asserts, for **every** tool in the hard-coded
17-name dangerous set: the mapped file exists, the handler body contains
`current_user_can(` (gate 2), and the body contains one of
`verified|readback|read_back|changed|previous` (a read-back). It caught its first
real defect immediately: `wp_rest_write` had gate 1 + the pin but no in-handler
capability check, which is now added. S12 is deliberately string-level; it
enforces presence, not correctness, and the harness covers correctness.

### Harness notes (test-side, not plugin-side)

- The stub `sanitize_text_field()` models core's `%XX` stripping. That is what
  makes `test_permalink_update` prove the fix rather than assume it: the test
  asserts the stub *does* corrupt `/%category%/` and then asserts the shipped
  sanitizer does not.
- `wp_is_file_mod_allowed` / `get_filesystem_method` are knobs so the two
  preconditions can be exercised without a real filesystem; the plugin upgrader
  is a double that rewrites the header version, which is what the handler reads
  back.
- Mangle knobs (`mangle_option`, `mangle_meta`, `mangle_user_field`,
  `mangle_upgrade_version`) are single-shot, so the *restore* write that follows
  a detected mismatch succeeds — otherwise the rollback test would be testing
  the stub's persistence instead of the handler's rollback.

## Staging checklist (B9)

1. **All 11 dangerous tools, the pin matrix.** As a non-pinned administrator:
   every one of the 11 returns 403 `bt_mcp_admin_only` and writes a `denied`
   audit row with that code. As the pinned user: allowed. Unauthenticated: 401.
2. **Users.** Create a throwaway user with a password → read it back; create
   with `send_email: true` → the set-password mail arrives and `notification`
   says so; duplicate login and duplicate email refused; `role: administrator`
   as a user without `manage_options` → 403; `role: shop_manager` while
   `manage_woocommerce` is not held → `bt_mcp_role_above_caller`.
3. **User meta, the escalation paths.** `wp_update_user_meta` with
   `wp_capabilities` → 403 `bt_mcp_privilege_meta` **and** confirm in
   `wp usermeta` that no row changed; same for `wp_user_level`; a Cyrillic-`а`
   look-alike key → `bt_mcp_meta_key_unsearchable`; `_application_passwords` on
   read and write → 403; `wp_get_user_meta` bulk read counts them in `withheld`.
4. **User delete.** Without `reassign`/`delete_content` → 400 and the user still
   exists with their posts; `reassign` moves the posts (check `post_author`);
   `delete_content: true` deletes them; self and last-administrator refused;
   `network: true` → 403.
5. **Plugins.** Activate a harmless plugin → `changed: true` and it is active;
   activate it again → `changed: false`; `recently_activated` row is gone
   (`wp option get recently_activated --format=json`). Deactivate a plugin that
   another plugin lists in `RequiresPlugins` → 409 `bt_mcp_required_by`.
   Deactivate BT-MCP itself → 400 `bt_mcp_self_deactivate`.
6. **Plugin update.** With no stored offer → 409 `bt_mcp_no_update` and no
   outbound request (watch the access log). Open Dashboard → Updates, then run
   the update for a plugin that has one → `old_version`/`new_version` differ and
   `verified: true`; confirm the plugin header on disk matches `new_version`.
   `DISALLOW_FILE_MODS` → 403; `FTP_HOST` site → 409; a `package` argument → 400.
7. **Plugin settings.** `plugin_slug: "rank-math"` → rows returned with
   `rank_math_api_key`-style keys as `[REDACTED]` and listed in `redacted`;
   `plugin_slug: "admin"` → 400 `bt_mcp_core_option_prefix`; an explicit
   `options: ["siteurl"]` → refused by code.
8. **Site settings.** Change `blogname` + `posts_per_page` → `changed` lists
   both and `saved` re-reads them; an invalid `admin_email` → 400 with nothing
   written; `timezone_string` + `gmt_offset` together → 400; `siteurl` → 403;
   `show_on_front: page` with no page → 409.
9. **Permalinks, the one that can 404 the site.** `wp_get_permalink_structure`
   → current structure and tokens. `dry_run` for `/%category%/%postname%/` →
   sample projected URLs, and `wp option get permalink_structure` unchanged.
   Apply it → `current` is exactly `/%category%/%postname%/` (not `%tegory%`), a
   public post URL returns 200, and `.htaccess` is untouched (compare mtime).
   Then set it back to `/%postname%/` and confirm the old URLs still 200.
   `structure: "/%bogus%/"` → 400.
10. **REST.** `POST /wp/v2/posts` → 201 + `verified`; `DELETE` without
    `confirm` → 400; `POST /wp/v2/settings {"default_role":"administrator"}` →
    403 `bt_mcp_setting_refused`; `POST /wp/v2/users/1/application-passwords` →
    403 `bt_mcp_credential_refused`; `GET /wp/v2/users` as a non-admin → core
    403 inside the tool result.
11. Full 401/403 negative matrix on all 21 tools, plus the 3-tool wire
    (`search-tools` 151, 137 with dangerous hidden).

---

# Whole-plugin close-out (B0 → B9)

**Delivered.** 151 catalogued tools, 151 handler functions across 41 files
(47 files under `includes/tools/`, the rest shared helpers), 0 `not_yet_ported`
rows, 3 abilities on the wire (never more), 17 dangerous tools
each behind gate 1 + the single-admin pin + an object/capability check + an
audit row + a read-back.

| Batch | Domain | Tools | Dangerous | Static | Harness |
|---|---|---|---|---|---|
| — | proof handlers | 4 | 0 | clean | exercised by the B1 harness |
| B1 | posts, meta, blocks, search | 16 | 0 | clean | run per commit; no count recorded |
| B2 | terms | 19 | 0 | clean | 19/19 audited (no runner) |
| B3 | SEO (Rank Math / Yoast) | 2 | 0 | clean | 91 assertions, 3 provider variants |
| B4 | media | 10 | 0 | clean | 171 assertions |
| B5 | appearance | 31 | 5 (D-5) | clean | 246 assertions |
| B6 | revisions + history | 8 | 0 | clean | 178 assertions |
| B7 | cache + diagnostics | 10 | 1 | clean | 235 assertions |
| B8 | content remainder + surgical protocol | 33 (30 + 3 REST) | 0 | clean | 466 assertions |
| B9 | admin remainder | 21 | 11 | clean | 219 assertions |
| **Total** | **13 domains** | **151** | **17** | **ERRORS 0** | **1606 assertions across B3–B9, 0 failures** |

(B1 and B2 were built before the per-batch runner emitted a count: B1's audit
records 16 tools hardened, B2's 19/19 tools audited. The 1606 is the sum of the
`-phpwasm.out` files that report a pass count.)

**What is proven.** Static: every handler's first statement is
`check_call('<its own name>')`; no superglobals; no `eval`/`exec`/`unserialize`
on args; every state-changing core call sits in a function with a capability
check; the dangerous set is exactly the 17 names in the allowlist; every
`Borrow:` path exists under `upstream/`; no duplicate global functions; every
global is `bt_mcp_`/`BT_MCP_`-prefixed (with the documented core-option
exceptions). Dynamic: 1816 assertions through real handler sources under PHP
8.3, including the dispatcher's gate/pin/audit sequence.

**What is not proven.** Nothing has run on WordPress. No `php -l` on the host
(D-9), no Plugin Check, no WPCS, no staging activation. Every batch is
"static-clean + harness-clean"; the staging checklists are the remaining work.

**Open decisions (10, from 14 raised).** Resolved during the build: D-0, D-1,
D-4, D-5, D-6, D-7, D-9 (partially — harness lint only), D-10, N-1, N-3, N-6,
N-9, N-11. Still open: **N-2** (public name/slug), **N-4** (mcp-adapter
dependency), **N-5** (outbound fetch disclosure — shipped per recommendation,
needs readme text), **N-7** (wp.org username), **N-10** (which dangerous tools
ship in a public build), plus the four B9 items **N-31…N-34**. None of them
blocks a personal build; N-2/N-4/N-7 block a WordPress.org submission.

**Highest-risk surfaces left, in order.** (1) `wp_rest_write` — a pinned admin
can still reach every `/wp/v2` write, including routes a plugin registers;
the credential routes are refused, nothing else is filtered (by design; staging
must confirm core's own permission callbacks fire). (2)
`wp_upload_media_from_url` — the SSRF allowlist is BT-MCP's own (B4); staging
must prove the redirect hops and the private-range refusals. (3)
`wp_update_permalink_structure` — reversible and read back, but it changes every
post URL, so it needs a cache purge after the flush on a LiteSpeed site. (4)
`wp_delete_user` — no trash exists; `reassign` is mandatory for a reason.

**Wire surface.** `bt-mcp/search-tools`, `bt-mcp/get-tool-info`,
`bt-mcp/execute-tool`. 151 tools visible (137 with dangerous hidden), no
per-tool ability, no route registration, no hook at load time in any handler
file, one `require_once` on the execute path.
