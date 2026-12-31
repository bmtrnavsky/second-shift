<?php
/**
 * BT-MCP media helpers and write handlers (4 tools): wp_update_media,
 * wp_delete_media, wp_edit_media_image, wp_regenerate_media_sizes.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/media/class-update-media.php — the writable field
 * set and the empty-string rules (an empty title keeps the generated one; an
 * empty caption or alt_text clears the field).
 * easy-mcp-ai/includes/tools/media/class-delete-media.php — trash by default,
 * permanent only when forced.
 * easy-mcp-ai/includes/tools/media/class-edit-media-image.php — the operation
 * vocabulary (rotate/flip/resize/crop), the "a flip with neither axis changes
 * nothing" refusal, the rotate angle allowlist, and crop bounds validated against
 * the current image size before the editor runs.
 * easy-mcp-ai/includes/tools/media/class-regenerate-media-sizes.php — the batch
 * id list with per-id success and failure instead of one all-or-nothing result.
 * easy-mcp-ai/includes/tools/media/class-get-media.php — the attachment output
 * shape (id, title, mime, url, alt, caption, date) every tool returns.
 * royal-mcp/includes/MCP/Support/SafeText.php — sanitize-then-slash ordering, so
 * a caption or alt text carrying a backslash or quote survives the write.
 *
 * Rewritten, not copied: one bt_mcp_media_shape read-back drives every
 * single-attachment return instead of each tool inventing its own array; argument
 * names outside the documented contract are refused by name with the accepted
 * list (B2/B3 pattern) instead of silently ignored; every object ID goes through
 * one bt_mcp_media_attachment resolver that refuses non-attachment post types and
 * trashed attachments before any capability check; writes are sanitized without
 * wp_unslash and wp_slash-ed exactly once because these arguments arrive
 * JSON-decoded, so the draft extra unslash that ate backslashes is gone;
 * wp_update_media returns saved_fields from a re-read rather than echoing what it
 * sent; wp_delete_media reports which of trash/delete actually happened instead
 * of claiming deleted for both, and lists the posts that used the attachment as a
 * featured image so the caller sees the collateral; wp_edit_media_image checks
 * every editor call return value (the draft ignored them and saved a half-applied
 * image), refuses a no-op flip and an out-of-bounds crop with the current size
 * named, and caps resize dimensions; wp_regenerate_media_sizes caps the batch in a
 * named constant, reports a reason per failure, and skips non-images before doing
 * expensive work.
 *
 * Danger: wp_delete_media destroys attachments — trash is reversible, force is
 * not (files leave the disk and every post using the image loses it).
 * wp_edit_media_image overwrites the original file in place with no backup, like
 * the WordPress admin image editor: the pre-edit dimensions are not recoverable
 * through this plugin. wp_regenerate_media_sizes rewrites attachment metadata and
 * can leave the previous generated sizes on disk as orphans. Attachment
 * description is post_content and passes through wp_kses_post, so unfiltered HTML
 * is not writable here.
 *
 * Reads are in class-bt-mcp-handlers-media-read.php, uploads in
 * class-bt-mcp-handlers-media-upload.php and the remote fetch in
 * class-bt-mcp-handlers-media-remote.php; each require_once's this file for the
 * helpers and file gates below, so a dispatch never loads a sibling it does not
 * use. Every handler runs gate 1
 * (BT_MCP_Capabilities::check_call()) plus object-level current_user_can()
 * checks. No OAuth, no tiering.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_MEDIA_MAX_PAGE' ) ) {
	define( 'BT_MCP_MEDIA_MAX_PAGE', 100 );
}
if ( ! defined( 'BT_MCP_MEDIA_MAX_IDS' ) ) {
	define( 'BT_MCP_MEDIA_MAX_IDS', 50 );
}
if ( ! defined( 'BT_MCP_MEDIA_MAX_DIMENSION' ) ) {
	define( 'BT_MCP_MEDIA_MAX_DIMENSION', 8000 );
}
if ( ! defined( 'BT_MCP_MEDIA_MAX_FILENAME_BYTES' ) ) {
	define( 'BT_MCP_MEDIA_MAX_FILENAME_BYTES', 200 );
}

/**
 * Address ranges that must never be fetched, on top of PHP's own private and
 * reserved filters. Shared by every outbound-fetch gate in this domain (the
 * remote media fetch today): one canonical list, so a new caller cannot
 * drift behind a copy.
 *
 * PHP's FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE covers RFC1918, 127/8, 169.254/16,
 * 240/4 and fc00::/7, but not carrier-grade NAT, "this network", the
 * benchmarking range, the documentation ranges or IPv4-mapped IPv6 (handled
 * by unmapping first). A WordPress site sits behind a proxy more often than
 * not, so 100.64/10 is the one that actually matters.
 *
 * @return string[] CIDR blocks.
 */
