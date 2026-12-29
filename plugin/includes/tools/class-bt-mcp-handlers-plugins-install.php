<?php
/**
 * Second Shift plugin install and delete handlers (2 tools, both dangerous):
 * wp_install_plugin, wp_delete_plugin.
 *
 * Install takes a WordPress.org slug and nothing else. The download link comes
 * from the plugin directory's own answer and must point at
 * downloads.wordpress.org over https, so no caller can name a zip or a URL.
 *
 * Delete runs core's delete_plugins(), which also runs the plugin's own
 * uninstall routine and can erase its data. It therefore needs a finished
 * backup of the database and the plugins folder from the last 24 hours when a
 * backup provider is active, and never runs unattended without one.
 *
 * Both preview by default and both park in Safe and Smart (rules I1 and I2).
 * Second Shift itself and the MCP Adapter are refused: removing either cuts
 * the connection that asked.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-plugins-write.php';

/** Newest backup age, in minutes, that lets a delete run. */
const BT_MCP_PLUGIN_DELETE_BACKUP_WINDOW = 1440;

/**
 * Preview unless dry_run is false.
 *
 * @param array $args Arguments.
 * @return bool
 */
function bt_mcp_plugins_is_preview( $args ) {
	return ! array_key_exists( 'dry_run', $args ) || null === $args['dry_run'] || '' === $args['dry_run'] || BT_MCP_Risk::truthy( $args['dry_run'] );
}

/**
 * Validate a WordPress.org plugin or theme slug.
 *
 * @param array  $args Arguments.
 * @param string $kind plugin or theme.
 * @return string|WP_Error
 */
function bt_mcp_plugins_slug_arg( $args, $kind = 'plugin' ) {
	$label = 'theme' === $kind ? 'theme' : 'plugin';
	$slug  = isset( $args['slug'] ) && is_string( $args['slug'] ) ? trim( $args['slug'] ) : '';
	if ( '' === $slug ) {
		return new WP_Error( 'bt_mcp_missing_args', 'slug is required: the last part of the ' . $label . '\'s WordPress.org address, e.g. ' . ( 'theme' === $label ? 'hello-elementor' : 'contact-form-7' ) . '.', array( 'status' => 400 ) );
	}
	if ( strlen( $slug ) > 200 || ! preg_match( '/^[a-z0-9]+(?:-+[a-z0-9]+)*$/', $slug ) ) {
		return new WP_Error( 'bt_mcp_bad_slug', 'slug must be a WordPress.org ' . $label . ' slug (lowercase letters, digits and dashes). URLs, zip files and paths are not accepted.', array( 'status' => 400 ) );
	}
	return $slug;
}

/**
 * Installed plugin file for a directory slug ('' when absent).
 *
 * @param string $slug Slug.
 * @return string
 */
function bt_mcp_plugins_file_for_slug( $slug ) {
	bt_mcp_plugins_admin();
	foreach ( array_keys( (array) get_plugins() ) as $file ) {
		if ( strtok( (string) $file, '/' ) === $slug ) {
			return (string) $file;
		}
	}
	return '';
}

/**
 * Whether a download link is a WordPress.org package.
 *
 * @param mixed  $url  Link.
 * @param string $kind plugin or theme.
 * @return bool
 */
function bt_mcp_plugins_wporg_package( $url, $kind = 'plugin' ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}
	$parts = wp_parse_url( $url );
	$type  = 'theme' === $kind ? 'theme' : 'plugin';
	return is_array( $parts )
		&& isset( $parts['scheme'], $parts['host'], $parts['path'] )
		&& 'https' === strtolower( $parts['scheme'] )
		&& 'downloads.wordpress.org' === strtolower( $parts['host'] )
		&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] )
		&& 1 === preg_match( '#^/' . $type . '/[A-Za-z0-9._-]+\.zip$#', $parts['path'] );
}

/**
 * File changes allowed, with direct filesystem access.
 *
 * @param string $context wp_is_file_mod_allowed() context.
 * @param string $dir     Target directory (defaults to the plugins folder).
 * @return true|WP_Error
 */
