<?php
/**
 * Extra owner switches that skip one extra check: customer email,
 * snippet email, snippet file writes and running clean PHP/JS snippets
 * without asking in Smart. Every switch starts off and a missing or
 * unreadable stored value counts as off.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Mail_File_Switches {

	const OPTION = 'bt_mcp_extra_switches';

	/**
	 * Every switch key. run_php_js ("Run PHP and JavaScript without asking")
	 * skips only the Smart wait for clean PHP/JS snippets; it never applies
	 * after outside content. snippet_tools_off turns the agent's snippet
	 * tools off in every mode; snippets already running keep working.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array( 'customer_email', 'snippet_email', 'snippet_files', 'run_php_js', 'snippet_tools_off' );
	}

	/**
	 * Current switch values. Unknown keys and malformed rows are ignored,
	 * so they read as off.
	 *
	 * @return array<string,bool>
	 */
	public static function all() {
		$raw = get_option( self::OPTION, null );
		$out = array_fill_keys( self::keys(), false );
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( self::keys() as $key ) {
			$value      = isset( $raw[ $key ] ) ? $raw[ $key ] : false;
			$out[ $key ] = ( true === $value || 1 === $value || '1' === $value );
		}
		return $out;
	}

	/**
	 * Whether one switch is on.
	 *
	 * @param string $key Switch key.
	 * @return bool
	 */
	public static function is_on( $key ) {
		$all = self::all();
		return ! empty( $all[ $key ] );
	}

	/**
	 * Normalise a submitted set to the stored shape.
	 *
	 * @param array $enabled key => truthy.
	 * @return array<string,string>
	 */
	public static function normalize( $enabled ) {
		$enabled = is_array( $enabled ) ? $enabled : array();
		$out     = array();
		foreach ( self::keys() as $key ) {
			$out[ $key ] = ! empty( $enabled[ $key ] ) ? '1' : '0';
		}
		return $out;
	}
}
