<?php
/**
 * Smart Mode extra stubs, layered on b9-stubs.php (users, plugins, site,
 * permalinks, REST, the in-memory undo/pending tables, a sodium stand-in).
 *
 * Adds what the classifier, the capture functions, the queue and the digest
 * read: terms (+ meta, object counts), post meta, nav menus, a Code Snippets
 * adapter double, a filterable snapshot provider, wp_mail and admin_url.
 */

$GLOBALS['filters'] = array();

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

function wp_mail( $to, $subject, $body, $headers = '', $attachments = array() ) {
	$atts = array( 'to' => $to, 'subject' => $subject, 'message' => $body, 'headers' => $headers, 'attachments' => $attachments );
	$pre  = apply_filters( 'pre_wp_mail', null, $atts );
	if ( null !== $pre ) {
		return $pre;
	}
	$GLOBALS['mail'][] = array( 'to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers, 'attachments' => $attachments );
	return true;
}

/* ------------------------------------------------------------ terms */

function smart_add_term( $id, $taxonomy, $slug, $count, $meta = array() ) {
	$t                   = new stdClass();
	$t->term_id          = (int) $id;
	$t->name             = ucfirst( $slug );
	$t->slug             = $slug;
	$t->taxonomy         = $taxonomy;
	$t->description      = '';
	$t->parent           = 0;
	$t->count            = (int) $count;
	$t->term_taxonomy_id = (int) $id;
	$GLOBALS['terms'][ (int) $id ]     = $t;
	$GLOBALS['term_meta'][ (int) $id ] = $meta;
	return $t;
}

function get_term( $id, $taxonomy = '' ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['terms'][ $id ] ) ) {
		return null;
	}
	$t = $GLOBALS['terms'][ $id ];
	if ( '' !== $taxonomy && $t->taxonomy !== $taxonomy ) {
		return null;
	}
	return $t;
}

function get_term_by( $field, $value, $taxonomy = '' ) {
	foreach ( (array) $GLOBALS['terms'] as $t ) {
		if ( 'slug' === $field && $t->slug === $value && ( '' === $taxonomy || $t->taxonomy === $taxonomy ) ) {
			return $t;
		}
	}
	return false;
}

function get_terms( $query = array() ) {
	$query = is_array( $query ) ? $query : array();
	$tax   = isset( $query['taxonomy'] ) ? (string) $query['taxonomy'] : '';
	$ids   = isset( $query['fields'] ) && 'ids' === $query['fields'];
	$out   = array();
	foreach ( (array) $GLOBALS['terms'] as $t ) {
		if ( '' !== $tax && $t->taxonomy !== $tax ) {
			continue;
		}
		$out[] = $ids ? (int) $t->term_id : $t;
	}
	return $out;
}

function taxonomy_exists( $taxonomy ) {
	return in_array( $taxonomy, array( 'category', 'post_tag', 'genre' ), true );
}

function get_taxonomy( $taxonomy ) {
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return false;
	}
	$tax       = new stdClass();
	$tax->name = $taxonomy;
	$tax->cap  = (object) array( 'edit_terms' => 'manage_categories', 'delete_terms' => 'manage_categories', 'manage_terms' => 'manage_categories', 'assign_terms' => 'edit_posts' );
	return $tax;
}

function get_term_meta( $id, $key = '', $single = false ) {
	$all = isset( $GLOBALS['term_meta'][ (int) $id ] ) ? $GLOBALS['term_meta'][ (int) $id ] : array();
	if ( '' === $key ) {
		return $all;
	}
	$rows = isset( $all[ $key ] ) ? (array) $all[ $key ] : array();
	return $single ? ( $rows ? $rows[0] : '' ) : $rows;
}

function get_objects_in_term( $id, $taxonomy ) {
	return isset( $GLOBALS['term_objects'][ (int) $id ] ) ? $GLOBALS['term_objects'][ (int) $id ] : array();
}

/* -------------------------------------------------------- post meta */

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key = '', $single = false ) {
		$all = isset( $GLOBALS['post_meta'][ (int) $id ] ) ? $GLOBALS['post_meta'][ (int) $id ] : array();
		if ( '' === $key ) {
			return $all;
		}
		$rows = isset( $all[ $key ] ) ? (array) $all[ $key ] : array();
		return $single ? ( $rows ? $rows[0] : '' ) : $rows;
	}
}

/* ------------------------------------------------------------ menus */

function wp_get_nav_menu_object( $id ) {
	return isset( $GLOBALS['menus'][ (int) $id ] ) ? $GLOBALS['menus'][ (int) $id ] : false;
}

/* --------------------------------------------- Code Snippets double */

