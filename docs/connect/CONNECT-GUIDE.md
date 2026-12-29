# Connect a client to Second Shift MCP

One screen, copy-paste. Total time: about five minutes.

If any prerequisite below is missing, the Second Shift MCP settings screen shows a red
notice naming the missing piece — that notice and this guide are the same list.

---

## 1. Prerequisites (check these first)

| # | Requirement | How to check |
|---|---|---|
| 1 | WordPress 6.9 or newer (Abilities API) | Dashboard > Updates |
| 2 | **MCP Adapter** plugin installed and active (`WordPress/mcp-adapter`) | Plugins screen. Without it the endpoint 404s. |
| 3 | HTTPS on the site | The URL starts `https://` |
| 4 | Permalinks not set to **Plain** | Settings > Permalinks |
| 5 | Application Passwords available | Users > Profile: the Application Passwords section is visible |

## 2. Your endpoint

```
https://YOUR-SITE/wp-json/bt-mcp/mcp
```

Transport: **Streamable HTTP**. Authentication: **HTTP Basic** with a
WordPress Application Password. There is no OAuth, no `.well-known` discovery,
and cookie sessions are refused.

## 3. Create one Application Password per client

Users > Profile > **Application Passwords**.

- Name it after the client: `Claude Code`, `Cursor`, `Claude Desktop`.
- Copy the password WordPress shows **once** (24 characters, usually shown in
  groups of four). It cannot be retrieved later.
- Do **not** reuse the same password across clients: revoking one client then
  revokes only that client.

Build the Basic header value. Replace `USERNAME` with the WordPress login and
`APP PASSWORD` with the password exactly as shown (spaces included):

```bash
printf 'USERNAME:APP PASSWORD' | base64
# e.g. output: YnJhZDphYmNkIGVmZ2ggaWprbCBtbm9w
```

You will paste that base64 string as `Authorization: Basic <value>`.

## 4. Pin the identity in WordPress

Settings > **Second Shift MCP**:

- **Allowed accounts**: the WordPress accounts the Application Passwords belong
  to. The transport gate fails closed when the list is empty. Each account can
  accept any of its passwords or one pinned Application Password id, and can
  carry an optional read-only or content-only limit; with no limit the account's
  WordPress role is the limit.
- **Designated admin user**: the one account allowed to run dangerous tools.
- **Application Password id** (optional, recommended): pins one account to one
  credential. Copy it from Users > Profile > Application Passwords; the id is
  the part after the last `|` in the row's identifier.

Save. The preflight table should show `mcp-adapter present`,
`Abilities API present`, `Route /wp-json/bt-mcp/mcp is registered`, and your
pinned user's login.

## 5. Client configurations

### Claude Code (CLI)

```bash
claude mcp add --transport http second-shift \
  https://YOUR-SITE/wp-json/bt-mcp/mcp \
  --header "Authorization: Basic <BASE64>"
```

Verify with `/mcp` inside a session: three tools appear —
`search-tools`, `get-tool-info`, `execute-tool`. The 176-tool catalog is
behind `execute-tool`, it is never dumped on connect.

### Claude Desktop / claude.ai connector

Remote HTTP servers with a static header are configured through a connector:

1. Settings > Connectors > **Add custom connector**.
2. URL: `https://YOUR-SITE/wp-json/bt-mcp/mcp`
3. If the connector form has no header field, run the local bridge instead
   (`npx -y mcp-remote`) and add this to
   `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "second-shift": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "https://YOUR-SITE/wp-json/bt-mcp/mcp",
        "--header",
        "Authorization: Basic ${SECOND_SHIFT_BASIC}"
      ],
      "env": { "SECOND_SHIFT_BASIC": "<BASE64>" }
    }
  }
}
```

Restart Claude Desktop after editing the file.

### Cursor

Project file `.cursor/mcp.json` (or global `~/.cursor/mcp.json`):

```json
{
  "mcpServers": {
    "second-shift": {
      "url": "https://YOUR-SITE/wp-json/bt-mcp/mcp",
      "headers": {
        "Authorization": "Basic <BASE64>"
      }
    }
  }
}
```

Reload the window, then check Settings > Tools & MCP: `second-shift` should be
green with three tools.

### ChatGPT (hosted)

**Not supported today, by design.** ChatGPT custom connectors authenticate with
OAuth or no authentication; they cannot send a fixed `Authorization: Basic`
header, and Second Shift MCP deliberately has no OAuth server (see CONTRACTS.md,
transport decision M-1). Do not spend time on a config that cannot work.

If you need a ChatGPT-shaped workflow, use Cursor or Claude Code, which both
accept a static header.

## 6. Verify without a client

```bash
curl -sS -X POST https://YOUR-SITE/wp-json/bt-mcp/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'Authorization: Basic <BASE64>' \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

Expected: a JSON-RPC result listing exactly three tools.

A `401` means the header or password is wrong. A `403` with a JSON error code
means the credential authenticated but the pin refused it — read the code:

| Error code | Meaning | Fix |
|---|---|---|
| `bt_mcp_not_logged_in` | No Authorization header reached PHP | Host strips the header; see HOST-BATTERY.md check H4 |
| `bt_mcp_app_password_required` | Cookie/OAuth session, not an Application Password | Use Basic auth with an Application Password |
| `bt_mcp_no_connecting_user` | No pin set | Settings > Second Shift MCP |
| `bt_mcp_wrong_user` | Password belongs to another user | Use the pinned user's password |
| `bt_mcp_wrong_credential` | UUID pin does not match | Copy the UUID, or clear the UUID pin |
| `bt_mcp_scope_denied` | The credential is scoped below this tool | Use the credential whose scope covers it; see SCOPED-CREDENTIALS.md |

## 7. After it connects

- `search-tools` to find a tool, `get-tool-info` to read its arguments,
  `execute-tool` to run it.
- Dangerous tools and destructive writes park for approval depending on the
  mode (Settings > Second Shift MCP). Expect a `bt_mcp_approval_required` reply on those;
  it is not an error, it is the gate.
- Every call lands in the audit log (Settings > Second Shift MCP > Audit).
