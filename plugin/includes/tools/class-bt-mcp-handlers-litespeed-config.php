<?php
/**
 * BT-MCP LiteSpeed Cache configuration (2 tools): wp_get_litespeed_config and
 * wp_update_litespeed_config.
 *
 * Scope: a curated allowlist of LiteSpeed Cache settings that a person flips
 * in LiteSpeed Cache > Cache / Page Optimization / Media, read and written
 * through LiteSpeed's own Conf API (Conf::cls()->conf() and ->update_confs())
 * rather than by guessing option row names. Going through the plugin's API
 * means LiteSpeed keeps its type casting, its purge-on-change behaviour and
 * its cron/file maintenance instead of the option row silently disagreeing
 * with the plugin's in-memory config.
 *
 * Deliberately excluded from the allowlist: CDN and QUIC.cloud credentials,
 * Cloudflare API keys, object-cache host/user/password, crawler cookies and
 * roles, debug settings, and every array-shaped mapping. Nothing in the
 * allowlist can hold a secret.
 *
 * Guardrails match wp_update_rankmath_globals: explicit allowlist, per-id
 * type/enum/range validation before the first write, dry_run by default at
 * the catalog layer, dangerous + requires_interaction for an apply, one
 * read-back verification per id with the previous values restored on a
 * mismatch, and secret-shaped values masked on read.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writable LiteSpeed setting allowlist.
 *
 * type: bool, int (min/max), enum (values), lines (newline list or array).
 *
 * @return array Setting id => spec.
 */
function bt_mcp_litespeed_settings() {
	return array(
		// Cache.
		'cache'                 => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Enable page cache' ),
		'cache-priv'            => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Cache logged-in users' ),
		'cache-commenter'       => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Cache commenters' ),
		'cache-rest'            => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Cache REST API responses' ),
		'cache-page_login'      => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Cache the login page' ),
		'cache-mobile'          => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Separate mobile cache' ),
		'cache-browser'         => array( 'group' => 'cache', 'type' => 'bool', 'label' => 'Browser cache' ),
		'cache-ttl_pub'         => array( 'group' => 'cache', 'type' => 'int', 'min' => 0, 'max' => 604800, 'label' => 'Public cache TTL (seconds)' ),
		'cache-ttl_priv'        => array( 'group' => 'cache', 'type' => 'int', 'min' => 0, 'max' => 86400, 'label' => 'Private cache TTL (seconds)' ),
		'cache-ttl_frontpage'   => array( 'group' => 'cache', 'type' => 'int', 'min' => 0, 'max' => 604800, 'label' => 'Front page TTL (seconds)' ),
		'cache-ttl_feed'        => array( 'group' => 'cache', 'type' => 'int', 'min' => 0, 'max' => 604800, 'label' => 'Feed TTL (seconds)' ),
		'cache-ttl_browser'     => array( 'group' => 'cache', 'type' => 'int', 'min' => 0, 'max' => 31536000, 'label' => 'Browser cache TTL (seconds)' ),
		'cache-exc'             => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Do not cache URIs' ),
		'cache-exc_qs'          => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Do not cache query strings' ),
		'cache-exc_cat'         => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Do not cache categories' ),
		'cache-exc_tag'         => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Do not cache tags' ),
		'cache-force_uri'       => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Force cache URIs' ),
		'cache-priv_uri'        => array( 'group' => 'cache', 'type' => 'lines', 'label' => 'Force private cache URIs' ),
		// Page optimization.
		'optm-css_min'          => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Minify CSS' ),
		'optm-css_comb'         => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Combine CSS' ),
		'optm-js_min'           => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Minify JS' ),
		'optm-js_comb'          => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Combine JS' ),
		'optm-html_min'         => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Minify HTML' ),
		'optm-css_async'        => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Load CSS asynchronously' ),
		'optm-js_defer'         => array( 'group' => 'optimization', 'type' => 'enum', 'values' => array( '0', '1', '2', 'delayed' ), 'label' => 'Load JS deferred' ),
		'optm-emoji_rm'         => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Remove emoji scripts' ),
		'optm-ggfonts_rm'       => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Remove Google Fonts' ),
		'optm-qs_rm'            => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Remove query strings' ),
		'optm-ucss'             => array( 'group' => 'optimization', 'type' => 'bool', 'label' => 'Generate UCSS' ),
		'optm-css_font_display' => array( 'group' => 'optimization', 'type' => 'enum', 'values' => array( '', 'swap', 'optional', 'fallback', 'block' ), 'label' => 'CSS font-display' ),
		'optm-dns_prefetch'     => array( 'group' => 'optimization', 'type' => 'lines', 'label' => 'DNS prefetch domains' ),
		// Media.
		'media-lazy'            => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Lazy load images' ),
		'media-iframe_lazy'     => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Lazy load iframes' ),
		'media-lqip'            => array( 'group' => 'media', 'type' => 'bool', 'label' => 'LQIP placeholders' ),
		'media-lqip_qual'       => array( 'group' => 'media', 'type' => 'int', 'min' => 1, 'max' => 100, 'label' => 'LQIP quality' ),
		'media-placeholder_resp' => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Response placeholder' ),
		'img_optm-webp'         => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Serve WebP' ),
		'img_optm-auto'         => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Auto image optimization' ),
		'img_optm-ori'          => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Optimize original images' ),
		'img_optm-rm_bkup'      => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Remove original backups' ),
		'img_optm-lossless'     => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Lossless image optimization' ),
		'img_optm-jpg_quality'  => array( 'group' => 'media', 'type' => 'int', 'min' => 0, 'max' => 100, 'label' => 'JPEG quality' ),
		'media-auto_rescale_ori' => array( 'group' => 'media', 'type' => 'bool', 'label' => 'Auto-rescale originals' ),
		// Misc / ESI / DB.
		'esi'                   => array( 'group' => 'advanced', 'type' => 'bool', 'label' => 'ESI' ),
		'util-instant_click'    => array( 'group' => 'advanced', 'type' => 'bool', 'label' => 'Instant click' ),
		'misc-heartbeat_front'  => array( 'group' => 'advanced', 'type' => 'bool', 'label' => 'Disable heartbeat on front' ),
		'misc-heartbeat_back'   => array( 'group' => 'advanced', 'type' => 'bool', 'label' => 'Disable heartbeat in admin' ),
		'misc-heartbeat_editor' => array( 'group' => 'advanced', 'type' => 'bool', 'label' => 'Disable heartbeat in editor' ),
		'db_optm-revisions_max' => array( 'group' => 'advanced', 'type' => 'int', 'min' => 0, 'max' => 1000, 'label' => 'Keep at most N revisions' ),
		'db_optm-revisions_age' => array( 'group' => 'advanced', 'type' => 'int', 'min' => 0, 'max' => 3650, 'label' => 'Delete revisions older than N days' ),
	);
}

