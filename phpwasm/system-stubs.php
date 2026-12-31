<?php
/**
 * WordPress stubs for the B7 cache + diagnostics handlers, run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough core surface to execute the real handler
 * code, plus models of the four behaviours these tools depend on — the cron
 * array and its reschedule/unschedule semantics, the action registry LiteSpeed
 * purges through, the options table, and a filesystem under /tmp/wp so the
 * error-log allowlist can be exercised against a real file outside the roots.
 */

define( 'ABSPATH', '/tmp/wp/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'BT_MCP_VERSION', '0.1.0' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

@mkdir( WP_CONTENT_DIR, 0777, true );
@mkdir( ABSPATH . 'wp-admin/includes', 0777, true );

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

class BT_MCP_Capabilities {
	public static function admin_user_id() {
		return (int) $GLOBALS['admin_id'];
	}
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
}

class BT_MCP_Audit {
	public static function table() {
		return 'wp_bt_mcp_audit';
	}
	private static function match( $filters ) {
		$out = array();
		foreach ( $GLOBALS['audit_rows'] as $row ) {
			if ( isset( $filters['user_id'] ) && (int) $row['user_id'] !== (int) $filters['user_id'] ) {
				continue;
			}
			if ( isset( $filters['tool_name'] ) && $row['tool_name'] !== $filters['tool_name'] ) {
				continue;
			}
			if ( isset( $filters['result'] ) && $row['result'] !== $filters['result'] ) {
				continue;
			}
			if ( isset( $filters['since'] ) && $row['logged_at'] < $filters['since'] ) {
				continue;
			}
			if ( isset( $filters['until'] ) && $row['logged_at'] > $filters['until'] ) {
				continue;
			}
			if ( isset( $filters['before_id'] ) && (int) $row['id'] > (int) $filters['before_id'] ) {
				continue;
			}
			$out[] = $row;
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['id'] <=> $a['id'];
			}
		);
		return $out;
	}
	public static function query( $filters, $limit = 50, $offset = 0 ) {
		return array_slice( self::match( $filters ), (int) $offset, (int) $limit );
	}
	public static function count( $filters ) {
		return count( self::match( $filters ) );
	}
	public static function max_id() {
		$max = 0;
		foreach ( $GLOBALS['audit_rows'] as $row ) {
			$max = max( $max, (int) $row['id'] );
		}
		return $max;
	}
	public static function recent( $limit = 100 ) {
		$rows = self::match( array() );
		return array_slice( $rows, 0, (int) $limit );
	}
}

class BT_MCP_Registry {
	public static function handler_map() {
		return $GLOBALS['handler_map'];
	}
}

class BT_MCP_Test_WPDB {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[dsf]/',
			static function ( $m ) use ( &$i, $args ) {
				$value = array_key_exists( $i, $args ) ? $args[ $i ] : '';
				$i++;
				if ( '%d' === $m[0] ) {
					return (string) (int) $value;
				}
				if ( '%f' === $m[0] ) {
					return (string) (float) $value;
				}
				return "'" . str_replace( "'", "\\'", (string) $value ) . "'";
			},
			$query
		);
	}
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'SHOW TABLES LIKE' ) ) {
			return $GLOBALS['audit_table_exists'] ? 'wp_bt_mcp_audit' : null;
		}
		if ( false !== strpos( $query, 'COUNT(*)' ) ) {
			return count( $GLOBALS['audit_rows'] );
		}
		if ( false !== strpos( $query, 'MAX(id)' ) ) {
			return BT_MCP_Audit::max_id();
		}
		return null;
	}
	public function get_results( $query, $mode = null ) {
		return array();
	}
}

