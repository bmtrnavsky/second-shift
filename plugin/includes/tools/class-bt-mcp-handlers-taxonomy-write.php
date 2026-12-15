<?php
/**
 * BT-MCP taxonomy write handlers (9 tools): term, category and tag writes.
 *
 * Tools here: wp_create_term, wp_update_term, wp_delete_term,
 * wp_create_category, wp_update_category, wp_delete_category,
 * wp_create_tag, wp_update_tag, wp_delete_tag.
 *
 * Borrow (GPLv2+, paths under upstream/):
 * easy-mcp-ai/includes/tools/taxonomy/class-create-term.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-update-term.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-delete-term.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-create-category.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-update-category.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-delete-category.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-create-tag.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-update-tag.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-delete-tag.php as base: argument
 * names (name/slug/description/parent, category_id, tag_id, reassign), patch
 * semantics for description, the changed flag, the default-category refusal
 * and the reassign-only-unattached rule.
 *
 * Rewritten, not copied: core wp_insert_term()/wp_update_term()/wp_delete_term()
 * instead of Easy's REST round-trip, so no rest_base or rest_namespace has to be
 * derived. Creation and editing are gated on the taxonomy's edit_terms (what
 * core's REST terms controller requires) plus the edit_term meta capability,
 * not on manage_terms as the draft did - manage_terms is the admin-UI
 * capability and differs on custom taxonomies. Deletion is gated on
 * delete_terms plus delete_term, refuses the default category, and honours
 * `reassign`. Input is never wp_unslash()ed (the dispatcher hands decoded
 * values) and is wp_slash()ed exactly once before the core write, so
 * backslashes round-trip. Descriptions go through wp_kses_post() and are
 * capped at BT_MCP_TAX_MAX_DESCRIPTION_BYTES; names and slugs are capped too.
 * An empty string for name or slug is refused, an empty description preserves
 * the current value, and clear_description=true blanks it - PATCH semantics,
 * the same rule wp_update_post follows.
 *
 * Danger: deletes are irreversible - terms have no trash. wp_delete_term and
 * wp_delete_category also refuse the site's default category, and a delete
 * returns what was deleted (name, slug, count) so the caller can see the blast
 * radius afterwards; there is no dry run, and none is faked.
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
 * Read and validate a term name.
 *
 * @param array $args Handler arguments.
 * @return string|WP_Error
 */
