<?php
/**
 * Plugin Name: SI Notification Bridge
 * Plugin URI:  https://plugins.shahinurislam.com/si-notification-bridge
 * Description: Premium notification bridge for your website or any Commerce with Telegram and Slack integration.
 * Version:     2.2.0
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * Author:      Shahinur Islam
 * Author URI:  https://shahinurislam.com
 * License:     GPL-2.0-or-later
 * Text Domain: si-notification-bridge
 *
 * Must-Use plugin. Drop into wp-content/mu-plugins/.
 *
 * @package SI_Notification_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'SI Notification Bridge requires PHP 8.3 or higher.', 'si-notification-bridge' )
			);
		}
	);
	return;
}

define( 'SI_NB_VERSION', '2.2.0' );
define( 'SI_NB_OPTION_INSIGHTS_CHANNELS', 'si_nb_insights_channels' );
define( 'SI_NB_OPTION_PLUGIN_CHANNELS', 'si_nb_plugin_channels' );
define( 'SI_NB_OPTION_INSIGHTS_EVENTS', 'si_nb_insights_events' );
define( 'SI_NB_OPTION_PLUGIN_EVENTS', 'si_nb_plugin_events' );

/**
 * Main plugin class.
 */
final class SI_Notification_Bridge {

	private static ?self $instance = null;
	private string $capability    = 'manage_options';
	private string $hook_suffix   = '';
	private string $menu_slug     = 'si-notification-bridge';

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_notices' ) );

		add_action( 'admin_post_si_nb_save_insights_channels', array( $this, 'save_insights_channels' ) );
		add_action( 'admin_post_si_nb_save_plugin_channels', array( $this, 'save_plugin_channels' ) );
		add_action( 'admin_post_si_nb_save_insights_events', array( $this, 'save_insights_events' ) );
		add_action( 'admin_post_si_nb_save_plugin_events', array( $this, 'save_plugin_events' ) );

		add_action( 'wp_ajax_si_nb_test_notification', array( $this, 'ajax_test_notification' ) );

		// General SI Insights Event Listeners
		add_action( 'user_register', array( $this, 'on_user_register' ), 10, 2 );
		add_action( 'comment_post', array( $this, 'on_comment_post' ), 10, 3 );
		add_action( 'transition_post_status', array( $this, 'on_post_status_change' ), 10, 3 );

		// SI Insights: Security Events
		add_action( 'wp_login_failed', array( $this, 'on_login_failed' ), 10, 2 );
		add_action( 'set_user_role', array( $this, 'on_user_role_change' ), 10, 3 );

		// SI Insights: PHP Fatal Error Handler
		register_shutdown_function( array( $this, 'on_shutdown_fatal_check' ) );

