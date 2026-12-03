<?php
/**
 * wp-admin filter for Vouchbase-injected product reviews.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filters the WooCommerce product reviews list to Vouchbase-injected comments.
 */
class Vouchbase_Admin_Reviews_Filter {

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'woocommerce_product_reviews_list_table_prepare_items_args', array( $this, 'filter_prepare_items_args' ) );
		add_action( 'admin_notices', array( $this, 'render_filter_notice' ) );
	}

	/**
	 * Restrict the product reviews list to comments with vouchbase_review_id meta.
	 *
	 * @param array<string, mixed> $args List-table prepare_items args.
	 * @return array<string, mixed>
	 */
	public function filter_prepare_items_args( $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET filter; matches WC list-table request vars (review_rating, product_id).
		if ( ! isset( $_GET['vouchbase_only'] ) || '1' !== $_GET['vouchbase_only'] ) {
			return $args;
		}

		$meta_query = array(
			'key'     => 'vouchbase_review_id',
			'compare' => 'EXISTS',
		);

		if ( isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
			$args['meta_query'][] = $meta_query;
		} else {
			$args['meta_query'] = array( $meta_query );
		}

		return $args;
	}

	/**
	 * Show an info notice when the Vouchbase-only filter is active.
	 */
	public function render_filter_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only GET filter; matches WC list-table request vars (review_rating, product_id).
		if (
			! isset( $_GET['post_type'], $_GET['page'], $_GET['vouchbase_only'] )
			|| 'product' !== $_GET['post_type']
			|| 'product-reviews' !== $_GET['page']
			|| '1' !== $_GET['vouchbase_only']
		) {
			return;
		}

		$show_all_url = remove_query_arg( 'vouchbase_only' );

		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'Showing Vouchbase-injected reviews only.', 'vouchbase-reviews' );
		echo ' <a href="' . esc_url( $show_all_url ) . '">';
		echo esc_html__( 'Show all reviews', 'vouchbase-reviews' );
		echo '</a></p></div>';
	}
}
