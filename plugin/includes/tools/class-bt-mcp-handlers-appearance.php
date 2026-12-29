<?php
/**
 * BT-MCP appearance helpers and theme-mod handlers (3 tools): wp_get_theme_mods,
 * wp_update_theme_mod, wp_delete_theme_mod. Additional CSS is in
 * class-bt-mcp-handlers-appearance-css.php (PORT-PLAN section 3 split).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/appearance/class-get-theme-mods.php — the output
 * shape (stylesheet, mods), `keys` filtering, and `foo[bar]` sub-key reads that
 * return null where the theme is using its default.
 * easy-mcp-ai/includes/tools/appearance/class-update-theme-mod.php — the value
 * contract (null is a delete, not a write), previous/stored/changed read-back,
 * and the refusal to write theme mods that are WordPress pointers rather than
 * theme settings.
 * easy-mcp-ai/includes/tools/appearance/class-delete-theme-mod.php — `key` or
 * `keys` (max 50) in one call, every key checked before anything is removed,
 * `deleted: false` when nothing was stored, and removal of one `foo[bar]` entry
 * instead of the whole `foo` mod.
 * easy-mcp-ai/includes/tools/appearance/class-customizer-settings.php — the
 * DENIED_REASONS list (nav_menu_locations, custom_css_post_id, custom_css) and
 * its wording. The Customizer-manager half of that class is deliberately not
 * ported (NEEDS-DECISION N-17).
 * easy-mcp-ai/includes/tools/appearance/class-get-custom-css.php — reading any
 * installed theme's Additional CSS with `active` and `post_id`.
 * easy-mcp-ai/includes/tools/appearance/class-update-custom-css.php — the
 * replace/append modes, active-theme-only writes, the `edit_css` capability and
 * the `</style>` refusal.
 * royal-mcp/includes/MCP/Server.php — the wp_update_theme_mod reference set
 * (read previous, write, read back).
 *
 * Rewritten, not copied: theme mod keys are validated but NOT passed through
 * sanitize_key(), because sanitize_key() lowercases and Blocksy's mods are
 * camelCase (`colorPalette`, `fontColor`, `headerSearchIcon`) — the draft's
 * sanitize_key() wrote a different option than the theme reads. Arguments are
 * never wp_unslash()ed again: MCP arguments arrive JSON-decoded, so the draft's
 * extra unslash ate the backslashes in CSS escapes such as `content: "\201C"`.
 * Values are type-checked recursively (scalars, or arrays to a fixed depth and
 * byte cap; objects refused) because Blocksy stores palettes and layout sets as
 * nested arrays. Additional CSS is filtered through wp_filter_nohtml_kses() and
 * a literal `</style` is refused before the write, which is what the Customizer's
 * own WP_Customize_Custom_CSS_Setting does and what the draft omitted — the
 * draft could store `</style><script>` in a post that core prints inside a
 * <style> element on every page. Writes report what was stored, not what was
 * sent.
 *
 * Danger: wp_update_theme_mod rewrites one stored theme option of the ACTIVE
 * theme, which is site-wide and immediate (no revision; the response returns
 * `previous` so it can be written back). wp_update_custom_css replaces CSS that
 * is printed on every page and is capped at 256 KB; `mode: replace` with an
 * empty string removes all Additional CSS. Custom CSS is dangerous-gated in the
 * catalog (D-5); theme mods are not, because a mod cannot become PHP and the two
 * pointer-shaped mods that could (custom_css_post_id, nav_menu_locations) are
 * refused.
 *
 * The other appearance handlers are in
 * class-bt-mcp-handlers-appearance-themes.php, -templates.php, -menus.php and
 * -widgets.php; each require_once's this file for the helpers below, so a
 * dispatch loads one handler file plus this one and never a sibling domain it
 * does not use. Every handler runs gate 1
 * (BT_MCP_Capabilities::check_call()) plus object-level current_user_can()
 * checks. No OAuth, no tiering.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_APPEARANCE_MAX_MOD_BYTES' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_MOD_BYTES', 65536 );
}
if ( ! defined( 'BT_MCP_APPEARANCE_MAX_MOD_KEYS' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_MOD_KEYS', 50 );
}
if ( ! defined( 'BT_MCP_APPEARANCE_MAX_MOD_DEPTH' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_MOD_DEPTH', 4 );
}
if ( ! defined( 'BT_MCP_APPEARANCE_MAX_CONTENT_BYTES' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_CONTENT_BYTES', 524288 );
}
if ( ! defined( 'BT_MCP_APPEARANCE_MAX_MENU_ITEMS' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_MENU_ITEMS', 400 );
}
if ( ! defined( 'BT_MCP_APPEARANCE_MAX_MOD_KEY_LENGTH' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_MOD_KEY_LENGTH', 191 );
}

/**
 * Argument names outside a tool's contract, so they can be refused by name
 * instead of ignored (PORT-PLAN section 3, B2/B4 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_appearance_unknown_args( $args, $allowed ) {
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
function bt_mcp_appearance_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool );
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when the argument is absent.
 * @return bool
 */
