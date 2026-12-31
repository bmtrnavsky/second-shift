<?php
/**
 * Card 4B tests: roll back or shut off every other change that can break the
 * site (plugins, themes, blocksy, templates, CSS, theme mods, settings,
 * permalinks, other plugins' actions, crash recovery and YOLO L1).
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;

function c4b_ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function c4b_eq( $actual, $expected, $label ) {
	return c4b_ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 300 ) . ', want ' . substr( var_export( $expected, true ), 0, 300 ) . ')' );
}

function c4b_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return c4b_ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return c4b_eq( $result->get_error_code(), $expected, $label );
}

function c4b_noerr( $result, $label ) {
	return c4b_ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function c4b_data( $result, $key ) {
	if ( ! is_wp_error( $result ) ) {
		return null;
	}
	$data = $result->get_error_data();
	return is_array( $data ) && array_key_exists( $key, $data ) ? $data[ $key ] : null;
}

function c4b_run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function c4b_plugin_file( $plugin ) {
	return WP_PLUGIN_DIR . '/' . $plugin;
}

function c4b_write_plugin( $plugin, $text ) {
	$file = c4b_plugin_file( $plugin );
	if ( ! is_dir( dirname( $file ) ) ) {
		@mkdir( dirname( $file ), 0777, true );
	}
	file_put_contents( $file, $text );
}

function c4b_write_theme( $slug, $text ) {
	$dir = get_theme_root() . '/' . $slug;
	if ( ! is_dir( $dir ) ) {
		@mkdir( $dir, 0777, true );
	}
	file_put_contents( $dir . '/style.css', $text );
}

/**
 * Create the fixture plugin file whose callback owns the acme ability, before
 * abilities register at init.
 */
function c4b_prepare_files() {
	$file = c4b_plugin_file( 'acme-tools/acme-tools.php' );
	if ( ! is_dir( dirname( $file ) ) ) {
		@mkdir( dirname( $file ), 0777, true );
	}
	file_put_contents(
		$file,
		"<?php\n/* Plugin Name: Acme Tools */\n// Version: 1.0\nfunction c4b_acme_run( \$input ) {\n\tif ( ! empty( \$input['break'] ) ) {\n\t\tupdate_option( 'c4b_acme_broken', 1 );\n\t} else {\n\t\tupdate_option( 'c4b_acme_ok', 1 );\n\t}\n\treturn array( 'done' => true );\n}\n"
	);
	if ( ! function_exists( 'c4b_acme_run' ) ) {
		require_once $file;
	}
}

function c4b_mystery_run( $input ) {
	update_option( 'c4b_acme_broken', 1 );
	return array( 'done' => true );
}

function c4b_register_abilities() {
	$read = array( 'readonly' => false, 'destructive' => false, 'idempotent' => false );
	wp_register_ability(
		'acme-tools/change-setting',
		array(
			'label'               => 'Change an Acme setting',
			'description'         => 'Changes one Acme setting.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'break' => array( 'type' => 'boolean' ) ),
			),
			'execute_callback'    => 'c4b_acme_run',
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
			'meta'                => array( 'annotations' => $read ),
		)
	);
	wp_register_ability(
		'mystery/change-setting',
		array(
			'label'               => 'Change a mystery setting',
			'description'         => 'Changes one setting.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'break' => array( 'type' => 'boolean' ) ),
			),
			'execute_callback'    => 'c4b_mystery_run',
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
			'meta'                => array( 'annotations' => $read ),
		)
	);
}

function c4b_reset() {
	bt_mcp_test_reset();
	$GLOBALS['filters']           = array();
	$GLOBALS['wp_filter']         = array();
	$GLOBALS['stub_filter_hooks'] = true;
	add_filter( 'wp_register_ability_args', array( 'BT_MCP_Ability_Owner', 'note' ), PHP_INT_MAX, 2 );
	$GLOBALS['probes']            = array();
	update_option( 'bt_mcp_mode', 'smart' );
	delete_option( 'bt_mcp_open_change' );
	delete_option( 'bt_mcp_change_lock' );
	BT_MCP_Change_Lock::release();
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;
	$GLOBALS['no_named_lock'] = false;

	c4b_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.7.2\n" );
	c4b_write_plugin( 'aaa-bad/aaa-bad.php', "<?php\n/* Plugin Name: AAA Bad */\n// Version: 1.0\n" );
	c4b_write_plugin( 'breaks/breaks.php', "<?php\n/* Plugin Name: Breaks */\n// Version: 1.0\n" );
	$GLOBALS['plugins']['acme-tools/acme-tools.php'] = array( 'Name' => 'Acme Tools', 'Version' => '1.0', 'RequiresPlugins' => '' );
	$GLOBALS['plugins']['aaa-bad/aaa-bad.php']       = array( 'Name' => 'AAA Bad', 'Version' => '1.0', 'RequiresPlugins' => '' );
	$GLOBALS['plugins']['breaks/breaks.php']         = array( 'Name' => 'Breaks', 'Version' => '1.0', 'RequiresPlugins' => '' );

	c4b_write_theme( 'blocksy', "/* Theme Name: Blocksy */\n/* Version: 2.0.9 */\n" );
	c4b_write_theme( 'crashy', "/* Theme Name: Crashy */\n/* Version: 1.0 */\n/* BREAKS_SITE */\n" );
	$GLOBALS['themes'] = array(
		'blocksy' => array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'block' => true ),
		'crashy'  => array( 'exists' => true, 'name' => 'Crashy', 'version' => '1.0', 'block' => false ),
	);
	$GLOBALS['active'] = 'blocksy';
	update_option( 'stylesheet', 'blocksy' );
	update_option( 'template', 'blocksy' );

	$GLOBALS['c4b_site_down']     = false;
	$GLOBALS['c4b_site_unknown']  = false;
	$GLOBALS['c4b_break_login']   = false;
	$GLOBALS['c4b_theme_requires'] = '';
	$GLOBALS['c4b_template_post'] = 0;
	$GLOBALS['c4b_template_marker'] = 'BREAKS_SITE';
	$GLOBALS['c4b_css_marker']    = 'BREAKS_SITE';
	$GLOBALS['c4b_break_mod']     = '';
	$GLOBALS['c4b_break_blogname'] = '';
	$GLOBALS['c4b_fail_always']   = false;
	$GLOBALS['c4b_wpcode_breaks'] = false;
	$GLOBALS['remote_get_handler'] = 'c4b_site_handler';
}

