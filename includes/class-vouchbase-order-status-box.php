<?php
/**
 * wp-admin order-page box: read-only Vouchbase invitation status (0.9.6).
 *
 * Controls package D-2 / A-5, Q1 (fourth plugin role: read-only status
 * display, wp-admin only, nothing writable) and Q2 (every action lives on the
 * Vouchbase dashboard; the box links there). Server half = S183
 * POST /api/plugin/order-status (signed, store-scoped by the API key).
 *
 * Never blocks or slows the order screen (D-2, P-f): the box renders an empty
 * shell and asks for the status after the page has loaded, through
 * admin-ajax. The signed request is made server-side so the webhook secret
 * never reaches the browser. Every string about the invitation comes from
 * the server and is shown as text (A-1: the plugin renders server state and
 * never derives it); the only plugin-side strings are the connection states.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the order meta box and its admin-ajax status handler.
 */
class Vouchbase_Order_Status_Box {

	const AJAX_ACTION = 'vouchbase_order_status';

	const NONCE_ACTION = 'vouchbase_order_status';

	/**
	 * Seconds the box waits for Vouchbase before showing the unreachable state.
	 */
	const REQUEST_TIMEOUT = 5;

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
	 * Register hooks.
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax' ) );
	}

	/**
	 * Add the box to the order editor on both storage modes.
	 *
	 * Legacy posts storage edits orders on the 'shop_order' screen; HPOS on
	 * the screen wc_get_page_screen_id( 'shop-order' ) returns
	 * ('woocommerce_page_wc-orders', WC 11.2.1). Registering for both is the
	 * WooCommerce-documented pattern; only the active one ever renders.
	 */
	public function add_meta_box() {
		if ( ! $this->current_user_can_view() ) {
			return;
		}

		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos_screen = (string) wc_get_page_screen_id( 'shop-order' );
			if ( '' !== $hpos_screen && ! in_array( $hpos_screen, $screens, true ) ) {
				$screens[] = $hpos_screen;
			}
		}

		add_meta_box(
			'vouchbase-order-status',
			__( 'Vouchbase review invitation', 'vouchbase-reviews' ),
			array( $this, 'render_box' ),
			$screens,
			'side',
			'default'
		);
	}

	/**
	 * Render the shell; the status arrives after page load (never blocks).
	 *
	 * @param WP_Post|WC_Order|mixed $post_or_order Post (legacy) or order (HPOS).
	 */
	public function render_box( $post_or_order ) {
		$order_id = 0;
		if ( $post_or_order instanceof WC_Order ) {
			$order_id = (int) $post_or_order->get_id();
		} elseif ( $post_or_order instanceof WP_Post ) {
			$order_id = (int) $post_or_order->ID;
		}

		if ( $order_id <= 0 ) {
			echo '<p>' . esc_html__( 'Save the order to see its Vouchbase status.', 'vouchbase-reviews' ) . '</p>';
			return;
		}

		$box_id = 'vouchbase-order-status-' . $order_id;

		printf(
			'<div id="%1$s" class="vouchbase-order-status" data-order-id="%2$d" data-nonce="%3$s"><p class="vouchbase-order-status-loading">%4$s</p></div>',
			esc_attr( $box_id ),
			(int) $order_id,
			esc_attr( wp_create_nonce( self::NONCE_ACTION ) ),
			esc_html__( 'Loading status from Vouchbase…', 'vouchbase-reviews' )
		);

		// Inline, self-contained, text-only DOM writes (textContent, never
		// innerHTML): server strings can never become markup here.
		?>
<script>
(function () {
	var box = document.getElementById(<?php echo wp_json_encode( $box_id ); ?>);
	if (!box || typeof window.fetch !== 'function') { return; }
	var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
	var unreachable = <?php echo wp_json_encode( __( 'Vouchbase could not be reached just now. The order is unaffected; reload the page to try again.', 'vouchbase-reviews' ) ); ?>;
	function paragraph(text, className) {
		var p = document.createElement('p');
		if (className) { p.className = className; }
		p.textContent = text;
		return p;
	}
	function show(data) {
		while (box.firstChild) { box.removeChild(box.firstChild); }
		if (!data || typeof data.status !== 'string') {
			box.appendChild(paragraph(unreachable));
			return;
		}
		var status = paragraph(data.status, 'vouchbase-order-status-line');
		status.style.fontWeight = '600';
		box.appendChild(status);
		(Array.isArray(data.lines) ? data.lines : []).forEach(function (line) {
			if (typeof line === 'string' && line !== '') {
				box.appendChild(paragraph(line, 'description'));
			}
		});
		if (typeof data.link_url === 'string' && data.link_url !== '') {
			var p = document.createElement('p');
			var a = document.createElement('a');
			a.href = data.link_url;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			a.textContent = data.link_label || data.link_url;
			p.appendChild(a);
			box.appendChild(p);
		}
	}
	var body = new FormData();
	body.append('action', <?php echo wp_json_encode( self::AJAX_ACTION ); ?>);
	body.append('order_id', box.getAttribute('data-order-id'));
	body.append('nonce', box.getAttribute('data-nonce'));
	fetch(ajax, { method: 'POST', body: body, credentials: 'same-origin' })
		.then(function (response) { return response.json(); })
		.then(function (json) { show(json && json.success ? json.data : null); })
		.catch(function () { show(null); });
})();
</script>
		<?php
	}

	/**
	 * admin-ajax: fetch one order's status from Vouchbase and answer the box.
	 *
	 * Always answers 200 with {status, lines[], link_url, link_label} so the
	 * box has one shape to render; connection problems become a status line.
	 */
	public function handle_ajax() {
		if ( ! $this->current_user_can_view() ) {
			wp_send_json_error( null, 403 );
		}

		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		if ( $order_id <= 0 ) {
			wp_send_json_error( null, 400 );
		}

		nocache_headers();
		wp_send_json_success( $this->fetch_status( $order_id ) );
	}

	/**
	 * Signed POST to /api/plugin/order-status; maps every outcome to a view.
	 *
	 * @param int $order_id WooCommerce order id (= orders.external_order_id,
	 *                      the payload's (string) get_id()).
	 * @return array{status: string, lines: string[], link_url: string, link_label: string}
	 */
	public function fetch_status( $order_id ) {
		$config         = $this->settings->get_settings();
		$api_key        = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';

		if ( '' === $api_key || '' === $webhook_secret ) {
			return $this->view(
				__( 'Not connected to Vouchbase', 'vouchbase-reviews' ),
				array( __( 'Add your API key and webhook secret under WooCommerce > Vouchbase Reviews.', 'vouchbase-reviews' ) )
			);
		}

		$base     = $this->get_base_url();
		$raw_body = wp_json_encode( array( 'external_order_id' => (string) $order_id ) );
		$headers  = vouchbase_sign_request( $raw_body, $api_key, $webhook_secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			$base . '/api/plugin/order-status',
			array(
				'timeout' => self::REQUEST_TIMEOUT,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $this->unreachable();
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( 401 === $code ) {
			return $this->view(
				__( 'Vouchbase did not accept this store\'s credentials', 'vouchbase-reviews' ),
				array( __( 'Check the API key and webhook secret, then use Test Connection on the Vouchbase Reviews settings page.', 'vouchbase-reviews' ) )
			);
		}

		if ( 200 !== $code || ! is_array( $body ) || empty( $body['ok'] ) ) {
			return $this->unreachable();
		}

		if ( empty( $body['found'] ) ) {
			return $this->view(
				__( 'Not reported to Vouchbase', 'vouchbase-reviews' ),
				array( __( 'Orders are reported when they reach the trigger status chosen in the Vouchbase Reviews settings.', 'vouchbase-reviews' ) )
			);
		}

		$status = isset( $body['status'] ) && is_string( $body['status'] ) ? trim( $body['status'] ) : '';
		if ( '' === $status ) {
			return $this->unreachable();
		}

		$lines = array();
		if ( isset( $body['lines'] ) && is_array( $body['lines'] ) ) {
			foreach ( $body['lines'] as $line ) {
				if ( is_string( $line ) && '' !== trim( $line ) ) {
					$lines[] = trim( $line );
				}
			}
		}

		// The deep link must point at this Vouchbase's own dashboard order view;
		// anything else is dropped rather than linked.
		$link_url = '';
		if ( isset( $body['order_url'] ) && is_string( $body['order_url'] ) ) {
			$candidate = $body['order_url'];
			$prefix    = $base . '/dashboard/orders/';
			if ( 0 === strpos( $candidate, $prefix )
				&& preg_match( '/^[0-9a-f-]{36}$/', substr( $candidate, strlen( $prefix ) ) ) ) {
				$link_url = esc_url_raw( $candidate );
			}
		}

		$link_label = ! empty( $body['actionable'] )
			? __( 'Manage on Vouchbase ↗', 'vouchbase-reviews' )
			: __( 'View on Vouchbase ↗', 'vouchbase-reviews' );

		return array(
			'status'     => $status,
			'lines'      => $lines,
			'link_url'   => $link_url,
			'link_label' => '' === $link_url ? '' : $link_label,
		);
	}

	/**
	 * Same capability WooCommerce uses for the order editor.
	 *
	 * @return bool
	 */
	private function current_user_can_view() {
		return current_user_can( 'edit_shop_orders' ) || current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Resolve the Vouchbase API base URL (same filter as every reporter).
	 *
	 * @return string
	 */
	private function get_base_url() {
		return Vouchbase_Http_Config::api_base_url();
	}

	/**
	 * The P-f error state.
	 *
	 * @return array{status: string, lines: string[], link_url: string, link_label: string}
	 */
	private function unreachable() {
		return $this->view(
			__( 'Vouchbase unreachable', 'vouchbase-reviews' ),
			array( __( 'The status could not be loaded just now. The order is unaffected; reload the page to try again.', 'vouchbase-reviews' ) )
		);
	}

	/**
	 * Build a link-free view.
	 *
	 * @param string   $status Status line.
	 * @param string[] $lines  Detail lines.
	 * @return array{status: string, lines: string[], link_url: string, link_label: string}
	 */
	private function view( $status, array $lines ) {
		return array(
			'status'     => $status,
			'lines'      => $lines,
			'link_url'   => '',
			'link_label' => '',
		);
	}
}
