<?php
/**
 * BT-MCP remote media fetch: wp_upload_media_from_url and the URL/address gates
 * every outbound request in this domain goes through.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/media/class-upload-media-from-url.php — the security
 * spine, which is why this file exists: an HTTPS-by-default scheme allowlist with
 * an opt-in filter for http, userinfo refused, a host that resolves to a private
 * or reserved address refused before any request, the declared Content-Length
 * refused *before* the body is fetched, a streaming download with a hard byte
 * limit so an undeclared oversize cannot exhaust memory or the request timeout,
 * and the extension/byte-type reconciliation that stores an image under the type
 * its bytes hold.
 * royal-mcp/includes/MCP/Server.php — wp_upload_media_from_url as the import path
 * behind wp_set_featured_image, and the same upload_files requirement.
 *
 * Rewritten, not copied: BT-MCP validates the URL itself instead of trusting the
 * check inside wp_safe_remote_get, because that covers only the first hop — every
 * redirect hop here is re-validated by bt_mcp_media_redirect_next() and redirects
 * are followed by this code with `redirection => 0`, so a 302 to 127.0.0.1, to a
 * link-local address or into carrier-grade NAT is refused rather than fetched.
 * The address check is the shared CIDR denylist
 * (bt_mcp_media_blocked_ranges() in class-bt-mcp-handlers-media.php) on top of
 * NO_PRIV_RANGE|NO_RES_RANGE filter, which does not block 100.64.0.0/10,
 * 0.0.0.0/8, 198.18.0.0/15, the documentation ranges or IPv4-mapped IPv6
 * (::ffff:127.0.0.1 is unmapped before it is judged). A resolution failure is a
 * refusal, not a silent skip; only ports 80 and 443 are fetched; local and
 * internal hostnames are refused by name; and an optional host allowlist filter
 * (`bt_mcp_media_allowed_hosts`) can pin the domain set. Oversize is refused
 * twice — declared Content-Length before the download, real bytes after it, with
 * limit_response_size capping the transport — and `max_bytes` can only lower the
 * site limit. Nothing is requested from a URL that has not passed validation:
 * the probe runs first, then the fetch, on the same validated URL.
 *
 * Danger: this is the only outbound-HTTP surface in the batch. It fetches
 * caller-supplied URLs from the server, so an SSRF escape would expose the
 * internal network — hence the per-hop validation, the fail-closed resolver and
 * the address denylist. The downloaded bytes are stored in the media library.
 * No redirect is followed without passing the same checks as the first URL, and
 * nothing is written outside the uploads directory.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus
 * object-level current_user_can() checks. Shared helpers live in
 * class-bt-mcp-handlers-media.php, which this file require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-media.php';

if ( ! defined( 'BT_MCP_MEDIA_HTTP_TIMEOUT' ) ) {
	define( 'BT_MCP_MEDIA_HTTP_TIMEOUT', 20 );
}
if ( ! defined( 'BT_MCP_MEDIA_HTTP_MAX_REDIRECTS' ) ) {
	define( 'BT_MCP_MEDIA_HTTP_MAX_REDIRECTS', 3 );
}

/**
 * Remember the validated addresses for a host so the connection can be pinned
 * to them. Validation resolves a name once; without a pin the HTTP layer
 * resolves it again and a low-TTL DNS name can answer public first and
 * 127.0.0.1 / 169.254.169.254 second (DNS rebinding).
 *
 * @param string|null $host Host to store, or null to read the whole map.
 * @param string[]    $ips  Validated public addresses.
 * @return array host => ips
 */
function bt_mcp_media_pin_store( $host = null, $ips = array() ) {
	static $pins = array();
	if ( null !== $host ) {
		$pins[ strtolower( (string) $host ) ] = array_values( $ips );
	}
	return $pins;
}

/**
 * Hosts whose cURL handle actually received the CURLOPT_RESOLVE pin during
 * the current pinned request (N-36 B: the pin must prove it fired).
 *
 * @param string|null $host  Host to mark as pinned, or null to read.
 * @param bool        $reset Clear the set first.
 * @return array<string,bool>
 */
function bt_mcp_media_pin_applied( $host = null, $reset = false ) {
	static $applied = array();
	if ( $reset ) {
		$applied = array();
	}
	if ( null !== $host ) {
		$applied[ strtolower( (string) $host ) ] = true;
	}
	return $applied;
}

