<?php
/**
 * Product page cache invalidation after review insert/delete (S39 F9),
 * and the deferred event that asks Cloudflare to purge a product (S529).
 *
 * wp_insert_comment / wp_delete_comment bypass the comment hooks page-cache
 * plugins listen on, so an injected or deleted review can leave a stale
 * product page served to logged-out shoppers. Page caches are cleared inline,
 * the same family as the WC_Comments::clear_transients calls at both sites.
 * Cloudflare is purged from the deferred event.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Invalidate object cache and known page-cache layers for one product.
 *
 * Every purge is guarded so the absence of that cache plugin is harmless.
 * Page caches are cleared inline. Cloudflare is purged from the deferred event.
 *
 * @param int $product_id Product post ID.
 */
function vouchbase_invalidate_product_cache( $product_id ) {
	$product_id = absint( $product_id );
	if ( $product_id < 1 ) {
		return;
	}

	clean_post_cache( $product_id );

	// SiteGround Speed Optimizer: sg_cachepress_purge_cache( $url ) purges one URL,
	// empty purges everything — checked sg-cachepress core/Supercacher/Supercacher.php.
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		$permalink = get_permalink( $product_id );
		if ( $permalink ) {
			sg_cachepress_purge_cache( $permalink );
		}
	}

	// WP Super Cache: wp_cache_post_change( $post_id ) — checked wp-cache-phase2.php.
	// Plugin developer docs instruct setting $super_cache_enabled before the call so
	// supercached files are rebuilt, not just wp-cache files.
	if ( function_exists( 'wp_cache_post_change' ) ) {
		$GLOBALS['super_cache_enabled'] = 1;
		wp_cache_post_change( $product_id );
	}

	// WP Rocket: rocket_clean_post( $post_id, $post = null ) — checked inc/common/purge.php.
	if ( function_exists( 'rocket_clean_post' ) ) {
		rocket_clean_post( $product_id );
	}

	// W3 Total Cache: w3tc_flush_post( $post_id, $force = false, $extras = null ) —
	// checked w3-total-cache-api.php; older releases ( $post_id, $extras ), ID-only is safe on both.
	if ( function_exists( 'w3tc_flush_post' ) ) {
		w3tc_flush_post( $product_id );
	}

	// LiteSpeed Cache: documented API action, parameter is the post ID
	// (docs.litespeedtech.com/lscache/lscwp/api — "Purge a single post by ID").
	if ( has_action( 'litespeed_purge_post' ) ) {
		do_action( 'litespeed_purge_post', $product_id );
	}
}

/**
 * Hook name for the deferred published-injection event.
 *
 * uninstall.php repeats this literal because the plugin is not loaded there.
 *
 * @return string
 */
function vouchbase_review_published_event_hook() {
	return 'vouchbase_injected_review_published_deferred';
}

/**
 * Schedule one deferred event after a review was injected already approved.
 *
 * The only argument is the product id, so two reviews on one product share one event.
 *
 * @param int $product_id Product post ID.
 */
function vouchbase_schedule_injected_review_published( $product_id ) {
	$product_id = absint( $product_id );
	if ( $product_id < 1 ) {
		return;
	}

	$hook = vouchbase_review_published_event_hook();
	if ( false === wp_next_scheduled( $hook, array( $product_id ) ) ) {
		wp_schedule_single_event( time(), $hook, array( $product_id ) );
	}
}

/**
 * Callback for the deferred published-injection event.
 *
 * @param int $product_id Product post ID.
 */
function vouchbase_handle_injected_review_published( $product_id ) {
	$product_id = absint( $product_id );
	if ( $product_id < 1 || 'product' !== get_post_type( $product_id ) ) {
		return;
	}

	/**
	 * Fires once, shortly after a Vouchbase review was injected already approved
	 * on this product. It does not fire for a review held for moderation
	 * (approving it goes through WordPress's own comment events) and it is
	 * never fired inside the injection's response.
	 *
	 * @param int $product_id Product post ID.
	 */
	do_action( 'vouchbase_injected_review_published', $product_id );
}

/**
 * Ask the official Cloudflare plugin to purge one product.
 *
 * The official Cloudflare plugin (read at 4.14.5) purges a post's URLs on
 * comment_post and transition_comment_status, which wp_insert_comment fires
 * neither of. This calls that plugin's own purge for the product. No
 * Cloudflare credentials of ours.
 *
 * @param int $product_id Product post ID.
 */
function vouchbase_purge_cloudflare_for_product( $product_id ) {
	global $cloudflareHooks; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- another plugin's variable, read only.

	if ( ! is_object( $cloudflareHooks )
		|| ! is_callable( array( $cloudflareHooks, 'purgeCacheByRelevantURLs' ) ) ) {
		return;
	}

	try {
		$cloudflareHooks->purgeCacheByRelevantURLs( $product_id );
	} catch ( \Throwable $e ) {
		return;
	}
}
