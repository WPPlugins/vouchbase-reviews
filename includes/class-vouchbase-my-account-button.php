<?php
/**
 * My Account "Leave a review" button (0.9.9, S268; 0.9.11, S542,
 * D-S538-1). Customer_review_access v0.2 amendment D-S263-1..9, order on
 * Snikt fixed by D-S267-1.
 *
 * Three halves, one class:
 *  - snapshot transport: the server's `my_account` snapshot ({enabled,
 *    snapshot_at}) arrives on the connection-test response and in the verify
 *    handshake body (D-S263-8) and is stored in the vouchbase_my_account
 *    option. There is no push route: a dashboard flip reaches the render at
 *    the next connection test or reachability check, and the route below
 *    also re-stores `enabled` from every review-link answer, so a stale ON
 *    self-heals on the first click. Turning the switch from off to on asks
 *    the plugin to learn which recent orders can be reviewed.
 *  - render: a "Leave a review" action on My Account > Orders, and on the
 *    view-order page only when that action was not already added in this
 *    request, for the logged-in owner only, with zero network calls at page
 *    load (D-S263-4). The render rule is the plugin's own record, written
 *    from the server's answers: the switch, the owner, the order's status
 *    in the button's set, and a ready row in the plugin's table.
 *  - resolve: GET /wp-json/vouchbase/v1/my-review/{order_id} (D-S263-3).
 *    Permission = logged in AND view_order for that order (401 / 403 / 404
 *    before anything leaves the site). The handler makes ONE signed POST to
 *    /api/plugin/review-link (S10 scheme) and 302s to the destination the
 *    server answers; the token is never stored, logged or rendered (v0.1 D-2:
 *    no token at rest in any WooCommerce table or page). Anything other than
 *    a usable destination sends the customer back to the order page with a
 *    notice. A review already left is a thank-you; otherwise the order is
 *    not ready yet, or the service could not be reached.
 *
 * REST cookie authentication requires a `wp_rest` nonce, so the button URL
 * carries `_wpnonce`; My Account pages are rendered per logged-in user, never
 * cached. WooCommerce notices need the front-end session, which REST requests
 * do not initialise, so the "not ready" path redirects with a query flag and
 * the notice is queued on template_redirect, where WooCommerce prints it.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the My Account review button, stores its snapshot and resolves clicks.
 */
class Vouchbase_My_Account_Button {

	const OPTION_NAME = 'vouchbase_my_account';

	const ROUTE_NAMESPACE = 'vouchbase/v1';

	const ROUTE = '/my-review/(?P<order_id>\d+)';

	const QUERY_FLAG = 'vouchbase_review';

	/**
	 * Seconds the click waits for Vouchbase before falling back to the notice.
	 */
	const REQUEST_TIMEOUT = 5;

	/**
	 * Settings helper.
	 *
	 * @var Vouchbase_Settings
	 */
	private $settings;

	/**
	 * Flag for the fallback redirect, set by resolve_destination.
	 *
	 * @var string
	 */
	private $last_flag = 'not_ready';

	/**
	 * Order ids whose orders-table action was added in this request.
	 *
	 * @var array<int, true>
	 */
	private static $added_actions = array();

