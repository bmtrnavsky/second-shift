<?php
/**
 * BT-MCP revision handlers (4 tools): wp_list_revisions, wp_get_revision,
 * wp_restore_revision, wp_delete_revision. The snapshot store they share is
 * class-bt-mcp-handlers-revisions-snapshots.php; the four wp_history_* wrappers
 * are class-bt-mcp-handlers-revisions-history.php (PORT-PLAN section 3 split).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/revisions/class-list-revisions.php — the paging
 * envelope (per_page 1-100, page, total, total_pages), `content_length` instead
 * of the full body in a list, and the warning that WordPress requires edit-level
 * access to the specific parent post whatever the tool's own capability says.
 * easy-mcp-ai/includes/tools/revisions/class-get-revision.php — the
 * post_id + revision_id pair (the revision must belong to the post the caller
 * named), and the author/date/title/content/excerpt shape.
 * easy-mcp-ai/includes/tools/revisions/class-restore-revision.php — the
 * revision → parent lookup, `edit_post` on the parent before any write, the
 * `wp_restore_post_revision()` failure handling, the
 * {restored, post_id, revision_id} envelope and the note that core returns the
 * parent id, not a revision id.
 * easy-mcp-ai/includes/tools/revisions/class-delete-revision.php — the
 * distinction between `delete_post` on the parent and `delete_post` on the
 * revision itself (core's map_meta_cap answers do_not_allow for a revision, so
 * every user is refused), and the instruction to cap history with
 * WP_POST_REVISIONS instead of deleting one revision at a time.
 * royal-mcp/includes/MCP/Undo_Store.php — the undo-store idiom only:
 * `store()` returns a random 32-hex token plus expiry and a summary,
 * `read()` treats malformed/unknown/decode-failed/expired/foreign-owner rows as
 * the same opaque null and prunes lazily, `consume()` marks a token used so it
 * cannot be replayed, rows are stored with autoload off, and a snapshot is
 * written BEFORE the destructive call it protects.
 *
 * Rewritten, not copied: Easy's four revision tools go through
 * `rest_request()` on `/wp/v2/<rest_base>/<post>/revisions`, which needs a REST
 * base per post type and drags the REST stack into an MCP call; they read with
 * `context=edit` and therefore require `edit_post` while declaring `read`,
 * which is the widening the draft copied. This port calls the core revision
 * APIs directly, gates every read and write with `edit_post` on the parent (a
 * revision body is pre-publication content), keeps `post_id` optional but
 * cross-checked when sent (Easy requires it), and refuses revisions of
 * attachments and orphans instead of writing into them.
 *
 * The snapshot store is a deliberate simplification of Royal's Undo_Store; the
 * per-post ring, the TTL, the owner gate and the "store before you destroy" rule
 * live in class-bt-mcp-handlers-revisions-snapshots.php, whose header explains
 * where it deviates and why.
 *
 * Danger: wp_restore_revision overwrites the live title, body and excerpt of a
 * post with the revision's (core then saves the pre-restore state as a new
 * revision, so the restore is itself undoable). wp_delete_revision is
 * irreversible — it deletes the revision row and its meta, and core has no
 * trash for revisions. Both snapshot the state they are about to overwrite or
 * destroy, and both fail closed when the snapshot cannot be stored. Neither is
 * catalog-dangerous (they are per-post, capability-checked, and recoverable
 * through the snapshot), which is what PORT-PLAN section 2 B6 says.
 *
 * Gate 1 runs in the dispatcher (BT_MCP_Capabilities::check_call()); gate 2 is
 * `edit_post` (or `delete_post` for the irreversible delete) on the parent post,
 * before any read of the body or any write. The history file require_once's
 * this one for the helpers below; a dispatch loads one handler file plus this
 * one and never a sibling domain it does not use.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-revisions-snapshots.php';

if ( ! defined( 'BT_MCP_REVISIONS_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_PER_PAGE', 100 );
}
if ( ! defined( 'BT_MCP_REVISIONS_DEFAULT_PER_PAGE' ) ) {
	define( 'BT_MCP_REVISIONS_DEFAULT_PER_PAGE', 20 );
}
if ( ! defined( 'BT_MCP_REVISIONS_MAX_HISTORY' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_HISTORY', 200 );
}
if ( ! defined( 'BT_MCP_REVISIONS_MAX_DIFF_BYTES' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_DIFF_BYTES', 524288 );
}
if ( ! defined( 'BT_MCP_REVISIONS_MAX_DIFF_LINES' ) ) {
	define( 'BT_MCP_REVISIONS_MAX_DIFF_LINES', 40 );
}

/**
 * Character length of a body, so `content_length` matches Easy's mb_strlen()
 * behaviour on hosts without mbstring.
 *
 * @param string $text Text.
 * @return int
 */
