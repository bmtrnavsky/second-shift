<?php
/**
 * Code Snippets tools: wp_list_snippets, wp_get_snippet, wp_save_snippet,
 * wp_activate_snippet, wp_deactivate_snippet.
 *
 * Code Snippets registers no abilities, so these are hand-built. WordPress
 * core has no snippet feature and therefore no fallback: when the plugin (or a
 * function these tools need) is missing, every tool says so and changes
 * nothing. Only BT_MCP_Snippets_Adapter names Code Snippets functions; the
 * handlers talk to the adapter.
 *
 * No snippet code ever runs inside an MCP request. save_snippet() test-runs an
 * active PHP snippet with eval(), so it is only used to create (always
 * inactive); updates write the columns directly. PHP is checked statically
 * (TOKEN_PARSE plus the plugin's own Validator). After an activation the site
 * itself is fetched once over HTTP; the snippet runs there as it would for any
 * visitor, and a failing page deactivates it again.
 *
 * Borrow: the tool set and the locked / not-found rules follow Royal MCP
 * 1.5.11 includes/Integrations/CodeSnippets.php (GPL-2.0-or-later); rewritten,
 * not copied, and extended with create, code edits and activation.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../tools/class-bt-mcp-handlers-system-base.php';

if ( ! defined( 'BT_MCP_SNIPPET_MAX_CODE' ) ) {
	define( 'BT_MCP_SNIPPET_MAX_CODE', 262144 );
}
if ( ! defined( 'BT_MCP_SNIPPET_BACKUPS_OPTION' ) ) {
	define( 'BT_MCP_SNIPPET_BACKUPS_OPTION', 'bt_mcp_snippet_backups' );
}
if ( ! defined( 'BT_MCP_SNIPPET_BACKUPS_MAX' ) ) {
	define( 'BT_MCP_SNIPPET_BACKUPS_MAX', 20 );
}
if ( ! defined( 'BT_MCP_SNIPPET_BACKUP_TTL' ) ) {
	define( 'BT_MCP_SNIPPET_BACKUP_TTL', 7 * DAY_IN_SECONDS );
}
if ( ! defined( 'BT_MCP_SNIPPET_MASK' ) ) {
	define( 'BT_MCP_SNIPPET_MASK', '[REDACTED]' );
}

/**
 * The only code that calls Code Snippets. Every method assumes available()
 * returned true.
 */
class BT_MCP_Snippets_Adapter {

	/**
	 * Functions and classes the tools rely on.
	 *
	 * @return string[]
	 */
	public static function required() {
		return array(
			'Code_Snippets\\code_snippets',
			'Code_Snippets\\get_snippets',
			'Code_Snippets\\get_snippet',
			'Code_Snippets\\save_snippet',
			'Code_Snippets\\activate_snippet',
			'Code_Snippets\\deactivate_snippet',
			'Code_Snippets\\delete_snippet',
			'Code_Snippets\\clean_snippets_cache',
		);
	}

	/**
	 * Empty string when usable, otherwise the reason it is not.
	 *
	 * @return string
	 */
	public static function unavailable_reason() {
		if ( ! function_exists( 'Code_Snippets\\code_snippets' ) ) {
			return 'the Code Snippets plugin is not active on this site';
		}
		$missing = array();
		foreach ( self::required() as $fn ) {
			if ( ! function_exists( $fn ) ) {
				$missing[] = substr( $fn, strlen( 'Code_Snippets\\' ) ) . '()';
			}
		}
		if ( ! class_exists( 'Code_Snippets\\Model\\Snippet' ) ) {
			$missing[] = 'Model\\Snippet';
		}
		if ( $missing ) {
			return 'Code Snippets ' . self::version() . ' lacks ' . implode( ', ', $missing );
		}
		return '';
	}

	/**
	 * Plugin version string.
	 *
	 * @return string
	 */
	public static function version() {
		return defined( 'CODE_SNIPPETS_VERSION' ) ? (string) CODE_SNIPPETS_VERSION : 'unknown';
	}

	/**
	 * Capability the plugin itself requires to manage snippets.
	 *
	 * @return string
	 */
	public static function cap() {
		if ( function_exists( 'Code_Snippets\\code_snippets' ) ) {
			$plugin = \Code_Snippets\code_snippets();
			if ( is_object( $plugin ) && method_exists( $plugin, 'get_cap' ) ) {
				return (string) $plugin->get_cap();
			}
		}
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Site-wide snippets table name.
	 *
	 * @return string
	 */
	public static function table() {
		return (string) \Code_Snippets\code_snippets()->db->get_table_name( false );
	}

	/**
	 * All site-wide snippets.
	 *
	 * @return array Snippet objects.
	 */
	public static function all() {
		return (array) \Code_Snippets\get_snippets( array(), false );
	}

	/**
	 * One snippet, or null when the id does not exist.
	 *
	 * @param int $id Snippet id.
	 * @return object|null
	 */
	public static function find( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$snippet = \Code_Snippets\get_snippet( $id, false );
		if ( ! is_object( $snippet ) || (int) $snippet->id !== $id ) {
			return null;
		}
		return $snippet;
	}

	/**
	 * Read one snippet past the plugin's object cache.
	 *
	 * @param int $id Snippet id.
	 * @return object|null
	 */
	public static function fresh( $id ) {
		\Code_Snippets\clean_snippets_cache( self::table() );
		return self::find( $id );
	}

	/**
	 * The plugin's own wrapper stripping (fences, open tags), so a hash taken
	 * before the write matches what the plugin stores.
	 *
	 * @param string $code Code.
	 * @param string $type Snippet type.
	 * @return string
	 */
	public static function normalize( $code, $type ) {
		if ( function_exists( 'Code_Snippets\\normalize_snippet_code' ) ) {
			return (string) \Code_Snippets\normalize_snippet_code( (string) $code, (string) $type );
		}
		return (string) $code;
	}

	/**
	 * Type for a scope.
	 *
	 * @param string $scope Scope.
	 * @return string
	 */
	public static function type_for_scope( $scope ) {
		return (string) \Code_Snippets\Model\Snippet::get_type_from_scope( (string) $scope );
	}

	/**
	 * Scopes a snippet can be saved with (conditions are a Pro object, not code).
	 *
	 * @return string[]
	 */
	public static function scopes() {
		$all = (array) \Code_Snippets\Model\Snippet::get_all_scopes();
		return array_values( array_diff( array_map( 'strval', $all ), array( 'condition' ) ) );
	}

	/**
	 * Run the plugin's static Validator (token scan for redeclarations). It
	 * never executes the code.
	 *
	 * @param string $code PHP code.
	 * @return array|false Error array or false when clean / Validator absent.
	 */
	public static function validator( $code ) {
		if ( ! class_exists( 'Code_Snippets\\Utils\\Validator' ) ) {
			return false;
		}
		$validator = new \Code_Snippets\Utils\Validator( (string) $code );
		$result    = $validator->validate();
		return is_array( $result ) ? $result : false;
	}

	/**
	 * Insert a new, inactive snippet. save_snippet() only test-runs code when
	 * the snippet is active, so active is forced false here.
	 *
	 * @param array $fields name, description, code, tags, scope, priority.
	 * @return int New id, 0 on failure.
	 */
	public static function create( $fields ) {
		$snippet = new \Code_Snippets\Model\Snippet(
			array(
				'name'     => $fields['name'],
				'desc'     => $fields['description'],
				'code'     => $fields['code'],
				'tags'     => $fields['tags'],
				'scope'    => $fields['scope'],
				'priority' => $fields['priority'],
				'active'   => false,
				'network'  => false,
			)
		);
		$snippet->active = false;
		$saved           = \Code_Snippets\save_snippet( $snippet );
		return is_object( $saved ) ? (int) $saved->id : 0;
	}

	/**
	 * Write columns of an existing snippet without running anything, then let
	 * Code Snippets react as it does to its own edits (flat-file sync).
	 *
	 * @param int   $id     Snippet id.
	 * @param array $fields Any of name, description, code, tags, scope, priority.
	 * @return bool
	 */
	public static function update( $id, $fields ) {
		global $wpdb;
		$columns = array();
		foreach ( array( 'name', 'description', 'code', 'scope' ) as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				$columns[ $key ] = (string) $fields[ $key ];
			}
		}
		if ( array_key_exists( 'tags', $fields ) ) {
			$columns['tags'] = implode( ', ', array_map( 'strval', (array) $fields['tags'] ) );
		}
		if ( array_key_exists( 'priority', $fields ) ) {
			$columns['priority'] = (string) (int) $fields['priority'];
		}
		if ( ! $columns ) {
			return true;
		}
		$columns['modified'] = gmdate( 'Y-m-d H:i:s' );
		$table               = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; cache cleared below.
		$written = $wpdb->update( $table, $columns, array( 'id' => (int) $id ), array_fill( 0, count( $columns ), '%s' ), array( '%d' ) );
		\Code_Snippets\clean_snippets_cache( $table );
		if ( false === $written ) {
			return false;
		}
		$updated = self::find( $id );
		if ( $updated ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Code Snippets' own action, fired the way its editor does.
			do_action( 'code_snippets/update_snippet', $updated, $table );
		}
		return true;
	}

