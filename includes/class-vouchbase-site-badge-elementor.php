<?php
/**
 * Elementor widget for the site badge (0.9.16, S641, D-BA-2).
 *
 * Loaded only from elementor/widgets/register. A thin caller of
 * Vouchbase_Site_Badge::render() - the controls are the shortcode attributes.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Elementor panel widget "Vouchbase site badge".
 */
class Vouchbase_Site_Badge_Elementor_Widget extends \Elementor\Widget_Base {

	/**
	 * Widget name.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'vouchbase_site_badge';
	}

	/**
	 * Widget title.
	 *
	 * @return string
	 */
	public function get_title() {
		return esc_html__( 'Vouchbase site badge', 'vouchbase-reviews' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-rating';
	}

	/**
	 * Panel category.
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Panel search words.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'vouchbase', 'badge', 'reviews' );
	}

	/**
	 * Controls mirror the shortcode attributes and their defaults.
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_badge',
			array(
				'label' => esc_html__( 'Badge', 'vouchbase-reviews' ),
			)
		);

		$this->add_control(
			'shape',
			array(
				'label'   => esc_html__( 'Shape', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'compact',
				'options' => array(
					'compact' => esc_html__( 'Compact - score and count on one line', 'vouchbase-reviews' ),
					'inline'  => esc_html__( 'Inline - score only, for header rows', 'vouchbase-reviews' ),
					'square'  => esc_html__( 'Square - score, V row and count', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'theme',
			array(
				'label'   => esc_html__( 'Theme', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'light',
				'options' => array(
					'light' => esc_html__( 'Light', 'vouchbase-reviews' ),
					'dark'  => esc_html__( 'Dark', 'vouchbase-reviews' ),
					'mono'  => esc_html__( 'Mono', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'count',
			array(
				'label'   => esc_html__( 'Review count', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '',
				'options' => array(
					''  => esc_html__( 'Shape default', 'vouchbase-reviews' ),
					'1' => esc_html__( 'Show', 'vouchbase-reviews' ),
					'0' => esc_html__( 'Hide', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'bg',
			array(
				'label'   => esc_html__( 'Background', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'theme',
				'options' => array(
					'theme' => esc_html__( 'Filled', 'vouchbase-reviews' ),
					'none'  => esc_html__( 'Transparent', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'border',
			array(
				'label'   => esc_html__( 'Border', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'theme',
				'options' => array(
					'theme'  => esc_html__( 'Default', 'vouchbase-reviews' ),
					'none'   => esc_html__( 'None', 'vouchbase-reviews' ),
					'accent' => esc_html__( 'Your accent (confirmed brand kit)', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'r',
			array(
				'label'   => esc_html__( 'Corners', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => '6',
				'options' => array(
					'0'    => esc_html__( 'Square', 'vouchbase-reviews' ),
					'6'    => esc_html__( 'Rounded', 'vouchbase-reviews' ),
					'12'   => esc_html__( 'Rounder', 'vouchbase-reviews' ),
					'pill' => esc_html__( 'Pill (not for the square shape)', 'vouchbase-reviews' ),
				),
			)
		);

		$this->add_control(
			'size',
			array(
				'label'       => esc_html__( 'Size', 'vouchbase-reviews' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'description' => esc_html__( 'Blank uses the shape default. A number is the height in px, or the width for the square shape.', 'vouchbase-reviews' ),
			)
		);

		$this->add_control(
			'target',
			array(
				'label'   => esc_html__( 'Link', 'vouchbase-reviews' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'same',
				'options' => array(
					'same' => esc_html__( 'Same tab', 'vouchbase-reviews' ),
					'new'  => esc_html__( 'Opens a new tab', 'vouchbase-reviews' ),
				),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front end and the editor preview. Empty when nothing renders.
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$html = Vouchbase_Site_Badge::render( Vouchbase_Site_Badge::parse_options( $settings ), 'elementor' );
		if ( '' === $html ) {
			return;
		}

		echo '<div class="vouchbase-site-badge vouchbase-site-badge--elementor">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
