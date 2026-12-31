<?php
/**
 * Snapshot tools, read side: the provider interface, the UpdraftPlus adapter,
 * the core fallback, the shared gate, the BT-MCP ledger, wp_list_snapshots,
 * wp_get_snapshot and the before-update gate.
 *
 * UpdraftPlus is never required. bt_mcp_snapshot_provider() returns the
 * UpdraftPlus adapter when that plugin is loaded and the core fallback when it
 * is not. Only BT_MCP_Snapshot_Provider_UpdraftPlus names UpdraftPlus; every
 * handler talks to the interface.
 *
 * Results never carry an archive file name or the backup directory path.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-system-base.php';

if ( ! defined( 'BT_MCP_SNAPSHOT_LEDGER_OPTION' ) ) {
	define( 'BT_MCP_SNAPSHOT_LEDGER_OPTION', 'bt_mcp_snapshot_ledger' );
}
if ( ! defined( 'BT_MCP_SNAPSHOT_LEDGER_MAX' ) ) {
	define( 'BT_MCP_SNAPSHOT_LEDGER_MAX', 50 );
}
if ( ! defined( 'BT_MCP_SNAPSHOT_GATE_OPTION' ) ) {
	define( 'BT_MCP_SNAPSHOT_GATE_OPTION', 'bt_mcp_snapshot_before_update' );
}
if ( ! defined( 'BT_MCP_SNAPSHOT_RESTORE_HOOK' ) ) {
	define( 'BT_MCP_SNAPSHOT_RESTORE_HOOK', 'bt_mcp_snapshot_run_restore' );
}
if ( ! defined( 'BT_MCP_SNAPSHOT_KICK_GRACE' ) ) {
	// Seconds a backup or restore cron event may sit past its due time before
	// a wp_get_snapshot / wp_list_snapshots poll kicks WP-Cron again.
	define( 'BT_MCP_SNAPSHOT_KICK_GRACE', 15 );
}
if ( ! defined( 'BT_MCP_SNAPSHOT_JOB_TTL' ) ) {
	// A pre-restore snapshot older than this no longer counts as the safety
	// copy for a restore; the next apply starts a fresh one.
	define( 'BT_MCP_SNAPSHOT_JOB_TTL', 3600 );
}

/**
 * The six entity names a snapshot can hold, in canonical order.
 *
 * @return string[]
 */
function bt_mcp_snapshot_entities() {
	return array( 'db', 'plugins', 'themes', 'uploads', 'others', 'mu-plugins' );
}

/**
 * A snapshot provider. Implementations: the UpdraftPlus adapter and the core
 * fallback; a filter can supply another one.
 */
interface BT_MCP_Snapshot_Provider {

	/**
	 * Short provider id, e.g. 'updraftplus' or 'core'.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * What this provider can do.
	 *
	 * @return array full_snapshots, restore, update_rollback (bools) and note.
	 */
	public function features();

	/**
	 * Finished snapshot sets, newest first, keyed by nonce. Each row: timestamp,
	 * entities (entity => bool), label, service (string[]), always_keep,
	 * created_by_version and files (entity => absolute paths, internal only).
	 *
	 * @return array
	 */
	public function sets();

	/**
	 * Job status for a nonce that is not finished yet.
	 *
	 * @param string $nonce Snapshot nonce.
	 * @return array|null jobstatus and updated_at, or null when there is no job.
	 */
	public function job_status( $nonce );

	/**
	 * Why a backup or restore cannot start now.
	 *
	 * @return string '' when idle, else bt_mcp_backup_running or bt_mcp_restore_running.
	 */
	public function busy();

	/**
	 * The provider's own recurring schedule, or null when it has none.
	 *
	 * @return array|null
	 */
	public function schedule_info();

	/**
	 * Describe how a backup of these entities would start, without starting it.
	 *
	 * @param string[] $entities Entities.
	 * @return array hook.
	 */
	public function plan_backup( $entities );

	/**
	 * Cron hooks that carry this provider's backup work (the start event and
	 * any resumption events). A poll kicks WP-Cron when one is overdue.
	 *
	 * @return string[]
	 */
	public function cron_hooks();

	/**
	 * Schedule a backup in its own cron request. Never runs it inline.
	 *
	 * @param string[] $entities Entities.
	 * @param string   $label    Label.
	 * @return array|WP_Error nonce and hook.
	 */
	public function start_backup( $entities, $label );

	/**
	 * Restore a finished set, headless. Called from cron only.
	 *
	 * @param string   $nonce       Snapshot nonce.
	 * @param string[] $entities    Entities to restore.
	 * @param string[] $skip_tables Database tables to leave untouched.
	 * @return true|WP_Error
	 */
	public function restore( $nonce, $entities, $skip_tables );

	/**
	 * Pin or unpin a set against the provider's retention pruning. Taking the
	 * pre-restore snapshot is a new backup, and a retain-N rule would prune
	 * the very set about to be restored.
	 *
	 * @param string $nonce Snapshot nonce.
	 * @param bool   $on    Pin (true) or unpin (false).
	 * @return bool|WP_Error The previous pin state.
	 */
	public function protect( $nonce, $on );

	/**
	 * Clear the provider's restore-in-progress marker after a restore request
	 * died inside the restorer, so busy() does not refuse every later job.
	 */
	public function clear_restore();
}

/**
 * UpdraftPlus adapter (UpdraftPlus 1.26.x free).
 *
 * Reads the backup history and job data the way UpdraftPlus writes them (job
 * data is a site option, so get_site_option, not get_option). Starts backups
 * by scheduling the same backupnow hook and options request_backupnow()
 * builds, in a cron request. Restores headless by driving Updraft_Restorer
 * the way the admin restore_backup() does, minus the browser.
 */
class BT_MCP_Snapshot_Provider_UpdraftPlus implements BT_MCP_Snapshot_Provider {

	/**
	 * The $updraftplus global.
	 *
	 * @var object
	 */
	private $up;

	/**
	 * Constructor.
	 *
	 * @param object $updraftplus The UpdraftPlus instance.
	 */
	public function __construct( $updraftplus ) {
		$this->up = $updraftplus;
	}

	public function id() {
		return 'updraftplus';
	}

	public function features() {
		return array(
			'full_snapshots'  => true,
			'restore'         => method_exists( $this->up, 'initiate_restore_job' ),
			'update_rollback' => true,
			'note'            => '',
		);
	}

