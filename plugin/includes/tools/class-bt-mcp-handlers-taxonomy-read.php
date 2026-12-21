<?php
/**
 * BT-MCP taxonomy read handlers (7 tools): term, category, tag and list reads.
 *
 * Tools here: wp_get_term, wp_get_category, wp_get_tag, wp_list_terms,
 * wp_list_categories, wp_list_tags, wp_count_terms.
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
 * Rewritten, not copied: core get_terms() instead of Easy's internal REST
 * round-trip; honest totals from a second id-only query instead of REST
 * collection headers; unsupported arguments are refused by name instead of
 * being ignored; arguments are never wp_unslash()ed (the dispatcher already
 * hands decoded values), so backslashes survive.
 *
 * Danger: none - every tool in this file is a read. Private taxonomies are
 * scope-limited by bt_mcp_tax_readable().
 *
 * Shared helpers, constants and the capability scopes live in
 * class-bt-mcp-handlers-taxonomy.php, which this file require_once's: lazy
 * dispatch still loads one mapped file plus its helper base.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-taxonomy.php';

/**
 * Filters accepted by all three list tools (term-meta filters excluded).
 *
 * @return string[]
 */
function bt_mcp_tax_list_filters() {
	return array(
		'search',
		'parent',
		'hide_empty',
		'orderby',
		'order',
		'per_page',
		'page',
		'include',
		'exclude',
		'exclude_tree',
		'term_taxonomy_id',
		'slug',
		'name',
		'child_of',
		'childless',
		'name__like',
		'description__like',
		'pad_counts',
		'include_url',
	);
}

/**
 * Refuse arguments a list tool does not implement, instead of ignoring them.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Allowed argument names.
 * @return true|WP_Error
 */
function bt_mcp_tax_refuse_unknown( $args, $allowed ) {
	$unknown = bt_mcp_unknown_args( $args, array_merge( $allowed, array( 'taxonomy', 'by', 'term_id', 'id' ) ) );
	if ( ! $unknown ) {
		return true;
	}
	return new WP_Error(
		'bt_mcp_unsupported_arg',
		'Argument "' . $unknown[0] . '" is not supported by this tool. Supported: ' . implode( ', ', $allowed ) . '.',
		array( 'status' => 400 )
	);
}

/**
 * Build the get_terms() arguments shared by the list tools.
 *
 * @param WP_Taxonomy $tax             Taxonomy object.
 * @param array       $args            Handler arguments.
 * @param bool        $allow_meta      Whether term-meta filters are allowed.
 * @param string[]    $allowed_orderby Orderby values this tool accepts.
 * @return array|WP_Error
 */
