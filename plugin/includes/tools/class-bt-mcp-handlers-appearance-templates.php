<?php
/**
 * BT-MCP block template and global styles handlers (5 tools, 2 dangerous):
 * wp_get_template, wp_list_templates, wp_update_template, wp_get_global_styles,
 * wp_update_global_styles.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/templates/class-get-template.php — the id format
 * check (`theme-slug//slug`, letters/digits/_/- only) and the refusal on a
 * classic theme instead of an empty result, plus the output fields (area,
 * status, has_theme_file).
 * easy-mcp-ai/includes/tools/templates/class-list-templates.php — one row per
 * template and template part with the same shape as the single read.
 * easy-mcp-ai/includes/tools/templates/class-update-template.php — the "new
 * content replaces the old entirely" contract, and the requirement that the
 * theme be a block theme before anything is written.
 * easy-mcp-ai/includes/tools/styles/class-get-global-styles.php — discovering
 * the user's global-styles post through the `/wp/v2/global-styles/themes/<slug>`
 * route, then reading it with `context=edit` so the stored user settings and
 * styles are returned rather than theme defaults.
 * easy-mcp-ai/includes/tools/styles/class-update-global-styles.php — the
 * styles/settings split, the `merge` flag (deep merge, so omitted keys survive),
 * and writing through the global-styles REST route so WP_Theme_JSON validates
 * the result. `variation_slug` / `variation_mode` are NOT ported (they read the
 * theme's /styles/*.json variations and are a separate contract); they are
 * refused by name.
 *
 * Rewritten, not copied: the draft read the global styles with
 * get_posts( 'post_type=wp_global_styles', posts_per_page=1 ) — which returns
 * whichever global-styles post sorts first, possibly another theme's or a style
 * variation's — and wrote raw post_content, bypassing WP_Theme_JSON entirely, so
 * an invalid theme.json value could be stored and only break the site's CSS
 * later. It now resolves the post through WordPress's own route and writes
 * through the same controller. The draft also only ever looked at
 * `wp_template` (never a template part), accepted a malformed id, and wrote
 * content with wp_slash( wp_unslash( ... ) ) — the extra unslash mangles block
 * markup that contains a backslash. Template writes are limited to templates
 * that WordPress has already customised (a post record exists); creating a
 * customisation for a theme-file template is refused with an explanation rather
 * than silently creating a post (documented deviation, NEEDS-DECISION B5 notes).
 *
 * Danger: wp_update_template replaces the block markup of a template or
 * template part — on a block theme that is the markup of every page that uses
 * it (a header template part is every page on the site), and there is no
 * revision-level undo in this plugin beyond WordPress's own post revisions,
 * which exist for templates because they are posts. wp_update_global_styles
 * rewrites the site-wide theme.json overrides: without `merge` each object you
 * send replaces the stored one, so keys you omit are deleted, including
 * styles.css. Both are catalog-dangerous (D-5) and pinned to the single admin
 * user by BT_MCP_Capabilities::check_call().
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus object-level
 * current_user_can() checks. Helpers come from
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
 * Resolve the template id argument (`id`, with `template_id` accepted).
 *
 * @param array $args Tool arguments.
 * @return string|WP_Error
 */
function bt_mcp_appearance_template_id( $args ) {
	$has_id   = array_key_exists( 'id', $args ) && '' !== $args['id'];
	$has_long = array_key_exists( 'template_id', $args ) && '' !== $args['template_id'];

	if ( $has_id && $has_long && (string) $args['id'] !== (string) $args['template_id'] ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'id and template_id disagree. Send one of them.', array( 'status' => 400 ) );
	}
	if ( ! $has_id && ! $has_long ) {
		return new WP_Error( 'bt_mcp_missing_args', 'id is required, in the form "theme-slug//template-slug" (see wp_list_templates).', array( 'status' => 400 ) );
	}

	$id = trim( (string) ( $has_id ? $args['id'] : $args['template_id'] ) );
	if ( ! preg_match( '/^[A-Za-z0-9_-]+\/\/[A-Za-z0-9_-]+$/', $id ) ) {
		return new WP_Error( 'bt_mcp_invalid_id', 'Invalid id "' . $id . '". Expected theme-slug//template-slug (letters, digits, hyphen and underscore in each part).', array( 'status' => 400 ) );
	}
	return $id;
}