function bt_mcp_plugins_files_writable( $context, $dir = '' ) {
	if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( $context ) ) {
		return new WP_Error( 'bt_mcp_file_mods_disabled', 'File modifications are disabled on this site (DISALLOW_FILE_MODS). Nothing was changed.', array( 'status' => 403 ) );
	}
	if ( file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$plugins = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/plugins' : ABSPATH . 'wp-content/plugins' );
	if ( '' === $dir ) {
		$dir = $plugins;
	}
	$what = $plugins === $dir ? 'plugins' : 'themes';
	if ( function_exists( 'get_filesystem_method' ) && 'direct' !== get_filesystem_method( array(), $dir ) ) {
		return new WP_Error( 'bt_mcp_filesystem_unavailable', 'WordPress has no direct access to the ' . $what . ' folder, so this needs credentials the tool cannot supply. Use wp-admin instead. Nothing was changed.', array( 'status' => 409 ) );
	}
	return true;
}

/**
 * Load the upgrader files and verify the functions and classes they provide.
 *
 * @param array  $includes Upgrader include file names under wp-admin/includes/.
 * @param string $function Directory lookup function (plugins_api or themes_api).
 * @param string $class    Upgrader class name (Plugin_Upgrader or Theme_Upgrader).
 * @param string $message  Error message when the installer is unavailable.
 * @return true|WP_Error
 */
function bt_mcp_plugins_require_upgrader( $includes, $function, $class, $message ) {
	foreach ( $includes as $include ) {
		$path = ABSPATH . 'wp-admin/includes/' . $include;
		if ( file_exists( $path ) ) {
			require_once $path;
		}
	}
	if ( ! function_exists( $function ) || ! class_exists( $class ) || ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
		return new WP_Error( 'bt_mcp_upgrader_unavailable', $message, array( 'status' => 500 ) );
	}
	return true;
}

/**
 * Run one package install through a core upgrader class.
 *
 * @param string $class   Upgrader class name (Plugin_Upgrader or Theme_Upgrader).
 * @param string $package Package URL.
 * @return array { result: mixed, skin_err: mixed }
 */
function bt_mcp_plugins_run_installer( $class, $package ) {
	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new $class( $skin );
	$result   = $upgrader->install( $package );
	return array(
		'result'   => $result,
		'skin_err' => method_exists( $skin, 'get_errors' ) ? $skin->get_errors() : null,
	);
}

/**
 * Readable failure reason from an upgrader result and its skin errors.
 *
 * @param mixed    $result   Upgrader install()/bulk_upgrade() result.
 * @param WP_Error $skin_err Skin errors (may be null).
 * @return string
 */
function bt_mcp_plugins_upgrader_why( $result, $skin_err ) {
	if ( is_wp_error( $result ) ) {
		return $result->get_error_message();
	}
	if ( is_wp_error( $skin_err ) && $skin_err->get_error_code() ) {
		return $skin_err->get_error_message();
	}
	return 'WordPress did not report a reason.';
}

/**
 * Refuse a package that needs a newer WordPress or PHP than this site.
 *
 * @param string $slug      Package slug.
 * @param string $needs_wp  Required WordPress version ('' when none).
 * @param string $needs_php Required PHP version ('' when none).
 * @return true|WP_Error
 */
function bt_mcp_plugins_versions_ok( $slug, $needs_wp, $needs_php ) {
	$wp = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
	if ( '' !== $needs_wp && '' !== $wp && version_compare( $wp, $needs_wp, '<' ) ) {
		return new WP_Error( 'bt_mcp_incompatible', '"' . $slug . '" needs WordPress ' . $needs_wp . '; this site runs ' . $wp . '. Nothing was installed.', array( 'status' => 409 ) );
	}
	if ( '' !== $needs_php && version_compare( PHP_VERSION, $needs_php, '<' ) ) {
		return new WP_Error( 'bt_mcp_incompatible', '"' . $slug . '" needs PHP ' . $needs_php . '; this site runs ' . PHP_VERSION . '. Nothing was installed.', array( 'status' => 409 ) );
	}
	return true;
}

