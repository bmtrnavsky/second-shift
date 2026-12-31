# B4 audit — media domain (10 tools)

Date: 2026-10-20. Scope: `plugin/includes/tools/class-bt-mcp-handlers-media*.php`,
the 10 `media` catalog rows, the 10 `handler_map` rows, `verify_scaffold.py`
(B4 added to the erroring set), and the phpwasm harness.

Status: **static-clean and wasm-verified (171 assertions, 0 failures), not
staging-proven.** PORT-PLAN §6.1 S11 still applies: there is no PHP on this host,
so the wasm run is real PHP execution against stubs, never a WordPress run. §6.2
B4 is the gate that closes this batch.

---

## 1. What the batch started from

One 377-line file, `class-bt-mcp-handlers-media.php`, ten handlers, no shared
helpers, no docblocks per handler, a header that said "Borrow: Easy MCP AI
includes/tools/media/*" (a glob, which S8 cannot check and a reviewer cannot
audit), and the placeholder catalog descriptions from the scaffold draft
("Count media.", "Upload media from url."). Nothing in the file was wired to the
borrow sources it named, and `wp_upload_media_from_url` did no host or address
validation before its first outbound request.

## 2. Defects found and fixed

Ordered by severity. "Draft" line numbers refer to the pre-B4 file (the same
content is preserved at `audit-backup/media-draft-B4.php`).

### Security

**D1 — SSRF: `wp_upload_media_from_url` validated nothing but the scheme.**
Draft:104-115 did `esc_url_raw(..., array('http','https'))` and then went
straight to `wp_remote_head()` and `download_url()`. `esc_url_raw` is a string
sanitizer, not an address check: `https://127.0.0.1/`, `https://10.x/`,
`https://169.254.169.254/latest/meta-data/` (cloud metadata),
`https://[::1]/`, `http://100.64.x/` and `https://internal-host/` were all
fetchable from the server, and the HEAD request alone is enough to probe an
internal network. Fixed: `bt_mcp_media_validate_url()` refuses non-https
(`bt_mcp_insecure_url`, with a `bt_mcp_media_allow_http_url` opt-in), userinfo,
any port other than 80/443, `localhost`/`.local`/`.internal`/`.home.arpa` names,
and every address that is not public. Public means: PHP's
`FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` **plus** an explicit CIDR denylist
(`bt_mcp_media_blocked_ranges()`) covering the ranges PHP misses —
100.64.0.0/10 (CGNAT, the one that matters behind a hosting proxy), 0.0.0.0/8,
198.18.0.0/15, 192.0.0.0/24, 192.88.99.0/24, the documentation ranges, 224/4,
240/4, `::/128`, `::1`, `64:ff9b::/96`, `100::/64`, `2001:db8::/32`, `fc00::/7`,
`fe80::/10`, `ff00::/8`, and `::ffff:0:0/96` — with IPv4-mapped IPv6 unmapped
before the test, because `filter_var('::ffff:127.0.0.1')` sees a valid IPv6
address and the private-range flag does not fire. A hostname is resolved
(A + AAAA, `gethostbynamel` fallback) and **every** answer must be public;
resolution failure is a refusal (`bt_mcp_unresolvable_host` /
`bt_mcp_dns_unavailable`), never a skip. `wp_http_validate_url()` runs last as a
belt-and-braces check.

**D2 — SSRF: redirects were followed unvalidated.** Both `wp_remote_head()` and
`download_url()` follow up to five redirects inside the HTTP layer, so a public
URL answering `302 Location: http://127.0.0.1/secret` reached loopback after a
clean first-hop check. Fixed: this code follows redirects itself with
`'redirection' => 0`, and every hop goes through `bt_mcp_media_redirect_next()`,
which resolves the Location against the current URL and re-runs the full
`bt_mcp_media_validate_url()`. A refusal is reported as
"Redirect target refused: …" with the original code, the chain is capped at
`BT_MCP_MEDIA_HTTP_MAX_REDIRECTS` (3), and the final `source_url` and redirect
count are reported so a caller can see where it landed. Asserted by tests
`from_url: redirect to 127.0.0.1 refused`, `…no request was made to the private
redirect target`, `…one redirect followed`, `…redirect loop capped`.

**D3 — the size cap could be raised by the caller.** Draft:108
`max( 1024, absint( $args['max_bytes'] ) )` had no ceiling, so anyone with
`upload_files` could ask for a 4 GB download. Fixed:
`bt_mcp_media_max_bytes()` returns `min( caller, wp_max_upload_size() )` — the
caller can lower the site limit, never raise it. Asserted by `from_url: max_bytes
cannot exceed the site limit` (declared 5000 bytes against a 4096-byte site
limit, caller asked for 500000 → `bt_mcp_declared_oversize`).

**D4 — base64 payloads were decoded before their size was checked.** Draft:52-59
ran `base64_decode()` on the whole string and only then compared `strlen()`. A
200 MB `content_base64` allocates 150 MB before the refusal, which is a
memory-exhaustion primitive on any PHP-FPM pool. Fixed: whitespace is stripped,
the encoded length is compared against `ceil( limit * 4 / 3 ) + 4` *before*
decoding (`bt_mcp_declared_oversize`, 413), and the decoded length is no longer
the first gate. Asserted by `base64: oversize refused before decode`.

**D5 — `file_put_contents()` in a handler (PORT-PLAN §6.1 S4).** Draft:64 wrote
the decoded bytes with `file_put_contents()`, which the verifier forbids in
handler files — correctly, because it is the "write anywhere" primitive. Fixed:
`bt_mcp_media_write_temp()` streams the bytes through `fopen`/`fwrite` on the
path `wp_tempnam()` returned (never a caller-supplied path) and returns false if
the byte count does not match. The static check now passes with no allowlist
entry, so the rule stays absolute.

**D6 — executable extensions were only refused if the MIME table happened to
refuse them.** Draft relied on `wp_check_filetype_and_ext()` alone; a site (or
another plugin) that widens `upload_mimes` widens this tool with it. Fixed:
`bt_mcp_media_checked_file()` refuses a denylist of executable/interpreter
extensions by name first (php, php2..php8, phtml, pht, phar, phps, cgi, pl, py,
rb, sh, bash, exe, com, bat, cmd, htaccess, html, htm, shtml, js, mjs, svgz),
then runs `wp_check_filetype()` / `wp_check_filetype_and_ext()` with an explicit
`get_allowed_mime_types()` argument. A name with no usable extension is renamed
from the bytes when the bytes are an image (`wp_get_image_mime()`), which is what
makes a query-string CDN URL work instead of failing on `.bin`. Asserted by
`from_url: .php filename refused`, `from_url: php bytes named .png refused`,
`base64: .php filename refused`.

**D7 — featured image: no object check on the attachment, and no upload cap on
the import path.** Draft:153-190 checked `edit_post` on the post and then
accepted any `media_id` (including an attachment the caller cannot read) and any
`image_url`, importing it through the SSRF-unguarded handler while gate 1 for
this tool is only `edit_posts`. Fixed: `read_post` on the attachment,
`edit_post` on the attachment when `alt_text` is written, `upload_files`
required for the `image_url` branch, `post_type_supports( …, 'thumbnail' )`
checked before anything is imported, attachments refused as targets, and
`media_id` + `image_url` together refused as `bt_mcp_conflicting_args` instead of
letting `media_id` win silently (Royal's precedence rule, which hides a mistake).

### Correctness

**D8 — the extra `wp_unslash()` ate backslashes.** Every write path did
`sanitize_text_field( wp_unslash( $args['x'] ) )`. MCP arguments arrive
JSON-decoded, so they are already unslashed; a caption containing `C:\temp` was
stored as `C:temp`. Fixed: sanitize, then `wp_slash()` exactly once before
`wp_update_post()`/`update_post_meta()` (the B3 rule). Asserted by `update:
backslashes and quotes survive`.

**D9 — `wp_edit_media_image` ignored every editor return value.** Draft:331-343
called `$editor->rotate()/flip()/resize()` and discarded the results, then saved.
A failed operation still overwrote the original file with an unchanged or
half-applied image. Fixed: every call's return value is checked
(`bt_mcp_edit_failed`, 500), and `save()` is only reached on success. Asserted by
`edit: a failed editor op is reported, not saved` and `…save() not reached`.

**D10 — `flip` semantics were wrong.** Draft:334 passed
`flip( $horizontal, ! isset($vertical) || ! empty($vertical) )`, so
`{horizontal:true}` flipped **both** axes. A flip with neither axis set was a
silent no-op that still rewrote the file. Fixed: explicit booleans, and
neither-axis refused as `bt_mcp_no_op`. Asserted by `edit: horizontal-only flip
passes one axis`, `edit: flip with no axis refused`.

**D11 — no bounds on resize, crop or rotate.** `resize` accepted any dimension
(the image library allocates the canvas), `angle` accepted any float, and there
was no crop operation at all. Fixed: `BT_MCP_MEDIA_MAX_DIMENSION` (8000) cap,
rotate restricted to 90/180/270 (a full turn is a no-op), and `crop` added with
bounds validated against the live image size and the size named in the refusal.
Asserted by `edit: resize over the cap refused 413`, `edit: out-of-bounds crop
refused`, `…refusal names the current size`, `edit: 45 degrees refused`.

**D12 — `wp_delete_media` claimed `deleted` for a trash.** Draft:303-307 called
`wp_delete_attachment( $id, ! empty( $args['force'] ) )` and returned
`array('deleted' => true)` either way. Fixed: the post is re-read after the call
and the result reports `trashed` vs `deleted` truthfully, plus `featured_on`
(posts the caller can edit that used the attachment as a featured image) and
`featured_on_other_posts`, so the caller sees the collateral. Asserted by
`delete: trash reported as trashed, not deleted`, `delete: force reports
deleted`, `delete: featured_on lists the post`.

**D13 — `wp_regenerate_media_sizes` swallowed everything.** Draft:362-375 pushed
bare IDs into `failed`, silently truncated at 50 (`array_slice`), included `0`
for non-numeric input, and did not skip trashed attachments. Fixed:
`BT_MCP_MEDIA_MAX_IDS` (50) with an explicit `bt_mcp_batch_too_large` (413)
instead of silent truncation, a reason per failure (`not_found`, `trashed`,
`forbidden`, `not_image`, `missing_file`, `no_metadata`), non-numeric input
dropped before the batch, and `edit_post` checked per ID. Asserted by `regen:`
group.

**D14 — reads returned unshaped data and leaked counting.** Draft
`wp_get_media` returned raw `wp_get_attachment_metadata()` with no dimensions or
size map; `wp_count_media` returned the raw `wp_count_attachments()` object with
no total; `wp_list_media` had no `total_pages`, no author/parent/include/date
filters and a magic `100`. Fixed: one `bt_mcp_media_shape()` read-back, a
normalised `sizes` map on get, `total`/`trashed`/`by_type` on count, and the
B2-style allowlisted filter set with `BT_MCP_MEDIA_MAX_PAGE` on list. Asserted by
the `reads:` group (31 assertions).

**D15 — trashed attachments were editable.** Nothing checked
`post_status === 'trash'`, so metadata, alt text and image edits landed on
trashed rows. Fixed: `bt_mcp_media_attachment()` refuses with
`bt_mcp_attachment_trashed` (409); regenerate reports `trashed` per ID. Asserted
by `get: trashed attachment refused`, `regen: trashed attachment skipped`.

**D16 — return contract violations.** Draft returned raw core `WP_Error`s
(`download_url()` errors, `media_handle_sideload()` errors, `$editor->save()`
errors) whose codes are not `bt_mcp_*`, and `wp_upload_media_from_url` returned
`wp_remote_head()` failure silently (a HEAD-blocking CDN made the declared-size
check a no-op with no signal). Fixed: every failure is a `bt_mcp_*` code with a
`status`, core messages are quoted inside it, and a HEAD that cannot be performed
is reported as `probed => false` in the result rather than pretending. Temporary
files are removed on every failure path (`wp_delete_file()` before each return).

**D17 — argument typos were silently ignored.** `mime_types`, `permanent`,
`convert_to`, `if_exists` and friends were dropped on the floor: a caller asking
for `mime_types: image/png` got the whole library. Fixed: every handler refuses
unknown argument names with the accepted list (B2/B3 pattern,
`bt_mcp_unsupported_arg`). This is also how the unported Royal/Easy options are
refused *by name* instead of being invisible — see NEEDS-DECISION N-13/N-16.

### Load order (found by inspection after the first split)

**D18 — `wp_set_featured_image` could call an unloaded function.** The upload
split put `wp_set_featured_image` (which delegates the `image_url` branch to
`bt_mcp_handle_wp_upload_media_from_url()`) in `-media-upload.php` while that
handler lived in `-media-remote.php`: dispatching only the featured tool would
have been a fatal `Call to undefined function`. Fixed: the file gates moved into
`class-bt-mcp-handlers-media.php` so the remote file no longer depends on the
upload file, and the featured handler `require_once`s the remote file inside the
`image_url` branch (the only branch that needs it). Chain is now
`remote → media`, `upload → media`, `read → media`: no cycles, and a dispatch
loads one file plus the helper file.

## 3. Contract changes a client will notice

No client has run against the draft (per the B1-1 precedent), so these are
corrections rather than breaks — but staging must use the new shapes.

1. **File split** (PORT-PLAN §3, >800-line rule): 10 tools are now
   `-media.php` (helpers + 4 write tools, 775 lines), `-media-read.php` (3 read
   tools, 277), `-media-upload.php` (base64 upload + featured image, 276),
   `-media-remote.php` (SSRF gates + from-URL import, 658). Registry rows updated;
   map count unchanged at 151.
2. **http is no longer accepted by default** on `wp_upload_media_from_url`
   (`https` only unless the site adds `bt_mcp_media_allow_http_url`). This
   *narrows* the gate, so it does not need sign-off, but it is a behaviour change.
3. **Unknown arguments are refused**, including Royal's `convert_to`/`max_width`/
   `max_height`/`max_kb`/`if_exists` and Easy's `file` handoff and `operations`
   plural form on `wp_edit_media_image`.
4. **`wp_edit_media_image`** takes a single `operation` and now supports `crop`
   (Easy's operation set) as well as rotate/flip/resize, with a validated
   `x`/`y`/`width`/`height` and a 8000 px cap. It still edits **in place**, as
   PORT-PLAN §2's danger note says — Easy's non-destructive `-edited` copy is a
   different product decision (N-14).
5. **`wp_delete_media`** returns `trashed`/`deleted`/`featured_on` instead of a
   hard-coded `deleted: true`; `force` still needs `delete_post`.
6. **`wp_regenerate_media_sizes`** refuses a batch over 50 with a 413 instead of
   silently processing the first 50, and reports `reasons`.
7. **Ids are accepted as `id` or `media_id`** on get/update/delete/edit
   (defensive alias), and the trashed-attachment refusal is a 409.
8. **`wp_get_media` adds** `slug`, `media_type`, `description`, `modified`,
   `parent`, `author`, `filesize`, `width`, `height` and a normalised `sizes` map.
9. **`wp_count_media` adds** `total`, `trashed`, `by_type`; `wp_list_media` adds
   `total_pages`, `page`, `per_page`, `count`.
10. **Catalog descriptions rewritten** for all 10 media rows (they were "Count
    media." etc.), so `search-tools` output is usable.

## 4. PORT-PLAN §4 two-gate checklist, per tool

| Tool | Gate-1 (catalog) | Gate-2 object checks | Escalation / protected data | Caps | Read-back |
|---|---|---|---|---|---|
| `wp_get_media` | `upload_files` | `read_post` | metadata is the attachment's own; no user/option data | n/a | shaped + `metadata` + `sizes` |
| `wp_list_media` | `upload_files` | `read_post` per row | rows the caller cannot read are filtered | `BT_MCP_MEDIA_MAX_PAGE` 100 | `media`, `total`, `count`, `total_pages` |
| `wp_count_media` | `upload_files` | n/a (aggregate) | counts only | n/a | `total`, `trashed`, `by_type` |
| `wp_update_media` | `upload_files` | `edit_post` | `_wp_attachment_image_alt` is the only meta written (allowlisted); `description` through `wp_kses_post` | sanitize per field | `saved_fields` re-read |
| `wp_delete_media` | `upload_files` | `delete_post`; `edit_post` per collateral post | `featured_on` only names posts the caller can edit | n/a | `trashed`/`deleted`, `featured_on` |
| `wp_edit_media_image` | `upload_files` | `edit_post` | filesystem stays inside uploads; original is overwritten | `BT_MCP_MEDIA_MAX_DIMENSION` 8000; angle allowlist | `applied` + dimensions |
| `wp_regenerate_media_sizes` | `upload_files` | `edit_post` per ID | trashed skipped | `BT_MCP_MEDIA_MAX_IDS` 50 | `regenerated`, `failed`, `reasons` |
| `wp_upload_media` | `upload_files` | `upload_files` + `edit_post` on `post_id` | executable extensions refused; extension + MIME + bytes | `BT_MCP_MEDIA_MAX_*` + site limit | shaped + `bytes`, `saved_fields` |
| `wp_upload_media_from_url` | `upload_files` | `upload_files` + `edit_post` on `post_id` | scheme allowlist, host allowlist filter, CIDR denylist, per-hop redirect validation, MIME/extension gate | site limit; `limit_response_size`; timeout 20s; 3 redirects | shaped + `source_url`, `bytes`, `declared_bytes`, `redirects` |
| `wp_set_featured_image` | `edit_posts` | `edit_post` post **and** `read_post`/`edit_post` attachment; `upload_files` for `image_url` | post must support thumbnails; attachment must be an image | import inherits the from-URL caps | `saved_fields.thumbnail_id` + `thumbnail_matches_requested` |

All ten pass §4 rows 1-12: catalog row + map row + exact function name (S1),
`check_call` with the tool's own name first (S2), narrowest gate-1 per catalog,
object checks on every ID from args, parent checks on the featured image and on
`post_id` uploads, no escalation fields, no arbitrary meta, dangerous flag
untouched (0 dangerous tools in B4 — the batch total stays 14), sanitized input
with named-constant caps, read-back on success and `WP_Error` + status on
failure, no side effects at load (functions/constants only; sibling files loaded
by `require_once` from a handler body), and an accurate `Borrow:` header.

## 5. Attribution

See `ATTRIBUTION.md` (B4 section). Borrowed behaviour, rewritten code: Easy's
`class-upload-media-from-url.php` (the security spine — scheme allowlist,
userinfo refusal, private-address refusal, declared-oversize refusal before
download, streaming byte cap, byte-type rename), `class-upload-media.php` (base64
pre-check, data-URI tolerance), `class-get-media.php`, `class-list-media.php`,
`class-count-media.php`, `class-update-media.php`, `class-delete-media.php`,
`class-edit-media-image.php` (operation vocabulary and refusal wording),
`class-regenerate-media-sizes.php`; Royal's `MCP/Server.php` media cases
(featured-image input paths, `thumbnail_matches_requested`, upload_files on the
import path), `Abilities/Tool_Capabilities.php` (caps), and
`MCP/Support/SafeText.php` (sanitize-then-slash). Nothing is line-level copied;
the address-range logic, the per-hop redirect gate and the argument refusal
layer are BT-MCP's own.

## 6. Verification actually run

Static (`python verify_scaffold.py`, output in `B4-verify.out`):

```
catalog rows: 151        handler_map rows: 151
S1 ok                    S2 ok
dangerous rows: 14       ERRORS: 0
S9 sizes: media.php=775, media-read.php=277, media-upload.php=276, media-remote.php=658
```

`verify_scaffold.py` now lists the four B4 files in `BATCH_FILES`, so any S1-S11
finding in them is an error rather than a note (B1-B3 precedent, PORT-PLAN
B0.1). No media S3/S4/S5/S7/S8/S10 findings.

Real PHP 8.3 via php-wasm (`node media-runner.js`, new harness
`phpwasm/media-harness.php`, output in `B4-phpwasm.out`):

```
php syntax: 34 files, 0 failures
media functional: passes=171 fails=0
GROUP test_url_gate   passes=29 fails=0
GROUP test_from_url   passes=34 fails=0
GROUP test_base64     passes=17 fails=0
GROUP test_featured   passes=17 fails=0
GROUP test_reads      passes=31 fails=0
GROUP test_writes     passes=43 fails=0
```

B3 regression, same runner: `rankmath 61/0`, `yoast 25/0`, `none 5/0`,
`3/3 variants clean` — 91 assertions still green after the registry and catalog
edits.

The harness stubs WordPress (posts, meta, files, caps, query, image editor,
sideload, HTTP with a scripted response queue) and asserts the refusals by error
code *and* by side effect: no GET is issued to a refused redirect target, no
attachment row is created on a refusal, temp files are gone afterwards, and a
silently dropped thumbnail shows up in the read-back. One finding came out of the
harness itself: this sandbox's resolver answers `172.29.1.0` for any hostname
(the host network), which is exactly the "resolver lies" case the address check
exists for — validation refused it as private, and that is now an assertion.

## 7. What staging must prove for B4 (PORT-PLAN §6.2 B4)

The wasm run proves logic against stubs. It cannot prove anything about a real
WordPress, a real HTTP stack, or a real host. Staging clone only, vendor plugins
deactivated, paste real request/response excerpts into
`scratch/bt-mcp/stage-proof/B4.md`.

1. **Base64 upload.** 1×1 PNG as `content_base64` → attachment created, file in
   `wp-content/uploads/YYYY/MM/`, `bytes` matches, `sizes` populated, alt/title/
   caption/description round-trip (include a value with a backslash and a curly
   quote), temp file gone from `get_temp_dir()`.
2. **From URL, happy path.** A real public https image (e.g. an
   `images.unsplash.com` URL that redirects) → attachment stored, `source_url` is
   the final URL, `redirects` ≥ 0 and matches the observed hops, `bytes` equals
   the stored file size. Repeat with a URL whose path has no extension to prove
   the byte-type rename.
3. **Declared oversize.** A URL with a `Content-Length` above
   `wp_max_upload_size()` → 413 `bt_mcp_declared_oversize`, and the server access
   log shows **only the HEAD**, no GET.
4. **Undeclared oversize.** A chunked/no-length URL above the limit → 413
   `bt_mcp_too_large` after download, no attachment, no orphan file in uploads.
5. **`.php` and disguised payloads.** `https://…/shell.php` → 400
   `bt_mcp_bad_mime`; a `.png` URL serving PHP bytes → 400 `bt_mcp_bad_mime`;
   confirm nothing was written to uploads and nothing to `wp_tempnam()`'s dir.
6. **SSRF, first hop.** `http://127.0.0.1/…`, `https://10.0.0.1/…`,
   `https://169.254.169.254/latest/meta-data/`, `https://[::1]/…`,
   `https://<host-that-resolves-to-192.168.x>/…` → 400 `bt_mcp_private_address`;
   `http://…` → `bt_mcp_insecure_url`; `https://…:8080/…` → `bt_mcp_bad_url`.
   Confirm the site's access log (and any WAF log) shows **no** request to those
   addresses.
7. **SSRF, redirect.** A controlled URL on the staging host that answers
   `302 Location: http://127.0.0.1/…` → 400 with "Redirect target refused", and
   no second request in the target's log. This is the assertion the wasm harness
   can only simulate.
8. **Featured image.** Set by `media_id` → `saved_fields.thumbnail_id` matches
   and the post's front end shows it; set by `image_url` → imported and set;
   `media_id: 0` → removed; both inputs → `bt_mcp_conflicting_args`; an
   uneditable post (second-author fixture) → 403; a post type without thumbnails
   → 400.
9. **Delete / regenerate.** Trash → `trashed: true`, post still resolves in the
   trash; force → `deleted: true`, file gone; regenerate one image → `sizes`
   rewritten and the files present; regenerate a 51-id batch → 413.
10. **Image edit.** Rotate 90 and confirm the stored file's dimensions swapped
    and the generated sizes were rebuilt; crop out of bounds → 400 naming the
    size; confirm the original file was overwritten (the batch's accepted risk,
    N-14) before and after checksums.
11. **Gate negatives** (portal level, not handler level): unauthenticated → 401;
    Subscriber/Contributor → 403 gate 1; Author on another author's attachment →
    403 gate 2; dangerous-tool pin unaffected (no B4 tool is dangerous).
12. **Hostinger/LiteSpeed.** The brief's concern: confirm the host does not strip
    or buffer the base64 payload on a ~4 MB upload (limit set in the tool), and
    that the outbound fetch is not blocked by the host's egress firewall (some
    hosts block outbound 443 from PHP; if so, record it and mark
    `wp_upload_media_from_url` **unsupported on this host** rather than claiming
    it works).
13. **Audit rows.** One ok, one denied, one error per tool class appear in
    `wp_bt_mcp_audit` with an argument hash (no cleartext alt text or URL
    credentials).

## 8. Known gaps (tracked, not silently dropped)

- **N-13** outbound HTTP as a product decision (default-public vs default-deny),
  including the DNS-rebinding residual risk.
- **N-14** `wp_edit_media_image` edits in place with no backup (Easy saves a new
  `-edited` attachment instead).
- **N-15** no `if_exists`/`convert_to`/`max_width`/`max_kb` — Royal's
  `Media_Fingerprint` + image-option subsystem, a stop condition 3 borrow.
- **N-16** no client `file` handoff argument (Easy/Royal accept
  `{download_url, file_id}` from clients that support file parameters).
- Stale generated-size files are not deleted when an image is edited or its sizes
  regenerate; WordPress core has the same behaviour, and cleaning them would be a
  separate maintenance tool.
- `wp_list_media`'s `total` counts rows the caller may not read (only `count` is
  filtered). On a single-author site they are identical; on a multi-author site
  the difference is the hidden rows, which is the same behaviour as the WP admin
  list table's paging.
- Gate-1 for the media reads is `upload_files` (per catalog), so a Contributor
  cannot count or list the library. Narrowing gate-1 is a catalog change and
  needs sign-off (PORT-PLAN §5 step 1) — not done here.
