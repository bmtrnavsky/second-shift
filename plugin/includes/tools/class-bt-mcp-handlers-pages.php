<?php
/**
 * BT-MCP pages handlers (5 tools): create, get, update, delete, list.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/pages/class-{create-page,get-page,update-page,delete-page,list-pages}.php
 * (GPLv2+) as base: PATCH semantics with clear[], date vs date_gmt refusal,
 * future-needs-a-date, hierarchical parent, page template, password,
 * featured_media, author reassignment, tax_input, show_in_rest meta with a
 * meta_ignored report, and the page's own create/edit/delete capability map.
 *
 * Rewritten, not copied: core wp_insert_post/wp_update_post/wp_trash_post
 * instead of a REST round-trip, so publish/private needs publish_posts,
 * author needs edit_others_posts, featured_media needs edit_post on the
 * attachment, and the parent must be an existing page (never the page
 * itself). Arguments are unslashed once and wp_slash()ed once before the
 * write, exactly like the posts handlers. Shared helpers (status map, meta,
 * terms, thumbnail, saved_fields) come from class-bt-mcp-handlers-posts.php.
 * Not ported: Easy's "Force draft on create" setting, which is a vendor
 * option BT-MCP does not have.
 *
 * Danger: wp_delete_page force=true is irreversible; without force the page
 * goes to the trash. wp_update_page can change status, parent, author and
 * template, all behind the page's own capability map plus object checks.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';

if ( ! defined( 'BT_MCP_PAGES_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_PAGES_MAX_PER_PAGE', 100 );
}

/**
 * Resolve a page ID from page_id, id or post_id.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_pages_id( $args ) {
	foreach ( array( 'page_id', 'id', 'post_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
			return absint( $args[ $key ] );
		}
	}
	return new WP_Error( 'bt_mcp_missing_id', 'Page ID (page_id or id) is required.', array( 'status' => 400 ) );
}

/**
 * Load a page, refusing every other post type.
 *
 * @param array $args Handler arguments.
 * @return WP_Post|WP_Error
 */
function bt_mcp_pages_get( $args ) {
	$page_id = bt_mcp_pages_id( $args );
	if ( is_wp_error( $page_id ) ) {
		return $page_id;
	}
	$page = get_post( $page_id );
	if ( ! $page || 'page' !== $page->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'Page not found.', array( 'status' => 404 ) );
	}
	return $page;
}

/**
 * Shape a page for tool output.
 *
 * @param WP_Post $page Page object.
 * @return array
 */
function bt_mcp_pages_shape( $page ) {
	return array(
		'id'             => (int) $page->ID,
		'title'          => get_the_title( $page ),
		'slug'           => $page->post_name,
		'status'         => $page->post_status,
		'date'           => $page->post_date,
		'modified'       => $page->post_modified,
		'link'           => get_permalink( $page ),
		'parent'         => (int) $page->post_parent,
		'order'          => (int) $page->menu_order,
		'template'       => (string) get_page_template_slug( $page ),
		'author'         => (int) $page->post_author,
		'excerpt'        => $page->post_excerpt,
		'comment_status' => $page->comment_status,
		'ping_status'    => $page->ping_status,
		'featured_media' => (int) get_post_thumbnail_id( $page->ID ),
	);
}





/**
 * Apply the optional featured image.
 *
 * @param int   $page_id  Page ID.
 * @param mixed $media_id Attachment ID (0 removes).
 * @return true|WP_Error
 */
