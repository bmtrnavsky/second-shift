<?php
/**
 * Snapshot tools, write side: wp_create_snapshot, wp_restore_snapshot and the
 * cron-side restore runner.
 *
 * Both tools default to dry_run true. Create schedules the provider's backup
 * in its own cron request and records a ledger row, verified by read-back.
 *
 * Restore is headless (decision D1). Apply 1 starts a pre-restore snapshot of
 * the same entities plus db. Apply 2, once that snapshot is finished and
 * complete, schedules the restore in its own cron request. The runner turns
 * maintenance mode on, restores through the provider while leaving the audit
 * table untouched, restores the pre-restore snapshot automatically if the
 * restore fails, turns maintenance mode off, puts the BT-MCP options back and
 * always writes an audit row. In Safe mode the dispatcher asks for approval
 * before any apply (BT_MCP_Capabilities::check_approval()).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-bt-mcp-handlers-snapshots.php';

/**
 * Start a provider backup and prepend its ledger row.
 *
 * @param BT_MCP_Snapshot_Provider $provider   Provider.
 * @param string[]                 $entities   Entities.
 * @param string                   $label      Label.
 * @param string                   $purpose    on_demand, before_update or pre_restore.
 * @param array|null               $for_update {kind, target} or null.
 * @param array                    $extra      Extra ledger fields.
 * @return array|WP_Error row and write (sha256, verified).
 */
function bt_mcp_snapshot_start( $provider, $entities, $label, $purpose, $for_update, $extra = array() ) {
	$lock_owned = false;
	$ensure     = static function () use ( &$lock_owned ) {
		if ( ! class_exists( 'BT_MCP_Change_Lock' ) || BT_MCP_Change_Lock::held() ) {
			return true;
		}
		$lock = BT_MCP_Change_Lock::acquire();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$lock_owned = true;
		return true;
	};
	$ok = $ensure();
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	try {
		$busy = bt_mcp_snapshot_busy( $provider );
		if ( '' !== $busy ) {
			return bt_mcp_snapshot_busy_error( $busy );
		}
		if ( class_exists( 'BT_MCP_Change_Lock' ) && ! BT_MCP_Change_Lock::held() ) {
			// The lock was lost after the idle check: retake it and recheck.
			$ok = $ensure();
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$busy = bt_mcp_snapshot_busy( $provider );
			if ( '' !== $busy ) {
				return bt_mcp_snapshot_busy_error( $busy );
			}
		}
		return bt_mcp_snapshot_start_unlocked( $provider, $entities, $label, $purpose, $for_update, $extra );
	} finally {
		if ( $lock_owned ) {
			BT_MCP_Change_Lock::release();
		}
	}
}

/**
 * Start a provider backup and prepend its ledger row. The caller holds the
 * lock and has checked the provider is idle.
 *
 * @param BT_MCP_Snapshot_Provider $provider   Provider.
 * @param string[]                 $entities   Entities.
 * @param string                   $label      Label.
 * @param string                   $purpose    on_demand, before_update or pre_restore.
 * @param array|null               $for_update {kind, target} or null.
 * @param array                    $extra      Extra ledger fields.
 * @return array|WP_Error row and write (sha256, verified).
 */
function bt_mcp_snapshot_start_unlocked( $provider, $entities, $label, $purpose, $for_update, $extra = array() ) {
	$started = $provider->start_backup( $entities, $label );
	if ( is_wp_error( $started ) ) {
		return $started;
	}
	$row    = array_merge(
		array(
			'nonce'      => (string) $started['nonce'],
			'created'    => time(),
			'user_id'    => (int) get_current_user_id(),
			'entities'   => array_values( $entities ),
			'label'      => (string) $label,
			'hook'       => (string) $started['hook'],
			'purpose'    => (string) $purpose,
			'for_update' => $for_update,
			'provider'   => $provider->id(),
			'kick'       => isset( $started['kick'] ) ? (string) $started['kick'] : '',
		),
		$extra
	);
	$ledger = bt_mcp_snapshot_ledger();
	array_unshift( $ledger, $row );
	return array(
		'row'   => $row,
		'write' => bt_mcp_snapshot_ledger_save( $ledger ),
	);
}

