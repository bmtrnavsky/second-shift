<?php
/**
 * BT-MCP navigation menu item handlers (5 tools): wp_create_menu_item,
 * wp_list_menu_items, wp_update_menu_item, wp_delete_menu_item,
 * wp_reorder_menu_items.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/menus/class-create-menu-item.php — the four item
 * kinds (custom link, post_type, taxonomy, post_type_archive), title optional
 * for anything that links to an object and required for a custom link, the
 * parent must be an item of the same menu, `position` 0 = append, the `target`
 * allowlist (_blank / _self), `classes` as an array, and the item read-back.
 * easy-mcp-ai/includes/tools/menus/class-update-menu-item.php — changing display
 * fields without touching the link target, and moving an item to another menu.
 * easy-mcp-ai/includes/tools/menus/class-delete-menu-item.php — refusing an id
 * that is not a nav menu item before anything is deleted, and reporting the
 * children a delete orphans.
 * easy-mcp-ai/includes/tools/menus/class-reorder-menu-items.php — the
 * items:[{id,parent}] contract, `strict` mode, membership/duplicate/self-parent/
 * cycle refusals before a single write, wp-admin ordering (menu_order is the
 * 1-based place in the whole menu, children straight after their parent), only
 * changed rows written, and the applied/failed/not_applied partial-failure
 * report.
 * easy-mcp-ai/includes/tools/menus/class-list-menu-items.php — the list shape
 * (status, order, object, classes) and pending items being part of the menu.
 *
 * Rewritten, not copied: wp_update_menu_item no longer sends a partial array to
 * wp_update_nav_menu_item(). Core fills every missing `menu-item-*` key with a
 * default, so the draft's title-only update silently turned a page link into an
 * empty custom link (`menu-item-type` defaulted to 'custom', url and object to
 * ''). The handler reads the stored item, builds the full field set, and overlays
 * the caller's changes. wp_delete_menu_item verifies the post really is a
 * nav_menu_item before wp_delete_post() — the draft would delete ANY post whose
 * id was passed, given delete_post on it. wp_reorder_menu_items accepts the
 * upstream items:[{id,parent}] plan instead of a flat id list, so nesting is
 * expressible, and it validates the whole plan (membership, duplicates, cycles)
 * before writing instead of silently skipping items the caller may not edit.
 * The draft's reorder also never checked that an id belonged to the menu it was
 * given, so it could renumber another menu's items.
 *
 * Danger: wp_delete_menu_item is irreversible (core has no trash for menu
 * items) and orphans any children. wp_reorder_menu_items and
 * wp_update_menu_item rewrite stored items, including their parent, so a bad
 * plan can flatten or mis-nest a live navigation. None of the menu tools are
 * catalog-dangerous (D-5: menus stay reachable with edit_theme_options), but
 * every write is gated twice.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus an explicit
 * current_user_can() gate 2 and per-item edit_post/delete_post checks. Helpers
 * come from class-bt-mcp-handlers-appearance.php, which this file
 * require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-appearance.php';

/**
 * Load a menu item post and refuse anything that is not a nav menu item.
 *
 * @param mixed $item_id Menu item id.
 * @return WP_Post|WP_Error
 */
function bt_mcp_appearance_item_post( $item_id ) {
	$item_id = absint( $item_id );
	if ( $item_id <= 0 ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'menu_item_id must be a positive integer.', array( 'status' => 400 ) );
	}
	$post = get_post( $item_id );
	if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'No menu item with id ' . $item_id . '. Use wp_list_menu_items for the ids of a menu.', array( 'status' => 404 ) );
	}
	return $post;
}

/**
 * The menu a stored item belongs to.
 *
 * @param int $item_id Menu item id.
 * @return int|WP_Error
 */
function bt_mcp_appearance_item_menu( $item_id ) {
	$terms = wp_get_post_terms( (int) $item_id, 'nav_menu', array( 'fields' => 'ids' ) );
	if ( is_wp_error( $terms ) || ! $terms ) {
		return new WP_Error( 'bt_mcp_not_found', 'Menu item ' . (int) $item_id . ' is not in any menu.', array( 'status' => 404 ) );
	}
	return (int) $terms[0];
}

