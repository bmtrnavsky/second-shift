<?php
/**
 * BT-MCP Additional CSS handlers (2 tools, 1 dangerous): wp_get_custom_css,
 * wp_update_custom_css.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/appearance/class-get-custom-css.php — reading any
 * installed theme's Additional CSS with `active` and `post_id`, and the refusal
 * for a theme folder that is not installed.
 * easy-mcp-ai/includes/tools/appearance/class-update-custom-css.php — the
 * replace/append modes, active-theme-only writes, the `edit_css` capability
 * (super-admin-only on multisite, as in the Customizer), the literal `</style`
 * refusal, and the post_id/revision_id/length read-back.
 * easy-mcp-ai/includes/tools/appearance/class-customizer-settings.php — the
 * DAILY reminder that Additional CSS is a custom_css post, not a theme mod.
 *
 * Rewritten, not copied: the draft called wp_update_custom_css_post() with the
 * caller's string and no filtering at all. Core prints Additional CSS inside a
 * <style> element on every page and core's own save path does NOT sanitize — the
 * Customizer's WP_Customize_Custom_CSS_Setting does. So the draft was a stored
 * XSS primitive for any user with edit_css: send `</style><script>...` and it
 * executes for every visitor. This port applies the Customizer setting's own
 * rule (WP_Customize_Custom_CSS_Setting::validate): it refuses a closing
 * `</style` tag anywhere and a partial one (`<`, `</`, ... `</style`) at the
 * end, where a later append could complete it. Inside a <style> element
 * nothing else can break out, so the CSS is then stored byte-for-byte, with
 * no kses pass: wp_filter_nohtml_kses() expects slashed input, and on raw CSS
 * it ate the backslash of escapes such as content: "\201C", slashed every
 * quote and entity-encoded `>` combinators, so every save (and every undo
 * replay of a captured before-state) corrupted the stylesheet. It also stops
 * double-unslashing the CSS (the draft's wp_unslash() did the same), adds a
 * 256 KB cap checked before the write, supports `append`, refuses a stylesheet
 * other than the active one instead of silently writing the active theme, and
 * returns what was stored rather than a bare `updated: true`.
 *
 * Danger: wp_update_custom_css replaces CSS that is printed on every page of the
 * site for every visitor; `mode: replace` with an empty string removes all
 * Additional CSS. It is catalog-dangerous (D-5) and pinned to the single admin
 * user by BT_MCP_Capabilities::check_call(); gate 2 is edit_css, which is
 * narrower than the catalog's gate-1 edit_theme_options.
 *
 * Helpers come from class-bt-mcp-handlers-appearance.php, which this file
 * require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-appearance.php';

if ( ! defined( 'BT_MCP_APPEARANCE_MAX_CSS_BYTES' ) ) {
	define( 'BT_MCP_APPEARANCE_MAX_CSS_BYTES', 262144 );
}

/**
 * Additional CSS for a theme: any installed theme on read.
 *
 * Args: stylesheet (optional, defaults to the active theme).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_custom_css( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_custom_css' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'stylesheet' ), 'wp_get_custom_css' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$active     = (string) get_stylesheet();
	$stylesheet = $active;
	if ( isset( $args['stylesheet'] ) && '' !== $args['stylesheet'] ) {
		$theme = bt_mcp_appearance_theme( $args['stylesheet'] );
		if ( is_wp_error( $theme ) ) {
			return $theme;
		}
		$stylesheet = (string) $theme->get_stylesheet();
	}

	$post = wp_get_custom_css_post( $stylesheet );
	$css  = (string) wp_get_custom_css( $stylesheet );

	return array(
		'stylesheet' => $stylesheet,
		'active'     => $stylesheet === $active,
		'css'        => $css,
		'length'     => strlen( $css ),
		'post_id'    => $post ? (int) $post->ID : null,
	);
}

/**
 * Replace or append the active theme's Additional CSS.
 *
 * Args: css (required), mode (replace|append), stylesheet (active only).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_custom_css( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_custom_css' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'css', 'mode', 'stylesheet' ), 'wp_update_custom_css' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! array_key_exists( 'css', $args ) || ! is_string( $args['css'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'css (a string) is required. Send an empty string with mode "replace" to remove all Additional CSS.', array( 'status' => 400 ) );
	}

	$mode = 'replace';
	if ( isset( $args['mode'] ) && '' !== $args['mode'] ) {
		$mode = is_string( $args['mode'] ) ? strtolower( trim( $args['mode'] ) ) : '';
		if ( ! in_array( $mode, array( 'replace', 'append' ), true ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'Invalid mode. Use "replace" (overwrite everything) or "append".', array( 'status' => 400 ) );
		}
	}

	$active = (string) get_stylesheet();
	if ( isset( $args['stylesheet'] ) && '' !== $args['stylesheet'] ) {
		$requested = is_string( $args['stylesheet'] ) ? trim( $args['stylesheet'] ) : '';
		if ( $requested !== $active ) {
			return new WP_Error(
				'bt_mcp_invalid_arg',
				'Only the active theme\'s Additional CSS can be changed ("' . $active . '"), as in the Customizer. wp_get_custom_css reads any installed theme.',
				array( 'status' => 400 )
			);
		}
	}

	// Gate 2: WordPress core requires edit_css for the Additional CSS control.
	if ( ! current_user_can( 'edit_css' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit Additional CSS (the edit_css capability is required; on multisite only super admins have it).', array( 'status' => 403 ) );
	}

	$css = $args['css']; // Already JSON-decoded: do not wp_unslash() again.
	if ( strlen( $css ) > BT_MCP_APPEARANCE_MAX_CSS_BYTES ) {
		return new WP_Error( 'bt_mcp_css_too_large', 'css is ' . strlen( $css ) . ' bytes; the limit is ' . BT_MCP_APPEARANCE_MAX_CSS_BYTES . '.', array( 'status' => 413 ) );
	}
	$markup = bt_mcp_appearance_css_style_close( $css );
	if ( '' !== $markup ) {
		return new WP_Error( 'bt_mcp_css_style_tag', 'css contains "' . $markup . '", which would end (or, once more CSS is appended, could end) the <style> element WordPress prints it inside. Remove it; nothing was saved.', array( 'status' => 400 ) );
	}

	// Stored exactly as sent (byte-identical, so an undo replay of a captured
	// before-state restores it exactly). Raw post_content, not the filtered
	// wp_get_custom_css(), so a filter's output is never baked in.
	$before = bt_mcp_appearance_css_raw( $active );
	$target = $css;
	if ( 'append' === $mode && '' !== $before ) {
		$target = rtrim( $before ) . "\n" . $css;
	}
	if ( strlen( $target ) > BT_MCP_APPEARANCE_MAX_CSS_BYTES ) {
		return new WP_Error( 'bt_mcp_css_too_large', 'The stored Additional CSS would grow to ' . strlen( $target ) . ' bytes; the limit is ' . BT_MCP_APPEARANCE_MAX_CSS_BYTES . '. Shorten it or use mode "replace".', array( 'status' => 413 ) );
	}

	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_update_custom_css',
		array(
			'action'     => 'custom_css_restore',
			'stylesheet' => $active,
			'css'        => $before,
		),
		array( 'target' => $active, 'needs_second' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$saved = wp_update_custom_css_post( $target, array( 'stylesheet' => $active ) );
	if ( is_wp_error( $saved ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return $saved;
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );

	$stored      = bt_mcp_appearance_css_raw( $active );
	$revision_id = null;
	if ( function_exists( 'wp_get_latest_revision_id_and_total_count' ) && $saved instanceof WP_Post ) {
		$revisions = wp_get_latest_revision_id_and_total_count( (int) $saved->ID );
		if ( is_array( $revisions ) && ! empty( $revisions['latest_id'] ) ) {
			$revision_id = (int) $revisions['latest_id'];
		}
	}
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}

	return array_merge(
		array(
			'stylesheet'  => $active,
			'mode'        => $mode,
			'post_id'     => $saved instanceof WP_Post ? (int) $saved->ID : 0,
			'revision_id' => $revision_id,
			'length'      => strlen( $stored ),
			'changed'     => $stored !== $before,
			// The prior CSS text (Smart Mode spec 5.2); revision_id is this save's revision.
			'previous'    => array(
				'css'         => $before,
				'revision_id' => $revision_id,
			),
		),
		$health
	);
}

/**
 * The stored (unfiltered) Additional CSS of a theme: the custom_css post's
 * post_content, '' when there is none.
 *
 * @param string $stylesheet Theme stylesheet.
 * @return string
 */
function bt_mcp_appearance_css_raw( $stylesheet ) {
	$post = function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( $stylesheet ) : null;
	return $post ? (string) $post->post_content : '';
}

/**
 * Core's Customizer rule for CSS printed inside a <style> element
 * (WP_Customize_Custom_CSS_Setting::validate): a `</style` followed by
 * whitespace, `/` or `>`, or a partial `</style` prefix at the very end.
 *
 * @param string $css CSS.
 * @return string The offending markup, '' when the CSS is acceptable.
 */
function bt_mcp_appearance_css_style_close( $css ) {
	$length = strlen( $css );
	for ( $at = strcspn( $css, '<' ); $at < $length; $at += strcspn( $css, '<', ++$at ) ) {
		$remaining = $length - $at;
		if ( 0 !== substr_compare( $css, '</style', $at, min( 7, $remaining ), true ) ) {
			continue;
		}
		if ( $remaining < 8 ) {
			return substr( $css, $at );
		}
		if ( 1 === strspn( $css, " \t\f\r\n/>", $at + 7, 1 ) ) {
			return substr( $css, $at, 8 );
		}
	}
	return '';
}