/**
 * Loopback site model: each fixture breaks the matching page while the bad
 * state is active.
 */
function c4b_site_handler( $url, $args = array() ) {
	if ( ! empty( $GLOBALS['c4b_site_unknown'] ) ) {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	}
	if ( ! empty( $GLOBALS['c4b_site_down'] ) ) {
		return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
	}
	$path = (string) parse_url( $url, PHP_URL_PATH );
	$path = '' === $path ? '/' : $path;
	if ( ! empty( $GLOBALS['c4b_break_login'] ) && false !== strpos( $path, 'wp-login.php' ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken login' );
	}
	$active = function_exists( 'is_plugin_active' ) ? (array) $GLOBALS['active_plugins'] : array();
	foreach ( $active as $plugin ) {
		$file = c4b_plugin_file( $plugin );
		if ( ! is_file( $file ) ) {
			continue;
		}
		$src = (string) file_get_contents( $file );
		if ( false !== strpos( $src, 'BREAKS_FRONT' ) && '/' === $path ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => 'boom' );
		}
		if ( false !== strpos( $src, 'HANGS_FRONT' ) && '/' === $path ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		if ( false !== strpos( $src, 'BREAKS_SITE' ) ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => 'boom' );
		}
	}
	$theme = isset( $GLOBALS['active'] ) ? (string) $GLOBALS['active'] : (string) get_option( 'stylesheet' );
	$tfile = get_theme_root() . '/' . $theme . '/style.css';
	if ( is_file( $tfile ) ) {
		$tsrc = (string) file_get_contents( $tfile );
		if ( false !== strpos( $tsrc, 'BREAKS_SITE' ) || ( false !== strpos( $tsrc, 'BREAKS_FRONT' ) && '/' === $path ) ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => 'boom' );
		}
		if ( false !== strpos( $tsrc, 'HANGS_FRONT' ) && '/' === $path ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
	}
	if ( '' !== (string) $GLOBALS['c4b_theme_requires'] && ! in_array( $GLOBALS['c4b_theme_requires'], $active, true ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'theme dependency missing' );
	}
	if ( $GLOBALS['c4b_template_post'] > 0 ) {
		$post = get_post( (int) $GLOBALS['c4b_template_post'] );
		if ( $post && false !== strpos( (string) $post->post_content, (string) $GLOBALS['c4b_template_marker'] ) ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => 'broken template' );
		}
	}
	$css = wp_get_custom_css_post( $theme );
	if ( $css && false !== strpos( (string) $css->post_content, (string) $GLOBALS['c4b_css_marker'] ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken css' );
	}
	if ( '' !== (string) $GLOBALS['c4b_break_mod'] ) {
		$mods = get_option( 'theme_mods_' . $theme, array() );
		if ( is_array( $mods ) && isset( $mods[ $GLOBALS['c4b_break_mod'] ] ) && 'BREAK' === $mods[ $GLOBALS['c4b_break_mod'] ] ) {
			return array( 'response' => array( 'code' => 500 ), 'body' => 'broken theme mod' );
		}
	}
	if ( '' !== (string) $GLOBALS['c4b_break_blogname'] && get_option( 'blogname' ) === $GLOBALS['c4b_break_blogname'] ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken setting' );
	}
	$ext = (array) get_option( 'blocksy_active_extensions', array() );
	if ( in_array( 'trending', array_map( 'strtolower', $ext ), true ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken extension' );
	}
	$acme_broken = (bool) get_option( 'c4b_acme_broken', 0 );
	if ( $acme_broken && ( in_array( 'acme-tools/acme-tools.php', $active, true ) || ! empty( $GLOBALS['c4b_fail_always'] ) ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken ability action' );
	}
	$wpcode = get_option( 'c2_wpcode_snippets', array() );
	if ( ! empty( $GLOBALS['c4b_wpcode_breaks'] ) && is_array( $wpcode ) && ! empty( $wpcode[5]['active'] ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'broken wpcode snippet' );
	}
	if ( '/%post_id%/' === (string) get_option( 'permalink_structure', '' ) && ( '/60' === $path || false !== strpos( (string) $url, '%post_id%' ) ) ) {
		return array( 'response' => array( 'code' => 404 ), 'body' => 'not found' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '<html>home with content</html>' );
}

/* ------------------------------------------------------------------ */

function test_plugin_activate_guard() {
	// A plugin that crashes only on the front page after activation is turned off.
	c4b_reset();
	c4b_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// BREAKS_FRONT\n" );
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'front-page crash after activation is reverted' );
	c4b_eq( c4b_data( $r, 'status' ), 409, 'reverted change is 409' );
	c4b_ok( in_array( 'hello-dolly/hello.php', (array) c4b_data( $r, 'done' ), true ) || false !== strpos( implode( ' ', (array) c4b_data( $r, 'done' ) ), 'hello-dolly/hello.php' ), 'reverted result says the plugin was switched off' );
	c4b_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'bad plugin ends up off' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'reverted activation clears the marker' );
	c4b_eq( BT_MCP_Change_Lock::held(), false, 'reverted activation releases the lock' );

	// Good plugin stays on and reports healthy.
	c4b_reset();
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_noerr( $r, 'good plugin activation succeeds' );
	c4b_eq( $r['health'], 'ok', 'good plugin reports healthy' );
	c4b_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'good plugin stays on' );

	// Plugin that hangs the front page: retried, undone, recheck sees pages
	// come back -> says the change hung the site and was undone.
	c4b_reset();
	c4b_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// HANGS_FRONT\n" );
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'a plugin that hangs the front page is undone' );
	c4b_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'hanging plugin ends up inactive' );
	c4b_eq( c4b_data( $r, 'recheck_unverified' ), false, 'hanging plugin recheck sees pages come back' );
	c4b_eq( c4b_data( $r, 'still_broken' ), false, 'hanging plugin is not still broken after undo' );
	c4b_eq( c4b_data( $r, 'timed_out' ), true, 'hanging plugin marks timed_out' );
	c4b_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'hung the site' ) && false !== stripos( $r->get_error_message(), 'undone' ), 'hanging plugin says it hung the site and was undone (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'hanging plugin rollback clears the marker' );
	c4b_eq( BT_MCP_Change_Lock::held(), false, 'hanging plugin rollback releases the lock' );

	// Slow server with a harmless plugin: after-check AND recheck keep timing
	// out -> keep it undone, say the server could not be checked, never claim
	// the plugin broke or hung the site.
	c4b_reset();
	$GLOBALS['c4b_slow_count'] = 0;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		++$GLOBALS['c4b_slow_count'];
		// First 3 baseline calls (home, login, ajax) answer ok; after activation, server stays slow.
		if ( $GLOBALS['c4b_slow_count'] > 3 ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>home with content</html>' );
	};
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'harmless plugin on a slow server is undone as a precaution' );
	c4b_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'harmless plugin stays undone when server cannot be checked' );
	c4b_eq( c4b_data( $r, 'recheck_unverified' ), true, 'slow-server rollback flags recheck_unverified' );
	c4b_eq( c4b_data( $r, 'still_broken' ), false, 'slow-server rollback is not still_broken' );
	c4b_eq( c4b_data( $r, 'timed_out' ), true, 'slow-server rollback marks timed_out' );
	c4b_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'server could not be checked' ), 'slow-server rollback says server could not be checked (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );
	c4b_ok( is_wp_error( $r ) && false === stripos( $r->get_error_message(), 'broke the site' ) && false === stripos( $r->get_error_message(), 'hung the site' ), 'slow-server rollback never claims the plugin broke or hung the site' );

	// Theme switch that hangs the front page is undone and says hung the site.
	c4b_reset();
	c4b_write_theme( 'hangy', "/* Theme Name: Hangy */\n/* Version: 1.0 */\n/* HANGS_FRONT */\n" );
	$GLOBALS['themes']['hangy'] = array( 'exists' => true, 'name' => 'Hangy', 'version' => '1.0', 'block' => false );
	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'hangy' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'a theme switch that hangs the front page is undone' );
	c4b_eq( get_stylesheet(), 'blocksy', 'previous theme is restored after hang' );
	c4b_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'hung the site' ), 'hanging theme says it hung the site (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );

	// Settings change whose after-check times out keeps the change and says unverified.
	c4b_reset();
	$GLOBALS['c4b_slow_settings'] = 0;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		++$GLOBALS['c4b_slow_settings'];
		if ( $GLOBALS['c4b_slow_settings'] > 3 ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>home with content</html>' );
	};
	$r = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'Slow Settings Name' ) );
	c4b_noerr( $r, 'settings change keeps today behavior on after-check timeout' );
	c4b_eq( is_array( $r ) && isset( $r['health'] ) ? $r['health'] : null, 'unknown', 'settings timeout reports health unknown' );
	c4b_eq( get_option( 'blogname' ), 'Slow Settings Name', 'settings timeout keeps the new setting' );

	// Moving Second Shift first must not drop a successful activation.
	c4b_reset();
	$GLOBALS['active_plugins'] = array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php' );
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_noerr( $r, 'activation succeeds while Second Shift is moved first' );
	c4b_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'good plugin stays on after plugin order is restored' );
	c4b_ok( is_plugin_active( 'bt-mcp/bt-mcp.php' ), 'Second Shift stays active after plugin order is restored' );

	// Site already broken: a plugin activation refuses before changing anything.
	c4b_reset();
	$GLOBALS['c4b_site_down'] = true;
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_site_unhealthy', 'activation on an already broken site refuses' );
	c4b_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'refused activation changed nothing' );
	$GLOBALS['c4b_site_down'] = false;

	// Two plugins turned on at the same moment: the second waits on the lock.
	c4b_reset();
	$GLOBALS['lock_busy']  = true;
	$GLOBALS['lock_owner'] = 999;
	$r = bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_change_in_progress', 'a second change at the same moment is refused' );
	c4b_eq( c4b_data( $r, 'retry_after' ), 15, 'busy change says retry after 15 seconds' );
	c4b_ok( ! is_plugin_active( 'hello-dolly/hello.php' ), 'second plugin changed nothing' );
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;

	// Killed request: the next request switches the bad plugin off.
	c4b_reset();
	c4b_write_plugin( 'aaa-bad/aaa-bad.php', "<?php\n/* Plugin Name: AAA Bad */\n// BREAKS_SITE\n" );
	$GLOBALS['active_plugins'] = array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php' );
	$kill = static function ( $value, $point ) {
		return 'after_change' === $point ? 'kill' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	$threw = false;
	try {
		bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'aaa-bad/aaa-bad.php' ) );
	} catch ( RuntimeException $e ) {
		$threw = true;
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	c4b_ok( $threw, 'kill switch stops the request after activation' );
	c4b_ok( is_plugin_active( 'aaa-bad/aaa-bad.php' ), 'bad plugin is active after the kill' );
	$marker = get_option( 'bt_mcp_open_change', false );
	c4b_ok( is_array( $marker ) && 'change' === $marker['type'], 'an unfinished change leaves a marker' );
	c4b_eq( get_option( 'active_plugins' )[0], 'bt-mcp/bt-mcp.php', 'Second Shift is kept first while the change is open' );
	c4b_eq( BT_MCP_Change_Guard::early_recovery(), true, 'the next request recovers the open change' );
	c4b_ok( ! is_plugin_active( 'aaa-bad/aaa-bad.php' ), 'bad plugin is off on the next request' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'crash recovery clears the marker' );
	c4b_eq( BT_MCP_Change_Lock::held(), false, 'crash recovery releases the lock' );
	$last = end( $GLOBALS['audit_rows'] );
	c4b_ok( is_array( $last ) && false !== strpos( (string) $last['detail'], 'bt_mcp_change_reverted recovery' ), 'early recovery records its outcome' );

	// Early recovery notices another checked page still failing.
	c4b_reset();
	$GLOBALS['active_plugins'] = array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php' );
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	try {
		bt_mcp_handle_wp_activate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	} catch ( RuntimeException $e ) {
		// Expected kill.
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	$GLOBALS['c4b_break_login'] = true;
	BT_MCP_Change_Guard::early_recovery();
	$GLOBALS['c4b_break_login'] = false;
	$last = end( $GLOBALS['audit_rows'] );
	c4b_ok( is_array( $last ) && false !== strpos( (string) $last['detail'], 'still_broken=1' ), 'recovery flags a still-broken checked page' );
}

function test_plugin_deactivate_guard() {
	// Plugin the theme depends on is turned back on, with no approval needed.
	c4b_reset();
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['c4b_theme_requires'] = 'hello-dolly/hello.php';
	$r = bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'deactivating a theme dependency is reverted' );
	c4b_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'dependency is turned back on' );
	c4b_ok( false !== strpos( implode( ' ', (array) c4b_data( $r, 'done' ) ), 'switched hello-dolly/hello.php back on' ), 'result says the plugin was switched back on' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'reverted deactivation clears the marker' );

	// Site already broken, agent turns the bad plugin off: allowed and repaired.
	c4b_reset();
	c4b_write_plugin( 'breaks/breaks.php', "<?php\n/* Plugin Name: Breaks */\n// BREAKS_SITE\n" );
	$GLOBALS['active_plugins'] = array( 'breaks/breaks.php' );
	$r = bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'breaks/breaks.php' ) );
	c4b_noerr( $r, 'deactivating the bad plugin is allowed on an already broken site' );
	c4b_eq( $r['health'], 'ok', 'repaired site reports healthy' );
	c4b_ok( ! is_plugin_active( 'breaks/breaks.php' ), 'bad plugin is off' );

	// Network-active plugin on multisite is left alone.
	c4b_reset();
	$GLOBALS['is_multisite'] = true;
	$GLOBALS['network_active']['hello-dolly/hello.php'] = true;
	$GLOBALS['active_plugins'] = array( 'hello-dolly/hello.php' );
	$r = bt_mcp_handle_wp_deactivate_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_code( $r, 'bt_mcp_network_unsupported', 'a network-active plugin refuses deactivation' );
	c4b_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'network-active plugin stays active' );
	$GLOBALS['is_multisite'] = false;
	unset( $GLOBALS['network_active']['hello-dolly/hello.php'] );
}

