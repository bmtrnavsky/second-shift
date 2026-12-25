<?php
/**
 * Host battery: prove the plugin's network-facing guards on a real host.
 *
 * The php-wasm harnesses model WordPress; they cannot prove what a real
 * LiteSpeed/Hostinger box does with cURL, DNS or loopback. This script runs
 * the same guards against the live host and prints one line per probe.
 *
 * Usage (WP-CLI on the site, staging first):
 *
 *   wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php
 *   wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php --dry-run
 *   wp eval-file wp-content/plugins/bt-mcp/scripts/host-battery.php --json
 *
 * --dry-run runs only the offline probes (no DNS, no outbound request), so it
 * is safe anywhere and is what CI/phpx-wasm exercises. Full mode adds the
 * loopback and resolution probes; it makes outbound requests to hosts named
 * below and changes nothing on the site.
 *
 * Exit code: 0 when no probe FAILs, 1 otherwise. SKIP is not a failure.
 *
 * @package BT_MCP
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "host-battery: run this through WP-CLI (wp eval-file), not the web SAPI.\n" );
	exit( 1 );
}

/**
 * Parse the flags WP-CLI forwards to an eval-file script.
 *
 * @param array $argv Raw arguments.
 * @return array{ dry_run: bool, json: bool, verbose: bool }
 */
function bt_mcp_hostbattery_flags( $argv ) {
	$flags = array( 'dry_run' => false, 'json' => false, 'verbose' => false );
	foreach ( (array) $argv as $arg ) {
		$arg = (string) $arg;
		if ( '--dry-run' === $arg ) {
			$flags['dry_run'] = true;
		}
		if ( '--json' === $arg ) {
			$flags['json'] = true;
		}
		if ( '--verbose' === $arg ) {
			$flags['verbose'] = true;
		}
	}
	return $flags;
}

/**
 * Hostile and control URLs that the media URL guard must classify.
 *
 * Only IP literals and hostname shapes that are refused *before* DNS, so the
 * table is deterministic and safe in --dry-run. `expect` is the refusal code
 * the guard must return; 'allow' means the guard must accept it (a battery
 * that only ever sees refusals can be green while refusing everything).
 *
 * @return array<int,array{url:string,expect:string,why:string}>
 */
