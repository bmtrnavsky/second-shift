<?php
/**
 * BT-MCP author social handlers (2 tools): wp_get_author_social and
 * wp_update_author_social.
 *
 * Scope: the three Rank Math author-profile fields that end up in the Person
 * schema node (includes/modules/schema/snippets/class-author.php):
 *
 *   twitter                   a bare handle; Rank Math prefixes
 *                             https://twitter.com/ onto it, so a stored URL
 *                             renders as https://twitter.com/https://x.com/...
 *   facebook                  an http(s) profile URL
 *   additional_profile_urls   extra URLs, space-separated (that is what Rank
 *                             Math's own admin save path writes:
 *                             class-admin.php:81-82; the reader at
 *                             class-author.php:76-79 does explode(' '))
 *
 * `additional_profiles` is accepted as an input/output alias for
 * additional_profile_urls; nothing is ever written under that name.
 *
 * Guardrails mirror wp_update_rankmath_globals:
 * - explicit allowlist, everything else refused by name (bt_mcp_unknown_field);
 * - validation of every value before the first write;
 * - dry_run by default at the catalog layer, so a call without dry_run:false
 *   reports the diff and writes nothing;
 * - dangerous + rule A3, so an apply needs the designated admin and waits
 *   for the owner's approval in Safe and Smart;
 * - per-key write, read back, and a mismatch restores the previous values
 *   (deleting keys that did not exist) and returns bt_mcp_write_mismatch;
 * - null is the undo shape for "the key was not stored": it deletes the row.
 *
 * `edit_user` on the target account is required on top of the catalog
 * capability, matching wp_get_user_meta.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// bt_mcp_social_network_for_host(): the same host map the globals validator
// uses, so an extra profile is checked against one allowlist, not two.
require_once __DIR__ . '/class-bt-mcp-handlers-rankmath-globals.php';

/**
 * Writable field allowlist.
 *
 * @return array Field => spec.
 */
function bt_mcp_author_social_fields() {
	return array(
		'twitter'                 => array(
			'type'    => 'handle',
			'label'   => 'X/Twitter handle (a full x.com or twitter.com URL is reduced to the handle)',
			'network' => 'x',
			'max'     => 15,
		),
		'facebook'                => array(
			'type'  => 'url',
			'label' => 'Facebook profile URL (http or https)',
		),
		'additional_profile_urls' => array(
			'type'  => 'urls',
			'label' => 'Additional profile URLs (one per line, stored space-separated)',
		),
	);
}

/**
 * Input names that map onto a stored key.
 *
 * @return array Alias => canonical.
 */
function bt_mcp_author_social_aliases() {
	return array( 'additional_profiles' => 'additional_profile_urls' );
}

/**
 * Canonical stored key for a field name, or '' when it is not allowlisted.
 *
 * @param string $field Field name.
 * @return string
 */
function bt_mcp_author_social_meta_key( $field ) {
	$field   = (string) $field;
	$aliases = bt_mcp_author_social_aliases();
	if ( isset( $aliases[ $field ] ) ) {
		return $aliases[ $field ];
	}
	$fields = bt_mcp_author_social_fields();
	return isset( $fields[ $field ] ) ? $field : '';
}

/**
 * Reduce a Twitter input to the bare handle Rank Math expects.
 *
 * Accepts a bare handle, @handle, or a URL on x.com / twitter.com (including
 * the already-broken https://twitter.com/https://x.com/<handle> shape, where
 * the handle is the last path segment). Anything else is refused: the host is
 * checked exactly, so lookalikes (xx.com, x.com.evil.test) never pass.
 *
 * @param mixed $raw Raw input.
 * @return string|WP_Error
 */