function test_theme_switch_guard() {
	// Theme that crashes: old theme is back.
	c4b_reset();
	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'crashy' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'theme that crashes is switched back' );
	c4b_eq( get_option( 'stylesheet' ), 'blocksy', 'old theme is active again' );
	c4b_eq( get_stylesheet(), 'blocksy', 'active stylesheet reads blocksy' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'reverted theme switch clears the marker' );

	// Crash recovery puts the old theme back after a killed request.
	c4b_reset();
	$kill = static function ( $value, $point ) {
		return 'after_change' === $point ? 'kill' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	$threw = false;
	try {
		bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'crashy' ) );
	} catch ( RuntimeException $e ) {
		$threw = true;
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	c4b_ok( $threw && 'crashy' === get_option( 'stylesheet' ), 'killed request leaves the bad theme active' );
	c4b_eq( BT_MCP_Change_Guard::early_recovery(), true, 'next request recovers the theme switch' );
	c4b_eq( get_option( 'stylesheet' ), 'blocksy', 'recovery restores the old theme' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'theme crash recovery clears the marker' );
}

function test_template_guard() {
	$setup = static function () {
		c4b_reset();
		bt_mcp_test_add_post(
			700,
			array(
				'post_name'    => 'home',
				'post_title'   => 'Home',
				'post_type'    => 'wp_template',
				'post_status'  => 'publish',
			)
		);
		$GLOBALS['posts'][700]->post_content = 'OLD_TEMPLATE';
		$tpl = new stdClass();
		$tpl->id = 'blocksy//home';
		$tpl->wp_id = 700;
		$tpl->title = 'Home';
		$tpl->content = 'OLD_TEMPLATE';
		$tpl->source = 'custom';
		$GLOBALS['c4b_block_templates'] = array( 'blocksy//home' => $tpl );
		$GLOBALS['c4b_template_post'] = 700;
	};

	$setup();
	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'BREAKS_SITE blocks' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'broken template save is reverted' );
	c4b_eq( get_post( 700 )->post_content, 'OLD_TEMPLATE', 'old template content is back' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'reverted template clears the marker' );

	// Good template save stays and reports healthy.
	$setup();
	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'GOOD_TEMPLATE' ) );
	c4b_noerr( $r, 'good template save succeeds' );
	c4b_eq( $r['health'], 'ok', 'good template reports healthy' );
	c4b_eq( get_post( 700 )->post_content, 'GOOD_TEMPLATE', 'good template content is stored' );

	// Broken template saved, request killed: old template back on next request.
	$setup();
	$kill = static function ( $value, $point ) {
		return 'after_change' === $point ? 'kill' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	$threw = false;
	try {
		bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'BREAKS_SITE blocks' ) );
	} catch ( RuntimeException $e ) {
		$threw = true;
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	c4b_ok( $threw && 'BREAKS_SITE blocks' === get_post( 700 )->post_content, 'killed request leaves the broken template stored' );
	c4b_eq( BT_MCP_Change_Guard::early_recovery(), true, 'next request starts template recovery' );
	c4b_eq( BT_MCP_Change_Guard::after_load_recovery(), null, 'template recovery finishes after WordPress loads' );
	c4b_eq( get_post( 700 )->post_content, 'OLD_TEMPLATE', 'old template is back on the next request' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'template crash recovery clears the marker' );
	c4b_eq( BT_MCP_Change_Lock::held(), false, 'template crash recovery releases the lock' );
	$last = end( $GLOBALS['audit_rows'] );
	c4b_ok( is_array( $last ) && false !== strpos( (string) $last['detail'], 'bt_mcp_change_reverted recovery' ), 'template recovery records its outcome' );

	// Recovery that leaves the site broken says so on the audit row.
	$setup();
	$kill = static function ( $value, $point ) {
		return 'after_change' === $point ? 'kill' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	try {
		bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'BREAKS_SITE blocks' ) );
	} catch ( RuntimeException $e ) {
		// Expected kill.
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	BT_MCP_Change_Guard::early_recovery();
	$GLOBALS['c4b_site_down'] = true;
	BT_MCP_Change_Guard::after_load_recovery();
	$GLOBALS['c4b_site_down'] = false;
	$last = end( $GLOBALS['audit_rows'] );
	c4b_ok( is_array( $last ) && false !== strpos( (string) $last['detail'], 'still_broken=1' ), 'still-broken recovery is recorded for the morning email' );

	// Second-part recovery writes posts, so it must run after WordPress has
	// defined its functionality constants (after plugins_loaded).
	$boot  = isset( $GLOBALS['plugin_sources']['bt-mcp.php'] ) ? (string) $GLOBALS['plugin_sources']['bt-mcp.php'] : '';
	$start = strpos( $boot, 'function bt_mcp_boot' );
	$end   = false === $start ? false : strpos( $boot, "add_action( 'plugins_loaded'", $start );
	$fn    = ( false === $start || false === $end ) ? '' : substr( $boot, $start, $end - $start );
	c4b_ok( '' !== $fn && false === strpos( $fn, 'after_load_recovery' ), 'second-part recovery is not on plugins_loaded' );
	c4b_ok( false !== strpos( $boot, "add_action( 'init', array( 'BT_MCP_Change_Guard', 'after_load_recovery' )" ), 'second-part recovery runs at init' );
}

