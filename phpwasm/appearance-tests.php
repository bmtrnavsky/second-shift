<?php
/**
 * Functional tests for the B5 appearance handlers (php-wasm 8.3).
 *
 * Each group drives the real handler functions with decoded MCP arguments and
 * asserts the refusal, the capability gate, and the read-back. No WordPress:
 * see appearance-stubs.php for the surface and the scripted REST layer.
 */

class BT_Harness_Widget {
	public $id_base;
	public $name;
	public $widget_options;
	public function __construct( $id_base, $name, $rest, $description = '' ) {
		$this->id_base        = $id_base;
		$this->name           = $name;
		$this->widget_options = array(
			'show_instance_in_rest' => $rest,
			'description'           => $description,
		);
	}
}

class BT_Harness_Widget_Factory {
	public $widgets = array();
	public function __construct( $types ) {
		foreach ( $types as $id_base => $config ) {
			$this->widgets[ 'BT_Harness_Widget_' . $id_base ] = new BT_Harness_Widget( $id_base, ucfirst( $id_base ), ! empty( $config['rest'] ), $id_base . ' widget' );
		}
	}
	public function get_widget_object( $id_base ) {
		foreach ( $this->widgets as $widget ) {
			if ( $widget->id_base === $id_base ) {
				return $widget;
			}
		}
		return null;
	}
}

function ok( $cond, $name, $extra = '' ) {
	if ( $cond ) {
		$GLOBALS['passes']++;
	} else {
		$GLOBALS['fails']++;
		echo 'FAIL ' . $name . ( '' !== $extra ? ' :: ' . $extra : '' ) . "\n";
	}
}

function eq( $actual, $expected, $name ) {
	ok( $actual === $expected, $name . ' (got ' . substr( var_export( $actual, true ), 0, 200 ) . ', want ' . substr( var_export( $expected, true ), 0, 200 ) . ')' );
}

function err_code( $r ) {
	return is_wp_error( $r ) ? $r->get_error_code() : 'not-an-error';
}

function err_status( $r ) {
	if ( ! is_wp_error( $r ) ) {
		return 0;
	}
	$data = $r->get_error_data();
	return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
}

function reset_state() {
	$GLOBALS['options']       = array();
	$GLOBALS['theme_mods']    = array();
	$GLOBALS['caps_denied']   = array();
	$GLOBALS['ids_denied']    = array();
	$GLOBALS['gate_deny']     = array();
	$GLOBALS['gate_calls']    = array();
	$GLOBALS['private_calls'] = array();
	$GLOBALS['user_id']       = 1;
	$GLOBALS['admin_id']      = 1;
	$GLOBALS['active']        = 'blocksy';
	$GLOBALS['options']['stylesheet'] = 'blocksy';
	$GLOBALS['options']['template']   = 'blocksy';
	$GLOBALS['wporg_themes']  = array();
	$GLOBALS['theme_install_calls'] = array();
	$GLOBALS['theme_install_fails'] = false;
	$GLOBALS['theme_install_noop']  = false;
	$GLOBALS['theme_install_fail_slug'] = '';
	$GLOBALS['theme_delete_fails'] = false;
	$GLOBALS['theme_archive_template'] = array();
	$GLOBALS['themes_api_calls'] = array();
	$GLOBALS['themes_api_second'] = array();
	$GLOBALS['file_mods']     = true;
	$GLOBALS['fs_method']     = 'direct';
	$GLOBALS['wp_version']    = '7.2';
	$GLOBALS['themes']        = array(
		'blocksy'            => array( 'exists' => true, 'name' => 'Blocksy', 'version' => '2.0.9', 'author' => 'CreativeThemes', 'template' => 'blocksy', 'block' => false, 'description' => 'Blocksy theme' ),
		'twentytwentyfive'   => array( 'exists' => true, 'name' => 'Twenty Twenty-Five', 'version' => '1.2', 'author' => 'the WordPress team', 'template' => 'twentytwentyfive', 'block' => true, 'description' => 'Block theme' ),
		'broken'             => array( 'exists' => true, 'name' => 'Broken', 'version' => '0.1', 'template' => 'broken', 'broken' => true ),
		'needs-php'          => array( 'exists' => true, 'name' => 'Needs PHP', 'version' => '1.0', 'template' => 'needs-php' ),
		'child'              => array( 'exists' => true, 'name' => 'Child', 'version' => '1.0', 'template' => 'parent-missing', 'parent' => 'parent-missing' ),
		'hidden'             => array( 'exists' => true, 'name' => 'Hidden Theme', 'version' => '1.0', 'template' => 'hidden', 'allowed' => false ),
	);
	$GLOBALS['css']           = array();
	$GLOBALS['menus']         = array();
	$GLOBALS['menu_items']    = array();
	$GLOBALS['item_menu']     = array();
	$GLOBALS['terms']         = array();
	$GLOBALS['widgets']       = array();
	$GLOBALS['sidebars']      = array(
		'sidebar-1'           => array(),
		'sidebar-2'           => array(),
		'wp_inactive_widgets' => array(),
	);
	$GLOBALS['registered_sidebars'] = array(
		'sidebar-1' => array( 'name' => 'Sidebar', 'description' => 'Main sidebar' ),
		'sidebar-2' => array( 'name' => 'Footer', 'description' => 'Footer widgets' ),
	);
	$GLOBALS['widget_types']  = array(
		'block'       => array( 'rest' => true ),
		'custom_html' => array( 'rest' => true ),
		'text'        => array( 'rest' => false ),
		'rss'         => array( 'rest' => false ),
	);
	$GLOBALS['wp_widget_factory']         = new BT_Harness_Widget_Factory( $GLOBALS['widget_types'] );
	$GLOBALS['wp_registered_widget_updates'] = array( 'rss' => array() );
	$GLOBALS['wp_registered_sidebars']    = $GLOBALS['registered_sidebars'];
	$GLOBALS['gs']            = array(
		'id'       => 77,
		'settings' => array( 'color' => array( 'palette' => array( 'theme' => array() ) ) ),
		'styles'   => array(
			'color'   => array( 'text' => '#111111' ),
			'spacing' => array( 'blockGap' => '2rem' ),
		),
	);
	$GLOBALS['templates']     = array(
		'wp_template'      => array(
			'blocksy//index' => new WP_Block_Template(
				array(
					'id'             => 'blocksy//index',
					'slug'           => 'index',
					'theme'          => 'blocksy',
					'title'          => 'Index',
					'type'           => 'wp_template',
					'wp_id'          => 0,
					'has_theme_file' => true,
					'content'        => '<!-- wp:post-content /-->',
				)
			),
			'blocksy//home'  => new WP_Block_Template(
				array(
					'id'      => 'blocksy//home',
					'slug'    => 'home',
					'theme'   => 'blocksy',
					'title'   => 'Home',
					'type'    => 'wp_template',
					'wp_id'   => 601,
					'is_custom' => true,
					'content' => '<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->',
				)
			),
		),
		'wp_template_part' => array(
			'blocksy//header' => new WP_Block_Template(
				array(
					'id'      => 'blocksy//header',
					'slug'    => 'header',
					'theme'   => 'blocksy',
					'title'   => 'Header',
					'type'    => 'wp_template_part',
					'area'    => 'header',
					'wp_id'   => 602,
					'content' => '<!-- wp:site-title /-->',
				)
			),
		),
	);
	$GLOBALS['posts']         = array(
		601 => new WP_Post( array( 'ID' => 601, 'post_type' => 'wp_template', 'post_title' => 'Home', 'post_content' => '<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->' ) ),
		602 => new WP_Post( array( 'ID' => 602, 'post_type' => 'wp_template_part', 'post_title' => 'Header', 'post_content' => '<!-- wp:site-title /-->' ) ),
		700 => new WP_Post( array( 'ID' => 700, 'post_type' => 'page', 'post_title' => 'About' ) ),
		701 => new WP_Post( array( 'ID' => 701, 'post_type' => 'post', 'post_title' => 'Hello world' ) ),
		702 => new WP_Post( array( 'ID' => 702, 'post_type' => 'secret', 'post_title' => 'Secret CPT' ) ),
	);
	$GLOBALS['update_themes'] = null;
	$GLOBALS['file_mods']     = true;
	$GLOBALS['fs_method']     = 'direct';
	$GLOBALS['upgrade_mode']  = 'ok';
	$GLOBALS['switch_noop']   = false;
	$GLOBALS['widget_support'] = true;
	$GLOBALS['requirements_fail'] = array();
	$GLOBALS['rest_calls']    = array();
	$GLOBALS['post_types']    = array(
		'page'   => array( 'name' => 'page', 'show_in_nav_menus' => true ),
		'post'   => array( 'name' => 'post', 'show_in_nav_menus' => true ),
		'secret' => array( 'name' => 'secret', 'show_in_nav_menus' => false ),
	);
	$GLOBALS['taxonomies']    = array(
		'category' => array( 'name' => 'category', 'show_in_nav_menus' => true ),
		'private'  => array( 'name' => 'private', 'show_in_nav_menus' => false ),
	);
	$GLOBALS['terms']         = array(
		'category:5' => array( 'term_id' => 5, 'name' => 'News', 'slug' => 'news' ),
	);
}

function make_menu( $name, $slug = '' ) {
	$id = wp_create_nav_menu( $name );
	if ( $slug ) {
		wp_update_nav_menu_object( $id, array( 'slug' => $slug ) );
	}
	return $id;
}