function bt_mcp_tax_query_args( $tax, $args, $allow_meta, $allowed_orderby ) {
	$paging = bt_mcp_tax_paging( $args );
	$query  = array(
		'taxonomy'   => $tax->name,
		'hide_empty' => isset( $args['hide_empty'] ) ? (bool) rest_sanitize_boolean( $args['hide_empty'] ) : false,
		'number'     => $paging['per_page'],
		'offset'     => $paging['offset'],
	);

	if ( isset( $args['search'] ) && is_scalar( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
		$search = sanitize_text_field( (string) $args['search'] );
		if ( strlen( $search ) > BT_MCP_TAX_MAX_SEARCH_CHARS ) {
			return new WP_Error(
				'bt_mcp_too_long',
				'search accepts at most ' . BT_MCP_TAX_MAX_SEARCH_CHARS . ' characters.',
				array( 'status' => 413 )
			);
		}
		$query['search'] = $search;
	}

	if ( isset( $args['parent'] ) ) {
		$query['parent'] = absint( $args['parent'] );
	}

	if ( isset( $args['child_of'] ) && null !== $args['child_of'] ) {
		$child_of = absint( $args['child_of'] );
		if ( $child_of < 1 ) {
			return new WP_Error( 'bt_mcp_bad_id', 'child_of must be a positive term ID.', array( 'status' => 400 ) );
		}
		if ( isset( $args['parent'] ) && absint( $args['parent'] ) > 0 ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'child_of cannot be combined with a parent above 0: WordPress ignores child_of when parent is set. Use one of them.',
				array( 'status' => 400 )
			);
		}
		$query['child_of'] = $child_of;
	}

	foreach ( array(
		'include'           => true,
		'exclude'           => false, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a get_terms() argument, not a posts query.
		'exclude_tree'      => false,
		'term_taxonomy_id'  => false,
	) as $key => $non_empty ) {
		$ids = bt_mcp_tax_id_list( $args, $key, $non_empty );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( null !== $ids ) {
			$query[ $key ] = $ids;
		}
	}

	foreach ( array( 'slug', 'name' ) as $key ) {
		$list = bt_mcp_tax_string_list( $args, $key );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( null !== $list ) {
			$query[ $key ] = $list;
		}
	}

	if ( isset( $query['include'] ) && ( ! empty( $query['exclude'] ) || ! empty( $query['exclude_tree'] ) ) ) {
		return new WP_Error(
			'bt_mcp_bad_arg',
			'include cannot be combined with exclude or exclude_tree: WordPress ignores both exclusions when include is given.',
			array( 'status' => 400 )
		);
	}

	foreach ( array( 'childless', 'pad_counts' ) as $key ) {
		if ( array_key_exists( $key, $args ) && null !== $args[ $key ] ) {
			$query[ $key ] = (bool) rest_sanitize_boolean( $args[ $key ] );
		}
	}

	foreach ( array( 'name__like', 'description__like' ) as $key ) {
		if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
			continue;
		}
		if ( ! is_scalar( $args[ $key ] ) || '' === trim( (string) $args[ $key ] ) ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				$key . ' needs the text to look for (WordPress ignores an empty value).',
				array( 'status' => 400 )
			);
		}
		$query[ $key ] = sanitize_text_field( (string) $args[ $key ] );
	}

	$orderby = isset( $args['orderby'] ) ? sanitize_key( (string) $args['orderby'] ) : '';
	if ( '' !== $orderby ) {
		if ( ! in_array( $orderby, $allowed_orderby, true ) ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'orderby must be one of: ' . implode( ', ', $allowed_orderby ) . '.',
				array( 'status' => 400 )
			);
		}
		if ( in_array( $orderby, array( 'meta_value', 'meta_value_num' ), true ) && ( ! isset( $args['meta_key'] ) || '' === (string) $args['meta_key'] ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'orderby ' . $orderby . ' needs meta_key: it sorts by the value of that key.', array( 'status' => 400 ) );
		}
		$query['orderby'] = $orderby;
	}

	if ( isset( $args['order'] ) ) {
		$order = strtolower( sanitize_key( (string) $args['order'] ) );
		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'order must be asc or desc.', array( 'status' => 400 ) );
		}
		$query['order'] = $order;
	}

	if ( $allow_meta ) {
		$meta = bt_mcp_tax_meta_filter_args( $args, $tax );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}
		$query = array_merge( $query, $meta );
	}

	return $query;
}

/**
 * Validate and gate the term-meta filters of wp_list_terms.
 *
 * Filtering by term meta reveals values the caller may not read, so it needs
 * the taxonomy's edit_terms capability (the one reading term meta needs), and
 * a protected key additionally needs manage_options - the upstream rule.
 *
 * @param array       $args Handler arguments.
 * @param WP_Taxonomy $tax  Taxonomy object.
 * @return array|WP_Error
 */