/**
 * Convert a stored menu item into the full `menu-item-*` array core expects.
 *
 * The core nav-menu saver defaults every menu-item-* key it is not given, so
 * a partial array is not a partial update: it is a rewrite with empty values.
 *
 * @param object $item Item as returned by wp_get_nav_menu_items().
 * @return array
 */
function bt_mcp_appearance_item_args( $item ) {
	return array(
		'menu-item-db-id'       => isset( $item->db_id ) ? (int) $item->db_id : (int) $item->ID,
		'menu-item-object-id'   => (int) $item->object_id,
		'menu-item-object'      => (string) $item->object,
		'menu-item-parent-id'   => (int) $item->menu_item_parent,
		'menu-item-position'    => (int) $item->menu_order,
		'menu-item-type'        => (string) $item->type,
		'menu-item-title'       => (string) $item->title,
		'menu-item-url'         => (string) $item->url,
		'menu-item-description' => (string) $item->description,
		'menu-item-attr-title'  => (string) $item->attr_title,
		'menu-item-target'      => (string) $item->target,
		'menu-item-classes'     => is_array( $item->classes ) ? implode( ' ', array_filter( $item->classes ) ) : (string) $item->classes,
		'menu-item-xfn'         => (string) $item->xfn,
		'menu-item-status'      => '' !== (string) $item->status ? (string) $item->status : 'publish',
	);
}

/**
 * Shape one stored menu item for output.
 *
 * @param object $item Item as returned by wp_get_nav_menu_items().
 * @return array
 */
function bt_mcp_appearance_item_shape( $item ) {
	return array(
		'menu_item_id' => (int) $item->ID,
		'title'        => (string) $item->title,
		'url'          => (string) $item->url,
		'type'         => (string) $item->type,
		'object'       => (string) $item->object,
		'object_id'    => (int) $item->object_id,
		'parent'       => (int) $item->menu_item_parent,
		'order'        => (int) $item->menu_order,
		'status'       => (string) $item->status,
		'target'       => (string) $item->target,
		'classes'      => is_array( $item->classes ) ? array_values( array_filter( $item->classes ) ) : array(),
		'xfn'          => (string) $item->xfn,
		'attr_title'   => (string) $item->attr_title,
		'description'  => (string) $item->description,
	);
}

/**
 * Stored items of a menu, published and pending.
 *
 * @param int $menu_id Menu id.
 * @return object[]|WP_Error
 */
function bt_mcp_appearance_menu_items( $menu_id ) {
	$items = wp_get_nav_menu_items( (int) $menu_id, array( 'post_status' => array( 'publish', 'draft' ) ) );
	if ( false === $items || ! is_array( $items ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'Menu ' . (int) $menu_id . ' has no readable items, or does not exist.', array( 'status' => 404 ) );
	}
	return $items;
}

/**
 * Build the `menu-item-*` array for a new item from tool arguments.
 *
 * @param array $args    Tool arguments.
 * @param int   $menu_id Target menu.
 * @return array|WP_Error
 */
