<?php
/**
 * BT-MCP admin: settings (connecting user pin) + preflight diagnostics +
 * audit tail. No vendor-style onboarding wizard — personal v1, one user.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Admin {

	/**
	 * Save notices held for this request's screen, so core's automatic
	 * settings_errors() print in options-head.php does not show a second copy.
	 *
	 * @var array
	 */
	private static $screen_notices = array();

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'save' ) );
		// Runs after save(): take the bt_mcp notices out of the Settings API
		// global so options-head.php prints nothing; the screen renders them.
		add_action( 'admin_init', array( __CLASS__, 'capture_notices' ), 99 );
	}

	/**
	 * Move bt_mcp settings errors out of the core global for this request.
	 */
	public static function capture_notices() {
		global $wp_settings_errors;
		if ( ! is_array( $wp_settings_errors ) ) {
			return;
		}
		foreach ( $wp_settings_errors as $i => $error ) {
			if ( isset( $error['setting'] ) && 'bt_mcp' === $error['setting'] ) {
				self::$screen_notices[] = $error;
				unset( $wp_settings_errors[ $i ] );
			}
		}
		$wp_settings_errors = array_values( $wp_settings_errors );
	}

	/**
	 * Save notices captured for this request's screen.
	 *
	 * @return array
	 */
	public static function screen_notices() {
		return self::$screen_notices;
	}

	public static function menu() {
		$count = class_exists( 'BT_MCP_Queue' ) ? BT_MCP_Queue::pending_count_for_current_user() : 0;
		$badge = $count > 0 ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '';
		add_options_page( 'Second Shift', 'Second Shift' . $badge, 'manage_options', 'bt-mcp', array( __CLASS__, 'page' ) );
	}

	/**
	 * Save the pins (Opus M-3 / C-1). Every field is validated before any
	 * option is written, so a bad submission changes nothing; every attempt,
	 * accepted or refused, leaves an audit row.
	 */
	public static function save() {
		if ( ! self::on_own_screen() ) {
			return;
		}
		if ( isset( $_POST['bt_mcp_account_add'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_account_add' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_user = isset( $_POST['bt_mcp_account_user'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_account_user'] ) ) : '';
			$uuid     = isset( $_POST['bt_mcp_account_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_account_uuid'] ) ) : '';
			$limit    = isset( $_POST['bt_mcp_account_limit'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_account_limit'] ) ) : '';
			$confirm  = ! empty( $_POST['bt_mcp_account_add_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$user_id = preg_match( '/^\d+$/', $raw_user ) ? absint( $raw_user ) : 0;
			$result  = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::add( $user_id, $uuid, $limit, $confirm ) : new WP_Error( 'bt_mcp_unavailable', 'The account list is unavailable.' );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Account NOT added:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', sprintf( __( 'Account added: user %d.', 'bt-mcp' ), (int) $result['user_id'] ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_account_remove'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_account_remove' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_user = isset( $_POST['bt_mcp_account_user'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_account_user'] ) ) : '';
			$confirm  = ! empty( $_POST['bt_mcp_account_remove_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$user_id = preg_match( '/^\d+$/', $raw_user ) ? absint( $raw_user ) : 0;
			$result  = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::remove( $user_id, $confirm ) : new WP_Error( 'bt_mcp_unavailable', 'The account list is unavailable.' );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Account NOT removed:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'Account removed.', 'bt-mcp' ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_save_admin'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_admin' );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_admin = isset( $_POST['bt_mcp_admin_user'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_admin_user'] ) ) : '';
			$result    = self::apply_admin_user( preg_match( '/^\d+$/', $raw_admin ) ? absint( $raw_admin ) : 0 );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Risky-things account NOT saved:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'Risky-things account saved.', 'bt-mcp' ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_save_look'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_look' );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$look = isset( $_POST['bt_mcp_look'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_look'] ) ) : '';
			$uid  = (int) get_current_user_id();
			if ( in_array( $look, array( 'dark', 'light', 'auto' ), true ) ) {
				update_user_meta( $uid, 'bt_mcp_look', $look );
				$ok = (string) get_user_meta( $uid, 'bt_mcp_look', true ) === $look;
				BT_MCP_Audit::log( 'bt-mcp/admin-look', array( 'user_id' => $uid ), $ok ? 'ok' : 'error', $ok ? 'look=' . $look : 'read-back mismatch' );
				add_settings_error( 'bt_mcp', 'saved', $ok ? 'Look saved.' : 'Look NOT saved: WordPress did not store it.', $ok ? 'success' : 'error' );
			} else {
				BT_MCP_Audit::log( 'bt-mcp/admin-look', array( 'user_id' => $uid ), 'denied', 'bt_mcp_bad_look' );
				add_settings_error( 'bt_mcp', 'bt_mcp_bad_look', 'Look NOT saved: choose Dark, Light or Match device.', 'error' );
			}
			return;
		}
		if ( ( isset( $_POST['bt_mcp_save_ability_policy'] ) || isset( $_POST['bt_mcp_ability_policy_all'] ) ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_ability_policy' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_choices = isset( $_POST['bt_mcp_ability_policy'] ) && is_array( $_POST['bt_mcp_ability_policy'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy'] ) : array();
			$raw_confirm = isset( $_POST['bt_mcp_ability_policy_confirm'] ) && is_array( $_POST['bt_mcp_ability_policy_confirm'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy_confirm'] ) : array();
			$raw_all     = isset( $_POST['bt_mcp_ability_policy_all'] ) && is_array( $_POST['bt_mcp_ability_policy_all'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy_all'] ) : array();
			$raw_all_ok  = isset( $_POST['bt_mcp_ability_policy_all_confirm'] ) && is_array( $_POST['bt_mcp_ability_policy_all_confirm'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy_all_confirm'] ) : array();
			$raw_shown   = isset( $_POST['bt_mcp_ability_policy_shown'] ) && is_array( $_POST['bt_mcp_ability_policy_shown'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy_shown'] ) : array();
			$raw_changed = isset( $_POST['bt_mcp_ability_policy_was_changed'] ) && is_array( $_POST['bt_mcp_ability_policy_was_changed'] ) ? wp_unslash( $_POST['bt_mcp_ability_policy_was_changed'] ) : array();
			$raw_state   = isset( $_POST['bt_mcp_ability_policy_state'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_ability_policy_state'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			if ( '' === $raw_state ) {
				add_settings_error( 'bt_mcp', 'bt_mcp_policy_stale', 'Action policy NOT saved: This page is out of date. Reload it and save again.', 'error' );
				return;
			}
			$lock = bt_mcp_ability_policy_lock_acquire();
			if ( is_wp_error( $lock ) ) {
				add_settings_error( 'bt_mcp', $lock->get_error_code(), 'Action policy NOT saved: ' . $lock->get_error_message(), 'error' );
				return;
			}
			$choices     = array();
			$confirms    = array();
			$shown       = array();
			$was_changed = array();
			$forced      = array();
			foreach ( $raw_choices as $name => $choice ) {
				$choices[ (string) $name ] = is_scalar( $choice ) ? sanitize_text_field( (string) $choice ) : '';
			}
			foreach ( $raw_confirm as $name => $value ) {
				if ( ! empty( $value ) ) {
					$confirms[ (string) $name ] = true;
				}
			}
			foreach ( $raw_shown as $name => $value ) {
				$shown[ (string) $name ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			}
			foreach ( $raw_changed as $name => $value ) {
				if ( ! empty( $value ) ) {
					$was_changed[ (string) $name ] = true;
				}
			}
			foreach ( $raw_all as $group => $choice ) {
				$group  = (string) $group;
				$choice = is_scalar( $choice ) ? sanitize_key( (string) $choice ) : '';
				if ( '' === $group || ! in_array( $choice, array( 'run', 'ask', 'block' ), true ) ) {
					continue;
				}
				foreach ( bt_mcp_ability_policy_catalog() as $name => $row ) {
					$row_group = isset( $row['plugin_slug'] ) && '' !== (string) $row['plugin_slug'] ? (string) $row['plugin_slug'] : (string) $row['namespace'];
					if ( $row_group === $group || $row['namespace'] === $group ) {
						$choices[ $name ] = $choice;
						$forced[ $name ]  = true;
						if ( ! empty( $raw_all_ok[ $group ] ) ) {
							$confirms[ $name ] = true;
						}
					}
				}
			}
			$result = self::apply_ability_policy( $choices, $confirms, $shown, $was_changed, $forced, $raw_state, $lock );
			bt_mcp_ability_policy_lock_release( $lock );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Action policy NOT saved: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', 'Action policy saved.', 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_preset_assign'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_preset_assign' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_user = isset( $_POST['bt_mcp_preset_user'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_preset_user'] ) ) : '';
			$preset   = isset( $_POST['bt_mcp_preset'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_preset'] ) ) : '';
			$confirm  = ! empty( $_POST['bt_mcp_preset_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_preset_assign( preg_match( '/^\d+$/', $raw_user ) ? absint( $raw_user ) : 0, $preset, $confirm );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Preset NOT assigned: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', 'Preset assigned: user ' . (int) $result['user_id'] . ' seats as ' . $result['preset'] . ' (seat ' . (int) $result['id'] . ').', 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_preset_revoke'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_preset_revoke' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_id  = isset( $_POST['bt_mcp_preset_seat'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_preset_seat'] ) ) : '';
			$confirm = ! empty( $_POST['bt_mcp_preset_revoke_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = BT_MCP_Presets::revoke( preg_match( '/^\d+$/', $raw_id ) ? absint( $raw_id ) : 0, $confirm );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Seat NOT revoked: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', 'Seat revoked.', 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_preset_bind'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_preset_bind' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw_id  = isset( $_POST['bt_mcp_preset_seat'] ) ? trim( (string) wp_unslash( $_POST['bt_mcp_preset_seat'] ) ) : '';
			$uuid    = isset( $_POST['bt_mcp_preset_uuid'] ) ? strtolower( trim( (string) wp_unslash( $_POST['bt_mcp_preset_uuid'] ) ) ) : '';
			$confirm = ! empty( $_POST['bt_mcp_preset_bind_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = BT_MCP_Presets::bind_app_password( preg_match( '/^\d+$/', $raw_id ) ? absint( $raw_id ) : 0, $uuid, $confirm );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Credential NOT bound: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error(
				'bt_mcp',
				'saved',
				$result['bound']
					? 'Credential bound to seat ' . (int) $result['id'] . ' with scope ' . $result['scope'] . '.'
					: 'Credential unbound from seat ' . (int) $result['id'] . '; that password is back to full access.',
				'success'
			);
			return;
		}
		if ( isset( $_POST['bt_mcp_save_bridge'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_bridge' );
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$result = self::apply_bridge( ! empty( $_POST['bt_mcp_abilities_bridge'] ) );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Abilities bridge NOT saved: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', 'Abilities bridge saved.', 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_save_yolo_switches'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_yolo_switches' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw = isset( $_POST['bt_mcp_yolo_switches'] ) && is_array( $_POST['bt_mcp_yolo_switches'] ) ? wp_unslash( $_POST['bt_mcp_yolo_switches'] ) : array();
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_yolo_switches( $raw );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'YOLO switches NOT saved:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'YOLO switches saved.', 'bt-mcp' ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_save_extra_switches'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_extra_switches' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$raw       = isset( $_POST['bt_mcp_extra_switches'] ) && is_array( $_POST['bt_mcp_extra_switches'] ) ? wp_unslash( $_POST['bt_mcp_extra_switches'] ) : array();
			$yolo_form = ! empty( $_POST['bt_mcp_extras_yolo'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$show_snippets = $yolo_form && 'yolo' === BT_MCP_Capabilities::mode();
			$show_code     = 'smart' === BT_MCP_Capabilities::mode();
			$result        = self::apply_extra_switches( $raw, ! $show_snippets, ! $show_code );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Switches NOT saved:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'Email, snippet and code switches saved.', 'bt-mcp' ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_confirm_yolo_backup'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_confirm_yolo_backup' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$backup = isset( $_POST['bt_mcp_yolo_backup'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_yolo_backup'] ) ) : '';
			$owner  = ! empty( $_POST['bt_mcp_yolo_owner_confirm'] );
			$provid = ! empty( $_POST['bt_mcp_yolo_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_yolo_backup_confirm( $backup, $owner, $provid );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Backup NOT confirmed:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'Backup confirmed for YOLO.', 'bt-mcp' ), 'success' );
			return;
		}
		if ( isset( $_POST['bt_mcp_save_mode'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'bt_mcp_save_mode' );
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
			$timing_only = ! empty( $_POST['bt_mcp_timing_only'] );
			$hours       = isset( $_POST['bt_mcp_snapshot_hours'] ) ? trim( (string) sanitize_text_field( wp_unslash( $_POST['bt_mcp_snapshot_hours'] ) ) ) : null;
			if ( null !== $hours ) {
				$window = preg_match( '/^\d+$/', $hours ) ? (string) ( (int) $hours * 60 ) : $hours;
			} else {
				$window = isset( $_POST['bt_mcp_snapshot_before_update'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_snapshot_before_update'] ) ) : (string) (int) get_option( 'bt_mcp_snapshot_before_update', 0 );
			}
			$expiry = isset( $_POST['bt_mcp_queue_expiry_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_queue_expiry_hours'] ) ) : null;
			if ( $timing_only ) {
				$result = self::apply_timing( $window, null === $expiry ? (string) BT_MCP_Queue::expiry_hours() : $expiry );
				// phpcs:enable WordPress.Security.NonceVerification.Missing
				if ( is_wp_error( $result ) ) {
					add_settings_error( 'bt_mcp', $result->get_error_code(), 'Second Shift MCP timing NOT saved: ' . $result->get_error_message(), 'error' );
					return;
				}
				add_settings_error( 'bt_mcp', 'saved', 'Second Shift MCP timing saved.', 'success' );
				return;
			}
			$mode   = isset( $_POST['bt_mcp_mode'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_mode'] ) ) : '';
			$yolo   = ! empty( $_POST['bt_mcp_yolo_confirm'] );
			$backup = isset( $_POST['bt_mcp_yolo_backup'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_yolo_backup'] ) ) : null;
			$owner  = ! empty( $_POST['bt_mcp_yolo_owner_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_mode( $mode, (int) get_option( 'bt_mcp_snapshot_before_update', 0 ), $yolo, null, $backup, $owner );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), 'Second Shift MCP mode NOT saved: ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', 'Second Shift MCP mode saved.', 'success' );
			return;
		}
		if ( ! isset( $_POST['bt_mcp_save'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'bt_mcp_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		// absint( wp_unslash() ), but only for a plain digit string: absint() would
		// silently turn "-3" into user 3 and "5abc" into user 5.
		$id_field   = static function ( $key ) {
			$raw = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			return preg_match( '/^\d+$/', $raw ) ? absint( $raw ) : 0;
		};
		$connecting = $id_field( 'bt_mcp_connecting_user' );
		$admin      = isset( $_POST['bt_mcp_admin_user'] ) ? $id_field( 'bt_mcp_admin_user' ) : $connecting;
		$uuid       = isset( $_POST['bt_mcp_app_password_uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_app_password_uuid'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = self::apply_pins( $connecting, $admin, $uuid );
		if ( is_wp_error( $result ) ) {
			add_settings_error( 'bt_mcp', $result->get_error_code(), 'Second Shift MCP settings NOT saved: ' . $result->get_error_message(), 'error' );
			return;
		}
		add_settings_error( 'bt_mcp', 'saved', 'Second Shift MCP settings saved.', 'success' );
	}

	/**
	 * Whether this request is the Second Shift settings screen. Forms on
	 * other wp-admin pages do not run the save handlers.
	 *
	 * @return bool
	 */
	private static function on_own_screen() {
		global $pagenow;
		if ( ! isset( $pagenow ) || 'options-general.php' !== (string) $pagenow ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page address only.
		if ( ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) || 'bt-mcp' !== wp_unslash( $_GET['page'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Validate the three pins together.
	 *
	 * - connecting user: an existing account (any role; Phase 1 pins a stock Editor).
	 * - admin user (dangerous tools): an existing account holding manage_options.
	 * - app-password UUID: empty (any of the connecting user's Application
	 *   Passwords) or the UUID of one Application Password that belongs to the
	 *   connecting user.
	 *
	 * @param int    $connecting Connecting user ID.
	 * @param int    $admin      Admin user ID.
	 * @param string $uuid       Application Password UUID or ''.
	 * @return array|WP_Error Normalised array( connecting, admin, uuid ).
	 */
	public static function validate_pins( $connecting, $admin, $uuid ) {
		$connecting = absint( $connecting );
		$admin      = absint( $admin );
		$uuid       = strtolower( trim( (string) $uuid ) );
		if ( $connecting <= 0 || ! get_userdata( $connecting ) ) {
			return new WP_Error( 'bt_mcp_bad_connecting_user', 'The connecting user ID is not an existing account.' );
		}
		if ( $admin <= 0 || ! get_userdata( $admin ) ) {
			return new WP_Error( 'bt_mcp_bad_admin_user', 'The admin user ID is not an existing account.' );
		}
		if ( ! user_can( $admin, 'manage_options' ) ) {
			return new WP_Error( 'bt_mcp_admin_lacks_cap', 'The admin user (dangerous tools) must hold manage_options.' );
		}
		if ( '' !== $uuid ) {
			$is_uuid = function_exists( 'wp_is_uuid' ) ? wp_is_uuid( $uuid ) : (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid );
			if ( ! $is_uuid ) {
				return new WP_Error( 'bt_mcp_bad_app_password_uuid', 'The Application Password UUID is not a UUID.' );
			}
			if ( ! class_exists( 'WP_Application_Passwords' ) || null === WP_Application_Passwords::get_user_application_password( $connecting, $uuid ) ) {
				return new WP_Error( 'bt_mcp_bad_app_password_uuid', 'That Application Password UUID does not belong to the connecting user.' );
			}
		}
		return array(
			'connecting' => $connecting,
			'admin'      => $admin,
			'uuid'       => $uuid,
		);
	}

	/**
	 * Validate, write and audit the pins. Nothing is written on refusal.
	 *
	 * @param int    $connecting Connecting user ID.
	 * @param int    $admin      Admin user ID.
	 * @param string $uuid       Application Password UUID or ''.
	 * @return true|WP_Error
	 */
	public static function apply_pins( $connecting, $admin, $uuid ) {
		$pins = self::validate_pins( $connecting, $admin, $uuid );
		$args = array( 'user_id' => absint( $connecting ) );
		if ( is_wp_error( $pins ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', $pins->get_error_code() . ' connecting=' . absint( $connecting ) . ' admin=' . absint( $admin ) );
			return $pins;
		}
		$old_connecting = (int) get_option( 'bt_mcp_connecting_user', 0 );
		$old_admin      = class_exists( 'BT_MCP_Capabilities' ) ? (int) BT_MCP_Capabilities::admin_user_id() : (int) get_option( 'bt_mcp_admin_user', 0 );
		$old_uuid       = (string) get_option( 'bt_mcp_app_password_uuid', '' );
		if ( class_exists( 'BT_MCP_Accounts' ) ) {
			// The allowed-account list is changed only by Add account and
			// Remove (confirm box, read-back, audit). This old form may keep
			// the same values, never change them.
			$stored = BT_MCP_Accounts::stored();
			$entry  = BT_MCP_Accounts::entry_for_user( $pins['connecting'] );
			$same   = $old_connecting === $pins['connecting']
				&& $old_uuid === $pins['uuid']
				&& null !== $entry
				&& (string) $entry['uuid'] === $pins['uuid']
				&& ( null === $stored || ( ! empty( $stored[0] ) && (int) $stored[0]['user_id'] === $pins['connecting'] ) );
			if ( ! $same ) {
				BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_accounts_managed_list connecting=' . absint( $connecting ) );
				return new WP_Error( 'bt_mcp_accounts_managed_list', 'The account allowed to connect is set in the allowed accounts list. Use Add account or Remove on the Advanced tab. Nothing was changed.' );
			}
		}
		if ( $old_admin !== $pins['admin'] && $old_admin > 0 && $old_admin !== (int) get_current_user_id() && get_userdata( $old_admin ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_owner_only' );
			return new WP_Error( 'bt_mcp_owner_only', 'Only the current designated admin can change who approves waiting calls. Nothing was changed.' );
		}
		update_option( 'bt_mcp_connecting_user', $pins['connecting'] );
		update_option( 'bt_mcp_admin_user', $pins['admin'] );
		if ( '' === $pins['uuid'] ) {
			delete_option( 'bt_mcp_app_password_uuid' );
		} else {
			update_option( 'bt_mcp_app_password_uuid', $pins['uuid'] );
		}
		$detail = sprintf(
			'connecting %d->%d admin %d->%d uuid %s->%s',
			$old_connecting,
			$pins['connecting'],
			$old_admin,
			$pins['admin'],
			'' === $old_uuid ? 'any' : substr( $old_uuid, 0, 8 ),
			'' === $pins['uuid'] ? 'any' : substr( $pins['uuid'], 0, 8 )
		);
		BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'ok', $detail );
		return true;
	}

	/**
	 * Validate, write and audit the one account allowed to run dangerous
	 * tools. Adding another connecting account never changes it.
	 *
	 * @param int $admin Admin user ID.
	 * @return true|WP_Error
	 */
	public static function apply_admin_user( $admin ) {
		$admin = absint( $admin );
		$args  = array( 'user_id' => $admin );
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Saving the risky-things account needs manage_options.' );
		}
		if ( $admin <= 0 || ! get_userdata( $admin ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_bad_admin_user' );
			return new WP_Error( 'bt_mcp_bad_admin_user', 'The admin user ID is not an existing account.' );
		}
		if ( ! user_can( $admin, 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_admin_lacks_cap' );
			return new WP_Error( 'bt_mcp_admin_lacks_cap', 'The admin user (dangerous tools) must hold manage_options.' );
		}
		$old = class_exists( 'BT_MCP_Capabilities' ) ? (int) BT_MCP_Capabilities::admin_user_id() : (int) get_option( 'bt_mcp_admin_user', 0 );
		if ( $old > 0 && $old !== (int) get_current_user_id() && get_userdata( $old ) ) {
			// Only the designated admin may hand over the approvals role; a
			// second administrator on the allow list cannot take it.
			BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, 'denied', 'bt_mcp_owner_only' );
			return new WP_Error( 'bt_mcp_owner_only', 'Only the current designated admin can change who approves waiting calls. Nothing was changed.' );
		}
		update_option( 'bt_mcp_admin_user', $admin );
		$ok = (int) get_option( 'bt_mcp_admin_user', 0 ) === $admin;
		BT_MCP_Audit::log( 'bt-mcp/admin-pin', $args, $ok ? 'ok' : 'error', sprintf( 'admin %d->%d%s', $old, $admin, $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The saved account did not read back as written.' );
	}

	/**
	 * Assign a preset seat from validated fields (Presets Spec D3).
	 *
	 * Thin wrapper over BT_MCP_Presets::mint() so the harness can exercise
	 * the are-you-sure path without admin nonces. The mint itself audits
	 * every attempt.
	 *
	 * @param int    $user_id User to seat.
	 * @param string $preset  Template id.
	 * @param bool   $confirm Explicit are-you-sure confirmation.
	 * @return array|WP_Error
	 */
	public static function apply_preset_assign( $user_id, $preset, $confirm ) {
		return BT_MCP_Presets::mint( (int) $user_id, (string) $preset, true === $confirm );
	}

	/**
	 * Write and audit the owner's Run / Ask / Block choices for other
	 * plugins' actions. Permission, read-back and audit are enforced here;
	 * a missing confirm for a money or email Run refuses the whole save.
	 *
	 * @param array $choices     Ability name => run, ask, block or '' (default).
	 * @param array $confirms    Ability name => true when the confirm box is ticked.
	 * @param array $shown       Ability name => choice the form showed.
	 * @param array $was_changed Ability name => true when the form showed the changed note.
	 * @param array $forced      Ability name => true when a set-all button chose it.
	 * @param string $state      Policy state the form loaded with.
	 * @return true|WP_Error
	 */
	public static function apply_ability_policy( $choices, $confirms = array(), $shown = array(), $was_changed = array(), $forced = array(), $state = '', $lock_owned = false ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-ability-policy', array(), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing other plugins\' actions needs manage_options.' );
		}
		return bt_mcp_ability_policy_apply( $choices, $confirms, $shown, $was_changed, $forced, $state, $lock_owned );
	}

	/**
	 * Write the five extra switches (customer email, snippet email,
	 * snippet files, run clean PHP/JS snippets, snippet tools off), with a
	 * read-back and an audit row.
	 *
	 * @param array $values        Submitted key => truthy.
	 * @param bool  $keep_snippets Keep the stored snippet switches (they were not shown on the form).
	 * @param bool  $keep_code     Keep the stored PHP/JS switch (not shown outside Smart).
	 * @return true|WP_Error
	 */
	public static function apply_extra_switches( $values, $keep_snippets = false, $keep_code = false ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-extra-switches', array(), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing these switches needs manage_options.' );
		}
		$values = is_array( $values ) ? $values : array();
		if ( $keep_snippets || $keep_code ) {
			$old = BT_MCP_Mail_File_Switches::all();
			if ( $keep_snippets ) {
				foreach ( array( 'snippet_email', 'snippet_files' ) as $key ) {
					$values[ $key ] = ! empty( $old[ $key ] ) ? '1' : '0';
				}
			}
			if ( $keep_code ) {
				$values['run_php_js'] = ! empty( $old['run_php_js'] ) ? '1' : '0';
			}
		}
		$next = BT_MCP_Mail_File_Switches::normalize( $values );
		update_option( BT_MCP_Mail_File_Switches::OPTION, $next, false );
		$ok = get_option( BT_MCP_Mail_File_Switches::OPTION, null ) === $next;
		$on = array_keys( array_filter( $next, static function ( $v ) {
			return '1' === $v;
		} ) );
		BT_MCP_Audit::log(
			'bt-mcp/admin-extra-switches',
			array( 'enabled' => $on ),
			$ok ? 'ok' : 'error',
			$ok ? 'switches ' . ( $on ? implode( ',', $on ) : 'none' ) . ' on' : 'read-back mismatch'
		);
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The switches did not read back as written.' );
	}

	/**
	 * Write the eight YOLO group switches, with a read-back and an audit row.
	 *
	 * @param array $values Submitted key => truthy.
	 * @return true|WP_Error
	 */
	public static function apply_yolo_switches( $values ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-yolo-switches', array(), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing YOLO switches needs manage_options.' );
		}
		$old  = BT_MCP_Yolo_Switches::all();
		$next = BT_MCP_Yolo_Switches::normalize( $values );
		update_option( BT_MCP_Yolo_Switches::OPTION, $next, false );
		$ok      = get_option( BT_MCP_Yolo_Switches::OPTION, null ) === $next;
		$on      = array();
		$off     = array();
		$changed = array();
		foreach ( $next as $key => $value ) {
			if ( '1' === $value ) {
				$on[] = $key;
			} else {
				$off[] = $key;
			}
			if ( ( '1' === $value ) !== ! empty( $old[ $key ] ) ) {
				$changed[] = $key . '=' . ( '1' === $value ? 'on' : 'off' );
			}
		}
		BT_MCP_Audit::log(
			'bt-mcp/admin-yolo-switches',
			array( 'on' => $on, 'off' => $off ),
			$ok ? 'ok' : 'error',
			$ok ? ( $changed ? 'changed ' . implode( ',', $changed ) : 'no change' ) : 'read-back mismatch'
		);
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The YOLO switches did not read back as written.' );
	}

	/**
	 * Write and audit the Abilities bridge kill switch (option
	 * bt_mcp_abilities_bridge, '1' on / '0' off; missing means on). Read back
	 * before it reports success.
	 *
	 * @param bool $on Bridge on.
	 * @return true|WP_Error
	 */
	public static function apply_bridge( $on ) {
		$value = $on ? '1' : '0';
		$old   = (string) get_option( 'bt_mcp_abilities_bridge', '1' );
		update_option( 'bt_mcp_abilities_bridge', $value, false );
		$ok = (string) get_option( 'bt_mcp_abilities_bridge', '' ) === $value;
		BT_MCP_Audit::log( 'bt-mcp/admin-bridge', array( 'key' => 'bt_mcp_abilities_bridge' ), $ok ? 'ok' : 'error', sprintf( 'abilities bridge %s->%s%s', $old, $value, $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The bridge switch did not read back as written.' );
	}

	/**
	 * Whether a full-snapshot backup provider (UpdraftPlus) is active now.
	 *
	 * @return bool
	 */
	public static function yolo_backup_provider_active() {
		$provider = class_exists( 'BT_MCP_Yolo_Night' ) ? BT_MCP_Yolo_Night::provider() : null;
		if ( ! $provider && defined( 'BT_MCP_DIR' ) && file_exists( BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php' ) ) {
			require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php';
			$provider = function_exists( 'bt_mcp_snapshot_provider' ) ? bt_mcp_snapshot_provider() : null;
		}
		if ( ! $provider ) {
			return false;
		}
		$features = $provider->features();
		return ! empty( $features['full_snapshots'] );
	}

	/**
	 * Validate the backup choice for YOLO: 'provider' when UpdraftPlus is
	 * active, or 'owner_confirmed' with the second confirm box when it is not.
	 *
	 * @param string $backup        Submitted choice.
	 * @param bool   $owner_confirm Second confirm box ticked.
	 * @param bool   $provider_ok   Confirm box ticked with a backup plugin.
	 * @return string|WP_Error
	 */
	private static function validate_yolo_backup( $backup, $owner_confirm, $provider_ok = true ) {
		$has_provider = self::yolo_backup_provider_active();
		if ( null === $backup || '' === $backup ) {
			$backup = $has_provider ? 'provider' : '';
		}
		if ( 'provider' === $backup ) {
			if ( ! $has_provider ) {
				return new WP_Error( 'bt_mcp_yolo_backup_unavailable', __( 'UpdraftPlus is not active, so YOLO cannot use it for the nightly backup. Install UpdraftPlus, or confirm you have a full backup from your web host.', 'bt-mcp' ) );
			}
			if ( true !== $provider_ok ) {
				return new WP_Error( 'bt_mcp_yolo_confirm', __( 'YOLO needs the confirm box: destructive calls run without approval. Before-state and audit stay on.', 'bt-mcp' ) );
			}
			return 'provider';
		}
		if ( 'owner_confirmed' === $backup ) {
			if ( true !== $owner_confirm ) {
				return new WP_Error( 'bt_mcp_yolo_backup_confirm', __( 'Tick "I have a backup, and I understand some changes can\'t be undone." WordPress\'s own export is not a full backup.', 'bt-mcp' ) );
			}
			return 'owner_confirmed';
		}
		return new WP_Error( 'bt_mcp_yolo_backup_choice', __( 'YOLO needs a backup choice: install UpdraftPlus, or confirm you have a full backup from your web host.', 'bt-mcp' ) );
	}

	/**
	 * Print the YOLO backup choice fields, shared by the mode form and the
	 * locked-mode confirm form.
	 *
	 * @param bool $has_backup  A full-snapshot backup provider is active.
	 * @param bool $locked      The mode form is pinned by BT_MCP_MODE.
	 * @param bool $confirm_form True inside the separate confirm-backup form.
	 */
	public static function yolo_backup_fields( $has_backup, $locked, $confirm_form = false ) {
		if ( $has_backup ) {
			echo '<input type="hidden" name="bt_mcp_yolo_backup" value="provider" />';
			$label = $confirm_form
				? __( 'Use UpdraftPlus for the nightly backup before risky changes.', 'bt-mcp' )
				: __( 'Destructive calls run without approval. Before-state and audit stay on.', 'bt-mcp' );
			printf(
				'<p><label><input type="checkbox" name="bt_mcp_yolo_confirm" value="1" %s /> %s</label></p>',
				$locked ? 'disabled="disabled"' : '',
				esc_html( $label )
			);
			return;
		}
		printf(
			'<p><a class="button button-primary" href="%s">%s</a></p>',
			esc_url( admin_url( 'plugin-install.php?s=updraftplus&tab=search&type=term' ) ),
			esc_html__( 'Install UpdraftPlus', 'bt-mcp' )
		);
		if ( ! $confirm_form ) {
			echo '<p>' . esc_html__( 'No backup plugin is active. Install UpdraftPlus, or below, continue without it.', 'bt-mcp' ) . '</p>';
		}
		echo '<p>' . esc_html__( "Before continuing without a backup plugin: make a full backup of your site's files and database from your web host. WordPress's own export is not a full backup.", 'bt-mcp' ) . '</p>';
		if ( ! $confirm_form ) {
			printf(
				'<p><label><input type="checkbox" name="bt_mcp_yolo_confirm" value="1" %s /> %s</label></p>',
				$locked ? 'disabled="disabled"' : '',
				esc_html__( 'Destructive calls run without approval. Before-state and audit stay on.', 'bt-mcp' )
			);
		}
		echo '<input type="hidden" name="bt_mcp_yolo_backup" value="owner_confirmed" />';
		printf(
			'<p><label><input type="checkbox" name="bt_mcp_yolo_owner_confirm" value="1" %s /> %s</label></p>',
			$locked ? 'disabled="disabled"' : '',
			esc_html__( "Continue without it: I have a backup, and I understand some changes can't be undone.", 'bt-mcp' )
		);
	}

	/**
	 * Validate, write and audit the mode (Safe / Smart (default) / YOLO opt-in),
	 * the before-update snapshot window and the queue expiry. YOLO needs the
	 * confirm box plus a backup choice (provider or owner_confirmed) and writes
	 * the ack (user id, time, backup); leaving YOLO clears it. Nothing is
	 * written on refusal; every attempt leaves an audit row.
	 *
	 * @param string     $mode          'safe', 'smart' or 'yolo'.
	 * @param string|int $window        Minutes, 0-1440 (0 = gate off; Smart then uses 1440).
	 * @param bool       $yolo_confirm  The YOLO confirm box.
	 * @param string|int $expiry        Queue expiry hours, 12-168 (null = unchanged).
	 * @param string|null $backup       'provider', 'owner_confirmed' or null.
	 * @param bool       $owner_confirm The second confirm box when no backup plugin.
	 * @return true|WP_Error
	 */
	public static function apply_mode( $mode, $window, $yolo_confirm = false, $expiry = null, $backup = null, $owner_confirm = false ) {
		$mode   = strtolower( trim( (string) $mode ) );
		$window = trim( (string) $window );
		$args   = array( 'key' => 'bt_mcp_mode' );
		$expiry = null === $expiry ? null : trim( (string) $expiry );
		if ( BT_MCP_Capabilities::mode_locked() ) {
			$error = new WP_Error( 'bt_mcp_mode_locked', 'The mode is pinned by the BT_MCP_MODE constant in wp-config.php.' );
		} elseif ( ! in_array( $mode, array( 'safe', 'smart', 'yolo' ), true ) ) {
			$error = new WP_Error( 'bt_mcp_bad_mode', 'Mode must be safe, smart or yolo.' );
		} elseif ( 'yolo' === $mode && true !== $yolo_confirm ) {
			$error = new WP_Error( 'bt_mcp_yolo_confirm', 'YOLO needs the confirm box: destructive calls run without approval. Before-state and audit stay on.' );
		} elseif ( ! preg_match( '/^\d{1,4}$/', $window ) || (int) $window > 1440 ) {
			$error = new WP_Error( 'bt_mcp_bad_window', 'The before-update snapshot window must be 0-1440 minutes.' );
		} elseif ( null !== $expiry && ( ! preg_match( '/^\d{1,3}$/', $expiry ) || (int) $expiry < BT_MCP_Queue::MIN_HOURS || (int) $expiry > BT_MCP_Queue::MAX_HOURS ) ) {
			$error = new WP_Error( 'bt_mcp_bad_expiry', 'Queue expiry must be 12-168 hours.' );
		}
		if ( ! isset( $error ) && 'yolo' === $mode ) {
			$choice = self::validate_yolo_backup( $backup, true === $owner_confirm, true === $yolo_confirm );
			if ( is_wp_error( $choice ) ) {
				$error = $choice;
			} else {
				$backup = $choice;
			}
		}
		if ( isset( $error ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-mode', $args, 'denied', $error->get_error_code() );
			return $error;
		}
		$old_mode   = BT_MCP_Capabilities::mode();
		$old_window = (int) get_option( 'bt_mcp_snapshot_before_update', 0 );
		$ack        = array();
		if ( 'yolo' === $mode ) {
			$ack = array(
				'user_id' => (int) get_current_user_id(),
				'time'    => time(),
				'backup'  => $backup,
			);
			update_option( 'bt_mcp_yolo_ack', $ack, false );
		} else {
			delete_option( 'bt_mcp_yolo_ack' );
		}
		update_option( 'bt_mcp_mode', $mode );
		update_option( 'bt_mcp_snapshot_before_update', (int) $window );
		if ( null !== $expiry ) {
			update_option( BT_MCP_Queue::EXPIRY_OPTION, (int) $expiry, false );
		}
		$ok = get_option( 'bt_mcp_mode' ) === $mode
			&& (int) get_option( 'bt_mcp_snapshot_before_update' ) === (int) $window
			&& ( null === $expiry || (int) get_option( BT_MCP_Queue::EXPIRY_OPTION ) === (int) $expiry )
			&& ( 'yolo' === $mode ? get_option( 'bt_mcp_yolo_ack' ) === $ack : false === get_option( 'bt_mcp_yolo_ack', false ) )
			&& BT_MCP_Capabilities::mode() === $mode;
		BT_MCP_Audit::log( 'bt-mcp/admin-mode', $args, $ok ? 'ok' : 'error', sprintf( 'mode %s->%s window %d->%d%s', $old_mode, $mode, $old_window, (int) $window, $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The saved mode did not read back as written.' );
	}

	/**
	 * Save only the backup window and approval expiry, leaving mode and
	 * its YOLO acknowledgment untouched.
	 *
	 * @param string|int $window Minutes, 0-1440.
	 * @param string|int $expiry Queue expiry hours, 12-168.
	 * @return true|WP_Error
	 */
	public static function apply_timing( $window, $expiry ) {
		$args   = array( 'key' => 'bt_mcp_snapshot_before_update' );
		$window = trim( (string) $window );
		$expiry = trim( (string) $expiry );
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-timing', $args, 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Saving timing needs manage_options.' );
		}
		if ( ! preg_match( '/^\d{1,4}$/', $window ) || (int) $window > 1440 ) {
			$error = new WP_Error( 'bt_mcp_bad_window', 'The before-update snapshot window must be 0-1440 minutes.' );
		} elseif ( ! preg_match( '/^\d{1,3}$/', $expiry ) || (int) $expiry < BT_MCP_Queue::MIN_HOURS || (int) $expiry > BT_MCP_Queue::MAX_HOURS ) {
			$error = new WP_Error( 'bt_mcp_bad_expiry', 'Queue expiry must be 12-168 hours.' );
		}
		if ( isset( $error ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-timing', $args, 'denied', $error->get_error_code() );
			return $error;
		}
		$old_window = (int) get_option( 'bt_mcp_snapshot_before_update', 0 );
		$old_expiry = (int) BT_MCP_Queue::expiry_hours();
		update_option( 'bt_mcp_snapshot_before_update', (int) $window );
		update_option( BT_MCP_Queue::EXPIRY_OPTION, (int) $expiry, false );
		$ok = (int) get_option( 'bt_mcp_snapshot_before_update', 0 ) === (int) $window
			&& (int) BT_MCP_Queue::expiry_hours() === (int) $expiry;
		BT_MCP_Audit::log( 'bt-mcp/admin-timing', $args, $ok ? 'ok' : 'error', sprintf( 'window %d->%d expiry %d->%d%s', $old_window, (int) $window, $old_expiry, (int) $expiry, $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The timing did not read back as written.' );
	}

	/**
	 * Confirm a backup for YOLO while the mode is pinned by BT_MCP_MODE (or
	 * already on). Same permission check, read-back and audit row as the mode
	 * form; offers the same two choices: a backup provider, or the owner's
	 * own full backup from the web host.
	 *
	 * @param string $backup         'provider', 'owner_confirmed' or ''.
	 * @param bool   $owner_confirm  Second confirm box when no backup plugin.
	 * @param bool   $provider_confirm Confirm box when a backup plugin is active.
	 * @return true|WP_Error
	 */
	public static function apply_yolo_backup_confirm( $backup, $owner_confirm = false, $provider_confirm = true ) {
		$args = array( 'key' => 'bt_mcp_yolo_ack' );
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-yolo-ack', $args, 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', __( 'Confirming a backup for YOLO needs manage_options.', 'bt-mcp' ) );
		}
		if ( 'yolo' !== BT_MCP_Capabilities::mode() ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-yolo-ack', $args, 'denied', 'bt_mcp_not_yolo' );
			return new WP_Error( 'bt_mcp_not_yolo', __( 'Backup confirmation is for YOLO mode only.', 'bt-mcp' ) );
		}
		$choice = self::validate_yolo_backup( $backup, true === $owner_confirm, true === $provider_confirm );
		if ( is_wp_error( $choice ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-yolo-ack', $args, 'denied', $choice->get_error_code() );
			return $choice;
		}
		$old = BT_MCP_Yolo_Night::backup_ack();
		$ack = array(
			'user_id' => (int) get_current_user_id(),
			'time'    => time(),
			'backup'  => $choice,
		);
		update_option( 'bt_mcp_yolo_ack', $ack, false );
		$ok = get_option( 'bt_mcp_yolo_ack', null ) === $ack;
		BT_MCP_Audit::log( 'bt-mcp/admin-yolo-ack', $args, $ok ? 'ok' : 'error', sprintf( 'backup %s->%s%s', '' === $old ? 'none' : $old, $choice, $ok ? '' : ' read-back mismatch' ) );
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', __( 'The backup confirmation did not read back as written.', 'bt-mcp' ) );
	}

	/**
	 * Snapshot provider card: what is active, and a quiet recommendation when
	 * no full-snapshot provider is present. Never a notice, never a nag.
	 *
	 * @return array title, body (plain text).
	 */
	public static function snapshot_card() {
		if ( ! function_exists( 'bt_mcp_snapshot_provider' ) ) {
			require_once BT_MCP_DIR . 'includes/tools/class-bt-mcp-handlers-snapshots.php';
		}
		$provider = bt_mcp_snapshot_provider();
		$features = $provider->features();
		if ( ! empty( $features['full_snapshots'] ) ) {
			return array(
				'title' => 'Snapshots: ' . $provider->id(),
				'body'  => 'Full-site snapshots are available: wp_list_snapshots, wp_get_snapshot, wp_create_snapshot and wp_restore_snapshot (headless, with a pre-restore snapshot and automatic rollback).',
			);
		}
		return array(
			'title' => 'Snapshots: recommended',
			'body'  => 'Updates already work: WordPress keeps its own rollback copy of a plugin or theme while updating it. For full-site snapshots and one-call restore, install UpdraftPlus (free); Second Shift MCP detects it automatically.',
		);
	}

	/**
	 * Preflight checks (Royal Authorization_Header_Notice idiom, Easy
	 * diagnostics idiom): auth-header passthrough, adapter presence,
	 * well-known conflicts, Abilities API.
	 *
	 * @return array Label => array( ok bool, note string ).
	 */
	public static function preflight() {
		$checks = array();

		$auth = '';
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			$auth = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		} elseif ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		} elseif ( function_exists( 'apache_request_headers' ) ) {
			$h = apache_request_headers();
			foreach ( $h as $k => $v ) {
				if ( 'authorization' === strtolower( (string) $k ) ) {
					$auth = sanitize_text_field( (string) $v );
					break;
				}
			}
		}
		$checks['auth_header'] = array(
			// An admin page load carries no Authorization header, so the
			// check can only confirm it when one reaches PHP.
			'ok'   => '' !== $auth ? true : null,
			'note' => '' !== $auth ? 'Authorization header reaches PHP.' : 'No Authorization header on this admin request; test a connection with an Application Password to confirm the server passes it through.',
		);

		$checks['adapter'] = array(
			'ok'   => class_exists( 'WP\\MCP\\Core\\McpAdapter' ),
			'note' => class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ? 'mcp-adapter present.' : 'mcp-adapter NOT active — no server, so Second Shift MCP is unreachable (abilities are registered but not public).',
		);
		$checks['abilities'] = array(
			'ok'   => function_exists( 'wp_register_ability' ),
			'note' => function_exists( 'wp_register_ability' ) ? 'Abilities API present.' : 'wp_register_ability() missing — upgrade WordPress.',
		);

		// Real conflict only: another rewrite rule or another MCP server claims
		// our own /wp-json/bt-mcp/mcp address. MCP Adapter's .well-known OAuth
		// discovery routes are expected and are not a conflict.
		$conflict = false;
		global $wp_rewrite;
		if ( $wp_rewrite instanceof WP_Rewrite ) {
			foreach ( (array) $wp_rewrite->extra_rules_top as $rule => $target ) {
				if ( false !== strpos( (string) $rule, 'bt-mcp/mcp' ) || false !== strpos( (string) $rule, 'bt-mcp\\/mcp' ) ) {
					$conflict = true;
					break;
				}
			}
		}
		if ( ! $conflict && class_exists( 'WP\\MCP\\Core\\McpAdapter' ) && method_exists( 'WP\\MCP\\Core\\McpAdapter', 'instance' ) ) {
			$adapter = WP\MCP\Core\McpAdapter::instance();
			if ( is_object( $adapter ) && method_exists( $adapter, 'get_servers' ) ) {
				foreach ( (array) $adapter->get_servers() as $server_id => $server ) {
					if ( BT_MCP_Server::SERVER_ID === $server_id || ! is_object( $server ) ) {
						continue;
					}
					if ( method_exists( $server, 'get_server_route_namespace' ) && method_exists( $server, 'get_server_route' )
						&& BT_MCP_Server::ROUTE_NAMESPACE === (string) $server->get_server_route_namespace()
						&& BT_MCP_Server::ROUTE === (string) $server->get_server_route() ) {
						$conflict = true;
						break;
					}
				}
			}
		}
		$checks['well_known'] = array(
			'ok'   => ! $conflict,
			'note' => $conflict ? 'Another plugin or MCP server claims /wp-json/bt-mcp/mcp. Second Shift and the MCP Adapter must stay on; turn off whatever else claims that address.' : 'Nothing else claims /wp-json/bt-mcp/mcp.',
		);

		$accounts = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::all() : array();
		$names    = array();
		foreach ( $accounts as $entry ) {
			$names[] = class_exists( 'BT_MCP_Accounts' ) && method_exists( 'BT_MCP_Accounts', 'user_label' )
				? BT_MCP_Accounts::user_label( isset( $entry['user_id'] ) ? (int) $entry['user_id'] : 0 )
				: 'user #' . ( isset( $entry['user_id'] ) ? (int) $entry['user_id'] : 0 );
		}
		$checks['connecting_user'] = array(
			'ok'   => ! empty( $accounts ),
			'note' => ! empty( $accounts ) ? 'Allowed account(s): ' . implode( ', ', $names ) . '.' : 'No account is allowed to connect — add one below.',
		);
		$checks['app_password_pin'] = array(
			'ok'   => true,
			'note' => 'Each allowed account may pin one Application Password id or accept any of its passwords. Cookie sessions and OAuth tokens are always refused.',
		);

		// M-2: the server must exist on its own route. rest_get_server()
		// fires rest_api_init, which runs mcp_adapter_init and our create_server().
		$route_ok = false;
		if ( function_exists( 'rest_get_server' ) ) {
			$routes   = rest_get_server()->get_routes();
			$route_ok = isset( $routes[ '/' . BT_MCP_Server::ROUTE_NAMESPACE . '/' . BT_MCP_Server::ROUTE ] );
		}
		$status               = BT_MCP_Server::server_status();
		$checks['own_server'] = array(
			'ok'   => $route_ok,
			'note' => $route_ok ? 'Route /wp-json/bt-mcp/mcp is registered.' : 'Route /wp-json/bt-mcp/mcp is NOT registered (create_server: ' . ( is_string( $status ) ? $status : 'not run' ) . ').',
		);
		return $checks;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap bt-mcp-wrap">';
		BT_MCP_Admin_Screen::render();
		echo '</div>';
	}
}
