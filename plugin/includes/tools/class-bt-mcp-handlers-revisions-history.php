<?php
/**
 * BT-MCP history handlers (4 tools): wp_history_list, wp_history_get,
 * wp_history_diff, wp_history_apply.
 *
 * These are the thin wrappers PORT-PLAN section 11 D-6 asks for: the tool names
 * stay, but they read the revision timeline of one post plus the pre-change
 * snapshots the revision tools take, instead of Easy's change-log subsystem
 * (includes/history/*: change recorder, DB interceptor, redactor, rebuild
 * planner, schema). That subsystem is a stop condition and is not ported.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/history/class-history-list.php — the
 * limit/offset contract (default 50, cap 200) and the split between a summary
 * list and a payload read: a list never returns a body.
 * easy-mcp-ai/includes/tools/history/class-history-get.php — the
 * `content_before` / `revision_content` semantics: a history row's body is only
 * returned when the caller can read the parent post now, and when it cannot be
 * given back the response says why instead of omitting the key silently.
 * easy-mcp-ai/includes/tools/history/class-history-diff.php — comparing two
 * entries per field, reporting `changed_fields` for the fields that differ,
 * refusing a diff across two different objects, and comparing against the live
 * state when the second id is omitted.
 * easy-mcp-ai/includes/tools/history/class-history-apply.php — the idea that
 * applying history is a write to the live object that is itself recorded
 * (BT-MCP records it as a pre-change snapshot instead of a change-log row).
 * royal-mcp/includes/MCP/Undo_Store.php — `consume()`: a snapshot used once
 * cannot be replayed, which is what applying a token does here.
 *
 * Rewritten, not copied: Easy keys every one of these tools on a change-log row
 * id (`id`, `id_a`, `id_b`) from its own table. BT-MCP has no such table, so a
 * "history entry" here is either a WordPress revision (addressed by
 * `revision_id`, with `id` accepted as the upstream name) or a pre-change
 * snapshot (addressed by `token` plus the `post_id` it belongs to). The
 * cross-object filters (object_type, tool_name, wp_user_id, auth_source,
 * since/until) do not exist and are refused by name rather than ignored.
 *
 * `wp_history_diff` does NOT use core's `wp_text_diff()`: that function lives in
 * wp-admin/includes/revision.php, which is not loaded during a REST/MCP request,
 * so the draft's call would have fataled on every diff. Loading admin includes
 * into an MCP call is worse than not having a rendered HTML diff, so this port
 * computes a bounded field diff itself (common prefix/suffix trimmed, changed
 * line counts, a capped preview of each side).
 *
 * Danger: wp_history_apply overwrites the live title, body and excerpt. The
 * revision form is exactly `wp_restore_revision` (snapshot first, fail closed,
 * read back); the token form writes back a stored pre-change state and consumes
 * the token, so a wrong apply can itself be undone from the snapshot it takes
 * first. Not catalog-dangerous: per-post, capability-checked, and reversible.
 *
 * Helpers and the snapshot store come from
 * class-bt-mcp-handlers-revisions.php and -revisions-snapshots.php, which this
 * file require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-revisions.php';

/**
 * Diff one text field: what changed, how much, and a bounded preview.
 *
 * A common prefix/suffix trim rather than a full LCS: the question an MCP client
 * asks is "did this field change and where", and a full line alignment over a
 * 500 KB body is both slow and pointless to render into a JSON string.
 *
 * @param string $field  Field name (title, content, excerpt).
 * @param string $left   Old value.
 * @param string $right  New value.
 * @return array
 */