function bt_mcp_appearance_flag( $args, $key, $default = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		return (bool) $default;
	}
	$value = $args[ $key ];
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		return 0.0 !== (float) $value;
	}
	if ( is_string( $value ) ) {
		$normalized = strtolower( trim( $value ) );
		if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $normalized, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
	}
	return (bool) $default;
}

/**
 * Resolve the menu id argument (`menu_id`, with `id` accepted as an alias).
 *
 * Both names are accepted because the draft used `id` on three menu tools and
 * `menu_id` on the rest; a request that sends both with different values is
 * refused instead of silently preferring one.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_appearance_menu_id( $args ) {
	$has_menu = array_key_exists( 'menu_id', $args ) && '' !== $args['menu_id'] && null !== $args['menu_id'];
	$has_id   = array_key_exists( 'id', $args ) && '' !== $args['id'] && null !== $args['id'];

	if ( $has_menu && $has_id && absint( $args['menu_id'] ) !== absint( $args['id'] ) ) {
		return new WP_Error(
			'bt_mcp_conflicting_args',
			'menu_id and id disagree (' . absint( $args['menu_id'] ) . ' vs ' . absint( $args['id'] ) . '). Send one of them.',
			array( 'status' => 400 )
		);
	}
	if ( ! $has_menu && ! $has_id ) {
		return new WP_Error( 'bt_mcp_missing_args', 'menu_id is required (the term id from wp_list_menus).', array( 'status' => 400 ) );
	}
	$menu_id = absint( $has_menu ? $args['menu_id'] : $args['id'] );
	if ( $menu_id <= 0 ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'menu_id must be a positive integer.', array( 'status' => 400 ) );
	}
	return $menu_id;
}

/**
 * Load a nav menu term, or a 404.
 *
 * @param int $menu_id Menu term id.
 * @return object|WP_Error
 */
function bt_mcp_appearance_menu( $menu_id ) {
	$menu = wp_get_nav_menu_object( (int) $menu_id );
	if ( ! $menu || is_wp_error( $menu ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'Menu ' . (int) $menu_id . ' not found. Use wp_list_menus to see installed menus.', array( 'status' => 404 ) );
	}
	return $menu;
}

/**
 * Load an installed theme by stylesheet, or an error explaining why not.
 *
 * @param string $stylesheet Theme folder name.
 * @return WP_Theme|WP_Error
 */
function bt_mcp_appearance_theme( $stylesheet ) {
	if ( ! is_string( $stylesheet ) || '' === trim( $stylesheet ) ) {
		return new WP_Error( 'bt_mcp_invalid_theme', 'stylesheet must be a theme folder name (see wp_list_themes).', array( 'status' => 400 ) );
	}
	$stylesheet = trim( $stylesheet );
	if ( 0 !== validate_file( $stylesheet ) || preg_match( '/[^A-Za-z0-9_.\-]/', $stylesheet ) ) {
		return new WP_Error( 'bt_mcp_invalid_theme', 'Invalid theme folder name "' . $stylesheet . '". Use the stylesheet value from wp_list_themes.', array( 'status' => 400 ) );
	}
	$theme = wp_get_theme( $stylesheet );
	if ( ! $theme->exists() ) {
		return new WP_Error( 'bt_mcp_not_found', 'Theme "' . $stylesheet . '" is not installed. Use wp_list_themes to see installed themes.', array( 'status' => 404 ) );
	}
	return $theme;
}

