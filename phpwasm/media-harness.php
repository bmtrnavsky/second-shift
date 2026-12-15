<?php
/**
 * WP stubs + functional tests for the B4 media handlers, run under php-wasm 8.3.
 *
 * Not a WordPress environment: enough surface to execute the handler logic,
 * including a scripted HTTP layer so redirects, declared sizes and SSRF refusals
 * can be asserted without a network.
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

$GLOBALS['posts']      = array();
$GLOBALS['meta']       = array();
$GLOBALS['files']      = array();
$GLOBALS['caps']       = array( '*' );
$GLOBALS['deny_ids']   = array();
$GLOBALS['filters']    = array();
$GLOBALS['gate_deny']  = array();
$GLOBALS['head_queue'] = array();
$GLOBALS['get_queue']  = array();
$GLOBALS['requests']   = array();
$GLOBALS['max_upload'] = 4096;
$GLOBALS['next_id']    = 500;
$GLOBALS['temp_files'] = array();
$GLOBALS['sideloads']  = array();
$GLOBALS['passes']     = 0;
$GLOBALS['fails']      = 0;
$GLOBALS['editor']     = null;

define( 'MB_IN_BYTES', 1048576 );

/* ------------------------------------------------------------------ helpers */

function absint( $n ) {
	return abs( (int) $n );
}
function sanitize_text_field( $s ) {
	$s = strip_tags( (string) $s );
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', $s ) );
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_mime_type( $s ) {
	return preg_replace( '/[^a-z0-9\/+.\-*]/i', '', (string) $s );
}
function sanitize_file_name( $s ) {
	$s = (string) $s;
	$s = preg_replace( '/[^A-Za-z0-9._\- ]/', '', $s );
	$s = preg_replace( '/\.{2,}/', '.', $s );
	return trim( $s );
}
function wp_slash( $v ) {
	if ( is_array( $v ) ) {
		return array_map( 'wp_slash', $v );
	}
	return is_string( $v ) ? addslashes( $v ) : $v;
}
function wp_unslash( $v ) {
	if ( is_array( $v ) ) {
		return array_map( 'wp_unslash', $v );
	}
	return is_string( $v ) ? stripslashes( $v ) : $v;
}
function wp_kses_post( $s ) {
	return (string) $s;
}
function esc_url_raw( $url, $schemes = null ) {
	$url = trim( (string) $url );
	if ( false !== strpos( $url, ' ' ) ) {
		return '';
	}
	if ( is_array( $schemes ) ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, $schemes, true ) ) {
			return '';
		}
	}
	return $url;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function apply_filters( $tag, $value ) {
	return array_key_exists( $tag, $GLOBALS['filters'] ) ? $GLOBALS['filters'][ $tag ] : $value;
}
// http_api_curl is modelled (M-4): the stub HTTP layer fires every registered
// callback with a real cURL handle when the simulated transport is cURL.
function add_filter( $tag = '', $cb = null, $prio = 10, $n = 1 ) {
	if ( 'http_api_curl' === $tag ) {
		$GLOBALS['curl_hooks'][] = $cb;
	}
}
function remove_filter( $tag = '', $cb = null, $prio = 10 ) {
	if ( 'http_api_curl' === $tag ) {
		$GLOBALS['curl_hooks'] = array_values( array_filter( (array) ( $GLOBALS['curl_hooks'] ?? array() ), function ( $c ) use ( $cb ) { return $c !== $cb; } ) );
	}
}
class WP_HTTP_Proxy {
	public function is_enabled() { return ! empty( $GLOBALS['proxy'] ); }
	public function send_through_proxy( $uri ) { return ! empty( $GLOBALS['proxy'] ); }
}
function add_action() {}
function do_action() {}

function current_user_can( $cap, $id = null, $key = null ) {
	if ( null !== $id && ! ( 'delete_post' === $cap && in_array( (int) $id, (array) ( $GLOBALS['allow_delete_ids'] ?? array() ), true ) ) && in_array( (int) $id, $GLOBALS['deny_ids'], true ) ) {
		return false;
	}
	return in_array( '*', $GLOBALS['caps'], true ) || in_array( $cap, $GLOBALS['caps'], true );
}

class BT_MCP_Capabilities {
	public static function check_call( $tool ) {
		if ( in_array( $tool, $GLOBALS['gate_deny'], true ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Insufficient capability for this tool.', array( 'status' => 403 ) );
		}
		return true;
	}
}

/* ------------------------------------------------------------ post + media */

function get_post( $id ) {
	return $GLOBALS['posts'][ (int) $id ] ?? null;
}
function get_post_field( $field, $id ) {
	$p = get_post( $id );
	return $p && isset( $p->$field ) ? $p->$field : '';
}
function get_the_title( $id ) {
	$p = get_post( $id );
	return $p && isset( $p->post_title ) ? $p->post_title : '';
}
function get_post_mime_type( $id ) {
	$p = get_post( $id );
	return $p && isset( $p->post_mime_type ) ? $p->post_mime_type : false;
}
function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['meta'][ (int) $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$value = stripslashes( (string) $value );
	$GLOBALS['meta'][ (int) $id ][ $key ] = $value;
	return true;
}
function wp_get_attachment_metadata( $id ) {
	return $GLOBALS['meta'][ (int) $id ]['_wp_attachment_metadata'] ?? array();
}
function wp_get_attachment_caption( $id ) {
	$p = get_post( $id );
	return $p && isset( $p->post_excerpt ) ? $p->post_excerpt : '';
}
function wp_get_attachment_url( $id ) {
	$p = get_post( $id );
	if ( ! $p || 'attachment' !== $p->post_type ) {
		return false;
	}
	return 'https://example.test/wp-content/uploads/' . basename( (string) ( $GLOBALS['files'][ (int) $id ] ?? 'file.png' ) );
}
function get_attached_file( $id ) {
	return $GLOBALS['files'][ (int) $id ] ?? '';
}
function wp_attachment_is_image( $id ) {
	$mime = get_post_mime_type( $id );
	return is_string( $mime ) && 0 === strpos( $mime, 'image/' );
}
function wp_update_post( $arr, $wp_error = false ) {
	$id = (int) ( $arr['ID'] ?? 0 );
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'no post' ) : 0;
	}
	$p = $GLOBALS['posts'][ $id ];
	foreach ( array( 'post_title', 'post_excerpt', 'post_content', 'post_status', 'post_parent' ) as $field ) {
		if ( isset( $arr[ $field ] ) ) {
			$p->$field = wp_unslash( $arr[ $field ] );
		}
	}
	return $id;
}
function wp_delete_attachment( $id, $force = false ) {
	$id = (int) $id;
	if ( ! isset( $GLOBALS['posts'][ $id ] ) ) {
		return false;
	}
	$p = $GLOBALS['posts'][ $id ];
	// Core: trash only when EMPTY_TRASH_DAYS && MEDIA_TRASH and not already
	// trashed; otherwise a permanent delete even without force.
	$days = defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
	if ( ! $force && $days && defined( 'MEDIA_TRASH' ) && MEDIA_TRASH && 'trash' !== $p->post_status ) {
		$p->post_status = 'trash';
		return $p;
	}
	unset( $GLOBALS['posts'][ $id ] );
	return $p;
}
function get_posts( $args ) {
	$ids = array();
	$want = (int) ( $args['meta_value'] ?? 0 );
	foreach ( $GLOBALS['posts'] as $id => $p ) {
		if ( isset( $GLOBALS['meta'][ $id ]['_thumbnail_id'] ) && (int) $GLOBALS['meta'][ $id ]['_thumbnail_id'] === $want ) {
			$ids[] = (int) $id;
		}
	}
	return $ids;
}
function get_post_thumbnail_id( $id ) {
	return (int) ( $GLOBALS['meta'][ (int) $id ]['_thumbnail_id'] ?? 0 );
}
function set_post_thumbnail( $post_id, $media_id ) {
	if ( ! empty( $GLOBALS['block_thumbnail'] ) ) {
		return false;
	}
	$GLOBALS['meta'][ (int) $post_id ]['_thumbnail_id'] = (string) (int) $media_id;
	return true;
}
function delete_post_thumbnail( $post_id ) {
	unset( $GLOBALS['meta'][ (int) $post_id ]['_thumbnail_id'] );
	return true;
}
function post_type_supports( $type, $feature ) {
	return in_array( $type, array( 'post', 'page' ), true ) && 'thumbnail' === $feature;
}
function wp_count_attachments( $mime = '' ) {
	$all = array(
		'image/png'       => 3,
		'image/jpeg'      => 2,
		'application/pdf' => 1,
		'video/mp4'       => 1,
		'trash'           => 1,
	);
	if ( '' !== (string) $mime ) {
		return isset( $all[ $mime ] ) ? array( $mime => $all[ $mime ] ) : array();
	}
	return (object) $all;
}
function wp_generate_attachment_metadata( $id, $file ) {
	if ( ! empty( $GLOBALS['metadata_fails'] ) ) {
		return new WP_Error( 'metadata_failed', 'no metadata' );
	}
	return array(
		'width'    => 40,
		'height'   => 30,
		'filesize' => file_exists( $file ) ? (int) filesize( $file ) : 0,
		'sizes'    => array(
			'thumbnail' => array( 'width' => 10, 'height' => 8, 'mime-type' => 'image/png', 'file' => 'x-10x8.png' ),
		),
	);
}
function wp_update_attachment_metadata( $id, $meta ) {
	$GLOBALS['meta'][ (int) $id ]['_wp_attachment_metadata'] = $meta;
	$GLOBALS['meta_updated'][] = (int) $id;
	return true;
}
function wp_tempnam( $name = '' ) {
	static $n = 0;
	++$n;
	$path = '/tmp/wp/tmp/' . preg_replace( '/[^a-z0-9.\-]/i', '', (string) $name ) . '-' . $n . '.tmp';
	@mkdir( dirname( $path ), 0777, true );
	$GLOBALS['temp_files'][] = $path;
	return $path;
}
function wp_delete_file( $path ) {
	if ( $path && file_exists( $path ) ) {
		@unlink( $path );
	}
}
function wp_max_upload_size() {
	return (int) $GLOBALS['max_upload'];
}