function bt_mcp_media_blocked_ranges() {
	return array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/128',
		'::1/128',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'100::/64',
		'2001:db8::/32',
		'2001::/32',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	);
}

/**
 * Argument names outside a tool's contract, so they can be refused by name
 * instead of ignored (PORT-PLAN section 3, B2 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_media_unknown_args( $args, $allowed ) {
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
function bt_mcp_media_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool );
}

/**
 * Shape an attachment for tool output.
 *
 * Width, height and filesize come from the stored metadata so a caller can size
 * an image without a second call. `metadata` is deliberately not included: only
 * wp_get_media returns it.
 *
 * @param int $attachment_id Attachment ID.
 * @return array
 */
function bt_mcp_media_shape( $attachment_id ) {
	$attachment_id = (int) $attachment_id;
	$mime          = (string) get_post_mime_type( $attachment_id );
	$meta          = wp_get_attachment_metadata( $attachment_id );
	$file          = get_attached_file( $attachment_id );
	$url           = wp_get_attachment_url( $attachment_id );
	$parent        = (int) get_post_field( 'post_parent', $attachment_id );
	$post          = get_post( $attachment_id );
	$filesize      = 0;
	if ( is_array( $meta ) && isset( $meta['filesize'] ) ) {
		$filesize = (int) $meta['filesize'];
	} elseif ( $file && file_exists( $file ) ) {
		$filesize = (int) filesize( $file );
	}

	return array(
		'id'          => $attachment_id,
		'title'       => (string) get_the_title( $attachment_id ),
		'slug'        => $post ? (string) $post->post_name : '',
		'mime'        => $mime,
		'media_type'  => '' === $mime ? '' : (string) strtok( $mime, '/' ),
		'url'         => $url ? (string) esc_url_raw( $url ) : '',
		'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		'caption'     => (string) wp_get_attachment_caption( $attachment_id ),
		'description' => $post ? (string) $post->post_content : '',
		'date'        => (string) get_post_field( 'post_date', $attachment_id ),
		'modified'    => (string) get_post_field( 'post_modified', $attachment_id ),
		'parent'      => $parent,
		'author'      => (int) get_post_field( 'post_author', $attachment_id ),
		'filesize'    => $filesize,
		'width'       => ( is_array( $meta ) && isset( $meta['width'] ) ) ? (int) $meta['width'] : 0,
		'height'      => ( is_array( $meta ) && isset( $meta['height'] ) ) ? (int) $meta['height'] : 0,
	);
}

/**
 * Resolve an attachment from `id` (or the `media_id` alias).
 *
 * A non-attachment post type is reported as not-found rather than edited: a post
 * ID handed to a media tool must never reach an attachment write, and a trashed
 * attachment is refused instead of silently accepting metadata writes.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $aliases Argument names to try, in order.
 * @return WP_Post|WP_Error
 */
