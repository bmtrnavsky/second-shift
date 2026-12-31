<?php
/**
 * WordPress stubs for the B8 handlers (pages, comments, blocks, CPT, REST) and
 * the surgical-edit protocol, run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough core surface to execute the real handler
 * code, plus models of the behaviours these tools depend on — a posts table
 * with insert/update/trash/delete and a knob that simulates a write that does
 * not read back identically, a comments table with the six moderation
 * transitions, an options table for the backup store, a minimal block parser /
 * serializer with a block type registry, a WP_Query subset and an in-process
 * REST router.
 */

define( 'ABSPATH', '/tmp/wp/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'BT_MCP_VERSION', '0.1.0' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_data() {
		return $this->data;
	}
	public function add_data( $data ) {
		$this->data = $data;
	}
}

function apply_filters( $tag, $value ) {
	$args = func_get_args();
	array_shift( $args );
	// Test hook: one filter callback per tag (mirrors b9-stubs.php).
	if ( isset( $GLOBALS['filters'][ $tag ] ) && is_callable( $GLOBALS['filters'][ $tag ] ) ) {
		return call_user_func_array( $GLOBALS['filters'][ $tag ], array_merge( array( $value ), $args ) );
	}
	return $value;
}

function do_action( $tag ) {
	return null;
}

function add_action( $tag, $callback, $priority = 10, $args = 1 ) {
	return true;
}

function add_filter( $tag, $callback, $priority = 10, $args = 1 ) {
	return true;
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function bt_mcp_test_reset() {
	$GLOBALS['options']         = array();
	$GLOBALS['posts']           = array();
	$GLOBALS['comments']        = array();
	$GLOBALS['meta']            = array();
	$GLOBALS['terms']           = array();
	$GLOBALS['gate_calls']      = array();
	$GLOBALS['gate_deny']       = array();
	$GLOBALS['object_caps']     = array();
	$GLOBALS['mangle_fields']   = array();
	$GLOBALS['mangle_once']     = false;
	$GLOBALS['update_fail']     = false;
	$GLOBALS['delete_noop']     = false;
	$GLOBALS['trash_fail']      = false;
	$GLOBALS['next_post_id']    = 100;
	$GLOBALS['next_comment_id'] = 500;
	$GLOBALS['test_terms']      = array();
	$GLOBALS['next_term_id']    = 700;
	$GLOBALS['caps']            = array(
		'read'              => true,
		'edit_posts'        => true,
		'edit_others_posts' => true,
		'edit_pages'        => true,
		'publish_posts'     => true,
		'publish_pages'     => true,
		'delete_post'       => true,
		'read_post'         => true,
		'edit_comment'      => true,
		'moderate_comments' => true,
		'manage_options'    => true,
		'list_users'        => true,
		'upload_files'      => true,
		'edit_post_meta'    => true,
	);
	$GLOBALS['user_id']  = 1;
	$GLOBALS['admin_id'] = 1;
	$GLOBALS['users']    = array(
		1 => array( 'ID' => 1, 'display_name' => 'Brad', 'user_email' => 'brad@example.test' ),
		2 => array( 'ID' => 2, 'display_name' => 'Editor', 'user_email' => 'editor@example.test' ),
	);
	$GLOBALS['registered_meta'] = array(
		'subtitle' => array(
			'type'         => 'string',
			'show_in_rest' => array( 'schema' => array( 'type' => 'string' ) ),
		),
	);
	bt_mcp_test_register_types();
}

function bt_mcp_test_register_types() {
	$caps = static function ( $single, $plural, $base ) {
		return (object) array(
			'edit_post'          => 'edit_' . $single,
			'read_post'          => 'read_' . $single,
			'delete_post'        => 'delete_' . $single,
			'edit_posts'         => 'edit_' . $plural,
			'edit_others_posts'  => 'edit_others_' . $plural,
			'publish_posts'      => 'publish_' . $plural,
			'read_private_posts' => 'read_private_' . $plural,
			'create_posts'       => 'edit_' . $plural,
		);
	};
	$GLOBALS['post_types'] = array(
		'post'      => (object) array(
			'name'           => 'post',
			'show_in_rest'   => true,
			'rest_base'      => 'posts',
			'rest_namespace' => 'wp/v2',
			'cap'            => $caps( 'post', 'posts', 'post' ),
			'supports'       => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'comments', 'custom-fields' ),
			'hierarchical'   => false,
		),
		'page'      => (object) array(
			'name'           => 'page',
			'show_in_rest'   => true,
			'rest_base'      => 'pages',
			'rest_namespace' => 'wp/v2',
			'cap'            => $caps( 'page', 'pages', 'page' ),
			'supports'       => array( 'title', 'editor', 'excerpt', 'author', 'thumbnail', 'custom-fields', 'page-attributes' ),
			'hierarchical'   => true,
		),
		'book'      => (object) array(
			'name'           => 'book',
			'show_in_rest'   => true,
			'rest_base'      => 'books',
			'rest_namespace' => 'wp/v2',
			'cap'            => (object) array(
				'edit_post'          => 'edit_book',
				'read_post'          => 'read_book',
				'delete_post'        => 'delete_book',
				'edit_posts'         => 'edit_books',
				'edit_others_posts'  => 'edit_others_books',
				'publish_posts'      => 'publish_books',
				'read_private_posts' => 'read_private_books',
				'create_posts'       => 'edit_books',
			),
			'supports'       => array( 'title', 'editor', 'excerpt', 'author', 'custom-fields' ),
			'hierarchical'   => false,
		),
		'secret'    => (object) array(
			'name'           => 'secret',
			'show_in_rest'   => false,
			'rest_base'      => 'secrets',
			'rest_namespace' => 'wp/v2',
			'cap'            => $caps( 'secret', 'secrets', 'secret' ),
			'supports'       => array( 'title' ),
			'hierarchical'   => false,
		),
		'acme_item' => (object) array(
			'name'           => 'acme_item',
			'show_in_rest'   => true,
			'rest_base'      => 'acme-items',
			'rest_namespace' => 'acme/v1',
			'cap'            => $caps( 'acme_item', 'acme_items', 'acme_item' ),
			'supports'       => array( 'title' ),
			'hierarchical'   => false,
		),
		'snippet'   => (object) array(
			'name'           => 'snippet',
			'show_in_rest'   => true,
			'rest_base'      => 'snippets',
			'rest_namespace' => 'wp/v2',
			'cap'            => (object) array(
				'edit_post'          => 'edit_snippet',
				'read_post'          => 'read_snippet',
				'delete_post'        => 'delete_snippet',
				'edit_posts'         => 'edit_snippets',
				'edit_others_posts'  => 'edit_others_snippets',
				'publish_posts'      => 'publish_snippets',
				'read_private_posts' => 'read_private_snippets',
				'create_posts'       => 'edit_snippets',
			),
			'supports'       => array( 'title' ),
			'hierarchical'   => false,
		),
		'wp_block'  => (object) array(
			'name'           => 'wp_block',
			'show_in_rest'   => true,
			'rest_base'      => 'blocks',
			'rest_namespace' => 'wp/v2',
			'cap'            => $caps( 'block', 'blocks', 'block' ),
			'supports'       => array( 'title', 'editor', 'custom-fields' ),
			'hierarchical'   => false,
		),
	);
	// Every capability the fixtures use is granted unless a test removes it.
	foreach ( $GLOBALS['post_types'] as $type ) {
		foreach ( (array) $type->cap as $cap ) {
			$GLOBALS['caps'][ $cap ] = true;
		}
	}
}

