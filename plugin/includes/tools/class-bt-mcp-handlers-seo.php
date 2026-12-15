<?php
/**
 * BT-MCP SEO handlers: wp_get_seo_meta + the shared provider table and helpers.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * royal-mcp/includes/MCP/Support/Seo_Plugin.php — provider detection (plugin
 * list first; a constant alone can linger from a plugin deactivated earlier in
 * the request), per-provider field_maps(), the noindex key per provider, and
 * the "only the active plugin's mapped keys are written" boundary.
 * royal-mcp/includes/MCP/Server.php — the wp_get_seo_meta / wp_update_seo_meta
 * cases: flat field arguments, the slug as a WordPress-native field that works
 * without an SEO plugin, per-field before/requested/saved/verified read-back,
 * unsupported_fields as a capability signal rather than a silent drop, and the
 * post-meta cache flush before re-reading.
 * easy-mcp-ai/includes/tools/seo/rank-math/class-rankmath-get-post-seo.php —
 * the Rank Math field set read back from postmeta.
 * easy-mcp-ai/includes/tools/seo/rank-math/class-rankmath-update-post-seo.php —
 * Rank Math depth: canonical_url, robots as a validated token array,
 * breadcrumb_title, pillar_content, primary_term + taxonomy, and the robots
 * token allowlist.
 * easy-mcp-ai/includes/meta/providers/class-rank-math-meta-provider.php —
 * the per-key sanitize table (text / url / string_list / flag:on /
 * int_string), which is what the `type` column below encodes.
 * easy-mcp-ai/includes/tools/seo/yoast/class-yoast-update-post-seo.php — Yoast
 * noindex tri-state, nofollow, advanced_robots as a csv of allowed tokens,
 * schema page/article types, and the cornerstone flag.
 *
 * Rewritten, not copied: one field table drives read, write, validation and the
 * supported-fields list instead of Royal's five hand-written adapter branches;
 * detection asks is_plugin_active() before trusting a constant and prefers Rank
 * Math (Brad's stack) over Royal's SEObolt-first order; a request is validated
 * in full before the first write, so a bad value cannot leave a half-written
 * post; every field is read back and `verified` is the real comparison instead
 * of a claim; values are sanitized without wp_unslash() and wp_slash()ed
 * exactly once before update_post_meta(), so backslashes and template markup
 * round-trip; per-field byte caps replace none; each key is gated with
 * edit_post_meta for the key actually being written instead of the draft's
 * hard-coded 'rank_math_title'; revisions are refused (their meta is a copy and
 * the write would be invisible); `meta` as a nested array is refused by name
 * instead of being reinterpreted; the filter and action carry the bt_mcp prefix
 * (WP.org rule, PORT-PLAN section 9 P-1).
 *
 * Danger: writes SEO meta on the detected provider's keys only, never an
 * arbitrary key. noindex changes what search engines may index (reversible).
 * `slug` changes the public URL through wp_update_post(), which fires save_post
 * and can leave inbound links broken; WordPress may append a uniqueness suffix,
 * reported as fields.slug.saved plus modified_by_wp. Rank Math / Yoast sitemap
 * and index caches are not flushed here (see B3-AUDIT, "staging must prove").
 * The write path is in class-bt-mcp-handlers-seo-write.php, which require_once's
 * this file for the provider table and helpers.
 *
 * Every handler runs gate 1 (BT_MCP_Capabilities::check_call()) plus
 * object-level current_user_can() checks. No OAuth, no tiering.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BT_MCP_SEO_MAX_TEXT_BYTES' ) ) {
	define( 'BT_MCP_SEO_MAX_TEXT_BYTES', 5000 );
}
if ( ! defined( 'BT_MCP_SEO_MAX_URL_BYTES' ) ) {
	define( 'BT_MCP_SEO_MAX_URL_BYTES', 2048 );
}
if ( ! defined( 'BT_MCP_SEO_MAX_FIELDS' ) ) {
	define( 'BT_MCP_SEO_MAX_FIELDS', 24 );
}

/**
 * Supported SEO providers and their display names, in detection order.
 *
 * @return array Provider slug => display name.
 */
function bt_mcp_seo_providers() {
	return array(
		'rankmath' => 'Rank Math',
		'yoast'    => 'Yoast SEO',
		'aioseo'   => 'All in One SEO',
		'seopress' => 'SEOPress',
		'seobolt'  => 'SEObolt',
	);
}