/**
 * Resolve the template type argument to a post type.
 *
 * @param array $args Tool arguments.
 * @return string|WP_Error `wp_template` or `wp_template_part`.
 */
function bt_mcp_appearance_template_type( $args ) {
	$raw = isset( $args['type'] ) && '' !== $args['type'] ? $args['type'] : 'template';
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'type must be "template" or "template_part".', array( 'status' => 400 ) );
	}
	$map = array(
		'template'        => 'wp_template',
		'wp_template'     => 'wp_template',
		'template_part'   => 'wp_template_part',
		'wp_template_part' => 'wp_template_part',
	);
	$key = strtolower( trim( $raw ) );
	if ( ! isset( $map[ $key ] ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'Unknown type "' . $raw . '". Use "template" (default) or "template_part".', array( 'status' => 400 ) );
	}
	return $map[ $key ];
}

/**
 * Shape a block template for output.
 *
 * @param WP_Block_Template $template Template object.
 * @param bool              $with_content Include the block markup.
 * @return array
 */
function bt_mcp_appearance_template_shape( $template, $with_content = false ) {
	$out = array(
		'id'             => (string) $template->id,
		'slug'           => (string) $template->slug,
		'theme'          => (string) $template->theme,
		'title'          => (string) $template->title,
		'description'    => (string) $template->description,
		'type'           => (string) $template->type,
		'area'           => isset( $template->area ) ? (string) $template->area : '',
		'status'         => isset( $template->status ) ? (string) $template->status : '',
		'has_theme_file' => ! empty( $template->has_theme_file ),
		'is_custom'      => ! empty( $template->is_custom ),
		'wp_id'          => isset( $template->wp_id ) ? (int) $template->wp_id : 0,
		'length'         => isset( $template->content ) ? strlen( (string) $template->content ) : 0,
	);
	if ( $with_content ) {
		$out['content'] = (string) $template->content;
	}
	return $out;
}

