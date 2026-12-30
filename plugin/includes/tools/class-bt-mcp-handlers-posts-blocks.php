<?php
/**
 * BT-MCP block handlers (2 tools): read and edit Gutenberg block trees.
 *
 * Borrow: easy-mcp-ai includes/tools/blocks/class-get-post-blocks.php and
 * class-update-post-blocks.php (GPLv2+), with the tree engine copied from
 * includes/tools/blocks/trait-block-tree.php into
 * includes/tools/class-bt-mcp-block-tree.php: path counting over addressable
 * blocks, depth-limited tree shaping, set_attributes/replace/insert/remove
 * ops, block-type and attribute-schema validation, innerContent sync.
 *
 * Rewritten, not copied: no REST round-trip (core get_post / wp_update_post
 * with edit_post checks instead), so `post_type` is validated against the
 * post rather than used to pick a REST route; the ops loop is compact and
 * refuses an op list longer than BT_MCP_POSTS_BLOCKS_MAX_OPS; the editor
 * `force` escape hatch is kept but documented per op. Do NOT ported: the
 * Easy `easy_mcp_ai_post_blocks_saved` action (renamed hook would have no
 * listeners).
 *
 * Danger: wp_update_post_blocks serializes the whole tree and overwrites
 * post_content; it validates registered block types and attribute schemas
 * first, and writes nothing when any op fails. It now runs the surgical-edit
 * protocol (class-bt-mcp-precise-edit.php): dry run by default (send
 * dry_run: false to write), an optional expected_block_count assertion, a
 * backup of post_content before the write, a read-back comparison of the
 * stored markup, and an automatic rollback when the read-back differs.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-block-tree.php';
require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';
require_once __DIR__ . '/class-bt-mcp-precise-edit.php';

if ( ! defined( 'BT_MCP_POSTS_BLOCKS_MAX_OPS' ) ) {
	define( 'BT_MCP_POSTS_BLOCKS_MAX_OPS', 50 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_BLOCK_MARKUP_BYTES' ) ) {
	define( 'BT_MCP_POSTS_MAX_BLOCK_MARKUP_BYTES', 500000 );
}
if ( ! defined( 'BT_MCP_POSTS_MAX_CONTENT_BYTES' ) ) {
	define( 'BT_MCP_POSTS_MAX_CONTENT_BYTES', 1048576 );
}

/**
 * Resolve a `pattern_slug` to block markup.
 *
 * @param string $slug Registered pattern name.
 * @return string|WP_Error
 */
function bt_mcp_posts_pattern_markup( $slug ) {
	if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
		return new WP_Error( 'bt_mcp_no_patterns', 'Block patterns are not available on this site.', array( 'status' => 400 ) );
	}
	$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $slug );
	if ( ! is_array( $pattern ) || ! isset( $pattern['content'] ) || ! is_string( $pattern['content'] ) ) {
		return new WP_Error( 'bt_mcp_unknown_pattern', 'Pattern "' . $slug . '" is not registered on this site.', array( 'status' => 400 ) );
	}
	return $pattern['content'];
}

/**
 * Resolve an op's content or pattern_slug into validated blocks.
 *
 * @param array  $op    Operation.
 * @param int    $index Op index.
 * @param object $tree  Block tree helper.
 * @return array|WP_Error
 */
function bt_mcp_posts_op_blocks( $op, $index, $tree ) {
	$has_content = isset( $op['content'] ) && is_string( $op['content'] ) && '' !== trim( $op['content'] );
	$has_pattern = isset( $op['pattern_slug'] ) && is_string( $op['pattern_slug'] ) && '' !== trim( $op['pattern_slug'] );

	if ( $has_content && $has_pattern ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: give content or pattern_slug, not both.', array( 'status' => 400 ) );
	}
	if ( ! $has_content && ! $has_pattern ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: this op requires content (block markup) or pattern_slug.', array( 'status' => 400 ) );
	}

	$markup = $has_content ? $op['content'] : bt_mcp_posts_pattern_markup( trim( $op['pattern_slug'] ) );
	if ( is_wp_error( $markup ) ) {
		return $markup;
	}
	if ( strlen( (string) $markup ) > BT_MCP_POSTS_MAX_BLOCK_MARKUP_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'ops[' . $index . ']: block markup exceeds the size cap.', array( 'status' => 413 ) );
	}

	try {
		return $tree->parse_markup_for_insert( $markup, 'ops[' . $index . ']' );
	} catch ( InvalidArgumentException $e ) {
		return new WP_Error( 'bt_mcp_bad_op', $e->getMessage(), array( 'status' => 400 ) );
	} catch ( RuntimeException $e ) {
		return new WP_Error( 'bt_mcp_block_error', $e->getMessage(), array( 'status' => 500 ) );
	}
}

