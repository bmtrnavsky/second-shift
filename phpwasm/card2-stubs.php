<?php
/**
 * Card 2 stubs: layered on b9-stubs.php and smart-stubs.php, with the
 * WordPress core Abilities API classes loaded separately by card2-runner.
 *
 * Adds a real filter callback stack (priorities, accepted args, removal),
 * get_users() for the mail hold's administrator lookup, and a reset helper.
 */

$GLOBALS['stub_filter_hooks'] = true;
$GLOBALS['wp_filter']         = array();
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

class BT_MCP_Test_Hook {
	public $callbacks = array();
}

function bt_mcp_stub_add_filter( $tag, $callback, $priority = 10, $args = 1 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $tag ] ) ) {
		$GLOBALS['wp_filter'][ $tag ] = new BT_MCP_Test_Hook();
	}
	$hook = $GLOBALS['wp_filter'][ $tag ];
	$hook->callbacks[ (int) $priority ][] = array( 'function' => $callback, 'accepted_args' => (int) $args );
	ksort( $hook->callbacks );
	return true;
}

function bt_mcp_stub_remove_filter( $tag, $callback, $priority = 10 ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $tag ] ) ) {
		return false;
	}
	$hook = $GLOBALS['wp_filter'][ $tag ];
	$p    = (int) $priority;
	if ( empty( $hook->callbacks[ $p ] ) ) {
		return false;
	}
	foreach ( $hook->callbacks[ $p ] as $i => $entry ) {
		if ( $entry['function'] === $callback ) {
			unset( $hook->callbacks[ $p ][ $i ] );
			return true;
		}
	}
	return false;
}

function bt_mcp_stub_apply_filters( $tag, $value, $rest ) {
	if ( ! isset( $GLOBALS['wp_filter'][ $tag ] ) ) {
		return $value;
	}
	$hook = $GLOBALS['wp_filter'][ $tag ];
	$keys = array_keys( $hook->callbacks );
	foreach ( $keys as $priority ) {
		if ( empty( $hook->callbacks[ $priority ] ) ) {
			continue;
		}
		$entries = $hook->callbacks[ $priority ];
		foreach ( $entries as $entry ) {
			$args = array_merge( array( $value ), array_slice( $rest, 0, max( 0, (int) $entry['accepted_args'] - 1 ) ) );
			$value = call_user_func_array( $entry['function'], $args );
		}
	}
	return $value;
}

function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr__( $text, $domain = 'default' ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

function get_users( $args = array() ) {
	$args  = (array) $args;
	$users = array_values( $GLOBALS['users'] );
	if ( ! empty( $args['role'] ) ) {
		$role  = (string) $args['role'];
		$users = array_values( array_filter( $users, static function ( $u ) use ( $role ) {
			return in_array( $role, (array) $u->roles, true );
		} ) );
	}
	return $users;
}

function card2_reset() {
	if ( class_exists( 'BT_MCP_Mail_Hold' ) ) {
		BT_MCP_Mail_Hold::reset();
	}
	smart_reset();
	$GLOBALS['filters']       = array();
	$GLOBALS['wp_filter']     = array();
	$GLOBALS['stub_filter_hooks'] = true;
	$GLOBALS['mail']          = array();
	$GLOBALS['sr_mail']       = array();
	$GLOBALS['helper_ran']    = array();
	unset( $GLOBALS['options']['bt_mcp_extra_switches'] );
	unset( $GLOBALS['options']['bt_mcp_ability_policy'] );
	unset( $GLOBALS['options']['bt_mcp_abilities_bridge'] );
}