/* ------------------------------------------------------------- mime + file */

function get_allowed_mime_types() {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'png'          => 'image/png',
		'gif'          => 'image/gif',
		'webp'         => 'image/webp',
		'pdf'          => 'application/pdf',
		'mp4'          => 'video/mp4',
	);
}
function wp_check_filetype( $filename, $mimes = null ) {
	$ext  = strtolower( (string) pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
	$map  = array(
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'pdf'  => 'application/pdf',
		'mp4'  => 'video/mp4',
	);
	$type = $map[ $ext ] ?? false;
	return array( 'ext' => $type ? $ext : false, 'type' => $type );
}
function bt_harness_magic_mime( $file ) {
	if ( ! file_exists( $file ) ) {
		return '';
	}
	$fh = fopen( $file, 'rb' );
	$head = fread( $fh, 8 );
	fclose( $fh );
	if ( 0 === strpos( $head, "\x89PNG" ) ) {
		return 'image/png';
	}
	if ( 0 === strpos( $head, "\xFF\xD8\xFF" ) ) {
		return 'image/jpeg';
	}
	if ( 0 === strpos( $head, 'GIF8' ) ) {
		return 'image/gif';
	}
	return '';
}
function wp_get_image_mime( $file ) {
	return bt_harness_magic_mime( $file );
}
function wp_check_filetype_and_ext( $file, $filename, $mimes = null ) {
	$check = wp_check_filetype( $filename, $mimes );
	$type  = $check['type'];
	$ext   = $check['ext'];
	$out   = array( 'ext' => false, 'type' => false, 'proper_filename' => false );
	if ( ! $type ) {
		return $out;
	}
	$magic = bt_harness_magic_mime( $file );
	if ( 0 === strpos( (string) $type, 'image/' ) ) {
		// A renamed payload (php bytes named .png) must not pass.
		if ( $magic !== $type ) {
			return $out;
		}
	}
	$out['ext']  = $ext;
	$out['type'] = $type;
	return $out;
}

/* ------------------------------------------------------------------ http */

function wp_http_validate_url( $url ) {
	$parts = wp_parse_url( (string) $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return false;
	}
	if ( ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
		return false;
	}
	$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $parts['scheme'] ? 443 : 80 );
	if ( ! in_array( $port, array( 80, 443 ), true ) ) {
		return false;
	}
	$host = trim( strtolower( (string) $parts['host'] ), '[]' );
	if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
		if ( 0 === strpos( $host, '127.' ) || 0 === strpos( $host, '10.' ) || 0 === strpos( $host, '192.168.' ) || 0 === strpos( $host, '169.254.' ) || '::1' === $host ) {
			return false;
		}
	}
	return $url;
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
}
function wp_remote_retrieve_header( $response, $header ) {
	if ( ! is_array( $response ) || ! isset( $response['headers'] ) ) {
		return '';
	}
	$key = strtolower( (string) $header );
	return $GLOBALS['last_headers'][ $key ] ?? '';
}
function bt_harness_http( $method, $url, $args, $queue ) {
	$GLOBALS['requests'][] = array( 'method' => $method, 'url' => $url );
	if ( 'curl' === ( $GLOBALS['transport'] ?? 'curl' ) ) {
		$h = curl_init();
		foreach ( (array) ( $GLOBALS['curl_hooks'] ?? array() ) as $cb ) {
			call_user_func( $cb, $h, $args, $url );
		}
	}
	if ( ! $queue ) {
		return new WP_Error( 'http_request_failed', 'no scripted response for ' . $url );
	}
	$next = array_shift( $queue );
	if ( 'head' === $method ) {
		$GLOBALS['head_queue'] = $queue;
	} else {
		$GLOBALS['get_queue'] = $queue;
	}
	$GLOBALS['last_headers'] = isset( $next['headers'] ) ? array_change_key_case( (array) $next['headers'], CASE_LOWER ) : array();
	if ( ! empty( $next['error'] ) ) {
		return new WP_Error( 'http_request_failed', 'simulated failure' );
	}
	if ( 'get' === $method && isset( $next['body'] ) ) {
		$target = isset( $args['filename'] ) ? $args['filename'] : '';
		if ( '' === $target ) {
			return new WP_Error( 'http_request_failed', 'no filename arg' );
		}
		@mkdir( dirname( $target ), 0777, true );
		file_put_contents( $target, $next['body'] );
		$send = (int) $next['response']['code'];
		if ( $send >= 300 && $send < 400 ) {
			@unlink( $target );
		}
	}
	return array(
		'headers'  => $GLOBALS['last_headers'],
		'body'     => '',
		'response' => array( 'code' => (int) $next['response']['code'], 'message' => '' ),
		'cookies'  => array(),
	);
}
function wp_safe_remote_head( $url, $args = array() ) {
	return bt_harness_http( 'head', $url, $args, $GLOBALS['head_queue'] );
}
function wp_safe_remote_get( $url, $args = array() ) {
	return bt_harness_http( 'get', $url, $args, $GLOBALS['get_queue'] );
}

/* ------------------------------------------------------------- sideload */

