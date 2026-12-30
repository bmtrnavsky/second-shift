<?php
/**
 * Card 4A tests: shared site check, update rollback and crash recovery.
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;

function c4_ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function c4_eq( $actual, $expected, $label ) {
	return c4_ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 300 ) . ', want ' . substr( var_export( $expected, true ), 0, 300 ) . ')' );
}

function c4_code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return c4_ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return c4_eq( $result->get_error_code(), $expected, $label );
}

function c4_noerr( $result, $label ) {
	return c4_ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function c4_edata( $result, $key ) {
	if ( ! is_wp_error( $result ) ) {
		return null;
	}
	$data = $result->get_error_data();
	return is_array( $data ) && array_key_exists( $key, $data ) ? $data[ $key ] : null;
}

function c4_backups() {
	return (array) glob( WP_CONTENT_DIR . '/bt-mcp-rollback-*', GLOB_ONLYDIR );
}

function c4_plugin_file( $plugin ) {
	return WP_PLUGIN_DIR . '/' . $plugin;
}

function c4_write_plugin( $plugin, $text ) {
	$file = c4_plugin_file( $plugin );
	if ( ! is_dir( dirname( $file ) ) ) {
		@mkdir( dirname( $file ), 0777, true );
	}
	file_put_contents( $file, $text );
}

function c4_write_theme( $slug, $text ) {
	$dir = get_theme_root( $slug ) . '/' . $slug;
	if ( ! is_dir( $dir ) ) {
		@mkdir( $dir, 0777, true );
	}
	file_put_contents( $dir . '/style.css', $text );
}

function c4_reset() {
	bt_mcp_snap_reset( true );
	$GLOBALS['wp_filter'] = array();
	$GLOBALS['bt_mcp_filters'] = array();
	update_option( 'bt_mcp_mode', 'safe' );
	$GLOBALS['probes'] = array();
	foreach ( c4_backups() as $dir ) {
		BT_MCP_Change_Guard::remove_path( $dir );
	}
	c4_write_plugin( 'hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.7.2\n// OLD_VERSION\n" );
	c4_write_theme( 'blocksy', "/* Theme Name: Blocksy */\n/* Version: 2.0.9 */\n/* OLD_THEME */\n" );
	$GLOBALS['active'] = 'blocksy';
	update_option( 'stylesheet', 'blocksy' );
	update_option( 'template', 'blocksy' );
}

/**
 * Default loopback model: a plugin or theme file carrying a marker breaks
 * the matching pages.
 */
function c4_site_handler( $url, $args = array() ) {
	$path = (string) parse_url( $url, PHP_URL_PATH );
	$all  = '';
	foreach ( (array) $GLOBALS['active_plugins'] as $plugin ) {
		$file = c4_plugin_file( $plugin );
		if ( is_file( $file ) ) {
			$all .= (string) file_get_contents( $file );
		}
	}
	$theme = isset( $GLOBALS['active'] ) && $GLOBALS['active'] ? (string) $GLOBALS['active'] : (string) get_option( 'stylesheet' );
	$tfile = get_theme_root( $theme ) . '/' . $theme . '/style.css';
	if ( is_file( $tfile ) ) {
		$all .= (string) file_get_contents( $tfile );
	}
	if ( false !== strpos( $all, 'BREAKS_SITE' ) ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'There has been a critical error on this website.' );
	}
	if ( false !== strpos( $all, 'BREAKS_FRONT' ) && '/' === $path ) {
		return array( 'response' => array( 'code' => 500 ), 'body' => 'boom' );
	}
	if ( false !== strpos( $all, 'HANGS_FRONT' ) && '/' === $path ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
}

function c4_offer_plugin( $plugin, $version ) {
	$stored               = new stdClass();
	$stored->last_checked = time();
	$stored->response     = array( $plugin => array( 'new_version' => $version ) );
	set_site_transient( 'update_plugins', $stored );
}

/* ------------------------------------------------------------------ */

