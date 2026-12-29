<?php
/**
 * BT-MCP Rank Math global settings (2 tools): wp_get_rankmath_globals and
 * wp_update_rankmath_globals.
 *
 * Scope is deliberately narrow: the site-wide values stored in Rank Math's
 * "Titles & Meta" option (rank-math-options-titles) that a person changes in
 * Rank Math > Titles & Meta — title separator, homepage tags, archive titles,
 * social profile URLs and the schema/knowledge-graph defaults. Per-post SEO
 * stays in wp_get_seo_meta / wp_update_seo_meta; sitemap, redirects, 404
 * monitoring and module toggles are out of scope.
 *
 * Guardrails:
 * - an explicit field allowlist (bt_mcp_rankmath_fields); anything else is
 *   refused by name, never silently dropped or written under a guessed key;
 * - per-field type, enum, length and URL validation before the first write;
 * - dry_run by default at the catalog layer (dry_run_default), so a call
 *   without dry_run:false reports the diff and writes nothing;
 * - the update tool is flagged dangerous + rule A5, so an apply needs the
 *   designated admin and waits for the owner's approval in Safe and Smart;
 * - one update_option() for the whole batch, read back field by field; a
 *   mismatch restores the previous option and returns bt_mcp_write_mismatch;
 * - secret-shaped field names and token-shaped values are masked on read.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option row that holds Titles & Meta. */
const BT_MCP_RANKMATH_TITLES_OPTION = 'rank-math-options-titles';

/**
 * Writable field allowlist.
 *
 * type: text (max length), textarea (max length), url, bool (stored on/off),
 * enum (values), int (min/max), robots (token list), profiles (list of
 * network/url pairs).
 *
 * @return array Field => spec.
 */