function bt_mcp_pages_set_thumbnail( $page_id, $media_id ) {
	$page_id  = absint( $page_id );
	$media_id = absint( $media_id );
	if ( ! current_user_can( 'edit_post', $page_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot set the featured image of this page.', array( 'status' => 403 ) );
	}
	$ok = bt_mcp_posts_check_thumbnail( $media_id );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	if ( $media_id ) {
		set_post_thumbnail( $page_id, $media_id );
	} else {
		delete_post_thumbnail( $page_id );
	}
	return true;
}

/**
 * wp_create_page: create a page with the full posted-page field set.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_page( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_page' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$pto = get_post_type_object( 'page' );
	if ( ! $pto ) {
		return new WP_Error( 'bt_mcp_no_pages', 'Pages are not registered on this site.', array( 'status' => 500 ) );
	}
	if ( ! current_user_can( $pto->cap->create_posts ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot create pages.', array( 'status' => 403 ) );
	}

	$text              = bt_mcp_content_text( $args );
	$title             = $text['title'];
	$content           = $text['content'];
	$excerpt           = $text['excerpt'];
	$allow_empty_title = $text['allow_empty_title'];

	$require = bt_mcp_content_require_for_create( $title, $content, $excerpt, $allow_empty_title, 'page' );
	if ( is_wp_error( $require ) ) {
		return $require;
	}

	$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'draft';
	if ( 'trash' === $status ) {
		return new WP_Error( 'bt_mcp_bad_status', 'A new page cannot be created in the trash.', array( 'status' => 400 ) );
	}
	$check = bt_mcp_posts_check_status( $status, $pto );
	if ( is_wp_error( $check ) ) {
		return $check;
	}

	$dates = bt_mcp_content_dates( $args, $status );
	if ( is_wp_error( $dates ) ) {
		return $dates;
	}
	$discussion = bt_mcp_content_discussion( $args );
	if ( is_wp_error( $discussion ) ) {
		return $discussion;
	}

	$postarr = array_merge(
		array(
			'post_type'    => 'page',
			'post_title'   => wp_slash( $title ),
			'post_content' => wp_slash( $content ),
			'post_excerpt' => wp_slash( $excerpt ),
			'post_status'  => $status,
		),
		$dates,
		$discussion,
		bt_mcp_content_named_fields( $args )
	);

	if ( isset( $args['parent'] ) || isset( $args['post_parent'] ) ) {
		$raw_parent = isset( $args['parent'] ) ? $args['parent'] : $args['post_parent'];
		$parent     = bt_mcp_content_parent( $raw_parent, 'page' );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$postarr['post_parent'] = $parent;
	}
	if ( isset( $args['author'] ) ) {
		$author = bt_mcp_content_author( $args['author'], $pto );
		if ( is_wp_error( $author ) ) {
			return $author;
		}
		$postarr['post_author'] = $author;
	}

	// A-4: validate featured_media BEFORE the insert, so a bad value refuses
	// the whole call and no page is created.
	$media_ok = bt_mcp_content_check_media( $args );
	if ( is_wp_error( $media_ok ) ) {
		return $media_ok;
	}

	$page_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $page_id ) ) {
		return $page_id;
	}
	if ( ! $page_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Page was not created.', array( 'status' => 500 ) );
	}

	if ( isset( $args['featured_media'] ) ) {
		$thumb = bt_mcp_pages_set_thumbnail( $page_id, $args['featured_media'] );
		if ( is_wp_error( $thumb ) ) {
			return bt_mcp_posts_partial_error( $thumb, $page_id, 'created' );
		}
	}

	$terms = bt_mcp_posts_apply_terms( $page_id, 'page', $args );
	$meta  = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $page_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved = get_post( $page_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_create_verify_failed', 'Page created but could not be read back.', array( 'status' => 500, 'post_id' => (int) $page_id, 'partial' => true, 'created' => true ) );
	}

	$out                 = bt_mcp_pages_shape( $saved );
	$out['content']      = $saved->post_content;
	$out['created']      = true;
	$out['saved_fields'] = bt_mcp_posts_saved_fields( $page_id );
	$out['meta_saved']   = array_keys( $meta['saved'] );
	$out['meta_ignored'] = $meta['ignored'];
	if ( $terms['created_tag_ids'] ) {
		$out['created_tag_ids'] = $terms['created_tag_ids'];
	}
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	if ( $meta['ignored'] ) {
		$out['notice'] = 'Some meta keys were not persisted (not registered with show_in_rest, protected, or unauthorized).';
	}
	return $out;
}

/**
 * wp_get_page: one page with the fields the editor client expects.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_page( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_page' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$page = bt_mcp_pages_get( $args );
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	if ( ! current_user_can( 'read_post', $page->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this page.', array( 'status' => 403 ) );
	}
	$out            = bt_mcp_pages_shape( $page );
	$out['content'] = $page->post_content;
	$out['meta']    = bt_mcp_posts_visible_meta( $page->ID );
	return $out;
}

/**
 * wp_update_page: PATCH-style update of an existing page.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_page( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_page' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$page = bt_mcp_pages_get( $args );
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	$page_id = (int) $page->ID;
	if ( ! current_user_can( 'edit_post', $page_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this page.', array( 'status' => 403 ) );
	}
	$pto = get_post_type_object( 'page' );
	if ( ! $pto ) {
		return new WP_Error( 'bt_mcp_no_pages', 'Pages are not registered on this site.', array( 'status' => 500 ) );
	}

	$clear = bt_mcp_posts_parse_clear( $args );
	if ( is_wp_error( $clear ) ) {
		return $clear;
	}

	$status = bt_mcp_content_update_status( $args, $pto, 'wp_delete_page' );
	if ( is_wp_error( $status ) ) {
		return $status;
	}

	$dates = bt_mcp_content_dates( $args, $status );
	if ( is_wp_error( $dates ) ) {
		return $dates;
	}
	$discussion = bt_mcp_content_discussion( $args );
	if ( is_wp_error( $discussion ) ) {
		return $discussion;
	}

	$postarr = array_merge( array( 'ID' => $page_id ), $dates, $discussion );
	foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $arg_key => $column ) {
		if ( in_array( $arg_key, $clear, true ) ) {
			$postarr[ $column ] = '';
		} elseif ( isset( $args[ $arg_key ] ) && '' !== (string) $args[ $arg_key ] ) {
			$postarr[ $column ] = wp_slash( bt_mcp_strip_nul( (string) $args[ $arg_key ] ) );
		}
	}
	if ( $status ) {
		$postarr['post_status'] = $status;
	}
	$postarr = array_merge( $postarr, bt_mcp_content_named_fields( $args ) );
	if ( isset( $args['parent'] ) || isset( $args['post_parent'] ) ) {
		$raw_parent = isset( $args['parent'] ) ? $args['parent'] : $args['post_parent'];
		$parent     = bt_mcp_content_parent( $raw_parent, 'page', $page_id );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$postarr['post_parent'] = $parent;
	}
	if ( isset( $args['author'] ) ) {
		$author = bt_mcp_content_author( $args['author'], $pto );
		if ( is_wp_error( $author ) ) {
			return $author;
		}
		$postarr['post_author'] = $author;
	}

	$empty = bt_mcp_content_resulting_empty(
		isset( $postarr['post_title'] ) ? $postarr['post_title'] : $page->post_title,
		isset( $postarr['post_content'] ) ? $postarr['post_content'] : $page->post_content,
		isset( $postarr['post_excerpt'] ) ? $postarr['post_excerpt'] : $page->post_excerpt
	);
	if ( is_wp_error( $empty ) ) {
		return $empty;
	}

	// A-4: validate featured_media BEFORE the write.
	$media_ok = bt_mcp_content_check_media( $args );
	if ( is_wp_error( $media_ok ) ) {
		return $media_ok;
	}

	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}
	if ( ! $updated ) {
		return new WP_Error( 'bt_mcp_update_failed', 'Page was not updated.', array( 'status' => 500 ) );
	}
	bt_mcp_content_note_editor( $page_id );

	if ( isset( $args['featured_media'] ) ) {
		$thumb = bt_mcp_pages_set_thumbnail( $page_id, $args['featured_media'] );
		if ( is_wp_error( $thumb ) ) {
			return bt_mcp_posts_partial_error( $thumb, $page_id, 'updated' );
		}
	}

	$terms = bt_mcp_posts_apply_terms( $page_id, 'page', $args );
	$meta  = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $page_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved = get_post( $page_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_update_verify_failed', 'Page updated but could not be read back.', array( 'status' => 500 ) );
	}

	$out                 = bt_mcp_pages_shape( $saved );
	$out['content']      = $saved->post_content;
	$out['updated']      = true;
	$out['saved_fields'] = bt_mcp_posts_saved_fields( $page_id );
	$out['meta_saved']   = array_keys( $meta['saved'] );
	$out['meta_ignored'] = $meta['ignored'];
	if ( $terms['created_tag_ids'] ) {
		$out['created_tag_ids'] = $terms['created_tag_ids'];
	}
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	if ( $meta['ignored'] ) {
		$out['notice'] = 'Some meta keys were not persisted (not registered with show_in_rest, protected, or unauthorized).';
	}
	return $out;
}

/**
 * wp_delete_page: trash a page, or delete it permanently with force.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_page( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_page' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$page = bt_mcp_pages_get( $args );
	if ( is_wp_error( $page ) ) {
		return $page;
	}
	$page_id = (int) $page->ID;
	if ( ! current_user_can( 'delete_post', $page_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this page.', array( 'status' => 403 ) );
	}

	$previous_status = $page->post_status;
	$title           = get_the_title( $page );
	$children        = get_children(
		array(
			'post_parent' => $page_id,
			'post_type'   => 'page',
			'post_status' => 'any',
			'fields'      => 'ids',
			'numberposts' => 20,
		)
	);
	$child_ids       = array_map( 'intval', array_values( (array) $children ) );

	$out = bt_mcp_content_remove( $page_id, $title, $previous_status, $args, 'wp_delete_page', 'page' );
	if ( is_wp_error( $out ) ) {
		return $out;
	}
	$out['children_orphaned'] = $child_ids;
	if ( ! empty( $out['trashed'] ) ) {
		$out['note'] = 'Trashed: the page stays out of the front end until restored; children keep their parent.';
	}
	return $out;
}

/**
 * wp_list_pages: paginated page list with allowlisted filters.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_pages( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_pages' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( BT_MCP_PAGES_MAX_PER_PAGE, absint( $args['per_page'] ) ) ) : 20;
	$page_num = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;

	$query_args = array(
		'post_type'      => 'page',
		'posts_per_page' => $per_page,
		'paged'          => $page_num,
		'post_status'    => 'any',
		'perm'           => 'readable',
	);

	$search = '';
	if ( isset( $args['s'] ) && '' !== (string) $args['s'] ) {
		$search = sanitize_text_field( (string) $args['s'] );
	} elseif ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
		$search = sanitize_text_field( (string) $args['search'] );
	}
	if ( '' !== $search ) {
		$query_args['s'] = $search;
	}
	if ( isset( $args['parent'] ) ) {
		$query_args['post_parent'] = absint( $args['parent'] );
	}
	if ( ! empty( $args['status'] ) ) {
		$query_args['post_status'] = sanitize_key( (string) $args['status'] );
	}
	if ( ! empty( $args['orderby'] ) ) {
		$orderby = sanitize_key( (string) $args['orderby'] );
		if ( in_array( $orderby, array( 'date', 'title', 'menu_order', 'id', 'modified', 'parent' ), true ) ) {
			$query_args['orderby'] = $orderby;
		}
	}
	if ( ! empty( $args['order'] ) ) {
		$query_args['order'] = ( 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
	}

	$query = new WP_Query( $query_args );
	$items = array();
	foreach ( $query->posts as $p ) {
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			continue;
		}
		$items[] = bt_mcp_pages_shape( $p );
	}

	return array(
		'total'       => (int) $query->found_posts,
		'count'       => count( $items ),
		'total_pages' => (int) $query->max_num_pages,
		'page'        => $page_num,
		'per_page'    => $per_page,
		'pages'       => $items,
	);
}
