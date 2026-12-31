<?php
/**
 * BT-MCP REST escape-hatch handlers (3 tools, 1 dangerous).
 *
 * Borrow: easy-mcp-ai includes/tools/rest/class-rest-read.php,
 * class-rest-routes.php and class-rest-write.php (GPLv2+) as base: route
 * allowlisting, POST/PUT/PATCH write methods, in-process dispatch so the
 * route's own permission callback decides, and the refusal to change the
 * site address (url) or admin email (email) through the settings route.
 *
 * Rewritten, not copied: no BT-MCP route wrapper, no change-recorder and no
 * vendor config. Reads reach the /wp/v2 namespace; writes reach only the short
 * allowlist in bt_mcp_rest_write_allowlist(). The route string is validated
 * before dispatch, params are capped and key-checked, and a write is read back
 * through the same route to report what actually persisted.
 * wp_rest_write stays dangerous: BT_MCP_Capabilities::check_call() pins it to
 * the designated admin user. DELETE is accepted but needs confirm=true.
 *
 * Danger: any POST/PUT/PATCH/DELETE here is a real change; a POST can delete
 * or uninstall on some routes. Reads still honor core caps, so /wp/v2/users
 * and /wp/v2/settings fail for a caller without list_users/manage_options.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_REST_MAX_PARAMS' ) ) {
	define( 'BT_MCP_REST_MAX_PARAMS', 100 );
}
if ( ! defined( 'BT_MCP_REST_MAX_ROUTES' ) ) {
	define( 'BT_MCP_REST_MAX_ROUTES', 500 );
}
if ( ! defined( 'BT_MCP_REST_MAX_DEPTH' ) ) {
	define( 'BT_MCP_REST_MAX_DEPTH', 4 );
}

/**
 * Validate and normalize a REST route path.
 *
 * @param mixed $raw Route argument.
 * @return string|WP_Error
 */
function bt_mcp_rest_route( $raw ) {
	if ( ! is_scalar( $raw ) || '' === trim( (string) $raw ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'route (e.g. /wp/v2/posts) is required.', array( 'status' => 400 ) );
	}
	$route = '/' . ltrim( trim( (string) $raw ), '/' );
	if ( strlen( $route ) > 300 ) {
		return new WP_Error( 'bt_mcp_bad_route', 'route is longer than 300 characters.', array( 'status' => 400 ) );
	}
	if ( false !== strpos( $route, '..' ) || false !== strpos( $route, '//' ) || false !== strpos( $route, '?' ) ) {
		return new WP_Error( 'bt_mcp_bad_route', 'route must be a plain path: no "..", "//" or query string.', array( 'status' => 400 ) );
	}
	if ( ! preg_match( '#^/[A-Za-z0-9_\-./]+$#', $route ) ) {
		return new WP_Error( 'bt_mcp_bad_route', 'route may contain only letters, digits, dash, underscore, dot and slash.', array( 'status' => 400 ) );
	}
	if ( 0 !== strpos( $route, '/wp/v2/' ) && '/wp/v2' !== $route ) {
		return new WP_Error( 'bt_mcp_route_refused', 'Only the /wp/v2 namespace is reachable through this tool.', array( 'status' => 403 ) );
	}
	return $route;
}

/**
 * Validate a params object: array, capped, key-checked, bounded depth.
 *
 * @param mixed $params Raw params.
 * @return array|WP_Error
 */
function bt_mcp_rest_params( $params ) {
	if ( null === $params ) {
		return array();
	}
	if ( ! is_array( $params ) ) {
		return new WP_Error( 'bt_mcp_bad_params', 'params/body must be an object.', array( 'status' => 400 ) );
	}
	if ( count( $params ) > BT_MCP_REST_MAX_PARAMS ) {
		return new WP_Error( 'bt_mcp_too_many_params', 'params carries more than ' . BT_MCP_REST_MAX_PARAMS . ' keys.', array( 'status' => 413 ) );
	}
	$out = array();
	foreach ( $params as $key => $value ) {
		if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $key ) ) {
			return new WP_Error( 'bt_mcp_bad_params', 'Param keys must be 1-64 characters of letters, digits, dot, dash or underscore.', array( 'status' => 400 ) );
		}
		if ( bt_mcp_rest_depth( $value ) > BT_MCP_REST_MAX_DEPTH ) {
			return new WP_Error( 'bt_mcp_bad_params', 'Param "' . $key . '" nests deeper than ' . BT_MCP_REST_MAX_DEPTH . ' levels.', array( 'status' => 400 ) );
		}
		$out[ $key ] = $value;
	}
	return $out;
}

