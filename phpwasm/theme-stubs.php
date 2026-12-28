<?php
/**
 * Shared WordPress theme stubs for the wasm harnesses.
 *
 * Loaded after each harness's base stubs so appearance, b9 and smart run the
 * same WP_Theme, theme directory lookup and Theme_Upgrader surface.
 */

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

function get_stylesheet() {
	if ( isset( $GLOBALS['active'] ) ) {
		return (string) $GLOBALS['active'];
	}
	return (string) get_option( 'stylesheet' );
}
function get_template() {
	$slug = get_stylesheet();
	if ( isset( $GLOBALS['themes'][ $slug ]['template'] ) && '' !== $GLOBALS['themes'][ $slug ]['template'] ) {
		return (string) $GLOBALS['themes'][ $slug ]['template'];
	}
	return $slug;
}
function wp_get_theme( $stylesheet = null ) {
	$slug = null === $stylesheet ? get_stylesheet() : (string) $stylesheet;
	$data = isset( $GLOBALS['themes'][ $slug ] ) ? $GLOBALS['themes'][ $slug ] : array( 'exists' => false );
	return new WP_Theme( $slug, $data );
}
function wp_get_themes( $args = array() ) {
	$out = array();
	foreach ( $GLOBALS['themes'] as $slug => $data ) {
		$out[ $slug ] = new WP_Theme( $slug, $data );
	}
	return $out;
}
function get_theme_root( $stylesheet = null ) {
	return ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '/tmp/wp' ) . '/wp-content/themes';
}
function switch_theme( $stylesheet ) {
	if ( ! empty( $GLOBALS['switch_noop'] ) ) {
		return;
	}
	$data = isset( $GLOBALS['themes'][ $stylesheet ] ) ? $GLOBALS['themes'][ $stylesheet ] : array();
	$tpl  = isset( $data['template'] ) && '' !== $data['template'] ? $data['template'] : $stylesheet;
	if ( isset( $GLOBALS['active'] ) ) {
		$GLOBALS['active'] = $stylesheet;
	}
	update_option( 'stylesheet', $stylesheet );
	update_option( 'template', $tpl );
}
function wp_clean_themes_cache() {}
function delete_theme( $stylesheet, $redirect = '' ) {
	if ( ! empty( $GLOBALS['theme_delete_fails'] ) ) {
		return new WP_Error( 'could_not_remove_theme', 'Could not remove the theme.' );
	}
	unset( $GLOBALS['themes'][ $stylesheet ] );
	return true;
}
function validate_theme_requirements( $stylesheet ) {
	if ( isset( $GLOBALS['requirements_fail'] ) && in_array( $stylesheet, (array) $GLOBALS['requirements_fail'], true ) ) {
		return new WP_Error( 'theme_requirements', 'Theme requires PHP 9.9, this site has 8.3.' );
	}
	return true;
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' ) . '/';
	}
}
if ( ! function_exists( 'get_file_data' ) ) {
	function get_file_data( $file, $headers ) {
		$data = isset( $GLOBALS['theme_source_headers'][ $file ] ) ? $GLOBALS['theme_source_headers'][ $file ] : array();
		$out  = array();
		foreach ( $headers as $key => $header ) {
			$out[ $key ] = isset( $data[ $key ] ) ? (string) $data[ $key ] : '';
		}
		return $out;
	}
}
function themes_api( $action, $args = array() ) {
	$args   = (array) $args;
	$slug   = isset( $args['slug'] ) ? (string) $args['slug'] : '';
	$fields = isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : array();
	if ( '' !== $slug ) {
		$GLOBALS['themes_api_calls'][] = $slug;
	}
	$pinned = apply_filters( 'themes_api', false, $action, (object) $args );
	if ( $pinned ) {
		return apply_filters( 'themes_api_result', $pinned, $action, (object) $args );
	}
	if ( ! isset( $GLOBALS['wporg_themes'][ $slug ] ) ) {
		return apply_filters( 'themes_api_result', new WP_Error( 'themes_api_failed', 'Theme not found.' ), $action, (object) $args );
	}
	$seen = 0;
	foreach ( $GLOBALS['themes_api_calls'] as $called ) {
		$seen += ( $called === $slug ) ? 1 : 0;
	}
	if ( $seen > 1 && isset( $GLOBALS['themes_api_second'][ $slug ] ) ) {
		return apply_filters( 'themes_api_result', (object) $GLOBALS['themes_api_second'][ $slug ], $action, (object) $args );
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
	return apply_filters( 'themes_api_result', (object) $out, $action, (object) $args );
}

class Theme_Upgrader {
	public $skin;
	public function __construct( $skin = null ) {
		$this->skin = $skin;
	}
	private function say( $message ) {
		if ( is_object( $this->skin ) && method_exists( $this->skin, 'feedback' ) ) {
			$this->skin->feedback( $message );
		} elseif ( is_object( $this->skin ) && method_exists( $this->skin, 'push' ) ) {
			$this->skin->push( $message );
		}
	}
	private function report_error( $error ) {
		if ( is_object( $this->skin ) && method_exists( $this->skin, 'error' ) ) {
			$this->skin->error( $error );
		} elseif ( is_object( $this->skin ) && method_exists( $this->skin, 'set_errors' ) ) {
			$this->skin->set_errors( $error );
		}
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
		$tpl  = isset( $GLOBALS['theme_archive_template'][ $slug ] ) ? (string) $GLOBALS['theme_archive_template'][ $slug ] : ( isset( $info['template'] ) ? (string) $info['template'] : $slug );
		$source = '/tmp/theme-source-' . $slug;
		$GLOBALS['theme_source_headers'][ $source . '/style.css' ] = array( 'Template' => $tpl === $slug ? '' : $tpl );
		$checked = apply_filters( 'upgrader_source_selection', $source, '/tmp/remote', $this, array( 'type' => 'theme', 'action' => 'install' ) );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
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
				$this->report_error( new WP_Error( 'parent_theme_not_found', 'The parent theme could not be found: ' . $tpl ) );
				return true;
			}
			$GLOBALS['theme_install_calls'][] = $p->download_link;
			if ( ! empty( $GLOBALS['theme_install_fail_slug'] ) && $GLOBALS['theme_install_fail_slug'] === $tpl ) {
				$this->report_error( new WP_Error( 'download_failed', 'Download failed from https://downloads.wordpress.org/theme/x.zip?key=SECRET' ) );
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
			$this->report_error( new WP_Error( 'upgrade_failed', 'Could not copy files.' ) );
			return array( $slug => false );
		}
		if ( ! empty( $GLOBALS['themes'][ $slug ]['new_version'] ) ) {
			$GLOBALS['themes'][ $slug ]['version'] = $GLOBALS['themes'][ $slug ]['new_version'];
		}
		if ( isset( $GLOBALS['upgrade_writer'] ) && is_callable( $GLOBALS['upgrade_writer'] ) ) {
			call_user_func( $GLOBALS['upgrade_writer'], 'theme', $slug, array() );
		}
		$this->say( 'Downloading update from https://downloads.wordpress.org/theme/' . $slug . '.zip?license_key=SECRET' );
		$this->say( 'Unpacking the update.' );
		// Real WP_Upgrader::run() result shape on success (not true).
		return array( $slug => array( 'source' => '/tmp/x/', 'destination' => '/wp-content/themes/' . $slug . '/', 'destination_name' => $slug, 'clear_destination' => true ) );
	}
}
