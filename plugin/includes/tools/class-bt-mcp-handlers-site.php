<?php
/**
 * BT-MCP site-settings and permalink handlers (4 tools, 2 dangerous):
 * wp_get_site_settings, wp_update_site_settings, wp_get_permalink_structure,
 * wp_update_permalink_structure.
 *
 * Borrow: easy-mcp-ai/includes/tools/site/class-get-site-settings.php and
 * class-update-site-settings.php (option set, one-option-at-a-time writes);
 * royal-mcp/includes/MCP/Server.php (wp_get_permalink_structure and
 * wp_update_permalink_structure: the token-safe sanitizer that does NOT run
 * sanitize_text_field, %category% corruption warning, the dry-run preview with
 * sample current/proposed URLs and the affected-post-type split, the soft
 * rewrite flush, and the read-back). D-7: the permalink pair has no Easy base,
 * so Royal is the base and every field is allowlisted.
 *
 * Rewritten, not copied: no Royal settings toggle (BT-MCP's dangerous pin is the
 * gate), no undo store, no WriteVerifier class — the read-back is inline and a
 * mismatch restores the previous value and fails the call.
 *
 * Danger: wp_update_site_settings and wp_update_permalink_structure change
 * site-wide settings and every URL on the site. Both are pinned to the
 * designated admin user by BT_MCP_Capabilities::check_call(); manage_options is
 * re-checked here. Nothing writes wp-config.php or .htaccess: the rewrite flush
 * is soft (rewrite_rules option only).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_SITE_MAX_VALUE' ) ) {
	define( 'BT_MCP_SITE_MAX_VALUE', 2000 );
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when absent.
 * @return bool
 */
function bt_mcp_site_flag( $args, $key, $default = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		return (bool) $default;
	}
	return BT_MCP_Risk::truthy( $args[ $key ] );
}

/**
 * Reject arguments the tool does not implement.
 *
 * @param array  $args    Arguments.
 * @param array  $allowed Allowed argument names.
 * @param string $tool    Tool name.
 * @return true|WP_Error
 */
function bt_mcp_site_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool, 'for' );
}

/**
 * The site-settings allowlist.
 *
 * `write` is the subset this plugin will change. default_role, users_can_register,
 * siteurl and home are readable but never writable here: each is a privilege or
 * lockout surface that belongs in wp-admin, where WordPress asks for a second
 * confirmation.
 *
 * @return array Option name => array( type, write ).
 */
function bt_mcp_site_settings_map() {
	return array(
		'blogname'                    => array( 'text', true ),
		'blogdescription'             => array( 'text', true ),
		'admin_email'                 => array( 'email', true ),
		'timezone_string'             => array( 'timezone', true ),
		'gmt_offset'                  => array( 'offset', true ),
		'date_format'                 => array( 'format', true ),
		'time_format'                 => array( 'format', true ),
		'start_of_week'               => array( 'weekday', true ),
		'posts_per_page'              => array( 'int', true ),
		'show_on_front'               => array( 'front', true ),
		'page_on_front'               => array( 'page', true ),
		'blog_public'                 => array( 'public', true ),
		'wp_page_for_privacy_policy'  => array( 'page', true ),
		'siteurl'                     => array( 'readonly', false ),
		'home'                        => array( 'readonly', false ),
		'default_role'                => array( 'readonly', false ),
		'users_can_register'          => array( 'readonly', false ),
		'posts_per_rss'               => array( 'readonly', false ),
		'blog_charset'                => array( 'readonly', false ),
		'permalink_structure'         => array( 'readonly', false ),
		'category_base'               => array( 'readonly', false ),
		'tag_base'                    => array( 'readonly', false ),
		'language'                    => array( 'readonly', false ),
		'uploads_use_yearmonth_folders' => array( 'readonly', false ),
	);
}

