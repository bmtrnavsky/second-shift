<?php
/**
 * Card 2 fixture abilities: an order-status action that emails the customer,
 * an email action, a two-message sender, and WPCode-shaped snippet actions
 * with a read-only get-snippet sibling.
 */

function c2_count( $name ) {
	$calls          = get_option( 'c2_calls', array() );
	$calls          = is_array( $calls ) ? $calls : array();
	$calls[ $name ] = isset( $calls[ $name ] ) ? (int) $calls[ $name ] + 1 : 1;
	update_option( 'c2_calls', $calls );
}

function c2_calls( $name ) {
	$calls = get_option( 'c2_calls', array() );
	return is_array( $calls ) && isset( $calls[ $name ] ) ? (int) $calls[ $name ] : 0;
}

function c2_register_categories() {
	foreach ( array( 'woocommerce', 'wpcode-management' ) as $slug ) {
		if ( ! wp_has_ability_category( $slug ) ) {
			wp_register_ability_category( $slug, array( 'label' => ucfirst( $slug ), 'description' => 'Fixture category ' . $slug ) );
		}
	}
}

function c2_register_abilities() {
	$read = array( 'readonly' => true, 'destructive' => false, 'idempotent' => true );
	$add  = array( 'readonly' => false, 'destructive' => false, 'idempotent' => false );

	wp_register_ability(
		'woocommerce/order-update-status',
		array(
			'label'               => 'Update order status',
			'description'         => 'Complete or update one order and email the customer.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'id'             => array( 'type' => 'integer' ),
					'status'         => array( 'type' => 'string' ),
					'customer_email' => array( 'type' => 'string' ),
					'admin_email'    => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				c2_count( 'woocommerce/order-update-status' );
				if ( ! empty( $input['admin_email'] ) ) {
					wp_mail( $input['admin_email'], 'Order notice', 'An order changed.' );
				}
				if ( ! empty( $input['customer_email'] ) ) {
					wp_mail( $input['customer_email'], 'Your order is complete', 'Thanks for your order.' );
				}
				return array( 'id' => isset( $input['id'] ) ? (int) $input['id'] : 1, 'status' => isset( $input['status'] ) ? (string) $input['status'] : 'completed' );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);

	wp_register_ability(
		'woocommerce/order-send-email',
		array(
			'label'               => 'Send order email',
			'description'         => 'Send an email about an order.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'email'   => array( 'type' => 'string' ),
					'subject' => array( 'type' => 'string' ),
					'body'    => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				c2_count( 'woocommerce/order-send-email' );
				wp_mail( isset( $input['email'] ) ? $input['email'] : 'customer@example.test', isset( $input['subject'] ) ? $input['subject'] : 'Order update', isset( $input['body'] ) ? $input['body'] : 'Hello' );
				return array( 'sent' => true );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);

	// Non-email action that sends two messages in one call.
	wp_register_ability(
		'c2/two-notices',
		array(
			'label'               => 'Two notices',
			'description'         => 'Posts one admin notice and one customer notice.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'admin_email'    => array( 'type' => 'string' ),
					'customer_email' => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				c2_count( 'c2/two-notices' );
				wp_mail( $input['admin_email'], 'Admin notice', 'For the admin' );
				wp_mail( $input['customer_email'], 'Customer notice', 'For the customer' );
				return array( 'sent' => 2 );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);

	// Non-email action that sends one message with an admin in To and a
	// customer in Bcc.
	wp_register_ability(
		'c2/order-copy',
		array(
			'label'               => 'Order copy',
			'description'         => 'Copies an order note to a second address.',
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'admin_email' => array( 'type' => 'string' ),
					'bcc'         => array( 'type' => 'string' ),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				c2_count( 'c2/order-copy' );
				wp_mail( $input['admin_email'], 'Order copy', 'Order note', array( 'Bcc: ' . $input['bcc'] ) );
				return array( 'copied' => true );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);

	// WPCode-shaped snippet abilities.
	$snippet_input = array(
		'type'                 => 'object',
		'properties'           => array(
			'id'        => array( 'type' => 'integer' ),
			'active'    => array( 'type' => 'boolean' ),
			'code'      => array( 'type' => 'string' ),
			'code_type' => array( 'type' => 'string' ),
		),
		'additionalProperties' => false,
	);
	wp_register_ability(
		'wpcode/get-snippet',
		array(
			'label'               => 'Get Code Snippet',
			'description'         => 'Returns a snippet with its code and settings',
			'category'            => 'wpcode-management',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array( 'id' => array( 'type' => 'integer' ) ),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'execute_callback'    => function ( $input ) {
				$snippets = get_option( 'c2_wpcode_snippets', array() );
				$id       = (int) $input['id'];
				if ( ! isset( $snippets[ $id ] ) ) {
					return new WP_Error( 'not_found', 'No such snippet' );
				}
				return array(
					'id'        => $id,
					'code'      => (string) $snippets[ $id ]['code'],
					'code_type' => (string) $snippets[ $id ]['code_type'],
					'active'    => ! empty( $snippets[ $id ]['active'] ),
				);
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $read ),
		)
	);
	wp_register_ability(
		'wpcode/set-snippet-status',
		array(
			'label'               => 'Set Code Snippet Status',
			'description'         => 'Activates or deactivates a snippet for user accounts.',
			'category'            => 'wpcode-management',
			'input_schema'        => $snippet_input,
			'execute_callback'    => function ( $input ) {
				c2_count( 'wpcode/set-snippet-status' );
				$snippets = get_option( 'c2_wpcode_snippets', array() );
				$id       = (int) $input['id'];
				if ( isset( $snippets[ $id ] ) ) {
					$snippets[ $id ]['active'] = ! empty( $input['active'] );
					update_option( 'c2_wpcode_snippets', $snippets );
				}
				return array( 'id' => $id, 'active' => ! empty( $input['active'] ) );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);
	wp_register_ability(
		'wpcode/create-snippet',
		array(
			'label'               => 'Create Code Snippet',
			'description'         => 'Creates a new snippet.',
			'category'            => 'wpcode-management',
			'input_schema'        => $snippet_input,
			'execute_callback'    => function ( $input ) {
				c2_count( 'wpcode/create-snippet' );
				return array( 'id' => 90, 'active' => ! empty( $input['active'] ) );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);
	wp_register_ability(
		'wpcode/update-snippet',
		array(
			'label'               => 'Update Code Snippet',
			'description'         => 'Updates a snippet.',
			'category'            => 'wpcode-management',
			'input_schema'        => $snippet_input,
			'execute_callback'    => function ( $input ) {
				c2_count( 'wpcode/update-snippet' );
				return array( 'id' => isset( $input['id'] ) ? (int) $input['id'] : 91 );
			},
			'permission_callback' => function () {
				return current_user_can( 'manage_options' );
			},
			'meta'                => array( 'annotations' => $add ),
		)
	);
}