function bt_mcp_tax_name_arg( $args ) {
	if ( ! isset( $args['name'] ) || ! is_scalar( $args['name'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'name is required.', array( 'status' => 400 ) );
	}
	$name = trim( sanitize_text_field( (string) $args['name'] ) );
	if ( '' === $name ) {
		return new WP_Error( 'bt_mcp_missing_args', 'name cannot be empty.', array( 'status' => 400 ) );
	}
	if ( mb_strlen( $name ) > BT_MCP_TAX_MAX_NAME_CHARS ) {
		return new WP_Error(
			'bt_mcp_too_long',
			'name accepts at most ' . BT_MCP_TAX_MAX_NAME_CHARS . ' characters.',
			array( 'status' => 413 )
		);
	}
	return $name;
}

/**
 * Read and validate an optional term slug.
 *
 * @param array $args Handler arguments.
 * @return string|null|WP_Error Null when the argument was not sent.
 */
function bt_mcp_tax_slug_arg( $args ) {
	if ( ! array_key_exists( 'slug', $args ) || null === $args['slug'] ) {
		return null;
	}
	if ( ! is_scalar( $args['slug'] ) ) {
		return new WP_Error( 'bt_mcp_bad_slug', 'slug must be a string.', array( 'status' => 400 ) );
	}
	$raw = (string) $args['slug'];
	if ( '' === trim( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_slug', 'slug cannot be empty: omit it to derive the slug from the name.', array( 'status' => 400 ) );
	}
	$slug = sanitize_title( $raw );
	if ( '' === $slug ) {
		return new WP_Error( 'bt_mcp_bad_slug', 'slug "' . $raw . '" has no usable characters once sanitized.', array( 'status' => 400 ) );
	}
	if ( strlen( $slug ) > BT_MCP_TAX_MAX_SLUG_CHARS ) {
		return new WP_Error(
			'bt_mcp_too_long',
			'slug accepts at most ' . BT_MCP_TAX_MAX_SLUG_CHARS . ' characters.',
			array( 'status' => 413 )
		);
	}
	return $slug;
}

/**
 * Read and validate an optional term description.
 *
 * Empty string means "preserve" - PATCH semantics; clear_description is the
 * way to blank it. Core applies kses again on save; doing it here keeps the
 * read-back honest about what was sent.
 *
 * @param array $args Handler arguments.
 * @return string|null|WP_Error Null when the argument was not sent.
 */
function bt_mcp_tax_description_arg( $args ) {
	if ( ! array_key_exists( 'description', $args ) || null === $args['description'] ) {
		return null;
	}
	if ( ! is_scalar( $args['description'] ) ) {
		return new WP_Error( 'bt_mcp_bad_description', 'description must be a string.', array( 'status' => 400 ) );
	}
	$description = wp_kses_post( (string) $args['description'] );
	if ( strlen( $description ) > BT_MCP_TAX_MAX_DESCRIPTION_BYTES ) {
		return new WP_Error(
			'bt_mcp_too_large',
			'description accepts at most ' . BT_MCP_TAX_MAX_DESCRIPTION_BYTES . ' bytes.',
			array( 'status' => 413 )
		);
	}
	return $description;
}

/**
 * Read and validate an optional parent term ID.
 *
 * @param array       $args    Handler arguments.
 * @param WP_Taxonomy $tax     Taxonomy object.
 * @param int         $term_id Term being edited (0 on create), to refuse cycles.
 * @return int|null|WP_Error Null when the argument was not sent.
 */
function bt_mcp_tax_parent_arg( $args, $tax, $term_id = 0 ) {
	if ( ! array_key_exists( 'parent', $args ) || null === $args['parent'] ) {
		return null;
	}
	if ( empty( $tax->hierarchical ) ) {
		return new WP_Error(
			'bt_mcp_flat_taxonomy',
			'Taxonomy ' . $tax->name . ' is flat (hierarchical is false), so parent does not apply.',
			array( 'status' => 400 )
		);
	}
	$parent = is_scalar( $args['parent'] ) ? absint( $args['parent'] ) : 0;
	if ( 0 === $parent ) {
		return 0;
	}
	if ( $parent === (int) $term_id ) {
		return new WP_Error( 'bt_mcp_bad_parent', 'A term cannot be its own parent.', array( 'status' => 400 ) );
	}
	$target = get_term( $parent, $tax->name );
	if ( ! $target || is_wp_error( $target ) ) {
		return new WP_Error(
			'bt_mcp_bad_parent',
			'Parent term ' . $parent . ' does not exist in taxonomy ' . $tax->name . '.',
			array( 'status' => 400 )
		);
	}
	if ( $term_id > 0 ) {
		$children = get_term_children( (int) $term_id, $tax->name );
		if ( ! is_wp_error( $children ) && in_array( $parent, array_map( 'intval', (array) $children ), true ) ) {
			return new WP_Error(
				'bt_mcp_bad_parent',
				'Term ' . $parent . ' is a descendant of term ' . $term_id . '; moving it there would create a loop.',
				array( 'status' => 400 )
			);
		}
	}
	return $parent;
}

/**
 * Map a core term write error onto an MCP error with a useful status.
 *
 * @param WP_Error $error Error from the core term insert or update call.
 * @return WP_Error
 */
function bt_mcp_tax_write_error( $error ) {
	$code   = $error->get_error_code();
	$data   = $error->get_error_data();
	$status = ( 'term_exists' === $code ) ? 409 : 400;
	$out    = new WP_Error( 'bt_mcp_term_' . $code, $error->get_error_message(), array( 'status' => $status ) );
	if ( is_array( $data ) && isset( $data['term_id'] ) ) {
		$out->add_data( array( 'term_id' => (int) $data['term_id'] ) );
	} elseif ( is_numeric( $data ) ) {
		$out->add_data( array( 'term_id' => (int) $data ) );
	}
	return $out;
}

/**
 * Create one term.
 *
 * @param WP_Taxonomy $tax  Taxonomy object.
 * @param array       $args Handler arguments.
 * @return array|WP_Error Shaped term plus saved_fields.
 */
function bt_mcp_tax_insert( $tax, $args ) {
	if ( ! current_user_can( $tax->cap->edit_terms ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot create terms in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->edit_terms . ').',
			array( 'status' => 403 )
		);
	}

	$name = bt_mcp_tax_name_arg( $args );
	if ( is_wp_error( $name ) ) {
		return $name;
	}
	$slug = bt_mcp_tax_slug_arg( $args );
	if ( is_wp_error( $slug ) ) {
		return $slug;
	}
	$description = bt_mcp_tax_description_arg( $args );
	if ( is_wp_error( $description ) ) {
		return $description;
	}
	$parent = bt_mcp_tax_parent_arg( $args, $tax );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}

	$term_args = array();
	if ( null !== $slug ) {
		$term_args['slug'] = $slug;
	}
	if ( null !== $description && '' !== $description ) {
		$term_args['description'] = $description;
	}
	if ( null !== $parent ) {
		$term_args['parent'] = (int) $parent;
	}

	$result = wp_insert_term( wp_slash( $name ), $tax->name, wp_slash( $term_args ) );
	if ( is_wp_error( $result ) ) {
		return bt_mcp_tax_write_error( $result );
	}

	$term = get_term( (int) $result['term_id'], $tax->name );
	if ( ! $term || is_wp_error( $term ) ) {
		return new WP_Error(
			'bt_mcp_term_create_unverified',
			'Term was created but could not be read back.',
			array( 'status' => 500 )
		);
	}

	$out                     = bt_mcp_tax_shape( $term, true );
	$out['created']          = true;
	$out['saved_fields']     = bt_mcp_tax_saved_fields( $term );
	$out['term_taxonomy_id'] = isset( $result['term_taxonomy_id'] ) ? (int) $result['term_taxonomy_id'] : null;
	return $out;
}

/**
 * Update one term with PATCH semantics.
 *
 * @param WP_Term $term Term object, before the write.
 * @param array   $args Handler arguments.
 * @return array|WP_Error Shaped term plus changed and saved_fields.
 */
function bt_mcp_tax_update( $term, $args ) {
	$tax = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	$term_id = (int) $term->term_id;
	if ( ! current_user_can( $tax->cap->edit_terms ) || ! current_user_can( 'edit_term', $term_id ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot edit term ' . $term_id . ' in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->edit_terms . ').',
			array( 'status' => 403 )
		);
	}

	$fields      = array();
	$clear       = ! empty( $args['clear_description'] ) && rest_sanitize_boolean( $args['clear_description'] );
	$description = bt_mcp_tax_description_arg( $args );

	if ( is_wp_error( $description ) ) {
		return $description;
	}
	if ( $clear ) {
		if ( null !== $description && '' !== $description ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'clear_description cannot be combined with a non-empty description: send one or the other.',
				array( 'status' => 400 )
			);
		}
		$fields['description'] = '';
	} elseif ( null !== $description && '' !== $description ) {
		$fields['description'] = $description;
	}

	if ( array_key_exists( 'name', $args ) ) {
		$name = bt_mcp_tax_name_arg( $args );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$fields['name'] = $name;
	}

	if ( array_key_exists( 'slug', $args ) ) {
		if ( ! is_scalar( $args['slug'] ) && null !== $args['slug'] ) {
			return new WP_Error( 'bt_mcp_bad_slug', 'slug must be a string.', array( 'status' => 400 ) );
		}
		if ( null === $args['slug'] || '' === trim( (string) $args['slug'] ) ) {
			return new WP_Error( 'bt_mcp_bad_slug', 'slug cannot be empty: omit it to keep the current slug.', array( 'status' => 400 ) );
		}
		$slug = bt_mcp_tax_slug_arg( $args );
		if ( is_wp_error( $slug ) ) {
			return $slug;
		}
		$fields['slug'] = $slug;
	}

	$parent = bt_mcp_tax_parent_arg( $args, $tax, $term_id );
	if ( is_wp_error( $parent ) ) {
		return $parent;
	}
	if ( null !== $parent ) {
		$fields['parent'] = (int) $parent;
	}

	if ( empty( $fields ) ) {
		return new WP_Error(
			'bt_mcp_no_fields',
			'At least one updateable field (name, slug, description, parent, clear_description) must be provided.',
			array( 'status' => 400 )
		);
	}

	$before = array(
		'name'        => (string) $term->name,
		'slug'        => (string) $term->slug,
		'description' => (string) $term->description,
		'parent'      => (int) $term->parent,
	);

	$result = wp_update_term( $term_id, $tax->name, wp_slash( $fields ) );
	if ( is_wp_error( $result ) ) {
		return bt_mcp_tax_write_error( $result );
	}

	$saved = get_term( $term_id, $tax->name );
	if ( ! $saved || is_wp_error( $saved ) ) {
		return new WP_Error(
			'bt_mcp_term_update_unverified',
			'Term was updated but could not be read back.',
			array( 'status' => 500 )
		);
	}

	$changed = $before['name'] !== (string) $saved->name
		|| $before['slug'] !== (string) $saved->slug
		|| $before['description'] !== (string) $saved->description
		|| $before['parent'] !== (int) $saved->parent;

	$out                 = bt_mcp_tax_shape( $saved, true );
	// Sent-vs-stored: core can rewrite a slug (uniqueness suffix) or sanitise a name.
	$adjusted = array();
	foreach ( $fields as $field => $sent ) {
		$stored = 'parent' === $field ? (int) $saved->parent : (string) $saved->$field;
		$norm   = static function ( $v ) {
			return is_int( $v ) ? $v : trim( wp_specialchars_decode( (string) $v ) );
		};
		if ( $norm( $stored ) !== $norm( 'parent' === $field ? (int) $sent : (string) $sent ) ) {
			$adjusted[ $field ] = $stored;
		}
	}
	$out['updated']      = empty( $adjusted );
	$out['verified']     = empty( $adjusted );
	$out['adjusted']     = $adjusted;
	$out['changed']      = $changed;
	$out['saved_fields'] = bt_mcp_tax_saved_fields( $saved );
	if ( $adjusted ) {
		$out['notice'] = 'WordPress stored different values than were sent for: ' . implode( ', ', array_keys( $adjusted ) ) . '. See adjusted and saved_fields.';
	} elseif ( ! $changed ) {
		$out['notice'] = 'The term already had every value sent, so nothing changed.';
	}
	return $out;
}