/**
 * Maximum nesting depth of a value.
 *
 * @param mixed $value Value.
 * @param int   $depth Current depth.
 * @return int
 */
function bt_mcp_rest_depth( $value, $depth = 1 ) {
	if ( ! is_array( $value ) ) {
		return $depth;
	}
	$max = $depth;
	foreach ( $value as $child ) {
		$max = max( $max, bt_mcp_rest_depth( $child, $depth + 1 ) );
	}
	return $max;
}

/**
 * Refuse the routes that mint, list or rotate credentials.
 *
 * /wp/v2/users/<id>/application-passwords returns a plaintext password on POST
 * — a long-lived credential that would bypass the dangerous-tool pin this
 * plugin puts on every admin write. wp_rest_write is pinned to the admin user,
 * and wp_rest_read only needs edit_posts, so neither may reach these routes.
 *
 * @param string $route Validated route.
 * @return WP_Error|null
 */
function bt_mcp_rest_credential_guard( $route ) {
	// WordPress matches REST routes case-insensitively, so compare lower-case.
	if ( false !== strpos( strtolower( (string) $route ), 'application-passwords' ) ) {
		return new WP_Error(
			'bt_mcp_credential_refused',
			'Application-password routes are refused: they issue or reveal credentials that bypass the dangerous-tool pin. Use wp-admin -> Users -> Application Passwords.',
			array( 'status' => 403 )
		);
	}
	return null;
}

/**
 * Whether a validated REST route targets the users collection.
 *
 * @param string $route Validated route.
 * @return bool
 */
function bt_mcp_rest_users_route( $route ) {
	$segments = explode( '/', ltrim( strtolower( (string) $route ), '/' ) );
	return isset( $segments[2] ) && 'users' === $segments[2];
}

/**
 * Allowlist for wp_rest_write: the collections an agent may write through the
 * escape hatch. Everything else (users, plugins, themes, settings, block
 * directory, application passwords, any CPT or third-party route) has a
 * dedicated guarded tool or is refused. Compared lower-case: core routes
 * match case-insensitively.
 *
 * @return string[]
 */
function bt_mcp_rest_write_allowlist() {
	return array( 'posts', 'pages', 'media', 'categories', 'tags', 'comments', 'taxonomies' );
}

/**
 * Check a write route against the hard-deny prefixes and the allowlist.
 *
 * @param string $route Validated route.
 * @return WP_Error|null
 */
function bt_mcp_rest_write_route_guard( $route ) {
	$lower    = strtolower( rtrim( (string) $route, '/' ) );
	$segments = explode( '/', ltrim( $lower, '/' ) );
	$resource = isset( $segments[2] ) ? $segments[2] : '';
	foreach ( array( 'users', 'plugins', 'themes', 'settings', 'application-passwords', 'block-directory' ) as $denied ) {
		if ( in_array( $denied, $segments, true ) ) {
			return new WP_Error(
				'bt_mcp_route_refused',
				'wp_rest_write refuses the "' . $denied . '" routes: they bypass the per-tool guards (last-admin, install/delete, credentials). Use the dedicated tool.',
				array( 'status' => 403 )
			);
		}
	}
	if ( ! in_array( $resource, bt_mcp_rest_write_allowlist(), true ) ) {
		return new WP_Error(
			'bt_mcp_route_refused',
			'wp_rest_write only reaches: ' . implode( ', ', bt_mcp_rest_write_allowlist() ) . '. Use the dedicated tool for anything else.',
			array( 'status' => 403 )
		);
	}
	return null;
}

