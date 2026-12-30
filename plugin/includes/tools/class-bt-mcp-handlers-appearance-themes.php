<?php
/**
 * BT-MCP theme handlers (5 tools, 3 dangerous): wp_get_active_theme,
 * wp_list_themes, wp_switch_theme, wp_update_theme, wp_install_theme.
 *
 * wp_install_theme installs one theme from WordPress.org by slug and shares
 * the plugin installer's slug, link, filesystem and version helpers. A child
 * theme's parent is named in the preview and its download link is checked
 * before anything is installed; core's parent lookup is pinned to that checked
 * entry. It previews by default and waits for the owner in Safe and Smart.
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
require_once __DIR__ . '/class-bt-mcp-handlers-plugins-install.php';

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
	$guard    = null;

	if ( $changed ) {
		$guard = BT_MCP_Change_Guard::begin_change(
			'wp_switch_theme',
			array(
				'action'     => 'theme_back',
				'stylesheet' => $before,
				'template'   => (string) get_option( 'template', '' ),
			),
			array( 'target' => $stylesheet, 'repair' => true, 'revert_on_timeout' => true )
		);
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}
		switch_theme( $stylesheet );
		BT_MCP_Change_Guard::maybe_kill( 'after_change' );
	}

	$active = wp_get_theme();
	if ( $changed && $active->get_stylesheet() !== $stylesheet ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return new WP_Error( 'bt_mcp_switch_failed', 'WordPress did not activate "' . $stylesheet . '"; the active theme is still "' . $active->get_stylesheet() . '".', array( 'status' => 500 ) );
	}

	$out              = bt_mcp_appearance_theme_shape( $active, true );
	$out['changed']   = $changed;
	$out['previous']  = array(
		'stylesheet' => $before,
		'name'       => $previous->exists() ? (string) $previous->get( 'Name' ) : '',
	);
	if ( $changed ) {
		$health = BT_MCP_Change_Guard::finish_change( $guard );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		$out = array_merge( $out, $health );
	}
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

	$guard = BT_MCP_Change_Guard::begin_update( 'theme', $stylesheet );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$lock_ok = BT_MCP_Change_Guard::ensure_lock();
	if ( is_wp_error( $lock_ok ) ) {
		return $lock_ok;
	}
	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new Theme_Upgrader( $skin );
	$result   = $upgrader->bulk_upgrade( array( $stylesheet ) );
	BT_MCP_Change_Guard::maybe_kill( 'after_swap' );

	$messages = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
	$messages = array_slice( bt_mcp_appearance_redact_urls( $messages ), -20 );
	$skin_err = method_exists( $skin, 'get_errors' ) ? $skin->get_errors() : false;

	if ( is_wp_error( $result ) ) {
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( $result->get_error_code(), $result->get_error_message(), array( 'status' => 500 ) ) );
	}
	$single = ( is_array( $result ) && array_key_exists( $stylesheet, $result ) ) ? $result[ $stylesheet ] : false;
	if ( is_wp_error( $single ) ) {
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( $single->get_error_code(), $single->get_error_message(), array( 'status' => 500 ) ) );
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
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( 'bt_mcp_update_failed', 'Theme update failed for "' . $stylesheet . '".' . $why, array( 'status' => 500 ) ) );
	}

	if ( function_exists( 'wp_clean_themes_cache' ) ) {
		wp_clean_themes_cache();
	}
	$updated = wp_get_theme( $stylesheet );
	$now     = $updated->exists() ? (string) $updated->get( 'Version' ) : '';

	$health = BT_MCP_Change_Guard::finish_update( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge(
		array(
			'stylesheet'  => $stylesheet,
			'name'        => $name,
			'old_version' => $old,
			'new_version' => $now,
			'changed'     => '' !== $now && $now !== $old,
			'active'      => get_stylesheet() === $stylesheet || get_template() === $stylesheet,
			'messages'    => $messages,
		),
		$health
	);
}

/**
 * Whether a theme folder is already installed.
 *
 * @param string $slug Theme slug.
 * @return bool
 */
function bt_mcp_themes_installed( $slug ) {
	$theme = wp_get_theme( $slug );
	return $theme->exists();
}

