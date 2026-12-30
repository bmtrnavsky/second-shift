<?php
/**
 * BT-MCP plugin write handlers (3 tools, all dangerous): wp_activate_plugin,
 * wp_deactivate_plugin, wp_update_plugin.
 *
 * Borrow: easy-mcp-ai/includes/tools/plugins/class-activate-plugin.php
 * (validate_plugin, network-only refusal, the unexpected_output distinction,
 * clearing `recently_activated`), class-deactivate-plugin.php (own-plugin
 * refusal), class-update-plugin.php and trait-lifecycle-guard.php (file_mods and
 * filesystem preconditions, WP_Ajax_Upgrader_Skin message capture, the "already
 * up to date" distinction, URL redaction in upgrader output). GPLv2+.
 *
 * Rewritten, not copied: no install/delete/uninstall and no approvals gate
 * (PORT-PLAN section 2.1); the upgrader only runs on the offer WordPress already
 * stored, and the installed version is read back from get_plugins() afterwards.
 *
 * Danger: these three change site behaviour or replace files. All three are
 * pinned to the designated admin user by BT_MCP_Capabilities::check_call();
 * activate_plugin / update_plugins is checked again here.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-plugins.php';
require_once __DIR__ . '/class-bt-mcp-handlers-snapshots.php';

/**
 * Replace every URL in upgrader output with its scheme, host, port and
 * "/[redacted]": keeping the host shows where WordPress went without shipping
 * a signed download query string. Port of Easy's Lifecycle_Guard::redact_urls().
 *
 * @param string $text Message.
 * @return string
 */
function bt_mcp_plugins_redact_urls( $text ) {
	$redacted = preg_replace_callback(
		'~(?:\b([a-z][a-z0-9+.\-]*):)?//(?:[^\s/?#<>"\']*@)?([a-z0-9](?:[a-z0-9.\-]*[a-z0-9])?|\[[0-9a-f:.]+\])(:\d+)?(?:(?!&\#\d+;)[^\s<>"\'])*~i',
		static function ( $m ) {
			$scheme = '' !== $m[1] ? strtolower( $m[1] ) . ':' : '';
			$port   = isset( $m[3] ) ? $m[3] : '';
			return $scheme . '//' . $m[2] . $port . '/[redacted]';
		},
		(string) $text
	);
	return null === $redacted ? '[message withheld: it could not be checked for credentials]' : $redacted;
}

/**
 * Strip tags and redact credentials from an upgrader message. A signed download
 * URL becomes scheme://host/[redacted], so the query string never reaches the
 * tool result. Port of Easy's Lifecycle_Guard::redact_urls().
 *
 * @param mixed $text Message.
 * @return string
 */