		// EDD Hooks
		add_action( 'init', array( $this, 'register_edd_hooks' ) );
	}

	public function register_edd_hooks(): void {
		if ( $this->edd_is_active() ) {
			add_action( 'edd_post_add_to_cart', array( $this, 'on_added_to_cart' ), 10, 3 );
			add_action( 'edd_complete_purchase', array( $this, 'on_purchase_complete' ), 10, 1 );
			add_action( 'edd_update_payment_status', array( $this, 'on_payment_status' ), 10, 3 );
			add_action( 'edd_post_refund', array( $this, 'on_refund' ), 10, 3 );
		}
	}

	public function register_menu(): void {
		$this->hook_suffix = add_menu_page(
			__( 'SI Notification Bridge', 'si-notification-bridge' ),
			__( 'SI Bridge', 'si-notification-bridge' ),
			$this->capability,
			$this->menu_slug,
			array( $this, 'render_page' ),
			'dashicons-share-alt2',
			80
		);
	}

	public function enqueue_assets( string $hook_suffix ): void {
		if ( $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		wp_register_style( 'si-nb-admin-css', false );
		wp_enqueue_style( 'si-nb-admin-css' );
		wp_add_inline_style( 'si-nb-admin-css', $this->get_admin_css() );

		wp_register_script( 'si-nb-admin-js', '', array( 'jquery' ), SI_NB_VERSION, true );
		wp_enqueue_script( 'si-nb-admin-js' );
		wp_add_inline_script( 'si-nb-admin-js', $this->get_admin_js() );

		wp_localize_script(
			'si-nb-admin-js',
			'si_nb_ajax',
			array(
				'url'   => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'si_nb_test_nonce' ),
				'i18n'  => array(
					'sending' => __( 'Sending Request...', 'si-notification-bridge' ),
					'success' => __( 'Notification Dispatched Successfully!', 'si-notification-bridge' ),
					'failed'  => __( 'Failed to dispatch. Verify credentials.', 'si-notification-bridge' ),
					'error'   => __( 'Connection error occurred.', 'si-notification-bridge' ),
				),
			)
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'Unauthorized user.', 'si-notification-bridge' ) );
		}

		$active_tab        = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'insights';
		$insights_channels = $this->get_insights_channels();
		$plugin_channels   = $this->get_plugin_channels();
		$insights_events   = $this->get_insights_events();
		$plugin_events     = $this->get_plugin_events();
		$base_url          = admin_url( 'admin.php?page=' . $this->menu_slug );
		?>

		<div class="wrap si-dashboard">
			<!-- Header Banner -->
			<header class="si-header">
				<div class="si-header-title">
					<div class="si-badge">Bridge Hub v<?php echo esc_html( SI_NB_VERSION ); ?></div>
					<h1>SI Notification Bridge</h1>
					<p>Seamless real-time event dispatching to Telegram & Slack</p>
				</div>
			</header>

			<!-- Navigation Tabs -->
			<nav class="si-tabs">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'insights', $base_url ) ); ?>" class="si-tab <?php echo 'insights' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-chart-line"></span>
					<span>SI Insights Hub</span>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'plugin', $base_url ) ); ?>" class="si-tab <?php echo 'plugin' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-cart"></span>
					<span>SI Plugin Commerce</span>
				</a>
			</nav>

			<!-- Tab Content -->
			<main class="si-tab-content">
				<?php
				if ( 'plugin' === $active_tab ) {
					$this->render_plugin_tab( $plugin_channels, $plugin_events );
				} else {
					$this->render_insights_tab( $insights_channels, $insights_events );
				}
				?>
			</main>
		</div>
		<?php
	}

	private function render_insights_tab( array $channels, array $events ): void {
		$labels = $this->get_insights_event_labels();
		?>
		<div class="si-card-grid">
			<!-- Telegram Config -->
			<div class="si-card">
				<div class="si-card-header">
					<div class="si-icon telegram"><span class="dashicons dashicons-format-chat"></span></div>
					<div>
						<h3>Telegram Integration</h3>
						<span class="si-subtext">Configure bot API credentials</span>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="si_nb_save_insights_channels" />
					<input type="hidden" name="channel_type" value="telegram" />
					<?php wp_nonce_field( 'si_nb_save_insights_channels', 'si_nb_insights_channels_nonce' ); ?>

					<div class="si-field">
						<label for="si_insights_tg_token">Bot API Token</label>
						<div class="si-input-group">
							<input type="password" id="si_insights_tg_token" name="telegram_bot_token" value="<?php echo esc_attr( $channels['telegram_bot_token'] ); ?>" placeholder="123456789:ABCdef..." />
							<button type="button" class="si-btn-icon si-toggle-vis" data-target="si_insights_tg_token"><span class="dashicons dashicons-visibility"></span></button>
						</div>
					</div>

					<div class="si-field">
						<label for="si_insights_tg_chat">Chat ID</label>
						<input type="text" id="si_insights_tg_chat" name="telegram_chat_id" value="<?php echo esc_attr( $channels['telegram_chat_id'] ); ?>" placeholder="-100xxxxxxxxx" />
					</div>

					<div class="si-card-footer">
						<button type="button" class="si-btn si-btn-test si-nb-test-btn" data-channel="telegram" data-section="insights">
							<span class="dashicons dashicons-text-page"></span> Test
						</button>
						<?php submit_button( 'Save Credentials', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-primary' ) ); ?>
					</div>
					<div class="si-nb-test-status"></div>
				</form>
			</div>

			<!-- Slack Config -->
			<div class="si-card">
				<div class="si-card-header">
					<div class="si-icon slack"><span class="dashicons dashicons-slack"></span></div>
					<div>
						<h3>Slack Webhook</h3>
						<span class="si-subtext">Incoming Webhook integration</span>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="si_nb_save_insights_channels" />
					<input type="hidden" name="channel_type" value="slack" />
					<?php wp_nonce_field( 'si_nb_save_insights_channels', 'si_nb_insights_channels_nonce' ); ?>

					<div class="si-field">
						<label for="si_insights_slack_url">Webhook URL</label>
						<input type="url" id="si_insights_slack_url" name="slack_webhook_url" value="<?php echo esc_url( $channels['slack_webhook_url'] ); ?>" placeholder="https://hooks.slack.com/services/..." />
					</div>

					<div class="si-card-footer">
						<button type="button" class="si-btn si-btn-test si-nb-test-btn" data-channel="slack" data-section="insights">
							<span class="dashicons dashicons-text-page"></span> Test
						</button>
						<?php submit_button( 'Save Credentials', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-primary' ) ); ?>
					</div>
					<div class="si-nb-test-status"></div>
				</form>
			</div>
		</div>

		<!-- Event Rules -->
		<div class="si-section-title">
			<h2>Event Rules & Notifications</h2>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="si_nb_save_insights_events" />
			<?php wp_nonce_field( 'si_nb_save_insights_events', 'si_nb_insights_events_nonce' ); ?>

			<div class="si-events-list">
				<?php foreach ( $labels as $key => $label ) : ?>
					<?php $event = $events[ $key ] ?? array(); ?>
					<div class="si-event-card">
						<div class="si-event-header">
							<div>
								<h4><?php echo esc_html( $label['title'] ); ?></h4>
								<p><?php echo esc_html( $label['description'] ); ?></p>
							</div>
							<label class="si-switch">
								<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( ! empty( $event['enabled'] ) ); ?> />
								<span class="si-slider"></span>
							</label>
						</div>

						<div class="si-event-body">
							<div class="si-channel-select">
								<span class="si-label">Active Channels:</span>
								<label class="si-checkbox">
									<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][channels][]" value="telegram" <?php checked( in_array( 'telegram', (array) ( $event['channels'] ?? array() ), true ) ); ?> />
									<span>Telegram</span>
								</label>
								<label class="si-checkbox">
									<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][channels][]" value="slack" <?php checked( in_array( 'slack', (array) ( $event['channels'] ?? array() ), true ) ); ?> />
									<span>Slack</span>
								</label>
							</div>

							<div class="si-field">
								<label>Message Template</label>
								<textarea name="events[<?php echo esc_attr( $key ); ?>][template]" rows="3"><?php echo esc_textarea( $event['template'] ?? '' ); ?></textarea>
							</div>

							<div class="si-placeholders">
								<span>Available Variables:</span>
								<?php foreach ( $label['placeholders'] as $p ) : ?>
									<code>{<?php echo esc_html( $p ); ?>}</code>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="si-actions-bar">
				<?php submit_button( 'Save All Event Rules', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-lg si-btn-primary' ) ); ?>
			</div>
		</form>
		<?php
	}

	private function render_plugin_tab( array $channels, array $events ): void {
		$labels = $this->get_plugin_event_labels();
		?>
		<?php if ( ! $this->edd_is_active() ) : ?>
			<div class="si-alert">
				<span class="dashicons dashicons-warning"></span>
				<p>Easy Digital Downloads is inactive. Commerce events will remain paused until EDD is active.</p>
			</div>
		<?php endif; ?>

		<div class="si-card-grid">
			<!-- Telegram Config -->
			<div class="si-card">
				<div class="si-card-header">
					<div class="si-icon telegram"><span class="dashicons dashicons-format-chat"></span></div>
					<div>
						<h3>Telegram Channel</h3>
						<span class="si-subtext">Sales notification bot target</span>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="si_nb_save_plugin_channels" />
					<input type="hidden" name="channel_type" value="telegram" />
					<?php wp_nonce_field( 'si_nb_save_plugin_channels', 'si_nb_plugin_channels_nonce' ); ?>

					<div class="si-field">
						<label for="si_plugin_tg_token">Bot Token</label>
						<div class="si-input-group">
							<input type="password" id="si_plugin_tg_token" name="telegram_bot_token" value="<?php echo esc_attr( $channels['telegram_bot_token'] ); ?>" />
							<button type="button" class="si-btn-icon si-toggle-vis" data-target="si_plugin_tg_token"><span class="dashicons dashicons-visibility"></span></button>
						</div>
					</div>

					<div class="si-field">
						<label for="si_plugin_tg_chat">Chat ID</label>
						<input type="text" id="si_plugin_tg_chat" name="telegram_chat_id" value="<?php echo esc_attr( $channels['telegram_chat_id'] ); ?>" />
					</div>

					<div class="si-card-footer">
						<button type="button" class="si-btn si-btn-test si-nb-test-btn" data-channel="telegram" data-section="plugin">
							<span class="dashicons dashicons-text-page"></span> Test
						</button>
						<?php submit_button( 'Save Credentials', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-primary' ) ); ?>
					</div>
					<div class="si-nb-test-status"></div>
				</form>
			</div>

			<!-- Slack Config -->
			<div class="si-card">
				<div class="si-card-header">
					<div class="si-icon slack"><span class="dashicons dashicons-slack"></span></div>
					<div>
						<h3>Slack Webhook</h3>
						<span class="si-subtext">Commerce notifications endpoint</span>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="si_nb_save_plugin_channels" />
					<input type="hidden" name="channel_type" value="slack" />
					<?php wp_nonce_field( 'si_nb_save_plugin_channels', 'si_nb_plugin_channels_nonce' ); ?>

					<div class="si-field">
						<label for="si_plugin_slack_url">Webhook URL</label>
						<input type="url" id="si_plugin_slack_url" name="slack_webhook_url" value="<?php echo esc_url( $channels['slack_webhook_url'] ); ?>" />
					</div>

					<div class="si-card-footer">
						<button type="button" class="si-btn si-btn-test si-nb-test-btn" data-channel="slack" data-section="plugin">
							<span class="dashicons dashicons-text-page"></span> Test
						</button>
						<?php submit_button( 'Save Credentials', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-primary' ) ); ?>
					</div>
					<div class="si-nb-test-status"></div>
				</form>
			</div>
		</div>

		<div class="si-section-title">
			<h2>Commerce Event Handlers</h2>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="si_nb_save_plugin_events" />
			<?php wp_nonce_field( 'si_nb_save_plugin_events', 'si_nb_plugin_events_nonce' ); ?>

			<div class="si-events-list">
				<?php foreach ( $labels as $key => $label ) : ?>
					<?php $event = $events[ $key ] ?? array(); ?>
					<div class="si-event-card">
						<div class="si-event-header">
							<div>
								<h4><?php echo esc_html( $label['title'] ); ?></h4>
								<p><?php echo esc_html( $label['description'] ); ?></p>
							</div>
							<label class="si-switch">
								<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( ! empty( $event['enabled'] ) ); ?> />
								<span class="si-slider"></span>
							</label>
						</div>

						<div class="si-event-body">
							<div class="si-channel-select">
								<span class="si-label">Active Channels:</span>
								<label class="si-checkbox">
									<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][channels][]" value="telegram" <?php checked( in_array( 'telegram', (array) ( $event['channels'] ?? array() ), true ) ); ?> />
									<span>Telegram</span>
								</label>
								<label class="si-checkbox">
									<input type="checkbox" name="events[<?php echo esc_attr( $key ); ?>][channels][]" value="slack" <?php checked( in_array( 'slack', (array) ( $event['channels'] ?? array() ), true ) ); ?> />
									<span>Slack</span>
								</label>
							</div>

							<div class="si-field">
								<label>Message Template</label>
								<textarea name="events[<?php echo esc_attr( $key ); ?>][template]" rows="3"><?php echo esc_textarea( $event['template'] ?? '' ); ?></textarea>
							</div>

							<div class="si-placeholders">
								<span>Available Variables:</span>
								<?php foreach ( $label['placeholders'] as $p ) : ?>
									<code>{<?php echo esc_html( $p ); ?>}</code>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="si-actions-bar">
				<?php submit_button( 'Save All Event Rules', 'primary', 'submit', false, array( 'class' => 'si-btn si-btn-lg si-btn-primary' ) ); ?>
			</div>
		</form>
		<?php
	}

	/* Options Saving & Validation */

	public function save_insights_channels(): void {
		$this->check_permissions( 'si_nb_save_insights_channels', 'si_nb_insights_channels_nonce' );
		$type     = sanitize_key( wp_unslash( $_POST['channel_type'] ?? '' ) );
		$channels = $this->get_insights_channels();

		if ( 'telegram' === $type ) {
			$channels['telegram_bot_token'] = sanitize_text_field( wp_unslash( $_POST['telegram_bot_token'] ?? '' ) );
			$channels['telegram_chat_id']   = sanitize_text_field( wp_unslash( $_POST['telegram_chat_id'] ?? '' ) );
		} elseif ( 'slack' === $type ) {
			$channels['slack_webhook_url'] = esc_url_raw( wp_unslash( $_POST['slack_webhook_url'] ?? '' ) );
		}

		update_option( SI_NB_OPTION_INSIGHTS_CHANNELS, $channels );
		$this->redirect_with_notice( 'insights', 'updated' );
	}

	public function save_plugin_channels(): void {
		$this->check_permissions( 'si_nb_save_plugin_channels', 'si_nb_plugin_channels_nonce' );
		$type     = sanitize_key( wp_unslash( $_POST['channel_type'] ?? '' ) );
		$channels = $this->get_plugin_channels();

		if ( 'telegram' === $type ) {
			$channels['telegram_bot_token'] = sanitize_text_field( wp_unslash( $_POST['telegram_bot_token'] ?? '' ) );
			$channels['telegram_chat_id']   = sanitize_text_field( wp_unslash( $_POST['telegram_chat_id'] ?? '' ) );
		} elseif ( 'slack' === $type ) {
			$channels['slack_webhook_url'] = esc_url_raw( wp_unslash( $_POST['slack_webhook_url'] ?? '' ) );
		}

		update_option( SI_NB_OPTION_PLUGIN_CHANNELS, $channels );
		$this->redirect_with_notice( 'plugin', 'updated' );
	}

	public function save_insights_events(): void {
		$this->check_permissions( 'si_nb_save_insights_events', 'si_nb_insights_events_nonce' );
		$raw    = (array) ( $_POST['events'] ?? array() );
		$events = $this->sanitize_events_input( $raw, $this->get_default_insights_events() );
		update_option( SI_NB_OPTION_INSIGHTS_EVENTS, $events );
		$this->redirect_with_notice( 'insights', 'updated' );
	}

	public function save_plugin_events(): void {
		$this->check_permissions( 'si_nb_save_plugin_events', 'si_nb_plugin_events_nonce' );
		$raw    = (array) ( $_POST['events'] ?? array() );
		$events = $this->sanitize_events_input( $raw, $this->get_default_plugin_events() );
		update_option( SI_NB_OPTION_PLUGIN_EVENTS, $events );
		$this->redirect_with_notice( 'plugin', 'updated' );
	}

	private function check_permissions( string $action, string $nonce ): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'si-notification-bridge' ) );
		}
		check_admin_referer( $action, $nonce );
	}

	private function sanitize_events_input( array $raw, array $defaults ): array {
		$sanitized = array();
		foreach ( $defaults as $key => $default ) {
			$input             = $raw[ $key ] ?? array();
			$sanitized[ $key ] = array(
				'enabled'  => ! empty( $input['enabled'] ),
				'channels' => array(),
				'template' => sanitize_textarea_field( $input['template'] ?? $default['template'] ),
			);
			if ( ! empty( $input['channels'] ) && is_array( $input['channels'] ) ) {
				foreach ( $input['channels'] as $ch ) {
					$ch = sanitize_key( $ch );
					if ( in_array( $ch, array( 'telegram', 'slack' ), true ) ) {
						$sanitized[ $key ]['channels'][] = $ch;
					}
				}
			}
		}
		return $sanitized;
	}

	public function maybe_show_notices(): void {
		if ( ! isset( $_GET['page'] ) || $_GET['page'] !== $this->menu_slug ) {
			return;
		}
		if ( isset( $_GET['si_nb_notice'] ) && 'updated' === $_GET['si_nb_notice'] ) {
			printf(
				'<div class="notice notice-success is-dismissible" style="margin: 20px 0 0 0; border-radius: 8px;"><p>%s</p></div>',
				esc_html__( 'Settings successfully synchronized.', 'si-notification-bridge' )
			);
		}
	}

	public function ajax_test_notification(): void {
		check_ajax_referer( 'si_nb_test_nonce', 'nonce' );

		if ( ! current_user_can( $this->capability ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'si-notification-bridge' ) ), 403 );
		}

		$channel = sanitize_key( wp_unslash( $_POST['channel'] ?? '' ) );
		$section = sanitize_key( wp_unslash( $_POST['section'] ?? '' ) );

		$msg = sprintf(
			"⚡ <b>SI Notification Bridge Test</b>\n\n<b>Hub:</b> %s\n<b>Channel:</b> %s\n<b>Timestamp:</b> %s",
			'insights' === $section ? 'SI Insights' : 'SI Commerce',
			strtoupper( $channel ),
			current_time( 'Y-m-d H:i:s' )
		);

		$success = 'telegram' === $channel ? $this->send_telegram( $msg, $section ) : $this->send_slack( $msg, $section );

		if ( $success ) {
			wp_send_json_success( array( 'message' => __( 'Notification test successfully delivered.', 'si-notification-bridge' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Delivery failed. Verify credentials/webhook target.', 'si-notification-bridge' ) ) );
		}
	}

	private function dispatch( string $event_key, array $placeholders, string $section ): void {
		$events = 'insights' === $section ? $this->get_insights_events() : $this->get_plugin_events();
		$event  = $events[ $event_key ] ?? null;

		if ( ! $event || empty( $event['enabled'] ) || empty( $event['channels'] ) ) {
			return;
		}

		$placeholders = array_merge(
			array(
				'site_name' => get_bloginfo( 'name' ),
				'site_url'  => home_url(),
				'time'      => current_time( 'M j, Y g:i a' ),
			),
			$placeholders
		);

		$message = $event['template'];
		foreach ( $placeholders as $k => $v ) {
			$message = str_replace( '{' . $k . '}', (string) $v, $message );
		}

		foreach ( $event['channels'] as $channel ) {
			if ( 'telegram' === $channel ) {
				$this->send_telegram( $message, $section );
			} elseif ( 'slack' === $channel ) {
				$this->send_slack( $message, $section );
			}
		}
	}

	private function send_telegram( string $message, string $section ): bool {
		$ch      = 'insights' === $section ? $this->get_insights_channels() : $this->get_plugin_channels();
		$token   = $ch['telegram_bot_token'] ?? '';
		$chat_id = $ch['telegram_chat_id'] ?? '';

		if ( empty( $token ) || empty( $chat_id ) ) {
			return false;
		}

		$url      = sprintf( 'https://api.telegram.org/bot%s/sendMessage', rawurlencode( $token ) );
		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'body'    => array(
					'chat_id'                  => $chat_id,
					'text'                     => $message,
					'parse_mode'               => 'HTML',
					'disable_web_page_preview' => true,
				),
			)
		);

		return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
	}

	private function send_slack( string $message, string $section ): bool {
		$ch      = 'insights' === $section ? $this->get_insights_channels() : $this->get_plugin_channels();
		$webhook = $ch['slack_webhook_url'] ?? '';

		if ( empty( $webhook ) ) {
			return false;
		}

		$response = wp_remote_post(
			$webhook,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'text' => $message ) ),
			)
		);

		return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
	}

	/* SI Insights Callbacks */

	public function on_user_register( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) return;

		$this->dispatch(
			'new_user',
			array(
				'user_id'    => (string) $user_id,
				'user_login' => $user->user_login,
				'user_email' => $user->user_email,
				'user_role'  => implode( ', ', (array) $user->roles ),
			),
			'insights'
		);
	}

	public function on_comment_post( int $comment_id, $approved ): void {
		if ( 1 !== (int) $approved ) return;
		$comment = get_comment( $comment_id );
		if ( ! $comment ) return;

		$post = get_post( $comment->comment_post_ID );
		$this->dispatch(
			'new_comment',
			array(
				'comment_author'  => $comment->comment_author,
				'comment_excerpt' => wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 20 ),
				'post_title'      => $post ? $post->post_title : '',
				'post_url'        => $post ? get_permalink( $post ) : '',
			),
			'insights'
		);
	}

	public function on_post_status_change( string $new, string $old, \WP_Post $post ): void {
		if ( 'publish' !== $new || 'publish' === $old ) return;
		$author = get_userdata( $post->post_author );

		$this->dispatch(
			'post_published',
			array(
				'post_title'  => $post->post_title,
				'post_author' => $author ? $author->display_name : 'Author',
				'post_url'    => get_permalink( $post ),
			),
			'insights'
		);
	}

	public function on_login_failed( string $username ): void {
		$ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
		$this->dispatch(
			'security_event',
			array(
				'event_type' => 'Failed Admin Login Attempt',
				'user_login' => sanitize_text_field( $username ),
				'ip_address' => sanitize_text_field( $ip ),
				'details'    => 'Multiple failures may indicate a brute-force attack.',
			),
			'insights'
		);
	}

	public function on_user_role_change( int $user_id, string $role, array $old_roles ): void {
		if ( 'administrator' === $role ) {
			$user = get_userdata( $user_id );
			$ip   = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';

			$this->dispatch(
				'security_event',
				array(
					'event_type' => 'Administrator Role Elevation',
					'user_login' => $user ? $user->user_login : 'ID: ' . $user_id,
					'ip_address' => sanitize_text_field( $ip ),
					'details'    => 'A user was granted full Administrator privileges.',
				),
				'insights'
			);
		}
	}

	public function on_shutdown_fatal_check(): void {
		$error = error_get_last();
		if ( $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			$this->dispatch(
				'php_fatal_error',
				array(
					'error_message' => $error['message'],
					'file_path'     => $error['file'],
					'line_number'   => (string) $error['line'],
				),
				'insights'
			);
		}
	}

	/* SI Commerce Callbacks */

	public function on_added_to_cart( $download_id = 0, $options = array() ): void {
		$download = edd_get_download( absint( $download_id ) );
		if ( ! $download ) return;

		$price_id = isset( $options['price_id'] ) ? absint( $options['price_id'] ) : null;
		$price    = edd_currency_filter( edd_format_amount( edd_get_download_final_price( $download_id, $options, $price_id ) ) );

		$this->dispatch(
			'added_to_cart',
			array(
				'product_name' => $download->get_name(),
				'product_id'   => (string) $download_id,
				'price'        => $price,
			),
			'plugin'
		);
	}

	public function on_purchase_complete( int $payment_id ): void {
		$payment = edd_get_payment( $payment_id );
		if ( ! $payment ) return;

		$cart_items = $payment->cart_details;
		$prod_names = array();
		$prod_ids   = array();

		if ( is_array( $cart_items ) ) {
			foreach ( $cart_items as $item ) {
				$prod_names[] = $item['name'] ?? '';
				$prod_ids[]   = $item['id'] ?? '';
			}
		}

		$this->dispatch(
			'purchase_completed',
			array(
				'payment_id'     => (string) $payment_id,
				'customer_email' => $payment->email ?? 'N/A',
				'product_names'  => implode( ', ', array_filter( $prod_names ) ),
				'product_ids'    => implode( ', ', array_filter( $prod_ids ) ),
				'amount'         => edd_currency_filter( edd_format_amount( $payment->total ) ),
			),
			'plugin'
		);
	}

	public function on_payment_status( int $payment_id, string $new_status, string $old_status ): void {
		$payment = edd_get_payment( $payment_id );
		if ( ! $payment ) return;

		$cart_items = $payment->cart_details;
		$prod_names = array();
		$prod_ids   = array();

		if ( is_array( $cart_items ) ) {
			foreach ( $cart_items as $item ) {
				$prod_names[] = $item['name'] ?? '';
				$prod_ids[]   = $item['id'] ?? '';
			}
		}

		$p = array(
			'payment_id'     => (string) $payment_id,
			'customer_email' => $payment->email ?? 'N/A',
			'product_names'  => implode( ', ', array_filter( $prod_names ) ),
			'product_ids'    => implode( ', ', array_filter( $prod_ids ) ),
			'amount'         => edd_currency_filter( edd_format_amount( $payment->total ) ),
		);

		if ( in_array( $new_status, array( 'complete', 'publish' ), true ) && 'complete' !== $old_status ) {
			$this->dispatch( 'payment_success', $p, 'plugin' );
		} elseif ( 'failed' === $new_status && 'failed' !== $old_status ) {
			$this->dispatch( 'payment_failure', $p, 'plugin' );
		}
	}

	public function on_refund( $refund_id = 0, $args = array(), $payment_id = 0 ): void {
		$payment = edd_get_payment( absint( $payment_id ) );
		if ( ! $payment ) return;

		$cart_items = $payment->cart_details;
		$prod_names = array();
		$prod_ids   = array();

		if ( is_array( $cart_items ) ) {
			foreach ( $cart_items as $item ) {
				$prod_names[] = $item['name'] ?? '';
				$prod_ids[]   = $item['id'] ?? '';
			}
		}

		$this->dispatch(
			'refund',
			array(
				'payment_id'     => (string) $payment_id,
				'customer_email' => $payment->email ?? 'N/A',
				'product_names'  => implode( ', ', array_filter( $prod_names ) ),
				'product_ids'    => implode( ', ', array_filter( $prod_ids ) ),
				'refund_amount'  => edd_currency_filter( edd_format_amount( $payment->total ) ),
			),
			'plugin'
		);
	}

	/* Data Accessors & Option Schemas */

	private function get_insights_channels(): array {
		return wp_parse_args( (array) get_option( SI_NB_OPTION_INSIGHTS_CHANNELS, array() ), array( 'telegram_bot_token' => '', 'telegram_chat_id' => '', 'slack_webhook_url' => '' ) );
	}

	private function get_plugin_channels(): array {
		return wp_parse_args( (array) get_option( SI_NB_OPTION_PLUGIN_CHANNELS, array() ), array( 'telegram_bot_token' => '', 'telegram_chat_id' => '', 'slack_webhook_url' => '' ) );
	}

	private function get_insights_events(): array {
		return $this->merge_events( (array) get_option( SI_NB_OPTION_INSIGHTS_EVENTS, array() ), $this->get_default_insights_events() );
	}

	private function get_plugin_events(): array {
		return $this->merge_events( (array) get_option( SI_NB_OPTION_PLUGIN_EVENTS, array() ), $this->get_default_plugin_events() );
	}

	private function merge_events( array $saved, array $defaults ): array {
		$merged = array();
		foreach ( $defaults as $k => $d ) {
			$merged[ $k ] = array(
				'enabled'  => ! empty( $saved[ $k ]['enabled'] ),
				'channels' => isset( $saved[ $k ]['channels'] ) && is_array( $saved[ $k ]['channels'] ) ? array_map( 'sanitize_key', $saved[ $k ]['channels'] ) : array(),
				'template' => isset( $saved[ $k ]['template'] ) ? (string) $saved[ $k ]['template'] : $d['template'],
			);
		}
		return $merged;
	}

	private function get_default_insights_events(): array {
		return array(
			'new_user'        => array( 'enabled' => false, 'channels' => array(), 'template' => "👤 <b>New User Registered</b>\nUser: {user_login}\nEmail: {user_email}\nRole: {user_role}" ),
			'new_comment'     => array( 'enabled' => false, 'channels' => array(), 'template' => "💬 <b>New Comment</b>\nAuthor: {comment_author}\nPost: {post_title}\nExcerpt: {comment_excerpt}" ),
			'post_published'  => array( 'enabled' => false, 'channels' => array(), 'template' => "📝 <b>Post Published</b>\nTitle: {post_title}\nAuthor: {post_author}\nURL: {post_url}" ),
			'php_fatal_error' => array( 'enabled' => true,  'channels' => array(), 'template' => "🚨 <b>PHP Fatal Error Encountered</b>\n<b>Error:</b> {error_message}\n<b>File:</b> {file_path}\n<b>Line:</b> {line_number}" ),
			'security_event'  => array( 'enabled' => true,  'channels' => array(), 'template' => "🛡️ <b>Critical Security Alert</b>\n<b>Event:</b> {event_type}\n<b>User:</b> {user_login}\n<b>IP:</b> {ip_address}\n<b>Note:</b> {details}" ),
		);
	}

	private function get_default_plugin_events(): array {
		return array(
			'added_to_cart'      => array( 'enabled' => false, 'channels' => array(), 'template' => "🛒 <b>Item Added to Cart</b>\nProduct: {product_name} (ID: {product_id})\nPrice: {price}" ),
			'purchase_completed' => array( 'enabled' => false, 'channels' => array(), 'template' => "✅ <b>Purchase Complete</b>\nOrder: #{payment_id}\nEmail: {customer_email}\nProducts: {product_names} (IDs: {product_ids})\nTotal: {amount}" ),
			'payment_success'    => array( 'enabled' => false, 'channels' => array(), 'template' => "💰 <b>Payment Success</b>\nOrder: #{payment_id}\nEmail: {customer_email}\nProducts: {product_names}\nAmount: {amount}" ),
			'payment_failure'    => array( 'enabled' => false, 'channels' => array(), 'template' => "❌ <b>Payment Failed</b>\nOrder: #{payment_id}\nEmail: {customer_email}\nAmount: {amount}" ),
			'refund'             => array( 'enabled' => false, 'channels' => array(), 'template' => "↩️ <b>Refund Processed</b>\nOrder: #{payment_id}\nEmail: {customer_email}\nRefund: {refund_amount}" ),
		);
	}

	private function get_insights_event_labels(): array {
		return array(
			'new_user'        => array( 'title' => 'User Registration', 'description' => 'Fires on new user profile creation', 'placeholders' => array( 'user_login', 'user_email', 'user_role', 'site_name', 'time' ) ),
			'new_comment'     => array( 'title' => 'Comment Post', 'description' => 'Fires when an approved comment is left', 'placeholders' => array( 'comment_author', 'comment_excerpt', 'post_title', 'post_url' ) ),
			'post_published'  => array( 'title' => 'Article Published', 'description' => 'Fires when a post is published', 'placeholders' => array( 'post_title', 'post_author', 'post_url', 'site_name' ) ),
			'php_fatal_error' => array( 'title' => 'PHP Fatal Error / Crash', 'description' => 'Fires when PHP encounters an unrecoverable runtime error', 'placeholders' => array( 'error_message', 'file_path', 'line_number', 'site_name', 'time' ) ),
			'security_event'  => array( 'title' => 'Critical Security Event', 'description' => 'Fires on failed logins and admin privilege changes', 'placeholders' => array( 'event_type', 'user_login', 'ip_address', 'details', 'time' ) ),
		);
	}

	private function get_plugin_event_labels(): array {
		return array(
			'added_to_cart'      => array( 'title' => 'Cart Addition', 'description' => 'Fires on EDD add to cart', 'placeholders' => array( 'product_name', 'product_id', 'price', 'site_name' ) ),
			'purchase_completed' => array( 'title' => 'Successful Purchase', 'description' => 'Fires on completed checkout', 'placeholders' => array( 'payment_id', 'customer_email', 'product_names', 'product_ids', 'amount', 'time' ) ),
			'payment_success'    => array( 'title' => 'Payment Success', 'description' => 'Fires when payment status updates to publish/complete', 'placeholders' => array( 'payment_id', 'customer_email', 'product_names', 'product_ids', 'amount' ) ),
			'payment_failure'    => array( 'title' => 'Payment Failed', 'description' => 'Fires when payment fails', 'placeholders' => array( 'payment_id', 'customer_email', 'amount' ) ),
			'refund'             => array( 'title' => 'Order Refund', 'description' => 'Fires when refund is issued', 'placeholders' => array( 'payment_id', 'customer_email', 'product_names', 'product_ids', 'refund_amount' ) ),
		);
	}

	private function edd_is_active(): bool {
		return defined( 'EDD_VERSION' ) || function_exists( 'edd_get_download' );
	}

	private function redirect_with_notice( string $tab, string $notice ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => $this->menu_slug, 'tab' => $tab, 'si_nb_notice' => $notice ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* CSS Interface */

	private function get_admin_css(): string {
		return <<<'CSS'
:root {
	--si-bg: #0f172a;
	--si-card-bg: rgba(255, 255, 255, 0.92);
	--si-primary: #6366f1;
	--si-primary-hover: #4f46e5;
	--si-text: #1e293b;
	--si-subtext: #64748b;
	--si-border: rgba(226, 232, 240, 0.8);
	--si-radius: 16px;
	--si-shadow: 0 10px 30px -5px rgba(0, 0, 0, 0.05), 0 4px 6px -2px rgba(0, 0, 0, 0.02);
}

.si-dashboard {
	max-width: 1140px;
	margin: 20px auto 40px auto;
	font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
	color: var(--si-text);
}

.si-header {
	background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 50%, #311042 100%);
	padding: 40px;
	border-radius: var(--si-radius);
	color: #ffffff;
	box-shadow: 0 20px 40px -15px rgba(15, 23, 42, 0.3);
	margin-bottom: 24px;
	position: relative;
	overflow: hidden;
}

.si-header::before {
	content: '';
	position: absolute;
	top: -50%;
	right: -20%;
	width: 400px;
	height: 400px;
	background: radial-gradient(circle, rgba(99, 102, 241, 0.25) 0%, transparent 70%);
	pointer-events: none;
}

.si-badge {
	display: inline-block;
	background: rgba(255, 255, 255, 0.12);
	backdrop-filter: blur(8px);
	border: 1px solid rgba(255, 255, 255, 0.2);
	padding: 4px 12px;
	border-radius: 20px;
	font-size: 11px;
	font-weight: 600;
	text-transform: uppercase;
	letter-spacing: 0.5px;
	color: #a5b4fc;
	margin-bottom: 12px;
}

.si-header h1 {
	font-size: 32px;
	font-weight: 800;
	margin: 0 0 8px 0;
	color: #ffffff;
	letter-spacing: -0.5px;
}

.si-header p {
	margin: 0;
	font-size: 15px;
	color: #94a3b8;
}

.si-tabs {
	display: flex;
	gap: 12px;
	margin-bottom: 24px;
}

.si-tab {
	display: inline-flex;
	align-items: center;
	gap: 10px;
	padding: 14px 24px;
	background: #ffffff;
	border: 1px solid var(--si-border);
	border-radius: 12px;
	font-size: 14px;
	font-weight: 600;
	color: var(--si-subtext);
	text-decoration: none;
	transition: all 0.2s ease;
	box-shadow: var(--si-shadow);
}

.si-tab .dashicons {
	font-size: 18px;
	width: 18px;
	height: 18px;
	color: #94a3b8;
}

.si-tab:hover {
	color: var(--si-primary);
	border-color: #c7d2fe;
	transform: translateY(-1px);
}

.si-tab.active {
	background: var(--si-primary);
	color: #ffffff;
	border-color: var(--si-primary);
	box-shadow: 0 10px 20px -5px rgba(99, 102, 241, 0.4);
}

.si-tab.active .dashicons {
	color: #ffffff;
}

.si-card-grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(480px, 1fr));
	gap: 24px;
	margin-bottom: 36px;
}

