# Host battery: what a real box must prove

The php-wasm harnesses model WordPress well enough to test gates, parsing and
refusals, but they cannot prove three things that only a real host can answer:

1. whether cURL on that box honours the `CURLOPT_RESOLVE` pin,
2. what DNS actually returns for the names the site fetches, and
3. whether the box can reach its own loopback (self-SSRF) or a metadata
   endpoint, and whether the guard refuses it anyway.

This battery answers those on Hostinger / LiteSpeed. It is read-only: it makes
outbound GET requests and prints results. It writes no option, post, file or
table row. Run it on staging first; the full run touches the network.

## Run it

```bash
# from the site root, plugin active
wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php --dry-run
wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php
wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php --json > host-battery.json
```

`--dry-run` runs only the offline URL table: no DNS, no outbound request, safe
on production and in CI. Full mode adds live resolution and the loopback
probes. `--json` emits one JSON object per line plus a `battery` summary so the
result can be attached to a review.

## Verify without a host

`phpwasm/host-battery-runner.js` lints the script and runs its `--dry-run` path
under php-wasm against the real media URL guard:

```bash
cd phpwasm
node host-battery-runner.js
```

It must print `BATTERY pass=19 fail=0 skip=1`, a negative control at `18/19`
(a permissive guard is caught by every hostile row and still passes the
control), and `HOST BATTERY RESULT fails=0`. That proves the table, the
control and the failure detection; only the live block needs a host.

Exit code is `0` when no probe fails, `1` otherwise. `SKIP` and `INFO` are not
failures: `SKIP` marks the live block under `--dry-run`, `INFO` marks host
facts.

## Probes

| Probe | Proves | Expected on a healthy host |
|---|---|---|
| `env.php`, `env.curl`, `env.curl_resolve`, `env.openssl`, `env.dns_get_record` | the extensions the SSRF design depends on are present | `curl yes`, `curl_resolve yes`, `dns_get_record yes` |
| `env.server`, `env.wp`, `env.cron`, `env.object_cache` | what is actually running (LiteSpeed, WP version, cron mode, drop-in cache) | informational |
| `env.transport` | which `WP_Http` transport carries requests | a cURL transport, not `streams` |
| `ssrf.url` | the URL guard refuses every hostile literal and still allows a public one | all `PASS` |
| `ssrf.resolve` | a real public name resolves only to public addresses | `PASS` with a public IP list |
| `loopback.public`, `loopback.loopback_https`, `loopback.loopback_http` | whether the box can reach itself and over which scheme | informational |
| `loopback.guard` | the guard refuses the site's own origin via `127.0.0.1` even when loopback answers | `PASS` |

The `ssrf.url` table covers: plain-http downgrade, `user:pass@` userinfo,
non-80/443 ports, trailing-dot hosts, IPv4 loopback, `0.0.0.0`, RFC1918
(`10/8`, `172.16/12`, `192.168/16`), CGNAT `100.64/10`, the link-local metadata
address `169.254.169.254`, IPv6 loopback, IPv6 unique-local, IPv4-mapped IPv6,
`localhost`, `.internal`, `.local`, and a trailing-dot public name. The last row
is a **control**: a public literal must be allowed, so a battery that refuses
everything cannot look green.

Short-form and non-canonical IPv4 (`127.1`, `2130706433`, `0x7f000001`,
`0177.0.0.1`) are hostnames to `filter_var`, so they take the resolve path and
are covered by `ssrf.resolve` on a live host rather than by the offline table.

## Reading a failure

| Failure | Means | Do |
|---|---|---|
| `env.curl` or `env.curl_resolve` is `NO` | the pin cannot be set; `bt_mcp_media_pin_possible()` refuses uploads from a URL on this host | ask the host to enable cURL with `CURLOPT_RESOLVE`; until then `wp_upload_media_from_url` refuses and says why |
| `env.dns_get_record` is `NO` | the resolver fails closed, so URL uploads are refused | same: enable the function or accept the feature being off |
| `ssrf.url` FAIL | a hostile URL was accepted | stop: this is a security finding, capture the JSON line and the cURL/cURL-version |
| `ssrf.resolve` FAIL | a public name resolves to a private address | stop: the site's DNS is being steered; check `/etc/hosts`, the resolver and any local proxy |
| `loopback.guard` FAIL | the guard accepted the site's own loopback origin | stop: SSRF-to-self is open |
| `env.transport` is not a cURL class | the pin may not have been applied to the actual transport | check `WP_HTTP_BLOCK_EXTERNAL` and any proxy plugin |

## What this battery does not cover

- **No WordPress.org Plugin Check or PHPCS run.** Those are static, not host,
  checks and belong in the review packet's checklist.
- **No concurrency or load behaviour.** Rate limits and the audit cap are
  covered by the harnesses, not here.
- **No TLS/CA policy check** beyond the fact that a request completes.
- **No other network surface**: the battery exercises the media URL guard,
  which is the plugin's only outbound-HTTP surface.

## Recording the result

Attach `host-battery.json` and the WP/PHP/cURL versions it printed to the
review packet. A staging run is the gate before WordPress.org submission; the
host must be one Brad approves (staging is deferred until he says go).