function bt_mcp_revisions_length( $text ) {
	$text = (string) $text;
	return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $text ) : strlen( $text );
}

/**
 * Argument names outside a tool's contract, so they can be refused by name
 * instead of ignored (PORT-PLAN section 3, B2/B4/B5 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_revisions_unknown_args( $args, $allowed ) {
	return bt_mcp_unknown_args( $args, $allowed );
}

/**
 * Refuse a request that carries argument names the tool does not implement.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @param string   $tool    Tool name, for the message.
 * @return true|WP_Error
 */
function bt_mcp_revisions_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool );
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when the argument is absent.
 * @return bool
 */
function bt_mcp_revisions_flag( $args, $key, $default = false ) {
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
 * Resolve the revision id argument (`revision_id`, with `id` accepted as an
 * alias because Easy's history tools call it `id`).
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_revisions_revision_id( $args ) {
	$found = array();
	foreach ( array( 'revision_id', 'id' ) as $name ) {
		if ( array_key_exists( $name, $args ) && null !== $args[ $name ] && '' !== $args[ $name ] ) {
			$found[ $name ] = absint( $args[ $name ] );
		}
	}
	if ( ! $found ) {
		return new WP_Error( 'bt_mcp_missing_args', 'revision_id is required (the revision id from wp_list_revisions).', array( 'status' => 400 ) );
	}
	if ( count( $found ) > 1 && count( array_unique( $found ) ) > 1 ) {
		return new WP_Error(
			'bt_mcp_conflicting_args',
			'revision_id and id disagree (' . absint( $args['revision_id'] ) . ' vs ' . absint( $args['id'] ) . '). Send one of them.',
			array( 'status' => 400 )
		);
	}
	$revision_id = (int) reset( $found );
	if ( $revision_id <= 0 ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'revision_id must be a positive integer.', array( 'status' => 400 ) );
	}
	return $revision_id;
}

/**
 * Resolve the required `post_id` argument.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_revisions_required_post_id( $args ) {
	if ( ! array_key_exists( 'post_id', $args ) || null === $args['post_id'] || '' === $args['post_id'] ) {
		return new WP_Error( 'bt_mcp_missing_args', 'post_id is required (the parent post id from wp_list_posts).', array( 'status' => 400 ) );
	}
	$post_id = absint( $args['post_id'] );
	if ( $post_id <= 0 ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'post_id must be a positive integer.', array( 'status' => 400 ) );
	}
	return $post_id;
}

/**
 * Revision ids of a post, newest first.
 *
 * WP_Query with `fields => ids`, so a post with hundreds of revisions does not
 * load every body into memory just to count them.
 *
 * @param int $post_id Parent post id.
 * @return int[]
 */
function bt_mcp_revisions_ids( $post_id ) {
	$ids = wp_get_post_revisions(
		$post_id,
		array(
			'fields'         => 'ids',
			'posts_per_page' => -1,
			'order'          => 'DESC',
			'orderby'        => 'date ID',
		)
	);
	$out = array();
	foreach ( (array) $ids as $id ) {
		$out[] = absint( $id );
	}
	return $out;
}

/**
 * Shape one revision for tool output. Never includes the body.
 *
 * @param WP_Post $revision  Revision object.
 * @param int     $latest_id Newest revision id of the same post (0 to omit).
 * @return array
 */
function bt_mcp_revisions_shape( $revision, $latest_id = 0 ) {
	return array(
		'revision_id'    => (int) $revision->ID,
		'post_id'        => (int) $revision->post_parent,
		'author'         => (int) $revision->post_author,
		'date'           => (string) $revision->post_date,
		'date_gmt'       => (string) $revision->post_date_gmt,
		'title'          => (string) $revision->post_title,
		'excerpt'        => (string) $revision->post_excerpt,
		'content_length' => bt_mcp_revisions_length( (string) $revision->post_content ),
		'is_latest'      => ( $latest_id > 0 && (int) $revision->ID === (int) $latest_id ),
	);
}

/**
 * Resolve and authorise a revision target.
 *
 * Checks, in order: the revision exists and is a revision, it has a parent, the
 * parent still exists, the parent is a post we can restore into (not a revision,
 * not an attachment), a `post_id` argument agrees with the real parent, and the
 * caller holds $cap on that parent. Nothing is read from or written to the post
 * before all of that passes.
 *
 * @param array  $args Handler arguments.
 * @param string $cap  Meta capability: edit_post, or delete_post for the delete.
 * @return array|WP_Error Keys: revision, revision_id, post_id, parent.
 */
function bt_mcp_revisions_target( $args, $cap = 'edit_post' ) {
	$revision_id = bt_mcp_revisions_revision_id( $args );
	if ( is_wp_error( $revision_id ) ) {
		return $revision_id;
	}

	$revision = wp_get_post_revision( $revision_id );
	if ( ! $revision || 'revision' !== $revision->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'Revision ' . $revision_id . ' was not found. Revision ids come from wp_list_revisions, not from wp_get_post.', array( 'status' => 404 ) );
	}

	$post_id = (int) $revision->post_parent;
	if ( $post_id <= 0 ) {
		return new WP_Error( 'bt_mcp_orphan_revision', 'Revision ' . $revision_id . ' has no parent post, so there is nothing to read or change.', array( 'status' => 409 ) );
	}

	$parent = get_post( $post_id );
	if ( ! $parent ) {
		return new WP_Error( 'bt_mcp_not_found', 'The parent post ' . $post_id . ' of revision ' . $revision_id . ' no longer exists.', array( 'status' => 404 ) );
	}

	if ( in_array( (string) $parent->post_type, array( 'revision', 'attachment' ), true ) ) {
		return new WP_Error(
			'bt_mcp_unsupported_post_type',
			'Revision ' . $revision_id . ' belongs to a ' . $parent->post_type . '. Post revisions are handled here; attachment revisions (image edits) are not. Use wp_get_media / wp_update_media.',
			array( 'status' => 409 )
		);
	}

	if ( array_key_exists( 'post_id', $args ) && null !== $args['post_id'] && '' !== $args['post_id'] ) {
		$given = absint( $args['post_id'] );
		if ( $given > 0 && $given !== $post_id ) {
			return new WP_Error(
				'bt_mcp_revision_mismatch',
				'Revision ' . $revision_id . ' belongs to post ' . $post_id . ', not ' . $given . '. Nothing was changed.',
				array( 'status' => 400 )
			);
		}
	}

	if ( ! current_user_can( $cap, $post_id ) ) {
		$verb = ( 'delete_post' === $cap ) ? 'delete revisions of' : 'read or change the revision history of';
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot ' . $verb . ' post ' . $post_id . '. Editing the post is required for its revisions.', array( 'status' => 403 ) );
	}

	return array(
		'revision'    => $revision,
		'revision_id' => $revision_id,
		'post_id'     => $post_id,
		'parent'      => $parent,
	);
}