/**
 * Is one SEO plugin active?
 *
 * The plugin list is authoritative. A constant or class alone counts only when
 * the plugin is not installed under its usual folder (must-use or renamed
 * install), because a constant can linger from a plugin deactivated earlier in
 * the same request. Same rule as Royal's Seo_Plugin::plugin_active().
 *
 * @param string $provider Provider slug.
 * @param bool   $loaded   Whether the provider's constant/class/function is present.
 * @return bool
 */
function bt_mcp_seo_plugin_active( $provider, $loaded ) {
	if ( ! function_exists( 'is_plugin_active' ) && defined( 'ABSPATH' ) ) {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! function_exists( 'is_plugin_active' ) ) {
		return (bool) $loaded;
	}
	$files = array(
		'rankmath' => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
		'yoast'    => array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' ),
		'aioseo'   => array( 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
		'seopress' => array( 'wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php' ),
		'seobolt'  => array( 'seobolt/seobolt.php', 'seobolt-pro/seobolt-pro.php' ),
	);
	$installed = false;
	foreach ( (array) ( $files[ $provider ] ?? array() ) as $plugin_file ) {
		if ( is_plugin_active( $plugin_file ) ) {
			return true;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . $plugin_file ) ) {
			$installed = true;
		}
	}
	return $installed ? false : (bool) $loaded;
}

/**
 * Detect the active SEO provider.
 *
 * Rank Math is checked first: it is the stack this build is proven on, and the
 * order only matters on a site running two SEO plugins, which is already a
 * misconfiguration. Filterable with `bt_mcp_seo_provider`.
 *
 * @return string 'rankmath' | 'yoast' | 'aioseo' | 'seopress' | 'seobolt' | 'none'.
 */
function bt_mcp_seo_detect() {
	static $detected = null;
	if ( null !== $detected ) {
		return $detected;
	}
	$loaded = array(
		'rankmath' => defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' ) || function_exists( 'rank_math' ),
		'yoast'    => defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' ),
		'aioseo'   => defined( 'AIOSEO_VERSION' ) || defined( 'AIOSEO_FILE' ) || function_exists( 'aioseo' ),
		'seopress' => defined( 'SEOPRESS_VERSION' ) || function_exists( 'seopress_get_service' ),
		'seobolt'  => defined( 'SEOBOLT_VERSION' ),
	);
	$detected = 'none';
	foreach ( $loaded as $provider => $is_loaded ) {
		if ( bt_mcp_seo_plugin_active( $provider, $is_loaded ) ) {
			$detected = $provider;
			break;
		}
	}
	$filtered  = apply_filters( 'bt_mcp_seo_provider', $detected );
	$providers = bt_mcp_seo_providers();
	if ( is_string( $filtered ) && ( 'none' === $filtered || isset( $providers[ $filtered ] ) ) ) {
		$detected = $filtered;
	}
	return $detected;
}

/**
 * The field table for one provider.
 *
 * Field => array(
 *   meta   => post meta key ('{taxonomy}' is substituted for primary_term),
 *   type   => text | url | tokens | csv | flag | term | noindex,
 *   tokens => allowed token list for tokens/csv fields,
 *   on/off => stored strings for flag fields.
 * )
 *
 * Keys and types come from Royal's Seo_Plugin::field_maps() and Easy's
 * Rank Math writer and meta provider. AIOSEO and SEObolt store no Open Graph
 * data in post meta, so og_* fields fall through to unsupported_fields instead
 * of being written where nothing reads them.
 *
 * @param string $provider Provider slug.
 * @return array
 */
