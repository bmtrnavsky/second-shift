<?php
/**
 * BT-MCP shared text hygiene for every content writer.
 *
 * One rule, one helper (Opus A-6): NUL bytes are stripped from caller text
 * before it reaches wp_insert_post / wp_update_post. They survive wp_slash,
 * are stored raw, and corrupt feeds and JSON downstream. Posts, pages, CPT
 * items, reusable blocks, block ops and surgical replacements all call this
 * helper instead of carrying their own str_replace.
 *
 * Always loaded by bt-mcp.php (not lazily), so any handler can rely on it.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Strip NUL bytes from a string, or recursively from every string in an
 * array (keys included). Non-string scalars and objects pass through.
 *
 * @param mixed $value Text or array of text.
 * @param int   $count Incremented by the number of NUL bytes removed.
 * @return mixed Same shape as the input, NUL-free.
 */
function bt_mcp_strip_nul( $value, &$count = 0 ) {
	if ( is_string( $value ) ) {
		$n = substr_count( $value, "\0" );
		if ( $n > 0 ) {
			$count += $n;
			return str_replace( "\0", '', $value );
		}
		return $value;
	}
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $key => $item ) {
			$clean_key         = is_string( $key ) ? bt_mcp_strip_nul( $key, $count ) : $key;
			$out[ $clean_key ] = bt_mcp_strip_nul( $item, $count );
		}
		return $out;
	}
	return $value;
}
