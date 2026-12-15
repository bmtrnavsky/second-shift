<?php
/**
 * BT-MCP media read handlers (3 tools): wp_get_media, wp_list_media,
 * wp_count_media.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/media/class-get-media.php — the attachment output
 * shape and the not-found contract.
 * easy-mcp-ai/includes/tools/media/class-list-media.php — the query argument set
 * that matters on a real library (per_page/page, search, media_type vs mime_type,
 * author, parent, after/before, include, orderby/order) and the total +
 * total_pages paging contract.
 * easy-mcp-ai/includes/tools/media/class-count-media.php — counts grouped by MIME
 * type from wp_count_attachments, each value an integer.
 *
 * Rewritten, not copied: reads live in their own file so the write path is not
 * loaded to answer a list (PORT-PLAN section 3 split rule, same shape as the
 * taxonomy-read split in B2); every read runs with a page cap (BT_MCP_MEDIA_MAX_PAGE
 * rows, never an unbounded query); rows the caller cannot read_post are filtered
 * one by one, so a multi-author library does not leak other authors titles; count
 * reports total, trashed and a by_type roll-up instead of handing back the raw
 * wp_count_attachments object; and unknown arguments are refused by name with the
 * accepted list, so a typo like mime_types fails loudly instead of returning the
 * whole library.
 *
 * Danger: read-only. wp_get_media returns the stored attachment metadata, which
 * includes generated size filenames but no absolute server path.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus a per-object
 * read_post check. Helpers live in class-bt-mcp-handlers-media.php, which this
 * file require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-media.php';

/**
 * Get one attachment.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'id', 'media_id' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_get_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$attachment = bt_mcp_media_attachment( $args, $allowed );
	if ( is_wp_error( $attachment ) ) {
		return $attachment;
	}
	$attachment_id = (int) $attachment->ID;
	if ( ! current_user_can( 'read_post', $attachment_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this attachment.', array( 'status' => 403 ) );
	}

	$out = bt_mcp_media_shape( $attachment_id );

	$meta = wp_get_attachment_metadata( $attachment_id );
	if ( is_array( $meta ) ) {
		$out['metadata'] = $meta;
		$out['sizes']    = array();
		if ( isset( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $name => $size ) {
				if ( ! is_array( $size ) ) {
					continue;
				}
				$out['sizes'][ sanitize_key( (string) $name ) ] = array(
					'width'  => isset( $size['width'] ) ? (int) $size['width'] : 0,
					'height' => isset( $size['height'] ) ? (int) $size['height'] : 0,
					'mime'   => isset( $size['mime-type'] ) ? (string) $size['mime-type'] : '',
					'file'   => isset( $size['file'] ) ? (string) $size['file'] : '',
				);
			}
		}
	}

	return $out;
}

/**
 * List library attachments.
 *
 * `total` is the number of rows the query matched; `count` is how many survived
 * the per-row read_post filter, so the two can differ on a multi-author site.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'per_page', 'page', 's', 'search', 'mime_type', 'media_type', 'author', 'parent', 'after', 'before', 'orderby', 'order', 'include' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_list_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$per_page = isset( $args['per_page'] ) ? absint( $args['per_page'] ) : 20;
	$per_page = max( 1, min( BT_MCP_MEDIA_MAX_PAGE, $per_page ) );
	$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;

	$query_args = array(
		'post_type'           => 'attachment',
		'post_status'         => 'inherit',
		'posts_per_page'      => $per_page,
		'paged'               => $page,
		'ignore_sticky_posts' => true,
		'no_found_rows'       => false,
	);

	$search = '';
	if ( isset( $args['s'] ) ) {
		$search = sanitize_text_field( (string) $args['s'] );
	} elseif ( isset( $args['search'] ) ) {
		$search = sanitize_text_field( (string) $args['search'] );
	}
	if ( '' !== $search ) {
		$query_args['s'] = $search;
	}

	$mime = isset( $args['mime_type'] ) ? sanitize_mime_type( (string) $args['mime_type'] ) : '';
	$type = isset( $args['media_type'] ) ? sanitize_key( (string) $args['media_type'] ) : '';
	if ( '' !== $mime ) {
		$query_args['post_mime_type'] = $mime;
	} elseif ( '' !== $type ) {
		if ( ! in_array( $type, array( 'image', 'video', 'audio', 'application', 'text' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_media_type', 'media_type must be image, video, audio, application or text.', array( 'status' => 400 ) );
		}
		$query_args['post_mime_type'] = $type;
	}

	if ( isset( $args['author'] ) ) {
		$query_args['author'] = absint( $args['author'] );
	}
	if ( isset( $args['parent'] ) && is_numeric( $args['parent'] ) ) {
		$query_args['post_parent'] = absint( $args['parent'] );
	}
	if ( isset( $args['include'] ) ) {
		$include = is_array( $args['include'] ) ? $args['include'] : array( $args['include'] );
		$ids     = array();
		foreach ( array_slice( $include, 0, BT_MCP_MEDIA_MAX_PAGE ) as $raw_id ) {
			if ( is_numeric( $raw_id ) && absint( $raw_id ) > 0 ) {
				$ids[] = absint( $raw_id );
			}
		}
		if ( ! $ids ) {
			return new WP_Error( 'bt_mcp_missing_args', 'include needs at least one attachment ID.', array( 'status' => 400 ) );
		}
		$query_args['post__in'] = $ids;
	}

	$date_query = array();
	if ( isset( $args['after'] ) && '' !== trim( (string) $args['after'] ) ) {
		$date_query['after'] = sanitize_text_field( (string) $args['after'] );
	}
	if ( isset( $args['before'] ) && '' !== trim( (string) $args['before'] ) ) {
		$date_query['before'] = sanitize_text_field( (string) $args['before'] );
	}
	if ( $date_query ) {
		$date_query['inclusive']  = true;
		$query_args['date_query'] = array( $date_query );
	}

	$orderby_map = array(
		'date'     => 'date',
		'id'       => 'ID',
		'title'    => 'title',
		'modified' => 'modified',
		'author'   => 'author',
		'parent'   => 'parent',
	);
	$orderby     = isset( $args['orderby'] ) ? sanitize_key( (string) $args['orderby'] ) : 'date';
	if ( ! isset( $orderby_map[ $orderby ] ) ) {
		return new WP_Error( 'bt_mcp_bad_orderby', 'orderby must be one of: ' . implode( ', ', array_keys( $orderby_map ) ) . '.', array( 'status' => 400 ) );
	}
	$order = isset( $args['order'] ) ? strtoupper( sanitize_key( (string) $args['order'] ) ) : 'DESC';
	if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_order', 'order must be ASC or DESC.', array( 'status' => 400 ) );
	}
	$query_args['orderby'] = $orderby_map[ $orderby ];
	$query_args['order']   = $order;

	$query = new WP_Query( $query_args );
	$items = array();
	foreach ( $query->posts as $row ) {
		if ( ! current_user_can( 'read_post', $row->ID ) ) {
			continue;
		}
		$items[] = bt_mcp_media_shape( (int) $row->ID );
	}

	return array(
		'total'       => (int) $query->found_posts,
		'total_pages' => (int) $query->max_num_pages,
		'page'        => $page,
		'per_page'    => $per_page,
		'count'       => count( $items ),
		'media'       => $items,
	);
}

/**
 * Count attachments, grouped by MIME type.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_count_media( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_count_media' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$allowed = array( 'mime_type' );
	$unknown = bt_mcp_media_reject_unknown_args( $args, $allowed, 'wp_count_media' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$mime   = isset( $args['mime_type'] ) ? sanitize_mime_type( (string) $args['mime_type'] ) : '';
	$counts = $mime ? wp_count_attachments( $mime ) : wp_count_attachments();

	$by_type = array(
		'image'       => 0,
		'video'       => 0,
		'audio'       => 0,
		'application' => 0,
		'text'        => 0,
		'other'       => 0,
	);
	$flat    = array();
	$total   = 0;
	foreach ( (array) $counts as $key => $value ) {
		if ( ! is_numeric( $value ) ) {
			continue;
		}
		$key          = (string) $key;
		$value        = (int) $value;
		$flat[ $key ] = $value;
		if ( 'trash' === $key ) {
			continue;
		}
		$total += $value;
		$type   = (string) strtok( $key, '/' );
		if ( isset( $by_type[ $type ] ) ) {
			$by_type[ $type ] += $value;
		} else {
			$by_type['other'] += $value;
		}
	}

	return array(
		'mime_type_filter' => $mime,
		'total'            => $total,
		'trashed'          => isset( $flat['trash'] ) ? (int) $flat['trash'] : 0,
		'by_type'          => $by_type,
		'counts'           => $flat,
	);
}
