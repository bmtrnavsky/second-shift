<?php
/**
 * BT-MCP posts handlers (4 read/maintenance tools) + shared posts helpers.
 *
 * Borrow: easy-mcp-ai includes/tools/posts/class-{get-post,get-post-full,
 * delete-post,create-preview-link}.php (GPLv2+) as base: full post shape,
 * sectioned get, trash-by-default delete, already-public refusal for preview
 * links. Royal MCP Server.php (GPLv2+) idiom: extra fields (menu_order,
 * post_parent, password, comment_status, ping_status), saved_fields read-back.
 *
 * Rewritten, not copied: core APIs instead of Easy's internal REST round-trip;
 * arguments are JSON-decoded and unslashed, written values are wp_slash'ed
 * once before core writes (no wp_unslash of content) so backslashes round-trip;
 * meta helpers only expose keys registered with show_in_rest and refuse
 * `_`-prefixed keys; preview links are core preview links (login required, no
 * expiry) - see NEEDS-DECISION N-12; `id` and `post_id` are aliases.
 *
 * Danger: wp_delete_post trashes by default and force needs delete_post;
 * this file holds the shared helpers used by the posts-* handler files
 * (write, search, meta, blocks), so loading any posts tool loads them.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus
 * object-level current_user_can() checks. No OAuth, no tiering checks.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_POSTS_MAX_REPLACE_BYTES' ) ) {
	define( 'BT_MCP_POSTS_MAX_REPLACE_BYTES', 204800 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_PATTERN_CHARS' ) ) {
	define( 'BT_MCP_POSTS_MAX_PATTERN_CHARS', 500 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_TERMS' ) ) {
	define( 'BT_MCP_POSTS_MAX_TERMS', 100 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_META_KEYS' ) ) {
	define( 'BT_MCP_POSTS_MAX_META_KEYS', 100 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_CONTENT_BYTES' ) ) {
	define( 'BT_MCP_POSTS_MAX_CONTENT_BYTES', 1048576 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_SNIPPET_CHARS' ) ) {
	define( 'BT_MCP_POSTS_MAX_SNIPPET_CHARS', 1000 );
}

/**
 * Resolve the post ID from `id` or `post_id`.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_posts_id( $args ) {
	foreach ( array( 'id', 'post_id', 'post', 'postId', 'page_id', 'object_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
			return absint( $args[ $key ] );
		}
	}
	return new WP_Error( 'bt_mcp_missing_id', 'Post ID is required (post_id; aliases: id, post, postId, page_id, object_id).', array( 'status' => 400 ) );
}

/**
 * Load the target post or return an error.
 *
 * @param array $args Handler arguments.
 * @return WP_Post|WP_Error
 */
function bt_mcp_posts_get( $args ) {
	$post_id = bt_mcp_posts_id( $args );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	return $post;
}

/**
 * Shape a post for list/create/update output.
 *
 * @param WP_Post $post Post object.
 * @return array
 */
function bt_mcp_posts_shape( $post ) {
	return array(
		'id'       => (int) $post->ID,
		'title'    => get_the_title( $post ),
		'slug'     => $post->post_name,
		'status'   => $post->post_status,
		'type'     => $post->post_type,
		'date'     => $post->post_date,
		'modified' => $post->post_modified,
		'link'     => get_permalink( $post ),
		'author'   => (int) $post->post_author,
		'excerpt'  => $post->post_excerpt,
	);
}

/**
 * Shape a post with every field wp_get_post promised.
 *
 * @param WP_Post $post Post object.
 * @return array
 */
function bt_mcp_posts_shape_full( $post ) {
	$out                   = bt_mcp_posts_shape( $post );
	$out['content']        = $post->post_content;
	$out['comment_status'] = $post->comment_status;
	$out['ping_status']    = $post->ping_status;
	$out['post_parent']    = (int) $post->post_parent;
	$out['menu_order']     = (int) $post->menu_order;
	$out['featured_media'] = (int) get_post_thumbnail_id( $post->ID );
	$out['sticky']         = is_sticky( $post->ID );
	$out['format']         = get_post_format( $post->ID );
	if ( ! $out['format'] ) {
		$out['format'] = 'standard';
	}
	$out['categories'] = array_map( 'intval', wp_get_post_categories( $post->ID ) );
	$out['tags']       = array_map( 'intval', wp_get_post_tags( $post->ID, array( 'fields' => 'ids' ) ) );
	$out['meta']       = bt_mcp_posts_visible_meta( $post->ID );
	return $out;
}

/**
 * Read back the persisted fields of a post (Royal saved_fields idiom).
 *
 * @param int $post_id Post ID.
 * @return array
 */