/**
 * http_api_curl callback: force cURL to connect to the validated address for
 * hosts validated by bt_mcp_media_validate_url(), keeping Host and SNI intact.
 * Records the host as pinned only when curl_setopt() accepted the option.
 *
 * @param resource|object $handle cURL handle.
 * @param array           $args   Request args.
 * @param string          $url    Request URL.
 */
function bt_mcp_media_pin_curl( $handle, $args, $url ) {
	$parts = wp_parse_url( (string) $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return;
	}
	$host = strtolower( (string) $parts['host'] );
	$pins = bt_mcp_media_pin_store();
	if ( empty( $pins[ $host ] ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
		return;
	}
	$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'https';
	$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
	$addrs  = array();
	foreach ( $pins[ $host ] as $ip ) {
		$addrs[] = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
	}
	$ok = curl_setopt( $handle, CURLOPT_RESOLVE, array( $host . ':' . $port . ':' . implode( ',', $addrs ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
	if ( true === $ok ) {
		bt_mcp_media_pin_applied( $host );
	}
}

/**
 * Can this request be pinned at all? Refuses BEFORE any network I/O when the
 * pin is impossible (N-36 B, Opus M-4): no cURL / no CURLOPT_RESOLVE, the
 * Requests cURL transport is unusable, or an HTTP proxy is configured (the
 * proxy resolves the name, so a local pin means nothing). Anything this
 * misses is caught after the request by the pin-applied check.
 *
 * @param string $url Validated URL about to be requested.
 * @return true|WP_Error
 */
function bt_mcp_media_pin_possible( $url ) {
	$refuse = static function ( $why ) {
		return new WP_Error(
			'bt_mcp_ssrf_unpinnable',
			'Remote fetch refused: the connection cannot be pinned to the validated address (' . $why . '). Upload the file with wp_upload_media instead.',
			array( 'status' => 503 )
		);
	};
	if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_setopt' ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
		return $refuse( 'the cURL extension with CURLOPT_RESOLVE is not available' );
	}
	if ( class_exists( 'WP_HTTP_Proxy' ) ) {
		$proxy = new WP_HTTP_Proxy();
		if ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) {
			return $refuse( 'an HTTP proxy is configured' );
		}
	}
	// WP_Http::request() goes through the Requests library, which picks cURL
	// first when its own test passes; mirror that test so a host where
	// Requests would fall back to fsockopen is refused before connecting.
	$requests_curl = 'WpOrg\\Requests\\Transport\\Curl';
	if ( class_exists( $requests_curl ) && method_exists( $requests_curl, 'test' ) ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! call_user_func( array( $requests_curl, 'test' ), array( 'ssl' => ( 'https' === $scheme ) ) ) ) {
			return $refuse( 'the Requests cURL transport is not usable here' );
		}
	}
	return true;
}

/**
 * Run an HTTP call with the connection pinned to the validated addresses,
 * and prove the pin fired. Fail closed: when the pin is impossible the call
 * never runs; when a hostname request completed without the pin having been
 * applied to this host's cURL handle, the response is discarded and refused.
 * (IP-literal URLs have no DNS step, so only the precheck applies to them.)
 *
 * @param callable $call Closure performing the wp_safe_remote_* request.
 * @param string   $url  The URL that closure requests (already validated).
 * @return mixed The closure's result, or WP_Error bt_mcp_ssrf_unpinnable.
 */
function bt_mcp_media_pinned( $call, $url ) {
	$possible = bt_mcp_media_pin_possible( $url );
	if ( is_wp_error( $possible ) ) {
		return $possible;
	}
	$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	bt_mcp_media_pin_applied( null, true );
	add_filter( 'http_api_curl', 'bt_mcp_media_pin_curl', 10, 3 );
	try {
		$result = call_user_func( $call );
	} finally {
		remove_filter( 'http_api_curl', 'bt_mcp_media_pin_curl', 10 );
	}
	// An IP-literal host has no DNS step to rebind: the validated literal is
	// the address connected to, so there is nothing to pin.
	$literal = ( '' !== $host && false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) );
	$applied = bt_mcp_media_pin_applied();
	if ( ! is_wp_error( $result ) && ! $literal && ( '' === $host || empty( $applied[ $host ] ) ) ) {
		return new WP_Error(
			'bt_mcp_ssrf_unpinnable',
			'Remote fetch refused: the response arrived without the address pin having been applied, so it is discarded.',
			array( 'status' => 503 )
		);
	}
	return $result;
}

