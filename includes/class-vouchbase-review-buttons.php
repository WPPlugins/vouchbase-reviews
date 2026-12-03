<?php
/**
 * The plugin's own record of which orders may show "Leave a review"
 * (0.9.11, S542, D-S538-1, D-S538-3 to D-S538-5).
 *
 * One row per tracked order. The hourly event asks Vouchbase which of
 * them can be reviewed and writes the answer here. Nothing in this
 * class logs the key, the secret, the signature or a response body,
 * and nothing writes to an order.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table, seed and hourly sync for the My Account review button.
 */
class Vouchbase_Review_Buttons {

	const DB_VERSION = '1';

	const OPTION_DB = 'vouchbase_review_buttons_db';

	const OPTION_SEED = 'vouchbase_review_buttons_seed';

	const OPTION_LAST = 'vouchbase_review_buttons_last';

	const RETRY_TRANSIENT = 'vouchbase_review_buttons_retry';

	const CRON_HOOK = 'vouchbase_review_buttons_sync';

	const BATCH = 100;

	const MAX_CALLS = 3;

	const REQUEST_TIMEOUT = 10;

	const SEED_DAYS = 60;

	const SEED_MAX = 500;

	const WAIT_MIN = 3600;

	const WAIT_MAX = 2592000;

	const WAIT_DEFAULT = 21600;

	const READY_RECHECK = 86400;

	const READY_RECHECK_DAYS = 14;

	const ROW_MAX_AGE_DAYS = 365;

	/**
	 * Ready answers already read in this request, keyed by order id.
	 *
	 * @var array<int, bool>
	 */
	private static $ready = array();

	/**
	 * Create the table when this plugin version has not installed it yet.
	 */
	public static function maybe_install() {
		if ( self::installed() ) {
			return;
		}

		if ( false !== get_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();
		$sql             = "CREATE TABLE {$table} (
	order_id bigint(20) unsigned NOT NULL,
	state varchar(8) NOT NULL,
	check_after datetime NULL,
	ready_since datetime NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (order_id),
	KEY check_after (check_after)
) {$charset_collate};";

		dbDelta( $sql );

		$suppressed = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- probe of this plugin's own table; the name comes from table_name() and there is no value to prepare.
		$probe = $wpdb->query( 'SELECT order_id, state, check_after, ready_since, created_at FROM ' . self::table_name() . ' LIMIT 0' );
		$wpdb->suppress_errors( $suppressed );

		if ( false !== $probe && '' === $wpdb->last_error ) {
			update_option( self::OPTION_DB, self::DB_VERSION, 'yes' );
			self::request_seed();
			return;
		}

		set_transient( self::RETRY_TRANSIENT, '1', HOUR_IN_SECONDS );
	}

