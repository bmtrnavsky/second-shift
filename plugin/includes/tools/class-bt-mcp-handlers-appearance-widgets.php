<?php
/**
 * BT-MCP widget and sidebar handlers (7 tools): wp_create_widget, wp_get_widget,
 * wp_update_widget, wp_delete_widget, wp_list_widgets, wp_list_widget_types,
 * wp_list_sidebars.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/widgets/trait-widget-rest.php — the whole shape of
 * this domain: everything goes through the core REST controllers
 * (/wp/v2/widgets, /wp/v2/sidebars), so the widget type's own update() callback
 * sanitises the settings and block markup is filtered by wp_kses_post exactly as
 * in Appearance -> Widgets; `show_instance_in_rest` decides whether a type is
 * editable at all (a legacy widget without it is read-only over MCP); a block
 * theme has no classic widget areas and gets an explanation instead of an empty
 * list; position is applied by rewriting the sidebar's widget id list.
 * easy-mcp-ai/includes/tools/widgets/class-create-widget.php — id_base + sidebar
 * + optional instance and position, the unknown-type refusal and the "created
 * but could not be moved" partial report.
 * easy-mcp-ai/includes/tools/widgets/class-update-widget.php — the "nothing to
 * update" refusal, instance merged over the stored settings (so omitted keys
 * keep their values), moving between sidebars, and `changed`.
 * easy-mcp-ai/includes/tools/widgets/class-delete-widget.php — the force delete
 * (core has no trash for widget instances).
 * easy-mcp-ai/includes/tools/widgets/class-list-widgets.php — grouped by sidebar
 * with the 0-based `position` the other tools accept, plus `settings_editable`.
 * easy-mcp-ai/includes/tools/widgets/class-list-widget-types.php and
 * class-list-sidebars.php — the id_base/name/editable list and the sidebar ids
 * (including wp_inactive_widgets).
 * easy-mcp-ai/includes/tools/widgets/class-get-widget.php — one instance with
 * its rendered HTML.
 *
 * Rewritten, not copied: the draft wrote `widget_<id_base>` and
 * `sidebars_widgets` options itself. That skipped the widget's own update()
 * sanitising (so arbitrary arrays were stored where the type expects specific
 * keys), accepted an unregistered id_base and created an orphan option, ignored
 * `show_instance_in_rest` (so "editable" was claimed for types that refuse it),
 * and never ran wp_retrieve_widgets() or wrote `array_version`, which is how the
 * Widgets screen repairs a sidebars_widgets array. All of that now comes from the
 * core controllers. The draft's `sanitize_key()` on a widget id also lowercased
 * id_bases that contain uppercase characters in registered types.
 *
 * Danger: wp_delete_widget removes the instance permanently (no trash) and takes
 * it off every page that shows that sidebar. wp_update_widget can move a widget
 * out of a live sidebar, which changes every page that renders it. None are
 * catalog-dangerous (D-5 keeps widgets reachable with edit_theme_options), but
 * every write is gated twice and the controllers re-check capabilities.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus an explicit
 * current_user_can() gate 2. Helpers come from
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
 * Refuse when the active theme has no classic widget areas.
 *
 * @return true|WP_Error
 */
function bt_mcp_appearance_require_widget_areas() {
	if ( current_theme_supports( 'widgets' ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_no_widget_areas',
		'The active theme has no classic widget areas (sidebars). On a block theme, headers, footers and sidebars are template parts: use wp_list_templates with type "template_part", wp_get_template and wp_update_template instead.',
		array( 'status' => 409 )
	);
}

/**
 * Validate a widget instance id (`id_base-number`).
 *
 * @param mixed $raw Widget id.
 * @return string|WP_Error
 */
function bt_mcp_appearance_widget_id( $raw ) {
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'widget_id is required (e.g. "text-2", from wp_list_widgets).', array( 'status' => 400 ) );
	}
	$widget_id = trim( $raw );
	if ( ! preg_match( '/^[A-Za-z0-9_\-]+-\d+$/', $widget_id ) ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'Malformed widget_id "' . $widget_id . '". Expected id_base-number, e.g. "text-2".', array( 'status' => 400 ) );
	}
	return $widget_id;
}

/**
 * Validate a sidebar id against the registered widget areas.
 *
 * @param mixed $raw Sidebar id.
 * @return string|WP_Error
 */