function bt_mcp_media_attachment( $args, $aliases = array( 'id', 'media_id' ) ) {
	$attachment_id = 0;
	foreach ( $aliases as $alias ) {
		if ( isset( $args[ $alias ] ) && is_numeric( $args[ $alias ] ) && absint( $args[ $alias ] ) > 0 ) {
			$attachment_id = absint( $args[ $alias ] );
			break;
		}
	}
	if ( 0 === $attachment_id ) {
		return new WP_Error( 'bt_mcp_missing_id', 'An attachment id (id, or media_id) is required.', array( 'status' => 400 ) );
	}
	$post = get_post( $attachment_id );
	if ( ! $post || 'attachment' !== $post->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'Attachment not found.', array( 'status' => 404 ) );
	}
	if ( 'trash' === $post->post_status ) {
		return new WP_Error( 'bt_mcp_attachment_trashed', 'That attachment is in the trash; restore it before editing it.', array( 'status' => 409 ) );
	}
	return $post;
}

/**
 * Whether an attachment is an image this site can edit.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function bt_mcp_media_is_image( $attachment_id ) {
	return (bool) wp_attachment_is_image( (int) $attachment_id );
}

/**
 * Remove the attachment an upload just created when its field write failed
 * (no orphan), and return the error annotated with the id and the outcome.
 *
 * @param int      $attachment_id Attachment this call created.
 * @param WP_Error $error         The field-write error.
 * @return WP_Error
 */
function bt_mcp_media_discard_orphan( $attachment_id, $error ) {
	$attachment_id = (int) $attachment_id;
	$deleted = current_user_can( 'delete_post', $attachment_id ) ? wp_delete_attachment( $attachment_id, true ) : false;
	$gone    = ( false !== $deleted && null !== $deleted ) && ! get_post( $attachment_id );
	$data          = is_array( $error->get_error_data() ) ? $error->get_error_data() : array( 'status' => 500 );
	$data['attachment_id']  = $attachment_id;
	$data['orphan_removed'] = (bool) $gone;
	return new WP_Error(
		$error->get_error_code(),
		$error->get_error_message() . ( $gone
			? ' The file was uploaded but its fields could not be saved, so the new attachment (' . $attachment_id . ') was removed.'
			: ' The file was uploaded as attachment ' . $attachment_id . ' but its fields could not be saved and it could NOT be removed; delete it manually.' ),
		$data
	);
}

/**
 * Apply the writable text fields to an attachment and report what was stored.
 *
 * Sanitize, then wp_slash() exactly once: these arguments arrive JSON-decoded, so
 * wp_update_post and update_post_meta unslash them again. The draft called
 * wp_unslash() on the way in as well, which ate backslashes.
 *
 * @param int   $attachment_id Attachment ID.
 * @param array $args          Handler arguments (title, caption, alt_text, description).
 * @return array|WP_Error Saved field => stored value.
 */
function bt_mcp_media_apply_fields( $attachment_id, $args ) {
	$attachment_id = (int) $attachment_id;
	if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this attachment.', array( 'status' => 403 ) );
	}

	$postarr = array( 'ID' => $attachment_id );
	$saved   = array();

	// An empty title keeps the generated one (Easy's rule); caption, description
	// and alt text apply as-is, so an empty string clears that field.
	if ( isset( $args['title'] ) && '' !== trim( (string) $args['title'] ) ) {
		$postarr['post_title'] = wp_slash( sanitize_text_field( (string) $args['title'] ) );
	}
	if ( isset( $args['caption'] ) ) {
		$postarr['post_excerpt'] = wp_slash( sanitize_text_field( (string) $args['caption'] ) );
	}
	if ( isset( $args['description'] ) ) {
		$postarr['post_content'] = wp_slash( wp_kses_post( (string) $args['description'] ) );
	}

	if ( count( $postarr ) > 1 ) {
		$updated = wp_update_post( $postarr, true );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $uid > 0 ) {
			update_post_meta( $attachment_id, '_edit_last', $uid );
		}
	}

	if ( isset( $args['alt_text'] ) ) {
		$alt = sanitize_text_field( (string) $args['alt_text'] );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
		$saved['alt_text'] = (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
	}

	if ( isset( $postarr['post_title'] ) ) {
		$saved['title'] = (string) get_the_title( $attachment_id );
	}
	if ( isset( $postarr['post_excerpt'] ) ) {
		$saved['caption'] = (string) wp_get_attachment_caption( $attachment_id );
	}
	if ( isset( $postarr['post_content'] ) ) {
		$saved['description'] = (string) get_post_field( 'post_content', $attachment_id );
	}

	return $saved;
}