class WP_Site_Health {
	private static $instance = null;
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}
	public function get_tests() {
		return array(
			'direct' => array(
				'wp_version' => array(
					'label' => 'WordPress version',
					'test'  => 'wordpress_version',
				),
				'php_version' => array(
					'label' => 'PHP version',
					'test'  => 'php_version',
				),
				'session'    => array(
					'label'     => 'Browser session',
					'test'      => 'https_status',
					'skip_cron' => true,
				),
				'missing'    => array(
					'label' => 'No runner',
					'test'  => 'not_a_real_test',
				),
			),
			'async'  => array(
				'loopback' => array(
					'label'             => 'Loopback',
					'async_direct_test' => array( $this, 'get_test_loopback' ),
				),
				'dotorg'   => array(
					'label'             => 'WordPress.org',
					'async_direct_test' => array( $this, 'get_test_dotorg' ),
				),
			),
		);
	}
	public function get_test_wordpress_version() {
		return array(
			'status'      => 'good',
			'label'       => 'WordPress version',
			'badge'       => array( 'label' => 'Performance' ),
			'description' => '<p>You have <strong>6.8</strong>.</p>',
			'actions'     => '',
		);
	}
	public function get_test_php_version() {
		return array(
			'status'      => 'recommended',
			'label'       => 'PHP version',
			'badge'       => array(),
			'description' => '<p>PHP 8.3</p>',
			'actions'     => '<a href="#">Update</a>',
		);
	}
	public function perform_test( $test ) {
		$spec = isset( $test['test'] ) ? $test['test'] : null;
		if ( is_string( $spec ) ) {
			$method = 'get_test_' . $spec;
			if ( method_exists( $this, $method ) ) {
				return $this->$method();
			}
			return new WP_Error( 'no_runner', 'no runner' );
		}
		if ( is_callable( $spec ) ) {
			return call_user_func( $spec );
		}
		if ( isset( $test['async_direct_test'] ) && is_callable( $test['async_direct_test'] ) ) {
			return call_user_func( $test['async_direct_test'] );
		}
		return new WP_Error( 'no_runner', 'no runner' );
	}
	public function get_test_loopback() {
		$GLOBALS['async_calls']++;
		return array(
			'status'      => 'critical',
			'label'       => 'Loopback',
			'description' => '<p>Loopback failed</p>',
		);
	}
	public function get_test_dotorg() {
		$GLOBALS['async_calls']++;
		return new WP_Error( 'dotorg', 'WordPress.org unreachable' );
	}
}

/* ------------------------------------------------------------------ state */

$GLOBALS['options']              = array();
$GLOBALS['gate_calls']           = array();
$GLOBALS['gate_deny']            = array();
$GLOBALS['dangerous']            = array( 'wp_run_cron_event' );
$GLOBALS['user_id']              = 1;
$GLOBALS['admin_id']             = 1;
$GLOBALS['caps']                 = array( 'read' => true, 'manage_options' => true, 'manage_network_options' => true, 'read_post' => true );
$GLOBALS['caps_denied']          = array();
$GLOBALS['cap_calls']            = array();
$GLOBALS['super_admin']          = true;
$GLOBALS['multisite']            = false;
$GLOBALS['home']                 = 'https://example.test/';
$GLOBALS['actions']              = array();
$GLOBALS['fired']                = array();
$GLOBALS['filters']              = array();
$GLOBALS['cron']                 = array();
$GLOBALS['reschedule_fail']      = false;
$GLOBALS['unschedule_fail']      = false;
$GLOBALS['ext_object_cache']     = true;
$GLOBALS['object_flush_ok']      = true;
$GLOBALS['flush_calls']          = 0;
$GLOBALS['posts']                = array();
$GLOBALS['permalinks']           = array();
$GLOBALS['archives']             = array();
$GLOBALS['taxonomies']           = array();
$GLOBALS['terms']                = array();
$GLOBALS['term_links']           = array();
$GLOBALS['audit_rows']           = array();
$GLOBALS['audit_table_exists']   = true;
$GLOBALS['handler_map']          = array( 'wp_clear_cache' => 'x.php' );
$GLOBALS['catalog']              = array(
	'wp_clear_cache'      => array( 'domain' => 'cache', 'dangerous' => false ),
	'wp_run_cron_event'   => array( 'domain' => 'system', 'dangerous' => true ),
	'wp_audit_list'       => array( 'domain' => 'audit', 'dangerous' => false ),
	'wp_get_skill'        => array( 'domain' => 'meta-tools', 'dangerous' => false ),
);
$GLOBALS['async_calls']          = 0;
$GLOBALS['probe_response']       = null;
$GLOBALS['probe_error']          = null;
$GLOBALS['probe_calls']          = 0;
$GLOBALS['passes']               = 0;
$GLOBALS['fails']                = 0;

$GLOBALS['wpdb'] = new BT_MCP_Test_WPDB();

/* ---------------------------------------------------------------- helpers */

function absint( $n ) {
	return abs( (int) $n );
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_text_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function sanitize_textarea_field( $text ) {
	return trim( strip_tags( (string) $text ) );
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value );
}

function esc_url_raw( $url ) {
	return (string) $url;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

function home_url( $path = '/' ) {
	return rtrim( $GLOBALS['home'], '/' ) . '/' . ltrim( (string) $path, '/' );
}

function rest_url( $path = '' ) {
	return rtrim( $GLOBALS['home'], '/' ) . '/wp-json/' . ltrim( (string) $path, '/' );
}

function get_bloginfo( $what = '' ) {
	return 'version' === $what ? '6.8' : 'Test Site';
}

function get_locale() {
	return 'en_US';
}

function current_time( $type = 'mysql' ) {
	return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
}

function wp_strip_all_tags( $text ) {
	return strip_tags( (string) $text );
}

function wp_check_invalid_utf8( $text, $strip = false ) {
	return (string) $text;
}

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	if ( ! empty( $GLOBALS['option_write_fail'] ) && in_array( $name, $GLOBALS['option_write_fail'], true ) ) {
		return false;
	}
	$unchanged = array_key_exists( $name, $GLOBALS['options'] ) && $GLOBALS['options'][ $name ] === $value;
	$GLOBALS['options'][ $name ] = $value;
	return ! $unchanged;
}