/**
 * Whether an installed theme is usable (no missing-file or template errors).
 *
 * @param string $slug Theme slug.
 * @return bool
 */
function bt_mcp_themes_usable( $slug ) {
	$theme = wp_get_theme( $slug );
	return $theme->exists() && ! $theme->errors();
}

/**
 * Folder where themes are installed.
 *
 * @return string
 */
function bt_mcp_themes_root() {
	if ( function_exists( 'get_theme_root' ) ) {
		return (string) get_theme_root();
	}
	return ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' ) . '/themes';
}

/**
 * Fetch and validate a theme's WordPress.org directory entry and link.
 *
 * @param string $slug Theme slug.
 * @return array|WP_Error { info, package, requires, requires_php }
 */
function bt_mcp_themes_directory_entry( $slug ) {
	$info = themes_api(
		'theme_information',
		array(
			'slug'   => $slug,
			'fields' => array(
				'sections'        => false,
				'active_installs' => true,
				'last_updated'    => true,
				'template'        => true,
				'parent'          => true,
				'requires'        => true,
				'requires_php'    => true,
				'download_link'   => true,
			),
		)
	);
	if ( is_wp_error( $info ) ) {
		return new WP_Error( 'bt_mcp_not_in_directory', 'WordPress.org did not return a theme for "' . $slug . '": ' . bt_mcp_plugins_safe_text( $info->get_error_message() ) . ' Nothing was installed.', array( 'status' => 404 ) );
	}
	$info    = (object) $info;
	$package = isset( $info->download_link ) ? $info->download_link : '';
	if ( ! isset( $info->slug ) || $slug !== (string) $info->slug || ! bt_mcp_plugins_wporg_package( $package, 'theme' ) ) {
		return new WP_Error( 'bt_mcp_untrusted_package', 'The theme directory did not return a WordPress.org download for "' . $slug . '". Nothing was installed.', array( 'status' => 502 ) );
	}
	$needs_wp  = isset( $info->requires ) && is_scalar( $info->requires ) ? (string) $info->requires : '';
	$needs_php = isset( $info->requires_php ) && is_scalar( $info->requires_php ) ? (string) $info->requires_php : '';
	$versions  = bt_mcp_plugins_versions_ok( $slug, $needs_wp, $needs_php );
	if ( is_wp_error( $versions ) ) {
		return $versions;
	}
	return array(
		'info'         => $info,
		'package'      => $package,
		'requires'     => $needs_wp,
		'requires_php' => $needs_php,
	);
}

/**
 * Parent theme details for a child theme, with its link checked too.
 *
 * @param object $info Theme directory entry.
 * @param string $slug Theme slug.
 * @return array|WP_Error { parent: array|null, entry: object }
 */
function bt_mcp_themes_parent_entry( $info, $slug ) {
	$template = isset( $info->template ) && is_scalar( $info->template ) ? trim( (string) $info->template ) : '';
	if ( '' === $template || $template === $slug ) {
		return array( 'parent' => null );
	}
	$checked = bt_mcp_plugins_slug_arg( array( 'slug' => $template ), 'theme' );
	if ( is_wp_error( $checked ) ) {
		return new WP_Error( 'bt_mcp_untrusted_package', 'The theme directory named an invalid parent theme. Nothing was installed.', array( 'status' => 502 ) );
	}
	$found = bt_mcp_themes_directory_entry( $template );
	if ( is_wp_error( $found ) ) {
		return $found;
	}
	$pinfo = $found['info'];
	return array(
		'parent'  => array(
			'slug'      => $template,
			'name'      => bt_mcp_system_plain_text( isset( $pinfo->name ) ? (string) $pinfo->name : $template, 200 ),
			'version'   => isset( $pinfo->version ) ? (string) $pinfo->version : '',
			'installed' => bt_mcp_themes_usable( $template ),
		),
		'entry'   => $pinfo,
	);
}

/**
 * Preview fields for one theme directory entry.
 *
 * @param string $slug   Theme slug.
 * @param array  $found  Entry from bt_mcp_themes_directory_entry().
 * @param array|null $parent Parent details.
 * @return array
 */