class BT_MCP_Capabilities {
	public static function check_call( $tool ) {
		$GLOBALS['gate_calls'][] = $tool;
		if ( isset( $GLOBALS['gate_deny'][ $tool ] ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Insufficient capability for this tool.', array( 'status' => 403 ) );
		}
		return true;
	}
	public static function mode() {
		return isset( $GLOBALS['bt_mcp_mode'] ) ? (string) $GLOBALS['bt_mcp_mode'] : 'smart';
	}
}

class BT_MCP_Audit {
	public static function log( $tool, $args, $result, $detail = '' ) {
		$GLOBALS['audit_rows'][] = array( 'tool' => $tool, 'result' => $result );
	}
}

/* ---------------------------------------------------------------- users */

function is_user_logged_in() {
	return ! empty( $GLOBALS['user_id'] );
}
function get_current_user_id() {
	return (int) $GLOBALS['user_id'];
}
function get_userdata( $id ) {
	return isset( $GLOBALS['users'][ (int) $id ] ) ? (object) $GLOBALS['users'][ (int) $id ] : false;
}
function wp_get_current_user() {
	return get_userdata( get_current_user_id() );
}

function current_user_can( $cap, $id = null ) {
	if ( null !== $id ) {
		if ( isset( $GLOBALS['object_caps'][ $cap ] ) && array_key_exists( (int) $id, $GLOBALS['object_caps'][ $cap ] ) ) {
			return (bool) $GLOBALS['object_caps'][ $cap ][ (int) $id ];
		}
		if ( isset( $GLOBALS['object_caps'][ $cap ]['*'] ) ) {
			return (bool) $GLOBALS['object_caps'][ $cap ]['*'];
		}
	}
	if ( isset( $GLOBALS['caps'][ $cap ] ) ) {
		return (bool) $GLOBALS['caps'][ $cap ];
	}
	return false;
}

/* -------------------------------------------------------------- options */

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['options'][ $name ] );
	return true;
}
function current_time( $type = 'mysql' ) {
	return gmdate( 'Y-m-d H:i:s' );
}

/* ---------------------------------------------------------------- posts */

function get_post_type_object( $type ) {
	return isset( $GLOBALS['post_types'][ $type ] ) ? $GLOBALS['post_types'][ $type ] : null;
}
function get_post_types( $args = array(), $output = 'names' ) {
	$out = array();
	foreach ( $GLOBALS['post_types'] as $name => $type ) {
		if ( isset( $args['show_in_rest'] ) && (bool) $type->show_in_rest !== (bool) $args['show_in_rest'] ) {
			continue;
		}
		$out[ $name ] = ( 'objects' === $output ) ? $type : $name;
	}
	return $out;
}
function post_type_supports( $type, $feature ) {
	$pto = get_post_type_object( $type );
	return $pto && in_array( $feature, (array) $pto->supports, true );
}
function get_post_stati( $args = array(), $output = 'names' ) {
	$statuses = array(
		'publish' => (object) array( 'name' => 'publish', 'internal' => false ),
		'draft'   => (object) array( 'name' => 'draft', 'internal' => false ),
		'pending' => (object) array( 'name' => 'pending', 'internal' => false ),
		'private' => (object) array( 'name' => 'private', 'internal' => false ),
		'future'  => (object) array( 'name' => 'future', 'internal' => false ),
		'trash'   => (object) array( 'name' => 'trash', 'internal' => true ),
	);
	if ( ! empty( $args['internal'] ) ) {
		$statuses = array_filter( $statuses, static function ( $s ) {
			return $s->internal;
		} );
	} elseif ( isset( $args['internal'] ) && false === $args['internal'] ) {
		$statuses = array_filter( $statuses, static function ( $s ) {
			return ! $s->internal;
		} );
	}
	if ( 'objects' === $output ) {
		return $statuses;
	}
	return array_keys( $statuses );
}

function get_post( $id ) {
	$id = (int) ( is_object( $id ) ? $id->ID : $id );
	return isset( $GLOBALS['posts'][ $id ] ) ? (object) $GLOBALS['posts'][ $id ] : null;
}
function get_post_type( $id ) {
	$post = get_post( $id );
	return $post ? $post->post_type : false;
}
function get_post_status( $id ) {
	$post = get_post( $id );
	return $post ? $post->post_status : false;
}
function get_the_title( $post ) {
	$post = is_object( $post ) ? $post : get_post( $post );
	return $post ? $post->post_title : '';
}
function get_permalink( $post ) {
	$post = is_object( $post ) ? $post : get_post( $post );
	return $post ? 'https://example.test/?p=' . (int) $post->ID : '';
}
function get_page_template_slug( $post ) {
	$post = is_object( $post ) ? $post : get_post( $post );
	return $post && ! empty( $post->page_template ) ? $post->page_template : '';
}

