<?php
/**
 * WordPress dashboard widget showing a mini stats summary.
 * WordPress dashboard widget showing a mini Milner Stats summary.
 *
 * @package Milner_Stats
 */

defined( 'ABSPATH' ) || exit;

class WMS_Widget {

	public function register() {
		wp_add_dashboard_widget(
			'wms_dashboard_widget',
			__( 'Site Stats', 'milner-stats' ),
			[ $this, 'render' ],
			[ $this, 'handle_control' ],
			null,
			'normal',
			'high'
		);
	}

	public function handle_control() {
		if (
			isset( $_POST['widget_id'] ) &&
			'wms_dashboard_widget' === $_POST['widget_id'] &&
			current_user_can( 'manage_options' )
		) {
			$days = absint( $_POST['wms_widget_days'] ?? 7 );
			update_option( 'wms_widget_days', max( 1, min( 365, $days ) ), false );
		}

		$days = absint( get_option( 'wms_widget_days', 7 ) );
		?>
		<p>
			<label for="wms-widget-days">
				<?php esc_html_e( 'Show views for the last:', 'milner-stats' ); ?>
			</label>
			<input type="number"
				id="wms-widget-days"
				name="wms_widget_days"
				value="<?php echo esc_attr( $days ); ?>"
				min="1" max="365" step="1"
				style="width:60px; margin-left:6px;">
			<?php esc_html_e( 'days', 'milner-stats' ); ?>
		</p>
		<?php
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<p>' . esc_html__( 'You do not have permission to view stats.', 'milner-stats' ) . '</p>';
			return;
		}

		$summary  = WMS_Query::get_summary_counts();
		$top_week = WMS_Query::get_top_posts( 'week', 5 );
		?>
		<div class="wms-widget">

			<div class="wms-widget__counts">
				<?php
				$items = [
					__( 'Today',      'milner-stats' ) => $summary['day']   ?? 0,
					__( 'This Week',  'milner-stats' ) => $summary['week']  ?? 0,
					__( 'This Month', 'milner-stats' ) => $summary['month'] ?? 0,
				];
				foreach ( $items as $label => $count ) :
					?>
					<div class="wms-widget__count-item">
						<span class="wms-widget__count-value"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
						<span class="wms-widget__count-label"><?php echo esc_html( $label ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>

			<?php
			$widget_days  = absint( get_option( 'wms_widget_days', 7 ) );
			$period_count = WMS_Query::get_count_for_days( $widget_days );
			?>
			<p class="wms-widget__period-summary">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: 1: formatted view count, 2: number of days */
						__( '<strong>%1$s</strong> views in the last %2$d days', 'milner-stats' ),
						esc_html( number_format_i18n( $period_count ) ),
						$widget_days
					),
					[ 'strong' => [] ]
				);
				?>
			</p>

			<?php if ( ! empty( $top_week ) ) : ?>
				<h4 style="margin: 12px 0 6px; font-size: 12px; text-transform: uppercase; letter-spacing: .05em; color: #888;">
					<?php esc_html_e( 'Top Posts This Week', 'milner-stats' ); ?>
				</h4>
				<ol class="wms-widget__top-posts">
					<?php foreach ( $top_week as $post ) : ?>
						<li>
							<a href="<?php echo esc_url( $post->permalink ); ?>" target="_blank" rel="noopener">
								<?php echo esc_html( wp_trim_words( $post->post_title, 8 ) ); ?>
							</a>
							<span class="wms-widget__post-views">
								<?php echo esc_html( number_format_i18n( $post->views ) ); ?>
							</span>
						</li>
					<?php endforeach; ?>
				</ol>
			<?php else : ?>
				<p style="color:#888; font-style:italic; font-size:13px; margin-top:12px;">
					<?php esc_html_e( 'No views recorded this week yet.', 'milner-stats' ); ?>
				</p>
			<?php endif; ?>

			<p style="margin-top:12px; border-top: 1px solid #eee; padding-top: 10px;">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=milner-stats' ) ); ?>" class="button button-small">
					<?php esc_html_e( 'View Full Stats →', 'milner-stats' ); ?>
				</a>
			</p>
		</div>

		<style>
		.wms-widget__counts {
			display: flex;
			gap: 12px;
			margin-bottom: 4px;
		}
		.wms-widget__count-item {
			flex: 1;
			background: #f9f9f9;
			border: 1px solid #e5e5e5;
			border-radius: 6px;
			padding: 10px 8px;
			text-align: center;
		}
		.wms-widget__count-value {
			display: block;
			font-size: 22px;
			font-weight: 700;
			color: #1e1e1e;
			line-height: 1.1;
		}
		.wms-widget__count-label {
			display: block;
			font-size: 11px;
			color: #777;
			margin-top: 3px;
		}
		.wms-widget__period-summary {
			margin: 8px 0 4px;
			font-size: 13px;
			color: #3c434a;
		}
		.wms-widget__top-posts {
			margin: 0;
			padding: 0 0 0 18px;
		}
		.wms-widget__top-posts li {
			display: flex;
			justify-content: space-between;
			align-items: baseline;
			padding: 4px 0;
			font-size: 13px;
			border-bottom: 1px solid #f0f0f0;
		}
		.wms-widget__top-posts li:last-child { border-bottom: none; }
		.wms-widget__top-posts a {
			text-decoration: none;
			color: #1d2327;
			flex: 1;
			min-width: 0;
			overflow: hidden;
			text-overflow: ellipsis;
			white-space: nowrap;
		}
		.wms-widget__top-posts a:hover { color: #2271b1; }
		.wms-widget__post-views {
			font-size: 12px;
			color: #888;
			font-weight: 600;
			margin-left: 8px;
			white-space: nowrap;
		}
		</style>
		<?php
	}
}