/**
 * wp_install_plugin: install one plugin from WordPress.org.
 *
 * @param array $args slug, activate, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_install_plugin( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_install_plugin' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'slug', 'activate', 'dry_run' ), 'wp_install_plugin' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$slug = bt_mcp_plugins_slug_arg( $args );
	if ( is_wp_error( $slug ) ) {
		return $slug;
	}
	$activate = isset( $args['activate'] ) && BT_MCP_Risk::truthy( $args['activate'] );
	if ( ! current_user_can( 'install_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot install plugins on this site.', array( 'status' => 403 ) );
	}
	if ( $activate && ! current_user_can( 'activate_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot activate plugins on this site. Nothing was installed.', array( 'status' => 403 ) );
	}
	$have = bt_mcp_plugins_file_for_slug( $slug );
	if ( '' !== $have ) {
		return new WP_Error( 'bt_mcp_already_installed', '"' . $slug . '" is already installed as ' . $have . '. Use wp_activate_plugin or wp_update_plugin. Nothing was changed.', array( 'status' => 409, 'plugin' => $have ) );
	}
	$files = bt_mcp_plugins_files_writable( 'plugin_install' );
	if ( is_wp_error( $files ) ) {
		return $files;
	}

	$loaded = bt_mcp_plugins_require_upgrader(
		array( 'plugin-install.php', 'plugin.php', 'file.php', 'class-wp-upgrader.php', 'class-wp-ajax-upgrader-skin.php' ),
		'plugins_api',
		'Plugin_Upgrader',
		'The WordPress plugin installer is not available here.'
	);
	if ( is_wp_error( $loaded ) ) {
		return $loaded;
	}
	$info = plugins_api(
		'plugin_information',
		array(
			'slug'   => $slug,
			'fields' => array(
				'sections'        => false,
				'active_installs' => true,
			),
		)
	);
	if ( is_wp_error( $info ) ) {
		return new WP_Error( 'bt_mcp_not_in_directory', 'WordPress.org did not return a plugin for "' . $slug . '": ' . bt_mcp_plugins_safe_text( $info->get_error_message() ) . ' Nothing was installed.', array( 'status' => 404 ) );
	}
	$info    = (object) $info;
	$package = isset( $info->download_link ) ? $info->download_link : '';
	if ( ! isset( $info->slug ) || $slug !== (string) $info->slug || ! bt_mcp_plugins_wporg_package( $package ) ) {
		return new WP_Error( 'bt_mcp_untrusted_package', 'The plugin directory did not return a WordPress.org download for "' . $slug . '". Nothing was installed.', array( 'status' => 502 ) );
	}
	$needs_wp  = isset( $info->requires ) && is_scalar( $info->requires ) ? (string) $info->requires : '';
	$needs_php = isset( $info->requires_php ) && is_scalar( $info->requires_php ) ? (string) $info->requires_php : '';
	$versions  = bt_mcp_plugins_versions_ok( $slug, $needs_wp, $needs_php );
	if ( is_wp_error( $versions ) ) {
		return $versions;
	}
	$about = array(
		'slug'             => $slug,
		'name'             => bt_mcp_system_plain_text( isset( $info->name ) ? (string) $info->name : $slug, 200 ),
		'version'          => isset( $info->version ) ? (string) $info->version : '',
		'active_installs'  => isset( $info->active_installs ) ? (int) $info->active_installs : null,
		'tested_up_to'     => isset( $info->tested ) ? (string) $info->tested : '',
		'last_updated'     => isset( $info->last_updated ) ? (string) $info->last_updated : '',
		'requires_plugins' => isset( $info->requires_plugins ) ? array_values( (array) $info->requires_plugins ) : array(),
		'source'           => 'wordpress.org',
	);
	if ( bt_mcp_plugins_is_preview( $args ) ) {
		return array_merge(
			array(
				'dry_run'        => true,
				'installed'      => false,
				'would_install'  => true,
				'would_activate' => $activate,
			),
			$about,
			array( 'next_step' => 'Send dry_run false to install.' )
		);
	}

	$ran      = bt_mcp_plugins_run_installer( 'Plugin_Upgrader', $package );
	$result   = $ran['result'];
	$skin_err = $ran['skin_err'];
	if ( function_exists( 'wp_clean_plugins_cache' ) ) {
		wp_clean_plugins_cache();
	}
	$file = bt_mcp_plugins_file_for_slug( $slug );
	if ( true !== $result || '' === $file ) {
		$why = bt_mcp_plugins_upgrader_why( $result, $skin_err );
		return new WP_Error( 'bt_mcp_install_failed', 'Installing "' . $slug . '" failed: ' . bt_mcp_plugins_safe_text( $why ), array( 'status' => 500, 'plugin' => '' === $file ? null : $file ) );
	}
	$header = bt_mcp_plugins_header( $file );
	$out    = array_merge(
		array(
			'dry_run'   => false,
			'installed' => true,
			'verified'  => true,
			'plugin'    => $file,
			'active'    => is_plugin_active( $file ),
		),
		$about,
		array( 'undo' => 'Deactivate it if active, then wp_delete_plugin.' )
	);
	if ( ! is_wp_error( $header ) && isset( $header['Version'] ) ) {
		$out['version'] = (string) $header['Version'];
	}
	if ( $activate ) {
		$on            = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => $file ) );
		$out['active'] = is_plugin_active( $file );
		if ( is_wp_error( $on ) ) {
			if ( 'bt_mcp_change_reverted' === $on->get_error_code() ) {
				$data = $on->get_error_data();
				$data = is_array( $data ) ? $data : array();
				$data['installed'] = true;
				$data['plugin']    = $file;
				if ( ! empty( $data['still_broken'] ) ) {
					$suffix = ' The plugin files were installed; the site still fails, so check it by hand.';
				} elseif ( ! empty( $data['reverted'] ) ) {
					$suffix = ' The plugin files were installed and left inactive.';
				} else {
					$suffix = ' The plugin files were installed, and the switch-off could not be confirmed; check the Plugins screen.';
				}
				return new WP_Error( $on->get_error_code(), $on->get_error_message() . $suffix, $data );
			}
			$out['activation_error'] = $on->get_error_code() . ': ' . bt_mcp_plugins_safe_text( $on->get_error_message() );
		} else {
			foreach ( array( 'health', 'health_checks', 'health_notes', 'health_note' ) as $health_key ) {
				if ( array_key_exists( $health_key, $on ) ) {
					$out[ $health_key ] = $on[ $health_key ];
				}
			}
			if ( ! empty( $on['warning'] ) ) {
				$out['warning'] = $on['warning'];
			}
		}
	}
	return $out;
}

/**
 * Newest finished backup holding both the database and the plugins folder.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @return string Nonce, or '' when none is recent enough.
 */
