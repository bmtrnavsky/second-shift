<?php
/**
 * Overnight YOLO: the backup acknowledgment, the nightly backup that runs
 * before the first risky change, and the morning email.
 *
 * A risky call is one Smart would have parked. Before it runs in YOLO it
 * needs a finished backup from the last 24 hours (database, plugins and
 * themes; uploads too for a permanent media delete), or the owner's own
 * backup confirmation when no backup plugin is active.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Yolo_Night {

	const ACK_OPTION      = 'bt_mcp_yolo_ack';
	const STATE_OPTION    = 'bt_mcp_yolo_backup';
	const USED_OPTION     = 'bt_mcp_yolo_backup_used';
	const BACKUP_WINDOW   = 1440; // Minutes: a finished backup from the last 24 hours counts.
	const BACKUP_STALE    = 3600; // Seconds before a backup still in progress counts as failed.
	const MAX_ATTEMPTS    = 2;    // One start, then one retry.

	/**
	 * The stored YOLO acknowledgment (user, time and backup choice).
	 *
	 * @return array
	 */
	public static function ack() {
		$ack = get_option( self::ACK_OPTION, array() );
		return is_array( $ack ) ? $ack : array();
	}

	/**
	 * The owner's backup choice: 'provider', 'owner_confirmed' or ''.
	 *
	 * @return string
	 */
	public static function backup_ack() {
		$ack    = self::ack();
		$backup = isset( $ack['backup'] ) && is_string( $ack['backup'] ) ? $ack['backup'] : '';
		return in_array( $backup, array( 'provider', 'owner_confirmed' ), true ) ? $backup : '';
	}

	/**
	 * Drop a provider acknowledgment once the backup plugin is turned off, so
	 * turning it back on cannot silently revive the old choice. The user and
	 * time stay, so the mode itself remains YOLO while risky calls wait as BK.
	 */
	public static function revoke_provider_ack() {
		$ack = self::ack();
		if ( isset( $ack['backup'] ) && 'provider' === $ack['backup'] ) {
			$ack['backup'] = '';
			update_option( self::ACK_OPTION, $ack, false );
		}
	}

	/**
	 * The snapshot provider, or null when the snapshot code is unavailable.
	 *
	 * @return BT_MCP_Snapshot_Provider|null
	 */
	public static function provider() {
		if ( ! function_exists( 'bt_mcp_snapshot_provider' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php' ) ) {
			require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php';
		}
		return function_exists( 'bt_mcp_snapshot_provider' ) ? bt_mcp_snapshot_provider() : null;
	}

	/**
	 * Whether a full-snapshot provider is active right now.
	 *
	 * @param BT_MCP_Snapshot_Provider|null $provider Provider.
	 * @return bool
	 */
	public static function provider_active( $provider = null ) {
		$provider = null === $provider ? self::provider() : $provider;
		if ( ! $provider ) {
			return false;
		}
		$features = $provider->features();
		return ! empty( $features['full_snapshots'] );
	}

	/**
	 * Entities a nightly backup must hold for this call.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return string[]
	 */
	public static function required_entities( $tool, $args ) {
		$entities = array( 'db', 'plugins', 'themes' );
		if ( 'wp_delete_media' === $tool && class_exists( 'BT_MCP_Yolo_Switches' ) && BT_MCP_Yolo_Switches::is_permanent_delete( $tool, (array) $args ) ) {
			$entities[] = 'uploads';
		}
		return $entities;
	}

	/**
	 * Newest finished backup in the window that covers every entity.
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param string[]                 $entities Entities.
	 * @param int                      $window   Minutes.
	 * @return string Nonce, or ''.
	 */
	public static function fresh_backup( $provider, $entities, $window = self::BACKUP_WINDOW ) {
		if ( ! function_exists( 'bt_mcp_snapshot_state' ) || ! function_exists( 'bt_mcp_snapshot_ledger' ) ) {
			return '';
		}
		$sets   = $provider->sets();
		$ledger = bt_mcp_snapshot_ledger();
		$cutoff = time() - ( (int) $window * 60 );
		foreach ( $sets as $nonce => $set ) {
			if ( (int) $set['timestamp'] < $cutoff || ! bt_mcp_snapshot_covers( $set, $entities ) ) {
				continue;
			}
			if ( 'finished' === bt_mcp_snapshot_state( $provider, $sets, $ledger, (string) $nonce ) ) {
				return (string) $nonce;
			}
		}
		return '';
	}

	/**
	 * The "backup is running, repeat the call later" refusal.
	 *
	 * @return WP_Error
	 */
	public static function backup_running_error() {
		return new WP_Error(
			'bt_mcp_backup_running',
			'A backup is being taken before this change can run. Carry on with other work, then repeat this same call in about two minutes. Nothing was changed and nothing was queued.',
			array( 'status' => 409, 'retry_after' => 120 )
		);
	}

	/**
	 * The refusal that parks a risky call under rule BK.
	 *
	 * @param string $reason Plain reason.
	 * @return WP_Error
	 */
	private static function no_backup_error( $reason ) {
		return new WP_Error( 'bt_mcp_no_usable_backup', $reason, array( 'status' => 409 ) );
	}

	/**
	 * Remember which backup covered a risky call.
	 *
	 * @param string $nonce Snapshot nonce.
	 * @param int    $time  When it finished (or was used).
	 */
	public static function record_used( $nonce, $time ) {
		update_option(
			self::USED_OPTION,
			array(
				'nonce'   => (string) $nonce,
				'time'    => (int) $time,
				'used_at' => time(),
			),
			false
		);
	}

	/**
	 * Clear the failure counter and any in-flight backup.
	 */
	private static function reset_state() {
		delete_option( self::STATE_OPTION );
	}

	/**
	 * Make sure a usable backup exists before a risky YOLO call.
	 *
	 * @param string $tool Tool name.
	 * @param array  $args Call arguments.
	 * @return array|WP_Error array('backup' => nonce or ''), a running refusal, or a BK refusal.
	 */
	public static function ensure_backup( $tool, $args ) {
		$ack = self::backup_ack();
		if ( 'owner_confirmed' === $ack ) {
			return array( 'backup' => '' );
		}
		if ( '' === $ack ) {
			return self::no_backup_error( 'YOLO has no backup confirmation yet. The owner must confirm a backup on the Second Shift settings screen before risky changes can run.' );
		}
		$provider = self::provider();
		if ( ! self::provider_active( $provider ) ) {
			self::revoke_provider_ack();
			return self::no_backup_error( 'The backup plugin is turned off, so YOLO cannot take a backup before a risky change. Risky changes wait until the owner opts in again on the Second Shift settings screen.' );
		}
		$entities = self::required_entities( $tool, $args );
		$fresh    = self::fresh_backup( $provider, $entities );
		if ( '' !== $fresh ) {
			return self::use_fresh( $provider, $fresh );
		}
		$state = self::current_state();
		if ( '' === $state['nonce'] && $state['attempts'] > 0 && self::any_finished_backup( $provider, $state['last_failure'] ) ) {
			self::reset_state();
			$state = self::current_state();
		}
		if ( '' !== $state['nonce'] ) {
			$resumed = self::resume_started_backup( $provider, $entities, $state );
			if ( is_wp_error( $resumed ) ) {
				return $resumed;
			}
			if ( isset( $resumed['backup'] ) ) {
				return $resumed;
			}
			$state = $resumed;
		}
		if ( $state['attempts'] >= self::MAX_ATTEMPTS ) {
			return self::no_backup_error( 'Backups failed twice in a row, so risky changes wait in YOLO. Check UpdraftPlus and confirm a backup on the Second Shift settings screen.' );
		}
		return self::start_backup_locked( $provider, $entities, $state );
	}

	/**
	 * Remember a finished fresh backup and use it.
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param string                   $nonce    Nonce.
	 * @return array array('backup' => nonce).
	 */
	private static function use_fresh( $provider, $nonce ) {
		$state = self::current_state();
		if ( '' === $state['nonce'] || $state['nonce'] === (string) $nonce ) {
			self::reset_state();
		}
		$sets = $provider->sets();
		self::record_used( $nonce, isset( $sets[ $nonce ]['timestamp'] ) ? (int) $sets[ $nonce ]['timestamp'] : time() );
		return array( 'backup' => $nonce );
	}

	/**
	 * Whether a finished backup in the last 24 hours finished after a time.
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param int                      $after    Finish time to beat (0: any).
	 * @return bool
	 */
	private static function any_finished_backup( $provider, $after = 0 ) {
		if ( ! function_exists( 'bt_mcp_snapshot_state' ) || ! function_exists( 'bt_mcp_snapshot_ledger' ) ) {
			return false;
		}
		$sets   = $provider->sets();
		$ledger = bt_mcp_snapshot_ledger();
		$cutoff = time() - self::BACKUP_WINDOW * 60;
		foreach ( $sets as $nonce => $set ) {
			if ( (int) $set['timestamp'] >= $cutoff && (int) $set['timestamp'] > (int) $after && 'finished' === bt_mcp_snapshot_state( $provider, $sets, $ledger, (string) $nonce ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stored backup state, resetting the count 24 hours after a failure.
	 *
	 * @return array attempts, last_failure, nonce, started, busy_since.
	 */
	private static function current_state() {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		$out   = array(
			'attempts'     => isset( $state['attempts'] ) ? (int) $state['attempts'] : 0,
			'last_failure' => isset( $state['last_failure'] ) ? (int) $state['last_failure'] : 0,
			'nonce'        => isset( $state['nonce'] ) ? (string) $state['nonce'] : '',
			'started'      => isset( $state['started'] ) ? (int) $state['started'] : 0,
			'busy_since'   => isset( $state['busy_since'] ) ? (int) $state['busy_since'] : 0,
		);
		if ( $out['last_failure'] > 0 && $out['last_failure'] < time() - DAY_IN_SECONDS ) {
			return array(
				'attempts'     => 0,
				'last_failure' => 0,
				'nonce'        => '',
				'started'      => 0,
				'busy_since'   => 0,
			);
		}
		return $out;
	}

	/**
	 * Check a backup this plugin already started: finished, still running
	 * (within the hour), or failed/stalled (cleared for one retry).
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param string[]                 $entities Entities.
	 * @param array                    $state    Current state.
	 * @return array|WP_Error array('backup' => nonce), running refusal, or updated state after a failure.
	 */
	private static function resume_started_backup( $provider, $entities, $state ) {
		if ( function_exists( 'bt_mcp_snapshot_drive' ) ) {
			bt_mcp_snapshot_drive( $provider );
		}
		$nonce     = $state['nonce'];
		$sets      = $provider->sets();
		$ledger    = function_exists( 'bt_mcp_snapshot_ledger' ) ? bt_mcp_snapshot_ledger() : array();
		$job_state = function_exists( 'bt_mcp_snapshot_state' ) ? bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce ) : null;
		if ( 'finished' === $job_state && isset( $sets[ $nonce ] ) && (int) $sets[ $nonce ]['timestamp'] >= time() - self::BACKUP_WINDOW * 60 && bt_mcp_snapshot_covers( $sets[ $nonce ], $entities ) ) {
			return self::use_fresh( $provider, $nonce );
		}
		if ( in_array( $job_state, array( 'in_progress', 'scheduled' ), true ) && $state['started'] > time() - self::BACKUP_STALE ) {
			return self::backup_running_error();
		}
		$state['last_failure'] = time();
		$state['nonce']        = '';
		update_option( self::STATE_OPTION, $state, false );
		return $state;
	}

	/**
	 * Take the lock, re-check for a fresh backup, and start one.
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param string[]                 $entities Entities.
	 * @param array                    $state    Current state.
	 * @return array|WP_Error
	 */
	private static function start_backup_locked( $provider, $entities, $state ) {
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$fresh = self::fresh_backup( $provider, $entities );
			if ( '' !== $fresh ) {
				return self::use_fresh( $provider, $fresh );
			}
			if ( ! function_exists( 'bt_mcp_snapshot_start' ) && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots-write.php' ) ) {
				require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots-write.php';
			}
			if ( ! function_exists( 'bt_mcp_snapshot_start' ) ) {
				return new WP_Error( 'bt_mcp_snapshot_unavailable', 'The snapshot start code is not loaded, so YOLO cannot take the nightly backup.', array( 'status' => 409 ) );
			}
			$started = bt_mcp_snapshot_start( $provider, $entities, 'Second Shift nightly backup', 'on_demand', null );
			if ( is_wp_error( $started ) ) {
				return self::start_failed( $provider, $started, $state );
			}
			$state['attempts'] = $state['attempts'] + 1;
			$state['nonce']    = (string) $started['row']['nonce'];
			$state['started']  = time();
			update_option( self::STATE_OPTION, $state, false );
			return self::backup_running_error();
		} finally {
			BT_MCP_Change_Lock::release();
		}
	}

	/**
	 * Handle a backup start that failed: a busy provider is just a retry;
	 * anything else counts as one failed attempt and the second one parks BK.
	 *
	 * @param BT_MCP_Snapshot_Provider $provider Provider.
	 * @param WP_Error                 $error    Start error.
	 * @param array                    $state    Current state.
	 * @return WP_Error
	 */
	private static function start_failed( $provider, $error, $state ) {
		if ( in_array( $error->get_error_code(), array( 'bt_mcp_backup_running', 'bt_mcp_restore_running' ), true ) ) {
			if ( function_exists( 'bt_mcp_snapshot_drive' ) ) {
				bt_mcp_snapshot_drive( $provider );
			}
			// A stale provider job past the hour counts as a failed attempt;
			// a fresh owner backup only waits. One busy minute starts the clock.
			$stale_other = $state['busy_since'] > 0 && $state['busy_since'] < time() - self::BACKUP_STALE;
			if ( $state['attempts'] >= 1 || $stale_other ) {
				if ( self::record_failure( $state ) ) {
					return self::no_backup_error( 'The nightly backup could not be started twice, so risky changes wait in YOLO. Check UpdraftPlus and confirm a backup on the Second Shift settings screen.' );
				}
				return self::backup_running_error();
			}
			if ( 0 === $state['busy_since'] ) {
				$state['busy_since'] = time();
				update_option( self::STATE_OPTION, $state, false );
			}
			return self::backup_running_error();
		}
		if ( self::record_failure( $state ) ) {
			return self::no_backup_error( 'The nightly backup could not be started twice, so risky changes wait in YOLO. Check UpdraftPlus and confirm a backup on the Second Shift settings screen.' );
		}
		return $error;
	}

	/**
	 * Count one failed start; true when the retry is used up.
	 *
	 * @param array $state Current state.
	 * @return bool
	 */
	private static function record_failure( $state ) {
		$next                  = $state['attempts'] + 1;
		$state['attempts']     = $next;
		$state['last_failure'] = time();
		$state['nonce']        = '';
		$state['started']      = 0;
		$state['busy_since']   = 0;
		update_option( self::STATE_OPTION, $state, false );
		return $next >= self::MAX_ATTEMPTS;
	}
}

/**
 * The 7 a.m. email: what was rolled back or failed, what waits, what ran
 * that Smart would have asked about, the backup, and counts for the rest.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */
class BT_MCP_Morning_Report {

	const LAST_OPTION = 'bt_mcp_last_morning_report';

	/**
	 * Start of the report window: the last email sent, or 24 hours ago.
	 *
	 * @return int
	 */
	public static function since() {
		$last = (int) get_option( self::LAST_OPTION, 0 );
		return $last > 0 ? $last : time() - DAY_IN_SECONDS;
	}

	/**
	 * Build and send the report. Returns false when there is nothing to say
	 * outside YOLO.
	 *
	 * @return bool Sent.
	 */
	public static function send() {
		$window_end = time();
		$report     = self::build( self::since() );
		if ( null === $report ) {
			return false;
		}
		$admin = get_userdata( BT_MCP_Capabilities::admin_user_id() );
		if ( ! $admin || empty( $admin->user_email ) ) {
			return false;
		}
		$sent = (bool) wp_mail( $admin->user_email, $report['subject'], $report['body'] );
		if ( $sent ) {
			// Stop the window when the report was built, so a call that lands
			// during the send is in the next report instead of dropped.
			update_option( self::LAST_OPTION, $window_end, false );
		}
		return $sent;
	}

	/**
	 * Report parts for the window, or null when there is nothing to send.
	 *
	 * @param int $since Window start (UTC timestamp).
	 * @return array|null subject, body.
	 */
	public static function build( $since ) {
		$since = (int) $since;
		$mode  = BT_MCP_Capabilities::mode();
		$data  = self::window_data( $since );
		$parts = array(
			__( 'Rolled back or failed', 'bt-mcp' )           => self::failed_lines( $data['audit_rows'] ),
			__( 'Waiting for you', 'bt-mcp' )                 => self::waiting_lines( $data['rows'], $data['waiting_total'], $data['expired_mail'], $data['expired_call'] ),
			__( 'Ran, but Smart would have asked', 'bt-mcp' ) => self::risky_lines( $data['noted'], $data['missing'], $data['noted_total'] ),
			__( 'Backup', 'bt-mcp' )                          => self::backup_lines( $since ),
		);
		$sections = array();
		foreach ( $parts as $title => $lines ) {
			if ( $lines ) {
				$sections[ $title ] = $lines;
			}
		}
		if ( $data['sent'] > 0 ) {
			$sections[ __( 'Emails sent without asking', 'bt-mcp' ) ] = array(
				sprintf( __( '%d email(s) were sent without asking while the customer email switch is on.', 'bt-mcp' ), (int) $data['sent'] ),
			);
		}
		$unlinked = max( 0, $data['noted_total'] - count( $data['noted'] ) );
		$others   = self::other_calls_count( $data['audit_rows'], $data['noted'], $unlinked + $data['missing'] );
		if ( $others > 0 || $data['audit_left'] > 0 ) {
			$sections[ __( 'Everything else', 'bt-mcp' ) ] = self::other_lines( $others, $data['audit_left'] );
		}
		if ( ! $sections && 'yolo' !== $mode ) {
			return null;
		}
		return array(
			'subject' => self::subject( $data['rows'], $data['expired_mail'], $data['sent'] ),
			'body'    => self::body( $sections ),
		);
	}

	/**
	 * Everything the report counts for the window.
	 *
	 * @param int $since Window start (UTC timestamp).
	 * @return array
	 */
	private static function window_data( $since ) {
		$audit_since = self::audit_since( $since );
		$rows        = BT_MCP_Queue::pending( 100 );
		$audit_rows  = BT_MCP_Audit::query( array( 'since' => $audit_since ), 5000 );
		return array(
			'audit_rows'   => $audit_rows,
			'audit_left'   => max( 0, BT_MCP_Audit::count( array( 'since' => $audit_since ) ) - count( $audit_rows ) ),
			'rows'         => $rows,
			'waiting_total' => BT_MCP_Queue::pending_count(),
			'expired_mail' => BT_MCP_Queue::expired_emails_count( $since ),
			'expired_call' => BT_MCP_Queue::expired_calls_count( $since ),
			'noted'        => BT_MCP_Queue::noted_since( $since ),
			'noted_total'  => BT_MCP_Queue::noted_count_since( $since ),
			'sent'         => BT_MCP_Queue::sent_emails_count( $since ),
			'missing'      => BT_MCP_Audit::count(
				array(
					'tool_name' => 'bt-mcp/yolo-note',
					'result'    => 'error',
					'since'     => $audit_since,
				)
			),
		);
	}

	/**
	 * Lines for the everything-else count.
	 *
	 * @param int $others     Unlisted successful calls.
	 * @param int $audit_left Logged calls whose rows were not read.
	 * @return string[]
	 */
	private static function other_lines( $others, $audit_left ) {
		$lines = array();
		if ( (int) $others > 0 ) {
			$lines[] = sprintf( __( '%d other call(s) ran.', 'bt-mcp' ), (int) $others );
		}
		if ( (int) $audit_left > 0 ) {
			$lines[] = sprintf( __( '%d call(s) were logged, but their details are missing.', 'bt-mcp' ), (int) $audit_left );
		}
		return $lines;
	}

	/**
	 * Audit rows store site-local time; this window start in the same shape.
	 *
	 * @param int $since UTC timestamp.
	 * @return string
	 */
	private static function audit_since( $since ) {
		$offset = (int) ( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		return gmdate( 'Y-m-d H:i:s', (int) $since + $offset );
	}

	/**
	 * A UTC timestamp as site-time text.
	 *
	 * @param int $time UTC timestamp.
	 * @return string
	 */
	private static function site_ts( $time ) {
		$offset = (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS;
		return gmdate( 'Y-m-d H:i:s', (int) $time + (int) $offset );
	}

	/**
	 * A queue UTC datetime string as site-time text.
	 *
	 * @param string $sql UTC datetime.
	 * @return string
	 */
	private static function site_mysql( $sql ) {
		$ts = strtotime( $sql . ' UTC' );
		return false === $ts ? (string) $sql : self::site_ts( $ts );
	}

	/**
	 * Target text safe for an email: no URLs or mail addresses.
	 *
	 * @param string $target Target summary.
	 * @return string
	 */
	private static function target_text( $target ) {
		$text = (string) preg_replace( '#\b[a-z][a-z0-9+.\-]*:\S+#i', 'link', (string) $target );
		$text = (string) preg_replace( '#\b[\w.+-]+@[\w.-]+\.[a-z]{2,}\b#i', 'address', $text );
		return (string) preg_replace( '#//\S+#', 'link', $text );
	}

	/**
	 * Plain account label for the morning report.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function account_label( $user_id ) {
		if ( class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'user_label' ) ) {
			return BT_MCP_Accounts::user_label( (int) $user_id );
		}
		return 'user #' . (int) $user_id;
	}

	/**
	 * Audit rows that failed or were rolled back.
	 *
	 * @param array $rows Audit rows in the window.
	 * @return string[]
	 */
	private static function failed_lines( $rows ) {
		$still   = array();
		$unknown = array();
		$open    = array();
		$lines   = array();
		foreach ( $rows as $row ) {
			$tool   = isset( $row['tool_name'] ) ? (string) $row['tool_name'] : '';
			$result = isset( $row['result'] ) ? (string) $row['result'] : '';
			$detail = isset( $row['detail'] ) ? (string) $row['detail'] : '';
			if ( 0 !== strpos( $tool, 'wp_' ) && 'bt-mcp/restore-run' !== $tool ) {
				continue;
			}
			$rolled     = false !== strpos( $detail, 'bt_mcp_update_rolled_back' ) || false !== strpos( $detail, 'bt_mcp_change_reverted' );
			$is_unknown = false !== strpos( $detail, 'health=unknown' );
			$is_still   = false !== strpos( $detail, 'still_broken=1' );
			$is_open    = 'attempt' === $result;
			if ( 'error' !== $result && ! $rolled && ! $is_unknown && ! $is_still && ! $is_open ) {
				continue;
			}
			$code = strtok( trim( $detail ), ' ' );
			$line = '- ' . $tool . ' on ' . self::target_text( (string) $row['target'] ) . ' at ' . (string) $row['logged_at'] . ' site time by ' . self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ) . ( '' !== $code && false !== $code ? ': ' . $code : '' );
			if ( $is_still ) {
				$still[] = $line . ' (site still broken)';
			} elseif ( $is_unknown ) {
				$unknown[] = $line . ' (site health unknown)';
			} elseif ( $is_open ) {
				$open[] = $line . ' (unfinished; check the site)';
			} else {
				$lines[] = $line;
			}
		}
		return array_merge( $still, $unknown, $open, $lines );
	}

	/**
	 * Waiting calls, held emails and anything expired.
	 *
	 * @param array $rows         Pending rows.
	 * @param int   $total        All pending rows.
	 * @param int   $expired_mail Held emails that expired.
	 * @param int   $expired_call Waiting calls that expired.
	 * @return string[]
	 */
	private static function waiting_lines( $rows, $total, $expired_mail, $expired_call ) {
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = '- ' . $row['tool_name'] . ' (rule ' . $row['rule'] . ', expires ' . self::site_mysql( (string) $row['expires_at'] ) . ' site time; asked by ' . self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ) . ')';
		}
		$unlisted = (int) $total - count( $rows );
		if ( $unlisted > 0 ) {
			$lines[] = sprintf( __( '%d more waiting item(s) are not listed here.', 'bt-mcp' ), $unlisted );
		}
		if ( (int) $expired_mail > 0 ) {
			$lines[] = (int) $expired_mail . ' held email(s) expired without sending.';
		}
		if ( (int) $expired_call > 0 ) {
			$lines[] = (int) $expired_call . ' waiting call(s) expired without an answer.';
		}
		return $lines;
	}

	/**
	 * Risky calls that ran in YOLO without waiting.
	 *
	 * @param array $noted       Queue rows saved by note().
	 * @param int   $missing     Risky calls whose note row could not be saved.
	 * @param int   $noted_total Total noted rows in the window.
	 * @return string[]
	 */
	private static function risky_lines( $noted, $missing, $noted_total ) {
		$lines = array();
		foreach ( $noted as $row ) {
			$undo    = (int) $row['undo_id'] > 0 ? 'undo ' . (int) $row['undo_id'] : __( "can't be undone", 'bt-mcp' );
			$lines[] = '- ' . $row['tool_name'] . ' on ' . self::target_text( (string) $row['target'] ) . ' at ' . self::site_mysql( (string) $row['created_at'] ) . ' site time by ' . self::account_label( isset( $row['user_id'] ) ? (int) $row['user_id'] : 0 ) . '; ' . $undo;
		}
		if ( (int) $missing > 0 ) {
			$lines[] = sprintf( __( '%d risky call(s) ran, but their details are missing.', 'bt-mcp' ), (int) $missing );
		}
		$unlisted = (int) $noted_total - count( $noted );
		if ( $unlisted > 0 ) {
			$lines[] = sprintf( __( '%d more risky call(s) ran, but their details are missing.', 'bt-mcp' ), $unlisted );
		}
		return $lines;
	}

	/**
	 * Which backup covered the night.
	 *
	 * @param int $since Window start.
	 * @return string[]
	 */
	private static function backup_lines( $since ) {
		$ack = BT_MCP_Yolo_Night::backup_ack();
		if ( 'owner_confirmed' === $ack ) {
			$stored = BT_MCP_Yolo_Night::ack();
			$when   = isset( $stored['time'] ) ? (int) $stored['time'] : 0;
			if ( $when > 0 ) {
				$offset = (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS;
				return array( sprintf( __( 'No backup plugin. You confirmed a backup on (%s).', 'bt-mcp' ), gmdate( 'Y-m-d', $when + (int) $offset ) ) );
			}
			return array();
		}
		$used      = get_option( BT_MCP_Yolo_Night::USED_OPTION, array() );
		$when_used = is_array( $used ) && ! empty( $used['nonce'] ) && ( (int) $used['time'] >= $since || ( isset( $used['used_at'] ) && (int) $used['used_at'] >= $since ) );
		if ( $when_used ) {
			return array( sprintf( __( 'Backup: %1$s finished at %2$s site time.', 'bt-mcp' ), (string) $used['nonce'], self::site_ts( (int) $used['time'] ) ) );
		}
		if ( 'provider' !== $ack ) {
			return array();
		}
		$provider = BT_MCP_Yolo_Night::provider();
		if ( $provider && BT_MCP_Yolo_Night::provider_active( $provider ) && function_exists( 'bt_mcp_snapshot_state' ) ) {
			$sets   = $provider->sets();
			$ledger = bt_mcp_snapshot_ledger();
			foreach ( $sets as $nonce => $set ) {
				if ( (int) $set['timestamp'] >= $since && bt_mcp_snapshot_covers( $set, array( 'db', 'plugins', 'themes' ) ) && 'finished' === bt_mcp_snapshot_state( $provider, $sets, $ledger, (string) $nonce ) ) {
					return array( sprintf( __( 'Backup: %1$s finished at %2$s site time.', 'bt-mcp' ), (string) $nonce, self::site_ts( (int) $set['timestamp'] ) ) );
				}
			}
		}
		return array();
	}

	/**
	 * Successful tool calls not listed in another section.
	 *
	 * A noted call is subtracted only when its audit row is in the count, so
	 * a call listed elsewhere (like an unknown-health update) neither adds to
	 * nor subtracts from this total.
	 *
	 * @param array $rows         Audit rows in the window.
	 * @param array $noted        Noted queue rows in the window.
	 * @param int   $other_listed Calls listed without a matching audit row
	 *                            (missing details) plus unlinked notes.
	 * @return int
	 */
	private static function other_calls_count( $rows, $noted, $other_listed ) {
		$total    = 0;
		$excluded = array();
		foreach ( $rows as $row ) {
			$tool   = isset( $row['tool_name'] ) ? (string) $row['tool_name'] : '';
			$detail = isset( $row['detail'] ) ? (string) $row['detail'] : '';
			if ( 0 !== strpos( $tool, 'wp_' ) || ! isset( $row['result'] ) || 'ok' !== $row['result'] ) {
				continue;
			}
			if ( false !== strpos( $detail, 'health=unknown' ) ) {
				if ( ! empty( $row['id'] ) ) {
					$excluded[ (int) $row['id'] ] = true;
				}
				continue;
			}
			++$total;
		}
		$noted_here = 0;
		foreach ( (array) $noted as $note ) {
			$ref = isset( $note['result_audit_id'] ) ? (int) $note['result_audit_id'] : 0;
			if ( $ref > 0 && ! isset( $excluded[ $ref ] ) ) {
				++$noted_here;
			}
		}
		return max( 0, $total - $noted_here - (int) $other_listed );
	}

	/**
	 * Subject line, keeping the waiting count first as before.
	 *
	 * @param array $rows         Pending rows.
	 * @param int   $expired_mail Expired held emails.
	 * @param int   $sent         Emails sent with the switch on.
	 * @return string
	 */
	private static function subject( $rows, $expired_mail, $sent ) {
		if ( $rows ) {
			return '[Second Shift] ' . count( $rows ) . ' call(s) waiting for approval';
		}
		if ( (int) $expired_mail > 0 ) {
			return '[Second Shift] ' . (int) $expired_mail . ' held email(s) expired without sending';
		}
		if ( (int) $sent > 0 ) {
			return '[Second Shift] ' . (int) $sent . ' email(s) sent with the customer email switch on';
		}
		return '[Second Shift] Morning report';
	}

	/**
	 * Body text from the ordered sections.
	 *
	 * @param array $sections Title => lines.
	 * @return string
	 */
	private static function body( $sections ) {
		$out = array();
		if ( ! $sections ) {
			$out[] = __( 'No activity since the last report.', 'bt-mcp' );
			$out[] = '';
		}
		foreach ( $sections as $title => $lines ) {
			$out[] = $title . ':';
			foreach ( $lines as $line ) {
				$out[] = $line;
			}
			$out[] = '';
		}
		return rtrim( implode( "\n", $out ) );
	}
}
