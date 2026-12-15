# B6 audit — revisions + history domain (8 tools)

Date: 2026-10-20. Scope: `plugin/includes/tools/class-bt-mcp-handlers-revisions.php`
(rewritten), `-revisions-snapshots.php` (new, helper file), `-revisions-history.php`
(new), the 8 `revisions` catalog rows, the 8 `handler_map` rows,
`verify_scaffold.py` (B6 added to the erroring set; repo-path override; S5
gate-helper allowance) and the new phpwasm harness
(`phpwasm/revisions-{stubs,tests}.php`, `revisions-runner.js`,
`revisions-draft-probe.js`).

Status: **static-clean and wasm-verified (178 assertions, 0 failures), not
staging-proven.** PORT-PLAN §6.1 S11 still applies: there is no PHP on this host,
so the wasm run is real PHP 8.3 against stubs, never a WordPress run. §6.2 B6 is
the gate that closes this batch.

The pre-B6 draft is preserved at `audit-backup/revisions-draft-B6.php` and its
behaviour is recorded, by execution, in `B6-draft-probe.out` — every defect
below that says "probe:" was produced by running that file, not by reading it.

---

## 1. What the batch started from

One 211-line file, 8 handlers, no shared helpers, no size caps, no paging, no
per-handler docblock, and a header that named its borrow source as a glob
(`Easy MCP AI includes/tools/revisions/* and includes/tools/history/*`) — a form
S8 cannot check and a reviewer cannot audit. The snapshot the header advertised
("Royal Undo_Store idiom") was a single `bt_mcp_undo_<post_id>` option with no
token, no expiry, no owner, no consume, overwritten by the next restore, and
written without checking whether the write succeeded.

Worse, the domain had four defects that would have shipped as real behaviour:

- revision **bodies** were readable with `read_post`, so any subscriber who can
  read a published post could read its pre-publication history;
- `wp_delete_revision` deleted history with `edit_post` alone, bypassing core's
  deliberate capability refusal, without recording what it destroyed;
- `wp_restore_revision` reported `restored: true` when core returned a
  `WP_Error`, i.e. it could claim a restore it never performed;
- `wp_history_diff` called `wp_text_diff()`, which is not loaded during a REST
  or MCP request, so **every diff call was a fatal error**.

## 2. Defects found and fixed

Ordered by severity. "Draft" line numbers refer to
`audit-backup/revisions-draft-B6.php`.

### Security

**D1 — revision bodies were gated on `read_post` (draft:50, 73, 154, 189).**
Easy declares these tools `read` while its REST calls use `context=edit`, which
core gates with `edit_post`; the draft copied the declaration and kept only
`read_post` in the handler. A revision holds the pre-publication body: drafts,
deleted paragraphs, private notes. PORT-PLAN §4 item 5 requires
`edit_post(parent)` for revisions. Fixed: every body-bearing read and every write
runs `current_user_can( 'edit_post', $parent )` inside
`bt_mcp_revisions_target()` / `bt_mcp_history_post()`. Probe (draft):
`get_without_edit_post = returned 7 bytes of body`,
`list_without_edit_post = returned 3 revisions`. Asserted by
`get: edit_post is required to read the body`,
`list: read_post is not enough; edit_post is required`,
`history: edit_post is required to read a history`.

**D2 — `wp_delete_revision` deleted history with `edit_post` (draft:133).**
Deleting a revision removes the only copy of that body; core refuses it at the
capability layer for every user, admins included (`map_meta_cap()` answers
`do_not_allow` for a revision), which is why Easy's tool always fails. The draft
called `wp_delete_post_revision()` with `edit_post`, so an author could destroy
revision history on their own post. Fixed: the delete branch requires
`delete_post` on the parent (PORT-PLAN §4 item 5), snapshots the body first, and
the response carries a `note` that says exactly which core refusal it bypasses.
Probe (draft): `delete_without_delete_post = deleted:yes`. Asserted by
`delete: edit_post alone is not enough; delete_post is required` and
`delete: a refused delete leaves the revision in place`.