function media_handle_sideload( $file_array, $post_id = 0, $desc = null ) {
	$tmp = (string) ( $file_array['tmp_name'] ?? '' );
	if ( '' === $tmp || ! file_exists( $tmp ) ) {
		return new WP_Error( 'missing_tmp', 'temp file was gone before sideload' );
	}
	$GLOBALS['sideloads'][] = array(
		'name' => (string) ( $file_array['name'] ?? '' ),
		'type' => (string) ( $file_array['type'] ?? '' ),
		'size' => (int) filesize( $tmp ),
		'parent' => (int) $post_id,
	);
	$id  = (int) $GLOBALS['next_id']++;
	$ext = strtolower( (string) pathinfo( (string) $file_array['name'], PATHINFO_EXTENSION ) );
	$mime = wp_check_filetype( $file_array['name'] )['type'];
	$GLOBALS['posts'][ $id ] = (object) array(
		'ID'             => $id,
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'post_title'     => (string) pathinfo( (string) $file_array['name'], PATHINFO_FILENAME ),
		'post_name'      => sanitize_titleish( (string) pathinfo( (string) $file_array['name'], PATHINFO_FILENAME ) ),
		'post_excerpt'   => '',
		'post_content'   => '',
		'post_parent'    => (int) $post_id,
		'post_author'    => 1,
		'post_date'      => '2026-10-20 10:00:00',
		'post_modified'  => '2026-10-20 10:00:00',
		'post_mime_type' => $mime ? $mime : '',
	);
	$GLOBALS['files'][ $id ] = '/tmp/wp/uploads/' . $file_array['name'];
	@copy( $tmp, $GLOBALS['files'][ $id ] );
	$GLOBALS['meta'][ $id ]['_wp_attachment_metadata'] = array( 'width' => 40, 'height' => 30, 'filesize' => (int) filesize( $tmp ) );
	return $id;
}
function sanitize_titleish( $s ) {
	return trim( preg_replace( '/[^a-z0-9\-]+/', '-', strtolower( (string) $s ) ), '-' );
}

/* --------------------------------------------------------------- editor */

class BT_Harness_Editor {
	public $size;
	public $calls = array();
	public $fail_op = false;
	public function __construct( $size = array( 'width' => 400, 'height' => 300 ) ) {
		$this->size = $size;
	}
	public function get_size() {
		return $this->size;
	}
	public function rotate( $angle ) {
		$this->calls[] = array( 'rotate', $angle );
		if ( $this->fail_op ) {
			return new WP_Error( 'image_rotate_error', 'could not rotate' );
		}
		$this->size = array( 'width' => $this->size['height'], 'height' => $this->size['width'] );
		return true;
	}
	public function flip( $h, $v ) {
		$this->calls[] = array( 'flip', $h, $v );
		return true;
	}
	public function resize( $w, $h, $crop ) {
		$this->calls[] = array( 'resize', $w, $h, $crop );
		return true;
	}
	public function crop( $x, $y, $w, $h, $dw, $dh ) {
		$this->calls[] = array( 'crop', $x, $y, $w, $h );
		return true;
	}
	public function save( $file ) {
		$this->calls[] = array( 'save', $file );
		return array( 'path' => $file, 'mime-type' => 'image/png' );
	}
}
function wp_get_image_editor( $file ) {
	if ( ! file_exists( $file ) ) {
		return new WP_Error( 'image_no_editor', 'no editor for that file' );
	}
	$editor            = new BT_Harness_Editor();
	$editor->fail_op   = ! empty( $GLOBALS['editor_fail_op'] );
	$GLOBALS['editor'] = $editor;
	return $editor;
}

/* ---------------------------------------------------------------- query */

class WP_Query {
	public $posts = array();
	public $found_posts = 0;
	public $max_num_pages = 0;
	public function __construct( $args = array() ) {
		$rows = array();
		foreach ( $GLOBALS['posts'] as $id => $p ) {
			if ( 'attachment' !== $p->post_type ) {
				continue;
			}
			if ( isset( $args['post_status'] ) && $p->post_status !== $args['post_status'] ) {
				continue;
			}
			if ( isset( $args['post_mime_type'] ) ) {
				$want = (string) $args['post_mime_type'];
				if ( 0 !== strpos( (string) $p->post_mime_type, $want ) ) {
					continue;
				}
			}
			if ( isset( $args['post_parent'] ) && (int) $p->post_parent !== (int) $args['post_parent'] ) {
				continue;
			}
			if ( isset( $args['post__in'] ) && ! in_array( (int) $id, (array) $args['post__in'], true ) ) {
				continue;
			}
			if ( isset( $args['s'] ) && false === stripos( (string) $p->post_title, (string) $args['s'] ) ) {
				continue;
			}
			$rows[] = $p;
		}
		$per = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : 10;
		$this->found_posts   = count( $rows );
		$this->max_num_pages = $per > 0 ? (int) ceil( count( $rows ) / $per ) : 0;
		$this->posts         = array_slice( $rows, 0, $per );
	}
}

/* ------------------------------------------------------------ assertions */

function ok( $cond, $name, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['passes']++;
		echo "PASS {$name}\n";
	} else {
		$GLOBALS['fails']++;
		echo "FAIL {$name} {$extra}\n";
	}
}
function err_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'not-an-error';
}
function err_status( $r ) {
	$data = is_wp_error( $r ) ? $r->get_error_data() : null;
	return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
}

define( 'PNG_BYTES', base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) );

function reset_state() {
	$GLOBALS['posts']      = array();
	$GLOBALS['meta']       = array();
	$GLOBALS['files']      = array();
	$GLOBALS['caps']       = array( '*' );
	$GLOBALS['deny_ids']   = array();
	$GLOBALS['allow_delete_ids'] = array();
	$GLOBALS['filters']    = array();
	$GLOBALS['gate_deny']  = array();
	$GLOBALS['head_queue'] = array();
	$GLOBALS['get_queue']  = array();
	$GLOBALS['requests']   = array();
	$GLOBALS['max_upload'] = 4096;
	$GLOBALS['next_id']    = 500;
	$GLOBALS['temp_files'] = array();
	$GLOBALS['sideloads']  = array();
	$GLOBALS['last_headers'] = array();
	$GLOBALS['transport']  = 'curl';
	$GLOBALS['proxy']      = false;
	$GLOBALS['curl_hooks'] = array();
	unset( $GLOBALS['metadata_fails'], $GLOBALS['block_thumbnail'], $GLOBALS['editor_fail_op'] );

	$GLOBALS['posts'][10] = (object) array(
		'ID' => 10, 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Hello',
		'post_name' => 'hello', 'post_excerpt' => '', 'post_content' => '', 'post_parent' => 0,
		'post_author' => 1, 'post_date' => '2026-10-20 09:00:00', 'post_modified' => '2026-10-20 09:00:00',
		'post_mime_type' => '',
	);
	$GLOBALS['posts'][12] = (object) array(
		'ID' => 12, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'About',
		'post_name' => 'about', 'post_excerpt' => '', 'post_content' => '', 'post_parent' => 0,
		'post_author' => 1, 'post_date' => '2026-10-20 09:00:00', 'post_modified' => '2026-10-20 09:00:00',
		'post_mime_type' => '',
	);
	$GLOBALS['posts'][13] = (object) array(
		'ID' => 13, 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Block',
		'post_name' => 'block', 'post_excerpt' => '', 'post_content' => '', 'post_parent' => 0,
		'post_author' => 1, 'post_date' => '2026-10-20 09:00:00', 'post_modified' => '2026-10-20 09:00:00',
		'post_mime_type' => '',
	);
	// Attachments: 20 image with a real file, 21 pdf, 22 image in trash.
	$GLOBALS['posts'][20] = (object) array(
		'ID' => 20, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Hero',
		'post_name' => 'hero', 'post_excerpt' => 'Cap', 'post_content' => 'Desc', 'post_parent' => 10,
		'post_author' => 1, 'post_date' => '2026-10-20 08:00:00', 'post_modified' => '2026-10-20 08:00:00',
		'post_mime_type' => 'image/png',
	);
	$GLOBALS['posts'][21] = (object) array(
		'ID' => 21, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'Doc',
		'post_name' => 'doc', 'post_excerpt' => '', 'post_content' => '', 'post_parent' => 0,
		'post_author' => 1, 'post_date' => '2026-10-20 08:00:00', 'post_modified' => '2026-10-20 08:00:00',
		'post_mime_type' => 'application/pdf',
	);
	$GLOBALS['posts'][22] = (object) array(
		'ID' => 22, 'post_type' => 'attachment', 'post_status' => 'trash', 'post_title' => 'Old',
		'post_name' => 'old', 'post_excerpt' => '', 'post_content' => '', 'post_parent' => 0,
		'post_author' => 1, 'post_date' => '2026-10-20 08:00:00', 'post_modified' => '2026-10-20 08:00:00',
		'post_mime_type' => 'image/png',
	);
	@mkdir( '/tmp/wp/uploads', 0777, true );
	$GLOBALS['files'][20] = '/tmp/wp/uploads/hero.png';
	$GLOBALS['files'][21] = '/tmp/wp/uploads/doc.pdf';
	$GLOBALS['files'][22] = '/tmp/wp/uploads/old.png';
	file_put_contents( $GLOBALS['files'][20], PNG_BYTES );
	file_put_contents( $GLOBALS['files'][21], '%PDF-1.4 test' );
	file_put_contents( $GLOBALS['files'][22], PNG_BYTES );
	$GLOBALS['meta'][20]['_wp_attachment_metadata'] = array(
		'width' => 400, 'height' => 300, 'filesize' => strlen( PNG_BYTES ),
		'sizes' => array( 'thumbnail' => array( 'width' => 10, 'height' => 8, 'mime-type' => 'image/png', 'file' => 'hero-10x8.png' ) ),
	);
	$GLOBALS['meta'][20]['_wp_attachment_image_alt'] = 'Old alt';
}