/**
 * The refusal when the ledger did not read back as written.
 *
 * @param string $nonce Snapshot nonce that was scheduled.
 * @return WP_Error
 */
function bt_mcp_snapshot_mismatch( $nonce ) {
	return new WP_Error(
		'bt_mcp_write_mismatch',
		'Backup ' . $nonce . ' was scheduled and will still run (a backup only adds data), but the Second Shift MCP ledger did not read back as written, so Second Shift MCP cannot track it. Check wp_list_snapshots once it finishes.',
		array( 'status' => 500 )
	);
}

/**
 * Parse the for_update argument.
 *
 * @param mixed $raw Raw value.
 * @return array|null|WP_Error
 */
function bt_mcp_snapshot_for_update_arg( $raw ) {
	if ( null === $raw || '' === $raw ) {
		return null;
	}
	if ( ! is_array( $raw ) || ! isset( $raw['kind'] ) || ! is_string( $raw['kind'] ) || array_diff( array_keys( $raw ), array( 'kind', 'target' ) ) ) {
		return new WP_Error( 'bt_mcp_bad_for_update', 'for_update must be {"kind": "plugin|theme|core", "target": "<plugin file or theme stylesheet>"}.', array( 'status' => 400 ) );
	}
	$kind = strtolower( trim( $raw['kind'] ) );
	if ( ! in_array( $kind, array( 'plugin', 'theme', 'core' ), true ) ) {
		return new WP_Error( 'bt_mcp_bad_for_update', 'for_update.kind must be plugin, theme or core.', array( 'status' => 400 ) );
	}
	$target = isset( $raw['target'] ) ? $raw['target'] : '';
	if ( ! is_string( $target ) || strlen( $target ) > 200 || preg_match( '/[^A-Za-z0-9_.\/\-]/', $target ) ) {
		return new WP_Error( 'bt_mcp_bad_for_update', 'for_update.target must be a plugin file or theme stylesheet of at most 200 characters.', array( 'status' => 400 ) );
	}
	if ( '' === $target && 'core' !== $kind ) {
		return new WP_Error( 'bt_mcp_bad_for_update', 'for_update.target is required for a plugin or theme update.', array( 'status' => 400 ) );
	}
	return array(
		'kind'   => $kind,
		'target' => $target,
	);
}

