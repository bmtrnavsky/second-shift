<?php
/**
 * WordPress stubs for the B9 handlers (users, plugins, site settings, permalinks,
 * REST) run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough core surface to execute the real handler
 * code, plus models of the behaviours these tools depend on — a users table with
 * roles, capabilities and user meta; an options table; a plugins directory with
 * an update transient and an upgrader that rewrites the version; a rewrite
 * object; and a wpdb shim that answers a prepared LIKE scan over the options
 * table the way MySQL would.
 *
 * The dispatch tests use the REAL BT_MCP_Capabilities, BT_MCP_Audit and
 * BT_MCP_Registry classes and the REAL catalog, with the registry's single
 * lazy-load require_once stripped (all handler sources are concatenated into the
 * same file), so gate 1, the dangerous pin and the audit row are the shipped
 * code paths.
 */

define( 'ABSPATH', '/tmp/wp/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'BT_MCP_VERSION', '0.1.0' );
define( 'BT_MCP_DIR', WP_PLUGIN_DIR . '/bt-mcp/' );
define( 'BT_MCP_FILE', WP_PLUGIN_DIR . '/bt-mcp/bt-mcp.php' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );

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
	public function add_data( $data ) {
		$this->data = $data;
	}
	public function has_errors() {
		// Core: true when any error code is set (abilities validate_input/output).
		return '' !== (string) $this->code;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function apply_filters( $tag, $value, ...$rest ) {
	// Smart runner: a test can install one filter callback per tag.
	if ( isset( $GLOBALS['filters'][ $tag ] ) && is_callable( $GLOBALS['filters'][ $tag ] ) ) {
		return call_user_func( $GLOBALS['filters'][ $tag ], $value, ...$rest );
	}
	// Card 2 runner: a real callback stack (multiple priorities, removal).
	if ( ! empty( $GLOBALS['stub_filter_hooks'] ) && function_exists( 'bt_mcp_stub_apply_filters' ) ) {
		return bt_mcp_stub_apply_filters( $tag, $value, $rest );
	}
	$list = isset( $GLOBALS['bt_mcp_filters'][ $tag ] ) ? $GLOBALS['bt_mcp_filters'][ $tag ] : array();
	usort( $list, static function ( $a, $b ) { return $a[1] <=> $b[1]; } );
	foreach ( $list as $f ) {
		$args  = array_slice( array_merge( array( $value ), $rest ), 0, max( 1, (int) $f[2] ) );
		$value = call_user_func_array( $f[0], $args );
	}
	return $value;
}

function do_action( $tag, ...$args ) {
	// Abilities runner: real action dispatch when its stubs switch it on.
	if ( ! empty( $GLOBALS['stub_hooks_live'] ) && function_exists( 'abilities_stub_do_action' ) ) {
		return abilities_stub_do_action( $tag, $args );
	}
	return null;
}

function add_action( $tag, $callback, $priority = 10, $args = 1 ) {
	if ( ! empty( $GLOBALS['stub_hooks_live'] ) && function_exists( 'abilities_stub_add_action' ) ) {
		return abilities_stub_add_action( $tag, $callback, $priority, $args );
	}
	return true;
}

function add_filter( $tag, $callback, $priority = 10, $args = 1 ) {
	if ( ! empty( $GLOBALS['stub_filter_hooks'] ) && function_exists( 'bt_mcp_stub_add_filter' ) ) {
		return bt_mcp_stub_add_filter( $tag, $callback, $priority, $args );
	}
	$GLOBALS['bt_mcp_filters'][ $tag ][] = array( $callback, $priority, $args );
	return true;
}

function remove_filter( $tag, $callback, $priority = 10 ) {
	if ( ! empty( $GLOBALS['stub_filter_hooks'] ) && function_exists( 'bt_mcp_stub_remove_filter' ) ) {
		return bt_mcp_stub_remove_filter( $tag, $callback, $priority );
	}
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

function current_time( $type = 'mysql' ) {
	return gmdate( 'Y-m-d H:i:s' );
}

/**
 * Reset all fixture state between test groups.
 */
function bt_mcp_test_reset() {
	$GLOBALS['options']       = array();
	$GLOBALS['site_options']  = array();
	$GLOBALS['transients']    = array();
	$GLOBALS['users']         = array();
	$GLOBALS['user_meta']     = array();
	$GLOBALS['post_meta']     = array();
	$GLOBALS['caps']          = array(
		'read'              => true,
		'edit_posts'        => true,
		'edit_others_posts' => true,
		'list_users'        => true,
		'create_users'      => true,
		'edit_users'        => true,
		'delete_users'      => true,
		'promote_users'     => true,
		'manage_options'    => true,
		'activate_plugins'  => true,
		'update_plugins'    => true,
		'install_plugins'   => true,
		'install_themes'    => true,
		'switch_themes'     => true,
		'edit_theme_options' => true,
		'manage_categories' => true,
		'unfiltered_html'   => true,
		'upload_files'      => true,
	);
	$GLOBALS['user_id']        = 1;
	$GLOBALS['gate_calls']     = array();
	$GLOBALS['gate_deny']      = array();
	$GLOBALS['audit_rows']     = array();
	$GLOBALS['tables']         = array();
	$GLOBALS['table_next']     = array();
	$GLOBALS['table_insert_fail'] = array();
	$GLOBALS['table_mangle']   = array();
	$GLOBALS['audit_insert_fail'] = false;
	$GLOBALS['query_fail_pattern'] = '';
	$GLOBALS['audit_global_max_bump'] = 0;
	$GLOBALS['next_user_id']   = 10;
	$GLOBALS['next_post_id']   = 100;
	$GLOBALS['plugin_updates'] = array();
	$GLOBALS['plugin_activate_fail'] = array();
	$GLOBALS['plugin_activate_output'] = array();
	$GLOBALS['mangle_option']  = array();
	$GLOBALS['mangle_meta']    = array();
	$GLOBALS['mangle_user_field'] = array();
	$GLOBALS['file_mods_allowed']  = true;
	$GLOBALS['filesystem_method']  = 'direct';
	$GLOBALS['delete_refuses']     = false;
	$GLOBALS['posts']             = array();
	$GLOBALS['terms']             = array();
	$GLOBALS['roles'] = array(
		'administrator' => array( 'name' => 'Administrator', 'capabilities' => array( 'read' => true, 'manage_options' => true, 'list_users' => true, 'create_users' => true, 'edit_users' => true, 'delete_users' => true, 'promote_users' => true, 'activate_plugins' => true, 'update_plugins' => true ) ),
		'editor'        => array( 'name' => 'Editor', 'capabilities' => array( 'read' => true, 'edit_posts' => true, 'publish_posts' => true, 'moderate_comments' => true, 'upload_files' => true ) ),
		'author'        => array( 'name' => 'Author', 'capabilities' => array( 'read' => true, 'edit_posts' => true, 'publish_posts' => true, 'upload_files' => true ) ),
		'subscriber'    => array( 'name' => 'Subscriber', 'capabilities' => array( 'read' => true ) ),
		'shop_manager'  => array( 'name' => 'Shop manager', 'capabilities' => array( 'read' => true, 'manage_woocommerce' => true ) ),
	);
	$GLOBALS['plugins'] = array(
		'akismet/akismet.php'      => array( 'Name' => 'Akismet Anti-spam', 'Version' => '5.3', 'RequiresPlugins' => '' ),
		'hello-dolly/hello.php'    => array( 'Name' => 'Hello Dolly', 'Version' => '1.7.2', 'RequiresPlugins' => '' ),
		'woo-addon/woo-addon.php'  => array( 'Name' => 'Woo Addon', 'Version' => '2.0.0', 'RequiresPlugins' => 'woocommerce' ),
		'woocommerce/woocommerce.php' => array( 'Name' => 'WooCommerce', 'Version' => '9.1.0', 'RequiresPlugins' => '' ),
	);
	$GLOBALS['active_plugins'] = array( 'akismet/akismet.php' );
	$GLOBALS['themes']         = array();
	$GLOBALS['wporg_themes']   = array();
	$GLOBALS['theme_install_calls'] = array();
	$GLOBALS['theme_install_fails'] = false;
	$GLOBALS['theme_install_noop']  = false;
	$GLOBALS['theme_install_fail_slug'] = '';
	$GLOBALS['theme_delete_fails'] = false;
	$GLOBALS['theme_archive_template'] = array();
	$GLOBALS['themes_api_calls'] = array();
	$GLOBALS['themes_api_second'] = array();
	$GLOBALS['bt_mcp_filters'] = array();
	$GLOBALS['lock_busy']      = false;
	$GLOBALS['lock_owner']     = 0;
	$GLOBALS['db_connection_id'] = 1;
	$GLOBALS['no_named_lock']  = false;
	unset( $GLOBALS['remote_get_handler'], $GLOBALS['upgrade_writer'] );
	@mkdir( WP_PLUGIN_DIR . '/hello-dolly', 0777, true );
	@file_put_contents( WP_PLUGIN_DIR . '/hello-dolly/hello.php', "<?php\n/* Plugin Name: Hello Dolly */\n// Version: 1.7.2\n" );
	@mkdir( WP_PLUGIN_DIR . '/akismet', 0777, true );
	@file_put_contents( WP_PLUGIN_DIR . '/akismet/akismet.php', "<?php\n/* Plugin Name: Akismet Anti-spam */\n// Version: 5.3\n" );

	$GLOBALS['options']['permalink_structure'] = '/%postname%/';
	$GLOBALS['options']['blogname']            = 'Test Site';
	$GLOBALS['options']['blogdescription']     = 'Just another site';
	$GLOBALS['options']['admin_email']         = 'admin@example.test';
	$GLOBALS['options']['siteurl']             = 'https://example.test';
	$GLOBALS['options']['home']                = 'https://example.test';
	$GLOBALS['options']['timezone_string']     = 'America/Chicago';
	$GLOBALS['options']['gmt_offset']          = '-5';
	$GLOBALS['options']['date_format']         = 'F j, Y';
	$GLOBALS['options']['time_format']         = 'g:i a';
	$GLOBALS['options']['start_of_week']       = 0;
	$GLOBALS['options']['posts_per_page']      = 10;
	$GLOBALS['options']['show_on_front']       = 'posts';
	$GLOBALS['options']['page_on_front']       = 0;
	$GLOBALS['options']['blog_public']         = 1;
	$GLOBALS['options']['default_role']        = 'subscriber';
	$GLOBALS['options']['users_can_register']  = 0;
	$GLOBALS['options']['rewrite_rules']       = array( 'x' => 'y' );
	$GLOBALS['options']['category_base']       = '';
	$GLOBALS['options']['tag_base']            = '';
	$GLOBALS['options']['bt_mcp_admin_user']   = 1;
	$GLOBALS['options']['recently_activated']  = array( 'hello-dolly/hello.php' => time() );
	$GLOBALS['options']['wp_page_for_privacy_policy'] = 0;

	bt_mcp_test_add_user( 1, 'brad', 'brad@example.test', array( 'administrator' ) );
	bt_mcp_test_add_user( 2, 'editor', 'editor@example.test', array( 'editor' ) );
	bt_mcp_test_add_user( 3, 'subscriber', 'sub@example.test', array( 'subscriber' ) );
}

/**
 * Add a user to the fixture table.
 *
 * @param int    $id    User ID.
 * @param string $login Login.
 * @param string $email Email.
 * @param array  $roles Roles.
 * @param array  $extra Extra fields.
 * @return int
 */
function bt_mcp_test_add_user( $id, $login, $email, $roles, $extra = array() ) {
	$user = new WP_User( $id );
	$user->user_login      = $login;
	$user->user_email      = $email;
	$user->user_pass       = '$P$Bhash' . $id;
	$user->display_name    = ucfirst( $login );
	$user->user_nicename   = $login;
	$user->user_registered = '2026-01-0' . ( $id % 9 + 1 ) . ' 10:00:00';
	$user->user_url        = '';
	$user->description     = '';
	$user->first_name      = '';
	$user->last_name       = '';
	$user->nickname        = $login;
	$user->locale          = '';
	$user->roles           = $roles;
	foreach ( $extra as $k => $v ) {
		$user->$k = $v;
	}
	$GLOBALS['users'][ $id ] = $user;
	$GLOBALS['user_meta'][ $id ] = array(
		'wp_capabilities' => array( array_fill_keys( $roles, true ) ),
		'wp_user_level'   => array( 'administrator' === $roles[0] ? '10' : '0' ),
	);
	if ( 1 === (int) $id ) {
		$GLOBALS['user_meta'][ $id ]['_application_passwords'] = array( array( 'uuid' => 'abc', 'name' => 'CI' ) );
		$GLOBALS['user_meta'][ $id ]['session_tokens']         = array( 'deadbeef' => array( 'expiration' => time() + 100 ) );
		$GLOBALS['user_meta'][ $id ]['nickname']               = array( $login );
		$GLOBALS['user_meta'][ $id ]['favourite_colour']       = array( 'blue' );
	}
	return $id;
}

class WP_User {
	public $ID = 0;
	public $user_login = '';
	public $user_email = '';
	public $user_pass = '';
	public $display_name = '';
	public $user_nicename = '';
	public $user_registered = '';
	public $user_url = '';
	public $description = '';
	public $first_name = '';
	public $last_name = '';
	public $nickname = '';
	public $locale = '';
	public $roles = array();
	public $caps = array();
	public $allcaps = array();
	public function __construct( $id = 0 ) {
		$this->ID = (int) $id;
	}
	public function exists() {
		return $this->ID > 0;
	}
	public function has_cap( $cap ) {
		if ( ! empty( $this->allcaps[ $cap ] ) ) {
			return true;
		}
		foreach ( (array) $this->roles as $role ) {
			$r = get_role( $role );
			if ( $r && ! empty( $r->capabilities[ $cap ] ) ) {
				return true;
			}
		}
		$meta = isset( $GLOBALS['user_meta'][ $this->ID ]['wp_capabilities'][0] ) ? $GLOBALS['user_meta'][ $this->ID ]['wp_capabilities'][0] : array();
		if ( is_array( $meta ) ) {
			if ( ! empty( $meta[ $cap ] ) ) {
				return true;
			}
			foreach ( $meta as $role => $on ) {
				if ( ! $on ) {
					continue;
				}
				$r = get_role( $role );
				if ( $r && ! empty( $r->capabilities[ $cap ] ) ) {
					return true;
				}
			}
		}
		return false;
	}
	public function set_role( $role ) {
		$this->roles = array( $role );
	}
	public function add_role( $role ) {
		if ( ! in_array( $role, $this->roles, true ) ) {
			$this->roles[] = $role;
		}
		$GLOBALS['user_meta'][ $this->ID ]['wp_capabilities'] = array( array_fill_keys( $this->roles, true ) );
	}
	public function remove_role( $role ) {
		$this->roles = array_values( array_diff( $this->roles, array( $role ) ) );
		$GLOBALS['user_meta'][ $this->ID ]['wp_capabilities'] = array( array_fill_keys( $this->roles, true ) );
	}
}

class WP_Role {
	public $name;
	public $capabilities;
	public function __construct( $name, $caps ) {
		$this->name         = $name;
		$this->capabilities = $caps;
	}
}

class BT_MCP_Test_Roles {
	public $roles = array();
	public function is_role( $role ) {
		return isset( $this->roles[ $role ] );
	}
}

function wp_roles() {
	$r = new BT_MCP_Test_Roles();
	foreach ( $GLOBALS['roles'] as $slug => $data ) {
		$r->roles[ $slug ] = $data;
	}
	return $r;
}

function get_role( $role ) {
	if ( ! isset( $GLOBALS['roles'][ $role ] ) ) {
		return null;
	}
	return new WP_Role( $role, $GLOBALS['roles'][ $role ]['capabilities'] );
}

function get_editable_roles() {
	$out = array();
	foreach ( $GLOBALS['roles'] as $slug => $data ) {
		$out[ $slug ] = array( 'name' => $data['name'], 'capabilities' => $data['capabilities'] );
	}
	return $out;
}

function get_userdata( $id ) {
	return isset( $GLOBALS['users'][ (int) $id ] ) ? $GLOBALS['users'][ (int) $id ] : false;
}

function get_user_by( $field, $value ) {
	foreach ( $GLOBALS['users'] as $user ) {
		if ( 'email' === $field && $user->user_email === $value ) {
			return $user;
		}
		if ( 'login' === $field && $user->user_login === $value ) {
			return $user;
		}
		if ( 'id' === $field && (int) $user->ID === (int) $value ) {
			return $user;
		}
	}
	return false;
}

function username_exists( $login ) {
	return get_user_by( 'login', $login ) ? (int) get_user_by( 'login', $login )->ID : false;
}

function email_exists( $email ) {
	return get_user_by( 'email', $email ) ? (int) get_user_by( 'email', $email )->ID : false;
}

function validate_username( $login ) {
	return is_string( $login ) && '' !== $login && strlen( $login ) <= 60 && preg_match( '/^[A-Za-z0-9 ._\-@]+$/', $login );
}

function sanitize_user( $login, $strict = false ) {
	$login = preg_replace( '/[^A-Za-z0-9 ._\-@]/', '', (string) $login );
	return trim( $login );
}

function is_email( $email ) {
	return (bool) preg_match( '/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', (string) $email );
}

function sanitize_email( $email ) {
	$email = trim( (string) $email );
	return is_email( $email ) ? strtolower( $email ) : '';
}

function count_user_posts( $id ) {
	$n = 0;
	foreach ( (array) $GLOBALS['posts'] as $post ) {
		if ( (int) $post->post_author === (int) $id ) {
			$n++;
		}
	}
	return $n;
}

class WP_Application_Passwords {
	public static function get_user_applications( $user_id ) {
		$meta = isset( $GLOBALS['user_meta'][ (int) $user_id ]['_application_passwords'] ) ? $GLOBALS['user_meta'][ (int) $user_id ]['_application_passwords'][0] : array();
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Current core name (5.7+). Fixture rows live in $GLOBALS['app_passwords'].
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public static function get_user_application_passwords( $user_id ) {
		if ( isset( $GLOBALS['app_passwords'][ (int) $user_id ] ) ) {
			return array_values( (array) $GLOBALS['app_passwords'][ (int) $user_id ] );
		}
		return self::get_user_applications( $user_id );
	}

	public static function get_user_application_password( $user_id, $uuid ) {
		foreach ( self::get_user_application_passwords( $user_id ) as $item ) {
			if ( isset( $item['uuid'] ) && strtolower( (string) $item['uuid'] ) === strtolower( (string) $uuid ) ) {
				return $item;
			}
		}
		return null;
	}
}

function wp_new_user_notification( $user_id, $deprecated = null, $notify = '' ) {
	$GLOBALS['notifications'][] = array( 'user' => (int) $user_id, 'notify' => $notify );
	return true;
}

function is_multisite() {
	return ! empty( $GLOBALS['is_multisite'] );
}

function get_locale() {
	return 'en_US';
}

function wp_cache_delete( $key, $group = '' ) {
	return true;
}

function get_option( $name, $default = false ) {
	if ( ! empty( $GLOBALS['throw_in_get_option'] ) && $GLOBALS['throw_in_get_option'] === $name ) {
		$GLOBALS['throw_in_get_option'] = '';
		throw new RuntimeException( 'boom' );
	}
	if ( 'active_plugins' === $name && ! array_key_exists( $name, $GLOBALS['options'] ) ) {
		return isset( $GLOBALS['active_plugins'] ) ? $GLOBALS['active_plugins'] : $default;
	}
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	$value = apply_filters( 'pre_update_option_' . $name, $value );
	if ( isset( $GLOBALS['mangle_option'][ $name ] ) ) {
		// Single shot: the restore write that follows a mismatch must succeed.
		$value = $GLOBALS['mangle_option'][ $name ];
		unset( $GLOBALS['mangle_option'][ $name ] );
	} elseif ( in_array( $name, array( 'blogname', 'blogdescription' ), true ) ) {
		// Mirror core: these options entity-encode on save.
		$value = htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
	$GLOBALS['options'][ $name ] = $value;
	if ( 'active_plugins' === $name ) {
		$GLOBALS['active_plugins'] = array_values( (array) $value );
	}
	if ( ! isset( $GLOBALS['option_autoload'] ) ) {
		$GLOBALS['option_autoload'] = array();
	}
	$GLOBALS['option_autoload'][ $name ] = $autoload;
	return true;
}

function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
	// Faithful to WordPress: adding an existing option fails and leaves the
	// stored value alone (single-use claims rely on this exclusivity).
	if ( array_key_exists( $name, $GLOBALS['options'] ) ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	if ( ! isset( $GLOBALS['option_autoload'] ) ) {
		$GLOBALS['option_autoload'] = array();
	}
	$GLOBALS['option_autoload'][ $name ] = $autoload;
	return true;
}

function delete_option( $name ) {
	unset( $GLOBALS['options'][ $name ] );
	if ( isset( $GLOBALS['option_autoload'][ $name ] ) ) {
		unset( $GLOBALS['option_autoload'][ $name ] );
	}
	return true;
}

function get_site_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $name ] : $default;
}

function update_site_option( $name, $value ) {
	$GLOBALS['site_options'][ $name ] = $value;
	return true;
}

function get_transient( $name ) {
	return isset( $GLOBALS['transients'][ $name ] ) ? $GLOBALS['transients'][ $name ] : false;
}

function set_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['transients'][ $name ] = $value;
	return true;
}

function get_site_transient( $name ) {
	return isset( $GLOBALS['transients'][ $name ] ) ? $GLOBALS['transients'][ $name ] : false;
}

function set_site_transient( $name, $value, $ttl = 0 ) {
	$GLOBALS['transients'][ $name ] = $value;
	return true;
}

/* ------------------------------------------------------------------ */
/* Current user, capabilities and meta caps                            */
/* ------------------------------------------------------------------ */

function get_current_user_id() {
	return (int) $GLOBALS['user_id'];
}

function is_user_logged_in() {
	return (int) $GLOBALS['user_id'] > 0;
}

function is_super_admin( $id = false ) {
	if ( ! empty( $GLOBALS['is_multisite'] ) && isset( $GLOBALS['super_admins'] ) ) {
		$uid = $id ? (int) $id : (int) $GLOBALS['user_id'];
		return ! empty( $GLOBALS['super_admins'][ $uid ] );
	}
	return (int) $GLOBALS['user_id'] === 1;
}

function current_user_can( $cap, $object_id = null ) {
	// Meta caps the B9 handlers rely on.
	if ( 'edit_user' === $cap ) {
		if ( (int) $object_id === (int) $GLOBALS['user_id'] ) {
			return true;
		}
		return ! empty( $GLOBALS['caps']['edit_users'] ) && (int) $object_id !== 0;
	}
	if ( 'delete_user' === $cap ) {
		if ( (int) $object_id === (int) $GLOBALS['user_id'] ) {
			return false; // core: do_not_allow.
		}
		return ! empty( $GLOBALS['caps']['delete_users'] ) && (int) $object_id !== 0;
	}
	if ( 'promote_user' === $cap ) {
		return ! empty( $GLOBALS['caps']['promote_users'] );
	}
	if ( 'activate_plugin' === $cap ) {
		if ( ! empty( $GLOBALS['caps']['activate_plugin_deny'] ) && in_array( (string) $object_id, (array) $GLOBALS['caps']['activate_plugin_deny'], true ) ) {
			return false;
		}
		return ! empty( $GLOBALS['caps']['activate_plugins'] );
	}
	$me = get_userdata( (int) $GLOBALS['user_id'] );
	if ( $me && in_array( 'administrator', (array) $me->roles, true ) && ! empty( $GLOBALS['caps']['manage_options'] ) ) {
		// An administrator holds every capability unless the caps fixture
		// deliberately withdraws it (the caps map is the switch in these tests).
		return ! array_key_exists( $cap, $GLOBALS['caps'] ) || ! empty( $GLOBALS['caps'][ $cap ] );
	}
	return ! empty( $GLOBALS['caps'][ $cap ] );
}

function wp_get_current_user() {
	return get_userdata( get_current_user_id() );
}

/* ------------------------------------------------------------------ */
/* User meta                                                           */
/* ------------------------------------------------------------------ */

function is_protected_meta( $key, $type = '' ) {
	return '_' === substr( (string) $key, 0, 1 );
}

function metadata_exists( $type, $object_id, $key ) {
	$id = (int) $object_id;
	return isset( $GLOBALS['user_meta'][ $id ] ) && array_key_exists( $key, $GLOBALS['user_meta'][ $id ] );
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	$id = (int) $user_id;
	if ( ! isset( $GLOBALS['user_meta'][ $id ] ) ) {
		return $key ? '' : array();
	}
	$all = $GLOBALS['user_meta'][ $id ];
	if ( '' === $key ) {
		return $all;
	}
	if ( ! array_key_exists( $key, $all ) ) {
		return $single ? '' : array();
	}
	$values = (array) $all[ $key ];
	return $single ? maybe_unserialize( $values[0] ) : array_map( 'maybe_unserialize', $values );
}

function update_user_meta( $user_id, $key, $value ) {
	$id = (int) $user_id;
	// update_metadata() unslashes before storing.
	$value = wp_unslash( $value );
	if ( isset( $GLOBALS['mangle_meta'][ $key ] ) ) {
		$value = $GLOBALS['mangle_meta'][ $key ];
		unset( $GLOBALS['mangle_meta'][ $key ] );
	}
	$GLOBALS['user_meta'][ $id ][ $key ] = array( maybe_serialize( $value ) );
	return true;
}

function add_user_meta( $user_id, $key, $value, $unique = false ) {
	return update_user_meta( $user_id, $key, $value );
}

function delete_user_meta( $user_id, $key ) {
	$id = (int) $user_id;
	unset( $GLOBALS['user_meta'][ $id ][ $key ] );
	return true;
}

function maybe_serialize( $data ) {
	return is_array( $data ) || is_object( $data ) ? serialize( $data ) : $data;
}

function maybe_unserialize( $data ) {
	if ( is_string( $data ) && preg_match( '/^(a|O|s|b|i|d):/', $data ) ) {
		$out = @unserialize( $data );
		return false === $out ? $data : $out;
	}
	return $data;
}

/* ------------------------------------------------------------------ */
/* User writes                                                         */
/* ------------------------------------------------------------------ */

function wp_insert_user( $userdata ) {
	$data = (array) $userdata;
	$login = isset( $data['user_login'] ) ? $data['user_login'] : '';
	if ( '' === $login ) {
		return new WP_Error( 'empty_user_login', 'Cannot create a user with an empty login name.' );
	}
	if ( username_exists( $login ) ) {
		return new WP_Error( 'existing_user_login', 'Sorry, that username already exists!' );
	}
	if ( ! empty( $data['user_email'] ) && email_exists( $data['user_email'] ) ) {
		return new WP_Error( 'existing_user_email', 'Sorry, that email address is already used!' );
	}
	$id = ++$GLOBALS['next_user_id'];
	$roles = isset( $data['role'] ) ? array( $data['role'] ) : array( 'subscriber' );
	bt_mcp_test_add_user( $id, $login, isset( $data['user_email'] ) ? $data['user_email'] : '', $roles );
	$user = $GLOBALS['users'][ $id ];
	foreach ( array( 'display_name', 'first_name', 'last_name', 'nickname', 'user_url', 'description', 'locale' ) as $field ) {
		if ( ! isset( $data[ $field ] ) ) {
			continue;
		}
		$value = $data[ $field ];
		if ( isset( $GLOBALS['mangle_user_field'][ $field ] ) ) {
			$value = $GLOBALS['mangle_user_field'][ $field ];
			unset( $GLOBALS['mangle_user_field'][ $field ] );
		}
		$user->$field = $value;
	}
	if ( isset( $data['user_pass'] ) ) {
		$user->user_pass = '$P$Bnewhash' . $id;
	}
	return $id;
}

function wp_update_user( $userdata ) {
	$GLOBALS['seq'][] = 'handler:wp_update_user';
	if ( ! empty( $GLOBALS['throw_in_update_user'] ) ) {
		throw new RuntimeException( 'boom' );
	}
	$data = (array) $userdata;
	$id   = isset( $data['ID'] ) ? (int) $data['ID'] : 0;
	if ( ! isset( $GLOBALS['users'][ $id ] ) ) {
		return new WP_Error( 'invalid_user_id', 'Invalid user ID.' );
	}
	if ( isset( $data['user_email'] ) ) {
		$owner = email_exists( $data['user_email'] );
		if ( $owner && (int) $owner !== $id ) {
			return new WP_Error( 'existing_user_email', 'Sorry, that email address is already used!' );
		}
		$GLOBALS['users'][ $id ]->user_email = $data['user_email'];
	}
	$user = $GLOBALS['users'][ $id ];
	foreach ( array( 'display_name', 'first_name', 'last_name', 'nickname', 'user_url', 'description', 'locale' ) as $field ) {
		if ( ! isset( $data[ $field ] ) ) {
			continue;
		}
		$value = $data[ $field ];
		if ( isset( $GLOBALS['mangle_user_field'][ $field ] ) ) {
			$value = $GLOBALS['mangle_user_field'][ $field ];
			unset( $GLOBALS['mangle_user_field'][ $field ] );
		}
		$user->$field = $value;
	}
	if ( isset( $data['user_pass'] ) ) {
		$user->user_pass = '$P$Bchanged' . $id;
	}
	if ( isset( $data['role'] ) ) {
		$user->roles = array( $data['role'] );
		$GLOBALS['user_meta'][ $id ]['wp_capabilities'] = array( array( $data['role'] => true ) );
	}
	return $id;
}

function wp_delete_user( $id, $reassign = null ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['users'][ $id ] ) ) {
		return false;
	}
	if ( ! empty( $GLOBALS['delete_refuses'] ) ) {
		return false;
	}
	if ( null === $reassign ) {
		foreach ( $GLOBALS['posts'] as $pid => $post ) {
			if ( (int) $post->post_author === $id ) {
				unset( $GLOBALS['posts'][ $pid ] );
			}
		}
	} else {
		foreach ( $GLOBALS['posts'] as $pid => $post ) {
			if ( (int) $post->post_author === $id ) {
				$GLOBALS['posts'][ $pid ]->post_author = (int) $reassign;
			}
		}
	}
	unset( $GLOBALS['users'][ $id ], $GLOBALS['user_meta'][ $id ] );
	return true;
}

