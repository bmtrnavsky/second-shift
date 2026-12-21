<?php
/**
 * BT-MCP error-log and cron handlers (3 tools): wp_get_error_log,
 * wp_list_cron_events, wp_run_cron_event.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/site-health/class-get-error-log.php — resolving
 * the log from `error_log` or wp-content/debug.log and nothing else, refusing
 * syslog/stream wrappers/relative paths, the reverse chunked tail read with a
 * scan cap, the 4 KB line cap, the 64 KB response cap, `grep` applied after
 * redaction, and the {path_source,path,size_bytes,modified,lines,returned,
 * truncated,scanned_bytes} envelope with `reason` when no log exists.
 * easy-mcp-ai/includes/tools/site-health/class-list-cron-events.php — limit /
 * offset / hook filter, soonest-first order, overdue > 1 hour, the registered
 * schedule description, malformed cron keys reported instead of listed, and
 * redacted stored arguments.
 * easy-mcp-ai/includes/tools/site-health/class-run-cron-event.php — only a
 * hook that is actually scheduled may run, the instance key (md5 of the stored
 * args), ambiguity refusal listing the keys, reschedule-then-unschedule before
 * firing, the callback running as user 0 with `wp_doing_cron`, output capture
 * with a 16 KB cap, and a caught exception reported as `error` instead of a
 * 500.
 *
 * Rewritten, not copied: Easy's log reader trusts `error_log` wherever it
 * points. That is the defect PORT-PLAN B7 flags — on a shared host the ini
 * value can name any file the PHP user can read, including another site's
 * config. Here the ini path is read only when its realpath is inside an
 * allowlist (WP_CONTENT_DIR, ABSPATH, plus the `bt_mcp_error_log_roots`
 * filter); anything else is refused with a note and the debug.log fallback is
 * used. No `path` argument exists at all: a request that sends one is refused
 * by name. The response never contains an absolute host path.
 *
 * Danger: wp_run_cron_event is catalog-dangerous and pinned to the single admin
 * user. It runs a hook's callbacks with the STORED arguments — never arguments
 * from the request — after removing the due instance, so a run cannot be
 * replayed and cannot fire with attacker-chosen data.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';

function bt_mcp_system_log_roots() {
	$roots = array( WP_CONTENT_DIR, ABSPATH );
	$roots = apply_filters( 'bt_mcp_error_log_roots', $roots );
	$out   = array();
	foreach ( (array) $roots as $root ) {
		$real = realpath( (string) $root );
		if ( false !== $real && is_dir( $real ) ) {
			$out[] = $real;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Whether a real path sits inside one of the allowed roots.
 *
 * @param string   $path  Real path of the file.
 * @param string[] $roots Real paths of the roots.
 * @return bool
 */