	/**
	 * Read an UpdraftPlus setting through its own options class when present.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private function option( $name, $default = null ) {
		if ( class_exists( 'UpdraftPlus_Options' ) && method_exists( 'UpdraftPlus_Options', 'get_updraft_option' ) ) {
			return UpdraftPlus_Options::get_updraft_option( $name, $default );
		}
		return get_option( $name, $default );
	}

	/**
	 * Raw backup history, timestamp => set.
	 *
	 * @return array
	 */
	private function history() {
		if ( class_exists( 'UpdraftPlus_Backup_History' ) && method_exists( 'UpdraftPlus_Backup_History', 'get_history' ) ) {
			$history = UpdraftPlus_Backup_History::get_history();
		} else {
			$history = $this->option( 'updraft_backup_history', array() );
		}
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Backup directory, no trailing slash. Internal only.
	 *
	 * @return string
	 */
	private function dir() {
		$dir = method_exists( $this->up, 'backups_dir_location' ) ? (string) $this->up->backups_dir_location() : '';
		return rtrim( $dir, '/\\' );
	}

	/**
	 * Timestamp key of the set with this nonce.
	 *
	 * @param string $nonce Nonce.
	 * @return int 0 when absent.
	 */
	private function timestamp_of( $nonce ) {
		foreach ( $this->history() as $ts => $set ) {
			if ( is_array( $set ) && isset( $set['nonce'] ) && is_string( $set['nonce'] ) && strtolower( $set['nonce'] ) === $nonce ) {
				return (int) $ts;
			}
		}
		return 0;
	}

	public function sets() {
		$dir = $this->dir();
		$out = array();
		foreach ( $this->history() as $ts => $set ) {
			if ( ! is_array( $set ) || empty( $set['nonce'] ) || ! is_string( $set['nonce'] ) ) {
				continue;
			}
			$nonce = strtolower( $set['nonce'] );
			if ( ! preg_match( '/^[0-9a-f]{6,32}$/', $nonce ) ) {
				continue;
			}
			$entities = array();
			$files    = array();
			foreach ( bt_mcp_snapshot_entities() as $entity ) {
				$list = isset( $set[ $entity ] ) ? ( is_array( $set[ $entity ] ) ? $set[ $entity ] : array( $set[ $entity ] ) ) : array();
				$paths = array();
				foreach ( $list as $file ) {
					if ( is_string( $file ) && '' !== $file ) {
						$paths[] = $dir . '/' . basename( $file );
					}
				}
				$entities[ $entity ] = ! empty( $paths );
				$files[ $entity ]    = $paths;
			}
			$service = array();
			foreach ( isset( $set['service'] ) ? (array) $set['service'] : array() as $one ) {
				if ( is_string( $one ) && '' !== $one ) {
					$service[] = $one;
				}
			}
			$out[ $nonce ] = array(
				'timestamp'          => (int) $ts,
				'entities'           => $entities,
				'label'              => isset( $set['label'] ) && is_scalar( $set['label'] ) ? (string) $set['label'] : '',
				'service'            => $service,
				'always_keep'        => ! empty( $set['always_keep'] ),
				'created_by_version' => isset( $set['created_by_version'] ) && is_scalar( $set['created_by_version'] ) ? (string) $set['created_by_version'] : '',
				'files'              => $files,
			);
		}
		uasort(
			$out,
			static function ( $a, $b ) {
				return $b['timestamp'] <=> $a['timestamp'];
			}
		);
		return $out;
	}

	public function job_status( $nonce ) {
		$job = get_site_option( 'updraft_jobdata_' . $nonce, array() );
		if ( ! is_array( $job ) || ! $job ) {
			return null;
		}
		$updated = null;
		if ( ! empty( $job['run_times'] ) && is_array( $job['run_times'] ) ) {
			$last    = end( $job['run_times'] );
			$updated = is_numeric( $last ) ? (int) $last : strtotime( (string) $last );
		}
		return array(
			'jobstatus'  => isset( $job['jobstatus'] ) && is_scalar( $job['jobstatus'] ) ? (string) $job['jobstatus'] : 'begun',
			'updated_at' => $updated ? bt_mcp_system_iso_utc( $updated ) : null,
		);
	}

	public function busy() {
		if ( get_site_option( 'updraft_restore_in_progress' ) ) {
			return 'bt_mcp_restore_running';
		}
		if ( method_exists( $this->up, 'is_backup_running' ) && $this->up->is_backup_running() ) {
			return 'bt_mcp_backup_running';
		}
		$hooks = array( 'updraft_backupnow_backup_all', 'updraft_backupnow_backup', 'updraft_backupnow_backup_database', 'updraft_backup_resume' );
		foreach ( bt_mcp_system_cron_events() as $event ) {
			if ( in_array( $event['hook'], $hooks, true ) ) {
				return 'bt_mcp_backup_running';
			}
		}
		return '';
	}

	public function schedule_info() {
		$next = static function ( $hook ) {
			return function_exists( 'wp_next_scheduled' ) ? bt_mcp_system_iso_utc( wp_next_scheduled( $hook ) ) : null;
		};
		return array(
			'files'    => array(
				'interval'        => (string) $this->option( 'updraft_interval', 'manual' ),
				'next_run_at'     => $next( 'updraft_backup' ),
				'retention_count' => (int) $this->option( 'updraft_retain', 2 ),
			),
			'database' => array(
				'interval'        => (string) $this->option( 'updraft_interval_database', 'manual' ),
				'next_run_at'     => $next( 'updraft_backup_database' ),
				'retention_count' => (int) $this->option( 'updraft_retain_db', 2 ),
			),
		);
	}

	/**
	 * The backupnow hook for a set of entities.
	 *
	 * @param string[] $entities Entities.
	 * @return string
	 */
	private function hook( $entities ) {
		$db    = in_array( 'db', $entities, true );
		$files = array_diff( $entities, array( 'db' ) );
		if ( $db && $files ) {
			return 'updraft_backupnow_backup_all';
		}
		return $files ? 'updraft_backupnow_backup' : 'updraft_backupnow_backup_database';
	}

	public function plan_backup( $entities ) {
		return array( 'hook' => $this->hook( $entities ) );
	}

	/**
	 * UpdraftPlus needs no browser to finish a job. The backupnow event boots
	 * the job in a cron request (boot_backup() writes updraft_jobdata_<nonce>
	 * and, under DOING_CRON, allows follow-ups); every later chunk runs from
	 * an updraft_backup_resume single event it schedules itself. What it does
	 * need is WP-Cron actually firing those events, so they are listed here.
	 */
	public function cron_hooks() {
		return array( 'updraft_backupnow_backup_all', 'updraft_backupnow_backup', 'updraft_backupnow_backup_database', 'updraft_backup_resume' );
	}

	public function start_backup( $entities, $label ) {
		if ( ! method_exists( $this->up, 'backup_time_nonce' ) ) {
			return new WP_Error( 'bt_mcp_snapshot_unsupported', 'This UpdraftPlus version has no backup_time_nonce(), so Second Shift MCP cannot start a backup it can track. Nothing was started.', array( 'status' => 500 ) );
		}
		$nonce = strtolower( (string) $this->up->backup_time_nonce() );
		if ( ! preg_match( '/^[0-9a-f]{6,32}$/', $nonce ) ) {
			return new WP_Error( 'bt_mcp_snapshot_unsupported', 'UpdraftPlus returned a backup id Second Shift MCP does not recognise. Nothing was started.', array( 'status' => 500 ) );
		}
		$hook  = $this->hook( $entities );
		$opts  = array(
			'use_nonce' => $nonce,
			'nocloud'   => false,
			'label'     => (string) $label,
		);
		$files = array_values( array_diff( $entities, array( 'db' ) ) );
		$all   = array_diff( bt_mcp_snapshot_entities(), array( 'db' ) );
		if ( $files && count( $files ) < count( $all ) ) {
			$opts['restrict_files_to_override'] = $files;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- UpdraftPlus's own filter, applied the way its Backup Now does.
		$opts = apply_filters( 'updraft_backupnow_options', $opts, array() );
		// The backup runs in its own cron request: calling the backupnow action
		// here would hold this MCP request open for the whole backup.
		$when      = time();
		$scheduled = wp_schedule_single_event( $when, $hook, array( $opts ) );
		if ( false === $scheduled || is_wp_error( $scheduled ) ) {
			return new WP_Error( 'bt_mcp_schedule_failed', 'WordPress refused to schedule the backup event. Nothing was started and no ledger row was written.', array( 'status' => 500 ) );
		}
		// Read the event back before kicking cron (a fast runner could consume
		// it): the job must be in the cron table, not only in memory.
		$next = wp_next_scheduled( $hook, array( $opts ) );
		if ( false === $next ) {
			wp_unschedule_event( $when, $hook, array( $opts ) );
			return new WP_Error( 'bt_mcp_schedule_failed', 'The backup event did not read back from the WordPress cron table. Nothing was started and no ledger row was written.', array( 'status' => 500 ) );
		}
		return array(
			'nonce' => $nonce,
			'hook'  => $hook,
			'kick'  => bt_mcp_snapshot_kick( true ),
		);
	}

	public function restore( $nonce, $entities, $skip_tables ) {
		if ( ! method_exists( $this->up, 'initiate_restore_job' ) || ! method_exists( $this->up, 'jobdata_set_multi' ) ) {
			return new WP_Error( 'bt_mcp_snapshot_unsupported', 'This UpdraftPlus version has no restore job API Second Shift MCP can drive.', array( 'status' => 500 ) );
		}
		$ts = $this->timestamp_of( $nonce );
		if ( $ts <= 0 && class_exists( 'UpdraftPlus_Backup_History' ) && method_exists( 'UpdraftPlus_Backup_History', 'rebuild' ) ) {
			// A database restore rewinds the history option to the restored
			// copy; a rescan of the local backup directory brings newer sets
			// (the pre-restore snapshot) back.
			UpdraftPlus_Backup_History::rebuild();
			$ts = $this->timestamp_of( $nonce );
		}
		if ( $ts <= 0 ) {
			return new WP_Error( 'bt_mcp_snapshot_not_found', 'Snapshot ' . $nonce . ' is no longer in the UpdraftPlus history.', array( 'status' => 404 ) );
		}
		if ( file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( function_exists( 'get_filesystem_method' ) && 'direct' !== get_filesystem_method() ) {
			return new WP_Error( 'bt_mcp_filesystem_unavailable', 'A headless restore needs direct filesystem access; this site would need FTP/SSH credentials.', array( 'status' => 409 ) );
		}
		if ( function_exists( 'WP_Filesystem' ) && ! WP_Filesystem() ) {
			return new WP_Error( 'bt_mcp_filesystem_unavailable', 'WP_Filesystem could not be set up for the restore.', array( 'status' => 409 ) );
		}

		$restore_options = array(
			'updraft_encryptionphrase'               => '',
			'updraft_restorer_wpcore_includewpconfig' => false,
			'updraft_incremental_restore_point'      => -1,
			'tables_to_skip'                         => array_values( (array) $skip_tables ),
		);
		$this->up->initiate_restore_job( false );
		$this->up->jobdata_set_multi(
			array(
				'job_type'                         => 'restore',
				'updraft_restore'                  => array_values( $entities ),
				'backup_timestamp'                 => $ts,
				'updraft_restorer_restore_options' => $restore_options,
			)
		);
		update_site_option( 'updraft_restore_in_progress', isset( $this->up->nonce ) ? $this->up->nonce : $nonce );
		if ( ! class_exists( 'Updraft_Restorer' ) || ! class_exists( 'Updraft_Restorer_Skin' ) ) {
			delete_site_option( 'updraft_restore_in_progress' );
			return new WP_Error( 'bt_mcp_snapshot_unsupported', 'The UpdraftPlus restorer classes did not load.', array( 'status' => 500 ) );
		}
		$backup_set = class_exists( 'UpdraftPlus_Backup_History' ) ? UpdraftPlus_Backup_History::get_history( $ts ) : array();
		if ( ! is_array( $backup_set ) || ! $backup_set ) {
			delete_site_option( 'updraft_restore_in_progress' );
			return new WP_Error( 'bt_mcp_snapshot_not_found', 'Snapshot ' . $nonce . ' could not be read back from the UpdraftPlus history.', array( 'status' => 404 ) );
		}
		$backup_set['timestamp'] = $ts;
		$to_restore              = array();
		foreach ( $entities as $entity ) {
			$to_restore[ $entity ] = $entity;
		}

		// The restorer skin echoes progress HTML meant for a browser.
		ob_start();
		try {
			// UpdraftPlus's database stage (search-replace, migrator) reads the
			// restorer from this global, as its admin restore sets it; left
			// unset, the db entity dies on a null use_wpdb() call.
			$restorer                        = new Updraft_Restorer( new Updraft_Restorer_Skin(), $backup_set, false, $restore_options );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- UpdraftPlus reads its restorer from this global name.
			$GLOBALS['updraftplus_restorer'] = $restorer;
			$result                          = $restorer->perform_restore( $to_restore, $restore_options );
			$restorer->post_restore_clean_up( $result, false );
		} catch ( Throwable $e ) {
			$result = new WP_Error( 'bt_mcp_restore_exception', 'The UpdraftPlus restorer threw ' . get_class( $e ) . '.', array( 'status' => 500 ) );
		} finally {
			ob_end_clean();
		}
		if ( class_exists( 'UpdraftPlus_Backup_History' ) && method_exists( 'UpdraftPlus_Backup_History', 'rebuild' ) ) {
			UpdraftPlus_Backup_History::rebuild();
		}
		if ( true === $result ) {
			return true;
		}
		// A failed restore must not leave the in-progress marker behind: it would
		// block the rollback restore that follows.
		delete_site_option( 'updraft_restore_in_progress' );
		if ( is_wp_error( $result ) && 'bt_mcp_restore_exception' === $result->get_error_code() ) {
			return $result;
		}
		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'bt_mcp_restore_failed', 'UpdraftPlus reported: ' . bt_mcp_system_plain_text( $result->get_error_message(), 200 ), array( 'status' => 500 ) );
		}
		return new WP_Error( 'bt_mcp_restore_incomplete', 'UpdraftPlus stopped before the restore completed.', array( 'status' => 500 ) );
	}

	public function clear_restore() {
		delete_site_option( 'updraft_restore_in_progress' );
	}

	/**
	 * UpdraftPlus's retention counts every set against updraft_retain(_db)
	 * and its updraftplus_prune_or_not filter cannot veto the count limit;
	 * only a set's own always_keep flag exempts it.
	 */
	public function protect( $nonce, $on ) {
		$ts      = $this->timestamp_of( $nonce );
		$history = $this->history();
		if ( $ts <= 0 || ! isset( $history[ $ts ] ) || ! is_array( $history[ $ts ] ) ) {
			return new WP_Error( 'bt_mcp_snapshot_not_found', 'Snapshot ' . $nonce . ' is no longer in the UpdraftPlus history.', array( 'status' => 404 ) );
		}
		$was = ! empty( $history[ $ts ]['always_keep'] );
		if ( $was === (bool) $on ) {
			return $was;
		}
		$history[ $ts ]['always_keep'] = (bool) $on;
		if ( class_exists( 'UpdraftPlus_Backup_History' ) && method_exists( 'UpdraftPlus_Backup_History', 'save_history' ) ) {
			UpdraftPlus_Backup_History::save_history( $history, false );
		} else {
			update_option( 'updraft_backup_history', $history, false );
		}
		$check = $this->history();
		if ( ! isset( $check[ $ts ] ) || (bool) $on !== ! empty( $check[ $ts ]['always_keep'] ) ) {
			return new WP_Error( 'bt_mcp_write_mismatch', 'The UpdraftPlus keep flag on ' . $nonce . ' did not read back as written.', array( 'status' => 500 ) );
		}
		return $was;
	}
}

/**
 * Core fallback: no snapshot provider plugin. WordPress core has no full-site
 * snapshot; it keeps its own temporary rollback copy of a plugin or theme
 * during an update (WordPress 6.3+). Reads return empty, writes report
 * unavailable with the reason.
 */
class BT_MCP_Snapshot_Provider_Core implements BT_MCP_Snapshot_Provider {