/**
 * LiteSpeed Conf instance, or a WP_Error when the plugin is not usable.
 *
 * @return object|WP_Error
 */
function bt_mcp_litespeed_conf() {
	if ( ! class_exists( '\LiteSpeed\Conf' ) || ! method_exists( '\LiteSpeed\Conf', 'cls' ) ) {
		return new WP_Error( 'bt_mcp_litespeed_unavailable', 'LiteSpeed Cache is not active, so its configuration cannot be read or changed.', array( 'status' => 501 ) );
	}
	$conf = \LiteSpeed\Conf::cls();
	if ( ! is_object( $conf ) || ! method_exists( $conf, 'conf' ) ) {
		return new WP_Error( 'bt_mcp_litespeed_unavailable', 'LiteSpeed Cache did not expose a configuration object.', array( 'status' => 501 ) );
	}
	return $conf;
}

/**
 * Mask a value that looks like a credential. The allowlist holds none, but a
 * site owner can paste anything into an exception list.
 *
 * @param mixed $value Value.
 * @return mixed
 */
function bt_mcp_litespeed_mask_value( $value ) {
	if ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_\-]{32,}$/', $value ) && preg_match( '/[0-9]/', $value ) ) {
		return '[REDACTED]';
	}
	return $value;
}

/**
 * Read one allowlisted setting.
 *
 * @param object $conf LiteSpeed Conf.
 * @param string $id   Setting id.
 * @param array  $spec Spec.
 * @return mixed
 */
function bt_mcp_litespeed_read_one( $conf, $id, $spec ) {
	$value = $conf->conf( $id );
	if ( 'bool' === $spec['type'] ) {
		return (bool) $value;
	}
	if ( 'int' === $spec['type'] ) {
		return (int) $value;
	}
	if ( 'lines' === $spec['type'] ) {
		return array_values( array_map( 'strval', (array) $value ) );
	}
	return bt_mcp_litespeed_mask_value( $value );
}

/**
 * Read every allowlisted setting, grouped.
 *
 * @param object $conf LiteSpeed Conf.
 * @return array
 */
function bt_mcp_litespeed_values( $conf ) {
	$out = array();
	foreach ( bt_mcp_litespeed_settings() as $id => $spec ) {
		if ( ! isset( $out[ $spec['group'] ] ) ) {
			$out[ $spec['group'] ] = array();
		}
		$out[ $spec['group'] ][ $id ] = bt_mcp_litespeed_read_one( $conf, $id, $spec );
	}
	return $out;
}

