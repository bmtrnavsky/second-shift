<?php
/**
 * BT-MCP SEO write handlers (1 tool): wp_update_seo_meta.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * royal-mcp/includes/MCP/Server.php — the wp_update_seo_meta case: flat field
 * arguments, the slug as a WordPress-native field, per-field
 * before/requested/saved/verified read-back, unsupported_fields as a capability
 * signal, and the post-meta cache flush before re-reading.
 * royal-mcp/includes/MCP/Support/Seo_Plugin.php — field_maps() and the noindex
 * key per provider, i.e. which keys a provider's adapter owns.
 * easy-mcp-ai/includes/tools/seo/rank-math/class-rankmath-update-post-seo.php —
 * Rank Math depth: canonical_url, robots token allowlist, breadcrumb_title,
 * pillar_content, primary_term + taxonomy.
 * easy-mcp-ai/includes/meta/providers/class-rank-math-meta-provider.php — the
 * per-key sanitize table (text / url / string_list / flag:on / int_string)
 * encoded as the `type` column in the field table.
 * easy-mcp-ai/includes/tools/seo/yoast/class-yoast-update-post-seo.php — Yoast
 * noindex tri-state, nofollow, advanced_robots csv, schema types, cornerstone.
 *
 * Rewritten, not copied: every value is validated before the first write, so a
 * bad field cannot leave a half-written post; the robots array is written as a
 * token array instead of being stringified; noindex preserves unrelated
 * directives on Rank Math; each key is gated with edit_post_meta for the key
 * actually written, except Rank Math, whose keys core refuses to every role
 * (see bt_mcp_seo_rankmath_write()); read-back decides `verified`; the slug is
 * a native field that also works with no SEO plugin active.
 *
 * Danger: noindex changes what search engines may index (reversible). `slug`
 * rewrites the public URL through wp_update_post(), fires save_post and can
 * break inbound links; WordPress may append a uniqueness suffix, reported as
 * fields.slug.saved plus modified_by_wp. SEO plugin sitemap/index caches are
 * not flushed here (see B3-AUDIT, "staging must prove").
 *
 * Shared helpers and the provider field table live in
 * class-bt-mcp-handlers-seo.php, which this file require_once's.
 *
 * AIOSEO: when \AIOSEO\Plugin\Common\Models\Post is loaded, title,
 * description, focus_keyword and noindex are written through
 * Post::savePost() (AIOSEO's own save path, gated like its updatePosts REST
 * endpoint on aioseo_page_general_settings + edit_post) and read back from
 * the aioseo_posts table. Without the model API, the postmeta path and its
 * protected-meta refusal remain the fallback. See AIOSEO-WRITE.md.
 *
 * Rank Math: every rank_math_* key is marked protected through
 * is_protected_meta() (hide_rank_math_meta), so core's edit_post_meta check
 * always denies. Rank Math field writes are gated on edit_post +
 * rank_math_onpage_general instead, matching Rank Math's own save path.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-seo.php';

/**
 * Validate and normalize one field value before anything is written.
 *
 * @param string $field Field name.
 * @param array  $spec  Field spec.
 * @param mixed  $value Raw caller value.
 * @return mixed|WP_Error
 */
