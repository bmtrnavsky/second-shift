<?php
/**
 * BT-MCP system-domain helpers shared by the cache, site-health and meta
 * handler files (PORT-PLAN section 3: cross-file helpers live in their own
 * file, require_once'd from the dependent handler, never in handler_map).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/class-text-redactor.php — the redaction patterns for
 * URL credentials, Bearer/Basic tokens, JWTs, define() secrets, key=value
 * secrets and long mixed-case blobs, plus the recursive redact_value() walk
 * with a sensitive-key pattern and a depth cap.
 * easy-mcp-ai/includes/tools/site-health/class-site-health-guard.php —
 * require_network_admin_on_multisite(), flag(), iso_utc() and display_path()
 * (a path is shown relative to ABSPATH, or by file name only).
 * easy-mcp-ai/includes/tools/site-health/class-list-cron-events.php —
 * the _get_cron_array() walk that skips malformed keys and keeps the instance
 * key, schedule and stored arguments.
 *
 * Rewritten, not copied: Easy's guard throws RuntimeException and its tools
 * translate that into MCP errors in a base class BT-MCP does not have; here
 * every helper returns true|WP_Error so the handler returns it directly. The
 * redactor is a bounded port (no filter hooks, explicit byte caps) because
 * every caller here is returning text a client will read.
 *
 * No tool is defined in this file and no hook is registered at load.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_SYSTEM_MAX_URLS' ) ) {
	define( 'BT_MCP_SYSTEM_MAX_URLS', 50 );
}
if ( ! defined( 'BT_MCP_SYSTEM_MAX_POST_URLS' ) ) {
	define( 'BT_MCP_SYSTEM_MAX_POST_URLS', 100 );
}
if ( ! defined( 'BT_MCP_SYSTEM_CACHE_COOLDOWN' ) ) {
	define( 'BT_MCP_SYSTEM_CACHE_COOLDOWN', 300 );
}
if ( ! defined( 'BT_MCP_SYSTEM_LOG_MAX_LINES' ) ) {
	define( 'BT_MCP_SYSTEM_LOG_MAX_LINES', 1000 );
}
if ( ! defined( 'BT_MCP_SYSTEM_LOG_MAX_LINE_BYTES' ) ) {
	define( 'BT_MCP_SYSTEM_LOG_MAX_LINE_BYTES', 4096 );
}
if ( ! defined( 'BT_MCP_SYSTEM_LOG_SCAN_BYTES' ) ) {
	define( 'BT_MCP_SYSTEM_LOG_SCAN_BYTES', 16777216 );
}
if ( ! defined( 'BT_MCP_SYSTEM_LOG_RESPONSE_BYTES' ) ) {
	define( 'BT_MCP_SYSTEM_LOG_RESPONSE_BYTES', 65536 );
}
if ( ! defined( 'BT_MCP_SYSTEM_CRON_MAX' ) ) {
	define( 'BT_MCP_SYSTEM_CRON_MAX', 500 );
}
if ( ! defined( 'BT_MCP_SYSTEM_CRON_OUTPUT_BYTES' ) ) {
	define( 'BT_MCP_SYSTEM_CRON_OUTPUT_BYTES', 16384 );
}
if ( ! defined( 'BT_MCP_SYSTEM_AUDIT_MAX' ) ) {
	define( 'BT_MCP_SYSTEM_AUDIT_MAX', 200 );
}
if ( ! defined( 'BT_MCP_SYSTEM_FEEDBACK_MAX' ) ) {
	define( 'BT_MCP_SYSTEM_FEEDBACK_MAX', 2000 );
}

/**
 * Argument names outside a tool's contract, so they are refused by name
 * instead of silently ignored (PORT-PLAN section 3, B1-B6 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_system_unknown_args( $args, $allowed ) {
	return bt_mcp_unknown_args( $args, $allowed );
}

/**
 * Refuse a request that carries argument names the tool does not implement.
 *
 * This is what keeps a client from believing it set `path`, `force` or
 * `include_cdn` on a tool that ignores the name.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @param string   $tool    Tool name, for the message.
 * @return true|WP_Error
 */
function bt_mcp_system_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool, 'accepts', array(), '', 'no arguments' );
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when the argument is absent or unparseable.
 * @return bool
 */
function bt_mcp_system_flag( $args, $key, $default = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		return (bool) $default;
	}
	$value = $args[ $key ];
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		return 0.0 !== (float) $value;
	}
	if ( is_string( $value ) ) {
		$normalized = strtolower( trim( $value ) );
		if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $normalized, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
	}
	return (bool) $default;
}

/**
 * Whole-number argument inside a range, or null when it is not one.
 *
 * Rejects "12.5" and "12abc" rather than silently truncating, because both
 * are client bugs worth surfacing (Easy's offset parsing does the same).
 *
 * @param mixed $value Raw value.
 * @return int|null
 */