class WP_User_Query {
	private $args;
	private $results = array();
	public function __construct( $args = array() ) {
		$this->args = (array) $args;
		$users = array_values( $GLOBALS['users'] );
		usort( $users, static function ( $a, $b ) use ( $args ) {
			$key = isset( $args['orderby'] ) ? $args['orderby'] : 'ID';
			$dir = isset( $args['order'] ) && 'DESC' === $args['order'] ? -1 : 1;
			if ( 'ID' === $key ) {
				return $dir * ( $a->ID <=> $b->ID );
			}
			return $dir * strcmp( (string) $a->$key, (string) $b->$key );
		} );
		$role = isset( $args['role'] ) ? $args['role'] : '';
		if ( '' !== $role ) {
			$users = array_values( array_filter( $users, static function ( $u ) use ( $role ) {
				return in_array( $role, (array) $u->roles, true );
			} ) );
		}
		if ( ! empty( $args['search'] ) ) {
			$needle = trim( str_replace( '*', '', (string) $args['search'] ) );
			$users  = array_values( array_filter( $users, static function ( $u ) use ( $needle ) {
				return false !== stripos( $u->user_login . ' ' . $u->user_email . ' ' . $u->display_name, $needle );
			} ) );
		}
		$this->total = count( $users );
		$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
		$number = isset( $args['number'] ) ? (int) $args['number'] : 0;
		$slice  = $number > 0 ? array_slice( $users, $offset, $number ) : array_slice( $users, $offset );
		$fields = isset( $args['fields'] ) ? $args['fields'] : 'all';
		foreach ( $slice as $user ) {
			$this->results[] = 'ID' === $fields ? (int) $user->ID : $user;
		}
	}
	private $total = 0;
	public function get_results() {
		return $this->results;
	}
	public function get_total() {
		return $this->total;
	}
}