function bt_mcp_rankmath_fields() {
	return array(
		// Titles and separators.
		'title_separator'              => array( 'type' => 'enum', 'values' => array( '-', '–', '—', '|', '/', '·', '~', '»', '«', '›', '•', '*' ), 'label' => 'Title separator' ),
		'capitalize_titles'            => array( 'type' => 'bool', 'label' => 'Capitalize titles' ),
		'twitter_card_type'            => array( 'type' => 'enum', 'values' => array( 'summary', 'summary_large_image', 'app' ), 'label' => 'Twitter card type' ),
		// Homepage.
		'homepage_title'               => array( 'type' => 'text', 'max' => 200, 'label' => 'Homepage SEO title' ),
		'homepage_description'         => array( 'type' => 'textarea', 'max' => 320, 'label' => 'Homepage meta description' ),
		'homepage_facebook_title'      => array( 'type' => 'text', 'max' => 200, 'label' => 'Homepage Facebook title' ),
		'homepage_facebook_description' => array( 'type' => 'textarea', 'max' => 320, 'label' => 'Homepage Facebook description' ),
		'homepage_facebook_image'      => array( 'type' => 'url', 'label' => 'Homepage social image URL' ),
		// Archives.
		'author_archive_title'         => array( 'type' => 'text', 'max' => 200, 'label' => 'Author archive title' ),
		'author_robots'                => array( 'type' => 'robots', 'label' => 'Author archive robots' ),
		'date_archive_title'           => array( 'type' => 'text', 'max' => 200, 'label' => 'Date archive title' ),
		'date_archive_robots'          => array( 'type' => 'robots', 'label' => 'Date archive robots' ),
		'search_title'                 => array( 'type' => 'text', 'max' => 200, 'label' => 'Search results title' ),
		'404_title'                    => array( 'type' => 'text', 'max' => 200, 'label' => '404 title' ),
		'noindex_search'               => array( 'type' => 'bool', 'label' => 'Noindex search results' ),
		'noindex_archive_subpages'     => array( 'type' => 'bool', 'label' => 'Noindex archive subpages' ),
		'noindex_empty_taxonomies'     => array( 'type' => 'bool', 'label' => 'Noindex empty taxonomies' ),
		// Social profiles.
		'social_url_facebook'          => array( 'type' => 'url', 'label' => 'Facebook page URL' ),
		'twitter_author_names'         => array( 'type' => 'text', 'max' => 200, 'label' => 'X/Twitter author names' ),
		'social_additional_profiles'   => array( 'type' => 'profiles', 'label' => 'Additional social profiles' ),
		// Schema / knowledge graph defaults.
		'knowledgegraph_type'          => array( 'type' => 'enum', 'values' => array( 'person', 'company' ), 'label' => 'Knowledge graph type' ),
		'knowledgegraph_name'          => array( 'type' => 'text', 'max' => 200, 'label' => 'Knowledge graph name' ),
		'knowledgegraph_logo'          => array( 'type' => 'url', 'label' => 'Knowledge graph logo URL' ),
		'knowledgegraph_logo_id'       => array( 'type' => 'int', 'min' => 0, 'max' => 4294967295, 'label' => 'Knowledge graph logo attachment ID' ),
		'website_name'                 => array( 'type' => 'text', 'max' => 200, 'label' => 'Website name (schema)' ),
		'website_alternate_name'       => array( 'type' => 'text', 'max' => 200, 'label' => 'Website alternate name (schema)' ),
		'local_business_type'          => array( 'type' => 'text', 'max' => 100, 'label' => 'Local business type' ),
		'local_address_format'         => array( 'type' => 'text', 'max' => 200, 'label' => 'Local address format' ),
		// Schema defaults per post type. Rank Math reads these for the built-in
		// page/post types only; no CPT wildcard is exposed.
		'pt_page_default_rich_snippet' => array( 'type' => 'enum', 'values' => array( 'off', 'article', 'book', 'course', 'event', 'jobposting', 'music', 'product', 'recipe', 'restaurant', 'video', 'person', 'service', 'software' ), 'label' => 'Pages: default rich snippet type' ),
		'pt_post_default_rich_snippet' => array( 'type' => 'enum', 'values' => array( 'off', 'article', 'book', 'course', 'event', 'jobposting', 'music', 'product', 'recipe', 'restaurant', 'video', 'person', 'service', 'software' ), 'label' => 'Posts: default rich snippet type' ),
		'pt_page_default_article_type' => array( 'type' => 'enum', 'values' => array( 'Article', 'BlogPosting', 'NewsArticle' ), 'label' => 'Pages: article schema type' ),
		'pt_post_default_article_type' => array( 'type' => 'enum', 'values' => array( 'Article', 'BlogPosting', 'NewsArticle' ), 'label' => 'Posts: article schema type' ),
	);
}

/**
 * Read the stored Titles & Meta option, never trusting its shape.
 *
 * @return array
 */
function bt_mcp_rankmath_option() {
	$stored = get_option( BT_MCP_RANKMATH_TITLES_OPTION, array() );
	return is_array( $stored ) ? $stored : array();
}

/**
 * Mask a value that is shaped like a credential even inside an allowed field.
 *
 * The allowlist carries no credential fields, but Rank Math option rows are
 * user-editable through other tools, so a token pasted into a title field is
 * still masked instead of being echoed back.
 *
 * @param mixed $value Value.
 * @return string|mixed
 */
function bt_mcp_rankmath_mask_value( $value ) {
	if ( is_string( $value ) && preg_match( '/^[A-Za-z0-9_\-]{32,}$/', $value ) && preg_match( '/[0-9]/', $value ) ) {
		return '[REDACTED]';
	}
	return $value;
}

/**
 * Rank Math social networks: host => network key.
 *
 * Rank Math's `social_additional_profiles` field is a textarea of one URL per
 * line (class-field-types: textarea_small), not a list of {network,url}.
 *
 * @return array
 */
function bt_mcp_rankmath_social_hosts() {
	return array(
		'facebook.com'  => 'facebook',
		'twitter.com'   => 'twitter',
		'x.com'         => 'x',
		'instagram.com' => 'instagram',
		'youtube.com'   => 'youtube',
		'linkedin.com'  => 'linkedin',
		'pinterest.com' => 'pinterest',
		'tiktok.com'    => 'tiktok',
		'tumblr.com'    => 'tumblr',
		'vimeo.com'     => 'vimeo',
		'reddit.com'    => 'reddit',
		'myspace.com'   => 'myspace',
		'soundcloud.com' => 'soundcloud',
		'github.com'    => 'github',
		'threads.net'   => 'threads',
	);
}