/**
 * Validate and normalize one site setting.
 *
 * @param string $option Allowlisted option name.
 * @param mixed  $value  Raw argument.
 * @return string|int|WP_Error
 */
function bt_mcp_site_validate( $option, $value ) {
	if ( is_bool( $value ) ) {
		$value = $value ? '1' : '0';
	}
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'bt_mcp_bad_value', $option . ' must be a scalar value.', array( 'status' => 400 ) );
	}
	$value = (string) $value;
	if ( strlen( $value ) > BT_MCP_SITE_MAX_VALUE ) {
		return new WP_Error( 'bt_mcp_too_long', $option . ' is longer than ' . BT_MCP_SITE_MAX_VALUE . ' characters.', array( 'status' => 413 ) );
	}

	switch ( $option ) {
		case 'blogname':
			$clean = sanitize_text_field( $value );
			if ( '' === trim( $clean ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'blogname cannot be empty: WordPress uses it as the site title in the admin bar, feeds and emails.', array( 'status' => 400 ) );
			}
			return $clean;

		case 'blogdescription':
			return sanitize_text_field( $value );

		case 'admin_email':
			$clean = sanitize_email( $value );
			if ( '' === $clean || ! is_email( $clean ) ) {
				return new WP_Error( 'bt_mcp_bad_email', 'admin_email must be a valid address: WordPress sends password resets and new-user notices there, and an invalid value silently breaks both.', array( 'status' => 400 ) );
			}
			return $clean;

		case 'timezone_string':
			$clean = trim( $value );
			if ( '' === $clean ) {
				return '';
			}
			if ( function_exists( 'timezone_identifiers_list' ) ) {
				$zones = timezone_identifiers_list();
				if ( ! in_array( $clean, $zones, true ) ) {
					return new WP_Error( 'bt_mcp_bad_timezone', '"' . $clean . '" is not a timezone identifier (e.g. America/Chicago). Pass an empty string and use gmt_offset for a fixed offset.', array( 'status' => 400 ) );
				}
				return $clean;
			}
			return sanitize_text_field( $clean );

		case 'gmt_offset':
			if ( ! is_numeric( $value ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'gmt_offset must be a number between -12 and 14.', array( 'status' => 400 ) );
			}
			$offset = (float) $value;
			if ( $offset < -12 || $offset > 14 ) {
				return new WP_Error( 'bt_mcp_bad_value', 'gmt_offset must be between -12 and 14.', array( 'status' => 400 ) );
			}
			return (string) round( $offset, 4 );

		case 'date_format':
		case 'time_format':
			if ( preg_match( '/[\x00-\x1F]/', $value ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $option . ' must not contain control characters.', array( 'status' => 400 ) );
			}
			$clean = sanitize_text_field( $value );
			if ( '' === trim( $clean ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $option . ' cannot be empty.', array( 'status' => 400 ) );
			}
			return $clean;

		case 'start_of_week':
			if ( ! is_numeric( $value ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'start_of_week must be an integer 0-6 (0 = Sunday).', array( 'status' => 400 ) );
			}
			$day = (int) $value;
			if ( $day < 0 || $day > 6 ) {
				return new WP_Error( 'bt_mcp_bad_value', 'start_of_week must be 0-6 (0 = Sunday).', array( 'status' => 400 ) );
			}
			return $day;

		case 'posts_per_page':
			if ( ! is_numeric( $value ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'posts_per_page must be an integer 1-100.', array( 'status' => 400 ) );
			}
			$per = (int) $value;
			if ( $per < 1 || $per > 100 ) {
				return new WP_Error( 'bt_mcp_bad_value', 'posts_per_page must be 1-100.', array( 'status' => 400 ) );
			}
			return $per;

		case 'show_on_front':
			$clean = strtolower( trim( $value ) );
			if ( ! in_array( $clean, array( 'posts', 'page' ), true ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'show_on_front must be "posts" or "page".', array( 'status' => 400 ) );
			}
			return $clean;

		case 'page_on_front':
		case 'wp_page_for_privacy_policy':
			$id = absint( $value );
			if ( ! $id ) {
				return 0;
			}
			$page = get_post( $id );
			if ( ! $page || 'page' !== $page->post_type ) {
				return new WP_Error( 'bt_mcp_bad_page', $option . ' must be the ID of an existing page; ' . $id . ' is not a page.', array( 'status' => 400 ) );
			}
			if ( 'page_on_front' === $option && 'publish' !== $page->post_status ) {
				return new WP_Error( 'bt_mcp_bad_page', 'The front page must be published; page ' . $id . ' is ' . $page->post_status . '.', array( 'status' => 409 ) );
			}
			return $id;

		case 'blog_public':
			$clean = trim( $value );
			if ( ! in_array( $clean, array( '-1', '0', '1' ), true ) ) {
				return new WP_Error( 'bt_mcp_bad_value', 'blog_public must be -1 (hidden from search engines), 0 or 1.', array( 'status' => 400 ) );
			}
			return (int) $clean;
	}

	return new WP_Error( 'bt_mcp_setting_refused', $option . ' is not writable through this tool.', array( 'status' => 403 ) );
}