function bt_mcp_test_post_row( $arr ) {
	$now = gmdate( 'Y-m-d H:i:s' );
	return array_merge(
		array(
			'ID'             => 0,
			'post_type'      => 'post',
			'post_title'     => '',
			'post_content'   => '',
			'post_excerpt'   => '',
			'post_status'    => 'draft',
			'post_name'      => '',
			'post_parent'    => 0,
			'menu_order'     => 0,
			'post_author'    => 1,
			'post_date'      => $now,
			'post_modified'  => $now,
			'comment_status' => 'open',
			'ping_status'    => 'open',
			'post_password'  => '',
			'page_template'  => '',
			'post_mime_type' => '',
		),
		$arr
	);
}

function wp_insert_post( $arr, $wp_error = false ) {
	if ( ! empty( $GLOBALS['insert_fail'] ) ) {
		return $wp_error ? new WP_Error( 'db_insert_error', 'Could not insert post.' ) : 0;
	}
	$id   = ++$GLOBALS['next_post_id'];
	$row  = bt_mcp_test_post_row( $arr );
	$row['ID'] = $id;
	if ( isset( $row['post_name'] ) && '' === $row['post_name'] && '' !== $row['post_title'] ) {
		$row['post_name'] = sanitize_title( $row['post_title'] );
	}
	$GLOBALS['posts'][ $id ] = $row;
	return $id;
}

function wp_update_post( $arr, $wp_error = false ) {
	if ( empty( $arr['ID'] ) || ! isset( $GLOBALS['posts'][ (int) $arr['ID'] ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
	}
	if ( ! empty( $GLOBALS['update_fail'] ) ) {
		return $wp_error ? new WP_Error( 'db_update_error', 'Could not update post.' ) : 0;
	}
	$id = (int) $arr['ID'];
	foreach ( $arr as $key => $value ) {
		if ( 'ID' === $key ) {
			continue;
		}
		$GLOBALS['posts'][ $id ][ $key ] = is_string( $value ) ? wp_unslash( $value ) : $value;
	}
	if ( ! empty( $GLOBALS['mangle_once'] ) ) {
		foreach ( (array) $GLOBALS['mangle_fields'] as $field ) {
			if ( isset( $GLOBALS['posts'][ $id ][ $field ] ) && is_string( $GLOBALS['posts'][ $id ][ $field ] ) ) {
				// Simulates a save filter that silently rewrites the stored value.
				$GLOBALS['posts'][ $id ][ $field ] = substr( $GLOBALS['posts'][ $id ][ $field ], 0, -1 ) . 'X';
			}
		}
		$GLOBALS['mangle_once'] = false;
	}
	$GLOBALS['posts'][ $id ]['post_modified'] = gmdate( 'Y-m-d H:i:s' );
	return $id;
}

function wp_trash_post( $id ) {
	if ( ! empty( $GLOBALS['trash_fail'] ) || ! isset( $GLOBALS['posts'][ (int) $id ] ) ) {
		return false;
	}
	// Core: with EMPTY_TRASH_DAYS 0, trashing is a permanent delete.
	if ( defined( 'EMPTY_TRASH_DAYS' ) && ! EMPTY_TRASH_DAYS ) {
		unset( $GLOBALS['posts'][ (int) $id ] );
		return array( 'ID' => (int) $id );
	}
	$GLOBALS['posts'][ (int) $id ]['post_status'] = 'trash';
	return array( 'ID' => (int) $id );
}

function wp_delete_post( $id, $force = false ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return false;
	}
	if ( ! $force ) {
		return wp_trash_post( $id );
	}
	if ( ! empty( $GLOBALS['delete_noop'] ) ) {
		return false;
	}
	unset( $GLOBALS['posts'][ $id ] );
	return array( 'ID' => $id );
}

function get_children( $args = array() ) {
	$parent = isset( $args['post_parent'] ) ? (int) $args['post_parent'] : 0;
	$type   = isset( $args['post_type'] ) ? $args['post_type'] : 'post';
	$out    = array();
	foreach ( $GLOBALS['posts'] as $post ) {
		if ( (int) $post['post_parent'] === $parent && $post['post_type'] === $type ) {
			$out[] = (int) $post['ID'];
		}
	}
	return $out;
}

function get_post_thumbnail_id( $id ) {
	$values = get_post_meta( $id, '_thumbnail_id', true );
	return $values ? (int) $values : 0;
}
function set_post_thumbnail( $id, $media_id ) {
	update_post_meta( $id, '_thumbnail_id', (int) $media_id );
	return true;
}
function delete_post_thumbnail( $id ) {
	delete_post_meta( $id, '_thumbnail_id' );
	return true;
}
function get_post_mime_type( $id ) {
	$post = get_post( $id );
	return $post ? $post->post_mime_type : false;
}

/* ----------------------------------------------------------------- meta */

function update_post_meta( $id, $key, $value ) {
	$GLOBALS['meta'][ (int) $id ][ $key ] = array( $value );
	return true;
}
function add_post_meta( $id, $key, $value, $unique = false ) {
	$GLOBALS['meta'][ (int) $id ][ $key ][] = $value;
	return true;
}
function get_post_meta( $id, $key = '', $single = false ) {
	if ( '' === $key ) {
		return isset( $GLOBALS['meta'][ (int) $id ] ) ? $GLOBALS['meta'][ (int) $id ] : array();
	}
	$values = isset( $GLOBALS['meta'][ (int) $id ][ $key ] ) ? $GLOBALS['meta'][ (int) $id ][ $key ] : array();
	if ( $single ) {
		return $values ? $values[0] : '';
	}
	return $values;
}
function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['meta'][ (int) $id ][ $key ] );
	return true;
}
function get_registered_meta_keys( $type = 'post', $subtype = '' ) {
	if ( '' === $subtype ) {
		return $GLOBALS['registered_meta'];
	}
	return $GLOBALS['registered_meta'];
}
function is_protected_meta( $key, $type = '' ) {
	return 0 === strpos( (string) $key, '_' );
}
function maybe_unserialize( $value ) {
	return $value;
}

/* ------------------------------------------------------------- taxonomy */

