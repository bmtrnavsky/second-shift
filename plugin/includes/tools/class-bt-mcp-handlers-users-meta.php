<?php
/**
 * BT-MCP user-meta handlers (3 tools, 2 dangerous): wp_get_user_meta,
 * wp_update_user_meta, wp_delete_user_meta.
 *
 * Borrow: easy-mcp-ai/includes/tools/users/class-get-user-meta.php,
 * class-update-user-meta.php, class-delete-user-meta.php and
 * trait-user-meta-auth-guard.php (GPLv2+: the auth-protected key pattern, the
 * wp_capabilities / wp_user_level privilege test with per-blog prefixes, the
 * printable-ASCII refusal that stops a collation fold from reaching a protected
 * key, and the edit_user object check). App passwords and session tokens are the
 * keys this exists to keep out of reach.
 *
 * Rewritten, not copied: core get/update/delete_user_meta with a single slash
 * (update_metadata unslashes), a read-back compare, and a restore-and-fail on
 * mismatch. Split out of -users.php per PORT-PLAN section 3.
 *
 * Danger: wp_update_user_meta and wp_delete_user_meta are pinned to the
 * designated admin user by BT_MCP_Capabilities::check_call().
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-users.php';

/**
 * Why a user-meta key may not be read or written, or '' when it is allowed.
 *
 * Order matters: the printable-ASCII test runs before the key-name tests
 * because MySQL compares meta keys case- and accent-insensitively, so a key
 * spelled with a look-alike character reaches the protected row it imitates.
 *
 * @param string $key Meta key.
 * @return string Error code, or '' when the key is allowed.
 */
function bt_mcp_users_meta_key_code( $key ) {
	if ( ! is_string( $key ) || '' === $key ) {
		return 'bt_mcp_bad_meta_key';
	}
	if ( strlen( $key ) > BT_MCP_USERS_MAX_KEY ) {
		return 'bt_mcp_bad_meta_key';
	}
	if ( preg_match( '/[^\x20-\x7E]/', $key ) ) {
		return 'bt_mcp_meta_key_unsearchable';
	}
	// PAD SPACE collations (MariaDB / MySQL 5.7 *_unicode_ci) treat 'wp_capabilities '
	// as equal to 'wp_capabilities', so edge whitespace reaches the protected row.
	if ( trim( $key ) !== $key || preg_match( '/\s$|^\s/', $key ) ) {
		return 'bt_mcp_meta_key_unsearchable';
	}
	$key = trim( $key );
	if ( '_' === substr( $key, 0, 1 ) ) {
		return 'bt_mcp_protected_meta';
	}
	if ( preg_match( '/(_session|_token|_password|_app(lication)?_password|_reset|_login_attempts|_2fa|_totp|_otp|_recovery|_new_email|_passkey|_webauthn|session_tokens|application_passwords)/i', $key ) ) {
		return 'bt_mcp_protected_meta';
	}
	if ( bt_mcp_users_is_privilege_key( $key ) ) {
		return 'bt_mcp_privilege_meta';
	}
	if ( is_protected_meta( $key, 'user' ) ) {
		return 'bt_mcp_protected_meta';
	}
	return '';
}

/**
 * True when the key stores a role, a capability set or a user level. Writing one
 * of these is privilege escalation that never touches the role API, so it has to
 * be refused by name — wp_capabilities carries no leading underscore.
 *
 * @param string $key Meta key.
 * @return bool
 */
/**
 * True when the key stores a role, a capability set or a user level. Writing one
 * of these is privilege escalation that never touches the role API, so it has to
 * be refused by name — wp_capabilities carries no leading underscore.
 *
 * @param string $key Meta key.
 * @return bool
 */
