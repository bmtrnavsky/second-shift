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
- An open-change marker (`bt_mcp_open_change`) records what changed, how to undo
  it and when it started. The next request cleans it up only when nobody holds
  the change lock.

## Limits

- Must-use plugins, and network-wide plugins on multisite, load before ordinary
  plugins. Second Shift does not change or recover those, and refuses to update
  a network-active plugin over MCP.
- Second Shift and the MCP Adapter are not updated through MCP.
- Putting files back does not undo database changes a plugin made while
  updating. Restore a backup snapshot to cover those changes.
- A crash on one specific wp-admin screen may not be caught by the page check.
- The site check catches errors, not looks. A page that loads but looks wrong
  needs a person or a screenshot.
- It catches what breaks right away. A plugin that fails an hour later is not
  tied to the change that caused it.
- Turning a plugin off does not undo database changes it made when it started.
  If a backup exists, name it.
- When the site cannot fetch itself, the update stays and reports
  `health: unknown`; the morning email lists it at the top of the rolled-back
  section.
