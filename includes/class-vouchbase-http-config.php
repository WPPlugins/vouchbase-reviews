<?php
/**
 * Shared outbound HTTP constants for Vouchbase plugin reporters (S25/S35).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Retry ceiling and backoff schedule shared by order and review-status reporters.
 */
class Vouchbase_Http_Config {

	const MAX_ATTEMPTS    = 5;
	const REQUEST_TIMEOUT = 5;

	/**
	 * Default Vouchbase API origin. The filter vouchbase_api_base_url may
	 * replace it; every caller goes through api_base_url().
	 */
	const DEFAULT_API_BASE_URL = 'https://vouchbase.com';

	/**
	 * Retry delays in seconds after attempts 1–4 fail (+1m, +5m, +30m, +2h).
	 *
	 * @var int[]
	 */
	const RETRY_DELAYS = array( 60, 300, 1800, 7200 );

	/**
	 * API origin after the vouchbase_api_base_url filter, without a trailing slash.
	 *
	 * @return string
	 */
	public static function api_base_url() {
		return untrailingslashit( (string) apply_filters( 'vouchbase_api_base_url', self::DEFAULT_API_BASE_URL ) );
	}

	/**
	 * Exact hosts a Vouchbase URL may use. vouchbase.com and vouchbase.net,
	 * plus the host of api_base_url() when it parses. No subdomain and no
	 * www variant is added; a host matches only when it is one of these.
	 *
	 * @return string[]
	 */
	public static function trusted_hosts() {
		$hosts  = array( 'vouchbase.com', 'vouchbase.net' );
		$parsed = wp_parse_url( self::api_base_url() );

		if ( is_array( $parsed ) && ! empty( $parsed['host'] ) ) {
			$host = strtolower( (string) $parsed['host'] );
			if ( '' !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}

	/**
	 * This plugin's version, or null when the constant is missing.
	 *
	 * @return string|null
	 */
	public static function plugin_version() {
		if ( ! defined( 'VOUCHBASE_REVIEWS_VERSION' ) ) {
			return null;
		}

		$version = VOUCHBASE_REVIEWS_VERSION;
		if ( ! is_string( $version ) || '' === $version ) {
			return null;
		}

		return $version;
	}

	/**
	 * WordPress version from get_bloginfo, or null when it is unavailable.
	 *
	 * @return string|null
	 */
	public static function wp_version() {
		if ( ! function_exists( 'get_bloginfo' ) ) {
			return null;
		}

		$version = get_bloginfo( 'version' );
		if ( ! is_string( $version ) || '' === trim( $version ) ) {
			return null;
		}

		return $version;
	}

	/**
	 * WooCommerce version, or null when WooCommerce has not defined it.
	 *
	 * @return string|null
	 */
	public static function wc_version() {
		if ( ! defined( 'WC_VERSION' ) ) {
			return null;
		}

		$version = WC_VERSION;
		if ( ! is_string( $version ) || '' === $version ) {
			return null;
		}

		return $version;
	}

	/**
	 * PHP version as major.minor.release, with no distribution suffix.
	 *
	 * @return string|null
	 */
	public static function php_version() {
		if ( ! defined( 'PHP_MAJOR_VERSION' ) || ! defined( 'PHP_MINOR_VERSION' ) || ! defined( 'PHP_RELEASE_VERSION' ) ) {
			return null;
		}

		return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
	}

	/**
	 * My Account orders URL, or null.
	 *
	 * The My Account page must exist and be published. Otherwise
	 * WooCommerce appends the orders endpoint to the home URL, which is
	 * not an orders page. The endpoint URL is returned only when it is a
	 * non-empty https URL on this site's host. Never guessed.
	 *
	 * @return string|null
	 */
	public static function my_account_orders_url() {
		if ( ! function_exists( 'wc_get_account_endpoint_url' ) || ! function_exists( 'home_url' ) || ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'get_post_status' ) ) {
			return null;
		}

		$page_id = (int) wc_get_page_id( 'myaccount' );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return null;
		}

		$url = wc_get_account_endpoint_url( 'orders' );
		if ( ! is_string( $url ) ) {
			return null;
		}

		$url = trim( $url );
		if ( '' === $url ) {
			return null;
		}

		$parsed = wp_parse_url( $url );
		$home   = wp_parse_url( home_url() );
		if (
			! is_array( $parsed )
			|| ! is_array( $home )
			|| empty( $parsed['scheme'] )
			|| empty( $parsed['host'] )
			|| empty( $home['host'] )
			|| 'https' !== strtolower( (string) $parsed['scheme'] )
			|| strtolower( (string) $parsed['host'] ) !== strtolower( (string) $home['host'] )
		) {
			return null;
		}

		return $url;
	}

