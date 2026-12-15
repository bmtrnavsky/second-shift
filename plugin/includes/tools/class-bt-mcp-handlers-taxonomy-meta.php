<?php
/**
 * BT-MCP term meta handlers (3 tools): get, update, delete.
 *
 * Tools here: wp_get_term_meta, wp_update_term_meta, wp_delete_term_meta.
 *
 * Borrow (GPLv2+, paths under upstream/):
 * easy-mcp-ai/includes/tools/taxonomy/class-get-term-meta.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-update-term-meta.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-delete-term-meta.php,
 * easy-mcp-ai/includes/tools/taxonomy/trait-term-meta-auth-guard.php as base: the
 * `single` and `withheld_count` contract, the read gate on the taxonomy's
 * edit_terms capability, the protected-key rule (a protected key needs
 * WordPress' own edit_term_meta/delete_term_meta answer for that term and key,
 * or manage_options when nothing registered the key), the value_format
 * auto/plaintext/json contract, the updated/unchanged pair, the optional exact
 * `value` on delete, and the blocked-key filter.
 *
 * Rewritten, not copied: the trait became plain bt_mcp_tax_* functions (no
 * trait, no Server class dependency), the filter is renamed
 * bt_mcp_term_meta_blocked_key_patterns (WP.org prefix rule), and the
 * "may this connection read term meta" check upstream gets from its own Server
 * class is dropped because gate 1 already answers it. Core term-meta APIs
 * replace Easy's REST round-trip. Input is never wp_unslash()ed and is
 * wp_slash()ed exactly once before update_term_meta()/delete_term_meta(), so
 * backslashes and JSON-looking text round-trip. Unlike the draft, a protected
 * key is not refused for everyone: an administrator (or a key whose registered
 * auth callback grants the caller) may use it, which is what upstream does and
 * what plugins that register `_`-prefixed term meta rely on. Values are capped
 * at BT_MCP_TAX_MAX_META_BYTES in their stored form.
 *
 * Danger: wp_delete_term_meta without `value` removes every row of the key.
 * Both write tools report what actually happened (updated/unchanged/deleted,
 * remaining values) instead of claiming success.
 *
 * Shared helpers live in class-bt-mcp-handlers-taxonomy.php, which this file
 * require_once's.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-taxonomy.php';

/**
 * Whether a term meta key is registered (for this taxonomy or for all).
 *
 * @param string  $key  Meta key.
 * @param WP_Term $term Term object.
 * @return bool
 */
function bt_mcp_tax_meta_registered( $key, $term ) {
	if ( function_exists( 'get_registered_meta_keys' ) ) {
		foreach ( array( (string) $term->taxonomy, '' ) as $subtype ) {
			$registered = get_registered_meta_keys( 'term', $subtype );
			if ( isset( $registered[ $key ] ) ) {
				return true;
			}
		}
	}
	return has_filter( "auth_term_meta_{$key}_for_{$term->taxonomy}" ) || has_filter( "auth_term_meta_{$key}" );
}

/**
 * Read and validate a term meta key, including the blocked-key filter.
 *
 * @param array $args Handler arguments.
 * @return string|WP_Error
 */
function bt_mcp_tax_meta_key( $args ) {
	if ( ! isset( $args['key'] ) || ! is_scalar( $args['key'] ) ) {
		return new WP_Error( 'bt_mcp_missing_key', 'key is required.', array( 'status' => 400 ) );
	}
	$key = sanitize_text_field( (string) $args['key'] );
	if ( '' === $key ) {
		return new WP_Error( 'bt_mcp_missing_key', 'key cannot be empty.', array( 'status' => 400 ) );
	}
	if ( 0 === strpos( $key, '_yoast_wpseo_' ) && class_exists( 'WPSEO_Taxonomy_Meta' ) ) {
		return new WP_Error(
			'bt_mcp_yoast_term_meta',
			'Yoast SEO does not read term meta "' . $key . '": it keeps category and tag SEO in its own settings, so this write would change nothing on the site.',
			array( 'status' => 400 )
		);
	}
	$blocked = apply_filters( 'bt_mcp_term_meta_blocked_key_patterns', array() );
	foreach ( (array) $blocked as $pattern ) {
		if ( ! is_string( $pattern ) || '' === $pattern ) {
			continue;
		}
		$regex = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '$#';
		if ( preg_match( $regex, $key ) ) {
			return new WP_Error( 'bt_mcp_protected_meta', 'This meta key cannot be changed through MCP.', array( 'status' => 403 ) );
		}
	}
	return $key;
}

/**
 * Gate a protected term meta key the way core and the upstream trait do.
 *
 * @param string  $key  Meta key.
 * @param WP_Term $term Term object.
 * @param string  $cap  'edit_term_meta' or 'delete_term_meta'.
 * @return true|WP_Error
 */