function bt_mcp_plugins_delete_backup( $provider ) {
	$sets   = $provider->sets();
	$ledger = bt_mcp_snapshot_ledger();
	$cutoff = time() - BT_MCP_PLUGIN_DELETE_BACKUP_WINDOW * 60;
	foreach ( $sets as $nonce => $set ) {
		if ( (int) $set['timestamp'] >= $cutoff
			&& bt_mcp_snapshot_covers( $set, array( 'db', 'plugins' ) )
			&& 'finished' === bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce ) ) {
			return (string) $nonce;
		}
	}
	return '';
}

/**
 * wp_delete_plugin: delete one inactive plugin and its files.
 *
 * @param array $args plugin, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_plugin( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_plugin' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'plugin', 'dry_run' ), 'wp_delete_plugin' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$plugin = bt_mcp_plugins_file( $args, 'wp_delete_plugin' );
	if ( is_wp_error( $plugin ) ) {
		return $plugin;
	}
	if ( $plugin === bt_mcp_plugins_own() || 'mcp-adapter' === strtok( $plugin, '/' ) ) {
		return new WP_Error( 'bt_mcp_self_delete', 'Refusing to delete ' . $plugin . ': this connection runs on it. Delete it in wp-admin.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'delete_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete plugins on this site.', array( 'status' => 403 ) );
	}
	if ( is_plugin_active( $plugin ) || ( function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin ) ) ) {
		return new WP_Error( 'bt_mcp_plugin_active', '"' . $plugin . '" is active. Deactivate it first with wp_deactivate_plugin. Nothing was deleted.', array( 'status' => 409 ) );
	}
	$dependents = bt_mcp_plugins_dependents( $plugin );
	if ( $dependents ) {
		return new WP_Error( 'bt_mcp_required_by', 'Refusing to delete "' . $plugin . '": ' . implode( ', ', $dependents ) . ' declare it as a required plugin.', array( 'status' => 409 ) );
	}
	$files = bt_mcp_plugins_files_writable( 'plugin_delete' );
	if ( is_wp_error( $files ) ) {
		return $files;
	}
	$header = bt_mcp_plugins_header( $plugin );
	if ( is_wp_error( $header ) ) {
		return $header;
	}
	$provider   = bt_mcp_snapshot_provider();
	$features   = $provider->features();
	$can_backup = ! empty( $features['full_snapshots'] );
	$ack        = class_exists( 'BT_MCP_Yolo_Night' ) ? BT_MCP_Yolo_Night::backup_ack() : '';
	$approved   = class_exists( 'BT_MCP_Registry' ) && BT_MCP_Registry::in_approved_call();
	$yolo_owner = $approved || ( 'yolo' === BT_MCP_Capabilities::mode() && 'owner_confirmed' === $ack );
	$backup     = $can_backup ? bt_mcp_plugins_delete_backup( $provider ) : '';
	if ( $yolo_owner ) {
		$backup = '';
	}
	$about      = array(
		'plugin'  => $plugin,
		'name'    => isset( $header['Name'] ) ? (string) $header['Name'] : $plugin,
		'version' => isset( $header['Version'] ) ? (string) $header['Version'] : '',
		'backup'  => '' === $backup ? null : $backup,
	);
	if ( bt_mcp_plugins_is_preview( $args ) ) {
		return array_merge(
			array(
				'dry_run'      => true,
				'deleted'      => false,
				'would_delete' => true,
			),
			$about,
			array(
				'warning'   => 'Deleting runs the plugin\'s own uninstall routine, which can erase its settings and data.',
				'next_step' => $can_backup && '' === $backup
					? 'Take a backup first: wp_create_snapshot with entities ["db","plugins"] and dry_run false, wait for wp_get_snapshot to say finished, then send dry_run false here.'
					: 'Send dry_run false to delete.',
			)
		);
	}
	if ( ! $yolo_owner && $can_backup && '' === $backup ) {
		return new WP_Error( 'bt_mcp_snapshot_required', 'Deleting a plugin needs a finished backup of the database and plugins from the last 24 hours. Run wp_create_snapshot with entities ["db","plugins"] and dry_run false, poll wp_get_snapshot until state is finished, then repeat this call. Nothing was deleted.', array( 'status' => 409 ) );
	}
	if ( ! $yolo_owner && ! $can_backup && 'yolo' === BT_MCP_Capabilities::mode() ) {
		return new WP_Error( 'bt_mcp_snapshot_unavailable', 'Unattended deletes need a backup and no backup plugin is active (UpdraftPlus is supported). Nothing was deleted.', array( 'status' => 409 ) );
	}
	if ( ! function_exists( 'delete_plugins' ) ) {
		return new WP_Error( 'bt_mcp_upgrader_unavailable', 'WordPress\'s plugin delete function is not available here.', array( 'status' => 500 ) );
	}
	$result = delete_plugins( array( $plugin ) );
	if ( function_exists( 'wp_clean_plugins_cache' ) ) {
		wp_clean_plugins_cache();
	}
	$gone = ! isset( get_plugins()[ $plugin ] );
	if ( true !== $result || ! $gone ) {
		$why = is_wp_error( $result ) ? bt_mcp_plugins_safe_text( $result->get_error_message() ) : 'the plugin is still installed.';
		return new WP_Error( 'bt_mcp_delete_failed', 'Deleting "' . $plugin . '" failed: ' . $why, array( 'status' => 500 ) );
	}
	return array_merge(
		array(
			'dry_run'  => false,
			'deleted'  => true,
			'verified' => true,
		),
		$about,
		array(
			'undo' => '' === $backup
				? 'Reinstall it with wp_install_plugin. Data its uninstall routine erased is not restored.'
				: 'Restore the plugins and db entities from backup ' . $backup . ' with wp_restore_snapshot. That also rolls back anything else changed since the backup.',
		)
	);
}
