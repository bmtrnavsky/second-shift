# B1 — Posts domain: audit / diff / harden record

Scope: 16 tools (PORT-PLAN §2 B1). Files changed under `plugin/` only.
Static status: **static-clean** (extended `verify_scaffold.py`, S1–S10, 0 errors).
NOT staging-proven: this host has no PHP (`php -l` unavailable, D-9).

## Tools hardened (16/16)

| Tool | File | Gate-1 | Gate-2 (object) | Key changes |
|---|---|---|---|---|
| `wp_create_post` | posts-write | edit_posts | `create_posts` on type; `edit_others_posts` for author/sticky; `edit_post` on attachment | publish/private cap, date rules, sticky+password refusal, terms helper, registered meta, saved_fields |
| `wp_update_post` | posts-write | edit_posts | `edit_post`; same escalation checks | PATCH semantics + `clear[]`, all-empty refusal, tags/tag_names/tax_input, date conflict, read-back |
| `wp_get_post` | posts | edit_posts | `read_post` | full shape: content, excerpt, cats, tags, featured, format, sticky, registered meta |
| `wp_get_post_full` | posts | edit_posts | `edit_post` (context=edit) or `read_post` | sections, registered meta only, terms, counts |
| `wp_list_posts` | posts-search | edit_posts | `perm=readable` + per-row `read_post` | no status leak into totals, allowlisted filters, default publish |
| `wp_search_posts` | posts-search | edit_posts | per-row `read_post` | published-only, `subtype`, paging, snippets, upstream result shape |
| `wp_search` | posts-search | edit_posts | per-row `read_post` | `type=post\|term\|post-format`, published-only posts |
| `wp_delete_post` | posts | edit_posts | `delete_post` | trash default, `force` permanent, attachment refusal, title+status read-back |
| `wp_add_post_terms` | posts-write | edit_posts | `edit_post` + `assign_terms` (+`edit_terms` to create) | `by` mode, creation cap, tt_ids returned as tt_ids |
| `wp_replace_in_post` | posts-write | edit_posts | `edit_post` | `field`, regex, `max_replacements`, 200 KB subject / 500-char pattern caps |
| `wp_create_preview_link` | posts | edit_posts | `edit_post` | public/trash/auto-draft refusal, core link + honest notice, expiry refused (**N-12**) |
| `wp_get_post_meta` | posts-meta | edit_posts | `read_post` | registered show_in_rest keys only, `_` refused, null+notice for unregistered |
| `wp_update_post_meta` | posts-meta | edit_posts | `edit_post` + `edit_post_meta` per key | `meta` object, schema type check, ignored_keys, nothing-saved 400 |
| `wp_delete_post_meta` | posts-meta | edit_posts | `delete_post_meta` per key | registered-only, optional `value`, remaining values returned |
| `wp_get_post_blocks` | posts-blocks | edit_posts | `read_post` | path/depth, shaped tree, addressable block count |
| `wp_update_post_blocks` | posts-blocks | edit_posts | `edit_post` | `ops` engine, block-type + attribute-schema validation, dry_run, size caps |

Registry: 16 rows re-pointed across 5 handler files (posts.php 755, -write 611,
-search 393, -meta 207, -blocks 454) plus the shared `class-bt-mcp-block-tree.php`
(532). The draft's single 1,848-line file was split per §3's >800 rule. Catalog:
all 16 descriptions rewritten; counts still 151/151, dangerous still 14, 3-tool
wire untouched.

## Defects fixed (draft → hardened)

1. **Backslash corruption (data loss).** Draft did `wp_unslash()` on JSON args
   then `wp_slash()` before core writes; core unslashes again, so `C:\path` and
   `\u` sequences were eaten. Now: no unslash of input, exactly one `wp_slash`
   before `wp_insert_post`/`wp_update_post`/meta/term writes.
2. **Publish escalation.** No `publish_posts` check: a contributor could create
   or promote a post to `publish`/`private`. Now gated on the post type's cap.
3. **Sticky escalation.** `sticky` was applied without `edit_others_posts`
   (update path) and ignored on create. Now checked on both; sticky+password
   refused.
4. **Author assignment.** Used global `edit_others_posts` instead of the post
   type's `edit_others_posts`, and never validated the user ID. Both fixed.
5. **Featured image.** Draft set the thumbnail if the mime looked like an image:
   no attachment existence guarantee, no `edit_post` on the attachment. Now
   attachment + image mime + `edit_post($attachment)` (PORT-PLAN §4 item 5).
6. **Meta read exposure.** Draft returned *every* non-protected meta key (plugin
   licences, tokens, PII in non-underscore keys). Now only keys registered with
   `show_in_rest`, `_` refused.
7. **Meta write breadth.** Draft wrote arbitrary non-protected keys with no
   registration or type check, corrupting plugin data and making `meta_ignored`
   meaningless. Now registered-only, schema type checked, per-key cap,
   `meta_ignored` accurate; dedicated meta tool errors when nothing saved.
8. **`wp_update_post_meta` shape.** Draft took one `key`/`value` pair; upstream
   takes a `meta` object. Now `meta` object + optional `post_type`, partial
   saves reported, all-ignored is a 400 naming accepted keys.
9. **`wp_delete_post_meta`.** Returned `deleted:true` even when no row matched,
   checked `edit_post_meta` (not `delete_post_meta`), allowed unregistered keys,
   had no exact-`value` mode. All fixed; `remaining` read-back added.
