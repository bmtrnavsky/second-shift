<?php
/**
 * BT-MCP shared secret-key redaction.
 *
 * One home for the "does this key look like a credential" test that used to
 * live in three copies: the plugins needle list
 * (bt_mcp_plugins_is_secret_key), the system value-shape pattern
 * (bt_mcp_system_redact_value) and the snippets literal-context pattern
 * (bt_mcp_snippets_redact). Each caller keeps its own masking behavior
 * (empty-preservation, object handling, literal-only masking); only the key
 * test is shared, as a fail-closed union of the three lists.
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
 * Canonical secret-shaped key nouns, raw (unflattened) alternation.
 *
 * Union of the system value-shape pattern and the snippets literal-context
 * nouns, extended with the plugins needle nouns that carry separators.
 * Shared so the three redactors test the same vocabulary. Compound-only:
 * bare fragments (app, auth, ...) stay in bt_mcp_is_secret_key(), where the
 * plugins compound-key regex requires the key suffix.
 *
 * @return string Regex alternation (no delimiters).
 */
function bt_mcp_secret_key_alternation() {
	return 'pass(?:word|wd)?|pwd|secret|salt|token|api[_\\-]?key|apikey|access[_\\-]?key|private[_\\-]?key|public[_\\-]?key|auth[_\\-]?key|auth[_\\-]?token|client[_\\-]?id|client[_\\-]?secret|consumer[_\\-]?key|consumer[_\\-]?secret|license[_\\-]?key|webhook[_\\-]?secret|session[_\\-]?key|bearer|credential|otp[_\\-]?seed|passcode|authorization|recovery[_\\-]?code';
}

/**
 * Whether a key name looks like it holds a credential.
 *
 * Fail-closed union of the three historical tests: the system raw-key
 * pattern, the plugins flattened-needle list plus its compound-key regexes,
 * and the snippets noun vocabulary. Returns true when ANY of them would
 * have fired.
 *
 * @param mixed $key Option, setting or array key.
 * @return bool
 */
function bt_mcp_is_secret_key( $key ) {
	if ( is_int( $key ) ) {
		return false;
	}
	$key = (string) $key;
	if ( '' === $key ) {
		return false;
	}
	if ( preg_match( '/pass(word|wd)?|pwd|secret|token|api[_\\-]?key|apikey|salt|auth[_\\-]?key|private[_\\-]?key|credential/i', $key ) ) {
		return true;
	}
	$flat = str_replace( array( '_', '-', '.' ), '', strtolower( $key ) );
	foreach ( array( 'password', 'passwd', 'secret', 'salt', 'token', 'apikey', 'accesskey', 'privatekey', 'publickey', 'clientid', 'clientsecret', 'authkey', 'authtoken', 'bearer', 'licensekey', 'consumersecret', 'consumerkey', 'webhooksecret', 'sessionkey', 'credential', 'passcode', 'authorization', 'signaturekey', 'recoverycode', 'otpseed' ) as $needle ) {
		if ( false !== strpos( $flat, $needle ) ) {
			return true;
		}
	}
	if ( preg_match( '/(private|secret|security|encryption|transaction|signing|merchant|master|shared|account|secure|consumer|webhook|storage|access|auth|app)key(?!word)/', $flat ) ) {
		return true;
	}
	return (bool) preg_match( '/(smtp|mail|db|ftp|sftp|ssh|proxy|user|admin)(pass|pwd)/', $flat );
}
