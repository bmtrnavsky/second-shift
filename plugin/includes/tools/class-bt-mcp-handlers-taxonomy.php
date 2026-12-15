<?php
/**
 * BT-MCP taxonomy shared helpers (no tools of its own).
 *
 * Holds the constants, term addressing, capability scopes (readable /
 * writable / edit), output shaping and the read-back used by the three
 * handler files that follow: -read (term/category/tag reads and lists),
 * -write (create/update/delete) and -meta (term meta).
 *
 * Borrow (GPLv2+, paths under upstream/):
 * easy-mcp-ai/includes/tools/taxonomy/class-get-term.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-get-category.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-get-tag.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-list-terms.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-list-categories.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-list-tags.php,
 * easy-mcp-ai/includes/tools/taxonomy/class-count-terms.php as base: argument
 * names (term_id/taxonomy, category_id, tag_id), shaped rows, the orderby and
 * filter allowlist, pagination totals, and the rule that filtering by term
 * meta needs the taxonomy's edit_terms capability (manage_options for a
 * protected key).
 *
 * Royal cross-check: royal-mcp/includes/MCP/Server.php wp_get_terms and
 * wp_get_taxonomies output shape (id/name/slug/description/parent/count plus
 * the term object fields).
 *
 * Rewritten, not copied: core get_term()/get_terms() instead of Easy's
 * internal REST round-trip, so no REST route has to exist or be guessed.
 * Arguments are taken exactly as the dispatcher decoded them - there is no
 * wp_unslash() on input (PORT-PLAN section 3), which is what keeps backslashes
 * in names and descriptions intact. Term addressing accepts id, term_id,
 * category_id or tag_id, or an explicit slug; a numeric string sent as `id` is
 * read as a term ID unless the caller says by=slug, because WordPress itself
 * reads a numeric slug as an ID and a term whose slug is "2026" must stay
 * reachable. Taxonomies that are neither public nor show_in_rest (core
 * internals such as wp_theme) require manage_options to read.
 *
 * Danger: none - every tool in this file is a read. Private taxonomies are
 * scope-limited (see bt_mcp_tax_readable()).
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus the
 * taxonomy's own capability for gate 2 (assign_terms to read). No OAuth, no
 * tiering checks.
 *
 * The write and term-meta handlers live in the -write and -meta files and
 * require_once this file for the helpers, as does the -read handlers file, so
 * lazy dispatch still loads one mapped file plus this base.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_TAX_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_TAX_MAX_PER_PAGE', 100 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_NAME_CHARS' ) ) {
	define( 'BT_MCP_TAX_MAX_NAME_CHARS', 200 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_SLUG_CHARS' ) ) {
	define( 'BT_MCP_TAX_MAX_SLUG_CHARS', 200 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_DESCRIPTION_BYTES' ) ) {
	define( 'BT_MCP_TAX_MAX_DESCRIPTION_BYTES', 10000 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_SEARCH_CHARS' ) ) {
	define( 'BT_MCP_TAX_MAX_SEARCH_CHARS', 200 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_ID_LIST' ) ) {
	define( 'BT_MCP_TAX_MAX_ID_LIST', 100 );
}
if ( ! defined( 'BT_MCP_TAX_MAX_META_BYTES' ) ) {
	define( 'BT_MCP_TAX_MAX_META_BYTES', 100000 );
}

/**
 * Resolve a taxonomy slug argument.
 *
 * @param mixed $raw Raw taxonomy argument.
 * @return string|WP_Error Taxonomy slug, or an error when unknown.
 */