/**
 * Read one allowlisted setting in the shape a client expects.
 *
 * @param string $option Option name.
 * @param string $type   Type from the map.
 * @return mixed
 */
function bt_mcp_site_read( $option, $type ) {
	if ( 'language' === $option ) {
		return (string) get_option( 'WPLANG', get_locale() );
	}
	$value = get_option( $option, null );
	if ( 'public' === $type ) {
		return (int) $value;
	}
	if ( 'int' === $type || 'weekday' === $type || 'page' === $type ) {
		return (int) $value;
	}
	return $value;
}

/**
 * wp_get_site_settings: the allowlisted site settings plus what this tool may
 * write, so a client never has to guess.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_site_settings( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_site_settings' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_site_reject_unknown_args( $args, array(), 'wp_get_site_settings' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read site settings.', array( 'status' => 403 ) );
	}

	$settings = array();
	$writable = array();
	$readonly = array();
	foreach ( bt_mcp_site_settings_map() as $option => $meta ) {
		$settings[ $option ] = bt_mcp_site_read( $option, $meta[0] );
		if ( ! empty( $meta[1] ) ) {
			$writable[] = $option;
		} else {
			$readonly[] = $option;
		}
	}
	return array(
		'settings' => $settings,
		'writable' => $writable,
		'readonly' => $readonly,
		'note'     => 'siteurl, home, default_role and users_can_register are reported but never writable here: each is a lockout or privilege-escalation surface that belongs in wp-admin.',
	);
}

/**
 * wp_update_site_settings: validate every supplied option, write, read back.
 *
 * Accepts the options as top-level arguments or inside a `settings` object. All
 * validation happens before the first write, so a request with one bad value
 * changes nothing.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_site_settings( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_site_settings' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change site settings.', array( 'status' => 403 ) );
	}

	$map     = bt_mcp_site_settings_map();
	$allowed = array_keys( $map );
	$allowed[] = 'settings';
	$unknown = bt_mcp_site_reject_unknown_args( $args, $allowed, 'wp_update_site_settings' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$input = array();
	if ( isset( $args['settings'] ) ) {
		if ( ! is_array( $args['settings'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'settings must be an object of option name => value.', array( 'status' => 400 ) );
		}
		$input = $args['settings'];
	}
	foreach ( $allowed as $name ) {
		if ( 'settings' === $name || ! array_key_exists( $name, $args ) ) {
			continue;
		}
		if ( array_key_exists( $name, $input ) ) {
			return new WP_Error( 'bt_mcp_conflicting_args', '"' . $name . '" was sent both as a top-level argument and inside settings. Send it once.', array( 'status' => 400 ) );
		}
		$input[ $name ] = $args[ $name ];
	}

	if ( ! $input ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'No setting supplied. Accepted: ' . implode( ', ', array_keys( array_filter( $map, static function ( $m ) {
			return ! empty( $m[1] );
		} ) ) ) . '.', array( 'status' => 400 ) );
	}

	$refused  = array();
	$values   = array();
	$previous = array();
	foreach ( $input as $option => $raw ) {
		$option = (string) $option;
		if ( ! isset( $map[ $option ] ) || empty( $map[ $option ][1] ) ) {
			$refused[ $option ] = 'bt_mcp_setting_refused';
			continue;
		}
		$clean = bt_mcp_site_validate( $option, $raw );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$values[ $option ]   = $clean;
		$previous[ $option ] = get_option( $option );
	}
	if ( ! $values ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'None of the supplied keys is writable through this tool (' . implode( ', ', array_keys( $refused ) ) . ').', array( 'status' => 403, 'refused' => $refused ) );
	}

	// One of the two front-page options can make the pair inconsistent, and
	// core ignores gmt_offset while timezone_string is set.
	$effective = array();
	foreach ( array_keys( $map ) as $name ) {
		$effective[ $name ] = array_key_exists( $name, $values ) ? $values[ $name ] : get_option( $name );
	}
	if ( 'page' === $effective['show_on_front'] && empty( $effective['page_on_front'] ) ) {
		return new WP_Error( 'bt_mcp_bad_page_on_front', 'show_on_front is "page" but page_on_front is empty; WordPress would show a blank home page. Set page_on_front to a published page ID.', array( 'status' => 409 ) );
	}
	if ( array_key_exists( 'timezone_string', $values ) && '' !== $values['timezone_string'] && array_key_exists( 'gmt_offset', $values ) ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'Send either timezone_string or gmt_offset: WordPress ignores gmt_offset while timezone_string is set, so writing both reports a change to one that has no effect.', array( 'status' => 400 ) );
	}

	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_update_site_settings',
		array(),
		array( 'target' => 'site_settings', 'option_names' => array_keys( $values ) )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$changed   = array();
	$unchanged = array();
	foreach ( $values as $option => $clean ) {
		if ( (string) get_option( $option ) === (string) $clean ) {
			$unchanged[] = $option;
			continue;
		}
		update_option( $option, $clean );
		$stored = get_option( $option );
		if ( (string) $stored !== (string) $clean && html_entity_decode( (string) $stored, ENT_QUOTES, 'UTF-8' ) !== (string) $clean ) {
			// Core entity-encodes some option values on save (blogname "A & B"
			// stores as "A &amp; B"). Decode-compare accepts core's own
			// encoding; anything else still counts as a real mismatch.
			// Restore everything this call already wrote, newest first.
			foreach ( array_reverse( $changed ) as $done ) {
				update_option( $done, $previous[ $done ] );
			}
			if ( $values[ $option ] !== $previous[ $option ] ) {
				update_option( $option, $previous[ $option ] );
			}
			BT_MCP_Change_Guard::cancel_change( $guard );
			return new WP_Error(
				'bt_mcp_write_mismatch',
				'WordPress stored a different value for ' . $option . ' (' . wp_json_encode( $stored ) . ' instead of ' . wp_json_encode( $clean ) . '); every option this call changed was restored.',
				array( 'status' => 500, 'restored' => true, 'option' => $option )
			);
		}
		$changed[] = $option;
	}

	$saved = array();
	foreach ( $values as $option => $meta ) {
		$saved[ $option ] = bt_mcp_site_read( $option, $map[ $option ][0] );
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge(
		array(
			'updated'   => ! empty( $changed ),
			'changed'   => $changed,
			'unchanged' => $unchanged,
			'saved'     => $saved,
			'previous'  => $previous,
			'verified'  => true,
			'refused'   => $refused,
		),
		$health
	);
}

/**
 * Rewrite tokens WordPress documents for the post permalink structure.
 *
 * @return string[]
 */
