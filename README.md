# Second Shift

[![Tests](https://github.com/bmtrnavsky/second-shift/actions/workflows/tests.yml/badge.svg)](https://github.com/bmtrnavsky/second-shift/actions/workflows/tests.yml)
[![Release](https://img.shields.io/github/v/release/bmtrnavsky/second-shift)](https://github.com/bmtrnavsky/second-shift/releases/latest)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL_v2+-blue.svg)](LICENSE)
[![WordPress 6.9+](https://img.shields.io/badge/WordPress-6.9%2B-21759B.svg)](https://wordpress.org/)
[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777BB4.svg)](https://www.php.net/)

![Second Shift, your site's night crew](docs/social-preview.png)

**Put your AI agent on the night shift.** Second Shift is a free WordPress plugin that lets Claude, Cursor or another MCP client do real work on your site while you do something else. You choose how much it can do alone. Risky actions wait for your OK, and the agent moves on to the next job.

**[Download the plugin](https://github.com/bmtrnavsky/second-shift/releases/latest/download/second-shift.zip)** · [Set it up](#setup) · [Connect your AI client](docs/connect/CONNECT-GUIDE.md)

## What you can hand off

Connect your agent and try something like this:

- "Find the pages with no SEO description and write one for each."
- "Fix the typos in my last five posts and tell me what you changed."
- "Clean up my categories and tags."
- "Update my plugins. If one breaks the site, put it back."

There are **179 tools** behind it, covering posts, pages, blocks, media, menus, comments, themes, plugins, users, Rank Math and Yoast SEO, backups and more. It can also use actions that other plugins offer through the WordPress Abilities API.

## You decide how much it does alone

![The Second Shift settings screen with the Safe, Smart and YOLO modes](docs/images/overview.png)

| Mode | How it works |
|---|---|
| **Safe** | Asks before anything risky and before most design and plugin changes. Good for the first week with a new agent. |
| **Smart** (default) | Gets on with everyday work. Asks about the few things that are hard to undo. |
| **YOLO** | Runs nearly everything overnight. Risky changes need a recent backup, or your word that you made one. You get an email at 7 a.m. with what ran, what waited and what was rolled back. |

Smart mode does not ask about every dangerous tool. It asks about specific things, such as installing or deleting a plugin, permanent deletes, and turning on PHP or JavaScript snippets. The full list is on the settings screen.

Some things wait for you in every mode: moving money, admin accounts, deleting users and Second Shift's own settings. Customer emails wait too. If you trust a specific money or email action, you can clear that one to run by itself.

## When something needs you

![An approval card showing the exact code waiting for a yes](docs/images/approval.png)

The agent doesn't sit there stuck. The action is parked, the agent keeps working, and you approve or decline it with one click when you're back. If a code snippet is waiting, the card shows you the code. If that code changes before you say yes, your approval no longer counts.

## When something goes wrong

- **It checks the site.** Second Shift loads a few key pages before and after risky changes. If a change breaks the site, it puts the change back or shuts it off.
- **You can undo.** Most changes can be undone, and undo records are kept for 30 days.
- **You can see what happened.** Every call is logged, including the ones it refused. The log goes back 90 days.
- **Strangers don't get to give orders.** A comment or form entry can hide instructions meant for your agent. After it reads outside text like that, risky actions wait for you, even in YOLO.

It won't catch everything. The site check finds errors, but a page that loads and looks ugly will pass. Keep real backups.

## Your site stays yours

There is no telemetry, no account to create and no middleman server. Your AI client talks straight to your site and signs in with a WordPress Application Password, which you can revoke at any time. Every tool still follows that user's WordPress role, and you can limit a password to reading or to content only.

## Setup

You need WordPress 6.9 or newer, PHP 7.4 or newer, HTTPS, and the official [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, 0.7.1 or newer. Second Shift declares `Requires Plugins: mcp-adapter`, so WordPress checks for it before activation.

1. Install and activate **MCP Adapter**.
2. Download [`second-shift.zip`](https://github.com/bmtrnavsky/second-shift/releases/latest/download/second-shift.zip), then upload it under **Plugins → Add New → Upload Plugin** and activate it. Your account becomes the allowed account and the designated admin.
3. Create an Application Password under **Users → Profile**.
4. Connect your client to `https://<your-site>/wp-json/bt-mcp/mcp` with your WordPress username and that password.

The [connect guide](docs/connect/CONNECT-GUIDE.md) has copy-and-paste settings for Claude Code, Claude Desktop and Cursor. Hosted ChatGPT connectors are not supported, because they can't send an Application Password.

To let more accounts connect or to change the admin account, go to **Settings → Second Shift → Advanced**. Use **Upload Plugin** with the zip above, not GitHub's "Source code" download, which also holds the tests and docs.

## How it works

That many tools is a lot to hand an AI client at once, so Second Shift shows it three:

- `bt-mcp-search-tools` finds a tool by keyword or domain
- `bt-mcp-get-tool-info` reads one tool's arguments and risk
- `bt-mcp-execute-tool` runs one tool through the permission checks, approval rules and audit log

The agent looks up what it needs when it needs it, so the full list doesn't fill up its context on every connection.

Every tool checks WordPress capabilities for the signed-in user. Dangerous tools (users, plugins, themes, settings, raw REST and cron) also need the designated admin account. Cookies and OAuth tokens are refused.

- Version: **1.1.0** ([changelog](CHANGELOG.md))
- Plugin code: [`plugin/`](plugin/) (folder name `bt-mcp`)

More detail: [prompt injection](docs/security/PROMPT-INJECTION.md) · [change guard and rollback limits](docs/security/CHANGE-GUARD.md) · [limiting a password](docs/security/SCOPED-CREDENTIALS.md) · [proxies and the audit log](docs/security/TRUSTED-PROXIES.md)

## Tests

The tests run the plugin under real PHP 8.3 with WordPress stubbed out, and GitHub runs them on every pull request.

```bash
cd phpwasm
npm ci
npm test
```

See [`phpwasm/README-HARNESS.txt`](phpwasm/README-HARNESS.txt) for single suites and options. One suite needs a local copy of the MCP Adapter and prints `SKIP` without it. Records from the early build batches are in [`docs/audits/`](docs/audits/).

## Get involved

Try it on a staging site and tell me what broke. Questions and ideas go in [Discussions](https://github.com/bmtrnavsky/second-shift/discussions), bugs go in [Issues](https://github.com/bmtrnavsky/second-shift/issues), and security problems go through [private reporting](SECURITY.md). Want to send a change? Start with [CONTRIBUTING.md](CONTRIBUTING.md).

## Built by

I'm [Brad Trnavsky](https://bradtrnavsky.com), an operations leader and solutions architect. I run Second Shift on my own sites. The [project page](https://bradtrnavsky.com/projects/second-shift/) tells the story behind it.

## License and credits

Second Shift is free software under [GPL-2.0-or-later](LICENSE). It builds on GPL work from **Royal MCP** (Copyright © 2025 Royal Plugins), **Easy MCP AI** and the **WordPress MCP Adapter**. [ATTRIBUTION.md](ATTRIBUTION.md) lists what came from where, file by file.
