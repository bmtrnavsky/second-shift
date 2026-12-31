<?php
/**
 * BT-MCP custom post type handlers (5 tools): create, get, update, delete,
 * list, for any post type registered with show_in_rest.
 *
 * Borrow: easy-mcp-ai includes/tools/cpt/class-{create-cpt-item,get-cpt-item,
 * update-cpt-item,delete-cpt-item,list-cpt-items}.php and
 * includes/tools/class-post-type-rest-base.php (GPLv2+) as base: the
 * rest_base-or-post_type argument, the built-in-type refusal, the
 * wp/v2-namespace requirement, the reserved/shared rest_base checks, the
 * per-type create/edit/delete capability map, supported-feature refusals and
 * the status/date/parent/author field set.
 *
 * Rewritten, not copied: core wp_insert_post/wp_update_post/wp_trash_post
 * instead of a REST round-trip, so the type's own capability object decides,
 * and every explicitly sent field is checked against post_type_supports()
 * before the write (a CPT without 'editor' refuses content rather than
 * silently dropping it). The resolved rest_base is validated but never used
 * to route a request: no internal REST dispatch. `post_type` is accepted as
 * an alias of `rest_base`, and a rest_base is only accepted when exactly one
 * REST-visible type claims it.
 *
 * Danger: wp_delete_cpt_item force=true is irreversible. The type's own
 * edit/delete capabilities are enforced in addition to gate 1.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';

if ( ! defined( 'BT_MCP_CPT_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_CPT_MAX_PER_PAGE', 100 );
}

/**
 * Built-in post types that own a dedicated tool and are refused here.
 *
 * @return array
 */
function bt_mcp_cpt_builtins() {
	return array(
		'post',
		'page',
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	);
}

/**
 * Resolve a REST-visible custom post type from post_type or rest_base.
 *
 * Gate 1 runs in the calling handler (S2 requires the tool's own name there);
 * this only resolves the type and checks the type's own capability.
 *
 * @param array  $args Handler arguments.
 * @param string $need create|edit|read.
 * @return WP_Post_Type|WP_Error
 */
function bt_mcp_cpt_resolve( $args, $need ) {
	$raw = '';
	foreach ( array( 'post_type', 'rest_base', 'type' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$raw = trim( (string) $args[ $key ] );
			break;
		}
	}
	if ( '' === $raw ) {
		return new WP_Error( 'bt_mcp_missing_args', 'post_type (or rest_base) is required.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '/^[A-Za-z0-9_-]{1,32}$/', $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_post_type', 'rest_base must be 1-32 characters of letters, digits, underscore or dash.', array( 'status' => 400 ) );
	}

	$slug = sanitize_key( $raw );
	$pto  = get_post_type_object( $slug );

	if ( ! $pto ) {
		$matches = array();
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $candidate ) {
			$base = ! empty( $candidate->rest_base ) ? (string) $candidate->rest_base : $candidate->name;
			if ( $base === $raw ) {
				$matches[] = $candidate;
			}
		}
		if ( 1 === count( $matches ) ) {
			$pto  = $matches[0];
			$slug = $pto->name;
		} elseif ( count( $matches ) > 1 ) {
			return new WP_Error( 'bt_mcp_shared_rest_base', 'More than one post type uses the rest_base "' . $raw . '"; send the post_type slug instead.', array( 'status' => 409 ) );
		} else {
			return new WP_Error( 'bt_mcp_bad_post_type', 'Unknown post type or rest_base: ' . $raw . '.', array( 'status' => 404 ) );
		}
	}

	if ( in_array( $slug, bt_mcp_cpt_builtins(), true ) ) {
		return new WP_Error( 'bt_mcp_use_dedicated_tool', $slug . ' has its own tool; wp_create_post, wp_create_page and the wp_*_block tools cover the built-ins.', array( 'status' => 400 ) );
	}
	if ( empty( $pto->show_in_rest ) ) {
		return new WP_Error( 'bt_mcp_not_rest_visible', 'Post type ' . $slug . ' is not registered with show_in_rest.', array( 'status' => 400 ) );
	}
	$namespace = ! empty( $pto->rest_namespace ) ? (string) $pto->rest_namespace : 'wp/v2';
	if ( 'wp/v2' !== $namespace ) {
		return new WP_Error( 'bt_mcp_foreign_namespace', 'Post type ' . $slug . ' is exposed under the ' . $namespace . ' namespace, which this tool does not touch.', array( 'status' => 400 ) );
	}

	if ( 'create' === $need ) {
		$cap = $pto->cap->create_posts;
	} elseif ( 'edit' === $need ) {
		$cap = $pto->cap->edit_posts;
	} else {
		$cap = 'read';
	}
	if ( ! current_user_can( $cap ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot ' . $need . ' items of ' . $slug . '.', array( 'status' => 403 ) );
	}

	return $pto;
}

