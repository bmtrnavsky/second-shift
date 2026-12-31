<?php
/**
 * BT-MCP posts write handlers (4 tools): create, update, terms, replace.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/posts/class-{create-post,update-post,add-post-terms,replace-in-post}.php
 * (GPLv2+) as base: REST-registered meta only with dropped keys reported as
 * meta_ignored, tag_names auto-create, title/status/date validation, clear[]
 * PATCH semantics, replace-in-post field/size/regex limits. Royal MCP
 * Server.php (GPLv2+) idiom: saved_fields read-back, extra update fields.
 *
 * Rewritten, not copied: core wp_insert_post/wp_update_post instead of
 * Easy's internal REST round-trip, so publish/private need publish_posts,
 * author and sticky need edit_others_posts, and featured_media needs
 * edit_post on the attachment. Arguments are JSON-decoded and unslashed: no
 * wp_unslash of content, one wp_slash before each core write, so backslashes
 * round-trip exactly (staging must prove it). Clear[] must be used to blank
 * a text field; an empty string keeps the current value.
 *
 * wp_replace_in_post caps the subject at 200 KB and the pattern at 500
 * chars, refuses nested-quantifier regex, and handles a null preg_replace
 * result; meta writes only touch show_in_rest keys and refuse `_`-prefixed
 * keys.
 *
 * wp_replace_in_post now runs the surgical-edit protocol (see
 * class-bt-mcp-precise-edit.php): dry run by default, expected_matches
 * assertion, a single-match requirement before an asserted multi-match
 * replace, a backup stored before the write, a read-back comparison of the
 * stored field, and an automatic rollback when the read-back differs.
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
require_once __DIR__ . '/class-bt-mcp-precise-edit.php';

function bt_mcp_handle_wp_create_post( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_post' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post_type = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : 'post';
	$pto       = get_post_type_object( $post_type );
	if ( ! $pto || empty( $pto->show_in_rest ) ) {
		return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type or not exposed to REST.', array( 'status' => 404 ) );
	}
	if ( ! current_user_can( $pto->cap->create_posts ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot create this post type.', array( 'status' => 403 ) );
	}

	$text              = bt_mcp_content_text( $args );
	$title             = $text['title'];
	$content           = $text['content'];
	$excerpt           = $text['excerpt'];
	$allow_empty_title = $text['allow_empty_title'];

	$require = bt_mcp_content_require_for_create( $title, $content, $excerpt, $allow_empty_title, 'post' );
	if ( is_wp_error( $require ) ) {
		return $require;
	}

	$status = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'draft';
	$check  = bt_mcp_posts_check_status( $status, $pto );
	if ( is_wp_error( $check ) ) {
		return $check;
	}

	$dates = bt_mcp_content_dates( $args, $status );
	if ( is_wp_error( $dates ) ) {
		return $dates;
	}

	$postarr = array_merge(
		array(
			'post_type'    => $post_type,
			'post_title'   => wp_slash( $title ),
			'post_content' => wp_slash( $content ),
			'post_excerpt' => wp_slash( $excerpt ),
			'post_status'  => $status,
		),
		$dates,
		bt_mcp_content_named_fields( $args )
	);

	$discussion = bt_mcp_content_discussion( $args );
	if ( is_wp_error( $discussion ) ) {
		return $discussion;
	}
	$postarr = array_merge( $postarr, $discussion );
	if ( isset( $args['post_parent'] ) ) {
		$parent = bt_mcp_content_parent( $args['post_parent'], $post_type );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$postarr['post_parent'] = $parent;
	}
	if ( isset( $args['author'] ) ) {
		$author = bt_mcp_content_author( $args['author'], $pto );
		if ( is_wp_error( $author ) ) {
			return $author;
		}
		$postarr['post_author'] = $author;
	}

	$sticky = ! empty( $args['sticky'] );
	if ( $sticky ) {
		if ( ! current_user_can( $pto->cap->edit_others_posts ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'You cannot make posts sticky.', array( 'status' => 403 ) );
		}
		if ( ! empty( $postarr['post_password'] ) ) {
			return new WP_Error( 'bt_mcp_sticky_password', 'A password-protected post cannot be sticky.', array( 'status' => 400 ) );
		}
	}

	// A-4: validate featured_media and format BEFORE the insert, so a bad
	// value refuses the whole call and nothing is created.
	$media_ok = bt_mcp_content_check_media( $args );
	if ( is_wp_error( $media_ok ) ) {
		return $media_ok;
	}
	if ( isset( $args['format'] ) ) {
		$format_ok = bt_mcp_posts_check_format( $args['format'] );
		if ( is_wp_error( $format_ok ) ) {
			return $format_ok;
		}
	}

	$post_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}
	if ( ! $post_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Post was not created.', array( 'status' => 500 ) );
	}

	$terms = bt_mcp_posts_apply_terms( $post_id, $post_type, $args );

	if ( $sticky ) {
		stick_post( $post_id );
	}
	if ( isset( $args['format'] ) && '' !== (string) $args['format'] ) {
		$format = sanitize_key( (string) $args['format'] );
		$result = ( 'standard' === $format ) ? set_post_format( $post_id, false ) : set_post_format( $post_id, $format );
		if ( is_wp_error( $result ) ) {
			return bt_mcp_posts_partial_error( $result, $post_id, 'created' );
		}
	}
	if ( isset( $args['featured_media'] ) ) {
		$media_id = absint( $args['featured_media'] );
		if ( $media_id ) {
			set_post_thumbnail( $post_id, $media_id );
		}
	}

	$meta = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $post_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved = get_post( $post_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_create_verify_failed', 'Post created but could not be read back.', array( 'status' => 500, 'post_id' => (int) $post_id, 'partial' => true, 'created' => true ) );
	}

	$out                    = bt_mcp_posts_shape( $saved );
	$out['saved_fields']    = bt_mcp_posts_saved_fields( $post_id );
	$out['meta_saved']      = array_keys( $meta['saved'] );
	$out['meta_ignored']    = $meta['ignored'];
	$out['created_tag_ids'] = $terms['created_tag_ids'];
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	if ( $meta['ignored'] ) {
		$out['notice'] = 'Some meta keys were not persisted (not registered with show_in_rest, protected, or unauthorized).';
	}
	return $out;
}

/**
 * wp_update_post: PATCH-style update of an existing post.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_update_post( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_post' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	$pto = get_post_type_object( $post->post_type );
	if ( ! $pto ) {
		return new WP_Error( 'bt_mcp_unknown_post_type', 'Unknown post type.', array( 'status' => 404 ) );
	}

	$clear = bt_mcp_posts_parse_clear( $args );
	if ( is_wp_error( $clear ) ) {
		return $clear;
	}

	$status = bt_mcp_content_update_status( $args, $pto, 'wp_delete_post' );
	if ( is_wp_error( $status ) ) {
		return $status;
	}

	$dates = bt_mcp_content_dates( $args, $status );
	if ( is_wp_error( $dates ) ) {
		return $dates;
	}

	$postarr = array( 'ID' => $post_id );
	foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $arg_key => $column ) {
		if ( in_array( $arg_key, $clear, true ) ) {
			$postarr[ $column ] = '';
		} elseif ( isset( $args[ $arg_key ] ) && '' !== (string) $args[ $arg_key ] ) {
			$postarr[ $column ] = wp_slash( bt_mcp_strip_nul( (string) $args[ $arg_key ] ) );
		}
	}
	if ( $status ) {
		$postarr['post_status'] = $status;
	}
	$postarr = array_merge( $postarr, $dates, bt_mcp_content_named_fields( $args ) );

	$discussion = bt_mcp_content_discussion( $args );
	if ( is_wp_error( $discussion ) ) {
		return $discussion;
	}
	$postarr = array_merge( $postarr, $discussion );
	if ( isset( $args['post_parent'] ) ) {
		$parent = bt_mcp_content_parent( $args['post_parent'], $post->post_type );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$postarr['post_parent'] = $parent;
	}
	if ( isset( $args['author'] ) ) {
		$author = bt_mcp_content_author( $args['author'], $pto, true );
		if ( is_wp_error( $author ) ) {
			return $author;
		}
		$postarr['post_author'] = $author;
	}

	$empty = bt_mcp_content_resulting_empty(
		isset( $postarr['post_title'] ) ? $postarr['post_title'] : $post->post_title,
		isset( $postarr['post_content'] ) ? $postarr['post_content'] : $post->post_content,
		isset( $postarr['post_excerpt'] ) ? $postarr['post_excerpt'] : $post->post_excerpt
	);
	if ( is_wp_error( $empty ) ) {
		return $empty;
	}

	$sticky = null;
	if ( isset( $args['sticky'] ) ) {
		$sticky = ! empty( $args['sticky'] );
		if ( $sticky ) {
			if ( ! current_user_can( $pto->cap->edit_others_posts ) ) {
				return new WP_Error( 'bt_mcp_forbidden', 'You cannot make posts sticky.', array( 'status' => 403 ) );
			}
			$password = isset( $postarr['post_password'] ) ? (string) $postarr['post_password'] : (string) $post->post_password;
			if ( '' !== $password ) {
				return new WP_Error( 'bt_mcp_sticky_password', 'A password-protected post cannot be sticky.', array( 'status' => 400 ) );
			}
		}
	}

	// A-4: validate featured_media BEFORE the write.
	$media_ok = bt_mcp_content_check_media( $args );
	if ( is_wp_error( $media_ok ) ) {
		return $media_ok;
	}
	if ( isset( $args['format'] ) ) {
		$format_ok = bt_mcp_posts_check_format( $args['format'] );
		if ( is_wp_error( $format_ok ) ) {
			return $format_ok;
		}
	}

	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}
	if ( ! $updated ) {
		return new WP_Error( 'bt_mcp_update_failed', 'Post was not updated.', array( 'status' => 500 ) );
	}
	bt_mcp_content_note_editor( $post_id );

	$terms = bt_mcp_posts_apply_terms( $post_id, $post->post_type, $args );

	if ( null !== $sticky ) {
		if ( $sticky ) {
			stick_post( $post_id );
		} else {
			unstick_post( $post_id );
		}
	}
	if ( isset( $args['format'] ) && '' !== (string) $args['format'] ) {
		$format = sanitize_key( (string) $args['format'] );
		$result = ( 'standard' === $format ) ? set_post_format( $post_id, false ) : set_post_format( $post_id, $format );
		if ( is_wp_error( $result ) ) {
			return bt_mcp_posts_partial_error( $result, $post_id, 'updated' );
		}
	}
	if ( isset( $args['featured_media'] ) ) {
		$media_id = absint( $args['featured_media'] );
		if ( $media_id ) {
			set_post_thumbnail( $post_id, $media_id );
		} else {
			delete_post_thumbnail( $post_id );
		}
	}

	$meta = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $post_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved                  = get_post( $post_id );
	$out                    = bt_mcp_posts_shape( $saved );
	$out['saved_fields']    = bt_mcp_posts_saved_fields( $post_id );
	$out['meta_saved']      = array_keys( $meta['saved'] );
	$out['meta_ignored']    = $meta['ignored'];
	$out['created_tag_ids'] = $terms['created_tag_ids'];
	if ( $terms['ignored_taxonomies'] ) {
		$out['ignored_taxonomies'] = $terms['ignored_taxonomies'];
	}
	if ( $meta['ignored'] ) {
		$out['notice'] = 'Some meta keys were not persisted (not registered with show_in_rest, protected, or unauthorized).';
	}
	return $out;
}

/**
 * wp_get_post: one post with the fields the editor client expects.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_add_post_terms( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_add_post_terms' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	if ( empty( $args['taxonomy'] ) || ! isset( $args['terms'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'taxonomy and terms are required.', array( 'status' => 400 ) );
	}
	$taxonomy = sanitize_key( (string) $args['taxonomy'] );
	$tax      = bt_mcp_posts_assignable_taxonomy( $taxonomy, $post->post_type );
	if ( is_wp_error( $tax ) ) {
		return $tax;
	}

	$by = isset( $args['by'] ) ? sanitize_key( (string) $args['by'] ) : 'auto';
	if ( ! in_array( $by, array( 'auto', 'slug', 'id' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_by', 'by must be auto, slug or id.', array( 'status' => 400 ) );
	}

	$terms_raw  = is_array( $args['terms'] ) ? $args['terms'] : array( $args['terms'] );
	$terms_raw  = array_slice( $terms_raw, 0, BT_MCP_POSTS_MAX_TERMS );
	$terms      = array();
	$input_terms = array();
	$to_create  = array();
	foreach ( $terms_raw as $entry ) {
		if ( 'id' === $by ) {
			if ( is_numeric( $entry ) && absint( $entry ) > 0 ) {
				$terms[]       = absint( $entry );
				$input_terms[] = absint( $entry );
			} else {
				return new WP_Error( 'bt_mcp_bad_term', 'by id: every terms entry must be a positive integer ID.', array( 'status' => 400 ) );
			}
			continue;
		}
		if ( is_int( $entry ) || ( is_string( $entry ) && ctype_digit( $entry ) && 'slug' !== $by ) ) {
			$terms[]       = (int) $entry;
			$input_terms[] = (int) $entry;
			continue;
		}
		$name = is_scalar( $entry ) ? trim( sanitize_text_field( (string) $entry ) ) : '';
		if ( '' === $name ) {
			continue;
		}
		$found = term_exists( sanitize_title( $name ), $taxonomy );
		if ( ! $found ) {
			$found = term_exists( $name, $taxonomy );
		}
		if ( $found ) {
			$terms[]       = is_array( $found ) ? (int) $found['term_id'] : (int) $found;
			$input_terms[] = $name;
			continue;
		}
		$create_cap = is_taxonomy_hierarchical( $taxonomy ) ? $tax->cap->edit_terms : $tax->cap->assign_terms;
		if ( ! current_user_can( $create_cap ) ) {
			return new WP_Error( 'bt_mcp_forbidden_terms', 'Creating a term here needs the ' . $create_cap . ' capability.', array( 'status' => 403 ) );
		}
		$new = wp_insert_term( wp_slash( $name ), $taxonomy );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$terms[]       = (int) $new['term_id'];
		$input_terms[] = $name;
		$to_create[]   = $name;
	}
	if ( empty( $terms ) ) {
		return new WP_Error( 'bt_mcp_empty_terms', 'terms must contain at least one valid ID or slug.', array( 'status' => 400 ) );
	}

	$append = ! isset( $args['append'] ) || ! empty( $args['append'] );
	$before = wp_get_object_terms(
		$post_id,
		$taxonomy,
		array(
			'fields'                 => 'tt_ids',
			'orderby'                => 'none',
			'update_term_meta_cache' => false,
		)
	);
	$result = wp_set_object_terms( $post_id, array_values( array_unique( $terms ) ), $taxonomy, $append );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	// wp_set_object_terms() returns only the tt_ids it processed (just the added
	// ones when appending). Read the post's real final set back from the database.
	$processed = array_values( array_map( 'intval', (array) $result ) );
	$after     = wp_get_object_terms(
		$post_id,
		$taxonomy,
		array(
			'fields'                 => 'tt_ids',
			'orderby'                => 'none',
			'update_term_meta_cache' => false,
		)
	);
	$before  = is_wp_error( $before ) ? array() : array_values( array_map( 'intval', (array) $before ) );
	if ( is_wp_error( $after ) ) {
		return new WP_Error( 'bt_mcp_terms_unverified', 'Terms were assigned but the final set could not be read back.', array( 'status' => 500 ) );
	}
	$tt_ids  = array_values( array_map( 'intval', (array) $after ) );
	$added   = array_diff( $tt_ids, $before );
	$removed = array_diff( $before, $tt_ids );
	// Every requested term must now be on the post (its tt_id is in the processed set or already held).
	$missing = array_diff( $processed, $tt_ids );

	return array(
		'post_id'           => $post_id,
		'taxonomy'          => $taxonomy,
		'terms_input'       => array_values( array_unique( $input_terms ) ),
		'term_taxonomy_ids' => $tt_ids,
		'processed_ids'     => $processed,
		'append'            => $append,
		'changed'           => ! empty( $added ) || ! empty( $removed ),
		'verified'          => empty( $missing ),
		'created_terms'     => $to_create,
	);
}

/**
 * wp_replace_in_post: surgical in-place replacement under the precise-edit
 * protocol (dry run by default, expected-match assertion, backup, read-back,
 * rollback).
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_replace_in_post( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_replace_in_post' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}

	$field = isset( $args['field'] ) ? (string) $args['field'] : 'post_content';
	if ( ! in_array( $field, array( 'post_content', 'post_excerpt', 'post_title' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_field', 'field must be post_content, post_excerpt or post_title.', array( 'status' => 400 ) );
	}
	if ( ! isset( $args['search'] ) || ! array_key_exists( 'replace', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'search and replace are required.', array( 'status' => 400 ) );
	}
	$search  = (string) $args['search'];
	$replace = bt_mcp_strip_nul( (string) $args['replace'] ); // A-6: shared NUL rule.
	if ( '' === $search ) {
		return new WP_Error( 'bt_mcp_empty_search', 'Search string must not be empty.', array( 'status' => 400 ) );
	}
	if ( strlen( $search ) > BT_MCP_POSTS_MAX_PATTERN_CHARS ) {
		return new WP_Error( 'bt_mcp_pattern_too_long', 'Search pattern exceeds ' . BT_MCP_POSTS_MAX_PATTERN_CHARS . ' characters.', array( 'status' => 400 ) );
	}

	$subject    = (string) $post->{$field};
	$before_len = strlen( $subject );
	if ( $before_len > BT_MCP_POSTS_MAX_REPLACE_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'Field exceeds the in-place replace safety cap; use wp_update_post instead.', array( 'status' => 413 ) );
	}

	$max = isset( $args['max_replacements'] ) ? (int) $args['max_replacements'] : -1;
	if ( 0 === $max || $max < -1 ) {
		return new WP_Error( 'bt_mcp_bad_max', 'max_replacements must be -1 (unlimited) or a positive integer.', array( 'status' => 400 ) );
	}

	$regex   = bt_mcp_precise_flag( $args, array( 'regex' ), false );
	$pattern = bt_mcp_precise_pattern( $search, $regex );
	if ( is_wp_error( $pattern ) ) {
		return $pattern;
	}

	$matches  = bt_mcp_precise_count( $subject, $search, $pattern );
	if ( is_wp_error( $matches ) ) {
		return $matches;
	}
	$expected = bt_mcp_precise_expected( $args );
	if ( is_wp_error( $expected ) ) {
		return $expected;
	}
	$assert = bt_mcp_precise_assert( $expected, $matches, $field );
	if ( is_wp_error( $assert ) ) {
		return $assert;
	}
	$unique = bt_mcp_precise_uniqueness( $expected, $matches, $field );
	if ( is_wp_error( $unique ) ) {
		return $unique;
	}

	$dry = bt_mcp_precise_is_dry_run( $args );
	$out = array_merge(
		array(
			'id'               => $post_id,
			'field'            => $field,
			'match_count'      => (int) $matches,
			'expected_matches' => $expected,
		),
		bt_mcp_precise_block( $args, $dry, false )
	);

	if ( 0 === $matches ) {
		return array_merge(
			$out,
			array(
				'replacements_count'    => 0,
				'changed'               => false,
				'content_length_before' => $before_len,
				'content_length_after'  => $before_len,
			)
		);
	}

	$count     = 0;
	$new_value = bt_mcp_precise_replace( $subject, $search, $replace, $pattern, $max, $count );
	if ( is_wp_error( $new_value ) ) {
		return $new_value;
	}
	$after_len = strlen( $new_value );
	if ( $after_len > BT_MCP_POSTS_MAX_CONTENT_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'Resulting field exceeds the ' . BT_MCP_POSTS_MAX_CONTENT_BYTES . '-byte content cap.', array( 'status' => 413 ) );
	}

	$out['replacements_count']    = (int) $count;
	$out['content_length_before'] = $before_len;
	$out['content_length_after']  = $after_len;
	$out['sha256_before']         = hash( 'sha256', $subject );
	$out['sha256_after']          = hash( 'sha256', $new_value );

	if ( $dry ) {
		$out['would_change'] = true;
		return $out;
	}

	$backup = bt_mcp_precise_backup(
		$post_id,
		array( $field => $subject ),
		'replace_in_post',
		sprintf( '%s: %d replacement(s)', $field, (int) $count )
	);
	if ( is_wp_error( $backup ) ) {
		return $backup;
	}
	$token = (string) $backup['token'];

	$updated = wp_update_post( wp_slash( array( 'ID' => $post_id, $field => $new_value ) ), true );
	if ( is_wp_error( $updated ) ) {
		return new WP_Error(
			'bt_mcp_replace_failed',
			'WordPress refused the update: ' . $updated->get_error_message() . ' Backup token: ' . $token . '.',
			array( 'status' => 500 )
		);
	}
	bt_mcp_content_note_editor( $post_id );

	$verified = bt_mcp_precise_verify( $post_id, array( $field => $new_value ) );
	if ( ! $verified['ok'] ) {
		$rollback = bt_mcp_precise_flag( $args, array( 'rollback_on_mismatch' ), true );
		if ( $rollback ) {
			$restored = bt_mcp_precise_restore( $post_id, $token );
			if ( is_wp_error( $restored ) ) {
				return new WP_Error(
					'bt_mcp_write_mismatch',
					'The write did not read back identically (' . implode( ', ', $verified['mismatched'] ) . ') and the rollback failed: ' . $restored->get_error_message(),
					array( 'status' => 500, 'backup_token' => $token )
				);
			}
			return new WP_Error(
				'bt_mcp_write_mismatch',
				'The write did not read back identically (' . implode( ', ', $verified['mismatched'] ) . '); the pre-edit content was restored and nothing changed.',
				array( 'status' => 500, 'backup_token' => $token, 'rolled_back' => true )
			);
		}
		$out['applied']    = true;
		$out['verified']   = false;
		$out['backup_token'] = $token;
		$out['mismatched'] = $verified['mismatched'];
		return $out;
	}

	$out['applied']      = true;
	$out['changed']      = true;
	$out['verified']     = true;
	$out['backup_token'] = $token;
	$out['saved_fields'] = bt_mcp_posts_saved_fields( $post_id );
	return $out;
}

