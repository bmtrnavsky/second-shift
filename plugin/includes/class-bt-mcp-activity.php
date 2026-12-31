<?php
/**
 * Activity list and the owner's one-click undo.
 *
 * The Activity tab shows what the agent ran, what was rolled back and
 * what is still waiting. A change can be put back in one click when the
 * ledger row has an after-change fingerprint and the item still matches
 * it; the undo runs the same site check as a change made by the agent.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Activity {

	const ACTION = 'bt_mcp_activity_undo';

	/**
	 * Hook the one-click undo handler.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
	}

	/**
	 * Tools whose change the Activity tab can put back in one click.
	 *
	 * @return string[]
	 */
	public static function undoable_tools() {
		return array(
			'wp_activate_plugin',
			'wp_deactivate_plugin',
			'wp_switch_theme',
			'wp_install_theme',
			'wp_activate_snippet',
			'wp_deactivate_snippet',
			'wp_update_template',
			'wp_update_global_styles',
			'wp_update_custom_css',
			'wp_update_theme_mod',
			'wp_delete_theme_mod',
			'wp_update_permalink_structure',
			'wp_update_site_settings',
			'wp_run_ability',
		);
	}

	/**
	 * Abilities callable via wp_run_ability that really have one-click undo.
	 *
	 * @return string[]
	 */
	public static function undoable_abilities() {
		return array(
			'wpcode/set-snippet-status',
			'woocommerce/settings-update',
		);
	}

	/**
	 * Whether a specific tool call (including wp_run_ability's target ability)
	 * has one-click undo on the Activity tab.
	 *
	 * @param string     $tool Tool name.
	 * @param array|null $args Call arguments when available.
	 * @return bool
	 */
	public static function is_undoable_call( $tool, $args = null ) {
		$tool = (string) $tool;
		if ( ! in_array( $tool, self::undoable_tools(), true ) ) {
			return false;
		}
		if ( 'wp_run_ability' === $tool ) {
			$ability = is_array( $args ) && isset( $args['ability'] ) && is_string( $args['ability'] ) ? $args['ability'] : '';
			return in_array( $ability, self::undoable_abilities(), true );
		}
		return true;
	}

	/**
	 * Rows for the Activity tab, newest first, filtered by state.
	 *
	 * @param string $filter    all, done, rolled_back or waiting.
	 * @param int    $limit     Maximum rows.
	 * @param int    $only_user When > 0, only this account's rows.
	 * @return array
	 */
	public static function rows( $filter = 'all', $limit = 60, $only_user = 0 ) {
		$only_user = (int) $only_user;
		$out       = array();
		if ( 'all' === $filter || 'waiting' === $filter ) {
			foreach ( BT_MCP_Queue::pending() as $row ) {
				if ( $only_user > 0 && (int) $row['user_id'] !== $only_user ) {
					continue;
				}
				$out[] = self::waiting_row( $row );
			}
		}
		if ( 'waiting' !== $filter ) {
			$audit = $only_user > 0
				? BT_MCP_Audit::query( array( 'user_id' => $only_user ), max( 120, (int) $limit ) )
				: BT_MCP_Audit::recent( max( 120, (int) $limit ) );
			foreach ( $audit as $row ) {
				$item = self::audit_row( $row );
				if ( null !== $item ) {
					$out[] = $item;
				}
			}
		}
		if ( in_array( $filter, array( 'done', 'rolled_back' ), true ) ) {
			$out = array_values( array_filter( $out, static function ( $r ) use ( $filter ) {
				return $r['state_key'] === $filter;
			} ) );
		}
		usort( $out, static function ( $a, $b ) {
			return $b['sort'] <=> $a['sort'];
		} );
		return array_slice( $out, 0, max( 1, (int) $limit ) );
	}

	/**
	 * Plain account label for a row.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function account_label( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return __( 'Second Shift', 'bt-mcp' );
		}
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'user_label' ) ) {
			return BT_MCP_Accounts::user_label( $user_id );
		}
		return sprintf( __( 'user #%d', 'bt-mcp' ), $user_id );
	}

	/**
	 * One waiting row from the approval queue.
	 *
	 * @param array $row Queue row.
	 * @return array
	 */
	private static function waiting_row( $row ) {
		$is_email = isset( $row['type'] ) && 'email' === $row['type'];
		$created  = (string) $row['created_at'];
		return array(
			'state'     => __( 'Waiting', 'bt-mcp' ),
			'state_key' => 'waiting',
			'time'      => self::site_time( $created, true ),
			'sort'      => (int) strtotime( $created . ' UTC' ),
			'what'      => $is_email ? __( 'Waiting to send an email', 'bt-mcp' ) : self::what( (string) $row['tool_name'] ),
			'more'      => (string) $row['reason'],
			'account'   => self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ),
			'undo'      => __( 'Not run yet', 'bt-mcp' ),
			'undo_id'   => 0,
			'tool'      => (string) $row['tool_name'],
		);
	}

	/**
	 * One audit row turned into an Activity row, or null for internal rows.
	 *
	 * @param array $row Audit row.
	 * @return array|null
	 */
	private static function audit_row( $row ) {
		$tool = (string) $row['tool_name'];
		if ( '' === $tool || 0 === strpos( $tool, 'bt-mcp/' ) || 'attempt' === (string) $row['result'] ) {
			return null;
		}
		$detail  = (string) $row['detail'];
		$snippet = false !== strpos( $detail, 'bt_mcp_snippet_health_failed' );
		$flipped = false !== strpos( $detail, 'still_broken=1' ) || false !== strpos( $detail, 'rolled_back=0' ) || false !== strpos( $detail, 'restore_failed=1' );
		$unverified = false !== strpos( $detail, 'recheck_unverified=1' ) || false !== strpos( $detail, 'could not be checked again' );
		$skipped = 'error' === (string) $row['result'] && ( false !== strpos( $detail, 'bt_mcp_site_unchecked' ) || false !== strpos( $detail, 'bt_mcp_site_unhealthy' ) || false !== strpos( $detail, 'bt_mcp_snippet_site_unknown' ) );
		if ( $skipped ) {
			return array(
				'state'     => __( 'Not run', 'bt-mcp' ),
				'state_key' => 'failed',
				'time'      => self::site_time( (string) $row['logged_at'], false ),
				'sort'      => self::stored_local_ts( (string) $row['logged_at'] ),
				'what'      => self::what( $tool ),
				'more'      => (string) $row['target'],
				'account'   => self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ),
				'undo'      => __( 'Nothing was changed', 'bt-mcp' ),
				'undo_id'   => 0,
				'tool'      => $tool,
				'noop'      => true,
			);
		}
		$rolled  = 'error' === (string) $row['result'] && ! $flipped && (
			false !== strpos( $detail, 'bt_mcp_change_reverted' )
			|| false !== strpos( $detail, 'bt_mcp_update_rolled_back' )
			|| $snippet
		);
		$failed = 'error' === (string) $row['result'] && ! $rolled && ( $snippet || $flipped );
		if ( 'ok' !== (string) $row['result'] && ! $rolled && ! $failed ) {
			return null;
		}
		$state          = $rolled ? __( 'Rolled back', 'bt-mcp' ) : ( $failed ? __( 'Needs a look', 'bt-mcp' ) : __( 'Done', 'bt-mcp' ) );
		$state_key      = $rolled ? 'rolled_back' : ( $failed ? 'failed' : 'done' );
		$more           = (string) $row['target'];
		$health_unknown = 'ok' === (string) $row['result'] && false !== strpos( $detail, 'health=unknown' );
		if ( $health_unknown ) {
			$state     = __( 'Unverified', 'bt-mcp' );
			$state_key = 'unverified';
			$note      = __( 'Site could not be checked', 'bt-mcp' );
			$more      = '' !== trim( $more ) ? $more . ' · ' . $note : $note;
		}
		$item = array(
			'state'     => $state,
			'state_key' => $state_key,
			'time'      => self::site_time( (string) $row['logged_at'], false ),
			'sort'      => self::stored_local_ts( (string) $row['logged_at'] ),
			'what'      => self::what( $tool ),
			'more'      => $more,
			'account'   => self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ),
			'undo'      => $rolled ? ( $unverified ? __( 'Check the site in a browser', 'bt-mcp' ) : __( 'Already fixed', 'bt-mcp' ) ) : ( $failed ? __( 'Fix it by hand', 'bt-mcp' ) : self::undo_note( $tool ) ),
			'undo_id'   => 0,
			'tool'      => $tool,
			'noop'      => false !== strpos( $detail, 'no_change=1' ),
		);
		if ( $rolled || $failed ) {
			return $item;
		}
		if ( preg_match( '/\bundo=(\d+)/', (string) $row['detail'], $m ) ) {
			$undo = BT_MCP_Undo::row( (int) $m[1] );
			if ( $undo ) {
				$item = self::with_undo( $item, $undo );
			}
		}
		return $item;
	}

	/**
	 * Fill undo fields from the ledger row.
	 *
	 * @param array $item Activity row.
	 * @param array $undo Ledger row.
	 * @return array
	 */
	private static function with_undo( $item, $undo ) {
		if ( 'undone' === (string) $undo['status'] ) {
			$item['state']     = __( 'Undone', 'bt-mcp' );
			$item['state_key'] = 'undone';
			$item['undo']      = __( 'Put back', 'bt-mcp' );
			return $item;
		}
		$tool = (string) $undo['tool_name'];
		if ( in_array( $tool, self::undoable_tools(), true ) && '' !== (string) $undo['after_sha'] ) {
			$state = json_decode( (string) $undo['state'], true );
			if ( is_array( $state ) && ! self::has_redacted( $state ) && null !== self::recipe_for( $tool, $state ) ) {
				$item['undo_id'] = (int) $undo['id'];
				$item['undo']    = '';
				return $item;
			}
		}
		$hint = self::hint_text( $undo );
		if ( self::revision_domain( $tool ) ) {
			$item['undo'] = self::undo_note( $tool );
		} elseif ( '' !== $hint ) {
			$item['undo'] = $hint;
		}
		return $item;
	}

	/**
	 * Whether saved state carries a masked secret, so it must not be
	 * written back as if it were the real value.
	 *
	 * @param mixed $state State.
	 * @return bool
	 */
	private static function has_redacted( $state ) {
		$json = wp_json_encode( $state );
		return false !== strpos( (string) $json, BT_MCP_Undo::MASK );
	}

	/**
	 * Short manual note from the ledger restore hint.
	 *
	 * @param array $undo Ledger row.
	 * @return string
	 */
	private static function hint_text( $undo ) {
		$hint = json_decode( (string) $undo['restore_hint'], true );
		if ( ! is_array( $hint ) ) {
			return __( "Can't be undone here", 'bt-mcp' );
		}
		if ( isset( $hint['note'] ) && '' !== (string) $hint['note'] ) {
			// Rule codes belong to Advanced, not the Activity list.
			$note = trim( (string) preg_replace( '/\s*\([A-Z]\d+\)/', '', (string) $hint['note'] ) );
			if ( 'wp_update_user' === (string) $undo['tool_name'] && false !== stripos( $note, 'deleted user' ) ) {
				return __( 'Passwords are never captured. Put the old profile fields or role back under Users.', 'bt-mcp' );
			}
			return $note;
		}
		$tool = isset( $hint['tool'] ) ? (string) $hint['tool'] : '';
		if ( 'wp_switch_theme' === $tool ) {
			return __( 'Switch back under Appearance → Themes.', 'bt-mcp' );
		}
		if ( in_array( $tool, array( 'wp_activate_plugin', 'wp_deactivate_plugin' ), true ) ) {
			return __( 'Turn it on or off under Plugins.', 'bt-mcp' );
		}
		if ( 'wp_update_permalink_structure' === $tool ) {
			return __( 'Put the permalink settings back under Settings → Permalinks.', 'bt-mcp' );
		}
		if ( 'wp_update_site_settings' === $tool ) {
			$names = array();
			if ( isset( $hint['args'] ) && is_array( $hint['args'] ) ) {
				if ( isset( $hint['args']['settings'] ) && is_array( $hint['args']['settings'] ) ) {
					$names = array_map( 'strval', array_keys( $hint['args']['settings'] ) );
				} elseif ( isset( $hint['args']['structure'] ) ) {
					$names = array( 'permalink structure', 'category base', 'tag base' );
				}
			}
			if ( $names ) {
				return sprintf( __( 'Put these back on the Settings screen: %s.', 'bt-mcp' ), implode( ', ', $names ) );
			}
			return __( 'Put the saved settings back on the Settings screen.', 'bt-mcp' );
		}
		return __( 'Undo by hand', 'bt-mcp' );
	}

	/**
	 * UTC timestamp for a stored site-local MySQL datetime.
	 *
	 * @param string $local Site-local datetime.
	 * @return int
	 */
	private static function stored_local_ts( $local ) {
		$ts = strtotime( (string) $local . ' ' . wp_timezone_string() );
		return false === $ts ? (int) strtotime( (string) $local ) : (int) $ts;
	}

	/**
	 * Whether a tool writes a post or page, whose changes recover through
	 * WordPress revisions.
	 *
	 * @param string $tool Tool.
	 * @return bool
	 */
	private static function revision_domain( $tool ) {
		$catalog = bt_mcp_get_tool_catalog();
		$domain  = isset( $catalog[ $tool ]['domain'] ) ? (string) $catalog[ $tool ]['domain'] : '';
		return in_array( $domain, array( 'posts', 'pages' ), true );
	}

	/**
	 * Where a row without one-click undo points the owner.
	 *
	 * @param string $tool Tool.
	 * @return string
	 */
	private static function undo_note( $tool ) {
		if ( self::revision_domain( $tool ) ) {
			return __( 'See post revisions', 'bt-mcp' );
		}
		return __( "Can't be undone here", 'bt-mcp' );
	}

	/**
	 * Plain action text for a tool.
	 *
	 * @param string $tool Tool.
	 * @return string
	 */
	public static function what( $tool ) {
		$labels = array(
			'wp_run_ability'          => __( 'Used an action from another plugin', 'bt-mcp' ),
			'wp_activate_plugin'      => __( 'Turned on a plugin', 'bt-mcp' ),
			'wp_deactivate_plugin'    => __( 'Turned off a plugin', 'bt-mcp' ),
			'wp_switch_theme'         => __( 'Switched the theme', 'bt-mcp' ),
			'wp_install_theme'        => __( 'Installed a theme', 'bt-mcp' ),
			'wp_activate_snippet'     => __( 'Turned on a snippet', 'bt-mcp' ),
			'wp_deactivate_snippet'   => __( 'Turned off a snippet', 'bt-mcp' ),
			'wp_create_snapshot'      => __( 'Backed up the site', 'bt-mcp' ),
			'wp_update_template'      => __( 'Changed a template', 'bt-mcp' ),
			'wp_update_global_styles' => __( 'Changed the global styles', 'bt-mcp' ),
			'wp_update_custom_css'    => __( 'Changed the Additional CSS', 'bt-mcp' ),
			'wp_update_site_settings' => __( 'Changed site settings', 'bt-mcp' ),
			'wp_update_permalink_structure' => __( 'Changed the permalinks', 'bt-mcp' ),
		);
		if ( isset( $labels[ $tool ] ) ) {
			return $labels[ $tool ];
		}
		$plain = preg_replace( '/^wp_/', '', (string) $tool );
		return ucfirst( str_replace( '_', ' ', (string) $plain ) );
	}

	/**
	 * Site-time display for a stored timestamp.
	 *
	 * @param string $stored Stored timestamp (local for audit, UTC for the queue).
	 * @param bool   $is_utc Whether the stored value is UTC.
	 * @return string
	 */
	private static function site_time( $stored, $is_utc ) {
		$local = $is_utc ? get_date_from_gmt( (string) $stored ) : (string) $stored;
		$ts    = strtotime( $local );
		if ( false === $ts ) {
			return (string) $stored;
		}
		$today = current_time( 'Y-m-d' );
		$is_today = 0 === strpos( $local, $today );
		return date( $is_today ? 'g:i A' : 'M j, g:i A', $ts );
	}

	/**
	 * Args that re-read the same item, rebuilt from the saved before-state.
	 *
	 * @param string $tool  Tool.
	 * @param array  $state Saved state.
	 * @return array|null
	 */
	private static function args_for( $tool, $state ) {
		switch ( $tool ) {
			case 'wp_activate_plugin':
			case 'wp_deactivate_plugin':
				return isset( $state['plugin'] ) ? array( 'plugin' => (string) $state['plugin'] ) : null;
			case 'wp_switch_theme':
				return isset( $state['target'] ) ? array( 'stylesheet' => (string) $state['target'] ) : null;
			case 'wp_install_theme':
				// The install capture only records state when activation was requested.
				return array( 'activate' => true );
			case 'wp_activate_snippet':
			case 'wp_deactivate_snippet':
				return isset( $state['id'] ) ? array( 'id' => (int) $state['id'] ) : null;
			case 'wp_update_template':
				return isset( $state['id'], $state['type'] ) ? array( 'id' => (string) $state['id'], 'type' => (string) $state['type'] ) : null;
			case 'wp_update_site_settings':
				$names = isset( $state['options'] ) && is_array( $state['options'] ) ? array_keys( $state['options'] ) : array();
				return $names ? array( 'settings' => array_fill_keys( $names, null ) ) : array();
			case 'wp_run_ability':
				if ( isset( $state['ability'], $state['group'], $state['settings'] ) && 'woocommerce/settings-update' === (string) $state['ability'] && is_array( $state['settings'] ) ) {
					return array(
						'ability' => 'woocommerce/settings-update',
						'input'   => array( 'group' => (string) $state['group'], 'settings' => $state['settings'] ),
					);
				}
				return isset( $state['ability'], $state['id'] ) ? array(
					'ability' => (string) $state['ability'],
					'input'   => array( 'id' => (int) $state['id'] ),
				) : null;
			default:
				return in_array( $tool, array( 'wp_update_global_styles', 'wp_update_custom_css', 'wp_update_theme_mod', 'wp_delete_theme_mod', 'wp_update_permalink_structure' ), true ) ? array() : null;
		}
	}

	/**
	 * Undo recipe for one ledger row.
	 *
	 * @param string $tool  Tool.
	 * @param array  $state Saved before-state.
	 * @return array|null
	 */
	private static function recipe_for( $tool, $state ) {
		switch ( $tool ) {
			case 'wp_activate_plugin':
				return isset( $state['plugin'] ) ? array( 'action' => 'plugin_off', 'plugin' => (string) $state['plugin'] ) : null;
			case 'wp_deactivate_plugin':
				return isset( $state['plugin'] ) ? array( 'action' => 'plugin_on', 'plugin' => (string) $state['plugin'] ) : null;
			case 'wp_switch_theme':
			case 'wp_install_theme':
				return isset( $state['stylesheet'] ) ? array( 'action' => 'theme_back', 'stylesheet' => (string) $state['stylesheet'] ) : null;
			case 'wp_activate_snippet':
				return isset( $state['id'] ) ? array( 'action' => 'snippet_off', 'id' => (int) $state['id'] ) : null;
			case 'wp_deactivate_snippet':
				return isset( $state['id'] ) ? array( 'action' => 'snippet_on', 'id' => (int) $state['id'] ) : null;
			case 'wp_update_template':
				return ! empty( $state['wp_id'] ) && isset( $state['content'] ) ? array( 'action' => 'template_restore', 'post_id' => (int) $state['wp_id'], 'content' => (string) $state['content'], 'title' => isset( $state['title'] ) ? (string) $state['title'] : '' ) : null;
			case 'wp_update_global_styles':
				return empty( $state['post_id'] ) ? null : array( 'action' => 'global_styles_restore', 'post_id' => (int) $state['post_id'], 'content' => isset( $state['content'] ) ? (string) $state['content'] : '' );
			case 'wp_update_custom_css':
				return isset( $state['stylesheet'], $state['css'] ) ? array( 'action' => 'custom_css_restore', 'stylesheet' => (string) $state['stylesheet'], 'css' => (string) $state['css'] ) : null;
			case 'wp_update_theme_mod':
			case 'wp_delete_theme_mod':
				if ( ! isset( $state['stylesheet'], $state['theme_mods'] ) ) {
					return null;
				}
				$exists = array_key_exists( 'theme_mods_exists', $state ) ? ! empty( $state['theme_mods_exists'] ) : true;
				return array(
					'action'  => 'options_restore',
					'options' => array(
						array( 'name' => 'theme_mods_' . (string) $state['stylesheet'], 'value' => $state['theme_mods'], 'exists' => $exists ),
					),
				);
			case 'wp_update_permalink_structure':
			case 'wp_update_site_settings':
				return self::options_recipe( $state, 'wp_update_permalink_structure' === $tool );
			case 'wp_run_ability':
				if ( isset( $state['ability'], $state['group'], $state['settings'] ) && 'woocommerce/settings-update' === (string) $state['ability'] && is_array( $state['settings'] ) && $state['settings'] ) {
					return array(
						'action'  => 'ability_run',
						'ability' => 'woocommerce/settings-update',
						'input'   => array( 'group' => (string) $state['group'], 'settings' => $state['settings'] ),
					);
				}
				if ( isset( $state['ability'], $state['id'] ) && in_array( (string) $state['ability'], self::undoable_abilities(), true ) && (int) $state['id'] > 0 && isset( $state['active'] ) && is_bool( $state['active'] ) ) {
					return array(
						'action' => $state['active'] ? 'wpcode_on' : 'wpcode_off',
						'id'     => (int) $state['id'],
					);
				}
				return null;
			default:
				return null;
		}
	}

	/**
	 * Options-restore recipe from saved option values.
	 *
	 * @param array $state Saved state.
	 * @param bool  $flush Whether the rewrite rules also need a flush.
	 * @return array|null
	 */
	private static function options_recipe( $state, $flush ) {
		if ( empty( $state['options'] ) || ! is_array( $state['options'] ) ) {
			return null;
		}
		$present = isset( $state['exists'] ) && is_array( $state['exists'] ) ? $state['exists'] : array();
		$entries = array();
		foreach ( $state['options'] as $name => $value ) {
			$entries[] = array(
				'name'   => (string) $name,
				'value'  => $value,
				'exists' => ! isset( $present[ $name ] ) || ! empty( $present[ $name ] ),
			);
		}
		return array( 'action' => 'options_restore', 'options' => $entries, 'flush_rewrite' => (bool) $flush );
	}

	/**
	 * Put one agent change back. Refuses when the item changed since the
	 * agent changed it, or when the row has no after-change fingerprint.
	 *
	 * @param int $undo_id Ledger id.
	 * @return array|WP_Error
	 */
	public static function undo( $undo_id ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', __( 'Undoing a change needs manage_options.', 'bt-mcp' ) );
		}
		$row = BT_MCP_Undo::row( (int) $undo_id );
		if ( ! $row ) {
			return new WP_Error( 'bt_mcp_undo_missing', __( 'That change is no longer in the undo list.', 'bt-mcp' ) );
		}
		$owner = (int) get_current_user_id() === (int) BT_MCP_Capabilities::admin_user_id();
		if ( ! $owner && (int) $row['user_id'] !== (int) get_current_user_id() ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', __( 'You can undo only your own changes.', 'bt-mcp' ) );
		}
		if ( 'undone' === (string) $row['status'] ) {
			return new WP_Error( 'bt_mcp_undo_done', __( 'That change was already undone.', 'bt-mcp' ) );
		}
		$tool  = (string) $row['tool_name'];
		$caps  = array(
			'wp_activate_plugin'            => 'activate_plugins',
			'wp_deactivate_plugin'          => 'activate_plugins',
			'wp_switch_theme'               => 'switch_themes',
			'wp_install_theme'              => 'switch_themes',
			'wp_update_custom_css'          => 'edit_theme_options',
			'wp_update_global_styles'       => 'edit_theme_options',
			'wp_update_theme_mod'           => 'edit_theme_options',
			'wp_delete_theme_mod'           => 'edit_theme_options',
			'wp_update_template'            => 'edit_theme_options',
		);
		if ( isset( $caps[ $tool ] ) && ! current_user_can( $caps[ $tool ] ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', __( 'Undoing this change needs a higher permission.', 'bt-mcp' ) );
		}
		$state = json_decode( (string) $row['state'], true );
		if ( ! is_array( $state ) || self::has_redacted( $state ) ) {
			return self::manual_error();
		}
		if ( in_array( $tool, array( 'wp_activate_plugin', 'wp_deactivate_plugin' ), true ) ) {
			$plugin = isset( $state['plugin'] ) ? (string) $state['plugin'] : '';
			if ( '' === $plugin || ! current_user_can( 'activate_plugin', $plugin ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
				return new WP_Error( 'bt_mcp_forbidden', __( 'Undoing this change needs a higher permission.', 'bt-mcp' ) );
			}
		}
		if ( 'wp_update_custom_css' === $tool && ! current_user_can( 'edit_css' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', __( 'Undoing this change needs a higher permission.', 'bt-mcp' ) );
		}
		if ( in_array( $tool, array( 'wp_update_template', 'wp_update_global_styles' ), true ) ) {
			$post_id = isset( $state['wp_id'] ) ? (int) $state['wp_id'] : ( isset( $state['post_id'] ) ? (int) $state['post_id'] : 0 );
			if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_forbidden' );
				return new WP_Error( 'bt_mcp_forbidden', __( 'Undoing this change needs a higher permission.', 'bt-mcp' ) );
			}
		}
		if ( '' === (string) $row['after_sha'] ) {
			return self::manual_error();
		}
		$args   = self::args_for( $tool, $state );
		$recipe = self::recipe_for( $tool, $state );
		if ( null === $args || null === $recipe ) {
			return self::manual_error();
		}
		$stale_check = static function () use ( $tool, $args, $row, $undo_id ) {
			$now = BT_MCP_Undo::capture( $tool, $args );
			$sha = is_array( $now ) && isset( $now['state_sha'] ) ? (string) $now['state_sha'] : '';
			if ( '' === $sha || ! hash_equals( (string) $row['after_sha'], $sha ) ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'denied', 'bt_mcp_undo_stale' );
				return new WP_Error( 'bt_mcp_undo_stale', __( 'This item changed since the agent changed it, so nothing was undone.', 'bt-mcp' ), array( 'status' => 409 ) );
			}
			return true;
		};
		$result = BT_MCP_Change_Guard::undo_now( $recipe, $stale_check );
		if ( isset( $result['error'] ) && is_wp_error( $result['error'] ) ) {
			return $result['error'];
		}
		if ( empty( $result['ok'] ) ) {
			$reason = isset( $result['reason'] ) && '' !== (string) $result['reason'] ? (string) $result['reason'] : __( 'the item could not be put back', 'bt-mcp' );
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'error', $reason );
			return new WP_Error( 'bt_mcp_undo_failed', sprintf( __( 'Nothing was undone: %s', 'bt-mcp' ), $reason ), array( 'status' => 409 ) );
		}
		if ( isset( $result['site'] ) && 'failed' === $result['site'] ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'error', 'site still fails' );
			return new WP_Error( 'bt_mcp_undo_site_failed', __( 'The change was put back, but the site still fails its check. Fix the site by hand.', 'bt-mcp' ), array( 'status' => 409 ) );
		}
		BT_MCP_Undo::mark_undone( (int) $undo_id );
		$done = isset( $result['done'] ) && is_array( $result['done'] ) ? implode( '; ', $result['done'] ) : '';
		BT_MCP_Audit::log( 'bt-mcp/admin-undo', array( 'undo' => (int) $undo_id ), 'ok', 'tool=' . $tool . ' ' . $done );
		return array( 'status' => 'done', 'message' => sprintf( __( 'Undone: %s', 'bt-mcp' ), self::what( $tool ) ) );
	}

	/**
	 * Refusal for a row only a person can undo.
	 *
	 * @return WP_Error
	 */
	private static function manual_error() {
		return new WP_Error( 'bt_mcp_undo_manual', __( 'This change has no one-click undo. Use the hint beside it.', 'bt-mcp' ), array( 'status' => 409 ) );
	}

	/**
	 * admin-post handler: nonce, undo, then back to the Activity tab.
	 */
	public static function handle_post() {
		check_admin_referer( self::ACTION );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$id     = isset( $_POST['undo_id'] ) ? absint( wp_unslash( $_POST['undo_id'] ) ) : 0;
		$result = self::undo( $id );
		$key    = is_wp_error( $result ) ? $result->get_error_message() : (string) $result['message'];
		set_transient( 'bt_mcp_activity_msg_' . (int) get_current_user_id(), $key, 5 * MINUTE_IN_SECONDS );
		set_transient( 'bt_mcp_activity_ok_' . (int) get_current_user_id(), is_wp_error( $result ) ? '0' : '1', 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'activity' ), admin_url( 'options-general.php' ) ) );
		exit;
	}
}
