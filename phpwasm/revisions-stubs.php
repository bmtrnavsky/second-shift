<?php
/**
 * WordPress stubs for the B6 revision + history handlers, run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough surface to execute the real handler code,
 * plus a post/revision store that models the two core behaviours the handlers
 * depend on — wp_restore_post_revision() returning a WP_Error (not just false)
 * and core saving a new revision of the pre-write state when a post is updated.
 *
 * Scripted switches:
 *   $GLOBALS['restore_result']  null | 'error' | 'false'
 *   $GLOBALS['update_result']   null | 'error'
 *   $GLOBALS['option_write_fail']  option names whose writes return false
 */

define( 'ABSPATH', '/tmp/wp/' );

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
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class WP_Post {
	public $ID = 0;
	public $post_type = 'post';
	public $post_status = 'publish';
	public $post_title = '';
	public $post_content = '';
	public $post_excerpt = '';
	public $post_name = '';
	public $post_author = 1;
	public $post_parent = 0;
	public $post_date = '2026-10-20 12:00:00';
	public $post_date_gmt = '2026-10-20 17:00:00';
	public function __construct( $data = array() ) {
		foreach ( (array) $data as $k => $v ) {
			$this->$k = $v;
		}
	}
}

class BT_MCP_Capabilities {
	public static function check_call( $tool ) {
		$GLOBALS['gate_calls'][] = $tool;
		if ( isset( $GLOBALS['gate_deny'][ $tool ] ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Insufficient capability for this tool.', array( 'status' => 403 ) );
		}
		if ( in_array( $tool, $GLOBALS['dangerous'], true ) && (int) $GLOBALS['user_id'] !== (int) $GLOBALS['admin_id'] ) {
			return new WP_Error( 'bt_mcp_admin_only', 'This tool is restricted to the designated admin user.', array( 'status' => 403 ) );
		}
		return true;
	}
}

/* ------------------------------------------------------------------ state */

$GLOBALS['posts']            = array();
$GLOBALS['rev_objects']      = array();
$GLOBALS['revisions']        = array(); // parent id => revision ids, oldest first
$GLOBALS['next_id']          = 700;
$GLOBALS['options']          = array();
$GLOBALS['option_autoload']  = array();
$GLOBALS['option_write_fail'] = array();
$GLOBALS['gate_calls']       = array();
$GLOBALS['gate_deny']        = array();
$GLOBALS['dangerous']        = array();
$GLOBALS['caps_denied']      = array();
$GLOBALS['ids_denied']       = array();
$GLOBALS['user_id']          = 1;
$GLOBALS['admin_id']         = 1;
$GLOBALS['restore_result']   = null;
$GLOBALS['update_result']    = null;
$GLOBALS['delete_result']    = null;
$GLOBALS['passes']           = 0;
$GLOBALS['fails']            = 0;
$GLOBALS['revision_seq']     = 0;

/* ---------------------------------------------------------------- helpers */

function absint( $n ) {
	return abs( (int) $n );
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
function get_current_user_id() {
	return (int) $GLOBALS['user_id'];
}
function is_user_logged_in() {
	return (int) $GLOBALS['user_id'] > 0;
}
function current_user_can( $cap, $id = null ) {
	if ( in_array( $cap, $GLOBALS['caps_denied'], true ) ) {
		return false;
	}
	if ( null !== $id ) {
		if ( in_array( (int) $id, $GLOBALS['ids_denied'], true ) ) {
			return false;
		}
		if ( in_array( $cap . ':' . (int) $id, $GLOBALS['caps_denied'], true ) ) {
			return false;
		}
	}
	return true;
}
function apply_filters( $tag, $value ) {
	return $value;
}
function current_time( $format ) {
	return gmdate( 'Y-m-d H:i:s' );
}

/* ---------------------------------------------------------------- options */

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default;
}

function update_option( $name, $value, $autoload = null ) {
	if ( in_array( $name, $GLOBALS['option_write_fail'], true ) ) {
		return false;
	}
	$GLOBALS['options'][ $name ] = $value;
	$GLOBALS['option_autoload'][ $name ] = $autoload;
	return true;
}

function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
	return update_option( $name, $value, $autoload );
}

