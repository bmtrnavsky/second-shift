<?php
/**
 * BT-MCP surgical-edit protocol ("precise edit") for in-place content rewrites.
 *
 * Borrow: no Easy/Royal file implements this protocol; it is BT-MCP's own
 * helper built from two behavioural references (no code copied):
 *   - MountDev "precise-edit": dry run first, assert the expected occurrence
 *     count, back up before the write, read the field back, roll back when the
 *     read-back does not match.
 *   - InstaWP "patch_content": search/replace against one field with an
 *     explicit expected-match count, so a multi-match replace can never run
 *     silently.
 * The bounded subject/pattern caps and the PCRE backtrack handling come from
 * easy-mcp-ai includes/tools/posts/class-replace-in-post.php (GPLv2+).
 *
 * Rewritten, not copied: core wp_update_post/wp_insert_post instead of a REST
 * round-trip, so the same edit_post/delete_post object checks the caller
 * already passed still apply. Backups live in one non-autoloaded option per
 * post, capped at BT_MCP_PRECISE_MAX_BACKUPS and expiring after
 * BT_MCP_PRECISE_TTL seconds; a backup larger than
 * BT_MCP_PRECISE_MAX_BACKUP_BYTES is refused rather than truncated, because a
 * truncated backup cannot restore anything.
 *
 * Danger: bt_mcp_precise_restore() writes the stored field values back over
 * the live post. It is only called from the handlers that already ran gate 1
 * (check_call), gate 2 (edit_post / delete_post) and the dry-run decision, and
 * it verifies its own write.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_PRECISE_MAX_BACKUPS' ) ) {
	define( 'BT_MCP_PRECISE_MAX_BACKUPS', 10 );
}
if ( ! defined( 'BT_MCP_PRECISE_TTL' ) ) {
	define( 'BT_MCP_PRECISE_TTL', 259200 );
}
if ( ! defined( 'BT_MCP_PRECISE_MAX_BACKUP_BYTES' ) ) {
	define( 'BT_MCP_PRECISE_MAX_BACKUP_BYTES', 1048576 );
}
if ( ! defined( 'BT_MCP_PRECISE_MAX_MATCHES' ) ) {
	define( 'BT_MCP_PRECISE_MAX_MATCHES', 5000 );
}

/**
 * Read a boolean argument that may arrive as bool, 0/1, or "true"/"false".
 *
 * @param array  $args    Handler arguments.
 * @param array  $keys    Candidate keys, first present wins.
 * @param bool   $default Value when no key is present.
 * @return bool
 */
function bt_mcp_precise_flag( $args, $keys, $default = false ) {
	foreach ( (array) $keys as $key ) {
		if ( ! array_key_exists( $key, $args ) ) {
			continue;
		}
		$value = $args[ $key ];
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
				return true;
			}
			if ( in_array( $normalized, array( '0', 'false', 'no', 'off', '' ), true ) ) {
				return false;
			}
		}
		return $default;
	}
	return $default;
}

/**
 * Whether this call is a dry run.
 *
 * Dry run is the default for every surgical tool: the write happens only when
 * the caller sends dry_run: false (an explicit, auditable opt-in).
 *
 * @param array $args Handler arguments.
 * @return bool
 */
function bt_mcp_precise_is_dry_run( $args ) {
	if ( array_key_exists( 'apply', $args ) ) {
		// `apply: true` is accepted as a synonym for dry_run: false.
		return ! bt_mcp_precise_flag( $args, array( 'apply' ), false );
	}
	return bt_mcp_precise_flag( $args, array( 'dry_run', 'dryRun', 'preview' ), true );
}

/**
 * Parse the optional expected-match assertion.
 *
 * @param array $args Handler arguments.
 * @return int|null|WP_Error Null when no assertion was sent.
 */
function bt_mcp_precise_expected( $args ) {
	foreach ( array( 'expected_matches', 'expected_match_count', 'expected_replacements' ) as $key ) {
		if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
			continue;
		}
		$raw = $args[ $key ];
		if ( ! is_numeric( $raw ) || (int) $raw < 0 || (string) (int) $raw !== (string) trim( (string) $raw ) ) {
			return new WP_Error( 'bt_mcp_bad_expected', $key . ' must be a non-negative integer.', array( 'status' => 400 ) );
		}
		if ( (int) $raw > BT_MCP_PRECISE_MAX_MATCHES ) {
			return new WP_Error( 'bt_mcp_bad_expected', $key . ' exceeds the ' . BT_MCP_PRECISE_MAX_MATCHES . ' match cap.', array( 'status' => 400 ) );
		}
		return (int) $raw;
	}
	return null;
}