	/**
	 * Activate through the plugin (static Validator, then active = 1).
	 *
	 * @param int $id Snippet id.
	 * @return true|string True, or the plugin's message.
	 */
	public static function activate( $id ) {
		$result = \Code_Snippets\activate_snippet( (int) $id, false );
		return is_object( $result ) ? true : ( is_string( $result ) && '' !== $result ? $result : 'Code Snippets could not activate the snippet.' );
	}

	/**
	 * Deactivate through the plugin.
	 *
	 * @param int $id Snippet id.
	 * @return bool
	 */
	public static function deactivate( $id ) {
		return is_object( \Code_Snippets\deactivate_snippet( (int) $id, false ) );
	}

	/**
	 * Remove a snippet this tool just created and could not verify.
	 *
	 * @param int $id Snippet id.
	 * @return bool
	 */
	public static function delete( $id ) {
		return (bool) \Code_Snippets\delete_snippet( (int) $id, false );
	}

	/**
	 * The plugin's recently-deactivated map, id => unix time.
	 *
	 * @return array
	 */
	public static function recently_deactivated() {
		$map = function_exists( 'Code_Snippets\\Utils\\get_self_option' )
			? \Code_Snippets\Utils\get_self_option( false, 'recently_active_snippets', array() )
			: get_option( 'recently_active_snippets', array() );
		return is_array( $map ) ? $map : array();
	}
}

/* ------------------------------------------------------------------ */
/* Gates and shared helpers                                            */
/* ------------------------------------------------------------------ */

/**
 * Gates in order: gate 1 again (direct calls), the plugin's own capability,
 * write-only checks, then availability. A caller who fails a gate learns
 * nothing about whether Code Snippets is installed.
 *
 * @param string $tool  Tool name.
 * @param bool   $write Whether the tool writes.
 * @return true|WP_Error
 */
function bt_mcp_snippets_gate( $tool, $write ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( ! current_user_can( BT_MCP_Snippets_Adapter::cap() ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You do not have permission to manage code snippets.', array( 'status' => 403 ) );
	}
	if ( $write ) {
		if ( is_multisite() && ! is_super_admin() ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Snippet code runs with full PHP rights on the whole network, so only a super admin can change snippets.', array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			return new WP_Error( 'bt_mcp_forbidden', 'Changing snippets needs the unfiltered_html capability, because snippets put raw code on the site.', array( 'status' => 403 ) );
		}
	}
	if ( class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'snippet_tools_off' ) ) {
		return new WP_Error( 'bt_mcp_snippet_tools_off', 'Code snippet tools are turned off in Second Shift settings. Snippets already running keep working. Nothing was changed.', array( 'status' => 409 ) );
	}
	$reason = BT_MCP_Snippets_Adapter::unavailable_reason();
	if ( '' !== $reason ) {
		return new WP_Error(
			'bt_mcp_snippets_unavailable',
			'Code snippet tools are unavailable: ' . $reason . '. WordPress has no built-in snippet feature to fall back to. Nothing was changed.',
			array(
				'status' => 409,
				'reason' => $reason,
			)
		);
	}
	return true;
}

/**
 * Same answer for a missing and an invalid id, so ids cannot be probed.
 *
 * @param array $args Arguments.
 * @return object|WP_Error
 */
function bt_mcp_snippets_find( $args ) {
	$raw = isset( $args['id'] ) ? $args['id'] : null;
	$id  = is_int( $raw ) ? $raw : ( is_string( $raw ) && ctype_digit( trim( $raw ) ) ? (int) trim( $raw ) : 0 );
	$snippet = $id > 0 ? BT_MCP_Snippets_Adapter::find( $id ) : null;
	if ( ! $snippet ) {
		return new WP_Error( 'bt_mcp_snippet_not_found', 'No snippet with that id. Use wp_list_snippets.', array( 'status' => 404 ) );
	}
	return $snippet;
}

/**
 * Tags as a clean list of strings.
 *
 * @param mixed $tags Tags.
 * @return string[]
 */
function bt_mcp_snippets_tag_list( $tags ) {
	if ( is_string( $tags ) ) {
		$tags = '' === trim( $tags ) ? array() : explode( ',', $tags );
	}
	$out = array();
	foreach ( (array) $tags as $tag ) {
		$tag = trim( (string) $tag );
		if ( '' !== $tag ) {
			$out[] = $tag;
		}
	}
	return $out;
}

/**
 * The fields a write can change, read from a snippet, in canonical shape.
 *
 * @param object $snippet Snippet.
 * @return array
 */
function bt_mcp_snippets_fields( $snippet ) {
	return array(
		'name'        => (string) $snippet->name,
		'description' => (string) $snippet->desc,
		'code'        => (string) $snippet->code,
		'tags'        => bt_mcp_snippets_tag_list( $snippet->tags ),
		'scope'       => (string) $snippet->scope,
		'priority'    => (int) $snippet->priority,
		'active'      => ! empty( $snippet->active ),
	);
}