	public function id() {
		return 'core';
	}

	public function features() {
		return array(
			'full_snapshots'  => false,
			'restore'         => false,
			'update_rollback' => bt_mcp_snapshot_core_rollback(),
			'note'            => 'No snapshot provider plugin is active, so this site has no full-site snapshots. WordPress keeps its own rollback copy of a plugin or theme while updating it (WordPress 6.3+).',
		);
	}

	public function sets() {
		return array();
	}

	public function job_status( $nonce ) {
		return null;
	}

	public function busy() {
		return '';
	}

	public function schedule_info() {
		return null;
	}

	public function plan_backup( $entities ) {
		return array( 'hook' => '' );
	}

	public function cron_hooks() {
		return array();
	}

	public function start_backup( $entities, $label ) {
		return bt_mcp_snapshot_unavailable( 'Creating a snapshot' );
	}

	public function restore( $nonce, $entities, $skip_tables ) {
		return bt_mcp_snapshot_unavailable( 'Restoring a snapshot' );
	}

	public function clear_restore() {
	}

	public function protect( $nonce, $on ) {
		return false;
	}
}

/**
 * Whether core's update rollback copy is available (WordPress 6.3+).
 *
 * @return bool
 */
function bt_mcp_snapshot_core_rollback() {
	$version = isset( $GLOBALS['wp_version'] ) ? (string) $GLOBALS['wp_version'] : '';
	return '' !== $version && version_compare( $version, '6.3', '>=' );
}

/**
 * The refusal for a write the core fallback cannot do.
 *
 * @param string $what What was asked, e.g. 'Restoring a snapshot'.
 * @return WP_Error
 */
function bt_mcp_snapshot_unavailable( $what ) {
	return new WP_Error(
		'bt_mcp_snapshot_unavailable',
		$what . ' needs a full-site snapshot provider and none is active on this site (UpdraftPlus is supported). Nothing was changed.',
		array( 'status' => 409 )
	);
}

/**
 * The active provider: UpdraftPlus when loaded, else the core fallback. The
 * bt_mcp_snapshot_provider filter may supply another implementation.
 *
 * @return BT_MCP_Snapshot_Provider
 */
function bt_mcp_snapshot_provider() {
	$provider = null;
	if ( class_exists( 'UpdraftPlus' ) && isset( $GLOBALS['updraftplus'] ) && is_object( $GLOBALS['updraftplus'] ) ) {
		$provider = new BT_MCP_Snapshot_Provider_UpdraftPlus( $GLOBALS['updraftplus'] );
	}
	$provider = apply_filters( 'bt_mcp_snapshot_provider', $provider );
	if ( ! $provider instanceof BT_MCP_Snapshot_Provider ) {
		$provider = new BT_MCP_Snapshot_Provider_Core();
	}
	return $provider;
}

/**
 * Public summary of a provider.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @return array
 */
function bt_mcp_snapshot_provider_info( $provider ) {
	return array_merge( array( 'id' => $provider->id() ), $provider->features() );
}

/**
 * Common gate: check_call first (so a caller without the capability gets the
 * same error whether or not a provider exists), then super admin on multisite.
 *
 * @param string $tool Tool name.
 * @return BT_MCP_Snapshot_Provider|WP_Error
 */
function bt_mcp_snapshot_gate( $tool ) {
	$gate = BT_MCP_Capabilities::check_call( $tool );
	if ( is_wp_error( $gate ) ) {
		return $gate;
	}
	if ( is_multisite() && ! is_super_admin() ) {
		return new WP_Error( 'bt_mcp_forbidden', 'Snapshots cover the whole network, so only a super admin can use them.', array( 'status' => 403 ) );
	}
	return bt_mcp_snapshot_provider();
}

/**
 * Parse a nonce argument.
 *
 * @param array $args Arguments.
 * @return string|WP_Error
 */
function bt_mcp_snapshot_nonce_arg( $args ) {
	$raw = isset( $args['nonce'] ) && is_string( $args['nonce'] ) ? strtolower( trim( $args['nonce'] ) ) : '';
	if ( ! preg_match( '/^[0-9a-f]{6,32}$/', $raw ) ) {
		return new WP_Error( 'bt_mcp_bad_nonce', 'nonce is required: the 6-32 character hex id from wp_list_snapshots.', array( 'status' => 400 ) );
	}
	return $raw;
}

/**
 * Parse an entities argument. One unknown name refuses the whole list.
 *
 * @param mixed    $raw     Array of names or a comma string; null/'' for the default.
 * @param string[] $default Default entities.
 * @param string[] $allowed Allowed entities (defaults to all six).
 * @return string[]|WP_Error Canonical order, no duplicates.
 */
function bt_mcp_snapshot_entities_arg( $raw, $default, $allowed = null ) {
	$allowed = null === $allowed ? bt_mcp_snapshot_entities() : $allowed;
	if ( null === $raw || '' === $raw || array() === $raw ) {
		$names = $default;
	} elseif ( is_string( $raw ) ) {
		$names = explode( ',', $raw );
	} elseif ( is_array( $raw ) ) {
		$names = $raw;
	} else {
		return new WP_Error( 'bt_mcp_bad_entity', 'entities must be a list of names or a comma-separated string.', array( 'status' => 400 ) );
	}
	$picked = array();
	foreach ( $names as $name ) {
		if ( ! is_string( $name ) ) {
			return new WP_Error( 'bt_mcp_bad_entity', 'entities must contain names only.', array( 'status' => 400 ) );
		}
		$name = strtolower( trim( $name ) );
		if ( ! in_array( $name, $allowed, true ) ) {
			return new WP_Error(
				'bt_mcp_bad_entity',
				'Unknown or unavailable entity "' . bt_mcp_system_plain_text( $name, 40 ) . '". Allowed here: ' . implode( ', ', $allowed ) . '. Nothing was started.',
				array( 'status' => 400 )
			);
		}
		$picked[ $name ] = true;
	}
	$out = array();
	foreach ( bt_mcp_snapshot_entities() as $entity ) {
		if ( isset( $picked[ $entity ] ) ) {
			$out[] = $entity;
		}
	}
	if ( ! $out ) {
		return new WP_Error( 'bt_mcp_bad_entity', 'No entities selected.', array( 'status' => 400 ) );
	}
	return $out;
}

/**
 * Make WP-Cron run the events that are due now, from a separate request.
 *
 * spawn_cron() refuses for 60 seconds after any other spawn. On a normal
 * request that other spawn is usually this request's own (core spawns on
 * wp_loaded, before the tool runs), and that runner read its event list
 * before the backup event existed, so the backup would wait for the next
 * visitor after the lock expires: on a headless site, possibly never. When
 * $force is set and spawn_cron() refuses while events are due, this takes
 * the lock over the way core does after WP_CRON_LOCK_TIMEOUT: the new runner
 * picks up every due event and the older one stops at its next lock check.
 *
 * @param bool $force Hand the lock over when spawn_cron() refuses.
 * @return string spawned, handover, deferred, system_cron, idle or failed.
 */
function bt_mcp_snapshot_kick( $force ) {
	if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
		// A system cron calls wp-cron.php; the event is in the table and waits for it.
		return 'system_cron';
	}
	if ( ! function_exists( 'spawn_cron' ) ) {
		return 'failed';
	}
	if ( spawn_cron() ) {
		return 'spawned';
	}
	if ( ! $force || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
		return 'deferred';
	}
	if ( function_exists( 'wp_get_ready_cron_jobs' ) && ! wp_get_ready_cron_jobs() ) {
		return 'idle';
	}
	$lock = sprintf( '%.22F', microtime( true ) );
	set_transient( 'doing_cron', $lock );
	$request = apply_filters(
		'cron_request', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter; this mirrors spawn_cron().
		array(
			'url'  => add_query_arg( 'doing_wp_cron', $lock, site_url( 'wp-cron.php' ) ),
			'key'  => $lock,
			'args' => array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			),
		),
		$lock
	);
	$sent = wp_remote_post( $request['url'], $request['args'] );
	return is_wp_error( $sent ) ? 'failed' : 'handover';
}

