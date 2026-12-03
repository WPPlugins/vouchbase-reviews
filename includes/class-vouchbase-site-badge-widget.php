<?php
/**
 * Classic widget for the site badge (0.9.8, D-S234-3).
 *
 * Flatsome and the other classic-widget themes never see the block widget
 * screen; this gives them the same badge with the same option set. A thin
 * caller of Vouchbase_Site_Badge::render() - nothing is computed here.
 *
 * @package VouchbaseReviews
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Appearance > Widgets > "Vouchbase site badge".
 */
class Vouchbase_Site_Badge_Widget extends WP_Widget {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			'vouchbase_site_badge',
			__( 'Vouchbase site badge', 'vouchbase-reviews' ),
			array(
				'description'                 => __( 'Your verified review score, linking to your Vouchbase reviews page.', 'vouchbase-reviews' ),
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * Front end.
	 *
	 * @param array $args     Sidebar args.
	 * @param array $instance Saved instance.
	 */
	public function widget( $args, $instance ) {
		$instance = is_array( $instance ) ? $instance : array();
		$html     = Vouchbase_Site_Badge::render( Vouchbase_Site_Badge::parse_options( $instance ), 'widget' );
		if ( '' === $html ) {
			return;
		}

		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$title = isset( $instance['title'] ) ? apply_filters( 'widget_title', $instance['title'], $instance, $this->id_base ) : '';
		if ( '' !== $title ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '<div class="vouchbase-site-badge vouchbase-site-badge--widget">' . $html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Admin form.
	 *
	 * @param array $instance Saved instance.
	 * @return void
	 */
	public function form( $instance ) {
		$instance = is_array( $instance ) ? $instance : array();
		$options  = Vouchbase_Site_Badge::parse_options( $instance );
		$title    = isset( $instance['title'] ) ? (string) $instance['title'] : '';
		$presets  = Vouchbase_Site_Badge::size_presets();
		$preset   = $presets[ $options['shape'] ];

		if ( ! Vouchbase_Site_Badge::is_renderable() ) {
			echo '<p class="description">' . esc_html__( 'Connect this store to Vouchbase to show the badge: Settings > Vouchbase > Test Connection.', 'vouchbase-reviews' ) . '</p>';
		}

		$this->text_field( 'title', __( 'Title', 'vouchbase-reviews' ), $title );
		$this->select_field(
			'shape',
			__( 'Shape', 'vouchbase-reviews' ),
			$options['shape'],
			array(
				'compact' => __( 'Compact - score and count on one line', 'vouchbase-reviews' ),
				'inline'  => __( 'Inline - score only, for header rows', 'vouchbase-reviews' ),
				'square'  => __( 'Square - score, V row and count', 'vouchbase-reviews' ),
			)
		);
		$this->select_field(
			'theme',
			__( 'Theme', 'vouchbase-reviews' ),
			$options['theme'],
			array(
				'light' => __( 'Light', 'vouchbase-reviews' ),
				'dark'  => __( 'Dark', 'vouchbase-reviews' ),
				'mono'  => __( 'Mono', 'vouchbase-reviews' ),
			)
		);
		$this->select_field(
			'count',
			__( 'Review count', 'vouchbase-reviews' ),
			null === $options['count'] ? '' : ( $options['count'] ? '1' : '0' ),
			array(
				''  => __( 'Shape default', 'vouchbase-reviews' ),
				'1' => __( 'Show', 'vouchbase-reviews' ),
				'0' => __( 'Hide', 'vouchbase-reviews' ),
			)
		);
		$this->select_field(
			'bg',
			__( 'Background', 'vouchbase-reviews' ),
			$options['bg'],
			array(
				'theme' => __( 'Filled', 'vouchbase-reviews' ),
				'none'  => __( 'Transparent', 'vouchbase-reviews' ),
			)
		);
		$this->select_field(
			'border',
			__( 'Border', 'vouchbase-reviews' ),
			$options['border'],
			array(
				'theme'  => __( 'Default', 'vouchbase-reviews' ),
				'none'   => __( 'None', 'vouchbase-reviews' ),
				'accent' => __( 'Your accent (confirmed brand kit)', 'vouchbase-reviews' ),
			)
		);
		$this->select_field(
			'r',
			__( 'Corners', 'vouchbase-reviews' ),
			(string) $options['radius'],
			array(
				'0'    => __( 'Square', 'vouchbase-reviews' ),
				'6'    => __( 'Rounded', 'vouchbase-reviews' ),
				'12'   => __( 'Rounder', 'vouchbase-reviews' ),
				'pill' => __( 'Pill (not for the square shape)', 'vouchbase-reviews' ),
			)
		);
		$this->text_field(
			'size',
			sprintf(
				/* translators: 1: measure (height/width), 2: min px, 3: max px */
				__( 'Size in px (%1$s, %2$d to %3$d; blank = default)', 'vouchbase-reviews' ),
				'width' === $preset['measure'] ? __( 'width', 'vouchbase-reviews' ) : __( 'height', 'vouchbase-reviews' ),
				(int) $preset['min'],
				(int) $preset['max']
			),
			null === $options['size'] ? '' : (string) $options['size']
		);
		$this->select_field(
			'target',
			__( 'Link', 'vouchbase-reviews' ),
			$options['target'],
			array(
				'same' => __( 'Same tab', 'vouchbase-reviews' ),
				'new'  => __( 'Opens a new tab', 'vouchbase-reviews' ),
			)
		);
	}

	/**
	 * Save: everything goes through the one parser.
	 *
	 * @param array $new_instance New values.
	 * @param array $old_instance Old values.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) {
		$new_instance = is_array( $new_instance ) ? $new_instance : array();
		$options      = Vouchbase_Site_Badge::parse_options( $new_instance );

		return array(
			'title'  => isset( $new_instance['title'] ) ? sanitize_text_field( $new_instance['title'] ) : '',
			'shape'  => $options['shape'],
			'theme'  => $options['theme'],
			'count'  => null === $options['count'] ? '' : ( $options['count'] ? '1' : '0' ),
			'bg'     => $options['bg'],
			'border' => $options['border'],
			'r'      => (string) $options['radius'],
			'size'   => null === $options['size'] ? '' : (string) $options['size'],
			'target' => $options['target'],
		);
	}

	/**
	 * One text input.
	 *
	 * @param string $key   Field key.
	 * @param string $label Label.
	 * @param string $value Current value.
	 */
	private function text_field( $key, $label, $value ) {
		echo '<p><label for="' . esc_attr( $this->get_field_id( $key ) ) . '">' . esc_html( $label ) . '</label>';
		echo '<input class="widefat" type="text" id="' . esc_attr( $this->get_field_id( $key ) ) . '" name="' . esc_attr( $this->get_field_name( $key ) ) . '" value="' . esc_attr( $value ) . '" /></p>';
	}

	/**
	 * One select.
	 *
	 * @param string $key     Field key.
	 * @param string $label   Label.
	 * @param string $value   Current value.
	 * @param array  $choices value => label.
	 */
	private function select_field( $key, $label, $value, array $choices ) {
		echo '<p><label for="' . esc_attr( $this->get_field_id( $key ) ) . '">' . esc_html( $label ) . '</label>';
		echo '<select class="widefat" id="' . esc_attr( $this->get_field_id( $key ) ) . '" name="' . esc_attr( $this->get_field_name( $key ) ) . '">';
		foreach ( $choices as $choice => $choice_label ) {
			echo '<option value="' . esc_attr( $choice ) . '"' . selected( (string) $value, (string) $choice, false ) . '>' . esc_html( $choice_label ) . '</option>';
		}
		echo '</select></p>';
	}
}