function bt_mcp_tax_resolve( $raw ) {
	$slug = sanitize_key( (string) $raw );
	if ( '' === $slug || ! taxonomy_exists( $slug ) ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	return $slug;
}

/**
 * Load a taxonomy object.
 *
 * @param mixed $raw Raw taxonomy argument.
 * @return WP_Taxonomy|WP_Error
 */
function bt_mcp_tax_object( $raw ) {
	$slug = bt_mcp_tax_resolve( $raw );
	if ( is_wp_error( $slug ) ) {
		return $slug;
	}
	$tax = get_taxonomy( $slug );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	return $tax;
}

/**
 * Gate 2 for reads: refuses taxonomies the caller may not see at all.
 *
 * A taxonomy that is neither public nor show_in_rest is a core internal
 * (wp_theme, wp_template_part_area, ...) or a plugin's private store; its
 * terms are not public data, so reading them needs manage_options.
 *
 * @param WP_Taxonomy $tax Taxonomy object.
 * @return true|WP_Error
 */
function bt_mcp_tax_readable( $tax ) {
	if ( ! empty( $tax->show_in_rest ) || ! empty( $tax->public ) ) {
		return true;
	}
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_taxonomy_private',
		'Taxonomy ' . $tax->name . ' is neither public nor exposed in the REST API; reading it requires manage_options.',
		array( 'status' => 403 )
	);
}

/**
 * Gate 2 for writes: the taxonomy must be REST-exposed, as upstream requires.
 *
 * Easy's taxonomy tools all write through the taxonomy's own REST route, so
 * they refuse show_in_rest=false taxonomies. BT-MCP writes through core, but
 * keeps the same boundary: no term writes into core internals or a plugin's
 * hidden taxonomy (NEEDS-DECISION N-13 records the alternative).
 *
 * @param WP_Taxonomy $tax Taxonomy object.
 * @return true|WP_Error
 */
function bt_mcp_tax_writable( $tax ) {
	if ( ! empty( $tax->show_in_rest ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_taxonomy_not_rest',
		'Taxonomy ' . $tax->name . ' is not exposed in the REST API (show_in_rest is false); this tool does not write to it.',
		array( 'status' => 400 )
	);
}

/**
 * Gate 2: may the caller create or edit terms in this taxonomy?
 *
 * Core's REST terms controller requires cap->edit_terms for create and update;
 * the draft asked for manage_terms, which is a different capability on custom
 * taxonomies (and is the one WordPress uses for the admin UI, not the API).
 *
 * @param WP_Taxonomy $tax Taxonomy object.
 * @return true|WP_Error
 */
function bt_mcp_tax_can_edit( $tax ) {
	if ( current_user_can( $tax->cap->edit_terms ) ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_forbidden',
		'You cannot create or edit terms in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->edit_terms . ').',
		array( 'status' => 403 )
	);
}

/**
 * Shape one term for tool output.
 *
 * @param WP_Term $term        Term object.
 * @param bool    $include_url Whether to add the archive URL.
 * @return array
 */
function bt_mcp_tax_shape( $term, $include_url = false ) {
	$out = array(
		'id'               => (int) $term->term_id,
		'name'             => (string) $term->name,
		'slug'             => (string) $term->slug,
		'description'      => (string) $term->description,
		'parent'           => (int) $term->parent,
		'count'            => (int) $term->count,
		'taxonomy'         => (string) $term->taxonomy,
		'term_group'       => isset( $term->term_group ) ? (int) $term->term_group : null,
		'term_taxonomy_id' => isset( $term->term_taxonomy_id ) ? (int) $term->term_taxonomy_id : null,
	);
	if ( $include_url ) {
		$link          = get_term_link( $term );
		$out['url']    = is_string( $link ) ? $link : null;
		$out['url_ok'] = is_string( $link );
	}
	return $out;
}

/**
 * Read-back of everything a term write changed.
 *
 * @param WP_Term $term Term object, freshly read.
 * @return array
 */
function bt_mcp_tax_saved_fields( $term ) {
	$link = get_term_link( $term );
	return array(
		'name'               => (string) $term->name,
		'slug'               => (string) $term->slug,
		'parent'             => (int) $term->parent,
		'description_sha256' => hash( 'sha256', (string) $term->description ),
		'description_length' => strlen( (string) $term->description ),
		'count'              => (int) $term->count,
		'taxonomy'           => (string) $term->taxonomy,
		'url'                => is_string( $link ) ? $link : null,
	);
}

