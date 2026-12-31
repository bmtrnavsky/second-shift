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

	/** Pending one-click undo row to fingerprint while the lock is held. */
	private static $undo_after = null;

	/** Outcome of the last recovery in this request: '', 'rolled_back' or 'needs_look'. */
	private static $last_recovery = '';

	/**
	 * Outcome of the last recovery this request ran.
	 *
	 * @return string '', 'rolled_back' or 'needs_look'.
	 */
	public static function last_recovery_status() {
		return self::$last_recovery;
	}

	/**
	 * Remember the undo ledger row this call fingerprints once the guarded
	 * change succeeds, so the capture runs before the lock is released and
	 * cannot see another request's later write.
	 *
	 * @param int    $undo_id Ledger id (0 clears it).
	 * @param string $tool    Tool name.
	 * @param array  $args    Handler arguments.
	 */
	public static function arm_after( $undo_id, $tool, $args ) {
		self::$undo_after = ( (int) $undo_id > 0 && '' !== (string) $tool )
			? array( 'id' => (int) $undo_id, 'tool' => (string) $tool, 'args' => (array) $args )
			: null;
	}

	/**
	 * Drop a pending fingerprint (failed or reverted change).
	 */
	public static function disarm_after() {
		self::$undo_after = null;
	}

	/**
	 * Fingerprint the pending undo row now, while the change lock is still
	 * held. A no-op when the guarded change already recorded it.
	 */
	public static function flush_after() {
		$pending          = self::$undo_after;
		self::$undo_after = null;
		if ( ! $pending || ! class_exists( 'BT_MCP_Undo' ) ) {
			return;
		}
		try {
			BT_MCP_Undo::record_after( $pending['id'], $pending['tool'], $pending['args'] );
		} catch ( Throwable $e ) {
			// The fingerprint is only for the owner's one-click undo.
		}
	}

	/**
	 * Close a checked change that succeeded: put normal plugin order back
	 * first so the after-change fingerprint is taken on the state the owner
	 * sees, then record it under the lock and release the lock.
	 *
	 * @param array $ctx Change context.
	 */
	public static function complete_change( $ctx ) {
		$before = isset( $ctx['marker']['before_active_plugins'] ) && is_array( $ctx['marker']['before_active_plugins'] ) ? $ctx['marker']['before_active_plugins'] : null;
		self::stop_open_change( $before );
		self::flush_after();
		self::$current_id = '';
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
	}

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
	 * @return bool Whether both protection files were written.
	 */
	private static function protect_backup( $dir ) {
		if ( 'protect' === self::test_failure( 'protect' ) ) {
			return false;
		}
		$index = @file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- return value reports failure.
		$deny  = @file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- return value reports failure.
		return false !== $index && false !== $deny;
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
		$here = @stat( self::content_dir() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- missing stat skips the check.
		$from = @stat( dirname( $source ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- missing stat skips the check.
		if ( $here && $from && isset( $here['dev'], $from['dev'] ) && (int) $here['dev'] !== (int) $from['dev'] ) {
			return self::copy_failed( 'The installed files for "' . $target . '" are on a different disk from wp-content, so the old version could not be put back by a rename and nothing was changed.' );
		}
		$dir   = self::content_dir() . '/' . self::BACKUP_PREFIX . bin2hex( random_bytes( 6 ) );
		$entry = basename( $source );
		if ( ! @mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked by is_dir.
			return self::copy_failed( 'The old version of "' . $target . '" could not be copied, so nothing was changed.' );
		}
		if ( ! self::protect_backup( $dir ) ) {
			self::remove_path( $dir );
			return self::copy_failed( 'The temporary copy of "' . $target . '" could not be protected, so nothing was changed.' );
		}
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
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			// Copies live in a shared wp-content; another site's open change
			// marker is not visible from here.
			return;
		}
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
		if ( ! self::move_plugin_first() ) {
			self::$current_id = '';
			delete_option( self::MARKER );
			self::stop_open_change();
			self::remove_path( $backup['dir'] );
			BT_MCP_Change_Lock::release();
			return self::order_failed();
		}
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
	 * @return array|WP_Error Context, or a refusal.
	 */
	public static function begin_snippet( $id, $targets ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$before = is_array( $targets ) ? BT_MCP_Site_Check::snapshot( $targets ) : null;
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
		if ( ! self::move_plugin_first() ) {
			self::$current_id = '';
			delete_option( self::MARKER );
			self::stop_open_change();
			BT_MCP_Change_Lock::release();
			return self::order_failed();
		}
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
	 * Make sure this request still holds the lock AND the open marker is
	 * still the one it started, before the next step touches state.
	 *
	 * @param array $ctx Change context.
	 * @return true|WP_Error
	 */
	private static function ensure_context_lock( $ctx ) {
		$lock = self::ensure_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$marker = self::read_marker();
		$id     = isset( $ctx['marker']['id'] ) ? (string) $ctx['marker']['id'] : '';
		if ( ! is_array( $marker ) || '' === $id || ! isset( $marker['id'] ) || (string) $marker['id'] !== $id ) {
			return new WP_Error( 'bt_mcp_change_lock_lost', 'The open change was finished by another request, so this request stopped.' );
		}
		return true;
	}

	/**
	 * Refusal when Second Shift could not be moved first in the active
	 * plugin list, so crash recovery could run too late.
	 *
	 * @return WP_Error
	 */
	private static function order_failed() {
		return new WP_Error( 'bt_mcp_plugin_order_failed', 'Second Shift could not be moved first in the active plugin list, so crash recovery could run too late. Nothing was changed.', array( 'status' => 500 ) );
	}

	/**
	 * Move Second Shift to the front of the saved active plugin list while a
	 * change is open, so recovery runs before a broken plugin loads.
	 *
	 * @return bool True when the saved order starts with Second Shift, or
	 *              when Second Shift is not an ordinary active plugin.
	 */
	private static function move_plugin_first() {
		if ( 'order' === self::test_failure( 'order' ) ) {
			return false;
		}
		$ours = defined( 'BT_MCP_FILE' ) && function_exists( 'plugin_basename' ) ? plugin_basename( BT_MCP_FILE ) : 'bt-mcp/bt-mcp.php';
		$list = array_values( (array) get_option( 'active_plugins', array() ) );
		if ( ! in_array( $ours, $list, true ) ) {
			return true;
		}
		update_option( 'active_plugins', $list );
		$saved = array_values( (array) get_option( 'active_plugins', array() ) );
		return isset( $saved[0] ) && $ours === $saved[0];
	}

	/**
	 * The refusal when this request lost the change lock to another request.
	 *
	 * @return WP_Error
	 */
	private static function lost_lock_error() {
		return new WP_Error( 'bt_mcp_change_lock_lost', 'The change lock was lost and another request took it over, so this update was left for that request to recover. Check the site before retrying.', array( 'status' => 409 ) );
	}

	/**
	 * Check the site after an update and roll the old files back if it broke.
	 *
	 * @param array $ctx           Update context.
	 * @param bool  $keep_unknown  Keep the marker open when the site could not
	 *                             be checked, so the caller can roll back.
	 * @param bool  $finalize     False keeps the marker, copy and lock open so
	 *                            the caller can restore the old files.
	 * @return array|WP_Error Health result, or a rolled-back refusal.
	 */
	public static function finish_update( $ctx, $keep_unknown = false, $finalize = true ) {
		$after = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
		$cmp   = BT_MCP_Site_Check::compare( $ctx['before'], $after );
		$lock  = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		if ( 'failed' === $cmp['state'] ) {
			return self::roll_back_update( $ctx, $cmp, false );
		}
		if ( 'unknown' === $cmp['state'] && ! empty( $cmp['timed_out'] ) && ! $keep_unknown && $finalize ) {
			return self::roll_back_update( $ctx, $cmp, true );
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
			if ( $keep_unknown || ! $finalize ) {
				return $out;
			}
		}
		if ( ! $finalize ) {
			return $out;
		}
		$dir = $ctx['marker']['undo']['backup_dir'];
		if ( 'ok' === $cmp['state'] ) {
			// Record that the new files are kept before deleting the copy, so
			// an interrupted cleanup is never mistaken for a bad update.
			$marker              = $ctx['marker'];
			$marker['committed'] = true;
			if ( false !== update_option( self::MARKER, $marker, false ) ) {
				self::remove_path( $dir );
			}
		}
		self::clear_context( $ctx );
		return $out;
	}

	/**
	 * Handle an upgrader refusal: the files may have been partly swapped, so
	 * check the site, put the old version back and report it.
	 *
	 * @param array    $ctx   Update context.
	 * @param WP_Error $error Original upgrader error.
	 * @return WP_Error
	 */
	public static function failed_update( $ctx, $error ) {
		$health = self::finish_update( $ctx, true, false );
		if ( is_wp_error( $health ) ) {
			return $health;
		}
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		$cmp      = array( 'failed' => array( 'update' => $error->get_error_message() ) );
		$restored = self::restore_recorded( $ctx['marker'] );
		if ( is_wp_error( $restored ) ) {
			self::abandon_context();
			return self::rolled_back_error( $ctx, $cmp['failed'], $restored, false, false );
		}
		// The files are already back; roll_back_update must not restore again.
		$ctx['marker']['restoring'] = true;
		$recheck = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
		$rc      = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
		if ( 'failed' === $rc['state'] ) {
			return self::roll_back_update( $ctx, $cmp );
		}
		self::clear_context( $ctx );
		return $error;
	}

	/**
	 * Put the old files back after a failed or timed-out check, then try one repair.
	 *
	 * @param array $ctx       Update context.
	 * @param array $cmp       Comparison result.
	 * @param bool  $timed_out True when pages that answered before kept timing out.
	 * @return WP_Error
	 */
	private static function roll_back_update( $ctx, $cmp, $timed_out = false ) {
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		$reasons    = $timed_out ? ( isset( $cmp['timed_out'] ) ? (array) $cmp['timed_out'] : array() ) : ( isset( $cmp['failed'] ) ? (array) $cmp['failed'] : array() );
		$restored   = self::restore_recorded( $ctx['marker'] );
		$still      = false;
		$unverified = false;
		$off        = false;
		if ( ! is_wp_error( $restored ) ) {
			$recheck    = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
			$rc         = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
			$still      = 'failed' === $rc['state'];
			$unverified = 'unknown' === $rc['state'];
			if ( $still && 'plugin' === $ctx['kind'] && current_user_can( 'activate_plugin', $ctx['target'] ) ) {
				$lock = self::ensure_context_lock( $ctx );
				if ( is_wp_error( $lock ) ) {
					self::abandon_context();
					return self::lost_lock_error();
				}
				deactivate_plugins( array( $ctx['target'] ) );
				$off = ! is_plugin_active( $ctx['target'] );
				if ( $off ) {
					// Keep the marker's saved list in step so recovery never
					// switches the broken plugin back on.
					$active = array_values( array_diff( (array) get_option( 'active_plugins', array() ), array( $ctx['target'] ) ) );
					$marker = self::read_marker();
					if ( is_array( $marker ) ) {
						$marker['before_active_plugins'] = $active;
						update_option( self::MARKER, $marker, false );
					}
					$ctx['marker']['before_active_plugins'] = $active;
				}
				$recheck    = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
				$rc         = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
				$still      = 'failed' === $rc['state'];
				$unverified = 'unknown' === $rc['state'];
			}
		} else {
			self::abandon_context();
			return self::rolled_back_error( $ctx, $reasons, $restored, $off, false, false, $timed_out );
		}
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		self::clear_context( $ctx );
		return self::rolled_back_error( $ctx, $reasons, $restored, $off, $still, $unverified, $timed_out );
	}

	/**
	 * The refusal returned when an update was rolled back.
	 *
	 * @param array $ctx        Update context.
	 * @param array $failed     Failed or timed-out pages and reasons.
	 * @param mixed $restored   true or WP_Error.
	 * @param bool  $off        Whether the plugin was also switched off.
	 * @param bool  $still      Whether the site still fails after repair.
	 * @param bool  $unverified Whether the recheck after rollback could not verify the server.
	 * @param bool  $timed_out  Whether the rollback was triggered by repeated timeouts.
	 * @return WP_Error
	 */
	private static function rolled_back_error( $ctx, $failed, $restored, $off, $still = false, $unverified = false, $timed_out = false ) {
		$kind = isset( $ctx['kind'] ) ? (string) $ctx['kind'] : 'plugin';
		$what = ( 'theme' === $kind ? 'theme' : 'plugin' ) . ' "' . $ctx['target'] . '"';
		if ( $timed_out ) {
			if ( is_wp_error( $restored ) ) {
				$message = 'The update of ' . $what . ' could not be verified because pages stopped answering, and the old version could not be restored: ' . $restored->get_error_message();
			} elseif ( $still ) {
				$message = 'The update of ' . $what . ' was undone (the old version is back) after pages stopped answering, and the site still fails' . ( $off ? ' even after the plugin was switched off' : '' ) . '. Fix the site by hand; do not try the same update again.';
			} elseif ( $unverified ) {
				$message = 'The update of ' . $what . ' was undone (the old version is back) because the server could not be checked after the update (pages kept timing out). The server still could not be checked afterwards, so the old version was kept as a precaution; check the site in a browser.';
			} else {
				$message = 'The update of ' . $what . ' hung the site (pages stopped answering), so the old version was put back. The site loads again. Do not try the same update again.';
			}
		} elseif ( is_wp_error( $restored ) ) {
			$message = 'The update of ' . $what . ' broke the site and the old version could not be restored: ' . $restored->get_error_message();
		} elseif ( $still ) {
			$message = 'The update of ' . $what . ' broke the site. The old version is back, and the site still fails' . ( $off ? ' even after the plugin was switched off' : '' ) . '. Fix the site by hand; do not try the same change again.';
		} elseif ( 'plugin' === $kind && $off ) {
			$message = 'The update of ' . $what . ' broke the site. The old version is back and the plugin is now switched off. Do not try the same update again.';
		} elseif ( $unverified ) {
			$message = 'The update of ' . $what . ' broke the site, so the old version was put back. The site was busy or slow, so it could not be checked again; check it in a browser.';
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
				'recheck_unverified' => (bool) $unverified,
				'timed_out'          => (bool) $timed_out,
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
	 * Leave an unfinished change open for the next request to recover,
	 * without touching the marker or the plugin order.
	 */
	public static function abandon_change() {
		self::abandon_context();
	}

	/**
	 * Delete the marker, put normal plugin order back and release the lock.
	 *
	 * @param array $ctx Change context.
	 */
	private static function clear_context( $ctx ) {
		$before = isset( $ctx['marker']['before_active_plugins'] ) && is_array( $ctx['marker']['before_active_plugins'] ) ? $ctx['marker']['before_active_plugins'] : null;
		self::$current_id = '';
		self::stop_open_change( $before );
		delete_option( self::MARKER );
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
	 * The marker records that restoring started before any file moves, so a
	 * request that dies after the old files are renamed back can still finish
	 * the job on the next request instead of reporting a missing copy.
	 *
	 * @param array $marker Marker.
	 * @return true|WP_Error
	 */
	private static function restore_recorded( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( empty( $undo['action'] ) || 'restore_files' !== $undo['action'] ) {
			return true;
		}
		$source = isset( $undo['source_path'] ) ? (string) $undo['source_path'] : '';
		$dir    = isset( $undo['backup_dir'] ) ? (string) $undo['backup_dir'] : '';
		$entry  = isset( $undo['backup_entry'] ) ? (string) $undo['backup_entry'] : '';
		$copy   = '' !== $dir && '' !== $entry ? $dir . '/' . $entry : '';
		if ( '' === $source ) {
			return new WP_Error( 'bt_mcp_rollback_failed', 'The saved copy of the old files is missing.' );
		}
		if ( '' === $copy || ( ! file_exists( $copy ) && ! is_dir( $copy ) ) ) {
			if ( ! empty( $marker['restoring'] ) ) {
				// The old files were put back before the request died.
				if ( '' !== $dir ) {
					self::remove_path( $dir );
				}
				self::clean_change_caches();
				return true;
			}
			return new WP_Error( 'bt_mcp_rollback_failed', 'The saved copy of the old files is missing.' );
		}
		if ( empty( $marker['restoring'] ) ) {
			$marker['restoring'] = true;
			if ( false === update_option( self::MARKER, $marker, false ) ) {
				return new WP_Error( 'bt_mcp_rollback_failed', 'The restore could not be recorded in the open-change marker, so the files were left alone.' );
			}
		}
		if ( ! self::remove_path( $source ) ) {
			return new WP_Error( 'bt_mcp_rollback_failed', 'The updated files could not be removed.' );
		}
		if ( ! @rename( $copy, $source ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fallback copy below.
			// Different filesystems: copy next to the target first, so an
			// interrupted copy never leaves a partial installed plugin.
			$tmp = $source . '.bt-mcp-restore';
			self::remove_path( $tmp );
			if ( ! self::copy_path( $copy, $tmp ) ) {
				return new WP_Error( 'bt_mcp_rollback_failed', 'The old files could not be copied back.' );
			}
			if ( ! @rename( $tmp, $source ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- checked below.
				return new WP_Error( 'bt_mcp_rollback_failed', 'The old files could not be moved back into place.' );
			}
		}
		self::remove_path( $dir );
		self::clean_change_caches();
		return true;
	}

	/**
	 * Clear cached plugin and theme lists after files move.
	 */
	private static function clean_change_caches() {
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache();
		}
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache();
		}
	}

	/**
	 * Put back active plugins and the active theme from a marker.
	 *
	 * @param array $marker Marker.
	 * @return bool Whether every saved option reads back as saved.
	 */
	private static function restore_state( $marker ) {
		// Write the saved order exactly, without the open-change filter moving
		// Second Shift first again before the comparison.
		remove_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		if ( 'change' === ( isset( $marker['type'] ) ? $marker['type'] : '' ) && isset( $marker['undo']['action'] ) && 'plugin_off' === $marker['undo']['action'] && ! empty( $marker['undo']['ability'] ) ) {
			// Another plugin's action broke the site: recovery switches its
			// owning plugin off instead of restoring the saved active list.
			$plugin = isset( $marker['undo']['plugin'] ) ? (string) $marker['undo']['plugin'] : '';
			$want   = array_values(
				array_filter(
					(array) get_option( 'active_plugins', array() ),
					static function ( $entry ) use ( $plugin ) {
						return (string) $entry !== $plugin;
					}
				)
			);
			update_option( 'active_plugins', $want );
			return array_values( (array) get_option( 'active_plugins', array() ) ) === $want;
		}
		if ( 'change' === ( isset( $marker['type'] ) ? $marker['type'] : '' ) && isset( $marker['undo']['action'] ) && 'theme_back' === $marker['undo']['action'] ) {
			// A theme change crash is undone by the saved theme pair only.
			if ( ! empty( $marker['undo']['stylesheet'] ) ) {
				update_option( 'stylesheet', (string) $marker['undo']['stylesheet'] );
				if ( (string) get_option( 'stylesheet', '' ) !== (string) $marker['undo']['stylesheet'] ) {
					return false;
				}
			}
			if ( ! empty( $marker['undo']['template'] ) ) {
				update_option( 'template', (string) $marker['undo']['template'] );
				if ( (string) get_option( 'template', '' ) !== (string) $marker['undo']['template'] ) {
					return false;
				}
			}
			return true;
		}
		if ( isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ) {
			$want = array_values( $marker['before_active_plugins'] );
			update_option( 'active_plugins', $want );
			if ( array_values( (array) get_option( 'active_plugins', array() ) ) !== $want ) {
				return false;
			}
		}
		if ( ! empty( $marker['before_stylesheet'] ) ) {
			update_option( 'stylesheet', (string) $marker['before_stylesheet'] );
			if ( (string) get_option( 'stylesheet', '' ) !== (string) $marker['before_stylesheet'] ) {
				return false;
			}
		}
		if ( ! empty( $marker['before_template'] ) ) {
			update_option( 'template', (string) $marker['before_template'] );
			if ( (string) get_option( 'template', '' ) !== (string) $marker['before_template'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * WordPress built this request's plugin include list before any plugin
	 * loaded, so a recovery that changes who is active only takes full effect
	 * on a fresh request. Reload once for web requests to deliver that.
	 *
	 * @param bool $changed Whether the active plugin membership changed.
	 */
	private static function reload_after_recovery( $changed ) {
		if ( ! $changed || headers_sent() || defined( 'WP_CLI' ) || empty( $_SERVER['REQUEST_METHOD'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		if ( ! in_array( strtoupper( (string) $_SERVER['REQUEST_METHOD'] ), array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
			return;
		}
		$uri = str_replace( array( "\r", "\n" ), '', (string) $_SERVER['REQUEST_URI'] );
		// Only a path on this site; never a scheme-relative or off-site target.
		if ( '' === $uri || '/' !== $uri[0] || '/' === substr( $uri, 1, 1 ) || '\\' === substr( $uri, 1, 1 ) ) {
			$uri = '/';
		}
		header( 'Location: ' . $uri, true, 302 );
		exit;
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
		if ( false === get_option( self::MARKER, false ) ) {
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
	 *
	 * @param array|null $before Saved active plugin list from the marker.
	 * @return bool Whether the saved order was written.
	 */
	private static function stop_open_change( $before = null ) {
		remove_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
		if ( ! self::$order_touched ) {
			return true;
		}
		$current = array_values( (array) get_option( 'active_plugins', array() ) );
		if ( is_array( $before ) ) {
			// Restore the saved order but keep this change's membership
			// (a plugin switched on stays on, one switched off stays off).
			$active = array();
			foreach ( $before as $plugin ) {
				if ( in_array( $plugin, $current, true ) ) {
					$active[] = $plugin;
				}
			}
			foreach ( $current as $plugin ) {
				if ( ! in_array( $plugin, $active, true ) ) {
					$active[] = $plugin;
				}
			}
		} else {
			$active = $current;
			sort( $active );
		}
		self::$order_touched = false;
		if ( array_values( (array) get_option( 'active_plugins', array() ) ) === $active ) {
			return true;
		}
		update_option( 'active_plugins', $active );
		return array_values( (array) get_option( 'active_plugins', array() ) ) === $active;
	}

	/**
	 * Read the open-change marker without the request's cached copy, so a
	 * second read after taking the lock sees what is stored now.
	 *
	 * @return array|false
	 */
	private static function read_marker() {
		wp_cache_delete( self::MARKER, 'options' );
		return get_option( self::MARKER, false );
	}

	/**
	 * Remove old copy folders at most once an hour when no change is open.
	 */
	private static function sweep_orphans_if_due() {
		if ( get_transient( 'bt_mcp_orphan_sweep' ) ) {
			return;
		}
		set_transient( 'bt_mcp_orphan_sweep', 1, self::ORPHAN_AGE );
		self::sweep_orphans();
	}

	/**
	 * Shutdown handler: finish the rollback when this request dies mid-change.
	 * Never throws, so a plugin error during recovery cannot fatal the site.
	 */
	public static function shutdown_recovery() {
		try {
			self::run_shutdown_recovery();
		} catch ( Throwable $e ) {
			self::recover_after_exception( get_option( self::MARKER, false ), $e );
		}
	}

	/**
	 * Shutdown rollback body. Only a request that still holds the lock may
	 * change files or options.
	 */
	private static function run_shutdown_recovery() {
		$marker = get_option( self::MARKER, false );
		if ( ! is_array( $marker ) || empty( $marker['id'] ) || $marker['id'] !== self::$current_id ) {
			return;
		}
		if ( ! BT_MCP_Change_Lock::held() ) {
			self::abandon_context();
			return;
		}
		if ( 'change' === ( isset( $marker['type'] ) ? $marker['type'] : '' ) ) {
			$result = self::apply_undo( $marker );
			if ( ! $result['ok'] || ! self::restore_state( $marker ) ) {
				self::abandon_context();
				return;
			}
			self::finish_recovery_outcome( $marker );
			$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
			self::stop_open_change( $before );
			delete_option( self::MARKER );
			BT_MCP_Change_Lock::release();
			return;
		}
		if ( empty( $marker['committed'] ) ) {
			$restored = self::restore_recorded( $marker );
			if ( is_wp_error( $restored ) ) {
				self::abandon_context();
				return;
			}
			$second = self::finish_second_part( $marker );
			if ( is_wp_error( $second ) ) {
				self::abandon_context();
				return;
			}
		}
		if ( ! self::restore_state( $marker ) ) {
			self::abandon_context();
			return;
		}
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		self::stop_open_change( $before );
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
	}

	/**
	 * First part of crash recovery: runs at the top of the main plugin file,
	 * before other plugins load. Never throws: a broken option hook must not
	 * fatal every request.
	 *
	 * @return bool Whether a recovery ran.
	 */
	public static function early_recovery() {
		try {
			return self::run_early_recovery();
		} catch ( Throwable $e ) {
			self::recover_after_exception( get_option( self::MARKER, false ), $e );
			return false;
		}
	}

	/**
	 * Early recovery body. Restores files, the active plugin list and the
	 * active theme, and keeps snippets off for this visit when needed.
	 *
	 * @return bool Whether a recovery ran.
	 */
	private static function run_early_recovery() {
		if ( false === get_option( self::MARKER, false ) ) {
			self::sweep_orphans_if_due();
			return false;
		}
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			// Another request is changing the site right now; keep Second Shift
			// first if this request saves the active plugin list.
			add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
			return false;
		}
		// Read the marker again under the lock: a visitor that paused before
		// acquiring must not act on a marker the update already finished.
		$marker = self::read_marker();
		if ( false === $marker ) {
			BT_MCP_Change_Lock::release();
			return false;
		}
		if ( ! is_array( $marker ) || empty( $marker['type'] ) || empty( $marker['id'] ) ) {
			delete_option( self::MARKER );
			BT_MCP_Change_Lock::release();
			return false;
		}
		if ( ! empty( $marker['committed'] ) ) {
			// The update finished; only its cleanup was interrupted.
			$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
			if ( ! empty( $undo['backup_dir'] ) ) {
				self::remove_path( (string) $undo['backup_dir'] );
			}
			if ( ! self::restore_state( $marker ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
			self::stop_open_change( $before );
			delete_option( self::MARKER );
			BT_MCP_Change_Lock::release();
			return true;
		}
		if ( 'snippet' === $marker['type'] && ! defined( 'CODE_SNIPPETS_SAFE_MODE' ) ) {
			define( 'CODE_SNIPPETS_SAFE_MODE', true );
		}
		$membership_changed = false;
		if ( empty( $marker['first_done'] ) ) {
			if ( 'change' === $marker['type'] && ! self::early_undo( $marker ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			$restored = self::restore_recorded( $marker );
			if ( is_wp_error( $restored ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			$active_before = array_values( (array) get_option( 'active_plugins', array() ) );
			if ( ! self::restore_state( $marker ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			$active_after = array_values( (array) get_option( 'active_plugins', array() ) );
			sort( $active_before );
			sort( $active_after );
			$membership_changed = $active_before !== $active_after;
		}
		if ( ! empty( $marker['needs_second'] ) ) {
			$marker['first_done'] = true;
			if ( false === update_option( self::MARKER, $marker, false ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
			self::move_plugin_first();
			self::reload_after_recovery( $membership_changed );
			return true;
		}
		if ( 'change' === ( isset( $marker['type'] ) ? $marker['type'] : '' ) ) {
			self::finish_recovery_outcome( $marker );
		} elseif ( empty( $marker['needs_second'] ) ) {
			// File update or other one-part change: the old files/state are back.
			self::log_recovery( $marker, false );
		}
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		self::stop_open_change( $before );
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
		self::reload_after_recovery( $membership_changed );
		return true;
	}

	/**
	 * Second part of crash recovery: runs once WordPress and other plugins
	 * have loaded, for changes that need them to undo. Never throws.
	 */
	public static function after_load_recovery() {
		try {
			self::run_after_load_recovery();
		} catch ( Throwable $e ) {
			self::recover_after_exception( self::read_marker(), $e );
		}
	}

	/**
	 * Second-part recovery body.
	 */
	private static function run_after_load_recovery() {
		$marker = self::read_marker();
		if ( ! is_array( $marker ) || empty( $marker['id'] ) ) {
			return;
		}
		$marker_id = (string) $marker['id'];
		if ( empty( $marker['first_done'] ) && empty( $marker['committed'] ) ) {
			self::early_recovery();
			$marker = self::read_marker();
			if ( ! is_array( $marker ) || (string) $marker['id'] !== $marker_id || ( empty( $marker['first_done'] ) && empty( $marker['committed'] ) ) ) {
				return;
			}
		}
		if ( ! BT_MCP_Change_Lock::held() ) {
			$lock = BT_MCP_Change_Lock::acquire();
			if ( is_wp_error( $lock ) ) {
				return;
			}
			$marker = self::read_marker();
			if ( ! is_array( $marker ) || empty( $marker['id'] ) || (string) $marker['id'] !== $marker_id ) {
				BT_MCP_Change_Lock::release();
				return;
			}
		}
		if ( ! empty( $marker['committed'] ) ) {
			$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
			if ( ! empty( $undo['backup_dir'] ) ) {
				self::remove_path( (string) $undo['backup_dir'] );
			}
			if ( ! self::restore_state( $marker ) ) {
				BT_MCP_Change_Lock::release();
				return;
			}
			$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
			self::stop_open_change( $before );
			delete_option( self::MARKER );
			BT_MCP_Change_Lock::release();
			return;
		}
		$finished = self::finish_second_part( $marker );
		if ( is_wp_error( $finished ) ) {
			BT_MCP_Change_Lock::release();
			return;
		}
		if ( ! self::restore_state( $marker ) ) {
			BT_MCP_Change_Lock::release();
			return;
		}
		if ( in_array( isset( $marker['type'] ) ? $marker['type'] : '', array( 'change', 'snippet' ), true ) ) {
			self::finish_recovery_outcome( $marker );
		}
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		self::stop_open_change( $before );
		do_action( 'bt_mcp_finish_open_change', $marker );
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
	}

	/**
	 * Recheck the site after recovery, reactivate an owner plugin when the
	 * site still fails, and record the outcome for the morning email.
	 *
	 * @param array $marker Marker.
	 */
	private static function finish_recovery_outcome( $marker ) {
		$still = self::recovery_outcome();
		$undo  = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( $still && ! empty( $undo['reactivate_if_still'] ) && ! empty( $undo['plugin'] ) ) {
			self::undo_plugin_on( array( 'plugin' => (string) $undo['plugin'] ) );
		}
		self::log_recovery( $marker, $still );
	}

	/**
	 * Record one recovery outcome in the audit log. Safe before pluggable.php.
	 *
	 * @param array  $marker        Marker.
	 * @param bool   $still         Whether the site still fails.
	 * @param string $exception     Exception class name, or ''.
	 * @param bool   $restore_failed Whether the undo could not be confirmed.
	 */
	private static function log_recovery( $marker, $still, $exception = '', $restore_failed = false ) {
		$tool = isset( $marker['tool'] ) ? (string) $marker['tool'] : '';
		if ( '' === $tool ) {
			$type = isset( $marker['type'] ) ? (string) $marker['type'] : '';
			$map  = array(
				'plugin_update' => 'wp_update_plugin',
				'theme_update'  => 'wp_update_theme',
				'snippet'       => 'wp_activate_snippet',
			);
			$tool = isset( $map[ $type ] ) ? $map[ $type ] : '';
		}
		if ( '' === $tool ) {
			return;
		}
		self::$last_recovery = ( $still || $restore_failed ) ? 'needs_look' : 'rolled_back';
		if ( ! class_exists( 'BT_MCP_Audit' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/class-bt-mcp-audit.php' ) ) {
			require_once BT_MCP_DIR . 'includes/class-bt-mcp-audit.php';
		}
		if ( class_exists( 'BT_MCP_Audit' ) ) {
			$target = isset( $marker['target'] ) ? (string) $marker['target'] : '';
			$detail = 'bt_mcp_change_reverted recovery'
				. ( $still ? ' still_broken=1' : '' )
				. ( $restore_failed ? ' restore_failed=1' : '' )
				. ( '' !== $exception ? ' exception=' . $exception : '' );
			BT_MCP_Audit::log( $tool, array( 'id' => $target ), 'error', $detail );
		}
	}

	/**
	 * Clean up after a recovery attempt threw. Tries the undo once more (an
	 * option hook that throws after writing has already put the value back,
	 * so the second write is a no-op), then always clears the marker and the
	 * lock so the site keeps serving.
	 *
	 * @param mixed     $marker Marker option, if readable.
	 * @param Throwable $e      Caught error.
	 */
	private static function recover_after_exception( $marker, $e ) {
		if ( ! is_array( $marker ) || empty( $marker['id'] ) ) {
			try {
				BT_MCP_Change_Lock::release();
			} catch ( Throwable $ignored ) {
				// Lock already gone.
			}
			return;
		}
		$restored = false;
		try {
			if ( 'change' === ( isset( $marker['type'] ) ? (string) $marker['type'] : '' ) ) {
				$result   = self::apply_undo( $marker );
				$restored = ! empty( $result['ok'] );
			} else {
				$restored = true;
			}
			if ( ! self::restore_state( $marker ) ) {
				$restored = false;
			}
		} catch ( Throwable $ignored ) {
			$restored = false;
		}
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		try {
			self::stop_open_change( $before );
		} catch ( Throwable $ignored ) {
			// Order restore is best effort here.
		}
		self::$current_id = '';
		// Clear the marker and lock before any site check, or the loopback
		// request would run this recovery again and collide with the lock.
		delete_option( self::MARKER );
		try {
			BT_MCP_Change_Lock::release();
		} catch ( Throwable $ignored ) {
			// Lock already gone.
		}
		$still = true;
		if ( $restored ) {
			try {
				$still = self::recovery_outcome();
			} catch ( Throwable $ignored ) {
				$still = true;
			}
		}
		try {
			self::log_recovery( $marker, $still, get_class( $e ), ! $restored );
		} catch ( Throwable $ignored ) {
			// Audit failure must not break recovery.
		}
	}

	/**
	 * Whether any checked page still fails after an interrupted change was undone.
	 *
	 * @return bool
	 */
	private static function recovery_outcome() {
		if ( ! class_exists( 'BT_MCP_Site_Check' ) || ! function_exists( 'wp_remote_get' ) || ! function_exists( 'home_url' ) ) {
			return false;
		}
		$snap = BT_MCP_Site_Check::snapshot( BT_MCP_Site_Check::targets() );
		return BT_MCP_Site_Check::is_broken( $snap );
	}

	/**
	 * Undo the second-part actions a marker recorded.
	 *
	 * @param array $marker Marker.
	 * @return true|WP_Error
	 */
	private static function finish_second_part( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( ! empty( $undo['action'] ) && 'snippet_off' === $undo['action'] ) {
			return self::deactivate_snippet( isset( $undo['id'] ) ? (int) $undo['id'] : 0 );
		}
		if ( 'change' === ( isset( $marker['type'] ) ? $marker['type'] : '' ) ) {
			$result = self::apply_undo( $marker );
			if ( ! $result['ok'] ) {
				return new WP_Error( 'bt_mcp_change_recovery_failed', isset( $result['reason'] ) ? $result['reason'] : 'The interrupted change could not be undone.' );
			}
			return true;
		}
		return true;
	}

	/**
	 * Undo what can be put back before WordPress and other plugins load.
	 *
	 * @param array $marker Marker.
	 * @return bool Whether the early undo succeeded.
	 */
	private static function early_undo( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		if ( empty( $undo['action'] ) || 'options_restore' !== $undo['action'] ) {
			return true;
		}
		return self::restore_options( $undo );
	}

	/**
	 * Tools whose change waits in YOLO when the undo before-state cannot be
	 * saved, because there would be nothing to put back.
	 *
	 * @param string $tool Tool name.
	 * @return bool
	 */
	public static function requires_before_state( $tool ) {
		return in_array( (string) $tool, array( 'wp_switch_theme', 'wp_install_theme', 'wp_update_template', 'wp_update_global_styles', 'wp_update_custom_css', 'wp_update_theme_mod', 'wp_delete_theme_mod', 'wp_update_permalink_structure', 'wp_update_site_settings' ), true );
	}

	/**
	 * Undo recipe snapshotting the named options as they are now.
	 *
	 * @param string[] $names Option names.
	 * @param bool     $flush Whether restoring also needs a rewrite flush.
	 * @return array Undo recipe for options_restore.
	 */
	public static function options_recipe( $names, $flush = false ) {
		$entries  = array();
		$missing  = new stdClass();
		if ( function_exists( 'wp_cache_delete' ) ) {
			// Read fresh values under the lock, not this request's cached copy.
			wp_cache_delete( 'alloptions', 'options' );
		}
		foreach ( (array) $names as $name ) {
			$name = (string) $name;
			if ( '' === $name ) {
				continue;
			}
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $name, 'options' );
			}
			$raw    = get_option( $name, $missing );
			$exists = $raw !== $missing;
			$entries[] = array(
				'name'   => $name,
				'value'  => $exists ? $raw : null,
				'exists' => $exists,
			);
		}
		return array(
			'action'        => 'options_restore',
			'options'       => $entries,
			'flush_rewrite' => (bool) $flush,
		);
	}

	/**
	 * Start a checked change: lock, before snapshot, optional broken-site
	 * refusal and the open-change marker.
	 *
	 * @param string $tool Tool name.
	 * @param array  $undo Undo recipe.
	 * @param array  $opts target, repair (allow an already broken site), needs_second, require_post_found.
	 * @return array|WP_Error Context or refusal.
	 */
	public static function begin_change( $tool, $undo, $opts = array() ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( ! empty( $opts['option_names'] ) && is_array( $opts['option_names'] ) ) {
			// Snapshot under the lock so a concurrent save cannot go stale.
			$undo = self::options_recipe( $opts['option_names'], ! empty( $opts['flush_rewrite'] ) );
		}
		$targets = BT_MCP_Site_Check::targets();
		$before  = BT_MCP_Site_Check::snapshot( $targets );
		if ( empty( $opts['repair'] ) ) {
			$pre = BT_MCP_Site_Check::precheck( $before );
			if ( is_wp_error( $pre ) ) {
				BT_MCP_Change_Lock::release();
				return $pre;
			}
		}
		$marker = array(
			'id'                    => bin2hex( random_bytes( 8 ) ),
			'type'                  => 'change',
			'tool'                  => (string) $tool,
			'target'                => isset( $opts['target'] ) ? (string) $opts['target'] : (string) $tool,
			'started'               => time(),
			'undo'                  => $undo,
			'before_active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
			'before_stylesheet'     => (string) get_option( 'stylesheet', '' ),
			'before_template'       => (string) get_option( 'template', '' ),
			'needs_second'          => ! empty( $opts['needs_second'] ),
		);
		if ( ! self::save_marker( $marker ) ) {
			BT_MCP_Change_Lock::release();
			return self::marker_failed();
		}
		self::$current_id = $marker['id'];
		self::start_open_change();
		if ( ! self::move_plugin_first() ) {
			self::$current_id = '';
			delete_option( self::MARKER );
			self::stop_open_change();
			BT_MCP_Change_Lock::release();
			return self::order_failed();
		}
		return array(
			'marker'  => $marker,
			'before'  => $before,
			'targets' => $targets,
			'opts'    => is_array( $opts ) ? $opts : array(),
			'kind'    => 'change',
			'target'  => $marker['target'],
		);
	}

	/**
	 * Check the site after a change, undo it when it broke, and close the
	 * context otherwise.
	 *
	 * @param array $ctx Change context from begin_change().
	 * @return array|WP_Error Health fields, or a reverted refusal.
	 */
	public static function finish_change( $ctx ) {
		$health = self::check_now( $ctx );
		$cmp    = $health[0];
		$lock   = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		if ( 'failed' === $cmp['state'] ) {
			return self::revert_change( $ctx, $cmp, false );
		}
		if ( 'unknown' === $cmp['state'] && ! empty( $cmp['timed_out'] ) && ! empty( $ctx['opts']['revert_on_timeout'] ) ) {
			return self::revert_change( $ctx, $cmp, true );
		}
		$out = array(
			'health'        => $cmp['state'],
			'health_checks' => $cmp['checks'],
		);
		if ( $cmp['notes'] ) {
			$out['health_notes'] = $cmp['notes'];
		}
		if ( 'unknown' === $cmp['state'] ) {
			$out['health_note'] = 'The site could not be fetched from itself, so the change is active but unverified. Check the site in a browser.';
		}
		self::complete_change( $ctx );
		return $out;
	}

	/**
	 * Replace the undo recipe of an open change (for an id learned from the
	 * handler's result).
	 *
	 * @param array $ctx  Change context.
	 * @param array $undo New undo recipe.
	 * @return array Updated context.
	 */
	public static function update_undo( $ctx, $undo ) {
		$ctx['marker']['undo'] = $undo;
		update_option( self::MARKER, $ctx['marker'], false );
		return $ctx;
	}

	/**
	 * Compare the site now with the context baseline.
	 *
	 * @param array $ctx Change context.
	 * @return array{0:array,1:array} Comparison and after snapshot.
	 */
	private static function check_now( $ctx ) {
		$after = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
		$cmp   = BT_MCP_Site_Check::compare( $ctx['before'], $after );
		if ( ! empty( $ctx['opts']['require_post_found'] ) && 'failed' !== $cmp['state'] ) {
			$problem = BT_MCP_Site_Check::permalink_problem();
			if ( '' !== $problem ) {
				$cmp['state']          = 'failed';
				$cmp['failed']['post'] = $problem;
			}
		}
		return array( $cmp, $after );
	}

	/**
	 * Undo a change that broke or hung the site, check again and report what happened.
	 *
	 * @param array $ctx       Change context.
	 * @param array $cmp       Comparison that failed or timed out.
	 * @param bool  $timed_out True when pages that answered before kept timing out.
	 * @return WP_Error
	 */
	private static function revert_change( $ctx, $cmp, $timed_out = false ) {
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		$undo = self::apply_undo( isset( $ctx['marker'] ) ? $ctx['marker'] : array() );
		$recheck = self::check_now( $ctx );
		$still   = 'failed' === $recheck[0]['state'];
		$unverified = false;
		if ( $still ) {
			// A page that never answered the recheck is "busy or slow", not proven
			// broken: a hung request from the failed check may still hold a worker.
			$hard = false;
			foreach ( (array) $recheck[0]['failed'] as $key => $reason ) {
				$page = isset( $recheck[1]['pages'][ $key ] ) ? $recheck[1]['pages'][ $key ] : null;
				if ( ! $page || 'unknown' !== $page['state'] ) {
					$hard = true;
					break;
				}
			}
			$still      = $hard;
			$unverified = ! $hard;
		} elseif ( 'unknown' === $recheck[0]['state'] ) {
			$unverified = true;
		}
		$undo    = self::reactivate_if_still( $undo, $still );
		$lock    = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		if ( $undo['ok'] ) {
			self::clear_context( $ctx );
		} else {
			self::abandon_context();
		}
		$reasons = $timed_out ? ( isset( $cmp['timed_out'] ) ? (array) $cmp['timed_out'] : array() ) : ( isset( $cmp['failed'] ) ? (array) $cmp['failed'] : array() );
		return self::reverted_error( $ctx, $reasons, $undo, $still, $recheck[1], $unverified, $timed_out );
	}

	/**
	 * Turn an owning plugin back on when switching it off did not fix the
	 * site, as for another plugin's settings or code action.
	 *
	 * @param array $undo  Undo result.
	 * @param bool  $still Whether the site still fails.
	 * @return array Undo result.
	 */
	private static function reactivate_if_still( $undo, $still ) {
		if ( ! $still || empty( $undo['reactivate'] ) || '' === (string) $undo['reactivate'] ) {
			return $undo;
		}
		$plugin = (string) $undo['reactivate'];
		$done   = false;
		if ( function_exists( 'activate_plugin' ) ) {
			$result = activate_plugin( $plugin, '', false, true );
			$done   = ( ! is_wp_error( $result ) || 'unexpected_output' === $result->get_error_code() ) && function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin );
		}
		$undo['reactivated'] = $done;
		if ( $done ) {
			$undo['done'][] = 'switched ' . $plugin . ' back on because the site still failed';
		}
		return $undo;
	}

	/**
	 * Undo recipe applied by the owner's one-click undo, then check the
	 * site. Unlike a change made by the agent, this is allowed on an
	 * already broken site: putting a bad change back is a repair.
	 *
	 * @param array         $recipe Undo recipe.
	 * @param callable|null $verify Optional stale check run while the lock is held.
	 * @return array{ok:bool,done:array,reason:string,site:string,error?:WP_Error}
	 */
	public static function undo_now( $recipe, $verify = null ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return array( 'ok' => false, 'done' => array(), 'reason' => $lock->get_error_message(), 'site' => 'unknown' );
		}
		if ( is_callable( $verify ) ) {
			$check = call_user_func( $verify );
			if ( is_wp_error( $check ) ) {
				BT_MCP_Change_Lock::release();
				return array( 'ok' => false, 'done' => array(), 'reason' => '', 'site' => 'unknown', 'error' => $check );
			}
		}
		$targets = BT_MCP_Site_Check::targets();
		$before  = BT_MCP_Site_Check::snapshot( $targets );
		$result  = self::apply_undo( array( 'undo' => (array) $recipe ) );
		$after   = BT_MCP_Site_Check::after( $before, $targets );
		$cmp     = BT_MCP_Site_Check::compare( $before, $after );
		$state   = $cmp['state'];
		// Putting the permalinks back must also pass the post-URL probe.
		if ( 'failed' !== $state && ! empty( $recipe['flush_rewrite'] ) && class_exists( 'BT_MCP_Site_Check' ) ) {
			if ( '' !== BT_MCP_Site_Check::permalink_problem() ) {
				$state = 'failed';
			}
		}
		BT_MCP_Change_Lock::release();
		$result['reactivate'] = '';
		$result['site']       = $state;
		return $result;
	}

	/**
	 * Apply a marker's undo recipe.
	 *
	 * @param array $marker Marker.
	 * @return array{ok:bool,done:array,reason:string,reactivate:string}
	 */
	private static function apply_undo( $marker ) {
		$undo = isset( $marker['undo'] ) && is_array( $marker['undo'] ) ? $marker['undo'] : array();
		$action = isset( $undo['action'] ) ? (string) $undo['action'] : '';
		switch ( $action ) {
			case 'plugin_off':
				return self::undo_plugin_off( $undo );
			case 'plugin_on':
				return self::undo_plugin_on( $undo );
			case 'theme_back':
				return self::undo_theme_back( $undo );
			case 'options_restore':
				return self::undo_options( $undo );
			case 'template_restore':
				return self::undo_template( $undo );
			case 'custom_css_restore':
				return self::undo_custom_css( $undo );
			case 'global_styles_restore':
				return self::undo_global_styles( $undo );
			case 'wpcode_off':
				return self::undo_wpcode( $undo, false );
			case 'wpcode_on':
				return self::undo_wpcode( $undo, true );
			case 'ability_run':
				return self::undo_ability( $undo );
			case 'snippet_off':
				return self::undo_snippet( $undo, false );
			case 'snippet_on':
				return self::undo_snippet( $undo, true );
			case 'none':
				return array(
					'ok'         => true,
					'done'       => array(),
					'reason'     => isset( $undo['reason'] ) ? (string) $undo['reason'] : '',
					'reactivate' => '',
				);
		}
		return array( 'ok' => true, 'done' => array(), 'reason' => '', 'reactivate' => '' );
	}

	/**
	 * Whether a plugin entry file is Second Shift or the MCP Adapter.
	 *
	 * @param string $plugin Plugin entry file.
	 * @return bool
	 */
	private static function protected_plugin( $plugin ) {
		$ours = defined( 'BT_MCP_FILE' ) && function_exists( 'plugin_basename' ) ? plugin_basename( BT_MCP_FILE ) : 'bt-mcp/bt-mcp.php';
		$slug = strtok( (string) $plugin, '/' );
		return $plugin === $ours || in_array( $slug, array( 'bt-mcp', 'mcp-adapter' ), true );
	}

	/**
	 * Undo action: switch a plugin off.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_plugin_off( $undo ) {
		$plugin = isset( $undo['plugin'] ) ? (string) $undo['plugin'] : '';
		$return = array( 'ok' => false, 'done' => array(), 'reason' => 'the plugin to switch off is missing', 'reactivate' => '' );
		if ( '' === $plugin || self::protected_plugin( $plugin ) ) {
			$return['reason'] = 'Second Shift or the MCP Adapter is never switched off';
			return $return;
		}
		if ( function_exists( 'deactivate_plugins' ) ) {
			deactivate_plugins( array( $plugin ), true );
		}
		$off = function_exists( 'is_plugin_active' ) ? ! is_plugin_active( $plugin ) : false;
		$return['ok'] = $off;
		if ( $off ) {
			$return['done'][] = 'switched off ' . $plugin;
			if ( ! empty( $undo['reactivate_if_still'] ) ) {
				$return['reactivate'] = $plugin;
			}
		} else {
			$return['reason'] = $plugin . ' could not be switched off';
		}
		return $return;
	}

	/**
	 * Undo action: switch a plugin back on.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_plugin_on( $undo ) {
		$plugin = isset( $undo['plugin'] ) ? (string) $undo['plugin'] : '';
		$return = array( 'ok' => false, 'done' => array(), 'reason' => 'the plugin to switch back on is missing', 'reactivate' => '' );
		if ( '' === $plugin ) {
			return $return;
		}
		if ( function_exists( 'activate_plugin' ) ) {
			$result = activate_plugin( $plugin, '', false, true );
			if ( is_wp_error( $result ) && 'unexpected_output' !== $result->get_error_code() ) {
				$return['reason'] = $plugin . ' could not be switched back on: ' . $result->get_error_message();
				return $return;
			}
		}
		$on = function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin );
		$return['ok'] = $on;
		if ( $on ) {
			$return['done'][] = 'switched ' . $plugin . ' back on';
		} else {
			$return['reason'] = $plugin . ' did not read back as active';
		}
		return $return;
	}

	/**
	 * Undo action: switch back to the saved theme.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_theme_back( $undo ) {
		$stylesheet = isset( $undo['stylesheet'] ) ? (string) $undo['stylesheet'] : '';
		$return     = array( 'ok' => false, 'done' => array(), 'reason' => 'the previous theme is missing', 'reactivate' => '' );
		if ( '' === $stylesheet ) {
			return $return;
		}
		if ( function_exists( 'switch_theme' ) ) {
			switch_theme( $stylesheet );
		}
		$back = function_exists( 'get_stylesheet' ) && get_stylesheet() === $stylesheet;
		$return['ok'] = $back;
		if ( $back ) {
			$return['done'][] = 'switched back to theme ' . $stylesheet;
		} else {
			$return['reason'] = 'theme ' . $stylesheet . ' did not become active again';
		}
		return $return;
	}

	/**
	 * Undo action: restore saved option values.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_options( $undo ) {
		$ok = self::restore_options( $undo );
		$return = array( 'ok' => $ok, 'done' => array(), 'reason' => $ok ? '' : 'a saved option value did not read back', 'reactivate' => '' );
		if ( $ok ) {
			$return['done'][] = 'put the saved settings back';
			if ( ! empty( $undo['flush_rewrite'] ) ) {
				global $wp_rewrite;
				if ( is_object( $wp_rewrite ) ) {
					$structure = (string) get_option( 'permalink_structure', '' );
					if ( method_exists( $wp_rewrite, 'set_permalink_structure' ) ) {
						$wp_rewrite->set_permalink_structure( $structure );
					}
					if ( isset( $wp_rewrite->category_base ) ) {
						$wp_rewrite->category_base = (string) get_option( 'category_base', '' );
					}
					if ( isset( $wp_rewrite->tag_base ) ) {
						$wp_rewrite->tag_base = (string) get_option( 'tag_base', '' );
					}
				}
				if ( function_exists( 'flush_rewrite_rules' ) ) {
					flush_rewrite_rules( false );
				}
				$return['done'][] = 'flushed the rewrite rules';
			}
		}
		return $return;
	}

	/**
	 * Put option values (or missing rows) back from an undo recipe.
	 *
	 * @param array $undo Undo recipe.
	 * @return bool
	 */
	private static function restore_options( $undo ) {
		$options = isset( $undo['options'] ) && is_array( $undo['options'] ) ? $undo['options'] : array();
		$missing = new stdClass();
		foreach ( $options as $entry ) {
			$name = isset( $entry['name'] ) ? (string) $entry['name'] : '';
			if ( '' === $name ) {
				return false;
			}
			if ( ! empty( $entry['exists'] ) ) {
				$value = isset( $entry['value'] ) ? $entry['value'] : null;
				update_option( $name, $value );
				$back = get_option( $name, $missing );
				$same = maybe_serialize( $back ) === maybe_serialize( $value );
				if ( ! $same && is_scalar( $back ) && is_scalar( $value ) ) {
					$same = (string) $back === (string) $value;
				}
				if ( ! $same ) {
					return false;
				}
			} else {
				delete_option( $name );
				if ( $missing !== get_option( $name, $missing ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Undo action: put a block template's previous content back.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_template( $undo ) {
		$post_id = isset( $undo['post_id'] ) ? (int) $undo['post_id'] : 0;
		$content = isset( $undo['content'] ) ? (string) $undo['content'] : '';
		$return  = array( 'ok' => false, 'done' => array(), 'reason' => 'the saved template is missing', 'reactivate' => '' );
		if ( $post_id <= 0 || ! function_exists( 'wp_update_post' ) ) {
			return $return;
		}
		$postarr = array(
			'ID'           => $post_id,
			'post_content' => wp_slash( $content ),
		);
		if ( array_key_exists( 'title', $undo ) ) {
			$postarr['post_title'] = wp_slash( (string) $undo['title'] );
		}
		$updated = wp_update_post( $postarr, true );
		if ( is_wp_error( $updated ) ) {
			$return['reason'] = $updated->get_error_message();
			return $return;
		}
		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$ok   = $post && (string) $post->post_content === $content;
		if ( $ok && array_key_exists( 'title', $undo ) ) {
			$ok = (string) $post->post_title === (string) $undo['title'];
		}
		$return['ok'] = $ok;
		if ( $ok ) {
			$return['done'][] = 'put the old template back';
		} else {
			$return['reason'] = 'the old template did not read back';
		}
		return $return;
	}

	/**
	 * Undo action: put a theme's Additional CSS back.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_custom_css( $undo ) {
		$stylesheet = isset( $undo['stylesheet'] ) ? (string) $undo['stylesheet'] : '';
		$css        = isset( $undo['css'] ) ? (string) $undo['css'] : '';
		$return     = array( 'ok' => false, 'done' => array(), 'reason' => 'the saved CSS is missing', 'reactivate' => '' );
		if ( '' === $stylesheet || ! function_exists( 'wp_update_custom_css_post' ) ) {
			return $return;
		}
		$saved = wp_update_custom_css_post( $css, array( 'stylesheet' => $stylesheet ) );
		if ( is_wp_error( $saved ) ) {
			$return['reason'] = $saved->get_error_message();
			return $return;
		}
		$post = function_exists( 'wp_get_custom_css_post' ) ? wp_get_custom_css_post( $stylesheet ) : null;
		$ok   = $post && (string) $post->post_content === $css;
		$return['ok'] = $ok;
		if ( $ok ) {
			$return['done'][] = 'put the old Additional CSS back';
		} else {
			$return['reason'] = 'the old Additional CSS did not read back';
		}
		return $return;
	}

	/**
	 * Undo action: put global styles content back.
	 *
	 * @param array $undo Undo recipe.
	 * @return array Result.
	 */
	private static function undo_global_styles( $undo ) {
		$post_id = isset( $undo['post_id'] ) ? (int) $undo['post_id'] : 0;
		$content = isset( $undo['content'] ) ? (string) $undo['content'] : '';
		$return  = array( 'ok' => false, 'done' => array(), 'reason' => 'the saved global styles are missing', 'reactivate' => '' );
		if ( $post_id <= 0 || ! function_exists( 'wp_update_post' ) ) {
			return $return;
		}
		$updated = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $content ),
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			$return['reason'] = $updated->get_error_message();
			return $return;
		}
		$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
		$ok   = $post && (string) $post->post_content === $content;
		$return['ok'] = $ok;
		if ( $ok ) {
			$return['done'][] = 'put the old global styles back';
		} else {
			$return['reason'] = 'the old global styles did not read back';
		}
		return $return;
	}

	/**
	 * Undo action: put old values back through the ability, then read the
	 * result back so a failed write is reported instead of claimed.
	 *
	 * @param array $undo Undo recipe with ability and input.
	 * @return array Result.
	 */
	private static function undo_ability( $undo ) {
		$name   = isset( $undo['ability'] ) ? (string) $undo['ability'] : '';
		$input  = isset( $undo['input'] ) && is_array( $undo['input'] ) ? $undo['input'] : array();
		$return = array( 'ok' => false, 'done' => array(), 'reason' => 'the action to put back is missing', 'reactivate' => '' );
		if ( '' === $name || ! function_exists( 'wp_get_ability' ) ) {
			return $return;
		}
		$ability = wp_get_ability( $name );
		if ( ! $ability || ! method_exists( $ability, 'execute' ) ) {
			$return['reason'] = $name . ' is not available to put the old values back';
			return $return;
		}
		try {
			$out = $ability->execute( $input );
		} catch ( Throwable $e ) {
			$return['reason'] = $name . ' could not run: ' . $e->getMessage();
			return $return;
		}
		if ( is_wp_error( $out ) ) {
			$return['reason'] = $out->get_error_message();
			return $return;
		}
		$wanted = array();
		foreach ( (array) ( isset( $input['settings'] ) ? $input['settings'] : array() ) as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) ) {
				$wanted[ (string) $item['id'] ] = array_key_exists( 'values', $item ) ? $item['values'] : ( isset( $item['value'] ) ? $item['value'] : null );
			}
		}
		$got = array();
		foreach ( (array) ( isset( $out['settings'] ) ? $out['settings'] : array() ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$got[ (string) $row['id'] ] = isset( $row['value'] ) ? $row['value'] : null;
			}
		}
		foreach ( $wanted as $id => $want ) {
			if ( ! array_key_exists( $id, $got ) || wp_json_encode( $got[ $id ] ) !== wp_json_encode( $want ) ) {
				$return['reason'] = 'setting ' . $id . ' did not read back as the old value';
				return $return;
			}
		}
		$return['ok']     = true;
		$return['done'][] = 'put the old settings back through ' . $name;
		return $return;
	}

	/**
	 * Undo action: switch a WPCode snippet on or off through WPCode's own
	 * status ability.
	 *
	 * @param array $undo Undo recipe.
	 * @param bool  $on   True to switch it on, false to switch it off.
	 * @return array Result.
	 */
	private static function undo_wpcode( $undo, $on = false ) {
		$id     = isset( $undo['id'] ) ? (int) $undo['id'] : 0;
		$return = array( 'ok' => false, 'done' => array(), 'reason' => 'the WPCode snippet id is missing', 'reactivate' => '' );
		if ( $id <= 0 || ! function_exists( 'wp_get_ability' ) ) {
			return $return;
		}
		$ability = wp_get_ability( 'wpcode/set-snippet-status' );
		if ( ! $ability || ! method_exists( $ability, 'execute' ) ) {
			$return['reason'] = 'the WPCode status ability is not available';
			return $return;
		}
		$prev_user = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$switched  = false;
		if ( 0 === $prev_user && function_exists( 'wp_set_current_user' ) && class_exists( 'BT_MCP_Capabilities' ) ) {
			$admin_id = (int) BT_MCP_Capabilities::admin_user_id();
			if ( $admin_id > 0 ) {
				wp_set_current_user( $admin_id );
				$switched = true;
			}
		}
		try {
			$result = $ability->execute( array( 'id' => $id, 'active' => (bool) $on ) );
		} finally {
			if ( $switched ) {
				wp_set_current_user( $prev_user );
			}
		}
		if ( is_wp_error( $result ) ) {
			$return['reason'] = $result->get_error_message();
			return $return;
		}
		if ( is_array( $result ) && array_key_exists( 'active', $result ) && (bool) $result['active'] !== (bool) $on ) {
			$return['reason'] = 'the WPCode snippet still reads ' . ( $on ? 'inactive' : 'active' );
			return $return;
		}
		$return['ok'] = true;
		$return['done'][] = 'switched ' . ( $on ? 'on' : 'off' ) . ' WPCode snippet ' . $id . ' through WPCode';
		return $return;
	}

	/**
	 * The refusal returned when a change broke or hung the site and was undone.
	 *
	 * @param array $ctx        Change context.
	 * @param array $failed     Failed or timed-out pages and reasons.
	 * @param array $undo       Undo result.
	 * @param bool  $still      Whether the site still fails.
	 * @param array $after      After snapshot.
	 * @param bool  $unverified Whether the recheck could not verify the server.
	 * @param bool  $timed_out  Whether the rollback was triggered by repeated timeouts.
	 * @return WP_Error
	 */
	private static function reverted_error( $ctx, $failed, $undo, $still, $after, $unverified = false, $timed_out = false ) {
		$tool = isset( $ctx['marker']['tool'] ) ? (string) $ctx['marker']['tool'] : 'The change';
		$what = isset( $ctx['target'] ) && '' !== (string) $ctx['target'] ? ' on ' . $ctx['target'] : '';
		$done = isset( $undo['done'] ) && is_array( $undo['done'] ) ? $undo['done'] : array();
		if ( $timed_out ) {
			if ( ! $undo['ok'] ) {
				$message = $tool . $what . ' could not be verified because pages stopped answering and could not be undone: ' . ( isset( $undo['reason'] ) ? $undo['reason'] : 'unknown error' ) . '. Check the site in a browser.';
			} elseif ( ! $done ) {
				$reason = isset( $undo['reason'] ) && '' !== $undo['reason'] ? $undo['reason'] : 'nothing was undone';
				$message = $tool . $what . ' could not be verified because pages stopped answering, and ' . $reason . '. Check the site in a browser.';
			} elseif ( $still ) {
				$message = $tool . $what . ' was undone (' . implode( '; ', $done ) . ') after pages stopped answering, and the site still fails. Fix the site by hand; do not try the same change again.';
			} elseif ( $unverified ) {
				$message = $tool . $what . ' was undone (' . implode( '; ', $done ) . ') because the server could not be checked after the change (pages kept timing out). The server still could not be checked afterwards, so the change was left undone as a precaution; check the site in a browser.';
			} else {
				$message = $tool . $what . ' hung the site (pages stopped answering), so it was undone (' . implode( '; ', $done ) . '). The site loads again. Do not try the same change again.';
			}
		} elseif ( ! $undo['ok'] ) {
			$message = $tool . $what . ' broke the site and could not be undone: ' . ( isset( $undo['reason'] ) ? $undo['reason'] : 'unknown error' ) . '. Fix the site by hand; do not try the same change again.';
		} elseif ( ! $done ) {
			$reason = isset( $undo['reason'] ) && '' !== $undo['reason'] ? $undo['reason'] : 'nothing was undone';
			$message = $tool . $what . ' broke the site, but ' . $reason . '. Fix the site by hand; do not try the same change again.';
		} elseif ( $still ) {
			$message = $tool . $what . ' broke the site. It was undone (' . implode( '; ', $done ) . '), and the site still fails. Fix the site by hand; do not try the same change again.';
		} elseif ( $unverified ) {
			$message = $tool . $what . ' broke the site, so it was undone (' . implode( '; ', $done ) . '). The site was busy or slow, so it could not be checked again; check it in a browser.';
		} else {
			$message = $tool . $what . ' broke the site, so it was undone (' . implode( '; ', $done ) . '). The site loads again. Do not try the same change again.';
		}
		return new WP_Error(
			'bt_mcp_change_reverted',
			$message,
			array(
				'status'             => 409,
				'reverted'           => (bool) $undo['ok'] && ! empty( $done ),
				'done'               => $done,
				'failed'             => $failed,
				'still_broken'       => (bool) $still,
				'recheck_unverified' => (bool) $unverified,
				'timed_out'          => (bool) $timed_out,
				'checks'             => isset( $after['pages'] ) ? $after['pages'] : array(),
			)
		);
	}

	/**
	 * Undo a snippet's active state through Code Snippets.
	 *
	 * @param array $undo Undo recipe with the snippet id.
	 * @param bool  $on   True to switch it on, false to switch it off.
	 * @return array Result.
	 */
	private static function undo_snippet( $undo, $on ) {
		$id     = isset( $undo['id'] ) ? (int) $undo['id'] : 0;
		$result = array( 'ok' => false, 'done' => array(), 'reason' => 'the snippet id is missing', 'reactivate' => '' );
		if ( $id <= 0 ) {
			return $result;
		}
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php' ) ) {
			require_once BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php';
		}
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) ) {
			$result['reason'] = 'the Code Snippets tools are not available';
			return $result;
		}
		$out = $on ? BT_MCP_Snippets_Adapter::activate( $id ) : BT_MCP_Snippets_Adapter::deactivate( $id );
		if ( true !== $out ) {
			$result['reason'] = is_string( $out ) ? $out : 'Code Snippets did not change the snippet';
			return $result;
		}
		$fresh = BT_MCP_Snippets_Adapter::fresh( $id );
		$ok    = $fresh && ( ! empty( $fresh->active ) === (bool) $on );
		$result['ok'] = (bool) $ok;
		if ( $ok ) {
			$result['done'][] = ( $on ? 'switched on' : 'switched off' ) . ' snippet ' . $id;
		} else {
			$result['reason'] = 'the snippet did not read back in the new state';
		}
		return $result;
	}

	/**
	 * Switch a snippet off through Code Snippets after an interrupted change.
	 *
	 * @param int $id Snippet id.
	 * @return true|WP_Error
	 */
	private static function deactivate_snippet( $id ) {
		if ( ! class_exists( 'BT_MCP_Snippets_Adapter' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php' ) ) {
			require_once BT_MCP_DIR . 'includes/modules/class-bt-mcp-handlers-snippets.php';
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
