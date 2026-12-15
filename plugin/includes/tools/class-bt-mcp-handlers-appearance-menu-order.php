<?php
/**
 * BT-MCP menu ordering handler (1 tool): wp_reorder_menu_items.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/menus/class-reorder-menu-items.php — the
 * items:[{id,parent}] contract, `strict` mode, membership/duplicate/self-parent/
 * cycle refusals before a single write, wp-admin ordering (menu_order is the
 * 1-based place in the whole menu, children straight after their parent), only
 * changed rows written, and the applied/failed/not_applied partial-failure
 * report.
 * easy-mcp-ai/includes/tools/menus/trait-menu-item-refusal.php — the "Refused,
 * nothing was changed" framing and the id list shortened with "(+N more)".
 *
 * Rewritten, not copied: the draft took a flat `order` array of ids, wrote
 * menu_order with wp_update_post() without checking the result, never checked
 * that an id belonged to the menu it was given (so it could renumber another
 * menu), could not express nesting at all, and silently skipped items the caller
 * may not edit — a partial reorder with a success response. This port validates
 * the whole plan first (every id in this menu, no duplicates, parents in this
 * menu, no self-parent, no cycle), refuses before the first write, and reports
 * exactly which items were applied if a later save fails. `order` is refused by
 * name so no caller believes a flat list still works.
 *
 * Danger: reordering rewrites the parent and position of every changed item, so
 * a wrong plan can flatten a nested menu or bury a link. It is not
 * catalog-dangerous (D-5), but it is gated twice and per item.
 *
 * Gate 1 runs in the dispatcher (BT_MCP_Capabilities::check_call()); gate 2 is
 * edit_theme_options plus edit_post per changed item, before any write. Helpers
 * come from class-bt-mcp-handlers-appearance.php and
 * -appearance-menu-items.php, which this file require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-appearance.php';
require_once __DIR__ . '/class-bt-mcp-handlers-appearance-menu-items.php';

/**
 * Build the whole-menu ordering plan and reject a bad one before writing.
 *
 * @param int   $menu_id Menu id.
 * @param array $entries items: [{id, parent}].
 * @param bool  $strict  Require every item of the menu to be listed.
 * @return array|WP_Error Array with `rows` (changed rows) and `plan`.
 */
function bt_mcp_appearance_reorder_plan( $menu_id, $entries, $strict ) {
	$items = bt_mcp_appearance_menu_items( $menu_id );
	if ( is_wp_error( $items ) ) {
		return $items;
	}

	$current = array();
	foreach ( $items as $item ) {
		$current[ (int) $item->ID ] = array(
			'parent' => (int) $item->menu_item_parent,
			'order'  => (int) $item->menu_order,
			'item'   => $item,
		);
	}

	if ( count( $entries ) > BT_MCP_APPEARANCE_MAX_MENU_ITEMS ) {
		return new WP_Error( 'bt_mcp_too_many_items', 'items lists ' . count( $entries ) . ' rows; the limit is ' . BT_MCP_APPEARANCE_MAX_MENU_ITEMS . '.', array( 'status' => 413 ) );
	}

	$listed = array();
	foreach ( array_values( $entries ) as $index => $entry ) {
		if ( ! is_array( $entry ) || ! array_key_exists( 'id', $entry ) || ! array_key_exists( 'parent', $entry ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'items[' . $index . '] must be an object with both "id" and "parent" (0 for top level).', array( 'status' => 400 ) );
		}
		$id = absint( $entry['id'] );
		if ( $id <= 0 ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'items[' . $index . '].id must be a positive menu item id.', array( 'status' => 400 ) );
		}
		if ( array_key_exists( $id, $listed ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'items lists id ' . $id . ' more than once. List each item exactly once.', array( 'status' => 400 ) );
		}
		$listed[ $id ] = absint( $entry['parent'] );
	}

	if ( ! $listed ) {
		return new WP_Error( 'bt_mcp_missing_args', 'items must be a non-empty array of {id, parent}.', array( 'status' => 400 ) );
	}

	$foreign = array_values( array_diff( array_keys( $listed ), array_keys( $current ) ) );
	if ( $foreign ) {
		return new WP_Error( 'bt_mcp_foreign_items', 'These ids are not items of menu ' . $menu_id . ': ' . implode( ', ', $foreign ) . '. Use the menu_item_id values from wp_list_menu_items for this menu.', array( 'status' => 400 ) );
	}

	$missing = array_values( array_diff( array_keys( $current ), array_keys( $listed ) ) );
	if ( $missing && $strict ) {
		return new WP_Error( 'bt_mcp_incomplete_plan', count( $missing ) . ' item(s) of menu ' . $menu_id . ' are not listed: ' . implode( ', ', $missing ) . '. List every item, or pass strict:false to move only the listed ones.', array( 'status' => 400 ) );
	}
	foreach ( $missing as $id ) {
		// Unlisted items keep their parent and follow the listed siblings.
		$listed[ $id ] = $current[ $id ]['parent'];
	}

	foreach ( $listed as $id => $parent ) {
		if ( $parent === $id ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'Item ' . $id . ' cannot be its own parent.', array( 'status' => 400 ) );
		}
		if ( 0 !== $parent && ! array_key_exists( $parent, $listed ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'Item ' . $id . ' has parent ' . $parent . ', which is not an item of this menu. Use 0 for top level.', array( 'status' => 400 ) );
		}
	}

	// Cycle check: walk each parent chain; a repeated id is a loop.
	foreach ( array_keys( $listed ) as $start ) {
		$seen    = array();
		$current_id = $start;
		while ( 0 !== $current_id ) {
			if ( isset( $seen[ $current_id ] ) ) {
				return new WP_Error( 'bt_mcp_cycle', 'The plan nests item ' . $current_id . ' under its own descendant. Nothing was changed.', array( 'status' => 400 ) );
			}
			$seen[ $current_id ] = true;
			$current_id          = $listed[ $current_id ];
		}
	}

	$children = array();
	foreach ( $listed as $id => $parent ) {
		$children[ $parent ][] = $id;
	}

	$plan = array();
	$walk = function ( $parent ) use ( &$walk, &$plan, $children ) {
		if ( empty( $children[ $parent ] ) ) {
			return;
		}
		foreach ( $children[ $parent ] as $id ) {
			$plan[] = array(
				'id'         => $id,
				'parent'     => $parent,
				'menu_order' => count( $plan ) + 1,
			);
			$walk( $id );
		}
	};
	$walk( 0 );

	if ( count( $plan ) !== count( $listed ) ) {
		return new WP_Error( 'bt_mcp_cycle', 'The plan does not reach every listed item (a cycle is hiding part of the tree). Nothing was changed.', array( 'status' => 400 ) );
	}

	$rows = array();
	foreach ( $plan as $row ) {
		$before = $current[ $row['id'] ];
		if ( $before['parent'] !== $row['parent'] || $before['order'] !== $row['menu_order'] ) {
			$row['item'] = $before['item'];
			$rows[]      = $row;
		}
	}

	return array(
		'rows'    => $rows,
		'plan'    => $plan,
		'current' => $current,
	);
}

