=== Second Shift MCP ===
Contributors: bradtrnavsky
Tags: mcp, ai, model context protocol, ai agent, automation
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.txt

WordPress MCP server: 3 tools on the wire, 179 behind execute. App-password auth, capability gates, audit log.

== Description ==

Second Shift MCP exposes the full 179-tool catalog without dumping 179 tools on every connect. MCP clients see exactly three tools:

* `bt-mcp-search-tools` — find tools by keyword/domain
* `bt-mcp-get-tool-info` — full definition for one tool
* `bt-mcp-execute-tool` — run one tool (capability-gated, audit-logged)

Dangerous tools (user admin, plugin install-activate-update-delete, theme switch-update, settings writes, raw REST writes, cron runs) additionally require the pinned single admin user. No OAuth, no `/.well-known` routes, no token tables.

The three tools live only on Second Shift MCP's own server at `/wp-json/bt-mcp/mcp`. They are not public abilities, so the mcp-adapter default server and other MCP servers on the site (for example Rank Math's OAuth server) do not list or run them. Only Application Password requests are accepted; cookie sessions and OAuth tokens are refused, and Settings → Second Shift can pin one specific Application Password UUID.

Scoped credentials: Settings → Second Shift can bind a seat to one Application Password, capping that credential at the seat's scope — `read` (catalog reads only), `content` (posts, pages, media, taxonomy, comments, blocks, revisions, meta, search) or `full` (no ceiling). Scope is applied on top of the capability gates, so it only ever narrows access; an unbound password keeps full access.

Every tool call writes an audit row. Calls refused at the transport (not logged in, wrong user, no Application Password, wrong credential) are audited too, at most 30 rows per refusal type per 10 minutes.

== Installation ==

1. Requires the official WordPress mcp-adapter plugin (0.7.1+) for transport. The plugin header declares Requires Plugins: mcp-adapter, so WordPress checks it before activation.
2. Upload `bt-mcp`, activate. The activating user becomes the pinned connecting/admin user.
3. Create a dedicated connecting user (or keep your own) and set its ID under Settings → Second Shift, together with the admin user ID (must hold manage_options) and, optionally, the Application Password UUID. Every save, accepted or refused, is audited.
4. Create an Application Password for that user; connect your MCP client to `https://<site>/wp-json/bt-mcp/mcp` with it.

== Frequently Asked Questions ==

= Why only 3 tools visible on connect? =

Lazy loading by design: the catalog (names, descriptions, caps) is a lightweight PHP array used only by search/info; handler files load require_once-on-execute.

= Where is the audit log? =

Settings → Second Shift shows the latest 20 rows; the full `wp_bt_mcp_audit` table retains 90 days.

= What does the snippet check not catch? =

The snippet check reads code; it does not run it. A determined author can hide
behavior from the scan, so it is a strong filter, not a wall. Email sent
through a plugin's own service (not wp_mail()), email queued for a later cron
run, and a snippet that posts to an unknown email service are not held. A
snippet that posts to a known mail service waits while the snippet email
switch is off. If a plugin replaces wp_mail() itself, the settings
screen and YOLO opt-in show a warning because the hold cannot see that mail.

== Privacy ==

Second Shift MCP phones home to nothing. Tool calls run on your own server; the audit
table stores the connecting user ID, tool name, argument hashes (not values),
and the request IP. The IP is `REMOTE_ADDR` by default; `X-Forwarded-For` is
read only when the site declares its proxy hops (see
docs/security/TRUSTED-PROXIES.md). No data leaves your site except what
your own MCP client sends to its AI provider. Media fetched from a URL and
analytics reads travel only between your server and the hosts you
configured.

= What does uninstall remove? =

Deactivating unschedules the plugin's cron events and keeps every record.
Deleting the plugin runs `uninstall.php`: it drops `wp_bt_mcp_audit`,
`wp_bt_mcp_undo`, `wp_bt_mcp_pending` and `wp_bt_mcp_tokens`, deletes every
`bt_mcp_*` option and its stored `bt_mcp_*` database transients, deletes its
named, per-user and transport rate-limit transients through WordPress so
persistent object caches are cleared too, and clears its cron events. Application Passwords are left alone
because they belong to the user account;
revoke the one you created for Second Shift MCP under Users → Profile if you no longer
need it.

== Changelog ==

= 1.1.0 =
Second Shift 1.1.0. Safe / Smart / YOLO decision order with the stop list and
owner Run, Ask or Block choices for other plugins' actions; a hold on outgoing
email and a code scan for snippets; risky actions wait after an agent reads
outside content; PHP and JavaScript snippets wait in Smart, with the code on the
approval card; theme installs from WordPress.org; eight
YOLO switches; overnight YOLO with a backup gate, lock and 7 a.m. email; a site
check that rolls back or shuts off a change that breaks the site; a rebuilt
five-tab settings screen with one-click undo; and more than one connecting
account. The plugin header now declares Requires Plugins: mcp-adapter. See
CHANGELOG.md for details.

= 1.0.2 =
Plugin Check clean (0 errors, 0 warnings): admin form and server-header
reads are sanitized, uninstall globals are prefixed, and every remaining
database and third-party-hook line carries a documented ignore. See CHANGELOG.md.

= 1.0.1 =
WordPress.org Plugin Check fixes: the widget tools read the stored sidebars
option instead of a core-private function, database ignore annotations now
parse, readme tags and Tested up to corrected, and every user-visible name
now reads Second Shift MCP. See CHANGELOG.md.

= 1.0.0 =
First public release. Renamed from BT-MCP to Second Shift MCP. Fixes the
server instructions to advertise the 176-tool catalog. Fixes Rank Math SEO
meta writes (edit_post + rank_math_onpage_general, no protected-meta denial).
See CHANGELOG.md in the repo root for the full history.

= 0.2.3 =
SEO writes on Rank Math now go through Rank Math's own `POST /rankmath/v1/updateMeta` route instead of `update_post_meta()`, which core refused for every role because Rank Math marks its `rank_math_*` keys protected. `wp_update_seo_meta` title, description, focus_keyword, robots and the rest now save and read back. No database change.

= 0.2.2 =
Undo ledger `restore_hint` is now LONGTEXT (schema v5, applied on upgrade), dry runs write no undo row, and an oversized snapshot refusal names its size and cap. See CHANGELOG.md in the repo root for the full history.

= 0.2.1 =
Rank Math schema fixes and the author social updater. See CHANGELOG.md in the repo root for the full history.