function bt_mcp_themes_install_about( $slug, $found, $parent ) {
	$info = $found['info'];
	return array(
		'slug'            => $slug,
		'name'            => bt_mcp_system_plain_text( isset( $info->name ) ? (string) $info->name : $slug, 200 ),
		'version'         => isset( $info->version ) ? (string) $info->version : '',
		'active_installs' => isset( $info->active_installs ) ? (int) $info->active_installs : null,
		'last_updated'    => isset( $info->last_updated ) ? (string) $info->last_updated : '',
		'requires'        => $found['requires'],
		'requires_php'    => $found['requires_php'],
		'parent'          => $parent,
		'source'          => 'wordpress.org',
	);
}

/**
 * Validate an install call and read the theme directory entries before acting.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_themes_prepare_install( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_install_theme' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_reject_unknown_args( $args, array( 'slug', 'activate', 'dry_run' ), 'wp_install_theme' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$slug = bt_mcp_plugins_slug_arg( $args, 'theme' );
	if ( is_wp_error( $slug ) ) {
		return $slug;
	}
	$activate = isset( $args['activate'] ) && BT_MCP_Risk::truthy( $args['activate'] );
	if ( ! current_user_can( 'install_themes' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot install themes on this site.', array( 'status' => 403 ) );
	}
	if ( $activate && ! current_user_can( 'switch_themes' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot activate themes on this site. Nothing was installed.', array( 'status' => 403 ) );
	}
	if ( bt_mcp_themes_installed( $slug ) ) {
		return new WP_Error( 'bt_mcp_already_installed', '"' . $slug . '" is already installed. Use wp_switch_theme or wp_update_theme. Nothing was changed.', array( 'status' => 409, 'theme' => $slug ) );
	}
	$files = bt_mcp_plugins_files_writable( 'theme_install', bt_mcp_themes_root() );
	if ( is_wp_error( $files ) ) {
		return $files;
	}
	$loaded = bt_mcp_plugins_require_upgrader(
		array( 'theme.php', 'file.php', 'class-wp-upgrader.php', 'class-wp-ajax-upgrader-skin.php' ),
		'themes_api',
		'Theme_Upgrader',
		'The WordPress theme installer is not available here.'
	);
	if ( is_wp_error( $loaded ) ) {
		return $loaded;
	}
	$found = bt_mcp_themes_directory_entry( $slug );
	if ( is_wp_error( $found ) ) {
		return $found;
	}
	$parent = bt_mcp_themes_parent_entry( $found['info'], $slug );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}
	if ( $parent['parent'] && bt_mcp_themes_installed( (string) $parent['parent']['slug'] ) && ! bt_mcp_themes_usable( (string) $parent['parent']['slug'] ) ) {
		return new WP_Error( 'bt_mcp_broken_theme', 'The parent theme "' . $parent['parent']['slug'] . '" is installed but broken. Fix or remove it in wp-admin before installing this child theme. Nothing was installed.', array( 'status' => 409 ) );
	}
	return array(
		'slug'     => $slug,
		'activate' => $activate,
		'found'    => $found,
		'parent'   => $parent,
	);
}

/**
 * Install one theme package through the core upgrader.
 *
 * @param string $slug    Theme slug (for the error message).
 * @param string $package Checked WordPress.org package URL.
 * @return true|WP_Error
 */
function bt_mcp_themes_run_install( $slug, $package ) {
	$ran = bt_mcp_plugins_run_installer( 'Theme_Upgrader', $package );
	if ( function_exists( 'wp_clean_themes_cache' ) ) {
		wp_clean_themes_cache();
	}
	if ( true !== $ran['result'] ) {
		return new WP_Error( 'bt_mcp_install_failed', 'Installing "' . $slug . '" failed: ' . bt_mcp_plugins_safe_text( bt_mcp_plugins_upgrader_why( $ran['result'], $ran['skin_err'] ) ), array( 'status' => 500 ) );
	}
	return true;
}

/**
 * Pin core's parent-theme lookup to the directory entry and download link
 * already checked here, and refuse any parent lookup that was not checked.
 *
 * @param array $parent Parent entry from bt_mcp_themes_parent_entry().
 * @return callable Filter callback for both themes_api and themes_api_result.
 */
