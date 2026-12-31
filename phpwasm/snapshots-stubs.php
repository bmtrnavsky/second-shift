<?php
/**
 * Snapshot-tool stubs, loaded AFTER b9-stubs.php (which supplies options,
 * users, capabilities, the audit wpdb shim and the plugin upgrader).
 *
 * Adds: a cron table (wp_schedule_single_event / _get_cron_array /
 * wp_unschedule_event / spawn_cron), a fake UpdraftPlus 1.26 surface (the
 * global, UpdraftPlus_Options, UpdraftPlus_Backup_History, Updraft_Restorer,
 * Updraft_Restorer_Skin) that models the behaviour the adapter depends on,
 * and a real backup directory in the wasm filesystem.
 *
 * The fake restorer records every perform_restore() call and, like a real DB
 * restore, overwrites the BT-MCP options and the backup history so the tests
 * can prove the runner puts them back.
 */

define( 'BT_MCP_TEST_UPDRAFT_DIR', '/tmp/updraft' );

function bt_mcp_snap_reset( $with_updraft = true ) {
	bt_mcp_test_reset();
	$GLOBALS['cron']            = array();
	$GLOBALS['cron_refuse']     = false;
	$GLOBALS['spawned']         = 0;
	$GLOBALS['cron_locked']     = false;
	$GLOBALS['cron_noread']     = false;
	$GLOBALS['loopbacks']       = array();
	$GLOBALS['restore_calls']   = array();
	$GLOBALS['restore_results'] = array();
	$GLOBALS['restore_clobber'] = true;
	$GLOBALS['rebuilds']        = 0;
	$GLOBALS['backup_running']  = false;
	$GLOBALS['nonce_seq']       = 0;
	$GLOBALS['is_multisite']    = false;
	$GLOBALS['wp_version']      = '6.8.1';
	$GLOBALS['options']['updraft_backup_history'] = array();
	$GLOBALS['options']['updraft_interval']       = 'daily';
	$GLOBALS['options']['updraft_retain']         = 3;
	$GLOBALS['options']['updraft_interval_database'] = 'daily';
	$GLOBALS['options']['updraft_retain_db']      = 7;
	@mkdir( ABSPATH, 0777, true );
	@mkdir( BT_MCP_TEST_UPDRAFT_DIR, 0777, true );
	foreach ( glob( BT_MCP_TEST_UPDRAFT_DIR . '/*' ) as $f ) {
		unlink( $f );
	}
	if ( file_exists( ABSPATH . '.maintenance' ) ) {
		unlink( ABSPATH . '.maintenance' );
	}
	if ( $with_updraft ) {
		$GLOBALS['updraftplus']   = new UpdraftPlus();
		$GLOBALS['cron_handlers'] = array(
			'updraft_backupnow_backup_all'      => array( $GLOBALS['updraftplus'], 'boot_from_cron' ),
			'updraft_backupnow_backup'          => array( $GLOBALS['updraftplus'], 'boot_from_cron' ),
			'updraft_backupnow_backup_database' => array( $GLOBALS['updraftplus'], 'boot_from_cron' ),
			'updraft_backup_resume'             => array( $GLOBALS['updraftplus'], 'resume_from_cron' ),
		);
	} else {
		unset( $GLOBALS['updraftplus'] );
		$GLOBALS['cron_handlers'] = array();
	}
}

/**
 * Add a finished set to the history and (optionally) its archives on disk.
 */
function bt_mcp_snap_add_set( $nonce, $ts, $entities, $write_files = true, $extra = array() ) {
	$set = array_merge(
		array(
			'nonce'              => $nonce,
			'service'            => array( 'none' ),
			'created_by_version' => '1.26.13',
			'label'              => '',
		),
		$extra
	);
	foreach ( $entities as $entity ) {
		$name           = 'backup_2026-10-23-1200_Test_' . $nonce . '-' . $entity . '.zip';
		$set[ $entity ] = array( $name );
		if ( $write_files ) {
			file_put_contents( BT_MCP_TEST_UPDRAFT_DIR . '/' . $name, str_repeat( 'x', 100 ) );
		}
	}
	$GLOBALS['options']['updraft_backup_history'][ $ts ] = $set;
}

/* Cron ---------------------------------------------------------------- */

function wp_schedule_single_event( $timestamp, $hook, $args = array(), $wp_error = false ) {
	if ( ! empty( $GLOBALS['cron_refuse'] ) ) {
		return false;
	}
	$key = md5( serialize( $args ) );
	$GLOBALS['cron'][ $timestamp ][ $hook ][ $key ] = array( 'schedule' => false, 'args' => $args );
	return true;
}

