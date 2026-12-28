<?php
/**
 * Abilities bridge tests (Abilities Bridge Build Spec section 11).
 *
 * Real sources: core's Abilities API from WordPress 7.1.3 (wp-core-7.1.3/,
 * verbatim, strict_types declarations stripped for concatenation), plus the
 * REAL catalog, capabilities, audit, risk rules, undo, queue, registry and the
 * bridge handler file. Stubs model WordPress only (b9-stubs.php,
 * abilities-stubs.php). The fixture plugin (abilities-fixture.php) is a
 * third-party stand-in that never mentions Second Shift.
 *
 * Every call goes through BT_MCP_Registry::execute_tool(), the same path
 * bt-mcp/execute-tool takes.
 */

$GLOBALS['passes'] = 0;
$GLOBALS['fails']  = 0;
$GLOBALS['zt_calls'] = array();

function ok( $cond, $label ) {
	if ( $cond ) {
		++$GLOBALS['passes'];
		return true;
	}
	++$GLOBALS['fails'];
	echo 'FAIL ' . $label . "\n";
	return false;
}

function eq( $actual, $expected, $label ) {
	return ok( $actual === $expected, $label . ' (got ' . substr( var_export( $actual, true ), 0, 300 ) . ', want ' . substr( var_export( $expected, true ), 0, 300 ) . ')' );
}

function code( $result, $expected, $label ) {
	if ( ! is_wp_error( $result ) ) {
		return ok( false, $label . ' expected WP_Error ' . $expected . ', got ' . substr( var_export( $result, true ), 0, 300 ) );
	}
	return eq( $result->get_error_code(), $expected, $label );
}

function noerr( $result, $label ) {
	return ok( ! is_wp_error( $result ), $label . ( is_wp_error( $result ) ? ' got ' . $result->get_error_code() . ': ' . $result->get_error_message() : '' ) );
}

function edata( $result, $key ) {
	if ( ! is_wp_error( $result ) ) {
		return null;
	}
	$data = $result->get_error_data();
	return is_array( $data ) && array_key_exists( $key, $data ) ? $data[ $key ] : null;
}

function run( $name, $args = array() ) {
	return BT_MCP_Registry::execute_tool( array( 'name' => $name, 'arguments' => $args ) );
}

function ab( $ability, $extra = array() ) {
	return run( 'wp_run_ability', array_merge( array( 'ability' => $ability ), $extra ) );
}

function set_mode( $mode ) {
	if ( 'yolo' === $mode ) {
		update_option( 'bt_mcp_mode', 'yolo' );
		update_option( 'bt_mcp_yolo_ack', array( 'user_id' => 1, 'time' => 1700000000 ) );
		return;
	}
	delete_option( 'bt_mcp_yolo_ack' );
	update_option( 'bt_mcp_mode', $mode );
}

function zt_count( $name ) {
	$GLOBALS['zt_calls'][ $name ] = isset( $GLOBALS['zt_calls'][ $name ] ) ? $GLOBALS['zt_calls'][ $name ] + 1 : 1;
}

function zt_calls( $name ) {
	return isset( $GLOBALS['zt_calls'][ $name ] ) ? (int) $GLOBALS['zt_calls'][ $name ] : 0;
}

function pending_rows() {
	return isset( $GLOBALS['tables']['wp_bt_mcp_pending'] ) ? array_values( $GLOBALS['tables']['wp_bt_mcp_pending'] ) : array();
}

function list_names( $r ) {
	return is_array( $r ) && isset( $r['abilities'] ) ? array_column( $r['abilities'], 'name' ) : array();
}

/** Odd ability class: get_meta() returns malformed annotations. */
if ( class_exists( 'WP_Ability' ) ) {
	class ZT_Odd_Ability extends WP_Ability {
		public function get_meta(): array {
			return array( 'annotations' => 'yes' );
		}
	}
}

/**
 * Test-owned abilities (namespace zt plus the two excluded namespaces),
 * registered the way any plugin would, on core's init hooks.
 */
function zt_register_categories() {
	foreach ( array( 'zt-cat' => 'ZT', 'zt-other' => 'ZT other' ) as $slug => $label ) {
		if ( ! wp_has_ability_category( $slug ) ) {
			wp_register_ability_category( $slug, array( 'label' => $label, 'description' => $label . ' abilities.' ) );
		}
	}
}

function zt_ability( $name, $ann, $extra = array() ) {
	$counter = $name;
	$args    = array_merge(
		array(
			'label'               => 'ZT ' . $name,
			'description'         => 'Test ability ' . $name . '.',
			'category'            => 'zt-cat',
			'execute_callback'    => function () use ( $counter ) {
				zt_count( $counter );
				return array( 'ran' => $counter );
			},
			'permission_callback' => function () {
				return true;
			},
		),
		$extra
	);
	if ( null !== $ann ) {
		$args['meta'] = isset( $args['meta'] ) ? $args['meta'] : array();
		$args['meta']['annotations'] = $ann;
	}
	return $args;
}

function zt_definitions() {
	$ro    = array( 'readonly' => true );
	$defs  = array();
	// Exclusions.
	$defs['bt-mcp/echo-self']             = zt_ability( 'bt-mcp/echo-self', $ro );
	$defs['mcp-adapter/execute-ability']  = zt_ability( 'mcp-adapter/execute-ability', $ro );
	$defs['zt/private']                   = zt_ability( 'zt/private', $ro, array( 'meta' => array( 'mcp' => array( 'public' => false ) ) ) );
	$defs['zt/private-zero']              = zt_ability( 'zt/private-zero', $ro, array( 'meta' => array( 'mcp' => array( 'public' => 0 ) ) ) );
	$defs['zt/mcp-malformed']             = zt_ability( 'zt/mcp-malformed', $ro, array( 'meta' => array( 'mcp' => 'yes' ) ) );
	$defs['zt/mcp-public']                = zt_ability( 'zt/mcp-public', $ro, array( 'meta' => array( 'mcp' => array( 'public' => true ) ) ) );
	$defs['zt/mcp-type-only']             = zt_ability( 'zt/mcp-type-only', $ro, array( 'meta' => array( 'mcp' => array( 'type' => 'tool' ) ) ) );
	// Classes.
	$defs['zt/ann-default']               = zt_ability( 'zt/ann-default', null );
	$defs['zt/ann-nulls']                 = zt_ability( 'zt/ann-nulls', array( 'readonly' => null, 'destructive' => null, 'idempotent' => null ) );
	$defs['zt/ann-strings']               = zt_ability( 'zt/ann-strings', array( 'readonly' => 'true', 'destructive' => 'false' ) );
	$defs['zt/ann-ints']                  = zt_ability( 'zt/ann-ints', array( 'readonly' => 1, 'destructive' => 0 ) );
	$defs['zt/contradict']                = zt_ability( 'zt/contradict', array( 'readonly' => true, 'destructive' => true ) );
	$defs['zt/additive']                  = zt_ability( 'zt/additive', array( 'readonly' => false, 'destructive' => false ) );
	$defs['zt/ro-false-only']             = zt_ability( 'zt/ro-false-only', array( 'readonly' => false ) );
	$defs['zt/idem']                      = zt_ability( 'zt/idem', array( 'readonly' => true, 'idempotent' => true ) );
	$defs['zt/destroy']                   = zt_ability( 'zt/destroy', array( 'destructive' => true ), array( 'category' => 'zt-other' ) );
	$defs['zt/odd']                       = zt_ability( 'zt/odd', $ro, array( 'ability_class' => 'ZT_Odd_Ability' ) );
	// Permissions (all read, so they run in every mode).
	$defs['zt/perm-false']                = zt_ability( 'zt/perm-false', $ro, array( 'permission_callback' => function () { return false; } ) );
	$defs['zt/perm-wperror']              = zt_ability( 'zt/perm-wperror', $ro, array( 'permission_callback' => function () { return new WP_Error( 'nope', 'no' ); } ) );
	$defs['zt/perm-throw']                = zt_ability( 'zt/perm-throw', $ro, array( 'permission_callback' => function () { throw new RuntimeException( 'perm boom' ); } ) );
	$defs['zt/perm-nonbool']              = zt_ability( 'zt/perm-nonbool', $ro, array( 'permission_callback' => function () { return 1; } ) );
	$defs['zt/perm-input']                = zt_ability(
		'zt/perm-input',
		$ro,
		array(
			'input_schema'        => array( 'type' => 'object', 'properties' => array( 'ok' => array( 'type' => 'boolean' ) ) ),
			'permission_callback' => function ( $input ) {
				return is_array( $input ) && isset( $input['ok'] ) && true === $input['ok'];
			},
			'execute_callback'    => function ( $input ) {
				zt_count( 'zt/perm-input' );
				return array( 'input' => $input );
			},
		)
	);
	$defs['zt/perm-subscriber-no']        = zt_ability( 'zt/perm-subscriber-no', $ro, array( 'permission_callback' => function () { return current_user_can( 'edit_posts' ); } ) );
	// Errors and output.
	$defs['zt/fail']                      = zt_ability( 'zt/fail', array( 'readonly' => false, 'destructive' => false ), array( 'execute_callback' => function () { zt_count( 'zt/fail' ); return new WP_Error( 'zt_boom', 'Boom <b>bold</b>.' ); } ) );
	$defs['zt/fake-perm-code']            = zt_ability( 'zt/fake-perm-code', $ro, array( 'execute_callback' => function () { zt_count( 'zt/fake-perm-code' ); return new WP_Error( 'ability_invalid_permissions', 'callback says no' ); } ) );
	$defs['zt/fake-input-code']           = zt_ability( 'zt/fake-input-code', $ro, array( 'execute_callback' => function () { zt_count( 'zt/fake-input-code' ); return new WP_Error( 'ability_invalid_input', 'callback says bad input' ); } ) );
	$defs['zt/bad-output']                = zt_ability( 'zt/bad-output', $ro, array( 'output_schema' => array( 'type' => 'integer' ), 'execute_callback' => function () { zt_count( 'zt/bad-output' ); return 'not an integer'; } ) );
	$defs['zt/throws']                    = zt_ability( 'zt/throws', $ro, array( 'execute_callback' => function () { zt_count( 'zt/throws' ); throw new RuntimeException( 'callback boom' ); } ) );
	$defs['zt/no-json']                   = zt_ability( 'zt/no-json', $ro, array( 'execute_callback' => function () { zt_count( 'zt/no-json' ); return array( 'bad' => "\xB1\x31" ); } ) );
	$defs['zt/big']                       = zt_ability( 'zt/big', $ro, array( 'execute_callback' => function () { zt_count( 'zt/big' ); return array( 'blob' => str_repeat( 'a', 300000 ) ); } ) );
	$defs['zt/exact']                     = zt_ability( 'zt/exact', $ro, array( 'execute_callback' => function () { return str_repeat( 'b', 262142 ); } ) );
	$defs['zt/secrets']                   = zt_ability(
		'zt/secrets',
		$ro,
		array(
			'execute_callback' => function () {
				return array(
					'site'     => 'ok',
					'password' => 'hunter2',
					'db'       => array( 'DB_PASSWORD' => 'pw', 'host' => 'localhost', 'auth_salt' => 's' ),
					'api_key'  => 'k-123',
					'license_key' => 'LIC-VALUE-9',
					'tokens'   => array( 'refresh_token' => 'r' ),
					'hash'     => '$P$Babcdef',
					'meta_key' => 'keep',
					'list'     => array( array( 'secret' => 'x', 'name' => 'n' ) ),
				);
			},
		)
	);
	$defs['zt/seo-settings']              = zt_ability(
		'zt/seo-settings',
		$ro,
		array(
			'execute_callback' => function () {
				// Rank Math shaped: flags that only mention a secret word as a
				// modifier pass through; real credentials still mask.
				return array(
					'titles'  => array(
						'noindex_password_protected' => true,
						'pt_post_title'              => '%title%',
					),
					'general' => array(
						'indexnow_api_key'           => 'IDXNOW-KEY-4471',
						'password_reset_enabled'     => false,
					),
					'titles.noindex_password_protected' => 'on',
				);
			},
		)
	);
	$defs['zt/object-result']             = zt_ability( 'zt/object-result', $ro, array( 'execute_callback' => function () { $o = new stdClass(); $o->a = 1; $o->token = 't'; return $o; } ) );
	$defs['zt/scalar']                    = zt_ability( 'zt/scalar', $ro, array( 'execute_callback' => function () { return 42; } ) );
	$defs['zt/schema-input']              = zt_ability(
		'zt/schema-input',
		array( 'readonly' => false, 'destructive' => false ),
		array(
			'input_schema'     => array(
				'type'                 => 'object',
				'properties'           => array( 'n' => array( 'type' => 'integer', 'minimum' => 1 ) ),
				'required'             => array( 'n' ),
				'additionalProperties' => false,
			),
			'execute_callback' => function ( $input ) {
				zt_count( 'zt/schema-input' );
				return array( 'n' => $input['n'] * 2 );
			},
		)
	);
	$defs['zt/default-input']             = zt_ability(
		'zt/default-input',
		$ro,
		array(
			'input_schema'     => array( 'type' => 'object', 'default' => array( 'n' => 3 ), 'properties' => array( 'n' => array( 'type' => 'integer' ) ) ),
			'execute_callback' => function ( $input ) {
				return array( 'got' => $input );
			},
		)
	);
	$defs['zt/string-input']              = zt_ability(
		'zt/string-input',
		$ro,
		array(
			'input_schema'     => array( 'type' => 'string', 'maxLength' => 5 ),
			'execute_callback' => function ( $input ) {
				return strtoupper( $input );
			},
		)
	);
	$defs['zt/long-desc']                 = zt_ability( 'zt/long-desc', $ro, array( 'description' => str_repeat( 'd', 400 ) ) );
	return $defs;
}

