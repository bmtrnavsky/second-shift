<?php
/**
 * BT-MCP cache handlers (1 tool): wp_clear_cache, with the scoped purge and
 * the LiteSpeed + object-cache adapters this site actually runs. URL guard and
 * post-URL expansion live in class-bt-mcp-handlers-cache-urls.php.
 *
 * Borrow (GPLv2+, paths relative to upstream/):
 * easy-mcp-ai/includes/tools/cache/class-clear-cache.php — the whole contract:
 * scope urls|posts|site, `urls`/`post_ids` capped at 50, `caches` selection,
 * `dry_run`, `include_cdn`/`include_object_cache` only for scope site, refusal
 * of arguments that belong to another scope, refusal of an inactive cache id,
 * the 300-second whole-site cooldown claimed before the purge and released
 * when nothing was attempted, and the {summary, changed, scope, urls, layers,
 * not_covered, verify} envelope with a per-layer status.
 * easy-mcp-ai/includes/cache/class-layer-result.php — the layer vocabulary:
 * cleared, queued, skipped (with a reason from a fixed set), failed,
 * would_clear (dry run).
 * easy-mcp-ai/includes/cache/class-cache-purger.php — the per-layer try/catch
 * that turns an adapter exception into a `failed` layer instead of a 500, the
 * time budget check, and the summary wording.
 * easy-mcp-ai/includes/cache/adapters/class-litespeed-cache.php — LiteSpeed's
 * own purge actions (`litespeed_purge`, `litespeed_purge_post`,
 * `litespeed_purge_url`), the LSWCP_EMPTYCACHE refusal (a site purge would
 * become the whole server's cache), and the `purge-post_all` warning.
 * easy-mcp-ai/includes/cache/adapters/class-object-cache.php — object cache
 * only under scope site + include_object_cache, `wp_cache_flush()` return
 * value checked, and the selective-flush explanation.
 *
 * Rewritten, not copied: Easy ships a 40-adapter registry, a Vendor_Calls
 * indirection, a page-cache queue and an unmanaged-layer detector; BT-MCP has
 * no cache registry subsystem (PORT-PLAN section 7 item 3), so this file has
 * two adapters inline and no queue. Nothing is queued after the response: a
 * `cleared` layer means the vendor's purge call returned in this request.
 * `include_cdn` is refused rather than accepted-and-ignored, because BT-MCP
 * has no CDN adapter; the reply reports the CDN as observed-only.
 *
 * Danger: scope site empties the page cache for every visitor, who then hit the
 * origin at once (traffic spike). It requires manage_options (the catalog's
 * gate-1 cap for this tool), an explicit non-dry-run call, and a 300-second
 * cooldown. Scope posts/urls changes only the listed pages. Nothing is deleted.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';
require_once __DIR__ . '/class-bt-mcp-handlers-cache-urls.php';

function bt_mcp_cache_layer_present( $id ) {
	if ( 'litespeed-cache' === $id ) {
		return defined( 'LSCWP_V' )
			|| has_action( 'litespeed_purge' )
			|| has_action( 'litespeed_purge_url' )
			|| has_action( 'litespeed_purge_post' )
			|| class_exists( 'LiteSpeed_Cache_API' );
	}
	if ( 'object-cache' === $id ) {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return true;
		}
		return defined( 'WP_CONTENT_DIR' ) && is_file( WP_CONTENT_DIR . '/object-cache.php' );
	}
	return false;
}

/**
 * Layer ids present, for the "active caches" message and for `caches`.
 *
 * @return string[]
 */

function bt_mcp_cache_present_ids() {
	$out = array();
	foreach ( array( 'litespeed-cache', 'object-cache' ) as $id ) {
		if ( bt_mcp_cache_layer_present( $id ) ) {
			$out[] = $id;
		}
	}
	return $out;
}