function bt_mcp_seo_normalize( $field, $spec, $value ) {
	$type = (string) ( $spec['type'] ?? 'text' );

	if ( 'noindex' === $type ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}
		if ( is_string( $value ) ) {
			$token = strtolower( trim( $value ) );
			if ( in_array( $token, array( '1', 'true', 'yes', 'noindex' ), true ) ) {
				return true;
			}
			if ( in_array( $token, array( '0', 'false', 'no', 'index' ), true ) ) {
				return false;
			}
			if ( '2' === $token ) {
				return new WP_Error( 'bt_mcp_unsupported_value', 'noindex "2" is Yoast\'s "force index" tri-state. wp_update_seo_meta uses boolean noindex: pass false to hand indexing back to the plugin default.', array( 'status' => 400 ) );
			}
		}
		return new WP_Error( 'bt_mcp_invalid_value', 'noindex must be a boolean (true = noindex, false = plugin default).', array( 'status' => 400 ) );
	}

	if ( 'text' === $type || 'url' === $type ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			return new WP_Error( 'bt_mcp_invalid_value', $field . ' must be a string.', array( 'status' => 400 ) );
		}
		$text = (string) $value;
		$max  = 'url' === $type ? BT_MCP_SEO_MAX_URL_BYTES : BT_MCP_SEO_MAX_TEXT_BYTES;
		if ( strlen( $text ) > $max ) {
			return new WP_Error( 'bt_mcp_value_too_large', sprintf( '%1$s is longer than %2$d bytes.', $field, $max ), array( 'status' => 413 ) );
		}
		if ( 'url' === $type ) {
			$url = esc_url_raw( $text );
			if ( '' !== $text && '' === $url ) {
				return new WP_Error( 'bt_mcp_invalid_url', $field . ' is not a usable URL. Pass an absolute http(s) URL, or an empty string to clear it.', array( 'status' => 400 ) );
			}
			$scheme = '' === $url ? '' : strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			if ( '' !== $url && ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
				return new WP_Error( 'bt_mcp_invalid_url', $field . ' must use http or https.', array( 'status' => 400 ) );
			}
			return $url;
		}
		return sanitize_text_field( $text );
	}

	if ( 'tokens' === $type || 'csv' === $type ) {
		$list = $value;
		if ( is_string( $list ) ) {
			$list = explode( ',', $list );
		}
		if ( ! is_array( $list ) ) {
			return new WP_Error( 'bt_mcp_invalid_value', $field . ' must be an array of tokens or a comma-separated string.', array( 'status' => 400 ) );
		}
		$allowed = (array) ( $spec['tokens'] ?? array() );
		$tokens  = array();
		foreach ( $list as $token ) {
			if ( is_array( $token ) || is_object( $token ) ) {
				return new WP_Error( 'bt_mcp_invalid_value', $field . ' tokens must be strings.', array( 'status' => 400 ) );
			}
			$token = strtolower( sanitize_text_field( trim( (string) $token ) ) );
			if ( '' === $token ) {
				continue;
			}
			if ( ! in_array( $token, $allowed, true ) ) {
				return new WP_Error( 'bt_mcp_invalid_robots', sprintf( '%1$s tokens must be among: %2$s.', $field, implode( ', ', $allowed ) ), array( 'status' => 400 ) );
			}
			if ( ! in_array( $token, $tokens, true ) ) {
				$tokens[] = $token;
			}
		}
		// "index" and "noindex" cannot both hold; noindex wins, deterministically.
		if ( in_array( 'index', $tokens, true ) && in_array( 'noindex', $tokens, true ) ) {
			$tokens = array_values( array_diff( $tokens, array( 'index' ) ) );
		}
		return 'csv' === $type ? implode( ',', $tokens ) : $tokens;
	}

	if ( 'flag' === $type ) {
		$on  = (string) ( $spec['on'] ?? '1' );
		$off = (string) ( $spec['off'] ?? '' );
		if ( is_bool( $value ) ) {
			return $value ? $on : $off;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value ? $on : $off;
		}
		if ( ! is_string( $value ) ) {
			return new WP_Error( 'bt_mcp_invalid_value', $field . ' must be a boolean.', array( 'status' => 400 ) );
		}
		$token = strtolower( trim( $value ) );
		if ( in_array( $token, array( '', '0', 'off', 'false', 'no' ), true ) ) {
			return $off;
		}
		if ( in_array( $token, array( '1', 'on', 'true', 'yes' ), true ) ) {
			return $on;
		}
		return new WP_Error( 'bt_mcp_invalid_value', $field . ' must be a boolean.', array( 'status' => 400 ) );
	}

	if ( 'term' === $type ) {
		if ( is_numeric( $value ) && absint( $value ) > 0 ) {
			return absint( $value );
		}
		return new WP_Error( 'bt_mcp_invalid_term', $field . ' must be a term ID.', array( 'status' => 400 ) );
	}

	return new WP_Error( 'bt_mcp_invalid_value', $field . ' has no known value type.', array( 'status' => 400 ) );
}