/**
 * Resolve the term a tool was pointed at.
 *
 * Accepts id / term_id / category_id / tag_id, or an explicit `slug`. `by`
 * forces interpretation: auto (default) reads a numeric string as a term ID
 * and anything else as a slug; id forbids slugs; slug reads the value as a
 * slug even when it is all digits, which is the only way to reach a term whose
 * slug looks like an ID (WordPress' own get_term() cannot).
 *
 * @param array  $args          Handler arguments.
 * @param string $taxonomy_slug Taxonomy context, empty when the caller omitted it.
 * @return WP_Term|WP_Error
 */
function bt_mcp_tax_term( $args, $taxonomy_slug = '' ) {
	$by = isset( $args['by'] ) ? sanitize_key( (string) $args['by'] ) : 'auto';
	if ( ! in_array( $by, array( 'auto', 'id', 'slug' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_by', 'by must be auto, id or slug.', array( 'status' => 400 ) );
	}

	$slug = '';
	if ( isset( $args['slug'] ) && is_scalar( $args['slug'] ) && '' !== trim( (string) $args['slug'] ) ) {
		$slug = trim( (string) $args['slug'] );
	}

	$raw = null;
	foreach ( array( 'term_id', 'id', 'category_id', 'tag_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$raw = $args[ $key ];
			break;
		}
	}

	$lookup_by_slug = '' !== $slug || ( null !== $raw && ( 'slug' === $by || ( 'auto' === $by && ! is_numeric( $raw ) ) ) );
	if ( $lookup_by_slug ) {
		if ( '' === $taxonomy_slug ) {
			return new WP_Error(
				'bt_mcp_missing_args',
				'taxonomy is required to look a term up by slug: a slug is only unique inside one taxonomy.',
				array( 'status' => 400 )
			);
		}
		$lookup = '' !== $slug ? $slug : (string) $raw;
		$term   = get_term_by( 'slug', $lookup, $taxonomy_slug );
		if ( ! $term || is_wp_error( $term ) ) {
			return new WP_Error( 'bt_mcp_not_found', 'Term not found for slug "' . $lookup . '".', array( 'status' => 404 ) );
		}
		return $term;
	}

	if ( null === $raw ) {
		return new WP_Error(
			'bt_mcp_missing_id',
			'Term ID (id, term_id, category_id or tag_id) or slug is required.',
			array( 'status' => 400 )
		);
	}
	$term_id = absint( $raw );
	if ( $term_id < 1 ) {
		return new WP_Error( 'bt_mcp_bad_id', 'Term ID must be a positive integer (send a slug in `slug` or with by=slug).', array( 'status' => 400 ) );
	}
	$term = '' !== $taxonomy_slug ? get_term( $term_id, $taxonomy_slug ) : get_term( $term_id );
	if ( ! $term || is_wp_error( $term ) ) {
		return new WP_Error( 'bt_mcp_not_found', 'Term not found.', array( 'status' => 404 ) );
	}
	return $term;
}

/**
 * Resolve a term for a read and apply the read-side gates.
 *
 * @param array  $args          Handler arguments.
 * @param string $taxonomy_slug Taxonomy context ('' when omitted).
 * @return WP_Term|WP_Error
 */
function bt_mcp_tax_read_term( $args, $taxonomy_slug = '' ) {
	$term = bt_mcp_tax_term( $args, $taxonomy_slug );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	$tax = get_taxonomy( $term->taxonomy );
	if ( ! $tax ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy.', array( 'status' => 404 ) );
	}
	$scope = bt_mcp_tax_readable( $tax );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}
	if ( ! current_user_can( $tax->cap->assign_terms ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'You cannot read terms in taxonomy ' . $tax->name . ' (needs ' . $tax->cap->assign_terms . ').',
			array( 'status' => 403 )
		);
	}
	return $term;
}

/**
 * Clamp and read the pagination arguments.
 *
 * @param array $args Handler arguments.
 * @return array { per_page: int, page: int, offset: int }
 */
function bt_mcp_tax_paging( $args ) {
	$per_page = isset( $args['per_page'] ) && is_scalar( $args['per_page'] ) ? absint( $args['per_page'] ) : BT_MCP_TAX_MAX_PER_PAGE;
	$per_page = max( 1, min( BT_MCP_TAX_MAX_PER_PAGE, $per_page ) );
	$page     = isset( $args['page'] ) && is_scalar( $args['page'] ) ? absint( $args['page'] ) : 1;
	$page     = max( 1, $page );
	return array(
		'per_page' => $per_page,
		'page'     => $page,
		'offset'   => ( $page - 1 ) * $per_page,
	);
}

/**
 * Read an argument that must be a list of positive term IDs.
 *
 * Accepts a decoded array, a comma-separated string or a single value. Capped
 * at BT_MCP_TAX_MAX_ID_LIST entries.
 *
 * @param array  $args      Handler arguments.
 * @param string $key       Argument name.
 * @param bool   $non_empty Refuse an empty list (get_terms reads it as no filter).
 * @return array|WP_Error|null Null when the argument was not sent.
 */
function bt_mcp_tax_id_list( $args, $key, $non_empty = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
		return null;
	}
	$raw = $args[ $key ];
	if ( is_string( $raw ) ) {
		$raw = '' === trim( $raw ) ? array() : explode( ',', $raw );
	}
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', $key . ' must be an array of term IDs.', array( 'status' => 400 ) );
	}
	if ( count( $raw ) > BT_MCP_TAX_MAX_ID_LIST ) {
		return new WP_Error(
			'bt_mcp_too_many_ids',
			$key . ' accepts at most ' . BT_MCP_TAX_MAX_ID_LIST . ' IDs.',
			array( 'status' => 413 )
		);
	}
	$ids = array();
	foreach ( array_values( $raw ) as $position => $value ) {
		if ( ! is_scalar( $value ) || ! is_numeric( $value ) || absint( $value ) < 1 ) {
			return new WP_Error(
				'bt_mcp_bad_id',
				$key . '[' . $position . '] must be a positive term ID.',
				array( 'status' => 400 )
			);
		}
		$ids[] = absint( $value );
	}
	if ( $non_empty && empty( $ids ) ) {
		return new WP_Error(
			'bt_mcp_bad_arg',
			$key . ' cannot be an empty list: WordPress reads an empty list as no filter and would return every term. Omit it instead.',
			array( 'status' => 400 )
		);
	}
	return $ids;
}

