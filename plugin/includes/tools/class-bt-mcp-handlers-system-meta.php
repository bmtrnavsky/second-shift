<?php
/**
 * BT-MCP diagnostics/meta handlers (4 tools): wp_audit_list,
 * wp_list_disabled_tools, wp_get_skill, wp_send_feedback.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/audit/class-audit-list.php — the paging envelope
 * {items,total,limit,offset,count,before_id}, the before_id snapshot bound
 * (so later pages cannot shift when new rows arrive), the filter set
 * (tool_name, result_status, wp_user_id, since/until as GMT datetimes,
 * limit/offset), and the decoded-arguments + error columns.
 * easy-mcp-ai/includes/tools/site/class-list-disabled-tools.php — the honesty
 * contract: it reports what is switched off and says it cannot switch anything
 * on. BT-MCP has no switch-off mechanism at all, so the report is the
 * mechanism itself plus the gated-dangerous list (admin only).
 * easy-mcp-ai/includes/tools/skills/class-get-skill.php — the "no name lists
 * the catalog, a name returns it, an unknown name is refused with the
 * available names" shape. BT-MCP ships no skill files (stop condition 3), so
 * the one skill it can describe is itself.
 * easy-mcp-ai/includes/tools/feedback/class-send-feedback.php — kind +
 * summary + optional details, the rule that nothing is transmitted, and the
 * refusal to accept a report it cannot store.
 *
 * Rewritten, not copied: Easy's audit table stores a redacted argument blob,
 * OAuth client ids, token ids and a client IP and returns all of them to
 * manage_options. BT-MCP's table stores a SHA-256 argument hash only, so the
 * handler returns that hash. The IP is the one field that must not leak: the
 * the catalog gate for wp_audit_list is `read`, so a subscriber may call it; the
 * handler therefore shows a caller only their OWN rows unless the caller is
 * the designated administrator user, withholds the IP entirely unless that
 * administrator asks with include_ip, and even then masks the host part.
 * Raising the catalog cap to manage_options is
 * NEEDS-DECISION B7-D2, not something this batch can do (PORT-PLAN section 7
 * item 4).
 *
 * Easy queues feedback for transmission to its authors. BT-MCP stores it in a
 * local option for the site owner and never sends it anywhere (P-7); the reply
 * says so.
 *
 * Danger: none is catalog-dangerous. wp_send_feedback writes one bounded
 * option row; the rest only read.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';

/**
 * Resolve a Y-m-d H:i:s style filter to a GMT datetime.
 *
 * @param mixed  $value Raw value.
 * @param string $name  Argument name, for the error.
 * @return string|WP_Error
 */
function bt_mcp_system_datetime_arg( $value, $name ) {
	if ( null === $value || '' === $value ) {
		return '';
	}
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', $name . ' must be a datetime string.', array( 'status' => 400 ) );
	}
	$timestamp = strtotime( (string) $value );
	if ( false === $timestamp ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'Invalid ' . $name . ' datetime: ' . (string) $value . '. Use e.g. 2026-05-01 00:00:00.', array( 'status' => 400 ) );
	}
	return gmdate( 'Y-m-d H:i:s', $timestamp );
}

