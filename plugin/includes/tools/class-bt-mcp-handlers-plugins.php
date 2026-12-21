<?php
/**
 * BT-MCP plugin handlers: shared helpers, the two read tools and the settings
 * reader (6 tools across 2 files, 3 dangerous). Activate/deactivate/update live
 * in -plugins-write.php (split per PORT-PLAN section 3: a plugin list never
 * loads the upgrader path).
 *
 * Borrow: easy-mcp-ai/includes/tools/plugins/class-activate-plugin.php,
 * class-deactivate-plugin.php, class-update-plugin.php, class-list-plugins.php,
 * class-list-plugin-updates.php and
 * easy-mcp-ai/includes/tools/plugins/trait-lifecycle-guard.php (GPLv2+:
 * plugin-file validation, the activate/unexpected_output distinction, clearing
 * `recently_activated`, file-mods and filesystem preconditions, upgrader skin
 * message capture, URL redaction in upgrader output, the "already active is not
 * a change" rule); easy-mcp-ai/includes/tools/plugins/trait-package-guard.php
 * (no URL/zip/path package argument); royal-mcp/includes/MCP/Server.php
 * (wp_get_plugin_settings: slug/prefix lookup, the core-option-prefix refusal,
 * the sensitive-key and credential-shaped-value redaction walk).
 *
 * Rewritten, not copied: no install/delete/uninstall (PORT-PLAN section 2.1),
 * no approvals subsystem, no vendor config. Every write is read back from
 * get_plugins()/is_plugin_active() and the tool reports what actually changed.
 * wp_update_plugin only acts on the offer WordPress already stored; it never
 * contacts wordpress.org and never accepts a package URL.
 *
 * Danger: the three writes (in -plugins-write.php) change site behaviour or
 * replace files and are pinned to the designated admin user by
 * BT_MCP_Capabilities::check_call(); the per-plugin capability
 * (activate_plugin / update_plugins) is checked again in the handler.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';

if ( ! defined( 'BT_MCP_PLUGINS_MAX_LIST' ) ) {
	define( 'BT_MCP_PLUGINS_MAX_LIST', 500 );
}

if ( ! defined( 'BT_MCP_PLUGINS_MAX_OPTIONS' ) ) {
	define( 'BT_MCP_PLUGINS_MAX_OPTIONS', 50 );
}

if ( ! defined( 'BT_MCP_PLUGINS_MAX_ROWS' ) ) {
	define( 'BT_MCP_PLUGINS_MAX_ROWS', 200 );
}

/**
 * Reject arguments the tool does not implement. A caller that sends `package`
 * or `url` to an update tool must be told it was not used, not quietly served a
 * different update.
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed argument names.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
/**
 * Reject arguments the tool does not implement. A caller that sends `package`
 * or `url` to an update tool must be told it was not used, not quietly served a
 * different update.
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed argument names.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
function bt_mcp_plugins_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args(
		$args,
		$allowed,
		$tool,
		'for',
		array( 'package', 'url', 'zip', 'slug', 'version' ),
		' Installing or refreshing from a URL, zip, third-party slug or specific version is not available: Second Shift MCP only acts on the update offer WordPress already stored for an installed plugin.'
	);
}

/**
 * Load the wp-admin plugin API.
 */
/**
 * Load the wp-admin plugin API.
 */
