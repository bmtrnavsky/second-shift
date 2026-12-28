<?php
/**
 * WordPress stubs for the B5 appearance handlers, run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough surface to execute the real handler code,
 * plus a scripted REST layer (widgets, sidebars, global styles) so the tools that
 * delegate to core controllers can be asserted without WordPress.
 */

define( 'ABSPATH', '/tmp/wp/' );

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class WP_Post {
	public $ID = 0;
	public $post_type = 'post';
	public $post_content = '';
	public $post_title = '';
	public $post_name = '';
	public $post_status = 'publish';
	public $post_parent = 0;
	public $menu_order = 0;
	public function __construct( $data = array() ) {
		foreach ( (array) $data as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class WP_Theme {
	private $slug;
	private $data;
	public function __construct( $slug, $data ) {
		$this->slug = $slug;
		$this->data = $data;
	}
	public function get( $field ) {
		$map = array(
			'Name'        => 'name',
			'Version'     => 'version',
			'Author'      => 'author',
			'Description' => 'description',
			'RequiresWP'  => 'requires',
			'RequiresPHP' => 'requires_php',
			'Template'    => 'template',
		);
		$key = isset( $map[ $field ] ) ? $map[ $field ] : strtolower( $field );
		return isset( $this->data[ $key ] ) ? $this->data[ $key ] : '';
	}
	public function get_stylesheet() {
		return $this->slug;
	}
	public function get_template() {
		return ! empty( $this->data['template'] ) ? $this->data['template'] : $this->slug;
	}
	public function exists() {
		return ! empty( $this->data['exists'] );
	}
	public function parent() {
		if ( empty( $this->data['parent'] ) ) {
			return false;
		}
		// Core returns false when the parent theme is not installed.
		if ( empty( $GLOBALS['themes'][ $this->data['parent'] ]['exists'] ) ) {
			return false;
		}
		return new WP_Theme( $this->data['parent'], $GLOBALS['themes'][ $this->data['parent'] ] );
	}
	public function errors() {
		return ! empty( $this->data['broken'] ) ? new WP_Error( 'theme_broken', 'Broken theme: style.css is missing.' ) : false;
	}
	public function display( $header ) {
		return $this->get( $header );
	}
	public function is_allowed() {
		return ! isset( $this->data['allowed'] ) || $this->data['allowed'];
	}
	public function is_block_theme() {
		return ! empty( $this->data['block'] );
	}
	public function get_theme_root() {
		return '/tmp/wp-content/themes';
	}
}

class WP_Block_Template {
	public $id = '';
	public $slug = '';
	public $theme = '';
	public $title = '';
	public $description = '';
	public $type = 'wp_template';
	public $area = '';
	public $status = 'publish';
	public $has_theme_file = false;
	public $is_custom = false;
	public $wp_id = 0;
	public $content = '';
	public function __construct( $data = array() ) {
		foreach ( (array) $data as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class WP_REST_Request {
	public $method;
	public $route;
	public $params = array();
	public function __construct( $method, $route ) {
		$this->method = $method;
		$this->route  = $route;
	}
	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}
	public function get_param( $key ) {
		return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
	}
}

class WP_REST_Response {
	public $data;
	public $error = null;
	public function __construct( $data = null ) {
		$this->data = $data;
	}
	public function is_error() {
		return null !== $this->error;
	}
	public function as_error() {
		return $this->error;
	}
	public function get_data() {
		return $this->data;
	}
}

class BT_MCP_Capabilities {
	public static function check_call( $tool ) {
		$GLOBALS['gate_calls'][] = $tool;
		if ( isset( $GLOBALS['gate_deny'][ $tool ] ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Insufficient capability for this tool.', array( 'status' => 403 ) );
		}
		if ( in_array( $tool, $GLOBALS['dangerous'], true ) && (int) $GLOBALS['user_id'] !== (int) $GLOBALS['admin_id'] ) {
			return new WP_Error( 'bt_mcp_admin_only', 'This tool is restricted to the designated admin user.', array( 'status' => 403 ) );
		}
		return true;
	}
	// Mirrors the real class: stored window wins; Smart (the default when the
	// option is missing) reads 1440 when the stored window is 0.
	public static function effective_snapshot_window() {
		$stored = (int) get_option( 'bt_mcp_snapshot_before_update', 0 );
		if ( $stored > 0 ) {
			return $stored;
		}
		$mode = get_option( 'bt_mcp_mode', '' );
		return in_array( $mode, array( 'safe', 'yolo' ), true ) ? 0 : 1440;
	}
}

/* ------------------------------------------------------------------ state */

$GLOBALS['options']        = array();
$GLOBALS['theme_mods']     = array();
$GLOBALS['caps_denied']    = array();
$GLOBALS['ids_denied']     = array();
$GLOBALS['gate_deny']      = array();
$GLOBALS['gate_calls']     = array();
$GLOBALS['user_id']        = 1;
$GLOBALS['admin_id']       = 1;
$GLOBALS['dangerous']      = array( 'wp_switch_theme', 'wp_update_theme', 'wp_install_theme', 'wp_update_custom_css', 'wp_update_template', 'wp_update_global_styles' );
$GLOBALS['active']         = 'blocksy';
$GLOBALS['themes']         = array();
$GLOBALS['css']            = array();
$GLOBALS['next_id']        = 500;
$GLOBALS['menus']          = array();
$GLOBALS['menu_items']     = array();
$GLOBALS['item_menu']      = array();
$GLOBALS['widgets']        = array();
$GLOBALS['sidebars']       = array();
$GLOBALS['registered_sidebars'] = array();
$GLOBALS['widget_types']   = array();
$GLOBALS['gs']             = array( 'id' => 0, 'settings' => array(), 'styles' => array() );
$GLOBALS['templates']      = array();
$GLOBALS['posts']          = array();
$GLOBALS['update_themes']  = null;
$GLOBALS['wporg_themes']   = array();
$GLOBALS['theme_install_calls'] = array();
$GLOBALS['theme_install_fails'] = false;
$GLOBALS['theme_install_noop']  = false;
$GLOBALS['theme_install_fail_slug'] = '';
$GLOBALS['themes_api_calls'] = array();
$GLOBALS['themes_api_second'] = array();
$GLOBALS['file_mods']      = true;
$GLOBALS['fs_method']      = 'direct';
$GLOBALS['upgrade_mode']   = 'ok';
$GLOBALS['switch_noop']    = false;
$GLOBALS['widget_support'] = true;
$GLOBALS['requirements_fail'] = array();
$GLOBALS['passes']         = 0;
$GLOBALS['fails']          = 0;
$GLOBALS['rest_calls']     = array();
$GLOBALS['private_calls']  = array();
$GLOBALS['post_types']     = array();
$GLOBALS['taxonomies']     = array();
$GLOBALS['terms']          = array();

/* ------------------------------------------------------------------ helpers */

function absint( $n ) {
	return abs( (int) $n );
}
function wp_strip_all_tags( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function sanitize_text_field( $s ) {
	$s = strip_tags( (string) $s );
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', $s ) );
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_title( $s ) {
	$s = strtolower( trim( (string) $s ) );
	$s = preg_replace( '/[^a-z0-9]+/', '-', $s );
	return trim( $s, '-' );
}
function sanitize_html_class( $s ) {
	$s = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $s );
	return $s;
}
function wp_check_invalid_utf8( $s ) {
	return 1 === preg_match( '//u', (string) $s );
}
function wp_json_encode( $v ) {
	return json_encode( $v );
}
function wp_slash( $v ) {
	if ( is_array( $v ) ) {
		return array_map( 'wp_slash', $v );
	}
	return is_string( $v ) ? addslashes( $v ) : $v;
}
function wp_unslash( $v ) {
	if ( is_array( $v ) ) {
		return array_map( 'wp_unslash', $v );
	}
	return is_string( $v ) ? stripslashes( $v ) : $v;
}
function esc_url_raw( $url, $schemes = null ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	if ( ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) && 0 !== strpos( $url, '/' ) && 0 !== strpos( $url, '#' ) ) {
		return '';
	}
	return $url;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
// Faithful to core's shape: kses expects SLASHED input (stripslashes in,
// addslashes out) and entity-encodes a bare '>'. On raw CSS that eats escape
// backslashes and slashes quotes, which is why the CSS handler never calls it.
function wp_filter_nohtml_kses( $s ) {
	return addslashes( str_replace( '>', '&gt;', strip_tags( stripslashes( (string) $s ) ) ) );
}
function validate_file( $file, $allowed = array() ) {
	$file = (string) $file;
	if ( false !== strpos( $file, '..' ) ) {
		return 1;
	}
	if ( false !== strpos( $file, ':' ) ) {
		return 2;
	}
	return 0;
}
function apply_filters( $tag, $value, ...$rest ) {
	$list = isset( $GLOBALS['bt_mcp_filters'][ $tag ] ) ? $GLOBALS['bt_mcp_filters'][ $tag ] : array();
	usort( $list, static function ( $a, $b ) { return $a[1] <=> $b[1]; } );
	foreach ( $list as $f ) {
		$args = array_slice( array_merge( array( $value ), $rest ), 0, max( 1, (int) $f[2] ) );
		$value = call_user_func_array( $f[0], $args );
	}
	return $value;
}
function add_filter( $tag, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['bt_mcp_filters'][ $tag ][] = array( $callback, $priority, $args );
	return true;
}
function remove_filter( $tag, $callback, $priority = 10 ) {
	if ( empty( $GLOBALS['bt_mcp_filters'][ $tag ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['bt_mcp_filters'][ $tag ] as $i => $f ) {
		if ( $f[0] === $callback && (int) $f[1] === (int) $priority ) {
			unset( $GLOBALS['bt_mcp_filters'][ $tag ][ $i ] );
		}
	}
	return true;
}
function add_action() {}
function remove_action() {}
function do_action() {}
function current_user_can( $cap, $id = null ) {
	if ( in_array( $cap, $GLOBALS['caps_denied'], true ) ) {
		return false;
	}
	if ( null !== $id ) {
		if ( in_array( (int) $id, $GLOBALS['ids_denied'], true ) ) {
			return false;
		}
		if ( in_array( $cap . ':' . (int) $id, $GLOBALS['caps_denied'], true ) ) {
			return false;
		}
	}
	return true;
}

/* options + theme mods */
function get_option( $name, $default = false ) {
	if ( 'sidebars_widgets' === $name ) {
		return $GLOBALS['sidebars'];
	}
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}
function update_option( $name, $value ) {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function add_option( $name, $value ) {
	return update_option( $name, $value );
}
function delete_option( $name ) {
	unset( $GLOBALS['options'][ $name ] );
	return true;
}
function get_theme_mods() {
	return $GLOBALS['theme_mods'];
}
function get_theme_mod( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['theme_mods'] ) ? $GLOBALS['theme_mods'][ $name ] : $default;
}
function set_theme_mod( $name, $value ) {
	$GLOBALS['theme_mods'][ $name ] = $value;
	return true;
}
function remove_theme_mod( $name ) {
	unset( $GLOBALS['theme_mods'][ $name ] );
}
function get_site_transient( $name ) {
	return 'update_themes' === $name ? $GLOBALS['update_themes'] : false;
}

/* themes */
function get_stylesheet() {
	return $GLOBALS['active'];
}
function get_template() {
	$theme = wp_get_theme();
	return $theme->get_template();
}
function wp_get_theme( $stylesheet = null ) {
	$slug = null === $stylesheet ? $GLOBALS['active'] : $stylesheet;
	$data = isset( $GLOBALS['themes'][ $slug ] ) ? $GLOBALS['themes'][ $slug ] : array( 'exists' => false );
	return new WP_Theme( $slug, $data );
}
function wp_get_themes( $args = array() ) {
	$out = array();
	foreach ( $GLOBALS['themes'] as $slug => $data ) {
		if ( ! empty( $data['exists'] ) ) {
			$out[ $slug ] = new WP_Theme( $slug, $data );
		}
	}
	return $out;
}
function switch_theme( $stylesheet ) {
	if ( ! $GLOBALS['switch_noop'] ) {
		$GLOBALS['active'] = $stylesheet;
		$data = isset( $GLOBALS['themes'][ $stylesheet ] ) ? $GLOBALS['themes'][ $stylesheet ] : array();
		$tpl  = isset( $data['template'] ) && '' !== $data['template'] ? $data['template'] : $stylesheet;
		update_option( 'stylesheet', $stylesheet );
		update_option( 'template', $tpl );
	}
}
function wp_clean_themes_cache() {}
function delete_theme( $stylesheet, $redirect = '' ) {
	unset( $GLOBALS['themes'][ $stylesheet ] );
	return true;
}
function get_theme_root( $stylesheet = null ) {
	return '/tmp/wp-content/themes';
}
function themes_api( $action, $args = array() ) {
	$args   = (array) $args;
	$slug   = isset( $args['slug'] ) ? (string) $args['slug'] : '';
	$fields = isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : array();
	$pinned = apply_filters( 'themes_api', false, $action, (object) $args );
	if ( $pinned ) {
		if ( '' !== $slug ) {
			$GLOBALS['themes_api_calls'][] = $slug;
		}
		return (object) $pinned;
	}
	if ( '' !== $slug ) {
		$GLOBALS['themes_api_calls'][] = $slug;
	}
	if ( ! isset( $GLOBALS['wporg_themes'][ $slug ] ) ) {
		return new WP_Error( 'themes_api_failed', 'Theme not found.' );
	}
	$seen = 0;
	foreach ( $GLOBALS['themes_api_calls'] as $called ) {
		$seen += ( $called === $slug ) ? 1 : 0;
	}
	if ( $seen > 1 && isset( $GLOBALS['themes_api_second'][ $slug ] ) ) {
		return (object) $GLOBALS['themes_api_second'][ $slug ];
	}
	$data = $GLOBALS['wporg_themes'][ $slug ];
	$out  = array();
	foreach ( array( 'name', 'slug', 'version', 'download_link' ) as $key ) {
		if ( array_key_exists( $key, $data ) ) {
			$out[ $key ] = $data[ $key ];
		}
	}
	foreach ( array( 'active_installs', 'last_updated', 'template', 'parent', 'requires', 'requires_php' ) as $key ) {
		if ( ! empty( $fields[ $key ] ) && array_key_exists( $key, $data ) ) {
			$out[ $key ] = $data[ $key ];
		}
	}
	return (object) $out;
}
function validate_theme_requirements( $stylesheet ) {
	if ( in_array( $stylesheet, $GLOBALS['requirements_fail'], true ) ) {
		return new WP_Error( 'theme_requirements', 'Theme requires PHP 9.9, this site has 8.3.' );
	}
	return true;
}
function wp_is_file_mod_allowed( $context ) {
	return (bool) $GLOBALS['file_mods'];
}
function get_filesystem_method( $args = array(), $context = '', $allow = false ) {
	return $GLOBALS['fs_method'];
}

class WP_Upgrader_Skin {
	public function __construct( $args = array() ) {}
	public function feedback( $data, ...$args ) {}
	public function header() {}
	public function footer() {}
	public function error( $errors ) {}
}

class WP_Ajax_Upgrader_Skin extends WP_Upgrader_Skin {
	public $upgrade_messages = array();
	public $errors = false;
	public function feedback( $data, ...$args ) {
		if ( is_string( $data ) ) {
			$this->upgrade_messages[] = $data;
		} elseif ( is_array( $data ) && isset( $data['message'] ) ) {
			$this->upgrade_messages[] = $data['message'];
		}
	}
	public function error( $errors ) {
		if ( is_wp_error( $errors ) ) {
			$this->errors = $errors;
		}
	}
	public function get_upgrade_messages() {
		return $this->upgrade_messages;
	}
	public function get_errors() {
		return $this->errors;
	}
}

class Theme_Upgrader {
	public $skin;
	public function __construct( $skin ) {
		$this->skin = $skin;
	}
	public function install( $package, $args = array() ) {
		$GLOBALS['theme_install_calls'][] = $package;
		$file = basename( (string) $package );
		$slug = preg_replace( '/\.zip$/', '', $file );
		$slug = preg_replace( '/\.[0-9]+(\.[0-9]+)*$/', '', (string) $slug );
		if ( ! empty( $GLOBALS['theme_install_fails'] ) || ( ! empty( $GLOBALS['theme_install_fail_slug'] ) && $GLOBALS['theme_install_fail_slug'] === $slug ) ) {
			return new WP_Error( 'download_failed', 'Download failed from https://downloads.wordpress.org/theme/x.zip?key=SECRET' );
		}
		if ( ! empty( $GLOBALS['theme_install_noop'] ) ) {
			return true;
		}
		$info = isset( $GLOBALS['wporg_themes'][ $slug ] ) ? $GLOBALS['wporg_themes'][ $slug ] : array();
		$tpl  = isset( $info['template'] ) ? (string) $info['template'] : $slug;
		$GLOBALS['themes'][ $slug ] = array(
			'exists'      => true,
			'name'        => isset( $info['name'] ) ? $info['name'] : 'Installed ' . $slug,
			'version'     => isset( $info['version'] ) ? $info['version'] : '1.0',
			'template'    => $tpl,
			'parent'      => ( '' !== $tpl && $tpl !== $slug ) ? $tpl : '',
			'author'      => '',
			'description' => '',
		);
		if ( '' !== $tpl && $tpl !== $slug && empty( $GLOBALS['themes'][ $tpl ]['exists'] ) ) {
			// Core fetches the parent after placing the child, through themes_api.
			$p = themes_api(
				'theme_information',
				array(
					'slug'   => $tpl,
					'fields' => array( 'sections' => false, 'tags' => false ),
				)
			);
			if ( is_wp_error( $p ) || empty( $p->download_link ) ) {
				$this->skin->error( new WP_Error( 'parent_theme_not_found', 'The parent theme could not be found: ' . $tpl ) );
				return true;
			}
			$GLOBALS['theme_install_calls'][] = $p->download_link;
			if ( ! empty( $GLOBALS['theme_install_fail_slug'] ) && $GLOBALS['theme_install_fail_slug'] === $tpl ) {
				$this->skin->error( new WP_Error( 'download_failed', 'Download failed from https://downloads.wordpress.org/theme/x.zip?key=SECRET' ) );
				return true;
			}
			$GLOBALS['themes'][ $tpl ] = array(
				'exists'      => true,
				'name'        => isset( $p->name ) ? $p->name : $tpl,
				'version'     => isset( $p->version ) ? $p->version : '',
				'template'    => $tpl,
				'author'      => '',
				'description' => '',
			);
		}
		return true;
	}
	public function bulk_upgrade( $themes ) {
		$slug = $themes[0];
		if ( 'wp_error' === $GLOBALS['upgrade_mode'] ) {
			return new WP_Error( 'download_failed', 'Download failed.' );
		}
		if ( 'false' === $GLOBALS['upgrade_mode'] ) {
			$this->skin->error( new WP_Error( 'upgrade_failed', 'Could not copy files.' ) );
			return array( $slug => false );
		}
		if ( ! empty( $GLOBALS['themes'][ $slug ]['new_version'] ) ) {
			$GLOBALS['themes'][ $slug ]['version'] = $GLOBALS['themes'][ $slug ]['new_version'];
		}
		$this->skin->feedback( 'Downloading update from https://downloads.wordpress.org/theme/' . $slug . '.zip?license_key=SECRET' );
		$this->skin->feedback( 'Unpacking the update.' );
		// Real WP_Upgrader::run() result shape on success (not true).
		return array( $slug => array( 'source' => '/tmp/x/', 'destination' => '/wp-content/themes/' . $slug . '/', 'destination_name' => $slug, 'clear_destination' => true ) );
	}
}

/* custom css */
function wp_get_custom_css_post( $stylesheet = '' ) {
	if ( ! isset( $GLOBALS['css'][ $stylesheet ] ) ) {
		return null;
	}
	return new WP_Post(
		array(
			'ID'           => $GLOBALS['css'][ $stylesheet ]['post_id'],
			'post_type'    => 'custom_css',
			'post_content' => $GLOBALS['css'][ $stylesheet ]['content'],
			'post_name'    => $stylesheet,
		)
	);
}
function wp_get_custom_css( $stylesheet = '' ) {
	$css = isset( $GLOBALS['css'][ $stylesheet ] ) ? $GLOBALS['css'][ $stylesheet ]['content'] : '';
	// Models a 'wp_get_custom_css' filter (another plugin adding output CSS).
	return $css . ( isset( $GLOBALS['css_filter_suffix'] ) ? $GLOBALS['css_filter_suffix'] : '' );
}
function wp_update_custom_css_post( $css, $args = array() ) {
	$stylesheet = isset( $args['stylesheet'] ) ? $args['stylesheet'] : $GLOBALS['active'];
	if ( ! isset( $GLOBALS['css'][ $stylesheet ] ) ) {
		$GLOBALS['css'][ $stylesheet ] = array(
			'post_id' => ++$GLOBALS['next_id'],
			'content' => '',
		);
	}
	$GLOBALS['css'][ $stylesheet ]['content'] = $css;
	return wp_get_custom_css_post( $stylesheet );
}
function wp_get_latest_revision_id_and_total_count( $post_id ) {
	return array(
		'latest_id' => 9001,
		'total_count' => 1,
	);
}

/* posts */
function get_post( $id ) {
	$id = (int) $id;
	// Core hands back a fresh object; a reference would make "before" snapshots
	// change with the write and hide partial-update bugs.
	return isset( $GLOBALS['posts'][ $id ] ) ? clone $GLOBALS['posts'][ $id ] : null;
}
function get_the_title( $id ) {
	$post = get_post( $id );
	return $post ? $post->post_title : '';
}
function wp_update_post( $postarr, $wp_error = false ) {
	$id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
	}
	$post = $GLOBALS['posts'][ $id ];
	foreach ( $postarr as $key => $value ) {
		if ( 'ID' === $key ) {
			continue;
		}
		$field = 'post_' . preg_replace( '/^post_/', '', $key );
		if ( property_exists( $post, $field ) ) {
			$post->$field = $value;
		}
	}
	return $id;
}
function wp_insert_post( $postarr, $wp_error = false ) {
	$id                = ++$GLOBALS['next_id'];
	$postarr['ID']     = $id;
	$GLOBALS['posts'][ $id ] = new WP_Post( $postarr );
	return $id;
}
function wp_delete_post( $id, $force = false ) {
	unset( $GLOBALS['posts'][ $id ], $GLOBALS['menu_items'][ $id ], $GLOBALS['item_menu'][ $id ] );
	return true;
}
function get_posts( $args = array() ) {
	$out = array();
	foreach ( $GLOBALS['posts'] as $post ) {
		if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
			continue;
		}
		if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) {
			continue;
		}
		$out[] = ( isset( $args['fields'] ) && 'ids' === $args['fields'] ) ? $post->ID : $post;
	}
	return $out;
}
function get_post_type_object( $type ) {
	return isset( $GLOBALS['post_types'][ $type ] ) ? (object) $GLOBALS['post_types'][ $type ] : null;
}
function taxonomy_exists( $taxonomy ) {
	return isset( $GLOBALS['taxonomies'][ $taxonomy ] );
}
function get_taxonomy( $taxonomy ) {
	return isset( $GLOBALS['taxonomies'][ $taxonomy ] ) ? (object) $GLOBALS['taxonomies'][ $taxonomy ] : false;
}
function get_term( $term, $taxonomy = '' ) {
	$key = $taxonomy . ':' . (int) $term;
	if ( isset( $GLOBALS['terms'][ $key ] ) ) {
		$term = $GLOBALS['terms'][ $key ];
		return (object) $term;
	}
	return null;
}
function get_term_by( $field, $value, $taxonomy ) {
	foreach ( $GLOBALS['terms'] as $key => $term ) {
		if ( $taxonomy . ':' . (int) $term['term_id'] !== $key ) {
			continue;
		}
		if ( 'slug' === $field && $term['slug'] === $value ) {
			return (object) $term;
		}
		if ( 'name' === $field && $term['name'] === $value ) {
			return (object) $term;
		}
	}
	return false;
}

/* block templates */
function wp_is_block_theme() {
	return ! empty( $GLOBALS['themes'][ $GLOBALS['active'] ]['block'] );
}
function get_block_template( $id, $type = 'wp_template' ) {
	return isset( $GLOBALS['templates'][ $type ][ $id ] ) ? $GLOBALS['templates'][ $type ][ $id ] : null;
}
function get_block_templates( $query = array(), $type = 'wp_template' ) {
	return isset( $GLOBALS['templates'][ $type ] ) ? array_values( $GLOBALS['templates'][ $type ] ) : array();
}

/* nav menus */
function wp_get_nav_menu_object( $menu ) {
	if ( is_object( $menu ) ) {
		return $menu;
	}
	return isset( $GLOBALS['menus'][ (int) $menu ] ) ? (object) $GLOBALS['menus'][ (int) $menu ] : false;
}
function wp_get_nav_menus() {
	$out = array();
	foreach ( $GLOBALS['menus'] as $menu ) {
		$out[] = (object) $menu;
	}
	return $out;
}
function wp_create_nav_menu( $name ) {
	foreach ( $GLOBALS['menus'] as $menu ) {
		if ( $menu['name'] === $name ) {
			return new WP_Error( 'menu_exists', 'The menu name ' . $name . ' conflicts with another menu name.' );
		}
	}
	$id                              = ++$GLOBALS['next_id'];
	$GLOBALS['menus'][ $id ]         = array(
		'term_id'     => $id,
		'name'        => $name,
		'slug'        => sanitize_title( $name ),
		'description' => '',
		'count'       => 0,
	);
	$GLOBALS['terms'][ 'nav_menu:' . $id ] = array(
		'term_id' => $id,
		'name'    => $name,
		'slug'    => sanitize_title( $name ),
	);
	return $id;
}
function wp_update_nav_menu_object( $menu_id, $args = array() ) {
	$menu_id = (int) $menu_id;
	if ( ! isset( $GLOBALS['menus'][ $menu_id ] ) ) {
		return new WP_Error( 'invalid_menu_id', 'Invalid menu ID.' );
	}
	if ( isset( $args['menu-name'] ) ) {
		foreach ( $GLOBALS['menus'] as $id => $menu ) {
			if ( $id !== $menu_id && $menu['name'] === $args['menu-name'] ) {
				return new WP_Error( 'menu_exists', 'The menu name ' . $args['menu-name'] . ' conflicts with another menu name.' );
			}
		}
		$GLOBALS['menus'][ $menu_id ]['name'] = $args['menu-name'];
		$GLOBALS['terms'][ 'nav_menu:' . $menu_id ]['name'] = $args['menu-name'];
	}
	if ( isset( $args['description'] ) ) {
		$GLOBALS['menus'][ $menu_id ]['description'] = $args['description'];
	}
	if ( isset( $args['slug'] ) ) {
		$GLOBALS['menus'][ $menu_id ]['slug'] = $args['slug'];
		$GLOBALS['terms'][ 'nav_menu:' . $menu_id ]['slug'] = $args['slug'];
	}
	return $menu_id;
}
function wp_delete_nav_menu( $menu_id ) {
	$menu_id = (int) $menu_id;
	if ( ! isset( $GLOBALS['menus'][ $menu_id ] ) ) {
		return new WP_Error( 'invalid_menu_id', 'Invalid menu ID.' );
	}
	foreach ( $GLOBALS['menu_items'] as $item_id => $item ) {
		if ( (int) $item['menu_id'] === $menu_id ) {
			unset( $GLOBALS['menu_items'][ $item_id ], $GLOBALS['posts'][ $item_id ], $GLOBALS['item_menu'][ $item_id ] );
		}
	}
	unset( $GLOBALS['menus'][ $menu_id ], $GLOBALS['terms'][ 'nav_menu:' . $menu_id ] );
	return true;
}
function get_nav_menu_locations() {
	return isset( $GLOBALS['options']['nav_menu_locations'] ) ? $GLOBALS['options']['nav_menu_locations'] : array();
}
function get_registered_nav_menus() {
	return array( 'menu-1' => 'Primary', 'menu-2' => 'Footer' );
}
function wp_get_nav_menu_items( $menu, $args = array() ) {
	$menu = wp_get_nav_menu_object( $menu );
	if ( ! $menu ) {
		return false;
	}
	$out = array();
	foreach ( $GLOBALS['menu_items'] as $item_id => $item ) {
		if ( (int) $item['menu_id'] !== (int) $menu->term_id ) {
			continue;
		}
		$out[] = (object) array(
			'ID'               => $item_id,
			'db_id'            => $item_id,
			'object_id'        => $item['object_id'],
			'object'           => $item['object'],
			'type'             => $item['type'],
			'menu_item_parent' => (int) $item['parent'],
			'menu_order'       => (int) $item['position'],
			'title'            => $item['title'],
			'url'              => $item['url'],
			'target'           => $item['target'],
			'attr_title'       => $item['attr_title'],
			'description'      => $item['description'],
			'classes'          => $item['classes'],
			'xfn'              => $item['xfn'],
			'status'           => $item['status'],
		);
	}
	usort(
		$out,
		static function ( $a, $b ) {
			return $a->menu_order <=> $b->menu_order;
		}
	);
	return $out;
}
function wp_update_nav_menu_item( $menu_id, $item_id, $data = array() ) {
	$menu_id = (int) $menu_id;
	if ( ! isset( $GLOBALS['menus'][ $menu_id ] ) ) {
		return new WP_Error( 'invalid_menu_id', 'Invalid menu ID.' );
	}
	$item_id = (int) $item_id;

	// Core parses the data over a set of EMPTY defaults: this is what makes a
	// partial array a destructive rewrite, and the harness needs to reproduce it.
	$data = array_merge(
		array(
			'menu-item-object-id'   => 0,
			'menu-item-object'      => '',
			'menu-item-parent-id'   => 0,
			'menu-item-position'    => 0,
			'menu-item-type'        => 'custom',
			'menu-item-title'       => '',
			'menu-item-url'         => '',
			'menu-item-description' => '',
			'menu-item-attr-title'  => '',
			'menu-item-target'      => '',
			'menu-item-classes'     => '',
			'menu-item-xfn'         => '',
			'menu-item-status'      => '',
		),
		(array) $data
	);

	$created = false;
	if ( $item_id <= 0 ) {
		$item_id = ++$GLOBALS['next_id'];
		$created = true;
	} elseif ( ! isset( $GLOBALS['menu_items'][ $item_id ] ) ) {
		return new WP_Error( 'invalid_menu_item', 'Invalid menu item ID.' );
	}

	$position = (int) $data['menu-item-position'];
	if ( $created || $position <= 0 ) {
		$max = 0;
		foreach ( $GLOBALS['menu_items'] as $id => $item ) {
			if ( (int) $item['menu_id'] === $menu_id && $id !== $item_id ) {
				$max = max( $max, (int) $item['position'] );
			}
		}
		$position = $max + 1;
	}

	$GLOBALS['menu_items'][ $item_id ] = array(
		'menu_id'    => $menu_id,
		'object_id'  => (int) $data['menu-item-object-id'],
		'object'     => (string) $data['menu-item-object'],
		'type'       => (string) $data['menu-item-type'],
		'title'      => (string) $data['menu-item-title'],
		'url'        => (string) $data['menu-item-url'],
		'parent'     => (int) $data['menu-item-parent-id'],
		'position'   => $position,
		'target'     => (string) $data['menu-item-target'],
		'classes'    => is_array( $data['menu-item-classes'] ) ? $data['menu-item-classes'] : array_values( array_filter( explode( ' ', (string) $data['menu-item-classes'] ) ) ),
		'xfn'        => (string) $data['menu-item-xfn'],
		'attr_title' => (string) $data['menu-item-attr-title'],
		'description' => (string) $data['menu-item-description'],
		'status'     => '' !== (string) $data['menu-item-status'] ? (string) $data['menu-item-status'] : 'publish',
	);
	$GLOBALS['posts'][ $item_id ]  = new WP_Post(
		array(
			'ID'          => $item_id,
			'post_type'   => 'nav_menu_item',
			'post_title'  => (string) $data['menu-item-title'],
			'post_status' => $GLOBALS['menu_items'][ $item_id ]['status'],
			'post_parent' => (int) $data['menu-item-parent-id'],
			'menu_order'  => $position,
		)
	);
	$GLOBALS['item_menu'][ $item_id ] = $menu_id;

	// Menu counts in the stub term objects.
	$count = 0;
	foreach ( $GLOBALS['menu_items'] as $item ) {
		if ( (int) $item['menu_id'] === $menu_id ) {
			$count++;
		}
	}
	$GLOBALS['menus'][ $menu_id ]['count'] = $count;

	return $item_id;
}
function wp_get_post_terms( $post_id, $taxonomy, $args = array() ) {
	if ( ! isset( $GLOBALS['item_menu'][ (int) $post_id ] ) ) {
		return array();
	}
	return array( (int) $GLOBALS['item_menu'][ (int) $post_id ] );
}
function wp_set_object_terms( $object_id, $terms, $taxonomy, $append = false ) {
	$terms = is_array( $terms ) ? $terms : array( $terms );
	$GLOBALS['item_menu'][ (int) $object_id ] = (int) $terms[0];
	$GLOBALS['menu_items'][ (int) $object_id ]['menu_id'] = (int) $terms[0];
	return array_map( 'intval', $terms );
}

/* widgets + sidebars */
function current_theme_supports( $feature ) {
	return 'widgets' === $feature ? (bool) $GLOBALS['widget_support'] : false;
}
function wp_get_sidebars_widgets() {
	$GLOBALS['private_calls'][] = __FUNCTION__;
	return $GLOBALS['sidebars'];
}
function wp_set_sidebars_widgets( $sidebars ) {
	$GLOBALS['sidebars'] = $sidebars;
}

/* the scripted REST layer */
function rest_do_request( $request ) {
	$GLOBALS['rest_calls'][] = $request->method . ' ' . $request->route;
	$response = new WP_REST_Response();

	if ( preg_match( '#^/wp/v2/widgets/(.+)$#', $request->route, $m ) ) {
		$id = urldecode( $m[1] );
		if ( 'DELETE' === $request->method ) {
			if ( ! isset( $GLOBALS['widgets'][ $id ] ) ) {
				$response->error = new WP_Error( 'rest_post_invalid_id', 'Invalid widget ID.' );
				return $response;
			}
			$sidebar = $GLOBALS['widgets'][ $id ]['sidebar'];
			unset( $GLOBALS['widgets'][ $id ] );
			if ( isset( $GLOBALS['sidebars'][ $sidebar ] ) ) {
				$GLOBALS['sidebars'][ $sidebar ] = array_values( array_diff( $GLOBALS['sidebars'][ $sidebar ], array( $id ) ) );
			}
			$response->data = array(
				'id'      => $id,
				'deleted' => true,
			);
			return $response;
		}
		if ( ! isset( $GLOBALS['widgets'][ $id ] ) ) {
			$response->error = new WP_Error( 'rest_post_invalid_id', 'Invalid widget ID.' );
			return $response;
		}
		$widget = $GLOBALS['widgets'][ $id ];
		if ( 'PUT' === $request->method ) {
			$instance = $request->get_param( 'instance' );
			if ( is_array( $instance ) && array_key_exists( 'raw', $instance ) ) {
				$GLOBALS['widgets'][ $id ]['instance']['raw'] = (array) $instance['raw'];
			}
			$sidebar = $request->get_param( 'sidebar' );
			if ( is_string( $sidebar ) && '' !== $sidebar ) {
				if ( ! isset( $GLOBALS['sidebars'][ $sidebar ] ) ) {
					$response->error = new WP_Error( 'rest_invalid_param', 'Invalid sidebar.' );
					return $response;
				}
				$old = $GLOBALS['widgets'][ $id ]['sidebar'];
				$GLOBALS['sidebars'][ $old ] = array_values( array_diff( $GLOBALS['sidebars'][ $old ], array( $id ) ) );
				$GLOBALS['sidebars'][ $sidebar ][] = $id;
				$GLOBALS['widgets'][ $id ]['sidebar'] = $sidebar;
			}
		}
		$response->data = $GLOBALS['widgets'][ $id ];
		return $response;
	}

	if ( '/wp/v2/widgets' === $request->route ) {
		if ( 'POST' === $request->method ) {
			$id_base = (string) $request->get_param( 'id_base' );
			$sidebar = (string) $request->get_param( 'sidebar' );
			if ( ! isset( $GLOBALS['widget_types'][ $id_base ] ) ) {
				$response->error = new WP_Error( 'rest_invalid_param', 'Invalid widget type.' );
				return $response;
			}
			if ( empty( $GLOBALS['widget_types'][ $id_base ]['rest'] ) ) {
				$response->error = new WP_Error( 'rest_invalid_param', 'Widget type is not available over REST.' );
				return $response;
			}
			if ( ! isset( $GLOBALS['sidebars'][ $sidebar ] ) || 'wp_inactive_widgets' === $sidebar ) {
				$response->error = new WP_Error( 'rest_invalid_param', 'Invalid sidebar.' );
				return $response;
			}
			$number = 1;
			foreach ( array_keys( $GLOBALS['widgets'] ) as $existing ) {
				if ( 0 === strpos( $existing, $id_base . '-' ) ) {
					$number = max( $number, (int) substr( $existing, strlen( $id_base ) + 1 ) + 1 );
				}
			}
			$id       = $id_base . '-' . $number;
			$instance = $request->get_param( 'instance' );
			$raw      = is_array( $instance ) && array_key_exists( 'raw', $instance ) ? (array) $instance['raw'] : array();
			// Core filters block/widget HTML with wp_kses_post for users without
			// unfiltered_html; the stub records that it ran.
			if ( isset( $raw['content'] ) ) {
				$raw['content'] = strip_tags( (string) $raw['content'], '<p><a><strong><em>' );
			}
			$GLOBALS['widgets'][ $id ] = array(
				'id'       => $id,
				'id_base'  => $id_base,
				'sidebar'  => $sidebar,
				'instance' => array( 'raw' => $raw ),
				'rendered' => '<div class="widget">' . ( isset( $raw['title'] ) ? $raw['title'] : '' ) . '</div>',
			);
			$GLOBALS['sidebars'][ $sidebar ][] = $id;
			$response->data = $GLOBALS['widgets'][ $id ];
			return $response;
		}
		$sidebar = $request->get_param( 'sidebar' );
		$out     = array();
		foreach ( $GLOBALS['widgets'] as $widget ) {
			if ( is_string( $sidebar ) && '' !== $sidebar && $widget['sidebar'] !== $sidebar ) {
				continue;
			}
			$out[] = $widget;
		}
		$response->data = $out;
		return $response;
	}

	if ( preg_match( '#^/wp/v2/sidebars/(.+)$#', $request->route, $m ) ) {
		$sidebar = urldecode( $m[1] );
		if ( ! isset( $GLOBALS['sidebars'][ $sidebar ] ) ) {
			$response->error = new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.' );
			return $response;
		}
		if ( 'PUT' === $request->method ) {
			$widgets = $request->get_param( 'widgets' );
			if ( ! is_array( $widgets ) ) {
				$response->error = new WP_Error( 'rest_invalid_param', 'widgets must be an array.' );
				return $response;
			}
			$GLOBALS['sidebars'][ $sidebar ] = array_values( $widgets );
			foreach ( $widgets as $widget_id ) {
				if ( isset( $GLOBALS['widgets'][ $widget_id ] ) ) {
					$GLOBALS['widgets'][ $widget_id ]['sidebar'] = $sidebar;
				}
			}
		}
		$response->data = array(
			'id'      => $sidebar,
			'widgets' => $GLOBALS['sidebars'][ $sidebar ],
		);
		return $response;
	}

	if ( preg_match( '#^/wp/v2/global-styles/themes/(.+)$#', $request->route, $m ) ) {
		if ( ! wp_is_block_theme() ) {
			$response->error = new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.' );
			return $response;
		}
		$response->data = array(
			'id'       => (int) $GLOBALS['gs']['id'],
			'settings' => $GLOBALS['gs']['settings'],
			'styles'   => $GLOBALS['gs']['styles'],
		);
		return $response;
	}

	if ( preg_match( '#^/wp/v2/global-styles/(\d+)$#', $request->route, $m ) ) {
		$id = (int) $m[1];
		if ( $id !== (int) $GLOBALS['gs']['id'] ) {
			$response->error = new WP_Error( 'rest_post_invalid_id', 'Invalid global styles ID.' );
			return $response;
		}
		if ( 'POST' === $request->method ) {
			$styles   = $request->get_param( 'styles' );
			$settings = $request->get_param( 'settings' );
			if ( is_array( $styles ) || is_object( $styles ) ) {
				$GLOBALS['gs']['styles'] = (array) $styles;
			}
			if ( is_array( $settings ) || is_object( $settings ) ) {
				$GLOBALS['gs']['settings'] = (array) $settings;
			}
			if ( isset( $GLOBALS['gs']['styles']['css'] ) && false !== strpos( (string) $GLOBALS['gs']['styles']['css'], '<' ) ) {
				$response->error = new WP_Error( 'rest_invalid_param', 'styles.css must be plain CSS.' );
				return $response;
			}
		}
		$response->data = array(
			'id'       => $id,
			'title'    => array( 'raw' => 'Custom Styles' ),
			'settings' => $GLOBALS['gs']['settings'],
			'styles'   => $GLOBALS['gs']['styles'],
		);
		return $response;
	}

	$response->error = new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.' );
	return $response;
}