/* ------------------------------------------------------------------ */
/* Sanitizers shared with the handlers                                 */
/* ------------------------------------------------------------------ */

function absint( $value ) {
	return abs( (int) $value );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_text_field( $value ) {
	$value = wp_strip_all_tags( (string) $value );
	$value = preg_replace( '/[\r\n\t]+/', ' ', $value );
	$value = trim( preg_replace( '/\s+/', ' ', $value ) );
	// The real function also strips %XX sequences — modelled, because the
	// permalink handler exists to avoid that behaviour.
	return preg_replace( '/%[a-f0-9]{2}/i', '', $value );
}

function sanitize_textarea_field( $value ) {
	return trim( wp_strip_all_tags( (string) $value ) );
}

function sanitize_title( $title ) {
	$title = strtolower( trim( (string) $title ) );
	$title = preg_replace( '/[^a-z0-9\-]+/', '-', $title );
	return trim( $title, '-' );
}

function esc_url_raw( $url ) {
	return preg_match( '#^https?://#i', (string) $url ) ? (string) $url : '';
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function wp_check_invalid_utf8( $text ) {
	return mb_convert_encoding( (string) $text, 'UTF-8', 'UTF-8' );
}

function wp_kses_post( $html ) {
	$html = (string) $html;
	$html = preg_replace( '#<\?php.*?\?>#is', '', $html );
	$html = preg_replace( '#<script\b[^>]*>.*?</script\s*>#is', '', $html );
	$html = preg_replace( '#<style\b[^>]*>.*?</style\s*>#is', '', $html );
	$allowed_tags  = array( 'a','abbr','address','article','aside','audio','b','bdo','big','blockquote','br','button','caption','cite','code','col','colgroup','data','dd','del','details','dfn','div','dl','dt','em','fieldset','figcaption','figure','font','footer','h1','h2','h3','h4','h5','h6','header','hgroup','hr','i','img','ins','kbd','label','legend','li','main','map','mark','menu','meter','nav','ol','p','pre','progress','q','rp','rt','ruby','s','samp','section','small','span','strike','strong','sub','summary','sup','table','tbody','td','textarea','tfoot','th','thead','time','title','tr','track','tt','u','ul','var','video','wbr' );
	$allowed_attrs = array( 'alt','align','border','cite','class','datetime','dir','download','for','height','hidden','href','hreflang','id','label','lang','loading','longdesc','name','placeholder','rel','rev','role','rows','rowspan','selected','span','src','start','style','tabindex','target','title','type','value','width' );
	$out = preg_replace_callback(
		'#<(/)?([a-zA-Z][a-zA-Z0-9:-]*)([^>]*)>#s',
		function ( $m ) use ( $allowed_tags, $allowed_attrs ) {
			$tag = strtolower( $m[2] );
			if ( ! in_array( $tag, $allowed_tags, true ) ) {
				return '';
			}
			if ( '/' === $m[1] ) {
				return '</' . $tag . '>';
			}
			preg_match_all( '#([a-zA-Z_:][a-zA-Z0-9_.:-]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'<>]+)#', $m[3], $pairs, PREG_SET_ORDER );
			$attrs = array();
			foreach ( $pairs as $p ) {
				$name = strtolower( $p[1] );
				$bare = trim( $p[2], "\"'" );
				if ( ! in_array( $name, $allowed_attrs, true ) && 0 !== strpos( $name, 'data-' ) && 0 !== strpos( $name, 'aria-' ) ) {
					continue;
				}
				if ( preg_match( '#^\s*(?:javascript|vbscript)\s*:#i', $bare ) || preg_match( '#^\s*data\s*:\s*text/html#i', $bare ) ) {
					continue;
				}
				$attrs[ $name ] = $name . '="' . $bare . '"';
			}
			ksort( $attrs );
			return '<' . $tag . ( $attrs ? ' ' . implode( ' ', $attrs ) : '' ) . '>';
		},
		$html
	);
	return null === $out ? $html : $out;
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return is_string( $value ) ? addslashes( $value ) : $value;
}

function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

/* ------------------------------------------------------------------ */
/* wpdb shim: answers the prepared LIKE scan over the options table     */
/* ------------------------------------------------------------------ */

class BT_MCP_Test_WPDB {
	public $prefix      = 'wp_';
	public $base_prefix = 'wp_';
	public $options     = 'wp_options';
	public $last_error  = '';
	public $queries     = array();

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$out = '';
		$i   = 0;
		$len = strlen( $sql );
		for ( $p = 0; $p < $len; $p++ ) {
			if ( '%' === $sql[ $p ] && $p + 1 < $len && in_array( $sql[ $p + 1 ], array( 's', 'd' ), true ) ) {
				$value = isset( $args[ $i ] ) ? $args[ $i ] : '';
				$out  .= 'd' === $sql[ $p + 1 ] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
				$i++;
				$p++;
				continue;
			}
			$out .= $sql[ $p ];
		}
		return $out;
	}

	public function get_results( $sql, $mode = null ) {
		$this->queries[] = $sql;
		if ( preg_match( '/FROM (wp_bt_mcp_(?:undo|pending|tokens))/', $sql, $m ) ) {
			return bt_mcp_test_table_select( $m[1], $sql );
		}
		if ( false !== strpos( $sql, 'FROM wp_bt_mcp_audit' ) ) {
			$where = '';
			if ( preg_match( '/WHERE\s+(.+?)(\s+ORDER BY|\s+LIMIT|$)/s', $sql, $wm ) ) {
				$where = trim( $wm[1] );
			}
			$out = array();
			foreach ( $GLOBALS['audit_rows'] as $row ) {
				$hit = true;
				foreach ( preg_split( '/\s+AND\s+/', $where ) as $cond ) {
					$cond = trim( $cond );
					if ( '' === $cond ) {
						continue;
					}
					if ( ! preg_match( "/^(\w+)\s*(=|>=|<=|>|<)\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(-?\d+))$/", $cond, $cm ) ) {
						continue;
					}
					$have = isset( $row[ $cm[1] ] ) ? (string) $row[ $cm[1] ] : '';
					$want = isset( $cm[3] ) && '' !== $cm[3] ? stripslashes( $cm[3] ) : $cm[4];
					$cmp  = is_numeric( $have ) && is_numeric( $want ) ? ( (float) $have <=> (float) $want ) : strcmp( $have, $want );
					$ok   = array( '=' => 0 === $cmp, '>=' => $cmp >= 0, '<=' => $cmp <= 0, '>' => $cmp > 0, '<' => $cmp < 0 );
					if ( ! $ok[ $cm[2] ] ) {
						$hit = false;
						break;
					}
				}
				if ( $hit ) {
					$out[] = $row;
				}
			}
			if ( preg_match( '/ORDER BY id DESC/', $sql ) ) {
				$out = array_reverse( $out );
			}
			if ( preg_match( '/LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/', $sql, $lm ) ) {
				$out = array_slice( $out, isset( $lm[2] ) ? (int) $lm[2] : 0, (int) $lm[1] );
			}
			return $out;
		}
		if ( false === strpos( $sql, 'FROM wp_options' ) ) {
			return array();
		}
		$names = array();
		if ( preg_match_all( "/option_name\\s*=\\s*'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m ) ) {
			foreach ( $m[1] as $raw ) {
				$names[ stripslashes( $raw ) ] = true;
			}
		}
		$likes = array();
		if ( preg_match_all( "/option_name\\s+LIKE\\s+'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m2, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m2[1] as $i => $match ) {
				// A NOT LIKE exclusion is handled below; only positive
				// LIKEs widen the read.
				if ( preg_match( '/NOT\s+$/i', substr( $sql, 0, $m2[0][ $i ][1] ) ) ) {
					continue;
				}
				$raw = $match[0];
				// esc_like() plus prepare()'s escaping leaves one level behind.
				$likes[] = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), stripslashes( $raw ) );
			}
		}
		$notlikes = array();
		if ( preg_match_all( "/option_name\\s+NOT\\s+LIKE\\s+'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m3 ) ) {
			foreach ( $m3[1] as $raw ) {
				$notlikes[] = str_replace( array( '\\_', '\\%' ), array( '_', '%' ), stripslashes( $raw ) );
			}
		}
		$rows = array();
		foreach ( $GLOBALS['options'] as $name => $value ) {
			$hit = isset( $names[ $name ] );
			foreach ( $likes as $like ) {
				$needle = rtrim( $like, '%' );
				if ( 0 === strpos( $name, $needle ) ) {
					$hit = true;
				}
			}
			foreach ( $notlikes as $notlike ) {
				$needle = rtrim( $notlike, '%' );
				if ( 0 === strpos( $name, $needle ) ) {
					$hit = false;
				}
			}
			if ( ! $hit ) {
				continue;
			}
			$row               = new stdClass();
			$row->option_name  = $name;
			$row->option_value = maybe_serialize( $value );
			$rows[]            = $row;
		}
		usort( $rows, static function ( $a, $b ) {
			return strcmp( $a->option_name, $b->option_name );
		} );
		if ( preg_match( '/LIMIT\s+(\d+)/i', $sql, $lm ) ) {
			$rows = array_slice( $rows, 0, (int) $lm[1] );
		}
		return $rows;
	}

	public function insert( $table, $row ) {
		$GLOBALS['seq'][] = 'insert:' . $table;
		if ( bt_mcp_test_is_smart_table( $table ) ) {
			return bt_mcp_test_table_insert( $table, $row, $this );
		}
		if ( ! empty( $GLOBALS['audit_insert_fail'] ) ) {
			return false;
		}
		$GLOBALS['audit_rows'][] = $row;
		$GLOBALS['audit_total'] = ( isset( $GLOBALS['audit_total'] ) ? $GLOBALS['audit_total'] : 0 ) + 1;
		$this->insert_id = count( $GLOBALS['audit_rows'] );
		return 1;
	}

	public $insert_id = 0;

	public function update( $table, $data, $where ) {
		if ( bt_mcp_test_is_smart_table( $table ) ) {
			return bt_mcp_test_table_update( $table, $data, $where );
		}
		$i = (int) $where['id'] - 1;
		if ( ! isset( $GLOBALS['audit_rows'][ $i ] ) ) {
			return false;
		}
		$GLOBALS['audit_rows'][ $i ] = array_merge( $GLOBALS['audit_rows'][ $i ], $data );
		return 1;
	}

	public function get_var( $sql ) {
		$this->queries[] = $sql;
		if ( preg_match( '/^SELECT GET_LOCK\(/', trim( $sql ) ) ) {
			if ( ! empty( $GLOBALS['no_named_lock'] ) ) {
				return null;
			}
			if ( ! empty( $GLOBALS['lock_busy'] ) ) {
				return 0;
			}
			$GLOBALS['lock_busy']  = true;
			$GLOBALS['lock_owner'] = isset( $GLOBALS['db_connection_id'] ) ? $GLOBALS['db_connection_id'] : 1;
			return 1;
		}
		if ( preg_match( '/IS_USED_LOCK\(.*CONNECTION_ID\(\)/i', trim( $sql ) ) ) {
			return ! empty( $GLOBALS['lock_busy'] )
				&& isset( $GLOBALS['lock_owner'], $GLOBALS['db_connection_id'] )
				&& $GLOBALS['lock_owner'] === $GLOBALS['db_connection_id'] ? 1 : 0;
		}
		if ( preg_match( '/^SELECT RELEASE_LOCK\(/', trim( $sql ) ) ) {
			$GLOBALS['lock_busy']  = false;
			$GLOBALS['lock_owner'] = 0;
			return 1;
		}
		if ( preg_match( '/^SELECT MAX\(id\) FROM wp_bt_mcp_audit$/', trim( $sql ) ) ) {
			return count( $GLOBALS['audit_rows'] ) + (int) ( $GLOBALS['audit_global_max_bump'] ?? 0 );
		}
		if ( preg_match( '/^SELECT MAX\(id\) FROM wp_bt_mcp_audit WHERE user_id = (\d+)$/', trim( $sql ), $mm ) ) {
			$max = 0;
			foreach ( $GLOBALS['audit_rows'] as $i => $r ) {
				if ( (int) ( isset( $r['user_id'] ) ? $r['user_id'] : 0 ) === (int) $mm[1] ) {
					$max = $i + 1;
				}
			}
			return $max;
		}
		if ( preg_match( '/^SELECT COUNT\(\*\) FROM wp_bt_mcp_audit(.*)$/s', trim( $sql ), $am ) ) {
			$where = $am[1];
			$n     = 0;
			foreach ( $GLOBALS['audit_rows'] as $row ) {
				$hit = true;
				foreach ( array( 'tool_name', 'result', 'detail' ) as $col ) {
					if ( preg_match( "/" . $col . " = '([^']*)'/", $where, $c ) ) {
						$want = stripslashes( $c[1] );
						$have = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
						$hit  = $hit && $want === $have;
					}
				}
				if ( preg_match( "/logged_at >= '([^']*)'/", $where, $c ) ) {
					$have = isset( $row['logged_at'] ) ? (string) $row['logged_at'] : '';
					$hit  = $hit && '' !== $have && $have >= stripslashes( $c[1] );
				}
				if ( preg_match( '/user_id = (-?\d+)/', $where, $c ) ) {
					$hit = $hit && (int) ( isset( $row['user_id'] ) ? $row['user_id'] : 0 ) === (int) $c[1];
				}
				if ( preg_match( '/\bid <= (-?\d+)/', $where, $c ) ) {
					$hit = $hit && (int) ( isset( $row['id'] ) ? $row['id'] : 0 ) <= (int) $c[1];
				}
				if ( $hit ) {
					++$n;
				}
			}
			return $n;
		}
		if ( preg_match( '/FROM (wp_bt_mcp_(?:undo|pending|tokens))/', $sql, $m ) ) {
			$rows = bt_mcp_test_table_select( $m[1], $sql );
			if ( preg_match( '/SELECT COUNT\(\*\)/', $sql ) ) {
				return count( $rows );
			}
			if ( preg_match( '/SELECT SUM\((\w+)\)/', $sql, $c ) ) {
				$sum = 0;
				foreach ( $rows as $r ) {
					$sum += (int) $r[ $c[1] ];
				}
				return $sum;
			}
			// Plain column select (e.g. SELECT preset ... WHERE app_password_uuid = %s).
			if ( preg_match( '/SELECT (\w+)/', $sql, $c ) ) {
				if ( ! $rows ) {
					return 0;
				}
				return isset( $rows[0][ $c[1] ] ) ? $rows[0][ $c[1] ] : 0;
			}
		}
		return 0;
	}

	public function get_row( $sql, $mode = null ) {
		$this->queries[] = $sql;
		if ( preg_match( '/FROM (wp_bt_mcp_(?:undo|pending|tokens))/', $sql, $m ) ) {
			$rows = bt_mcp_test_table_select( $m[1], $sql );
			return $rows ? $rows[0] : null;
		}
		return null;
	}

	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( ! empty( $GLOBALS['query_fail_pattern'] ) && preg_match( $GLOBALS['query_fail_pattern'], $sql ) ) {
			return false;
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name = '((?:[^'\\\\]|\\\\.)*)' AND option_value = '((?:[^'\\\\]|\\\\.)*)'$/s", trim( $sql ), $m ) ) {
			$name = stripslashes( $m[1] );
			$want = stripslashes( $m[2] );
			if ( array_key_exists( $name, $GLOBALS['options'] ) && maybe_serialize( $GLOBALS['options'][ $name ] ) === $want ) {
				unset( $GLOBALS['options'][ $name ] );
				return 1;
			}
			return 0;
		}
		if ( preg_match( '/^UPDATE (wp_bt_mcp_(?:undo|pending|tokens)) SET (.+?) WHERE (.+)$/s', trim( $sql ), $m ) ) {
			$set = array();
			preg_match_all( "/(\w+)\s*=\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(-?\d+))/", $m[2], $pairs, PREG_SET_ORDER );
			foreach ( $pairs as $pair ) {
				$set[ $pair[1] ] = isset( $pair[3] ) && '' !== $pair[3] ? $pair[3] : stripslashes( $pair[2] );
			}
			$n = 0;
			foreach ( bt_mcp_test_table_select( $m[1], 'WHERE ' . $m[3] ) as $row ) {
				bt_mcp_test_table_update( $m[1], $set, array( 'id' => $row['id'] ) );
				++$n;
			}
			return $n;
		}
		if ( preg_match( '/^DELETE FROM (wp_bt_mcp_(?:undo|pending|tokens)) WHERE (.+)$/s', trim( $sql ), $m ) ) {
			$n = 0;
			foreach ( bt_mcp_test_table_select( $m[1], 'WHERE ' . $m[2] ) as $row ) {
				unset( $GLOBALS['tables'][ $m[1] ][ (int) $row['id'] ] );
				++$n;
			}
			return $n;
		}
		return 0;
	}

	public function get_charset_collate() {
		return '';
	}
}

