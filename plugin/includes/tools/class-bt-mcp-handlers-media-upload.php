<?php
/**
 * BT-MCP media upload path: wp_upload_media (base64) and wp_set_featured_image,
 * plus the file gates both share.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/media/class-upload-media.php — the base64 path
 * pre-checks the encoded length before decoding (a decoded multi-gigabyte string
 * is a memory kill), tolerates a data: URI prefix, and derives the attachment
 * title from the filename.
 * royal-mcp/includes/MCP/Server.php — the wp_set_featured_image case: image_url as
 * a separate input path that needs upload_files, alt text persisted across both
 * input paths, and the thumbnail re-read (`thumbnail_matches_requested`) so a
 * filter that silently blocks set_post_thumbnail cannot look like success.
 * royal-mcp/includes/Abilities/Tool_Capabilities.php — upload_files on all three
 * media write tools, checked in the handler as well as the catalog.
 * royal-mcp/includes/MCP/Support/SafeText.php — sanitize-then-slash ordering for
 * the attachment text fields.
 *
 * Rewritten, not copied: the size ceiling is the site limit and a caller can only
 * lower it, never raise it (the draft used max( 1024, max_bytes ) with no
 * ceiling); the encoded payload is measured before base64_decode() runs, and the
 * refusal is a 413 rather than an out-of-memory request; executable and
 * interpreter extensions are refused by name before the MIME check, so a `.php`
 * upload fails even on a site whose allowed-MIME filter has been widened; a name
 * with no usable extension is renamed from the bytes when the bytes are an image
 * (signed CDN URLs often carry none); the bytes are written through a handle to a
 * wp_tempnam path because file_put_contents is banned in handlers by PORT-PLAN
 * section 6.1 S4; the sideload result is mapped to a bt_mcp_ code and the temp
 * file is always removed; wp_set_featured_image now runs gate 2 on the attachment
 * as well as the post (the draft checked the post only), refuses both inputs at
 * once instead of letting media_id win silently, refuses a post type without
 * thumbnail support before importing anything, requires upload_files for the
 * image_url path (gate 1 is edit_posts there), and returns the stored thumbnail
 * id rather than assuming the write landed.
 *
 * Danger: both tools write into the media library (a file on disk plus an
 * attachment row). wp_set_featured_image writes post meta on the target post and
 * can import a remote image as a side effect; that import is the hardened path in
 * class-bt-mcp-handlers-media-remote.php. Nothing here writes outside the uploads
 * directory.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus
 * object-level current_user_can() checks. Shared helpers and the file gates live
 * in class-bt-mcp-handlers-media.php, which this file require_once's; the remote
 * fetch path in class-bt-mcp-handlers-media-remote.php, loaded only from the
 * image_url branch of wp_set_featured_image.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-media.php';

/**
 * Upload bytes from a base64 string.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_upload_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_upload_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	if ( ! current_user_can( 'upload_files' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot upload files.', array( 'status' => 403 ) );
	}

	$allowed = array( 'content_base64', 'filename', 'title', 'caption', 'alt_text', 'description', 'post_id', 'max_bytes' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_upload_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	if ( empty( $args['content_base64'] ) || ! is_string( $args['content_base64'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'content_base64 is required.', array( 'status' => 400 ) );
	}
	if ( empty( $args['filename'] ) || ! is_string( $args['filename'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'filename is required: the extension decides the stored type.', array( 'status' => 400 ) );
	}

	$encoded = (string) $args['content_base64'];
	if ( 0 === strpos( $encoded, 'data:' ) ) {
		$comma = strpos( $encoded, ',' );
		if ( false === $comma || $comma > 200 || ! preg_match( '#^data:[a-z0-9.+-]+/[a-z0-9.+-]+;base64$#i', substr( $encoded, 0, $comma ) ) ) {
			return new WP_Error( 'bt_mcp_bad_data_uri', 'Use a base64 data URI (data:<mime>;base64,<content>) or plain base64.', array( 'status' => 400 ) );
		}
		$encoded = substr( $encoded, $comma + 1 );
	}
	$encoded = (string) preg_replace( '/\s+/', '', $encoded );

	$max_bytes = bt_mcp_media_max_bytes( $args );
	// Refuse before decoding: base64 is 4 characters per 3 bytes, so a string
	// longer than this cannot decode to an allowed file and decoding it would
	// allocate the whole thing first. The draft decoded, then measured.
	if ( strlen( $encoded ) > (int) ceil( $max_bytes * 4 / 3 ) + 4 ) {
		return new WP_Error(
			'bt_mcp_declared_oversize',
			sprintf( 'Those bytes exceed the %d byte limit; refused before decoding.', (int) $max_bytes ),
			array( 'status' => 413 )
		);
	}

	$decoded = base64_decode( $encoded, true );
	if ( false === $decoded || '' === $decoded ) {
		return new WP_Error( 'bt_mcp_bad_bytes', 'content_base64 is not valid base64.', array( 'status' => 400 ) );
	}

	$parent = bt_mcp_media_parent_id( $args );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}

	$tmp = wp_tempnam( 'bt-mcp-upload' );
	if ( ! $tmp ) {
		return new WP_Error( 'bt_mcp_temp_failed', 'Could not create a temp file for the upload.', array( 'status' => 500 ) );
	}
	if ( ! bt_mcp_media_write_temp( $tmp, $decoded ) ) {
		wp_delete_file( $tmp );
		return new WP_Error( 'bt_mcp_temp_failed', 'Could not write the decoded bytes to the temp file.', array( 'status' => 500 ) );
	}

	$checked = bt_mcp_media_checked_file( $tmp, (string) $args['filename'] );
	if ( is_wp_error( $checked ) ) {
		wp_delete_file( $tmp );
		return $checked;
	}

	$attachment_id = bt_mcp_media_sideload( $tmp, $checked['name'], $checked['type'], $parent );
	if ( is_wp_error( $attachment_id ) ) {
		return $attachment_id;
	}

	$fields = bt_mcp_media_apply_fields( $attachment_id, $args );
	if ( is_wp_error( $fields ) ) {
		return bt_mcp_media_discard_orphan( $attachment_id, $fields );
	}

	$out               = bt_mcp_media_shape( $attachment_id );
	$out['uploaded']   = true;
	$out['source']     = 'base64';
	$out['bytes']      = strlen( $decoded );
	$out['saved_fields'] = $fields;
	return $out;
}

/**
 * Set, replace or remove a post's featured image.
 *
 * Gate 2 runs on the post and on the attachment. The draft checked the post only,
 * so any URL could be attached, and it let media_id win silently when both inputs
 * were sent. The thumbnail is re-read afterwards because a filter can block
 * set_post_thumbnail without returning an error.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_set_featured_image( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_set_featured_image' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'post_id', 'media_id', 'image_url', 'alt_text' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_set_featured_image' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	if ( empty( $args['post_id'] ) || ! is_numeric( $args['post_id'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'post_id is required.', array( 'status' => 400 ) );
	}
	$post_id = absint( $args['post_id'] );
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	if ( 'attachment' === $post->post_type ) {
		return new WP_Error( 'bt_mcp_bad_target', 'An attachment cannot have a featured image; use wp_update_media for attachment fields.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	if ( ! post_type_supports( $post->post_type, 'thumbnail' ) ) {
		return new WP_Error( 'bt_mcp_unsupported_feature', 'That post type does not support featured images.', array( 'status' => 400 ) );
	}

	$media_id  = isset( $args['media_id'] ) ? absint( $args['media_id'] ) : 0;
	$image_url = isset( $args['image_url'] ) ? trim( (string) $args['image_url'] ) : '';
	if ( $media_id > 0 && '' !== $image_url ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'Send media_id or image_url, not both.', array( 'status' => 400 ) );
	}
	if ( 0 === $media_id && '' === $image_url && ! isset( $args['media_id'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'Send media_id (0 removes the featured image) or image_url.', array( 'status' => 400 ) );
	}

	$alt_written = null;

	if ( '' !== $image_url ) {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Adding a featured image from a URL imports it, which needs upload_files.', array( 'status' => 403 ) );
		}
		// Loaded here rather than at the top of the file: only this branch needs
		// the outbound fetch path, and the registry loads one file per dispatch.
		require_once __DIR__ . '/class-bt-mcp-handlers-media-remote.php';
		$sub = array( 'url' => $image_url );
		foreach ( array( 'alt_text', 'title', 'caption', 'description', 'filename', 'max_bytes' ) as $key ) {
			if ( isset( $args[ $key ] ) ) {
				$sub[ $key ] = $args[ $key ];
			}
		}
		$sideloaded = bt_mcp_handle_wp_upload_media_from_url( $sub );
		if ( is_wp_error( $sideloaded ) ) {
			return $sideloaded;
		}
		$media_id = (int) $sideloaded['id'];
	}

	if ( 0 === $media_id ) {
		delete_post_thumbnail( $post_id );
		return array(
			'post_id'     => $post_id,
			'media_id'    => 0,
			'removed'     => true,
			'url'         => null,
			'alt_text'    => null,
			'saved_fields' => array(
				'thumbnail_id'                => (int) get_post_thumbnail_id( $post_id ),
				'thumbnail_matches_requested' => 0 === (int) get_post_thumbnail_id( $post_id ),
			),
		);
	}

	$attachment = get_post( $media_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'media_id is not an attachment.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'read_post', $media_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot use that attachment.', array( 'status' => 403 ) );
	}
	$mime = (string) get_post_mime_type( $media_id );
	if ( 0 !== strpos( $mime, 'image/' ) ) {
		return new WP_Error( 'bt_mcp_not_image', 'media_id is not an image attachment.', array( 'status' => 400 ) );
	}

	if ( isset( $args['alt_text'] ) ) {
		if ( ! current_user_can( 'edit_post', $media_id ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'You cannot change the alt text of that attachment.', array( 'status' => 403 ) );
		}
		$alt_written = sanitize_text_field( (string) $args['alt_text'] );
		update_post_meta( $media_id, '_wp_attachment_image_alt', wp_slash( $alt_written ) );
	}

	set_post_thumbnail( $post_id, $media_id );

	$stored = (int) get_post_thumbnail_id( $post_id );

	return array(
		'post_id'      => $post_id,
		'media_id'     => $media_id,
		'removed'      => false,
		'url'          => (string) wp_get_attachment_url( $media_id ),
		'alt_text'     => $alt_written,
		'saved_fields' => array(
			'thumbnail_id'                => $stored,
			'thumbnail_matches_requested' => $stored === (int) $media_id,
		),
	);
}
