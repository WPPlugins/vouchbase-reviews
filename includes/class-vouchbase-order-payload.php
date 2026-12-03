<?php
/**
 * Build outbound order webhook payloads matching apps/web contract.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps wc_get_order() data to the /api/webhooks/woocommerce JSON shape.
 */
class Vouchbase_Order_Payload {

	/**
	 * Build the webhook payload from a live order read.
	 *
	 * @param WC_Order    $order           WooCommerce order.
	 * @param string|null $previous_status Status before the transition that triggered
	 *                                     this report (hook-time $old_status, carried
	 *                                     through retries via order meta), or null when
	 *                                     unknown. 0.9.5 (S162, D-C9).
	 * @return array<string, mixed>|null Null when required fields are missing.
	 */
	public function build( $order, $previous_status = null ) {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$customer_email = trim( (string) $order->get_billing_email() );
		if ( '' === $customer_email ) {
			return null;
		}

		$customer_name  = trim( (string) $order->get_billing_first_name() );
		$payment_ref    = trim( (string) $order->get_transaction_id() );
		$date_created   = $order->get_date_created();
		$ordered_at     = $date_created ? $date_created->date( 'c' ) : gmdate( 'c' );
		$date_completed = $order->get_date_completed();

		$payload = array(
			'external_order_id' => (string) $order->get_id(),
			'customer_email'    => $customer_email,
			'customer_name'     => '' !== $customer_name ? $customer_name : null,
			'order_total'       => (float) $order->get_total(),
			'currency'          => (string) $order->get_currency(),
			'payment_method'    => $this->nullable_string( $order->get_payment_method() ),
			'payment_reference' => '' !== $payment_ref ? $payment_ref : null,
			'status'            => (string) $order->get_status(),
			'ordered_at'        => $ordered_at,
			'line_items'        => $this->build_line_items( $order ),
			// Verbatim, no case/trim normalisation — the server owns interpretation
			// (D14 channel classification keys on this value as WooCommerce wrote it).
			'created_via'       => (string) $order->get_created_via(),
			// WC stamps date_completed at the completed transition, stable across
			// webhook retries — the dispatch proxy for physical-goods stores
			// triggering on completed. gmdate('c') fallback covers processing-trigger
			// stores (first-attempt time; retry drift accepted there — signal, not
			// proof, same honest limit as payment_reference).
			'dispatched_at'     => $date_completed
				? $date_completed->date( 'c' )
				: gmdate( 'c' ),
			'postcode_hash'     => $this->postcode_hash( $order ),
			// 0.9.4 (S127 step 2a): ISO-2 shipping country, billing fallback — the same
			// fallback rule as postcode_hash. Inert server-side until step 2b's
			// route-class branch; stored as a witness column meanwhile.
			'shipping_country'  => $this->shipping_country( $order ),
			// 0.9.5 (S162, D-C9): the status the order left when this report's
			// transition fired. Always sent; null = unknown (retry of a pre-0.9.5
			// cycle). The server treats absent as null (pre-0.9.5 plugin). Live
			// since S177 (29150ce): passed to ingest_order as p_previous_status,
			// which drives the D-C9 regression hold.
			'previous_status'   => $this->nullable_string( $previous_status ),
		);

		return $payload;
	}

	/**
	 * SHA-256 over the normalised shipping postcode (billing fallback).
	 *
	 * The raw postcode never appears in the payload — same philosophy as the
	 * server-side email normalisation (lower + trim family): lowercase, all
	 * whitespace removed, then hashed.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string|null Hex digest, or null when neither postcode exists.
	 */
	private function postcode_hash( $order ) {
		$postcode = (string) preg_replace( '/\s+/', '', (string) $order->get_shipping_postcode() );
		if ( '' === $postcode ) {
			$postcode = (string) preg_replace( '/\s+/', '', (string) $order->get_billing_postcode() );
		}

		if ( '' === $postcode ) {
			return null;
		}

		return hash( 'sha256', strtolower( $postcode ) );
	}

	/**
	 * ISO 3166-1 alpha-2 shipping country (billing fallback), or null.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string|null
	 */
	private function shipping_country( $order ) {
		$country = strtoupper( trim( (string) $order->get_shipping_country() ) );
		if ( '' === $country ) {
			$country = strtoupper( trim( (string) $order->get_billing_country() ) );
		}

		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : null;
	}

	/**
	 * Build line item array from order products.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array<int, array<string, mixed>>
	 */
	private function build_line_items( $order ) {
		$line_items = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			// Parent product ID only: WooCommerce reviews attach to the parent post;
			// variations have no review threads. S34 injection targets this ID — a
			// variation ID would inject into a post whose comments never render.
			$product_id = $item->get_product_id();
			$permalink  = $product ? get_permalink( $product->get_id() ) : '';
			$image_url  = '';
			// 0.9.5 (S162, D-G3): product identifiers at PARENT level (D-G4 v1 rule —
			// the review record and the feed are parent-keyed; a variation's own
			// GTIN is a designed-for extension). Read fresh via wc_get_product() so a
			// variable order's $product (the variation) is never consulted here.
			$parent      = $product_id ? wc_get_product( $product_id ) : false;
			$identifiers = $this->product_identifiers( $parent );

			if ( $product ) {
				$image_id = $product->get_image_id();
				if ( $image_id ) {
					$image_url = (string) wp_get_attachment_image_url( $image_id, 'full' );
				}
			}

			$line_items[] = array(
				'external_product_id' => (string) $product_id,
				// 0.9.7 (D-S211-1): plain text — WP stores titles entity-escaped.
				'product_name'        => vouchbase_decode_text( $item->get_name() ),
				'product_url'         => '' !== $permalink ? $permalink : null,
				'product_image_url'   => '' !== $image_url ? $image_url : null,
				'quantity'            => (int) $item->get_quantity(),
				'gtin'                => $identifiers['gtin'],
				'sku'                 => $identifiers['sku'],
				'brand'               => $identifiers['brand'],
			);
		}

		return $line_items;
	}

	/**
	 * GTIN / SKU / brand for a (parent) product, each null when absent.
	 *
	 * GTIN = WooCommerce core "GTIN, UPC, EAN, or ISBN" field
	 * (WC_Product::get_global_unique_id(), WC 11.0.1 abstract-wc-product.php:279;
	 * core stores it digits/X/hyphen only). Brand = the first term of the core
	 * product_brand taxonomy (class-wc-brands.php reads it the same way); no MPN
	 * (no core field). Product data, not personal data.
	 *
	 * @param WC_Product|false $product Parent product, or false when unresolved.
	 * @return array{gtin: string|null, sku: string|null, brand: string|null}
	 */
	private function product_identifiers( $product ) {
		$out = array(
			'gtin'  => null,
			'sku'   => null,
			'brand' => null,
		);

		if ( ! $product instanceof WC_Product ) {
			return $out;
		}

		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$out['gtin'] = $this->nullable_string( $product->get_global_unique_id() );
		}

		$out['sku'] = $this->nullable_string( $product->get_sku() );

		if ( taxonomy_exists( 'product_brand' ) ) {
			$terms = get_the_terms( $product->get_id(), 'product_brand' );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$first = reset( $terms );
				if ( $first instanceof WP_Term ) {
					// 0.9.7 (D-S211-1): term names are stored escaped too.
					$out['brand'] = $this->nullable_string( vouchbase_decode_text( $first->name ) );
				}
			}
		}

		return $out;
	}

	/**
	 * Normalize empty strings to null for optional text fields.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private function nullable_string( $value ) {
		$value = trim( (string) $value );
		return '' !== $value ? $value : null;
	}
}