/* ------------------------------------------------------------------ */
/* In-memory Smart tables (undo ledger, approval queue)                */
/* ------------------------------------------------------------------ */

// Test-only stand-in for libsodium secretbox (WordPress ships sodium_compat;
// php-wasm has no ext-sodium). Keyed stream + HMAC tag: same contract
// (24-byte nonce, 32-byte key, open() returns false on a wrong key).
if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
	function sodium_crypto_secretbox( $msg, $nonce, $key ) {
		$stream = '';
		for ( $i = 0; strlen( $stream ) < strlen( $msg ); $i++ ) {
			$stream .= hash_hmac( 'sha256', $nonce . pack( 'N', $i ), $key, true );
		}
		$ct = $msg ^ substr( $stream, 0, strlen( $msg ) );
		return hash_hmac( 'sha256', $nonce . $ct, $key, true ) . $ct;
	}
	function sodium_crypto_secretbox_open( $box, $nonce, $key ) {
		$tag = substr( $box, 0, 32 );
		$ct  = substr( $box, 32 );
		if ( ! hash_equals( hash_hmac( 'sha256', $nonce . $ct, $key, true ), $tag ) ) {
			return false;
		}
		$stream = '';
		for ( $i = 0; strlen( $stream ) < strlen( $ct ); $i++ ) {
			$stream .= hash_hmac( 'sha256', $nonce . pack( 'N', $i ), $key, true );
		}
		return $ct ^ substr( $stream, 0, strlen( $ct ) );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return isset( $GLOBALS['salt'] ) ? $GLOBALS['salt'] : 'test-salt-' . $scheme;
	}
}
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id ) {
		$GLOBALS['user_id'] = (int) $id;
		return true;
	}
}

