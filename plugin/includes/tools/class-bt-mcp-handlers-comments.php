<?php
/**
 * BT-MCP comments handlers (13 tools): list, get, create, reply, update,
 * delete, six moderation transitions and one bulk moderation call.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/comments/class-{list-comments,get-comment,create-comment,
 * reply-to-comment,update-comment,delete-comment,approve-comment,
 * unapprove-comment,spam-comment,unspam-comment,trash-comment,
 * untrash-comment,bulk-moderate-comments}.php and
 * includes/tools/comments/trait-comment-moderation.php (GPLv2+) as base:
 * moderate_comments gate 1 plus edit_comment object checks, the no-op
 * detection that reports changed=false, refusal to moderate a block-editor
 * note, refusal when the parent post is in the trash, the
 * EMPTY_TRASH_DAYS=0 trash guard, per-status core moderation functions and
 * the bulk cap of 100 IDs.
 *
 * Rewritten, not copied: no REST round-trip (core get_comments /
 * wp_insert_comment / wp_update_comment / wp_delete_comment /
 * wp_spam_comment / wp_trash_comment / wp_unspam_comment / wp_untrash_comment),
 * so reply permission is checked with read_post on the parent post and the
 * moderation transitions call the function that fires the matching core
 * action instead of writing comment_approved directly. Comment author IP and
 * user agent are never returned. A bulk delete is refused: wp_delete_comment
 * has no per-item preview, so permanent deletion stays a single-comment call.
 *
 * Danger: wp_delete_comment force=true is irreversible; wp_trash_comment is
 * refused when trash is disabled, because core would delete permanently.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_COMMENTS_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_COMMENTS_MAX_PER_PAGE', 100 );
}
if ( ! defined( 'BT_MCP_COMMENTS_MAX_BULK' ) ) {
	define( 'BT_MCP_COMMENTS_MAX_BULK', 100 );
}
if ( ! defined( 'BT_MCP_COMMENTS_MAX_BODY_BYTES' ) ) {
	define( 'BT_MCP_COMMENTS_MAX_BODY_BYTES', 65536 );
}

/**
 * Resolve a comment ID from id or comment_id.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_comments_id( $args ) {
	foreach ( array( 'id', 'comment_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
			return absint( $args[ $key ] );
		}
	}
	return new WP_Error( 'bt_mcp_missing_id', 'Comment ID (id or comment_id) is required.', array( 'status' => 400 ) );
}

/**
 * Load a comment or return an error.
 *
 * @param array $args Handler arguments.
 * @return WP_Comment|WP_Error
 */
function bt_mcp_comments_get( $args ) {
	$comment_id = bt_mcp_comments_id( $args );
	if ( is_wp_error( $comment_id ) ) {
		return $comment_id;
	}
	$comment = get_comment( $comment_id );
	if ( ! $comment ) {
		return new WP_Error( 'bt_mcp_not_found', 'Comment not found.', array( 'status' => 404 ) );
	}
	return $comment;
}

/**
 * Comment status slug (approved / hold / spam / trash).
 *
 * @param WP_Comment $comment Comment object.
 * @return string
 */
function bt_mcp_comments_status( $comment ) {
	$approved = (string) $comment->comment_approved;
	if ( '1' === $approved ) {
		return 'approved';
	}
	if ( '0' === $approved ) {
		return 'hold';
	}
	return $approved;
}

/**
 * Shape a comment for tool output. The author IP and user agent are never
 * returned; the email and URL only for a caller who can edit the comment.
 *
 * @param WP_Comment $comment Comment object.
 * @return array
 */
/**
 * Mirror core REST behavior: users without unfiltered_html get kses-filtered
 * comment content. wp_insert_comment does not filter; core REST does.
 *
 * @param string $content Raw comment body.
 * @return string
 */
function bt_mcp_comments_filter_content( $content ) {
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		return wp_kses_post( $content );
	}
	return $content;
}

/**
 * Shape a comment for tool output.
 *
 * @param WP_Comment $comment Comment object.
 * @return array
 */
