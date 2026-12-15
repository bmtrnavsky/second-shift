<?php
/**
 * BT-MCP pre-change snapshot store for the revisions domain: a helper file with
 * no tools, require_once'd by class-bt-mcp-handlers-revisions.php.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * royal-mcp/includes/MCP/Undo_Store.php — the undo-store idiom only:
 * `store()` returns a random 32-hex token plus expiry and a summary,
 * `read()` returns the same opaque null for malformed/unknown/decode-failed/
 * expired/already-consumed/foreign-owner rows and prunes lazily, `consume()`
 * marks a token used so it cannot be replayed, rows are written with autoload
 * off, and the snapshot is taken BEFORE the destructive call it protects.
 *
 * Rewritten, not copied: Royal keeps one option row per token and lists them
 * with a LIKE scan over wp_options; this keeps one row per POST
 * (`bt_mcp_undo_post_<id>`) holding a bounded ring of
 * BT_MCP_REVISIONS_MAX_SNAPSHOTS entries, so listing is a single get_option and
 * the row count cannot grow with every restore on a site with no cleanup cron.
 * Rows are plain arrays (WordPress serialises them) instead of Royal's
 * gzcompress + base64 blob, because there is no binary payload to keep out of
 * wp_options. Expiry is lazy — a read or a list prunes what has passed — so no
 * cron is required for correctness, only for space. A body over
 * BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES is recorded as `content_stored: false`
 * rather than truncated, so no response can promise a recovery it does not have.
 *
 * Danger: none on its own. No tool is registered here and nothing is written
 * until a handler calls store(). A stored row holds a post body verbatim for
 * BT_MCP_REVISIONS_SNAPSHOT_TTL seconds; reads are owner-scoped and lists return
 * metadata only, never the body.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_REVISIONS_MAX_SNAPSHOTS' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_SNAPSHOTS', 5 );
}
if ( ! defined( 'BT_MCP_REVISIONS_SNAPSHOT_TTL' ) ) {
	define( 'BT_MCP_REVISIONS_SNAPSHOT_TTL', 259200 );
}
if ( ! defined( 'BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES', 1048576 );
}

/* ------------------------------------------------------- snapshot store */

/**
 * Option name holding a post's snapshot ring.
 *
 * @param int $post_id Post id.
 * @return string
 */
function bt_mcp_revisions_snapshot_option( $post_id ) {
	return 'bt_mcp_undo_post_' . absint( $post_id );
}

/**
 * Whether a string is a well-formed snapshot token.
 *
 * @param mixed $token Candidate.
 * @return bool
 */
function bt_mcp_revisions_is_token( $token ) {
	return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $token );
}

/**
 * Read a post's snapshot ring, newest first, without pruning.
 *
 * Malformed rows (not an array, missing token, wrong token shape) are dropped
 * rather than trusted: the option can be edited by another plugin or by hand.
 *
 * @param int $post_id Post id.
 * @return array[]
 */
function bt_mcp_revisions_snapshots_raw( $post_id ) {
	$row = get_option( bt_mcp_revisions_snapshot_option( $post_id ), null );
	if ( ! is_array( $row ) || empty( $row['entries'] ) || ! is_array( $row['entries'] ) ) {
		return array();
	}

	$entries = array();
	foreach ( $row['entries'] as $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['token'] ) || ! bt_mcp_revisions_is_token( $entry['token'] ) ) {
			continue;
		}
		$entries[] = $entry;
	}

	usort(
		$entries,
		static function ( $a, $b ) {
			$at = isset( $a['created_at'] ) ? (int) $a['created_at'] : 0;
			$bt = isset( $b['created_at'] ) ? (int) $b['created_at'] : 0;
			if ( $at === $bt ) {
				return strcmp( (string) $b['token'], (string) $a['token'] );
			}
			return ( $bt <=> $at );
		}
	);

	return $entries;
}

/**
 * Persist a post's snapshot ring.
 *
 * @param int     $post_id Post id.
 * @param array[] $entries Entries, newest first.
 * @return bool
 */