/**
 * One layer result row.
 *
 * @param string $id     Layer id.
 * @param string $label  Label.
 * @param string $kind   page|object.
 * @param string $status cleared|queued|skipped|failed|would_clear.
 * @param array  $extra  reason, detail, needs.
 * @return array
 */

function bt_mcp_cache_layer( $id, $label, $kind, $status, $extra = array() ) {
	$row = array(
		'id'     => $id,
		'label'  => $label,
		'kind'   => $kind,
		'status' => $status,
	);
	foreach ( $extra as $key => $value ) {
		if ( '' !== $value && null !== $value && array() !== $value ) {
			$row[ $key ] = $value;
		}
	}
	return $row;
}

/**
 * The path a LiteSpeed purge URL action expects: decoded, leading slash.
 *
 * @param string $url Guarded URL.
 * @return string
 */

function bt_mcp_cache_purge_litespeed( $scope, $post_ids, $rows, $dry_run ) {
	$label = 'LiteSpeed Cache';

	if ( $dry_run ) {
		return bt_mcp_cache_layer( 'litespeed-cache', $label, 'page', 'would_clear', array( 'detail' => 'Dry run: LiteSpeed Cache would be asked to clear this scope.' ) );
	}

	if ( 'site' === $scope ) {
		if ( defined( 'LSWCP_EMPTYCACHE' ) && LSWCP_EMPTYCACHE ) {
			return bt_mcp_cache_layer(
				'litespeed-cache',
				$label,
				'page',
				'skipped',
				array(
					'reason' => 'network_scope',
					'detail' => 'LSWCP_EMPTYCACHE is defined on this site, so LiteSpeed would turn a whole-site purge into one of every page the web server caches, other sites included; this tool never sends it.',
					'needs'  => 'scope=urls',
				)
			);
		}
		if ( has_action( 'litespeed_purge' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action, fired on purpose.
			do_action( 'litespeed_purge', '*' );
			return bt_mcp_cache_layer( 'litespeed-cache', $label, 'page', 'cleared', array( 'detail' => 'LiteSpeed Cache cleared this site\'s page cache.' ) );
		}
		if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
			LiteSpeed_Cache_API::purge_all();
			return bt_mcp_cache_layer( 'litespeed-cache', $label, 'page', 'cleared', array( 'detail' => 'LiteSpeed Cache cleared this site\'s page cache through its legacy API class.' ) );
		}
		return bt_mcp_cache_layer( 'litespeed-cache', $label, 'page', 'skipped', array( 'reason' => 'api_missing', 'detail' => 'LiteSpeed Cache is present but exposes no purge action.' ) );
	}

	$post_done = false;
	if ( 'posts' === $scope && has_action( 'litespeed_purge_post' ) ) {
		foreach ( $post_ids as $post_id ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action, fired on purpose.
			do_action( 'litespeed_purge_post', (int) $post_id );
		}
		$post_done = true;
	}

	$url_done = false;
	if ( has_action( 'litespeed_purge_url' ) ) {
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own purge action, fired on purpose.
			do_action( 'litespeed_purge_url', bt_mcp_cache_url_path( $row['url'] ) );
		}
		$url_done = true;
	}

	if ( ! $post_done && ! $url_done ) {
		return bt_mcp_cache_layer( 'litespeed-cache', $label, 'page', 'skipped', array( 'reason' => 'api_missing', 'detail' => 'LiteSpeed Cache is present but exposes no purge action.' ) );
	}
	return bt_mcp_cache_layer(
		'litespeed-cache',
		$label,
		'page',
		'cleared',
		array( 'detail' => sprintf( 'LiteSpeed Cache cleared %d post(s) and %d page URL(s).', $post_done ? count( $post_ids ) : 0, $url_done ? count( $rows ) : 0 ) )
	);
}

/**
 * Flush the persistent object cache, only for scope site and only when asked.
 *
 * @param bool $include Whether include_object_cache was set.
 * @return array Layer row.
 */

