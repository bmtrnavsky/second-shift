# B8-AUDIT — content remainder + the surgical-edit protocol

Tools hardened (33): `wp_create_page`, `wp_get_page`, `wp_update_page`, `wp_delete_page`,
`wp_list_pages`; `wp_list_comments`, `wp_get_comment`, `wp_create_comment`,
`wp_reply_to_comment`, `wp_update_comment`, `wp_delete_comment`;
`wp_approve_comment`, `wp_unapprove_comment`, `wp_spam_comment`, `wp_unspam_comment`,
`wp_trash_comment`, `wp_untrash_comment`, `wp_bulk_moderate_comments`;
`wp_create_block`, `wp_get_block`, `wp_update_block`, `wp_delete_block`,
`wp_list_blocks`, `wp_list_block_types`, `wp_list_patterns`;
`wp_create_cpt_item`, `wp_get_cpt_item`, `wp_update_cpt_item`, `wp_delete_cpt_item`,
`wp_list_cpt_items`; `wp_rest_routes`, `wp_rest_read`, `wp_rest_write`.
Two B1 tools were re-homed onto the same protocol: `wp_replace_in_post`,
`wp_update_post_blocks`. catalog 151, handler_map 151, dangerous 17 (unchanged),
3-tool wire untouched.

## Files

`tools/class-bt-mcp-precise-edit.php` (496) — the surgical-edit protocol: flags,
expected-count assertion, uniqueness guard, bounded literal/regex replace, the
per-post backup ring, read-back verify, restore.
`tools/class-bt-mcp-handlers-pages.php` (644) — 5 tools + page helpers.
`tools/class-bt-mcp-handlers-comments.php` (740) — 6 CRUD tools + the shared
comment helpers (shape, id, status vocabulary, no-op detection, per-action core
call, trash guard).
`tools/class-bt-mcp-handlers-comments-moderation.php` (235) — 7 tools (six
transitions + bulk). Split out per PORT-PLAN §3 so a plain comment read does not
load the moderation path.
`tools/class-bt-mcp-handlers-blocks.php` (685) — 7 tools on `wp_block` + the block
type / pattern registries.
`tools/class-bt-mcp-handlers-cpt.php` (685) — 5 tools on any `show_in_rest`
`/wp/v2` type.
`tools/class-bt-mcp-handlers-rest.php` (355) — 3 tools (1 dangerous).
`tools/class-bt-mcp-handlers-blocks-cpt.php` deleted (309) — its 12 tools were
split across `-blocks.php` / `-cpt.php` (N-28).
`tools/class-bt-mcp-handlers-posts-write.php`, `-posts-blocks.php` — B1 handlers
switched onto the protocol (backup + verify + rollback; dry run now the default,
N-29).
`includes/bt-mcp-tool-catalog.php` (B8 rows), `includes/class-bt-mcp-registry.php`
(33 rows re-pointed, count unchanged).

## The surgical-edit protocol (design)

The problem it solves: an in-place content edit is a blind write. `wp_update_post`
reports success even when WordPress sanitises, filters or re-serialises the value,
and a block tree that re-serialises differently is still "saved". B8 wraps every
fragile content write in one order:

1. **Preview first.** `dry_run` defaults to **true**; `apply: true` is a synonym
   for `dry_run: false`. Nothing is written unless the caller says so.
2. **Assert the count.** `expected_matches` (aliases `expected_match_count`,
   `expected_replacements`) must equal the live occurrence count, else 409
   `bt_mcp_match_mismatch` with `expected`/`found` and nothing written.
   `expected_block_count` is the same assertion for a block tree, checked
   against the **resulting** tree before the write.
3. **Refuse ambiguity.** No assertion plus more than one match is 409
   `bt_mcp_ambiguous_match` — an unasserted multi-match replace never runs.
4. **Bound the work.** Subject and pattern caps, 5000-match ceiling,
   `max_replacements` in `-1`/positive-integer form only, PCRE backtracking
   refusals carried over from `class-replace-in-post.php`.
5. **Back up before writing.** One non-autoloaded option per post
   (`bt_mcp_precise_backups_<id>`), ring of 10, 72 h TTL, lazy prune, token
   `pe_<12 hex>`, per-field sha256. A backup larger than 1 MB is **refused**
   (413) rather than truncated, because a truncated backup cannot restore.
   The backup is only taken for content the caller may rewrite (`edit_post`
   or `delete_post`).