/**
 * wp_create_snapshot.
 *
 * @param array $args entities, label, for_update, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_create_snapshot( $args ) {
	$provider = bt_mcp_snapshot_gate( 'wp_create_snapshot' );
	if ( is_wp_error( $provider ) ) {
		return $provider;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'entities', 'label', 'for_update', 'dry_run' ), 'wp_create_snapshot' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$entities = bt_mcp_snapshot_entities_arg( isset( $args['entities'] ) ? $args['entities'] : null, bt_mcp_snapshot_entities() );
	if ( is_wp_error( $entities ) ) {
		return $entities;
	}
	$label = 'Second Shift MCP snapshot';
	if ( isset( $args['label'] ) && '' !== $args['label'] ) {
		if ( ! is_string( $args['label'] ) ) {
			return new WP_Error( 'bt_mcp_bad_type', 'label must be text.', array( 'status' => 400 ) );
		}
		$label = sanitize_text_field( $args['label'] );
		if ( strlen( $label ) > 100 ) {
			return new WP_Error( 'bt_mcp_bad_label', 'label is limited to 100 characters.', array( 'status' => 400 ) );
		}
	}
	$for_update = bt_mcp_snapshot_for_update_arg( isset( $args['for_update'] ) ? $args['for_update'] : null );
	if ( is_wp_error( $for_update ) ) {
		return $for_update;
	}
	$dry_run  = bt_mcp_system_flag( $args, 'dry_run', true );
	$features = $provider->features();
	if ( empty( $features['full_snapshots'] ) ) {
		return bt_mcp_snapshot_unavailable( 'Creating a snapshot' );
	}
	$plan = $provider->plan_backup( $entities );
	$busy = bt_mcp_snapshot_busy( $provider );
	if ( $dry_run ) {
		return array(
			'dry_run'        => true,
			'provider'       => $provider->id(),
			'entities'       => $entities,
			'label'          => $label,
			'for_update'     => $for_update,
			'hook'           => $plan['hook'],
			'busy'           => $busy,
			'would_schedule' => '' === $busy,
			'next_step'      => '' === $busy ? 'Send dry_run false to schedule this snapshot.' : 'The site is busy; retry later.',
		);
	}
	$purpose = $for_update ? 'before_update' : 'on_demand';
	$started = bt_mcp_snapshot_start( $provider, $entities, $label, $purpose, $for_update );
	if ( is_wp_error( $started ) ) {
		return $started;
	}
	if ( ! $started['write']['verified'] ) {
		return bt_mcp_snapshot_mismatch( $started['row']['nonce'] );
	}
	return array(
		'dry_run'       => false,
		'nonce'         => $started['row']['nonce'],
		'state'         => 'scheduled',
		'hook'          => $started['row']['hook'],
		'entities'      => $entities,
		'label'         => $label,
		'purpose'       => $purpose,
		'cron_kick'     => $started['row']['kick'],
		'ledger_sha256' => $started['write']['sha256'],
		'verified'      => true,
		'poll_with'     => 'wp_get_snapshot',
	);
}

/**
 * The live restore job (awaiting_snapshot, scheduled or running) for a
 * source nonce and exact entity list.
 *
 * @param array    $ledger   Ledger rows.
 * @param string   $nonce    Source nonce.
 * @param string[] $entities Entities.
 * @return int Ledger index or -1.
 */
function bt_mcp_snapshot_live_job( $ledger, $nonce, $entities ) {
	foreach ( $ledger as $i => $row ) {
		$job = isset( $row['restore'] ) && is_array( $row['restore'] ) ? $row['restore'] : null;
		if ( ! $job || $job['source_nonce'] !== $nonce || $job['entities'] !== $entities ) {
			continue;
		}
		if ( in_array( $job['state'], array( 'scheduled', 'running' ), true ) ) {
			return (int) $i;
		}
		if ( 'awaiting_snapshot' === $job['state'] && (int) $job['created'] > time() - BT_MCP_SNAPSHOT_JOB_TTL ) {
			return (int) $i;
		}
	}
	return -1;
}

/**
 * wp_restore_snapshot (dangerous).
 *
 * @param array $args nonce, entities, dry_run.
 * @return array|WP_Error
 */