function bt_mcp_cache_purge_object_cache( $include ) {
	$label = 'Object cache';
	if ( ! $include ) {
		return bt_mcp_cache_layer(
			'object-cache',
			$label,
			'object',
			'skipped',
			array(
				'reason' => 'object_cache_not_requested',
				'detail' => 'A whole-object-cache flush resets every cached query on the site, so it runs only with include_object_cache.',
				'needs'  => 'include_object_cache=true',
			)
		);
	}
	if ( ! function_exists( 'wp_cache_flush' ) ) {
		return bt_mcp_cache_layer( 'object-cache', $label, 'object', 'skipped', array( 'reason' => 'api_missing', 'detail' => 'wp_cache_flush() is unavailable.' ) );
	}
	if ( wp_cache_flush() ) {
		return bt_mcp_cache_layer( 'object-cache', $label, 'object', 'cleared', array( 'detail' => 'The whole object cache was flushed.' ) );
	}
	return bt_mcp_cache_layer( 'object-cache', $label, 'object', 'failed', array( 'detail' => 'wp_cache_flush() returned false. A selective Redis flush also returns false when it found no key to delete, so the cache may already have been empty.' ) );
}

/**
 * Whether the site-scope cooldown slot is free, and claim it.
 *
 * The claim is an option write, so two simultaneous calls cannot both pass:
 * the second reads the first's stamp and is refused with retry_after.
 *
 * @return array|WP_Error Keys: previous (int).
 */

function bt_mcp_cache_claim_site_slot() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Clearing the whole site needs manage_options.', array( 'status' => 403 ) );
	}
	$option   = 'bt_mcp_cache_site_purge_at';
	$now      = time();
	$previous = (int) get_option( $option, 0 );
	$wait     = $previous + BT_MCP_SYSTEM_CACHE_COOLDOWN - $now;
	if ( $previous > 0 && $wait > 0 ) {
		return new WP_Error(
			'bt_mcp_cache_cooldown',
			'A whole-site cache clear ran ' . max( 0, $now - $previous ) . ' seconds ago. Wait ' . $wait . ' seconds, or clear specific posts or URLs instead.',
			array(
				'status'      => 429,
				'retry_after' => $wait,
			)
		);
	}
	update_option( $option, $now, false );
	if ( (int) get_option( $option, 0 ) !== (int) $now ) {
		return new WP_Error( 'bt_mcp_cache_state_failed', 'The cooldown stamp could not be written, so the site purge was not attempted.', array( 'status' => 500 ) );
	}
	return array( 'previous' => $previous );
}

/**
 * Release a cooldown claim when the purge was not attempted.
 *
 * @param array $claim Claim row from bt_mcp_cache_claim_site_slot().
 * @return void
 */

function bt_mcp_cache_release_site_slot( $claim ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! empty( $claim['previous'] ) ) {
		update_option( 'bt_mcp_cache_site_purge_at', (int) $claim['previous'], false );
		return;
	}
	delete_option( 'bt_mcp_cache_site_purge_at' );
}

/**
 * Whether any layer was actually asked to clear something.
 *
 * @param array $layers Layer rows.
 * @return bool
 */