/**
 * Fingerprint of the writable fields plus active.
 *
 * @param array $fields Output of bt_mcp_snippets_fields().
 * @return string
 */
function bt_mcp_snippets_hash( $fields ) {
	$canon = array(
		'name'        => (string) $fields['name'],
		'description' => (string) $fields['description'],
		'code'        => (string) $fields['code'],
		'tags'        => array_values( array_map( 'strval', (array) $fields['tags'] ) ),
		'scope'       => (string) $fields['scope'],
		'priority'    => (int) $fields['priority'],
		'active'      => (bool) $fields['active'],
	);
	return hash( 'sha256', (string) wp_json_encode( $canon ) );
}

/**
 * Summary row (never code).
 *
 * @param object $snippet Snippet.
 * @return array
 */
function bt_mcp_snippets_summary( $snippet ) {
	$code = (string) $snippet->code;
	return array(
		'id'          => (int) $snippet->id,
		'name'        => (string) $snippet->name,
		'type'        => BT_MCP_Snippets_Adapter::type_for_scope( (string) $snippet->scope ),
		'scope'       => (string) $snippet->scope,
		'active'      => ! empty( $snippet->active ),
		'trashed'     => ! empty( $snippet->trashed ),
		'locked'      => ! empty( $snippet->locked ),
		'priority'    => (int) $snippet->priority,
		'tags'        => bt_mcp_snippets_tag_list( $snippet->tags ),
		'modified'    => (string) $snippet->modified,
		'code_bytes'  => strlen( $code ),
		'code_sha256' => hash( 'sha256', $code ),
	);
}

/**
 * Static PHP check: parse with TOKEN_PARSE, then the plugin's Validator.
 * Nothing is executed.
 *
 * @param string $code PHP snippet code (no open tag).
 * @return array {ok, message, line}
 */
function bt_mcp_snippets_static_check( $code ) {
	try {
		token_get_all( "<?php\n" . (string) $code, TOKEN_PARSE );
	} catch ( ParseError $e ) {
		return array(
			'ok'      => false,
			'kind'    => 'syntax',
			'message' => 'Parse error: ' . $e->getMessage(),
			'line'    => max( 1, (int) $e->getLine() - 1 ),
		);
	}
	$validator = BT_MCP_Snippets_Adapter::validator( $code );
	if ( $validator ) {
		return array(
			'ok'      => false,
			'kind'    => 'validator',
			'message' => isset( $validator['message'] ) ? wp_strip_all_tags( (string) $validator['message'] ) : 'Code Snippets validation failed.',
			'line'    => isset( $validator['line'] ) ? max( 1, (int) $validator['line'] - 1 ) : null,
		);
	}
	return array(
		'ok'      => true,
		'kind'    => 'clean',
		'message' => '',
		'line'    => null,
	);
}

/**
 * WP_Error for a failed static check.
 *
 * @param array $check Output of bt_mcp_snippets_static_check().
 * @return WP_Error
 */
function bt_mcp_snippets_check_error( $check ) {
	$code = 'syntax' === $check['kind'] ? 'bt_mcp_snippet_syntax' : 'bt_mcp_snippet_invalid';
	$line = null === $check['line'] ? '' : ' (line ' . (int) $check['line'] . ')';
	return new WP_Error( $code, $check['message'] . $line . '. The code was only parsed, never run. Nothing was changed.', array( 'status' => 400, 'static_check' => $check ) );
}

/**
 * Whether a string literal's content looks like a credential.
 *
 * @param string $content Literal content.
 * @return bool
 */
function bt_mcp_snippets_secret_shaped( $content ) {
	if ( strlen( $content ) < 8 || false !== strpos( $content, BT_MCP_SNIPPET_MASK ) ) {
		return false;
	}
	if ( preg_match( '/^eyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}$/', $content ) ) {
		return true;
	}
	if ( preg_match( '/^(sk|pk|rk)_(live|test)_[A-Za-z0-9]{8,}$|^gh[pousr]_[A-Za-z0-9]{20,}$|^xox[abpr]-[A-Za-z0-9\-]{10,}$|^AKIA[0-9A-Z]{16}$/', $content ) ) {
		return true;
	}
	if ( preg_match( '#^[a-z][a-z0-9+.\-]*://[^/\s:@]+:[^/\s@]+@#i', $content ) ) {
		return true;
	}
	if ( preg_match( '/^(Bearer|Basic)\s+[A-Za-z0-9._~+\/=\-]{8,}$/i', $content ) ) {
		return true;
	}
	if ( preg_match( '/^[A-Fa-f0-9]{32,}$/', $content ) ) {
		return true;
	}
	return (bool) ( preg_match( '/^[A-Za-z0-9_\-+\/=]{32,}$/', $content ) && preg_match( '/[0-9]/', $content ) && preg_match( '/[A-Za-z]/', $content ) && ! preg_match( '/^[a-z0-9_]+$/', $content ) );
}

/**
 * Mask credentials inside string literals only, so the code keeps its shape:
 * literals that look like keys, and any literal assigned to or passed with a
 * secret-sounding name (password, token, api_key, define('..._KEY', ...)).
 *
 * @param string $code Code.
 * @param bool   $changed Set true when anything was masked.
 * @return string
 */
function bt_mcp_snippets_redact( $code, &$changed = false ) {
	$changed   = false;
	$sensitive = '/(' . bt_mcp_secret_key_alternation() . ')[A-Za-z0-9_\-]*[\'"\]]?\s*(=>|=|:|,)\s*$/i';
	$out       = preg_replace_callback(
		'/([\'"])((?:\\\\.|(?!\1)[^\\\\])*)\1/s',
		static function ( $m ) use ( $code, $sensitive, &$changed ) {
			$content = $m[2][0];
			$offset  = $m[0][1];
			$before  = substr( $code, max( 0, $offset - 60 ), min( 60, $offset ) );
			$hit     = bt_mcp_snippets_secret_shaped( $content );
			if ( ! $hit && '' !== $content && false === strpos( $content, BT_MCP_SNIPPET_MASK ) && preg_match( $sensitive, $before ) ) {
				$hit = true;
			}
			if ( ! $hit ) {
				return $m[0][0];
			}
			$changed = true;
			return $m[1][0] . BT_MCP_SNIPPET_MASK . $m[1][0];
		},
		(string) $code,
		-1,
		$count,
		PREG_OFFSET_CAPTURE
	);
	return null === $out ? (string) $code : (string) $out;
}

/* ------------------------------------------------------------------ */
/* Backups                                                             */
/* ------------------------------------------------------------------ */

/**
 * Live backups, expired rows dropped.
 *
 * @return array
 */
function bt_mcp_snippets_backups() {
	$rows = get_option( BT_MCP_SNIPPET_BACKUPS_OPTION, array() );
	$rows = is_array( $rows ) ? $rows : array();
	$now  = time();
	$out  = array();
	foreach ( $rows as $row ) {
		if ( is_array( $row ) && isset( $row['id'], $row['created'] ) && (int) $row['created'] > $now - BT_MCP_SNIPPET_BACKUP_TTL ) {
			$out[] = $row;
		}
	}
	return $out;
}

