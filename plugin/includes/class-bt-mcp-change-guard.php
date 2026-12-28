<?php
/**
 * Guard around a change that can break the site: one-at-a-time lock, a copy
 * of the old files, a marker for crash recovery, and the site check around
 * the change.
 *
 * The marker option holds what changed, how to undo it and when it started.
 * Recovery runs at the top of the main plugin file, before other plugins
 * load, so a broken plugin can be put back or switched off first. It only
 * cleans up when the marker is open and nobody holds the lock.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Change_Guard {

	/** Option row recording an open change. */
	const MARKER = 'bt_mcp_open_change';

	/** Prefix of the temporary copy folder inside wp-content. */
	const BACKUP_PREFIX = 'bt-mcp-rollback-';

	/** Seconds after which an unreferenced copy folder is removed. */
	const ORPHAN_AGE = 3600;

	/** Marker id opened by this request. */
	private static $current_id = '';

	/** Whether the shutdown rollback handler was registered. */
	private static $shutdown = false;

	/** Whether the active-plugins filter changed the saved order. */
	private static $order_touched = false;

	/**
	 * Test switch for the disk-full and killed-request fixtures.
	 *
	 * @param string $point Step name.
	 * @return string Forced outcome, or ''.
	 */
	public static function test_failure( $point ) {
		$forced = apply_filters( 'bt_mcp_test_change_failure', '', $point );
		return is_string( $forced ) ? $forced : ( $forced ? 'fail' : '' );
	}

	/**
	 * Test hook: simulate the request dying at a step. Releases the lock the
	 * way a dead database connection would, leaves the marker open, and stops
	 * the handler so the next request has to recover.
	 *
	 * @param string $point Step name.
	 * @throws RuntimeException When the test switch forces a kill here.
	 */
	public static function maybe_kill( $point ) {
		if ( 'kill' === self::test_failure( $point ) ) {
			BT_MCP_Change_Lock::release();
			throw new RuntimeException( 'bt_mcp_test_kill' );
		}
	}

	/**
	 * wp-content folder path.
	 *
	 * @return string
	 */
	private static function content_dir() {
		return defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
	}

	/**
	 * Disk path of the files a change replaces.
	 *
	 * @param string $kind   plugin or theme.
	 * @param string $target Plugin file or theme stylesheet.
	 * @return string
	 */
	public static function source_path( $kind, $target ) {
		if ( 'theme' === $kind ) {
			$root = function_exists( 'get_theme_root' ) ? get_theme_root( $target ) : self::content_dir() . '/themes';
			return rtrim( (string) $root, '/\\' ) . '/' . $target;
		}
		$dir = dirname( $target );
		if ( '.' === $dir || '' === $dir ) {
			return rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $target;
		}
		return rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $dir;
	}

	/**
	 * Copy a file or folder. Returns false on any failure.
	 *
	 * @param string $source Source path.
	 * @param string $dest   Destination path.
	 * @return bool
	 */
	public static function copy_path( $source, $dest ) {
		if ( 'copy' === self::test_failure( 'copy' ) ) {
			@mkdir( $dest, 0777, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the copy below reports failure.
			@file_put_contents( $dest . '/partial.tmp', 'partial' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the copy below reports failure.
			return false;
		}
		if ( is_dir( $source ) ) {
			if ( ! @mkdir( $dest, 0777, true ) && ! is_dir( $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked by is_dir.
				return false;
			}
			$items = @scandir( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- handled below.
			if ( false === $items ) {
				return false;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				if ( ! self::copy_path( $source . '/' . $item, $dest . '/' . $item ) ) {
					return false;
				}
			}
			return true;
		}
		$parent = dirname( $dest );
		if ( ! is_dir( $parent ) && ! @mkdir( $parent, 0777, true ) && ! is_dir( $parent ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked by is_dir.
			return false;
		}
		return @copy( $source, $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- return value reports failure.
	}

	/**
	 * Delete a file or folder tree.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	public static function remove_path( $path ) {
		if ( ! file_exists( $path ) && ! is_link( $path ) ) {
			return true;
		}
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			$items = @scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- handled below.
			if ( false === $items ) {
				return false;
			}
			foreach ( $items as $item ) {
				if ( '.' !== $item && '..' !== $item && ! self::remove_path( $path . '/' . $item ) ) {
					return false;
				}
			}
			return @rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- return value reports failure.
		}
		return @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- return value reports failure.
	}

	/**
	 * Write the deny files that keep a temporary copy from being listed.
	 *
	 * @param string $dir Copy folder.
	 */
	private static function protect_backup( $dir ) {
		@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort; the folder is short lived.
		$deny = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		@file_put_contents( $dir . '/.htaccess', $deny ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort; the folder is short lived.
	}

	/**
	 * Copy the old files into a random folder inside wp-content.
	 *
	 * @param string $kind   plugin or theme.
	 * @param string $target Target.
	 * @return array|WP_Error {dir, entry, source}
	 */
	private static function make_backup( $kind, $target ) {
		$source = self::source_path( $kind, $target );
		if ( ! file_exists( $source ) ) {
			return self::copy_failed( 'The installed files for "' . $target . '" were not found on disk.' );
		}
		$dir   = self::content_dir() . '/' . self::BACKUP_PREFIX . bin2hex( random_bytes( 6 ) );
		$entry = basename( $source );
		if ( ! @mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked by is_dir.
			return self::copy_failed( 'The old version of "' . $target . '" could not be copied, so nothing was changed.' );
		}
		self::protect_backup( $dir );
		if ( ! self::copy_path( $source, $dir . '/' . $entry ) ) {
			self::remove_path( $dir );
			return self::copy_failed( 'The old version of "' . $target . '" could not be copied, so nothing was changed.' );
		}
		return array(
			'dir'    => $dir,
			'entry'  => $entry,
			'source' => $source,
		);
	}

	/**
	 * Refusal when the old copy could not be made.
	 *
	 * @param string $message Message.
	 * @return WP_Error
	 */
	private static function copy_failed( $message ) {
		return new WP_Error( 'bt_mcp_backup_copy_failed', $message, array( 'status' => 507 ) );
	}

	/**
	 * Remove old copy folders that no open change points at.
	 */
	private static function sweep_orphans() {
		$marker = get_option( self::MARKER, false );
		if ( is_array( $marker ) ) {
			return;
		}
		$dirs = @glob( self::content_dir() . '/' . self::BACKUP_PREFIX . '*', GLOB_ONLYDIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort cleanup.
		foreach ( (array) $dirs as $dir ) {
			$mtime = @filemtime( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort cleanup.
			if ( false !== $mtime && $mtime < time() - self::ORPHAN_AGE ) {
				self::remove_path( $dir );
			}
		}
	}

	/**
	 * Start a checked update: lock, pre-check, old copy and marker.
	 *
	 * @param string $kind   plugin or theme.
	 * @param string $target Plugin file or theme stylesheet.
	 * @return array|WP_Error Context, or a refusal.
	 */
	public static function begin_update( $kind, $target ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$targets = BT_MCP_Site_Check::targets();
		$before  = BT_MCP_Site_Check::snapshot( $targets );
		$pre     = BT_MCP_Site_Check::precheck( $before );
		if ( is_wp_error( $pre ) ) {
			BT_MCP_Change_Lock::release();
			return $pre;
		}
		self::sweep_orphans();
		$backup = self::make_backup( $kind, $target );
		if ( is_wp_error( $backup ) ) {
			BT_MCP_Change_Lock::release();
			return $backup;
		}
		$marker = array(
			'id'                    => bin2hex( random_bytes( 8 ) ),
			'type'                  => $kind . '_update',
			'target'                => $target,
			'started'               => time(),
			'undo'                  => array(
				'action'       => 'restore_files',
				'source_path'  => $backup['source'],
				'backup_dir'   => $backup['dir'],
				'backup_entry' => $backup['entry'],
			),
			'before_active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
			'before_stylesheet'     => (string) get_option( 'stylesheet', '' ),
			'before_template'       => (string) get_option( 'template', '' ),
			'needs_second'          => false,
		);
		if ( ! self::save_marker( $marker ) ) {
			self::remove_path( $backup['dir'] );
			BT_MCP_Change_Lock::release();
			return self::marker_failed();
		}
		self::$current_id = $marker['id'];
		self::start_open_change();
		self::move_plugin_first();
		return array(
			'marker'  => $marker,
			'before'  => $before,
			'targets' => $targets,
			'kind'    => $kind,
			'target'  => $target,
		);
	}

	/**
	 * Start a checked snippet activation: lock, before snapshot and marker.
	 *
	 * @param int        $id      Snippet id.
	 * @param array|null $targets Key => URL, or null when no site check runs.
	 * @param array|null $before  Reusable before snapshot from the registry check.
	 * @return array|WP_Error Context, or a refusal.
	 */
	public static function begin_snippet( $id, $targets, $before = null ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( null === $before && is_array( $targets ) ) {
			$before = BT_MCP_Site_Check::snapshot( $targets );
		}
		$marker = array(
			'id'                    => bin2hex( random_bytes( 8 ) ),
			'type'                  => 'snippet',
			'target'                => (string) (int) $id,
			'started'               => time(),
			'undo'                  => array(
				'action' => 'snippet_off',
				'id'     => (int) $id,
			),
			'before_active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
			'before_stylesheet'     => (string) get_option( 'stylesheet', '' ),
			'before_template'       => (string) get_option( 'template', '' ),
			'needs_second'          => true,
		);
		if ( ! self::save_marker( $marker ) ) {
			BT_MCP_Change_Lock::release();
			return self::marker_failed();
		}
		self::$current_id = $marker['id'];
		self::start_open_change();
		self::move_plugin_first();
		return array(
			'marker'  => $marker,
			'before'  => $before,
			'targets' => $targets,
			'kind'    => 'snippet',
			'target'  => (string) $id,
		);
	}

	/**
	 * Whether the marker was stored.
	 *
	 * @param array $marker Marker.
	 * @return bool
	 */
	private static function save_marker( $marker ) {
		if ( 'marker' === self::test_failure( 'marker' ) ) {
			return false;
		}
		return false !== update_option( self::MARKER, $marker, false );
	}

	/**
	 * Refusal when the open-change marker could not be written.
	 *
	 * @return WP_Error
	 */
	private static function marker_failed() {
		return new WP_Error( 'bt_mcp_change_marker_failed', 'The open-change marker could not be written, so the change was refused. Nothing was changed.', array( 'status' => 507 ) );
	}

	/**
	 * Make sure this request still holds the lock before the next step.
	 *
	 * @return true|WP_Error
	 */
	public static function ensure_lock() {
		if ( BT_MCP_Change_Lock::held() ) {
			return true;
		}
		return BT_MCP_Change_Lock::acquire();
	}

	/**
	 * Move Second Shift to the front of the saved active plugin list while a
	 * change is open, so recovery runs before a broken plugin loads.
	 */
	private static function move_plugin_first() {
		$active = array_values( (array) get_option( 'active_plugins', array() ) );
		update_option( 'active_plugins', $active );
	}

	/**
	 * Check the site after an update and roll the old files back if it broke.
	 *
	 * @param array $ctx Update context.
	 * @return array|WP_Error Health result, or a rolled-back refusal.
	 */
	public static function finish_update( $ctx ) {
		$lock = self::ensure_lock();
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return new WP_Error( 'bt_mcp_change_lock_lost', 'The change lock was lost and another request took it over, so this update was left for that request to recover. Check the site before retrying.', array( 'status' => 409 ) );
		}
		$after = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
		$cmp   = BT_MCP_Site_Check::compare( $ctx['before'], $after );
		if ( 'failed' === $cmp['state'] ) {
			return self::roll_back_update( $ctx, $cmp );
		}
		$out = array(
			'health'        => $cmp['state'],
			'health_checks' => $cmp['checks'],
		);
		if ( $cmp['notes'] ) {
			$out['health_notes'] = $cmp['notes'];
		}
		if ( 'unknown' === $cmp['state'] ) {
			$out['health_note'] = 'The site could not be fetched from itself, so the update is active but unverified. Check the site in a browser.';
		}
		$dir = $ctx['marker']['undo']['backup_dir'];
		self::clear_context( $ctx );
		if ( 'ok' === $cmp['state'] ) {
			self::remove_path( $dir );
		}
		return $out;
	}

	/**
	 * Handle an upgrader refusal: the files may have been partly swapped, so
	 * check the site and roll back if it broke before returning the error.
	 *
	 * @param array    $ctx   Update context.
	 * @param WP_Error $error Original upgrader error.
	 * @return WP_Error
	 */
	public static function failed_update( $ctx, $error ) {
		$health = self::finish_update( $ctx );
		return is_wp_error( $health ) ? $health : $error;
	}

	/**
	 * Put the old files back after a failed check, then try one repair.
	 *
	 * @param array $ctx Update context.
	 * @param array $cmp Comparison result.
	 * @return WP_Error
	 */
	private static function roll_back_update( $ctx, $cmp ) {
		$restored = self::restore_recorded( $ctx['marker'] );
		$still    = false;
		$off      = false;
		if ( ! is_wp_error( $restored ) ) {
			$recheck = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
			$rc      = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
			$still   = 'failed' === $rc['state'];
			if ( $still && 'plugin' === $ctx['kind'] ) {
				deactivate_plugins( array( $ctx['target'] ), true );
				$off     = ! is_plugin_active( $ctx['target'] );
				$recheck = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
				$rc      = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
				$still   = 'failed' === $rc['state'];
			}
		} else {
			self::abandon_context();
			return self::rolled_back_error( $ctx, $cmp['failed'], $restored, $off, false );
		}
		self::clear_context( $ctx );
		return self::rolled_back_error( $ctx, $cmp['failed'], $restored, $off, $still );
	}

	/**
	 * The refusal returned when an update was rolled back.
	 *
	 * @param array $ctx      Update context.
	 * @param array $failed   Failed pages and reasons.
	 * @param mixed $restored true or WP_Error.
	 * @param bool  $off      Whether the plugin was also switched off.
	 * @param bool  $still    Whether the site still fails after repair.
	 * @return WP_Error
	 */
	private static function rolled_back_error( $ctx, $failed, $restored, $off, $still = false ) {
		$kind = isset( $ctx['kind'] ) ? (string) $ctx['kind'] : 'plugin';
		$what = ( 'theme' === $kind ? 'theme' : 'plugin' ) . ' "' . $ctx['target'] . '"';
		if ( is_wp_error( $restored ) ) {
			$message = 'The update of ' . $what . ' broke the site and the old version could not be restored: ' . $restored->get_error_message();
		} elseif ( $still ) {
			$message = 'The update of ' . $what . ' broke the site. The old version is back, and the site still fails' . ( $off ? ' even after the plugin was switched off' : '' ) . '. Fix the site by hand; do not try the same change again.';
		} elseif ( 'plugin' === $kind && $off ) {
			$message = 'The update of ' . $what . ' broke the site. The old version is back and the plugin is now switched off. Do not try the same update again.';
		} else {
			$message = 'The update of ' . $what . ' broke the site, so the old version was put back. The site loads again. Do not try the same update again.';
		}
		return new WP_Error(
			'bt_mcp_update_rolled_back',
			$message,
			array(
				'status'             => 409,
				'rolled_back'        => ! is_wp_error( $restored ),
				'failed'             => $failed,
				'plugin_deactivated' => (bool) $off,
				'still_broken'       => (bool) $still,
				'kind'               => $kind,
				'target'             => $ctx['target'],
			)
		);
	}

	/**
	 * Clean up a checked change that stopped before its after-check.
	 *
	 * @param array $ctx Change context.
	 */
	public static function cancel_change( $ctx ) {
		self::clear_context( $ctx );
	}

	/**
	 * Delete the marker, put normal plugin order back and release the lock.
	 *
	 * @param array $ctx Change context.
	 */
	private static function clear_context( $ctx ) {
		delete_option( self::MARKER );
		self::$current_id = '';
		self::stop_open_change();
		BT_MCP_Change_Lock::release();
	}

	/**
	 * Drop this request's claim to the change without touching the marker or
	 * the plugin order, so the next request can still recover it.
	 */
	private static function abandon_context() {
		remove_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		self::$current_id = '';
		BT_MCP_Change_Lock::release();
	}

	/**
	 * Restore the old files recorded in a marker.
	 *
	 * @param array $marker Marker.
	 * @return true|WP_Error
	 */
	private static function restore_recorded( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( empty( $undo['action'] ) ) {
			return true;
		}
		if ( 'restore_files' !== $undo['action'] ) {
			return true;
		}
		$source = isset( $undo['source_path'] ) ? (string) $undo['source_path'] : '';
		$dir    = isset( $undo['backup_dir'] ) ? (string) $undo['backup_dir'] : '';
		$entry  = isset( $undo['backup_entry'] ) ? (string) $undo['backup_entry'] : '';
		$copy   = '' !== $dir && '' !== $entry ? $dir . '/' . $entry : '';
		if ( '' === $source || '' === $copy || ( ! file_exists( $copy ) && ! is_dir( $copy ) ) ) {
			return new WP_Error( 'bt_mcp_rollback_failed', 'The saved copy of the old files is missing.' );
		}
		if ( ! self::remove_path( $source ) ) {
			return new WP_Error( 'bt_mcp_rollback_failed', 'The updated files could not be removed.' );
		}
		if ( ! @rename( $copy, $source ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fallback copy below.
			if ( ! self::copy_path( $copy, $source ) ) {
				return new WP_Error( 'bt_mcp_rollback_failed', 'The old files could not be moved back.' );
			}
		}
		self::remove_path( $dir );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache();
		}
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache();
		}
		return true;
	}

	/**
	 * Put back active plugins and the active theme from a marker.
	 *
	 * @param array $marker Marker.
	 */
	private static function restore_state( $marker ) {
		if ( isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ) {
			update_option( 'active_plugins', array_values( $marker['before_active_plugins'] ) );
		}
		if ( ! empty( $marker['before_stylesheet'] ) ) {
			update_option( 'stylesheet', (string) $marker['before_stylesheet'] );
		}
		if ( ! empty( $marker['before_template'] ) ) {
			update_option( 'template', (string) $marker['before_template'] );
		}
	}

	/**
	 * Keep Second Shift first in the active plugin list while a change is
	 * open, so recovery runs before a broken plugin loads.
	 *
	 * @param mixed $value Active plugin list.
	 * @return mixed
	 */
	public static function force_plugin_first( $value ) {
		if ( ! is_array( $value ) || ! defined( 'BT_MCP_FILE' ) ) {
			return $value;
		}
		$ours = function_exists( 'plugin_basename' ) ? plugin_basename( BT_MCP_FILE ) : 'bt-mcp/bt-mcp.php';
		$pos  = array_search( $ours, $value, true );
		if ( false === $pos || 0 === $pos ) {
			return $value;
		}
		unset( $value[ $pos ] );
		array_unshift( $value, $ours );
		self::$order_touched = true;
		return array_values( $value );
	}

	/**
	 * Start keeping plugin order and register the shutdown rollback.
	 */
	private static function start_open_change() {
		add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		if ( ! self::$shutdown ) {
			register_shutdown_function( array( __CLASS__, 'shutdown_recovery' ) );
			self::$shutdown = true;
		}
	}

	/**
	 * Stop the plugin-order filter and put normal order back.
	 */
	private static function stop_open_change() {
		remove_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		if ( self::$order_touched ) {
			$active = array_values( (array) get_option( 'active_plugins', array() ) );
			sort( $active );
			update_option( 'active_plugins', $active );
			self::$order_touched = false;
		}
	}

	/**
	 * Shutdown handler: finish the rollback when this request dies mid-change.
	 */
	public static function shutdown_recovery() {
		$marker = get_option( self::MARKER, false );
		if ( ! is_array( $marker ) || empty( $marker['id'] ) || $marker['id'] !== self::$current_id ) {
			return;
		}
		$restored = self::restore_recorded( $marker );
		if ( is_wp_error( $restored ) ) {
			self::abandon_context();
			return;
		}
		self::restore_state( $marker );
		delete_option( self::MARKER );
		self::stop_open_change();
		BT_MCP_Change_Lock::release();
	}

	/**
	 * First part of crash recovery: runs at the top of the main plugin file,
	 * before other plugins load. Restores files, the active plugin list and
	 * the active theme, and keeps snippets off for this visit when needed.
	 *
	 * @return bool Whether a recovery ran.
	 */
	public static function early_recovery() {
		if ( false === get_option( self::MARKER, false ) ) {
			return false;
		}
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return false;
		}
		// Read the marker again under the lock: a visitor that paused before
		// acquiring must not act on a marker the update already finished.
		$marker = get_option( self::MARKER, false );
		if ( false === $marker ) {
			BT_MCP_Change_Lock::release();
			return false;
		}
		if ( ! is_array( $marker ) || empty( $marker['type'] ) || empty( $marker['id'] ) ) {
			delete_option( self::MARKER );
			BT_MCP_Change_Lock::release();
			return false;
		}
		if ( 'snippet' === $marker['type'] && ! defined( 'CODE_SNIPPETS_SAFE_MODE' ) ) {
			define( 'CODE_SNIPPETS_SAFE_MODE', true );
		}
		if ( empty( $marker['first_done'] ) ) {
			$restored = self::restore_recorded( $marker );
			if ( is_wp_error( $restored ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			self::restore_state( $marker );
		}
		if ( ! empty( $marker['needs_second'] ) ) {
			$marker['first_done'] = true;
			update_option( self::MARKER, $marker, false );
			add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
			self::move_plugin_first();
			return true;
		}
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
		return true;
	}

	/**
	 * Second part of crash recovery: runs once WordPress and other plugins
	 * have loaded, for changes that need them to undo.
	 */
	public static function after_load_recovery() {
		$marker = get_option( self::MARKER, false );
		if ( ! is_array( $marker ) || empty( $marker['id'] ) ) {
			return;
		}
		if ( empty( $marker['first_done'] ) ) {
			self::early_recovery();
			$marker = get_option( self::MARKER, false );
			if ( ! is_array( $marker ) || empty( $marker['first_done'] ) ) {
				return;
			}
		}
		if ( ! BT_MCP_Change_Lock::held() ) {
			$lock = BT_MCP_Change_Lock::acquire();
			if ( is_wp_error( $lock ) ) {
				return;
			}
			$marker = get_option( self::MARKER, false );
			if ( ! is_array( $marker ) || empty( $marker['id'] ) ) {
				BT_MCP_Change_Lock::release();
				return;
			}
		}
		$finished = self::finish_second_part( $marker );
		if ( is_wp_error( $finished ) ) {
			BT_MCP_Change_Lock::release();
			return;
		}
		remove_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		self::restore_state( $marker );
		do_action( 'bt_mcp_finish_open_change', $marker );
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
	}

	/**
	 * Undo the second-part actions a marker recorded.
	 *
	 * @param array $marker Marker.
	 * @return true|WP_Error
	 */
	private static function finish_second_part( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( empty( $undo['action'] ) || 'snippet_off' !== $undo['action'] ) {
			return true;
		}
		return self::deactivate_snippet( isset( $undo['id'] ) ? (int) $undo['id'] : 0 );
	}

	/**
	 * Switch a snippet off through Code Snippets after an interrupted change.
	 *
	 * @param int $id Snippet id.
	 * @return true|WP_Error
	 */
	private static function deactivate_snippet( $id ) {
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snippets.php' ) ) {
			require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snippets.php';
		}
		if ( $id <= 0 || ! class_exists( 'BT_MCP_Snippets_Adapter' ) ) {
			return new WP_Error( 'bt_mcp_snippet_recovery_unavailable', 'The Code Snippets tools are not available, so the interrupted snippet could not be switched off.' );
		}
		$result = BT_MCP_Snippets_Adapter::deactivate( $id );
		if ( true !== $result ) {
			return new WP_Error( 'bt_mcp_snippet_recovery_failed', 'The interrupted snippet could not be switched off.' );
		}
		$fresh = BT_MCP_Snippets_Adapter::fresh( $id );
		if ( ! $fresh || ! empty( $fresh->active ) ) {
			return new WP_Error( 'bt_mcp_snippet_recovery_failed', 'The interrupted snippet still reads active after it was switched off.' );
		}
		return true;
	}
}