/**
 * Refuse a field the post type does not support.
 *
 * @param WP_Post_Type $pto     Post type object.
 * @param string       $support Support key.
 * @param string       $field   Argument name for the message.
 * @return true|WP_Error
 */
function bt_mcp_cpt_support( $pto, $support, $field ) {
	if ( post_type_supports( $pto->name, $support ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_unsupported_field',
		'Post type ' . $pto->name . ' does not support "' . $support . '", so ' . $field . ' cannot be set here.',
		array( 'status' => 400 )
	);
}

/**
 * Build the postarr for a CPT item create/update.
 *
 * @param array        $args Handler arguments.
 * @param WP_Post_Type $pto  Post type object.
 * @param string       $mode create|update.
 * @param WP_Post|null $post Existing post on update.
 * @return array|WP_Error
 */
function bt_mcp_cpt_fields( $args, $pto, $mode, $post = null ) {
	$postarr = array();
	$is_new  = ( 'create' === $mode );
	if ( $is_new ) {
		$postarr['post_type'] = $pto->name;
	} else {
		$postarr['ID'] = (int) $post->ID;
	}

	$clear = $is_new ? array() : bt_mcp_posts_parse_clear( $args );
	if ( is_wp_error( $clear ) ) {
		return $clear;
	}

	foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $arg_key => $column ) {
		$was_sent = isset( $args[ $arg_key ] ) && ( $is_new || '' !== (string) $args[ $arg_key ] );
		if ( in_array( $arg_key, $clear, true ) ) {
			$postarr[ $column ] = '';
			$was_sent           = true;
		} elseif ( isset( $args[ $arg_key ] ) && ( $is_new || '' !== (string) $args[ $arg_key ] ) ) {
			// NUL bytes are stripped by the shared helper (bt-mcp-text.php, A-6).
			$postarr[ $column ] = wp_slash( bt_mcp_strip_nul( (string) $args[ $arg_key ] ) );
			$was_sent           = true;
		}
		if ( ! $was_sent ) {
			continue;
		}
		$support = ( 'content' === $arg_key ) ? 'editor' : $arg_key;
		$ok      = bt_mcp_cpt_support( $pto, $support, $arg_key );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
	}

	if ( $is_new ) {
		$title   = isset( $args['title'] ) && is_scalar( $args['title'] ) ? (string) $args['title'] : '';
		$content = isset( $args['content'] ) && is_scalar( $args['content'] ) ? (string) $args['content'] : '';
		$excerpt = isset( $args['excerpt'] ) && is_scalar( $args['excerpt'] ) ? (string) $args['excerpt'] : '';
		$allow   = ! empty( $args['allow_empty_title'] );
		if ( $allow && '' === trim( $title ) && '' === trim( $content ) && '' === trim( $excerpt ) ) {
			return new WP_Error( 'bt_mcp_empty_post', 'Title, content, or excerpt is required.', array( 'status' => 400 ) );
		}
		if ( ! $allow && '' === trim( $title ) ) {
			return new WP_Error( 'bt_mcp_empty_post', 'Title is required (or pass allow_empty_title with content/excerpt).', array( 'status' => 400 ) );
		}
	}

	$status = $is_new ? ( isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'draft' ) : null;
	if ( ! $is_new && isset( $args['status'] ) ) {
		$status = sanitize_key( (string) $args['status'] );
		if ( 'trash' === $status ) {
			return new WP_Error( 'bt_mcp_use_delete', 'Cannot set status to "trash" here; use wp_delete_cpt_item.', array( 'status' => 400 ) );
		}
	}
	if ( $is_new && 'trash' === $status ) {
		return new WP_Error( 'bt_mcp_bad_status', 'A new item cannot be created in the trash.', array( 'status' => 400 ) );
	}
	if ( null !== $status ) {
		$check = bt_mcp_posts_check_status( $status, $pto );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		$postarr['post_status'] = $status;
	}

	$has_date     = isset( $args['date'] ) && '' !== (string) $args['date'];
	$has_date_gmt = isset( $args['date_gmt'] ) && '' !== (string) $args['date_gmt'];
	if ( $has_date && $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_date_conflict', 'Send date or date_gmt, not both.', array( 'status' => 400 ) );
	}
	if ( 'future' === $status && ! $has_date && ! $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_missing_date', 'status "future" requires date or date_gmt.', array( 'status' => 400 ) );
	}
	if ( $has_date ) {
		if ( false === strtotime( (string) $args['date'] ) ) {
			return new WP_Error( 'bt_mcp_bad_date', 'date is not a parseable date-time.', array( 'status' => 400 ) );
		}
		$postarr['post_date'] = sanitize_text_field( (string) $args['date'] );
	}
	if ( $has_date_gmt ) {
		if ( false === strtotime( (string) $args['date_gmt'] ) ) {
			return new WP_Error( 'bt_mcp_bad_date', 'date_gmt is not a parseable date-time.', array( 'status' => 400 ) );
		}
		$postarr['post_date_gmt'] = sanitize_text_field( (string) $args['date_gmt'] );
	}

	if ( isset( $args['slug'] ) && '' !== (string) $args['slug'] ) {
		$postarr['post_name'] = sanitize_title( (string) $args['slug'] );
	}
	if ( isset( $args['password'] ) ) {
		$postarr['post_password'] = wp_slash( (string) $args['password'] );
	}
	if ( isset( $args['menu_order'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'page-attributes', 'menu_order' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$postarr['menu_order'] = (int) $args['menu_order'];
	}
	if ( isset( $args['template'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'page-attributes', 'template' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$postarr['page_template'] = sanitize_text_field( (string) $args['template'] );
	}
	if ( isset( $args['parent'] ) || isset( $args['post_parent'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'page-attributes', 'parent' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$parent_id = absint( isset( $args['parent'] ) ? $args['parent'] : $args['post_parent'] );
		if ( $parent_id ) {
			$parent = get_post( $parent_id );
			if ( ! $parent || $parent->post_type !== $pto->name ) {
				return new WP_Error( 'bt_mcp_bad_parent', 'parent must be an existing item of ' . $pto->name . '.', array( 'status' => 400 ) );
			}
			if ( ! $is_new && $parent_id === (int) $post->ID ) {
				return new WP_Error( 'bt_mcp_bad_parent', 'An item cannot be its own parent.', array( 'status' => 400 ) );
			}
		}
		$postarr['post_parent'] = $parent_id;
	}
	if ( isset( $args['author'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'author', 'author' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		if ( ! current_user_can( $pto->cap->edit_others_posts ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'You cannot assign another author.', array( 'status' => 403 ) );
		}
		$author_id = absint( $args['author'] );
		if ( ! $author_id || ! get_userdata( $author_id ) ) {
			return new WP_Error( 'bt_mcp_bad_author', 'author is not an existing user ID.', array( 'status' => 400 ) );
		}
		$postarr['post_author'] = $author_id;
	}
	foreach ( array( 'comment_status', 'ping_status' ) as $field ) {
		if ( ! isset( $args[ $field ] ) ) {
			continue;
		}
		$value = sanitize_key( (string) $args[ $field ] );
		if ( ! in_array( $value, array( 'open', 'closed' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_' . $field, $field . ' must be open or closed.', array( 'status' => 400 ) );
		}
		$postarr[ $field ] = $value;
	}

	if ( ! $is_new ) {
		$resulting_title   = isset( $postarr['post_title'] ) ? $postarr['post_title'] : $post->post_title;
		$resulting_content = isset( $postarr['post_content'] ) ? $postarr['post_content'] : $post->post_content;
		if ( '' === trim( (string) $resulting_title ) && '' === trim( (string) $resulting_content ) ) {
			return new WP_Error( 'bt_mcp_empty_post', 'An update may not leave title and content both empty.', array( 'status' => 400 ) );
		}
	}

	return $postarr;
}

/**
 * Validate everything that used to be checked only after the write (A-4):
 * thumbnail/custom-fields support and the featured image itself. A refusal
 * here means nothing was created or changed.
 *
 * @param array        $args Handler arguments.
 * @param WP_Post_Type $pto  Post type object.
 * @return true|WP_Error
 */
function bt_mcp_cpt_prevalidate( $args, $pto ) {
	if ( isset( $args['featured_media'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'thumbnail', 'featured_media' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$check = bt_mcp_posts_check_thumbnail( absint( $args['featured_media'] ) );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
	}
	if ( isset( $args['meta'] ) ) {
		$ok = bt_mcp_cpt_support( $pto, 'custom-fields', 'meta' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
	}
	return true;
}

/**
 * Shape a CPT item for tool output.
 *
 * @param WP_Post $item Item.
 * @return array
 */
function bt_mcp_cpt_shape( $item ) {
	$out                   = bt_mcp_posts_shape( $item );
	$out['post_type']      = $item->post_type;
	$out['parent']         = (int) $item->post_parent;
	$out['menu_order']     = (int) $item->menu_order;
	$out['featured_media'] = (int) get_post_thumbnail_id( $item->ID );
	return $out;
}

/**
 * Load one CPT item of the resolved type.
 *
 * @param array $args Handler arguments.
 * @param object $pto  Post type object.
 * @return WP_Post|WP_Error
 */
function bt_mcp_cpt_item( $args, $pto ) {
	$item_id = 0;
	foreach ( array( 'id', 'post_id', 'item_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) ) {
			$item_id = absint( $args[ $key ] );
			break;
		}
	}
	if ( ! $item_id ) {
		return new WP_Error( 'bt_mcp_missing_id', 'Item ID (id) is required.', array( 'status' => 400 ) );
	}
	$item = get_post( $item_id );
	if ( ! $item || $item->post_type !== $pto->name ) {
		return new WP_Error( 'bt_mcp_not_found', 'Item not found in ' . $pto->name . '.', array( 'status' => 404 ) );
	}
	return $item;
}

/**
 * wp_create_cpt_item: create one item in a REST-visible custom post type.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_cpt_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_cpt_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$pto = bt_mcp_cpt_resolve( $args, 'create' );
	if ( is_wp_error( $pto ) ) {
		return $pto;
	}
	if ( ! current_user_can( $pto->cap->create_posts ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot create items of ' . $pto->name . '.', array( 'status' => 403 ) );
	}

	$postarr = bt_mcp_cpt_fields( $args, $pto, 'create' );
	if ( is_wp_error( $postarr ) ) {
		return $postarr;
	}
	$pre = bt_mcp_cpt_prevalidate( $args, $pto );
	if ( is_wp_error( $pre ) ) {
		return $pre;
	}

	$item_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $item_id ) ) {
		return $item_id;
	}
	if ( ! $item_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Item was not created.', array( 'status' => 500 ) );
	}

	// featured_media and meta were validated before the insert (A-4).
	if ( isset( $args['featured_media'] ) ) {
		$media_id = absint( $args['featured_media'] );
		if ( $media_id ) {
			set_post_thumbnail( $item_id, $media_id );
		}
	}

	$terms = bt_mcp_posts_apply_terms( $item_id, $pto->name, $args );

	$meta = array(
		'saved'   => array(),
		'ignored' => array(),
	);
	if ( isset( $args['meta'] ) ) {
		$meta = bt_mcp_posts_apply_meta( $item_id, $args['meta'] );
	}

	$saved = get_post( $item_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_create_verify_failed', 'Item created but could not be read back.', array( 'status' => 500, 'post_id' => (int) $item_id, 'partial' => true, 'created' => true ) );
	}

	$out                 = bt_mcp_cpt_shape( $saved );
	$out['content']      = $saved->post_content;
	$out['created']      = true;
	$out['saved_fields'] = bt_mcp_posts_saved_fields( $item_id );
	$out['meta_saved']   = array_keys( $meta['saved'] );
	$out['meta_ignored'] = $meta['ignored'];
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	return $out;
}

/**
 * wp_get_cpt_item: one item with its content and registered meta.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_cpt_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_cpt_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$pto = bt_mcp_cpt_resolve( $args, 'read' );
	if ( is_wp_error( $pto ) ) {
		return $pto;
	}
	$item = bt_mcp_cpt_item( $args, $pto );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	if ( ! current_user_can( 'read_post', $item->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this item.', array( 'status' => 403 ) );
	}
	$out            = bt_mcp_cpt_shape( $item );
	$out['content'] = $item->post_content;
	$out['meta']    = bt_mcp_posts_visible_meta( $item->ID );
	return $out;
}

/**
 * wp_update_cpt_item: PATCH-style update of one CPT item.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_cpt_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_cpt_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$pto = bt_mcp_cpt_resolve( $args, 'edit' );
	if ( is_wp_error( $pto ) ) {
		return $pto;
	}
	$item = bt_mcp_cpt_item( $args, $pto );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	$item_id = (int) $item->ID;
	if ( ! current_user_can( 'edit_post', $item_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this item.', array( 'status' => 403 ) );
	}

	$postarr = bt_mcp_cpt_fields( $args, $pto, 'update', $item );
	if ( is_wp_error( $postarr ) ) {
		return $postarr;
	}
	if ( empty( $postarr ) || ( 1 === count( $postarr ) && isset( $postarr['ID'] ) ) ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'Nothing to update: pass at least one field.', array( 'status' => 400 ) );
	}
	$pre = bt_mcp_cpt_prevalidate( $args, $pto );
	if ( is_wp_error( $pre ) ) {
		return $pre;
	}

	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}
	if ( ! $updated ) {
		return new WP_Error( 'bt_mcp_update_failed', 'Item was not updated.', array( 'status' => 500 ) );
	}
	bt_mcp_content_note_editor( $item_id );

	// featured_media and meta were validated before the write (A-4).
	if ( isset( $args['featured_media'] ) ) {
		$media_id = absint( $args['featured_media'] );
		if ( $media_id ) {
			set_post_thumbnail( $item_id, $media_id );
		} else {
			delete_post_thumbnail( $item_id );
		}
	}

	$terms = bt_mcp_posts_apply_terms( $item_id, $pto->name, $args );

	$meta = array(
		'saved'   => array(),
		'ignored' => array(),
	);
	if ( isset( $args['meta'] ) ) {
		$meta = bt_mcp_posts_apply_meta( $item_id, $args['meta'] );
	}

	$saved = get_post( $item_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_update_verify_failed', 'Item updated but could not be read back.', array( 'status' => 500 ) );
	}

	$out                 = bt_mcp_cpt_shape( $saved );
	$out['content']      = $saved->post_content;
	$out['updated']      = true;
	$out['saved_fields'] = bt_mcp_posts_saved_fields( $item_id );
	$out['meta_saved']   = array_keys( $meta['saved'] );
	$out['meta_ignored'] = $meta['ignored'];
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	return $out;
}

/**
 * wp_delete_cpt_item: trash one CPT item, or delete it with force.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_cpt_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_cpt_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$pto = bt_mcp_cpt_resolve( $args, 'edit' );
	if ( is_wp_error( $pto ) ) {
		return $pto;
	}
	$item = bt_mcp_cpt_item( $args, $pto );
	if ( is_wp_error( $item ) ) {
		return $item;
	}
	$item_id = (int) $item->ID;
	if ( ! current_user_can( 'delete_post', $item_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this item.', array( 'status' => 403 ) );
	}

	$previous = $item->post_status;
	$title    = get_the_title( $item );

	if ( ! empty( $args['force'] ) ) {
		$deleted = wp_delete_post( $item_id, true );
		if ( ! $deleted ) {
			return new WP_Error( 'bt_mcp_delete_failed', 'Permanent delete failed.', array( 'status' => 500 ) );
		}
		return array(
			'deleted'         => true,
			'trashed'         => false,
			'id'              => $item_id,
			'post_type'       => $pto->name,
			'title'           => $title,
			'previous_status' => $previous,
		);
	}

	// EMPTY_TRASH_DAYS=0 turns wp_trash_post into a permanent delete.
	$trashable = bt_mcp_trash_available( 'item', 'wp_delete_cpt_item' );
	if ( is_wp_error( $trashable ) ) {
		return $trashable;
	}
	if ( ! wp_trash_post( $item_id ) ) {
		return new WP_Error( 'bt_mcp_trash_failed', 'Trash failed.', array( 'status' => 500 ) );
	}
	return array(
		'deleted'         => true,
		'trashed'         => true,
		'id'              => $item_id,
		'post_type'       => $pto->name,
		'title'           => $title,
		'previous_status' => $previous,
	);
}

/**
 * wp_list_cpt_items: paginated list of one CPT.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_cpt_items( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_cpt_items' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$pto = bt_mcp_cpt_resolve( $args, 'read' );
	if ( is_wp_error( $pto ) ) {
		return $pto;
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( BT_MCP_CPT_MAX_PER_PAGE, absint( $args['per_page'] ) ) ) : 20;
	$page_num = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
	$query    = array(
		'post_type'      => $pto->name,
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
		$query['s'] = $search;
	}
	if ( ! empty( $args['status'] ) ) {
		$query['post_status'] = sanitize_key( (string) $args['status'] );
	}
	if ( ! empty( $args['author'] ) ) {
		$query['author'] = absint( $args['author'] );
	}
	if ( isset( $args['parent'] ) ) {
		$query['post_parent'] = absint( $args['parent'] );
	}
	if ( ! empty( $args['orderby'] ) ) {
		$orderby = sanitize_key( (string) $args['orderby'] );
		if ( in_array( $orderby, array( 'date', 'title', 'menu_order', 'id', 'modified', 'parent' ), true ) ) {
			$query['orderby'] = $orderby;
		}
	}
	if ( ! empty( $args['order'] ) ) {
		$query['order'] = ( 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
	}

	$result = new WP_Query( $query );
	$items  = array();
	foreach ( $result->posts as $p ) {
		if ( ! current_user_can( 'read_post', $p->ID ) ) {
			continue;
		}
		$items[] = bt_mcp_cpt_shape( $p );
	}

	return array(
		'post_type'   => $pto->name,
		'total'       => (int) $result->found_posts,
		'count'       => count( $items ),
		'total_pages' => (int) $result->max_num_pages,
		'page'        => $page_num,
		'per_page'    => $per_page,
		'items'       => $items,
	);
}