/**
 * Compile the search expression once (literal or delimiter-less PCRE body).
 *
 * @param string $search Search string.
 * @param bool   $regex  Treat search as a regex body.
 * @return string|WP_Error Pattern, or an empty string for literal search.
 */
function bt_mcp_precise_pattern( $search, $regex ) {
	if ( ! $regex ) {
		return '';
	}
	if ( preg_match( '/\([^)]*[+*?][^)]*\)[+*?]/', $search ) ) {
		return new WP_Error( 'bt_mcp_bad_pattern', 'Pattern contains nested quantifiers that risk catastrophic backtracking.', array( 'status' => 400 ) );
	}
	$pattern = '/' . str_replace( '/', '\\/', (string) $search ) . '/u';
	// Suppressed on purpose: an invalid pattern must become a 400, not a warning.
	$compiled = @preg_match( $pattern, '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	if ( false === $compiled ) {
		return new WP_Error( 'bt_mcp_bad_pattern', 'Invalid regex. Send the pattern body only, without delimiters.', array( 'status' => 400 ) );
	}
	return $pattern;
}

/**
 * Count matches without replacing anything.
 *
 * @param string $subject Subject text.
 * @param string $search  Search string.
 * @param string $pattern Compiled pattern ('' for literal search).
 * @return int|WP_Error
 */
function bt_mcp_precise_count( $subject, $search, $pattern ) {
	$subject = (string) $subject;
	$search  = (string) $search;
	if ( '' === $pattern ) {
		if ( '' === $search ) {
			return new WP_Error( 'bt_mcp_empty_search', 'Search string must not be empty.', array( 'status' => 400 ) );
		}
		return (int) substr_count( $subject, $search );
	}
	$found = preg_match_all( $pattern, $subject, $matches );
	if ( false === $found ) {
		return new WP_Error( 'bt_mcp_regex_failed', 'Regex match failed (preg error ' . (int) preg_last_error() . ').', array( 'status' => 400 ) );
	}
	return (int) $found;
}

/**
 * Assert the occurrence count against expected_matches.
 *
 * @param int|null $expected Expected count (null = not asserted).
 * @param int      $found    Actual count.
 * @param string   $field    Field being edited.
 * @return true|WP_Error
 */
function bt_mcp_precise_assert( $expected, $found, $field ) {
	if ( null === $expected ) {
		return true;
	}
	if ( (int) $found === (int) $expected ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_match_mismatch',
		sprintf(
			'expected_matches was %d but %d occurrence(s) exist in %s. Nothing was written.',
			(int) $expected,
			(int) $found,
			$field
		),
		array(
			'status'   => 409,
			'expected' => (int) $expected,
			'found'    => (int) $found,
			'field'    => $field,
		)
	);
}

/**
 * Refuse a replace that would touch more than one occurrence without an
 * explicit expected count (MountDev unique-match rule).
 *
 * @param int|null $expected Asserted count (null = not asserted).
 * @param int      $found    Actual count.
 * @param string   $field    Field being edited.
 * @return true|WP_Error
 */
function bt_mcp_precise_uniqueness( $expected, $found, $field ) {
	if ( null !== $expected || (int) $found <= 1 ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_ambiguous_match',
		sprintf(
			'The search text matches %d times in %s. Send expected_matches: %d to replace all of them, or a unique search string. Nothing was written.',
			(int) $found,
			$field,
			(int) $found
		),
		array(
			'status' => 409,
			'found'  => (int) $found,
			'field'  => $field,
		)
	);
}

/**
 * Apply a bounded replacement.
 *
 * @param string $subject Subject text.
 * @param string $search  Search string.
 * @param string $replace Replacement text.
 * @param string $pattern Compiled pattern ('' for literal search).
 * @param int    $limit   Max replacements (-1 = all).
 * @param int    $count   Replacements made (by reference).
 * @return string|WP_Error
 */
