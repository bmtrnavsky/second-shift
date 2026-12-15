<?php
/**
 * BT-MCP user handlers: shared helpers, reads and create (8 tools across 3
 * files, 5 dangerous). This file holds the helpers every user tool needs, the
 * list/get reads and wp_create_user; -users-write.php holds update/delete and
 * the last-administrator guard, -users-meta.php the three meta tools (split per
 * PORT-PLAN section 3 so a plain read never loads the meta-write path).
 *
 * Borrow: easy-mcp-ai/includes/tools/users/class-create-user.php,
 * class-get-user.php, class-update-user.php, class-delete-user.php,
 * class-list-users.php, class-get-user-meta.php, class-update-user-meta.php,
 * class-delete-user-meta.php and
 * easy-mcp-ai/includes/tools/users/trait-user-meta-auth-guard.php (GPLv2+:
 * the required-vs-optional argument split, "any role needs promote_users and
 * administrator needs manage_options", the auth-protected key pattern, the
 * privilege-key test for wp_capabilities / wp_user_level and their per-blog
 * prefixed forms, the printable-ASCII rule that stops a collation fold from
 * reaching a protected key, and reassign-or-delete-content on delete).
 *
 * Rewritten, not copied: no REST round-trip, no approvals/change-recorder, no
 * vendor config. Writes go through wp_insert_user / wp_update_user /
 * wp_delete_user / update_user_meta directly, every write is read back from the
 * database (a mismatch restores the previous value and fails the call), and no
 * tool will leave the site without an administrator.
 *
 * Danger: create (here), update/delete (-users-write.php) and the two meta
 * writers (-users-meta.php) can grant capabilities, remove an account, or store
 * a credential-shaped value. All five are pinned to the designated admin user by
 * BT_MCP_Capabilities::check_call(); the object check (edit_user / delete_user /
 * promote_user) runs again in the handler. Application passwords
 * (`_application_passwords`) and session tokens are never readable or writable,
 * only counted.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_USERS_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_USERS_MAX_PER_PAGE', 100 );
}

if ( ! defined( 'BT_MCP_USERS_MAX_META_BYTES' ) ) {
	define( 'BT_MCP_USERS_MAX_META_BYTES', 65536 );
}

if ( ! defined( 'BT_MCP_USERS_MAX_KEY' ) ) {
	define( 'BT_MCP_USERS_MAX_KEY', 255 );
}

/**
 * Shape a user for tool output. Never exposes the password hash, session
 * tokens or application-password values.
 *
 * @param WP_User $user   User object.
 * @param bool    $detail Include profile fields and the application-password count.
 * @return array
 */
function bt_mcp_users_shape( $user, $detail = false ) {
	$out = array(
		'id'           => (int) $user->ID,
		'login'        => (string) $user->user_login,
		'email'        => (string) $user->user_email,
		'display_name' => (string) $user->display_name,
		'roles'        => array_values( (array) $user->roles ),
		'registered'   => (string) $user->user_registered,
	);
	if ( ! $detail ) {
		return $out;
	}
	$out['first_name']  = (string) $user->first_name;
	$out['last_name']   = (string) $user->last_name;
	$out['nickname']    = (string) $user->nickname;
	$out['url']         = (string) $user->user_url;
	$out['description'] = (string) $user->description;
	$out['locale']      = (string) $user->locale;
	$out['nicename']    = (string) $user->user_nicename;
	$out['post_count']  = (int) count_user_posts( (int) $user->ID );
	if ( class_exists( 'WP_Application_Passwords' ) && method_exists( 'WP_Application_Passwords', 'get_user_applications' ) ) {
		$app                          = WP_Application_Passwords::get_user_applications( (int) $user->ID );
		$out['application_passwords'] = is_array( $app ) ? count( $app ) : 0;
	}
	return $out;
}

/**
 * Resolve a user-id argument the way a JSON client sends it.
 *
 * @param array  $args Arguments.
 * @param string $tool Tool name, for the message.
 * @return array|WP_Error Keys: id, key (which argument name was used).
 */
/**
 * Resolve a user-id argument the way a JSON client sends it.
 *
 * @param array  $args Arguments.
 * @param string $tool Tool name, for the message.
 * @return array|WP_Error Keys: id, key (which argument name was used).
 */