function bt_mcp_appearance_new_item_args( $args, $menu_id ) {
	$has_url  = isset( $args['url'] ) && '' !== $args['url'];
	$has_obj  = isset( $args['object_id'] ) && '' !== $args['object_id'];
	$has_term = isset( $args['term_id'] ) && '' !== $args['term_id'];

	$kind_count = (int) $has_url + (int) $has_obj + (int) $has_term;
	if ( 0 === $kind_count ) {
		return new WP_Error( 'bt_mcp_missing_args', 'One of url (custom link), object_id (a post, page or post type entry) or term_id with taxonomy (a category/tag entry) is required.', array( 'status' => 400 ) );
	}
	if ( $kind_count > 1 ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'Send only one of url, object_id or term_id: they describe different kinds of menu item.', array( 'status' => 400 ) );
	}

	$title   = isset( $args['title'] ) ? sanitize_text_field( (string) $args['title'] ) : '';
	$status  = isset( $args['status'] ) && 'draft' === $args['status'] ? 'draft' : 'publish';
	$classes = bt_mcp_appearance_item_classes( $args );
	if ( is_wp_error( $classes ) ) {
		return $classes;
	}

	$data = array(
		'menu-item-title'       => $title,
		'menu-item-status'      => $status,
		'menu-item-position'    => 0,
		'menu-item-parent-id'   => 0,
		'menu-item-target'      => '',
		'menu-item-classes'     => $classes,
		'menu-item-xfn'         => isset( $args['xfn'] ) ? sanitize_text_field( (string) $args['xfn'] ) : '',
		'menu-item-description' => isset( $args['description'] ) ? sanitize_text_field( (string) $args['description'] ) : '',
		'menu-item-attr-title'  => isset( $args['attr_title'] ) ? sanitize_text_field( (string) $args['attr_title'] ) : '',
	);

	if ( $has_url ) {
		if ( '' === $title ) {
			return new WP_Error( 'bt_mcp_missing_args', 'title is required for a custom link (url).', array( 'status' => 400 ) );
		}
		$url = esc_url_raw( (string) $args['url'] );
		if ( '' === $url ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'url is not a usable URL after sanitising: ' . (string) $args['url'], array( 'status' => 400 ) );
		}
		$data['menu-item-type'] = 'custom';
		$data['menu-item-url']  = $url;
	} elseif ( $has_obj ) {
		$object_id = absint( $args['object_id'] );
		$post      = get_post( $object_id );
		if ( ! $post || in_array( $post->post_type, array( 'nav_menu_item', 'revision' ), true ) ) {
			return new WP_Error( 'bt_mcp_not_found', 'object_id ' . $object_id . ' is not a post, page or custom post type entry that can be linked.', array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'read_post', $object_id ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the object you asked to link (' . $object_id . ').', array( 'status' => 403 ) );
		}
		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type || empty( $post_type->show_in_nav_menus ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'Post type "' . $post->post_type . '" is not available for navigation menus (show_in_nav_menus is off).', array( 'status' => 400 ) );
		}
		$data['menu-item-type']      = 'post_type';
		$data['menu-item-object']    = $post->post_type;
		$data['menu-item-object-id'] = $object_id;
		if ( '' === $title ) {
			$data['menu-item-title'] = get_the_title( $object_id );
		}
	} else {
		$taxonomy = isset( $args['taxonomy'] ) ? sanitize_key( (string) $args['taxonomy'] ) : '';
		if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'term_id needs a registered taxonomy name in "taxonomy".', array( 'status' => 400 ) );
		}
		$term = get_term( absint( $args['term_id'] ), $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'bt_mcp_not_found', 'No term ' . absint( $args['term_id'] ) . ' in taxonomy "' . $taxonomy . '".', array( 'status' => 404 ) );
		}
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || empty( $tax->show_in_nav_menus ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'Taxonomy "' . $taxonomy . '" is not available for navigation menus.', array( 'status' => 400 ) );
		}
		$data['menu-item-type']      = 'taxonomy';
		$data['menu-item-object']    = $taxonomy;
		$data['menu-item-object-id'] = (int) $term->term_id;
		if ( '' === $title ) {
			$data['menu-item-title'] = (string) $term->name;
		}
	}

	$parent = bt_mcp_appearance_item_parent( $args, $menu_id );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}
	$data['menu-item-parent-id'] = $parent;

	$target = isset( $args['target'] ) ? (string) $args['target'] : '';
	if ( ! in_array( $target, array( '', '_blank', '_self' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'target must be "_blank" (new tab), "_self" or omitted.', array( 'status' => 400 ) );
	}
	$data['menu-item-target'] = '_blank' === $target ? '_blank' : '';

	$position = 0;
	if ( isset( $args['position'] ) && '' !== $args['position'] ) {
		if ( ! is_numeric( $args['position'] ) || (int) $args['position'] < 0 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'position must be 0 or a positive integer (0 or omitted appends the item).', array( 'status' => 400 ) );
		}
		$position = (int) $args['position'];
	}
	if ( $position > 0 ) {
		$data['menu-item-position'] = $position;
	}

	return $data;
}

/**
 * Validate a parent id argument against the target menu.
 *
 * @param array $args    Tool arguments.
 * @param int   $menu_id Target menu.
 * @return int|WP_Error
 */
