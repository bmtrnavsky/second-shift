<?php
/**
 * BT-MCP navigation menu handlers (5 tools): wp_create_menu, wp_get_menu,
 * wp_update_menu, wp_delete_menu, wp_list_menus. The five menu ITEM tools are
 * in class-bt-mcp-handlers-appearance-menu-items.php (PORT-PLAN section 3 split:
 * one file per ~800 lines).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/menus/class-create-menu.php — name plus optional
 * slug and description, and the core `menu_exists` error when the name is taken.
 * easy-mcp-ai/includes/tools/menus/trait-menu-slug.php — sanitize_title() on the
 * requested slug, refusing a slug WordPress would store as empty, and refusing a
 * slug another menu already uses (with the other menu's name and id).
 * easy-mcp-ai/includes/tools/menus/class-get-menu.php — the single-menu output
 * shape (id, name, slug, description) instead of the draft's count field.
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
 * easy-mcp-ai/includes/tools/menus/class-list-menu-items.php and
 * class-list-menus.php — the list shapes (status, order, object, classes).
 *
 * Rewritten, not copied: `menu_id` is the argument name on every menu tool, with
 * `id` accepted as an alias (the draft used `id` on three of them and `menu_id`
 * on the rest) and a conflict refused. wp_update_menu_item no longer sends a
 * partial array to wp_update_nav_menu_item(): core fills every missing
 * `menu-item-*` key with a default, so the draft's title-only update silently
 * turned a page link into an empty custom link (`menu-item-type` defaulted to
 * 'custom', url and object to ''). The handler now reads the stored item, builds
 * the full field set, and overlays the caller's changes. wp_delete_menu_item
 * verifies the post really is a nav_menu_item before wp_delete_post() — the
 * draft would delete ANY post whose id was passed, given delete_post on it.
 * wp_reorder_menu_items accepts the upstream items:[{id,parent}] plan instead of
 * a flat id list, so nesting is expressible, and it validates the whole plan
 * (membership, duplicates, cycles) before writing instead of silently skipping
 * items the caller may not edit. Slugs are validated against the nav_menu
 * taxonomy instead of being passed through sanitize_key(), which dropped dots
 * and uppercase from real slugs.
 *
 * Danger: wp_delete_menu destroys the menu term and every item in it (core
 * deletes the nav_menu_item posts) and empties any theme location that used it;
 * wp_delete_menu_item is irreversible (no trash for menu items).
 * wp_reorder_menu_items and wp_update_menu_item rewrite stored items and can
 * orphan children if a parent is deleted. None of the menu tools are
 * catalog-dangerous (D-5: menus stay reachable with edit_theme_options), but
 * every write is still gated twice.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus an explicit
 * gate 2 and per-item edit_post/delete_post checks. Helpers come from
 * class-bt-mcp-handlers-appearance.php, which this file require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-appearance.php';

/**
 * Validate a requested menu slug the way the Menus screen does.
 *
 * @param mixed $raw     Requested slug.
 * @param int   $menu_id Menu id (0 when creating).
 * @return string|WP_Error
 */
function bt_mcp_appearance_menu_slug( $raw, $menu_id ) {
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'slug must be a string.', array( 'status' => 400 ) );
	}
	$slug = sanitize_title( $raw );
	if ( '' === $slug ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'The slug "' . $raw . '" has no letters or digits WordPress can keep.', array( 'status' => 400 ) );
	}
	if ( strlen( $slug ) > 200 ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'The slug is longer than 200 characters.', array( 'status' => 400 ) );
	}
	$taken = get_term_by( 'slug', $slug, 'nav_menu' );
	if ( is_object( $taken ) && ! is_wp_error( $taken ) && (int) $taken->term_id !== (int) $menu_id ) {
		return new WP_Error( 'bt_mcp_slug_taken', 'The slug "' . $slug . '" is already used by the menu "' . $taken->name . '" (id ' . (int) $taken->term_id . '). Choose another slug.', array( 'status' => 409 ) );
	}
	return $slug;
}

function bt_mcp_handle_wp_create_menu( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_menu' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'name', 'slug', 'description' ), 'wp_create_menu' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( empty( $args['name'] ) || ! is_string( $args['name'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'name is required.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot manage menus.', array( 'status' => 403 ) );
	}

	$name = sanitize_text_field( $args['name'] );
	if ( '' === $name ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'name is empty after sanitising.', array( 'status' => 400 ) );
	}

	$slug = null;
	if ( isset( $args['slug'] ) && '' !== $args['slug'] ) {
		$slug = bt_mcp_appearance_menu_slug( $args['slug'], 0 );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
	}

	$menu_id = wp_create_nav_menu( $name );
	if ( is_wp_error( $menu_id ) ) {
		$message = wp_strip_all_tags( (string) $menu_id->get_error_message() );
		$status  = 'menu_exists' === $menu_id->get_error_code() ? 409 : 400;
		return new WP_Error( 'bt_mcp_menu_create_failed', $message, array( 'status' => $status ) );
	}

	if ( null !== $slug || isset( $args['description'] ) ) {
		$update = array( 'menu-name' => $name );
		if ( null !== $slug ) {
			$update['slug'] = $slug;
		}
		if ( isset( $args['description'] ) ) {
			$update['description'] = sanitize_text_field( (string) $args['description'] );
		}
		$updated = wp_update_nav_menu_object( (int) $menu_id, $update );
		if ( is_wp_error( $updated ) ) {
			return new WP_Error( 'bt_mcp_menu_update_failed', wp_strip_all_tags( (string) $updated->get_error_message() ) . ' The menu was created, so it may need deleting.', array( 'status' => 500 ) );
		}
	}

	$menu = wp_get_nav_menu_object( (int) $menu_id );
	if ( ! $menu ) {
		return new WP_Error( 'bt_mcp_menu_create_failed', 'The menu was created (' . (int) $menu_id . ') but could not be read back.', array( 'status' => 500 ) );
	}

	return array(
		'id'          => (int) $menu->term_id,
		'menu_id'     => (int) $menu->term_id,
		'name'        => (string) $menu->name,
		'slug'        => (string) $menu->slug,
		'description' => (string) $menu->description,
		'count'       => (int) $menu->count,
	);
}