function bt_mcp_posts_saved_fields( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return array();
	}
	return array(
		'title'          => $post->post_title,
		'slug'           => $post->post_name,
		'status'         => $post->post_status,
		'excerpt'        => $post->post_excerpt,
		'content_length' => strlen( (string) $post->post_content ),
		'content_sha256' => hash( 'sha256', (string) $post->post_content ),
		'modified'       => $post->post_modified,
		'modified_gmt'   => $post->post_modified_gmt,
	);
}

/**
 * Non-internal post statuses.
 *
 * @return array Status name => WP_Post_Status.
 */
function bt_mcp_posts_status_map() {
	return (array) get_post_stati( array( 'internal' => false ), 'objects' );
}

/**
 * Validate a requested status and the capability it needs.
 *
 * @param string      $status Status name.
 * @param object|null $pto    Post type object (for publish_posts).
 * @return true|WP_Error
 */
function bt_mcp_posts_check_status( $status, $pto = null ) {
	$statuses = bt_mcp_posts_status_map();
	if ( ! isset( $statuses[ $status ] ) ) {
		return new WP_Error( 'bt_mcp_bad_status', 'Unsupported post status.', array( 'status' => 400 ) );
	}
	if ( in_array( $status, array( 'publish', 'private' ), true ) ) {
		$cap = ( $pto && isset( $pto->cap->publish_posts ) ) ? $pto->cap->publish_posts : 'publish_posts';
		if ( ! current_user_can( $cap ) ) {
			return new WP_Error( 'bt_mcp_cannot_publish', 'You cannot set this post status.', array( 'status' => 403 ) );
		}
	}
	return true;
}

/**
 * Refuse a `post_type` argument that contradicts the post.
 *
 * @param WP_Post $post Post object.
 * @param array   $args Handler arguments.
 * @return true|WP_Error
 */
function bt_mcp_posts_type_arg_ok( $post, $args ) {
	if ( empty( $args['post_type'] ) ) {
		return true;
	}
	$wanted = sanitize_key( (string) $args['post_type'] );
	$pto    = get_post_type_object( $post->post_type );
	if ( $wanted === $post->post_type ) {
		return true;
	}
	if ( $pto && ! empty( $pto->rest_base ) && sanitize_key( (string) $pto->rest_base ) === $wanted ) {
		return true;
	}
	return new WP_Error( 'bt_mcp_post_type_mismatch', 'post_type does not match the type of this post.', array( 'status' => 400 ) );
}

/**
 * Meta keys registered for a post type with show_in_rest.
 *
 * @param string $post_type Post type slug.
 * @return array Key => registration args.
 */
function bt_mcp_posts_registered_meta( $post_type ) {
	$out = array();
	if ( ! function_exists( 'get_registered_meta_keys' ) ) {
		return $out;
	}
	foreach ( array( (string) $post_type, '' ) as $subtype ) {
		foreach ( (array) get_registered_meta_keys( 'post', $subtype ) as $key => $registration ) {
			if ( empty( $registration['show_in_rest'] ) ) {
				continue;
			}
			$out[ $key ] = $registration;
		}
	}
	return $out;
}

/**
 * Whether a value matches a registered show_in_rest schema type.
 *
 * @param mixed $value Value sent.
 * @param array $types Schema type or types.
 * @return bool
 */