**D3 — the snapshot could not be written and nobody noticed (draft:101-112).**
`update_option()`'s return value was ignored, so a failed write (read-only
options table, object-cache failure, WAF) still proceeded to overwrite the post:
the one case where the snapshot matters most. Fixed: `store()` propagates the
failure, and both write paths fail closed with 500 `bt_mcp_snapshot_failed`
before touching the post. Asserted by
`restore: fails closed when the snapshot cannot be stored` and
`restore: no write happens when the snapshot failed`.

**D4 — snapshots had no owner (draft:101-112).** Every user's pre-restore bodies
landed in one option row keyed only by post id; nothing recorded who took it and
nothing scoped reads. Fixed: every entry carries `user_id`, `read()` and
`apply(token)` return the same opaque `null`/404 for another user's snapshot
(Royal's rule), and `history_list` shows only the caller's own. Asserted by
`history: another user does not see my snapshots` and
`apply: a token is bound to its owner`.

### Correctness

**D5 — `restored: true` on a core `WP_Error` (draft:113-117).** Core's
`wp_restore_post_revision()` returns `WP_Error` when `wp_update_post()` fails;
the draft only tested `false === $result`, so an error was reported as a
successful restore with nothing written. Probe (draft):
`restore_on_WP_Error = {"restored":true,...}` with the body still `Live body`.
Fixed: `is_wp_error()` is handled, the unused snapshot is discarded, and the
response is 500 `bt_mcp_restore_failed` carrying core's message. Asserted by
`restore: a core WP_Error is reported as an error, not restored:true`,
`restore: nothing is written on a core refusal`,
`restore: the unused snapshot is discarded on failure`.

**D6 — `wp_history_diff` was a guaranteed fatal (draft:192-193).**
`wp_text_diff()` is defined in `wp-admin/includes/revision.php`, which is not
loaded on a front-end/REST request. Probe (draft):
`diff_threw = Error: Call to undefined function wp_text_diff()`. Fixed: the tool
computes its own bounded field diff (common prefix/suffix trim, changed line
counts, capped preview) instead of loading admin includes into an MCP call. See
NEEDS-DECISION N-26. Asserted by the whole `test_history_diff` group (21
assertions), including `diff: the common prefix is trimmed` and
`diff: only the changed middle is counted`.

**D7 — `history_get` and `history_apply` gated twice and audited the wrong tool
(draft:168-174, 202-211).** Both re-dispatched to the revision handlers, so each
call ran `check_call()` twice with two different tool names. Probe (draft):
`history_get_gate_calls = ["wp_history_get","wp_get_revision"]`,
`history_apply_gate_calls = ["wp_history_apply","wp_restore_revision"]`. That
double-gates on the inner tool's catalog cap, double-counts nothing in the audit
(the dispatcher audits once) but makes the gate path unreviewable. Fixed: one
shared internal write path (`bt_mcp_revisions_restore_target()`), one
`check_call()` per dispatch. Asserted by
`gates: <tool> calls check_call exactly once with its own name` for all 8 tools.

**D8 — `wp_history_diff` answered 403 for a client error (draft:189-191).** Two
revisions of different posts are a bad request, not a permission problem; the
draft's message ("Revisions do not belong to a post you can read") misleads the
caller into thinking they lack a capability. Fixed: 400
`bt_mcp_revision_mismatch` naming both parents, with `edit_post` still enforced
separately on the real parent. Asserted by
`diff: revisions of different posts are a 400, not a 403`.

**D9 — no `post_id` cross-check (draft:66-75, 87-98, 125-135).** The draft took
`revision_id` alone and acted on whatever parent it found. Easy requires both
(post + revision), which is the defensive contract: it makes a mismatched client
state visible instead of silently operating on a different post. Fixed:
`post_id` is optional (so a caller with only a revision id is not blocked) but
when sent it must equal the real parent, else 400. Asserted by
`get: a wrong post_id is refused, not ignored`.

**D10 — `wp_list_revisions` loaded every revision object and had no paging
(draft:53-58).** No `per_page`/`page`, no `total`/`total_pages`, no
`content_length`, no `is_latest`, no `date_gmt` — on a post with hundreds of
revisions the tool returned every object (bodies included, in memory) and a
payload that grows without bound. Fixed: an ids-only query for the count
(`fields => ids`), a page slice of at most 100, per-page revision fetches, and
Easy's paging envelope. Asserted by
`list: total counts every revision`, `list: page 2 holds the oldest revision`,
`list: a page past the end is empty, not an error`,
`list: the body is never included`.

**D11 — attachment revisions and orphans were fair game (draft:69-75, 91-98,
129-135).** `wp_get_post_revision()` also returns attachment revisions (image
edits), and an orphan revision (parent deleted) produced
`current_user_can( 'edit_post', 0 )` → a misleading 403. Fixed: 409
`bt_mcp_unsupported_post_type` for attachment/revision parents (with a pointer to
the media tools), 409 `bt_mcp_orphan_revision` for a revision with no parent,
404 when the parent row is gone. Asserted by
`restore: an attachment revision is refused`,
`restore: a revision whose parent post is gone is a 404`.

### Contract and reporting

**D12 — the "Royal Undo_Store idiom" was not applied (draft:99-112).** One
option per post, overwritten on the next restore, no token, no expiry, no owner,
no consume, no discard, no bound. Probe (draft):
`snapshot_option_names = ["bt_mcp_undo_42"]`,
`snapshot_keys = ["taken_at","taken_by","revision_id","title","content","excerpt"]`,
`snapshot_has_token = false`, `snapshot_has_expiry = false`,
`second_restore_overwrites_snapshot = true`. Fixed — see §4 for the mapping and
the deliberate deviations. Asserted by 12 snapshot assertions in `test_restore`,
`restore: the snapshot ring is capped at 5 entries`, and the token round-trips in
`test_delete` / `test_history_apply`.

**D13 — `wp_history_get` ignored upstream's `id` argument and carried a dead
`_via` flag (draft:173).** Easy's tools take `id`; the draft required
`revision_id` and passed `array( '_via' => ... )` into the helper, which nothing
read. Fixed: `revision_id` with `id` as an accepted alias (conflicting values
refused), `_via` gone, and unknown arguments refused by name. Asserted by
`args: id alone is accepted as the upstream alias` and
`args: revision_id and id that disagree are refused`.

**D14 — `wp_history_list` read snapshot keys it never checked and returned no
revisions metadata (draft:142-166).** `$undo['taken_at']` / `$undo['revision_id']`
were read without `isset()`, no paging, no totals, no `content_length`, and the
whole thing required only `read_post`. Fixed: merged revision + snapshot
timeline, newest first, `limit` 1-200 (default 50), `offset`, `include_snapshots`,
`total`/`total_revisions`, metadata only. Asserted by the `test_history_list`
group.

**D15 — writes reported intent, not state (draft:117, 139).** `restored: true`
and `deleted: true` with nothing else: no read-back, no `changed`, no new
revision id, no remaining count, no undo envelope. Fixed: restore returns
`changed`, `fields_restored`, `new_revision_id`, `state` (read back) and
`undo`; delete returns `remaining`, `undo` and a `note`; apply returns
`fields_applied`, `new_revision_id`, `consumed` and `undo`.

**D16 — no size caps (draft:192-193).** A diff over two 5 MB bodies, or a
snapshot of one, is a memory and latency problem. Fixed: 512 KB per diff side
(413 `bt_mcp_too_large`), 40 preview lines per side, 1 MB per snapshot with
`content_stored: false` when exceeded (never a silent truncation). Asserted by
`diff: bodies over the size cap are refused`,
`delete: a body over the snapshot cap is reported as not stored`,
`delete: an oversize body is not truncated into the snapshot`.

**D17 — the header named a glob, not files (draft:5-9).** S8 cannot verify
`includes/tools/revisions/*`, and a reviewer cannot check a claim about a
directory. Fixed: every borrowed path is named, each file has its own header, and
the split files cross-reference each other.

## 3. What changed

| Area | Before | After |
|---|---|---|
| Files | 1 (211 lines) | 3: `-revisions.php` (612), `-revisions-snapshots.php` (354), `-revisions-history.php` (593) — PORT-PLAN §3 split rule, no file over 800 |
| Registry | 8 rows → revisions file | 4 revision rows → `-revisions.php`; 4 history rows → `-revisions-history.php`; handler_map still 151 |
| Catalog | `'Get revision.'`, `'History apply.'` … | 8 descriptions rewritten with args, refusals, danger and the `undo` contract |
| Caps / dangerous | `edit_posts` ×4, `read` ×4 (history), none dangerous | unchanged — no plan-level number was touched |
| Wire | 3 abilities | untouched (`class-bt-mcp-server.php` has no diff) |
| Snapshot | one overwritten option, no token | per-post ring of 5, token + 72h TTL + owner + consume/discard, autoload off, fail closed |
| Verifier | scratch-only path, S5 blind to gate helpers | repo path by default (`BT_MCP_PLUGIN` override), B6 files erroring, S5 accepts the two B6 gate helpers |

Load path: a `wp_list_revisions` dispatch loads one handler file plus the
snapshot helper; a `wp_history_*` dispatch loads those two plus the history file.
Nothing loads on a request that does not call a revisions tool.

## 4. The snapshot store, against Royal's `Undo_Store`

| Royal (GPLv2+, `royal-mcp/includes/MCP/Undo_Store.php`) | BT-MCP | Why |
|---|---|---|
| `store()` returns `{token, expires_at, summary, ttl_hours}` | same envelope, merged into the response as `undo` | the caller can undo without a second lookup |
| 32-hex token from `random_bytes(16)` | same | stable, unguessable, greppable in an audit trail |
| `DEFAULT_TTL` 72h, `expires_at` epoch inside / ISO 8601 on the wire | same (`BT_MCP_REVISIONS_SNAPSHOT_TTL`, `gmdate('c')`) | matches the fleet convention |
| owner binding with an opaque `null` on mismatch | same, including "malformed/unknown/expired/undone/foreign" all returning null | no oracle for other users' rows |
| `consume()` marks `undone_at`/`undone_by`, replay refused | same, used when a token is applied | an undo cannot be replayed |
| one option row per token, autoload `no`, LIKE scan to list | **one row per post** (`bt_mcp_undo_post_<id>`), bounded ring of 5, autoload `no`, no scan | listing is one `get_option`; rows cannot grow with every restore on a site with no cron |
| `gzcompress` + `base64` envelope to keep binary out of `wp_options` | plain array | WordPress serialises arrays; there is no binary payload to hide |
| daily cron sweep (`cleanup_expired`) | lazy prune on read/list | no cron registration in this batch; correctness does not depend on the sweep |
| snapshot is taken by each destructive callsite | `store()` is called by restore and delete (and by apply, before it overwrites) | one implementation, three consumers |

The 72h window is the whole recovery story: after it, an undone restore or a
deleted revision is gone. That is a deliberate bound, not an oversight — see
NEEDS-DECISION N-25.

## 5. Two-gate checklist (PORT-PLAN §4)

| # | Requirement | Status |
|---|---|---|
| 1 | Catalog row correct, handler_map row, exact function name | ✔ 8/8; S1 passes; no cap or dangerous change |
| 2 | First statement `check_call('<own tool>')` with early return | ✔ 8/8; asserted once-per-dispatch, which the draft failed |
| 3 | Gate-1 narrowest sensible | ✔ unchanged (`edit_posts` ×4, `read` ×4) — changing a cap needs Brad; the `read` rows are narrowed by gate 2 instead |
| 4 | Gate-2 on every object id from args | ✔ revision → `edit_post(parent)`; delete → `delete_post(parent)`; `post_id` cross-checked when sent |
| 5 | Parent/related checks | ✔ attachment/orphan/revision parents refused; `edit_post` re-asserted immediately before the restore write |
| 6 | Escalation fields refused | n/a — no author/role/publish argument in this domain |
| 7 | Protected data refused | ✔ snapshot rows are owner-scoped; no `wp_user_roles`, no secrets; list returns metadata only |
| 8 | Dangerous tools: flag in catalog only, no second audit | ✔ none dangerous; the dispatcher still audits the single call |
| 9 | Input validated; size caps named | ✔ arg allowlist per tool; 512 KB diff, 1 MB snapshot, 100/page, 200/history, 5 snapshots |
| 10 | Read-back on success, `WP_Error` + status on failure, no warnings on optional args | ✔ `changed`/`state`/`new_revision_id`/`remaining`; every optional arg is `isset`-guarded |
| 11 | Loading the file has no side effects | ✔ no hooks, no routes, no options at load |
| 12 | `Borrow:` accurate, license header | ✔ 9 distinct borrowed files named exactly across the three headers (4 Easy revision tools, 4 Easy history tools, Royal's `Undo_Store.php`); every path resolves under `upstream/` (S8) |

## 6. Verification (pasted)

`B6-static.out` (extended `verify_scaffold.py`, run against the repo tree):

```
catalog rows: 151
handler_map rows: 151
S1 ok
S2 ok
dangerous rows: 17
ERRORS: 0
```

`B6-phpwasm.out` (real PHP 8.3 under php-wasm; 43 plugin files token-parsed, then
the handlers executed against `revisions-stubs.php`):

```
php syntax: 43 files, 0 failures
revisions functional: passes=178 fails=0
GROUP test_args passes=22 fails=0
GROUP test_gates passes=20 fails=0
GROUP test_list passes=18 fails=0
GROUP test_get passes=12 fails=0
GROUP test_restore passes=36 fails=0
GROUP test_delete passes=16 fails=0
GROUP test_history_list passes=14 fails=0
GROUP test_history_diff passes=21 fails=0
GROUP test_history_apply passes=19 fails=0
```

`B6-draft-probe.out` (the pre-B6 draft run through the same stubs — the evidence
behind D1, D2, D5, D6, D7, D12):

```
PROBE restore_on_WP_Error = {"restored":true,"post_id":42,"revision_id":701}
PROBE restore_on_WP_Error_post_body = Live body
PROBE get_without_edit_post = returned 7 bytes of body
PROBE list_without_edit_post = returned 3 revisions
PROBE delete_without_delete_post = deleted:yes
PROBE history_get_gate_calls = ["wp_history_get","wp_get_revision"]
PROBE history_apply_gate_calls = ["wp_history_apply","wp_restore_revision"]
PROBE diff_threw = Error: Call to undefined function wp_text_diff()
PROBE snapshot_option_names = ["bt_mcp_undo_42"]
PROBE snapshot_has_token = false
PROBE snapshot_has_expiry = false
PROBE snapshot_autoload = false
PROBE second_restore_overwrites_snapshot = true
```

What the wasm suite covers, per group: argument refusals and clamps (22), one
gate call per dispatch + gate-1 denial + dangerous-set emptiness (20), paging and
ordering (18), body/length/previous-revision reads (12), snapshot-before-restore,
fail-closed, WP_Error/false handling, ring cap, attachment/orphan refusal (36),
`delete_post` requirement, recovery of the deleted body, oversize body, delete
failure (16), merged timeline, owner scoping, pruning, paging (14), field diff
semantics, live comparison, cross-post 400, size cap (21), revision apply, token
undo, consumption, binding, identical state, write failure, incomplete snapshot
(19).

## 7. What staging must prove for B6 (PORT-PLAN §6.2)

Staging clone, vendor plugins deactivated, 3-tool wire intact. In order:

1. **Plain lifecycle.** On a post with ≥3 revisions: `wp_list_revisions`
   (`total`/`total_pages`/`latest_revision_id`), `wp_get_revision`
   (body + `previous_revision_id`), `wp_restore_revision`, then the public page
   and wp-admin edit screen show the restored title/body/excerpt. Record
   `changed`, `fields_restored`, `new_revision_id`.
2. **Core's error shape.** Force a restore failure (a revision whose post is
   trashed mid-flight, or a `wp_update_post` filter returning a `WP_Error`) and
   confirm the tool returns `bt_mcp_restore_failed`, not `restored: true`. This is
   D5; the harness models it, staging has to confirm core's actual return type on
   this WP version.
3. **Snapshot-before-restore exists.** Immediately before/after a restore, query
   `wp_options` for `bt_mcp_undo_post_<id>`: `autoload = no`, one entry, correct
   `state.content` (the pre-restore body), `user_id` = the caller, `expires_at` =
   +72h. Then `wp_history_list` shows it and `wp_history_get` with the token
   returns that body.
4. **Undo.** `wp_history_apply` with the token restores the pre-restore body, the
   token is consumed (a second apply is 404), and a new snapshot exists for the
   undo itself. Then undo the undo.
5. **Refusals.** A user who can read the post but not edit it: gate 2 returns 403
   and **no** snapshot row is created. A user without `delete_posts`: delete is
   403 while the revision survives. A subscriber on `wp_history_list` /
   `wp_history_diff` passes gate 1 (`read`) and is stopped by gate 2 — record both
   codes, because the catalog cap is `read` for those two.
6. **Delete and recovery.** An editor with `delete_post` deletes a revision:
   the row disappears, `remaining` drops by one, the `note` is present, and the
   deleted body is readable through `wp_history_get` + token. Compare with core's
   REST route (`DELETE /wp/v2/posts/<id>/revisions/<rev>`), which must refuse the
   same delete — that is the documented bypass in N-24.
7. **Diff.** A real multi-line block edit: `removed`/`added` previews match the
   edit, `changed_fields` is right, a diff against live reflects the current
   editor state, and a >512 KB body returns 413 rather than timing out.
8. **Revision limits.** With `WP_POST_REVISIONS = 3`, list/total reflect pruning;
   a post type with revisions disabled returns an empty list, not an error; a
   trashed post's revisions are still listable with `edit_post`.
9. **Attachment observation.** `wp_get_revision` on an image revision must be a
   409. If this WP version does not create attachment revisions, record that
   observation instead — the guard stays either way.
10. **Health.** No PHP notice/warning in `wp-content/debug.log` across the suite;
    the option row is pruned after a read past its TTL; a 1 MB+ post yields
    `content_stored: false` rather than an oversized option row.
11. **Audit + surface.** One audit row per call with ok/denied/error and an
    argument hash (never a body); `search-tools` still returns 151 (134 visible,
    17 dangerous); `get-tool-info` shows `ported: true` for all 8.

## 8. Not done, deliberately

- **No change-log subsystem** (Easy `includes/history/*`: recorder, DB
  interceptor, redactor, schema, rebuild planner). D-6 says thin wrappers; the
  `wp_history_*` tools are a revision timeline plus snapshots. See N-23.
- **No new tool** for "undo"; the undo is `wp_history_apply` with a token (and,
  for a restore, restoring the newest revision). Adding a tool is stop condition
  4.
- **No `id_a`/`id_b` addresses.** Easy's entry ids do not exist here; a diff takes
  revision ids. Cross-object filters (`object_type`, `tool_name`, `wp_user_id`,
  `auth_source`, `since`/`until`) are refused by name.
- **No IP, no user-agent, no auth-source metadata** in history output (P-8/N-6).
- **No cron** for snapshot cleanup; expiry is lazy. See N-25.
- **No `wp_text_diff` HTML.** See N-26.
- **No attachment-revision editing**; that belongs to the media tools.