function get_taxonomy( $taxonomy ) {
	$map = array(
		'category' => (object) array(
			'name'         => 'category',
			'public'       => true,
			'show_in_rest' => true,
			'hierarchical' => true,
			'cap'          => (object) array( 'assign_terms' => 'edit_posts', 'edit_terms' => 'manage_categories', 'delete_terms' => 'manage_categories', 'manage_terms' => 'manage_categories' ),
			'object_type'  => array( 'post' ),
		),
		'post_tag' => (object) array(
			'name'         => 'post_tag',
			'public'       => true,
			'show_in_rest' => true,
			'hierarchical' => false,
			'cap'          => (object) array( 'assign_terms' => 'edit_posts', 'edit_terms' => 'manage_categories', 'delete_terms' => 'manage_categories', 'manage_terms' => 'manage_categories' ),
			'object_type'  => array( 'post' ),
		),
	);
	return isset( $map[ $taxonomy ] ) ? $map[ $taxonomy ] : null;
}
function is_object_in_taxonomy( $type, $taxonomy ) {
	$tax = get_taxonomy( $taxonomy );
	return $tax && in_array( $type, $tax->object_type, true );
}
function is_taxonomy_hierarchical( $taxonomy ) {
	$tax = get_taxonomy( $taxonomy );
	return $tax ? (bool) $tax->hierarchical : false;
}
function term_exists( $term, $taxonomy = '' ) {
	return 0;
}
function wp_set_post_categories( $id, $ids ) {
	$GLOBALS['terms'][ (int) $id ]['category'] = array_map( 'absint', (array) $ids );
	return true;
}
function wp_set_post_terms( $id, $terms, $taxonomy, $append = false ) {
	$GLOBALS['terms'][ (int) $id ][ $taxonomy ] = (array) $terms;
	return true;
}
function wp_set_object_terms( $id, $terms, $taxonomy, $append = false ) {
	return wp_set_post_terms( $id, $terms, $taxonomy, $append );
}

/* --------------------------------------- taxonomy terms (equivalence) */

function taxonomy_exists( $taxonomy ) {
	return null !== get_taxonomy( (string) $taxonomy );
}

function bt_mcp_test_term_row( $fields = array() ) {
	return array_merge(
		array(
			'term_id'          => 0,
			'name'             => 'Untitled',
			'slug'             => 'untitled',
			'taxonomy'         => 'category',
			'description'      => '',
			'parent'           => 0,
			'count'            => 0,
			'term_group'       => 0,
			'term_taxonomy_id' => 0,
		),
		$fields
	);
}

function bt_mcp_test_term_object( $row ) {
	$term                   = new stdClass();
	$term->term_id          = (int) $row['term_id'];
	$term->name             = (string) $row['name'];
	$term->slug             = (string) $row['slug'];
	$term->taxonomy         = (string) $row['taxonomy'];
	$term->description      = (string) $row['description'];
	$term->parent           = (int) $row['parent'];
	$term->count            = (int) $row['count'];
	$term->term_group       = (int) $row['term_group'];
	$term->term_taxonomy_id = (int) $row['term_taxonomy_id'];
	return $term;
}

function get_term( $term, $taxonomy = '' ) {
	$id = (int) ( is_object( $term ) ? $term->term_id : $term );
	if ( ! isset( $GLOBALS['test_terms'][ $id ] ) ) {
		return null;
	}
	$row = $GLOBALS['test_terms'][ $id ];
	if ( '' !== (string) $taxonomy && $row['taxonomy'] !== (string) $taxonomy ) {
		return null;
	}
	return bt_mcp_test_term_object( $row );
}

function get_term_by( $field, $value, $taxonomy = '' ) {
	foreach ( (array) $GLOBALS['test_terms'] as $row ) {
		if ( '' !== (string) $taxonomy && $row['taxonomy'] !== (string) $taxonomy ) {
			continue;
		}
		if ( 'slug' === $field && $row['slug'] === (string) $value ) {
			return bt_mcp_test_term_object( $row );
		}
		if ( 'name' === $field && $row['name'] === (string) $value ) {
			return bt_mcp_test_term_object( $row );
		}
		if ( 'id' === $field && (int) $row['term_id'] === (int) $value ) {
			return bt_mcp_test_term_object( $row );
		}
	}
	return false;
}

function get_term_children( $term_id, $taxonomy ) {
	$out   = array();
	$queue = array( (int) $term_id );
	while ( $queue ) {
		$parent = array_shift( $queue );
		foreach ( (array) $GLOBALS['test_terms'] as $row ) {
			if ( $row['taxonomy'] === (string) $taxonomy && (int) $row['parent'] === $parent ) {
				$out[]   = (int) $row['term_id'];
				$queue[] = (int) $row['term_id'];
			}
		}
	}
	return $out;
}

function get_term_link( $term ) {
	$id = (int) ( is_object( $term ) ? $term->term_id : $term );
	if ( ! isset( $GLOBALS['test_terms'][ $id ] ) ) {
		return new WP_Error( 'invalid_term', 'Empty Term.' );
	}
	return 'https://example.test/?term=' . $id;
}