function bt_mcp_tax_meta_filter_args( $args, $tax ) {
	$key     = isset( $args['meta_key'] ) && is_scalar( $args['meta_key'] ) ? (string) $args['meta_key'] : '';
	$value   = isset( $args['meta_value'] ) && is_scalar( $args['meta_value'] ) ? (string) $args['meta_value'] : null;
	$compare = isset( $args['meta_compare'] ) && is_scalar( $args['meta_compare'] ) ? strtoupper( (string) $args['meta_compare'] ) : null;

	if ( '' === $key ) {
		if ( null !== $value || null !== $compare ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'meta_value and meta_compare need meta_key: without a key WordPress compares the value against every term meta key.',
				array( 'status' => 400 )
			);
		}
		return array();
	}

	if ( '0' === $key ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'Invalid meta_key "0": WordPress drops a meta key of "0" and would compare the value with every term meta key.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '/^[\x21-\x7E]+$/', $key ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'Invalid meta_key: use the key in plain printable ASCII with no spaces, as WordPress stores it.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( $tax->cap->edit_terms ) ) {
		return new WP_Error(
			'bt_mcp_forbidden',
			'Filtering or sorting terms by term meta needs ' . $tax->cap->edit_terms . ' for taxonomy ' . $tax->name . ', the capability reading its term meta needs.',
			array( 'status' => 403 )
		);
	}
	if ( is_protected_meta( $key, 'term' ) && ! current_user_can( 'manage_options' ) ) {
		return new WP_Error(
			'bt_mcp_protected_meta',
			'Filtering or sorting by the protected meta key ' . $key . ' requires manage_options.',
			array( 'status' => 403 )
		);
	}

	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- caller-requested term meta filter, validated above.
	$out = array( 'meta_key' => $key );

	if ( null !== $compare && '' !== $compare ) {
		$allowed = array( '=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN', 'EXISTS', 'NOT EXISTS', 'REGEXP', 'NOT REGEXP', 'RLIKE' );
		if ( ! in_array( $compare, $allowed, true ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'meta_compare must be one of: ' . implode( ', ', $allowed ) . '.', array( 'status' => 400 ) );
		}
		$out['meta_compare'] = $compare;
	}

	if ( null !== $value ) {
		if ( '' === $value ) {
			return new WP_Error(
				'bt_mcp_bad_arg',
				'meta_value cannot be empty: WordPress ignores an empty value and would match every term with the key. Use meta_compare EXISTS to match any value.',
				array( 'status' => 400 )
			);
		}
		if ( 'NOT EXISTS' === $compare ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'meta_value has no effect with meta_compare NOT EXISTS: WordPress ignores it. Send meta_key and meta_compare only.', array( 'status' => 400 ) );
		}
		if ( in_array( $compare, array( 'BETWEEN', 'NOT BETWEEN' ), true ) && 2 !== count( preg_split( '/[,\s]+/', trim( $value ) ) ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'meta_compare ' . $compare . ' needs exactly two comma-separated values in meta_value, for example "10,20".', array( 'status' => 400 ) );
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- caller-requested term meta filter, validated above.
		$out['meta_value'] = $value;
	} elseif ( null !== $compare && ! in_array( $compare, array( 'EXISTS', 'NOT EXISTS' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'meta_compare ' . $compare . ' needs a meta_value: without one WordPress ignores the operator and matches every term with the key.', array( 'status' => 400 ) );
	}

	return $out;
}

/**
 * Gate 2 for a list tool: readable taxonomy plus the term-read capability.
 *
 * @param string $taxonomy_slug Taxonomy slug.
 * @return WP_Taxonomy|WP_Error
 */
