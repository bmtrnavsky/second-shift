<?php
/**
 * BT-MCP onboarding: the adapter-missing notice and the "not reachable yet"
 * checklist.
 *
 * The plugin is only a tool catalog until the official mcp-adapter is
 * active and WordPress can authenticate the client. When any of that is
 * missing the site looks fine in wp-admin while every client config fails
 * with a 404 or a 401, which is the worst possible first-run experience.
 * This screen-level notice names the missing piece and links to the
 * one-screen connect guide (docs/connect/CONNECT-GUIDE.md).
 *
 * The notice is informational only: it never changes a setting, never
 * reveals a secret, and never prints the Application Password (the admin
 * must create and copy it themselves).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Onboarding {

	/**
	 * Public copy of the connect guide (same tree as the plugin source).
	 */
	const GUIDE_URL = 'https://github.com/bmtrnavsky/second-shift-mcp/blob/main/docs/connect/CONNECT-GUIDE.md';

	/**
	 * Screens the notice may render on: the plugin's own settings screen and
	 * the Plugins screen (where the adapter gets installed).
	 *
	 * @var string[]
	 */
	const SCREENS = array( 'settings_page_bt-mcp', 'plugins' );

	/**
	 * Hook the notice.
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Whether the MCP transport is available.
	 *
	 * mcp-adapter ships the server registry and the REST transport. Without
	 * it, register_abilities() still runs but nothing serves the three tools,
	 * so /wp-json/bt-mcp/mcp 404s. The filter exists for a host that bundles
	 * the adapter under a different class name; it is a presence probe only,
	 * never a way to skip the gate.
	 *
	 * @return bool
	 */
	public static function adapter_present() {
		$present = class_exists( 'WP\\MCP\\Core\\McpAdapter' );
		return (bool) apply_filters( 'bt_mcp_adapter_present', $present );
	}

	/**
	 * Whether the Abilities API exists (WordPress 6.9+).
	 *
	 * @return bool
	 */
	public static function abilities_present() {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Whether Application Passwords can authenticate over this site.
	 *
	 * @return bool
	 */
	public static function app_passwords_available() {
		if ( ! function_exists( 'wp_is_application_passwords_available' ) ) {
			return true; // Older core: the transport check still applies.
		}
		return (bool) wp_is_application_passwords_available();
	}

	/**
	 * Whether pretty permalinks are on. REST routes work either way, but the
	 * guide's URLs (and every client config) assume /wp-json/.
	 *
	 * @return bool
	 */
	public static function permalinks_pretty() {
		return '' !== (string) get_option( 'permalink_structure', '' );
	}

	/**
	 * The endpoint a client should be configured with.
	 *
	 * @return string
	 */
	public static function endpoint_url() {
		return untrailingslashit( rest_url( 'bt-mcp/mcp' ) );
	}

	/**
	 * Every unmet requirement, in the order the owner should fix them.
	 *
	 * Each entry: code => array( 'label', 'detail', 'fix' ). An empty array
	 * means the server is reachable and only the client config is left.
	 *
	 * @return array<string,array{label:string,detail:string,fix:string}>
	 */
	public static function missing() {
		$missing = array();

		if ( ! self::abilities_present() ) {
			$missing['abilities'] = array(
				'label'  => 'WordPress is older than 6.9',
				'detail' => 'The Abilities API (wp_register_ability) is missing, so the three MCP tools cannot be registered.',
				'fix'    => 'Update WordPress to 6.9 or newer.',
			);
		}

		if ( ! self::adapter_present() ) {
			$missing['adapter'] = array(
				'label'  => 'The MCP Adapter plugin is not active',
				'detail' => 'Without it there is no server and no transport: /wp-json/bt-mcp/mcp returns 404 and every client fails to connect.',
				'fix'    => 'Install and activate "MCP Adapter" (WordPress/mcp-adapter) from the Plugins screen.',
			);
		}

		if ( ! self::permalinks_pretty() ) {
			$missing['permalinks'] = array(
				'label'  => 'Permalinks are set to Plain',
				'detail' => 'REST routes still resolve, but the /wp-json/ URL in the connect guide and most clients assume pretty permalinks.',
				'fix'    => 'Settings > Permalinks: choose Post name (or any non-Plain option).',
			);
		}

		if ( ! self::app_passwords_available() ) {
			$missing['app_passwords'] = array(
				'label'  => 'Application Passwords are unavailable',
				'detail' => 'Second Shift MCP accepts only Application Password authentication. Core disables them when HTTPS is missing or a filter turns them off.',
				'fix'    => 'Serve the site over HTTPS and remove any filter that disables application passwords.',
			);
		}

		$has_account = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::has_any() : ( (int) get_option( 'bt_mcp_connecting_user', 0 ) > 0 );
		if ( ! $has_account ) {
			$missing['connecting_user'] = array(
				'label'  => 'No connecting user is pinned',
				'detail' => 'The transport gate fails closed: with no pinned user every request is denied with bt_mcp_no_connecting_user.',
				'fix'    => 'Settings > Second Shift MCP: set the connecting user (and the designated admin for dangerous tools).',
			);
		}

		return $missing;
	}

	/**
	 * One-line summary for the notice heading.
	 *
	 * @param array $missing Result of missing().
	 * @return string
	 */
	public static function summary( $missing ) {
		$count = is_array( $missing ) ? count( $missing ) : 0;
		if ( 0 === $count ) {
			return '';
		}
		return 1 === $count
			? 'Second Shift MCP is not reachable yet: one setup step is missing.'
			: 'Second Shift MCP is not reachable yet: ' . $count . ' setup steps are missing.';
	}

	/**
	 * Markup for the notice. Split from render_notice() so the text can be
	 * unit-tested without an admin screen.
	 *
	 * @return string Empty when nothing is missing.
	 */
	public static function notice_html() {
		$missing = self::missing();
		$summary = self::summary( $missing );
		if ( '' === $summary ) {
			return '';
		}
		$html  = '<div class="notice notice-error bt-mcp-onboarding-notice"><p><strong>' . esc_html( $summary ) . '</strong></p><ul style="list-style:disc;margin-left:1.5em">';
		foreach ( $missing as $item ) {
			$html .= '<li><strong>' . esc_html( $item['label'] ) . '</strong> ' . esc_html( $item['detail'] ) . ' <em>' . esc_html( $item['fix'] ) . '</em></li>';
		}
		$html .= '</ul><p><a href="' . esc_url( admin_url( 'options-general.php?page=bt-mcp' ) ) . '">Open Second Shift MCP settings</a> &middot; <a href="' . esc_url( self::GUIDE_URL ) . '" target="_blank" rel="noopener noreferrer">One-screen connect guide</a> &middot; endpoint: <code>' . esc_html( self::endpoint_url() ) . '</code></p></div>';
		return $html;
	}

	/**
	 * admin_notices callback: only for owners, only on the two screens that
	 * matter, and never on a network admin screen it cannot fix.
	 */
	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && isset( $screen->id ) && ! in_array( (string) $screen->id, self::SCREENS, true ) ) {
			return;
		}
		$html = self::notice_html();
		if ( '' !== $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html()/esc_url() above.
		}
	}
}