/**
 * Map a URL host to a Rank Math network key.
 *
 * Exact host only: one leading "www." or "m." is stripped, never a partial
 * suffix, so lookalikes (xx.com, x.com.evil.test) never match.
 *
 * @param string $host Host.
 * @return string Network key, or '' when the host is not allowlisted.
 */
function bt_mcp_social_network_for_host( $host ) {
	$host = strtolower( trim( (string) $host ) );
	$host = preg_replace( '/^(?:www|m)\./', '', $host );
	$map  = bt_mcp_rankmath_social_hosts();
	return isset( $map[ $host ] ) ? $map[ $host ] : '';
}

/**
 * Parse a stored profiles value into a list.
 *
 * Accepts the canonical newline-separated string (Rank Math's shape), a
 * legacy list of {network,url} rows, or a single URL. Unparseable lines are
 * dropped rather than erroring, so a read never fails on odd stored bytes.
 *
 * @param mixed $value Stored value.
 * @return array List of {network, url}.
 */
function bt_mcp_rankmath_profiles_parse( $value ) {
	$rows = array();
	if ( is_array( $value ) ) {
		foreach ( $value as $row ) {
			if ( is_string( $row ) ) {
				$row = array( 'url' => $row );
			}
			if ( ! is_array( $row ) || empty( $row['url'] ) || ! is_string( $row['url'] ) ) {
				continue;
			}
			$rows[] = array(
				'network' => isset( $row['network'] ) ? strtolower( trim( (string) $row['network'] ) ) : '',
				'url'     => trim( $row['url'] ),
			);
		}
	} elseif ( is_string( $value ) ) {
		foreach ( preg_split( '/\r\n|\r|\n/', $value ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$rows[] = array( 'network' => '', 'url' => $line );
		}
	}

	$out = array();
	foreach ( $rows as $row ) {
		$network = $row['network'];
		if ( '' === $network ) {
			$network = bt_mcp_social_network_for_host( (string) wp_parse_url( $row['url'], PHP_URL_HOST ) );
		}
		$out[] = array( 'network' => $network, 'url' => $row['url'] );
	}
	return $out;
}

/**
 * Canonical stored text for a profiles value: one URL per line.
 *
 * A string is returned unchanged (byte-for-byte round-trip); a legacy array
 * is flattened to its URLs.
 *
 * @param mixed $value Stored value.
 * @return string
 */
function bt_mcp_rankmath_profiles_text( $value ) {
	if ( is_string( $value ) ) {
		return $value;
	}
	$urls = array();
	foreach ( bt_mcp_rankmath_profiles_parse( $value ) as $row ) {
		$urls[] = $row['url'];
	}
	return implode( "\n", $urls );
}

/**
 * Allowlisted values, flat.
 *
 * @return array Field => value (null when unset).
 */
function bt_mcp_rankmath_values() {
	$option = bt_mcp_rankmath_option();
	$out    = array();
	foreach ( array_keys( bt_mcp_rankmath_fields() ) as $field ) {
		$value = array_key_exists( $field, $option ) ? $option[ $field ] : null;
		if ( 'social_additional_profiles' === $field && null !== $value ) {
			$value = bt_mcp_rankmath_profiles_text( $value );
		}
		$out[ $field ] = bt_mcp_rankmath_mask_value( $value );
	}
	return $out;
}

/**
 * Normalize one stored/scalar value to on/off.
 *
 * @param mixed $raw Raw.
 * @return string
 */
function bt_mcp_rankmath_bool( $raw ) {
	if ( is_bool( $raw ) ) {
		return $raw ? 'on' : 'off';
	}
	$raw = strtolower( trim( (string) $raw ) );
	return in_array( $raw, array( '1', 'true', 'on', 'yes' ), true ) ? 'on' : 'off';
}

/**
 * Validate one field value without writing anything.
 *
 * @param string $field Field name.
 * @param mixed  $raw   Raw value.
 * @return mixed|WP_Error
 */
function bt_mcp_rankmath_validate( $field, $raw ) {
	$fields = bt_mcp_rankmath_fields();
	$spec   = $fields[ $field ];
	$type   = $spec['type'];

	if ( 'bool' === $type ) {
		if ( is_array( $raw ) || is_object( $raw ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a boolean (or on/off).', array( 'status' => 400 ) );
		}
		return bt_mcp_rankmath_bool( $raw );
	}

	if ( 'int' === $type ) {
		if ( is_bool( $raw ) || ! is_scalar( $raw ) || ! is_numeric( $raw ) || (string) (int) $raw !== (string) $raw ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a whole number.', array( 'status' => 400 ) );
		}
		$int = (int) $raw;
		if ( $int < $spec['min'] || $int > $spec['max'] ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' must be between ' . $spec['min'] . ' and ' . $spec['max'] . '.', array( 'status' => 400 ) );
		}
		return $int;
	}

	if ( 'enum' === $type ) {
		if ( ! is_scalar( $raw ) || ! in_array( (string) $raw, $spec['values'], true ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' must be one of: ' . implode( ', ', $spec['values'] ) . '.', array( 'status' => 400 ) );
		}
		return (string) $raw;
	}

	if ( 'url' === $type ) {
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' takes an absolute http(s) URL (empty to unset is not accepted here).', array( 'status' => 400 ) );
		}
		$url = esc_url_raw( trim( $raw ) );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return new WP_Error( 'bt_mcp_bad_value', $field . ' must be an absolute http(s) URL.', array( 'status' => 400 ) );
		}
		return $url;
	}

	if ( 'robots' === $type ) {
		$allowed = array( 'index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet', 'no snippet' );
		$tokens  = array();
		foreach ( (array) $raw as $token ) {
			if ( ! is_scalar( $token ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a list of robot tokens.', array( 'status' => 400 ) );
			}
			$token = strtolower( trim( (string) $token ) );
			if ( ! in_array( $token, $allowed, true ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $field . ' has an unknown robot token "' . $token . '". Allowed: ' . implode( ', ', $allowed ) . '.', array( 'status' => 400 ) );
			}
			$tokens[] = $token;
		}
		return array_values( array_unique( $tokens ) );
	}

	if ( 'profiles' === $type ) {
		// null is the undo shape for "this key was not stored": remove it
		// rather than writing an empty string, so a restore is exact.
		if ( null === $raw ) {
			return null;
		}
		// An empty textarea and an empty list are the same stored state: no
		// profiles. Without this, restoring a captured '' is refused.
		if ( ( is_string( $raw ) && '' === trim( $raw ) ) || array() === (array) $raw ) {
			return '';
		}
		$networks = array_values( bt_mcp_rankmath_social_hosts() );
		$urls     = array();
		$seen     = array();
		foreach ( (array) $raw as $row ) {
			if ( is_string( $row ) ) {
				$row = array( 'url' => $row );
			}
			if ( ! is_array( $row ) || empty( $row['url'] ) || ! is_string( $row['url'] ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $field . ' takes one URL per line (a list of URLs, or legacy {network, url} pairs).', array( 'status' => 400 ) );
			}
			$url = esc_url_raw( trim( $row['url'] ) );
			if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $field . ' contains a value that is not an absolute http(s) URL.', array( 'status' => 400 ) );
			}
			// An explicit network wins; otherwise derive it from the exact host.
			$explicit = isset( $row['network'] ) ? strtolower( trim( (string) $row['network'] ) ) : ( isset( $row['type'] ) ? strtolower( trim( (string) $row['type'] ) ) : '' );
			$host     = (string) wp_parse_url( $url, PHP_URL_HOST );
			$network  = '' !== $explicit ? $explicit : bt_mcp_social_network_for_host( $host );
			if ( '' === $network || ! in_array( $network, $networks, true ) ) {
				return new WP_Error( 'bt_mcp_bad_value', $field . ' has an unrecognized network for ' . ( '' !== $host ? $host : 'a value' ) . '. Allowed networks: ' . implode( ', ', $networks ) . '.', array( 'status' => 400 ) );
			}
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$urls[]       = $url;
		}
		// Rank Math stores this field as a textarea, one URL per line.
		return implode( "\n", $urls );
	}

	// text / textarea.
	if ( ! is_scalar( $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_value', $field . ' takes a string.', array( 'status' => 400 ) );
	}
	$text = trim( wp_strip_all_tags( (string) $raw ) );
	$max  = isset( $spec['max'] ) ? (int) $spec['max'] : 200;
	if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) > $max : strlen( $text ) > $max ) {
		return new WP_Error( 'bt_mcp_bad_value', $field . ' is longer than ' . $max . ' characters.', array( 'status' => 400 ) );
	}
	return $text;
}

