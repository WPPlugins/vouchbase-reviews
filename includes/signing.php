<?php
/**
 * Request signing for Vouchbase plugin API calls.
 *
 * Mirrors the S10 scheme byte-for-byte: HMAC-SHA256 over "{timestamp}.{rawBody}"
 * with headers X-Vouchbase-Key, X-Vouchbase-Timestamp, X-Vouchbase-Signature.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sign an outbound request to Vouchbase.
 *
 * @param string      $raw_body       Raw request body (exact bytes sent).
 * @param string      $api_key        Store API key (vb_...).
 * @param string      $webhook_secret Store webhook secret (whsec_...).
 * @param string|null $timestamp      Unix timestamp string; defaults to time().
 * @return array<string, string> Auth headers keyed by header name.
 */
function vouchbase_sign_request( $raw_body, $api_key, $webhook_secret, $timestamp = null ) {
	if ( null === $timestamp ) {
		$timestamp = (string) time();
	}

	$signature = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $webhook_secret );

	return array(
		'X-Vouchbase-Key'       => $api_key,
		'X-Vouchbase-Timestamp' => $timestamp,
		'X-Vouchbase-Signature' => $signature,
	);
}
