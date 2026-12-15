# B2 — Terms domain: audit / diff / harden record

Scope: 19 tools (PORT-PLAN §2 B2, Appendix A "B2 Terms").
Files changed under `plugin/` only.
Static status: **static-clean** (extended `verify_scaffold.py`, S1–S10, 0 errors;
`phplint` parser pass 30/30 files).
NOT staging-proven: this host has no PHP (`php -l` unavailable, D-9). "Static-clean"
is not "verified".

Baseline snapshot before this batch: `audit-backup/class-bt-mcp-handlers-taxonomy.B2-pre.php`
(494 lines, 19 handlers) and `audit-backup/bt-mcp-tool-catalog.B2-pre.php`.

## Tools hardened (19/19)

Gate-1 is the catalog cap (unchanged for all 19 — changing it needs Brad, §5 step 1).
Gate-2 is the object check the handler now performs.

| Tool | File | Gate-1 | Gate-2 (object) | Key changes |
|---|---|---|---|---|
| `wp_get_term` | taxonomy-read | edit_posts | `assign_terms` per taxonomy + readable scope | full shape (+ `url`), `term_id`/`id`/`category_id`/`tag_id`/`slug`, optional taxonomy, numeric-slug safe |
| `wp_get_category` | taxonomy-read | edit_posts | `assign_terms` (category) | `category_id` alias, slug addressing, description/term ids/url in the shape |
| `wp_get_tag` | taxonomy-read | edit_posts | `assign_terms` (post_tag) | `tag_id` alias, slug addressing, description/term ids/url |
| `wp_list_terms` | taxonomy-read | edit_posts | taxonomy readable + `assign_terms`; meta filters need `edit_terms` (+`manage_options` for `_` keys) | real filter set (search/parent/child_of/childless/slug/name/name__like/description__like/include/exclude/exclude_tree/term_taxonomy_id/pad_counts/orderby/order/include_url), honest `total`/`total_pages`, `hide_empty` default false, unsupported args refused by name |
| `wp_list_categories` | taxonomy-read | edit_posts | `assign_terms` (category) | pagination totals, orderby/order, include/exclude, search, parent; `taxonomy` other than category refused |
| `wp_list_tags` | taxonomy-read | edit_posts | `assign_terms` (post_tag) | pagination totals, orderby/order, include/exclude, search; `taxonomy` other than post_tag refused |
| `wp_count_terms` | taxonomy-read | edit_posts | taxonomy readable + `assign_terms` | returns `total` (upstream), not `count`; hidden terms included |
| `wp_create_term` | taxonomy-write | manage_categories | `show_in_rest` + `edit_terms` | name/slug/description/parent validation, size caps, `wp_slash` once, 409 on duplicate with `term_id`, `saved_fields` |
| `wp_create_category` | taxonomy-write | manage_categories | `show_in_rest` + `edit_terms` | description + parent honoured (draft dropped description), duplicate → 409, `saved_fields` |
| `wp_create_tag` | taxonomy-write | manage_categories | `show_in_rest` + `edit_terms` | description honoured; `parent` refused (`bt_mcp_flat_taxonomy`); duplicate → 409 |
| `wp_update_term` | taxonomy-write | manage_categories | `edit_terms` + `edit_term` | PATCH semantics, `clear_description`, `changed`, all-empty refusal, parent validation (self/descendant/foreign), `saved_fields` |
| `wp_update_category` | taxonomy-write | manage_categories | `edit_terms` + `edit_term` | slug sanitized with `sanitize_title` (was `sanitize_text_field`), PATCH + `changed` |
| `wp_update_tag` | taxonomy-write | manage_categories | `edit_terms` + `edit_term` | same; `parent` refused |
| `wp_delete_term` | taxonomy-write | manage_categories | `delete_terms` + `delete_term` | `reassign` (`default`), default-category refusal, read-back of name/slug/count, 404 vs 500 fixed, `show_in_rest` scope |
| `wp_delete_category` | taxonomy-write | manage_categories | `delete_terms` + `delete_term` | `category_id` alias, default-category refusal, `reassign`, read-back |
| `wp_delete_tag` | taxonomy-write | manage_categories | `delete_terms` + `delete_term` | `tag_id` alias, `reassign`, read-back |
| `wp_get_term_meta` | taxonomy-meta | manage_categories | `edit_terms`; `_` keys need `manage_options` | `single` (default true, only with `key`), `withheld_count`, admin sees protected keys, values unserialized, taxonomy omitted allowed |
| `wp_update_term_meta` | taxonomy-meta | manage_categories | `edit_terms` + `edit_term`; protected keys via `edit_term_meta`/registered auth callback or `manage_options` | `value_format` auto/plaintext/json, byte cap, `updated`/`unchanged` honest, read-back, Yoast refusal, blocked-key filter, `wp_slash` once |
| `wp_delete_term_meta` | taxonomy-meta | manage_categories | `edit_terms` + `edit_term`; `delete_term_meta` for protected keys | optional exact `value`, `value_provided`, `remaining` read-back, `deleted` no longer claims success when nothing matched |