/* -------------------------------------------------------------- handlers */

/**
 * List a post's revisions, newest first, with paging.
 *
 * @param array $args post_id, per_page, page.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_revisions( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_revisions' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'per_page', 'page' ), 'wp_list_revisions' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$post_id = bt_mcp_revisions_required_post_id( $args );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post ' . $post_id . ' was not found.', array( 'status' => 404 ) );
	}
	if ( in_array( (string) $post->post_type, array( 'revision', 'attachment' ), true ) ) {
		return new WP_Error( 'bt_mcp_unsupported_post_type', 'Post ' . $post_id . ' is a ' . $post->post_type . '; this tool lists revisions of posts and pages.', array( 'status' => 409 ) );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the revision history of post ' . $post_id . '. Editing the post is required: a revision holds pre-publication content.', array( 'status' => 403 ) );
	}

	$per_page = array_key_exists( 'per_page', $args ) && '' !== $args['per_page'] ? absint( $args['per_page'] ) : BT_MCP_REVISIONS_DEFAULT_PER_PAGE;
	$per_page = max( 1, min( BT_MCP_REVISIONS_MAX_PER_PAGE, $per_page ) );
	$page     = array_key_exists( 'page', $args ) && '' !== $args['page'] ? absint( $args['page'] ) : 1;
	$page     = max( 1, $page );

	$ids         = bt_mcp_revisions_ids( $post_id );
	$total       = count( $ids );
	$total_pages = (int) ceil( $total / $per_page );
	$latest      = $total > 0 ? (int) $ids[0] : 0;
	$slice       = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );

	$items = array();
	foreach ( $slice as $revision_id ) {
		$revision = wp_get_post_revision( $revision_id );
		if ( $revision ) {
			$items[] = bt_mcp_revisions_shape( $revision, $latest );
		}
	}

	return array(
		'post_id'            => $post_id,
		'count'              => count( $items ),
		'total'              => $total,
		'total_pages'        => $total_pages,
		'page'               => $page,
		'per_page'           => $per_page,
		'latest_revision_id' => $latest,
		'revisions'          => $items,
	);
}

/**
 * Read one revision in full.
 *
 * @param array $args post_id (optional, cross-checked), revision_id (or id).
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_revision( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_revision' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'revision_id', 'id' ), 'wp_get_revision' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$target = bt_mcp_revisions_target( $args, 'edit_post' );
	if ( is_wp_error( $target ) ) {
		return $target;
	}

	$revision = $target['revision'];
	$ids      = bt_mcp_revisions_ids( $target['post_id'] );
	$latest   = $ids ? (int) $ids[0] : 0;
	$position = array_search( (int) $target['revision_id'], $ids, true );
	$previous = ( false !== $position && isset( $ids[ $position + 1 ] ) ) ? (int) $ids[ $position + 1 ] : 0;

	$out                         = bt_mcp_revisions_shape( $revision, $latest );
	$out['content']              = (string) $revision->post_content;
	$out['content_bytes']        = strlen( (string) $revision->post_content );
	$out['previous_revision_id'] = $previous;

	return $out;
}

/**
 * Restore a revision over the live post.
 *
 * Snapshot first (fail closed), then restore through core, then read back. A
 * WP_Error from core is reported as an error — the draft only tested `false`,
 * so a core refusal came back as `restored: true`.
 *
 * @param array $args post_id (optional, cross-checked), revision_id (or id).
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_restore_revision( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_restore_revision' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'revision_id', 'id' ), 'wp_restore_revision' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$target = bt_mcp_revisions_target( $args, 'edit_post' );
	if ( is_wp_error( $target ) ) {
		return $target;
	}

	return bt_mcp_revisions_restore_target( $target, 'wp_restore_revision', array() );
}

/**
 * Perform a restore for a resolved, authorised target.
 *
 * Shared by wp_restore_revision and wp_history_apply so there is exactly one
 * write path (and exactly one gate call per dispatch).
 *
 * @param array  $target Resolved target from bt_mcp_revisions_target().
 * @param string $tool   Tool name recorded on the snapshot.
 * @param array  $extra  Extra response keys (e.g. applied for history_apply).
 * @return array|WP_Error
 */