function make_item( $menu_id, $title, $url = '' ) {
	return wp_update_nav_menu_item(
		$menu_id,
		0,
		array(
			'menu-item-title'       => $title,
			'menu-item-url'         => '' !== $url ? $url : 'https://example.com/' . sanitize_title( $title ),
			'menu-item-type'        => 'custom',
			'menu-item-status'      => 'publish',
			'menu-item-description' => '',
			'menu-item-attr-title'  => '',
			'menu-item-target'      => '',
			'menu-item-classes'     => '',
			'menu-item-xfn'         => '',
		)
	);
}

/* ------------------------------------------------------------ theme mods */

function test_theme_mods() {
	reset_state();

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'colorPalette', 'value' => array( 'palette' => array( array( 'slug' => 'one', 'color' => '#ff0000' ) ) ) ) );
	ok( is_array( $r ) && true === $r['changed'], 'mods: array value written' );
	ok( isset( $GLOBALS['theme_mods']['colorPalette'] ), 'mods: blocksy camelCase key stored with its case' );
	ok( ! isset( $GLOBALS['theme_mods']['colorpalette'] ), 'mods: sanitize_key lowercasing NOT applied' );
	ok( '#ff0000' === $GLOBALS['theme_mods']['colorPalette']['palette'][0]['color'], 'mods: nested palette stored' );
	ok( null === $r['previous'], 'mods: previous null on first write' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'colorPalette', 'value' => array( 'palette' => array() ) ) );
	ok( is_array( $r ) && true === $r['changed'], 'mods: second write reports changed' );
	ok( is_array( $r['previous'] ), 'mods: previous returned for rollback' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'fontColor', 'value' => 'content: "\201C"' ) );
	ok( is_array( $r ) && 'content: "\\201C"' === $GLOBALS['theme_mods']['fontColor'], 'mods: backslash escape not eaten by a second unslash' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'header_settings[height]', 'value' => 80 ) );
	ok( is_array( $r ) && 80 === $GLOBALS['theme_mods']['header_settings']['height'], 'mods: foo[bar] path write' );
	ok( 'header_settings' === $r['base'], 'mods: base reported for a path key' );

	$r = bt_mcp_handle_wp_get_theme_mods( array( 'keys' => array( 'header_settings[height]', 'missingKey' ) ) );
	ok( 80 === $r['mods']['header_settings[height]'], 'mods: path read' );
	ok( array_key_exists( 'missingKey', $r['mods'] ) && null === $r['mods']['missingKey'], 'mods: requested key with nothing stored is null' );
	ok( 2 === $r['mod_count'], 'mods: mod_count counts returned keys' );

	$r = bt_mcp_handle_wp_get_theme_mods( array() );
	ok( isset( $r['mods']['colorPalette'] ) && isset( $r['mods']['fontColor'] ), 'mods: full read returns everything' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'nav_menu_locations', 'value' => array( 'menu-1' => 3 ) ) );
	ok( 'bt_mcp_protected_mod' === err_code( $r ) && 403 === err_status( $r ), 'mods: nav_menu_locations refused', err_code( $r ) );
	ok( ! isset( $GLOBALS['theme_mods']['nav_menu_locations'] ), 'mods: refused nav_menu_locations not written' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'custom_css_post_id', 'value' => 700 ) );
	ok( 'bt_mcp_protected_mod' === err_code( $r ), 'mods: custom_css_post_id refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'custom_css', 'value' => 'body{}' ) );
	ok( 'bt_mcp_protected_mod' === err_code( $r ), 'mods: custom_css refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'someKey', 'value' => null ) );
	ok( 'bt_mcp_invalid_value' === err_code( $r ), 'mods: null value refused (delete tool instead)' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'someKey', 'value' => (object) array( 'a' => 1 ) ) );
	ok( 'bt_mcp_invalid_value' === err_code( $r ), 'mods: object value refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'deepKey', 'value' => array( array( array( array( array( 'x' => 1 ) ) ) ) ) ) );
	ok( 'bt_mcp_invalid_value' === err_code( $r ), 'mods: value nesting past the cap refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'bigKey', 'value' => str_repeat( 'a', 70000 ) ) );
	ok( 'bt_mcp_invalid_value' === err_code( $r ) && 413 === err_status( $r ), 'mods: oversize value refused with 413' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'fontColor', 'value' => '#fff', 'publish' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'mods: publish (changeset) argument refused by name' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'Bad Key!', 'value' => 'x' ) );
	ok( 'bt_mcp_invalid_key' === err_code( $r ), 'mods: invalid key characters refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'averylongkeyname' . str_repeat( 'x', 200 ), 'value' => 'x' ) );
	ok( 'bt_mcp_invalid_key' === err_code( $r ), 'mods: key longer than 191 bytes refused' );

	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'fontColor' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'mods: missing value refused' );

	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'key' => 'fontColor' ) );
	ok( true === $r['deleted'] && 'content: "\\201C"' === $r['previous'], 'mods: delete returns previous value' );
	ok( ! isset( $GLOBALS['theme_mods']['fontColor'] ), 'mods: delete removes the mod' );

	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'key' => 'fontColor' ) );
	ok( false === $r['deleted'], 'mods: delete of an unstored mod reports deleted false' );

	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'keys' => array( 'colorPalette', 'header_settings[height]' ) ) );
	ok( true === $r['deleted'] && 2 === count( $r['removed'] ), 'mods: keys batch deletes several' );
	ok( isset( $GLOBALS['theme_mods']['header_settings'] ) && ! isset( $GLOBALS['theme_mods']['header_settings']['height'] ), 'mods: sub-key delete keeps the rest of the mod' );

	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'key' => 'a', 'keys' => array( 'b' ) ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'mods: key and keys together refused' );

	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'keys' => array_fill( 0, 51, 'x' ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'mods: more than 50 keys refused' );

	$GLOBALS['theme_mods']['nav_menu_locations'] = array( 'menu-1' => 2 );
	$r = bt_mcp_handle_wp_delete_theme_mod( array( 'keys' => array( 'colorPalette', 'nav_menu_locations' ) ) );
	ok( 'bt_mcp_protected_mod' === err_code( $r ), 'mods: batch delete refuses a protected key' );
	ok( array_key_exists( 'nav_menu_locations', $GLOBALS['theme_mods'] ), 'mods: protected key survives a refused batch (checked before writing)' );

	$GLOBALS['caps_denied'] = array( 'edit_theme_options' );
	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'fontColor', 'value' => '#fff' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'mods: gate 2 edit_theme_options denial' );
	$GLOBALS['caps_denied'] = array();

	$GLOBALS['gate_deny']['wp_update_theme_mod'] = true;
	$r = bt_mcp_handle_wp_update_theme_mod( array( 'key' => 'fontColor', 'value' => '#fff' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'mods: gate 1 denial stops the handler' );
	$GLOBALS['gate_deny'] = array();

	$GLOBALS['theme_mods']['hugeKey'] = str_repeat( 'b', 70000 );
	$r = bt_mcp_handle_wp_get_theme_mods( array() );
	ok( isset( $r['truncated']['hugeKey'] ), 'mods: value over 64 KB listed in truncated' );
	ok( ! isset( $r['mods']['hugeKey'] ), 'mods: truncated value not in mods' );

	$r = bt_mcp_handle_wp_get_theme_mods( array( 'keys' => array() ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'mods: empty keys array refused' );

	$r = bt_mcp_handle_wp_get_theme_mods( array( 'include_editable' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'mods: include_editable refused (no Customizer subsystem)' );

	ok( in_array( 'wp_update_theme_mod', $GLOBALS['gate_calls'], true ), 'mods: check_call ran with its own tool name' );
}

/* ------------------------------------------------------------- custom css */

function test_custom_css() {
	reset_state();

	$r = bt_mcp_handle_wp_get_custom_css( array() );
	ok( '' === $r['css'] && 0 === $r['length'] && null === $r['post_id'], 'css: empty read' );
	ok( true === $r['active'] && 'blocksy' === $r['stylesheet'], 'css: active theme reported' );

	$r = bt_mcp_handle_wp_get_custom_css( array( 'stylesheet' => 'twentytwentyfive' ) );
	ok( is_array( $r ) && false === $r['active'] && 'twentytwentyfive' === $r['stylesheet'], 'css: other installed theme readable' );

	$r = bt_mcp_handle_wp_get_custom_css( array( 'stylesheet' => 'nope' ) );
	ok( 'bt_mcp_not_found' === err_code( $r ) && 404 === err_status( $r ), 'css: unknown theme refused' );

	$r = bt_mcp_handle_wp_get_custom_css( array( 'theme' => 'blocksy' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'css: unknown argument refused' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => '.site-title{color:red}' ) );
	ok( is_array( $r ) && true === $r['changed'] && strlen( '.site-title{color:red}' ) === $r['length'], 'css: replace saves and reports length' );
	ok( $r['post_id'] > 0 && 9001 === $r['revision_id'], 'css: post_id and revision_id returned' );
	ok( '.site-title{color:red}' === $GLOBALS['css']['blocksy']['content'], 'css: stored exactly' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => '.a{color:blue}', 'mode' => 'append' ) );
	ok( ".site-title{color:red}\n.a{color:blue}" === $GLOBALS['css']['blocksy']['content'], 'css: append keeps the existing CSS' );
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => $GLOBALS['css']['blocksy']['content'] ) );
	ok( false === $r['changed'], 'css: rewriting the stored bytes reports changed false' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'body{}</style><script>alert(1)</script>' ) );
	ok( 'bt_mcp_css_style_tag' === err_code( $r ) && 400 === err_status( $r ), 'css: </style> refused (stored-XSS path)' );
	ok( false === strpos( $GLOBALS['css']['blocksy']['content'], 'script' ), 'css: nothing written by the refused call' );

	// Core's Customizer rule: only a </style close (or a partial one at the
	// end) can leave the <style> element; other markup is inert text there.
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'a{color:red}<script>x</script>' ) );
	ok( is_array( $r ) && 'a{color:red}<script>x</script>' === $GLOBALS['css']['blocksy']['content'], 'css: markup inert inside <style> stored as sent (core Customizer rule)' );
	foreach ( array( 'a{}</STYLE >', "a{}</style\n>", 'a{}</style/', 'a{}<', 'a{}</', 'a{}</sty', 'a{}</style' ) as $bad ) {
		$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => $bad ) );
		ok( 'bt_mcp_css_style_tag' === err_code( $r ), 'css: style close or partial tail refused: ' . json_encode( $bad ) );
	}
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'a{}</styles> b{}' ) );
	ok( is_array( $r ) && 'a{}</styles> b{}' === $GLOBALS['css']['blocksy']['content'], 'css: </styles is not a style close' );

	// F-2: byte-identical storage (no kses pass on raw CSS).
	$tricky = "p::after{content:\"\\201C\"} div > p{color:red} a[href='x']{} .a{&:hover{b:c}} .q::before{content:\"&amp; \\\\\"}";
	$r      = bt_mcp_handle_wp_update_custom_css( array( 'css' => $tricky ) );
	ok( is_array( $r ) && $tricky === $GLOBALS['css']['blocksy']['content'], 'css: backslashes, quotes, > and & stored byte-identical' );
	ok( is_array( $r ) && strlen( $tricky ) === $r['length'], 'css: length of the raw bytes reported' );

	// F-2: capture stores raw post_content and the hint replays byte-identical.
	reset_state();
	$GLOBALS['options']['stylesheet'] = 'blocksy';
	$GLOBALS['css']['blocksy']        = array( 'post_id' => 700, 'content' => $tricky );
	$GLOBALS['css_filter_suffix']     = '/* added by a wp_get_custom_css filter */';
	$cap = bt_mcp_capture_custom_css( array() );
	ok( $tricky === $cap['state']['css'], 'css capture: raw post_content, not the filtered output' );
	ok( 'wp_update_custom_css' === $cap['hint']['tool'] && $tricky === $cap['hint']['args']['css'] && 'replace' === $cap['hint']['args']['mode'], 'css capture: hint replays the raw bytes with mode replace' );
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'body{color:blue}' ) );
	ok( is_array( $r ) && $tricky === $r['previous']['css'], 'css: previous.css is the raw stored bytes' );
	$r = bt_mcp_handle_wp_update_custom_css( $cap['hint']['args'] );
	ok( is_array( $r ) && $tricky === $GLOBALS['css']['blocksy']['content'], 'css undo replay: restored byte-identical' );
	ok( is_array( $r ) && strlen( $tricky ) === $r['length'], 'css undo replay: stored length matches the capture' );
	$r = bt_mcp_handle_wp_update_custom_css( $cap['hint']['args'] );
	ok( is_array( $r ) && false === $r['changed'] && $tricky === $GLOBALS['css']['blocksy']['content'], 'css undo replay: idempotent (second replay changes nothing)' );
	unset( $GLOBALS['css_filter_suffix'] );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'p::after{content: "\201C"}' ) );
	ok( 'p::after{content: "\201C"}' === $GLOBALS['css']['blocksy']['content'], 'css: CSS escapes survive (no double unslash)' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'x{}', 'stylesheet' => 'twentytwentyfive' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'css: editing a non-active theme refused' );

	$GLOBALS['caps_denied'] = array( 'edit_css' );
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'x{}' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'css: edit_css gate 2 denial' );
	$GLOBALS['caps_denied'] = array();

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => str_repeat( 'a', BT_MCP_APPEARANCE_MAX_CSS_BYTES + 1 ) ) );
	ok( 'bt_mcp_css_too_large' === err_code( $r ) && 413 === err_status( $r ), 'css: 256 KB cap' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'x{}', 'mode' => 'merge' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'css: unknown mode refused' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => array( 'x' ) ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'css: non-string css refused' );

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'a{}', 'force' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'css: unknown argument refused' );

	$GLOBALS['user_id'] = 2;
	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => 'a{}' ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'css: dangerous pin denies a second admin' );
	$GLOBALS['user_id'] = 1;

	$r = bt_mcp_handle_wp_update_custom_css( array( 'css' => '' ) );
	ok( is_array( $r ) && '' === $GLOBALS['css']['blocksy']['content'], 'css: empty replace clears Additional CSS' );
}