function bt_mcp_posts_meta_type_matches( $value, $types ) {
	$actual = 'string';
	if ( is_int( $value ) ) {
		$actual = 'integer';
	} elseif ( is_float( $value ) ) {
		$actual = 'number';
	} elseif ( is_bool( $value ) ) {
		$actual = 'boolean';
	} elseif ( is_array( $value ) ) {
		$actual = 'array';
	} elseif ( null === $value ) {
		$actual = 'null';
	}
	foreach ( (array) $types as $type ) {
		$type = (string) $type;
		if ( $type === $actual ) {
			return true;
		}
		if ( 'number' === $type && is_int( $value ) ) {
			return true;
		}
		if ( 'object' === $type && is_array( $value ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Write one registered meta key, honouring the single/multiple registration.
 *
 * @param int    $post_id      Post ID.
 * @param string $key          Meta key (unslashed).
 * @param mixed  $value        Value (JSON-decoded, unslashed).
 * @param array  $registration Registered meta args.
 * @return mixed|WP_Error Read-back value, or an error when the caller lost the cap.
 */
function bt_mcp_posts_write_meta( $post_id, $key, $value, $registration ) {
	if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
		return new WP_Error( 'bt_mcp_forbidden_meta', 'You cannot edit this meta key.', array( 'status' => 403 ) );
	}
	$single = ! isset( $registration['single'] ) || $registration['single'];
	if ( ! $single && is_array( $value ) ) {
		delete_post_meta( $post_id, wp_slash( $key ) );
		foreach ( $value as $one ) {
			add_post_meta( $post_id, wp_slash( $key ), wp_slash( $one ) );
		}
		return get_post_meta( $post_id, $key, false );
	}
	update_post_meta( $post_id, wp_slash( $key ), wp_slash( $value ) );
	return get_post_meta( $post_id, $key, true );
}

/**
 * Apply a meta map to a post: registered, unprotected, authorized keys only.
 *
 * @param int   $post_id Post ID.
 * @param array $meta    Key/value map (JSON-decoded, unslashed).
 * @return array { saved: array, ignored: array }
 */
function bt_mcp_posts_apply_meta( $post_id, $meta ) {
	$saved        = array();
	$ignored      = array();
	$post_type    = (string) get_post_type( $post_id );
	$registered   = bt_mcp_posts_registered_meta( $post_type );
	$meta         = is_array( $meta ) ? $meta : array();
	$key_position = 0;
	foreach ( $meta as $key => $value ) {
		++$key_position;
		if ( $key_position > BT_MCP_POSTS_MAX_META_KEYS ) {
			$ignored[] = (string) $key;
			continue;
		}
		$key = (string) $key;
		if ( '' === $key || is_protected_meta( $key, 'post' ) || ! isset( $registered[ $key ] ) ) {
			$ignored[] = $key;
			continue;
		}
		$schema = isset( $registered[ $key ]['show_in_rest']['schema']['type'] ) ? $registered[ $key ]['show_in_rest']['schema']['type'] : '';
		if ( '' !== $schema && ! bt_mcp_posts_meta_type_matches( $value, $schema ) ) {
			$ignored[] = $key;
			continue;
		}
		if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
			$ignored[] = $key;
			continue;
		}
		$written = bt_mcp_posts_write_meta( $post_id, $key, $value, $registered[ $key ] );
		if ( is_wp_error( $written ) ) {
			$ignored[] = $key;
			continue;
		}
		$saved[ $key ] = $written;
	}
	return array(
		'saved'   => $saved,
		'ignored' => array_values( array_unique( $ignored ) ),
	);
}

/**
 * Registered, unprotected meta actually stored on a post.
 *
 * @param int $post_id Post ID.
 * @return array
 */
function bt_mcp_posts_visible_meta( $post_id ) {
	$registered = bt_mcp_posts_registered_meta( (string) get_post_type( $post_id ) );
	$out        = array();
	foreach ( array_keys( $registered ) as $key ) {
		if ( is_protected_meta( $key, 'post' ) ) {
			continue;
		}
		$values = get_post_meta( $post_id, $key, false );
		if ( empty( $values ) ) {
			continue;
		}
		$values      = array_map( 'maybe_unserialize', $values );
		$out[ $key ] = ( 1 === count( $values ) ) ? $values[0] : $values;
	}
	return $out;
}

/**
 * Validate a post format before any write (A-4): core silently coerces an
 * unknown format to standard, so an unknown one is refused up front.
 *
 * @param mixed $format Requested format ('' = not sent).
 * @return true|WP_Error
 */
function bt_mcp_posts_check_format( $format ) {
	$format = sanitize_key( (string) $format );
	if ( '' === $format || 'standard' === $format ) {
		return true;
	}
	$known = function_exists( 'get_post_format_slugs' ) ? array_keys( (array) get_post_format_slugs() ) : array();
	if ( $known && ! in_array( $format, $known, true ) ) {
		return new WP_Error( 'bt_mcp_bad_format', 'format must be one of: standard, ' . implode( ', ', array_diff( $known, array( 'standard' ) ) ) . '.', array( 'status' => 400 ) );
	}
	return true;
}

/**
 * Mark an error raised AFTER the post row was written (A-4). The error
 * carries the post ID and says so, so an agent never retries a create that
 * already succeeded (duplicate drafts) and knows an update partly applied.
 *
 * @param WP_Error $error   The follow-up step's error.
 * @param int      $post_id The post that was written.
 * @param string   $verb    'created' or 'updated'.
 * @return WP_Error
 */
function bt_mcp_posts_partial_error( $error, $post_id, $verb ) {
	$data = $error->get_error_data();
	$data = is_array( $data ) ? $data : array();
	$data['post_id'] = (int) $post_id;
	$data['partial'] = true;
	$data[ 'created' === $verb ? 'created' : 'updated' ] = true;
	$hint = ( 'created' === $verb )
		? ' The post WAS created (post_id ' . (int) $post_id . '); do not retry the create, fix it with an update call.'
		: ' The post fields WERE updated (post_id ' . (int) $post_id . '); only this follow-up step failed.';
	return new WP_Error( $error->get_error_code(), $error->get_error_message() . $hint, $data );
}

/**
 * Validate a featured image ID: attachment, image mime, editable by caller.
 *
 * @param int $media_id Attachment ID (0 removes the thumbnail).
 * @return true|WP_Error
 */
function bt_mcp_posts_check_thumbnail( $media_id ) {
	$media_id = absint( $media_id );
	if ( 0 === $media_id ) {
		return true;
	}
	$attachment = get_post( $media_id );
	if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
		return new WP_Error( 'bt_mcp_bad_featured_media', 'featured_media is not an attachment ID.', array( 'status' => 400 ) );
	}
	$mime = get_post_mime_type( $media_id );
	if ( ! $mime || 0 !== strpos( (string) $mime, 'image/' ) ) {
		return new WP_Error( 'bt_mcp_bad_featured_media', 'featured_media must be an image attachment.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( 'edit_post', $media_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden_media', 'You cannot use this attachment as a featured image.', array( 'status' => 403 ) );
	}
	return true;
}

/**
 * Whether a taxonomy can take terms of this post type from the caller.
 *
 * @param string $taxonomy  Taxonomy slug.
 * @param string $post_type Post type slug.
 * @return object|WP_Error Taxonomy object.
 */
function bt_mcp_posts_assignable_taxonomy( $taxonomy, $post_type ) {
	$tax = get_taxonomy( $taxonomy );
	if ( ! $tax || ! is_object_in_taxonomy( $post_type, $taxonomy ) ) {
		return new WP_Error( 'bt_mcp_bad_taxonomy', 'Taxonomy not available for this post type.', array( 'status' => 400 ) );
	}
	if ( ! current_user_can( $tax->cap->assign_terms ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot assign terms in this taxonomy.', array( 'status' => 403 ) );
	}
	return $tax;
}

/**
 * Apply categories, tags, tag_names and tax_input to a post.
 *
 * Tags and tag_names are combined and replace the tag set. Each tax_input
 * entry replaces that taxonomy's terms. Missing tags are created only when
 * the caller may create terms there (assign_terms for flat taxonomies,
 * edit_terms for hierarchical ones), as the REST API requires.
 *
 * @param int    $post_id   Post ID.
 * @param string $post_type Post type slug.
 * @param array  $args      Handler arguments.
 * @return array { created_tag_ids: int[], ignored_taxonomies: string[] }
 */
function bt_mcp_posts_apply_terms( $post_id, $post_type, $args ) {
	$out = array(
		'created_tag_ids'    => array(),
		'ignored_taxonomies' => array(),
	);

	if ( isset( $args['categories'] ) && is_array( $args['categories'] ) ) {
		$tax = bt_mcp_posts_assignable_taxonomy( 'category', $post_type );
		if ( is_wp_error( $tax ) ) {
			$out['ignored_taxonomies'][] = 'category';
		} else {
			wp_set_post_categories( $post_id, array_map( 'absint', array_slice( $args['categories'], 0, BT_MCP_POSTS_MAX_TERMS ) ) );
		}
	}

	$tag_ids = array();
	if ( isset( $args['tags'] ) && is_array( $args['tags'] ) ) {
		$tag_ids = array_map( 'absint', array_slice( $args['tags'], 0, BT_MCP_POSTS_MAX_TERMS ) );
	}
	if ( isset( $args['tag_names'] ) && is_array( $args['tag_names'] ) && ! empty( $args['tag_names'] ) ) {
		$tax = bt_mcp_posts_assignable_taxonomy( 'post_tag', $post_type );
		if ( is_wp_error( $tax ) ) {
			$out['ignored_taxonomies'][] = 'post_tag';
		} else {
			foreach ( array_slice( $args['tag_names'], 0, BT_MCP_POSTS_MAX_TERMS ) as $tag_name ) {
				$tag_name = trim( sanitize_text_field( (string) $tag_name ) );
				if ( '' === $tag_name ) {
					continue;
				}
				$found = term_exists( sanitize_title( $tag_name ), 'post_tag' );
				if ( ! $found ) {
					$found = term_exists( $tag_name, 'post_tag' );
				}
				if ( ! $found ) {
					$found = wp_insert_term( wp_slash( $tag_name ), 'post_tag' );
					if ( is_wp_error( $found ) ) {
						continue;
					}
					$out['created_tag_ids'][] = (int) $found['term_id'];
				}
				if ( is_array( $found ) && ! empty( $found['term_id'] ) ) {
					$tag_ids[] = (int) $found['term_id'];
				}
			}
		}
	}
	if ( ! empty( $tag_ids ) || isset( $args['tag_names'] ) ) {
		$tax = get_taxonomy( 'post_tag' );
		if ( $tax && is_object_in_taxonomy( $post_type, 'post_tag' ) && current_user_can( $tax->cap->assign_terms ) ) {
			wp_set_post_terms( $post_id, array_values( array_unique( $tag_ids ) ), 'post_tag', false );
		} elseif ( ! empty( $tag_ids ) ) {
			$out['ignored_taxonomies'][] = 'post_tag';
		}
	}

	if ( isset( $args['tax_input'] ) && is_array( $args['tax_input'] ) ) {
		$handled = 0;
		foreach ( $args['tax_input'] as $tax_slug => $term_ids ) {
			++$handled;
			if ( $handled > 20 ) {
				break;
			}
			$tax_slug = sanitize_key( (string) $tax_slug );
			if ( '' === $tax_slug || 'post_tag' === $tax_slug || ! is_array( $term_ids ) ) {
				continue;
			}
			$tax = bt_mcp_posts_assignable_taxonomy( $tax_slug, $post_type );
			if ( is_wp_error( $tax ) ) {
				$out['ignored_taxonomies'][] = $tax_slug;
				continue;
			}
			wp_set_post_terms( $post_id, array_map( 'absint', array_slice( $term_ids, 0, BT_MCP_POSTS_MAX_TERMS ) ), $tax_slug, false );
		}
	}

	$out['created_tag_ids']    = array_values( array_unique( $out['created_tag_ids'] ) );
	$out['ignored_taxonomies'] = array_values( array_unique( $out['ignored_taxonomies'] ) );
	return $out;
}

/**
 * Plain-text snippet windowed around the first match of a query.
 *
 * @param string $content Raw post content.
 * @param string $query   Search query.
 * @param int    $length  Snippet length in characters.
 * @return string
 */
function bt_mcp_posts_snippet( $content, $query, $length ) {
	$length = max( 20, min( BT_MCP_POSTS_MAX_SNIPPET_CHARS, absint( $length ) ) );
	$text   = strip_shortcodes( (string) $content );
	if ( function_exists( 'excerpt_remove_blocks' ) ) {
		$text = excerpt_remove_blocks( $text );
	}
	$text = wp_strip_all_tags( $text );
	$text = preg_replace( '/\s+/u', ' ', $text );
	if ( null === $text ) {
		$text = preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $content ) );
	}
	$text = trim( (string) $text );
	if ( '' === $text ) {
		return '';
	}

	$position = false;
	if ( '' !== $query ) {
		$position = function_exists( 'mb_stripos' ) ? mb_stripos( $text, $query, 0, 'UTF-8' ) : stripos( $text, $query );
	}
	$start = 0;
	if ( false !== $position ) {
		$start = max( 0, (int) $position - (int) floor( $length / 3 ) );
	}
	$snippet = function_exists( 'mb_substr' ) ? mb_substr( $text, $start, $length, 'UTF-8' ) : substr( $text, $start, $length );
	$total   = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	if ( $start > 0 ) {
		$snippet = '…' . $snippet;
	}
	if ( ( $start + $length ) < $total ) {
		$snippet .= '…';
	}
	return $snippet;
}

