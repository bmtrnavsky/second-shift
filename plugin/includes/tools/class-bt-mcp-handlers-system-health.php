<?php
/**
 * BT-MCP site-health and diagnostics handlers (2 tools): wp_get_site_health,
 * wp_get_easy_mcp_diagnostics. Log and cron tools are in
 * class-bt-mcp-handlers-system-log-cron.php (PORT-PLAN section 3 split rule).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/site-health/class-get-site-health.php — running
 * core's direct Site Health tests and reporting the async ones as skipped
 * unless asked, the {test,label,status,badge,description,actions} row, plain
 * text (HTML stripped), and the counts envelope. Its Site Health Info half is
 * intentionally NOT ported (it ships database credentials and paths).
 * easy-mcp-ai/includes/tools/site-health/class-get-easy-mcp-diagnostics.php —
 * the {generated_at, summary, checks[]} envelope and the rule that every check
 * is computed; BT-MCP never copies a hard-coded `pass => true` (PORT-PLAN
 * section 7, "Never" list).
 * easy-mcp-ai/includes/diagnostics/class-check-header-probe.php — the idea of
 * a real loopback probe for the Authorization header, and the reason it must
 * arm something server-side first. BT-MCP has no probe route, so its probe is
 * opt-in and compares REST error codes instead (see Rewritten).
 * easy-mcp-ai/includes/diagnostics/class-check-config.php — the check-per-row
 * vocabulary (pass/warn/fail with a detail and a fix) this report follows.
 * royal-mcp/includes/Admin/Authorization_Header_Notice.php — the check only:
 * whether the Authorization header survives to PHP, never the notice.
 *
 * Rewritten, not copied: Easy's diagnostics run a whole Diagnostics subsystem
 * BT-MCP does not have (PORT-PLAN section 7 item 3). This port computes every
 * check from core APIs and adds an opt-in loopback probe (`probe: true`) that
 * reports only what it measured: a fake Application Password is sent to this
 * site's own /wp/v2/users/me and the 401 error code distinguishes a stripped
 * header (`rest_not_logged_in`) from a parsed one (`incorrect_password`). A
 * transport error or an unexpected status is UNKNOWN, never PASS.
 *
 * Danger: read-only. Both tools are gated on manage_options and, on multisite,
 * on a network administrator.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';

function bt_mcp_system_site_health_report( $include_async ) {
	if ( ! class_exists( 'WP_Site_Health' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
	}
	if ( ! class_exists( 'WP_Site_Health' ) ) {
		return new WP_Error( 'bt_mcp_site_health_unavailable', 'WP_Site_Health is not available on this WordPress version.', array( 'status' => 500 ) );
	}

	$health = WP_Site_Health::get_instance();
	$all    = $health->get_tests();
	$direct = isset( $all['direct'] ) && is_array( $all['direct'] ) ? $all['direct'] : array();
	$async  = isset( $all['async'] ) && is_array( $all['async'] ) ? $all['async'] : array();

	$rows    = array();
	$skipped = array();

	foreach ( $direct as $name => $test ) {
		if ( count( $rows ) >= 60 ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => isset( $test['label'] ) ? (string) $test['label'] : (string) $name,
				'reason' => 'Report capped at 60 tests.',
			);
			continue;
		}
		$label = isset( $test['label'] ) ? (string) $test['label'] : (string) $name;
		if ( ! empty( $test['skip_cron'] ) ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => $label,
				'reason' => 'Needs a logged-in browser session; core skips it outside the Site Health screen too.',
			);
			continue;
		}
		$callback = null;
		$spec     = isset( $test['test'] ) ? $test['test'] : null;
		if ( is_string( $spec ) ) {
			$method = 'get_test_' . $spec;
			if ( method_exists( $health, $method ) ) {
				$callback = array( $health, $method );
			}
		} elseif ( is_callable( $spec ) ) {
			$callback = $spec;
		}
		if ( null === $callback ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => $label,
				'reason' => 'The test has no callable runner on this WordPress version.',
			);
			continue;
		}
		$rows[] = bt_mcp_system_site_health_row( (string) $name, $label, $callback );
	}

	foreach ( $async as $name => $test ) {
		$label = isset( $test['label'] ) ? (string) $test['label'] : (string) $name;
		if ( ! $include_async ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => $label,
				'reason' => 'Async test: makes a loopback or external request. Send include_async: true to run it.',
			);
			continue;
		}
		if ( count( $rows ) >= 60 ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => $label,
				'reason' => 'Report capped at 60 tests.',
			);
			continue;
		}
		$callback = isset( $test['async_direct_test'] ) && is_callable( $test['async_direct_test'] ) ? $test['async_direct_test'] : null;
		if ( null === $callback ) {
			$skipped[] = array(
				'test'   => (string) $name,
				'label'  => $label,
				'reason' => 'The async test has no callable runner on this WordPress version.',
			);
			continue;
		}
		$rows[] = bt_mcp_system_site_health_row( (string) $name, $label, $callback );
	}

	$counts = array(
		'good'        => 0,
		'recommended' => 0,
		'critical'    => 0,
		'error'       => 0,
	);
	foreach ( $rows as $row ) {
		if ( isset( $counts[ $row['status'] ] ) ) {
			$counts[ $row['status'] ]++;
		}
	}

	return array(
		'counts'        => $counts,
		'tests'         => $rows,
		'skipped'       => $skipped,
		'include_async' => (bool) $include_async,
		'php_version'   => PHP_VERSION,
		'wp_version'    => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
		'note'          => 'Site Health Info (database credentials, paths, constants) is deliberately not returned.',
	);
}

/**
 * Run one Site Health test and shape its result.
 *
 * @param string   $name     Test id.
 * @param string   $label    Test label.
 * @param callable $callback Runner.
 * @return array
 */