/**
 * wp_rest_routes: registered routes, optionally filtered by text/namespace.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_rest_routes( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_rest_routes' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$server = rest_get_server();
	$routes = array_keys( $server->get_routes() );

	$namespaces = array();
	foreach ( $routes as $route ) {
		$parts = explode( '/', ltrim( (string) $route, '/' ) );
		if ( isset( $parts[0] ) && '' !== $parts[0] ) {
			$namespaces[ $parts[0] ] = true;
		}
	}

	$q = '';
	foreach ( array( 'q', 'search' ) as $key ) {
		if ( isset( $args[ $key ] ) && '' !== (string) $args[ $key ] ) {
			$q = strtolower( sanitize_text_field( (string) $args[ $key ] ) );
			break;
		}
	}
	$namespace = isset( $args['namespace'] ) ? sanitize_key( (string) $args['namespace'] ) : '';
	$limit     = isset( $args['limit'] ) ? max( 1, min( BT_MCP_REST_MAX_ROUTES, absint( $args['limit'] ) ) ) : 200;

	$filtered = array();
	foreach ( $routes as $route ) {
		if ( '' !== $namespace && 0 !== strpos( ltrim( (string) $route, '/' ), $namespace . '/' ) ) {
			continue;
		}
		if ( '' !== $q && false === strpos( strtolower( (string) $route ), $q ) ) {
			continue;
		}
		$filtered[] = (string) $route;
	}

	$total = count( $filtered );
	return array(
		'count'      => min( $total, $limit ),
		'total'      => $total,
		'truncated'  => ( $total > $limit ),
		'namespaces' => array_keys( $namespaces ),
		'routes'     => array_slice( $filtered, 0, $limit ),
	);
}

/**
 * wp_rest_read: in-process GET against a /wp/v2 route.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_rest_read( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_rest_read' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$route = bt_mcp_rest_route( isset( $args['route'] ) ? $args['route'] : '' );
	if ( is_wp_error( $route ) ) {
		return $route;
	}
	$params = bt_mcp_rest_params( isset( $args['params'] ) ? $args['params'] : null );
	if ( is_wp_error( $params ) ) {
		return $params;
	}

	$credential = bt_mcp_rest_credential_guard( $route );
	if ( is_wp_error( $credential ) ) {
		return $credential;
	}
	if ( bt_mcp_rest_users_route( $route ) && ! current_user_can( 'list_users' ) ) {
		return new WP_Error( 'bt_mcp_route_refused', 'Reading the users collection needs list_users. Use the dedicated users tools if your account is allowed.', array( 'status' => 403 ) );
	}

	$request = new WP_REST_Request( 'GET', $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}

	// Core route permission callbacks run inside rest_do_request: no bypass.
	$response = rest_do_request( $request );
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$data = $response->get_data();
	return array(
		'route'   => $route,
		'status'  => (int) $response->get_status(),
		'ok'      => ( (int) $response->get_status() < 400 ),
		'params'  => array_keys( $params ),
		'bytes'   => strlen( (string) wp_json_encode( $data ) ),
		'data'    => $data,
	);
}

/**
 * Compare the sent params with what a follow-up GET reports.
 *
 * @param string $route  Route that was written.
 * @param array  $params Params sent.
 * @param mixed  $data   Write response data.
 * @return array { verified: bool|null, read_route: string, mismatched: string[], read_status: int }
 */
function bt_mcp_rest_readback( $route, $params, $data ) {
	$out = array(
		'verified'   => null,
		'read_route' => '',
		'mismatched' => array(),
		'read_status' => 0,
	);
	if ( ! is_array( $data ) || empty( $data['id'] ) || ! is_numeric( $data['id'] ) ) {
		return $out;
	}
	$segments = explode( '/', trim( $route, '/' ) );
	if ( count( $segments ) < 3 ) {
		return $out;
	}
	$last       = end( $segments );
	$read_route = is_numeric( $last ) ? $route : rtrim( $route, '/' ) . '/' . absint( $data['id'] );
	$out['read_route'] = $read_route;

	$request = new WP_REST_Request( 'GET', $read_route );
	$request->set_param( 'context', 'edit' );
	$response = rest_do_request( $request );
	if ( is_wp_error( $response ) ) {
		return $out;
	}
	$out['read_status'] = (int) $response->get_status();
	$read               = $response->get_data();
	if ( ! is_array( $read ) ) {
		return $out;
	}

	$compared = 0;
	foreach ( $params as $key => $value ) {
		if ( ! is_scalar( $value ) || ! array_key_exists( $key, $read ) ) {
			continue;
		}
		$stored = $read[ $key ];
		if ( is_array( $stored ) && isset( $stored['raw'] ) ) {
			$stored = $stored['raw'];
		}
		if ( is_array( $stored ) || is_object( $stored ) ) {
			continue;
		}
		++$compared;
		if ( (string) $stored !== (string) $value ) {
			$out['mismatched'][] = $key;
		}
	}
	// Nothing comparable means nothing was verified: report null, not true.
	$out['verified'] = ( 0 === $compared ) ? null : empty( $out['mismatched'] );
	return $out;
}