/**
 * Cron events that carry snapshot work (the provider's hooks and the BT-MCP
 * restore runner) and are overdue by more than the grace period.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @return string[] Overdue hook names.
 */
function bt_mcp_snapshot_overdue( $provider ) {
	$hooks   = array_merge( (array) $provider->cron_hooks(), array( BT_MCP_SNAPSHOT_RESTORE_HOOK ) );
	$cutoff  = time() - BT_MCP_SNAPSHOT_KICK_GRACE;
	$overdue = array();
	foreach ( bt_mcp_system_cron_events() as $event ) {
		if ( in_array( $event['hook'], $hooks, true ) && (int) $event['timestamp'] <= $cutoff ) {
			$overdue[] = (string) $event['hook'];
		}
	}
	return array_values( array_unique( $overdue ) );
}

/**
 * The continuation loop. A backup or restore is a chain of cron events
 * (start, then the provider's own resumptions); nothing but WP-Cron moves it
 * on. Each wp_get_snapshot / wp_list_snapshots poll checks for an overdue
 * link in that chain and kicks WP-Cron, at most once per 20 seconds.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @return string|null Kick result, or null when nothing was overdue.
 */
function bt_mcp_snapshot_drive( $provider ) {
	if ( ! bt_mcp_snapshot_overdue( $provider ) ) {
		return null;
	}
	if ( get_transient( 'bt_mcp_snapshot_kicked' ) ) {
		return 'recent';
	}
	set_transient( 'bt_mcp_snapshot_kicked', 1, 20 );
	return bt_mcp_snapshot_kick( true );
}

