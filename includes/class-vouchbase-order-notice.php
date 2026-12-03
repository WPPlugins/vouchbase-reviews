<?php
/**
 * Order-received notice (S148, Order_received_badge decision package v0.2).
 *
 * Two halves, one class:
 *  - snapshot transport: POST /wp-json/vouchbase/v1/order-notice (push-on-save,
 *    D-OB-8) writes the server's snapshot to the vouchbase_order_notice option;
 *    the verify handshake carries the same snapshot as a belt.
 *  - render: echo-based action on woocommerce_thankyou at priority 20 (the S36
 *    D1 pattern). Fires on the classic thank-you template AND the block Order
 *    Confirmation page (Additional Information block, witnessed WC 11.0.1 S148).
 *
 * Render rule (D-OB-6): zero network calls, zero writes — everything read is
 * local (one autoloaded option + the order). The optin and sending_status
 * flags are transport of server facts, never plugin decisions (doctrine A-1).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the order-received notice and stores its snapshot.
 */
class Vouchbase_Order_Notice {

	const OPTION_NAME = 'vouchbase_order_notice';

	/**
	 * Default sentence — deliberate duplication with
	 * apps/web/src/lib/order-notice.ts ORDER_NOTICE_DEFAULT_TEXT and the
	 * set_order_notice RPC comment (0046). Keep in sync.
	 */
	const DEFAULT_TEXT = "We'll email you once your order has arrived to ask how it went.";

	const TAIL_TEXT = 'Reviews verified by Vouchbase';

	const MAX_TEXT_LENGTH = 200;

	/**
	 * Manual payment methods — deliberate duplication with
	 * apps/web/src/lib/payments.ts MANUAL_PAYMENT_METHODS and the ingest_order
	 * gate (0005/0045). Keep in sync. Render rule 2 mirrors the §6 ingest gate.
	 *
	 * @var string[]
	 */
	const MANUAL_PAYMENT_METHODS = array( 'bacs', 'cheque', 'cod' );

	/**
	 * Order statuses that never render (render rule 3).
	 *
	 * @var string[]
	 */
	const EXCLUDED_STATUSES = array( 'failed', 'cancelled', 'refunded' );

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'render_notice' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Register POST /wp-json/vouchbase/v1/order-notice.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/order-notice',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_push' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Push-on-save handler: validate the snapshot shape and store it.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_push( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			return new WP_Error(
				'vouchbase_bad_request',
				__( 'Invalid JSON body.', 'vouchbase-reviews' ),
				array(
					'status' => 400,
					'error'  => 'invalid_json',
					'detail' => __( 'Request body must be a JSON object.', 'vouchbase-reviews' ),
				)
			);
		}

		$snapshot = self::normalize_snapshot( $params );
		if ( null === $snapshot ) {
			return new WP_Error(
				'vouchbase_bad_request',
				__( 'Invalid snapshot.', 'vouchbase-reviews' ),
				array(
					'status' => 400,
					'error'  => 'invalid_snapshot',
					'detail' => __( 'enabled must be a boolean.', 'vouchbase-reviews' ),
				)
			);
		}

		self::store_snapshot( $snapshot );