function bt_mcp_appearance_sidebar_id( $raw ) {
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'sidebar is required (a sidebar id from wp_list_sidebars).', array( 'status' => 400 ) );
	}
	$sidebar = trim( $raw );
	// The stored option, not core-private wp_get_sidebars_widgets() (Plugin Check forbids it); array_version is refused below.
	$known   = get_option( 'sidebars_widgets', array() );
	if ( 'array_version' === $sidebar ) {
		return new WP_Error( 'bt_mcp_bad_sidebar', 'array_version is not a sidebar. Use wp_list_sidebars for the ids on this site.', array( 'status' => 404 ) );
	}
	if ( ! is_array( $known ) || ! array_key_exists( $sidebar, $known ) ) {
		return new WP_Error( 'bt_mcp_bad_sidebar', 'Unknown sidebar "' . $sidebar . '". Use wp_list_sidebars for the ids on this site.', array( 'status' => 404 ) );
	}
	return $sidebar;
}

/**
 * Look up a registered widget type and whether its settings are writable.
 *
 * @param mixed $raw id_base.
 * @return array|WP_Error Array( id_base, name, editable ).
 */
function bt_mcp_appearance_widget_type( $raw ) {
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'id_base is required (from wp_list_widget_types).', array( 'status' => 400 ) );
	}
	$id_base = trim( $raw );
	$object  = null;

	global $wp_widget_factory, $wp_registered_widget_updates;
	if ( is_object( $wp_widget_factory ) && method_exists( $wp_widget_factory, 'get_widget_object' ) ) {
		$object = $wp_widget_factory->get_widget_object( $id_base );
	}
	if ( ! $object && isset( $wp_registered_widget_updates[ $id_base ] ) ) {
		return array(
			'id_base'  => $id_base,
			'name'     => $id_base,
			'editable' => false,
		);
	}
	if ( ! $object ) {
		return new WP_Error( 'bt_mcp_unknown_widget_type', 'Unknown widget type "' . $id_base . '". Use wp_list_widget_types for the registered id_base values.', array( 'status' => 404 ) );
	}

	return array(
		'id_base'  => (string) $object->id_base,
		'name'     => (string) $object->name,
		'editable' => ! empty( $object->widget_options['show_instance_in_rest'] ),
	);
}

/**
 * Validate an `instance` argument: an object of settings, not a list.
 *
 * @param mixed $raw Raw instance.
 * @return array|WP_Error
 */
function bt_mcp_appearance_widget_instance( $raw ) {
	if ( is_object( $raw ) ) {
		$raw = (array) $raw;
	}
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'instance must be an object of widget settings keyed by name (e.g. {"title": "Latest", "number": 5}).', array( 'status' => 400 ) );
	}
	if ( $raw && array_keys( $raw ) === range( 0, count( $raw ) - 1 ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'instance must be an object keyed by setting name, not a list. For a block widget send {"content": "<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->"}.', array( 'status' => 400 ) );
	}
	if ( strlen( (string) wp_json_encode( $raw ) ) > BT_MCP_APPEARANCE_MAX_CONTENT_BYTES ) {
		return new WP_Error( 'bt_mcp_content_too_large', 'instance is larger than ' . BT_MCP_APPEARANCE_MAX_CONTENT_BYTES . ' bytes.', array( 'status' => 413 ) );
	}
	return $raw;
}

/**
 * Validate a 0-based position argument.
 *
 * @param array $args Tool arguments.
 * @return int|null|WP_Error Null when the argument is absent.
 */
function bt_mcp_appearance_widget_position( $args ) {
	if ( ! isset( $args['position'] ) || '' === $args['position'] ) {
		return null;
	}
	if ( ! is_numeric( $args['position'] ) || (int) $args['position'] < 0 ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'position must be a non-negative integer (0 = first widget in the sidebar).', array( 'status' => 400 ) );
	}
	return (int) $args['position'];
}

/**
 * Shape a widget for output.
 *
 * @param array $data          REST widget data.
 * @param bool  $with_rendered Include the rendered HTML.
 * @return array
 */
