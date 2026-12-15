# B5 audit — appearance domain (31 tools)

Date: 2026-10-20. Scope: `plugin/includes/tools/class-bt-mcp-handlers-appearance*.php`
(8 files), the 31 `appearance` catalog rows, the 31 `handler_map` rows,
`verify_scaffold.py` (B5 added to the erroring set, dangerous allowlist 14 → 17)
and the new phpwasm harness (`phpwasm/appearance-{stubs,tests}.php`,
`appearance-runner.js`).

Status: **static-clean and wasm-verified (246 assertions, 0 failures), not
staging-proven.** PORT-PLAN §6.1 S11 still applies: there is no PHP on this host,
so the wasm run is real PHP against stubs, never a WordPress run. §6.2 B5 is the
gate that closes this batch.

---

## 1. What the batch started from

One 628-line file, 31 handlers, no shared helpers, no per-handler docblocks, and a
header that named its borrow source as a glob (`Easy MCP AI includes/tools/
appearance/* plus cli-router theme/menu/widget adapters`) — a form S8 cannot
check and a reviewer cannot audit. Two of the 31 tools were flagged dangerous
(`wp_switch_theme`, `wp_update_theme`), which is what PORT-PLAN §2 B5 said, and
`wp_update_custom_css`, `wp_update_template` and `wp_update_global_styles` were
not — the exact gap D-5 was opened for. Six of the 31 tools were unsafe or wrong
in a way that would have shipped: stored XSS in Additional CSS, a delete that
would remove any post, a partial menu-item update that wiped the link, arbitrary
global-styles posts, widget options written around the widget's own sanitiser,
and theme mods written under a lowercased key.

## 2. Defects found and fixed

Ordered by severity. "Draft" line numbers refer to the pre-B5 file, preserved at
`audit-backup/appearance-draft-B5.php`; the pre-B5 catalog is at
`audit-backup/catalog-B5-pre.php`.

### Security

**D1 — stored XSS: `wp_update_custom_css` filtered nothing (draft:30-46).**
The draft called `wp_update_custom_css_post()` with the caller's string. Core
prints Additional CSS inside `<style id="wp-custom-css">` on every page, and core's
own save path does **not** sanitize — the sanitising lives in the Customizer's
`WP_Customize_Custom_CSS_Setting`. So `{"css":"</style><script>…</script>"}` was
stored as CSS and executed for every visitor, for any user holding `edit_css`
(administrators; on multisite, super admins). Fixed: a literal `</style` is
refused with `bt_mcp_css_style_tag` and nothing written, then
`wp_filter_nohtml_kses()` runs (what the Customizer setting does). Asserted by
`css: </style> refused (stored-XSS path)` and `css: nothing written by the
refused call`.

**D2 — `wp_delete_menu_item` deleted any post (draft:429-445).** The handler took
`menu_item_id`, checked `edit_theme_options` and `delete_post` on it, and called
`wp_delete_post( $id, true )`. Nothing verified the post was a `nav_menu_item`, so
a caller with `edit_theme_options` could pass a page id and permanently delete the
page (force delete, no trash). Fixed: `bt_mcp_appearance_item_post()` refuses
anything that is not a `nav_menu_item` before any capability check, and the
harness asserts a template post survives a delete attempt (`items: delete refuses
a post that is not a menu item`).

**D3 — `wp_update_menu_item` wiped the link it was not asked to touch
(draft:394-427).** `wp_update_nav_menu_item()` parses its `$data` over a set of
**empty defaults** (`menu-item-type` → `custom`, url → `''`, object → `''`).
Sending `{"menu_item_id":12,"title":"New"}` therefore rewrote a page link as a
custom link with an empty URL, silently. Fixed: the stored item is read, converted
to the full `menu-item-*` set by `bt_mcp_appearance_item_args()`, and the caller's
changes are overlaid. The harness asserts url/object/type survive a title-only
update, and the stub reproduces core's defaults so the regression is real.

