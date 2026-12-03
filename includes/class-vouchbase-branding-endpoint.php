<?php
/**
 * Merchant branding-kit REST endpoints (D-B inbound).
 *
 * Detection metadata and logo bytes only — never a render path.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers POST /wp-json/vouchbase/v1/branding and /branding-logo.
 */
class Vouchbase_Branding_Endpoint {

	const MAX_LOGO_BYTES = 5242880;

	/**
	 * Register REST routes.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register the branding routes.
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/branding',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_branding' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);

		register_rest_route(
			'vouchbase/v1',
			'/branding-logo',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_branding_logo' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Detection metadata only — no file bytes.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_branding( WP_REST_Request $request ) {
		$detected = $this->detect_logo();
		if ( 'none' === $detected['source'] ) {
			return new WP_REST_Response(
				array(
					'source' => 'none',
				),
				200
			);
		}

		// Primary: a missing or unreadable file stays a loud 500 (unchanged).
		$primary = $this->describe_attachment( $detected['attachment_id'] );
		if ( is_wp_error( $primary ) ) {
			return $primary;
		}

		return new WP_REST_Response(
			array(
				'source'        => $detected['source'],
				'attachment_id' => $primary['attachment_id'],
				'url'           => $primary['url'],
				'width'         => $primary['width'],
				'height'        => $primary['height'],
				'mime'          => $primary['mime'],
				'hash'          => $primary['hash'],
				// 0.9.7 (D-S211-1): blogname is stored escaped; send plain text.
				'site_name'     => vouchbase_decode_text( get_bloginfo( 'name' ) ),
				// 0.9.7 (D-S211-4): both candidate assets, additive. The primary's
				// entry repeats the fields above; the other entry degrades to null
				// on any failure and never turns a working primary into an error.
				'assets'        => array(
					'custom_logo' => 'customizer' === $detected['source']
						? $primary
						: $this->describe_attachment_or_null( absint( get_theme_mod( 'custom_logo' ) ) ),
					'site_icon'   => 'site_icon' === $detected['source']
						? $primary
						: $this->describe_attachment_or_null( absint( get_option( 'site_icon' ) ) ),
				),
			),
			200
		);
	}

	/**
	 * Primary-asset field set for one attachment, or the loud missing-file error.
	 *
	 * Checks run in the 0.9.6 order: readable file, md5, full-size image src, mime.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{attachment_id: int, url: string, width: int, height: int, mime: string, hash: string}|WP_Error
	 */
	private function describe_attachment( $attachment_id ) {
		$file = $this->attached_file_or_error( $attachment_id );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$hash = md5_file( $file );
		if ( ! is_string( $hash ) || '' === $hash ) {
			return $this->file_missing_error();
		}

		$image = wp_get_attachment_image_src( $attachment_id, 'full' );
		if ( ! is_array( $image ) || empty( $image[0] ) ) {
			return $this->file_missing_error();
		}

		$mime = get_post_mime_type( $attachment_id );
		if ( ! is_string( $mime ) || '' === $mime ) {
			return $this->file_missing_error();
		}

		return array(
			'attachment_id' => (int) $attachment_id,
			'url'           => (string) $image[0],
			'width'         => (int) $image[1],
			'height'        => (int) $image[2],
			'mime'          => $mime,
			'hash'          => $hash,
		);
	}

	/**
	 * Non-primary asset: the same field set, or null on any failure.
	 *
	 * @param int $attachment_id Attachment ID (0 = not set).
	 * @return array<string, mixed>|null
	 */
	private function describe_attachment_or_null( $attachment_id ) {
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$described = $this->describe_attachment( $attachment_id );
		return is_wp_error( $described ) ? null : $described;
	}

