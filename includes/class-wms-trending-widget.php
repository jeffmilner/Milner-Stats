<?php
/**
 * WordPress Sidebar Widget: Trending Now
 *
 * Displays posts that are trending — i.e. receiving significantly more views
 * in the last 24 hours than their 30-day daily average.
 * Configurable from Appearance > Widgets or the Customizer.
 *
 * @package Milner_Stats
 */

defined( 'ABSPATH' ) || exit;

class WMS_Trending_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			'wms_trending_widget',
			__( 'Trending Now (Milner Stats)', 'milner-stats' ),
			[
				'description' => __( 'Show posts that are trending right now based on unusual traffic spikes.', 'milner-stats' ),
				'classname'   => 'widget_wms_trending',
			]
		);
	}

	/**
	 * Register this widget with WordPress.
	 */
	public static function register() {
		register_widget( __CLASS__ );
	}

	// ── Front-end display ──────────────────────────────────────────────────

	public function widget( $args, $instance ) {
		$title      = apply_filters( 'widget_title', $instance['title'] ?? '', $instance, $this->id_base );
		$limit      = absint( $instance['limit']      ?? 5 );
		$show_count = ! empty( $instance['show_count'] );
		$show_thumb = ! empty( $instance['show_thumb'] );

		$posts = WMS_Trending::get_trending( $limit );

		if ( empty( $posts ) ) {
			return; // Don't render widget if nothing is trending
		}

		echo wp_kses_post( $args['before_widget'] );

		if ( $title ) {
			echo wp_kses_post( $args['before_title'] . $title . $args['after_title'] );
		}

		echo '<ul class="wms-widget-list">';

		foreach ( $posts as $post_obj ) {
			echo '<li class="wms-widget-list__item">';

			if ( $show_thumb && $post_obj->thumbnail ) {
				printf(
					'<a href="%s" class="wms-widget-list__thumb" tabindex="-1" aria-hidden="true">'
					. '<img src="%s" alt="" width="50" height="50" loading="lazy">'
					. '</a>',
					esc_url( $post_obj->permalink ),
					esc_url( $post_obj->thumbnail )
				);
			}

			echo '<div class="wms-widget-list__body">';
			printf(
				'<a href="%s" class="wms-widget-list__title">%s</a>',
				esc_url( $post_obj->permalink ),
				esc_html( $post_obj->post_title )
			);

			if ( $show_count ) {
				printf(
					'<span class="wms-widget-list__meta"><span class="wms-widget-list__views">%s %s</span></span>',
					esc_html( number_format_i18n( $post_obj->views_today ) ),
					esc_html( _n( 'view today', 'views today', $post_obj->views_today, 'milner-stats' ) )
				);
			}

			echo '</div></li>';
		}

		echo '</ul>';

		$this->inline_styles( $show_thumb );

		echo wp_kses_post( $args['after_widget'] );
	}

	// ── Admin form ─────────────────────────────────────────────────────────

	public function form( $instance ) {
		$title      = $instance['title']      ?? __( 'Trending Now', 'milner-stats' );
		$limit      = $instance['limit']      ?? 5;
		$show_count = $instance['show_count'] ?? true;
		$show_thumb = $instance['show_thumb'] ?? false;
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>">
				<?php esc_html_e( 'Title:', 'milner-stats' ); ?>
			</label>
			<input class="widefat"
				id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>"
				type="text"
				value="<?php echo esc_attr( $title ); ?>">
		</p>

		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'limit' ) ); ?>">
				<?php esc_html_e( 'Number of posts:', 'milner-stats' ); ?>
			</label>
			<input class="tiny-text"
				id="<?php echo esc_attr( $this->get_field_id( 'limit' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'limit' ) ); ?>"
				type="number" min="1" max="10" step="1"
				value="<?php echo esc_attr( $limit ); ?>">
		</p>

		<p>
			<input type="checkbox"
				id="<?php echo esc_attr( $this->get_field_id( 'show_count' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'show_count' ) ); ?>"
				value="1" <?php checked( $show_count ); ?>>
			<label for="<?php echo esc_attr( $this->get_field_id( 'show_count' ) ); ?>">
				<?php esc_html_e( "Show today's view count", 'milner-stats' ); ?>
			</label>
		</p>

		<p>
			<input type="checkbox"
				id="<?php echo esc_attr( $this->get_field_id( 'show_thumb' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'show_thumb' ) ); ?>"
				value="1" <?php checked( $show_thumb ); ?>>
			<label for="<?php echo esc_attr( $this->get_field_id( 'show_thumb' ) ); ?>">
				<?php esc_html_e( 'Show thumbnail', 'milner-stats' ); ?>
			</label>
		</p>
		<p style="font-size:11px;color:#888;margin-top:4px">
			<?php esc_html_e( 'A post is trending when its views in the last 24 hours are at least 2x its 30-day daily average (minimum 3 views today). The widget is hidden automatically when nothing is trending.', 'milner-stats' ); ?>
		</p>
		<?php
	}

	// ── Save ───────────────────────────────────────────────────────────────

	public function update( $new_instance, $old_instance ) {
		return [
			'title'      => sanitize_text_field( $new_instance['title'] ?? '' ),
			'limit'      => min( max( absint( $new_instance['limit'] ?? 5 ), 1 ), 10 ),
			'show_count' => ! empty( $new_instance['show_count'] ) ? 1 : 0,
			'show_thumb' => ! empty( $new_instance['show_thumb'] ) ? 1 : 0,
		];
	}

	// ── Styles ─────────────────────────────────────────────────────────────

	private function inline_styles( bool $show_thumb ) {
		// Shares styles with WMS_Sidebar_Widget — only print once across both widgets.
		static $printed = false;
		if ( $printed ) return;
		$printed = true;
		?>
		<style>
		.wms-widget-list {
			list-style: none;
			margin: 0;
			padding: 0;
		}
		.wms-widget-list__item {
			display: flex;
			align-items: flex-start;
			gap: 10px;
			padding: 8px 0;
			border-bottom: 1px solid rgba(0,0,0,.07);
		}
		.wms-widget-list__item:last-child { border-bottom: none; }
		.wms-widget-list__thumb img {
			width: 50px;
			height: 50px;
			object-fit: cover;
			border-radius: 4px;
			flex-shrink: 0;
		}
		.wms-widget-list__body {
			flex: 1;
			min-width: 0;
		}
		.wms-widget-list__title {
			display: block;
			font-weight: 600;
			font-size: .9em;
			line-height: 1.3;
			color: inherit;
			text-decoration: none;
			margin-bottom: 3px;
		}
		.wms-widget-list__title:hover { text-decoration: underline; }
		.wms-widget-list__meta {
			display: block;
			font-size: .8em;
			opacity: .65;
		}
		</style>
		<?php
	}
}