/**
 * Call an internal REST route (core controllers do the validation).
 *
 * Used for widgets, sidebars and global styles, where the wp-admin behaviour
 * lives in the REST controller: re-implementing its instance sanitising,
 * legacy-widget refusals and theme.json validation by hand is how the draft
 * produced unsanitized widget options and a global-styles post core would never
 * have written.
 *
 * @param string $method HTTP method.
 * @param string $route  Route, e.g. '/wp/v2/widgets'.
 * @param array  $params Request parameters.
 * @param string $fields Optional `_fields` list.
 * @return array|WP_Error
 */
function bt_mcp_appearance_rest( $method, $route, $params = array(), $fields = '' ) {
	if ( ! function_exists( 'rest_do_request' ) ) {
		return new WP_Error( 'bt_mcp_rest_unavailable', 'The WordPress REST API is not available in this request, so this tool cannot run.', array( 'status' => 500 ) );
	}
	$request = new WP_REST_Request( $method, $route );
	foreach ( (array) $params as $key => $value ) {
		$request->set_param( (string) $key, $value );
	}
	if ( '' !== $fields ) {
		$request->set_param( '_fields', $fields );
	}
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		return bt_mcp_appearance_rest_error( $response->as_error() );
	}
	$data = $response->get_data();
	return is_array( $data ) ? $data : (array) $data;
}

/**
 * Map a REST error onto a BT-MCP error with a useful status.
 *
 * @param WP_Error $error REST error.
 * @return WP_Error
 */
function bt_mcp_appearance_rest_error( $error ) {
	$code    = (string) $error->get_error_code();
	$message = wp_strip_all_tags( (string) $error->get_error_message() );

	if ( 0 === strpos( $code, 'rest_no_route' ) ) {
		return new WP_Error(
			'bt_mcp_route_unavailable',
			'This site does not expose the REST route this tool needs (' . $message . '). It requires WordPress 5.8 or later with the widget and global-styles REST controllers enabled.',
			array( 'status' => 501 )
		);
	}

	$status = 400;
	if ( 0 === strpos( $code, 'rest_forbidden' ) || 0 === strpos( $code, 'rest_cannot' ) ) {
		$status = 403;
	} elseif ( 0 === strpos( $code, 'rest_post_invalid_id' ) || 0 === strpos( $code, 'rest_term_invalid' ) ) {
		$status = 404;
	}
	return new WP_Error( 'bt_mcp_' . preg_replace( '/[^a-z0-9_]/', '_', strtolower( $code ) ), $message, array( 'status' => $status ) );
}

/**
 * Validate a theme mod key without changing its case.
 *
 * @param mixed $raw Raw key.
 * @return string|WP_Error
 */
function bt_mcp_appearance_mod_key( $raw ) {
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'bt_mcp_invalid_key', 'Theme mod keys must be strings.', array( 'status' => 400 ) );
	}
	$key = trim( $raw );
	if ( '' === $key ) {
		return new WP_Error( 'bt_mcp_invalid_key', 'Theme mod keys cannot be empty.', array( 'status' => 400 ) );
	}
	if ( strlen( $key ) > BT_MCP_APPEARANCE_MAX_MOD_KEY_LENGTH ) {
		return new WP_Error( 'bt_mcp_invalid_key', 'Theme mod key is longer than ' . BT_MCP_APPEARANCE_MAX_MOD_KEY_LENGTH . ' bytes.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '/^[A-Za-z0-9_\-]+(\[[A-Za-z0-9_\-]+\])*$/', $key ) ) {
		return new WP_Error(
			'bt_mcp_invalid_key',
			'Invalid theme mod key "' . $key . '". Use letters, digits, underscore and hyphen, with optional [bracketed] sub-keys (e.g. colorPalette or header_settings[height]). Case is kept as sent.',
			array( 'status' => 400 )
		);
	}
	return $key;
}

/**
 * The root mod name of a key (`foo[bar]` -> `foo`).
 *
 * @param string $key Validated key.
 * @return string
 */