function bt_mcp_users_is_privilege_key( $key ) {
	global $wpdb;
	$key      = trim( (string) $key );
	$prefixes = array( 'wp_' );
	if ( isset( $wpdb ) && ! empty( $wpdb->base_prefix ) ) {
		$prefixes[] = (string) $wpdb->base_prefix;
	}
	foreach ( array_unique( $prefixes ) as $prefix ) {
		if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(\d+_)?(capabilities|user_level)$/i', $key ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Error for a refused user-meta key.
 *
 * @param string $key  Meta key.
 * @param string $verb "read", "write" or "delete".
 * @return WP_Error|null
 */
/**
 * Error for a refused user-meta key.
 *
 * @param string $key  Meta key.
 * @param string $verb "read", "write" or "delete".
 * @return WP_Error|null
 */
function bt_mcp_users_meta_key_error( $key, $verb ) {
	$code = bt_mcp_users_meta_key_code( $key );
	if ( '' === $code ) {
		return null;
	}
	$messages = array(
		'bt_mcp_bad_meta_key'          => 'Meta key must be a non-empty string of at most ' . BT_MCP_USERS_MAX_KEY . ' characters.',
		'bt_mcp_meta_key_unsearchable' => 'Meta key "' . $key . '" has a character outside printable ASCII, or leading/trailing whitespace. WordPress compares user meta keys ignoring case, accents and character width, so such a key could ' . $verb . ' a protected row under another spelling. Refused.',
		'bt_mcp_protected_meta'        => 'Meta key "' . $key . '" is protected: passwords, session tokens, application passwords and underscore-prefixed keys are never ' . $verb . 'able through this tool.',
		'bt_mcp_privilege_meta'        => 'Meta key "' . $key . '" stores roles or capabilities (wp_capabilities / wp_user_level). Writing it is privilege escalation outside the role API; use wp_update_user with role (needs promote_users) instead.',
	);
	return new WP_Error( $code, isset( $messages[ $code ] ) ? $messages[ $code ] : 'Meta key refused.', array( 'status' => 403 ) );
}

/**
 * Validate a role name for assignment.
 *
 * Three separate rules, because WordPress only enforces the first two: the role
 * must exist and be editable, the caller must be allowed to assign it (any role
 * needs promote_users, administrator additionally needs manage_options), and it
 * must not carry a capability the caller does not hold.
 *
 * @param string $role      Role slug.
 * @param string $tool      Tool name.
 * @param bool   $promoting Whether a role is actually being assigned.
 * @return true|WP_Error
 */
/**
 * wp_get_user_meta: read user meta with the protected-key rules applied.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_user_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_user_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'id', 'user_id', 'key', 'keys' ), 'wp_get_user_meta' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_get_user_meta' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	$user    = bt_mcp_users_get( $user_id, 'wp_get_user_meta' );
	if ( is_wp_error( $user ) ) {
		return $user;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) && (int) get_current_user_id() !== $user_id ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this user meta (needs edit_user on the account).', array( 'status' => 403 ) );
	}

	$wanted = array();
	if ( isset( $args['key'] ) && '' !== $args['key'] ) {
		$wanted = array( (string) $args['key'] );
	} elseif ( isset( $args['keys'] ) && is_array( $args['keys'] ) ) {
		$wanted = array_slice( array_map( 'strval', $args['keys'] ), 0, 20 );
	}

	if ( $wanted ) {
		$out     = array();
		$refused = array();
		foreach ( $wanted as $key ) {
			$error = bt_mcp_users_meta_key_error( $key, 'read' );
			if ( $error ) {
				$refused[ $key ] = $error->get_error_code();
				continue;
			}
			$out[ $key ] = get_user_meta( $user_id, $key, true );
		}
		if ( ! $out && $refused ) {
			$first = (string) key( $refused );
			return bt_mcp_users_meta_key_error( $first, 'read' );
		}
		$result = array( 'user_id' => $user_id, 'meta' => $out );
		if ( $refused ) {
			$result['refused'] = $refused;
		}
		return $result;
	}

	$all      = get_user_meta( $user_id );
	$visible  = array();
	$withheld = 0;
	foreach ( (array) $all as $mkey => $vals ) {
		if ( '' !== bt_mcp_users_meta_key_code( (string) $mkey ) ) {
			$withheld++;
			continue;
		}
		$values           = array_map( 'maybe_unserialize', (array) $vals );
		$visible[ $mkey ] = 1 === count( $values ) ? $values[0] : $values;
	}
	return array(
		'user_id'  => $user_id,
		'meta'     => $visible,
		'withheld' => $withheld,
		'note'     => 'Password hashes, session tokens, application passwords, role/capability rows and underscore-prefixed keys are never returned (counted in withheld).',
	);
}

/**
 * wp_update_user_meta: write one user-meta value and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_update_user_meta: write one user-meta value and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_user_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_user_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'id', 'user_id', 'key', 'value' ), 'wp_update_user_meta' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_update_user_meta' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	if ( ! isset( $args['key'] ) || ! array_key_exists( 'value', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'id, key and value are required.', array( 'status' => 400 ) );
	}
	$user = bt_mcp_users_get( $user_id, 'wp_update_user_meta' );
	if ( is_wp_error( $user ) ) {
		return $user;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this user.', array( 'status' => 403 ) );
	}
	$key   = (string) $args['key'];
	$error = bt_mcp_users_meta_key_error( $key, 'write' );
	if ( $error ) {
		return $error;
	}

	$value = $args['value'];
	if ( is_object( $value ) ) {
		return new WP_Error( 'bt_mcp_bad_value', 'value must be a scalar, array or null; objects are not accepted.', array( 'status' => 400 ) );
	}
	$encoded = wp_json_encode( $value );
	if ( false === $encoded ) {
		return new WP_Error( 'bt_mcp_bad_value', 'value cannot be encoded as JSON.', array( 'status' => 400 ) );
	}
	if ( strlen( (string) $encoded ) > BT_MCP_USERS_MAX_META_BYTES ) {
		return new WP_Error( 'bt_mcp_too_long', 'value is larger than ' . BT_MCP_USERS_MAX_META_BYTES . ' bytes.', array( 'status' => 413 ) );
	}

	$existed  = metadata_exists( 'user', $user_id, $key );
	$previous = $existed ? get_user_meta( $user_id, $key, true ) : null;

	// update_metadata() unslashes: without wp_slash a literal backslash in the
	// value is eaten before it reaches the database.
	update_user_meta( $user_id, $key, wp_slash( $value ) );
	$stored = get_user_meta( $user_id, $key, true );

	if ( ! bt_mcp_users_same( $stored, $value ) ) {
		if ( $existed ) {
			update_user_meta( $user_id, $key, wp_slash( $previous ) );
		} else {
			delete_user_meta( $user_id, $key );
		}
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'WordPress stored a different value for user meta "' . $key . '" than the one sent; the previous value was restored.',
			array(
				'status'   => 500,
				'restored' => true,
				'previous' => $previous,
				'stored'   => $stored,
			)
		);
	}

	return array(
		'user_id'  => $user_id,
		'key'      => $key,
		'value'    => $stored,
		'previous' => $previous,
		'existed'  => (bool) $existed,
		'updated'  => true,
		'changed'  => ! $existed || ! bt_mcp_users_same( $previous, $stored ),
		'verified' => true,
	);
}

/**
 * wp_delete_user_meta: remove one user-meta row and confirm it is gone.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_delete_user_meta: remove one user-meta row and confirm it is gone.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_user_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_user_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'id', 'user_id', 'key' ), 'wp_delete_user_meta' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_delete_user_meta' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	if ( ! isset( $args['key'] ) || '' === $args['key'] ) {
		return new WP_Error( 'bt_mcp_missing_args', 'id and key are required.', array( 'status' => 400 ) );
	}
	$user = bt_mcp_users_get( $user_id, 'wp_delete_user_meta' );
	if ( is_wp_error( $user ) ) {
		return $user;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this user.', array( 'status' => 403 ) );
	}
	$key   = (string) $args['key'];
	$error = bt_mcp_users_meta_key_error( $key, 'delete' );
	if ( $error ) {
		return $error;
	}

	$existed  = metadata_exists( 'user', $user_id, $key );
	$previous = $existed ? get_user_meta( $user_id, $key, true ) : null;
	if ( $existed ) {
		delete_user_meta( $user_id, $key );
	}
	if ( metadata_exists( 'user', $user_id, $key ) ) {
		return new WP_Error( 'bt_mcp_delete_unverified', 'WordPress reported success but user meta "' . $key . '" is still present on user ' . $user_id . '.', array( 'status' => 500 ) );
	}

	return array(
		'user_id'  => $user_id,
		'key'      => $key,
		'existed'  => (bool) $existed,
		'deleted'  => (bool) $existed,
		'previous' => $existed ? $previous : null,
		'verified' => true,
	);
}