function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$n = 0;
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		if ( isset( $hooks[ $hook ] ) ) {
			$n += count( $hooks[ $hook ] );
			unset( $GLOBALS['cron'][ $ts ][ $hook ] );
			if ( empty( $GLOBALS['cron'][ $ts ] ) ) {
				unset( $GLOBALS['cron'][ $ts ] );
			}
		}
	}
	return $n;
}

function wp_unschedule_event( $timestamp, $hook, $args = array() ) {
	$key = md5( serialize( $args ) );
	unset( $GLOBALS['cron'][ $timestamp ][ $hook ][ $key ] );
	if ( empty( $GLOBALS['cron'][ $timestamp ][ $hook ] ) ) {
		unset( $GLOBALS['cron'][ $timestamp ][ $hook ] );
	}
	if ( empty( $GLOBALS['cron'][ $timestamp ] ) ) {
		unset( $GLOBALS['cron'][ $timestamp ] );
	}
	return true;
}

function _get_cron_array() {
	return $GLOBALS['cron'];
}

function wp_next_scheduled( $hook, $args = array() ) {
	if ( ! empty( $GLOBALS['cron_noread'] ) ) {
		return false;
	}
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		if ( isset( $hooks[ $hook ] ) ) {
			return $ts;
		}
	}
	return false;
}

// spawn_cron() refuses while another runner holds the 60 s lock
// ($GLOBALS['cron_locked']), like core. The forced hand-over posts to
// wp-cron.php itself; those posts are recorded in $GLOBALS['loopbacks'].
function spawn_cron() {
	++$GLOBALS['spawned'];
	return empty( $GLOBALS['cron_locked'] );
}

function delete_transient( $name ) {
	unset( $GLOBALS['transients'][ $name ] );
	return true;
}

function wp_get_ready_cron_jobs() {
	$out = array();
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		if ( $ts <= time() && $hooks ) {
			$out[ $ts ] = $hooks;
		}
	}
	return $out;
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . rawurlencode( $value );
	}
}

if ( ! function_exists( 'site_url' ) ) {
	function site_url( $path = '' ) {
		return 'http://example.test/' . ltrim( $path, '/' );
	}
}

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['loopbacks'][] = array( 'url' => $url, 'args' => $args );
	return array( 'response' => array( 'code' => 200 ) );
}

/**
 * Move every queued event $secs into the past (time passing).
 */
function bt_mcp_snap_age_cron( $secs ) {
	$aged = array();
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		$aged[ $ts - $secs ] = $hooks;
	}
	$GLOBALS['cron'] = $aged;
}

/**
 * Simulate WP-Cron firing every due event: unschedule, then run the hook the
 * way wp-cron.php does. The fake UpdraftPlus registers its backupnow and
 * resume handlers in $GLOBALS['cron_handlers'].
 */
function bt_mcp_snap_run_cron() {
	$ran = array();
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		if ( $ts > time() ) {
			continue;
		}
		foreach ( $hooks as $hook => $events ) {
			foreach ( $events as $event ) {
				wp_unschedule_event( $ts, $hook, $event['args'] );
				$ran[] = $hook;
				if ( isset( $GLOBALS['cron_handlers'][ $hook ] ) ) {
					call_user_func_array( $GLOBALS['cron_handlers'][ $hook ], $event['args'] );
				}
			}
		}
	}
	return $ran;
}

function wp_get_schedules() {
	return array();
}

function cron_events_for( $hook ) {
	$out = array();
	foreach ( $GLOBALS['cron'] as $ts => $hooks ) {
		if ( isset( $hooks[ $hook ] ) ) {
			foreach ( $hooks[ $hook ] as $event ) {
				$out[] = $event['args'];
			}
		}
	}
	return $out;
}

/* Fake UpdraftPlus ------------------------------------------------------ */