/**
 * One block template or template part.
 *
 * Args: id (or template_id), type (template|template_part).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_template( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_template' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'id', 'template_id', 'type' ), 'wp_get_template' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$block = bt_mcp_appearance_require_block_theme( 'Templates and template parts' );
	if ( is_wp_error( $block ) ) {
		return $block;
	}

	$id   = bt_mcp_appearance_template_id( $args );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	$type = bt_mcp_appearance_template_type( $args );
	if ( is_wp_error( $type ) ) {
		return $type;
	}

	$template = get_block_template( $id, $type );
	if ( ! $template || empty( $template->id ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'No ' . ( 'wp_template_part' === $type ? 'template part' : 'template' ) . ' with id "' . $id . '". Use wp_list_templates with type "' . ( 'wp_template_part' === $type ? 'template_part' : 'template' ) . '".', array( 'status' => 404 ) );
	}

	return bt_mcp_appearance_template_shape( $template, true );
}

/**
 * List block templates and/or template parts.
 *
 * Args: type (template|template_part|all).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_templates( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_templates' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'type' ), 'wp_list_templates' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$block = bt_mcp_appearance_require_block_theme( 'Templates and template parts' );
	if ( is_wp_error( $block ) ) {
		return $block;
	}

	$raw  = isset( $args['type'] ) && '' !== $args['type'] ? strtolower( trim( (string) $args['type'] ) ) : 'template';
	$both = in_array( $raw, array( 'all', 'both' ), true );
	if ( ! $both && ! in_array( $raw, array( 'template', 'template_part' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'Unknown type "' . $raw . '". Use "template" (default), "template_part" or "all".', array( 'status' => 400 ) );
	}

	$types = $both ? array( 'wp_template', 'wp_template_part' ) : array( 'wp_template' === $raw || 'template' === $raw ? 'wp_template' : 'wp_template_part' );
	$items = array();
	foreach ( $types as $post_type ) {
		foreach ( (array) get_block_templates( array(), $post_type ) as $template ) {
			$row = bt_mcp_appearance_template_shape( $template );
			$row['type'] = 'wp_template_part' === $post_type ? 'template_part' : 'template';
			$items[]     = $row;
		}
	}

	return array(
		'count'     => count( $items ),
		'templates' => $items,
		'stylesheet' => (string) get_stylesheet(),
	);
}

/**
 * Replace the block markup of a customised template or template part.
 *
 * Args: id (or template_id), type, content (required), title (optional).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_template( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_template' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'id', 'template_id', 'type', 'content', 'title' ), 'wp_update_template' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! array_key_exists( 'content', $args ) || ! is_string( $args['content'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'content (the full block markup, as a string) is required. Read the current markup with wp_get_template first: it is replaced entirely.', array( 'status' => 400 ) );
	}

	$block = bt_mcp_appearance_require_block_theme( 'Templates and template parts' );
	if ( is_wp_error( $block ) ) {
		return $block;
	}
	$id = bt_mcp_appearance_template_id( $args );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	$type = bt_mcp_appearance_template_type( $args );
	if ( is_wp_error( $type ) ) {
		return $type;
	}

	$content = $args['content']; // Already JSON-decoded: do not wp_unslash() again.
	if ( strlen( $content ) > BT_MCP_APPEARANCE_MAX_CONTENT_BYTES ) {
		return new WP_Error( 'bt_mcp_content_too_large', 'content is ' . strlen( $content ) . ' bytes; the limit is ' . BT_MCP_APPEARANCE_MAX_CONTENT_BYTES . '.', array( 'status' => 413 ) );
	}

	$template = get_block_template( $id, $type );
	if ( ! $template || empty( $template->id ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'No template with id "' . $id . '". Use wp_list_templates.', array( 'status' => 404 ) );
	}
	if ( empty( $template->wp_id ) ) {
		return new WP_Error(
			'bt_mcp_not_customized',
			'"' . $id . '" comes straight from the theme\'s files and has no customised copy yet. Customise it once in the Site Editor (or duplicate it in wp-admin) so WordPress owns a copy, then update that copy here. Creating the customised copy from this tool is not supported.',
			array( 'status' => 409 )
		);
	}

	$post_id = (int) $template->wp_id;
	if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this template.', array( 'status' => 403 ) );
	}

	$before = get_post( $post_id );
	if ( ! $before || 'wp_template' !== $before->post_type && 'wp_template_part' !== $before->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'The stored template record ' . $post_id . ' is missing or not a template.', array( 'status' => 404 ) );
	}

	$before_content = (string) $before->post_content;
	$before_title   = (string) $before->post_title;
	$postarr        = array(
		'ID'           => $post_id,
		'post_content' => wp_slash( $content ),
	);
	if ( isset( $args['title'] ) && '' !== $args['title'] ) {
		if ( ! is_string( $args['title'] ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'title must be a string.', array( 'status' => 400 ) );
		}
		$postarr['post_title'] = sanitize_text_field( $args['title'] );
	}

	$undo = array(
		'action'  => 'template_restore',
		'post_id' => $post_id,
		'content' => $before_content,
	);
	if ( array_key_exists( 'post_title', $postarr ) ) {
		$undo['title'] = $before_title;
	}
	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_update_template',
		$undo,
		array( 'target' => (string) $template->id, 'needs_second' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return new WP_Error( 'bt_mcp_update_failed', wp_strip_all_tags( (string) $updated->get_error_message() ), array( 'status' => 500 ) );
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );

	$after  = get_post( $post_id );
	$now    = $after ? (string) $after->post_content : '';
	$title  = $after ? (string) $after->post_title : '';
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}

	return array_merge(
		array(
			'id'              => (string) $template->id,
			'wp_id'           => $post_id,
			'type'            => 'wp_template_part' === $type ? 'template_part' : 'template',
			'previous_length' => strlen( $before_content ),
			'length'          => strlen( $now ),
			'changed'         => $now !== $before_content || $title !== $before_title,
			// Stored-vs-sent: core may filter the markup (kses) or a hook may rewrite it.
			'verified'        => ( $now === $content ) && ( ! isset( $postarr['post_title'] ) || ( $after && (string) $after->post_title === (string) $postarr['post_title'] ) ),
			// Full pre-write markup, so a bad write can be undone with this tool alone.
			'previous'        => $before_content,
		),
		$health
	);
}

/**
 * Discover the user's global-styles post id for the active theme.
 *
 * @return int|WP_Error
 */
