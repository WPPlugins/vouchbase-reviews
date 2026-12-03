<?php
/**
 * Reviews-state REST endpoint (S529, D-S528-2).
 *
 * Answers whether reviews are open on named products. It writes nothing,
 * schedules nothing, calls nothing outside the site, and returns no
 * personal data.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/vouchbase/v1/reviews-state.
 */
class Vouchbase_Reviews_State_Endpoint {

	/**
	 * Register REST route.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the reviews-state route.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/reviews-state',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Answer the store-wide reviews switch and, for each requested product
	 * Vouchbase has a review on, whether reviews are open.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || $this->is_json_list( $params ) ) {
			return $this->failure_response(
				'bad_request',
				__( 'Request body is not a JSON object.', 'vouchbase-reviews' ),
				400
			);
		}

		$product_ids = $this->requested_product_ids( $params );
		if ( $product_ids instanceof WP_REST_Response ) {
			return $product_ids;
		}

		$products = array();
		if ( array() !== $product_ids ) {
			// Posts only: the answer reads the post row, not terms or meta.
			_prime_post_caches( $product_ids, false, false );
			$known = $this->product_ids_with_vouchbase_review( $product_ids );

			foreach ( $product_ids as $product_id ) {
				$products[] = $this->product_entry( $product_id, $known );
			}
		}

		return new WP_REST_Response(
			array(
				'store_reviews_enabled' => ( 'yes' === get_option( 'woocommerce_enable_reviews', 'yes' ) ),
				'products'              => $products,
				'checked_at'            => gmdate( 'c' ),
			),
			200
		);
	}

	/**
	 * One product entry. Unknown products carry product_id and known only.
	 *
	 * A missing id is left as a cache miss from the single prime, so it does
	 * not become its own post query.
	 *
	 * @param int   $product_id Product post ID.
	 * @param array $known      Set of product ids that carry a Vouchbase review.
	 * @return array
	 */
	private function product_entry( $product_id, $known ) {
		$cached = wp_cache_get( $product_id, 'posts' );
		$post   = null;
		if ( is_object( $cached ) ) {
			$post = get_post( $product_id );
		}

		if ( ! ( $post instanceof WP_Post ) || 'product' !== $post->post_type || empty( $known[ $product_id ] ) ) {
			return array(
				'product_id' => $product_id,
				'known'      => false,
			);
		}

		return array(
			'product_id'          => $product_id,
			'known'               => true,
			'reviews_switch_open' => ( 'open' === $post->comment_status ),
			'reviews_open'        => (bool) comments_open( $product_id ),
		);
	}

	/**
	 * Product ids from the body: absent or empty is an empty list.
	 *
	 * @param array $params Decoded JSON object.
	 * @return int[]|WP_REST_Response
	 */
	private function requested_product_ids( $params ) {
		if ( ! array_key_exists( 'product_ids', $params ) ) {
			return array();
		}

		$raw = $params['product_ids'];
		if ( array() === $raw ) {
			return array();
		}

		if ( ! is_array( $raw ) ) {
			return $this->failure_response(
				'invalid_product_ids',
				__( 'product_ids must be an array of positive integers.', 'vouchbase-reviews' ),
				400
			);
		}

		$unique = array();
		$seen   = array();
		foreach ( $raw as $value ) {
			if ( ! $this->is_positive_product_id( $value ) ) {
				return $this->failure_response(
					'invalid_product_ids',
					__( 'product_ids must be an array of positive integers.', 'vouchbase-reviews' ),
					400
				);
			}

			$id = absint( $value );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = true;
			$unique[]    = $id;
		}

		if ( count( $unique ) > 100 ) {
			return $this->failure_response(
				'too_many_products',
				__( 'product_ids accepts at most 100 products.', 'vouchbase-reviews' ),
				400
			);
		}

		return $unique;
	}

	/**
	 * A positive integer: a PHP integer above zero, or a string of digits only
	 * whose value is above zero.
	 *
	 * @param mixed $value One product_ids element.
	 * @return bool
	 */
	private function is_positive_product_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]+$/', $value ) ) {
			return absint( $value ) > 0;
		}

		return false;
	}

	/**
	 * Which of these product ids have at least one comment carrying
	 * vouchbase_review_id, in any comment status. One query for the batch.
	 *
	 * @param int[] $product_ids Unique positive product ids. Never empty.
	 * @return array Map of product id => true.
	 */
	private function product_ids_with_vouchbase_review( $product_ids ) {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );
		$values       = array( 'vouchbase_review_id' );
		foreach ( $product_ids as $product_id ) {
			$values[] = absint( $product_id );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- one read of which requested products carry a Vouchbase review.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.NoCaching -- the answer is the state at this moment and is not stored.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb properties; the IN list is one %d per id, built from the count, never from the values.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the %d placeholders are in $placeholders, one per absint id, and the values are passed separately.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT comment_post_ID FROM {$wpdb->comments} AS c INNER JOIN {$wpdb->commentmeta} AS m ON m.comment_id = c.comment_ID WHERE m.meta_key = %s AND c.comment_post_ID IN ( {$placeholders} )",
				$values
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

		$known = array();
		foreach ( $found as $found_id ) {
			$known[ (int) $found_id ] = true;
		}

		return $known;
	}

	/**
	 * True when a decoded JSON value is a non-empty list.
	 *
	 * An empty array is not treated as a list: json_decode cannot tell {} from [].
	 *
	 * @param array $params Decoded JSON value.
	 * @return bool
	 */
	private function is_json_list( $params ) {
		if ( array() === $params ) {
			return false;
		}

		$index = 0;
		foreach ( array_keys( $params ) as $key ) {
			if ( $index !== $key ) {
				return false;
			}
			++$index;
		}

		return true;
	}

	/**
	 * Build a failure response with a stable machine code and human detail.
	 *
	 * @param string $error  Stable machine-readable error code.
	 * @param string $detail Human-readable specifics.
	 * @param int    $status HTTP status code.
	 * @return WP_REST_Response
	 */
	private function failure_response( $error, $detail, $status ) {
		return new WP_REST_Response(
			array(
				'error'  => $error,
				'detail' => $detail,
			),
			$status
		);
	}
}