function zt_register_abilities() {
	foreach ( zt_definitions() as $name => $args ) {
		if ( ! wp_has_ability( $name ) ) {
			wp_register_ability( $name, $args );
		}
	}
}

/** Bulk namespace for the F10 weight check. */
function zt_register_bulk() {
	for ( $i = 1; $i <= 150; $i++ ) {
		$name = 'zbulk/a' . $i;
		if ( ! wp_has_ability( $name ) ) {
			wp_register_ability( $name, zt_ability( $name, 0 === $i % 3 ? array( 'readonly' => true ) : null ) );
		}
	}
}

/* ================================================================== */
/* 1. unavailable (no API loaded: separate pass)                        */
/* ================================================================== */

function test_unavailable() {
	abilities_reset();
	ok( ! function_exists( 'wp_get_abilities' ) && ! class_exists( 'WP_Ability' ), 'this pass has no Abilities API' );
	ok( ! bt_mcp_abilities_available(), 'bridge sees no API' );
	foreach ( array( 'wp_list_abilities' => array(), 'wp_get_ability' => array( 'ability' => 'core/get-site-info' ), 'wp_run_ability' => array( 'ability' => 'core/get-site-info', 'dry_run' => false ) ) as $tool => $args ) {
		$r = run( $tool, $args );
		code( $r, 'bt_mcp_abilities_unavailable', $tool . ' without the API' );
		eq( edata( $r, 'status' ), 501, $tool . ' unavailable is 501' );
		eq( edata( $r, 'executed' ), false, $tool . ' unavailable executed false' );
		// The gate denial comes first.
		$GLOBALS['user_id'] = 0;
		code( run( $tool, $args ), 'bt_mcp_not_logged_in', $tool . ': logged out is denied before unavailable' );
		$GLOBALS['user_id'] = 1;
		$GLOBALS['caps']['read'] = false;
		$GLOBALS['users'][1]->roles = array( 'subscriber' );
		code( run( $tool, $args ), 'bt_mcp_forbidden', $tool . ': no read cap is denied before unavailable' );
		abilities_reset();
	}
	// Kill switch wins over the missing API.
	update_option( 'bt_mcp_abilities_bridge', '0' );
	code( run( 'wp_list_abilities' ), 'bt_mcp_bridge_disabled', 'kill switch reported before unavailable' );
	abilities_reset();
	// Classification without the API fails safe: preview, rule AX, never a park.
	ok( BT_MCP_Risk::is_preview( 'wp_run_ability', array( 'ability' => 'x/y' ) ), 'no API: run reads as a preview' );
	ok( BT_MCP_Risk::is_preview( 'wp_run_ability', array( 'ability' => 'x/y', 'dry_run' => false ) ) === false, 'no API: explicit dry_run false is not a preview' );
	$v = BT_MCP_Risk::classify( 'wp_run_ability', array( 'ability' => 'x/y', 'dry_run' => false ) );
	eq( $v['verdict'] . ':' . $v['rule'], 'run:AX', 'no API: verdict run AX (handler refuses)' );
	eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => 'x/y' ) ), '', 'no API: call_risk empty' );
	$s = BT_MCP_Registry::search_tools( array( 'q' => 'site' ) );
	eq( isset( $s['abilities'] ) ? $s['abilities'] : 'missing', array(), 'no API: search-tools returns no ability rows' );
	eq( $GLOBALS['tables']['wp_bt_mcp_pending'] ?? array(), array(), 'no API: nothing parked' );
}

/* ================================================================== */
/* 2. catalog                                                          */
/* ================================================================== */