	/**
	 * Schedule the hourly sync once. The first run is five minutes out.
	 */
	public static function ensure_scheduled() {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Ask the next sync to fill rows for recent orders. Does not query orders.
	 */
	public static function request_seed() {
		update_option( self::OPTION_SEED, '1', 'no' );
	}

	/**
	 * True only when this order's row is ready. A missing row or a failed
	 * read is false. One indexed read per order, reused for the request.
	 *
	 * @param int $order_id Order id.
	 * @return bool
	 */
	public static function is_ready( $order_id ) {
		if ( ! self::installed() ) {
			return false;
		}

		$order_id = absint( $order_id );
		if ( $order_id < 1 ) {
			return false;
		}

		if ( array_key_exists( $order_id, self::$ready ) ) {
			return self::$ready[ $order_id ];
		}

		$state = self::get_var(
			'SELECT state FROM ' . self::table_name() . ' WHERE order_id = %d',
			array( $order_id )
		);

		self::$ready[ $order_id ] = ( 'ready' === $state );

		return self::$ready[ $order_id ];
	}

	/**
	 * Insert a wait row due now, or move an existing row to that.
	 * created_at is set only on insert.
	 *
	 * @param int $order_id Order id.
	 */
	public static function mark_wait( $order_id ) {
		if ( ! self::installed() ) {
			return;
		}

		$order_id = absint( $order_id );
		if ( $order_id < 1 ) {
			return;
		}

		$now = self::utc_now();
		self::run(
			'INSERT INTO ' . self::table_name() . ' (order_id, state, check_after, ready_since, created_at) VALUES (%d, %s, %s, NULL, %s) ON DUPLICATE KEY UPDATE state = %s, check_after = %s, ready_since = NULL',
			array( $order_id, 'wait', $now, $now, 'wait', $now )
		);
		self::forget( $order_id );
	}

	/**
	 * Delete the order's row.
	 *
	 * @param int $order_id Order id.
	 */
	public static function remove( $order_id ) {
		if ( ! self::installed() ) {
			return;
		}

		$order_id = absint( $order_id );
		if ( $order_id < 1 ) {
			return;
		}

		self::run(
			'DELETE FROM ' . self::table_name() . ' WHERE order_id = %d',
			array( $order_id )
		);
		self::forget( $order_id );
	}

	/**
	 * After a report the server accepted: a status the button does not show
	 * drops the row; a shown status starts a wait row when the switch is on.
	 *
	 * @param int    $order_id Order id.
	 * @param string $status   Order status, without the wc- prefix.
	 */
	public static function on_report_accepted( $order_id, $status ) {
		if ( ! self::installed() ) {
			return;
		}

		if ( ! in_array( (string) $status, Vouchbase_My_Account_Button::button_statuses(), true ) ) {
			self::remove( $order_id );
			return;
		}

		if ( Vouchbase_My_Account_Button::is_enabled() ) {
			self::mark_wait( $order_id );
		}
	}

	/**
	 * Hourly callback. Nothing runs while the switch is off.
	 */
	public static function run_sync() {
		if ( ! self::installed() ) {
			return;
		}

		if ( ! Vouchbase_My_Account_Button::is_enabled() ) {
			return;
		}

		$config = get_option( 'vouchbase_settings', array() );
		if ( ! is_array( $config ) ) {
			return;
		}

		$api_key = isset( $config['api_key'] ) ? trim( (string) $config['api_key'] ) : '';
		$secret  = isset( $config['webhook_secret'] ) ? trim( (string) $config['webhook_secret'] ) : '';
		if ( '' === $api_key || '' === $secret ) {
			return;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::ROW_MAX_AGE_DAYS * DAY_IN_SECONDS );
		self::run(
			'DELETE FROM ' . self::table_name() . ' WHERE created_at < %s',
			array( $cutoff )
		);

		if ( '1' === get_option( self::OPTION_SEED ) ) {
			self::seed();
			delete_option( self::OPTION_SEED );
		}

		$calls = 0;
		for ( $call = 0; $call < self::MAX_CALLS; $call++ ) {
			$ids = self::due_ids();
			if ( empty( $ids ) ) {
				self::record_last( $calls, 0 === $calls ? 'nothing_due' : 'answered' );
				return;
			}

			++$calls;
			$result = self::post_and_apply( $ids, $api_key, $secret );
			if ( 'ok' === $result ) {
				continue;
			}

			self::record_last( $calls, 'off' === $result ? 'switched_off' : 'failed' );
			return;
		}

		self::record_last( $calls, 'answered' );
	}

	/**
	 * Recent orders in the button's status set, inserted as wait rows due
	 * now only where no row exists yet.
	 */
	public static function seed() {
		$ids = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'status'         => Vouchbase_My_Account_Button::button_statuses(),
				'date_completed' => '>' . ( time() - self::SEED_DAYS * DAY_IN_SECONDS ),
				'limit'          => self::SEED_MAX,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'return'         => 'ids',
			)
		);

		if ( ! is_array( $ids ) ) {
			return;
		}