/**
 * Delete one term.
 *
 * @param WP_Term $term Term object, before the delete.
 * @param array   $args Handler arguments.
 * @return array|WP_Error What was deleted.
 */
function bt_mcp_tax_delete( $term, $args ) {
	$tax = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	$term_id = (int) $term->term_id;
	if ( ! current_user_can( $tax->cap->delete_terms ) || ! current_user_can( 'delete_term', $term_id ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot delete term ' . $term_id . ' in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->delete_terms . ').',
			array( 'status' => 403 )
		);
	}

	if ( 'category' === $tax->name && $term_id === (int) get_option( 'default_category' ) ) {
		return new WP_Error(
			'bt_mcp_default_category',
			'WordPress does not allow deleting the default category. Set another default category first.',
			array( 'status' => 400 )
		);
	}

	$delete_args = array();
	$reassigned  = null;
	if ( isset( $args['reassign'] ) && null !== $args['reassign'] ) {
		$reassign = absint( $args['reassign'] );
		if ( $reassign > 0 ) {
			if ( $reassign === $term_id ) {
				return new WP_Error( 'bt_mcp_bad_reassign', 'reassign must name a different term.', array( 'status' => 400 ) );
			}
			$target = get_term( $reassign, $tax->name );
			if ( ! $target || is_wp_error( $target ) ) {
				return new WP_Error(
					'bt_mcp_bad_reassign',
					'Reassign target ' . $reassign . ' does not exist in taxonomy ' . $tax->name . '.',
					array( 'status' => 400 )
				);
			}
			$delete_args['default'] = $reassign;
			$reassigned             = $reassign;
		}
	}

	$before = bt_mcp_tax_shape( $term );
	$result = wp_delete_term( $term_id, $tax->name, $delete_args );
	if ( is_wp_error( $result ) ) {
		return bt_mcp_tax_write_error( $result );
	}
	if ( ! $result ) {
		return new WP_Error( 'bt_mcp_delete_failed', 'Term not found or could not be deleted.', array( 'status' => 404 ) );
	}

	return array(
		'deleted'       => true,
		'term_id'       => $term_id,
		'taxonomy'      => $tax->name,
		'name'          => $before['name'],
		'slug'          => $before['slug'],
		'count'         => $before['count'],
		'reassigned_to' => $reassigned,
		'notice'        => 'Term deletion is permanent: terms have no trash. Objects that had only this term were reassigned to the default term (or the one named in reassign).',
	);
}