/**
 * The BT-MCP ledger rows, newest first.
 *
 * @return array
 */
function bt_mcp_snapshot_ledger() {
	$rows = get_option( BT_MCP_SNAPSHOT_LEDGER_OPTION, array() );
	if ( ! is_array( $rows ) ) {
		return array();
	}
	return array_values( array_filter( $rows, 'is_array' ) );
}

/**
 * Write an option and verify it by reading it back.
 *
 * @param string $name  Option name.
 * @param mixed  $value Value.
 * @return array sha256 (of the read-back value) and verified.
 */
function bt_mcp_snapshot_write_option( $name, $value ) {
	$want = hash( 'sha256', (string) wp_json_encode( $value ) );
	update_option( $name, $value, false );
	$got = hash( 'sha256', (string) wp_json_encode( get_option( $name, null ) ) );
	return array(
		'sha256'   => $got,
		'verified' => hash_equals( $want, $got ),
	);
}

/**
 * Save the ledger (capped) with read-back verification.
 *
 * @param array $rows Rows, newest first.
 * @return array sha256 and verified.
 */
function bt_mcp_snapshot_ledger_save( $rows ) {
	return bt_mcp_snapshot_write_option( BT_MCP_SNAPSHOT_LEDGER_OPTION, array_slice( array_values( $rows ), 0, BT_MCP_SNAPSHOT_LEDGER_MAX ) );
}