function bt_mcp_plugins_safe_text( $text ) {
	$text = is_scalar( $text ) ? (string) $text : '';
	$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback only.
	$text = bt_mcp_plugins_redact_urls( $text );
	$text = function_exists( 'bt_mcp_system_redact' ) ? bt_mcp_system_redact( $text ) : $text;
	return strlen( $text ) > 500 ? substr( $text, 0, 497 ) . '...' : $text;
}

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
/**
 * wp_activate_plugin: activate one installed plugin and confirm it is active.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_activate_plugin( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_activate_plugin' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'plugin' ), 'wp_activate_plugin' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$plugin = bt_mcp_plugins_file( $args, 'wp_activate_plugin' );
	if ( is_wp_error( $plugin ) ) {
		return $plugin;
	}
	if ( ! current_user_can( 'activate_plugin', $plugin ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot activate this plugin.', array( 'status' => 403 ) );
	}
	if ( is_multisite() && function_exists( 'is_network_only_plugin' ) && is_network_only_plugin( $plugin ) ) {
		return new WP_Error( 'bt_mcp_network_unsupported', 'This plugin can only be activated network-wide, which needs a super-admin identity model Second Shift MCP does not implement. Activate it in wp-admin Network Admin -> Plugins.', array( 'status' => 403 ) );
	}

	$header   = bt_mcp_plugins_header( $plugin );
	if ( is_wp_error( $header ) ) {
		return $header;
	}
	$was_active = is_plugin_active( $plugin );
	$name       = isset( $header['Name'] ) ? (string) $header['Name'] : $plugin;
	$version    = isset( $header['Version'] ) ? (string) $header['Version'] : '';

	if ( $was_active ) {
		return array(
			'activated'     => true,
			'changed'       => false,
			'plugin'        => $plugin,
			'name'          => $name,
			'version'       => $version,
			'verified'      => true,
			'note'          => 'The plugin was already active; nothing was changed.',
		);
	}

	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_activate_plugin',
		array(
			'action' => 'plugin_off',
			'plugin' => $plugin,
		),
		array( 'target' => $plugin, 'revert_on_timeout' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$result  = activate_plugin( $plugin, '', false, true );
	$warning = '';
	if ( is_wp_error( $result ) ) {
		if ( 'unexpected_output' !== $result->get_error_code() || ! is_plugin_active( $plugin ) ) {
			BT_MCP_Change_Guard::cancel_change( $guard );
			return new WP_Error( 'bt_mcp_activate_failed', wp_strip_all_tags( (string) $result->get_error_message() ), array( 'status' => 500 ) );
		}
		$warning = 'The plugin produced output while activating (it is active now): ' . bt_mcp_system_plain_text( $result->get_error_message(), 300 );
	}

	// WordPress keeps a "recently activated" list; leaving the row there makes
	// the plugin look newly activated on every later request.
	$recent = (array) get_option( 'recently_activated', array() );
	if ( isset( $recent[ $plugin ] ) ) {
		unset( $recent[ $plugin ] );
		update_option( 'recently_activated', $recent, false );
	}

	BT_MCP_Change_Guard::maybe_kill( 'after_change' );
	$active = is_plugin_active( $plugin );
	$fresh  = bt_mcp_plugins_header( $plugin );
	$out    = array(
		'activated' => $active,
		'changed'   => $active,
		'plugin'    => $plugin,
		'name'      => $name,
		'version'   => is_wp_error( $fresh ) ? $version : ( isset( $fresh['Version'] ) ? (string) $fresh['Version'] : $version ),
		'verified'  => $active,
	);
	if ( '' !== $warning ) {
		$out['warning'] = $warning;
	}
	if ( ! $active ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		$out['error']   = 'bt_mcp_activate_unverified';
		$out['message'] = 'WordPress reported no error but is_plugin_active() is still false. Treat the plugin as inactive.';
		return $out;
	}
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge( $out, $health );
}

/**
 * wp_deactivate_plugin: deactivate one plugin and confirm it is inactive.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_deactivate_plugin: deactivate one plugin and confirm it is inactive.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_deactivate_plugin( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_deactivate_plugin' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'plugin' ), 'wp_deactivate_plugin' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$plugin = bt_mcp_plugins_file( $args, 'wp_deactivate_plugin' );
	if ( is_wp_error( $plugin ) ) {
		return $plugin;
	}
	if ( $plugin === bt_mcp_plugins_own() || 'mcp-adapter' === strtok( $plugin, '/' ) ) {
		return new WP_Error( 'bt_mcp_self_deactivate', 'Refusing to deactivate Second Shift MCP or the MCP Adapter: the request in flight would be cut off. Deactivate it in wp-admin.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'activate_plugin', $plugin ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot deactivate this plugin.', array( 'status' => 403 ) );
	}
	if ( is_multisite() && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin ) ) {
		return new WP_Error( 'bt_mcp_network_unsupported', 'Refusing to deactivate a network-active plugin: Second Shift does not change network-wide plugins. Deactivate it in wp-admin Network Admin -> Plugins.', array( 'status' => 403 ) );
	}
	$header = bt_mcp_plugins_header( $plugin );
	if ( is_wp_error( $header ) ) {
		return $header;
	}

	$dependents = bt_mcp_plugins_dependents( $plugin );
	if ( $dependents ) {
		return new WP_Error(
			'bt_mcp_required_by',
			'Refusing to deactivate "' . $plugin . '": ' . implode( ', ', $dependents ) . ' declare it as a required plugin. Deactivate those first, or WordPress would leave them broken.',
			array( 'status' => 409 )
		);
	}

	$name    = isset( $header['Name'] ) ? (string) $header['Name'] : $plugin;
	$version = isset( $header['Version'] ) ? (string) $header['Version'] : '';
	if ( ! is_plugin_active( $plugin ) ) {
		return array(
			'deactivated' => true,
			'changed'     => false,
			'plugin'      => $plugin,
			'name'        => $name,
			'version'     => $version,
			'verified'    => true,
			'note'        => 'The plugin was already inactive; nothing was changed.',
		);
	}

	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_deactivate_plugin',
		array(
			'action' => 'plugin_on',
			'plugin' => $plugin,
		),
		array( 'target' => $plugin, 'repair' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	deactivate_plugins( array( $plugin ), true );
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );
	$inactive = ! is_plugin_active( $plugin );
	$out      = array(
		'deactivated' => $inactive,
		'changed'     => $inactive,
		'plugin'      => $plugin,
		'name'        => $name,
		'version'     => $version,
		'verified'    => $inactive,
	);
	if ( ! $inactive ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return $out;
	}
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge( $out, $health );
}

/**
 * wp_update_plugin: run the update WordPress already offers, then read the
 * installed version back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_update_plugin: run the update WordPress already offers, then read the
 * installed version back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_plugin( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_plugin' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_plugins_reject_unknown_args( $args, array( 'plugin' ), 'wp_update_plugin' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$plugin = bt_mcp_plugins_file( $args, 'wp_update_plugin' );
	if ( is_wp_error( $plugin ) ) {
		return $plugin;
	}
	if ( $plugin === bt_mcp_plugins_own() || 'mcp-adapter' === strtok( $plugin, '/' ) ) {
		return new WP_Error( 'bt_mcp_self_update', 'Second Shift MCP cannot update itself or the MCP Adapter over MCP: replacing files mid-request would cut off this connection. Update it in wp-admin.', array( 'status' => 400 ) );
	}
	if ( is_multisite() && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin ) ) {
		return new WP_Error( 'bt_mcp_network_unsupported', 'This plugin is active across the network, and its files are shared by every site. Second Shift does not update network-wide plugins; update it in Network Admin -> Plugins.', array( 'status' => 403 ) );
	}
	if ( ! current_user_can( 'update_plugins' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot update plugins on this site.', array( 'status' => 403 ) );
	}
	if ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'plugin_update' ) ) {
		return new WP_Error( 'bt_mcp_file_mods_disabled', 'File modifications are disabled on this site (DISALLOW_FILE_MODS), so plugins cannot be updated here.', array( 'status' => 403 ) );
	}

	$header = bt_mcp_plugins_header( $plugin );
	if ( is_wp_error( $header ) ) {
		return $header;
	}
	$name = isset( $header['Name'] ) ? (string) $header['Name'] : $plugin;
	$old  = isset( $header['Version'] ) ? (string) $header['Version'] : '';

	$offer = bt_mcp_plugins_offer( $plugin );
	if ( ! $offer || empty( $offer['new_version'] ) ) {
		return new WP_Error(
			'bt_mcp_no_update',
			'WordPress has no update offer stored for "' . $plugin . '" (installed ' . $old . '). Open Dashboard -> Updates once so WordPress checks wordpress.org; this tool does not make that request itself.',
			array( 'status' => 409 )
		);
	}
	$new = (string) $offer['new_version'];
	if ( ! version_compare( $new, $old, '>' ) ) {
		return new WP_Error( 'bt_mcp_no_update', '"' . $plugin . '" is already at version ' . $old . '; the stored offer (' . $new . ') is not newer. Nothing was changed.', array( 'status' => 409 ) );
	}

	foreach ( array( 'update.php', 'plugin.php', 'file.php', 'class-wp-upgrader.php', 'class-wp-ajax-upgrader-skin.php' ) as $include ) {
		$path = ABSPATH . 'wp-admin/includes/' . $include;
		if ( file_exists( $path ) ) {
			require_once $path;
		}
	}
	if ( ! class_exists( 'Plugin_Upgrader' ) || ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
		return new WP_Error( 'bt_mcp_upgrader_unavailable', 'The WordPress plugin upgrader classes are not available on this install, so the update cannot run.', array( 'status' => 500 ) );
	}
	if ( function_exists( 'get_filesystem_method' ) ) {
		$method = get_filesystem_method( array(), WP_PLUGIN_DIR );
		if ( 'direct' !== $method ) {
			return new WP_Error( 'bt_mcp_filesystem_unavailable', 'WordPress would have to write plugin files over ' . strtoupper( (string) $method ) . ' (it has no direct filesystem access), which needs credentials this tool cannot supply. Update in wp-admin instead.', array( 'status' => 409 ) );
		}
	}
	// Before-update snapshot gate: off by default; when on, refuses until a
	// finished snapshot covers this update. Changes nothing either way.
	$snapshot_gate = bt_mcp_snapshot_before_update_gate( 'plugin', $plugin );
	if ( is_wp_error( $snapshot_gate ) ) {
		return $snapshot_gate;
	}

	$guard = BT_MCP_Change_Guard::begin_update( 'plugin', $plugin );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$lock_ok = BT_MCP_Change_Guard::ensure_lock();
	if ( is_wp_error( $lock_ok ) ) {
		return $lock_ok;
	}
	$skin     = new WP_Ajax_Upgrader_Skin();
	$upgrader = new Plugin_Upgrader( $skin );
	$result   = $upgrader->bulk_upgrade( array( $plugin ) );
	BT_MCP_Change_Guard::maybe_kill( 'after_swap' );

	$messages = method_exists( $skin, 'get_upgrade_messages' ) ? (array) $skin->get_upgrade_messages() : array();
	$clean    = array();
	foreach ( array_slice( $messages, -20 ) as $message ) {
		$line = bt_mcp_plugins_safe_text( $message );
		if ( '' !== $line ) {
			$clean[] = $line;
		}
	}
	$messages = $clean;
	$skin_err = method_exists( $skin, 'get_errors' ) ? $skin->get_errors() : false;

	if ( is_wp_error( $result ) ) {
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( 'bt_mcp_update_failed', bt_mcp_plugins_safe_text( $result->get_error_message() ), array( 'status' => 500 ) ) );
	}
	$single = ( is_array( $result ) && array_key_exists( $plugin, $result ) ) ? $result[ $plugin ] : false;
	if ( is_wp_error( $single ) ) {
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( 'bt_mcp_update_failed', bt_mcp_plugins_safe_text( $single->get_error_message() ), array( 'status' => 500 ) ) );
	}
	// Core's upgrader returns true only for "already up to date"; a real
	// update returns run()'s result array (source, destination, ...).
	if ( true !== $single && ! ( is_array( $single ) && $single ) ) {
		$why = '';
		if ( is_wp_error( $skin_err ) ) {
			$why = ' ' . bt_mcp_plugins_safe_text( $skin_err->get_error_message() );
		} elseif ( $messages ) {
			$why = ' ' . implode( ' ', array_slice( $messages, -3 ) );
		}
		return BT_MCP_Change_Guard::failed_update( $guard, new WP_Error( 'bt_mcp_update_failed', 'Plugin update failed for "' . $plugin . '".' . $why, array( 'status' => 500 ) ) );
	}

	if ( function_exists( 'wp_clean_plugins_cache' ) ) {
		wp_clean_plugins_cache();
	}
	$fresh   = bt_mcp_plugins_header( $plugin );
	$current = is_wp_error( $fresh ) ? '' : ( isset( $fresh['Version'] ) ? (string) $fresh['Version'] : '' );
	$ok      = ( '' !== $current && version_compare( $current, $old, '>' ) );

	$health = BT_MCP_Change_Guard::finish_update( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge(
		array(
			'updated'     => $ok,
			'verified'    => $ok,
			'plugin'      => $plugin,
			'name'        => $name,
			'old_version' => $old,
			'new_version' => $current,
			'offered'     => $new,
			'active'      => is_plugin_active( $plugin ),
			'messages'    => $messages,
		),
		$health
	);
}

/**
 * Strip tags and redact credentials from an upgrader message.
 *
 * @param mixed $text Message.
 * @return string
 */