/**
 * Shared create implementation for wp_create_term / _category / _tag.
 *
 * A null taxonomy resolves taxonomy from the arguments (the generic tool);
 * a fixed slug skips straight to it (the aliases).
 *
 * @param array       $args  Handler arguments.
 * @param string      $tool  Tool name, for the gate.
 * @param string|null $fixed Fixed taxonomy slug, or null to resolve.
 * @return array|WP_Error
 */
function bt_mcp_tax_create_inner( $args, $tool, $fixed = null ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( null === $fixed ) {
		if ( empty( $args['taxonomy'] ) || ! isset( $args['name'] ) ) {
			return new WP_Error( 'bt_mcp_missing_args', 'taxonomy and name are required.', array( 'status' => 400 ) );
		}
		$tax = bt_mcp_tax_object( $args['taxonomy'] );
	} else {
		$tax = bt_mcp_tax_object( $fixed );
	}
	if ( is_wp_error( $tax ) ) {
		return $tax;
	}
	$writable = bt_mcp_tax_writable( $tax );
	if ( is_wp_error( $writable ) ) {
		return $writable;
	}
	$can = bt_mcp_tax_can_edit( $tax );
	if ( is_wp_error( $can ) ) {
		return $can;
	}
	return bt_mcp_tax_insert( $tax, $args );
}