function bt_mcp_appearance_item_parent( $args, $menu_id ) {
	$raw = null;
	foreach ( array( 'parent_id', 'parent' ) as $name ) {
		if ( isset( $args[ $name ] ) && '' !== $args[ $name ] ) {
			$raw = absint( $args[ $name ] );
			break;
		}
	}
	if ( null === $raw || 0 === $raw ) {
		return 0;
	}
	$post = get_post( $raw );
	if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'parent_id ' . $raw . ' is not a menu item.', array( 'status' => 404 ) );
	}
	$parent_menu = bt_mcp_appearance_item_menu( $raw );
	if ( is_wp_error( $parent_menu ) || (int) $parent_menu !== (int) $menu_id ) {
		return new WP_Error( 'bt_mcp_cross_menu_parent', 'parent_id ' . $raw . ' is an item of another menu. A parent must be an item of menu ' . (int) $menu_id . '.', array( 'status' => 400 ) );
	}
	return $raw;
}

/**
 * Validate a classes argument into a space-separated class string.
 *
 * @param array $args Tool arguments.
 * @return string|WP_Error
 */
function bt_mcp_appearance_item_classes( $args ) {
	if ( ! isset( $args['classes'] ) ) {
		return '';
	}
	$raw = $args['classes'];
	if ( is_string( $raw ) ) {
		$raw = preg_split( '/\s+/', trim( $raw ) );
	}
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'classes must be an array of CSS class names (or a space-separated string).', array( 'status' => 400 ) );
	}
	if ( count( $raw ) > 20 ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'classes lists ' . count( $raw ) . ' names; at most 20 are accepted.', array( 'status' => 400 ) );
	}
	$clean = array();
	foreach ( $raw as $class ) {
		if ( ! is_string( $class ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'classes must contain strings.', array( 'status' => 400 ) );
		}
		$class = sanitize_html_class( $class );
		if ( '' !== $class ) {
			$clean[] = $class;
		}
	}
	return implode( ' ', array_unique( $clean ) );
}