/**
 * Whether Rank Math would let this user write SEO meta on the post.
 *
 * Its route asks Rest_Helper::get_post_permissions_check, which is
 * can_edit_post() there: edit_post, or has_cap('titles') for its objectID 0
 * homepage. edit_post_meta cannot answer this instead — see
 * bt_mcp_seo_rankmath_write().
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function bt_mcp_seo_rankmath_can( $post_id ) {
	$helper = '\RankMath\Rest\Rest_Helper';
	if ( class_exists( 'WP_REST_Request' ) && class_exists( $helper ) && method_exists( $helper, 'get_post_permissions_check' ) ) {
		$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
		$request->set_param( 'objectID', (int) $post_id );
		$request->set_param( 'objectType', 'post' );
		return true === $helper::get_post_permissions_check( $request );
	}
	// Rank Math's classes are not loadable here (its bootstrap returns before
	// instantiating them on an unregistered site), so ask its own fallback rule.
	return current_user_can( 'edit_post', $post_id );
}

/**
 * Write rank_math_* meta through Rank Math's own REST route.
 *
 * POST /rankmath/v1/updateMeta is what Rank Math's editor box uses. It swaps
 * the is_protected_meta filter for its own during the save
 * (seo-by-rank-math/includes/rest/class-shared.php:154-155), which is the only
 * way a rank_math_ key gets past core's map_meta_cap: Rank Math marks every one
 * of its keys protected (includes/class-common.php:48,185) and registers no
 * auth_callback, so edit_post_meta answers do_not_allow to every role.
 *
 * Slashed on the way in because update_post_meta() unslashes, and set_param()
 * skips the magic quotes a real HTTP REST request would have carried.
 *
 * @param int   $post_id Post ID.
 * @param array $meta    Meta key => value.
 * @return true|WP_Error
 */
function bt_mcp_seo_rankmath_write( $post_id, $meta ) {
	if ( ! function_exists( 'rest_do_request' ) ) {
		return new WP_Error( 'bt_mcp_rest_unavailable', 'wp_update_seo_meta cannot reach Rank Math: the WordPress REST API is not available in this request, and Rank Math refuses direct writes to its own keys.', array( 'status' => 500 ) );
	}
	$request = new WP_REST_Request( 'POST', '/rankmath/v1/updateMeta' );
	$request->set_param( 'objectID', (int) $post_id );
	$request->set_param( 'objectType', 'post' );
	$request->set_param( 'meta', wp_slash( $meta ) );
	$response = rest_do_request( $request );
	if ( ! $response->is_error() ) {
		return true;
	}

	$error = $response->as_error();
	$code  = (string) $error->get_error_code();
	if ( 0 === strpos( $code, 'rest_no_route' ) ) {
		// Rank Math returns from its bootstrap before registering this route
		// when the plugin is not registered (rank-math.php instantiate()), and
		// that same return skips the is_protected_meta filter, so the plain
		// write is both safe and the only path left.
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		}
		return true;
	}

	$data   = $error->get_error_data();
	$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
	return new WP_Error(
		'bt_mcp_seo_write_failed',
		sprintf(
			'Rank Math\'s REST route refused %1$s on post %2$d (%3$s): %4$s',
			implode( ', ', array_keys( (array) $meta ) ),
			(int) $post_id,
			$code,
			wp_strip_all_tags( (string) $error->get_error_message() )
		),
		array( 'status' => $status )
	);
}

/**
 * Write one normalized field.
 *
 * Guarded again here so no helper can write without an object-level check
 * (PORT-PLAN section 6.1 S5), even though the handler already checked.
 *
 * @param int    $post_id  Post ID.
 * @param string $provider Provider slug.
 * @param string $field    Field name.
 * @param array  $spec     Field spec.
 * @param mixed  $value    Normalized value.
 * @param string $taxonomy Taxonomy slug (primary_term only).
 * @return true|WP_Error
 */
function bt_mcp_seo_write_field( $post_id, $provider, $field, $spec, $value, $taxonomy = '' ) {
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit SEO meta on this post.', array( 'status' => 403 ) );
	}
	$type = (string) ( $spec['type'] ?? 'text' );
	if ( 'noindex' === $type ) {
		return bt_mcp_seo_write_noindex( $post_id, $provider, (bool) $value );
	}
	$meta_key = bt_mcp_seo_meta_key( $spec, $taxonomy );
	if ( '' === $meta_key ) {
		return new WP_Error( 'bt_mcp_missing_taxonomy', $field . ' needs taxonomy.', array( 'status' => 400 ) );
	}
	if ( 'rankmath' === $provider ) {
		return bt_mcp_seo_rankmath_write( $post_id, array( $meta_key => $value ) );
	}
	// update_post_meta() unslashes; slash once so backslashes and template
	// markup survive the round-trip (B1/B2 rule, PORT-PLAN section 3).
	$stored = is_array( $value ) ? wp_slash( $value ) : wp_slash( (string) $value );
	update_post_meta( $post_id, $meta_key, $stored );
	return true;
}

