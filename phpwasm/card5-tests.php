<?php
/**
 * Card 5 tests: small items and honest docs (version, header, settings link,
 * corrected text, and plugin-specific modules registered through one action).
 */

$GLOBALS['passes'] = isset( $GLOBALS['passes'] ) ? $GLOBALS['passes'] : 0;
$GLOBALS['fails']  = isset( $GLOBALS['fails'] ) ? $GLOBALS['fails'] : 0;

function c5_ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function c5_eq( $expected, $actual, $label ) {
	return c5_ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 240 ) . ', want ' . substr( var_export( $expected, true ), 0, 240 ) . ')' );
}

function c5_contains( $haystack, $needle, $label ) {
	return c5_ok( false !== strpos( (string) $haystack, $needle ), $label );
}

function c5_not_contains( $haystack, $needle, $label ) {
	return c5_ok( false === strpos( (string) $haystack, $needle ), $label );
}

function c5_doc( $name ) {
	return isset( $GLOBALS['card5_docs'][ $name ] ) ? (string) $GLOBALS['card5_docs'][ $name ] : '';
}

function c5_plugin_source( $name ) {
	return isset( $GLOBALS['plugin_sources'][ $name ] ) ? (string) $GLOBALS['plugin_sources'][ $name ] : '';
}

function c5_reset() {
	smart_reset();
	$GLOBALS['filters']         = array();
	$GLOBALS['wp_filter']       = array();
	$GLOBALS['settings_errors'] = array();
	$GLOBALS['user_meta']       = array();
	$GLOBALS['users']           = array();
	$GLOBALS['user_id']         = 1;
	$GLOBALS['redirect']        = '';
	update_option( 'bt_mcp_mode', 'smart' );
	update_option( 'bt_mcp_admin_user', 1 );
	update_option( 'bt_mcp_connecting_user', 1 );
}

$GLOBALS['c5_module_hook_calls'] = 0;

function c5_test_module_hook( $registry ) {
	++$GLOBALS['c5_module_hook_calls'];
	$registry::register( 'c5-test', array( 'wp_c5_test_tool' => 'c5-test.php' ), '/tmp/c5-modules/' );
	$registry::register( 'c5-shadow', array( 'wp_count_posts' => 'ghost.php' ), '/tmp/c5-modules/' );
}

function c5_early_shadow_hook() {
	BT_MCP_Modules::register( 'c5-early', array( 'wp_list_snippets' => 'ghost.php' ), '/tmp/c5-early/' );
}

function test_module_action() {
	BT_MCP_Modules::reset();
	add_action( 'bt_mcp_register_modules', 'c5_test_module_hook' );
	BT_MCP_Modules::init();
	c5_eq( 1, $GLOBALS['c5_module_hook_calls'], 'bt_mcp_register_modules action fires once' );
	c5_eq( '/tmp/c5-modules/c5-test.php', BT_MCP_Modules::file( 'wp_c5_test_tool' ), 'registered module file resolves to the add-on folder' );
	c5_eq( 'c5-test.php', BT_MCP_Modules::handler_map()['wp_c5_test_tool'] ?? '', 'registered module appears in the module handler map' );
	c5_ok( false === BT_MCP_Modules::register( 'c5-test', array( 'wp_other' => 'other.php' ) ), 'duplicate module id is refused' );
	BT_MCP_Modules::register( 'c5-claim', array( 'wp_c5_test_tool' => 'other.php' ) );
	c5_eq( '/tmp/c5-modules/c5-test.php', BT_MCP_Modules::file( 'wp_c5_test_tool' ), 'first module to claim a tool keeps it' );
	c5_eq( true, BT_MCP_Modules::register( 'c5-empty', array() ), 'a module with no tools still registers' );
	c5_ok( false === BT_MCP_Modules::register( 'code-snippets', array( 'wp_other' => 'other.php' ) ), 'an add-on cannot take a shipped module id' );

	BT_MCP_Modules::reset();
	add_action( 'bt_mcp_register_modules', 'c5_early_shadow_hook', -1000001 );
	BT_MCP_Modules::init();
	c5_not_contains( BT_MCP_Modules::file( 'wp_list_snippets' ), 'c5-early', 'an early hook callback cannot displace a shipped module handler' );
	c5_contains( BT_MCP_Modules::file( 'wp_list_snippets' ), 'includes/modules/class-bt-mcp-handlers-snippets.php', 'shipped snippets handler survives an early hook callback' );
	remove_action( 'bt_mcp_register_modules', 'c5_early_shadow_hook', -1000001 );
}