function bt_mcp_test_is_smart_table( $table ) {
	return in_array( $table, array( 'wp_bt_mcp_undo', 'wp_bt_mcp_pending', 'wp_bt_mcp_tokens' ), true );
}

function bt_mcp_test_table_insert( $table, $row, $db ) {
	if ( ! empty( $GLOBALS['table_insert_fail'][ $table ] ) ) {
		return false;
	}
	if ( ! isset( $GLOBALS['tables'][ $table ] ) ) {
		$GLOBALS['tables'][ $table ] = array();
	}
	$GLOBALS['table_next'][ $table ] = ( isset( $GLOBALS['table_next'][ $table ] ) ? $GLOBALS['table_next'][ $table ] : 0 ) + 1;
	$id          = $GLOBALS['table_next'][ $table ];
	$row['id']   = $id;
	foreach ( $row as $k => $v ) {
		$row[ $k ] = null === $v ? null : ( is_bool( $v ) ? (string) (int) $v : (string) $v );
	}
	if ( ! empty( $GLOBALS['table_mangle'][ $table ] ) && isset( $row[ $GLOBALS['table_mangle'][ $table ] ] ) ) {
		$row[ $GLOBALS['table_mangle'][ $table ] ] .= 'x';
	}
	$GLOBALS['tables'][ $table ][ $id ] = $row;
	$db->insert_id = $id;
	return 1;
}