function test_site_check() {
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';

	// No post yet: no post page.
	$targets = BT_MCP_Site_Check::targets();
	c4_eq( array_keys( $targets ), array( 'home', 'login', 'ajax' ), 'targets skip the post page when the site has none' );

	bt_mcp_test_add_post( 60, array( 'post_name' => 'sample', 'post_title' => 'Sample', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$targets = BT_MCP_Site_Check::targets();
	c4_eq( array_keys( $targets ), array( 'home', 'login', 'ajax', 'post' ), 'targets include home, login, admin-ajax and one published post' );
	c4_ok( false !== strpos( $targets['login'], 'wp-login.php' ), 'login target is wp-login.php' );
	c4_ok( false !== strpos( $targets['ajax'], 'admin-ajax.php' ), 'ajax target is admin-ajax.php' );

	// Good path and cache busting.
	$GLOBALS['probes'] = array();
	$before = BT_MCP_Site_Check::snapshot();
	$after  = BT_MCP_Site_Check::after( $before );
	$cmp    = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'ok', 'unchanged site compares ok' );
	c4_ok( false !== strpos( $GLOBALS['probes'][0]['url'], 'bt_mcp_health=' ), 'site check busts caches' );
	c4_eq( count( $GLOBALS['probes'] ), 8, 'before and after fetch all four pages once' );

	// Server error after the change.
	$GLOBALS['down_home'] = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path && ! empty( $GLOBALS['down_home'] ) ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['down_home'] = true;
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'failed', 'HTTP 500 on the home page after the change fails' );
	c4_ok( isset( $cmp['failed']['home'] ), 'failed home page is named' );

	// WordPress critical error page on a 200.
	$GLOBALS['down_home'] = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path && ! empty( $GLOBALS['critical_home'] ) ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => '<p>There has been a critical error on this website.</p>' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['critical_home'] = true;
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'failed', 'critical-error page counts as a failure' );

	// Empty home page after a home that had content.
	$GLOBALS['critical_home'] = false;
	$GLOBALS['empty_home'] = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			return array( 'response' => array( 'code' => 200 ), 'body' => ! empty( $GLOBALS['empty_home'] ) ? '<html><body></body></html>' : '<html>home with content</html>' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['empty_home'] = true;
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'failed', 'a home page that had content and is now empty fails' );
	c4_ok( isset( $cmp['failed']['home'] ) && false !== strpos( $cmp['failed']['home'], 'empty' ), 'empty home is named' );

	// Timeout after the change: one retry, then ok or failure.
	$GLOBALS['empty_home'] = false;
	$GLOBALS['home_calls'] = 0;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			++$GLOBALS['home_calls'];
			if ( 2 === $GLOBALS['home_calls'] ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			}
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$after  = BT_MCP_Site_Check::after( $before );
	$cmp    = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'ok', 'a one-off timeout after the change is retried and ignored' );
	c4_eq( $GLOBALS['home_calls'], 3, 'the page was tried once more after a timeout' );

	$GLOBALS['home_calls'] = 0;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			++$GLOBALS['home_calls'];
			if ( $GLOBALS['home_calls'] > 1 ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
			}
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$after  = BT_MCP_Site_Check::after( $before );
	$cmp    = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'unknown', 'a timeout that persists after one retry leaves health unknown, not broke the site' );
	c4_eq( $cmp['failed'], array(), 'a timeout that persists after one retry records no hard failure' );
	c4_ok( isset( $cmp['notes']['home'] ), 'the timed-out page is noted' );

	// Another page already failing before the change is noted and left out.
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( 0 === strpos( $path, '/sample' ) ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$after  = BT_MCP_Site_Check::after( $before );
	$cmp    = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'ok', 'a page already failing before is left out of the comparison' );
	c4_ok( isset( $cmp['notes']['post'] ), 'pre-broken page is noted' );

	// Home or login already failing: refuse before changing anything.
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$pre    = BT_MCP_Site_Check::precheck( $before );
	c4_code( $pre, 'bt_mcp_site_unhealthy', 'already-broken home page is refused before a change' );

	// Site that cannot fetch itself before the change is unknown, not failed;
	// the change is refused because it cannot be checked beforehand.
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	c4_code( BT_MCP_Site_Check::precheck( $before ), 'bt_mcp_site_unchecked', 'unknown pre-state is refused before a change' );
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'unknown', 'a site that could not fetch itself before is unknown' );

	// Baseline home unknown, then a definite home 500 after: a real failure.
	$GLOBALS['down_after'] = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			return ! empty( $GLOBALS['down_after'] )
				? array( 'response' => array( 'code' => 503 ), 'body' => 'down' )
				: new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['down_after'] = true;
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'failed', 'a definite 500 after an unknown baseline home is a failure' );

	// Error detail is plain text, never markup.
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', '<b>bad</b> gateway' );
	};
	$one = BT_MCP_Site_Check::fetch_one( 'https://example.test/' );
	c4_ok( false === strpos( $one['detail'], '<b>' ), 'loopback error detail strips markup' );

	// Fixed targets keep the same post page across both snapshots.
	c4_reset();
	bt_mcp_test_add_post( 61, array( 'post_name' => 'first', 'post_title' => 'First', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$targets = BT_MCP_Site_Check::targets();
	$before  = BT_MCP_Site_Check::snapshot( $targets );
	bt_mcp_test_add_post( 62, array( 'post_name' => 'second', 'post_title' => 'Second', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$GLOBALS['probes'] = array();
	$after = BT_MCP_Site_Check::after( $before, $targets );
	$seen  = array();
	foreach ( $GLOBALS['probes'] as $probe ) {
		$seen[ (string) parse_url( $probe['url'], PHP_URL_PATH ) ] = true;
	}
	$paths = array_keys( $seen );
	$hit_first  = false;
	$hit_second = false;
	foreach ( $paths as $seen_path ) {
		$hit_first  = $hit_first || 0 === strpos( (string) $seen_path, '/first' );
		$hit_second = $hit_second || 0 === strpos( (string) $seen_path, '/second' );
	}
	c4_ok( $hit_first && ! $hit_second, 'the after check fetches the same post page as before (saw ' . json_encode( $paths ) . ')' );

	// A healthy change whose after-check times out commits, reports health
	// unknown and never says it broke the site or rolled the change back.
	c4_reset();
	update_option( 'date_format', 'F j, Y' );
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		if ( false !== strpos( (string) $url, 'bt_mcp_health' ) && 'Y-m-d' === (string) get_option( 'date_format' ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out with 0 bytes received' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$r = bt_mcp_handle_wp_update_site_settings( array( 'date_format' => 'Y-m-d' ) );
	c4_noerr( $r, 'after-check timeout keeps a healthy change' );
	c4_eq( is_array( $r ) && isset( $r['health'] ) ? $r['health'] : null, 'unknown', 'after-check timeout reports health unknown' );
	c4_ok( is_array( $r ) && ! empty( $r['health_note'] ) && false !== strpos( (string) $r['health_note'], 'unverified' ), 'after-check timeout says the change is unverified' );
	c4_eq( (string) get_option( 'date_format' ), 'Y-m-d', 'after-check timeout keeps the new setting' );
	c4_ok( is_array( $r ) && false === strpos( (string) wp_json_encode( $r ), 'broke the site' ), 'after-check timeout response never says broke the site' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'after-check timeout clears the marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'after-check timeout releases the lock' );

	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
}

function test_update_plugin_health() {
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );

	// Good update: files replaced, copy removed, marker and lock cleared.
	$GLOBALS['upgrade_writer'] = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\n// NEW_VERSION\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_noerr( $r, 'good plugin update succeeds' );
	c4_eq( $r['health'], 'ok', 'good update reports health ok' );
	c4_ok( $r['updated'] && $r['verified'], 'good update verified' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'NEW_VERSION' ), 'new files stay after a good update' );
	c4_eq( c4_backups(), array(), 'good update removes the temporary copy' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'good update clears the marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'good update releases the lock' );

	// Fatal on load: rolled back, old files restored, old version active.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\nBREAKS_SITE\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'fatal on load is rolled back' );
	c4_eq( c4_edata( $r, 'status' ), 409, 'rolled-back update is 409' );
	c4_ok( ! empty( c4_edata( $r, 'failed' ) ), 'rolled-back update names the failed pages' );
	$text = (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) );
	c4_ok( false !== strpos( $text, 'OLD_VERSION' ) && false === strpos( $text, 'BREAKS_SITE' ), 'old plugin files are back' );
	c4_eq( c4_backups(), array(), 'rollback removes the temporary copy' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'rollback clears the marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'rollback releases the lock' );

	// Fatal only on the front page.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\nBREAKS_FRONT\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'fatal only on the front page is rolled back' );
	c4_ok( isset( c4_edata( $r, 'failed' )['home'] ), 'front-page failure is named' );

	// Plugin update whose new code hangs the front page: rolled back, pages come back -> says hung the site.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\n// HANGS_FRONT\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'plugin update that hangs the front page is rolled back' );
	c4_eq( c4_edata( $r, 'recheck_unverified' ), false, 'hung plugin update recheck confirms pages came back' );
	c4_eq( c4_edata( $r, 'still_broken' ), false, 'hung plugin update is not still broken after rollback' );
	c4_eq( c4_edata( $r, 'plugin_deactivated' ), false, 'hung plugin update restores old files without switching plugin off' );
	c4_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'hung the site' ), 'hung plugin update says the update hung the site (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'old plugin files are back after hang rollback' );

	// Plugin update on a slow server (times out after update AND on recheck): keep undone, say server could not be checked, never claim broke/hung.
	c4_reset();
	$GLOBALS['active_plugins'] = array( 'hello-dolly/hello.php' );
	$GLOBALS['slow_after']     = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		if ( ! empty( $GLOBALS['slow_after'] ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		return c4_site_handler( $url );
	};
	$GLOBALS['upgrade_writer'] = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\n// NEW_VERSION\n" );
			$GLOBALS['slow_after'] = true;
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	$GLOBALS['slow_after'] = false;
	c4_code( $r, 'bt_mcp_update_rolled_back', 'plugin update on a slow server is undone as a precaution' );
	c4_eq( c4_edata( $r, 'recheck_unverified' ), true, 'slow-server plugin update marks recheck unverified' );
	c4_eq( c4_edata( $r, 'still_broken' ), false, 'slow-server plugin update is not still_broken' );
	c4_eq( c4_edata( $r, 'plugin_deactivated' ), false, 'slow-server plugin update does not deactivate the plugin' );
	c4_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'server could not be checked' ), 'slow-server plugin update says server could not be checked (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );
	c4_ok( is_wp_error( $r ) && false === stripos( $r->get_error_message(), 'broke the site' ) && false === stripos( $r->get_error_message(), 'hung the site' ), 'slow-server plugin update does not claim it broke or hung the site' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'slow-server plugin update keeps old version restored' );

	// A different page that was already failing before must not make the
	// rollback recheck deactivate a healthy plugin.
	c4_reset();
	bt_mcp_test_add_post( 63, array( 'post_name' => 'known-bad', 'post_title' => 'Known bad', 'post_type' => 'post', 'post_status' => 'publish' ) );
	$GLOBALS['active_plugins'] = array( 'hello-dolly/hello.php' );
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( 0 === strpos( $path, '/known-bad' ) ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
		}
		return c4_site_handler( $url );
	};
	$GLOBALS['upgrade_writer'] = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\nBREAKS_SITE\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'front break with a pre-broken page is still rolled back' );
	c4_eq( c4_edata( $r, 'plugin_deactivated' ), false, 'a pre-broken unrelated page does not switch the plugin off' );
	c4_ok( in_array( 'hello-dolly/hello.php', (array) get_option( 'active_plugins' ), true ), 'plugin stays active after a clean rollback' );

	// Upgrader reports failure after partly swapping files that break the site.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_fails']      = array( 'hello-dolly/hello.php' => true );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\nBREAKS_SITE\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	unset( $GLOBALS['upgrade_fails'] );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'an upgrader error after a partial swap still rolls back' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'partial swap is restored to old files' );
	c4_eq( c4_backups(), array(), 'partial swap rollback removes the copy' );

	// Site cannot fetch itself: the update is refused before anything changes.
	c4_reset();
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	};
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\n// NEW_VERSION\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_site_unchecked', 'update on an unreachable site is refused before changing' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'update does not run when the site cannot be checked beforehand' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'refused update leaves no marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'refused update releases the lock' );
	c4_reset();
}

function test_update_refusals() {
	// Disk full while copying the old version.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		file_put_contents( c4_plugin_file( $plugin ), "<?php\n// NEW_VERSION\n" );
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$copy_fail = static function ( $value, $point ) {
		return 'copy' === $point ? 'copy' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $copy_fail, 10, 2 );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	remove_filter( 'bt_mcp_test_change_failure', $copy_fail, 10 );
	c4_code( $r, 'bt_mcp_backup_copy_failed', 'disk full refusing the copy returns backup_copy_failed' );
	c4_eq( c4_edata( $r, 'status' ), 507, 'copy failure is 507' );
	c4_eq( c4_backups(), array(), 'partial copy is deleted' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'nothing changed on a copy failure' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'copy failure leaves no marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'copy failure releases the lock' );

	// Site already broken on home: refused before any change.
	c4_reset();
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		if ( '/' === (string) parse_url( $url, PHP_URL_PATH ) ) {
			return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => 'ok' );
	};
	$GLOBALS['upgraded'] = false;
	$GLOBALS['upgrade_writer'] = static function () {
		$GLOBALS['upgraded'] = true;
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_site_unhealthy', 'already-broken home refuses the update' );
	c4_ok( empty( $GLOBALS['upgraded'] ), 'upgrader never ran on a broken site' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'files untouched on a broken site' );
	c4_eq( c4_backups(), array(), 'no copy left on a broken site' );

	// Another request holds the lock.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['lock_busy']          = true;
	$GLOBALS['lock_owner']         = 999;
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_change_in_progress', 'a held lock refuses the update' );
	c4_eq( c4_edata( $r, 'retry_after' ), 15, 'lock refusal says retry after 15' );
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;

	// Marker could not be written: nothing changes, copy removed.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$marker_fail = static function ( $value, $point ) {
		return 'marker' === $point ? 'marker' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $marker_fail, 10, 2 );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	remove_filter( 'bt_mcp_test_change_failure', $marker_fail, 10 );
	c4_code( $r, 'bt_mcp_change_marker_failed', 'a marker write failure refuses the update' );
	c4_eq( c4_edata( $r, 'status' ), 507, 'marker failure is 507' );
	c4_eq( c4_backups(), array(), 'marker failure removes the copy' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'marker failure leaves no marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'marker failure releases the lock' );

	// Network-active plugin on multisite is refused.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['is_multisite']       = true;
	$GLOBALS['network_active']     = array( 'hello-dolly/hello.php' => true );
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	c4_code( $r, 'bt_mcp_network_unsupported', 'a network-active plugin is not updated' );
	c4_eq( c4_edata( $r, 'status' ), 403, 'network-wide refusal is 403' );
	$GLOBALS['is_multisite']   = false;
	$GLOBALS['network_active'] = array();

	// Single-file plugin update copies and removes cleanly.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['plugins']['single.php'] = array( 'Name' => 'Single', 'Version' => '1.0', 'RequiresPlugins' => '' );
	$GLOBALS['active_plugins'] = array( 'single.php' );
	c4_write_plugin( 'single.php', "<?php\n/* Plugin Name: Single */\n// Version: 1.0\n// OLD_VERSION\n" );
	c4_offer_plugin( 'single.php', '1.1' );
	$GLOBALS['upgrade_writer'] = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Single */\n// Version: 1.1\n// NEW_VERSION\n" );
		}
	};
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'single.php' ) );
	c4_noerr( $r, 'single-file plugin update succeeds' );
	c4_ok( false !== strpos( (string) file_get_contents( WP_PLUGIN_DIR . '/single.php' ), 'NEW_VERSION' ), 'single-file plugin new version stays' );
	c4_eq( c4_backups(), array(), 'single-file update removes the copy' );
	c4_reset();
}