/**
 * Is one IP inside one CIDR block?
 *
 * @param string $ip   IP address.
 * @param string $cidr Network/bits.
 * @return bool
 */
function bt_mcp_media_ip_in_cidr( $ip, $cidr ) {
	$parts = explode( '/', (string) $cidr );
	if ( 2 !== count( $parts ) ) {
		return false;
	}
	$ip_bin  = @inet_pton( (string) $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$net_bin = @inet_pton( $parts[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $ip_bin || false === $net_bin || strlen( $ip_bin ) !== strlen( $net_bin ) ) {
		return false;
	}
	$bits  = (int) $parts[1];
	$bytes = intdiv( $bits, 8 );
	$rest  = $bits % 8;
	if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $net_bin, 0, $bytes ) ) {
		return false;
	}
	if ( 0 === $rest ) {
		return true;
	}
	$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );
	return ( substr( $ip_bin, $bytes, 1 ) & $mask ) === ( substr( $net_bin, $bytes, 1 ) & $mask );
}

/**
 * Is this address safe to fetch from?
 *
 * IPv4-mapped IPv6 (::ffff:127.0.0.1) is unmapped first: filter_var() sees a
 * valid IPv6 address there and PHP's private-range flag does not catch it.
 *
 * @param string $ip IP address.
 * @return bool True when public.
 */