function bt_mcp_tax_list_scope( $taxonomy_slug ) {
	$tax = bt_mcp_tax_object( $taxonomy_slug );
	if ( is_wp_error( $tax ) ) {
		return $tax;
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
	return $tax;
}

/**
 * Shared list implementation for wp_list_terms / _categories / _tags.
 *
 * Runs a paged get_terms() for the rows, then a second id-only query with the
 * same filters to get an honest total, so total_pages cannot promise rows the
 * caller will never see - the same job the REST collection headers do for
 * upstream.
 *
 * @param string   $taxonomy_slug   Taxonomy slug.
 * @param array    $args            Handler arguments.
 * @param string   $row_key         Result key for the rows ('terms'/'categories'/'tags').
 * @param string[] $allowed_orderby Allowed orderby values.
 * @param bool     $allow_meta      Whether term-meta filters apply.
 * @return array|WP_Error
 */
function bt_mcp_tax_list( $taxonomy_slug, $args, $row_key, $allowed_orderby, $allow_meta ) {
	$allowed = bt_mcp_tax_list_filters();
	if ( $allow_meta ) {
		$allowed = array_merge( $allowed, array( 'meta_key', 'meta_value', 'meta_compare' ) );
	}
	$unknown = bt_mcp_tax_refuse_unknown( $args, $allowed );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$tax = bt_mcp_tax_list_scope( $taxonomy_slug );
	if ( is_wp_error( $tax ) ) {
		return $tax;
	}

	$query = bt_mcp_tax_query_args( $tax, $args, $allow_meta, $allowed_orderby );
	if ( is_wp_error( $query ) ) {
		return $query;
	}

	$terms = get_terms( $query );
	if ( is_wp_error( $terms ) ) {
		return new WP_Error( 'bt_mcp_query_failed', $terms->get_error_message(), array( 'status' => 400 ) );
	}

	$count_query           = $query;
	$count_query['fields'] = 'ids';
	$count_query['number'] = 0;
	$count_query['offset'] = 0;
	$all                   = get_terms( $count_query );
	$total                 = is_wp_error( $all ) ? count( (array) $terms ) : count( (array) $all );
	$include_url           = ! empty( $args['include_url'] ) && rest_sanitize_boolean( $args['include_url'] );
	$paging                = bt_mcp_tax_paging( $args );

	$rows = array();
	foreach ( (array) $terms as $term ) {
		$rows[] = bt_mcp_tax_row( $term, $include_url );
	}

	return array(
		'taxonomy'    => $tax->name,
		$row_key      => $rows,
		'total'       => (int) $total,
		'total_pages' => (int) ceil( $total / $paging['per_page'] ),
		'page'        => (int) $paging['page'],
		'per_page'    => (int) $paging['per_page'],
	);
}

/**
 * One row of a list result.
 *
 * @param WP_Term $term        Term object.
 * @param bool    $include_url Whether to add the archive URL.
 * @return array
 */
function bt_mcp_tax_row( $term, $include_url ) {
	$row = array(
		'id'               => (int) $term->term_id,
		'name'             => (string) $term->name,
		'slug'             => (string) $term->slug,
		'description'      => (string) $term->description,
		'parent'           => (int) $term->parent,
		'count'            => (int) $term->count,
		'term_taxonomy_id' => isset( $term->term_taxonomy_id ) ? (int) $term->term_taxonomy_id : null,
		'term_group'       => isset( $term->term_group ) ? (int) $term->term_group : null,
	);
	if ( $include_url ) {
		$link       = get_term_link( $term );
		$row['url'] = is_string( $link ) ? $link : null;
	}
	return $row;
}

/**
 * Shared get-one-term implementation for wp_get_term / _category / _tag.
 *
 * A null taxonomy resolves taxonomy from the arguments (the generic tool);
 * a fixed slug skips straight to it (the aliases).
 *
 * @param array       $args     Handler arguments.
 * @param string      $tool     Tool name, for the gate.
 * @param string|null $fixed    Fixed taxonomy slug, or null to resolve.
 * @return array|WP_Error
 */
function bt_mcp_tax_get_inner( $args, $tool, $fixed = null ) {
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
	$term = bt_mcp_tax_read_term( $args, $taxonomy );
	if ( is_wp_error( $term ) ) {
		return $term;
	}
	return bt_mcp_tax_shape( $term, true );
}

/**
 * Shared list implementation for wp_list_terms / _categories / _tags.
 *
 * A null taxonomy requires and resolves taxonomy from the arguments; a
 * fixed slug refuses any other taxonomy by name.
 *
 * @param array       $args     Handler arguments.
 * @param string      $tool     Tool name, for the gate and the refusal.
 * @param string|null $fixed    Fixed taxonomy slug, or null to resolve.
 * @param string      $row_key  Result key for the rows.
 * @param string[]    $orderby  Allowed orderby values.
 * @param bool        $meta     Whether term-meta filters apply.
 * @return array|WP_Error
 */
function bt_mcp_tax_list_inner( $args, $tool, $fixed, $row_key, $orderby, $meta ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( null === $fixed ) {
		if ( empty( $args['taxonomy'] ) ) {
			return new WP_Error( 'bt_mcp_missing_args', 'taxonomy is required.', array( 'status' => 400 ) );
		}
		$taxonomy = bt_mcp_tax_resolve( $args['taxonomy'] );
		if ( is_wp_error( $taxonomy ) ) {
			return $taxonomy;
		}
		return bt_mcp_tax_list( $taxonomy, $args, $row_key, $orderby, $meta );
	}
	if ( isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) && '' !== trim( (string) $args['taxonomy'] ) && $fixed !== sanitize_key( (string) $args['taxonomy'] ) ) {
		return new WP_Error(
			'bt_mcp_bad_taxonomy',
			$tool . ' lists the ' . $fixed . ' taxonomy only; use wp_list_terms for ' . sanitize_key( (string) $args['taxonomy'] ) . '.',
			array( 'status' => 400 )
		);
	}
	return bt_mcp_tax_list( $fixed, $args, $row_key, $orderby, $meta );
}