File split per PORT-PLAN §3 (>800-line rule) after hardening:
`class-bt-mcp-handlers-taxonomy.php` 434 (shared helpers only),
`-taxonomy-read.php` 579 (7 reads), `-taxonomy-write.php` 695 (9 writes),
`-taxonomy-meta.php` 450 (3 meta tools). Each handler file `require_once`s the
shared base, so lazy dispatch still loads exactly one mapped file plus its base.
Registry: 19 rows re-pointed (7 read / 9 write / 3 meta); handler_map stays 151.
Catalog: all 19 descriptions rewritten; counts still 151, dangerous still 14,
3-tool wire untouched.

## Defects fixed (draft → hardened)

1. **Backslash corruption (data loss).** The draft called `wp_unslash()` on names,
   slugs, descriptions and meta values, then passed them to `wp_insert_term()`,
   `wp_update_term()`, `update_term_meta()` — all of which unslash again. `C:\temp`,
   `\u00e9` and `\"` were eaten on every write and every key lookup. Now: no unslash of
   input (the dispatcher hands decoded values, §3), exactly one `wp_slash()` before
   the core write.
2. **Create/update capability was wrong.** The draft gated creates on
   `cap->manage_terms`. WordPress' REST terms controller (and therefore upstream)
   requires `cap->edit_terms`; on custom taxonomies those are different caps
   (`manage_product_terms` vs `edit_product_terms`), so the draft could refuse a
   caller WordPress would allow and check a cap the operation does not use. All
   create/update paths now use `edit_terms` (+ `edit_term` for the object).