function bt_mcp_cache_attempted( $layers ) {
	foreach ( $layers as $layer ) {
		if ( in_array( $layer['status'], array( 'cleared', 'queued', 'failed' ), true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * One-sentence summary of a purge reply.
 *
 * @param array $layers  Layer rows.
 * @param bool  $changed Whether any layer changed.
 * @param bool  $dry_run Dry run.
 * @return string
 */

function bt_mcp_cache_summary( $layers, $changed, $dry_run ) {
	if ( ! $layers ) {
		return 'No cache this tool can clear is active on this site, so nothing was cleared.';
	}
	$counts = array();
	foreach ( $layers as $layer ) {
		$counts[ $layer['status'] ] = isset( $counts[ $layer['status'] ] ) ? $counts[ $layer['status'] ] + 1 : 1;
	}
	$words = array(
		'would_clear' => 'would be cleared',
		'cleared'     => 'cleared',
		'queued'      => 'queued to clear later',
		'skipped'     => 'skipped',
		'failed'      => 'failed',
	);
	$parts = array();
	foreach ( $words as $status => $text ) {
		if ( ! empty( $counts[ $status ] ) ) {
			$parts[] = $counts[ $status ] . ' ' . $text;
		}
	}
	$lead = $dry_run ? 'Dry run, nothing was sent: ' : ( $changed ? '' : 'Nothing was cleared: ' );
	return $lead . implode( ', ', $parts ) . '. See layers[] for each cache.';
}

/**
 * Clear this site's page cache, or the caches of specific posts/URLs.
 *
 * @param array $args Arguments.
 * @return array|WP_Error
 */

function bt_mcp_handle_wp_clear_cache( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_clear_cache' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}

	$args    = bt_mcp_cache_alias_args( $args );
	$allowed = array( 'scope', 'urls', 'post_ids', 'caches', 'dry_run', 'include_cdn', 'include_object_cache' );
	$unknown = bt_mcp_system_reject_unknown_args( $args, $allowed, 'wp_clear_cache' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}

	$scope = bt_mcp_cache_scope( $args );
	if ( is_wp_error( $scope ) ) {
		return $scope;
	}

	$dry_run              = array_key_exists( 'dry_run', $args ) ? BT_MCP_Risk::truthy( $args['dry_run'] ) : false;
	$include_object_cache = bt_mcp_system_flag( $args, 'include_object_cache', false );
	$include_cdn          = bt_mcp_system_flag( $args, 'include_cdn', false );

	if ( $include_cdn ) {
		return new WP_Error(
			'bt_mcp_not_supported',
			'include_cdn is not available in Second Shift MCP: no CDN adapter is ported. Clear the CDN zone in the host panel instead. Pure page/object caches are cleared without it.',
			array( 'status' => 400 )
		);
	}
	if ( 'site' !== $scope && $include_object_cache ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'include_object_cache only works with scope "site".', array( 'status' => 400 ) );
	}
	if ( 'urls' !== $scope && isset( $args['urls'] ) && array() !== $args['urls'] ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'urls is only used with scope "urls"; this call has scope "' . $scope . '".', array( 'status' => 400 ) );
	}
	if ( 'posts' !== $scope && isset( $args['post_ids'] ) && array() !== $args['post_ids'] ) {
		return new WP_Error( 'bt_mcp_invalid_arg', 'post_ids is only used with scope "posts"; this call has scope "' . $scope . '".', array( 'status' => 400 ) );
	}

	$post_ids = array();
	if ( 'posts' === $scope ) {
		if ( ! isset( $args['post_ids'] ) || ! is_array( $args['post_ids'] ) || array() === $args['post_ids'] ) {
			return new WP_Error( 'bt_mcp_missing_args', 'scope "posts" needs a non-empty post_ids list.', array( 'status' => 400 ) );
		}
		if ( count( $args['post_ids'] ) > BT_MCP_SYSTEM_MAX_URLS ) {
			return new WP_Error( 'bt_mcp_too_many', 'post_ids accepts at most ' . BT_MCP_SYSTEM_MAX_URLS . ' ids per call.', array( 'status' => 400 ) );
		}
		foreach ( $args['post_ids'] as $value ) {
			$id = bt_mcp_system_whole_number( $value );
			if ( null === $id || $id <= 0 ) {
				return new WP_Error( 'bt_mcp_invalid_id', 'Every post_ids value must be a positive integer.', array( 'status' => 400 ) );
			}
			if ( ! get_post( $id ) ) {
				return new WP_Error( 'bt_mcp_not_found', 'Post ' . $id . ' was not found, so nothing was cleared.', array( 'status' => 404 ) );
			}
			if ( ! current_user_can( 'read_post', $id ) ) {
				return new WP_Error( 'bt_mcp_forbidden', 'You cannot read post ' . $id . ', so its pages cannot be cleared through you.', array( 'status' => 403 ) );
			}
			$post_ids[] = $id;
		}
		$post_ids = array_values( array_unique( $post_ids ) );
	}

	$urls = array();
	if ( 'urls' === $scope ) {
		if ( ! isset( $args['urls'] ) || ! is_array( $args['urls'] ) || array() === $args['urls'] ) {
			return new WP_Error( 'bt_mcp_missing_args', 'scope "urls" needs a non-empty urls list.', array( 'status' => 400 ) );
		}
		if ( count( $args['urls'] ) > BT_MCP_SYSTEM_MAX_URLS ) {
			return new WP_Error( 'bt_mcp_too_many', 'urls accepts at most ' . BT_MCP_SYSTEM_MAX_URLS . ' URLs per call.', array( 'status' => 400 ) );
		}
		foreach ( $args['urls'] as $value ) {
			if ( ! is_string( $value ) ) {
				return new WP_Error( 'bt_mcp_invalid_url', 'Every urls value must be a URL string.', array( 'status' => 400 ) );
			}
			$checked = bt_mcp_cache_guard_url( $value );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$urls[] = $checked;
		}
		$urls = array_values( array_unique( $urls ) );
	}

	$selected = null;
	if ( isset( $args['caches'] ) && array() !== $args['caches'] ) {
		if ( ! is_array( $args['caches'] ) ) {
			return new WP_Error( 'bt_mcp_invalid_arg', 'caches must be a list of cache ids.', array( 'status' => 400 ) );
		}
		$selected = array();
		foreach ( $args['caches'] as $value ) {
			if ( ! is_string( $value ) || ! in_array( $value, array( 'litespeed-cache', 'object-cache' ), true ) ) {
				return new WP_Error( 'bt_mcp_invalid_arg', 'Invalid caches value. Use litespeed-cache or object-cache.', array( 'status' => 400 ) );
			}
			$selected[] = $value;
		}
		$selected = array_values( array_unique( $selected ) );
		$present  = bt_mcp_cache_present_ids();
		foreach ( $selected as $id ) {
			if ( ! in_array( $id, $present, true ) ) {
				return new WP_Error(
					'bt_mcp_invalid_arg',
					'Cache "' . $id . '" is not active on this site. Active caches: ' . ( $present ? implode( ', ', $present ) : 'none' ) . '.',
					array( 'status' => 400 )
				);
			}
		}
	}

	// Scope site is the traffic-spike case: capability, then the cooldown claim.
	$claim = null;
	if ( 'site' === $scope && ! $dry_run ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Clearing the whole site needs the manage_options capability. Clear the pages that changed with scope "posts" or "urls" instead.', array( 'status' => 403 ) );
		}
		$claim = bt_mcp_cache_claim_site_slot();
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
	}

	$rows    = array();
	$dropped = array();
	if ( 'posts' === $scope ) {
		foreach ( $post_ids as $post_id ) {
			bt_mcp_cache_add_post_rows( $post_id, $rows, $dropped );
		}
	} elseif ( 'urls' === $scope ) {
		foreach ( $urls as $url ) {
			bt_mcp_cache_add_row( $rows, $dropped, array( 'url' => $url, 'source' => 'url' ) );
		}
	}
	if ( 'site' !== $scope ) {
		bt_mcp_cache_add_row( $rows, $dropped, array( 'url' => (string) home_url( '/' ), 'source' => 'home' ) );
		if ( count( $rows ) > BT_MCP_SYSTEM_MAX_POST_URLS ) {
			if ( null !== $claim ) {
				bt_mcp_cache_release_site_slot( $claim );
			}
			return new WP_Error(
				'bt_mcp_too_many_urls',
				'These posts resolve to ' . count( $rows ) . ' URLs; one call clears at most ' . BT_MCP_SYSTEM_MAX_POST_URLS . '. Pass fewer post_ids.',
				array( 'status' => 400 )
			);
		}
	}
	$row_list = array_values( $rows );

	$layers = array();
	foreach ( array( 'litespeed-cache', 'object-cache' ) as $id ) {
		if ( ! bt_mcp_cache_layer_present( $id ) ) {
			continue;
		}
		if ( null !== $selected && ! in_array( $id, $selected, true ) ) {
			$layers[] = bt_mcp_cache_layer( $id, 'litespeed-cache' === $id ? 'LiteSpeed Cache' : 'Object cache', 'litespeed-cache' === $id ? 'page' : 'object', 'skipped', array( 'reason' => 'not_selected', 'detail' => 'Not in the caches list of this call.' ) );
			continue;
		}
		try {
			if ( 'litespeed-cache' === $id ) {
				$layers[] = bt_mcp_cache_purge_litespeed( $scope, $post_ids, $row_list, $dry_run );
			} elseif ( 'site' !== $scope ) {
				$layers[] = bt_mcp_cache_layer( 'object-cache', 'Object cache', 'object', 'skipped', array( 'reason' => 'no_url_api', 'detail' => 'The object cache cannot be flushed for single URLs or posts; only a whole-site clear reaches it.', 'needs' => 'scope=site' ) );
			} elseif ( $dry_run ) {
				$layers[] = $include_object_cache
					? bt_mcp_cache_layer( 'object-cache', 'Object cache', 'object', 'would_clear', array( 'detail' => 'Dry run: the whole object cache would be flushed.' ) )
					: bt_mcp_cache_purge_object_cache( false );
			} else {
				$layers[] = bt_mcp_cache_purge_object_cache( $include_object_cache );
			}
		} catch ( Throwable $e ) {
			$layers[] = bt_mcp_cache_layer( $id, 'litespeed-cache' === $id ? 'LiteSpeed Cache' : 'Object cache', 'litespeed-cache' === $id ? 'page' : 'object', 'failed', array( 'detail' => bt_mcp_system_redact( get_class( $e ) . ': ' . $e->getMessage() ) ) );
		}
	}

	if ( null !== $claim && ! bt_mcp_cache_attempted( $layers ) ) {
		bt_mcp_cache_release_site_slot( $claim );
	}

	$changed = false;
	foreach ( $layers as $layer ) {
		if ( in_array( $layer['status'], array( 'cleared', 'queued' ), true ) ) {
			$changed = true;
		}
	}

	$verify_urls = array_values( array_unique( array_column( $row_list, 'url' ) ) );
	if ( ! $verify_urls ) {
		$verify_urls[] = (string) home_url( '/' );
	}

	$reply = array(
		'summary' => bt_mcp_cache_summary( $layers, $changed, $dry_run ),
		'scope'   => $scope,
		'changed' => $changed,
		'dry_run' => $dry_run,
		'urls'    => $row_list,
		'layers'  => $layers,
		'verify'  => array(
			'urls'          => array_slice( $verify_urls, 0, 5 ),
			'after_seconds' => 5,
			'how'           => 'Fetch each URL exactly as written, with no added query string, and check that the change is in the HTML; x-litespeed-cache and age show whether LiteSpeed served a fresh page.',
		),
	);
	if ( 'posts' === $scope ) {
		$reply['post_ids'] = $post_ids;
	}
	if ( $dropped ) {
		$reply['dropped_urls'] = $dropped;
	}
	if ( 'site' === $scope ) {
		$reply['cooldown_seconds'] = BT_MCP_SYSTEM_CACHE_COOLDOWN;
		$reply['not_covered']      = array(
			'hostinger-cdn'     => 'Observed, not purged: the Hostinger CDN (and any Cloudflare-style zone) has no adapter in Second Shift MCP. Purge it in the host panel if a change is still stale after the origin cache is clear.',
			'other-page-caches' => 'Only LiteSpeed Cache and the object cache are ported. WP Rocket, W3TC, Cloudflare APO and the rest are not read or called.',
		);
	}
	return $reply;
}