/**
 * Store a backup of a snippet's writable fields, verified by read-back.
 *
 * @param object $snippet Snippet.
 * @return string|WP_Error Backup id.
 */
function bt_mcp_snippets_backup( $snippet ) {
	$fields = bt_mcp_snippets_fields( $snippet );
	if ( strlen( $fields['code'] ) > BT_MCP_SNIPPET_MAX_CODE ) {
		return new WP_Error( 'bt_mcp_snippet_backup_failed', 'The current code is larger than 256 KB, so it cannot be backed up and is not overwritten. Nothing was changed.', array( 'status' => 413 ) );
	}
	unset( $fields['active'] );
	$id   = substr( hash( 'sha256', uniqid( (string) $snippet->id, true ) . wp_json_encode( $fields ) ), 0, 12 );
	$rows = bt_mcp_snippets_backups();
	array_unshift(
		$rows,
		array(
			'id'         => $id,
			'snippet_id' => (int) $snippet->id,
			'created'    => time(),
			'fields'     => $fields,
		)
	);
	$rows = array_slice( $rows, 0, BT_MCP_SNIPPET_BACKUPS_MAX );
	update_option( BT_MCP_SNIPPET_BACKUPS_OPTION, $rows, false );
	$back = get_option( BT_MCP_SNIPPET_BACKUPS_OPTION, array() );
	if ( ! is_array( $back ) || ! isset( $back[0]['id'] ) || $back[0]['id'] !== $id || $back[0]['fields'] !== $fields ) {
		return new WP_Error( 'bt_mcp_snippet_backup_failed', 'The backup could not be stored (read-back mismatch), so the snippet was not changed.', array( 'status' => 500 ) );
	}
	return $id;
}

/**
 * One backup for a snippet.
 *
 * @param int    $snippet_id Snippet id.
 * @param string $backup_id  Backup id.
 * @return array|null
 */
function bt_mcp_snippets_backup_get( $snippet_id, $backup_id ) {
	foreach ( bt_mcp_snippets_backups() as $row ) {
		if ( $row['id'] === $backup_id && (int) $row['snippet_id'] === (int) $snippet_id ) {
			return $row;
		}
	}
	return null;
}

/* ------------------------------------------------------------------ */
/* Health probe                                                        */
/* ------------------------------------------------------------------ */

/**
 * URLs that load a snippet of this scope.
 *
 * @param string $scope Scope.
 * @return string[]
 */
function bt_mcp_snippets_probe_urls( $scope ) {
	$front = home_url( '/' );
	$admin = admin_url( 'admin-ajax.php' );
	if ( in_array( $scope, array( 'admin', 'admin-css' ), true ) ) {
		return array( $admin );
	}
	if ( in_array( $scope, array( 'global', 'single-use' ), true ) ) {
		return array( $front, $admin );
	}
	return array( $front );
}

/**
 * Fetch the site the way a visitor does and classify the answer.
 *
 * @param string $scope Scope.
 * @return array {state ok|failed|unknown, checks[]}
 */
function bt_mcp_snippets_probe( $scope ) {
	if ( ! class_exists( 'BT_MCP_Site_Check' ) ) {
		require_once BT_MCP_DIR . 'includes/class-bt-mcp-site-check.php';
	}
	return BT_MCP_Site_Check::probe_urls( bt_mcp_snippets_probe_urls( $scope ) );
}

/**
 * Common refusals for a snippet that a write would touch.
 *
 * @param object $snippet Snippet.
 * @param bool   $allow_trashed Whether a trashed snippet is acceptable.
 * @return true|WP_Error
 */
function bt_mcp_snippets_writable( $snippet, $allow_trashed = false ) {
	if ( ! empty( $snippet->locked ) ) {
		return new WP_Error( 'bt_mcp_snippet_locked', sprintf( 'Snippet %d is locked in Code Snippets; unlock it in the Snippets screen first. Nothing was changed.', (int) $snippet->id ), array( 'status' => 409 ) );
	}
	if ( 'condition' === (string) $snippet->scope ) {
		return new WP_Error( 'bt_mcp_snippet_unsupported', sprintf( 'Snippet %d is a Code Snippets condition, not code; edit it in the Snippets screen. Nothing was changed.', (int) $snippet->id ), array( 'status' => 409 ) );
	}
	if ( ! $allow_trashed && ! empty( $snippet->trashed ) ) {
		return new WP_Error( 'bt_mcp_snippet_trashed', sprintf( 'Snippet %d is in the trash; restore it in the Snippets screen first. Nothing was changed.', (int) $snippet->id ), array( 'status' => 409 ) );
	}
	return true;
}

/* ------------------------------------------------------------------ */
/* Handlers                                                            */
/* ------------------------------------------------------------------ */