/* ================================================================== tests */

function test_url_gate() {
	reset_state();

	$r = bt_mcp_media_validate_url( 'https://93.184.216.34/a.png' );
	ok( ! is_wp_error( $r ) && 'https://93.184.216.34/a.png' === $r, 'url: public IP https accepted' );

	$r = bt_mcp_media_validate_url( 'http://93.184.216.34/a.png' );
	ok( 'bt_mcp_insecure_url' === err_code( $r ), 'url: http refused by default' );

	$GLOBALS['filters']['bt_mcp_media_allow_http_url'] = true;
	$r = bt_mcp_media_validate_url( 'http://93.184.216.34/a.png' );
	ok( ! is_wp_error( $r ), 'url: http allowed with the filter' );
	$GLOBALS['filters'] = array();

	$r = bt_mcp_media_validate_url( 'ftp://93.184.216.34/a.png' );
	ok( 'bt_mcp_insecure_url' === err_code( $r ), 'url: ftp refused' );

	$r = bt_mcp_media_validate_url( 'https://user:pass@93.184.216.34/a.png' );
	ok( 'bt_mcp_bad_url' === err_code( $r ), 'url: userinfo refused' );

	$r = bt_mcp_media_validate_url( 'https://93.184.216.34:8080/a.png' );
	ok( 'bt_mcp_bad_url' === err_code( $r ), 'url: non-80/443 port refused' );

	foreach ( array(
		'https://127.0.0.1/a.png' => 'loopback v4',
		'https://10.1.2.3/a.png' => 'rfc1918 10/8',
		'https://172.16.5.5/a.png' => 'rfc1918 172.16/12',
		'https://192.168.0.9/a.png' => 'rfc1918 192.168/16',
		'https://169.254.169.254/latest/meta-data/' => 'link-local metadata',
		'https://100.64.1.1/a.png' => 'cgnat 100.64/10',
		'https://0.0.0.0/a.png' => 'this-network 0/8',
		'https://[::1]/a.png' => 'ipv6 loopback',
		'https://[::ffff:127.0.0.1]/a.png' => 'ipv4-mapped loopback',
		'https://[fd12::1]/a.png' => 'ipv6 ula',
		'https://localhost/a.png' => 'localhost name',
		'https://example.local/a.png' => 'dot-local name',
	) as $url => $label ) {
		$r = bt_mcp_media_validate_url( $url );
		ok( 'bt_mcp_private_address' === err_code( $r ), 'url: refused ' . $label, err_code( $r ) );
	}

	$r = bt_mcp_media_validate_url( 'https://cdn.example.com/a.png' );
	ok( in_array( err_code( $r ), array( 'bt_mcp_unresolvable_host', 'bt_mcp_dns_unavailable', 'bt_mcp_private_address' ), true ), 'url: hostname not provably public fails closed', err_code( $r ) );
	ok( ! bt_mcp_media_ip_is_public( '172.29.1.0' ), 'ip: the resolver answer this sandbox returns is judged private' );

	$GLOBALS['filters']['bt_mcp_media_allowed_hosts'] = array( 'cdn.bradtrnavsky.com' );
	$r = bt_mcp_media_validate_url( 'https://93.184.216.34/a.png' );
	ok( 'bt_mcp_host_not_allowed' === err_code( $r ), 'url: host allowlist refuses an unlisted host', err_code( $r ) );
	$GLOBALS['filters'] = array();

	$r = bt_mcp_media_validate_url( '' );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'url: empty refused' );
	$r = bt_mcp_media_validate_url( 'not a url' );
	ok( 'bt_mcp_bad_url' === err_code( $r ), 'url: relative string refused' );

	ok( bt_mcp_media_ip_in_cidr( '192.168.1.5', '192.168.0.0/16' ), 'cidr: 192.168/16 hit' );
	ok( ! bt_mcp_media_ip_in_cidr( '172.32.0.1', '172.16.0.0/12' ), 'cidr: 172.32 outside 172.16/12' );
	ok( bt_mcp_media_ip_in_cidr( '100.64.5.5', '100.64.0.0/10' ), 'cidr: cgnat hit' );
	ok( bt_mcp_media_ip_is_public( '8.8.8.8' ), 'ip: 8.8.8.8 public' );
	ok( ! bt_mcp_media_ip_is_public( '::ffff:192.168.0.1' ), 'ip: mapped private refused' );
	ok( ! bt_mcp_media_ip_is_public( 'garbage' ), 'ip: garbage refused' );
	ok( ! bt_mcp_media_ip_is_public( '2002:0808:0808::1' ), 'ip: 6to4 (embeds IPv4) refused' );
	ok( ! bt_mcp_media_ip_is_public( '2001:0:4136:e378:8000:63bf:3fff:fdd2' ), 'ip: Teredo refused' );

	// DNS-rebinding pin: validated addresses are remembered for the connection.
	bt_mcp_media_pin_store( 'Pinned.Example.test', array( '93.184.216.34' ) );
	$pins = bt_mcp_media_pin_store();
	ok( isset( $pins['pinned.example.test'] ) && array( '93.184.216.34' ) === $pins['pinned.example.test'], 'pin: validated IPs stored under the lower-cased host' );
	// F-1: trailing-dot hosts are refused before any resolve/pin (pin key and
	// cURL lookup key would otherwise differ and the pin would be skipped).
	foreach ( array( 'https://rebind.attacker.example./x.png', 'https://cdn.example.com../x.png', 'https://93.184.216.34./a.png', 'https://localhost./a.png' ) as $url ) {
		$r = bt_mcp_media_validate_url( $url );
		ok( 'bt_mcp_bad_url' === err_code( $r ), 'url: trailing-dot host refused ' . $url, err_code( $r ) );
	}
	$ran = false;
	$out = bt_mcp_media_pinned( static function () use ( &$ran ) { $ran = true; return 'done'; }, 'https://93.184.216.34/x.png' );
	ok( $ran && 'done' === $out, 'pin: wrapper runs the request and returns its result (IP literal)' );

	// Orphan cleanup: upload succeeds, the field write is refused -> attachment removed, id reported.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ), 'content-type' => 'image/png' ) ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'image/png' ), 'body' => PNG_BYTES ) );
	$GLOBALS['deny_ids']   = array( 500 );
	$GLOBALS['allow_delete_ids'] = array( 500 );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/photo.png', 'alt_text' => 'Alt text' ) );
	ok( is_wp_error( $r ) && 'bt_mcp_forbidden' === err_code( $r ), 'orphan: the field-write error is still returned' );
	$data = is_wp_error( $r ) ? $r->get_error_data() : array();
	ok( 500 === ( $data['attachment_id'] ?? 0 ), 'orphan: error carries the attachment id' );
	ok( true === ( $data['orphan_removed'] ?? false ) && ! isset( $GLOBALS['posts'][500] ), 'orphan: the new attachment was removed' );
}

