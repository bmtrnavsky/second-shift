<?php
/**
 * Code Snippets tool stubs, loaded AFTER b9-stubs.php (options, users,
 * capabilities, the audit wpdb shim).
 *
 * Adds: a wpdb subclass that also answers updates to the fake snippets table,
 * a loopback model (wp_remote_get) in which the site fails while any active
 * snippet holds the marker BREAKS_SITE, and the fixture reset. The fake Code
 * Snippets plugin itself is namespaced, so it lives in
 * snippets-fake-plugin.php, which the runner writes to /fake/ and the tests
 * require only after the plugin-absent group has run.
 */

class BT_MCP_Test_Snippets_WPDB extends BT_MCP_Test_WPDB {
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( 'wp_snippets' !== $table ) {
			return parent::update( $table, $data, $where );
		}
		$GLOBALS['cs_db_updates'][] = array( 'data' => $data, 'where' => $where );
		if ( ! empty( $GLOBALS['cs_update_fail'] ) ) {
			--$GLOBALS['cs_update_fail'];
			return false;
		}
		$id = (int) $where['id'];
		if ( ! isset( $GLOBALS['cs_table'][ $id ] ) ) {
			return 0;
		}
		if ( ! empty( $GLOBALS['cs_mangle_update'] ) && isset( $data['code'] ) ) {
			$data['code'] .= "\n// mangled";
			$GLOBALS['cs_mangle_update'] = false;
		}
		$GLOBALS['cs_table'][ $id ] = array_merge( $GLOBALS['cs_table'][ $id ], $data );
		return 1;
	}
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . rawurlencode( (string) $value );
	}
}

// The loopback model (wp_remote_get) lives in b9-stubs.php so every runner
// uses one definition; it answers the snippet fixtures here too.

/**
 * Fixture: b9 base (brad = user 1, administrator, pinned admin) plus a
 * snippets table.
 */
function bt_mcp_snip_reset() {
	bt_mcp_test_reset();
	$GLOBALS['wpdb']                 = new BT_MCP_Test_Snippets_WPDB();
	$GLOBALS['is_multisite']         = false;
	$GLOBALS['probes']               = array();
	$GLOBALS['probe_transport_fail'] = false;
	$GLOBALS['probe_force_status']   = 0;
	$GLOBALS['probe_sequence']       = array();
	$GLOBALS['cs_db_updates']        = array();
	$GLOBALS['cs_update_fail']       = 0;
	$GLOBALS['cs_mangle_update']     = false;
	$GLOBALS['cs_mangle_create']     = false;
	$GLOBALS['cs_create_fail']       = false;
	$GLOBALS['cs_activate_noop']     = false;
	$GLOBALS['cs_deactivate_fail']   = false;
	$GLOBALS['cs_cap']               = 'manage_options';
	$GLOBALS['cs_cache']             = null;
	$GLOBALS['cs_next_id']           = 20;
	$GLOBALS['cs_locked']            = array( 4 => true );
	$GLOBALS['cs_table']             = array();
	$rows = array(
		1 => array( 'Lowercase uploads', 'Make upload names lowercase', "add_filter( 'sanitize_file_name', 'mb_strtolower' );", 'media, uploads', 'global', 10, 0 ),
		2 => array( 'Admin bar off', 'Hide the toolbar', "add_filter( 'show_admin_bar', '__return_false' );", 'ui', 'front-end', 10, 1 ),
		3 => array( 'Site CSS', 'Brand color', 'body { color: #222; }', 'css, brand', 'site-css', 5, 1 ),
		4 => array( 'Locked one', 'Do not touch', "add_filter( 'x', '__return_true' );", '', 'global', 10, 0 ),
		5 => array( 'Trashed one', '', "add_filter( 'y', '__return_true' );", '', 'global', 10, -1 ),
		6 => array( 'Condition', '', '{"rules":[]}', '', 'condition', 10, 0 ),
		7 => array( 'Secrets', 'API client', "define( 'MY_API_KEY', 'notreallysecretvalue' );\n\$client = new Client( 'sk_live_abcdefgh12345678' );\n\$opts = array( 'password' => 'hunter2hunter2', 'label' => 'plain text' );", 'api', 'global', 10, 0 ),
		8 => array( 'Footer JS', '', 'console.log("hi");', '', 'site-footer-js', 10, 0 ),
	);
	foreach ( $rows as $id => $r ) {
		$GLOBALS['cs_table'][ $id ] = array(
			'id'          => $id,
			'name'        => $r[0],
			'description' => $r[1],
			'code'        => $r[2],
			'tags'        => $r[3],
			'scope'       => $r[4],
			'priority'    => (string) $r[5],
			'active'      => (string) $r[6],
			'modified'    => '2026-10-20 12:00:00',
		);
	}
	$GLOBALS['options']['recently_active_snippets'] = array( 1 => 1700000000, 8 => 1700005000, 99 => 1700009000 );
}

/**
 * Hash of every piece of state a snippet tool could touch.
 */
function bt_mcp_snip_state() {
	return hash( 'sha256', serialize( array( $GLOBALS['options'], $GLOBALS['cs_table'], $GLOBALS['cs_locked'] ) ) );
}