function bt_mcp_seo_fields( $provider ) {
	static $cache = array();
	$provider = (string) $provider;
	if ( isset( $cache[ $provider ] ) ) {
		return $cache[ $provider ];
	}
	$robots = array( 'index', 'noindex', 'nofollow', 'noarchive', 'noimageindex', 'nosnippet' );
	$maps   = array(
		'rankmath' => array(
			'title'               => array( 'meta' => 'rank_math_title', 'type' => 'text' ),
			'description'         => array( 'meta' => 'rank_math_description', 'type' => 'text' ),
			'focus_keyword'       => array( 'meta' => 'rank_math_focus_keyword', 'type' => 'text' ),
			'og_title'            => array( 'meta' => 'rank_math_facebook_title', 'type' => 'text' ),
			'og_description'      => array( 'meta' => 'rank_math_facebook_description', 'type' => 'text' ),
			'og_image'            => array( 'meta' => 'rank_math_facebook_image', 'type' => 'url' ),
			'twitter_title'       => array( 'meta' => 'rank_math_twitter_title', 'type' => 'text' ),
			'twitter_description' => array( 'meta' => 'rank_math_twitter_description', 'type' => 'text' ),
			'twitter_image'       => array( 'meta' => 'rank_math_twitter_image', 'type' => 'url' ),
			'canonical_url'       => array( 'meta' => 'rank_math_canonical_url', 'type' => 'url' ),
			'robots'              => array( 'meta' => 'rank_math_robots', 'type' => 'tokens', 'tokens' => $robots ),
			'breadcrumb_title'    => array( 'meta' => 'rank_math_breadcrumb_title', 'type' => 'text' ),
			'pillar_content'      => array( 'meta' => 'rank_math_pillar_content', 'type' => 'flag', 'on' => 'on', 'off' => '' ),
			'primary_term'        => array( 'meta' => 'rank_math_primary_{taxonomy}', 'type' => 'term' ),
			'noindex'             => array( 'meta' => '', 'type' => 'noindex' ),
		),
		'yoast'    => array(
			'title'               => array( 'meta' => '_yoast_wpseo_title', 'type' => 'text' ),
			'description'         => array( 'meta' => '_yoast_wpseo_metadesc', 'type' => 'text' ),
			'focus_keyword'       => array( 'meta' => '_yoast_wpseo_focuskw', 'type' => 'text' ),
			'og_title'            => array( 'meta' => '_yoast_wpseo_opengraph-title', 'type' => 'text' ),
			'og_description'      => array( 'meta' => '_yoast_wpseo_opengraph-description', 'type' => 'text' ),
			'og_image'            => array( 'meta' => '_yoast_wpseo_opengraph-image', 'type' => 'url' ),
			'twitter_title'       => array( 'meta' => '_yoast_wpseo_twitter-title', 'type' => 'text' ),
			'twitter_description' => array( 'meta' => '_yoast_wpseo_twitter-description', 'type' => 'text' ),
			'twitter_image'       => array( 'meta' => '_yoast_wpseo_twitter-image', 'type' => 'url' ),
			'canonical_url'       => array( 'meta' => '_yoast_wpseo_canonical', 'type' => 'url' ),
			'nofollow'            => array( 'meta' => '_yoast_wpseo_meta-robots-nofollow', 'type' => 'flag', 'on' => '1', 'off' => '0' ),
			'advanced_robots'     => array( 'meta' => '_yoast_wpseo_meta-robots-adv', 'type' => 'csv', 'tokens' => array( 'noimageindex', 'noarchive', 'nosnippet' ) ),
			'breadcrumb_title'    => array( 'meta' => '_yoast_wpseo_bctitle', 'type' => 'text' ),
			'is_cornerstone'      => array( 'meta' => '_yoast_wpseo_is_cornerstone', 'type' => 'flag', 'on' => '1', 'off' => '' ),
			'schema_page_type'    => array( 'meta' => '_yoast_wpseo_schema_page_type', 'type' => 'text' ),
			'schema_article_type' => array( 'meta' => '_yoast_wpseo_schema_article_type', 'type' => 'text' ),
			'primary_term'        => array( 'meta' => '_yoast_wpseo_primary_{taxonomy}', 'type' => 'term' ),
			'noindex'             => array( 'meta' => '', 'type' => 'noindex' ),
		),
		'aioseo'   => array(
			'title'         => array( 'meta' => '_aioseo_title', 'type' => 'text' ),
			'description'   => array( 'meta' => '_aioseo_description', 'type' => 'text' ),
			'focus_keyword' => array( 'meta' => '_aioseo_focus_keyphrase', 'type' => 'text' ),
			'noindex'       => array( 'meta' => '', 'type' => 'noindex' ),
		),
		'seopress' => array(
			'title'               => array( 'meta' => '_seopress_titles_title', 'type' => 'text' ),
			'description'         => array( 'meta' => '_seopress_titles_desc', 'type' => 'text' ),
			'focus_keyword'       => array( 'meta' => '_seopress_analysis_target_kw', 'type' => 'text' ),
			'og_title'            => array( 'meta' => '_seopress_social_fb_title', 'type' => 'text' ),
			'og_description'      => array( 'meta' => '_seopress_social_fb_desc', 'type' => 'text' ),
			'twitter_title'       => array( 'meta' => '_seopress_social_twitter_title', 'type' => 'text' ),
			'twitter_description' => array( 'meta' => '_seopress_social_twitter_desc', 'type' => 'text' ),
			'twitter_image'       => array( 'meta' => '_seopress_social_twitter_img', 'type' => 'url' ),
			'noindex'             => array( 'meta' => '', 'type' => 'noindex' ),
		),
		'seobolt'  => array(
			'title'               => array( 'meta' => '_seobolt_meta_title', 'type' => 'text' ),
			'description'         => array( 'meta' => '_seobolt_meta_description', 'type' => 'text' ),
			'focus_keyword'       => array( 'meta' => '_seobolt_focus_keyword', 'type' => 'text' ),
			'twitter_title'       => array( 'meta' => '_seobolt_twitter_title', 'type' => 'text' ),
			'twitter_description' => array( 'meta' => '_seobolt_twitter_description', 'type' => 'text' ),
			'twitter_image'       => array( 'meta' => '_seobolt_twitter_image', 'type' => 'url' ),
			'noindex'             => array( 'meta' => '', 'type' => 'noindex' ),
		),
	);
	$cache[ $provider ] = isset( $maps[ $provider ] ) ? $maps[ $provider ] : array();
	return $cache[ $provider ];
}