function get_terms( $query = array() ) {
	$rows = array_values( (array) $GLOBALS['test_terms'] );
	if ( isset( $query['taxonomy'] ) && '' !== (string) $query['taxonomy'] ) {
		$taxes = (array) $query['taxonomy'];
		$rows  = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $taxes ) {
					return in_array( $row['taxonomy'], $taxes, true );
				}
			)
		);
	}
	if ( ! empty( $query['include'] ) ) {
		$ids  = array_map( 'intval', (array) $query['include'] );
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $ids ) {
					return in_array( (int) $row['term_id'], $ids, true );
				}
			)
		);
	}
	foreach ( array( 'exclude', 'exclude_tree' ) as $key ) {
		if ( ! empty( $query[ $key ] ) ) {
			$ids  = array_map( 'intval', (array) $query[ $key ] );
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $ids ) {
						return ! in_array( (int) $row['term_id'], $ids, true );
					}
				)
			);
		}
	}
	if ( isset( $query['parent'] ) ) {
		$parent = (int) $query['parent'];
		$rows  = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $parent ) {
					return (int) $row['parent'] === $parent;
				}
			)
		);
	}
	if ( ! empty( $query['child_of'] ) ) {
		$root = (int) $query['child_of'];
		$ids  = array( $root );
		$walk = array( $root );
		while ( $walk ) {
			$next = array();
			foreach ( $rows as $row ) {
				if ( in_array( (int) $row['parent'], $walk, true ) ) {
					$ids[]  = (int) $row['term_id'];
					$next[] = (int) $row['term_id'];
				}
			}
			$walk = $next;
		}
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $ids ) {
					return in_array( (int) $row['term_id'], $ids, true );
				}
			)
		);
	}
	if ( ! empty( $query['slug'] ) ) {
		$slugs = (array) $query['slug'];
		$rows  = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $slugs ) {
					return in_array( $row['slug'], $slugs, true );
				}
			)
		);
	}
	if ( ! empty( $query['name'] ) ) {
		$names = (array) $query['name'];
		$rows  = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $names ) {
					return in_array( $row['name'], $names, true );
				}
			)
		);
	}
	foreach ( array( 'search', 'name__like', 'description__like' ) as $key ) {
		if ( isset( $query[ $key ] ) && '' !== trim( (string) $query[ $key ] ) ) {
			$needle = strtolower( trim( (string) $query[ $key ] ) );
			$field  = 'description__like' === $key ? 'description' : 'name';
			$rows   = array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $needle, $field, $key ) {
						$hay = strtolower( (string) $row[ $field ] );
						if ( 'search' === $key ) {
							$hay .= ' ' . strtolower( (string) $row['slug'] ) . ' ' . strtolower( (string) $row['description'] );
						}
						return false !== strpos( $hay, $needle );
					}
				)
			);
		}
	}
	if ( ! empty( $query['hide_empty'] ) ) {
		$rows = array_values(
			array_filter(
				$rows,
				static function ( $row ) {
					return (int) $row['count'] > 0;
				}
			)
		);
	}
	$orderby = isset( $query['orderby'] ) ? (string) $query['orderby'] : 'name';
	$order   = ( isset( $query['order'] ) && 'desc' === strtolower( (string) $query['order'] ) ) ? -1 : 1;
	usort(
		$rows,
		static function ( $a, $b ) use ( $orderby ) {
			switch ( $orderby ) {
				case 'id':
				case 'term_id':
				case 'term_taxonomy_id':
				case 'term_group':
				case 'count':
				case 'parent':
					return (int) $a[ $orderby ] - (int) $b[ $orderby ];
				case 'slug':
				case 'description':
					return strcmp( (string) $a[ $orderby ], (string) $b[ $orderby ] );
				case 'none':
					return 0;
				case 'name':
				default:
					return strcmp( (string) $a['name'], (string) $b['name'] );
			}
		}
	);
	if ( -1 === $order ) {
		$rows = array_reverse( $rows );
	}
	$offset = isset( $query['offset'] ) ? max( 0, (int) $query['offset'] ) : 0;
	$number = isset( $query['number'] ) ? (int) $query['number'] : 0;
	if ( $number > 0 || $offset > 0 ) {
		$rows = array_slice( $rows, $offset, $number > 0 ? $number : null );
	}
	$objects = array_map( 'bt_mcp_test_term_object', $rows );
	if ( isset( $query['fields'] ) && 'ids' === $query['fields'] ) {
		return array_map(
			static function ( $term ) {
				return $term->term_id;
			},
			$objects
		);
	}
	return $objects;
}

function wp_insert_term( $name, $taxonomy, $args = array() ) {
	$name = trim( wp_unslash( (string) $name ) );
	if ( '' === $name ) {
		return new WP_Error( 'empty_term_name', 'A name is required for this term.' );
	}
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' );
	}
	$id  = ++$GLOBALS['next_term_id'];
	$row = bt_mcp_test_term_row(
		array(
			'term_id'          => $id,
			'name'             => $name,
			'slug'             => isset( $args['slug'] ) ? sanitize_title( wp_unslash( (string) $args['slug'] ) ) : sanitize_title( $name ),
			'taxonomy'         => (string) $taxonomy,
			'description'      => isset( $args['description'] ) ? (string) $args['description'] : '',
			'parent'           => isset( $args['parent'] ) ? (int) $args['parent'] : 0,
			'term_taxonomy_id' => 1000 + $id,
		)
	);
	$GLOBALS['test_terms'][ $id ] = $row;
	return array( 'term_id' => $id, 'term_taxonomy_id' => $row['term_taxonomy_id'] );
}

function wp_update_term( $term_id, $taxonomy, $args = array() ) {
	$term_id = (int) $term_id;
	if ( ! isset( $GLOBALS['test_terms'][ $term_id ] ) ) {
		return new WP_Error( 'invalid_term', 'Empty Term.' );
	}
	foreach ( array( 'name', 'slug', 'description', 'parent' ) as $field ) {
		if ( array_key_exists( $field, $args ) ) {
			$GLOBALS['test_terms'][ $term_id ][ $field ] = 'parent' === $field ? (int) $args[ $field ] : wp_unslash( (string) $args[ $field ] );
		}
	}
	return array( 'term_id' => $term_id, 'term_taxonomy_id' => $GLOBALS['test_terms'][ $term_id ]['term_taxonomy_id'] );
}

function wp_delete_term( $term_id, $taxonomy, $args = array() ) {
	$term_id = (int) $term_id;
	if ( ! isset( $GLOBALS['test_terms'][ $term_id ] ) ) {
		return false;
	}
	if ( $GLOBALS['test_terms'][ $term_id ]['taxonomy'] !== (string) $taxonomy ) {
		return false;
	}
	unset( $GLOBALS['test_terms'][ $term_id ] );
	return true;
}

function rest_sanitize_boolean( $value ) {
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_string( $value ) && in_array( strtolower( $value ), array( 'false', '0', 'no', 'n', 'off', '' ), true ) ) {
		return false;
	}
	return (bool) $value;
}

function wp_specialchars_decode( $string, $quote_style = ENT_QUOTES ) {
	return htmlspecialchars_decode( (string) $string, $quote_style );
}

if ( ! function_exists( 'mb_strlen' ) ) {
	function mb_strlen( $string, $encoding = null ) {
		return strlen( (string) $string );
	}
}

/* -------------------------------------------------------------- helpers */