/**
 * Write the provider's noindex representation, preserving other directives.
 *
 * @param int    $post_id  Post ID.
 * @param string $provider Provider slug.
 * @param bool   $noindex  True to noindex, false to hand back to the default.
 * @return true|WP_Error
 */
function bt_mcp_seo_write_noindex( $post_id, $provider, $noindex ) {
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit SEO meta on this post.', array( 'status' => 403 ) );
	}
	if ( 'rankmath' === $provider ) {
		$clean = array();
		foreach ( (array) get_post_meta( $post_id, 'rank_math_robots', true ) as $token ) {
			if ( ! is_scalar( $token ) ) {
				continue;
			}
			$token = (string) $token;
			if ( '' === $token || 'index' === $token || 'noindex' === $token ) {
				continue;
			}
			$clean[] = $token;
		}
		$clean[] = $noindex ? 'noindex' : 'index';
		return bt_mcp_seo_rankmath_write( $post_id, array( 'rank_math_robots' => array_values( array_unique( $clean ) ) ) );
	}
	if ( 'yoast' === $provider ) {
		update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', $noindex ? '1' : '0' );
		return true;
	}
	if ( 'aioseo' === $provider ) {
		update_post_meta( $post_id, '_aioseo_noindex', $noindex ? '1' : '' );
		return true;
	}
	if ( 'seopress' === $provider ) {
		if ( $noindex ) {
			update_post_meta( $post_id, '_seopress_robots_index', 'yes' );
		} else {
			delete_post_meta( $post_id, '_seopress_robots_index' );
		}
		return true;
	}
	if ( 'seobolt' === $provider ) {
		update_post_meta( $post_id, '_seobolt_robots_noindex', $noindex ? '1' : '' );
		return true;
	}
	return new WP_Error( 'bt_mcp_no_seo_provider', 'No supported SEO provider is active on this site.', array( 'status' => 400 ) );
}

/**
 * Max characters for AIOSEO's focus_keyword column (varchar(255)).
 */
if ( ! defined( 'BT_MCP_SEO_AIOSEO_KEYWORD_MAX' ) ) {
	define( 'BT_MCP_SEO_AIOSEO_KEYWORD_MAX', 255 );
}

/**
 * Whether the current user may write AIOSEO post settings.
 *
 * Same gate as AIOSEO's PostsTerms::updatePosts REST endpoint:
 * aioseo()->access->hasCapability( 'aioseo_page_general_settings' ) AND
 * current_user_can( 'edit_post', $post_id ). AIOSEO's Access layer grants
 * admins implicitly and maps roles in Pro, so it is asked first; a bare
 * current_user_can() on the AIOSEO cap is the fallback if Access is absent.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function bt_mcp_seo_aioseo_can( $post_id ) {
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return false;
	}
	$aioseo = function_exists( 'aioseo' ) ? aioseo() : null;
	if ( is_object( $aioseo ) && isset( $aioseo->access ) && is_object( $aioseo->access ) && method_exists( $aioseo->access, 'hasCapability' ) ) {
		return (bool) $aioseo->access->hasCapability( 'aioseo_page_general_settings' );
	}
	return current_user_can( 'aioseo_page_general_settings' );
}

/**
 * Map normalized BT-MCP fields to AIOSEO Post::savePost() $data keys.
 *
 * Sanitized the way PostsTerms::updatePosts does before it calls savePost():
 * `! empty( $v ) ? sanitize_text_field( $v ) : null` for title/description,
 * and the same for focus_keyword (PostsTerms::updatePostTruseo). savePost()
 * itself has patch semantics: keys absent from $data are left alone.
 *
 *   title         -> title          (column title; mirrored to _aioseo_title)
 *   description   -> description    (column description; mirrored to _aioseo_description)
 *   focus_keyword -> focus_keyword  (column focus_keyword, AIOSEO >= 5.0)
 *                    + keyphrases   (legacy JSON column, kept in sync)
 *   noindex true  -> default=false, noindex=true  (robots_default, robots_noindex)
 *   noindex false -> noindex=false  (robots_default left as is, so other custom
 *                    robots directives are not discarded)
 *
 * @param int   $post_id    Post ID.
 * @param array $normalized Normalized field => value (AIOSEO fields only).
 * @return array
 */