/**
 * Every field name any provider understands, deduplicated.
 *
 * wp_update_seo_meta accepts the whole vocabulary and reports the fields the
 * active provider cannot store as `unsupported_fields` (Royal's contract).
 * Without this union, a Yoast-only field sent to Rank Math would be refused as
 * an unknown argument instead of being named as unsupported.
 *
 * @return string[]
 */
function bt_mcp_seo_all_fields() {
	static $all = null;
	if ( null !== $all ) {
		return $all;
	}
	$all = array();
	foreach ( array_keys( bt_mcp_seo_providers() ) as $provider ) {
		foreach ( array_keys( bt_mcp_seo_fields( $provider ) ) as $field ) {
			if ( ! in_array( $field, $all, true ) ) {
				$all[] = $field;
			}
		}
	}
	return $all;
}

/**
 * Field names wp_update_seo_meta accepts for one provider, plus the native slug.
 *
 * @param string $provider Provider slug.
 * @return string[]
 */
function bt_mcp_seo_supported_fields( $provider ) {
	return array_merge( array_keys( bt_mcp_seo_fields( $provider ) ), array( 'slug' ) );
}

/**
 * Resolve the post meta key for a field, substituting the taxonomy.
 *
 * @param array  $spec     Field spec.
 * @param string $taxonomy Taxonomy slug (primary_term only).
 * @return string Key, or '' when a taxonomy is required and missing.
 */
function bt_mcp_seo_meta_key( $spec, $taxonomy = '' ) {
	$key = (string) ( $spec['meta'] ?? '' );
	if ( false === strpos( $key, '{taxonomy}' ) ) {
		return $key;
	}
	$taxonomy = sanitize_key( (string) $taxonomy );
	if ( '' === $taxonomy ) {
		return '';
	}
	return str_replace( '{taxonomy}', $taxonomy, $key );
}

/**
 * Resolve the target post from `post_id` or `id`.
 *
 * Revisions are refused: their meta is a copy of the parent's and a write there
 * would never reach the public page.
 *
 * @param array $args Handler arguments.
 * @return WP_Post|WP_Error
 */
function bt_mcp_seo_post( $args ) {
	$post_id = 0;
	foreach ( array( 'post_id', 'id', 'post', 'page_id', 'object_id' ) as $key ) {
		if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
			$post_id = absint( $args[ $key ] );
			break;
		}
	}
	if ( 0 === $post_id ) {
		return new WP_Error( 'bt_mcp_missing_id', 'post_id is required (aliases: id, post, page_id, object_id).', array( 'status' => 400 ) );
	}
	$post = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bt_mcp_not_found', 'Post not found.', array( 'status' => 404 ) );
	}
	if ( 'revision' === $post->post_type || wp_is_post_revision( $post->ID ) ) {
		return new WP_Error( 'bt_mcp_revision_target', 'SEO meta belongs to the parent post; pass the parent post ID, not a revision.', array( 'status' => 400 ) );
	}
	return $post;
}

/**
 * Argument names outside the tool contract, so they can be refused by name
 * instead of being ignored (PORT-PLAN section 3, B2 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_seo_unknown_args( $args, $allowed ) {
	return bt_mcp_unknown_args( $args, $allowed );
}

/**
 * Fields BT-MCP routes through AIOSEO's own model instead of postmeta.
 *
 * @return string[]
 */
function bt_mcp_seo_aioseo_fields() {
	return array( 'title', 'description', 'focus_keyword', 'noindex' );
}