.si-card {
	background: var(--si-card-bg);
	border: 1px solid var(--si-border);
	border-radius: var(--si-radius);
	padding: 28px;
	box-shadow: var(--si-shadow);
	display: flex;
	flex-direction: column;
	justify-content: space-between;
}

.si-card-header {
	display: flex;
	align-items: center;
	gap: 16px;
	margin-bottom: 24px;
}

.si-icon {
	width: 48px;
	height: 48px;
	border-radius: 12px;
	display: flex;
	align-items: center;
	justify-content: center;
}

.si-icon.telegram {
	background: #e0f2fe;
	color: #0284c7;
}

.si-icon.slack {
	background: #fef3c7;
	color: #d97706;
}

.si-icon .dashicons {
	font-size: 24px;
	width: 24px;
	height: 24px;
}

.si-card-header h3 {
	margin: 0;
	font-size: 18px;
	font-weight: 700;
}

.si-subtext {
	font-size: 13px;
	color: var(--si-subtext);
}

.si-field {
	margin-bottom: 18px;
}

.si-field label {
	display: block;
	font-size: 13px;
	font-weight: 600;
	margin-bottom: 6px;
	color: #334155;
}

.si-field input[type="text"],
.si-field input[type="url"],
.si-field input[type="password"],
.si-field textarea {
	width: 100%;
	padding: 11px 14px;
	border: 1px solid #cbd5e1;
	border-radius: 10px;
	font-size: 14px;
	background: #ffffff;
	transition: all 0.2s ease;
}