function test_update_theme_rollback() {
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active']             = 'blocksy';
	$GLOBALS['themes']['blocksy']  = array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'author' => 'CreativeThemes', 'template' => 'blocksy', 'block' => false, 'description' => 'Blocksy' );
	$stored                        = new stdClass();
	$stored->response              = array( 'blocksy' => array( 'new_version' => '2.1.0' ) );
	set_site_transient( 'update_themes', $stored );
	$GLOBALS['upgrade_writer'] = static function ( $kind, $slug ) {
		if ( 'theme' === $kind ) {
			c4_write_theme( $slug, "/* Theme Name: Blocksy */\n/* Version: 2.1.0 */\nBREAKS_SITE\n" );
		}
	};
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'a theme that breaks the site is rolled back' );
	c4_eq( c4_edata( $r, 'kind' ), 'theme', 'theme rollback is reported as a theme' );
	c4_ok( false !== strpos( (string) file_get_contents( get_theme_root( 'blocksy' ) . '/blocksy/style.css' ), 'OLD_THEME' ), 'old theme files are back' );
	c4_ok( false !== strpos( (string) file_get_contents( get_theme_root( 'blocksy' ) . '/blocksy/style.css' ), '2.0.9' ), 'old theme version is back' );
	c4_eq( (string) get_option( 'stylesheet' ), 'blocksy', 'theme switch was not attempted' );
	c4_eq( c4_backups(), array(), 'theme rollback removes the temporary copy' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'theme rollback clears the marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'theme rollback releases the lock' );

	// Theme update that hangs the front page is rolled back and says hung the site.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active']             = 'blocksy';
	$GLOBALS['themes']['blocksy']  = array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'author' => 'CreativeThemes', 'template' => 'blocksy', 'block' => false, 'description' => 'Blocksy' );
	$stored                        = new stdClass();
	$stored->response              = array( 'blocksy' => array( 'new_version' => '2.1.0' ) );
	set_site_transient( 'update_themes', $stored );
	$GLOBALS['upgrade_writer'] = static function ( $kind, $slug ) {
		if ( 'theme' === $kind ) {
			c4_write_theme( $slug, "/* Theme Name: Blocksy */\n/* Version: 2.1.0 */\n/* HANGS_FRONT */\n" );
		}
	};
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	c4_code( $r, 'bt_mcp_update_rolled_back', 'theme update that hangs the front page is rolled back' );
	c4_ok( is_wp_error( $r ) && false !== stripos( $r->get_error_message(), 'hung the site' ), 'hung theme update says it hung the site (got ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) . ')' );
	c4_ok( false !== strpos( (string) file_get_contents( get_theme_root( 'blocksy' ) . '/blocksy/style.css' ), 'OLD_THEME' ), 'old theme files are back after hang rollback' );
	c4_reset();
}