function bt_mcp_test_table_update( $table, $data, $where ) {
	$id = (int) $where['id'];
	if ( ! isset( $GLOBALS['tables'][ $table ][ $id ] ) ) {
		return false;
	}
	foreach ( $data as $k => $v ) {
		$GLOBALS['tables'][ $table ][ $id ][ $k ] = null === $v ? null : (string) $v;
	}
	return 1;
}

function bt_mcp_test_where_match( $row, $where ) {
	$where = trim( $where );
	if ( '' === $where ) {
		return true;
	}
	foreach ( preg_split( '/\s+AND\s+/', $where ) as $cond ) {
		$cond = trim( $cond );
		if ( preg_match( "/^(\w+)\s+IN\s*\(([^)]*)\)$/", $cond, $m ) ) {
			preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'/", $m[2], $vals );
			if ( ! in_array( (string) $row[ $m[1] ], array_map( 'stripslashes', $vals[1] ), true ) ) {
				return false;
			}
			continue;
		}
		if ( preg_match( "/^(\w+)\s*(=|<>|<|>|<=|>=)\s*('((?:[^'\\\\]|\\\\.)*)'|(-?\d+))$/", $cond, $m ) ) {
			$have = isset( $row[ $m[1] ] ) ? (string) $row[ $m[1] ] : '';
			$want = isset( $m[5] ) && '' !== $m[5] ? $m[5] : stripslashes( $m[4] );
			$cmp  = is_numeric( $have ) && is_numeric( $want ) ? ( (float) $have <=> (float) $want ) : strcmp( $have, $want );
			$ok   = array( '=' => 0 === $cmp, '<>' => 0 !== $cmp, '<' => $cmp < 0, '>' => $cmp > 0, '<=' => $cmp <= 0, '>=' => $cmp >= 0 )[ $m[2] ];
			if ( ! $ok ) {
				return false;
			}
			continue;
		}
		throw new Exception( 'test wpdb: unparsed condition: ' . $cond );
	}
	return true;
}

function bt_mcp_test_table_select( $table, $sql ) {
	$rows  = isset( $GLOBALS['tables'][ $table ] ) ? $GLOBALS['tables'][ $table ] : array();
	$where = '';
	if ( preg_match( '/WHERE\s+(.+?)(\s+ORDER BY|\s+LIMIT|$)/s', $sql, $m ) ) {
		$where = $m[1];
	}
	$out = array();
	foreach ( $rows as $row ) {
		if ( bt_mcp_test_where_match( $row, $where ) ) {
			$out[] = $row;
		}
	}
	if ( preg_match( '/ORDER BY id DESC/', $sql ) ) {
		$out = array_reverse( $out );
	}
	if ( preg_match( '/LIMIT\s+(\d+)(?:\s+OFFSET\s+(\d+))?/', $sql, $l ) ) {
		$out = array_slice( $out, isset( $l[2] ) ? (int) $l[2] : 0, (int) $l[1] );
	}
	return $out;
}