function https_ok( $headers = array(), $code = 200 ) {
	return array( 'response' => array( 'code' => $code ), 'headers' => $headers );
}

function test_from_url() {
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ), 'content-type' => 'image/png' ) ) );
	$GLOBALS['get_queue']  = array( https_ok( array( 'content-type' => 'image/png' ) ) + array( 'body' => PNG_BYTES ) );
	// body is only honoured by the get stub; re-push with body key
	$GLOBALS['get_queue'] = array(
		array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'image/png' ), 'body' => PNG_BYTES ),
	);

	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/photo.png', 'alt_text' => 'Alt text' ) );
	ok( ! is_wp_error( $r ), 'from_url: upload succeeds', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( isset( $r['uploaded'] ) && true === $r['uploaded'], 'from_url: uploaded flag' );
	ok( 500 === $r['id'], 'from_url: attachment id returned' );
	ok( 'photo.png' === $GLOBALS['sideloads'][0]['name'], 'from_url: filename from URL basename', $GLOBALS['sideloads'][0]['name'] );
	ok( (int) strlen( PNG_BYTES ) === (int) $r['bytes'], 'from_url: byte count reported' );
	ok( 'Alt text' === $GLOBALS['meta'][500]['_wp_attachment_image_alt'], 'from_url: alt text written' );
	ok( isset( $r['source_url'] ) && 'https://93.184.216.34/photo.png' === $r['source_url'], 'from_url: source_url returned' );
	ok( 0 === (int) $r['redirects'], 'from_url: zero redirects' );

	// Temporary file cleaned up after sideload.
	$leftovers = array_filter( $GLOBALS['temp_files'], 'file_exists' );
	ok( empty( $leftovers ), 'from_url: temp file removed', implode( ',', $leftovers ) );

	// Declared oversize refused without a body request.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => 999999 ) ) );
	$GLOBALS['get_queue']  = array();
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/big.png' ) );
	ok( 'bt_mcp_declared_oversize' === err_code( $r ) && 413 === err_status( $r ), 'from_url: declared oversize refused 413', err_code( $r ) );
	$gets = array_filter( $GLOBALS['requests'], function ( $q ) { return 'get' === $q['method']; } );
	ok( empty( $gets ), 'from_url: no body requested when oversize is declared' );
	ok( empty( $GLOBALS['sideloads'] ), 'from_url: nothing stored on refusal' );

	// Caller cannot raise the ceiling.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => 5000 ) ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/big.png', 'max_bytes' => 500000 ) );
	ok( 'bt_mcp_declared_oversize' === err_code( $r ), 'from_url: max_bytes cannot exceed the site limit', err_code( $r ) );

	// Undeclared oversize: no content-length, body over the limit.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array() ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => str_repeat( 'A', 5000 ) ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/big.bin' ) );
	ok( 'bt_mcp_too_large' === err_code( $r ) && 413 === err_status( $r ), 'from_url: undeclared oversize refused after download', err_code( $r ) );
	ok( empty( $GLOBALS['sideloads'] ), 'from_url: oversize body not stored' );

	// Redirect to loopback refused, and never fetched.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'location' => 'https://127.0.0.1/secret.png' ), 302 ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/x.png' ) );
	ok( 'bt_mcp_private_address' === err_code( $r ), 'from_url: redirect to 127.0.0.1 refused', err_code( $r ) );
	ok( false !== strpos( $r->get_error_message(), 'Redirect target refused' ), 'from_url: refusal names the redirect' );
	$to_private = array_filter( $GLOBALS['requests'], function ( $q ) { return false !== strpos( $q['url'], '127.0.0.1' ); } );
	ok( empty( $to_private ), 'from_url: no request was made to the private redirect target' );

	// Redirect to a public host is followed, hop validated.
	reset_state();
	$GLOBALS['head_queue'] = array(
		https_ok( array( 'location' => '/moved.png' ), 301 ),
		https_ok( array( 'content-length' => strlen( PNG_BYTES ) ), 200 ),
	);
	$GLOBALS['get_queue'] = array(
		array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => PNG_BYTES ),
	);
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/start' ) );
	ok( ! is_wp_error( $r ), 'from_url: one redirect followed', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 1 === (int) $r['redirects'], 'from_url: redirect count reported' );
	ok( 'https://93.184.216.34/moved.png' === $r['source_url'], 'from_url: relative redirect resolved and reported', $r['source_url'] ?? '' );
	ok( 'moved.png' === $GLOBALS['sideloads'][0]['name'], 'from_url: filename comes from the final URL' );

	// Too many redirects.
	reset_state();
	$GLOBALS['head_queue'] = array(
		https_ok( array( 'location' => '/1.png' ), 302 ),
		https_ok( array( 'location' => '/2.png' ), 302 ),
		https_ok( array( 'location' => '/3.png' ), 302 ),
		https_ok( array( 'location' => '/4.png' ), 302 ),
	);
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/0.png' ) );
	ok( 'bt_mcp_too_many_redirects' === err_code( $r ), 'from_url: redirect loop capped', err_code( $r ) );

	// .php filename refused.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ) ) ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => PNG_BYTES ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/shell.php' ) );
	ok( 'bt_mcp_bad_mime' === err_code( $r ), 'from_url: .php filename refused', err_code( $r ) );
	ok( empty( $GLOBALS['sideloads'] ), 'from_url: .php never stored' );

	// PHP bytes renamed .png refused by the image check.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => 20 ) ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '<?php echo 1; ?>' ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/disguised.png' ) );
	ok( 'bt_mcp_bad_mime' === err_code( $r ), 'from_url: php bytes named .png refused', err_code( $r ) );

	// Empty body.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array() ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '' ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/empty.png' ) );
	ok( 'bt_mcp_empty_body' === err_code( $r ), 'from_url: empty body refused', err_code( $r ) );

	// HTTP error.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array(), 404 ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/missing.png' ) );
	ok( 'bt_mcp_http_error' === err_code( $r ), 'from_url: 404 refused', err_code( $r ) );

	// Argument and capability gates.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/a.png', 'convert_to' => 'webp' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'from_url: unknown arg refused by name', err_code( $r ) );
	ok( false !== strpos( $r->get_error_message(), 'max_bytes' ), 'from_url: error lists accepted args' );

	$r = bt_mcp_handle_wp_upload_media_from_url( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'from_url: missing url refused' );

	$GLOBALS['caps'] = array( 'edit_posts' );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/a.png' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'from_url: upload_files required' );

	$GLOBALS['caps']       = array( '*' );
	$GLOBALS['gate_deny']  = array( 'wp_upload_media_from_url' );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/a.png' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'from_url: gate 1 denial propagates' );

	// post_id parent needs edit_post.
	reset_state();
	$GLOBALS['deny_ids'] = array( 10 );
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ) ) ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/a.png', 'post_id' => 10 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'from_url: parent post needs edit_post', err_code( $r ) );
}

