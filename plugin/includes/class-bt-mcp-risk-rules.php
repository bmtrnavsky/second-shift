<?php
/**
 * Smart-mode risk classifier (Smart Mode Build Spec section 4).
 *
 * One table of per-argument rules, declared once. classify() is pure: it
 * writes nothing and makes no network call. It may read the database (role
 * capabilities, snippet code, snapshot provider state, row counts).
 *
 * Verdicts: 'run' or 'park'. Which verdicts actually park depends on the
 * mode (BT_MCP_Capabilities::parks()).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Risk {

	/** Capabilities that make a role privileged for rules B1 and B2. */
	const PRIVILEGED_CAPS = array( 'promote_users', 'edit_users', 'manage_options', 'create_users' );

	/** Cron hooks wp_run_cron_event may run without approval (rule B5). */
	const CRON_ALLOWLIST = array(
		'wp_version_check',
		'wp_update_plugins',
		'wp_update_themes',
		'wp_scheduled_delete',
		'delete_expired_transients',
		'wp_privacy_delete_old_export_files',
		'wp_site_health_scheduled_check',
		'recovery_mode_clean_expired_keys',
	);

	/** Size thresholds for the capture-backed deletes. */
	const MENU_ITEMS_MAX = 200;
	const TERM_COUNT_MAX = 500;
	const META_ROWS_MAX  = 50;

	/**
	 * Every rule, keyed by tool. Each rule: id, class (A always park, B park
	 * on arguments, U unflagged delete), and the one-line trigger.
	 *
	 * @return array Tool => list of rules.
	 */
	public static function rules() {
		return array(
			'wp_delete_user'          => array( array( 'A1', 'A', 'every acting call' ) ),
			'wp_restore_snapshot'     => array( array( 'A2', 'A', 'dry_run false (both apply steps, bound once)' ) ),
			'wp_update_author_social' => array( array( 'A3', 'A', 'every acting call' ) ),
			'wp_update_litespeed_config' => array( array( 'A4', 'A', 'every acting call' ) ),
			'wp_update_rankmath_globals' => array( array( 'A5', 'A', 'every acting call' ) ),
			'wp_install_plugin'       => array( array( 'I1', 'A', 'every acting call' ) ),
			'wp_delete_plugin'        => array( array( 'I2', 'A', 'every acting call' ) ),
			'wp_install_theme'        => array( array( 'I3', 'A', 'every acting call' ) ),
			'wp_update_user'          => array( array( 'B1', 'B', 'password, email, or a role change touching a privileged role' ) ),
			'wp_create_user'          => array( array( 'B2', 'B', 'the resolved role is privileged' ) ),
			'wp_update_site_settings' => array( array( 'B3', 'B', 'admin_email in the payload' ) ),
			'wp_rest_write'           => array( array( 'B4', 'B', 'DELETE with force truthy' ) ),
			'wp_run_cron_event'       => array( array( 'B5', 'B', 'hook not on the core allowlist' ) ),
			'wp_activate_snippet'     => array( array( 'B6', 'B', 'in Smart PHP, JavaScript and HTML with script wait for owner approval bound to the code; CSS and clean plain HTML run; a scan hit or failed scan parks in every mode' ) ),
			'wp_update_plugin'        => array( array( 'B7', 'B', 'no covering snapshot inside the effective window (core-only site: always)' ) ),
			'wp_update_theme'         => array( array( 'B7', 'B', 'no covering snapshot inside the effective window (core-only site: always)' ) ),
			'wp_delete_post'          => array( array( 'U1', 'U', 'force true' ) ),
			'wp_delete_page'          => array( array( 'U2', 'U', 'force true' ) ),
			'wp_delete_media'         => array( array( 'U3', 'U', 'force true, or media trash off (MEDIA_TRASH)' ) ),
			'wp_delete_cpt_item'      => array( array( 'U4', 'U', 'force true' ) ),
			'wp_delete_block'         => array( array( 'U5', 'U', 'force true' ) ),
			'wp_delete_comment'       => array( array( 'U6', 'U', 'force true, or the comment is already in trash or spam' ) ),
			'wp_delete_menu'          => array( array( 'U7', 'U', 'more than 200 items (capture failure parks as L1)' ) ),
			'wp_delete_menu_item'     => array( array( 'U8', 'U', 'capture failure only (L1)' ) ),
			'wp_delete_widget'        => array( array( 'U9', 'U', 'capture failure only (L1)' ) ),
			'wp_delete_category'      => array( array( 'U10', 'U', 'term count over 500 (capture failure parks as L1)' ) ),
			'wp_delete_tag'           => array( array( 'U11', 'U', 'term count over 500 (capture failure parks as L1)' ) ),
			'wp_delete_term'          => array( array( 'U12', 'U', 'term count over 500 (capture failure parks as L1)' ) ),
			'wp_delete_revision'      => array( array( 'U13', 'U', 'never (the handler writes undo.token)' ) ),
			'wp_delete_term_meta'     => array( array( 'U14', 'U', 'value omitted and the key has more than 50 rows' ) ),
			'wp_delete_post_meta'     => array( array( 'U15', 'U', 'value omitted and the key has more than 50 rows' ) ),
		);
	}

	/**
	 * Tools that run automatically in Smart (section 4.2 C). Each needs a
	 * before-state; a capture failure parks them as L1.
	 *
	 * @return string[]
	 */
	public static function auto_tools() {
		return array(
			'wp_activate_plugin',
			'wp_deactivate_plugin',
			'wp_switch_theme',
			'wp_update_custom_css',
			'wp_update_global_styles',
			'wp_update_template',
			'wp_update_permalink_structure',
			'wp_update_user_meta',
			'wp_delete_user_meta',
			'wp_deactivate_snippet',
		);
	}

	/**
	 * Truthy reading shared with the dry_run parser: true, non-zero numbers,
	 * and any string except 0/false/no/off/empty.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function truthy( $value ) {
		if ( null === $value || '' === $value ) {
			return false;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0.0 !== (float) $value;
		}
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( trim( $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
		}
		return ! empty( $value );
	}

	/**
	 * Whether a catalog tool takes its risk from a WordPress Ability.
	 *
	 * @param string $tool Tool.
	 * @return bool
	 */
	public static function ability_bridged( $tool ) {
		$catalog = bt_mcp_get_tool_catalog();
		return isset( $catalog[ $tool ]['risk_from'] ) && 'ability' === $catalog[ $tool ]['risk_from'];
	}

	/**
	 * Risk class of one bridged call ('' when it does not resolve).
	 *
	 * @param array $args Arguments.
	 * @return string
	 */
	public static function ability_risk( $args ) {
		if ( ! self::load_ability_bridge() ) {
			return 'unknown';
		}
		return bt_mcp_abilities_call_risk( (array) $args );
	}

	/**
	 * Load the Abilities bridge helpers on demand (get-tool-info classifies
	 * without loading a handler file).
	 *
	 * @return bool Whether the bridge helpers are available.
	 */
	private static function load_ability_bridge() {
		if ( ! function_exists( 'bt_mcp_ability_decision' ) ) {
			$policy = BT_MCP_DIR . 'includes/class-bt-mcp-ability-policy.php';
			if ( file_exists( $policy ) ) {
				require_once $policy;
			}
		}
		if ( ! function_exists( 'bt_mcp_abilities_verdict' ) ) {
			$file = BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-abilities.php';
			if ( file_exists( $file ) ) {
				require_once $file;
			}
		}
		return function_exists( 'bt_mcp_ability_decision' ) && function_exists( 'bt_mcp_abilities_verdict' ) && function_exists( 'bt_mcp_abilities_is_preview' ) && function_exists( 'bt_mcp_abilities_call_risk' );
	}

	/**
	 * Whether the call is a preview of a dry_run_default tool.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return bool
	 */
	public static function is_preview( $tool, $args ) {
		$catalog = bt_mcp_get_tool_catalog();
		if ( self::ability_bridged( $tool ) ) {
			// Read abilities act by default; every other class previews
			// unless dry_run is false. A bridge that cannot load previews.
			return self::load_ability_bridge() ? bt_mcp_abilities_is_preview( (array) $args ) : true;
		}
		// An explicit dry_run true is a preview even for tools that default
		// to acting, so no undo row is captured for a dry run.
		if ( array_key_exists( 'dry_run', $args ) && self::truthy( $args['dry_run'] ) ) {
			return true;
		}
		if ( empty( $catalog[ $tool ]['dry_run_default'] ) ) {
			return false;
		}
		if ( ! array_key_exists( 'dry_run', $args ) || null === $args['dry_run'] || '' === $args['dry_run'] ) {
			return true;
		}
		return self::truthy( $args['dry_run'] );
	}

	/**
	 * Requires-interaction tools: these park in every mode, YOLO included,
	 * with no standing approval and no do-not-ask-again. Each call needs a
	 * fresh single-use owner approval. User deletion is the only tool here.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Validated arguments.
	 * @return bool
	 */
	public static function requires_interaction( $tool, $args ) {
		$catalog = function_exists( 'bt_mcp_get_tool_catalog' ) ? bt_mcp_get_tool_catalog() : array();
		return ! empty( $catalog[ $tool ]['requires_interaction'] );
	}

	/**
	 * Classify one call.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Validated arguments.
	 * @return array {verdict, rule, reason}
	 */
	public static function classify( $tool, $args, $mode = null ) {
		$args = is_array( $args ) ? $args : array();
		unset( $args['approval_token'] );
		if ( self::ability_bridged( $tool ) && self::load_ability_bridge() ) {
			$blocked = bt_mcp_abilities_blocked_verdict( $args );
			if ( null !== $blocked ) {
				return $blocked;
			}
		}
		if ( self::is_preview( $tool, $args ) ) {
			return self::run( 'preview', 'Preview (dry_run) changes nothing.' );
		}
		if ( self::ability_bridged( $tool ) ) {
			// Risk comes from the ability's own annotations, per call.
			if ( ! self::load_ability_bridge() ) {
				return self::park( 'AU', 'The Abilities bridge did not load, so the ability is treated as destructive.' );
			}
			return bt_mcp_abilities_verdict( $args, $mode );
		}
		switch ( $tool ) {
			case 'wp_delete_user':
				return self::park( 'A1', 'Deleting a user removes an account and decides the fate of their content.' );
			case 'wp_install_plugin':
				return self::park( 'I1', 'Installing a plugin adds new code to the site.' );
			case 'wp_delete_plugin':
				return self::park( 'I2', 'Deleting a plugin removes its files and can erase its data.' );
			case 'wp_install_theme':
				return self::park( 'I3', 'Installing a theme adds new code to the site.' );
			case 'wp_restore_snapshot':
				return self::park( 'A2', 'A snapshot restore rewrites the whole site.' );
			case 'wp_update_author_social':
				return self::park( 'A3', 'Changing an author\'s public social profiles waits for the owner in Safe and Smart.' );
			case 'wp_update_litespeed_config':
				return self::park( 'A4', 'Changing site-wide cache settings waits for the owner in Safe and Smart.' );
			case 'wp_update_rankmath_globals':
				return self::park( 'A5', 'Changing site-wide SEO defaults waits for the owner in Safe and Smart.' );
			case 'wp_update_user':
				return self::rule_b1( $args );
			case 'wp_create_user':
				return self::rule_b2( $args );
			case 'wp_update_site_settings':
				return self::rule_b3( $args );
			case 'wp_rest_write':
				return self::rule_b4( $args );
			case 'wp_run_cron_event':
				return self::rule_b5( $args );
			case 'wp_activate_snippet':
				return self::rule_b6( $args, $mode );
			case 'wp_update_plugin':
				return self::rule_b7( 'plugin', isset( $args['plugin'] ) ? (string) $args['plugin'] : '' );
			case 'wp_update_theme':
				return self::rule_b7( 'theme', isset( $args['stylesheet'] ) ? (string) $args['stylesheet'] : '' );
			case 'wp_delete_post':
			case 'wp_delete_page':
			case 'wp_delete_media':
			case 'wp_delete_cpt_item':
			case 'wp_delete_block':
			case 'wp_delete_comment':
				return self::rule_force( $tool, $args );
			case 'wp_delete_menu':
				return self::rule_u7( $args );
			case 'wp_delete_category':
			case 'wp_delete_tag':
			case 'wp_delete_term':
				return self::rule_terms( $tool, $args );
			case 'wp_delete_term_meta':
			case 'wp_delete_post_meta':
				return self::rule_meta( $tool, $args );
		}
		$rules = self::rules();
		if ( isset( $rules[ $tool ] ) ) {
			return self::run( $rules[ $tool ][0][0], 'Runs: restorable from the undo ledger.' );
		}
		return self::run( 'C', 'Runs automatically.' );
	}

	/** @return array */
	private static function run( $rule, $reason ) {
		return array( 'verdict' => 'run', 'rule' => $rule, 'reason' => $reason );
	}

	/**
	 * @param string $rule   Rule id.
	 * @param string $reason Plain reason.
	 * @param bool   $hard   True for a stop-list hold that applies in YOLO too.
	 * @return array
	 */
	private static function park( $rule, $reason, $hard = false ) {
		return array( 'verdict' => 'park', 'rule' => $rule, 'reason' => $reason, 'hard' => (bool) $hard );
	}

	/**
	 * Whether a role slug carries a privileged capability (resolved by caps,
	 * not by name, so a custom role holding manage_options counts).
	 *
	 * @param string $slug Role slug.
	 * @return bool
	 */
	public static function role_privileged( $slug ) {
		$slug = sanitize_key( (string) $slug );
		if ( 'administrator' === $slug ) {
			return true;
		}
		$role = function_exists( 'get_role' ) ? get_role( $slug ) : null;
		if ( ! $role ) {
			// Unknown role: the handler refuses it, but never call it safe here.
			return true;
		}
		$caps = isset( $role->capabilities ) && is_array( $role->capabilities ) ? $role->capabilities : array();
		foreach ( self::PRIVILEGED_CAPS as $cap ) {
			if ( ! empty( $caps[ $cap ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array $roles Role slugs.
	 * @return bool
	 */
	private static function any_privileged( $roles ) {
		foreach ( (array) $roles as $role ) {
			if ( is_scalar( $role ) && self::role_privileged( (string) $role ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an account is privileged by what it can do, not by role name:
	 * its own capabilities, and a multisite super admin.
	 *
	 * @param object|int $user User object or ID.
	 * @return bool
	 */
	public static function user_privileged( $user ) {
		if ( is_numeric( $user ) ) {
			$user = get_userdata( (int) $user );
		}
		if ( ! is_object( $user ) || empty( $user->ID ) ) {
			return false;
		}
		foreach ( self::PRIVILEGED_CAPS as $cap ) {
			if ( ! empty( $user->allcaps[ $cap ] ) ) {
				return true;
			}
			if ( method_exists( $user, 'has_cap' ) && $user->has_cap( $cap ) ) {
				return true;
			}
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_super_admin' ) && is_super_admin( (int) $user->ID ) ) {
			return true;
		}
		return self::any_privileged( isset( $user->roles ) ? (array) $user->roles : array() );
	}

	/**
	 * B1 wp_update_user.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b1( $args ) {
		$id     = self::args_user_id( $args );
		$user   = $id > 0 ? get_userdata( $id ) : false;
		$target = $user ? self::user_privileged( $user ) : false;
		$touched = false;
		$wanted  = array();
		foreach ( array( 'role', 'roles', 'add_roles', 'remove_roles' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] && array() !== $args[ $key ] ) {
				$touched = true;
				$wanted  = array_merge( $wanted, is_array( $args[ $key ] ) ? array_values( $args[ $key ] ) : array( $args[ $key ] ) );
			}
		}
		// A privileged target or a granted privileged role holds in YOLO,
		// even when the same call also changes a password or an email.
		$hard = $target || ( $touched && self::any_privileged( $wanted ) );
		if ( isset( $args['password'] ) && '' !== $args['password'] ) {
			return self::park( 'B1', 'Changing a password can lock the owner out.', $hard );
		}
		foreach ( array( 'email', 'user_email' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
				return self::park( 'B1', 'Changing an account email moves password resets to a new inbox.', $hard );
			}
		}
		if ( ! $touched ) {
			return self::run( 'B1', 'Profile fields only.' );
		}
		if ( $hard ) {
			return self::park( 'B1', 'A role change that grants or removes a privileged role.', true );
		}
		return self::run( 'B1', 'Non-privileged role change.' );
	}

	/**
	 * The target user ID, resolved the way the user handlers resolve it:
	 * `id` first, then `user_id`.
	 *
	 * @param array $args Args.
	 * @return int
	 */
	private static function args_user_id( $args ) {
		foreach ( array( 'id', 'user_id' ) as $key ) {
			if ( isset( $args[ $key ] ) && '' !== $args[ $key ] ) {
				// Same resolution as the user handlers: absint(), so a
				// malformed value cannot hide a privileged target.
				return is_scalar( $args[ $key ] ) ? absint( $args[ $key ] ) : 0;
			}
		}
		return 0;
	}

	/**
	 * B2 wp_create_user: the resolved role, including the site default.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b2( $args ) {
		$roles = array();
		foreach ( array( 'role', 'roles' ) as $key ) {
			// Match the creation handler: an empty list still picks the first
			// argument and falls through to the site default role.
			if ( ! isset( $args[ $key ] ) || '' === $args[ $key ] ) {
				continue;
			}
			$roles = is_array( $args[ $key ] ) ? array_values( $args[ $key ] ) : array( $args[ $key ] );
			break;
		}
		if ( ! $roles ) {
			$roles = array( (string) get_option( 'default_role', 'subscriber' ) );
		}
		if ( self::any_privileged( $roles ) ) {
			return self::park( 'B2', 'Creating an account with a privileged role.', true );
		}
		return self::run( 'B2', 'Non-privileged role.' );
	}

	/**
	 * B3 wp_update_site_settings: admin_email top level or nested.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b3( $args ) {
		$nested = isset( $args['settings'] ) && is_array( $args['settings'] ) && array_key_exists( 'admin_email', $args['settings'] );
		if ( array_key_exists( 'admin_email', $args ) || $nested ) {
			return self::park( 'B3', 'Changing the admin email moves site notices and recovery mail.', true );
		}
		return self::run( 'B3', 'Allowlisted settings other than admin_email.' );
	}

	/**
	 * B4 wp_rest_write: DELETE with force truthy.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b4( $args ) {
		$method = isset( $args['method'] ) && is_scalar( $args['method'] ) ? strtoupper( trim( (string) $args['method'] ) ) : 'POST';
		if ( 'DELETE' === $method ) {
			foreach ( array( 'params', 'query', 'body' ) as $key ) {
				if ( isset( $args[ $key ] ) && is_array( $args[ $key ] ) && array_key_exists( 'force', $args[ $key ] ) && self::truthy( $args[ $key ]['force'] ) ) {
					return self::park( 'B4', 'A forced REST delete skips the trash.' );
				}
			}
			if ( array_key_exists( 'force', $args ) && self::truthy( $args['force'] ) ) {
				return self::park( 'B4', 'A forced REST delete skips the trash.' );
			}
		}
		return self::run( 'B4', 'Non-forced REST write.' );
	}

	/**
	 * B5 wp_run_cron_event: a hook whose name looks like money or email is a
	 * stop-list hold in every mode; otherwise the core allowlist decides.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b5( $args ) {
		$hook = isset( $args['hook'] ) && is_string( $args['hook'] ) ? trim( $args['hook'] ) : '';
		$stop = self::hook_stop( $hook );
		if ( 'H3' === $stop ) {
			return self::park( 'H3', 'A scheduled job whose name looks like it moves money waits for the owner in every mode.', true );
		}
		if ( 'H4' === $stop && ! ( class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'customer_email' ) ) ) {
			return self::park( 'H4', 'A scheduled job whose name looks like it sends email waits for the owner in every mode.', true );
		}
		if ( in_array( $hook, self::CRON_ALLOWLIST, true ) ) {
			return self::run( 'B5', 'Core maintenance hook.' );
		}
		return self::park( 'B5', 'A non-core cron hook can do anything its plugin wired it to.' );
	}

	/** Money words checked on a scheduled job's hook name. */
	const MONEY_KEYWORDS = array( 'refund', 'payment', 'payout', 'charge', 'invoice', 'subscription', 'gateway' );

	/** Email words checked on a scheduled job's hook name. */
	const EMAIL_KEYWORDS = array( 'email', 'mail', 'send', 'campaign', 'notify', 'newsletter' );

	/**
	 * Stop-list code for a scheduled job's hook name, or ''.
	 *
	 * @param string $hook Hook name.
	 * @return string 'H3', 'H4' or ''.
	 */
	public static function hook_stop( $hook ) {
		$words = self::hook_words( $hook );
		if ( self::words_match( $words, self::MONEY_KEYWORDS ) ) {
			return 'H3';
		}
		if ( self::words_match( $words, self::EMAIL_KEYWORDS ) ) {
			return 'H4';
		}
		return '';
	}

	/**
	 * Split a hook name into lowercase words on hyphens, underscores, slashes
	 * and capitals.
	 *
	 * @param string $hook Hook name.
	 * @return string[]
	 */
	private static function hook_words( $hook ) {
		$hook  = preg_replace( '/([a-z0-9])([A-Z])/', '$1 $2', (string) $hook );
		$parts = preg_split( '/[^A-Za-z0-9]+/', strtolower( (string) $hook ) );
		return array_values( array_filter( (array) $parts, 'strlen' ) );
	}

	/**
	 * Whether any word equals a keyword or its plural.
	 *
	 * @param string[] $words    Words.
	 * @param string[] $keywords Keywords.
	 * @return bool
	 */
	private static function words_match( $words, $keywords ) {
		foreach ( $words as $word ) {
			foreach ( $keywords as $keyword ) {
				if ( $word === $keyword || $word === $keyword . 's' || $word === $keyword . 'es' ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Function names that are also everyday words: a string literal equal
	 * to one only counts when it sits in a callback position.
	 */
	const SNIPPET_PLAIN_WORDS = array( 'file', 'mail', 'copy', 'link', 'touch', 'dir', 'system', 'exec', 'glob', 'rename', 'constant', 'extract', 'assert', 'fopen', 'file_get_contents' );

	/**
	 * Destructive patterns for the B6 static scan (regex over the raw PHP
	 * source, comments and strings included).
	 *
	 * @return array Label => regex.
	 */
	public static function snippet_patterns() {
		return array(
			'wpdb destructive query' => '/\$wpdb\s*->\s*(query|delete|insert|update|replace)\b[^;]*|\$GLOBALS\s*\[\s*[\'"]wpdb[\'"]\s*\]\s*->\s*(query|delete|insert|update|replace)\b[^;]*|\b(DROP|TRUNCATE|ALTER)\s+TABLE\b|\bDELETE\s+FROM\b|\bUPDATE\s+[^\s;]*options\b|\bINSERT\s+INTO\b/i',
			'wp_filesystem write'    => '/\$wp_filesystem\s*->\s*(put_contents|mkdir|copy|move|delete|chmod|chown|chgrp|rmdir|touch)\s*\(/i',
			'dangerous class'        => '/\bnew\s+(SplFileObject|SplTempFileObject|SoapClient|mysqli|PDO|SQLite3|Redis|Memcache[d]?|ZipArchive|Phar(?:Data)?|CURLFile|WP_Filesystem\w*)\s*\(/i',
			'wp_delete_*'            => '/\bwp_delete_[a-z_]+\s*\(/i',
			'wp_mail'                => '/\bwp_mail\s*\(/i',
			'unlink'                 => '/\bunlink\s*\(/i',
			'eval'                   => '/\beval\s*\(/i',
			'create_function'        => '/\bcreate_function\s*\(/i',
			'wp_insert_user'         => '/\bwp_insert_user\s*\(/i',
			'wp_update_user'         => '/\bwp_update_user\s*\(/i',
			'add_role'               => '/\badd_role\s*\(/i',
			'set_role'               => '/->\s*set_role\s*\(|\bset_role\s*\(/i',
			'add_cap'                => '/->\s*add_cap\s*\(|\badd_cap\s*\(/i',
			'backtick shell'         => '/`/',
			'reflection call'        => '/\bReflection(Function|Method|Class)\b|\bClosure\s*::\s*fromCallable\b|\bWP_REST_Request\b/i',
			// Second Shift's own settings: a snippet must not flip the mode or
			// forge the YOLO ack (the admin screen is the only write path).
			'second shift settings'  => '/bt_?mcp|bt-mcp|yolo_ack/i',
		);
	}

	/**
	 * Functions a PHP snippet may not call (or name as a string callback)
	 * without the owner's approval. Matched on real call tokens, so a
	 * leading backslash, odd spacing or case does not hide them.
	 *
	 * @return array Lowercase function => label.
	 */
	public static function snippet_functions() {
		$groups = array(
			'shell command'       => array( 'exec', 'system', 'shell_exec', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork', 'proc_nice', 'proc_terminate', 'dl', 'putenv', 'ini_set', 'ini_alter', 'set_include_path' ),
			'sending email'       => array( 'mail', 'wp_mail' ),
			'code execution'      => array( 'eval', 'assert', 'create_function', 'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'register_tick_function', 'extract', 'parse_str', 'unserialize', 'maybe_unserialize', 'constant', 'get_defined_vars', 'mb_ereg_replace', 'mb_eregi_replace', 'rest_do_request', 'rest_get_server' ),
			'obfuscation'         => array( 'base64_decode', 'gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'convert_uudecode' ),
			'file write'          => array( 'file_put_contents', 'fopen', 'fwrite', 'fputs', 'fputcsv', 'ftruncate', 'flock', 'tmpfile', 'tempnam', 'rename', 'copy', 'move_uploaded_file', 'mkdir', 'rmdir', 'chmod', 'chown', 'chgrp', 'touch', 'symlink', 'link', 'unlink', 'wp_delete_file', 'wp_upload_bits', 'insert_with_markers', 'save_mod_rewrite_rules', 'request_filesystem_credentials', 'wp_filesystem', 'wp_handle_upload', 'wp_handle_sideload', 'media_handle_sideload', 'download_url', 'unzip_file', 'copy_dir' ),
			'file read'           => array( 'file_get_contents', 'file', 'readfile', 'fpassthru', 'fread', 'fgets', 'fgetc', 'fscanf', 'highlight_file', 'show_source', 'php_strip_whitespace', 'parse_ini_file', 'phpinfo', 'getenv', 'scandir', 'glob', 'opendir', 'readdir', 'dir' ),
			'network'             => array( 'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_context_create', 'socket_create', 'socket_connect', 'get_headers', 'curl_exec', 'curl_multi_exec' ),
			'option write'        => array( 'update_option', 'add_option', 'delete_option', 'update_site_option', 'add_site_option', 'delete_site_option', 'update_network_option', 'add_network_option', 'delete_network_option', 'wp_load_alloptions', 'wp_cache_set', 'wp_cache_replace', 'wp_cache_delete', 'wp_cache_flush', 'set_site_transient', 'set_transient', 'delete_transient', 'delete_site_transient' ),
			'user or role write'  => array( 'wp_insert_user', 'wp_update_user', 'wp_create_user', 'wp_set_password', 'wp_set_auth_cookie', 'wp_set_current_user', 'wp_signon', 'grant_super_admin', 'revoke_super_admin', 'update_user_meta', 'add_user_meta', 'delete_user_meta', 'update_user_option', 'update_metadata', 'add_metadata', 'add_role', 'remove_role', 'set_role', 'add_cap', 'remove_cap', 'wp_generate_auth_cookie', 'wp_set_auth_cookie' ),
			'plugin or theme'     => array( 'activate_plugin', 'activate_plugins', 'deactivate_plugins', 'delete_plugins', 'delete_theme', 'switch_theme', 'wp_update_plugins', 'wp_update_themes' ),
		);
		$out = array();
		foreach ( $groups as $label => $names ) {
			foreach ( $names as $fn ) {
				if ( ! isset( $out[ $fn ] ) ) {
					$out[ $fn ] = $label;
				}
			}
		}
		return $out;
	}

	/**
	 * Hook names a snippet may not hook or unhook: option reads and writes
	 * (the mode lives in an option), capability and login decisions, and
	 * Second Shift's own hooks.
	 *
	 * @return string Regex.
	 */
	private static function snippet_hook_regex() {
		return '/^(pre_)?(site_)?option_|^default_(site_)?option_|^pre_(site_)?option|^(pre_)?update_(site_)?option|^(add|delete|added|deleted|updated)_(site_)?option|alloptions|^pre_cache_alloptions|user_has_cap|map_meta_cap|role_has_cap|determine_current_user|authenticate|auth_cookie|^set_(logged_in_)?auth_cookie|rest_authentication_errors|rest_pre_dispatch|^wp_login|^pre_wp_mail$|^wp_mail|^phpmailer_|bt_?mcp|bt-mcp|yolo/i';
	}

	/**
	 * Functions that take a callback, with the callback's argument position.
	 * The callback must be a closure, an arrow function, a literal name (the
	 * literal scan checks it) or an array callable; anything computed parks.
	 *
	 * @return array Lowercase function => argument index.
	 */
	private static function snippet_callback_args() {
		return array(
			'array_map' => 0, 'array_filter' => 1, 'array_reduce' => 1, 'array_walk' => 1, 'array_walk_recursive' => 1,
			'usort' => 1, 'uasort' => 1, 'uksort' => 1, 'iterator_apply' => 1, 'preg_replace_callback' => 1,
			'preg_replace_callback_array' => 0,
			'register_shutdown_function' => 0, 'set_error_handler' => 0, 'set_exception_handler' => 0, 'spl_autoload_register' => 0,
			'ob_start' => 0, 'add_filter' => 1, 'add_action' => 1, 'add_shortcode' => 1, 'wp_schedule_single_event' => 1,
			'array_udiff' => 2, 'array_udiff_assoc' => 2, 'array_udiff_uassoc' => 2,
			'array_uintersect' => 2, 'array_uintersect_assoc' => 2, 'array_uintersect_uassoc' => 2,
			'array_diff_uassoc' => 1, 'array_diff_ukey' => 1, 'array_intersect_ukey' => 1, 'array_intersect_uassoc' => 1,
			'header_register_callback' => 0,
		);
	}

	/**
	 * Scan a preg_replace_callback_array() pattern=>callback map for string
	 * callbacks that name a banned function, or computed values. $t is the
	 * stripped token list from scan_tokens(), $j the index of the map's
	 * opening '[' or 'array'.
	 *
	 * @param array $t Tokens.
	 * @param int   $j Map start index.
	 * @return string[] Labels.
	 */
	private static function scan_callback_map( $t, $j ) {
		$hits  = array();
		$fns   = self::snippet_functions();
		$n     = count( $t );
		$k     = $j;
		if ( T_ARRAY === $t[ $k ][0] ) {
			++$k;
		}
		if ( $k >= $n || ! in_array( $t[ $k ][1], array( '(', '[' ), true ) ) {
			return array( array( 'label' => 'computed callback', 'detail' => '' ) );
		}
		$depth = 1;
		$arrow = false;
		for ( $k = $k + 1; $k < $n && $depth > 0; $k++ ) {
			$c = $t[ $k ][1];
			if ( in_array( $c, array( '(', '[' ), true ) ) {
				++$depth;
				continue;
			}
			if ( in_array( $c, array( ')', ']' ), true ) ) {
				--$depth;
				continue;
			}
			if ( 1 !== $depth ) {
				continue;
			}
			if ( T_DOUBLE_ARROW === $t[ $k ][0] ) {
				$arrow = true;
				continue;
			}
			if ( ',' === $c && 0 === $t[ $k ][0] ) {
				$arrow = false;
				continue;
			}
			if ( ! $arrow ) {
				continue;
			}
			$arrow = false;
			$id    = $t[ $k ][0];
			if ( T_FUNCTION === $id || ( defined( 'T_FN' ) && constant( 'T_FN' ) === $id ) || T_STATIC === $id ) {
				continue;
			}
			if ( T_ARRAY === $id || '[' === $c ) {
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$joined = self::literal_text( $c );
				while ( $k + 2 < $n && '.' === $t[ $k + 1 ][1] && T_CONSTANT_ENCAPSED_STRING === $t[ $k + 2 ][0] ) {
					$k     += 2;
					$joined .= self::literal_text( $t[ $k ][1] );
				}
				$cbn = strtolower( ltrim( trim( $joined ), '\\' ) );
				if ( isset( $fns[ $cbn ] ) ) {
					$hits[] = array( 'label' => $fns[ $cbn ] . ' (as a callback)', 'detail' => $cbn );
				}
				continue;
			}
			if ( T_STRING === $id && in_array( strtolower( $c ), array( 'null', 'true', 'false' ), true ) ) {
				continue;
			}
			$hits[] = array( 'label' => 'computed callback', 'detail' => '' );
		}
		return $hits;
	}

	/**
	 * Classes whose instantiation inside a snippet is a primitive in itself
	 * (file handles, database or network clients, archives, the WP
	 * filesystem): parked for review even with no further call.
	 *
	 * @return string[] Lowercase short class names.
	 */
	private static function snippet_dangerous_classes() {
		return array(
			'splfileobject', 'spltempfileobject', 'soapclient', 'soapheader',
			'mysqli', 'pdo', 'sqlite3', 'redis', 'memcache', 'memcached',
			'ziparchive', 'phar', 'phardata', 'curlfile',
			'wp_filesystem_base', 'wp_filesystem_direct', 'wp_filesystem_ssh2',
			'wp_filesystem_ftpext', 'wp_filesystem_ftpsockets',
		);
	}

	/**
	 * Normalise code for the regex passes: decode chr(N) for printable
	 * ASCII, and join string literals split across '.' concatenation, so
	 * 'UPD' . 'ATE' and 'bt' . chr(95) . 'mcp' read as one word. Only the
	 * regex passes use this; the token pass already joins literals itself.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	private static function normalize_code( $code ) {
		$code = (string) $code;
		$code = preg_replace_callback(
			'/\bchr\s*\(\s*(\d{1,3})\s*\)/',
			static function ( $m ) {
				$n = (int) $m[1];
				return ( $n >= 32 && $n <= 126 ) ? chr( $n ) : $m[0];
			},
			$code
		);
		for ( $k = 0; $k < 8; $k++ ) {
			$next = preg_replace( '/\'((?:[^\'\\\\]|\\\\.)*)\'\s*\.\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', "'$1$2'", (string) $code );
			$next = preg_replace( '/"((?:[^"\\\\$]|\\\\.)*)"\s*\.\s*"((?:[^"\\\\$]|\\\\.)*)"/', '"$1$2"', (string) $next );
			if ( null === $next || $next === $code ) {
				break;
			}
			$code = $next;
		}
		return (string) $code;
	}

	/**
	 * Index of the first token of argument $pos of the call whose name is at
	 * $i (the '(' is at $i + 1), or -1.
	 *
	 * @param array $t   Tokens.
	 * @param int   $i   Name index.
	 * @param int   $pos Argument index.
	 * @return int
	 */
	private static function arg_start( $t, $i, $pos ) {
		$n     = count( $t );
		$depth = 0;
		$seen  = 0;
		for ( $j = $i + 2; $j < $n; $j++ ) {
			if ( $seen === $pos && 0 === $depth ) {
				return ')' === $t[ $j ][1] ? -1 : $j;
			}
			$c = $t[ $j ][1];
			if ( in_array( $c, array( '(', '[', '{' ), true ) || ( is_int( $t[ $j ][0] ) && in_array( $t[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( in_array( $c, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					return -1;
				}
				--$depth;
			} elseif ( ',' === $c && 0 === $depth ) {
				++$seen;
				// Next token starts the following argument.
				if ( $seen === $pos ) {
					return $j + 1 < $n ? $j + 1 : -1;
				}
			}
		}
		return -1;
	}

	/**
	 * Undo PHP string-literal quoting (good enough for name matching).
	 *
	 * @param string $lit Literal token text.
	 * @return string
	 */
	private static function literal_text( $lit ) {
		$q    = substr( $lit, 0, 1 );
		$body = substr( $lit, 1, -1 );
		return '"' === $q ? stripcslashes( $body ) : str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $body );
	}

	/**
	 * Token walk of PHP code: real calls to listed functions, dynamic calls
	 * (variable functions, string or expression callees, dynamic methods),
	 * variable variables, include/require, eval, backticks, dynamic or
	 * dangerous hooks, dynamic define(), and string literals (joined across
	 * '.' concatenation) that name a listed function or Second Shift's own
	 * settings. Each finding carries the group label and, where the scan can
	 * read it, the option name, class, hook or path that triggered it.
	 *
	 * @param array $raw token_get_all() output.
	 * @return array<int,array{label:string,detail:string}>
	 */
	private static function scan_tokens( $raw ) {
		$skip = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_INLINE_HTML );
		$t    = array();
		foreach ( $raw as $tok ) {
			if ( is_array( $tok ) ) {
				if ( in_array( $tok[0], $skip, true ) ) {
					continue;
				}
				$t[] = array( $tok[0], $tok[1] );
			} else {
				$t[] = array( 0, $tok );
			}
		}
		$fns     = self::snippet_functions();
		$names   = array( T_STRING );
		$members = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST );
		foreach ( array( 'T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE' ) as $c ) {
			if ( defined( $c ) ) {
				$names[] = constant( $c );
			}
		}
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$members[] = constant( 'T_NULLSAFE_OBJECT_OPERATOR' );
		}
		$code_ops = array( T_EVAL => 'code execution', T_INCLUDE => 'include/require', T_INCLUDE_ONCE => 'include/require', T_REQUIRE => 'include/require', T_REQUIRE_ONCE => 'include/require' );
		$hits     = array();
		$n        = count( $t );
		for ( $i = 0; $i < $n; $i++ ) {
			list( $id, $text ) = $t[ $i ];
			$prev = $i > 0 ? $t[ $i - 1 ] : array( 0, '' );
			$next = $i + 1 < $n ? $t[ $i + 1 ][1] : '';
			if ( isset( $code_ops[ $id ] ) ) {
				$inc    = in_array( $id, array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ), true );
				$hits[] = array( 'label' => $code_ops[ $id ], 'detail' => $inc ? (string) self::include_path_text( $t, $i + 1 ) : '' );
				continue;
			}
			if ( '`' === $text && 0 === $id ) {
				$hits[] = array( 'label' => 'shell command', 'detail' => '' );
				continue;
			}
			if ( '$' === $text && 0 === $id ) {
				$hits[] = array( 'label' => 'variable variable', 'detail' => '' );
				continue;
			}
			if ( T_NEW === $id && $i + 1 < $n && in_array( $t[ $i + 1 ][0], $names, true ) ) {
				$chunks = explode( '\\', (string) $t[ $i + 1 ][1] );
				$short  = strtolower( (string) end( $chunks ) );
				if ( in_array( $short, self::snippet_dangerous_classes(), true ) ) {
					$hits[] = array( 'label' => 'dangerous class', 'detail' => $short );
					continue;
				}
			}
			if ( T_NEW === $id && $i + 1 < $n && ( T_VARIABLE === $t[ $i + 1 ][0] || '(' === $t[ $i + 1 ][1] ) ) {
				$hits[] = array( 'label' => 'dynamic class', 'detail' => '' );
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				// Join 'sys' . 'tem' chains, then check the whole literal.
				$joined = self::literal_text( $text );
				while ( $i + 2 < $n && '.' === $t[ $i + 1 ][1] && T_CONSTANT_ENCAPSED_STRING === $t[ $i + 2 ][0] ) {
					$i     += 2;
					$joined .= self::literal_text( $t[ $i ][1] );
				}
				$name = strtolower( ltrim( trim( $joined ), '\\' ) );
				if ( isset( $fns[ $name ] ) && ! in_array( $name, self::SNIPPET_PLAIN_WORDS, true ) ) {
					$hits[] = array( 'label' => $fns[ $name ] . ' (named as a string)', 'detail' => $name );
				}
				if ( preg_match( '/bt_?mcp|bt-mcp|yolo_ack/i', $joined ) ) {
					$hits[] = array( 'label' => 'second shift settings', 'detail' => '' );
				}
				if ( $i + 1 < $n && '(' === $t[ $i + 1 ][1] ) {
					$hits[] = array( 'label' => 'dynamic call', 'detail' => '' );
				}
				continue;
			}
			if ( '(' !== $next ) {
				continue;
			}
			if ( T_VARIABLE === $id ) {
				$hits[] = array( 'label' => in_array( $prev[0], $members, true ) ? 'dynamic method call' : 'variable function call', 'detail' => '' );
				continue;
			}
			if ( 0 === $id && ( ')' === $text || ']' === $text || '}' === $text ) ) {
				$hits[] = array( 'label' => 'dynamic call', 'detail' => '' );
				continue;
			}
			if ( ! in_array( $id, $names, true ) || in_array( $prev[0], $members, true ) ) {
				continue;
			}
			$parts = explode( '\\', strtolower( $text ) );
			$name  = (string) end( $parts );
			if ( isset( $fns[ $name ] ) ) {
				$detail = '';
				if ( 'option write' === $fns[ $name ] ) {
					$detail = self::option_call_detail( $name, $t, $i );
				} elseif ( 'sending email' === $fns[ $name ] ) {
					$detail = $name;
				}
				$hits[] = array( 'label' => $fns[ $name ], 'detail' => $detail );
			} elseif ( preg_match( '/^wp_delete_[a-z_]+$/', $name ) ) {
				$hits[] = array( 'label' => 'wp_delete_*', 'detail' => $name );
			}
			$arg = $i + 2 < $n ? $t[ $i + 2 ] : array( 0, '' );
			$lit = T_CONSTANT_ENCAPSED_STRING === $arg[0] && $i + 3 < $n && in_array( $t[ $i + 3 ][1], array( ',', ')' ), true );
			if ( in_array( $name, array( 'add_filter', 'add_action', 'remove_filter', 'remove_action', 'remove_all_filters', 'remove_all_actions', 'apply_filters', 'do_action' ), true ) ) {
				if ( ! $lit ) {
					$hits[] = array( 'label' => 'dynamic hook name', 'detail' => '' );
				} elseif ( preg_match( self::snippet_hook_regex(), self::literal_text( $arg[1] ) ) ) {
					$hits[] = array( 'label' => 'option, login or capability hook', 'detail' => self::literal_text( $arg[1] ) );
				}
			}
			if ( 'define' === $name && ! $lit ) {
				$hits[] = array( 'label' => 'dynamic define', 'detail' => '' );
			}
			$cbs = self::snippet_callback_args();
			if ( isset( $cbs[ $name ] ) ) {
				$j = self::arg_start( $t, $i, $cbs[ $name ] );
				if ( $j >= 0 ) {
					$cb   = $t[ $j ];
					$after = $j + 1 < $n ? $t[ $j + 1 ][1] : '';
					$fn    = T_FUNCTION === $cb[0] || ( defined( 'T_FN' ) && constant( 'T_FN' ) === $cb[0] ) || T_STATIC === $cb[0];
					$arr   = T_ARRAY === $cb[0] || '[' === $cb[1];
					$str   = T_CONSTANT_ENCAPSED_STRING === $cb[0] && in_array( $after, array( ',', ')' ), true );
					$named = T_STRING === $cb[0] && ( in_array( strtolower( $cb[1] ), array( 'null', 'true', 'false' ), true ) || '(' === $after );
					if ( ! $fn && ! $arr && ! $str && ! $named ) {
						$hits[] = array( 'label' => 'computed callback', 'detail' => '' );
					}
					if ( $str ) {
						$cbn = strtolower( ltrim( self::literal_text( $cb[1] ), '\\' ) );
						if ( isset( $fns[ $cbn ] ) ) {
							$hits[] = array( 'label' => $fns[ $cbn ] . ' (as a callback)', 'detail' => $cbn );
						}
					}
					if ( 'preg_replace_callback_array' === $name && $arr ) {
						foreach ( self::scan_callback_map( $t, $j ) as $hit ) {
							$hits[] = $hit;
						}
					}
				}
			}
		}
		return $hits;
	}

	/**
	 * Literal argument text of a call, or null when it is not fixed text
	 * (variables, function calls, concatenation of non-literals).
	 *
	 * @param array $t   Tokens.
	 * @param int   $i   Function name index.
	 * @param int   $pos Argument position.
	 * @return string|null
	 */
	private static function call_literal_arg( $t, $i, $pos ) {
		$start = self::arg_start( $t, $i, $pos );
		if ( $start < 0 ) {
			return null;
		}
		$out = '';
		$val = false;
		$n   = count( $t );
		for ( $k = $start; $k < $n; $k++ ) {
			list( $id, $text ) = $t[ $k ];
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$out .= self::literal_text( $text );
				$val  = true;
				continue;
			}
			if ( '.' === $text && 0 === $id ) {
				continue;
			}
			if ( ',' === $text || ')' === $text ) {
				break;
			}
			return null;
		}
		return $val ? $out : null;
	}

	/**
	 * Option name detail for an option write, '*' for caches and transients,
	 * or '' when the name cannot be read.
	 *
	 * @param string $name Function name.
	 * @param array  $t    Tokens.
	 * @param int    $i    Name index.
	 * @return string
	 */
	private static function option_call_detail( $name, $t, $i ) {
		$any = array( 'wp_load_alloptions', 'wp_cache_set', 'wp_cache_replace', 'wp_cache_delete', 'wp_cache_flush', 'set_site_transient', 'set_transient', 'delete_transient', 'delete_site_transient' );
		if ( in_array( $name, $any, true ) ) {
			return '*';
		}
		$pos = in_array( $name, array( 'update_network_option', 'add_network_option', 'delete_network_option' ), true ) ? 1 : 0;
		$arg = self::call_literal_arg( $t, $i, $pos );
		return null === $arg ? '' : $arg;
	}

	/**
	 * Fixed path of an include/require expression, or null when the path
	 * depends on a variable or other expression.
	 *
	 * @param array $t     Tokens.
	 * @param int   $start First token after include/require.
	 * @return string|null
	 */
	private static function include_path_text( $t, $start ) {
		$out  = '';
		$val  = false;
		$n    = count( $t );
		$open = true;
		for ( $k = $start; $k < $n; $k++ ) {
			list( $id, $text ) = $t[ $k ];
			if ( ';' === $text || T_CLOSE_TAG === $id ) {
				break;
			}
			if ( $open && '(' === $text ) {
				continue;
			}
			$open = false;
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$out .= self::literal_text( $text );
				$val  = true;
				continue;
			}
			if ( T_STRING === $id ) {
				$up = strtoupper( $text );
				if ( 'ABSPATH' === $up ) {
					$out .= defined( 'ABSPATH' ) ? ABSPATH : '';
					$val  = true;
					continue;
				}
				if ( 'WPINC' === $up ) {
					$out .= defined( 'WPINC' ) ? WPINC : '';
					$val  = true;
					continue;
				}
				return null;
			}
			if ( '.' === $text || ( ')' === $text && 0 === $id ) ) {
				continue;
			}
			return null;
		}
		return $val ? $out : null;
	}

	/**
	 * Static scan of snippet code. Returns the matched labels, or null when
	 * the code cannot be parsed (which parks too). PHP is tokenised; HTML is
	 * tokenised as a PHP template (Code Snippets can run PHP inside content
	 * snippets) and also checked for script, frames, forms, handlers and
	 * off-site resources; JS for network, eval, cookie and admin-endpoint
	 * use; CSS for imports, off-site url() and script-capable properties.
	 *
	 * @param string $code Code.
	 * @param string $type php, html, js or css.
	 * @return string[]|null
	 */
	public static function scan_snippet( $code, $type = 'php' ) {
		$findings = self::scan_snippet_findings( $code, $type );
		if ( null === $findings ) {
			return null;
		}
		$labels = array();
		foreach ( $findings as $finding ) {
			$labels[] = $finding['label'];
		}
		return array_values( array_unique( $labels ) );
	}

	/**
	 * Static scan findings: one entry with label and readable detail per
	 * hit. Labels match scan_snippet(); details name the option, table,
	 * class, hook or path where the scan can read it.
	 *
	 * @param string $code Code.
	 * @param string $type php, html, js or css.
	 * @return array<int,array{label:string,detail:string}>|null
	 */
	public static function scan_snippet_findings( $code, $type = 'php' ) {
		$code   = (string) $code;
		$type   = in_array( $type, array( 'php', 'html', 'js', 'css' ), true ) ? $type : 'php';
		$findings = array();
		$inline   = '';
		if ( 'php' === $type || 'html' === $type ) {
			try {
				$raw = token_get_all( ( 'php' === $type ? "<?php\n" : '' ) . $code, TOKEN_PARSE );
			} catch ( Throwable $e ) {
				return null;
			}
			$findings = self::scan_tokens( $raw );
			if ( 'php' === $type ) {
				foreach ( $raw as $tok ) {
					if ( is_array( $tok ) && T_INLINE_HTML === $tok[0] ) {
						$inline .= $tok[1];
					}
				}
			}
		}
		// Comment-stripped copy for the regex subjects below. The token
		// scan above already ignores T_COMMENT/T_DOC_COMMENT, but the
		// patterns below run on raw text: without stripping, a keyword
		// sitting in a comment (or after the real payload) would flag a
		// snippet whose code is clean. Stripping is token-exact for PHP
		// (and the PHP sections of HTML); inline HTML the PHP tag emits
		// additionally loses <!-- --> comments, which cannot execute.
		// JS/CSS have no exact tokenizer here, so their regex subjects
		// stay verbatim rather than risk a naive strip eating a URL or
		// a regex literal and hiding a real hit.
		$stripped = null;
		if ( ( 'php' === $type || 'html' === $type ) && isset( $raw ) && is_array( $raw ) ) {
			$stripped = '';
			foreach ( $raw as $tok ) {
				if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$stripped .= is_array( $tok ) ? $tok[1] : $tok;
			}
		}
		// The normalised copy joins 'UPD' . 'ATE' and decodes chr(95), so
		// concat-split keywords and settings names still match.
		$base     = null !== $stripped ? $stripped : $code;
		$norm     = self::normalize_code( $base );
		$subjects = array( $base );
		if ( $norm !== $base ) {
			$subjects[] = $norm;
		}
		$patterns = 'php' === $type ? self::snippet_patterns() : array_merge( self::web_patterns( $type ), array( 'second shift settings' => '/bt_?mcp|bt-mcp|yolo_ack/i' ) );
		if ( 'html' === $type && preg_match( '/<\?/', $code ) ) {
			$patterns += self::snippet_patterns();
		}
		foreach ( $subjects as $subject ) {
			foreach ( $patterns as $label => $regex ) {
				$m = preg_match( $regex, $subject );
				if ( false === $m ) {
					return null;
				}
				if ( $m ) {
					$findings[] = self::pattern_finding( $label, $norm );
				}
			}
		}
		if ( '' !== trim( $inline ) ) {
			// A PHP snippet that closes the tag can emit HTML/JS that runs
			// in visitors' browsers: scan the inline part as HTML too.
			// HTML comments are inert markup, so they are stripped first
			// (non-greedy: a commented-out script tag must not flag).
			$inline_subjects = array( preg_replace( '/<!--.*?-->/s', '', $inline ) );
			$inline_norm     = self::normalize_code( $inline_subjects[0] );
			if ( $inline_norm !== $inline_subjects[0] ) {
				$inline_subjects[] = $inline_norm;
			}
			$html_patterns = array_merge( self::web_patterns( 'html' ), array( 'second shift settings' => '/bt_?mcp|bt-mcp|yolo_ack/i' ) );
			foreach ( $inline_subjects as $subject ) {
				foreach ( $html_patterns as $label => $regex ) {
					$m = preg_match( $regex, $subject );
					if ( false === $m ) {
						return null;
					}
					if ( $m ) {
						$findings[] = array( 'label' => $label, 'detail' => '' );
					}
				}
			}
		}
		$site = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( 'php' === $type || 'html' === $type ) {
			// Remote calls to a host other than this site.
			foreach ( $subjects as $subject ) {
				if ( preg_match_all( '/\b(wp_remote_[a-z_]+|wp_safe_remote_[a-z_]+|curl_[a-z_]+|download_url)\s*\(([^;]*)/i', $subject, $m, PREG_SET_ORDER ) ) {
					foreach ( $m as $call ) {
						$host = '';
						if ( preg_match( '#https?://([^/\'"\s:]+)#i', $call[2], $h ) ) {
							$host = strtolower( $h[1] );
						}
						if ( '' === $host || $host !== $site ) {
							$findings[] = array( 'label' => 'remote call to a non-site host', 'detail' => $host );
							break;
						}
					}
				}
			}
		}
		// Off-site resources the browser would load (or post to), including
		// inline HTML a PHP snippet emits after closing the PHP tag.
		$offsite_subjects = array();
		if ( 'php' !== $type ) {
			$offsite_subjects = $subjects;
			$res_type = $type;
		} elseif ( '' !== trim( $inline ) ) {
			$offsite_subjects = $inline_subjects;
			$res_type = 'html';
		}
		if ( $offsite_subjects ) {
			// Off-site resources the browser would load (or post to).
			$res = array(
				'css'  => '/(?:url\s*\(|@import)\s*[\'"]?\s*(?:https?:)?\/\/([^\/\'"\s:)]+)/i',
				'html' => '/(?:\b(?:src|action|formaction|data|poster|srcset)\s*=\s*[\'"]?|url\s*\(\s*[\'"]?|@import\s+[\'"]?)\s*(?:https?:)?\/\/([^\/\'"\s:)>]+)/i',
				'js'   => '/[\'"`]\s*(?:https?:|wss?:)?\/\/([^\/\'"`\s:)>]+)/i',
			);
			foreach ( $offsite_subjects as $subject ) {
				if ( preg_match_all( $res[ $res_type ], $subject, $m ) ) {
					foreach ( $m[1] as $host ) {
						if ( strtolower( $host ) !== $site ) {
							$findings[] = array( 'label' => 'off-site resource', 'detail' => (string) $host );
							break;
						}
					}
				}
			}
		}
		$mail_host = self::mail_host_in_text( $norm );
		if ( '' !== $mail_host && self::has_network_finding( $findings ) ) {
			$findings[] = array( 'label' => 'sending email', 'detail' => $mail_host );
		}
		return $findings;
	}

	/**
	 * Pattern finding with its detail where one can be read.
	 *
	 * @param string $label   Pattern label.
	 * @param string $subject Normalised subject.
	 * @return array{label:string,detail:string}
	 */
	private static function pattern_finding( $label, $subject ) {
		$detail = '';
		if ( 'wp_delete_*' === $label ) {
			$names = array();
			if ( preg_match_all( '/\b(wp_delete_[a-z_]+)\s*\(/i', $subject, $m ) ) {
				$names = array_unique( array_map( 'strtolower', $m[1] ) );
			}
			$detail = implode( ',', $names );
		} elseif ( 'dangerous class' === $label ) {
			$names = array();
			if ( preg_match_all( '/\bnew\s+([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)\s*\(/i', $subject, $m ) ) {
				foreach ( $m[1] as $name ) {
					$chunks = explode( '\\', strtolower( $name ) );
					$short  = (string) end( $chunks );
					if ( in_array( $short, self::snippet_dangerous_classes(), true ) ) {
						$names[] = $short;
					}
				}
			}
			$detail = implode( ',', array_unique( $names ) );
		} elseif ( 'wpdb destructive query' === $label ) {
			$tables = self::db_tables( $subject );
			$detail = null === $tables ? '' : implode( ',', $tables );
		}
		return array( 'label' => $label, 'detail' => (string) $detail );
	}

	/**
	 * Table names a snippet's database access names, or null when a table
	 * cannot be read.
	 *
	 * @param string $subject Normalised subject.
	 * @return string[]|null
	 */
	private static function db_tables( $subject ) {
		$tables = array();
		$w      = '(?:\$wpdb|\$GLOBALS\s*\[\s*[\'"]wpdb[\'"]\s*\])';
		$table_calls = preg_match_all( '/' . $w . '\s*->\s*(?:delete|insert|update|replace)\s*\(/i', $subject );
		$named_calls = 0;
		if ( preg_match_all( '/' . $w . '\s*->\s*(?:delete|insert|update|replace)\s*\(\s*(' . $w . '\s*->\s*[A-Za-z_]+|\'[^\']*\')/i', $subject, $m ) ) {
			foreach ( $m[1] as $token ) {
				$name = self::table_name_from_token( $token );
				if ( null === $name ) {
					return null;
				}
				$tables[] = $name;
				$named_calls++;
			}
		}
		if ( $named_calls < (int) $table_calls ) {
			return null;
		}
		$query_calls = preg_match_all( '/' . $w . '\s*->\s*query\s*\(/i', $subject );
		$read_calls  = 0;
		if ( preg_match_all( '/' . $w . '\s*->\s*query\s*\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/i', $subject, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$sql   = isset( $hit[1] ) && '' !== $hit[1] ? $hit[1] : ( isset( $hit[2] ) ? $hit[2] : '' );
				$names = self::sql_tables( stripcslashes( $sql ) );
				if ( null === $names ) {
					return null;
				}
				$tables = array_merge( $tables, $names );
				$read_calls++;
			}
		}
		if ( $read_calls < (int) $query_calls ) {
			return null;
		}
		$raw = self::sql_tables_from_text( $subject );
		if ( null !== $raw ) {
			$tables = array_merge( $tables, $raw );
		}
		return $tables ? array_values( array_unique( $tables ) ) : null;
	}

	/**
	 * Table name from a wpdb property or quoted literal.
	 *
	 * @param string $token Token.
	 * @return string|null
	 */
	private static function table_name_from_token( $token ) {
		$token = trim( (string) $token );
		if ( preg_match( '/^(?:\$wpdb|\$GLOBALS\s*\[\s*[\'"]wpdb[\'"]\s*\])\s*->\s*([A-Za-z_]+)$/i', $token, $m ) ) {
			return strtolower( $m[1] );
		}
		$token = trim( $token, "'\"" );
		if ( '' === $token || preg_match( '/[${}\s]/', $token ) ) {
			return null;
		}
		return strtolower( str_replace( '`', '', $token ) );
	}

	/**
	 * Tables named by SQL text, or null when the SQL names none.
	 *
	 * @param string $sql SQL.
	 * @return string[]|null
	 */
	private static function sql_tables( $sql ) {
		$sql = str_replace( array( '`', '"' ), '', (string) $sql );
		if ( ! preg_match_all( '/\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+(?:IF\s+EXISTS\s+)?([A-Za-z0-9_$.\-{}]+)/i', $sql, $m ) ) {
			return null;
		}
		$out = array();
		foreach ( $m[1] as $table ) {
			if ( preg_match( '/\{\$wpdb->(?:base_)?prefix\}([A-Za-z0-9_]+)/i', $table, $pre ) ) {
				$out[] = strtolower( $pre[1] );
				continue;
			}
			if ( preg_match( '/\{\$wpdb->([a-z_]+)\}/i', $table, $pre ) ) {
				if ( 'prefix' === strtolower( $pre[1] ) || 'base_prefix' === strtolower( $pre[1] ) ) {
					return null;
				}
				$out[] = strtolower( $pre[1] );
				continue;
			}
			if ( false !== strpos( $table, '$' ) || false !== strpos( $table, '{' ) ) {
				return null;
			}
			$out[] = strtolower( trim( $table, '.' ) );
		}
		return $out ? array_values( array_unique( $out ) ) : null;
	}

	/**
	 * Raw SQL table names found anywhere in a subject.
	 *
	 * @param string $subject Subject.
	 * @return string[]|null
	 */
	private static function sql_tables_from_text( $subject ) {
		if ( ! preg_match_all( '/\b(?:DROP|TRUNCATE|ALTER)\s+TABLE\s+(?:IF\s+EXISTS\s+)?([A-Za-z0-9_$.\-{}]+)/i', $subject, $m ) ) {
			return null;
		}
		return self::sql_tables( 'TABLE ' . implode( ' TABLE ', $m[1] ) );
	}

	/**
	 * Whether the findings include a call that reaches the network.
	 *
	 * @param array $findings Findings.
	 * @return bool
	 */
	private static function has_network_finding( $findings ) {
		$labels = array( 'network', 'remote call to a non-site host', 'network request', 'off-site resource' );
		foreach ( $findings as $finding ) {
			if ( in_array( $finding['label'], $labels, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Known mail service host found in text, or ''.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function mail_host_in_text( $text ) {
		if ( ! preg_match_all( '/[A-Za-z0-9][A-Za-z0-9.\-]*\.[A-Za-z]{2,}/', (string) $text, $m ) ) {
			return '';
		}
		foreach ( $m[0] as $host ) {
			if ( self::is_mail_host( $host ) ) {
				return strtolower( $host );
			}
		}
		return '';
	}

	/**
	 * Whether a host is a known mail service.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_mail_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host ) {
			return false;
		}
		$domains = array( 'sendgrid.net', 'sendgrid.com', 'mailgun.org', 'mailgun.net', 'postmarkapp.com', 'brevo.com', 'sendinblue.com', 'mailchimp.com', 'mandrillapp.com', 'sparkpost.com', 'sparkpostmail.com', 'resend.com' );
		foreach ( $domains as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( '.' . $domain ) ) === '.' . $domain ) {
				return true;
			}
		}
		if ( preg_match( '/(^|\.)email(-smtp)?\.[a-z0-9-]+\.amazonaws\.com$/', $host ) || 'email.amazonaws.com' === $host ) {
			return true;
		}
		return false;
	}

	/**
	 * Patterns for JS, CSS and HTML snippets (code that runs in visitors'
	 * and admins' browsers, with their cookies and nonces).
	 *
	 * @param string $type js, css or html.
	 * @return array Label => regex.
	 */
	public static function web_patterns( $type ) {
		$js = array(
			'network request'         => '/\b(fetch|XMLHttpRequest|sendBeacon|WebSocket|EventSource|importScripts|RTCPeerConnection)\b|\$\s*\.\s*(ajax|post|get|getJSON|getScript|load)\s*\(|\bjQuery\s*\.\s*(ajax|post|get|getJSON|getScript)\s*\(|\.\s*load\s*\(\s*[\'"`]|\bwp\s*\.\s*(apiFetch|ajax)\b|\bimport\s*\(|\bnew\s+Image\b|\.\s*src\s*=|\blocation(\.href)?\s*=|\bwindow\s*\.\s*open\s*\(|\.\s*submit\s*\(/i',
			'script execution'        => '/\beval\s*\(|(?-i:\bFunction\s*\()|\bnew\s+Function\b|\bset(Timeout|Interval)\s*\(\s*[\'"`]|\bdocument\s*\.\s*write|\binnerHTML\b|\bouterHTML\b|insertAdjacentHTML|createElement\s*\(\s*[\'"`](script|iframe|form|object|embed)|createContextualFragment|\bjavascript\s*:/i',
			'cookie or storage'       => '/document\s*\.\s*cookie|localStorage|sessionStorage|indexedDB|navigator\s*\.\s*credentials|\bcookieStore\b/i',
			'admin or REST endpoint'  => '/admin-ajax|admin-post|options(-general)?\.php|wp-admin|wp-json|rest_route|_wpnonce|wpApiSettings|X-WP-Nonce|wp-login|\bwp\s*\.\s*(apiFetch|ajax)\b/i',
		);
		$css = array(
			'script-capable css'      => '/expression\s*\(|behavior\s*:|-moz-binding|javascript\s*:|vbscript\s*:/i',
			'css import'              => '/@import/i',
		);
		$html = array(
			'script or embed tag'     => '/<\s*(script|iframe|frame|frameset|object|embed|applet|base|form|meta|link|svg|math|portal)\b/i',
			// Covers no-whitespace attributes (<img/src=x/onerror=...>) and JSON-style handler keys.
			'inline event handler'    => '/(?:\bon[a-z]{2,}\s*=|[{\[,]\s*["\']on[a-z]{2,}["\']\s*:)/i',
			'framework event binding' => '/<[^>]*(?:\bv-(?:on|html)\s*:?[a-z.-]*\s*=|\s@[a-z0-9.-]+\s*=|\bx-(?:html|init|bind)\b|\bng-(?:app|init|click|load|bind-html-compile)\b|\s\[[a-z-]+\]\s*=|\s\([a-z-]+\)\s*=)/i',
			'script url'              => '/\b(?:javascript|vbscript)\s*:|data\s*:\s*(?:text\/html|image\/svg\+xml)/i',
			'shortcode php'           => '/\[\s*code_snippet\b[^\]]*\bphp\s*=/i',
		);
		if ( 'js' === $type ) {
			return $js;
		}
		if ( 'css' === $type ) {
			return $css;
		}
		return $html + $css + array(
			'script execution'       => $js['script execution'],
			'network request'        => $js['network request'],
			'admin or REST endpoint' => $js['admin or REST endpoint'],
		);
	}

	/**
	 * B6 wp_activate_snippet: every snippet type is scanned (PHP, HTML,
	 * JS, CSS); a hit or a scan that cannot parse parks.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_b6( $args, $mode = null ) {
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php' ) ) {
			require_once BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php';
		}
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) || '' !== BT_MCP_Snippets_Adapter::unavailable_reason() ) {
			// The handler refuses with snippets_unavailable; nothing can run.
			return self::run( 'B6', 'Code Snippets unavailable; the handler refuses.' );
		}
		$health = ! array_key_exists( 'health_check', $args ) || self::truthy( $args['health_check'] );
		if ( ! $health ) {
			return self::park( 'B6', 'health_check false is not allowed: a snippet activation keeps the site check on.', true );
		}
		$raw     = isset( $args['id'] ) ? $args['id'] : null;
		$id      = is_int( $raw ) ? $raw : ( is_string( $raw ) && ctype_digit( trim( $raw ) ) ? (int) trim( $raw ) : 0 );
		$snippet = $id > 0 ? BT_MCP_Snippets_Adapter::find( $id ) : null;
		if ( ! $snippet ) {
			return self::run( 'B6', 'No such snippet; the handler refuses.' );
		}
		$type = (string) BT_MCP_Snippets_Adapter::type_for_scope( (string) $snippet->scope );
		if ( 'cond' === $type ) {
			return self::run( 'B6', 'Condition snippet; the handler refuses.' );
		}
		$label = in_array( $type, array( 'php', 'html', 'js', 'css' ), true ) ? strtoupper( $type ) : 'PHP';
		$hits  = self::scan_snippet( (string) $snippet->code, $type );
		if ( null === $hits ) {
			return self::park( 'B6', 'The ' . $label . ' snippet scan could not parse the code.', true );
		}
		$mode = null === $mode ? BT_MCP_Capabilities::mode() : (string) $mode;
		if ( 'yolo' === $mode ) {
			if ( class_exists( 'BT_MCP_Snippet_Check' ) ) {
				$decision = BT_MCP_Snippet_Check::yolo_decision( (string) $snippet->code, $type );
				if ( ! $decision['allowed'] ) {
					return self::park( 'B6', $decision['reason'], true );
				}
				return self::run( 'B6', 'The ' . $label . ' snippet is allowed in YOLO.' );
			}
			if ( $hits ) {
				return self::park( 'B6', $label . ' snippet uses: ' . implode( ', ', $hits ) . '.', true );
			}
			return self::run( 'B6', 'Clean ' . $label . ' snippet in YOLO.' );
		}
		if ( $hits ) {
			return self::park( 'B6', $label . ' snippet uses: ' . implode( ', ', $hits ) . '.', true );
		}
		$in_smart = 'smart' === $mode;
		if ( $in_smart ) {
			$is_script = in_array( $type, array( 'php', 'js' ), true )
				|| ( 'html' === $type && self::html_has_script( (string) $snippet->code ) );
			if ( $is_script ) {
				$switch = class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'run_php_js' );
				if ( $switch ) {
					return self::run( 'B6', 'The ' . $label . ' snippet is clean and "Run PHP and JavaScript without asking" is on.' );
				}
				return self::park( 'B6', $label . ' snippet activation waits for the owner in Smart: approval is bound to this snippet\'s code, and a changed snippet waits again.' );
			}
		}
		return self::run( 'B6', 'The ' . $label . ' snippet is clean.' );
	}

	/**
	 * Whether HTML carries executable script in any common form (raw tag,
	 * event handler, script URL or JSON-style handler key).
	 *
	 * @param string $code HTML code.
	 * @return bool
	 */
	private static function html_has_script( $code ) {
		if ( false !== strpos( (string) $code, '<?' ) ) {
			return true;
		}
		return (bool) preg_match(
			'/<[^>]*(?:\bon[a-z]{2,}\s*=|[{\[,]\s*["\']on[a-z]{2,}["\']\s*:)|\b(?:javascript|vbscript)\s*:|data\s*:\s*(?:text\/html|image\/svg\+xml)|\bv-(?:on|html)\s*:?[a-z.-]*\s*=|\s@[a-z0-9.-]+\s*=|\bx-(?:html|init|bind)\b/i',
			(string) $code
		);
	}

	/**
	 * B7 updates: a covering snapshot inside the effective window.
	 *
	 * @param string $kind   plugin or theme.
	 * @param string $target Plugin file or stylesheet.
	 * @return array
	 */
	private static function rule_b7( $kind, $target ) {
		if ( ! function_exists( 'bt_mcp_snapshot_provider' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php' ) ) {
			require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php';
		}
		if ( ! function_exists( 'bt_mcp_snapshot_provider' ) ) {
			return self::park( 'B7', 'No snapshot provider code is loaded, so no snapshot can cover this update.' );
		}
		$provider = bt_mcp_snapshot_provider();
		$features = $provider->features();
		if ( empty( $features['full_snapshots'] ) ) {
			return self::park( 'B7', 'Core-only site (no UpdraftPlus): an update has no full snapshot to roll back to.' );
		}
		$window = BT_MCP_Capabilities::effective_snapshot_window();
		if ( $window <= 0 ) {
			$window = 1440;
		}
		$ok = bt_mcp_snapshot_gate_check( $provider, $kind, $target, $window );
		if ( true === $ok ) {
			return self::run( 'B7', 'A covering snapshot exists.' );
		}
		return self::park( 'B7', 'No finished backup from the last ' . $window . ' minutes covers this update. Make a full backup first, and the update will run without approval.' );
	}

	/**
	 * U1-U6: force deletes.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return array
	 */
	private static function rule_force( $tool, $args ) {
		$map  = array(
			'wp_delete_post'     => 'U1',
			'wp_delete_page'     => 'U2',
			'wp_delete_media'    => 'U3',
			'wp_delete_cpt_item' => 'U4',
			'wp_delete_block'    => 'U5',
			'wp_delete_comment'  => 'U6',
		);
		$rule = $map[ $tool ];
		if ( array_key_exists( 'force', $args ) && self::truthy( $args['force'] ) ) {
			return self::park( $rule, 'Permanent delete (force). A trash delete runs now: repeat with force: false if trash is enough.' );
		}
		$days = defined( 'EMPTY_TRASH_DAYS' ) ? (int) EMPTY_TRASH_DAYS : 30;
		if ( $days <= 0 ) {
			// Every handler's trash path refuses (bt_mcp_trash_disabled).
			return self::run( $rule, 'Trash is disabled (EMPTY_TRASH_DAYS is 0): the handler refuses a non-forced delete and changes nothing.' );
		}
		// Non-forced deletes that core still makes permanent park like force.
		if ( 'U3' === $rule && ! ( defined( 'MEDIA_TRASH' ) && MEDIA_TRASH ) ) {
			return self::park( 'U3', 'Permanent delete: media trash is off on this site (MEDIA_TRASH), so WordPress deletes the attachment for good even with force: false.' );
		}
		if ( 'U6' === $rule ) {
			$status = self::comment_status( $args );
			if ( 'trash' === $status || 'spam' === $status ) {
				return self::park( 'U6', 'Permanent delete: the comment is already in ' . $status . ', and WordPress deletes a ' . $status . ' comment for good even with force: false.' );
			}
		}
		return self::run( $rule, 'Trash delete.' );
	}

	/**
	 * Raw comment_approved of the comment a U6 call targets ('' when absent),
	 * resolved the way the handler resolves it (id, then comment_id).
	 *
	 * @param array $args Args.
	 * @return string
	 */
	private static function comment_status( $args ) {
		if ( ! function_exists( 'get_comment' ) ) {
			return '';
		}
		foreach ( array( 'id', 'comment_id' ) as $key ) {
			if ( isset( $args[ $key ] ) && is_numeric( $args[ $key ] ) && absint( $args[ $key ] ) > 0 ) {
				$comment = get_comment( absint( $args[ $key ] ) );
				return $comment ? (string) $comment->comment_approved : '';
			}
		}
		return '';
	}

	/**
	 * U7 wp_delete_menu: item-count cap.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	private static function rule_u7( $args ) {
		$raw = isset( $args['menu_id'] ) ? $args['menu_id'] : ( isset( $args['id'] ) ? $args['id'] : 0 );
		$id  = is_scalar( $raw ) ? absint( $raw ) : 0;
		if ( $id > 0 && function_exists( 'wp_get_nav_menu_object' ) ) {
			$menu = wp_get_nav_menu_object( $id );
			if ( $menu && (int) $menu->count > self::MENU_ITEMS_MAX ) {
				return self::park( 'U7', 'The menu has ' . (int) $menu->count . ' items (over ' . self::MENU_ITEMS_MAX . ').' );
			}
		}
		return self::run( 'U7', 'Restorable from the undo ledger.' );
	}

	/**
	 * U10-U12 term deletes: count cap.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return array
	 */
	private static function rule_terms( $tool, $args ) {
		$rule = array(
			'wp_delete_category' => 'U10',
			'wp_delete_tag'      => 'U11',
			'wp_delete_term'     => 'U12',
		)[ $tool ];
		// Resolved the way the handler resolves it (id aliases or slug).
		$term = function_exists( 'bt_mcp_capture_term_target' ) ? bt_mcp_capture_term_target( $args, $tool ) : null;
		if ( $term ) {
			if ( (int) $term->count > self::TERM_COUNT_MAX ) {
				return self::park( $rule, 'The term is on ' . (int) $term->count . ' objects (over ' . self::TERM_COUNT_MAX . ').' );
			}
		}
		return self::run( $rule, 'Restorable from the undo ledger.' );
	}

	/**
	 * U14-U15 meta deletes: all rows of a large key.
	 *
	 * @param string $tool Tool.
	 * @param array  $args Args.
	 * @return array
	 */
	private static function rule_meta( $tool, $args ) {
		$rule = 'wp_delete_term_meta' === $tool ? 'U14' : 'U15';
		if ( array_key_exists( 'value', $args ) && null !== $args['value'] ) {
			return self::run( $rule, 'One value of the key.' );
		}
		$key = isset( $args['key'] ) && is_scalar( $args['key'] ) ? (string) $args['key'] : '';
		if ( '' === $key ) {
			return self::run( $rule, 'No key; the handler refuses.' );
		}
		if ( 'U14' === $rule ) {
			$term = function_exists( 'bt_mcp_capture_term_target' ) ? bt_mcp_capture_term_target( $args, $tool ) : null;
			$rows = $term && function_exists( 'get_term_meta' ) ? get_term_meta( (int) $term->term_id, $key, false ) : array();
		} else {
			$raw  = isset( $args['post_id'] ) ? $args['post_id'] : ( isset( $args['id'] ) ? $args['id'] : 0 );
			$rows = is_scalar( $raw ) && function_exists( 'get_post_meta' ) ? get_post_meta( (int) $raw, $key, false ) : array();
		}
		if ( count( (array) $rows ) > self::META_ROWS_MAX ) {
			return self::park( $rule, 'Deleting every row of a key with ' . count( (array) $rows ) . ' rows (over ' . self::META_ROWS_MAX . ').' );
		}
		return self::run( $rule, 'Restorable from the undo ledger.' );
	}
}
