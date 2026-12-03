<?php
/**
 * Uninstall handler for Vouchbase Reviews for WooCommerce.
 *
 * Injected reviews are the merchant's native WooCommerce data and must never
 * be touched on uninstall — your reviews outlive us.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'vouchbase_settings' );
// 0.9.16 (S638): the stored connection record. Not merchant data.
delete_option( 'vouchbase_connection' );
// 0.9.5 (S148): order-received notice snapshot — store configuration, not merchant data.
delete_option( 'vouchbase_order_notice' );
// 0.9.8 (S237): site badge snapshot - store configuration, not merchant data.
delete_option( 'vouchbase_site_badge' );
// 0.9.10 (S529): pending event after a review published straight away.
wp_unschedule_hook( 'vouchbase_injected_review_published_deferred' );
// 0.9.10 (S529): pending order-report retries (Vouchbase_Order_Reporter::CRON_HOOK).
wp_unschedule_hook( 'vouchbase_report_order_retry' );
// 0.9.10 (S529): pending review-status retries (Vouchbase_Review_Status_Reporter::CRON_HOOK).
wp_unschedule_hook( 'vouchbase_report_review_status_retry' );
// 0.9.11 (S542): My Account button switch.
delete_option( 'vouchbase_my_account' );
// 0.9.11 (S542): review-button table version.
delete_option( 'vouchbase_review_buttons_db' );
// 0.9.11 (S542): review-button seed flag.
delete_option( 'vouchbase_review_buttons_seed' );
// 0.9.12 (S547): the last sync's time, call count and outcome.
delete_option( 'vouchbase_review_buttons_last' );
// 0.9.13 (S590): the one-off author-email clear and its pending page-cache list.
delete_option( 'vouchbase_author_email_cleared' );
delete_option( 'vouchbase_author_email_purge' );
delete_transient( 'vouchbase_author_email_retry' );
wp_unschedule_hook( 'vouchbase_author_email_purge_run' );
// 0.9.11 (S542): hourly review-button sync.
wp_unschedule_hook( 'vouchbase_review_buttons_sync' );
// 0.9.11 (S542): hold that delays another try after the table was not created.
delete_transient( 'vouchbase_review_buttons_retry' );
// 0.9.15 (S631): the welcome notice dismissal, for every user.
delete_metadata( 'user', 0, 'vouchbase_welcome_dismissed', '', true );
// 0.9.16 (S641): other-review-tool notice dismissals, for every user.
delete_metadata( 'user', 0, 'vouchbase_dismissed_tools', '', true );
global $wpdb;
// 0.9.11 (S542): the review-button table.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- uninstall drops this plugin's own table; the name is the prefix plus a fixed literal.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vouchbase_review_buttons" );