function bt_mcp_comments_shape( $comment ) {
	$out = array(
		'comment_id' => (int) $comment->comment_ID,
		'post_id'    => (int) $comment->comment_post_ID,
		'author'     => $comment->comment_author,
		'content'    => $comment->comment_content,
		'status'     => bt_mcp_comments_status( $comment ),
		'type'       => $comment->comment_type ? $comment->comment_type : 'comment',
		'date'       => $comment->comment_date,
		'date_gmt'   => $comment->comment_date_gmt,
		'parent'     => (int) $comment->comment_parent,
		'user_id'    => (int) $comment->user_id,
	);
	if ( current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
		$out['author_email'] = $comment->comment_author_email;
		$out['author_url']   = $comment->comment_author_url;
	}
	return $out;
}

/**
 * Shared refusal rules for a comment a moderator is about to act on.
 *
 * @param WP_Comment $comment Comment object.
 * @return true|WP_Error
 */
function bt_mcp_comments_guard( $comment ) {
	if ( isset( $comment->comment_type ) && 'note' === $comment->comment_type ) {
		return new WP_Error(
			'bt_mcp_comment_is_note',
			'Comment ' . (int) $comment->comment_ID . ' is a block editor note, not a comment. The moderation tools do not act on notes.',
			array( 'status' => 400 )
		);
	}
	$post = get_post( (int) $comment->comment_post_ID );
	if ( $post && 'trash' === $post->post_status ) {
		return new WP_Error(
			'bt_mcp_post_trashed',
			'You cannot moderate this comment because its post is in the trash. Restore the post first.',
			array( 'status' => 409 )
		);
	}
	return true;
}

/**
 * Trash is only a status change when core keeps trashed comments.
 *
 * @return true|WP_Error
 */
function bt_mcp_comments_trash_available() {
	return bt_mcp_trash_available( 'comment', 'wp_delete_comment' );
}

/**
 * Whether the requested transition would change nothing.
 *
 * @param WP_Comment $comment Comment object.
 * @param string     $action  Core action key.
 * @return bool
 */
function bt_mcp_comments_is_noop( $comment, $action ) {
	$status = (string) $comment->comment_approved;
	switch ( $action ) {
		case 'approve':
			return '1' === $status;
		case 'unapprove':
			return '0' === $status;
		case 'spam':
			return 'spam' === $status;
		case 'unspam':
			return 'spam' !== $status;
		case 'trash':
			return 'trash' === $status;
		case 'untrash':
			return 'trash' !== $status;
	}
	return false;
}

/**
 * Apply one moderation action through the core function that fires the
 * matching action hook.
 *
 * @param WP_Comment $comment Comment object.
 * @param string     $action  approve|unapprove|spam|unspam|trash|untrash.
 * @return true|WP_Error
 */