function test_blocksy_toggle_guard() {
	c4b_reset();
	update_option( 'blocksy_active_extensions', array( 'cookies-consent' ) );
	add_filter(
		'bt_mcp_blocksy_available_extensions',
		static function ( $slugs ) {
			return array_values( array_unique( array_merge( (array) $slugs, array( 'trending', 'cookies-consent' ) ) ) );
		}
	);
	$r = bt_mcp_handle_wp_toggle_blocksy_extension( array( 'extension' => 'trending', 'enable' => true, 'dry_run' => false ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking Blocksy extension toggle is set back' );
	c4b_eq( get_option( 'blocksy_active_extensions' ), array( 'cookies-consent' ), 'Blocksy extension option is set back' );
	c4b_eq( get_option( 'bt_mcp_open_change', false ), false, 'reverted extension toggle clears the marker' );
}

function test_css_theme_mod_settings_guard() {
	// Custom CSS.
	c4b_reset();
	wp_update_custom_css_post( 'body{color:black}', array( 'stylesheet' => 'blocksy' ) );
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'body{BREAKS_SITE}', 'mode' => 'replace' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking custom CSS is reverted' );
	c4b_eq( wp_get_custom_css_post( 'blocksy' )->post_content, 'body{color:black}', 'old custom CSS is back' );

	// Theme mod.
	c4b_reset();
	update_option( 'theme_mods_blocksy', array( 'header_text' => 'Old' ) );
	$GLOBALS['c4b_break_mod'] = 'header_text';
	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'header_text', 'value' => 'BREAK' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking theme mod is reverted' );
	c4b_eq( get_option( 'theme_mods_blocksy' ), array( 'header_text' => 'Old' ), 'old theme mod is back' );

	// Site setting.
	c4b_reset();
	$GLOBALS['c4b_break_blogname'] = 'BROKEN';
	$r = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'BROKEN' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking site setting is reverted' );
	c4b_eq( get_option( 'blogname' ), 'Test Site', 'old site setting is back' );

	// Permalinks: the published post must not return not found.
	c4b_reset();
	bt_mcp_test_add_post( 60, array( 'post_name' => 'sample', 'post_title' => 'Sample', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$GLOBALS['wp_rewrite'] = new class() {
		public $category_base = '';
		public $tag_base = '';
		public $last = '';
		public function set_permalink_structure( $structure ) {
			$this->last = (string) $structure;
			update_option( 'permalink_structure', (string) $structure );
		}
		public function flush_rules( $hard = true ) {}
	};
	$r = bt_mcp_handle_wp_update_permalink_structure( array( 'structure' => '/%post_id%/' ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'permalink change that makes the post 404 is reverted' );
	c4b_eq( get_option( 'permalink_structure' ), '/%postname%/', 'old permalink structure is back' );
	c4b_eq( $GLOBALS['wp_rewrite']->last, '/%postname%/', 'live rewrite object is put back before flushing' );

	// A stored option whose value looks like the old missing sentinel is still present.
	c4b_reset();
	update_option( 'c4b_sentinel', '__bt_mcp_missing__' );
	$recipe = BT_MCP_Change_Guard::options_recipe( array( 'c4b_sentinel' ) );
	c4b_eq( $recipe['options'][0]['exists'], true, 'a real option value is not mistaken for a missing row' );
	c4b_eq( $recipe['options'][0]['value'], '__bt_mcp_missing__', 'the stored sentinel text is kept' );
	delete_option( 'c4b_sentinel' );

	// Already broken home: CSS/settings refuse; turning a plugin off is allowed.
	c4b_reset();
	$GLOBALS['c4b_site_down'] = true;
	$r = bt_mcp_handle_wp_update_site_settings( array( 'blogname' => 'New Name' ) );
	c4b_code( $r, 'bt_mcp_site_unhealthy', 'site settings refuse on an already broken site' );
	c4b_eq( get_option( 'blogname' ), 'Test Site', 'refused site settings changed nothing' );
	$GLOBALS['c4b_site_down'] = false;
}

function test_ability_change_guard() {
	// Proven plugin owner: breaking settings action turns the plugin off.
	c4b_reset();
	$GLOBALS['active_plugins'] = array( 'acme-tools/acme-tools.php' );
	wp_get_ability( 'acme-tools/change-setting' );
	$owner = BT_MCP_Ability_Owner::owner( 'acme-tools/change-setting' );
	c4b_ok( is_array( $owner ) && 'acme-tools' === $owner['slug'], 'ability owner plugin is recorded from the callback file' );
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'acme-tools/change-setting', 'input' => array( 'break' => true ), 'dry_run' => false ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking settings ability is reported as reverted' );
	c4b_ok( ! is_plugin_active( 'acme-tools/acme-tools.php' ), 'the owning plugin is switched off' );
	c4b_ok( false !== strpos( implode( ' ', (array) c4b_data( $r, 'done' ) ), 'switched off acme-tools/acme-tools.php' ), 'result names the plugin switched off' );

	// Site still broken after switching the plugin off: plugin is put back on.
	c4b_reset();
	$GLOBALS['active_plugins'] = array( 'acme-tools/acme-tools.php' );
	$GLOBALS['c4b_fail_always'] = true;
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'acme-tools/change-setting', 'input' => array( 'break' => true ), 'dry_run' => false ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'still-broken ability is still reported as reverted' );
	c4b_eq( c4b_data( $r, 'still_broken' ), true, 'still-broken flag is set' );
	c4b_ok( is_plugin_active( 'acme-tools/acme-tools.php' ), 'owning plugin is switched back on when the site still fails' );

	// Owner cannot be proven: nothing is switched off and the result says so.
	c4b_reset();
	$GLOBALS['c4b_fail_always'] = true;
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'mystery/change-setting', 'input' => array( 'break' => true ), 'dry_run' => false ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'unowned ability is reported as reverted' );
	c4b_eq( c4b_data( $r, 'done' ), array(), 'nothing was switched off for an unproven owner' );
	c4b_ok( false !== strpos( $r->get_error_message(), 'could not be proven' ), 'message says the owner could not be proven' );

	// Good settings action stays and reports healthy.
	c4b_reset();
	$GLOBALS['active_plugins'] = array( 'acme-tools/acme-tools.php' );
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'acme-tools/change-setting', 'input' => array( 'break' => false ), 'dry_run' => false ) );
	c4b_noerr( $r, 'good settings ability succeeds' );
	c4b_eq( $r['health'], 'ok', 'good settings ability reports healthy' );
	c4b_ok( is_plugin_active( 'acme-tools/acme-tools.php' ), 'good settings ability leaves its plugin on' );

	// Two active entry files in one folder: ownership is not proven.
	c4b_reset();
	$GLOBALS['plugins']['acme-tools/second.php'] = array( 'Name' => 'Acme Second', 'Version' => '1.0', 'RequiresPlugins' => '' );
	$GLOBALS['active_plugins'] = array( 'acme-tools/acme-tools.php', 'acme-tools/second.php' );
	c4b_eq( BT_MCP_Ability_Owner::undo_for( 'acme-tools/change-setting', array() ), array( 'action' => 'none', 'ability' => true, 'reason' => 'the owning plugin could not be matched to one active plugin entry file' ), 'two active entry files make the owner unproven' );

	// A network-active sibling in the same folder also makes the owner unproven.
	c4b_reset();
	$GLOBALS['is_multisite'] = true;
	$GLOBALS['plugins']['acme-tools/second.php'] = array( 'Name' => 'Acme Second', 'Version' => '1.0', 'RequiresPlugins' => '' );
	$GLOBALS['site_options']['active_sitewide_plugins'] = array( 'acme-tools/second.php' => time() );
	$GLOBALS['network_active']['acme-tools/second.php'] = true;
	$GLOBALS['active_plugins'] = array( 'acme-tools/acme-tools.php' );
	c4b_eq( BT_MCP_Ability_Owner::undo_for( 'acme-tools/change-setting', array() ), array( 'action' => 'none', 'ability' => true, 'reason' => 'the owning plugin could not be matched to one active plugin entry file' ), 'a network-active sibling makes the owner unproven' );
	$GLOBALS['is_multisite'] = false;
	unset( $GLOBALS['site_options']['active_sitewide_plugins'], $GLOBALS['network_active']['acme-tools/second.php'] );

	// WPCode snippet switched off on an already broken site: repair is allowed.
	c4b_reset();
	update_option( 'c2_wpcode_snippets', array( 5 => array( 'code' => 'echo 1;', 'code_type' => 'php', 'active' => true ) ) );
	$GLOBALS['c4b_wpcode_breaks'] = true;
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'wpcode/set-snippet-status', 'input' => array( 'id' => 5, 'active' => false ), 'dry_run' => false ) );
	c4b_noerr( $r, 'switching a WPCode snippet off is allowed on an already broken site' );
	$saved = get_option( 'c2_wpcode_snippets', array() );
	c4b_ok( empty( $saved[5]['active'] ), 'WPCode snippet is switched off on a broken site' );
	$GLOBALS['c4b_wpcode_breaks'] = false;

	// WPCode snippet: switched off through WPCode's own status ability.
	c4b_reset();
	update_option( 'c2_wpcode_snippets', array( 5 => array( 'code' => 'echo 1;', 'code_type' => 'php', 'active' => false ) ) );
	$GLOBALS['c4b_wpcode_breaks'] = true;
	$r = bt_mcp_handle_wp_run_ability( array( 'ability' => 'wpcode/set-snippet-status', 'input' => array( 'id' => 5, 'active' => true ), 'dry_run' => false ) );
	c4b_code( $r, 'bt_mcp_change_reverted', 'breaking WPCode activation is reported as reverted' );
	$saved = get_option( 'c2_wpcode_snippets', array() );
	c4b_ok( empty( $saved[5]['active'] ), 'WPCode snippet is switched off through WPCode' );
	c4b_ok( false !== strpos( implode( ' ', (array) c4b_data( $r, 'done' ) ), 'WPCode snippet 5' ), 'result says the WPCode snippet was switched off' );
}