function bt_mcp_system_whole_number( $value ) {
	if ( is_int( $value ) ) {
		return $value;
	}
	if ( is_float( $value ) && floor( $value ) === $value ) {
		return (int) $value;
	}
	if ( is_string( $value ) && '' !== trim( $value ) && preg_match( '/^-?\d+$/', trim( $value ) ) ) {
		return (int) trim( $value );
	}
	return null;
}

/**
 * Clamp an integer argument into a range.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param int    $default Value when absent.
 * @param int    $min     Minimum.
 * @param int    $max     Maximum.
 * @return int
 */
function bt_mcp_system_bounded_int( $args, $key, $default, $min, $max ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		$value = (int) $default;
	} else {
		$parsed = bt_mcp_system_whole_number( $args[ $key ] );
		$value  = null === $parsed ? (int) $default : $parsed;
	}
	return max( (int) $min, min( (int) $max, (int) $value ) );
}

/**
 * ISO 8601 UTC timestamp, or null when the value is not a timestamp.
 *
 * @param mixed $timestamp Value.
 * @return string|null
 */
function bt_mcp_system_iso_utc( $timestamp ) {
	if ( null === $timestamp || false === $timestamp || ! is_numeric( $timestamp ) ) {
		return null;
	}
	return gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp );
}

/**
 * A filesystem path safe to show a client: relative to ABSPATH when it is
 * inside it, otherwise the file name only. Never the absolute host path.
 *
 * @param string $path Path.
 * @return string
 */
function bt_mcp_system_display_path( $path ) {
	$path = str_replace( '\\', '/', (string) $path );
	$root = rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) . '/';
	if ( '' !== $root && '/' !== $root && 0 === strpos( $path, $root ) ) {
		return substr( $path, strlen( $root ) );
	}
	return basename( $path );
}

/**
 * On a multisite network, only a super admin may touch server-wide state.
 *
 * The PHP error log, the cron array and a whole-site purge are shared by every
 * site on the network, so a site administrator is not enough.
 *
 * @param string $what Human-readable action, e.g. 'read the PHP error log'.
 * @return true|WP_Error
 */
function bt_mcp_system_require_network_admin( $what ) {
	if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return true;
	}
	if ( function_exists( 'is_super_admin' ) && is_super_admin() && current_user_can( 'manage_network_options' ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_network_admin_only',
		'On a multisite network only a network administrator (super admin) can ' . $what . ', because it affects every site on the network.',
		array( 'status' => 403 )
	);
}

/**
 * Strip markup from core's HTML-bearing strings and cap the length.
 *
 * @param mixed $text Value.
 * @param int   $max  Maximum characters.
 * @return string
 */
function bt_mcp_system_plain_text( $text, $max = 500 ) {
	if ( ! is_scalar( $text ) ) {
		return '';
	}
	$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) $text ) : strip_tags( (string) $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback only.
	$text = trim( preg_replace( '/\s+/', ' ', $text ) );
	if ( $max > 0 && strlen( $text ) > $max ) {
		$text = substr( $text, 0, $max ) . '…';
	}
	return $text;
}

/**
 * Redact secret-shaped text. Port of Easy's Text_Redactor::redact().
 *
 * The patterns are deliberately ordered from most specific (URL credentials,
 * Authorization headers, JWTs) to most general (key=value pairs, long mixed
 * blobs), so a secret caught early is not re-matched later.
 *
 * @param mixed $text Text.
 * @return string
 */
function bt_mcp_system_redact( $text ) {
	if ( ! is_string( $text ) || '' === $text ) {
		return is_string( $text ) ? $text : '';
	}

	$mask = '[REDACTED]';

	$text = preg_replace( '#\b([a-z][a-z0-9+.\-]*://)[^/\s:@]+:[^/\s@]*@#i', '$1' . $mask . '@', $text );
	$text = preg_replace( '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/i', '$1 ' . $mask, $text );
	$text = preg_replace( '/\beyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}/', $mask, $text );
	$text = preg_replace(
		'/(define\s*\(\s*[\'"][A-Z0-9_]*(?:KEY|SALT|PASSWORD|SECRET|TOKEN)[A-Z0-9_]*[\'"]\s*,\s*)([\'"])(?:(?!\2).)*\2/',
		'$1$2' . $mask . '$2',
		$text
	);
	$text = preg_replace(
		'/(?<![A-Za-z0-9])((?:password|passwd|pass|pwd|secret|client_secret|token|access_token|refresh_token|api[_\-]?key|apikey|auth_key|private_key)[\'"\]]?\s*(?:=>|[=:])\s*[\'"]?)([^\s"\'&,;<>]+)/i',
		'$1' . $mask,
		$text
	);

	return (string) preg_replace_callback(
		'/\S{32,}/',
		static function ( $match ) use ( $mask ) {
			$token = $match[0];
			if ( false !== strpos( $token, $mask ) ) {
				return $token;
			}
			if ( preg_match( '/[a-z]/', $token ) && preg_match( '/[A-Z]/', $token ) && preg_match( '/[0-9]/', $token )
				&& preg_match( '/[!@#$^*()\[\]{}<>~+|,;`]/', $token ) ) {
				return $mask;
			}
			// Plain hex / base64url-ish keys (no symbols) are still secret-shaped
			// when long: 32+ hex chars, or 32+ alphanumerics mixing letters and digits.
			if ( preg_match( '/^[A-Fa-f0-9]{32,}$/', $token ) ) {
				return $mask;
			}
			if ( preg_match( '/^[A-Za-z0-9_\-]{32,}$/', $token ) && preg_match( '/[0-9]/', $token ) && preg_match( '/[A-Za-z]/', $token ) ) {
				return $mask;
			}
			return $token;
		},
		$text
	);
}