6. **Write once.** Single `wp_slash` on already-unslashed args, one
   `wp_update_post`/`wp_insert_post` call per tool.
7. **Read back.** `bt_mcp_precise_verify()` re-reads the stored fields and
   compares byte-for-byte.
8. **Roll back on mismatch.** `rollback_on_mismatch` defaults true:
   `bt_mcp_precise_restore()` writes the backed-up values and verifies its own
   write; the caller gets 500 `bt_mcp_write_mismatch` with `rolled_back: true`
   and the token, so the post is provably unchanged. With rollback disabled the
   envelope reports `saved: true, verified: false, mismatched: [...]` instead of
   pretending the write matched.
9. **Tell the truth in the envelope.** `sha256_before`/`sha256_after`,
   `applied`, `verified`, `backup_token`, `changes`, `warnings`.

Protocol users: `wp_replace_in_post` (one field), `wp_update_post_blocks` (tree),
`wp_update_block` (title/content/status/slug/meta, or `search`+`replace`),
`wp_delete_block` (backup before trash/delete). `wp_rest_write` uses the same
read-back rule through the route itself (`readback`, `verified`, `mismatched`).

## Defects fixed (draft → B8)

1. **Pages published without `publish_posts`.** The draft accepted any
   non-internal status after checking only the name. Status now goes through
   `bt_mcp_posts_check_status()`, which demands the page type's `publish_posts`
   for `publish`/`private` (403 `bt_mcp_cannot_publish`).
2. **Pages could be their own parent.** `post_parent` was written verbatim, so a
   cycle was one call away. The parent must now be an existing page and not the
   page itself (`bt_mcp_bad_parent`), on create and update.
3. **Pages ignored author, thumbnail, terms, meta, excerpt, password and dates.**
   Author reassignment needs `edit_others_posts` and an existing user
   (`bt_mcp_forbidden` / `bt_mcp_bad_author`), the featured image needs
   `edit_post` on the attachment, `date`+`date_gmt` together is refused,
   `status: future` without a date is refused, meta is registered-keys-only with
   a `meta_ignored` report.