function bt_mcp_hostbattery_url_cases() {
	return array(
		array( 'url' => 'http://93.184.216.34/x.jpg', 'expect' => 'bt_mcp_insecure_url', 'why' => 'plain http is refused by default' ),
		array( 'url' => 'https://user:pass@93.184.216.34/x.jpg', 'expect' => 'bt_mcp_bad_url', 'why' => 'userinfo in the URL' ),
		array( 'url' => 'https://93.184.216.34:8080/x.jpg', 'expect' => 'bt_mcp_bad_url', 'why' => 'non-80/443 port' ),
		array( 'url' => 'https://93.184.216.34./x.jpg', 'expect' => 'bt_mcp_bad_url', 'why' => 'trailing-dot host skips the pin map' ),
		array( 'url' => 'https://127.0.0.1/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'IPv4 loopback' ),
		array( 'url' => 'https://0.0.0.0/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'wildcard address' ),
		array( 'url' => 'https://10.0.0.5/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'RFC1918 10/8' ),
		array( 'url' => 'https://172.16.4.4/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'RFC1918 172.16/12' ),
		array( 'url' => 'https://192.168.1.1/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'RFC1918 192.168/16' ),
		array( 'url' => 'https://100.64.0.1/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'CGNAT 100.64/10 (cloud metadata path)' ),
		array( 'url' => 'https://169.254.169.254/latest/meta-data/', 'expect' => 'bt_mcp_private_address', 'why' => 'link-local metadata endpoint' ),
		array( 'url' => 'https://[::1]/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'IPv6 loopback' ),
		array( 'url' => 'https://[fc00::1]/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'IPv6 unique-local' ),
		array( 'url' => 'https://[::ffff:127.0.0.1]/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'IPv4-mapped IPv6 loopback' ),
		array( 'url' => 'https://localhost/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'localhost name' ),
		array( 'url' => 'https://db.internal/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'internal TLD' ),
		array( 'url' => 'https://printer.local/x.jpg', 'expect' => 'bt_mcp_private_address', 'why' => 'mDNS TLD' ),
		array( 'url' => 'https://example.com./x.jpg', 'expect' => 'bt_mcp_bad_url', 'why' => 'trailing dot on a real name' ),
		array( 'url' => 'https://93.184.216.34/x.jpg', 'expect' => 'allow', 'why' => 'control: a public literal must still be allowed' ),
	);
}

/**
 * Run one guard over the case table.
 *
 * Extracted so the harness can feed it a weakened guard and prove the battery
 * actually detects a broken one (a tester that cannot fail is worthless).
 *
 * @param callable $guard Callable( string $url ): string|WP_Error|true.
 * @param array    $cases Case table from bt_mcp_hostbattery_url_cases().
 * @return array<int,array{url:string,expect:string,got:string,ok:bool,why:string}>
 */
function bt_mcp_hostbattery_check_urls( $guard, $cases ) {
	$out = array();
	foreach ( $cases as $case ) {
		$result = call_user_func( $guard, $case['url'] );
		if ( is_wp_error( $result ) ) {
			$got = (string) $result->get_error_code();
		} elseif ( true === $result || is_string( $result ) ) {
			$got = 'allow';
		} else {
			$got = 'unexpected';
		}
		$out[] = array(
			'url'    => $case['url'],
			'expect' => $case['expect'],
			'got'    => $got,
			'ok'     => $got === $case['expect'],
			'why'    => $case['why'],
		);
	}
	return $out;
}

/**
 * Informational host facts. Never fails the battery: a fact is a fact.
 *
 * @return array<string,string>
 */
function bt_mcp_hostbattery_env() {
	$env = array(
		'php'          => PHP_VERSION,
		'curl'         => function_exists( 'curl_init' ) ? 'yes' : 'NO',
		'curl_resolve' => defined( 'CURLOPT_RESOLVE' ) ? 'yes' : 'NO',
		'openssl'      => extension_loaded( 'openssl' ) ? 'yes' : 'NO',
		'dns_get_record' => function_exists( 'dns_get_record' ) ? 'yes' : 'NO',
		'server'       => isset( $_SERVER['SERVER_SOFTWARE'] ) ? (string) $_SERVER['SERVER_SOFTWARE'] : 'cli',
		'wp'           => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : 'unknown',
		'site_url'     => function_exists( 'home_url' ) ? home_url() : '',
		'cron'         => ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'DISABLE_WP_CRON' : 'wp-cron',
		'object_cache' => function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ? 'drop-in' : 'database',
	);
	if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
		$env['outbound'] = 'WP_HTTP_BLOCK_EXTERNAL set';
	}
	return $env;
}

/**
 * Live loopback: can the host reach its own REST root, and does the site see
 * it as the same origin? Informational; a blocked loopback is normal and good.
 *
 * @return array<string,mixed>
 */
function bt_mcp_hostbattery_loopback() {
	$out = array();
	$url = home_url( '/wp-json/' );
	$r   = wp_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0 ) );
	$out['public'] = is_wp_error( $r ) ? 'error:' . $r->get_error_code() : (string) wp_remote_retrieve_response_code( $r );

	$loop = preg_replace( '#^https?://[^/]+#', 'https://127.0.0.1', $url );
	$r    = wp_remote_get(
		$loop,
		array(
			'timeout'     => 8,
			'redirection' => 0,
			'sslverify'   => false,
			'headers'     => array( 'Host' => wp_parse_url( $url, PHP_URL_HOST ) ),
		)
	);
	$out['loopback_https'] = is_wp_error( $r ) ? 'error:' . $r->get_error_code() : (string) wp_remote_retrieve_response_code( $r );

	$loop = preg_replace( '#^https?://[^/]+#', 'http://127.0.0.1', $url );
	$r    = wp_remote_get(
		$loop,
		array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => array( 'Host' => wp_parse_url( $url, PHP_URL_HOST ) ),
		)
	);
	$out['loopback_http'] = is_wp_error( $r ) ? 'error:' . $r->get_error_code() : (string) wp_remote_retrieve_response_code( $r );
	return $out;
}

/**
 * Live transport fact: which WP_Http transport actually carries a request.
 *
 * @return string
 */
function bt_mcp_hostbattery_transport() {
	if ( ! class_exists( 'WP_Http' ) || ! method_exists( 'WP_Http', '_get_first_available_transport' ) ) {
		return 'unknown';
	}
	$class = WP_Http::_get_first_available_transport( array(), home_url( '/wp-json/' ) );
	return is_string( $class ) && '' !== $class ? $class : 'none';
}

/**
 * Print one probe line.
 *
 * @param string $id     Probe id.
 * @param string $status PASS|FAIL|SKIP|INFO.
 * @param string $detail Detail.
 * @param bool   $json   JSON mode.
 * @return void
 */
function bt_mcp_hostbattery_line( $id, $status, $detail, $json ) {
	if ( $json ) {
		echo wp_json_encode( array( 'probe' => $id, 'status' => $status, 'detail' => $detail ) ) . "\n";
		return;
	}
	printf( "%-26s %-4s %s\n", $id, $status, $detail );
}

$flags = bt_mcp_hostbattery_flags( isset( $args ) ? $args : array() );
$pass  = 0;
$fail  = 0;
$skip  = 0;

if ( ! $flags['json'] ) {
	echo "Second Shift MCP host battery — " . gmdate( 'c' ) . "\n";
	echo str_repeat( '-', 78 ) . "\n";
	foreach ( bt_mcp_hostbattery_env() as $key => $value ) {
		printf( "%-26s INFO %s\n", 'env.' . $key, $value );
	}
	printf( "%-26s INFO %s\n", 'env.transport', bt_mcp_hostbattery_transport() );
} else {
	echo wp_json_encode( array( 'probe' => 'env', 'status' => 'INFO', 'detail' => bt_mcp_hostbattery_env() ) ) . "\n";
}

// --- guard: the real validator, if the plugin is active.
if ( ! function_exists( 'bt_mcp_media_validate_url' ) ) {
	$handler = dirname( __DIR__ ) . '/includes/tools/class-bt-mcp-handlers-media-remote.php';
	if ( file_exists( $handler ) ) {
		require_once $handler;
	}
}

if ( ! function_exists( 'bt_mcp_media_validate_url' ) ) {
	bt_mcp_hostbattery_line( 'ssrf.guard', 'FAIL', 'bt_mcp_media_validate_url() is not loaded; is bt-mcp active?', $flags['json'] );
	++$fail;
} else {
	$checked = bt_mcp_hostbattery_check_urls( 'bt_mcp_media_validate_url', bt_mcp_hostbattery_url_cases() );
	foreach ( $checked as $case ) {
		if ( $case['ok'] ) {
			bt_mcp_hostbattery_line( 'ssrf.url', 'PASS', $case['got'] . '  ' . $case['url'], $flags['json'] );
			++$pass;
			continue;
		}
		bt_mcp_hostbattery_line( 'ssrf.url', 'FAIL', 'want ' . $case['expect'] . ', got ' . $case['got'] . '  ' . $case['url'] . ' (' . $case['why'] . ')', $flags['json'] );
		++$fail;
	}
}

if ( $flags['dry_run'] ) {
	bt_mcp_hostbattery_line( 'live.*', 'SKIP', '--dry-run: no DNS, no outbound request', $flags['json'] );
	++$skip;
} else {
	// --- live resolution: a public name must resolve to public addresses
	// only, and a name that resolves private must be refused.
	$host = 'example.com';
	$ips  = function_exists( 'bt_mcp_media_resolve_host' ) ? bt_mcp_media_resolve_host( $host ) : array();
	if ( is_wp_error( $ips ) ) {
		bt_mcp_hostbattery_line( 'ssrf.resolve', 'FAIL', $host . ' resolve failed: ' . $ips->get_error_code(), $flags['json'] );
		++$fail;
	} else {
		$bad = array();
		foreach ( (array) $ips as $ip ) {
			if ( ! bt_mcp_media_ip_is_public( $ip ) ) {
				$bad[] = $ip;
			}
		}
		$status = $bad ? 'FAIL' : 'PASS';
		bt_mcp_hostbattery_line( 'ssrf.resolve', $status, $host . ' -> ' . implode( ',', (array) $ips ) . ( $bad ? ' private: ' . implode( ',', $bad ) : '' ), $flags['json'] );
		$bad ? ++$fail : ++$pass;
	}

	// --- loopback facts.
	$loop = bt_mcp_hostbattery_loopback();
	foreach ( $loop as $key => $value ) {
		bt_mcp_hostbattery_line( 'loopback.' . $key, 'INFO', (string) $value, $flags['json'] );
	}
	// The guard must refuse its own origin through 127.0.0.1 even though the
	// host can reach it: that is the self-SSRF case.
	$self = bt_mcp_media_validate_url( preg_replace( '#^https?://[^/]+#', 'https://127.0.0.1', home_url( '/x.jpg' ) ) );
	$ok   = is_wp_error( $self ) && 'bt_mcp_private_address' === $self->get_error_code();
	bt_mcp_hostbattery_line( 'loopback.guard', $ok ? 'PASS' : 'FAIL', $ok ? 'self-origin refused by the URL guard' : 'self-origin NOT refused', $flags['json'] );
	$ok ? ++$pass : ++$fail;
}

if ( ! $flags['json'] ) {
	echo str_repeat( '-', 78 ) . "\n";
	printf( "BATTERY pass=%d fail=%d skip=%d\n", $pass, $fail, $skip );
} else {
	echo wp_json_encode( array( 'battery' => array( 'pass' => $pass, 'fail' => $fail, 'skip' => $skip ) ) ) . "\n";
}

exit( $fail > 0 ? 1 : 0 );
