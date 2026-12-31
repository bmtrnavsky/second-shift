<?php
/**
 * BT-MCP server wiring on top of the official mcp-adapter (0.7.1+).
 *
 * The adapter owns transport/session/wire; we own three abilities and pass
 * exactly those three to create_server on our own route,
 * /wp-json/bt-mcp/mcp. The 179-tool catalog NEVER hits the wire.
 *
 * Exposure (Opus M-2 / A-1, A-2): the server is created on
 * `mcp_adapter_init` (the adapter refuses servers created anywhere else),
 * and the three abilities carry meta.mcp.public = false, so they are NOT
 * listed or executable through the adapter's default server or any other
 * server that runs "any public ability" (e.g. Rank Math's OAuth server).
 * An explicitly listed tool on our own server does not need the flag.
 *
 * Auth (Opus M-1): Application Passwords only. A cookie session or an
 * OAuth bearer that sets the current user is refused; optionally a single
 * Application Password UUID is pinned. No OAuth, no /.well-known routes, no
 * token tables.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Server {

	const SERVER_ID       = 'bt-mcp-personal';
	const ROUTE_NAMESPACE = 'bt-mcp';
	const ROUTE           = 'mcp';
	const ABILITIES       = array( 'bt-mcp/search-tools', 'bt-mcp/get-tool-info', 'bt-mcp/execute-tool' );
	const DENY_LOG_CAP    = 30;
	const DENY_LOG_WINDOW = 600;
	const DENY_AUDIT_TOOL = 'bt-mcp/transport';
	const DENY_CODES      = array(
		'bt_mcp_not_logged_in',
		'bt_mcp_no_connecting_user',
		'bt_mcp_wrong_user',
		'bt_mcp_app_password_required',
		'bt_mcp_wrong_credential',
	);

	/**
	 * Denial codes already audited in this request (one row per code per
	 * request: the gate runs several times per MCP call).
	 *
	 * @var array<string,bool>
	 */
	private static $denials_logged = array();

	/**
	 * Result of the last create_server() call: true, or the WP_Error code.
	 *
	 * @var true|string|null
	 */
	private static $server_status = null;

	/**
	 * Boot: register abilities, then create the adapter server on the
	 * adapter's own init action.
	 */
	public static function init() {
		if ( class_exists( 'BT_MCP_Ability_Owner' ) ) {
			BT_MCP_Ability_Owner::watch();
		}
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_categories' ) );
		add_action( 'mcp_adapter_init', array( __CLASS__, 'create_server' ) );
		add_action( 'bt_mcp_prune_audit_twice_daily', array( 'BT_MCP_Audit', 'prune' ) );
		add_action( 'bt_mcp_prune_audit_twice_daily', array( 'BT_MCP_Undo', 'prune' ) );
		add_action( 'bt_mcp_prune_audit_twice_daily', array( 'BT_MCP_Queue', 'sweep' ) );
		add_action( BT_MCP_Queue::DIGEST_HOOK, array( 'BT_MCP_Queue', 'send_digest' ) );
		if ( ! wp_next_scheduled( 'bt_mcp_prune_audit_twice_daily' ) ) {
			wp_schedule_event( time(), 'twicedaily', 'bt_mcp_prune_audit_twice_daily' );
		}
		// Morning report at the next local 07:00; send_digest reschedules it
		// as a single event so DST does not move the send time.
		if ( ! wp_next_scheduled( BT_MCP_Queue::DIGEST_HOOK ) ) {
			wp_schedule_single_event( BT_MCP_Queue::next_digest_time(), BT_MCP_Queue::DIGEST_HOOK );
		}
	}

	/**
	 * Transport gate: authenticated by an Application Password, AND the
	 * designated connecting user, AND (when pinned) that exact credential.
	 * Every denial is audit-logged, rate-limited (Opus A-5).
	 *
	 * @param WP_REST_Request|mixed $request Request when called by the adapter transport.
	 * @return bool|WP_Error
	 */
	public static function transport_check( $request = null ) {
		if ( ! is_user_logged_in() ) {
			return self::deny( 'bt_mcp_not_logged_in', 'Authentication required (use an Application Password).', 401, $request );
		}
		$uid      = (int) get_current_user_id();
		$accounts = class_exists( 'BT_MCP_Accounts' );
		if ( $accounts ) {
			$list = BT_MCP_Accounts::all();
			if ( ! $list ) {
				return self::deny( 'bt_mcp_no_connecting_user', 'No WordPress account is allowed to connect. Add one under Settings > Second Shift.', 403, $request );
			}
			if ( null === BT_MCP_Accounts::entry_for_user( $uid ) ) {
				return self::deny( 'bt_mcp_wrong_user', 'This MCP server is not allowed to accept this WordPress account.', 403, $request );
			}
		} else {
			$pinned = (int) get_option( 'bt_mcp_connecting_user', 0 );
			if ( $pinned <= 0 ) {
				// Fail closed: no pinned identity means nobody is allowed (N-37a).
				return self::deny( 'bt_mcp_no_connecting_user', 'No connecting user is pinned. Set one under Settings > Second Shift MCP.', 403, $request );
			}
			if ( $uid !== $pinned ) {
				return self::deny( 'bt_mcp_wrong_user', 'This MCP server is pinned to its designated connecting user.', 403, $request );
			}
		}
		// M-1: only an Application Password may authenticate. A cookie+nonce
		// session or an OAuth bearer (e.g. Rank Math's mcp-oauth server) sets
		// the current user without one and is refused here. Without the core
		// function (WP < 5.7) there is no way to tell, so it fails closed.
		$uuid = function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null;
		if ( ! is_string( $uuid ) || '' === $uuid ) {
			return self::deny( 'bt_mcp_app_password_required', 'Second Shift MCP accepts only Application Password authentication (no cookie session, no OAuth token).', 401, $request );
		}
		if ( $accounts ) {
			$allowed = BT_MCP_Accounts::can_connect( $uid, $uuid );
			if ( is_wp_error( $allowed ) ) {
				return self::deny( $allowed->get_error_code(), $allowed->get_error_message(), 403, $request );
			}
			return true;
		}
		$pinned_uuid = strtolower( trim( (string) get_option( 'bt_mcp_app_password_uuid', '' ) ) );
		if ( '' !== $pinned_uuid && ! hash_equals( $pinned_uuid, strtolower( $uuid ) ) ) {
			return self::deny( 'bt_mcp_wrong_credential', 'This MCP server is pinned to one specific Application Password.', 403, $request );
		}
		return true;
	}

	/**
	 * Build a denial and audit it.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @param mixed  $request Request, if any.
	 * @return WP_Error
	 */
	private static function deny( $code, $message, $status, $request = null ) {
		self::audit_denial( $code, $request );
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}

	/**
	 * Write one audit row for a transport denial: once per code per request,
	 * and at most DENY_LOG_CAP rows per code per DENY_LOG_WINDOW seconds, so
	 * an unauthenticated flood cannot grow the table without bound.
	 *
	 * @param string $code    Denial code.
	 * @param mixed  $request Request, if any.
	 * @return bool Whether a row was written.
	 */
	public static function audit_denial( $code, $request = null ) {
		$code = (string) $code;
		if ( isset( self::$denials_logged[ $code ] ) || ! class_exists( 'BT_MCP_Audit' ) ) {
			return false;
		}
		self::$denials_logged[ $code ] = true;
		$key = self::deny_rate_key( $code );
		$n   = (int) get_transient( $key );
		if ( $n >= self::DENY_LOG_CAP ) {
			return false;
		}
		set_transient( $key, $n + 1, self::DENY_LOG_WINDOW );
		$args = array();
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) ) {
			$args['route'] = (string) $request->get_route();
		}
		BT_MCP_Audit::log( self::DENY_AUDIT_TOOL, $args, 'denied', $code );
		return true;
	}

	/**
	 * Transient key for one transport denial code's rate-limit counter.
	 *
	 * @param string $code Denial code.
	 * @return string
	 */
	public static function deny_rate_key( $code ) {
		return 'bt_mcp_deny_rl_' . substr( md5( (string) $code ), 0, 12 );
	}

	/**
	 * Forget the per-request denial dedupe (long-running processes, tests).
	 */
	public static function reset_request_state() {
		self::$denials_logged = array();
	}

	/**
	 * Register the bt-mcp ability category (required before abilities use it).
	 */
	public static function register_categories() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			'bt-mcp',
			array(
				'label'       => 'Second Shift MCP',
				'description' => 'Personal MCP tool catalog: search, inspect, and execute tools.',
			)
		);
	}

	/**
	 * Ability meta: NOT public. The adapter's default server and any
	 * "execute any public ability" server (Rank Math OAuth) skip abilities
	 * whose meta.mcp.public is false; our own server lists them explicitly.
	 *
	 * @return array
	 */
	public static function ability_meta( $annotations = array() ) {
		return array(
			'mcp'         => array(
				'public' => false,
				'type'   => 'tool',
			),
			'annotations' => $annotations,
		);
	}

	/**
	 * Register the three meta abilities with core (Abilities API).
	 * Signatures follow WP 6.8+ wp_register_ability(); no-op if unavailable.
	 */
	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		wp_register_ability(
			'bt-mcp/search-tools',
			array(
				'label'               => 'Search Second Shift MCP tools',
				'description'         => 'Search the 179-tool catalog by keyword and/or domain. Dangerous tools are hidden unless include_dangerous is true. A keyword search also returns matching WordPress Abilities from any plugin (abilities: name, via wp_run_ability, risk).',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'q'                  => array( 'type' => 'string', 'description' => 'Keyword filter.' ),
						'domain'             => array( 'type' => 'string', 'description' => 'Domain filter, e.g. posts, media, taxonomy, appearance.' ),
						'include_dangerous'  => array( 'type' => 'boolean', 'description' => 'Include admin-gated dangerous tools.' ),
					),
				),
				'execute_callback'    => array( 'BT_MCP_Registry', 'search_tools' ),
				'permission_callback' => array( __CLASS__, 'meta_permission' ),
				'category'            => 'bt-mcp',
				'meta'                => self::ability_meta( array( 'readOnlyHint' => true ) ),
			)
		);
		wp_register_ability(
			'bt-mcp/get-tool-info',
			array(
				'label'               => 'Get Second Shift MCP tool info',
				'description'         => 'Full definition, capability, danger flag, borrow source, and port status for one catalog tool.',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'name' => array( 'type' => 'string', 'description' => 'Tool name, e.g. wp_create_post.' ),
						'arguments' => array( 'type' => 'object', 'description' => 'Optional call arguments: adds gating.would_park and gating.rule for this exact call.' ),
					),
					'required'   => array( 'name' ),
				),
				'execute_callback'    => array( 'BT_MCP_Registry', 'get_tool_info' ),
				'permission_callback' => array( __CLASS__, 'meta_permission' ),
				'category'            => 'bt-mcp',
				'meta'                => self::ability_meta( array( 'readOnlyHint' => true ) ),
			)
		);
		wp_register_ability(
			'bt-mcp/execute-tool',
			array(
				'label'               => 'Execute Second Shift MCP tool',
				'description'         => 'Run one catalog tool by name. Enforces the tool capability plus the admin-user gate for dangerous tools. Smart mode (default) runs everything except the truly destructive calls, which park for the owner and return 202 bt_mcp_approval_pending at once (do not retry; poll wp_get_approval). Every write is audit-logged before it runs and its before-state is saved (undo_id); transport denials are logged too, rate-limited.',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'name'      => array( 'type' => 'string', 'description' => 'Tool name, e.g. wp_count_posts. "tool" is accepted as an alias.' ),
						'tool'      => array( 'type' => 'string', 'description' => 'Alias for name.' ),
						'arguments' => array( 'type' => array( 'object', 'string' ), 'description' => 'Tool arguments as an object, or a JSON object string. Arguments may also be sent as top-level keys next to name; both shapes are accepted.' ),
					),
					'required'   => array(),
				),
				'execute_callback'    => array( 'BT_MCP_Registry', 'execute_tool' ),
				'permission_callback' => array( __CLASS__, 'execute_permission' ),
				'category'            => 'bt-mcp',
				'meta'                => self::ability_meta( array( 'destructiveHint' => true ) ),
			)
		);
	}

	/**
	 * Meta tools: any authenticated connecting user may discover.
	 *
	 * @return bool|WP_Error
	 */
	public static function meta_permission() {
		return self::transport_check();
	}

	/**
	 * Execute gate: transport check only — per-tool caps run inside
	 * execute_tool (gate 2) so denials are audit-logged with the tool name.
	 *
	 * @return bool|WP_Error
	 */
	public static function execute_permission() {
		return self::transport_check();
	}

	/**
	 * Create the adapter server exposing exactly the 3 meta abilities on
	 * /wp-json/bt-mcp/mcp. Hooked to `mcp_adapter_init`, the only point at
	 * which mcp-adapter 0.7.1 accepts a new server.
	 *
	 * @param object|null $adapter McpAdapter instance passed by the action.
	 * @return true|WP_Error
	 */
	public static function create_server( $adapter = null ) {
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'create_server' ) ) {
			if ( ! class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ) {
				self::$server_status = 'bt_mcp_no_adapter';
				return new WP_Error( 'bt_mcp_no_adapter', 'mcp-adapter is not active.' );
			}
			$adapter = WP\MCP\Core\McpAdapter::instance();
		}
		if ( method_exists( $adapter, 'get_server' ) && null !== $adapter->get_server( self::SERVER_ID ) ) {
			self::$server_status = true;
			return true;
		}
		$result = $adapter->create_server(
			self::SERVER_ID,
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			'Second Shift MCP',
			'Second Shift on-demand MCP toolset (3 meta tools; 179-tool catalog behind execute).',
			BT_MCP_VERSION,
			array( 'WP\\MCP\\Transport\\HttpTransport' ),
			'WP\\MCP\\Infrastructure\\ErrorHandling\\ErrorLogMcpErrorHandler',
			'WP\\MCP\\Infrastructure\\Observability\\NullMcpObservabilityHandler',
			self::ABILITIES,
			array(),
			array(),
			array( __CLASS__, 'transport_check' )
		);
		if ( is_wp_error( $result ) ) {
			self::$server_status = (string) $result->get_error_code();
			// Never silent: a missing server must reach the PHP log even with WP_DEBUG off (A-1).
			error_log( 'Second Shift MCP: create_server failed: ' . $result->get_error_code() . ' ' . $result->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return $result;
		}
		self::$server_status = true;
		return true;
	}

	/**
	 * Last create_server() outcome, for the admin preflight.
	 *
	 * @return true|string|null
	 */
	public static function server_status() {
		return self::$server_status;
	}
}