.si-field input:focus,
.si-field textarea:focus {
	border-color: var(--si-primary);
	box-shadow: 0 0 0 4px rgba(99, 102, 241, 0.15);
	outline: none;
}

.si-field textarea {
	font-family: monospace;
	resize: vertical;
}

.si-input-group {
	display: flex;
	gap: 8px;
}

.si-btn-icon {
	background: #f1f5f9;
	border: 1px solid #cbd5e1;
	border-radius: 10px;
	padding: 0 14px;
	cursor: pointer;
	color: var(--si-subtext);
	display: flex;
	align-items: center;
}

.si-btn-icon:hover {
	background: #e2e8f0;
	color: var(--si-text);
}

.si-card-footer {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding-top: 16px;
	border-top: 1px solid var(--si-border);
	margin-top: 12px;
}

.si-btn {
	padding: 10px 20px;
	border-radius: 10px;
	font-size: 13px;
	font-weight: 600;
	cursor: pointer;
	border: none;
	transition: all 0.2s ease;
	display: inline-flex;
	align-items: center;
	gap: 6px;
	text-decoration: none;
}

.si-btn-primary {
	background: var(--si-primary) !important;
	color: #ffffff !important;
}

.si-btn-primary:hover {
	background: var(--si-primary-hover) !important;
	transform: translateY(-1px);
}