/**
 * Index of the ledger row with this nonce.
 *
 * @param array  $ledger Ledger rows.
 * @param string $nonce  Nonce.
 * @return int -1 when absent.
 */
function bt_mcp_snapshot_ledger_index( $ledger, $nonce ) {
	foreach ( $ledger as $i => $row ) {
		if ( isset( $row['nonce'] ) && $row['nonce'] === $nonce ) {
			return (int) $i;
		}
	}
	return -1;
}

/**
 * When a scheduled backup event for this nonce will start.
 *
 * @param string $nonce Nonce.
 * @return string|null ISO time.
 */
function bt_mcp_snapshot_starts_at( $nonce ) {
	foreach ( bt_mcp_system_cron_events() as $event ) {
		$opts = isset( $event['args'][0] ) && is_array( $event['args'][0] ) ? $event['args'][0] : array();
		if ( isset( $opts['use_nonce'] ) && $opts['use_nonce'] === $nonce ) {
			return bt_mcp_system_iso_utc( $event['timestamp'] );
		}
	}
	return null;
}

/**
 * State of a nonce: finished, in_progress, failed, scheduled, gone or null.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @param array                    $sets     provider->sets().
 * @param array                    $ledger   Ledger rows.
 * @param string                   $nonce    Nonce.
 * @return string|null
 */
function bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce ) {
	// Live job data wins over the history: UpdraftPlus saves the set to its
	// history as each entity finishes (files before the database), so a set
	// can be listed while the job is still writing the rest of it.
	// A listed set whose BT-MCP request it already covers is finished even if
	// unfinished job data is present: a database restore brings back the
	// job data the dump captured mid-backup, and that copy never finishes.
	$job  = $provider->job_status( $nonce );
	$i    = bt_mcp_snapshot_ledger_index( $ledger, $nonce );
	$want = $i >= 0 && ! empty( $ledger[ $i ]['entities'] ) ? (array) $ledger[ $i ]['entities'] : null;
	if ( $job && 'finished' !== $job['jobstatus'] && ( ! isset( $sets[ $nonce ] ) || null === $want || ! bt_mcp_snapshot_covers( $sets[ $nonce ], $want ) ) ) {
		return 'in_progress';
	}
	if ( isset( $sets[ $nonce ] ) ) {
		return 'finished';
	}
	if ( $job ) {
		return 'failed';
	}
	if ( $i >= 0 ) {
		// No set, no job data, no queued start event, and long past its start:
		// the provider's retention deleted it, or the job never booted.
		$created = isset( $ledger[ $i ]['created'] ) ? (int) $ledger[ $i ]['created'] : time();
		if ( $created < time() - 600 && null === bt_mcp_snapshot_starts_at( $nonce ) ) {
			return 'gone';
		}
		return 'scheduled';
	}
	return null;
}

/**
 * Public list row for a finished set. No file names, no paths.
 *
 * @param string     $nonce Nonce.
 * @param array      $set   Set from provider->sets().
 * @param array|null $row   Ledger row, if BT-MCP started it.
 * @return array
 */
function bt_mcp_snapshot_public_row( $nonce, $set, $row ) {
	return array(
		'nonce'              => $nonce,
		'timestamp'          => (int) $set['timestamp'],
		'date_utc'           => bt_mcp_system_iso_utc( $set['timestamp'] ),
		'label'              => (string) $set['label'],
		'service'            => $set['service'],
		'entities'           => $set['entities'],
		'always_keep'        => (bool) $set['always_keep'],
		'created_by_version' => (string) $set['created_by_version'],
		'by_bt_mcp'          => null !== $row,
		'purpose'            => $row && isset( $row['purpose'] ) ? (string) $row['purpose'] : null,
		'for_update'         => $row && ! empty( $row['for_update'] ) ? $row['for_update'] : null,
	);
}

/**
 * Local archive check for a set, optionally limited to some entities.
 *
 * @param array         $set      Set from provider->sets().
 * @param string[]|null $entities Entities to check, null for all in the set.
 * @return array files, present, missing, bytes, missing_entities.
 */
function bt_mcp_snapshot_files_local( $set, $entities = null ) {
	$out = array(
		'files'            => 0,
		'present'          => 0,
		'missing'          => 0,
		'bytes'            => 0,
		'missing_entities' => array(),
	);
	foreach ( $set['files'] as $entity => $paths ) {
		if ( null !== $entities && ! in_array( $entity, $entities, true ) ) {
			continue;
		}
		$lost = false;
		foreach ( $paths as $path ) {
			++$out['files'];
			if ( file_exists( $path ) ) {
				++$out['present'];
				$out['bytes'] += (int) filesize( $path );
			} else {
				++$out['missing'];
				$lost = true;
			}
		}
		if ( $lost ) {
			$out['missing_entities'][] = $entity;
		}
	}
	return $out;
}