class UpdraftPlus {
	public $nonce   = '';
	public $jobdata = array();
	public $backups_ran = 0;
	public function backup_time_nonce( $nonce = false ) {
		$this->nonce = false === $nonce ? sprintf( '%012x', 0xabc000 + ( ++$GLOBALS['nonce_seq'] ) ) : $nonce;
		return $this->nonce;
	}
	public function backups_dir_location() {
		return BT_MCP_TEST_UPDRAFT_DIR;
	}
	public function is_backup_running() {
		return $GLOBALS['backup_running'];
	}
	public function initiate_restore_job( $nonce = false ) {
		$this->backup_time_nonce( $nonce );
		$this->jobdata = array( 'job_type' => 'restore' );
	}
	public function jobdata_set_multi( $array ) {
		foreach ( $array as $k => $v ) {
			$this->jobdata[ $k ] = $v;
		}
		update_site_option( 'updraft_jobdata_' . $this->nonce, $this->jobdata );
	}
	// The real backup entry points: the tools must never call these inline.
	public function backup_all( $o = array() ) {
		++$this->backups_ran;
	}
	/**
	 * Models boot_backup() under DOING_CRON: writes the job data as a site
	 * option and schedules resumption 1, the way UpdraftPlus 1.26 does.
	 */
	public function boot_from_cron( $opts ) {
		$nonce = $opts['use_nonce'];
		update_site_option(
			'updraft_jobdata_' . $nonce,
			array(
				'jobstatus'          => 'begun',
				'job_type'           => 'backup',
				'followsups_allowed' => true,
				'label'              => isset( $opts['label'] ) ? $opts['label'] : '',
				'run_times'          => array( 0 => time() ),
			)
		);
		wp_schedule_single_event( time() + 300, 'updraft_backup_resume', array( 1, $nonce ) );
	}
	/**
	 * Models backup_resume(): the final chunk saves the set to the history and
	 * deletes the job data (backup_finish() does).
	 */
	public function resume_from_cron( $resumption, $nonce ) {
		$job              = get_site_option( 'updraft_jobdata_' . $nonce, array() );
		$job['jobstatus'] = 'finished';
		update_site_option( 'updraft_jobdata_' . $nonce, $job );
		bt_mcp_snap_add_set( $nonce, time(), array( 'db' ), true, array( 'label' => $job['label'] ) );
		delete_site_option( 'updraft_jobdata_' . $nonce );
	}
}

class UpdraftPlus_Options {
	public static function get_updraft_option( $name, $default = null ) {
		return get_option( $name, $default );
	}
}

class UpdraftPlus_Backup_History {
	public static function get_history( $timestamp = false ) {
		$h = get_option( 'updraft_backup_history', array() );
		$h = is_array( $h ) ? $h : array();
		if ( $timestamp ) {
			return isset( $h[ $timestamp ] ) ? $h[ $timestamp ] : array();
		}
		krsort( $h );
		return $h;
	}
	public static function rebuild() {
		++$GLOBALS['rebuilds'];
		if ( isset( $GLOBALS['history_on_disk'] ) ) {
			$GLOBALS['options']['updraft_backup_history'] = $GLOBALS['history_on_disk'];
		}
	}
}

class Updraft_Restorer_Skin {}

class Updraft_Restorer {
	private $set;
	private $opts;
	public function __construct( $skin = null, $backup_set = null, $short_init = false, $restore_options = array(), $continuation_data = null ) {
		$this->set  = $backup_set;
		$this->opts = $restore_options;
	}
	public function perform_restore( $entities, $restore_options ) {
		echo '<p>restoring...</p>';
		$GLOBALS['restore_calls'][] = array(
			'nonce'       => $this->set['nonce'],
			'timestamp'   => $this->set['timestamp'],
			'entities'    => array_values( $entities ),
			'skip'        => isset( $restore_options['tables_to_skip'] ) ? $restore_options['tables_to_skip'] : null,
			'maintenance' => file_exists( ABSPATH . '.maintenance' ),
			'in_progress' => get_site_option( 'updraft_restore_in_progress' ),
			// The db stage of the real restorer reads this global.
			'global'      => isset( $GLOBALS['updraftplus_restorer'] ) && $GLOBALS['updraftplus_restorer'] === $this,
		);
		if ( ! empty( $GLOBALS['restore_clobber'] ) && in_array( 'db', $entities, true ) ) {
			// A DB restore rewinds wp_options: BT-MCP's own rows and the history.
			$GLOBALS['history_on_disk'] = $GLOBALS['options']['updraft_backup_history'];
			$GLOBALS['options']['bt_mcp_admin_user']      = 99;
			$GLOBALS['options']['bt_mcp_mode']            = 'clobbered';
			$GLOBALS['options']['bt_mcp_snapshot_ledger'] = array();
			$GLOBALS['options']['updraft_backup_history'] = array();
		}
		$next = array_shift( $GLOBALS['restore_results'] );
		if ( 'throw' === $next ) {
			throw new RuntimeException( 'restorer exploded' );
		}
		return null === $next ? true : $next;
	}
	public function post_restore_clean_up( $successful = true, $browser_context = true ) {
		$GLOBALS['cleanup_browser'] = $browser_context;
		if ( true === $successful ) {
			delete_site_option( 'updraft_restore_in_progress' );
		}
	}
}

function delete_site_option( $name ) {
	unset( $GLOBALS['site_options'][ $name ] );
	return true;
}

/* Admin bits used by BT_MCP_Admin::apply_mode / snapshot_card ------------ */

function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	$GLOBALS['settings_errors'][] = array( $code, $message, $type );
}
function user_can( $user, $cap ) {
	return true;
}