/**
 * Rebase child paths under a subtree root (upstream rebase_child_paths).
 *
 * @param array  $item   Tree item (by reference).
 * @param string $prefix Parent path.
 * @return void
 */
function bt_mcp_posts_rebase_paths( array &$item, $prefix ) {
	if ( empty( $item['children'] ) || ! is_array( $item['children'] ) ) {
		return;
	}
	foreach ( $item['children'] as $i => &$child ) {
		$child['path'] = $prefix . '.' . $i;
		bt_mcp_posts_rebase_paths( $child, $child['path'] );
	}
	unset( $child );
}

/**
 * wp_get_post_blocks: structured block tree of a post.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_post_blocks( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_post_blocks' );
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
	if ( ! function_exists( 'parse_blocks' ) ) {
		return new WP_Error( 'bt_mcp_no_blocks', 'Block API unavailable.', array( 'status' => 500 ) );
	}

	$depth    = isset( $args['depth'] ) ? max( 1, min( 10, absint( $args['depth'] ) ) ) : 2;
	$tree     = new BT_MCP_Block_Tree();
	$root_raw = parse_blocks( (string) $post->post_content );
	$root     = array(
		'blockName'    => null,
		'attrs'        => array(),
		'innerBlocks'  => $root_raw,
		'innerHTML'    => '',
		'innerContent' => null,
	);
	$count    = count( $tree->addressable_indexes( $root_raw ) );

	if ( isset( $args['path'] ) && '' !== (string) $args['path'] ) {
		try {
			$segments   = $tree->parse_block_path( $args['path'] );
			$path_label = implode( '.', $segments );
			$container  = &$tree->resolve_container( $root, $segments, $path_label );
			$raw        = $tree->raw_index_at( $container['innerBlocks'], end( $segments ), $path_label, count( $segments ) - 1 );
			$parent     = array_slice( $segments, 0, -1 );
			$subtree    = $tree->build_block_tree( array( $container['innerBlocks'][ $raw ] ), $parent, 1, $depth );
			$subtree[0]['path'] = $path_label;
			bt_mcp_posts_rebase_paths( $subtree[0], $path_label );
			$blocks     = $subtree;
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', $e->getMessage(), array( 'status' => 404 ) );
		}
	} else {
		$blocks = $tree->build_block_tree( $root_raw, array(), 1, $depth );
	}

	return array(
		'post_id'     => (int) $post->ID,
		'block_count' => $count,
		'blocks'      => $blocks,
	);
}

/**
 * wp_update_post_blocks: apply block ops and re-serialize the post content.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_post_blocks( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_post_blocks' );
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
	$type_ok = bt_mcp_posts_type_arg_ok( $post, $args );
	if ( is_wp_error( $type_ok ) ) {
		return $type_ok;
	}
	if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
		return new WP_Error( 'bt_mcp_no_blocks', 'Block API unavailable.', array( 'status' => 500 ) );
	}
	if ( empty( $args['ops'] ) || ! is_array( $args['ops'] ) ) {
		return new WP_Error( 'bt_mcp_missing_ops', 'ops (non-empty array of operations) is required.', array( 'status' => 400 ) );
	}

	// NUL bytes are stripped from every op (markup, attrs, keys) by the shared helper (A-6).
	$ops = array_values( bt_mcp_strip_nul( $args['ops'] ) );
	if ( count( $ops ) > BT_MCP_POSTS_BLOCKS_MAX_OPS ) {
		return new WP_Error( 'bt_mcp_too_many_ops', 'ops exceeds the ' . BT_MCP_POSTS_BLOCKS_MAX_OPS . ' operation cap.', array( 'status' => 413 ) );
	}

	$tree = new BT_MCP_Block_Tree();
	$root = array(
		'blockName'    => null,
		'attrs'        => array(),
		'innerBlocks'  => parse_blocks( (string) $post->post_content ),
		'innerHTML'    => '',
		'innerContent' => null,
	);

	$warnings = array();
	$changes  = array();
	foreach ( $ops as $index => $op ) {
		if ( ! is_array( $op ) ) {
			return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . '] must be an object.', array( 'status' => 400 ) );
		}
		try {
			$change = bt_mcp_posts_apply_block_op( $root, $op, (int) $index, $tree, $warnings );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'bt_mcp_bad_op', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'bt_mcp_block_error', $e->getMessage(), array( 'status' => 500 ) );
		}
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$changes[] = $change;
	}

	$content = serialize_blocks( $root['innerBlocks'] );
	if ( strlen( (string) $content ) > BT_MCP_POSTS_MAX_CONTENT_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'Resulting content exceeds the size cap.', array( 'status' => 413 ) );
	}

	$final_blocks = count( $tree->addressable_indexes( $root['innerBlocks'] ) );
	if ( isset( $args['expected_block_count'] ) && '' !== $args['expected_block_count'] ) {
		$expected_blocks = (int) $args['expected_block_count'];
		if ( $expected_blocks !== $final_blocks ) {
			return new WP_Error(
				'bt_mcp_match_mismatch',
				sprintf(
					'expected_block_count was %d but the result has %d block(s). Nothing was written.',
					$expected_blocks,
					$final_blocks
				),
				array(
					'status'   => 409,
					'expected' => $expected_blocks,
					'found'    => $final_blocks,
				)
			);
		}
	}

	$dry    = bt_mcp_precise_is_dry_run( $args );
	$result = array_merge(
		array(
			'post_id'              => $post_id,
			'saved'                => false,
			'ops_applied'          => count( $changes ),
			'block_count'          => $final_blocks,
			'expected_block_count' => isset( $args['expected_block_count'] ) ? (int) $args['expected_block_count'] : null,
			'content_length'       => strlen( (string) $content ),
			'sha256_before'        => hash( 'sha256', (string) $post->post_content ),
			'sha256_after'         => hash( 'sha256', (string) $content ),
			'warnings'             => $warnings,
			'changes'              => $changes,
		),
		bt_mcp_precise_block( $args, $dry, false )
	);
	if ( $dry ) {
		$result['would_change'] = ( (string) $post->post_content !== (string) $content );
		return $result;
	}

	$backup = bt_mcp_precise_backup(
		$post_id,
		array( 'post_content' => (string) $post->post_content ),
		'update_post_blocks',
		sprintf( '%d op(s), %d block(s)', count( $changes ), $final_blocks )
	);
	if ( is_wp_error( $backup ) ) {
		return $backup;
	}
	$token = (string) $backup['token'];

	$updated = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $content ),
		),
		true
	);
	if ( is_wp_error( $updated ) ) {
		return new WP_Error(
			'bt_mcp_block_write_failed',
			'WordPress refused the block write: ' . $updated->get_error_message() . ' Backup token: ' . $token . '.',
			array( 'status' => 500 )
		);
	}
	bt_mcp_content_note_editor( $post_id );

	$verified = bt_mcp_precise_verify( $post_id, array( 'post_content' => (string) $content ) );
	if ( ! $verified['ok'] ) {
		if ( bt_mcp_precise_flag( $args, array( 'rollback_on_mismatch' ), true ) ) {
			$restored = bt_mcp_precise_restore( $post_id, $token );
			if ( is_wp_error( $restored ) ) {
				return new WP_Error(
					'bt_mcp_write_mismatch',
					'The block tree did not read back identically and the rollback failed: ' . $restored->get_error_message(),
					array( 'status' => 500, 'backup_token' => $token )
				);
			}
			return new WP_Error(
				'bt_mcp_write_mismatch',
				'The stored block markup did not read back identically; the pre-edit content was restored and nothing changed.',
				array( 'status' => 500, 'backup_token' => $token, 'rolled_back' => true )
			);
		}
		$result['saved']        = true;
		$result['verified']     = false;
		$result['mismatched']   = $verified['mismatched'];
		$result['backup_token'] = $token;
		return $result;
	}

	$saved                 = get_post( $post_id );
	$result['saved']       = true;
	$result['applied']     = true;
	$result['verified']    = true;
	$result['backup_token'] = $token;
	$result['modified']    = $saved ? $saved->post_modified : '';
	return $result;
}

/**
 * Apply one block operation to the tree, in place.
 *
 * @param array  $root     Root container (by reference).
 * @param array  $op       Operation object.
 * @param int    $index    Op index for messages.
 * @param object $tree     Block tree helper.
 * @param array  $warnings Warnings collected (by reference).
 * @return array|WP_Error
 */