function bt_mcp_appearance_global_styles_id() {
	$stylesheet = (string) get_stylesheet();

	$data = bt_mcp_appearance_rest( 'GET', '/wp/v2/global-styles/themes/' . $stylesheet );
	if ( ! is_wp_error( $data ) && ! empty( $data['id'] ) ) {
		return (int) $data['id'];
	}

	// Fallback: WordPress names the user global-styles post after the stylesheet.
	$found = get_posts(
		array(
			'post_type'      => 'wp_global_styles',
			'post_status'    => 'publish',
			'name'           => 'wp-global-styles-' . $stylesheet,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		)
	);
	if ( $found ) {
		return (int) $found[0];
	}

	return new WP_Error(
		'bt_mcp_global_styles_missing',
		'Could not find the global styles record for "' . $stylesheet . '". This needs WordPress 6.1 or later with an active block theme.',
		array( 'status' => 404 )
	);
}

/**
 * Read the stored global styles (theme.json user overrides).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_global_styles( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_global_styles' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_get_global_styles' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$block = bt_mcp_appearance_require_block_theme( 'Global styles' );
	if ( is_wp_error( $block ) ) {
		return $block;
	}

	$id = bt_mcp_appearance_global_styles_id();
	if ( is_wp_error( $id ) ) {
		return $id;
	}

	$data = bt_mcp_appearance_rest( 'GET', '/wp/v2/global-styles/' . $id, array( 'context' => 'edit' ) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	return array(
		'id'         => (int) $id,
		'stylesheet' => (string) get_stylesheet(),
		'title'      => isset( $data['title'] ) ? ( is_array( $data['title'] ) ? (string) ( $data['title']['raw'] ?? '' ) : (string) $data['title'] ) : '',
		'settings'   => isset( $data['settings'] ) ? $data['settings'] : new stdClass(),
		'styles'     => isset( $data['styles'] ) ? $data['styles'] : new stdClass(),
	);
}

/**
 * Deep merge a patch over the stored global styles (the `merge` flag).
 *
 * Lists are replaced whole, as WP_Theme_JSON does: only maps are merged.
 *
 * @param array $current Stored value.
 * @param array $patch   Value sent by the caller.
 * @return array
 */
function bt_mcp_appearance_deep_merge( $current, $patch ) {
	foreach ( $patch as $key => $value ) {
		if ( is_array( $value ) && isset( $current[ $key ] ) && is_array( $current[ $key ] ) && ! array_key_exists( 0, $value ) ) {
			$current[ $key ] = bt_mcp_appearance_deep_merge( $current[ $key ], $value );
		} else {
			$current[ $key ] = $value;
		}
	}
	return $current;
}