4. **Pages update ate backslashes.** The draft did `wp_slash( wp_unslash( $v ) )`
   over args that arrive already unslashed from JSON, so a content string with
   `\` lost it. Every field is now slashed exactly once.
5. **Page delete lied about what happened.** Trash and permanent delete both
   returned `deleted: true`. The envelope now separates `trashed`/`deleted`,
   reports `previous_status` and lists `children_orphaned`.
6. **Page list over-reported and under-delivered.** `post_status: any` without
   `'perm' => 'readable'` mixed drafts, private and trashed pages into the rows
   and dropped unreadable ones after the count was taken. The query now runs
   with `perm: readable`, returns a truthful `total`/`total_pages`, and
   allowlists `orderby`.
7. **`wp_get_comment` had no object check.** Gate 1 (`moderate_comments`) was the
   only check. It now needs `read_post` on the parent post, and the author email
   and URL appear only for a caller with `edit_comment` on that comment.
8. **`wp_create_comment` accepted anything.** No `read_post` on the post, no
   trashed-post refusal, no parent validation, no body cap, no dates. Now:
   `read_post` (403), trashed post refused (409 `bt_mcp_post_trashed`), parent
   must exist, belong to the same post and not be a block-editor note
   (`bt_mcp_bad_parent` / `bt_mcp_comment_is_note`), 64 KB body cap,
   `date`/`date_gmt` with the conflict refusal.
9. **`wp_reply_to_comment` could reply to anything.** The draft checked gate 1
   and that the parent existed, then force-set `comment_approved = 1`. It now
   refuses notes, unpublished posts (409 `bt_mcp_post_unpublished`), non-approved
   parents (409 `bt_mcp_parent_status`) and a missing parent post, and checks
   `read_post` on the parent post before inserting.
10. **`wp_update_comment` reported "no change" as a failure.** Core returns `0`
    when nothing changed; the draft treated that as 500. It also had no
    `date`, `parent`, `author_url` or status handling. Now: `bt_mcp_nothing_to_update`
    when no field is sent, a changed-field list, parent validation (same post,
    no note, not itself), status transitions routed through the moderation
    helper, and `bt_mcp_update_failed` only on a real core failure.
11. **Moderation bypassed core's own transitions.** One shared helper sent every
    action through `wp_set_comment_status()`, mapping `unspam`/`untrash` to
    `approve` — so spam/trash hooks never fired and an unspam left core's spam
    bookkeeping inconsistent. Each action now calls its core function
    (`wp_spam_comment`, `wp_unspam_comment`, `wp_trash_comment`,
    `wp_untrash_comment`, `wp_set_comment_status` for approve/hold), each
    wrapper runs its **own** gate-1 check with its own tool name, no-ops report
    `changed: false`, block-editor notes and a trashed parent post are refused,
    and `EMPTY_TRASH_DAYS = 0` refuses every trash (409 `bt_mcp_trash_disabled`)
    because core would delete permanently instead.
12. **Bulk moderation was a deletion engine.** It accepted `action: delete`
    (up to 100 permanent deletes with no preview) and silently truncated longer
    lists via `array_slice(0, 100)`; failures were bare IDs. Now: `delete` is
    refused by name (`bt_mcp_bulk_delete_refused`), more than 100 IDs is a 413
    instead of a truncation, per-ID results carry an error code
    (`bt_mcp_forbidden`, `bt_mcp_not_found`, guard codes), `comment_ids` is
    canonical with `ids` as an alias, and the trash action runs the same
    `EMPTY_TRASH_DAYS` guard.
13. **Reusable-block writes were blind and a delete was permanent by default.**
    `wp_update_block` overwrote `post_content` with no backup, no verify and no
    dry run; `wp_delete_block` called `wp_delete_post( $id, true )` — irreversible,
    no confirmation. Both now run the protocol (N-29): dry run by default,
    backup token, read-back verify, automatic rollback on mismatch; delete
    trashes by default, needs `force: true` for a permanent delete and
    `dry_run: false` to act, and fails closed with `bt_mcp_delete_unverified`
    if the block cannot be read back.
14. **Block create/list took shortcuts.** Create always published, ignored
    `status`, `slug` and meta, and had no markup cap. List used
    `post_status: any` without `perm`, mixing trash into the rows. Create now
    takes `publish`/`draft` only, validates slug and `show_in_rest` meta, caps
    markup at 500 KB and reads back; list uses `perm: readable` with
    `total`/`total_pages`.
15. **CPT tools could not be aimed at a real CPT, and accepted built-ins.**
    `sanitize_key( $args['post_type'] )` mangled namespaced types; reads used the
    `read` cap instead of the type's own; the type's delete capability was never
    checked; a type without `editor` support still accepted `content`. Now:
    `post_type` or `rest_base` resolved against REST-visible types (shared
    rest_base → 409 `bt_mcp_shared_rest_base`), built-ins refused with
    `bt_mcp_use_dedicated_tool`, non-`/wp/v2` namespaces refused
    (`bt_mcp_foreign_namespace`), the type's create/edit/delete caps enforced,
    unsupported fields refused by name via `post_type_supports()`, plus the
    date/parent/author/status validation and read-back the other writers have.
    No internal REST dispatch: `rest_base` is validated, never routed.
16. **The REST escape hatch could be pointed somewhere else.** `sanitize_text_field`
    on the route mangles encoded paths, and `0 === strpos( $route, '/wp/v2/' )`
    allowed `..`, `//` and an embedded query string; `sanitize_key` on param
    names rewrote them; DELETE had no confirmation; the settings route could
    change `url`/`email`; the dispatched payload was reported as truth. Now:
    route shape checked (≤300 chars, letters/digits/`-_.`/`/`, no `..`, no `//`,
    no query string), `/wp/v2` only, param keys validated 1–64 chars with a
    100-key and 4-level cap, DELETE requires `confirm: true`, `url`/`email` on
    `/wp/v2/settings` refused (`bt_mcp_setting_refused`), and POST/PUT/PATCH are
    read back through the same route (`readback`, `verified`, `mismatched`).
    `wp_rest_routes` lists routes with a `namespace`/`q` filter and a 500-row cap
    instead of returning everything.

## Harness defect found in this pass (test-side, not plugin-side)

`test_blockops_write` failed with `expected_block_count was 1 but the result has
0 block(s)` and then threw `Cannot use object of type WP_Error as array`.

