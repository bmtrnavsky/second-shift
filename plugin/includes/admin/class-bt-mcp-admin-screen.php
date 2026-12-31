<?php
/**
 * The Second Shift settings screen: Overview, Approvals, Other plugins,
 * Activity and Advanced on one page, with Dark, Light and Match device
 * looks saved per user.
 *
 * @package BT_MCP
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BT_MCP_Admin_Screen {

	const TABS = array( 'overview', 'approvals', 'plugins', 'activity', 'advanced' );

	/**
	 * Hook the screen assets and body class.
	 */
	public static function init() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Load styles and script only on this screen.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( 'settings_page_bt-mcp' !== $hook ) {
			return;
		}
		$base = plugin_dir_url( BT_MCP_FILE ) . 'includes/admin/assets/';
		wp_enqueue_style( 'bt-mcp-admin', $base . 'bt-mcp-admin.css', array(), BT_MCP_VERSION );
		wp_enqueue_script( 'bt-mcp-admin', $base . 'bt-mcp-admin.js', array(), BT_MCP_VERSION, true );
	}

	/**
	 * Body class that exists only on this screen, for the page background.
	 *
	 * @param string $classes Existing classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		if ( self::is_screen() ) {
			$classes .= ' bt-mcp-screen bt-mcp-look-' . self::look();
		}
		return $classes;
	}

	/**
	 * Whether the current admin request is this screen.
	 *
	 * @return bool
	 */
	private static function is_screen() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading the page address only.
		return 'options-general.php' === $pagenow && isset( $_GET['page'] ) && 'bt-mcp' === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Saved look for the current user: dark, light or auto (default dark).
	 *
	 * @return string
	 */
	public static function look() {
		$look = (string) get_user_meta( get_current_user_id(), 'bt_mcp_look', true );
		return in_array( $look, array( 'dark', 'light', 'auto' ), true ) ? $look : 'dark';
	}

	/**
	 * Current tab from the address, defaulting to overview.
	 *
	 * @return string
	 */
	private static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab display only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		return in_array( $tab, self::TABS, true ) ? $tab : 'overview';
	}

	/**
	 * Render the whole screen.
	 */
	public static function render() {
		$tab     = self::current_tab();
		$waiting = BT_MCP_Queue::pending_count_for_current_user();
		$notices = self::notices();
		?>
		<div class="ss" data-look="<?php echo esc_attr( self::look() ); ?>">
			<?php self::render_header( $waiting ); ?>
			<main class="ss-main">
				<?php echo $notices; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress notice markup from settings_errors(). ?>
				<?php
				switch ( $tab ) {
					case 'approvals':
						self::render_approvals();
						break;
					case 'plugins':
						self::render_plugins();
						break;
					case 'activity':
						self::render_activity();
						break;
					case 'advanced':
						self::render_advanced();
						break;
					default:
						self::render_overview();
				}
				self::render_savebar();
				?>
				<p class="ss-savedline" id="ss-savedline" aria-live="polite"></p>
				<footer class="ss-footer">
					<a href="https://bradtrnavsky.com/work-with-me/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Work with me', 'bt-mcp' ); ?></a>
				</footer>
			</main>
		</div>
		<?php
	}

	/**
	 * Screen notices from save results and site conditions, rendered once
	 * inside the visible notice area (outside the header).
	 *
	 * @return string
	 */
	private static function notices() {
		$errors = BT_MCP_Admin::screen_notices();
		if ( ! $errors && function_exists( 'get_settings_errors' ) ) {
			// Direct renders in tests bypass admin_init capture.
			$errors = get_settings_errors( 'bt_mcp' );
		}
		$out = '';
		foreach ( $errors as $error ) {
			$type = isset( $error['type'] ) && in_array( $error['type'], array( 'error', 'success', 'warning', 'info' ), true ) ? $error['type'] : 'error';
			$out .= '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p><strong>' . esc_html( isset( $error['message'] ) ? (string) $error['message'] : '' ) . '</strong></p></div>';
		}
		if ( class_exists( 'BT_MCP_Mail_Hold' ) && BT_MCP_Mail_Hold::wp_mail_replaced() ) {
			$out .= '<div class="notice notice-warning"><p>' . esc_html__( "A plugin has replaced WordPress's wp_mail() function. Second Shift's email hold cannot hold or review email on this site.", 'bt-mcp' ) . '</p></div>';
		}
		if ( ! BT_MCP_Admin::yolo_backup_provider_active() ) {
			$out .= '<div class="notice notice-warning"><p>' . esc_html__( 'No backup plugin is active. Install UpdraftPlus so nightly YOLO changes have a backup to roll back to.', 'bt-mcp' ) . '</p></div>';
		}
		// Core common.js moves .notice after .wp-header-end when present; keep it inside this area.
		return '<div class="ss-notices"><span class="wp-header-end" hidden></span>' . $out . '</div>';
	}

	/**
	 * Header with the brand, status chips, look picker and tabs.
	 *
	 * @param int $waiting Waiting approvals.
	 */
	private static function render_header( $waiting ) {
		$tab  = self::current_tab();
		$look = self::look();
		?>
		<header class="ss-header">
			<div class="ss-inner">
				<div class="ss-brand">
					<svg width="44" height="44" viewBox="0 0 44 44" aria-hidden="true"><path d="M27 5a17 17 0 1 0 12 24A15 15 0 0 1 27 5z" fill="#3DC4B6"/><circle cx="36" cy="12" r="2" fill="#fff"/><circle cx="31" cy="20" r="1.4" fill="#fff"/></svg>
					<div class="ss-brand-text">
						<h1><?php esc_html_e( 'Second Shift', 'bt-mcp' ); ?></h1>
						<p><?php esc_html_e( "Your site's night crew", 'bt-mcp' ); ?></p>
					</div>
					<div class="ss-chips">
						<?php
						$health = self::health_status();
						$backup = self::backup_status();
						?>
						<span class="ss-chip"><?php self::chip_icon( $health['state'] ); ?><?php echo esc_html( $health['label'] ); ?></span>
						<span class="ss-chip"><?php self::chip_icon( $backup['state'] ); ?><?php echo esc_html( $backup['label'] ); ?></span>
					</div>
				</div>
				<form method="post" class="ss-look-form" id="bt-mcp-look-form">
					<?php wp_nonce_field( 'bt_mcp_save_look' ); ?>
					<div class="ss-looks" role="radiogroup" aria-label="<?php esc_attr_e( 'Look', 'bt-mcp' ); ?>">
						<?php
						$looks = array( 'dark' => __( 'Dark', 'bt-mcp' ), 'light' => __( 'Light', 'bt-mcp' ), 'auto' => __( 'Match device', 'bt-mcp' ) );
						foreach ( $looks as $key => $label ) :
							?>
							<label class="<?php echo $look === $key ? 'is-on' : ''; ?>">
								<input type="radio" name="bt_mcp_look" value="<?php echo esc_attr( $key ); ?>" <?php checked( $look, $key ); ?> />
								<?php echo esc_html( $label ); ?>
							</label>
						<?php endforeach; ?>
					</div>
					<button type="submit" name="bt_mcp_save_look" class="button nojs-save ss-look-save" value="1"><?php esc_html_e( 'Save look', 'bt-mcp' ); ?></button>
				</form>
				<?php self::render_tabs( $tab, $waiting ); ?>
			</div>
		</header>
		<?php
	}

	/**
	 * Status icon for a header chip: ok (check), broken (warning) or neutral.
	 *
	 * @param string $state ok, broken or unknown.
	 */
	private static function chip_icon( $state ) {
		if ( 'ok' === $state ) {
			echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="var(--hacc)" stroke-width="2" aria-hidden="true"><path d="M3 8.5l3.2 3.2L13 5"/></svg>';
			return;
		}
		if ( 'broken' === $state ) {
			echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="#F2D184" stroke-width="2" aria-hidden="true"><path d="M8 3v6M8 12v.5"/></svg>';
			return;
		}
		echo '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="var(--hmut)" stroke-width="2" aria-hidden="true"><circle cx="8" cy="8" r="5.5"/><path d="M5.5 8h5"/></svg>';
	}

	/**
	 * Tabs.
	 *
	 * @param string $tab     Current tab.
	 * @param int    $waiting Waiting count.
	 */
	private static function render_tabs( $tab, $waiting ) {
		$tabs = array(
			'overview'  => __( 'Overview', 'bt-mcp' ),
			'approvals' => __( 'Approvals', 'bt-mcp' ),
			'plugins'   => __( 'Other plugins', 'bt-mcp' ),
			'activity'  => __( 'Activity', 'bt-mcp' ),
			'advanced'  => __( 'Advanced', 'bt-mcp' ),
		);
		echo '<nav class="nav-tab-wrapper ss-tabs" aria-label="' . esc_attr__( 'Second Shift', 'bt-mcp' ) . '">';
		foreach ( $tabs as $key => $label ) {
			$url  = add_query_arg( array( 'page' => 'bt-mcp', 'tab' => $key ), admin_url( 'options-general.php' ) );
			$cur  = $tab === $key ? ' is-current' : '';
			$aria = $tab === $key ? ' page' : '';
			echo '<a class="nav-tab ss-tab' . esc_attr( $cur ) . '" href="' . esc_url( $url ) . '"' . ( $aria ? ' aria-current="page"' : '' ) . '>';
			echo esc_html( $label );
			if ( 'approvals' === $key && $waiting > 0 ) {
				echo '<span class="count">' . esc_html( (string) $waiting ) . '</span>';
			}
			echo '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Plain health state and label for the header chip.
	 *
	 * @return array{state:string,label:string}
	 */
	private static function health_status() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the recheck button is a plain link.
		if ( isset( $_GET['check'] ) ) {
			delete_transient( 'bt_mcp_screen_health' );
		}
		$cached = get_transient( 'bt_mcp_screen_health' );
		if ( ! is_array( $cached ) ) {
			$snap   = BT_MCP_Site_Check::snapshot( BT_MCP_Site_Check::targets() );
			$state  = isset( $snap['state'] ) ? (string) $snap['state'] : ( BT_MCP_Site_Check::is_broken( $snap ) ? 'failed' : 'ok' );
			$cached = array(
				'site' => 'failed' === $state ? 'broken' : ( 'unknown' === $state ? 'unknown' : 'ok' ),
				'at'   => time(),
			);
			set_transient( 'bt_mcp_screen_health', $cached, 5 * MINUTE_IN_SECONDS );
		}
		$site = isset( $cached['site'] ) ? (string) $cached['site'] : 'ok';
		if ( 'broken' === $site ) {
			return array( 'state' => 'broken', 'label' => __( 'Site needs a look', 'bt-mcp' ) );
		}
		if ( 'unknown' === $site ) {
			return array( 'state' => 'unknown', 'label' => __( 'Site could not be checked — click Check again', 'bt-mcp' ) );
		}
		return array( 'state' => 'ok', 'label' => __( 'Site is healthy', 'bt-mcp' ) );
	}

	/**
	 * Plain state and label for the latest backup, if one exists.
	 *
	 * @return array{state:string,label:string}
	 */
	private static function backup_status() {
		if ( ! class_exists( 'BT_MCP_Yolo_Night' ) ) {
			return array( 'state' => 'unknown', 'label' => __( 'No backup plugin', 'bt-mcp' ) );
		}
		$provider = BT_MCP_Yolo_Night::provider();
		if ( ! $provider ) {
			return array( 'state' => 'unknown', 'label' => __( 'No backup plugin', 'bt-mcp' ) );
		}
		$features = $provider->features();
		if ( empty( $features['full_snapshots'] ) || ! method_exists( $provider, 'sets' ) ) {
			return array( 'state' => 'unknown', 'label' => __( 'No backup plugin', 'bt-mcp' ) );
		}
		$sets   = $provider->sets();
		$newest = 0;
		foreach ( (array) $sets as $set ) {
			$newest = max( $newest, isset( $set['timestamp'] ) ? (int) $set['timestamp'] : 0 );
		}
		if ( $newest <= 0 ) {
			return array( 'state' => 'unknown', 'label' => __( 'No backup yet', 'bt-mcp' ) );
		}
		$today = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : date_i18n( 'Y-m-d' );
		$day   = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $newest ) : date_i18n( 'Y-m-d', $newest );
		if ( $day === $today ) {
			$when = function_exists( 'wp_date' ) ? wp_date( 'g:i A', $newest ) : date_i18n( 'g:i A', $newest );
			return array( 'state' => 'ok', 'label' => sprintf( __( 'Backed up %s', 'bt-mcp' ), $when ) );
		}
		$backup_year = function_exists( 'wp_date' ) ? wp_date( 'Y', $newest ) : date_i18n( 'Y', $newest );
		$fmt         = $backup_year === substr( $today, 0, 4 ) ? 'M j, g:i A' : 'M j, Y, g:i A';
		$when        = function_exists( 'wp_date' ) ? wp_date( $fmt, $newest ) : date_i18n( $fmt, $newest );
		return array( 'state' => 'ok', 'label' => sprintf( __( 'Backed up %s', 'bt-mcp' ), $when ) );
	}

	/**
	 * Sticky save bar, shown by the script when a tracked form changed.
	 */
	private static function render_savebar() {
		$has_backup = BT_MCP_Admin::yolo_backup_provider_active();
		?>
		<div class="ss-savebar" id="ss-savebar" hidden>
			<?php if ( ! $has_backup ) : ?>
				<input type="hidden" form="bt-mcp-mode-form" name="bt_mcp_yolo_owner_confirm" value="1" />
			<?php endif; ?>
			<div id="ss-savebar-yolo" hidden>
				<label>
					<input type="checkbox" id="ss-savebar-yolo-box" form="bt-mcp-mode-form" name="bt_mcp_yolo_confirm" value="1" />
					<span>
						<?php
						echo esc_html( $has_backup
							? __( "Turn on YOLO. I have a backup, and I know some changes can't be undone.", 'bt-mcp' )
							: __( "Turn on YOLO. I made a full backup of my site's files and database from my web host (WordPress's export is not a full backup), and I know some changes can't be undone.", 'bt-mcp' ) );
						?>
					</span>
				</label>
				<?php if ( ! BT_MCP_Mail_File_Switches::is_on( 'snippet_tools_off' ) ) : ?>
					<p class="ss-warn"><span><?php self::snippet_warning(); ?></span></p>
				<?php endif; ?>
			</div>
			<span class="ss-savebar-text" id="ss-savebar-text"><?php esc_html_e( 'You have unsaved changes', 'bt-mcp' ); ?></span>
			<span class="ss-savebar-err" id="ss-savebar-err" aria-live="polite"></span>
			<button type="button" class="button button-primary" id="ss-save-btn"><?php esc_html_e( 'Save changes', 'bt-mcp' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Save button visible when scripts are off.
	 *
	 * @param string $name  Submit field name.
	 * @param string $label Button label.
	 */
	private static function save_button( $name, $label = '' ) {
		$label = '' === $label ? __( 'Save changes', 'bt-mcp' ) : $label;
		echo '<div class="ss-actions nojs-save">';
		echo '<button type="submit" name="' . esc_attr( $name ) . '" class="button button-primary" value="1">' . esc_html( $label ) . '</button>';
		echo '</div>';
	}

	/* ---------------------------------------------------------------- */
	/* Overview                                                         */
	/* ---------------------------------------------------------------- */

	/**
	 * Overview tab.
	 */
	private static function render_overview() {
		$mode    = BT_MCP_Capabilities::mode();
		$waiting = BT_MCP_Queue::pending_count_for_current_user();
		?>
		<div class="ss-stack">
			<?php if ( $waiting > 0 ) : ?>
				<div class="ss-waiting">
					<p><?php echo esc_html( sprintf( _n( '%d thing is waiting for you', '%d things are waiting for you', $waiting, 'bt-mcp' ), $waiting ) ); ?></p>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'approvals' ), admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Review now', 'bt-mcp' ); ?></a>
				</div>
			<?php endif; ?>
			<?php self::ov_mode_card( $mode ); ?>
			<div class="ss-grid">
				<div class="ss-col-main">
					<?php
					if ( 'yolo' === $mode ) {
						self::ov_yolo_card();
					}
					self::ov_mode_info_card( $mode );
					self::ov_extras_card( $mode );
					self::ov_locked_card();
					?>
				</div>
				<div class="ss-col-side">
					<?php
					self::ov_last_night_card();
					self::ov_connection_card();
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Three mode buttons.
	 *
	 * @param string $mode Current mode.
	 */
	private static function ov_mode_card( $mode ) {
		$locked = BT_MCP_Capabilities::mode_locked();
		$modes  = array(
			'safe'  => array( __( 'Safe', 'bt-mcp' ), __( 'Most careful', 'bt-mcp' ), __( 'Asks before anything risky, and before most design and plugin changes.', 'bt-mcp' ) ),
			'smart' => array( __( 'Smart', 'bt-mcp' ), __( 'Recommended', 'bt-mcp' ), __( 'Gets on with everyday work. Asks about the few things that are hard to undo.', 'bt-mcp' ) ),
			'yolo'  => array( __( 'YOLO', 'bt-mcp' ), __( 'Overnight', 'bt-mcp' ), __( 'Works all night without you. Backs up first and fixes what breaks.', 'bt-mcp' ) ),
		);
		?>
		<section class="card ss-card" aria-labelledby="mode-h">
			<h2 class="ss-h2" id="mode-h"><?php esc_html_e( 'How much can your agent do on its own?', 'bt-mcp' ); ?></h2>
			<?php if ( $locked ) : ?>
				<p class="ss-muted"><?php esc_html_e( 'The mode is fixed by the BT_MCP_MODE setting in wp-config.php, so it cannot be changed here.', 'bt-mcp' ); ?></p>
			<?php endif; ?>
			<form method="post" id="bt-mcp-mode-form" class="ss-track" data-submit-name="bt_mcp_save_mode">
				<?php wp_nonce_field( 'bt_mcp_save_mode' ); ?>
				<div class="ss-modes" role="radiogroup" aria-labelledby="mode-h">
					<?php foreach ( $modes as $key => $info ) : ?>
						<label class="ss-mode<?php echo $mode === $key ? ' is-on' : ''; ?>">
							<input type="radio" name="bt_mcp_mode" value="<?php echo esc_attr( $key ); ?>" <?php checked( $mode, $key ); ?> <?php disabled( $locked ); ?> />
							<span class="ss-mode-head">
								<span class="ss-mode-name"><?php echo esc_html( $info[0] ); ?></span>
								<span class="ss-mode-tag" data-tag="<?php echo esc_attr( $info[1] ); ?>"><?php echo esc_html( $mode === $key ? __( 'Selected', 'bt-mcp' ) : $info[1] ); ?></span>
							</span>
							<span class="ss-mode-text"><?php echo esc_html( $info[2] ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php self::ov_mode_confirm_fields( $mode, $locked ); ?>
				<?php if ( ! $locked ) : ?>
					<?php self::save_button( 'bt_mcp_save_mode' ); ?>
				<?php endif; ?>
			</form>
			<?php if ( self::is_upgraded_site() ) : ?>
				<p class="ss-muted" style="margin:10px 0 0"><?php esc_html_e( 'YOLO replaces the old full-autonomy checkbox: it runs nearly everything, and the stop list still waits.', 'bt-mcp' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Whether this site upgraded from an earlier version that had the old
	 * full-autonomy checkbox.
	 *
	 * @return bool
	 */
	private static function is_upgraded_site() {
		return '1' === (string) get_option( 'bt_mcp_upgraded_from_legacy', '' )
			|| false !== get_option( 'bt_mcp_admin_autonomy', false );
	}

	/**
	 * YOLO confirm and backup fields. When YOLO is already on, the previous
	 * acknowledgment stands and saving other changes does not re-ask.
	 *
	 * @param string $mode   Current mode.
	 * @param bool   $locked Mode pinned by constant.
	 */
	private static function ov_mode_confirm_fields( $mode, $locked ) {
		if ( $locked ) {
			return;
		}
		if ( 'yolo' === $mode ) {
			$ack = BT_MCP_Yolo_Night::backup_ack();
			echo '<input type="hidden" name="bt_mcp_yolo_confirm" value="1" />';
			echo '<input type="hidden" name="bt_mcp_yolo_backup" value="' . esc_attr( $ack ) . '" />';
			if ( 'owner_confirmed' === $ack ) {
				echo '<input type="hidden" name="bt_mcp_yolo_owner_confirm" value="1" />';
			}
			return;
		}
		echo '<div class="ss-yolo-confirm nojs-yolo-confirm">';
		BT_MCP_Admin::yolo_backup_fields( BT_MCP_Admin::yolo_backup_provider_active(), false );
		if ( ! BT_MCP_Mail_File_Switches::is_on( 'snippet_tools_off' ) ) {
			echo '<p class="ss-warn"><span>';
			self::snippet_warning();
			echo '</span></p>';
		}
		echo '</div>';
	}

	/**
	 * YOLO switches, shown only while YOLO is the mode.
	 */
	private static function ov_yolo_card() {
		$all    = BT_MCP_Yolo_Switches::all();
		$labels = BT_MCP_Yolo_Switches::labels();
		$notes  = array(
			'content'          => __( 'Posts, pages, media, menus and SEO titles', 'bt-mcp' ),
			'design'           => __( 'Themes, templates, colors and CSS', 'bt-mcp' ),
			'plugins'          => __( 'Rolls back an update that breaks the site', 'bt-mcp' ),
			'plugin_delete'    => __( 'Only with a fresh backup', 'bt-mcp' ),
			'snippets'         => __( 'Risky code still asks', 'bt-mcp' ),
			'permanent_delete' => __( 'Skips the trash', 'bt-mcp' ),
			'settings'         => __( 'Never admin accounts', 'bt-mcp' ),
			'bridge'           => __( 'Stores, forms and SEO tools', 'bt-mcp' ),
		);
		?>
		<section class="card ss-card" aria-labelledby="sw-h">
			<h2 class="ss-h2" id="sw-h" style="margin-bottom:0"><?php esc_html_e( 'What YOLO can do without asking', 'bt-mcp' ); ?></h2>
			<p class="ss-note"><?php esc_html_e( 'Turn one off and the agent asks you first. It can still do it once you approve.', 'bt-mcp' ); ?></p>
			<form method="post" id="bt-mcp-yolo-form" class="ss-track" data-submit-name="bt_mcp_save_yolo_switches">
				<?php wp_nonce_field( 'bt_mcp_save_yolo_switches' ); ?>
				<?php foreach ( $labels as $key => $label ) : ?>
					<?php $on = ! empty( $all[ $key ] ); ?>
					<label class="ss-switch-row">
						<span class="ss-switch-text">
							<span class="ss-switch-name"><?php echo esc_html( $label ); ?></span>
							<span class="ss-switch-note"><?php echo esc_html( isset( $notes[ $key ] ) ? $notes[ $key ] : '' ); ?></span>
						</span>
						<span class="ss-switch-state<?php echo $on ? ' is-on' : ''; ?>"><?php echo esc_html( $on ? __( 'On', 'bt-mcp' ) : __( 'Asks', 'bt-mcp' ) ); ?></span>
						<input class="sw ss-sw" type="checkbox" role="switch" name="bt_mcp_yolo_switches[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $on ); ?> />
					</label>
					<?php if ( 'snippets' === $key ) : ?>
						<p class="ss-warn"><span><?php self::snippet_warning(); ?></span></p>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php self::save_button( 'bt_mcp_save_yolo_switches', __( 'Save switches', 'bt-mcp' ) ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * What the current mode asks about.
	 *
	 * @param string $mode Current mode.
	 */
	private static function ov_mode_info_card( $mode ) {
		if ( 'yolo' === $mode ) {
			return;
		}
		if ( 'smart' === $mode ) {
			?>
			<section class="card ss-card">
				<h2 class="ss-h2-tight"><?php esc_html_e( 'What Smart asks about', 'bt-mcp' ); ?></h2>
				<ul style="margin:0;padding-left:20px;display:flex;flex-direction:column;gap:8px">
					<li><?php esc_html_e( 'Installing or deleting a plugin, or installing a theme', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( "Updating a plugin or theme when there's no recent backup", 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Deleting content for good, skipping the trash, deleting a menu with more than 200 items, or deleting a large set of terms or meta', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'PHP and JavaScript snippets (unless the switch below is on), HTML that WordPress\'s safe-HTML check would change, and any snippet the scan stops or cannot read', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'HTML from outside the site team, such as visitor comments, low-role users or off-site pages', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Passwords, emails and role changes, admin accounts and the site admin email', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Site-wide SEO and cache settings, and an author\'s social profiles', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Restoring a backup snapshot', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( "Running a scheduled job that isn't one WordPress runs itself", 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Money, customer emails and user deletion, in every mode', 'bt-mcp' ); ?></li>
					<li><?php esc_html_e( 'Actions from other plugins that change something important, and anything you set to Ask', 'bt-mcp' ); ?></li>
				</ul>
				<p class="ss-muted" style="margin:12px 0 0"><?php esc_html_e( 'Anything else runs; you can undo most changes. A call also waits if its before-state cannot be saved.', 'bt-mcp' ); ?></p>
			</section>
			<?php
			return;
		}
		?>
		<section class="card ss-card">
			<h2 class="ss-h2-tight"><?php esc_html_e( 'What Safe asks about', 'bt-mcp' ); ?></h2>
			<p style="margin:0"><?php esc_html_e( 'Everything Smart asks about, plus turning plugins on or off, switching themes, code snippets and design changes. Good for the first week with a new agent.', 'bt-mcp' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Skip the extra checks switches.
	 *
	 * @param string $mode Current mode.
	 */
	private static function ov_extras_card( $mode ) {
		$all  = BT_MCP_Mail_File_Switches::all();
		$rows = array(
			'customer_email' => array( __( 'Send customer emails without asking', 'bt-mcp' ), __( 'Order updates, receipts and emails your agent writes', 'bt-mcp' ) ),
		);
		if ( 'smart' === $mode ) {
			$rows['run_php_js'] = array( __( 'Run PHP and JavaScript without asking', 'bt-mcp' ), __( 'Clean PHP and JavaScript snippets still wait after outside content', 'bt-mcp' ) );
		}
		if ( 'yolo' === $mode ) {
			$rows['snippet_email'] = array( __( 'Let snippets send email', 'bt-mcp' ), __( 'A snippet can keep sending for as long as it is on', 'bt-mcp' ) );
			$rows['snippet_files'] = array( __( 'Let snippets write files', 'bt-mcp' ), __( 'A file can hold code that Second Shift never checks', 'bt-mcp' ) );
		}
		$rows['snippet_tools_off'] = array( __( 'Turn off code snippet tools', 'bt-mcp' ), __( 'Your agent cannot use the snippet tools. Snippets already running keep working.', 'bt-mcp' ) );
		?>
		<section class="card ss-card" aria-labelledby="more-h">
			<h2 class="ss-h2" id="more-h" style="margin-bottom:0"><?php esc_html_e( 'Skip the extra checks', 'bt-mcp' ); ?></h2>
			<p class="ss-note"><?php esc_html_e( 'These start off. Turn one on to change what your agent can do without you.', 'bt-mcp' ); ?></p>
			<form method="post" id="bt-mcp-extras-form" class="ss-track" data-submit-name="bt_mcp_save_extra_switches">
				<?php wp_nonce_field( 'bt_mcp_save_extra_switches' ); ?>
				<?php if ( 'yolo' === $mode ) : ?>
					<input type="hidden" name="bt_mcp_extras_yolo" value="1" />
				<?php endif; ?>
				<?php foreach ( $rows as $key => $info ) : ?>
					<?php $on = ! empty( $all[ $key ] ); ?>
					<?php $off_state = 'snippet_tools_off' === $key ? __( 'Off', 'bt-mcp' ) : __( 'Asks', 'bt-mcp' ); ?>
					<label class="ss-switch-row" data-off-state="<?php echo esc_attr( $off_state ); ?>">
						<span class="ss-switch-text">
							<span class="ss-switch-name"><?php echo esc_html( $info[0] ); ?></span>
							<span class="ss-switch-note"><?php echo esc_html( $info[1] ); ?></span>
						</span>
						<span class="ss-switch-state<?php echo $on ? ' is-on' : ''; ?>"><?php echo esc_html( $on ? __( 'On', 'bt-mcp' ) : $off_state ); ?></span>
						<input class="sw ss-sw" type="checkbox" role="switch" name="bt_mcp_extra_switches[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $on ); ?> />
					</label>
					<?php if ( 'snippet_tools_off' === $key ) : ?>
						<p class="ss-warn"><span><?php self::snippet_warning(); ?></span></p>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php self::save_button( 'bt_mcp_save_extra_switches', __( 'Save switches', 'bt-mcp' ) ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * The owner-facing warning shown by the snippet switches and the YOLO
	 * confirm: turn the agent's snippet tools off unless a build needs them.
	 */
	private static function snippet_warning() {
		esc_html_e( 'For better security, turn off snippet tools unless you are actively building something that needs them. Snippets you are already running will keep working.', 'bt-mcp' );
	}

	/**
	 * Always asks list.
	 */
	private static function ov_locked_card() {
		$locked = array(
			__( 'Anything that moves money', 'bt-mcp' ),
			__( 'Admin accounts and the site admin email', 'bt-mcp' ),
			__( 'Deleting any user', 'bt-mcp' ),
			__( "Second Shift's own settings", 'bt-mcp' ),
		);
		?>
		<section class="card ss-card">
			<h2 class="ss-h2-tight"><?php esc_html_e( 'Always asks you', 'bt-mcp' ); ?></h2>
			<p class="ss-muted" style="margin:0 0 12px"><?php esc_html_e( 'In every mode. No switch changes these.', 'bt-mcp' ); ?></p>
			<ul class="ss-list">
				<?php foreach ( $locked as $line ) : ?>
					<li>
						<svg width="18" height="18" viewBox="0 0 18 18" fill="none" stroke="var(--leadtx)" stroke-width="2" aria-hidden="true"><rect x="3" y="8" width="12" height="8" rx="2"/><path d="M6 8V5.5a3 3 0 0 1 6 0V8"/></svg>
						<span><?php echo esc_html( $line ); ?></span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="ss-muted" style="margin:12px 0 0"><?php esc_html_e( 'You can let one money or email action run by itself under Other plugins.', 'bt-mcp' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Last night summary from the audit log.
	 */
	private static function ov_last_night_card() {
		$since   = class_exists( 'BT_MCP_Morning_Report' ) ? BT_MCP_Morning_Report::since() : time() - DAY_IN_SECONDS;
		$uid     = (int) get_current_user_id();
		$owner   = $uid > 0 && $uid === (int) BT_MCP_Capabilities::admin_user_id();
		$rows    = BT_MCP_Activity::rows( 'all', 200, $owner ? 0 : $uid );
		$catalog = bt_mcp_get_tool_catalog();
		$done    = 0;
		$rolled  = 0;
		$lines   = array();
		foreach ( $rows as $row ) {
			if ( $row['sort'] < $since || ! empty( $row['noop'] ) ) {
				continue;
			}
			$tool   = isset( $row['tool'] ) ? (string) $row['tool'] : '';
			$writes = ! empty( $catalog[ $tool ]['writes'] );
			if ( 'rolled_back' === $row['state_key'] ) {
				++$rolled;
			} elseif ( 'done' === $row['state_key'] && $writes ) {
				++$done;
			} else {
				continue;
			}
			if ( count( $lines ) < 4 ) {
				$lines[] = $row;
			}
		}
		$summary = $rolled > 0
			? sprintf( __( '%1$d changes made, %2$d rolled back', 'bt-mcp' ), $done, $rolled )
			: sprintf( __( '%d changes made', 'bt-mcp' ), $done );
		?>
		<section class="ss-night">
			<h2><?php esc_html_e( 'Last night', 'bt-mcp' ); ?></h2>
			<p class="ss-night-sub"><?php echo esc_html( $summary ); ?></p>
			<?php if ( $lines ) : ?>
				<ol>
					<?php foreach ( $lines as $row ) : ?>
						<li>
							<span class="ss-night-time"><?php echo esc_html( $row['time'] ); ?></span>
							<span><?php echo esc_html( $row['what'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php else : ?>
				<p class="ss-night-sub" style="margin:0"><?php esc_html_e( 'No changes from your agent yet.', 'bt-mcp' ); ?></p>
			<?php endif; ?>
			<a class="button ss-btn" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'activity' ), admin_url( 'options-general.php' ) ) ); ?>" style="color:#EDF2F8;border-color:#8793A6;background:transparent"><?php esc_html_e( 'See everything', 'bt-mcp' ); ?></a>
		</section>
		<?php
	}

	/**
	 * Connection check card.
	 */
	private static function ov_connection_card() {
		$checks = BT_MCP_Admin::preflight();
		$rows   = array(
			array(
				'key'     => 'adapter',
				'ok'      => __( 'The MCP Adapter is on', 'bt-mcp' ),
				'fail'    => __( 'The MCP Adapter is off', 'bt-mcp' ),
				'fix'     => __( 'Install and activate the MCP Adapter plugin.', 'bt-mcp' ),
			),
			array(
				'key'     => 'own_server',
				'ok'      => __( 'The connection address is registered', 'bt-mcp' ),
				'fail'    => __( 'The connection address is not registered', 'bt-mcp' ),
				'fix'     => __( 'Activate the MCP Adapter and set permalinks to a pretty option.', 'bt-mcp' ),
			),
			array(
				'key'     => 'auth_header',
				'ok'      => __( "Your web host isn't blocking the agent", 'bt-mcp' ),
				'fail'    => __( 'Your web host is blocking the agent', 'bt-mcp' ),
				'fix'     => __( 'Ask your host to pass the Authorization header, or add the rewrite rule in the connect guide.', 'bt-mcp' ),
				'unk'     => __( 'Web host sign-in header not checked yet', 'bt-mcp' ),
				'unk_fix' => __( 'No sign-in request on this page, so this cannot be confirmed here. Connect once with an Application Password to check it.', 'bt-mcp' ),
			),
			array(
				'key'     => 'connecting_user',
				'ok'      => __( 'An account is allowed to connect', 'bt-mcp' ),
				'fail'    => __( 'No account is allowed to connect', 'bt-mcp' ),
				'fix'     => __( 'Add at least one account under Advanced.', 'bt-mcp' ),
				'note_ok' => true,
			),
			array(
				'key'     => 'abilities',
				'ok'      => __( 'WordPress has the Abilities API', 'bt-mcp' ),
				'fail'    => __( 'WordPress is missing the Abilities API', 'bt-mcp' ),
				'fix'     => __( 'Upgrade WordPress so the Abilities API exists.', 'bt-mcp' ),
			),
			array(
				'key'     => 'well_known',
				'ok'      => __( 'Nothing else claims the connection address', 'bt-mcp' ),
				'fail'    => __( 'Another plugin claims the connection address', 'bt-mcp' ),
				'fix'     => __( 'Turn off the plugin or server that claims /wp-json/bt-mcp/mcp; Second Shift and the MCP Adapter must stay on.', 'bt-mcp' ),
			),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the recheck button is a plain link.
		$checked = isset( $_GET['check'] ) ? __( 'Checked just now.', 'bt-mcp' ) : '';
		?>
		<section class="card ss-card">
			<h2 class="ss-h2"><?php esc_html_e( 'Connection check', 'bt-mcp' ); ?></h2>
			<ul class="ss-list">
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$check   = isset( $checks[ $row['key'] ] ) ? $checks[ $row['key'] ] : array( 'ok' => false );
					$ok      = ! empty( $check['ok'] );
					$unknown = array_key_exists( 'ok', $check ) && null === $check['ok'];
					?>
					<li>
						<?php if ( $ok ) : ?>
							<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="var(--leadtx)" stroke-width="2" role="img" aria-label="<?php esc_attr_e( 'OK', 'bt-mcp' ); ?>"><path d="M3 8.5l3.2 3.2L13 5"/></svg>
							<span><?php echo esc_html( $row['ok'] ); ?><?php if ( ! empty( $row['note_ok'] ) && ! empty( $check['note'] ) ) : ?> <span class="ss-muted">— <?php echo esc_html( (string) $check['note'] ); ?></span><?php endif; ?></span>
						<?php elseif ( $unknown ) : ?>
							<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="var(--mut)" stroke-width="2" role="img" aria-label="<?php esc_attr_e( 'Not checked', 'bt-mcp' ); ?>"><path d="M3 8h10"/></svg>
							<span><strong><?php echo esc_html( isset( $row['unk'] ) ? $row['unk'] : $row['fail'] ); ?></strong><br><?php echo esc_html( isset( $row['unk_fix'] ) ? $row['unk_fix'] : __( 'Test a connection to confirm.', 'bt-mcp' ) ); ?></span>
						<?php else : ?>
							<svg width="18" height="18" viewBox="0 0 16 16" fill="none" stroke="var(--warntx)" stroke-width="2" role="img" aria-label="<?php esc_attr_e( 'Needs a fix', 'bt-mcp' ); ?>"><path d="M8 2v8M8 13v.5"/></svg>
							<span><strong><?php echo esc_html( $row['fail'] ); ?></strong><br><?php echo esc_html( $row['fix'] ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<a class="button" style="margin-top:16px" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'overview', 'check' => '1' ), admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Check again', 'bt-mcp' ); ?></a>
			<p class="ss-muted" aria-live="polite" style="margin:8px 0 0"><?php echo esc_html( $checked ); ?></p>
		</section>
		<?php
	}

	/* ---------------------------------------------------------------- */
	/* Approvals                                                        */
	/* ---------------------------------------------------------------- */

	/**
	 * Approvals tab.
	 */
	private static function render_approvals() {
		$can      = BT_MCP_Queue::can_decide();
		$per_page = BT_MCP_Queue::CAP_PENDING;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- page number only.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$uid   = (int) get_current_user_id();
		$owner = $uid > 0 && $uid === (int) BT_MCP_Capabilities::admin_user_id();
		if ( $owner ) {
			$rows = BT_MCP_Queue::pending( $per_page, ( $paged - 1 ) * $per_page );
			$n    = BT_MCP_Queue::pending_count();
		} else {
			$rows = array_values( array_filter( BT_MCP_Queue::pending( $per_page ), static function ( $row ) use ( $uid ) {
				return (int) $row['user_id'] === $uid;
			} ) );
			$n    = count( $rows );
			$rows = array_slice( $rows, ( $paged - 1 ) * $per_page, $per_page );
		}
		if ( ! $rows && $n > 0 && $paged > 1 ) {
			$paged = 1;
			if ( $owner ) {
				$rows = BT_MCP_Queue::pending( $per_page, 0 );
			} else {
				$rows = array_values( array_filter( BT_MCP_Queue::pending( $per_page ), static function ( $row ) use ( $uid ) {
					return (int) $row['user_id'] === $uid;
				} ) );
				$rows = array_slice( $rows, 0, $per_page );
			}
		}
		$pages = max( 1, (int) ceil( $n / $per_page ) );
		$msg   = self::take_flash( 'bt_mcp_msg', 'bt_mcp_decision_error' );
		?>
		<div class="ss-stack" style="gap:16px">
			<div class="ss-page-head">
				<h2 class="ss-page-title"><?php echo esc_html( 1 === $n ? __( '1 thing is waiting for you', 'bt-mcp' ) : ( $n > 1 ? sprintf( __( '%d things are waiting for you', 'bt-mcp' ), $n ) : __( 'Nothing is waiting', 'bt-mcp' ) ) ); ?></h2>
				<p class="ss-lead"><?php esc_html_e( 'Nothing here has happened yet. One click runs it.', 'bt-mcp' ); ?></p>
			</div>
			<?php if ( '' !== $msg ) : ?>
				<div class="notice notice-info"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>
			<?php if ( is_wp_error( $can ) ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( $can->get_error_message() ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $rows ) : ?>
				<div class="ss-empty">
					<p class="ss-empty-title"><?php esc_html_e( "You're all caught up", 'bt-mcp' ); ?></p>
					<p class="ss-muted"><?php esc_html_e( 'Your agent has nothing waiting on you.', 'bt-mcp' ); ?></p>
				</div>
			<?php endif; ?>
			<?php foreach ( $rows as $row ) : ?>
				<?php
				if ( isset( $row['type'] ) && 'email' === $row['type'] ) {
					self::ap_email_row( $row, $can );
				} else {
					self::ap_normal_row( $row, $can );
				}
				?>
			<?php endforeach; ?>
			<?php if ( $pages > 1 ) : ?>
				<nav class="ss-actions-row" aria-label="<?php esc_attr_e( 'Pages', 'bt-mcp' ); ?>">
					<?php if ( $paged > 1 ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'approvals', 'paged' => $paged - 1 ), admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Previous page', 'bt-mcp' ); ?></a>
					<?php endif; ?>
					<span class="ss-muted"><?php echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'bt-mcp' ), $paged, $pages ) ); ?></span>
					<?php if ( $paged < $pages ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'approvals', 'paged' => $paged + 1 ), admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Next page', 'bt-mcp' ); ?></a>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
			<?php if ( ! is_wp_error( $can ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( BT_MCP_Admin_Approvals::ACTION ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( BT_MCP_Admin_Approvals::ACTION ); ?>" />
					<button class="button" name="decision" value="sweep"><?php esc_html_e( 'Reject all expired', 'bt-mcp' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One flash message (decision message, error or issued token).
	 *
	 * @param string $msg_key   Message query key.
	 * @param string $error_key Error transient key.
	 * @return string
	 */
	private static function take_flash( $msg_key, $error_key ) {
		$uid   = (int) get_current_user_id();
		$error = get_transient( $error_key . '_' . $uid );
		if ( false !== $error ) {
			delete_transient( $error_key . '_' . $uid );
			return (string) $error;
		}
		$issued = get_transient( 'bt_mcp_issued_token_' . $uid );
		if ( false !== $issued ) {
			delete_transient( 'bt_mcp_issued_token_' . $uid );
			$local_expiry = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $issued['expires_at'] ) ) );
		$code = sprintf(
				/* translators: 1: approval id, 2: expiry time, 3: token. */
				__( 'One-time code for %1$s (valid until %2$s, once, only for this action): %3$s', 'bt-mcp' ),
				(string) $issued['approval_id'],
				false === strtotime( $local_expiry ) ? (string) $issued['expires_at'] : date( 'M j, g:i A', strtotime( $local_expiry ) ),
				(string) $issued['approval_token']
			);
			return $code;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flash message from the redirect.
		$msg = isset( $_GET[ $msg_key ] ) ? sanitize_key( wp_unslash( $_GET[ $msg_key ] ) ) : '';
		if ( 'done' === $msg ) {
			return __( 'Done.', 'bt-mcp' );
		}
		return '' === $msg ? '' : $msg;
	}

	/**
	 * One normal waiting card.
	 *
	 * @param array         $row Queue row.
	 * @param true|WP_Error $can Decision permission.
	 */
	private static function ap_normal_row( $row, $can ) {
		$args    = BT_MCP_Queue::decrypt( $row['args_enc'] );
		$what    = self::approval_what( $row, $args );
		$detail  = is_array( $args ) ? (string) wp_json_encode( BT_MCP_Admin_Approvals::display_args( $args ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : __( 'The details can no longer be read. Decline this one.', 'bt-mcp' );
		?>
		<article class="ss-approval">
			<h3 class="ss-h3"><?php echo esc_html( $what ); ?></h3>
			<dl class="ss-dl">
				<dt><?php esc_html_e( 'Asked by', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::user_label( (int) $row['user_id'] ) : (string) (int) $row['user_id'] ); ?></dd>
				<dt><?php esc_html_e( 'Why it asked', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( (string) $row['reason'] ); ?></dd>
				<dt><?php esc_html_e( 'When', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( self::utc_time( (string) $row['created_at'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Undo', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( self::approval_undo( (string) $row['tool_name'], $args ) ); ?></dd>
			</dl>
			<div class="ss-detail-box"><?php echo esc_html( $detail ); ?></div>
			<?php BT_MCP_Admin_Approvals::render_snippet_code( $row, $args ); ?>
			<?php if ( ! is_wp_error( $can ) ) : ?>
				<?php self::ap_decide_form( $row, 'approve', __( 'Approve', 'bt-mcp' ), 'button-primary' ); ?>
				<?php if ( 'stale' === (string) $row['status'] ) : ?>
					<p class="ss-muted" style="margin:12px 0 0"><?php esc_html_e( 'This item changed since it was held. Tick the box in the form above to approve it anyway.', 'bt-mcp' ); ?></p>
				<?php endif; ?>
				<p style="margin:12px 0 0"><?php self::ap_token_button( $row ); ?></p>
			<?php endif; ?>
		</article>
		<?php
	}

	/**
	 * Decide form for a waiting row: primary action, decline, optional stale box.
	 *
	 * @param array  $row    Queue row.
	 * @param string $value  decision value.
	 * @param string $label  Button label.
	 * @param string $class  Button class.
	 */
	private static function ap_decide_form( $row, $value, $label, $class = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( BT_MCP_Admin_Approvals::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( BT_MCP_Admin_Approvals::ACTION ); ?>" />
			<input type="hidden" name="approval_id" value="<?php echo esc_attr( (string) $row['approval_id'] ); ?>" />
			<?php if ( 'stale' === (string) $row['status'] ) : ?>
				<label style="display:block;margin:0 0 10px"><input type="checkbox" name="confirm_stale" value="1" /> <?php esc_html_e( 'The item changed since it was held. Run it anyway.', 'bt-mcp' ); ?></label>
			<?php endif; ?>
			<div class="ss-approve-actions">
				<button class="button <?php echo esc_attr( $class ); ?>" name="decision" value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></button>
				<button class="button" name="decision" value="reject"><?php esc_html_e( 'Decline', 'bt-mcp' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * One-time code button for a waiting row.
	 *
	 * @param array $row Queue row.
	 */
	private static function ap_token_button( $row ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<?php wp_nonce_field( BT_MCP_Admin_Approvals::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( BT_MCP_Admin_Approvals::ACTION ); ?>" />
			<input type="hidden" name="approval_id" value="<?php echo esc_attr( (string) $row['approval_id'] ); ?>" />
			<button class="button-link ss-link ss-code-link" name="decision" value="token"><?php esc_html_e( 'Use a one-time code instead', 'bt-mcp' ); ?></button>
		</form>
		<?php
	}

	/**
	 * One held email card.
	 *
	 * @param array         $row Queue row.
	 * @param true|WP_Error $can Decision permission.
	 */
	private static function ap_email_row( $row, $can ) {
		$args = is_wp_error( $can ) ? null : BT_MCP_Queue::decrypt( $row['args_enc'] );
		$body = '';
		$to   = '';
		if ( is_array( $args ) ) {
			$to    = isset( $args['to'] ) ? ( is_array( $args['to'] ) ? implode( ', ', array_map( 'strval', $args['to'] ) ) : (string) $args['to'] ) : '';
			$copy  = class_exists( 'BT_MCP_Mail_Hold' ) ? BT_MCP_Mail_Hold::display_copy_headers( isset( $args['headers'] ) ? $args['headers'] : array() ) : '';
			$to   .= '' !== $copy ? ( '' !== $to ? "\n" : '' ) . $copy : '';
			$body  = sprintf(
				"%s\n%s\n\n%s",
				sprintf( __( 'To: %s', 'bt-mcp' ), $to ),
				sprintf( __( 'Subject: %s', 'bt-mcp' ), isset( $args['subject'] ) ? (string) $args['subject'] : '' ),
				isset( $args['message'] ) ? (string) $args['message'] : ''
			);
		} else {
			$body = __( 'The email can no longer be read. Decline this one.', 'bt-mcp' );
		}
		?>
		<article class="ss-approval">
			<h3 class="ss-h3"><?php esc_html_e( 'Send 1 email to a customer', 'bt-mcp' ); ?></h3>
			<dl class="ss-dl">
				<dt><?php esc_html_e( 'Asked by', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::user_label( (int) $row['user_id'] ) : (string) (int) $row['user_id'] ); ?></dd>
				<dt><?php esc_html_e( 'Why it asked', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( (string) $row['reason'] ); ?></dd>
				<dt><?php esc_html_e( 'When', 'bt-mcp' ); ?></dt>
				<dd><?php echo esc_html( self::utc_time( (string) $row['created_at'] ) ); ?></dd>
				<dt><?php esc_html_e( 'Undo', 'bt-mcp' ); ?></dt>
				<dd><?php esc_html_e( "Can't be undone", 'bt-mcp' ); ?></dd>
			</dl>
			<div class="ss-detail-box"><?php echo esc_html( $body ); ?></div>
			<?php if ( ! is_wp_error( $can ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( BT_MCP_Admin_Approvals::ACTION ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( BT_MCP_Admin_Approvals::ACTION ); ?>" />
					<input type="hidden" name="approval_id" value="<?php echo esc_attr( (string) $row['approval_id'] ); ?>" />
					<div class="ss-approve-actions">
						<button class="button button-primary" name="decision" value="send_email"><?php esc_html_e( 'Send email', 'bt-mcp' ); ?></button>
						<button class="button" name="decision" value="reject"><?php esc_html_e( 'Decline', 'bt-mcp' ); ?></button>
					</div>
				</form>
				<p style="margin:12px 0 0"><?php self::ap_token_button( $row ); ?></p>
			<?php endif; ?>
		</article>
		<?php
	}

	/**
	 * Plain "what" line for a waiting call.
	 *
	 * @param array      $row  Queue row.
	 * @param array|null $args Decrypted args.
	 * @return string
	 */
	private static function approval_what( $row, $args = null ) {
		if ( 'wp_run_ability' === (string) $row['tool_name'] && is_array( $args ) && ! empty( $args['ability'] ) && function_exists( 'wp_get_ability' ) ) {
			$ability = wp_get_ability( (string) $args['ability'] );
			if ( $ability && method_exists( $ability, 'get_label' ) ) {
				return sprintf( __( 'Another plugin: %s', 'bt-mcp' ), (string) $ability->get_label() );
			}
		}
		$what = BT_MCP_Activity::what( (string) $row['tool_name'] );
		if ( '' !== (string) $row['target'] ) {
			$what .= ': ' . (string) $row['target'];
		}
		return $what;
	}

	/**
	 * Plain undo line for a waiting call.
	 *
	 * @param string     $tool Tool.
	 * @param array|null $args Decrypted call args.
	 * @return string
	 */
	private static function approval_undo( $tool, $args = null ) {
		if ( BT_MCP_Activity::is_undoable_call( $tool, $args ) ) {
			return __( 'Can be undone after it runs', 'bt-mcp' );
		}
		return __( "Can't be undone", 'bt-mcp' );
	}

	/**
	 * Site-time label for a UTC stored timestamp.
	 *
	 * @param string $utc UTC mysql time.
	 * @return string
	 */
	private static function utc_time( $utc ) {
		$local = get_date_from_gmt( $utc );
		$ts    = strtotime( $local );
		return false === $ts ? $utc : date( 'g:i A, M j', $ts );
	}

	/* ---------------------------------------------------------------- */
	/* Other plugins                                                    */
	/* ---------------------------------------------------------------- */

	/**
	 * Other plugins tab: Run, Ask or Block per bridged action.
	 */
	private static function render_plugins() {
		$stored = bt_mcp_ability_policy_stored();
		$rows   = bt_mcp_ability_policy_catalog( $stored );
		?>
		<div class="ss-stack">
			<div class="ss-page-head">
				<h2 class="ss-page-title"><?php esc_html_e( 'What your agent can do with other plugins', 'bt-mcp' ); ?></h2>
				<p class="ss-lead"><?php esc_html_e( "Run does it without asking. Ask waits for you. Block never does it. A choice you make here beats the YOLO switch for other plugins. This can't give an app more access than its password allows.", 'bt-mcp' ); ?></p>
			</div>
			<?php if ( ! $rows ) : ?>
				<div class="ss-empty"><p class="ss-empty-text"><?php esc_html_e( 'No actions from other plugins are available yet.', 'bt-mcp' ); ?></p></div>
			<?php endif; ?>
			<?php
			$state  = bt_mcp_ability_policy_state( $rows, $stored );
			$groups = array();
			foreach ( $rows as $row ) {
				$key   = ! empty( $row['plugin_slug'] ) ? (string) $row['plugin_slug'] : (string) $row['namespace'];
				$label = ! empty( $row['plugin_name'] ) ? (string) $row['plugin_name'] : $key;
				if ( ! isset( $groups[ $key ] ) ) {
					$groups[ $key ] = array( 'label' => $label, 'rows' => array() );
				}
				$groups[ $key ]['rows'][] = $row;
			}
			uasort(
				$groups,
				static function ( $a, $b ) {
					return strcasecmp( $a['label'], $b['label'] );
				}
			);
			foreach ( $groups as $slug => $group ) {
				self::pl_group( (string) $slug, (string) $group['label'], $group['rows'], $state );
			}
			?>
		</div>
		<?php
	}

	/**
	 * One plugin group form.
	 *
	 * @param string $slug  Plugin slug or namespace key.
	 * @param string $label Real plugin display name.
	 * @param array  $list  Rows.
	 * @param string $state Policy state.
	 */
	private static function pl_group( $slug, $label, $list, $state ) {
		$has_risky = false;
		foreach ( $list as $row ) {
			if ( ! empty( $row['risky'] ) ) {
				$has_risky = true;
				break;
			}
		}
		?>
		<form method="post" class="ss-group ss-track" data-submit-name="bt_mcp_save_ability_policy">
			<?php wp_nonce_field( 'bt_mcp_save_ability_policy' ); ?>
			<input type="hidden" name="bt_mcp_ability_policy_state" value="<?php echo esc_attr( $state ); ?>" />
			<div class="ss-group-head">
				<h3><?php echo esc_html( $label ); ?></h3>
				<div class="ss-group-bulk">
					<span class="ss-muted"><?php esc_html_e( 'Set all to', 'bt-mcp' ); ?></span>
					<button type="submit" class="button" name="bt_mcp_ability_policy_all[<?php echo esc_attr( $slug ); ?>]" value="run" aria-label="<?php echo esc_attr( sprintf( __( 'Set all %s actions to Run', 'bt-mcp' ), $label ) ); ?>"><?php esc_html_e( 'Run', 'bt-mcp' ); ?></button>
					<button type="submit" class="button" name="bt_mcp_ability_policy_all[<?php echo esc_attr( $slug ); ?>]" value="ask" aria-label="<?php echo esc_attr( sprintf( __( 'Set all %s actions to Ask', 'bt-mcp' ), $label ) ); ?>"><?php esc_html_e( 'Ask', 'bt-mcp' ); ?></button>
					<button type="submit" class="button" name="bt_mcp_ability_policy_all[<?php echo esc_attr( $slug ); ?>]" value="block" aria-label="<?php echo esc_attr( sprintf( __( 'Set all %s actions to Block', 'bt-mcp' ), $label ) ); ?>"><?php esc_html_e( 'Block', 'bt-mcp' ); ?></button>
				</div>
			</div>
			<?php if ( $has_risky ) : ?>
				<label class="ss-inline ss-group-confirm"><input type="checkbox" name="bt_mcp_ability_policy_all_confirm[<?php echo esc_attr( $slug ); ?>]" value="1" /> <?php esc_html_e( 'Confirm Run for money or email actions in this group', 'bt-mcp' ); ?></label>
			<?php endif; ?>
			<?php foreach ( $list as $row ) : ?>
				<?php self::pl_row( $row ); ?>
			<?php endforeach; ?>
			<?php self::save_button( 'bt_mcp_save_ability_policy', __( 'Save actions', 'bt-mcp' ) ); ?>
		</form>
		<?php
	}

	/**
	 * One ability row with its Run/Ask/Block choices.
	 *
	 * @param array $row Catalog row.
	 */
	private static function pl_row( $row ) {
		$name      = (string) $row['name'];
		$risky     = ! empty( $row['risky'] );
		$confirm   = $risky && 'run' === (string) $row['stored_choice'] && empty( $row['changed'] );
		$effective = '' !== (string) $row['choice'] ? (string) $row['choice'] : ( ! $risky && 'run' === (string) $row['default_action'] ? 'run' : 'ask' );
		?>
		<div class="ss-policy-row">
			<div class="ss-policy-line">
				<div class="ss-policy-text">
					<span class="ss-policy-name"><?php echo esc_html( (string) $row['label'] ); ?></span>
					<span class="ss-muted"><?php echo esc_html( self::category_kind( (string) $row['category'] ) ); ?></span>
					<?php if ( ! empty( $row['changed'] ) ) : ?>
						<strong style="display:block"><?php esc_html_e( 'Changed since you chose.', 'bt-mcp' ); ?></strong>
					<?php endif; ?>
				</div>
				<div class="ss-seg-group" role="radiogroup" aria-label="<?php echo esc_attr( (string) $row['label'] ); ?>">
					<?php foreach ( array( 'run', 'ask', 'block' ) as $value ) : ?>
						<?php $on = $value === $effective; ?>
						<label class="is-<?php echo esc_attr( $value ); ?><?php echo $on ? ' is-on' : ''; ?>">
							<input type="radio" name="bt_mcp_ability_policy[<?php echo esc_attr( $name ); ?>]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $on ); ?> />
							<?php echo esc_html( ucfirst( $value ) ); ?>
						</label>
					<?php endforeach; ?>
				</div>
			</div>
			<input type="hidden" name="bt_mcp_ability_policy_shown[<?php echo esc_attr( $name ); ?>]" value="<?php echo esc_attr( $effective ); ?>" />
			<?php if ( ! empty( $row['changed'] ) ) : ?>
				<input type="hidden" name="bt_mcp_ability_policy_was_changed[<?php echo esc_attr( $name ); ?>]" value="1" />
			<?php endif; ?>
			<?php if ( $risky ) : ?>
				<div class="ss-warn" data-risky="1">
					<span><?php echo esc_html( 'money' === $row['category'] ? __( 'This moves real money. Let your agent do it without asking?', 'bt-mcp' ) : ( 'email' === $row['category'] ? __( 'Customers will get these emails. Let your agent send them without asking?', 'bt-mcp' ) : __( 'Some changes it makes can move money or send email. Let your agent do it without asking?', 'bt-mcp' ) ) ); ?></span>
					<label class="ss-confirm">
						<input type="checkbox" name="bt_mcp_ability_policy_confirm[<?php echo esc_attr( $name ); ?>]" value="1" <?php checked( $confirm ); ?> />
						<?php esc_html_e( 'Yes, let it run', 'bt-mcp' ); ?>
					</label>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Plain phrase for an ability category.
	 *
	 * @param string $category Category.
	 * @return string
	 */
	private static function category_kind( $category ) {
		$map = array(
			'read'        => __( 'Only looks', 'bt-mcp' ),
			'content'     => __( 'Changes content', 'bt-mcp' ),
			'settings'    => __( 'Changes settings', 'bt-mcp' ),
			'code'        => __( 'Changes code', 'bt-mcp' ),
			'users'       => __( 'Changes users', 'bt-mcp' ),
			'user_delete' => __( 'Deletes a user', 'bt-mcp' ),
			'money'       => __( 'Moves money', 'bt-mcp' ),
			'email'       => __( 'Sends email', 'bt-mcp' ),
		);
		return isset( $map[ $category ] ) ? $map[ $category ] : (string) $category;
	}

	/* ---------------------------------------------------------------- */
	/* Activity                                                         */
	/* ---------------------------------------------------------------- */

	/**
	 * Activity tab.
	 */
	private static function render_activity() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- filter selection only.
		$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
		if ( ! in_array( $filter, array( 'all', 'done', 'rolled_back', 'waiting' ), true ) ) {
			$filter = 'all';
		}
		$uid   = (int) get_current_user_id();
		$owner = $uid > 0 && $uid === (int) BT_MCP_Capabilities::admin_user_id();
		$rows  = BT_MCP_Activity::rows( $filter, 60, $owner ? 0 : $uid );
		$msg  = get_transient( 'bt_mcp_activity_msg_' . $uid );
		$ok   = get_transient( 'bt_mcp_activity_ok_' . $uid );
		if ( false !== $msg ) {
			delete_transient( 'bt_mcp_activity_msg_' . $uid );
			delete_transient( 'bt_mcp_activity_ok_' . $uid );
		}
		?>
		<div class="ss-stack" style="gap:16px">
			<div class="ss-page-head">
				<h2 class="ss-page-title"><?php esc_html_e( 'What your agent did', 'bt-mcp' ); ?></h2>
				<p class="ss-lead"><?php echo esc_html( sprintf( __( "Times are your site's time: %s.", 'bt-mcp' ), wp_timezone_string() ) ); ?></p>
			</div>
			<div class="ss-filters" role="group" aria-label="<?php esc_attr_e( 'Show', 'bt-mcp' ); ?>">
				<?php
				$filters = array(
					'all'         => __( 'Everything', 'bt-mcp' ),
					'done'        => __( 'Done', 'bt-mcp' ),
					'rolled_back' => __( 'Rolled back', 'bt-mcp' ),
					'waiting'     => __( 'Waiting', 'bt-mcp' ),
				);
				foreach ( $filters as $key => $label ) :
					$url = add_query_arg( array( 'page' => 'bt-mcp', 'tab' => 'activity', 'filter' => $key ), admin_url( 'options-general.php' ) );
					?>
					<a class="button" href="<?php echo esc_url( $url ); ?>" aria-pressed="<?php echo $filter === $key ? 'true' : 'false'; ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</div>
			<?php if ( false !== $msg && '0' === (string) $ok ) : ?>
				<div class="notice notice-error" role="alert"><p><?php echo esc_html( (string) $msg ); ?></p></div>
			<?php else : ?>
				<p class="ss-live" aria-live="polite"><?php echo false !== $msg ? esc_html( (string) $msg ) : ''; ?></p>
			<?php endif; ?>
			<?php if ( ! $rows ) : ?>
				<div class="ss-empty"><p class="ss-empty-title"><?php esc_html_e( 'Nothing here yet', 'bt-mcp' ); ?></p><p class="ss-muted"><?php esc_html_e( 'Your agent has not done anything that fits this view.', 'bt-mcp' ); ?></p></div>
			<?php else : ?>
				<ul class="ss-log">
					<?php foreach ( $rows as $row ) : ?>
						<li>
							<span class="ss-log-time"><?php echo esc_html( $row['time'] ); ?></span>
							<div class="ss-log-what"><strong><?php echo esc_html( $row['what'] ); ?></strong><span class="ss-muted"><?php
								$acct = isset( $row['account'] ) ? (string) $row['account'] : '';
								$more = isset( $row['more'] ) ? trim( (string) $row['more'] ) : '';
								echo esc_html( '' !== $more ? sprintf( __( 'by %1$s · %2$s', 'bt-mcp' ), $acct, $more ) : sprintf( __( 'by %s', 'bt-mcp' ), $acct ) );
							?></span></div>
							<span class="ss-log-state is-<?php echo esc_attr( $row['state_key'] ); ?>"><?php echo esc_html( $row['state'] ); ?></span>
							<div class="ss-log-undo">
								<?php if ( $row['undo_id'] > 0 ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( BT_MCP_Activity::ACTION ); ?>
										<input type="hidden" name="action" value="<?php echo esc_attr( BT_MCP_Activity::ACTION ); ?>" />
										<input type="hidden" name="undo_id" value="<?php echo esc_attr( (string) $row['undo_id'] ); ?>" />
										<button class="button" aria-label="<?php echo esc_attr( sprintf( __( 'Undo: %s', 'bt-mcp' ), $row['what'] ) ); ?>"><?php esc_html_e( 'Undo', 'bt-mcp' ); ?></button>
									</form>
								<?php else : ?>
									<span class="ss-muted"><?php echo esc_html( $row['undo'] ); ?></span>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------- */
	/* Advanced                                                         */
	/* ---------------------------------------------------------------- */

	/**
	 * Advanced tab.
	 */
	private static function render_advanced() {
		?>
		<div class="ss-stack">
			<div class="ss-page-head">
				<h2 class="ss-page-title"><?php esc_html_e( 'Advanced', 'bt-mcp' ); ?></h2>
				<p class="ss-lead"><?php esc_html_e( 'Set once, then leave alone. Most people never need this tab.', 'bt-mcp' ); ?></p>
			</div>
			<div class="ss-adv-grid">
				<?php self::adv_accounts_card(); ?>
				<?php self::adv_timing_card(); ?>
			</div>
			<?php self::adv_presets_card(); ?>
			<?php self::adv_connection_card(); ?>
			<?php self::adv_yolo_confirm_card(); ?>
			<?php self::adv_audit_card(); ?>
		</div>
		<?php
	}

	/**
	 * Allowed accounts card: the list, Add, Remove and the risky-things
	 * account. Every change needs manage_options, a nonce and the confirm box.
	 */
	private static function adv_accounts_card() {
		$accounts = class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::all() : array();
		?>
		<section class="card ss-card ss-pad">
			<h3 class="ss-h3"><?php esc_html_e( 'Who can connect an agent', 'bt-mcp' ); ?></h3>
			<p class="ss-muted" style="margin:4px 0 14px"><?php esc_html_e( 'Each allowed account connects with its own application password, which each person makes on their own profile page. Every allowed account uses the same mode, switches and Run, Ask or Block choices.', 'bt-mcp' ); ?></p>
			<?php if ( ! $accounts ) : ?>
				<p class="ss-muted"><?php esc_html_e( 'No account can connect right now. Add one below.', 'bt-mcp' ); ?></p>
			<?php else : ?>
				<div class="ss-table-wrap">
					<table class="ss-table ss-table--stacked">
						<thead><tr>
							<th scope="col"><?php esc_html_e( 'Account', 'bt-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Password', 'bt-mcp' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Limit', 'bt-mcp' ); ?></th>
							<th scope="col"></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $accounts as $entry ) : ?>
							<?php self::adv_account_row( $entry ); ?>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
			<?php self::adv_account_add_form(); ?>
			<?php self::adv_admin_account_form(); ?>
		</section>
		<?php
	}

	/**
	 * One allowed-account row with its Remove form.
	 *
	 * @param array $entry Account entry.
	 */
	private static function adv_account_row( $entry ) {
		$user_id = (int) $entry['user_id'];
		$user    = get_userdata( $user_id );
		$login   = $user && ! empty( $user->user_login ) ? $user->user_login : sprintf( __( 'user #%d', 'bt-mcp' ), $user_id );
		$uuid    = (string) $entry['uuid'];
		$limits  = array(
			''        => __( 'Their WordPress role', 'bt-mcp' ),
			'read'    => __( 'Look, but change nothing', 'bt-mcp' ),
			'content' => __( 'Posts, pages and media only', 'bt-mcp' ),
		);
		$limit   = isset( $limits[ $entry['limit'] ] ) ? $limits[ $entry['limit'] ] : $limits[''];
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $login ); ?></th>
			<td data-label="<?php esc_attr_e( 'Password', 'bt-mcp' ); ?>"><?php echo esc_html( '' !== $uuid ? sprintf( __( 'Only password ending %s', 'bt-mcp' ), substr( $uuid, -4 ) ) : __( 'Any password on the account', 'bt-mcp' ) ); ?></td>
			<td data-label="<?php esc_attr_e( 'Limit', 'bt-mcp' ); ?>"><?php echo esc_html( $limit ); ?></td>
			<td class="ss-cell-action">
				<form method="post">
					<?php wp_nonce_field( 'bt_mcp_account_remove' ); ?>
					<input type="hidden" name="bt_mcp_account_user" value="<?php echo esc_attr( (string) $user_id ); ?>" />
					<label class="ss-inline"><input type="checkbox" name="bt_mcp_account_remove_confirm" value="1" /> <?php esc_html_e( 'Are you sure', 'bt-mcp' ); ?></label>
					<button type="submit" name="bt_mcp_account_remove" class="button" value="1"><?php esc_html_e( 'Remove', 'bt-mcp' ); ?></button>
				</form>
			</td>
		</tr>
		<?php
	}

	/**
	 * Add-account form.
	 */
	private static function adv_account_add_form() {
		?>
		<form method="post" class="ss-actions-row" style="margin-top:14px">
			<?php wp_nonce_field( 'bt_mcp_account_add' ); ?>
			<label class="ss-inline"><?php esc_html_e( 'Account user ID', 'bt-mcp' ); ?> <input class="small-text" type="number" name="bt_mcp_account_user" min="1" /></label>
			<label class="ss-inline"><?php esc_html_e( 'Application password id (optional)', 'bt-mcp' ); ?> <input class="regular-text" type="text" name="bt_mcp_account_uuid" value="" /></label>
			<label class="ss-inline"><?php esc_html_e( 'Limit', 'bt-mcp' ); ?> <select name="bt_mcp_account_limit">
				<option value=""><?php esc_html_e( 'Their WordPress role', 'bt-mcp' ); ?></option>
				<option value="read"><?php esc_html_e( 'Look, but change nothing', 'bt-mcp' ); ?></option>
				<option value="content"><?php esc_html_e( 'Posts, pages and media only', 'bt-mcp' ); ?></option>
			</select></label>
			<label class="ss-inline"><input type="checkbox" name="bt_mcp_account_add_confirm" value="1" /> <?php esc_html_e( 'I want to allow this account', 'bt-mcp' ); ?></label>
			<button type="submit" name="bt_mcp_account_add" class="button" value="1"><?php esc_html_e( 'Add account', 'bt-mcp' ); ?></button>
		</form>
		<?php
	}

	/**
	 * The one account allowed to run dangerous tools.
	 */
	private static function adv_admin_account_form() {
		$admin  = (int) get_option( 'bt_mcp_admin_user', 0 );
		$a_user = $admin ? get_userdata( $admin ) : false;
		?>
		<form method="post" class="ss-track" data-submit-name="bt_mcp_save_admin" style="margin-top:16px;border-top:1px solid var(--line);padding-top:14px">
			<?php wp_nonce_field( 'bt_mcp_save_admin' ); ?>
			<label class="ss-form-row">
				<span><?php esc_html_e( 'Account allowed to do risky things (user ID)', 'bt-mcp' ); ?></span>
				<input class="small-text" type="number" name="bt_mcp_admin_user" value="<?php echo esc_attr( (string) $admin ); ?>" min="1" />
				<span class="ss-muted"><?php echo esc_html( sprintf( __( 'Currently %s. Must be an administrator. Adding accounts never changes this.', 'bt-mcp' ), $a_user ? $a_user->user_login : __( 'none', 'bt-mcp' ) ) ); ?></span>
			</label>
			<?php self::save_button( 'bt_mcp_save_admin', __( 'Save risky-things account', 'bt-mcp' ) ); ?>
		</form>
		<?php
	}

	/**
	 * How the backup-window value reads: whole hours as hours, anything
	 * else as minutes so the stored value is kept exactly.
	 *
	 * @param int $minutes Stored minutes.
	 * @return array{unit:string,value:int}
	 */
	public static function window_display( $minutes ) {
		$minutes = max( 0, (int) $minutes );
		if ( 0 === $minutes % 60 ) {
			return array( 'unit' => 'hours', 'value' => (int) ( $minutes / 60 ) );
		}
		return array( 'unit' => 'minutes', 'value' => $minutes );
	}

	/**
	 * Timing and bridge card.
	 */
	private static function adv_timing_card() {
		$window  = self::window_display( (int) get_option( 'bt_mcp_snapshot_before_update', 0 ) );
		$bridge  = '0' !== (string) get_option( 'bt_mcp_abilities_bridge', '1' );
		?>
		<section class="card ss-card ss-pad">
			<h3 class="ss-h3"><?php esc_html_e( 'Timing', 'bt-mcp' ); ?></h3>
			<form method="post" class="ss-track" data-submit-name="bt_mcp_save_mode">
				<?php wp_nonce_field( 'bt_mcp_save_mode' ); ?>
				<input type="hidden" name="bt_mcp_timing_only" value="1" />
				<label class="ss-form-row">
					<span><?php esc_html_e( 'Drop unanswered approvals after', 'bt-mcp' ); ?></span>
					<span class="ss-inline"><input class="small-text" type="number" name="bt_mcp_queue_expiry_hours" value="<?php echo esc_attr( (string) BT_MCP_Queue::expiry_hours() ); ?>" min="12" max="168" /> <?php esc_html_e( 'hours', 'bt-mcp' ); ?></span>
					<span class="ss-muted"><?php esc_html_e( 'Between 12 and 168. Expired ones never run.', 'bt-mcp' ); ?></span>
				</label>
				<?php if ( 'hours' === $window['unit'] ) : ?>
					<label class="ss-form-row">
						<span><?php esc_html_e( 'A backup counts as fresh for', 'bt-mcp' ); ?></span>
						<span class="ss-inline"><input class="small-text" type="number" name="bt_mcp_snapshot_hours" value="<?php echo esc_attr( (string) $window['value'] ); ?>" min="0" max="24" /> <?php esc_html_e( 'hours', 'bt-mcp' ); ?></span>
					</label>
				<?php else : ?>
					<label class="ss-form-row">
						<span><?php esc_html_e( 'A backup counts as fresh for', 'bt-mcp' ); ?></span>
						<span class="ss-inline"><input class="small-text" type="number" name="bt_mcp_snapshot_before_update" value="<?php echo esc_attr( (string) $window['value'] ); ?>" min="0" max="1440" /> <?php esc_html_e( 'minutes', 'bt-mcp' ); ?></span>
						<span class="ss-muted"><?php esc_html_e( 'This value is not a whole number of hours, so it is shown in minutes and kept exactly.', 'bt-mcp' ); ?></span>
					</label>
				<?php endif; ?>
				<p class="ss-muted"><?php esc_html_e( 'The 7 a.m. email runs on WordPress cron, so a quiet site may get it late.', 'bt-mcp' ); ?></p>
				<?php self::save_button( 'bt_mcp_save_mode', __( 'Save timing', 'bt-mcp' ) ); ?>
			</form>
			<form method="post" class="ss-track" data-submit-name="bt_mcp_save_bridge">
				<?php wp_nonce_field( 'bt_mcp_save_bridge' ); ?>
				<label class="ss-switch-row" style="border-top:1px solid var(--line);margin-top:14px">
					<span class="ss-switch-text">
						<span class="ss-switch-name"><?php esc_html_e( 'Let the agent use other plugins', 'bt-mcp' ); ?></span>
						<span class="ss-switch-note"><?php esc_html_e( 'Off hides all of their actions.', 'bt-mcp' ); ?></span>
					</span>
					<input class="sw ss-sw" type="checkbox" role="switch" name="bt_mcp_abilities_bridge" value="1" <?php checked( $bridge ); ?> />
				</label>
				<?php self::save_button( 'bt_mcp_save_bridge', __( 'Save connection switch', 'bt-mcp' ) ); ?>
			</form>
		</section>
		<?php
	}

	/**
	 * Seats: which app can do what.
	 */
	private static function adv_presets_card() {
		$seats = BT_MCP_Presets::list_seats();
		?>
		<section class="card ss-card">
			<h3 class="ss-h3"><?php esc_html_e( 'Which app can do what', 'bt-mcp' ); ?></h3>
			<p class="ss-muted" style="margin:4px 0 14px"><?php esc_html_e( 'Give each app its own password, then limit it here. This can only take access away. A seat never widens what a WordPress role allows.', 'bt-mcp' ); ?></p>
			<div class="ss-table-wrap">
				<table class="ss-table">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Seat', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Account', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Can do', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Password', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Created', 'bt-mcp' ); ?></th>
						<th scope="col"></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $seats as $seat ) : ?>
						<?php $bound = isset( $seat['app_password_uuid'] ) ? (string) $seat['app_password_uuid'] : ''; ?>
						<tr>
							<th scope="row"><?php echo esc_html( (string) $seat['preset'] ); ?></th>
							<td data-label="<?php esc_attr_e( 'Account', 'bt-mcp' ); ?>"><?php echo esc_html( (string) $seat['user_id'] ); ?></td>
							<td data-label="<?php esc_attr_e( 'Can do', 'bt-mcp' ); ?>"><?php echo esc_html( self::scope_text( BT_MCP_Presets::scope_for_preset( (string) $seat['preset'] ) ) ); ?></td>
							<td data-label="<?php esc_attr_e( 'Password', 'bt-mcp' ); ?>">
								<?php echo esc_html( '' !== $bound ? sprintf( __( 'Limited to %s', 'bt-mcp' ), BT_MCP_Presets::mask_uuid( $bound ) ) : __( 'Any password on the account', 'bt-mcp' ) ); ?>
								<form method="post" style="margin-top:6px;display:flex;flex-wrap:wrap;gap:6px">
									<?php wp_nonce_field( 'bt_mcp_preset_bind' ); ?>
									<input type="hidden" name="bt_mcp_preset_seat" value="<?php echo esc_attr( (string) $seat['id'] ); ?>" />
									<input class="regular-text" type="text" name="bt_mcp_preset_uuid" value="" placeholder="<?php esc_attr_e( 'Password id (blank = unbind)', 'bt-mcp' ); ?>" />
									<label class="ss-inline"><input type="checkbox" name="bt_mcp_preset_bind_confirm" value="1" /> <?php esc_html_e( 'Are you sure', 'bt-mcp' ); ?></label>
									<button type="submit" name="bt_mcp_preset_bind" class="button" value="1"><?php esc_html_e( 'Bind', 'bt-mcp' ); ?></button>
								</form>
							</td>
							<td data-label="<?php esc_attr_e( 'Created', 'bt-mcp' ); ?>"><?php echo esc_html( (string) $seat['created_at'] ); ?></td>
							<td class="ss-cell-action">
								<form method="post">
									<?php wp_nonce_field( 'bt_mcp_preset_revoke' ); ?>
									<input type="hidden" name="bt_mcp_preset_seat" value="<?php echo esc_attr( (string) $seat['id'] ); ?>" />
									<label class="ss-inline"><input type="checkbox" name="bt_mcp_preset_revoke_confirm" value="1" /> <?php esc_html_e( 'Are you sure', 'bt-mcp' ); ?></label>
									<button type="submit" name="bt_mcp_preset_revoke" class="button" value="1"><?php esc_html_e( 'Revoke', 'bt-mcp' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<form method="post" style="margin-top:14px" class="ss-actions-row">
				<?php wp_nonce_field( 'bt_mcp_preset_assign' ); ?>
				<label class="ss-inline"><?php esc_html_e( 'User ID', 'bt-mcp' ); ?> <input class="small-text" type="number" name="bt_mcp_preset_user" min="1" /></label>
				<label class="ss-inline"><?php esc_html_e( 'Seat', 'bt-mcp' ); ?> <select name="bt_mcp_preset">
					<?php foreach ( BT_MCP_Presets::preset_ids() as $preset ) : ?>
						<option value="<?php echo esc_attr( $preset ); ?>"><?php echo esc_html( $preset ); ?></option>
					<?php endforeach; ?>
				</select></label>
				<label class="ss-inline"><input type="checkbox" name="bt_mcp_preset_confirm" value="1" /> <?php esc_html_e( 'I want to seat this user', 'bt-mcp' ); ?></label>
				<button type="submit" name="bt_mcp_preset_assign" class="button" value="1"><?php esc_html_e( 'Assign seat', 'bt-mcp' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Plain limit text for a seat scope.
	 *
	 * @param string $scope Scope key.
	 * @return string
	 */
	private static function scope_text( $scope ) {
		if ( 'read' === $scope ) {
			return __( 'Look, but change nothing', 'bt-mcp' );
		}
		if ( 'content' === $scope ) {
			return __( 'Posts, pages and media only', 'bt-mcp' );
		}
		return __( 'Everything the account can do', 'bt-mcp' );
	}

	/**
	 * Connection address, tool count and snapshot card.
	 */
	private static function adv_connection_card() {
		$catalog = bt_mcp_get_tool_catalog();
		$card    = BT_MCP_Admin::snapshot_card();
		?>
		<section class="card ss-card">
			<h3 class="ss-h3"><?php esc_html_e( 'For connecting an app', 'bt-mcp' ); ?></h3>
			<p style="margin:8px 0 0;overflow-wrap:anywhere"><?php esc_html_e( 'Address:', 'bt-mcp' ); ?> <code style="background:var(--soft);padding:3px 6px;border-radius:2px"><?php echo esc_html( rest_url( 'bt-mcp/mcp' ) ); ?></code></p>
			<p class="ss-muted" style="margin:8px 0 0"><?php esc_html_e( 'Sign in with a WordPress application password.', 'bt-mcp' ); ?></p>
			<p class="ss-muted" style="margin:8px 0 0"><?php echo esc_html( sprintf( __( '%1$d tools, plus the actions your other plugins offer.', 'bt-mcp' ), count( $catalog ) ) ); ?></p>
			<h3 class="ss-h3" style="margin-top:18px"><?php echo esc_html( $card['title'] ); ?></h3>
			<p class="ss-muted" style="margin:8px 0 0"><?php echo esc_html( $card['body'] ); ?></p>
		</section>
		<?php
	}

	/**
	 * Separate backup confirmation for YOLO while the mode is pinned.
	 */
	private static function adv_yolo_confirm_card() {
		if ( ! BT_MCP_Capabilities::mode_locked() || 'yolo' !== BT_MCP_Capabilities::mode() ) {
			return;
		}
		?>
		<section class="card ss-card">
			<h3 class="ss-h3"><?php esc_html_e( 'Confirm backup for YOLO', 'bt-mcp' ); ?></h3>
			<p class="ss-muted" style="margin:4px 0 10px"><?php esc_html_e( 'The mode is pinned on YOLO. Risky changes wait until you confirm a backup here.', 'bt-mcp' ); ?></p>
			<form method="post">
				<?php wp_nonce_field( 'bt_mcp_confirm_yolo_backup' ); ?>
				<?php BT_MCP_Admin::yolo_backup_fields( BT_MCP_Admin::yolo_backup_provider_active(), false, true ); ?>
				<button type="submit" name="bt_mcp_confirm_yolo_backup" class="button button-primary" value="1"><?php esc_html_e( 'Confirm backup for YOLO', 'bt-mcp' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * Latest audit rows.
	 */
	private static function adv_audit_card() {
		$uid   = (int) get_current_user_id();
		$owner = $uid > 0 && $uid === (int) BT_MCP_Capabilities::admin_user_id();
		$rows  = $owner ? BT_MCP_Audit::recent( 20 ) : BT_MCP_Audit::query( array( 'user_id' => $uid ), 20 );
		?>
		<section class="card ss-card">
			<h3 class="ss-h3" style="margin-bottom:12px"><?php esc_html_e( 'Recent activity log', 'bt-mcp' ); ?></h3>
			<div class="ss-table-wrap">
				<table class="ss-table">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Time', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Account', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Action', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Target', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Result', 'bt-mcp' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Detail', 'bt-mcp' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$tool   = (string) $row['tool_name'];
						$detail = (string) $row['detail'];
						if ( 'bt-mcp/admin-pin' === $tool ) {
							$detail = (string) preg_replace( '/\buuid\s+[0-9a-z]+(?:-[0-9a-z]+)*(?:\s*->\s*[0-9a-z]+(?:-[0-9a-z]+)*)?/i', 'uuid [masked]', $detail );
						}
						?>
						<?php
						$row_uid = (int) $row['user_id'];
						$acct    = $row_uid <= 0
							? __( 'Second Shift', 'bt-mcp' )
							: ( class_exists( 'BT_MCP_Accounts' ) ? BT_MCP_Accounts::user_label( $row_uid ) : (string) $row_uid );
						?>
						<tr>
							<td data-label="<?php esc_attr_e( 'Time', 'bt-mcp' ); ?>"><?php echo esc_html( (string) $row['logged_at'] ); ?></td>
							<td data-label="<?php esc_attr_e( 'Account', 'bt-mcp' ); ?>"><?php echo esc_html( $acct ); ?></td>
							<td data-label="<?php esc_attr_e( 'Action', 'bt-mcp' ); ?>"><?php echo esc_html( $tool ); ?></td>
							<td data-label="<?php esc_attr_e( 'Target', 'bt-mcp' ); ?>"><?php echo esc_html( isset( $row['target'] ) ? (string) $row['target'] : '' ); ?></td>
							<td data-label="<?php esc_attr_e( 'Result', 'bt-mcp' ); ?>"><?php echo esc_html( (string) $row['result'] ); ?></td>
							<td data-label="<?php esc_attr_e( 'Detail', 'bt-mcp' ); ?>"><?php echo esc_html( $detail ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}
}