	/**
	 * Logo file bytes (base64). Fail loud above 5 MB — never truncate.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_branding_logo( WP_REST_Request $request ) {
		$detected = $this->logo_for_asset( $request );
		if ( is_wp_error( $detected ) ) {
			return $detected;
		}
		if ( 'none' === $detected['source'] ) {
			return new WP_REST_Response(
				array(
					'source' => 'none',
				),
				200
			);
		}

		$file = $this->attached_file_or_error( $detected['attachment_id'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$size_bytes = filesize( $file );
		if ( false === $size_bytes ) {
			return $this->file_missing_error();
		}

		if ( (int) $size_bytes > self::MAX_LOGO_BYTES ) {
			return new WP_Error(
				'vouchbase_branding_file_too_large',
				__( 'Branding logo file exceeds 5 MB.', 'vouchbase-reviews' ),
				array(
					'status' => 413,
					'error'  => 'file_too_large',
					'detail' => __( 'Logo ingest refuses files larger than 5 MB; the file was not truncated.', 'vouchbase-reviews' ),
				)
			);
		}

		$hash = md5_file( $file );
		if ( ! is_string( $hash ) || '' === $hash ) {
			return $this->file_missing_error();
		}

		$contents = file_get_contents( $file );
		if ( false === $contents ) {
			return $this->file_missing_error();
		}

		$mime = get_post_mime_type( $detected['attachment_id'] );
		if ( ! is_string( $mime ) || '' === $mime ) {
			return $this->file_missing_error();
		}

		return new WP_REST_Response(
			array(
				'source'        => $detected['source'],
				'attachment_id' => $detected['attachment_id'],
				'mime'          => $mime,
				'filename'      => basename( $file ),
				'hash'          => $hash,
				'size_bytes'    => (int) $size_bytes,
				'file_base64'   => base64_encode( $contents ),
			),
			200
		);
	}

	/**
	 * Which logo this request wants.
	 *
	 * No asset, an empty body, or {} keeps detect_logo() (custom logo, then
	 * site icon). custom_logo and site_icon do not fall through. Any other
	 * asset value is HTTP 400 invalid_asset.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array{source: string, attachment_id?: int}|WP_Error
	 */
	private function logo_for_asset( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) || ! array_key_exists( 'asset', $params ) ) {
			return $this->detect_logo();
		}

		$asset = $params['asset'];
		if ( null === $asset || '' === $asset ) {
			return $this->detect_logo();
		}

		if ( 'custom_logo' === $asset ) {
			$custom_logo = absint( get_theme_mod( 'custom_logo' ) );
			if ( $custom_logo > 0 ) {
				return array(
					'source'        => 'customizer',
					'attachment_id' => $custom_logo,
				);
			}

			return array(
				'source' => 'none',
			);
		}

		if ( 'site_icon' === $asset ) {
			$site_icon = absint( get_option( 'site_icon' ) );
			if ( $site_icon > 0 ) {
				return array(
					'source'        => 'site_icon',
					'attachment_id' => $site_icon,
				);
			}

			return array(
				'source' => 'none',
			);
		}

		return new WP_Error(
			'vouchbase_invalid_asset',
			__( 'Branding asset is not recognised.', 'vouchbase-reviews' ),
			array(
				'status' => 400,
				'error'  => 'invalid_asset',
			)
		);
	}

	/**
	 * custom_logo first; site_icon fallback; else none.
	 *
	 * @return array{source: string, attachment_id?: int}
	 */
	private function detect_logo() {
		$custom_logo = absint( get_theme_mod( 'custom_logo' ) );
		if ( $custom_logo > 0 ) {
			return array(
				'source'        => 'customizer',
				'attachment_id' => $custom_logo,
			);
		}

		$site_icon = absint( get_option( 'site_icon' ) );
		if ( $site_icon > 0 ) {
			return array(
				'source'        => 'site_icon',
				'attachment_id' => $site_icon,
			);
		}

		return array(
			'source' => 'none',
		);
	}

	/**
	 * Resolve the on-disk attachment path, or fail loud.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|WP_Error
	 */
	private function attached_file_or_error( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! is_string( $file ) || '' === $file || ! is_readable( $file ) ) {
			return $this->file_missing_error();
		}

		return $file;
	}

	/**
	 * Missing-file error — loud, never a silent none.
	 *
	 * @return WP_Error
	 */
	private function file_missing_error() {
		return new WP_Error(
			'vouchbase_branding_file_missing',
			__( 'Branding logo file is missing on disk.', 'vouchbase-reviews' ),
			array(
				'status' => 500,
				'error'  => 'file_missing',
				'detail' => __( 'The selected logo attachment has no readable file on disk.', 'vouchbase-reviews' ),
			)
		);
	}
}