/**
 * Recursively redact a value (arrays by key, objects by class name).
 *
 * @param mixed  $value Value.
 * @param string $key   Key of the value in its parent, for the sensitive-name test.
 * @param int    $depth Recursion depth.
 * @return mixed
 */
function bt_mcp_system_redact_value( $value, $key = '', $depth = 0 ) {
	if ( '' !== (string) $key && ! is_int( $key ) && bt_mcp_is_secret_key( (string) $key ) ) {
		return '[REDACTED]';
	}
	if ( is_array( $value ) ) {
		if ( $depth >= 8 ) {
			return '[REDACTED]';
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = bt_mcp_system_redact_value( $v, $k, $depth + 1 );
		}
		return $out;
	}
	if ( is_object( $value ) ) {
		return '[object ' . get_class( $value ) . ']';
	}
	if ( is_string( $value ) ) {
		return bt_mcp_system_redact( $value );
	}
	return $value;
}

/**
 * Mask the host part of an IP address so the audit tool can report "same
 * network" without shipping a full address (PORT-PLAN P-8 / N-6 pending).
 *
 * @param string $ip IP address.
 * @return string
 */
function bt_mcp_system_mask_ip( $ip ) {
	$ip = trim( (string) $ip );
	if ( '' === $ip ) {
		return '';
	}
	if ( false !== strpos( $ip, ':' ) ) {
		$parts = explode( ':', $ip );
		$parts[ count( $parts ) - 1 ] = 'x';
		return implode( ':', $parts );
	}
	$parts = explode( '.', $ip );
	if ( 4 === count( $parts ) ) {
		$parts[3] = 'x';
		return implode( '.', $parts );
	}
	return 'x';
}

/**
 * Cron rows from _get_cron_array(), soonest first, malformed keys skipped.
 *
 * @return array[] Each: timestamp, hook, key, schedule (string|false), interval, args.
 */
function bt_mcp_system_cron_events() {
	$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
	if ( ! is_array( $crons ) ) {
		return array();
	}
	$rows = array();
	foreach ( $crons as $timestamp => $hooks ) {
		if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
			continue;
		}
		foreach ( $hooks as $hook => $instances ) {
			if ( ! is_array( $instances ) ) {
				continue;
			}
			foreach ( $instances as $key => $event ) {
				if ( ! is_array( $event ) ) {
					continue;
				}
				$rows[] = array(
					'timestamp' => (int) $timestamp,
					'hook'      => (string) $hook,
					'key'       => (string) $key,
					'schedule'  => ! empty( $event['schedule'] ) && is_string( $event['schedule'] ) ? $event['schedule'] : false,
					'interval'  => isset( $event['interval'] ) ? (int) $event['interval'] : 0,
					'args'      => isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array(),
				);
			}
		}
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return $a['timestamp'] <=> $b['timestamp'];
		}
	);
	return $rows;
}

/**
 * Describe a cron schedule by its registered interval.
 *
 * @param string|false $schedule Schedule name.
 * @param int          $interval Stored interval.
 * @return array|null Null for a one-off event.
 */
function bt_mcp_system_schedule( $schedule, $interval ) {
	if ( false === $schedule || '' === (string) $schedule ) {
		return null;
	}
	$all     = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
	$known   = isset( $all[ $schedule ] ) && is_array( $all[ $schedule ] );
	$seconds = $known && isset( $all[ $schedule ]['interval'] ) ? (int) $all[ $schedule ]['interval'] : (int) $interval;
	return array(
		'name'                    => (string) $schedule,
		'interval_seconds'        => $seconds,
		'stored_interval_seconds' => (int) $interval,
		'display'                 => $known && isset( $all[ $schedule ]['display'] ) ? (string) $all[ $schedule ]['display'] : null,
		'registered'              => $known,
	);
}