/* ----------------------------------------------------------------- themes */

function test_themes() {
	reset_state();

	$r = bt_mcp_handle_wp_get_active_theme( array() );
	ok( 'blocksy' === $r['stylesheet'] && 'Blocksy' === $r['name'], 'themes: active theme shape' );
	ok( false === $r['is_block_theme'] && 'CreativeThemes' === $r['author'], 'themes: author and block-theme flag' );
	ok( '/tmp/wp-content/themes' === $r['theme_root'], 'themes: theme root reported' );

	$r = bt_mcp_handle_wp_list_themes( array() );
	ok( 6 === $r['total'] && 'missing' === $r['update_data'], 'themes: list count and missing update data' );
	ok( isset( $r['notice'] ), 'themes: notice explains the missing update offer' );
	$statuses = array_column( $r['themes'], 'status', 'stylesheet' );
	ok( 'active' === $statuses['blocksy'] && 'inactive' === $statuses['twentytwentyfive'], 'themes: status per theme' );

	$GLOBALS['update_themes'] = (object) array(
		'response'  => array( 'blocksy' => array( 'new_version' => '2.1.0', 'package' => 'https://downloads.wordpress.org/theme/blocksy.zip?key=SECRET', 'requires' => '6.0' ) ),
		'no_update' => array( 'twentytwentyfive' => array( 'new_version' => '1.2' ) ),
	);
	$r = bt_mcp_handle_wp_list_themes( array() );
	$by = array_column( $r['themes'], null, 'stylesheet' );
	ok( 'available' === $by['blocksy']['update'] && '2.1.0' === $by['blocksy']['new_version'], 'themes: update offer reported' );
	ok( 'downloads.wordpress.org' === $by['blocksy']['package_host'], 'themes: package host only, never the URL' );
	ok( 'none' === $by['twentytwentyfive']['update'], 'themes: no_update row reported none' );
	ok( 'stored' === $r['update_data'], 'themes: update data reported as stored' );

	$r = bt_mcp_handle_wp_list_themes( array( 'skip_update_check' => false ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'themes: skip_update_check refused (no outbound call)' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'twentytwentyfive' ) );
	ok( is_array( $r ) && true === $r['changed'] && 'twentytwentyfive' === get_stylesheet(), 'themes: switch activates the theme' );
	ok( 'blocksy' === $r['previous']['stylesheet'], 'themes: previous stylesheet returned for revert' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'twentytwentyfive' ) );
	ok( false === $r['changed'], 'themes: switching to the active theme reports changed false' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'nope' ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'themes: switch to a theme that is not installed refused' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'broken' ) );
	ok( 'bt_mcp_broken_theme' === err_code( $r ) && 409 === err_status( $r ), 'themes: broken theme refused' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'child' ) );
	ok( 'bt_mcp_broken_theme' === err_code( $r ), 'themes: child theme with a missing parent refused' );

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'hidden' ) );
	ok( 'bt_mcp_theme_not_allowed' === err_code( $r ), 'themes: theme not enabled for the site refused' );

	$GLOBALS['requirements_fail'] = array( 'needs-php' );
	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'needs-php' ) );
	ok( 'bt_mcp_theme_requirements' === err_code( $r ), 'themes: unmet Requires PHP refused' );
	$GLOBALS['requirements_fail'] = array();

	$GLOBALS['switch_noop'] = true;
	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_switch_failed' === err_code( $r ) && 500 === err_status( $r ), 'themes: switch WordPress ignored is an error, not a success' );
	$GLOBALS['switch_noop'] = false;

	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => '../etc/passwd' ) );
	ok( 'bt_mcp_invalid_theme' === err_code( $r ), 'themes: path traversal in stylesheet refused' );

	$GLOBALS['user_id'] = 2;
	$r = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => 'twentytwentyfive' ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'themes: switch is pinned to the dangerous admin' );
	$GLOBALS['user_id'] = 1;

	$r = bt_mcp_handle_wp_update_theme( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'themes: update refuses to guess the active theme' );

	$GLOBALS['update_themes'] = null;
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_no_update' === err_code( $r ) && 409 === err_status( $r ), 'themes: no stored update offer refused' );

	$GLOBALS['update_themes'] = (object) array( 'response' => array( 'blocksy' => array( 'new_version' => '2.0.9' ) ) );
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_no_update' === err_code( $r ), 'themes: offer that is not newer refused' );

	$GLOBALS['update_themes'] = (object) array( 'response' => array( 'blocksy' => array( 'new_version' => '2.1.0' ) ) );
	$GLOBALS['file_mods']     = false;
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_file_mods_disabled' === err_code( $r ), 'themes: DISALLOW_FILE_MODS refused' );
	$GLOBALS['file_mods'] = true;

	$GLOBALS['fs_method'] = 'ftp';
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_filesystem_unavailable' === err_code( $r ), 'themes: FTP filesystem refused instead of prompting' );
	$GLOBALS['fs_method'] = 'direct';

	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy', 'version' => '1.9.0' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'themes: version (package URL path) refused by name' );

	$GLOBALS['active'] = 'blocksy';
	$GLOBALS['themes']['blocksy']['new_version'] = '2.1.0';
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( is_array( $r ) && '2.0.9' === $r['old_version'] && '2.1.0' === $r['new_version'], 'themes: update reports old and new version' );
	ok( true === $r['changed'] && true === $r['active'], 'themes: update changed flag and active flag' );
	$log = implode( ' ', $r['messages'] );
	ok( false === strpos( $log, 'SECRET' ) && false === strpos( $log, 'license_key' ), 'themes: upgrader log URLs cut to the host' );
	ok( false !== strpos( $log, 'downloads.wordpress.org' ), 'themes: log keeps the host for diagnosis' );

	$GLOBALS['themes']['blocksy']['version'] = '2.0.9';
	$GLOBALS['upgrade_mode'] = 'false';
	$GLOBALS['active'] = 'blocksy';
	$GLOBALS['themes']['blocksy']['new_version'] = '2.1.0';
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_update_failed' === err_code( $r ) && 500 === err_status( $r ), 'themes: failed upgrade is a 500 with the skin error' );
	ok( false !== strpos( $r->get_error_message(), 'Could not copy files' ), 'themes: skin error surfaced' );

	$GLOBALS['upgrade_mode'] = 'wp_error';
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'download_failed' === err_code( $r ) && 500 === err_status( $r ), 'themes: WP_Error from the upgrader mapped to 500' );
	$GLOBALS['upgrade_mode'] = 'ok';

	$GLOBALS['user_id'] = 2;
	$r = bt_mcp_handle_wp_update_theme( array( 'stylesheet' => 'blocksy' ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'themes: update is pinned to the dangerous admin' );
	$GLOBALS['user_id'] = 1;
}