	/**
	 * Constructor.
	 *
	 * @param Vouchbase_Settings $settings Settings instance.
	 */
	public function __construct( Vouchbase_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'add_orders_action' ), 10, 2 );
		add_action( 'woocommerce_view_order', array( $this, 'render_view_order_button' ), 20 );
		add_action( 'template_redirect', array( $this, 'queue_notice' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Snapshot transport                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Called with the `my_account` key of the connection-test response or the
	 * verify handshake body. Silently ignores anything that is not a valid
	 * snapshot so a malformed value never breaks verification.
	 *
	 * @param mixed $raw Value of the my_account key.
	 */
	public static function maybe_store_from_server( $raw ) {
		if ( ! is_array( $raw ) ) {
			return;
		}

		$snapshot = self::normalize_snapshot( $raw );
		if ( null !== $snapshot ) {
			self::store_snapshot( $snapshot );
		}
	}

	/**
	 * Validate and normalise a snapshot payload. Null when unusable.
	 *
	 * @param array $raw Decoded payload.
	 * @return array|null
	 */
	private static function normalize_snapshot( array $raw ) {
		if ( ! isset( $raw['enabled'] ) || ! is_bool( $raw['enabled'] ) ) {
			return null;
		}

		$snapshot_at = '';
		if ( isset( $raw['snapshot_at'] ) && is_string( $raw['snapshot_at'] ) ) {
			$snapshot_at = sanitize_text_field( $raw['snapshot_at'] );
		}

		return array(
			'enabled'     => (bool) $raw['enabled'],
			'snapshot_at' => $snapshot_at,
		);
	}

	/**
	 * Persist the snapshot (autoload yes - read on every My Account render).
	 *
	 * @param array $snapshot Normalised snapshot.
	 */
	private static function store_snapshot( array $snapshot ) {
		$stored = get_option( self::OPTION_NAME, false );
		$was_on = is_array( $stored ) && isset( $stored['enabled'] ) && true === $stored['enabled'];

		if ( false === $stored ) {
			add_option( self::OPTION_NAME, $snapshot, '', 'yes' );
		} else {
			update_option( self::OPTION_NAME, $snapshot, 'yes' );
		}

		if ( isset( $snapshot['enabled'] ) && true === $snapshot['enabled'] && ! $was_on ) {
			Vouchbase_Review_Buttons::request_seed();
		}
	}

	/**
	 * Store the switch from the hourly answer. snapshot_at is now, in the
	 * same ISO form this class already writes.
	 *
	 * @param bool $enabled Whether the button is switched on.
	 */
	public static function store_enabled( $enabled ) {
		self::store_snapshot(
			array(
				'enabled'     => (bool) $enabled,
				'snapshot_at' => gmdate( 'c' ),
			)
		);
	}

	/**
	 * Stored snapshot or null when none has ever arrived (new plugin on an old
	 * server, or before the first connection test, renders nothing).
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
	 * Whether the merchant's switch is on, as last heard from the server.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		$snapshot = self::get_snapshot();

		return null !== $snapshot && ! empty( $snapshot['enabled'] );
	}

	/* ------------------------------------------------------------------ */
	/* Render                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Local render rule: all facts local, no network. The last fact is the
	 * plugin's own record of the server's answer.
	 *
	 * @param WC_Order|mixed $order Order.
	 * @return bool
	 */
	public function should_offer( $order ) {
		if ( ! self::is_enabled() ) {
			return false;
		}

		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		if ( ! is_user_logged_in() || (int) $order->get_user_id() !== get_current_user_id() ) {
			return false;
		}

		if ( ! in_array( (string) $order->get_status(), self::button_statuses(), true ) ) {
			return false;
		}

		return Vouchbase_Review_Buttons::is_ready( $order->get_id() );
	}

	/**
	 * Statuses the button shows for the configured trigger, from
	 * vouchbase_settings. processing shows processing and completed;
	 * anything else shows completed.
	 *
	 * @return string[]
	 */
	public static function button_statuses() {
		$config = get_option( 'vouchbase_settings', array() );
		if ( ! is_array( $config ) ) {
			$config = array();
		}

		$trigger = isset( $config['trigger_status'] ) ? (string) $config['trigger_status'] : 'completed';
		if ( 'processing' === $trigger ) {
			return array( 'processing', 'completed' );
		}

		return array( 'completed' );
	}

	/**
	 * The button's own URL: this site's resolve route with the REST nonce.
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public static function button_url( $order_id ) {
		return add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'wp_rest' ),
			rest_url( self::ROUTE_NAMESPACE . '/my-review/' . absint( $order_id ) )
		);
	}

	/**
	 * Button label (Tier 1 - Vouchbase not named; v1 single label, D-S263-4).
	 *
	 * @return string
	 */
	public static function button_label() {
		return __( 'Leave a review', 'vouchbase-reviews' );
	}

	/**
	 * My Account > Orders: add the action beside View / Pay / Cancel.
	 *
	 * @param array    $actions Existing actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function add_orders_action( $actions, $order ) {
		if ( ! is_array( $actions ) || ! $this->should_offer( $order ) ) {
			return $actions;
		}

		$actions['vouchbase_review'] = array(
			'url'  => self::button_url( $order->get_id() ),
			'name' => self::button_label(),
		);
		self::$added_actions[ absint( $order->get_id() ) ] = true;

		return $actions;
	}

	/**
	 * View-order page: one button after the order details table.
	 *
	 * @param int|mixed $order_id Order id from the action.
	 */
	public function render_view_order_button( $order_id ) {
		$order_id = absint( $order_id );
		if ( isset( self::$added_actions[ $order_id ] ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $this->should_offer( $order ) ) {
			return;
		}

		printf(
			'<p class="vouchbase-my-review"><a class="woocommerce-button button vouchbase-my-review-button" href="%1$s">%2$s</a></p>',
			esc_url( self::button_url( $order->get_id() ) ),
			esc_html( self::button_label() )
		);
	}

	/**
	 * Queue the notice the resolve route asked for, on the front end where the
	 * WooCommerce session exists; WooCommerce prints it on the account page.
	 */
	public function queue_notice() {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || ! function_exists( 'wc_add_notice' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only, nothing is changed.
		$flag = isset( $_GET[ self::QUERY_FLAG ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_FLAG ] ) ) : '';
		if ( '' === $flag ) {
			return;
		}

		if ( 'unavailable' === $flag ) {
			wc_add_notice( __( 'The review service could not be reached. Please try again in a few minutes.', 'vouchbase-reviews' ), 'notice' );
			return;
		}

		if ( 'reviewed' === $flag ) {
			wc_add_notice( __( 'You\'ve already left a review for this order. Thank you.', 'vouchbase-reviews' ), 'notice' );
			return;
		}

		wc_add_notice( __( 'This order isn\'t ready for a review yet.', 'vouchbase-reviews' ), 'notice' );
	}

	/* ------------------------------------------------------------------ */
	/* Resolve route                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Register GET /wp-json/vouchbase/v1/my-review/{order_id}.
	 */
	public function register_route() {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_resolve' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'order_id' => array(
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_numeric( $value ) && (int) $value > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Ownership check before anything leaves the site: 401 logged out, 404
	 * unknown order, 403 someone else's order (D-S263-3, P-e).
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	public function permission( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'vouchbase_unauthorized',
				__( 'Please log in to your account to continue.', 'vouchbase-reviews' ),
				array( 'status' => 401 )
			);
		}

		$order_id = absint( $request['order_id'] );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error(
				'vouchbase_not_found',
				__( 'Order not found.', 'vouchbase-reviews' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'view_order', $order_id ) ) {
			return new WP_Error(
				'vouchbase_forbidden',
				__( 'You do not have permission to view this order.', 'vouchbase-reviews' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * One signed POST to Vouchbase, then a 302 - to the destination the server
	 * answered, or back to the order page with a notice.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function handle_resolve( WP_REST_Request $request ) {
		$order_id = absint( $request['order_id'] );

		$destination = $this->resolve_destination( $order_id );
		if ( null !== $destination ) {
			// Validated https URL on one of the trusted Vouchbase hosts (see resolve_destination).
			wp_redirect( $destination, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- one of the trusted Vouchbase hosts.
			exit;
		}

		wp_safe_redirect( $this->order_page_url( $order_id, $this->last_flag ), 302 );
		exit;
	}

	/**
	 * Ask /api/plugin/review-link for this order. Returns the destination URL,
	 * or null when there is nothing to send the customer to (the reason is in
	 * $last_flag). The response body is read for `url`, `enabled` and, when
	 * there is no usable url, `reason`. No token field exists in the contract
	 * and none is looked for.
	 *
	 * @param int $order_id Order id (= orders.external_order_id).
	 * @return string|null
	 */
	private function resolve_destination( $order_id ) {
		$this->last_flag = 'not_ready';

		$config         = $this->settings->get_settings();
		$api_key        = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';
		if ( '' === $api_key || '' === $webhook_secret ) {
			$this->last_flag = 'unavailable';
			return null;
		}

		$raw_body = wp_json_encode( array( 'external_order_id' => (string) $order_id ) );
		$headers  = vouchbase_sign_request( $raw_body, $api_key, $webhook_secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			$this->get_base_url() . '/api/plugin/review-link',
			array(
				'timeout' => self::REQUEST_TIMEOUT,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->last_flag = 'unavailable';
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['ok'] ) ) {
			$this->last_flag = 'unavailable';
			return null;
		}

		// Self-heal the local switch from the server's answer (A-1).
		if ( isset( $body['enabled'] ) && is_bool( $body['enabled'] ) ) {
			self::store_snapshot(
				array(
					'enabled'     => $body['enabled'],
					'snapshot_at' => gmdate( 'c' ),
				)
			);
		}

		$usable = ! empty( $body['found'] ) && ! empty( $body['url'] ) && is_string( $body['url'] );
		if ( $usable ) {
			$url = trim( $body['url'] );
			if ( $this->is_trusted_destination( $url ) ) {
				return $url;
			}
		}

		if ( isset( $body['enabled'] ) && true === $body['enabled'] ) {
			if ( isset( $body['reason'] ) && 'reviewed' === $body['reason'] ) {
				Vouchbase_Review_Buttons::remove( $order_id );
				$this->last_flag = 'reviewed';
			} else {
				Vouchbase_Review_Buttons::mark_wait( $order_id );
				$this->last_flag = 'not_ready';
			}
		}

		return null;
	}

	/**
	 * Counterfeit guard: only https on one of the trusted Vouchbase hosts is ever redirected to
	 * (same family as Vouchbase_Site_Badge's site_url check).
	 *
	 * @param string $url Candidate destination.
	 * @return bool
	 */
	private function is_trusted_destination( $url ) {
		$parsed = wp_parse_url( $url );

		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return false;
		}

		if ( ! isset( $parsed['scheme'] ) || 'https' !== strtolower( (string) $parsed['scheme'] ) ) {
			return false;
		}

		$host  = strtolower( (string) $parsed['host'] );
		$hosts = Vouchbase_Http_Config::trusted_hosts();

		return in_array( $host, $hosts, true );
	}

	/**
	 * The customer's order page with the notice flag.
	 *
	 * @param int    $order_id Order id.
	 * @param string $flag     not_ready | unavailable | reviewed.
	 * @return string
	 */
	private function order_page_url( $order_id, $flag ) {
		$base = function_exists( 'wc_get_endpoint_url' )
			? wc_get_endpoint_url( 'view-order', $order_id, wc_get_page_permalink( 'myaccount' ) )
			: home_url( '/' );

		return add_query_arg( self::QUERY_FLAG, sanitize_key( $flag ), $base );
	}

	/**
	 * Resolve the Vouchbase API base URL (same filter as every reporter).
	 *
	 * @return string
	 */
	private function get_base_url() {
		return Vouchbase_Http_Config::api_base_url();
	}
}