function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
	if ( array_key_exists( $name, $GLOBALS['options'] ) ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	return true;
}

function delete_option( $name ) {
	$had = array_key_exists( $name, $GLOBALS['options'] );
	unset( $GLOBALS['options'][ $name ] );
	return $had;
}

function is_user_logged_in() {
	return (int) $GLOBALS['user_id'] > 0;
}

function get_current_user_id() {
	return (int) $GLOBALS['user_id'];
}

function wp_set_current_user( $id ) {
	$GLOBALS['user_id'] = (int) $id;
}

function current_user_can( $cap, $object_id = null ) {
	$key = null === $object_id ? (string) $cap : $cap . ':' . (int) $object_id;
	$GLOBALS['cap_calls'][] = $key;
	if ( in_array( $key, $GLOBALS['caps_denied'], true ) ) {
		return false;
	}
	return ! empty( $GLOBALS['caps'][ $cap ] ) || ! empty( $GLOBALS['caps'][ $key ] );
}

function is_multisite() {
	return (bool) $GLOBALS['multisite'];
}

function is_super_admin( $user_id = false ) {
	return (bool) $GLOBALS['super_admin'];
}

function get_current_blog_id() {
	return 1;
}

function apply_filters( $hook, $value ) {
	if ( array_key_exists( $hook, $GLOBALS['filters'] ) ) {
		return $GLOBALS['filters'][ $hook ];
	}
	return $value;
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $hook ][ $priority ][] = $callback;
	return true;
}

function remove_filter( $hook, $callback, $priority = 10 ) {
	if ( isset( $GLOBALS['actions'][ $hook ][ $priority ] ) ) {
		foreach ( $GLOBALS['actions'][ $hook ][ $priority ] as $i => $existing ) {
			if ( $existing === $callback ) {
				unset( $GLOBALS['actions'][ $hook ][ $priority ][ $i ] );
			}
		}
	}
	return true;
}