function bt_mcp_handle_wp_restore_snapshot( $args ) {
	$provider = bt_mcp_snapshot_gate( 'wp_restore_snapshot' );
	if ( is_wp_error( $provider ) ) {
		return $provider;
	}
	$args    = (array) $args;
	$unknown = bt_mcp_system_reject_unknown_args( $args, array( 'nonce', 'entities', 'dry_run' ), 'wp_restore_snapshot' );
	if ( is_wp_error( $unknown ) ) {
		return $unknown;
	}
	$nonce = bt_mcp_snapshot_nonce_arg( $args );
	if ( is_wp_error( $nonce ) ) {
		return $nonce;
	}
	$features = $provider->features();
	if ( empty( $features['restore'] ) ) {
		return bt_mcp_snapshot_unavailable( 'Restoring a snapshot' );
	}
	$sets   = $provider->sets();
	$ledger = bt_mcp_snapshot_ledger();
	$state = bt_mcp_snapshot_state( $provider, $sets, $ledger, $nonce );
	if ( 'finished' !== $state ) {
		if ( null === $state ) {
			return new WP_Error( 'bt_mcp_snapshot_not_found', 'No snapshot has nonce ' . $nonce . '.', array( 'status' => 404 ) );
		}
		return new WP_Error( 'bt_mcp_snapshot_not_finished', 'Snapshot ' . $nonce . ' is ' . $state . ', not finished, so it cannot be restored.', array( 'status' => 409 ) );
	}
	$set       = $sets[ $nonce ];
	$available = array_keys( array_filter( $set['entities'] ) );
	$entities  = bt_mcp_snapshot_entities_arg( isset( $args['entities'] ) ? $args['entities'] : null, $available, $available );
	if ( is_wp_error( $entities ) ) {
		return $entities;
	}
	$files = bt_mcp_snapshot_files_local( $set, $entities );
	if ( $files['missing'] > 0 ) {
		return new WP_Error(
			'bt_mcp_snapshot_incomplete',
			'Snapshot ' . $nonce . ' is missing ' . $files['missing'] . ' archive(s) on local disk (entities: ' . implode( ', ', $files['missing_entities'] ) . '). A headless restore needs every archive local. Nothing was changed.',
			array( 'status' => 409 )
		);
	}
	$pre_entities = bt_mcp_snapshot_entities_arg( array_merge( $entities, array( 'db' ) ), array() );
	$dry_run      = bt_mcp_system_flag( $args, 'dry_run', true );
	$busy         = bt_mcp_snapshot_busy( $provider );
	$live         = bt_mcp_snapshot_live_job( $ledger, $nonce, $entities );
	$mode         = BT_MCP_Capabilities::mode();

	if ( $dry_run ) {
		$out = array(
			'dry_run'              => true,
			'provider'             => $provider->id(),
			'nonce'                => $nonce,
			'date_utc'             => bt_mcp_system_iso_utc( $set['timestamp'] ),
			'entities'             => $entities,
			'pre_restore_entities' => $pre_entities,
			'files_local'          => array(
				'files'   => $files['files'],
				'present' => $files['present'],
				'bytes'   => $files['bytes'],
			),
			'busy'                 => $busy,
			'mode'                 => $mode,
			'plan'                 => array(
				'1. Snapshot ' . implode( ', ', $pre_entities ) . ' first (the pre-restore snapshot).',
				'2. Once it is finished, schedule the restore in its own cron request.',
				'3. Maintenance mode on, restore ' . implode( ', ', $entities ) . ' (the Second Shift MCP audit table is left untouched), maintenance mode off.',
				'4. If the restore fails, restore the pre-restore snapshot automatically.',
			),
			'next_step'            => 'safe' === $mode
				? 'Send dry_run false; Safe mode will ask for approval first. Repeat the same call after the pre-restore snapshot finishes.'
				: 'Send dry_run false to start the pre-restore snapshot, then repeat the same call once it is finished.',
		);
		if ( $live >= 0 ) {
			$out['job'] = bt_mcp_snapshot_restore_public( $ledger[ $live ] );
		}
		return $out;
	}

	if ( $live >= 0 && in_array( $ledger[ $live ]['restore']['state'], array( 'scheduled', 'running' ), true ) ) {
		return array(
			'dry_run'        => false,
			'state'          => 'restore_' . $ledger[ $live ]['restore']['state'],
			'job'            => bt_mcp_snapshot_restore_public( $ledger[ $live ] ),
			'poll_with'      => 'wp_get_snapshot',
			'approval_final' => false,
		);
	}

	if ( $live < 0 ) {
		// Pin the source first: the pre-restore snapshot is a new backup and
		// the provider's retention would otherwise prune the source.
		$was_kept = $provider->protect( $nonce, true );
		if ( is_wp_error( $was_kept ) ) {
			return $was_kept;
		}
		$started = bt_mcp_snapshot_start(
			$provider,
			$pre_entities,
			'Second Shift MCP pre-restore for ' . $nonce,
			'pre_restore',
			null,
			array(
				'source_nonce' => $nonce,
				'restore'      => array(
					'source_nonce' => $nonce,
					'entities'     => $entities,
					'state'        => 'awaiting_snapshot',
					'user_id'      => (int) get_current_user_id(),
					'created'      => time(),
					'updated'      => time(),
					'detail'       => '',
					'unprotect'    => ! $was_kept,
				),
			)
		);
		if ( is_wp_error( $started ) ) {
			if ( ! $was_kept ) {
				$provider->protect( $nonce, false );
			}
			return $started;
		}
		if ( ! $started['write']['verified'] ) {
			return bt_mcp_snapshot_mismatch( $started['row']['nonce'] );
		}
		return array(
			'dry_run'              => false,
			'state'                => 'pre_restore_snapshot_started',
			'nonce'                => $nonce,
			'entities'             => $entities,
			'pre_restore_nonce'    => $started['row']['nonce'],
			'pre_restore_entities' => $pre_entities,
			'cron_kick'            => $started['row']['kick'],
			'ledger_sha256'        => $started['write']['sha256'],
			'poll_with'            => 'wp_get_snapshot',
			'next_step'            => 'Repeat this exact call once wp_get_snapshot shows the pre-restore snapshot as finished.',
			'approval_final'       => false,
		);
	}

	$row       = $ledger[ $live ];
	$pre_nonce = (string) $row['nonce'];
	$pre_state = bt_mcp_snapshot_state( $provider, $sets, $ledger, $pre_nonce );
	if ( 'finished' !== $pre_state ) {
		return new WP_Error(
			'bt_mcp_pre_restore_pending',
			'The pre-restore snapshot ' . $pre_nonce . ' is ' . ( $pre_state ? $pre_state : 'missing' ) . '. The restore waits until it is finished; repeat this call then. Nothing was changed.',
			array(
				'status'            => 409,
				'pre_restore_nonce' => $pre_nonce,
				'state'             => $pre_state,
			)
		);
	}
	$pre_set = $sets[ $pre_nonce ];
	$pre_lf  = bt_mcp_snapshot_files_local( $pre_set, $pre_entities );
	if ( ! bt_mcp_snapshot_covers( $pre_set, $pre_entities ) || $pre_lf['missing'] > 0 ) {
		return new WP_Error(
			'bt_mcp_pre_restore_incomplete',
			'The pre-restore snapshot ' . $pre_nonce . ' finished without every entity on local disk, so it cannot serve as the rollback copy. The restore is refused; run the call again to take a new pre-restore snapshot.',
			array( 'status' => 409 )
		);
	}
	if ( '' !== $busy ) {
		return bt_mcp_snapshot_busy_error( $busy );
	}

	$when      = time();
	$scheduled = wp_schedule_single_event( $when, BT_MCP_SNAPSHOT_RESTORE_HOOK, array( $pre_nonce ) );
	if ( false === $scheduled || is_wp_error( $scheduled ) ) {
		return new WP_Error( 'bt_mcp_schedule_failed', 'WordPress refused to schedule the restore event. Nothing was changed.', array( 'status' => 500 ) );
	}
	$ledger[ $live ]['restore']['state']   = 'scheduled';
	$ledger[ $live ]['restore']['updated'] = time();
	$write                                 = bt_mcp_snapshot_ledger_save( $ledger );
	if ( ! $write['verified'] ) {
		// Never let a restore run from a record that did not save.
		wp_unschedule_event( $when, BT_MCP_SNAPSHOT_RESTORE_HOOK, array( $pre_nonce ) );
		return new WP_Error( 'bt_mcp_write_mismatch', 'The restore record did not read back as written, so the restore was unscheduled. Nothing was changed.', array( 'status' => 500 ) );
	}
	$kick = bt_mcp_snapshot_kick( true );
	return array(
		'dry_run'           => false,
		'state'             => 'restore_scheduled',
		'cron_kick'         => $kick,
		'nonce'             => $nonce,
		'entities'          => $entities,
		'pre_restore_nonce' => $pre_nonce,
		'rollback'          => array(
			'automatic'         => true,
			'pre_restore_nonce' => $pre_nonce,
			'entities'          => $pre_entities,
			'how'               => 'If the restore fails, Second Shift MCP restores ' . $pre_nonce . ' automatically. To undo a restore that succeeded, run wp_restore_snapshot with nonce ' . $pre_nonce . '.',
		),
		'ledger_sha256'     => $write['sha256'],
		'verified'          => true,
		'poll_with'         => 'wp_get_snapshot',
	);
}

