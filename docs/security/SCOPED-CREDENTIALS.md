# Scoped credentials: one Application Password per preset

WordPress Application Passwords carry no scopes: a password can do everything
its user can do. That is the wrong shape for handing a site to an agency, a
client's assistant, or an AI agent, because one prompt injection inherits the
whole account.

Second Shift MCP adds a ceiling at the plugin layer: bind a seat to a specific
Application Password and every request authenticated with that password is
capped at the seat's scope.

> Scope can only narrow access. It is applied after the capability gates, so a
> read-only credential on an administrator account still cannot write, and a
> content credential cannot reach users, plugins, themes, settings or the site.

## The three scopes

| Preset | Scope | Allowed |
|---|---|---|
| `subscriber` | `read` | Catalog reads only (`writes: false`, `dangerous: false`) |
| `editor`, `author`, `contributor` | `content` | `posts`, `pages`, `media`, `taxonomy`, `comments`, `blocks`, `revisions`, `cpt`, `meta`, `search` |
| `admin` | `full` | No ceiling (the capability gates still apply) |

Everything outside `content` — users, plugins, themes, appearance, site
settings, raw REST, cache, snippets, backups, abilities, audit, SEO — is
refused with `bt_mcp_scope_denied` for a content credential. An unrecognised
scope value fails closed as `read`.

## Setup

1. **Create the password for the client.** Users → Profile → Application
   Passwords → name it after the client. Copy it once.

   ```bash
   # or from WP-CLI; prints the password once
   wp user application-password create editor-user "Cursor" --porcelain
   ```

2. **Find its id (UUID).** WordPress does not show it on the Profile screen.
   With WP-CLI, `wp user application-password list editor-user --fields=uuid,name`
   prints it.

3. **Seat the user at the preset you want.**
   Settings → Second Shift → Advanced → **Which app can do what**: enter the
   user ID, pick a seat, tick **I want to seat this user**, then **Assign seat**.

4. **Bind the password to that seat.** In the same table, paste the UUID into
   the seat's **Password id** box, tick **Are you sure**, then **Bind**. The
   **Can do** column shows the limit, and the **Password** column shows
   `Limited to` with the end of the id.

5. **Connect the client** with that password (see CONNECT-GUIDE.md). Use a
   different password per client, each bound to its own seat.

To remove the ceiling, bind the seat with an empty UUID. To remove access
entirely, revoke the seat or delete the Application Password.

## What the checks enforce

- `BT_MCP_Presets::bind_app_password()` requires `manage_options` **and** the
  are-you-sure confirmation (same rule as every other seat change), and writes
  an audit row either way.
- The UUID must be a canonical UUID **and** belong to the seat's own user, so a
  manager cannot scope a credential that is not theirs to scope.
- One password backs one live seat. Binding a password that already backs
  another seat returns `bt_mcp_uuid_in_use`.
- The lookup considers live (unrevoked) seats only: revoking the seat lifts the
  ceiling immediately, and the password goes back to full access. If you want
  the client cut off entirely, delete the Application Password too.
- The scope is resolved per request from
  `rest_get_authenticated_app_password()`, so there is no session state to
  forge and no cookie path.

## What it does not do

- **No per-tool allowlists.** Scope is coarse (read / content / full), matching
  the free-tier preset model. Custom per-tool grants are not part of v1.
- **No protection against a leaked full credential.** Scope narrows a
  credential; it does not make one safe to publish. Keep the admin seat's
  password in a password manager, not in a client config file that gets
  committed.
- **It does not stop a compromised WordPress account.** A user who can log in
  to wp-admin can reset the password and act directly; scope only governs what
  arrives through MCP.
- **The password pin is per account.** Each allowed account on the Settings
  screen can pin one Application Password id, or accept any of that account's
  passwords. A per-account limit and a per-preset seat limit are both ceilings;
  the tighter one applies.