		$now = self::utc_now();
		foreach ( $ids as $id ) {
			$order_id = absint( $id );
			if ( $order_id < 1 ) {
				continue;
			}

			self::run(
				'INSERT IGNORE INTO ' . self::table_name() . ' (order_id, state, check_after, ready_since, created_at) VALUES (%d, %s, %s, NULL, %s)',
				array( $order_id, 'wait', $now, $now )
			);
		}
	}

	/**
	 * Order ids due to be asked, oldest check_after first, as strings.
	 *
	 * @return string[]
	 */
	private static function due_ids() {
		$rows = self::get_col(
			'SELECT order_id FROM ' . self::table_name() . ' WHERE check_after IS NOT NULL AND check_after <= %s ORDER BY check_after ASC LIMIT %d',
			array( self::utc_now(), self::BATCH )
		);

		$ids = array();
		foreach ( $rows as $row_id ) {
			$order_id = absint( $row_id );
			if ( $order_id < 1 ) {
				continue;
			}
			$ids[] = (string) $order_id;
		}

		return $ids;
	}

	/**
	 * One signed POST. Returns 'ok' when the answer was applied, 'off' when
	 * the server answered enabled false (after storing that), and 'failed'
	 * for every other stop. A failed call changes no row.
	 *
	 * @param string[] $ids     Order ids asked, as strings.
	 * @param string   $api_key Store API key.
	 * @param string   $secret  Store webhook secret.
	 * @return string ok|off|failed
	 */
	private static function post_and_apply( array $ids, $api_key, $secret ) {
		$raw_body = wp_json_encode( array( 'external_order_ids' => $ids ) );
		$headers  = vouchbase_sign_request( $raw_body, $api_key, $secret );
		$headers['Content-Type'] = 'application/json';

		$response = wp_remote_post(
			Vouchbase_Http_Config::api_base_url() . '/api/plugin/review-states',
			array(
				'timeout' => self::REQUEST_TIMEOUT,
				'headers' => $headers,
				'body'    => $raw_body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return 'failed';
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) || self::is_list( $body ) || ! isset( $body['ok'] ) || true !== $body['ok'] ) {
			return 'failed';
		}

		if ( ! isset( $body['enabled'] ) || ! is_bool( $body['enabled'] ) ) {
			return 'failed';
		}

		if ( false === $body['enabled'] ) {
			Vouchbase_My_Account_Button::store_enabled( false );
			return 'off';
		}

		if ( ! isset( $body['states'] ) || ! is_array( $body['states'] ) ) {
			return 'failed';
		}

		self::apply_states( $ids, $body['states'] );

		return 'ok';
	}

	/**
	 * Write one good answer. Ids with no usable entry are asked again later.
	 *
	 * @param string[] $asked  Order ids this call asked, as strings.
	 * @param array    $states Entries from the server.
	 */
	private static function apply_states( array $asked, array $states ) {
		$asked_set = array();
		foreach ( $asked as $id ) {
			$asked_set[ $id ] = true;
		}

		$handled = array();
		foreach ( $states as $entry ) {
			if ( ! is_array( $entry ) || self::is_list( $entry ) ) {
				continue;
			}

			if ( ! isset( $entry['external_order_id'] ) || ! is_string( $entry['external_order_id'] ) ) {
				continue;
			}

			$external = $entry['external_order_id'];
			if ( ! isset( $asked_set[ $external ] ) ) {
				continue;
			}

			if ( ! isset( $entry['state'] ) || ! is_string( $entry['state'] ) ) {
				continue;
			}

			$state = $entry['state'];
			if ( 'ready' !== $state && 'wait' !== $state && 'closed' !== $state ) {
				continue;
			}

			$handled[ $external ] = true;
			$order_id             = absint( $external );

			if ( 'ready' === $state ) {
				self::apply_ready( $order_id );
			} elseif ( 'wait' === $state ) {
				$not_before = isset( $entry['not_before'] ) ? $entry['not_before'] : null;
				self::apply_wait( $order_id, $not_before );
			} else {
				self::remove( $order_id );
			}
		}

		$later = gmdate( 'Y-m-d H:i:s', time() + self::WAIT_DEFAULT );
		foreach ( $asked as $id ) {
			if ( isset( $handled[ $id ] ) ) {
				continue;
			}

			self::run(
				'UPDATE ' . self::table_name() . ' SET check_after = %s WHERE order_id = %d',
				array( $later, absint( $id ) )
			);
		}
	}

	/**
	 * Mark the row ready. check_after stays set only while ready_since is
	 * still inside the recheck window.
	 *
	 * @param int $order_id Order id.
	 */
	private static function apply_ready( $order_id ) {
		$now      = time();
		$now_sql  = gmdate( 'Y-m-d H:i:s', $now );
		$existing = self::get_var(
			'SELECT ready_since FROM ' . self::table_name() . ' WHERE order_id = %d',
			array( $order_id )
		);

		$ready_since = $now_sql;
		if ( is_string( $existing ) && '' !== $existing && '0000-00-00 00:00:00' !== $existing ) {
			$ready_since = $existing;
		}

		$cutoff      = gmdate( 'Y-m-d H:i:s', $now - self::READY_RECHECK_DAYS * DAY_IN_SECONDS );
		$check_after = null;
		if ( $ready_since > $cutoff ) {
			$check_after = gmdate( 'Y-m-d H:i:s', $now + self::READY_RECHECK );
		}

		if ( null === $check_after ) {
			self::run(
				'UPDATE ' . self::table_name() . ' SET state = %s, ready_since = %s, check_after = NULL WHERE order_id = %d',
				array( 'ready', $ready_since, $order_id )
			);
		} else {
			self::run(
				'UPDATE ' . self::table_name() . ' SET state = %s, ready_since = %s, check_after = %s WHERE order_id = %d',
				array( 'ready', $ready_since, $check_after, $order_id )
			);
		}

		self::forget( $order_id );
	}

	/**
	 * Mark the row waiting. not_before is used when strtotime can read it,
	 * then held inside the wait window.
	 *
	 * @param int   $order_id   Order id.
	 * @param mixed $not_before Server value, used only when it is a string.
	 */
	private static function apply_wait( $order_id, $not_before ) {
		$now   = time();
		$check = $now + self::WAIT_DEFAULT;
		if ( is_string( $not_before ) ) {
			$parsed = strtotime( $not_before );
			if ( false !== $parsed ) {
				$check = $parsed;
			}
		}

		$min = $now + self::WAIT_MIN;
		$max = $now + self::WAIT_MAX;
		if ( $check < $min ) {
			$check = $min;
		} elseif ( $check > $max ) {
			$check = $max;
		}

		self::run(
			'UPDATE ' . self::table_name() . ' SET state = %s, ready_since = NULL, check_after = %s WHERE order_id = %d',
			array( 'wait', gmdate( 'Y-m-d H:i:s', $check ), $order_id )
		);
		self::forget( $order_id );
	}

	/**
	 * Read-only picture for the settings page. Writes nothing and makes no HTTP request.
	 *
	 * @return array{installed: bool, retry_hold: bool, ready: int|null, waiting: int|null, last: array{at: int, calls: int, outcome: string}|null, next_run: int|false}
	 */
	public static function status() {
		$installed = self::installed();
		$ready     = null;
		$waiting   = null;
		if ( $installed ) {
			$counts = self::state_counts();
			if ( null !== $counts ) {
				$ready   = $counts['ready'];
				$waiting = $counts['waiting'];
			}
		}

		return array(
			'installed'  => $installed,
			'retry_hold' => false !== get_transient( self::RETRY_TRANSIENT ),
			'ready'      => $ready,
			'waiting'    => $waiting,
			'last'       => self::stored_last(),
			'next_run'   => wp_next_scheduled( self::CRON_HOOK ),
		);
	}

	/**
	 * Record one finished sync. The array holds a time, a call count and an outcome word.
	 *
	 * @param int    $calls   POSTs attempted in the run, including a failed or switched-off one.
	 * @param string $outcome answered|nothing_due|switched_off|failed.
	 */
	private static function record_last( $calls, $outcome ) {
		update_option(
			self::OPTION_LAST,
			array(
				'at'      => time(),
				'calls'   => (int) $calls,
				'outcome' => (string) $outcome,
			),
			'no'
		);
	}

	/**
	 * The stored last sync, or null when it is missing or not one of the four outcomes.
	 *
	 * @return array{at: int, calls: int, outcome: string}|null
	 */
	private static function stored_last() {
		$stored = get_option( self::OPTION_LAST, null );
		if ( ! is_array( $stored ) || ! isset( $stored['at'], $stored['outcome'], $stored['calls'] ) ) {
			return null;
		}

		$at = $stored['at'];
		if ( ! is_int( $at ) || $at < 1 ) {
			return null;
		}

		$outcome = $stored['outcome'];
		if ( ! is_string( $outcome ) || ! in_array( $outcome, array( 'answered', 'nothing_due', 'switched_off', 'failed' ), true ) ) {
			return null;
		}

		return array(
			'at'      => $at,
			'calls'   => (int) $stored['calls'],
			'outcome' => $outcome,
		);
	}

	/**
	 * One grouped count of ready and wait rows. Null when the read fails.
	 *
	 * @return array{ready: int, waiting: int}|null
	 */
	private static function state_counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- this plugin's own table; the statement is fixed here and there is no value to prepare.
		$rows = $wpdb->get_results( 'SELECT state, COUNT(*) FROM ' . self::table_name() . ' GROUP BY state', ARRAY_N );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return null;
		}

		$ready   = 0;
		$waiting = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row[0], $row[1] ) ) {
				continue;
			}
			if ( 'ready' === $row[0] ) {
				$ready = (int) $row[1];
			} elseif ( 'wait' === $row[0] ) {
				$waiting = (int) $row[1];
			}
		}

		return array(
			'ready'   => $ready,
			'waiting' => $waiting,
		);
	}

	/**
	 * True only after maybe_install has probed the table and recorded this version.
	 *
	 * @return bool
	 */
	private static function installed() {
		return self::DB_VERSION === get_option( self::OPTION_DB );
	}

	/**
	 * This plugin's table. The name is the prefix plus a fixed literal;
	 * prepare cannot bind an identifier, so callers interpolate this and
	 * prepare the values.
	 *
	 * @return string
	 */
	private static function table_name() {
		global $wpdb;

		return $wpdb->prefix . 'vouchbase_review_buttons';
	}

	/**
	 * Current time in UTC, stored form.
	 *
	 * @return string
	 */
	private static function utc_now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Drop one order's cached ready answer.
	 *
	 * @param int $order_id Order id.
	 */
	private static function forget( $order_id ) {
		unset( self::$ready[ (int) $order_id ] );
	}

	/**
	 * True when a decoded JSON value is a list rather than an object.
	 *
	 * @param array $value Decoded JSON.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		$expected = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}

		return true;
	}

	/**
	 * One prepared write.
	 *
	 * @param string $sql  Statement. The table name is already interpolated.
	 * @param array  $args Values for prepare.
	 */
	private static function run( $sql, array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- this plugin's own table; the statement is fixed here and the values are prepared.
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/**
	 * One prepared single-value read. A failure returns null, which callers
	 * treat as not ready.
	 *
	 * @param string $sql  Statement. The table name is already interpolated.
	 * @param array  $args Values for prepare.
	 * @return string|null
	 */
	private static function get_var( $sql, array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- this plugin's own table; the statement is fixed here and the values are prepared.
		$value = $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
		if ( ! empty( $wpdb->last_error ) || null === $value ) {
			return null;
		}

		return (string) $value;
	}

	/**
	 * One prepared column read. A failure returns an empty list.
	 *
	 * @param string $sql  Statement. The table name is already interpolated.
	 * @param array  $args Values for prepare.
	 * @return array
	 */
	private static function get_col( $sql, array $args ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- this plugin's own table; the statement is fixed here and the values are prepared.
		$rows = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return array();
		}

		return $rows;
	}
}