function test_yolo_l1_before_state() {
	c4b_reset();
	bt_mcp_test_add_post( 700, array( 'post_name' => 'home', 'post_title' => 'Home', 'post_type' => 'wp_template', 'post_status' => 'publish' ) );
	$GLOBALS['posts'][700]->post_content = 'OLD_TEMPLATE';
	$tpl = new stdClass();
	$tpl->id = 'blocksy//home';
	$tpl->wp_id = 700;
	$tpl->title = 'Home';
	$tpl->content = 'OLD_TEMPLATE';
	$tpl->source = 'custom';
	$GLOBALS['c4b_block_templates'] = array( 'blocksy//home' => $tpl );
	update_option( 'bt_mcp_mode', 'yolo' );
	update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => time(), 'backup' => 'owner_confirmed' ) );
	$GLOBALS['tables']['wp_bt_mcp_undo'][900] = array( 'id' => 900, 'bytes' => (string) ( BT_MCP_Undo::SITE_MAX_BYTES - 10 ), 'status' => 'captured', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'user_id' => '1', 'state' => '' );
	$r = c4b_run( 'wp_update_template', array( 'id' => 'blocksy//home', 'content' => 'NEW_TEMPLATE' ) );
	c4b_code( $r, 'bt_mcp_approval_pending', 'YOLO template change parks when the before-state cannot be saved' );
	c4b_eq( c4b_data( $r, 'rule' ), 'L1', 'YOLO before-state failure parks under L1' );
	c4b_eq( get_post( 700 )->post_content, 'OLD_TEMPLATE', 'parked template change changed nothing' );

	$r = c4b_run( 'wp_activate_plugin', array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4b_noerr( $r, 'YOLO plugin activation still runs when undo capture is too large' );
	c4b_ok( is_plugin_active( 'hello-dolly/hello.php' ), 'YOLO activation changed the plugin state' );
	unset( $GLOBALS['tables']['wp_bt_mcp_undo'][900] );

	// Ledger read-back mismatch follows the same L1 rule.
	c4b_reset();
	c4b_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.7.2\n" );
	bt_mcp_test_add_post( 700, array( 'post_name' => 'home', 'post_title' => 'Home', 'post_type' => 'wp_template', 'post_status' => 'publish' ) );
	$GLOBALS['posts'][700]->post_content = 'OLD_TEMPLATE';
	$tpl = new stdClass();
	$tpl->id = 'blocksy//home';
	$tpl->wp_id = 700;
	$tpl->title = 'Home';
	$tpl->content = 'OLD_TEMPLATE';
	$tpl->source = 'custom';
	$GLOBALS['c4b_block_templates'] = array( 'blocksy//home' => $tpl );
	$GLOBALS['c4b_template_post'] = 700;
	update_option( 'bt_mcp_mode', 'yolo' );
	update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => time(), 'backup' => 'owner_confirmed' ) );
	$GLOBALS['table_mangle']['wp_bt_mcp_undo'] = 'state';
	$r = c4b_run( 'wp_update_template', array( 'id' => 'blocksy//home', 'content' => 'NEW_TEMPLATE' ) );
	unset( $GLOBALS['table_mangle']['wp_bt_mcp_undo'] );
	c4b_code( $r, 'bt_mcp_approval_pending', 'YOLO template change parks when the ledger write mismatches' );
	c4b_eq( c4b_data( $r, 'rule' ), 'L1', 'ledger write mismatch parks under L1' );
	c4b_eq( get_post( 700 )->post_content, 'OLD_TEMPLATE', 'mismatch park changed nothing' );

	// Marker write failure uses the failure switch and also parks under L1.
	c4b_reset();
	bt_mcp_test_add_post( 700, array( 'post_name' => 'home', 'post_title' => 'Home', 'post_type' => 'wp_template', 'post_status' => 'publish' ) );
	$GLOBALS['posts'][700]->post_content = 'OLD_TEMPLATE';
	$tpl = new stdClass();
	$tpl->id = 'blocksy//home';
	$tpl->wp_id = 700;
	$tpl->title = 'Home';
	$tpl->content = 'OLD_TEMPLATE';
	$tpl->source = 'custom';
	$GLOBALS['c4b_block_templates'] = array( 'blocksy//home' => $tpl );
	$GLOBALS['c4b_template_post'] = 700;
	update_option( 'bt_mcp_mode', 'yolo' );
	update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => time(), 'backup' => 'owner_confirmed' ) );
	$fail = static function ( $value, $point ) {
		return 'marker' === $point ? 'marker' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $fail, 10, 2 );
	$r = c4b_run( 'wp_update_template', array( 'id' => 'blocksy//home', 'content' => 'NEW_TEMPLATE' ) );
	remove_filter( 'bt_mcp_test_change_failure', $fail, 10 );
	c4b_code( $r, 'bt_mcp_approval_pending', 'YOLO template change parks when the marker cannot be written' );
	c4b_eq( c4b_data( $r, 'rule' ), 'L1', 'marker write failure parks under L1' );
	c4b_eq( get_post( 700 )->post_content, 'OLD_TEMPLATE', 'marker failure park changed nothing' );
}

