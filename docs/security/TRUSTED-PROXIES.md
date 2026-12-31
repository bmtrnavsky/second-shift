# Trusted proxies and the audit IP

The audit log records one IP per call. Getting it right behind a proxy is a
choice between two failure modes: trusting `X-Forwarded-For` blindly lets any
caller write a fake address into the forensic record; ignoring it means every
row shows the proxy (Cloudflare, LiteSpeed, a load balancer) and the log cannot
answer "who".

Second Shift MCP defaults to the safe side and lets you declare the hops.

## Default: REMOTE_ADDR only

With no configuration, `BT_MCP_Audit::client_ip()` returns `REMOTE_ADDR`.
`X-Forwarded-For` is never read. That is correct on a site served directly and
safe everywhere.

## Declaring proxy hops

If the site sits behind a proxy that appends `X-Forwarded-For`, declare the
proxy addresses (single IPs or CIDRs). Either in `wp-config.php`:

```php
define( 'BT_MCP_TRUSTED_PROXIES', array(
    '10.0.0.0/8',        // private load balancer
    '2400:cb00::/32',    // Cloudflare IPv6 example
) );
```

or from a small must-use plugin:

```php
add_filter( 'bt_mcp_trusted_proxies', function ( $list ) {
    $list[] = '172.16.0.0/12';
    return $list;
} );
```

What happens then:

1. `REMOTE_ADDR` is checked against the list. If it is not a declared proxy,
   it is used as-is — the header is ignored.
2. If it is, `X-Forwarded-For` is split into hops and walked **right to left**
   (nearest hop first). Declared proxies are skipped; the first address that is
   not a declared proxy is the client.
3. A malformed hop (garbage, a hostname, an over-long header, more than 20
   hops) makes the whole chain unusable, and the function falls back to
   `REMOTE_ADDR`.

The algorithm only works when **every** proxy in the path appends to the header
and every one of them is in the list. A proxy that passes a client-supplied
`X-Forwarded-For` through unchanged defeats any right-to-left walk; that is why
the default is off.

## Common hosts

| Host | What to list | Notes |
|---|---|---|
| Direct LiteSpeed (typical Hostinger shared) | nothing | `REMOTE_ADDR` is the client. Leave the default. |
| Hostinger behind Cloudflare (orange cloud) | Cloudflare ranges from <https://www.cloudflare.com/ips/> | Cloudflare sets `CF-Connecting-IP` and appends XFF. Check the logged address after one test call. |
| Cloudflare Tunnel | the tunnel connector's local address, usually `127.0.0.1` | `REMOTE_ADDR` is the tunnel. XFF carries the client. |
| Load balancer + app servers | the balancer's subnet | Both the balancer and any intermediate proxy must append. |

## What this does not do

- It does not authenticate anything. The IP is a log field; every gate is a
  capability or pin check that never reads the IP.
- It does not geolocate or normalise. An IPv6 address is stored as PHP sees it
  (`ip` column, 64 characters, capped at 45).
- It does not clean historical rows. Records written before the configuration
  change keep the proxy address.
