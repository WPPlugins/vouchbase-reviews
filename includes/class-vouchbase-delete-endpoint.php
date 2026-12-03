<?php
/**
 * Product review deletion REST endpoint (S38 inbound).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/vouchbase/v1/delete-review.
 */
class Vouchbase_Delete_Endpoint {

	/**
	 * Register REST route.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the delete route.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/delete-review',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Delete a Vouchbase-stamped WooCommerce review comment by vouchbase_review_id.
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

		$vouchbase_review_id = isset( $params['vouchbase_review_id'] ) ? trim( (string) $params['vouchbase_review_id'] ) : '';
		if ( '' === $vouchbase_review_id || ! preg_match( '/^[0-9a-f-]{36}$/i', $vouchbase_review_id ) ) {
			return $this->failure_response(
				'invalid_vouchbase_review_id',
				__( 'vouchbase_review_id must be a 36-character UUID.', 'vouchbase-reviews' ),
				400
			);
		}

		$comments = get_comments(
			array(
				'meta_key'   => 'vouchbase_review_id',
				'meta_value' => $vouchbase_review_id,
				'status'     => 'all',
				'type'       => 'review',
			)
		);

		if ( empty( $comments ) ) {
			return new WP_REST_Response(
				array(
					'result' => 'not_found',
				),
				200
			);
		}

		if ( count( $comments ) > 1 ) {
			wc_get_logger()->warning(
				sprintf(
					'Multiple review comments share vouchbase_review_id %s; deleting all.',
					$vouchbase_review_id
				),
				array( 'source' => 'vouchbase' )
			);
		}

		$post_ids = array();

		Vouchbase_Review_Status_Reporter::set_suppress_reports( true );
		try {
			foreach ( $comments as $comment ) {
				if ( ! $comment instanceof WP_Comment ) {
					continue;
				}

				$post_ids[] = (int) $comment->comment_post_ID;

				// Force-delete (true): reviewer withdrawal is a GDPR erasure path; a
				// merchant-restorable trashed copy would defeat it.
				$deleted = wp_delete_comment( $comment->comment_ID, true );
				if ( ! $deleted ) {
					return $this->failure_response(
						'comment_delete_failed',
						sprintf(
							/* translators: %d: comment ID */
							__( 'wp_delete_comment returned false for comment %d.', 'vouchbase-reviews' ),
							(int) $comment->comment_ID
						),
						500
					);
				}
			}
		} finally {
			Vouchbase_Review_Status_Reporter::clear_suppress_reports();
		}

		foreach ( array_unique( $post_ids ) as $post_id ) {
			if ( $post_id > 0 && class_exists( 'WC_Comments' ) ) {
				// wp_delete_comment(..., true) calls wp_update_comment_count only when
				// comment_approved === '1' (wp-includes/comment.php, wp_delete_comment),
				// which fires WC_Comments::clear_transients via the wp_update_comment_count
				// hook (plugins/woocommerce/includes/class-wc-comments.php:45). For
				// held/trash/spam copies that gate is false — explicit clear_transients
				// below is load-bearing; for approved copies the core hook chain is
				// load-bearing and this call is belt-and-braces.
				WC_Comments::clear_transients( $post_id );
			}

			if ( $post_id > 0 ) {
				vouchbase_invalidate_product_cache( $post_id );
			}
		}

		return new WP_REST_Response(
			array(
				'result' => 'deleted',
			),
			200
		);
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
