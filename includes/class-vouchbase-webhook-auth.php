<?php
/**
 * Inbound webhook authentication (S10 HMAC scheme).
 *
 * Header asymmetry (deliberate):
 * - Plugin→server (orders, ping): X-Vouchbase-Key carries the raw vb_ key;
 *   the server hashes it for lookup.
 * - Server→plugin (verify dispatch, future S34 inbound): X-Vouchbase-Key
 *   carries the SHA-256 hex of the API key only — the server stores the hash,
 *   not the raw key.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validate an inbound signed request.
 *
 * @param WP_REST_Request $request REST request.
 * @return true|WP_Error
 */
function vouchbase_validate_inbound_request( WP_REST_Request $request ) {
	$config = get_option( 'vouchbase_settings', array() );
	if ( ! is_array( $config ) ) {
		$config = array();
	}

	// Auth failures carry 'error'/'detail' in WP_Error data (rendered under the REST
	// response's data key) so callers get the stable machine code on every outcome.
	// Checks, order, and statuses are unchanged.
	$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';
	if ( '' === $webhook_secret ) {
		return new WP_Error(
			'vouchbase_forbidden',
			__( 'Webhook secret is not configured.', 'vouchbase-reviews' ),
			array(
				'status' => 403,
				'error'  => 'auth_failed',
				'detail' => __( 'Webhook secret is not configured on this store.', 'vouchbase-reviews' ),
			)
		);
	}

	$api_key = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
	$key_header = $request->get_header( 'X-Vouchbase-Key' );
	if ( is_string( $key_header ) && '' !== $key_header ) {
		if ( '' === $api_key ) {
			return new WP_Error(
				'vouchbase_forbidden',
				__( 'API key is not configured.', 'vouchbase-reviews' ),
				array(
					'status' => 403,
					'error'  => 'auth_failed',
					'detail' => __( 'API key is not configured on this store.', 'vouchbase-reviews' ),
				)
			);
		}

		$key_hash = hash( 'sha256', $api_key );
		if ( ! hash_equals( $key_hash, $key_header ) ) {
			return new WP_Error(
				'vouchbase_unauthorized',
				__( 'Invalid API key.', 'vouchbase-reviews' ),
				array(
					'status' => 401,
					'error'  => 'auth_failed',
					'detail' => __( 'X-Vouchbase-Key does not match the stored API key hash.', 'vouchbase-reviews' ),
				)
			);
		}
	}

	$timestamp = $request->get_header( 'X-Vouchbase-Timestamp' );
	$signature = $request->get_header( 'X-Vouchbase-Signature' );
	if ( ! is_string( $timestamp ) || ! is_string( $signature ) || '' === $timestamp || '' === $signature ) {
		return new WP_Error(
			'vouchbase_unauthorized',
			__( 'Missing signature headers.', 'vouchbase-reviews' ),
			array(
				'status' => 401,
				'error'  => 'auth_failed',
				'detail' => __( 'X-Vouchbase-Timestamp and X-Vouchbase-Signature headers are required.', 'vouchbase-reviews' ),
			)
		);
	}

	if ( ! ctype_digit( $timestamp ) ) {
		return new WP_Error(
			'vouchbase_unauthorized',
			__( 'Invalid timestamp.', 'vouchbase-reviews' ),
			array(
				'status' => 401,
				'error'  => 'auth_failed',
				'detail' => __( 'X-Vouchbase-Timestamp must be a unix timestamp in seconds.', 'vouchbase-reviews' ),
			)
		);
	}

	$now = time();
	$ts  = (int) $timestamp;
	if ( abs( $now - $ts ) > 300 ) {
		return new WP_Error(
			'vouchbase_unauthorized',
			__( 'Expired timestamp.', 'vouchbase-reviews' ),
			array(
				'status' => 401,
				'error'  => 'auth_failed',
				'detail' => __( 'Timestamp is outside the 300-second acceptance window.', 'vouchbase-reviews' ),
			)
		);
	}

	$raw_body = $request->get_body();
	if ( ! is_string( $raw_body ) ) {
		$raw_body = '';
	}

	$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $webhook_secret );
	if ( ! hash_equals( $expected, $signature ) ) {
		return new WP_Error(
			'vouchbase_unauthorized',
			__( 'Invalid signature.', 'vouchbase-reviews' ),
			array(
				'status' => 401,
				'error'  => 'auth_failed',
				'detail' => __( 'HMAC signature does not match the request body and timestamp.', 'vouchbase-reviews' ),
			)
		);
	}

	return true;
}