function bt_mcp_history_field_diff( $field, $left, $right ) {
	$left  = (string) $left;
	$right = (string) $right;

	$out = array(
		'field'        => (string) $field,
		'changed'      => ( $left !== $right ),
		'from_length'  => bt_mcp_revisions_length( $left ),
		'to_length'    => bt_mcp_revisions_length( $right ),
		'lines_added'  => 0,
		'lines_removed' => 0,
		'removed'      => array(),
		'added'        => array(),
		'preview_truncated' => false,
	);

	if ( ! $out['changed'] ) {
		return $out;
	}

	$left_lines  = preg_split( '/\r\n|\r|\n/', $left );
	$right_lines = preg_split( '/\r\n|\r|\n/', $right );
	$left_lines  = is_array( $left_lines ) ? $left_lines : array( '' );
	$right_lines = is_array( $right_lines ) ? $right_lines : array( '' );

	$left_count  = count( $left_lines );
	$right_count = count( $right_lines );

	$prefix = 0;
	while ( $prefix < $left_count && $prefix < $right_count && $left_lines[ $prefix ] === $right_lines[ $prefix ] ) {
		$prefix++;
	}

	$suffix = 0;
	while (
		$suffix < ( $left_count - $prefix ) &&
		$suffix < ( $right_count - $prefix ) &&
		$left_lines[ $left_count - 1 - $suffix ] === $right_lines[ $right_count - 1 - $suffix ]
	) {
		$suffix++;
	}

	$left_middle  = array_slice( $left_lines, $prefix, $left_count - $prefix - $suffix );
	$right_middle = array_slice( $right_lines, $prefix, $right_count - $prefix - $suffix );

	$out['lines_removed'] = count( $left_middle );
	$out['lines_added']   = count( $right_middle );
	$out['common_prefix_lines'] = $prefix;
	$out['common_suffix_lines'] = $suffix;

	if ( count( $left_middle ) > BT_MCP_REVISIONS_MAX_DIFF_LINES ) {
		$left_middle                = array_slice( $left_middle, 0, BT_MCP_REVISIONS_MAX_DIFF_LINES );
		$out['preview_truncated']   = true;
	}
	if ( count( $right_middle ) > BT_MCP_REVISIONS_MAX_DIFF_LINES ) {
		$right_middle               = array_slice( $right_middle, 0, BT_MCP_REVISIONS_MAX_DIFF_LINES );
		$out['preview_truncated']   = true;
	}

	$out['removed'] = array_values( $left_middle );
	$out['added']   = array_values( $right_middle );

	return $out;
}

/**
 * The three comparable fields of a revision or a post.
 *
 * @param WP_Post $object Revision or post.
 * @return array
 */
function bt_mcp_history_fields( $object ) {
	return array(
		'title'   => (string) $object->post_title,
		'content' => (string) $object->post_content,
		'excerpt' => (string) $object->post_excerpt,
	);
}

/**
 * Resolve a post id for the history tools.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_history_post_id( $args ) {
	return bt_mcp_revisions_required_post_id( $args );
}

/**
 * Refuse when a supplied post id points at something history cannot describe.
 *
 * @param int $post_id Post id.
 * @return WP_Post|WP_Error
 */
function bt_mcp_history_post( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post ' . $post_id . ' was not found.', array( 'status' => 404 ) );
	}
	if ( in_array( (string) $post->post_type, array( 'revision', 'attachment' ), true ) ) {
		return new WP_Error( 'bt_mcp_unsupported_post_type', 'Post ' . $post_id . ' is a ' . $post->post_type . '. History is tracked for posts and pages.', array( 'status' => 409 ) );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the change history of post ' . $post_id . '. Editing the post is required: history holds pre-publication content.', array( 'status' => 403 ) );
	}
	return $post;
}