function bt_mcp_tax_meta_key_allowed( $key, $term, $cap ) {
	if ( ! is_protected_meta( $key, 'term' ) ) {
		return true;
	}
	$term_id = (int) $term->term_id;
	if ( current_user_can( $cap, $term_id, $key ) ) {
		return true;
	}
	if ( bt_mcp_tax_meta_registered( $key, $term ) ) {
		return new WP_Error(
			'bt_mcp_protected_meta',
			'WordPress refused ' . $cap . ' for the protected key "' . $key . '" on this term: the key is registered and its auth callback (or an auth_term_meta filter) denied the current user.',
			array( 'status' => 403 )
		);
	}
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_protected_meta',
		'Protected meta keys require manage_options when nothing registers them, and no plugin registers "' . $key . '" for taxonomy ' . $term->taxonomy . '.',
		array( 'status' => 403 )
	);
}

/**
 * The form a value takes in the database, for comparing an intended write.
 *
 * @param mixed $value Value.
 * @return string
 */
function bt_mcp_tax_meta_stored_form( $value ) {
	if ( is_array( $value ) || is_object( $value ) ) {
		return maybe_serialize( $value );
	}
	if ( is_bool( $value ) ) {
		return $value ? '1' : '';
	}
	if ( null === $value ) {
		return '';
	}
	return (string) $value;
}

/**
 * Turn the sent value into the value to store, per value_format.
 *
 * @param mixed  $value  Value as sent (decoded JSON).
 * @param string $format auto, plaintext or json.
 * @return mixed|WP_Error
 */
function bt_mcp_tax_meta_value_to_store( $value, $format ) {
	if ( 'plaintext' === $format ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'value_format plaintext stores text as sent; an array or object cannot be plain text. Send it with value_format auto or json.',
				array( 'status' => 400 )
			);
		}
		$stored = $value;
	} elseif ( 'json' === $format ) {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			if ( null === $decoded ) {
				return new WP_Error(
					'bt_mcp_bad_arg',
					'value_format json: value is not valid JSON, or is JSON null (there is no null meta value to store; use wp_delete_term_meta to remove the key).',
					array( 'status' => 400 )
				);
			}
			$value = $decoded;
		} elseif ( is_object( $value ) ) {
			$value = json_decode( wp_json_encode( $value ), true );
		}
		$stored = $value;
	} else {
		if ( is_object( $value ) ) {
			$value = json_decode( wp_json_encode( $value ), true );
		}
		$stored = $value;
		if ( is_string( $stored ) ) {
			$lead = ltrim( $stored );
			if ( '' !== $lead && ( '[' === $lead[0] || '{' === $lead[0] ) ) {
				$decoded = json_decode( $stored, true );
				if ( is_array( $decoded ) ) {
					$stored = $decoded;
				}
			}
		}
	}

	if ( strlen( bt_mcp_tax_meta_stored_form( $stored ) ) > BT_MCP_TAX_MAX_META_BYTES ) {
		return new WP_Error(
			'bt_mcp_too_large',
			'The stored value would exceed ' . BT_MCP_TAX_MAX_META_BYTES . ' bytes.',
			array( 'status' => 413 )
		);
	}
	return $stored;
}

/**
 * Whether every stored row of a key already equals the intended value.
 *
 * @param int    $term_id  Term ID.
 * @param string $key      Meta key.
 * @param mixed  $value    Value intended (unslashed).
 * @param string $taxonomy Taxonomy slug.
 * @return bool
 */
function bt_mcp_tax_meta_already_stored( $term_id, $key, $value, $taxonomy ) {
	$rows = get_term_meta( $term_id, $key, false );
	if ( ! is_array( $rows ) || empty( $rows ) ) {
		return false;
	}
	$intended = bt_mcp_tax_meta_stored_form( sanitize_meta( $key, $value, 'term', $taxonomy ) );
	foreach ( $rows as $row ) {
		if ( bt_mcp_tax_meta_stored_form( $row ) !== $intended ) {
			return false;
		}
	}
	return true;
}

