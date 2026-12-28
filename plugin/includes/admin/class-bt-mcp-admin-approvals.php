<?php
/**
 * Second Shift approvals screen (Smart Mode spec 6.3): pending parked calls
 * with the rule, reason, redacted args and a fresh before-state preview;
 * Approve / Reject per row, a second confirm for stale rows, and a pending
 * badge on the menu. Only the designated admin user decides (D4).
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Admin_Approvals {

	const SLUG   = 'bt-mcp-approvals';
	const ACTION = 'bt_mcp_queue_decide';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_post' ) );
	}

	/**
	 * Menu entry with the pending-count badge.
	 */
	public static function menu() {
		$count = BT_MCP_Queue::pending_count();
		$badge = $count > 0 ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '';
		add_options_page( 'Second Shift Approvals', 'Second Shift Approvals' . $badge, 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	const MASK = '••••';

	/**
	 * Args for display: secrets masked as dots, by key name and by value
	 * shape (a key pasted into snippet code or a REST body is masked even
	 * under an innocent key such as "code").
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public static function display_args( $args ) {
		$out = array();
		foreach ( (array) $args as $key => $value ) {
			if ( is_string( $key ) && BT_MCP_Undo::secret_key( $key ) ) {
				$out[ $key ] = self::MASK;
			} elseif ( is_array( $value ) || is_object( $value ) ) {
				$out[ $key ] = self::display_args( is_object( $value ) ? get_object_vars( $value ) : $value );
			} elseif ( is_string( $value ) && ! ( is_string( $key ) && preg_match( '/(^|_)sha(1|256|512)?$/i', $key ) ) ) {
				$out[ $key ] = self::mask_text( $value );
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Mask credential-shaped spans inside one string value: URL
	 * credentials, Authorization headers, JWTs, well-known key prefixes,
	 * password hashes, values given to a secret-sounding name (key=value,
	 * 'api_key' => '...', define( '..._KEY', '...' )) and long random blobs.
	 *
	 * @param string $text Value.
	 * @return string
	 */
	public static function mask_text( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return $text;
		}
		$m = self::MASK;
		if ( BT_MCP_Undo::hash_shaped( $text ) ) {
			return $m;
		}
		$name = '(?:[A-Za-z0-9_\\-]*(?:pass(?:word|wd)?|pwd|secret|token|api[_\\-]?key|apikey|auth[_\\-]?key|private[_\\-]?key|license[_\\-]?key|access[_\\-]?key|salt|credential)[A-Za-z0-9_\\-]*)';
		$rules = array(
			// PEM / OpenSSH blocks, however short the body: the whole block goes.
			'/-----BEGIN [^-]*?-----.*?-----END [^-]*?-----/s'                               => $m,
			// CLI credentials: curl -u user:pass, --user=..., -p / --password secret.
			'/((?:^|\s)(?:-u|--user(?:name)?)[= ]?[^=\s\'\":;]+:)([^\s\'\"]+)/i'       => '$1' . $m,
			'/((?:^|\s)(?:-p|--password)(?:=|\s+))([^\s\'\"]+)/'                          => '$1' . $m,
			'/(\bmysql\s+[^\n]*?-p)([^\s\'\"]+)/i'                                        => '$1' . $m,
			'/(\bmariadb\s+[^\n]*?-p)([^\s\'\"]+)/i'                                      => '$1' . $m,
			// netrc: machine HOST login USER password SECRET.
			'/(\bmachine\s+\S+\s+login\s+\S+\s+password\s+)([^\s\'\"]+)/i'              => '$1' . $m,
			'#\\b([a-z][a-z0-9+.\\-]*://)[^/\\s:@]+:[^/\\s@]*@#i'                                  => '$1' . $m . '@',
			'/\\b(Bearer|Basic)\\s+[A-Za-z0-9._~+\\/=\\-]{8,}/i'                                     => '$1 ' . $m,
			'/\\beyJ[A-Za-z0-9_\\-]{5,}\\.[A-Za-z0-9_\\-]{5,}\\.[A-Za-z0-9_\\-]{5,}/'                => $m,
			'/\\b(?:(?:sk|pk|rk)_(?:live|test)_[A-Za-z0-9]{8,}|gh[pousr]_[A-Za-z0-9]{20,}|xox[abpr]-[A-Za-z0-9\\-]{10,}|AKIA[0-9A-Z]{16}|AIza[0-9A-Za-z_\\-]{30,}|sk-[A-Za-z0-9_\\-]{20,})\\b/' => $m,
			'/(\\$P\\$|\\$H\\$|\\$wp\\$|\\$2[abxy]\\$|\\$argon2)[^\\s\'"]+/'                         => $m,
			// Quoted literal after a secret name: 'api_key' => 'x', $token = "x", define( 'X_KEY', 'x' ).
			'/(' . $name . '[\'"\\]]?\\s*(?:=>|=|:|,)\\s*)([\'"])(?:\\\\.|(?!\\2).)+\\2/i'         => '$1$2' . $m . '$2',
			// Bare value after a secret name: password=x, "token": x, ?api_key=x.
			'/(' . $name . '[\'"\\]]?\\s*(?:=>|[=:])\\s*)(?![\'"]|' . preg_quote( $m, '/' ) . ')([^\\s"\'&,;<>)]+)/i' => '$1' . $m,
			'/\\b[A-Fa-f0-9]{32,}\\b/'                                                               => $m,
			'/\\b[a-z0-9]{30,}\\b/'                                                               => $m,
		);
		foreach ( $rules as $re => $to ) {
			$next = preg_replace( $re, $to, $text );
			if ( null !== $next ) {
				$text = $next;
			}
		}
		// Long blobs mixing letters and digits (base64 / base64url keys).
		$next = preg_replace_callback(
			'/[A-Za-z0-9_\\-+\\/=]{32,}/',
			static function ( $hit ) use ( $m ) {
				$t = $hit[0];
				if ( preg_match( '/[0-9]/', $t ) && preg_match( '/[A-Za-z]/', $t ) && ! preg_match( '/^[a-z0-9_\\-\\/]+$/', $t ) ) {
					return $m;
				}
				return $t;
			},
			$text
		);
		return null === $next ? $text : $next;
	}

	/**
	 * Decide one row (the testable core of the POST handler; the nonce is
	 * checked by handle_post()).
	 *
	 * @param string $decision      approve or reject.
	 * @param string $approval_id   Approval id.
	 * @param bool   $confirm_stale Second confirm.
	 * @return array|true|WP_Error
	 */
	public static function decide( $decision, $approval_id, $confirm_stale = false ) {
		if ( 'reject' === $decision ) {
			return BT_MCP_Queue::reject( $approval_id );
		}
		if ( 'approve' === $decision ) {
			return BT_MCP_Queue::approve( $approval_id, $confirm_stale );
		}
		if ( 'send_email' === $decision ) {
			return BT_MCP_Mail_Hold::send_held( $approval_id );
		}
		if ( 'sweep' === $decision ) {
			return array( 'pending' => BT_MCP_Queue::reject_expired() );
		}
		if ( 'token' === $decision ) {
			return self::issue_token( $approval_id );
		}
		return new WP_Error( 'bt_mcp_bad_args', 'Unknown decision.' );
	}

	/**
	 * Issue a one-time approval_token for a pending row, for the owner to
	 * hand to the agent (Safe mode's interactive path). Designated admin
	 * only; bound to the parking user, tool and stored args; 60 minutes,
	 * single use. The token is shown once on this screen, never sent back
	 * through any MCP tool.
	 *
	 * @param string $approval_id Approval id.
	 * @return array|WP_Error {approval_token, expires_at}
	 */
	public static function issue_token( $approval_id ) {
		$can = BT_MCP_Queue::can_decide();
		if ( is_wp_error( $can ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $approval_id ), 'denied', $can->get_error_code() );
			return $can;
		}
		BT_MCP_Queue::sweep();
		$row = BT_MCP_Queue::get( $approval_id );
		if ( ! $row || ! in_array( $row['status'], array( 'pending', 'stale' ), true ) ) {
			return new WP_Error( 'bt_mcp_approval_not_pending', 'That row is not pending.', array( 'status' => 409 ) );
		}
		$args = BT_MCP_Queue::decrypt( $row['args_enc'] );
		if ( null === $args ) {
			return new WP_Error( 'bt_mcp_key_rotated', 'The stored arguments can no longer be decrypted. Reject this row.', array( 'status' => 409 ) );
		}
		// The token path must not skip the stale-target confirmation the
		// screen path requires: no token for a row whose target moved.
		$fresh = BT_MCP_Queue::row_target_shas( $row, $args );
		if ( is_wp_error( $fresh ) ) {
			BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), 'error', $fresh->get_error_code() );
			return new WP_Error( $fresh->get_error_code(), $fresh->get_error_message() . ' No token was issued.', array( 'status' => 409 ) );
		}
		if ( ! in_array( (string) $row['before_sha'], $fresh, true ) ) {
			BT_MCP_Queue::mark_stale( (string) $approval_id );
			BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), 'denied', 'bt_mcp_approval_stale' );
			return new WP_Error( 'bt_mcp_approval_stale', 'The target changed since the call was parked. Review the fresh before-state and approve on screen (confirming the change) instead of issuing a token.', array( 'status' => 409 ) );
		}
		$issued = BT_MCP_Capabilities::issue_approval( (int) $row['user_id'], (string) $row['tool_name'], $args );
		BT_MCP_Audit::log( 'bt-mcp/queue-token', array( 'id' => (string) $approval_id, 'tool' => $row['tool_name'] ), is_wp_error( $issued ) ? 'error' : 'ok', 'approval=' . $row['approval_id'] . ' rule=' . $row['rule'] );
		return $issued;
	}

	/**
	 * admin-post handler: nonce, then decide, then back to the screen.
	 */
	public static function handle_post() {
		check_admin_referer( self::ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$id       = isset( $_POST['approval_id'] ) ? sanitize_key( wp_unslash( $_POST['approval_id'] ) ) : '';
		$confirm  = ! empty( $_POST['confirm_stale'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$result = self::decide( $decision, $id, $confirm );
		$msg    = is_wp_error( $result ) ? $result->get_error_code() : ( is_array( $result ) && isset( $result['status'] ) ? (string) $result['status'] : 'done' );
		if ( is_wp_error( $result ) ) {
			// Carry the plain explanation across the redirect so the screen can show it.
			set_transient( 'bt_mcp_decision_error_' . (int) get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
		}
		if ( 'token' === $decision && is_array( $result ) && isset( $result['approval_token'] ) ) {
			// Shown once on the next screen load; never in the URL.
			set_transient( 'bt_mcp_issued_token_' . (int) get_current_user_id(), array( 'approval_id' => $id ) + $result, 5 * MINUTE_IN_SECONDS );
			$msg = 'token_issued';
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'bt_mcp_msg' => rawurlencode( $msg ) ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * One held email card: recipient, subject and body as plain text, with
	 * Send email and Decline.
	 *
	 * @param array       $row  Queue row.
	 * @param array|null  $args Decrypted message.
	 * @param true|WP_Error $can Whether the viewer may decide.
	 */
	private static function render_email_row( $row, $args, $can ) {
		$to = '';
		if ( is_array( $args ) ) {
			$to = isset( $args['to'] ) ? ( is_array( $args['to'] ) ? implode( ', ', array_map( 'strval', $args['to'] ) ) : (string) $args['to'] ) : '';
			$headers = isset( $args['headers'] ) ? $args['headers'] : array();
			$copy    = class_exists( 'BT_MCP_Mail_Hold' ) ? BT_MCP_Mail_Hold::display_copy_headers( $headers ) : '';
			if ( '' !== $copy ) {
				$to .= ( '' !== $to ? "\n" : '' ) . $copy;
			}
		}
		?>
		<div class="card" style="max-width:none">
			<h2><?php echo esc_html__( 'Held email', 'bt-mcp' ); ?> <small>(<?php echo esc_html( sprintf( __( 'rule %1$s, %2$s', 'bt-mcp' ), (string) $row['rule'], (string) $row['status'] ) ); ?>)</small></h2>
			<p><?php echo esc_html( __( (string) $row['reason'], 'bt-mcp' ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- stored English source string from a fixed set, translated at display. ?></p>
			<p><?php echo esc_html( sprintf( __( 'Parked %1$s UTC · expires %2$s UTC', 'bt-mcp' ), (string) $row['created_at'], (string) $row['expires_at'] ) ); ?></p>
			<?php if ( is_wp_error( $can ) ) : ?>
				<p><strong><?php echo esc_html__( 'Only the designated admin can read this held email.', 'bt-mcp' ); ?></strong></p>
			<?php elseif ( ! is_array( $args ) ) : ?>
				<p><strong><?php echo esc_html__( 'The held email cannot be decrypted (key_rotated). Decline it.', 'bt-mcp' ); ?></strong></p>
			<?php else : ?>
				<p><strong><?php echo esc_html__( 'To:', 'bt-mcp' ); ?></strong><br /><code style="white-space:pre-wrap"><?php echo esc_html( $to ); ?></code></p>
				<p><strong><?php echo esc_html__( 'Subject:', 'bt-mcp' ); ?></strong> <?php echo esc_html( isset( $args['subject'] ) ? (string) $args['subject'] : '' ); ?></p>
				<p><strong><?php echo esc_html__( 'Body:', 'bt-mcp' ); ?></strong></p>
				<pre style="white-space:pre-wrap"><?php echo esc_html( isset( $args['message'] ) ? (string) $args['message'] : '' ); ?></pre>
				<?php if ( ! empty( $args['attachments'] ) ) : ?>
					<p><strong><?php echo esc_html__( 'Attachments:', 'bt-mcp' ); ?></strong> <?php echo esc_html( implode( ', ', array_map( 'strval', (array) $args['attachments'] ) ) ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! is_wp_error( $can ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<input type="hidden" name="approval_id" value="<?php echo esc_attr( $row['approval_id'] ); ?>" />
				<button class="button button-primary" name="decision" value="send_email"><?php echo esc_html__( 'Send email', 'bt-mcp' ); ?></button>
				<button class="button" name="decision" value="reject"><?php echo esc_html__( 'Decline', 'bt-mcp' ); ?></button>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The screen.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$can  = BT_MCP_Queue::can_decide();
		$rows = BT_MCP_Queue::pending();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$msg    = isset( $_GET['bt_mcp_msg'] ) ? sanitize_key( wp_unslash( $_GET['bt_mcp_msg'] ) ) : '';
		$issued = get_transient( 'bt_mcp_issued_token_' . (int) get_current_user_id() );
		if ( false !== $issued ) {
			delete_transient( 'bt_mcp_issued_token_' . (int) get_current_user_id() );
		}
		$decision_error = get_transient( 'bt_mcp_decision_error_' . (int) get_current_user_id() );
		if ( false !== $decision_error ) {
			delete_transient( 'bt_mcp_decision_error_' . (int) get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1>Second Shift: Approvals</h1>
			<p>Mode: <strong><?php echo esc_html( BT_MCP_Capabilities::mode() ); ?></strong>. Parked calls expire after <?php echo esc_html( (string) BT_MCP_Queue::expiry_hours() ); ?> hours. Approving re-runs the original call as the original user with every gate on.</p>
			<?php if ( '' !== $msg ) : ?><div class="notice notice-info"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
			<?php if ( is_string( $decision_error ) && '' !== $decision_error ) : ?><div class="notice notice-error"><p><?php echo esc_html( $decision_error ); ?></p></div><?php endif; ?>
			<?php if ( is_array( $issued ) && isset( $issued['approval_token'] ) ) : ?><div class="notice notice-warning"><p>One-time approval_token for <code><?php echo esc_html( (string) $issued['approval_id'] ); ?></code> (valid until <?php echo esc_html( (string) $issued['expires_at'] ); ?>, once, only for that exact call). Give it to the agent yourself; it is shown only now: <code><?php echo esc_html( (string) $issued['approval_token'] ); ?></code></p></div><?php endif; ?>
			<?php if ( is_wp_error( $can ) ) : ?><div class="notice notice-warning"><p><?php echo esc_html( $can->get_error_message() ); ?></p></div><?php endif; ?>
			<?php if ( ! $rows ) : ?><p>Nothing is waiting.</p><?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				if ( isset( $row['type'] ) && 'email' === $row['type'] ) {
					$args = is_wp_error( $can ) ? null : BT_MCP_Queue::decrypt( $row['args_enc'] );
					self::render_email_row( $row, $args, $can );
					continue;
				}
				$args = BT_MCP_Queue::decrypt( $row['args_enc'] );
				$preview = null === $args ? null : BT_MCP_Undo::capture( $row['tool_name'], $args );
				if ( is_array( $preview ) ) {
					$preview_text = (string) wp_json_encode( $preview['state'], JSON_PRETTY_PRINT );
				} elseif ( is_wp_error( $preview ) ) {
					$preview_text = $preview->get_error_message();
				} else {
					$why          = BT_MCP_Undo::capture_unavailable( $row['tool_name'] );
					$preview_text = '' !== $why
						? 'The plugin behind ' . $row['tool_name'] . ' is missing or inactive (' . $why . '), so its state could not be read.'
						: 'nothing to capture';
				}
				?>
				<div class="card" style="max-width:none">
					<h2><?php echo esc_html( $row['tool_name'] ); ?> <small>(rule <?php echo esc_html( $row['rule'] ); ?>, <?php echo esc_html( $row['status'] ); ?>)</small></h2>
					<p><?php echo esc_html( __( (string) $row['reason'], 'bt-mcp' ) ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- stored English source string from a fixed set, translated at display. ?></p>
					<p>Target: <code><?php echo esc_html( $row['target'] ); ?></code> · parked <?php echo esc_html( $row['created_at'] ); ?> UTC · expires <?php echo esc_html( $row['expires_at'] ); ?> UTC</p>
					<?php if ( null === $args ) : ?>
						<p><strong>The stored arguments cannot be decrypted (key_rotated). Reject this row.</strong></p>
					<?php else : ?>
						<details><summary>Arguments (secrets masked)</summary><pre><?php echo esc_html( (string) wp_json_encode( self::display_args( $args ), JSON_PRETTY_PRINT ) ); ?></pre></details>
						<details><summary>Before-state now (fresh capture)</summary><pre><?php echo esc_html( $preview_text ); ?></pre></details>
					<?php endif; ?>
					<?php if ( ! is_wp_error( $can ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
						<?php wp_nonce_field( self::ACTION ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
						<input type="hidden" name="approval_id" value="<?php echo esc_attr( $row['approval_id'] ); ?>" />
						<?php if ( 'stale' === $row['status'] ) : ?><label><input type="checkbox" name="confirm_stale" value="1" /> The target changed since parking; run it anyway.</label><?php endif; ?>
						<button class="button button-primary" name="decision" value="approve">Approve</button>
						<button class="button" name="decision" value="reject">Reject</button>
						<button class="button" name="decision" value="token" title="For Safe mode: a one-time token you give the agent so it repeats this exact call itself.">Issue one-time token</button>
					</form>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<?php if ( ! is_wp_error( $can ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<p><button class="button" name="decision" value="sweep">Reject all expired</button></p>
			</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