function delete_option( $name ) {
	if ( in_array( $name, $GLOBALS['option_write_fail'], true ) ) {
		return false;
	}
	unset( $GLOBALS['options'][ $name ], $GLOBALS['option_autoload'][ $name ] );
	return true;
}

/* ------------------------------------------------------------ posts + revisions */

function get_post( $post ) {
	if ( $post instanceof WP_Post ) {
		return $post;
	}
	$id = absint( $post );
	if ( isset( $GLOBALS['posts'][ $id ] ) ) {
		return $GLOBALS['posts'][ $id ];
	}
	if ( isset( $GLOBALS['rev_objects'][ $id ] ) ) {
		return $GLOBALS['rev_objects'][ $id ];
	}
	return null;
}

function wp_get_post_revision( $post ) {
	$id = absint( $post );
	if ( ! isset( $GLOBALS['rev_objects'][ $id ] ) ) {
		return null;
	}
	return $GLOBALS['rev_objects'][ $id ];
}

function wp_get_post_revisions( $post = 0, $args = null ) {
	$post_id = ( $post instanceof WP_Post ) ? (int) $post->ID : absint( $post );
	if ( empty( $GLOBALS['revisions'][ $post_id ] ) ) {
		return array();
	}
	$args    = is_array( $args ) ? $args : array();
	$ids     = $GLOBALS['revisions'][ $post_id ];
	$order   = isset( $args['order'] ) ? strtoupper( (string) $args['order'] ) : 'DESC';
	$ids     = ( 'ASC' === $order ) ? $ids : array_reverse( $ids );
	$per     = array_key_exists( 'posts_per_page', $args ) ? (int) $args['posts_per_page'] : ( isset( $args['number'] ) ? (int) $args['number'] : 5 );
	$offset  = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
	$page    = ( $per < 0 ) ? array_slice( $ids, $offset ) : array_slice( $ids, $offset, $per );

	$fields = isset( $args['fields'] ) ? $args['fields'] : '';
	if ( 'ids' === $fields ) {
		return array_values( $page );
	}

	$out = array();
	foreach ( $page as $id ) {
		if ( isset( $GLOBALS['rev_objects'][ $id ] ) ) {
			$out[ $id ] = $GLOBALS['rev_objects'][ $id ];
		}
	}
	return $out;
}

function wp_restore_post_revision( $revision_id ) {
	if ( 'error' === $GLOBALS['restore_result'] ) {
		return new WP_Error( 'restore_failed', 'Invalid revision or post.', array( 'status' => 500 ) );
	}
	if ( 'false' === $GLOBALS['restore_result'] ) {
		return false;
	}
	$revision = wp_get_post_revision( $revision_id );
	if ( ! $revision ) {
		return false;
	}
	$post = get_post( (int) $revision->post_parent );
	if ( ! $post ) {
		return false;
	}
	// Core saves a revision of the pre-restore state, then writes the revision's
	// fields over the post.
	harness_add_revision( (int) $post->ID, $post->post_title, $post->post_content, $post->post_excerpt );
	$post->post_title   = $revision->post_title;
	$post->post_content = $revision->post_content;
	$post->post_excerpt = $revision->post_excerpt;
	return (int) $post->ID;
}

function wp_delete_post_revision( $revision_id ) {
	if ( 'false' === $GLOBALS['delete_result'] ) {
		return false;
	}
	$revision = wp_get_post_revision( $revision_id );
	if ( ! $revision ) {
		return false;
	}
	$parent = (int) $revision->post_parent;
	unset( $GLOBALS['rev_objects'][ (int) $revision->ID ] );
	if ( isset( $GLOBALS['revisions'][ $parent ] ) ) {
		$GLOBALS['revisions'][ $parent ] = array_values(
			array_filter(
				$GLOBALS['revisions'][ $parent ],
				static function ( $id ) use ( $revision ) {
					return (int) $id !== (int) $revision->ID;
				}
			)
		);
	}
	return $revision;
}

function update_post_meta( $id, $key, $value ) {
	$GLOBALS['post_meta'][ (int) $id ][ $key ] = array( $value );
	return true;
}