function test_crash_recovery() {
	// Killed right after the files are swapped.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.8\n// NEW_VERSION\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$kill = static function ( $value, $point ) {
		return 'after_swap' === $point ? 'kill' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $kill, 10, 2 );
	$threw = false;
	try {
		bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	} catch ( RuntimeException $e ) {
		$threw = true;
	}
	remove_filter( 'bt_mcp_test_change_failure', $kill, 10 );
	c4_ok( $threw, 'kill switch stops the request after the swap' );
	$marker = get_option( 'bt_mcp_open_change', false );
	c4_ok( is_array( $marker ) && 'plugin_update' === $marker['type'], 'an unfinished update leaves an open marker' );
	c4_ok( 1 === count( c4_backups() ), 'the old copy is still on disk after the kill' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'a dead request leaves the lock free' );

	// A visitor while another request holds the lock leaves everything alone.
	$GLOBALS['lock_busy']  = true;
	$GLOBALS['lock_owner'] = 999;
	c4_eq( BT_MCP_Change_Guard::early_recovery(), false, 'recovery leaves the change alone while its lock is held' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'NEW_VERSION' ), 'files untouched while the lock is held' );
	c4_ok( is_array( get_option( 'bt_mcp_open_change', false ) ), 'marker stays while the lock is held' );
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;

	// The next request with no holder recovers the old files.
	c4_eq( BT_MCP_Change_Guard::early_recovery(), true, 'the next request recovers the open change' );
	$text = (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) );
	c4_ok( false !== strpos( $text, 'OLD_VERSION' ) && false === strpos( $text, 'NEW_VERSION' ), 'recovery puts the old plugin files back' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'recovery clears the marker' );
	c4_eq( c4_backups(), array(), 'recovery removes the leftover copy' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'recovery releases the lock' );

	// Option-row fallback lock: an unexpired row blocks, an expired one recovers.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$ctx = BT_MCP_Change_Guard::begin_update( 'plugin', 'hello-dolly/hello.php' );
	c4_noerr( $ctx, 'guard begins an update for the fallback lock test' );
	file_put_contents( c4_plugin_file( 'hello-dolly/hello.php' ), "<?php\n// NEW_VERSION\n" );
	BT_MCP_Change_Lock::release();
	$GLOBALS['no_named_lock'] = true;
	update_option( 'bt_mcp_change_lock', array( 'token' => 'other', 'expires' => time() + 100 ) );
	c4_eq( BT_MCP_Change_Guard::early_recovery(), false, 'an unexpired fallback lock row blocks recovery' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'NEW_VERSION' ), 'files untouched while the fallback row is live' );
	update_option( 'bt_mcp_change_lock', array( 'token' => 'old', 'expires' => time() - 10 ) );
	c4_eq( BT_MCP_Change_Guard::early_recovery(), true, 'an expired fallback lock row lets recovery run' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'fallback recovery restores the old files' );
	$GLOBALS['no_named_lock'] = false;
	delete_option( 'bt_mcp_change_lock' );

	// Keeping Second Shift first in the active plugin list while a change is open.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'akismet/akismet.php', 'hello-dolly/hello.php', 'bt-mcp/bt-mcp.php' );
	$ctx = BT_MCP_Change_Guard::begin_update( 'plugin', 'hello-dolly/hello.php' );
	c4_noerr( $ctx, 'guard begins an update for the plugin order test' );
	$active = (array) get_option( 'active_plugins' );
	c4_eq( $active[0], 'bt-mcp/bt-mcp.php', 'Second Shift is moved first in the active plugin list while a change is open' );
	update_option( 'active_plugins', array( 'akismet/akismet.php', 'hello-dolly/hello.php', 'bt-mcp/bt-mcp.php' ) );
	$active = (array) get_option( 'active_plugins' );
	c4_eq( $active[0], 'bt-mcp/bt-mcp.php', 'a plugin-list save during the change keeps Second Shift first' );
	BT_MCP_Change_Guard::cancel_change( $ctx );
	$active = (array) get_option( 'active_plugins' );
	c4_ok( $active === array( 'akismet/akismet.php', 'hello-dolly/hello.php', 'bt-mcp/bt-mcp.php' ), 'normal plugin order is put back after the change (got ' . json_encode( $active ) . ')' );
}