function bt_mcp_comments_apply( $comment, $action ) {
	$comment_id = (int) $comment->comment_ID;
	// The shared path is also reachable from wp_update_comment: re-check the
	// object cap here so a helper call can never skip it.
	if ( ! current_user_can( 'edit_comment', $comment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot moderate this comment.', array( 'status' => 403 ) );
	}
	switch ( $action ) {
		case 'approve':
			$result = wp_set_comment_status( $comment_id, 'approve', true );
			break;
		case 'unapprove':
			$result = wp_set_comment_status( $comment_id, 'hold', true );
			break;
		case 'spam':
			$result = wp_spam_comment( $comment_id );
			break;
		case 'unspam':
			$result = wp_unspam_comment( $comment_id );
			break;
		case 'trash':
			$result = wp_trash_comment( $comment_id );
			break;
		case 'untrash':
			$result = wp_untrash_comment( $comment_id );
			break;
		default:
			return new WP_Error( 'bt_mcp_bad_action', 'Unknown moderation action.', array( 'status' => 400 ) );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! $result ) {
		return new WP_Error( 'bt_mcp_status_failed', 'WordPress could not change the status of comment ' . $comment_id . '.', array( 'status' => 500 ) );
	}
	return true;
}

/**
 * Shared moderation path: gate already passed, object check here.
 *
 * @param array  $args   Handler arguments (id).
 * @param string $action approve|unapprove|spam|unspam|trash|untrash.
 * @return array|WP_Error
 */
function bt_mcp_comments_moderate( $args, $action ) {
	$comment = bt_mcp_comments_get( $args );
	if ( is_wp_error( $comment ) ) {
		return $comment;
	}
	$comment_id = (int) $comment->comment_ID;
	if ( ! current_user_can( 'edit_comment', $comment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot moderate this comment.', array( 'status' => 403 ) );
	}
	$guard = bt_mcp_comments_guard( $comment );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	if ( 'trash' === $action ) {
		$trashable = bt_mcp_comments_trash_available();
		if ( is_wp_error( $trashable ) ) {
			return $trashable;
		}
	}

	$previous = bt_mcp_comments_status( $comment );
	$changed  = ! bt_mcp_comments_is_noop( $comment, $action );
	if ( $changed ) {
		$applied = bt_mcp_comments_apply( $comment, $action );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
	}

	$out                    = bt_mcp_comments_shape( get_comment( $comment_id ) );
	$out['changed']         = $changed;
	$out['previous_status'] = $previous;
	$out['action']          = $action;
	return $out;
}

/**
 * wp_list_comments: paginated comment list with allowlisted filters.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_comments( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_comments' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( BT_MCP_COMMENTS_MAX_PER_PAGE, absint( $args['per_page'] ) ) ) : 20;
	$page_num = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
	$offset   = isset( $args['offset'] ) ? max( 0, absint( $args['offset'] ) ) : ( ( $page_num - 1 ) * $per_page );

	$query = array(
		'number' => $per_page,
		'offset' => $offset,
	);

	if ( isset( $args['post_id'] ) ) {
		$query['post_id'] = absint( $args['post_id'] );
	}
	if ( ! empty( $args['status'] ) ) {
		$status = sanitize_key( (string) $args['status'] );
		if ( 'approved' === $status ) {
			$status = 'approve';
		}
		if ( in_array( $status, array( 'approve', 'hold', 'spam', 'trash', 'all', 'any' ), true ) ) {
			$query['status'] = $status;
		} else {
			return new WP_Error( 'bt_mcp_bad_status', 'status must be approve, hold, spam, trash or all.', array( 'status' => 400 ) );
		}
	}
	if ( ! empty( $args['author'] ) ) {
		$query['author__in'] = array( absint( $args['author'] ) );
	}
	$search = '';
	if ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
		$search = sanitize_text_field( (string) $args['search'] );
	} elseif ( isset( $args['s'] ) && '' !== (string) $args['s'] ) {
		$search = sanitize_text_field( (string) $args['s'] );
	}
	if ( '' !== $search ) {
		$query['search'] = $search;
	}
	if ( ! empty( $args['type'] ) ) {
		$type = sanitize_key( (string) $args['type'] );
		if ( in_array( $type, array( 'comment', 'pingback', 'trackback', 'note', 'all' ), true ) ) {
			$query['type'] = ( 'all' === $type ) ? 'all' : $type;
		} else {
			return new WP_Error( 'bt_mcp_bad_type', 'type must be comment, pingback, trackback, note or all.', array( 'status' => 400 ) );
		}
	}
	if ( ! empty( $args['orderby'] ) ) {
		$orderby = sanitize_key( (string) $args['orderby'] );
		if ( in_array( $orderby, array( 'date', 'date_gmt', 'id', 'parent', 'post' ), true ) ) {
			$query['orderby'] = $orderby;
		}
	}
	if ( ! empty( $args['order'] ) ) {
		$query['order'] = ( 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
	}

	$comments = get_comments( $query );
	$items    = array();
	$withheld = 0;
	foreach ( $comments as $comment ) {
		if ( ! current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
			++$withheld;
			continue;
		}
		$items[] = bt_mcp_comments_shape( $comment );
	}

	$count_query         = $query;
	$count_query['count'] = true;
	$count_query['number'] = 0;
	$count_query['offset'] = 0;
	$total               = (int) get_comments( $count_query );

	return array(
		'total'       => $total,
		'count'       => count( $items ),
		'withheld'    => $withheld,
		'total_pages' => ( $per_page > 0 ) ? (int) ceil( $total / $per_page ) : 0,
		'page'        => $page_num,
		'per_page'    => $per_page,
		'comments'    => $items,
	);
}

/**
 * wp_get_comment: one comment with moderation fields.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$comment = bt_mcp_comments_get( $args );
	if ( is_wp_error( $comment ) ) {
		return $comment;
	}
	if ( ! current_user_can( 'edit_comment', (int) $comment->comment_ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this comment.', array( 'status' => 403 ) );
	}
	$out              = bt_mcp_comments_shape( $comment );
	$out['post_title'] = get_the_title( (int) $comment->comment_post_ID );
	$out['post_status'] = get_post_status( (int) $comment->comment_post_ID );
	return $out;
}

/**
 * wp_create_comment: create a comment, optionally as a moderator.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post_id = 0;
	foreach ( array( 'post_id', 'post' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
			$post_id = absint( $args[ $key ] );
			break;
		}
	}
	if ( ! $post_id ) {
		return new WP_Error( 'bt_mcp_missing_args', 'post_id (or post) is required.', array( 'status' => 400 ) );
	}
	$content = isset( $args['content'] ) ? trim( (string) $args['content'] ) : '';
	if ( '' === $content ) {
		return new WP_Error( 'bt_mcp_missing_args', 'content is required.', array( 'status' => 400 ) );
	}
	if ( strlen( $content ) > BT_MCP_COMMENTS_MAX_BODY_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'Comment body exceeds the ' . BT_MCP_COMMENTS_MAX_BODY_BYTES . '-byte cap.', array( 'status' => 413 ) );
	}

	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	if ( 'trash' === $post->post_status ) {
		return new WP_Error( 'bt_mcp_post_trashed', 'You cannot comment on a post that is in the trash.', array( 'status' => 409 ) );
	}
	if ( ! current_user_can( 'read_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot comment on this post.', array( 'status' => 403 ) );
	}

	$parent_id = isset( $args['parent'] ) ? absint( $args['parent'] ) : 0;
	if ( $parent_id ) {
		$parent = get_comment( $parent_id );
		if ( ! $parent ) {
			return new WP_Error( 'bt_mcp_not_found', 'Parent comment not found.', array( 'status' => 404 ) );
		}
		if ( 'note' === $parent->comment_type ) {
			return new WP_Error( 'bt_mcp_comment_is_note', 'Comment ' . $parent_id . ' is a block editor note and cannot be a parent.', array( 'status' => 400 ) );
		}
		if ( (int) $parent->comment_post_ID !== $post_id ) {
			return new WP_Error( 'bt_mcp_bad_parent', 'The parent comment belongs to a different post.', array( 'status' => 400 ) );
		}
	}

	$has_date     = isset( $args['date'] ) && '' !== (string) $args['date'];
	$has_date_gmt = isset( $args['date_gmt'] ) && '' !== (string) $args['date_gmt'];
	if ( $has_date && $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_date_conflict', 'Pass date or date_gmt, not both.', array( 'status' => 400 ) );
	}

	$user        = wp_get_current_user();
	$approved    = ! empty( $args['approved'] ) ? 1 : 0;
	$commentdata = array(
		'comment_post_ID'      => $post_id,
		'comment_content'      => bt_mcp_comments_filter_content( $content ),
		'comment_author'       => isset( $args['author'] ) ? sanitize_text_field( (string) $args['author'] ) : $user->display_name,
		'comment_author_email' => isset( $args['author_email'] ) ? sanitize_email( (string) $args['author_email'] ) : $user->user_email,
		'comment_author_url'   => isset( $args['author_url'] ) ? esc_url_raw( (string) $args['author_url'] ) : '',
		'comment_parent'       => $parent_id,
		'comment_approved'     => $approved,
		'user_id'              => (int) $user->ID,
	);
	if ( $has_date ) {
		$commentdata['comment_date'] = sanitize_text_field( (string) $args['date'] );
	}
	if ( $has_date_gmt ) {
		$commentdata['comment_date_gmt'] = sanitize_text_field( (string) $args['date_gmt'] );
	}

	$comment_id = wp_insert_comment( wp_slash( $commentdata ) );
	if ( ! $comment_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Comment creation failed.', array( 'status' => 500 ) );
	}
	$saved = get_comment( $comment_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_create_verify_failed', 'Comment created but could not be read back.', array( 'status' => 500 ) );
	}
	$out           = bt_mcp_comments_shape( $saved );
	$out['created'] = true;
	return $out;
}

/**
 * wp_reply_to_comment: reply as the current user, in place.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_reply_to_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_reply_to_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$parent_id = 0;
	foreach ( array( 'comment_id', 'id', 'parent' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
			$parent_id = absint( $args[ $key ] );
			break;
		}
	}
	$content = isset( $args['content'] ) ? trim( (string) $args['content'] ) : '';
	if ( ! $parent_id || '' === $content ) {
		return new WP_Error( 'bt_mcp_missing_args', 'comment_id and content are required.', array( 'status' => 400 ) );
	}

	$parent = get_comment( $parent_id );
	if ( ! $parent ) {
		return new WP_Error( 'bt_mcp_not_found', 'Parent comment not found.', array( 'status' => 404 ) );
	}
	$post = get_post( (int) $parent->comment_post_ID );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'The post of that comment no longer exists.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'read_post', (int) $post->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot reply to comments on this post.', array( 'status' => 403 ) );
	}
	if ( 'draft' === $post->post_status || 'pending' === $post->post_status ) {
		return new WP_Error( 'bt_mcp_post_unpublished', 'You cannot reply to a comment on an unpublished post.', array( 'status' => 409 ) );
	}
	if ( 'note' === $parent->comment_type ) {
		return new WP_Error( 'bt_mcp_comment_is_note', 'Comment ' . $parent_id . ' is a block editor note and cannot be replied to with this tool.', array( 'status' => 400 ) );
	}
	$parent_status = bt_mcp_comments_status( $parent );
	if ( 'spam' === $parent_status || 'trash' === $parent_status ) {
		return new WP_Error( 'bt_mcp_parent_status', 'The parent comment is ' . $parent_status . '. Restore it before replying.', array( 'status' => 409 ) );
	}

	$user       = wp_get_current_user();
	$comment_id = wp_insert_comment(
		wp_slash(
			array(
				'comment_post_ID'      => (int) $parent->comment_post_ID,
				'comment_content'      => bt_mcp_comments_filter_content( $content ),
				'comment_author'       => $user->display_name,
				'comment_author_email' => $user->user_email,
				'comment_parent'       => $parent_id,
				'comment_approved'     => 1,
				'user_id'              => (int) $user->ID,
			)
		)
	);
	if ( ! $comment_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Reply creation failed.', array( 'status' => 500 ) );
	}
	$saved           = get_comment( $comment_id );
	$out             = bt_mcp_comments_shape( $saved );
	$out['created']  = true;
	$out['parent_id'] = $parent_id;
	return $out;
}

/**
 * wp_update_comment: PATCH-style update of a comment.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$comment = bt_mcp_comments_get( $args );
	if ( is_wp_error( $comment ) ) {
		return $comment;
	}
	$comment_id = (int) $comment->comment_ID;
	if ( ! current_user_can( 'edit_comment', $comment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this comment.', array( 'status' => 403 ) );
	}
	$guard = bt_mcp_comments_guard( $comment );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$has_date     = isset( $args['date'] ) && '' !== (string) $args['date'];
	$has_date_gmt = isset( $args['date_gmt'] ) && '' !== (string) $args['date_gmt'];
	if ( $has_date && $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_date_conflict', 'Pass date or date_gmt, not both.', array( 'status' => 400 ) );
	}

	$commentarr = array( 'comment_ID' => $comment_id );
	$changed    = array();

	foreach ( array( 'content' => 'comment_content', 'author' => 'comment_author' ) as $arg_key => $column ) {
		if ( isset( $args[ $arg_key ] ) ) {
			$commentarr[ $column ] = ( 'content' === $arg_key )
				? bt_mcp_comments_filter_content( (string) $args['content'] )
				: sanitize_text_field( (string) $args['author'] );
			$changed[]             = $arg_key;
		}
	}
	if ( isset( $args['author_email'] ) ) {
		$commentarr['comment_author_email'] = sanitize_email( (string) $args['author_email'] );
		$changed[]                          = 'author_email';
	}
	if ( isset( $args['author_url'] ) ) {
		$commentarr['comment_author_url'] = esc_url_raw( (string) $args['author_url'] );
		$changed[]                        = 'author_url';
	}
	if ( $has_date ) {
		$commentarr['comment_date'] = sanitize_text_field( (string) $args['date'] );
		$changed[]                  = 'date';
	}
	if ( $has_date_gmt ) {
		$commentarr['comment_date_gmt'] = sanitize_text_field( (string) $args['date_gmt'] );
		$changed[]                      = 'date_gmt';
	}
	if ( isset( $args['parent'] ) ) {
		$parent_id = absint( $args['parent'] );
		if ( $parent_id ) {
			if ( $parent_id === $comment_id ) {
				return new WP_Error( 'bt_mcp_bad_parent', 'A comment cannot be its own parent.', array( 'status' => 400 ) );
			}
			$parent = get_comment( $parent_id );
			if ( ! $parent ) {
				return new WP_Error( 'bt_mcp_not_found', 'Parent comment not found.', array( 'status' => 404 ) );
			}
			if ( 'note' === $parent->comment_type ) {
				return new WP_Error( 'bt_mcp_comment_is_note', 'A block editor note cannot be a parent.', array( 'status' => 400 ) );
			}
			if ( (int) $parent->comment_post_ID !== (int) $comment->comment_post_ID ) {
				return new WP_Error( 'bt_mcp_bad_parent', 'The parent comment belongs to a different post.', array( 'status' => 400 ) );
			}
		}
		$commentarr['comment_parent'] = $parent_id;
		$changed[]                    = 'parent';
	}

	$status_action = '';
	if ( ! empty( $args['status'] ) ) {
		$requested = sanitize_key( (string) $args['status'] );
		$map       = array(
			'approve'   => 'approve',
			'approved'  => 'approve',
			'hold'      => 'unapprove',
			'unapprove' => 'unapprove',
			'spam'      => 'spam',
			'unspam'    => 'unspam',
			'trash'     => 'trash',
			'untrash'   => 'untrash',
		);
		if ( ! isset( $map[ $requested ] ) ) {
			return new WP_Error( 'bt_mcp_bad_status', 'status must be approve, hold, spam, unspam, trash or untrash.', array( 'status' => 400 ) );
		}
		$status_action = $map[ $requested ];
	}

	if ( empty( $changed ) && '' === $status_action ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'Nothing to update: pass content, author, author_email, author_url, date, date_gmt, parent or status.', array( 'status' => 400 ) );
	}

	if ( count( $changed ) > 0 ) {
		$result = wp_update_comment( wp_slash( $commentarr ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'bt_mcp_update_failed', 'Comment update failed.', array( 'status' => 500 ) );
		}
	}

	$status_changed = false;
	if ( '' !== $status_action ) {
		if ( 'trash' === $status_action ) {
			$trashable = bt_mcp_comments_trash_available();
			if ( is_wp_error( $trashable ) ) {
				return $trashable;
			}
		}
		$current = get_comment( $comment_id );
		if ( ! bt_mcp_comments_is_noop( $current, $status_action ) ) {
			$applied = bt_mcp_comments_apply( $current, $status_action );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}
			$status_changed = true;
		}
	}

	$saved               = get_comment( $comment_id );
	$out                 = bt_mcp_comments_shape( $saved );
	$out['updated']      = true;
	$out['changed']      = $changed;
	$out['status_changed'] = $status_changed;
	return $out;
}

/**
 * wp_delete_comment: trash a comment, or delete it with force.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$comment = bt_mcp_comments_get( $args );
	if ( is_wp_error( $comment ) ) {
		return $comment;
	}
	$comment_id = (int) $comment->comment_ID;
	if ( ! current_user_can( 'edit_comment', $comment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this comment.', array( 'status' => 403 ) );
	}

	$force    = ! empty( $args['force'] );
	$previous = bt_mcp_comments_status( $comment );
	if ( ! $force ) {
		$trashable = bt_mcp_comments_trash_available();
		if ( is_wp_error( $trashable ) ) {
			return $trashable;
		}
	}

	if ( ! wp_delete_comment( $comment_id, $force ) ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'Delete failed.', array( 'status' => 500 ) );
	}
	// Core deletes a comment that is already in the trash or spam for good
	// even without force, so report what happened, not what was asked for.
	// Smart Mode parks that case under U6 before this runs.
	$after     = get_comment( $comment_id );
	$permanent = ! ( $after && 'trash' === (string) $after->comment_approved && 'trash' !== $previous );

	return array(
		'deleted'         => true,
		'trashed'         => ! $permanent,
		'permanent'       => $permanent,
		'comment_id'      => $comment_id,
		'previous_status' => $previous,
		'note'            => $permanent
			? ( $force ? 'Deleted permanently; comments have no undo.' : 'Deleted permanently: the comment was already in ' . $previous . ', and WordPress deletes a ' . $previous . ' comment for good. Comments have no undo.' )
			: 'Moved to the trash; restore it with wp_untrash_comment.',
	);
}
