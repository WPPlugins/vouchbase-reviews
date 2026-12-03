<?php
/**
 * Settings page and option handling.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WooCommerce admin settings for Vouchbase.
 */
class Vouchbase_Settings {

	const OPTION_NAME = 'vouchbase_settings';
	const CONNECTION_OPTION = 'vouchbase_connection';
	const PAGE_SLUG     = 'vouchbase-reviews';
	const SETTINGS_GROUP = 'vouchbase_reviews';

	/**
	 * The welcome notice was printed, so the dismiss script should follow.
	 *
	 * @var bool
	 */
	private $welcome_notice_shown = false;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'update_option_' . self::OPTION_NAME, array( $this, 'maybe_connect_after_save' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( VOUCHBASE_REVIEWS_FILE ), array( $this, 'plugin_action_links' ) );
		add_action( 'admin_notices', array( $this, 'render_welcome_notice' ) );
		add_action( 'wp_ajax_vouchbase_dismiss_welcome', array( $this, 'dismiss_welcome_notice' ) );
		add_action( 'admin_post_vouchbase_dismiss_tool', array( $this, 'dismiss_other_tool' ) );
	}

	/**
	 * Settings link on the Plugins screen, first in the row.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function plugin_action_links( $links ) {
		$url      = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$settings = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'vouchbase-reviews' ) . '</a>';
		array_unshift( $links, $settings );
		return $links;
	}

	/**
	 * Welcome notice on the Plugins screen and the WordPress dashboard
	 * while no API key is saved. Dismissal is per user.
	 */
	public function render_welcome_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}

		$settings = $this->get_settings();
		$api_key  = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		if ( '' !== $api_key ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), 'vouchbase_welcome_dismissed', true ) ) {
			return;
		}

		$this->welcome_notice_shown = true;
		add_action( 'admin_footer', array( $this, 'render_welcome_dismiss_script' ) );

		$connect_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		echo '<div class="notice notice-info is-dismissible" id="vouchbase-welcome-notice"><p>';
		echo esc_html__( 'Vouchbase Reviews is active. Connect it to your Vouchbase account to start collecting verified reviews.', 'vouchbase-reviews' );
		echo ' <a class="button button-primary" href="' . esc_url( $connect_url ) . '">';
		echo esc_html__( 'Connect', 'vouchbase-reviews' );
		echo '</a></p></div>';
	}

	/**
	 * Store the welcome dismissal for the current user.
	 */
	public function dismiss_welcome_notice() {
		check_ajax_referer( 'vouchbase_dismiss_welcome' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You cannot dismiss this notice.', 'vouchbase-reviews' ), '', array( 'response' => 403 ) );
		}

		update_user_meta( get_current_user_id(), 'vouchbase_welcome_dismissed', '1' );
		wp_die();
	}

	/**
	 * Persist the welcome dismissal when the notice's dismiss control is used.
	 */
	public function render_welcome_dismiss_script() {
		if ( ! $this->welcome_notice_shown ) {
			return;
		}

		$payload = array(
			'action'      => 'vouchbase_dismiss_welcome',
			'_ajax_nonce' => wp_create_nonce( 'vouchbase_dismiss_welcome' ),
		);

		echo '<script>';
		echo 'jQuery(function($){$("#vouchbase-welcome-notice").on("click",".notice-dismiss",function(){$.post(';
		echo wp_json_encode( admin_url( 'admin-ajax.php' ) );
		echo ',';
		echo wp_json_encode( $payload );
		echo ');});});';
		echo '</script>';
	}

	/**
	 * Add settings page under WooCommerce.
	 */
	public function register_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Vouchbase Reviews', 'vouchbase-reviews' ),
			__( 'Vouchbase Reviews', 'vouchbase-reviews' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the vouchbase_settings option with Settings API.
	 */
	public function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(
					'trigger_status' => 'completed',
				),
			)
		);

		add_settings_section(
			'vouchbase_reviews_credentials',
			__( 'Credentials', 'vouchbase-reviews' ),
			static function () {
				echo '<p>';
				echo esc_html__(
					'Enter the API key and webhook secret from your Vouchbase dashboard. Rotated credentials overwrite the previous values on save.',
					'vouchbase-reviews'
				);
				echo '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_field(
			'api_key',
			__( 'API key', 'vouchbase-reviews' ),
			array( $this, 'render_api_key_field' ),
			self::PAGE_SLUG,
			'vouchbase_reviews_credentials'
		);

		add_settings_field(
			'webhook_secret',
			__( 'Webhook secret', 'vouchbase-reviews' ),
			array( $this, 'render_webhook_secret_field' ),
			self::PAGE_SLUG,
			'vouchbase_reviews_credentials'
		);

		add_settings_section(
			'vouchbase_reviews_behaviour',
			__( 'When to send orders', 'vouchbase-reviews' ),
			static function () {
				echo '<p>';
				echo esc_html__(
					'Choose which WooCommerce order status triggers a review invitation.',
					'vouchbase-reviews'
				);
				echo '</p>';
				echo '<p>';
				echo esc_html__(
					'The reply-to address for invitation emails is set on your Vouchbase dashboard, under Invitation settings.',
					'vouchbase-reviews'
				);
				echo '</p>';
			},
			self::PAGE_SLUG
		);

		add_settings_field(
			'trigger_status',
			__( 'Order status', 'vouchbase-reviews' ),
			array( $this, 'render_trigger_status_field' ),
			self::PAGE_SLUG,
			'vouchbase_reviews_behaviour'
		);

	}

	/**
	 * Get stored settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings() {
		$defaults = array(
			'api_key'        => '',
			'webhook_secret' => '',
			'trigger_status' => 'completed',
			'support_email'  => null,
		);

		$stored = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array_merge( $defaults, $stored );
	}

	/**
	 * Sanitize settings on save.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ) {
		$existing = $this->get_settings();
		$output   = $existing;

		if ( ! is_array( $input ) ) {
			return $output;
		}

		if ( array_key_exists( 'api_key', $input ) ) {
			$api_key = trim( (string) $input['api_key'] );
			if ( '' === $api_key ) {
				// Empty submission preserves the stored key.
			} elseif ( 0 !== strpos( $api_key, 'vb_' ) ) {
				add_settings_error(
					self::OPTION_NAME,
					'invalid_api_key',
					__( 'API key must start with vb_.', 'vouchbase-reviews' )
				);
			} else {
				$output['api_key'] = $api_key;
			}
		}

		if ( array_key_exists( 'webhook_secret', $input ) ) {
			$secret = trim( (string) $input['webhook_secret'] );
			if ( '' === $secret ) {
				// Empty submission preserves the stored secret.
			} elseif ( 0 !== strpos( $secret, 'whsec_' ) ) {
				add_settings_error(
					self::OPTION_NAME,
					'invalid_webhook_secret',
					__( 'Webhook secret must start with whsec_.', 'vouchbase-reviews' )
				);
			} else {
				$output['webhook_secret'] = $secret;
			}
		}

		if ( array_key_exists( 'trigger_status', $input ) ) {
			$trigger = trim( (string) $input['trigger_status'] );
			if ( in_array( $trigger, array( 'completed', 'processing' ), true ) ) {
				$output['trigger_status'] = $trigger;
			} else {
				$output['trigger_status'] = 'completed';
			}
		}

		if ( array_key_exists( 'support_email', $input ) ) {
			$email = trim( (string) $input['support_email'] );
			if ( '' === $email ) {
				$output['support_email'] = null;
			} elseif ( is_email( $email ) ) {
				$output['support_email'] = $email;
			} else {
				add_settings_error(
					self::OPTION_NAME,
					'invalid_support_email',
					__( 'Support email must be a valid email address.', 'vouchbase-reviews' )
				);
			}
		}

		return $output;
	}

	/**
	 * Render API key field (password input, masked display — same pattern as the
	 * webhook secret; neither secret is ever rendered in clear).
	 */
	public function render_api_key_field() {
		$settings = $this->get_settings();
		$api_key  = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';

		printf(
			'<input type="password" class="regular-text" name="%1$s[api_key]" value="" autocomplete="new-password" spellcheck="false" placeholder="%2$s" />',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $this->mask_secret( $api_key ) )
		);

		echo '<p class="description">';
		echo esc_html__( 'From your Vouchbase dashboard: shown once when you connect your store, and a new one on the Plugin connection page.', 'vouchbase-reviews' );
		echo '</p>';

		if ( '' !== $api_key ) {
			echo '<p class="description">';
			printf(
				/* translators: %s: masked key suffix */
				esc_html__( 'Saved key ends with %s. Enter a new value to rotate.', 'vouchbase-reviews' ),
				esc_html( substr( $api_key, -4 ) )
			);
			echo '</p>';
		}
	}

	/**
	 * Render webhook secret field (password input, masked display).
	 */
	public function render_webhook_secret_field() {
		$settings = $this->get_settings();
		$secret   = isset( $settings['webhook_secret'] ) ? (string) $settings['webhook_secret'] : '';

		printf(
			'<input type="password" class="regular-text" name="%1$s[webhook_secret]" value="" autocomplete="new-password" spellcheck="false" placeholder="%2$s" />',
			esc_attr( self::OPTION_NAME ),
			esc_attr( $this->mask_secret( $secret ) )
		);

		echo '<p class="description">';
		echo esc_html__( 'Shown with your API key, on the same screen.', 'vouchbase-reviews' );
		echo '</p>';

		if ( '' !== $secret ) {
			echo '<p class="description">';
			printf(
				/* translators: %s: masked secret suffix */
				esc_html__( 'Saved secret ends with %s. Enter a new value to rotate.', 'vouchbase-reviews' ),
				esc_html( substr( $secret, -4 ) )
			);
			echo '</p>';
		}
	}

	/**
	 * Render trigger status select.
	 */
	public function render_trigger_status_field() {
		$settings = $this->get_settings();
		$current  = isset( $settings['trigger_status'] ) ? (string) $settings['trigger_status'] : 'completed';

		echo '<select name="' . esc_attr( self::OPTION_NAME ) . '[trigger_status]">';
		printf(
			'<option value="completed" %1$s>%2$s</option>',
			selected( $current, 'completed', false ),
			esc_html__( 'Completed', 'vouchbase-reviews' )
		);
		printf(
			'<option value="processing" %1$s>%2$s</option>',
			selected( $current, 'processing', false ),
			esc_html__( 'Processing', 'vouchbase-reviews' )
		);
		echo '</select>';
	}

	/**
	 * Mask a secret for display, showing only the last four characters.
	 *
	 * @param string $secret Stored secret.
	 * @return string
	 */
	public function mask_secret( $secret ) {
		if ( '' === $secret ) {
			return '';
		}

		if ( strlen( $secret ) <= 4 ) {
			return str_repeat( '•', strlen( $secret ) );
		}

		return str_repeat( '•', max( 8, strlen( $secret ) - 4 ) ) . substr( $secret, -4 );
	}

	/**
	 * Merge fields into the stored connection record. Autoload stays off.
	 * Keys in $remove are deleted. Other stored keys are left as they are.
	 *
	 * @param array<string, mixed> $fields Fields to write.
	 * @param string[]             $remove Keys to drop.
	 */
	public function merge_connection( array $fields, array $remove = array() ) {
		$current = get_option( self::CONNECTION_OPTION, array() );
		if ( ! is_array( $current ) ) {
			$current = array();
		}

		foreach ( $fields as $key => $value ) {
			$current[ $key ] = $value;
		}

		foreach ( $remove as $key ) {
			unset( $current[ $key ] );
		}

		update_option( self::CONNECTION_OPTION, $current, false );
	}

	/**
	 * After a save that changes the API key or webhook secret, run the
	 * existing connection test once. The Settings API redirects back, and
	 * the transient notice shows that result. Saves that change neither
	 * key do not test. Activation uses add_option, so this hook does not run then.
	 *
	 * @param mixed $old_value Previous stored settings.
	 * @param mixed $value     Settings just written.
	 */
	public function maybe_connect_after_save( $old_value, $value ) {
		if ( ! is_array( $old_value ) ) {
			$old_value = array();
		}
		if ( ! is_array( $value ) ) {
			return;
		}

		$old_key    = isset( $old_value['api_key'] ) ? (string) $old_value['api_key'] : '';
		$new_key    = isset( $value['api_key'] ) ? (string) $value['api_key'] : '';
		$old_secret = isset( $old_value['webhook_secret'] ) ? (string) $old_value['webhook_secret'] : '';
		$new_secret = isset( $value['webhook_secret'] ) ? (string) $value['webhook_secret'] : '';

		if ( $old_key === $new_key && $old_secret === $new_secret ) {
			return;
		}

		$tester = new Vouchbase_Test_Connection( $this );
		$result = $tester->run_test( $this->get_settings() );

		set_transient(
			'vouchbase_test_connection_' . get_current_user_id(),
			$result,
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$test_result = get_transient( 'vouchbase_test_connection_' . get_current_user_id() );
		if ( false !== $test_result ) {
			delete_transient( 'vouchbase_test_connection_' . get_current_user_id() );
			$this->render_test_result_notice( $test_result );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab chooses which panel to draw; it changes nothing.
		$requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$tab       = in_array( $requested, array( 'site', 'status' ), true ) ? $requested : 'connection';

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Vouchbase Reviews', 'vouchbase-reviews' ) . '</h1>';
		settings_errors( self::OPTION_NAME );
		$this->render_tabs( $tab );

		if ( 'site' === $tab ) {
			$this->render_site_tab();
		} elseif ( 'status' === $tab ) {
			$this->render_status_tab();
		} else {
			$this->render_connection_tab();
		}

		echo '</div>';
	}

	/**
	 * Tab links. An unknown tab is Connection, and Connection has no query arg,
	 * so the welcome notice's Connect link still opens it.
	 *
	 * @param string $current connection|site|status.
	 */
	private function render_tabs( $current ) {
		$tabs = array(
			'connection' => __( 'Connection', 'vouchbase-reviews' ),
			'site'       => __( 'On your site', 'vouchbase-reviews' ),
			'status'     => __( 'Status', 'vouchbase-reviews' ),
		);

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
			if ( 'connection' !== $slug ) {
				$url = add_query_arg( 'tab', $slug, $url );
			}
			$class = ( $slug === $current ) ? 'nav-tab nav-tab-active' : 'nav-tab';
			echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Connection tab: status, account, credentials, when to send orders, save, test.
	 */
	private function render_connection_tab() {
		$settings = $this->get_settings();
		$api_key  = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';

		if ( '' === $api_key ) {
			$this->render_account_box();
		} else {
			$this->render_status_box( $settings );
			$this->render_account_box();
		}

		if ( $this->diagnostics_need_a_look() ) {
			$url = add_query_arg( 'tab', 'status', admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
			echo '<p class="description"><a href="' . esc_url( $url ) . '">';
			echo esc_html__( 'Something needs a look on the Status tab.', 'vouchbase-reviews' );
			echo '</a></p>';
		}

		$this->render_other_tool_notices();

		echo '<form method="post" action="options.php">';
		settings_fields( self::SETTINGS_GROUP );
		do_settings_sections( self::PAGE_SLUG );
		$save_label = ( '' === $api_key )
			? __( 'Save and connect', 'vouchbase-reviews' )
			: __( 'Save settings', 'vouchbase-reviews' );
		submit_button( $save_label );
		echo '</form>';

		echo '<hr />';
		echo '<h2>' . esc_html__( 'Test connection', 'vouchbase-reviews' ) . '</h2>';
		echo '<p>' . esc_html__( 'Verify your credentials against Vouchbase without sending order data.', 'vouchbase-reviews' ) . '</p>';
		// 0.9.5 (S160, D-OH-2): the merchant-facing half of the base-country rule.
		// 0.9.6 (S184, D-F176-1): shown only while the store address is unset.
		if ( ! Vouchbase_Http_Config::base_country_configured() ) {
			echo '<p class="description">' . esc_html__( 'Vouchbase reads your store\'s country from WooCommerce > Settings > General (Store address). Until that address is saved, every invitation uses your domestic delay.', 'vouchbase-reviews' ) . '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'vouchbase_test_connection', 'vouchbase_test_connection_nonce' );
		echo '<input type="hidden" name="action" value="vouchbase_test_connection" />';
		submit_button( __( 'Test connection', 'vouchbase-reviews' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * On your site: the site badge section and the reviews link, unchanged,
	 * plus one line for the My Account button.
	 */
	private function render_site_tab() {
		// 0.9.8 (S237, D-S234-5): dashboard-canonical placements; the plugin
		// lists the local tools and links to the switches.
		// 0.9.10 (S526) the link is built from the base URL and goes to the badge page.
		echo '<h2>' . esc_html__( 'Site Badge', 'vouchbase-reviews' ) . '</h2>';
		if ( class_exists( 'Vouchbase_Site_Badge' ) && Vouchbase_Site_Badge::is_renderable() ) {
			echo '<p>' . esc_html__( 'Show your verified review score on your site. Add the "Vouchbase site badge" block in the editor, the [vouchbase_badge] shortcode, or the classic widget under Appearance > Widgets.', 'vouchbase-reviews' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Show your verified review score on your site with the "Vouchbase site badge" block, the [vouchbase_badge] shortcode, or the classic widget. Run Test connection once so this store receives its badge details.', 'vouchbase-reviews' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Using Elementor? Search the panel for "Vouchbase site badge".', 'vouchbase-reviews' ) . '</p>';
		echo '<p>' . esc_html__( 'Badge placements on your product, shop, cart and checkout pages are managed on your Vouchbase dashboard.', 'vouchbase-reviews' );
		echo ' <a href="' . esc_url( Vouchbase_Http_Config::api_base_url() . '/dashboard/badge#badge-placements' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open badge placements', 'vouchbase-reviews' ) . '</a></p>';

		echo '<hr />';
		echo '<h2>' . esc_html__( 'Reviews from Vouchbase', 'vouchbase-reviews' ) . '</h2>';
		echo '<p>' . esc_html__( 'View the WooCommerce reviews created by Vouchbase for this store.', 'vouchbase-reviews' ) . '</p>';
		echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=product&page=product-reviews&vouchbase_only=1' ) ) . '">';
		echo esc_html__( 'View reviews delivered by Vouchbase', 'vouchbase-reviews' );
		echo '</a></p>';

		$on   = class_exists( 'Vouchbase_My_Account_Button' ) && Vouchbase_My_Account_Button::is_enabled();
		$base = Vouchbase_Http_Config::api_base_url();
		echo '<p>';
		echo esc_html__( 'My Account button:', 'vouchbase-reviews' ) . ' ';
		echo $on ? esc_html__( 'On', 'vouchbase-reviews' ) : esc_html__( 'Off', 'vouchbase-reviews' );
		echo '. ';
		echo esc_html__( 'Switched on your', 'vouchbase-reviews' );
		echo ' <a href="' . esc_url( $base . '/dashboard/invitations' ) . '" target="_blank" rel="noopener noreferrer">';
		echo esc_html__( 'Vouchbase dashboard', 'vouchbase-reviews' );
		echo '</a>.</p>';
	}

	/**
	 * Status tab: the same diagnostic tables, with one line above them.
	 */
	private function render_status_tab() {
		echo '<p>' . esc_html__( 'For troubleshooting. Nothing here needs changing day to day.', 'vouchbase-reviews' ) . '</p>';
		echo '<h2>' . esc_html__( 'Status', 'vouchbase-reviews' ) . '</h2>';
		$this->render_review_button_status();
		echo '<hr />';
		$this->render_delivered_reviews_status();
	}

	/**
	 * Whether the Status tab is showing a problem the merchant should see.
	 * The same facts as those tables: an overdue or failed My Account check,
	 * email removal still running, or page caches still waiting.
	 *
	 * @return bool
	 */
	private function diagnostics_need_a_look() {
		if ( class_exists( 'Vouchbase_Review_Buttons' ) ) {
			$status = Vouchbase_Review_Buttons::status();
			$last   = isset( $status['last'] ) ? $status['last'] : null;
			if ( is_array( $last ) && isset( $last['outcome'] ) && 'failed' === $last['outcome'] ) {
				return true;
			}
			$next = isset( $status['next_run'] ) ? $status['next_run'] : false;
			if ( is_int( $next ) && $next < time() - 900 ) {
				return true;
			}
		}

		if ( ! class_exists( 'Vouchbase_Store_Copy' ) ) {
			return false;
		}

		$cleared = ( '1' === get_option( Vouchbase_Store_Copy::OPTION_CLEARED ) );
		if ( ! $cleared ) {
			return true;
		}

		$pending = get_option( Vouchbase_Store_Copy::OPTION_PURGE, false );
		return is_array( $pending ) && array() !== $pending;
	}

	/**
	 * Other review plugins that are active and not dismissed by this user.
	 * One notice each. Folder names only; no request leaves the site.
	 */
	private function render_other_tool_notices() {
		$active    = $this->active_plugin_folders();
		$dismissed = get_user_meta( get_current_user_id(), 'vouchbase_dismissed_tools', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = array();
		}

		$help = Vouchbase_Http_Config::api_base_url() . '/help/other-review-tools';

		foreach ( $this->other_review_tools() as $folder => $tool ) {
			if ( empty( $active[ $folder ] ) || in_array( $folder, $dismissed, true ) ) {
				continue;
			}

			$dismiss = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'vouchbase_dismiss_tool',
						'folder' => $folder,
					),
					admin_url( 'admin-post.php' )
				),
				'vouchbase_dismiss_tool_' . $folder
			);

			echo '<div class="notice notice-info inline"><p>';
			if ( 'replace' === $tool['line'] ) {
				printf(
					/* translators: %s: the other plugin's name */
					esc_html__( '%s may replace WooCommerce\'s review section. If it does, reviews from Vouchbase won\'t show on your product pages.', 'vouchbase-reviews' ),
					esc_html( $tool['name'] )
				);
				echo ' <a href="' . esc_url( $help ) . '" target="_blank" rel="noopener">';
				echo esc_html__( 'Check', 'vouchbase-reviews' );
				echo '</a>';
			} else {
				printf(
					/* translators: %s: the other plugin's name */
					esc_html__( '%s is also active. It may email your customers about reviews as well, so they could be asked more than once.', 'vouchbase-reviews' ),
					esc_html( $tool['name'] )
				);
				echo ' <a href="' . esc_url( $help ) . '" target="_blank" rel="noopener">';
				echo esc_html__( 'What this means', 'vouchbase-reviews' );
				echo '</a>';
			}
			echo ' <a href="' . esc_url( $dismiss ) . '">';
			echo esc_html__( 'Dismiss', 'vouchbase-reviews' );
			echo '</a></p></div>';
		}
	}

	/**
	 * Folder name => notice. Email lines and replace lines are fixed here.
	 *
	 * @return array<string, array{name:string, line:string}>
	 */
	private function other_review_tools() {
		return array(
			'customer-reviews-woocommerce'       => array(
				'name' => 'Customer Reviews for WooCommerce',
				'line' => 'email',
			),
			'trustpilot-reviews'                 => array(
				'name' => 'Trustpilot',
				'line' => 'email',
			),
			'google-listings-and-ads'            => array(
				'name' => 'Google for WooCommerce',
				'line' => 'email',
			),
			'judgeme-product-reviews-woocommerce' => array(
				'name' => 'Judge.me',
				'line' => 'replace',
			),
			'yotpo-social-reviews-for-woocommerce' => array(
				'name' => 'Yotpo',
				'line' => 'replace',
			),
		);
	}

	/**
	 * Active plugin folders from this site and, on multisite, the network.
	 *
	 * @return array<string, bool>
	 */
	private function active_plugin_folders() {
		$folders = array();
		$plugins = get_option( 'active_plugins', array() );
		if ( is_array( $plugins ) ) {
			foreach ( $plugins as $plugin ) {
				$this->remember_plugin_folder( $folders, $plugin );
			}
		}

		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) ) {
				foreach ( array_keys( $network ) as $plugin ) {
					$this->remember_plugin_folder( $folders, $plugin );
				}
			}
		}

		return $folders;
	}

	/**
	 * Record folder/file.php as its folder.
	 *
	 * @param array<string, bool> $folders Folder set, by reference.
	 * @param mixed               $plugin  One active_plugins entry.
	 */
	private function remember_plugin_folder( array &$folders, $plugin ) {
		if ( ! is_string( $plugin ) || '' === $plugin ) {
			return;
		}

		$folder = dirname( $plugin );
		if ( '.' === $folder || '' === $folder ) {
			return;
		}

		$folders[ $folder ] = true;
	}

	/**
	 * Dismiss one other-tool notice for the current user, then return.
	 */
	public function dismiss_other_tool() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'vouchbase-reviews' ) );
		}

		$folder = isset( $_GET['folder'] ) ? sanitize_key( wp_unslash( $_GET['folder'] ) ) : '';
		check_admin_referer( 'vouchbase_dismiss_tool_' . $folder );

		$tools = $this->other_review_tools();
		if ( isset( $tools[ $folder ] ) ) {
			$dismissed = get_user_meta( get_current_user_id(), 'vouchbase_dismissed_tools', true );
			if ( ! is_array( $dismissed ) ) {
				$dismissed = array();
			}
			if ( ! in_array( $folder, $dismissed, true ) ) {
				$dismissed[] = $folder;
				update_user_meta( get_current_user_id(), 'vouchbase_dismissed_tools', $dismissed );
			}
		}

		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Connection status, from the stored record only. No request on page load.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 */
	private function render_status_box( array $settings ) {
		$record = get_option( self::CONNECTION_OPTION, array() );
		if ( ! is_array( $record ) ) {
			$record = array();
		}

		$failed = isset( $record['last_order_failed_at'] ) ? (int) $record['last_order_failed_at'] : 0;
		$sent   = isset( $record['last_order_at'] ) ? (int) $record['last_order_at'] : 0;
		$at     = isset( $record['at'] ) ? (int) $record['at'] : 0;
		$state  = isset( $record['state'] ) ? (string) $record['state'] : '';
		$host   = isset( $record['store_host'] ) ? (string) $record['store_host'] : '';
		$status = isset( $record['store_status'] ) ? (string) $record['store_status'] : '';

		if ( $failed > $sent && $failed > 0 ) {
			echo '<div class="notice notice-error inline"><p>';
			printf(
				/* translators: %s: date the last order report gave up */
				esc_html__( 'Orders are not reaching Vouchbase. The last one gave up on %s.', 'vouchbase-reviews' ),
				esc_html( $this->format_connection_date( $failed, false ) )
			);
			echo ' ';
			echo esc_html__( 'Check the keys below and save them again.', 'vouchbase-reviews' );
			echo '</p>';
			$this->echo_checked_line( $at );
			echo '</div>';
			return;
		}

		if ( '' === $state ) {
			echo '<div class="notice inline"><p>';
			echo esc_html__( 'Not checked yet. Press Test connection.', 'vouchbase-reviews' );
			echo '</p></div>';
			return;
		}

		if ( 'ok' === $state && 'verified' === $status ) {
			echo '<div class="notice notice-success inline"><p>';
			printf(
				/* translators: %s: store host */
				esc_html__( 'Connected to Vouchbase as %s. Verified.', 'vouchbase-reviews' ),
				esc_html( $host )
			);
			echo '</p><p>';
			$this->echo_last_order_line( $sent, $settings );
			echo '</p>';
			$this->echo_checked_line( $at );
			echo '</div>';
			return;
		}

		if ( 'ok' === $state ) {
			echo '<div class="notice notice-warning inline"><p>';
			printf(
				/* translators: %s: store status on Vouchbase */
				esc_html__( 'Connected, but this store is %s on Vouchbase.', 'vouchbase-reviews' ),
				esc_html( $status )
			);
			echo ' ';
			echo esc_html__( 'Vouchbase checks that this site is the store address you gave when you signed up.', 'vouchbase-reviews' );
			echo '</p>';
			$this->echo_checked_line( $at );
			echo '</div>';
			return;
		}

		echo '<div class="notice notice-error inline"><p>';
		$this->echo_test_result_sentences(
			array(
				'success' => false,
				'error'   => $state,
			)
		);
		echo ' ';
		echo esc_html__( 'Check the keys below and save them again.', 'vouchbase-reviews' );
		echo '</p>';
		$this->echo_checked_line( $at );
		echo '</div>';
	}

	/**
	 * Second line of the verified box, then the dashboard link.
	 *
	 * @param int                  $sent     Unix time of the last accepted order, or 0.
	 * @param array<string, mixed> $settings Plugin settings.
	 */
	private function echo_last_order_line( $sent, array $settings ) {
		if ( $sent > 0 ) {
			printf(
				/* translators: %s: date and time the last order was accepted */
				esc_html__( 'Last order sent %s.', 'vouchbase-reviews' ),
				esc_html( $this->format_connection_date( $sent, true ) )
			);
		} else {
			$trigger = isset( $settings['trigger_status'] ) ? (string) $settings['trigger_status'] : 'completed';
			$label   = ( 'processing' === $trigger )
				? __( 'Processing', 'vouchbase-reviews' )
				: __( 'Completed', 'vouchbase-reviews' );
			printf(
				/* translators: %s: order status that sends an invitation */
				esc_html__( 'No order sent yet. Orders are sent when they reach "%s".', 'vouchbase-reviews' ),
				esc_html( $label )
			);
		}

		$base = Vouchbase_Http_Config::api_base_url();
		echo ' <a href="' . esc_url( $base . '/dashboard' ) . '" target="_blank" rel="noopener noreferrer">';
		echo esc_html__( 'Vouchbase dashboard', 'vouchbase-reviews' );
		echo '</a>.';
	}

	/**
	 * "Checked {date}" when the record has a test time.
	 *
	 * @param int $at Unix time, or 0.
	 */
	private function echo_checked_line( $at ) {
		if ( $at < 1 ) {
			return;
		}

		echo '<p>';
		printf(
			/* translators: %s: date of the last connection test */
			esc_html__( 'Checked %s.', 'vouchbase-reviews' ),
			esc_html( $this->format_connection_date( $at, false ) )
		);
		echo '</p>';
	}

	/**
	 * Site date, optionally with the site time.
	 *
	 * @param int  $timestamp Unix time.
	 * @param bool $with_time Include the time.
	 * @return string
	 */
	private function format_connection_date( $timestamp, $with_time ) {
		$format = (string) get_option( 'date_format' );
		if ( $with_time ) {
			$format .= ' ' . (string) get_option( 'time_format' );
		}

		return wp_date( $format, (int) $timestamp );
	}

	/**
	 * Account link above the connection form. The host is api_base_url()
	 * (DEFAULT_API_BASE_URL), the same origin as the badge link.
	 */
	private function render_account_box() {
		$settings = $this->get_settings();
		$api_key  = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		$base     = Vouchbase_Http_Config::api_base_url();

		if ( '' === $api_key ) {
			echo '<div class="notice notice-info inline"><p>';
			echo esc_html__( 'New to Vouchbase? Create a free account at vouchbase.com, then paste your API key and webhook secret below.', 'vouchbase-reviews' );
			echo '</p><p><a class="button button-primary" href="';
			echo esc_url( $base . '/login?mode=sign-up' );
			echo '" target="_blank" rel="noopener noreferrer">';
			echo esc_html__( 'Create a free account', 'vouchbase-reviews' );
			echo '</a></p></div>';
			return;
		}

		echo '<p>';
		echo esc_html__( 'Manage your account on your', 'vouchbase-reviews' );
		echo ' <a href="' . esc_url( $base . '/dashboard' ) . '" target="_blank" rel="noopener noreferrer">';
		echo esc_html__( 'Vouchbase dashboard', 'vouchbase-reviews' );
		echo '</a>.</p>';
	}

	/**
	 * Read-only state of the My Account review button. Nothing here changes it.
	 */
	private function render_review_button_status() {
		if ( ! class_exists( 'Vouchbase_Review_Buttons' ) || ! class_exists( 'Vouchbase_My_Account_Button' ) ) {
			return;
		}

		$status = Vouchbase_Review_Buttons::status();
		$on     = Vouchbase_My_Account_Button::is_enabled();

		echo '<h3>' . esc_html__( 'My Account review button', 'vouchbase-reviews' ) . '</h3>';
		echo '<p>' . esc_html__( 'Shows a "Leave a review" button next to an order in your customers\' My Account area once its review invitation has been sent. It is switched on or off on your Vouchbase dashboard; nothing on this page changes it.', 'vouchbase-reviews' ) . '</p>';
		echo '<table class="widefat striped" style="max-width:720px">';

		echo '<tr><th scope="row">' . esc_html__( 'Button', 'vouchbase-reviews' ) . '</th><td>';
		echo $on ? esc_html__( 'On', 'vouchbase-reviews' ) : esc_html__( 'Off', 'vouchbase-reviews' );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Order record', 'vouchbase-reviews' ) . '</th><td>';
		echo ! empty( $status['installed'] )
			? esc_html__( 'In place', 'vouchbase-reviews' )
			: esc_html__( 'Could not be created. The plugin tries again every hour.', 'vouchbase-reviews' );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Orders showing the button', 'vouchbase-reviews' ) . '</th><td>';
		echo null === $status['ready'] ? esc_html__( '-', 'vouchbase-reviews' ) : esc_html( (string) $status['ready'] );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Orders waiting for their invitation', 'vouchbase-reviews' ) . '</th><td>';
		echo null === $status['waiting'] ? esc_html__( '-', 'vouchbase-reviews' ) : esc_html( (string) $status['waiting'] );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Last check with Vouchbase', 'vouchbase-reviews' ) . '</th><td>';
		$last = isset( $status['last'] ) ? $status['last'] : null;
		if ( ! is_array( $last ) ) {
			echo esc_html__( 'Not yet', 'vouchbase-reviews' );
		} else {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['at'] );
			echo esc_html( $when ) . '. ';
			if ( 'answered' === $last['outcome'] ) {
				echo esc_html__( 'Vouchbase answered.', 'vouchbase-reviews' );
			} elseif ( 'nothing_due' === $last['outcome'] ) {
				echo esc_html__( 'No order was due.', 'vouchbase-reviews' );
			} elseif ( 'switched_off' === $last['outcome'] ) {
				echo esc_html__( 'Vouchbase reported the button switched off.', 'vouchbase-reviews' );
			} else {
				echo esc_html__( 'Vouchbase could not be reached or gave no usable answer. The plugin asks again within the hour.', 'vouchbase-reviews' );
			}
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Requests in that check', 'vouchbase-reviews' ) . '</th><td>';
		echo is_array( $last ) ? esc_html( (string) $last['calls'] ) : esc_html__( '-', 'vouchbase-reviews' );
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Next check', 'vouchbase-reviews' ) . '</th><td>';
		$next = isset( $status['next_run'] ) ? $status['next_run'] : false;
		$now  = time();
		if ( ! is_int( $next ) ) {
			echo esc_html__( 'Not scheduled', 'vouchbase-reviews' );
		} elseif ( $next < $now - 900 ) {
			printf(
				/* translators: %s: date and time */
				esc_html__( 'Overdue since %s. WordPress runs scheduled tasks when your site is visited.', 'vouchbase-reviews' ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) )
			);
		} else {
			echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) );
		}
		if ( ! $on ) {
			echo ' ' . esc_html__( 'Nothing is asked while the button is off.', 'vouchbase-reviews' );
		}
		echo '</td></tr>';

		echo '</table>';
	}

	/**
	 * Read-only state of the delivered-review email clear. Nothing here changes it.
	 * admin_init has already run the page-cache purge for a shop manager, so the
	 * cache line is drawn after that purge.
	 */
	private function render_delivered_reviews_status() {
		if ( ! class_exists( 'Vouchbase_Store_Copy' ) ) {
			return;
		}

		$cleared = ( '1' === get_option( Vouchbase_Store_Copy::OPTION_CLEARED ) );
		$pending = get_option( Vouchbase_Store_Copy::OPTION_PURGE, false );

		echo '<h3>' . esc_html__( 'Delivered reviews', 'vouchbase-reviews' ) . '</h3>';
		echo '<table class="widefat striped" style="max-width:720px">';

		echo '<tr><th scope="row">' . esc_html__( 'Author emails', 'vouchbase-reviews' ) . '</th><td>';
		echo $cleared
			? esc_html__( 'No customer email address is stored on the reviews this plugin delivered.', 'vouchbase-reviews' )
			: esc_html__( 'Still removing stored email addresses from delivered reviews; the plugin tries again within the hour.', 'vouchbase-reviews' );
		echo '</td></tr>';

		if ( $cleared ) {
			echo '<tr><th scope="row">' . esc_html__( 'Page caches', 'vouchbase-reviews' ) . '</th><td>';
			if ( is_array( $pending ) && array() !== $pending ) {
				printf(
					/* translators: %d: number of products whose page cache is still waiting */
					esc_html__( 'Page caches for %d products are waiting to be cleared.', 'vouchbase-reviews' ),
					count( $pending )
				);
			} else {
				echo esc_html__( 'No page cache is waiting to be cleared.', 'vouchbase-reviews' );
			}
			echo '</td></tr>';
		}

		echo '</table>';
	}

	/**
	 * Render admin notice for test connection result.
	 *
	 * @param array<string, mixed> $result Test result payload.
	 */
	private function render_test_result_notice( $result ) {
		$success = ! empty( $result['success'] );
		$class   = $success ? 'notice-success' : 'notice-error';

		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>';
		$this->echo_test_result_sentences( $result );
		echo '</p>';

		if ( ! empty( $result['clock_skew_warning'] ) ) {
			echo '<p><strong>';
			echo esc_html__(
				'Warning: server clock differs from Vouchbase by more than 120 seconds. Check your site time settings.',
				'vouchbase-reviews'
			);
			echo '</strong></p>';
		}

		echo '</div>';
	}

	/**
	 * The sentences the test notice already uses. The status box reuses them.
	 *
	 * @param array<string, mixed> $result Test result payload.
	 */
	private function echo_test_result_sentences( $result ) {
		$success = ! empty( $result['success'] );

		if ( $success ) {
			if ( ! empty( $result['verified_now'] ) ) {
				printf(
					/* translators: 1: canonical host */
					esc_html__( 'Connection successful. Store %1$s is now verified.', 'vouchbase-reviews' ),
					esc_html( isset( $result['canonical_host'] ) ? (string) $result['canonical_host'] : '' )
				);
			} else {
				printf(
					/* translators: 1: canonical host, 2: store status */
					esc_html__( 'Connection successful. Store %1$s (status: %2$s).', 'vouchbase-reviews' ),
					esc_html( isset( $result['canonical_host'] ) ? (string) $result['canonical_host'] : '' ),
					esc_html( isset( $result['status'] ) ? (string) $result['status'] : '' )
				);
			}
		} elseif ( isset( $result['error'] ) ) {
			switch ( $result['error'] ) {
				case 'unknown_key':
					echo esc_html__( 'Connection failed: Vouchbase does not recognise this API key. Copy it again from your Vouchbase dashboard, or create a new one there.', 'vouchbase-reviews' );
					break;
				case 'bad_signature':
					echo esc_html__( 'Connection failed: the webhook secret does not match, or your server\'s clock is wrong. Copy the secret again from your Vouchbase dashboard; if it still fails, ask your host to check the server\'s time.', 'vouchbase-reviews' );
					break;
				case 'timeout':
					echo esc_html__( 'Connection failed: Vouchbase did not answer in time. Try again in a minute; if it keeps failing, see the firewall question in the plugin\'s FAQ.', 'vouchbase-reviews' );
					break;
				case 'missing_credentials':
					echo esc_html__( 'Save a valid API key and webhook secret before testing.', 'vouchbase-reviews' );
					break;
				case 'verification_cooldown':
					$retry_seconds = isset( $result['retry_after_seconds'] ) ? (int) $result['retry_after_seconds'] : 0;
					if ( $retry_seconds > 0 ) {
						printf(
							/* translators: %d: seconds until retry is allowed */
							esc_html__( 'Domain verification was attempted recently. Try again in %d seconds.', 'vouchbase-reviews' ),
							absint( $retry_seconds )
						);
					} else {
						echo esc_html__( 'Domain verification was attempted recently. Please wait before trying again.', 'vouchbase-reviews' );
					}
					break;
				case 'verification_failed':
					$reason = isset( $result['failure_reason'] ) ? (string) $result['failure_reason'] : '';
					if ( '' !== $reason ) {
						printf(
							/* translators: 1: failure reason code */
							esc_html__( 'Credentials accepted, but domain verification failed (%1$s).', 'vouchbase-reviews' ),
							esc_html( $reason )
						);
					} else {
						echo esc_html__( 'Credentials accepted, but domain verification failed.', 'vouchbase-reviews' );
					}
					echo ' ';
					echo esc_html__( 'Vouchbase checks that this site is the store address you gave when you signed up.', 'vouchbase-reviews' );
					break;
				default:
					echo esc_html__( 'Connection failed.', 'vouchbase-reviews' );
					break;
			}
		} else {
			echo esc_html__( 'Connection failed.', 'vouchbase-reviews' );
		}
	}
}