$GLOBALS['wpdb'] = new BT_MCP_Test_WPDB();

/**
 * The owner issues a one-time approval_token on the approvals screen for
 * the queue row a 409 / 202 named (the agent never receives one). Runs as
 * the designated admin, then restores the calling user.
 *
 * @param WP_Error|string $err_or_id Refusal carrying approval_id, or the id.
 * @return string Token ('' on failure).
 */
function bt_mcp_test_owner_token( $err_or_id ) {
	$id = is_wp_error( $err_or_id ) ? ( $err_or_id->get_error_data()['approval_id'] ?? '' ) : (string) $err_or_id;
	$was = $GLOBALS['user_id'];
	$GLOBALS['user_id'] = BT_MCP_Capabilities::admin_user_id();
	$r = BT_MCP_Admin_Approvals::issue_token( $id );
	$GLOBALS['user_id'] = $was;
	return is_array( $r ) ? $r['approval_token'] : '';
}

/* ------------------------------------------------------------------ */
/* Plugins: header table, state, lifecycle, upgrader                   */
/* ------------------------------------------------------------------ */

function get_plugins() {
	return $GLOBALS['plugins'];
}

function wp_clean_plugins_cache( $clear_update_cache = true ) {
	return true;
}

function plugin_basename( $file ) {
	$file = str_replace( '\\', '/', (string) $file );
	$file = preg_replace( '#^' . preg_quote( WP_PLUGIN_DIR, '#' ) . '/#', '', $file );
	return ltrim( $file, '/' );
}

function validate_file( $file, $allowed_files = array() ) {
	if ( false !== strpos( (string) $file, '..' ) ) {
		return 1;
	}
	if ( preg_match( '#^([a-zA-Z]:|/)#', (string) $file ) ) {
		return 2;
	}
	return 0;
}

function validate_plugin( $plugin ) {
	return isset( $GLOBALS['plugins'][ $plugin ] ) ? 0 : new WP_Error( 'plugin_not_found', 'Plugin file does not exist.' );
}

function is_plugin_active( $plugin ) {
	return in_array( $plugin, $GLOBALS['active_plugins'], true );
}

function is_plugin_active_for_network( $plugin ) {
	return ! empty( $GLOBALS['network_active'][ $plugin ] );
}

function is_network_only_plugin( $plugin ) {
	return ! empty( $GLOBALS['network_only'][ $plugin ] );
}

function activate_plugin( $plugin, $redirect = '', $network_wide = false, $silent = false ) {
	if ( isset( $GLOBALS['plugin_activate_fail'][ $plugin ] ) ) {
		return new WP_Error( 'plugin_error', $GLOBALS['plugin_activate_fail'][ $plugin ] );
	}
	if ( isset( $GLOBALS['plugin_activate_output'][ $plugin ] ) ) {
		if ( ! in_array( $plugin, $GLOBALS['active_plugins'], true ) ) {
			$GLOBALS['active_plugins'][] = $plugin;
			$GLOBALS['active_plugins'] = array_values( $GLOBALS['active_plugins'] );
			update_option( 'active_plugins', $GLOBALS['active_plugins'] );
		}
		return new WP_Error( 'unexpected_output', $GLOBALS['plugin_activate_output'][ $plugin ] );
	}
	if ( ! empty( $GLOBALS['plugin_activate_noop'][ $plugin ] ) ) {
		return null;
	}
	if ( ! in_array( $plugin, $GLOBALS['active_plugins'], true ) ) {
		$GLOBALS['active_plugins'][] = $plugin;
		$GLOBALS['active_plugins'] = array_values( $GLOBALS['active_plugins'] );
		update_option( 'active_plugins', $GLOBALS['active_plugins'] );
	}
	return null;
}

function deactivate_plugins( $plugins, $silent = false, $network_wide = null ) {
	foreach ( (array) $plugins as $plugin ) {
		$key = array_search( $plugin, $GLOBALS['active_plugins'], true );
		if ( false !== $key ) {
			unset( $GLOBALS['active_plugins'][ $key ] );
		}
	}
	$GLOBALS['active_plugins'] = array_values( $GLOBALS['active_plugins'] );
	update_option( 'active_plugins', $GLOBALS['active_plugins'] );
	return null;
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

function delete_plugins( $plugins ) {
	foreach ( (array) $plugins as $plugin ) {
		$GLOBALS['delete_calls'][] = $plugin;
		if ( ! empty( $GLOBALS['delete_fails'] ) ) {
			return new WP_Error( 'could_not_remove_plugin', 'Could not fully remove the plugin.' );
		}
		unset( $GLOBALS['plugins'][ $plugin ] );
	}
	return true;
}

function plugins_api( $action, $args = array() ) {
	$args = (array) $args;
	$GLOBALS['plugins_api_calls'][] = array( $action, $args['slug'] );
	if ( ! isset( $GLOBALS['wporg'][ $args['slug'] ] ) ) {
		return new WP_Error( 'plugins_api_failed', 'Plugin not found.' );
	}
	return (object) $GLOBALS['wporg'][ $args['slug'] ];
}

function get_plugin_updates() {
	$stored = get_site_transient( 'update_plugins' );
	$out    = array();
	foreach ( (array) ( is_object( $stored ) ? $stored->response : array() ) as $file => $offer ) {
		if ( ! isset( $GLOBALS['plugins'][ $file ] ) ) {
			continue;
		}
		$obj               = new stdClass();
		$obj->Name         = $GLOBALS['plugins'][ $file ]['Name'];
		$obj->Version      = $GLOBALS['plugins'][ $file ]['Version'];
		$obj->update       = (object) $offer;
		$out[ $file ]      = $obj;
	}
	return $out;
}

function get_filesystem_method( $args = array(), $context = '', $allow_relaxed_file_ownership = false ) {
	return isset( $GLOBALS['filesystem_method'] ) ? $GLOBALS['filesystem_method'] : 'direct';
}

function wp_is_file_mod_allowed( $context ) {
	return ! empty( $GLOBALS['file_mods_allowed'] );
}

class WP_Ajax_Upgrader_Skin {
	public $result = null;
	private $messages = array();
	private $errors   = null;
	public function __construct( $args = array() ) {}
	public function get_upgrade_messages() {
		return $this->messages;
	}
	public function push( $message ) {
		$this->messages[] = $message;
	}
	public function get_errors() {
		return $this->errors instanceof WP_Error ? $this->errors : new WP_Error();
	}
	public function set_errors( $error ) {
		$this->errors = $error;
	}
}

class Plugin_Upgrader {
	public $skin;
	public $strings = array();
	public function __construct( $skin = null ) {
		$this->skin = $skin;
	}
	public function bulk_upgrade( $plugins, $args = array() ) {
		$out    = array();
		$stored = get_site_transient( 'update_plugins' );
		foreach ( (array) $plugins as $plugin ) {
			$offer = ( is_object( $stored ) && isset( $stored->response[ $plugin ] ) ) ? (array) $stored->response[ $plugin ] : null;
			if ( ! $offer || empty( $offer['new_version'] ) ) {
				$out[ $plugin ] = true; // "already up to date".
				continue;
			}
			if ( ! empty( $GLOBALS['upgrade_fails'][ $plugin ] ) ) {
				if ( isset( $GLOBALS['upgrade_writer'] ) && is_callable( $GLOBALS['upgrade_writer'] ) ) {
					call_user_func( $GLOBALS['upgrade_writer'], 'plugin', $plugin, $offer );
				}
				$out[ $plugin ] = new WP_Error( 'download_failed', 'Download failed.' );
				continue;
			}
			$GLOBALS['plugins'][ $plugin ]['Version'] = (string) $offer['new_version'];
			if ( isset( $GLOBALS['mangle_upgrade_version'] ) ) {
				$GLOBALS['plugins'][ $plugin ]['Version'] = (string) $GLOBALS['mangle_upgrade_version'];
			}
			if ( isset( $GLOBALS['upgrade_writer'] ) && is_callable( $GLOBALS['upgrade_writer'] ) ) {
				call_user_func( $GLOBALS['upgrade_writer'], 'plugin', $plugin, $offer );
			}
			// Real WP_Upgrader::run() result shape on success (not true).
			$out[ $plugin ] = array( 'source' => '/tmp/x/', 'destination' => '/wp-content/plugins/' . dirname( $plugin ) . '/', 'destination_name' => dirname( $plugin ), 'clear_destination' => true );
			if ( $this->skin && method_exists( $this->skin, 'push' ) ) {
				$this->skin->push( 'Unpacking the update for ' . $plugin . ' from https://downloads.wordpress.org/plugin/x.zip?key=SECRETVALUE' );
			}
		}
		return $out;
	}
	public function install( $package, $args = array() ) {
		$GLOBALS['install_calls'][] = $package;
		if ( ! empty( $GLOBALS['install_fails'] ) ) {
			return new WP_Error( 'download_failed', 'Download failed from https://downloads.wordpress.org/x.zip?key=SECRETVALUE' );
		}
		if ( ! empty( $GLOBALS['install_noop'] ) ) {
			return true;
		}
		$slug = preg_replace( '/\.[0-9.]+\.zip$|\.zip$/', '', basename( $package ) );
		$GLOBALS['plugins'][ $slug . '/' . $slug . '.php' ] = array( 'Name' => 'Installed ' . $slug, 'Version' => '2.0.1', 'RequiresPlugins' => '' );
		return true;
	}
	public function upgrade( $plugin ) {
		$out = $this->bulk_upgrade( array( $plugin ) );
		return isset( $out[ $plugin ] ) ? $out[ $plugin ] : false;
	}
}

/* ------------------------------------------------------------------ */
/* Rewrite / permalinks                                                */
/* ------------------------------------------------------------------ */

class WP_Rewrite {
	public $category_base     = '';
	public $tag_base          = '';
	public $permalink_structure = '';
	public function set_permalink_structure( $structure ) {
		$this->permalink_structure = $structure;
		update_option( 'permalink_structure', $structure );
	}
	public function flush_rules( $hard = true ) {
		$GLOBALS['flush_calls'][] = $hard;
		update_option( 'rewrite_rules', array( 'rule' => 'target' ) );
	}
}

$GLOBALS['wp_rewrite'] = new WP_Rewrite();

function flush_rewrite_rules( $hard = true ) {
	global $wp_rewrite;
	if ( is_object( $wp_rewrite ) ) {
		$wp_rewrite->flush_rules( $hard );
	}
}

/* ------------------------------------------------------------------ */
/* Posts, terms, URLs                                                  */
/* ------------------------------------------------------------------ */

function bt_mcp_test_add_post( $id, $fields = array() ) {
	$post = new stdClass();
	$post->ID          = (int) $id;
	$post->post_name   = isset( $fields['post_name'] ) ? $fields['post_name'] : 'post-' . $id;
	$post->post_title  = isset( $fields['post_title'] ) ? $fields['post_title'] : 'Post ' . $id;
	$post->post_date   = isset( $fields['post_date'] ) ? $fields['post_date'] : '2026-03-04 05:06:07';
	$post->post_author = isset( $fields['post_author'] ) ? (int) $fields['post_author'] : 1;
	$post->post_type   = isset( $fields['post_type'] ) ? $fields['post_type'] : 'post';
	$post->post_status = isset( $fields['post_status'] ) ? $fields['post_status'] : 'publish';
	$GLOBALS['posts'][ (int) $id ] = $post;
	return (int) $id;
}

function get_post( $post = null ) {
	$id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null;
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key = '', $single = false ) {
		$all  = isset( $GLOBALS['post_meta'][ (int) $id ] ) ? $GLOBALS['post_meta'][ (int) $id ] : array();
		if ( '' === $key ) {
			return $all;
		}
		$rows = isset( $all[ $key ] ) ? (array) $all[ $key ] : array();
		return $single ? ( $rows ? $rows[0] : '' ) : $rows;
	}
}