	/**
	 * WooCommerce base country as ISO 3166-1 alpha-2, or null when unavailable.
	 *
	 * Reported to Vouchbase in the verify handshake response and the connection
	 * test body (plugin 0.9.4, S127 step 2a). Store configuration, not personal
	 * data. Never guessed: anything that is not two letters is null.
	 *
	 * @return string|null
	 */
	public static function base_country() {
		if ( ! function_exists( 'WC' ) || ! WC() || ! isset( WC()->countries ) ) {
			return null;
		}

		$country = strtoupper( trim( (string) WC()->countries->get_base_country() ) );

		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : null;
	}

	/**
	 * Whether the merchant has set the WooCommerce store address.
	 *
	 * 0.9.5 (S160, D-OH-2 option c): WooCommerce writes its shipped default
	 * woocommerce_default_country = 'US:CA' at install (WC_Install::create_options,
	 * WC 11.0.1) and leaves the address, city and postcode options empty, so a
	 * fresh store reports base country US until the merchant saves Settings >
	 * General. Vouchbase must not store that default. Raw options are read on
	 * purpose: the question is whether the merchant wrote an address, not what
	 * filters would return. Honest limit: a Californian store that never saves
	 * any address field reads as unconfigured and falls back to the domestic
	 * delay until it does; the vouchbase_base_country_configured filter lets a
	 * site assert otherwise.
	 *
	 * @return bool
	 */
	public static function base_country_configured() {
		$default_country = trim( (string) get_option( 'woocommerce_default_country', 'US:CA' ) );
		$address_fields  = array(
			get_option( 'woocommerce_store_address', '' ),
			get_option( 'woocommerce_store_address_2', '' ),
			get_option( 'woocommerce_store_city', '' ),
			get_option( 'woocommerce_store_postcode', '' ),
		);

		$has_address = false;
		foreach ( $address_fields as $field ) {
			if ( '' !== trim( (string) $field ) ) {
				$has_address = true;
				break;
			}
		}

		$configured = ( 'US:CA' !== $default_country ) || $has_address;

		/**
		 * Filter whether the store's base country counts as merchant-configured.
		 *
		 * @since 0.9.5
		 * @param bool $configured True when the store address or country has been set.
		 */
		return (bool) apply_filters( 'vouchbase_base_country_configured', $configured );
	}

	/**
	 * Catalogue shape: published product count and how many are marked virtual.
	 *
	 * 0.9.5 (S164, D-2b-C-4): reported beside base_country in the connection
	 * test body and the verify handshake response so the dashboard can tell a
	 * merchant whose invitation-timing choice disagrees with their catalogue.
	 * Store configuration, not personal data. Counts come from wc_get_products
	 * with paginate => true (WC_Product_Data_Store_CPT::query returns
	 * found_posts as total; status is passed explicitly because the query's
	 * default status set includes drafts). Parent products only: the default
	 * type set excludes variations, so a variable product whose variations are
	 * all virtual counts as physical here - the inference under-counts digital
	 * and never over-counts it. Null (not 0) when WooCommerce is unavailable or
	 * the query fails: never guessed.
	 *
	 * @return array{products_published: int|null, products_virtual: int|null}
	 */
	public static function catalogue_shape() {
		$shape = array(
			'products_published' => null,
			'products_virtual'   => null,
		);

		if ( ! function_exists( 'wc_get_products' ) ) {
			return $shape;
		}

		try {
			$published = wc_get_products(
				array(
					'status'   => 'publish',
					'limit'    => 1,
					'paginate' => true,
					'return'   => 'ids',
				)
			);
			$virtual   = wc_get_products(
				array(
					'status'   => 'publish',
					'virtual'  => true,
					'limit'    => 1,
					'paginate' => true,
					'return'   => 'ids',
				)
			);
		} catch ( \Throwable $e ) {
			return $shape;
		}

		if ( is_object( $published ) && isset( $published->total ) ) {
			$shape['products_published'] = max( 0, (int) $published->total );
		}
		if ( is_object( $virtual ) && isset( $virtual->total ) ) {
			$shape['products_virtual'] = max( 0, (int) $virtual->total );
		}

		return $shape;
	}

	/**
	 * WooCommerce order storage mode: 'hpos', 'posts', or null when unknown.
	 *
	 * 0.9.6 (S184, D-C19): reported beside base_country in the connection test
	 * body and the verify handshake response so the dashboard can link an
	 * order to its WooCommerce editor (the URL differs by mode). Store
	 * configuration, not personal data. Read through
	 * \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
	 * verified on the INSTALLED WooCommerce 11.2.1 (S36 rule) - the public
	 * wrapper of CustomOrdersTableController. Null (never guessed) when the
	 * class or method is missing or the call fails; the server then keeps the
	 * stored value.
	 *
	 * @return string|null
	 */
	public static function orders_storage() {
		$util = '\\Automattic\\WooCommerce\\Utilities\\OrderUtil';
		if ( ! class_exists( $util ) || ! method_exists( $util, 'custom_orders_table_usage_is_enabled' ) ) {
			return null;
		}

		try {
			return call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) ) ? 'hpos' : 'posts';
		} catch ( \Throwable $e ) {
			return null;
		}
	}
}