function bt_mcp_revisions_restore_target( $target, $tool, $extra ) {
	$parent  = $target['parent'];
	$post_id = (int) $target['post_id'];

	// Re-assert the object cap right before the write, so this helper stays safe
	// even if a future caller forgets to run bt_mcp_revisions_target() first.
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot restore a revision over post ' . $post_id . '.', array( 'status' => 403 ) );
	}

	$before  = array(
		'title'   => (string) $parent->post_title,
		'content' => (string) $parent->post_content,
		'excerpt' => (string) $parent->post_excerpt,
	);

	$summary  = 'Restore revision ' . (int) $target['revision_id'] . ' over post ' . $post_id . ' (' . bt_mcp_revisions_length( $before['content'] ) . ' chars of the current body).';
	$envelope = bt_mcp_revisions_snapshot_store( $post_id, $tool, $summary, $before, (int) $target['revision_id'] );
	if ( is_wp_error( $envelope ) ) {
		return $envelope;
	}

	$result = wp_restore_post_revision( (int) $target['revision_id'] );
	if ( is_wp_error( $result ) ) {
		bt_mcp_revisions_snapshot_discard( $post_id, $envelope['token'] );
		return new WP_Error(
			'bt_mcp_restore_failed',
			'WordPress refused the restore: ' . $result->get_error_message() . ' Nothing was written.',
			array( 'status' => 500 )
		);
	}
	if ( ! $result ) {
		bt_mcp_revisions_snapshot_discard( $post_id, $envelope['token'] );
		return new WP_Error( 'bt_mcp_restore_failed', 'Restore failed: WordPress returned no parent post id. Nothing was written.', array( 'status' => 500 ) );
	}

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

	return array_merge(
		array(
			'restored'        => true,
			'post_id'         => $post_id,
			'revision_id'     => (int) $target['revision_id'],
			'changed'         => ! empty( $changed ),
			'fields_restored' => $changed,
			'new_revision_id' => $new_revision,
			'state'           => array(
				'title'          => $after ? (string) $after->post_title : '',
				'content_length' => $after ? bt_mcp_revisions_length( (string) $after->post_content ) : 0,
				'excerpt_length' => $after ? bt_mcp_revisions_length( (string) $after->post_excerpt ) : 0,
			),
			'undo'            => $envelope,
		),
		$extra
	);
}