function bt_mcp_themes_pin_parent( $parent ) {
	$slug   = ! empty( $parent['parent'] ) ? (string) $parent['parent']['slug'] : '';
	$entry  = isset( $parent['entry'] ) ? $parent['entry'] : null;
	$fields = is_object( $entry ) ? get_object_vars( $entry ) : null;
	return static function ( $result, $action, $args ) use ( $slug, $fields ) {
		if ( 'theme_information' !== $action || ! isset( $args->slug ) ) {
			return $result;
		}
		// A fresh object from the checked snapshot, so another callback cannot
		// change the download link in place.
		if ( '' !== $slug && (string) $args->slug === $slug && is_array( $fields ) ) {
			return (object) $fields;
		}
		return new WP_Error( 'bt_mcp_untrusted_package', 'The theme asked for a parent theme that was not checked.' );
	};
}

/**
 * Refuse an archive whose style.css names a parent theme that was not checked,
 * before core moves the files into the themes folder.
 *
 * @param string $expected Checked parent slug, or '' for a standalone theme.
 * @return callable Filter callback for upgrader_source_selection.
 */
function bt_mcp_themes_archive_guard( $expected ) {
	return static function ( $source ) use ( $expected ) {
		if ( ! is_string( $source ) || ! function_exists( 'get_file_data' ) ) {
			return $source;
		}
		$file = trailingslashit( $source ) . 'style.css';
		if ( ! is_readable( $file ) ) {
			return $source;
		}
		$data     = get_file_data( $file, array( 'Template' => 'Template' ) );
		$template = isset( $data['Template'] ) ? trim( (string) $data['Template'] ) : '';
		if ( '' !== $template && $template !== $expected ) {
			return new WP_Error( 'bt_mcp_untrusted_package', 'The theme archive names a parent theme that was not checked, so nothing was installed.' );
		}
		return $source;
	};
}

/**
 * Remove a theme installed by this call after its parent check failed.
 *
 * @param string $slug Theme slug.
 * @return bool True when WordPress removed the theme folder.
 */
function bt_mcp_themes_remove_child( $slug ) {
	if ( ! function_exists( 'delete_theme' ) ) {
		return false;
	}
	return true === delete_theme( $slug );
}

/**
 * Build the success result for an installed theme.
 *
 * @param string  $slug     Theme slug.
 * @param array   $prepared Output of bt_mcp_themes_prepare_install().
 * @param WP_Theme $theme   Installed theme read back from disk.
 * @return array
 */
function bt_mcp_themes_install_result( $slug, $prepared, $theme ) {
	$about = bt_mcp_themes_install_about( $slug, $prepared['found'], $prepared['parent']['parent'] );
	$out   = array_merge(
		array(
			'dry_run'    => false,
			'installed'  => true,
			'verified'   => true,
			'stylesheet' => (string) $theme->get_stylesheet(),
			'active'     => get_stylesheet() === (string) $theme->get_stylesheet(),
		),
		$about,
		array( 'undo' => 'WordPress has no theme delete tool: switch back with wp_switch_theme, then delete the unused theme in wp-admin.' )
	);
	$out['version'] = (string) $theme->get( 'Version' );
	if ( $out['parent'] ) {
		$out['parent']['installed'] = bt_mcp_themes_usable( (string) $out['parent']['slug'] );
	}
	return $out;
}

/**
 * Switch to a freshly installed theme and keep the previous theme for undo.
 *
 * @param string $slug Theme slug.
 * @param array  $out  Install result.
 * @return array
 */
