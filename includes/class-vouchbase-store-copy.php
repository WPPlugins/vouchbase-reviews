<?php
/**
 * Delivered reviews store no author email (0.9.13, D-S588-2 to D-S588-4,
 * D-S590-1, D-S590-2).
 *
 * A review this plugin delivers gets no avatar. The one-off clear blanks
 * the author email on every review already delivered, in the request that
 * first runs after the update. Page caches for those products are purged
 * on the scheduled event or the next admin page, whichever comes first.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Avatar filter, one-off email clear, and the page-cache purge.
 */
class Vouchbase_Store_Copy {

	const MARK = 'vouchbase_review_id';

	const OPTION_CLEARED = 'vouchbase_author_email_cleared';

	const OPTION_PURGE = 'vouchbase_author_email_purge';

	const RETRY_TRANSIENT = 'vouchbase_author_email_retry';

	const PURGE_HOOK = 'vouchbase_author_email_purge_run';

	const CHUNK = 200;

	/**
	 * Avatar filter, the purge event, and the admin-page purge.
	 */
	public static function register() {
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'filter_avatar_data' ), 10, 2 );
		add_action( self::PURGE_HOOK, array( __CLASS__, 'run_purge' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_run_purge_in_admin' ) );
	}

	/**
	 * No avatar for a comment this plugin delivered.
	 *
	 * get_avatar_data() returns early when url is set, and false is set:
	 * isset() is true for false. get_avatar() then returns false because
	 * the url is empty. An email string, a user, a post, and a comment
	 * without this plugin's mark are returned untouched. The Store API
	 * passes the author email string, so this filter does not see it.
	 *
	 * @param array $args        Avatar arguments.
	 * @param mixed $id_or_email User id, email, post, or comment.
	 * @return array
	 */
	public static function filter_avatar_data( $args, $id_or_email ) {
		if ( ! $id_or_email instanceof WP_Comment ) {
			return $args;
		}

		$mark = get_comment_meta( $id_or_email->comment_ID, self::MARK, true );
		if ( ! is_string( $mark ) || '' === $mark ) {
			return $args;
		}

		$args['url'] = false;
		return $args;
	}

	/**
	 * Blank the author email on every delivered review, once.
	 *
	 * The database change and the comment cache finish in this request.
	 * The page-cache purge does not.
	 */
	public static function maybe_clear_author_emails() {
		if ( '1' === get_option( self::OPTION_CLEARED ) ) {
			return;
		}

		if ( false !== get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- one read of this plugin's delivered reviews that still carry an author email.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- the answer is the state at this moment and is not stored.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb properties; the only value is the prepared meta key.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.comment_ID, c.comment_post_ID FROM {$wpdb->comments} AS c INNER JOIN {$wpdb->commentmeta} AS m ON m.comment_id = c.comment_ID WHERE m.meta_key = %s AND c.comment_author_email <> ''",
				self::MARK
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

		if ( null === $rows ) {
			set_transient( self::RETRY_TRANSIENT, '1', HOUR_IN_SECONDS );
			return;
		}

		if ( array() === $rows ) {
			update_option( self::OPTION_CLEARED, '1', 'yes' );
			return;
		}

		$comment_ids = array();
		$product_ids = array();
		foreach ( $rows as $row ) {
			$comment_ids[] = absint( $row->comment_ID );
			$product_ids[] = absint( $row->comment_post_ID );
		}

		$succeeded = array();
		foreach ( array_chunk( $comment_ids, self::CHUNK ) as $chunk ) {
			$chunk        = array_map( 'absint', $chunk );
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- one update of this plugin's own delivered reviews, by comment id.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- the comment cache is cleared for the batches that have been written.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is a $wpdb property; the IN list is one %d per id, built from the count, never from the values.
			// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the %d placeholders are in $placeholders, one per absint id, and the values are passed separately.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->comments} SET comment_author_email = '' WHERE comment_ID IN ( {$placeholders} )",
					$chunk
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

			if ( false === $updated ) {
				if ( array() !== $succeeded ) {
					clean_comment_cache( $succeeded );
				}
				self::queue_purge( $product_ids );
				set_transient( self::RETRY_TRANSIENT, '1', HOUR_IN_SECONDS );
				return;
			}

			$succeeded = array_merge( $succeeded, $chunk );
		}

		clean_comment_cache( $comment_ids );
		self::queue_purge( $product_ids );
		update_option( self::OPTION_CLEARED, '1', 'yes' );
	}

	/**
	 * Merge product ids into the pending purge list and schedule one event.
	 *
	 * @param int[] $product_ids Product ids from this select.
	 */
	private static function queue_purge( array $product_ids ) {
		$stored = get_option( self::OPTION_PURGE, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$merged = array();
		foreach ( array_merge( $stored, $product_ids ) as $product_id ) {
			$product_id            = absint( $product_id );
			$merged[ $product_id ] = $product_id;
		}

		update_option( self::OPTION_PURGE, array_values( $merged ), 'yes' );

		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_single_event( time(), self::PURGE_HOOK );
		}
	}

	/**
	 * On an admin page, purge now, and reschedule the event if it is missing.
	 */
	public static function maybe_run_purge_in_admin() {
		$pending = get_option( self::OPTION_PURGE, array() );
		if ( ! is_array( $pending ) || array() === $pending ) {
			return;
		}

		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_single_event( time(), self::PURGE_HOOK );
		}

		self::run_purge();
	}

	/**
	 * Clear WooCommerce, page-cache and Cloudflare entries for the stored products.
	 *
	 * The option is deleted only after the loop, so a request that dies
	 * halfway leaves the list. Nothing was published, so the published-review
	 * event is not fired.
	 */
	public static function run_purge() {
		$pending = get_option( self::OPTION_PURGE, array() );
		if ( ! is_array( $pending ) || array() === $pending ) {
			delete_option( self::OPTION_PURGE );
			return;
		}

		foreach ( $pending as $product_id ) {
			$product_id = absint( $product_id );
			if ( class_exists( 'WC_Comments' ) ) {
				WC_Comments::clear_transients( $product_id );
			}
			vouchbase_invalidate_product_cache( $product_id );
			vouchbase_purge_cloudflare_for_product( $product_id );
		}

		delete_option( self::OPTION_PURGE );
	}
}
