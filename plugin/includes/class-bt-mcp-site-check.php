<?php
/**
 * Site check: fetch a few pages the way a visitor does, compare the answers
 * before and after a change, and say whether the site still loads.
 *
 * A page that fails before the change is noted and left out of the
 * comparison. A page that was fine and now returns a server error, the
 * critical-error page, an empty body or no reply after one retry means the
 * change broke the site.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Site_Check {

	/** Seconds one page request may take. Snapshot retries a page once, so a busy worker does not turn into a wait. */
	const TIMEOUT = 5;

	/**
	 * Pages to check: home, login, admin-ajax and one published post.
	 *
	 * @return array<string,string> Key => URL.
	 */
	public static function targets() {
		$targets = array(
			'home'  => home_url( '/' ),
			'login' => self::login_url(),
			'ajax'  => admin_url( 'admin-ajax.php' ),
		);
		$post = self::sample_post_url();
		if ( '' !== $post ) {
			$targets['post'] = $post;
		}
		return $targets;
	}

	/**
	 * Login page URL.
	 *
	 * @return string
	 */
	private static function login_url() {
		if ( function_exists( 'site_url' ) ) {
			return site_url( 'wp-login.php' );
		}
		return home_url( '/wp-login.php' );
	}

	/**
	 * URL of one published post, or empty when the site has none.
	 *
	 * @return string
	 */
	private static function sample_post_url() {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'get_permalink' ) ) {
			return '';
		}
		$ids = get_posts(
			array(
				'numberposts' => 1,
				'post_status' => 'publish',
				'post_type'   => 'post',
				'fields'      => 'ids',
			)
		);
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return '';
		}
		$url = get_permalink( (int) $ids[0] );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Fetch one URL with a cache-busting query value.
	 *
	 * @param string $url URL.
	 * @return array{url:string,path:string,status:int|null,state:string,detail:string,has_content:bool}
	 */
	public static function fetch_one( $url, $timeout = self::TIMEOUT ) {
		$target   = add_query_arg( 'bt_mcp_health', substr( md5( uniqid( '', true ) ), 0, 8 ), $url );
		$path     = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path     = '' === $path ? '/' : $path;
		$response = wp_remote_get(
			$target,
			array(
				'timeout'     => (int) $timeout,
				'redirection' => 3,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'url'         => $url,
				'path'        => $path,
				'status'      => null,
				'state'       => 'unknown',
				'detail'      => 'loopback request failed: ' . self::plain( $response->get_error_message() ),
				'has_content' => false,
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		$broken = $status >= 500 || false !== stripos( $body, 'There has been a critical error on this website' );
		return array(
			'url'         => $url,
			'path'        => $path,
			'status'      => $status,
			'state'       => $broken ? 'failed' : 'ok',
			'detail'      => $broken ? ( $status >= 500 ? 'HTTP ' . $status : 'critical-error page' ) : '',
			'has_content' => self::has_content( $body ),
		);
	}

	/**
	 * Whether a page body holds any visible text.
	 *
	 * @param string $body HTML body.
	 * @return bool
	 */
	private static function has_content( $body ) {
		$body = (string) $body;
		if ( preg_match( '/<(img|picture|video|audio|iframe|object|embed|svg|canvas)\b/i', $body ) ) {
			return true;
		}
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $body ) : strip_tags( $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback only.
		return '' !== trim( $text );
	}

	/**
	 * Short plain-text error detail, with markup stripped.
	 *
	 * @param mixed $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		$text = is_scalar( $text ) ? (string) $text : '';
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- fallback only.
		$text = preg_replace( '/\s+/', ' ', $text );
		return strlen( $text ) > 120 ? substr( $text, 0, 120 ) . '...' : $text;
	}

	/**
	 * Keyed targets from a plain URL list, keyed by path so a snapshot can
	 * be compared to the same pages after a change.
	 *
	 * @param string[] $urls URLs.
	 * @return array<string,string> Key => URL.
	 */
	public static function targets_from_urls( $urls ) {
		$targets = array();
		foreach ( (array) $urls as $url ) {
			$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
			$path = '' === $path ? '/' : $path;
			$targets[ $path ] = (string) $url;
		}
		return $targets;
	}

	/**
	 * Check rows in the shape the snippet tools return.
	 *
	 * @param array $snapshot Snapshot.
	 * @return array<int,array{path:string,status:int|null,state:string,detail:string}>
	 */
	public static function checks_from_snapshot( $snapshot ) {
		$checks = array();
		foreach ( (array) ( isset( $snapshot['pages'] ) ? $snapshot['pages'] : array() ) as $page ) {
			$checks[] = array(
				'path'   => $page['path'],
				'status' => $page['status'],
				'state'  => $page['state'],
				'detail' => $page['detail'],
			);
		}
		return $checks;
	}

	/**
	 * Fetch every target now. A page that does not answer is tried once more
	 * (a busy server can hold one request while the retry gets a free worker);
	 * if it still does not answer the rest are left unchecked, so a busy
	 * server does not turn into a long wait.
	 *
	 * @param array<string,string>|null $targets Key => URL; null reads the default pages.
	 * @return array{pages:array<string,array>,state:string}
	 */
	public static function snapshot( $targets = null ) {
		$targets = null === $targets ? self::targets() : $targets;
		$pages   = array();
		$state   = 'ok';
		$aborted = false;
		$started = microtime( true );
		foreach ( $targets as $key => $url ) {
			if ( $aborted ) {
				$path          = (string) wp_parse_url( $url, PHP_URL_PATH );
				$pages[ $key ] = array(
					'url'         => $url,
					'path'        => '' === $path ? '/' : $path,
					'status'      => null,
					'state'       => 'unknown',
					'detail'      => 'not checked: the site was too slow to answer',
					'has_content' => false,
					'key'         => (string) $key,
				);
				continue;
			}
			$page = self::fetch_one( $url );
			// A busy worker may queue one request while another is free; retry
			// with a shorter wait so Local's two-worker pool does not read as down.
			$tries = 0;
			while ( 'unknown' === $page['state'] && $tries < 4 ) {
				$page = self::fetch_one( $url, 2 );
				++$tries;
			}
			$page['key']   = (string) $key;
			$pages[ $key ] = $page;
			if ( 'failed' === $page['state'] ) {
				$state = 'failed';
			} elseif ( 'unknown' === $page['state'] ) {
				if ( 'failed' !== $state ) {
					$state = 'unknown';
				}
				// A busy server that costs a full timeout has no free worker
				// to answer the rest; skip them instead of waiting again.
				if ( microtime( true ) - $started >= 10 ) {
					$aborted = true;
				}
			}
		}
		return array(
			'pages' => $pages,
			'state' => $state,
		);
	}

	/**
	 * Raw probe for a URL list, in the shape the snippet tools expect.
	 *
	 * @param string[] $urls URLs.
	 * @return array{state:string,checks:array}
	 */
	public static function probe_urls( $urls ) {
		$pages = array();
		$state = 'ok';
		foreach ( (array) $urls as $url ) {
			$page    = self::fetch_one( $url );
			$pages[] = $page;
			if ( 'failed' === $page['state'] ) {
				$state = 'failed';
			} elseif ( 'unknown' === $page['state'] && 'failed' !== $state ) {
				$state = 'unknown';
			}
		}
		$checks = array();
		foreach ( $pages as $page ) {
			$checks[] = array(
				'path'   => $page['path'],
				'status' => $page['status'],
				'state'  => $page['state'],
				'detail' => $page['detail'],
			);
		}
		return array(
			'state'  => $state,
			'checks' => $checks,
		);
	}

	/**
	 * Refuse before a change when the home page or login page is already
	 * failing, or when any page could not be checked (a slow or busy server
	 * is not a broken site, but it also cannot confirm a change is safe).
	 *
	 * @param array $before Snapshot.
	 * @return true|WP_Error
	 */
	public static function precheck( $before ) {
		foreach ( array( 'home', 'login' ) as $key ) {
			if ( isset( $before['pages'][ $key ] ) && 'failed' === $before['pages'][ $key ]['state'] ) {
				return new WP_Error(
					'bt_mcp_site_unhealthy',
					'The site already fails on ' . $before['pages'][ $key ]['path'] . ' (' . $before['pages'][ $key ]['detail'] . '), so a change cannot be checked. Fix the site first. Nothing was changed.',
					array( 'status' => 409, 'checks' => $before['pages'] )
				);
			}
		}
		foreach ( (array) ( isset( $before['pages'] ) ? $before['pages'] : array() ) as $key => $page ) {
			if ( 'unknown' === $page['state'] ) {
				return new WP_Error(
					'bt_mcp_site_unchecked',
					'The site could not be checked before the change on ' . $page['path'] . ' (' . $page['detail'] . '). It may be busy or slow, so this change was not made. Try again when the site is answering.',
					array( 'status' => 409, 'checks' => $before['pages'] )
				);
			}
		}
		return true;
	}

	/**
	 * Fetch again after a change; snapshot() already retried each page that
	 * did not answer once.
	 *
	 * @param array                     $before  Before snapshot.
	 * @param array<string,string>|null $targets Key => URL; null reads the default pages.
	 * @return array Snapshot.
	 */
	public static function after( $before, $targets = null ) {
		return self::snapshot( $targets );
	}

	/**
	 * Compare a before and after snapshot page by page.
	 *
	 * @param array $before Before snapshot.
	 * @param array $after  After snapshot.
	 * @return array{state:string,failed:array<string,string>,timed_out:array<string,string>,notes:array<string,string>,checks:array}
	 */
	public static function compare( $before, $after ) {
		$failed    = array();
		$timed_out = array();
		$notes     = array();
		// The site could fetch itself before the change when at least one
		// baseline page answered at all. Only a site with no answer from any
		// page is unknown.
		$reachable = false;
		foreach ( (array) ( isset( $before['pages'] ) ? $before['pages'] : array() ) as $base_page ) {
			if ( isset( $base_page['status'] ) && null !== $base_page['status'] ) {
				$reachable = true;
				break;
			}
		}
		$unknown = ! $reachable;
		foreach ( $after['pages'] as $key => $page ) {
			$was = isset( $before['pages'][ $key ] ) ? $before['pages'][ $key ] : null;
			if ( ! $was ) {
				continue;
			}
			if ( 'ok' === $was['state'] ) {
				if ( 'unknown' === $page['state'] ) {
					// A page that answered before and stopped answering after
					// retries is recorded as timed_out so code changes can undo
					// and recheck while settings/content changes stay unverified.
					$unknown           = true;
					$timed_out[ $key ] = '' !== (string) $page['detail'] ? (string) $page['detail'] : 'could not be checked after the change';
					$notes[ $key ]     = 'could not be checked after the change';
					continue;
				}
				$reason = self::broke_reason( $key, $was, $page );
				if ( '' !== $reason ) {
					$failed[ $key ] = $reason;
				}
				continue;
			}
			if ( 'failed' === $was['state'] ) {
				$notes[ $key ] = 'was already failing before the change';
				continue;
			}
			if ( 'failed' === $page['state'] ) {
				$failed[ $key ] = $page['detail'];
				continue;
			}
			if ( 'unknown' === $page['state'] ) {
				$unknown = true;
			}
			$notes[ $key ] = 'could not be fetched before the change';
		}
		if ( $failed ) {
			return array(
				'state'     => 'failed',
				'failed'    => $failed,
				'timed_out' => $timed_out,
				'notes'     => $notes,
				'checks'    => $after['pages'],
			);
		}
		return array(
			'state'     => $unknown ? 'unknown' : 'ok',
			'failed'    => array(),
			'timed_out' => $timed_out,
			'notes'     => $notes,
			'checks'    => $after['pages'],
		);
	}

	/**
	 * Why a page that was fine before now counts as broken, or empty.
	 *
	 * Only a hard failure (the page answered with a server error, the
	 * critical-error page, or an empty home page) counts as broken. A page
	 * that did not answer (timeout, busy worker) is reported as health
	 * unknown by compare(), never as a broken site.
	 *
	 * @param string $key  Page key.
	 * @param array  $was  Before page.
	 * @param array  $page After page.
	 * @return string
	 */
	private static function broke_reason( $key, $was, $page ) {
		if ( 'failed' === $page['state'] ) {
			return $page['detail'];
		}
		if ( self::is_home( $key, $page ) && ! empty( $was['has_content'] ) && empty( $page['has_content'] ) ) {
			return 'home page is empty';
		}
		return '';
	}

	/**
	 * Whether a page is the home page, under either the default key or a
	 * path-keyed snippet target.
	 *
	 * @param string $key  Page key.
	 * @param array  $page Page entry.
	 * @return bool
	 */
	private static function is_home( $key, $page ) {
		if ( 'home' === $key ) {
			return true;
		}
		$path = isset( $page['path'] ) ? (string) $page['path'] : '';
		if ( '' === $path ) {
			return false;
		}
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = '' === $home ? '/' : $home;
		return '/' . trim( $path, '/' ) === '/' . trim( $home, '/' );
	}

	/**
	 * Whether a snapshot shows the site broken now.
	 *
	 * @param array $snapshot Snapshot.
	 * @return bool
	 */
	public static function is_broken( $snapshot ) {
		return isset( $snapshot['state'] ) && 'failed' === $snapshot['state'];
	}

	/**
	 * Why the first published post's current URL is not found or fails, for
	 * a permalink change. Returns '' when the post loads or the site has none.
	 *
	 * @return string
	 */
	public static function permalink_problem() {
		if ( ! function_exists( 'get_posts' ) || ! function_exists( 'get_permalink' ) ) {
			return '';
		}
		$ids = get_posts(
			array(
				'numberposts' => 1,
				'post_status' => 'publish',
				'post_type'   => 'post',
				'fields'      => 'ids',
			)
		);
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return '';
		}
		$url = get_permalink( (int) $ids[0] );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$page = self::fetch_one( $url );
		if ( isset( $page['status'] ) && in_array( (int) $page['status'], array( 404, 410 ), true ) ) {
			return 'the published post URL returns HTTP ' . (int) $page['status'] . ' after the permalink change';
		}
		if ( 'failed' === $page['state'] ) {
			return 'the published post ' . $page['detail'] . ' after the permalink change';
		}
		return '';
	}
}