/**
 * wp_get_rankmath_globals.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_rankmath_globals( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_rankmath_globals' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read site-wide SEO settings.', array( 'status' => 403 ) );
	}
	$unknown = bt_mcp_reject_unknown_args( $args, array( 'fields' ), 'wp_get_rankmath_globals' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$fields = bt_mcp_rankmath_fields();
	if ( isset( $args['fields'] ) ) {
		if ( ! is_array( $args['fields'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'fields must be a list of field names.', array( 'status' => 400 ) );
		}
		$refused = array();
		foreach ( $args['fields'] as $field ) {
			if ( ! is_string( $field ) || ! isset( $fields[ $field ] ) ) {
				$refused[] = is_scalar( $field ) ? (string) $field : '?';
			}
		}
		if ( $refused ) {
			return new WP_Error( 'bt_mcp_unknown_field', 'Not allowlisted: ' . implode( ', ', $refused ) . '. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
		}
	}

	$values    = bt_mcp_rankmath_values();
	$returned  = array();
	$redacted  = array();
	$wanted    = isset( $args['fields'] ) ? $args['fields'] : array_keys( $fields );
	foreach ( $wanted as $field ) {
		$value = $values[ $field ];
		if ( is_string( $value ) && '[REDACTED]' === $value ) {
			$redacted[] = $field;
		}
		$returned[ $field ] = $value;
	}

	$schema = array();
	foreach ( $fields as $field => $spec ) {
		$schema[ $field ] = array( 'type' => $spec['type'], 'label' => $spec['label'] );
		if ( isset( $spec['values'] ) ) {
			$schema[ $field ]['values'] = $spec['values'];
		}
		if ( isset( $spec['max'] ) ) {
			$schema[ $field ]['max_length'] = $spec['max'];
		}
	}

	return array(
		'plugin'   => 'rankmath',
		'option'   => BT_MCP_RANKMATH_TITLES_OPTION,
		'count'    => count( $returned ),
		'settings' => $returned,
		'profiles' => bt_mcp_rankmath_profiles_parse( isset( $returned['social_additional_profiles'] ) ? $returned['social_additional_profiles'] : null ),
		'fields'   => $schema,
		'not_allowlisted' => array( 'sitemap', 'redirects', '404_monitor', 'modules', 'analytics', 'per-post SEO (use wp_get_seo_meta)' ),
		'redacted' => array_values( array_unique( $redacted ) ),
		'note'     => 'Values are the stored settings, not the rendered tags. Only allowlisted Titles & Meta fields are returned.',
	);
}

/**
 * wp_update_rankmath_globals.
 *
 * Accepts values inside a `values` object or as top-level field arguments.
 * Every value is validated before the single write.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_rankmath_globals( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_rankmath_globals' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot change site-wide SEO settings.', array( 'status' => 403 ) );
	}

	$fields    = bt_mcp_rankmath_fields();
	$allowed   = array_merge( array_keys( $fields ), array( 'values', 'dry_run' ) );
	$unknown   = bt_mcp_reject_unknown_args( $args, $allowed, 'wp_update_rankmath_globals' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$input = array();
	if ( isset( $args['values'] ) ) {
		if ( ! is_array( $args['values'] ) ) {
			return new WP_Error( 'bt_mcp_bad_args', 'values must be an object of field => value.', array( 'status' => 400 ) );
		}
		$input = $args['values'];
	}
	foreach ( array_keys( $fields ) as $field ) {
		if ( ! array_key_exists( $field, $args ) ) {
			continue;
		}
		if ( array_key_exists( $field, $input ) ) {
			return new WP_Error( 'bt_mcp_conflicting_args', '"' . $field . '" was sent both at the top level and inside values. Send it once.', array( 'status' => 400 ) );
		}
		$input[ $field ] = $args[ $field ];
	}

	if ( ! $input ) {
		return new WP_Error( 'bt_mcp_nothing_to_update', 'No field supplied. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
	}

	$dry_run = ! array_key_exists( 'dry_run', $args ) || null === $args['dry_run'] || '' === $args['dry_run']
		? true
		: BT_MCP_Risk::truthy( $args['dry_run'] );

	$option     = bt_mcp_rankmath_option();
	$validated  = array();
	$changes    = array();
	$unchanged  = array();
	foreach ( $input as $field => $raw ) {
		$field = (string) $field;
		if ( ! isset( $fields[ $field ] ) ) {
			return new WP_Error( 'bt_mcp_unknown_field', '"' . $field . '" is not allowlisted. Writable fields: ' . implode( ', ', array_keys( $fields ) ) . '.', array( 'status' => 400 ) );
		}
		$clean = bt_mcp_rankmath_validate( $field, $raw );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$before = array_key_exists( $field, $option ) ? $option[ $field ] : null;
		// A null restore of an absent key is already the target state.
		if ( $before === $clean && ! ( null === $clean && array_key_exists( $field, $option ) ) ) {
			$unchanged[] = $field;
			continue;
		}
		$validated[ $field ] = $clean;
		$changes[ $field ]   = array( 'from' => bt_mcp_rankmath_mask_value( $before ), 'to' => $clean );
	}

	if ( ! $validated ) {
		return array(
			'plugin'    => 'rankmath',
			'option'    => BT_MCP_RANKMATH_TITLES_OPTION,
			'dry_run'   => $dry_run,
			'changed'   => false,
			'unchanged' => $unchanged,
			'changes'   => array(),
			'saved'     => bt_mcp_rankmath_values(),
			'note'      => 'Every supplied value already matched the stored value.',
		);
	}

	if ( $dry_run ) {
		return array(
			'plugin'      => 'rankmath',
			'option'      => BT_MCP_RANKMATH_TITLES_OPTION,
			'dry_run'     => true,
			'changed'     => false,
			'would_change' => array_keys( $validated ),
			'changes'     => $changes,
			'unchanged'   => $unchanged,
			'preview'     => bt_mcp_rankmath_values(),
			'note'        => 'Dry run: nothing was written. Send dry_run false (and carry the owner approval) to apply.',
		);
	}

	$next = $option;
	foreach ( $validated as $field => $clean ) {
		if ( null === $clean ) {
			unset( $next[ $field ] );
			continue;
		}
		$next[ $field ] = $clean;
	}
	update_option( BT_MCP_RANKMATH_TITLES_OPTION, $next );

	$stored    = bt_mcp_rankmath_option();
	$mismatch  = array();
	foreach ( $validated as $field => $clean ) {
		$after = array_key_exists( $field, $stored ) ? $stored[ $field ] : null;
		if ( $after !== $clean ) {
			$mismatch[ $field ] = array( 'expected' => $clean, 'stored' => $after );
		}
	}
	if ( $mismatch ) {
		update_option( BT_MCP_RANKMATH_TITLES_OPTION, $option );
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'Rank Math stored a different value for: ' . implode( ', ', array_keys( $mismatch ) ) . '. The previous option row was restored.',
			array( 'status' => 500, 'restored' => true, 'mismatch' => $mismatch )
		);
	}

	return array(
		'plugin'    => 'rankmath',
		'option'    => BT_MCP_RANKMATH_TITLES_OPTION,
		'dry_run'   => false,
		'changed'   => true,
		'changed_fields' => array_keys( $validated ),
		'changes'   => $changes,
		'unchanged' => $unchanged,
		'saved'     => bt_mcp_rankmath_values(),
		'verified'  => true,
	);
}