/**
 * Create a navigation menu.
 *
 * Args: name (required), slug, description.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_menu_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_menu_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$allowed = array( 'menu_id', 'id', 'title', 'url', 'object_id', 'term_id', 'taxonomy', 'parent_id', 'parent', 'position', 'target', 'classes', 'xfn', 'attr_title', 'description', 'status' );
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, $allowed, 'wp_create_menu_item' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$menu_id = bt_mcp_appearance_menu_id( $args );
	if ( is_wp_error( $menu_id ) ) {
		return $menu_id;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot manage menus.', array( 'status' => 403 ) );
	}
	$menu = bt_mcp_appearance_menu( $menu_id );
	if ( is_wp_error( $menu ) ) {
		return $menu;
	}

	$data = bt_mcp_appearance_new_item_args( $args, $menu_id );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$item_id = wp_update_nav_menu_item( $menu_id, 0, $data );
	if ( is_wp_error( $item_id ) ) {
		return new WP_Error( 'bt_mcp_menu_item_create_failed', wp_strip_all_tags( (string) $item_id->get_error_message() ), array( 'status' => 400 ) );
	}
	if ( ! $item_id ) {
		return new WP_Error( 'bt_mcp_menu_item_create_failed', 'WordPress did not create the menu item.', array( 'status' => 500 ) );
	}

	$items = bt_mcp_appearance_menu_items( $menu_id );
	if ( is_wp_error( $items ) ) {
		return $items;
	}
	foreach ( $items as $item ) {
		if ( (int) $item->ID === (int) $item_id ) {
			return bt_mcp_appearance_item_shape( $item );
		}
	}

	return array(
		'menu_item_id' => (int) $item_id,
		'menu_id'      => $menu_id,
		'warning'      => 'The item was created but could not be read back from the menu.',
	);
}

/**
 * Items of one menu, in display order.
 *
 * Args: menu_id (or id).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_menu_items( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_menu_items' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_id', 'id' ), 'wp_list_menu_items' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$menu_id = bt_mcp_appearance_menu_id( $args );
	if ( is_wp_error( $menu_id ) ) {
		return $menu_id;
	}
	$menu = bt_mcp_appearance_menu( $menu_id );
	if ( is_wp_error( $menu ) ) {
		return $menu;
	}
	$items = bt_mcp_appearance_menu_items( $menu_id );
	if ( is_wp_error( $items ) ) {
		return array(
			'menu_id' => $menu_id,
			'name'    => (string) $menu->name,
			'count'   => 0,
			'items'   => array(),
		);
	}

	$out = array();
	foreach ( $items as $item ) {
		$out[] = bt_mcp_appearance_item_shape( $item );
	}
	return array(
		'menu_id' => $menu_id,
		'name'    => (string) $menu->name,
		'count'   => count( $out ),
		'items'   => $out,
	);
}

/**
 * Change an item's display fields, nesting, position, or menu.
 *
 * Args: menu_item_id plus any of title, url, parent_id, position, target,
 * classes, xfn, attr_title, description, status, menu_id (move).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_menu_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_menu_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$allowed = array( 'menu_item_id', 'title', 'url', 'parent_id', 'parent', 'position', 'target', 'classes', 'xfn', 'attr_title', 'description', 'status', 'menu_id' );
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, $allowed, 'wp_update_menu_item' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( empty( $args['menu_item_id'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'menu_item_id is required (from wp_list_menu_items).', array( 'status' => 400 ) );
	}

	$item_id = absint( $args['menu_item_id'] );
	$post    = bt_mcp_appearance_item_post( $item_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'edit_post', $item_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this menu item.', array( 'status' => 403 ) );
	}

	$current_menu = bt_mcp_appearance_item_menu( $item_id );
	if ( is_wp_error( $current_menu ) ) {
		return $current_menu;
	}

	$target_menu = $current_menu;
	if ( isset( $args['menu_id'] ) && '' !== $args['menu_id'] ) {
		$target_menu = absint( $args['menu_id'] );
		$exists      = bt_mcp_appearance_menu( $target_menu );
		if ( is_wp_error( $exists ) ) {
			return $exists;
		}
	}

	$items = bt_mcp_appearance_menu_items( $current_menu );
	if ( is_wp_error( $items ) ) {
		return $items;
	}
	$stored = null;
	foreach ( $items as $item ) {
		if ( (int) $item->ID === $item_id ) {
			$stored = $item;
			break;
		}
	}
	if ( ! $stored ) {
		return new WP_Error( 'bt_mcp_not_found', 'Menu item ' . $item_id . ' is not in menu ' . $current_menu . '.', array( 'status' => 404 ) );
	}

	// Start from the FULL stored field set, then overlay what the caller sent:
	// wp_update_nav_menu_item() defaults every missing key, so a partial array
	// would wipe the link target.
	$data = bt_mcp_appearance_item_args( $stored );

	foreach ( array( 'title' => 'menu-item-title', 'xfn' => 'menu-item-xfn', 'description' => 'menu-item-description', 'attr_title' => 'menu-item-attr-title' ) as $arg => $key ) {
		if ( array_key_exists( $arg, $args ) ) {
			if ( ! is_string( $args[ $arg ] ) ) {
				return new WP_Error( 'bt_mcp_invalid_arg', $arg . ' must be a string.', array( 'status' => 400 ) );
			}
			$data[ $key ] = sanitize_text_field( $args[ $arg ] );
		}
	}
	if ( array_key_exists( 'url', $args ) ) {
		if ( 'custom' !== $data['menu-item-type'] ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'url only applies to a custom link; this item links to "' . $data['menu-item-object'] . '" (' . $data['menu-item-type'] . '). Create a custom link instead of repointing this one.', array( 'status' => 400 ) );
		}
		$url = esc_url_raw( (string) $args['url'] );
		if ( '' === $url ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'url is not a usable URL after sanitising.', array( 'status' => 400 ) );
		}
		$data['menu-item-url'] = $url;
	}
	if ( array_key_exists( 'status', $args ) ) {
		$data['menu-item-status'] = 'draft' === $args['status'] ? 'draft' : 'publish';
	}
	if ( array_key_exists( 'target', $args ) ) {
		$target = (string) $args['target'];
		if ( ! in_array( $target, array( '', '_blank', '_self' ), true ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'target must be "_blank", "_self" or omitted.', array( 'status' => 400 ) );
		}
		$data['menu-item-target'] = '_blank' === $target ? '_blank' : '';
	}
	if ( array_key_exists( 'classes', $args ) ) {
		$classes = bt_mcp_appearance_item_classes( $args );
		if ( is_wp_error( $classes ) ) {
			return $classes;
		}
		$data['menu-item-classes'] = $classes;
	}
	if ( array_key_exists( 'parent_id', $args ) || array_key_exists( 'parent', $args ) ) {
		$parent = bt_mcp_appearance_item_parent( $args, $target_menu );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		if ( $parent === $item_id ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'A menu item cannot be its own parent.', array( 'status' => 400 ) );
		}
		$data['menu-item-parent-id'] = $parent;
	}
	if ( array_key_exists( 'position', $args ) ) {
		if ( ! is_numeric( $args['position'] ) || (int) $args['position'] < 0 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'position must be 0 or a positive integer.', array( 'status' => 400 ) );
		}
		$data['menu-item-position'] = (int) $args['position'];
	}

	$result = wp_update_nav_menu_item( $current_menu, $item_id, $data );
	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'bt_mcp_menu_item_update_failed', wp_strip_all_tags( (string) $result->get_error_message() ), array( 'status' => 400 ) );
	}

	$moved = false;
	if ( $target_menu !== $current_menu ) {
		$assigned = wp_set_object_terms( $item_id, array( $target_menu ), 'nav_menu' );
		if ( is_wp_error( $assigned ) ) {
			return new WP_Error( 'bt_mcp_move_failed', 'The item was updated but could not be moved to menu ' . $target_menu . ': ' . wp_strip_all_tags( (string) $assigned->get_error_message() ), array( 'status' => 500 ) );
		}
		$after_menu = bt_mcp_appearance_item_menu( $item_id );
		if ( is_wp_error( $after_menu ) || (int) $after_menu !== $target_menu ) {
			return new WP_Error( 'bt_mcp_move_failed', 'WordPress did not move the item to menu ' . $target_menu . '.', array( 'status' => 500 ) );
		}
		$moved = true;
	}

	$items = bt_mcp_appearance_menu_items( $target_menu );
	if ( is_wp_error( $items ) ) {
		return $items;
	}
	foreach ( $items as $item ) {
		if ( (int) $item->ID === $item_id ) {
			$shaped          = bt_mcp_appearance_item_shape( $item );
			$shaped['moved'] = $moved;
			return $shaped;
		}
	}

	return array(
		'menu_item_id' => $item_id,
		'menu_id'      => $target_menu,
		'moved'        => $moved,
		'warning'      => 'The item was saved but could not be read back.',
	);
}

/**
 * Delete one menu item.
 *
 * Args: menu_item_id.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_menu_item( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_menu_item' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_item_id' ), 'wp_delete_menu_item' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( empty( $args['menu_item_id'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'menu_item_id is required.', array( 'status' => 400 ) );
	}

	$item_id = absint( $args['menu_item_id'] );
	$post    = bt_mcp_appearance_item_post( $item_id );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'delete_post', $item_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this menu item.', array( 'status' => 403 ) );
	}

	$menu_id = bt_mcp_appearance_item_menu( $item_id );
	if ( is_wp_error( $menu_id ) ) {
		return $menu_id;
	}

	$children = array();
	$title    = (string) get_the_title( $item_id );
	$items    = bt_mcp_appearance_menu_items( $menu_id );
	if ( ! is_wp_error( $items ) ) {
		foreach ( $items as $item ) {
			if ( (int) $item->menu_item_parent === $item_id ) {
				$children[] = (int) $item->ID;
			}
		}
	}

	if ( ! wp_delete_post( $item_id, true ) ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'WordPress did not delete menu item ' . $item_id . '.', array( 'status' => 500 ) );
	}

	$out = array(
		'deleted'      => true,
		'menu_item_id' => $item_id,
		'menu_id'      => $menu_id,
		'title'        => $title,
	);
	if ( $children ) {
		$out['orphaned_children'] = $children;
		$out['warning']           = 'These child items are still in the menu and now point at a deleted parent; re-parent them with wp_update_menu_item.';
	}
	return $out;
}

