<?php
/**
 * BT-MCP user write handlers (2 tools, both dangerous): wp_update_user,
 * wp_delete_user, plus the last-administrator guard they share.
 *
 * Borrow: easy-mcp-ai/includes/tools/users/class-update-user.php (role plan:
 * replace/add/remove, "any role needs promote_users", remove-last-administrator
 * refusal, changed-vs-unchanged reporting, skip_email disclosure) and
 * class-delete-user.php (reassign XOR delete_content, self and last-admin
 * refusal, previous-account envelope). GPLv2+.
 *
 * Rewritten, not copied: core wp_update_user/wp_delete_user instead of a REST
 * round-trip, role assignment limited to roles whose capabilities the caller
 * also holds, and every write read back from the database.
 *
 * Danger: both tools change or remove an account. Both are pinned to the
 * designated admin user by BT_MCP_Capabilities::check_call(); edit_user /
 * delete_user / promote_user is checked again here.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-users.php';

/**
 * IDs of every administrator on the site.
 *
 * @return int[]
 */
function bt_mcp_users_administrators() {
	$query = new WP_User_Query(
		array(
			'role'   => 'administrator',
			'fields' => 'ID',
			'number' => 200,
		)
	);
	$ids = array();
	foreach ( (array) $query->get_results() as $row ) {
		$ids[] = is_object( $row ) ? (int) $row->ID : (int) $row;
	}
	return $ids;
}

/**
 * Refuse a change that would leave the site with no administrator.
 *
 * @param int   $user_id   Target user.
 * @param array $new_roles Roles the user ends up with (ignored for a delete).
 * @param bool  $is_delete True for a delete.
 * @return WP_Error|null
 */
/**
 * Refuse a change that would leave the site with no administrator.
 *
 * @param int   $user_id   Target user.
 * @param array $new_roles Roles the user ends up with (ignored for a delete).
 * @param bool  $is_delete True for a delete.
 * @return WP_Error|null
 */
function bt_mcp_users_last_admin_guard( $user_id, $new_roles, $is_delete = false ) {
	$user = get_userdata( (int) $user_id );
	if ( ! $user || ! in_array( 'administrator', (array) $user->roles, true ) ) {
		return null;
	}
	if ( ! $is_delete && in_array( 'administrator', (array) $new_roles, true ) ) {
		return null;
	}
	$admins = bt_mcp_users_administrators();
	$others = array_values( array_diff( $admins, array( (int) $user_id ) ) );
	if ( $others ) {
		return null;
	}
	return new WP_Error(
		'bt_mcp_last_admin',
		'User ' . (int) $user_id . ' is the only administrator. ' . ( $is_delete ? 'Deleting' : 'Demoting' ) . ' the last administrator locks everyone out of wp-admin, so nothing was changed. Promote another user to administrator first.',
		array( 'status' => 409 )
	);
}

/**
 * Compare two meta values the way WordPress stores them.
 *
 * @param mixed $a First value.
 * @param mixed $b Second value.
 * @return bool
 */