function bt_mcp_author_social_handle( $raw ) {
	if ( is_array( $raw ) || is_object( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_value', 'twitter takes a handle or an x.com/twitter.com URL.', array( 'status' => 400 ) );
	}
	$value = trim( (string) $raw );
	if ( '' === $value ) {
		return '';
	}

	$candidate = $value;
	if ( preg_match( '#^https?://#i', $value ) ) {
		$host = strtolower( (string) wp_parse_url( $value, PHP_URL_HOST ) );
		$host = preg_replace( '/^(?:www|m)\./', '', $host );
		if ( 'x.com' !== $host && 'twitter.com' !== $host ) {
			return new WP_Error( 'bt_mcp_bad_value', 'twitter URLs must be on x.com or twitter.com (got ' . ( '' !== $host ? $host : 'no host' ) . ').', array( 'status' => 400 ) );
		}
		$segments  = array_values( array_filter( explode( '/', (string) wp_parse_url( $value, PHP_URL_PATH ) ), 'strlen' ) );
		$candidate = $segments ? (string) end( $segments ) : '';
	}

	$candidate = ltrim( trim( $candidate ), '@' );
	if ( ! preg_match( '/^[A-Za-z0-9_]{1,15}$/', $candidate ) ) {
		return new WP_Error( 'bt_mcp_bad_value', 'twitter must be a handle of 1-15 letters, digits or underscores.', array( 'status' => 400 ) );
	}
	return $candidate;
}

/**
 * Validate one field value.
 *
 * null is the undo shape for "this key was not stored" (delete on apply).
 *
 * @param string $field Canonical field name.
 * @param mixed  $raw   Raw input.
 * @return string|null|WP_Error
 */
function bt_mcp_author_social_validate( $field, $raw ) {
	$fields = bt_mcp_author_social_fields();
	if ( ! isset( $fields[ $field ] ) ) {
		return new WP_Error( 'bt_mcp_unknown_field', '"' . $field . '" is not allowlisted.', array( 'status' => 400 ) );
	}
	if ( null === $raw ) {
		return null;
	}
	$type = $fields[ $field ]['type'];

	if ( 'handle' === $type ) {
		return bt_mcp_author_social_handle( $raw );
	}

	if ( 'url' === $type ) {
		if ( ! is_string( $raw ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' takes an absolute http(s) URL, or an empty string to clear it.', array( 'status' => 400 ) );
		}
		$value = trim( $raw );
		if ( '' === $value ) {
			return '';
		}
		$url = esc_url_raw( $value );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' must be an absolute http(s) URL.', array( 'status' => 400 ) );
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$host = preg_replace( '/^(?:www|m)\./', '', $host );
		if ( 'facebook.com' !== $host && 'fb.com' !== $host ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' must be a facebook.com URL (got ' . ( '' !== $host ? $host : 'no host' ) . ').', array( 'status' => 400 ) );
		}
		return $url;
	}

	// urls: one per line (or already space-separated, which is how Rank Math
	// stores them). Every entry must map to an allowlisted network.
	if ( '' === $raw || array() === $raw ) {
		return '';
	}
	$rows = array();
	if ( is_string( $raw ) ) {
		$rows = preg_split( '/\s+/', trim( $raw ) );
	} elseif ( is_array( $raw ) ) {
		foreach ( $raw as $row ) {
			if ( is_string( $row ) ) {
				$rows[] = $row;
				continue;
			}
			if ( is_array( $row ) && isset( $row['url'] ) && is_string( $row['url'] ) ) {
				// Legacy {network,url} rows: the URL decides the network, so a
				// mismatched label cannot smuggle a host past the map.
				$rows[] = $row['url'];
				continue;
			}
			return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a list of URLs (or one URL per line).', array( 'status' => 400 ) );
		}
	} else {
		return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a list of URLs (or one URL per line).', array( 'status' => 400 ) );
	}

	$urls = array();
	$seen = array();
	foreach ( $rows as $row ) {
		$row = trim( (string) $row );
		if ( '' === $row ) {
			continue;
		}
		$url = esc_url_raw( $row );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' contains a value that is not an absolute http(s) URL.', array( 'status' => 400 ) );
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === bt_mcp_social_network_for_host( $host ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' has an unrecognized network for ' . ( '' !== $host ? $host : 'a value' ) . '. Allowed: the social hosts Rank Math writes to sameAs.', array( 'status' => 400 ) );
		}
		if ( isset( $seen[ $url ] ) ) {
			continue;
		}
		$seen[ $url ] = true;
		$urls[]       = $url;
	}
	// Rank Math stores this meta as a space-separated string.
	return implode( ' ', $urls );
}

/**
 * Stored values plus existence flags for the allowlisted keys.
 *
 * @param int $user_id User ID.
 * @return array [ values, exists ]
 */
function bt_mcp_author_social_state( $user_id ) {
	$values = array();
	$exists = array();
	foreach ( array_keys( bt_mcp_author_social_fields() ) as $key ) {
		$has            = metadata_exists( 'user', $user_id, $key );
		$exists[ $key ] = $has;
		$values[ $key ] = $has ? get_user_meta( $user_id, $key, true ) : '';
	}
	return array( $values, $exists );
}

/**
 * Parse the stored additional_profile_urls string into network/url rows.
 *
 * @param string $value Stored value.
 * @return array List of {network, url}.
 */
function bt_mcp_author_social_profiles( $value ) {
	$out = array();
	foreach ( preg_split( '/\s+/', trim( (string) $value ) ) as $url ) {
		if ( '' === $url ) {
			continue;
		}
		$out[] = array(
			'network' => bt_mcp_social_network_for_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ),
			'url'     => $url,
		);
	}
	return $out;
}

/**
 * Resolve the target user.
 *
 * @param array  $args Args.
 * @param string $tool Tool name (error message context).
 * @return int|WP_Error
 */