/**
 * The byte ceiling for one upload.
 *
 * The site's own limit is the ceiling; a caller may ask for less, never more.
 * The draft used max( 1024, $args['max_bytes'] ) with no ceiling, so anyone who
 * could upload could also raise the size cap.
 *
 * @param array $args Handler arguments.
 * @return int Bytes.
 */
function bt_mcp_media_max_bytes( $args ) {
	$site = (int) wp_max_upload_size();
	if ( $site <= 0 ) {
		$site = 1048576;
	}
	if ( ! isset( $args['max_bytes'] ) ) {
		return $site;
	}
	$asked = absint( $args['max_bytes'] );
	if ( $asked < 1024 ) {
		$asked = 1024;
	}
	return min( $asked, $site );
}

/**
 * Write decoded bytes to a temp path from wp_tempnam().
 *
 * file_put_contents() is forbidden in handlers by PORT-PLAN section 6.1 S4, and
 * the path is always the one core handed back — never a request value — so a
 * handle is used instead.
 *
 * @param string $tmp   Temp path.
 * @param string $bytes Raw bytes.
 * @return bool
 */
function bt_mcp_media_write_temp( $tmp, $bytes ) {
	$handle = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( false === $handle ) {
		return false;
	}
	$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return ( strlen( $bytes ) === (int) $written );
}

/**
 * The extension WordPress expects for a MIME type, for renaming a type-less URL.
 *
 * @param string $mime MIME type.
 * @return string Extension without the dot, or ''.
 */
function bt_mcp_media_extension_for_mime( $mime ) {
	$map = array(
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'image/gif'       => 'gif',
		'image/webp'      => 'webp',
		'image/avif'      => 'avif',
		'application/pdf' => 'pdf',
		'video/mp4'       => 'mp4',
		'audio/mpeg'      => 'mp3',
	);
	$mime = strtolower( trim( (string) $mime ) );
	return isset( $map[ $mime ] ) ? $map[ $mime ] : '';
}

/**
 * Refuse an uploadable file, or name it the way WordPress will store it.
 *
 * Executable and interpreter extensions are refused by name before the MIME
 * check, so a `.php` file fails even on a site whose allowed-MIME filter has been
 * widened. A name with no usable extension is renamed from the bytes when the
 * bytes are an image (signed CDN URLs often carry none).
 *
 * @param string $tmp      Temp file path.
 * @param string $filename Proposed filename.
 * @return array|WP_Error array( type, name )
 */