function absint( $value ) {
	return abs( (int) $value );
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}
function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function sanitize_email( $value ) {
	return filter_var( (string) $value, FILTER_SANITIZE_EMAIL );
}
function sanitize_title( $value ) {
	$value = strtolower( trim( (string) $value ) );
	return preg_replace( '/[^a-z0-9]+/', '-', $value );
}
function esc_url_raw( $value ) {
	return trim( (string) $value );
}
function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES );
}
function esc_attr( $value ) {
	return esc_html( $value );
}
function wp_kses_post( $html ) {
	$html = (string) $html;
	$html = preg_replace( '#<script\b[^>]*>.*?</script\s*>#is', '', $html );
	$html = preg_replace( '#<style\b[^>]*>.*?</style\s*>#is', '', $html );
	return preg_replace_callback(
		'#<([a-z][a-z0-9]*)\b([^>]*)>#i',
		function ( $m ) {
			$attrs = preg_replace( '#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $m[2] );
			$attrs = preg_replace( '#\s+(href|src)\s*=\s*([\'"]?)\s*javascript:[^>]*#i', ' $1=$2#', $attrs );
			return '<' . $m[1] . $attrs . '>';
		},
		$html
	);
}
function wp_slash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_slash', $value );
	}
	return is_string( $value ) ? addslashes( $value ) : $value;
}
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}
function is_sticky( $id ) {
	return false;
}
function get_post_format( $id ) {
	return false;
}
function set_post_format( $id, $format ) {
	return true;
}
function stick_post( $id ) {
	return true;
}
function unstick_post( $id ) {
	return true;
}
function get_page_by_path( $slug ) {
	return null;
}

/* ------------------------------------------------------------- comments */

function get_comment( $id ) {
	$id = (int) ( is_object( $id ) ? $id->comment_ID : $id );
	return isset( $GLOBALS['comments'][ $id ] ) ? (object) $GLOBALS['comments'][ $id ] : null;
}

function get_comments( $args = array() ) {
	$rows = array_values( $GLOBALS['comments'] );
	if ( isset( $args['post_id'] ) ) {
		$rows = array_filter( $rows, static function ( $c ) use ( $args ) {
			return (int) $c['comment_post_ID'] === (int) $args['post_id'];
		} );
	}
	if ( isset( $args['author__in'] ) ) {
		$rows = array_filter( $rows, static function ( $c ) use ( $args ) {
			return in_array( (int) $c['user_id'], array_map( 'intval', (array) $args['author__in'] ), true );
		} );
	}
	if ( isset( $args['status'] ) && 'all' !== $args['status'] && 'any' !== $args['status'] ) {
		$want = (string) $args['status'];
		$want = ( 'approve' === $want ) ? '1' : ( ( 'hold' === $want ) ? '0' : $want );
		$rows = array_filter( $rows, static function ( $c ) use ( $want ) {
			return (string) $c['comment_approved'] === $want;
		} );
	}
	if ( isset( $args['type'] ) && 'all' !== $args['type'] ) {
		$rows = array_filter( $rows, static function ( $c ) use ( $args ) {
			return (string) $c['comment_type'] === (string) $args['type'];
		} );
	}
	if ( ! empty( $args['search'] ) ) {
		$needle = (string) $args['search'];
		$rows   = array_filter( $rows, static function ( $c ) use ( $needle ) {
			return false !== strpos( (string) $c['comment_content'], $needle );
		} );
	}
	usort( $rows, static function ( $a, $b ) {
		return (int) $b['comment_ID'] <=> (int) $a['comment_ID'];
	} );
	if ( ! empty( $args['count'] ) ) {
		return count( $rows );
	}
	$number = isset( $args['number'] ) ? (int) $args['number'] : 0;
	$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
	if ( $number > 0 ) {
		$rows = array_slice( $rows, $offset, $number );
	}
	return array_map( static function ( $c ) {
		return (object) $c;
	}, $rows );
}

function bt_mcp_test_comment_row( $data ) {
	return array_merge(
		array(
			'comment_ID'           => 0,
			'comment_post_ID'      => 0,
			'comment_author'       => '',
			'comment_author_email' => '',
			'comment_author_url'   => '',
			'comment_author_IP'    => '203.0.113.9',
			'comment_agent'        => 'Mozilla/5.0',
			'comment_content'      => '',
			'comment_approved'     => '0',
			'comment_type'         => 'comment',
			'comment_date'         => gmdate( 'Y-m-d H:i:s' ),
			'comment_date_gmt'     => gmdate( 'Y-m-d H:i:s' ),
			'comment_parent'       => 0,
			'user_id'              => 0,
			'comment_karma'        => 0,
		),
		$data
	);
}

function wp_insert_comment( $data ) {
	$id  = ++$GLOBALS['next_comment_id'];
	foreach ( $data as $key => $value ) {
		if ( is_string( $value ) ) {
			$data[ $key ] = wp_unslash( $value );
		}
	}
	$row = bt_mcp_test_comment_row( $data );
	$row['comment_ID'] = $id;
	$GLOBALS['comments'][ $id ] = $row;
	return $id;
}

function wp_update_comment( $arr, $wp_error = false ) {
	$id = isset( $arr['comment_ID'] ) ? (int) $arr['comment_ID'] : 0;
	if ( ! $id || ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_comment', 'Invalid comment ID.' ) : false;
	}
	if ( ! empty( $GLOBALS['update_fail'] ) ) {
		return $wp_error ? new WP_Error( 'db_update_error', 'Could not update comment.' ) : false;
	}
	foreach ( $arr as $key => $value ) {
		if ( 'comment_ID' === $key ) {
			continue;
		}
		$GLOBALS['comments'][ $id ][ $key ] = is_string( $value ) ? wp_unslash( $value ) : $value;
	}
	return true;
}

function wp_delete_comment( $id, $force = false ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	// Core: trash only when EMPTY_TRASH_DAYS and the comment is not already
	// in trash or spam; otherwise a permanent delete even without force.
	$days = defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
	if ( ! $force && $days && ! in_array( (string) $GLOBALS['comments'][ $id ]['comment_approved'], array( 'trash', 'spam' ), true ) ) {
		$GLOBALS['comments'][ $id ]['comment_approved'] = 'trash';
		return true;
	}
	unset( $GLOBALS['comments'][ $id ] );
	return true;
}

function wp_set_comment_status( $id, $status, $wp_error = false ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	$map = array( 'approve' => '1', '1' => '1', 'hold' => '0', '0' => '0', 'spam' => 'spam', 'trash' => 'trash' );
	if ( ! isset( $map[ $status ] ) ) {
		return false;
	}
	$GLOBALS['comments'][ $id ]['comment_approved'] = $map[ $status ];
	return true;
}
function wp_spam_comment( $id ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['comments'][ $id ]['comment_approved'] = 'spam';
	return true;
}
function wp_unspam_comment( $id ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['comments'][ $id ]['comment_approved'] = '1';
	return true;
}
function wp_trash_comment( $id ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['comments'][ $id ]['comment_approved'] = 'trash';
	return true;
}
function wp_untrash_comment( $id ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['comments'][ $id ]['comment_approved'] = '1';
	return true;
}