function bt_mcp_themes_activate_installed( $slug, $out ) {
	$on            = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => $slug ) );
	$out['active'] = get_stylesheet() === $slug;
	if ( is_wp_error( $on ) ) {
		if ( 'bt_mcp_change_reverted' === $on->get_error_code() ) {
			$data = $on->get_error_data();
			$data = is_array( $data ) ? $data : array();
			$data['installed'] = true;
			$data['theme']     = $slug;
			if ( ! empty( $data['still_broken'] ) ) {
				$suffix = ' The theme files were installed; the site still fails, so check it by hand.';
			} elseif ( ! empty( $data['reverted'] ) ) {
				$suffix = ' The theme files were installed and the previous theme stayed active.';
			} else {
				$suffix = ' The theme files were installed, and putting the previous theme back could not be confirmed; check Appearance > Themes.';
			}
			return new WP_Error( $on->get_error_code(), $on->get_error_message() . $suffix, $data );
		}
		if ( 'bt_mcp_change_marker_failed' === $on->get_error_code() ) {
			// Let the registry park this under L1 instead of hiding it in the install result.
			$data = $on->get_error_data();
			$data = is_array( $data ) ? $data : array();
			$data['installed'] = true;
			$data['theme']     = $slug;
			return new WP_Error( $on->get_error_code(), $on->get_error_message() . ' The theme files were installed, but switching to the theme could not be checked.', $data );
		}
		$out['activation_error'] = $on->get_error_code() . ': ' . bt_mcp_plugins_safe_text( $on->get_error_message() );
	} else {
		$out['previous'] = $on['previous'];
		foreach ( array( 'health', 'health_checks', 'health_notes', 'health_note' ) as $health_key ) {
			if ( array_key_exists( $health_key, $on ) ) {
				$out[ $health_key ] = $on[ $health_key ];
			}
		}
	}
	return $out;
}

/**
 * Install the theme through core and verify it and its checked parent.
 *
 * @param array $prepared Output of bt_mcp_themes_prepare_install().
 * @return array|WP_Error
 */
function bt_mcp_themes_finish_install( $prepared ) {
	$slug     = (string) $prepared['slug'];
	$expected = $prepared['parent']['parent'] ? (string) $prepared['parent']['parent']['slug'] : '';
	$pin      = bt_mcp_themes_pin_parent( $prepared['parent'] );
	$archive  = bt_mcp_themes_archive_guard( $expected );
	add_filter( 'themes_api', $pin, PHP_INT_MAX, 3 );
	add_filter( 'themes_api_result', $pin, PHP_INT_MAX, 3 );
	add_filter( 'upgrader_source_selection', $archive, PHP_INT_MAX, 4 );
	try {
		$done = bt_mcp_themes_run_install( $slug, (string) $prepared['found']['package'] );
	} finally {
		remove_filter( 'themes_api', $pin, PHP_INT_MAX );
		remove_filter( 'themes_api_result', $pin, PHP_INT_MAX );
		remove_filter( 'upgrader_source_selection', $archive, PHP_INT_MAX );
	}
	if ( is_wp_error( $done ) ) {
		return $done;
	}
	$theme = wp_get_theme( $slug );
	if ( ! $theme->exists() ) {
		return new WP_Error( 'bt_mcp_install_failed', 'Installing "' . $slug . '" failed: the theme was not found after install.', array( 'status' => 500 ) );
	}
	$actual = (string) $theme->get_template();
	$actual   = $actual === $slug ? '' : $actual;
	if ( $actual !== $expected || ( '' !== $expected && ! bt_mcp_themes_usable( $expected ) ) ) {
		$removed = bt_mcp_themes_remove_child( $slug );
		$reason  = $actual !== $expected
			? 'the theme names a different parent theme than the one checked'
			: 'its parent theme "' . $expected . '" could not be installed';
		$tail    = $removed ? 'so the theme was removed.' : 'and the theme could not be removed automatically; delete "' . $slug . '" in wp-admin.';
		return new WP_Error( 'bt_mcp_install_failed', 'Installing "' . $slug . '" failed: ' . $reason . ', ' . $tail, array( 'status' => 500 ) );
	}
	$out = bt_mcp_themes_install_result( $slug, $prepared, $theme );
	if ( ! empty( $prepared['activate'] ) ) {
		$out = bt_mcp_themes_activate_installed( $slug, $out );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
	}
	return $out;
}

/**
 * wp_install_theme: install one theme from WordPress.org.
 *
 * @param array $args slug, activate, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_install_theme( $args ) {
	$prepared = bt_mcp_themes_prepare_install( $args );
	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}
	if ( bt_mcp_plugins_is_preview( $args ) ) {
		$about = bt_mcp_themes_install_about( $prepared['slug'], $prepared['found'], $prepared['parent']['parent'] );
		return array_merge(
			array(
				'dry_run'        => true,
				'installed'      => false,
				'would_install'  => true,
				'would_activate' => $prepared['activate'],
			),
			$about,
			array( 'next_step' => 'Send dry_run false to install.' )
		);
	}
	return bt_mcp_themes_finish_install( $prepared );
}