function test_morning_report_site_state() {
	c4b_reset();
	BT_MCP_Audit::log( 'wp_activate_plugin', array(), 'ok', 'undo=1 health=unknown' );
	BT_MCP_Audit::log( 'wp_run_ability', array(), 'error', 'bt_mcp_change_reverted undo=1 still_broken=1' );
	BT_MCP_Audit::log( 'wp_activate_plugin', array(), 'attempt', '' );
	BT_MCP_Audit::log( 'wp_update_plugin', array(), 'error', 'bt_mcp_update_rolled_back home failed' );
	$report = BT_MCP_Morning_Report::build( time() - 3600 );
	$body   = is_array( $report ) && isset( $report['body'] ) ? $report['body'] : '';
	c4b_ok( false !== strpos( $body, '(site still broken)' ), 'morning email marks a site that is still broken' );
	c4b_ok( false !== strpos( $body, '(unfinished; check the site)' ), 'morning email lists an unfinished attempt row' );
	$b = strpos( $body, '(site still broken)' );
	$u = strpos( $body, '(site health unknown)' );
	$o = strpos( $body, '(unfinished; check the site)' );
	$r = strpos( $body, 'bt_mcp_update_rolled_back' );
	c4b_ok( false !== $b && false !== $r && $b < $r, 'still-broken row is at the top of the rolled-back section' );
	c4b_ok( false !== $b && false !== $u && false !== $o && $b < $u && $u < $o, 'still-broken precedes unknown and unfinished rows' );
}