function bt_mcp_precise_replace( $subject, $search, $replace, $pattern, $limit, &$count ) {
	$count   = 0;
	$subject = (string) $subject;
	$search  = (string) $search;
	$replace = (string) $replace;

	if ( '' !== $pattern ) {
		$result = preg_replace( $pattern, $replace, $subject, $limit, $count );
		if ( null === $result ) {
			return new WP_Error( 'bt_mcp_regex_failed', 'Regex replacement failed (preg error ' . (int) preg_last_error() . ').', array( 'status' => 400 ) );
		}
		return $result;
	}

	if ( $limit > 0 ) {
		$out        = '';
		$offset     = 0;
		$needle_len = strlen( $search );
		while ( $count < $limit ) {
			$found = strpos( $subject, $search, $offset );
			if ( false === $found ) {
				break;
			}
			$out   .= substr( $subject, $offset, $found - $offset ) . $replace;
			$offset = $found + $needle_len;
			++$count;
		}
		$out .= substr( $subject, $offset );
		return $out;
	}

	return str_replace( $search, $replace, $subject, $count );
}

/**
 * Option name holding the backups of one post.
 *
 * @param int $post_id Post ID.
 * @return string
 */
function bt_mcp_precise_option( $post_id ) {
	return 'bt_mcp_precise_backups_' . absint( $post_id );
}

/**
 * Live backups for a post, expired entries dropped, newest first.
 *
 * @param int $post_id Post ID.
 * @return array
 */
function bt_mcp_precise_backups( $post_id ) {
	$stored = get_option( bt_mcp_precise_option( $post_id ), array() );
	if ( ! is_array( $stored ) ) {
		return array();
	}
	$now = time();
	$out = array();
	foreach ( $stored as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['token'] ) ) {
			continue;
		}
		if ( ! empty( $entry['created'] ) && ( $now - (int) $entry['created'] ) > BT_MCP_PRECISE_TTL ) {
			continue;
		}
		$out[] = $entry;
	}
	return $out;
}

/**
 * Store one backup entry before a write.
 *
 * @param int    $post_id Post ID.
 * @param array  $fields  Field name => previous raw value.
 * @param string $op      Operation label, e.g. replace_in_post.
 * @param string $summary Short human summary for the undo record.
 * @return array|WP_Error Backup entry (token, created, bytes, sha256).
 */
function bt_mcp_precise_backup( $post_id, $fields, $op, $summary = '' ) {
	$post_id = absint( $post_id );
	$fields  = is_array( $fields ) ? $fields : array();
	if ( ! $post_id ) {
		return new WP_Error( 'bt_mcp_missing_id', 'A backup needs a post ID.', array( 'status' => 400 ) );
	}
	// A backup is only ever taken for content the caller may rewrite; the
	// delete path checks delete_post, so accept either capability here.
	if ( ! current_user_can( 'edit_post', $post_id ) && ! current_user_can( 'delete_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot back up this post.', array( 'status' => 403 ) );
	}
	if ( empty( $fields ) ) {
		return new WP_Error( 'bt_mcp_backup_empty', 'Nothing to back up.', array( 'status' => 500 ) );
	}

	$bytes  = 0;
	$hashes = array();
	foreach ( $fields as $name => $value ) {
		$value          = (string) $value;
		$bytes         += strlen( $value );
		$hashes[ $name ] = hash( 'sha256', $value );
	}
	if ( $bytes > BT_MCP_PRECISE_MAX_BACKUP_BYTES ) {
		return new WP_Error(
			'bt_mcp_backup_too_large',
			'The field is ' . $bytes . ' bytes; a backup is capped at ' . BT_MCP_PRECISE_MAX_BACKUP_BYTES . ' bytes, so this edit is refused. Use wp_update_post with a smaller field or raise the cap.',
			array( 'status' => 413 )
		);
	}

	$entry = array(
		'token'   => 'pe_' . bin2hex( random_bytes( 6 ) ),
		'created' => time(),
		'op'      => (string) $op,
		'summary' => (string) $summary,
		'user_id' => (int) get_current_user_id(),
		'bytes'   => $bytes,
		'sha256'  => $hashes,
		'fields'  => $fields,
	);

	$entries = bt_mcp_precise_backups( $post_id );
	array_unshift( $entries, $entry );
	$entries = array_slice( $entries, 0, BT_MCP_PRECISE_MAX_BACKUPS );
	update_option( bt_mcp_precise_option( $post_id ), $entries, false );

	return $entry;
}

/**
 * Find one backup entry.
 *
 * @param int    $post_id Post ID.
 * @param string $token   Backup token.
 * @return array|WP_Error
 */
function bt_mcp_precise_backup_get( $post_id, $token ) {
	foreach ( bt_mcp_precise_backups( $post_id ) as $entry ) {
		if ( isset( $entry['token'] ) && $entry['token'] === (string) $token ) {
			return $entry;
		}
	}
	return new WP_Error( 'bt_mcp_backup_not_found', 'No backup with that token exists for this post (it may have expired).', array( 'status' => 404 ) );
}