function test_base64() {
	reset_state();
	$r = bt_mcp_handle_wp_upload_media(
		array(
			'filename'       => 'photo.png',
			'content_base64' => base64_encode( PNG_BYTES ),
			'title'          => 'Photo',
			'caption'        => 'A cap',
			'alt_text'       => 'A alt',
		)
	);
	ok( ! is_wp_error( $r ), 'base64: upload succeeds', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 'base64' === $r['source'], 'base64: source reported' );
	ok( (int) strlen( PNG_BYTES ) === (int) $r['bytes'], 'base64: byte count' );
	ok( 'Photo' === $GLOBALS['posts'][500]->post_title, 'base64: title written' );
	ok( 'A cap' === $GLOBALS['posts'][500]->post_excerpt, 'base64: caption written' );
	ok( 'A alt' === $GLOBALS['meta'][500]['_wp_attachment_image_alt'], 'base64: alt written' );
	ok( isset( $r['saved_fields']['alt_text'] ), 'base64: saved_fields read back' );

	$leftover = array_filter( $GLOBALS['temp_files'], 'file_exists' );
	ok( empty( $leftover ), 'base64: temp file removed' );

	// data: URI prefix.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media(
		array( 'filename' => 'p2.png', 'content_base64' => 'data:image/png;base64,' . base64_encode( PNG_BYTES ) )
	);
	ok( ! is_wp_error( $r ), 'base64: data URI accepted', is_wp_error( $r ) ? $r->get_error_message() : '' );

	// Bad base64.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'x.png', 'content_base64' => '!!!not base64!!!' ) );
	ok( 'bt_mcp_bad_bytes' === err_code( $r ), 'base64: invalid payload refused' );

	// Oversize refused before decoding.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'big.png', 'content_base64' => str_repeat( 'A', 20000 ) ) );
	ok( 'bt_mcp_declared_oversize' === err_code( $r ) && 413 === err_status( $r ), 'base64: oversize refused before decode', err_code( $r ) );

	// .php filename.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'shell.php', 'content_base64' => base64_encode( PNG_BYTES ) ) );
	ok( 'bt_mcp_bad_mime' === err_code( $r ), 'base64: .php filename refused' );

	// Missing args.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'content_base64' => base64_encode( PNG_BYTES ) ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'base64: filename required' );
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'a.png' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'base64: bytes required' );

	// Unknown arg (royal image options are not in this contract).
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'a.png', 'content_base64' => base64_encode( PNG_BYTES ), 'if_exists' => 'reuse' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'base64: if_exists refused by name' );

	// Parent post must exist.
	reset_state();
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'a.png', 'content_base64' => base64_encode( PNG_BYTES ), 'post_id' => 999 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'base64: unknown parent refused' );

	// Capability.
	reset_state();
	$GLOBALS['caps'] = array( 'read' );
	$r = bt_mcp_handle_wp_upload_media( array( 'filename' => 'a.png', 'content_base64' => base64_encode( PNG_BYTES ) ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'base64: upload_files required' );
}

function test_featured() {
	reset_state();
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 20 ) );
	ok( ! is_wp_error( $r ), 'featured: media_id path succeeds', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 20 === (int) get_post_thumbnail_id( 10 ), 'featured: thumbnail stored' );
	ok( true === $r['saved_fields']['thumbnail_matches_requested'], 'featured: read-back matches' );

	// media_id 0 removes.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 0 ) );
	ok( ! is_wp_error( $r ) && true === $r['removed'], 'featured: 0 removes' );
	ok( 0 === (int) get_post_thumbnail_id( 10 ), 'featured: thumbnail cleared' );

	// Conflict.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 20, 'image_url' => 'https://93.184.216.34/a.png' ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'featured: both inputs refused' );

	// Neither.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10 ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'featured: neither input refused' );

	// Post type without thumbnails.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 13, 'media_id' => 20 ) );
	ok( 'bt_mcp_unsupported_feature' === err_code( $r ), 'featured: wp_block refused', err_code( $r ) );

	// Attachment as target.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 20, 'media_id' => 20 ) );
	ok( 'bt_mcp_bad_target' === err_code( $r ), 'featured: attachment target refused' );

	// Non-image media.
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 21 ) );
	ok( 'bt_mcp_not_image' === err_code( $r ), 'featured: pdf refused as featured image' );

	// Object-level denial on the post.
	$GLOBALS['deny_ids'] = array( 12 );
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 12, 'media_id' => 20 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'featured: uneditable post refused' );

	// Alt text needs edit_post on the attachment.
	$GLOBALS['deny_ids'] = array( 20 );
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 20, 'alt_text' => 'New' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'featured: alt text needs edit_post on the attachment', err_code( $r ) );

	// image_url path without upload_files.
	$GLOBALS['deny_ids'] = array();
	$GLOBALS['caps']     = array( 'edit_posts', 'edit_post' );
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'image_url' => 'https://93.184.216.34/a.png' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'featured: image_url path needs upload_files' );

	// image_url path imports and sets.
	reset_state();
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ) ) ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => PNG_BYTES ) );
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'image_url' => 'https://93.184.216.34/f.png', 'alt_text' => 'Imported' ) );
	ok( ! is_wp_error( $r ), 'featured: image_url imported', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 500 === (int) $r['media_id'] && 500 === (int) get_post_thumbnail_id( 10 ), 'featured: imported image set as thumbnail' );
	ok( 'Imported' === $GLOBALS['meta'][500]['_wp_attachment_image_alt'], 'featured: alt written on import' );

	// A filter that silently drops the thumbnail is visible in the read-back.
	reset_state();
	$GLOBALS['block_thumbnail'] = true;
	$r = bt_mcp_handle_wp_set_featured_image( array( 'post_id' => 10, 'media_id' => 20 ) );
	ok( false === $r['saved_fields']['thumbnail_matches_requested'], 'featured: silent drop reported', var_export( $r['saved_fields'], true ) );
}

