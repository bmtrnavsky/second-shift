<?php
/**
 * BT-MCP block handlers (7 tools): reusable blocks (wp_block) and the block
 * type / pattern registries.
 *
 * Borrow: easy-mcp-ai
 * includes/tools/blocks/class-{create-block,get-block,update-block,
 * delete-block,list-blocks,list-block-types,list-patterns}.php (GPLv2+) as
 * base: title+content required on create, status limited to publish|draft,
 * slug, show_in_rest meta, block_markup content hint, trash-unless-force
 * delete, registry-backed block type and pattern reads.
 *
 * Rewritten, not copied: core wp_insert_post/wp_update_post/wp_trash_post on
 * the wp_block post type instead of a REST round-trip, so edit_post /
 * delete_post object checks apply and meta goes through the same
 * show_in_rest filter as posts. wp_update_block and wp_delete_block run the
 * surgical-edit protocol (class-bt-mcp-precise-edit.php): dry run by default,
 * expected_matches for a patch-style content edit, a backup stored before the
 * write, a read-back comparison, and an automatic rollback on mismatch.
 *
 * Danger: wp_delete_block force=true is irreversible. Without force the block
 * goes to the trash, and `dry_run: false` is required before either happens.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-posts.php';
require_once __DIR__ . '/class-bt-mcp-precise-edit.php';

if ( ! defined( 'BT_MCP_BLOCKS_MAX_PER_PAGE' ) ) {
	define( 'BT_MCP_BLOCKS_MAX_PER_PAGE', 100 );
}
if ( ! defined( 'BT_MCP_BLOCKS_MAX_MARKUP_BYTES' ) ) {
	define( 'BT_MCP_BLOCKS_MAX_MARKUP_BYTES', 500000 );
}
if ( ! defined( 'BT_MCP_BLOCKS_MAX_TYPES' ) ) {
	define( 'BT_MCP_BLOCKS_MAX_TYPES', 500 );
}
if ( ! defined( 'BT_MCP_BLOCKS_MAX_PATTERNS' ) ) {
	define( 'BT_MCP_BLOCKS_MAX_PATTERNS', 200 );
}

/**
 * Resolve a reusable block ID from id or block_id.
 *
 * @param array $args Handler arguments.
 * @return int|WP_Error
 */
function bt_mcp_blocks_id( $args ) {
	foreach ( array( 'id', 'block_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
			return absint( $args[ $key ] );
		}
	}
	return new WP_Error( 'bt_mcp_missing_id', 'Block ID (block_id or id) is required.', array( 'status' => 400 ) );
}

/**
 * Load a wp_block post or return an error.
 *
 * @param array $args Handler arguments.
 * @return WP_Post|WP_Error
 */
function bt_mcp_blocks_get( $args ) {
	$block_id = bt_mcp_blocks_id( $args );
	if ( is_wp_error( $block_id ) ) {
		return $block_id;
	}
	$block = get_post( $block_id );
	if ( ! $block || 'wp_block' !== $block->post_type ) {
		return new WP_Error( 'bt_mcp_not_found', 'Reusable block not found.', array( 'status' => 404 ) );
	}
	return $block;
}

/**
 * Shape a reusable block for tool output.
 *
 * @param WP_Post $block Block post.
 * @return array
 */
function bt_mcp_blocks_shape( $block ) {
	return array(
		'block_id'       => (int) $block->ID,
		'title'          => get_the_title( $block ),
		'slug'           => $block->post_name,
		'status'         => $block->post_status,
		'modified'       => $block->post_modified,
		'content_length' => strlen( (string) $block->post_content ),
		'content_sha256' => hash( 'sha256', (string) $block->post_content ),
		'content_format' => 'block_markup',
	);
}

/**
 * Validate a reusable-block status (publish or draft, as upstream).
 *
 * @param mixed $status Requested status.
 * @return string|WP_Error
 */