/* --------------------------------------------------------------- blocks */

class BT_MCP_Test_Block_Type {
	public $name            = '';
	public $title           = '';
	public $category        = 'text';
	public $description     = '';
	public $is_dynamic      = false;
	public $attributes      = array();
	public function __construct( $name, $title, $category, $attributes = array(), $dynamic = false ) {
		$this->name        = $name;
		$this->title       = $title;
		$this->category    = $category;
		$this->attributes  = $attributes;
		$this->is_dynamic  = $dynamic;
	}
}

class WP_Block_Type_Registry {
	private static $instance = null;
	private $types = array();
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->types = array(
				'core/paragraph' => new BT_MCP_Test_Block_Type( 'core/paragraph', 'Paragraph', 'text', array( 'align' => array( 'type' => 'string' ), 'content' => array( 'type' => 'string' ), 'metadata' => array( 'type' => 'object' ) ) ),
				'core/heading'   => new BT_MCP_Test_Block_Type( 'core/heading', 'Heading', 'text', array( 'level' => array( 'type' => 'integer' ), 'content' => array( 'type' => 'string' ), 'metadata' => array( 'type' => 'object' ) ) ),
				'core/group'     => new BT_MCP_Test_Block_Type( 'core/group', 'Group', 'design', array( 'tagName' => array( 'type' => 'string' ) ) ),
				'core/image'     => new BT_MCP_Test_Block_Type( 'core/image', 'Image', 'media', array( 'url' => array( 'type' => 'string' ), 'alt' => array( 'type' => 'string' ) ) ),
			);
		}
		return self::$instance;
	}
	public function get_all_registered() {
		return $this->types;
	}
	public function is_registered( $name ) {
		return isset( $this->types[ $name ] );
	}
	public function get_registered( $name ) {
		return isset( $this->types[ $name ] ) ? $this->types[ $name ] : null;
	}
	public function bt_mcp_test_register( $name, $type ) {
		$this->types[ (string) $name ] = $type;
	}
	public function bt_mcp_test_reset_extra() {
		foreach ( array_keys( $this->types ) as $name ) {
			if ( 0 === strpos( (string) $name, 'uag' ) ) {
				unset( $this->types[ $name ] );
			}
		}
	}
}

class WP_Block_Patterns_Registry {
	private static $instance = null;
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}
	public function get_all_registered() {
		return array(
			array(
				'name'       => 'bt-mcp/callout',
				'title'      => 'Callout',
				'categories' => array( 'text' ),
				'content'    => '<!-- wp:paragraph --><p>Callout</p><!-- /wp:paragraph -->',
				'source'     => 'theme',
			),
			array(
				'name'       => 'bt-mcp/gallery',
				'title'      => 'Gallery',
				'categories' => array( 'media' ),
				'content'    => '<!-- wp:image --><figure></figure><!-- /wp:image -->',
				'source'     => 'theme',
			),
		);
	}
	public function get_registered( $name ) {
		foreach ( $this->get_all_registered() as $pattern ) {
			if ( $pattern['name'] === $name ) {
				return $pattern;
			}
		}
		return null;
	}
}

function parse_blocks( $content ) {
	$blocks = array();
	$len    = strlen( $content );
	$offset = 0;
	while ( $offset < $len ) {
		$open = strpos( $content, '<!-- wp:', $offset );
		if ( false === $open ) {
			$rest = substr( $content, $offset );
			if ( '' !== trim( $rest ) ) {
				$blocks[] = array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $rest,
					'innerContent' => array( $rest ),
				);
			}
			break;
		}
		if ( $open > $offset ) {
			$text = substr( $content, $offset, $open - $offset );
			if ( '' !== trim( $text ) ) {
				$blocks[] = array(
					'blockName'    => null,
					'attrs'        => array(),
					'innerBlocks'  => array(),
					'innerHTML'    => $text,
					'innerContent' => array( $text ),
				);
			}
		}
		$close_delim = strpos( $content, '-->', $open );
		$delim       = substr( $content, $open + 4, $close_delim - $open - 4 );
		$delim       = trim( $delim );
		$raw_name    = trim( preg_replace( '/\s.*$/', '', $delim ) );
		$name        = $raw_name;
		if ( 0 === strpos( $raw_name, 'wp:' ) ) {
			$stripped = substr( $raw_name, 3 );
			// Short form (wp:paragraph) names a core block; a slash already
			// present (wp:uagb/faq) is a namespaced name, kept as-is like core.
			$name = ( false === strpos( $stripped, '/' ) ) ? 'core/' . $stripped : $stripped;
		}
		$attr_source = trim( substr( $delim, strlen( $raw_name ) ) );
		$attrs       = array();
		if ( '' !== $attr_source ) {
			$decoded = json_decode( $attr_source, true );
			if ( is_array( $decoded ) ) {
				$attrs = $decoded;
			}
		}
		$self_closing = ( '/' === substr( $delim, -1 ) );
		$body_start   = $close_delim + 3;
		if ( $self_closing ) {
			$blocks[] = array(
				'blockName'    => $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			);
			$offset = $body_start;
			continue;
		}
		$closing = '<!-- /' . $raw_name . ' -->';
		$end     = strpos( $content, $closing, $body_start );
		if ( false === $end ) {
			$inner  = substr( $content, $body_start );
			$offset = $len;
		} else {
			$inner  = substr( $content, $body_start, $end - $body_start );
			$offset = $end + strlen( $closing );
		}
		$inner_blocks = parse_blocks( $inner );
		$blocks[]     = array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => array_values( array_filter( $inner_blocks, static function ( $b ) {
				return ! empty( $b['blockName'] );
			} ) ),
			'innerHTML'    => $inner,
			'innerContent' => array( $inner ),
		);
	}
	return $blocks;
}