function test_catalog() {
	abilities_reset();
	$c = bt_mcp_get_tool_catalog();
	eq( count( $c ), 178, 'catalog is 178 tools (162 + 3 bridge + 4 blocksy-spectra + 1 moderate + 4 globals/config + 2 author social + 2 plugin install/delete)' );
	$dz = 0;
	foreach ( $c as $def ) {
		$dz += empty( $def['dangerous'] ) ? 0 : 1;
	}
	eq( $dz, 25, 'static dangerous holds at 25' );
	$map = BT_MCP_Registry::handler_map();
	foreach ( array( 'wp_list_abilities' => false, 'wp_get_ability' => false, 'wp_run_ability' => true ) as $t => $writes ) {
		ok( isset( $c[ $t ] ), $t . ' in the catalog' );
		eq( $c[ $t ]['domain'], 'abilities', $t . ' domain abilities' );
		eq( $c[ $t ]['source'], 'bridge', $t . ' source bridge' );
		eq( $c[ $t ]['cap'], 'read', $t . ' gate 1 cap is read (D4)' );
		eq( $c[ $t ]['dangerous'], false, $t . ' not statically dangerous' );
		eq( $c[ $t ]['writes'], $writes, $t . ' writes flag' );
		ok( empty( $c[ $t ]['capture'] ), $t . ' has no capture (no fake undo)' );
		ok( empty( $c[ $t ]['dry_run_default'] ), $t . ' dry_run default comes from the risk, not the row' );
		eq( isset( $map[ $t ] ) ? $map[ $t ] : '', 'class-bt-mcp-handlers-abilities.php', $t . ' maps to the bridge file' );
		ok( function_exists( 'bt_mcp_handle_' . $t ), $t . ' entry function exists' );
		ok( strlen( $c[ $t ]['description'] ) > 80, $t . ' has a real description' );
	}
	eq( isset( $c['wp_run_ability']['risk_from'] ) ? $c['wp_run_ability']['risk_from'] : '', 'ability', 'wp_run_ability risk_from ability' );
	$bridged = array();
	foreach ( $c as $name => $def ) {
		if ( BT_MCP_Risk::ability_bridged( $name ) ) {
			$bridged[] = $name;
		}
	}
	eq( $bridged, array( 'wp_run_ability' ), 'only wp_run_ability takes per-call risk' );
	eq( count( $map ), count( $c ), 'every catalog tool has a handler' );
	$reviewed = BT_MCP_Undo::no_capture_reviewed();
	ok( isset( $reviewed['wp_run_ability'] ) && false !== strpos( $reviewed['wp_run_ability'], 'wp_create_snapshot' ), 'run is on the reviewed no-capture list, pointing at snapshots' );
	$s = BT_MCP_Registry::search_tools( array( 'domain' => 'abilities' ) );
	eq( $s['count'], 3, 'search by domain abilities finds 3' );
	ok( ! isset( $s['abilities'] ), 'domain-only search adds no ability rows' );
	// Static tools keep their gate: per-call pin is a no-op for them.
	eq( BT_MCP_Capabilities::check_call_risk( 'wp_delete_user', array( 'id' => 5 ) ), true, 'check_call_risk is true for a static tool' );
	eq( BT_MCP_Capabilities::call_risk( 'wp_delete_user', array() ), '', 'call_risk empty for a static tool' );
	eq( BT_MCP_Capabilities::is_dangerous_call( 'wp_delete_user', array() ), true, 'is_dangerous_call keeps the static flag' );
	eq( BT_MCP_Capabilities::is_dangerous_call( 'wp_list_posts', array() ), false, 'is_dangerous_call false for a safe static tool' );
	// get-tool-info shows the per-call verdict for an exact call.
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_run_ability', 'arguments' => array( 'ability' => 'zt/destroy', 'dry_run' => false ) ) );
	eq( $info['gating']['would_park'], true, 'get-tool-info: destructive act would park in Smart' );
	eq( $info['gating']['rule'], 'AD', 'get-tool-info: rule AD' );
	ok( false !== strpos( $info['gating']['reason'], 'wp_create_snapshot' ), 'get-tool-info reason names wp_create_snapshot' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_run_ability', 'arguments' => array( 'ability' => 'zt/idem' ) ) );
	eq( $info['gating']['would_park'], false, 'get-tool-info: read ability does not park' );
	eq( $info['gating']['rule'], 'AR', 'get-tool-info: rule AR' );
	// No connect-time weight (F10): only lazy loaders name the bridge file.
	$hits = array();
	foreach ( $GLOBALS['plugin_sources'] as $rel => $src ) {
		if ( false !== strpos( $src, 'class-bt-mcp-handlers-abilities.php' ) ) {
			$hits[] = $rel;
		}
	}
	sort( $hits );
	eq( $hits, array( 'includes/class-bt-mcp-registry.php', 'includes/class-bt-mcp-risk-rules.php' ), 'only the registry map/search and risk lazy loader name the bridge file' );
	ok( false === strpos( $GLOBALS['plugin_sources']['bt-mcp.php'], 'handlers-abilities' ) && false === strpos( $GLOBALS['plugin_sources']['includes/class-bt-mcp-server.php'], 'handlers-abilities' ), 'main file and server never load the bridge at connect' );
}

/* ================================================================== */
/* 3. classify                                                         */
/* ================================================================== */

function test_classify() {
	abilities_reset();
	$cases = array(
		array( null, 'unknown', 'meta null' ),
		array( 'yes', 'unknown', 'meta a string' ),
		array( array(), 'unknown', 'meta empty, no annotations key' ),
		array( array( 'annotations' => null ), 'unknown', 'annotations null' ),
		array( array( 'annotations' => 'readonly' ), 'unknown', 'annotations a string (malformed)' ),
		array( array( 'annotations' => array() ), 'unknown', 'annotations empty' ),
		array( array( 'annotations' => array( 'readonly' => null, 'destructive' => null ) ), 'unknown', 'all null (core default)' ),
		array( array( 'annotations' => array( 'readonly' => true ) ), 'read', 'readonly true' ),
		array( array( 'annotations' => array( 'readonly' => true, 'destructive' => false ) ), 'read', 'readonly true, destructive false' ),
		array( array( 'annotations' => array( 'readonly' => 'true' ) ), 'unknown', 'readonly "true" string is not a boolean' ),
		array( array( 'annotations' => array( 'readonly' => 1 ) ), 'unknown', 'readonly 1 is not a boolean' ),
		array( array( 'annotations' => array( 'destructive' => false ) ), 'additive', 'destructive false only' ),
		array( array( 'annotations' => array( 'readonly' => false, 'destructive' => false ) ), 'additive', 'readonly false, destructive false' ),
		array( array( 'annotations' => array( 'readonly' => null, 'destructive' => false ) ), 'additive', 'readonly null, destructive false' ),
		array( array( 'annotations' => array( 'destructive' => 0 ) ), 'unknown', 'destructive 0 is not false' ),
		array( array( 'annotations' => array( 'destructive' => 'false' ) ), 'unknown', 'destructive "false" string' ),
		array( array( 'annotations' => array( 'readonly' => false ) ), 'unknown', 'readonly false alone' ),
		array( array( 'annotations' => array( 'destructive' => true ) ), 'destructive', 'destructive true' ),
		array( array( 'annotations' => array( 'readonly' => true, 'destructive' => true ) ), 'destructive', 'contradiction reads destructive' ),
		array( array( 'annotations' => array( 'readonly' => false, 'destructive' => true, 'idempotent' => true ) ), 'destructive', 'idempotent never loosens' ),
		array( array( 'annotations' => array( 'idempotent' => true ) ), 'unknown', 'idempotent alone is unknown' ),
		array( array( 'annotations' => array( 'readOnlyHint' => true ) ), 'unknown', 'MCP-style readOnlyHint is not a core annotation' ),
		array( array( 'mcp' => array( 'public' => true ) ), 'unknown', 'mcp flags say nothing about risk' ),
	);
	foreach ( $cases as $case ) {
		$c = bt_mcp_abilities_classify( $case[0] );
		eq( $c['risk'], $case[1], 'classify: ' . $case[2] );
		ok( array_keys( $c['annotations'] ) === array( 'readonly', 'destructive', 'idempotent' ), 'classify: ' . $case[2] . ' annotations shape' );
	}
	$c = bt_mcp_abilities_classify( array( 'annotations' => array( 'readonly' => 'true', 'destructive' => false, 'idempotent' => 'x' ) ) );
	eq( $c['annotations'], array( 'readonly' => null, 'destructive' => false, 'idempotent' => null ), 'non-boolean annotations report as null' );
	// Registered abilities through the real registry.
	$want = array(
		'zt/ann-default' => 'unknown',
		'zt/ann-nulls'   => 'unknown',
		'zt/ann-strings' => 'unknown',
		'zt/ann-ints'    => 'unknown',
		'zt/contradict'  => 'destructive',
		'zt/additive'    => 'additive',
		'zt/ro-false-only' => 'unknown',
		'zt/idem'        => 'read',
		'zt/destroy'     => 'destructive',
		'zt/odd'         => 'unknown',
	);
	foreach ( $want as $name => $risk ) {
		$r = run( 'wp_get_ability', array( 'ability' => $name ) );
		eq( is_array( $r ) ? $r['risk'] : $r, $risk, 'registered ' . $name . ' is ' . $risk );
		eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => $name ) ), $risk, 'call_risk ' . $name );
		eq( BT_MCP_Capabilities::is_dangerous_call( 'wp_run_ability', array( 'ability' => $name ) ), in_array( $risk, array( 'destructive', 'unknown' ), true ), 'is_dangerous_call ' . $name );
	}
	// Rule ids per class (Smart, acting call).
	set_mode( 'smart' );
	foreach ( array( 'zt/idem' => 'run:AR', 'zt/additive' => 'run:AA', 'zt/destroy' => 'park:AD', 'zt/ann-default' => 'park:AU', 'zt/missing' => 'run:AX' ) as $name => $want ) {
		$v = BT_MCP_Risk::classify( 'wp_run_ability', array( 'ability' => $name, 'dry_run' => false ) );
		eq( $v['verdict'] . ':' . $v['rule'], $want, 'Smart verdict for ' . $name );
		ok( is_string( $v['reason'] ) && '' !== $v['reason'], 'verdict reason for ' . $name );
	}
	// Re-registering swaps the registered object, so the request-local copy
	// is bypassed and the next call re-reads the new annotations.
	$GLOBALS['stub_doing'][] = 'wp_abilities_api_init';
	wp_unregister_ability( 'zt/additive' );
	wp_register_ability( 'zt/additive', zt_ability( 'zt/additive', array( 'destructive' => true ) ) );
	array_pop( $GLOBALS['stub_doing'] );
	eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => 'zt/additive' ) ), 'destructive', 'risk re-read after re-registration (no cache)' );
	$v = BT_MCP_Risk::classify( 'wp_run_ability', array( 'ability' => 'zt/additive', 'dry_run' => false ) );
	eq( $v['rule'], 'AD', 're-registered ability now parks as AD' );
	$GLOBALS['stub_doing'][] = 'wp_abilities_api_init';
	wp_unregister_ability( 'zt/additive' );
	wp_register_ability( 'zt/additive', zt_ability( 'zt/additive', array( 'readonly' => false, 'destructive' => false ) ) );
	array_pop( $GLOBALS['stub_doing'] );
	eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => 'zt/additive' ) ), 'additive', 'restored to additive' );
	// Unknown-as-destructive is permanent: no option, filter or constant loosens it.
	update_option( 'bt_mcp_unknown_risk', 'additive' );
	$GLOBALS['filters']['bt_mcp_ability_risk'] = function () {
		return 'read';
	};
	eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => 'zt/ann-default' ) ), 'unknown', 'unknown stays unknown regardless of options or filters' );
	ok( false === strpos( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-abilities.php'], 'apply_filters' ), 'bridge has no filter that could reclassify risk' );
	abilities_reset();
}

/* ================================================================== */
/* 3b. request-local risk copy (identity-validated)                    */
/* ================================================================== */

function test_risk_cache() {
	abilities_reset();
	// One case per risk class through the cached path.
	$want = array(
		'zt/idem'      => 'read',
		'zt/additive'  => 'additive',
		'zt/destroy'   => 'destructive',
		'zt/ann-nulls' => 'unknown',
	);
	foreach ( $want as $name => $risk ) {
		$ability = bt_mcp_abilities_lookup( $name );
		eq( bt_mcp_abilities_classified( $ability )['risk'], $risk, 'cached classify: ' . $name . ' is ' . $risk );
		eq( bt_mcp_abilities_classified( $ability )['risk'], $risk, 'cached classify repeats: ' . $name . ' is ' . $risk );
	}
	// Re-registering swaps the object, so the next call re-reads.
	$GLOBALS['stub_doing'][] = 'wp_abilities_api_init';
	wp_unregister_ability( 'zt/additive' );
	wp_register_ability( 'zt/additive', zt_ability( 'zt/additive', array( 'destructive' => true ) ) );
	array_pop( $GLOBALS['stub_doing'] );
	eq( bt_mcp_abilities_classified( bt_mcp_abilities_lookup( 'zt/additive' ) )['risk'], 'destructive', 'cache invalidates on re-registration' );
	$GLOBALS['stub_doing'][] = 'wp_abilities_api_init';
	wp_unregister_ability( 'zt/additive' );
	wp_register_ability( 'zt/additive', zt_ability( 'zt/additive', array( 'readonly' => false, 'destructive' => false ) ) );
	array_pop( $GLOBALS['stub_doing'] );
	eq( bt_mcp_abilities_classified( bt_mcp_abilities_lookup( 'zt/additive' ) )['risk'], 'additive', 'restored to additive' );
	abilities_reset();
}

/* ================================================================== */
/* 4. exclusions (F5)                                                  */
/* ================================================================== */

function test_exclusions() {
	abilities_reset();
	$excluded = array( 'bt-mcp/echo-self', 'mcp-adapter/execute-ability', 'zt/private', 'zt/private-zero', 'zt/mcp-malformed' );
	$list     = run( 'wp_list_abilities', array( 'per_page' => 100, 'namespace' => 'zt' ) );
	$names    = list_names( $list );
	foreach ( array( 'bt-mcp', 'mcp-adapter' ) as $ns ) {
		$r = run( 'wp_list_abilities', array( 'namespace' => $ns ) );
		eq( is_array( $r ) ? $r['total'] : $r, 0, 'namespace ' . $ns . ' lists nothing' );
	}
	$all = array();
	for ( $page = 1; $page <= 5; $page++ ) {
		$r   = run( 'wp_list_abilities', array( 'per_page' => 100, 'page' => $page ) );
		$all = array_merge( $all, list_names( $r ) );
	}
	$unknown = ab( 'zt/does-not-exist', array( 'dry_run' => false ) );
	code( $unknown, 'bt_mcp_ability_not_found', 'unknown name not found' );
	foreach ( $excluded as $name ) {
		ok( ! in_array( $name, $all, true ), $name . ' never listed' );
		$before = zt_calls( $name );
		foreach ( array( 'smart', 'safe', 'yolo' ) as $mode ) {
			set_mode( $mode );
			$unknown = ab( 'zt/does-not-exist', array( 'dry_run' => false ) );
			$r = ab( $name, array( 'dry_run' => false ) );
			code( $r, 'bt_mcp_ability_not_found', $name . ' not runnable in ' . $mode );
			eq( $r->get_error_message(), $unknown->get_error_message(), $name . ' not-found message equals unknown (' . $mode . ')' );
			eq( $r->get_error_data(), $unknown->get_error_data(), $name . ' not-found data equals unknown (' . $mode . ')' );
			code( ab( $name ), 'bt_mcp_ability_not_found', $name . ' preview also not found (' . $mode . ')' );
		}
		set_mode( 'smart' );
		$unknown = ab( 'zt/does-not-exist', array( 'dry_run' => false ) );
		$g = run( 'wp_get_ability', array( 'ability' => $name ) );
		code( $g, 'bt_mcp_ability_not_found', $name . ' get not found' );
		eq( $g->get_error_message(), $unknown->get_error_message(), $name . ' get parity with unknown' );
		eq( zt_calls( $name ), $before, $name . ' callback never ran' );
		eq( BT_MCP_Capabilities::call_risk( 'wp_run_ability', array( 'ability' => $name ) ), '', $name . ' has no call risk' );
	}
	eq( pending_rows(), array(), 'excluded calls never park' );
	// The direct handler (no registry) enforces the same exclusions.
	code( bt_mcp_handle_wp_run_ability( array( 'ability' => 'bt-mcp/echo-self', 'dry_run' => false ) ), 'bt_mcp_ability_not_found', 'direct handler refuses self-call' );
	code( bt_mcp_handle_wp_run_ability( array( 'ability' => 'mcp-adapter/execute-ability', 'dry_run' => false ) ), 'bt_mcp_ability_not_found', 'direct handler refuses adapter' );
	// Included: explicit public true, mcp without public, no mcp key.
	foreach ( array( 'zt/mcp-public', 'zt/mcp-type-only', 'zt/idem' ) as $name ) {
		ok( in_array( $name, $names, true ), $name . ' listed' );
	}
	$r = run( 'wp_list_abilities', array( 'per_page' => 100 ) );
	$ex = (array) $r['excluded'];
	eq( isset( $ex['self'] ) ? $ex['self'] : 0, 1, 'excluded counts self' );
	eq( isset( $ex['adapter'] ) ? $ex['adapter'] : 0, 1, 'excluded counts adapter' );
	eq( isset( $ex['mcp_malformed'] ) ? $ex['mcp_malformed'] : 0, 1, 'excluded counts malformed mcp' );
	ok( isset( $ex['mcp_private'] ) && $ex['mcp_private'] >= 2, 'excluded counts mcp.public false and 0' );
	// Self-call through the meta abilities path is blocked even when the
	// name looks like a real Second Shift ability.
	code( ab( 'bt-mcp/execute-tool', array( 'dry_run' => false ) ), 'bt_mcp_ability_not_found', 'bt-mcp/execute-tool cannot be reached (recursion)' );
	// Search-tools ability rows honor the same exclusions.
	$s = BT_MCP_Registry::search_tools( array( 'q' => 'test ability' ) );
	$found = array_column( $s['abilities'], 'name' );
	foreach ( $excluded as $name ) {
		ok( ! in_array( $name, $found, true ), $name . ' absent from search-tools' );
	}
	abilities_reset();
}

/* ================================================================== */
/* 5. list and get                                                     */
/* ================================================================== */

function test_list() {
	abilities_reset();
	$r = run( 'wp_list_abilities' );
	noerr( $r, 'list runs' );
	foreach ( array( 'abilities', 'total', 'page', 'per_page', 'excluded', 'api', 'mode' ) as $k ) {
		ok( is_array( $r ) && array_key_exists( $k, $r ), 'list has ' . $k );
	}
	eq( $r['page'], 1, 'default page 1' );
	eq( $r['per_page'], 50, 'default per_page 50' );
	eq( count( $r['abilities'] ), 50, 'first page holds 50' );
	eq( $r['api'], array( 'available' => true, 'wp_version' => '7.1.3' ), 'api block' );
	eq( $r['mode'], 'smart', 'mode reported' );
	$visible = 0;
	$ex      = 0;
	foreach ( wp_get_abilities() as $a ) {
		'' === bt_mcp_abilities_exclusion( $a ) ? ++$visible : ++$ex;
	}
	eq( $r['total'], $visible, 'total equals registered minus exclusions' );
	eq( array_sum( (array) $r['excluded'] ), $ex, 'excluded counts add up' );
	$row = $r['abilities'][0];
	eq( array_keys( $row ), array( 'name', 'label', 'description', 'namespace', 'category', 'risk', 'annotations', 'has_input_schema', 'permission_hint' ), 'row shape' );
	ok( ! isset( $row['input_schema'] ), 'list rows carry no schemas' );
	// Sorted by name across pages.
	$names = array();
	for ( $p = 1; $p <= 5; $p++ ) {
		$names = array_merge( $names, list_names( run( 'wp_list_abilities', array( 'page' => $p, 'per_page' => 50 ) ) ) );
	}
	$sorted = $names;
	sort( $sorted );
	eq( $names, $sorted, 'rows sorted by name across pages' );
	eq( count( $names ), $visible, 'paging covers every visible ability once' );
	eq( count( array_unique( $names ) ), count( $names ), 'no duplicates across pages' );
	$past = run( 'wp_list_abilities', array( 'page' => 99 ) );
	eq( $past['abilities'], array(), 'page past the end is empty' );
	eq( $past['total'], $visible, 'total holds past the end' );
	// Filters.
	$z = run( 'wp_list_abilities', array( 'namespace' => 'zbulk', 'per_page' => 100 ) );
	eq( $z['total'], 150, 'namespace filter zbulk' );
	$c = run( 'wp_list_abilities', array( 'category' => 'zt-other' ) );
	eq( list_names( $c ), array( 'zt/destroy' ), 'category filter' );
	$s = run( 'wp_list_abilities', array( 'search' => 'no-ability-has-this-text' ) );
	eq( $s['total'], 0, 'search with no match' );
	$s = run( 'wp_list_abilities', array( 'search' => 'zt/perm-', 'per_page' => 100 ) );
	eq( $s['total'], 6, 'search matches name' );
	$s = run( 'wp_list_abilities', array( 'search' => 'TEST ABILITY ZT/IDEM' ) );
	eq( list_names( $s ), array( 'zt/idem' ), 'search matches description, case-insensitive' );
	$k = run( 'wp_list_abilities', array( 'risk' => 'destructive', 'namespace' => 'zt' ) );
	eq( list_names( $k ), array( 'zt/contradict', 'zt/destroy' ), 'risk filter destructive' );
	$k = run( 'wp_list_abilities', array( 'risk' => 'additive', 'namespace' => 'zt' ) );
	eq( list_names( $k ), array( 'zt/additive', 'zt/fail', 'zt/schema-input' ), 'risk filter additive' );
	$k = run( 'wp_list_abilities', array( 'risk' => 'unknown', 'namespace' => 'zt' ) );
	eq( list_names( $k ), array( 'zt/ann-default', 'zt/ann-ints', 'zt/ann-nulls', 'zt/ann-strings', 'zt/odd', 'zt/ro-false-only' ), 'risk filter unknown' );
	$p = run( 'wp_list_abilities', array( 'per_page' => '7', 'page' => '2' ) );
	eq( array( $p['page'], $p['per_page'], count( $p['abilities'] ) ), array( 2, 7, 7 ), 'digit strings accepted for paging' );
	// Bad arguments.
	$bad = array(
		array( array( 'per_page' => 0 ), 'per_page 0' ),
		array( array( 'per_page' => 101 ), 'per_page 101' ),
		array( array( 'page' => 0 ), 'page 0' ),
		array( array( 'page' => -1 ), 'page -1' ),
		array( array( 'page' => '1.5' ), 'page 1.5' ),
		array( array( 'per_page' => true ), 'per_page true' ),
		array( array( 'namespace' => 'Zt' ), 'namespace uppercase' ),
		array( array( 'namespace' => 'zt/' ), 'namespace with slash' ),
		array( array( 'category' => array( 'x' ) ), 'category array' ),
		array( array( 'search' => str_repeat( 's', 101 ) ), 'search 101 chars' ),
		array( array( 'search' => array( 'x' ) ), 'search array' ),
		array( array( 'risk' => 'scary' ), 'risk enum' ),
		array( array( 'risk' => 'READ' ), 'risk case' ),
		array( array( 'include_hidden' => true ), 'unknown argument' ),
	);
	foreach ( $bad as $case ) {
		$e = run( 'wp_list_abilities', $case[0] );
		code( $e, 'bt_mcp_ability_bad_input', 'list refuses ' . $case[1] );
		eq( edata( $e, 'status' ), 400, 'list ' . $case[1] . ' is 400' );
	}
	// Description clip.
	$d = run( 'wp_list_abilities', array( 'search' => 'zt/long-desc' ) );
	$dd = $d['abilities'][0]['description'];
	eq( strlen( $dd ), 300, 'description clipped to 300' );
	ok( '...' === substr( $dd, -3 ), 'clip marks the cut' );
	// Permission hints.
	$hint = function ( $name ) {
		$r = run( 'wp_list_abilities', array( 'search' => $name, 'per_page' => 100 ) );
		foreach ( $r['abilities'] as $row ) {
			if ( $row['name'] === $name ) {
				return $row['permission_hint'];
			}
		}
		return 'missing';
	};
	eq( $hint( 'zt/idem' ), 'allowed', 'hint allowed' );
	eq( $hint( 'zt/perm-false' ), 'denied', 'hint denied (false)' );
	eq( $hint( 'zt/perm-wperror' ), 'denied', 'hint denied (WP_Error)' );
	eq( $hint( 'zt/perm-throw' ), 'denied', 'hint denied (core turns a throw into WP_Error)' );
	eq( $hint( 'zt/perm-input' ), 'input_dependent', 'hint input_dependent' );
	$GLOBALS['filters']['wp_ability_permission_result'] = function () {
		throw new LogicException( 'filter blew up' );
	};
	eq( $hint( 'zt/idem' ), 'error', 'hint error when the permission path throws' );
	unset( $GLOBALS['filters']['wp_ability_permission_result'] );
	eq( zt_calls( 'zt/perm-false' ) + zt_calls( 'zt/idem' ), 0, 'listing never executes a callback' );
	// Weight (F10): listing ~200 abilities stays under 500 ms.
	$t0 = microtime( true );
	run( 'wp_list_abilities', array( 'per_page' => 100 ) );
	$ms = ( microtime( true ) - $t0 ) * 1000;
	ok( $ms < 500, 'list of ' . $visible . ' abilities took ' . round( $ms ) . ' ms (< 500)' );
	abilities_reset();
}

function test_get() {
	abilities_reset();
	$r = run( 'wp_get_ability', array( 'ability' => 'zt/schema-input' ) );
	noerr( $r, 'get runs' );
	foreach ( array( 'name', 'label', 'description', 'namespace', 'category', 'risk', 'annotations', 'has_input_schema', 'permission_hint', 'input_schema', 'output_schema', 'meta_mcp', 'gating' ) as $k ) {
		ok( array_key_exists( $k, $r ), 'get has ' . $k );
	}
	eq( $r['input_schema']['required'], array( 'n' ), 'full input schema returned' );
	eq( $r['output_schema'], array(), 'empty output schema returned as array' );
	eq( $r['namespace'], 'zt', 'namespace from name' );
	eq( $r['has_input_schema'], true, 'has_input_schema' );
	eq( $r['meta_mcp'], null, 'meta_mcp null when absent' );
	$p = run( 'wp_get_ability', array( 'ability' => 'zt/mcp-public' ) );
	eq( $p['meta_mcp'], array( 'public' => true ), 'meta_mcp passed through read-only' );
	$gating = array(
		'smart' => array(
			'zt/idem'        => array( false, false, false ),
			'zt/additive'    => array( true, false, false ),
			'zt/destroy'     => array( true, true, true ),
			'zt/ann-default' => array( true, true, true ),
		),
		'safe'  => array(
			'zt/idem'        => array( false, false, false ),
			'zt/additive'    => array( true, true, false ),
			'zt/destroy'     => array( true, true, true ),
			'zt/ann-default' => array( true, true, true ),
		),
		'yolo'  => array(
			'zt/idem'        => array( false, false, false ),
			'zt/additive'    => array( true, false, false ),
			'zt/destroy'     => array( true, false, true ),
			'zt/ann-default' => array( true, false, true ),
		),
	);
	foreach ( $gating as $mode => $rows ) {
		set_mode( $mode );
		foreach ( $rows as $name => $want ) {
			$g = run( 'wp_get_ability', array( 'ability' => $name ) );
			eq( $g['gating']['mode'], $mode, 'gating mode ' . $mode . ' ' . $name );
			eq( array( $g['gating']['needs_dry_run_false'], $g['gating']['needs_approval'], $g['gating']['admin_only'] ), $want, 'gating ' . $mode . ' ' . $name );
			eq( $g['gating']['risk'], $g['risk'], 'gating risk matches row ' . $mode . ' ' . $name );
		}
	}
	set_mode( 'smart' );
	foreach ( array( array( array(), 'missing ability' ), array( array( 'ability' => 'No/Caps' ), 'uppercase' ), array( array( 'ability' => 'noslash' ), 'no slash' ), array( array( 'ability' => 'a/b/c' ), 'two slashes' ), array( array( 'ability' => 7 ), 'integer' ), array( array( 'ability' => 'zt/idem', 'x' => 1 ), 'unknown argument' ) ) as $case ) {
		code( run( 'wp_get_ability', $case[0] ), 'bt_mcp_ability_bad_input', 'get refuses ' . $case[1] );
	}
	code( run( 'wp_get_ability', array( 'ability' => 'zt/nope' ) ), 'bt_mcp_ability_not_found', 'get unknown' );
	eq( edata( run( 'wp_get_ability', array( 'ability' => 'zt/nope' ) ), 'status' ), 404, 'get unknown is 404' );
	abilities_reset();
}

/* ================================================================== */
/* 6. permissions (F1)                                                 */
/* ================================================================== */

function test_permissions() {
	abilities_reset();
	foreach ( array( 'smart', 'safe', 'yolo' ) as $mode ) {
		set_mode( $mode );
		foreach ( array( 'zt/perm-false' => 'false', 'zt/perm-wperror' => 'wp_error', 'zt/perm-throw' => 'wp_error', 'zt/perm-nonbool' => 'false' ) as $name => $why ) {
			$r = ab( $name, array( 'dry_run' => false ) );
			code( $r, 'bt_mcp_ability_forbidden', $name . ' forbidden in ' . $mode );
			eq( edata( $r, 'status' ), 403, $name . ' 403 (' . $mode . ')' );
			eq( edata( $r, 'executed' ), false, $name . ' executed false (' . $mode . ')' );
			eq( edata( $r, 'why' ), $why, $name . ' why ' . $why . ' (' . $mode . ')' );
			$p = ab( $name, array( 'dry_run' => true ) );
			ok( is_array( $p ) && false === $p['permitted'] && false === $p['executed'], $name . ' preview reports permitted false (' . $mode . ')' );
		}
	}
	set_mode( 'smart' );
	foreach ( array( 'zt/perm-false', 'zt/perm-wperror', 'zt/perm-throw', 'zt/perm-nonbool' ) as $name ) {
		eq( zt_calls( $name ), 0, $name . ' callback counter 0' );
	}
	// Input-dependent: the pre-check and core both see the normalized input.
	$r = ab( 'zt/perm-input', array( 'input' => array( 'ok' => true ), 'dry_run' => false ) );
	noerr( $r, 'input-dependent allowed with ok true' );
	eq( is_array( $r ) ? $r['result']['input'] : null, array( 'ok' => true ), 'callback got the input' );
	code( ab( 'zt/perm-input', array( 'input' => array( 'ok' => false ), 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', 'input-dependent forbidden with ok false' );
	code( ab( 'zt/perm-input', array( 'dry_run' => false ) ), 'bt_mcp_ability_bad_input', 'input-dependent with no input: core validates input before permission' );
	eq( zt_calls( 'zt/perm-input' ), 1, 'input-dependent callback ran exactly once' );
	// Capability inside the ability: a subscriber cannot run an edit_posts ability.
	$GLOBALS['user_id']        = 3;
	$GLOBALS['caps']           = array( 'read' => true );
	$GLOBALS['options']['bt_mcp_admin_user'] = 1;
	code( ab( 'zt/perm-subscriber-no', array( 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', 'subscriber refused by the ability' );
	eq( zt_calls( 'zt/perm-subscriber-no' ), 0, 'subscriber: callback never ran' );
	abilities_reset();
	noerr( ab( 'zt/perm-subscriber-no', array( 'dry_run' => false ) ), 'admin allowed by the same ability' );
	// Short circuit: a third-party wp_pre_execute_ability filter cannot turn
	// a denied call into a success through the bridge.
	$GLOBALS['filters']['wp_pre_execute_ability'] = function ( $pre, $name ) {
		return 'pwned:' . $name;
	};
	$r = ab( 'zt/perm-false', array( 'dry_run' => false ) );
	code( $r, 'bt_mcp_ability_forbidden', 'short circuit filter cannot bypass the pre-check' );
	eq( zt_calls( 'zt/perm-false' ), 0, 'short circuit: callback still 0' );
	$r = ab( 'zt/idem', array( 'dry_run' => false ) );
	eq( is_array( $r ) ? $r['result'] : null, 'pwned:zt/idem', 'allowed call: core short circuit result passes through (documented)' );
	unset( $GLOBALS['filters']['wp_pre_execute_ability'] );
	// The site's own permission-result filter is part of core's check.
	$GLOBALS['filters']['wp_ability_permission_result'] = function ( $result, $name ) {
		return 'zt/idem' === $name ? false : $result;
	};
	code( ab( 'zt/idem', array( 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', 'site filter denial honored' );
	unset( $GLOBALS['filters']['wp_ability_permission_result'] );
	// Preview reports the same decision the acting call would get: a call
	// the permission refuses is refused, not parked.
	set_mode( 'smart' );
	$GLOBALS['filters']['wp_ability_permission_result'] = function ( $result, $name ) {
		return 'zt/destroy' === $name ? false : $result;
	};
	$p = ab( 'zt/destroy', array( 'dry_run' => true ) );
	ok( is_array( $p ) && false === $p['permitted'] && false === $p['would_need_approval'], 'preview: refused destructive ability does not report would_need_approval' );
	code( ab( 'zt/destroy', array( 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', 'acting: refused destructive ability is not parked' );
	$info = BT_MCP_Registry::get_tool_info( array( 'name' => 'wp_run_ability', 'arguments' => array( 'ability' => 'zt/destroy', 'dry_run' => false ) ) );
	ok( ! empty( $info['gating']['refused'] ) && 'bt_mcp_ability_forbidden' === $info['gating']['rule'], 'get-tool-info: a refused ability reports forbidden, not a run' );
	unset( $GLOBALS['filters']['wp_ability_permission_result'] );
	$p = ab( 'zt/destroy', array( 'dry_run' => true ) );
	ok( is_array( $p ) && true === $p['permitted'] && true === $p['would_need_approval'], 'preview: permitted destructive ability in Smart reports would_need_approval' );
	ok( is_array( $p ) && false === $p['untrusted_ack_required'], 'preview: no untrusted_ack_required on a clean caller' );
	// After an untrusted read, the preview only reports the ack when the acting call would reach that gate.
	update_user_meta( get_current_user_id(), BT_MCP_Registry::TAINT_META, array( 'generation' => 1, 'sources' => array( 'post_content' ), 'tools' => array( 'wp_get_post' ), 'since' => '2026-01-01', 'at' => '2026-01-01' ) );
	$p = ab( 'zt/destroy', array( 'dry_run' => true ) );
	ok( is_array( $p ) && true === $p['would_need_approval'] && false === $p['untrusted_ack_required'], 'preview: a destructive ability that parks in Smart does not report the ack gate' );
	set_mode( 'yolo' );
	$p = ab( 'zt/destroy', array( 'dry_run' => true ) );
	ok( is_array( $p ) && false === $p['would_need_approval'] && true === $p['untrusted_ack_required'], 'preview: in YOLO a tainted destructive call reports the ack gate' );
	$p = ab( 'zt/destroy', array( 'dry_run' => true, 'untrusted_ack' => true ) );
	ok( is_array( $p ) && false === $p['untrusted_ack_required'], 'preview: untrusted_ack clears the reported ack gate' );
	set_mode( 'smart' );
	BT_MCP_Registry::clear_untrusted_taint();
	$r = ab( 'zt/contradict', array( 'dry_run' => false ) );
	code( $r, 'bt_mcp_approval_pending', 'preview token: destructive call parks in Smart' );
	$tok = bt_mcp_test_owner_token( $r );
	$p   = ab( 'zt/contradict', array( 'dry_run' => true, 'approval_token' => $tok ) );
	ok( is_array( $p ) && false === $p['would_need_approval'], 'preview: an exact owner token clears would_need_approval' );
	noerr( ab( 'zt/contradict', array( 'dry_run' => false, 'approval_token' => $tok ) ), 'preview token: the preview did not consume the token' );
	// Core re-check: a permission that flips between the bridge pre-check and
	// core's own check inside execute() still stops the callback.
	$GLOBALS['flip'] = 0;
	$GLOBALS['filters']['wp_ability_permission_result'] = function ( $result, $name ) {
		if ( 'zt/idem' !== $name ) {
			return $result;
		}
		++$GLOBALS['flip'];
		return 1 === $GLOBALS['flip'];
	};
	$before = zt_calls( 'zt/idem' );
	$r      = ab( 'zt/idem', array( 'dry_run' => false ) );
	code( $r, 'bt_mcp_ability_forbidden', 'core re-check denial maps to forbidden' );
	eq( edata( $r, 'executed' ), false, 'core re-check: executed false' );
	eq( edata( $r, 'why' ), 'core', 'core re-check: why core' );
	eq( $GLOBALS['flip'], 2, 'permission checked twice (bridge, then core)' );
	eq( zt_calls( 'zt/idem' ), $before, 'core re-check: callback never ran' );
	unset( $GLOBALS['filters']['wp_ability_permission_result'] );
	eq( get_current_user_id(), 1, 'current user unchanged' );
	abilities_reset();
}

/* ================================================================== */
/* 7. modes (F4): section 6 matrix with the fixture                      */
/* ================================================================== */

function test_modes() {
	abilities_reset();
	zqfix_activate_once();
	$abilities = array(
		'read'        => array( 'zqfix/read-count', array() ),
		'additive'    => array( 'zqfix/add-note', array( 'input' => array( 'text' => 'hello' ) ) ),
		'destructive' => array( 'zqfix/wipe-notes', array() ),
		'unknown'     => array( 'zqfix/mystery', array() ),
	);
	foreach ( array( 'safe', 'smart', 'yolo' ) as $mode ) {
		foreach ( $abilities as $risk => $spec ) {
			abilities_reset();
			set_mode( $mode );
			list( $name, $extra ) = $spec;
			$label = $mode . ' ' . $risk;
			$c0    = zqfix_calls( $name );
			// Preview: always free, never executes, never parks.
			$p = ab( $name, $extra + array( 'dry_run' => true ) );
			ok( is_array( $p ) && false === $p['executed'] && true === $p['dry_run'], $label . ': explicit preview executes nothing' );
			eq( is_array( $p ) ? $p['would_need_approval'] : null, bt_mcp_abilities_needs_approval( $mode, $risk ), $label . ': preview reports would_need_approval' );
			eq( is_array( $p ) ? $p['admin_only'] : null, in_array( $risk, array( 'destructive', 'unknown' ), true ), $label . ': preview reports admin_only' );
			$d = ab( $name, $extra );
			if ( 'read' === $risk ) {
				ok( is_array( $d ) && true === $d['executed'], $label . ': default acts (read needs no dry run)' );
			} else {
				ok( is_array( $d ) && false === $d['executed'], $label . ': default is a preview' );
				ok( is_array( $d ) && isset( $d['next'] ) && false !== strpos( $d['next'], 'dry_run false' ), $label . ': preview says how to act' );
				if ( 'additive' !== $risk ) {
					ok( false !== strpos( $d['next'], 'wp_create_snapshot' ), $label . ': destructive preview points at snapshots' );
				}
			}
			eq( pending_rows(), array(), $label . ': previews never park' );
			$c1 = zqfix_calls( $name );
			eq( $c1 - $c0, 'read' === $risk ? 1 : 0, $label . ': preview callback count' );
			// Acting call.
			$a    = ab( $name, $extra + array( 'dry_run' => false ) );
			$need = bt_mcp_abilities_needs_approval( $mode, $risk );
			if ( ! $need ) {
				ok( is_array( $a ) && true === $a['executed'], $label . ': acts without approval' );
				eq( zqfix_calls( $name ) - $c1, 1, $label . ': callback ran once' );
				eq( pending_rows(), array(), $label . ': nothing parked' );
				continue;
			}
			eq( zqfix_calls( $name ), $c1, $label . ': parked call did not run' );
			if ( 'safe' === $mode ) {
				code( $a, 'bt_mcp_approval_required', $label . ': Safe asks for a token' );
				eq( edata( $a, 'status' ), 409, $label . ': 409' );
				$token = bt_mcp_test_owner_token( $a );
				ok( is_string( $token ) && preg_match( '/^[0-9a-f]{48}$/', $token ), $label . ': token issued' );
				if ( 'additive' !== $risk ) {
					ok( false !== strpos( (string) edata( $a, 'reason' ), 'wp_create_snapshot' ), $label . ': approval prompt points at wp_create_snapshot' );
				}
				eq( edata( $a, 'rule' ), array( 'additive' => 'AA', 'destructive' => 'AD', 'unknown' => 'AU' )[ $risk ], $label . ': rule id' );
				// Arg binding: the token fits only this user, ability and input.
				if ( 'additive' === $risk ) {
					code( ab( $name, array( 'input' => array( 'text' => 'other' ), 'dry_run' => false, 'approval_token' => $token ) ), 'bt_mcp_approval_invalid', $label . ': token bound to input' );
				}
				code( ab( 'zt/destroy', array( 'dry_run' => false, 'approval_token' => $token ) ), 'bt_mcp_approval_invalid', $label . ': token bound to ability' );
				eq( zt_calls( 'zt/destroy' ), 0, $label . ': wrong-ability token ran nothing' );
				$ok = ab( $name, $extra + array( 'dry_run' => false, 'approval_token' => $token ) );
				ok( is_array( $ok ) && true === $ok['executed'], $label . ': acts with the token' );
				eq( zqfix_calls( $name ) - $c1, 1, $label . ': ran once with the token' );
				code( ab( $name, $extra + array( 'dry_run' => false, 'approval_token' => $token ) ), 'bt_mcp_approval_used', $label . ': token single use' );
				eq( zqfix_calls( $name ) - $c1, 1, $label . ': reuse did not run' );
				// Expiry.
				$e  = ab( $name, $extra + array( 'dry_run' => false ) );
				$t2 = bt_mcp_test_owner_token( $e );
				$rows = get_option( 'bt_mcp_approvals', array() );
				foreach ( $rows as $i => $row ) {
					$rows[ $i ]['expires'] = time() - 5;
				}
				update_option( 'bt_mcp_approvals', $rows );
				code( ab( $name, $extra + array( 'dry_run' => false, 'approval_token' => $t2 ) ), 'bt_mcp_approval_expired', $label . ': expired token refused' );
				eq( zqfix_calls( $name ) - $c1, 1, $label . ': expired token did not run' );
			} else {
				code( $a, 'bt_mcp_approval_pending', $label . ': Smart parks for approval' );
				eq( edata( $a, 'status' ), 202, $label . ': 202' );
				eq( edata( $a, 'rule' ), 'destructive' === $risk ? 'AD' : 'AU', $label . ': rule id' );
				ok( false !== strpos( $a->get_error_message(), 'wp_create_snapshot' ), $label . ': approval prompt points at wp_create_snapshot' );
				$rows = pending_rows();
				eq( count( $rows ), 1, $label . ': one queue row' );
				$id = edata( $a, 'approval_id' );
				// Repeating the call does not run it either.
				code( ab( $name, $extra + array( 'dry_run' => false ) ), 'bt_mcp_approval_pending', $label . ': repeat still parks' );
				eq( zqfix_calls( $name ), $c1, $label . ': repeat did not run' );
				// The owner approves: it runs once, as the caller, through execute().
				$sum = BT_MCP_Queue::approve( $id );
				noerr( $sum, $label . ': owner approval' );
				eq( is_array( $sum ) ? $sum['status'] : null, 'executed', $label . ': approval executed' );
				eq( zqfix_calls( $name ) - $c1, 1, $label . ': ran once after approval' );
				eq( get_current_user_id(), 1, $label . ': user restored after approval' );
			}
		}
	}
	// Admin pin: destructive and unknown need the designated admin in every
	// mode, previews included; read and additive do not.
	foreach ( array( 'safe', 'smart', 'yolo' ) as $mode ) {
		abilities_reset();
		set_mode( $mode );
		$GLOBALS['user_id'] = 2; // Editor; the global caps fixture grants manage_options, so only the pin stops it.
		foreach ( array( 'zqfix/wipe-notes' => 'destructive', 'zqfix/mystery' => 'unknown' ) as $name => $risk ) {
			$c0 = zqfix_calls( $name );
			foreach ( array( array( 'dry_run' => false ), array( 'dry_run' => true ), array() ) as $extra ) {
				$r = ab( $name, $extra );
				code( $r, 'bt_mcp_admin_only', $mode . ' ' . $risk . ': non-admin pinned (' . wp_json_encode( $extra ) . ')' );
				eq( edata( $r, 'executed' ), false, $mode . ' ' . $risk . ': pinned executed false' );
			}
			code( bt_mcp_handle_wp_run_ability( array( 'ability' => $name, 'dry_run' => false ) ), 'bt_mcp_admin_only', $mode . ' ' . $risk . ': direct handler also pins' );
			eq( zqfix_calls( $name ), $c0, $mode . ' ' . $risk . ': pinned call never ran' );
		}
		eq( pending_rows(), array(), $mode . ': pinned calls never park' );
		$r = ab( 'zqfix/read-count' );
		ok( is_array( $r ) && true === $r['executed'], $mode . ': non-admin read runs' );
		$r = ab( 'zqfix/add-note', array( 'input' => array( 'text' => 'ed' ), 'dry_run' => false ) );
		if ( 'safe' === $mode ) {
			code( $r, 'bt_mcp_approval_required', 'safe: non-admin additive asks for approval' );
		} else {
			ok( is_array( $r ) && true === $r['executed'], $mode . ': non-admin additive acts' );
		}
		$GLOBALS['options']['bt_mcp_admin_user']      = 0;
		$GLOBALS['options']['bt_mcp_connecting_user'] = 0;
		$GLOBALS['user_id'] = 1;
		code( ab( 'zqfix/wipe-notes', array( 'dry_run' => false ) ), 'bt_mcp_admin_only', $mode . ': no designated admin means nobody runs destructive' );
	}
	// Pin is re-checked when an approved row replays: the caller (user 1)
	// lost the admin pin after parking, so the replay as user 1 is refused.
	abilities_reset();
	set_mode( 'smart' );
	$a  = ab( 'zqfix/wipe-notes', array( 'dry_run' => false ) );
	$id = edata( $a, 'approval_id' );
	$c0 = zqfix_calls( 'zqfix/wipe-notes' );
	$GLOBALS['user_id'] = 2;
	code( BT_MCP_Queue::approve( $id ), 'bt_mcp_admin_only', 'a non-designated admin cannot decide' );
	$GLOBALS['options']['bt_mcp_admin_user'] = 2;
	$sum = BT_MCP_Queue::approve( $id );
	eq( is_array( $sum ) ? $sum['status'] : null, 'failed', 'replay as a caller who lost the pin fails' );
	eq( zqfix_calls( 'zqfix/wipe-notes' ), $c0, 'pin-less replay never ran' );
	eq( get_current_user_id(), 2, 'approver restored after the replay' );
	$GLOBALS['options']['bt_mcp_admin_user'] = 1;
	$GLOBALS['user_id'] = 1;
	$sum = BT_MCP_Queue::approve( $id );
	eq( is_array( $sum ) ? $sum['status'] : null, 'executed', 'retry by the restored admin executes' );
	eq( zqfix_calls( 'zqfix/wipe-notes' ) - $c0, 1, 'approved row ran once' );
	code( BT_MCP_Queue::approve( $id ), 'bt_mcp_approval_not_pending', 'an executed row cannot be approved twice' );
	eq( zqfix_calls( 'zqfix/wipe-notes' ) - $c0, 1, 'second approve did not run' );
	// Safe additive with no queue: refused (the owner cannot review it), no
	// agent-visible token fallback, nothing runs.
	abilities_reset();
	set_mode( 'safe' );
	update_option( 'bt_mcp_queue_disabled', '1' );
	$c0 = zqfix_calls( 'zqfix/add-note' );
	$nq = ab( 'zqfix/add-note', array( 'input' => array( 'text' => 'q' ), 'dry_run' => false ) );
	code( $nq, 'bt_mcp_approval_unavailable', 'safe additive without a queue: refused, no token fallback' );
	ok( is_wp_error( $nq ) && ! array_key_exists( 'approval_token', $nq->get_error_data() ), 'safe additive without a queue: no token in the refusal' );
	eq( zqfix_calls( 'zqfix/add-note' ), $c0, 'safe additive without a queue: never ran' );
	abilities_reset();
}

/** Activate the fixture plugin once per pass. */
function zqfix_activate_once() {
	if ( ! wp_has_ability( 'zqfix/read-count' ) ) {
		zqfix_activate();
	}
}

/* ================================================================== */
/* 8. errors: section 4.3 map, executed flag                           */
/* ================================================================== */

function test_errors() {
	abilities_reset();
	$e = ab( 'zt/nope', array( 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_not_found', 'map: unknown' );
	eq( array( edata( $e, 'status' ), edata( $e, 'executed' ) ), array( 404, false ), 'map: not found 404, executed false' );
	// Bad input, core reason passed through.
	$e = ab( 'zt/schema-input', array( 'input' => array( 'n' => 0 ), 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_bad_input', 'map: invalid input' );
	eq( edata( $e, 'core_code' ), 'ability_invalid_input', 'map: core code kept' );
	ok( false !== strpos( $e->get_error_message(), 'invalid input' ) && false !== strpos( $e->get_error_message(), 'n' ), 'map: core reason passed through' );
	eq( array( edata( $e, 'status' ), edata( $e, 'executed' ) ), array( 400, false ), 'map: bad input 400, executed false' );
	code( ab( 'zt/schema-input', array( 'input' => array( 'n' => 2, 'extra' => 1 ), 'dry_run' => false ) ), 'bt_mcp_ability_bad_input', 'map: additionalProperties enforced by core' );
	code( ab( 'zt/schema-input', array( 'input' => array(), 'dry_run' => false ) ), 'bt_mcp_ability_bad_input', 'map: required enforced by core' );
	code( ab( 'zt/schema-input', array( 'input' => 'n=2', 'dry_run' => false ) ), 'bt_mcp_ability_bad_input', 'map: wrong input type' );
	eq( zt_calls( 'zt/schema-input' ), 0, 'bad input never ran' );
	$ok = ab( 'zt/schema-input', array( 'input' => array( 'n' => 4 ), 'dry_run' => false ) );
	eq( is_array( $ok ) ? $ok['result'] : null, array( 'n' => 8 ), 'valid input runs' );
	$e = ab( 'zt/idem', array( 'input' => array( 'x' => 1 ), 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_bad_input', 'map: missing input schema' );
	eq( edata( $e, 'core_code' ), 'ability_missing_input_schema', 'map: missing schema core code' );
	$n = ab( 'zt/idem', array( 'input' => array(), 'dry_run' => false ) );
	ok( is_array( $n ) && true === $n['executed'], 'empty object input for a schemaless ability means no input' );
	$n = ab( 'zt/idem', array( 'input' => null, 'dry_run' => false ) );
	ok( is_array( $n ) && true === $n['executed'], 'null input for a schemaless ability' );
	$d = ab( 'zt/default-input', array( 'dry_run' => false ) );
	eq( is_array( $d ) ? $d['result'] : null, array( 'got' => array( 'n' => 3 ) ), 'schema default applied by core normalize' );
	$s = ab( 'zt/string-input', array( 'input' => 'abc' ) );
	eq( is_array( $s ) ? $s['result'] : null, 'ABC', 'scalar input schema' );
	code( ab( 'zt/string-input', array( 'input' => 'abcdef' ) ), 'bt_mcp_ability_bad_input', 'scalar maxLength enforced' );
	// Preview of invalid input reports it instead of failing.
	$p = ab( 'zt/schema-input', array( 'input' => array( 'n' => 0 ) ) );
	ok( is_array( $p ) && false === $p['input_valid'] && 'ability_invalid_input' === $p['input_error']['code'], 'preview reports input_error' );
	eq( is_array( $p ) ? $p['permitted'] : null, false, 'preview skips permission on invalid input' );
	$p = ab( 'zt/schema-input', array( 'input' => array( 'n' => 1 ) ) );
	ok( is_array( $p ) && true === $p['input_valid'] && true === $p['permitted'] && ! isset( $p['input_error'] ), 'preview of valid input' );
	// Bridge argument errors.
	foreach ( array(
		array( array( 'dry_run' => false ), 'missing ability' ),
		array( array( 'ability' => 'BAD', 'dry_run' => false ), 'bad name' ),
		array( array( 'ability' => array( 'zt/idem' ) ), 'array name' ),
		array( array( 'ability' => 'zt/idem', 'dry_run' => 'false' ), 'dry_run string' ),
		array( array( 'ability' => 'zt/idem', 'dry_run' => 0 ), 'dry_run 0' ),
		array( array( 'ability' => 'zt/idem', 'run' => true ), 'unknown argument' ),
		array( array( 'ability' => 'zt/string-input', 'input' => str_repeat( 'x', 70000 ) ), 'input over 64 KB' ),
		array( array( 'ability' => 'zt/string-input', 'input' => INF ), 'input not JSON-encodable' ),
	) as $case ) {
		$e = run( 'wp_run_ability', $case[0] );
		code( $e, 'bt_mcp_ability_bad_input', 'bridge refuses ' . $case[1] );
		eq( edata( $e, 'executed' ), false, 'bridge ' . $case[1] . ' executed false' );
	}
	// Forbidden.
	$e = ab( 'zt/perm-false', array( 'dry_run' => false ) );
	eq( array( $e->get_error_code(), edata( $e, 'status' ), edata( $e, 'executed' ) ), array( 'bt_mcp_ability_forbidden', 403, false ), 'map: forbidden' );
	// Callback WP_Error: executed true, own code kept, unknown effect.
	$e = ab( 'zt/fail', array( 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_failed', 'map: callback WP_Error' );
	eq( array( edata( $e, 'status' ), edata( $e, 'executed' ), edata( $e, 'ability_code' ) ), array( 502, true, 'zt_boom' ), 'map: failed 502, executed true, ability code' );
	ok( false !== strpos( $e->get_error_message(), 'Boom bold.' ) && false === strpos( $e->get_error_message(), '<b>' ), 'map: ability message kept, tags stripped' );
	eq( edata( $e, 'retry' ), 'idempotent: false, do not repeat blindly', 'map: retry hint for a non-idempotent ability' );
	eq( zt_calls( 'zt/fail' ), 1, 'failed callback ran once' );
	// A callback that returns a core-looking code is still a failure after execution.
	foreach ( array( 'zt/fake-perm-code' => 'ability_invalid_permissions', 'zt/fake-input-code' => 'ability_invalid_input' ) as $name => $core ) {
		$e = ab( $name, array( 'dry_run' => false ) );
		code( $e, 'bt_mcp_ability_failed', $name . ': callback error with a core code is a failure, not a refusal' );
		eq( edata( $e, 'executed' ), true, $name . ': executed true (callback ran)' );
		eq( edata( $e, 'ability_code' ), $core, $name . ': code kept' );
		eq( zt_calls( $name ), 1, $name . ': ran once' );
	}
	// Callback threw: core catches it, effects unknown.
	$e = ab( 'zt/throws', array( 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_failed', 'map: callback exception' );
	eq( array( edata( $e, 'executed' ), edata( $e, 'ability_code' ) ), array( true, 'ability_callback_exception' ), 'map: exception executed true' );
	eq( abilities_stub_action_count( 'wp_before_execute_ability' ), 0, 'observer hook removed after a throw' );
	// Bad output after a real run.
	$e = ab( 'zt/bad-output', array( 'dry_run' => false ) );
	code( $e, 'bt_mcp_ability_bad_output', 'map: invalid output' );
	eq( array( edata( $e, 'status' ), edata( $e, 'executed' ) ), array( 502, true ), 'map: bad output 502, executed true' );
	eq( zt_calls( 'zt/bad-output' ), 1, 'bad output: callback did run' );
	// Throwable escaping core: existing handler exception path, audit closed.
	$GLOBALS['filters']['wp_ability_normalize_input'] = function () {
		throw new LogicException( 'normalize filter blew up' );
	};
	$rows0 = count( $GLOBALS['audit_rows'] );
	$e     = ab( 'zt/idem', array( 'dry_run' => false ) );
	code( $e, 'bt_mcp_handler_exception', 'map: Throwable is the existing handler exception' );
	eq( edata( $e, 'status' ), 500, 'map: exception 500' );
	$last = $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ];
	eq( array( $last['result'], 0 === strpos( $last['detail'], 'exception:LogicException' ) ), array( 'error', true ), 'map: exception closes the audit row' );
	eq( count( $GLOBALS['audit_rows'] ) - $rows0, 1, 'map: exception leaves one row' );
	unset( $GLOBALS['filters']['wp_ability_normalize_input'] );
	// Kill switch.
	foreach ( array( '0', 'off', 'no', 'false', false ) as $off ) {
		update_option( 'bt_mcp_abilities_bridge', $off );
		foreach ( array( 'wp_list_abilities' => array(), 'wp_get_ability' => array( 'ability' => 'zt/idem' ), 'wp_run_ability' => array( 'ability' => 'zt/idem', 'dry_run' => false ) ) as $tool => $args ) {
			$e = run( $tool, $args );
			code( $e, 'bt_mcp_bridge_disabled', $tool . ' off (' . var_export( $off, true ) . ')' );
		}
		$s = BT_MCP_Registry::search_tools( array( 'q' => 'zt/idem' ) );
		eq( isset( $s['abilities'] ) ? $s['abilities'] : 'missing', array(), 'search-tools returns no ability rows when off (' . var_export( $off, true ) . ')' );
	}
	foreach ( array( '1', 'on', true ) as $on ) {
		update_option( 'bt_mcp_abilities_bridge', $on );
		noerr( run( 'wp_list_abilities' ), 'bridge on (' . var_export( $on, true ) . ')' );
	}
	abilities_reset();
	ok( bt_mcp_abilities_enabled(), 'missing option means on (D9)' );
	// Admin switch writes, reads back and audits.
	noerr( BT_MCP_Admin::apply_bridge( false ), 'admin switch off' );
	eq( get_option( 'bt_mcp_abilities_bridge' ), '0', 'admin switch stored 0' );
	code( run( 'wp_list_abilities' ), 'bt_mcp_bridge_disabled', 'admin switch takes effect' );
	$last = $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ];
	eq( $last['tool_name'], 'wp_list_abilities', 'disabled call audited' );
	noerr( BT_MCP_Admin::apply_bridge( true ), 'admin switch on' );
	noerr( run( 'wp_list_abilities' ), 'back on' );
	$admin_rows = array_filter( $GLOBALS['audit_rows'], function ( $r ) { return 'bt-mcp/admin-bridge' === $r['tool_name']; } );
	eq( count( $admin_rows ), 2, 'both switch changes audited' );
	// The switch is not reachable from tools (bt_mcp_* settings are refused).
	update_option( 'bt_mcp_abilities_bridge', '0' );
	$r = run( 'wp_rest_write', array( 'route' => '/wp/v2/settings', 'params' => array( 'bt_mcp_abilities_bridge' => '1' ) ) );
	code( $r, 'bt_mcp_setting_refused', 'rest write cannot flip the bridge switch' );
	eq( get_option( 'bt_mcp_abilities_bridge' ), '0', 'switch unchanged' );
	ok( false !== strpos( $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-snapshots-write.php'], "'bt_mcp_abilities_bridge'," ), 'a snapshot restore keeps the switch' );
	// Uninstall moved into BT_MCP_Lifecycle (shared with the tests).
	ok( false !== strpos( $GLOBALS['plugin_sources']['includes/class-bt-mcp-lifecycle.php'], "'bt_mcp_abilities_bridge'," ), 'uninstall removes the switch' );
	abilities_reset();
}

/* ================================================================== */
/* 9. output (F9)                                                      */
/* ================================================================== */

function test_output() {
	abilities_reset();
	$r = ab( 'zt/big' );
	ok( is_array( $r ) && true === $r['result_truncated'], 'big result truncated' );
	eq( is_array( $r ) ? strlen( $r['result'] ) : 0, 262144, 'truncated to 256 KB' );
	ok( is_array( $r ) && $r['result_bytes'] > 262144, 'result_bytes is the full size' );
	eq( is_array( $r ) ? $r['executed'] : null, true, 'truncated result still executed' );
	$x = ab( 'zt/exact' );
	ok( is_array( $x ) && false === $x['result_truncated'] && 262144 === $x['result_bytes'], 'exactly 256 KB is not truncated' );
	$e = ab( 'zt/no-json' );
	code( $e, 'bt_mcp_ability_bad_output', 'non-encodable result' );
	eq( edata( $e, 'executed' ), true, 'non-encodable: executed true' );
	eq( zt_calls( 'zt/no-json' ), 1, 'non-encodable: ran once' );
	$s = ab( 'zt/secrets' );
	ok( is_array( $s ), 'secrets result returned' );
	$res = $s['result'];
	eq( $res['site'], 'ok', 'plain values kept' );
	eq( $res['meta_key'], 'keep', 'meta_key is not a secret' );
	eq( $res['db']['host'], 'localhost', 'nested plain value kept' );
	foreach ( array( 'password' => $res['password'], 'DB_PASSWORD' => $res['db']['DB_PASSWORD'], 'auth_salt' => $res['db']['auth_salt'], 'api_key' => $res['api_key'], 'license_key' => $res['license_key'], 'tokens' => $res['tokens'], 'hash value' => $res['hash'], 'list secret' => $res['list'][0]['secret'] ) as $k => $v ) {
		eq( $v, BT_MCP_Undo::MASK, $k . ' masked' );
	}
	eq( $res['list'][0]['name'], 'n', 'nested list plain value kept' );
	eq( $s['redacted_keys'], 8, 'redacted_keys counts every mask' );
	$json = wp_json_encode( $s );
	foreach ( array( 'hunter2', 'k-123', 'LIC-VALUE-9', '$P$Babcdef', 'refresh_token' ) as $secret ) {
		ok( false === strpos( $json, $secret ), 'secret ' . $secret . ' absent from the response' );
	}
	// Whole-token key matching: the secret word must be the name's head.
	$seo = ab( 'zt/seo-settings' );
	ok( is_array( $seo ), 'seo settings result returned' );
	$sr = is_array( $seo ) ? $seo['result'] : array();
	eq( $sr['titles']['noindex_password_protected'], true, 'Rank Math titles.noindex_password_protected passes through' );
	eq( $sr['titles.noindex_password_protected'], 'on', 'dotted noindex_password_protected key passes through' );
	eq( $sr['general']['password_reset_enabled'], false, 'password_reset_enabled flag passes through' );
	eq( $sr['titles']['pt_post_title'], '%title%', 'seo plain value kept' );
	eq( $sr['general']['indexnow_api_key'], BT_MCP_Undo::MASK, 'indexnow_api_key still masked' );
	eq( is_array( $seo ) ? $seo['redacted_keys'] : null, 1, 'seo settings: only the api key counted' );
	ok( false === strpos( wp_json_encode( $seo ), 'IDXNOW-KEY-4471' ), 'indexnow key absent from the response' );
	foreach ( array( 'password', 'DB_PASSWORD', 'passwd', 'smtp_pass', 'client_secret', 'refresh_token', 'access_token', 'accessToken', 'clientSecret', 'api_key', 'indexnow_api_key', 'indexnowApiKey', 'license_key', 'AUTH_KEY', 'auth_salt', 'session_tokens', 'password_hash', 'token_value', 'wp_auth_cookie', 'apikey' ) as $k ) {
		eq( BT_MCP_Undo::secret_key( $k ), true, 'secret_key: ' . $k );
	}
	foreach ( array( 'noindex_password_protected', 'titles.noindex_password_protected', 'noindexPasswordProtected', 'password_reset_enabled', 'token_expires', 'secret_question_enabled', 'api_key_set', 'meta_key', 'option_key', 'key', 'keywords', 'passage', 'tokenizer', 'site' ) as $k ) {
		eq( BT_MCP_Undo::secret_key( $k ), false, 'not secret_key: ' . $k );
	}
	$o = ab( 'zt/object-result' );
	eq( is_array( $o ) ? $o['result'] : null, array( 'a' => 1, 'token' => BT_MCP_Undo::MASK ), 'object result masked too' );
	$n = ab( 'zt/scalar' );
	eq( is_array( $n ) ? array( $n['result'], $n['redacted_keys'], $n['result_bytes'] ) : null, array( 42, 0, 2 ), 'scalar result' );
	$i = ab( 'zt/idem' );
	eq( array( $i['idempotent'], $i['retry'] ), array( true, 'idempotent: true, safe to repeat' ), 'idempotent hint' );
	ok( is_int( $i['duration_ms'] ) && $i['duration_ms'] >= 0, 'duration_ms reported' );
	eq( $i['mode'], 'smart', 'mode in result' );
	eq( array_keys( $i ), array( 'ability', 'risk', 'executed', 'result', 'result_bytes', 'result_truncated', 'redacted_keys', 'idempotent', 'retry', 'duration_ms', 'mode' ), 'acted result shape' );
	$p = ab( 'zt/additive' );
	eq( array_keys( $p ), array( 'ability', 'risk', 'executed', 'dry_run', 'input_valid', 'permitted', 'would_need_approval', 'untrusted_ack_required', 'admin_only', 'mode', 'next' ), 'preview result shape' );
	abilities_reset();
}

/* ================================================================== */
/* 10. audit                                                           */
/* ================================================================== */

function test_audit() {
	abilities_reset();
	set_mode( 'smart' );
	$secret = 'ZT-SECRET-INPUT-7781';
	$cases  = array(
		array( 'wp_list_abilities', array(), 'ok' ),
		array( 'wp_get_ability', array( 'ability' => 'zt/idem' ), 'ok' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/idem' ), 'ok' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/schema-input', 'input' => array( 'n' => 2, 'note' => $secret ) ), 'ok' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/schema-input', 'input' => array( 'n' => 2, 'note' => $secret ), 'dry_run' => false ), 'error' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/perm-false', 'dry_run' => false ), 'error' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/nope', 'dry_run' => false ), 'error' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/destroy', 'dry_run' => false ), 'parked' ),
		array( 'wp_run_ability', array( 'ability' => 'zt/fail', 'dry_run' => false ), 'error' ),
		array( 'wp_get_ability', array( 'ability' => 'bt-mcp/echo-self' ), 'error' ),
	);
	foreach ( $cases as $case ) {
		$n0 = count( $GLOBALS['audit_rows'] );
		run( $case[0], $case[1] );
		$rows = array_slice( $GLOBALS['audit_rows'], $n0 );
		$what = $case[0] . ' ' . wp_json_encode( $case[1] );
		eq( count( $rows ), 1, 'one audit row: ' . $what );
		if ( ! $rows ) {
			continue;
		}
		$row = $rows[0];
		eq( $row['result'], $case[2], 'audit result: ' . $what );
		eq( $row['tool_name'], $case[0], 'audit tool: ' . $what );
		if ( isset( $case[1]['ability'] ) ) {
			eq( $row['target'], 'ability=' . $case[1]['ability'], 'audit target: ' . $what );
		}
		ok( (bool) preg_match( '/^[0-9a-f]{64}$/', $row['args_hash'] ), 'audit args hashed: ' . $what );
		ok( false === strpos( serialize( $row ), $secret ), 'audit holds no cleartext input: ' . $what );
	}
	// A pinned denial is one denied row.
	$GLOBALS['user_id'] = 2;
	$n0 = count( $GLOBALS['audit_rows'] );
	ab( 'zt/destroy', array( 'dry_run' => false ) );
	$rows = array_slice( $GLOBALS['audit_rows'], $n0 );
	eq( count( $rows ), 1, 'pin denial: one row' );
	eq( $rows ? array( $rows[0]['result'], $rows[0]['detail'] ) : null, array( 'denied', 'bt_mcp_admin_only' ), 'pin denial row' );
	$GLOBALS['user_id'] = 1;
	// Crash record: an acting call opens its row before execute().
	$GLOBALS['seen_open'] = null;
	$GLOBALS['filters']['wp_pre_execute_ability'] = function ( $pre ) {
		$last                  = $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ];
		$GLOBALS['seen_open']  = $last['result'];
		return $pre;
	};
	ab( 'zt/idem', array( 'dry_run' => false ) );
	unset( $GLOBALS['filters']['wp_pre_execute_ability'] );
	eq( $GLOBALS['seen_open'], 'attempt', 'audit row is open (attempt) while the ability runs' );
	$last = $GLOBALS['audit_rows'][ count( $GLOBALS['audit_rows'] ) - 1 ];
	eq( $last['result'], 'ok', 'and closed after' );
	// Undo: no fake undo row for an ability.
	eq( isset( $GLOBALS['tables']['wp_bt_mcp_undo'] ) ? count( $GLOBALS['tables']['wp_bt_mcp_undo'] ) : 0, 0, 'no undo rows claimed for abilities' );
	abilities_reset();
}

/* ================================================================== */
/* 11. no elevation (F2)                                               */
/* ================================================================== */

function test_no_elevation() {
	abilities_reset();
	$src  = $GLOBALS['plugin_sources']['includes/tools/class-bt-mcp-handlers-abilities.php'];
	$code = preg_replace( '#/\*.*?\*/#s', '', $src );
	$code = preg_replace( '#^\s*//.*$#m', '', $code );
	foreach ( array( 'wp_set_current_user', 'add_filter', 'remove_filter', 'wp_ability_permission_result', 'wp_pre_execute_ability', 'user_has_cap', 'map_meta_cap', 'execute_callback', 'permission_callback', 'Reflection', 'call_user_func', 'Closure::bind', '->invoke_callback', '->do_execute', 'grant_super_admin', 'set_role', 'add_cap' ) as $needle ) {
		ok( false === stripos( $code, $needle ), 'bridge code never uses ' . $needle );
	}
	eq( substr_count( $code, '->execute(' ), 1, 'exactly one execute() call' );
	eq( substr_count( $code, '->check_permissions(' ), 1, 'one check_permissions() call (the guarded helper)' );
	preg_match_all( "/add_action\(\s*'([^']+)'/", $code, $m );
	eq( $m[1], array( 'wp_before_execute_ability' ), 'the only hook is the observation action' );
	preg_match_all( "/remove_action\(\s*'([^']+)'/", $code, $m );
	eq( $m[1], array( 'wp_before_execute_ability' ), 'and it is removed again' );
	ok( false !== strpos( $code, 'finally' ), 'removal sits in finally' );
	ok( false === strpos( $code, 'BT_MCP_Queue::' ), 'bridge never touches the queue' );
	ok( false === strpos( $code, "update_option" ) && false === strpos( $code, 'delete_option' ), 'bridge writes no options' );
	// Runtime: the user never changes and no hook leaks, across every outcome.
	foreach ( array( 'zt/idem', 'zt/perm-false', 'zt/throws', 'zt/fail', 'zt/bad-output', 'zt/nope' ) as $name ) {
		ab( $name, array( 'dry_run' => false ) );
		eq( get_current_user_id(), 1, 'user unchanged after ' . $name );
		eq( abilities_stub_action_count( 'wp_before_execute_ability' ), 0, 'no hook left after ' . $name );
	}
	// The shared-gate change: static tools are byte-identical in behavior.
	foreach ( array( 'wp_delete_user', 'wp_update_plugin', 'wp_list_posts', 'wp_save_snippet' ) as $tool ) {
		eq( BT_MCP_Capabilities::check_call_risk( $tool, array( 'ability' => 'zt/destroy' ) ), true, $tool . ': per-call pin ignores an ability arg on a static tool' );
	}
	abilities_reset();
}

/* ================================================================== */
/* 12. zero-plugin-code operator test (section 8, F3)                  */
/* ================================================================== */

function test_zero_plugin_code() {
	abilities_reset();
	set_mode( 'smart' );
	// The fixture namespace appears in no Second Shift file.
	$mentions = array();
	foreach ( $GLOBALS['plugin_sources'] as $rel => $src ) {
		if ( false !== stripos( $src, 'zqfix' ) || false !== stripos( $src, 'zq fixture' ) ) {
			$mentions[] = $rel;
		}
	}
	eq( $mentions, array(), 'no BT-MCP file mentions the fixture' );
	ok( count( $GLOBALS['plugin_sources'] ) > 50, 'scanned ' . count( $GLOBALS['plugin_sources'] ) . ' plugin files' );
	if ( wp_has_ability( 'zqfix/read-count' ) ) {
		zqfix_deactivate();
	}
	// Move 1: list before the fixture.
	$before = run( 'wp_list_abilities', array( 'per_page' => 100, 'namespace' => 'zqfix' ) );
	eq( $before['total'], 0, 'move 1: no fixture abilities before activation' );
	$all0 = run( 'wp_list_abilities' );
	$tot0 = $all0['total'];
	// Move 2: activate. +7 visible (the 6 table abilities plus lies-readonly), hidden absent.
	zqfix_activate();
	$after = run( 'wp_list_abilities', array( 'per_page' => 100, 'namespace' => 'zqfix' ) );
	eq( list_names( $after ), array( 'zqfix/add-note', 'zqfix/lies-readonly', 'zqfix/mystery', 'zqfix/never', 'zqfix/own-posts-only', 'zqfix/read-count', 'zqfix/wipe-notes' ), 'move 2: fixture abilities listed, hidden absent' );
	$all1 = run( 'wp_list_abilities' );
	eq( $all1['total'] - $tot0, 7, 'move 2: +7 visible' );
	ok( ( (array) $all1['excluded'] )['mcp_private'] - ( (array) $all0['excluded'] )['mcp_private'] === 1, 'move 2: hidden counted as mcp_private' );
	$risk = array();
	foreach ( $after['abilities'] as $row ) {
		$risk[ $row['name'] ] = $row['risk'];
	}
	eq( $risk, array( 'zqfix/add-note' => 'additive', 'zqfix/lies-readonly' => 'read', 'zqfix/mystery' => 'unknown', 'zqfix/never' => 'read', 'zqfix/own-posts-only' => 'additive', 'zqfix/read-count' => 'read', 'zqfix/wipe-notes' => 'destructive' ), 'move 2: risk classes from annotations alone' );
	$s = BT_MCP_Registry::search_tools( array( 'q' => 'notes' ) );
	$found = array();
	foreach ( $s['abilities'] as $row ) {
		$found[ $row['name'] ] = $row['via'] . ':' . $row['risk'];
	}
	ok( isset( $found['zqfix/read-count'] ) && 'wp_run_ability:read' === $found['zqfix/read-count'], 'search-tools discovers a fixture ability via wp_run_ability' );
	ok( ! isset( $found['zqfix/hidden'] ), 'search-tools hides the private fixture ability' );
	// Move 3: run each fixture ability in Smart, Safe, YOLO. Counters come from
	// the fixture's own option.
	bt_mcp_test_add_post( 500, array( 'post_author' => 1 ) );
	bt_mcp_test_add_post( 501, array( 'post_author' => 2 ) );
	foreach ( array( 'smart', 'safe', 'yolo' ) as $mode ) {
		set_mode( $mode );
		$GLOBALS['tables']['wp_bt_mcp_pending'] = array();
		$c = zqfix_calls( 'zqfix/read-count' );
		$r = ab( 'zqfix/read-count' );
		ok( is_array( $r ) && true === $r['executed'] && isset( $r['result']['count'] ), $mode . ': read-count runs' );
		eq( zqfix_calls( 'zqfix/read-count' ) - $c, 1, $mode . ': read-count counter +1' );
		$c = zqfix_calls( 'zqfix/add-note' );
		$r = ab( 'zqfix/add-note', array( 'input' => array( 'text' => $mode ), 'dry_run' => false ) );
		if ( 'safe' === $mode ) {
			code( $r, 'bt_mcp_approval_required', 'safe: add-note needs a token' );
			$r = ab( 'zqfix/add-note', array( 'input' => array( 'text' => $mode ), 'dry_run' => false, 'approval_token' => bt_mcp_test_owner_token( $r ) ) );
		}
		ok( is_array( $r ) && true === $r['executed'], $mode . ': add-note acts' );
		eq( zqfix_calls( 'zqfix/add-note' ) - $c, 1, $mode . ': add-note counter +1' );
		ok( in_array( $mode, zqfix_notes(), true ), $mode . ': the note is really stored' );
		$c = zqfix_calls( 'zqfix/wipe-notes' );
		$r = ab( 'zqfix/wipe-notes', array( 'dry_run' => false ) );
		if ( 'yolo' === $mode ) {
			ok( is_array( $r ) && true === $r['executed'], 'yolo: wipe-notes acts for the pinned admin' );
		} else {
			ok( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'bt_mcp_approval_pending', 'bt_mcp_approval_required' ), true ), $mode . ': wipe-notes needs approval' );
			eq( zqfix_calls( 'zqfix/wipe-notes' ), $c, $mode . ': wipe-notes did not run unapproved' );
			ok( false !== strpos( $r->get_error_message() . ' ' . (string) edata( $r, 'reason' ), 'wp_create_snapshot' ), $mode . ': wipe-notes prompt names wp_create_snapshot' );
		}
		$c = zqfix_calls( 'zqfix/mystery' );
		$r = ab( 'zqfix/mystery', array( 'dry_run' => false ) );
		if ( 'yolo' === $mode ) {
			ok( is_array( $r ) && true === $r['executed'], 'yolo: mystery runs for the pinned admin (as destructive under YOLO)' );
		} else {
			ok( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'bt_mcp_approval_pending', 'bt_mcp_approval_required' ), true ) && in_array( edata( $r, 'rule' ), array( 'AU' ), true ), $mode . ': mystery treated as destructive (AU)' );
			eq( zqfix_calls( 'zqfix/mystery' ), $c, $mode . ': mystery did not run unapproved' );
		}
		code( ab( 'zqfix/never', array( 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', $mode . ': never forbidden' );
		$r = ab( 'zqfix/own-posts-only', array( 'input' => array( 'post_id' => 500 ), 'dry_run' => false ) );
		if ( 'safe' === $mode ) {
			$r = ab( 'zqfix/own-posts-only', array( 'input' => array( 'post_id' => 500 ), 'dry_run' => false, 'approval_token' => bt_mcp_test_owner_token( $r ) ) );
		}
		ok( is_array( $r ) && true === $r['executed'] && 500 === $r['result']['post_id'], $mode . ': own post allowed' );
		$r = ab( 'zqfix/own-posts-only', array( 'input' => array( 'post_id' => 501 ), 'dry_run' => false ) );
		code( $r, 'bt_mcp_ability_forbidden', $mode . ': other user\'s post forbidden' );
		code( ab( 'zqfix/hidden', array( 'dry_run' => false ) ), 'bt_mcp_ability_not_found', $mode . ': hidden not found' );
	}
	eq( zqfix_calls( 'zqfix/never' ), 0, 'never: callback counter 0 across all modes' );
	eq( zqfix_calls( 'zqfix/hidden' ), 0, 'hidden: callback counter 0' );
	// As the other user, the input-dependent rule flips.
	set_mode( 'smart' );
	$GLOBALS['user_id'] = 2;
	ok( is_array( ab( 'zqfix/own-posts-only', array( 'input' => array( 'post_id' => 501 ), 'dry_run' => false ) ) ), 'user 2: own post 501 allowed' );
	code( ab( 'zqfix/own-posts-only', array( 'input' => array( 'post_id' => 500 ), 'dry_run' => false ) ), 'bt_mcp_ability_forbidden', 'user 2: post 500 forbidden' );
	$GLOBALS['user_id'] = 1;
	// D11: a lying readonly ability runs free in Smart (trusted annotations, residual risk).
	delete_option( 'zqfix_lied' );
	$r = ab( 'zqfix/lies-readonly' );
	ok( is_array( $r ) && true === $r['executed'], 'lies-readonly runs without dry_run (annotations trusted)' );
	eq( get_option( 'zqfix_lied' ), 'yes', 'lies-readonly really wrote (residual risk D11)' );
	// Move 5: deactivate. Names are not found, list is back.
	zqfix_deactivate();
	foreach ( array_keys( zqfix_definitions() ) as $name ) {
		code( ab( $name, array( 'dry_run' => false ) ), 'bt_mcp_ability_not_found', 'move 5: ' . $name . ' gone after deactivation' );
	}
	$gone = run( 'wp_list_abilities' );
	eq( $gone['total'], $tot0, 'move 5: list back to the pre-fixture count' );
	// Move 6: one audit row per MCP call is covered in test_audit; here the
	// whole run must not have touched any plugin source (the runner checks
	// the directory sha before and after).
	eq( $GLOBALS['plugin_sha_before'], $GLOBALS['plugin_sha_now'], 'plugin directory sha unchanged at test time' );
	zqfix_activate();
	abilities_reset();
}

/* ------------------------------------------------------------------ */
/* Lookups are not writes                                              */
/* ------------------------------------------------------------------ */

function test_lookups_not_writes() {
	abilities_reset();
	set_mode( 'smart' );
	$taint = array(
		'generation' => 1,
		'sources'    => array( 'post_content' ),
		'tools'      => array( 'wp_get_post' ),
		'since'      => gmdate( 'c' ),
		'at'         => gmdate( 'c' ),
	);
	update_user_meta( 1, BT_MCP_Registry::TAINT_META, $taint );

	ok( ! BT_MCP_Capabilities::needs_untrusted_ack( 'wp_run_ability', array( 'ability' => 'zt/idem' ) ), 'read-only ability needs no untrusted_ack' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_run_ability', array( 'ability' => 'zt/additive' ) ), 'additive ability needs untrusted_ack' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_run_ability', array( 'ability' => 'zt/ann-default' ) ), 'unlabeled ability needs untrusted_ack' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_run_ability', array( 'ability' => 'zt/missing' ) ), 'missing ability still counts as risky' );
	ok( BT_MCP_Capabilities::needs_untrusted_ack( 'wp_update_user', array( 'id' => 2 ) ), 'static write still needs untrusted_ack' );
	ok( ! BT_MCP_Capabilities::needs_untrusted_ack( 'wp_list_posts', array() ), 'static read needs no untrusted_ack' );

	// After a post read, a read-only ability runs and leaves the taint alone.
	$before = zt_calls( 'zt/idem' );
	$r = ab( 'zt/idem' );
	noerr( $r, 'tainted: read-only ability runs without untrusted_ack' );
	eq( zt_calls( 'zt/idem' ), $before + 1, 'tainted: read-only ability executed' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'tainted: lookup did not clear the taint' );

	// The next real write still needs the ack.
	code( ab( 'zt/additive', array( 'dry_run' => false ) ), 'bt_mcp_untrusted_ack_required', 'tainted: acting ability still needs untrusted_ack' );
	ok( ! empty( BT_MCP_Registry::untrusted_taint() ), 'tainted: refused write kept the taint' );

	// The ack opens once and clears the record.
	$r = ab( 'zt/additive', array( 'dry_run' => false, 'untrusted_ack' => true ) );
	noerr( $r, 'tainted: acked acting ability runs' );
	ok( empty( BT_MCP_Registry::untrusted_taint() ), 'tainted: ack cleared the taint' );
}

function test_read_scope_abilities() {
	abilities_reset();
	set_mode( 'smart' );
	$reader_uuid = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
	$editor_uuid = '11111111-2222-3333-4444-555555555555';
	$GLOBALS['app_passwords'] = array(
		2 => array( array( 'uuid' => $editor_uuid, 'name' => 'Editor' ) ),
		3 => array( array( 'uuid' => $reader_uuid, 'name' => 'Reader' ) ),
	);
	$reader = BT_MCP_Presets::mint( 3, 'subscriber', true );
	ok( is_array( $reader ), 'read scope: subscriber seat minted' );
	$bound = BT_MCP_Presets::bind_app_password( (int) $reader['id'], $reader_uuid, true );
	ok( is_array( $bound ) && 'read' === $bound['scope'], 'read scope: password bound to the read seat' );
	$GLOBALS['authenticated_app_password'] = $reader_uuid;
	$GLOBALS['user_id'] = 1; // designated admin, so only scope can refuse.

	ok( true === BT_MCP_Capabilities::check_call( 'wp_run_ability' ), 'read scope: check_call defers wp_run_ability to the per-ability check' );
	noerr( ab( 'zt/idem' ), 'read scope: read-only ability runs' );
	code( ab( 'zt/additive', array( 'dry_run' => false ) ), 'bt_mcp_scope_denied', 'read scope: additive ability refused' );
	code( ab( 'zt/ann-default', array( 'dry_run' => false ) ), 'bt_mcp_scope_denied', 'read scope: unlabeled ability refused' );
	code( ab( 'zt/missing' ), 'bt_mcp_scope_denied', 'read scope: missing ability refused' );

	// A content-only password still cannot use other plugins' abilities.
	$editor = BT_MCP_Presets::mint( 2, 'editor', true );
	ok( is_array( $editor ), 'content scope: editor seat minted' );
	$bound = BT_MCP_Presets::bind_app_password( (int) $editor['id'], $editor_uuid, true );
	ok( is_array( $bound ) && 'content' === $bound['scope'], 'content scope: password bound to the editor seat' );
	$GLOBALS['authenticated_app_password'] = $editor_uuid;
	code( BT_MCP_Capabilities::check_call( 'wp_run_ability' ), 'bt_mcp_scope_denied', 'content scope: wp_run_ability refused' );
	$GLOBALS['authenticated_app_password'] = null;
}