.si-btn-test {
	background: #f1f5f9;
	color: var(--si-subtext);
	border: 1px solid #cbd5e1;
}

.si-btn-test:hover {
	background: #e2e8f0;
	color: var(--si-text);
}

.si-btn-lg {
	padding: 14px 28px;
	font-size: 15px;
	border-radius: 12px;
}

.si-nb-test-status {
	font-size: 13px;
	margin-top: 10px;
	font-weight: 500;
}

.si-nb-test-status.success { color: #10b981; }
.si-nb-test-status.error { color: #ef4444; }

.si-section-title {
	margin: 36px 0 20px 0;
}

.si-section-title h2 {
	font-size: 20px;
	font-weight: 700;
	margin: 0;
}

.si-events-list {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.si-event-card {
	background: var(--si-card-bg);
	border: 1px solid var(--si-border);
	border-radius: var(--si-radius);
	overflow: hidden;
	box-shadow: var(--si-shadow);
}

.si-event-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 20px 24px;
	background: rgba(248, 250, 252, 0.8);
	border-bottom: 1px solid var(--si-border);
}

.si-event-header h4 {
	margin: 0 0 4px 0;
	font-size: 16px;
	font-weight: 700;
}

.si-event-header p {
	margin: 0;
	font-size: 13px;
	color: var(--si-subtext);
}

.si-event-body {
	padding: 24px;
}

.si-channel-select {
	display: flex;
	align-items: center;
	gap: 16px;
	margin-bottom: 20px;
}

.si-channel-select .si-label {
	font-size: 13px;
	font-weight: 600;
	color: #334155;
}

.si-checkbox {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	font-size: 13px;
	cursor: pointer;
}

.si-placeholders {
	font-size: 12px;
	color: var(--si-subtext);
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
	margin-top: 12px;
}

.si-placeholders code {
	background: #eeefef;
	color: #4f46e5;
	padding: 3px 8px;
	border-radius: 6px;
	font-size: 11px;
	font-weight: 600;
}

/* Switches */
.si-switch {
	position: relative;
	display: inline-block;
	width: 44px;
	height: 24px;
}

.si-switch input { opacity: 0; width: 0; height: 0; }

.si-slider {
	position: absolute;
	cursor: pointer;
	inset: 0;
	background-color: #cbd5e1;
	transition: .2s;
	border-radius: 24px;
}

.si-slider:before {
	position: absolute;
	content: "";
	height: 18px;
	width: 18px;
	left: 3px;
	bottom: 3px;
	background-color: white;
	transition: .2s;
	border-radius: 50%;
}

input:checked + .si-slider { background-color: var(--si-primary); }
input:checked + .si-slider:before { transform: translateX(20px); }

.si-actions-bar {
	margin-top: 24px;
	display: flex;
	justify-content: flex-end;
}

.si-alert {
	background: #fffbeb;
	border: 1px solid #fef3c7;
	border-radius: 12px;
	padding: 16px 20px;
	display: flex;
	align-items: center;
	gap: 12px;
	color: #b45309;
	margin-bottom: 24px;
}
CSS;
	}

	private function get_admin_js(): string {
		return <<<'JS'
(function($){
	'use strict';

	$(document).on('click', '.si-nb-test-btn', function(e){
		e.preventDefault();
		var $btn = $(this);
		var channel = $btn.data('channel');
		var section = $btn.data('section');
		var $card = $btn.closest('.si-card');
		var $status = $card.find('.si-nb-test-status');

		$btn.prop('disabled', true);
		$status.text(si_nb_ajax.i18n.sending).removeClass('success error').show();

		$.ajax({
			url: si_nb_ajax.url,
			method: 'POST',
			data: {
				action: 'si_nb_test_notification',
				nonce: si_nb_ajax.nonce,
				channel: channel,
				section: section
			},
			success: function(response){
				if (response.success) {
					$status.text(response.data.message).addClass('success');
				} else {
					$status.text(response.data ? response.data.message : si_nb_ajax.i18n.failed).addClass('error');
				}
			},
			error: function(){
				$status.text(si_nb_ajax.i18n.error).addClass('error');
			},
			complete: function(){
				$btn.prop('disabled', false);
			}
		});
	});

	$(document).on('click', '.si-toggle-vis', function(e){
		e.preventDefault();
		var $btn = $(this);
		var $input = $('#' + $btn.data('target'));
		var type = $input.attr('type') === 'password' ? 'text' : 'password';
		$input.attr('type', type);
		$btn.find('.dashicons').toggleClass('dashicons-visibility dashicons-hidden');
	});
})(jQuery);
JS;
	}
}

// Instant initialization for MU plugin scope
SI_Notification_Bridge::instance();
