<?php
/**
 * Abilities bridge harness stubs (php-wasm 8.3), loaded after b9-stubs.php.
 *
 * Adds what core's Abilities API classes (copied verbatim from WordPress
 * 7.1.3 into wp-core-7.1.3/) need and b9-stubs.php does not model: a real
 * action table (b9's do_action/add_action delegate here once
 * $GLOBALS['stub_hooks_live'] is true), did_action/doing_action,
 * remove_action, __(), wp_parse_args() and a recording _doing_it_wrong().
 *
 * Filters stay b9's model: one callback per tag in $GLOBALS['filters'],
 * which is how the tests install a wp_pre_execute_ability short circuit or a
 * wp_ability_permission_result override.
 */

$GLOBALS['stub_hooks_live']    = true;
$GLOBALS['stub_actions']       = array();
$GLOBALS['stub_did']           = array();
$GLOBALS['stub_doing']         = array();
$GLOBALS['doing_it_wrong']     = array();
$GLOBALS['stub_action_log']    = array();

/**
 * Live add_action (b9's add_action delegates here).
 *
 * @param string   $tag      Hook.
 * @param callable $callback Callback.
 * @param int      $priority Priority.
 * @param int      $args     Accepted args.
 * @return bool
 */
function abilities_stub_add_action( $tag, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['stub_actions'][ $tag ][ (int) $priority ][] = array( $callback, (int) $args );
	ksort( $GLOBALS['stub_actions'][ $tag ] );
	return true;
}

/**
 * Live do_action (b9's do_action delegates here).
 *
 * @param string $tag  Hook.
 * @param array  $args Arguments.
 * @return null
 */
function abilities_stub_do_action( $tag, $args ) {
	$GLOBALS['stub_did'][ $tag ]   = isset( $GLOBALS['stub_did'][ $tag ] ) ? $GLOBALS['stub_did'][ $tag ] + 1 : 1;
	$GLOBALS['stub_action_log'][]  = $tag;
	$GLOBALS['stub_doing'][]       = $tag;
	try {
		$byprio = isset( $GLOBALS['stub_actions'][ $tag ] ) ? $GLOBALS['stub_actions'][ $tag ] : array();
		foreach ( $byprio as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				call_user_func_array( $cb[0], array_slice( $args, 0, max( 0, $cb[1] ) ) );
			}
		}
	} finally {
		array_pop( $GLOBALS['stub_doing'] );
	}
	return null;
}

function remove_action( $tag, $callback, $priority = 10 ) {
	if ( ! isset( $GLOBALS['stub_actions'][ $tag ][ (int) $priority ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['stub_actions'][ $tag ][ (int) $priority ] as $i => $cb ) {
		if ( $cb[0] === $callback ) {
			unset( $GLOBALS['stub_actions'][ $tag ][ (int) $priority ][ $i ] );
			return true;
		}
	}
	return false;
}

/** Callbacks registered on a hook (tests count leftovers). */
function abilities_stub_action_count( $tag ) {
	$n = 0;
	foreach ( isset( $GLOBALS['stub_actions'][ $tag ] ) ? $GLOBALS['stub_actions'][ $tag ] : array() as $callbacks ) {
		$n += count( $callbacks );
	}
	return $n;
}

function did_action( $tag ) {
	return isset( $GLOBALS['stub_did'][ $tag ] ) ? (int) $GLOBALS['stub_did'][ $tag ] : 0;
}

function doing_action( $tag = null ) {
	if ( null === $tag ) {
		return ! empty( $GLOBALS['stub_doing'] );
	}
	return in_array( $tag, $GLOBALS['stub_doing'], true );
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function number_format_i18n( $number, $decimals = 0 ) {
	return number_format( (float) $number, (int) $decimals );
}

// WordPress core polyfills array_all() on PHP below 8.4 (wp-includes/compat.php);
// core's rest_validate_value_from_schema() calls it for object schemas.
if ( ! function_exists( 'array_all' ) ) {
	function array_all( $array, $callback ) {
		foreach ( (array) $array as $key => $value ) {
			if ( ! $callback( $value, $key ) ) {
				return false;
			}
		}
		return true;
	}
}

// WordPress ships compat shims for these (wp-includes/compat.php) when the
// mbstring extension is missing; this php-wasm build has mbstring, so the
// shims only guard against a build that does not.
if ( ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $str, $encoding = null ) {
		return (int) preg_match_all( '/./us', (string) $str );
	}
}
if ( ! function_exists( 'mb_substr' ) ) {
	function mb_substr( $str, $start, $length = null, $encoding = null ) {
		preg_match_all( '/./us', (string) $str, $m );
		return implode( '', array_slice( $m[0], (int) $start, null === $length ? null : (int) $length ) );
	}
}

function wp_parse_args( $args, $defaults = array() ) {
	if ( is_object( $args ) ) {
		$parsed = get_object_vars( $args );
	} elseif ( is_array( $args ) ) {
		$parsed = &$args;
	} else {
		parse_str( (string) $args, $parsed );
	}
	if ( is_array( $defaults ) && $defaults ) {
		return array_merge( $defaults, $parsed );
	}
	return $parsed;
}

function _doing_it_wrong( $function_name, $message, $version ) {
	$GLOBALS['doing_it_wrong'][] = array( (string) $function_name, wp_strip_all_tags( (string) $message ) );
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['mail'][] = array( $to, $subject );
		return true;
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
	function rest_get_authenticated_app_password() {
		return isset( $GLOBALS['authenticated_app_password'] ) ? $GLOBALS['authenticated_app_password'] : null;
	}
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $tag, $callback = false ) {
		return isset( $GLOBALS['filters'][ $tag ] );
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( $action, $field = '_wpnonce' ) {
		$GLOBALS['nonce_checked'] = $action;
		return 1;
	}
}
if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['settings_errors'][] = array( $code, $type, $message );
	}
}

