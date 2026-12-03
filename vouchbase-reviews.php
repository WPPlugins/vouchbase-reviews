<?php
/**
 * Plugin Name:       Vouchbase Reviews for WooCommerce
 * Description:       Connect your WooCommerce store to Vouchbase for verified post-purchase reviews.
 * Version:           0.9.16
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins: woocommerce
 * Author:            Vouchbase
 * Author URI:        https://vouchbase.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vouchbase-reviews
 * WC requires at least: 7.0
 * WC tested up to: 11.0
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VOUCHBASE_REVIEWS_VERSION', '0.9.16' );
define( 'VOUCHBASE_REVIEWS_FILE', __FILE__ );
define( 'VOUCHBASE_REVIEWS_PATH', plugin_dir_path( __FILE__ ) );
define( 'VOUCHBASE_REVIEWS_URL', plugin_dir_url( __FILE__ ) );

require_once VOUCHBASE_REVIEWS_PATH . 'includes/signing.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/text.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/cache.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-webhook-auth.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-settings.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-test-connection.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-verify-endpoint.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-inject-endpoint.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-delete-endpoint.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-reviews-state-endpoint.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-branding-endpoint.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-http-config.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-order-payload.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-review-buttons.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-store-copy.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-order-reporter.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-review-status-reporter.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-badge.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-admin-reviews-filter.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-order-notice.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-order-status-box.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-site-badge.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-site-badge-widget.php';
require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-my-account-button.php';

/**
 * Declare HPOS compatibility.
 */
function vouchbase_reviews_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			VOUCHBASE_REVIEWS_FILE,
			true
		);
	}
}
add_action( 'before_woocommerce_init', 'vouchbase_reviews_declare_hpos_compatibility' );

/**
 * Deactivate when WooCommerce is not active.
 */
function vouchbase_reviews_activate() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		deactivate_plugins( plugin_basename( VOUCHBASE_REVIEWS_FILE ) );
		wp_die(
			esc_html__(
				'Vouchbase Reviews for WooCommerce requires WooCommerce to be installed and active.',
				'vouchbase-reviews'
			),
			esc_html__( 'Plugin Activation Error', 'vouchbase-reviews' ),
			array( 'back_link' => true )
		);
	}

	if ( false === get_option( 'vouchbase_settings', false ) ) {
		add_option(
			'vouchbase_settings',
			array(
				'trigger_status' => 'completed',
			),
			'',
			'no'
		);
	}
}
register_activation_hook( VOUCHBASE_REVIEWS_FILE, 'vouchbase_reviews_activate' );

/**
 * Deactivation unschedules the hourly review-button sync. The table and
 * its options stay (0.9.11, S542).
 */
function vouchbase_reviews_deactivate() {
	wp_unschedule_hook( 'vouchbase_review_buttons_sync' );
}
register_deactivation_hook( VOUCHBASE_REVIEWS_FILE, 'vouchbase_reviews_deactivate' );

/**
 * Guard against WooCommerce being deactivated while this plugin remains active.
 */
function vouchbase_reviews_check_woocommerce_dependency() {
	if ( class_exists( 'WooCommerce' ) ) {
		return;
	}

	if ( ! function_exists( 'deactivate_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( plugin_basename( VOUCHBASE_REVIEWS_FILE ) ) ) {
		deactivate_plugins( plugin_basename( VOUCHBASE_REVIEWS_FILE ) );
	}

	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__(
				'Vouchbase Reviews for WooCommerce has been deactivated because WooCommerce is not active.',
				'vouchbase-reviews'
			);
			echo '</p></div>';
		}
	);
}
add_action( 'admin_init', 'vouchbase_reviews_check_woocommerce_dependency' );

/**
 * Bootstrap admin features.
 */
function vouchbase_reviews_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	Vouchbase_Review_Buttons::maybe_install();
	Vouchbase_Store_Copy::maybe_clear_author_emails();
	Vouchbase_Store_Copy::register();
	add_action( 'init', array( 'Vouchbase_Review_Buttons', 'ensure_scheduled' ) );
	add_action( Vouchbase_Review_Buttons::CRON_HOOK, array( 'Vouchbase_Review_Buttons', 'run_sync' ) );

	$settings = new Vouchbase_Settings();
	$settings->register();

	$test_connection = new Vouchbase_Test_Connection( $settings );
	$test_connection->register();

	$verify_endpoint = new Vouchbase_Verify_Endpoint();
	$verify_endpoint->register();

	$inject_endpoint = new Vouchbase_Inject_Endpoint();
	$inject_endpoint->register();

	$delete_endpoint = new Vouchbase_Delete_Endpoint();
	$delete_endpoint->register();

	// 0.9.10 (S529, D-S528-2)
	$reviews_state_endpoint = new Vouchbase_Reviews_State_Endpoint();
	$reviews_state_endpoint->register();

	$branding_endpoint = new Vouchbase_Branding_Endpoint();
	$branding_endpoint->register();

	$order_reporter = new Vouchbase_Order_Reporter( $settings );
	$order_reporter->register();

	$review_status_reporter = new Vouchbase_Review_Status_Reporter( $settings );
	$review_status_reporter->register();

	$badge = new Vouchbase_Badge();
	$badge->register();

	$admin_reviews_filter = new Vouchbase_Admin_Reviews_Filter();
	$admin_reviews_filter->register();

	$order_notice = new Vouchbase_Order_Notice();
	$order_notice->register();

	$order_status_box = new Vouchbase_Order_Status_Box( $settings );
	$order_status_box->register();

	// 0.9.8 (S237, D-S234-1..6): aggregate site badge - block, shortcode,
	// widget and the dashboard placement switches, all from one builder.
	$site_badge = new Vouchbase_Site_Badge();
	$site_badge->register();

	// 0.9.9 (S268, D-S263-1..9): My Account "Leave a review" button - snapshot
	// from the server, local render, one signed resolve per click.
	$my_account_button = new Vouchbase_My_Account_Button( $settings );
	$my_account_button->register();

	// 0.9.10 (S529, D-S528-5): deferred purge after a review injected already approved.
	add_action( vouchbase_review_published_event_hook(), 'vouchbase_handle_injected_review_published', 10, 1 );
	add_action( 'vouchbase_injected_review_published', 'vouchbase_purge_cloudflare_for_product', 10, 1 );
}
add_action( 'plugins_loaded', 'vouchbase_reviews_bootstrap' );

/**
 * 0.9.8: classic widget for the site badge (Flatsome and other
 * classic-widget themes never see the block widget screen).
 */
function vouchbase_reviews_register_widgets() {
	if ( class_exists( 'WooCommerce' ) && class_exists( 'Vouchbase_Site_Badge_Widget' ) ) {
		register_widget( 'Vouchbase_Site_Badge_Widget' );
	}
}
add_action( 'widgets_init', 'vouchbase_reviews_register_widgets' );

/**
 * 0.9.16 (S641, D-BA-2): Elementor widget. The file loads only when Elementor
 * asks for widgets, so a site without Elementor never includes it.
 *
 * @param \Elementor\Widgets_Manager $widgets_manager Widget registrar.
 */
function vouchbase_reviews_register_elementor_widgets( $widgets_manager ) {
	if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
		return;
	}

	require_once VOUCHBASE_REVIEWS_PATH . 'includes/class-vouchbase-site-badge-elementor.php';

	$widgets_manager->register( new Vouchbase_Site_Badge_Elementor_Widget() );
}
add_action( 'elementor/widgets/register', 'vouchbase_reviews_register_elementor_widgets' );
