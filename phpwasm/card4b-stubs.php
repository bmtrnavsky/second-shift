<?php
/**
 * Card 4B stubs: layered on b9/theme/smart/abilities/card2/snapshots stubs.
 * Adds theme mods stored as options, post writes, block templates and custom
 * CSS posts, which the appearance handlers and the change guard read.
 */

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $ID = 0;
		public $post_type = 'post';
		public $post_content = '';
		public $post_title = '';
		public $post_name = '';
		public $post_status = 'publish';
		public $post_parent = 0;
		public $menu_order = 0;
		public function __construct( $data = array() ) {
			foreach ( (array) $data as $k => $v ) {
				$this->$k = $v;
			}
		}
	}
}

function get_theme_mods() {
	$mods = get_option( 'theme_mods_' . get_stylesheet(), array() );
	return is_array( $mods ) ? $mods : array();
}

function get_theme_mod( $name, $default = false ) {
	$mods = get_theme_mods();
	return array_key_exists( $name, $mods ) ? $mods[ $name ] : $default;
}

function set_theme_mod( $name, $value ) {
	$mods         = get_theme_mods();
	$mods[ $name ] = $value;
	update_option( 'theme_mods_' . get_stylesheet(), $mods );
	return true;
}

function remove_theme_mod( $name ) {
	$mods = get_theme_mods();
	unset( $mods[ $name ] );
	update_option( 'theme_mods_' . get_stylesheet(), $mods );
	return true;
}

function wp_update_post( $postarr, $wp_error = false ) {
	$postarr = is_array( $postarr ) ? $postarr : array();
	$id      = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
	if ( $id <= 0 || ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'No such post.' ) : 0;
	}
	$post = $GLOBALS['posts'][ $id ];
	foreach ( array( 'post_content', 'post_title', 'post_status', 'post_name', 'post_type' ) as $field ) {
		if ( array_key_exists( $field, $postarr ) ) {
			$post->$field = wp_unslash( $postarr[ $field ] );
		}
	}
	$GLOBALS['posts'][ $id ] = $post;
	return $id;
}

function get_block_template( $id, $type = 'wp_template' ) {
	return isset( $GLOBALS['c4b_block_templates'][ $id ] ) ? $GLOBALS['c4b_block_templates'][ $id ] : null;
}

function wp_is_block_theme() {
	$theme = wp_get_theme();
	return method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme();
}

function wp_update_custom_css_post( $css, $args = array() ) {
	$stylesheet = isset( $args['stylesheet'] ) ? (string) $args['stylesheet'] : get_stylesheet();
	$id         = 800;
	$posts      = get_option( 'c4b_css_posts', array() );
	$posts      = is_array( $posts ) ? $posts : array();
	$old        = isset( $posts[ $stylesheet ] ) ? $posts[ $stylesheet ] : array();
	$post       = new WP_Post(
		array(
			'ID'           => $id,
			'post_type'    => 'custom_css',
			'post_content' => (string) $css,
			'post_title'   => $stylesheet,
		)
	);
	if ( 'publish' !== ( isset( $old['post_status'] ) ? $old['post_status'] : 'publish' ) ) {
		$post->post_status = (string) $old['post_status'];
	}
	$posts[ $stylesheet ] = array(
		'ID'           => $post->ID,
		'post_content' => $post->post_content,
		'post_status'  => $post->post_status,
		'post_type'    => $post->post_type,
		'post_title'   => $post->post_title,
	);
	update_option( 'c4b_css_posts', $posts );
	return $post;
}

function wp_get_custom_css_post( $stylesheet = '' ) {
	$stylesheet = '' === (string) $stylesheet ? get_stylesheet() : (string) $stylesheet;
	$posts      = get_option( 'c4b_css_posts', array() );
	if ( ! is_array( $posts ) || empty( $posts[ $stylesheet ] ) ) {
		return null;
	}
	return new WP_Post( $posts[ $stylesheet ] );
}

if ( ! function_exists( 'bt_mcp_precise_is_dry_run' ) ) {
	function bt_mcp_precise_is_dry_run( $args ) {
		if ( array_key_exists( 'dry_run', $args ) ) {
			return false !== $args['dry_run'];
		}
		return true;
	}
}
