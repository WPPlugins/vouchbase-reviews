<?php
/**
 * Verified-review badge: builder/adapter split (S36 brief §7 v2.10).
 *
 * Builder/adapter split is deliberate — if WooCommerce blockifies single-product
 * reviews, a render_block adapter reuses build_badge_html unchanged. Do not
 * merge these.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Vouchbase verification badge on product review comments.
 *
 * Adapter: echo-based action handler on woocommerce_review_comment_text at
 * priority 20, after WC's default renderer at 10.
 */
class Vouchbase_Badge {

	/**
	 * Register front-end hooks.
	 */
	public function register() {
		add_action( 'woocommerce_review_comment_text', array( $this, 'render_badge' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Build badge anchor HTML for a stamped review comment, or empty string.
	 *
	 * @param WP_Comment|mixed $comment Review comment.
	 * @return string Escaped badge HTML or empty string.
	 */
	public static function build_badge_html( $comment ) {
		if ( ! $comment instanceof WP_Comment ) {
			return '';
		}

		$verify_url = get_comment_meta( $comment->comment_ID, 'vouchbase_verify_url', true );
		if ( ! is_string( $verify_url ) || '' === trim( $verify_url ) ) {
			return '';
		}

		$verify_url = trim( $verify_url );
		if ( ! self::is_valid_verify_url( $verify_url ) ) {
			return '';
		}

		$href       = esc_url( $verify_url );
		$aria_label = esc_attr__( 'Verified by Vouchbase — view the original review', 'vouchbase-reviews' );

		// Referrer data on /v/ pages is deliberately preserved (§15.5/§13) — never noreferrer.
		// Same tab (D-S240-1): the /v/ page links back to the product and the store.
		$mark = '<svg class="vouchbase-badge-mark" viewBox="0 0 600 600" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false"><polygon points="399.3 44.2 240.4 401.5 161 401.5 240.4 123.6 2.2 123.6 240.4 600 319.9 600 597.8 44.2 399.3 44.2" fill="currentColor"/></svg>';
		$html = sprintf(
			'<a href="%1$s" class="vouchbase-badge" rel="nofollow noopener" aria-label="%2$s">%3$s%4$s</a>',
			$href,
			$aria_label,
			$mark,
			esc_html( 'Verified by Vouchbase' )
		);

		/**
		 * Filter the verified badge HTML before output.
		 *
		 * @param string     $html    Badge anchor HTML.
		 * @param WP_Comment $comment Review comment.
		 * Filtered output is sanitized with wp_kses at render time (div/a/svg/polygon allowlist).
		 */
		return (string) apply_filters( 'vouchbase_badge_html', $html, $comment );
	}

	/**
	 * Echo badge markup after the review text (default renderer echoes at priority 10).
	 *
	 * @param WP_Comment|mixed $comment Review comment object from the action.
	 */
	public function render_badge( $comment ) {
		// Builder re-checks instanceof; cheap duplication in the safe direction.
		if ( ! $comment instanceof WP_Comment ) {
			return;
		}

		$badge = self::build_badge_html( $comment );
		if ( '' === $badge ) {
			return;
		}

		echo wp_kses(
			'<div class="vouchbase-badge-wrap">' . $badge . '</div>',
			array(
				'div' => array( 'class' => array() ),
				'a'   => array(
					'href'       => array(),
					'class'      => array(),
					'rel'        => array(),
					'target'     => array(),
					'aria-label' => array(),
				),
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
	 * Enqueue badge stylesheet on single product pages only.
	 */
	public function enqueue_styles() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		wp_enqueue_style(
			'vouchbase-badge',
			plugins_url( 'assets/badge.css', VOUCHBASE_REVIEWS_FILE ),
			array(),
			VOUCHBASE_REVIEWS_VERSION
		);
	}

	/**
	 * Counterfeit guard for vouchbase_verify_url meta values.
	 *
	 * @param string $verify_url Raw meta URL.
	 * @return bool
	 */
	private static function is_valid_verify_url( $verify_url ) {
		$parsed = wp_parse_url( $verify_url );
		if ( ! is_array( $parsed ) ) {
			return false;
		}

		if ( ! isset( $parsed['scheme'] ) || 'https' !== strtolower( (string) $parsed['scheme'] ) ) {
			return false;
		}

		if ( ! isset( $parsed['host'] ) || ! in_array( strtolower( (string) $parsed['host'] ), Vouchbase_Http_Config::trusted_hosts(), true ) ) {
			return false;
		}

		if ( ! isset( $parsed['path'] ) || ! preg_match( '#^/v/.+#', (string) $parsed['path'] ) ) {
			return false;
		}

		return true;
	}
}