/**
 * List one post's history: revisions plus the pre-change snapshots of this user,
 * newest first, paged.
 *
 * @param array $args post_id, limit, offset, include_snapshots.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_history_list( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_history_list' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'limit', 'offset', 'include_snapshots' ), 'wp_history_list' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$post_id = bt_mcp_history_post_id( $args );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	$post = bt_mcp_history_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	$limit  = array_key_exists( 'limit', $args ) && '' !== $args['limit'] ? absint( $args['limit'] ) : 50;
	$limit  = max( 1, min( BT_MCP_REVISIONS_MAX_HISTORY, $limit ) );
	$offset = array_key_exists( 'offset', $args ) && '' !== $args['offset'] ? absint( $args['offset'] ) : 0;
	$with_snapshots = bt_mcp_revisions_flag( $args, 'include_snapshots', true );

	$ids     = bt_mcp_revisions_ids( $post_id );
	$latest  = $ids ? (int) $ids[0] : 0;
	$entries = array();

	foreach ( $ids as $revision_id ) {
		$revision = wp_get_post_revision( $revision_id );
		if ( ! $revision ) {
			continue;
		}
		$stamp = strtotime( (string) $revision->post_date_gmt . ' UTC' );
		if ( ! $stamp ) {
			$stamp = strtotime( (string) $revision->post_date );
		}
		$entries[] = array_merge(
			bt_mcp_revisions_shape( $revision, $latest ),
			array(
				'kind'     => 'revision',
				'sort_key' => (int) $stamp,
			)
		);
	}

	$snapshots = $with_snapshots ? bt_mcp_revisions_snapshots( $post_id, true ) : array();
	foreach ( $snapshots as $snapshot ) {
		$summary                 = bt_mcp_revisions_snapshot_summary( $snapshot );
		$summary['kind']         = 'pre_change_snapshot';
		$summary['sort_key']     = isset( $snapshot['created_at'] ) ? (int) $snapshot['created_at'] : 0;
		$entries[]               = $summary;
	}

	usort(
		$entries,
		static function ( $a, $b ) {
			$ak = isset( $a['sort_key'] ) ? (int) $a['sort_key'] : 0;
			$bk = isset( $b['sort_key'] ) ? (int) $b['sort_key'] : 0;
			if ( $ak === $bk ) {
				return strcmp( (string) $b['kind'], (string) $a['kind'] );
			}
			return ( $bk <=> $ak );
		}
	);

	$total = count( $entries );
	$page  = array_slice( $entries, $offset, $limit );
	foreach ( $page as $index => $entry ) {
		unset( $page[ $index ]['sort_key'] );
	}

	return array(
		'post_id'           => $post_id,
		'count'             => count( $page ),
		'total'             => $total,
		'limit'             => $limit,
		'offset'            => $offset,
		'total_revisions'   => count( $ids ),
		'snapshots_included' => $with_snapshots,
		'history'           => array_values( $page ),
	);
}

/**
 * Read one history entry: a revision in full with the body it replaced, or a
 * stored snapshot body.
 *
 * Exactly one of `revision_id` (alias `id`) and `token` is required. A token
 * also needs `post_id`, because snapshots are stored per post.
 *
 * @param array $args post_id (required with token, cross-checked with a revision), revision_id, id, token.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_history_get( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_history_get' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'revision_id', 'id', 'token' ), 'wp_history_get' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$has_token = array_key_exists( 'token', $args ) && null !== $args['token'] && '' !== $args['token'];
	$has_rev   = ( array_key_exists( 'revision_id', $args ) && '' !== $args['revision_id'] && null !== $args['revision_id'] )
		|| ( array_key_exists( 'id', $args ) && '' !== $args['id'] && null !== $args['id'] );

	if ( $has_token && $has_rev ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'Send either a history revision (revision_id / id) or a snapshot token, not both.', array( 'status' => 400 ) );
	}

	if ( $has_token ) {
		if ( ! bt_mcp_revisions_is_token( $args['token'] ) ) {
			return new WP_Error( 'bt_mcp_invalid_token', 'token must be 32 lowercase hex characters, as returned in undo.token by wp_restore_revision, wp_delete_revision or wp_history_apply.', array( 'status' => 400 ) );
		}
		$post_id = bt_mcp_history_post_id( $args );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		$post = bt_mcp_history_post( $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$snapshot = bt_mcp_revisions_snapshot_read( $post_id, (string) $args['token'] );
		if ( ! $snapshot ) {
			return new WP_Error( 'bt_mcp_not_found', 'No snapshot with that token is available for post ' . $post_id . '. It may have expired (' . (int) ( BT_MCP_REVISIONS_SNAPSHOT_TTL / 3600 ) . ' hours), been applied already, or belong to another user.', array( 'status' => 404 ) );
		}

		$out                = bt_mcp_revisions_snapshot_summary( $snapshot );
		$state              = isset( $snapshot['state'] ) && is_array( $snapshot['state'] ) ? $snapshot['state'] : array();
		$out['title']       = isset( $state['title'] ) ? (string) $state['title'] : '';
		$out['content']     = isset( $state['content'] ) ? (string) $state['content'] : '';
		$out['excerpt']     = isset( $state['excerpt'] ) ? (string) $state['excerpt'] : '';
		$out['content_length'] = bt_mcp_revisions_length( $out['content'] );
		if ( empty( $snapshot['content_stored'] ) ) {
			$out['content_unavailable'] = 'The body was over ' . BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES . ' bytes when this snapshot was taken, so only its metadata was stored.';
		}
		return $out;
	}

	$target = bt_mcp_revisions_target( $args, 'edit_post' );
	if ( is_wp_error( $target ) ) {
		return $target;
	}

	$revision   = $target['revision'];
	$ids        = bt_mcp_revisions_ids( $target['post_id'] );
	$latest     = $ids ? (int) $ids[0] : 0;
	$position   = array_search( (int) $target['revision_id'], $ids, true );
	$previous   = ( false !== $position && isset( $ids[ $position + 1 ] ) ) ? (int) $ids[ $position + 1 ] : 0;
	$before_rev = $previous ? wp_get_post_revision( $previous ) : null;

	$out                   = bt_mcp_revisions_shape( $revision, $latest );
	$out['kind']           = 'revision';
	$out['content']        = (string) $revision->post_content;
	$out['content_bytes']  = strlen( (string) $revision->post_content );
	$out['previous_revision_id'] = $previous;
	$out['content_before'] = $before_rev ? (string) $before_rev->post_content : null;
	if ( ! $before_rev ) {
		$out['content_before_unavailable'] = 'not_recorded — this is the oldest revision of the post, so there is no earlier body to compare with.';
	}

	return $out;
}

/**
 * Diff two revisions of one post, or one revision against the live post.
 *
 * @param array $args from_revision_id, to_revision_id (optional = live), post_id (optional, cross-checked), fields.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_history_diff( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_history_diff' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'from_revision_id', 'to_revision_id', 'post_id', 'fields' ), 'wp_history_diff' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	if ( ! array_key_exists( 'from_revision_id', $args ) || '' === $args['from_revision_id'] || null === $args['from_revision_id'] ) {
		return new WP_Error( 'bt_mcp_missing_args', 'from_revision_id is required (the older revision from wp_list_revisions).', array( 'status' => 400 ) );
	}

	$allowed_fields = array( 'title', 'content', 'excerpt' );
	$fields         = $allowed_fields;
	if ( array_key_exists( 'fields', $args ) && null !== $args['fields'] && '' !== $args['fields'] ) {
		if ( ! is_array( $args['fields'] ) || ! $args['fields'] ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'fields must be a non-empty array drawn from: ' . implode( ', ', $allowed_fields ) . '.', array( 'status' => 400 ) );
		}
		$fields = array();
		foreach ( $args['fields'] as $field ) {
			$field = is_string( $field ) ? strtolower( trim( $field ) ) : '';
			if ( ! in_array( $field, $allowed_fields, true ) ) {
				return new WP_Error( 'bt_mcp_invalid_arg', 'Unknown diff field "' . $field . '". Use: ' . implode( ', ', $allowed_fields ) . '.', array( 'status' => 400 ) );
			}
			$fields[] = $field;
		}
	}

	$from = wp_get_post_revision( absint( $args['from_revision_id'] ) );
	if ( ! $from || 'revision' !== $from->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'from_revision_id ' . absint( $args['from_revision_id'] ) . ' is not a revision.', array( 'status' => 404 ) );
	}

	$post_id = (int) $from->post_parent;
	if ( $post_id <= 0 || ! get_post( $post_id ) ) {
		return new WP_Error( 'bt_mcp_orphan_revision', 'from_revision_id ' . (int) $from->ID . ' has no parent post, so there is nothing to diff against.', array( 'status' => 409 ) );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the history of post ' . $post_id . '.', array( 'status' => 403 ) );
	}
	if ( array_key_exists( 'post_id', $args ) && null !== $args['post_id'] && '' !== $args['post_id'] && absint( $args['post_id'] ) !== $post_id ) {
		return new WP_Error( 'bt_mcp_revision_mismatch', 'from_revision_id ' . (int) $from->ID . ' belongs to post ' . $post_id . ', not ' . absint( $args['post_id'] ) . '.', array( 'status' => 400 ) );
	}

	$live = false;
	if ( array_key_exists( 'to_revision_id', $args ) && null !== $args['to_revision_id'] && '' !== $args['to_revision_id'] ) {
		$to = wp_get_post_revision( absint( $args['to_revision_id'] ) );
		if ( ! $to || 'revision' !== $to->post_type ) {
			return new WP_Error( 'bt_mcp_not_found', 'to_revision_id ' . absint( $args['to_revision_id'] ) . ' is not a revision.', array( 'status' => 404 ) );
		}
		if ( (int) $to->post_parent !== $post_id ) {
			return new WP_Error(
				'bt_mcp_revision_mismatch',
				'revision ' . (int) $from->ID . ' belongs to post ' . $post_id . ' and revision ' . (int) $to->ID . ' to post ' . (int) $to->post_parent . '. A diff is only meaningful within one post.',
				array( 'status' => 400 )
			);
		}
		$to_label = (int) $to->ID;
	} else {
		$to       = get_post( $post_id );
		$live     = true;
		$to_label = 'live';
	}

	$left  = bt_mcp_history_fields( $from );
	$right = bt_mcp_history_fields( $to );

	if ( strlen( $left['content'] ) > BT_MCP_REVISIONS_MAX_DIFF_BYTES || strlen( $right['content'] ) > BT_MCP_REVISIONS_MAX_DIFF_BYTES ) {
		return new WP_Error(
			'bt_mcp_too_large',
			'A body is over the ' . BT_MCP_REVISIONS_MAX_DIFF_BYTES . '-byte diff cap (' . strlen( $left['content'] ) . ' vs ' . strlen( $right['content'] ) . ' bytes). Diff a narrower range, or read both revisions with wp_get_revision.',
			array( 'status' => 413 )
		);
	}

	$diffs          = array();
	$changed_fields = array();
	foreach ( $fields as $field ) {
		$diff             = bt_mcp_history_field_diff( $field, $left[ $field ], $right[ $field ] );
		$diffs[ $field ]  = $diff;
		if ( $diff['changed'] ) {
			$changed_fields[] = $field;
		}
	}

	return array(
		'post_id'         => $post_id,
		'from'            => (int) $from->ID,
		'to'              => $to_label,
		'against_live'    => $live,
		'identical'       => empty( $changed_fields ),
		'changed_fields'  => $changed_fields,
		'fields'          => $diffs,
	);
}

/**
 * Apply a revision, or a stored snapshot, over the live post.
 *
 * @param array $args post_id (required with token, cross-checked with a revision), revision_id, id, token.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_history_apply( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_history_apply' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'revision_id', 'id', 'token' ), 'wp_history_apply' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$has_token = array_key_exists( 'token', $args ) && null !== $args['token'] && '' !== $args['token'];
	$has_rev   = ( array_key_exists( 'revision_id', $args ) && '' !== $args['revision_id'] && null !== $args['revision_id'] )
		|| ( array_key_exists( 'id', $args ) && '' !== $args['id'] && null !== $args['id'] );

	if ( $has_token && $has_rev ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'Send either revision_id (or id) or a snapshot token, not both.', array( 'status' => 400 ) );
	}
	if ( ! $has_token && ! $has_rev ) {
		return new WP_Error( 'bt_mcp_missing_args', 'revision_id (or id) is required, or token to re-apply a stored snapshot.', array( 'status' => 400 ) );
	}

	if ( $has_rev ) {
		$target = bt_mcp_revisions_target( $args, 'edit_post' );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		return bt_mcp_revisions_restore_target( $target, 'wp_history_apply', array( 'applied' => true, 'source' => 'revision' ) );
	}

	if ( ! bt_mcp_revisions_is_token( $args['token'] ) ) {
		return new WP_Error( 'bt_mcp_invalid_token', 'token must be 32 lowercase hex characters, as returned in undo.token.', array( 'status' => 400 ) );
	}

	$post_id = bt_mcp_history_post_id( $args );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	$post = bt_mcp_history_post( $post_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}

	$token    = (string) $args['token'];
	$snapshot = bt_mcp_revisions_snapshot_read( $post_id, $token );
	if ( ! $snapshot ) {
		return new WP_Error( 'bt_mcp_not_found', 'No snapshot with that token is available for post ' . $post_id . '. It may have expired, been applied already, or belong to another user.', array( 'status' => 404 ) );
	}
	if ( empty( $snapshot['content_stored'] ) ) {
		return new WP_Error( 'bt_mcp_snapshot_incomplete', 'That snapshot stored metadata only (the body was over ' . BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES . ' bytes), so there is nothing to apply.', array( 'status' => 409 ) );
	}

	$state  = isset( $snapshot['state'] ) && is_array( $snapshot['state'] ) ? $snapshot['state'] : array();
	$before = array(
		'title'   => (string) $post->post_title,
		'content' => (string) $post->post_content,
		'excerpt' => (string) $post->post_excerpt,
	);

	$summary  = 'Apply snapshot ' . substr( $token, 0, 8 ) . ' over post ' . $post_id . ' (' . bt_mcp_revisions_length( $before['content'] ) . ' chars of the current body).';
	$envelope = bt_mcp_revisions_snapshot_store( $post_id, 'wp_history_apply', $summary, $before, 0 );
	if ( is_wp_error( $envelope ) ) {
		return $envelope;
	}

	$result = wp_update_post(
		wp_slash(
			array(
				'ID'           => $post_id,
				'post_title'   => isset( $state['title'] ) ? (string) $state['title'] : '',
				'post_content' => isset( $state['content'] ) ? (string) $state['content'] : '',
				'post_excerpt' => isset( $state['excerpt'] ) ? (string) $state['excerpt'] : '',
			)
		),
		true
	);

	if ( is_wp_error( $result ) ) {
		bt_mcp_revisions_snapshot_discard( $post_id, $envelope['token'] );
		return new WP_Error( 'bt_mcp_apply_failed', 'WordPress refused the write: ' . $result->get_error_message() . ' Nothing was written.', array( 'status' => 500 ) );
	}
	$uid = (int) get_current_user_id();
	if ( $uid > 0 ) {
		update_post_meta( $post_id, '_edit_last', $uid );
	}

	bt_mcp_revisions_snapshot_consume( $post_id, $token );

	$after   = get_post( $post_id );
	$changed = array();
	if ( $after ) {
		if ( (string) $after->post_title !== $before['title'] ) {
			$changed[] = 'title';
		}
		if ( (string) $after->post_content !== $before['content'] ) {
			$changed[] = 'content';
		}
		if ( (string) $after->post_excerpt !== $before['excerpt'] ) {
			$changed[] = 'excerpt';
		}
	}

	$ids          = bt_mcp_revisions_ids( $post_id );
	$new_revision = $ids ? (int) $ids[0] : 0;

	return array(
		'applied'         => true,
		'source'          => 'snapshot',
		'consumed'        => true,
		'post_id'         => $post_id,
		'changed'         => ! empty( $changed ),
		'fields_applied'  => $changed,
		'new_revision_id' => $new_revision,
		'state'           => array(
			'title'          => $after ? (string) $after->post_title : '',
			'content_length' => $after ? bt_mcp_revisions_length( (string) $after->post_content ) : 0,
			'excerpt_length' => $after ? bt_mcp_revisions_length( (string) $after->post_excerpt ) : 0,
		),
		'undo'            => $envelope,
	);
}