$GLOBALS['stub_nf_forms'] = array();

if ( ! class_exists( 'BT_MCP_Stub_NF_Action' ) ) {
	class BT_MCP_Stub_NF_Action {
		private $id;
		private $settings;
		public function __construct( $id, $settings ) {
			$this->id       = (int) $id;
			$this->settings = is_array( $settings ) ? $settings : array();
		}
		public function get_id() {
			return $this->id;
		}
		public function get_settings() {
			return $this->settings;
		}
		public function get_setting( $key ) {
			return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : null;
		}
	}
	class BT_MCP_Stub_NF_Form_Model {
		private $id;
		public function __construct( $id ) {
			$this->id = (int) $id;
		}
		public function get_id() {
			return $this->id;
		}
	}
	class BT_MCP_Stub_NF_Form_Factory {
		private $form_id;
		public function __construct( $form_id ) {
			$this->form_id = (int) $form_id;
		}
		public function get() {
			if ( ! empty( $GLOBALS['stub_nf_throw'] ) ) {
				throw new RuntimeException( 'simulated NF read failure' );
			}
			return isset( $GLOBALS['stub_nf_forms'][ $this->form_id ] )
				? new BT_MCP_Stub_NF_Form_Model( $this->form_id )
				: new BT_MCP_Stub_NF_Form_Model( 0 );
		}
		public function get_actions() {
			if ( ! empty( $GLOBALS['stub_nf_throw'] ) ) {
				throw new RuntimeException( 'simulated NF read failure' );
			}
			if ( ! isset( $GLOBALS['stub_nf_forms'][ $this->form_id ] ) ) {
				return array();
			}
			$out = array();
			foreach ( $GLOBALS['stub_nf_forms'][ $this->form_id ] as $aid => $settings ) {
				$out[] = new BT_MCP_Stub_NF_Action( $aid, $settings );
			}
			return $out;
		}
		public function get_action( $action_id ) {
			if ( ! empty( $GLOBALS['stub_nf_throw'] ) ) {
				throw new RuntimeException( 'simulated NF read failure' );
			}
			$action_id = (int) $action_id;
			if ( ! isset( $GLOBALS['stub_nf_forms'][ $this->form_id ][ $action_id ] ) ) {
				return new BT_MCP_Stub_NF_Action( 0, array() );
			}
			return new BT_MCP_Stub_NF_Action( $action_id, $GLOBALS['stub_nf_forms'][ $this->form_id ][ $action_id ] );
		}
	}
	class BT_MCP_Stub_NF_Root {
		public function form( $form_id = '' ) {
			return new BT_MCP_Stub_NF_Form_Factory( (int) $form_id );
		}
	}
}

if ( ! function_exists( 'Ninja_Forms' ) ) {
	function Ninja_Forms() {
		return new BT_MCP_Stub_NF_Root();
	}
}

/**
 * Reset per-test state, keeping the abilities registry (a per-request
 * singleton in core, as here).
 */
function abilities_reset() {
	bt_mcp_test_reset();
	$GLOBALS['filters']        = array();
	$GLOBALS['doing_it_wrong'] = array();
	$GLOBALS['mail']           = array();
	$GLOBALS['wp_version']     = '7.1.3';
	$GLOBALS['authenticated_app_password'] = null;
	$GLOBALS['app_passwords']  = array();
	$GLOBALS['stub_nf_forms']  = array();
	$GLOBALS['stub_nf_throw']  = false;
	unset( $GLOBALS['options']['bt_mcp_abilities_bridge'] );
	if ( class_exists( 'BT_MCP_Server' ) && method_exists( 'BT_MCP_Server', 'reset_request_state' ) ) {
		BT_MCP_Server::reset_request_state();
	}
}