function bt_mcp_revisions_snapshots_write( $post_id, $entries ) {
	// Defence in depth: a snapshot row describes a post body, so it is only ever
	// written by a caller who may already change that post — edit_post for the
	// restore/apply paths, delete_post for the delete path (a role can hold
	// delete_others_posts without edit_others_posts). Every caller has run the
	// object check; this makes the storage layer fail closed on its own.
	if ( ! current_user_can( 'edit_post', absint( $post_id ) ) && ! current_user_can( 'delete_post', absint( $post_id ) ) ) {
		return false;
	}
	$row = array(
		'version' => 1,
		'post_id' => absint( $post_id ),
		'entries' => array_values( (array) $entries ),
	);
	if ( ! $entries ) {
		return delete_option( bt_mcp_revisions_snapshot_option( $post_id ) );
	}
	return (bool) update_option( bt_mcp_revisions_snapshot_option( $post_id ), $row, false );
}

/**
 * Live snapshots of a post, newest first, expired rows pruned.
 *
 * @param int  $post_id    Post id.
 * @param bool $owner_only Only snapshots created by the current user.
 * @return array[]
 */
function bt_mcp_revisions_snapshots( $post_id, $owner_only = true ) {
	$now     = time();
	$entries = bt_mcp_revisions_snapshots_raw( $post_id );
	$live    = array();
	$dropped = false;

	foreach ( $entries as $entry ) {
		$expires = isset( $entry['expires_at'] ) ? (int) $entry['expires_at'] : 0;
		if ( $expires <= $now ) {
			$dropped = true;
			continue;
		}
		$live[] = $entry;
	}

	if ( $dropped ) {
		bt_mcp_revisions_snapshots_write( $post_id, $live );
	}

	if ( $owner_only ) {
		$user_id = (int) get_current_user_id();
		$mine    = array();
		foreach ( $live as $entry ) {
			if ( isset( $entry['user_id'] ) && (int) $entry['user_id'] === $user_id ) {
				$mine[] = $entry;
			}
		}
		return $mine;
	}

	return $live;
}

/**
 * Public shape of a snapshot, without its stored body.
 *
 * @param array $entry Snapshot entry.
 * @return array
 */
function bt_mcp_revisions_snapshot_summary( $entry ) {
	return array(
		'token'          => (string) $entry['token'],
		'op'             => isset( $entry['op'] ) ? (string) $entry['op'] : '',
		'post_id'        => isset( $entry['post_id'] ) ? (int) $entry['post_id'] : 0,
		'revision_id'    => isset( $entry['revision_id'] ) ? (int) $entry['revision_id'] : 0,
		'summary'        => isset( $entry['summary'] ) ? (string) $entry['summary'] : '',
		'created_at'     => isset( $entry['created_at'] ) ? gmdate( 'c', (int) $entry['created_at'] ) : '',
		'expires_at'     => isset( $entry['expires_at'] ) ? gmdate( 'c', (int) $entry['expires_at'] ) : '',
		'content_stored' => ! empty( $entry['content_stored'] ),
		'content_bytes'  => isset( $entry['content_bytes'] ) ? (int) $entry['content_bytes'] : 0,
		'undone'         => ! empty( $entry['undone_at'] ),
	);
}

/**
 * Store the state a destructive call is about to overwrite.
 *
 * Royal Undo_Store idiom, adapted: a random token, an expiry, a summary, the
 * owner, autoload off, and the caller merges the returned envelope into the tool
 * response as `undo`. The archive is per post and bounded; an oversize body is
 * recorded as not stored rather than truncated silently.
 *
 * @param int    $post_id     Post id.
 * @param string $op          Tool name that is about to change the post.
 * @param string $summary     Human-readable what-would-be-restored text.
 * @param array  $state       Keys: title, content, excerpt.
 * @param int    $revision_id Revision the call targets (0 when none).
 * @return array|WP_Error Envelope: token, expires_at, ttl_hours, summary, content_stored.
 */