function bt_mcp_media_ip_is_public( $ip ) {
	$ip = (string) $ip;
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	if ( 0 === stripos( $ip, '::ffff:' ) ) {
		$mapped = substr( $ip, 7 );
		if ( filter_var( $mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ip = $mapped;
		}
	}
	if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
		return false;
	}
	foreach ( bt_mcp_media_blocked_ranges() as $cidr ) {
		if ( bt_mcp_media_ip_in_cidr( $ip, $cidr ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Optional host allowlist.
 *
 * Default is deny-list mode: any host is allowed as long as every address it
 * resolves to is public. A site that wants a hard allowlist filters
 * `bt_mcp_media_allowed_hosts` with host names; a subdomain of a listed host is
 * allowed, a lookalike suffix is not.
 *
 * @param string $host Lowercase host.
 * @return bool
 */
function bt_mcp_media_host_allowed( $host ) {
	$allow = (array) apply_filters( 'bt_mcp_media_allowed_hosts', array() );
	$allow = array_filter( array_map( 'strval', $allow ) );
	if ( ! $allow ) {
		return true;
	}
	$host = strtolower( ltrim( (string) $host, '.' ) );
	foreach ( $allow as $entry ) {
		$entry = strtolower( trim( ltrim( (string) $entry, '.' ) ) );
		if ( '' === $entry ) {
			continue;
		}
		if ( $host === $entry ) {
			return true;
		}
		$suffix = '.' . $entry;
		if ( strlen( $host ) > strlen( $suffix ) && substr( $host, -strlen( $suffix ) ) === $suffix ) {
			return true;
		}
	}
	return false;
}

/**
 * Resolve a hostname to every address it holds.
 *
 * Returns an empty array when nothing resolves and the caller refuses: a
 * resolution failure must never fall through to "allow" (fail closed).
 *
 * @param string $host Hostname.
 * @return string[]|WP_Error
 */
function bt_mcp_media_resolve_host( $host ) {
	if ( ! function_exists( 'dns_get_record' ) ) {
		return new WP_Error(
			'bt_mcp_dns_unavailable',
			'The server has no dns_get_record(); refusing to fetch a URL whose addresses cannot be checked.',
			array( 'status' => 500 )
		);
	}
	$query = 0;
	if ( defined( 'DNS_A' ) ) {
		$query |= DNS_A;
	}
	if ( defined( 'DNS_AAAA' ) ) {
		$query |= DNS_AAAA;
	}
	if ( 0 === $query ) {
		return new WP_Error( 'bt_mcp_dns_unavailable', 'No DNS record types are available on this server; refusing to fetch an unchecked URL.', array( 'status' => 500 ) );
	}

	$ips = array();
	$records = @dns_get_record( (string) $host, $query ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( is_array( $records ) ) {
		foreach ( $records as $record ) {
			if ( ! empty( $record['ip'] ) ) {
				$ips[] = (string) $record['ip'];
			}
			if ( ! empty( $record['ipv6'] ) ) {
				$ips[] = (string) $record['ipv6'];
			}
		}
	}
	if ( ! $ips && function_exists( 'gethostbynamel' ) ) {
		$fallback = @gethostbynamel( (string) $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( is_array( $fallback ) ) {
			$ips = $fallback;
		}
	}
	return array_values( array_unique( array_map( 'strval', $ips ) ) );
}

/**
 * Validate a remote URL before anything is requested.
 *
 * Order matters: scheme, credentials, port, host allowlist, then the address the
 * host actually resolves to. Every failure is a `bt_mcp_*` code with a status, so
 * the dispatcher can audit a refusal instead of a bare exception.
 *
 * @param string $url URL from the caller.
 * @return string|WP_Error Normalised URL.
 */
function bt_mcp_media_validate_url( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return new WP_Error( 'bt_mcp_missing_args', 'url is required.', array( 'status' => 400 ) );
	}

	$parsed = wp_parse_url( $url );
	if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['scheme'] ) ) {
		return new WP_Error( 'bt_mcp_bad_url', 'That is not an absolute URL with a scheme and a host.', array( 'status' => 400 ) );
	}

	$scheme     = strtolower( (string) $parsed['scheme'] );
	$allow_http = (bool) apply_filters( 'bt_mcp_media_allow_http_url', false );
	$schemes    = $allow_http ? array( 'http', 'https' ) : array( 'https' );
	if ( ! in_array( $scheme, $schemes, true ) ) {
		return new WP_Error(
			'bt_mcp_insecure_url',
			$allow_http ? 'Only http and https URLs are accepted.' : 'Only https URLs are accepted. A site owner can allow http with the bt_mcp_media_allow_http_url filter.',
			array( 'status' => 400 )
		);
	}
	if ( ! empty( $parsed['user'] ) || ! empty( $parsed['pass'] ) ) {
		return new WP_Error( 'bt_mcp_bad_url', 'URLs carrying userinfo (user:pass@) are refused.', array( 'status' => 400 ) );
	}

	$host = strtolower( (string) $parsed['host'] );
	// Refuse a fully-qualified trailing-dot host ("example.com."): the pin map
	// and the cURL lookup would key it differently and the DNS pin would be
	// skipped (F-1). Refusing is simpler than normalising both sides.
	if ( '.' === substr( $host, -1 ) ) {
		return new WP_Error( 'bt_mcp_bad_url', 'Hostnames ending in a dot are refused. Drop the trailing dot.', array( 'status' => 400 ) );
	}
	if ( '[' === substr( $host, 0, 1 ) ) {
		$host = trim( $host, '[]' );
	}
	if ( '' === $host ) {
		return new WP_Error( 'bt_mcp_bad_url', 'The URL host is empty.', array( 'status' => 400 ) );
	}

	$port = isset( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );
	if ( ! in_array( $port, array( 80, 443 ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_url', 'Only ports 80 and 443 are fetched.', array( 'status' => 400 ) );
	}

	$bare = $host;
	if ( 'localhost' === $bare || '.local' === substr( $bare, -6 ) || '.internal' === substr( $bare, -9 ) || '.localhost' === substr( $bare, -10 ) || '.home.arpa' === substr( $bare, -10 ) ) {
		return new WP_Error( 'bt_mcp_private_address', 'Local and internal hostnames are not fetched.', array( 'status' => 400 ) );
	}

	if ( ! bt_mcp_media_host_allowed( $bare ) ) {
		return new WP_Error( 'bt_mcp_host_not_allowed', 'That host is not on this site\'s allowed host list.', array( 'status' => 403 ) );
	}

	if ( filter_var( $bare, FILTER_VALIDATE_IP ) ) {
		if ( ! bt_mcp_media_ip_is_public( $bare ) ) {
			return new WP_Error( 'bt_mcp_private_address', 'URLs pointing at a private, loopback or reserved address are refused.', array( 'status' => 400 ) );
		}
	} else {
		$ips = bt_mcp_media_resolve_host( $bare );
		if ( is_wp_error( $ips ) ) {
			return $ips;
		}
		if ( ! $ips ) {
			return new WP_Error( 'bt_mcp_unresolvable_host', 'That hostname does not resolve, so it cannot be fetched.', array( 'status' => 400 ) );
		}
		foreach ( $ips as $ip ) {
			if ( ! bt_mcp_media_ip_is_public( $ip ) ) {
				return new WP_Error( 'bt_mcp_private_address', 'That hostname resolves to a private, loopback or reserved address and is refused.', array( 'status' => 400 ) );
			}
		}
		// Pin the connection to exactly these addresses (see bt_mcp_media_pin_store()).
		bt_mcp_media_pin_store( $bare, $ips );
	}

	// Belt and braces: core's own check (port, scheme, IP literals, and the
	// http_request_host_is_external filter other plugins hook).
	if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
		return new WP_Error( 'bt_mcp_bad_url', 'WordPress refused that URL as unsafe to fetch.', array( 'status' => 400 ) );
	}

	return (string) esc_url_raw( $url, $schemes );
}

/**
 * Turn a Location header into an absolute URL.
 *
 * @param string $base     URL the redirect came from.
 * @param string $location Location header value.
 * @return string
 */
function bt_mcp_media_absolute_url( $base, $location ) {
	$location = trim( (string) $location );
	if ( '' === $location ) {
		return '';
	}
	if ( preg_match( '#^https?://#i', $location ) ) {
		return $location;
	}
	$parts = wp_parse_url( $base );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return '';
	}
	$origin = strtolower( (string) $parts['scheme'] ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	if ( 0 === strpos( $location, '//' ) ) {
		return strtolower( (string) $parts['scheme'] ) . ':' . $location;
	}
	if ( '/' === substr( $location, 0, 1 ) ) {
		return $origin . $location;
	}
	$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
	$dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
	return $origin . ( '' === $dir ? '/' : $dir ) . $location;
}

/**
 * The next hop of a redirect chain, already validated.
 *
 * Returns false when the response is not a redirect, a validated absolute URL
 * when it is, and a WP_Error when the chain is too long or the target fails
 * validation. This is the function that makes "a redirect to 127.0.0.1 is
 * refused" true instead of hopeful.
 *
 * @param string $url       Current URL.
 * @param mixed  $response  HTTP response.
 * @param int    $redirects Hops followed so far.
 * @return string|false|WP_Error
 */
function bt_mcp_media_redirect_next( $url, $response, $redirects ) {
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( $code < 300 || $code >= 400 ) {
		return false;
	}
	$location = (string) wp_remote_retrieve_header( $response, 'location' );
	if ( '' === $location ) {
		return new WP_Error( 'bt_mcp_http_error', 'The remote server sent a redirect with no Location header.', array( 'status' => 502 ) );
	}
	if ( (int) $redirects >= BT_MCP_MEDIA_HTTP_MAX_REDIRECTS ) {
		return new WP_Error( 'bt_mcp_too_many_redirects', 'The remote URL redirected more than ' . BT_MCP_MEDIA_HTTP_MAX_REDIRECTS . ' times.', array( 'status' => 502 ) );
	}
	$next = bt_mcp_media_absolute_url( $url, $location );
	if ( '' === $next ) {
		return new WP_Error( 'bt_mcp_http_error', 'The remote server sent a redirect that could not be resolved.', array( 'status' => 502 ) );
	}
	$validated = bt_mcp_media_validate_url( $next );
	if ( is_wp_error( $validated ) ) {
		return new WP_Error(
			$validated->get_error_code(),
			'Redirect target refused: ' . $validated->get_error_message(),
			$validated->get_error_data()
		);
	}
	return $validated;
}

/**
 * Ask the remote server how big the file is, without downloading it.
 *
 * A refusal when Content-Length is declared and over the limit; a soft pass
 * (probed => false) when the server has no HEAD handler, because the streaming
 * download caps the body anyway.
 *
 * @param string $url       Validated URL.
 * @param int    $max_bytes Byte ceiling.
 * @return array|WP_Error array( url, declared, content_type, redirects, probed )
 */
function bt_mcp_media_probe_remote( $url, $max_bytes ) {
	$validated = bt_mcp_media_validate_url( $url );
	if ( is_wp_error( $validated ) ) {
		return $validated;
	}
	$current   = $validated;
	$redirects = 0;

	while ( true ) {
		$head = bt_mcp_media_pinned(
			static function () use ( $current ) {
				return wp_safe_remote_head(
					$current,
					array(
						'timeout'     => BT_MCP_MEDIA_HTTP_TIMEOUT,
						'redirection' => 0,
					)
				);
			},
			$current
		);
		if ( is_wp_error( $head ) && 0 === strpos( (string) $head->get_error_code(), 'bt_mcp_' ) ) {
			// Our own refusal (pin impossible / not applied): never soft-pass it.
			return $head;
		}
		if ( is_wp_error( $head ) ) {
			return array(
				'url'          => $current,
				'declared'     => 0,
				'content_type' => '',
				'redirects'    => $redirects,
				'probed'       => false,
			);
		}
		$next = bt_mcp_media_redirect_next( $current, $head, $redirects );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		if ( false !== $next ) {
			$current = $next;
			++$redirects;
			continue;
		}

		$code = (int) wp_remote_retrieve_response_code( $head );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'bt_mcp_http_error', 'The remote URL answered HTTP ' . $code . ' to the size check.', array( 'status' => 502 ) );
		}
		$declared = wp_remote_retrieve_header( $head, 'content-length' );
		$declared = is_numeric( $declared ) ? (int) $declared : 0;
		if ( $declared > 0 && $declared > $max_bytes ) {
			return new WP_Error(
				'bt_mcp_declared_oversize',
				sprintf( 'The remote file declares %d bytes, above the %d byte limit; refused without downloading it.', $declared, (int) $max_bytes ),
				array( 'status' => 413 )
			);
		}
		return array(
			'url'          => $current,
			'declared'     => $declared,
			'content_type' => (string) wp_remote_retrieve_header( $head, 'content-type' ),
			'redirects'    => $redirects,
			'probed'       => true,
		);
	}
}

/**
 * Download a validated URL to a temp file, following validated redirects.
 *
 * The body is streamed to disk with limit_response_size as a hard transport cap
 * and then measured again, so a server that lies about Content-Length still
 * cannot deliver more than the ceiling.
 *
 * @param string $url       Validated URL.
 * @param int    $max_bytes Byte ceiling.
 * @return array|WP_Error array( tmp, url, bytes, redirects )
 */
function bt_mcp_media_fetch_remote( $url, $max_bytes ) {
	$validated = bt_mcp_media_validate_url( $url );
	if ( is_wp_error( $validated ) ) {
		return $validated;
	}
	$current   = $validated;
	$redirects = 0;

	while ( true ) {
		$tmp = wp_tempnam( 'bt-mcp-download' );
		if ( ! $tmp ) {
			return new WP_Error( 'bt_mcp_temp_failed', 'Could not create a temp file for the download.', array( 'status' => 500 ) );
		}
		$response = bt_mcp_media_pinned(
			static function () use ( $current, $max_bytes, $tmp ) {
				return wp_safe_remote_get(
					$current,
					array(
						'timeout'             => BT_MCP_MEDIA_HTTP_TIMEOUT,
						'redirection'         => 0,
						'limit_response_size' => $max_bytes + 1,
						'stream'              => true,
						'filename'            => $tmp,
					)
				);
			},
			$current
		);
		if ( is_wp_error( $response ) && 0 === strpos( (string) $response->get_error_code(), 'bt_mcp_' ) ) {
			// Pin impossible or not applied: discard whatever was streamed.
			wp_delete_file( $tmp );
			return $response;
		}
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $tmp );
			// The transport's own error text is a reachability oracle for internal hosts: keep it out of the reply.
			return new WP_Error( 'bt_mcp_fetch_failed', 'The download failed (the remote server could not be reached or did not answer in time).', array( 'status' => 502 ) );
		}

		$next = bt_mcp_media_redirect_next( $current, $response, $redirects );
		if ( is_wp_error( $next ) ) {
			wp_delete_file( $tmp );
			return $next;
		}
		if ( false !== $next ) {
			wp_delete_file( $tmp );
			$current = $next;
			++$redirects;
			continue;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'bt_mcp_http_error', 'The remote URL answered HTTP ' . $code . '.', array( 'status' => 502 ) );
		}

		$bytes = (int) @filesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.filesize_filesize
		if ( $bytes <= 0 ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'bt_mcp_empty_body', 'The remote URL returned an empty body.', array( 'status' => 502 ) );
		}
		if ( $bytes > $max_bytes ) {
			wp_delete_file( $tmp );
			return new WP_Error(
				'bt_mcp_too_large',
				sprintf( 'The downloaded file is %d bytes, above the %d byte limit.', $bytes, (int) $max_bytes ),
				array( 'status' => 413 )
			);
		}

		return array(
			'tmp'       => $tmp,
			'url'       => $current,
			'bytes'     => $bytes,
			'redirects' => $redirects,
		);
	}
}