/**
 * wp_get_term_meta: read one key or every key of a term.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_term_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_term_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$taxonomy = '';
	if ( isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) && '' !== trim( (string) $args['taxonomy'] ) ) {
		$resolved = bt_mcp_tax_resolve( $args['taxonomy'] );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$taxonomy = $resolved;
	}
	$term = bt_mcp_tax_term( $args, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$tax = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( $tax->cap->edit_terms ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'Reading term meta needs ' . $tax->cap->edit_terms . ' for taxonomy ' . $tax->name . '.',
			array( 'status' => 403 )
		);
	}

	$term_id = (int) $term->term_id;
	$key     = isset( $args['key'] ) && is_scalar( $args['key'] ) ? sanitize_text_field( (string) $args['key'] ) : '';
	$single_sent = array_key_exists( 'single', $args ) && null !== $args['single'];
	if ( $single_sent && '' === $key ) {
		return new WP_Error(
			'bt_mcp_bad_arg',
			'single applies only together with key: without key every value of every key is returned already.',
			array( 'status' => 400 )
		);
	}

	if ( '' !== $key ) {
		if ( is_protected_meta( $key, 'term' ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'bt_mcp_protected_meta', 'Protected meta keys require administrator privileges.', array( 'status' => 403 ) );
		}
		$single = $single_sent ? rest_sanitize_boolean( $args['single'] ) : true;
		$value  = get_term_meta( $term_id, $key, $single );
		if ( is_string( $value ) ) {
			$value = maybe_unserialize( $value );
		} elseif ( is_array( $value ) ) {
			$value = array_map( 'maybe_unserialize', $value );
		}
		return array(
			'term_id'  => $term_id,
			'taxonomy' => $tax->name,
			'key'      => $key,
			'value'    => $value,
		);
	}

	$all      = get_term_meta( $term_id );
	$meta     = array();
	$withheld = 0;
	$admin    = current_user_can( 'manage_options' );
	foreach ( (array) $all as $meta_key => $values ) {
		if ( is_protected_meta( $meta_key, 'term' ) && ! $admin ) {
			++$withheld;
			continue;
		}
		$values           = array_map( 'maybe_unserialize', (array) $values );
		$meta[ $meta_key ] = ( 1 === count( $values ) ) ? $values[0] : $values;
	}

	return array(
		'term_id'        => $term_id,
		'taxonomy'       => $tax->name,
		'meta'           => $meta,
		'withheld_count' => $withheld,
	);
}

/**
 * wp_update_term_meta: write one term meta key.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_term_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_term_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! array_key_exists( 'value', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'value is required (use wp_delete_term_meta to remove the key).', array( 'status' => 400 ) );
	}
	if ( null === $args['value'] ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'value cannot be null. Use wp_delete_term_meta to remove the key.', array( 'status' => 400 ) );
	}

	$key = bt_mcp_tax_meta_key( $args );
	if ( is_wp_error( $key ) ) {
		return $key;
	}

	$format = 'auto';
	if ( isset( $args['value_format'] ) && null !== $args['value_format'] ) {
		$format = is_string( $args['value_format'] ) ? strtolower( $args['value_format'] ) : '';
		if ( ! in_array( $format, array( 'auto', 'plaintext', 'json' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'value_format must be auto, plaintext or json.', array( 'status' => 400 ) );
		}
	}

	$term = bt_mcp_tax_term( $args, '' );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$term_id = (int) $term->term_id;
	$tax     = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( $tax->cap->edit_terms ) || ! current_user_can( 'edit_term', $term_id ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot edit term meta for term ' . $term_id . ' (needs ' . $tax->cap->edit_terms . ').',
			array( 'status' => 403 )
		);
	}

	$allowed = bt_mcp_tax_meta_key_allowed( $key, $term, 'edit_term_meta' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$stored = bt_mcp_tax_meta_value_to_store( $args['value'], $format );
	if ( is_wp_error( $stored ) ) {
		return $stored;
	}

	$result    = update_term_meta( $term_id, wp_slash( $key ), wp_slash( $stored ) );
	$unchanged = ( false === $result ) && bt_mcp_tax_meta_already_stored( $term_id, $key, $stored, $tax->name );

	return array(
		'updated'   => ( false !== $result ),
		'unchanged' => $unchanged,
		'term_id'   => $term_id,
		'taxonomy'  => $tax->name,
		'key'       => $key,
		'value'     => maybe_unserialize( get_term_meta( $term_id, $key, true ) ),
	);
}

/**
 * wp_delete_term_meta: delete one term meta key, optionally one exact value.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_term_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_term_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( empty( $args['key'] ) ) {
		return new WP_Error( 'bt_mcp_missing_key', 'key is required.', array( 'status' => 400 ) );
	}

	$term = bt_mcp_tax_term( $args, '' );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$term_id = (int) $term->term_id;
	$tax     = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( $tax->cap->edit_terms ) || ! current_user_can( 'edit_term', $term_id ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot delete term meta for term ' . $term_id . ' (needs ' . $tax->cap->edit_terms . ').',
			array( 'status' => 403 )
		);
	}

	$key = bt_mcp_tax_meta_key( $args );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	$allowed = bt_mcp_tax_meta_key_allowed( $key, $term, 'delete_term_meta' );
	if ( is_wp_error( $allowed ) ) {
		return $allowed;
	}

	$value_provided = array_key_exists( 'value', $args ) && null !== $args['value'];
	if ( $value_provided ) {
		$deleted = delete_term_meta( $term_id, wp_slash( $key ), wp_slash( $args['value'] ) );
	} else {
		$deleted = delete_term_meta( $term_id, wp_slash( $key ) );
	}

	$remaining = get_term_meta( $term_id, $key, false );

	return array(
		'deleted'        => (bool) $deleted,
		'term_id'        => $term_id,
		'taxonomy'       => $tax->name,
		'key'            => $key,
		'value_provided' => $value_provided,
		'remaining'      => array_map( 'maybe_unserialize', (array) $remaining ),
	);
}