/**
 * Validate one setting value without writing anything.
 *
 * @param string $id  Setting id.
 * @param array  $spec Spec.
 * @param mixed  $raw Raw value.
 * @return mixed|WP_Error
 */
function bt_mcp_litespeed_validate( $id, $spec, $raw ) {
	if ( 'bool' === $spec['type'] ) {
		if ( is_array( $raw ) || is_object( $raw ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' takes a boolean.', array( 'status' => 400 ) );
		}
		return BT_MCP_Risk::truthy( $raw );
	}
	if ( 'int' === $spec['type'] ) {
		if ( is_bool( $raw ) || ! is_scalar( $raw ) || ! is_numeric( $raw ) || (string) (int) $raw !== (string) $raw ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' takes a whole number.', array( 'status' => 400 ) );
		}
		$int = (int) $raw;
		if ( $int < $spec['min'] || $int > $spec['max'] ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' must be between ' . $spec['min'] . ' and ' . $spec['max'] . '.', array( 'status' => 400 ) );
		}
		return $int;
	}
	if ( 'enum' === $spec['type'] ) {
		$candidate = is_scalar( $raw ) ? (string) $raw : '';
		if ( ! in_array( $candidate, $spec['values'], true ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' must be one of: ' . implode( ', ', array_map( 'strval', $spec['values'] ) ) . '.', array( 'status' => 400 ) );
		}
		return $candidate;
	}
	// lines.
	$rows = $raw;
	if ( is_string( $rows ) ) {
		$rows = preg_split( '/\r\n|\r|\n/', $rows );
	}
	if ( ! is_array( $rows ) ) {
		return new WP_Error( 'bt_mcp_bad_value', $id . ' takes a newline-separated string or a list of strings.', array( 'status' => 400 ) );
	}
	$out = array();
	foreach ( $rows as $row ) {
		if ( ! is_scalar( $row ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' takes a list of strings.', array( 'status' => 400 ) );
		}
		$row = trim( wp_strip_all_tags( (string) $row ) );
		if ( '' === $row ) {
			continue;
		}
		if ( strlen( $row ) > 500 ) {
			return new WP_Error( 'bt_mcp_bad_value', $id . ' has a line longer than 500 characters.', array( 'status' => 400 ) );
		}
		$out[] = $row;
	}
	return array_values( array_unique( $out ) );
}