function bt_mcp_system_path_within( $path, $roots ) {
	$path    = str_replace( '\\', '/', (string) $path );
	$windows = defined( 'PHP_OS_FAMILY' ) && 'Windows' === PHP_OS_FAMILY;
	$needle  = $windows ? strtolower( $path ) : $path;
	foreach ( $roots as $root ) {
		$root   = rtrim( str_replace( '\\', '/', (string) $root ), '/' ) . '/';
		$prefix = $windows ? strtolower( $root ) : $root;
		if ( 0 === strpos( $needle, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Resolve the log file to read. No request-supplied path is accepted; the
 * allowlist is the whole point of this helper.
 *
 * @param string $source auto|php|debug.
 * @return array Keys: path (string|null), source (string|null), reason, note.
 */

function bt_mcp_system_resolve_log( $source ) {
	$roots = bt_mcp_system_log_roots();
	$note  = '';
	$ini   = ini_get( 'error_log' );

	$debug_path = '';
	$debug_real = realpath( WP_CONTENT_DIR . '/debug.log' );
	if ( false !== $debug_real && is_file( $debug_real ) && is_readable( $debug_real ) && bt_mcp_system_path_within( $debug_real, $roots ) ) {
		$debug_path = $debug_real;
	}

	$ini_path = '';
	if ( in_array( $source, array( 'auto', 'php' ), true ) ) {
		$ini = is_string( $ini ) ? trim( $ini ) : '';
		if ( '' === $ini ) {
			$note = 'PHP error_log is not set.';
		} elseif ( 0 === strcasecmp( $ini, 'syslog' ) ) {
			$note = 'PHP error_log is syslog, not a file.';
		} elseif ( preg_match( '#^[A-Za-z][A-Za-z0-9+.\-]*://#', $ini ) ) {
			$note = 'PHP error_log is a stream wrapper, not a file.';
		} elseif ( ! preg_match( '#^([A-Za-z]:[\\\\/]|/)#', $ini ) ) {
			$note = 'PHP error_log is not an absolute path.';
		} elseif ( preg_match( '#(^|[\\\\/])\.\.([\\\\/]|$)#', $ini ) ) {
			$note = 'PHP error_log contains a ".." segment.';
		} else {
			$real = realpath( $ini );
			if ( false === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
				$note = 'PHP error_log is set but is not a readable regular file.';
			} elseif ( ! bt_mcp_system_path_within( $real, $roots ) ) {
				$note = 'PHP error_log points outside the allowed roots, so it was not read.';
			} else {
				$ini_path = $real;
			}
		}
	}

	if ( 'php' === $source ) {
		if ( '' !== $ini_path ) {
			return array(
				'path'   => $ini_path,
				'source' => 'error_log ini',
				'reason' => '',
				'note'   => '',
			);
		}
		return array(
			'path'   => null,
			'source' => null,
			'reason' => 'The PHP error log cannot be read: ' . ( '' !== $note ? $note : 'it is not configured.' ),
			'note'   => '',
		);
	}

	if ( '' !== $ini_path ) {
		return array(
			'path'   => $ini_path,
			'source' => 'error_log ini',
			'reason' => '',
			'note'   => '',
		);
	}

	if ( 'debug' !== $source && '' !== $debug_path ) {
		return array(
			'path'   => $debug_path,
			'source' => 'wp-content/debug.log',
			'reason' => '',
			'note'   => ( '' !== $note ? $note . ' Fell back to wp-content/debug.log.' : '' ),
		);
	}
	if ( 'debug' === $source && '' !== $debug_path ) {
		return array(
			'path'   => $debug_path,
			'source' => 'wp-content/debug.log',
			'reason' => '',
			'note'   => '',
		);
	}

	$reason = 'auto' === $source
		? 'No readable error log: ' . ( '' !== $note ? $note : 'PHP error_log is not set' ) . ' and wp-content/debug.log does not exist or is not readable.'
		: 'wp-content/debug.log does not exist or is not readable.';
	return array(
		'path'   => null,
		'source' => null,
		'reason' => $reason,
		'note'   => '',
	);
}

/**
 * Last matching lines of a log, newest last, with a bounded scan and response.
 *
 * @param string $path  Absolute path (already allowlisted).
 * @param int    $want  Lines wanted.
 * @param string $grep  Plain case-insensitive filter, applied after redaction.
 * @return array Keys: lines, truncated, scanned_bytes, error.
 */

function bt_mcp_system_log_tail( $path, $want, $grep ) {
	$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( false === $fh ) {
		return array(
			'lines'         => array(),
			'truncated'     => false,
			'scanned_bytes' => 0,
			'error'         => 'The log file could not be opened for reading.',
		);
	}

	fseek( $fh, 0, SEEK_END );
	$pos     = (int) ftell( $fh );
	$buffer  = '';
	$lines   = array();
	$bytes   = 0;
	$scanned = 0;
	$cut     = false;

	while ( $pos > 0 && count( $lines ) < $want ) {
		if ( $scanned >= BT_MCP_SYSTEM_LOG_SCAN_BYTES ) {
			$cut = true;
			break;
		}
		$size = (int) min( 65536, $pos );
		$pos -= $size;
		fseek( $fh, $pos );
		$chunk = (string) fread( $fh, $size ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$scanned += $size;
		$buffer   = $chunk . $buffer;

		$parts  = explode( "\n", $buffer );
		$buffer = (string) array_shift( $parts );
		for ( $i = count( $parts ) - 1; $i >= 0; $i-- ) {
			$line = bt_mcp_system_log_line( $parts[ $i ], $grep );
			if ( null === $line ) {
				continue;
			}
			$cost = strlen( $line ) + 10;
			if ( $bytes + $cost > BT_MCP_SYSTEM_LOG_RESPONSE_BYTES ) {
				$cut = true;
				break 2;
			}
			$lines[] = $line;
			$bytes  += $cost;
			if ( count( $lines ) >= $want ) {
				break;
			}
		}
	}
	if ( ! $cut && count( $lines ) < $want && '' !== $buffer ) {
		$line = bt_mcp_system_log_line( $buffer, $grep );
		if ( null !== $line && $bytes + strlen( $line ) + 10 <= BT_MCP_SYSTEM_LOG_RESPONSE_BYTES ) {
			$lines[] = $line;
		}
	}
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	return array(
		'lines'         => array_reverse( $lines ),
		'truncated'     => $cut,
		'scanned_bytes' => $scanned,
		'error'         => '',
	);
}

/**
 * Normalise one log line: strip CR, cap bytes, validate UTF-8, redact, grep.
 *
 * @param string $line Raw line.
 * @param string $grep Plain filter.
 * @return string|null Null when the line is empty or filtered out.
 */

function bt_mcp_system_log_line( $line, $grep ) {
	$line = rtrim( (string) $line, "\r" );
	if ( '' === trim( $line ) ) {
		return null;
	}
	// Redact BEFORE cutting, so a secret straddling the cut cannot leak a prefix.
	// A hard pre-cut keeps the regex passes bounded on pathological lines.
	if ( strlen( $line ) > 65536 ) {
		$line = substr( $line, 0, 65536 );
	}
	if ( function_exists( 'wp_check_invalid_utf8' ) ) {
		$line = wp_check_invalid_utf8( $line, true );
	}
	$line = bt_mcp_system_redact( $line );
	// Do not hand out the server's absolute paths (stack traces, "in /home/x/file.php").
	$roots = array();
	if ( defined( 'ABSPATH' ) ) {
		$roots[ rtrim( str_replace( '\\', '/', (string) ABSPATH ), '/' ) ] = '[abspath]';
	}
	if ( defined( 'WP_CONTENT_DIR' ) ) {
		$roots[ rtrim( str_replace( '\\', '/', (string) WP_CONTENT_DIR ), '/' ) ] = '[wp-content]';
	}
	// Longest first so wp-content (usually inside ABSPATH) wins.
	uksort(
		$roots,
		static function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		}
	);
	foreach ( $roots as $root => $label ) {
		if ( '' === $root ) {
			continue;
		}
		$line = str_replace( $root, $label, $line );
		$line = str_replace( str_replace( '/', '\\', $root ), $label, $line );
	}
	if ( strlen( $line ) > BT_MCP_SYSTEM_LOG_MAX_LINE_BYTES ) {
		$line = substr( $line, 0, BT_MCP_SYSTEM_LOG_MAX_LINE_BYTES );
		// Drop a trailing partial token: a half-cut value is not a safe prefix.
		$sp = strrpos( substr( $line, -128 ), ' ' );
		if ( false !== $sp ) {
			$line = substr( $line, 0, strlen( $line ) - 128 + $sp );
		}
		$line .= ' […line truncated]';
	}
	if ( '' !== $grep && false === stripos( $line, $grep ) ) {
		return null;
	}
	return $line;
}

/**
 * One diagnostics check row.
 *
 * @param string $id     Check id.
 * @param string $status PASS|WARN|FAIL|INFO|UNKNOWN.
 * @param string $label  Label.
 * @param string $detail Measured detail.
 * @param string $fix    What to change when it is not PASS.
 * @return array
 */

function bt_mcp_handle_wp_get_error_log( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_error_log' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'The error log needs manage_options.', array( 'status' => 403 ) );
	}

	$args    = (array) $args;
	$allowed = array( 'lines', 'grep', 'source' );
	$unknown = bt_mcp_system_unknown_args( $args, $allowed );
	if ( $unknown ) {
		// A path/file/log_path argument is refused by name, with the allowlist.
		$asked_path = array_intersect( $unknown, array( 'path', 'file', 'log_path', 'log', 'filename' ) );
		if ( $asked_path ) {
			return new WP_Error(
				'bt_mcp_path_not_allowed',
				'wp_get_error_log reads only allowlisted logs: the PHP error_log path when it resolves inside WordPress\'s own directories, or wp-content/debug.log. It never reads a path from the request.',
				array(
					'status'  => 400,
					'refused' => array_values( $asked_path ),
				)
			);
		}
		return bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_get_error_log' );
	}

	$network = bt_mcp_system_require_network_admin( 'read the PHP error log' );
	if ( is_wp_error( $network ) ) {
		return $network;
	}

	$source = isset( $args['source'] ) && is_string( $args['source'] ) ? strtolower( trim( $args['source'] ) ) : 'auto';
	if ( ! in_array( $source, array( 'auto', 'php', 'debug' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'source must be auto, php or debug.', array( 'status' => 400 ) );
	}
	$lines = bt_mcp_system_bounded_int( $args, 'lines', 100, 1, BT_MCP_SYSTEM_LOG_MAX_LINES );
	$grep  = '';
	if ( isset( $args['grep'] ) && is_scalar( $args['grep'] ) ) {
		$grep = trim( (string) $args['grep'] );
		if ( strlen( $grep ) > 200 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'grep accepts at most 200 characters.', array( 'status' => 400 ) );
		}
	}

	$resolved = bt_mcp_system_resolve_log( $source );
	if ( null === $resolved['path'] ) {
		return array(
			'path_source' => null,
			'reason'      => $resolved['reason'],
			'lines'       => array(),
			'returned'    => 0,
			'truncated'   => false,
		);
	}

	$tail = bt_mcp_system_log_tail( $resolved['path'], $lines, $grep );
	$size = @filesize( $resolved['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$mod  = @filemtime( $resolved['path'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

	$result = array(
		'path_source'   => $resolved['source'],
		'path'          => bt_mcp_system_display_path( $resolved['path'] ),
		'size_bytes'    => false === $size ? null : (int) $size,
		'modified'      => bt_mcp_system_iso_utc( $mod ),
		'lines'         => $tail['lines'],
		'returned'      => count( $tail['lines'] ),
		'truncated'     => (bool) $tail['truncated'],
		'scanned_bytes' => (int) $tail['scanned_bytes'],
	);
	if ( '' !== $tail['error'] ) {
		$result['reason'] = $tail['error'];
	}
	if ( '' !== $grep ) {
		$result['grep'] = $grep;
	}
	if ( '' !== $resolved['note'] ) {
		$result['note'] = $resolved['note'];
	}
	return $result;
}

/**
 * BT-MCP's own preflight diagnostics.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_list_cron_events( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_cron_events' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'hook', 'limit', 'offset' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_list_cron_events' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Cron events need manage_options.', array( 'status' => 403 ) );
	}
	$network = bt_mcp_system_require_network_admin( 'list scheduled cron events' );
	if ( is_wp_error( $network ) ) {
		return $network;
	}

	$limit  = bt_mcp_system_bounded_int( $args, 'limit', 50, 1, BT_MCP_SYSTEM_CRON_MAX );
	$offset = 0;
	if ( array_key_exists( 'offset', $args ) && null !== $args['offset'] && '' !== $args['offset'] ) {
		$parsed = bt_mcp_system_whole_number( $args['offset'] );
		if ( null === $parsed || $parsed < 0 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'offset must be a whole number of 0 or more.', array( 'status' => 400 ) );
		}
		$offset = $parsed;
	}
	$filter = '';
	if ( isset( $args['hook'] ) && is_scalar( $args['hook'] ) ) {
		$filter = trim( (string) $args['hook'] );
		if ( strlen( $filter ) > 100 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'hook filter accepts at most 100 characters.', array( 'status' => 400 ) );
		}
	}

	$now     = time();
	$events  = array();
	$total   = 0;
	$overdue = 0;
	foreach ( bt_mcp_system_cron_events() as $event ) {
		if ( '' !== $filter && false === stripos( $event['hook'], $filter ) ) {
			continue;
		}
		++$total;
		$is_overdue = $event['timestamp'] < ( $now - 3600 );
		if ( $is_overdue ) {
			++$overdue;
		}
		if ( $total <= $offset || count( $events ) >= $limit ) {
			continue;
		}
		$events[] = array(
			'hook'              => $event['hook'],
			'key'               => $event['key'],
			'next_run'          => bt_mcp_system_iso_utc( $event['timestamp'] ),
			'seconds_until_run' => $event['timestamp'] - $now,
			'overdue'           => $is_overdue,
			'schedule'          => bt_mcp_system_schedule( $event['schedule'], $event['interval'] ),
			'args'              => bt_mcp_system_redact_value( $event['args'] ),
		);
	}

	$crons     = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
	$malformed = array();
	foreach ( is_array( $crons ) ? array_keys( $crons ) : array() as $key ) {
		if ( is_string( $key ) && 'version' !== $key ) {
			$malformed[] = $key;
		}
	}

	$result = array(
		'events'               => $events,
		'total'                => $total,
		'returned'             => count( $events ),
		'offset'               => $offset,
		'overdue_count'        => $overdue,
		'malformed_timestamps' => array_slice( $malformed, 0, 50 ),
		'cron_disabled'        => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		'now'                  => bt_mcp_system_iso_utc( $now ),
	);
	if ( count( $malformed ) > 50 ) {
		$result['malformed_timestamps_more'] = count( $malformed ) - 50;
	}
	return $result;
}

/**
 * Run one scheduled cron event now, with its stored arguments.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_run_cron_event( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_run_cron_event' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'hook', 'key', 'args' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_run_cron_event' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot run cron events.', array( 'status' => 403 ) );
	}
	$network = bt_mcp_system_require_network_admin( 'run cron events' );
	if ( is_wp_error( $network ) ) {
		return $network;
	}

	if ( ! isset( $args['hook'] ) || ! is_string( $args['hook'] ) || '' === trim( $args['hook'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'hook is required: the exact name of a scheduled event from wp_list_cron_events.', array( 'status' => 400 ) );
	}
	$hook = trim( $args['hook'] );
	if ( strlen( $hook ) > 200 || preg_match( '/[\x00-\x1f\x7f]/', $hook ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'hook must be at most 200 characters with no control characters.', array( 'status' => 400 ) );
	}
	if ( 0 === strpos( $hook, 'bt_mcp_' ) ) {
		return new WP_Error( 'bt_mcp_own_hook', 'Refused: ' . $hook . ' belongs to Second Shift MCP (the audit prune). Its schedule runs on its own.', array( 'status' => 400 ) );
	}

	$matches = array();
	foreach ( bt_mcp_system_cron_events() as $event ) {
		if ( $event['hook'] === $hook ) {
			$matches[] = $event;
		}
	}
	if ( ! $matches ) {
		return new WP_Error( 'bt_mcp_not_scheduled', 'No scheduled event for hook ' . $hook . '. Only a scheduled event can be run; see wp_list_cron_events.', array( 'status' => 404 ) );
	}

	$wanted = null;
	if ( isset( $args['key'] ) && is_scalar( $args['key'] ) && '' !== (string) $args['key'] ) {
		$wanted = (string) $args['key'];
	} elseif ( array_key_exists( 'args', $args ) && null !== $args['args'] ) {
		if ( ! is_array( $args['args'] ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'args must be an array when given.', array( 'status' => 400 ) );
		}
		$wanted = md5( serialize( $args['args'] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- core's own cron key is md5(serialize(args)).
	}
	if ( null !== $wanted ) {
		$matches = array_values(
			array_filter(
				$matches,
				static function ( $event ) use ( $wanted ) {
					return $event['key'] === $wanted;
				}
			)
		);
		if ( ! $matches ) {
			return new WP_Error( 'bt_mcp_cron_no_instance', 'Hook ' . $hook . ' has no scheduled instance with that key or argument set. Use the key from wp_list_cron_events.', array( 'status' => 400 ) );
		}
	}

	if ( count( array_unique( array_column( $matches, 'key' ) ) ) > 1 ) {
		$list = array();
		foreach ( $matches as $event ) {
			$list[] = $event['key'] . ' (args ' . wp_json_encode( bt_mcp_system_redact_value( $event['args'] ) ) . ', next run ' . bt_mcp_system_iso_utc( $event['timestamp'] ) . ')';
		}
		return new WP_Error(
			'bt_mcp_cron_ambiguous',
			'Hook ' . $hook . ' is scheduled ' . count( $matches ) . ' times with different arguments; pass key to choose one: ' . implode( '; ', $list ),
			array( 'status' => 400 )
		);
	}

	$event = $matches[0];
	$stored = $event['args'];
	$ts     = (int) $event['timestamp'];

	if ( false !== $event['schedule'] ) {
		$rescheduled = wp_reschedule_event( $ts, $event['schedule'], $hook, $stored, true );
		if ( is_wp_error( $rescheduled ) || false === $rescheduled ) {
			$reason = is_wp_error( $rescheduled ) ? $rescheduled->get_error_message() : 'unknown error';
			return new WP_Error( 'bt_mcp_cron_reschedule_failed', 'Not run: the recurring event ' . $hook . ' could not be rescheduled (' . bt_mcp_system_redact( $reason ) . '). Nothing was changed.', array( 'status' => 500 ) );
		}
	}

	$unscheduled = wp_unschedule_event( $ts, $hook, $stored, true );
	if ( is_wp_error( $unscheduled ) || false === $unscheduled ) {
		$reason = is_wp_error( $unscheduled ) ? $unscheduled->get_error_message() : 'unknown error';
		return new WP_Error( 'bt_mcp_cron_unschedule_failed', 'Not run: the due instance of ' . $hook . ' could not be removed from the schedule (' . bt_mcp_system_redact( $reason ) . '), so running it now could run it twice.', array( 'status' => 500 ) );
	}

	$had_callbacks = function_exists( 'has_action' ) ? (bool) has_action( $hook ) : true;
	$output        = '';
	$truncated     = false;
	$error         = null;
	$previous      = get_current_user_id();
	$level         = ob_get_level();
	$started       = microtime( true );

	ob_start(
		static function ( $buffer ) use ( &$output, &$truncated ) {
			$room = BT_MCP_SYSTEM_CRON_OUTPUT_BYTES - strlen( $output );
			if ( $room > 0 ) {
				$output .= substr( $buffer, 0, $room );
			}
			if ( strlen( $buffer ) > max( 0, $room ) ) {
				$truncated = true;
			}
			return '';
		},
		4096
	);
	add_filter( 'wp_doing_cron', '__return_true', PHP_INT_MAX );
	wp_set_current_user( 0 );
	try {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- runs a stored cron event's own hook on demand, as wp-cron does.
		do_action_ref_array( $hook, $stored );
	} catch ( Throwable $e ) {
		$error = get_class( $e ) . ': ' . $e->getMessage();
	} finally {
		wp_set_current_user( $previous );
		remove_filter( 'wp_doing_cron', '__return_true', PHP_INT_MAX );
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
	}

	$next = null;
	foreach ( bt_mcp_system_cron_events() as $row ) {
		if ( $row['hook'] === $hook && $row['key'] === $event['key'] ) {
			$next = $row['timestamp'];
			break;
		}
	}

	return array(
		'hook'             => $hook,
		'key'              => $event['key'],
		'args'             => bt_mcp_system_redact_value( $stored ),
		'schedule'         => bt_mcp_system_schedule( $event['schedule'], $event['interval'] ),
		'scheduled_for'    => bt_mcp_system_iso_utc( $ts ),
		'next_run'         => bt_mcp_system_iso_utc( $next ),
		'had_callbacks'    => $had_callbacks,
		'duration_ms'      => (int) round( ( microtime( true ) - $started ) * 1000 ),
		'output'           => bt_mcp_system_redact( $output ),
		'output_truncated' => $truncated,
		'error'            => null === $error ? null : bt_mcp_system_redact( $error ),
		'note'             => 'The callback ran as no logged-in user, like real cron, with the event\'s stored arguments (never arguments from this request).',
	);
}
