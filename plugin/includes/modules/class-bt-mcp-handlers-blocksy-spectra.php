<?php
/**
 * BT-MCP Blocksy + Spectra handlers (4 tools): Blocksy Companion extension
 * status/toggle and Spectra (Ultimate Addons for Gutenberg) census/attrs.
 *
 * Borrow (GPLv2+, paths relative to upstream/): none — both vendors expose
 * no MCP surface, so this file is hand-built against their runtime APIs:
 *
 * - Blocksy Companion `framework/includes/extensions-manager.php` — the
 *   extension toggle is the `blocksy_active_extensions` option plus the
 *   manager's activate_extension()/deactivate_extension() (which also fire
 *   `blocksy:dynamic-css:refresh-caches`). The option is the source of
 *   truth; the manager is preferred when available, direct option write
 *   otherwise. Demo/starter-site import (features/demo-install) is
 *   deliberately NOT ported: no import arg exists on the toggle tool.
 * - Spectra `blocks-config/<name>/class-uagb-<name>.php` — blocks register through
 *   core register_block_type(); the live split (server-registered vs
 *   JS-only) comes from WP_Block_Type_Registry at runtime, never from a
 *   hardcoded list. Attribute writes reuse BT_MCP_Block_Tree path
 *   resolution plus the precise-edit backup/verify/rollback protocol from
 *   class-bt-mcp-precise-edit.php.
 *
 * Rewritten, not copied: extension slugs are lowercased before compare
 * (the manager lowercases on activate but array_diff()s raw on
 * deactivate); attrs edits are schema-key-checked per block and the whole
 * call aborts before anything is written when any block fails validation.
 * Saved-markup blocks refuse without explicit force (same guard as
 * wp_update_post_blocks set_attributes), so delimiter-only edits cannot
 * silently invalidate editor markup.
 *
 * Safe mode: both writes are preview-only here (bt_mcp_safe_preview_only),
 * even with dry_run: false — Safe never changes extensions or blocks.
 * Smart runs both with audit and no approval (non-dangerous, restorable).
 * No requires_interaction, no risk-rules entry: the dispatcher default
 * `run` verdict applies.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../tools/class-bt-mcp-block-tree.php';
require_once __DIR__ . '/../tools/class-bt-mcp-handlers-posts.php';
require_once __DIR__ . '/../tools/class-bt-mcp-precise-edit.php';

if ( ! defined( 'BT_MCP_SPECTRA_MAX_BLOCKS' ) ) {
	define( 'BT_MCP_SPECTRA_MAX_BLOCKS', 10 );
}
if ( ! defined( 'BT_MCP_SPECTRA_MAX_ATTRS_BYTES' ) ) {
	define( 'BT_MCP_SPECTRA_MAX_ATTRS_BYTES', 65536 );
}
if ( ! defined( 'BT_MCP_BLOCKSY_EXTENSIONS_OPTION' ) ) {
	define( 'BT_MCP_BLOCKSY_EXTENSIONS_OPTION', 'blocksy_active_extensions' );
}
if ( ! defined( 'BT_MCP_SPECTRA_CENSUS_TTL' ) ) {
	define( 'BT_MCP_SPECTRA_CENSUS_TTL', 600 );
}

/**
 * Argument names outside a tool's contract, so they can be refused by name
 * instead of ignored (PORT-PLAN section 3, B2/B4 pattern).
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @return string[]
 */
function bt_mcp_blockspec_unknown_args( $args, $allowed ) {
	return bt_mcp_unknown_args( $args, $allowed );
}

/**
 * Refuse a request that carries argument names the tool does not implement.
 *
 * @param array    $args    Handler arguments.
 * @param string[] $allowed Accepted argument names.
 * @param string   $tool    Tool name, for the message.
 * @return true|WP_Error
 */
function bt_mcp_blockspec_reject_unknown_args( $args, $allowed, $tool ) {
	return bt_mcp_reject_unknown_args( $args, $allowed, $tool );
}

/**
 * Parse a boolean argument the way a JSON client sends it.
 *
 * @param array  $args    Handler arguments.
 * @param string $key     Argument name.
 * @param bool   $default Value when the argument is absent.
 * @return bool
 */