		return new WP_REST_Response(
			array(
				'stored'      => true,
				'enabled'     => $snapshot['enabled'],
				'snapshot_at' => $snapshot['snapshot_at'],
			),
			200
		);
	}

	/**
	 * Belt: called by the verify handshake when the challenge body carries an
	 * order_notice key. Silently ignores anything that is not a valid snapshot
	 * so a malformed belt never breaks verification.
	 *
	 * @param mixed $raw Value of the order_notice key.
	 */
	public static function maybe_store_from_handshake( $raw ) {
		if ( ! is_array( $raw ) ) {
			return;
		}

		$snapshot = self::normalize_snapshot( $raw );
		if ( null !== $snapshot ) {
			self::store_snapshot( $snapshot );
		}
	}

	/**
	 * Validate and normalize a snapshot payload. Null when unusable.
	 *
	 * @param array $raw Decoded payload.
	 * @return array|null
	 */
	private static function normalize_snapshot( array $raw ) {
		if ( ! isset( $raw['enabled'] ) || ! is_bool( $raw['enabled'] ) ) {
			return null;
		}

		$text = null;
		if ( isset( $raw['text'] ) && is_string( $raw['text'] ) ) {
			$text = trim( wp_strip_all_tags( $raw['text'] ) );
			if ( '' === $text ) {
				$text = null;
			} elseif ( function_exists( 'mb_substr' ) ) {
				$text = mb_substr( $text, 0, self::MAX_TEXT_LENGTH );
			} else {
				$text = substr( $text, 0, self::MAX_TEXT_LENGTH );
			}
		}

		$sending_status = 'active';
		if ( isset( $raw['sending_status'] ) && is_string( $raw['sending_status'] ) ) {
			$sending_status = sanitize_key( $raw['sending_status'] );
		}

		$snapshot_at = '';
		if ( isset( $raw['snapshot_at'] ) && is_string( $raw['snapshot_at'] ) ) {
			$snapshot_at = sanitize_text_field( $raw['snapshot_at'] );
		}

		return array(
			'enabled'              => (bool) $raw['enabled'],
			'text'                 => $text,
			'manual_payment_optin' => isset( $raw['manual_payment_optin'] ) && true === $raw['manual_payment_optin'],
			'sending_status'       => $sending_status,
			'snapshot_at'          => $snapshot_at,
		);
	}

	/**
	 * Persist the snapshot (autoload yes — read once per thank-you render).
	 *
	 * @param array $snapshot Normalized snapshot.
	 */
	private static function store_snapshot( array $snapshot ) {
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			add_option( self::OPTION_NAME, $snapshot, '', 'yes' );
			return;
		}

		update_option( self::OPTION_NAME, $snapshot, 'yes' );
	}

	/**
	 * Stored snapshot or null when none has ever arrived (new plugin on an old
	 * server renders nothing).
	 *
	 * @return array|null
	 */
	public static function get_snapshot() {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || ! isset( $stored['enabled'] ) ) {
			return null;
		}

		return $stored;
	}

	/**
	 * Render rule 1–3 (D-OB-6): all facts local.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $snapshot Stored snapshot.
	 * @return bool
	 */
	public static function should_render( $order, array $snapshot ) {
		if ( empty( $snapshot['enabled'] ) ) {
			return false;
		}

		// A paused store stops promising at the next snapshot (sec 4 case c).
		if ( isset( $snapshot['sending_status'] ) && 'active' !== $snapshot['sending_status'] ) {
			return false;
		}

		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		if ( $order->has_status( self::EXCLUDED_STATUSES ) ) {
			return false;
		}

		$method = strtolower( trim( (string) $order->get_payment_method() ) );
		if ( in_array( $method, self::MANUAL_PAYMENT_METHODS, true ) ) {
			return ! empty( $snapshot['manual_payment_optin'] );
		}

		return true;
	}

	/**
	 * Build the inner notice HTML (sentence + fixed tail with the S96 mark).
	 *
	 * @param array $snapshot Stored snapshot.
	 * @return string
	 */
	public static function build_notice_html( array $snapshot ) {
		$text = isset( $snapshot['text'] ) && is_string( $snapshot['text'] ) && '' !== $snapshot['text']
			? $snapshot['text']
			: self::DEFAULT_TEXT;

		// S96 inline mono mark (favicon cut), currentColor — composed BEFORE the
		// filter so themes receive the complete element.
		$mark = '<svg class="vouchbase-order-notice-mark" viewBox="0 0 600 600" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><polygon points="399.3 44.2 240.4 401.5 161 401.5 240.4 123.6 2.2 123.6 240.4 600 319.9 600 597.8 44.2 399.3 44.2" fill="currentColor"/></svg>';

		$html = sprintf(
			'<p class="vouchbase-order-notice-text">%1$s</p><p class="vouchbase-order-notice-tail">%2$s%3$s</p>',
			esc_html( $text ),
			$mark,
			esc_html( self::TAIL_TEXT )
		);

		/**
		 * Filter the order-received notice inner HTML before output.
		 *
		 * Same contract as vouchbase_badge_html: filtered output is sanitized
		 * with wp_kses at render time (div/p/svg/polygon allowlist).
		 *
		 * @param string $html     Inner HTML (sentence + tail).
		 * @param array  $snapshot Stored snapshot.
		 */
		return (string) apply_filters( 'vouchbase_order_notice_html', $html, $snapshot );
	}

	/**
	 * Echo the notice on the order-received page (classic + block paths).
	 *
	 * @param int|mixed $order_id Order id from the action.
	 */
	public function render_notice( $order_id ) {
		$snapshot = self::get_snapshot();
		if ( null === $snapshot ) {
			return;
		}

		$order = wc_get_order( absint( $order_id ) );
		if ( ! self::should_render( $order, $snapshot ) ) {
			return;
		}

		$inner = self::build_notice_html( $snapshot );
		if ( '' === $inner ) {
			return;
		}

		// Allowlist attribute names are lowercase — wp_kses lowercases attribute
		// names ('viewbox'), the markup keeps camelCase (S96 lesson).
		echo wp_kses(
			'<div class="vouchbase-order-notice">' . $inner . '</div>',
			array(
				'div'     => array( 'class' => array() ),
				'p'       => array( 'class' => array() ),
				'svg'     => array(
					'class'       => array(),
					'viewbox'     => array(),
					'xmlns'       => array(),
					'aria-hidden' => array(),
					'focusable'   => array(),
				),
				'polygon' => array(
					'points' => array(),
					'fill'   => array(),
				),
			)
		);
	}

	/**
	 * Enqueue the shared badge stylesheet on the order-received page only.
	 * is_order_received_page() keys on the order-received endpoint query var,
	 * which the block Order Confirmation page also uses (WC 11.0.1
	 * AbstractOrderConfirmationBlock::get_order) — one check, both paths.
	 */
	public function enqueue_styles() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}

		wp_enqueue_style(
			'vouchbase-badge',
			plugins_url( 'assets/badge.css', VOUCHBASE_REVIEWS_FILE ),
			array(),
			VOUCHBASE_REVIEWS_VERSION
		);
	}
}
