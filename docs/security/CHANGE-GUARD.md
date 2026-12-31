# Change guard and update rollback limits

Second Shift checks a few pages of the site around plugin and theme updates and
around other checked changes. It keeps a temporary copy of the changed files and
an open-change marker, so a broken change can be put back even when the request
that started it dies.

## What it covers

- Pages checked: home, `wp-login.php`, `admin-ajax.php` and one published post.
- A server error, WordPress's critical-error page, a page that worked before and
  now stops responding, or a home page that had content and is now empty counts
  as broken.
- Update files are copied to a randomly named folder inside `wp-content` with an
  `index.php` and a deny rule. The copy is removed after a successful check. On
  a web server that ignores `.htaccess`, the random folder name and `index.php`
  are the only protection while the copy exists.
- Every other change that can break the site is checked the same way: turning a
  plugin on or off (including inside an install), switching a theme, toggling a
  Blocksy extension, saving a block template, global styles, Additional CSS,
  theme mods, permalinks and site settings, and another plugin's `settings` or
  `code` action. A change that breaks the site is put back or switched off, the
  tool returns `bt_mcp_change_reverted` (409), and the audit row is listed at
  the top of the morning email.
- For a permalink change, the first published post's new URL must also not
  return 404 or 410.
- Another plugin's `settings` or `code` action has no saved before-state, so the
  owning plugin is switched off instead. Ownership is proven from the file that
  declares the ability's execute callback. A WPCode snippet is switched off
  through WPCode's own status ability. If ownership cannot be proven, nothing is
  switched off and the result says so. If the site still fails after the plugin
  is switched off, the plugin is put back on and the result says so.
- An already broken site can still be repaired: turning a plugin or snippet
  off, switching a theme and undo still run. Other checked changes refuse.
- An open-change marker (`bt_mcp_open_change`) records what changed, how to undo
  it and when it started. The next request cleans it up only when nobody holds
  the change lock.
- When that cleanup changes which plugins are active, the current page is
  reloaded once so WordPress loads the corrected plugin list. WP-CLI requests
  and non-GET requests skip the reload; the change is saved and the next request
  loads cleanly.
- After cleanup, the checked pages are fetched once more. The audit row says
  whether the site recovered or still fails, so the morning email puts a
  still-broken site at the top.
- A snippet that breaks the site is switched off again, then the site is
  checked once more. The result says plainly if the site still fails.

## Limits

- Must-use plugins, and network-wide plugins on multisite, load before ordinary
  plugins. Second Shift does not change or recover those, and refuses to update
  or deactivate a network-active plugin over MCP.
- Second Shift and the MCP Adapter are never updated or switched off through
  MCP.
- Putting files back or switching a plugin off does not undo database changes a
  plugin made while it ran or updated. Restore a backup snapshot to cover those
  changes; if a backup exists, name it.
- A crash on one specific wp-admin screen may not be caught by the page check.
- The site check catches errors, not looks. A page that loads but looks wrong
  needs a person or a screenshot.
- It catches what breaks right away. A plugin that fails an hour later is not
  tied to the change that caused it.
- Ordinary post and page edits are not checked; they have an undo.
- When the site cannot fetch itself, the change stays and reports
  `health: unknown`; the morning email lists it at the top of the rolled-back
  section.