3. **No write boundary.** The draft would write terms into any registered taxonomy,
   including core internals (`wp_theme`, `wp_template_part_area`) and plugins'
   private stores. Writes now require `show_in_rest` (upstream's boundary);
   `NEEDS-DECISION N-13` records the alternative.
4. **Reads had no object check at all.** `wp_get_term`, `wp_get_category`,
   `wp_get_tag`, `wp_list_*`, `wp_count_terms` never called `current_user_can()`.
   Each now checks the taxonomy's `assign_terms`, and taxonomies that are neither
   public nor `show_in_rest` need `manage_options` (PORT-PLAN §1.1 item 5).
5. **Term addressing was broken and unsafe.** Only `id` was accepted (upstream
   clients send `term_id` / `category_id` / `tag_id` → 400), a non-numeric id was
   silently `absint()`-ed to 0 → misleading 404, slugs were unreachable, and a
   **numeric slug was read as a term ID** (WordPress' `get_term()` behaves that way):
   asking for the tag whose slug is `2026` returned term 2026 or 404. Now `id`,
   `term_id`, `category_id`, `tag_id` and `slug` all resolve; `slug` and `by=slug`
   force slug interpretation even for all-digit values; `by=id` forbids slugs.
6. **`wp_update_term` data loss.** `description` was written through
   `sanitize_text_field()` (stripping markup) and any sent value — including `''` —
   overwrote it; there was no `clear_description`, no `changed` flag, no
   all-empty refusal, no taxonomy argument, and `parent` was written unvalidated
   (self-parent, descendant loops, a parent from another taxonomy). All fixed:
   PATCH semantics (empty string preserves, `clear_description` blanks, both
   together is a 400), `changed`, `bt_mcp_no_fields`, parent validation.
7. **`wp_update_category` wrote an unsanitized slug.** It used
   `sanitize_text_field()` instead of `sanitize_title()`, so a slug with a space or
   capital was stored as sent (invalid permalink segment). Uses `sanitize_title()`,
   and an empty slug is refused rather than silently ignored.
8. **Deletes were blunt and lossy.**
   `wp_delete_term`/`_category`/`_tag` ignored `reassign` (upstream supports it),
   had no default-category guard, returned `deleted:true` with no read-back, and
   mapped a `false` result to 500 instead of 404. Now: `reassign` validated in the
   same taxonomy, `default_category` refused (`bt_mcp_default_category`), 404 for a
   missing term, and the response carries the deleted `name`, `slug` and `count`
   plus the `reassigned_to` target.
9. **`wp_list_terms` was four arguments.** No `total`/`total_pages`/`page`
   (callers could not page), `per_page` default 50 (upstream 100), `hide_empty`
   default true (upstream false), no orderby/order, none of the collection filters,
   no term-meta filters, and unknown arguments were silently ignored. Rebuilt on the
   upstream filter set with a second id-only query for an honest total; unsupported
   arguments are refused by name (`bt_mcp_unsupported_arg`).
10. **`wp_list_categories` / `wp_list_tags` were counts, not lists.** No totals,
    no orderby/order, no include/exclude/slug, categories had no `search`, and a
    `taxonomy` argument was silently ignored — the wrong-taxonomy trap is now an
    error pointing at `wp_list_terms`.
11. **`wp_count_terms` returned the wrong key** (`count`; upstream `total`) and
    skipped every capability check.
12. **Term-meta read dropped data and used the wrong cap.** No `single` argument,
    no `withheld_count`, protected keys invisible to administrators as well, key not
    sanitized, values not unserialized on the single-key path, and the gate was
    `manage_terms` (draft) instead of `edit_terms` (the cap that reads term meta).
13. **Term-meta write could not write plugin meta at all, and lied about success.**
    It refused every `_`-prefixed key even for an administrator whose plugin had
    registered the key with an auth callback (WordPress allows exactly that), had no
    `value_format`, no size cap, no read-back, and always returned `updated: true`
    even when nothing was stored. Now: the trait's protected-key rule is ported
    (`edit_term_meta` answer for the term+key → registered-key refusal → admin
    fallback), `value_format` auto/plaintext/json, 100 KB stored-value cap,
    honest `updated`/`unchanged`, `value` read-back, Yoast term-meta refusal, and a
    `bt_mcp_term_meta_blocked_key_patterns` filter.
14. **Term-meta delete claimed success when nothing matched** and had no exact-value
    mode. Now `deleted` is the real result, `value` is optional, and `remaining`
    is returned.
15. **The shape was thin and inconsistent.** `bt_mcp_tax_shape()` returned
    `term_id`/`name`/`slug`/`parent`/`count` only — no `id` (every other BT-MCP tool
    returns `id`), no `description`, `term_taxonomy_id`, `term_group` or `url`. All
    write tools also now return `saved_fields` (PORT-PLAN §3 return contract).
16. **Borrow headers over-claimed.** "Easy `includes/tools/taxonomy/*` and cli-router
    adapters" for code that was a rewrite; no exact paths, no "Rewritten, not
    copied" list, no `Danger:` list. Each file now names its exact upstream files
    (S8-verified) and what deviates.
17. **One 494-line file mixed reads, writes and meta.** After hardening it crossed
    the §3 800-line rule; split into base / read / write / meta with registry rows
    updated. No behaviour depends on load order beyond the explicit `require_once`.

## Deliberate divergences (recorded, not silently taken)

- **B2-1 Term addressing is a superset of upstream.** `by` and the id aliases are
  additions; upstream clients keep working unchanged. Rationale: defect 5.
- **B2-2 Term meta is not registration-gated (unlike B1 post meta).** Upstream's
  term-meta contract is capability + protected-key based, and the documented use case
  is reading/writing Rank Math / Yoast / AIOSEO term meta, which plugins do not
  register with `show_in_rest`. Registration-gating would break it. Unprotected
  arbitrary keys are writable; `_` keys follow the trait rule; a blocked-key filter
  exists for a site that wants to narrow it. `NEEDS-DECISION N-14`.
- **B2-3 `wp_count_terms` returns `total`** (upstream) instead of the draft's
  `count`. Draft-only contract, no clients have run against it.
- **B2-4 No confirm/dry-run on deletes.** Terms have no trash, upstream has no
  confirmation, and a fake dry run would be worse than none. Instead: default
  category refused, `reassign` supported, read-back returned, description says
  irreversible. If Brad wants two-step deletes that is a new argument, not a
  silent behaviour change.
- **B2-5 `wp_get_term_meta` gate-1 stays `manage_categories`** (catalog, Appendix A).
  Gate-2 uses the taxonomy's `edit_terms`; for a custom taxonomy whose edit cap is
  narrower, gate 2 is the binding one. Widening/narrowing gate-1 needs Brad.
- **B2-6 Yoast term-meta keys are refused** when `WPSEO_Taxonomy_Meta` exists,
  because Yoast does not read `_yoast_wpseo_*` term meta — the write would change
  nothing on the site. Rank Math / AIOSEO term meta is not refused.

## Static verification (actual output)

`python verify_scaffold.py` →

```
catalog rows: 151
handler_map rows: 151
S1 ok
S2 ok
dangerous rows: 14
S9 sizes: ... class-bt-mcp-handlers-taxonomy-meta.php=451,
  class-bt-mcp-handlers-taxonomy-read.php=580,
  class-bt-mcp-handlers-taxonomy-write.php=696,
  class-bt-mcp-handlers-taxonomy.php=435 ...
dangerous rows: 14
adapter refs ok
ERRORS: 0
```

`node phplint/lint.js` (php-parser 3.7.0, PHP 8.2 grammar) → **30 files, 0 syntax
failures**. This is a parser pass, not `php -l` and not execution; D-9 still stands
for runtime semantics.

Verifier change for this batch: `B2_FILES` added and `flag()`/S10 now treat findings
in the four taxonomy files as errors (previously they were notes). The remaining
notes are unchanged other-batch items (proof/comment/CPT gating, media
`file_put_contents`, feedback `update_option`, 5 core-hook registrations without the
`bt_mcp` prefix).

## What staging must prove for B2 (PORT-PLAN §6.2 + §4 negatives)

Paste real request/response excerpts into `scratch/bt-mcp/stage-proof/B2.md`.

1. **Category lifecycle.** `wp_create_category` (name, slug, description, parent) →
   `wp_get_category` → `wp_list_categories` (`total`, `total_pages`, `page`,
   `per_page`) → `wp_update_category` (rename, re-slug, re-parent) →
   `wp_delete_category` with `reassign`; confirm posts that had only that category
   moved to the reassign target, posts with other categories kept them, and children
   were reparented (not deleted).
2. **Tag lifecycle + numeric slug.** Create a tag named `2026` (slug `2026`);
   `wp_get_tag {slug:"2026"}` must return that tag, while `wp_get_tag {id:"2026"}`
   must resolve term ID 2026 (or 404) — prove the two are different terms, and that
   `by:"slug"` reaches the numeric slug. Then update, delete.
3. **Custom taxonomy CRUD.** One REST-registered custom taxonomy: create/update/delete
   a term with `wp_create_term`/`wp_update_term`/`wp_delete_term`. A taxonomy with
   `show_in_rest => false`: writes refused (`bt_mcp_taxonomy_not_rest`); reads refused
   (`bt_mcp_taxonomy_private`) for a non-admin and allowed with `manage_options`.
4. **Duplicates and parents.** Duplicate name under the same parent → 409 carrying
   `term_id`; same name under a different parent → allowed with a suffixed slug;
   `parent` = self → 400; `parent` = descendant → 400; `parent` from another
   taxonomy → 400; `parent` on a tag → 400 `bt_mcp_flat_taxonomy`.
5. **PATCH semantics.** Empty `description` preserves the stored one;
   `clear_description: true` blanks it; both together → 400; no fields → 400;
   empty `name`/`slug` → 400; `changed: false` on a no-op rewrite with the notice.
6. **Backslash/unicode round-trip.** Term name and description containing
   `C:\temp\file`, `\u00e9`, quotes and an emoji: create → get → list → update, byte
   identical, `saved_fields.description_sha256` stable.
7. **Term meta gating.** As an editor: `_`-prefixed key write → 403
   `bt_mcp_protected_meta`; as an administrator the same unregistered key writes and
   reads back. Register a key whose auth callback denies the caller → the refusal
   names the registered key. Unprotected key round-trip with `value_format`
   `auto`, `plaintext` (backslashes preserved), `json`; 100 KB+ value → 413;
   identical rewrite → `unchanged: true`; delete with exact `value` leaves the other
   rows and returns `remaining`; delete of a missing key → `deleted: false`.
8. **List filters and their gates.** `wp_list_terms` with `meta_key`/`meta_value`/
   `meta_compare` as an editor without `edit_terms` → 403; with it → correct rows;
   protected key without `manage_options` → 403; `orderby: meta_value` without
   `meta_key` → 400; `include` + `exclude` → 400; `child_of` + `parent > 0` → 400;
   `per_page` 500 clamps to 100; `total` equals the number of matching terms (not the
   page size).
9. **`wp_add_post_terms` cross-check (B1 tool, term domain).** `tag_names`
   auto-creates only with `assign_terms`/`edit_terms`; a numeric tag name is created
   and assigned as a term, not read as an ID; `by: "slug"` with a numeric slug
   assigns the intended term.
10. **Counts agree.** `wp_count_terms` `total` equals `wp_list_terms` `total` for the
    same taxonomy (empty terms included).
11. **Negative matrix.** Unauthenticated → 401; subscriber → 403 gate 1; author
    (`edit_posts`, no `manage_categories`) → 403 gate 1 on every write; editor passes
    gate 1 but a custom taxonomy with a different `edit_terms` → 403 gate 2; no B2
    tool is `dangerous`, so no admin pin applies; audit rows exist for ok / denied /
    error with an argument hash, never cleartext.
12. **Wire and dispatch.** `get-tool-info` reports `ported: true` for all 19;
    `search-tools` still 151 (137 with dangerous hidden); executing a read tool loads
    only the base + read file, a write only base + write, meta only base + meta (prove
    with a temporary `get_included_files()` probe, then remove it).

## Open items

- **N-13** term write scope for non-REST taxonomies (current: refuse).
- **N-14** term meta read/write scope (current: upstream's cap + protected-key rule,
  not B1's registered-only rule).
- Neither blocks staging; both are record-only until Brad answers.