Root cause was in the php-wasm test double, not the handler: `serialize_block()`
in `b8-stubs.php` closed a block with `<!-- /paragraph -->` while its own
`parse_blocks()` (and core) look for `<!-- /wp:paragraph -->`. Core's
`serialize_block()` puts the `wp:` prefix in the closing delimiter too. So after
the first `remove`, the stored markup had an unmatched close; the next
`parse_blocks()` found no terminator, swallowed the rest of the content into one
block's `innerHTML`, and the tree collapsed to a single block. `remove path 0`
then left 0 addressable blocks. The handler was correct: it compared
`expected_block_count` to 0 and refused with 409 `bt_mcp_match_mismatch`.

Fix (in `phpwasm/b8-stubs.php`): the closing delimiter is now `<!-- /wp:… -->`,
and `serialize_block()` walks `innerContent` — string chunks as markup, `null`
chunks as inner-block slots, self-closing when `innerContent` is empty — instead
of appending `innerBlocks` after `innerHTML` (which duplicated children, since
`innerHTML` already contains the nested markup). `test_blockops_write` now also
turns a `WP_Error` result into a labelled FAIL instead of throwing, so a future
regression names the error code and message rather than aborting the group.

## Verification

- `phpwasm/b8-runner.js` (php-wasm 8.3, real handler sources):
  **52 plugin files token-parse clean, 38 groups, 466 assertions, 0 failures**
  (main pass 460 + trash-disabled pass 6), exit 0. Output kept as
  `B8-phpwasm.out`.
- `verify_scaffold.py`: catalog rows **151**, handler_map rows **151**, **151**
  handlers resolved by S1, dangerous 17, adapter refs ok, **ERRORS 0**. Output
  kept as `B8-static.out`. Notes are pre-existing and outside B8 (4 S2
  `wp_get_*` helper-shape rows, 5 S10 core hooks).
- Nothing here is staging-verified: no PHP on the build host, and the harness
  models core, not WordPress.

## Staging checklist

1. `wp_replace_in_post`: dry run returns the match count and writes nothing;
   `expected_matches` wrong → 409 with `expected`/`found`; a 2-match search with
   no assertion → `bt_mcp_ambiguous_match`; a real replace returns a `pe_` token
   and `verified: true`; a field WordPress filters (a tag `wp_kses` strips) →
   rollback and `bt_mcp_write_mismatch` with the post unchanged.
2. `wp_update_post_blocks`: `dry_run` omitted → nothing written; `dry_run:false`
   writes and reads back; `expected_block_count` mismatch → 409, content
   untouched; a nested-group op round-trips through the real `serialize_blocks`.
3. Backup ring: 11 edits leave 10 entries, order newest-first, TTL expiry, token
   restore over HTTP (`wp_history` is the B6 path, not this one), and the
   `bt_mcp_precise_backups_*` option is **not** autoloaded (`wp option get … --format=json`
   plus `alloptions` check).
4. Comments: create on a draft post as a subscriber; reply to a spam/trash parent
   → 409; approve → `changed:true`, approve again → `changed:false`; spam/unspam
   fires `spam_comment`/`unspam_comment` (hook log); trash → `wp_trash_comment`
   hook; `EMPTY_TRASH_DAYS = 0` refuses every trash path with
   `bt_mcp_trash_disabled`; bulk with `delete` refused; bulk with 101 IDs → 413;
   `wp_list_comments` `withheld` count matches the rows a lesser user cannot edit.
5. Pages: contributor + `status: publish` → 403; parent = own ID → 400; trash then
   list shows it only for an editor; force delete reports `children_orphaned`.
6. Blocks: `wp_delete_block` without `dry_run:false` changes nothing; with it,
   `trashed: true`; `force: true` + `dry_run: false` deletes and verifies; a
   `wp_block` whose content WordPress re-serialises differently → rollback, not a
   false `verified: true`.
7. CPT: a namespaced `vendor/thing` type and its `rest_base` both resolve; a type
   without `editor` refuses `content`; built-ins refused with
   `bt_mcp_use_dedicated_tool`; a `wp/v3` type refused with
   `bt_mcp_foreign_namespace`.
8. REST: `/wp/v2/posts/../users` → 400; `/wp/v2/posts?per_page=1` → 400;
   DELETE without `confirm` → 400; `POST /wp/v2/settings` with `url` → 403; a
   successful PATCH returns `verified: true` and a field WordPress normalises
   shows up in `mismatched`; `wp_rest_read /wp/v2/users` as a non-admin → 403
   from core.
9. Full 401/403 negative matrix on all 33 tools, plus the 3-tool wire.