/**
 * Shared update implementation for wp_update_term / _category / _tag.
 *
 * @param array       $args  Handler arguments.
 * @param string      $tool  Tool name, for the gate.
 * @param string|null $fixed Fixed taxonomy slug, or null to resolve.
 * @return array|WP_Error
 */
function bt_mcp_tax_update_inner( $args, $tool, $fixed = null ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$taxonomy = $fixed;
	if ( null === $taxonomy ) {
		$taxonomy = '';
		if ( isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) && '' !== trim( (string) $args['taxonomy'] ) ) {
			$resolved = bt_mcp_tax_resolve( $args['taxonomy'] );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$taxonomy = $resolved;
		}
	}
	$term = bt_mcp_tax_term( $args, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	if ( null === $fixed ) {
		$tax = get_taxonomy( $term->taxonomy );
		if ( ! $tax ) {
			return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
		}
		$writable = bt_mcp_tax_writable( $tax );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}
		if ( ! current_user_can( $tax->cap->edit_terms ) ) {
			return new WP_Error(
				'bt_mcp_forbidden',
				'You cannot edit terms in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->edit_terms . ').',
				array( 'status' => 403 )
			);
		}
	}
	return bt_mcp_tax_update( $term, $args );
}

/**
 * Shared delete implementation for wp_delete_term / _category / _tag.
 *
 * @param array       $args  Handler arguments.
 * @param string      $tool  Tool name, for the gate.
 * @param string|null $fixed Fixed taxonomy slug, or null to resolve.
 * @return array|WP_Error
 */