class BT_MCP_Snippets_Adapter {
	public static function unavailable_reason() {
		return isset( $GLOBALS['snip_unavailable'] ) ? (string) $GLOBALS['snip_unavailable'] : '';
	}
	public static function find( $id ) {
		return isset( $GLOBALS['snips'][ (int) $id ] ) ? $GLOBALS['snips'][ (int) $id ] : null;
	}
	public static function type_for_scope( $scope ) {
		$map = array( 'site-css' => 'css', 'admin-css' => 'css', 'site-head-js' => 'js', 'site-footer-js' => 'js', 'content' => 'html', 'head-content' => 'html', 'footer-content' => 'html' );
		return isset( $map[ $scope ] ) ? $map[ $scope ] : 'php';
	}
}

function smart_snip( $id, $code, $scope = 'global' ) {
	$GLOBALS['snips'][ (int) $id ] = (object) array( 'id' => (int) $id, 'code' => $code, 'scope' => $scope, 'active' => 0, 'name' => 'Snip ' . $id );
}

/* ------------------------------------------- filterable provider */

function smart_full_provider( $on ) {
	if ( $on ) {
		// Anonymous class: declared at run time, after the provider
		// interface (handler sources follow the stubs in the file).
		$GLOBALS['filters']['bt_mcp_snapshot_provider'] = static function () {
			return new class() implements BT_MCP_Snapshot_Provider {
				public function id() { return 'smart-test'; }
				public function features() { return array( 'full_snapshots' => true ); }
				public function sets() { return isset( $GLOBALS['smart_sets'] ) ? $GLOBALS['smart_sets'] : array(); }
				public function job_status( $nonce ) { return array(); }
				public function busy() { return false; }
				public function schedule_info() { return array(); }
				public function plan_backup( $entities ) { return array(); }
				public function cron_hooks() { return array(); }
				public function start_backup( $entities, $label ) { return new WP_Error( 'x', 'x' ); }
				public function restore( $nonce, $entities, $skip_tables ) { return new WP_Error( 'x', 'x' ); }
				public function protect( $nonce, $on ) { return true; }
				public function clear_restore() { return true; }
			};
		};
	} else {
		unset( $GLOBALS['filters']['bt_mcp_snapshot_provider'] );
	}
}

function smart_snapshot( $nonce, $age_minutes, $entities, $for = null ) {
	$set = array( 'entities' => array_fill_keys( $entities, true ) );
	$GLOBALS['smart_sets'][ $nonce ] = $set;
	$ledger   = get_option( 'bt_mcp_snapshot_ledger', array() );
	$ledger[] = array(
		'nonce'      => $nonce,
		'created'    => time() - $age_minutes * 60,
		'entities'   => $entities,
		'for_update' => $for,
	);
	update_option( 'bt_mcp_snapshot_ledger', $ledger );
}

/* --------------------------------------------------- full reset */

function smart_reset() {
	bt_mcp_test_reset();
	$GLOBALS['terms']        = array();
	$GLOBALS['term_meta']    = array();
	$GLOBALS['term_objects'] = array();
	$GLOBALS['post_meta']    = array();
	$GLOBALS['menus']        = array();
	$GLOBALS['snips']        = array();
	$GLOBALS['snip_unavailable'] = '';
	$GLOBALS['smart_sets']   = array();
	$GLOBALS['mail']         = array();
	$GLOBALS['seq']          = array();
	$GLOBALS['throw_in_update_user'] = false;
	if ( class_exists( 'BT_MCP_Mail_Hold' ) ) {
		BT_MCP_Mail_Hold::reset();
	}
	unset( $GLOBALS['salt'] );
	smart_full_provider( false );
	$GLOBALS['roles']['site_boss']  = array( 'name' => 'Site boss', 'capabilities' => array( 'read' => true, 'manage_options' => true ) );
	$GLOBALS['roles']['promoter']   = array( 'name' => 'Promoter', 'capabilities' => array( 'read' => true, 'promote_users' => true ) );
	$GLOBALS['roles']['user_maker'] = array( 'name' => 'User maker', 'capabilities' => array( 'read' => true, 'create_users' => true ) );
	$GLOBALS['roles']['user_editor'] = array( 'name' => 'User editor', 'capabilities' => array( 'read' => true, 'edit_users' => true ) );
}

/* --------------------------------------------------- comments (U6) */

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! function_exists( 'get_comment' ) ) {
	function get_comment( $id, $output = 'OBJECT' ) {
		$id = (int) ( is_object( $id ) ? $id->comment_ID : $id );
		if ( ! isset( $GLOBALS['comments'][ $id ] ) ) {
			return null;
		}
		$row = $GLOBALS['comments'][ $id ] + array( 'comment_content' => 'c' . $id );
		return ARRAY_A === $output ? $row : (object) $row;
	}
}
if ( ! function_exists( 'get_comment_meta' ) ) {
	function get_comment_meta( $id, $key = '', $single = false ) {
		return array();
	}
}
