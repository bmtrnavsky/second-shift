<?php
/**
 * BT-MCP posts search handlers (3 tools): list, search posts, search.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/posts/class-{list-posts,search-posts}.php and
 * includes/tools/search/class-search.php (GPLv2+) as base: paginated list
 * with allowlisted filters, published-only keyword search, snippet
 * windowing.
 *
 * Rewritten, not copied: WP_Query instead of Easy's REST /wp/v2/search so
 * the tools do not need a REST route; list uses perm=readable plus a per-row
 * read_post check, and does not pass meta_query/tax_query structures
 * through; search returns the upstream result shape
 * (results/total/total_pages/page/per_page/query).
 *
 * list_posts filters on a protected meta key need edit_others_posts;
 * per_page is capped at 100; search never returns drafts, pending, private
 * or scheduled content.
 *
 * Shared helpers live in class-bt-mcp-handlers-posts.php, which this file
 * require_once's: only the executed tool's file is loaded on the wire.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';

function bt_mcp_handle_wp_list_posts( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_posts' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post_type = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : 'post';
	$pto       = get_post_type_object( $post_type );
	if ( ! $pto ) {
		return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type.', array( 'status' => 404 ) );
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, absint( $args['per_page'] ) ) ) : 10;
	$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;

	$query_args = array(
		'post_type'           => $post_type,
		'posts_per_page'      => $per_page,
		'paged'               => $page,
		'perm'                => 'readable',
		'ignore_sticky_posts' => true,
	);

	$statuses = bt_mcp_posts_status_map();
	$wanted   = array();
	if ( isset( $args['statuses'] ) && is_array( $args['statuses'] ) ) {
		$wanted = $args['statuses'];
	} elseif ( isset( $args['status'] ) ) {
		$wanted = is_array( $args['status'] ) ? $args['status'] : array( $args['status'] );
	}
	if ( $wanted ) {
		$wanted = array_map( 'sanitize_key', $wanted );
		if ( in_array( 'any', $wanted, true ) ) {
			$wanted = array_keys( $statuses );
		} else {
			$wanted = array_values( array_intersect( $wanted, array_keys( $statuses ) ) );
		}
		$query_args['post_status'] = $wanted ? $wanted : array( 'publish' );
	} else {
		$query_args['post_status'] = array( 'publish' );
	}

	$public_statuses = array_keys( get_post_stati( array( 'public' => true ) ) );
	$non_public      = array_diff( $query_args['post_status'], $public_statuses );
	$author_limited  = false;
	if ( $non_public && ! current_user_can( $pto->cap->edit_others_posts ) ) {
		// Without edit_others_posts, non-public statuses are limited to the caller's own posts.
		$query_args['author'] = get_current_user_id();
		$author_limited       = true;
	}

	if ( isset( $args['search'] ) || isset( $args['s'] ) ) {
		$search          = isset( $args['search'] ) ? $args['search'] : $args['s'];
		$query_args['s'] = sanitize_text_field( (string) $search );
	}
	if ( isset( $args['categories'] ) && is_array( $args['categories'] ) ) {
		$query_args['category__in'] = array_map( 'absint', array_slice( $args['categories'], 0, 100 ) );
	}
	if ( isset( $args['tags'] ) && is_array( $args['tags'] ) ) {
		$query_args['tag__in'] = array_map( 'absint', array_slice( $args['tags'], 0, 100 ) );
	}
	if ( isset( $args['author'] ) ) {
		$query_args['author'] = absint( $args['author'] );
	}
	if ( isset( $args['author_exclude'] ) && is_array( $args['author_exclude'] ) ) {
		$query_args['author__not_in'] = array_map( 'absint', array_slice( $args['author_exclude'], 0, 100 ) );
	}
	if ( isset( $args['include'] ) && is_array( $args['include'] ) ) {
		$query_args['post__in'] = array_map( 'absint', array_slice( $args['include'], 0, 100 ) );
	}
	if ( isset( $args['exclude'] ) && is_array( $args['exclude'] ) ) {
		$query_args['post__not_in'] = array_map( 'absint', array_slice( $args['exclude'], 0, 100 ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- caller-requested exclude list, capped at 100 ids.
	}
	if ( isset( $args['slug'] ) && is_array( $args['slug'] ) ) {
		$query_args['post_name__in'] = array_map( 'sanitize_title', array_slice( $args['slug'], 0, 50 ) );
	}
	if ( isset( $args['offset'] ) ) {
		$query_args['offset'] = absint( $args['offset'] );
	}
	$date_query = array();
	if ( isset( $args['after'] ) ) {
		$date_query['after'] = sanitize_text_field( (string) $args['after'] );
	}
	if ( isset( $args['before'] ) ) {
		$date_query['before'] = sanitize_text_field( (string) $args['before'] );
	}
	if ( $date_query ) {
		$date_query['inclusive']  = true;
		$query_args['date_query'] = array( $date_query );
	}
	if ( ! empty( $args['sticky'] ) ) {
		$sticky_ids = array_map( 'absint', (array) get_option( 'sticky_posts', array() ) );
		if ( ! $sticky_ids ) {
			$sticky_ids = array( 0 );
		}
		if ( isset( $query_args['post__in'] ) ) {
			$query_args['post__in'] = array_values( array_intersect( $query_args['post__in'], $sticky_ids ) );
			if ( ! $query_args['post__in'] ) {
				$query_args['post__in'] = array( 0 );
			}
		} else {
			$query_args['post__in'] = $sticky_ids;
		}
	}
	if ( ! empty( $args['meta_key'] ) ) {
		$meta_key = sanitize_text_field( (string) $args['meta_key'] );
		if ( is_protected_meta( $meta_key, 'post' ) && ! current_user_can( 'edit_others_posts' ) ) {
			return new WP_Error( 'bt_mcp_protected_meta', 'Filtering on a protected meta key needs edit_others_posts.', array( 'status' => 403 ) );
		}
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- caller-requested meta filter; protected keys are gated above; capped by posts_per_page.
		$query_args['meta_key'] = $meta_key;
		if ( isset( $args['meta_value'] ) ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- caller-requested meta filter; protected keys are gated above; capped by posts_per_page.
			$query_args['meta_value'] = sanitize_text_field( (string) $args['meta_value'] );
		}
		$compare = isset( $args['meta_compare'] ) ? strtoupper( (string) $args['meta_compare'] ) : '=';
		$allowed = array( '=', '!=', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'EXISTS', 'NOT EXISTS', 'REGEXP', 'NOT REGEXP' );
		if ( in_array( $compare, $allowed, true ) ) {
			$query_args['meta_compare'] = $compare;
		}
	}

	$orderby_allowed = array( 'date', 'id', 'title', 'slug', 'modified', 'author', 'parent', 'menu_order', 'comment_count', 'rand', 'meta_value', 'meta_value_num', 'include' );
	if ( isset( $args['orderby'] ) && in_array( strtolower( (string) $args['orderby'] ), $orderby_allowed, true ) ) {
		$query_args['orderby'] = strtolower( (string) $args['orderby'] );
	}
	if ( isset( $args['order'] ) && in_array( strtoupper( (string) $args['order'] ), array( 'ASC', 'DESC' ), true ) ) {
		$query_args['order'] = strtoupper( (string) $args['order'] );
	}

	$query = new WP_Query( $query_args );
	$items = array();
	foreach ( $query->posts as $row ) {
		if ( ! current_user_can( 'read_post', $row->ID ) ) {
			continue;
		}
		$item                   = bt_mcp_posts_shape( $row );
		$item['featured_media'] = (int) get_post_thumbnail_id( $row->ID );
		$item['categories']     = array_map( 'intval', wp_get_post_categories( $row->ID ) );
		$item['tags']           = array_map( 'intval', wp_get_post_tags( $row->ID, array( 'fields' => 'ids' ) ) );
		$items[]                = $item;
	}

	return array(
		'posts'          => $items,
		'total'          => (int) $query->found_posts,
		'total_pages'    => (int) $query->max_num_pages,
		'page'           => $page,
		'per_page'       => $per_page,
		'count'          => count( $items ),
		'author_limited' => $author_limited,
	);
}

/**
 * wp_search_posts: search published posts of one or all public types.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_search_posts( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_search_posts' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$query_string = '';
	foreach ( array( 'q', 'query' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$query_string = trim( (string) $args[ $key ] );
			break;
		}
	}
	if ( '' === $query_string ) {
		return new WP_Error( 'bt_mcp_missing_q', 'Search query (q or query) is required.', array( 'status' => 400 ) );
	}
	$query_string = sanitize_text_field( $query_string );

	$subtype = '';
	foreach ( array( 'subtype', 'post_type' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$subtype = sanitize_key( (string) $args[ $key ] );
			break;
		}
	}
	if ( '' !== $subtype ) {
		if ( ! post_type_exists( $subtype ) ) {
			return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type in subtype.', array( 'status' => 400 ) );
		}
		$post_types = array( $subtype );
	} else {
		$post_types = array_values( get_post_types( array( 'exclude_from_search' => false ), 'names' ) );
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( 100, absint( $args['per_page'] ) ) ) : 10;
	$page     = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;

	$query = new WP_Query(
		array(
			's'                   => $query_string,
			'post_type'           => $post_types,
			'post_status'         => array( 'publish' ),
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'ignore_sticky_posts' => true,
		)
	);

	$want_snippet = ! empty( $args['snippet'] );
	$snippet_len  = isset( $args['snippet_length'] ) ? absint( $args['snippet_length'] ) : 200;
	$results      = array();
	foreach ( $query->posts as $row ) {
		if ( ! current_user_can( 'read_post', $row->ID ) ) {
			continue;
		}
		$item = array(
			'id'      => (int) $row->ID,
			'title'   => get_the_title( $row ),
			'url'     => get_permalink( $row ),
			'type'    => 'post',
			'subtype' => $row->post_type,
		);
		if ( $want_snippet ) {
			$item['snippet'] = post_password_required( $row ) ? '' : bt_mcp_posts_snippet( $row->post_content, $query_string, $snippet_len );
		}
		$results[] = $item;
	}

	return array(
		'results'     => $results,
		'total'       => (int) $query->found_posts,
		'total_pages' => (int) $query->max_num_pages,
		'page'        => $page,
		'per_page'    => $per_page,
		'query'       => $query_string,
	);
}

/**
 * wp_search: search published posts or public terms.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_search( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_search' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$query_string = '';
	foreach ( array( 'q', 'query' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
			$query_string = trim( (string) $args[ $key ] );
			break;
		}
	}
	if ( '' === $query_string ) {
		return new WP_Error( 'bt_mcp_missing_q', 'Search query (q or query) is required.', array( 'status' => 400 ) );
	}
	$query_string = sanitize_text_field( $query_string );

	$type = isset( $args['type'] ) ? sanitize_key( (string) $args['type'] ) : 'post';
	if ( ! in_array( $type, array( 'post', 'term', 'post-format' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_type', 'type must be post, term or post-format.', array( 'status' => 400 ) );
	}
	$per_page     = isset( $args['per_page'] ) ? max( 1, min( 100, absint( $args['per_page'] ) ) ) : 10;
	$page         = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
	$want_snippet = ! empty( $args['snippet'] );
	$snippet_len  = isset( $args['snippet_length'] ) ? absint( $args['snippet_length'] ) : 200;
	$subtype      = isset( $args['subtype'] ) ? sanitize_key( (string) $args['subtype'] ) : '';

	if ( 'term' === $type || 'post-format' === $type ) {
		if ( 'post-format' === $type ) {
			$taxonomies = array( 'post_format' );
		} elseif ( '' !== $subtype ) {
			if ( ! taxonomy_exists( $subtype ) ) {
				return new WP_Error( 'bt_mcp_bad_taxonomy', 'Unknown taxonomy in subtype.', array( 'status' => 400 ) );
			}
			$taxonomies = array( $subtype );
		} else {
			$taxonomies = array_values( get_taxonomies( array( 'public' => true ), 'names' ) );
		}

		if ( empty( $taxonomies ) ) {
			return array(
				'results'     => array(),
				'total'       => 0,
				'total_pages' => 0,
				'page'        => $page,
				'per_page'    => $per_page,
				'query'       => $query_string,
			);
		}

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomies,
				'search'     => $query_string,
				'hide_empty' => false,
				'number'     => $per_page,
				'offset'     => ( $page - 1 ) * $per_page,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		$total = 0;
		foreach ( $taxonomies as $taxonomy ) {
			$count = wp_count_terms( array( 'taxonomy' => $taxonomy, 'search' => $query_string, 'hide_empty' => false ) );
			if ( ! is_wp_error( $count ) ) {
				$total += (int) $count;
			}
		}
		$results = array();
		foreach ( $terms as $term ) {
			$link      = get_term_link( $term );
			$results[] = array(
				'id'      => (int) $term->term_id,
				'title'   => $term->name,
				'url'     => is_wp_error( $link ) ? '' : $link,
				'type'    => 'term',
				'subtype' => $term->taxonomy,
			);
		}
		return array(
			'results'     => $results,
			'total'       => $total,
			'total_pages' => $per_page > 0 ? (int) ceil( $total / $per_page ) : 0,
			'page'        => $page,
			'per_page'    => $per_page,
			'query'       => $query_string,
		);
	}

	if ( '' !== $subtype ) {
		if ( ! post_type_exists( $subtype ) ) {
			return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type in subtype.', array( 'status' => 400 ) );
		}
		$post_types = array( $subtype );
	} else {
		$post_types = array_values( get_post_types( array( 'exclude_from_search' => false ), 'names' ) );
	}

	$query = new WP_Query(
		array(
			's'                   => $query_string,
			'post_type'           => $post_types,
			'post_status'         => array( 'publish' ),
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'ignore_sticky_posts' => true,
		)
	);
	$results = array();
	foreach ( $query->posts as $row ) {
		if ( ! current_user_can( 'read_post', $row->ID ) ) {
			continue;
		}
		$item = array(
			'id'      => (int) $row->ID,
			'title'   => get_the_title( $row ),
			'url'     => get_permalink( $row ),
			'type'    => 'post',
			'subtype' => $row->post_type,
		);
		if ( $want_snippet ) {
			$item['snippet'] = post_password_required( $row ) ? '' : bt_mcp_posts_snippet( $row->post_content, $query_string, $snippet_len );
		}
		$results[] = $item;
	}

	return array(
		'results'     => $results,
		'total'       => (int) $query->found_posts,
		'total_pages' => (int) $query->max_num_pages,
		'page'        => $page,
		'per_page'    => $per_page,
		'query'       => $query_string,
	);
}

