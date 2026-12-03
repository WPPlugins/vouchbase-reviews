<?php
/**
 * Aggregate site badge (0.9.8, Plugin_0_9_8_decision_package v0.1, D-S234-1..6).
 *
 * One class, four halves:
 *  - snapshot transport: the server's `badge` snapshot {slug|null, store_name,
 *    site_url, placements, snapshot_at} arrives on the connection test (ping
 *    response), on the verify handshake (challenge body) and on push-on-save
 *    (POST /wp-json/vouchbase/v1/badge) and is stored as the
 *    vouchbase_site_badge option (D-S234-2). No slug = nothing renders,
 *    anywhere, structurally.
 *  - builder: build_html() is a field-for-field port of apps/web/src/lib/
 *    badge.ts badgeSnippet() + badgeImageUrl() (D-S234-1; byte-parity pinned
 *    by the S237 fixture). The badge itself is the hosted SVG image at
 *    {site_url}/badge/{slug}.svg - zero network calls at render, zero writes.
 *  - placement tools: [vouchbase_badge] shortcode, the vouchbase/site-badge
 *    block (dynamic, ServerSideRender in the editor) and the classic widget
 *    (class-vouchbase-site-badge-widget.php) - all thin callers of build_html
 *    (D-S234-3).
 *  - placement switches: dashboard-canonical (D-S234-5) - product (three
 *    positions), shop, cart, checkout, read from the snapshot. Hook strings
 *    witnessed on the installed WooCommerce 11.0.1 at S237 (S36 rule).
 *
 * The option set mirrors badge options v0.2 1:1 (D-S234-4); unknown values
 * fall back silently to the defaults, as the image route does (J4 parity).
 * The per-review Vouchbase_Badge class is untouched (D-S234-10).
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site badge: snapshot store, HTML builder, hooks, shortcode, block, push route.
 */
class Vouchbase_Site_Badge {

	const OPTION_NAME = 'vouchbase_site_badge';

	const SHORTCODE = 'vouchbase_badge';

	const BLOCK_NAME = 'vouchbase/site-badge';

	/**
	 * Deliberate duplication with apps/web/src/lib/badge.ts (BADGE_SHAPES,
	 * BADGE_THEMES, BADGE_BACKGROUNDS, BADGE_BORDERS, BADGE_RADII, the height
	 * constants and BADGE_SIZE_PRESETS) and lib/badge-placements.ts (surfaces,
	 * product positions). Keep in sync.
	 */
	const SHAPES  = array( 'compact', 'inline', 'square' );
	const THEMES  = array( 'light', 'dark', 'mono' );
	const BGS     = array( 'theme', 'none' );
	const BORDERS = array( 'theme', 'none', 'accent' );

	const SURFACES  = array( 'product', 'shop', 'cart', 'checkout' );
	const POSITIONS = array( 'summary_after_price', 'summary_after_cart', 'after_summary' );

	const DEFAULT_POSITION = 'summary_after_cart';

	/**
	 * Product ids whose badge was already echoed this request (S641, D-BA-1).
	 *
	 * @var array<int, bool>
	 */
	private static $echoed_products = array();

	/**
	 * A product badge was echoed this request without a product id.
	 *
	 * @var bool
	 */
	private static $echoed_product_without_id = false;

	const COMPACT_HEIGHT         = 36;
	const INLINE_HEIGHT          = 32;
	const INLINE_COUNT_HEIGHT    = 44;
	const SQUARE_HEIGHT          = 132;
	const SQUARE_NO_COUNT_HEIGHT = 112;

	const MAX_STORE_NAME = 120;