function bt_mcp_blocks_status( $status ) {
	$value = sanitize_key( (string) $status );
	if ( ! in_array( $value, array( 'publish', 'draft' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_status', 'status must be publish or draft.', array( 'status' => 400 ) );
	}
	return $value;
}

/**
 * Count the addressable blocks in some markup.
 *
 * @param string $content Block markup.
 * @return int
 */
function bt_mcp_blocks_count( $content ) {
	if ( ! function_exists( 'parse_blocks' ) ) {
		return 0;
	}
	if ( ! class_exists( 'BT_MCP_Block_Tree' ) ) {
		require_once __DIR__ . '/class-bt-mcp-block-tree.php';
	}
	$tree = new BT_MCP_Block_Tree();
	return count( $tree->addressable_indexes( parse_blocks( (string) $content ) ) );
}

/**
 * wp_create_block: create a reusable block.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_block( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_create_block' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( 'edit_posts' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot create reusable blocks.', array( 'status' => 403 ) );
	}

	// NUL bytes are stripped by the shared helper (bt-mcp-text.php, A-6).
	$title   = isset( $args['title'] ) && is_scalar( $args['title'] ) ? trim( bt_mcp_strip_nul( (string) $args['title'] ) ) : '';
	$content = isset( $args['content'] ) && is_scalar( $args['content'] ) ? bt_mcp_strip_nul( (string) $args['content'] ) : '';
	if ( '' === $title || ! array_key_exists( 'content', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'title and content are required.', array( 'status' => 400 ) );
	}
	if ( strlen( $content ) > BT_MCP_BLOCKS_MAX_MARKUP_BYTES ) {
		return new WP_Error( 'bt_mcp_too_large', 'content exceeds the ' . BT_MCP_BLOCKS_MAX_MARKUP_BYTES . '-byte markup cap.', array( 'status' => 413 ) );
	}
	$status = bt_mcp_blocks_status( isset( $args['status'] ) ? $args['status'] : 'publish' );
	if ( is_wp_error( $status ) ) {
		return $status;
	}

	$postarr = array(
		'post_type'    => 'wp_block',
		'post_title'   => wp_slash( $title ),
		'post_content' => wp_slash( $content ),
		'post_status'  => $status,
	);
	if ( isset( $args['slug'] ) && '' !== (string) $args['slug'] ) {
		$postarr['post_name'] = sanitize_title( (string) $args['slug'] );
	}

	$block_id = wp_insert_post( $postarr, true );
	if ( is_wp_error( $block_id ) ) {
		return $block_id;
	}
	if ( ! $block_id ) {
		return new WP_Error( 'bt_mcp_create_failed', 'Reusable block was not created.', array( 'status' => 500 ) );
	}

	$meta = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $block_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved = get_post( $block_id );
	if ( ! $saved ) {
		return new WP_Error( 'bt_mcp_create_verify_failed', 'Block created but could not be read back.', array( 'status' => 500 ) );
	}
	$out                    = bt_mcp_blocks_shape( $saved );
	$out['created']         = true;
	$out['block_count']     = bt_mcp_blocks_count( $saved->post_content );
	$out['link']            = get_permalink( $saved );
	$out['content_hint']    = 'Content should be valid block markup (<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->). Plain HTML renders as a Classic block.';
	$out['saved_fields']    = bt_mcp_posts_saved_fields( $block_id );
	$out['meta_saved']      = array_keys( $meta['saved'] );
	$out['meta_ignored']    = $meta['ignored'];
	return $out;
}

/**
 * wp_get_block: read one reusable block with its markup.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_block( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_block' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$block = bt_mcp_blocks_get( $args );
	if ( is_wp_error( $block ) ) {
		return $block;
	}
	if ( ! current_user_can( 'read_post', $block->ID ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read this block.', array( 'status' => 403 ) );
	}
	$out                = bt_mcp_blocks_shape( $block );
	$out['content']     = $block->post_content;
	$out['block_count'] = bt_mcp_blocks_count( $block->post_content );
	$out['meta']        = bt_mcp_posts_visible_meta( $block->ID );
	return $out;
}

/**
 * wp_update_block: title/status/meta edit or a surgical content edit, under
 * the precise-edit protocol.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_block( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_block' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$block = bt_mcp_blocks_get( $args );
	if ( is_wp_error( $block ) ) {
		return $block;
	}
	$block_id = (int) $block->ID;
	if ( ! current_user_can( 'edit_post', $block_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this block.', array( 'status' => 403 ) );
	}

	$has_patch   = isset( $args['search'] ) || array_key_exists( 'replace', $args );
	$has_content = array_key_exists( 'content', $args );
	if ( $has_patch && $has_content ) {
		return new WP_Error( 'bt_mcp_bad_args', 'Send content or search+replace, not both.', array( 'status' => 400 ) );
	}

	$postarr = array( 'ID' => $block_id );
	$changed = array();

	if ( isset( $args['title'] ) ) {
		$postarr['post_title'] = wp_slash( bt_mcp_strip_nul( (string) $args['title'] ) );
		$changed[]             = 'title';
	}
	if ( isset( $args['status'] ) ) {
		$status = bt_mcp_blocks_status( $args['status'] );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		$postarr['post_status'] = $status;
		$changed[]              = 'status';
	}
	if ( isset( $args['slug'] ) && '' !== (string) $args['slug'] ) {
		$postarr['post_name'] = sanitize_title( (string) $args['slug'] );
		$changed[]            = 'slug';
	}

	$dry      = bt_mcp_precise_is_dry_run( $args );
	$protocol = bt_mcp_precise_block( $args, $dry, false );
	$subject  = (string) $block->post_content;
	$matches  = null;

	if ( $has_content ) {
		$new_content = bt_mcp_strip_nul( (string) $args['content'] );
		if ( strlen( $new_content ) > BT_MCP_BLOCKS_MAX_MARKUP_BYTES ) {
			return new WP_Error( 'bt_mcp_too_large', 'content exceeds the ' . BT_MCP_BLOCKS_MAX_MARKUP_BYTES . '-byte markup cap.', array( 'status' => 413 ) );
		}
		$postarr['post_content'] = wp_slash( $new_content );
		$changed[]               = 'content';
	} elseif ( $has_patch ) {
		if ( ! isset( $args['search'] ) || ! array_key_exists( 'replace', $args ) ) {
			return new WP_Error( 'bt_mcp_missing_args', 'A content patch needs both search and replace.', array( 'status' => 400 ) );
		}
		$search = (string) $args['search'];
		if ( '' === $search ) {
			return new WP_Error( 'bt_mcp_empty_search', 'Search string must not be empty.', array( 'status' => 400 ) );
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
		$assert = bt_mcp_precise_assert( $expected, $matches, 'post_content' );
		if ( is_wp_error( $assert ) ) {
			return $assert;
		}
		$unique = bt_mcp_precise_uniqueness( $expected, $matches, 'post_content' );
		if ( is_wp_error( $unique ) ) {
			return $unique;
		}
		if ( 0 === $matches ) {
			return array_merge(
				bt_mcp_blocks_shape( $block ),
				$protocol,
				array(
					'block_id'    => $block_id,
					'changed'     => false,
					'match_count' => 0,
				)
			);
		}
		$count      = 0;
		$new_content = bt_mcp_precise_replace( $subject, $search, bt_mcp_strip_nul( (string) $args['replace'] ), $pattern, -1, $count );
		if ( is_wp_error( $new_content ) ) {
			return $new_content;
		}
		if ( strlen( $new_content ) > BT_MCP_BLOCKS_MAX_MARKUP_BYTES ) {
			return new WP_Error( 'bt_mcp_too_large', 'Resulting content exceeds the markup cap.', array( 'status' => 413 ) );
		}
		$postarr['post_content'] = wp_slash( $new_content );
		$changed[]               = 'content';
	}

	if ( empty( $changed ) && ! isset( $args['meta'] ) ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'Nothing to update: pass title, content, search+replace, status, slug or meta.', array( 'status' => 400 ) );
	}

	$preview = array_merge(
		bt_mcp_blocks_shape( $block ),
		$protocol,
		array(
			'block_id'          => $block_id,
			'changed_fields'    => $changed,
			'match_count'       => $matches,
			'content_length'    => isset( $postarr['post_content'] ) ? strlen( (string) $postarr['post_content'] ) : strlen( $subject ),
			'sha256_before'     => hash( 'sha256', $subject ),
			'sha256_after'      => isset( $postarr['post_content'] ) ? hash( 'sha256', wp_unslash( (string) $postarr['post_content'] ) ) : hash( 'sha256', $subject ),
		)
	);
	if ( $dry ) {
		$preview['would_change'] = true;
		return $preview;
	}

	$backup_fields = array();
	if ( isset( $postarr['post_content'] ) ) {
		$backup_fields['post_content'] = $subject;
	}
	if ( isset( $postarr['post_title'] ) ) {
		$backup_fields['post_title'] = (string) $block->post_title;
	}
	if ( isset( $postarr['post_status'] ) ) {
		$backup_fields['post_status'] = (string) $block->post_status;
	}
	if ( isset( $postarr['post_name'] ) ) {
		$backup_fields['post_name'] = (string) $block->post_name;
	}
	$backup = bt_mcp_precise_backup( $block_id, $backup_fields, 'update_block', 'fields: ' . implode( ', ', $changed ) );
	if ( is_wp_error( $backup ) ) {
		return $backup;
	}
	$token = (string) $backup['token'];

	$updated = wp_update_post( $postarr, true );
	if ( is_wp_error( $updated ) ) {
		return new WP_Error(
			'bt_mcp_block_write_failed',
			'WordPress refused the block update: ' . $updated->get_error_message() . ' Backup token: ' . $token . '.',
			array( 'status' => 500 )
		);
	}
	bt_mcp_content_note_editor( $block_id );

	$expected = array();
	foreach ( $backup_fields as $field => $previous ) {
		if ( isset( $postarr[ $field ] ) ) {
			$expected[ $field ] = wp_unslash( (string) $postarr[ $field ] );
		}
	}
	$verified = bt_mcp_precise_verify( $block_id, $expected );
	if ( ! $verified['ok'] ) {
		if ( bt_mcp_precise_flag( $args, array( 'rollback_on_mismatch' ), true ) ) {
			$restored = bt_mcp_precise_restore( $block_id, $token );
			if ( is_wp_error( $restored ) ) {
				return new WP_Error(
					'bt_mcp_write_mismatch',
					'The block did not read back identically and the rollback failed: ' . $restored->get_error_message(),
					array( 'status' => 500, 'backup_token' => $token )
				);
			}
			return new WP_Error(
				'bt_mcp_write_mismatch',
				'The block did not read back identically (' . implode( ', ', $verified['mismatched'] ) . '); the pre-edit values were restored and nothing changed.',
				array( 'status' => 500, 'backup_token' => $token, 'rolled_back' => true )
			);
		}
		$preview['applied']      = true;
		$preview['verified']     = false;
		$preview['mismatched']   = $verified['mismatched'];
		$preview['backup_token'] = $token;
		return $preview;
	}

	$meta = isset( $args['meta'] ) ? bt_mcp_posts_apply_meta( $block_id, $args['meta'] ) : array(
		'saved'   => array(),
		'ignored' => array(),
	);

	$saved                 = get_post( $block_id );
	$out                   = bt_mcp_blocks_shape( $saved );
	$out['updated']        = true;
	$out['applied']        = true;
	$out['verified']       = true;
	$out['changed_fields'] = $changed;
	$out['match_count']    = $matches;
	$out['backup_token']   = $token;
	$out['saved_fields']   = bt_mcp_posts_saved_fields( $block_id );
	$out['meta_saved']     = array_keys( $meta['saved'] );
	$out['meta_ignored']   = $meta['ignored'];
	return $out;
}

/**
 * wp_delete_block: trash one reusable block, or delete it with force.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_delete_block( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_delete_block' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$block = bt_mcp_blocks_get( $args );
	if ( is_wp_error( $block ) ) {
		return $block;
	}
	$block_id = (int) $block->ID;
	if ( ! current_user_can( 'delete_post', $block_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot delete this block.', array( 'status' => 403 ) );
	}

	$force = ! empty( $args['force'] );
	if ( ! $force ) {
		// EMPTY_TRASH_DAYS=0 turns wp_trash_post into a permanent delete;
		// refused before the preview so the preview never promises a trash.
		$trashable = bt_mcp_trash_available( 'block', 'wp_delete_block' );
		if ( is_wp_error( $trashable ) ) {
			return $trashable;
		}
	}
	$dry   = bt_mcp_precise_is_dry_run( $args );
	$base  = array_merge(
		bt_mcp_blocks_shape( $block ),
		bt_mcp_precise_block( $args, $dry, false ),
		array(
			'block_id'    => $block_id,
			'title'       => get_the_title( $block ),
			'would_trash' => ! $force,
			'would_delete' => $force,
		)
	);
	if ( $dry ) {
		return $base;
	}

	$backup = bt_mcp_precise_backup(
		$block_id,
		array(
			'post_content' => (string) $block->post_content,
			'post_title'   => (string) $block->post_title,
			'post_status'  => (string) $block->post_status,
			'post_name'    => (string) $block->post_name,
		),
		'delete_block',
		$force ? 'permanent delete' : 'trash'
	);
	if ( is_wp_error( $backup ) ) {
		return $backup;
	}
	$token = (string) $backup['token'];

	if ( $force ) {
		$deleted = wp_delete_post( $block_id, true );
		if ( ! $deleted ) {
			return new WP_Error( 'bt_mcp_delete_failed', 'Permanent delete failed. Backup token: ' . $token . '.', array( 'status' => 500 ) );
		}
		$verified = ( null === get_post( $block_id ) );
	} else {
		$trashed = wp_trash_post( $block_id );
		if ( ! $trashed ) {
			return new WP_Error( 'bt_mcp_trash_failed', 'Trash failed. Backup token: ' . $token . '.', array( 'status' => 500 ) );
		}
		$after    = get_post( $block_id );
		$verified = ( $after && 'trash' === $after->post_status );
	}

	if ( ! $verified ) {
		return new WP_Error(
			'bt_mcp_delete_unverified',
			'The delete could not be verified by reading the block back. Backup token: ' . $token . '.',
			array( 'status' => 500, 'backup_token' => $token )
		);
	}

	return array(
		'deleted'      => true,
		'trashed'      => ! $force,
		'block_id'     => $block_id,
		'title'        => get_the_title( $block ),
		'verified'     => true,
		'backup_token' => $token,
		'applied'      => true,
		'dry_run'      => false,
	);
}

/**
 * wp_list_blocks: paginated list of reusable blocks.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_blocks( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_blocks' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$per_page = isset( $args['per_page'] ) ? max( 1, min( BT_MCP_BLOCKS_MAX_PER_PAGE, absint( $args['per_page'] ) ) ) : 20;
	$page_num = isset( $args['page'] ) ? max( 1, absint( $args['page'] ) ) : 1;
	$query    = array(
		'post_type'      => 'wp_block',
		'posts_per_page' => $per_page,
		'paged'          => $page_num,
		'post_status'    => 'any',
		'perm'           => 'readable',
	);
	$search   = '';
	if ( isset( $args['s'] ) && '' !== (string) $args['s'] ) {
		$search = sanitize_text_field( (string) $args['s'] );
	} elseif ( isset( $args['search'] ) && '' !== (string) $args['search'] ) {
		$search = sanitize_text_field( (string) $args['search'] );
	}
	if ( '' !== $search ) {
		$query['s'] = $search;
	}
	if ( ! empty( $args['status'] ) ) {
		$query['post_status'] = sanitize_key( (string) $args['status'] );
	}

	$result = new WP_Query( $query );
	$items  = array();
	foreach ( $result->posts as $block ) {
		if ( ! current_user_can( 'read_post', $block->ID ) ) {
			continue;
		}
		$items[] = bt_mcp_blocks_shape( $block );
	}

	return array(
		'total'       => (int) $result->found_posts,
		'count'       => count( $items ),
		'total_pages' => (int) $result->max_num_pages,
		'page'        => $page_num,
		'per_page'    => $per_page,
		'blocks'      => $items,
	);
}

/**
 * wp_list_block_types: registered block types, optionally filtered.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_block_types( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_block_types' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
		return new WP_Error( 'bt_mcp_no_blocks', 'The block type registry is not available on this install.', array( 'status' => 500 ) );
	}

	$search = '';
	foreach ( array( 'search', 'q' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
			$search = strtolower( sanitize_text_field( (string) $args[ $key ] ) );
			break;
		}
	}
	$category = isset( $args['category'] ) ? sanitize_key( (string) $args['category'] ) : '';
	$limit    = isset( $args['limit'] ) ? max( 1, min( BT_MCP_BLOCKS_MAX_TYPES, absint( $args['limit'] ) ) ) : BT_MCP_BLOCKS_MAX_TYPES;

	$items = array();
	$total = 0;
	foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
		$cat = isset( $type->category ) ? (string) $type->category : '';
		if ( '' !== $category && $cat !== $category ) {
			continue;
		}
		if ( '' !== $search && false === strpos( strtolower( $name . ' ' . (string) $type->title ), $search ) ) {
			continue;
		}
		++$total;
		if ( count( $items ) >= $limit ) {
			continue;
		}
		$items[] = array(
			'name'        => $name,
			'title'       => isset( $type->title ) ? $type->title : '',
			'category'    => $cat,
			'description' => isset( $type->description ) ? $type->description : '',
			'is_dynamic'  => ! empty( $type->is_dynamic ),
		);
	}

	return array(
		'count'       => count( $items ),
		'total'       => $total,
		'truncated'   => ( $total > count( $items ) ),
		'block_types' => $items,
	);
}

/**
 * wp_list_patterns: registered block patterns, optionally filtered.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_patterns( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_list_patterns' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! class_exists( 'WP_Block_Patterns_Registry' ) ) {
		return new WP_Error( 'bt_mcp_no_patterns', 'Block patterns are not available on this site.', array( 'status' => 500 ) );
	}

	$search = '';
	foreach ( array( 'search', 'q' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
			$search = strtolower( sanitize_text_field( (string) $args[ $key ] ) );
			break;
		}
	}
	$category = isset( $args['category'] ) ? sanitize_key( (string) $args['category'] ) : '';

	$items = array();
	$total = 0;
	foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
		if ( empty( $pattern['name'] ) ) {
			continue;
		}
		$categories = isset( $pattern['categories'] ) && is_array( $pattern['categories'] ) ? $pattern['categories'] : array();
		if ( '' !== $category && ! in_array( $category, $categories, true ) ) {
			continue;
		}
		$title = isset( $pattern['title'] ) ? (string) $pattern['title'] : '';
		if ( '' !== $search && false === strpos( strtolower( $pattern['name'] . ' ' . $title ), $search ) ) {
			continue;
		}
		++$total;
		if ( count( $items ) >= BT_MCP_BLOCKS_MAX_PATTERNS ) {
			continue;
		}
		$items[] = array(
			'name'           => (string) $pattern['name'],
			'title'          => $title,
			'categories'     => array_values( $categories ),
			'content_length' => isset( $pattern['content'] ) ? strlen( (string) $pattern['content'] ) : 0,
			'source'         => isset( $pattern['source'] ) ? (string) $pattern['source'] : '',
		);
	}

	return array(
		'count'     => count( $items ),
		'total'     => $total,
		'truncated' => ( $total > count( $items ) ),
		'patterns'  => $items,
	);
}