function bt_mcp_plugins_admin() {
	if ( ! function_exists( 'get_plugins' ) || ! function_exists( 'activate_plugin' ) || ! function_exists( 'validate_plugin' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
}

/**
 * This plugin's own basename.
 *
 * @return string
 */
/**
 * This plugin's own basename.
 *
 * @return string
 */
function bt_mcp_plugins_own() {
	return defined( 'BT_MCP_FILE' ) ? plugin_basename( (string) BT_MCP_FILE ) : '';
}

/**
 * Validate and normalize a plugin-file argument.
 *
 * A caller passes "akismet/akismet.php". An absolute path, a parent-relative
 * path, a directory or a non-PHP file is refused by name instead of being
 * normalized into something else by plugin_basename().
 *
 * @param array  $args Arguments.
 * @param string $tool Tool name.
 * @return string|WP_Error Plugin file relative to the plugins directory.
 */
/**
 * Validate and normalize a plugin-file argument.
 *
 * A caller passes "akismet/akismet.php". An absolute path, a parent-relative
 * path, a directory or a non-PHP file is refused by name instead of being
 * normalized into something else by plugin_basename().
 *
 * @param array  $args Arguments.
 * @param string $tool Tool name.
 * @return string|WP_Error Plugin file relative to the plugins directory.
 */
function bt_mcp_plugins_file( $args, $tool ) {
	$raw = isset( $args['plugin'] ) ? $args['plugin'] : '';
	if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'plugin (the plugin file, e.g. akismet/akismet.php) is required for ' . $tool . '.', array( 'status' => 400 ) );
	}
	$raw = trim( $raw );
	if ( strlen( $raw ) > 300 ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin is longer than 300 characters.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '#^[A-Za-z0-9][A-Za-z0-9._/\-]*$#', $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin may contain only letters, digits, dot, dash, slash and underscore.', array( 'status' => 400 ) );
	}
	if ( false !== strpos( $raw, '..' ) || false !== strpos( $raw, '//' ) ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin must be a plain path inside the plugins directory: no ".." and no "//".', array( 'status' => 400 ) );
	}
	if ( 0 === strpos( $raw, '/' ) || preg_match( '#^[A-Za-z]:#', $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'Pass the plugin file relative to the plugins directory (e.g. akismet/akismet.php), not an absolute path.', array( 'status' => 400 ) );
	}
	if ( '.php' !== substr( strtolower( $raw ), -4 ) ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin must be a .php file (the entry file, e.g. akismet/akismet.php).', array( 'status' => 400 ) );
	}
	if ( function_exists( 'validate_file' ) && 0 !== validate_file( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin contains a path segment WordPress does not allow.', array( 'status' => 400 ) );
	}
	bt_mcp_plugins_admin();
	$plugin = plugin_basename( $raw );
	if ( '' === $plugin ) {
		return new WP_Error( 'bt_mcp_bad_plugin', 'plugin could not be normalized to a plugin file.', array( 'status' => 400 ) );
	}
	$valid = validate_plugin( $plugin );
	if ( is_wp_error( $valid ) ) {
		return new WP_Error( 'bt_mcp_plugin_not_found', 'No installed plugin at "' . $plugin . '". Use wp_list_plugins for the exact file value.', array( 'status' => 404 ) );
	}
	return $plugin;
}

/**
 * Header row for one installed plugin.
 *
 * @param string $plugin Plugin file.
 * @return array|WP_Error Keys: Name, Version, RequiresPlugins, ...
 */
/**
 * Header row for one installed plugin.
 *
 * @param string $plugin Plugin file.
 * @return array|WP_Error Keys: Name, Version, RequiresPlugins, ...
 */
function bt_mcp_plugins_header( $plugin ) {
	bt_mcp_plugins_admin();
	$all = get_plugins();
	if ( ! isset( $all[ $plugin ] ) ) {
		return new WP_Error( 'bt_mcp_plugin_not_found', 'No installed plugin at "' . $plugin . '".', array( 'status' => 404 ) );
	}
	return (array) $all[ $plugin ];
}

/**
 * The update offer WordPress already stored for a plugin.
 *
 * Reads the stored transient only: a read tool must not make an outbound
 * request, and an update must not act on an offer the site has not seen.
 *
 * @param string $plugin Plugin file.
 * @return array|null
 */
/**
 * The update offer WordPress already stored for a plugin.
 *
 * Reads the stored transient only: a read tool must not make an outbound
 * request, and an update must not act on an offer the site has not seen.
 *
 * @param string $plugin Plugin file.
 * @return array|null
 */
function bt_mcp_plugins_offer( $plugin ) {
	$stored = get_site_transient( 'update_plugins' );
	if ( ! is_object( $stored ) || empty( $stored->response ) || ! is_array( $stored->response ) ) {
		return null;
	}
	if ( ! isset( $stored->response[ $plugin ] ) ) {
		return null;
	}
	$offer = $stored->response[ $plugin ];
	return is_object( $offer ) ? (array) $offer : ( is_array( $offer ) ? $offer : null );
}

/**
 * When WordPress last checked for plugin updates, in seconds ago.
 *
 * @return int|null
 */
/**
 * When WordPress last checked for plugin updates, in seconds ago.
 *
 * @return int|null
 */
function bt_mcp_plugins_checked_age() {
	$stored = get_site_transient( 'update_plugins' );
	if ( ! is_object( $stored ) || empty( $stored->last_checked ) ) {
		return null;
	}
	return max( 0, time() - (int) $stored->last_checked );
}

/**
 * Installed plugins that declare a hard dependency on this one, so deactivating
 * it would leave them broken.
 *
 * @param string $plugin Plugin file.
 * @return string[]
 */
/**
 * Installed plugins that declare a hard dependency on this one, so deactivating
 * it would leave them broken.
 *
 * @param string $plugin Plugin file.
 * @return string[]
 */
function bt_mcp_plugins_dependents( $plugin ) {
	bt_mcp_plugins_admin();
	$slug    = strtok( $plugin, '/' );
	$slug    = ( false === $slug ) ? $plugin : $slug;
	$out     = array();
	$all     = get_plugins();
	foreach ( (array) $all as $file => $header ) {
		if ( $file === $plugin ) {
			continue;
		}
		$requires = isset( $header['RequiresPlugins'] ) ? (string) $header['RequiresPlugins'] : '';
		if ( '' === $requires ) {
			continue;
		}
		$needs = array_filter( array_map( 'trim', explode( ',', $requires ) ) );
		if ( in_array( $slug, $needs, true ) ) {
			$out[] = $file;
		}
	}
	return $out;
}

/**
 * True when the option name looks like a credential or a protected setting.
 *
 * Royal's is_sensitive_key(), reduced to the names that appear in option keys.
 *
 * @param string $key Option name.
 * @return bool
 */
/**
 * True when the option name looks like a credential or a protected setting.
 *
 * Royal's is_sensitive_key(), reduced to the names that appear in option keys.
 *
 * @param string $key Option name.
 * @return bool
 */
function bt_mcp_plugins_is_secret_key( $key ) {
	return bt_mcp_is_secret_key( $key );
}

/**
 * Redact a plugin-setting value: by key name, then by value shape.
 *
 * Empty, null, false, [] and "0" are preserved under a secret-looking key —
 * "not configured" must stay distinguishable from "set, but hidden".
 *
 * @param mixed  $value Value.
 * @param string $key   Option name or array key.
 * @param int    $depth Recursion depth.
 * @return mixed
 */
/**
 * Redact a plugin-setting value: by key name, then by value shape.
 *
 * Empty, null, false, [] and "0" are preserved under a secret-looking key —
 * "not configured" must stay distinguishable from "set, but hidden".
 *
 * @param mixed  $value Value.
 * @param string $key   Option name or array key.
 * @param int    $depth Recursion depth.
 * @return mixed
 */
function bt_mcp_plugins_redact_value( $value, $key = '', $depth = 0 ) {
	$marker = '[REDACTED]';
	if ( '' !== (string) $key && ! is_int( $key ) && bt_mcp_plugins_is_secret_key( (string) $key ) ) {
		if ( '' === $value || null === $value || false === $value || array() === $value || '0' === $value ) {
			return $value;
		}
		return $marker;
	}
	if ( is_array( $value ) ) {
		if ( $depth >= 8 ) {
			return $marker;
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = bt_mcp_plugins_redact_value( $v, (string) $k, $depth + 1 );
		}
		return $out;
	}
	if ( is_object( $value ) ) {
		return $marker;
	}
	if ( is_string( $value ) ) {
		if ( strlen( $value ) >= 32 && strlen( $value ) <= 4096 ) {
			if ( preg_match( '/^[A-Za-z0-9_\-]{32,}$/', $value ) || preg_match( '/^[A-Za-z0-9_\-]{4,}\.[A-Za-z0-9_\-]{4,}\.[A-Za-z0-9_\-]{4,}$/', $value ) ) {
				return $marker;
			}
		}
		return bt_mcp_system_redact( $value );
	}
	return $value;
}

/**
 * True when a slug is, or prefixes, a WordPress core option name.
 *
 * Without this, "admin" would reach admin_email and "site" would reach siteurl.
 * Names from core's populate_options() plus the rows created outside it.
 *
 * @param string $slug Plugin slug or option prefix.
 * @return bool
 */
/**
 * True when a slug is, or prefixes, a WordPress core option name.
 *
 * Without this, "admin" would reach admin_email and "site" would reach siteurl.
 * Names from core's populate_options() plus the rows created outside it.
 *
 * @param string $slug Plugin slug or option prefix.
 * @return bool
 */
function bt_mcp_plugins_core_option_prefix( $slug ) {
	$core = array(
		'active_plugins', 'admin_email', 'admin_email_lifespan', 'avatar_default', 'avatar_rating',
		'blog_charset', 'blog_public', 'blogdescription', 'blogname', 'category_base',
		'comment_max_links', 'comment_moderation', 'comment_order', 'comment_registration',
		'comments_notify', 'comments_per_page', 'date_format', 'db_version', 'default_category',
		'default_comment_status', 'default_ping_status', 'default_post_format', 'default_role',
		'disallowed_keys', 'gmt_offset', 'hack_file', 'home', 'html_type', 'image_default_align',
		'image_default_link_type', 'image_default_size', 'large_size_h', 'large_size_w',
		'link_manager_enabled', 'mailserver_login', 'mailserver_pass', 'mailserver_port',
		'mailserver_url', 'medium_large_size_h', 'medium_large_size_w', 'medium_size_h',
		'medium_size_w', 'moderation_keys', 'moderation_notify', 'page_comments', 'page_for_posts',
		'page_on_front', 'permalink_structure', 'ping_sites', 'posts_per_page', 'posts_per_rss',
		'require_name_email', 'rewrite_rules', 'rss_use_excerpt', 'show_avatars', 'show_on_front',
		'site_icon', 'siteurl', 'start_of_week', 'sticky_posts', 'stylesheet', 'tag_base',
		'template', 'theme_mods', 'theme_switched', 'thread_comments', 'thread_comments_depth',
		'thumbnail_crop', 'thumbnail_size_h', 'thumbnail_size_w', 'time_format', 'timezone_string',
		'uninstall_plugins', 'upload_path', 'upload_url_path', 'uploads_use_yearmonth_folders',
		'use_smilies', 'users_can_register', 'widget_block', 'wp_user_roles', 'user_roles',
		'cron', 'recently_activated', 'recovery_keys', 'auth_key', 'auth_salt', 'logged_in_key',
		'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt',
	);
	$slug = sanitize_key( (string) $slug );
	if ( '' === $slug ) {
		return true;
	}
	if ( '_' === substr( $slug, 0, 1 ) ) {
		return true;
	}
	foreach ( array_unique( array( $slug, str_replace( '-', '_', $slug ) ) ) as $variant ) {
		foreach ( $core as $name ) {
			if ( $name === $variant || 0 === strpos( $name, $variant . '_' ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Read the option rows that belong to a plugin slug and redact them.
 *
 * @param string $slug Plugin slug (sanitize_key'd).
 * @return array|WP_Error Keys: options, redacted_keys, truncated.
 */
/**
 * Read the option rows that belong to a plugin slug and redact them.
 *
 * @param string $slug Plugin slug (sanitize_key'd).
 * @return array|WP_Error Keys: options, redacted_keys, truncated.
 */
function bt_mcp_plugins_option_rows( $slug ) {
	global $wpdb;
	$variants = array_unique( array( $slug, str_replace( '-', '_', $slug ) ) );
	$clauses  = array();
	$values   = array();
	foreach ( $variants as $variant ) {
		$clauses[] = '(option_name = %s OR option_name LIKE %s)';
		$values[]  = $variant;
		$values[]  = $wpdb->esc_like( $variant . '_' ) . '%';
	}
	// Our own rows are excluded in SQL, not just filtered in PHP: a slug
	// variant must never widen the read back into bt_mcp_* settings.
	$values[] = $wpdb->esc_like( 'bt_mcp_' ) . '%';
	$values[] = BT_MCP_PLUGINS_MAX_ROWS + 1;
	$sql      = "SELECT option_name, option_value FROM {$wpdb->options} WHERE (" . implode( ' OR ', $clauses ) . ") AND option_name NOT LIKE %s ORDER BY option_name ASC LIMIT %d";
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders are built above and bound here; the table name is core's.
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
	if ( null === $rows && ! empty( $wpdb->last_error ) ) {
		return new WP_Error( 'bt_mcp_query_failed', 'The options table could not be read for this slug.', array( 'status' => 500 ) );
	}

	$options  = array();
	$redacted = array();
	$count    = 0;
	foreach ( (array) $rows as $row ) {
		$name = isset( $row->option_name ) ? (string) $row->option_name : '';
		if ( '' === $name ) {
			continue;
		}
		$count++;
		if ( $count > BT_MCP_PLUGINS_MAX_ROWS ) {
			return array(
				'options'       => $options,
				'redacted_keys' => $redacted,
				'truncated'     => true,
			);
		}
		// Transients and our own rows are not plugin settings.
		if ( '_' === substr( $name, 0, 1 ) || 0 === strpos( $name, 'bt_mcp_' ) ) {
			continue;
		}
		if ( bt_mcp_plugins_is_secret_key( $name ) ) {
			$options[ $name ] = '[REDACTED]';
			$redacted[]       = $name;
			continue;
		}
		$value = maybe_unserialize( $row->option_value );
		$clean = bt_mcp_plugins_redact_value( $value, $name );
		if ( $clean !== $value ) {
			$redacted[] = $name;
		}
		$options[ $name ] = $clean;
	}
	return array(
		'options'       => $options,
		'redacted_keys' => $redacted,
		'truncated'     => false,
	);
}

/**
 * Shape one plugin row.
 *
 * @param string $file   Plugin file.
 * @param array  $header Plugin header.
 * @return array
 */
/**
 * Shape one plugin row.
 *
 * @param string $file   Plugin file.
 * @param array  $header Plugin header.
 * @return array
 */
function bt_mcp_plugins_shape( $file, $header ) {
	$offer = bt_mcp_plugins_offer( $file );
	return array(
		'file'             => $file,
		'name'             => isset( $header['Name'] ) ? (string) $header['Name'] : '',
		'version'          => isset( $header['Version'] ) ? (string) $header['Version'] : '',
		'active'           => (bool) is_plugin_active( $file ),
		'network_active'   => is_multisite() && function_exists( 'is_plugin_active_for_network' ) ? (bool) is_plugin_active_for_network( $file ) : false,
		'update_available' => null !== $offer,
		'new_version'      => ( null !== $offer && ! empty( $offer['new_version'] ) ) ? (string) $offer['new_version'] : '',
		'requires_plugins' => isset( $header['RequiresPlugins'] ) ? (string) $header['RequiresPlugins'] : '',
	);
}

/**
 * wp_list_plugins: installed plugins with their state.
 *
 * Reads the stored update transient only, so it never makes an outbound
 * request. Call wp_list_plugin_updates for the offer detail.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_list_plugins: installed plugins with their state.
 *
 * Reads the stored update transient only, so it never makes an outbound
 * request. Call wp_list_plugin_updates for the offer detail.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_plugins( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_plugins' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'status', 'search', 'limit' ), 'wp_list_plugins' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the plugin list.', array( 'status' => 403 ) );
	}
	bt_mcp_plugins_admin();

	$status = isset( $args['status'] ) ? strtolower( trim( (string) $args['status'] ) ) : 'all';
	$allowed_status = array( 'all', 'active', 'inactive', 'network-active', 'update-available' );
	if ( ! in_array( $status, $allowed_status, true ) ) {
		return new WP_Error( 'bt_mcp_bad_status', 'status must be one of: ' . implode( ', ', $allowed_status ) . '.', array( 'status' => 400 ) );
	}
	$search = isset( $args['search'] ) && is_scalar( $args['search'] ) ? strtolower( trim( sanitize_text_field( (string) $args['search'] ) ) ) : '';
	$limit  = isset( $args['limit'] ) ? max( 1, min( BT_MCP_PLUGINS_MAX_LIST, absint( $args['limit'] ) ) ) : BT_MCP_PLUGINS_MAX_LIST;

	$items = array();
	$total = 0;
	foreach ( (array) get_plugins() as $file => $header ) {
		$row = bt_mcp_plugins_shape( (string) $file, (array) $header );
		if ( 'active' === $status && ! $row['active'] ) {
			continue;
		}
		if ( 'inactive' === $status && $row['active'] ) {
			continue;
		}
		if ( 'network-active' === $status && ! $row['network_active'] ) {
			continue;
		}
		if ( 'update-available' === $status && ! $row['update_available'] ) {
			continue;
		}
		if ( '' !== $search && false === strpos( strtolower( $row['file'] . ' ' . $row['name'] ), $search ) ) {
			continue;
		}
		$total++;
		if ( count( $items ) < $limit ) {
			$items[] = $row;
		}
	}

	return array(
		'count'        => count( $items ),
		'total'        => $total,
		'truncated'    => $total > count( $items ),
		'update_count' => count( array_filter( $items, static function ( $row ) {
			return $row['update_available'];
		} ) ),
		'checked_age'  => bt_mcp_plugins_checked_age(),
		'plugins'      => $items,
	);
}

/**
 * wp_list_plugin_updates: the update offers WordPress has stored.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_list_plugin_updates: the update offers WordPress has stored.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_plugin_updates( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_plugin_updates' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array(), 'wp_list_plugin_updates' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read plugin updates.', array( 'status' => 403 ) );
	}
	bt_mcp_plugins_admin();

	$stored = get_site_transient( 'update_plugins' );
	$rows   = ( is_object( $stored ) && ! empty( $stored->response ) && is_array( $stored->response ) ) ? $stored->response : array();
	$all    = get_plugins();
	$items  = array();
	foreach ( $rows as $file => $offer ) {
		$offer = is_object( $offer ) ? (array) $offer : (array) $offer;
		$header = isset( $all[ $file ] ) ? (array) $all[ $file ] : array();
		$items[] = array(
			'file'        => (string) $file,
			'name'        => isset( $header['Name'] ) ? (string) $header['Name'] : '',
			'version'     => isset( $header['Version'] ) ? (string) $header['Version'] : '',
			'new_version' => isset( $offer['new_version'] ) ? (string) $offer['new_version'] : '',
			'active'      => (bool) is_plugin_active( (string) $file ),
		);
	}
	$age = bt_mcp_plugins_checked_age();
	return array(
		'count'       => count( $items ),
		'checked_age' => $age,
		'stale'       => ( null !== $age && $age > 12 * HOUR_IN_SECONDS ),
		'note'        => 'Read from the update data WordPress last stored. Nothing here contacts wordpress.org; open Dashboard -> Updates to refresh it.',
		'updates'     => $items,
	);
}

/**
 * wp_activate_plugin: activate one installed plugin and confirm it is active.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_get_plugin_settings: the option rows a plugin owns, values redacted.
 *
 * Two addressing modes (D-7: Royal base, allowlisted, redacted):
 *   - plugin_slug / slug / prefix: every row named <slug> or <slug>_*
 *   - options: an explicit list of option names (max 50)
 * Core option prefixes are refused in both modes, so a slug cannot be aimed at
 * admin_email/siteurl, and bt_mcp_* rows are never returned.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_plugin_settings( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_plugin_settings' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'plugin_slug', 'slug', 'prefix', 'plugin', 'plugin_file', 'plugin_name', 'plugin_dir', 'options' ), 'wp_get_plugin_settings' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read plugin settings.', array( 'status' => 403 ) );
	}

	$slug = '';
	foreach ( array( 'plugin_slug', 'slug', 'prefix', 'plugin', 'plugin_file', 'plugin_name', 'plugin_dir' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$raw = (string) $args[ $key ];
			// "litespeed-cache/litespeed-cache.php" -> "litespeed-cache".
			if ( false !== strpos( $raw, '/' ) ) {
				$parts = explode( '/', trim( $raw ) );
				$raw   = (string) reset( $parts );
			}
			$slug = sanitize_key( $raw );
			break;
		}
	}

	$names = array();
	if ( isset( $args['options'] ) && is_array( $args['options'] ) ) {
		$names = array_slice( array_values( $args['options'] ), 0, BT_MCP_PLUGINS_MAX_OPTIONS );
	}

	if ( '' === $slug && ! $names ) {
		return new WP_Error(
			'bt_mcp_missing_args',
			'Pass plugin_slug (e.g. "rank-math" or "rank_math") or options (an array of option names). Refusing to dump every option on the site.',
			array( 'status' => 400 )
		);
	}

	$refused   = array();
	$out       = array();
	$redact    = array();
	$truncated = false;

	if ( '' !== $slug ) {
		if ( bt_mcp_plugins_core_option_prefix( $slug ) ) {
			return new WP_Error(
				'bt_mcp_core_option_prefix',
				'"' . $slug . '" is (or prefixes) a WordPress core option name. Pass the plugin\'s own slug or option prefix — core settings belong to wp_get_site_settings.',
				array( 'status' => 400 )
			);
		}
		$rows = bt_mcp_plugins_option_rows( $slug );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$out       = $rows['options'];
		$redact    = $rows['redacted_keys'];
		$truncated = ! empty( $rows['truncated'] );
	}

	foreach ( $names as $raw ) {
		$name = is_scalar( $raw ) ? (string) $raw : '';
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9_\-]{0,190}$/', $name ) ) {
			$refused[ (string) $name ] = 'bt_mcp_bad_option_name';
			continue;
		}
		if ( bt_mcp_plugins_core_option_prefix( $name ) ) {
			$refused[ $name ] = 'bt_mcp_core_option_prefix';
			continue;
		}
		if ( 0 === strpos( $name, 'bt_mcp_' ) ) {
			$refused[ $name ] = 'bt_mcp_not_a_plugin_option';
			continue;
		}
		if ( '' !== $slug ) {
			$variants = array( $slug, str_replace( '-', '_', $slug ) );
			$fits     = false;
			foreach ( $variants as $variant ) {
				if ( $name === $variant || 0 === strpos( $name, $variant . '_' ) ) {
					$fits = true;
					break;
				}
			}
			if ( ! $fits ) {
				$refused[ $name ] = 'bt_mcp_outside_slug';
				continue;
			}
		}
		$value = get_option( $name, null );
		if ( null === $value ) {
			$refused[ $name ] = 'bt_mcp_option_missing';
			continue;
		}
		if ( bt_mcp_plugins_is_secret_key( $name ) ) {
			$out[ $name ] = '[REDACTED]';
			$redact[]     = $name;
			continue;
		}
		$clean = bt_mcp_plugins_redact_value( $value, $name );
		if ( $clean !== $value ) {
			$redact[] = $name;
		}
		$out[ $name ] = $clean;
	}

	$result = array(
		'slug'     => $slug,
		'count'    => count( $out ),
		'options'  => $out,
		'redacted' => array_values( array_unique( $redact ) ),
		'note'     => 'Values whose key looks like a credential, or whose value is token-shaped, are replaced with [REDACTED]. Core options are never reachable here.',
	);
	if ( $refused ) {
		$result['refused'] = $refused;
	}
	return $result;
}