/**
 * wp_update_user: patch one account and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_user( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_user' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$allowed = array_merge( array( 'id', 'user_id', 'email', 'user_email', 'password', 'role', 'roles', 'add_roles', 'remove_roles' ), array_keys( bt_mcp_users_profile_fields() ) );
	$unknown = bt_mcp_users_reject_unknown_args( $args, $allowed, 'wp_update_user' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_update_user' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	$before  = bt_mcp_users_get( $user_id, 'wp_update_user' );
	if ( is_wp_error( $before ) ) {
		return $before;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this user.', array( 'status' => 403 ) );
	}

	$userdata = array( 'ID' => $user_id );
	$expected = array();

	foreach ( array( 'email', 'user_email' ) as $key ) {
		if ( ! isset( $args[ $key ] ) || '' === $args[ $key ] ) {
			continue;
		}
		$email = sanitize_email( (string) $args[ $key ] );
		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'bt_mcp_bad_email', 'A valid email address is required.', array( 'status' => 400 ) );
		}
		$owner = email_exists( $email );
		if ( $owner && (int) $owner !== $user_id ) {
			return new WP_Error( 'bt_mcp_user_exists', 'The email "' . $email . '" already belongs to user ' . (int) $owner . '.', array( 'status' => 409 ) );
		}
		$userdata['user_email'] = $email;
		$expected['user_email'] = $email;
		break;
	}

	if ( isset( $args['password'] ) ) {
		if ( ! is_scalar( $args['password'] ) || '' === (string) $args['password'] ) {
			return new WP_Error( 'bt_mcp_bad_password', 'password must be a non-empty string.', array( 'status' => 400 ) );
		}
		if ( strlen( (string) $args['password'] ) > 4096 ) {
			return new WP_Error( 'bt_mcp_too_long', 'password is longer than 4096 characters.', array( 'status' => 413 ) );
		}
		$userdata['user_pass'] = (string) $args['password'];
	}

	foreach ( bt_mcp_users_profile_fields() as $arg_key => $core_key ) {
		if ( ! isset( $args[ $arg_key ] ) ) {
			continue;
		}
		$value = bt_mcp_users_profile_value( $core_key, $args[ $arg_key ] );
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		$userdata[ $core_key ] = $value;
		$expected[ $core_key ] = $value;
	}

	$current_roles = array_values( (array) $before->roles );
	$new_roles     = $current_roles;
	$role_mode     = '';
	foreach ( array( 'role', 'roles' ) as $key ) {
		if ( ! isset( $args[ $key ] ) || '' === $args[ $key ] || array() === $args[ $key ] ) {
			continue;
		}
		$role_mode = 'set';
		$new_roles = is_array( $args[ $key ] ) ? array_values( $args[ $key ] ) : array( $args[ $key ] );
		break;
	}
	if ( 'set' === $role_mode && count( $new_roles ) > 5 ) {
		return new WP_Error( 'bt_mcp_too_many_roles', 'roles accepts at most 5 role slugs.', array( 'status' => 400 ) );
	}
	$add_roles    = array();
	$remove_roles = array();
	if ( 'set' === $role_mode ) {
		if ( ! empty( $args['add_roles'] ) || ! empty( $args['remove_roles'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'Pass either role/roles (replace the set) or add_roles/remove_roles (adjust it), not both.', array( 'status' => 400 ) );
		}
		foreach ( $new_roles as $role ) {
			$ok = bt_mcp_users_role_check( $role, 'wp_update_user' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		$new_roles = array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', $new_roles ) ) ) );
	} else {
		foreach ( array( 'add_roles', 'remove_roles' ) as $key ) {
			if ( ! isset( $args[ $key ] ) ) {
				continue;
			}
			if ( ! is_array( $args[ $key ] ) ) {
				return new WP_Error( 'bt_mcp_bad_args', $key . ' must be an array of role slugs.', array( 'status' => 400 ) );
			}
			if ( count( $args[ $key ] ) > 5 ) {
				return new WP_Error( 'bt_mcp_too_many_roles', $key . ' accepts at most 5 role slugs.', array( 'status' => 400 ) );
			}
			foreach ( $args[ $key ] as $role ) {
				$ok = bt_mcp_users_role_check( $role, 'wp_update_user' );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
		}
		$add_roles    = isset( $args['add_roles'] ) ? array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', $args['add_roles'] ) ) ) ) : array();
		$remove_roles = isset( $args['remove_roles'] ) ? array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', $args['remove_roles'] ) ) ) ) : array();
		if ( array_intersect( $add_roles, $remove_roles ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'The same role is in both add_roles and remove_roles.', array( 'status' => 400 ) );
		}
		// The resulting set, computed up front so the last-admin guard sees the real outcome.
		$new_roles = array_values( array_unique( array_merge( array_diff( array_map( 'sanitize_key', $current_roles ), $remove_roles ), $add_roles ) ) );
		if ( $add_roles || $remove_roles ) {
			$role_mode = 'adjust';
		}
	}

	$sorted_current = array_map( 'sanitize_key', $current_roles );
	$sorted_new     = array_map( 'sanitize_key', $new_roles );
	sort( $sorted_current );
	sort( $sorted_new );
	$requested_role_change = ( '' !== $role_mode );
	$has_role_change       = $requested_role_change && ( $sorted_current !== $sorted_new );
	if ( $requested_role_change && ! current_user_can( 'promote_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change this user role (promote_user).', array( 'status' => 403 ) );
	}

	$guard = bt_mcp_users_last_admin_guard( $user_id, $new_roles, false );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	if ( 'set' === $role_mode && $has_role_change && $new_roles ) {
		$userdata['role'] = reset( $new_roles );
	}

	$changed = array();
	if ( isset( $userdata['user_pass'] ) ) {
		$changed[] = 'password';
	}
	foreach ( $expected as $field => $value ) {
		$have = isset( $before->$field ) ? (string) $before->$field : '';
		if ( (string) $value !== $have ) {
			$changed[] = $field;
		}
	}
	$warnings = array();
	if ( $has_role_change ) {
		$changed[]     = 'roles';
		$dropped_admin = in_array( 'administrator', $current_roles, true ) && ! in_array( 'administrator', array_map( 'sanitize_key', (array) $new_roles ), true );
		if ( $dropped_admin ) {
			$warnings[] = 'This demotes an administrator. WordPress does not email either party; tell the account owner directly.';
		}
	}
	if ( ! $changed ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'No supplied field differs from the stored account. WordPress would report success and change nothing.', array( 'status' => 409 ) );
	}

	$result = wp_update_user( $userdata );
	if ( is_wp_error( $result ) ) {
		return new WP_Error( 'bt_mcp_update_failed', wp_strip_all_tags( (string) $result->get_error_message() ), array( 'status' => 400 ) );
	}

	// wp_update_user() only applies one role. Apply the rest of the set, and
	// add/remove adjustments, through the WP_User role API.
	if ( $has_role_change ) {
		$role_user = get_userdata( $user_id );
		if ( $role_user && method_exists( $role_user, 'add_role' ) && method_exists( $role_user, 'remove_role' ) ) {
			if ( 'set' === $role_mode ) {
				foreach ( array_slice( $new_roles, 1 ) as $extra ) {
					$role_user->add_role( $extra );
				}
			} else {
				foreach ( $add_roles as $role ) {
					$role_user->add_role( $role );
				}
				foreach ( $remove_roles as $role ) {
					$role_user->remove_role( $role );
				}
			}
		}
	}

	$fresh = get_userdata( $user_id );
	if ( ! $fresh ) {
		return new WP_Error( 'bt_mcp_update_unverified', 'WordPress reported the update but the account cannot be read back (user ' . $user_id . ').', array( 'status' => 500 ) );
	}
	$mismatched = bt_mcp_users_mismatches( $fresh, $expected );
	if ( $has_role_change ) {
		$stored_roles = array_map( 'sanitize_key', array_values( (array) $fresh->roles ) );
		$want_roles   = array_map( 'sanitize_key', (array) $new_roles );
		sort( $stored_roles );
		sort( $want_roles );
		if ( $stored_roles !== $want_roles ) {
			$mismatched[] = 'roles';
		}
	}

	$out                 = bt_mcp_users_shape( $fresh, true );
	$out['updated']      = empty( $mismatched );
	$out['verified']     = empty( $mismatched );
	$out['mismatched']   = $mismatched;
	$out['changed']      = $changed;
	// Changed fields as they were before (Smart Mode spec 5.2); never the hash.
	$previous = array();
	foreach ( $changed as $field ) {
		if ( 'password' === $field ) {
			continue;
		}
		$previous[ $field ] = 'roles' === $field ? $current_roles : ( isset( $before->$field ) ? (string) $before->$field : '' );
	}
	$out['previous']     = $previous;
	$out['warnings']     = $warnings;
	$out['notification'] = 'WordPress sends no password-change or email-change notice from this path; the account owner is not emailed.';
	return $out;
}

/**
 * wp_delete_user: remove one account, requiring an explicit content decision.
 *
 * Core's wp_delete_user() deletes the user's posts when reassign is null, so
 * "no argument" is the most destructive form of this call. Either reassign or
 * delete_content: true is required, never both.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_delete_user: remove one account, requiring an explicit content decision.
 *
 * Core's wp_delete_user() deletes the user's posts when reassign is null, so
 * "no argument" is the most destructive form of this call. Either reassign or
 * delete_content: true is required, never both.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_user( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_user' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'id', 'user_id', 'reassign', 'delete_content', 'network' ), 'wp_delete_user' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_delete_user' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	$before  = bt_mcp_users_get( $user_id, 'wp_delete_user' );
	if ( is_wp_error( $before ) ) {
		return $before;
	}
	if ( bt_mcp_users_flag( $args, 'network', false ) ) {
		return new WP_Error(
			'bt_mcp_network_unsupported',
			'A network-wide delete needs a super-admin identity model Second Shift MCP does not implement (PORT-PLAN stop condition 6). Use wp-admin Network Admin -> Users.',
			array( 'status' => 403 )
		);
	}
	if ( (int) get_current_user_id() === $user_id ) {
		return new WP_Error( 'bt_mcp_self_delete', 'Refusing to delete the calling account.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'delete_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this user.', array( 'status' => 403 ) );
	}
	$guard = bt_mcp_users_last_admin_guard( $user_id, array(), true );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$has_reassign = isset( $args['reassign'] ) && '' !== $args['reassign'] && null !== $args['reassign'];
	$purge        = bt_mcp_users_flag( $args, 'delete_content', false );
	if ( $has_reassign && $purge ) {
		return new WP_Error( 'bt_mcp_bad_args', 'Pass either reassign (someone inherits the posts) or delete_content: true (the posts are deleted), not both.', array( 'status' => 400 ) );
	}
	if ( ! $has_reassign && ! $purge ) {
		return new WP_Error( 'bt_mcp_bad_args', 'Pass reassign (the user ID that inherits this user\'s posts) or delete_content: true. Omitting both would delete the posts, which is never implied.', array( 'status' => 400 ) );
	}

	$reassign = null;
	if ( $has_reassign ) {
		$reassign = absint( $args['reassign'] );
		if ( ! $reassign ) {
			return new WP_Error( 'bt_mcp_bad_reassign', 'reassign must be a positive user ID.', array( 'status' => 400 ) );
		}
		if ( $reassign === $user_id ) {
			return new WP_Error( 'bt_mcp_bad_reassign', 'A user cannot inherit their own posts during their deletion.', array( 'status' => 400 ) );
		}
		if ( ! get_userdata( $reassign ) ) {
			return new WP_Error( 'bt_mcp_bad_reassign', 'No user with ID ' . $reassign . ' to reassign the content to.', array( 'status' => 404 ) );
		}
	}

	$previous                = bt_mcp_users_shape( $before, true );
	$previous['reassign_to'] = $reassign;
	$previous['content']     = null === $reassign ? 'deleted' : 'reassigned';

	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	$deleted = wp_delete_user( $user_id, $reassign );
	if ( ! $deleted ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'WordPress refused to delete user ' . $user_id . '. Nothing was changed.', array( 'status' => 500 ) );
	}
	if ( get_userdata( $user_id ) ) {
		return new WP_Error( 'bt_mcp_delete_unverified', 'WordPress reported the delete but user ' . $user_id . ' is still readable. Treat the account as live.', array( 'status' => 500 ) );
	}

	return array(
		'deleted'       => true,
		'id'            => $user_id,
		'scope'         => is_multisite() ? 'site' : 'account',
		'content'       => $previous['content'],
		'reassigned_to' => $reassign,
		'previous'      => $previous,
		'verified'      => true,
	);
}

/**
 * wp_get_user_meta: read user meta with the protected-key rules applied.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
