<?php
/**
 * Card 5A render stubs: the settings screen prints WordPress template
 * functions the other harness stubs do not cover yet.
 */

if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, $echo = true ) {
		$out = ( (string) $checked === (string) $current || ( true === $checked && true === $current ) ) ? ' checked="checked"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}

if ( ! function_exists( 'disabled' ) ) {
	function disabled( $disabled, $current = true, $echo = true ) {
		$out = ( (string) $disabled === (string) $current || ( true === $disabled && true === $current ) ) ? ' disabled="disabled"' : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
		$out = '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '" />';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}

if ( ! function_exists( 'settings_errors' ) ) {
	function settings_errors( $setting = '', $sanitize = false, $hide_on_update = false ) {
		foreach ( (array) ( isset( $GLOBALS['settings_errors'] ) ? $GLOBALS['settings_errors'] : array() ) as $err ) {
			echo '<div class="notice notice-' . $err[1] . '"><p>' . $err[2] . '</p></div>';
		}
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = 'default' ) {
		echo esc_attr( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'date_i18n' ) ) {
	function date_i18n( $format, $timestamp = false ) {
		return gmdate( $format, false === $timestamp ? time() : (int) $timestamp );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		$ts = null === $timestamp ? time() : (int) $timestamp;
		try {
			$tz = new DateTimeZone( wp_timezone_string() );
		} catch ( Throwable $e ) {
			$tz = new DateTimeZone( 'UTC' );
		}
		return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz )->format( $format );
	}
}

if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() {
		return 'America/Chicago';
	}
}

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( $string, $format = 'Y-m-d H:i:s' ) {
		return gmdate( $format, strtotime( (string) $string . ' UTC' ) );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) $GLOBALS['user_id'];
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return (int) $GLOBALS['user_id'] > 0;
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $url ) {
		$GLOBALS['redirect'] = $url;
		return true;
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'http://example.org/wp-json/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $user_id, $key = '', $single = false ) {
		$all = isset( $GLOBALS['user_meta'][ $user_id ] ) ? $GLOBALS['user_meta'][ $user_id ] : array();
		if ( '' === $key ) {
			return $all;
		}
		$value = isset( $all[ $key ] ) ? $all[ $key ] : '';
		return $single ? $value : array( $value );
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $user_id, $key, $value ) {
		$GLOBALS['user_meta'][ $user_id ][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	function delete_user_meta( $user_id, $key ) {
		unset( $GLOBALS['user_meta'][ $user_id ][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0, $depth = 512 ) {
		return json_encode( $data, $flags, $depth );
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return (object) array( 'ID' => (int) $GLOBALS['user_id'] );
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $id ) {
		$users = isset( $GLOBALS['users'] ) ? $GLOBALS['users'] : array();
		if ( isset( $users[ $id ] ) ) {
			return (object) $users[ $id ];
		}
		if ( (int) $id > 0 ) {
			return (object) array( 'ID' => (int) $id, 'user_login' => 'user' . (int) $id );
		}
		return false;
	}
}

if ( ! function_exists( 'wp_is_uuid' ) ) {
	function wp_is_uuid( $uuid ) {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $uuid );
	}
}

if ( ! function_exists( 'wp_dropdown_categories' ) ) {
	function wp_dropdown_categories() {
		return '';
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}