function test_unknown_report_top() {
	c4_reset();
	BT_MCP_Audit::log( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'ok', 'undo=1 health=unknown' );
	BT_MCP_Audit::log( 'wp_update_theme', array( 'stylesheet' => 'blocksy' ), 'error', 'bt_mcp_update_rolled_back home failed' );
	$report = BT_MCP_Morning_Report::build( time() - 3600 );
	c4_ok( is_array( $report ) && isset( $report['body'] ), 'morning report builds with unknown health' );
	$body = is_array( $report ) ? $report['body'] : '';
	$u    = strpos( $body, 'site health unknown' );
	$r    = strpos( $body, 'bt_mcp_update_rolled_back' );
	c4_ok( false !== $u, 'morning report lists the unknown-health update' );
	c4_ok( false !== $r, 'morning report still lists the rolled-back update' );
	c4_ok( false !== $u && false !== $r && $u < $r, 'unknown-health update is at the top of the rolled-back section' );

	// Only an unknown-health success: it must not be counted again as an other call.
	c4_reset();
	BT_MCP_Audit::log( 'wp_update_plugin', array( 'plugin' => 'hello-dolly/hello.php' ), 'ok', 'undo=1 health=unknown' );
	$report = BT_MCP_Morning_Report::build( time() - 3600 );
	$body   = is_array( $report ) ? $report['body'] : '';
	c4_ok( false === strpos( $body, 'other call(s) ran' ), 'an unknown-health update is not counted again under everything else' );
}