function bt_mcp_media_checked_file( $tmp, $filename ) {
	$filename = sanitize_file_name( (string) $filename );
	if ( '' === $filename ) {
		return new WP_Error( 'bt_mcp_bad_filename', 'A usable filename is required.', array( 'status' => 400 ) );
	}
	if ( strlen( $filename ) > BT_MCP_MEDIA_MAX_FILENAME_BYTES ) {
		return new WP_Error( 'bt_mcp_bad_filename', 'That filename is longer than ' . BT_MCP_MEDIA_MAX_FILENAME_BYTES . ' bytes.', array( 'status' => 400 ) );
	}

	$extension = strtolower( (string) pathinfo( $filename, PATHINFO_EXTENSION ) );
	$denied    = array( 'php', 'php2', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'exe', 'com', 'bat', 'cmd', 'htaccess', 'html', 'htm', 'shtml', 'js', 'mjs', 'svgz' );
	if ( in_array( $extension, $denied, true ) ) {
		return new WP_Error( 'bt_mcp_bad_mime', 'Files with a .' . $extension . ' extension are never uploaded.', array( 'status' => 400 ) );
	}

	$known = wp_check_filetype( $filename, get_allowed_mime_types() );
	if ( empty( $known['type'] ) && function_exists( 'wp_get_image_mime' ) ) {
		$byte_mime = wp_get_image_mime( $tmp );
		$rename_to = bt_mcp_media_extension_for_mime( (string) $byte_mime );
		if ( '' !== $rename_to ) {
			$filename = pathinfo( $filename, PATHINFO_FILENAME ) . '.' . $rename_to;
		}
	}

	$check = wp_check_filetype_and_ext( $tmp, $filename, get_allowed_mime_types() );
	if ( empty( $check['type'] ) ) {
		return new WP_Error( 'bt_mcp_bad_mime', 'That file type is not allowed in this site\'s media library.', array( 'status' => 400 ) );
	}
	$name = ! empty( $check['proper_filename'] ) ? (string) $check['proper_filename'] : $filename;

	return array(
		'type' => (string) $check['type'],
		'name' => sanitize_file_name( $name ),
	);
}

/**
 * Resolve the optional parent post for an upload.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error Parent post ID (0 when unattached).
 */
function bt_mcp_media_parent_id( $args ) {
	if ( ! isset( $args['post_id'] ) || ! is_numeric( $args['post_id'] ) || absint( $args['post_id'] ) <= 0 ) {
		return 0;
	}
	$post_id = absint( $args['post_id'] );
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'The post_id to attach this upload to does not exist.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot attach media to that post.', array( 'status' => 403 ) );
	}
	return $post_id;
}

/**
 * Hand a temp file to the media library and clean up after it.
 *
 * @param string $tmp      Temp file path.
 * @param string $filename Stored filename.
 * @param string $mime     MIME type.
 * @param int    $parent   Parent post ID (0 for unattached).
 * @return int|WP_Error Attachment ID.
 */