/**
 * Delete one revision permanently.
 *
 * Needs `delete_post` on the parent (not `edit_post`): this is the irreversible
 * branch, and PORT-PLAN section 4 item 5 makes the object cap the narrow one.
 * The revision body is snapshotted first so the content survives the delete and
 * can be read back with wp_history_get + the returned token.
 *
 * @param array $args post_id (optional, cross-checked), revision_id (or id).
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_revision( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_revision' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args   = is_array( $args ) ? $args : array();
	$refuse = bt_mcp_revisions_reject_unknown_args( $args, array( 'post_id', 'revision_id', 'id' ), 'wp_delete_revision' );
	if ( is_wp_error( $refuse ) ) {
		return $refuse;
	}

	$target = bt_mcp_revisions_target( $args, 'delete_post' );
	if ( is_wp_error( $target ) ) {
		return $target;
	}

	$revision = $target['revision'];
	$post_id  = (int) $target['post_id'];
	$state    = array(
		'title'   => (string) $revision->post_title,
		'content' => (string) $revision->post_content,
		'excerpt' => (string) $revision->post_excerpt,
	);

	$summary  = 'Delete revision ' . (int) $target['revision_id'] . ' of post ' . $post_id . ' (' . bt_mcp_revisions_length( $state['content'] ) . ' chars).';
	$envelope = bt_mcp_revisions_snapshot_store( $post_id, 'wp_delete_revision', $summary, $state, (int) $target['revision_id'] );
	if ( is_wp_error( $envelope ) ) {
		return $envelope;
	}

	$deleted = wp_delete_post_revision( (int) $target['revision_id'] );
	if ( ! $deleted ) {
		bt_mcp_revisions_snapshot_discard( $post_id, $envelope['token'] );
		return new WP_Error( 'bt_mcp_delete_failed', 'WordPress could not delete revision ' . (int) $target['revision_id'] . '. Nothing was changed.', array( 'status' => 500 ) );
	}

	$remaining = bt_mcp_revisions_ids( $post_id );
	$note      = 'Core refuses single-revision deletes through its capability layer (map_meta_cap answers do_not_allow for a revision), so this deletes through wp_delete_post_revision() the way WP-CLI does.';
	if ( empty( $envelope['content_stored'] ) ) {
		$note .= ' The body was too large to snapshot (>' . BT_MCP_REVISIONS_MAX_SNAPSHOT_BYTES . ' bytes), so it is not recoverable.';
	} else {
		$note .= ' The body was snapshotted first: wp_history_get with this post_id and token ' . $envelope['token'] . ' returns it.';
	}

	return array(
		'deleted'     => true,
		'revision_id' => (int) $target['revision_id'],
		'post_id'     => $post_id,
		'remaining'   => count( $remaining ),
		'undo'        => $envelope,
		'note'        => $note,
	);
}