/**
 * Write the stored global styles (theme.json user overrides).
 *
 * Args: styles, settings (at least one), merge (default false = replace).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_global_styles( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_global_styles' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'styles', 'settings', 'merge' ), 'wp_update_global_styles' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$has_styles   = array_key_exists( 'styles', $args );
	$has_settings = array_key_exists( 'settings', $args );
	if ( ! $has_styles && ! $has_settings ) {
		return new WP_Error( 'bt_mcp_missing_args', 'At least one of styles or settings is required (theme.json objects). Read the current values with wp_get_global_styles.', array( 'status' => 400 ) );
	}
	foreach ( array( 'styles', 'settings' ) as $field ) {
		if ( array_key_exists( $field, $args ) && ! is_array( $args[ $field ] ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', $field . ' must be an object (a decoded theme.json ' . $field . ' map).', array( 'status' => 400 ) );
		}
	}

	$block = bt_mcp_appearance_require_block_theme( 'Global styles' );
	if ( is_wp_error( $block ) ) {
		return $block;
	}
	$id = bt_mcp_appearance_global_styles_id();
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'edit_post', $id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit global styles.', array( 'status' => 403 ) );
	}

	$merge  = bt_mcp_appearance_flag( $args, 'merge', false );
	$before = bt_mcp_appearance_rest( 'GET', '/wp/v2/global-styles/' . $id, array( 'context' => 'edit' ) );
	if ( is_wp_error( $before ) ) {
		return $before;
	}

	$body = array(
		'styles'   => isset( $before['styles'] ) && is_array( $before['styles'] ) ? $before['styles'] : array(),
		'settings' => isset( $before['settings'] ) && is_array( $before['settings'] ) ? $before['settings'] : array(),
	);

	if ( $has_styles ) {
		$sent = $args['styles']; // Already JSON-decoded: do not wp_unslash() again.
		if ( strlen( (string) wp_json_encode( $sent ) ) > BT_MCP_APPEARANCE_MAX_CONTENT_BYTES ) {
			return new WP_Error( 'bt_mcp_content_too_large', 'styles serialises to more than ' . BT_MCP_APPEARANCE_MAX_CONTENT_BYTES . ' bytes.', array( 'status' => 413 ) );
		}
		$body['styles'] = $merge ? bt_mcp_appearance_deep_merge( $body['styles'], $sent ) : $sent;
	}
	if ( $has_settings ) {
		$sent = $args['settings'];
		if ( strlen( (string) wp_json_encode( $sent ) ) > BT_MCP_APPEARANCE_MAX_CONTENT_BYTES ) {
			return new WP_Error( 'bt_mcp_content_too_large', 'settings serialises to more than ' . BT_MCP_APPEARANCE_MAX_CONTENT_BYTES . ' bytes.', array( 'status' => 413 ) );
		}
		$body['settings'] = $merge ? bt_mcp_appearance_deep_merge( $body['settings'], $sent ) : $sent;
	}

	$raw_before     = get_post( $id );
	$content_before = $raw_before ? (string) $raw_before->post_content : '';
	$guard          = BT_MCP_Change_Guard::begin_change(
		'wp_update_global_styles',
		array(
			'action'  => 'global_styles_restore',
			'post_id' => (int) $id,
			'content' => $content_before,
		),
		array( 'target' => 'global_styles:' . (int) $id, 'needs_second' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$saved = bt_mcp_appearance_rest(
		'POST',
		'/wp/v2/global-styles/' . $id,
		array(
			'styles'   => $body['styles'] ? $body['styles'] : new stdClass(),
			'settings' => $body['settings'] ? $body['settings'] : new stdClass(),
		)
	);
	if ( is_wp_error( $saved ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return $saved;
	}
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}

	$after = bt_mcp_appearance_rest( 'GET', '/wp/v2/global-styles/' . $id, array( 'context' => 'edit' ) );
	if ( is_wp_error( $after ) ) {
		return $after;
	}

	return array_merge(
		array(
			'id'         => (int) $id,
			'stylesheet' => (string) get_stylesheet(),
			'merge'      => $merge,
			'settings'   => isset( $after['settings'] ) ? $after['settings'] : new stdClass(),
			'styles'     => isset( $after['styles'] ) ? $after['styles'] : new stdClass(),
			'changed'    => wp_json_encode( isset( $before['styles'] ) ? $before['styles'] : array() ) !== wp_json_encode( isset( $after['styles'] ) ? $after['styles'] : array() )
				|| wp_json_encode( isset( $before['settings'] ) ? $before['settings'] : array() ) !== wp_json_encode( isset( $after['settings'] ) ? $after['settings'] : array() ),		// The full stored object before this write (Smart Mode spec 5.2).
			'previous'   => array(
				'settings' => isset( $before['settings'] ) ? $before['settings'] : new stdClass(),
				'styles'   => isset( $before['styles'] ) ? $before['styles'] : new stdClass(),
			),
		),
		$health
	);
}