/**
 * One navigation menu.
 *
 * Args: menu_id (or id).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_menu( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_menu' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_id', 'id' ), 'wp_get_menu' );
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

	return array(
		'id'          => (int) $menu->term_id,
		'menu_id'     => (int) $menu->term_id,
		'name'        => (string) $menu->name,
		'slug'        => (string) $menu->slug,
		'description' => (string) $menu->description,
		'count'       => (int) $menu->count,
		'status'      => (int) $menu->count > 0 ? 'populated' : 'empty',
	);
}

/**
 * Rename a menu, change its slug, or change its description.
 *
 * Args: menu_id (or id) plus at least one of name, slug, description.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_menu( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_menu' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_id', 'id', 'name', 'slug', 'description' ), 'wp_update_menu' );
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

	$update = array();
	if ( array_key_exists( 'name', $args ) ) {
		if ( ! is_string( $args['name'] ) || '' === sanitize_text_field( $args['name'] ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'name must be a non-empty string (send the new display name).', array( 'status' => 400 ) );
		}
		$update['menu-name'] = sanitize_text_field( $args['name'] );
	}
	if ( array_key_exists( 'slug', $args ) ) {
		$slug = bt_mcp_appearance_menu_slug( $args['slug'], $menu_id );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		$update['slug'] = $slug;
	}
	if ( array_key_exists( 'description', $args ) ) {
		$update['description'] = sanitize_text_field( (string) $args['description'] );
	}
	if ( ! $update ) {
		return new WP_Error( 'bt_mcp_missing_args', 'Nothing to update: pass name, slug and/or description.', array( 'status' => 400 ) );
	}

	$result = wp_update_nav_menu_object( $menu_id, $update );
	if ( is_wp_error( $result ) ) {
		$status = 'menu_exists' === $result->get_error_code() ? 409 : 400;
		return new WP_Error( 'bt_mcp_menu_update_failed', wp_strip_all_tags( (string) $result->get_error_message() ), array( 'status' => $status ) );
	}

	$after = wp_get_nav_menu_object( $menu_id );
	return array(
		'id'          => $menu_id,
		'menu_id'     => $menu_id,
		'name'        => $after ? (string) $after->name : '',
		'slug'        => $after ? (string) $after->slug : '',
		'description' => $after ? (string) $after->description : '',
		'changed'     => true,
	);
}

/**
 * Delete a navigation menu and every item in it.
 *
 * Args: menu_id (or id).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_menu( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_menu' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_id', 'id' ), 'wp_delete_menu' );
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

	$name     = (string) $menu->name;
	$count    = (int) $menu->count;
	$located  = array();
	foreach ( (array) get_nav_menu_locations() as $location => $assigned ) {
		if ( (int) $assigned === $menu_id ) {
			$located[] = (string) $location;
		}
	}

	$deleted = wp_delete_nav_menu( $menu_id );
	if ( ! $deleted || is_wp_error( $deleted ) ) {
		$why = is_wp_error( $deleted ) ? wp_strip_all_tags( (string) $deleted->get_error_message() ) : 'WordPress refused the delete.';
		return new WP_Error( 'bt_mcp_delete_failed', 'Menu "' . $name . '" was not deleted. ' . $why, array( 'status' => 500 ) );
	}

	$out = array(
		'deleted'    => true,
		'menu_id'    => $menu_id,
		'name'       => $name,
		'items_deleted' => $count,
	);
	if ( $located ) {
		$out['emptied_locations'] = $located;
		$out['warning']           = 'This menu was assigned to ' . implode( ', ', $located ) . '; those theme locations are now empty.';
	}
	return $out;
}

/**
 * All navigation menus with their theme locations.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_menus( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_menus' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_list_menus' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$items = array();
	foreach ( (array) wp_get_nav_menus() as $menu ) {
		$items[] = array(
			'menu_id'     => (int) $menu->term_id,
			'name'        => (string) $menu->name,
			'slug'        => (string) $menu->slug,
			'description' => (string) $menu->description,
			'count'       => (int) $menu->count,
		);
	}

	$out = array(
		'count' => count( $items ),
		'menus' => $items,
	);

	$locations = (array) get_nav_menu_locations();
	if ( $locations ) {
		$out['locations'] = array_map( 'absint', $locations );
	}
	$registered = function_exists( 'get_registered_nav_menus' ) ? (array) get_registered_nav_menus() : array();
	if ( $registered ) {
		$out['location_names'] = array_map( 'wp_strip_all_tags', $registered );
	}
	return $out;
}

/**
 * Add an item to a menu.
 *
 * Args: menu_id, title (required for a custom link), url | object_id |
 * term_id+taxonomy, parent_id, position, target, classes, xfn, attr_title,
 * description, status.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