10. **`wp_update_post` semantics.** Empty string cleared title/content/excerpt
    (silent data loss) and there was no `clear[]`; an update could leave all
    three empty; `date`+`date_gmt` silently preferred date; no tags/tag_names/
    tax_input; parent type not checked. All fixed.
11. **`wp_create_post` semantics.** No `date`/`date_gmt` conflict or
    future-without-date refusal; `format` was smuggled into `tax_input` before
    insert (ignored by `wp_insert_post`, never applied on create); no sticky;
    no type-specific author cap. All fixed.
12. **`wp_replace_in_post` was a different tool.** Content-only, 500 KB cap
    (upstream 200 KB), no `field`, no regex, no `max_replacements`, no pattern
    cap, no length read-back. Rebuilt to the upstream contract with a bounded
    regex path (nested-quantifier refusal, compile check, preg error handling,
    no `ini_set`).
13. **`wp_list_posts` count leak.** `post_status => 'any'` made `found_posts`
    include other users' drafts/private posts even though rows were filtered by
    `read_post`. Now `perm => readable` + per-row check; when non-public
    statuses are requested without `edit_others_posts`, the query is limited to
    the caller's own posts (`author_limited: true` in the result) so totals,
    pages and rows agree.
14. **Search parity.** Both search tools returned drafts/private/future while
    upstream is published-only, took `q` only, and `wp_search` always mixed
    terms in. Now published-only, `q`/`query`, `subtype`, paging, `snippet`,
    `type` for terms.
15. **`wp_get_post` was thin.** Only shape+content; missing excerpt, cats, tags,
    featured image, format, sticky, comment/ping status, registered meta.
16. **`wp_add_post_terms`.** Numeric strings always became IDs (a `2026` slug
    became term 2026); no `by`; no creation-cap check before assignment; tt_ids
    mislabelled as term_ids. Fixed.
17. **`wp_create_preview_link`.** `read_post` instead of `edit_post`, published
    posts allowed, no status guards, silently pretended to be a shareable link.
    Now edit-gated, guarded, honest; **N-12** open.
18. **Block tools.** `wp_get_post_blocks` returned raw `parse_blocks()` (no
    path/depth/shape); `wp_update_post_blocks` took an arbitrary parsed array
    and serialized it — invalid blocks, no registered-type/attr validation, no
    dry run. Now upstream-shaped tree + `ops` engine (copied block-tree class)
    with schema validation and all-or-nothing writes.
19. **Borrow headers over-claimed** (`Easy tools/posts/*` for code that was a
    rewrite). Each file now names exact upstream files and a
    "Rewritten, not copied" list.
20. **File split** per §3: posts 1,848 → posts.php 755 / -write 611 / -search 393 /
    -meta 207 / -blocks 454 / block-tree class 532; each posts-* file
    `require_once`s posts.php for the shared helpers, so lazy dispatch still
    loads exactly one mapped file plus its helper base.
21. **Multi-row meta** (`single => false` registrations): a list value now
    replaces all rows (delete + add per element) instead of being serialized
    into one row, matching REST meta semantics.

## Static verification (actual output)

`python verify_scaffold.py` → catalog 151, handler_map 151, S1 ok, S2 ok,
S8 ok (brace-expanded Borrow paths), dangerous 14, adapter refs ok,
**ERRORS: 0**.

`node phplint/lint.js` (php-parser 3.7.0, PHP 8.2 grammar) → **27 files, 0
syntax failures**. This is a parser pass, not `php -l` and not execution; D-9
still stands for runtime semantics. Notes (outside B1, for their
batches): 15 handlers gate via helpers rather than `check_call` in the function
(proof/comments/CPT), media `file_put_contents`, CPT insert without local
`current_user_can`, feedback `update_option`, and 5 core-hook registrations
without the `bt_mcp` prefix.

## What staging must prove for B1 (PORT-PLAN §6.2 + §4 negatives)

1. `wp_create_post` (draft) → `wp_get_post_full` → `wp_update_post` (publish);
   `saved_fields.title/status/content_sha256` match the read-back.
2. `meta_ignored` for a non-REST key and for `_`-prefixed key; a registered
   `show_in_rest` key round-trips through create → get → update → delete.
3. Trash vs `force` delete; `title`/`previous_status` correct; force denied
   without `delete_post`; contributor denied on another author's post.
4. `wp_replace_in_post`: literal, regex, `dry_run`, over-cap subject (413),
   over-cap pattern (400), nested-quantifier refusal.
5. Backslash/unicode round-trip: create content `C:\temp\file` + `\u00e9` +
   emoji; get it back byte-identical; `content_sha256` stable.
6. `wp_update_post` `clear[]` blanks a field; empty string preserves it; all
   three empty is refused.
7. Publish escalation: contributor create with `status: publish` → 403
   `bt_mcp_cannot_publish`; author reassignment → 403; sticky → 403.
8. List/search scope: author's own draft visible in `wp_list_posts`
   (`status: any`), not visible to another author, never in `wp_search`;
   `total` does not exceed visible rows.
9. Blocks: `wp_get_post_blocks` paths on nested content (`0.2.1`);
   `set_attributes` on a self-closing block; refusal on a paragraph without
   `force`; insert/replace/remove round-trip; `dry_run` writes nothing.
10. Negative matrix: unauthenticated 401; subscriber 403 gate 1; editor on a
    foreign post 403 gate 2; no B1 tool is dangerous, so no admin pin applies.