/**
 * Whether AIOSEO's post model API is loaded.
 *
 * AIOSEO keeps its authoritative SEO data in the {prefix}aioseo_posts table;
 * the _aioseo_* postmeta rows are an import/multilingual mirror, and core
 * blocks writes to them as unregistered protected meta. When the model class
 * is present, reads and writes go through \AIOSEO\Plugin\Common\Models\Post
 * (the same path AIOSEO's own PostsTerms::updatePosts REST endpoint uses).
 *
 * @return bool
 */
function bt_mcp_seo_aioseo_api() {
	$class = '\\AIOSEO\\Plugin\\Common\\Models\\Post';
	return function_exists( 'aioseo' )
		&& class_exists( $class )
		&& method_exists( $class, 'savePost' )
		&& method_exists( $class, 'getPost' );
}

/**
 * Read one property off an AIOSEO model, tolerating magic accessors.
 *
 * @param object $model AIOSEO model.
 * @param string $prop  Property (column) name.
 * @return mixed|null
 */
function bt_mcp_seo_aioseo_prop( $model, $prop ) {
	if ( ! is_object( $model ) ) {
		return null;
	}
	if ( isset( $model->$prop ) ) {
		return $model->$prop;
	}
	if ( method_exists( $model, '__get' ) ) {
		return $model->__get( $prop );
	}
	return null;
}

/**
 * Read one field from AIOSEO's model (the authoritative copy).
 *
 * Shapes match bt_mcp_seo_read_field(): string for text, bool for noindex.
 * noindex is the effective value: AIOSEO ignores robots_noindex while the
 * post's robots_default ("use default settings") toggle is on.
 *
 * @param int    $post_id Post ID.
 * @param string $field   title | description | focus_keyword | noindex.
 * @return string|bool
 */
function bt_mcp_seo_aioseo_read( $post_id, $field ) {
	$class = '\\AIOSEO\\Plugin\\Common\\Models\\Post';
	$model = $class::getPost( (int) $post_id );
	if ( 'noindex' === $field ) {
		if ( ! is_object( $model ) ) {
			return false;
		}
		$default = bt_mcp_seo_aioseo_prop( $model, 'robots_default' );
		$default = null === $default ? true : (bool) $default;
		return ! $default && (bool) bt_mcp_seo_aioseo_prop( $model, 'robots_noindex' );
	}
	if ( ! is_object( $model ) ) {
		return '';
	}
	if ( 'focus_keyword' === $field ) {
		$keyword = bt_mcp_seo_aioseo_prop( $model, 'focus_keyword' );
		if ( is_string( $keyword ) && '' !== trim( $keyword ) ) {
			return $keyword;
		}
		// AIOSEO < 5.0 has no focus_keyword column; the legacy keyphrases JSON holds it.
		$phrases = bt_mcp_seo_aioseo_prop( $model, 'keyphrases' );
		$phrases = is_string( $phrases ) ? json_decode( $phrases, true ) : json_decode( (string) wp_json_encode( $phrases ), true );
		$focus   = is_array( $phrases ) && isset( $phrases['focus']['keyphrase'] ) && is_scalar( $phrases['focus']['keyphrase'] ) ? (string) $phrases['focus']['keyphrase'] : '';
		return $focus;
	}
	$value = bt_mcp_seo_aioseo_prop( $model, $field );
	return is_scalar( $value ) ? (string) $value : '';
}

/**
 * Whether the detected provider marks the post noindex.
 *
 * @param int    $post_id  Post ID.
 * @param string $provider Provider slug.
 * @return bool
 */
function bt_mcp_seo_is_noindex( $post_id, $provider ) {
	if ( 'rankmath' === $provider ) {
		return in_array( 'noindex', (array) get_post_meta( $post_id, 'rank_math_robots', true ), true );
	}
	if ( 'yoast' === $provider ) {
		return '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
	}
	if ( 'aioseo' === $provider ) {
		if ( bt_mcp_seo_aioseo_api() ) {
			return bt_mcp_seo_aioseo_read( $post_id, 'noindex' );
		}
		return (bool) get_post_meta( $post_id, '_aioseo_noindex', true );
	}
	if ( 'seopress' === $provider ) {
		return 'yes' === (string) get_post_meta( $post_id, '_seopress_robots_index', true );
	}
	if ( 'seobolt' === $provider ) {
		return (bool) get_post_meta( $post_id, '_seobolt_robots_noindex', true );
	}
	return false;
}