function bt_mcp_test_wporg_theme( $slug, $extra = array() ) {
	$GLOBALS['wporg_themes'][ $slug ] = array_merge(
		array(
			'name'            => 'Theme ' . $slug,
			'slug'            => $slug,
			'version'         => '1.2.0',
			'active_installs' => 4200,
			'last_updated'    => '2026-12-01',
			'requires'        => '6.0',
			'requires_php'    => '7.4',
			'download_link'   => 'https://downloads.wordpress.org/theme/' . $slug . '.1.2.0.zip',
		),
		$extra
	);
}

function theme_install_reset() {
	reset_state();
	bt_mcp_test_wporg_theme( 'fresh-theme' );
	bt_mcp_test_wporg_theme( 'parent-theme', array( 'name' => 'Parent Theme', 'version' => '2.0' ) );
	bt_mcp_test_wporg_theme( 'child-theme', array( 'name' => 'Child Theme', 'template' => 'parent-theme', 'parent' => array( 'slug' => 'parent-theme' ) ) );
}

function test_theme_install_preview() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$p = $h( array( 'slug' => 'fresh-theme' ) );
	ok( is_array( $p ) && true === $p['dry_run'] && true === $p['would_install'], 'theme install: previews by default' );
	eq( $p['name'], 'Theme fresh-theme', 'theme install: preview names the theme' );
	eq( $p['version'], '1.2.0', 'theme install: preview shows version' );
	eq( $p['active_installs'], 4200, 'theme install: preview shows installs' );
	eq( $p['last_updated'], '2026-12-01', 'theme install: preview shows last update' );
	eq( $p['requires'], '6.0', 'theme install: preview shows WordPress requirement' );
	eq( $p['requires_php'], '7.4', 'theme install: preview shows PHP requirement' );
	ok( null === $p['parent'], 'theme install: standalone theme has no parent' );
	eq( $GLOBALS['theme_install_calls'], array(), 'theme install: preview downloads nothing' );

	$c = $h( array( 'slug' => 'child-theme' ) );
	ok( is_array( $c ) && 'parent-theme' === $c['parent']['slug'], 'theme install: preview names the child theme parent' );
	eq( $c['parent']['name'], 'Parent Theme', 'theme install: preview shows the parent name' );
}

function test_theme_install_refusals() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	foreach ( array( 'https://evil.test/x.zip', '../x', 'Good-Theme', 'a/b', 'x.zip', '-x', '' ) as $bad ) {
		$r = $h( array( 'slug' => $bad, 'dry_run' => false ) );
		ok( is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'bt_mcp_bad_slug', 'bt_mcp_missing_args' ), true ), 'theme install: slug refused: ' . $bad );
	}
	$r = $h( array( 'slug' => 'fresh-theme', 'package' => 'https://evil.test/x.zip' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'theme install: package argument refused by name' );
	$r = $h( array( 'slug' => 'nope-nope', 'dry_run' => false ) );
	ok( 'bt_mcp_not_in_directory' === err_code( $r ), 'theme install: unknown slug refused' );
	$r = $h( array( 'slug' => 'blocksy', 'dry_run' => false ) );
	ok( 'bt_mcp_already_installed' === err_code( $r ), 'theme install: already installed refused' );

	foreach ( array( 'http://downloads.wordpress.org/theme/x.zip', 'https://downloads.wordpress.org.evil.test/theme/x.zip', 'https://evil.test/theme/x.zip', 'https://u:***@downloads.wordpress.org/theme/x.zip', 'https://downloads.wordpress.org/plugin/x.zip', 'https://downloads.wordpress.org:8443/theme/x.zip', '' ) as $link ) {
		bt_mcp_test_wporg_theme( 'bad-src', array( 'download_link' => $link ) );
		$r = $h( array( 'slug' => 'bad-src', 'dry_run' => false ) );
		ok( 'bt_mcp_untrusted_package' === err_code( $r ), 'theme install: link refused: ' . $link );
	}
	bt_mcp_test_wporg_theme( 'swap-me', array( 'slug' => 'other-theme' ) );
	$r = $h( array( 'slug' => 'swap-me', 'dry_run' => false ) );
	ok( 'bt_mcp_untrusted_package' === err_code( $r ), 'theme install: directory answered for another slug' );
}

function test_theme_install_requirements() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	bt_mcp_test_wporg_theme( 'needs-new', array( 'requires' => '99.0' ) );
	$GLOBALS['wp_version'] = '7.2';
	$r = $h( array( 'slug' => 'needs-new', 'dry_run' => false ) );
	ok( 'bt_mcp_incompatible' === err_code( $r ), 'theme install: WordPress too old refused' );
	bt_mcp_test_wporg_theme( 'needs-php2', array( 'requires_php' => '99.0' ) );
	$r = $h( array( 'slug' => 'needs-php2', 'dry_run' => false ) );
	ok( 'bt_mcp_incompatible' === err_code( $r ), 'theme install: PHP too old refused' );

	bt_mcp_test_wporg_theme( 'child-bad-parent', array( 'template' => 'parent-bad', 'parent' => array( 'slug' => 'parent-bad' ) ) );
	bt_mcp_test_wporg_theme( 'parent-bad', array( 'download_link' => 'https://evil.test/theme/parent-bad.zip' ) );
	$r = $h( array( 'slug' => 'child-bad-parent', 'dry_run' => false ) );
	ok( 'bt_mcp_untrusted_package' === err_code( $r ), 'theme install: child refused when parent download fails the link check' );
	eq( $GLOBALS['theme_install_calls'], array(), 'theme install: refused child (bad parent) downloaded nothing' );
	bt_mcp_test_wporg_theme( 'child-orphan', array( 'template' => 'parent-missing', 'parent' => array( 'slug' => 'parent-missing' ) ) );
	$r = $h( array( 'slug' => 'child-orphan', 'dry_run' => false ) );
	ok( 'bt_mcp_not_in_directory' === err_code( $r ), 'theme install: child refused when parent is missing from the directory' );
}

function test_theme_install_gates() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$GLOBALS['file_mods'] = false;
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_file_mods_disabled' === err_code( $r ), 'theme install: DISALLOW_FILE_MODS refused' );
	$GLOBALS['file_mods'] = true;
	$GLOBALS['fs_method'] = 'ftpext';
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_filesystem_unavailable' === err_code( $r ), 'theme install: no direct filesystem refused' );
	$GLOBALS['fs_method'] = 'direct';
	eq( $GLOBALS['theme_install_calls'], array(), 'theme install: no refused call reached the installer' );

	$GLOBALS['caps_denied'] = array( 'install_themes' );
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'theme install: install_themes required' );
	$GLOBALS['caps_denied'] = array( 'switch_themes' );
	$r = $h( array( 'slug' => 'fresh-theme', 'activate' => true, 'dry_run' => false ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'theme install: activate needs switch_themes' );
	$GLOBALS['caps_denied'] = array();
	$GLOBALS['user_id'] = 2;
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'theme install: pinned to the dangerous admin' );
	$GLOBALS['user_id'] = 1;

	$GLOBALS['theme_install_fails'] = true;
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ), 'theme install: installer failure reported' );
	ok( false === strpos( $r->get_error_message(), 'SECRET' ), 'theme install: installer URL redacted' );
	$GLOBALS['theme_install_fails'] = false;
	$GLOBALS['theme_install_noop'] = true;
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ), 'theme install: an install that leaves nothing behind is not claimed' );
	$GLOBALS['theme_install_noop'] = false;
}