function wp_update_post( $postarr, $wp_error = false ) {
	if ( 'error' === $GLOBALS['update_result'] ) {
		$error = new WP_Error( 'db_update_error', 'Could not update post in the database.', array( 'status' => 500 ) );
		return $wp_error ? $error : 0;
	}
	$id = isset( $postarr['ID'] ) ? absint( $postarr['ID'] ) : 0;
	if ( ! $id || ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.', array( 'status' => 404 ) ) : 0;
	}
	$post = $GLOBALS['posts'][ $id ];
	// Core keeps the previous state as a revision on update.
	harness_add_revision( $id, $post->post_title, $post->post_content, $post->post_excerpt );
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
		if ( array_key_exists( $field, $postarr ) ) {
			$post->$field = (string) $postarr[ $field ];
		}
	}
	return $id;
}

/* ------------------------------------------------------------ fixtures */

function harness_add_post( $id, $overrides = array() ) {
	$defaults = array(
		'ID'            => (int) $id,
		'post_type'     => 'post',
		'post_status'   => 'publish',
		'post_title'    => 'Post ' . $id,
		'post_content'  => 'Body of post ' . $id,
		'post_excerpt'  => '',
		'post_author'   => 1,
		'post_date'     => '2026-10-20 12:00:00',
		'post_date_gmt' => '2026-10-20 17:00:00',
	);
	$GLOBALS['posts'][ (int) $id ] = new WP_Post( array_merge( $defaults, $overrides ) );
	if ( ! isset( $GLOBALS['revisions'][ (int) $id ] ) ) {
		$GLOBALS['revisions'][ (int) $id ] = array();
	}
	return $GLOBALS['posts'][ (int) $id ];
}

function harness_add_revision( $parent_id, $title, $content, $excerpt = '', $author = 1 ) {
	$id = $GLOBALS['next_id']++;
	$GLOBALS['revision_seq']++;
	$date = gmdate( 'Y-m-d H:i:s', strtotime( '2026-10-19 00:00:00 UTC' ) + $GLOBALS['revision_seq'] * 3600 );
	$GLOBALS['rev_objects'][ $id ] = new WP_Post(
		array(
			'ID'            => $id,
			'post_type'     => 'revision',
			'post_status'   => 'inherit',
			'post_parent'   => (int) $parent_id,
			'post_title'    => $title,
			'post_content'  => $content,
			'post_excerpt'  => $excerpt,
			'post_author'   => (int) $author,
			'post_date'     => $date,
			'post_date_gmt' => $date,
		)
	);
	$GLOBALS['revisions'][ (int) $parent_id ][] = $id;
	return $id;
}

function harness_reset() {
	$GLOBALS['posts']             = array();
	$GLOBALS['rev_objects']       = array();
	$GLOBALS['revisions']         = array();
	$GLOBALS['next_id']           = 700;
	$GLOBALS['options']           = array();
	$GLOBALS['option_autoload']   = array();
	$GLOBALS['option_write_fail'] = array();
	$GLOBALS['gate_calls']        = array();
	$GLOBALS['gate_deny']         = array();
	$GLOBALS['caps_denied']       = array();
	$GLOBALS['ids_denied']        = array();
	$GLOBALS['user_id']           = 1;
	$GLOBALS['admin_id']          = 1;
	$GLOBALS['restore_result']    = null;
	$GLOBALS['update_result']     = null;
	$GLOBALS['delete_result']     = null;
	$GLOBALS['revision_seq']      = 0;

	harness_add_post( 42, array( 'post_title' => 'Live title', 'post_content' => 'Live body', 'post_excerpt' => 'Live excerpt' ) );
	harness_add_revision( 42, 'Title v1', 'Body v1', 'Excerpt v1', 1 );
	harness_add_revision( 42, 'Title v2', 'Body v2', 'Excerpt v2', 2 );
	harness_add_revision( 42, 'Title v3', 'Body v3', 'Excerpt v3', 1 );
	harness_add_post( 43, array( 'post_title' => 'Other post', 'post_content' => 'Other body' ) );
	harness_add_revision( 43, 'Other v1', 'Other body v1' );
	harness_add_post( 44, array( 'post_type' => 'page', 'post_title' => 'A page', 'post_content' => 'Page body' ) );
	harness_add_post( 55, array( 'post_type' => 'attachment', 'post_title' => 'Image', 'post_content' => 'Attachment body' ) );
	harness_add_revision( 55, 'Image v1', 'Attachment body v1' );
}