function bt_mcp_posts_apply_block_op( array &$root, array $op, $index, $tree, array &$warnings ) {
	$type = isset( $op['op'] ) && is_string( $op['op'] ) ? $op['op'] : '';
	if ( ! in_array( $type, array( 'set_attributes', 'replace', 'insert', 'remove' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: op must be set_attributes, replace, insert or remove.', array( 'status' => 400 ) );
	}

	$has_path = isset( $op['path'] ) && '' !== (string) $op['path'];

	if ( 'insert' === $type ) {
		$at = isset( $op['at'] ) && '' !== (string) $op['at'] ? (string) $op['at'] : 'after';
		if ( ! in_array( $at, array( 'before', 'after', 'append', 'prepend' ), true ) ) {
			return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: at must be before, after, append or prepend.', array( 'status' => 400 ) );
		}
		$blocks = bt_mcp_posts_op_blocks( $op, $index, $tree );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		if ( 'append' === $at || 'prepend' === $at ) {
			if ( $has_path ) {
				return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: at=' . $at . ' inserts into the root list and takes no path.', array( 'status' => 400 ) );
			}
			$tree->root_insert_end( $root, $blocks, 'prepend' === $at );
			return array(
				'op'       => 'insert',
				'at'       => $at,
				'inserted' => bt_mcp_posts_block_names( $blocks, $tree ),
			);
		}
		if ( ! $has_path ) {
			return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: insert at ' . $at . ' requires a path.', array( 'status' => 400 ) );
		}
		$segments   = $tree->parse_block_path( $op['path'] );
		$path_label = implode( '.', $segments );
		$container  = &$tree->resolve_container( $root, $segments, $path_label );
		$raw        = $tree->raw_index_at( $container['innerBlocks'], end( $segments ), $path_label, count( $segments ) - 1 );
		$anchor     = $tree->block_display_name( $container['innerBlocks'][ $raw ] );
		$tree->container_insert_relative( $container, $raw, $blocks, 'before' === $at );
		return array(
			'op'       => 'insert',
			'at'       => $at,
			'path'     => $path_label,
			'block'    => $anchor,
			'inserted' => bt_mcp_posts_block_names( $blocks, $tree ),
		);
	}

	if ( ! $has_path ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: ' . $type . ' requires a path.', array( 'status' => 400 ) );
	}

	$segments   = $tree->parse_block_path( $op['path'] );
	$path_label = implode( '.', $segments );
	$container  = &$tree->resolve_container( $root, $segments, $path_label );
	$raw        = $tree->raw_index_at( $container['innerBlocks'], end( $segments ), $path_label, count( $segments ) - 1 );
	$name       = $tree->block_display_name( $container['innerBlocks'][ $raw ] );

	if ( 'remove' === $type ) {
		$tree->container_remove( $container, $raw );
		return array(
			'op'    => 'remove',
			'path'  => $path_label,
			'block' => $name,
		);
	}

	if ( 'replace' === $type ) {
		$blocks = bt_mcp_posts_op_blocks( $op, $index, $tree );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		$tree->container_replace( $container, $raw, $blocks );
		return array(
			'op'       => 'replace',
			'path'     => $path_label,
			'block'    => $name,
			'inserted' => bt_mcp_posts_block_names( $blocks, $tree ),
		);
	}

	$target = &$container['innerBlocks'][ $raw ];
	if ( empty( $target['blockName'] ) ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: the block at path "' . $path_label . '" is classic HTML and has no attributes; use replace.', array( 'status' => 400 ) );
	}
	if ( ! $tree->is_block_type_registered( $name ) ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: block type ' . $name . ' is not registered on this server; use replace.', array( 'status' => 400 ) );
	}
	if ( ! isset( $op['attrs'] ) || ! is_array( $op['attrs'] ) || empty( $op['attrs'] ) ) {
		return new WP_Error( 'bt_mcp_bad_op', 'ops[' . $index . ']: set_attributes requires a non-empty attrs object.', array( 'status' => 400 ) );
	}

	$schema     = $tree->block_attribute_schema( $name );
	$has_markup = $tree->block_has_saved_markup( $target );
	$force      = ! empty( $op['force'] );
	if ( ! isset( $target['attrs'] ) || ! is_array( $target['attrs'] ) ) {
		$target['attrs'] = array();
	}

	$set     = array();
	$deleted = array();
	$forced  = array();
	foreach ( $op['attrs'] as $key => $value ) {
		$key = (string) $key;
		if ( ! array_key_exists( $key, $schema ) ) {
			return new WP_Error(
				'bt_mcp_bad_op',
				'ops[' . $index . ']: attribute "' . $key . '" is not declared by ' . $name . '. Declared: ' . ( $schema ? implode( ', ', array_keys( $schema ) ) : 'none' ) . '.',
				array( 'status' => 400 )
			);
		}
		$declaration = is_array( $schema[ $key ] ) ? $schema[ $key ] : array();
		$types       = isset( $declaration['type'] ) ? $declaration['type'] : null;
		if ( null !== $value && null !== $types && ! $tree->attribute_type_matches( $value, $types ) ) {
			return new WP_Error(
				'bt_mcp_bad_op',
				'ops[' . $index . ']: attribute "' . $key . '" of ' . $name . ' expects ' . implode( '|', (array) $types ) . ', got ' . $tree->json_type_label( $value ) . '.',
				array( 'status' => 400 )
			);
		}
		if ( $has_markup && ! in_array( $key, array( 'metadata', 'lock' ), true ) ) {
			if ( ! $force ) {
				return new WP_Error(
					'bt_mcp_bad_op',
					'ops[' . $index . ']: ' . $name . ' at "' . $path_label . '" has editor-generated HTML, so changing "' . $key . '" in the delimiter alone would invalidate the block. Use replace with full markup, or force: true.',
					array( 'status' => 400 )
				);
			}
			$forced[] = $key;
		}
		if ( null === $value ) {
			unset( $target['attrs'][ $key ] );
			$deleted[] = $key;
			continue;
		}
		$target['attrs'][ $key ] = $value;
		$set[]                   = $key;
	}

	if ( $forced ) {
		$warnings[] = 'ops[' . $index . ']: forced ' . implode( ', ', $forced ) . ' on ' . $name . ' at "' . $path_label . '"; the editor will flag this block as invalid until recovered.';
	}

	return array(
		'op'      => 'set_attributes',
		'path'    => $path_label,
		'block'   => $name,
		'set'     => $set,
		'deleted' => $deleted,
		'forced'  => $forced,
	);
}

/**
 * Display names for a list of blocks.
 *
 * @param array  $blocks Blocks.
 * @param object $tree   Block tree helper.
 * @return array
 */
function bt_mcp_posts_block_names( array $blocks, $tree ) {
	$names = array();
	foreach ( $blocks as $block ) {
		$names[] = $tree->block_display_name( $block );
	}
	return $names;
}