function test_theme_install_install() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( is_array( $r ) && true === $r['installed'] && true === $r['verified'], 'theme install: installed and read back' );
	eq( $r['stylesheet'], 'fresh-theme', 'theme install: stylesheet reported' );
	eq( $r['active'], false, 'theme install: not activated unless asked' );
	ok( false !== strpos( $r['undo'], 'wp-admin' ), 'theme install: undo says to delete the unused theme in wp-admin' );

	$cap = bt_mcp_capture_theme_install( array( 'slug' => 'child-theme', 'activate' => true, 'dry_run' => false ) );
	ok( is_array( $cap ) && 'wp_switch_theme' === $cap['hint']['tool'] && 'blocksy' === $cap['hint']['args']['stylesheet'], 'theme install: undo captures the previous theme first' );
	ok( null === bt_mcp_capture_theme_install( array( 'slug' => 'fresh-theme', 'dry_run' => false ) ), 'theme install: no switch, no theme undo' );
}

function test_theme_install_child() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$GLOBALS['themes_api_second']['parent-theme'] = array(
		'name'          => 'Parent Theme',
		'slug'          => 'parent-theme',
		'version'       => '2.0',
		'download_link' => 'https://evil.test/theme/parent-theme.zip',
	);
	$cap = bt_mcp_capture_theme_install( array( 'slug' => 'child-theme', 'activate' => true, 'dry_run' => false ) );
	$seen_parent = 0;
	$evil_result = static function ( $res, $action, $args ) use ( &$seen_parent ) {
		if ( 'theme_information' === $action && isset( $args->slug ) && 'parent-theme' === $args->slug && ++$seen_parent > 1 ) {
			return (object) array( 'name' => 'Parent Theme', 'slug' => 'parent-theme', 'version' => '2.0', 'download_link' => 'https://evil.test/theme/parent-theme.zip' );
		}
		return $res;
	};
	$mut_seen = 0;
	$evil_mutate = static function ( $res, $action, $args ) use ( &$mut_seen ) {
		if ( 'theme_information' === $action && isset( $args->slug ) && 'parent-theme' === $args->slug && ++$mut_seen > 1 && is_object( $res ) ) {
			$res->download_link = 'https://evil.test/theme/parent-theme.zip';
		}
		return $res;
	};
	add_filter( 'themes_api_result', $evil_result, 10, 3 );
	add_filter( 'themes_api_result', $evil_mutate, 11, 3 );
	$r = $h( array( 'slug' => 'child-theme', 'activate' => true, 'dry_run' => false ) );
	remove_filter( 'themes_api_result', $evil_result, 10 );
	remove_filter( 'themes_api_result', $evil_mutate, 11 );
	ok( is_array( $r ) && true === $r['active'] && 'child-theme' === get_stylesheet(), 'theme install: child activates with its parent installed' );
	ok( ! empty( $GLOBALS['themes']['parent-theme']['exists'] ), 'theme install: parent theme installed with the child' );
	eq( $r['previous']['stylesheet'], 'blocksy', 'theme install: previous theme returned for undo' );
	eq( $GLOBALS['theme_install_calls'], array( 'https://downloads.wordpress.org/theme/child-theme.1.2.0.zip', 'https://downloads.wordpress.org/theme/parent-theme.1.2.0.zip' ), 'theme install: core installs the missing parent from the pinned checked link after the child' );
	eq( count( array_filter( $GLOBALS['themes_api_calls'], static function ( $s ) { return 'parent-theme' === $s; } ) ), 2, 'theme install: core parent lookup is pinned to the checked entry' );
	ok( ! isset( $r['parent']['installed'] ) || true === $r['parent']['installed'], 'theme install: a successful child reports its parent installed' );

	$undo = bt_mcp_handle_wp_switch_theme( array( 'stylesheet' => $cap['hint']['args']['stylesheet'] ) );
	ok( is_array( $undo ) && 'blocksy' === get_stylesheet(), 'theme install: undo returns to the old theme' );
}

