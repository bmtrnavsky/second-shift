<?php
/**
 * BT-MCP cache URL helpers (no tools): the purge-URL guard and the expansion
 * of a post id into the URLs a page cache stores. Used by
 * class-bt-mcp-handlers-cache-system.php (PORT-PLAN section 3 split rule).
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/cache/class-url-guard.php — the URL rules: this site's
 * host only, http(s), no query string or fragment, no control characters, no
 * "..", backslash, NUL, "*" or "(" (raw or repeatedly percent-decoded), no
 * percent-encoded ASCII, a character allow-list for the path, and the path
 * must sit under the site's own home path.
 * easy-mcp-ai/includes/cache/class-post-urls.php — expanding a post id into
 * the URLs a cache stores: its permalink (trashed posts use their former
 * published slug), the posts page, the post-type archive, and the archives of
 * its public terms; URLs the guard refuses are reported, not silently dropped.
 *
 * Rewritten, not copied: Easy's guard depends on its Site_Host helper, WPML and
 * Polylang discovery and a multisite blog lookup; this port compares the host
 * against home_url() (filterable through `bt_mcp_cache_allowed_hosts`) and
 * drops the translation plugins rather than reading vendor state. The
 * post-URL expansion keeps Easy's sources and its 20-term cap.
 *
 * No tool is defined here and nothing runs at load.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function bt_mcp_cache_scopes() {
	return array( 'posts', 'urls', 'site' );
}

/**
 * Fold the argument aliases clients actually send into the canonical keys.
 *
 * "scope" is the documented key, but callers also send type/cache_type, and a
 * single url/post_id instead of the arrays. Every alias is rewritten here so
 * the rest of the handler (and its unknown-argument check) sees one shape.
 *
 * @param array $args Raw arguments.
 * @return array Canonical arguments.
 */
function bt_mcp_cache_alias_args( $args ) {
	$args = (array) $args;

	if ( empty( $args['scope'] ) || ! is_scalar( $args['scope'] ) ) {
		foreach ( array( 'type', 'cache_type', 'scope_type' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && '' !== trim( (string) $args[ $key ] ) ) {
				$args['scope'] = $args[ $key ];
				break;
			}
		}
	}
	foreach ( array( 'type', 'cache_type', 'scope_type' ) as $key ) {
		unset( $args[ $key ] );
	}

	if ( isset( $args['url'] ) && is_scalar( $args['url'] ) && '' !== trim( (string) $args['url'] ) ) {
		$urls = isset( $args['urls'] ) && is_array( $args['urls'] ) ? $args['urls'] : array();
		$urls[] = $args['url'];
		$args['urls'] = $urls;
	}
	unset( $args['url'] );

	if ( isset( $args['post_id'] ) && is_scalar( $args['post_id'] ) && (int) $args['post_id'] > 0 ) {
		$ids   = isset( $args['post_ids'] ) && is_array( $args['post_ids'] ) ? $args['post_ids'] : array();
		$ids[] = (int) $args['post_id'];
		$args['post_ids'] = $ids;
	}
	unset( $args['post_id'] );

	if ( ! isset( $args['post_ids'] ) && isset( $args['ids'] ) && is_array( $args['ids'] ) ) {
		$args['post_ids'] = $args['ids'];
	}
	unset( $args['ids'] );

	if ( empty( $args['scope'] ) ) {
		if ( ! empty( $args['urls'] ) ) {
			$args['scope'] = 'urls';
		} elseif ( ! empty( $args['post_ids'] ) ) {
			$args['scope'] = 'posts';
		}
	}

	return $args;
}

/**
 * Parse the scope argument, accepting Easy's singular aliases.
 *
 * @param array $args Arguments.
 * @return string|WP_Error
 */

function bt_mcp_cache_scope( $args ) {
	if ( ! array_key_exists( 'scope', $args ) || null === $args['scope'] || '' === $args['scope'] ) {
		return new WP_Error( 'bt_mcp_missing_args', 'scope is required: posts (post_ids), urls (urls) or site (everything).', array( 'status' => 400 ) );
	}
	$scope = is_string( $args['scope'] ) ? strtolower( trim( $args['scope'] ) ) : '';
	$map   = array(
		'post'       => 'posts',
		'page'       => 'posts',
		'pages'      => 'posts',
		'url'        => 'urls',
		'all'        => 'site',
		'everything' => 'site',
		'full'       => 'site',
	);
	if ( isset( $map[ $scope ] ) ) {
		$scope = $map[ $scope ];
	}
	if ( ! in_array( $scope, bt_mcp_cache_scopes(), true ) ) {
		return new WP_Error( 'bt_mcp_bad_scope', 'Invalid scope "' . ( is_scalar( $args['scope'] ) ? (string) $args['scope'] : '?' ) . '". It must be one of: posts, urls, site.', array( 'status' => 400 ) );
	}
	return $scope;
}