function bt_mcp_appearance_widget_shape( $data, $with_rendered = false ) {
	$editable = isset( $data['instance'] ) && is_array( $data['instance'] ) && array_key_exists( 'raw', $data['instance'] );
	$settings = null;
	if ( $editable ) {
		$settings = $data['instance']['raw'];
		if ( is_object( $settings ) ) {
			$settings = (array) $settings;
		}
		if ( empty( $settings ) ) {
			$settings = new stdClass();
		}
	}

	$shaped = array(
		'id'                => isset( $data['id'] ) ? (string) $data['id'] : '',
		'id_base'           => isset( $data['id_base'] ) ? (string) $data['id_base'] : '',
		'sidebar'           => isset( $data['sidebar'] ) ? (string) $data['sidebar'] : '',
		'settings_editable' => $editable,
		'settings'          => $settings,
	);
	if ( $with_rendered ) {
		$shaped['rendered'] = isset( $data['rendered'] ) ? (string) $data['rendered'] : '';
	}
	return $shaped;
}

/**
 * Widget ids of one sidebar, in display order.
 *
 * @param string $sidebar Sidebar id.
 * @return string[]|WP_Error
 */
function bt_mcp_appearance_sidebar_widgets( $sidebar ) {
	$data = bt_mcp_appearance_rest( 'GET', '/wp/v2/sidebars/' . $sidebar, array( 'context' => 'edit' ), 'id,widgets' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$ids = array();
	foreach ( isset( $data['widgets'] ) && is_array( $data['widgets'] ) ? $data['widgets'] : array() as $widget ) {
		if ( is_string( $widget ) ) {
			$ids[] = $widget;
		} elseif ( is_array( $widget ) && isset( $widget['id'] ) ) {
			$ids[] = (string) $widget['id'];
		}
	}
	return $ids;
}

/**
 * Move a widget to a 0-based position inside its sidebar.
 *
 * @param string $widget_id Widget id.
 * @param string $sidebar   Sidebar id.
 * @param int    $position  0-based target index.
 * @return array applied|error plus sidebar_widgets.
 */
function bt_mcp_appearance_place_widget( $widget_id, $sidebar, $position ) {
	$current = bt_mcp_appearance_sidebar_widgets( $sidebar );
	if ( is_wp_error( $current ) ) {
		return array(
			'applied' => false,
			'error'   => $current->get_error_message(),
		);
	}

	$order = array_values( array_diff( $current, array( $widget_id ) ) );
	$index = min( $position, count( $order ) );
	array_splice( $order, $index, 0, array( $widget_id ) );

	if ( $order !== $current ) {
		$saved = bt_mcp_appearance_rest( 'PUT', '/wp/v2/sidebars/' . $sidebar, array( 'widgets' => $order ), 'id,widgets' );
		if ( is_wp_error( $saved ) ) {
			return array(
				'applied' => false,
				'error'   => $saved->get_error_message(),
			);
		}
		if ( isset( $saved['widgets'] ) && is_array( $saved['widgets'] ) ) {
			$order = array();
			foreach ( $saved['widgets'] as $widget ) {
				if ( is_string( $widget ) ) {
					$order[] = $widget;
				} elseif ( is_array( $widget ) && isset( $widget['id'] ) ) {
					$order[] = (string) $widget['id'];
				}
			}
		}
	}

	$at = array_search( $widget_id, $order, true );
	return array(
		'applied'         => true,
		'position'        => false === $at ? $index : (int) $at,
		'sidebar_widgets' => $order,
	);
}

/**
 * Add the placement result or a warning to a widget response.
 *
 * @param array  $result   Widget response.
 * @param array  $position Result of bt_mcp_appearance_place_widget().
 * @param string $verb     'created' or 'updated'.
 * @return array
 */
function bt_mcp_appearance_with_position( $result, $position, $verb ) {
	if ( ! empty( $position['applied'] ) ) {
		$result['position']        = $position['position'];
		$result['sidebar_widgets'] = $position['sidebar_widgets'];
		return $result;
	}
	$result['position_applied'] = false;
	$result['warning']          = 'The widget was ' . $verb . ', but moving it to the requested position failed: ' . ( isset( $position['error'] ) ? $position['error'] : 'unknown error' ) . '. It is at the end of its sidebar. Retry with wp_update_widget and only widget_id + position.';
	return $result;
}

/**
 * Create a widget in a classic theme's widget area.
 *
 * Args: id_base, sidebar, instance, position.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_widget( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_widget' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'id_base', 'sidebar', 'instance', 'settings', 'position' ), 'wp_create_widget' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot manage widgets.', array( 'status' => 403 ) );
	}
	$support = bt_mcp_appearance_require_widget_areas();
	if ( is_wp_error( $support ) ) {
		return $support;
	}

	$sidebar = bt_mcp_appearance_sidebar_id( isset( $args['sidebar'] ) ? $args['sidebar'] : '' );
	if ( is_wp_error( $sidebar ) ) {
		return $sidebar;
	}
	$type = bt_mcp_appearance_widget_type( isset( $args['id_base'] ) ? $args['id_base'] : '' );
	if ( is_wp_error( $type ) ) {
		return $type;
	}
	if ( ! $type['editable'] ) {
		return new WP_Error( 'bt_mcp_legacy_widget', '"' . $type['id_base'] . '" is a legacy widget type with no REST representation, so its settings cannot be created over MCP. Use the block widget type instead (id_base "block", instance {"content": "<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->"}).', array( 'status' => 400 ) );
	}

	$raw = array_key_exists( 'instance', $args ) ? $args['instance'] : ( array_key_exists( 'settings', $args ) ? $args['settings'] : array() );
	$settings = bt_mcp_appearance_widget_instance( $raw );
	if ( is_wp_error( $settings ) ) {
		return $settings;
	}

	$position = bt_mcp_appearance_widget_position( $args );
	if ( is_wp_error( $position ) ) {
		return $position;
	}

	$data = bt_mcp_appearance_rest(
		'POST',
		'/wp/v2/widgets',
		array(
			'id_base'  => $type['id_base'],
			'sidebar'  => $sidebar,
			'instance' => array( 'raw' => $settings ? $settings : new stdClass() ),
		),
		'id,id_base,sidebar,rendered,instance'
	);
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$result = bt_mcp_appearance_widget_shape( $data, true );
	if ( null !== $position && '' !== $result['id'] ) {
		$result = bt_mcp_appearance_with_position( $result, bt_mcp_appearance_place_widget( $result['id'], $result['sidebar'], $position ), 'created' );
	}
	$result['created'] = true;
	return $result;
}

/**
 * One widget with its settings and rendered HTML.
 *
 * Args: widget_id.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_widget( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_widget' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'widget_id' ), 'wp_get_widget' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$widget_id = bt_mcp_appearance_widget_id( isset( $args['widget_id'] ) ? $args['widget_id'] : '' );
	if ( is_wp_error( $widget_id ) ) {
		return $widget_id;
	}
	$support = bt_mcp_appearance_require_widget_areas();
	if ( is_wp_error( $support ) ) {
		return $support;
	}

	$data = bt_mcp_appearance_rest( 'GET', '/wp/v2/widgets/' . $widget_id, array( 'context' => 'edit' ), 'id,id_base,sidebar,rendered,instance' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	return bt_mcp_appearance_widget_shape( $data, true );
}

/**
 * Update a widget's settings, move it, or reorder it.
 *
 * Args: widget_id plus at least one of instance, sidebar, position.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_widget( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_widget' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'widget_id', 'instance', 'settings', 'sidebar', 'position' ), 'wp_update_widget' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot manage widgets.', array( 'status' => 403 ) );
	}
	$support = bt_mcp_appearance_require_widget_areas();
	if ( is_wp_error( $support ) ) {
		return $support;
	}

	$widget_id = bt_mcp_appearance_widget_id( isset( $args['widget_id'] ) ? $args['widget_id'] : '' );
	if ( is_wp_error( $widget_id ) ) {
		return $widget_id;
	}

	$has_instance = array_key_exists( 'instance', $args ) || array_key_exists( 'settings', $args );
	$has_sidebar  = isset( $args['sidebar'] ) && '' !== $args['sidebar'];
	$position     = bt_mcp_appearance_widget_position( $args );
	if ( is_wp_error( $position ) ) {
		return $position;
	}
	if ( ! $has_instance && ! $has_sidebar && null === $position ) {
		return new WP_Error( 'bt_mcp_missing_args', 'Nothing to update: pass instance (settings), sidebar (move) and/or position (reorder).', array( 'status' => 400 ) );
	}

	$sidebar = null;
	if ( $has_sidebar ) {
		$sidebar = bt_mcp_appearance_sidebar_id( $args['sidebar'] );
		if ( is_wp_error( $sidebar ) ) {
			return $sidebar;
		}
	}

	$current = bt_mcp_appearance_rest( 'GET', '/wp/v2/widgets/' . $widget_id, array( 'context' => 'edit' ), 'id,id_base,sidebar,rendered,instance' );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	$before = bt_mcp_appearance_widget_shape( $current, false );

	$params = array();
	if ( $has_instance ) {
		if ( ! $before['settings_editable'] ) {
			return new WP_Error( 'bt_mcp_legacy_widget', '"' . $before['id_base'] . '" is a legacy widget type with no REST representation, so its instance cannot be changed over MCP (moving and deleting still work). Edit it in Appearance -> Widgets.', array( 'status' => 400 ) );
		}
		$sent = bt_mcp_appearance_widget_instance( array_key_exists( 'instance', $args ) ? $args['instance'] : $args['settings'] );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		$existing = is_array( $before['settings'] ) ? $before['settings'] : array();
		$params['instance'] = array( 'raw' => array_merge( $existing, $sent ) );
	}
	if ( null !== $sidebar ) {
		$params['sidebar'] = $sidebar;
	}

	$data = bt_mcp_appearance_rest( 'PUT', '/wp/v2/widgets/' . $widget_id, $params, 'id,id_base,sidebar,rendered,instance' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$after             = bt_mcp_appearance_widget_shape( $data, true );
	$after['changed']  = bt_mcp_appearance_widget_changed( $before, $after, $has_instance );

	if ( null !== $position ) {
		$placed = bt_mcp_appearance_place_widget( $widget_id, $after['sidebar'], $position );
		return bt_mcp_appearance_with_position( $after, $placed, 'updated' );
	}
	return $after;
}

/**
 * Whether an update changed the stored settings or the sidebar.
 *
 * @param array $before       Shape before the write.
 * @param array $after        Shape after the write.
 * @param bool  $has_instance Whether settings were sent.
 * @return bool
 */
function bt_mcp_appearance_widget_changed( $before, $after, $has_instance ) {
	if ( $before['sidebar'] !== $after['sidebar'] ) {
		return true;
	}
	if ( ! $has_instance ) {
		return false;
	}
	return wp_json_encode( $before['settings'] ) !== wp_json_encode( $after['settings'] );
}

/**
 * Delete a widget instance.
 *
 * Args: widget_id.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_widget( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_widget' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'widget_id' ), 'wp_delete_widget' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot manage widgets.', array( 'status' => 403 ) );
	}
	$support = bt_mcp_appearance_require_widget_areas();
	if ( is_wp_error( $support ) ) {
		return $support;
	}

	$widget_id = bt_mcp_appearance_widget_id( isset( $args['widget_id'] ) ? $args['widget_id'] : '' );
	if ( is_wp_error( $widget_id ) ) {
		return $widget_id;
	}

	$before = bt_mcp_appearance_rest( 'GET', '/wp/v2/widgets/' . $widget_id, array( 'context' => 'edit' ), 'id,id_base,sidebar' );
	if ( is_wp_error( $before ) ) {
		return $before;
	}

	$data = bt_mcp_appearance_rest( 'DELETE', '/wp/v2/widgets/' . $widget_id, array( 'force' => true ), 'id,id_base,sidebar,deleted' );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	if ( isset( $data['deleted'] ) && false === $data['deleted'] ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'WordPress did not delete widget ' . $widget_id . '.', array( 'status' => 500 ) );
	}

	return array(
		'deleted'   => true,
		'widget_id' => $widget_id,
		'id_base'   => isset( $before['id_base'] ) ? (string) $before['id_base'] : '',
		'sidebar'   => isset( $before['sidebar'] ) ? (string) $before['sidebar'] : '',
	);
}

/**
 * Widgets placed in the classic widget areas, grouped by sidebar.
 *
 * Args: sidebar (optional).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_widgets( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_widgets' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'sidebar' ), 'wp_list_widgets' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$support = bt_mcp_appearance_require_widget_areas();
	if ( is_wp_error( $support ) ) {
		return $support;
	}

	$params = array( 'context' => 'edit' );
	if ( isset( $args['sidebar'] ) && '' !== $args['sidebar'] ) {
		$sidebar = bt_mcp_appearance_sidebar_id( $args['sidebar'] );
		if ( is_wp_error( $sidebar ) ) {
			return $sidebar;
		}
		$params['sidebar'] = $sidebar;
	}

	$rows = bt_mcp_appearance_rest( 'GET', '/wp/v2/widgets', $params, 'id,id_base,sidebar,instance' );
	if ( is_wp_error( $rows ) ) {
		return $rows;
	}

	$grouped = array();
	$total   = 0;
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || empty( $row['id'] ) ) {
			continue;
		}
		$shaped  = bt_mcp_appearance_widget_shape( $row, false );
		$sidebar = $shaped['sidebar'];
		if ( ! isset( $grouped[ $sidebar ] ) ) {
			$grouped[ $sidebar ] = array();
		}
		$shaped['position']    = count( $grouped[ $sidebar ] );
		$grouped[ $sidebar ][] = $shaped;
		$total++;
	}

	$sidebars = array();
	foreach ( array_keys( (array) get_option( 'sidebars_widgets', array() ) ) as $sidebar_id ) {
		$sidebar_id = (string) $sidebar_id;
		if ( isset( $grouped[ $sidebar_id ] ) ) {
			$sidebars[] = array(
				'id'      => $sidebar_id,
				'widgets' => $grouped[ $sidebar_id ],
			);
			unset( $grouped[ $sidebar_id ] );
		}
	}
	// A widget can outlive the sidebar it was assigned to (a theme switch, a
	// half-applied import): list those last instead of dropping them silently.
	foreach ( $grouped as $sidebar_id => $widgets ) {
		$sidebars[] = array(
			'id'      => (string) $sidebar_id,
			'widgets' => $widgets,
		);
	}

	return array(
		'total'    => $total,
		'sidebars' => $sidebars,
	);
}

/**
 * Registered widget types and whether their settings are writable.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_widget_types( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_widget_types' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_list_widget_types' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	global $wp_widget_factory;
	$types = array();
	if ( isset( $wp_widget_factory->widgets ) && is_array( $wp_widget_factory->widgets ) ) {
		foreach ( $wp_widget_factory->widgets as $class => $widget ) {
			$types[] = array(
				'id_base'           => isset( $widget->id_base ) ? (string) $widget->id_base : '',
				'name'              => isset( $widget->name ) ? (string) $widget->name : '',
				'class'             => (string) $class,
				'description'       => isset( $widget->widget_options['description'] ) ? wp_strip_all_tags( (string) $widget->widget_options['description'] ) : '',
				'settings_editable' => ! empty( $widget->widget_options['show_instance_in_rest'] ),
			);
		}
	}

	usort(
		$types,
		static function ( $a, $b ) {
			return strcmp( $a['id_base'], $b['id_base'] );
		}
	);

	return array(
		'count' => count( $types ),
		'types' => $types,
	);
}

/**
 * Registered widget areas (sidebars) with their widget counts.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_sidebars( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_sidebars' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_list_sidebars' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	global $wp_registered_sidebars;
	$assigned = (array) get_option( 'sidebars_widgets', array() );
	$items    = array();

	foreach ( (array) $wp_registered_sidebars as $id => $sidebar ) {
		$items[] = array(
			'id'          => (string) $id,
			'name'        => isset( $sidebar['name'] ) ? wp_strip_all_tags( (string) $sidebar['name'] ) : '',
			'description' => isset( $sidebar['description'] ) ? wp_strip_all_tags( (string) $sidebar['description'] ) : '',
			'widgets'     => isset( $assigned[ $id ] ) && is_array( $assigned[ $id ] ) ? count( $assigned[ $id ] ) : 0,
			'inactive'    => false,
		);
	}

	if ( isset( $assigned['wp_inactive_widgets'] ) && is_array( $assigned['wp_inactive_widgets'] ) ) {
		$items[] = array(
			'id'          => 'wp_inactive_widgets',
			'name'        => 'Inactive widgets',
			'description' => 'Widgets that are not placed in any sidebar.',
			'widgets'     => count( $assigned['wp_inactive_widgets'] ),
			'inactive'    => true,
		);
	}

	return array(
		'count'    => count( $items ),
		'sidebars' => $items,
	);
}
