<?php
/**
 * Outbound WooCommerce review-status reports (S35 D5/A5).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reports merchant-initiated comment status transitions for Vouchbase reviews.
 */
class Vouchbase_Review_Status_Reporter {

	const CRON_HOOK = 'vouchbase_report_review_status_retry';

	/**
	 * Request-scoped flag: when true, on_transition skips scheduling (S38 delete echo).
	 *
	 * @var bool
	 */
	public static $suppress_reports = false;

	/**
	 * Enable or disable synchronous report suppression for this request.
	 *
	 * @param bool $suppress Whether to suppress transition reports.
	 */
	public static function set_suppress_reports( $suppress ) {
		self::$suppress_reports = (bool) $suppress;
	}

	/**
	 * Clear report suppression (always call after a guarded delete block).
	 */
	public static function clear_suppress_reports() {
		self::$suppress_reports = false;
	}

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
		// A2: wp_insert_comment never fires transition_comment_status on either
		// insert path — this hook sees merchant-initiated changes only.
		add_action( 'transition_comment_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( self::CRON_HOOK, array( $this, 'handle_retry' ), 10, 1 );
	}

	/**
	 * Queue a status report when a stamped review comment transitions.
	 *
	 * @param string     $new_status New comment status from WordPress.
	 * @param string     $old_status Previous comment status.
	 * @param WP_Comment $comment    Comment object.
	 */
	public function on_transition( $new_status, $old_status, $comment ) {
		// Suppresses only this request's synchronous delete echo from wp_delete_comment;
		// previously scheduled merchant-initiated reports (including in-flight retries
		// for the same comment) still run and noop harmlessly server-side (S35 R3).
		if ( self::$suppress_reports ) {
			return;
		}

		unset( $old_status );

		// A4: no WC_Comments::clear_transients here — core recalcs on approval via
		// wp_update_comment_count (see WC_Comments::clear_transients, class-wc-comments.php:45).

		if ( ! $comment instanceof WP_Comment ) {
			return;
		}

		$review_id = get_comment_meta( $comment->comment_ID, 'vouchbase_review_id', true );
		if ( ! is_string( $review_id ) || '' === trim( $review_id ) ) {
			return;
		}

		$review_id = trim( $review_id );
		if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $review_id ) ) {
			return;
		}

		$wc_status = $this->normalize_transition_status( $new_status );
		if ( null === $wc_status ) {
			return;
		}

		$config = $this->settings->get_settings();
		if ( ! $this->has_credentials( $config ) ) {
			return;
		}

		$args = array(
			'vouchbase_review_id' => $review_id,
			'wc_comment_id'       => (int) $comment->comment_ID,
			'wc_status'           => $wc_status,
			'event_at'            => gmdate( 'c' ),
			'attempt_number'      => 1,
		);

		// Multiple pending events per comment are permitted (e.g. a retrying trash
		// report plus a fresh untrash report); the server's monotonic guard
		// arbitrates ordering.
		wp_schedule_single_event( time(), self::CRON_HOOK, array( $args ) );
	}

	/**
	 * Cron retry handler — uses hook-time args; rebuilds status at send when possible.
	 *
	 * @param array<string, mixed> $args Scheduled event args captured at hook time.
	 */
	public function handle_retry( $args ) {
		if ( ! is_array( $args ) ) {
			return;
		}

		$config = $this->settings->get_settings();
		if ( ! $this->has_credentials( $config ) ) {
			return;
		}

		$this->attempt_report( $args, $config );
	}

	/**
	 * Send or schedule retries for one attempt.
	 *
	 * @param array<string, mixed> $args   Hook-time payload args + attempt_number.
	 * @param array<string, mixed> $config Plugin settings.
	 */
	private function attempt_report( array $args, array $config ) {
		$attempt_number = isset( $args['attempt_number'] ) ? max( 1, (int) $args['attempt_number'] ) : 1;

		$result = $this->send_status_report( $args, $config );

		if ( 'success' === $result || 'stop' === $result ) {
			return;
		}

		if ( $attempt_number >= Vouchbase_Http_Config::MAX_ATTEMPTS ) {
			$this->log_ceiling( $args, $attempt_number );
			return;
		}

		$delay_index = $attempt_number - 1;
		if ( ! isset( Vouchbase_Http_Config::RETRY_DELAYS[ $delay_index ] ) ) {
			return;
		}

		$retry_args                   = $args;
		$retry_args['attempt_number'] = $attempt_number + 1;

		wp_schedule_single_event(
			time() + Vouchbase_Http_Config::RETRY_DELAYS[ $delay_index ],
			self::CRON_HOOK,
			array( $retry_args )
		);
	}

	/**
	 * POST review-status payload to Vouchbase.
	 *
	 * Rebuild-and re-sign at send time from CURRENT comment status when the row
	 * still exists; when get_comment() returns null (hard delete), send the
	 * hook-time captured values.
	 *
	 * Rebuilt reports carry hook-time event_at with possibly newer send-time
	 * status; if a fresher transition's report landed first, this report is
	 * rejected as stale_wc_status_report (200 ok:false, stop) — correct, the
	 * fresher report already applied.
	 *
	 * Retry semantics (S35 2b/3c): retry on 5xx and transport timeout only;
	 * stop on 200 (ok:true or ok:false) and on 401.
	 *
	 * @param array<string, mixed> $args   Hook-time args.
	 * @param array<string, mixed> $config Plugin settings.
	 * @return string 'success'|'stop'|'retry'
	 */
	private function send_status_report( array $args, array $config ) {
		$review_id = isset( $args['vouchbase_review_id'] ) ? trim( (string) $args['vouchbase_review_id'] ) : '';
		$comment_id = isset( $args['wc_comment_id'] ) ? absint( $args['wc_comment_id'] ) : 0;
		$captured_status = isset( $args['wc_status'] ) ? (string) $args['wc_status'] : '';
		$event_at = isset( $args['event_at'] ) ? trim( (string) $args['event_at'] ) : '';

		if ( '' === $review_id || $comment_id <= 0 || '' === $event_at ) {
			return 'stop';
		}

		$wc_status = $captured_status;
		$comment   = get_comment( $comment_id );
		if ( $comment instanceof WP_Comment ) {
			$current = $this->normalize_comment_status( $comment );
			if ( null !== $current ) {
				$wc_status = $current;
			}
		}

		if ( ! in_array( $wc_status, $this->get_allowed_statuses(), true ) ) {
			return 'stop';
		}

		$payload = array(
			'vouchbase_review_id' => $review_id,
			'wc_status'           => $wc_status,
			'wc_comment_id'       => $comment_id,
			'event_at'            => $event_at,
		);

		$api_key        = trim( (string) $config['api_key'] );
		$webhook_secret = trim( (string) $config['webhook_secret'] );
		$raw_body       = wp_json_encode( $payload );
		$headers        = vouchbase_sign_request( $raw_body, $api_key, $webhook_secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			$this->get_report_url(),
			array(
				'timeout' => Vouchbase_Http_Config::REQUEST_TIMEOUT,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			$this->get_logger()->warning(
				sprintf(
					'Review %s status report attempt failed: %s',
					$review_id,
					$response->get_error_message()
				),
				array( 'source' => 'vouchbase' )
			);
			return 'retry';
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );

		if ( 401 === $status_code ) {
			$this->get_logger()->warning(
				sprintf(
					'Review %s status report stopped: HTTP 401 (check API credentials).',
					$review_id
				),
				array( 'source' => 'vouchbase' )
			);
			return 'stop';
		}

		if ( 200 === $status_code ) {
			return 'success';
		}

		if ( $status_code >= 500 ) {
			$this->get_logger()->warning(
				sprintf(
					'Review %s status report attempt failed: HTTP %d',
					$review_id,
					$status_code
				),
				array( 'source' => 'vouchbase' )
			);
			return 'retry';
		}

		$this->get_logger()->warning(
			sprintf(
				'Review %s status report stopped: HTTP %d',
				$review_id,
				$status_code
			),
			array( 'source' => 'vouchbase' )
		);
		return 'stop';
	}

	/**
	 * Allowed wc_status values sent to Vouchbase (five-value set, verbatim).
	 *
	 * @return string[]
	 */
	private function get_allowed_statuses() {
		return array( 'approved', 'unapproved', 'spam', 'trash', 'delete' );
	}

	/**
	 * Map WordPress transition_comment_status $new_status to wc_status.
	 *
	 * @param string $status Raw transition status.
	 * @return string|null Normalized status or null when not reportable.
	 */
	private function normalize_transition_status( $status ) {
		$status = strtolower( trim( (string) $status ) );

		switch ( $status ) {
			case 'approve':
			case 'approved':
			case '1':
				return 'approved';
			case 'hold':
			case 'unapproved':
			case '0':
				return 'unapproved';
			case 'spam':
				return 'spam';
			case 'trash':
				return 'trash';
			case 'delete':
				return 'delete';
			default:
				return null;
		}
	}

	/**
	 * Map a live comment row to wc_status at send time.
	 *
	 * @param WP_Comment $comment Comment row.
	 * @return string|null
	 */
	private function normalize_comment_status( WP_Comment $comment ) {
		$approved = (string) $comment->comment_approved;

		if ( 'spam' === $approved ) {
			return 'spam';
		}
		if ( 'trash' === $approved ) {
			return 'trash';
		}
		if ( '0' === $approved || 'hold' === $approved ) {
			return 'unapproved';
		}

		return 'approved';
	}

	/**
	 * Whether API credentials are configured.
	 *
	 * @param array<string, mixed> $config Plugin settings.
	 * @return bool
	 */
	private function has_credentials( array $config ) {
		$api_key        = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$webhook_secret = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';

		return '' !== $api_key && '' !== $webhook_secret;
	}

	/**
	 * Resolve review-status endpoint URL.
	 *
	 * @return string
	 */
	private function get_report_url() {
		return Vouchbase_Http_Config::api_base_url() . '/api/plugin/review-status';
	}

	/**
	 * Log attempt ceiling reached (S25 convention — log only, no admin notice).
	 *
	 * @param array<string, mixed> $args           Hook-time args.
	 * @param int                  $attempt_number Final attempt number.
	 */
	private function log_ceiling( array $args, $attempt_number ) {
		$review_id = isset( $args['vouchbase_review_id'] ) ? (string) $args['vouchbase_review_id'] : 'unknown';

		$this->get_logger()->error(
			sprintf(
				'Review %s status report failed after %d attempts; no further retries scheduled.',
				$review_id,
				$attempt_number
			),
			array(
				'source'    => 'vouchbase',
				'review_id' => $review_id,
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