/**
 * This site's home URL, split into scheme, authority and path.
 *
 * @return array
 */

function bt_mcp_cache_home() {
	$home   = (string) home_url( '/' );
	$parts  = wp_parse_url( $home );
	$parts  = is_array( $parts ) ? $parts : array();
	$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'https';
	$host   = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
	$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	$path   = isset( $parts['path'] ) ? '/' . trim( (string) $parts['path'], '/' ) : '/';
	return array(
		'scheme'    => $scheme,
		'authority' => $host . $port,
		'path'      => ( '/' === $path || '' === $path ) ? '/' : $path . '/',
	);
}

/**
 * Hosts a purge URL may name: this site only. Filterable for a site served on
 * a second hostname (www vs apex), never for a foreign host.
 *
 * @return string[]
 */

function bt_mcp_cache_allowed_hosts() {
	$home  = bt_mcp_cache_home();
	$hosts = array( $home['authority'] );
	$hosts = apply_filters( 'bt_mcp_cache_allowed_hosts', $hosts );
	$out   = array();
	foreach ( (array) $hosts as $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' !== $host ) {
			$out[] = $host;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Guard a purge URL: this site, http(s), no query string, no path tricks.
 *
 * @param string $input Absolute URL or a path starting with /.
 * @return string|WP_Error
 */

function bt_mcp_cache_guard_url( $input ) {
	$input = trim( (string) $input );
	if ( '' === $input ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'An empty URL was given. Pass this site\'s absolute URLs, or paths starting with /.', array( 'status' => 400 ) );
	}
	if ( strlen( $input ) > 2048 ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'A URL longer than 2048 characters cannot be a page of this site.', array( 'status' => 400 ) );
	}
	if ( preg_match( '/[\x00-\x20\x7f]/', $input ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": a page address cannot contain spaces or control characters.', array( 'status' => 400 ) );
	}
	if ( 0 === strpos( $input, '//' ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": give the scheme (https://…) or a path starting with a single /.', array( 'status' => 400 ) );
	}

	$home = bt_mcp_cache_home();
	$url  = ( '/' === substr( $input, 0, 1 ) ) ? $home['scheme'] . '://' . $home['authority'] . $input : $input;
	$bits = wp_parse_url( $url );
	if ( ! is_array( $bits ) || empty( $bits['host'] ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": not an absolute http(s) URL and not a path starting with /.', array( 'status' => 400 ) );
	}
	$scheme = isset( $bits['scheme'] ) ? strtolower( (string) $bits['scheme'] ) : '';
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": only http and https URLs exist in a page cache.', array( 'status' => 400 ) );
	}
	if ( ! empty( $bits['user'] ) || ! empty( $bits['pass'] ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": a URL with credentials is not a page address.', array( 'status' => 400 ) );
	}
	if ( isset( $bits['query'] ) || isset( $bits['fragment'] ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Remove the query string or fragment from "' . $input . '": caches store pages without them, so such a URL clears nothing or the wrong page.', array( 'status' => 400 ) );
	}

	$host = strtolower( (string) $bits['host'] ) . ( isset( $bits['port'] ) ? ':' . (int) $bits['port'] : '' );
	if ( ! in_array( $host, bt_mcp_cache_allowed_hosts(), true ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": it is not on this site (' . $home['authority'] . '). Only this site\'s own pages can be cleared.', array( 'status' => 400 ) );
	}

	$path = isset( $bits['path'] ) ? (string) $bits['path'] : '/';
	$path = ( '' === $path ) ? '/' : $path;

	$decoded = $path;
	for ( $i = 0; $i < 4; $i++ ) {
		$next = rawurldecode( $decoded );
		if ( $next === $decoded ) {
			break;
		}
		$decoded = $next;
	}
	foreach ( array( '..', '\\', "\0", '*', '(' ) as $needle ) {
		if ( false !== strpos( $decoded, $needle ) ) {
			return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": URLs may not contain "..", a backslash, a NUL byte, "*" or "(", encoded or not.', array( 'status' => 400 ) );
		}
	}
	if ( preg_match( '/%[0-7][0-9a-f]/i', $path ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": it holds a percent-encoded ASCII character. Only characters outside ASCII may be percent-encoded, because a cache that decodes them would clear a different folder.', array( 'status' => 400 ) );
	}
	if ( false !== strpos( $decoded, '//' ) || preg_match( '#(^|/)\.\.?(/|$)#', $decoded ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": a path may not hold an empty segment, or one that starts or ends with ".".', array( 'status' => 400 ) );
	}
	if ( preg_match( '#[^A-Za-z0-9._~!$&\'()*+,;=:@/%\x80-\xff-]#', $path ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": a page address may hold only letters, digits, characters outside ASCII and - . _ ~ ! $ & \' ( ) * + , ; = : @ / %.', array( 'status' => 400 ) );
	}
	if ( 0 !== strpos( rtrim( $decoded, '/' ) . '/', rtrim( $home['path'], '/' ) . '/' ) ) {
		return new WP_Error( 'bt_mcp_invalid_url', 'Refused "' . $input . '": it is outside this site\'s address ' . $home['scheme'] . '://' . $home['authority'] . $home['path'] . '.', array( 'status' => 400 ) );
	}

	return $home['scheme'] . '://' . $host . $path;
}

/**
 * Add one URL row if the guard accepts it; otherwise record why it was dropped.
 *
 * @param array $rows    Rows, keyed by URL (by reference).
 * @param array $dropped Dropped rows (by reference).
 * @param array $row     Candidate: url, source, post_id (optional).
 * @return void
 */

function bt_mcp_cache_add_row( &$rows, &$dropped, $row ) {
	if ( empty( $row['url'] ) ) {
		return;
	}
	$checked = bt_mcp_cache_guard_url( $row['url'] );
	if ( is_wp_error( $checked ) ) {
		$dropped[] = array(
			'url'    => (string) $row['url'],
			'source' => isset( $row['source'] ) ? (string) $row['source'] : 'unknown',
			'reason' => $checked->get_error_message(),
		);
		return;
	}
	if ( ! isset( $rows[ $checked ] ) ) {
		$row['url']       = $checked;
		$rows[ $checked ] = $row;
	}
}

/**
 * The URLs a post id contributes to a page cache.
 *
 * @param int   $post_id Post id.
 * @param array $rows    Rows, keyed by URL (by reference).
 * @param array $dropped Dropped rows (by reference).
 * @return void
 */

function bt_mcp_cache_add_post_rows( $post_id, &$rows, &$dropped ) {
	$post = get_post( (int) $post_id );
	if ( ! $post ) {
		$dropped[] = array(
			'url'    => '',
			'source' => 'post',
			'reason' => 'Post ' . (int) $post_id . ' no longer exists.',
		);
		return;
	}

	$permalink = '';
	if ( in_array( (string) $post->post_status, array( 'publish', 'private' ), true ) ) {
		$permalink = (string) get_permalink( $post );
	} else {
		$name = preg_replace( '/__trashed(-\d+)?$/', '', (string) $post->post_name );
		if ( '' !== (string) $name ) {
			$former              = clone $post;
			$former->post_status = 'publish';
			$former->post_name   = (string) $name;
			$permalink           = (string) get_permalink( $former );
		}
	}
	bt_mcp_cache_add_row(
		$rows,
		$dropped,
		array(
			'url'     => $permalink,
			'source'  => 'permalink',
			'post_id' => (int) $post->ID,
		)
	);

	$posts_page = (int) get_option( 'page_for_posts' );
	if ( 'post' === (string) $post->post_type && $posts_page > 0 && 'page' === (string) get_option( 'show_on_front' ) ) {
		bt_mcp_cache_add_row(
			$rows,
			$dropped,
			array(
				'url'     => (string) get_permalink( $posts_page ),
				'source'  => 'posts_page',
				'post_id' => (int) $post->ID,
			)
		);
	}

	$archive = get_post_type_archive_link( (string) $post->post_type );
	if ( is_string( $archive ) && '' !== $archive ) {
		bt_mcp_cache_add_row(
			$rows,
			$dropped,
			array(
				'url'     => $archive,
				'source'  => 'post_type_archive',
				'post_id' => (int) $post->ID,
			)
		);
	}

	$terms = 0;
	foreach ( (array) get_object_taxonomies( (string) $post->post_type ) as $taxonomy ) {
		$tax = get_taxonomy( $taxonomy );
		if ( ! $tax || empty( $tax->publicly_queryable ) ) {
			continue;
		}
		foreach ( (array) get_the_terms( $post, $taxonomy ) as $term ) {
			if ( $terms >= 20 ) {
				break 2;
			}
			$link = get_term_link( $term );
			if ( is_string( $link ) && '' !== $link ) {
				++$terms;
				bt_mcp_cache_add_row(
					$rows,
					$dropped,
					array(
						'url'     => $link,
						'source'  => 'term_archive',
						'post_id' => (int) $post->ID,
					)
				);
			}
		}
	}
}

/**
 * Whether a cache layer is present on this site.
 *
 * @param string $id Layer id.
 * @return bool
 */

function bt_mcp_cache_url_path( $url ) {
	$bits = wp_parse_url( $url );
	$path = is_array( $bits ) && isset( $bits['path'] ) ? (string) $bits['path'] : '/';
	return rawurldecode( '' === $path ? '/' : $path );
}

/**
 * Purge LiteSpeed through its own actions.
 *
 * @param string $scope    posts|urls|site.
 * @param int[]  $post_ids Post ids.
 * @param array  $rows     URL rows (url, source, post_id).
 * @param bool   $dry_run  Dry run.
 * @return array Layer row.
 */