/**
 * wp_list_snippets.
 *
 * @param array $args status, type, search, tag, page, per_page.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_snippets( $args ) {
	$gate = bt_mcp_snippets_gate( 'wp_list_snippets', false );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'status', 'type', 'search', 'tag', 'page', 'per_page' ), 'wp_list_snippets' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$status = isset( $args['status'] ) && '' !== $args['status'] ? $args['status'] : 'all';
	if ( ! is_string( $status ) || ! in_array( $status, array( 'all', 'active', 'inactive', 'trashed' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'status must be all, active, inactive or trashed.', array( 'status' => 400 ) );
	}
	$type = isset( $args['type'] ) && '' !== $args['type'] ? $args['type'] : '';
	if ( '' !== $type && ( ! is_string( $type ) || ! in_array( $type, array( 'php', 'css', 'js', 'html', 'cond' ), true ) ) ) {
		return new WP_Error( 'bt_mcp_bad_arg', 'type must be php, css, js, html or cond.', array( 'status' => 400 ) );
	}
	foreach ( array( 'search', 'tag' ) as $key ) {
		if ( isset( $args[ $key ] ) && ( ! is_string( $args[ $key ] ) || strlen( $args[ $key ] ) > 200 ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', $key . ' must be text of at most 200 characters.', array( 'status' => 400 ) );
		}
	}
	$search   = isset( $args['search'] ) ? sanitize_text_field( $args['search'] ) : '';
	$tag      = isset( $args['tag'] ) ? sanitize_text_field( $args['tag'] ) : '';
	$page     = bt_mcp_system_bounded_int( $args, 'page', 1, 1, 1000000 );
	$per_page = bt_mcp_system_bounded_int( $args, 'per_page', 50, 1, 100 );

	$rows = array();
	foreach ( BT_MCP_Snippets_Adapter::all() as $snippet ) {
		$trashed = ! empty( $snippet->trashed );
		if ( ( 'trashed' === $status ) !== $trashed ) {
			continue;
		}
		if ( 'active' === $status && empty( $snippet->active ) ) {
			continue;
		}
		if ( 'inactive' === $status && ! empty( $snippet->active ) ) {
			continue;
		}
		$row = bt_mcp_snippets_summary( $snippet );
		if ( '' !== $type && $row['type'] !== $type ) {
			continue;
		}
		if ( '' !== $tag && ! in_array( strtolower( $tag ), array_map( 'strtolower', $row['tags'] ), true ) ) {
			continue;
		}
		if ( '' !== $search && false === stripos( $row['name'] . ' ' . (string) $snippet->desc . ' ' . implode( ' ', $row['tags'] ), $search ) ) {
			continue;
		}
		$rows[] = $row;
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return $a['id'] <=> $b['id'];
		}
	);
	$total = count( $rows );

	$recent = BT_MCP_Snippets_Adapter::recently_deactivated();
	arsort( $recent );
	$recently = array();
	foreach ( $recent as $id => $time ) {
		$snippet = BT_MCP_Snippets_Adapter::find( (int) $id );
		if ( ! $snippet ) {
			continue;
		}
		$recently[] = array(
			'id'             => (int) $snippet->id,
			'name'           => (string) $snippet->name,
			'deactivated_at' => bt_mcp_system_iso_utc( $time ),
			'active'         => ! empty( $snippet->active ),
		);
		if ( count( $recently ) >= 20 ) {
			break;
		}
	}

	return array(
		'plugin'               => array( 'name' => 'Code Snippets', 'version' => BT_MCP_Snippets_Adapter::version() ),
		'snippets'             => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
		'total'                => $total,
		'page'                 => $page,
		'per_page'             => $per_page,
		'total_pages'          => (int) max( 1, ceil( $total / $per_page ) ),
		'recently_deactivated' => $recently,
	);
}

/**
 * wp_get_snippet.
 *
 * @param array $args id, include_code.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_snippet( $args ) {
	$gate = bt_mcp_snippets_gate( 'wp_get_snippet', false );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'id', 'include_code' ), 'wp_get_snippet' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$snippet = bt_mcp_snippets_find( $args );
	if ( is_wp_error( $snippet ) ) {
		return $snippet;
	}
	$out                = bt_mcp_snippets_summary( $snippet );
	$out['description'] = (string) $snippet->desc;
	$code               = (string) $snippet->code;
	$out['code_withheld'] = false;
	$out['code_redacted'] = false;
	if ( ! bt_mcp_system_flag( $args, 'include_code', true ) ) {
		$out['code']          = '';
		$out['code_withheld'] = true;
		$out['code_withheld_reason'] = 'include_code was false.';
	} elseif ( strlen( $code ) > BT_MCP_SNIPPET_MAX_CODE ) {
		$out['code']          = '';
		$out['code_withheld'] = true;
		$out['code_withheld_reason'] = 'The code is larger than 256 KB; read it in the Snippets screen.';
	} else {
		$changed              = false;
		$out['code']          = bt_mcp_snippets_redact( $code, $changed );
		$out['code_redacted'] = $changed;
		if ( $changed ) {
			$out['code_redacted_note'] = 'Credential-shaped string literals are shown as ' . BT_MCP_SNIPPET_MASK . '. code_sha256 is the stored code. A save that still contains the mask is refused, so edit the snippet in the Snippets screen if those lines must change.';
		}
	}
	if ( 'php' === $out['type'] ) {
		$out['static_check'] = bt_mcp_snippets_static_check( $code );
	}
	return $out;
}

/**
 * Validate and normalize the field arguments of wp_save_snippet.
 *
 * @param array       $args    Arguments.
 * @param object|null $current Current snippet on update.
 * @return array|WP_Error Fields to write.
 */
function bt_mcp_snippets_save_fields( $args, $current ) {
	$fields = array();
	if ( array_key_exists( 'name', $args ) ) {
		if ( ! is_string( $args['name'] ) || '' === trim( $args['name'] ) || strlen( $args['name'] ) > 255 ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'name must be text of 1 to 255 characters.', array( 'status' => 400 ) );
		}
		$fields['name'] = sanitize_text_field( $args['name'] );
	}
	if ( array_key_exists( 'description', $args ) ) {
		if ( ! is_string( $args['description'] ) || strlen( $args['description'] ) > 65535 ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'description must be text of at most 65535 bytes.', array( 'status' => 400 ) );
		}
		$fields['description'] = wp_kses_post( $args['description'] );
	}
	if ( array_key_exists( 'tags', $args ) ) {
		if ( ! is_array( $args['tags'] ) || count( $args['tags'] ) > 50 ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'tags must be a list of at most 50 tags.', array( 'status' => 400 ) );
		}
		$tags = array();
		foreach ( $args['tags'] as $tag ) {
			if ( ! is_string( $tag ) || strlen( $tag ) > 100 ) {
				return new WP_Error( 'bt_mcp_bad_arg', 'Each tag must be text of at most 100 characters.', array( 'status' => 400 ) );
			}
			if ( false !== strpos( $tag, ',' ) ) {
				return new WP_Error( 'bt_mcp_bad_arg', 'A tag cannot contain a comma; pass each tag separately.', array( 'status' => 400 ) );
			}
			$tag = sanitize_text_field( $tag );
			if ( '' !== $tag && ! in_array( $tag, $tags, true ) ) {
				$tags[] = $tag;
			}
		}
		$fields['tags'] = $tags;
	}
	if ( array_key_exists( 'scope', $args ) ) {
		if ( ! is_string( $args['scope'] ) || ! in_array( $args['scope'], BT_MCP_Snippets_Adapter::scopes(), true ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'scope must be one of: ' . implode( ', ', BT_MCP_Snippets_Adapter::scopes() ) . '.', array( 'status' => 400 ) );
		}
		$fields['scope'] = $args['scope'];
	}
	if ( array_key_exists( 'priority', $args ) ) {
		$priority = bt_mcp_system_whole_number( $args['priority'] );
		if ( null === $priority || $priority < 0 || $priority > 10000 ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'priority must be a whole number from 0 to 10000.', array( 'status' => 400 ) );
		}
		$fields['priority'] = $priority;
	}
	if ( array_key_exists( 'code', $args ) ) {
		if ( ! is_string( $args['code'] ) ) {
			return new WP_Error( 'bt_mcp_bad_type', 'code must be text.', array( 'status' => 400 ) );
		}
		if ( strlen( $args['code'] ) > BT_MCP_SNIPPET_MAX_CODE ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'code is limited to 256 KB.', array( 'status' => 413 ) );
		}
		$scope          = isset( $fields['scope'] ) ? $fields['scope'] : ( $current ? (string) $current->scope : 'global' );
		$fields['code'] = BT_MCP_Snippets_Adapter::normalize( $args['code'], BT_MCP_Snippets_Adapter::type_for_scope( $scope ) );
		if ( '' === trim( $fields['code'] ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'code must not be empty.', array( 'status' => 400 ) );
		}
		if ( false !== strpos( $fields['code'], BT_MCP_SNIPPET_MASK ) && ( ! $current || false === strpos( (string) $current->code, BT_MCP_SNIPPET_MASK ) ) ) {
			return new WP_Error( 'bt_mcp_snippet_masked', 'code contains ' . BT_MCP_SNIPPET_MASK . ', the mask wp_get_snippet puts over credentials. Saving it would overwrite the real value. Put the real value back or edit those lines in the Snippets screen. Nothing was changed.', array( 'status' => 400 ) );
		}
	}
	return $fields;
}

