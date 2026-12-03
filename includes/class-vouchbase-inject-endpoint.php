<?php
/**
 * Product review injection REST endpoint (S34 inbound).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/vouchbase/v1/inject-review.
 */
class Vouchbase_Inject_Endpoint {

	/**
	 * Register REST route.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the inject route.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/inject-review',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Inject a Vouchbase product review as a native WooCommerce product review.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return $this->failure_response(
				'bad_request',
				__( 'Request body is not a JSON object.', 'vouchbase-reviews' ),
				400
			);
		}

		$product_review_id = isset( $params['product_review_id'] ) ? trim( (string) $params['product_review_id'] ) : '';
		if ( '' === $product_review_id || ! preg_match( '/^[0-9a-f-]{36}$/i', $product_review_id ) ) {
			return $this->failure_response(
				'invalid_product_review_id',
				__( 'product_review_id must be a 36-character UUID.', 'vouchbase-reviews' ),
				400
			);
		}

		$existing = $this->find_existing_review_comment( $product_review_id );
		if ( $existing ) {
			return $this->response_for_existing_comment( $existing );
		}

		$external_product_id = isset( $params['external_product_id'] ) ? trim( (string) $params['external_product_id'] ) : '';
		if ( '' === $external_product_id || ! ctype_digit( $external_product_id ) ) {
			return $this->failure_response(
				'invalid_external_product_id',
				__( 'external_product_id must be a numeric WooCommerce product ID.', 'vouchbase-reviews' ),
				400
			);
		}

		$product_id = absint( $external_product_id );
		$product    = wc_get_product( $product_id );
		if ( ! $product || ! $product->exists() || $product->is_type( 'variation' ) ) {
			return $this->failure_response(
				'product_not_found',
				sprintf(
					/* translators: %d: product ID */
					__( 'No reviewable product found for ID %d (missing or a variation).', 'vouchbase-reviews' ),
					$product_id
				),
				404
			);
		}

		// Report-only (S39 F7): injection via wp_insert_comment bypasses comments_open(),
		// so a closed thread still accepts the review — the shopper just never sees it.
		// The server decides what to do with the signal; behaviour is unchanged here.
		$comments_open = comments_open( $product_id );

		$rating = isset( $params['rating'] ) ? absint( $params['rating'] ) : 0;
		if ( $rating < 1 || $rating > 5 ) {
			return $this->failure_response(
				'invalid_rating',
				sprintf(
					/* translators: %d: submitted rating */
					__( 'rating must be an integer from 1 to 5, got %d.', 'vouchbase-reviews' ),
					$rating
				),
				400
			);
		}

		$reviewer_display_name = isset( $params['reviewer_display_name'] ) ? sanitize_text_field( (string) $params['reviewer_display_name'] ) : '';
		if ( '' === $reviewer_display_name ) {
			return $this->failure_response(
				'invalid_reviewer_display_name',
				__( 'reviewer_display_name is required and was empty after sanitisation.', 'vouchbase-reviews' ),
				400
			);
		}

		$body = isset( $params['body'] ) ? (string) $params['body'] : '';
		$body = vouchbase_escape_review_body_for_insert( $body );

		$review_created_at = isset( $params['review_created_at'] ) ? trim( (string) $params['review_created_at'] ) : '';
		$created_timestamp = $review_created_at ? strtotime( $review_created_at ) : false;
		if ( false === $created_timestamp ) {
			return $this->failure_response(
				'invalid_review_created_at',
				__( 'review_created_at is missing or not a parseable datetime.', 'vouchbase-reviews' ),
				400
			);
		}

		$verify_url = isset( $params['verify_url'] ) ? esc_url_raw( (string) $params['verify_url'] ) : '';
		if ( '' === $verify_url ) {
			return $this->failure_response(
				'invalid_verify_url',
				__( 'verify_url is missing or not a valid URL.', 'vouchbase-reviews' ),
				400
			);
		}

		$approved = $this->resolve_comment_approved();

		$comment_date_gmt = gmdate( 'Y-m-d H:i:s', $created_timestamp );

		$comment_id = wp_insert_comment(
			wp_slash(
				array(
					'comment_post_ID'      => $product_id,
					'comment_author'       => $reviewer_display_name,
					'comment_author_email' => '',
					'comment_author_url'   => '',
					'comment_content'      => $body,
					'comment_type'         => 'review',
					'comment_parent'       => 0,
					'comment_approved'     => $approved,
					'comment_date'         => get_date_from_gmt( $comment_date_gmt ),
					'comment_date_gmt'     => $comment_date_gmt,
				)
			)
		);

		if ( ! $comment_id || is_wp_error( $comment_id ) ) {
			$detail = __( 'wp_insert_comment did not return a comment ID.', 'vouchbase-reviews' );
			if ( is_wp_error( $comment_id ) ) {
				$detail = $comment_id->get_error_message();
			}

			return $this->failure_response( 'comment_insert_failed', $detail, 500 );
		}

		add_comment_meta( $comment_id, 'rating', $rating, true );
		// The review comes from a verified order at Vouchbase. The mark is set
		// directly because wp_insert_comment does not run WooCommerce's purchase
		// check. Since 0.9.13 no author email is stored (D-S588-2).
		add_comment_meta( $comment_id, 'verified', 1, true );
		add_comment_meta( $comment_id, 'vouchbase_review_id', $product_review_id, true );
		add_comment_meta( $comment_id, 'vouchbase_verify_url', $verify_url, true );

		if ( class_exists( 'WC_Comments' ) ) {
			WC_Comments::clear_transients( $product_id );
		}

		vouchbase_invalidate_product_cache( $product_id );

		// 0.9.10 (S529, D-S528-5)
		if ( '0' !== $approved ) {
			vouchbase_schedule_injected_review_published( $product_id );
		}

		$status = ( '0' === $approved ) ? 'held_for_moderation' : 'injected';

		return $this->outcome_response( $status, (string) $comment_id, $comments_open );
	}

	/**
	 * Build the injected/held response, always reporting comments_open.
	 *
	 * @param string $status        'injected' or 'held_for_moderation'.
	 * @param string $comment_id    WooCommerce comment ID.
	 * @param bool   $comments_open Whether the product's review thread is open.
	 * @return WP_REST_Response
	 */
	private function outcome_response( $status, $comment_id, $comments_open ) {
		$body = array(
			'status'        => $status,
			'wc_comment_id' => $comment_id,
			'comments_open' => (bool) $comments_open,
		);

		if ( ! $comments_open ) {
			$body['visibility_reason'] = 'comments_closed';
		}

		return new WP_REST_Response( $body, 200 );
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

	/**
	 * Find an existing comment stamped with vouchbase_review_id (any approval status).
	 *
	 * @param string $product_review_id Vouchbase product review UUID.
	 * @return WP_Comment|null
	 */
	private function find_existing_review_comment( $product_review_id ) {
		$comments = get_comments(
			array(
				'meta_key'   => 'vouchbase_review_id',
				'meta_value' => $product_review_id,
				'status'     => 'all',
				'number'     => 1,
				'type'       => 'review',
			)
		);

		if ( empty( $comments ) || ! isset( $comments[0] ) ) {
			return null;
		}

		return $comments[0];
	}

	/**
	 * Map an existing comment to the injection response contract.
	 *
	 * @param WP_Comment $comment Existing comment.
	 * @return WP_REST_Response
	 */
	private function response_for_existing_comment( WP_Comment $comment ) {
		$comments_open = comments_open( (int) $comment->comment_post_ID );

		if ( '0' === $comment->comment_approved || 'hold' === $comment->comment_approved ) {
			return $this->outcome_response( 'held_for_moderation', (string) $comment->comment_ID, $comments_open );
		}

		return $this->outcome_response( 'injected', (string) $comment->comment_ID, $comments_open );
	}

	/**
	 * Resolve comment_approved from WordPress core comment_moderation (Settings → Discussion).
	 * S27.5 Snikt sweep audited this option — not woocommerce_review_moderation (absent on WC 10.9.x).
	 *
	 * @return string '1' when auto-approved, '0' when held for moderation.
	 */
	private function resolve_comment_approved() {
		$moderation = get_option( 'comment_moderation' );
		return ( '1' === $moderation || 1 === $moderation ) ? '0' : '1';
	}
}

/**
 * Escape review body on insert (brief §15.7): five-entity escaping, attribute-safe.
 *
 * @param string $text Raw review body.
 * @return string
 */
function vouchbase_escape_review_body_for_insert( $text ) {
	if ( '' === $text ) {
		return '';
	}

	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}