/**
 * Compare stored fields with what the caller expected to persist.
 *
 * @param int   $post_id  Post ID.
 * @param array $expected Field name => expected raw value.
 * @return array { ok: bool, mismatched: string[], observed: array }
 */
function bt_mcp_precise_verify( $post_id, $expected ) {
	$post       = get_post( $post_id );
	$mismatched = array();
	$observed   = array();
	foreach ( (array) $expected as $field => $value ) {
		$actual                 = ( $post && isset( $post->{$field} ) ) ? (string) $post->{$field} : null;
		$observed[ $field ]     = ( null === $actual ) ? null : strlen( $actual );
		if ( ! $post || $actual !== (string) $value ) {
			$mismatched[] = $field;
		}
	}
	return array(
		'ok'         => empty( $mismatched ),
		'mismatched' => $mismatched,
		'observed'   => $observed,
		'post'       => $post,
	);
}

/**
 * Restore a backup over the live post and verify the restore.
 *
 * @param int    $post_id Post ID.
 * @param string $token   Backup token.
 * @return array|WP_Error { restored: bool, token, verified, mismatched }
 */
function bt_mcp_precise_restore( $post_id, $token ) {
	$post_id = absint( $post_id );
	if ( ! $post_id || ( ! current_user_can( 'edit_post', $post_id ) && ! current_user_can( 'delete_post', $post_id ) ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot restore this post.', array( 'status' => 403 ) );
	}
	$entry = bt_mcp_precise_backup_get( $post_id, $token );
	if ( is_wp_error( $entry ) ) {
		return $entry;
	}
	$fields = isset( $entry['fields'] ) && is_array( $entry['fields'] ) ? $entry['fields'] : array();
	if ( empty( $fields ) ) {
		return new WP_Error( 'bt_mcp_backup_empty', 'That backup holds no fields to restore.', array( 'status' => 500 ) );
	}

	$postarr = array( 'ID' => absint( $post_id ) );
	foreach ( $fields as $field => $value ) {
		$postarr[ $field ] = wp_slash( (string) $value );
	}
	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		return new WP_Error(
			'bt_mcp_rollback_failed',
			'Rollback write failed: ' . $updated->get_error_message() . ' Backup token: ' . $token . '.',
			array( 'status' => 500 )
		);
	}

	$verified = bt_mcp_precise_verify( $post_id, $fields );
	if ( ! $verified['ok'] ) {
		return new WP_Error(
			'bt_mcp_rollback_failed',
			'Rollback wrote but did not read back identically (fields: ' . implode( ', ', $verified['mismatched'] ) . '). Backup token: ' . $token . '.',
			array( 'status' => 500 )
		);
	}

	return array(
		'restored'   => true,
		'token'      => (string) $token,
		'verified'   => true,
		'mismatched' => array(),
	);
}

/**
 * Public shape of a backup entry for tool output.
 *
 * @param array $entry Backup entry.
 * @return array
 */
function bt_mcp_precise_backup_summary( $entry ) {
	return array(
		'token'      => isset( $entry['token'] ) ? $entry['token'] : '',
		'created'    => isset( $entry['created'] ) ? (int) $entry['created'] : 0,
		'op'         => isset( $entry['op'] ) ? (string) $entry['op'] : '',
		'summary'    => isset( $entry['summary'] ) ? (string) $entry['summary'] : '',
		'bytes'      => isset( $entry['bytes'] ) ? (int) $entry['bytes'] : 0,
		'fields'     => isset( $entry['fields'] ) && is_array( $entry['fields'] ) ? array_keys( $entry['fields'] ) : array(),
		'expires_in' => isset( $entry['created'] ) ? max( 0, BT_MCP_PRECISE_TTL - ( time() - (int) $entry['created'] ) ) : 0,
	);
}

/**
 * Standard protocol block for a tool result.
 *
 * @param array $args   Handler arguments.
 * @param bool  $dry    Whether this call was a dry run.
 * @param bool  $applied Whether a write happened.
 * @return array
 */
function bt_mcp_precise_block( $args, $dry, $applied ) {
	return array(
		'dry_run'              => (bool) $dry,
		'applied'              => (bool) $applied,
		'rollback_on_mismatch' => bt_mcp_precise_flag( $args, array( 'rollback_on_mismatch' ), true ),
	);
}