function test_reads() {
	reset_state();
	$r = bt_mcp_handle_wp_get_media( array( 'id' => 20 ) );
	ok( ! is_wp_error( $r ), 'get: ok', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 20 === $r['id'] && 'image/png' === $r['mime'], 'get: id and mime' );
	ok( 400 === $r['width'] && 300 === $r['height'], 'get: dimensions from metadata' );
	ok( isset( $r['sizes']['thumbnail'] ), 'get: size map exposed' );
	ok( 10 === $r['parent'], 'get: parent is the fixture post_parent', var_export( $r['parent'], true ) );
	ok( isset( $r['metadata'] ), 'get: raw metadata included' );

	$r = bt_mcp_handle_wp_get_media( array( 'media_id' => 20 ) );
	ok( ! is_wp_error( $r ) && 20 === $r['id'], 'get: media_id alias accepted' );

	$r = bt_mcp_handle_wp_get_media( array( 'id' => 10 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'get: non-attachment refused' );

	$r = bt_mcp_handle_wp_get_media( array( 'id' => 22 ) );
	ok( 'bt_mcp_attachment_trashed' === err_code( $r ), 'get: trashed attachment refused' );

	$r = bt_mcp_handle_wp_get_media( array() );
	ok( 'bt_mcp_missing_id' === err_code( $r ), 'get: missing id' );

	$r = bt_mcp_handle_wp_get_media( array( 'id' => 20, 'fields' => 'all' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'get: unknown arg refused' );

	$GLOBALS['deny_ids'] = array( 20 );
	$r = bt_mcp_handle_wp_get_media( array( 'id' => 20 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'get: read_post required' );

	// list
	reset_state();
	$r = bt_mcp_handle_wp_list_media( array() );
	ok( ! is_wp_error( $r ), 'list: ok' );
	ok( 2 === $r['count'], 'list: two live attachments', (string) $r['count'] );
	ok( 20 === $r['per_page'], 'list: default per_page 20' );
	ok( 1 === $r['total_pages'] || 0 === $r['total_pages'], 'list: paging reported' );

	$r = bt_mcp_handle_wp_list_media( array( 'per_page' => 500 ) );
	ok( 100 === $r['per_page'], 'list: per_page clamped to 100' );

	$r = bt_mcp_handle_wp_list_media( array( 'mime_type' => 'application/pdf' ) );
	ok( 1 === $r['count'] && 21 === $r['media'][0]['id'], 'list: mime filter' );

	$r = bt_mcp_handle_wp_list_media( array( 'media_type' => 'image' ) );
	ok( 1 === $r['count'], 'list: media_type filter', (string) $r['count'] );

	$r = bt_mcp_handle_wp_list_media( array( 'media_type' => 'nonsense' ) );
	ok( 'bt_mcp_bad_media_type' === err_code( $r ), 'list: bad media_type refused' );

	$r = bt_mcp_handle_wp_list_media( array( 'orderby' => 'rand' ) );
	ok( 'bt_mcp_bad_orderby' === err_code( $r ), 'list: bad orderby refused' );

	$r = bt_mcp_handle_wp_list_media( array( 'order' => 'sideways' ) );
	ok( 'bt_mcp_bad_order' === err_code( $r ), 'list: bad order refused' );

	$r = bt_mcp_handle_wp_list_media( array( 'per_page' => 1000, 's' => 'Hero' ) );
	ok( 1 === $r['count'], 'list: search filter' );

	$r = bt_mcp_handle_wp_list_media( array( 'no_such_arg' => 1 ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'list: unknown arg refused' );

	$GLOBALS['deny_ids'] = array( 20, 21 );
	$r = bt_mcp_handle_wp_list_media( array() );
	ok( 0 === $r['count'] && 2 === $r['total'], 'list: unreadable rows filtered but counted in total' );

	// count
	reset_state();
	$r = bt_mcp_handle_wp_count_media( array() );
	ok( ! is_wp_error( $r ) && 7 === $r['total'], 'count: total sums non-trash buckets', var_export( $r['total'] ?? null, true ) );
	ok( 1 === $r['trashed'], 'count: trashed reported separately' );
	ok( 5 === $r['by_type']['image'], 'count: by_type image roll-up' );
	ok( 1 === $r['by_type']['application'], 'count: by_type application' );

	$r = bt_mcp_handle_wp_count_media( array( 'mime_type' => 'image/png' ) );
	ok( 3 === $r['total'], 'count: mime filter' );

	$r = bt_mcp_handle_wp_count_media( array( 'mime' => 'image/png' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'count: unknown arg refused' );
}

function test_writes() {
	reset_state();
	$hard = 'C:\\temp\\café "quoted"';
	$r = bt_mcp_handle_wp_update_media(
		array( 'id' => 20, 'title' => 'New title', 'caption' => 'New cap', 'alt_text' => $hard, 'description' => '<p>Body</p>' )
	);
	ok( ! is_wp_error( $r ), 'update: ok', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 'New title' === $GLOBALS['posts'][20]->post_title, 'update: title written' );
	ok( 'New cap' === $GLOBALS['posts'][20]->post_excerpt, 'update: caption written' );
	ok( $hard === $GLOBALS['meta'][20]['_wp_attachment_image_alt'], 'update: backslashes and quotes survive', var_export( $GLOBALS['meta'][20]['_wp_attachment_image_alt'], true ) );
	ok( '<p>Body</p>' === $GLOBALS['posts'][20]->post_content, 'update: description written' );
	ok( 'New title' === $r['saved_fields']['title'], 'update: saved_fields title read-back' );

	// Empty title keeps the generated one.
	$before = $GLOBALS['posts'][20]->post_title;
	$r = bt_mcp_handle_wp_update_media( array( 'id' => 20, 'title' => '' ) );
	ok( ! is_wp_error( $r ) && $before === $GLOBALS['posts'][20]->post_title, 'update: empty title ignored' );

	// Empty caption clears.
	$r = bt_mcp_handle_wp_update_media( array( 'id' => 20, 'caption' => '' ) );
	ok( '' === $GLOBALS['posts'][20]->post_excerpt, 'update: empty caption clears' );

	$r = bt_mcp_handle_wp_update_media( array( 'id' => 20 ) );
	ok( 'bt_mcp_no_fields' === err_code( $r ), 'update: no fields refused' );

	$r = bt_mcp_handle_wp_update_media( array( 'id' => 21, 'alt_text' => 'x' ) );
	ok( ! is_wp_error( $r ), 'update: pdf attachment still writable' );

	$GLOBALS['deny_ids'] = array( 20 );
	$r = bt_mcp_handle_wp_update_media( array( 'id' => 20, 'title' => 'x' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'update: edit_post required' );

	// delete: trash first
	reset_state();
	$GLOBALS['meta'][10]['_thumbnail_id'] = '20';
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20 ) );
	ok( ! is_wp_error( $r ), 'delete: trash ok', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( false === $r['deleted'] && true === $r['trashed'], 'delete: trash reported as trashed, not deleted' );
	ok( 'trash' === $GLOBALS['posts'][20]->post_status, 'delete: status is trash' );
	ok( array( 10 ) === $r['featured_on'], 'delete: featured_on lists the post', var_export( $r['featured_on'], true ) );

	// delete: force
	reset_state();
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20, 'force' => true ) );
	ok( ! is_wp_error( $r ) && true === $r['deleted'], 'delete: force reports deleted' );
	ok( ! isset( $GLOBALS['posts'][20] ), 'delete: row gone' );

	$GLOBALS['deny_ids'] = array( 21 );
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 21 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'delete: delete_post required' );

	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20, 'permanent' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'delete: unknown arg refused' );

	// edit_image
	reset_state();
	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'rotate', 'angle' => 90 ) );
	ok( ! is_wp_error( $r ), 'edit: rotate ok', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( 90 === $r['applied']['angle'], 'edit: applied angle reported' );
	ok( isset( $GLOBALS['meta_updated'] ) && in_array( 20, $GLOBALS['meta_updated'], true ), 'edit: metadata regenerated and stored' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'rotate', 'angle' => 45 ) );
	ok( 'bt_mcp_bad_angle' === err_code( $r ), 'edit: 45 degrees refused' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'flip' ) );
	ok( 'bt_mcp_no_op' === err_code( $r ), 'edit: flip with no axis refused' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'flip', 'horizontal' => true ) );
	ok( ! is_wp_error( $r ) && true === $r['applied']['horizontal'] && false === $r['applied']['vertical'], 'edit: horizontal-only flip passes one axis', var_export( $r['applied'] ?? null, true ) );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'resize', 'width' => 9000, 'height' => 100 ) );
	ok( 'bt_mcp_dimension_too_large' === err_code( $r ), 'edit: resize over the cap refused 413' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'crop', 'x' => 350, 'y' => 0, 'width' => 100, 'height' => 100 ) );
	ok( 'bt_mcp_invalid_crop' === err_code( $r ), 'edit: out-of-bounds crop refused' );
	ok( false !== strpos( $r->get_error_message(), '400x300' ), 'edit: refusal names the current size' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'crop', 'x' => 10, 'y' => 10, 'width' => 100, 'height' => 100 ) );
	ok( ! is_wp_error( $r ), 'edit: in-bounds crop ok' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 21, 'operation' => 'rotate' ) );
	ok( 'bt_mcp_not_image' === err_code( $r ), 'edit: pdf refused' );

	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'sharpen' ) );
	ok( 'bt_mcp_bad_operation' === err_code( $r ), 'edit: unknown operation refused' );

	// The editor failing must not reach save().
	reset_state();
	$GLOBALS['files'][20] = '/tmp/wp/uploads/missing.png';
	unlink( $GLOBALS['files'][20] );
	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'rotate' ) );
	ok( 'bt_mcp_missing_file' === err_code( $r ) || 'bt_mcp_editor_unavailable' === err_code( $r ), 'edit: missing original file refused', err_code( $r ) );

	reset_state();
	$GLOBALS['editor_fail_op'] = true;
	$r = bt_mcp_handle_wp_edit_media_image( array( 'id' => 20, 'operation' => 'rotate' ) );
	ok( 'bt_mcp_edit_failed' === err_code( $r ), 'edit: a failed editor op is reported, not saved', err_code( $r ) );
	$saved_calls = array_filter( $GLOBALS['editor']->calls, function ( $c ) { return 'save' === $c[0]; } );
	ok( empty( $saved_calls ), 'edit: save() not reached after a failed operation' );

	// regenerate
	reset_state();
	$r = bt_mcp_handle_wp_regenerate_media_sizes( array( 'ids' => array( 20, 21, 22, 999 ) ) );
	ok( ! is_wp_error( $r ), 'regen: ok', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( array( 20 ) === $r['regenerated'], 'regen: only the live image regenerated', var_export( $r['regenerated'], true ) );
	ok( 'trashed' === ( $r['reasons']['22'] ?? '' ), 'regen: trashed attachment skipped with a reason', var_export( $r['reasons'], true ) );
	ok( 'not_image' === $r['reasons']['21'], 'regen: pdf reason' );
	ok( 'not_found' === $r['reasons']['999'], 'regen: missing id reason' );
	ok( 4 === $r['requested'], 'regen: requested count' );

	$r = bt_mcp_handle_wp_regenerate_media_sizes( array( 'ids' => array_fill( 0, 51, 20 ) ) );
	ok( 'bt_mcp_batch_too_large' === err_code( $r ), 'regen: batch cap enforced' );

	$r = bt_mcp_handle_wp_regenerate_media_sizes( array( 'ids' => 'nope' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'regen: ids must be an array' );

	$GLOBALS['deny_ids'] = array( 20 );
	$r = bt_mcp_handle_wp_regenerate_media_sizes( array( 'ids' => array( 20 ) ) );
	ok( 'forbidden' === $r['reasons']['20'], 'regen: per-id edit_post denial reported' );
}


/* -------------------------------------------- M-4: SSRF pin fails closed */

function test_pin_failclosed() {
	reset_state();
	bt_mcp_media_pin_store( 'pin.example.test', array( '93.184.216.34' ) );
	$url = 'https://pin.example.test/a.png';
	$req = static function () use ( $url ) {
		return bt_harness_http( 'head', $url, array(), array( https_ok( array() ) ) );
	};

	// cURL transport: the hook fires, CURLOPT_RESOLVE is set, the response is kept.
	$r = bt_mcp_media_pinned( $req, $url );
	ok( is_array( $r ) && 200 === wp_remote_retrieve_response_code( $r ), 'M-4 pin: cURL response kept when the pin fired', err_code( $r ) );
	ok( ! empty( bt_mcp_media_pin_applied()['pin.example.test'] ), 'M-4 pin: applied flag recorded for the host' );
	ok( empty( $GLOBALS['curl_hooks'] ), 'M-4 pin: http_api_curl hook removed afterwards' );

	// Non-cURL transport: the request completes without the hook -> discarded.
	$GLOBALS['transport'] = 'streams';
	$r = bt_mcp_media_pinned( $req, $url );
	ok( 'bt_mcp_ssrf_unpinnable' === err_code( $r ) && 503 === err_status( $r ), 'M-4 pin: response without pin refused (non-cURL transport)', err_code( $r ) );
	ok( empty( bt_mcp_media_pin_applied() ), 'M-4 pin: applied flag reset per call' );

	// Hook fires but the host was never validated/pinned -> refused.
	$GLOBALS['transport'] = 'curl';
	$other = 'https://unpinned.example.test/a.png';
	$r = bt_mcp_media_pinned( static function () use ( $other ) { return bt_harness_http( 'head', $other, array(), array( https_ok( array() ) ) ); }, $other );
	ok( 'bt_mcp_ssrf_unpinnable' === err_code( $r ), 'M-4 pin: host with no stored pin refused', err_code( $r ) );

	// A transport error passes through untouched (nothing was received).
	$r = bt_mcp_media_pinned( static function () { return new WP_Error( 'http_request_failed', 'x' ); }, $url );
	ok( 'http_request_failed' === err_code( $r ), 'M-4 pin: transport error passed through', err_code( $r ) );

	// Proxy configured -> refused BEFORE the request runs.
	$GLOBALS['proxy'] = true;
	$ran = false;
	$r = bt_mcp_media_pinned( static function () use ( &$ran ) { $ran = true; return https_ok( array() ); }, $url );
	ok( 'bt_mcp_ssrf_unpinnable' === err_code( $r ) && ! $ran, 'M-4 pin: proxy refused before any request', err_code( $r ) );
	ok( false !== strpos( $r->get_error_message(), 'proxy' ), 'M-4 pin: refusal names the proxy' );
	$ran = false;
	$r = bt_mcp_media_pinned( static function () use ( &$ran ) { $ran = true; return https_ok( array() ); }, 'https://93.184.216.34/a.png' );
	ok( 'bt_mcp_ssrf_unpinnable' === err_code( $r ) && ! $ran, 'M-4 pin: proxy refused for IP literals too', err_code( $r ) );
	$GLOBALS['proxy'] = false;

	// IP literal on a non-cURL transport: no DNS step, nothing to pin -> kept.
	$GLOBALS['transport'] = 'streams';
	$r = bt_mcp_media_pinned( static function () { return https_ok( array() ); }, 'https://93.184.216.34/a.png' );
	ok( is_array( $r ), 'M-4 pin: IP literal needs no DNS pin', err_code( $r ) );

	// Precheck passes on a cURL-capable runtime.
	ok( true === bt_mcp_media_pin_possible( $url ), 'M-4 pin: precheck passes with cURL + CURLOPT_RESOLVE and no proxy' );

	// End to end through the REAL handler (IP literal: the harness has no DNS).
	// Proxy configured -> the probe's refusal propagates (not soft-passed),
	// no request of any kind is made, nothing is stored.
	reset_state();
	$GLOBALS['proxy'] = true;
	$GLOBALS['head_queue'] = array( https_ok( array( 'content-length' => strlen( PNG_BYTES ) ) ) );
	$GLOBALS['get_queue']  = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => PNG_BYTES ) );
	$r = bt_mcp_handle_wp_upload_media_from_url( array( 'url' => 'https://93.184.216.34/photo.png' ) );
	ok( 'bt_mcp_ssrf_unpinnable' === err_code( $r ) && 503 === err_status( $r ), 'M-4 e2e: handler refuses when a proxy is configured', err_code( $r ) );
	ok( empty( $GLOBALS['requests'] ), 'M-4 e2e: zero HTTP requests made (HEAD refusal not soft-passed into a GET)' );
	ok( empty( $GLOBALS['sideloads'] ), 'M-4 e2e: nothing stored' );
	$leftovers = array_filter( $GLOBALS['temp_files'], 'file_exists' );
	ok( empty( $leftovers ), 'M-4 e2e: no temp file left', implode( ',', $leftovers ) );
}

