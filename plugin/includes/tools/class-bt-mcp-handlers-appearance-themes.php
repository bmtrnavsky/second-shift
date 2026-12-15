<?php
/**
 * BT-MCP theme handlers (4 tools, 2 dangerous): wp_get_active_theme,
 * wp_list_themes, wp_switch_theme, wp_update_theme.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/themes/class-get-active-theme.php — the fields a
 * caller needs about the active theme (stylesheet, name, version, author,
 * description) instead of the draft's four-key subset.
 * easy-mcp-ai/includes/tools/themes/class-list-themes.php — one row per theme
 * with status and the stored update offer (`update`, `new_version`), read from
 * WordPress's own update transient rather than contacting wordpress.org.
 * easy-mcp-ai/includes/tools/themes/class-switch-theme.php — the preflight that
 * makes activation safe: validate_file(), theme->exists(), theme->is_allowed()
 * on multisite, theme->errors() for a broken theme or a missing parent, and
 * validate_theme_requirements() for the Requires WP / Requires PHP headers; plus
 * the previous/name/version/changed read-back and `changed: false` when the
 * theme was already active.
 * easy-mcp-ai/includes/tools/themes/class-update-theme.php — the upgrader shape:
 * load the admin upgrader, refuse when WordPress would need FTP/SSH credentials,
 * run bulk_upgrade() for one theme, read the skin's log back (last 20 lines,
 * every URL cut to its host because package URLs can carry licence keys), and
 * report old/new version. `version` (reinstall an arbitrary wordpress.org
 * version) is NOT ported: it is an extra package-URL path (PORT-PLAN P-14) and
 * is refused by name.
 * royal-mcp/includes/MCP/Server.php — the wp_update_theme reference set
 * (update_themes capability, active theme reported, not switched).
 *
 * Rewritten, not copied: the draft ran the upgrader with a bare
 * WP_Upgrader_Skin(), which echoes its progress straight to output and would
 * have corrupted the JSON-RPC response with HTML; this uses
 * WP_Ajax_Upgrader_Skin (buffers its log, collects errors) and returns the log.
 * The draft's `require_once ABSPATH . 'wp-admin/...'` was guarded by
 * function_exists( 'get_theme_updates' ), which is defined by a different file
 * than the upgrader classes, so the guard could skip a file the code then used;
 * every include is now checked by file_exists and the class is verified. The
 * draft also defaulted a missing `stylesheet` to the ACTIVE theme, so an
 * argument-less call silently updated whatever was live: stylesheet is required
 * now. sanitize_key() (which strips dots and uppercase) is replaced by
 * validate_file() plus a character check, and no update runs without a stored
 * WordPress update offer, so this tool makes no outbound request of its own
 * (PORT-PLAN section 7 stop condition 5).
 *
 * Danger: wp_switch_theme changes the site's entire appearance for every
 * visitor and can leave the site unstyled if the target theme is broken (the
 * preflight is what prevents that); revert with the returned `previous`.
 * wp_update_theme replaces theme files on disk through the core upgrader;
 * while it runs, WordPress puts the site in maintenance mode, and a failed
 * update can leave the theme directory half-written (the upgrader rolls back,
 * but there is no BT-MCP-level backup). Both are catalog-dangerous and pinned to
 * the single admin user by BT_MCP_Capabilities::check_call().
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
require_once __DIR__ . '/class-bt-mcp-handlers-snapshots.php';

/**
 * Details of the active theme.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_active_theme( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_active_theme' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_get_active_theme' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$theme = wp_get_theme();
	if ( ! $theme->exists() ) {
		return new WP_Error( 'bt_mcp_not_found', 'The active theme could not be read from disk.', array( 'status' => 500 ) );
	}

	$shaped                  = bt_mcp_appearance_theme_shape( $theme, true );
	$shaped['description']   = wp_strip_all_tags( (string) $theme->get( 'Description' ) );
	$shaped['theme_root']    = (string) $theme->get_theme_root();
	$shaped['template_file'] = (string) $theme->get( 'Template' );

	return $shaped;
}

/**
 * All installed themes with status and the stored update offer.
 *
 * Args: none. `skip_update_check` is refused: this tool never contacts
 * wordpress.org (PORT-PLAN section 7 stop condition 5), so the argument would
 * promise a network check it does not perform.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_themes( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_themes' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array(), 'wp_list_themes' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$active  = (string) get_stylesheet();
	$offers  = array();
	$stored  = get_site_transient( 'update_themes' );
	$has_data = is_object( $stored );
	if ( $has_data ) {
		if ( isset( $stored->response ) && is_array( $stored->response ) ) {
			$offers = $stored->response;
		}
		if ( isset( $stored->no_update ) && is_array( $stored->no_update ) ) {
			$offers += $stored->no_update;
		}
	}

	$items = array();
	foreach ( wp_get_themes() as $stylesheet => $theme ) {
		$item = bt_mcp_appearance_theme_shape( $theme, $stylesheet === $active );

		$offer = isset( $offers[ $stylesheet ] ) && is_array( $offers[ $stylesheet ] ) ? $offers[ $stylesheet ] : null;
		$newer = $offer && ! empty( $offer['new_version'] ) && version_compare( (string) $offer['new_version'], $item['version'], '>' );

		$item['update']        = $newer ? 'available' : ( $has_data ? 'none' : 'unknown' );
		$item['new_version']   = $newer ? (string) $offer['new_version'] : null;
		$item['package_host']  = ( $newer && ! empty( $offer['package'] ) ) ? (string) wp_parse_url( (string) $offer['package'], PHP_URL_HOST ) : null;

		if ( $newer && ! empty( $offer['requires'] ) ) {
			$item['update_requires'] = (string) $offer['requires'];
		}
		if ( $newer && ! empty( $offer['requires_php'] ) ) {
			$item['update_requires_php'] = (string) $offer['requires_php'];
		}

		$items[] = $item;
	}

	$out = array(
		'themes'    => $items,
		'total'     => count( $items ),
		'stylesheet' => $active,
		'update_data' => $has_data ? 'stored' : 'missing',
	);
	if ( ! $has_data ) {
		$out['notice'] = 'WordPress has no stored theme update data yet, so no row reports update_available. Open Dashboard -> Updates once (or let the daily cron run) to populate it; this tool does not contact wordpress.org.';
	}
	return $out;
}

/**
 * Activate an installed theme.
 *
 * Args: stylesheet (required).
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_switch_theme( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_switch_theme' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'stylesheet' ), 'wp_switch_theme' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( empty( $args['stylesheet'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'stylesheet is required (the theme folder name from wp_list_themes).', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'switch_themes' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot switch themes.', array( 'status' => 403 ) );
	}

	$theme = bt_mcp_appearance_theme( $args['stylesheet'] );
	if ( is_wp_error( $theme ) ) {
		return $theme;
	}
	$stylesheet = (string) $theme->get_stylesheet();

	if ( method_exists( $theme, 'is_allowed' ) && ! $theme->is_allowed() ) {
		return new WP_Error( 'bt_mcp_theme_not_allowed', 'Theme "' . $stylesheet . '" is not enabled for this site. A network administrator must enable it under Network Admin -> Themes first.', array( 'status' => 403 ) );
	}

	$errors = $theme->errors();
	if ( $errors ) {
		return new WP_Error( 'bt_mcp_broken_theme', 'Theme "' . $stylesheet . '" is broken and cannot be activated: ' . wp_strip_all_tags( (string) $errors->get_error_message() ), array( 'status' => 409 ) );
	}

	if ( $theme->get_template() !== $stylesheet ) {
		$parent = $theme->parent();
		if ( ! $parent || $parent->errors() ) {
			return new WP_Error( 'bt_mcp_broken_theme', 'Theme "' . $stylesheet . '" is a child theme whose parent ("' . $theme->get_template() . '") is missing or broken, so it cannot be activated.', array( 'status' => 409 ) );
		}
	}

	$requirements = true;
	if ( ! function_exists( 'validate_theme_requirements' ) ) {
		require_once ABSPATH . 'wp-admin/includes/theme.php';
	}
	if ( function_exists( 'validate_theme_requirements' ) ) {
		$requirements = validate_theme_requirements( $stylesheet );
	}
	if ( is_wp_error( $requirements ) ) {
		return new WP_Error( 'bt_mcp_theme_requirements', wp_strip_all_tags( (string) $requirements->get_error_message() ), array( 'status' => 409 ) );
	}

	$previous = wp_get_theme();
	$before   = $previous->exists() ? (string) $previous->get_stylesheet() : '';
	$changed  = $before !== $stylesheet;

	if ( $changed ) {
		switch_theme( $stylesheet );
	}

	$active = wp_get_theme();
	if ( $changed && $active->get_stylesheet() !== $stylesheet ) {
		return new WP_Error( 'bt_mcp_switch_failed', 'WordPress did not activate "' . $stylesheet . '"; the active theme is still "' . $active->get_stylesheet() . '".', array( 'status' => 500 ) );
	}

	$out              = bt_mcp_appearance_theme_shape( $active, true );
	$out['changed']   = $changed;
	$out['previous']  = array(
		'stylesheet' => $before,
		'name'       => $previous->exists() ? (string) $previous->get( 'Name' ) : '',
	);
	return $out;
}

/**
 * Update one installed theme to the version WordPress already offers for it.
 *
 * Args: stylesheet (required). Never contacts wordpress.org: it acts on the
 * stored update transient, so a site with no update data gets a refusal that
 * says so.
 *
 * @param array $args Tool arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_theme( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_theme' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_appearance_reject_unknown_args( $args, array( 'stylesheet' ), 'wp_update_theme' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( empty( $args['stylesheet'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'stylesheet is required (the theme folder name from wp_list_themes). Refusing to guess the active theme.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'update_themes' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot update themes.', array( 'status' => 403 ) );
	}

	$theme = bt_mcp_appearance_theme( $args['stylesheet'] );
	if ( is_wp_error( $theme ) ) {
		return $theme;
	}
	$stylesheet = (string) $theme->get_stylesheet();
	$name       = (string) $theme->get( 'Name' );
	$old        = (string) $theme->get( 'Version' );

	if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'theme_update' ) ) {
		return new WP_Error( 'bt_mcp_file_mods_disabled', 'File modifications are disabled on this site (DISALLOW_FILE_MODS), so themes cannot be updated here.', array( 'status' => 403 ) );
	}

	$stored = get_site_transient( 'update_themes' );
	$offer  = ( is_object( $stored ) && isset( $stored->response[ $stylesheet ] ) && is_array( $stored->response[ $stylesheet ] ) )
		? $stored->response[ $stylesheet ]
		: null;
	if ( ! $offer || empty( $offer['new_version'] ) ) {
		return new WP_Error(
			'bt_mcp_no_update',
			'WordPress has no update offer stored for "' . $stylesheet . '" (installed ' . $old . '). Open Dashboard -> Updates once so WordPress checks wordpress.org; this tool does not make that request itself.',
			array( 'status' => 409 )
		);
	}
	$new = (string) $offer['new_version'];
	if ( ! version_compare( $new, $old, '>' ) ) {
		return new WP_Error( 'bt_mcp_no_update', '"' . $stylesheet . '" is already at version ' . $old . '; the stored offer (' . $new . ') is not newer. Nothing was changed.', array( 'status' => 409 ) );
	}

	foreach ( array( 'update.php', 'theme.php', 'file.php', 'class-wp-upgrader.php', 'class-wp-ajax-upgrader-skin.php' ) as $include ) {
		$path = ABSPATH . 'wp-admin/includes/' . $include;
		if ( file_exists( $path ) ) {
			require_once $path;
		}
	}
	if ( ! class_exists( 'Theme_Upgrader' ) || ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
		return new WP_Error( 'bt_mcp_upgrader_unavailable', 'The WordPress theme upgrader classes are not available on this install, so the update cannot run.', array( 'status' => 500 ) );
	}

	if ( function_exists( 'get_filesystem_method' ) ) {
		$method = get_filesystem_method( array(), get_theme_root( $stylesheet ) );
		if ( 'direct' !== $method ) {
			return new WP_Error( 'bt_mcp_filesystem_unavailable', 'WordPress would have to write theme files over ' . strtoupper( (string) $method ) . ' (it has no direct filesystem access), which needs credentials this tool cannot supply. Update the theme in wp-admin instead.', array( 'status' => 409 ) );
		}
	}
	// Before-update snapshot gate: off by default; when on, refuses until a
	// finished snapshot covers this update. Changes nothing either way.
	$snapshot_gate = bt_mcp_snapshot_before_update_gate( 'theme', $stylesheet );
	if ( is_wp_error( $snapshot_gate ) ) {
		return $snapshot_gate;
	}

	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new Theme_Upgrader( $skin );
	$result   = $upgrader->bulk_upgrade( array( $stylesheet ) );

	$messages = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
	$messages = array_slice( bt_mcp_appearance_redact_urls( $messages ), -20 );
	$skin_err = method_exists( $skin, 'get_errors' ) ? $skin->get_errors() : false;

	if ( is_wp_error( $result ) ) {
		return new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 500 ) );
	}
	$single = ( is_array( $result ) && array_key_exists( $stylesheet, $result ) ) ? $result[ $stylesheet ] : false;
	if ( is_wp_error( $single ) ) {
		return new WP_Error( $single->get_error_code(), $single->get_error_message(), array( 'status' => 500 ) );
	}
	// Core's upgrader returns true only for "already up to date"; a real
	// update returns run()'s result array (source, destination, ...).
	if ( true !== $single && ! ( is_array( $single ) && $single ) ) {
		$why = '';
		if ( is_wp_error( $skin_err ) ) {
			$why = ' ' . wp_strip_all_tags( (string) $skin_err->get_error_message() );
		} elseif ( $messages ) {
			$why = ' ' . implode( ' ', array_slice( $messages, -3 ) );
		}
		return new WP_Error( 'bt_mcp_update_failed', 'Theme update failed for "' . $stylesheet . '".' . $why, array( 'status' => 500 ) );
	}

	if ( function_exists( 'wp_clean_themes_cache' ) ) {
		wp_clean_themes_cache();
	}
	$updated = wp_get_theme( $stylesheet );
	$now     = $updated->exists() ? (string) $updated->get( 'Version' ) : '';

	return array(
		'stylesheet'  => $stylesheet,
		'name'        => $name,
		'old_version' => $old,
		'new_version' => $now,
		'changed'     => '' !== $now && $now !== $old,
		'active'      => get_stylesheet() === $stylesheet || get_template() === $stylesheet,
		'messages'    => $messages,
	);
}