/**
 * Read an argument that must be a list of non-empty strings.
 *
 * @param array  $args Handler arguments.
 * @param string $key  Argument name.
 * @return array|WP_Error|null Null when the argument was not sent.
 */
function bt_mcp_tax_string_list( $args, $key ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
		return null;
	}
	$raw = $args[ $key ];
	if ( is_string( $raw ) ) {
		$raw = '' === trim( $raw ) ? array() : explode( ',', $raw );
	}
	if ( ! is_array( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', $key . ' must be an array of strings.', array( 'status' => 400 ) );
	}
	if ( count( $raw ) > BT_MCP_TAX_MAX_ID_LIST ) {
		return new WP_Error(
			'bt_mcp_too_many_ids',
			$key . ' accepts at most ' . BT_MCP_TAX_MAX_ID_LIST . ' entries.',
			array( 'status' => 413 )
		);
	}
	$out = array();
	foreach ( array_values( $raw ) as $position => $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				$key . '[' . $position . '] must be a non-empty string.',
				array( 'status' => 400 )
			);
		}
		$out[] = sanitize_text_field( (string) $value );
	}
	if ( empty( $out ) ) {
		return new WP_Error(
			'bt_mcp_bad_arg',
			$key . ' cannot be an empty list: WordPress reads an empty list as no filter and would return every term. Omit it instead.',
			array( 'status' => 400 )
		);
	}
	return $out;
}
