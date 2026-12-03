<?php
/**
 * Outbound order webhook: status hook, sync send, cron retries.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reports WooCommerce orders to Vouchbase when status transitions qualify.
 */
class Vouchbase_Order_Reporter {

	const CRON_HOOK      = 'vouchbase_report_order_retry';
	const META_ATTEMPTS  = '_vouchbase_report_attempts';
	const META_FAILED    = '_vouchbase_report_failed';
	// 0.9.5 (S162, D-C9): the hook-time previous status, carried through the
	// retry cycle (cron retries rebuild from the order ID alone).
	const META_PREV      = '_vouchbase_report_prev_status';

	/**
	 * Settings helper.
	 *
	 * @var Vouchbase_Settings
	 */
	private $settings;

	/**
	 * Payload builder.
	 *
	 * @var Vouchbase_Order_Payload
	 */
	private $payload_builder;

	/**
	 * Constructor.
	 *
	 * @param Vouchbase_Settings $settings Settings instance.
	 */
	public function __construct( Vouchbase_Settings $settings ) {
		$this->settings        = $settings;
		$this->payload_builder = new Vouchbase_Order_Payload();
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_action( self::CRON_HOOK, array( $this, 'handle_retry' ), 10, 1 );
	}

	/**
	 * Handle a qualifying status transition from the live hook.
	 *
	 * @param int      $order_id   Order ID.
	 * @param string   $old_status Previous status.
	 * @param string   $new_status New status.
	 * @param WC_Order $order      Order object.
	 */
	public function on_status_changed( $order_id, $old_status, $new_status, $order ) {
		unset( $order );

		$config = $this->settings->get_settings();
		$trigger = $this->get_trigger_status( $config );

		if ( ! $this->is_transition_reportable( $new_status, $old_status, $trigger ) ) {
			return;
		}

		if ( ! $this->has_credentials( $config ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$this->reset_report_cycle( $order, $old_status );
		$this->attempt_report( $order, $config, 1 );
	}

	/**
	 * Cron retry handler — order ID only; payload rebuilt fresh each time.
	 *
	 * @param int $order_id Order ID.
	 */
	public function handle_retry( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$config = $this->settings->get_settings();
		if ( ! $this->has_credentials( $config ) ) {
			return;
		}

		$current_attempt = (int) $order->get_meta( self::META_ATTEMPTS );
		if ( $current_attempt < 1 ) {
			$current_attempt = 1;
		}

		$this->attempt_report( $order, $config, $current_attempt + 1 );
	}

	/**
	 * Send or schedule retries for one attempt in the current cycle.
	 *
	 * @param WC_Order               $order           Order.
	 * @param array<string, mixed>   $config          Plugin settings.
	 * @param int                    $attempt_number  Attempt number (1–5).
	 */
	private function attempt_report( $order, $config, $attempt_number ) {
		$trigger  = $this->get_trigger_status( $config );
		$status   = (string) $order->get_status();
		$previous = $this->nullable_meta( $order, self::META_PREV );

		if ( ! $this->is_transition_reportable( $status, $previous, $trigger ) ) {
			return;
		}

		$result = $this->send_order( $order, $config, $previous );

		if ( null === $result ) {
			return;
		}

		if ( true === $result ) {
			$order->delete_meta_data( self::META_ATTEMPTS );
			$order->delete_meta_data( self::META_FAILED );
			$order->delete_meta_data( self::META_PREV );
			$order->save();
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $order->get_id() ) );
			Vouchbase_Review_Buttons::on_report_accepted( $order->get_id(), $status );
			$this->settings->merge_connection(
				array( 'last_order_at' => time() ),
				array( 'last_order_failed_at' )
			);
			return;
		}

		$order->update_meta_data( self::META_ATTEMPTS, $attempt_number );
		$order->save();

		if ( $attempt_number >= Vouchbase_Http_Config::MAX_ATTEMPTS ) {
			$order->update_meta_data( self::META_FAILED, gmdate( 'c' ) );
			$order->save();
			$this->log_ceiling( $order->get_id(), $attempt_number );
			$this->settings->merge_connection(
				array( 'last_order_failed_at' => time() )
			);
			return;
		}

		$delay_index = $attempt_number - 1;
		if ( ! isset( Vouchbase_Http_Config::RETRY_DELAYS[ $delay_index ] ) ) {
			return;
		}

		wp_clear_scheduled_hook( self::CRON_HOOK, array( $order->get_id() ) );
		wp_schedule_single_event(
			time() + Vouchbase_Http_Config::RETRY_DELAYS[ $delay_index ],
			self::CRON_HOOK,
			array( $order->get_id() )
		);
	}