/**
 * List this plugin's audit rows, scoped to what the caller may see.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_audit_list( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_audit_list' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args    = (array) $args;
	$allowed = array( 'limit', 'offset', 'tool_name', 'tool', 'result', 'result_status', 'wp_user_id', 'since', 'until', 'before_id', 'include_ip' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_audit_list' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$is_admin = (int) get_current_user_id() === (int) BT_MCP_Capabilities::admin_user_id() && current_user_can( 'manage_options' );
	$limit    = bt_mcp_system_bounded_int( $args, 'limit', 50, 1, BT_MCP_SYSTEM_AUDIT_MAX );
	$offset   = bt_mcp_system_bounded_int( $args, 'offset', 0, 0, 100000 );

	$tool = '';
	foreach ( array( 'tool_name', 'tool' ) as $name ) {
		if ( isset( $args[ $name ] ) && is_scalar( $args[ $name ] ) && '' !== (string) $args[ $name ] ) {
			$tool = (string) $args[ $name ];
		}
	}
	if ( strlen( $tool ) > 120 ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'tool_name accepts at most 120 characters.', array( 'status' => 400 ) );
	}

	$result = '';
	foreach ( array( 'result', 'result_status' ) as $name ) {
		if ( isset( $args[ $name ] ) && is_scalar( $args[ $name ] ) && '' !== (string) $args[ $name ] ) {
			$result = strtolower( (string) $args[ $name ] );
		}
	}
	if ( '' !== $result && ! in_array( $result, array( 'ok', 'denied', 'error' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'result must be ok, denied or error.', array( 'status' => 400 ) );
	}

	$filters = array();
	if ( '' !== $tool ) {
		$filters['tool_name'] = $tool;
	}
	if ( '' !== $result ) {
		$filters['result'] = $result;
	}
	if ( ! $is_admin ) {
		// Gate 2: a subscriber sees only their own calls, whoever they ask for.
		$filters['user_id'] = (int) get_current_user_id();
	} elseif ( isset( $args['wp_user_id'] ) && null !== $args['wp_user_id'] && '' !== $args['wp_user_id'] ) {
		$user_id = bt_mcp_system_whole_number( $args['wp_user_id'] );
		if ( null === $user_id || $user_id < 0 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'wp_user_id must be a whole number of 0 or more.', array( 'status' => 400 ) );
		}
		$filters['user_id'] = $user_id;
	}

	foreach ( array( 'since', 'until' ) as $name ) {
		if ( ! array_key_exists( $name, $args ) ) {
			continue;
		}
		$parsed = bt_mcp_system_datetime_arg( $args[ $name ], $name );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		if ( '' !== $parsed ) {
			$filters[ $name ] = $parsed;
		}
	}
	if ( isset( $filters['since'], $filters['until'] ) && $filters['since'] > $filters['until'] ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'since is later than until.', array( 'status' => 400 ) );
	}

	$before_id = 0;
	if ( isset( $args['before_id'] ) && null !== $args['before_id'] && '' !== $args['before_id'] ) {
		$parsed = bt_mcp_system_whole_number( $args['before_id'] );
		if ( null === $parsed || $parsed < 1 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'before_id must be a positive integer.', array( 'status' => 400 ) );
		}
		$before_id = $parsed;
	}
	if ( 0 === $before_id ) {
		// Only the owner gets the global paging cursor; a non-owner stays at
		// 0 so the newest id of another account is never disclosed.
		$before_id = $is_admin ? BT_MCP_Audit::max_id() : 0;
	}
	if ( $before_id > 0 ) {
		$filters['before_id'] = $before_id;
	}

	$include_ip = bt_mcp_system_flag( $args, 'include_ip', false );
	$ip_allowed = $is_admin && $include_ip;

	$rows  = BT_MCP_Audit::query( $filters, $limit, $offset );
	$total = BT_MCP_Audit::count( $filters );

	$items = array();
	foreach ( $rows as $row ) {
		$tool_name = isset( $row['tool_name'] ) ? (string) $row['tool_name'] : '';
		$detail    = isset( $row['detail'] ) ? (string) $row['detail'] : '';
		$target    = isset( $row['target'] ) ? (string) $row['target'] : '';
		$args_hash = isset( $row['args_hash'] ) ? (string) $row['args_hash'] : '';
		if ( 'bt-mcp/admin-pin' === $tool_name ) {
			// Pin rows name the allowed account and password prefix; MCP
			// must not expose who is on the allowed-account list.
			$detail    = 'pin settings changed';
			$target    = '';
			$args_hash = '';
		}
		$item = array(
			'id'         => (int) $row['id'],
			'logged_at'  => isset( $row['logged_at'] ) ? (string) $row['logged_at'] : null,
			'tool_name'  => $tool_name,
			'result'     => isset( $row['result'] ) ? (string) $row['result'] : '',
			'user_id'    => isset( $row['user_id'] ) ? (int) $row['user_id'] : 0,
			'args_hash'  => $args_hash,
			'target'     => bt_mcp_system_redact( $target ),
			'detail'     => bt_mcp_system_redact( $detail ),
		);
		if ( $ip_allowed && ! empty( $row['ip'] ) ) {
			$item['ip'] = bt_mcp_system_mask_ip( (string) $row['ip'] );
		}
		$items[] = $item;
	}

	$reply = array(
		'items'     => $items,
		'total'     => (int) $total,
		'limit'     => $limit,
		'offset'    => $offset,
		'count'     => count( $items ),
		'before_id' => $before_id,
		'scope'     => $is_admin ? 'all users' : 'your own calls only',
		'note'      => 'Arguments are stored as a SHA-256 hash, not cleartext, so they cannot be read back from this table.',
	);
	if ( ! $is_admin ) {
		$reply['ip_withheld'] = 'IP addresses are shown only to administrators who pass include_ip.';
	} elseif ( $include_ip ) {
		$reply['ip_note'] = 'IPs are masked in the host part; the stored value comes from the request, so a spoofable proxy header may have set it (PORT-PLAN P-8 / N-6).';
	}
	return $reply;
}

/**
 * Report what is switched off. BT-MCP switches nothing off; it pins.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_disabled_tools( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_disabled_tools' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'include_gated' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_list_disabled_tools' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$off   = class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'snippet_tools_off' );
	$offed = array();
	if ( $off ) {
		$catalog = bt_mcp_get_tool_catalog();
		foreach ( $catalog as $name => $def ) {
			if ( isset( $def['domain'] ) && 'snippets' === $def['domain'] ) {
				$offed[] = $name;
			}
		}
		sort( $offed );
	}
	$reply = array(
		'mechanism' => $off ? 'owner-switch' : 'admin-user-pin',
		'count'     => count( $offed ),
		'tools'     => $offed,
		'note'      => $off
			? 'The owner turned the code snippet tools off in Second Shift settings; snippets already running keep working. Other tools are not disabled: catalog-dangerous tools are pinned to the single admin user (option bt_mcp_admin_user), so every other user is refused with 403 bt_mcp_admin_only.'
			: 'Second Shift MCP has no general on/off switch and this tool cannot switch anything on. Catalog-dangerous tools are not disabled; they are pinned to the single admin user (option bt_mcp_admin_user), so every other user is refused with 403 bt_mcp_admin_only. The owner can turn the code snippet tools off in Second Shift settings.',
	);

	if ( current_user_can( 'manage_options' ) && bt_mcp_system_flag( $args, 'include_gated', true ) ) {
		$catalog = bt_mcp_get_tool_catalog();
		$gated   = array();
		foreach ( $catalog as $name => $def ) {
			if ( ! empty( $def['dangerous'] ) ) {
				$gated[] = $name;
			}
		}
		sort( $gated );
		$reply['gated_dangerous'] = array(
			'count' => count( $gated ),
			'tools' => $gated,
			'note'  => 'Each of these runs only for the pinned admin user. The list is hidden from non-administrators.',
		);
	}

	return $reply;
}

/**
 * Describe this plugin's tool surface. BT-MCP ships no skill files.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_skill( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_skill' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'name' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_get_skill' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$name = isset( $args['name'] ) && is_scalar( $args['name'] ) ? trim( (string) $args['name'] ) : '';
	if ( '' !== $name && 'bt-mcp' !== $name ) {
		return new WP_Error( 'bt_mcp_unknown_skill', 'No skill named "' . $name . '". Available: bt-mcp. Second Shift MCP ships no skill files (unlike Easy MCP AI); wp_get_skill describes the plugin and its tool surface.', array( 'status' => 404 ) );
	}

	$catalog = bt_mcp_get_tool_catalog();
	$map     = BT_MCP_Registry::handler_map();
	$domains = array();
	foreach ( $catalog as $def ) {
		$domain = isset( $def['domain'] ) ? (string) $def['domain'] : 'unknown';
		$domains[ $domain ] = isset( $domains[ $domain ] ) ? $domains[ $domain ] + 1 : 1;
	}
	ksort( $domains );

	$reply = array(
		'skill'           => 'bt-mcp',
		'version'         => defined( 'BT_MCP_VERSION' ) ? BT_MCP_VERSION : '1.0.0',
		'catalog_tools'   => count( $catalog ),
		'ported_handlers' => count( $map ),
		'domains'         => $domains,
		'wire_tools'      => array( 'bt-mcp/search-tools', 'bt-mcp/get-tool-info', 'bt-mcp/execute-tool' ),
		'description'     => 'Personal MCP toolset: 3 tools on the wire (search, info, execute), the full catalog behind lazy dispatch. No skill files are shipped.',
	);
	if ( current_user_can( 'manage_options' ) ) {
		$dangerous = array();
		foreach ( $catalog as $tool => $def ) {
			if ( ! empty( $def['dangerous'] ) ) {
				$dangerous[] = $tool;
			}
		}
		$reply['dangerous_count'] = count( $dangerous );
	}
	return $reply;
}

/**
 * Queue one feedback note locally (never transmitted).
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_send_feedback( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_send_feedback' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$allowed = array( 'message', 'summary', 'details', 'kind', 'page' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_send_feedback' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'read' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Feedback needs a logged-in user who can read.', array( 'status' => 403 ) );
	}

	$message = '';
	foreach ( array( 'message', 'summary' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$message = trim( (string) $args[ $key ] );
		}
	}
	if ( '' === $message ) {
		return new WP_Error( 'bt_mcp_missing_args', 'message (or summary) is required.', array( 'status' => 400 ) );
	}
	if ( strlen( $message ) > BT_MCP_SYSTEM_FEEDBACK_MAX ) {
		return new WP_Error( 'bt_mcp_message_too_long', 'message accepts at most ' . BT_MCP_SYSTEM_FEEDBACK_MAX . ' characters.', array( 'status' => 400 ) );
	}
	$details = isset( $args['details'] ) && is_scalar( $args['details'] ) ? trim( (string) $args['details'] ) : '';
	if ( strlen( $details ) > BT_MCP_SYSTEM_FEEDBACK_MAX ) {
		return new WP_Error( 'bt_mcp_message_too_long', 'details accepts at most ' . BT_MCP_SYSTEM_FEEDBACK_MAX . ' characters.', array( 'status' => 400 ) );
	}
	$kind = isset( $args['kind'] ) && is_scalar( $args['kind'] ) ? strtolower( trim( (string) $args['kind'] ) ) : 'other';
	if ( ! in_array( $kind, array( 'missing_feature', 'bug', 'other' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'kind must be missing_feature, bug or other.', array( 'status' => 400 ) );
	}
	$page = isset( $args['page'] ) && is_scalar( $args['page'] ) ? substr( trim( (string) $args['page'] ), 0, 200 ) : '';

	$log = get_option( 'bt_mcp_feedback', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}

	$user_id = (int) get_current_user_id();
	$hour_ago = time() - HOUR_IN_SECONDS;
	$recent   = 0;
	foreach ( $log as $entry ) {
		if ( isset( $entry['by'], $entry['at_ts'] ) && (int) $entry['by'] === $user_id && (int) $entry['at_ts'] >= $hour_ago ) {
			++$recent;
		}
	}
	if ( $recent >= 10 ) {
		return new WP_Error( 'bt_mcp_feedback_rate_limited', 'At most 10 feedback notes per user per hour. The existing notes are stored for the site owner.', array( 'status' => 429 ) );
	}

	$log[] = array(
		'at'      => current_time( 'mysql' ),
		'at_ts'   => time(),
		'by'      => $user_id,
		'kind'    => $kind,
		'page'    => $page,
		'message' => sanitize_textarea_field( $message ),
		'details' => sanitize_textarea_field( $details ),
	);
	$log = array_slice( $log, -100 );

	$stored = update_option( 'bt_mcp_feedback', $log, false );
	if ( ! $stored && get_option( 'bt_mcp_feedback', null ) !== $log ) {
		return new WP_Error( 'bt_mcp_feedback_store_failed', 'The feedback note could not be stored in the options table, so it was not queued.', array( 'status' => 500 ) );
	}

	return array(
		'received' => true,
		'stored'   => true,
		'kind'     => $kind,
		'at'       => current_time( 'mysql' ),
		'pending'  => count( $log ),
		'note'     => 'Stored locally for the site owner in option bt_mcp_feedback. It is never transmitted anywhere and no site content is included.',
	);
}