function test_snippet_safe_mode_constant() {
	c4_reset();
	update_option(
		'bt_mcp_open_change',
		array(
			'id'      => 'snipcrash1',
			'type'    => 'snippet',
			'target'  => '1',
			'started' => time(),
			'undo'    => array(),
		),
		false
	);
	c4_eq( BT_MCP_Change_Guard::early_recovery(), true, 'snippet change recovers at load' );
	c4_ok( defined( 'CODE_SNIPPETS_SAFE_MODE' ), 'snippet recovery defines CODE_SNIPPETS_SAFE_MODE for this visit' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'snippet recovery clears the marker' );
}

function test_change_guard_hardening() {
	// Baseline home timeout while login and ajax answer: the site can fetch
	// itself, so a later healthy home is a note, not unknown.
	c4_reset();
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'ok', 'baseline home timeout with other pages answering is not unknown' );
	c4_ok( isset( $cmp['notes']['home'] ), 'baseline home timeout is noted' );

	// Every baseline target unreachable: unknown, even with no home target.
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	};
	$before = BT_MCP_Site_Check::snapshot( array( 'ajax' => admin_url( 'admin-ajax.php' ) ) );
	$after  = BT_MCP_Site_Check::after( $before, array( 'ajax' => admin_url( 'admin-ajax.php' ) ) );
	$cmp    = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'unknown', 'an unreachable baseline with no home target is unknown' );

	// Image-only home page counts as content before the change.
	$GLOBALS['blank_home'] = false;
	$GLOBALS['remote_get_handler'] = static function ( $url ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '/' === $path ) {
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => ! empty( $GLOBALS['blank_home'] ) ? '<html><body></body></html>' : '<html><body><img src="a.jpg"></body></html>',
			);
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	};
	$before = BT_MCP_Site_Check::snapshot();
	$GLOBALS['blank_home'] = true;
	$after = BT_MCP_Site_Check::after( $before );
	$cmp   = BT_MCP_Site_Check::compare( $before, $after );
	c4_eq( $cmp['state'], 'failed', 'an image-only home page that becomes blank fails' );

	// Protection-file failure refuses the copy and changes nothing.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$protect_fail = static function ( $value, $point ) {
		return 'protect' === $point ? 'protect' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $protect_fail, 10, 2 );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	remove_filter( 'bt_mcp_test_change_failure', $protect_fail, 10 );
	c4_code( $r, 'bt_mcp_backup_copy_failed', 'a protection write failure refuses the copy' );
	c4_eq( c4_edata( $r, 'status' ), 507, 'protection failure is 507' );
	c4_eq( c4_backups(), array(), 'protection failure removes the copy folder' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'nothing changed when protection fails' );

	// Active plugin order could not be saved: refuse before the swap.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php', 'hello-dolly/hello.php' );
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$order_fail = static function ( $value, $point ) {
		return 'order' === $point ? 'order' : $value;
	};
	add_filter( 'bt_mcp_test_change_failure', $order_fail, 10, 2 );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	remove_filter( 'bt_mcp_test_change_failure', $order_fail, 10 );
	c4_code( $r, 'bt_mcp_plugin_order_failed', 'a failed plugin-order save refuses the update' );
	c4_eq( c4_backups(), array(), 'order failure removes the copy' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'order failure leaves no marker' );
	c4_eq( BT_MCP_Change_Lock::held(), false, 'order failure releases the lock' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'order failure changes nothing' );

	// A committed marker left by an interrupted cleanup keeps the new files.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$ctx = BT_MCP_Change_Guard::begin_update( 'plugin', 'hello-dolly/hello.php' );
	c4_noerr( $ctx, 'guard begins an update for the committed marker test' );
	file_put_contents( c4_plugin_file( 'hello-dolly/hello.php' ), "<?php\n// New kept version\n" );
	$marker              = $ctx['marker'];
	$marker['committed'] = true;
	update_option( 'bt_mcp_open_change', $marker, false );
	BT_MCP_Change_Lock::release();
	c4_eq( BT_MCP_Change_Guard::early_recovery(), true, 'committed marker recovery runs' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'New kept version' ), 'committed recovery keeps the new files' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'committed recovery clears the marker' );
	c4_eq( c4_backups(), array(), 'committed recovery removes the leftover copy' );

	// A restore interrupted after the rename finishes on the next request.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$ctx = BT_MCP_Change_Guard::begin_update( 'plugin', 'hello-dolly/hello.php' );
	c4_noerr( $ctx, 'guard begins an update for the interrupted restore test' );
	$marker              = $ctx['marker'];
	$marker['restoring'] = true;
	update_option( 'bt_mcp_open_change', $marker, false );
	file_put_contents( c4_plugin_file( 'hello-dolly/hello.php' ), "<?php\n// OLD_VERSION restored\n" );
	BT_MCP_Change_Guard::remove_path( $ctx['marker']['undo']['backup_dir'] );
	BT_MCP_Change_Lock::release();
	c4_eq( BT_MCP_Change_Guard::early_recovery(), true, 'an interrupted restore completes on the next request' );
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'interrupted restore clears the marker' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION restored' ), 'restored files stay in place' );

	// Shutdown must not restore when this request lost the lock.
	c4_reset();
	$GLOBALS['remote_get_handler'] = 'c4_site_handler';
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$ctx = BT_MCP_Change_Guard::begin_update( 'plugin', 'hello-dolly/hello.php' );
	c4_noerr( $ctx, 'guard begins an update for the shutdown lock test' );
	file_put_contents( c4_plugin_file( 'hello-dolly/hello.php' ), "<?php\n// NEW_VERSION\n" );
	BT_MCP_Change_Lock::release();
	BT_MCP_Change_Guard::shutdown_recovery();
	c4_eq( get_option( 'bt_mcp_open_change', false ), $ctx['marker'], 'shutdown without the lock keeps the marker' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'NEW_VERSION' ), 'shutdown without the lock does not touch files' );
	BT_MCP_Change_Guard::early_recovery();
	c4_eq( get_option( 'bt_mcp_open_change', false ), false, 'next request still recovers after that shutdown' );

	// Unreachable site refuses before the upgrader runs, so nothing is touched.
	c4_reset();
	$GLOBALS['active_plugins']     = array( 'hello-dolly/hello.php' );
	$GLOBALS['remote_get_handler'] = static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
	};
	$GLOBALS['upgrade_fails']      = array( 'hello-dolly/hello.php' => true );
	$GLOBALS['upgrade_writer']     = static function ( $kind, $plugin ) {
		if ( 'plugin' === $kind ) {
			file_put_contents( c4_plugin_file( $plugin ), "<?php\n// NEW_VERSION partial\n" );
		}
	};
	c4_offer_plugin( 'hello-dolly/hello.php', '1.8' );
	$r = bt_mcp_handle_wp_update_plugin( array( 'plugin' => 'hello-dolly/hello.php' ) );
	unset( $GLOBALS['upgrade_fails'] );
	c4_code( $r, 'bt_mcp_site_unchecked', 'upgrader is not started on an unreachable site' );
	c4_ok( false !== strpos( (string) file_get_contents( c4_plugin_file( 'hello-dolly/hello.php' ) ), 'OLD_VERSION' ), 'files are untouched when the site cannot be checked beforehand' );
	c4_eq( c4_backups(), array(), 'no copy is made for a refused update' );

	// Another request saving the plugin list during an open change keeps
	// Second Shift first.
	c4_reset();
	update_option( 'bt_mcp_open_change', array( 'id' => 'busy1', 'type' => 'plugin_update' ), false );
	$GLOBALS['active_plugins'] = array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php' );
	$GLOBALS['lock_busy']      = true;
	$GLOBALS['lock_owner']     = 999;
	c4_eq( BT_MCP_Change_Guard::early_recovery(), false, 'a busy open change is left alone' );
	update_option( 'active_plugins', array( 'akismet/akismet.php', 'bt-mcp/bt-mcp.php' ) );
	$now = array_values( (array) get_option( 'active_plugins', array() ) );
	c4_eq( $now[0], 'bt-mcp/bt-mcp.php', 'a visitor save during an open change keeps Second Shift first' );
	$GLOBALS['lock_busy']  = false;
	$GLOBALS['lock_owner'] = 0;
	delete_option( 'bt_mcp_open_change' );

	// Morning report: an unknown-health noted call does not subtract from the
	// count of unrelated successful calls.
	$m = new ReflectionMethod( 'BT_MCP_Morning_Report', 'other_calls_count' );
	$m->setAccessible( true );
	$rows   = array(
		array( 'id' => 11, 'tool_name' => 'wp_update_plugin', 'result' => 'ok', 'detail' => 'undo=1 health=unknown' ),
		array( 'id' => 12, 'tool_name' => 'wp_update_post', 'result' => 'ok', 'detail' => 'undo=2' ),
	);
	$noted  = array( array( 'result_audit_id' => 11 ) );
	$others = $m->invoke( null, $rows, $noted, 0 );
	c4_eq( $others, 1, 'unknown-health noted call is not subtracted from unrelated successful calls' );
}