/**
 * Parse the clear[] list for wp_update_post.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error Field names.
 */
function bt_mcp_posts_parse_clear( $args ) {
	if ( ! isset( $args['clear'] ) ) {
		return array();
	}
	$clear = is_array( $args['clear'] ) ? $args['clear'] : array( $args['clear'] );
	$out   = array();
	foreach ( $clear as $field ) {
		$field = sanitize_key( (string) $field );
		if ( ! in_array( $field, array( 'title', 'content', 'excerpt' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_clear', 'clear accepts only title, content and excerpt.', array( 'status' => 400 ) );
		}
		if ( isset( $args[ $field ] ) && '' !== (string) $args[ $field ] ) {
			return new WP_Error( 'bt_mcp_clear_conflict', $field . ' is both given a value and named in clear.', array( 'status' => 400 ) );
		}
		$out[] = $field;
	}
	return array_values( array_unique( $out ) );
}

/**
 * wp_create_post: create a post of any REST-visible post type.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_get_post( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_post' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'read_post', $post->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this post.', array( 'status' => 403 ) );
	}
	$type_ok = bt_mcp_posts_type_arg_ok( $post, $args );
	if ( is_wp_error( $type_ok ) ) {
		return $type_ok;
	}
	return bt_mcp_posts_shape_full( $post );
}

/**
 * wp_get_post_full: post + meta + terms + counts in one call.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_get_post_full( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_post_full' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	$type_ok = bt_mcp_posts_type_arg_ok( $post, $args );
	if ( is_wp_error( $type_ok ) ) {
		return $type_ok;
	}

	$context = isset( $args['context'] ) ? sanitize_key( (string) $args['context'] ) : 'edit';
	if ( 'edit' === $context ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Edit context requires edit_post on this post.', array( 'status' => 403 ) );
		}
	} elseif ( ! current_user_can( 'read_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this post.', array( 'status' => 403 ) );
	}

	$sections = isset( $args['sections'] ) && is_array( $args['sections'] ) ? array_map( 'sanitize_key', $args['sections'] ) : array( 'post', 'meta', 'terms', 'counts' );
	$out      = array( 'id' => $post_id );

	if ( in_array( 'post', $sections, true ) ) {
		$out['post'] = bt_mcp_posts_shape_full( $post );
	}
	if ( in_array( 'meta', $sections, true ) ) {
		$out['meta'] = bt_mcp_posts_visible_meta( $post_id );
	}
	if ( in_array( 'terms', $sections, true ) ) {
		$taxes     = get_object_taxonomies( $post->post_type, 'names' );
		$terms_out = array();
		foreach ( $taxes as $tax_slug ) {
			$terms = get_the_terms( $post_id, $tax_slug );
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			$terms_out[ $tax_slug ] = array_values(
				array_map(
					function ( $term ) {
						return array(
							'term_id' => (int) $term->term_id,
							'name'    => $term->name,
							'slug'    => $term->slug,
						);
					},
					$terms
				)
			);
		}
		$out['terms'] = $terms_out;
	}
	if ( in_array( 'counts', $sections, true ) ) {
		$out['comment_count']  = (int) $post->comment_count;
		$out['revision_count'] = count( wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) ) );
	}
	return $out;
}

/**
 * wp_list_posts: filtered, paginated post list.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_delete_post( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_post' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( 'attachment' === $post->post_type ) {
		return new WP_Error( 'bt_mcp_use_media_tool', 'Use wp_delete_media for attachments.', array( 'status' => 400 ) );
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'delete_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this post.', array( 'status' => 403 ) );
	}

	$previous_status = $post->post_status;
	$title           = get_the_title( $post );

	return bt_mcp_content_remove( $post_id, $title, $previous_status, $args, 'wp_delete_post', 'post' );
}

/**
 * wp_add_post_terms: add or replace terms on a post.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_create_preview_link( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_preview_link' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( isset( $args['expires_in_minutes'] ) ) {
		return new WP_Error( 'bt_mcp_unsupported_arg', 'Preview links have no expiry in this build; expires_in_minutes is not supported (see NEEDS-DECISION N-12).', array( 'status' => 400 ) );
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post, so you cannot preview it.', array( 'status' => 403 ) );
	}
	if ( 'publish' === $post->post_status && '' === (string) $post->post_password ) {
		return new WP_Error( 'bt_mcp_already_public', 'This item is already public at ' . get_permalink( $post ) . '.', array( 'status' => 400 ) );
	}
	if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
		return new WP_Error( 'bt_mcp_not_previewable', 'This item cannot be previewed in status ' . $post->post_status . '.', array( 'status' => 400 ) );
	}
	$pto = get_post_type_object( $post->post_type );
	if ( ! $pto || empty( $pto->public ) ) {
		return new WP_Error( 'bt_mcp_not_previewable', 'This post type has no public page.', array( 'status' => 400 ) );
	}

	$link = get_preview_post_link( $post );
	if ( ! $link ) {
		return new WP_Error( 'bt_mcp_no_preview', 'No preview link available for this item.', array( 'status' => 400 ) );
	}
	return array(
		'post_id'   => $post_id,
		'post_type' => $post->post_type,
		'status'    => $post->post_status,
		'url'       => $link,
		'notice'    => 'This is a core preview link: it requires a logged-in user with edit access and does not expire. See NEEDS-DECISION N-12 for signed, shareable links.',
	);
}

/* ------------------------------------------------------------------ */
/* Post-type-parameterized content stack                               */
/* ------------------------------------------------------------------ */
/**
 * The field pipelines wp_create_post/wp_update_post share with
 * wp_create_page/wp_update_page, parameterized by post type (and noun for
 * the messages that name it). Posts-only branches (sticky, format,
 * trash-on-create) and pages-only branches (page-only parent, template
 * nuance, children_orphaned) stay in their own handlers; everything here
 * behaves identically for both.
 *
 * @package BT_MCP
 */

/**
 * Extract the title/content/excerpt triple with NUL bytes stripped.
 *
 * @param array $args Handler arguments.
 * @return array
 */
function bt_mcp_content_text( $args ) {
	return array(
		'title'             => isset( $args['title'] ) && is_scalar( $args['title'] ) ? bt_mcp_strip_nul( (string) $args['title'] ) : '',
		'content'           => isset( $args['content'] ) && is_scalar( $args['content'] ) ? bt_mcp_strip_nul( (string) $args['content'] ) : '',
		'excerpt'           => isset( $args['excerpt'] ) && is_scalar( $args['excerpt'] ) ? bt_mcp_strip_nul( (string) $args['excerpt'] ) : '',
		'allow_empty_title' => ! empty( $args['allow_empty_title'] ),
	);
}

/**
 * Refuse a create whose title/content/excerpt are all empty.
 *
 * @param string $title   Title.
 * @param string $content Content.
 * @param string $excerpt Excerpt.
 * @param bool   $allow_empty_title Whether an empty title is allowed.
 * @param string $noun    'post' or 'page', for the message.
 * @return true|WP_Error
 */
function bt_mcp_content_require_for_create( $title, $content, $excerpt, $allow_empty_title, $noun ) {
	if ( ! $allow_empty_title && '' === trim( $title ) ) {
		return new WP_Error( 'bt_mcp_empty_post', 'Title is required (pass allow_empty_title to create a ' . $noun . ' from content or excerpt only).', array( 'status' => 400 ) );
	}
	if ( $allow_empty_title && '' === trim( $title ) && '' === trim( $content ) && '' === trim( $excerpt ) ) {
		return new WP_Error( 'bt_mcp_empty_post', 'Title, content, or excerpt is required.', array( 'status' => 400 ) );
	}
	return true;
}

/**
 * Validate the date pair (date xor date_gmt) and the future rule.
 *
 * @param array  $args   Handler arguments.
 * @param string $status Target status.
 * @return array|WP_Error Key => value post columns.
 */
function bt_mcp_content_dates( $args, $status ) {
	$has_date     = isset( $args['date'] ) && '' !== (string) $args['date'];
	$has_date_gmt = isset( $args['date_gmt'] ) && '' !== (string) $args['date_gmt'];
	if ( $has_date && $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_date_conflict', 'Send date or date_gmt, not both.', array( 'status' => 400 ) );
	}
	if ( 'future' === $status && ! $has_date && ! $has_date_gmt ) {
		return new WP_Error( 'bt_mcp_missing_date', 'status "future" requires date or date_gmt.', array( 'status' => 400 ) );
	}
	$out = array();
	if ( $has_date ) {
		if ( false === strtotime( (string) $args['date'] ) ) {
			return new WP_Error( 'bt_mcp_bad_date', 'date is not a parseable date-time.', array( 'status' => 400 ) );
		}
		$out['post_date'] = sanitize_text_field( (string) $args['date'] );
	}
	if ( $has_date_gmt ) {
		if ( false === strtotime( (string) $args['date_gmt'] ) ) {
			return new WP_Error( 'bt_mcp_bad_date', 'date_gmt is not a parseable date-time.', array( 'status' => 400 ) );
		}
		$out['post_date_gmt'] = sanitize_text_field( (string) $args['date_gmt'] );
	}
	return $out;
}

/**
 * Validate comment_status / ping_status values.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_content_discussion( $args ) {
	$out = array();
	foreach ( array( 'comment_status', 'ping_status' ) as $field ) {
		if ( ! isset( $args[ $field ] ) ) {
			continue;
		}
		$value = sanitize_key( (string) $args[ $field ] );
		if ( ! in_array( $value, array( 'open', 'closed' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_' . $field, $field . ' must be open or closed.', array( 'status' => 400 ) );
		}
		$out[ $field ] = $value;
	}
	return $out;
}

/**
 * Validate an author reassignment.
 *
 * @param mixed  $author   Candidate user ID.
 * @param object $pto      Post type object.
 * @param bool   $reassign Whether this is an update reassignment (message).
 * @return int|WP_Error
 */
function bt_mcp_content_author( $author, $pto, $reassign = false ) {
	if ( ! current_user_can( $pto->cap->edit_others_posts ) ) {
		return new WP_Error( 'bt_mcp_forbidden', $reassign ? 'You cannot reassign the author.' : 'You cannot assign another author.', array( 'status' => 403 ) );
	}
	$author_id = absint( $author );
	if ( ! $author_id || ! get_userdata( $author_id ) ) {
		return new WP_Error( 'bt_mcp_bad_author', 'author is not an existing user ID.', array( 'status' => 400 ) );
	}
	return $author_id;
}

/**
 * Slug, password, template and menu_order columns shared by every
 * create/update path: an empty slug keeps the current one, an empty
 * password clears it on update and sets it on create, a template is
 * stored as the page_template meta.
 *
 * @param array $args Handler arguments.
 * @return array Key => value post columns.
 */
function bt_mcp_content_named_fields( $args ) {
	$fields = array();
	if ( isset( $args['slug'] ) && '' !== (string) $args['slug'] ) {
		$fields['post_name'] = sanitize_title( (string) $args['slug'] );
	}
	if ( isset( $args['password'] ) ) {
		$fields['post_password'] = wp_slash( (string) $args['password'] );
	}
	if ( isset( $args['template'] ) ) {
		$fields['page_template'] = sanitize_text_field( (string) $args['template'] );
	}
	if ( isset( $args['menu_order'] ) ) {
		$fields['menu_order'] = (int) $args['menu_order'];
	}
	return $fields;
}

/**
 * Validate a parent ID for create/update.
 *
 * Posts must name an existing post of the same type; pages must name an
 * existing page, never the page itself.
 *
 * @param mixed  $parent_id Candidate parent.
 * @param string $post_type Post type being written.
 * @param int    $self_id   Current item ID (0 on create, enables the self check).
 * @return int|WP_Error
 */
function bt_mcp_content_parent( $parent_id, $post_type, $self_id = 0 ) {
	$parent_id = absint( $parent_id );
	if ( 0 === $parent_id ) {
		return 0;
	}
	$parent = get_post( $parent_id );
	if ( ! $parent || $post_type !== $parent->post_type ) {
		if ( 'page' === $post_type ) {
			return new WP_Error( 'bt_mcp_bad_parent', 'post_parent must be an existing page ID.', array( 'status' => 400 ) );
		}
		return new WP_Error( 'bt_mcp_bad_parent', 'post_parent must be an existing post of the same type.', array( 'status' => 400 ) );
	}
	if ( $self_id && $parent_id === (int) $self_id ) {
		return new WP_Error( 'bt_mcp_bad_parent', 'A page cannot be its own parent.', array( 'status' => 400 ) );
	}
	return $parent_id;
}

/**
 * Validate the optional status change of an update: trash is refused in
 * favour of the delete tool, anything else goes through the status map.
 *
 * @param array  $args        Handler arguments.
 * @param object $pto         Post type object.
 * @param string $delete_tool Delete tool name, for the trash refusal.
 * @return string|null|WP_Error Requested status, null when unchanged.
 */
function bt_mcp_content_update_status( $args, $pto, $delete_tool ) {
	if ( ! isset( $args['status'] ) ) {
		return null;
	}
	$status = sanitize_key( (string) $args['status'] );
	if ( 'trash' === $status ) {
		return new WP_Error( 'bt_mcp_use_delete', 'Cannot set status to "trash" here; use ' . $delete_tool . '.', array( 'status' => 400 ) );
	}
	$check = bt_mcp_posts_check_status( $status, $pto );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	return $status;
}

/**
 * Refuse an update that would leave title, content and excerpt all empty.
 *
 * @param string $title   Resulting title.
 * @param string $content Resulting content.
 * @param string $excerpt Resulting excerpt.
 * @return true|WP_Error
 */
function bt_mcp_content_resulting_empty( $title, $content, $excerpt ) {
	if ( '' === trim( (string) $title ) && '' === trim( (string) $content ) && '' === trim( (string) $excerpt ) ) {
		return new WP_Error( 'bt_mcp_empty_post', 'An update may not leave title, content and excerpt all empty.', array( 'status' => 400 ) );
	}
	return true;
}

/**
 * Validate featured_media BEFORE a write, so a bad value refuses the whole
 * call and nothing is created or changed (A-4).
 *
 * @param array $args Handler arguments.
 * @return true|WP_Error
 */
function bt_mcp_content_check_media( $args ) {
	if ( ! isset( $args['featured_media'] ) ) {
		return true;
	}
	return bt_mcp_posts_check_thumbnail( $args['featured_media'] );
}

/**
 * Record the acting account as the post's last editor (what wp-admin writes
 * as `_edit_last`), so an Admin/Editor edit through the tools clears a
 * low-role last editor the same way a wp-admin edit does.
 *
 * @param int $post_id Post ID.
 */
function bt_mcp_content_note_editor( $post_id ) {
	$uid = (int) get_current_user_id();
	if ( $uid > 0 ) {
		update_post_meta( (int) $post_id, '_edit_last', $uid );
	}
}

/**
 * Trash a post or page, or delete it permanently with force.
 *
 * @param int    $post_id         Item ID.
 * @param string $title           Item title, for the result.
 * @param string $previous_status Status before the call, for the result.
 * @param array  $args            Handler arguments.
 * @param string $delete_tool     Delete tool name, for the trash guard.
 * @param string $trash_type      Trash-guard type ('post' or 'page').
 * @return array|WP_Error
 */
function bt_mcp_content_remove( $post_id, $title, $previous_status, $args, $delete_tool, $trash_type ) {
	if ( ! empty( $args['force'] ) ) {
		$result = wp_delete_post( $post_id, true );
		if ( ! $result ) {
			return new WP_Error( 'bt_mcp_delete_failed', 'Permanent delete failed.', array( 'status' => 500 ) );
		}
		return array(
			'deleted'         => true,
			'trashed'         => false,
			'id'              => $post_id,
			'title'           => $title,
			'previous_status' => $previous_status,
		);
	}

	// EMPTY_TRASH_DAYS=0 turns wp_trash_post into a permanent delete.
	$trashable = bt_mcp_trash_available( $trash_type, $delete_tool );
	if ( is_wp_error( $trashable ) ) {
		return $trashable;
	}
	$trashed = wp_trash_post( $post_id );
	if ( ! $trashed ) {
		return new WP_Error( 'bt_mcp_trash_failed', 'Trash failed.', array( 'status' => 500 ) );
	}
	return array(
		'deleted'         => true,
		'trashed'         => true,
		'id'              => $post_id,
		'title'           => $title,
		'previous_status' => $previous_status,
	);
}