**D4 — protected pointers were writeable as theme mods (draft:61-74).** Any key
was accepted. Two are dangerous: `custom_css_post_id` points the print-CSS hook at
an arbitrary post (turning, say, a page body into CSS on every page) and
`nav_menu_locations` decides which menu renders in each theme location, where a
partial array unsets the rest. Fixed: `bt_mcp_appearance_mod_denied()` refuses
both plus `custom_css` (with Easy's wording, borrow-listed) in update **and**
delete, and every key in a `keys` batch is checked before the first removal.

**D5 — widget writes bypassed the widget's own sanitiser (draft:472-592).** The
draft wrote `widget_<id_base>` and `sidebars_widgets` options directly: settings
were stored raw (no `WP_Widget::update()`), an unregistered `id_base` created an
orphan option, `show_instance_in_rest` was ignored so "editable" was claimed for
types that refuse it, `sanitize_key()` lowercased id_bases, blocked markup was
never filtered, and `wp_retrieve_widgets()`/`array_version` were never written
(the Widgets screen's repair path). Fixed: the whole domain now goes through the
core REST controllers (`/wp/v2/widgets`, `/wp/v2/sidebars`) exactly as the
borrowed Easy trait does, so instance sanitising, legacy-type refusal, `wp_kses_post`
on block content, sidebar moves and ordering are core behaviour.

**D6 — `wp_update_global_styles` wrote arbitrary post content (draft:223-248).**
`get_posts( 'post_type=wp_global_styles', posts_per_page=1 )` returns whichever
global-styles post sorts first — possibly another theme's, possibly a style
variation's — and the handler then wrote raw `post_content`, so an invalid
theme.json value was stored and only broke the site's CSS later. Fixed: the record
is discovered through `/wp/v2/global-styles/themes/<stylesheet>` (with a
`wp-global-styles-<stylesheet>` post-name fallback) and written through
`/wp/v2/global-styles/<id>`, so `WP_Theme_JSON` validates it. `get` reads the
stored user data with `context=edit` instead of decoding whatever post came back.

**D7 — `wp_update_theme` echoed HTML into the response (draft:120-144).** A bare
`WP_Upgrader_Skin` prints its progress to output during `upgrade()`, which would
have corrupted the JSON-RPC body mid-response. Fixed: `WP_Ajax_Upgrader_Skin`
buffers the log and collects errors; the last 20 lines are returned with every URL
cut to its host (`bt_mcp_appearance_redact_urls`), because package URLs can carry
licence keys. The draft also defaulted a missing `stylesheet` to the **active**
theme, so an argument-less call updated whatever was live; the argument is now
required, and `version`/`package` are refused by name (PORT-PLAN P-14: no custom
package URL path).

**D8 — `wp_switch_theme` activated without a preflight (draft:100-118).** Only
`exists()` was checked. A theme with a missing parent, a broken `style.css`, unmet
`Requires PHP`/`Requires WP` headers, or (multisite) one not enabled for the site
would be switched to, leaving the site unstyled. Fixed with upstream's preflight:
`is_allowed()`, `errors()`, parent existence, `validate_theme_requirements()`;
plus a read-back that fails the call if WordPress did not actually activate the
theme, and `changed: false` when it was already active.

### Correctness

**D9 — theme mod keys were lowercased (draft:61-89).** `sanitize_key()` lowercases
and strips brackets. Blocksy's mods are camelCase (`colorPalette`, `fontColor`,
`headerSearchIcon`, `sidebar_position` is snake but the palette keys are not), so
the draft wrote `colorpalette` while the theme read `colorPalette`: a write that
reported success and changed nothing. Every `foo[bar]` key was also destroyed.
Fixed: `bt_mcp_appearance_mod_key()` validates the shape
(`^[A-Za-z0-9_-]+(\[[A-Za-z0-9_-]+\])*$`, ≤191 bytes) and preserves case;
`bt_mcp_appearance_mod_get/set/remove` implement the `foo[bar]` path on top of
`get_theme_mod`/`set_theme_mod` the way core's `get_theme_mod()` reads it.

**D10 — `foo[bar]` paths were mis-split (found by the harness, not the draft).**
The first version of `bt_mcp_appearance_mod_path()` split the whole key, so
`header_settings[height]` produced `('header_settings','height')` and the write
nested a second copy of the base. The wasm run caught it
(`FAIL mods: foo[bar] path write`); the helper now splits only the bracketed tail.
Recorded because it is exactly the class of bug a static read does not see.

**D11 — double `wp_unslash()` ate backslashes (draft:41, 72, 407, 497, 552).**
MCP arguments arrive JSON-decoded, i.e. already unslashed. The draft unslashed the
CSS, theme-mod values, menu titles and widget settings a second time, so
`content: "\201C"` was stored as `content: "201C"` and a Windows path lost its
separators. Fixed: no handler unslashes an argument; `wp_slash()` runs exactly once
where core needs slashed data (`wp_update_post`).

**D12 — writes reported success, not state.** `updated: true` everywhere, no
previous value, no read-back. `wp_delete_theme_mod` returned `deleted: true` even
when nothing was stored; `wp_get_custom_css` had no `post_id`; `wp_get_menu` had no
slug/description. Fixed: every write returns `previous`/`stored`/`changed` (theme
mods), `post_id`/`revision_id`/`length` (CSS), `previous_length`/`length`
(templates), `old_version`/`new_version`/`messages` (theme update), `moved`
(menu item), `emptied_locations` (menu delete), `orphaned_children` (item delete),
`applied`/`failed`/`not_applied` (reorder).

**D13 — menus had no slug, description or membership checks (draft:250-338).**
`wp_create_menu` ignored `slug`/`description`; `wp_update_menu` could not change a
slug; `wp_create_menu_item` required a title even for a page link, never validated
`object`/`object_id`/`post_type`/`show_in_nav_menus`, and accepted a `parent_id`
from another menu. Fixed: `bt_mcp_appearance_menu_slug()` (sanitize_title, empty
refusal, slug-in-use refusal naming the other menu), description passthrough, the
four item kinds, `read_post` on the linked object, `show_in_nav_menus` checks,
cross-menu parent refusal.

**D14 — `wp_reorder_menu_items` could not express nesting and skipped failures
(draft:447-470).** It took a flat `order` id list, wrote `menu_order` with
`wp_update_post()` without checking the result, never verified the ids belonged to
`menu_id` (it could renumber another menu), and `continue`d past items the caller
may not edit — a partial reorder reported as success. Fixed: upstream's
`items: [{id,parent}]` + `strict` contract, with the whole plan validated
(membership, duplicates, self-parent, cycle) before the first write, per-item
`edit_post` checks before the first write, only changed rows written, and an
explicit partial-failure report.

**D15 — long values were returned whole.** A theme mod holding a serialised
builder layout can be megabytes, and the draft returned every mod. Fixed: values
whose JSON exceeds 64 KB are listed in `truncated` (with their byte size) instead
of being returned, and `keys` is capped at 50.

### Contract / hygiene

**D16 — argument names were inconsistent.** `id` on three menu tools and
`menu_id` on the rest; `settings` on widgets where upstream uses `instance`;
`id` vs `template_id` on templates; the global-styles draft took a `config` blob.
Fixed: `menu_id` canonical with `id` accepted as an alias (a conflict is refused,
not silently resolved), `instance` canonical with `settings` accepted on create
only, `id` canonical for templates with `template_id` accepted, and
`styles`/`settings` canonical for global styles (`config` refused with a pointer —
the draft's blob had no defined semantics).

**D17 — unknown arguments were ignored.** Every one of the 31 tools now refuses
argument names outside its contract with `bt_mcp_unsupported_arg` and lists the
accepted ones. That is also how the unported upstream arguments surface honestly:
`publish` (Customizer changeset), `include_editable` (Customizer manager),
`skip_update_check` (wordpress.org request), `version` (package URL),
`include_variations` / `variation_slug` (theme.json variations), `order` (flat
reorder list), `config` (global-styles blob).

## 3. Per-tool result

| Tool | Gate 1 | Dangerous | Change |
|---|---|---|---|
| `wp_get_theme_mods` | `edit_theme_options` | no | keys/paths validated, case preserved, null for unstored, 64 KB truncation, `include_editable` refused |
| `wp_update_theme_mod` | `edit_theme_options` | no | case-preserving keys, pointer denylist, typed values (scalar/array), 64 KB cap, previous/stored/changed, `foo[bar]` writes |
| `wp_delete_theme_mod` | `edit_theme_options` | no | `key` or `keys` (≤50), all keys checked first, `deleted` tells the truth, sub-key removal |
| `wp_get_custom_css` | `edit_theme_options` | no | any installed theme readable, `active`/`post_id`/`length` |
| `wp_update_custom_css` | `edit_theme_options` | **yes (D-5)** | `</style` refusal + `wp_filter_nohtml_kses`, replace/append, active-theme-only, `edit_css` gate 2, 256 KB cap, revision read-back |
| `wp_get_active_theme` | `switch_themes` | no | author, parent, block-theme flag, Requires WP/PHP, theme root |
| `wp_list_themes` | `switch_themes` | no | status per theme, stored update offer + package **host**, no network call |
| `wp_switch_theme` | `switch_themes` | **yes** | full preflight (broken/parent/requirements/multisite), read-back, `previous`, `changed` |
| `wp_update_theme` | `update_themes` | **yes** | silent skin, logged+redacted messages, no stored offer refused, DISALLOW_FILE_MODS and FTP refusals, required stylesheet, old/new version |
| `wp_get_template` | `edit_theme_options` | no | id format check, template **and** template part, block-theme refusal, full markup |
| `wp_list_templates` | `edit_theme_options` | no | `type` template/template_part/all, one row shape |
| `wp_update_template` | `edit_theme_options` | **yes (D-5)** | block-theme gate, `edit_post` on the record, 512 KB cap, not-customised refusal, length/changed read-back |
| `wp_get_global_styles` | `edit_theme_options` | no | resolved through the REST route, stored `settings`/`styles`, classic-theme refusal |
| `wp_update_global_styles` | `edit_theme_options` | **yes (D-5)** | REST write (WP_Theme_JSON validates), `merge` deep-merge, object `edit_post` check, before/after read-back |
| `wp_create_menu` | `edit_theme_options` | no | slug + description, slug-in-use and duplicate-name refusals |
| `wp_get_menu` | `edit_theme_options` | no | slug/description/status, `id` alias |
| `wp_update_menu` | `edit_theme_options` | no | name/slug/description, 409 on a taken name, nothing-to-do refusal |
| `wp_delete_menu` | `edit_theme_options` | no | item count, `emptied_locations` warning |
| `wp_list_menus` | `edit_theme_options` | no | assignments + registered location names |
| `wp_create_menu_item` | `edit_theme_options` | no | four item kinds, read_post on the object, `show_in_nav_menus`, cross-menu parent refusal, target/classes/position |
| `wp_list_menu_items` | `edit_theme_options` | no | status/classes/object/xfn/attr_title/description |
| `wp_update_menu_item` | `edit_theme_options` | no | full-field merge (D3), move between menus, url only on custom links |
| `wp_delete_menu_item` | `edit_theme_options` | no | post-type check (D2), `orphaned_children` warning |
| `wp_reorder_menu_items` | `edit_theme_options` | no | `items:[{id,parent}]`, strict mode, cycle/membership checks, per-item caps, partial-failure report |
| `wp_create_widget` | `edit_theme_options` | no | core REST create, type/legacy refusal, kses filtering, position |
| `wp_get_widget` | `edit_theme_options` | no | core REST read with rendered HTML |
| `wp_update_widget` | `edit_theme_options` | no | instance merge, sidebar move, position, legacy refusal, `changed` |
| `wp_delete_widget` | `edit_theme_options` | no | core REST force delete |
| `wp_list_widgets` | `edit_theme_options` | no | grouped by sidebar, 0-based position, editable flag, orphan groups kept |
| `wp_list_widget_types` | `edit_theme_options` | no | `settings_editable` per type, description, sorted |
| `wp_list_sidebars` | `edit_theme_options` | no | widget counts, `wp_inactive_widgets` flagged |

## 4. D-5 applied — dangerous set 14 → 17

D-5 ("raise site-wide appearance writes to dangerous: yes for template, global
styles, custom CSS; no for menus/widgets") is implemented:

- `wp_update_custom_css`, `wp_update_template`, `wp_update_global_styles`:
  `dangerous => true` in the catalog.
- `wp_switch_theme`, `wp_update_theme`: already dangerous, unchanged.
- Menus, menu items, widgets and theme-mod writes: **not** dangerous, unchanged.

Consequences, all verified:

- `cat.count("'dangerous' => true")` is now **17** (was 14). `verify_scaffold.py`
  S6's hard-coded allowlist and the `== 17` assert were updated; PORT-PLAN's
  "dangerous total 14 ✔" and `search-tools`' "137 with dangerous hidden" become
  **17 / 134**. That is a plan-level number change and is raised as **N-18** for
  Brad's explicit ratification (PORT-PLAN §5 step 1 requires sign-off for a
  `dangerous` change; §11's D-5 recommendation is "yes" for exactly these three).
- Gate-1 caps are untouched (no widening anywhere).
- The dispatcher's audit row and admin pin are unchanged; the wasm harness asserts
  that a second administrator (`user_id 2`) is refused with `bt_mcp_admin_only`
  by all three flipped tools.

## 5. Attribution

Per-file borrow is in each file header and in `ATTRIBUTION.md` (B5 section). In
summary: `tools/appearance/*` (theme mods, custom CSS, the Customizer DENIED_REASONS
list), `tools/themes/*` (the activation preflight, update upgrader shape, list
fields), `tools/templates/*`, `tools/styles/*`, `tools/menus/*` (slug rules, item
kinds, reorder planning), `tools/widgets/*` + `trait-widget-rest.php` (the
REST-delegation shape), plus `royal-mcp/includes/MCP/Server.php` for the
theme-mod/theme references and `Tool_Capabilities.php`'s `edit_theme_options`
mapping. Nothing is copied verbatim; the Easy `Customizer_Settings` manager
(1102 lines, `wp_die` trapping, filter-depth unwinding) is **not** ported — see
N-17.

## 6. Verification

**Static (PORT-PLAN §6.1).** `verify_scaffold.py` → `B5-static.out`:

```
catalog rows: 151
handler_map rows: 151
S1 ok
S2 ok
dangerous rows: 17
dangerous rows: 17
adapter refs ok
ERRORS: 0
```

S9 sizes (all under the 800-line split rule): appearance 783, css 180, themes 355,
templates 506, menus 378, menu-items 665, menu-order 268, widgets 729.

**Wasm (real PHP 8.3, php-wasm).** `appearance-runner.js` →
`B5-phpwasm.out`:

```
php syntax: 41 files, 0 failures
appearance functional: passes=246 fails=0
GROUP test_theme_mods passes=42 fails=0
GROUP test_custom_css passes=22 fails=0
GROUP test_themes passes=36 fails=0
GROUP test_templates_styles passes=38 fails=0
GROUP test_menus passes=21 fails=0
GROUP test_menu_items passes=30 fails=0
GROUP test_menu_order passes=20 fails=0
GROUP test_widgets passes=37 fails=0
```

The harness executes the real handler files against a stub WordPress that includes
a scripted REST layer for widgets, sidebars and global styles, and it reproduces
core's empty-default behaviour in `wp_update_nav_menu_item()` so the D3 regression
is provable rather than assumed. It is not WordPress: no caps map, no `WP_Query`,
no theme.json validation, no filesystem.

**Lazy dispatch / 3-tool wire.** `class-bt-mcp-server.php` untouched. Handler files
are `require_once`d only from `BT_MCP_Registry::execute()`; the eight appearance
files load one handler file plus the shared `-appearance.php` (menu-ordering also
pulls `-menu-items.php`), never a sibling domain. No hooks, routes or options are
registered at load. `handler_map` is still 151 rows.

## 7. What staging must prove (PORT-PLAN §6.2 B5, expanded)

On the staging clone, with vendor plugins deactivated, admin user pinned as
`bt_mcp_admin_user`, Blocksy active:

1. **Theme mods on real Blocksy keys.** `wp_list_themes` → `wp_get_theme_mods`
   (full read) to capture the real key set; then `wp_update_theme_mod` on
   `colorPalette` (array), `fontColor` (string) and one numeric layout key;
   confirm the site's CSS changes in the browser and `wp_get_theme_mods` returns
   the same keys **with their case**. Then `wp_delete_theme_mod` and confirm the
   theme default returns. Record the exact keys used — this is the D-5/N-17
   evidence, and the first place a wrong key naming shows up.
2. **Protected mods.** `wp_update_theme_mod` with `custom_css_post_id` and with
   `nav_menu_locations` → 403 `bt_mcp_protected_mod`, nothing changed in the DB.
3. **Additional CSS round-trip.** `wp_update_custom_css` replace with a real
   Blocky override (including a `content: "\201C"` escape), read it back with
   `wp_get_custom_css`, confirm the public page's `<style id="wp-custom-css">`
   matches; append mode; `</style>` payload → 400 and the stored CSS unchanged;
   confirm Hostinger/LiteSpeed does not strip or rewrite the payload.
4. **Global styles** *(needs a block theme; Blocksy cannot prove this)* — switch
   to Twenty Twenty-Five temporarily: `wp_get_global_styles`, then
   `wp_update_global_styles` with `merge:true` changing `styles.color.text`,
   confirm the front end and the Site Editor agree, then without `merge` and
   confirm the removed keys (documented replace semantics), then restore. If a
   block theme is not available, record **not proven** rather than pass.
5. **Templates** *(same block-theme prerequisite)*: `wp_list_templates` (both
   types), `wp_get_template` on a template part, `wp_update_template` on a
   customised template, confirm the page changes and WordPress' post revision
   exists; `wp_update_template` on a theme-file template → 409
   `bt_mcp_not_customized`.
6. **Menus end to end.** create → item (custom link, page, category) → reorder
   with nesting → list → update title only (confirm url survives) → move item to
   another menu → delete item (confirm the orphan warning) → delete menu with a
   location assigned (confirm `emptied_locations` and that the location is empty
   on the front end).
7. **Widgets.** Blocksy's widget areas: list sidebars/types → create a block
   widget at position 0 → update its content → move it to another sidebar →
   delete → confirm the front end each time. Then a legacy type (`text` if
   present) → create refused, instance update refused, move allowed.
8. **Dangerous tools.** As a **non-pinned** administrator: all three flipped tools
   plus switch/update → 403 `bt_mcp_admin_only` (gate 1). As the pinned admin:
   `wp_switch_theme` to Twenty Twenty-Five and back (confirm `previous` reverts
   cleanly, and that the site is not unstyled at any point);
   `wp_update_theme` only if WordPress actually offers an update, otherwise
   record the `bt_mcp_no_update` refusal and skip; confirm no package URL appears
   in the audit row or the response.
9. **Audit rows** for every call above: one row per call, ok/denied/error, arg
   hash not cleartext (the CSS body and the theme-mod values must not be
   readable), tool name correct.
10. **Wire surface unchanged.** `search-tools` returns 151 (134 with dangerous
    hidden — the D-5 number), `get-tool-info` says `ported: true` for all 31,
    three abilities only.

## 8. Open items raised by this batch

`NEEDS-DECISION.md`: **N-17** (Customizer validation not ported — theme mods and
CSS are written without the registered setting's own `sanitize`/`validate`),
**N-18** (D-5 applied: dangerous 14 → 17 needs ratification), **N-19**
(`wp_update_template` will not create a customised copy), **N-20** (no way to
assign a menu to a theme location through MCP), **N-21** (reorder contract moved
from `order` to `items`), **N-22** (theme update reads the stored offer only).
Batch notes B5-1…B5-9 record the decisions that are not decisions (file split,
aliases, REST delegation, `wp_filter_nohtml_kses` narrowing, the harness-found
`foo[bar]` bug).