function bt_mcp_revisions_snapshot_store( $post_id, $op, $summary, $state, $revision_id = 0 ) {
	$post_id = absint( $post_id );
	if ( $post_id <= 0 ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'A snapshot needs a post id.', array( 'status' => 400 ) );
	}

	$user_id = (int) get_current_user_id();
	if ( $user_id <= 0 ) {
		return new WP_Error( 'bt_mcp_snapshot_failed', 'No current user to own the pre-change snapshot, so nothing was written.', array( 'status' => 500 ) );
	}

	$content = isset( $state['content'] ) ? (string) $state['content'] : '';
	$bytes   = strlen( $content );
	$stored  = true;
	if ( $bytes > BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES ) {
		$content = '';
		$stored  = false;
	}

	$now   = time();
	$entry = array(
		'token'          => bin2hex( random_bytes( 16 ) ),
		'post_id'        => $post_id,
		'op'             => (string) $op,
		'revision_id'    => absint( $revision_id ),
		'user_id'        => $user_id,
		'created_at'     => $now,
		'expires_at'     => $now + BT_MCP_REVISIONS_SNAPSHOT_TTL,
		'summary'        => (string) $summary,
		'content_stored' => $stored,
		'content_bytes'  => $bytes,
		'state'          => array(
			'title'   => isset( $state['title'] ) ? (string) $state['title'] : '',
			'content' => $content,
			'excerpt' => isset( $state['excerpt'] ) ? (string) $state['excerpt'] : '',
		),
		'undone_at'      => 0,
		'undone_by'      => 0,
	);

	$entries = bt_mcp_revisions_snapshots_raw( $post_id );
	array_unshift( $entries, $entry );
	if ( count( $entries ) > BT_MCP_REVISIONS_MAX_SNAPSHOTS ) {
		$entries = array_slice( $entries, 0, BT_MCP_REVISIONS_MAX_SNAPSHOTS );
	}

	if ( ! bt_mcp_revisions_snapshots_write( $post_id, $entries ) ) {
		return new WP_Error(
			'bt_mcp_snapshot_failed',
			'The pre-change snapshot of post ' . $post_id . ' could not be stored, so the change was not made. Without the snapshot this call would be unrecoverable.',
			array( 'status' => 500 )
		);
	}

	return array(
		'token'          => $entry['token'],
		'expires_at'     => gmdate( 'c', $entry['expires_at'] ),
		'ttl_hours'      => (int) ( BT_MCP_REVISIONS_SNAPSHOT_TTL / 3600 ),
		'summary'        => $entry['summary'],
		'content_stored' => $stored,
	);
}

/**
 * Read one snapshot of a post.
 *
 * Every failure — malformed token, unknown token, expired, already undone, or a
 * snapshot owned by another user — returns the same null on purpose (Royal's
 * opaque-failure rule), so a caller cannot probe for other users' rows.
 *
 * @param int    $post_id Post id.
 * @param string $token   Snapshot token.
 * @return array|null
 */
function bt_mcp_revisions_snapshot_read( $post_id, $token ) {
	if ( ! bt_mcp_revisions_is_token( $token ) ) {
		return null;
	}
	foreach ( bt_mcp_revisions_snapshots( $post_id, true ) as $entry ) {
		if ( hash_equals( (string) $entry['token'], (string) $token ) ) {
			if ( ! empty( $entry['undone_at'] ) ) {
				return null;
			}
			return $entry;
		}
	}
	return null;
}

/**
 * Mark a snapshot used, so it cannot be replayed.
 *
 * @param int    $post_id Post id.
 * @param string $token   Snapshot token.
 * @return bool
 */
function bt_mcp_revisions_snapshot_consume( $post_id, $token ) {
	if ( ! bt_mcp_revisions_is_token( $token ) ) {
		return false;
	}
	$entries = bt_mcp_revisions_snapshots_raw( $post_id );
	$touched = false;
	foreach ( $entries as $index => $entry ) {
		if ( hash_equals( (string) $entry['token'], (string) $token ) ) {
			$entries[ $index ]['undone_at'] = time();
			$entries[ $index ]['undone_by'] = (int) get_current_user_id();
			$touched                        = true;
			break;
		}
	}
	if ( ! $touched ) {
		return false;
	}
	return bt_mcp_revisions_snapshots_write( $post_id, $entries );
}

/**
 * Drop a snapshot that no longer describes anything (the call it guarded failed).
 *
 * @param int    $post_id Post id.
 * @param string $token   Snapshot token.
 * @return bool
 */
function bt_mcp_revisions_snapshot_discard( $post_id, $token ) {
	if ( ! bt_mcp_revisions_is_token( $token ) ) {
		return false;
	}
	$entries = bt_mcp_revisions_snapshots_raw( $post_id );
	$kept    = array();
	$found   = false;
	foreach ( $entries as $entry ) {
		if ( hash_equals( (string) $entry['token'], (string) $token ) ) {
			$found = true;
			continue;
		}
		$kept[] = $entry;
	}
	if ( ! $found ) {
		return false;
	}
	return bt_mcp_revisions_snapshots_write( $post_id, $kept );
}