function get_posts( $args = array() ) {
	$type   = isset( $args['post_type'] ) ? $args['post_type'] : 'post';
	$status = isset( $args['post_status'] ) ? $args['post_status'] : 'publish';
	$limit  = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : -1;
	$out    = array();
	foreach ( $GLOBALS['posts'] as $post ) {
		if ( $post->post_type !== $type || $post->post_status !== $status ) {
			continue;
		}
		$out[] = 'ids' === ( isset( $args['fields'] ) ? $args['fields'] : '' ) ? (int) $post->ID : $post;
	}
	usort( $out, static function ( $a, $b ) {
		$ia = is_object( $a ) ? $a->ID : $a;
		$ib = is_object( $b ) ? $b->ID : $b;
		return $ib <=> $ia;
	} );
	return $limit > 0 ? array_slice( $out, 0, $limit ) : $out;
}

function get_post_types( $args = array(), $output = 'names' ) {
	$all = array( 'post', 'page', 'book', 'wp_block' );
	if ( ! empty( $args['public'] ) ) {
		$all = array( 'post', 'page', 'book' );
	}
	return 'names' === $output ? array_combine( $all, $all ) : array();
}

function home_url( $path = '' ) {
	return 'https://example.test' . ( '' === $path ? '' : '/' . ltrim( (string) $path, '/' ) );
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'http://example.test/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value = null, $url = null ) {
		if ( is_array( $key ) ) {
			$url = (string) $value;
			foreach ( $key as $k => $v ) {
				$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
			}
			return $url;
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . rawurlencode( (string) $value );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		if ( ! isset( $GLOBALS['probes'] ) ) {
			$GLOBALS['probes'] = array();
		}
		$GLOBALS['probes'][] = array( 'url' => $url, 'args' => $args );
		if ( isset( $GLOBALS['remote_get_handler'] ) && is_callable( $GLOBALS['remote_get_handler'] ) ) {
			return call_user_func( $GLOBALS['remote_get_handler'], $url, $args );
		}
		if ( ! empty( $GLOBALS['probe_sequence'] ) ) {
			$next = array_shift( $GLOBALS['probe_sequence'] );
			if ( 'unknown' === $next ) {
				return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			}
			if ( 'failed' === $next ) {
				return array( 'response' => array( 'code' => 503 ), 'body' => 'down' );
			}
			if ( 'empty' === $next ) {
				return array( 'response' => array( 'code' => 200 ), 'body' => '<html><body></body></html>' );
			}
			return array( 'response' => array( 'code' => 200 ), 'body' => '<html>ok</html>' );
		}
		if ( ! empty( $GLOBALS['probe_transport_fail'] ) ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		}
		if ( ! empty( $GLOBALS['probe_force_status'] ) ) {
			return array( 'response' => array( 'code' => (int) $GLOBALS['probe_force_status'] ), 'body' => 'forced' );
		}
		if ( ! empty( $GLOBALS['cs_table'] ) ) {
			foreach ( $GLOBALS['cs_table'] as $row ) {
				if ( 1 === (int) $row['active'] && false !== strpos( (string) $row['code'], 'BREAKS_SITE' ) ) {
					if ( false !== strpos( (string) $row['code'], 'CRITICAL_200' ) ) {
						return array( 'response' => array( 'code' => 200 ), 'body' => '<p>There has been a critical error on this website.</p>' );
					}
					return array( 'response' => array( 'code' => 500 ), 'body' => 'There has been a critical error on this website.' );
				}
			}
		}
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

function get_permalink( $post = null ) {
	$id   = is_object( $post ) ? (int) $post->ID : (int) $post;
	$p    = get_post( $id );
	$name = $p ? $p->post_name : '';
	$structure = (string) get_option( 'permalink_structure', '' );
	if ( '' === $structure ) {
		return 'https://example.test/?p=' . $id;
	}
	return 'https://example.test' . str_replace( '%postname%', $name, $structure );
}

function get_the_category( $id = 0 ) {
	$out = array();
	foreach ( (array) ( isset( $GLOBALS['post_terms'][ (int) $id ] ) ? $GLOBALS['post_terms'][ (int) $id ] : array() ) as $slug => $term_id ) {
		$obj          = new stdClass();
		$obj->slug    = $slug;
		$obj->term_id = (int) $term_id;
		$out[]        = $obj;
	}
	return $out;
}

function get_the_author_meta( $field, $user_id = 0 ) {
	$user = get_userdata( (int) $user_id );
	if ( ! $user ) {
		return '';
	}
	return isset( $user->$field ) ? (string) $user->$field : '';
}

/* ------------------------------------------------------------------ */
/* Minimal REST surface (route shape + in-process dispatch)            */
/* ------------------------------------------------------------------ */

class WP_REST_Request {
	private $method;
	private $route;
	private $params = array();
	public function __construct( $method = 'GET', $route = '' ) {
		$this->method = strtoupper( (string) $method );
		$this->route  = (string) $route;
	}
	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}
	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
	public function get_params() {
		return $this->params;
	}
	public function get_method() {
		return $this->method;
	}
	public function get_route() {
		return $this->route;
	}
}

class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = (int) $status;
	}
	public function get_data() {
		return $this->data;
	}
	public function get_status() {
		return $this->status;
	}
}

class BT_MCP_Test_REST_Server {
	public function get_routes() {
		return array(
			'/wp/v2'          => array(),
			'/wp/v2/posts'    => array(),
			'/wp/v2/posts/(?P<id>[\d]+)' => array(),
			'/wp/v2/users'    => array(),
			'/wp/v2/users/(?P<id>[\d]+)' => array(),
			'/wp/v2/users/(?P<user_id>[\d]+)/application-passwords' => array(),
			'/wp/v2/settings' => array(),
			'/wp/v2/media'    => array(),
			'/wc/v3/orders'   => array(),
		);
	}
}

function rest_get_server() {
	return new BT_MCP_Test_REST_Server();
}

function rest_do_request( $request ) {
	$route = $request->get_route();
	if ( '/wp/v2/posts' === $route && 'POST' === $request->get_method() ) {
		$id = bt_mcp_test_add_post( 900, array( 'post_name' => 'new-post' ) );
		return new WP_REST_Response( array( 'id' => $id, 'title' => 'Hello' ), 201 );
	}
	if ( preg_match( '#^/wp/v2/posts/(\d+)$#', $route, $m ) && 'GET' === $request->get_method() ) {
		return new WP_REST_Response( array( 'id' => (int) $m[1], 'title' => 'Hello' ), 200 );
	}
	if ( '/wp/v2/settings' === $route && 'GET' === $request->get_method() ) {
		return new WP_REST_Response( array( 'title' => get_option( 'blogname' ) ), 200 );
	}
	return new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
}
