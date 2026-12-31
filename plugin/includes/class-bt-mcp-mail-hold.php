<?php
/**
 * Email hold: listens on pre_wp_mail while an agent tool call runs and keeps
 * outgoing mail from reaching customers unless the message is admin-only or
 * covered by an explicit email approval.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Mail_Hold {

	/** Filter priority for the hold; callbacks already at it when the hold starts are detached. */
	const START_PRIORITY = PHP_INT_MIN;

	/** Filter priority that puts removed callbacks back after this message. */
	const RESTORE_PRIORITY = PHP_INT_MAX;

	/**
	 * Whether the filter pair is registered for this request.
	 *
	 * @var bool
	 */
	private static $listening = false;

	/**
	 * The call now running: tool, args, email_action, covered, switch_on.
	 *
	 * @var array
	 */
	private static $context = array();

	/**
	 * Messages held during the call that is running now.
	 *
	 * @var int
	 */
	private static $held_current = 0;

	/**
	 * Other pre_wp_mail callbacks removed for the message being held.
	 *
	 * @var array
	 */
	private static $removed = array();

	/**
	 * Other callbacks that were already at the earliest priority when the
	 * hold started. They are taken off the filter so the hold sees every
	 * message first, and run by us only for messages that may go out.
	 *
	 * @var array
	 */
	private static $early = array();

	/**
	 * True while an approved held email is being sent.
	 *
	 * @var bool
	 */
	private static $bypass = false;

	/**
	 * What the hold decided for each message currently passing the filter
	 * (a stack, so a nested wp_mail() call does not erase the outer one):
	 * '', 'pass' or 'held'.
	 *
	 * @var string[]
	 */
	private static $message_state = array();

	/**
	 * Start listening and record the call context. Callbacks stay on the
	 * filter until the request ends so mail sent during shutdown is caught.
	 *
	 * @param string $tool    Tool name.
	 * @param array  $args    Tool arguments.
	 * @param array  $context email_action, covered.
	 */
	public static function start( $tool, $args, $context ) {
		$switch_on       = class_exists( 'BT_MCP_Mail_File_Switches' ) && BT_MCP_Mail_File_Switches::is_on( 'customer_email' );
		self::$context   = array(
			'tool'         => (string) $tool,
			'args'         => (array) $args,
			'email_action' => ! empty( $context['email_action'] ),
			'covered'      => ! empty( $context['covered'] ) || $switch_on,
			'switch_on'    => $switch_on,
		);
		self::$held_current = 0;
		if ( self::$listening ) {
			return;
		}
		self::$listening = true;
		self::take_early_callbacks();
		add_filter( 'pre_wp_mail', array( __CLASS__, 'on_pre_wp_mail' ), self::START_PRIORITY, 2 );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'restore_pre_wp_mail' ), self::RESTORE_PRIORITY, 2 );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_mail_sent' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_mail_failed' ) );
	}

	/**
	 * Record a completed send so the audit log can count what the email
	 * switch let through.
	 */
	public static function on_mail_sent() {
		if ( ! self::$bypass && ! empty( self::$context['switch_on'] ) ) {
			BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'ok', 'message sent' );
		}
	}

	/**
	 * Record a failed send.
	 *
	 * @param mixed $error WP_Error from wp_mail_failed.
	 */
	public static function on_mail_failed( $error ) {
		if ( ! self::$bypass && ! empty( self::$context['switch_on'] ) ) {
			$code = is_wp_error( $error ) ? $error->get_error_code() : 'send_failed';
			BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'error', 'message send failed: ' . $code );
		}
	}

	/**
	 * Number of messages held during the call that just finished.
	 *
	 * @return int
	 */
	public static function finish() {
		$count              = self::$held_current;
		self::$held_current = 0;
		return $count;
	}

	/**
	 * Drop all listening state. Used when the request starts fresh.
	 */
	public static function reset() {
		if ( self::$listening ) {
			remove_filter( 'pre_wp_mail', array( __CLASS__, 'on_pre_wp_mail' ), self::START_PRIORITY );
			remove_filter( 'pre_wp_mail', array( __CLASS__, 'restore_pre_wp_mail' ), self::RESTORE_PRIORITY );
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'wp_mail_succeeded', array( __CLASS__, 'on_mail_sent' ) );
				remove_action( 'wp_mail_failed', array( __CLASS__, 'on_mail_failed' ) );
			}
		}
		self::$listening     = false;
		self::$context       = array();
		self::$held_current  = 0;
		self::$removed       = array();
		self::$early         = array();
		self::$bypass        = false;
		self::$message_state = array();
	}

	/**
	 * Run a callback while the hold lets every message through. Used for an
	 * approved held email so the hold does not catch it again.
	 *
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public static function with_bypass( $callback ) {
		self::$bypass = true;
		try {
			return call_user_func( $callback );
		} finally {
			self::$bypass = false;
		}
	}

	/**
	 * Pre-mail callback at the earliest priority. Held messages have every
	 * other callback removed for that message and return true; allowed
	 * messages are left alone.
	 *
	 * @param mixed $return Short-circuit value from an earlier callback.
	 * @param array $atts   wp_mail() attributes.
	 * @return mixed
	 */
	public static function on_pre_wp_mail( $return, $atts ) {
		if ( self::$bypass || ! self::$listening || empty( self::$context ) ) {
			self::$message_state[] = '';
			return self::run_early( $return, $atts );
		}
		$atts = is_array( $atts ) ? $atts : array();
		if ( ! empty( self::$context['switch_on'] ) ) {
			self::$message_state[] = 'pass';
			return self::run_early( $return, $atts );
		}
		if ( self::message_allowed( $atts ) ) {
			self::$message_state[] = 'pass';
			return self::run_early( $return, $atts );
		}
		self::$message_state[] = 'held';
		self::detach_other_callbacks();
		$saved = BT_MCP_Queue::hold_email( $atts, (string) self::$context['tool'], (array) self::$context['args'] );
		if ( $saved ) {
			++self::$held_current;
			BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'ok', 'message held for approval' );
			return true;
		}
		BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'error', 'message could not be held and was not sent' );
		return false;
	}

	/**
	 * Pre-mail callback at the latest priority: put the callbacks removed
	 * for this message back in place.
	 *
	 * @param mixed $return Value after the earlier callbacks.
	 * @param array $atts   wp_mail() attributes.
	 * @return mixed
	 */
	public static function restore_pre_wp_mail( $return, $atts ) {
		$state = array_pop( self::$message_state );
		$state = null === $state ? '' : $state;
		$removed             = self::$removed;
		self::$removed       = array();
		foreach ( $removed as $row ) {
			add_filter( 'pre_wp_mail', $row['callback'], $row['priority'], $row['args'] );
		}
		// A sender that short-circuited the filter handled the message itself;
		// core never fires wp_mail_succeeded for it, so count it here.
		if ( 'pass' === $state && ! self::$bypass && ! empty( self::$context['switch_on'] ) && null !== $return && false !== $return ) {
			BT_MCP_Audit::log( 'bt-mcp/mail-hold', array(), 'ok', 'message sent' );
		}
		return $return;
	}

	/**
	 * Whether a message may go out: every recipient is a current
	 * administrator, or the call itself is an email action the owner
	 * approved or set to Run.
	 *
	 * @param array $atts wp_mail() attributes.
	 * @return bool
	 */
	public static function message_allowed( $atts ) {
		$context    = self::$context;
		$recipients = self::recipients( $atts );
		if ( null === $recipients || empty( $recipients ) ) {
			return false;
		}
		if ( ! empty( $context['email_action'] ) && ! empty( $context['covered'] ) ) {
			return true;
		}
		$admins = self::admin_emails();
		if ( empty( $admins ) ) {
			return false;
		}
		foreach ( $recipients as $email ) {
			if ( ! in_array( $email, $admins, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Every To, Cc and Bcc address, lowercased. Null when any present
	 * recipient field cannot be read.
	 *
	 * @param array $atts wp_mail() attributes.
	 * @return string[]|null
	 */
	private static function recipients( $atts ) {
		$fields = array( 'to' => isset( $atts['to'] ) ? $atts['to'] : '' );
		$headers = isset( $atts['headers'] ) ? $atts['headers'] : array();
		$extra   = self::recipient_headers( $headers );
		if ( null === $extra ) {
			return null;
		}
		foreach ( array( 'cc', 'bcc' ) as $key ) {
			if ( array_key_exists( $key, $extra ) ) {
				$fields[ $key ] = $extra[ $key ];
			}
		}
		$out = array();
		foreach ( $fields as $value ) {
			$parsed = self::parse_addresses( $value );
			if ( null === $parsed ) {
				return null;
			}
			$out = array_merge( $out, $parsed );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Run callbacks that were already at the earliest priority when the hold
	 * started, in their original order, for a message that may go out.
	 *
	 * @param mixed $return Incoming return value.
	 * @param array $atts   wp_mail() attributes.
	 * @return mixed
	 */
	private static function run_early( $return, $atts ) {
		$remaining = array();
		foreach ( self::$early as $row ) {
			$callback = $row['callback'];
			// Put the callback on the hook for the duration of the call so its
			// own remove_filter() works; the in-flight loop keeps it from
			// running twice for this message.
			add_filter( 'pre_wp_mail', $callback, self::START_PRIORITY, $row['args'] );
			$count = min( 2, max( 0, (int) $row['args'] ) );
			if ( 0 === $count ) {
				$return = call_user_func( $callback );
			} else {
				$return = call_user_func_array( $callback, array_slice( array( $return, $atts ), 0, $count ) );
			}
			if ( ! remove_filter( 'pre_wp_mail', $callback, self::START_PRIORITY ) ) {
				continue;
			}
			$remaining[] = $row;
		}
		self::$early = $remaining;
		return $return;
	}

	/**
	 * Detach other callbacks already at the earliest priority so the hold's
	 * callback always runs first for every message.
	 */
	private static function take_early_callbacks() {
		global $wp_filter;
		if ( ! isset( $wp_filter['pre_wp_mail'] ) ) {
			return;
		}
		$hook = $wp_filter['pre_wp_mail'];
		if ( ! is_object( $hook ) || empty( $hook->callbacks[ self::START_PRIORITY ] ) ) {
			return;
		}
		foreach ( (array) $hook->callbacks[ self::START_PRIORITY ] as $entry ) {
			$callback = isset( $entry['function'] ) ? $entry['function'] : $entry;
			$args     = isset( $entry['accepted_args'] ) ? (int) $entry['accepted_args'] : 1;
			if ( self::is_own_callback( $callback ) ) {
				continue;
			}
			if ( remove_filter( 'pre_wp_mail', $callback, self::START_PRIORITY ) ) {
				self::$early[] = array( 'callback' => $callback, 'args' => $args );
			}
		}
	}

	/**
	 * Cc and Bcc header values. A header that is present but empty reads as
	 * unreadable (null) so the message is held.
	 *
	 * @param mixed $headers wp_mail() headers.
	 * @return array<string,mixed>|null
	 */
	private static function recipient_headers( $headers ) {
		$out  = array();
		$rows = array();
		if ( is_string( $headers ) ) {
			$rows = preg_split( '/\r\n|\r|\n/', $headers );
		} elseif ( is_array( $headers ) ) {
			foreach ( $headers as $key => $value ) {
				if ( is_string( $key ) ) {
					$rows[] = $key . ': ' . ( is_scalar( $value ) ? (string) $value : '' );
				} else {
					$rows[] = $value;
				}
			}
		}
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				continue;
			}
			$row = (string) $row;
			if ( false === strpos( $row, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $row, 2 );
			$name                 = strtolower( trim( (string) $name ) );
			if ( ! in_array( $name, array( 'cc', 'bcc' ), true ) ) {
				continue;
			}
			if ( '' === trim( (string) $value ) ) {
				return null;
			}
			$out[ $name ] = isset( $out[ $name ] ) ? $out[ $name ] . ', ' . (string) $value : (string) $value;
		}
		return $out;
	}

	/**
	 * Cc and Bcc headers of a message as display text, one per line.
	 *
	 * @param mixed $headers wp_mail() headers.
	 * @return string
	 */
	public static function display_copy_headers( $headers ) {
		$extra = self::recipient_headers( $headers );
		if ( null === $extra || empty( $extra ) ) {
			return '';
		}
		$out = array();
		foreach ( $extra as $name => $value ) {
			$out[] = ucfirst( $name ) . ': ' . $value;
		}
		return implode( "\n", $out );
	}

	/**
	 * Parse email addresses from one recipient value. Null when a non-empty
	 * value has no readable address.
	 *
	 * @param mixed $value Address list or single address.
	 * @return string[]|null
	 */
	private static function parse_addresses( $value ) {
		$parts = array();
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( is_scalar( $item ) ) {
					$parts[] = (string) $item;
				} else {
					return null;
				}
			}
		} elseif ( is_scalar( $value ) ) {
			$parts[] = (string) $value;
		} elseif ( null !== $value ) {
			return null;
		}
		$out = array();
		foreach ( $parts as $part ) {
			foreach ( preg_split( '/[,;]+/', (string) $part ) as $segment ) {
				$segment = trim( (string) $segment );
				if ( '' === $segment ) {
					continue;
				}
				// One whole token: an address alone or a display name plus <address>.
				// Ninja Forms writes "addr <addr>", so a display name may hold an @.
				if ( preg_match( '/^[^<>]*<\s*([^\s<>@]+@[^\s<>@]+\.[A-Z]{2,})\s*>$/i', $segment, $m )
					|| preg_match( '/^([^\s<>@,;]+@[^\s<>@,;]+\.[A-Z]{2,})$/i', $segment, $m ) ) {
					$out[] = strtolower( trim( $m[1] ) );
					continue;
				}
				return null;
			}
		}
		return $out;
	}

	/**
	 * Email addresses of current administrator accounts.
	 *
	 * @return string[]
	 */
	private static function admin_emails() {
		$out = array();
		if ( function_exists( 'get_users' ) ) {
			$admins = get_users( array( 'role' => 'administrator' ) );
			foreach ( (array) $admins as $user ) {
				if ( is_object( $user ) && ! empty( $user->user_email ) ) {
					$out[] = strtolower( trim( (string) $user->user_email ) );
				}
			}
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * Remove every other pre_wp_mail callback for the message being held.
	 */
	private static function detach_other_callbacks() {
		global $wp_filter;
		if ( ! isset( $wp_filter['pre_wp_mail'] ) ) {
			return;
		}
		$hook  = $wp_filter['pre_wp_mail'];
		$callbacks = array();
		if ( is_object( $hook ) && isset( $hook->callbacks ) && is_array( $hook->callbacks ) ) {
			$callbacks = $hook->callbacks;
		} elseif ( is_array( $hook ) && isset( $hook['callbacks'] ) && is_array( $hook['callbacks'] ) ) {
			$callbacks = $hook['callbacks'];
		}
		foreach ( $callbacks as $priority => $entries ) {
			foreach ( (array) $entries as $entry ) {
				$callback = isset( $entry['function'] ) ? $entry['function'] : $entry;
				$args     = isset( $entry['accepted_args'] ) ? (int) $entry['accepted_args'] : 1;
				if ( self::is_own_callback( $callback ) ) {
					continue;
				}
				if ( remove_filter( 'pre_wp_mail', $callback, (int) $priority ) ) {
					self::$removed[] = array(
						'callback' => $callback,
						'priority' => (int) $priority,
						'args'     => $args,
					);
				}
			}
		}
	}

	/**
	 * Whether one callback is one of ours.
	 *
	 * @param mixed $callback Callback.
	 * @return bool
	 */
	private static function is_own_callback( $callback ) {
		foreach ( array( 'on_pre_wp_mail', 'restore_pre_wp_mail' ) as $method ) {
			if ( is_array( $callback ) && count( $callback ) === 2 && __CLASS__ === $callback[0] && $method === $callback[1] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send one held email row once, with its original headers and
	 * attachments, bypassing the hold. The owner's approval screen calls this.
	 *
	 * @param string $approval_id Queue approval id.
	 * @return array|WP_Error
	 */
	public static function send_held( $approval_id ) {
		$can = BT_MCP_Queue::can_decide();
		if ( is_wp_error( $can ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-email', array( 'id' => (string) $approval_id ), 'denied', $can->get_error_code() );
			return $can;
		}
		BT_MCP_Queue::sweep();
		$row = BT_MCP_Queue::get( $approval_id );
		if ( ! $row || ( isset( $row['type'] ) && 'email' !== $row['type'] ) || ! in_array( $row['status'], array( 'pending', 'stale' ), true ) ) {
			return new WP_Error( 'bt_mcp_approval_not_pending', __( 'That held email is not pending.', 'bt-mcp' ), array( 'status' => 409 ) );
		}
		$still = BT_MCP_Queue::account_approval_check( $row );
		if ( is_wp_error( $still ) ) {
			return $still;
		}
		$message = BT_MCP_Queue::decrypt( $row['args_enc'] );
		if ( ! is_array( $message ) || ! isset( $message['to'] ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-email', array( 'id' => (string) $approval_id ), 'error', 'key_rotated' );
			return new WP_Error( 'bt_mcp_key_rotated', __( 'The held email can no longer be decrypted. Decline it instead.', 'bt-mcp' ), array( 'status' => 409 ) );
		}
		$missing = self::missing_attachment( isset( $message['attachments'] ) ? $message['attachments'] : array() );
		if ( '' !== $missing ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-email', array( 'id' => (string) $approval_id ), 'error', 'attachment_missing' );
			return new WP_Error(
				'bt_mcp_email_attachment_missing',
				sprintf( __( 'The attachment "%s" is missing, so the email was not sent. Restore the file or decline this email.', 'bt-mcp' ), $missing ),
				array( 'status' => 409, 'attachment' => $missing )
			);
		}
		// Claim the row first so two Send clicks cannot both dispatch it.
		if ( ! BT_MCP_Queue::claim_held_email( (int) $row['id'] ) ) {
			return new WP_Error( 'bt_mcp_approval_not_pending', __( 'That held email is not pending.', 'bt-mcp' ), array( 'status' => 409 ) );
		}
		$sent = self::with_bypass(
			static function () use ( $message ) {
				return (bool) wp_mail(
					isset( $message['to'] ) ? $message['to'] : '',
					isset( $message['subject'] ) ? (string) $message['subject'] : '',
					isset( $message['message'] ) ? (string) $message['message'] : '',
					isset( $message['headers'] ) ? $message['headers'] : '',
					isset( $message['attachments'] ) ? (array) $message['attachments'] : array(),
					isset( $message['embeds'] ) ? (array) $message['embeds'] : array()
				);
			}
		);
		BT_MCP_Queue::settle_held_email( (int) $row['id'], $sent, $sent ? 'sent' : 'send_failed' );
		BT_MCP_Audit::log(
			'bt-mcp/queue-email',
			array( 'id' => (string) $approval_id ),
			$sent ? 'ok' : 'error',
			$sent ? 'held email sent' : 'held email send failed'
		);
		if ( ! $sent ) {
			return new WP_Error( 'bt_mcp_email_send_failed', __( 'WordPress did not send the email.', 'bt-mcp' ), array( 'status' => 500 ) );
		}
		return array( 'approval_id' => (string) $approval_id, 'status' => 'executed', 'result' => 'sent' );
	}

	/**
	 * First attachment path that no longer exists, or ''.
	 *
	 * @param mixed $attachments Attachments.
	 * @return string
	 */
	private static function missing_attachment( $attachments ) {
		foreach ( (array) $attachments as $path ) {
			if ( ! is_string( $path ) || '' === trim( $path ) ) {
				continue;
			}
			if ( ! file_exists( $path ) ) {
				return $path;
			}
		}
		return '';
	}

	/**
	 * Whether wp_mail() comes from somewhere other than core's
	 * wp-includes/pluggable.php.
	 *
	 * @return bool
	 */
	public static function wp_mail_replaced() {
		if ( ! function_exists( 'wp_mail' ) ) {
			return false;
		}
		try {
			$file = ( new ReflectionFunction( 'wp_mail' ) )->getFileName();
		} catch ( Throwable $e ) {
			return false;
		}
		if ( ! is_string( $file ) || '' === $file ) {
			return false;
		}
		$core = defined( 'ABSPATH' ) && defined( 'WPINC' ) ? ABSPATH . WPINC . '/pluggable.php' : '';
		return '' === $core ? false : ! self::same_path( $file, $core );
	}

	/**
	 * Path comparison that ignores slashes and realpath differences.
	 *
	 * @param string $left  File path.
	 * @param string $right File path.
	 * @return bool
	 */
	public static function same_path( $left, $right ) {
		$norm = static function ( $path ) {
			$real = realpath( (string) $path );
			$path = false !== $real ? $real : (string) $path;
			return strtolower( str_replace( '\\', '/', $path ) );
		};
		return $norm( $left ) === $norm( $right );
	}
}