function bt_mcp_tax_delete_inner( $args, $tool, $fixed = null ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$taxonomy = $fixed;
	if ( null === $taxonomy ) {
		$taxonomy = '';
		if ( isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) && '' !== trim( (string) $args['taxonomy'] ) ) {
			$resolved = bt_mcp_tax_resolve( $args['taxonomy'] );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$taxonomy = $resolved;
		}
	}
	$term = bt_mcp_tax_term( $args, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	if ( null === $fixed ) {
		$tax = get_taxonomy( $term->taxonomy );
		if ( ! $tax ) {
			return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
		}
		$writable = bt_mcp_tax_writable( $tax );
		if ( is_wp_error( $writable ) ) {
			return $writable;
		}
		if ( ! current_user_can( $tax->cap->delete_terms ) ) {
			return new WP_Error(
				'bt_mcp_forbidden',
				'You cannot delete terms in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->delete_terms . ').',
				array( 'status' => 403 )
			);
		}
	}
	return bt_mcp_tax_delete( $term, $args );
}

/**
 * wp_create_term: create a term in any REST-exposed taxonomy.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_term( $args ) {
	return bt_mcp_tax_create_inner( $args, 'wp_create_term', null );
}

/**
 * wp_create_category: create a category.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_category( $args ) {
	return bt_mcp_tax_create_inner( $args, 'wp_create_category', 'category' );
}

/**
 * wp_create_tag: create a tag (flat taxonomy, no parent).
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_tag( $args ) {
	if ( isset( $args['parent'] ) && is_scalar( $args['parent'] ) && 0 !== absint( $args['parent'] ) ) {
		return new WP_Error( 'bt_mcp_flat_taxonomy', 'Tags are flat (post_tag has no hierarchy), so parent does not apply.', array( 'status' => 400 ) );
	}
	return bt_mcp_tax_create_inner( $args, 'wp_create_tag', 'post_tag' );
}

/**
 * wp_update_term: update a term in any REST-exposed taxonomy.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_term( $args ) {
	return bt_mcp_tax_update_inner( $args, 'wp_update_term', null );
}

/**
 * wp_update_category: update a category.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_category( $args ) {
	return bt_mcp_tax_update_inner( $args, 'wp_update_category', 'category' );
}

/**
 * wp_update_tag: update a tag (no parent).
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_tag( $args ) {
	if ( isset( $args['parent'] ) && null !== $args['parent'] ) {
		return new WP_Error( 'bt_mcp_flat_taxonomy', 'Tags are flat (post_tag has no hierarchy), so parent does not apply.', array( 'status' => 400 ) );
	}
	return bt_mcp_tax_update_inner( $args, 'wp_update_tag', 'post_tag' );
}

/**
 * wp_delete_term: permanently delete a term from any REST-exposed taxonomy.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_term( $args ) {
	return bt_mcp_tax_delete_inner( $args, 'wp_delete_term', null );
}

/**
 * wp_delete_category: permanently delete a category.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_category( $args ) {
	return bt_mcp_tax_delete_inner( $args, 'wp_delete_category', 'category' );
}

/**
 * wp_delete_tag: permanently delete a tag.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_tag( $args ) {
	return bt_mcp_tax_delete_inner( $args, 'wp_delete_tag', 'post_tag' );
}