function serialize_block( $block ) {
	if ( empty( $block['blockName'] ) ) {
		return isset( $block['innerHTML'] ) ? $block['innerHTML'] : '';
	}
	$attrs = ! empty( $block['attrs'] ) ? ' ' . json_encode( $block['attrs'] ) : '';
	$name  = $block['blockName'];
	if ( 0 === strpos( $name, 'core/' ) ) {
		$name = substr( $name, 5 );
	}
	$open  = '<!-- wp:' . $name . $attrs . ' -->';
	// Real core's serialize_block() walks innerContent: string chunks are markup
	// and null chunks are placeholders for the matching inner block. Falling
	// back to innerHTML + children kept the two halves of this fixture's
	// parse/serialize pair out of sync (innerHTML already contains the nested
	// markup, so children were emitted twice).
	$inner = '';
	$has_inner_content = isset( $block['innerContent'] ) && is_array( $block['innerContent'] );
	if ( $has_inner_content ) {
		$child = 0;
		foreach ( $block['innerContent'] as $chunk ) {
			if ( is_string( $chunk ) ) {
				$inner .= $chunk;
				continue;
			}
			if ( isset( $block['innerBlocks'][ $child ] ) ) {
				$inner .= serialize_block( $block['innerBlocks'][ $child ] );
				++$child;
			}
		}
	} else {
		$inner = isset( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		if ( ! empty( $block['innerBlocks'] ) ) {
			$inner .= serialize_blocks( $block['innerBlocks'] );
		}
	}
	if ( $has_inner_content && ! $block['innerContent'] ) {
		return '<!-- wp:' . $name . $attrs . ' /-->';
	}
	return $open . $inner . '<!-- /wp:' . $name . ' -->';
}

function serialize_blocks( $blocks ) {
	$out = '';
	foreach ( $blocks as $block ) {
		$out .= serialize_block( $block );
	}
	return $out;
}

/* ------------------------------------------------------------ WP_Query */

class WP_Query {
	public $posts         = array();
	public $found_posts   = 0;
	public $max_num_pages = 0;
	public $args          = array();
	public function __construct( $args = array() ) {
		$this->args = $args;
		$rows       = array_values( $GLOBALS['posts'] );
		$type       = isset( $args['post_type'] ) ? $args['post_type'] : 'post';
		if ( 'any' !== $type ) {
			$types = (array) $type;
			$rows  = array_filter( $rows, static function ( $p ) use ( $types ) {
				return in_array( $p['post_type'], $types, true );
			} );
		}
		$status = isset( $args['post_status'] ) ? $args['post_status'] : 'publish';
		if ( 'any' !== $status ) {
			$statuses = (array) $status;
			$rows     = array_filter( $rows, static function ( $p ) use ( $statuses ) {
				return in_array( $p['post_status'], $statuses, true );
			} );
		} elseif ( empty( $args['perm'] ) ) {
			$rows = array_filter( $rows, static function ( $p ) {
				return 'trash' !== $p['post_status'] && 'auto-draft' !== $p['post_status'];
			} );
		}
		if ( isset( $args['post_parent'] ) ) {
			$parent = (int) $args['post_parent'];
			$rows   = array_filter( $rows, static function ( $p ) use ( $parent ) {
				return (int) $p['post_parent'] === $parent;
			} );
		}
		if ( ! empty( $args['author'] ) ) {
			$author = (int) $args['author'];
			$rows   = array_filter( $rows, static function ( $p ) use ( $author ) {
				return (int) $p['post_author'] === $author;
			} );
		}
		if ( ! empty( $args['s'] ) ) {
			$needle = strtolower( (string) $args['s'] );
			$rows   = array_filter( $rows, static function ( $p ) use ( $needle ) {
				return false !== strpos( strtolower( $p['post_title'] . ' ' . $p['post_content'] ), $needle );
			} );
		}
		$orderby = isset( $args['orderby'] ) ? $args['orderby'] : 'date';
		$order   = isset( $args['order'] ) ? strtoupper( $args['order'] ) : 'DESC';
		usort(
			$rows,
			static function ( $a, $b ) use ( $orderby, $order ) {
				switch ( $orderby ) {
					case 'title':
						$cmp = strcmp( $a['post_title'], $b['post_title'] );
						break;
					case 'menu_order':
						$cmp = (int) $a['menu_order'] <=> (int) $b['menu_order'];
						break;
					case 'id':
						$cmp = (int) $a['ID'] <=> (int) $b['ID'];
						break;
					default:
						$cmp = strcmp( $a['post_date'], $b['post_date'] );
				}
				return ( 'ASC' === $order ) ? $cmp : -$cmp;
			}
		);
		$this->found_posts = count( $rows );
		$per_page          = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : 10;
		$paged             = isset( $args['paged'] ) ? max( 1, (int) $args['paged'] ) : 1;
		if ( $per_page > 0 ) {
			$rows = array_slice( $rows, ( $paged - 1 ) * $per_page, $per_page );
		}
		$this->max_num_pages = ( $per_page > 0 ) ? (int) ceil( $this->found_posts / $per_page ) : 0;
		$this->posts         = array_map( static function ( $p ) {
			return (object) $p;
		}, $rows );
	}
}

/* ----------------------------------------------------------------- REST */

class WP_REST_Request {
	private $method;
	private $route;
	private $params = array();
	public function __construct( $method, $route ) {
		$this->method = strtoupper( (string) $method );
		$this->route  = (string) $route;
	}
	public function get_method() {
		return $this->method;
	}
	public function get_route() {
		return $this->route;
	}
	public function set_param( $key, $value ) {
		$this->params[ $key ] = $value;
	}
	public function get_param( $key ) {
		return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null;
	}
	public function get_params() {
		return $this->params;
	}
}

class WP_REST_Response {
	private $data;
	private $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = (int) $status;
	}
	public function get_data() {
		return $this->data;
	}
	public function get_status() {
		return $this->status;
	}
}

class BT_MCP_Test_REST_Server {
	public function get_routes() {
		return $GLOBALS['rest_routes'];
	}
}

function rest_get_server() {
	return new BT_MCP_Test_REST_Server();
}

function rest_do_request( $request ) {
	$route    = $request->get_route();
	$handlers = isset( $GLOBALS['rest_handlers'][ $route ] ) ? $GLOBALS['rest_handlers'][ $route ] : null;
	if ( ! $handlers ) {
		return new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
	}
	$method = $request->get_method();
	if ( ! isset( $handlers[ $method ] ) ) {
		return new WP_REST_Response( array( 'code' => 'rest_no_route' ), 404 );
	}
	return call_user_func( $handlers[ $method ], $request );
}