function bt_mcp_seo_aioseo_data( $post_id, $normalized ) {
	$class = '\\AIOSEO\\Plugin\\Common\\Models\\Post';
	$data  = array();
	foreach ( array( 'title', 'description' ) as $field ) {
		if ( array_key_exists( $field, $normalized ) ) {
			$value          = (string) $normalized[ $field ];
			$data[ $field ] = ! empty( $value ) ? sanitize_text_field( $value ) : null;
		}
	}
	if ( array_key_exists( 'focus_keyword', $normalized ) ) {
		$value                 = (string) $normalized['focus_keyword'];
		$keyword               = ! empty( $value ) ? sanitize_text_field( $value ) : null;
		$data['focus_keyword'] = $keyword;

		// Keep the legacy keyphrases JSON in step: SEO Revisions, rank tracking
		// and the analysis checkers still read it (PostsTerms::updatePostTruseo).
		$model = $class::getPost( (int) $post_id );
		if ( method_exists( $class, 'getKeyphrasesFromKeywordColumns' ) ) {
			$data['keyphrases'] = $class::getKeyphrasesFromKeywordColumns(
				(string) $keyword,
				bt_mcp_seo_aioseo_prop( $model, 'additional_keywords' ),
				bt_mcp_seo_aioseo_prop( $model, 'keyphrases' ),
				bt_mcp_seo_aioseo_prop( $model, 'truseo' )
			);
		} else {
			$existing = bt_mcp_seo_aioseo_prop( $model, 'keyphrases' );
			$existing = is_string( $existing ) ? json_decode( $existing, true ) : json_decode( (string) wp_json_encode( $existing ), true );
			$existing = is_array( $existing ) ? $existing : array();
			$phrases  = array(
				'focus'      => null === $keyword ? array() : array_merge( (array) ( $existing['focus'] ?? array() ), array( 'keyphrase' => $keyword ) ),
				'additional' => isset( $existing['additional'] ) && is_array( $existing['additional'] ) ? $existing['additional'] : array(),
			);
			$data['keyphrases'] = $phrases;
		}
	}
	if ( array_key_exists( 'noindex', $normalized ) ) {
		if ( $normalized['noindex'] ) {
			$data['default'] = false;
			$data['noindex'] = true;
		} else {
			$data['noindex'] = false;
		}
	}
	return $data;
}

/**
 * Write AIOSEO fields through Post::savePost() in one save.
 *
 * @param int   $post_id    Post ID.
 * @param array $normalized Normalized field => value.
 * @return true|WP_Error
 */
function bt_mcp_seo_aioseo_write( $post_id, $normalized ) {
	if ( ! bt_mcp_seo_aioseo_can( $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'AIOSEO requires the aioseo_page_general_settings capability and edit_post on this post.', array( 'status' => 403 ) );
	}
	$data = bt_mcp_seo_aioseo_data( $post_id, $normalized );
	if ( ! $data ) {
		return true;
	}
	$class = '\\AIOSEO\\Plugin\\Common\\Models\\Post';
	$error = $class::savePost( (int) $post_id, $data );
	if ( ! empty( $error ) ) {
		$detail = is_string( $error ) ? ' ' . sanitize_text_field( $error ) : '';
		return new WP_Error( 'bt_mcp_seo_write_failed', 'AIOSEO did not save the post settings.' . $detail, array( 'status' => 500 ) );
	}
	return true;
}

