<?php
/**
 * Rank Math globals stubs, loaded AFTER b9-stubs.php (which supplies the
 * options table, users, capabilities, audit wpdb shim and the admin pin).
 *
 * Adds only what the rank-math handler reaches for and b9-stubs does not
 * define (wp_parse_url), plus a reset that seeds the Titles & Meta option row.
 */

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}

/**
 * Reset the shared fixtures, then seed rank-math-options-titles.
 *
 * @param array|null $option Option row; null leaves the row absent.
 * @return void
 */
function bt_mcp_rankmath_test_reset( $option = null ) {
	bt_mcp_test_reset();
	$GLOBALS['options']['bt_mcp_admin_user'] = 1;
	if ( null === $option ) {
		unset( $GLOBALS['options']['rank-math-options-titles'] );
		return;
	}
	$GLOBALS['options']['rank-math-options-titles'] = $option;
}

/**
 * The stored row, or null when absent.
 *
 * @return mixed
 */
function bt_mcp_rankmath_test_stored() {
	return array_key_exists( 'rank-math-options-titles', $GLOBALS['options'] )
		? $GLOBALS['options']['rank-math-options-titles']
		: null;
}