function bt_mcp_users_require_id( $args, $tool ) {
	foreach ( array( 'id', 'user_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$id = absint( $args[ $key ] );
			if ( ! $id ) {
				return new WP_Error( 'bt_mcp_bad_id', 'User ID must be a positive integer.', array( 'status' => 400 ) );
			}
			return array( 'id' => $id, 'key' => $key );
		}
	}
	return new WP_Error( 'bt_mcp_missing_id', 'User ID (id or user_id) is required for ' . $tool . '.', array( 'status' => 400 ) );
}

/**
 * Fetch a user or a bt_mcp_* error.
 *
 * @param int    $id   User ID.
 * @param string $tool Tool name.
 * @return WP_User|WP_Error
 */
/**
 * Fetch a user or a bt_mcp_* error.
 *
 * @param int    $id   User ID.
 * @param string $tool Tool name.
 * @return WP_User|WP_Error
 */
function bt_mcp_users_get( $id, $tool ) {
	$user = get_userdata( (int) $id );
	if ( ! $user ) {
		return new WP_Error( 'bt_mcp_not_found', 'No user with ID ' . (int) $id . ' (for ' . $tool . ').', array( 'status' => 404 ) );
	}
	return $user;
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when absent.
 * @return bool
 */
/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when absent.
 * @return bool
 */
function bt_mcp_users_flag( $args, $key, $default = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		return (bool) $default;
	}
	$value = $args[ $key ];
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		return 0.0 !== (float) $value;
	}
	if ( is_string( $value ) ) {
		return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
	}
	return (bool) $default;
}

/**
 * Reject arguments the tool does not implement. A silently ignored argument on
 * a user write is how a caller believes a role, email or password changed when
 * it did not.
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed argument names.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
/**
 * Reject arguments the tool does not implement. A silently ignored argument on
 * a user write is how a caller believes a role, email or password changed when
 * it did not.
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed argument names.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
function bt_mcp_users_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool, 'for' );
}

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
function bt_mcp_users_role_check( $role, $tool, $promoting = true ) {
	$role = sanitize_key( (string) $role );
	if ( '' === $role ) {
		return new WP_Error( 'bt_mcp_bad_role', 'role must be a role slug such as "editor" (for ' . $tool . ').', array( 'status' => 400 ) );
	}
	if ( ! function_exists( 'get_editable_roles' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	$editable = get_editable_roles();
	if ( ! is_array( $editable ) || ! isset( $editable[ $role ] ) ) {
		return new WP_Error( 'bt_mcp_bad_role', 'Role "' . $role . '" is not assignable on this site.', array( 'status' => 400 ) );
	}
	if ( ! $promoting ) {
		return true;
	}
	if ( ! current_user_can( 'promote_users' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Assigning a role needs the promote_users capability.', array( 'status' => 403 ) );
	}
	if ( 'administrator' === $role && ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Assigning the administrator role needs manage_options.', array( 'status' => 403 ) );
	}
	$object = get_role( $role );
	if ( $object && ! empty( $object->capabilities ) ) {
		foreach ( $object->capabilities as $cap => $grant ) {
			if ( $grant && ! current_user_can( $cap ) ) {
				return new WP_Error(
					'bt_mcp_role_above_caller',
					'Role "' . $role . '" grants "' . $cap . '", which you do not hold; refusing to assign a role above your own.',
					array( 'status' => 403 )
				);
			}
		}
	}
	return true;
}

/**
 * IDs of every administrator on the site.
 *
 * @return int[]
 */
/**
 * Compare two meta values the way WordPress stores them.
 *
 * @param mixed $a First value.
 * @param mixed $b Second value.
 * @return bool
 */
function bt_mcp_users_same( $a, $b ) {
	// maybe_serialize() leaves scalars untouched, so int 5 !== "5" and true !== "1".
	// WordPress stores scalars as strings: compare scalars as strings, serialise the rest.
	if ( ( is_scalar( $a ) || null === $a ) && ( is_scalar( $b ) || null === $b ) ) {
		$norm = static function ( $v ) {
			return is_bool( $v ) ? ( $v ? '1' : '' ) : (string) $v;
		};
		return $norm( $a ) === $norm( $b );
	}
	return maybe_serialize( $a ) === maybe_serialize( $b );
}