/**
 * wp_get_term: one term of any taxonomy.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_term( $args ) {
	return bt_mcp_tax_get_inner( $args, 'wp_get_term', null );
}

/**
 * wp_get_category: one category by ID or slug.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_category( $args ) {
	return bt_mcp_tax_get_inner( $args, 'wp_get_category', 'category' );
}

/**
 * wp_get_tag: one tag by ID or slug.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_tag( $args ) {
	return bt_mcp_tax_get_inner( $args, 'wp_get_tag', 'post_tag' );
}

/**
 * wp_list_terms: paged term list for any taxonomy.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_terms( $args ) {
	return bt_mcp_tax_list_inner( $args, 'wp_list_terms', null, 'terms', array( 'id', 'term_id', 'name', 'slug', 'count', 'include', 'term_group', 'description', 'parent', 'term_taxonomy_id', 'none', 'meta_value', 'meta_value_num' ), true );
}

/**
 * wp_list_categories: paged category list.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_categories( $args ) {
	return bt_mcp_tax_list_inner( $args, 'wp_list_categories', 'category', 'categories', array( 'id', 'term_id', 'name', 'slug', 'count', 'include', 'parent', 'description', 'none' ), false );
}

/**
 * wp_list_tags: paged tag list.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_tags( $args ) {
	return bt_mcp_tax_list_inner( $args, 'wp_list_tags', 'post_tag', 'tags', array( 'id', 'term_id', 'name', 'slug', 'count', 'include', 'description', 'none' ), false );
}

/**
 * wp_count_terms: total terms in a taxonomy, ignoring emptiness.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_count_terms( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_count_terms' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( empty( $args['taxonomy'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'taxonomy is required.', array( 'status' => 400 ) );
	}
	$tax = bt_mcp_tax_list_scope( $args['taxonomy'] );
	if ( is_wp_error( $tax ) ) {
		return $tax;
	}
	$count = wp_count_terms( array( 'taxonomy' => $tax->name, 'hide_empty' => false ) );
	if ( is_wp_error( $count ) ) {
		return new WP_Error( 'bt_mcp_query_failed', $count->get_error_message(), array( 'status' => 400 ) );
	}
	return array( 'taxonomy' => $tax->name, 'total' => (int) $count );
}
