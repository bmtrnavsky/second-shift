<?php
/**
 * BT-MCP two-gate capability checks.
 *
 * Gate 1 (fail fast): coarse capability per tool from the catalog, adapted
 * from Royal's Tool_Capabilities::overrides() + infer_cap() pattern.
 * Gate 2 (in the handler): object-level current_user_can() checks, Easy idiom.
 * Neither gate is trusted alone.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Capabilities {

	/**
	 * Gate 1: coarse capability required to even attempt a tool.
	 *
	 * @param string $tool_name Tool name, e.g. 'wp_create_post'.
	 * @return string Capability string.
	 */
	public static function gate_cap( $tool_name ) {
		$catalog = bt_mcp_get_tool_catalog();
		if ( isset( $catalog[ $tool_name ]['cap'] ) ) {
			return $catalog[ $tool_name ]['cap'];
		}
		return self::infer_cap( $tool_name );
	}

	/**
	 * Fallback for tool names outside the catalog (same heuristic family as
	 * Royal's infer_cap: reads and content writes default narrow, not wide).
	 *
	 * @param string $tool_name Tool name.
	 * @return string Capability string.
	 */
	public static function infer_cap( $tool_name ) {
		if ( preg_match( '/^(wp|bt_mcp)_(get|count|list|search)_/', $tool_name ) ) {
			return 'edit_posts';
		}
		if ( preg_match( '/^wp_(create|update|delete|add|set|restore)_/', $tool_name ) ) {
			return 'edit_posts';
		}
		return 'manage_options';
	}

	/**
	 * Whether a tool is dangerous: gated behind the single admin user even
	 * when the gate-1 capability would otherwise pass.
	 *
	 * @param string $tool_name Tool name.
	 * @return bool
	 */
	public static function is_dangerous( $tool_name ) {
		$catalog = bt_mcp_get_tool_catalog();
		return ! empty( $catalog[ $tool_name ]['dangerous'] );
	}

	/**
	 * The single admin user allowed to run dangerous tools. Defaults to the
	 * connecting user; both default to whoever activated the plugin (Brad).
	 *
	 * @return int User ID (0 if unset).
	 */
	public static function admin_user_id() {
		$id = (int) get_option( 'bt_mcp_admin_user', 0 );
		if ( 0 === $id ) {
			$id = (int) get_option( 'bt_mcp_connecting_user', 0 );
		}
		return $id;
	}

	/**
	 * Gate 2 entry: enforce gate-1 cap AND the dangerous-tool admin check.
	 * Object-level checks (edit_post, edit_user, etc.) remain the handler's
	 * job — this runs before the handler loads.
	 *
	 * @param string $tool_name Tool name.
	 * @return true|WP_Error True when allowed, error otherwise.
	 */
	public static function check_call( $tool_name ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'bt_mcp_not_logged_in', 'Not authenticated.', array( 'status' => 401 ) );
		}
		$cap = self::gate_cap( $tool_name );
		if ( ! current_user_can( $cap ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Insufficient capability for this tool.', array( 'status' => 403 ) );
		}
		if ( self::is_dangerous( $tool_name ) ) {
			$admin_id = self::admin_user_id();
			if ( 0 === $admin_id || (int) get_current_user_id() !== $admin_id ) {
				return new WP_Error( 'bt_mcp_admin_only', 'This tool is restricted to the designated admin user.', array( 'status' => 403 ) );
			}
		}
		// Gate 2c: credential scope. Opt-in per Application Password (a
		// password bound to a seat in BT_MCP_Presets); an unbound password or
		// a non-REST call stays 'full', exactly as before.
		if ( class_exists( 'BT_MCP_Presets' ) ) {
			$scoped = self::scope_denial( $tool_name, BT_MCP_Presets::request_scope() );
			if ( is_wp_error( $scoped ) ) {
				return $scoped;
			}
		}
		return true;
	}

	/**
	 * Refuse a tool the request's credential scope does not cover.
	 *
	 * Scope is a ceiling on top of the capability gates, never a grant:
	 * 'read' allows catalog reads only, 'content' allows the content
	 * domains, 'full' is unrestricted. An unrecognised scope value fails
	 * closed as 'read'.
	 *
	 * @param string $tool_name Tool name.
	 * @param string $scope     Credential scope from the bound seat.
	 * @return true|WP_Error
	 */
	private static function scope_denial( $tool_name, $scope ) {
		$scope = (string) $scope;
		if ( 'full' === $scope ) {
			return true;
		}
		if ( ! in_array( $scope, array( 'read', 'content' ), true ) ) {
			$scope = 'read';
		}
		$catalog   = bt_mcp_get_tool_catalog();
		$def       = isset( $catalog[ $tool_name ] ) ? $catalog[ $tool_name ] : array();
		$writes    = ! empty( $def['writes'] );
		$dangerous = ! empty( $def['dangerous'] );
		$domain    = isset( $def['domain'] ) ? (string) $def['domain'] : '';
		$data      = array( 'status' => 403, 'scope' => $scope, 'tool' => $tool_name, 'domain' => $domain );

		if ( 'read' === $scope && ( $writes || $dangerous ) ) {
			if ( 'wp_run_ability' === $tool_name ) {
				// Per-ability scope is decided in check_call_risk() with the call args.
				return true;
			}
			return new WP_Error(
				'bt_mcp_scope_denied',
				'This credential is scoped read-only, so ' . $tool_name . ' is refused before it runs. Nothing was changed. Use a credential scoped for content or full access if the change is intended.',
				$data
			);
		}
		if ( 'content' === $scope && ( $dangerous || ! in_array( $domain, BT_MCP_Presets::CONTENT_DOMAINS, true ) ) ) {
			return new WP_Error(
				'bt_mcp_scope_denied',
				'This credential is scoped to content only, so ' . $tool_name . ' (domain ' . ( '' !== $domain ? $domain : 'unknown' ) . ') is refused before it runs. Nothing was changed. Use the full-access credential for site, user, plugin or settings work.',
				$data
			);
		}
		return true;
	}

	/**
	 * Per-call risk for tools whose risk comes from a WordPress Ability
	 * (catalog 'risk_from' => 'ability'): read, additive, destructive or
	 * unknown, from the ability's annotations on every call. '' for every
	 * other tool, and for a call that does not resolve to a visible ability.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return string
	 */
	public static function call_risk( $tool_name, $args ) {
		return BT_MCP_Risk::ability_bridged( $tool_name ) ? BT_MCP_Risk::ability_risk( (array) $args ) : '';
	}

	/**
	 * Whether this call is dangerous: the static catalog flag, or a bridged
	 * call whose ability is destructive or unknown (unknown fails closed).
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return bool
	 */
	public static function is_dangerous_call( $tool_name, $args ) {
		if ( self::is_dangerous( $tool_name ) ) {
			return true;
		}
		$risk = self::call_risk( $tool_name, $args );
		return in_array( $risk, array( 'destructive', 'unknown' ), true );
	}

	/**
	 * Per-call admin pin (spec gate 2): a destructive or unknown ability
	 * needs the designated admin user in every mode. True for every tool
	 * without per-call risk, so the static tools behave exactly as before.
	 * For a bridged call the read-only credential limit is also decided
	 * here, from the ability being run.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return true|WP_Error
	 */
	public static function check_call_risk( $tool_name, $args ) {
		if ( ! BT_MCP_Risk::ability_bridged( $tool_name ) ) {
			return true;
		}
		$risk = self::call_risk( $tool_name, $args );
		if ( class_exists( 'BT_MCP_Presets' ) && 'read' === BT_MCP_Presets::request_scope() ) {
			// One answer everywhere: a read-only credential may run only an
			// ability whose action category is read, not a label the shipped
			// category table overrides.
			$category = function_exists( 'bt_mcp_abilities_call_category' ) ? bt_mcp_abilities_call_category( $args ) : '';
			if ( 'read' !== $category ) {
				return new WP_Error(
					'bt_mcp_scope_denied',
					'This credential is scoped read-only, so ' . $tool_name . ' is refused before it runs: only an ability in the read category may run. Nothing was changed. Use a credential scoped for content or full access if the change is intended.',
					array( 'status' => 403, 'scope' => 'read', 'tool' => $tool_name, 'domain' => 'abilities' )
				);
			}
		}
		if ( ! self::is_dangerous_call( $tool_name, $args ) ) {
			return true;
		}
		$admin_id = self::admin_user_id();
		if ( 0 === $admin_id || (int) get_current_user_id() !== $admin_id ) {
			return new WP_Error( 'bt_mcp_admin_only', 'This ability is destructive or unannotated (treated as destructive), so it is restricted to the designated admin user. Nothing was run.', array( 'status' => 403, 'executed' => false, 'risk' => $risk ) );
		}
		return true;
	}

	/**
	 * Whether the prompt-injection hold applies: after outside content only
	 * risky actions wait (code, accounts, money, email, plugins and themes,
	 * settings, permanent deletes). Ordinary undoable content edits run.
	 * Unknown or bridged abilities that write count as risky.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return bool
	 */
	public static function needs_untrusted_ack( $tool_name, $args ) {
		if ( BT_MCP_Risk::ability_bridged( $tool_name ) ) {
			if ( function_exists( 'bt_mcp_abilities_call_category' ) ) {
				return 'read' !== bt_mcp_abilities_call_category( $args );
			}
			return 'read' !== self::call_risk( $tool_name, $args );
		}
		return self::risky_after_outside( $tool_name, $args );
	}

	/**
	 * Whether one native call is a risky action after outside content.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return bool
	 */
	public static function risky_after_outside( $tool, $args ) {
		$tool    = (string) $tool;
		$args    = is_array( $args ) ? $args : array();
		$catalog = bt_mcp_get_tool_catalog();
		if ( empty( $catalog[ $tool ]['writes'] ) ) {
			return false;
		}
		if ( self::permanent_delete_call( $tool, $args ) ) {
			return true;
		}
		if ( in_array( $tool, array( 'wp_create_snapshot', 'wp_send_feedback' ), true ) ) {
			return false;
		}
		if ( class_exists( 'BT_MCP_Yolo_Switches' ) ) {
			$map = BT_MCP_Yolo_Switches::map();
			if ( isset( $map[ $tool ] ) && in_array( 'content', (array) $map[ $tool ], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a delete removes data for good (no trash, or force/trash off).
	 *
	 * @param string $tool Tool.
	 * @param array  $args Call arguments.
	 * @return bool
	 */
	private static function permanent_delete_call( $tool, $args ) {
		$always = array(
			'wp_delete_user', 'wp_delete_plugin', 'wp_delete_menu', 'wp_delete_menu_item',
			'wp_delete_widget', 'wp_delete_category', 'wp_delete_tag', 'wp_delete_term',
			'wp_delete_term_meta', 'wp_delete_post_meta', 'wp_delete_revision', 'wp_delete_user_meta',
		);
		if ( in_array( $tool, $always, true ) ) {
			return true;
		}
		$force = isset( $args['force'] ) && BT_MCP_Risk::truthy( $args['force'] );
		if ( in_array( $tool, array( 'wp_delete_post', 'wp_delete_page', 'wp_delete_cpt_item', 'wp_delete_block', 'wp_delete_comment' ), true ) ) {
			if ( $force ) {
				return true;
			}
			if ( 'wp_delete_comment' === $tool && function_exists( 'get_comment' ) ) {
				$raw = isset( $args['id'] ) ? $args['id'] : ( isset( $args['comment_id'] ) ? $args['comment_id'] : 0 );
				$comment = (int) $raw > 0 ? get_comment( (int) $raw ) : null;
				if ( $comment && in_array( (string) $comment->comment_approved, array( 'trash', 'spam' ), true ) ) {
					return true;
				}
			}
			return false;
		}
		if ( 'wp_delete_media' === $tool ) {
			if ( $force ) {
				return true;
			}
			return ! ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH );
		}
		return false;
	}

	/**
	 * Autonomy mode (Smart Mode Build Spec section 3): 'safe', 'smart' (the
	 * default) or 'yolo'. A missing, empty or unknown value resolves to
	 * smart; 'yolo' counts only with an owner ack (bt_mcp_yolo_ack), so a
	 * stored value alone never turns parking off. The BT_MCP_MODE constant,
	 * when set to a valid value, wins over the option (D2).
	 *
	 * @return string 'safe', 'smart' or 'yolo'.
	 */
	public static function mode() {
		if ( defined( 'BT_MCP_MODE' ) && in_array( strtolower( (string) BT_MCP_MODE ), array( 'safe', 'smart', 'yolo' ), true ) ) {
			return strtolower( (string) BT_MCP_MODE );
		}
		$mode = get_option( 'bt_mcp_mode', 'smart' );
		$mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';
		if ( 'safe' === $mode ) {
			return 'safe';
		}
		if ( 'yolo' === $mode && self::yolo_acked() ) {
			return 'yolo';
		}
		return 'smart';
	}

	/**
	 * Whether the mode is pinned by the BT_MCP_MODE constant.
	 *
	 * @return bool
	 */
	public static function mode_locked() {
		return defined( 'BT_MCP_MODE' ) && in_array( strtolower( (string) BT_MCP_MODE ), array( 'safe', 'smart', 'yolo' ), true );
	}

	/**
	 * Whether the owner acknowledged YOLO (user id + time, written by the
	 * admin screen's confirm box).
	 *
	 * @return bool
	 */
	public static function yolo_acked() {
		$ack = get_option( 'bt_mcp_yolo_ack', array() );
		return is_array( $ack ) && ! empty( $ack['user_id'] ) && (int) $ack['user_id'] > 0 && ! empty( $ack['time'] );
	}

	/**
	 * Before-update snapshot window the gate uses. An owner-set window > 0
	 * always wins; with the stored window at 0, Smart uses 1440 minutes.
	 *
	 * @return int Minutes (0 = gate off).
	 */
	public static function effective_snapshot_window() {
		$stored = (int) get_option( 'bt_mcp_snapshot_before_update', 0 );
		if ( $stored > 0 ) {
			return $stored;
		}
		return 'smart' === self::mode() ? 1440 : 0;
	}

	/**
	 * Mode policy over the classifier verdict: a preview
	 * never parks; a stop-list hold (requires-interaction tools and the
	 * `hard` verdicts) parks in every mode, YOLO included; otherwise Safe
	 * parks catalog-dangerous calls or any rule park, Smart parks only rule
	 * parks, and YOLO runs everything else.
	 *
	 * @param string     $tool_name Tool name.
	 * @param array      $args      Call arguments.
	 * @param array|null $verdict   BT_MCP_Risk::classify() output (computed when null).
	 * @return array|false The verdict that parks (rule RI for requires-interaction, S0 for Safe's dangerous flag), or false.
	 */
	public static function parks( $tool_name, $args, $verdict = null ) {
		return self::would_park( $tool_name, $args, $verdict );
	}

	/**
	 * The verdict that would park this call under Smart, or false when Smart
	 * would let it run. Used by the overnight backup and the morning report,
	 * which ask what Smart would have done while the site is in YOLO.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return array|false
	 */
	public static function smart_park_verdict( $tool_name, $args ) {
		$verdict = BT_MCP_Risk::classify( $tool_name, $args, 'smart' );
		return self::would_park( $tool_name, $args, $verdict, 'smart' );
	}

	/**
	 * Whether Smart would have stopped this call.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return bool
	 */
	public static function smart_would_park( $tool_name, $args ) {
		return false !== self::smart_park_verdict( $tool_name, $args );
	}

	/**
	 * The mode policy in decision order.
	 *
	 * @param string     $tool_name Tool name.
	 * @param array      $args      Call arguments.
	 * @param array|null $verdict   BT_MCP_Risk::classify() output (computed when null).
	 * @param string|null $mode     Mode to decide under (null: the current mode).
	 * @return array|false
	 */
	private static function would_park( $tool_name, $args, $verdict = null, $mode = null ) {
		$mode = null === $mode ? self::mode() : (string) $mode;
		if ( null === $verdict ) {
			$verdict = BT_MCP_Risk::classify( $tool_name, $args );
		}
		if ( isset( $verdict['verdict'] ) && 'block' === $verdict['verdict'] ) {
			return $verdict;
		}
		if ( 'preview' === $verdict['rule'] ) {
			return false;
		}
		if ( BT_MCP_Risk::requires_interaction( $tool_name, $args ) ) {
			// A classifier park keeps its own rule; a run verdict parks
			// under the requires-interaction flag.
			if ( 'park' === $verdict['verdict'] ) {
				return $verdict;
			}
			return array(
				'verdict' => 'park',
				'rule'    => 'RI',
				'reason'  => 'This action needs the owner\'s approval every time, in every mode including YOLO. One approval covers this call only.',
			);
		}
		if ( 'yolo' === $mode ) {
			// A stop-list hold applies in every mode; everything else runs.
			if ( 'park' === $verdict['verdict'] && ! empty( $verdict['hard'] ) ) {
				return $verdict;
			}
			// A bridged ability's switch hold comes from its own decision.
			if ( 'park' === $verdict['verdict'] && 'Y1' === $verdict['rule'] ) {
				return $verdict;
			}
			if ( ! BT_MCP_Risk::ability_bridged( $tool_name ) ) {
				$key = class_exists( 'BT_MCP_Yolo_Switches' ) ? BT_MCP_Yolo_Switches::stopped_by( $tool_name, $args ) : '';
				if ( '' !== $key ) {
					return array(
						'verdict' => 'park',
						'rule'    => 'Y1',
						'reason'  => BT_MCP_Yolo_Switches::hold_reason( $key ),
					);
				}
			}
			return false;
		}
		if ( 'park' === $verdict['verdict'] ) {
			return $verdict;
		}
		if ( 'safe' === $mode && self::is_dangerous( $tool_name ) ) {
			return array(
				'verdict' => 'park',
				'rule'    => 'S0',
				'reason'  => 'Safe mode: every dangerous call needs approval.',
			);
		}
		return false;
	}

	/**
	 * Whether this call must carry an approval (kept for callers of the
	 * earlier API): true when the current mode parks it.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return bool
	 */
	public static function needs_approval( $tool_name, $args ) {
		return false !== self::parks( $tool_name, $args );
	}

	/**
	 * What an approval is bound to: the tool and its arguments, minus the token.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return string sha256.
	 */
	private static function binding( $tool_name, $args ) {
		unset( $args['approval_token'], $args['untrusted_ack'] );
		ksort( $args );
		return hash( 'sha256', $tool_name . '|' . wp_json_encode( $args ) );
	}

	/**
	 * Stored approvals (token hashes only), with expired rows dropped.
	 *
	 * @return array
	 */
	private static function approvals() {
		$rows = get_option( 'bt_mcp_approvals', array() );
		$keep = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && isset( $row['expires'] ) && (int) $row['expires'] > time() - DAY_IN_SECONDS ) {
				$keep[] = $row;
			}
		}
		return $keep;
	}

	/**
	 * One stored approval-token row by its hash, or null.
	 *
	 * @param string $hash SHA-256 token hash.
	 * @return array|null
	 */
	public static function approval_row( $hash ) {
		$hash = (string) $hash;
		foreach ( self::approvals() as $row ) {
			if ( isset( $row['hash'] ) && hash_equals( (string) $row['hash'], $hash ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Save approvals and verify by read-back.
	 *
	 * @param array $rows Rows.
	 * @return bool Verified.
	 */
	private static function save_approvals( $rows ) {
		$rows = array_slice( array_values( $rows ), -50 );
		$want = hash( 'sha256', (string) wp_json_encode( $rows ) );
		update_option( 'bt_mcp_approvals', $rows, false );
		return hash_equals( $want, hash( 'sha256', (string) wp_json_encode( get_option( 'bt_mcp_approvals', null ) ) ) );
	}

	/**
	 * The refusal for a call that needs approval. It never carries a token:
	 * tokens are minted only on the owner's approvals screen (issue_approval()),
	 * so the agent cannot approve its own call. The 409 names the queue row.
	 *
	 * @param string $tool_name Tool name.
	 * @param string $rule      Rule id that parked the call.
	 * @return WP_Error
	 */
	public static function approval_required( $tool_name, $rule = '' ) {
		return new WP_Error(
			'bt_mcp_approval_required',
			( 'safe' === self::mode() ? 'Safe mode is on: ' : ucfirst( self::mode() ) . ' mode: ' ) . $tool_name . ' needs approval before it acts' . ( '' !== $rule ? ' (rule ' . $rule . ')' : '' ) . '. Ask the owner to review it in wp-admin (Settings > Second Shift Approvals): they can approve it there, or issue a one-time approval_token and give it to you, after which you repeat this exact call unchanged with that approval_token. Do not invent a token. Nothing was changed.',
			array( 'status' => 409 )
		);
	}

	/**
	 * Mint a one-time token for a parked call (approvals screen only; the
	 * caller has already checked BT_MCP_Queue::can_decide()). Bound to the
	 * parking user, tool and arguments; valid 60 minutes, once. Only the
	 * hash is stored.
	 *
	 * @param int         $user_id     User the call runs as.
	 * @param string      $tool_name   Tool name.
	 * @param array       $args        Call arguments.
	 * @param string|null $binding     Precomputed binding (a held email's call), or null to derive it from args.
	 * @param string      $uuid        Application Password UUID that parked the call.
	 * @param string      $approval_id Queue row the token is for.
	 * @return array|WP_Error {approval_token, expires_at}
	 */
	public static function issue_approval( $user_id, $tool_name, $args, $binding = null, $uuid = '', $approval_id = '' ) {
		$token   = bin2hex( random_bytes( 24 ) );
		$expires = time() + HOUR_IN_SECONDS;
		$rows    = self::approvals();
		$rows[]  = array(
			'hash'        => hash( 'sha256', $token ),
			'user_id'     => (int) $user_id,
			'tool'        => (string) $tool_name,
			'binding'     => null === $binding ? self::binding( $tool_name, (array) $args ) : (string) $binding,
			'uuid'        => strtolower( trim( (string) $uuid ) ),
			'approval_id' => (string) $approval_id,
			'expires'     => $expires,
			'used'        => 0,
		);
		if ( ! self::save_approvals( $rows ) ) {
			return new WP_Error( 'bt_mcp_write_mismatch', 'The approval token could not be stored (read-back mismatch).', array( 'status' => 500 ) );
		}
		return array(
			'approval_token' => $token,
			'expires_at'     => gmdate( 'Y-m-d\TH:i:s\Z', $expires ),
		);
	}

	/**
	 * Approval check for a parked call. With no token: refuse (no token is
	 * minted here). With a token the owner issued: validate and reserve it.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @param string $rule      Rule id that parked the call (shown in the message).
	 * @param bool   $reserve   False for a read-only validity check (no claim, no write).
	 * @return string|WP_Error The reserved token hash, or a refusal.
	 */
	public static function check_approval( $tool_name, $args, $rule = '', $reserve = true ) {
		$token = isset( $args['approval_token'] ) && is_string( $args['approval_token'] ) ? strtolower( trim( $args['approval_token'] ) ) : '';
		if ( '' === $token ) {
			return self::approval_required( $tool_name, $rule );
		}
		$rows    = self::approvals();
		$invalid = new WP_Error( 'bt_mcp_approval_invalid', 'That approval_token does not match this user, tool and arguments. Only the owner can issue a token, on the approvals screen. Nothing was changed.', array( 'status' => 403 ) );
		if ( ! preg_match( '/^[0-9a-f]{48}$/', $token ) ) {
			return $invalid;
		}
		$hash = hash( 'sha256', $token );
		foreach ( $rows as $i => $row ) {
			if ( ! isset( $row['hash'] ) || ! hash_equals( (string) $row['hash'], $hash ) ) {
				continue;
			}
			if ( (int) $row['user_id'] !== (int) get_current_user_id() || $row['tool'] !== $tool_name || ! hash_equals( (string) $row['binding'], self::binding( $tool_name, $args ) ) ) {
				return $invalid;
			}
			if ( ! empty( $row['used'] ) ) {
				return new WP_Error( 'bt_mcp_approval_used', 'That approval_token was already used. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
			}
			if ( (int) $row['expires'] <= time() ) {
				return new WP_Error( 'bt_mcp_approval_expired', 'That approval_token expired. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
			}
			// The token belongs to the password that parked the call: deleting
			// that password, or using another password, voids the token.
			if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'approval_error' ) ) {
				$accounts_active = ! method_exists( 'BT_MCP_Accounts', 'has_any' ) || BT_MCP_Accounts::has_any();
				$bound           = isset( $row['uuid'] ) ? strtolower( trim( (string) $row['uuid'] ) ) : '';
				if ( $accounts_active || '' !== $bound ) {
					if ( '' === $bound ) {
						// No password was recorded on the waiting row (legacy or
						// a synthetic row): issue_token refuses these, so a token
						// may only exist if minted directly with a row id. Its row
						// status below still voids it on decline/removal/delete.
						if ( empty( $row['approval_id'] ) ) {
							return new WP_Error( 'bt_mcp_approval_invalid', 'That approval_token is for a different password, or the password that asked was deleted. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
						}
					} else {
						$now_uuid = BT_MCP_Accounts::current_uuid();
						if ( ! hash_equals( $bound, $now_uuid ) ) {
							return new WP_Error( 'bt_mcp_approval_invalid', 'That approval_token is for a different password, or the password that asked was deleted. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
						}
						$still = BT_MCP_Accounts::approval_error( array( 'user_id' => (int) $row['user_id'], 'app_password_uuid' => $bound ) );
						if ( is_wp_error( $still ) ) {
							return new WP_Error( 'bt_mcp_approval_invalid', $still->get_error_message(), array( 'status' => 403 ) );
						}
					}
				}
			}
			if ( ! $reserve ) {
				$claim = 'bt_mcp_appr_' . $hash;
				$live  = get_option( $claim, false );
				if ( false !== $live && (int) $live >= time() ) {
					return new WP_Error( 'bt_mcp_approval_used', 'That approval_token was already used. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
				}
				$waiting = self::approval_waiting_error( $row );
				if ( $waiting ) {
					return $waiting;
				}
				return $hash;
			}
			// Atomic single-use reservation. The approvals blob is a shared
			// read-modify-write: two processes can both read used=0 and both
			// "reserve" the same token. The claim key is separate and claimed
			// with add_option(), which fails when the key already exists, so
			// exactly one reserver wins even if a stale blob is replayed.
			// The claim carries the expiry so dead claims self-heal.
			$claim = 'bt_mcp_appr_' . $hash;
			$live  = get_option( $claim, false );
			if ( false !== $live && (int) $live >= time() ) {
				return new WP_Error( 'bt_mcp_approval_used', 'That approval_token was already used. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
			}
			if ( false !== $live ) {
				delete_option( $claim );
			}
			$waiting = self::approval_waiting_error( $row );
			if ( $waiting ) {
				return $waiting;
			}
			if ( ! add_option( $claim, (int) $row['expires'], '', false ) ) {
				return new WP_Error( 'bt_mcp_approval_used', 'That approval_token was already used. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
			}
			$rows[ $i ]['used'] = time();
			if ( ! self::save_approvals( $rows ) ) {
				delete_option( $claim );
				return new WP_Error( 'bt_mcp_write_mismatch', 'Safe mode could not reserve the approval (read-back mismatch). Nothing was changed.', array( 'status' => 500 ) );
			}
			return $hash;
		}
		return $invalid;
	}

	/**
	 * A token minted for a waiting call is void once that call is no longer
	 * waiting (declined, executed, expired), even if the account is re-added.
	 *
	 * @param array $row Approval token row.
	 * @return WP_Error|null
	 */
	private static function approval_waiting_error( $row ) {
		if ( empty( $row['approval_id'] ) || ! class_exists( 'BT_MCP_Queue' ) || ! method_exists( 'BT_MCP_Queue', 'get' ) ) {
			return null;
		}
		$queue_row = BT_MCP_Queue::get( (string) $row['approval_id'] );
		if ( ! $queue_row || ! in_array( (string) $queue_row['status'], array( 'pending', 'stale' ), true ) ) {
			return new WP_Error( 'bt_mcp_approval_invalid', 'That approval_token was for a waiting call that is no longer waiting. Ask the owner for a new one. Nothing was changed.', array( 'status' => 403 ) );
		}
		return null;
	}

	/**
	 * Whether the call carries a valid, unused, unexpired owner approval
	 * token for this exact user, tool and arguments. Read-only: nothing is
	 * reserved or written.
	 *
	 * @param string $tool_name Tool name.
	 * @param array  $args      Call arguments.
	 * @return bool
	 */
	public static function approval_token_valid( $tool_name, $args ) {
		return ! is_wp_error( self::check_approval( $tool_name, $args, '', false ) );
	}

	/**
	 * Burn a reserved approval (the call failed, errored, or asked for a
	 * non-final step). Single-use tokens are never re-armed: re-arming on
	 * handler errors lets a used token be replayed, so the retry needs a
	 * fresh token from the owner instead.
	 *
	 * @param string $hash Token hash from check_approval().
	 */
	public static function release_approval( $hash ) {
		$hash = (string) $hash;
		if ( '' === $hash ) {
			return;
		}
		$rows = self::approvals();
		$kept = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['hash'] ) || ! hash_equals( (string) $row['hash'], (string) $hash ) ) {
				$kept[] = $row;
			}
		}
		if ( count( $kept ) !== count( $rows ) ) {
			self::save_approvals( $kept );
		}
		delete_option( 'bt_mcp_appr_' . $hash );
	}
}