function bt_mcp_appearance_mod_base( $key ) {
	$pos = strpos( (string) $key, '[' );
	return false === $pos ? (string) $key : substr( (string) $key, 0, $pos );
}

/**
 * Sub-key path of a key (`foo[bar][baz]` -> array('bar','baz')).
 *
 * @param string $key Validated key.
 * @return string[]
 */
function bt_mcp_appearance_mod_path( $key ) {
	$pos = strpos( (string) $key, '[' );
	if ( false === $pos ) {
		return array();
	}
	// Only the bracketed tail is a path: "foo[bar][baz]" -> array('bar','baz').
	$tail = substr( (string) $key, $pos );
	return array_values( array_filter( explode( '[', str_replace( ']', '', $tail ) ), 'strlen' ) );
}

/**
 * Why a theme mod must not be written through this plugin, or null.
 *
 * @param string $key Validated key.
 * @return string|null
 */
function bt_mcp_appearance_mod_denied( $key ) {
	$base = bt_mcp_appearance_mod_base( $key );

	$denied = array(
		'nav_menu_locations' => 'Menu locations ("nav_menu_locations") cannot be changed with this tool: it decides which menu appears in each theme location, and sending a partial array unsets the other locations. Assign menus in wp-admin (Appearance -> Menus -> Manage Locations); the menus themselves are managed with wp_list_menus and wp_update_menu.',
		'custom_css_post_id' => '"custom_css_post_id" is WordPress\'s internal pointer to the Additional CSS post and cannot be edited: pointing it at another post would print that post as CSS on every page. Use wp_update_custom_css.',
		'custom_css'         => 'Additional CSS is not a writeable theme mod here. Use wp_get_custom_css and wp_update_custom_css.',
	);
	return isset( $denied[ $base ] ) ? $denied[ $base ] : null;
}

/**
 * Validate a theme mod value (scalars, or arrays of scalars, bounded).
 *
 * @param mixed $value Raw value.
 * @param int   $depth Current depth (0 at the top level).
 * @return true|WP_Error
 */
function bt_mcp_appearance_mod_value( $value, $depth = 0 ) {
	if ( null === $value ) {
		return new WP_Error(
			'bt_mcp_invalid_value',
			'value cannot be null. Use wp_delete_theme_mod to go back to the theme default.',
			array( 'status' => 400 )
		);
	}
	if ( is_object( $value ) ) {
		return new WP_Error( 'bt_mcp_invalid_value', 'value cannot be an object. Send the settings as a JSON object literal, which arrives as an array.', array( 'status' => 400 ) );
	}
	if ( is_array( $value ) ) {
		if ( $depth >= BT_MCP_APPEARANCE_MAX_MOD_DEPTH ) {
			return new WP_Error( 'bt_mcp_invalid_value', 'value nests deeper than ' . BT_MCP_APPEARANCE_MAX_MOD_DEPTH . ' levels.', array( 'status' => 400 ) );
		}
		foreach ( $value as $item ) {
			$check = bt_mcp_appearance_mod_value( $item, $depth + 1 );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
		}
		return true;
	}
	if ( is_string( $value ) ) {
		if ( strlen( $value ) > BT_MCP_APPEARANCE_MAX_MOD_BYTES ) {
			return new WP_Error( 'bt_mcp_invalid_value', 'value is larger than ' . BT_MCP_APPEARANCE_MAX_MOD_BYTES . ' bytes.', array( 'status' => 413 ) );
		}
		if ( false !== strpos( $value, "\0" ) || ! wp_check_invalid_utf8( $value ) ) {
			return new WP_Error( 'bt_mcp_invalid_value', 'value is not valid UTF-8 text.', array( 'status' => 400 ) );
		}
		return true;
	}
	if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
		return true;
	}
	return new WP_Error( 'bt_mcp_invalid_value', 'value must be a string, number, boolean, or an array of those.', array( 'status' => 400 ) );
}

/**
 * Read a theme mod, following `foo[bar]` paths like get_theme_mod() does.
 *
 * @param string $key Validated key.
 * @return mixed|null Null when nothing is stored (the theme default applies).
 */
