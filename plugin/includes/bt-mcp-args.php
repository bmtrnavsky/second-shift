<?php
/**
 * BT-MCP shared argument validator.
 *
 * One implementation of the unknown-argument refusal every domain handler
 * used to carry its own copy of (PORT-PLAN section 3, B2/B4 pattern):
 * abilities, appearance, blocksy-spectra, media, plugins, revisions, seo,
 * site, system, taxonomy and users. The per-domain helpers remain as thin
 * delegates so existing call sites and messages are untouched; new code
 * should call these two functions directly.
 *
 * Loaded by plugin/bt-mcp.php before any handler file; the php-wasm
 * harnesses concatenate this file first for the same reason.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Argument names outside a tool's contract.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[] Unknown names, in the order they were sent.
 */
function bt_mcp_unknown_args( $args, $allowed ) {
	$unknown = array();
	foreach ( array_keys( (array) $args ) as $key ) {
		if ( ! in_array( (string) $key, $allowed, true ) ) {
			$unknown[] = (string) $key;
		}
	}
	return $unknown;
}

/**
 * Refuse a request that carries argument names the tool does not implement.
 *
 * The two historical message shapes are both preserved via $style:
 * 'accepts' (appearance/blockspec/media/revisions/system) and 'for'
 * (plugins/site/users/abilities). System's empty-allowlist wording and the
 * plugins install-hint ride along as parameters so no call site changes what
 * a client sees.
 *
 * @param array    $args       Handler arguments.
 * @param string[] $allowed    Accepted argument names.
 * @param string   $tool       Tool name, for the message.
 * @param string   $style      'accepts' or 'for'.
 * @param string[] $hint_words Unknown names that trigger $hint_text.
 * @param string   $hint_text  Appended when any of $hint_words was sent.
 * @param string   $empty_text Wording for an empty allowlist ('' = list it bare).
 * @return true|WP_Error
 */
function bt_mcp_reject_unknown_args( $args, $allowed, $tool, $style = 'accepts', $hint_words = array(), $hint_text = '', $empty_text = '' ) {
	$unknown = bt_mcp_unknown_args( $args, $allowed );
	if ( ! $unknown ) {
		return true;
	}
	$hint = '';
	if ( $hint_words && '' !== $hint_text ) {
		foreach ( $hint_words as $refused ) {
			if ( in_array( $refused, $unknown, true ) ) {
				$hint = $hint_text;
				break;
			}
		}
	}
	if ( 'for' === $style ) {
		$message = 'Unsupported argument(s) for ' . $tool . ': ' . implode( ', ', $unknown ) . '. Accepted: ' . implode( ', ', $allowed ) . '.' . $hint;
	} elseif ( '' !== $empty_text && ! $allowed ) {
		$message = 'Unsupported argument(s): ' . implode( ', ', $unknown ) . '. ' . $tool . ' accepts: ' . $empty_text . '.';
	} else {
		$message = 'Unsupported argument(s): ' . implode( ', ', $unknown ) . '. ' . $tool . ' accepts: ' . implode( ', ', $allowed ) . '.';
	}
	return new WP_Error( 'bt_mcp_unsupported_arg', $message, array( 'status' => 400 ) );
}
