# Second Shift MCP

[![License: GPL v2+](https://img.shields.io/badge/License-GPL_v2+-blue.svg)](LICENSE)
[![WordPress 6.9+](https://img.shields.io/badge/WordPress-6.9%2B-21759B.svg)](https://wordpress.org/)
[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777BB4.svg)](https://www.php.net/)

![Second Shift](docs/social-preview.png)

A GPL WordPress MCP server. It exposes **179 tools** through **3 wire tools**,
with Application-Password-only authentication, per-call capability checks,
Safe / Smart / YOLO modes, an approval queue, rollback when a change breaks the
site, and an audit log.

- Plugin code: [`plugin/`](plugin/) (slug `bt-mcp`, route `/wp-json/bt-mcp/mcp`)
- Version: **1.1.0**
- License: GPL-2.0-or-later ([LICENSE](LICENSE), [ATTRIBUTION.md](ATTRIBUTION.md))

## What it is

Second Shift connects an AI client to WordPress without handing it 179 tools
at once. The client sees three tools:

- `bt-mcp/search-tools` — find catalog tools by keyword or domain
- `bt-mcp/get-tool-info` — read one tool's arguments and risk
- `bt-mcp/execute-tool` — run one tool, through the capability gates and audit log

Every catalog tool checks WordPress capabilities for the current user. Dangerous
tools (users, plugins, themes, settings, raw REST, cron) also require the pinned
admin user. Smart mode does not ask about every dangerous tool: it runs everyday
work and asks only about specific holds, such as installing or deleting a
plugin, installing a theme, permanent deletes, risky or unreadable snippets, and
other plugins' actions that change something important. Safe asks about more,
and YOLO runs nearly everything except its stop list. Every call writes an audit
row; refused calls are audited too.

It sends no telemetry and makes no OAuth or `/.well-known` claims. Cookies and
OAuth tokens are refused: only Application Passwords are accepted.

## Requirements

- WordPress 6.9 or newer
- PHP 7.4 or newer
- The official WordPress [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/)
  plugin, 0.7.1 or newer (GPL-2.0-or-later), for transport. Second Shift
  declares `Requires Plugins: mcp-adapter`, so WordPress checks that the adapter
  is installed (expected folder `mcp-adapter/`) before Second Shift activates.

## Setup

1. Install and activate the **MCP Adapter** plugin.
2. Copy or zip `plugin/` and install it in WordPress (folder name `bt-mcp`),
   then activate it. The activating user becomes the pinned connecting and
   admin user until you change it.
3. Open **Settings → Second Shift MCP** (stored under `bt-mcp`) → Advanced.
   Add each WordPress account that may connect an agent (user ID, optional
   Application Password id, optional password limit), and set the one admin
   user ID allowed to run dangerous tools (must have `manage_options`).
4. Each allowed person creates their own Application Password (Users → Profile).
5. Connect your MCP client to:

   ```
   https://<your-site>/wp-json/bt-mcp/mcp
   ```

   with HTTP Basic auth: WordPress username plus the Application Password.
6. Choose a mode on the settings page. **Smart** is the default: reads and
   normal edits run, and the specific holds listed under Overview wait for the
   owner's approval. Safe asks about more; YOLO runs nearly everything except
   its stop list and uses its switches to decide what asks first.

## MCP clients

Any MCP client that speaks Streamable HTTP works. Point it at the site URL
above with HTTP Basic auth (WordPress username plus Application Password).
Clients that only speak stdio can use a small bridge that translates stdio
to the plugin endpoint and builds the Basic header in memory from
environment variables, never from command-line arguments.

## Test suite

The `phpwasm/` directory holds the runner, stub, and test files. They run the
plugin under real PHP 8.3 in `@php-wasm` with stubbed WordPress.

```bash
cd phpwasm
npm i @php-wasm/node
bash run-full-suite.sh
```

Run one suite with `node runner.js` (B3 SEO), `node media-runner.js`,
`node appearance-runner.js`, `node b8-runner.js`, `node b9-runner.js`, or any
other `*-runner.js`. The runners default to `../plugin`; set `BT_MCP_PLUGIN`
to test another checkout. `mustfix-runner.js` needs a local copy of the
mcp-adapter source (`BT_MCP_ADAPTER_SITE`); it prints `SKIP` when that is not
set. See `phpwasm/README-HARNESS.txt` for details.

Audit records for each build batch are kept in `B1-AUDIT.md` … `B9-AUDIT.md`
and `FULL-SUITE-VERIFY.md` as proof of what was tested.

## Layout

- `plugin/` — the WordPress plugin source (96 files, 92 PHP files)
- `phpwasm/` — the php-wasm test harness
- `B*-AUDIT.md`, `FULL-SUITE-VERIFY.md` — per-batch audit records
- `ATTRIBUTION.md` — the borrow ledger for every upstream source
- `CHANGELOG.md` — release history

## Built by

Second Shift was built by [Brad Trnavsky](https://bradtrnavsky.com), an operations leader and solutions architect who designs AI systems that hold up in real operations. The [project page on bradtrnavsky.com](https://bradtrnavsky.com/projects/second-shift/) tells the story behind it, including how it evolved and why each design choice was made, and the rest of my open-source work is on the [Projects page](https://bradtrnavsky.com/projects/).

## License and attribution

This program is free software, released under the GNU General Public License,
version 2 or (at your option) any later version (`GPL-2.0-or-later`). See
[LICENSE](LICENSE).

It borrows from and builds on GPL WordPress MCP work:

- **Royal MCP** — WordPress Plugin (Copyright © 2025 Royal Plugins), GPL-2.0-or-later
- **Easy MCP AI** — GPL-2.0-or-later
- **WordPress MCP Adapter** — GPL-2.0-or-later (the transport dependency)

See [ATTRIBUTION.md](ATTRIBUTION.md) for the file-by-file ledger and the
specific files borrowed, rewritten, or used as behaviour references.