function bt_mcp_appearance_mod_get( $key ) {
	$base = bt_mcp_appearance_mod_base( $key );
	$mods = get_theme_mods();
	if ( ! is_array( $mods ) || ! array_key_exists( $base, $mods ) ) {
		return null;
	}
	$node = $mods[ $base ];
	foreach ( bt_mcp_appearance_mod_path( $key ) as $segment ) {
		if ( is_array( $node ) && array_key_exists( $segment, $node ) ) {
			$node = $node[ $segment ];
		} elseif ( is_object( $node ) && isset( $node->$segment ) ) {
			$node = $node->$segment;
		} else {
			return null;
		}
	}
	return $node;
}

/**
 * Write a theme mod, following `foo[bar]` paths.
 *
 * @param string $key   Validated key.
 * @param mixed   $value Validated value.
 * @return true|WP_Error
 */
function bt_mcp_appearance_mod_set( $key, $value ) {
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit theme options.', array( 'status' => 403 ) );
	}
	$base = bt_mcp_appearance_mod_base( $key );
	$path = bt_mcp_appearance_mod_path( $key );

	if ( ! $path ) {
		set_theme_mod( $base, $value );
		return true;
	}

	$root = get_theme_mod( $base );
	if ( ! is_array( $root ) ) {
		$root = array();
	}
	$node = &$root;
	foreach ( $path as $segment ) {
		if ( ! isset( $node[ $segment ] ) || ! is_array( $node[ $segment ] ) ) {
			$node[ $segment ] = array();
		}
		$node = &$node[ $segment ];
	}
	$node = $value;
	unset( $node );

	set_theme_mod( $base, $root );
	return true;
}

/**
 * Remove a theme mod, or one `foo[bar]` entry of it.
 *
 * @param string $key Validated key.
 * @return bool Whether anything was stored before the removal.
 */
function bt_mcp_appearance_mod_remove( $key ) {
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return false;
	}
	$base = bt_mcp_appearance_mod_base( $key );
	$path = bt_mcp_appearance_mod_path( $key );

	if ( ! $path ) {
		$stored = null !== bt_mcp_appearance_mod_get( $base );
		if ( $stored ) {
			remove_theme_mod( $base );
		}
		return $stored;
	}

	$root = get_theme_mod( $base );
	if ( ! is_array( $root ) ) {
		return false;
	}
	$node = &$root;
	foreach ( array_slice( $path, 0, -1 ) as $segment ) {
		if ( ! isset( $node[ $segment ] ) || ! is_array( $node[ $segment ] ) ) {
			unset( $node );
			return false;
		}
		$node = &$node[ $segment ];
	}
	$last = end( $path );
	$had  = array_key_exists( $last, $node );
	if ( $had ) {
		unset( $node[ $last ] );
	}
	unset( $node );

	if ( $had ) {
		set_theme_mod( $base, $root );
	}
	return $had;
}

/**
 * Refuse when the active theme is not a block theme (FSE-only tools).
 *
 * @param string $what Human label of what is unavailable.
 * @return true|WP_Error
 */
function bt_mcp_appearance_require_block_theme( $what ) {
	if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_not_block_theme',
		$what . ' need an active block theme (Full Site Editing). The active theme "' . get_stylesheet() . '" is a classic theme, so WordPress does not manage templates, template parts or theme.json global styles for it.',
		array( 'status' => 409 )
	);
}

/**
 * Shape a theme for tool output.
 *
 * @param WP_Theme $theme  Theme object.
 * @param bool     $active Whether it is the active stylesheet.
 * @return array
 */
function bt_mcp_appearance_theme_shape( $theme, $active = false ) {
	$stylesheet = (string) $theme->get_stylesheet();
	$parent     = $theme->parent();

	return array(
		'stylesheet'     => $stylesheet,
		'name'           => (string) $theme->get( 'Name' ),
		'version'        => (string) $theme->get( 'Version' ),
		'author'         => wp_strip_all_tags( (string) $theme->get( 'Author' ) ),
		'template'       => (string) $theme->get_template(),
		'parent'         => $parent ? (string) $parent->get_stylesheet() : null,
		'status'         => $active ? 'active' : 'inactive',
		'is_block_theme' => method_exists( $theme, 'is_block_theme' ) ? (bool) $theme->is_block_theme() : false,
		'requires'       => (string) $theme->get( 'RequiresWP' ),
		'requires_php'   => (string) $theme->get( 'RequiresPHP' ),
	);
}