/**
 * Best guess at a temp file's MIME type, for naming a type-less download.
 *
 * @param string $tmp          Temp file path.
 * @param string $content_type Content-Type from the probe.
 * @return string
 */
function bt_mcp_media_mime_from_temp( $tmp, $content_type ) {
	if ( function_exists( 'wp_get_image_mime' ) ) {
		$byte_mime = (string) wp_get_image_mime( $tmp );
		if ( '' !== $byte_mime ) {
			return $byte_mime;
		}
	}
	$content_type = strtolower( trim( (string) strtok( (string) $content_type, ';' ) ) );
	return $content_type;
}

/**
 * Fetch a remote file and store it in the media library.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_upload_media_from_url( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_upload_media_from_url' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	if ( ! current_user_can( 'upload_files' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot upload files.', array( 'status' => 403 ) );
	}

	$allowed = array( 'url', 'filename', 'title', 'caption', 'alt_text', 'description', 'post_id', 'max_bytes' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_upload_media_from_url' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	if ( empty( $args['url'] ) || ! is_string( $args['url'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'url is required.', array( 'status' => 400 ) );
	}

	$max_bytes = bt_mcp_media_max_bytes( $args );

	// Validate, then measure: nothing is requested from a URL that has not
	// passed the scheme, host and address checks.
	$probe = bt_mcp_media_probe_remote( (string) $args['url'], $max_bytes );
	if ( is_wp_error( $probe ) ) {
		return $probe;
	}

	$parent = bt_mcp_media_parent_id( $args );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}

	$fetched = bt_mcp_media_fetch_remote( $probe['url'], $max_bytes );
	if ( is_wp_error( $fetched ) ) {
		return $fetched;
	}

	$filename = '';
	if ( ! empty( $args['filename'] ) && is_string( $args['filename'] ) ) {
		$filename = (string) $args['filename'];
	} else {
		$path = wp_parse_url( $fetched['url'], PHP_URL_PATH );
		if ( is_string( $path ) && '' !== $path ) {
			$filename = basename( $path );
		}
		if ( '' === $filename || false === strpos( $filename, '.' ) ) {
			$rename_to = bt_mcp_media_extension_for_mime( bt_mcp_media_mime_from_temp( $fetched['tmp'], $probe['content_type'] ) );
			$stem      = '' === $filename ? 'remote-' . gmdate( 'YmdHis' ) : $filename;
			$filename  = '' !== $rename_to ? $stem . '.' . $rename_to : $stem;
		}
	}

	$checked = bt_mcp_media_checked_file( $fetched['tmp'], $filename );
	if ( is_wp_error( $checked ) ) {
		wp_delete_file( $fetched['tmp'] );
		return $checked;
	}

	$attachment_id = bt_mcp_media_sideload( $fetched['tmp'], $checked['name'], $checked['type'], $parent );
	if ( is_wp_error( $attachment_id ) ) {
		return $attachment_id;
	}

	$fields = bt_mcp_media_apply_fields( $attachment_id, $args );
	if ( is_wp_error( $fields ) ) {
		return bt_mcp_media_discard_orphan( $attachment_id, $fields );
	}

	$out                  = bt_mcp_media_shape( $attachment_id );
	$out['uploaded']      = true;
	$out['source']        = 'url';
	$out['source_url']    = $fetched['url'];
	$out['requested_url'] = (string) $args['url'];
	$out['bytes']         = (int) $fetched['bytes'];
	$out['declared_bytes'] = (int) $probe['declared'];
	$out['redirects']     = (int) $probe['redirects'] + (int) $fetched['redirects'];
	$out['saved_fields']  = $fields;
	return $out;
}
