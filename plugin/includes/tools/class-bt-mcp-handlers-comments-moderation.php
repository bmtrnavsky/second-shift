<?php
/**
 * BT-MCP comment moderation handlers: one action-parameterized tool plus
 * the six single-transition aliases and one bulk call.
 *
 * wp_moderate_comment is the single implementation every alias runs through:
 * action approve (approved), hold (unapprove), spam, unspam, trash or
 * untrash on the comment named by id or comment_id. The six legacy tools
 * keep their names and gates and inject their action, so existing callers
 * see no behavior change.
 *
 * Borrow: easy-mcp-ai includes/tools/comments/class-{approve-comment,
 * unapprove-comment,spam-comment,unspam-comment,trash-comment,
 * untrash-comment,bulk-moderate-comments}.php and
 * includes/tools/comments/trait-comment-moderation.php (GPLv2+) as base:
 * moderate_comments gate 1, edit_comment object checks, no-op detection,
 * block-editor note refusal, parent-post-in-trash refusal, the
 * EMPTY_TRASH_DAYS=0 trash guard, per-status core functions and the
 * comment_ids cap of 100.
 *
 * Rewritten, not copied: each wrapper runs its own gate-1 check with its own
 * tool name (no shared helper gate), a bulk delete is refused because
 * wp_delete_comment has no preview, and per-item results carry the error code
 * instead of aborting the batch.
 *
 * Split from class-bt-mcp-handlers-comments.php per PORT-PLAN section 3: the
 * shared comment helpers live there and are require_once'd here, so only the
 * executed tool's file loads on the wire.
 *
 * Danger: wp_trash_comment is refused when trash is disabled, because core
 * would delete the comment permanently instead.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-comments.php';

/**
 * Normalize the action argument for wp_moderate_comment.
 *
 * @param array $args Handler arguments.
 * @return string|WP_Error Canonical action.
 */
function bt_mcp_comments_single_action( $args ) {
	$action = isset( $args['action'] ) ? sanitize_key( (string) $args['action'] ) : '';
	$map    = array(
		'approve'   => 'approve',
		'approved'  => 'approve',
		'hold'      => 'unapprove',
		'unapprove' => 'unapprove',
		'spam'      => 'spam',
		'unspam'    => 'unspam',
		'trash'     => 'trash',
		'untrash'   => 'untrash',
	);
	if ( 'delete' === $action ) {
		return new WP_Error( 'bt_mcp_bad_action', 'Moderation does not delete: use wp_delete_comment for a trash-or-delete with its own preview.', array( 'status' => 400 ) );
	}
	if ( ! isset( $map[ $action ] ) ) {
		return new WP_Error( 'bt_mcp_bad_action', 'action must be approve, hold, spam, unspam, trash or untrash.', array( 'status' => 400 ) );
	}
	return $map[ $action ];
}

/**
 * wp_moderate_comment: one moderation transition by action argument.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_moderate_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_moderate_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$action = bt_mcp_comments_single_action( $args );
	if ( is_wp_error( $action ) ) {
		return $action;
	}
	return bt_mcp_comments_moderate( $args, $action );
}

/**
 * wp_approve_comment: approve one comment.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_approve_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_approve_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'approve' );
}

/**
 * wp_unapprove_comment: return one comment to moderation.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_unapprove_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_unapprove_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'unapprove' );
}

/**
 * wp_spam_comment: mark one comment as spam.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_spam_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_spam_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'spam' );
}

/**
 * wp_unspam_comment: restore one comment from spam.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_unspam_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_unspam_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'unspam' );
}

/**
 * wp_trash_comment: move one comment to the trash.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_trash_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_trash_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'trash' );
}

/**
 * wp_untrash_comment: restore one comment from the trash.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_untrash_comment( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_untrash_comment' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	return bt_mcp_comments_moderate( $args, 'untrash' );
}

/**
 * wp_bulk_moderate_comments: one moderation action over up to 100 comments.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_bulk_moderate_comments( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_bulk_moderate_comments' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$raw_ids = array();
	foreach ( array( 'comment_ids', 'ids' ) as $key ) {
		if ( ! empty( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
			$raw_ids = array_values( $args[ $key ] );
			break;
		}
	}
	if ( empty( $raw_ids ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'comment_ids (array) is required.', array( 'status' => 400 ) );
	}
	if ( count( $raw_ids ) > BT_MCP_COMMENTS_MAX_BULK ) {
		return new WP_Error(
			'bt_mcp_too_many_ids',
			'comment_ids carries ' . count( $raw_ids ) . ' IDs; at most ' . BT_MCP_COMMENTS_MAX_BULK . ' are allowed per call. Split the list and call again.',
			array( 'status' => 413 )
		);
	}

	$action = isset( $args['action'] ) ? sanitize_key( (string) $args['action'] ) : '';
	$map    = array(
		'approve'   => 'approve',
		'approved'  => 'approve',
		'hold'      => 'unapprove',
		'unapprove' => 'unapprove',
		'spam'      => 'spam',
		'unspam'    => 'unspam',
		'trash'     => 'trash',
		'untrash'   => 'untrash',
	);
	if ( 'delete' === $action ) {
		return new WP_Error( 'bt_mcp_bulk_delete_refused', 'Bulk delete is not offered: a permanent delete has no preview. Use wp_delete_comment per comment with force=true.', array( 'status' => 400 ) );
	}
	if ( ! isset( $map[ $action ] ) ) {
		return new WP_Error( 'bt_mcp_bad_action', 'action must be approve, hold, spam, unspam, trash or untrash.', array( 'status' => 400 ) );
	}
	$action_key = $map[ $action ];
	if ( 'trash' === $action_key ) {
		$trashable = bt_mcp_comments_trash_available();
		if ( is_wp_error( $trashable ) ) {
			return $trashable;
		}
	}

	$done    = array();
	$failed  = array();
	$changed = 0;
	foreach ( $raw_ids as $raw_id ) {
		$comment_id = absint( $raw_id );
		$comment    = $comment_id ? get_comment( $comment_id ) : null;
		if ( ! $comment ) {
			$failed[] = array(
				'comment_id' => $comment_id,
				'error'      => 'bt_mcp_not_found',
			);
			continue;
		}
		if ( ! current_user_can( 'edit_comment', $comment_id ) ) {
			$failed[] = array(
				'comment_id' => $comment_id,
				'error'      => 'bt_mcp_forbidden',
			);
			continue;
		}
		$guard = bt_mcp_comments_guard( $comment );
		if ( is_wp_error( $guard ) ) {
			$failed[] = array(
				'comment_id' => $comment_id,
				'error'      => $guard->get_error_code(),
			);
			continue;
		}
		if ( bt_mcp_comments_is_noop( $comment, $action_key ) ) {
			$done[] = array(
				'comment_id' => $comment_id,
				'changed'    => false,
			);
			continue;
		}
		$applied = bt_mcp_comments_apply( $comment, $action_key );
		if ( is_wp_error( $applied ) ) {
			$failed[] = array(
				'comment_id' => $comment_id,
				'error'      => $applied->get_error_code(),
			);
			continue;
		}
		$done[] = array(
			'comment_id' => $comment_id,
			'changed'    => true,
		);
		++$changed;
	}

	return array(
		'action'  => $action_key,
		'done'    => $done,
		'failed'  => $failed,
		'count'   => count( $done ),
		'changed' => $changed,
		'errors'  => count( $failed ),
	);
}