/**
 * Whether a finished set holds every requested entity.
 *
 * @param array    $set      Set.
 * @param string[] $entities Entities.
 * @return bool
 */
function bt_mcp_snapshot_covers( $set, $entities ) {
	foreach ( $entities as $entity ) {
		if ( empty( $set['entities'][ $entity ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Public view of a restore record kept on a pre-restore ledger row.
 *
 * @param array $row Ledger row with a restore record.
 * @return array
 */
function bt_mcp_snapshot_restore_public( $row ) {
	$job = $row['restore'];
	return array(
		'state'             => (string) $job['state'],
		'nonce'             => (string) $job['source_nonce'],
		'entities'          => $job['entities'],
		'pre_restore_nonce' => (string) $row['nonce'],
		'created_at'        => bt_mcp_system_iso_utc( $job['created'] ),
		'updated_at'        => bt_mcp_system_iso_utc( $job['updated'] ),
		'detail'            => isset( $job['detail'] ) ? (string) $job['detail'] : '',
	);
}

/**
 * Newest restore record for a source nonce.
 *
 * @param array  $ledger Ledger rows.
 * @param string $nonce  Source nonce.
 * @return int Ledger index, -1 when none.
 */
function bt_mcp_snapshot_restore_index( $ledger, $nonce ) {
	foreach ( $ledger as $i => $row ) {
		if ( ! empty( $row['restore'] ) && is_array( $row['restore'] ) && isset( $row['restore']['source_nonce'] ) && $row['restore']['source_nonce'] === $nonce ) {
			return (int) $i;
		}
	}
	return -1;
}

/**
 * Busy check: a BT-MCP restore that is scheduled or running, then the
 * provider's own view.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @return string '' or an error code.
 */
function bt_mcp_snapshot_busy( $provider ) {
	foreach ( bt_mcp_snapshot_ledger() as $row ) {
		if ( ! empty( $row['restore']['state'] ) && in_array( $row['restore']['state'], array( 'scheduled', 'running' ), true ) ) {
			return 'bt_mcp_restore_running';
		}
	}
	return $provider->busy();
}

/**
 * The refusal for a busy site.
 *
 * @param string $code bt_mcp_backup_running or bt_mcp_restore_running.
 * @return WP_Error
 */
function bt_mcp_snapshot_busy_error( $code ) {
	if ( 'bt_mcp_restore_running' === $code ) {
		return new WP_Error( $code, 'A restore is in progress on this site. Wait for it to finish (wp_get_snapshot shows its state). Nothing was started.', array( 'status' => 409 ) );
	}
	return new WP_Error( $code, 'A backup is running or about to start. Check wp_list_snapshots (running) and retry when it is done. Nothing was started.', array( 'status' => 409 ) );
}

/**
 * wp_list_snapshots.
 *
 * @param array $args limit, offset, include_schedule.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_list_snapshots( $args ) {
	$provider = bt_mcp_snapshot_gate( 'wp_list_snapshots' );
	if ( is_wp_error( $provider ) ) {
		return $provider;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'limit', 'offset', 'include_schedule' ), 'wp_list_snapshots' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$limit    = bt_mcp_system_bounded_int( $args, 'limit', 20, 1, 100 );
	$offset   = bt_mcp_system_bounded_int( $args, 'offset', 0, 0, 100000 );
	$schedule = bt_mcp_system_flag( $args, 'include_schedule', true );

	$kick   = bt_mcp_snapshot_drive( $provider );
	$sets   = $provider->sets();
	$ledger = bt_mcp_snapshot_ledger();
	$rows   = array();
	foreach ( $sets as $nonce => $set ) {
		if ( 'in_progress' === bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce ) ) {
			continue; // Partly written; it is listed under running instead.
		}
		$i      = bt_mcp_snapshot_ledger_index( $ledger, $nonce );
		$rows[] = bt_mcp_snapshot_public_row( $nonce, $set, $i >= 0 ? $ledger[ $i ] : null );
	}
	$running = array();
	foreach ( $ledger as $row ) {
		$nonce = isset( $row['nonce'] ) ? (string) $row['nonce'] : '';
		if ( '' === $nonce ) {
			continue;
		}
		$state = bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce );
		if ( 'in_progress' === $state ) {
			$job       = $provider->job_status( $nonce );
			$running[] = array(
				'nonce'     => $nonce,
				'jobstatus' => $job['jobstatus'],
			);
		} elseif ( 'scheduled' === $state && (int) $row['created'] > time() - DAY_IN_SECONDS ) {
			$running[] = array(
				'nonce'     => $nonce,
				'jobstatus' => 'scheduled',
				'starts_at' => bt_mcp_snapshot_starts_at( $nonce ),
			);
		}
	}
	$page = array_slice( $rows, $offset, $limit );
	$out  = array(
		'provider' => bt_mcp_snapshot_provider_info( $provider ),
		'backups'  => $page,
		'count'    => count( $page ),
		'total'    => count( $rows ),
		'offset'   => $offset,
		'limit'    => $limit,
		'running'  => $running,
	);
	if ( $schedule ) {
		$out['schedule'] = $provider->schedule_info();
	}
	if ( null !== $kick ) {
		$out['cron_kick'] = $kick;
	}
	return $out;
}

/**
 * wp_get_snapshot.
 *
 * @param array $args nonce.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_get_snapshot( $args ) {
	$provider = bt_mcp_snapshot_gate( 'wp_get_snapshot' );
	if ( is_wp_error( $provider ) ) {
		return $provider;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'nonce' ), 'wp_get_snapshot' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$nonce = bt_mcp_snapshot_nonce_arg( $args );
	if ( is_wp_error( $nonce ) ) {
		return $nonce;
	}
	$kick   = bt_mcp_snapshot_drive( $provider );
	$sets   = $provider->sets();
	$ledger = bt_mcp_snapshot_ledger();
	$state  = bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce );
	if ( null === $state ) {
		$why = 'core' === $provider->id() ? ' No snapshot provider is active on this site.' : '';
		return new WP_Error( 'bt_mcp_snapshot_not_found', 'No snapshot has nonce ' . $nonce . '.' . $why, array( 'status' => 404 ) );
	}
	$i   = bt_mcp_snapshot_ledger_index( $ledger, $nonce );
	$row = $i >= 0 ? $ledger[ $i ] : null;
	$out = array(
		'nonce'    => $nonce,
		'state'    => $state,
		'provider' => $provider->id(),
	);
	if ( 'scheduled' === $state ) {
		$out['starts_at'] = bt_mcp_snapshot_starts_at( $nonce );
	} elseif ( 'in_progress' === $state || 'failed' === $state ) {
		$job               = $provider->job_status( $nonce );
		$out['jobstatus']  = $job['jobstatus'];
		$out['updated_at'] = $job['updated_at'];
	} elseif ( 'gone' === $state ) {
		$out['detail'] = 'Second Shift MCP started this backup, but it is no longer in the provider history and no job or start event exists: the provider\'s retention deleted it, or it never ran.';
	} else {
		$set                = $sets[ $nonce ];
		$out                = array_merge( $out, bt_mcp_snapshot_public_row( $nonce, $set, $row ) );
		$out['state']       = 'finished';
		$out['files_local'] = bt_mcp_snapshot_files_local( $set );
		if ( $row ) {
			$requested                 = isset( $row['entities'] ) ? (array) $row['entities'] : array();
			$out['requested_entities'] = $requested;
			$out['complete']           = bt_mcp_snapshot_covers( $set, $requested );
		}
	}
	if ( $row && isset( $row['purpose'] ) && 'pre_restore' === $row['purpose'] && ! empty( $row['restore'] ) ) {
		$out['restore_for'] = bt_mcp_snapshot_restore_public( $row );
	}
	$r = bt_mcp_snapshot_restore_index( $ledger, $nonce );
	if ( $r >= 0 ) {
		$out['restore'] = bt_mcp_snapshot_restore_public( $ledger[ $r ] );
	}
	if ( null !== $kick ) {
		$out['cron_kick'] = $kick;
	}
	return $out;
}

/**
 * Before-update gate, called by wp_update_plugin and wp_update_theme after
 * their own preflight and before the upgrader runs.
 *
 * Off when the effective window is 0 (stored window 0 outside Smart; Smart
 * uses 1440 minutes when the stored window is 0): returns true.
 * On, with a full-snapshot provider: passes only when a BT-MCP snapshot inside
 * the window is finished, complete, and covers all six entities or carries the
 * same for_update tag. With the core fallback it passes: core keeps its own
 * rollback copy during the update. The filter runs last so a later rollback
 * policy can replace this one. The gate can only refuse; it never starts or
 * changes anything.
 *
 * @param string $kind   plugin, theme or core.
 * @param string $target Plugin file or theme stylesheet.
 * @return true|WP_Error
 */
function bt_mcp_snapshot_before_update_gate( $kind, $target ) {
	// A call the owner approved by hand is not held for a backup in YOLO.
	if ( 'yolo' === BT_MCP_Capabilities::mode() && class_exists( 'BT_MCP_Registry' ) && BT_MCP_Registry::in_approved_call() ) {
		return apply_filters( 'bt_mcp_snapshot_before_update_gate', true, $kind, $target );
	}
	// YOLO: the nightly backup rule also passes this gate, and an owner who
	// confirmed their own host backup skips the gate entirely.
	if ( 'yolo' === BT_MCP_Capabilities::mode() && class_exists( 'BT_MCP_Yolo_Night' ) ) {
		$ack = BT_MCP_Yolo_Night::backup_ack();
		if ( 'owner_confirmed' === $ack ) {
			return apply_filters( 'bt_mcp_snapshot_before_update_gate', true, $kind, $target );
		}
		if ( 'provider' === $ack ) {
			$provider = bt_mcp_snapshot_provider();
			if ( BT_MCP_Yolo_Night::provider_active( $provider ) && '' !== BT_MCP_Yolo_Night::fresh_backup( $provider, array( 'db', 'plugins', 'themes' ) ) ) {
				return apply_filters( 'bt_mcp_snapshot_before_update_gate', true, $kind, $target );
			}
		}
	}
	// Smart reads an effective 1440-minute window when the stored one is 0.
	$window = BT_MCP_Capabilities::effective_snapshot_window();
	$result = true;
	if ( $window > 0 ) {
		$provider = bt_mcp_snapshot_provider();
		$features = $provider->features();
		if ( ! empty( $features['full_snapshots'] ) ) {
			$result = bt_mcp_snapshot_gate_check( $provider, (string) $kind, (string) $target, $window );
		}
	}
	return apply_filters( 'bt_mcp_snapshot_before_update_gate', $result, $kind, $target );
}

/**
 * The gate's policy when a full-snapshot provider is active.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @param string                   $kind     Kind.
 * @param string                   $target   Target.
 * @param int                      $window   Window in minutes.
 * @return true|WP_Error
 */
function bt_mcp_snapshot_gate_check( $provider, $kind, $target, $window ) {
	$sets   = $provider->sets();
	$cutoff = time() - ( $window * 60 );
	$all    = bt_mcp_snapshot_entities();
	foreach ( bt_mcp_snapshot_ledger() as $row ) {
		$nonce = isset( $row['nonce'] ) ? (string) $row['nonce'] : '';
		if ( '' === $nonce || ! isset( $sets[ $nonce ] ) || (int) $row['created'] < $cutoff ) {
			continue;
		}
		$requested = isset( $row['entities'] ) ? (array) $row['entities'] : array();
		if ( ! bt_mcp_snapshot_covers( $sets[ $nonce ], $requested ) ) {
			continue;
		}
		$tag = isset( $row['for_update'] ) && is_array( $row['for_update'] ) ? $row['for_update'] : array();
		if ( ! array_diff( $all, $requested ) ) {
			return true;
		}
		if ( isset( $tag['kind'], $tag['target'] ) && $tag['kind'] === $kind && $tag['target'] === $target ) {
			return true;
		}
	}
	$call = wp_json_encode(
		array(
			'for_update' => array(
				'kind'   => $kind,
				'target' => $target,
			),
			'dry_run'    => false,
		)
	);
	return new WP_Error(
		'bt_mcp_snapshot_required',
		'The before-update snapshot gate is on (' . $window . ' minute window) and no finished snapshot covers this update. Run wp_create_snapshot with ' . $call . ', poll wp_get_snapshot until state is finished, then retry. Nothing was changed.',
		array( 'status' => 409 )
	);
}