/**
 * Cut URLs in upgrader log lines down to their host.
 *
 * Package URLs can carry licence keys and the upgrader echoes them in its log.
 *
 * @param string[] $lines Log lines.
 * @return string[]
 */
function bt_mcp_appearance_redact_urls( $lines ) {
	$out = array();
	foreach ( (array) $lines as $line ) {
		$line = wp_strip_all_tags( (string) $line );
		$line = preg_replace( '#(https?://[^/\s]+)(/[^\s"\'<>]*)?#i', '$1/...', $line );
		if ( '' !== trim( (string) $line ) ) {
			$out[] = trim( (string) $line );
		}
	}
	return $out;
}

/**
 * Stored theme mods of the active theme.
 *
 * Args: keys (optional list, max 50, `foo[bar]` supported).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_theme_mods( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_theme_mods' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'keys' ), 'wp_get_theme_mods' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$mods   = get_theme_mods();
	$shaped = is_array( $mods ) ? $mods : array();
	$trunc  = array();
	$wanted = null;

	if ( isset( $args['keys'] ) ) {
		if ( ! is_array( $args['keys'] ) || ! $args['keys'] ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'keys must be a non-empty array of theme mod names.', array( 'status' => 400 ) );
		}
		if ( count( $args['keys'] ) > BT_MCP_APPEARANCE_MAX_MOD_KEYS ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'keys lists ' . count( $args['keys'] ) . ' names; at most ' . BT_MCP_APPEARANCE_MAX_MOD_KEYS . ' can be read in one call.', array( 'status' => 400 ) );
		}
		$wanted = array();
		$shaped = array();
		foreach ( $args['keys'] as $raw ) {
			$key = bt_mcp_appearance_mod_key( $raw );
			if ( is_wp_error( $key ) ) {
				return $key;
			}
			$shaped[ $key ] = bt_mcp_appearance_mod_get( $key );
			$wanted[]       = $key;
		}
	}

	foreach ( $shaped as $key => $value ) {
		$encoded = wp_json_encode( $value );
		if ( is_string( $encoded ) && strlen( $encoded ) > BT_MCP_APPEARANCE_MAX_MOD_BYTES ) {
			$trunc[ (string) $key ] = strlen( $encoded );
			unset( $shaped[ $key ] );
		}
	}

	$out = array(
		'stylesheet' => (string) get_stylesheet(),
		'mods'       => $shaped ? $shaped : new stdClass(),
		'mod_count'  => count( $shaped ),
	);
	if ( null !== $wanted ) {
		$out['requested'] = $wanted;
	}
	if ( $trunc ) {
		$out['truncated'] = $trunc;
		$out['notice']    = 'Values listed in truncated are larger than ' . BT_MCP_APPEARANCE_MAX_MOD_BYTES . ' bytes and are not returned; read them one key at a time or in wp-admin.';
	}
	return $out;
}

/**
 * Write one theme mod of the active theme.
 *
 * Args: key (required), value (required; scalar or array).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_theme_mod( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_theme_mod' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'key', 'value' ), 'wp_update_theme_mod' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! array_key_exists( 'key', $args ) || ! array_key_exists( 'value', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'key and value are required. Use wp_delete_theme_mod to go back to the theme default.', array( 'status' => 400 ) );
	}

	$key = bt_mcp_appearance_mod_key( $args['key'] );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	$denied = bt_mcp_appearance_mod_denied( $key );
	if ( null !== $denied ) {
		return new WP_Error( 'bt_mcp_protected_mod', $denied, array( 'status' => 403 ) );
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit theme options.', array( 'status' => 403 ) );
	}

	$value = $args['value']; // Already JSON-decoded: do not wp_unslash() again.
	$check = bt_mcp_appearance_mod_value( $value );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	$size = strlen( (string) wp_json_encode( $value ) );
	if ( $size > BT_MCP_APPEARANCE_MAX_MOD_BYTES ) {
		return new WP_Error( 'bt_mcp_invalid_value', 'value serialises to ' . $size . ' bytes; the limit is ' . BT_MCP_APPEARANCE_MAX_MOD_BYTES . '.', array( 'status' => 413 ) );
	}

	$base     = bt_mcp_appearance_mod_base( $key );
	$previous = bt_mcp_appearance_mod_get( $key );
	$mods_opt = 'theme_mods_' . (string) get_option( 'stylesheet' );
	$guard    = BT_MCP_Change_Guard::begin_change(
		'wp_update_theme_mod',
		array(),
		array( 'target' => $key, 'option_names' => array( $mods_opt ) )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$written = bt_mcp_appearance_mod_set( $key, $value );
	if ( is_wp_error( $written ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return $written;
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );

	$stored = bt_mcp_appearance_mod_get( $key );
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	$out    = array(
		'key'      => $key,
		'base'     => $base,
		'previous' => $previous,
		'value'    => $value,
		'stored'   => $stored,
		'changed'  => wp_json_encode( $stored ) !== wp_json_encode( $previous ),
	);
	if ( wp_json_encode( $stored ) !== wp_json_encode( $value ) ) {
		$out['warning'] = 'WordPress stored a different value than the one sent (compare "value" with "stored"), or a filter on this site changed it. Nothing else was written.';
	}
	return array_merge( $out, $health );
}

/**
 * Remove stored theme mods so the theme falls back to its defaults.
 *
 * Args: key (one) or keys (max 50).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_theme_mod( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_theme_mod' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'key', 'keys' ), 'wp_delete_theme_mod' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$has_many = array_key_exists( 'keys', $args );
	$has_one  = array_key_exists( 'key', $args );
	if ( $has_many === $has_one ) {
		return new WP_Error(
			'bt_mcp_missing_args',
			$has_many ? 'Pass key for one theme mod or keys for several, not both.' : 'key (or keys, for several) is required.',
			array( 'status' => 400 )
		);
	}

	$keys = array();
	if ( $has_many ) {
		if ( ! is_array( $args['keys'] ) || ! $args['keys'] ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'keys must be a non-empty array of theme mod names.', array( 'status' => 400 ) );
		}
		if ( count( $args['keys'] ) > BT_MCP_APPEARANCE_MAX_MOD_KEYS ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'keys lists ' . count( $args['keys'] ) . ' names; at most ' . BT_MCP_APPEARANCE_MAX_MOD_KEYS . ' can be removed in one call.', array( 'status' => 400 ) );
		}
		foreach ( $args['keys'] as $raw ) {
			$key = bt_mcp_appearance_mod_key( $raw );
			if ( is_wp_error( $key ) ) {
				return $key;
			}
			$keys[] = $key;
		}
	} else {
		$key = bt_mcp_appearance_mod_key( $args['key'] );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$keys[] = $key;
	}

	// Every key is checked before anything is removed.
	foreach ( $keys as $key ) {
		$denied = bt_mcp_appearance_mod_denied( $key );
		if ( null !== $denied ) {
			return new WP_Error( 'bt_mcp_protected_mod', $denied, array( 'status' => 403 ) );
		}
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit theme options.', array( 'status' => 403 ) );
	}

	$mods_opt = 'theme_mods_' . (string) get_option( 'stylesheet' );
	$guard    = BT_MCP_Change_Guard::begin_change(
		'wp_delete_theme_mod',
		array(),
		array( 'target' => implode( ',', $keys ), 'option_names' => array( $mods_opt ) )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$removed = array();
	foreach ( $keys as $key ) {
		$previous  = bt_mcp_appearance_mod_get( $key );
		$deleted   = bt_mcp_appearance_mod_remove( $key );
		$removed[] = array(
			'key'      => $key,
			'deleted'  => $deleted,
			'previous' => $previous,
			'value'    => bt_mcp_appearance_mod_get( $key ),
		);
	}
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}

	if ( $has_many ) {
		$any_deleted = in_array( true, array_column( $removed, 'deleted' ), true );
		return array_merge(
			array(
				'removed'    => $removed,
				'deleted'    => $any_deleted,
				'changed'    => $any_deleted,
				'stylesheet' => (string) get_stylesheet(),
			),
			$health
		);
	}

	$removed[0]['changed'] = (bool) $removed[0]['deleted'];
	return array_merge( $removed[0], $health );
}