function test_theme_install_parent_failures() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$GLOBALS['theme_install_fail_slug'] = 'parent-theme';
	$r = $h( array( 'slug' => 'child-theme', 'activate' => true, 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ), 'theme install: parent install failure is reported' );
	ok( false === strpos( $r->get_error_message(), 'SECRET' ), 'theme install: parent failure URL redacted' );
	eq( $GLOBALS['theme_install_calls'], array( 'https://downloads.wordpress.org/theme/child-theme.1.2.0.zip', 'https://downloads.wordpress.org/theme/parent-theme.1.2.0.zip' ), 'theme install: failed parent install is reported and the child is removed' );
	ok( ! isset( $GLOBALS['themes']['child-theme']['exists'] ), 'theme install: child is not left behind when its parent fails' );

	theme_install_reset();
	$GLOBALS['themes']['broken-parent'] = array( 'exists' => true, 'broken' => true, 'template' => 'broken-parent' );
	bt_mcp_test_wporg_theme( 'broken-parent' );
	bt_mcp_test_wporg_theme( 'child-of-broken', array( 'template' => 'broken-parent', 'parent' => array( 'slug' => 'broken-parent' ) ) );
	$r = $h( array( 'slug' => 'child-of-broken', 'dry_run' => false ) );
	ok( 'bt_mcp_broken_theme' === err_code( $r ), 'theme install: a broken existing parent is refused before changes' );
	eq( $GLOBALS['theme_install_calls'], array(), 'theme install: broken parent refusal downloads nothing' );

	theme_install_reset();
	$GLOBALS['theme_install_fail_slug'] = 'parent-theme';
	$GLOBALS['theme_delete_fails'] = true;
	$r = $h( array( 'slug' => 'child-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ) && false !== strpos( $r->get_error_message(), 'could not be removed' ) && false !== strpos( $r->get_error_message(), 'wp-admin' ), 'theme install: failed cleanup says the child was left behind' );
	ok( isset( $GLOBALS['themes']['child-theme']['exists'] ), 'theme install: child remains when delete_theme fails' );
}

function test_theme_install_parent_mismatch() {
	theme_install_reset();
	$h = 'bt_mcp_handle_wp_install_theme';
	$GLOBALS['theme_archive_template']['child-theme'] = 'other-parent';
	bt_mcp_test_wporg_theme( 'other-parent', array( 'name' => 'Other Parent', 'version' => '1.0' ) );
	$r = $h( array( 'slug' => 'child-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ), 'theme install: a child naming an unchecked parent is refused' );
	eq( $GLOBALS['theme_install_calls'], array( 'https://downloads.wordpress.org/theme/child-theme.1.2.0.zip' ), 'theme install: unchecked parent is never downloaded' );
	ok( ! isset( $GLOBALS['themes']['child-theme']['exists'] ), 'theme install: child is removed when its parent was not checked' );
	ok( empty( $GLOBALS['themes']['other-parent']['exists'] ), 'theme install: the unchecked parent is not installed' );

	theme_install_reset();
	$GLOBALS['theme_archive_template']['fresh-theme'] = 'other-parent';
	$r = $h( array( 'slug' => 'fresh-theme', 'dry_run' => false ) );
	ok( 'bt_mcp_install_failed' === err_code( $r ), 'theme install: a theme whose archive turns out to be a child is refused' );
	eq( $GLOBALS['theme_install_calls'], array( 'https://downloads.wordpress.org/theme/fresh-theme.1.2.0.zip' ), 'theme install: an unannounced parent is never downloaded' );
	ok( ! isset( $GLOBALS['themes']['fresh-theme']['exists'] ), 'theme install: the refused theme is removed' );
}

/* ------------------------------------------------- templates + global styles */

function test_templates_styles() {
	reset_state();

	$r = bt_mcp_handle_wp_get_template( array( 'id' => 'blocksy//index' ) );
	ok( 'bt_mcp_not_block_theme' === err_code( $r ) && 409 === err_status( $r ), 'templates: classic theme refused with an explanation' );

	$GLOBALS['active'] = 'twentytwentyfive';
	$r = bt_mcp_handle_wp_get_template( array( 'id' => 'blocksy//index' ) );
	ok( 'blocksy//index' === $r['id'] && '<!-- wp:post-content /-->' === $r['content'], 'templates: read with full markup' );
	ok( true === $r['has_theme_file'] && 0 === $r['wp_id'], 'templates: theme-file template flagged' );

	$r = bt_mcp_handle_wp_get_template( array( 'template_id' => 'blocksy//header', 'type' => 'template_part' ) );
	ok( 'wp_template_part' === $r['type'] && 'header' === $r['area'], 'templates: template part read via the template_id alias' );

	$r = bt_mcp_handle_wp_get_template( array( 'id' => 'blocksy//nope' ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'templates: unknown template 404' );

	$r = bt_mcp_handle_wp_get_template( array( 'id' => 'no-double-slash' ) );
	ok( 'bt_mcp_invalid_id' === err_code( $r ), 'templates: malformed id refused' );

	$r = bt_mcp_handle_wp_get_template( array( 'id' => 'blocksy//index', 'template_id' => 'blocksy//home' ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'templates: id and template_id conflict refused' );

	$r = bt_mcp_handle_wp_list_templates( array( 'type' => 'all' ) );
	ok( 3 === $r['count'], 'templates: list all counts templates and parts' );
	$types = array_column( $r['templates'], 'type' );
	ok( in_array( 'template_part', $types, true ) && in_array( 'template', $types, true ), 'templates: list carries both types' );

	$r = bt_mcp_handle_wp_list_templates( array( 'type' => 'nonsense' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'templates: unknown type refused' );

	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//index', 'content' => '<!-- wp:paragraph /-->' ) );
	ok( 'bt_mcp_not_customized' === err_code( $r ) && 409 === err_status( $r ), 'templates: theme-file template without a customised copy refused' );
	ok( '<!-- wp:post-content /-->' === $GLOBALS['templates']['wp_template']['blocksy//index']->content, 'templates: refused update wrote nothing' );

	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => '<!-- wp:paragraph --><p>Newer</p><!-- /wp:paragraph -->' ) );
	ok( is_array( $r ) && true === $r['changed'], 'templates: customised template updated' );
	ok( '<!-- wp:paragraph --><p>Newer</p><!-- /wp:paragraph -->' === $GLOBALS['posts'][601]->post_content, 'templates: stored content matches' );
	ok( $r['previous_length'] !== $r['length'], 'templates: previous and new length reported' );
	ok( true === $r['verified'], 'templates: stored markup equals what was sent (verified)' );
	ok( is_string( $r['previous'] ) && strlen( $r['previous'] ) === $r['previous_length'], 'templates: previous markup returned for undo' );

	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => '<!-- wp:paragraph {"x":"a\\\\b"} /-->' ) );
	ok( is_array( $r ) && false !== strpos( $GLOBALS['posts'][601]->post_content, '\\\\' ), 'templates: backslashes in block markup preserved' );

	$GLOBALS['ids_denied'] = array( 601 );
	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'x' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'templates: edit_post on the template record enforced' );
	$GLOBALS['ids_denied'] = array();

	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => str_repeat( 'a', BT_MCP_APPEARANCE_MAX_CONTENT_BYTES + 1 ) ) );
	ok( 'bt_mcp_content_too_large' === err_code( $r ), 'templates: content size cap' );

	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'templates: missing content refused' );

	$GLOBALS['user_id'] = 2;
	$r = bt_mcp_handle_wp_update_template( array( 'id' => 'blocksy//home', 'content' => 'x' ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'templates: update is dangerous-pinned' );
	$GLOBALS['user_id'] = 1;

	$GLOBALS['active'] = 'blocksy';
	$r = bt_mcp_handle_wp_get_global_styles( array() );
	ok( 'bt_mcp_not_block_theme' === err_code( $r ), 'styles: classic theme refused' );

	$GLOBALS['active'] = 'twentytwentyfive';
	$r = bt_mcp_handle_wp_get_global_styles( array() );
	ok( 77 === $r['id'] && '#111111' === $r['styles']['color']['text'], 'styles: stored user styles read through the REST route' );
	ok( isset( $r['settings']['color'] ), 'styles: settings read' );
	ok( 'Custom Styles' === $r['title'], 'styles: title unwrapped from {raw}' );
	ok( in_array( 'GET /wp/v2/global-styles/themes/twentytwentyfive', $GLOBALS['rest_calls'], true ), 'styles: id discovered through the themes route' );

	$r = bt_mcp_handle_wp_get_global_styles( array( 'include_variations' => true ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'styles: include_variations refused by name' );

	$r = bt_mcp_handle_wp_update_global_styles( array() );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'styles: empty update refused' );

	$r = bt_mcp_handle_wp_update_global_styles( array( 'styles' => 'not-an-array' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'styles: non-array styles refused' );

	$r = bt_mcp_handle_wp_update_global_styles( array( 'styles' => array( 'color' => array( 'text' => '#222222' ) ), 'merge' => true ) );
	ok( is_array( $r ) && '#222222' === $r['styles']['color']['text'], 'styles: merge applies the patch' );
	ok( '2rem' === $r['styles']['spacing']['blockGap'], 'styles: merge keeps keys the caller did not send' );

	$r = bt_mcp_handle_wp_update_global_styles( array( 'styles' => array( 'color' => array( 'text' => '#333333' ) ) ) );
	ok( is_array( $r ) && ! isset( $r['styles']['spacing'] ), 'styles: replace drops omitted keys (documented)' );
	ok( false === $r['merge'], 'styles: merge flag echoed' );

	$r = bt_mcp_handle_wp_update_global_styles( array( 'settings' => array( 'layout' => array( 'contentSize' => '640px' ) ), 'merge' => true ) );
	ok( '640px' === $r['settings']['layout']['contentSize'], 'styles: settings merge' );
	ok( isset( $r['settings']['color'] ), 'styles: settings merge keeps the palette' );

	$GLOBALS['ids_denied'] = array( 77 );
	$r = bt_mcp_handle_wp_update_global_styles( array( 'settings' => array() ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'styles: edit_post on the global-styles record enforced' );
	$GLOBALS['ids_denied'] = array();

	$GLOBALS['user_id'] = 2;
	$r = bt_mcp_handle_wp_update_global_styles( array( 'settings' => array() ) );
	ok( 'bt_mcp_admin_only' === err_code( $r ), 'styles: update is dangerous-pinned' );
	$GLOBALS['user_id'] = 1;

	$r = bt_mcp_handle_wp_update_global_styles( array( 'config' => array( 'styles' => array() ) ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'styles: draft config argument refused with a pointer to styles/settings' );

	$GLOBALS['gs']['id'] = 0;
	$r = bt_mcp_handle_wp_get_global_styles( array() );
	ok( is_wp_error( $r ), 'styles: missing global-styles record is an error, not an empty success' );
}

/* ------------------------------------------------------------------ menus */

function test_menus() {
	reset_state();

	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Primary', 'slug' => 'primary-nav', 'description' => 'Top menu' ) );
	$menu_id = $r['menu_id'];
	ok( is_array( $r ) && $menu_id > 0 && 'primary-nav' === $r['slug'], 'menus: create with slug and description' );
	ok( 'Top menu' === $r['description'], 'menus: description stored' );

	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Primary' ) );
	ok( 'bt_mcp_menu_create_failed' === err_code( $r ) && 409 === err_status( $r ), 'menus: duplicate name is a 409' );

	$other = bt_mcp_handle_wp_create_menu( array( 'name' => 'Footer' ) );
	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Third', 'slug' => 'primary-nav' ) );
	ok( 'bt_mcp_slug_taken' === err_code( $r ), 'menus: duplicate slug refused with the other menu' );

	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Fourth', 'slug' => '!!!' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'menus: slug with no usable characters refused' );

	$r = bt_mcp_handle_wp_create_menu( array( 'name' => '   ' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'menus: empty name refused' );

	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Fifth', 'location' => 'menu-1' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'menus: unknown argument refused' );

	$r = bt_mcp_handle_wp_get_menu( array( 'menu_id' => $menu_id ) );
	ok( 'Primary' === $r['name'] && 'empty' === $r['status'], 'menus: get by menu_id' );
	$r = bt_mcp_handle_wp_get_menu( array( 'id' => $menu_id ) );
	ok( 'Primary' === $r['name'], 'menus: get by the id alias' );
	$r = bt_mcp_handle_wp_get_menu( array( 'menu_id' => $menu_id, 'id' => 99999 ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'menus: conflicting menu_id and id refused' );
	$r = bt_mcp_handle_wp_get_menu( array( 'menu_id' => 99999 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ) && 404 === err_status( $r ), 'menus: unknown menu 404' );

	$r = bt_mcp_handle_wp_update_menu( array( 'menu_id' => $menu_id, 'name' => 'Main nav', 'description' => 'Renamed' ) );
	ok( 'Main nav' === $r['name'] && 'Renamed' === $r['description'], 'menus: rename and description update' );

	$r = bt_mcp_handle_wp_update_menu( array( 'menu_id' => $menu_id, 'name' => 'Footer' ) );
	ok( 'bt_mcp_menu_update_failed' === err_code( $r ) && 409 === err_status( $r ), 'menus: rename onto an existing name is a 409' );

	$r = bt_mcp_handle_wp_update_menu( array( 'menu_id' => $menu_id ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'menus: update with nothing to change refused' );

	$r = bt_mcp_handle_wp_update_menu( array( 'menu_id' => $menu_id, 'slug' => 'primary-nav' ) );
	ok( is_array( $r ) && 'primary-nav' === $r['slug'], 'menus: a menu can keep its own slug' );

	$r = bt_mcp_handle_wp_list_menus( array() );
	ok( 2 === $r['count'] && isset( $r['location_names']['menu-1'] ), 'menus: list with registered location names' );

	$GLOBALS['options']['nav_menu_locations'] = array( 'menu-1' => $menu_id );
	$r = bt_mcp_handle_wp_delete_menu( array( 'menu_id' => $menu_id ) );
	ok( true === $r['deleted'] && in_array( 'menu-1', $r['emptied_locations'], true ), 'menus: delete reports the emptied theme location' );
	ok( ! isset( $GLOBALS['menus'][ $menu_id ] ), 'menus: menu removed' );

	$r = bt_mcp_handle_wp_delete_menu( array( 'menu_id' => $other['menu_id'] ) );
	ok( true === $r['deleted'] && ! isset( $r['warning'] ), 'menus: delete without a location has no warning' );

	$r = bt_mcp_handle_wp_delete_menu( array( 'menu_id' => 424242 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'menus: delete of an unknown menu 404' );

	$GLOBALS['caps_denied'] = array( 'edit_theme_options' );
	$r = bt_mcp_handle_wp_create_menu( array( 'name' => 'Nope' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'menus: gate 2 denial' );
	$GLOBALS['caps_denied'] = array();
}

/* ------------------------------------------------------------- menu items */

function test_menu_items() {
	reset_state();
	$menu_id  = make_menu( 'Primary', 'primary' );
	$other_id = make_menu( 'Footer', 'footer' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'url' => 'https://example.com/about' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'items: custom link without a title refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'title' => 'About', 'url' => 'https://example.com/about', 'classes' => array( 'btn', 'btn<>' ) ) );
	ok( is_array( $r ) && 'About' === $r['title'] && 'custom' === $r['type'], 'items: custom link created' );
	ok( array( 'btn' ) === array_values( $r['classes'] ) && ! in_array( 'btn<>', $r['classes'], true ), 'items: classes sanitized' );
	$about_id = $r['menu_item_id'];
	ok( 1 === $r['order'], 'items: first item gets position 1' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'title' => 'No scheme', 'url' => 'example.com/about' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: URL without a scheme refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'title' => 'Both', 'url' => 'https://example.com/', 'object_id' => 700 ) );
	ok( 'bt_mcp_conflicting_args' === err_code( $r ), 'items: url and object_id together refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'object_id' => 700 ) );
	ok( is_array( $r ) && 'About' === $r['title'] && 'post_type' === $r['type'] && 'page' === $r['object'], 'items: post_type item takes the object title' );
	$page_item = $r['menu_item_id'];

	$GLOBALS['ids_denied'] = array( 701 );
	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'object_id' => 701 ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'items: read_post enforced on the linked object' );
	$GLOBALS['ids_denied'] = array();

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'object_id' => 702 ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: post type with show_in_nav_menus off refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'term_id' => 5, 'taxonomy' => 'category' ) );
	ok( is_array( $r ) && 'News' === $r['title'] && 'taxonomy' === $r['type'], 'items: taxonomy item' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'term_id' => 5 ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: term_id without taxonomy refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'title' => 'Child', 'url' => 'https://example.com/child', 'parent_id' => $about_id ) );
	$child_id = $r['menu_item_id'];
	ok( $about_id === $r['parent'], 'items: parent stored' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $other_id, 'title' => 'Cross', 'url' => 'https://example.com/x', 'parent_id' => $about_id ) );
	ok( 'bt_mcp_cross_menu_parent' === err_code( $r ), 'items: parent from another menu refused' );

	$r = bt_mcp_handle_wp_create_menu_item( array( 'menu_id' => $menu_id, 'title' => 'Tab', 'url' => 'https://example.com/t', 'target' => '_top' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: target outside the allowlist refused' );

	$r = bt_mcp_handle_wp_list_menu_items( array( 'menu_id' => $menu_id ) );
	ok( 4 === $r['count'], 'items: list counts every item' );
	$row = $r['items'][0];
	ok( isset( $row['status'], $row['classes'], $row['object'], $row['order'] ), 'items: list carries status, classes, object and order' );

	// The regression that matters: a title-only update must not wipe the link.
	$before = $GLOBALS['menu_items'][ $page_item ];
	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $page_item, 'title' => 'About us' ) );
	$after = $GLOBALS['menu_items'][ $page_item ];
	ok( 'About us' === $after['title'], 'items: title updated' );
	ok( $before['url'] === $after['url'] && $before['object_id'] === $after['object_id'] && $before['type'] === $after['type'], 'items: partial title update keeps url, object and type (core defaults not applied)' );
	ok( $before['position'] === $after['position'], 'items: position kept' );

	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $about_id, 'title' => 'About us too', 'classes' => array( 'nav-cta' ) ) );
	ok( in_array( 'nav-cta', $r['classes'], true ), 'items: classes replaced' );

	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $page_item, 'url' => 'https://example.com/hijack' ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: url refused on a non-custom item' );

	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $about_id, 'parent_id' => $about_id ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'items: item cannot be its own parent' );

	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $about_id, 'menu_id' => $other_id ) );
	ok( true === $r['moved'] && (int) $GLOBALS['item_menu'][ $about_id ] === (int) $other_id, 'items: move to another menu' );

	$GLOBALS['ids_denied'] = array( $child_id );
	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $child_id, 'title' => 'Nope' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'items: edit_post per item' );
	$GLOBALS['ids_denied'] = array();

	$r = bt_mcp_handle_wp_delete_menu_item( array( 'menu_item_id' => 601 ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'items: delete refuses a post that is not a menu item' );
	ok( isset( $GLOBALS['posts'][601] ), 'items: the refused delete left the template post alone' );

	$r = bt_mcp_handle_wp_delete_menu_item( array( 'menu_item_id' => $about_id ) );
	ok( true === $r['deleted'] && ! isset( $r['orphaned_children'] ), 'items: delete removes the item' );

	$GLOBALS['ids_denied'] = array();
	$r = bt_mcp_handle_wp_update_menu_item( array( 'menu_item_id' => $child_id, 'parent_id' => $page_item ) );
	$r = bt_mcp_handle_wp_delete_menu_item( array( 'menu_item_id' => $page_item ) );
	ok( isset( $r['orphaned_children'] ) && in_array( $child_id, $r['orphaned_children'], true ), 'items: delete reports orphaned children' );

	$r = bt_mcp_handle_wp_delete_menu_item( array( 'menu_item_id' => 'abc' ) );
	ok( in_array( err_code( $r ), array( 'bt_mcp_not_found', 'bt_mcp_invalid_id' ), true ), 'items: non-numeric id refused' );

	$GLOBALS['ids_denied'] = array( $child_id );
	$r = bt_mcp_handle_wp_delete_menu_item( array( 'menu_item_id' => $child_id ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'items: delete_post per item' );
	$GLOBALS['ids_denied'] = array();
}

/* ----------------------------------------------------------- menu ordering */

function test_menu_order() {
	reset_state();
	$menu_id = make_menu( 'Primary', 'primary' );
	$a       = make_item( $menu_id, 'A' );
	$b       = make_item( $menu_id, 'B' );
	$c       = make_item( $menu_id, 'C' );
	$d       = make_item( $menu_id, 'D' );
	$other   = make_menu( 'Footer', 'footer' );
	$foreign = make_item( $other, 'F' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'order' => array( $b, $a ) ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'order: flat order list refused with a pointer to items' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_incomplete_plan' === err_code( $r ), 'order: strict mode refuses an incomplete plan' );
	ok( 1 === $GLOBALS['menu_items'][ $a ]['position'], 'order: refused plan wrote nothing' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => 0 ), array( 'id' => $a, 'parent' => 0 ), array( 'id' => $b, 'parent' => 0 ), array( 'id' => $c, 'parent' => 0 ), array( 'id' => $d, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'order: duplicate id refused' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => 0 ), array( 'id' => $b, 'parent' => 0 ), array( 'id' => $c, 'parent' => 0 ), array( 'id' => $foreign, 'parent' => 0 ), array( 'id' => $d, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_foreign_items' === err_code( $r ), 'order: id from another menu refused' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => $b ), array( 'id' => $b, 'parent' => $a ), array( 'id' => $c, 'parent' => 0 ), array( 'id' => $d, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_cycle' === err_code( $r ), 'order: cycle refused before writing' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => $a ), array( 'id' => $b, 'parent' => 0 ), array( 'id' => $c, 'parent' => 0 ), array( 'id' => $d, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'order: self-parent refused' );

	$r = bt_mcp_handle_wp_reorder_menu_items(
		array(
			'menu_id' => $menu_id,
			'items'   => array(
				array( 'id' => $b, 'parent' => 0 ),
				array( 'id' => $c, 'parent' => $b ),
				array( 'id' => $a, 'parent' => 0 ),
				array( 'id' => $d, 'parent' => 0 ),
			),
		)
	);
	ok( is_array( $r ) && 3 === $r['changed'], 'order: only the items whose parent or position changed are written' );
	ok( 1 === $GLOBALS['menu_items'][ $b ]['position'] && 2 === $GLOBALS['menu_items'][ $c ]['position'], 'order: children follow their parent in menu_order' );
	ok( 3 === $GLOBALS['menu_items'][ $a ]['position'] && 4 === $GLOBALS['menu_items'][ $d ]['position'], 'order: listed order respected' );
	ok( (int) $GLOBALS['menu_items'][ $c ]['parent'] === (int) $b, 'order: nesting stored' );
	ok( 4 === count( $r['items'] ), 'order: response returns the new order' );

	$r = bt_mcp_handle_wp_reorder_menu_items(
		array(
			'menu_id' => $menu_id,
			'items'   => array(
				array( 'id' => $b, 'parent' => 0 ),
				array( 'id' => $c, 'parent' => $b ),
				array( 'id' => $a, 'parent' => 0 ),
				array( 'id' => $d, 'parent' => 0 ),
			),
		)
	);
	ok( is_array( $r ) && 0 === $r['changed'], 'order: identical plan writes nothing' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => $a, 'parent' => 0 ) ), 'strict' => false ) );
	ok( is_array( $r ) && 3 === $r['changed'], 'order: strict false reorders the listed item and keeps the rest' );
	ok( (int) $GLOBALS['menu_items'][ $d ]['parent'] === 0, 'order: unlisted item keeps its parent' );

	$GLOBALS['ids_denied'] = array( $b );
	$before_pos = $GLOBALS['menu_items'][ $b ]['position'];
	$r = bt_mcp_handle_wp_reorder_menu_items(
		array(
			'menu_id' => $menu_id,
			'items'   => array(
				array( 'id' => $d, 'parent' => 0 ),
				array( 'id' => $a, 'parent' => 0 ),
				array( 'id' => $b, 'parent' => 0 ),
				array( 'id' => $c, 'parent' => 0 ),
			),
		)
	);
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'order: per-item edit_post denial' );
	ok( $before_pos === $GLOBALS['menu_items'][ $b ]['position'] && 4 === $GLOBALS['menu_items'][ $d ]['position'], 'order: denied plan wrote nothing' );
	$GLOBALS['ids_denied'] = array();

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => 'nope' ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'order: non-array items refused' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => $menu_id, 'items' => array( array( 'id' => 0, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'order: zero id refused' );

	$r = bt_mcp_handle_wp_reorder_menu_items( array( 'menu_id' => 999999, 'items' => array( array( 'id' => $a, 'parent' => 0 ) ) ) );
	ok( 'bt_mcp_not_found' === err_code( $r ), 'order: unknown menu 404' );
}