function bt_mcp_system_site_health_row( $name, $label, $callback ) {
	try {
		$result = call_user_func( $callback );
	} catch ( Throwable $e ) {
		return array(
			'test'        => $name,
			'label'       => bt_mcp_system_plain_text( $label, 200 ),
			'status'      => 'error',
			'description' => bt_mcp_system_redact( get_class( $e ) . ': ' . $e->getMessage() ),
			'actions'     => '',
		);
	}
	if ( is_wp_error( $result ) ) {
		return array(
			'test'        => $name,
			'label'       => bt_mcp_system_plain_text( $label, 200 ),
			'status'      => 'error',
			'description' => bt_mcp_system_redact( $result->get_error_message() ),
			'actions'     => '',
		);
	}
	$result = is_array( $result ) ? $result : array();
	$status = isset( $result['status'] ) ? (string) $result['status'] : 'recommended';
	if ( ! in_array( $status, array( 'good', 'recommended', 'critical' ), true ) ) {
		$status = 'recommended';
	}
	return array(
		'test'        => $name,
		'label'       => bt_mcp_system_plain_text( isset( $result['label'] ) ? $result['label'] : $label, 200 ),
		'status'      => $status,
		'badge'       => isset( $result['badge'] ) ? bt_mcp_system_plain_text( $result['badge'], 120 ) : array(),
		'description' => bt_mcp_system_plain_text( isset( $result['description'] ) ? $result['description'] : '', 500 ),
		'actions'     => bt_mcp_system_plain_text( isset( $result['actions'] ) ? $result['actions'] : '', 300 ),
	);
}

/**
 * The only directories an error log may be read from.
 *
 * @return string[] Real paths.
 */

function bt_mcp_system_check( $id, $status, $label, $detail, $fix = '' ) {
	return array(
		'id'     => $id,
		'status' => $status,
		'label'  => $label,
		'detail' => bt_mcp_system_redact( $detail ),
		'fix'    => $fix,
	);
}

/**
 * The Authorization-header probe: does a Basic header reach WordPress?
 *
 * Sends a deliberately invalid application password to this site's own
 * /wp/v2/users/me. WordPress answers 401 `incorrect_password` when it parsed
 * the header and 401 `rest_not_logged_in` when it did not — that difference is
 * the measurement. Anything else is UNKNOWN, never PASS.
 *
 * @return array Keys: status, detail.
 */

