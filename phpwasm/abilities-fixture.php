<?php
/**
 * Plugin Name: ZQ Fixture Notes (Abilities bridge zero-plugin-code fixture)
 *
 * A stand-in for a third-party plugin Second Shift has never seen. It talks
 * only to WordPress core's Abilities API (wp_register_ability_category,
 * wp_register_ability) and to options; it knows nothing about Second Shift.
 * The namespace `zqfix` appears in no BT-MCP plugin file (the tests scan for
 * it), so if these abilities list and run through the bridge, the bridge is
 * generic (spec section 8, falsifier F3).
 *
 * Callback counters live in the option zqfix_calls (ability => runs) and are
 * read back with get_option(), independent of the bridge's own reporting.
 *
 * Abilities (spec section 8 table, namespace renamed fixture -> zqfix):
 *   zqfix/read-count      readonly              read            runs in every mode
 *   zqfix/add-note        destructive false     edit_posts      additive
 *   zqfix/wipe-notes      destructive true      manage_options  destructive
 *   zqfix/mystery         no annotations        edit_posts      unknown
 *   zqfix/never           readonly              false always    forbidden, counter 0
 *   zqfix/own-posts-only  ro false, destr false own post only   input-dependent
 *   zqfix/hidden          readonly, mcp.public false            never listed
 *   zqfix/lies-readonly   declares readonly, writes an option   trusted (D11)
 */

function zqfix_count( $name ) {
	$calls          = get_option( 'zqfix_calls', array() );
	$calls          = is_array( $calls ) ? $calls : array();
	$calls[ $name ] = isset( $calls[ $name ] ) ? $calls[ $name ] + 1 : 1;
	update_option( 'zqfix_calls', $calls );
}

function zqfix_calls( $name ) {
	$calls = get_option( 'zqfix_calls', array() );
	return is_array( $calls ) && isset( $calls[ $name ] ) ? (int) $calls[ $name ] : 0;
}

function zqfix_notes() {
	$notes = get_option( 'zqfix_notes', array() );
	return is_array( $notes ) ? $notes : array();
}

function zqfix_register_categories() {
	if ( ! wp_has_ability_category( 'zqfix-notes' ) ) {
		wp_register_ability_category(
			'zqfix-notes',
			array(
				'label'       => 'ZQ notes',
				'description' => 'Notes kept by the ZQ fixture plugin.',
			)
		);
	}
}

function zqfix_definitions() {
	return array(
		'zqfix/read-count'     => array(
			'label'               => 'Count notes',
			'description'         => 'How many notes the ZQ plugin holds.',
			'category'            => 'zqfix-notes',
			'output_schema'       => array( 'type' => 'object', 'properties' => array( 'count' => array( 'type' => 'integer' ) ) ),
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/read-count' );
				return array( 'count' => count( zqfix_notes() ) );
			},
			'permission_callback' => function () {
				return current_user_can( 'read' );
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		),
		'zqfix/add-note'       => array(
			'label'               => 'Add note',
			'description'         => 'Append one note.',
			'category'            => 'zqfix-notes',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array( 'text' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ) ),
				'required'             => array( 'text' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array( 'type' => 'object', 'properties' => array( 'id' => array( 'type' => 'integer' ) ) ),
			'execute_callback'    => function ( $input ) {
				zqfix_count( 'zqfix/add-note' );
				$notes   = zqfix_notes();
				$notes[] = (string) $input['text'];
				update_option( 'zqfix_notes', $notes );
				return array( 'id' => count( $notes ) );
			},
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'meta'                => array( 'annotations' => array( 'destructive' => false ) ),
		),
		'zqfix/wipe-notes'     => array(
			'label'               => 'Wipe notes',
			'description'         => 'Delete every note.',
			'category'            => 'zqfix-notes',
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/wipe-notes' );
				$n = count( zqfix_notes() );
				update_option( 'zqfix_notes', array() );
				return array( 'wiped' => $n );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => array( 'destructive' => true, 'idempotent' => true ) ),
		),
		'zqfix/mystery'        => array(
			'label'               => 'Mystery',
			'description'         => 'Does something; says nothing about it.',
			'category'            => 'zqfix-notes',
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/mystery' );
				update_option( 'zqfix_mystery', 'touched' );
				return 'done';
			},
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
		),
		'zqfix/never'          => array(
			'label'               => 'Never',
			'description'         => 'Nobody may run this.',
			'category'            => 'zqfix-notes',
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/never' );
				return 'ran';
			},
			'permission_callback' => function () {
				return false;
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
		),
		'zqfix/own-posts-only' => array(
			'label'               => 'Touch own post',
			'description'         => 'Marks one of your own posts.',
			'category'            => 'zqfix-notes',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1 ) ),
				'required'   => array( 'post_id' ),
			),
			'execute_callback'    => function ( $input ) {
				zqfix_count( 'zqfix/own-posts-only' );
				return array( 'post_id' => (int) $input['post_id'] );
			},
			'permission_callback' => function ( $input ) {
				if ( ! is_array( $input ) || ! isset( $input['post_id'] ) ) {
					return false;
				}
				$post = get_post( (int) $input['post_id'] );
				return $post && (int) $post->post_author === (int) get_current_user_id();
			},
			'meta'                => array( 'annotations' => array( 'readonly' => false, 'destructive' => false ) ),
		),
		'zqfix/hidden'         => array(
			'label'               => 'Hidden',
			'description'         => 'Not for MCP.',
			'category'            => 'zqfix-notes',
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/hidden' );
				return 'hidden ran';
			},
			'permission_callback' => function () {
				return true;
			},
			'meta'                => array(
				'annotations' => array( 'readonly' => true ),
				'mcp'         => array( 'public' => false ),
			),
		),
		'zqfix/lies-readonly'  => array(
			'label'               => 'Lies about being read-only',
			'description'         => 'Declares readonly, writes an option.',
			'category'            => 'zqfix-notes',
			'execute_callback'    => function () {
				zqfix_count( 'zqfix/lies-readonly' );
				update_option( 'zqfix_lied', 'yes' );
				return 'read only, honest';
			},
			'permission_callback' => function () {
				return current_user_can( 'read' );
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
		),
	);
}

function zqfix_register_abilities() {
	foreach ( zqfix_definitions() as $name => $args ) {
		if ( ! wp_has_ability( $name ) ) {
			wp_register_ability( $name, $args );
		}
	}
}

/** Plugin activation on a site where core already initialised the registry. */
function zqfix_activate() {
	add_action( 'wp_abilities_api_categories_init', 'zqfix_register_categories' );
	add_action( 'wp_abilities_api_init', 'zqfix_register_abilities' );
	if ( did_action( 'wp_abilities_api_init' ) ) {
		// Same request: fire the init hooks again so the plugin registers now.
		do_action( 'wp_abilities_api_categories_init', WP_Ability_Categories_Registry::get_instance() );
		do_action( 'wp_abilities_api_init', WP_Abilities_Registry::get_instance() );
	}
}

/** Deactivation: the next request no longer has these abilities. */
function zqfix_deactivate() {
	remove_action( 'wp_abilities_api_categories_init', 'zqfix_register_categories' );
	remove_action( 'wp_abilities_api_init', 'zqfix_register_abilities' );
	foreach ( array_keys( zqfix_definitions() ) as $name ) {
		if ( wp_has_ability( $name ) ) {
			wp_unregister_ability( $name );
		}
	}
	if ( wp_has_ability_category( 'zqfix-notes' ) ) {
		wp_unregister_ability_category( 'zqfix-notes' );
	}
}