function test_module_builtin() {
	BT_MCP_Modules::reset();
	BT_MCP_Modules::init();
	$expected = array(
		'wp_get_blocksy_status',
		'wp_toggle_blocksy_extension',
		'wp_get_spectra_census',
		'wp_update_spectra_attrs',
		'wp_get_rankmath_globals',
		'wp_update_rankmath_globals',
		'wp_get_author_social',
		'wp_update_author_social',
		'wp_get_litespeed_config',
		'wp_update_litespeed_config',
		'wp_list_snippets',
		'wp_get_snippet',
		'wp_save_snippet',
		'wp_activate_snippet',
		'wp_deactivate_snippet',
	);
	$map = BT_MCP_Modules::handler_map();
	foreach ( $expected as $tool ) {
		c5_ok( isset( $map[ $tool ] ), 'built-in module tool registered: ' . $tool );
		c5_contains( BT_MCP_Modules::file( $tool ), 'includes/modules/', 'module file lives under includes/modules/: ' . $tool );
	}
	$registry = BT_MCP_Registry::handler_map();
	foreach ( $expected as $tool ) {
		c5_ok( isset( $registry[ $tool ] ), 'registry handler map includes module tool: ' . $tool );
	}
	c5_eq( 'class-bt-mcp-proof-handlers.php', $registry['wp_count_posts'], 'a module cannot displace a core handler' );
	c5_ok( isset( $GLOBALS['plugin_sources']['includes/modules/class-bt-mcp-handlers-snippets.php'] ), 'Code Snippets module file is under includes/modules' );
	c5_ok( ! isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snippets.php'] ), 'Code Snippets handler no longer sits in includes/tools' );
	c5_ok( isset( $GLOBALS['plugin_sources']['includes/modules/class-bt-mcp-handlers-blocksy-spectra.php'] ), 'Blocksy/Spectra module file is under includes/modules' );
	c5_ok( isset( $GLOBALS['plugin_sources']['includes/modules/class-bt-mcp-handlers-rankmath-globals.php'] ), 'Rank Math module file is under includes/modules' );
	c5_ok( isset( $GLOBALS['plugin_sources']['includes/modules/class-bt-mcp-handlers-author-social.php'] ), 'author social module file is under includes/modules' );
	c5_ok( isset( $GLOBALS['plugin_sources']['includes/modules/class-bt-mcp-handlers-litespeed-config.php'] ), 'LiteSpeed module file is under includes/modules' );
	c5_ok( ! isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-blocksy-spectra.php'] ), 'Blocksy/Spectra handler no longer sits in includes/tools' );
	c5_ok( ! isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-rankmath-globals.php'] ), 'Rank Math handler no longer sits in includes/tools' );
	c5_ok( ! isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-author-social.php'] ), 'author social handler no longer sits in includes/tools' );
	c5_ok( ! isset( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-litespeed-config.php'] ), 'LiteSpeed handler no longer sits in includes/tools' );
}

function test_header_and_version() {
	$main = c5_plugin_source( 'bt-mcp.php' );
	c5_contains( $main, ' * Requires Plugins:  mcp-adapter', 'plugin header declares Requires Plugins: mcp-adapter' );
	c5_contains( $main, ' * Version:           1.1.0', 'plugin header version is 1.1.0' );
	c5_contains( $main, "define( 'BT_MCP_VERSION', '1.1.0' )", 'BT_MCP_VERSION is 1.1.0' );
	$readme = c5_doc( 'readme.txt' );
	c5_contains( $readme, 'Stable tag: 1.1.0', 'readme stable tag is 1.1.0' );
	c5_contains( $readme, '= 1.1.0 =', 'readme changelog has 1.1.0' );
	c5_contains( $readme, 'Requires Plugins: mcp-adapter', 'readme mentions the adapter requirement' );
	$changelog = c5_doc( 'CHANGELOG.md' );
	c5_contains( $changelog, '## 1.1.0 — 2026-12-31', 'CHANGELOG opens 1.1.0 with a date' );
	c5_not_contains( $changelog, '1.1.0 — in progress', 'CHANGELOG no longer says in progress' );
	$root = c5_doc( 'README.md' );
	c5_contains( $root, '- Version: **1.1.0**', 'README version is 1.1.0' );
	c5_contains( $root, '`Requires Plugins: mcp-adapter`', 'README documents Requires Plugins' );
	c5_contains( $root, '**179 tools**', 'README tool count is 179' );
}

function test_honest_docs() {
	$root    = c5_doc( 'README.md' );
	$guide   = c5_doc( 'CONNECT-GUIDE.md' );
	$catalog = c5_plugin_source( 'includes/bt-mcp-tool-catalog.php' );

	c5_contains( $root, 'Smart mode does not ask about every dangerous tool', 'README says Smart does not ask about every dangerous tool' );
	c5_not_contains( $root, "also require the pinned\nadmin user and, in Smart mode, the owner's approval", 'README no longer claims Smart asks about every dangerous tool' );

	c5_contains( $guide, '179-tool catalog', 'connect guide tool count is 179' );
	c5_not_contains( $guide, '176-tool', 'connect guide has no stale 176-tool count' );
	c5_contains( $guide, 'Requires Plugins: mcp-adapter', 'connect guide mentions Requires Plugins' );
	c5_contains( $guide, '**Connection check**', 'connect guide uses the Connection check name' );
	c5_not_contains( strtolower( $guide ), 'preflight', 'connect guide has no preflight jargon' );
	c5_contains( $guide, 'bt_mcp_approval_pending', 'connect guide names the Smart/YOLO pending error code' );
	c5_contains( $guide, 'bt_mcp_approval_required', 'connect guide names the Safe error code' );
	c5_contains( $guide, 'bt-mcp-search-tools', 'connect guide names the client-facing tool names' );
	c5_not_contains( $guide, 'your pinned user\'s login', 'connect guide does not promise a login the card never shows' );
	c5_not_contains( $guide, 'on and up to date', 'connect guide does not claim an adapter version check' );
	c5_contains( $guide, 'WordPress did not sign a user in', 'connect guide describes bt_mcp_not_logged_in accurately' );
	c5_not_contains( $guide, 'No Authorization header reached PHP', 'connect guide no longer equates not_logged_in with only a missing header' );
	c5_contains( $guide, 'WordPress did not authenticate an Application Password', 'connect guide covers cookie/OAuth sessions in the 401 meaning' );
	c5_not_contains( $guide, 'A `401` means the header or password is wrong', 'connect guide no longer narrows every 401 to a bad header or password' );
	c5_contains( $guide, 'at least one account is', 'connect guide does not claim an account can connect from list membership alone' );

	c5_contains( $catalog, 'Only a short list of collections is reachable', 'wp_rest_write description names its short allowlist' );
	c5_contains( $catalog, 'posts, pages, media, categories, tags, comments, taxonomies', 'wp_rest_write description lists the reachable collections' );
	c5_not_contains( $catalog, 'Only /wp/v2 is reachable; the route shape and param keys are validated. The settings url', 'wp_rest_write no longer claims all of /wp/v2' );
}

function test_settings_link_and_copy() {
	c5_reset();
	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'overview' );
	set_transient( 'bt_mcp_screen_health', array( 'site' => 'ok', 'at' => time() ), 300 );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$out = ob_get_clean();

	c5_contains( $out, 'href="https://bradtrnavsky.com/work-with-me/"', 'Work with me link points at the site page' );
	c5_contains( $out, 'target="_blank" rel="noopener noreferrer"', 'external link opens safely' );
	c5_contains( $out, '>Work with me</a>', 'link label is Work with me' );
	c5_ok( false === stripos( $out, 'donat' ), 'donation link is left out (no address supplied)' );
	c5_ok( false === stripos( $out, 'nothing parks' ), 'settings screen does not say YOLO parks nothing' );
	c5_not_contains( $out, 'YOLO replaces the old full-autonomy checkbox', 'fresh install does not show upgraded-only autonomy note' );
	c5_contains( $out, 'Restoring a backup snapshot', 'Smart card lists snapshot restore' );
	c5_contains( $out, 'Running a scheduled job that isn', 'Smart card lists non-core scheduled jobs' );
	c5_contains( $out, 'deleting a menu with more than 200 items', 'Smart card lists large menu deletes' );
	c5_contains( $out, 'The MCP Adapter is off<', 'Connection check row matches failing state without claiming a version check' );
	c5_not_contains( $out, 'on and up to date', 'settings screen does not claim an adapter version check' );
	c5_contains( $out, 'An account is allowed to connect', 'Connection check says allowed-list membership, not a proven connection' );
	c5_not_contains( $out, 'A WordPress account can connect', 'Connection check does not claim a connection works without a password' );

	// On an upgraded site, the YOLO replaces full-autonomy note does appear.
	update_option( 'bt_mcp_upgraded_from_legacy', '1', false );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$upgraded_out = ob_get_clean();
	c5_contains( $upgraded_out, 'runs nearly everything, and the stop list still waits', 'upgraded site says the YOLO stop list still waits' );
	delete_option( 'bt_mcp_upgraded_from_legacy' );

	$_GET = array( 'page' => 'bt-mcp', 'tab' => 'approvals' );
	ob_start();
	BT_MCP_Admin_Screen::render();
	$approvals = ob_get_clean();
	c5_contains( $approvals, 'https://bradtrnavsky.com/work-with-me/', 'link stays on every settings tab' );
	$_GET = array();

	foreach ( $GLOBALS['plugin_sources'] as $name => $src ) {
		if ( 'includes/admin/class-bt-mcp-admin-screen.php' === $name ) {
			continue;
		}
		if ( false !== strpos( (string) $src, 'work-with-me' ) ) {
			c5_ok( false, 'link must appear only on the settings screen, found in ' . $name );
		}
	}
	c5_ok( true, 'Work with me link appears only on the settings screen' );
}
