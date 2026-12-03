<?php
/**
 * Domain verification REST endpoint (reverse handshake responder).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/vouchbase/v1/verify.
 */
class Vouchbase_Verify_Endpoint {

	/**
	 * Register REST route.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the verify route.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/verify',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Answer a verification challenge with HMAC-SHA256(secret, challenge).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle( WP_REST_Request $request ) {
		$config = get_option( 'vouchbase_settings', array() );
		if ( ! is_array( $config ) ) {
			$config = array();
		}

		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';
		if ( '' === $webhook_secret ) {
			return new WP_Error(
				'vouchbase_forbidden',
				__( 'Webhook secret is not configured.', 'vouchbase-reviews' ),
				array( 'status' => 403 )
			);
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return new WP_Error(
				'vouchbase_bad_request',
				__( 'Invalid JSON body.', 'vouchbase-reviews' ),
				array( 'status' => 400 )
			);
		}

		$challenge = isset( $params['challenge'] ) ? trim( (string) $params['challenge'] ) : '';
		if ( '' === $challenge || ! preg_match( '/^[a-f0-9]{32}$/i', $challenge ) ) {
			return new WP_Error(
				'vouchbase_bad_request',
				__( 'Invalid challenge.', 'vouchbase-reviews' ),
				array( 'status' => 400 )
			);
		}

		$answer    = hash_hmac( 'sha256', $challenge, $webhook_secret );
		$catalogue = Vouchbase_Http_Config::catalogue_shape();

		// 0.9.5 (S148, D-OB-8 belt): the challenge body may carry the
		// order-received notice snapshot; store it when present. The HMAC
		// already covers the whole body, so nothing here touches auth.
		if ( isset( $params['order_notice'] ) && class_exists( 'Vouchbase_Order_Notice' ) ) {
			Vouchbase_Order_Notice::maybe_store_from_handshake( $params['order_notice'] );
		}

		// 0.9.8 (S237, D-S234-2 belt): the site badge snapshot rides the same
		// body; stored when valid, ignored otherwise.
		if ( isset( $params['badge'] ) && class_exists( 'Vouchbase_Site_Badge' ) ) {
			Vouchbase_Site_Badge::maybe_store_from_server( $params['badge'] );
		}

		// 0.9.9 (S268, D-S263-8 belt): the My Account button switch rides the
		// same body; stored when valid, ignored otherwise.
		if ( isset( $params['my_account'] ) && class_exists( 'Vouchbase_My_Account_Button' ) ) {
			Vouchbase_My_Account_Button::maybe_store_from_server( $params['my_account'] );
		}

		return new WP_REST_Response(
			array(
				'answer'       => $answer,
				// 0.9.4 (S127 step 2a): base country rides the handshake so the
				// server's heartbeat keeps stores.base_country current.
				'base_country' => Vouchbase_Http_Config::base_country(),
				// 0.9.5 (S160, D-OH-2): whether that country is merchant-set or the
				// WooCommerce install default; the server stores nothing when false.
				'base_country_configured' => Vouchbase_Http_Config::base_country_configured(),
				// 0.9.5 (S164, D-2b-C-4): catalogue shape rides the handshake so the
				// heartbeat keeps the counts current. Null when unknown; never guessed.
				'products_published'      => $catalogue['products_published'],
				'products_virtual'        => $catalogue['products_virtual'],
				// 0.9.6 (S184, D-C19): order storage mode rides the handshake so
				// the heartbeat keeps it current. Null when unknown; never guessed.
				'orders_storage'          => Vouchbase_Http_Config::orders_storage(),
				// 0.9.10 (S522, D-S521-2): versions and the My Account orders
				// address. Null when unknown; the server omits an invalid value.
				'plugin_version'          => Vouchbase_Http_Config::plugin_version(),
				'wp_version'              => Vouchbase_Http_Config::wp_version(),
				'wc_version'              => Vouchbase_Http_Config::wc_version(),
				'php_version'             => Vouchbase_Http_Config::php_version(),
				'my_account_orders_url'   => Vouchbase_Http_Config::my_account_orders_url(),
			),
			200
		);
	}
}