function has_action( $hook, $callback = false ) {
	if ( empty( $GLOBALS['actions'][ $hook ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['actions'][ $hook ] as $priority => $callbacks ) {
		if ( $callbacks ) {
			return $priority;
		}
	}
	return false;
}

function do_action( $hook, ...$args ) {
	$GLOBALS['fired'][] = array( 'hook' => $hook, 'args' => $args );
	if ( empty( $GLOBALS['actions'][ $hook ] ) ) {
		return;
	}
	foreach ( $GLOBALS['actions'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback, $args );
		}
	}
}

function do_action_ref_array( $hook, $args ) {
	do_action( $hook, ...array_values( (array) $args ) );
}

function __return_true() {
	return true;
}

function wp_get_schedules() {
	return array(
		'hourly' => array(
			'interval' => 3600,
			'display'  => 'Once Hourly',
		),
		'daily'  => array(
			'interval' => 86400,
			'display'  => 'Once Daily',
		),
	);
}

function _get_cron_array() {
	return $GLOBALS['cron'];
}

function wp_reschedule_event( $timestamp, $schedule, $hook, $args = array(), $wp_error = false ) {
	if ( $GLOBALS['reschedule_fail'] ) {
		return $wp_error ? new WP_Error( 'reschedule_failed', 'stub reschedule failure' ) : false;
	}
	$schedules = wp_get_schedules();
	$interval  = isset( $schedules[ $schedule ]['interval'] ) ? (int) $schedules[ $schedule ]['interval'] : 3600;
	$next      = (int) $timestamp + $interval;
	$GLOBALS['cron'][ $next ][ $hook ][ md5( serialize( $args ) ) ] = array(
		'schedule' => $schedule,
		'args'     => $args,
		'interval' => $interval,
	);
	return true;
}

function wp_unschedule_event( $timestamp, $hook, $args = array(), $wp_error = false ) {
	if ( $GLOBALS['unschedule_fail'] ) {
		return $wp_error ? new WP_Error( 'unschedule_failed', 'stub unschedule failure' ) : false;
	}
	$key = md5( serialize( $args ) );
	if ( isset( $GLOBALS['cron'][ $timestamp ][ $hook ][ $key ] ) ) {
		unset( $GLOBALS['cron'][ $timestamp ][ $hook ][ $key ] );
		if ( empty( $GLOBALS['cron'][ $timestamp ][ $hook ] ) ) {
			unset( $GLOBALS['cron'][ $timestamp ][ $hook ] );
		}
		return true;
	}
	return false;
}

function wp_using_ext_object_cache() {
	return (bool) $GLOBALS['ext_object_cache'];
}

function wp_cache_flush() {
	$GLOBALS['flush_calls']++;
	return (bool) $GLOBALS['object_flush_ok'];
}

class BT_MCP_Test_Post {
	public $ID = 0;
	public $post_type = 'post';
	public $post_status = 'publish';
	public $post_name = '';
	public $post_title = '';
	public function __construct( $id, $data = array() ) {
		$this->ID = (int) $id;
		foreach ( $data as $key => $value ) {
			$this->$key = $value;
		}
	}
}

function get_post( $id ) {
	return isset( $GLOBALS['posts'][ (int) $id ] ) ? $GLOBALS['posts'][ (int) $id ] : null;
}

function get_permalink( $post ) {
	$id = is_object( $post ) ? (int) $post->ID : (int) $post;
	return isset( $GLOBALS['permalinks'][ $id ] ) ? $GLOBALS['permalinks'][ $id ] : '';
}

function get_post_type_archive_link( $type ) {
	return isset( $GLOBALS['archives'][ $type ] ) ? $GLOBALS['archives'][ $type ] : false;
}

function get_object_taxonomies( $type, $output = 'names' ) {
	return isset( $GLOBALS['taxonomies'][ $type ] ) ? $GLOBALS['taxonomies'][ $type ] : array();
}

function get_taxonomy( $taxonomy ) {
	$object = new stdClass();
	$object->name              = $taxonomy;
	$object->publicly_queryable = true;
	return $object;
}

function get_the_terms( $post, $taxonomy ) {
	return isset( $GLOBALS['terms'][ (int) $post->ID ][ $taxonomy ] ) ? $GLOBALS['terms'][ (int) $post->ID ][ $taxonomy ] : array();
}

function get_term_link( $term ) {
	return isset( $GLOBALS['term_links'][ $term->term_id ] ) ? $GLOBALS['term_links'][ $term->term_id ] : new WP_Error( 'bad_term', 'no link' );
}

function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['probe_calls']++;
	if ( null !== $GLOBALS['probe_error'] ) {
		return new WP_Error( 'http_request_failed', $GLOBALS['probe_error'] );
	}
	return $GLOBALS['probe_response'];
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? (string) $response['body'] : '';
}

function bt_mcp_get_tool_catalog() {
	return $GLOBALS['catalog'];
}

/* ------------------------------------------------------------------ reset */

function harness_reset() {
	$GLOBALS['gate_calls']         = array();
	$GLOBALS['gate_deny']          = array();
	$GLOBALS['caps']               = array( 'read' => true, 'manage_options' => true, 'manage_network_options' => true, 'read_post' => true );
	$GLOBALS['caps_denied']        = array();
	$GLOBALS['cap_calls']          = array();
	$GLOBALS['user_id']            = 1;
	$GLOBALS['admin_id']           = 1;
	$GLOBALS['super_admin']        = true;
	$GLOBALS['multisite']          = false;
	$GLOBALS['fired']              = array();
	$GLOBALS['flush_calls']        = 0;
	$GLOBALS['object_flush_ok']    = true;
	$GLOBALS['ext_object_cache']   = true;
	$GLOBALS['reschedule_fail']    = false;
	$GLOBALS['unschedule_fail']    = false;
	$GLOBALS['option_write_fail']  = array();
	$GLOBALS['async_calls']        = 0;
	$GLOBALS['probe_response']     = null;
	$GLOBALS['probe_error']        = null;
	$GLOBALS['probe_calls']        = 0;
	$GLOBALS['actions']            = array();
	$GLOBALS['filters']            = array();
	$GLOBALS['cron']               = array();
	$GLOBALS['options']            = array(
		'home'                 => 'https://example.test/',
		'permalink_structure'  => '/%postname%/',
		'page_for_posts'       => 0,
		'show_on_front'        => 'posts',
	);
	$GLOBALS['posts']              = array();
	$GLOBALS['permalinks']         = array();
	$GLOBALS['archives']           = array();
	$GLOBALS['taxonomies']         = array();
	$GLOBALS['terms']              = array();
	$GLOBALS['term_links']         = array();
	$GLOBALS['audit_rows']         = array();
	$GLOBALS['audit_table_exists'] = true;
	$GLOBALS['home']               = 'https://example.test/';
}