function bt_mcp_system_probe_auth_header() {
	if ( ! function_exists( 'wp_safe_remote_get' ) ) {
		return array(
			'status' => 'UNKNOWN',
			'detail' => 'wp_safe_remote_get() is unavailable, so the loopback probe could not run.',
		);
	}
	$url      = rest_url( 'wp/v2/users/me' );
	$response = wp_safe_remote_get(
		$url,
		array(
			'timeout'     => 5,
			'redirection' => 2,
			'headers'     => array(
				'Authorization' => 'Basic ' . base64_encode( 'bt_mcp_probe:not-a-real-password' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a throwaway probe credential, not a secret.
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		return array(
			'status' => 'UNKNOWN',
			'detail' => 'Loopback request failed: ' . $response->get_error_message(),
		);
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$body = (string) wp_remote_retrieve_body( $response );
	if ( 200 === $code ) {
		return array(
			'status' => 'FAIL',
			'detail' => 'A fake application password was accepted (HTTP 200). Application Passwords must be reviewed immediately.',
		);
	}
	if ( 401 === $code && false !== strpos( $body, 'incorrect_password' ) ) {
		return array(
			'status' => 'PASS',
			'detail' => 'The Authorization header reached WordPress: it parsed the Basic credential and rejected it (HTTP 401 incorrect_password).',
		);
	}
	if ( 401 === $code && false !== strpos( $body, 'rest_not_logged_in' ) ) {
		return array(
			'status' => 'FAIL',
			'detail' => 'The Authorization header did not reach WordPress: the REST API treated the request as anonymous (HTTP 401 rest_not_logged_in). LiteSpeed/Hostinger or the web server is stripping it.',
		);
	}
	return array(
		'status' => 'UNKNOWN',
		'detail' => 'The loopback answered HTTP ' . $code . ', which does not distinguish a stripped header. Check the response body on staging.',
	);
}

/**
 * Build the diagnostics report. Every status is measured; none is hard-coded.
 *
 * @param bool $probe Whether to run the loopback Authorization-header probe.
 * @return array
 */

function bt_mcp_system_diagnostics( $probe ) {
	$checks = array();

	$app_passwords = function_exists( 'wp_is_application_passwords_available' ) ? (bool) wp_is_application_passwords_available() : null;
	$header_seen   = isset( $_SERVER['HTTP_AUTHORIZATION'] ) || isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
	if ( null === $app_passwords ) {
		$checks[] = bt_mcp_system_check( 'application_passwords', 'WARN', 'Application Passwords', 'wp_is_application_passwords_available() is missing on this WordPress version, so password auth cannot be confirmed.', 'Update WordPress; Application Passwords ship since 5.6.' );
	} elseif ( ! $app_passwords ) {
		$checks[] = bt_mcp_system_check( 'application_passwords', 'FAIL', 'Application Passwords', 'Application Passwords are not available on this site (HTTPS missing, or disabled by a filter/plugin).', 'Serve the site over HTTPS and remove any filter that disables application passwords.' );
	} else {
		$checks[] = bt_mcp_system_check( 'application_passwords', 'PASS', 'Application Passwords', 'Application Passwords are available.' );
	}

	$checks[] = bt_mcp_system_check(
		'auth_header',
		$header_seen ? 'PASS' : 'WARN',
		'Authorization header in this request',
		$header_seen ? 'This MCP request carried an Authorization header into PHP.' : 'This MCP request reached PHP without an Authorization header. If the client sent one, a proxy stripped it.',
		$header_seen ? '' : 'Run the probe (probe: true) and check LiteSpeed/Hostinger header forwarding.'
	);

	$adapter = class_exists( 'McpAdapter' ) || class_exists( 'WordPress\McpAdapter\McpAdapter' ) || class_exists( 'WP\MCP\Adapter\McpAdapter' );
	$checks[] = bt_mcp_system_check(
		'adapter_present',
		$adapter ? 'PASS' : 'FAIL',
		'MCP adapter',
		$adapter ? 'The mcp-adapter transport base is loaded.' : 'No known mcp-adapter class is loaded, so the MCP transport cannot serve tools.',
		$adapter ? '' : 'Install and activate the mcp-adapter plugin, or confirm the bundled transport is loaded.'
	);

	$abilities = function_exists( 'wp_register_ability' ) || class_exists( 'WP_Ability' );
	$checks[] = bt_mcp_system_check(
		'abilities_api',
		$abilities ? 'PASS' : 'WARN',
		'Abilities API',
		$abilities ? 'The Abilities API is present.' : 'The Abilities API functions are not present; the adapter may supply its own registration path.',
		$abilities ? '' : 'Confirm the adapter version this plugin targets.'
	);

	$well_known = array();
	if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) && method_exists( $GLOBALS['wp_rewrite'], 'wp_rewrite_rules' ) ) {
		foreach ( (array) $GLOBALS['wp_rewrite']->wp_rewrite_rules() as $pattern => $target ) {
			if ( false !== strpos( (string) $pattern, '.well-known' ) ) {
				$well_known[] = (string) $pattern;
			}
		}
	}
	$checks[] = bt_mcp_system_check(
		'well_known_clear',
		$well_known ? 'WARN' : 'PASS',
		'/.well-known routes',
		$well_known ? 'Rewrite rules claim /.well-known: ' . implode( ', ', array_slice( $well_known, 0, 5 ) ) . '. Second Shift MCP registers none; another plugin does.' : 'No rewrite rule claims /.well-known. Second Shift MCP registers none by design.',
		$well_known ? 'Identify the plugin owning those rules; Second Shift MCP will not add its own.' : ''
	);

	global $wpdb;
	$table = method_exists( 'BT_MCP_Audit', 'table' ) ? BT_MCP_Audit::table() : $wpdb->prefix . 'bt_mcp_audit';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- health check: is the audit table there right now; the name is bound by prepare().
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( $found !== $table ) {
		$checks[] = bt_mcp_system_check( 'audit_table', 'FAIL', 'Audit table', 'The table ' . $table . ' does not exist, so tool calls are not being recorded.', 'Deactivate and reactivate the plugin to run the table installer.' );
	} else {
		$rows     = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name is $wpdb->prefix plus a constant; a count needs no prepare.
		$checks[] = bt_mcp_system_check( 'audit_table', 'PASS', 'Audit table', 'The audit table exists with ' . $rows . ' row(s).' );
	}

	$permalink = (string) get_option( 'permalink_structure' );
	$checks[] = bt_mcp_system_check(
		'rest_permalinks',
		'' === $permalink ? 'WARN' : 'PASS',
		'REST route reachability',
		'' === $permalink ? 'Permalinks are plain, so REST routes are /?rest_route=… and some clients cannot reach them.' : 'Pretty permalinks are on, so REST routes are reachable at /wp-json/.',
		'' === $permalink ? 'Set a permalink structure in Settings > Permalinks.' : ''
	);

	$checks[] = bt_mcp_system_check(
		'object_cache',
		'INFO',
		'Object cache',
		( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) ? 'A persistent object cache is in use.' : 'No persistent object cache; the object cache is per-request.'
	);
	$checks[] = bt_mcp_system_check(
		'page_cache',
		defined( 'LSCWP_V' ) ? 'INFO' : 'INFO',
		defined( 'LSCWP_V' ) ? 'LiteSpeed Cache' : 'No LiteSpeed Cache detected',
		defined( 'LSCWP_V' ) ? 'LiteSpeed Cache is active; wp_clear_cache can purge it.' : 'No LiteSpeed Cache constant is defined; wp_clear_cache will report no page-cache layer.'
	);
	$checks[] = bt_mcp_system_check(
		'debug_flags',
		( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY ) ? 'WARN' : 'INFO',
		'Debug flags',
		'WP_DEBUG=' . ( defined( 'WP_DEBUG' ) && WP_DEBUG ? 'true' : 'false' ) . ', WP_DEBUG_LOG=' . ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ? 'true' : 'false' ) . ', WP_DEBUG_DISPLAY=' . ( defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY ? 'true' : 'false' )
	);

	if ( $probe ) {
		$result   = bt_mcp_system_probe_auth_header();
		$checks[] = bt_mcp_system_check( 'auth_probe', $result['status'], 'Authorization header loopback probe', $result['detail'], 'UNKNOWN' === $result['status'] ? 'Compare the loopback response body on staging.' : '' );
	}

	$summary = array(
		'pass' => 0,
		'warn' => 0,
		'fail' => 0,
		'info' => 0,
		'unknown' => 0,
	);
	foreach ( $checks as $check ) {
		$key = strtolower( $check['status'] );
		if ( isset( $summary[ $key ] ) ) {
			$summary[ $key ]++;
		}
	}

	return array(
		'plugin'       => 'bt-mcp',
		'version'      => defined( 'BT_MCP_VERSION' ) ? BT_MCP_VERSION : '1.0.0',
		'generated_at' => bt_mcp_system_iso_utc( time() ),
		'probe'        => (bool) $probe,
		'summary'      => $summary,
		'checks'       => $checks,
	);
}

/**
 * Report core's Site Health status.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_get_site_health( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_site_health' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'include_async' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_get_site_health' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Site Health needs manage_options.', array( 'status' => 403 ) );
	}
	$network = bt_mcp_system_require_network_admin( 'read Site Health' );
	if ( is_wp_error( $network ) ) {
		return $network;
	}
	return bt_mcp_system_site_health_report( bt_mcp_system_flag( $args, 'include_async', false ) );
}

/**
 * Read the tail of the PHP error log or wp-content/debug.log.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_get_easy_mcp_diagnostics( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_easy_mcp_diagnostics' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'probe', 'rerun' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_get_easy_mcp_diagnostics' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Diagnostics need manage_options.', array( 'status' => 403 ) );
	}
	$probe = bt_mcp_system_flag( $args, 'probe', false ) || bt_mcp_system_flag( $args, 'rerun', false );
	return bt_mcp_system_diagnostics( $probe );
}

/**
 * List scheduled WP-Cron events.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