/**
 * Profile fields a caller may send, mapped to the core user keys.
 *
 * @return array
 */
/**
 * Profile fields a caller may send, mapped to the core user keys.
 *
 * @return array
 */
function bt_mcp_users_profile_fields() {
	return array(
		'first_name'   => 'first_name',
		'last_name'    => 'last_name',
		'nickname'     => 'nickname',
		'display_name' => 'display_name',
		'name'         => 'display_name',
		'url'          => 'user_url',
		'description'  => 'description',
		'locale'       => 'locale',
	);
}

/**
 * Normalize one profile field for wp_insert_user / wp_update_user.
 *
 * @param string $core_key Core user field.
 * @param mixed  $value    Raw argument.
 * @return string|WP_Error
 */
/**
 * Normalize one profile field for wp_insert_user / wp_update_user.
 *
 * @param string $core_key Core user field.
 * @param mixed  $value    Raw argument.
 * @return string|WP_Error
 */
function bt_mcp_users_profile_value( $core_key, $value ) {
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'bt_mcp_bad_value', 'User field "' . $core_key . '" must be a string.', array( 'status' => 400 ) );
	}
	$value = (string) $value;
	if ( strlen( $value ) > 5000 ) {
		return new WP_Error( 'bt_mcp_too_long', 'User field "' . $core_key . '" is longer than 5000 characters.', array( 'status' => 413 ) );
	}
	if ( 'user_url' === $core_key ) {
		return esc_url_raw( $value );
	}
	if ( 'description' === $core_key ) {
		return function_exists( 'wp_kses_post' ) ? wp_kses_post( $value ) : sanitize_textarea_field( $value );
	}
	if ( 'locale' === $core_key ) {
		return preg_match( '/^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,8})?$/', $value ) ? $value : '';
	}
	return sanitize_text_field( $value );
}

/**
 * Which stored fields differ from the values the caller asked for.
 *
 * @param WP_User $user     Fresh user object.
 * @param array   $expected Core field => expected value.
 * @return array
 */
/**
 * Which stored fields differ from the values the caller asked for.
 *
 * @param WP_User $user     Fresh user object.
 * @param array   $expected Core field => expected value.
 * @return array
 */
function bt_mcp_users_mismatches( $user, $expected ) {
	$bad = array();
	foreach ( $expected as $field => $want ) {
		$have = isset( $user->$field ) ? (string) $user->$field : '';
		if ( (string) $want !== $have ) {
			$bad[] = $field;
		}
	}
	return $bad;
}