/**
 * Turn maintenance mode on or off (the same .maintenance file core's
 * upgrader writes; WordPress ignores it after 10 minutes).
 *
 * @param bool $on On or off.
 * @return bool
 */
function bt_mcp_snapshot_maintenance( $on ) {
	$file = ABSPATH . '.maintenance';
	if ( $on ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- runs in cron with no WP_Filesystem credentials; same file core's upgrader writes.
		return false !== file_put_contents( $file, '<?php $upgrading = ' . time() . '; ?>' );
	}
	if ( file_exists( $file ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- see above.
		return unlink( $file );
	}
	return true;
}

/**
 * BT-MCP's own options. A database restore rewrites wp_options, so these are
 * read before the restore and written back after it.
 *
 * @return string[]
 */
function bt_mcp_snapshot_kept_options() {
	return array(
		'bt_mcp_connecting_user',
		'bt_mcp_connecting_users',
		'bt_mcp_admin_user',
		'bt_mcp_app_password_uuid',
		'bt_mcp_db_version',
		'bt_mcp_upgraded_from_legacy',
		'bt_mcp_mode',
		'bt_mcp_approvals',
		'bt_mcp_yolo_ack',
		'bt_mcp_queue_expiry_hours',
		'bt_mcp_abilities_bridge',
		'bt_mcp_ability_policy',
		'bt_mcp_extra_switches',
		'bt_mcp_yolo_switches',
		'bt_mcp_yolo_backup',
		'bt_mcp_yolo_backup_used',
		'bt_mcp_last_morning_report',
		'bt_mcp_change_lock',
		BT_MCP_SNAPSHOT_LEDGER_OPTION,
		BT_MCP_SNAPSHOT_GATE_OPTION,
	);
}

/**
 * Put back the plugin's own options after a restore, by the names the
 * restore must not bring back from the backup.
 *
 * @param array $kept Option name => saved value (null deletes).
 */
function bt_mcp_snapshot_restore_kept( $kept ) {
	foreach ( (array) $kept as $name => $value ) {
		if ( null === $value ) {
			delete_option( $name );
		} else {
			update_option( $name, $value, false );
		}
	}
}

/**
 * Run one provider restore, catching anything it throws.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @param string                   $nonce    Nonce.
 * @param string[]                 $entities Entities.
 * @param string[]                 $skip     Tables to skip.
 * @return true|WP_Error
 */
function bt_mcp_snapshot_restore_once( $provider, $nonce, $entities, $skip ) {
	try {
		$result = $provider->restore( $nonce, $entities, $skip );
	} catch ( Throwable $e ) {
		$result = new WP_Error( 'bt_mcp_restore_exception', 'The restore threw ' . get_class( $e ) . '.' );
	}
	if ( true === $result ) {
		return true;
	}
	return is_wp_error( $result ) ? $result : new WP_Error( 'bt_mcp_restore_failed', 'The provider did not report success.' );
}

/**
 * Unprotect the source snapshot after a restore, catching anything the
 * provider throws so cleanup and the ledger row still finish.
 *
 * @param BT_MCP_Snapshot_Provider $provider Provider.
 * @param string                   $nonce    Source snapshot nonce.
 * @return Throwable|null
 */
function bt_mcp_snapshot_restore_unprotect( $provider, $nonce ) {
	try {
		$provider->protect( $nonce, false );
		return null;
	} catch ( Throwable $e ) {
		return $e;
	}
}

/**
 * Cron runner for BT_MCP_SNAPSHOT_RESTORE_HOOK. Always leaves an audit row
 * (an 'attempt' row first, so a fatal mid-restore still leaves a record).
 *
 * @param string $pre_nonce Nonce of the pre-restore snapshot that owns the job.
 * @return string Final state: done, rolled_back, rollback_failed or refused.
 */
function bt_mcp_snapshot_run_restore( $pre_nonce ) {
	$pre_nonce = is_string( $pre_nonce ) ? strtolower( $pre_nonce ) : '';
	$ledger    = bt_mcp_snapshot_ledger();
	$i         = preg_match( '/^[0-9a-f]{6,32}$/', $pre_nonce ) ? bt_mcp_snapshot_ledger_index( $ledger, $pre_nonce ) : -1;
	if ( $i < 0 || empty( $ledger[ $i ]['restore'] ) || 'scheduled' !== $ledger[ $i ]['restore']['state'] ) {
		BT_MCP_Audit::log( 'bt-mcp/restore-run', array( 'nonce' => $pre_nonce ), 'error', 'bt_mcp_restore_not_scheduled' );
		return 'refused';
	}
	$job        = $ledger[ $i ]['restore'];
	$source     = (string) $job['source_nonce'];
	$entities   = (array) $job['entities'];
	$pre_ents   = (array) $ledger[ $i ]['entities'];
	$audit_args = array(
		'nonce'    => $source,
		'pre'      => $pre_nonce,
		'entities' => $entities,
		'user_id'  => (int) $job['user_id'],
	);
	$attempt    = BT_MCP_Audit::begin( 'bt-mcp/restore-run', $audit_args );

	$ledger[ $i ]['restore']['state']   = 'running';
	$ledger[ $i ]['restore']['updated'] = time();
	bt_mcp_snapshot_ledger_save( $ledger );

	$kept = array();
	foreach ( bt_mcp_snapshot_kept_options() as $name ) {
		$kept[ $name ] = get_option( $name, null );
	}
	$GLOBALS['bt_mcp_restore_kept'] = $kept;

	$provider = bt_mcp_snapshot_provider();
	$skip     = array( BT_MCP_Audit::table(), BT_MCP_Undo::table(), BT_MCP_Queue::table() );
	// A fatal error or exit inside the provider's restorer ends this request
	// before the rollback and the cleanup below. Leave the site usable.
	$GLOBALS['bt_mcp_restore_running'] = $pre_nonce;
	register_shutdown_function( 'bt_mcp_snapshot_restore_shutdown', $pre_nonce, $attempt, $audit_args );
	bt_mcp_snapshot_maintenance( true );
	$result   = bt_mcp_snapshot_restore_once( $provider, $source, $entities, $skip );
	$rollback = null;
	if ( true !== $result ) {
		$rollback = bt_mcp_snapshot_restore_once( $provider, $pre_nonce, $pre_ents, $skip );
	}
	// Put our own options back before unprotecting the backup; an exception
	// there must not leave the backup's choice active.
	bt_mcp_snapshot_restore_kept( $kept );
	bt_mcp_snapshot_maintenance( false );
	$unprotect_error = null;
	if ( ! empty( $job['unprotect'] ) ) {
		$unprotect_error = bt_mcp_snapshot_restore_unprotect( $provider, $source );
	}
	unset( $GLOBALS['bt_mcp_restore_running'] );
	unset( $GLOBALS['bt_mcp_restore_kept'] );

	if ( true === $result ) {
		$state  = 'done';
		$detail = 'restored ' . implode( ',', $entities );
	} elseif ( true === $rollback ) {
		$state  = 'rolled_back';
		$detail = $result->get_error_code() . '; rolled back to ' . $pre_nonce;
	} else {
		$state  = 'rollback_failed';
		$detail = $result->get_error_code() . '; rollback ' . $rollback->get_error_code();
	}
	if ( null !== $unprotect_error ) {
		$detail .= '; backup unpin failed: ' . get_class( $unprotect_error );
	}
	$ledger = bt_mcp_snapshot_ledger();
	$i      = bt_mcp_snapshot_ledger_index( $ledger, $pre_nonce );
	$saved  = false;
	if ( $i >= 0 ) {
		$ledger[ $i ]['restore']['state']   = $state;
		$ledger[ $i ]['restore']['updated'] = time();
		$ledger[ $i ]['restore']['detail']  = substr( $detail, 0, 200 );
		$write                              = bt_mcp_snapshot_ledger_save( $ledger );
		$saved                              = $write['verified'];
	}
	BT_MCP_Audit::finish( $attempt, 'bt-mcp/restore-run', $audit_args, 'done' === $state ? 'ok' : 'error', substr( $state . ': ' . $detail . ( $saved ? '' : ' (ledger not verified)' ), 0, 255 ) );
	return $state;
}

/**
 * Shutdown guard for bt_mcp_snapshot_run_restore(). Runs only when the
 * request ended inside the restorer (fatal error or exit): maintenance off,
 * the provider's in-progress marker cleared so the next backup or restore is
 * not refused forever, and the ledger row marked interrupted with the way back.
 *
 * @param string $pre_nonce  Pre-restore snapshot nonce.
 * @param mixed  $attempt    Audit attempt handle.
 * @param array  $audit_args Audit arguments.
 */
function bt_mcp_snapshot_restore_shutdown( $pre_nonce, $attempt, $audit_args ) {
	if ( empty( $GLOBALS['bt_mcp_restore_running'] ) || $GLOBALS['bt_mcp_restore_running'] !== $pre_nonce ) {
		return;
	}
	unset( $GLOBALS['bt_mcp_restore_running'] );
	bt_mcp_snapshot_maintenance( false );
	$provider = bt_mcp_snapshot_provider();
	$provider->clear_restore();
	if ( ! empty( $GLOBALS['bt_mcp_restore_kept'] ) && is_array( $GLOBALS['bt_mcp_restore_kept'] ) ) {
		bt_mcp_snapshot_restore_kept( $GLOBALS['bt_mcp_restore_kept'] );
		unset( $GLOBALS['bt_mcp_restore_kept'] );
	}
	$err    = error_get_last();
	$detail = 'interrupted: the restorer ended the request' . ( $err ? ' (' . bt_mcp_system_plain_text( (string) $err['message'], 120 ) . ')' : '' ) . '; the site may be partly restored. Run wp_restore_snapshot with nonce ' . $pre_nonce . ' to go back.';
	$ledger = bt_mcp_snapshot_ledger();
	$i      = bt_mcp_snapshot_ledger_index( $ledger, $pre_nonce );
	if ( $i >= 0 && ! empty( $ledger[ $i ]['restore'] ) ) {
		if ( ! empty( $ledger[ $i ]['restore']['unprotect'] ) ) {
			$unprotect = bt_mcp_snapshot_restore_unprotect( $provider, (string) $ledger[ $i ]['restore']['source_nonce'] );
			if ( null !== $unprotect ) {
				$detail .= '; backup unpin failed: ' . get_class( $unprotect );
			}
		}
		$ledger[ $i ]['restore']['state']   = 'interrupted';
		$ledger[ $i ]['restore']['updated'] = time();
		$ledger[ $i ]['restore']['detail']  = substr( $detail, 0, 200 );
		bt_mcp_snapshot_ledger_save( $ledger );
	}
	BT_MCP_Audit::finish( $attempt, 'bt-mcp/restore-run', $audit_args, 'error', substr( $detail, 0, 255 ) );
}