/**
 * Reorder a menu and set its nesting in one call.
 *
 * Args: menu_id, items ([{id, parent}]), strict (default true).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_reorder_menu_items( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_reorder_menu_items' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'menu_id', 'id', 'items', 'strict', 'order' ), 'wp_reorder_menu_items' );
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

	if ( array_key_exists( 'order', $args ) ) {
		return new WP_Error(
			'bt_mcp_unsupported_arg',
			'The flat "order" list is not supported: use "items": [{"id": 12, "parent": 0}, ...] so nesting is expressed too (parent 0 = top level). Nothing was changed.',
			array( 'status' => 400 )
		);
	}
	if ( empty( $args['items'] ) || ! is_array( $args['items'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'items is required: an array of {id, parent} objects in the order you want them, parent 0 for top level.', array( 'status' => 400 ) );
	}

	$strict = bt_mcp_appearance_flag( $args, 'strict', true );
	$plan   = bt_mcp_appearance_reorder_plan( $menu_id, $args['items'], $strict );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}

	// Check every row before the first write.
	foreach ( $plan['rows'] as $row ) {
		if ( ! current_user_can( 'edit_post', (int) $row['id'] ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit menu item ' . (int) $row['id'] . '. Nothing was changed.', array( 'status' => 403 ) );
		}
	}

	$applied = array();
	$failed  = null;
	foreach ( $plan['rows'] as $row ) {
		$data                        = bt_mcp_appearance_item_args( $row['item'] );
		$data['menu-item-parent-id'] = (int) $row['parent'];
		$data['menu-item-position']  = (int) $row['menu_order'];

		$saved = wp_update_nav_menu_item( $menu_id, (int) $row['id'], $data );
		if ( is_wp_error( $saved ) || ! $saved ) {
			$failed = array(
				'id'    => (int) $row['id'],
				'error' => is_wp_error( $saved ) ? wp_strip_all_tags( (string) $saved->get_error_message() ) : 'WordPress refused the save.',
			);
			break;
		}
		$applied[] = (int) $row['id'];
	}

	if ( null !== $failed ) {
		$remaining = array_values( array_diff( array_column( $plan['plan'], 'id' ), $applied ) );
		return new WP_Error(
			'bt_mcp_reorder_incomplete',
			'Reordering stopped at item ' . $failed['id'] . ': ' . $failed['error'] . ' Items already in place: ' . ( $applied ? implode( ', ', $applied ) : 'none' ) . '. Calling again with the same arguments finishes the job.',
			array(
				'status' => 500,
				'applied' => $applied,
				'failed'  => $failed,
				'not_applied' => $remaining,
			)
		);
	}

	$items = bt_mcp_appearance_menu_items( $menu_id );
	$out   = array(
		'menu_id' => $menu_id,
		'changed' => count( $applied ),
		'applied' => $applied,
	);
	if ( ! is_wp_error( $items ) ) {
		$shaped = array();
		foreach ( $items as $item ) {
			$shaped[] = bt_mcp_appearance_item_shape( $item );
		}
		$out['items'] = $shaped;
	}
	return $out;
}
