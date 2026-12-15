<?php
/**
 * BT-MCP shared trash guard for every delete tool.
 *
 * One rule, one helper: a non-forced delete must never become a permanent
 * delete behind the caller's back. Core silently deletes permanently when
 * EMPTY_TRASH_DAYS is 0 (wp_trash_post, wp_trash_comment and
 * wp_delete_attachment all fall through to a force delete), so every
 * handler's trash path refuses in that case and names force=true as the
 * explicit way to delete permanently (which Smart Mode parks under U1-U6).
 *
 * Always loaded by bt-mcp.php (not lazily), so any handler can rely on it.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Days core keeps trashed items (core default 30 when the constant is unset).
 *
 * @return int
 */
function bt_mcp_trash_days() {
	return defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
}

/**
 * Whether attachments have a trash (MEDIA_TRASH, core default false).
 *
 * @return bool
 */
function bt_mcp_media_trash_enabled() {
	return defined( 'MEDIA_TRASH' ) && MEDIA_TRASH && bt_mcp_trash_days() > 0;
}

/**
 * True when trashing is a status change, or the refusal to return when core
 * would delete permanently instead (EMPTY_TRASH_DAYS is 0).
 *
 * @param string $noun Object noun for the message ("post", "page", ...).
 * @param string $tool Tool to call with force=true for a permanent delete.
 * @return true|WP_Error
 */
function bt_mcp_trash_available( $noun, $tool ) {
	if ( bt_mcp_trash_days() > 0 ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_trash_disabled',
		'Trash is disabled on this site (EMPTY_TRASH_DAYS is 0), so trashing would delete the ' . $noun . ' permanently. Nothing was changed; call ' . $tool . ' with force=true to delete it.',
		array( 'status' => 409 )
	);
}
