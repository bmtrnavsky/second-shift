<?php
/**
 * Blocksy + Spectra harness stubs (php-wasm 8.3), loaded after b8-stubs.php.
 *
 * b8-stubs.php models WordPress (options, posts, caps, blocks, transients)
 * and the fake gate. This file adds only what the four Blocksy/Spectra
 * handlers need: theme/companion version fixtures, trailingslashit, and a
 * reset helper that seeds a fake Spectra registry (two server-registered
 * uagb types) plus known-slug filters for the JS-only split.
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;

function ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function eq( $actual, $expected, $label ) {
	return ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 300 ) . ', want ' . substr( var_export( $expected, true ), 0, 300 ) . ')' );
}

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label . ' code' );
}

function trailingslashit( $value ) {
	return rtrim( (string) $value, '/' ) . '/';
}

function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	if ( isset( $GLOBALS['options'] ) && array_key_exists( $name, $GLOBALS['options'] ) ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}

function is_multisite() {
	return false;
}

function wp_cache_delete( $key, $group = '' ) {
	return true;
}

function remove_filter( $tag, $callback, $priority = 10 ) {
	return true;
}

function home_url( $path = '' ) {
	return 'https://example.test' . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) );
}

function site_url( $path = '' ) {
	return 'http://example.test/' . ltrim( (string) $path, '/' );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . rawurlencode( (string) $value );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) && isset( $response['body'] ) ? $response['body'] : '';
	}
}

function get_stylesheet() {
	return 'blocksy';
}

class BT_MCP_Test_Theme {
	public function exists() {
		return true;
	}
	public function get( $field ) {
		if ( 'Version' === $field ) {
			return isset( $GLOBALS['test_theme_version'] ) ? $GLOBALS['test_theme_version'] : null;
		}
		return null;
	}
}

function wp_get_theme( $stylesheet = null ) {
	return new BT_MCP_Test_Theme();
}

function get_file_data( $file, $headers ) {
	$out = array();
	foreach ( (array) $headers as $key => $label ) {
		$out[ $key ] = isset( $GLOBALS['test_companion_version'] ) ? $GLOBALS['test_companion_version'] : '';
	}
	return $out;
}

/**
 * Reset fixture state for one group.
 */
function bt_mcp_blockspec_reset() {
	bt_mcp_test_reset();
	$GLOBALS['bt_mcp_mode']            = 'smart';
	$GLOBALS['filters']                = array();
	$GLOBALS['transients']             = array();
	$GLOBALS['test_theme_version']     = '2.1.9';
	$GLOBALS['test_companion_version'] = '2.1.60';
	$GLOBALS['caps']['edit_theme_options'] = true;
	$GLOBALS['caps']['read']               = true;
	$GLOBALS['caps']['edit_posts']         = true;

	WP_Block_Type_Registry::get_instance()->bt_mcp_test_reset_extra();
	WP_Block_Type_Registry::get_instance()->bt_mcp_test_register(
		'uagb/faq',
		new BT_MCP_Test_Block_Type(
			'uagb/faq', 'FAQ', 'content',
			array(
				'question' => array( 'type' => 'string' ),
				'answer'   => array( 'type' => 'string' ),
				'columns'  => array( 'type' => 'integer' ),
			)
		)
	);
	WP_Block_Type_Registry::get_instance()->bt_mcp_test_register(
		'uagb/advanced-heading',
		new BT_MCP_Test_Block_Type(
			'uagb/advanced-heading', 'Advanced Heading', 'content',
			array(
				'level' => array( 'type' => 'integer' ),
				'title' => array( 'type' => 'string' ),
			)
		)
	);

	// Known-slug universe: the two registered types plus two JS-only ones.
	$GLOBALS['filters']['bt_mcp_spectra_known_slugs'] = function () {
		return array( 'uagb/faq', 'uagb/advanced-heading', 'uagb/table-of-contents', 'uagb/post-grid' );
	};
	$GLOBALS['filters']['bt_mcp_blocksy_available_extensions'] = function ( $slugs ) {
		$extra = array( 'cookies-consent', 'newsletter-subscribe', 'product-reviews', 'trending', 'sticky-header' );
		return array_values( array_unique( array_merge( (array) $slugs, $extra ) ) );
	};
}

/**
 * Seed a post carrying the given raw markup; returns the id.
 *
 * @param string $content Raw post_content.
 * @return int
 */
function bt_mcp_blockspec_seed_post( $content ) {
	$id  = ++$GLOBALS['next_post_id'];
	$row = bt_mcp_test_post_row(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'Spectra fixture',
			'post_content' => $content,
		)
	);
	$row['ID'] = $id;
	$GLOBALS['posts'][ $id ] = $row;
	return $id;
}

/**
 * Transient helpers for the census cache path (b8-stubs.php has none).
 */
function get_transient( $name ) {
	return isset( $GLOBALS['transients'][ $name ] ) ? $GLOBALS['transients'][ $name ] : false;
}
function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['transients'][ $name ] = $value;
	return true;
}