/**
 * wp_rest_write: in-process POST/PUT/PATCH/DELETE against a /wp/v2 route.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_rest_write( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_rest_write' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'A REST write needs manage_options as well as the admin pin.', array( 'status' => 403 ) );
	}

	$route = bt_mcp_rest_route( isset( $args['route'] ) ? $args['route'] : '' );
	if ( is_wp_error( $route ) ) {
		return $route;
	}

	$credential = bt_mcp_rest_credential_guard( $route );
	if ( is_wp_error( $credential ) ) {
		return $credential;
	}

	$method = isset( $args['method'] ) && '' !== (string) $args['method'] ? strtoupper( sanitize_key( (string) $args['method'] ) ) : 'POST';
	if ( ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_method', 'method must be POST, PUT, PATCH or DELETE.', array( 'status' => 400 ) );
	}
	if ( 'DELETE' === $method && true !== ( isset( $args['confirm'] ) ? $args['confirm'] : null ) ) {
		return new WP_Error( 'bt_mcp_confirm_required', 'DELETE needs confirm: true. Nothing was sent.', array( 'status' => 400 ) );
	}

	$raw_params = array();
	foreach ( array( 'params', 'body', 'query' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_array( $args[ $key ] ) ) {
			$raw_params = array_merge( $raw_params, $args[ $key ] );
		}
	}
	$params = bt_mcp_rest_params( $raw_params );
	if ( is_wp_error( $params ) ) {
		return $params;
	}

	if ( '/wp/v2/settings' === strtolower( rtrim( $route, '/' ) ) ) {
		// Second Shift's own settings (mode, YOLO ack, approvals, queue) are
		// changed only from the admin screen (Smart Mode spec section 3).
		foreach ( array_keys( $params ) as $param ) {
			if ( 0 === stripos( ltrim( (string) $param ), 'bt_mcp' ) ) {
				return new WP_Error( 'bt_mcp_setting_refused', 'Second Shift settings (bt_mcp_*) can only be changed from its admin screen.', array( 'status' => 403 ) );
			}
		}
		foreach ( array( 'url', 'email', 'default_role' ) as $forbidden ) {
			if ( array_key_exists( $forbidden, $params ) ) {
				$why = 'default_role' === $forbidden
					? 'default_role decides the role of every new registration, so it is refused here (it is not offered by wp_update_site_settings either).'
					: 'The site address (url) and admin email (email) cannot be changed through wp_rest_write; use wp_update_site_settings.';
				return new WP_Error( 'bt_mcp_setting_refused', $why, array( 'status' => 403 ) );
			}
		}
	}

	// Settings keep their specific refusal above; every other non-allowlisted
	// route (users, plugins, themes, settings, ...) is refused here.
	$guard = bt_mcp_rest_write_route_guard( $route );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	if ( ! empty( $args['dry_run'] ) ) {
		return array(
			'route'  => $route,
			'method' => $method,
			'params' => $params,
			'dry_run' => true,
			'sent'   => false,
			'note'   => 'A REST write cannot be previewed; this lists exactly what would be sent.',
		);
	}

	$request = new WP_REST_Request( $method, $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}

	$response = rest_do_request( $request );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$data   = $response->get_data();
	$status = (int) $response->get_status();

	$out = array(
		'route'  => $route,
		'method' => $method,
		'status' => $status,
		'ok'     => ( $status < 400 ),
		'bytes'  => strlen( (string) wp_json_encode( $data ) ),
		'data'   => $data,
	);
	if ( $status >= 400 ) {
		return $out;
	}

	if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
		$readback              = bt_mcp_rest_readback( $route, $params, $data );
		$out['readback']       = $readback;
		$out['verified']       = $readback['verified'];
		$out['mismatched']     = $readback['mismatched'];
	}
	return $out;
}
