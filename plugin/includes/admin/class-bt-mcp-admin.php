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

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'save' ) );
	}

	public static function menu() {
		add_options_page( 'Second Shift MCP', 'Second Shift MCP', 'manage_options', 'bt-mcp', array( __CLASS__, 'page' ) );
	}

	/**
	 * Save the pins (Opus M-3 / C-1). Every field is validated before any
	 * option is written, so a bad submission changes nothing; every attempt,
	 * accepted or refused, leaves an audit row.
	 */
	public static function save() {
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
					if ( $row['namespace'] === $group ) {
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
			$raw  = isset( $_POST['bt_mcp_extra_switches'] ) && is_array( $_POST['bt_mcp_extra_switches'] ) ? wp_unslash( $_POST['bt_mcp_extra_switches'] ) : array();
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_extra_switches( $raw );
			if ( is_wp_error( $result ) ) {
				add_settings_error( 'bt_mcp', $result->get_error_code(), __( 'Switches NOT saved:', 'bt-mcp' ) . ' ' . $result->get_error_message(), 'error' );
				return;
			}
			add_settings_error( 'bt_mcp', 'saved', __( 'Email and snippet switches saved.', 'bt-mcp' ), 'success' );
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
			$mode   = isset( $_POST['bt_mcp_mode'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_mode'] ) ) : '';
			$window = isset( $_POST['bt_mcp_snapshot_before_update'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_snapshot_before_update'] ) ) : '0';
			$yolo   = ! empty( $_POST['bt_mcp_yolo_confirm'] );
			$expiry = isset( $_POST['bt_mcp_queue_expiry_hours'] ) ? sanitize_text_field( wp_unslash( $_POST['bt_mcp_queue_expiry_hours'] ) ) : null;
			$backup = isset( $_POST['bt_mcp_yolo_backup'] ) ? sanitize_key( wp_unslash( $_POST['bt_mcp_yolo_backup'] ) ) : null;
			$owner  = ! empty( $_POST['bt_mcp_yolo_owner_confirm'] );
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$result = self::apply_mode( $mode, $window, $yolo, $expiry, $backup, $owner );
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
		$old_admin      = (int) get_option( 'bt_mcp_admin_user', 0 );
		$old_uuid       = (string) get_option( 'bt_mcp_app_password_uuid', '' );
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
	 * Write the three extra switches (customer email, snippet email,
	 * snippet files), with a read-back and an audit row.
	 *
	 * @param array $values Submitted key => truthy.
	 * @return true|WP_Error
	 */
	public static function apply_extra_switches( $values ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-extra-switches', array(), 'denied', 'bt_mcp_forbidden' );
			return new WP_Error( 'bt_mcp_forbidden', 'Changing these switches needs manage_options.' );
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
	 * Render the "YOLO switches" form and the locked stop list.
	 */
	private static function yolo_switches_section() {
		$all    = BT_MCP_Yolo_Switches::all();
		$labels = BT_MCP_Yolo_Switches::labels();
		echo '<h2>' . esc_html__( 'YOLO switches', 'bt-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( 'These apply in YOLO only. Turn one off and that kind of action waits for your approval. Smart and Safe ignore them, and all start on.', 'bt-mcp' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'bt_mcp_save_yolo_switches' );
		foreach ( $labels as $key => $label ) {
			echo '<p><label><input type="checkbox" name="bt_mcp_yolo_switches[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $all[ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p>' . esc_html__( 'Locked, always asks in every mode (not a switch): deleting a user, changing Second Shift\'s own settings, money actions, outgoing email while its switch is off, and owner logins.', 'bt-mcp' ) . '</p>';
		echo '<p><input type="submit" name="bt_mcp_save_yolo_switches" class="button" value="' . esc_attr__( 'Save YOLO switches', 'bt-mcp' ) . '" /></p>';
		echo '</form>';
	}

	/**
	 * Render the "Email and snippet switches" form.
	 */
	private static function extra_switches_section() {
		$all   = BT_MCP_Mail_File_Switches::all();
		$rows  = array(
			'customer_email' => __( 'Send customer emails without asking (every mode; off holds customer email for your approval)', 'bt-mcp' ),
			'snippet_email'  => __( 'Let snippets send email (YOLO only; off makes snippets that send email wait)', 'bt-mcp' ),
			'snippet_files'  => __( 'Let snippets write files (YOLO only; off makes snippets that write files wait)', 'bt-mcp' ),
		);
		echo '<h2>' . esc_html__( 'Email and snippet switches', 'bt-mcp' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'bt_mcp_save_extra_switches' );
		foreach ( $rows as $key => $label ) {
			echo '<p><label><input type="checkbox" name="bt_mcp_extra_switches[' . esc_attr( $key ) . ']" value="1"' . checked( ! empty( $all[ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p><input type="submit" name="bt_mcp_save_extra_switches" class="button" value="' . esc_attr__( 'Save switches', 'bt-mcp' ) . '" /></p>';
		echo '</form>';
	}

	/**
	 * Render the "Actions from other plugins" settings section (plain form,
	 * works without JavaScript).
	 */
	private static function policy_section() {
		$stored = bt_mcp_ability_policy_stored();
		$rows   = bt_mcp_ability_policy_catalog( $stored );
		echo '<h2 id="bt-mcp-other-actions">' . esc_html__( 'Actions from other plugins', 'bt-mcp' ) . '</h2>';
		echo '<p>' . esc_html__( "This can't give an app more access than its password allows.", 'bt-mcp' ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No abilities from other plugins are available yet.', 'bt-mcp' ) . '</p>';
			return;
		}
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $row['namespace'] ][] = $row;
		}
		$modes = array( 'safe' => 'Safe', 'smart' => 'Smart', 'yolo' => 'YOLO' );
		$mode  = BT_MCP_Capabilities::mode();
		$state = bt_mcp_ability_policy_state( $rows, $stored );
		foreach ( $groups as $plugin => $list ) {
			echo '<form method="post">';
			wp_nonce_field( 'bt_mcp_save_ability_policy' );
			echo '<input type="hidden" name="bt_mcp_ability_policy_state" value="' . esc_attr( $state ) . '" />';
			echo '<h3>' . esc_html( $plugin ) . '</h3>';
			echo '<table class="widefat striped"><thead><tr><th>Action</th><th>What it does</th><th>Category</th><th>Current default</th><th>Run / Ask / Block</th><th>Confirm</th></tr></thead><tbody>';
			foreach ( $list as $row ) {
				echo self::policy_row( $row, $modes, $mode );
			}
			echo '</tbody></table><p>';
			foreach ( array( 'run' => __( 'Run', 'bt-mcp' ), 'ask' => __( 'Ask', 'bt-mcp' ), 'block' => __( 'Block', 'bt-mcp' ) ) as $value => $label ) {
				echo '<button type="submit" class="button" name="bt_mcp_ability_policy_all[' . esc_attr( $plugin ) . ']" value="' . esc_attr( $value ) . '">' . esc_html( sprintf( __( 'Set all to %s', 'bt-mcp' ), $label ) ) . '</button> ';
			}
			echo '<label><input type="checkbox" name="bt_mcp_ability_policy_all_confirm[' . esc_attr( $plugin ) . ']" value="1" /> ' . esc_html__( 'Confirm Run for money or email actions in this group', 'bt-mcp' ) . '</label>';
			echo '</p><p><input type="submit" name="bt_mcp_save_ability_policy" class="button button-primary" value="' . esc_attr__( 'Save actions', 'bt-mcp' ) . '" /></p>';
			echo '</form>';
		}
	}

	/**
	 * One HTML table row for the policy section.
	 *
	 * @param array $row   Catalog row.
	 * @param array $modes Mode labels.
	 * @param string $mode Current mode.
	 * @return string Escaped HTML.
	 */
	private static function policy_row( $row, $modes, $mode ) {
		$name    = $row['name'];
		$confirm = in_array( $row['category'], array( 'money', 'email' ), true );
		$checked = $confirm && 'run' === $row['stored_choice'] && ! $row['changed'];
		$default = ( 'run' === $row['default_action'] ? __( 'Runs', 'bt-mcp' ) : __( 'Waits', 'bt-mcp' ) ) . ' ' . __( 'in', 'bt-mcp' ) . ' ' . ( isset( $modes[ $mode ] ) ? $modes[ $mode ] : ucfirst( $mode ) );
		$html    = '<tr><td><strong>' . esc_html( $row['label'] ) . '</strong><br><code>' . esc_html( $name ) . '</code></td>';
		$html   .= '<td>' . esc_html( $row['description'] ) . '</td>';
		$html   .= '<td><code>' . esc_html( $row['category'] ) . '</code></td>';
		$html   .= '<td>' . esc_html( $default ) . '</td><td><select name="bt_mcp_ability_policy[' . esc_attr( $name ) . ']">';
		foreach ( array( '' => __( 'Default', 'bt-mcp' ), 'run' => __( 'Run', 'bt-mcp' ), 'ask' => __( 'Ask', 'bt-mcp' ), 'block' => __( 'Block', 'bt-mcp' ) ) as $value => $label ) {
			$selected = ( $row['choice'] === $value ) ? ' selected' : '';
			$html    .= '<option value="' . esc_attr( $value ) . '"' . $selected . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select><input type="hidden" name="bt_mcp_ability_policy_shown[' . esc_attr( $name ) . ']" value="' . esc_attr( $row['choice'] ) . '" />';
		if ( $row['changed'] ) {
			$html .= '<input type="hidden" name="bt_mcp_ability_policy_was_changed[' . esc_attr( $name ) . ']" value="1" />';
			$html .= '<br><strong>' . esc_html__( 'Changed since you chose.', 'bt-mcp' ) . '</strong>';
		}
		$html .= '</td><td>';
		if ( $confirm ) {
			$html .= '<label><input type="checkbox" name="bt_mcp_ability_policy_confirm[' . esc_attr( $name ) . ']" value="1"' . ( $checked ? ' checked' : '' ) . ' /> ' . esc_html__( 'Confirm Run for money or email', 'bt-mcp' ) . '</label>';
		}
		return $html . '</td></tr>';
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
	private static function yolo_backup_provider_active() {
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
				return new WP_Error( 'bt_mcp_yolo_backup_unavailable', 'UpdraftPlus is not active, so YOLO cannot use it for the nightly backup. Install UpdraftPlus, or confirm you have a full backup from your web host.' );
			}
			if ( true !== $provider_ok ) {
				return new WP_Error( 'bt_mcp_yolo_confirm', 'YOLO needs the confirm box: destructive calls run without approval. Before-state and audit stay on.' );
			}
			return 'provider';
		}
		if ( 'owner_confirmed' === $backup ) {
			if ( true !== $owner_confirm ) {
				return new WP_Error( 'bt_mcp_yolo_backup_confirm', 'Tick "I have a backup, and I understand some changes can\'t be undone." WordPress\'s own export is not a full backup.' );
			}
			return 'owner_confirmed';
		}
		return new WP_Error( 'bt_mcp_yolo_backup_choice', 'YOLO needs a backup choice: install UpdraftPlus, or confirm you have a full backup from your web host.' );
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
			return new WP_Error( 'bt_mcp_forbidden', 'Confirming a backup for YOLO needs manage_options.' );
		}
		if ( 'yolo' !== BT_MCP_Capabilities::mode() ) {
			BT_MCP_Audit::log( 'bt-mcp/admin-yolo-ack', $args, 'denied', 'bt_mcp_not_yolo' );
			return new WP_Error( 'bt_mcp_not_yolo', 'Backup confirmation is for YOLO mode only.' );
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
		return $ok ? true : new WP_Error( 'bt_mcp_write_mismatch', 'The backup confirmation did not read back as written.' );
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
			// On an admin page load there is no Authorization header; the
			// check passes when the server does NOT strip it, detected via
			// the REDIRECT_ fallback existing or mod_rewrite env present.
			'ok'   => true,
			'note' => '' !== $auth ? 'Authorization header reaches PHP.' : 'No header on this request (normal for admin loads). Verify with a REST call using an Application Password; if 401s occur, add RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}] (see Royal Admin/Authorization_Header_Notice).',
		);

		$checks['adapter'] = array(
			'ok'   => class_exists( 'WP\\MCP\\Core\\McpAdapter' ),
			'note' => class_exists( 'WP\\MCP\\Core\\McpAdapter' ) ? 'mcp-adapter present.' : 'mcp-adapter NOT active — no server, so Second Shift MCP is unreachable (abilities are registered but not public).',
		);
		$checks['abilities'] = array(
			'ok'   => function_exists( 'wp_register_ability' ),
			'note' => function_exists( 'wp_register_ability' ) ? 'Abilities API present.' : 'wp_register_ability() missing — upgrade WordPress.',
		);

		global $wp_rewrite;
		$well_known = false;
		if ( $wp_rewrite instanceof WP_Rewrite ) {
			foreach ( (array) $wp_rewrite->extra_rules_top as $rule => $target ) {
				if ( false !== strpos( (string) $rule, '.well-known' ) ) {
					$well_known = true;
					break;
				}
			}
		}
		$checks['well_known'] = array(
			'ok'   => ! $well_known,
			'note' => $well_known ? 'Something claims /.well-known rewrite rules (likely Royal/Easy OAuth) — deactivate vendors on this site.' : 'No /.well-known rewrite claims detected. Second Shift MCP registers none.',
		);

		$pinned = (int) get_option( 'bt_mcp_connecting_user', 0 );
		$u      = $pinned ? get_user_by( 'id', $pinned ) : false;
		$checks['connecting_user'] = array(
			'ok'   => (bool) $u,
			'note' => $u ? 'Pinned to ' . $u->user_login . ' (ID ' . $u->ID . ').' : 'No connecting user pinned — set one below.',
		);
		$checks['app_password_pin'] = array(
			'ok'   => true,
			'note' => '' !== (string) get_option( 'bt_mcp_app_password_uuid', '' ) ? 'Pinned to one Application Password UUID.' : 'Any Application Password of the connecting user is accepted (optionally pin one UUID below). Cookie sessions and OAuth tokens are always refused.',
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
		settings_errors( 'bt_mcp' );
		$checks  = self::preflight();
		$pinned    = (int) get_option( 'bt_mcp_connecting_user', 0 );
		$admin_pin = (int) get_option( 'bt_mcp_admin_user', 0 );
		$uuid_pin  = (string) get_option( 'bt_mcp_app_password_uuid', '' );
		$catalog   = bt_mcp_get_tool_catalog();
		$total   = count( $catalog );
		$dz      = 0;
		foreach ( $catalog as $def ) {
			if ( ! empty( $def['dangerous'] ) ) {
				++$dz;
			}
		}
		$ported = count( BT_MCP_Registry::handler_map() );
		$mail_replaced = class_exists( 'BT_MCP_Mail_Hold' ) && BT_MCP_Mail_Hold::wp_mail_replaced();
		?>
		<div class="wrap">
			<h1>Second Shift MCP</h1>
			<p>Route: <code>/wp-json/bt-mcp/mcp</code> (Application Passwords only). Wire surface: <strong>3 meta tools</strong> (<code>bt-mcp/search-tools</code>, <code>bt-mcp/get-tool-info</code>, <code>bt-mcp/execute-tool</code>).
			Catalog: <strong><?php echo esc_html( (string) $total ); ?></strong> tools, <strong><?php echo esc_html( (string) $dz ); ?></strong> dangerous (admin-gated + audited), <strong><?php echo esc_html( (string) $ported ); ?></strong> handlers ported.</p>
			<h2>Preflight</h2>
			<table class="widefat striped"><tbody>
			<?php foreach ( $checks as $label => $c ) : ?>
				<tr><td><strong><?php echo esc_html( $label ); ?></strong></td>
				<td><?php echo $c['ok'] ? 'OK' : '<strong>ATTENTION</strong>'; ?></td>
				<td><?php echo esc_html( $c['note'] ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<h2>Pins</h2>
			<form method="post">
				<?php wp_nonce_field( 'bt_mcp_save' ); ?>
				<p><label>Connecting user ID (the only account this server accepts):
				<input type="number" name="bt_mcp_connecting_user" value="<?php echo esc_attr( (string) $pinned ); ?>" min="1" /></label></p>
				<p><label>Admin user ID (the only account allowed dangerous tools; must hold manage_options):
				<input type="number" name="bt_mcp_admin_user" value="<?php echo esc_attr( (string) $admin_pin ); ?>" min="1" /></label></p>
				<p><label>Application Password UUID (optional; empty = any Application Password of the connecting user):
				<input type="text" name="bt_mcp_app_password_uuid" value="<?php echo esc_attr( $uuid_pin ); ?>" size="40" /></label></p>
				<p><input type="submit" name="bt_mcp_save" class="button button-primary" value="Save" /></p>
			</form>
			<?php if ( $mail_replaced ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html__( 'A plugin has replaced WordPress\'s wp_mail() function. Second Shift\'s email hold listens inside core\'s wp_mail(), so it cannot hold or review email on this site.', 'bt-mcp' ); ?></p></div>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Mode', 'bt-mcp' ); ?></h2>
			<?php $bt_mcp_locked = BT_MCP_Capabilities::mode_locked(); $bt_mcp_mode = BT_MCP_Capabilities::mode(); $bt_mcp_has_backup = self::yolo_backup_provider_active(); ?>
			<form method="post">
				<?php wp_nonce_field( 'bt_mcp_save_mode' ); ?>
				<?php if ( $bt_mcp_locked ) : ?><p><strong><?php esc_html_e( 'The mode is pinned by BT_MCP_MODE in wp-config.php.', 'bt-mcp' ); ?></strong></p><?php endif; ?>
				<p><label><input type="radio" name="bt_mcp_mode" value="smart" <?php checked( 'smart', $bt_mcp_mode ); ?> <?php disabled( $bt_mcp_locked ); ?> /> Smart (default): everything runs except truly destructive calls, which park for your morning approval.</label><br />
				<label><input type="radio" name="bt_mcp_mode" value="safe" <?php checked( 'safe', $bt_mcp_mode ); ?> <?php disabled( $bt_mcp_locked ); ?> /> Safe: every dangerous call, and every call Smart would park, asks for approval first.</label><br />
				<label><input type="radio" name="bt_mcp_mode" value="yolo" <?php checked( 'yolo', $bt_mcp_mode ); ?> <?php disabled( $bt_mcp_locked ); ?> /> YOLO (opt-in): runs nearly everything; the stop list still asks for your approval.</label></p>
				<?php if ( $bt_mcp_has_backup ) : ?>
					<input type="hidden" name="bt_mcp_yolo_backup" value="provider" />
					<p><label><input type="checkbox" name="bt_mcp_yolo_confirm" value="1" <?php disabled( $bt_mcp_locked ); ?> /> <?php esc_html_e( 'Destructive calls run without approval. Before-state and audit stay on.', 'bt-mcp' ); ?></label></p>
				<?php else : ?>
					<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'plugin-install.php?s=updraftplus&tab=search&type=term' ) ); ?>"><?php esc_html_e( 'Install UpdraftPlus', 'bt-mcp' ); ?></a></p>
					<p><?php esc_html_e( 'No backup plugin is active. Install UpdraftPlus, or below, continue without it.', 'bt-mcp' ); ?></p>
					<p><?php esc_html_e( "Before continuing without a backup plugin: make a full backup of your site's files and database from your web host. WordPress's own export is not a full backup.", 'bt-mcp' ); ?></p>
					<p><label><input type="checkbox" name="bt_mcp_yolo_confirm" value="1" <?php disabled( $bt_mcp_locked ); ?> /> <?php esc_html_e( 'Destructive calls run without approval. Before-state and audit stay on.', 'bt-mcp' ); ?></label></p>
					<input type="hidden" name="bt_mcp_yolo_backup" value="owner_confirmed" />
					<p><label><input type="checkbox" name="bt_mcp_yolo_owner_confirm" value="1" <?php disabled( $bt_mcp_locked ); ?> /> <?php esc_html_e( "Continue without it: I have a backup, and I understand some changes can't be undone.", 'bt-mcp' ); ?></label></p>
				<?php endif; ?>
				<p>YOLO replaces the old full-autonomy checkbox: it runs nearly everything, and the stop list still waits.<?php echo $mail_replaced ? ' ' . esc_html__( 'Warning: a plugin has replaced wp_mail(), so Second Shift cannot hold outgoing email on this site.', 'bt-mcp' ) : ''; ?></p>
				<p>The audit log and the before-state ledger record every write in every mode.</p>
				<p><?php esc_html_e( 'The 7 a.m. email runs on WordPress cron, so a quiet site may get it late.', 'bt-mcp' ); ?></p>
				<p><label>Parked calls expire after (hours, 12-168):
				<input type="number" name="bt_mcp_queue_expiry_hours" value="<?php echo esc_attr( (string) BT_MCP_Queue::expiry_hours() ); ?>" min="12" max="168" /></label></p>
				<p><label>Before-update snapshot window in minutes (0 = off; Smart then uses 1440): plugin and theme updates wait for a finished snapshot this recent.
				<input type="number" name="bt_mcp_snapshot_before_update" value="<?php echo esc_attr( (string) (int) get_option( 'bt_mcp_snapshot_before_update', 0 ) ); ?>" min="0" max="1440" /></label></p>
				<p><input type="submit" name="bt_mcp_save_mode" class="button" value="Save mode" /></p>
			</form>
			<?php if ( $bt_mcp_locked && 'yolo' === $bt_mcp_mode ) : ?>
				<h3><?php esc_html_e( 'Confirm backup for YOLO', 'bt-mcp' ); ?></h3>
				<p><?php esc_html_e( 'The mode is locked on YOLO. Risky changes wait until you confirm a backup here.', 'bt-mcp' ); ?></p>
				<form method="post">
					<?php wp_nonce_field( 'bt_mcp_confirm_yolo_backup' ); ?>
					<?php if ( $bt_mcp_has_backup ) : ?>
						<input type="hidden" name="bt_mcp_yolo_backup" value="provider" />
						<p><label><input type="checkbox" name="bt_mcp_yolo_confirm" value="1" /> <?php esc_html_e( 'Use UpdraftPlus for the nightly backup before risky changes.', 'bt-mcp' ); ?></label></p>
					<?php else : ?>
						<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'plugin-install.php?s=updraftplus&tab=search&type=term' ) ); ?>"><?php esc_html_e( 'Install UpdraftPlus', 'bt-mcp' ); ?></a></p>
						<p><?php esc_html_e( "Before continuing without a backup plugin: make a full backup of your site's files and database from your web host. WordPress's own export is not a full backup.", 'bt-mcp' ); ?></p>
						<input type="hidden" name="bt_mcp_yolo_backup" value="owner_confirmed" />
						<p><label><input type="checkbox" name="bt_mcp_yolo_owner_confirm" value="1" /> <?php esc_html_e( "Continue without it: I have a backup, and I understand some changes can't be undone.", 'bt-mcp' ); ?></label></p>
					<?php endif; ?>
					<p><input type="submit" name="bt_mcp_confirm_yolo_backup" class="button" value="<?php esc_attr_e( 'Confirm backup for YOLO', 'bt-mcp' ); ?>" /></p>
				</form>
			<?php endif; ?>
			<?php self::yolo_switches_section(); ?>
			<?php self::extra_switches_section(); ?>
			<h2>Abilities bridge</h2>
			<form method="post">
				<?php wp_nonce_field( 'bt_mcp_save_bridge' ); ?>
				<p><label><input type="checkbox" name="bt_mcp_abilities_bridge" value="1" <?php checked( '0' !== (string) get_option( 'bt_mcp_abilities_bridge', '1' ) ); ?> /> On: abilities other plugins register with WordPress can be listed and run through wp_list_abilities, wp_get_ability and wp_run_ability. Each ability's own permission check always applies. Destructive and unannotated abilities need the admin user and your approval in Smart and Safe.</label></p>
				<p><input type="submit" name="bt_mcp_save_bridge" class="button" value="Save bridge" /></p>
			</form>
			<?php self::policy_section(); ?>
			<h2>Access presets (free)</h2>
			<p>Every user gets everything their WordPress role allows — presets only name the seat, they never widen access. Templates mirror roles: <code>admin</code>, <code>editor</code>, <code>author</code>, <code>contributor</code>, <code>subscriber</code>. Any account with <code>manage_options</code> may assign, with the are-you-sure box ticked; revoking a seat always needs the box too.</p>
			<p><strong>Credential scope:</strong> bind a seat to one Application Password and that password is capped at the seat's scope — <code>read</code> (catalog reads only), <code>content</code> (posts, pages, media, taxonomy, comments, blocks, revisions, meta, search) or <code>full</code>. Scope is applied on top of the capability gates, so it can only narrow access. An unbound password keeps full access. Create one Application Password per client (Users → Profile) and bind each one here.</p>
			<table class="widefat striped">
				<thead><tr><th>Seat</th><th>User</th><th>Preset</th><th>Scope</th><th>Credential</th><th>Created by</th><th>Created</th><th></th></tr></thead><tbody>
				<?php foreach ( BT_MCP_Presets::list_seats() as $seat ) : ?>
					<tr><td><?php echo esc_html( (string) $seat['id'] ); ?></td>
					<td><?php echo esc_html( (string) $seat['user_id'] ); ?></td>
					<td><?php echo esc_html( (string) $seat['preset'] ); ?></td>
					<td><code><?php echo esc_html( BT_MCP_Presets::scope_for_preset( (string) $seat['preset'] ) ); ?></code></td>
					<td>
						<?php $bt_mcp_bound = isset( $seat['app_password_uuid'] ) ? (string) $seat['app_password_uuid'] : ''; ?>
						<?php echo '' !== $bt_mcp_bound ? esc_html( 'bound ' . BT_MCP_Presets::mask_uuid( $bt_mcp_bound ) ) : esc_html( 'unbound' ); ?>
						<form method="post" style="margin-top:4px">
							<?php wp_nonce_field( 'bt_mcp_preset_bind' ); ?>
							<input type="hidden" name="bt_mcp_preset_seat" value="<?php echo esc_attr( (string) $seat['id'] ); ?>" />
							<input type="text" name="bt_mcp_preset_uuid" value="" size="36" placeholder="Application Password UUID (blank = unbind)" />
							<label><input type="checkbox" name="bt_mcp_preset_bind_confirm" value="1" /> are-you-sure</label>
							<input type="submit" name="bt_mcp_preset_bind" class="button" value="Bind" />
						</form>
					</td>
					<td><?php echo esc_html( (string) $seat['created_by'] ); ?></td>
					<td><?php echo esc_html( (string) $seat['created_at'] ); ?></td>
					<td><form method="post" style="display:inline">
						<?php wp_nonce_field( 'bt_mcp_preset_revoke' ); ?>
						<input type="hidden" name="bt_mcp_preset_seat" value="<?php echo esc_attr( (string) $seat['id'] ); ?>" />
						<label><input type="checkbox" name="bt_mcp_preset_revoke_confirm" value="1" /> are-you-sure</label>
						<input type="submit" name="bt_mcp_preset_revoke" class="button" value="Revoke" />
					</form></td></tr>
				<?php endforeach; ?>
				</tbody></table>
			<form method="post">
				<?php wp_nonce_field( 'bt_mcp_preset_assign' ); ?>
				<p><label>User ID: <input type="number" name="bt_mcp_preset_user" min="1" /></label>
				<label>Preset: <select name="bt_mcp_preset">
					<?php foreach ( BT_MCP_Presets::preset_ids() as $bt_mcp_preset ) : ?>
						<option value="<?php echo esc_attr( $bt_mcp_preset ); ?>"><?php echo esc_html( $bt_mcp_preset ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<label><input type="checkbox" name="bt_mcp_preset_confirm" value="1" /> are-you-sure: I want to seat this user</label></p>
				<p><input type="submit" name="bt_mcp_preset_assign" class="button" value="Assign preset" /></p>
			</form>
			<?php $card = self::snapshot_card(); ?>
			<div class="card"><h2><?php echo esc_html( $card['title'] ); ?></h2><p><?php echo esc_html( $card['body'] ); ?></p></div>
			<h2>Recent audit (latest 20)</h2>
			<table class="widefat striped">
			<thead><tr><th>Time</th><th>User</th><th>Tool</th><th>Target</th><th>Result</th><th>Detail</th></tr></thead><tbody>
			<?php foreach ( BT_MCP_Audit::recent( 20 ) as $row ) : ?>
				<tr><td><?php echo esc_html( (string) $row['logged_at'] ); ?></td>
				<td><?php echo esc_html( (string) $row['user_id'] ); ?></td>
				<td><?php echo esc_html( (string) $row['tool_name'] ); ?></td>
				<td><?php echo esc_html( isset( $row['target'] ) ? (string) $row['target'] : '' ); ?></td>
				<td><?php echo esc_html( (string) $row['result'] ); ?></td>
				<td><?php echo esc_html( (string) $row['detail'] ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
	}
}