function bt_mcp_site_permalink_tokens() {
	return array( '%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%', '%postname%', '%post_id%', '%category%', '%author%', '%pagename%' );
}

/**
 * Sanitize a permalink structure without eating its tokens.
 *
 * sanitize_text_field() strips anything shaped like %XX (its percent-encoding
 * pattern), so it turns "/%category%/%postname%/" into "/%tegory%/..." — every
 * %ca-style token in a valid structure is destroyed. This approximates core's
 * own permalink-form handling instead: invalid UTF-8 out, tags out, "#" out,
 * whitespace out, trim. Unknown tokens are refused by the caller, which also
 * catches any remaining mangling.
 *
 * @param mixed $raw Raw structure.
 * @return string
 */
function bt_mcp_site_permalink_clean( $raw ) {
	if ( ! is_scalar( $raw ) ) {
		return '';
	}
	$value = (string) $raw;
	if ( function_exists( 'wp_check_invalid_utf8' ) ) {
		$value = wp_check_invalid_utf8( $value );
	}
	$value = wp_strip_all_tags( $value );
	$value = str_replace( '#', '', $value );
	$value = preg_replace( '/[\r\n	]+/', '', $value );
	return trim( (string) $value );
}

/**
 * Up to three published posts with their current and projected URL.
 *
 * Only `post` uses permalink_structure for its URLs; pages, attachments and CPTs
 * with their own rewrite base keep theirs.
 *
 * @param string $structure Proposed structure.
 * @return array
 */