/**
 * wp_list_users: one page of accounts.
 *
 * Gate 2: the catalog capability here is list_users, the capability that
 * implies every row (core's own REST users collection asks for exactly this), so
 * there is no per-row filter to apply. Email is included because list_users
 * already grants it in wp-admin.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_list_users: one page of accounts.
 *
 * Gate 2: the catalog capability here is list_users, the capability that
 * implies every row (core's own REST users collection asks for exactly this), so
 * there is no per-row filter to apply. Email is included because list_users
 * already grants it in wp-admin.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_users( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_users' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'per_page', 'limit', 'offset', 'search', 'role', 'orderby', 'order' ), 'wp_list_users' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'list_users' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot list users.', array( 'status' => 403 ) );
	}

	$per_page = 20;
	foreach ( array( 'per_page', 'limit' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$per_page = max( 1, min( BT_MCP_USERS_MAX_PER_PAGE, absint( $args[ $key ] ) ) );
			break;
		}
	}
	$orderby_map = array(
		'id'              => 'ID',
		'login'           => 'user_login',
		'user_login'      => 'user_login',
		'display_name'    => 'display_name',
		'email'           => 'user_email',
		'user_email'      => 'user_email',
		'registered'      => 'user_registered',
		'user_registered' => 'user_registered',
	);
	$orderby = 'ID';
	if ( isset( $args['orderby'] ) && '' !== $args['orderby'] ) {
		$want = strtolower( trim( (string) $args['orderby'] ) );
		if ( ! isset( $orderby_map[ $want ] ) ) {
			return new WP_Error( 'bt_mcp_bad_orderby', 'orderby must be one of: ' . implode( ', ', array_keys( $orderby_map ) ) . '.', array( 'status' => 400 ) );
		}
		$orderby = $orderby_map[ $want ];
	}
	$order = 'ASC';
	if ( isset( $args['order'] ) && '' !== $args['order'] ) {
		$want = strtoupper( trim( (string) $args['order'] ) );
		if ( ! in_array( $want, array( 'ASC', 'DESC' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_order', 'order must be ASC or DESC.', array( 'status' => 400 ) );
		}
		$order = $want;
	}

	$query_args = array(
		'number'  => $per_page,
		'offset'  => isset( $args['offset'] ) ? max( 0, absint( $args['offset'] ) ) : 0,
		'fields'  => 'all',
		'orderby' => $orderby,
		'order'   => $order,
	);
	if ( ! empty( $args['search'] ) && is_scalar( $args['search'] ) ) {
		$search = trim( sanitize_text_field( (string) $args['search'] ) );
		if ( '' !== $search ) {
			$query_args['search']         = '*' . $search . '*';
			$query_args['search_columns'] = array( 'user_login', 'user_email', 'display_name', 'user_url' );
		}
	}
	if ( ! empty( $args['role'] ) && is_scalar( $args['role'] ) ) {
		$query_args['role'] = sanitize_key( (string) $args['role'] );
	}

	$query = new WP_User_Query( $query_args );
	$items = array();
	foreach ( (array) $query->get_results() as $user ) {
		if ( $user instanceof WP_User ) {
			$items[] = bt_mcp_users_shape( $user );
		}
	}
	$total = (int) $query->get_total();
	return array(
		'total'    => $total,
		'count'    => count( $items ),
		'per_page' => $per_page,
		'offset'   => (int) $query_args['offset'],
		'has_more' => ( $query_args['offset'] + count( $items ) ) < $total,
		'users'    => $items,
	);
}

/**
 * wp_get_user: one account with its profile fields.
 *
 * Gate 2: self, or list_users. Profile detail and the application-password
 * count are only reported to a caller who could edit the account.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_get_user: one account with its profile fields.
 *
 * Gate 2: self, or list_users. Profile detail and the application-password
 * count are only reported to a caller who could edit the account.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_user( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_user' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_users_reject_unknown_args( $args, array( 'id', 'user_id' ), 'wp_get_user' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$resolved = bt_mcp_users_require_id( $args, 'wp_get_user' );
	if ( is_wp_error( $resolved ) ) {
		return $resolved;
	}
	$user_id = (int) $resolved['id'];
	$self    = (int) get_current_user_id() === $user_id;
	if ( ! $self && ! current_user_can( 'list_users' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read another user; this tool needs list_users.', array( 'status' => 403 ) );
	}
	$user = bt_mcp_users_get( $user_id, 'wp_get_user' );
	if ( is_wp_error( $user ) ) {
		return $user;
	}
	$detail = $self || current_user_can( 'edit_user', $user_id );
	return bt_mcp_users_shape( $user, $detail );
}

/**
 * wp_create_user: insert one account and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
/**
 * wp_create_user: insert one account and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_user( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_user' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$allowed = array_merge( array( 'username', 'user_login', 'login', 'email', 'user_email', 'password', 'role', 'roles', 'send_email' ), array_keys( bt_mcp_users_profile_fields() ) );
	$unknown = bt_mcp_users_reject_unknown_args( $args, $allowed, 'wp_create_user' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'create_users' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot create users.', array( 'status' => 403 ) );
	}

	$login = '';
	foreach ( array( 'username', 'user_login', 'login' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$login = (string) $args[ $key ];
			break;
		}
	}
	if ( '' === $login ) {
		return new WP_Error( 'bt_mcp_missing_args', 'username (or user_login) is required.', array( 'status' => 400 ) );
	}
	if ( ! validate_username( $login ) ) {
		return new WP_Error( 'bt_mcp_bad_username', 'Username "' . sanitize_user( $login ) . '" is not valid on this site.', array( 'status' => 400 ) );
	}
	$login = sanitize_user( $login, true );

	$email = '';
	foreach ( array( 'email', 'user_email' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
			$email = (string) $args[ $key ];
			break;
		}
	}
	$email = sanitize_email( $email );
	if ( '' === $email || ! is_email( $email ) ) {
		return new WP_Error( 'bt_mcp_bad_email', 'A valid email address is required.', array( 'status' => 400 ) );
	}
	if ( username_exists( $login ) ) {
		return new WP_Error( 'bt_mcp_user_exists', 'A user with the login "' . $login . '" already exists.', array( 'status' => 409 ) );
	}
	if ( email_exists( $email ) ) {
		return new WP_Error( 'bt_mcp_user_exists', 'A user with the email "' . $email . '" already exists.', array( 'status' => 409 ) );
	}

	$password = isset( $args['password'] ) && is_scalar( $args['password'] ) ? (string) $args['password'] : '';
	$send     = bt_mcp_users_flag( $args, 'send_email', false );
	if ( '' === $password && ! $send ) {
		return new WP_Error(
			'bt_mcp_missing_password',
			'Pass password, or send_email: true so WordPress emails the new user a link to set one. An account with neither cannot log in, and the failure is silent.',
			array( 'status' => 400 )
		);
	}
	if ( strlen( $password ) > 4096 ) {
		return new WP_Error( 'bt_mcp_too_long', 'password is longer than 4096 characters.', array( 'status' => 413 ) );
	}

	$roles = array();
	foreach ( array( 'role', 'roles' ) as $key ) {
		if ( ! isset( $args[ $key ] ) || '' === $args[ $key ] ) {
			continue;
		}
		$roles = is_array( $args[ $key ] ) ? array_values( $args[ $key ] ) : array( $args[ $key ] );
		break;
	}
	if ( ! $roles ) {
		$roles = array( (string) get_option( 'default_role', 'subscriber' ) );
	}
	if ( count( $roles ) > 5 ) {
		return new WP_Error( 'bt_mcp_too_many_roles', 'roles accepts at most 5 role slugs.', array( 'status' => 400 ) );
	}
	$checked = array();
	foreach ( $roles as $role ) {
		$ok = bt_mcp_users_role_check( $role, 'wp_create_user' );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$checked[] = sanitize_key( (string) $role );
	}
	$checked = array_values( array_unique( $checked ) );

	$userdata = array(
		'user_login' => $login,
		'user_email' => $email,
		'role'       => (string) reset( $checked ),
	);
	if ( '' !== $password ) {
		$userdata['user_pass'] = $password;
	}
	$expected = array();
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

	$user_id = wp_insert_user( $userdata );
	if ( is_wp_error( $user_id ) ) {
		return new WP_Error( 'bt_mcp_create_failed', wp_strip_all_tags( (string) $user_id->get_error_message() ), array( 'status' => 400 ) );
	}
	$user_id = (int) $user_id;

	// wp_insert_user() takes one role. Apply any further requested roles.
	if ( count( $checked ) > 1 ) {
		$role_user = get_userdata( $user_id );
		if ( $role_user && method_exists( $role_user, 'add_role' ) ) {
			foreach ( array_slice( $checked, 1 ) as $extra ) {
				$role_user->add_role( $extra );
			}
		}
	}

	if ( $send && function_exists( 'wp_new_user_notification' ) ) {
		wp_new_user_notification( $user_id, null, 'both' );
	}

	$fresh = get_userdata( $user_id );
	if ( ! $fresh ) {
		return new WP_Error( 'bt_mcp_create_unverified', 'WordPress reported a new user (ID ' . $user_id . ') but the account cannot be read back. Check the site.', array( 'status' => 500 ) );
	}
	$expected['user_login'] = $login;
	$expected['user_email'] = $email;
	$mismatched             = bt_mcp_users_mismatches( $fresh, $expected );
	$stored_roles           = array_map( 'sanitize_key', array_values( (array) $fresh->roles ) );
	$want_roles             = $checked;
	sort( $stored_roles );
	sort( $want_roles );
	if ( $stored_roles !== $want_roles ) {
		$mismatched[] = 'roles';
	}
	$out                    = bt_mcp_users_shape( $fresh, true );
	$out['created']         = true;
	$out['verified']        = empty( $mismatched );
	$out['mismatched']      = $mismatched;
	$out['notification']    = $send ? 'new_user_email_sent' : 'not_sent';
	return $out;
}

/**
 * wp_update_user: patch one account and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
