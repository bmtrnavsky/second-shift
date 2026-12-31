# Connect a client to Second Shift MCP

One screen, copy-paste. Total time: about five minutes.

If any prerequisite below is missing, the Second Shift MCP settings screen shows a red
notice naming the missing piece — that notice and this guide are the same list.

---

## 1. Prerequisites (check these first)

| # | Requirement | How to check |
|---|---|---|
| 1 | WordPress 6.9 or newer (Abilities API) | Dashboard > Updates |
| 2 | **MCP Adapter** plugin installed and active, folder `mcp-adapter/` (`WordPress/mcp-adapter`) | Plugins screen. Second Shift declares `Requires Plugins: mcp-adapter`, so WordPress checks it before activation; without it the endpoint 404s. |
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

Settings > **Second Shift** > **Advanced**:

- **Allowed accounts**: the WordPress accounts the Application Passwords belong
  to. The transport gate fails closed when the list is empty. Each account can
  accept any of its passwords or one pinned Application Password id, and can
  carry an optional read-only or content-only limit; with no limit the account's
  WordPress role is the limit.
- **Designated admin user**: the one account allowed to run dangerous tools.
- **Application Password id** (optional, recommended): pins one account to one
  credential. WordPress does not show this id on the Profile screen. Get it with
  WP-CLI: `wp user application-password list USERNAME --fields=uuid,name`.

Save. The **Connection check** on Overview should show that the MCP Adapter is
active, that the connection address is registered, that at least one account is
allowed to connect, and that WordPress has the Abilities API. It cannot confirm
that your host passes the Authorization header, or that an allowed account has
an Application Password, until you connect once.

## 5. Client configurations

### Claude Code (CLI)

```bash
claude mcp add --transport http second-shift \
  https://YOUR-SITE/wp-json/bt-mcp/mcp \
  --header "Authorization: Basic <BASE64>"
```

Verify with `/mcp` inside a session: three tools appear —
`bt-mcp-search-tools`, `bt-mcp-get-tool-info`, `bt-mcp-execute-tool`. The
179-tool catalog is behind `bt-mcp-execute-tool`, it is never dumped on connect.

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
header, and Second Shift MCP deliberately has no OAuth server. Do not spend time on a config that cannot work.

If you need a ChatGPT-shaped workflow, use Cursor or Claude Code, which both
accept a static header.

## 6. Verify without a client

First open a session. `-i` prints the response headers:

```bash
curl -sS -i -X POST https://YOUR-SITE/wp-json/bt-mcp/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'Authorization: Basic <BASE64>' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"1.0"}}}'
```

Copy the `Mcp-Session-Id` header from the reply, then list the tools:

```bash
curl -sS -X POST https://YOUR-SITE/wp-json/bt-mcp/mcp \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -H 'Authorization: Basic <BASE64>' \
  -H 'MCP-Protocol-Version: 2025-11-25' \
  -H 'Mcp-Session-Id: <SESSION-ID>' \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}'
```

Expected: a JSON-RPC result listing exactly three tools. A `Missing
Mcp-Session-Id header` error means the first step was skipped.

A `401` means WordPress did not authenticate an Application Password for this
request: the header or password is wrong, or the request used a cookie or OAuth
session instead of Basic auth. The error code says which. A `403` with a JSON
error code means the request authenticated, but an allowed-account or
credential rule refused it — read the code:

| Error code | Meaning | Fix |
|---|---|---|
| `bt_mcp_not_logged_in` | WordPress did not sign a user in: the Authorization header did not reach PHP, or the username/password was rejected | Check the header and password first; if both are right your host strips the header; see [HOST-BATTERY.md](../security/HOST-BATTERY.md) |
| `bt_mcp_app_password_required` | Cookie/OAuth session, not an Application Password | Use Basic auth with an Application Password |
| `bt_mcp_no_connecting_user` | No account is allowed to connect | Add one under Settings > Second Shift > Advanced |
| `bt_mcp_wrong_user` | This WordPress account is not on the allowed list | Use an allowed account's Application Password, or add the account under Advanced |
| `bt_mcp_wrong_credential` | The account is limited to one specific Application Password | Use that password, or clear the credential limit under Advanced |
| `bt_mcp_scope_denied` | The credential is scoped below this tool | Use the credential whose scope covers it; see SCOPED-CREDENTIALS.md |

## 7. After it connects

- `bt-mcp-search-tools` to find a tool, `bt-mcp-get-tool-info` to read its
  arguments, `bt-mcp-execute-tool` to run it.
- Calls that need the owner wait for approval depending on the mode
  (Settings > Second Shift > Overview lists what Smart asks about). In
  Smart and YOLO an approval hold returns `bt_mcp_approval_pending` (202); in
  Safe it returns `bt_mcp_approval_required` (409). Neither is an error, it is
  the gate. The owner approves or declines on the **Approvals** tab.
- Every call lands in the audit log (Settings > Second Shift > **Advanced**,
  Recent activity log; **Activity** shows what ran and what can be undone).