/**
 * Update the SEO fields of a post on the detected provider.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_seo_meta( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_seo_meta' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	if ( isset( $args['meta'] ) ) {
		return new WP_Error( 'bt_mcp_unsupported_arg', 'wp_update_seo_meta takes SEO fields as top-level arguments (title, description, focus_keyword, noindex, ...), not a "meta" object. wp_get_seo_meta lists supported_fields for this site.', array( 'status' => 400 ) );
	}

	$post = bt_mcp_seo_post( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id   = (int) $post->ID;
	$provider  = bt_mcp_seo_detect();
	$providers = bt_mcp_seo_providers();
	$fields    = bt_mcp_seo_fields( $provider );
	$label     = 'none' === $provider ? 'No SEO plugin' : $providers[ $provider ];
	$taxonomy  = isset( $args['taxonomy'] ) && is_scalar( $args['taxonomy'] ) ? sanitize_key( (string) $args['taxonomy'] ) : '';

	$allowed = array_merge( array( 'post_id', 'id', 'taxonomy', 'slug' ), bt_mcp_seo_all_fields() );
	$unknown = bt_mcp_seo_unknown_args( $args, $allowed );
	if ( $unknown ) {
		$hint = '';
		if ( in_array( 'canonical', $unknown, true ) && isset( $fields['canonical_url'] ) ) {
			$hint = ' The canonical field is named canonical_url here.';
		}
		return new WP_Error( 'bt_mcp_unsupported_arg', 'Unknown argument(s): ' . implode( ', ', $unknown ) . '. Accepted: post_id (or id), slug, taxonomy, and the SEO field names ' . implode( ', ', bt_mcp_seo_all_fields() ) . '. Fields the active plugin cannot store come back as unsupported_fields.' . $hint, array( 'status' => 400 ) );
	}

	$requested = array();
	foreach ( array_keys( (array) $args ) as $key ) {
		if ( in_array( (string) $key, array( 'post_id', 'id', 'taxonomy' ), true ) ) {
			continue;
		}
		$requested[ (string) $key ] = $args[ $key ];
	}
	if ( ! $requested ) {
		return new WP_Error( 'bt_mcp_no_fields', 'No SEO field was supplied.', array( 'status' => 400 ) );
	}
	if ( count( $requested ) > BT_MCP_SEO_MAX_FIELDS ) {
		return new WP_Error( 'bt_mcp_too_many_fields', sprintf( 'At most %d fields per call.', BT_MCP_SEO_MAX_FIELDS ), array( 'status' => 400 ) );
	}

	$supported   = array();
	$unsupported = array();
	foreach ( $requested as $field => $value ) {
		if ( 'slug' === $field || isset( $fields[ $field ] ) ) {
			$supported[ $field ] = $value;
		} else {
			$unsupported[] = $field;
		}
	}
	if ( ! $supported ) {
		return new WP_Error( 'bt_mcp_no_supported_fields', sprintf( '%1$s does not route %2$s. Supported fields: %3$s.', $label, implode( ', ', $unsupported ), implode( ', ', bt_mcp_seo_supported_fields( $provider ) ) ), array( 'status' => 400 ) );
	}

	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit SEO meta on this post.', array( 'status' => 403 ) );
	}

	// AIOSEO with its model API loaded: the authoritative copy is the
	// aioseo_posts table, written through Post::savePost() under AIOSEO's own
	// capability. Without the API, fall through to the postmeta path below,
	// where core refuses AIOSEO's unregistered protected keys.
	$aioseo_api = 'aioseo' === $provider && bt_mcp_seo_aioseo_api();
	if ( $aioseo_api ) {
		if ( ! bt_mcp_seo_aioseo_can( $post_id ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'AIOSEO requires the aioseo_page_general_settings capability and edit_post on this post.', array( 'status' => 403 ) );
		}
	}

	// Rank Math marks every rank_math_* key protected via is_protected_meta()
	// (includes/class-common.php, hide_rank_math_meta), so core's edit_post_meta
	// check always denies. Mirror Rank Math's own save gate instead: edit_post
	// (checked above) plus rank_math_onpage_general.
	$rankmath_fields = false;
	if ( 'rankmath' === $provider ) {
		foreach ( array_keys( $supported ) as $field ) {
			if ( 'slug' !== $field ) {
				$rankmath_fields = true;
				break;
			}
		}
	}
	if ( $rankmath_fields && ! current_user_can( 'rank_math_onpage_general' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Rank Math requires the rank_math_onpage_general capability and edit_post on this post.', array( 'status' => 403 ) );
	}

	// Protected-meta gate for the exact key being written (not a hard-coded
	// provider key): a plugin that registered an auth callback for its key gets
	// to deny the caller (PORT-PLAN section 4 item 7). Rank Math marks its own
	// keys protected with no auth callback, so edit_post_meta is do_not_allow
	// there and its route's rule is asked instead.
	foreach ( $supported as $field => $value ) {
		if ( 'slug' === $field || $aioseo_api ) {
			continue;
		}
		$meta_key = bt_mcp_seo_meta_key( $fields[ $field ], $taxonomy );
		if ( '' === $meta_key ) {
			continue;
		}
		if ( 'rankmath' === $provider ) {
			if ( ! bt_mcp_seo_rankmath_can( $post_id ) ) {
				return new WP_Error( 'bt_mcp_forbidden', sprintf( '%1$s (%2$s) was refused by Rank Math\'s own permission check (Rest_Helper::get_post_permissions_check -> can_edit_post): you may not edit this post.', $field, $meta_key ), array( 'status' => 403 ) );
			}
			continue;
		}
		if ( ! current_user_can( 'edit_post_meta', $post_id, $meta_key ) ) {
			return new WP_Error( 'bt_mcp_protected_meta', sprintf( '%1$s (%2$s) was refused: %2$s is protected meta and its plugin registered no auth_callback, so edit_post_meta fails for every role.', $field, $meta_key ), array( 'status' => 403 ) );
		}
	}

	if ( isset( $supported['robots'] ) && isset( $supported['noindex'] ) ) {
		return new WP_Error( 'bt_mcp_conflicting_args', 'robots and noindex both write the robots directives; send one of them.', array( 'status' => 400 ) );
	}

	if ( isset( $supported['primary_term'] ) ) {
		if ( '' === $taxonomy ) {
			return new WP_Error( 'bt_mcp_missing_taxonomy', 'taxonomy is required with primary_term (for example "category").', array( 'status' => 400 ) );
		}
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return new WP_Error( 'bt_mcp_unknown_taxonomy', 'Unknown taxonomy: ' . $taxonomy, array( 'status' => 400 ) );
		}
		if ( ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
			return new WP_Error( 'bt_mcp_taxonomy_not_attached', 'Taxonomy ' . $taxonomy . ' is not attached to post type ' . $post->post_type . '.', array( 'status' => 400 ) );
		}
	}

	$slug = null;
	if ( array_key_exists( 'slug', $supported ) ) {
		$slug = sanitize_title( (string) $supported['slug'] );
		if ( '' === $slug ) {
			return new WP_Error( 'bt_mcp_invalid_slug', 'slug cannot be empty after sanitization.', array( 'status' => 400 ) );
		}
	}

	// Validate every value before the first write: no half-written post.
	$normalized = array();
	foreach ( $supported as $field => $value ) {
		if ( 'slug' === $field ) {
			continue;
		}
		$clean = bt_mcp_seo_normalize( $field, $fields[ $field ], $value );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$normalized[ $field ] = $clean;
	}
	if ( isset( $normalized['primary_term'] ) && ! term_exists( (int) $normalized['primary_term'], $taxonomy ) ) {
		return new WP_Error( 'bt_mcp_invalid_term', 'primary_term does not exist in taxonomy ' . $taxonomy . '.', array( 'status' => 400 ) );
	}
	if ( $aioseo_api && isset( $normalized['focus_keyword'] ) ) {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( (string) $normalized['focus_keyword'], 'UTF-8' ) : strlen( (string) $normalized['focus_keyword'] );
		if ( $length > BT_MCP_SEO_AIOSEO_KEYWORD_MAX ) {
			return new WP_Error( 'bt_mcp_value_too_large', sprintf( 'focus_keyword is longer than %d characters (AIOSEO\'s column limit).', BT_MCP_SEO_AIOSEO_KEYWORD_MAX ), array( 'status' => 413 ) );
		}
	}

	$before      = array();
	$before_slug = (string) $post->post_name;
	foreach ( $normalized as $field => $value ) {
		$before[ $field ] = bt_mcp_seo_read_field( $post_id, $provider, $field, $fields[ $field ], $taxonomy );
	}

	if ( $aioseo_api ) {
		$write = bt_mcp_seo_aioseo_write( $post_id, $normalized );
		if ( is_wp_error( $write ) ) {
			return $write;
		}
	} else {
		foreach ( $normalized as $field => $value ) {
			$write = bt_mcp_seo_write_field( $post_id, $provider, $field, $fields[ $field ], $value, $taxonomy );
			if ( is_wp_error( $write ) ) {
				return $write;
			}
		}
	}

	if ( null !== $slug ) {
		$updated = wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => $slug,
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return new WP_Error( 'bt_mcp_slug_update_failed', 'Slug update failed: ' . $updated->get_error_message(), array( 'status' => 500 ) );
		}
	}

	wp_cache_delete( $post_id, 'post_meta' );
	clean_post_cache( $post_id );

	$out_fields     = array();
	$saved_fields   = array();
	$changed        = array();
	$unchanged      = array();
	$warnings       = array();
	$verified_count = 0;

	foreach ( $normalized as $field => $value ) {
		$saved                  = bt_mcp_seo_read_field( $post_id, $provider, $field, $fields[ $field ], $taxonomy );
		$verified               = ( $saved === $value );
		$out_fields[ $field ]   = array(
			'before'    => $before[ $field ],
			'requested' => $value,
			'saved'     => $saved,
			'verified'  => $verified,
		);
		$saved_fields[ $field ] = $saved;
		if ( $verified ) {
			$verified_count++;
		} elseif ( $aioseo_api && in_array( $field, array( 'title', 'description' ), true ) && '' === $saved && '' !== (string) $value ) {
			$warnings[] = sprintf( '%s matches AIOSEO\'s default format for this post type, so AIOSEO stored it empty and the post inherits the template.', $field );
		} else {
			$warnings[] = sprintf( '%s did not read back as requested; another filter or the SEO plugin changed the stored value.', $field );
		}
		if ( $before[ $field ] === $saved ) {
			$unchanged[] = $field;
		} else {
			$changed[] = $field;
		}
	}

	if ( null !== $slug ) {
		$fresh                = get_post( $post_id );
		$saved_slug           = $fresh ? (string) $fresh->post_name : '';
		$slug_ok              = ( $saved_slug === $slug );
		$out_fields['slug']   = array(
			'before'         => $before_slug,
			'requested'      => $slug,
			'saved'          => $saved_slug,
			'verified'       => $slug_ok,
			'modified_by_wp' => ! $slug_ok,
		);
		$saved_fields['slug'] = $saved_slug;
		if ( $slug_ok ) {
			$verified_count++;
		} else {
			$warnings[] = 'WordPress stored a different slug (a uniqueness suffix); saved_fields.slug is the real one.';
		}
		if ( $before_slug === $saved_slug ) {
			$unchanged[] = 'slug';
		} else {
			$changed[] = 'slug';
		}
	}

	if ( 0 === $verified_count ) {
		return new WP_Error(
			'bt_mcp_seo_write_failed',
			'No requested SEO value read back as written: ' . implode( ' ', $warnings ),
			array(
				'status' => 500,
				'fields' => $out_fields,
			)
		);
	}

	$result = array(
		'post_id'       => $post_id,
		'plugin'        => $provider,
		'provider_name' => 'none' === $provider ? 'none' : $providers[ $provider ],
		'fields'        => $out_fields,
		'saved_fields'  => $saved_fields,
		'changed'       => $changed,
		'unchanged'     => $unchanged,
		'verified'      => ( $verified_count === count( $out_fields ) ),
	);

	if ( $unsupported ) {
		$result['unsupported_fields'] = $unsupported;
		$result['unsupported_note']   = sprintf(
			'%1$s does not store %2$s in post meta. Supported fields: %3$s.',
			$label,
			implode( ', ', $unsupported ),
			implode( ', ', bt_mcp_seo_supported_fields( $provider ) )
		);
	}
	if ( $warnings ) {
		$result['warnings'] = $warnings;
	}

	/**
	 * Fires after SEO meta was written through MCP.
	 *
	 * SEO plugins flush sitemap/index caches on save_post, which a meta write
	 * does not fire; a site that must refresh them can hook here. BT-MCP does
	 * not fire save_post itself (it would trigger unrelated save handlers).
	 *
	 * @param int      $post_id  Post ID.
	 * @param string[] $changed  Field names whose stored value changed.
	 * @param string   $provider Detected provider slug.
	 */
	do_action( 'bt_mcp_seo_meta_updated', $post_id, $changed, $provider );

	return $result;
}