/**
 * Field-by-field change list for a dry run (code as size and hash only).
 *
 * @param array $before Current fields (empty on create).
 * @param array $after  Fields after the write.
 * @return array
 */
function bt_mcp_snippets_changes( $before, $after ) {
	$changes = array();
	foreach ( array( 'name', 'description', 'code', 'tags', 'scope', 'priority' ) as $key ) {
		$old = isset( $before[ $key ] ) ? $before[ $key ] : null;
		$new = $after[ $key ];
		if ( $old === $new ) {
			continue;
		}
		if ( 'code' === $key ) {
			$changes['code'] = array(
				'before' => null === $old ? null : array( 'bytes' => strlen( $old ), 'sha256' => hash( 'sha256', $old ) ),
				'after'  => array( 'bytes' => strlen( $new ), 'sha256' => hash( 'sha256', $new ) ),
			);
			continue;
		}
		$changes[ $key ] = array(
			'before' => $old,
			'after'  => $new,
		);
	}
	return $changes;
}

/**
 * wp_save_snippet: create (no id) or update (id).
 *
 * @param array $args id, name, description, code, tags, scope, priority,
 *                    expected_code_sha256, restore_backup, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_save_snippet( $args ) {
	$gate = bt_mcp_snippets_gate( 'wp_save_snippet', true );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'id', 'name', 'description', 'code', 'tags', 'scope', 'priority', 'expected_code_sha256', 'restore_backup', 'dry_run' ), 'wp_save_snippet' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$dry_run   = bt_mcp_system_flag( $args, 'dry_run', true );
	$is_update = isset( $args['id'] ) && null !== $args['id'] && '' !== $args['id'];
	$current   = null;
	$backup_id = '';

	if ( $is_update ) {
		$current = bt_mcp_snippets_find( $args );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$ok = bt_mcp_snippets_writable( $current );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
	}

	$restore = isset( $args['restore_backup'] ) && '' !== $args['restore_backup'] ? $args['restore_backup'] : '';
	if ( '' !== $restore ) {
		if ( ! $is_update ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'restore_backup needs the snippet id.', array( 'status' => 400 ) );
		}
		$field_args = array_intersect( array_keys( $args ), array( 'name', 'description', 'code', 'tags', 'scope', 'priority', 'expected_code_sha256' ) );
		if ( $field_args ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'restore_backup cannot be combined with ' . implode( ', ', $field_args ) . '.', array( 'status' => 400 ) );
		}
		if ( ! is_string( $restore ) || ! preg_match( '/^[0-9a-f]{12}$/', $restore ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'restore_backup must be the 12-character backup_id a save returned.', array( 'status' => 400 ) );
		}
		$row = bt_mcp_snippets_backup_get( (int) $current->id, $restore );
		if ( ! $row ) {
			return new WP_Error( 'bt_mcp_snippet_backup_not_found', 'No live backup with that id for this snippet (backups expire after 7 days; the newest 20 are kept).', array( 'status' => 404 ) );
		}
		$fields = $row['fields'];
	} else {
		$fields = bt_mcp_snippets_save_fields( $args, $current );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
	}

	if ( ! $is_update ) {
		if ( ! isset( $fields['name'] ) || ! isset( $fields['code'] ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'Creating a snippet needs name and code.', array( 'status' => 400 ) );
		}
		if ( isset( $args['expected_code_sha256'] ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'expected_code_sha256 is only for updates.', array( 'status' => 400 ) );
		}
		$after = array_merge(
			array(
				'description' => '',
				'tags'        => array(),
				'scope'       => 'global',
				'priority'    => 10,
			),
			$fields
		);
		$after['active'] = false;
		$before          = array();
	} else {
		$before = bt_mcp_snippets_fields( $current );
		if ( ! $fields ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'Pass at least one of name, description, code, tags, scope, priority, or restore_backup.', array( 'status' => 400 ) );
		}
		if ( isset( $args['code'] ) ) {
			$expected = isset( $args['expected_code_sha256'] ) && is_string( $args['expected_code_sha256'] ) ? strtolower( trim( $args['expected_code_sha256'] ) ) : '';
			if ( ! preg_match( '/^[0-9a-f]{64}$/', $expected ) ) {
				return new WP_Error( 'bt_mcp_bad_arg', 'Changing code needs expected_code_sha256: the code_sha256 wp_get_snippet returned, so an edit made since then is never overwritten.', array( 'status' => 400 ) );
			}
			if ( ! hash_equals( hash( 'sha256', $before['code'] ), $expected ) ) {
				return new WP_Error( 'bt_mcp_snippet_conflict', 'The snippet code changed since you read it (expected_code_sha256 does not match). Read it again with wp_get_snippet. Nothing was changed.', array( 'status' => 409, 'current_code_sha256' => hash( 'sha256', $before['code'] ) ) );
			}
		} elseif ( isset( $args['expected_code_sha256'] ) ) {
			return new WP_Error( 'bt_mcp_bad_arg', 'expected_code_sha256 is only used together with code.', array( 'status' => 400 ) );
		}
		$after = array_merge( $before, $fields );
		if ( $before['active'] && ( $after['code'] !== $before['code'] || $after['scope'] !== $before['scope'] ) ) {
			return new WP_Error( 'bt_mcp_snippet_live', sprintf( 'Snippet %d is active, so changing its code or scope would change the live site in place. Deactivate it (wp_deactivate_snippet), save, then activate it again (wp_activate_snippet runs the checks). Nothing was changed.', (int) $current->id ), array( 'status' => 409 ) );
		}
	}

	$type  = BT_MCP_Snippets_Adapter::type_for_scope( $after['scope'] );
	$check = null;
	if ( 'php' === $type && ( ! $is_update || $after['code'] !== $before['code'] || $after['scope'] !== $before['scope'] ) ) {
		$check = bt_mcp_snippets_static_check( $after['code'] );
		if ( ! $check['ok'] && 'syntax' === $check['kind'] ) {
			return bt_mcp_snippets_check_error( $check );
		}
	}
	$changes = bt_mcp_snippets_changes( $before, $after );

	if ( $dry_run ) {
		return array(
			'dry_run'      => true,
			'action'       => $is_update ? ( '' !== $restore ? 'restore_backup' : 'update' ) : 'create',
			'id'           => $is_update ? (int) $current->id : null,
			'type'         => $type,
			'changes'      => $changes,
			'static_check' => $check,
			'active_after' => (bool) $after['active'],
			'would_write'  => ! $is_update || (bool) $changes,
			'next_step'    => 'Send dry_run false to save.' . ( $is_update ? '' : ' New snippets are saved inactive; activate with wp_activate_snippet.' ),
		);
	}

	if ( $is_update && ! $changes ) {
		return array(
			'dry_run'  => false,
			'action'   => '' !== $restore ? 'restore_backup' : 'update',
			'id'       => (int) $current->id,
			'changed'  => false,
			'sha256'   => bt_mcp_snippets_hash( $before ),
			'verified' => true,
			'active'   => $before['active'],
		);
	}

	if ( $is_update ) {
		$backup_id = bt_mcp_snippets_backup( $current );
		if ( is_wp_error( $backup_id ) ) {
			return $backup_id;
		}
		$write = array_intersect_key( $after, array_flip( array_keys( $changes ) ) );
		if ( ! BT_MCP_Snippets_Adapter::update( (int) $current->id, $write ) ) {
			BT_MCP_Snippets_Adapter::update( (int) $current->id, array_intersect_key( $before, $write ) );
			return new WP_Error( 'bt_mcp_write_failed', 'Code Snippets did not accept the update; the previous values were written back.', array( 'status' => 500, 'backup_id' => $backup_id ) );
		}
		$id = (int) $current->id;
	} else {
		$id = BT_MCP_Snippets_Adapter::create( $after );
		if ( $id <= 0 ) {
			return new WP_Error( 'bt_mcp_write_failed', 'Code Snippets did not create the snippet. Nothing was saved.', array( 'status' => 500 ) );
		}
	}

	$read = BT_MCP_Snippets_Adapter::fresh( $id );
	$got  = $read ? bt_mcp_snippets_fields( $read ) : null;
	$want = bt_mcp_snippets_hash( $after );
	if ( ! $got || ! hash_equals( $want, bt_mcp_snippets_hash( $got ) ) ) {
		if ( $is_update ) {
			BT_MCP_Snippets_Adapter::update( $id, array_intersect_key( $before, array_flip( array_keys( $changes ) ) ) );
			$back   = BT_MCP_Snippets_Adapter::fresh( $id );
			$undone = $back && hash_equals( bt_mcp_snippets_hash( $before ), bt_mcp_snippets_hash( bt_mcp_snippets_fields( $back ) ) );
		} else {
			BT_MCP_Snippets_Adapter::delete( $id );
			$undone = ! BT_MCP_Snippets_Adapter::fresh( $id );
		}
		return new WP_Error(
			'bt_mcp_write_mismatch',
			'The snippet read back different from what was written, so the change was ' . ( $undone ? 'rolled back.' : 'NOT fully rolled back; check it in the Snippets screen.' ),
			array(
				'status'      => 500,
				'id'          => $id,
				'rolled_back' => $undone,
				'backup_id'   => '' === $backup_id ? null : $backup_id,
			)
		);
	}

	$out = array(
		'dry_run'      => false,
		'action'       => $is_update ? ( '' !== $restore ? 'restore_backup' : 'update' ) : 'create',
		'id'           => $id,
		'changed'      => true,
		'type'         => $type,
		'active'       => $got['active'],
		'code_sha256'  => hash( 'sha256', $got['code'] ),
		'sha256'       => $want,
		'verified'     => true,
		'static_check' => $check,
	);
	if ( $is_update ) {
		$out['backup_id'] = $backup_id;
	} else {
		$out['next_step'] = 'Saved inactive. Activate with wp_activate_snippet (dry_run first).';
	}
	return $out;
}

/**
 * wp_activate_snippet (dangerous).
 *
 * @param array $args id, dry_run, health_check.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_activate_snippet( $args ) {
	$gate = bt_mcp_snippets_gate( 'wp_activate_snippet', true );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'id', 'dry_run', 'health_check' ), 'wp_activate_snippet' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$snippet = bt_mcp_snippets_find( $args );
	if ( is_wp_error( $snippet ) ) {
		return $snippet;
	}
	$ok = bt_mcp_snippets_writable( $snippet );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	$id     = (int) $snippet->id;
	$scope  = (string) $snippet->scope;
	$type   = BT_MCP_Snippets_Adapter::type_for_scope( $scope );
	$health = bt_mcp_system_flag( $args, 'health_check', true );
	$paths  = array();
	foreach ( bt_mcp_snippets_probe_urls( $scope ) as $url ) {
		$p       = (string) wp_parse_url( $url, PHP_URL_PATH );
		$paths[] = '' === $p ? '/' : $p;
	}
	if ( ! empty( $snippet->active ) ) {
		return array(
			'dry_run' => bt_mcp_system_flag( $args, 'dry_run', true ),
			'id'      => $id,
			'active'  => true,
			'changed' => false,
			'summary' => sprintf( 'Snippet %d is already active.', $id ),
		);
	}
	$check = null;
	if ( 'php' === $type ) {
		$check = bt_mcp_snippets_static_check( (string) $snippet->code );
		if ( ! $check['ok'] ) {
			return bt_mcp_snippets_check_error( $check );
		}
	}
	if ( bt_mcp_system_flag( $args, 'dry_run', true ) ) {
		return array(
			'dry_run'        => true,
			'id'             => $id,
			'name'           => (string) $snippet->name,
			'type'           => $type,
			'scope'          => $scope,
			'static_check'   => $check,
			'health_check'   => $health,
			'probe_paths'    => $health ? $paths : array(),
			'would_activate' => true,
			'next_step'      => 'Send dry_run false to activate.' . ( 'safe' === BT_MCP_Capabilities::mode() ? ' Safe mode will ask for approval first.' : '' ),
		);
	}

	$targets = $health ? BT_MCP_Site_Check::targets_from_urls( bt_mcp_snippets_probe_urls( $scope ) ) : null;
	$guard   = BT_MCP_Change_Guard::begin_snippet( $id, $targets );
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}
	if ( $health && is_array( $guard['before'] ) ) {
		$pre_state  = (string) $guard['before']['state'];
		$pre_checks = BT_MCP_Site_Check::checks_from_snapshot( $guard['before'] );
		if ( 'failed' === $pre_state ) {
			BT_MCP_Change_Guard::cancel_change( $guard );
			return new WP_Error(
				'bt_mcp_snippet_site_unhealthy',
				'The site already fails before this snippet is switched on, so a health check could not tell whether the snippet is safe. Fix the site first, or repeat with health_check false. Nothing was changed.',
				array( 'status' => 409, 'checks' => $pre_checks )
			);
		}
		if ( 'unknown' === $pre_state ) {
			BT_MCP_Change_Guard::cancel_change( $guard );
			return new WP_Error(
				'bt_mcp_snippet_site_unknown',
				'The site could not be checked before this snippet was switched on (it may be busy or slow), so nothing was changed. Try again when the site is answering.',
				array( 'status' => 409, 'checks' => $pre_checks )
			);
		}
	}
	$lock_ok = BT_MCP_Change_Guard::ensure_lock();
	if ( is_wp_error( $lock_ok ) ) {
		BT_MCP_Change_Guard::abandon_change();
		return $lock_ok;
	}

	$result = BT_MCP_Snippets_Adapter::activate( $id );
	if ( true !== $result ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return new WP_Error( 'bt_mcp_snippet_invalid', wp_strip_all_tags( (string) $result ) . ' Nothing was changed.', array( 'status' => 409 ) );
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );
	$read = BT_MCP_Snippets_Adapter::fresh( $id );
	if ( ! $read || empty( $read->active ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return new WP_Error( 'bt_mcp_write_mismatch', 'Code Snippets reported the snippet active but it reads back inactive.', array( 'status' => 500, 'id' => $id ) );
	}
	$fields = bt_mcp_snippets_fields( $read );
	$out    = array(
		'dry_run'      => false,
		'id'           => $id,
		'active'       => true,
		'changed'      => true,
		'type'         => $type,
		'scope'        => $scope,
		'static_check' => $check,
		'sha256'       => bt_mcp_snippets_hash( $fields ),
		'verified'     => true,
		'health'       => 'skipped',
	);
	if ( ! $health ) {
		$out['health_note'] = 'The site check was not run for this activation.';
		BT_MCP_Change_Guard::complete_change( $guard );
		return $out;
	}

	$after = BT_MCP_Site_Check::after( $guard['before'], $guard['targets'] );
	$cmp   = BT_MCP_Site_Check::compare( $guard['before'], $after );
	$lock_ok = BT_MCP_Change_Guard::ensure_lock();
	if ( is_wp_error( $lock_ok ) ) {
		BT_MCP_Change_Guard::abandon_change();
		return $lock_ok;
	}
	$timed_out = ( 'unknown' === $cmp['state'] && ! empty( $cmp['timed_out'] ) );
	if ( 'failed' === $cmp['state'] || $timed_out ) {
		BT_MCP_Snippets_Adapter::deactivate( $id );
		$back       = BT_MCP_Snippets_Adapter::fresh( $id );
		$off        = $back && empty( $back->active );
		$still      = false;
		$unverified = false;
		if ( $off ) {
			$recheck    = BT_MCP_Site_Check::after( $guard['before'], $guard['targets'] );
			$rc         = BT_MCP_Site_Check::compare( $guard['before'], $recheck );
			$still      = 'failed' === $rc['state'];
			$unverified = 'unknown' === $rc['state'];
			BT_MCP_Change_Guard::cancel_change( $guard );
		} else {
			$still = true;
			// Leave the marker open so the next request tries to switch it off.
			BT_MCP_Change_Guard::abandon_change();
		}
		if ( $timed_out ) {
			if ( ! $off ) {
				$message = sprintf( 'Snippet %d could not be verified because pages stopped answering and could NOT be switched off. Deactivate it in the Snippets screen or with ?snippets-safe-mode=1 now.', $id );
			} elseif ( $still ) {
				$message = sprintf( 'Snippet %d was switched off again (verified) after pages stopped answering, and the site still fails. Fix the site by hand; do not activate the same snippet again.', $id );
			} elseif ( $unverified ) {
				$message = sprintf( 'Snippet %d was switched off again (verified) because the server could not be checked after activation (pages kept timing out). The server still could not be checked afterwards, so the snippet was left off as a precaution; check the site in a browser.', $id );
			} else {
				$message = sprintf( 'Snippet %d hung the site after activation (pages stopped answering), so it was switched off again (verified). The site loads again. Fix the code, then activate again.', $id );
			}
		} elseif ( ! $off ) {
			$message = sprintf( 'Snippet %d broke the site after activation and could NOT be switched off. Deactivate it in the Snippets screen or with ?snippets-safe-mode=1 now.', $id );
		} elseif ( $still ) {
			$message = sprintf( 'Snippet %d broke the site after activation. It was switched off again (verified), but the site still fails. Fix the site by hand; do not activate the same snippet again.', $id );
		} elseif ( $unverified ) {
			$message = sprintf( 'Snippet %d broke the site after activation, so it was switched off again (verified). The site was busy or slow, so it could not be checked again; check it in a browser.', $id );
		} else {
			$message = sprintf( 'Snippet %d broke the site after activation, so it was switched off again (verified). Fix the code, then activate again.', $id );
		}
		return new WP_Error(
			'bt_mcp_snippet_health_failed',
			$message,
			array(
				'status'             => 500,
				'id'                 => $id,
				'rolled_back'        => $off,
				'still_broken'       => $still,
				'recheck_unverified' => $unverified,
				'timed_out'          => $timed_out,
				'checks'             => BT_MCP_Site_Check::checks_from_snapshot( $after ),
			)
		);
	}
	$out['health']        = $cmp['state'];
	$out['health_checks'] = BT_MCP_Site_Check::checks_from_snapshot( $after );
	if ( $cmp['notes'] ) {
		$out['health_notes'] = $cmp['notes'];
	}
	if ( 'unknown' === $cmp['state'] ) {
		$out['health_note'] = 'The site could not be fetched from itself (loopback), so the snippet is active but unverified. Check the site in a browser.';
	}
	BT_MCP_Change_Guard::complete_change( $guard );
	return $out;
}

/**
 * wp_deactivate_snippet (dangerous).
 *
 * @param array $args id, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_deactivate_snippet( $args ) {
	$gate = bt_mcp_snippets_gate( 'wp_deactivate_snippet', true );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'id', 'dry_run' ), 'wp_deactivate_snippet' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$snippet = bt_mcp_snippets_find( $args );
	if ( is_wp_error( $snippet ) ) {
		return $snippet;
	}
	$ok = bt_mcp_snippets_writable( $snippet, true );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	$id      = (int) $snippet->id;
	$dry_run = bt_mcp_system_flag( $args, 'dry_run', true );
	if ( empty( $snippet->active ) ) {
		return array(
			'dry_run' => $dry_run,
			'id'      => $id,
			'active'  => false,
			'changed' => false,
			'summary' => sprintf( 'Snippet %d is already inactive.', $id ),
		);
	}
	if ( $dry_run ) {
		return array(
			'dry_run'          => true,
			'id'               => $id,
			'name'             => (string) $snippet->name,
			'type'             => BT_MCP_Snippets_Adapter::type_for_scope( (string) $snippet->scope ),
			'scope'            => (string) $snippet->scope,
			'would_deactivate' => true,
			'next_step'        => 'Send dry_run false to deactivate.' . ( 'safe' === BT_MCP_Capabilities::mode() ? ' Safe mode will ask for approval first.' : '' ),
		);
	}
	BT_MCP_Snippets_Adapter::deactivate( $id );
	$read = BT_MCP_Snippets_Adapter::fresh( $id );
	if ( ! $read || ! empty( $read->active ) ) {
		return new WP_Error( 'bt_mcp_write_mismatch', sprintf( 'Snippet %d still reads back active. Deactivate it in the Snippets screen or with ?snippets-safe-mode=1.', $id ), array( 'status' => 500, 'id' => $id ) );
	}
	return array(
		'dry_run'  => false,
		'id'       => $id,
		'active'   => false,
		'changed'  => true,
		'sha256'   => bt_mcp_snippets_hash( bt_mcp_snippets_fields( $read ) ),
		'verified' => true,
	);
}
