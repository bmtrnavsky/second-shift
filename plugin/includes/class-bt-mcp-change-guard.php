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
	 * Put the old files back after a failed check, then try one repair.
	 *
	 * @param array $ctx Update context.
	 * @param array $cmp Comparison result.
	 * @return WP_Error
	 */
	private static function roll_back_update( $ctx, $cmp ) {
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
		}
		$restored = self::restore_recorded( $ctx['marker'] );
		$still    = false;
		$off      = false;
		if ( ! is_wp_error( $restored ) ) {
			$recheck = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
			$rc      = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
			$still   = 'failed' === $rc['state'];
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
				$recheck = BT_MCP_Site_Check::after( $ctx['before'], $ctx['targets'] );
				$rc      = BT_MCP_Site_Check::compare( $ctx['before'], $recheck );
				$still   = 'failed' === $rc['state'];
			}
		} else {
			self::abandon_context();
			return self::rolled_back_error( $ctx, $cmp['failed'], $restored, $off, false );
		}
		$lock = self::ensure_context_lock( $ctx );
		if ( is_wp_error( $lock ) ) {
			self::abandon_context();
			return self::lost_lock_error();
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
		$active = is_array( $before ) ? array_values( $before ) : array_values( (array) get_option( 'active_plugins', array() ) );
		if ( ! is_array( $before ) ) {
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
	 * Only a request that still holds the lock may change files or options.
	 */
	public static function shutdown_recovery() {
		$marker = get_option( self::MARKER, false );
		if ( ! is_array( $marker ) || empty( $marker['id'] ) || $marker['id'] !== self::$current_id ) {
			return;
		}
		if ( ! BT_MCP_Change_Lock::held() ) {
			self::abandon_context();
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
	 * before other plugins load. Restores files, the active plugin list and
	 * the active theme, and keeps snippets off for this visit when needed.
	 *
	 * @return bool Whether a recovery ran.
	 */
	public static function early_recovery() {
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
		if ( empty( $marker['first_done'] ) ) {
			$restored = self::restore_recorded( $marker );
			if ( is_wp_error( $restored ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			if ( ! self::restore_state( $marker ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
		}
		if ( ! empty( $marker['needs_second'] ) ) {
			$marker['first_done'] = true;
			if ( false === update_option( self::MARKER, $marker, false ) ) {
				BT_MCP_Change_Lock::release();
				return false;
			}
			add_filter( 'pre_update_option_active_plugins', array( __CLASS__, 'force_plugin_first' ) );
			self::move_plugin_first();
			return true;
		}
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		self::stop_open_change( $before );
		delete_option( self::MARKER );
		BT_MCP_Change_Lock::release();
		return true;
	}

	/**
	 * Second part of crash recovery: runs once WordPress and other plugins
	 * have loaded, for changes that need them to undo.
	 */
	public static function after_load_recovery() {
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
		$before = isset( $marker['before_active_plugins'] ) && is_array( $marker['before_active_plugins'] ) ? $marker['before_active_plugins'] : null;
		self::stop_open_change( $before );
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