	/**
	 * Size presets in the shape's own measure (height for compact/inline,
	 * width for square), with the clamp range.
	 *
	 * @return array<string, array<string, int|string>>
	 */
	public static function size_presets() {
		return array(
			'compact' => array( 'measure' => 'height', 's' => 28, 'm' => 36, 'l' => 48, 'min' => 24, 'max' => 108 ),
			'inline'  => array( 'measure' => 'height', 's' => 24, 'm' => 32, 'l' => 40, 'min' => 20, 'max' => 96 ),
			'square'  => array( 'measure' => 'width', 's' => 96, 'm' => 120, 'l' => 160, 'min' => 80, 'max' => 360 ),
		);
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_shortcode( self::SHORTCODE, array( $this, 'render_shortcode' ) );

		// D-S234-5 placement switches. All callbacks read the snapshot and
		// return early when their switch is off - hook cost is one option read
		// (autoloaded) per page.
		// Witnessed WC 11.0.1 wc-template-hooks.php: price @10, excerpt @20,
		// add-to-cart @30, meta @40; after_single_product_summary tabs @10.
		// 0.9.16 (S642, D-RF-1): on a block theme WooCommerce runs every
		// woocommerce_single_product_summary callback before the excerpt and
		// add-to-cart blocks. @35 would echo first and the form hook would
		// then be skipped, so @35 steps aside when the product will render
		// an add-to-cart form and the form hook places the badge under it.
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_after_price' ), 15 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_product_after_cart' ), 35 );
		// 0.9.16 (S641, D-BA-1): the same "after add to cart" position, on the
		// form hook page builders fire when they replace the summary. On a
		// block theme this is also where the badge sits when @35 steps aside.
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'render_product_after_cart_form' ), 10 );
		add_action( 'woocommerce_after_single_product_summary', array( $this, 'render_product_after_summary' ), 5 );
		// Witnessed: notices @10, result count @20, ordering @30.
		add_action( 'woocommerce_before_shop_loop', array( $this, 'render_shop' ), 15 );
		// Witnessed: pay buttons @10, proceed button @20.
		add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_cart' ), 25 );
		// Witnessed: templates/checkout/payment.php after the place-order button.
		add_action( 'woocommerce_review_order_after_submit', array( $this, 'render_checkout' ), 10 );
		// Block cart / checkout: static-save inner blocks (WC 11.0.1 src/Blocks/
		// BlockTypes/ProceedToCheckoutBlock.php, CheckoutActionsBlock.php) - the
		// badge is appended to their saved markup.
		add_filter( 'render_block_woocommerce/proceed-to-checkout-block', array( $this, 'filter_block_cart' ), 10, 2 );
		add_filter( 'render_block_woocommerce/checkout-actions-block', array( $this, 'filter_block_checkout' ), 10, 2 );
	}

	// ------------------------------------------------------------------
	// Snapshot transport
	// ------------------------------------------------------------------

	/**
	 * Register POST /wp-json/vouchbase/v1/badge (push-on-save, D-S234-2).
	 */
	public function register_route() {
		register_rest_route(
			'vouchbase/v1',
			'/badge',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_push' ),
				'permission_callback' => 'vouchbase_validate_inbound_request',
			)
		);
	}

	/**
	 * Push handler: validate the snapshot shape and store it.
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
					'detail' => __( 'site_url must be the Vouchbase host over https.', 'vouchbase-reviews' ),
				)
			);
		}

		self::store_snapshot( $snapshot );

		return new WP_REST_Response(
			array(
				'stored'      => true,
				'slug'        => $snapshot['slug'],
				'placements'  => array_keys( $snapshot['placements'] ),
				'snapshot_at' => $snapshot['snapshot_at'],
			),
			200
		);
	}

	/**
	 * Belt: the verify handshake and the connection test call this with the
	 * raw `badge` value. Anything that is not a valid snapshot is ignored so a
	 * malformed belt never breaks verification.
	 *
	 * @param mixed $raw Value of the badge key.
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
	 * Validate and normalise a snapshot payload. Null when unusable (the only
	 * hard failure is a site_url that is not https on the trusted host - the
	 * counterfeit guard, same family as Vouchbase_Badge::is_valid_verify_url).
	 *
	 * @param array $raw Decoded payload.
	 * @return array|null
	 */
	public static function normalize_snapshot( array $raw ) {
		$site_url = isset( $raw['site_url'] ) && is_string( $raw['site_url'] ) ? trim( $raw['site_url'] ) : '';
		$parsed   = wp_parse_url( $site_url );
		if (
			! is_array( $parsed )
			|| ! isset( $parsed['scheme'] ) || 'https' !== strtolower( (string) $parsed['scheme'] )
			|| ! isset( $parsed['host'] ) || ! in_array( strtolower( (string) $parsed['host'] ), Vouchbase_Http_Config::trusted_hosts(), true )
		) {
			return null;
		}
		$site_url = rtrim( $site_url, '/' );

		$slug = null;
		if ( isset( $raw['slug'] ) && is_string( $raw['slug'] ) && preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/', $raw['slug'] ) ) {
			$slug = $raw['slug'];
		}

		$store_name = '';
		if ( isset( $raw['store_name'] ) && is_string( $raw['store_name'] ) ) {
			$store_name = trim( wp_strip_all_tags( $raw['store_name'] ) );
			$store_name = function_exists( 'mb_substr' )
				? mb_substr( $store_name, 0, self::MAX_STORE_NAME )
				: substr( $store_name, 0, self::MAX_STORE_NAME );
		}

		$snapshot_at = '';
		if ( isset( $raw['snapshot_at'] ) && is_string( $raw['snapshot_at'] ) ) {
			$snapshot_at = sanitize_text_field( $raw['snapshot_at'] );
		}

		return array(
			'slug'        => $slug,
			'store_name'  => $store_name,
			'site_url'    => $site_url,
			'placements'  => self::normalize_placements( isset( $raw['placements'] ) ? $raw['placements'] : null ),
			'snapshot_at' => $snapshot_at,
		);
	}

	/**
	 * Mirror of lib/badge-placements.ts parseBadgePlacements: only the four
	 * surfaces survive, each only when present; anything else -> array().
	 *
	 * @param mixed $raw Placements map.
	 * @return array<string, array>
	 */
	public static function normalize_placements( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( self::SURFACES as $surface ) {
			if ( array_key_exists( $surface, $raw ) && null !== $raw[ $surface ] ) {
				$out[ $surface ] = self::normalize_placement( $surface, $raw[ $surface ] );
			}
		}

		return $out;
	}

	/**
	 * Mirror of parseBadgePlacement: one entry, every field defaulted.
	 *
	 * @param string $surface Surface key.
	 * @param mixed  $raw     Entry.
	 * @return array
	 */
	public static function normalize_placement( $surface, $raw ) {
		$raw     = is_array( $raw ) ? $raw : array();
		$options = isset( $raw['options'] ) && is_array( $raw['options'] ) ? $raw['options'] : array();

		$entry = array(
			'enabled' => isset( $raw['enabled'] ) && ( true === $raw['enabled'] || 1 === $raw['enabled'] || '1' === $raw['enabled'] ),
			'options' => self::parse_options(
				array(
					'shape'  => isset( $options['shape'] ) ? $options['shape'] : null,
					'theme'  => isset( $options['theme'] ) ? $options['theme'] : null,
					'count'  => isset( $options['count'] ) ? $options['count'] : null,
					'bg'     => isset( $options['bg'] ) ? $options['bg'] : null,
					'border' => isset( $options['border'] ) ? $options['border'] : null,
					'r'      => isset( $options['radius'] ) ? $options['radius'] : null,
					'size'   => isset( $raw['size'] ) ? $raw['size'] : null,
					'target' => isset( $raw['target'] ) ? $raw['target'] : null,
				)
			),
		);

		if ( 'product' === $surface ) {
			$position          = isset( $raw['position'] ) && is_string( $raw['position'] ) ? $raw['position'] : '';
			$entry['position'] = in_array( $position, self::POSITIONS, true ) ? $position : self::DEFAULT_POSITION;
		}

		return $entry;
	}

	/**
	 * Persist the snapshot (autoload yes - read once per page).
	 *
	 * @param array $snapshot Normalised snapshot.
	 */
	private static function store_snapshot( array $snapshot ) {
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			add_option( self::OPTION_NAME, $snapshot, '', 'yes' );
			return;
		}

		update_option( self::OPTION_NAME, $snapshot, 'yes' );
	}

	/**
	 * Stored snapshot or null when none has arrived yet (a new plugin on an
	 * old server renders nothing).
	 *
	 * @return array|null
	 */
	public static function get_snapshot() {
		$stored = get_option( self::OPTION_NAME, null );
		if ( ! is_array( $stored ) || ! array_key_exists( 'slug', $stored ) || empty( $stored['site_url'] ) ) {
			return null;
		}

		return $stored;
	}

	/**
	 * Whether anything can render at all: a stored snapshot with a slug.
	 *
	 * @return bool
	 */
	public static function is_renderable() {
		$snapshot = self::get_snapshot();
		return null !== $snapshot && is_string( $snapshot['slug'] ) && '' !== $snapshot['slug'];
	}

	// ------------------------------------------------------------------
	// Options and the builder (port of badge.ts)
	// ------------------------------------------------------------------

	/**
	 * Parse a loose attribute set (shortcode atts, block attributes, widget
	 * instance, placement entry) into the normalised option array. Names are
	 * the image-URL parameter names so a merchant can read them off the
	 * dashboard snippet. Unknown values fall back silently.
	 *
	 * @param array $atts Raw attributes.
	 * @return array{shape:string,theme:string,count:bool|null,bg:string,border:string,radius:int|string,size:int|null,target:string}
	 */
	public static function parse_options( array $atts ) {
		$shape  = isset( $atts['shape'] ) && is_string( $atts['shape'] ) && in_array( $atts['shape'], self::SHAPES, true ) ? $atts['shape'] : 'compact';
		$theme  = isset( $atts['theme'] ) && is_string( $atts['theme'] ) && in_array( $atts['theme'], self::THEMES, true ) ? $atts['theme'] : 'light';
		$bg     = isset( $atts['bg'] ) && 'none' === $atts['bg'] ? 'none' : 'theme';
		$border = 'theme';
		if ( isset( $atts['border'] ) ) {
			if ( 'none' === $atts['border'] || '0' === $atts['border'] || 0 === $atts['border'] ) {
				$border = 'none';
			} elseif ( 'accent' === $atts['border'] ) {
				$border = 'accent';
			}
		}

		$count = null;
		if ( isset( $atts['count'] ) ) {
			if ( true === $atts['count'] || 1 === $atts['count'] || '1' === $atts['count'] ) {
				$count = true;
			} elseif ( false === $atts['count'] || 0 === $atts['count'] || '0' === $atts['count'] ) {
				$count = false;
			}
		}

		$radius = 6;
		if ( isset( $atts['r'] ) ) {
			$r = $atts['r'];
			if ( 'pill' === $r ) {
				$radius = 'pill';
			} elseif ( is_numeric( $r ) && in_array( (int) $r, array( 0, 12 ), true ) ) {
				$radius = (int) $r;
			}
		}
		if ( 'square' === $shape && 'pill' === $radius ) {
			$radius = 6;
		}

		$size = null;
		if ( isset( $atts['size'] ) && is_numeric( $atts['size'] ) ) {
			$size = self::clamp_size( $shape, (float) $atts['size'] );
		}

		// D-S240-1: same tab unless the merchant asks for a new one.
		$target = isset( $atts['target'] ) && 'new' === $atts['target'] ? 'new' : 'same';

		return array(
			'shape'  => $shape,
			'theme'  => $theme,
			'count'  => $count,
			'bg'     => $bg,
			'border' => $border,
			'radius' => $radius,
			'size'   => $size,
			'target' => $target,
		);
	}

	/**
	 * clampBadgeSize(): rounded, within the preset range.
	 *
	 * @param string $shape Shape.
	 * @param float  $px    Requested size.
	 * @return int
	 */
	public static function clamp_size( $shape, $px ) {
		$presets = self::size_presets();
		$preset  = $presets[ $shape ];
		if ( ! is_finite( $px ) ) {
			return (int) $preset['m'];
		}

		return (int) round( max( (float) $preset['min'], min( (float) $preset['max'], $px ) ) );
	}

	/**
	 * badgeHeight(): the intrinsic height the snippet reserves.
	 *
	 * @param string    $shape Shape.
	 * @param bool|null $count Count flag.
	 * @return int
	 */
	public static function badge_height( $shape, $count ) {
		if ( 'square' === $shape ) {
			return false === $count ? self::SQUARE_NO_COUNT_HEIGHT : self::SQUARE_HEIGHT;
		}
		if ( 'inline' === $shape ) {
			return true === $count ? self::INLINE_COUNT_HEIGHT : self::INLINE_HEIGHT;
		}

		return self::COMPACT_HEIGHT;
	}

	/**
	 * escapeXml() from badge.ts - the same five replacements in the same
	 * order (htmlspecialchars would emit &#039; for the apostrophe, which
	 * breaks byte parity).
	 *
	 * @param string $value Raw.
	 * @return string
	 */
	public static function escape_xml( $value ) {
		return str_replace(
			array( '&', '<', '>', '"', "'" ),
			array( '&amp;', '&lt;', '&gt;', '&quot;', '&#39;' ),
			(string) $value
		);
	}

	/**
	 * badgeImageUrl(): style parameters ride the URL only when they leave the
	 * S230 look, so every existing URL (and its CDN object) stays as pasted.
	 *
	 * @param string $site_url Base URL (no trailing slash).
	 * @param string $slug     Store slug.
	 * @param array  $options  Parsed options.
	 * @return string
	 */
	public static function image_url( $site_url, $slug, array $options ) {
		$base   = rtrim( $site_url, '/' );
		$count  = null === $options['count'] ? '' : '&count=' . ( $options['count'] ? '1' : '0' );
		$bg     = 'none' === $options['bg'] ? '&bg=none' : '';
		$border = 'none' === $options['border'] ? '&border=0' : ( 'accent' === $options['border'] ? '&border=accent' : '' );
		$radius = 6 === $options['radius'] ? '' : '&r=' . $options['radius'];

		return $base . '/badge/' . rawurlencode( $slug ) . '.svg?shape=' . $options['shape'] . '&theme=' . $options['theme'] . $count . $bg . $border . $radius;
	}

	/**
	 * badgeSnippet(): the <a><img> embed. Byte-identical to the dashboard
	 * snippet for the same inputs (P-i). No loading attribute (D-S235-1).
	 *
	 * @param array $snapshot Stored snapshot (slug, store_name, site_url).
	 * @param array $options  Parsed options (parse_options()).
	 * @return string '' when the snapshot has no slug.
	 */
	public static function build_html( $snapshot, array $options ) {
		if ( ! is_array( $snapshot ) || empty( $snapshot['slug'] ) || ! is_string( $snapshot['slug'] ) || empty( $snapshot['site_url'] ) ) {
			return '';
		}

		$base = rtrim( (string) $snapshot['site_url'], '/' );
		$slug = $snapshot['slug'];
		$name = isset( $snapshot['store_name'] ) ? (string) $snapshot['store_name'] : '';

		$href = $base . '/reviews/' . rawurlencode( $slug );
		$src  = self::image_url( $base, $slug, $options );
		$alt  = $name . ' reviews - verified by Vouchbase';

		$presets = self::size_presets();
		$preset  = $presets[ $options['shape'] ];
		$size    = null === $options['size'] ? (int) $preset['m'] : (int) $options['size'];
		$scale   = $size / (float) $preset['m'];
		$height  = (int) round( self::badge_height( $options['shape'], $options['count'] ) * $scale );

		if ( 'width' === $preset['measure'] ) {
			$dimension = 'width="' . $size . '" height="' . $height . '"';
			$style     = 'width:' . $size . 'px;height:auto;max-width:none;vertical-align:middle;border:0';
		} else {
			$dimension = 'height="' . $height . '"';
			$style     = 'height:' . $height . 'px;width:auto;max-width:none;vertical-align:middle;border:0';
		}

		$target = 'new' === $options['target'] ? ' target="_blank"' : '';

		return '<a href="' . self::escape_xml( $href ) . '"' . $target . ' rel="noopener nofollow"><img src="' . self::escape_xml( $src ) . '" alt="' . self::escape_xml( $alt ) . '" ' . $dimension . ' decoding="async" style="' . $style . '"></a>';
	}

	/**
	 * Allowlist for the echoed snippet.
	 *
	 * @return array
	 */
	private static function kses_allowlist() {
		return array(
			'a'   => array(
				'href'   => array(),
				'target' => array(),
				'rel'    => array(),
			),
			'img' => array(
				'src'      => array(),
				'alt'      => array(),
				'width'    => array(),
				'height'   => array(),
				'decoding' => array(),
				'style'    => array(),
			),
		);
	}

	/**
	 * Build + filter + sanitise for one context. '' when nothing renders.
	 *
	 * @param array  $options Parsed options.
	 * @param string $context block|shortcode|widget|elementor|product|shop|cart|checkout.
	 * @return string
	 */
	public static function render( array $options, $context ) {
		$snapshot = self::get_snapshot();
		if ( null === $snapshot ) {
			return '';
		}

		$html = self::build_html( $snapshot, $options );
		if ( '' === $html ) {
			return '';
		}

		/**
		 * Filter the site badge HTML before output.
		 *
		 * Filtered output is sanitised with wp_kses (a/img allowlist). Return
		 * '' to suppress the badge in a context.
		 *
		 * @param string $html    The <a><img> snippet.
		 * @param array  $options Parsed options.
		 * @param string $context Where it renders: block, shortcode, widget, elementor, product, shop, cart or checkout.
		 */
		$html = (string) apply_filters( 'vouchbase_site_badge_html', $html, $options, $context );
		if ( '' === $html ) {
			return '';
		}

		return wp_kses( $html, self::kses_allowlist() );
	}

	// ------------------------------------------------------------------
	// Shortcode
	// ------------------------------------------------------------------

	/**
	 * [vouchbase_badge shape="inline" theme="dark" count="1" bg="none"
	 * border="accent" r="pill" size="40" target="new"] - every attribute
	 * optional.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$atts = is_array( $atts ) ? $atts : array();
		$html = self::render( self::parse_options( $atts ), 'shortcode' );
		if ( '' === $html ) {
			return '';
		}

		// Block-level wrapper: a bare <a> is inline and escapes a block theme's
		// constrained content column (witnessed Twenty Twenty-Five, S237).
		return '<div class="vouchbase-site-badge vouchbase-site-badge--shortcode">' . $html . '</div>';
	}

	// ------------------------------------------------------------------
	// Block (dynamic; edit.js uses ServerSideRender so the editor preview IS
	// the live badge from this builder - no second renderer)
	// ------------------------------------------------------------------

	/**
	 * Register vouchbase/site-badge from blocks/site-badge/block.json.
	 */
	public function register_block() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		register_block_type(
			VOUCHBASE_REVIEWS_PATH . 'blocks/site-badge',
			array(
				'render_callback' => array( $this, 'render_block' ),
			)
		);
	}

	/**
	 * Block render callback. In the editor (block-renderer REST request) a
	 * store without a snapshot gets a placeholder; on the front end it gets
	 * nothing.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		$options    = self::parse_options(
			array(
				'shape'  => isset( $attributes['shape'] ) ? $attributes['shape'] : null,
				'theme'  => isset( $attributes['theme'] ) ? $attributes['theme'] : null,
				'count'  => isset( $attributes['count'] ) ? $attributes['count'] : null,
				'bg'     => isset( $attributes['bg'] ) ? $attributes['bg'] : null,
				'border' => isset( $attributes['border'] ) ? $attributes['border'] : null,
				'r'      => isset( $attributes['r'] ) ? $attributes['r'] : null,
				'size'   => isset( $attributes['size'] ) ? $attributes['size'] : null,
				'target' => isset( $attributes['target'] ) ? $attributes['target'] : null,
			)
		);

		$html = self::render( $options, 'block' );
		if ( '' !== $html ) {
			$align   = isset( $attributes['align'] ) && in_array( $attributes['align'], array( 'left', 'center', 'right' ), true )
				? 'has-text-align-' . $attributes['align']
				: '';
			$wrapper = function_exists( 'get_block_wrapper_attributes' )
				? get_block_wrapper_attributes( array( 'class' => $align ) )
				: 'class="wp-block-vouchbase-site-badge ' . esc_attr( $align ) . '"';
			return '<div ' . $wrapper . '>' . $html . '</div>';
		}

		if ( self::is_editor_preview() ) {
			$wrapper = function_exists( 'get_block_wrapper_attributes' )
				? get_block_wrapper_attributes( array( 'class' => 'vouchbase-site-badge-placeholder' ) )
				: 'class="wp-block-vouchbase-site-badge vouchbase-site-badge-placeholder"';
			return '<div ' . $wrapper . ' style="padding:12px;border:1px dashed #c3c4c7;color:#50575e;font-size:13px">'
				. esc_html__( 'Connect this store to Vouchbase to show your site badge: Settings > Vouchbase > Test Connection.', 'vouchbase-reviews' )
				. '</div>';
		}

		return '';
	}

	/**
	 * True inside the block editor's server-side render request.
	 *
	 * @return bool
	 */
	private static function is_editor_preview() {
		return defined( 'REST_REQUEST' ) && REST_REQUEST && is_user_logged_in() && current_user_can( 'edit_posts' );
	}

	// ------------------------------------------------------------------
	// Placement switches (D-S234-5)
	// ------------------------------------------------------------------

	/**
	 * The entry for a surface when its switch is on, else null.
	 *
	 * @param string $surface Surface key.
	 * @return array|null
	 */
	private static function enabled_placement( $surface ) {
		$snapshot = self::get_snapshot();
		if ( null === $snapshot || empty( $snapshot['slug'] ) || ! isset( $snapshot['placements'][ $surface ] ) ) {
			return null;
		}

		$entry = $snapshot['placements'][ $surface ];
		return is_array( $entry ) && ! empty( $entry['enabled'] ) ? $entry : null;
	}

	/**
	 * HTML for a surface, wrapped, or ''.
	 *
	 * @param string $surface Surface key.
	 * @return string
	 */
	private static function placement_html( $surface ) {
		$entry = self::enabled_placement( $surface );
		if ( null === $entry ) {
			return '';
		}

		$html = self::render( $entry['options'], $surface );
		if ( '' === $html ) {
			return '';
		}

		return '<div class="vouchbase-site-badge vouchbase-site-badge--' . esc_attr( $surface ) . '">' . $html . '</div>';
	}

	/**
	 * Product page, one of three positions.
	 *
	 * @param string $position Position key.
	 */
	private static function echo_product( $position ) {
		$entry = self::enabled_placement( 'product' );
		if ( null === $entry || ! isset( $entry['position'] ) || $entry['position'] !== $position ) {
			return;
		}

		$product_id = self::current_product_id();
		if ( $product_id > 0 ) {
			if ( isset( self::$echoed_products[ $product_id ] ) ) {
				return;
			}
		} elseif ( self::$echoed_product_without_id ) {
			return;
		}

		$html = self::placement_html( 'product' );
		if ( '' === $html ) {
			return;
		}

		if ( $product_id > 0 ) {
			self::$echoed_products[ $product_id ] = true;
		} else {
			self::$echoed_product_without_id = true;
		}

		// Already allowlisted by render(); the wrapper is ours.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The product in scope, or 0.
	 *
	 * @return int
	 */
	private static function current_product_id() {
		global $product;

		if ( is_object( $product ) && is_callable( array( $product, 'get_id' ) ) ) {
			return (int) $product->get_id();
		}

		return 0;
	}

	/** Product: after the price (woocommerce_single_product_summary @15). */
	public function render_product_after_price() {
		self::echo_product( 'summary_after_price' );
	}

	/**
	 * Product: after add to cart (woocommerce_single_product_summary @35).
	 *
	 * On a block theme this runs before the Add to Cart Form block, so when
	 * that form will render, leave the badge to woocommerce_after_add_to_cart_form.
	 */
	public function render_product_after_cart() {
		if ( $this->block_theme_form_will_render() ) {
			return;
		}

		self::echo_product( 'summary_after_cart' );
	}

	/**
	 * True on a block theme when the product in scope will render an
	 * add-to-cart form. Any product that is not simple counts. A simple
	 * product counts only when it is purchasable and in stock.
	 *
	 * @return bool
	 */
	private function block_theme_form_will_render() {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() ) {
			return false;
		}

		global $product;

		if ( ! is_object( $product ) || ! is_callable( array( $product, 'is_type' ) ) ) {
			return false;
		}

		if ( ! $product->is_type( 'simple' ) ) {
			return true;
		}

		if ( ! is_callable( array( $product, 'is_purchasable' ) ) || ! is_callable( array( $product, 'is_in_stock' ) ) ) {
			return false;
		}

		return $product->is_purchasable() && $product->is_in_stock();
	}

	/**
	 * Product: after the add-to-cart form. Only the main product on its own
	 * page, so quick views and grids that reuse the form hook stay quiet.
	 */
	public function render_product_after_cart_form() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$queried    = (int) get_queried_object_id();
		$product_id = self::current_product_id();
		if ( $queried <= 0 || $product_id !== $queried ) {
			return;
		}

		self::echo_product( 'summary_after_cart' );
	}

	/** Product: below the summary (woocommerce_after_single_product_summary @5). */
	public function render_product_after_summary() {
		self::echo_product( 'after_summary' );
	}

	/** Shop / category archives, once per page. */
	public function render_shop() {
		echo self::placement_html( 'shop' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** Classic cart, under the proceed-to-checkout button. */
	public function render_cart() {
		echo self::placement_html( 'cart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/** Classic checkout, under the place-order button. */
	public function render_checkout() {
		echo self::placement_html( 'checkout' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Block cart: append to the proceed-to-checkout block markup.
	 *
	 * @param string $content Block output.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function filter_block_cart( $content, $block ) {
		return $content . self::placement_html( 'cart' );
	}

	/**
	 * Block checkout: append to the checkout-actions block markup.
	 *
	 * @param string $content Block output.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function filter_block_checkout( $content, $block ) {
		return $content . self::placement_html( 'checkout' );
	}
}