function bt_mcp_site_permalink_samples( $structure ) {
	$ids = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 3,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			'fields'         => 'ids',
		)
	);
	$home  = rtrim( (string) home_url(), '/' );
	$rows  = array();
	foreach ( (array) $ids as $id ) {
		$post = get_post( (int) $id );
		if ( ! $post ) {
			continue;
		}
		$cats    = function_exists( 'get_the_category' ) ? get_the_category( (int) $id ) : array();
		$cat     = 'uncategorized';
		if ( ! empty( $cats ) ) {
			usort( $cats, static function ( $a, $b ) {
				return $a->term_id <=> $b->term_id;
			} );
			$cat = (string) $cats[0]->slug;
		}
		$ts   = (int) strtotime( (string) $post->post_date );
		$path = strtr(
			$structure,
			array(
				'%year%'     => gmdate( 'Y', $ts ),
				'%monthnum%' => gmdate( 'm', $ts ),
				'%day%'      => gmdate( 'd', $ts ),
				'%hour%'     => gmdate( 'H', $ts ),
				'%minute%'   => gmdate( 'i', $ts ),
				'%second%'   => gmdate( 's', $ts ),
				'%postname%' => (string) $post->post_name,
				'%post_id%'  => (string) $post->ID,
				'%category%' => $cat,
				'%author%'   => (string) get_the_author_meta( 'user_nicename', (int) $post->post_author ),
				'%pagename%' => (string) $post->post_name,
			)
		);
		$rows[] = array(
			'post_id'      => (int) $post->ID,
			'current_url'  => (string) get_permalink( $post ),
			'proposed_url' => $home . $path,
		);
	}
	return $rows;
}