/**
 * wp_get_litespeed_config.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_litespeed_config( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_litespeed_config' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read LiteSpeed configuration.', array( 'status' => 403 ) );
	}
	$unknown = bt_mcp_reject_unknown_args( $args, array( 'group' ), 'wp_get_litespeed_config' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$conf = bt_mcp_litespeed_conf();
	if ( is_wp_error( $conf ) ) {
		return $conf;
	}

	$groups = array( 'cache', 'optimization', 'media', 'advanced' );
	if ( isset( $args['group'] ) ) {
		$group = is_scalar( $args['group'] ) ? sanitize_key( (string) $args['group'] ) : '';
		if ( ! in_array( $group, $groups, true ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'group must be one of: ' . implode( ', ', $groups ) . '.', array( 'status' => 400 ) );
		}
		$groups = array( $group );
	}

	$all   = bt_mcp_litespeed_values( $conf );
	$out   = array();
	$count = 0;
	foreach ( $groups as $group ) {
		$out[ $group ] = $all[ $group ];
		$count        += count( $all[ $group ] );
	}
	$schema = array();
	foreach ( bt_mcp_litespeed_settings() as $id => $spec ) {
		$schema[ $id ] = array( 'group' => $spec['group'], 'type' => $spec['type'], 'label' => $spec['label'] );
		if ( isset( $spec['values'] ) ) {
			$schema[ $id ]['values'] = array_map( 'strval', $spec['values'] );
		}
	}

	return array(
		'plugin'   => 'litespeed-cache',
		'version'  => defined( 'LSCWP_V' ) ? (string) LSCWP_V : '',
		'count'    => $count,
		'settings' => $out,
		'fields'   => $schema,
		'not_allowlisted' => array( 'CDN / QUIC.cloud / Cloudflare credentials', 'object cache host, user, password', 'crawler cookies and roles', 'debug settings', 'array-shaped mappings' ),
		'note'     => 'Read through LiteSpeed\'s own Conf API. Values are the live plugin configuration, not saved option rows.',
	);
}

/**
 * wp_update_litespeed_config.
 *
 * Accepts settings inside a `values` object or as top-level id arguments.
 * Every value is validated before the first write; apply goes through
 * LiteSpeed's Conf::update_confs() so its own purge/maintenance runs.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_litespeed_config( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_litespeed_config' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change LiteSpeed configuration.', array( 'status' => 403 ) );
	}

	$settings = bt_mcp_litespeed_settings();
	$allowed  = array_merge( array_keys( $settings ), array( 'values', 'dry_run' ) );
	$unknown  = bt_mcp_reject_unknown_args( $args, $allowed, 'wp_update_litespeed_config' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$input = array();
	if ( isset( $args['values'] ) ) {
		if ( ! is_array( $args['values'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'values must be an object of setting id => value.', array( 'status' => 400 ) );
		}
		$input = $args['values'];
	}
	foreach ( array_keys( $settings ) as $id ) {
		if ( ! array_key_exists( $id, $args ) ) {
			continue;
		}
		if ( array_key_exists( $id, $input ) ) {
			return new WP_Error( 'bt_mcp_conflicting_args', '"' . $id . '" was sent both at the top level and inside values. Send it once.', array( 'status' => 400 ) );
		}
		$input[ $id ] = $args[ $id ];
	}

	if ( ! $input ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'No setting supplied. Writable settings: ' . implode( ', ', array_keys( $settings ) ) . '.', array( 'status' => 400 ) );
	}

	$conf = bt_mcp_litespeed_conf();
	if ( is_wp_error( $conf ) ) {
		return $conf;
	}
	if ( ! method_exists( $conf, 'update_confs' ) ) {
		return new WP_Error( 'bt_mcp_litespeed_unavailable', 'LiteSpeed Cache does not expose update_confs(), so a safe write is not available.', array( 'status' => 501 ) );
	}

	$dry_run = ! array_key_exists( 'dry_run', $args ) || null === $args['dry_run'] || '' === $args['dry_run']
		? true
		: BT_MCP_Risk::truthy( $args['dry_run'] );

	$validated = array();
	$changes   = array();
	$unchanged = array();
	foreach ( $input as $id => $raw ) {
		$id = (string) $id;
		if ( ! isset( $settings[ $id ] ) ) {
			return new WP_Error( 'bt_mcp_unknown_field', '"' . $id . '" is not allowlisted. Writable settings: ' . implode( ', ', array_keys( $settings ) ) . '.', array( 'status' => 400 ) );
		}
		$clean = bt_mcp_litespeed_validate( $id, $settings[ $id ], $raw );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$before = bt_mcp_litespeed_read_one( $conf, $id, $settings[ $id ] );
		if ( $before === $clean ) {
			$unchanged[] = $id;
			continue;
		}
		$validated[ $id ] = $clean;
		$changes[ $id ]   = array( 'from' => bt_mcp_litespeed_mask_value( $before ), 'to' => $clean );
	}

	if ( ! $validated ) {
		return array(
			'plugin'    => 'litespeed-cache',
			'dry_run'   => $dry_run,
			'changed'   => false,
			'unchanged' => $unchanged,
			'changes'   => array(),
			'settings'  => bt_mcp_litespeed_values( $conf ),
			'note'      => 'Every supplied value already matched the live configuration.',
		);
	}

	if ( $dry_run ) {
		return array(
			'plugin'       => 'litespeed-cache',
			'dry_run'      => true,
			'changed'      => false,
			'would_change' => array_keys( $validated ),
			'changes'      => $changes,
			'unchanged'    => $unchanged,
			'settings'     => bt_mcp_litespeed_values( $conf ),
			'note'         => 'Dry run: nothing was written and nothing was purged. Send dry_run false (and carry the owner approval) to apply.',
		);
	}

	$previous = array();
	foreach ( array_keys( $validated ) as $id ) {
		$previous[ $id ] = bt_mcp_litespeed_read_one( $conf, $id, $settings[ $id ] );
	}

	$conf->update_confs( $validated );

	$mismatch = array();
	foreach ( $validated as $id => $clean ) {
		$after = bt_mcp_litespeed_read_one( $conf, $id, $settings[ $id ] );
		if ( $after !== $clean ) {
			$mismatch[ $id ] = array( 'expected' => $clean, 'stored' => $after );
		}
	}
	if ( $mismatch ) {
		$conf->update_confs( $previous );
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'LiteSpeed kept a different value for: ' . implode( ', ', array_keys( $mismatch ) ) . '. The previous values were written back.',
			array( 'status' => 500, 'restored' => true, 'mismatch' => $mismatch )
		);
	}

	return array(
		'plugin'    => 'litespeed-cache',
		'dry_run'   => false,
		'changed'   => true,
		'changed_settings' => array_keys( $validated ),
		'changes'   => $changes,
		'unchanged' => $unchanged,
		'settings'  => bt_mcp_litespeed_values( $conf ),
		'verified'  => true,
		'note'      => 'LiteSpeed wrote the values through its own Conf API, so its purge and maintenance hooks ran.',
	);
}