/* F-1: MEDIA_TRASH false (core default): a non-forced delete is permanent. */
function test_media_trash_off() {
	reset_state();
	ok( ! bt_mcp_media_trash_enabled(), 'trash-off: helper reads MEDIA_TRASH false' );
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20 ) );
	ok( ! is_wp_error( $r ), 'trash-off: delete runs (Smart Mode parks it under U3 first)', is_wp_error( $r ) ? $r->get_error_message() : '' );
	ok( ! isset( $GLOBALS['posts'][20] ), 'trash-off: core deleted the attachment for good' );
	ok( true === $r['deleted'] && false === $r['trashed'] && true === $r['permanent'], 'trash-off: reported permanent, not trashed' );
	ok( false === $r['force'] && isset( $r['note'] ) && false !== strpos( $r['note'], 'MEDIA_TRASH' ), 'trash-off: note names MEDIA_TRASH' );
	reset_state();
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20, 'force' => true ) );
	ok( ! is_wp_error( $r ) && true === $r['permanent'] && ! isset( $r['note'] ), 'trash-off: force delete reported permanent without the trash note' );
}

/* F-4: EMPTY_TRASH_DAYS 0: the trash path refuses instead of deleting. */
function test_media_trash_disabled() {
	reset_state();
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20 ) );
	ok( 'bt_mcp_trash_disabled' === err_code( $r ), 'trash-disabled: non-forced delete refused' );
	ok( isset( $GLOBALS['posts'][20] ) && 'trash' !== $GLOBALS['posts'][20]->post_status, 'trash-disabled: attachment untouched' );
	ok( is_wp_error( $r ) && false !== strpos( $r->get_error_message(), 'force=true' ), 'trash-disabled: refusal names force=true' );
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20, 'force' => false ) );
	ok( 'bt_mcp_trash_disabled' === err_code( $r ), 'trash-disabled: explicit force false refused' );
	$r = bt_mcp_handle_wp_delete_media( array( 'id' => 20, 'force' => true ) );
	ok( ! is_wp_error( $r ) && true === $r['permanent'] && ! isset( $GLOBALS['posts'][20] ), 'trash-disabled: force delete still works' );
}