/**
 * wp_get_permalink_structure: the structure, the bases and whether the stored
 * rewrite rules look current.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_permalink_structure( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_permalink_structure' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_site_reject_unknown_args( $args, array(), 'wp_get_permalink_structure' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read the permalink structure.', array( 'status' => 403 ) );
	}

	$structure = (string) get_option( 'permalink_structure', '' );
	$tokens    = array();
	if ( preg_match_all( '/%[a-z_]+%/', $structure, $matches ) ) {
		$tokens = array_values( array_unique( $matches[0] ) );
	}
	$rules = get_option( 'rewrite_rules' );
	return array(
		'permalink_structure' => $structure,
		'plain'               => '' === $structure,
		'category_base'       => (string) get_option( 'category_base', '' ),
		'tag_base'            => (string) get_option( 'tag_base', '' ),
		'tokens'              => $tokens,
		'rewrite_rules_stored' => is_array( $rules ) && ! empty( $rules ),
		'sample_url'          => (string) home_url( '/' ),
		'note'                => 'Only the post post type uses this structure. Pages, attachments and every CPT with its own rewrite base keep their URLs.',
	);
}

/**
 * wp_update_permalink_structure: change the structure (and optionally the
 * category/tag bases), then flush rewrite rules softly and read it back.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_permalink_structure( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_permalink_structure' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	// Dangerous: check_call already pinned this to the single admin user.
	$unknown = bt_mcp_site_reject_unknown_args( $args, array( 'structure', 'category_base', 'tag_base', 'dry_run' ), 'wp_update_permalink_structure' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change permalinks.', array( 'status' => 403 ) );
	}
	if ( ! array_key_exists( 'structure', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'structure is required, e.g. "/%postname%/". Pass an empty string for plain (?p=123) permalinks.', array( 'status' => 400 ) );
	}

	$structure = bt_mcp_site_permalink_clean( $args['structure'] );
	if ( strlen( $structure ) > 200 ) {
		return new WP_Error( 'bt_mcp_bad_structure', 'structure is longer than 200 characters.', array( 'status' => 400 ) );
	}
	if ( '' !== $structure ) {
		if ( '/' !== substr( $structure, 0, 1 ) ) {
			return new WP_Error( 'bt_mcp_bad_structure', 'structure must start with "/" (e.g. "/%postname%/").', array( 'status' => 400 ) );
		}
		if ( false !== strpos( $structure, '//' ) ) {
			return new WP_Error( 'bt_mcp_bad_structure', 'structure must not contain an empty path segment ("//").', array( 'status' => 400 ) );
		}
		if ( 0 !== substr_count( $structure, '%' ) % 2 ) {
			return new WP_Error( 'bt_mcp_bad_structure', 'structure has an unpaired "%"; every token must be written as %name%.', array( 'status' => 400 ) );
		}
		if ( preg_match_all( '/%[^%]*%/', $structure, $matches ) ) {
			$allowed = bt_mcp_site_permalink_tokens();
			foreach ( $matches[0] as $token ) {
				if ( ! in_array( $token, $allowed, true ) ) {
					return new WP_Error(
						'bt_mcp_bad_structure',
						'"' . $token . '" is not a permalink token. Allowed: ' . implode( ', ', $allowed ) . '. A structure containing a mangled token would rewrite every post URL to a path that 404s.',
						array( 'status' => 400 )
					);
				}
			}
		}
		if ( false === strpos( $structure, '%' ) ) {
			return new WP_Error( 'bt_mcp_bad_structure', 'structure has no token: every post would share one URL. Include at least one of ' . implode( ', ', bt_mcp_site_permalink_tokens() ) . '.', array( 'status' => 400 ) );
		}
	}

	$bases = array();
	foreach ( array( 'category_base', 'tag_base' ) as $base_key ) {
		if ( ! array_key_exists( $base_key, $args ) ) {
			continue;
		}
		$base = is_scalar( $args[ $base_key ] ) ? trim( (string) $args[ $base_key ], "/ 	" ) : '';
		if ( '' !== $base ) {
			if ( false !== strpos( $base, '%' ) || false !== strpos( $base, '..' ) ) {
				return new WP_Error( 'bt_mcp_bad_structure', $base_key . ' must be a plain path segment: no "%" and no "..".', array( 'status' => 400 ) );
			}
			$base = sanitize_title( $base );
			if ( '' === $base ) {
				return new WP_Error( 'bt_mcp_bad_structure', $base_key . ' is not a usable slug.', array( 'status' => 400 ) );
			}
		}
		$bases[ $base_key ] = $base;
	}

	global $wp_rewrite;
	$previous = (string) get_option( 'permalink_structure', '' );
	$samples  = bt_mcp_site_permalink_samples( '' === $structure ? '/%postname%/' : $structure );
	$public   = function_exists( 'get_post_types' ) ? array_values( (array) get_post_types( array( 'public' => true ), 'names' ) ) : array();
	$unaffected = array_values( array_diff( $public, array( 'post', 'attachment' ) ) );

	if ( bt_mcp_site_flag( $args, 'dry_run', false ) ) {
		return array(
			'state'          => 'dry_run',
			'sent'           => false,
			'previous'       => $previous,
			'proposed'       => $structure,
			'plain'          => '' === $structure,
			'bases'          => $bases,
			'affected_post_types' => array( 'post' ),
			'post_types_with_own_rewrite_base' => $unaffected,
			'sample_urls'    => $samples,
			'flushes_rewrite' => true,
			'note'           => 'Nothing was written and no rewrite rules were flushed.',
		);
	}

	if ( ! is_object( $wp_rewrite ) ) {
		return new WP_Error( 'bt_mcp_rewrite_unavailable', 'The WordPress rewrite object is not available in this request, so the structure cannot be changed safely.', array( 'status' => 500 ) );
	}
	$previous_bases = array(
		'category_base' => get_option( 'category_base', '' ),
		'tag_base'      => get_option( 'tag_base', '' ),
	);
	$guard = BT_MCP_Change_Guard::begin_change(
		'wp_update_permalink_structure',
		array(),
		array( 'target' => 'permalinks', 'needs_second' => true, 'require_post_found' => true, 'option_names' => array( 'permalink_structure', 'category_base', 'tag_base' ), 'flush_rewrite' => true )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	$wp_rewrite->set_permalink_structure( $structure );
	foreach ( $bases as $base_key => $base ) {
		update_option( $base_key, $base );
		if ( 'category_base' === $base_key && isset( $wp_rewrite->category_base ) ) {
			$wp_rewrite->category_base = $base;
		}
		if ( 'tag_base' === $base_key && isset( $wp_rewrite->tag_base ) ) {
			$wp_rewrite->tag_base = $base;
		}
	}
	// Soft flush only: rewrite_rules is regenerated, .htaccess is never touched.
	flush_rewrite_rules( false );

	$stored = (string) get_option( 'permalink_structure', '' );
	if ( $stored !== $structure ) {
		update_option( 'permalink_structure', $previous );
		// Restore the in-memory structure too, or the flush regenerates rules from the bad one.
		$wp_rewrite->set_permalink_structure( $previous );
		foreach ( $bases as $base_key => $unused ) {
			update_option( $base_key, $previous_bases[ $base_key ] );
			if ( isset( $wp_rewrite->$base_key ) ) {
				$wp_rewrite->$base_key = $previous_bases[ $base_key ];
			}
		}
		flush_rewrite_rules( false );
		BT_MCP_Change_Guard::cancel_change( $guard );
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'WordPress stored "' . $stored . '" instead of "' . $structure . '"; the previous structure was restored and the rules re-flushed.',
			array( 'status' => 500, 'restored' => true )
		);
	}

	$rules  = get_option( 'rewrite_rules' );
	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge(
		array(
			'updated'         => $stored !== $previous,
			'previous'        => $previous,
			'current'         => $stored,
			'plain'           => '' === $stored,
			'bases'           => array(
				'category_base' => (string) get_option( 'category_base', '' ),
				'tag_base'      => (string) get_option( 'tag_base', '' ),
			),
			'flushed'         => true,
			'rewrite_rules_stored' => is_array( $rules ) && ! empty( $rules ),
			'sample_urls'     => bt_mcp_site_permalink_samples( $stored ),
			'verified'        => true,
		),
		$health
	);
}
