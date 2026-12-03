<?php
/**
 * Test connection handler.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signs and POSTs to /api/plugin/ping to verify credentials.
 */
class Vouchbase_Test_Connection {

	/**
	 * Settings helper.
	 *
	 * @var Vouchbase_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Vouchbase_Settings $settings Settings instance.
	 */
	public function __construct( Vouchbase_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register admin-post handler.
	 */
	public function register() {
		add_action( 'admin_post_vouchbase_test_connection', array( $this, 'handle' ) );
	}

	/**
	 * Resolve the Vouchbase API base URL.
	 *
	 * @return string
	 */
	public function get_base_url() {
		return Vouchbase_Http_Config::api_base_url();
	}

	/**
	 * Handle test connection form submission.
	 */
	public function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'vouchbase-reviews' ) );
		}

		check_admin_referer( 'vouchbase_test_connection', 'vouchbase_test_connection_nonce' );

		$config = $this->settings->get_settings();
		$result   = $this->run_test( $config );

		set_transient(
			'vouchbase_test_connection_' . get_current_user_id(),
			$result,
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect(
			admin_url( 'admin.php?page=' . Vouchbase_Settings::PAGE_SLUG )
		);
		exit;
	}

	/**
	 * Execute the ping request.
	 *
	 * @param array<string, mixed> $config Plugin settings.
	 * @return array<string, mixed>
	 */
	public function run_test( $config ) {
		$api_key        = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';

		if ( '' === $api_key || '' === $webhook_secret ) {
			return $this->finish(
				array(
					'success' => false,
					'error'   => 'missing_credentials',
				)
			);
		}

		// 0.9.4 (S127 step 2a): the connection test carries the base country so a
		// verified store populates stores.base_country without waiting for the
		// 7-day heartbeat. Signature is computed over this exact body.
		// 0.9.5 (S160, D-OH-2): base_country_configured tells the server whether
		// the reported country is merchant-set or WooCommerce's install default;
		// the server stores nothing when it is false.
		// 0.9.5 (S164, D-2b-C-4): products_published / products_virtual ride the
		// same body so the dashboard can flag a store-type / catalogue mismatch.
		$catalogue = Vouchbase_Http_Config::catalogue_shape();
		$raw_body  = wp_json_encode(
			array(
				'base_country'            => Vouchbase_Http_Config::base_country(),
				'base_country_configured' => Vouchbase_Http_Config::base_country_configured(),
				'products_published'      => $catalogue['products_published'],
				'products_virtual'        => $catalogue['products_virtual'],
				// 0.9.6 (S184, D-C19): order storage mode, for the dashboard's
				// "Open in WooCommerce" link. Null when unknown; never guessed.
				'orders_storage'          => Vouchbase_Http_Config::orders_storage(),
				// 0.9.10 (S522, D-S521-2): versions and the My Account orders
				// address. Null when unknown; the server omits an invalid value.
				'plugin_version'          => Vouchbase_Http_Config::plugin_version(),
				'wp_version'              => Vouchbase_Http_Config::wp_version(),
				'wc_version'              => Vouchbase_Http_Config::wc_version(),
				'php_version'             => Vouchbase_Http_Config::php_version(),
				'my_account_orders_url'   => Vouchbase_Http_Config::my_account_orders_url(),
			)
		);
		$headers  = vouchbase_sign_request( $raw_body, $api_key, $webhook_secret );
		$headers['Content-Type'] = 'application/json';

		$url = $this->get_base_url() . '/api/plugin/ping';

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 15,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_code = $response->get_error_code();
			if ( 'http_request_failed' === $error_code ) {
				return $this->finish(
					array(
						'success' => false,
						'error'   => 'timeout',
					)
				);
			}

			return $this->finish(
				array(
					'success' => false,
					'error'   => 'timeout',
				)
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body_raw    = wp_remote_retrieve_body( $response );
		$body        = json_decode( $body_raw, true );
		if ( ! is_array( $body ) ) {
			$body = array();
		}

		if ( 401 === $status_code ) {
			$error = isset( $body['error'] ) ? (string) $body['error'] : 'bad_signature';
			if ( ! in_array( $error, array( 'unknown_key', 'bad_signature' ), true ) ) {
				$error = 'bad_signature';
			}

			return $this->finish(
				array(
					'success' => false,
					'error'   => $error,
				)
			);
		}

		if ( 200 !== $status_code || empty( $body['ok'] ) ) {
			return $this->finish(
				array(
					'success' => false,
					'error'   => 'bad_signature',
				)
			);
		}

		$store = isset( $body['store'] ) && is_array( $body['store'] ) ? $body['store'] : array();
		$verification = isset( $body['verification'] ) && is_array( $body['verification'] )
			? $body['verification']
			: array();
		$verify_state  = isset( $verification['state'] ) ? (string) $verification['state'] : '';

		if ( 'failed' === $verify_state ) {
			return $this->finish(
				array(
					'success'        => false,
					'error'          => 'verification_failed',
					'failure_reason' => isset( $verification['reason'] ) ? (string) $verification['reason'] : '',
					'canonical_host' => isset( $store['canonical_host'] ) ? (string) $store['canonical_host'] : '',
					'status'         => isset( $store['status'] ) ? (string) $store['status'] : '',
				)
			);
		}

		if ( 'cooldown' === $verify_state ) {
			return $this->finish(
				array(
					'success'             => false,
					'error'               => 'verification_cooldown',
					'retry_after_seconds' => isset( $verification['retry_after_seconds'] )
						? (int) $verification['retry_after_seconds']
						: 0,
					'canonical_host'      => isset( $store['canonical_host'] ) ? (string) $store['canonical_host'] : '',
					'status'              => isset( $store['status'] ) ? (string) $store['status'] : '',
				)
			);
		}

		// 0.9.8 (S237, D-S234-2 transport 1): the ping response carries the site
		// badge snapshot; stored when valid. Older servers omit the key.
		if ( isset( $body['badge'] ) && class_exists( 'Vouchbase_Site_Badge' ) ) {
			Vouchbase_Site_Badge::maybe_store_from_server( $body['badge'] );
		}

		// 0.9.9 (S268, D-S263-8 transport): the My Account button switch rides
		// the same response; stored when valid. Older servers omit the key.
		if ( isset( $body['my_account'] ) && class_exists( 'Vouchbase_My_Account_Button' ) ) {
			Vouchbase_My_Account_Button::maybe_store_from_server( $body['my_account'] );
		}

		$result = array(
			'success'         => true,
			'canonical_host'  => isset( $store['canonical_host'] ) ? (string) $store['canonical_host'] : '',
			'status'          => isset( $store['status'] ) ? (string) $store['status'] : '',
			'server_time'     => isset( $body['server_time'] ) ? (string) $body['server_time'] : '',
			'clock_skew_warning' => false,
			'verified_now'    => ( 'verified' === $verify_state ),
		);

		if ( '' !== $result['server_time'] ) {
			$server_ts = strtotime( $result['server_time'] );
			if ( false !== $server_ts && abs( time() - $server_ts ) > 120 ) {
				$result['clock_skew_warning'] = true;
			}
		}

		return $this->finish( $result );
	}

	/**
	 * Remember this result, then return it. state is ok or the error code.
	 * Host and status are kept only when the ping answer included them.
	 *
	 * @param array<string, mixed> $result Test result.
	 * @return array<string, mixed>
	 */
	private function finish( array $result ) {
		$fields = array(
			'state' => ! empty( $result['success'] )
				? 'ok'
				: ( isset( $result['error'] ) ? (string) $result['error'] : 'bad_signature' ),
			'at'    => time(),
		);

		if ( isset( $result['canonical_host'] ) && '' !== (string) $result['canonical_host'] ) {
			$fields['store_host'] = (string) $result['canonical_host'];
		}
		if ( isset( $result['status'] ) && '' !== (string) $result['status'] ) {
			$fields['store_status'] = (string) $result['status'];
		}

		$this->settings->merge_connection( $fields );

		return $result;
	}
}