function bt_mcp_author_social_user( $args, $tool ) {
	$has_id  = isset( $args['user_id'] ) && '' !== $args['user_id'];
	$has_alt = isset( $args['id'] ) && '' !== $args['id'];
	if ( ! $has_id && ! $has_alt ) {
		return new WP_Error( 'bt_mcp_bad_args', $tool . ' needs user_id (the account whose social profiles change).', array( 'status' => 400 ) );
	}
	$raw = $has_id ? $args['user_id'] : $args['id'];
	if ( is_bool( $raw ) || ! is_scalar( $raw ) || ! is_numeric( $raw ) || (string) (int) $raw !== (string) $raw ) {
		return new WP_Error( 'bt_mcp_bad_args', 'user_id must be a whole number.', array( 'status' => 400 ) );
	}
	if ( $has_id && $has_alt && (string) $args['user_id'] !== (string) $args['id'] ) {
		return new WP_Error( 'bt_mcp_bad_args', 'user_id and id disagree; send one of them.', array( 'status' => 400 ) );
	}
	$id = (int) $raw;
	if ( $id <= 0 || ! get_userdata( $id ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'No user with that ID.', array( 'status' => 404 ) );
	}
	return $id;
}

/**
 * wp_get_author_social.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_author_social( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_author_social' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_reject_unknown_args( $args, array( 'user_id', 'id', 'fields' ), 'wp_get_author_social' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$user_id = bt_mcp_author_social_user( $args, 'wp_get_author_social' );
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this account\'s social profiles (needs edit_user).', array( 'status' => 403 ) );
	}

	$fields = bt_mcp_author_social_fields();
	$wanted = array_keys( $fields );
	if ( isset( $args['fields'] ) ) {
		if ( ! is_array( $args['fields'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'fields must be a list of field names.', array( 'status' => 400 ) );
		}
		$refused = array();
		foreach ( $args['fields'] as $field ) {
			if ( '' === bt_mcp_author_social_meta_key( $field ) ) {
				$refused[] = is_scalar( $field ) ? (string) $field : '?';
			}
		}
		if ( $refused ) {
			return new WP_Error( 'bt_mcp_unknown_field', 'Not allowlisted: ' . implode( ', ', $refused ) . '. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
		}
		$wanted = array_values( array_unique( array_map( 'bt_mcp_author_social_meta_key', $args['fields'] ) ) );
	}

	list( $values, $exists ) = bt_mcp_author_social_state( $user_id );
	$stored                  = array();
	foreach ( $wanted as $key ) {
		$stored[ $key ] = $values[ $key ];
	}
	$user = get_userdata( $user_id );

	$schema = array();
	foreach ( $fields as $field => $spec ) {
		$schema[ $field ] = array( 'type' => $spec['type'], 'label' => $spec['label'] );
		if ( isset( $spec['max'] ) ) {
			$schema[ $field ]['max_length'] = $spec['max'];
		}
	}

	return array(
		'plugin'     => 'rankmath',
		'scope'      => 'author',
		'user_id'    => (int) $user_id,
		'user_login' => isset( $user->user_login ) ? (string) $user->user_login : '',
		'stored'     => $stored,
		'exists'     => $exists,
		'social'     => array(
			'twitter'                 => bt_mcp_author_social_handle( $values['twitter'] ),
			'facebook'                => $values['facebook'],
			'additional_profile_urls' => $values['additional_profile_urls'],
		),
		'profiles'   => bt_mcp_author_social_profiles( $values['additional_profile_urls'] ),
		'fields'     => $schema,
		'alias'      => bt_mcp_author_social_aliases(),
		'note'       => 'Values are the stored user meta, not the rendered Person node. Rank Math prefixes https://twitter.com/ onto the stored twitter value, so it must be a bare handle.',
	);
}

/**
 * wp_update_author_social.
 *
 * Accepts values inside a `values` object or as top-level field arguments.
 * Every value is validated before the first write.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_author_social( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_author_social' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$fields  = bt_mcp_author_social_fields();
	$aliases = bt_mcp_author_social_aliases();
	$allowed = array_merge( array_keys( $fields ), array_keys( $aliases ), array( 'user_id', 'id', 'values', 'dry_run' ) );
	$unknown = bt_mcp_reject_unknown_args( $args, $allowed, 'wp_update_author_social' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$user_id = bt_mcp_author_social_user( $args, 'wp_update_author_social' );
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}
	if ( ! current_user_can( 'edit_user', $user_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change this account\'s social profiles (needs edit_user).', array( 'status' => 403 ) );
	}

	$input = array();
	if ( isset( $args['values'] ) ) {
		if ( ! is_array( $args['values'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'values must be an object of field => value.', array( 'status' => 400 ) );
		}
		foreach ( $args['values'] as $field => $value ) {
			$field = (string) $field;
			if ( '' === bt_mcp_author_social_meta_key( $field ) ) {
				$input[ $field ] = $value; // Rejected by name below, with the allowlist.
				continue;
			}
			$canonical = bt_mcp_author_social_meta_key( $field );
			if ( array_key_exists( $canonical, $input ) ) {
				return new WP_Error( 'bt_mcp_conflicting_args', '"' . $canonical . '" was sent twice inside values (the alias and the stored key). Send it once.', array( 'status' => 400 ) );
			}
			$input[ $canonical ] = $value;
		}
	}
	foreach ( array_merge( array_keys( $fields ), array_keys( $aliases ) ) as $field ) {
		if ( ! array_key_exists( $field, $args ) ) {
			continue;
		}
		$canonical = bt_mcp_author_social_meta_key( $field );
		if ( array_key_exists( $canonical, $input ) ) {
			return new WP_Error( 'bt_mcp_conflicting_args', '"' . $field . '" was sent both at the top level and inside values. Send it once.', array( 'status' => 400 ) );
		}
		$input[ $canonical ] = $args[ $field ];
	}

	if ( ! $input ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'No field supplied. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
	}

	$dry_run = ! array_key_exists( 'dry_run', $args ) || null === $args['dry_run'] || '' === $args['dry_run']
		? true
		: BT_MCP_Risk::truthy( $args['dry_run'] );

	list( $before_values, $before_exists ) = bt_mcp_author_social_state( $user_id );

	$validated = array();
	$changes   = array();
	$unchanged = array();
	foreach ( $input as $field => $raw ) {
		$field = (string) $field;
		if ( '' === bt_mcp_author_social_meta_key( $field ) ) {
			return new WP_Error( 'bt_mcp_unknown_field', '"' . $field . '" is not allowlisted. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
		}
		$clean = bt_mcp_author_social_validate( $field, $raw );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$before = $before_exists[ $field ] ? $before_values[ $field ] : null;
		if ( null === $clean && ! $before_exists[ $field ] ) {
			$unchanged[] = $field;
			continue;
		}
		if ( null !== $clean && $before_exists[ $field ] && (string) $before === (string) $clean ) {
			$unchanged[] = $field;
			continue;
		}
		$validated[ $field ] = $clean;
		$changes[ $field ]   = array( 'from' => $before, 'to' => $clean );
	}

	if ( ! $validated ) {
		return array(
			'plugin'    => 'rankmath',
			'scope'     => 'author',
			'user_id'   => (int) $user_id,
			'dry_run'   => $dry_run,
			'changed'   => false,
			'unchanged' => $unchanged,
			'changes'   => array(),
			'saved'     => $before_values,
			'note'      => 'Every supplied value already matched the stored value.',
		);
	}

	if ( $dry_run ) {
		return array(
			'plugin'       => 'rankmath',
			'scope'        => 'author',
			'user_id'      => (int) $user_id,
			'dry_run'      => true,
			'changed'      => false,
			'would_change' => array_keys( $validated ),
			'changes'      => $changes,
			'unchanged'    => $unchanged,
			'preview'      => $before_values,
			'note'         => 'Dry run: nothing was written. Send dry_run false (and carry the owner approval) to apply.',
		);
	}

	foreach ( $validated as $field => $clean ) {
		if ( null === $clean ) {
			delete_user_meta( $user_id, $field );
			continue;
		}
		update_user_meta( $user_id, $field, $clean );
	}

	list( $after_values, $after_exists ) = bt_mcp_author_social_state( $user_id );
	$mismatch = array();
	foreach ( $validated as $field => $clean ) {
		$after = $after_exists[ $field ] ? $after_values[ $field ] : null;
		if ( null === $clean ? null !== $after : ( ! $after_exists[ $field ] || (string) $after !== (string) $clean ) ) {
			$mismatch[ $field ] = array( 'expected' => $clean, 'stored' => $after );
		}
	}
	if ( $mismatch ) {
		// Restore every key this call touched: a key that did not exist before
		// is deleted, never left behind as an empty string.
		foreach ( $validated as $field => $clean ) {
			if ( ! $before_exists[ $field ] ) {
				delete_user_meta( $user_id, $field );
				continue;
			}
			update_user_meta( $user_id, $field, $before_values[ $field ] );
		}
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'WordPress stored a different value for: ' . implode( ', ', array_keys( $mismatch ) ) . '. The previous values were restored.',
			array( 'status' => 500, 'restored' => true, 'mismatch' => $mismatch )
		);
	}

	return array(
		'plugin'         => 'rankmath',
		'scope'          => 'author',
		'user_id'        => (int) $user_id,
		'dry_run'        => false,
		'changed'        => true,
		'changed_fields' => array_keys( $validated ),
		'changes'        => $changes,
		'unchanged'      => $unchanged,
		'saved'          => $after_values,
		'verified'       => true,
	);
}