function bt_mcp_blockspec_flag( $args, $key, $default = false ) {
	if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] || '' === $args[ $key ] ) {
		return (bool) $default;
	}
	$value = $args[ $key ];
	if ( is_bool( $value ) ) {
		return $value;
	}
	if ( is_int( $value ) || is_float( $value ) ) {
		return 0.0 !== (float) $value;
	}
	if ( is_string( $value ) ) {
		$normalized = strtolower( trim( $value ) );
		if ( in_array( $normalized, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $normalized, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
	}
	return (bool) $value;
}

/**
 * Refuse an acting write in Safe mode (preview-only tools).
 *
 * @param string $tool Tool name, for the message.
 * @return WP_Error
 */
function bt_mcp_blockspec_safe_refusal( $tool ) {
	return new WP_Error(
		'bt_mcp_safe_preview_only',
		$tool . ' is preview-only in Safe mode: it returned would_change and wrote nothing. Send the same call in Smart (or YOLO) with dry_run: false to act.',
		array( 'status' => 409 )
	);
}

/**
 * Slugs the Blocksy Companion currently offers, lowercased.
 *
 * Prefers the live extensions manager when it is reachable; otherwise
 * scans the Companion's extension directories (free + pro paths). The
 * active list in the option is intersected in, so an active slug is never
 * reported unknown just because its directory moved.
 *
 * @return string[]
 */
function bt_mcp_blockspec_blocksy_available() {
	$slugs = array();

	if ( function_exists( 'blocksy_manager' ) ) {
		try {
			$manager = blocksy_manager();
			if ( is_object( $manager ) && isset( $manager->extensions ) && is_array( $manager->extensions ) ) {
				foreach ( array_keys( $manager->extensions ) as $id ) {
					$slugs[] = strtolower( (string) $id );
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
	if ( ! $slugs && class_exists( 'Blocksy_Manager' ) ) {
		try {
			$manager = new Blocksy_Manager();
			if ( isset( $manager->extensions ) && is_array( $manager->extensions ) ) {
				foreach ( array_keys( $manager->extensions ) as $id ) {
					$slugs[] = strtolower( (string) $id );
				}
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		$bases = array(
			trailingslashit( (string) WP_PLUGIN_DIR ) . 'blocksy-companion/framework/extensions',
		);
		if ( function_exists( 'apply_filters' ) ) {
			$bases = apply_filters( 'bt_mcp_blocksy_extension_dirs', $bases );
		}
		foreach ( $bases as $base ) {
			if ( ! is_string( $base ) || ! is_dir( $base ) ) {
				continue;
			}
			$dirs = glob( trailingslashit( $base ) . '*', GLOB_ONLYDIR );
			if ( ! is_array( $dirs ) ) {
				continue;
			}
			foreach ( $dirs as $dir ) {
				$slugs[] = strtolower( basename( (string) $dir ) );
			}
		}
	}

	foreach ( bt_mcp_blockspec_blocksy_active() as $active ) {
		$slugs[] = strtolower( (string) $active );
	}

	$slugs = array_unique( array_filter( $slugs ) );
	sort( $slugs, SORT_STRING );
	return array_values( $slugs );
}

/**
 * Raw active-extension slugs from the Companion option.
 *
 * @return string[]
 */
function bt_mcp_blockspec_blocksy_active() {
	$opt = get_option( BT_MCP_BLOCKSY_EXTENSIONS_OPTION, array() );
	if ( ! is_array( $opt ) ) {
		return array();
	}
	$out = array();
	foreach ( $opt as $slug ) {
		if ( is_string( $slug ) && '' !== trim( $slug ) ) {
			$out[] = $slug;
		}
	}
	return array_values( $out );
}

/**
 * Capture the Blocksy extension option for the undo ledger.
 *
 * @param array  $args Handler arguments.
 * @param string $tool Tool name.
 * @return array
 */
function bt_mcp_capture_blocksy_extension( $args, $tool = '' ) {
	$active = bt_mcp_blockspec_blocksy_active();
	$ext    = isset( $args['extension'] ) ? strtolower( trim( (string) $args['extension'] ) ) : '';
	$enable = bt_mcp_blockspec_flag( $args, 'enable', false );
	return array(
		'state' => array( BT_MCP_BLOCKSY_EXTENSIONS_OPTION => $active ),
		'hint'  => array(
			'tool' => '' === $tool ? 'wp_toggle_blocksy_extension' : $tool,
			'args' => array(
				'extension' => $ext,
				'enable'    => ! $enable,
				'dry_run'   => false,
			),
		),
	);
}

/**
 * wp_get_blocksy_status: Blocksy theme + Companion versions and extension states.
 *
 * Reads only; never returns option values, only names and state.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_blocksy_status( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_blocksy_status' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_blockspec_reject_unknown_args( $args, array( 'extensions' ), 'wp_get_blocksy_status' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot view Blocksy settings.', array( 'status' => 403 ) );
	}

	$blocksy_version   = null;
	$companion_version = null;
	if ( function_exists( 'wp_get_theme' ) ) {
		$theme = wp_get_theme( 'blocksy' );
		if ( $theme && method_exists( $theme, 'exists' ) && $theme->exists() ) {
			$blocksy_version = (string) $theme->get( 'Version' );
		}
	}
	if ( defined( 'WP_PLUGIN_DIR' ) && function_exists( 'get_file_data' ) ) {
		$main = trailingslashit( (string) WP_PLUGIN_DIR ) . 'blocksy-companion/blocksy-companion.php';
		if ( is_readable( $main ) ) {
			$data = get_file_data( $main, array( 'Version' => 'Version' ) );
			if ( is_array( $data ) && ! empty( $data['Version'] ) ) {
				$companion_version = (string) $data['Version'];
			}
		}
	}

	$active    = bt_mcp_blockspec_blocksy_active();
	$available = function_exists( 'apply_filters' )
		? apply_filters( 'bt_mcp_blocksy_available_extensions', bt_mcp_blockspec_blocksy_available() )
		: bt_mcp_blockspec_blocksy_available();
	if ( ! is_array( $available ) ) {
		$available = array();
	}

	$with_ext = bt_mcp_blockspec_flag( $args, 'extensions', true );
	$out      = array(
		'blocksy_version'   => $blocksy_version,
		'companion_version' => $companion_version,
		'companion_active'  => null !== $companion_version,
		'theme_mods_note'   => 'Theme mods live in theme_mods_' . ( function_exists( 'get_stylesheet' ) ? (string) get_stylesheet() : 'blocksy' ) . '; inspect them with wp_get_theme_mods / wp_get_theme_mod.',
	);
	if ( $with_ext ) {
		$active_lc = array_map( 'strtolower', $active );
		$states    = array();
		foreach ( $available as $slug ) {
			$states[] = array(
				'extension' => (string) $slug,
				'active'    => in_array( strtolower( (string) $slug ), $active_lc, true ),
			);
		}
		$out['extensions']        = $states;
		$out['active_extensions'] = array_values( $active );
	} else {
		$out['active_extensions'] = array_values( $active );
	}
	return $out;
}

/**
 * wp_toggle_blocksy_extension: activate or deactivate one Companion extension.
 *
 * Single extension only, no bulk. Unknown slug is refused by name.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_toggle_blocksy_extension( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_toggle_blocksy_extension' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_blockspec_reject_unknown_args( $args, array( 'extension', 'enable', 'dry_run' ), 'wp_toggle_blocksy_extension' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit theme options.', array( 'status' => 403 ) );
	}
	if ( ! isset( $args['extension'] ) || ! is_string( $args['extension'] ) || '' === trim( $args['extension'] ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'extension (string, required) and enable (boolean, required) must be sent.', array( 'status' => 400 ) );
	}
	if ( ! array_key_exists( 'enable', $args ) ) {
		return new WP_Error( 'bt_mcp_missing_args', 'enable (boolean, required) must be sent.', array( 'status' => 400 ) );
	}
	if ( function_exists( 'bt_mcp_strip_nul' ) ) {
		$args = bt_mcp_strip_nul( $args );
	}

	$slug      = strtolower( trim( (string) $args['extension'] ) );
	$enable    = bt_mcp_blockspec_flag( $args, 'enable', false );
	$available = bt_mcp_blockspec_blocksy_available();
	if ( function_exists( 'apply_filters' ) ) {
		$available = apply_filters( 'bt_mcp_blocksy_available_extensions', $available );
	}
	if ( ! is_array( $available ) ) {
		$available = array();
	}
	if ( ! in_array( $slug, array_map( 'strtolower', array_map( 'strval', $available ) ), true ) ) {
		return new WP_Error(
			'bt_mcp_unknown_extension',
			'Unknown Blocksy extension "' . $slug . '". Valid: ' . ( $available ? implode( ', ', $available ) : 'none detected' ) . '.',
			array( 'status' => 400 )
		);
	}

	$active    = bt_mcp_blockspec_blocksy_active();
	$active_lc = array_map( 'strtolower', $active );
	$previous  = in_array( $slug, $active_lc, true );
	$dry       = function_exists( 'bt_mcp_precise_is_dry_run' ) ? bt_mcp_precise_is_dry_run( $args ) : true;

	if ( $previous === $enable ) {
		return array(
			'extension'    => $slug,
			'enable'       => $enable,
			'previous'     => $previous,
			'stored'       => $previous,
			'changed'      => false,
			'would_change' => false,
			'dry_run'      => (bool) $dry,
			'applied'      => false,
		);
	}

	if ( $dry ) {
		return array(
			'extension'    => $slug,
			'enable'       => $enable,
			'previous'     => $previous,
			'stored'       => $previous,
			'changed'      => false,
			'would_change' => true,
			'dry_run'      => true,
			'applied'      => false,
			'next_step'    => 'Send dry_run: false to act.',
		);
	}

	if ( class_exists( 'BT_MCP_Capabilities' ) && 'safe' === BT_MCP_Capabilities::mode() ) {
		return bt_mcp_blockspec_safe_refusal( 'wp_toggle_blocksy_extension' );
	}

	$sha_before = hash( 'sha256', wp_json_encode( $active ) );
	$guard      = BT_MCP_Change_Guard::begin_change(
		'wp_toggle_blocksy_extension',
		array(),
		array( 'target' => $slug, 'option_names' => array( BT_MCP_BLOCKSY_EXTENSIONS_OPTION ) )
	);
	if ( is_wp_error( $guard ) ) {
		return $guard;
	}

	$acted = bt_mcp_blockspec_blocksy_set( $slug, $enable );
	if ( is_wp_error( $acted ) ) {
		BT_MCP_Change_Guard::cancel_change( $guard );
		return $acted;
	}
	BT_MCP_Change_Guard::maybe_kill( 'after_change' );

	$stored    = bt_mcp_blockspec_blocksy_active();
	$stored_on = in_array( $slug, array_map( 'strtolower', $stored ), true );
	if ( $stored_on !== $enable ) {
		$health = BT_MCP_Change_Guard::finish_change( $guard );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		return new WP_Error(
			'bt_mcp_toggle_failed',
			'The extension did not read back as ' . ( $enable ? 'active' : 'inactive' ) . ' after the write. Active now: ' . implode( ', ', $stored ) . '.',
			array( 'status' => 500 )
		);
	}

	$health = BT_MCP_Change_Guard::finish_change( $guard );
	if ( is_wp_error( $health ) ) {
		return $health;
	}
	return array_merge(
		array(
			'extension'    => $slug,
			'enable'       => $enable,
			'previous'     => $previous,
			'stored'       => $stored_on,
			'changed'      => true,
			'would_change' => false,
			'dry_run'      => false,
			'applied'      => true,
			'sha256_before' => $sha_before,
			'sha256_after'  => hash( 'sha256', wp_json_encode( $stored ) ),
			'verified'      => true,
		),
		$health
	);
}

/**
 * Perform the extension state change, preferring the Companion manager.
 *
 * @param string $slug   Lowercase extension slug.
 * @param bool   $enable Activate (true) or deactivate (false).
 * @return true|WP_Error
 */
function bt_mcp_blockspec_blocksy_set( $slug, $enable ) {
	if ( function_exists( 'blocksy_manager' ) ) {
		try {
			$manager = blocksy_manager();
			if ( is_object( $manager ) ) {
				if ( $enable && method_exists( $manager, 'activate_extension' ) ) {
					$manager->activate_extension( $slug );
					return true;
				}
				if ( ! $enable && method_exists( $manager, 'deactivate_extension' ) ) {
					$manager->deactivate_extension( $slug );
					return true;
				}
			}
		} catch ( Throwable $e ) {
			return new WP_Error( 'bt_mcp_toggle_failed', 'The Blocksy manager refused the change: ' . $e->getMessage(), array( 'status' => 500 ) );
		}
	}

	$active    = bt_mcp_blockspec_blocksy_active();
	$active_lc = array_map( 'strtolower', $active );
	if ( $enable ) {
		if ( ! in_array( $slug, $active_lc, true ) ) {
			$active[] = $slug;
		}
	} else {
		$active = array_values(
			array_filter(
				$active,
				function ( $item ) use ( $slug ) {
					return strtolower( (string) $item ) !== $slug;
				}
			)
		);
	}
	update_option( BT_MCP_BLOCKSY_EXTENSIONS_OPTION, array_values( array_unique( $active ) ) );
	if ( function_exists( 'do_action' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Blocksy's own cache-refresh action, fired on purpose.
		do_action( 'blocksy:dynamic-css:refresh-caches' );
	}
	return true;
}

/**
 * Spectra block slugs known from the plugin's own files (block.json names
 * plus blocks-config directory slugs). Live scan, never hardcoded.
 *
 * @return string[]
 */
function bt_mcp_blockspec_spectra_known() {
	$slugs = array();
	if ( function_exists( 'apply_filters' ) ) {
		$seeded = apply_filters( 'bt_mcp_spectra_known_slugs', null );
		if ( is_array( $seeded ) ) {
			foreach ( $seeded as $slug ) {
				if ( is_string( $slug ) && '' !== trim( $slug ) ) {
					$slugs[] = strtolower( trim( $slug ) );
				}
			}
		}
	}
	if ( defined( 'WP_PLUGIN_DIR' ) ) {
		$root = trailingslashit( (string) WP_PLUGIN_DIR ) . 'ultimate-addons-for-gutenberg';
		if ( is_dir( $root . '/blocks-config' ) ) {
			$dirs = glob( trailingslashit( $root . '/blocks-config' ) . '*', GLOB_ONLYDIR );
			if ( is_array( $dirs ) ) {
				foreach ( $dirs as $dir ) {
					$slugs[] = 'uagb/' . strtolower( basename( (string) $dir ) );
				}
			}
		}
		if ( function_exists( 'glob' ) ) {
			$manifests = glob( trailingslashit( $root ) . '*/block.json' );
			if ( ! is_array( $manifests ) ) {
				$manifests = array();
			}
			$deep = glob( trailingslashit( $root ) . '*/*/block.json' );
			if ( is_array( $deep ) ) {
				$manifests = array_merge( $manifests, $deep );
			}
			foreach ( array_slice( $manifests, 0, 400 ) as $manifest ) {
				$raw = is_readable( $manifest ) ? file_get_contents( $manifest ) : false;
				if ( ! is_string( $raw ) || '' === $raw ) {
					continue;
				}
				$json = json_decode( $raw, true );
				if ( is_array( $json ) && isset( $json['name'] ) && is_string( $json['name'] ) ) {
					$slugs[] = strtolower( trim( $json['name'] ) );
				}
			}
		}
	}
	$slugs = array_unique( array_filter( $slugs ) );
	sort( $slugs, SORT_STRING );
	return array_values( $slugs );
}

/**
 * Live Spectra census split: server-registered vs JS-only.
 *
 * @return array|WP_Error { server_registered, js_only, counts }
 */
function bt_mcp_blockspec_spectra_census_live() {
	if ( ! class_exists( 'WP_Block_Type_Registry' ) ) {
		return new WP_Error( 'bt_mcp_no_blocks', 'Block API unavailable.', array( 'status' => 500 ) );
	}
	$tree = new BT_MCP_Block_Tree();
	$all  = WP_Block_Type_Registry::get_instance()->get_all_registered();
	if ( ! is_array( $all ) ) {
		$all = array();
	}
	$server = array();
	foreach ( $all as $name => $type ) {
		if ( 0 === strpos( (string) $name, 'uag' ) ) {
			$schema = $tree->block_attribute_schema( $name );
			$keys   = is_array( $schema ) ? array_keys( $schema ) : array();
			sort( $keys, SORT_STRING );
			$title = '';
			if ( is_object( $type ) && isset( $type->title ) && is_string( $type->title ) ) {
				$title = $type->title;
			}
			$server[] = array(
				'name'              => (string) $name,
				'title'             => $title,
				'attrs_schema_keys' => array_values( $keys ),
			);
		}
	}
	usort(
		$server,
		function ( $a, $b ) {
			return strcmp( $a['name'], $b['name'] );
		}
	);

	$known      = bt_mcp_blockspec_spectra_known();
	$server_set = array();
	foreach ( $server as $row ) {
		$server_set[ $row['name'] ] = true;
	}
	$js_only = array();
	foreach ( $known as $slug ) {
		if ( 0 !== strpos( $slug, 'uag' ) ) {
			continue;
		}
		if ( isset( $server_set[ $slug ] ) ) {
			continue;
		}
		$js_only[] = array(
			'name'            => $slug,
			'warning'         => 'JS-only block: set_attributes is refused server-side. Full-markup replace only.',
			'replace_pointer' => array(
				'tool' => 'wp_update_post_blocks',
				'op'   => 'replace',
				'note' => 'Replace the whole block at its path with full markup carrying the new attributes.',
			),
		);
	}

	return array(
		'server_registered' => $server,
		'js_only'           => $js_only,
		'counts'            => array(
			'server_registered' => count( $server ),
			'js_only'           => count( $js_only ),
		),
	);
}

/**
 * wp_get_spectra_census: live server-registered vs JS-only split.
 *
 * Permissive (R-3): JS-only names ARE listed, each carrying a warning and
 * the replace pointer — planning queries stay on the read gate.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_spectra_census( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_get_spectra_census' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_blockspec_reject_unknown_args( $args, array( 'refresh' ), 'wp_get_spectra_census' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	if ( ! current_user_can( 'read' ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot list block types.', array( 'status' => 403 ) );
	}

	$refresh = bt_mcp_blockspec_flag( $args, 'refresh', false );
	$key     = 'bt_mcp_spectra_census';
	if ( ! $refresh && function_exists( 'get_transient' ) ) {
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['server_registered'], $cached['js_only'], $cached['counts'] ) ) {
			$cached['cached'] = true;
			return $cached;
		}
	}

	$live = bt_mcp_blockspec_spectra_census_live();
	if ( is_wp_error( $live ) ) {
		return $live;
	}
	$live['cached'] = false;
	if ( function_exists( 'set_transient' ) ) {
		set_transient( $key, $live, BT_MCP_SPECTRA_CENSUS_TTL );
	}
	return $live;
}

/**
 * Normalize the single-block vs blocks[] shapes into one item list.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error List of {path, attrs, force} or WP_Error.
 */
function bt_mcp_blockspec_normalize_items( $args ) {
	$has_single = array_key_exists( 'path', $args ) || array_key_exists( 'attrs', $args );
	$has_many   = array_key_exists( 'blocks', $args );
	if ( $has_single && $has_many ) {
		return new WP_Error( 'bt_mcp_bad_op', 'Pass path + attrs for one block or blocks[] for several, not both.', array( 'status' => 400 ) );
	}
	if ( $has_many ) {
		if ( ! is_array( $args['blocks'] ) || ! $args['blocks'] ) {
			return new WP_Error( 'bt_mcp_missing_args', 'blocks must be a non-empty array of {path, attrs}.', array( 'status' => 400 ) );
		}
		$items = array_values( $args['blocks'] );
	} elseif ( $has_single ) {
		$items = array( array( 'path' => isset( $args['path'] ) ? $args['path'] : null, 'attrs' => isset( $args['attrs'] ) ? $args['attrs'] : null, 'force' => isset( $args['force'] ) ? $args['force'] : null ) );
	} else {
		return new WP_Error( 'bt_mcp_missing_args', 'path + attrs (one block) or blocks[] (up to ' . BT_MCP_SPECTRA_MAX_BLOCKS . ') is required.', array( 'status' => 400 ) );
	}
	if ( count( $items ) > BT_MCP_SPECTRA_MAX_BLOCKS ) {
		return new WP_Error( 'bt_mcp_too_many_ops', 'blocks[] holds ' . count( $items ) . ' items; at most ' . BT_MCP_SPECTRA_MAX_BLOCKS . ' per call.', array( 'status' => 413 ) );
	}
	$out = array();
	foreach ( $items as $index => $item ) {
		if ( ! is_array( $item ) ) {
			return new WP_Error( 'bt_mcp_bad_op', 'blocks[' . $index . ']: each item must be {path, attrs}.', array( 'status' => 400 ) );
		}
		if ( ! isset( $item['path'] ) || ! is_string( $item['path'] ) || '' === trim( $item['path'] ) ) {
			return new WP_Error( 'bt_mcp_missing_args', 'blocks[' . $index . ']: path (string, required) is missing.', array( 'status' => 400 ) );
		}
		if ( ! isset( $item['attrs'] ) || ! is_array( $item['attrs'] ) || empty( $item['attrs'] ) ) {
			return new WP_Error( 'bt_mcp_bad_op', 'blocks[' . $index . ']: attrs must be a non-empty object.', array( 'status' => 400 ) );
		}
		$size = strlen( (string) wp_json_encode( $item['attrs'] ) );
		if ( $size > BT_MCP_SPECTRA_MAX_ATTRS_BYTES ) {
			return new WP_Error( 'bt_mcp_too_large', 'blocks[' . $index . ']: attrs serialise to ' . $size . ' bytes; the limit is ' . BT_MCP_SPECTRA_MAX_ATTRS_BYTES . '.', array( 'status' => 413 ) );
		}
		$out[] = array(
			'path'  => trim( (string) $item['path'] ),
			'attrs' => $item['attrs'],
			'force' => ! empty( $item['force'] ),
		);
	}
	return $out;
}

/**
 * wp_update_spectra_attrs: set_attributes on server-registered Spectra blocks.
 *
 * One block (path + attrs) or up to BT_MCP_SPECTRA_MAX_BLOCKS via blocks[].
 * Every block is validated before anything is written; each block gets its
 * own pre-write backup token. JS-only names are refused with the replace
 * pointer; unknown attrs keys are refused naming the valid keys.
 *
 * @param array $args Handler arguments.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_update_spectra_attrs( $args ) {
	$gate = BT_MCP_Capabilities::check_call( 'wp_update_spectra_attrs' );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	$unknown = bt_mcp_blockspec_reject_unknown_args( $args, array( 'id', 'post_id', 'path', 'attrs', 'blocks', 'force', 'dry_run' ), 'wp_update_spectra_attrs' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$post = bt_mcp_posts_get( $args );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	$post_id = (int) $post->ID;
	if ( ! current_user_can( 'edit_post', $post_id ) ) {
		return new WP_Error( 'bt_mcp_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
	}
	if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
		return new WP_Error( 'bt_mcp_no_blocks', 'Block API unavailable.', array( 'status' => 500 ) );
	}
	if ( function_exists( 'bt_mcp_strip_nul' ) ) {
		$args = bt_mcp_strip_nul( $args );
	}

	$items = bt_mcp_blockspec_normalize_items( $args );
	if ( is_wp_error( $items ) ) {
		return $items;
	}

	$tree = new BT_MCP_Block_Tree();
	$root = array(
		'blockName'    => null,
		'attrs'        => array(),
		'innerBlocks'  => parse_blocks( (string) $post->post_content ),
		'innerHTML'    => '',
		'innerContent' => null,
	);

	// Validate every block first; a single failure aborts pre-write.
	$planned = array();
	foreach ( $items as $index => $item ) {
		try {
			$segments   = $tree->parse_block_path( $item['path'] );
			$path_label = implode( '.', $segments );
			$container  = &$tree->resolve_container( $root, $segments, $path_label );
			$raw        = $tree->raw_index_at( $container['innerBlocks'], end( $segments ), $path_label, count( $segments ) - 1 );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', 'blocks[' . $index . ']: ' . $e->getMessage(), array( 'status' => 400 ) );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', 'blocks[' . $index . ']: ' . $e->getMessage(), array( 'status' => 404 ) );
		}

		$target = $container['innerBlocks'][ $raw ];
		if ( empty( $target['blockName'] ) ) {
			return new WP_Error( 'bt_mcp_bad_op', 'blocks[' . $index . ']: the block at path "' . $path_label . '" is classic HTML and has no attributes; use wp_update_post_blocks replace.', array( 'status' => 400 ) );
		}
		$name = (string) $target['blockName'];
		if ( 0 !== strpos( $name, 'uag' ) ) {
			return new WP_Error( 'bt_mcp_not_spectra_block', 'blocks[' . $index . ']: ' . $name . ' at "' . $path_label . '" is not a Spectra block; this tool only edits uag* blocks.', array( 'status' => 400 ) );
		}
		if ( ! $tree->is_block_type_registered( $name ) ) {
			return new WP_Error(
				'bt_mcp_js_only_block',
				'blocks[' . $index . ']: ' . $name . ' at "' . $path_label . '" is JS-only (not server-registered), so set_attributes is refused. Use wp_update_post_blocks with a replace op carrying full markup.',
				array( 'status' => 400 )
			);
		}

		$schema = $tree->block_attribute_schema( $name );
		if ( ! is_array( $schema ) ) {
			$schema = array();
		}
		$checked = array();
		foreach ( $item['attrs'] as $key => $value ) {
			$key = (string) $key;
			if ( ! array_key_exists( $key, $schema ) ) {
				return new WP_Error(
					'bt_mcp_bad_attr',
					'blocks[' . $index . ']: attribute "' . $key . '" is not declared by ' . $name . '. Declared: ' . ( $schema ? implode( ', ', array_keys( $schema ) ) : 'none' ) . '.',
					array( 'status' => 400 )
				);
			}
			$declaration = is_array( $schema[ $key ] ) ? $schema[ $key ] : array();
			$types       = isset( $declaration['type'] ) ? $declaration['type'] : null;
			if ( null !== $value && null !== $types && ! $tree->attribute_type_matches( $value, $types ) ) {
				return new WP_Error(
					'bt_mcp_bad_attr',
					'blocks[' . $index . ']: attribute "' . $key . '" of ' . $name . ' expects ' . implode( '|', (array) $types ) . ', got ' . $tree->json_type_label( $value ) . '.',
					array( 'status' => 400 )
				);
			}
			$checked[ $key ] = $value;
		}
		if ( $tree->block_has_saved_markup( $target ) && ! $item['force'] ) {
			$keys = implode( ', ', array_keys( $checked ) );
			return new WP_Error(
				'bt_mcp_saved_markup',
				'blocks[' . $index . ']: ' . $name . ' at "' . $path_label . '" has editor-generated HTML, so changing ' . $keys . ' in the delimiter alone would invalidate the block. Send force: true (the editor will flag the block until recovered) or use wp_update_post_blocks with a replace op carrying full markup.',
				array( 'status' => 400 )
			);
		}
		$planned[] = array(
			'index' => $index,
			'path'  => $path_label,
			'name'  => $name,
			'attrs' => $checked,
			'force' => $item['force'],
		);
		unset( $container, $raw, $target );
	}

	$dry = bt_mcp_precise_is_dry_run( $args );
	if ( $dry ) {
		$preview = array();
		foreach ( $planned as $plan ) {
			$preview[] = array(
				'path'         => $plan['path'],
				'block'        => $plan['name'],
				'set'          => array_keys( $plan['attrs'] ),
				'would_change' => true,
			);
		}
		return array(
			'post_id'      => $post_id,
			'dry_run'      => true,
			'applied'      => false,
			'would_change' => true,
			'blocks'       => $preview,
			'next_step'    => 'Send dry_run: false to act.',
		);
	}

	if ( 'safe' === BT_MCP_Capabilities::mode() ) {
		return bt_mcp_blockspec_safe_refusal( 'wp_update_spectra_attrs' );
	}

	$sha_before = hash( 'sha256', (string) $post->post_content );

	// Per-block backups first (R-2): one token per block, all capturing the
	// pre-write post_content so every block's change is undoable.
	$backups = array();
	foreach ( $planned as $plan ) {
		$backup = bt_mcp_precise_backup( $post_id, array( 'post_content' => (string) $post->post_content ), 'spectra_attrs', $plan['name'] . ' @ ' . $plan['path'] );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		$backups[] = $backup;
	}

	// Apply: re-resolve each path against the live tree (references above
	// were built during validation; resolve fresh for the write).
	$applied = array();
	foreach ( $planned as $bi => $plan ) {
		try {
			$segments   = $tree->parse_block_path( $plan['path'] );
			$container  = &$tree->resolve_container( $root, $segments, $plan['path'] );
			$raw        = $tree->raw_index_at( $container['innerBlocks'], end( $segments ), $plan['path'], count( $segments ) - 1 );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', 'blocks[' . $plan['index'] . ']: ' . $e->getMessage(), array( 'status' => 400 ) );
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'bt_mcp_bad_path', 'blocks[' . $plan['index'] . ']: ' . $e->getMessage(), array( 'status' => 404 ) );
		}
		$target = &$container['innerBlocks'][ $raw ];
		if ( ! isset( $target['attrs'] ) || ! is_array( $target['attrs'] ) ) {
			$target['attrs'] = array();
		}
		$set     = array();
		$deleted = array();
		foreach ( $plan['attrs'] as $key => $value ) {
			if ( null === $value ) {
				unset( $target['attrs'][ $key ] );
				$deleted[] = $key;
				continue;
			}
			$target['attrs'][ $key ] = $value;
			$set[]                   = $key;
		}
		unset( $target );
		unset( $container, $raw );
		$applied[] = array(
			'path'         => $plan['path'],
			'block'        => $plan['name'],
			'set'          => $set,
			'deleted'      => $deleted,
			'backup_token' => isset( $backups[ $bi ]['token'] ) ? (string) $backups[ $bi ]['token'] : '',
		);
	}

	$markup = serialize_blocks( $root['innerBlocks'] );
	$hook   = function_exists( 'apply_filters' ) ? apply_filters( 'bt_mcp_spectra_attrs_markup', $markup, $post_id, $planned ) : $markup;
	if ( ! is_string( $hook ) ) {
		$hook = $markup;
	}

	$updated = wp_update_post(
		array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $hook ),
		),
		true
	);
	if ( is_wp_error( $updated ) ) {
		return new WP_Error( 'bt_mcp_write_failed', 'The post write failed: ' . $updated->get_error_message(), array( 'status' => 500 ) );
	}

	$verified = bt_mcp_precise_verify( $post_id, array( 'post_content' => $hook ) );
	if ( ! $verified['ok'] ) {
		bt_mcp_precise_restore( $post_id, (string) $backups[0]['token'] );
		return new WP_Error(
			'bt_mcp_rollback',
			'The write did not read back identically, so it was rolled back. Backup token: ' . (string) $backups[0]['token'] . '.',
			array( 'status' => 500 )
		);
	}

	return array(
		'post_id'       => $post_id,
		'dry_run'       => false,
		'applied'       => true,
		'changed'       => true,
		'sha256_before' => $sha_before,
		'sha256_after'  => hash( 'sha256', $hook ),
		'verified'      => true,
		'blocks'        => $applied,
	);
}