	/**
	 * POST a freshly built payload to Vouchbase.
	 *
	 * @param WC_Order             $order           Order.
	 * @param array<string, mixed> $config          Plugin settings.
	 * @param string|null          $previous_status Hook-time previous status, or null.
	 * @return bool|null True on success, false on retryable failure, null when skipped.
	 */
	private function send_order( $order, $config, $previous_status = null ) {
		$payload = $this->payload_builder->build( $order, $previous_status );
		if ( null === $payload ) {
			$this->get_logger()->warning(
				sprintf( 'Skipped order %d: missing required payload fields.', $order->get_id() ),
				array( 'source' => 'vouchbase' )
			);
			return null;
		}

		$api_key        = trim( (string) $config['api_key'] );
		$webhook_secret = trim( (string) $config['webhook_secret'] );
		$raw_body       = wp_json_encode( $payload );
		$headers        = vouchbase_sign_request( $raw_body, $api_key, $webhook_secret );
		$headers['Content-Type'] = 'application/json';

		$url = $this->get_webhook_url();

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => Vouchbase_Http_Config::REQUEST_TIMEOUT,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->get_logger()->warning(
				sprintf(
					'Order %d report attempt failed: %s',
					$order->get_id(),
					$response->get_error_message()
				),
				array( 'source' => 'vouchbase' )
			);
			return false;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			$this->get_logger()->warning(
				sprintf(
					'Order %d report attempt failed: HTTP %d',
					$order->get_id(),
					$status_code
				),
				array( 'source' => 'vouchbase' )
			);
			return false;
		}

		return true;
	}

	/**
	 * Start a fresh reporting cycle for a new qualifying transition.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $old_status Status the order left in this transition.
	 */
	private function reset_report_cycle( $order, $old_status = '' ) {
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $order->get_id() ) );
		$order->delete_meta_data( self::META_ATTEMPTS );
		$order->delete_meta_data( self::META_FAILED );
		$old_status = strtolower( trim( (string) $old_status ) );
		if ( '' !== $old_status ) {
			$order->update_meta_data( self::META_PREV, $old_status );
		} else {
			$order->delete_meta_data( self::META_PREV );
		}
		$order->save();
	}

	/**
	 * Read a string order meta value, null when absent or empty.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @return string|null
	 */
	private function nullable_meta( $order, $key ) {
		$value = trim( (string) $order->get_meta( $key ) );
		return '' !== $value ? $value : null;
	}

	/**
	 * Whether a transition should trigger a report for this trigger setting.
	 *
	 * Reportable when the NEW status is in the trigger's set (Decision 1), OR —
	 * 0.9.5 (S162, D-C9) — when the order is leaving 'completed' for any status
	 * other than 'completed' (a regression; the death set is already in the
	 * trigger's set). Under trigger=completed a plain pending->processing still
	 * reports nothing (S43 M1 unchanged); under trigger=processing nothing
	 * changes (processing was already reportable).
	 *
	 * @param string      $status          New WooCommerce order status (no wc- prefix).
	 * @param string|null $previous_status Status being left, or null when unknown.
	 * @param string      $trigger_status  Configured trigger_status value.
	 * @return bool
	 */
	private function is_transition_reportable( $status, $previous_status, $trigger_status ) {
		$status   = strtolower( trim( (string) $status ) );
		$previous = strtolower( trim( (string) $previous_status ) );

		if ( in_array( $status, $this->get_reportable_statuses( $trigger_status ), true ) ) {
			return true;
		}

		return 'completed' === $previous && 'completed' !== $status;
	}

	/**
	 * Allowed statuses per trigger_status (Decision 1).
	 *
	 * @param string $trigger_status Configured trigger_status value.
	 * @return string[]
	 */
	private function get_reportable_statuses( $trigger_status ) {
		if ( 'processing' === $trigger_status ) {
			return array( 'processing', 'completed', 'cancelled', 'refunded', 'failed' );
		}

		return array( 'completed', 'cancelled', 'refunded', 'failed' );
	}

	/**
	 * Read trigger_status from settings with default.
	 *
	 * @param array<string, mixed> $config Plugin settings.
	 * @return string
	 */
	private function get_trigger_status( $config ) {
		$trigger = isset( $config['trigger_status'] ) ? (string) $config['trigger_status'] : 'completed';
		return in_array( $trigger, array( 'processing', 'completed' ), true ) ? $trigger : 'completed';
	}

	/**
	 * Whether API credentials are configured.
	 *
	 * @param array<string, mixed> $config Plugin settings.
	 * @return bool
	 */
	private function has_credentials( $config ) {
		$api_key        = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';

		return '' !== $api_key && '' !== $webhook_secret;
	}

	/**
	 * Resolve webhook endpoint URL.
	 *
	 * @return string
	 */
	private function get_webhook_url() {
		return Vouchbase_Http_Config::api_base_url() . '/api/webhooks/woocommerce';
	}

	/**
	 * Log attempt ceiling reached (Decision 3).
	 *
	 * @param int $order_id       Order ID.
	 * @param int $attempt_number Final attempt number.
	 */
	private function log_ceiling( $order_id, $attempt_number ) {
		$this->get_logger()->error(
			sprintf(
				'Order %d report failed after %d attempts; no further retries scheduled.',
				$order_id,
				$attempt_number
			),
			array(
				'source'   => 'vouchbase',
				'order_id' => $order_id,
			)
		);
	}

	/**
	 * WooCommerce logger instance.
	 *
	 * @return WC_Logger
	 */
	private function get_logger() {
		return wc_get_logger();
	}
}