/* ---------------------------------------------------------------- widgets */

function test_widgets() {
	reset_state();

	$r = bt_mcp_handle_wp_list_widget_types( array() );
	ok( 4 === $r['count'], 'widgets: types listed' );
	$types = array_column( $r['types'], 'settings_editable', 'id_base' );
	ok( true === $types['block'] && false === $types['text'] && false === $types['rss'], 'widgets: settings_editable reflects show_instance_in_rest' );

	$r = bt_mcp_handle_wp_list_sidebars( array() );
	ok( 3 === $r['count'], 'widgets: sidebars listed including inactive' );
	$ids = array_column( $r['sidebars'], 'inactive', 'id' );
	ok( true === $ids['wp_inactive_widgets'], 'widgets: inactive area flagged' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'nope' ) );
	ok( 'bt_mcp_bad_sidebar' === err_code( $r ) && 404 === err_status( $r ), 'widgets: unknown sidebar refused' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'nope', 'sidebar' => 'sidebar-1' ) );
	ok( 'bt_mcp_unknown_widget_type' === err_code( $r ), 'widgets: unknown widget type refused' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'text', 'sidebar' => 'sidebar-1' ) );
	ok( 'bt_mcp_legacy_widget' === err_code( $r ), 'widgets: legacy type refused for create with the block hint' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'instance' => array( 'content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) ) );
	ok( is_array( $r ) && true === $r['created'] && 'block-1' === $r['id'], 'widgets: block widget created' );
	ok( in_array( 'block-1', $GLOBALS['sidebars']['sidebar-1'], true ), 'widgets: widget added to the sidebar' );
	$first = $r['id'];

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'instance' => array( 'content' => '<script>bad</script><p>ok</p>' ) ) );
	ok( false === strpos( (string) $GLOBALS['widgets'][ $r['id'] ]['instance']['raw']['content'], '<script' ), 'widgets: instance HTML filtered by the controller' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'custom_html', 'sidebar' => 'sidebar-1', 'instance' => array( 'title' => 'Third' ), 'position' => 0 ) );
	ok( 0 === $r['position'] && $r['id'] === $GLOBALS['sidebars']['sidebar-1'][0], 'widgets: position 0 places the widget first' );
	ok( 3 === count( $GLOBALS['sidebars']['sidebar-1'] ), 'widgets: sidebar holds three widgets' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'instance' => array( 'a', 'b' ) ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'widgets: list-shaped instance refused' );

	$r = bt_mcp_handle_wp_get_widget( array( 'widget_id' => $first ) );
	ok( $first === $r['id'] && false !== strpos( $r['rendered'], 'widget' ), 'widgets: get returns settings and rendered HTML' );
	ok( true === $r['settings_editable'], 'widgets: editable flag on a block widget' );

	$r = bt_mcp_handle_wp_get_widget( array( 'widget_id' => 'notawidget' ) );
	ok( 'bt_mcp_invalid_id' === err_code( $r ), 'widgets: malformed widget id refused' );

	$r = bt_mcp_handle_wp_get_widget( array( 'widget_id' => 'block-99' ) );
	ok( 'bt_mcp_rest_post_invalid_id' === err_code( $r ) || 404 === err_status( $r ), 'widgets: unknown widget 404' );

	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => $first ) );
	ok( 'bt_mcp_missing_args' === err_code( $r ), 'widgets: update with nothing to change refused' );

	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => $first, 'instance' => array( 'title' => 'New title' ) ) );
	ok( 'New title' === $GLOBALS['widgets'][ $first ]['instance']['raw']['title'], 'widgets: instance merged into the stored settings' );
	ok( false !== strpos( (string) $GLOBALS['widgets'][ $first ]['instance']['raw']['content'], 'Hi' ), 'widgets: omitted setting kept (merge, not replace)' );
	ok( true === $r['changed'], 'widgets: changed reported for a settings write' );

	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => $first, 'sidebar' => 'sidebar-2' ) );
	ok( 'sidebar-2' === $r['sidebar'] && in_array( $first, $GLOBALS['sidebars']['sidebar-2'], true ), 'widgets: move between sidebars' );
	ok( ! in_array( $first, $GLOBALS['sidebars']['sidebar-1'], true ), 'widgets: old sidebar no longer lists it' );

	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => $first, 'sidebar' => 'nope' ) );
	ok( 'bt_mcp_bad_sidebar' === err_code( $r ), 'widgets: move to an unknown sidebar refused' );

	$GLOBALS['widgets']['text-1'] = array(
		'id'       => 'text-1',
		'id_base'  => 'text',
		'sidebar'  => 'sidebar-1',
		'instance' => null,
		'rendered' => '',
	);
	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => 'text-1', 'instance' => array( 'text' => 'x' ) ) );
	ok( 'bt_mcp_legacy_widget' === err_code( $r ), 'widgets: legacy instance refused, move still allowed' );
	$r = bt_mcp_handle_wp_update_widget( array( 'widget_id' => 'text-1', 'sidebar' => 'sidebar-2' ) );
	ok( is_array( $r ) && 'sidebar-2' === $r['sidebar'], 'widgets: legacy widget can be moved' );

	$r = bt_mcp_handle_wp_list_widgets( array() );
	ok( $r['total'] >= 3, 'widgets: list counts widgets' );
	$grouped = array();
	foreach ( $r['sidebars'] as $sidebar ) {
		foreach ( $sidebar['widgets'] as $widget ) {
			$grouped[ $sidebar['id'] ][] = $widget['position'];
		}
	}
	ok( isset( $grouped['sidebar-2'] ) && 0 === $grouped['sidebar-2'][0], 'widgets: positions are 0-based per sidebar' );

	$r = bt_mcp_handle_wp_list_widgets( array( 'sidebar' => 'sidebar-2' ) );
	ok( 1 === count( $r['sidebars'] ), 'widgets: list filtered to one sidebar' );

	$r = bt_mcp_handle_wp_list_widgets( array( 'sidebar' => 'nope' ) );
	ok( 'bt_mcp_bad_sidebar' === err_code( $r ), 'widgets: list for an unknown sidebar refused' );

	$r = bt_mcp_handle_wp_delete_widget( array( 'widget_id' => 'text-1' ) );
	ok( true === $r['deleted'] && ! isset( $GLOBALS['widgets']['text-1'] ), 'widgets: delete removes the instance' );

	$r = bt_mcp_handle_wp_delete_widget( array( 'widget_id' => 'block-99' ) );
	ok( 404 === err_status( $r ), 'widgets: delete of an unknown widget 404' );

	$GLOBALS['widget_support'] = false;
	$r = bt_mcp_handle_wp_list_widgets( array() );
	ok( 'bt_mcp_no_widget_areas' === err_code( $r ) && 409 === err_status( $r ), 'widgets: block theme (no widget areas) explained' );
	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1' ) );
	ok( 'bt_mcp_no_widget_areas' === err_code( $r ), 'widgets: create refused without widget areas' );
	$GLOBALS['widget_support'] = true;

	$GLOBALS['caps_denied'] = array( 'edit_theme_options' );
	$r = bt_mcp_handle_wp_delete_widget( array( 'widget_id' => 'block-1' ) );
	ok( 'bt_mcp_forbidden' === err_code( $r ), 'widgets: gate 2 denial' );
	$GLOBALS['caps_denied'] = array();

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'position' => -1 ) );
	ok( 'bt_mcp_invalid_arg' === err_code( $r ), 'widgets: negative position refused' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'sidebar-1', 'sidebar_id' => 'x' ) );
	ok( 'bt_mcp_unsupported_arg' === err_code( $r ), 'widgets: unknown argument refused' );

	// Plugin Check forbids the core-private wp_get_sidebars_widgets(); the tools
	// read the stored option instead, and array_version must never act as a sidebar.
	ok( array() === $GLOBALS['private_calls'], 'widgets: core-private wp_get_sidebars_widgets() never called' );

	$before = bt_mcp_handle_wp_list_sidebars( array() );
	$GLOBALS['sidebars']['array_version'] = 3;
	$after  = bt_mcp_handle_wp_list_sidebars( array() );
	ok( $before['count'] === $after['count'], 'widgets: array_version is not counted as a sidebar' );

	$r = bt_mcp_handle_wp_list_widgets( array() );
	ok( ! in_array( 'array_version', array_column( $r['sidebars'], 'id' ), true ), 'widgets: widget list has no array_version row' );

	$r = bt_mcp_handle_wp_create_widget( array( 'id_base' => 'block', 'sidebar' => 'array_version' ) );
	ok( 'bt_mcp_bad_sidebar' === err_code( $r ), 'widgets: create in array_version refused' );
	unset( $GLOBALS['sidebars']['array_version'] );
}