/**
 * Read one normalized field value.
 *
 * Normalized means: string for text/url/flag/csv, token array for tokens, int
 * for term, bool for noindex — the same shapes the write path produces, so the
 * before/after comparison is apples to apples.
 *
 * @param int    $post_id  Post ID.
 * @param string $provider Provider slug.
 * @param string $field    Field name.
 * @param array  $spec     Field spec.
 * @param string $taxonomy Taxonomy slug (primary_term only).
 * @return mixed
 */
function bt_mcp_seo_read_field( $post_id, $provider, $field, $spec, $taxonomy = '' ) {
	$type = (string) ( $spec['type'] ?? 'text' );
	if ( 'noindex' === $type ) {
		return bt_mcp_seo_is_noindex( $post_id, $provider );
	}
	if ( 'aioseo' === $provider && in_array( $field, bt_mcp_seo_aioseo_fields(), true ) && bt_mcp_seo_aioseo_api() ) {
		return bt_mcp_seo_aioseo_read( $post_id, $field );
	}
	$meta_key = bt_mcp_seo_meta_key( $spec, $taxonomy );
	if ( '' === $meta_key ) {
		return null;
	}
	$raw = get_post_meta( $post_id, $meta_key, true );
	if ( 'tokens' === $type ) {
		$tokens = array();
		foreach ( (array) $raw as $token ) {
			if ( is_scalar( $token ) && '' !== (string) $token ) {
				$tokens[] = (string) $token;
			}
		}
		return $tokens;
	}
	if ( 'term' === $type ) {
		return is_numeric( $raw ) && absint( $raw ) > 0 ? absint( $raw ) : null;
	}
	return is_scalar( $raw ) ? (string) $raw : '';
}

/**
 * Get the SEO fields of a post.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_seo_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_seo_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$unknown = bt_mcp_seo_unknown_args( $args, array( 'post_id', 'id', 'post', 'page_id', 'object_id', 'taxonomy' ) );
	if ( $unknown ) {
		return new WP_Error( 'bt_mcp_unsupported_arg', 'Unsupported argument(s): ' . implode( ', ', $unknown ) . '. wp_get_seo_meta accepts post_id (aliases: id, post, page_id, object_id) and, for primary_term, taxonomy.', array( 'status' => 400 ) );
	}

	$post = bt_mcp_seo_post( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'read_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot read SEO meta on this post.', array( 'status' => 403 ) );
	}

	$provider  = bt_mcp_seo_detect();
	$providers = bt_mcp_seo_providers();
	$taxonomy  = isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) ? sanitize_key( (string) $args['taxonomy'] ) : '';

	$out = array(
		'post_id'       => $post_id,
		'post_type'     => $post->post_type,
		'plugin'        => $provider,
		'provider_name' => 'none' === $provider ? 'none' : $providers[ $provider ],
		'slug'          => (string) $post->post_name,
		'raw_templates' => false,
	);

	foreach ( bt_mcp_seo_fields( $provider ) as $field => $spec ) {
		if ( 'term' === ( $spec['type'] ?? 'text' ) && '' === $taxonomy ) {
			continue;
		}
		$out[ $field ] = bt_mcp_seo_read_field( $post_id, $provider, $field, $spec, $taxonomy );
	}

	$out['supported_fields'] = bt_mcp_seo_supported_fields( $provider );

	if ( 'none' === $provider ) {
		$out['note'] = 'No supported SEO plugin (Rank Math, Yoast, AIOSEO, SEOPress, SEObolt) is active. The slug is a WordPress-native field and is returned anyway.';
	}
	if ( 'aioseo' === $provider ) {
		$out['note'] = bt_mcp_seo_aioseo_api()
			? 'Read from AIOSEO\'s own aioseo_posts table (its authoritative copy). noindex is effective: false while the post uses AIOSEO\'s default robots settings.'
			: 'AIOSEO\'s model API is not loaded; the postmeta rows read here are its import bridge, not the authoritative copy.';
	}

	foreach ( array( 'title', 'description' ) as $template_field ) {
		$value = isset( $out[ $template_field ] ) ? (string) $out[ $template_field ] : '';
		if ( '' !== $value && ( false !== strpos( $value, '%%' ) || preg_match( '/\{\{[^}]*\}\}/', $value ) ) ) {
			$out['raw_templates'] = true;
		}
	}
	if ( $out['raw_templates'] ) {
		$out['templates_note'] = 'Title/description are stored templates (for example "%%title%% %%sep%% %%sitename%%"), not the rendered tags. Do not measure length or keyword presence from them.';
	}

	return $out;
}