function bt_mcp_media_sideload( $tmp, $filename, $mime, $parent ) {
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$file_array = array(
		'name'     => $filename,
		'tmp_name' => $tmp,
	);
	if ( '' !== (string) $mime ) {
		$file_array['type'] = (string) $mime;
	}
	$attachment_id = media_handle_sideload( $file_array, (int) $parent );
	if ( file_exists( $tmp ) ) {
		wp_delete_file( $tmp );
	}
	if ( is_wp_error( $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_upload_failed', 'WordPress could not store that file: ' . $attachment_id->get_error_message(), array( 'status' => 500 ) );
	}
	return (int) $attachment_id;
}

/**
 * Update an attachment's text fields.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'id', 'media_id', 'title', 'caption', 'alt_text', 'description' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_update_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$attachment = bt_mcp_media_attachment( $args, $allowed );
	if ( is_wp_error( $attachment ) ) {
		return $attachment;
	}
	$attachment_id = (int) $attachment->ID;

	if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this attachment.', array( 'status' => 403 ) );
	}

	$sent = false;
	foreach ( array( 'title', 'caption', 'alt_text', 'description' ) as $field ) {
		if ( isset( $args[ $field ] ) ) {
			$sent = true;
		}
	}
	if ( ! $sent ) {
		return new WP_Error( 'bt_mcp_no_fields', 'Nothing to update: send title, caption, alt_text or description.', array( 'status' => 400 ) );
	}

	$saved = bt_mcp_media_apply_fields( $attachment_id, $args );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}

	$out                 = bt_mcp_media_shape( $attachment_id );
	$out['updated']      = true;
	$out['saved_fields'] = $saved;
	return $out;
}

/**
 * Trash or permanently delete an attachment.
 *
 * `featured_on` lists the posts that used the attachment as a featured image and
 * that the caller can edit, which is the collateral a delete actually causes;
 * posts the caller cannot read are counted but not named.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'id', 'media_id', 'force' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_delete_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$attachment = bt_mcp_media_attachment( $args, $allowed );
	if ( is_wp_error( $attachment ) ) {
		return $attachment;
	}
	$attachment_id = (int) $attachment->ID;
	$force         = ! empty( $args['force'] );

	if ( ! current_user_can( 'delete_post', $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this attachment.', array( 'status' => 403 ) );
	}

	// EMPTY_TRASH_DAYS=0 turns every trash path into a permanent delete.
	if ( ! $force ) {
		$trashable = bt_mcp_trash_available( 'attachment', 'wp_delete_media' );
		if ( is_wp_error( $trashable ) ) {
			return $trashable;
		}
	}
	// Without MEDIA_TRASH core's wp_delete_attachment deletes for good even
	// when force is false. Smart Mode parks that case under U3; the result
	// reports what really happened. (A trashed attachment is refused above.)

	$featured_on    = array();
	$featured_other = 0;
	$users          = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => BT_MCP_MEDIA_MAX_PAGE,
			'fields'         => 'ids',
			'meta_key'       => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- posts that feature this attachment; capped at BT_MCP_MEDIA_MAX_PAGE.
			'meta_value'     => $attachment_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- posts that feature this attachment; capped at BT_MCP_MEDIA_MAX_PAGE.
		)
	);
	foreach ( $users as $user_post_id ) {
		if ( current_user_can( 'edit_post', $user_post_id ) ) {
			$featured_on[] = (int) $user_post_id;
		} else {
			++$featured_other;
		}
	}

	$deleted = wp_delete_attachment( $attachment_id, $force );
	if ( ! $deleted ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'The attachment could not be deleted.', array( 'status' => 500 ) );
	}

	$still_there = get_post( $attachment_id );
	$trashed     = ( $still_there && 'trash' === $still_there->post_status );

	$out = array(
		'id'                      => $attachment_id,
		'deleted'                 => ! $trashed,
		'trashed'                 => (bool) $trashed,
		'permanent'               => ! $trashed,
		'force'                   => $force,
		'featured_on'             => $featured_on,
		'featured_on_other_posts' => $featured_other,
	);
	if ( ! $force && ! $trashed ) {
		$out['note'] = 'Deleted permanently: media trash is off on this site (MEDIA_TRASH), so WordPress has no trash for attachments.';
	}
	return $out;
}

/**
 * Rotate, flip, resize or crop an image in place.
 *
 * Every editor call's return value is checked: the draft ignored them and saved
 * a half-applied image. Crop bounds are validated against the current size and
 * named in the refusal, and resize dimensions are capped so a request cannot ask
 * the image library to allocate an enormous canvas.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_edit_media_image( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_edit_media_image' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'id', 'media_id', 'operation', 'angle', 'horizontal', 'vertical', 'width', 'height', 'crop', 'x', 'y' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_edit_media_image' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$attachment = bt_mcp_media_attachment( $args, $allowed );
	if ( is_wp_error( $attachment ) ) {
		return $attachment;
	}
	$attachment_id = (int) $attachment->ID;

	if ( ! bt_mcp_media_is_image( $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_not_image', 'Attachment is not an editable image.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this attachment.', array( 'status' => 403 ) );
	}

	$operation = isset( $args['operation'] ) ? sanitize_key( (string) $args['operation'] ) : '';
	if ( ! in_array( $operation, array( 'rotate', 'flip', 'resize', 'crop' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_operation', 'operation must be rotate, flip, resize or crop.', array( 'status' => 400 ) );
	}

	$file = get_attached_file( $attachment_id );
	if ( ! $file || ! file_exists( $file ) ) {
		return new WP_Error( 'bt_mcp_missing_file', 'The original file is not on this server (CDN or offloaded library), so it cannot be edited.', array( 'status' => 409 ) );
	}

	$editor = wp_get_image_editor( $file );
	if ( is_wp_error( $editor ) ) {
		return new WP_Error( 'bt_mcp_editor_unavailable', 'No image editor could open that file: ' . $editor->get_error_message(), array( 'status' => 500 ) );
	}
	$size = $editor->get_size();
	$sw   = isset( $size['width'] ) ? (int) $size['width'] : 0;
	$sh   = isset( $size['height'] ) ? (int) $size['height'] : 0;

	$applied = array();
	if ( 'rotate' === $operation ) {
		$angle = isset( $args['angle'] ) ? (int) $args['angle'] : 90;
		$angle = ( ( $angle % 360 ) + 360 ) % 360;
		if ( ! in_array( $angle, array( 90, 180, 270 ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_angle', 'angle must be 90, 180 or 270 degrees clockwise; a full turn changes nothing.', array( 'status' => 400 ) );
		}
		$result           = $editor->rotate( $angle );
		$applied['angle'] = $angle;
	} elseif ( 'flip' === $operation ) {
		$horizontal = ! empty( $args['horizontal'] );
		$vertical   = ! empty( $args['vertical'] );
		if ( ! $horizontal && ! $vertical ) {
			return new WP_Error( 'bt_mcp_no_op', 'A flip needs horizontal, vertical or both; flipping neither axis changes nothing.', array( 'status' => 400 ) );
		}
		$result                = $editor->flip( $horizontal, $vertical );
		$applied['horizontal'] = $horizontal;
		$applied['vertical']   = $vertical;
	} elseif ( 'resize' === $operation ) {
		$width  = isset( $args['width'] ) ? absint( $args['width'] ) : 0;
		$height = isset( $args['height'] ) ? absint( $args['height'] ) : 0;
		if ( 0 === $width && 0 === $height ) {
			return new WP_Error( 'bt_mcp_missing_args', 'resize needs width, height or both.', array( 'status' => 400 ) );
		}
		if ( $width > BT_MCP_MEDIA_MAX_DIMENSION || $height > BT_MCP_MEDIA_MAX_DIMENSION ) {
			return new WP_Error( 'bt_mcp_dimension_too_large', 'resize width and height must be at or below ' . BT_MCP_MEDIA_MAX_DIMENSION . ' pixels.', array( 'status' => 413 ) );
		}
		$cropping = ! empty( $args['crop'] );
		if ( $cropping && ( 0 === $width || 0 === $height ) ) {
			return new WP_Error( 'bt_mcp_missing_args', 'crop: true needs both width and height.', array( 'status' => 400 ) );
		}
		$result            = $editor->resize( $width ? $width : null, $height ? $height : null, $cropping );
		$applied['width']  = $width;
		$applied['height'] = $height;
		$applied['crop']   = $cropping;
	} else {
		$width  = isset( $args['width'] ) ? absint( $args['width'] ) : 0;
		$height = isset( $args['height'] ) ? absint( $args['height'] ) : 0;
		$x      = isset( $args['x'] ) ? absint( $args['x'] ) : 0;
		$y      = isset( $args['y'] ) ? absint( $args['y'] ) : 0;
		if ( 0 === $width || 0 === $height ) {
			return new WP_Error( 'bt_mcp_missing_args', 'crop needs width and height.', array( 'status' => 400 ) );
		}
		if ( $x + $width > $sw || $y + $height > $sh ) {
			return new WP_Error(
				'bt_mcp_invalid_crop',
				sprintf( 'The crop area (%1$d,%2$d %3$dx%4$d) does not fit inside the current image size (%5$dx%6$d).', $x, $y, $width, $height, $sw, $sh ),
				array( 'status' => 400 )
			);
		}
		$result            = $editor->crop( $x, $y, $width, $height, $width, $height );
		$applied['x']      = $x;
		$applied['y']      = $y;
		$applied['width']  = $width;
		$applied['height'] = $height;
	}

	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'bt_mcp_edit_failed', 'The image editor refused that operation: ' . $result->get_error_message(), array( 'status' => 500 ) );
	}
	if ( ! $result ) {
		return new WP_Error( 'bt_mcp_edit_failed', 'The image editor could not apply that operation.', array( 'status' => 500 ) );
	}

	$saved = $editor->save( $file );
	if ( is_wp_error( $saved ) ) {
		return new WP_Error( 'bt_mcp_save_failed', 'The edited image could not be saved: ' . $saved->get_error_message(), array( 'status' => 500 ) );
	}

	$regenerated = wp_generate_attachment_metadata( $attachment_id, $file );
	if ( is_array( $regenerated ) && $regenerated ) {
		wp_update_attachment_metadata( $attachment_id, $regenerated );
	}

	$out            = bt_mcp_media_shape( $attachment_id );
	$out['edited']  = true;
	$out['applied'] = $applied;
	return $out;
}

/**
 * Regenerate the generated sizes for a batch of images.
 *
 * Per-id reasons are reported instead of a bare id, and the batch cap is a named
 * constant: this is the heaviest tool in the batch, and an unbounded id list is
 * how a request times out halfway through a write.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_regenerate_media_sizes( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_regenerate_media_sizes' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'ids' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_regenerate_media_sizes' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	if ( empty( $args['ids'] ) || ! is_array( $args['ids'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'ids (array of attachment IDs) is required.', array( 'status' => 400 ) );
	}

	$requested = array();
	foreach ( $args['ids'] as $raw_id ) {
		if ( is_numeric( $raw_id ) && absint( $raw_id ) > 0 ) {
			$requested[] = absint( $raw_id );
		}
	}
	if ( ! $requested ) {
		return new WP_Error( 'bt_mcp_missing_args', 'ids contained no usable attachment IDs.', array( 'status' => 400 ) );
	}
	if ( count( $requested ) > BT_MCP_MEDIA_MAX_IDS ) {
		return new WP_Error(
			'bt_mcp_batch_too_large',
			sprintf( '%d ids given; at most %d per call. Split the batch and call again.', count( $requested ), BT_MCP_MEDIA_MAX_IDS ),
			array( 'status' => 413 )
		);
	}

	$done    = array();
	$failed  = array();
	$reasons = array();

	foreach ( $requested as $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			$reasons[ (string) $attachment_id ] = 'not_found';
			$failed[]                           = $attachment_id;
			continue;
		}
		if ( 'trash' === $post->post_status ) {
			$reasons[ (string) $attachment_id ] = 'trashed';
			$failed[]                           = $attachment_id;
			continue;
		}
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			$reasons[ (string) $attachment_id ] = 'forbidden';
			$failed[]                           = $attachment_id;
			continue;
		}
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			$reasons[ (string) $attachment_id ] = 'not_image';
			$failed[]                           = $attachment_id;
			continue;
		}
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			$reasons[ (string) $attachment_id ] = 'missing_file';
			$failed[]                           = $attachment_id;
			continue;
		}
		$meta = wp_generate_attachment_metadata( $attachment_id, $file );
		if ( is_wp_error( $meta ) || empty( $meta ) ) {
			$reasons[ (string) $attachment_id ] = is_wp_error( $meta ) ? $meta->get_error_code() : 'no_metadata';
			$failed[]                           = $attachment_id;
			continue;
		}
		wp_update_attachment_metadata( $attachment_id, $meta );
		$done[] = $attachment_id;
	}

	return array(
		'requested'   => count( $requested ),
		'regenerated' => $done,
		'failed'      => $failed,
		'reasons'     => $reasons,
	);
}
